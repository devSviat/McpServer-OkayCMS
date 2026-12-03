<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Read;

use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogReader;

final class FeaturesListTool extends AbstractReadTool
{
    public function name(): string
    {
        return 'okay_features_list';
    }

    public function description(): string
    {
        return 'List product features (id, name, url, visible, in_filter), optionally only those assigned to a category. '
            . 'At most ' . McpCatalogReader::LIST_LIMIT . ' features; "truncated" is true if there may be more.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'category_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Only features assigned to this category.'],
            'lang' => self::langProperty(),
        ]);
    }

    public function requiredPermissions(): array
    {
        return ['features'];
    }

    protected function read(array $args): array
    {
        $items = $this->reader->features(self::optionalInt($args, 'category_id', 1), $this->languageId($args));

        return ['items' => $items, 'truncated' => count($items) >= McpCatalogReader::LIST_LIMIT];
    }
}
