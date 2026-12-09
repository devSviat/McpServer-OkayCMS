<?php

namespace Modules\Sviat\McpServer;

use Okay\Core\OkayContainer\Reference\ServiceReference;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Read\BlogInfoTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Read\BrandsListTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Read\CatalogTextsGetTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Read\CategoriesTreeTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Read\FeaturesListTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Read\PostGetTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Read\PostsSearchTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Read\ProductGetTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Read\ProductsSearchTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Read\SeoPatternsGetTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\FeatureAliasesSetTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\ProductFixTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\FeatureValuesMergeTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\ProductSeoPatternsSetTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\SeoFilterPatternsSetTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Read\ShopInfoTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\ToolRegistry;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\BlogCategoryCreateTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\BrandCreateTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\CategoryCreateTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\FeatureCreateTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\ImageSetTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\PostUpsertTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\PostVisibilitySetTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\PricesUpdateTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\ProductsUpsertTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\CatalogTextsUpdateTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\TranslateTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\VisibilitySetTool;
use PHPUnit\Framework\TestCase;

/** Статичний контроль Init/services.php: описи сервісів читаються без контейнера й бази. */
class ReadToolsRegistrationTest extends TestCase
{
    private const array TOOLS = [
        ProductsSearchTool::class,
        ProductGetTool::class,
        CategoriesTreeTool::class,
        BrandsListTool::class,
        FeaturesListTool::class,
        ShopInfoTool::class,
        ProductsUpsertTool::class,
        BrandCreateTool::class,
        CategoryCreateTool::class,
        VisibilitySetTool::class,
        PricesUpdateTool::class,
        FeatureCreateTool::class,
        TranslateTool::class,
        BlogInfoTool::class,
        PostsSearchTool::class,
        PostGetTool::class,
        PostUpsertTool::class,
        BlogCategoryCreateTool::class,
        PostVisibilitySetTool::class,
        ImageSetTool::class,
        CatalogTextsGetTool::class,
        CatalogTextsUpdateTool::class,
        SeoPatternsGetTool::class,
        SeoFilterPatternsSetTool::class,
        ProductSeoPatternsSetTool::class,
        FeatureAliasesSetTool::class,
        ProductFixTool::class,
        FeatureValuesMergeTool::class,
    ];

    private static function services(): array
    {
        return require dirname(__DIR__, 4) . '/Okay/Modules/Sviat/McpServer/Init/services.php';
    }

    public function testRegistryAddsExactlyTheReadAndWriteTools(): void
    {
        $registry = self::services()[ToolRegistry::class];

        $added = [];
        foreach ($registry['calls'] as $call) {
            $this->assertSame('add', $call['method']);
            $this->assertCount(1, $call['arguments']);
            $this->assertInstanceOf(ServiceReference::class, $call['arguments'][0]);
            $added[] = $call['arguments'][0]->getName();
        }

        $this->assertEqualsCanonicalizing(self::TOOLS, $added);
        $this->assertCount(28, $added);
    }

    public function testEveryToolHasServiceEntryWithResolvableArguments(): void
    {
        $services = self::services();

        foreach (self::TOOLS as $tool) {
            $this->assertArrayHasKey($tool, $services);
            $this->assertSame($tool, $services[$tool]['class']);
            $this->assertTrue(class_exists($tool));
            $this->assertNotEmpty($services[$tool]['arguments']);
            foreach ($services[$tool]['arguments'] as $argument) {
                $this->assertInstanceOf(ServiceReference::class, $argument);
                $this->assertTrue(class_exists($argument->getName()) || interface_exists($argument->getName()), $argument->getName());
                $this->assertArrayHasKey($argument->getName(), $services + [
                    \Psr\Log\LoggerInterface::class => true,
                ], $argument->getName() . ' must be registered by this module or be the core logger');
            }
        }
    }

    public function testSeoPatternsGetIsACatalogReadTool(): void
    {
        $tool = new \ReflectionClass(SeoPatternsGetTool::class)->newInstanceWithoutConstructor();

        $this->assertSame('okay_seo_patterns_get', $tool->name());
        $this->assertSame('catalog:read', $tool->requiredScope());
        $this->assertSame(['kind'], $tool->inputSchema()['required']);
    }

    public function testSearchSchemaDeclaresPageUpperBound(): void
    {
        $tool = new \ReflectionClass(ProductsSearchTool::class)->newInstanceWithoutConstructor();

        $this->assertSame(100000, $tool->inputSchema()['properties']['page']['maximum']);
    }

    public function testUpsertDescriptionSaysCreatingNeedsPricesWrite(): void
    {
        $tool = new \ReflectionClass(ProductsUpsertTool::class)->newInstanceWithoutConstructor();

        $this->assertStringContainsString('Creating a product also needs prices:write', $tool->description());
        $this->assertStringContainsString('one invalid image rejects the whole item', $tool->description());
        $this->assertStringContainsString('only in the language of the call', $tool->description());
    }
}
