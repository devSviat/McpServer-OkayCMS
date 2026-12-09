<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Write;

use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogReader;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogWriter;
use Okay\Modules\Sviat\McpServer\Helpers\McpSeoPatternsWriter;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ItemResult;
use Okay\Modules\Sviat\McpServer\ModuleSettings;
use Psr\Log\LoggerInterface;

final class SeoFilterPatternsSetTool extends AbstractWriteTool
{
    use CleansTextFields;

    /** Field => column length in characters; null means HTML. */
    private const array FIELDS = [
        'h1' => 255,
        'meta_title' => 512,
        'meta_keywords' => 512,
        'meta_description' => 512,
        'annotation' => null,
        'description' => null,
    ];

    public function __construct(
        McpCatalogWriter $writer,
        private McpSeoPatternsWriter $patternsWriter,
        private McpCatalogReader $reader,
        McpAuditHelper $audit,
        LoggerInterface $logger,
        private ModuleSettings $settings,
    ) {
        parent::__construct($writer, $audit, $logger);
    }

    public function name(): string
    {
        return 'okay_seo_filter_patterns_set';
    }

    public function description(): string
    {
        return 'Create, change or delete SEO templates of filter pages in one language, the main language when "lang" is omitted (batch of up to ' . self::MAX_ITEMS . '). '
            . 'A template is found by its key: category_id (0 = general template for all categories, needs scope: "default"), type (brand, feature, brand_feature, feature_feature), '
            . 'feature_id and second_feature_id (0 or omitted = any feature). Fields: h1, meta_title, meta_keywords, meta_description, annotation, description (HTML, sanitized); '
            . 'fields left out are not changed, an empty string clears the field. A new template starts with empty fields in the other languages (the storefront then falls back to automatic meta), the result lists them. '
            . 'delete: true removes the template in all languages and cannot be combined with fields. '
            . 'For feature_feature the order of the features decides {$feature_name} and {$feature_name_2}; a template that exists in the reverse order is refused. '
            . 'Unknown {$placeholders} give a warning; read the valid ones and the current templates with okay_seo_patterns_get first. The change is public at once. Run with dry_run: true first.';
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
        return ['products', 'seo_filter_patterns'];
    }

    protected function itemSchema(): array
    {
        $text = static fn(int $max): array => ['type' => 'string', 'maxLength' => $max];

        return [
            'type' => 'object',
            'properties' => [
                'category_id' => ['type' => 'integer', 'minimum' => 0, 'description' => '0 is the general template for all categories and needs scope: "default".'],
                'type' => ['type' => 'string', 'enum' => McpSeoPatternsWriter::FILTER_TYPES],
                'feature_id' => ['type' => 'integer', 'minimum' => 0, 'description' => '0 or omitted means any feature.'],
                'second_feature_id' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Only for feature_feature; 0 or omitted means any feature.'],
                'scope' => ['type' => 'string', 'enum' => ['default'], 'description' => 'Required, and only allowed, with category_id 0.'],
                'lang' => self::langProperty(),
                'h1' => $text(255),
                'meta_title' => $text(512),
                'meta_keywords' => $text(512),
                'meta_description' => $text(512),
                'annotation' => ['type' => 'string', 'description' => 'HTML, sanitized.'],
                'description' => ['type' => 'string', 'description' => 'HTML, sanitized.'],
                'delete' => ['type' => 'boolean', 'description' => 'Remove the template in all languages; no fields allowed.'],
            ],
            'required' => ['category_id', 'type'],
            'additionalProperties' => false,
        ];
    }

    protected function entityType(array $item): string
    {
        return 'seo_filter_pattern';
    }

    protected function process(int $index, array $item, Principal $principal, bool $dryRun): ItemResult
    {
        self::rejectUnknownKeys($item, ['category_id', 'type', 'feature_id', 'second_feature_id', 'scope', 'lang', 'delete', ...array_keys(self::FIELDS)]);

        $categoryId = $item['category_id'] ?? null;
        if (!is_int($categoryId) || $categoryId < 0) {
            throw new ItemRefused(['category_id: must be an integer, 0 or more']);
        }
        $type = $item['type'] ?? null;
        if (!is_string($type) || !in_array($type, McpSeoPatternsWriter::FILTER_TYPES, true)) {
            throw new ItemRefused(['type: must be one of ' . implode(', ', McpSeoPatternsWriter::FILTER_TYPES)]);
        }
        $scope = $item['scope'] ?? null;
        if ($categoryId === 0 && $scope !== 'default') {
            throw new ItemRefused(['scope: category_id 0 is the general template for all categories; confirm it with scope "default"']);
        }
        if ($categoryId > 0 && array_key_exists('scope', $item)) {
            throw new ItemRefused(['scope: only for category_id 0']);
        }

        $delete = $item['delete'] ?? false;
        if (!is_bool($delete)) {
            throw new ItemRefused(['delete: must be a boolean']);
        }
        $langId = self::languageId($item, $this->reader);

        $fields = [];
        foreach (self::FIELDS as $field => $max) {
            if (array_key_exists($field, $item)) {
                $fields[$field] = self::cleanTextField($field, $item[$field], $max, false, $this->settings->allowedClasses());
            }
        }
        if ($delete && $fields !== []) {
            throw new ItemRefused(['delete: cannot be combined with fields; send delete alone']);
        }
        if (!$delete && $fields === []) {
            throw new ItemRefused(['nothing to change; pass any of ' . implode(', ', array_keys(self::FIELDS)) . ' or delete: true']);
        }

        $key = [
            'category_id' => $categoryId,
            'type' => $type,
            'feature_id' => self::featureKey($item, 'feature_id'),
            'second_feature_id' => self::featureKey($item, 'second_feature_id'),
        ];
        $result = $this->patternsWriter->setFilterPattern($index, $key, $langId, $fields, $delete, $dryRun);

        return new ItemResult($index, $result->status, $result->productId, $result->errors, $result->changes);
    }

    /** @param array<string, mixed> $item */
    private static function featureKey(array $item, string $field): ?int
    {
        $value = $item[$field] ?? 0;
        if (!is_int($value) || $value < 0) {
            throw new ItemRefused([$field . ': must be an integer, 0 or more']);
        }

        return $value === 0 ? null : $value;
    }
}
