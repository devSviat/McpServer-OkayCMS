<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Write;

use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogReader;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogWriter;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ItemResult;
use Okay\Modules\Sviat\McpServer\ModuleSettings;
use Psr\Log\LoggerInterface;

final class CatalogTextsUpdateTool extends AbstractWriteTool
{
    use CleansTextFields;

    private const array ENTITY_PERMISSION = ['category' => 'categories', 'brand' => 'brands'];

    /** Field => column length in characters; null means HTML. */
    private const array FIELDS = [
        'name' => 255,
        'name_h1' => 255,
        'annotation' => null,
        'description' => null,
        'meta_title' => 512,
        'meta_keywords' => 512,
        'meta_description' => 512,
    ];

    /** Feeds print the category name in an attribute without escaping, as in okay_translate. */
    private const array QUOTED_FIELDS = ['category' => ['name']];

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
        return 'okay_catalog_texts_update';
    }

    public function description(): string
    {
        return 'Change the texts and meta of categories and brands in one language, the main language when "lang" is omitted (batch of up to ' . self::MAX_ITEMS . '). '
            . 'Fields: name, name_h1 (page heading; empty means the name), annotation (HTML above the products), description (HTML below the products, first page only), '
            . 'meta_title, meta_keywords, meta_description. Fields left out are not changed; HTML is sanitized. '
            . 'Read the current texts with okay_catalog_texts_get first. Renaming a category changes product_type in the product feeds of that language; the result carries a warning. '
            . 'The url, parent and visibility are not changed here. Each item needs the manager permission for its entity (categories, brands). Run with dry_run: true first.';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true];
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
                'lang' => self::langProperty(),
                'name' => $text(255) + ['minLength' => 1],
                'name_h1' => $text(255),
                'annotation' => ['type' => 'string', 'description' => 'HTML, sanitized.'],
                'description' => ['type' => 'string', 'description' => 'HTML, sanitized.'],
                'meta_title' => $text(512),
                'meta_keywords' => $text(512),
                'meta_description' => $text(512),
            ],
            'required' => ['entity', 'id'],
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
        self::rejectUnknownKeys($item, ['entity', 'id', 'lang', ...array_keys(self::FIELDS)]);
        $entity = $item['entity'] ?? null;
        if (!is_string($entity) || !isset(self::ENTITY_PERMISSION[$entity])) {
            throw new ItemRefused(['entity: must be one of ' . implode(', ', array_keys(self::ENTITY_PERMISSION))]);
        }
        if (!in_array(self::ENTITY_PERMISSION[$entity], $principal->managerPermissions, true)) {
            throw new ItemRefused(['entity: the manager lacks the "' . self::ENTITY_PERMISSION[$entity] . '" permission'], true);
        }
        $id = self::positiveId($item['id'] ?? null, 'id');
        $langId = self::languageId($item, $this->reader);

        $fields = [];
        foreach (self::FIELDS as $field => $max) {
            if (array_key_exists($field, $item)) {
                $fields[$field] = self::cleanTextField($field, $item[$field], $max, in_array($field, self::QUOTED_FIELDS[$entity] ?? [], true), $this->settings->allowedClasses());
            }
        }
        if ($fields === []) {
            throw new ItemRefused(['nothing to change; pass any of ' . implode(', ', array_keys(self::FIELDS))], false, $id);
        }

        $result = $this->writer->updateTexts($entity, $id, $langId, $fields, $dryRun);

        return new ItemResult($index, $result->status, $result->productId, $result->errors, $result->changes);
    }
}
