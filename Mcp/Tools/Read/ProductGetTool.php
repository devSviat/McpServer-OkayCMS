<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Read;

final class ProductGetTool extends AbstractReadTool
{
    public function name(): string
    {
        return 'okay_product_get';
    }

    public function description(): string
    {
        return 'Get one product card by exactly one of id, url (slug) or variant sku; hidden products are returned too. '
            . 'Includes brand, categories, variants (price in the variant currency_id, stock null = unlimited), image URLs, features and texts for the requested language.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'id' => ['type' => 'integer', 'minimum' => 1],
            'url' => ['type' => 'string', 'description' => 'Product URL slug.'],
            'sku' => ['type' => 'string', 'description' => 'SKU of any variant of the product.'],
            'lang' => self::langProperty(),
        ]);
    }

    public function requiredPermissions(): array
    {
        return ['products'];
    }

    protected function read(array $args): array
    {
        $id = self::optionalInt($args, 'id', 1);
        $url = self::optionalString($args, 'url');
        $sku = self::optionalString($args, 'sku');
        if (count(array_filter([$id, $url, $sku], static fn(mixed $value): bool => $value !== null)) !== 1) {
            throw new \InvalidArgumentException('Provide exactly one of "id", "url" or "sku"');
        }

        $card = $this->reader->product($id, $url, $sku, $this->languageId($args));
        if ($card === null) {
            throw new \InvalidArgumentException('Product not found');
        }

        return $card;
    }
}
