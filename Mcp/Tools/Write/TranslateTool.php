<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Write;

use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogReader;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogWriter;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ItemResult;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\AngleBracketReference;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\HtmlSanitizer;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\InputTooLarge;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\TextField;
use Okay\Modules\Sviat\McpServer\ModuleSettings;
use Psr\Log\LoggerInterface;

final class TranslateTool extends AbstractWriteTool
{
    /** Право менеджера, яке потрібне сутності поверх права products самого інструмента. */
    private const array ENTITY_PERMISSION = [
        'category' => 'categories',
        'brand' => 'brands',
        'feature' => 'features',
        'feature_value' => 'features',
    ];

    /** Поле => найбільша довжина в символах (колонки lang-таблиць); null — HTML. */
    private const array ENTITY_FIELDS = [
        'category' => ['name' => 255, 'meta_title' => 512, 'meta_keywords' => 512, 'meta_description' => 512, 'description' => null],
        'brand' => ['name' => 255, 'meta_title' => 512, 'meta_keywords' => 512, 'meta_description' => 512, 'description' => null],
        // Опис характеристики ядро показує підказкою в атрибуті title, тож це звичайний текст, а не HTML.
        'feature' => ['name' => 255, 'description' => self::FEATURE_DESCRIPTION_MAX],
        'feature_value' => ['value' => 512],
    ];

    private const int FEATURE_DESCRIPTION_MAX = 2000;

    /**
     * Поля, які шаблони ядра друкують в атрибуті без |escape: product.tpl тем (title опису
     * характеристики) і модуль Feeds (назви категорій і характеристик). Лапки в них кодуються.
     */
    // feature.description is MEDIUMTEXT on both cores, so only names can outgrow their column once encoded.
    private const array VARCHAR_FIELDS = ['name'];
    private const array QUOTED_FIELDS = ['category' => ['name'], 'feature' => ['name', 'description']];

    /** Без цих полів запис перейменував би сутність порожнім рядком. */
    private const array NON_EMPTY = ['name', 'value'];

    public function __construct(
        McpCatalogWriter $writer,
        private McpCatalogReader $reader,
        McpAuditHelper $audit,
        LoggerInterface $logger,
        private ModuleSettings $settings,
    ) {
        parent::__construct($writer, $audit, $logger);
    }

    public function name(): string
    {
        return 'okay_translate';
    }

