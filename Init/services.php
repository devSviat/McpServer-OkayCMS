<?php

namespace Okay\Modules\Sviat\McpServer;

use Aura\Sql\ExtendedPdo;
use Okay\Admin\Helpers\BackendBrandsHelper;
use Okay\Admin\Helpers\BackendCategoriesHelper;
use Okay\Admin\Helpers\BackendFeaturesHelper;
use Okay\Admin\Helpers\BackendProductsHelper;
use Okay\Admin\Helpers\BackendValidateHelper;
use Okay\Admin\Helpers\BackendVariantsHelper;
use Okay\Core\Config;
use Okay\Core\Database;
use Okay\Core\Entity\UrlUniqueValidator;
use Okay\Core\EntityFactory;
use Okay\Core\Image;
use Okay\Core\Languages;
use Okay\Core\Managers;
use Okay\Core\OkayContainer\Reference\ServiceReference as SR;
use Okay\Core\QueryFactory;
use Okay\Core\Settings;
use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogReader;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogWriter;
use Okay\Modules\Sviat\McpServer\Helpers\McpTokensHelper;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\AuthenticatorInterface;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\TokenAuthenticator;
use Okay\Modules\Sviat\McpServer\Mcp\Pipeline;
use Okay\Modules\Sviat\McpServer\Mcp\Protocol;
use Okay\Modules\Sviat\McpServer\Mcp\RateLimiter;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Read\{BrandsListTool,CategoriesTreeTool,FeaturesListTool,ProductGetTool,ProductsSearchTool,ShopInfoTool};
use Okay\Modules\Sviat\McpServer\Mcp\Tools\ToolRegistry;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\{BrandCreateTool,CategoryCreateTool,FeatureCreateTool,PricesUpdateTool,ProductsUpsertTool,TranslateTool,VisibilitySetTool};
use Psr\Log\LoggerInterface;

