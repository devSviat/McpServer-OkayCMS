<?php

namespace Modules\Sviat\McpServer;

use Aura\Sql\ExtendedPdo;
use Okay\Admin\Helpers\BackendFeaturesHelper;
use Okay\Admin\Helpers\BackendVariantsHelper;
use Okay\Core\Config;
use Okay\Core\EntityFactory;
use Okay\Core\Languages;
use Okay\Core\Modules\Extender\ExtenderFacade;
use Okay\Core\Modules\Extender\ExtensionInterface;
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
use Okay\Modules\Sviat\McpServer\Entities\McpImageSourcesEntity;
use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogReader;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogWriter;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ItemResult;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ProductInput;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\VariantInput;
use Okay\Core\Translit;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\CallContext;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\CategoryCreateTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\FeatureCreateTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\TranslateTool;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Okay\Modules\Sviat\McpServer\ModuleSettings;

/**
 * Запис-злиття на живій MariaDB. Фікстура й усі записи живуть у транзакції тесту, що
 * відкочується; writer усередині чужої транзакції працює через SAVEPOINT.
 */
class CatalogWriterDatabaseTest extends TestCase
{
    private const string SKU_A = 'MCPW-SKU-A';
    private const string SKU_B = 'MCPW-SKU-B';
    private const string SKU_OTHER = 'MCPW-SKU-Q';
    private const string REMOTE_IMAGE = 'https://cdn.example/mcpw-two.jpg';

    private ExtendedPdo $pdo;
    private string $prefix;
    private EntityFactory $entities;
    private Languages $languages;
    private McpCatalogWriter $writer;
    private bool $inTransaction = false;

    private int $productId;
    private int $otherProductId;
    private int $brandId;
    private int $categoryOne;
    private int $categoryTwo;
    private int $categoryThree;
    private int $colourId;
    private int $sizeId;
    private int $redValueId;
    private int $materialId;
    private int $oakValueId;
    private int $currencyId;

