<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Read;

final class ProductsSearchTool extends AbstractReadTool
{
    // A far page still costs an OFFSET scan; 100000 pages of 100 cover any real catalog.
    public const int MAX_PAGE = 100000;

    public function name(): string
    {
        return 'okay_products_search';
    }

    public function description(): string
    {
        return 'Search shop products, hidden ones included. "text" is split on spaces; every word must be a substring of the product name, meta keywords or a variant SKU. '
            . 'Returns a page of items with variants (price in the variant currency_id, stock null = unlimited) and the total match count. '
            . 'Use okay_product_get for the full card.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'text' => ['type' => 'string', 'description' => 'Space-separated words; each must occur in name, meta keywords or a variant SKU.'],
            'category_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Only products linked to this category (not its subcategories).'],
            'brand_id' => ['type' => 'integer', 'minimum' => 1],
            'visible' => ['type' => 'boolean', 'description' => 'true = only visible, false = only hidden; omit for both.'],
            'page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_PAGE, 'default' => 1],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT, 'default' => self::DEFAULT_LIMIT],
            'lang' => self::langProperty(),
        ]);
    }

    public function requiredPermissions(): array
    {
        return ['products'];
    }

    protected function read(array $args): array
    {
        $page = self::optionalInt($args, 'page', 1, self::MAX_PAGE) ?? 1;
        $limit = self::optionalInt($args, 'limit', 1, self::MAX_LIMIT) ?? self::DEFAULT_LIMIT;

        $filter = array_filter([
            'text' => self::optionalString($args, 'text'),
            'category_id' => self::optionalInt($args, 'category_id', 1),
            'brand_id' => self::optionalInt($args, 'brand_id', 1),
            'visible' => self::optionalBool($args, 'visible'),
        ], static fn(mixed $value): bool => $value !== null);

        $found = $this->reader->search($filter, $page, $limit, $this->languageId($args));

        return ['items' => $found['items'], 'total' => $found['total'], 'page' => $page, 'limit' => $limit];
    }
}