    public function description(): string
    {
        return 'Write translations of categories, brands, features and feature values into a non-main language (batch of up to ' . self::MAX_ITEMS . '). '
            . 'Only the row of the given language changes; the main language is refused because it is the shared name used everywhere (rename it in the admin). '
            . 'Fields: category and brand: name, meta_title, meta_keywords, meta_description, description (HTML, sanitized); feature: name, description (plain text); feature_value: value (value_id from okay_product_get). '
            . 'The url and the filter slug (translit) of a value are not changed. Product texts are translated with okay_products_upsert and "lang". '
            . 'Each entity needs its manager permission (categories, brands, features). Unchanged texts are reported as unchanged. Run with dry_run: true first.';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true];
    }

    public function requiredScope(): string
    {
        return Scope::CATALOG_WRITE;
    }

    public function requiredPermissions(): array
    {
        return ['products'];
    }

    protected function itemSchema(): array
    {
        $text = static fn(int $max): array => ['type' => 'string', 'maxLength' => $max];

        return [
            'type' => 'object',
            'properties' => [
                'entity' => ['type' => 'string', 'enum' => array_keys(self::ENTITY_PERMISSION)],
                'id' => ['type' => 'integer', 'minimum' => 1],
                'lang' => ['type' => 'string', 'description' => 'Language code from okay_shop_info; must not be the main language.'],
                'name' => $text(255) + ['minLength' => 1, 'description' => 'category, brand, feature.'],
                'value' => $text(512) + ['minLength' => 1, 'description' => 'feature_value only.'],
                'meta_title' => $text(512) + ['description' => 'category, brand.'],
                'meta_keywords' => $text(512) + ['description' => 'category, brand.'],
                'meta_description' => $text(512) + ['description' => 'category, brand.'],
                'description' => ['type' => 'string', 'description' => 'category, brand: HTML (sanitized); feature: plain text up to ' . self::FEATURE_DESCRIPTION_MAX . ' characters.'],
            ],
            'required' => ['entity', 'id', 'lang'],
            'additionalProperties' => false,
        ];
    }

    protected function entityType(array $item): string
    {
        $entity = $item['entity'] ?? null;

        return is_string($entity) && isset(self::ENTITY_PERMISSION[$entity]) ? $entity : 'unknown';
    }

    protected function process(int $index, array $item, Principal $principal, bool $dryRun): ItemResult
    {
        $entity = $item['entity'] ?? null;
        if (!is_string($entity) || !isset(self::ENTITY_PERMISSION[$entity])) {
            throw new ItemRefused(['entity: must be one of ' . implode(', ', array_keys(self::ENTITY_PERMISSION))]);
        }
        if (!in_array(self::ENTITY_PERMISSION[$entity], $principal->managerPermissions, true)) {
            throw new ItemRefused(['entity: the manager lacks the "' . self::ENTITY_PERMISSION[$entity] . '" permission'], true);
        }

        $allowed = self::ENTITY_FIELDS[$entity];
        $errors = [];
        foreach (array_keys($item) as $key) {
            if (in_array($key, ['entity', 'id', 'lang'], true)) {
                continue;
            }
            if (!array_key_exists($key, $allowed)) {
                $errors[] = $key . (in_array($key, ['name', 'value', 'meta_title', 'meta_keywords', 'meta_description', 'description'], true)
                    ? ': unknown field for ' . $entity
                    : ': unknown field');
            }
        }
        if ($errors !== []) {
            throw new ItemRefused($errors);
        }

        $id = self::positiveId($item['id'] ?? null, 'id');
        if (!array_key_exists('lang', $item)) {
            throw new ItemRefused(['lang: required; pass the code of the language to translate into']);
        }
        $langId = self::languageId($item, $this->reader);
        if ($langId === null) {
            throw new ItemRefused(['lang: required; pass the code of the language to translate into']);
        }

        $fields = [];
        foreach ($allowed as $field => $max) {
            if (!array_key_exists($field, $item)) {
                continue;
            }
            $fields[$field] = self::clean($field, $item[$field], $max, in_array($field, self::QUOTED_FIELDS[$entity] ?? [], true), $this->settings->allowedClasses());
        }
        if ($fields === []) {
            throw new ItemRefused(['nothing to translate; pass ' . implode(', ', array_keys($allowed))]);
        }

        return $this->writer->translate($entity, $id, $langId, $fields, $dryRun);
    }

    /** @param list<string> $allowedClasses */
    private static function clean(string $field, mixed $value, ?int $max, bool $encodeQuotes, array $allowedClasses): string
    {
        if (!is_string($value)) {
            throw new ItemRefused([$field . ': must be a string']);
        }
        if ($max === null) {
            try {
                $clean = HtmlSanitizer::clean($value, $allowedClasses);
            } catch (InputTooLarge) {
                throw new ItemRefused([$field . ': HTML is too large']);
            }
            if (strlen($clean) > HtmlSanitizer::MAX_BYTES) {
                throw new ItemRefused([$field . ': too long after cleaning (max ' . HtmlSanitizer::MAX_BYTES . ' bytes)']);
            }

            return $clean;
        }

        try {
            $clean = TextField::clean($value);
        } catch (AngleBracketReference $e) {
            throw new ItemRefused([$field . ': ' . $e->getMessage()]);
        }
        if (mb_strlen($clean) > $max) {
            throw new ItemRefused([$field . ': must be at most ' . $max . ' characters']);
        }
        if ($clean === '' && in_array($field, self::NON_EMPTY, true)) {
            throw new ItemRefused([$field . ': must not be empty']);
        }
        if (!$encodeQuotes) {
            return $clean;
        }

        return in_array($field, self::VARCHAR_FIELDS, true) ? self::encodedName($field, $clean, $max) : TextField::encodeQuotes($clean);
    }
}
