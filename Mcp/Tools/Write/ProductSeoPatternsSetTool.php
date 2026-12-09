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

final class ProductSeoPatternsSetTool extends AbstractWriteTool
{
    use CleansTextFields;

    /** Field => column length in characters; null means HTML. */
    private const array FIELDS = [
        'auto_h1' => 255,
        'auto_meta_title' => 512,
        'auto_meta_keywords' => 512,
        'auto_meta_desc' => 512,
        'auto_annotation' => null,
        'auto_description' => null,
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
        return 'okay_product_seo_patterns_set';
    }

    public function description(): string
    {
        return 'Change the SEO templates that fill empty product h1, meta tags, annotation and description, per category and language, the main language when "lang" is omitted (batch of up to ' . self::MAX_ITEMS . '). '
            . 'category_id 0 is the general template of the language, used when neither the category nor its ancestors set the field; it needs scope: "default" and the result warns how many products it can reach. '
            . 'Fields: auto_h1, auto_meta_title, auto_meta_keywords, auto_meta_desc, auto_annotation, auto_description (the last two are HTML, sanitized); '
            . 'fields left out are not changed, an empty string clears the field so the ancestor or the general template applies. '
            . 'Unknown {$placeholders} give a warning; read the valid ones and the current templates with okay_seo_patterns_get (kind product) first. The change is public at once. Run with dry_run: true first.';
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
        return ['products', 'seo_patterns'];
    }

    protected function itemSchema(): array
    {
        $text = static fn(int $max): array => ['type' => 'string', 'maxLength' => $max];

        return [
            'type' => 'object',
            'properties' => [
                'category_id' => ['type' => 'integer', 'minimum' => 0, 'description' => '0 is the general template of the language and needs scope: "default".'],
                'scope' => ['type' => 'string', 'enum' => ['default'], 'description' => 'Required, and only allowed, with category_id 0.'],
                'lang' => self::langProperty(),
                'auto_h1' => $text(255),
                'auto_meta_title' => $text(512),
                'auto_meta_keywords' => $text(512),
                'auto_meta_desc' => $text(512),
                'auto_annotation' => ['type' => 'string', 'description' => 'HTML, sanitized.'],
                'auto_description' => ['type' => 'string', 'description' => 'HTML, sanitized.'],
            ],
            'required' => ['category_id'],
            'additionalProperties' => false,
        ];
    }

    protected function entityType(array $item): string
    {
        return 'seo_product_pattern';
    }

    protected function process(int $index, array $item, Principal $principal, bool $dryRun): ItemResult
    {
        self::rejectUnknownKeys($item, ['category_id', 'scope', 'lang', ...array_keys(self::FIELDS)]);

        $categoryId = $item['category_id'] ?? null;
        if (!is_int($categoryId) || $categoryId < 0) {
            throw new ItemRefused(['category_id: must be an integer, 0 or more']);
        }
        if ($categoryId === 0 && ($item['scope'] ?? null) !== 'default') {
            throw new ItemRefused(['scope: category_id 0 is the general template for all categories; confirm it with scope "default"']);
        }
        if ($categoryId > 0 && array_key_exists('scope', $item)) {
            throw new ItemRefused(['scope: only for category_id 0']);
        }
        $langId = self::languageId($item, $this->reader);

        $fields = [];
        foreach (self::FIELDS as $field => $max) {
            if (array_key_exists($field, $item)) {
                $fields[$field] = self::cleanTextField($field, $item[$field], $max, false, $this->settings->allowedClasses());
            }
        }
        if ($fields === []) {
            throw new ItemRefused(['nothing to change; pass any of ' . implode(', ', array_keys(self::FIELDS))]);
        }

        $result = $this->patternsWriter->setProductPattern($index, $categoryId, $langId, $fields, $dryRun);

        return new ItemResult($index, $result->status, $result->productId, $result->errors, $result->changes);
    }
}
