<?php

namespace Modules\Sviat\McpServer;

use Aura\Sql\ExtendedPdo;
use Okay\Core\Config;
use Okay\Core\EntityFactory;
use Okay\Core\Database;
use Okay\Core\Languages;
use Okay\Core\QueryFactory;
use Okay\Core\ServiceLocator;
use Okay\Core\Settings;
use Okay\Entities\CategoriesEntity;
use Okay\Entities\CurrenciesEntity;
use Okay\Entities\FeaturesEntity;
use Okay\Entities\FeaturesValuesEntity;
use Okay\Entities\ProductsEntity;
use Okay\Entities\VariantsEntity;
use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogFixer;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogReader;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogWriter;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ItemResult;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\LandingUrls;
use PHPUnit\Framework\TestCase;

/** okay_product_fix з реальним writer-ом; усе в транзакції, що відкочується. */
class CatalogFixDatabaseTest extends TestCase
{
    private ExtendedPdo $pdo;
    private Languages $languages;
    private string $prefix;
    /** @var \Closure(?\Closure): McpCatalogFixer */
    private \Closure $fixerFactory;
    private EntityFactory $entities;
    private McpCatalogFixer $fixer;
    private int $productId;
    private int $variantId;
    private int $otherVariantId;
    private int $categoryMain;
    private int $categoryExtra;
    private int $categoryThird;
    private int $featureId;
    private int $italyId;
    private int $franceId;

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
        $audit = new McpAuditHelper($this->entities, $locator->getService(Settings::class));
        $this->languages = $languages;

        $services = require dirname(__DIR__, 4) . '/Okay/Modules/Sviat/McpServer/Init/services.php';
        $arguments = [];
        foreach ($services[McpCatalogWriter::class]['arguments'] as $reference) {
            $name = $reference->getName();
            $arguments[] = match ($name) {
                McpCatalogReader::class => new McpCatalogReader($this->entities, $languages, $locator->getService(Config::class), 'https://shop.example'),
                McpAuditHelper::class => $audit,
                default => $locator->getService($name),
            };
        }
        $this->prefix = (string) $locator->getService(Config::class)->get('db_prefix');
        $this->fixerFactory = fn(?\Closure $landingUrls): McpCatalogFixer => new McpCatalogFixer(
            $locator->getService(QueryFactory::class),
            $locator->getService(Database::class),
            new McpCatalogWriter(...$arguments),
            $audit,
            $this->entities,
            $languages,
            new \Psr\Log\NullLogger(),
            $landingUrls,
        );
        $this->fixer = ($this->fixerFactory)(null);

        $this->createFixture();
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

    private function createFixture(): void
    {
        $categories = $this->entities->get(CategoriesEntity::class);
        $this->categoryMain = (int) $categories->add(['name' => 'Mcpfx main', 'url' => 'mcpfx-main', 'parent_id' => 0, 'visible' => 1]);
        $this->categoryExtra = (int) $categories->add(['name' => 'Mcpfx extra', 'url' => 'mcpfx-extra', 'parent_id' => 0, 'visible' => 1]);
        $this->categoryThird = (int) $categories->add(['name' => 'Mcpfx third', 'url' => 'mcpfx-third', 'parent_id' => 0, 'visible' => 1]);

        $this->productId = (int) $this->entities->get(ProductsEntity::class)->add(['name' => 'Mcpfx product', 'url' => 'mcpfx-product', 'visible' => 0, 'main_category_id' => $this->categoryMain]);
        $categories->addProductCategory($this->productId, $this->categoryMain, 0);
        $categories->addProductCategory($this->productId, $this->categoryExtra, 1);
        $categories->addProductCategory($this->productId, $this->categoryThird, 2);

        $currency = (int) $this->entities->get(CurrenciesEntity::class)->getMainCurrency()->id;
        $variants = $this->entities->get(VariantsEntity::class);
        $this->variantId = (int) $variants->add(['product_id' => $this->productId, 'sku' => 'MCPFX-1', 'name' => '', 'price' => 10, 'stock' => 3, 'currency_id' => $currency, 'position' => 1]);
        $this->otherVariantId = (int) $variants->add(['product_id' => $this->productId, 'sku' => 'MCPFX-2', 'name' => '', 'price' => 10, 'stock' => 3, 'currency_id' => $currency, 'position' => 2]);

        $features = $this->entities->get(FeaturesEntity::class);
        $this->featureId = (int) $features->add(['name' => 'Mcpfx country', 'url' => 'mcpfx-country', 'visible' => 1]);
        $features->addFeatureCategory($this->featureId, $this->categoryMain);
        $values = $this->entities->get(FeaturesValuesEntity::class);
        $this->italyId = (int) $values->add(['feature_id' => $this->featureId, 'value' => 'Mcpfx Італія']);
        $this->franceId = (int) $values->add(['feature_id' => $this->featureId, 'value' => 'Mcpfx Франція']);
        $values->addProductValue($this->productId, $this->italyId);
        $values->addProductValue($this->productId, $this->franceId);
    }

