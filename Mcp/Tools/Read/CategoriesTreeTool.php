<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Read;

final class CategoriesTreeTool extends AbstractReadTool
{
    public function name(): string
    {
        return 'okay_categories_tree';
    }

    public function description(): string
    {
        return 'Full category tree as nested items (id, name, parent_id, visible, children); visible false = hidden category.';
    }

    public function inputSchema(): array
    {
        return self::schema(['lang' => self::langProperty()]);
    }

    public function requiredPermissions(): array
    {
        return ['categories'];
    }

    protected function read(array $args): array
    {
        return ['items' => $this->reader->categoriesTree($this->languageId($args))];
    }
}
