<?php

namespace Modules\Sviat\McpServer;

use Aura\Sql\ExtendedPdo;
use Okay\Core\Config;
use Okay\Core\EntityFactory;
use Okay\Core\Languages;
use Okay\Core\ServiceLocator;
use Okay\Core\Settings;
use Okay\Entities\BrandsEntity;
use Okay\Entities\CategoriesEntity;
use Okay\Entities\CurrenciesEntity;
use Okay\Entities\FeaturesEntity;
use Okay\Entities\FeaturesValuesEntity;
use Okay\Entities\ImagesEntity;
use Okay\Entities\ProductsEntity;
use Okay\Entities\VariantsEntity;
use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpBlogReader;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogReader;
use Okay\Modules\Sviat\McpServer\Helpers\McpSeoPatternsReader;
use Okay\Modules\Sviat\McpServer\Mcp\AuditEntry;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\CallContext;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Read\AbstractBlogReadTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Read\BrandsListTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Read\CatalogTextsGetTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Read\CategoriesTreeTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Read\FeaturesListTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Read\ProductGetTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Read\ProductsSearchTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Read\SeoPatternsGetTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Read\ShopInfoTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\ToolInterface;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\ToolRegistry;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\ToolResult;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** Інструменти читання на живій MariaDB; фікстура живе в транзакції, що відкочується. */
class ReadToolsDatabaseTest extends TestCase
{
    private const string SKU_A = 'MCPT-SKU-A1';
    private const string SKU_B = 'MCPT-SKU-B2';
    private const string NAME = 'Mcptest widget';
    private const string URL = 'mcptest-widget';

    private ExtendedPdo $pdo;
    private string $prefix;
    private EntityFactory $entities;
    private Languages $languages;
    private McpCatalogReader $reader;
    private bool $inTransaction = false;

    private int $productId;
    private int $visibleProductId;
    private int $brandId;
    private int $categoryId;
    private int $childCategoryId;
    private int $featureId;
    private int $valueId;

    protected function setUp(): void
    {
        try {
            $locator = ServiceLocator::getInstance();
            $this->pdo = $locator->getService(ExtendedPdo::class);
            $this->prefix = (string) $locator->getService(Config::class)->get('db_prefix');
            $this->pdo->query("SELECT 1 FROM {$this->prefix}sviat__mcp_audit LIMIT 1");
            $this->pdo->query("SELECT 1 FROM {$this->prefix}sviat__mcp_read_counters LIMIT 1");
        } catch (\PDOException $e) {
            $this->markTestSkipped('немає бази або таблиць McpServer: ' . $e->getMessage());
        }
        $this->assertMatchesRegularExpression('/^[a-z0-9_]*$/i', $this->prefix);

        $this->pdo->beginTransaction();
        $this->inTransaction = true;

        $this->entities = $locator->getService(EntityFactory::class);
        $this->languages = $locator->getService(Languages::class);
        $this->reader = new McpCatalogReader(
            $this->entities,
            $this->languages,
            $locator->getService(Config::class),
            'https://shop.example',
        );
        $this->pdo->perform("DELETE FROM {$this->prefix}sviat__mcp_audit");
        $this->pdo->perform("DELETE FROM {$this->prefix}sviat__mcp_read_counters");

        $this->createFixture();
    }

