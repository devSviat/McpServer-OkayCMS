<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Write;

use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogReader;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogWriter;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ItemResult;
use Psr\Log\LoggerInterface;

final class CategoryCreateTool extends AbstractWriteTool
{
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
        return 'okay_category_create';
    }

    public function description(): string
    {
        return 'Create categories (batch of up to ' . self::MAX_ITEMS . '). New categories are always hidden; publish with okay_visibility_set. '
            . 'A category with the same name under the same parent is reported as an error with the id of the existing one, nothing is changed. Omit parent_id for a top-level category (find parent ids with okay_categories_tree). '
            . 'A subcategory gets the features of its parent linked (copy_features_from_parent, default true when the manager has the "features" permission), so product feature values show up in the admin product card. '
            . 'Run with dry_run: true first.';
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
        return ['categories'];
    }

    protected function itemSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                'parent_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Existing parent category. Omit for top level.'],
                'copy_features_from_parent' => [
                    'type' => 'boolean',
                    'description' => 'Link the features of the parent category to the new one. Default true for a subcategory when the manager has the "features" permission; true without that permission is denied.',
                ],
                'lang' => self::langProperty(),
            ],
            'required' => ['name'],
            'additionalProperties' => false,
        ];
    }

    protected function entityType(array $item): string
    {
        return 'category';
    }

    protected function process(int $index, array $item, Principal $principal, bool $dryRun): ItemResult
    {
        self::rejectUnknownKeys($item, ['name', 'parent_id', 'copy_features_from_parent', 'lang']);
        $canLinkFeatures = in_array('features', $principal->managerPermissions, true);
        $copy = $item['copy_features_from_parent'] ?? null;
        if ($copy !== null && !is_bool($copy)) {
            throw new ItemRefused(['copy_features_from_parent: must be a boolean']);
        }
        if ($copy === true && !$canLinkFeatures) {
            throw new ItemRefused(['copy_features_from_parent: the manager lacks the "features" permission'], true);
        }
        // Модуль Feeds ядра друкує цю назву в атрибуті без |escape.
        $name = self::cleanName($item['name'] ?? null, true);
        $parentId = array_key_exists('parent_id', $item) ? self::positiveId($item['parent_id'], 'parent_id') : null;
        if ($copy === true && $parentId === null) {
            throw new ItemRefused(['copy_features_from_parent: needs parent_id']);
        }
        $langId = self::languageId($item, $this->reader);

        return $this->writer->createCategory($name, $parentId, $langId, $dryRun, $parentId !== null && ($copy ?? $canLinkFeatures));
    }
}
