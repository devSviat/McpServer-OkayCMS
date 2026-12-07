<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Read;

final class BlogInfoTool extends AbstractBlogReadTool
{
    public function name(): string
    {
        return 'okay_blog_info';
    }

    public function description(): string
    {
        return 'List blog categories (id, parent_id, name, url, visible; hidden ones included) and authors (id, name). '
            . 'Use the ids in okay_posts_search filters and when writing posts.';
    }

    public function inputSchema(): array
    {
        return self::schema(['lang' => self::langProperty()]);
    }

    protected function read(array $args): array
    {
        $langId = $this->languageId($args);

        return ['categories' => $this->blog->blogCategories($langId), 'authors' => $this->blog->authors($langId)];
    }
}
