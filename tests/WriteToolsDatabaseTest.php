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
use Okay\Entities\BrandsEntity;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\CatalogTextsUpdateTool;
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
    private Languages $languages;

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
        $this->languages = $languages;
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

    private function texts(): CatalogTextsUpdateTool
    {
        return new CatalogTextsUpdateTool($this->writer, $this->reader, $this->audit, new NullLogger(), $this->createStub(ModuleSettings::class));
    }

    /** @return array<string, mixed> перший рядок результату */
    private function updateTexts(array $item, bool $dryRun = false, ?Principal $principal = null): array
    {
        return $this->texts()->call(['items' => [$item], 'dry_run' => $dryRun], $principal ?? $this->principal([Scope::CATALOG_WRITE]), $this->ctx())->structured['results'][0];
    }

    private function otherLanguage(): object
    {
        foreach ($this->languages->getAllLanguages() as $language) {
            if ((int) $language->id !== (int) $this->languages->getMainLanguage()->id) {
                return $language;
            }
        }
        $this->fail('для перевірки потрібні щонайменше дві мови');
    }

    private function rowIn(string $class, int $id, ?int $langId = null): object
    {
        $before = $this->languages->getLangId();
        $this->languages->setLangId($langId ?? (int) $this->languages->getMainLanguage()->id);
        try {
            $entities = $this->entities->get($class);
            if ($entities instanceof CategoriesEntity) {
                $entities->initCategories();
            }

            return $entities->get($id);
        } finally {
            $this->languages->setLangId($before);
        }
    }

    private function category(): int
    {
        return (int) $this->entities->get(CategoriesEntity::class)->add(['name' => 'Mcpwt texts', 'url' => 'mcpwt-texts', 'parent_id' => 0, 'visible' => 1, 'meta_title' => 'Old title']);
    }

    public function testCatalogTextsUpdateWritesMainLanguageOnly(): void
    {
        $id = $this->category();
        $other = $this->otherLanguage();
        $otherBefore = $this->rowIn(CategoriesEntity::class, $id, (int) $other->id);

        $result = $this->updateTexts(['entity' => 'category', 'id' => $id, 'name_h1' => 'Запчастини', 'annotation' => '<p>Коротко</p>', 'description' => '<h2>Як обрати</h2><p>Текст</p>', 'meta_title' => 'Новий title']);

        $this->assertSame('updated', $result['status'], implode('; ', $result['errors']));
        $main = $this->rowIn(CategoriesEntity::class, $id);
        $this->assertSame(['Запчастини', '<p>Коротко</p>', '<h2>Як обрати</h2><p>Текст</p>', 'Новий title'], [$main->name_h1, $main->annotation, $main->description, $main->meta_title]);
        $after = $this->rowIn(CategoriesEntity::class, $id, (int) $other->id);
        $this->assertSame([(string) $otherBefore->meta_title, (string) $otherBefore->name_h1], [(string) $after->meta_title, (string) $after->name_h1]);
    }

    public function testCatalogTextsUpdateWritesOtherLanguage(): void
    {
        $id = $this->category();
        $other = $this->otherLanguage();

        $result = $this->updateTexts(['entity' => 'category', 'id' => $id, 'lang' => (string) $other->label, 'meta_title' => 'Other title']);

        $this->assertSame('updated', $result['status'], implode('; ', $result['errors']));
        $this->assertSame('Other title', (string) $this->rowIn(CategoriesEntity::class, $id, (int) $other->id)->meta_title);
        $this->assertSame('Old title', (string) $this->rowIn(CategoriesEntity::class, $id)->meta_title);
    }

    public function testCatalogTextsUpdateSanitizesAndRefuses(): void
    {
        $id = $this->category();

        $html = $this->updateTexts(['entity' => 'category', 'id' => $id, 'description' => '<p onclick="x()">Ok</p><script>alert(1)</script>']);
        $blank = $this->updateTexts(['entity' => 'category', 'id' => $id, 'name' => '  ']);
        $feature = $this->updateTexts(['entity' => 'feature', 'id' => $id, 'name' => 'X']);
        $missing = $this->updateTexts(['entity' => 'brand', 'id' => 2_000_000_000, 'name' => 'X']);
        $nothing = $this->updateTexts(['entity' => 'category', 'id' => $id]);

        $this->assertSame('updated', $html['status'], implode('; ', $html['errors']));
        $description = (string) $this->rowIn(CategoriesEntity::class, $id)->description;
        $this->assertStringContainsString('Ok', $description);
        $this->assertStringNotContainsString('script', $description);
        $this->assertStringNotContainsString('onclick', $description);
        $this->assertSame(['error', 'error', 'error', 'error'], [$blank['status'], $feature['status'], $missing['status'], $nothing['status']]);
        $this->assertStringContainsString('not found', implode(' ', $missing['errors']));
        $this->assertSame('Mcpwt texts', (string) $this->rowIn(CategoriesEntity::class, $id)->name);
    }

    public function testCatalogTextsUpdateDryRunAndUnchanged(): void
    {
        $id = $this->category();

        $dry = $this->updateTexts(['entity' => 'category', 'id' => $id, 'meta_title' => 'Dry'], dryRun: true);
        $same = $this->updateTexts(['entity' => 'category', 'id' => $id, 'meta_title' => 'Old title']);

        $this->assertSame(['dry_run', 'unchanged'], [$dry['status'], $same['status']]);
        $this->assertSame('Old title', (string) $this->rowIn(CategoriesEntity::class, $id)->meta_title);
    }

    public function testCategoryRenameWarnsAboutFeed(): void
    {
        $id = $this->category();
        $brand = (int) $this->entities->get(BrandsEntity::class)->add(['name' => 'Mcpwt brand', 'url' => 'mcpwt-brand', 'visible' => 1]);

        $category = $this->updateTexts(['entity' => 'category', 'id' => $id, 'name' => 'Mcpwt renamed']);
        $brandRename = $this->updateTexts(['entity' => 'brand', 'id' => $brand, 'name' => 'Mcpwt brand 2']);
        $meta = $this->updateTexts(['entity' => 'category', 'id' => $id, 'meta_title' => 'T']);
        // A feed may build product_type per language, so a rename in any language can reach a feed.
        $other = $this->updateTexts(['entity' => 'category', 'id' => $id, 'lang' => $this->otherLanguage()->label, 'name' => 'Mcpwt other name']);

        $this->assertSame('updated', $category['status'], implode('; ', $category['errors']));
        $this->assertStringContainsString('product_type', (string) ($category['changes']['warning'] ?? ''));
        $this->assertSame('Mcpwt renamed', (string) $this->rowIn(CategoriesEntity::class, $id)->name);
        $this->assertSame('updated', $brandRename['status'], implode('; ', $brandRename['errors']));
        $this->assertArrayNotHasKey('warning', $brandRename['changes']);
        $this->assertArrayNotHasKey('warning', $meta['changes']);
        $this->assertSame('updated', $other['status'], implode('; ', $other['errors']));
        $this->assertStringContainsString('product_type', (string) ($other['changes']['warning'] ?? ''));
    }

    public function testCatalogTextsUpdateNeedsEntityPermission(): void
    {
        $id = $this->category();

        $result = $this->updateTexts(['entity' => 'category', 'id' => $id, 'meta_title' => 'X'], principal: new Principal(1, 1, [Scope::CATALOG_WRITE], ['products', 'brands']));

        $this->assertSame('denied', $result['status']);
        $this->assertSame('Old title', (string) $this->rowIn(CategoriesEntity::class, $id)->meta_title);
    }
}
