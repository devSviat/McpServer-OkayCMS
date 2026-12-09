<?php

namespace Modules\Sviat\McpServer;

use Aura\Sql\ExtendedPdo;
use Okay\Core\Config;
use Okay\Core\Database;
use Okay\Core\QueryFactory;
use Okay\Core\EntityFactory;
use Okay\Core\Languages;
use Okay\Core\ServiceLocator;
use Okay\Core\Settings;
use Okay\Entities\CategoriesEntity;
use Okay\Entities\FeaturesAliasesEntity;
use Okay\Entities\FeaturesAliasesValuesEntity;
use Okay\Entities\FeaturesEntity;
use Okay\Entities\FeaturesValuesEntity;
use Okay\Entities\SEOFilterPatternsEntity;
use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogReader;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogWriter;
use Okay\Modules\Sviat\McpServer\Helpers\McpSeoPatternsReader;
use Okay\Modules\Sviat\McpServer\Helpers\McpSeoPatternsWriter;
use Okay\Modules\Sviat\McpServer\ModuleSettings;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\FeatureAliasesSetTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\ProductSeoPatternsSetTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\SeoFilterPatternsSetTool;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\SeoPlaceholders;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\CallContext;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Read\SeoPatternsGetTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\ToolResult;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** Читання SEO-шаблонів і аліасів на живій MariaDB; фікстура живе в транзакції, що відкочується. */
class SeoPatternsDatabaseTest extends TestCase
{
    private ExtendedPdo $pdo;
    private string $prefix;
    private EntityFactory $entities;
    private Languages $languages;
    private Settings $settings;
    private SeoPatternsGetTool $tool;
    private SeoFilterPatternsSetTool $setTool;
    private ProductSeoPatternsSetTool $productTool;
    private FeatureAliasesSetTool $aliasTool;
    private bool $inTransaction = false;

    private int $rootId;
    private int $childId;
    private int $featureId;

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
        $this->settings = $locator->getService(Settings::class);
        $config = $locator->getService(Config::class);
        $this->tool = new SeoPatternsGetTool(
            new McpSeoPatternsReader($this->entities, $this->languages, $this->settings),
            new McpCatalogReader($this->entities, $this->languages, $config, 'https://shop.example'),
            new McpAuditHelper($this->entities, $this->settings),
            new NullLogger(),
        );

        $services = require dirname(__DIR__, 4) . '/Okay/Modules/Sviat/McpServer/Init/services.php';
        $audit = new McpAuditHelper($this->entities, $this->settings);
        $catalogReader = new McpCatalogReader($this->entities, $this->languages, $config, 'https://shop.example');
        $writerArguments = [];
        foreach ($services[McpCatalogWriter::class]['arguments'] as $reference) {
            $writerArguments[] = match ($reference->getName()) {
                McpCatalogReader::class => $catalogReader,
                McpAuditHelper::class => $audit,
                default => $locator->getService($reference->getName()),
            };
        }
        $catalogWriter = new McpCatalogWriter(...$writerArguments);
        $patternsWriter = new McpSeoPatternsWriter(
            $this->entities,
            $this->languages,
            $locator->getService(QueryFactory::class),
            $locator->getService(Database::class),
            new McpSeoPatternsReader($this->entities, $this->languages, $this->settings),
            $audit,
            $catalogWriter,
            $this->settings,
        );
        $this->setTool = new SeoFilterPatternsSetTool($catalogWriter, $patternsWriter, $catalogReader, $audit, new NullLogger(), new ModuleSettings($this->settings));
        $this->productTool = new ProductSeoPatternsSetTool($catalogWriter, $patternsWriter, $catalogReader, $audit, new NullLogger(), new ModuleSettings($this->settings));

        $this->aliasTool = new FeatureAliasesSetTool($catalogWriter, $patternsWriter, $catalogReader, $audit, new NullLogger());

