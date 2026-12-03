<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Auth;

final class Scope
{
    public const string CATALOG_READ = 'catalog:read';
    public const string CATALOG_WRITE = 'catalog:write';
    public const string PRICES_WRITE = 'prices:write';
    public const string STOCK_WRITE = 'stock:write';
    public const string CATALOG_PUBLISH = 'catalog:publish';

    public const array ALL = [
        self::CATALOG_READ,
        self::CATALOG_WRITE,
        self::PRICES_WRITE,
        self::STOCK_WRITE,
        self::CATALOG_PUBLISH,
    ];

    /** Базове право менеджера для scope; додаткові (brands, categories, features) перевіряє сам інструмент. */
    public const array REQUIRED_MANAGER_PERMISSION = [
        self::CATALOG_READ => 'products',
        self::CATALOG_WRITE => 'products',
        self::PRICES_WRITE => 'products',
        self::STOCK_WRITE => 'products',
        self::CATALOG_PUBLISH => 'products',
    ];

    private function __construct() {}
}
