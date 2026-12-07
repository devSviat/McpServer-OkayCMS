<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Read;

final class PostsSearchTool extends AbstractBlogReadTool
{
    public const int MAX_PAGE = ProductsSearchTool::MAX_PAGE;

    public function name(): string
    {
        return 'okay_posts_search';
    }

    public function description(): string
    {
        return 'Search blog posts, hidden ones included. "text" is split on spaces; every word must be a substring of the post name or meta keywords. '
            . 'Returns a page of items (newest first) and the total match count. Use okay_post_get for the full post.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'text' => ['type' => 'string', 'description' => 'Space-separated words; each must occur in name or meta keywords.'],
            'category_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Only posts linked to this blog category.'],
            'visible' => ['type' => 'boolean', 'description' => 'true = only visible, false = only hidden; omit for both.'],
            'page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_PAGE, 'default' => 1],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT, 'default' => self::DEFAULT_LIMIT],
            'lang' => self::langProperty(),
        ]);
    }

    protected function read(array $args): array
    {
        $page = self::optionalInt($args, 'page', 1, self::MAX_PAGE) ?? 1;
        $limit = self::optionalInt($args, 'limit', 1, self::MAX_LIMIT) ?? self::DEFAULT_LIMIT;

        $filter = array_filter([
            'text' => self::optionalString($args, 'text'),
            'category_id' => self::optionalInt($args, 'category_id', 1),
            'visible' => self::optionalBool($args, 'visible'),
        ], static fn(mixed $value): bool => $value !== null);

        $found = $this->blog->posts($filter + ['page' => $page, 'limit' => $limit], $this->languageId($args));

        return ['items' => $found['items'], 'total' => $found['total'], 'page' => $page, 'limit' => $limit];
    }
}