return [
    ModuleSettings::class => [
        'class' => ModuleSettings::class,
        'arguments' => [new SR(Settings::class)],
    ],
    McpTokensHelper::class => [
        'class' => McpTokensHelper::class,
        'arguments' => [new SR(EntityFactory::class)],
    ],
    McpAuditHelper::class => [
        'class' => McpAuditHelper::class,
        'arguments' => [new SR(EntityFactory::class), new SR(Settings::class)],
    ],
    RateLimiter::class => [
        'class' => RateLimiter::class,
        'arguments' => [new SR(QueryFactory::class), new SR(Database::class), new SR(Settings::class)],
    ],
    AuthenticatorInterface::class => [
        'class' => TokenAuthenticator::class,
        'arguments' => [
            new SR(EntityFactory::class),
            new SR(Managers::class),
        ],
    ],
    ProductsSearchTool::class => [
        'class' => ProductsSearchTool::class,
        'arguments' => [new SR(McpCatalogReader::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class)],
    ],
    ProductGetTool::class => [
        'class' => ProductGetTool::class,
        'arguments' => [new SR(McpCatalogReader::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class)],
    ],
    CategoriesTreeTool::class => [
        'class' => CategoriesTreeTool::class,
        'arguments' => [new SR(McpCatalogReader::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class)],
    ],
    BrandsListTool::class => [
        'class' => BrandsListTool::class,
        'arguments' => [new SR(McpCatalogReader::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class)],
    ],
    FeaturesListTool::class => [
        'class' => FeaturesListTool::class,
        'arguments' => [new SR(McpCatalogReader::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class)],
    ],
    ShopInfoTool::class => [
        'class' => ShopInfoTool::class,
        'arguments' => [new SR(McpCatalogReader::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class)],
    ],
    ProductsUpsertTool::class => [
        'class' => ProductsUpsertTool::class,
        'arguments' => [new SR(McpCatalogWriter::class), new SR(McpCatalogReader::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class)],
    ],
    BrandCreateTool::class => [
        'class' => BrandCreateTool::class,
        'arguments' => [new SR(McpCatalogWriter::class), new SR(McpCatalogReader::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class)],
    ],
    CategoryCreateTool::class => [
        'class' => CategoryCreateTool::class,
        'arguments' => [new SR(McpCatalogWriter::class), new SR(McpCatalogReader::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class)],
    ],
    VisibilitySetTool::class => [
        'class' => VisibilitySetTool::class,
        'arguments' => [new SR(McpCatalogWriter::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class)],
    ],
    PricesUpdateTool::class => [
        'class' => PricesUpdateTool::class,
        'arguments' => [new SR(McpCatalogWriter::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class)],
    ],
    FeatureCreateTool::class => [
        'class' => FeatureCreateTool::class,
        'arguments' => [new SR(McpCatalogWriter::class), new SR(McpCatalogReader::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class)],
    ],
    TranslateTool::class => [
        'class' => TranslateTool::class,
        'arguments' => [new SR(McpCatalogWriter::class), new SR(McpCatalogReader::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class)],
    ],
    McpCatalogReader::class => [
        'class' => McpCatalogReader::class,
        'arguments' => [new SR(EntityFactory::class), new SR(Languages::class), new SR(Config::class)],
    ],
    McpCatalogWriter::class => [
        'class' => McpCatalogWriter::class,
        'arguments' => [
            new SR(EntityFactory::class),
            new SR(Languages::class),
            new SR(ExtendedPdo::class),
            new SR(Settings::class),
            new SR(UrlUniqueValidator::class),
            new SR(McpCatalogReader::class),
            new SR(McpAuditHelper::class),
            new SR(BackendValidateHelper::class),
            new SR(BackendProductsHelper::class),
            new SR(BackendVariantsHelper::class),
            new SR(BackendFeaturesHelper::class),
            new SR(BackendBrandsHelper::class),
            new SR(BackendCategoriesHelper::class),
            new SR(LoggerInterface::class),
        ],
    ],
    ToolRegistry::class => [
        'class' => ToolRegistry::class,
        'arguments' => [[]],
        'calls' => [
            ['method' => 'add', 'arguments' => [new SR(ProductsSearchTool::class)]],
            ['method' => 'add', 'arguments' => [new SR(ProductGetTool::class)]],
            ['method' => 'add', 'arguments' => [new SR(CategoriesTreeTool::class)]],
            ['method' => 'add', 'arguments' => [new SR(BrandsListTool::class)]],
            ['method' => 'add', 'arguments' => [new SR(FeaturesListTool::class)]],
            ['method' => 'add', 'arguments' => [new SR(ShopInfoTool::class)]],
            ['method' => 'add', 'arguments' => [new SR(ProductsUpsertTool::class)]],
            ['method' => 'add', 'arguments' => [new SR(BrandCreateTool::class)]],
            ['method' => 'add', 'arguments' => [new SR(CategoryCreateTool::class)]],
            ['method' => 'add', 'arguments' => [new SR(VisibilitySetTool::class)]],
            ['method' => 'add', 'arguments' => [new SR(PricesUpdateTool::class)]],
            ['method' => 'add', 'arguments' => [new SR(FeatureCreateTool::class)]],
            ['method' => 'add', 'arguments' => [new SR(TranslateTool::class)]],
        ],
    ],
    Protocol::class => [
        'class' => Protocol::class,
        'arguments' => [
            new SR(ToolRegistry::class),
            // services.php підключається на кожному запиті магазину, а версія потрібна лише в initialize.
            static fn(): string => (string) json_decode((string) file_get_contents(__DIR__ . '/module.json'), true)['version'],
            new SR(LoggerInterface::class),
            new SR(McpAuditHelper::class),
        ],
    ],
    Pipeline::class => [
        'class' => Pipeline::class,
        'arguments' => [
            new SR(ModuleSettings::class),
            new SR(AuthenticatorInterface::class),
            new SR(McpTokensHelper::class),
            new SR(RateLimiter::class),
            new SR(Protocol::class),
            new SR(LoggerInterface::class),
        ],
    ],
];