    /** @return list<int> */
    private function categoryIds(): array
    {
        $ids = [];
        foreach ((array) $this->entities->get(CategoriesEntity::class)->getProductCategories([$this->productId]) as $link) {
            $ids[] = (int) $link->category_id;
        }

        return $ids;
    }

    /** @return list<string> */
    private function featureTexts(int $featureId): array
    {
        $texts = [];
        foreach ((array) $this->entities->get(FeaturesValuesEntity::class)->find(['product_id' => $this->productId, 'feature_id' => $featureId, 'limit' => 100]) as $row) {
            $texts[] = (string) $row->value;
        }
        sort($texts);

        return $texts;
    }

    private function sku(int $variantId): string
    {
        return (string) $this->entities->get(VariantsEntity::class)->get($variantId)->sku;
    }

    /** @param array<string, mixed> $ops */
    private function fix(array $ops, bool $canWriteSku = true, bool $dryRun = false, bool $canLink = false): ItemResult
    {
        return $this->fixer->fixProduct(0, $this->productId, $ops, $canWriteSku, $dryRun, $canLink);
    }

    public function testRemoveCategoryKeepsMain(): void
    {
        $result = $this->fix(['remove_categories' => [$this->categoryExtra]]);

        $this->assertSame('updated', $result->status);
        $this->assertSame([$this->categoryMain, $this->categoryThird], $this->categoryIds());
        $this->assertSame($this->categoryMain, (int) $this->entities->get(ProductsEntity::class)->get($this->productId)->main_category_id);
        $this->assertSame([$this->categoryMain, $this->categoryExtra, $this->categoryThird], $result->changes['categories']['before']);
        $this->assertSame([$this->categoryMain, $this->categoryThird], $result->changes['categories']['after']);

        $main = $this->fix(['remove_categories' => [$this->categoryMain]]);
        $this->assertSame('error', $main->status);
        $this->assertStringContainsString('main category', implode(' ', $main->errors));

        $all = $this->fix(['remove_categories' => [$this->categoryMain, $this->categoryThird]]);
        $this->assertSame('error', $all->status);
        $this->assertSame([$this->categoryMain, $this->categoryThird], $this->categoryIds());
    }

    public function testRemoveCategoryDropsCachedProductRoute(): void
    {
        $this->pdo->perform("INSERT INTO {$this->prefix}router_cache (url, slug_url, type) VALUES ('mcpfx-product', 'old-category/mcpfx-product', 'product')");

        $this->assertSame('updated', $this->fix(['remove_categories' => [$this->categoryExtra]])->status);

        $this->assertSame(0, (int) $this->pdo->fetchValue("SELECT COUNT(*) FROM {$this->prefix}router_cache WHERE type = 'product' AND url = 'mcpfx-product'"));
    }

    public function testRemoveCategoryNotLinkedIsUnchangedAndDryRunWritesNothing(): void
    {
        $other = (int) $this->entities->get(CategoriesEntity::class)->add(['name' => 'Mcpfx other', 'url' => 'mcpfx-other', 'parent_id' => 0, 'visible' => 1]);
        $this->assertSame('unchanged', $this->fix(['remove_categories' => [$other]])->status);

        $dry = $this->fix(['remove_categories' => [$this->categoryExtra]], dryRun: true);
        $this->assertSame('dry_run', $dry->status);
        $this->assertSame([$this->categoryMain, $this->categoryExtra, $this->categoryThird], $this->categoryIds());
    }

    public function testSetFeaturesReplacesAllValues(): void
    {
        $this->assertSame(['Mcpfx Італія', 'Mcpfx Франція'], $this->featureTexts($this->featureId));
        $valuesBefore = count((array) $this->entities->get(FeaturesValuesEntity::class)->find(['feature_id' => $this->featureId, 'limit' => 100]));

        $result = $this->fix(['set_features' => [['feature_id' => $this->featureId, 'value' => ' mcpfx італія ']]]);

        $this->assertSame('updated', $result->status);
        $this->assertSame(['Mcpfx Італія'], $this->featureTexts($this->featureId));
        $this->assertCount($valuesBefore, (array) $this->entities->get(FeaturesValuesEntity::class)->find(['feature_id' => $this->featureId, 'limit' => 100]), 'the existing value is reused, not duplicated');
        $this->assertSame($this->italyId, $result->changes['features[' . $this->featureId . ']']['after']['value_id']);

        $created = $this->fix(['set_features' => [['feature_id' => $this->featureId, 'value' => 'Mcpfx Іспанія']]]);
        $this->assertSame('updated', $created->status);
        $this->assertSame(['Mcpfx Іспанія'], $this->featureTexts($this->featureId));
        $this->assertNull($created->changes['features[' . $this->featureId . ']']['after']['value_id']);

        $same = $this->fix(['set_features' => [['feature_id' => $this->featureId, 'value' => 'mcpfx іспанія']]]);
        $this->assertSame('unchanged', $same->status);

        $removed = $this->fix(['set_features' => [['feature_id' => $this->featureId, 'value' => '']]]);
        $this->assertSame('updated', $removed->status);
        $this->assertSame([], $this->featureTexts($this->featureId));
    }

