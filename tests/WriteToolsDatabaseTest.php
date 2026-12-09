<?php

namespace Modules\Sviat\McpServer;

use Aura\Sql\ExtendedPdo;
use Okay\Core\Config;
use Okay\Core\EntityFactory;
use Okay\Core\Languages;
use Okay\Core\ServiceLocator;
use Okay\Core\Settings;
use Okay\Entities\CategoriesEntity;
use Okay\Entities\CurrenciesEntity;
use Okay\Entities\ProductsEntity;
use Okay\Entities\VariantsEntity;
use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogReader;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogWriter;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\CallContext;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\PricesUpdateTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\ProductsUpsertTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\VisibilitySetTool;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Okay\Modules\Sviat\McpServer\ModuleSettings;

/** Інструменти запису з реальним writer-ом; усе в транзакції, що відкочується. */
class WriteToolsDatabaseTest extends TestCase
{
    private const string SKU = 'MCPWT-SKU-1';

    private ExtendedPdo $pdo;
    private EntityFactory $entities;
    private McpCatalogWriter $writer;
    private McpAuditHelper $audit;
    private McpCatalogReader $reader;
    private int $productId;
    private int $variantId;

    protected function setUp(): void
    {
        try {
            $locator = ServiceLocator::getInstance();
            $this->pdo = $locator->getService(ExtendedPdo::class);
            $prefix = (string) $locator->getService(Config::class)->get('db_prefix');
            $this->pdo->query("SELECT 1 FROM {$prefix}sviat__mcp_audit LIMIT 1");
        } catch (\PDOException $e) {
            $this->markTestSkipped('немає бази або таблиць McpServer: ' . $e->getMessage());
        }
        $this->pdo->beginTransaction();

        $this->entities = $locator->getService(EntityFactory::class);
        $languages = $locator->getService(Languages::class);
        $this->audit = new McpAuditHelper($this->entities, $locator->getService(Settings::class));

        $services = require dirname(__DIR__, 4) . '/Okay/Modules/Sviat/McpServer/Init/services.php';
        $arguments = [];
        foreach ($services[McpCatalogWriter::class]['arguments'] as $reference) {
            $name = $reference->getName();
            $arguments[] = match ($name) {
                McpCatalogReader::class => new McpCatalogReader($this->entities, $languages, $locator->getService(Config::class), 'https://shop.example'),
                McpAuditHelper::class => $this->audit,
                default => $locator->getService($name),
            };
        }
        $this->writer = new McpCatalogWriter(...$arguments);
        $this->reader = new McpCatalogReader($this->entities, $languages, $locator->getService(Config::class), 'https://shop.example');

        $currency = (int) $this->entities->get(CurrenciesEntity::class)->getMainCurrency()->id;
        $this->productId = (int) $this->entities->get(ProductsEntity::class)->add(['name' => 'Mcpwt product', 'url' => 'mcpwt-product', 'visible' => 0]);
        $this->variantId = (int) $this->entities->get(VariantsEntity::class)->add([
            'product_id' => $this->productId, 'sku' => self::SKU, 'name' => '', 'price' => 10, 'stock' => 3, 'currency_id' => $currency, 'position' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->entities) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        if (isset($this->entities)) {
            $this->entities->get(CategoriesEntity::class)->initCategories();
        }
    }

    private function principal(array $scopes): Principal
    {
        return new Principal(1, 1, $scopes, ['products', 'brands', 'categories']);
    }

    private function ctx(): CallContext
    {
        return new CallContext('req', '127.0.0.1');
    }

    public function testCatalogWriteOnlyTokenCannotCreateProduct(): void
    {
        $tool = new ProductsUpsertTool($this->writer, $this->reader, $this->audit, new NullLogger(), $this->createStub(ModuleSettings::class));
        $principal = $this->principal([Scope::CATALOG_WRITE]);

        $category = (int) $this->entities->get(CategoriesEntity::class)->add(['name' => 'Mcpwt cat', 'url' => 'mcpwt-cat', 'parent_id' => 0, 'visible' => 1]);
        $noPrice = $tool->call(['items' => [['name' => 'Mcpwt new', 'categories' => [$category], 'variants' => [['sku' => 'MCPWT-NEW']]]]], $principal, $this->ctx());
        $withPrice = $tool->call(['items' => [['name' => 'Mcpwt new', 'variants' => [['sku' => 'MCPWT-NEW', 'price' => 5]]]]], $principal, $this->ctx());

        foreach ([$noPrice, $withPrice] as $result) {
            $this->assertSame('denied', $result->structured['results'][0]['status']);
            $this->assertSame(['creating a product requires the prices:write scope'], $result->structured['results'][0]['errors']);
        }
        $existing = $tool->call(['items' => [['variants' => [['sku' => strtolower(self::SKU)]], 'images' => ['http://cdn.example/a.jpg']]]], $principal, $this->ctx());
        $this->assertSame('error', $existing->structured['results'][0]['status']);
        $this->assertSame($this->productId, $existing->structured['results'][0]['product_id']);
        $this->assertSame([], (array) $this->entities->get(VariantsEntity::class)->find(['sku' => 'MCPWT-NEW']));
    }

    public function testPricesUpdateWritesAndStockNeedsScope(): void
    {
        $tool = new PricesUpdateTool($this->writer, $this->audit, new NullLogger());

        $denied = $tool->call(['items' => [['sku' => self::SKU, 'stock' => 9]]], $this->principal([Scope::PRICES_WRITE]), $this->ctx());
        $dry = $tool->call(['items' => [['sku' => self::SKU, 'price' => 15.5]], 'dry_run' => true], $this->principal([Scope::PRICES_WRITE]), $this->ctx());
        $this->assertSame('denied', $denied->structured['results'][0]['status']);
        $this->assertSame('dry_run', $dry->structured['results'][0]['status']);
        $this->assertEquals(10, $this->entities->get(VariantsEntity::class)->get($this->variantId)->price);

        $real = $tool->call(['items' => [['variant_id' => $this->variantId, 'price' => 15.5, 'stock' => 9]]], $this->principal([Scope::PRICES_WRITE, Scope::STOCK_WRITE]), $this->ctx());
        $this->assertSame('updated', $real->structured['results'][0]['status']);
        $this->assertSame($this->productId, $real->structured['results'][0]['product_id']);
        $variant = $this->entities->get(VariantsEntity::class)->get($this->variantId);
        $this->assertEquals(15.5, $variant->price);
        $this->assertEquals(9, $variant->stock);

        $zero = $tool->call(['items' => [['sku' => self::SKU, 'price' => 0]]], $this->principal(Scope::ALL), $this->ctx());
        $this->assertSame('error', $zero->structured['results'][0]['status']);
    }

    public function testVisibilityPublishesWhenAllowed(): void
    {
        $tool = new VisibilitySetTool($this->writer, $this->audit, new NullLogger());

        $result = $tool->call(['items' => [['entity_type' => 'product', 'id' => $this->productId, 'visible' => true]]], $this->principal([Scope::CATALOG_PUBLISH]), $this->ctx());

        $this->assertSame('updated', $result->structured['results'][0]['status']);
        $this->assertEquals(1, $this->entities->get(ProductsEntity::class)->get($this->productId)->visible);
    }
}
