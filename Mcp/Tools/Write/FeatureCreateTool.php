<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Write;

use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogReader;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogWriter;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ItemResult;
use Psr\Log\LoggerInterface;

final class FeatureCreateTool extends AbstractWriteTool
{
    private const int MAX_CATEGORIES = 50;

    public function __construct(
        McpCatalogWriter $writer,
        private McpCatalogReader $reader,
        McpAuditHelper $audit,
        LoggerInterface $logger,
    ) {
        parent::__construct($writer, $audit, $logger);
    }

    public function name(): string
    {
        return 'okay_feature_create';
    }

    public function description(): string
    {
        return 'Create product features (batch of up to ' . self::MAX_ITEMS . '), e.g. "Colour", then set values with okay_products_upsert. '
            . 'A new feature is hidden from the catalog filters (in_filter off) until the owner enables it in the admin; it is shown in the product card as the shop does by default. '
            . 'A feature whose name already exists (case-insensitive, in the language of the call) is not duplicated: it is returned as unchanged with its id. A feature is never renamed. '
            . 'category_ids are linked to the feature (merge-only, existing links are kept; also for an existing feature). Link the main categories of the products that will get values, otherwise the admin product card does not show them. '
            . 'Needs the manager permission "features". Run with dry_run: true first.';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true];
    }

    public function requiredScope(): string
    {
        return Scope::CATALOG_WRITE;
    }

    /** Як FeatureAdmin ядра: прив'язку характеристики до категорій там теж дає лише право features. */
    public function requiredPermissions(): array
    {
        return ['features'];
    }

    protected function itemSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                'category_ids' => [
                    'type' => 'array',
                    'maxItems' => self::MAX_CATEGORIES,
                    'items' => ['type' => 'integer', 'minimum' => 1],
                    'description' => 'Existing categories to link the feature to; existing links are kept.',
                ],
                'lang' => self::langProperty(),
            ],
            'required' => ['name'],
            'additionalProperties' => false,
        ];
    }

    protected function entityType(array $item): string
    {
        return 'feature';
    }

    protected function process(int $index, array $item, Principal $principal, bool $dryRun): ItemResult
    {
        self::rejectUnknownKeys($item, ['name', 'category_ids', 'lang']);
        // Модуль Feeds ядра друкує цю назву в атрибуті без |escape.
        $name = self::cleanName($item['name'] ?? null, true);
        $categoryIds = [];
        if (array_key_exists('category_ids', $item)) {
            $raw = $item['category_ids'];
            if (!is_array($raw) || !array_is_list($raw) || count($raw) > self::MAX_CATEGORIES) {
                throw new ItemRefused(['category_ids: must be a list of at most ' . self::MAX_CATEGORIES . ' category ids']);
            }
            foreach ($raw as $i => $id) {
                $categoryIds[] = self::positiveId($id, "category_ids[$i]");
            }
        }
        $langId = self::languageId($item, $this->reader);

        return $this->writer->createFeature($name, array_values(array_unique($categoryIds)), $langId, $dryRun);
    }
}