    public function testSetFeaturesDryRunDoesNotCreateValue(): void
    {
        $before = count((array) $this->entities->get(FeaturesValuesEntity::class)->find(['feature_id' => $this->featureId, 'limit' => 100]));

        $dry = $this->fix(['set_features' => [['feature_id' => $this->featureId, 'value' => 'Mcpfx Нова']]], dryRun: true);

        $this->assertSame('dry_run', $dry->status);
        $this->assertSame(['Mcpfx Італія', 'Mcpfx Франція'], $this->featureTexts($this->featureId));
        $this->assertCount($before, (array) $this->entities->get(FeaturesValuesEntity::class)->find(['feature_id' => $this->featureId, 'limit' => 100]));
    }

    public function testSetFeaturesUnlinkedFeatureNeedsPermission(): void
    {
        $features = $this->entities->get(FeaturesEntity::class);
        $otherId = (int) $features->add(['name' => 'Mcpfx other feature', 'url' => 'mcpfx-other-feature', 'visible' => 1]);

        $denied = $this->fix(['set_features' => [['feature_id' => $otherId, 'value' => 'Mcpfx X']]]);
        $this->assertSame('error', $denied->status);
        $this->assertStringContainsString('features', implode(' ', $denied->errors));
        $this->assertSame([], $this->featureTexts($otherId));

        $linked = $this->fix(['set_features' => [['feature_id' => $otherId, 'value' => 'Mcpfx X']]], canLink: true);
        $this->assertSame('updated', $linked->status);
        $this->assertSame(['Mcpfx X'], $this->featureTexts($otherId));
        $this->assertContains($this->categoryMain, array_map(intval(...), (array) $features->getFeatureCategories($otherId)));
    }

    public function testSetFeaturesUnknownFeatureAndDuplicateAreRefused(): void
    {
        $unknown = $this->fix(['set_features' => [['feature_id' => 99999999, 'value' => 'X']]]);
        $this->assertSame('error', $unknown->status);

        $twice = $this->fix(['set_features' => [
            ['feature_id' => $this->featureId, 'value' => 'Mcpfx Італія'],
            ['feature_id' => $this->featureId, 'value' => 'Mcpfx Франція'],
        ]]);
        $this->assertSame('error', $twice->status);
        $this->assertSame(['Mcpfx Італія', 'Mcpfx Франція'], $this->featureTexts($this->featureId));
    }

    public function testSkuTrimAndUniqueness(): void
    {
        $result = $this->fix(['variants' => [['variant_id' => $this->variantId, 'sku' => ' ABC ']]]);

        $this->assertSame('updated', $result->status);
        $this->assertSame('ABC', $this->sku($this->variantId));
        $this->assertSame(['before' => 'MCPFX-1', 'after' => 'ABC'], $result->changes['variants[' . $this->variantId . '].sku']);
        $this->assertStringContainsString('stock', $result->changes['warning']);
        $this->assertStringContainsString('sync', $result->changes['warning']);

        $clash = $this->fix(['variants' => [['variant_id' => $this->variantId, 'sku' => 'mcpfx-2']]]);
        $this->assertSame('error', $clash->status);
        $this->assertSame('ABC', $this->sku($this->variantId));

        $empty = $this->fix(['variants' => [['variant_id' => $this->variantId, 'sku' => '   ']]]);
        $this->assertSame('error', $empty->status);

        $unsafe = $this->fix(['variants' => [['variant_id' => $this->variantId, 'sku' => 'a<b']]]);
        $this->assertSame('error', $unsafe->status);

        $unchanged = $this->fix(['variants' => [['variant_id' => $this->variantId, 'sku' => 'ABC']]]);
        $this->assertSame('unchanged', $unchanged->status);

        $foreign = $this->fix(['variants' => [['variant_id' => 99999999, 'sku' => 'ZZZ']]]);
        $this->assertSame('error', $foreign->status);
    }

