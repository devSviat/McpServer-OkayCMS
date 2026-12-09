<?php

namespace Okay\Modules\Sviat\McpServer;

use Aura\Sql\ExtendedPdo;
use Okay\Admin\Helpers\BackendBlogCategoriesHelper;
use Okay\Admin\Helpers\BackendBlogHelper;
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
use Okay\Core\OkayContainer\Reference\ParameterReference as PR;
use Okay\Core\OkayContainer\Reference\ServiceReference as SR;
use Okay\Core\QueryFactory;
use Okay\Core\ServiceLocator;
use Okay\Core\Settings;
use Okay\Core\Translit;
use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpBlogReader;
use Okay\Modules\Sviat\McpServer\Helpers\McpBlogWriter;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogFixer;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogReader;
use Okay\Modules\Sviat\McpServer\Helpers\McpSeoPatternsReader;
use Okay\Modules\Sviat\McpServer\Helpers\McpSeoPatternsWriter;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogWriter;
use Okay\Modules\Sviat\McpServer\Helpers\McpImageStore;
use Okay\Modules\Sviat\McpServer\Helpers\McpTokensHelper;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\AuthenticatorInterface;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\TokenAuthenticator;
use Okay\Modules\Sviat\McpServer\Mcp\Pipeline;
use Okay\Modules\Sviat\McpServer\Mcp\Protocol;
use Okay\Modules\Sviat\McpServer\Mcp\RateLimiter;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\ImageUrlValidator;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Read\{BlogInfoTool,BrandsListTool,CatalogTextsGetTool,CategoriesTreeTool,FeaturesListTool,PostGetTool,PostsSearchTool,ProductGetTool,ProductsSearchTool,SeoPatternsGetTool,ShopInfoTool};
use Okay\Modules\Sviat\McpServer\Mcp\Tools\ToolRegistry;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\{BlogCategoryCreateTool,BrandCreateTool,CatalogTextsUpdateTool,CategoryCreateTool,FeatureAliasesSetTool,FeatureCreateTool,FeatureValuesMergeTool,ImageSetTool,PostUpsertTool,PostVisibilitySetTool,PricesUpdateTool,ProductFixTool,ProductSeoPatternsSetTool,ProductsUpsertTool,SeoFilterPatternsSetTool,TranslateTool,VisibilitySetTool};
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
        'arguments' => [new SR(McpCatalogWriter::class), new SR(McpCatalogReader::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class), new SR(ModuleSettings::class)],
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
    CatalogTextsGetTool::class => [
        'class' => CatalogTextsGetTool::class,
        'arguments' => [new SR(McpCatalogReader::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class)],
    ],
    CatalogTextsUpdateTool::class => [
        'class' => CatalogTextsUpdateTool::class,
        'arguments' => [new SR(McpCatalogWriter::class), new SR(McpCatalogReader::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class), new SR(ModuleSettings::class)],
    ],
    TranslateTool::class => [
        'class' => TranslateTool::class,
        'arguments' => [new SR(McpCatalogWriter::class), new SR(McpCatalogReader::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class), new SR(ModuleSettings::class)],
    ],
    McpCatalogReader::class => [
        'class' => McpCatalogReader::class,
        'arguments' => [new SR(EntityFactory::class), new SR(Languages::class), new SR(Config::class)],
    ],
    BlogInfoTool::class => [
        'class' => BlogInfoTool::class,
        'arguments' => [new SR(McpBlogReader::class), new SR(McpCatalogReader::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class)],
    ],
    PostsSearchTool::class => [
        'class' => PostsSearchTool::class,
        'arguments' => [new SR(McpBlogReader::class), new SR(McpCatalogReader::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class)],
    ],
    PostGetTool::class => [
        'class' => PostGetTool::class,
        'arguments' => [new SR(McpBlogReader::class), new SR(McpCatalogReader::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class)],
    ],
    SeoPatternsGetTool::class => [
        'class' => SeoPatternsGetTool::class,
        'arguments' => [new SR(McpSeoPatternsReader::class), new SR(McpCatalogReader::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class)],
    ],
    SeoFilterPatternsSetTool::class => [
        'class' => SeoFilterPatternsSetTool::class,
        'arguments' => [new SR(McpCatalogWriter::class), new SR(McpSeoPatternsWriter::class), new SR(McpCatalogReader::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class), new SR(ModuleSettings::class)],
    ],
    ProductSeoPatternsSetTool::class => [
        'class' => ProductSeoPatternsSetTool::class,
        'arguments' => [new SR(McpCatalogWriter::class), new SR(McpSeoPatternsWriter::class), new SR(McpCatalogReader::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class), new SR(ModuleSettings::class)],
    ],
    FeatureAliasesSetTool::class => [
        'class' => FeatureAliasesSetTool::class,
        'arguments' => [new SR(McpCatalogWriter::class), new SR(McpSeoPatternsWriter::class), new SR(McpCatalogReader::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class)],
    ],
    ProductFixTool::class => [
        'class' => ProductFixTool::class,
        'arguments' => [new SR(McpCatalogWriter::class), new SR(McpCatalogFixer::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class)],
    ],
    FeatureValuesMergeTool::class => [
        'class' => FeatureValuesMergeTool::class,
        'arguments' => [new SR(McpCatalogWriter::class), new SR(McpCatalogFixer::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class)],
    ],
    McpCatalogFixer::class => [
        'class' => McpCatalogFixer::class,
        'arguments' => [
            new SR(QueryFactory::class),
            new SR(Database::class),
            new SR(McpCatalogWriter::class),
            new SR(McpAuditHelper::class),
            new SR(EntityFactory::class),
            new SR(Languages::class),
            new SR(LoggerInterface::class),
            // Посадкових «бренд + вид» на стоку нема: тоді null і попередження не буде.
            class_exists(\Okay\Helpers\BrandFeatureLandingsHelper::class)
                ? static fn(): array => array_column(ServiceLocator::getInstance()->getService(\Okay\Helpers\BrandFeatureLandingsHelper::class)->getSitemapLandings(), 'url')
                : null,
        ],
    ],
    McpSeoPatternsWriter::class => [
        'class' => McpSeoPatternsWriter::class,
        'arguments' => [new SR(EntityFactory::class), new SR(Languages::class), new SR(QueryFactory::class), new SR(Database::class), new SR(McpSeoPatternsReader::class), new SR(McpAuditHelper::class), new SR(McpCatalogWriter::class), new SR(Settings::class)],
    ],
    McpSeoPatternsReader::class => [
        'class' => McpSeoPatternsReader::class,
        'arguments' => [new SR(EntityFactory::class), new SR(Languages::class), new SR(Settings::class)],
    ],
    McpBlogReader::class => [
        'class' => McpBlogReader::class,
        'arguments' => [new SR(EntityFactory::class), new SR(Languages::class), new SR(Config::class)],
    ],
    PostUpsertTool::class => [
        'class' => PostUpsertTool::class,
        'arguments' => [new SR(McpCatalogWriter::class), new SR(McpBlogWriter::class), new SR(McpBlogReader::class), new SR(McpImageStore::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class), new SR(ModuleSettings::class)],
    ],
    PostVisibilitySetTool::class => [
        'class' => PostVisibilitySetTool::class,
        'arguments' => [new SR(McpCatalogWriter::class), new SR(McpBlogWriter::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class)],
    ],
    ImageSetTool::class => [
        'class' => ImageSetTool::class,
        'arguments' => [new SR(McpCatalogWriter::class), new SR(McpImageStore::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class)],
    ],
    BlogCategoryCreateTool::class => [
        'class' => BlogCategoryCreateTool::class,
        'arguments' => [new SR(McpCatalogWriter::class), new SR(McpBlogWriter::class), new SR(McpCatalogReader::class), new SR(McpAuditHelper::class), new SR(LoggerInterface::class)],
    ],
    McpBlogWriter::class => [
        'class' => McpBlogWriter::class,
        'arguments' => [
            new SR(EntityFactory::class),
            new SR(Languages::class),
            new SR(Settings::class),
            new SR(UrlUniqueValidator::class),
            new SR(BackendValidateHelper::class),
            new SR(BackendBlogHelper::class),
            new SR(BackendBlogCategoriesHelper::class),
            new SR(McpCatalogReader::class),
            new SR(McpAuditHelper::class),
            new SR(McpCatalogWriter::class),
            new SR(McpImageStore::class),
        ],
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
    McpImageStore::class => [
        'class' => McpImageStore::class,
        'arguments' => [
            new SR(Config::class),
            new SR(EntityFactory::class),
            new SR(Translit::class),
            new ImageUrlValidator(),
            new SR(LoggerInterface::class),
            null,
            new PR('root_dir'),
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
            ['method' => 'add', 'arguments' => [new SR(CatalogTextsGetTool::class)]],
            ['method' => 'add', 'arguments' => [new SR(CatalogTextsUpdateTool::class)]],
            ['method' => 'add', 'arguments' => [new SR(SeoPatternsGetTool::class)]],
            ['method' => 'add', 'arguments' => [new SR(SeoFilterPatternsSetTool::class)]],
            ['method' => 'add', 'arguments' => [new SR(ProductSeoPatternsSetTool::class)]],
            ['method' => 'add', 'arguments' => [new SR(FeatureAliasesSetTool::class)]],
            ['method' => 'add', 'arguments' => [new SR(ProductFixTool::class)]],
            ['method' => 'add', 'arguments' => [new SR(FeatureValuesMergeTool::class)]],
            ['method' => 'add', 'arguments' => [new SR(BlogInfoTool::class)]],
            ['method' => 'add', 'arguments' => [new SR(PostsSearchTool::class)]],
            ['method' => 'add', 'arguments' => [new SR(PostGetTool::class)]],
            ['method' => 'add', 'arguments' => [new SR(PostUpsertTool::class)]],
            ['method' => 'add', 'arguments' => [new SR(BlogCategoryCreateTool::class)]],
            ['method' => 'add', 'arguments' => [new SR(PostVisibilitySetTool::class)]],
            ['method' => 'add', 'arguments' => [new SR(ImageSetTool::class)]],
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