        $categories = $this->entities->get(CategoriesEntity::class);
        $this->rootId = (int) $categories->add(['name' => 'Mcpseo root', 'url' => 'mcpseo-root', 'parent_id' => 0, 'visible' => 1]);
        $this->childId = (int) $categories->add(['name' => 'Mcpseo child', 'url' => 'mcpseo-child', 'parent_id' => $this->rootId, 'visible' => 1]);
        $this->featureId = (int) $this->entities->get(FeaturesEntity::class)->add(['name' => 'Mcpseo colour', 'url' => 'mcpseo-colour', 'visible' => 1, 'in_filter' => 1]);
        $categories->initCategories();
    }

    protected function tearDown(): void
    {
        if ($this->inTransaction && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        $this->inTransaction = false;
        if (isset($this->settings)) {
            $this->settings->initSettings();
        }
        if (isset($this->entities)) {
            $this->entities->get(CategoriesEntity::class)->initCategories();
        }
    }

    /** @param list<string> $permissions */
    private function call(array $args, array $permissions = ['products', 'seo_filter_patterns', 'seo_patterns', 'features_aliases']): ToolResult
    {
        return $this->tool->call($args, new Principal(7, 3, ['catalog:read'], $permissions), new CallContext('req-1', '127.0.0.1'));
    }

    public function testFilterKindReturnsCategoryPatternsWithFeatureNames(): void
    {
        $this->entities->get(SEOFilterPatternsEntity::class)->add([
            'category_id' => $this->rootId,
            'type' => 'brand_feature',
            'feature_id' => $this->featureId,
            'second_feature_id' => null,
            'h1' => 'H {$brand}',
            'meta_title' => 'T',
            'meta_keywords' => 'K',
            'meta_description' => 'D',
            'annotation' => '<p>A</p>',
            'description' => '<p>Desc</p>',
        ]);

        $result = $this->call(['kind' => 'filter', 'category_id' => $this->rootId]);

        $this->assertFalse($result->isError, $result->text);
        $this->assertSame('filter', $result->structured['kind']);
        $this->assertCount(1, $result->structured['patterns']);
        $pattern = $result->structured['patterns'][0];
        $this->assertSame('brand_feature', $pattern['type']);
        $this->assertSame($this->featureId, $pattern['feature_id']);
        $this->assertNull($pattern['second_feature_id']);
        $this->assertSame('Mcpseo colour', $pattern['feature_name']);
        $this->assertNull($pattern['second_feature_name']);
        $this->assertSame(
            ['h1' => 'H {$brand}', 'meta_title' => 'T', 'meta_keywords' => 'K', 'meta_description' => 'D', 'annotation' => '<p>A</p>', 'description' => '<p>Desc</p>'],
            $pattern['fields'],
        );
        $this->assertIsInt($pattern['id']);
        $this->assertContains('{$category}', $result->structured['placeholders']);
    }

    public function testFilterKindWithoutPatternsIsEmptyList(): void
    {
        $result = $this->call(['kind' => 'filter', 'category_id' => $this->childId]);

        $this->assertFalse($result->isError, $result->text);
        $this->assertSame([], $result->structured['patterns']);
    }

    public function testProductKindShowsEffectiveFromAncestor(): void
    {
        $categories = $this->entities->get(CategoriesEntity::class);
        $categories->update($this->rootId, ['auto_h1' => 'P {$product}']);
        $categories->initCategories();

        $child = $this->call(['kind' => 'product', 'category_id' => $this->childId]);

        $this->assertFalse($child->isError, $child->text);
        $this->assertSame('', $child->structured['own']['auto_h1']);
        $this->assertSame(['value' => 'P {$product}', 'from_category_id' => $this->rootId], $child->structured['effective']['auto_h1']);
        $root = $this->call(['kind' => 'product', 'category_id' => $this->rootId]);
        $this->assertSame('P {$product}', $root->structured['own']['auto_h1']);
        $this->assertSame($this->rootId, $root->structured['effective']['auto_h1']['from_category_id']);
        $this->assertSame(
            ['auto_h1', 'auto_meta_title', 'auto_meta_keywords', 'auto_meta_desc', 'auto_annotation', 'auto_description'],
            array_keys($child->structured['effective']),
        );
        $this->assertContains('{$product}', $child->structured['placeholders']);
    }

    public function testProductKindFallsBackToDefaultPatternOfTheLanguage(): void
    {
        $this->settings->update('default_products_seo_pattern', [
            'auto_h1' => 'Default {$product}',
            'auto_meta_title' => 'Default title',
        ]);

        $general = $this->call(['kind' => 'product', 'category_id' => 0]);
        $child = $this->call(['kind' => 'product', 'category_id' => $this->childId]);

        $this->assertFalse($general->isError, $general->text);
        $this->assertSame('Default {$product}', $general->structured['own']['auto_h1']);
        $this->assertSame('', $general->structured['own']['auto_meta_keywords']);
        $this->assertSame(['value' => 'Default {$product}', 'from_category_id' => null], $general->structured['effective']['auto_h1']);
        $this->assertSame(['value' => 'Default title', 'from_category_id' => null], $child->structured['effective']['auto_meta_title']);
        $this->assertSame(['value' => '', 'from_category_id' => null], $child->structured['effective']['auto_meta_keywords']);
    }

    public function testProductKindUnknownCategoryIsRejected(): void
    {
        $result = $this->call(['kind' => 'product', 'category_id' => 2_000_000_000]);

        $this->assertTrue($result->isError);
        $this->assertStringContainsString('not found', $result->text);
    }

    public function testAliasKindListsCasesAndPagesFeatureValues(): void
    {
        $aliasId = (int) $this->entities->get(FeaturesAliasesEntity::class)->add(['variable' => 'mcpcase', 'name' => 'Mcp case', 'position' => 1]);
        $this->entities->get(FeaturesAliasesValuesEntity::class)->add(['feature_alias_id' => $aliasId, 'feature_id' => $this->featureId, 'value' => 'colour-gen']);
        $values = $this->entities->get(FeaturesValuesEntity::class);
        $valueIds = [];
        foreach (['Aaa red', 'Bbb green', 'Ccc blue'] as $i => $name) {
            $valueIds[] = (int) $values->add(['feature_id' => $this->featureId, 'value' => $name, 'translit' => 'mcpseo-' . $i, 'position' => $i + 1]);
        }
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}features_values_aliases_values (feature_alias_id, feature_value_id, value, lang_id, feature_id) VALUES (?, ?, ?, ?, ?)",
            [$aliasId, $valueIds[0], 'red-gen', (int) $this->languages->getLangId(), $this->featureId],
        );

        $first = $this->call(['kind' => 'alias', 'feature_id' => $this->featureId, 'limit' => 2]);
        $second = $this->call(['kind' => 'alias', 'feature_id' => $this->featureId, 'limit' => 2, 'page' => 2]);

        $this->assertFalse($first->isError, $first->text);
        $this->assertContains(['id' => $aliasId, 'variable' => 'mcpcase', 'name' => 'Mcp case'], $first->structured['aliases']);
        $feature = $first->structured['feature'];
        $this->assertSame($this->featureId, $feature['id']);
        $this->assertSame([['alias_id' => $aliasId, 'variable' => 'mcpcase', 'value' => 'colour-gen']], $feature['aliases']);
        $this->assertSame(3, $feature['values']['total']);
        $this->assertSame(['Aaa red', 'Bbb green'], array_column($feature['values']['items'], 'value'));
        $this->assertSame([['alias_id' => $aliasId, 'variable' => 'mcpcase', 'value' => 'red-gen']], $feature['values']['items'][0]['aliases']);
        $this->assertSame([], $feature['values']['items'][1]['aliases']);
        $this->assertSame(['Ccc blue'], array_column($second->structured['feature']['values']['items'], 'value'));
        $this->assertSame(2, $second->structured['feature']['values']['page']);
        $this->assertContains('{$f_alias_mcpcase}', $first->structured['placeholders']);
        $this->assertContains('{$o_alias_mcpcase_2}', $first->structured['placeholders']);
    }

    public function testAliasKindWithoutFeatureOmitsFeatureBlock(): void
    {
        $result = $this->call(['kind' => 'alias']);

        $this->assertFalse($result->isError, $result->text);
        $this->assertArrayNotHasKey('feature', $result->structured);
        $this->assertIsList($result->structured['aliases']);
    }

    public function testAliasKindUnknownFeatureAndLimitAreRejected(): void
    {
        $this->assertTrue($this->call(['kind' => 'alias', 'feature_id' => 2_000_000_000])->isError);
        $this->assertTrue($this->call(['kind' => 'alias', 'feature_id' => $this->featureId, 'limit' => 101])->isError);
    }

    public function testPermissionFollowsKind(): void
    {
        $managerWithoutProducts = ['products', 'seo_filter_patterns'];

        $product = $this->call(['kind' => 'product', 'category_id' => 0], $managerWithoutProducts);
        $filter = $this->call(['kind' => 'filter', 'category_id' => 0], $managerWithoutProducts);
        $alias = $this->call(['kind' => 'alias'], $managerWithoutProducts);

        $this->assertTrue($product->isError);
        $this->assertStringContainsString('Permission denied', $product->text);
        $this->assertStringContainsString('seo_patterns', $product->text);
        $this->assertFalse($filter->isError, $filter->text);
        $this->assertTrue($alias->isError);
        $this->assertStringContainsString('features_aliases', $alias->text);
    }

    public function testBadArgumentsAreRejected(): void
    {
        $this->assertTrue($this->call(['kind' => 'bogus'])->isError);
        $this->assertTrue($this->call(['kind' => 'filter'])->isError);
        $this->assertTrue($this->call(['kind' => 'product', 'category_id' => -1])->isError);
        $this->assertTrue($this->call(['category_id' => 0])->isError);
    }

    public function testPlaceholdersAreStaticPerKind(): void
    {
        $this->assertSame(SeoPlaceholders::FILTER, array_slice($this->call(['kind' => 'filter', 'category_id' => 0])->structured['placeholders'], 0, count(SeoPlaceholders::FILTER)));
        $this->assertSame(SeoPlaceholders::PRODUCT, array_slice($this->call(['kind' => 'product', 'category_id' => 0])->structured['placeholders'], 0, count(SeoPlaceholders::PRODUCT)));
    }

    /** @param list<array<string, mixed>> $items */
    private function set(array $items, bool $dryRun = false, array $permissions = ['products', 'seo_filter_patterns']): ToolResult
    {
        return $this->setTool->call(['items' => $items, 'dry_run' => $dryRun], new Principal(7, 3, ['catalog:write'], $permissions), new CallContext('req-2', '127.0.0.1'));
    }

    /** @return array<string, mixed> */
    private function only(ToolResult $result): array
    {
        $this->assertCount(1, $result->structured['results']);

        return $result->structured['results'][0];
    }

    private function newFeature(string $name, bool $inFilter = true, ?int $categoryId = null): int
    {
        $id = (int) $this->entities->get(FeaturesEntity::class)->add(['name' => $name, 'url' => 'mcpseo-' . strtolower(str_replace(' ', '-', $name)), 'visible' => 1, 'in_filter' => (int) $inFilter]);
        if ($categoryId !== null) {
            $this->pdo->perform("INSERT INTO {$this->prefix}categories_features (category_id, feature_id) VALUES (?, ?)", [$categoryId, $id]);
        }

        return $id;
    }

    /** @return list<int> */
    private function patternIds(int $categoryId): array
    {
        return array_map(
            static fn(object $row): int => (int) $row->id,
            array_values((array) $this->entities->get(SEOFilterPatternsEntity::class)->find(['category_id' => $categoryId])),
        );
    }

    public function testFilterPatternCreatesThenUpdatesSameRowForAnyFeature(): void
    {
        $first = $this->only($this->set([['category_id' => $this->rootId, 'type' => 'brand', 'feature_id' => 0, 'h1' => 'First {$brand}']]));
        $second = $this->only($this->set([['category_id' => $this->rootId, 'type' => 'brand', 'h1' => 'Second {$brand}']]));

        $this->assertSame('created', $first['status'], json_encode($first));
        $this->assertSame('updated', $second['status'], json_encode($second));
        $this->assertSame($first['entity_id'], $second['entity_id']);
        $this->assertCount(1, $this->patternIds($this->rootId));
        $stored = $this->entities->get(SEOFilterPatternsEntity::class)->get($first['entity_id']);
        $this->assertNull($stored->feature_id);
        $this->assertSame('Second {$brand}', $stored->h1);
        $this->assertSame(['before' => 'First {$brand}', 'after' => 'Second {$brand}'], $second['changes']['h1']);
        $this->assertSame('unchanged', $this->only($this->set([['category_id' => $this->rootId, 'type' => 'brand', 'h1' => 'Second {$brand}']]))['status']);
    }

    public function testFilterPatternRefusesReversedFeatureFeature(): void
    {
        $a = $this->newFeature('Mcpseo Aaa', true, $this->rootId);
        $b = $this->newFeature('Mcpseo Bbb', true, $this->rootId);
        $created = $this->only($this->set([['category_id' => $this->rootId, 'type' => 'feature_feature', 'feature_id' => $a, 'second_feature_id' => $b, 'h1' => 'AB']]));
        $this->assertSame('created', $created['status'], json_encode($created));

        $reversed = $this->only($this->set([['category_id' => $this->rootId, 'type' => 'feature_feature', 'feature_id' => $b, 'second_feature_id' => $a, 'h1' => 'BA']]));

        $this->assertSame('error', $reversed['status']);
        $message = implode(' ', $reversed['errors']);
        $this->assertStringContainsString('reverse order', $message);
        $this->assertLessThan(strpos($message, 'Mcpseo Bbb'), strpos($message, 'Mcpseo Aaa'));
        $this->assertCount(1, $this->patternIds($this->rootId));
        $same = $this->only($this->set([['category_id' => $this->rootId, 'type' => 'feature_feature', 'feature_id' => $a, 'second_feature_id' => $b, 'h1' => 'AB2']]));
        $this->assertSame('updated', $same['status']);
    }

    public function testFilterPatternRefusesDuplicateKeyRows(): void
    {
        $patterns = $this->entities->get(SEOFilterPatternsEntity::class);
        $ids = [
            (int) $patterns->add(['category_id' => $this->rootId, 'type' => 'brand', 'feature_id' => null, 'second_feature_id' => null]),
            (int) $patterns->add(['category_id' => $this->rootId, 'type' => 'brand', 'feature_id' => null, 'second_feature_id' => null]),
        ];

        $result = $this->only($this->set([['category_id' => $this->rootId, 'type' => 'brand', 'h1' => 'X']]));

        $this->assertSame('error', $result['status']);
        $this->assertStringContainsString(implode(', ', $ids), implode(' ', $result['errors']));
    }

    public function testFilterPatternNeedsFeatureLinkedToCategory(): void
    {
        $unlinked = $this->newFeature('Mcpseo Unlinked');
        $hidden = $this->newFeature('Mcpseo Hidden', false, $this->rootId);

        $notLinked = $this->only($this->set([['category_id' => $this->rootId, 'type' => 'feature', 'feature_id' => $unlinked, 'h1' => 'X']]));
        $notInFilter = $this->only($this->set([['category_id' => $this->rootId, 'type' => 'feature', 'feature_id' => $hidden, 'h1' => 'X']]));
        $general = $this->only($this->set([['category_id' => 0, 'scope' => 'default', 'type' => 'feature', 'feature_id' => $unlinked, 'h1' => 'Mcpseo general']]));

        $this->assertSame('error', $notLinked['status']);
        $this->assertSame('error', $notInFilter['status']);
        $this->assertSame('created', $general['status'], json_encode($general));
    }

    public function testFilterPatternTypeMustMatchFeatures(): void
    {
        $feature = $this->newFeature('Mcpseo Typed', true, $this->rootId);

        $brandWithFeature = $this->only($this->set([['category_id' => $this->rootId, 'type' => 'brand', 'feature_id' => $feature, 'h1' => 'X']]));
        $featureWithSecond = $this->only($this->set([['category_id' => $this->rootId, 'type' => 'feature', 'feature_id' => $feature, 'second_feature_id' => $feature, 'h1' => 'X']]));

        $this->assertSame('error', $brandWithFeature['status']);
        $this->assertSame('error', $featureWithSecond['status']);
        $this->assertSame([], $this->patternIds($this->rootId));
    }

    public function testDefaultFilterPatternNeedsScopeDefault(): void
    {
        $without = $this->only($this->set([['category_id' => 0, 'type' => 'brand', 'h1' => 'Mcpseo general']]));
        $this->assertSame('error', $without['status']);
        $this->assertStringContainsString('scope', implode(' ', $without['errors']));

        $dry = $this->only($this->set([['category_id' => 0, 'scope' => 'default', 'type' => 'brand', 'h1' => 'Mcpseo general']], true));
        $this->assertSame('dry_run', $dry['status'], json_encode($dry));
        $this->assertMatchesRegularExpression('/up to \d+ visible categories/', $dry['changes']['warning']);

        $rootOwn = $this->entities->get(SEOFilterPatternsEntity::class)->add(['category_id' => $this->rootId, 'type' => 'brand', 'feature_id' => null, 'second_feature_id' => null]);
        $this->assertGreaterThan(0, $rootOwn);
        $afterOwn = $this->only($this->set([['category_id' => 0, 'scope' => 'default', 'type' => 'brand', 'h1' => 'Mcpseo general']], true));
        preg_match('/up to (\d+) /', $dry['changes']['warning'], $before);
        preg_match('/up to (\d+) /', $afterOwn['changes']['warning'], $after);
        $this->assertSame((int) $before[1] - 1, (int) $after[1], 'a category with its own pattern drops out of the count');

        $scopeOnCategory = $this->only($this->set([['category_id' => $this->rootId, 'scope' => 'default', 'type' => 'brand', 'h1' => 'X']]));
        $this->assertSame('error', $scopeOnCategory['status']);
    }

    public function testFilterPatternDeleteRemovesAllLanguages(): void
    {
        $created = $this->only($this->set([['category_id' => $this->rootId, 'type' => 'brand', 'h1' => 'Doomed']]));
        $id = $created['entity_id'];
        foreach ($this->languages->getAllLanguages() as $language) {
            $this->pdo->perform(
                "INSERT INTO {$this->prefix}lang_seo_filter_patterns (seo_filter_pattern_id, lang_id, h1) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE h1 = VALUES(h1)",
                [$id, (int) $language->id, 'Doomed ' . $language->label],
            );
        }

        $dry = $this->only($this->set([['category_id' => $this->rootId, 'type' => 'brand', 'delete' => true]], true));
        $this->assertSame('dry_run', $dry['status']);
        $this->assertCount(1, $this->patternIds($this->rootId));

        $deleted = $this->only($this->set([['category_id' => $this->rootId, 'type' => 'brand', 'delete' => true]]));

        $this->assertSame('deleted', $deleted['status'], json_encode($deleted));
        $this->assertSame($id, $deleted['entity_id']);
        $this->assertSame([], $this->patternIds($this->rootId));
        $this->assertSame(0, (int) $this->pdo->fetchValue("SELECT COUNT(*) FROM {$this->prefix}lang_seo_filter_patterns WHERE seo_filter_pattern_id = ?", [$id]));
        $again = $this->only($this->set([['category_id' => $this->rootId, 'type' => 'brand', 'delete' => true]]));
        $this->assertSame('error', $again['status']);
    }

    public function testDeleteSummaryCountsDeleted(): void
    {
        $this->set([['category_id' => $this->rootId, 'type' => 'brand', 'h1' => 'Doomed']]);

        $result = $this->set([['category_id' => $this->rootId, 'type' => 'brand', 'delete' => true]]);

        $this->assertSame(1, $result->structured['summary']['deleted']);
        $this->assertStringContainsString('1 deleted', $result->text);
    }

    public function testDeleteWithFieldsRefused(): void
    {
        $this->set([['category_id' => $this->rootId, 'type' => 'brand', 'h1' => 'Keep']]);

        $result = $this->only($this->set([['category_id' => $this->rootId, 'type' => 'brand', 'delete' => true, 'h1' => 'Other']]));

        $this->assertSame('error', $result['status']);
        $this->assertCount(1, $this->patternIds($this->rootId));
    }

    public function testNewFilterPatternReportsEmptyLanguages(): void
    {
        $others = array_values(array_filter(
            array_map(fn(object $l): string => (string) $l->label, array_values((array) $this->languages->getAllLanguages())),
            fn(string $label): bool => (int) $this->languages->getLangId() !== (int) $this->languageIdOf($label),
        ));
        if ($others === []) {
            $this->markTestSkipped('у магазині одна мова');
        }

        $created = $this->only($this->set([['category_id' => $this->rootId, 'type' => 'brand', 'h1' => 'Only here']]));

        $this->assertSame($others, $created['changes']['empty_languages']);
        $this->assertSame(1, (int) $this->pdo->fetchValue("SELECT COUNT(*) FROM {$this->prefix}lang_seo_filter_patterns WHERE seo_filter_pattern_id = ?", [$created['entity_id']]));
    }

    private function languageLabel(int $langId): string
    {
        foreach ($this->languages->getAllLanguages() as $language) {
            if ((int) $language->id === $langId) {
                return (string) $language->label;
            }
        }

        return '';
    }

    private function languageIdOf(string $label): int
    {
        foreach ($this->languages->getAllLanguages() as $language) {
            if ((string) $language->label === $label) {
                return (int) $language->id;
            }
        }

        return 0;
    }

    public function testPlaceholdersSurviveCleaningAndUnknownWarns(): void
    {
        $result = $this->only($this->set([['category_id' => $this->rootId, 'type' => 'brand', 'h1' => '{$brand} {$nope}', 'annotation' => '<p>{$category} {$other}</p>']]));

        $this->assertSame('created', $result['status'], json_encode($result));
        $stored = $this->entities->get(SEOFilterPatternsEntity::class)->get($result['entity_id']);
        $this->assertSame('{$brand} {$nope}', $stored->h1);
        $this->assertSame('<p>{$category} {$other}</p>', $stored->annotation);
        $this->assertStringContainsString('{$nope}', $result['changes']['warning']);
        $this->assertStringContainsString('{$other}', $result['changes']['warning']);
        $this->assertStringNotContainsString('{$brand}', $result['changes']['warning']);
    }

    public function testFilterPatternDryRunWritesNothingAndBadItemsAreRefused(): void
    {
        $dry = $this->only($this->set([['category_id' => $this->rootId, 'type' => 'brand', 'h1' => 'Dry']], true));
        $this->assertSame('dry_run', $dry['status']);
        $this->assertSame([], $this->patternIds($this->rootId));

        $this->assertSame('error', $this->only($this->set([['category_id' => 2_000_000_000, 'type' => 'brand', 'h1' => 'X']]))['status']);
        $this->assertSame('error', $this->only($this->set([['category_id' => $this->rootId, 'type' => 'brand']]))['status']);
        $this->assertSame('error', $this->only($this->set([['category_id' => $this->rootId, 'type' => 'bogus', 'h1' => 'X']]))['status']);
        $this->assertSame('error', $this->only($this->set([['category_id' => $this->rootId, 'type' => 'brand', 'h1' => 'X', 'nope' => 1]]))['status']);
    }

    /** @param list<array<string, mixed>> $items */
    private function setProduct(array $items, bool $dryRun = false, array $permissions = ['products', 'seo_patterns']): ToolResult
    {
        return $this->productTool->call(['items' => $items, 'dry_run' => $dryRun], new Principal(7, 3, ['catalog:write'], $permissions), new CallContext('req-3', '127.0.0.1'));
    }

    /** @return array<string, string> */
    private function categoryAutoFields(int $categoryId): array
    {
        $this->entities->get(CategoriesEntity::class)->initCategories();
        $category = $this->entities->get(CategoriesEntity::class)->get($categoryId);
        $fields = [];
        foreach (McpSeoPatternsReader::PRODUCT_FIELDS as $field) {
            $fields[$field] = (string) $category->{$field};
        }

        return $fields;
    }

    /** @return array{0: int, 1: int} main language id and another language id */
    private function twoLanguages(): array
    {
        $ids = array_map(static fn(object $l): int => (int) $l->id, array_values((array) $this->languages->getAllLanguages()));
        if (count($ids) < 2) {
            $this->markTestSkipped('у магазині одна мова');
        }
        $main = (int) $this->languages->getLangId();

        return [$main, current(array_diff($ids, [$main]))];
    }

    private function storeDefaultPattern(int $langId, array $pattern): string
    {
        $stored = serialize($pattern);
        $this->pdo->perform("DELETE FROM {$this->prefix}settings_lang WHERE param = 'default_products_seo_pattern' AND lang_id = ?", [$langId]);
        $this->pdo->perform("INSERT INTO {$this->prefix}settings_lang (param, lang_id, value) VALUES ('default_products_seo_pattern', ?, ?)", [$langId, $stored]);

        return $stored;
    }

    private function storedDefaultPattern(int $langId): string
    {
        return (string) $this->pdo->fetchValue("SELECT value FROM {$this->prefix}settings_lang WHERE param = 'default_products_seo_pattern' AND lang_id = ?", [$langId]);
    }

    public function testCategoryProductPatternUpdatesOnlyGivenField(): void
    {
        $this->entities->get(CategoriesEntity::class)->update($this->rootId, ['auto_h1' => 'Old {$product}', 'auto_meta_title' => 'Keep title', 'auto_annotation' => '<p>Keep</p>']);

        $result = $this->only($this->setProduct([['category_id' => $this->rootId, 'auto_h1' => 'New {$product}']]));

        $this->assertSame('updated', $result['status'], json_encode($result));
        $this->assertSame($this->rootId, $result['entity_id']);
        $fields = $this->categoryAutoFields($this->rootId);
        $this->assertSame('New {$product}', $fields['auto_h1']);
        $this->assertSame('Keep title', $fields['auto_meta_title']);
        $this->assertSame('<p>Keep</p>', $fields['auto_annotation']);

        $again = $this->only($this->setProduct([['category_id' => $this->rootId, 'auto_h1' => 'New {$product}']]));
        $this->assertSame('unchanged', $again['status']);
    }

    public function testEmptyStringClearsCategoryField(): void
    {
        $this->entities->get(CategoriesEntity::class)->update($this->rootId, ['auto_h1' => 'Root {$product}']);
        $this->entities->get(CategoriesEntity::class)->update($this->childId, ['auto_h1' => 'Child {$product}']);

        $result = $this->only($this->setProduct([['category_id' => $this->childId, 'auto_h1' => '']]));

        $this->assertSame('updated', $result['status'], json_encode($result));
        $this->assertSame('', $this->categoryAutoFields($this->childId)['auto_h1']);
        $reader = new McpSeoPatternsReader($this->entities, $this->languages, $this->settings);
        $effective = $reader->productPatterns($this->childId, null)['effective']['auto_h1'];
        $this->assertSame(['value' => 'Root {$product}', 'from_category_id' => $this->rootId], $effective);
    }

    public function testDefaultProductPatternKeepsOtherKeysAndLanguage(): void
    {
        [$main, $other] = $this->twoLanguages();
        $six = ['auto_meta_title' => 'T', 'auto_meta_keywords' => 'K', 'auto_meta_desc' => 'D', 'auto_annotation' => '<p>A</p>', 'auto_description' => '<p>Desc</p>', 'auto_h1' => 'Old'];
        $this->storeDefaultPattern($other, $six);
        $mainStored = $this->storeDefaultPattern($main, ['auto_h1' => 'Main h1', 'auto_meta_title' => 'Main title']);

        $result = $this->only($this->setProduct([['category_id' => 0, 'scope' => 'default', 'lang' => $this->languageLabel($other), 'auto_h1' => 'New {$product}']]));

        $this->assertSame('updated', $result['status'], json_encode($result));
        $this->assertNull($result['entity_id']);
        $this->assertSame(serialize(['auto_h1' => 'New {$product}'] + $six), $this->storedDefaultPattern($other));
        $this->assertSame($mainStored, $this->storedDefaultPattern($main), 'the other language stays byte for byte');
        $this->assertSame($main, (int) $this->languages->getLangId());
    }

    public function testDefaultProductPatternNeedsScopeDefault(): void
    {
        // На чистій установці загального шаблону ще немає, а без нього інструмент відмовляє.
        $this->storeDefaultPattern((int) $this->languages->getLangId(), ['auto_h1' => 'Seed']);
        $without = $this->only($this->setProduct([['category_id' => 0, 'auto_h1' => 'X']]));
        $this->assertSame('error', $without['status']);
        $this->assertStringContainsString('scope', implode(' ', $without['errors']));

        $scopeOnCategory = $this->only($this->setProduct([['category_id' => $this->rootId, 'scope' => 'default', 'auto_h1' => 'X']]));
        $this->assertSame('error', $scopeOnCategory['status']);

        $dry = $this->only($this->setProduct([['category_id' => 0, 'scope' => 'default', 'auto_h1' => 'X']], true));
        $this->assertSame('dry_run', $dry['status'], json_encode($dry));
        $this->assertMatchesRegularExpression('/up to \d+ visible products/', $dry['changes']['warning']);
    }

    public function testDefaultWarningCountDropsProductsInCategoriesWithOwnField(): void
    {
        // На чистій установці загального шаблону ще немає, а без нього інструмент відмовляє.
        $this->storeDefaultPattern((int) $this->languages->getLangId(), ['auto_h1' => 'Seed']);
        $this->pdo->perform("INSERT INTO {$this->prefix}products (name, url, visible) VALUES ('Mcpseo p', 'mcpseo-p', 1)");
        $productId = (int) $this->pdo->lastInsertId();
        $this->pdo->perform("INSERT INTO {$this->prefix}products_categories (product_id, category_id, position) VALUES (?, ?, 0)", [$productId, $this->childId]);
        $item = [['category_id' => 0, 'scope' => 'default', 'auto_h1' => 'X']];
        $count = fn(): int => (int) (preg_match('/up to (\d+) visible products/', $this->only($this->setProduct($item, true))['changes']['warning'], $m) ? $m[1] : -1);
        $this->entities->get(CategoriesEntity::class)->update($this->rootId, ['auto_h1' => '']);
        $before = $count();

        $this->entities->get(CategoriesEntity::class)->update($this->rootId, ['auto_h1' => 'Root own']);

        $this->assertSame($before - 1, $count(), 'the ancestor field covers the child category');
    }

    public function testProductPatternWarnsOnUnknownPlaceholderAndKeepsKnownOnes(): void
    {
        $result = $this->only($this->setProduct([['category_id' => $this->rootId, 'auto_h1' => '{$product} {$nope}', 'auto_annotation' => '<p>{$sku} {$other}</p>']]));

        $this->assertSame('updated', $result['status'], json_encode($result));
        $fields = $this->categoryAutoFields($this->rootId);
        $this->assertSame('{$product} {$nope}', $fields['auto_h1']);
        $this->assertSame('<p>{$sku} {$other}</p>', $fields['auto_annotation']);
        $this->assertStringContainsString('{$nope}', $result['changes']['warning']);
        $this->assertStringContainsString('{$other}', $result['changes']['warning']);
        $this->assertStringNotContainsString('{$product}', $result['changes']['warning']);
    }

    public function testProductPatternDryRunWritesNothingAndBadItemsAreRefused(): void
    {
        $dry = $this->only($this->setProduct([['category_id' => $this->rootId, 'auto_h1' => 'Dry']], true));
        $this->assertSame('dry_run', $dry['status'], json_encode($dry));
        $this->assertSame('', $this->categoryAutoFields($this->rootId)['auto_h1']);

        $this->assertSame('error', $this->only($this->setProduct([['category_id' => $this->rootId]]))['status']);
        $this->assertSame('error', $this->only($this->setProduct([['category_id' => 2_000_000_000, 'auto_h1' => 'X']]))['status']);
        $this->assertSame('error', $this->only($this->setProduct([['category_id' => $this->rootId, 'auto_meta_title' => str_repeat('x', 513)]]))['status']);
        $this->assertSame('error', $this->only($this->setProduct([['category_id' => $this->rootId, 'auto_h1' => str_repeat('x', 256)]]))['status']);
        $this->assertSame('error', $this->only($this->setProduct([['category_id' => $this->rootId, 'auto_h1' => 'X', 'bogus' => 1]]))['status']);
    }

    /** @param list<array<string, mixed>> $items */
    private function aliasSet(array $items, bool $dryRun = false, array $permissions = ['products', 'features_aliases']): ToolResult
    {
        return $this->aliasTool->call(['items' => $items, 'dry_run' => $dryRun], new Principal(7, 3, ['catalog:write'], $permissions), new CallContext('req-3', '127.0.0.1'));
    }

    private function newAlias(string $variable, string $name = 'Mcp case'): int
    {
        return (int) $this->entities->get(FeaturesAliasesEntity::class)->add(['variable' => $variable, 'name' => $name]);
    }

    private function newFeatureValue(string $value): int
    {
        return (int) $this->entities->get(FeaturesValuesEntity::class)->add(['feature_id' => $this->featureId, 'value' => $value, 'translit' => 'mcpseo-' . md5($value), 'position' => 1]);
    }

    private function rowCount(string $sql, array $bind = []): int
    {
        return (int) $this->pdo->fetchValue(str_replace('{p}', $this->prefix, $sql), $bind);
    }

    public function testAliasCreateReturnsVariable(): void
    {
        $generated = $this->only($this->aliasSet([['op' => 'alias', 'name' => 'Mcp genitive']]));
        $this->assertSame('created', $generated['status'], json_encode($generated));
        $variable = $generated['changes']['variable']['after'] ?? $generated['changes']['variable'];
        $this->assertMatchesRegularExpression('/^[a-z0-9_]+$/', $variable);
        $this->assertSame($variable, (string) $this->pdo->fetchValue("SELECT variable FROM {$this->prefix}features_aliases WHERE id = ?", [$generated['entity_id']]));

        $explicit = $this->only($this->aliasSet([['op' => 'alias', 'name' => 'Mcp dative', 'variable' => 'mcpdat']]));
        $this->assertSame('created', $explicit['status'], json_encode($explicit));
        $this->assertSame(1, $this->rowCount('SELECT COUNT(*) FROM {p}features_aliases WHERE variable = ?', ['mcpdat']));

        $taken = $this->only($this->aliasSet([['op' => 'alias', 'name' => 'Other', 'variable' => 'mcpdat']]));
        $this->assertSame('error', $taken['status']);
        $this->assertSame(1, $this->rowCount('SELECT COUNT(*) FROM {p}features_aliases WHERE variable = ?', ['mcpdat']));

        foreach (['Bad-Var', 'UPPER', 'with space', '', str_repeat('a', 101)] as $bad) {
            $this->assertSame('error', $this->only($this->aliasSet([['op' => 'alias', 'name' => 'X', 'variable' => $bad]]))['status'], 'variable ' . $bad);
        }
    }

    public function testAliasCreateDryRunShowsVariableAndWritesNothing(): void
    {
        $before = $this->rowCount('SELECT COUNT(*) FROM {p}features_aliases');

        $dry = $this->only($this->aliasSet([['op' => 'alias', 'name' => 'Mcp ablative']], true));

        $this->assertSame('dry_run', $dry['status'], json_encode($dry));
        $this->assertNull($dry['entity_id']);
        $this->assertMatchesRegularExpression('/mcp/', json_encode($dry['changes']));
        $this->assertSame($before, $this->rowCount('SELECT COUNT(*) FROM {p}features_aliases'));
    }

    public function testAliasRenameKeepsVariable(): void
    {
        $id = $this->newAlias('mcprename', 'Old name');

        $renamed = $this->only($this->aliasSet([['op' => 'alias', 'id' => $id, 'name' => 'New name']]));

        $this->assertSame('updated', $renamed['status'], json_encode($renamed));
        $this->assertSame($id, $renamed['entity_id']);
        $this->assertSame('New name', (string) $this->pdo->fetchValue("SELECT name FROM {$this->prefix}lang_features_aliases WHERE feature_alias_id = ? AND lang_id = ?", [$id, (int) $this->languages->getLangId()]));
        $this->assertSame('unchanged', $this->only($this->aliasSet([['op' => 'alias', 'id' => $id, 'name' => 'New name']]))['status']);
        $this->assertSame('error', $this->only($this->aliasSet([['op' => 'alias', 'id' => $id, 'name' => 'X', 'variable' => 'other']]))['status']);
        $this->assertSame('error', $this->only($this->aliasSet([['op' => 'alias', 'id' => 2_000_000_000, 'name' => 'X']]))['status']);
        $this->assertSame('mcprename', (string) $this->pdo->fetchValue("SELECT variable FROM {$this->prefix}features_aliases WHERE id = ?", [$id]));
    }

    public function testAliasDeleteNeedsConfirmVariable(): void
    {
        $aliasId = $this->newAlias('mcpdoomed');
        $valueId = $this->newFeatureValue('Doomed value');
        $this->aliasSet([['op' => 'feature_value', 'feature_id' => $this->featureId, 'alias_id' => $aliasId, 'value' => 'feature-gen']]);
        $this->aliasSet([['op' => 'option_value', 'feature_value_id' => $valueId, 'alias_id' => $aliasId, 'value' => 'option-gen']]);
        [, $otherLang] = $this->twoLanguages();
        $this->aliasSet([['op' => 'option_value', 'feature_value_id' => $valueId, 'alias_id' => $aliasId, 'lang' => $this->languageLabel($otherLang), 'value' => 'option-gen-2']]);
        $this->aliasSet([['op' => 'feature_value', 'feature_id' => $this->featureId, 'alias_id' => $aliasId, 'lang' => $this->languageLabel($otherLang), 'value' => 'feature-gen-2']]);
        $this->assertSame(2, $this->rowCount('SELECT COUNT(*) FROM {p}features_values_aliases_values WHERE feature_alias_id = ?', [$aliasId]));

        $this->assertSame('error', $this->only($this->aliasSet([['op' => 'alias', 'id' => $aliasId, 'delete' => true]]))['status']);
        $this->assertSame('error', $this->only($this->aliasSet([['op' => 'alias', 'id' => $aliasId, 'delete' => true, 'confirm_variable' => 'wrong']]))['status']);
        $dry = $this->only($this->aliasSet([['op' => 'alias', 'id' => $aliasId, 'delete' => true, 'confirm_variable' => 'mcpdoomed']], true));
        $this->assertSame('dry_run', $dry['status'], json_encode($dry));
        $this->assertSame(1, $this->rowCount('SELECT COUNT(*) FROM {p}features_aliases WHERE id = ?', [$aliasId]));

        $deleted = $this->only($this->aliasSet([['op' => 'alias', 'variable' => 'mcpdoomed', 'delete' => true, 'confirm_variable' => 'mcpdoomed']]));

        $this->assertSame('deleted', $deleted['status'], json_encode($deleted));
        $this->assertSame(0, $this->rowCount('SELECT COUNT(*) FROM {p}features_aliases WHERE id = ?', [$aliasId]));
        $this->assertSame(0, $this->rowCount('SELECT COUNT(*) FROM {p}lang_features_aliases WHERE feature_alias_id = ?', [$aliasId]));
        $this->assertSame(0, $this->rowCount('SELECT COUNT(*) FROM {p}features_aliases_values WHERE feature_alias_id = ?', [$aliasId]));
        $this->assertSame(0, $this->rowCount('SELECT COUNT(*) FROM {p}features_values_aliases_values WHERE feature_alias_id = ?', [$aliasId]));
        $this->assertSame(0, $this->rowCount('SELECT COUNT(*) FROM {p}lang_features_aliases_values WHERE value IN (?, ?)', ['feature-gen', 'feature-gen-2']));
    }

    public function testFeatureValueAliasEmptyInAllLanguagesDeletesRow(): void
    {
        [$main, $other] = $this->twoLanguages();
        $aliasId = $this->newAlias('mcpfv');
        $item = fn(int $lang, string $value): array => ['op' => 'feature_value', 'feature_id' => $this->featureId, 'alias_id' => $aliasId, 'lang' => $this->languageLabel($lang), 'value' => $value];
        $rows = fn(): int => $this->rowCount('SELECT COUNT(*) FROM {p}features_aliases_values WHERE feature_id = ? AND feature_alias_id = ?', [$this->featureId, $aliasId]);

        $this->assertSame('unchanged', $this->only($this->aliasSet([$item($main, '')]))['status']);
        $this->assertSame(0, $rows());

        $r = $this->only($this->aliasSet([$item($main, 'main-gen')])); $this->assertSame('created', $r['status'], json_encode($r));
        $this->assertSame('updated', $this->only($this->aliasSet([$item($other, 'other-gen')]))['status']);
        $this->assertSame(1, $rows());

        $this->assertSame('updated', $this->only($this->aliasSet([$item($main, '')]))['status']);
        $this->assertSame(1, $rows(), 'the other language still has a value');

        $last = $this->only($this->aliasSet([$item($other, '')]));
        $this->assertSame('deleted', $last['status'], json_encode($last));
        $this->assertSame(0, $rows());
        $this->assertSame(0, $this->rowCount('SELECT COUNT(*) FROM {p}lang_features_aliases_values WHERE value IN (?, ?)', ['main-gen', 'other-gen']));
    }

    public function testOptionValueAliasReplacesRowForLanguage(): void
    {
        [$main, $other] = $this->twoLanguages();
        $aliasId = $this->newAlias('mcpov');
        $valueId = $this->newFeatureValue('Ov value');
        $item = fn(int $lang, string $value): array => ['op' => 'option_value', 'feature_value_id' => $valueId, 'alias_id' => $aliasId, 'lang' => $this->languageLabel($lang), 'value' => $value];
        $rows = fn(int $lang): array => $this->pdo->fetchCol("SELECT value FROM {$this->prefix}features_values_aliases_values WHERE feature_value_id = ? AND feature_alias_id = ? AND lang_id = ?", [$valueId, $aliasId, $lang]);

        $this->assertSame('created', $this->only($this->aliasSet([$item($other, 'ua-first')]))['status']);
        $this->assertSame('created', $this->only($this->aliasSet([$item($main, 'ru-first')]))['status']);
        $this->assertSame('updated', $this->only($this->aliasSet([$item($main, 'ru-second')]))['status']);
        $this->assertSame('unchanged', $this->only($this->aliasSet([$item($main, 'ru-second')]))['status']);

        $this->assertSame(['ru-second'], $rows($main));
        $this->assertSame(['ua-first'], $rows($other));
        $this->assertSame($this->featureId, (int) $this->pdo->fetchValue("SELECT feature_id FROM {$this->prefix}features_values_aliases_values WHERE feature_value_id = ? AND lang_id = ?", [$valueId, $main]));

        $this->assertSame('deleted', $this->only($this->aliasSet([$item($main, '')]))['status']);
        $this->assertSame([], $rows($main));
        $this->assertSame(['ua-first'], $rows($other));
        $this->assertSame('unchanged', $this->only($this->aliasSet([$item($main, '')]))['status']);
    }

    public function testAliasValueRefusesBadReferencesLimitsAndForeignKeys(): void
    {
        $aliasId = $this->newAlias('mcpref');
        $valueId = $this->newFeatureValue('Ref value');
        $bad = [
            ['op' => 'feature_value', 'feature_id' => 2_000_000_000, 'alias_id' => $aliasId, 'value' => 'x'],
            ['op' => 'feature_value', 'feature_id' => $this->featureId, 'alias_id' => 2_000_000_000, 'value' => 'x'],
            ['op' => 'feature_value', 'feature_id' => $this->featureId, 'alias_id' => $aliasId, 'value' => str_repeat('x', 256)],
            ['op' => 'feature_value', 'feature_id' => $this->featureId, 'alias_id' => $aliasId, 'value' => 'x', 'feature_value_id' => $valueId],
            ['op' => 'option_value', 'feature_value_id' => 2_000_000_000, 'alias_id' => $aliasId, 'value' => 'x'],
            ['op' => 'option_value', 'feature_value_id' => $valueId, 'alias_id' => 2_000_000_000, 'value' => 'x'],
            ['op' => 'option_value', 'feature_value_id' => $valueId, 'alias_id' => $aliasId, 'value' => str_repeat('x', 256)],
            ['op' => 'option_value', 'feature_value_id' => $valueId, 'alias_id' => $aliasId, 'value' => 'x', 'feature_id' => $this->featureId],
            ['op' => 'option_value', 'feature_value_id' => $valueId, 'alias_id' => $aliasId, 'value' => 'x', 'delete' => true],
            ['op' => 'alias', 'name' => 'X', 'value' => 'x'],
            ['op' => 'alias', 'name' => str_repeat('x', 256)],
            ['op' => 'alias', 'name' => ''],
            ['op' => 'alias', 'id' => $aliasId, 'confirm_variable' => 'mcpref', 'name' => 'X'],
            ['op' => 'bogus'],
            ['name' => 'X'],
        ];
        foreach ($bad as $i => $item) {
            $this->assertSame('error', $this->only($this->aliasSet([$item]))['status'], 'case ' . $i . ': ' . json_encode($item));
        }
        $this->assertSame(0, $this->rowCount('SELECT COUNT(*) FROM {p}features_values_aliases_values WHERE feature_alias_id = ?', [$aliasId]));
        $this->assertSame(0, $this->rowCount('SELECT COUNT(*) FROM {p}features_aliases_values WHERE feature_alias_id = ?', [$aliasId]));
    }

    public function testOptionValueDryRunWritesNothing(): void
    {
        $aliasId = $this->newAlias('mcpdry');
        $valueId = $this->newFeatureValue('Dry value');

        $dry = $this->only($this->aliasSet([['op' => 'option_value', 'feature_value_id' => $valueId, 'alias_id' => $aliasId, 'value' => 'x']], true));

        $this->assertSame('dry_run', $dry['status'], json_encode($dry));
        $this->assertSame(0, $this->rowCount('SELECT COUNT(*) FROM {p}features_values_aliases_values WHERE feature_alias_id = ?', [$aliasId]));
    }

    /** @return array<string, mixed> */
    private function lastAuditChanges(string $tool): array
    {
        $json = $this->pdo->fetchValue("SELECT changes FROM {$this->prefix}sviat__mcp_audit WHERE tool = ? ORDER BY id DESC LIMIT 1", [$tool]);

        return json_decode((string) $json, true, 512, JSON_THROW_ON_ERROR);
    }

    public function testFilterPatternDeleteCarriesKeyAndEveryLanguageInAudit(): void
    {
        $id = $this->only($this->set([['category_id' => $this->rootId, 'type' => 'brand', 'h1' => 'Doomed']]))['entity_id'];
        foreach ($this->languages->getAllLanguages() as $language) {
            $this->pdo->perform(
                "INSERT INTO {$this->prefix}lang_seo_filter_patterns (seo_filter_pattern_id, lang_id, h1, meta_title) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE h1 = VALUES(h1), meta_title = VALUES(meta_title)",
                [$id, (int) $language->id, 'Doomed ' . $language->label, 'Title ' . $language->label],
            );
        }

        $row = $this->only($this->set([['category_id' => $this->rootId, 'type' => 'brand', 'delete' => true]]));

        foreach ([$row['changes'], $this->lastAuditChanges('okay_seo_filter_patterns_set')] as $changes) {
            $this->assertSame(['category_id' => $this->rootId, 'type' => 'brand', 'feature_id' => null, 'second_feature_id' => null], $changes['key']);
            foreach ($this->languages->getAllLanguages() as $language) {
                $this->assertSame('Doomed ' . $language->label, $changes['languages'][(string) $language->label]['h1']);
                $this->assertSame('Title ' . $language->label, $changes['languages'][(string) $language->label]['meta_title']);
            }
        }
    }

    public function testAliasCaseDeleteCarriesValuesInAudit(): void
    {
        $aliasId = $this->newAlias('mcpundo');
        $valueId = $this->newFeatureValue('Undo value');
        $this->aliasSet([['op' => 'feature_value', 'feature_id' => $this->featureId, 'alias_id' => $aliasId, 'value' => 'feature-undo']]);
        $this->aliasSet([['op' => 'option_value', 'feature_value_id' => $valueId, 'alias_id' => $aliasId, 'value' => 'option-undo']]);

        $row = $this->only($this->aliasSet([['op' => 'alias', 'id' => $aliasId, 'delete' => true, 'confirm_variable' => 'mcpundo']]));

        $this->assertSame('deleted', $row['status'], json_encode($row));
        foreach ([$row['changes'], $this->lastAuditChanges('okay_feature_aliases_set')] as $changes) {
            $this->assertSame($aliasId, $changes['alias_id']);
            $this->assertSame('mcpundo', $changes['variable']);
            $this->assertSame('Mcp case', $changes['names'][$this->languageLabel((int) $this->languages->getLangId())]);
            $this->assertSame($this->featureId, $changes['feature_values_deleted'][0]['feature_id']);
            $this->assertSame('feature-undo', $changes['feature_values_deleted'][0]['values'][$this->languageLabel((int) $this->languages->getLangId())]);
            $this->assertSame(['feature_value_id' => $valueId, 'feature_id' => $this->featureId, 'lang' => $this->languageLabel((int) $this->languages->getLangId()), 'value' => 'option-undo'], $changes['option_values_deleted'][0]);
            $this->assertSame(1, $changes['option_values_removed']);
        }
    }

    public function testWritesReportTheLanguageWritten(): void
    {
        [, $other] = $this->twoLanguages();
        $label = $this->languageLabel($other);

        $pattern = $this->only($this->set([['category_id' => $this->rootId, 'type' => 'brand', 'lang' => $label, 'h1' => 'Lang h1']]));
        $this->assertSame($label, $pattern['changes']['lang']);

        $case = $this->only($this->aliasSet([['op' => 'alias', 'name' => 'Lang case', 'variable' => 'mcplang', 'lang' => $label]]));
        $this->assertSame($label, $case['changes']['lang']);

        $mainLabel = $this->languageLabel((int) $this->languages->getLangId());
        $product = $this->only($this->setProduct([['category_id' => $this->rootId, 'auto_h1' => 'Lang {$product}']]));
        $this->assertSame($mainLabel, $product['changes']['lang']);
    }
}