    public function testSkuNeedsStockScope(): void
    {
        $result = $this->fix(['variants' => [['variant_id' => $this->variantId, 'sku' => 'ABC']]], canWriteSku: false);

        $this->assertSame('error', $result->status);
        $this->assertStringContainsString('stock:write', implode(' ', $result->errors));
        $this->assertSame('MCPFX-1', $this->sku($this->variantId));
    }

    public function testSeveralOpsApplyAtomically(): void
    {
        $ok = $this->fix([
            'remove_categories' => [$this->categoryExtra],
            'set_features' => [['feature_id' => $this->featureId, 'value' => 'Mcpfx Італія']],
            'variants' => [['variant_id' => $this->variantId, 'sku' => 'MCPFX-1A']],
        ]);
        $this->assertSame('updated', $ok->status);
        $this->assertSame([$this->categoryMain, $this->categoryThird], $this->categoryIds());
        $this->assertSame(['Mcpfx Італія'], $this->featureTexts($this->featureId));
        $this->assertSame('MCPFX-1A', $this->sku($this->variantId));

        $failed = $this->fix([
            'remove_categories' => [$this->categoryThird],
            'set_features' => [['feature_id' => $this->featureId, 'value' => 'Mcpfx Нова']],
            'variants' => [['variant_id' => $this->variantId, 'sku' => 'MCPFX-2']],
        ]);
        $this->assertSame('error', $failed->status);
        $this->assertSame([$this->categoryMain, $this->categoryThird], $this->categoryIds());
        $this->assertSame(['Mcpfx Італія'], $this->featureTexts($this->featureId));
        $this->assertSame('MCPFX-1A', $this->sku($this->variantId));
        $this->assertSame([], (array) $this->entities->get(FeaturesValuesEntity::class)->find(['feature_id' => $this->featureId, 'value' => 'Mcpfx Нова', 'limit' => 5]));
    }

    public function testRemoveCategoryWithoutMainUsesFirstLinkedAsMain(): void
    {
        $this->entities->get(ProductsEntity::class)->update($this->productId, ['main_category_id' => 0]);

        $first = $this->fix(['remove_categories' => [$this->categoryMain]]);
        $this->assertSame('error', $first->status);
        $this->assertStringContainsString('main category', implode(' ', $first->errors));

        $result = $this->fix(['remove_categories' => [$this->categoryExtra]]);
        $this->assertSame('updated', $result->status);
        $this->assertSame([$this->categoryMain, $this->categoryThird], $this->categoryIds());
        $this->assertSame($this->categoryMain, (int) $this->entities->get(ProductsEntity::class)->get($this->productId)->main_category_id);
    }

    public function testSkuClashSeesSpacePaddedSkuOfAnotherVariant(): void
    {
        $this->entities->get(VariantsEntity::class)->update($this->otherVariantId, ['sku' => ' ABC']);

        $clash = $this->fix(['variants' => [['variant_id' => $this->variantId, 'sku' => 'ABC']]]);
        $this->assertSame('error', $clash->status);
        $this->assertSame('MCPFX-1', $this->sku($this->variantId));

        $own = $this->fix(['variants' => [['variant_id' => $this->otherVariantId, 'sku' => 'ABC']]]);
        $this->assertSame('updated', $own->status);
        $this->assertSame('ABC', $this->sku($this->otherVariantId));
    }

    public function testNoOpsAndUnknownProductAreRefused(): void
    {
        $this->assertSame('error', $this->fix([])->status);
        $this->assertSame('error', $this->fixer->fixProduct(0, 99999999, ['remove_categories' => [1]], true, false)->status);
    }

    private function valueFor(string $text, ?int $featureId = null): int
    {
        return (int) $this->entities->get(FeaturesValuesEntity::class)->add(['feature_id' => $featureId ?? $this->featureId, 'value' => $text]);
    }

    private function secondProduct(): int
    {
        $id = (int) $this->entities->get(ProductsEntity::class)->add(['name' => 'Mcpfx second', 'url' => 'mcpfx-second', 'visible' => 0, 'main_category_id' => $this->categoryMain]);
        $this->entities->get(CategoriesEntity::class)->addProductCategory($id, $this->categoryMain, 0);

        return $id;
    }

    /** @return list<int> */
    private function valuesOf(int $productId): array
    {
        return array_map(intval(...), $this->pdo->fetchCol("SELECT value_id FROM {$this->prefix}products_features_values WHERE product_id = ? ORDER BY value_id", [$productId]));
    }

    private function rows(string $sql, array $args): int
    {
        return (int) $this->pdo->fetchValue(str_replace('{p}', $this->prefix, $sql), $args);
    }

    private function mainLangId(): int
    {
        return (int) $this->languages->getMainLanguage()->id;
    }

    private function otherLangId(): int
    {
        foreach ($this->languages->getAllLanguages() as $language) {
            if ((int) $language->id !== $this->mainLangId()) {
                return (int) $language->id;
            }
        }
        $this->markTestSkipped('потрібна друга мова');
    }

