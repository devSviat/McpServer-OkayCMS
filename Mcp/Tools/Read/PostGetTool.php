<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Read;

final class PostGetTool extends AbstractBlogReadTool
{
    public function name(): string
    {
        return 'okay_post_get';
    }

    public function description(): string
    {
        return 'Get one blog post by exactly one of id or url (slug); hidden posts are returned too. '
            . 'Includes texts and meta for the requested language, category_ids (main category first), author_id, image_url (null if none) '
            . 'and related_products (id, name, sku, visible) in their display order.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'id' => ['type' => 'integer', 'minimum' => 1],
            'url' => ['type' => 'string', 'description' => 'Post URL slug.'],
            'lang' => self::langProperty(),
        ]);
    }

    protected function read(array $args): array
    {
        $id = self::optionalInt($args, 'id', 1);
        $url = self::optionalString($args, 'url');
        if (($id === null) === ($url === null)) {
            throw new \InvalidArgumentException('Provide exactly one of "id" or "url"');
        }

        $card = $this->blog->post($id ?? $url, $this->languageId($args));
        if ($card === null) {
            throw new \InvalidArgumentException('Post not found');
        }

        return $card;
    }
}
