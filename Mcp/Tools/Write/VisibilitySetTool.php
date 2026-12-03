<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Write;

use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ItemResult;

final class VisibilitySetTool extends AbstractWriteTool
{
    /** Manager permission an entity type needs on top of the `products` one of the tool. */
    private const array ENTITY_PERMISSION = ['product' => 'products', 'category' => 'categories', 'brand' => 'brands'];

    public function name(): string
    {
        return 'okay_visibility_set';
    }

    public function description(): string
    {
        return 'Publish (visible: true) or hide (visible: false) products, categories or brands (batch of up to ' . self::MAX_ITEMS . '). '
            . 'Publishing is the only way to make an agent-created entity visible in the shop, and a published product can trigger customer notifications, so review it first. '
            . 'Category and brand items additionally need the manager permission for that entity. Run with dry_run: true first.';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true];
    }

    public function requiredScope(): string
    {
        return Scope::CATALOG_PUBLISH;
    }

    public function requiredPermissions(): array
    {
        return ['products'];
    }

    protected function itemSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'entity_type' => ['type' => 'string', 'enum' => array_keys(self::ENTITY_PERMISSION)],
                'id' => ['type' => 'integer', 'minimum' => 1],
                'visible' => ['type' => 'boolean'],
            ],
            'required' => ['entity_type', 'id', 'visible'],
            'additionalProperties' => false,
        ];
    }

    protected function entityType(array $item): string
    {
        $type = $item['entity_type'] ?? null;

        return is_string($type) && isset(self::ENTITY_PERMISSION[$type]) ? $type : 'unknown';
    }

    protected function process(int $index, array $item, Principal $principal, bool $dryRun): ItemResult
    {
        self::rejectUnknownKeys($item, ['entity_type', 'id', 'visible']);
        $type = $item['entity_type'] ?? null;
        if (!is_string($type) || !isset(self::ENTITY_PERMISSION[$type])) {
            throw new ItemRefused(['entity_type: must be one of ' . implode(', ', array_keys(self::ENTITY_PERMISSION))]);
        }
        if (!in_array(self::ENTITY_PERMISSION[$type], $principal->managerPermissions, true)) {
            throw new ItemRefused(['entity_type: the manager lacks the "' . self::ENTITY_PERMISSION[$type] . '" permission'], true);
        }
        $id = self::positiveId($item['id'] ?? null, 'id');
        if (!is_bool($item['visible'] ?? null)) {
            throw new ItemRefused(['visible: must be a boolean']);
        }

        return $this->writer->setVisibility($type, $id, $item['visible'], $dryRun);
    }
}
