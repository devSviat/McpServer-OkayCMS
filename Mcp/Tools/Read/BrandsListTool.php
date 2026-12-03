<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Read;

use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogReader;

final class BrandsListTool extends AbstractReadTool
{
    public function name(): string
    {
        return 'okay_brands_list';
    }

    public function description(): string
    {
        return 'List brands (id, name, url, visible). At most ' . McpCatalogReader::LIST_LIMIT . ' brands; "truncated" is true if there may be more.';
    }

    public function inputSchema(): array
    {
        return self::schema(['lang' => self::langProperty()]);
    }

    public function requiredPermissions(): array
    {
        return ['brands'];
    }

    protected function read(array $args): array
    {
        $items = $this->reader->brands($this->languageId($args));

        return ['items' => $items, 'truncated' => count($items) >= McpCatalogReader::LIST_LIMIT];
    }
}