    protected function tearDown(): void
    {
        if ($this->inTransaction && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        $this->inTransaction = false;
        if (isset($this->entities)) {
            $this->entities->get(CategoriesEntity::class)->initCategories();
        }
    }

    private function createFixture(): void
    {
        $this->brandId = (int) $this->entities->get(BrandsEntity::class)->add(['name' => 'Mcptest brand', 'url' => 'mcptest-brand', 'visible' => 1]);
        $this->categoryId = (int) $this->entities->get(CategoriesEntity::class)->add(['name' => 'Mcptest root', 'url' => 'mcptest-root', 'parent_id' => 0, 'visible' => 1]);
        $this->childCategoryId = (int) $this->entities->get(CategoriesEntity::class)->add(['name' => 'Mcptest child', 'url' => 'mcptest-child', 'parent_id' => $this->categoryId, 'visible' => 0]);

        $this->productId = $this->addProduct(self::NAME, self::URL, 0, $this->brandId, $this->categoryId);
        $this->visibleProductId = $this->addProduct('Mcptest other', 'mcptest-other', 1, null, $this->childCategoryId);

        $variants = $this->entities->get(VariantsEntity::class);
        $variants->add(['product_id' => $this->productId, 'sku' => self::SKU_A, 'name' => 'Small', 'price' => 10.5, 'compare_price' => 12, 'stock' => 3, 'currency_id' => 1, 'position' => 1]);
        $variants->add(['product_id' => $this->productId, 'sku' => self::SKU_B, 'name' => 'Large', 'price' => 20, 'stock' => null, 'currency_id' => 1, 'position' => 2]);
        $variants->add(['product_id' => $this->visibleProductId, 'sku' => 'MCPT-SKU-C3', 'name' => '', 'price' => 5, 'stock' => 1, 'currency_id' => 1, 'position' => 1]);

        $images = $this->entities->get(ImagesEntity::class);
        $images->add(['product_id' => $this->productId, 'filename' => 'mcptest image.jpg', 'position' => 1]);
        $images->add(['product_id' => $this->productId, 'filename' => 'https://cdn.example/a.jpg', 'position' => 2]);

        $this->featureId = (int) $this->entities->get(FeaturesEntity::class)->add(['name' => 'Mcptest colour', 'url' => 'mcptest-colour', 'visible' => 1]);
        $this->entities->get(FeaturesEntity::class)->addFeatureCategory($this->featureId, $this->categoryId);
        $this->valueId = $valueId = (int) $this->entities->get(FeaturesValuesEntity::class)->add(['feature_id' => $this->featureId, 'value' => 'Mcptest red', 'translit' => 'mcptest-red']);
        $this->entities->get(FeaturesValuesEntity::class)->addProductValue($this->productId, $valueId);

        $this->entities->get(CategoriesEntity::class)->initCategories();
    }

    private function addProduct(string $name, string $url, int $visible, ?int $brandId, int $categoryId): int
    {
        $id = (int) $this->entities->get(ProductsEntity::class)->add([
            'name' => $name,
            'url' => $url,
            'visible' => $visible,
            'brand_id' => $brandId,
            'main_category_id' => $categoryId,
            'annotation' => 'Annotation ' . $name,
            'description' => 'Description ' . $name,
            'meta_title' => 'Title ' . $name,
        ]);
        $this->entities->get(CategoriesEntity::class)->addProductCategory($id, $categoryId);

        return $id;
    }

    private function principal(): Principal
    {
        return new Principal(7, 3, ['catalog:read'], ['products', 'categories', 'brands', 'features']);
    }

    private function call(ToolInterface $tool, array $args = [], ?McpAuditHelper $audit = null): ToolResult
    {
        return $tool->call($args, $this->principal(), new CallContext('req-1', '127.0.0.1'));
    }

    private function tool(string $class, ?McpAuditHelper $audit = null): ToolInterface
    {
        $audit ??= new McpAuditHelper($this->entities, ServiceLocator::getInstance()->getService(Settings::class));

        if (is_subclass_of($class, AbstractBlogReadTool::class)) {
            $blog = new McpBlogReader($this->entities, $this->languages, ServiceLocator::getInstance()->getService(Config::class), 'https://shop.example');

            return new $class($blog, $this->reader, $audit, new NullLogger());
        }

        if ($class === SeoPatternsGetTool::class) {
            $seo = new McpSeoPatternsReader($this->entities, $this->languages, ServiceLocator::getInstance()->getService(Settings::class));

            return new $class($seo, $this->reader, $audit, new NullLogger());
        }

        return new $class($this->reader, $audit, new NullLogger());
    }

    private function search(array $args): ToolResult
    {
        return $this->call($this->tool(ProductsSearchTool::class), $args);
    }

    public function testSearchBySkuFindsProduct(): void
    {
        $result = $this->search(['text' => self::SKU_B]);

        $this->assertFalse($result->isError);
        $this->assertSame(1, $result->structured['total']);
        $this->assertSame($this->productId, $result->structured['items'][0]['id']);
        $skus = array_column($result->structured['items'][0]['variants'], 'sku');
        $this->assertSame([self::SKU_A, self::SKU_B], $skus);
    }

    public function testSearchByNameFindsProduct(): void
    {
        $result = $this->search(['text' => 'Mcptest widget']);

        $this->assertSame([$this->productId], array_column($result->structured['items'], 'id'));
    }

    public function testSearchLimitCappedAt100(): void
    {
        $result = $this->search(['limit' => 500]);

        $this->assertTrue($result->isError);
        $this->assertSame([], $result->structured);
        $this->assertStringContainsString('limit', $result->text);
    }

    public function testSearchRejectsBadPageUnknownArgumentAndWrongTypes(): void
    {
        $this->assertTrue($this->search(['page' => 0])->isError);
        $this->assertTrue($this->search(['limit' => '5'])->isError);
        $this->assertTrue($this->search(['visible' => 'yes'])->isError);
        $this->assertTrue($this->search(['text' => ''])->isError);
        $this->assertTrue($this->search(['colour' => 'red'])->isError);
    }

    public function testSearchPageHasUpperBound(): void
    {
        $tooFar = $this->search(['page' => 100001]);
        $this->assertTrue($tooFar->isError);
        $this->assertStringContainsString('"page" must be an integer between 1 and 100000', $tooFar->text);

        $this->assertFalse($this->search(['page' => 100000])->isError);
    }

    public function testSearchPaginationReportsTotalAndPage(): void
    {
        $result = $this->search(['text' => 'Mcptest', 'limit' => 1, 'page' => 2]);

        $this->assertFalse($result->isError);
        $this->assertSame(2, $result->structured['total']);
        $this->assertSame(2, $result->structured['page']);
        $this->assertSame(1, $result->structured['limit']);
        $this->assertCount(1, $result->structured['items']);
    }

    public function testSearchFilters(): void
    {
        $byCategory = $this->search(['text' => 'Mcptest', 'category_id' => $this->categoryId]);
        $this->assertSame([$this->productId], array_column($byCategory->structured['items'], 'id'));
        $this->assertSame(1, $byCategory->structured['total']);

        $byBrand = $this->search(['text' => 'Mcptest', 'brand_id' => $this->brandId]);
        $this->assertSame([$this->productId], array_column($byBrand->structured['items'], 'id'));

        $hidden = $this->search(['text' => 'Mcptest', 'visible' => false]);
        $this->assertSame([$this->productId], array_column($hidden->structured['items'], 'id'));
        $visible = $this->search(['text' => 'Mcptest', 'visible' => true]);
        $this->assertSame([$this->visibleProductId], array_column($visible->structured['items'], 'id'));
    }

    public function testHiddenProductsVisibleToReader(): void
    {
        $result = $this->search(['text' => 'Mcptest widget']);

        $this->assertSame([$this->productId], array_column($result->structured['items'], 'id'));
        $this->assertFalse($result->structured['items'][0]['visible']);

        $card = $this->call($this->tool(ProductGetTool::class), ['id' => $this->productId]);
        $this->assertFalse($card->isError);
        $this->assertFalse($card->structured['visible']);
    }

    public function testProductGetReturnsVariantsImagesFeatures(): void
    {
        $result = $this->call($this->tool(ProductGetTool::class), ['id' => $this->productId]);

        $this->assertFalse($result->isError);
        $card = $result->structured;
        $this->assertSame($this->productId, $card['id']);
        $this->assertSame(self::NAME, $card['name']);
        $this->assertSame(self::URL, $card['url']);
        $this->assertSame(['id' => $this->brandId, 'name' => 'Mcptest brand'], $card['brand']);
        $this->assertSame($this->categoryId, $card['main_category_id']);
        $this->assertSame([['id' => $this->categoryId, 'name' => 'Mcptest root']], $card['categories']);

        $this->assertCount(2, $card['variants']);
        $this->assertSame(10.5, $card['variants'][0]['price']);
        $this->assertSame(12.0, $card['variants'][0]['compare_price']);
        $this->assertSame(3, $card['variants'][0]['stock']);
        $this->assertSame(1, $card['variants'][0]['currency_id']);
        $this->assertNull($card['variants'][1]['stock']);
        $this->assertNull($card['variants'][1]['compare_price']);

        $this->assertCount(2, $card['images']);
        $this->assertStringStartsWith('https://shop.example/', $card['images'][0]);
        $this->assertStringEndsWith('/mcptest%20image.jpg', $card['images'][0]);
        $this->assertSame('https://cdn.example/a.jpg', $card['images'][1]);

        $this->assertSame([['feature_id' => $this->featureId, 'feature_name' => 'Mcptest colour', 'value_id' => $this->valueId, 'value' => 'Mcptest red']], $card['features']);
        $this->assertSame('Annotation ' . self::NAME, $card['annotation']);
        $this->assertSame('Description ' . self::NAME, $card['description']);
        $this->assertSame('Title ' . self::NAME, $card['meta_title']);
        $this->assertArrayHasKey('meta_keywords', $card);
        $this->assertArrayHasKey('meta_description', $card);
        json_encode($card, JSON_THROW_ON_ERROR);
    }

    public function testProductGetByUrlAndSkuAndNotFound(): void
    {
        $tool = $this->tool(ProductGetTool::class);

        $this->assertSame($this->productId, $this->call($tool, ['url' => self::URL])->structured['id']);
        $this->assertSame($this->productId, $this->call($tool, ['sku' => self::SKU_B])->structured['id']);

        $missing = $this->call($tool, ['sku' => 'MCPT-NO-SUCH']);
        $this->assertTrue($missing->isError);
        $this->assertStringContainsString('not found', $missing->text);

        $this->assertTrue($this->call($tool, [])->isError);
        $this->assertTrue($this->call($tool, ['id' => $this->productId, 'sku' => self::SKU_A])->isError);
    }

    public function testUnknownLangIsToolError(): void
    {
        $result = $this->call($this->tool(ProductGetTool::class), ['id' => $this->productId, 'lang' => 'xx']);

        $this->assertTrue($result->isError);
        $this->assertStringContainsString('lang', $result->text);
        $this->assertTrue($this->call($this->tool(CategoriesTreeTool::class), ['lang' => 'xx'])->isError);
    }

    public function testKnownLangResolvesAndLanguageStateIsRestored(): void
    {
        $before = $this->languages->getLangId();
        $codes = array_map(static fn(object $l): string => (string) $l->label, array_values($this->languages->getAllLanguages()));
        $other = null;
        foreach ($this->languages->getAllLanguages() as $language) {
            if ((int) $language->id !== $before) {
                $other = $language;
            }
        }
        $this->assertNotNull($other, 'для перевірки потрібні щонайменше дві мови: ' . implode(',', $codes));

        $result = $this->call($this->tool(ProductGetTool::class), ['id' => $this->productId, 'lang' => strtoupper((string) $other->label)]);

        $this->assertFalse($result->isError);
        $this->assertSame($this->productId, $result->structured['id']);
        $this->assertSame($before, $this->languages->getLangId());
        $this->assertSame((int) $other->id, $this->reader->languageId((string) $other->label));
    }

    public function testCategoriesTreeNestsChildrenAndKeepsHidden(): void
    {
        $result = $this->call($this->tool(CategoriesTreeTool::class));

        $root = null;
        foreach ($result->structured['items'] as $node) {
            if ($node['id'] === $this->categoryId) {
                $root = $node;
            }
        }
        $this->assertNotNull($root);
        $this->assertSame(0, $root['parent_id']);
        $this->assertTrue($root['visible']);
        $this->assertSame(
            [['id' => $this->childCategoryId, 'name' => 'Mcptest child', 'parent_id' => $this->categoryId, 'visible' => false, 'children' => []]],
            $root['children'],
        );
    }

    /** Пише поля сутності іншою мовою, як це робить адмінка, і повертає код цієї мови. */
    private function writeInOtherLanguage(string $class, int $id, array $fields): string
    {
        $main = $this->languages->getLangId();
        foreach ($this->languages->getAllLanguages() as $language) {
            if ((int) $language->id !== $main) {
                $this->languages->setLangId((int) $language->id);
                try {
                    $this->entities->get($class)->update($id, $fields);
                } finally {
                    $this->languages->setLangId($main);
                }

                return (string) $language->label;
            }
        }
        $this->fail('для перевірки потрібні щонайменше дві мови');
    }

    public function testCatalogTextsGetReadsCategoryAndBrandPerLanguage(): void
    {
        $this->entities->get(CategoriesEntity::class)->update($this->categoryId, ['name_h1' => 'H1 main', 'annotation' => '<p>Ann</p>', 'description' => '<p>Desc</p>', 'meta_title' => 'MT main']);
        $other = $this->writeInOtherLanguage(CategoriesEntity::class, $this->categoryId, ['name' => 'Mcptest root other', 'meta_title' => 'MT other']);
        $this->entities->get(BrandsEntity::class)->update($this->brandId, ['description' => '<p>Brand desc</p>', 'meta_description' => 'MD']);
        $tool = $this->tool(CatalogTextsGetTool::class);

        $main = $this->call($tool, ['entity' => 'category', 'id' => $this->categoryId]);
        $translated = $this->call($tool, ['entity' => 'category', 'id' => $this->categoryId, 'lang' => $other]);
        $brand = $this->call($tool, ['entity' => 'brand', 'id' => $this->brandId]);

        $this->assertFalse($main->isError, $main->text);
        $this->assertSame(
            ['entity' => 'category', 'id' => $this->categoryId, 'name' => 'Mcptest root', 'name_h1' => 'H1 main', 'annotation' => '<p>Ann</p>', 'description' => '<p>Desc</p>', 'meta_title' => 'MT main', 'meta_keywords' => '', 'meta_description' => '', 'url' => 'mcptest-root', 'visible' => true],
            $main->structured,
        );
        $this->assertSame(['Mcptest root other', 'MT other'], [$translated->structured['name'], $translated->structured['meta_title']]);
        $this->assertSame(['brand', 'Mcptest brand', '<p>Brand desc</p>', 'MD'], [$brand->structured['entity'], $brand->structured['name'], $brand->structured['description'], $brand->structured['meta_description']]);
    }

    public function testCatalogTextsGetUnknownIdOrEntity(): void
    {
        $tool = $this->tool(CatalogTextsGetTool::class);

        $missing = $this->call($tool, ['entity' => 'brand', 'id' => 2_000_000_000]);
        $feature = $this->call($tool, ['entity' => 'feature', 'id' => $this->featureId]);

        $this->assertTrue($missing->isError);
        $this->assertStringContainsString('not found', $missing->text);
        $this->assertTrue($feature->isError);
        $this->assertStringContainsString('entity', $feature->text);
        $this->assertTrue($this->call($tool, ['entity' => 'brand'])->isError);
    }

    public function testCatalogTextsGetNeedsTheEntityPermission(): void
    {
        $tool = $this->tool(CatalogTextsGetTool::class);
        $call = static fn(array $permissions, string $entity, int $id) => $tool->call(
            ['entity' => $entity, 'id' => $id],
            new Principal(7, 3, ['catalog:read'], $permissions),
            new CallContext('req-1', '127.0.0.1'),
        );

        $noCategories = $call(['products', 'brands'], 'category', $this->categoryId);
        $noBrands = $call(['products', 'categories'], 'brand', $this->brandId);

        $this->assertTrue($noCategories->isError);
        $this->assertStringContainsString('categories', $noCategories->text);
        $this->assertTrue($noBrands->isError);
        $this->assertStringContainsString('brands', $noBrands->text);
        $this->assertFalse($call(['products', 'categories'], 'category', $this->categoryId)->isError);
        $this->assertFalse($call(['products', 'brands'], 'brand', $this->brandId)->isError);
    }

    public function testBrandsAndFeaturesLists(): void
    {
        $brands = $this->call($this->tool(BrandsListTool::class))->structured;
        $this->assertContains(['id' => $this->brandId, 'name' => 'Mcptest brand', 'url' => 'mcptest-brand', 'visible' => true], $brands['items']);
        $this->assertFalse($brands['truncated']);

        $inCategory = $this->call($this->tool(FeaturesListTool::class), ['category_id' => $this->categoryId])->structured;
        $this->assertContains($this->featureId, array_column($inCategory['items'], 'id'));
        $elsewhere = $this->call($this->tool(FeaturesListTool::class), ['category_id' => $this->childCategoryId])->structured;
        $this->assertNotContains($this->featureId, array_column($elsewhere['items'], 'id'));
    }

    public function testShopInfoHasLanguagesCurrenciesAndNoSecrets(): void
    {
        $info = $this->call($this->tool(ShopInfoTool::class))->structured;

        $this->assertSame('https://shop.example', $info['base_url']);
        $this->assertNotEmpty($info['languages']);
        $this->assertCount(1, array_filter($info['languages'], static fn(array $l): bool => $l['is_main']));
        $this->assertNotEmpty($info['currencies']);
        $this->assertCount(1, array_filter($info['currencies'], static fn(array $c): bool => $c['is_main']));
        $this->assertSame(['base_url', 'languages', 'currencies'], array_keys($info));
        $this->assertSame(['id', 'code', 'name', 'is_main'], array_keys($info['languages'][0]));
        $this->assertSame(['id', 'code', 'sign', 'rate', 'is_main', 'enabled'], array_keys($info['currencies'][0]));
        foreach ($info['currencies'] as $currency) {
            $this->assertIsBool($currency['enabled']);
            $this->assertSame((bool) $this->entities->get(CurrenciesEntity::class)->get($currency['id'])->enabled, $currency['enabled']);
        }
    }

    public function testSuccessfulReadsAreCountedPerDayAndErrorsGetARow(): void
    {
        $this->search(['text' => self::SKU_A]);
        $this->call($this->tool(ShopInfoTool::class));
        $this->search(['text' => self::SKU_B]);
        $this->search(['limit' => 500]);

        $rows = $this->pdo->fetchAll("SELECT * FROM {$this->prefix}sviat__mcp_audit ORDER BY id");
        $this->assertSame(['okay_products_search'], array_column($rows, 'tool'));
        $this->assertSame(['error'], array_column($rows, 'status'));
        $this->assertNull($rows[0]['entity_type']);
        $this->assertNull($rows[0]['changes']);
        $this->assertSame('7', (string) $rows[0]['token_id']);
        $this->assertSame('req-1', $rows[0]['request_id']);

        $counters = $this->pdo->fetchAll("SELECT tool, hits, token_id FROM {$this->prefix}sviat__mcp_read_counters ORDER BY tool");
        $this->assertSame(
            [['okay_products_search', '2', '7'], ['okay_shop_info', '1', '7']],
            array_map(static fn(array $r): array => [$r['tool'], (string) $r['hits'], (string) $r['token_id']], $counters),
        );
    }

    public function testLanguageRequestWithoutConfiguredLanguagesIsToolError(): void
    {
        $languages = $this->createStub(Languages::class);
        $languages->method('getLangId')->willReturn(null);
        $reader = new McpCatalogReader($this->entities, $languages, ServiceLocator::getInstance()->getService(Config::class), 'https://shop.example');

        $this->expectException(\InvalidArgumentException::class);
        $reader->brands(3);
    }

    public function testAuditFailureDoesNotBreakRead(): void
    {
        $failing = new class ($this->entities, ServiceLocator::getInstance()->getService(Settings::class)) extends McpAuditHelper {
            public function record(?Principal $principal, string $ip, string $requestId, AuditEntry $entry): void
            {
                throw new \RuntimeException('audit down');
            }
        };

        $result = $this->call($this->tool(ProductsSearchTool::class, $failing), ['text' => self::SKU_A]);

        $this->assertFalse($result->isError);
        $this->assertSame(1, $result->structured['total']);
    }

    public function testToolMetadataAndPermissions(): void
    {
        $expected = [
            ProductsSearchTool::class => ['okay_products_search', ['products']],
            ProductGetTool::class => ['okay_product_get', ['products']],
            CategoriesTreeTool::class => ['okay_categories_tree', ['categories']],
            BrandsListTool::class => ['okay_brands_list', ['brands']],
            FeaturesListTool::class => ['okay_features_list', ['features']],
            ShopInfoTool::class => ['okay_shop_info', ['products']],
        ];
        foreach ($expected as $class => [$name, $permissions]) {
            $tool = $this->tool($class);
            $this->assertSame($name, $tool->name());
            $this->assertSame('catalog:read', $tool->requiredScope());
            $this->assertSame($permissions, $tool->requiredPermissions());
            $this->assertTrue($tool->annotations()['readOnlyHint']);
            $this->assertTrue($tool->annotations()['idempotentHint']);
            $schema = $tool->inputSchema();
            $this->assertSame('object', $schema['type']);
            $this->assertFalse($schema['additionalProperties']);
            $this->assertNotSame('', $tool->description());
        }
        $this->assertSame('{}', json_encode($this->tool(ShopInfoTool::class)->inputSchema()['properties']));
    }

    /** Модульні сервіси в тестовий контейнер не потрапляють, тож реєстр збирається за викликами add() з Init/services.php. */
    public function testServicesRegisterEightReadToolsFilteredByPermissions(): void
    {
        $services = require dirname(__DIR__, 4) . '/Okay/Modules/Sviat/McpServer/Init/services.php';
        $registry = new ToolRegistry([]);
        foreach ($services[ToolRegistry::class]['calls'] as $call) {
            $class = $call['arguments'][0]->getName();
            if (str_starts_with($class, 'Okay\\Modules\\Sviat\\McpServer\\Mcp\\Tools\\Read\\')) {
                $registry->add($this->tool($class));
            }
        }

        $all = array_map(static fn(ToolInterface $t): string => $t->name(), $registry->listFor($this->principal()));
        sort($all);
        $this->assertSame(
            ['okay_brands_list', 'okay_catalog_texts_get', 'okay_categories_tree', 'okay_features_list', 'okay_product_get', 'okay_products_search', 'okay_seo_patterns_get', 'okay_shop_info'],
            $all,
        );

        $limited = new Principal(1, 1, ['catalog:read'], ['products']);
        $names = array_map(static fn(ToolInterface $t): string => $t->name(), $registry->listFor($limited));
        sort($names);
        $this->assertSame(['okay_catalog_texts_get', 'okay_product_get', 'okay_products_search', 'okay_seo_patterns_get', 'okay_shop_info'], $names);
        $this->assertSame([], $registry->listFor(new Principal(1, 1, ['catalog:write'], ['products'])));
    }
}