    private function addTranslation(int $valueId, int $langId, string $value): void
    {
        $this->pdo->perform("DELETE FROM {$this->prefix}lang_features_values WHERE feature_value_id = ? AND lang_id = ?", [$valueId, $langId]);
        $this->pdo->perform("INSERT INTO {$this->prefix}lang_features_values (lang_id, feature_value_id, value, translit) VALUES (?, ?, ?, ?)", [$langId, $valueId, $value, 'mcpfx-tr-' . $valueId]);
    }

    private function translitOf(int $valueId): string
    {
        return (string) $this->entities->get(FeaturesValuesEntity::class)->get($valueId)->translit;
    }

    public function testMergeMovesProductsWithoutDuplicates(): void
    {
        $from = $this->valueFor('Mcpfx QX100A+');
        $to = $this->valueFor('Mcpfx QX100A+ twin');
        $second = $this->secondProduct();
        $values = $this->entities->get(FeaturesValuesEntity::class);
        $values->addProductValue($this->productId, $from);
        $values->addProductValue($second, $from);
        $values->addProductValue($second, $to);

        $result = $this->fixer->mergeValues(0, $from, $to, false);

        $this->assertSame('updated', $result->status);
        $this->assertSame($to, $result->productId);
        $this->assertSame(2, $result->changes['products']);
        $this->assertContains($to, $this->valuesOf($this->productId));
        $this->assertNotContains($from, $this->valuesOf($this->productId));
        $this->assertSame([$to], $this->valuesOf($second));
        $this->assertSame(1, $this->rows('SELECT COUNT(*) FROM {p}products_features_values WHERE product_id = ? AND value_id = ?', [$second, $to]));
    }

    public function testMergeDeletesFromWithTranslationsAndAliases(): void
    {
        $from = $this->valueFor('Mcpfx from');
        $to = $this->valueFor('Mcpfx to');
        $other = $this->otherLangId();
        $this->addTranslation($from, $other, 'Mcpfx from other');
        $this->pdo->perform("DELETE FROM {$this->prefix}lang_features_values WHERE feature_value_id = ? AND lang_id = ?", [$to, $other]);
        $aliasId = (int) $this->entities->get(\Okay\Entities\FeaturesAliasesEntity::class)->add(['variable' => 'mcpfxmerge', 'name' => 'Mcpfx merge', 'position' => 1]);
        $this->pdo->perform("INSERT INTO {$this->prefix}features_values_aliases_values (feature_alias_id, feature_value_id, value, lang_id, feature_id) VALUES (?, ?, ?, ?, ?)", [$aliasId, $from, 'mcpfx-case', $this->mainLangId(), $this->featureId]);

        $result = $this->fixer->mergeValues(0, $from, $to, false);

        $this->assertSame('updated', $result->status);
        $this->assertSame(0, $this->rows('SELECT COUNT(*) FROM {p}features_values WHERE id = ?', [$from]));
        $this->assertSame(0, $this->rows('SELECT COUNT(*) FROM {p}lang_features_values WHERE feature_value_id = ?', [$from]));
        $this->assertSame(0, $this->rows('SELECT COUNT(*) FROM {p}features_values_aliases_values WHERE feature_value_id = ?', [$from]));
        $this->assertSame(1, $result->changes['dropped_option_aliases']);
        $this->assertSame([$this->languageCode($other)], $result->changes['missing_translations']);
    }

    private function languageCode(int $langId): string
    {
        return (string) $this->languages->getAllLanguages()[$langId]->label;
    }

    public function testMergeKeepsTranslationsToAlreadyHas(): void
    {
        $from = $this->valueFor('Mcpfx from2');
        $to = $this->valueFor('Mcpfx to2');
        $other = $this->otherLangId();
        $this->addTranslation($from, $other, 'a');
        $this->addTranslation($to, $other, 'b');

        $result = $this->fixer->mergeValues(0, $from, $to, false);

        $this->assertArrayNotHasKey('missing_translations', $result->changes);
        $this->assertArrayNotHasKey('dropped_option_aliases', $result->changes);
    }

    public function testMergeRefusesDifferentFeatures(): void
    {
        $otherFeature = (int) $this->entities->get(FeaturesEntity::class)->add(['name' => 'Mcpfx other feature', 'url' => 'mcpfx-other-feature', 'visible' => 1]);
        $from = $this->valueFor('Mcpfx x');
        $to = $this->valueFor('Mcpfx y', $otherFeature);

        $result = $this->fixer->mergeValues(0, $from, $to, false);

        $this->assertSame('error', $result->status);
        $this->assertNull($result->productId);
        $this->assertStringContainsString('same feature', implode(' ', $result->errors));
        $this->assertSame(1, $this->rows('SELECT COUNT(*) FROM {p}features_values WHERE id = ?', [$from]));
    }