    protected function setUp(): void
    {
        try {
            $locator = ServiceLocator::getInstance();
            $this->pdo = $locator->getService(ExtendedPdo::class);
            $this->prefix = (string) $locator->getService(Config::class)->get('db_prefix');
            $this->pdo->query("SELECT 1 FROM {$this->prefix}sviat__mcp_audit LIMIT 1");
        } catch (\PDOException $e) {
            $this->markTestSkipped('немає бази або таблиць McpServer: ' . $e->getMessage());
        }
        $this->assertMatchesRegularExpression('/^[a-z0-9_]*$/i', $this->prefix);

        $this->pdo->beginTransaction();
        $this->inTransaction = true;

        $this->entities = $locator->getService(EntityFactory::class);
        $this->languages = $locator->getService(Languages::class);
        $this->writer = $this->writerFromServices($locator);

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

    /** Сервіси модуля в тестах не реєструються, тож аргументи — ті самі, що в Init/services.php. */
    /** @param array<class-string, object> $overrides */
    private function writerFromServices(ServiceLocator $locator, ?int $lockTimeoutSeconds = null, array $overrides = []): McpCatalogWriter
    {
        $services = require dirname(__DIR__, 4) . '/Okay/Modules/Sviat/McpServer/Init/services.php';
        $arguments = [];
        foreach ($services[McpCatalogWriter::class]['arguments'] as $reference) {
            $name = $reference->getName();
            $arguments[] = $overrides[$name] ?? match ($name) {
                McpCatalogReader::class => new McpCatalogReader($this->entities, $this->languages, $locator->getService(Config::class), 'https://shop.example'),
                McpAuditHelper::class => new McpAuditHelper($this->entities, $locator->getService(Settings::class)),
                default => $locator->getService($name),
            };
        }

        if ($lockTimeoutSeconds !== null) {
            $arguments[] = $lockTimeoutSeconds;
        }

        return new McpCatalogWriter(...$arguments);
    }

    private function createFixture(): void
    {
        $this->currencyId = (int) $this->entities->get(CurrenciesEntity::class)->getMainCurrency()->id;
        $this->brandId = (int) $this->entities->get(BrandsEntity::class)->add(['name' => 'Mcpw brand', 'url' => 'mcpw-brand', 'visible' => 1]);
        $categories = $this->entities->get(CategoriesEntity::class);
        $this->categoryOne = (int) $categories->add(['name' => 'Mcpw cat one', 'url' => 'mcpw-cat-one', 'parent_id' => 0, 'visible' => 1]);
        $this->categoryTwo = (int) $categories->add(['name' => 'Mcpw cat two', 'url' => 'mcpw-cat-two', 'parent_id' => 0, 'visible' => 1]);
        $this->categoryThree = (int) $categories->add(['name' => 'Mcpw cat three', 'url' => 'mcpw-cat-three', 'parent_id' => 0, 'visible' => 1]);

        $products = $this->entities->get(ProductsEntity::class);
        $this->productId = (int) $products->add([
            'name' => 'Mcpw product', 'url' => 'mcpw-product', 'visible' => 1, 'brand_id' => $this->brandId,
            'main_category_id' => $this->categoryOne, 'annotation' => 'Old annotation', 'description' => 'Old description',
        ]);
        $categories->addProductCategory($this->productId, $this->categoryOne, 0);
        $categories->addProductCategory($this->productId, $this->categoryTwo, 1);

        $this->otherProductId = (int) $products->add([
            'name' => 'Mcpw other', 'url' => 'mcpw-other', 'visible' => 1, 'main_category_id' => $this->categoryOne,
        ]);
        $categories->addProductCategory($this->otherProductId, $this->categoryOne, 0);

        $variants = $this->entities->get(VariantsEntity::class);
        $variants->add(['product_id' => $this->productId, 'sku' => self::SKU_A, 'name' => 'Small', 'price' => 10, 'compare_price' => 12, 'stock' => 3, 'currency_id' => $this->currencyId, 'position' => 1]);
        $variants->add(['product_id' => $this->productId, 'sku' => self::SKU_B, 'name' => 'Large', 'price' => 20, 'stock' => null, 'currency_id' => $this->currencyId, 'position' => 2]);
        $variants->add(['product_id' => $this->otherProductId, 'sku' => self::SKU_OTHER, 'name' => '', 'price' => 7, 'stock' => 1, 'currency_id' => $this->currencyId, 'position' => 1]);

        $images = $this->entities->get(ImagesEntity::class);
        $firstImage = (int) $images->add(['product_id' => $this->productId, 'filename' => 'mcpw-one.jpg', 'position' => 1]);
        $images->add(['product_id' => $this->productId, 'filename' => self::REMOTE_IMAGE, 'position' => 2]);
        $images->add(['product_id' => $this->productId, 'filename' => 'mcpw-three.jpg', 'position' => 3]);
        $products->update($this->productId, ['main_image_id' => $firstImage]);

        $features = $this->entities->get(FeaturesEntity::class);
        $this->colourId = (int) $features->add(['name' => 'Mcpw colour', 'url' => 'mcpw-colour', 'visible' => 1]);
        $this->sizeId = (int) $features->add(['name' => 'Mcpw size', 'url' => 'mcpw-size', 'visible' => 1]);
        $values = $this->entities->get(FeaturesValuesEntity::class);
        $this->redValueId = (int) $values->add(['feature_id' => $this->colourId, 'value' => 'Mcpw red']);
        $xlValueId = (int) $values->add(['feature_id' => $this->sizeId, 'value' => 'Mcpw XL']);
        $values->addProductValue($this->productId, $this->redValueId);
        $values->addProductValue($this->productId, $xlValueId);
        $values->addProductValue($this->otherProductId, $this->redValueId);
        $this->materialId = (int) $features->add(['name' => 'Mcpw material', 'url' => 'mcpw-material', 'visible' => 1]);
        $this->oakValueId = (int) $values->add(['feature_id' => $this->materialId, 'value' => 'Mcpw oak']);
        $values->addProductValue($this->otherProductId, $this->oakValueId);
        foreach ([$this->colourId, $this->sizeId, $this->materialId] as $featureId) {
            $features->addFeatureCategory($featureId, $this->categoryOne);
            $features->addFeatureCategory($featureId, $this->categoryTwo);
        }

        $categories->initCategories();
    }

    /**
     * @param list<int|string> $categories
     * @param list<VariantInput> $variants
     * @param list<string> $images
     * @param list<array{feature_id:int, value:string}> $features
     */
    private function input(
        ?int $productId = null,
        ?string $name = null,
        ?string $description = null,
        ?int $brandId = null,
        ?string $brandName = null,
        array $categories = [],
        int|string|null $mainCategory = null,
        array $variants = [],
        array $images = [],
        array $features = [],
        ?string $lang = null,
        ?string $annotation = null,
    ): ProductInput {
        return new ProductInput(
            $productId, $name, $annotation, $description, null, null, null, $brandId, $brandName,
            $categories, $mainCategory, $variants, $images, $features, $lang,
        );
    }

    private function variant(string $sku, ?float $price = null, ?string $name = null, bool $stockProvided = false, ?int $stock = null, ?float $comparePrice = null): VariantInput
    {
        return new VariantInput($sku, $name, $price, $comparePrice, $stockProvided, $stock, null);
    }

    /** @return array<string, mixed> */
    private function snapshot(int $productId): array
    {
        $p = $this->prefix;

        return [
            'product' => $this->rows("SELECT main_category_id, main_image_id, brand_id, visible, url FROM {$p}products WHERE id = ?", [$productId]),
            'variants' => $this->rows("SELECT id, sku, price, compare_price, stock, currency_id, position FROM {$p}variants WHERE product_id = ? ORDER BY id", [$productId]),
            'variant_names' => $this->rows("SELECT lv.variant_id, lv.lang_id, lv.name FROM {$p}lang_variants lv JOIN {$p}variants v ON v.id = lv.variant_id WHERE v.product_id = ? ORDER BY lv.variant_id, lv.lang_id", [$productId]),
            'images' => $this->rows("SELECT id, filename, position FROM {$p}images WHERE product_id = ? ORDER BY id", [$productId]),
            'features' => $this->rows("SELECT value_id FROM {$p}products_features_values WHERE product_id = ? ORDER BY value_id", [$productId]),
            'categories' => $this->rows("SELECT category_id, position FROM {$p}products_categories WHERE product_id = ? ORDER BY category_id", [$productId]),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql, array $params = []): array
    {
        return $this->pdo->fetchAll($sql, $params);
    }

    private function scalar(string $sql, array $params = []): mixed
    {
        return $this->pdo->fetchValue($sql, $params);
    }

    /** @return array<string, string> */
    private function tableChecksums(): array
    {
        $sums = [];
        foreach (['products', 'lang_products', 'variants', 'lang_variants', 'images', 'products_features_values', 'products_categories', 'features_values', 'lang_features_values', 'brands', 'categories', 'router_cache'] as $table) {
            $columns = array_map(
                static fn(string $column): string => "COALESCE(`$column`, '<null>')",
                $this->pdo->fetchCol("SHOW COLUMNS FROM {$this->prefix}{$table}"),
            );
            $row = "CRC32(CONCAT_WS('|', " . implode(', ', $columns) . '))';
            // Рахується в базі: цілі таблиці магазину в пам'ять PHP не влазять.
            $sums[$table] = implode(':', $this->rows("SELECT COUNT(*) AS n, COALESCE(SUM($row), 0) AS s, COALESCE(BIT_XOR($row), 0) AS x FROM {$this->prefix}{$table}")[0]);
        }

        return $sums;
    }

    private function assertOk(ItemResult $result, string $status): void
    {
        $this->assertSame([], $result->errors, 'errors: ' . implode('; ', $result->errors));
        $this->assertSame($status, $result->status);
    }

    private function nonMainLanguage(): object
    {
        $main = (int) $this->languages->getMainLanguage()->id;
        foreach ($this->languages->getAllLanguages() as $language) {
            if ((int) $language->id !== $main) {
                return $language;
            }
        }
        $this->fail('стенд має мати принаймні дві мови');
    }

    public function testUpdateDescriptionOnlyKeepsAllCollections(): void
    {
        $before = $this->snapshot($this->productId);
        $this->assertCount(2, $before['variants']);
        $this->assertCount(3, $before['images']);
        $this->assertCount(2, $before['features']);
        $this->assertCount(2, $before['categories']);

        $result = $this->writer->upsert(0, $this->input(productId: $this->productId, description: '<p>New description</p>'), false);

        $this->assertOk($result, ItemResult::UPDATED);
        $this->assertSame($this->productId, $result->productId);
        $this->assertSame($before, $this->snapshot($this->productId));
        $this->assertSame('<p>New description</p>', $this->scalar("SELECT description FROM {$this->prefix}lang_products WHERE product_id = ? AND lang_id = ?", [$this->productId, $this->languages->getLangId()]));
        $this->assertSame(['description'], array_keys($result->changes));
    }

    public function testNewVariantAddedOthersUntouched(): void
    {
        $before = $this->snapshot($this->productId);

        $result = $this->writer->upsert(0, $this->input(variants: [
            $this->variant(strtolower(self::SKU_A)),
            $this->variant('MCPW-SKU-C', price: 30.0, name: 'Huge'),
        ]), false);

        $this->assertOk($result, ItemResult::UPDATED);
        $this->assertSame($this->productId, $result->productId);
        $after = $this->snapshot($this->productId);
        $this->assertCount(3, $after['variants']);
        $byId = array_column($after['variants'], null, 'id');
        foreach ($before['variants'] as $old) {
            $this->assertArrayHasKey($old['id'], $byId);
            $kept = $byId[$old['id']];
            unset($kept['position'], $old['position']);
            $this->assertSame($old, $kept);
        }
        $new = $this->rows("SELECT sku, price, stock, product_id FROM {$this->prefix}variants WHERE sku = 'MCPW-SKU-C'");
        $this->assertSame([['sku' => 'MCPW-SKU-C', 'price' => '30.00', 'stock' => 0, 'product_id' => $this->productId]], $new);
        $this->assertSame($before['images'], $after['images']);
        $this->assertSame($before['features'], $after['features']);
        $this->assertSame($before['categories'], $after['categories']);
    }

    public function testExistingVariantUpdatesOnlyProvidedFieldsAndKeepsSku(): void
    {
        $result = $this->writer->upsert(0, $this->input(variants: [$this->variant('mcpw-sku-a', price: 11.5)]), false);

        $this->assertOk($result, ItemResult::UPDATED);
        $row = $this->rows("SELECT sku, price, compare_price, stock FROM {$this->prefix}variants WHERE product_id = ? AND sku = ?", [$this->productId, self::SKU_A]);
        $this->assertSame([['sku' => self::SKU_A, 'price' => '11.50', 'compare_price' => '12.00', 'stock' => 3]], $row);
        $this->assertSame('20.00', $this->scalar("SELECT price FROM {$this->prefix}variants WHERE sku = ?", [self::SKU_B]));
    }

    public function testExistingImageUrlNotDuplicated(): void
    {
        $before = $this->snapshot($this->productId);

        $result = $this->writer->upsert(0, $this->input(productId: $this->productId, images: [self::REMOTE_IMAGE, 'https://cdn.example/mcpw-four.jpg']), false);

        $this->assertOk($result, ItemResult::UPDATED);
        $after = $this->snapshot($this->productId);
        $this->assertCount(4, $after['images']);
        $this->assertSame($before['images'], array_slice($after['images'], 0, 3));
        $added = $after['images'][3];
        $this->assertSame('https://cdn.example/mcpw-four.jpg', $added['filename']);
        $this->assertGreaterThan(max(array_column($before['images'], 'position')), $added['position']);
        $this->assertSame($before['product'], $after['product']);
    }

    /** Image::downloadImage of both cores swaps the URL in images.filename for a unique local name. */
    private function simulateCoreDownload(string $url, string $localName): void
    {
        $this->pdo->perform("UPDATE {$this->prefix}images SET filename = :local WHERE filename = :url OR filename = :encoded", [
            'local' => $localName, 'url' => $url, 'encoded' => rawurlencode($url),
        ]);
    }

    public function testRepeatedImageUrlIsRecognisedAfterTheCoreRenamedTheDownload(): void
    {
        $url = 'https://cdn.example/mcpw/800/600.jpg';
        $this->assertOk($this->writer->upsert(0, $this->input(productId: $this->otherProductId, images: [$url]), false), ItemResult::UPDATED);
        $this->simulateCoreDownload($url, '600_4.jpg');
        $before = $this->snapshot($this->otherProductId);

        $again = $this->writer->upsert(0, $this->input(productId: $this->otherProductId, images: [$url, 'HTTPS://CDN.example:443/mcpw/800/600.jpg']), false);
        $dry = $this->writer->upsert(0, $this->input(productId: $this->otherProductId, images: [$url]), true);

        $this->assertSame([ItemResult::UNCHANGED, ItemResult::UNCHANGED], [$again->status, $dry->status], json_encode([$again, $dry]));
        $this->assertSame($before, $this->snapshot($this->otherProductId));

        $sources = $this->entities->get(McpImageSourcesEntity::class);
        $source = $sources->findOne(['product_id' => $this->otherProductId]);
        $this->assertSame([$url, (int) $before['images'][0]['id']], [$source->url, (int) $source->image_id]);
        $sources->delete([(int) $source->id]);
        $this->assertSame(0, (int) $sources->count(['product_id' => $this->otherProductId]));
    }

    public function testDifferentImageWithAnExistingFileNameIsStillAdded(): void
    {
        $this->entities->get(ImagesEntity::class)->add(['product_id' => $this->otherProductId, 'filename' => '600.jpg', 'position' => 1]);
        $this->assertOk($this->writer->upsert(0, $this->input(productId: $this->otherProductId, images: ['https://cdn.example/mcpw/1/600.jpg']), false), ItemResult::UPDATED);
        $this->simulateCoreDownload('https://cdn.example/mcpw/1/600.jpg', '600_1.jpg');

        $result = $this->writer->upsert(0, $this->input(productId: $this->otherProductId, images: ['https://cdn.example/mcpw/2/600.jpg']), false);

        $this->assertOk($result, ItemResult::UPDATED);
        $this->assertSame(
            ['600.jpg', '600_1.jpg', 'https://cdn.example/mcpw/2/600.jpg'],
            array_column($this->snapshot($this->otherProductId)['images'], 'filename'),
        );
    }

    public function testFirstImageBecomesMainWhenProductHadNone(): void
    {
        $result = $this->writer->upsert(0, $this->input(productId: $this->otherProductId, images: ['https://cdn.example/mcpw-q.jpg']), false);

        $this->assertOk($result, ItemResult::UPDATED);
        $imageId = $this->scalar("SELECT id FROM {$this->prefix}images WHERE product_id = ?", [$this->otherProductId]);
        $this->assertSame($imageId, $this->scalar("SELECT main_image_id FROM {$this->prefix}products WHERE id = ?", [$this->otherProductId]));
    }

    public function testFeatureValueSetWithoutRenamingSharedValue(): void
    {
        $before = $this->snapshot($this->productId)['features'];

        $result = $this->writer->upsert(0, $this->input(productId: $this->productId, features: [['feature_id' => $this->materialId, 'value' => 'MCPW OAK']]), false);

        $this->assertOk($result, ItemResult::UPDATED);
        $this->assertSame('Mcpw oak', $this->scalar("SELECT value FROM {$this->prefix}lang_features_values WHERE feature_value_id = ? AND lang_id = ?", [$this->oakValueId, $this->languages->getLangId()]));
        $this->assertSame([['value_id' => $this->redValueId], ['value_id' => $this->oakValueId]], $this->rows("SELECT value_id FROM {$this->prefix}products_features_values WHERE product_id = ? ORDER BY value_id", [$this->otherProductId]));
        $expected = [...array_column($before, 'value_id'), $this->oakValueId];
        sort($expected);
        $this->assertSame($expected, array_column($this->snapshot($this->productId)['features'], 'value_id'));
    }

    public function testFeatureWithValueIsUnchangedForSameTextAndErrorForOther(): void
    {
        $before = $this->snapshot($this->productId);

        $same = $this->writer->upsert(0, $this->input(productId: $this->productId, features: [['feature_id' => $this->colourId, 'value' => ' mcpw RED ']]), false);
        $other = $this->writer->upsert(1, $this->input(productId: $this->productId, description: 'Changed', features: [['feature_id' => $this->colourId, 'value' => 'Mcpw blue']]), false);

        $this->assertOk($same, ItemResult::UNCHANGED);
        $this->assertSame(ItemResult::ERROR, $other->status);
        $this->assertStringContainsString('already has value(s) "Mcpw red"', implode(' ', $other->errors));
        $this->assertSame($before, $this->snapshot($this->productId));
        $this->assertSame('Old description', $this->scalar("SELECT description FROM {$this->prefix}lang_products WHERE product_id = ? AND lang_id = ?", [$this->productId, $this->languages->getLangId()]));
        $this->assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM {$this->prefix}lang_features_values WHERE value = 'Mcpw blue'"));
    }

    public function testFeatureValueZeroIsRejectedUpFront(): void
    {
        $result = $this->writer->upsert(0, $this->input(productId: $this->productId, features: [['feature_id' => $this->materialId, 'value' => '0']]), false);

        $this->assertSame(ItemResult::ERROR, $result->status);
        $this->assertSame(['features[0].value: "0" is not accepted by the shop'], $result->errors);
    }

    public function testUntranslatedFeatureValueKeptWhenAnotherFeatureIsSet(): void
    {
        $weightId = (int) $this->entities->get(FeaturesEntity::class)->add(['name' => 'Mcpw weight', 'url' => 'mcpw-weight', 'visible' => 1]);
        $heavyId = (int) $this->entities->get(FeaturesValuesEntity::class)->add(['feature_id' => $weightId, 'value' => 'Mcpw heavy']);
        $this->entities->get(FeaturesValuesEntity::class)->addProductValue($this->productId, $heavyId);
        $this->pdo->perform("DELETE FROM {$this->prefix}lang_features_values WHERE feature_value_id = :id AND lang_id = :lang", ['id' => $heavyId, 'lang' => $this->languages->getLangId()]);
        $before = array_column($this->snapshot($this->productId)['features'], 'value_id');

        $result = $this->writer->upsert(0, $this->input(productId: $this->productId, features: [['feature_id' => $this->materialId, 'value' => 'Mcpw pine']]), false);

        $this->assertOk($result, ItemResult::UPDATED);
        $after = array_column($this->snapshot($this->productId)['features'], 'value_id');
        $this->assertContains($heavyId, $after);
        $this->assertSame([], array_diff($before, $after));
        $this->assertCount(count($before) + 1, $after);
    }

    public function testPriceMustBePositiveOnEveryPath(): void
    {
        $upsert = $this->writer->upsert(0, $this->input(variants: [$this->variant(self::SKU_A, price: 0.0)]), false);
        $direct = $this->writer->updateVariant(null, self::SKU_A, 0.0, null, false, null, false);
        $noOldPrice = $this->writer->updateVariant(null, self::SKU_A, null, 0.0, false, null, false);

        $this->assertSame(ItemResult::ERROR, $upsert->status);
        $this->assertStringContainsString('price', implode(' ', $upsert->errors));
        $this->assertSame(ItemResult::ERROR, $direct->status);
        $this->assertOk($noOldPrice, ItemResult::UPDATED);
        $this->assertSame([['price' => '10.00', 'compare_price' => '0.00']], $this->rows("SELECT price, compare_price FROM {$this->prefix}variants WHERE sku = ?", [self::SKU_A]));
    }

    public function testVariantExtendersReceiveFullProduct(): void
    {
        RecordingVariantsExtender::register();
        RecordingVariantsExtender::$products = [];

        $this->assertOk($this->writer->upsert(0, $this->input(variants: [$this->variant(self::SKU_A, price: 14.0)]), false), ItemResult::UPDATED);
        $this->assertOk($this->writer->updateVariant(null, self::SKU_B, null, null, true, 7, false), ItemResult::UPDATED);
        $products = RecordingVariantsExtender::$products;
        RecordingVariantsExtender::$products = null;

        $this->assertCount(2, $products);
        foreach ($products as $product) {
            $this->assertSame($this->productId, (int) $product->id);
            $this->assertTrue(property_exists($product, 'visible'));
            $this->assertSame(1, (int) $product->visible);
        }
        $this->assertSame([['sku' => self::SKU_A, 'price' => '14.00'], ['sku' => self::SKU_B, 'price' => '20.00']], $this->rows("SELECT sku, price FROM {$this->prefix}variants WHERE product_id = ? ORDER BY sku", [$this->productId]));
    }

    public function testBusyCatalogIsItemErrorAndWritesNothing(): void
    {
        $config = ServiceLocator::getInstance()->getService(Config::class);
        $other = new ExtendedPdo(
            $config->get('db_driver') . ':host=' . $config->get('db_server') . ';dbname=' . $config->get('db_name') . ';charset=' . $config->get('db_charset'),
            (string) $config->get('db_user'),
            (string) $config->get('db_password'),
        );
        $this->assertSame(1, (int) $other->fetchValue("SELECT GET_LOCK(CONCAT(DATABASE(), '.sviat_mcp_write'), 1)"));
        $writer = $this->writerFromServices(ServiceLocator::getInstance(), 1);
        $sums = $this->tableChecksums();

        try {
            $results = [
                $writer->upsert(0, $this->input(productId: $this->productId, description: 'Busy'), false),
                $writer->upsert(1, $this->input(name: 'Mcpw busy', categories: [$this->categoryOne], variants: [$this->variant('MCPW-BUSY', price: 1.0)]), false),
                $writer->createBrand('Mcpw busy brand', null, false),
                $writer->setVisibility('product', $this->productId, false, false),
                $writer->updateVariant(null, self::SKU_A, 30.0, null, false, null, false),
            ];
        } finally {
            $other->fetchValue("SELECT RELEASE_LOCK(CONCAT(DATABASE(), '.sviat_mcp_write'))");
        }

        foreach ($results as $result) {
            $this->assertSame(ItemResult::ERROR, $result->status);
            $this->assertSame(['catalog is busy, retry'], $result->errors);
        }
        $this->assertSame($sums, $this->tableChecksums());
        $this->assertOk($writer->upsert(0, $this->input(productId: $this->productId, description: 'Free'), false), ItemResult::UPDATED);
    }

    public function testFailedLockReleaseIsLoggedAndNeverMasksTheItemResult(): void
    {
        $pdo = $this->pdo;
        $failingRelease = $this->createStub(ExtendedPdo::class);
        $failingRelease->method('fetchValue')->willReturnCallback(static function (string $sql, array $values = []) use ($pdo) {
            $result = $pdo->fetchValue($sql, $values);
            if (str_contains($sql, 'RELEASE_LOCK')) {
                throw new \PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
            }
            return $result;
        });
        $failingRelease->method('inTransaction')->willReturnCallback(static fn(): bool => $pdo->inTransaction());
        $failingRelease->method('exec')->willReturnCallback(static fn(string $sql): int|false => $pdo->exec($sql));
        $logged = [];
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(static function (string|\Stringable $message) use (&$logged): void {
            $logged[] = (string) $message;
        });
        $writer = $this->writerFromServices(ServiceLocator::getInstance(), overrides: [ExtendedPdo::class => $failingRelease, LoggerInterface::class => $logger]);

        $committed = $writer->upsert(0, $this->input(productId: $this->productId, description: 'Released anyway'), false);
        $rejected = $writer->upsert(1, $this->input(variants: [$this->variant(self::SKU_A, price: 0.0)]), false);

        $this->assertOk($committed, ItemResult::UPDATED);
        $this->assertSame('Released anyway', $this->scalar("SELECT description FROM {$this->prefix}lang_products WHERE product_id = ? AND lang_id = ?", [$this->productId, $this->languages->getLangId()]));
        $this->assertSame(ItemResult::ERROR, $rejected->status);
        $this->assertStringContainsString('price', implode(' ', $rejected->errors));
        $this->assertNotContains('internal error while writing; nothing was saved', $rejected->errors);
        $this->assertCount(2, $logged);
        $this->assertStringContainsString('lock', $logged[0]);
        $this->assertStringContainsString('gone away', $logged[0]);
    }

    public function testCategoriesAddedAndMainChangesOnlyExplicitly(): void
    {
        $result = $this->writer->upsert(0, $this->input(productId: $this->productId, categories: ['mcpw CAT three']), false);

        $this->assertOk($result, ItemResult::UPDATED);
        $linked = array_map('intval', array_column($this->rows("SELECT category_id FROM {$this->prefix}products_categories WHERE product_id = ? ORDER BY position", [$this->productId]), 'category_id'));
        $this->assertSame([$this->categoryOne, $this->categoryTwo, $this->categoryThree], $linked);
        $this->assertSame($this->categoryOne, $this->scalar("SELECT main_category_id FROM {$this->prefix}products WHERE id = ?", [$this->productId]));

        $result = $this->writer->upsert(0, $this->input(productId: $this->productId, mainCategory: $this->categoryTwo), false);

        $this->assertOk($result, ItemResult::UPDATED);
        $this->assertSame($this->categoryTwo, $this->scalar("SELECT main_category_id FROM {$this->prefix}products WHERE id = ?", [$this->productId]));
        $this->assertSame(3, (int) $this->scalar("SELECT COUNT(*) FROM {$this->prefix}products_categories WHERE product_id = ?", [$this->productId]));
    }

    public function testCategoryChangeDropsCachedProductRoute(): void
    {
        $url = (string) $this->scalar("SELECT url FROM {$this->prefix}products WHERE id = ?", [$this->productId]);
        $this->pdo->perform("INSERT INTO {$this->prefix}router_cache (url, slug_url, type) VALUES (:url, :slug, 'product')", ['url' => $url, 'slug' => 'old-category/' . $url]);

        $result = $this->writer->upsert(0, $this->input(productId: $this->productId, mainCategory: $this->categoryTwo), false);

        $this->assertOk($result, ItemResult::UPDATED);
        $this->assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM {$this->prefix}router_cache WHERE type = 'product' AND url = ?", [$url]));
    }

    public function testCreateIsHidden(): void
    {
        $result = $this->writer->upsert(3, $this->input(
            name: 'Mcpw created thing',
            brandName: 'MCPW BRAND',
            categories: [$this->categoryTwo],
            variants: [$this->variant('MCPW-NEW-1', price: 5.0, name: 'One')],
            images: ['https://cdn.example/mcpw-new.jpg'],
            features: [['feature_id' => $this->colourId, 'value' => 'Mcpw red']],
        ), false);

        $this->assertOk($result, ItemResult::CREATED);
        $this->assertSame(3, $result->index);
        $product = $this->rows("SELECT id, visible, url, brand_id, main_category_id FROM {$this->prefix}products WHERE id = ?", [$result->productId])[0];
        $this->assertSame(0, $product['visible']);
        $this->assertSame('mcpw-created-thing', $product['url']);
        $this->assertSame($this->brandId, $product['brand_id']);
        $this->assertSame($this->categoryTwo, $product['main_category_id']);
        $snapshot = $this->snapshot($result->productId);
        $this->assertSame('MCPW-NEW-1', $snapshot['variants'][0]['sku']);
        $this->assertSame('5.00', $snapshot['variants'][0]['price']);
        $this->assertSame('https://cdn.example/mcpw-new.jpg', $snapshot['images'][0]['filename']);
        $this->assertSame($snapshot['images'][0]['id'], $snapshot['product'][0]['main_image_id']);
        $this->assertSame([['value_id' => $this->redValueId]], $snapshot['features']);
    }

    public function testCreateUrlIsUniqueLikeAdmin(): void
    {
        $result = $this->writer->upsert(0, $this->input(name: 'Mcpw product', categories: [$this->categoryOne], variants: [$this->variant('MCPW-NEW-U', price: 1.0)]), false);

        $this->assertOk($result, ItemResult::CREATED);
        $this->assertSame('mcpw-product-2', $this->scalar("SELECT url FROM {$this->prefix}products WHERE id = ?", [$result->productId]));
    }

    public function testCreateRequiresPositivePrice(): void
    {
        $withoutPrice = $this->writer->upsert(0, $this->input(name: 'Mcpw free', categories: [$this->categoryOne], variants: [$this->variant('MCPW-FREE')]), false);
        $zero = $this->writer->upsert(1, $this->input(name: 'Mcpw free', categories: [$this->categoryOne], variants: [$this->variant('MCPW-FREE', price: 0.0)]), false);

        foreach ([$withoutPrice, $zero] as $result) {
            $this->assertSame(ItemResult::ERROR, $result->status);
            $this->assertNull($result->productId);
            $this->assertStringContainsString('price', implode(' ', $result->errors));
        }
        $this->assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM {$this->prefix}variants WHERE sku = 'MCPW-FREE'"));
        $this->assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM {$this->prefix}products WHERE url LIKE 'mcpw-free%'"));
    }

    public function testCreateStockDefaultsToZero(): void
    {
        $result = $this->writer->upsert(0, $this->input(name: 'Mcpw stock', categories: [$this->categoryOne], variants: [
            $this->variant('MCPW-ST-1', price: 3.0),
            $this->variant('MCPW-ST-2', price: 3.0, stockProvided: true, stock: null),
        ]), false);

        $this->assertOk($result, ItemResult::CREATED);
        $stocks = $this->rows("SELECT sku, stock FROM {$this->prefix}variants WHERE product_id = ? ORDER BY sku", [$result->productId]);
        $this->assertSame([['sku' => 'MCPW-ST-1', 'stock' => 0], ['sku' => 'MCPW-ST-2', 'stock' => null]], $stocks);
    }

    public function testUnknownBrandIsError(): void
    {
        $brandsBefore = (int) $this->scalar("SELECT COUNT(*) FROM {$this->prefix}brands");

        $result = $this->writer->upsert(0, $this->input(name: 'Mcpw nobrand', brandName: 'Mcpw no such brand', categories: [$this->categoryOne], variants: [$this->variant('MCPW-NB', price: 2.0)]), false);
        $unknownCategory = $this->writer->upsert(1, $this->input(productId: $this->productId, description: 'x', categories: [$this->categoryOne, 'Mcpw no such category']), false);

        $this->assertSame(ItemResult::ERROR, $result->status);
        $this->assertStringContainsString('brand', implode(' ', $result->errors));
        $this->assertSame($brandsBefore, (int) $this->scalar("SELECT COUNT(*) FROM {$this->prefix}brands"));
        $this->assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM {$this->prefix}lang_brands WHERE name = 'Mcpw no such brand'"));
        $this->assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM {$this->prefix}variants WHERE sku = 'MCPW-NB'"));

        $this->assertSame(ItemResult::ERROR, $unknownCategory->status);
        $this->assertSame('Old description', $this->scalar("SELECT description FROM {$this->prefix}lang_products WHERE product_id = ? AND lang_id = ?", [$this->productId, $this->languages->getLangId()]));
    }

    public function testSkuConflictAcrossProductsIsError(): void
    {
        $before = [$this->snapshot($this->productId), $this->snapshot($this->otherProductId)];

        $twoProducts = $this->writer->upsert(0, $this->input(variants: [$this->variant(self::SKU_A, price: 1.0), $this->variant(self::SKU_OTHER, price: 1.0)]), false);
        $wrongOwner = $this->writer->upsert(1, $this->input(productId: $this->otherProductId, variants: [$this->variant(self::SKU_A, price: 1.0)]), false);

        $this->entities->get(VariantsEntity::class)->add(['product_id' => $this->otherProductId, 'sku' => 'mcpw-sku-b', 'price' => 1, 'currency_id' => $this->currencyId]);
        $duplicated = $this->writer->upsert(2, $this->input(variants: [$this->variant(self::SKU_B, price: 1.0)]), false);

        foreach ([$twoProducts, $wrongOwner, $duplicated] as $result) {
            $this->assertSame(ItemResult::ERROR, $result->status);
            $this->assertNotSame([], $result->errors);
        }
        $this->assertSame('10.00', $this->scalar("SELECT price FROM {$this->prefix}variants WHERE sku = ? AND product_id = ?", [self::SKU_A, $this->productId]));
        $this->assertSame($before[0], $this->snapshot($this->productId));
    }

    public function testUnknownProductIdIsErrorNotCreate(): void
    {
        $missing = (int) $this->scalar("SELECT MAX(id) FROM {$this->prefix}products") + 1000;

        $result = $this->writer->upsert(0, $this->input(productId: $missing, name: 'Mcpw ghost', categories: [$this->categoryOne], variants: [$this->variant('MCPW-GHOST', price: 1.0)]), false);

        $this->assertSame(ItemResult::ERROR, $result->status);
        $this->assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM {$this->prefix}variants WHERE sku = 'MCPW-GHOST'"));
    }

    public function testDryRunWritesNothing(): void
    {
        $sums = $this->tableChecksums();

        $update = $this->writer->upsert(0, $this->input(
            productId: $this->productId,
            description: 'Dry description',
            categories: [$this->categoryThree],
            variants: [$this->variant(self::SKU_A, price: 99.0), $this->variant('MCPW-DRY', price: 4.0)],
            images: ['https://cdn.example/mcpw-dry.jpg'],
            features: [['feature_id' => $this->materialId, 'value' => 'Mcpw dry']],
        ), true);
        $create = $this->writer->upsert(1, $this->input(name: 'Mcpw dry new', categories: [$this->categoryOne], variants: [$this->variant('MCPW-DRY-NEW', price: 4.0)]), true);
        $brand = $this->writer->createBrand('Mcpw dry brand', null, true);
        $category = $this->writer->createCategory('Mcpw dry category', null, null, true);
        $visibility = $this->writer->setVisibility('product', $this->productId, false, true);
        $price = $this->writer->updateVariant(null, self::SKU_B, 25.0, null, true, 5, true);

        foreach ([$update, $create, $brand, $category, $visibility, $price] as $result) {
            $this->assertOk($result, ItemResult::DRY_RUN);
            $this->assertNotSame([], $result->changes);
        }
        $this->assertSame(['before' => 'Old description', 'after' => 'Dry description'], $update->changes['description']);
        $this->assertSame($sums, $this->tableChecksums());
    }

    public function testRepeatedUpsertIsIdempotent(): void
    {
        $input = $this->input(
            productId: $this->productId,
            name: 'Mcpw product renamed',
            description: 'Same description',
            brandId: $this->brandId,
            categories: [$this->categoryThree],
            mainCategory: $this->categoryOne,
            variants: [$this->variant(self::SKU_A, price: 15.0, name: 'Small', stockProvided: true, stock: 4), $this->variant('MCPW-IDEM', price: 6.0)],
            images: ['https://cdn.example/mcpw-idem.jpg', self::REMOTE_IMAGE],
            features: [['feature_id' => $this->materialId, 'value' => 'Mcpw green'], ['feature_id' => $this->sizeId, 'value' => 'Mcpw XL']],
        );

        $first = $this->writer->upsert(0, $input, false);
        $afterFirst = $this->snapshot($this->productId);
        $sums = $this->tableChecksums();
        $second = $this->writer->upsert(0, $input, false);

        $this->assertOk($first, ItemResult::UPDATED);
        $this->assertOk($second, ItemResult::UNCHANGED);
        $this->assertSame([], $second->changes);
        $this->assertSame($afterFirst, $this->snapshot($this->productId));
        $this->assertSame($sums, $this->tableChecksums());
    }

    public function testCreateWithNonDefaultLangFillsDefaultLanguage(): void
    {
        $other = $this->nonMainLanguage();
        $mainId = (int) $this->languages->getMainLanguage()->id;
        $langBefore = $this->languages->getLangId();

        $result = $this->writer->upsert(0, $this->input(
            name: 'Mcpw lang product',
            description: 'Lang description',
            categories: ['Mcpw cat one'],
            variants: [$this->variant('MCPW-LANG', price: 9.0, name: 'Lang variant')],
            lang: strtoupper((string) $other->label),
        ), false);

        $this->assertOk($result, ItemResult::CREATED);
        $this->assertSame($langBefore, $this->languages->getLangId());
        foreach ([$mainId, (int) $other->id] as $langId) {
            $row = $this->rows("SELECT name, description FROM {$this->prefix}lang_products WHERE product_id = ? AND lang_id = ?", [$result->productId, $langId]);
            $this->assertSame([['name' => 'Mcpw lang product', 'description' => 'Lang description']], $row, "lang_id $langId");
        }
        $this->assertSame('Mcpw lang product', $this->scalar("SELECT name FROM {$this->prefix}products WHERE id = ?", [$result->productId]));
    }

    public function testUpdateWithLangWritesOnlyThatLanguage(): void
    {
        $other = $this->nonMainLanguage();
        $mainId = (int) $this->languages->getMainLanguage()->id;
        $mainBefore = $this->rows("SELECT name, description FROM {$this->prefix}lang_products WHERE product_id = ? AND lang_id = ?", [$this->productId, $mainId]);

        $result = $this->writer->upsert(0, $this->input(productId: $this->productId, description: 'Translated', lang: (string) $other->label), false);

        $this->assertOk($result, ItemResult::UPDATED);
        $this->assertSame('Translated', $this->scalar("SELECT description FROM {$this->prefix}lang_products WHERE product_id = ? AND lang_id = ?", [$this->productId, (int) $other->id]));
        $this->assertSame($mainBefore, $this->rows("SELECT name, description FROM {$this->prefix}lang_products WHERE product_id = ? AND lang_id = ?", [$this->productId, $mainId]));
    }

    public function testUnknownLangIsError(): void
    {
        $result = $this->writer->upsert(0, $this->input(productId: $this->productId, description: 'x', lang: 'xx'), false);

        $this->assertSame(ItemResult::ERROR, $result->status);
        $this->assertStringContainsString('lang', implode(' ', $result->errors));
    }

    public function testBrandCreatedByWriterIsFoundByNameInTheSameProcess(): void
    {
        $before = $this->writer->upsert(0, $this->input(productId: $this->productId, brandName: 'Mcpw later brand'), false);
        $created = $this->writer->createBrand('Mcpw later brand', null, false);
        $after = $this->writer->upsert(1, $this->input(productId: $this->productId, brandName: 'mcpw later brand'), false);

        $this->assertSame(ItemResult::ERROR, $before->status);
        $this->assertOk($created, ItemResult::CREATED);
        $this->assertOk($after, ItemResult::UPDATED);
        $this->assertSame($created->productId, (int) $this->scalar("SELECT brand_id FROM {$this->prefix}products WHERE id = ?", [$this->productId]));
    }

    public function testCachedBrandMatchIsConfirmedAndRefreshedWhenTheBrandChanged(): void
    {
        $brands = $this->entities->get(BrandsEntity::class);
        $first = $this->writer->upsert(0, $this->input(productId: $this->productId, brandName: 'Mcpw brand'), false);
        $brands->update($this->brandId, ['name' => 'Mcpw renamed brand']);
        $replacement = (int) $brands->add(['name' => 'Mcpw brand', 'url' => 'mcpw-brand-two', 'visible' => 1]);
        $outside = (int) $brands->add(['name' => 'Mcpw outside brand', 'url' => 'mcpw-outside-brand', 'visible' => 1]);

        $renamed = $this->writer->upsert(1, $this->input(productId: $this->productId, brandName: 'Mcpw brand'), false);
        $brandOfProduct = (int) $this->scalar("SELECT brand_id FROM {$this->prefix}products WHERE id = ?", [$this->productId]);
        $added = $this->writer->upsert(2, $this->input(productId: $this->productId, brandName: 'Mcpw outside brand'), false);

        $this->assertOk($first, ItemResult::UNCHANGED);
        $this->assertOk($renamed, ItemResult::UPDATED);
        $this->assertSame($replacement, $brandOfProduct, 'кешований збіг перевіряється в базі');
        $this->assertOk($added, ItemResult::UPDATED);
        $this->assertSame($outside, (int) $this->scalar("SELECT brand_id FROM {$this->prefix}products WHERE id = ?", [$this->productId]));
    }

    public function testCreateBrandHiddenAndDuplicateIsError(): void
    {
        $created = $this->writer->createBrand('Mcpw new brand', null, false);
        $duplicate = $this->writer->createBrand('MCPW BRAND', null, false);

        $this->assertOk($created, ItemResult::CREATED);
        $this->assertSame([['visible' => 0, 'url' => 'mcpw-new-brand']], $this->rows("SELECT visible, url FROM {$this->prefix}brands WHERE id = ?", [$created->productId]));
        $this->assertSame(ItemResult::ERROR, $duplicate->status);
        $this->assertSame($this->brandId, $duplicate->productId);
    }

    public function testCreateCategoryHiddenUnderParentAndDuplicateIsError(): void
    {
        $created = $this->writer->createCategory('Mcpw sub', $this->categoryOne, null, false);
        $duplicate = $this->writer->createCategory('mcpw sub', $this->categoryOne, null, false);
        $missingParent = $this->writer->createCategory('Mcpw orphan', 999999999, null, false);

        $this->assertOk($created, ItemResult::CREATED);
        $this->assertSame([['visible' => 0, 'parent_id' => $this->categoryOne, 'url' => 'mcpw-sub']], $this->rows("SELECT visible, parent_id, url FROM {$this->prefix}categories WHERE id = ?", [$created->productId]));
        $this->assertSame(ItemResult::ERROR, $duplicate->status);
        $this->assertSame($created->productId, $duplicate->productId);
        $this->assertSame(ItemResult::ERROR, $missingParent->status);
    }

    public function testSetVisibility(): void
    {
        $hidden = $this->writer->setVisibility('product', $this->productId, false, false);
        $brand = $this->writer->setVisibility('brand', $this->brandId, false, false);
        $again = $this->writer->setVisibility('brand', $this->brandId, false, false);
        $bad = $this->writer->setVisibility('order', 1, true, false);
        $missing = $this->writer->setVisibility('category', 999999999, true, false);

        $this->assertOk($hidden, ItemResult::UPDATED);
        $this->assertSame(0, $this->scalar("SELECT visible FROM {$this->prefix}products WHERE id = ?", [$this->productId]));
        $this->assertOk($brand, ItemResult::UPDATED);
        $this->assertSame(0, $this->scalar("SELECT visible FROM {$this->prefix}brands WHERE id = ?", [$this->brandId]));
        $this->assertOk($again, ItemResult::UNCHANGED);
        $this->assertSame(ItemResult::ERROR, $bad->status);
        $this->assertSame(ItemResult::ERROR, $missing->status);
    }

    public function testUpdateVariantBySkuOrId(): void
    {
        $bySku = $this->writer->updateVariant(null, 'mcpw-sku-b', 21.0, null, true, 2, false);
        $variantId = (int) $this->scalar("SELECT id FROM {$this->prefix}variants WHERE sku = ?", [self::SKU_A]);
        $byId = $this->writer->updateVariant($variantId, null, null, 13.0, false, null, false);

        $this->assertOk($bySku, ItemResult::UPDATED);
        $this->assertSame([['price' => '21.00', 'stock' => 2, 'sku' => self::SKU_B]], $this->rows("SELECT price, stock, sku FROM {$this->prefix}variants WHERE sku = ?", [self::SKU_B]));
        $this->assertOk($byId, ItemResult::UPDATED);
        $this->assertSame([['price' => '10.00', 'compare_price' => '13.00', 'stock' => 3]], $this->rows("SELECT price, compare_price, stock FROM {$this->prefix}variants WHERE id = ?", [$variantId]));

        $this->entities->get(VariantsEntity::class)->add(['product_id' => $this->otherProductId, 'sku' => 'MCPW-SKU-b', 'price' => 1, 'currency_id' => $this->currencyId]);
        $ambiguous = $this->writer->updateVariant(null, self::SKU_B, 30.0, null, false, null, false);
        $this->assertSame(ItemResult::ERROR, $ambiguous->status);
        $this->assertSame('21.00', $this->scalar("SELECT price FROM {$this->prefix}variants WHERE sku = ? AND product_id = ?", [self::SKU_B, $this->productId]));
    }

    /** @return list<int> */
    private function linkedCategories(int $featureId): array
    {
        return array_map('intval', $this->pdo->fetchCol("SELECT category_id FROM {$this->prefix}categories_features WHERE feature_id = ? ORDER BY category_id", [$featureId]));
    }

    /** @return array{0: int, 1: int} */
    private function countryFeature(): array
    {
        $features = $this->entities->get(FeaturesEntity::class);
        $countryId = (int) $features->add(['name' => 'Mcpw country', 'url' => 'mcpwcountry', 'visible' => 1]);
        $features->addFeatureCategory($countryId, $this->categoryOne);
        $valueId = (int) $this->entities->get(FeaturesValuesEntity::class)->add(['feature_id' => $countryId, 'value' => 'Mcpw Франція', 'translit' => 'mcpwfra']);

        return [$countryId, $valueId];
    }

    private function valuesOf(int $featureId): int
    {
        return (int) $this->scalar("SELECT COUNT(*) FROM {$this->prefix}features_values WHERE feature_id = ?", [$featureId]);
    }

    public function testExistingValueWithCustomTranslitIsReusedInAnyCase(): void
    {
        [$countryId, $valueId] = $this->countryFeature();

        $exact = $this->writer->upsert(0, $this->input(productId: $this->productId, features: [['feature_id' => $countryId, 'value' => 'Mcpw Франція']]), false);
        $otherCase = $this->writer->upsert(1, $this->input(productId: $this->otherProductId, features: [['feature_id' => $countryId, 'value' => ' mcpw ФРАНЦІЯ ']]), false);

        $this->assertOk($exact, ItemResult::UPDATED);
        $this->assertOk($otherCase, ItemResult::UPDATED);
        $this->assertSame(1, $this->valuesOf($countryId));
        foreach ([$this->productId, $this->otherProductId] as $productId) {
            $this->assertContains(['value_id' => $valueId], $this->snapshot($productId)['features']);
        }
        $this->assertSame(['before' => null, 'after' => ['value' => 'Mcpw Франція', 'value_id' => $valueId]], $exact->changes['features[' . $countryId . ']']);
        $this->assertSame(
            [['value' => 'Mcpw Франція', 'translit' => 'mcpwfra']],
            $this->rows("SELECT value, translit FROM {$this->prefix}lang_features_values WHERE feature_value_id = ? AND lang_id = ?", [$valueId, $this->languages->getLangId()]),
        );
    }

    public function testNewValueHasNoIdInChanges(): void
    {
        [$countryId] = $this->countryFeature();

        $result = $this->writer->upsert(0, $this->input(productId: $this->productId, features: [['feature_id' => $countryId, 'value' => 'Mcpw Італія']]), false);

        $this->assertOk($result, ItemResult::UPDATED);
        $this->assertSame(['before' => null, 'after' => ['value' => 'Mcpw Італія', 'value_id' => null]], $result->changes['features[' . $countryId . ']']);
    }

    public function testResolvedValueLinkedToAnotherIdIsRolledBack(): void
    {
        [$countryId, $valueId] = $this->countryFeature();
        $otherValueId = (int) $this->entities->get(FeaturesValuesEntity::class)->add(['feature_id' => $countryId, 'value' => 'Mcpw Іспанія']);
        $before = $this->snapshot($this->productId);
        $beforeOther = $this->snapshot($this->otherProductId);

        RelinkingFeaturesExtender::register();
        RelinkingFeaturesExtender::$swap = [$countryId, $otherValueId];
        try {
            $updated = $this->writer->upsert(0, $this->input(productId: $this->productId, features: [['feature_id' => $countryId, 'value' => 'Mcpw Франція']]), false);
            $created = $this->writer->upsert(1, $this->input(name: 'Mcpw relinked', categories: [$this->categoryOne], variants: [$this->variant('MCPW-RELINK-1', price: 5.0)], features: [['feature_id' => $countryId, 'value' => 'mcpw франція']]), false);
        } finally {
            RelinkingFeaturesExtender::$swap = null;
        }

        $this->assertSame(ItemResult::ERROR, $updated->status);
        $this->assertStringContainsString('features[' . $countryId . ']', implode(' ', $updated->errors));
        $this->assertSame($before, $this->snapshot($this->productId));
        $this->assertSame(ItemResult::ERROR, $created->status);
        $this->assertStringContainsString('features[' . $countryId . ']', implode(' ', $created->errors));
        $this->assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM {$this->prefix}variants WHERE sku = 'MCPW-RELINK-1'"));
        $this->assertSame($beforeOther, $this->snapshot($this->otherProductId));
        $this->assertNotSame($valueId, $otherValueId);
    }

    public function testValueResolvedInCurrentThenMainLanguage(): void
    {
        [$countryId, $valueId] = $this->countryFeature();
        $other = $this->nonMainLanguage();
        $this->pdo->perform(
            "UPDATE {$this->prefix}lang_features_values SET value = 'Mcpw France' WHERE feature_value_id = :id AND lang_id = :lang",
            ['id' => $valueId, 'lang' => (int) $other->id],
        );
        $texts = $this->rows("SELECT lang_id, value, translit FROM {$this->prefix}lang_features_values WHERE feature_value_id = ? ORDER BY lang_id", [$valueId]);

        $current = $this->writer->upsert(0, $this->input(productId: $this->productId, features: [['feature_id' => $countryId, 'value' => 'mcpw FRANCE']], lang: (string) $other->label), false);
        $main = $this->writer->upsert(1, $this->input(productId: $this->otherProductId, features: [['feature_id' => $countryId, 'value' => 'Mcpw Франція']], lang: (string) $other->label), false);
        $again = $this->writer->upsert(2, $this->input(productId: $this->productId, features: [['feature_id' => $countryId, 'value' => 'Mcpw Франція']], lang: (string) $other->label), false);

        $this->assertOk($current, ItemResult::UPDATED);
        $this->assertOk($main, ItemResult::UPDATED);
        $this->assertOk($again, ItemResult::UNCHANGED);
        $this->assertSame(1, $this->valuesOf($countryId));
        $this->assertSame($texts, $this->rows("SELECT lang_id, value, translit FROM {$this->prefix}lang_features_values WHERE feature_value_id = ? ORDER BY lang_id", [$valueId]));
    }

    /** Те, що робить «Застосувати» в картці товару: форма несе лише характеристики основної категорії. */
    private function adminSave(int $productId): void
    {
        $helper = ServiceLocator::getInstance()->getService(BackendFeaturesHelper::class);
        $categories = $this->entities->get(CategoriesEntity::class);
        $productCategories = [];
        foreach ($this->rows("SELECT category_id FROM {$this->prefix}products_categories WHERE product_id = ? ORDER BY position", [$productId]) as $row) {
            $productCategories[] = $categories->get((int) $row['category_id']);
        }
        $product = $this->entities->get(ProductsEntity::class)->get($productId);
        $current = $helper->findProductFeaturesValues($product);

        $ids = [];
        $texts = [];
        foreach ($helper->findCategoryFeatures($productCategories, []) as $feature) {
            foreach ($current[$feature->id] ?? [] as $value) {
                $ids[$feature->id][] = $value->id;
                $texts[$feature->id][] = $value->value;
            }
        }
        $helper->updateProductFeatures($product, $ids, $texts, [], [], $productCategories);
    }

    public function testUnlinkedFeatureIsLinkedToMainCategoryAndSurvivesAdminSave(): void
    {
        $features = $this->entities->get(FeaturesEntity::class);
        $weightId = (int) $features->add(['name' => 'Mcpw weight', 'url' => 'mcpwweight', 'visible' => 1]);
        $heavyId = (int) $this->entities->get(FeaturesValuesEntity::class)->add(['feature_id' => $weightId, 'value' => 'Mcpw heavy']);

        // Контроль: значення непривʼязаної характеристики збереження адмінки стирає.
        $this->entities->get(FeaturesValuesEntity::class)->addProductValue($this->otherProductId, $heavyId);
        $this->adminSave($this->otherProductId);
        $this->assertNotContains(['value_id' => $heavyId], $this->snapshot($this->otherProductId)['features']);

        $dry = $this->writer->upsert(0, $this->input(productId: $this->productId, features: [['feature_id' => $weightId, 'value' => 'Mcpw heavy']]), true, true);
        $this->assertOk($dry, ItemResult::DRY_RUN);
        $this->assertSame(['before' => null, 'after' => $this->categoryOne], $dry->changes['categories_features[' . $weightId . ']']);
        $this->assertSame([], $this->linkedCategories($weightId));

        $result = $this->writer->upsert(0, $this->input(productId: $this->productId, features: [['feature_id' => $weightId, 'value' => 'Mcpw heavy']]), false, true);

        $this->assertOk($result, ItemResult::UPDATED);
        $this->assertSame(['before' => null, 'after' => $this->categoryOne], $result->changes['categories_features[' . $weightId . ']']);
        $this->assertSame([$this->categoryOne], $this->linkedCategories($weightId));
        $before = $this->snapshot($this->productId)['features'];
        $this->assertContains(['value_id' => $heavyId], $before);

        $this->adminSave($this->productId);

        $this->assertSame($before, $this->snapshot($this->productId)['features']);
    }

    public function testUnlinkedFeatureWithoutFeaturesPermissionIsError(): void
    {
        $weightId = (int) $this->entities->get(FeaturesEntity::class)->add(['name' => 'Mcpw weight', 'url' => 'mcpwweight', 'visible' => 1]);
        $before = $this->snapshot($this->productId);

        $update = $this->writer->upsert(0, $this->input(productId: $this->productId, features: [['feature_id' => $weightId, 'value' => 'Mcpw heavy']]), false);
        $create = $this->writer->upsert(1, $this->input(name: 'Mcpw unlinked', categories: [$this->categoryThree], variants: [$this->variant('MCPW-UNL', price: 2.0)], features: [['feature_id' => $this->colourId, 'value' => 'Mcpw red']]), false);

        $this->assertSame(ItemResult::ERROR, $update->status);
        $this->assertSame([sprintf('features: feature %d is not linked to category %d (the main category of the product); linking it needs the manager permission "features"', $weightId, $this->categoryOne)], $update->errors);
        $this->assertSame(ItemResult::ERROR, $create->status);
        $this->assertStringContainsString(sprintf('feature %d is not linked to category %d', $this->colourId, $this->categoryThree), implode(' ', $create->errors));
        $this->assertSame($before, $this->snapshot($this->productId));
        $this->assertSame([], $this->linkedCategories($weightId));
        $this->assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM {$this->prefix}variants WHERE sku = 'MCPW-UNL'"));
    }

    public function testCreateLinksFeatureToNewMainCategoryWhenAllowed(): void
    {
        $result = $this->writer->upsert(0, $this->input(name: 'Mcpw linked', categories: [$this->categoryThree], variants: [$this->variant('MCPW-LNK', price: 2.0)], features: [['feature_id' => $this->colourId, 'value' => 'Mcpw red']]), false, true);

        $this->assertOk($result, ItemResult::CREATED);
        $this->assertSame([$this->categoryOne, $this->categoryTwo, $this->categoryThree], $this->linkedCategories($this->colourId));
        $this->assertSame([['value_id' => $this->redValueId]], $this->snapshot($result->productId)['features']);
    }

    public function testCreateCategoryCopiesParentFeaturesOnlyWhenAsked(): void
    {
        $copied = $this->writer->createCategory('Mcpw sub copy', $this->categoryOne, null, false, true);
        $plain = $this->writer->createCategory('Mcpw sub plain', $this->categoryOne, null, false, false);
        $dry = $this->writer->createCategory('Mcpw sub dry', $this->categoryOne, null, true, true);

        $this->assertOk($copied, ItemResult::CREATED);
        $expected = [$this->colourId, $this->sizeId, $this->materialId];
        sort($expected);
        $this->assertSame(['before' => null, 'after' => $expected], $copied->changes['features']);
        foreach ($expected as $featureId) {
            $this->assertContains($copied->productId, $this->linkedCategories($featureId));
        }
        $this->assertOk($plain, ItemResult::CREATED);
        $this->assertArrayNotHasKey('features', $plain->changes);
        $this->assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM {$this->prefix}categories_features WHERE category_id = ?", [$plain->productId]));
        $this->assertOk($dry, ItemResult::DRY_RUN);
        $this->assertSame(['before' => null, 'after' => $expected], $dry->changes['features']);
    }

    public function testCreateFeatureHiddenFromFilterDedupedAndLinkedMergeOnly(): void
    {
        $featuresBefore = (int) $this->scalar("SELECT COUNT(*) FROM {$this->prefix}features");

        $dry = $this->writer->createFeature('Mcpw voltage', [$this->categoryOne], null, true);
        $this->assertOk($dry, ItemResult::DRY_RUN);
        $this->assertSame($featuresBefore, (int) $this->scalar("SELECT COUNT(*) FROM {$this->prefix}features"));

        $created = $this->writer->createFeature('Mcpw voltage', [$this->categoryOne], null, false);
        $this->assertOk($created, ItemResult::CREATED);
        $this->assertSame(
            [['in_filter' => 0, 'visible' => 1, 'show_in_product' => 1, 'url' => 'mcpwvoltage']],
            $this->rows("SELECT in_filter, visible, show_in_product, url FROM {$this->prefix}features WHERE id = ?", [$created->productId]),
        );
        $this->assertSame([$this->categoryOne], $this->linkedCategories($created->productId));

        $same = $this->writer->createFeature('MCPW VOLTAGE', [$this->categoryOne], null, false);
        $this->assertOk($same, ItemResult::UNCHANGED);
        $this->assertSame($created->productId, $same->productId);

        $more = $this->writer->createFeature('mcpw voltage', [$this->categoryTwo, $this->categoryOne], null, false);
        $this->assertOk($more, ItemResult::UPDATED);
        $this->assertSame($created->productId, $more->productId);
        $this->assertSame([$this->categoryOne, $this->categoryTwo], $this->linkedCategories($created->productId));
        $this->assertSame(['before' => [$this->categoryOne], 'after' => [$this->categoryOne, $this->categoryTwo]], $more->changes['categories']);
        $this->assertSame([['name' => 'Mcpw voltage']], $this->rows("SELECT name FROM {$this->prefix}features WHERE id = ?", [$created->productId]));

        $missing = $this->writer->createFeature('Mcpw ghost feature', [999999999], null, false);
        $this->assertSame(ItemResult::ERROR, $missing->status);
        $this->assertSame(['category_ids[0]: category 999999999 not found'], $missing->errors);
        $this->assertSame($featuresBefore + 1, (int) $this->scalar("SELECT COUNT(*) FROM {$this->prefix}features"));
    }

    /** Url як у формі FeatureAdmin (generate_url у backend/design/html/index.tpl) і суфікс як у FeaturesEntity::add. */
    public function testCreateFeatureUrlMatchesAdminFormAndCoreSuffix(): void
    {
        $features = $this->entities->get(FeaturesEntity::class);
        $features->add(['name' => 'Mcpw taken one', 'url' => 'mcpwsize1']);
        $features->add(['name' => 'Mcpw taken two', 'url' => 'mcpwvolt']);

        $cyrillic = $this->writer->createFeature('Mcpw напруга', [], null, false);
        $symbols = $this->writer->createFeature('Mcpw 220/380 В', [], null, false);
        $digit = $this->writer->createFeature('Mcpw size1', [], null, false);
        $plain = $this->writer->createFeature('Mcpw volt', [], null, false);
        $empty = $this->writer->createFeature('/ + -', [], null, false);

        $urls = [];
        foreach ([$cyrillic, $symbols, $digit, $plain] as $result) {
            $this->assertOk($result, ItemResult::CREATED);
            $urls[] = $this->scalar("SELECT url FROM {$this->prefix}features WHERE id = ?", [$result->productId]);
        }
        $this->assertSame(['mcpwnapruga', 'mcpw220380v', 'mcpwsize2', 'mcpwvolt2'], $urls);
        $this->assertSame(['before' => null, 'after' => 'mcpwsize2'], $digit->changes['url']);
        $this->assertSame(['name: must contain letters or digits to build a url'], $empty->errors);
    }

    public function testCreateFeatureFindsMainLanguageNameWhenCallLanguageHasNone(): void
    {
        $other = (int) $this->nonMainLanguage()->id;
        $this->pdo->perform(
            "UPDATE {$this->prefix}lang_features SET name = 'Mcpw couleur' WHERE feature_id = :id AND lang_id = :lang",
            ['id' => $this->colourId, 'lang' => $other],
        );
        $featuresBefore = (int) $this->scalar("SELECT COUNT(*) FROM {$this->prefix}features");

        $byMain = $this->writer->createFeature('mcpw COLOUR', [], $other, false);
        $byCall = $this->writer->createFeature('Mcpw couleur', [], $other, false);

        $this->assertOk($byMain, ItemResult::UNCHANGED);
        $this->assertSame($this->colourId, $byMain->productId);
        $this->assertOk($byCall, ItemResult::UNCHANGED);
        $this->assertSame($this->colourId, $byCall->productId);
        $this->assertSame($featuresBefore, (int) $this->scalar("SELECT COUNT(*) FROM {$this->prefix}features"));
    }

    public function testTranslateWritesOnlyTheNonMainLanguageRow(): void
    {
        $other = $this->nonMainLanguage();
        $otherId = (int) $other->id;
        $mainId = (int) $this->languages->getMainLanguage()->id;
        $langBefore = $this->languages->getLangId();
        $mainCategory = $this->rows("SELECT name, meta_title, description FROM {$this->prefix}lang_categories WHERE category_id = ? AND lang_id = ?", [$this->categoryOne, $mainId]);
        $mainValue = $this->rows("SELECT value, translit FROM {$this->prefix}lang_features_values WHERE feature_value_id = ? AND lang_id = ?", [$this->redValueId, $mainId]);
        $otherTranslit = $this->scalar("SELECT translit FROM {$this->prefix}lang_features_values WHERE feature_value_id = ? AND lang_id = ?", [$this->redValueId, $otherId]);

        $category = $this->writer->translate('category', $this->categoryOne, $otherId, ['name' => 'Mcpw кат один', 'meta_title' => 'Mcpw мета', 'description' => '<p>Mcpw опис</p>'], false);
        $brand = $this->writer->translate('brand', $this->brandId, $otherId, ['name' => 'Mcpw бренд'], false);
        $feature = $this->writer->translate('feature', $this->colourId, $otherId, ['name' => 'Mcpw couleur'], false);
        $value = $this->writer->translate('feature_value', $this->redValueId, $otherId, ['value' => 'Mcpw rouge'], false);
        $again = $this->writer->translate('feature_value', $this->redValueId, $otherId, ['value' => 'Mcpw rouge'], false);

        foreach ([$category, $brand, $feature, $value] as $result) {
            $this->assertOk($result, ItemResult::UPDATED);
        }
        $this->assertOk($again, ItemResult::UNCHANGED);
        $this->assertSame($langBefore, $this->languages->getLangId());
        $this->assertSame(['before' => 'Mcpw cat one', 'after' => 'Mcpw кат один'], $category->changes['name']);
        $this->assertSame([['name' => 'Mcpw кат один', 'meta_title' => 'Mcpw мета', 'description' => '<p>Mcpw опис</p>']], $this->rows("SELECT name, meta_title, description FROM {$this->prefix}lang_categories WHERE category_id = ? AND lang_id = ?", [$this->categoryOne, $otherId]));
        $this->assertSame($mainCategory, $this->rows("SELECT name, meta_title, description FROM {$this->prefix}lang_categories WHERE category_id = ? AND lang_id = ?", [$this->categoryOne, $mainId]));
        $this->assertSame('Mcpw cat one', $this->scalar("SELECT name FROM {$this->prefix}categories WHERE id = ?", [$this->categoryOne]));
        $this->assertSame('Mcpw бренд', $this->scalar("SELECT name FROM {$this->prefix}lang_brands WHERE brand_id = ? AND lang_id = ?", [$this->brandId, $otherId]));
        $this->assertSame('Mcpw brand', $this->scalar("SELECT name FROM {$this->prefix}lang_brands WHERE brand_id = ? AND lang_id = ?", [$this->brandId, $mainId]));
        $this->assertSame('Mcpw couleur', $this->scalar("SELECT name FROM {$this->prefix}lang_features WHERE feature_id = ? AND lang_id = ?", [$this->colourId, $otherId]));
        $this->assertSame('Mcpw colour', $this->scalar("SELECT name FROM {$this->prefix}lang_features WHERE feature_id = ? AND lang_id = ?", [$this->colourId, $mainId]));
        $this->assertSame([['value' => 'Mcpw rouge', 'translit' => $otherTranslit]], $this->rows("SELECT value, translit FROM {$this->prefix}lang_features_values WHERE feature_value_id = ? AND lang_id = ?", [$this->redValueId, $otherId]));
        $this->assertSame($mainValue, $this->rows("SELECT value, translit FROM {$this->prefix}lang_features_values WHERE feature_value_id = ? AND lang_id = ?", [$this->redValueId, $mainId]));
        $this->assertSame('Mcpw red', $this->scalar("SELECT value FROM {$this->prefix}features_values WHERE id = ?", [$this->redValueId]));
    }

    public function testTranslateRefusesMainLanguageUnknownIdsAndValueClash(): void
    {
        $other = (int) $this->nonMainLanguage()->id;
        $mainId = (int) $this->languages->getMainLanguage()->id;
        $blueId = (int) $this->entities->get(FeaturesValuesEntity::class)->add(['feature_id' => $this->colourId, 'value' => 'Mcpw blue']);
        $sums = $this->tableChecksums();

        $main = $this->writer->translate('category', $this->categoryOne, $mainId, ['name' => 'Renamed'], false);
        $missing = $this->writer->translate('brand', 999999999, $other, ['name' => 'X'], false);
        $clash = $this->writer->translate('feature_value', $blueId, $other, ['value' => 'MCPW RED'], false);
        $dry = $this->writer->translate('category', $this->categoryOne, $other, ['name' => 'Mcpw dry'], true);

        $this->assertSame(ItemResult::ERROR, $main->status);
        $this->assertStringContainsString('main language', implode(' ', $main->errors));
        $this->assertSame(['brand 999999999 not found'], $missing->errors);
        $this->assertSame([sprintf('value: feature %d already has the value "Mcpw red" (value_id %d) in this language', $this->colourId, $this->redValueId)], $clash->errors);
        $this->assertOk($dry, ItemResult::DRY_RUN);
        $this->assertSame($sums, $this->tableChecksums());
    }

    /** Адмінка ядра зберігає лапки як є; модуль пише їх сутностями, і та сама назва має знаходитись в обох формах. */
    public function testEncodedNamesMatchRowsTypedWithPlainQuotes(): void
    {
        $brandId = (int) $this->entities->get(BrandsEntity::class)->add(['name' => 'Mcpw "Q" brand', 'url' => 'mcpw-q-brand', 'visible' => 1]);
        $categoryId = (int) $this->entities->get(CategoriesEntity::class)->add(['name' => 'Mcpw "Q" cat', 'url' => 'mcpw-q-cat', 'parent_id' => 0, 'visible' => 1]);
        $this->entities->get(CategoriesEntity::class)->initCategories();
        $featureId = (int) $this->entities->get(FeaturesEntity::class)->add(['name' => "Mcpw 12\" o'clock", 'url' => 'mcpw12oclock', 'visible' => 1]);
        $this->entities->get(FeaturesEntity::class)->addFeatureCategory($featureId, $this->categoryOne);

        $brand = $this->writer->createBrand('Mcpw &quot;Q&quot; brand', null, false);
        $category = $this->writer->createCategory('mcpw &quot;q&quot; CAT', null, null, false);
        $feature = $this->writer->createFeature('Mcpw 12&quot; o&#039;clock', [$this->categoryOne], null, false);
        $product = $this->writer->upsert(0, $this->input(productId: $this->productId, brandName: 'Mcpw &quot;Q&quot; brand', categories: ['Mcpw &quot;Q&quot; cat']), false);

        $this->assertSame([ItemResult::ERROR, $brandId], [$brand->status, $brand->productId]);
        $this->assertSame([ItemResult::ERROR, $categoryId], [$category->status, $category->productId]);
        $this->assertOk($feature, ItemResult::UNCHANGED);
        $this->assertSame($featureId, $feature->productId);
        $this->assertOk($product, ItemResult::UPDATED);
        $this->assertSame($brandId, (int) $this->scalar("SELECT brand_id FROM {$this->prefix}products WHERE id = ?", [$this->productId]));
        $this->assertContains(['category_id' => $categoryId], $this->rows("SELECT category_id FROM {$this->prefix}products_categories WHERE product_id = ?", [$this->productId]));
    }

    public function testQuotedFeatureValueIsStoredAsTypedAndMatchesEitherForm(): void
    {
        $values = $this->entities->get(FeaturesValuesEntity::class);
        $plainId = (int) $values->add(['feature_id' => $this->sizeId, 'value' => 'Mcpw 15.6"']);
        $screenId = (int) $this->entities->get(FeaturesEntity::class)->add(['name' => 'Mcpw screen', 'url' => 'mcpwscreen', 'visible' => 1]);
        $this->entities->get(FeaturesEntity::class)->addFeatureCategory($screenId, $this->categoryOne);
        $valuesBefore = (int) $this->scalar("SELECT COUNT(*) FROM {$this->prefix}features_values");

        $input = $this->input(productId: $this->otherProductId, features: [
            ['feature_id' => $this->sizeId, 'value' => 'mcpw 15.6&quot;'],
            ['feature_id' => $screenId, 'value' => "Mcpw 17\" o'"],
        ]);
        $first = $this->writer->upsert(0, $input, false);
        $sums = $this->tableChecksums();
        $second = $this->writer->upsert(0, $input, false);

        $this->assertOk($first, ItemResult::UPDATED);
        $this->assertOk($second, ItemResult::UNCHANGED);
        $this->assertSame($sums, $this->tableChecksums());
        $this->assertSame($valuesBefore + 1, (int) $this->scalar("SELECT COUNT(*) FROM {$this->prefix}features_values"));
        $linked = array_column($this->rows("SELECT value_id FROM {$this->prefix}products_features_values WHERE product_id = ?", [$this->otherProductId]), 'value_id');
        $this->assertContains($plainId, array_map(intval(...), $linked));
        $this->assertSame(
            [['value' => "Mcpw 17\" o'", 'translit' => Translit::translitAlpha("Mcpw 17\" o'")]],
            $this->rows("SELECT value, translit FROM {$this->prefix}features_values WHERE feature_id = ?", [$screenId]),
        );
    }

    public function testUrlsAreBuiltFromThePlainTextAndRepeatedCreateIsUnchanged(): void
    {
        $input = $this->input(name: 'Mcpw "Q" kettle 15.6"', categories: [$this->categoryOne], variants: [$this->variant('MCPW-QUOTE', price: 5.0, name: 'Mcpw "big"')]);
        $created = $this->writer->upsert(0, $input, false);
        $again = $this->writer->upsert(0, $input, false);
        $brand = $this->writer->createBrand('Mcpw "N" brand', null, false);
        $category = $this->writer->createCategory('Mcpw &#039;N&#039; cat', null, null, false);
        $feature = $this->writer->createFeature('Mcpw &quot;N&quot; feat', [$this->categoryOne], null, false);

        $this->assertOk($created, ItemResult::CREATED);
        $this->assertOk($again, ItemResult::UNCHANGED);
        $this->assertSame([['name' => 'Mcpw "Q" kettle 15.6"', 'url' => 'mcpw-q-kettle-156']], $this->rows("SELECT name, url FROM {$this->prefix}products WHERE id = ?", [$created->productId]));
        $this->assertSame('Mcpw "big"', $this->scalar("SELECT name FROM {$this->prefix}variants WHERE sku = 'MCPW-QUOTE'"));
        $this->assertSame('Mcpw "N" brand', $this->scalar("SELECT name FROM {$this->prefix}brands WHERE id = ?", [$brand->productId]));
        $this->assertSame('mcpw-n-brand', $this->scalar("SELECT url FROM {$this->prefix}brands WHERE id = ?", [$brand->productId]));
        $this->assertSame('mcpw-n-cat', $this->scalar("SELECT url FROM {$this->prefix}categories WHERE id = ?", [$category->productId]));
        $this->assertSame('mcpwnfeat', $this->scalar("SELECT url FROM {$this->prefix}features WHERE id = ?", [$feature->productId]));
    }

    /** Ті самі рядки, що в product.tpl тем і шаблонах Feeds: значення там друкується без |escape. */
    public function testAuditPayloadsStayInsideTheirAttributeWhenRenderedRaw(): void
    {
        $locator = ServiceLocator::getInstance();
        $reader = new McpCatalogReader($this->entities, $this->languages, $locator->getService(Config::class), 'https://shop.example');
        $audit = $this->createStub(McpAuditHelper::class);
        $audit->method('diff')->willReturnCallback(static fn(array $before, array $after): array => ['after' => $after]);
        $principal = new Principal(1, 1, [Scope::CATALOG_WRITE], ['products', 'features', 'categories']);
        $ctx = new CallContext('sec16', '203.0.113.9');
        $other = (string) $this->nonMainLanguage()->label;

        $created = new FeatureCreateTool($this->writer, $reader, $audit, new NullLogger())
            ->call(['items' => [['name' => 'SEC16 f" autofocus onfocus="alert(11)" x="']]], $principal, $ctx)->structured['results'][0];
        $category = new CategoryCreateTool($this->writer, $reader, $audit, new NullLogger())
            ->call(['items' => [['name' => 'SEC16 c" onmouseover="alert(15)']]], $principal, $ctx)->structured['results'][0];
        $translated = new TranslateTool($this->writer, $reader, $audit, new NullLogger(), $this->createStub(ModuleSettings::class))
            ->call(['items' => [['entity' => 'feature', 'id' => $this->colourId, 'lang' => $other, 'description' => 'x" onmouseover="alert(document.domain)" data-x="']]], $principal, $ctx)->structured['results'][0];

        $this->assertSame(['created', 'created', 'updated'], [$created['status'], $category['status'], $translated['status']]);
        $name = (string) $this->scalar("SELECT name FROM {$this->prefix}features WHERE id = ?", [$created['entity_id']]);
        $categoryName = (string) $this->scalar("SELECT name FROM {$this->prefix}categories WHERE id = ?", [$category['entity_id']]);
        $description = (string) $this->scalar("SELECT description FROM {$this->prefix}lang_features WHERE feature_id = ? AND lang_id = ?", [$this->colourId, (int) $this->nonMainLanguage()->id]);

        // Сток 4.5.3 іде зі Smarty 4 (клас \Smarty), форк зі Smarty 5 (\Smarty\Smarty).
        $smarty = class_exists(\Smarty\Smarty::class) ? new \Smarty\Smarty() : new \Smarty();
        $smarty->assign('f', (object) ['description' => $description]);
        $smarty->assign('feature', (object) ['name' => $name]);
        $smarty->assign('category', (object) ['id' => 1, 'name' => $categoryName]);
        $html = $smarty->fetch('eval:<span title="{$f->description}" style="margin-left: 10px;">i</span>'
            . '<input name="name_in_feed" placeholder="{$feature->name}" value="">'
            . '<select><option value="{$category->id}" title="{$category->name}" >o</option></select>');
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><body>' . $html, LIBXML_NOERROR);

        $attributes = static fn(string $selector): array => array_map(
            static fn(\Dom\Attr $a): string => $a->name,
            iterator_to_array($document->querySelector($selector)->attributes, false),
        );
        $this->assertSame(['title', 'style'], $attributes('span'));
        $this->assertSame(['name', 'placeholder', 'value'], $attributes('input'));
        $this->assertSame(['value', 'title'], $attributes('option'));
        $this->assertSame('x" onmouseover="alert(document.domain)" data-x="', $document->querySelector('span')->getAttribute('title'));
        $this->assertSame('SEC16 f" autofocus onfocus="alert(11)" x="', $document->querySelector('input')->getAttribute('placeholder'));
    }

    public function testDisabledCurrencyIsRejected(): void
    {
        $disabled = (int) $this->entities->get(CurrenciesEntity::class)->add(['name' => 'Mcpw off', 'sign' => 'm', 'code' => 'MCW', 'rate_from' => 1, 'rate_to' => 1, 'enabled' => 0]);
        $before = $this->snapshot($this->productId);

        $update = $this->writer->upsert(0, $this->input(productId: $this->productId, variants: [new VariantInput(self::SKU_A, null, null, null, false, null, $disabled)]), false);
        $create = $this->writer->upsert(1, $this->input(name: 'Mcpw usd', categories: [$this->categoryOne], variants: [new VariantInput('MCPW-USD', null, 3.0, null, false, null, $disabled)]), false);

        foreach ([$update, $create] as $result) {
            $this->assertSame(ItemResult::ERROR, $result->status);
            $this->assertSame(["variants[0].currency_id: currency $disabled is disabled"], $result->errors);
        }
        $this->assertSame($before, $this->snapshot($this->productId));
    }
}

/** Записує товар, який отримує BackendVariantsHelper::updateVariants. Тригери ядра статичні, тож реєструється раз. */
class RecordingVariantsExtender implements ExtensionInterface
{
    /** @var list<object>|null null — запис вимкнено */
    public static ?array $products = null;
    private static bool $registered = false;

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }
        ServiceLocator::getInstance()->getService(ExtenderFacade::class)->newQueueExtension(
            ['class' => BackendVariantsHelper::class, 'method' => 'updateVariants'],
            ['class' => self::class, 'method' => 'record'],
        );
        self::$registered = true;
    }

    public function record(mixed $output, object $product): void
    {
        if (self::$products !== null) {
            self::$products[] = clone $product;
        }
    }
}

/** Після запису ядра перевʼязує значення характеристики на інше — так перевірка після запису має що зловити. */
class RelinkingFeaturesExtender implements ExtensionInterface
{
    /** @var array{0: int, 1: int}|null [feature_id, value_id]; null — вимкнено */
    public static ?array $swap = null;
    private static bool $registered = false;

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }
        ServiceLocator::getInstance()->getService(ExtenderFacade::class)->newQueueExtension(
            ['class' => BackendFeaturesHelper::class, 'method' => 'updateProductFeatures'],
            ['class' => self::class, 'method' => 'relink'],
        );
        self::$registered = true;
    }

    public function relink(mixed $output, object $product): void
    {
        if (self::$swap === null) {
            return;
        }
        [$featureId, $valueId] = self::$swap;
        $values = ServiceLocator::getInstance()->getService(EntityFactory::class)->get(FeaturesValuesEntity::class);
        $values->deleteProductValue((int) $product->id, null, $featureId);
        $values->addProductValue((int) $product->id, $valueId);
    }
}