    public function testMergeRefusesSameIdAndMissingValues(): void
    {
        $this->assertSame('error', $this->fixer->mergeValues(0, $this->italyId, $this->italyId, false)->status);
        $missing = $this->fixer->mergeValues(0, $this->italyId, 99999999, false);
        $this->assertSame('error', $missing->status);
        $this->assertStringContainsString('not found', implode(' ', $missing->errors));
        $this->assertSame('error', $this->fixer->mergeValues(0, 99999999, $this->italyId, false)->status);
        $this->assertSame(1, $this->rows('SELECT COUNT(*) FROM {p}features_values WHERE id = ?', [$this->italyId]));
    }

    public function testMergeReportsTranslitsAndDryRunWritesNothing(): void
    {
        $from = $this->valueFor('Mcpfx Alpha');
        $to = $this->valueFor('Mcpfx Beta');
        $this->entities->get(FeaturesValuesEntity::class)->addProductValue($this->productId, $from);

        $dry = $this->fixer->mergeValues(0, $from, $to, true);

        $this->assertSame('dry_run', $dry->status);
        $this->assertSame(['from' => $this->translitOf($from), 'to' => $this->translitOf($to)], $dry->changes['translit']);
        $this->assertSame(1, $dry->changes['products']);
        $this->assertSame(1, $this->rows('SELECT COUNT(*) FROM {p}features_values WHERE id = ?', [$from]));
        $this->assertContains($from, $this->valuesOf($this->productId));
    }

    public function testMergeWarnsAboutLandingsOnlyWhenHelperGiven(): void
    {
        $this->requireForkLandings();
        $this->entities->get(FeaturesEntity::class)->update($this->featureId, ['index_with_brand' => 1, 'in_filter' => 1, 'visible' => 1]);
        $from = $this->valueFor('Mcpfx Landing');
        $to = $this->valueFor('Mcpfx Landing target');
        $translit = $this->translitOf($from);
        $featureUrl = (string) $this->entities->get(FeaturesEntity::class)->get($this->featureId)->url;
        $urls = [
            'https://shop.example/c/cat/brand-acme/' . $featureUrl . '-' . $translit,
            'https://shop.example/c/cat/brand-acme/' . $featureUrl . '-' . $translit . '-more',
            'https://shop.example/c/cat/brand-acme/' . $featureUrl . '-unrelated',
        ];
        $calls = 0;
        $fixer = ($this->fixerFactory)(function () use ($urls, &$calls): array {
            $calls++;

            return $urls;
        });

        $result = $fixer->mergeValues(0, $from, $to, true);
        $this->assertStringContainsString($urls[0], $result->changes['warning']);
        $this->assertStringNotContainsString('unrelated', $result->changes['warning']);
        $this->assertStringNotContainsString('-more', $result->changes['warning']);
        $this->assertStringContainsString('404', $result->changes['warning']);

        $second = $this->valueFor('Mcpfx Landing two');
        $fixer->mergeValues(1, $second, $to, true);
        $this->assertSame(1, $calls, 'landings are computed once per call');
        $fixer->startCall();
        $fixer->mergeValues(2, $second, $to, true);
        $this->assertSame(2, $calls);

        $plain = $this->fixer->mergeValues(0, $from, $to, true);
        $this->assertArrayNotHasKey('warning', $plain->changes);
    }

    public function testLandingCheckFailureNeverBlocksTheMerge(): void
    {
        $this->requireForkLandings();
        $this->entities->get(FeaturesEntity::class)->update($this->featureId, ['index_with_brand' => 1, 'in_filter' => 1, 'visible' => 1]);
        $a = $this->valueFor('Mcpfx Throw a');
        $b = $this->valueFor('Mcpfx Throw b');
        $to = $this->valueFor('Mcpfx Throw to');
        $calls = 0;
        $fixer = ($this->fixerFactory)(function () use (&$calls): array {
            $calls++;
            throw new \RuntimeException('Router is not set');
        });

        $first = $fixer->mergeValues(0, $a, $to, false);
        $second = $fixer->mergeValues(1, $b, $to, true);

        $this->assertSame('updated', $first->status);
        $this->assertSame('dry_run', $second->status);
        $this->assertStringContainsString('landing check unavailable', $first->changes['warning']);
        $this->assertStringContainsString('landing check unavailable', $second->changes['warning']);
        $this->assertSame(1, $calls, 'the failing computation is not retried within a call');
        $this->assertSame(0, $this->rows('SELECT COUNT(*) FROM {p}features_values WHERE id = ?', [$a]));
    }

    public function testLandingsAreNotComputedForFeaturesOutsideLandings(): void
    {
        $this->requireForkLandings();
        $this->entities->get(FeaturesEntity::class)->update($this->featureId, ['index_with_brand' => 0, 'in_filter' => 1, 'visible' => 1]);
        $from = $this->valueFor('Mcpfx Skip a');
        $to = $this->valueFor('Mcpfx Skip b');
        $calls = 0;
        $fixer = ($this->fixerFactory)(function () use (&$calls): array {
            $calls++;

            return [];
        });

        $result = $fixer->mergeValues(0, $from, $to, true);

        $this->assertSame(0, $calls);
        $this->assertArrayNotHasKey('warning', $result->changes);
    }

    // Посадкові «бренд + значення» і колонка index_with_brand є лише на форку; на стоку перевірку не вмикають.
    private function requireForkLandings(): void
    {
        if (!class_exists('Okay\\Helpers\\BrandFeatureLandingsHelper')) {
            $this->markTestSkipped('fork only: brand + feature landings');
        }
    }

    public function testLandingUrlMatchOnForkShapes(): void
    {
        $ua = 'https://shop.example/catalog/kettles/brand-acme/type-lidhinge';
        $ru = 'https://shop.example/ru/catalog/kettles/brand-acme/type-switch';

        $this->assertSame([$ua], LandingUrls::withValue([$ua, $ru], 'type', 'lidhinge'));
        $this->assertSame([], LandingUrls::withValue([$ua], 'type', 'lid'));
        $this->assertSame([$ru], LandingUrls::withValue([$ua, $ru], 'type', 'switch'));
    }

    public function testRenameKeepsTranslitAndTranslations(): void
    {
        $id = $this->valueFor('mcpfx годинник');
        $other = $this->otherLangId();
        $this->addTranslation($id, $other, 'mcpfx watch');
        $translit = $this->translitOf($id);

        $result = $this->fixer->renameValue(0, $id, 'Mcpfx Годинник', false);

        $this->assertSame('updated', $result->status);
        $this->assertSame($id, $result->productId);
        $this->assertSame(['before' => 'mcpfx годинник', 'after' => 'Mcpfx Годинник'], $result->changes['value']);
        $this->assertSame('Mcpfx Годинник', (string) $this->entities->get(FeaturesValuesEntity::class)->get($id)->value);
        $this->assertSame($translit, $this->translitOf($id));
        $this->assertSame('mcpfx watch', (string) $this->pdo->fetchValue("SELECT value FROM {$this->prefix}lang_features_values WHERE feature_value_id = ? AND lang_id = ?", [$id, $other]));
    }

    public function testRenameRefusesDuplicateTextAndAllowsCaseOnlyChange(): void
    {
        $a = $this->valueFor('Mcpfx Годинник2');
        $b = $this->valueFor('mcpfx годинник2');

        $clash = $this->fixer->renameValue(0, $b, 'Mcpfx Годинник2', false);
        $this->assertSame('error', $clash->status);
        $this->assertStringContainsString('merge', implode(' ', $clash->errors));
        $this->assertSame('mcpfx годинник2', (string) $this->entities->get(FeaturesValuesEntity::class)->get($b)->value);

        $this->assertSame('unchanged', $this->fixer->renameValue(0, $a, 'Mcpfx Годинник2', false)->status);
        $this->assertSame('error', $this->fixer->renameValue(0, $a, 'MCPFX ГОДИННИК2', false)->status, 'the match is case-insensitive like upsert');
        $this->assertSame('dry_run', $this->fixer->renameValue(0, $b, 'Mcpfx дрібниця', true)->status);
        $this->assertSame('mcpfx годинник2', (string) $this->entities->get(FeaturesValuesEntity::class)->get($b)->value);
        $this->assertSame('error', $this->fixer->renameValue(0, 99999999, 'x', false)->status);
    }

    /** @return array<string, mixed> */
    private function mergeThroughTool(array $items, bool $dryRun = false): array
    {
        $locator = ServiceLocator::getInstance();
        $audit = new McpAuditHelper($this->entities, $locator->getService(Settings::class));
        $tool = new \Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\FeatureValuesMergeTool(
            $this->writerOf($this->fixer),
            $this->fixer,
            $audit,
            new \Psr\Log\NullLogger(),
        );
        $principal = new \Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal(1, 1, [\Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope::CATALOG_WRITE], ['products', 'features']);
        $result = $tool->call(['items' => $items, 'dry_run' => $dryRun], $principal, new \Okay\Modules\Sviat\McpServer\Mcp\Tools\CallContext('req', '127.0.0.1'));

        return $result->structured['results'][0];
    }

    private function writerOf(McpCatalogFixer $fixer): McpCatalogWriter
    {
        return (new \ReflectionProperty($fixer, 'writer'))->getValue($fixer);
    }

    /** @return array<string, mixed> */
    private function lastAuditChanges(string $tool): array
    {
        $json = $this->pdo->fetchValue("SELECT changes FROM {$this->prefix}sviat__mcp_audit WHERE tool = ? ORDER BY id DESC LIMIT 1", [$tool]);

        return json_decode((string) $json, true, 512, JSON_THROW_ON_ERROR);
    }

    public function testMergeChangesCarryTheUndoTrailInResultAndAudit(): void
    {
        $from = $this->valueFor('Mcpfx undo from');
        $to = $this->valueFor('Mcpfx undo to');
        $second = $this->secondProduct();
        $values = $this->entities->get(FeaturesValuesEntity::class);
        $values->addProductValue($this->productId, $from);
        $values->addProductValue($second, $from);
        $other = $this->otherLangId();
        $this->addTranslation($from, $other, 'Mcpfx undo other');
        $aliasId = (int) $this->entities->get(\Okay\Entities\FeaturesAliasesEntity::class)->add(['variable' => 'mcpfxundo', 'name' => 'Mcpfx undo', 'position' => 1]);
        $this->pdo->perform("INSERT INTO {$this->prefix}features_values_aliases_values (feature_alias_id, feature_value_id, value, lang_id, feature_id) VALUES (?, ?, ?, ?, ?)", [$aliasId, $from, 'mcpfx-undo-case', $this->mainLangId(), $this->featureId]);

        $dry = $this->mergeThroughTool([['from_value_id' => $from, 'to_value_id' => $to]], true);
        $row = $this->mergeThroughTool([['from_value_id' => $from, 'to_value_id' => $to]]);

        foreach ([$dry['changes'], $row['changes'], $this->lastAuditChanges('okay_feature_values_merge')] as $changes) {
            $this->assertSame($from, $changes['from_value_id']);
            $this->assertEqualsCanonicalizing([$this->productId, $second], $changes['product_ids']);
            $this->assertSame(2, $changes['products_total']);
            $this->assertSame('Mcpfx undo from', $changes['from_texts'][$this->languageCode($this->mainLangId())]);
            $this->assertSame('Mcpfx undo other', $changes['from_texts'][$this->languageCode($other)]);
            $this->assertSame('mcpfx-undo-case', $changes['deleted_option_aliases'][0]['value']);
            $this->assertSame($aliasId, $changes['deleted_option_aliases'][0]['alias_id']);
        }
    }

    public function testMergeProductIdsAreCappedButTotalIsExact(): void
    {
        $from = $this->valueFor('Mcpfx cap from');
        $to = $this->valueFor('Mcpfx cap to');
        $rows = [];
        for ($i = 1; $i <= 501; $i++) {
            $rows[] = '(' . (900000000 + $i) . ', ' . $from . ')';
        }
        $this->pdo->exec("INSERT INTO {$this->prefix}products_features_values (product_id, value_id) VALUES " . implode(',', $rows));

        $result = $this->fixer->mergeValues(0, $from, $to, true);

        $this->assertCount(500, $result->changes['product_ids']);
        $this->assertSame(501, $result->changes['products_total']);
        $this->assertSame(501, $result->changes['products']);
    }

    public function testMergeReportsToIndexAndWarnsWhenTheSurvivorIsNoindex(): void
    {
        $values = $this->entities->get(FeaturesValuesEntity::class);
        $from = $this->valueFor('Mcpfx idx from');
        $to = $this->valueFor('Mcpfx idx to');
        $values->update($from, ['to_index' => 1]);
        $values->update($to, ['to_index' => 0]);

        $result = $this->fixer->mergeValues(0, $from, $to, true);

        $this->assertSame(['from' => 1, 'to' => 0], $result->changes['to_index']);
        $this->assertStringContainsString('noindex', $result->changes['warning']);

        $values->update($to, ['to_index' => 1]);
        $same = $this->fixer->mergeValues(0, $from, $to, true);
        $this->assertSame(['from' => 1, 'to' => 1], $same->changes['to_index']);
        $this->assertArrayNotHasKey('warning', $same->changes);
    }

    public function testRenameIsCaseInsensitiveAgainstOtherValuesButAllowsOwnCaseChange(): void
    {
        $black = $this->valueFor('black');
        $other = $this->valueFor('Mcpfx x');

        $clash = $this->fixer->renameValue(0, $other, 'BLACK', false);
        $this->assertSame('error', $clash->status);
        $this->assertStringContainsString('merge', implode(' ', $clash->errors));

        $own = $this->fixer->renameValue(0, $black, 'BLACK', false);
        $this->assertSame('updated', $own->status);
        $this->assertSame('BLACK', (string) $this->entities->get(FeaturesValuesEntity::class)->get($black)->value);
    }
}
