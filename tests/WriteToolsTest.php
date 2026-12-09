<?php

namespace Modules\Sviat\McpServer;

use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogReader;
use Okay\Modules\Sviat\McpServer\Helpers\McpBlogReader;
use Okay\Modules\Sviat\McpServer\Helpers\McpBlogWriter;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogWriter;
use Okay\Modules\Sviat\McpServer\Helpers\McpSeoPatternsWriter;
use Okay\Modules\Sviat\McpServer\Helpers\McpImageStore;
use Okay\Modules\Sviat\McpServer\Mcp\AuditEntry;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ItemResult;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\CallContext;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\ToolInterface;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\ToolRegistry;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\BrandCreateTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\CategoryCreateTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\FeatureCreateTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\CatalogTextsUpdateTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\ImageSetTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\PostUpsertTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\PostVisibilitySetTool;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogFixer;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\FeatureAliasesSetTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\FeatureValuesMergeTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\ProductFixTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\ProductSeoPatternsSetTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\SeoFilterPatternsSetTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\PricesUpdateTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\ProductsUpsertTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\TranslateTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\VisibilitySetTool;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Okay\Modules\Sviat\McpServer\ModuleSettings;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ProductInput;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\PostInput;

#[AllowMockObjectsWithoutExpectations]
class WriteToolsTest extends TestCase
{
    private McpCatalogWriter&MockObject $writer;
    private McpCatalogReader&MockObject $reader;
    private McpAuditHelper&MockObject $audit;
    /** @var list<AuditEntry> */
    private array $entries = [];
    private bool $auditFails = false;

    protected function setUp(): void
    {
        $this->writer = $this->createMock(McpCatalogWriter::class);
        $this->reader = $this->createMock(McpCatalogReader::class);
        $this->entries = [];
        $this->auditFails = false;
        $this->audit = $this->createMock(McpAuditHelper::class);
        $this->audit->method('record')->willReturnCallback(function ($p, $ip, $rid, AuditEntry $e): void {
            if ($this->auditFails) {
                throw new \RuntimeException('audit down');
            }
            $this->entries[] = $e;
        });
    }

    /** @return list<ToolInterface> */
    private function tools(): array
    {
        $log = new NullLogger();

        return [
            new ProductsUpsertTool($this->writer, $this->reader, $this->audit, $log, $this->createStub(ModuleSettings::class)),
            new BrandCreateTool($this->writer, $this->reader, $this->audit, $log),
            new CategoryCreateTool($this->writer, $this->reader, $this->audit, $log),
            new VisibilitySetTool($this->writer, $this->audit, $log),
            new PricesUpdateTool($this->writer, $this->audit, $log),
            new FeatureCreateTool($this->writer, $this->reader, $this->audit, $log),
            new TranslateTool($this->writer, $this->reader, $this->audit, $log, $this->createStub(ModuleSettings::class)),
        ];
    }

    private function upsert(): ProductsUpsertTool
    {
        return new ProductsUpsertTool($this->writer, $this->reader, $this->audit, new NullLogger(), $this->createStub(ModuleSettings::class));
    }

    private function prices(): PricesUpdateTool
    {
        return new PricesUpdateTool($this->writer, $this->audit, new NullLogger());
    }

    private function visibility(): VisibilitySetTool
    {
        return new VisibilitySetTool($this->writer, $this->audit, new NullLogger());
    }

    private function principal(array $scopes, array $permissions = ['products', 'brands', 'categories']): Principal
    {
        return new Principal(7, 3, $scopes, $permissions);
    }

    private function full(): Principal
    {
        return $this->principal(Scope::ALL);
    }

    private function ctx(): CallContext
    {
        return new CallContext('req1', '127.0.0.1');
    }

    private function item(int $index, string $status, ?int $id = null, array $errors = [], array $changes = []): ItemResult
    {
        return new ItemResult($index, $status, $id, $errors, $changes);
    }

    public function testSchemasAreValidJsonSchemaObjects(): void
    {
        foreach ($this->tools() as $tool) {
            $schema = $tool->inputSchema();
            $this->assertSame('object', $schema['type'], $tool->name());
            $this->assertNotEmpty((array) $schema['properties'], $tool->name());
            $this->assertFalse($schema['additionalProperties'], $tool->name());
            $this->assertSame(['items'], $schema['required']);
            $this->assertSame('boolean', $schema['properties']['dry_run']['type']);
            $this->assertSame(50, $schema['properties']['items']['maxItems']);
            $this->assertSame(1, $schema['properties']['items']['minItems']);
            $this->assertObjectSchemasClosed($schema, $tool->name());
            $this->assertNotSame('', $tool->description());
            $this->assertTrue(json_encode($schema) !== false);
        }
    }

    private function assertObjectSchemasClosed(mixed $node, string $path): void
    {
        if (!is_array($node)) {
            return;
        }
        if (($node['type'] ?? null) === 'object') {
            $this->assertFalse($node['additionalProperties'] ?? true, $path . ' must close additionalProperties');
            $this->assertArrayHasKey('properties', $node, $path);
        }
        foreach ($node as $key => $child) {
            $this->assertObjectSchemasClosed($child, $path . '.' . $key);
        }
    }

    public function testAnnotationsScopesAndPermissions(): void
    {
        [$upsert, $brand, $category, $visibility, $prices, $feature, $translate] = $this->tools();

        foreach ([$upsert, $brand, $category, $feature, $translate] as $tool) {
            $this->assertFalse($tool->annotations()['destructiveHint'], $tool->name());
            $this->assertTrue($tool->annotations()['idempotentHint'], $tool->name());
            $this->assertSame(Scope::CATALOG_WRITE, $tool->requiredScope());
        }
        foreach ([$visibility, $prices] as $tool) {
            $this->assertTrue($tool->annotations()['destructiveHint'], $tool->name());
        }
        $this->assertSame(Scope::CATALOG_PUBLISH, $visibility->requiredScope());
        $this->assertSame(Scope::PRICES_WRITE, $prices->requiredScope());
        $this->assertSame(['brands'], $brand->requiredPermissions());
        $this->assertSame(['categories'], $category->requiredPermissions());
        $this->assertSame(['products'], $upsert->requiredPermissions());
        $this->assertSame(['features'], $feature->requiredPermissions());
        $this->assertSame(['products'], $translate->requiredPermissions());

        $this->assertSame(
            ['okay_products_upsert', 'okay_brand_create', 'okay_category_create', 'okay_visibility_set', 'okay_prices_update', 'okay_feature_create', 'okay_translate'],
            array_map(static fn(ToolInterface $t): string => $t->name(), $this->tools()),
        );
    }

    public function testWriteToolsAreListedOnlyForTokensWithWriteScopes(): void
    {
        $registry = new ToolRegistry($this->tools());
        $names = static fn(Principal $p): array => array_map(static fn(ToolInterface $t): string => $t->name(), $registry->listFor($p));

        $this->assertSame([], $names($this->principal([Scope::CATALOG_READ])));
        $this->assertSame(['okay_visibility_set'], $names($this->principal([Scope::CATALOG_PUBLISH], ['products'])));
        $this->assertSame(['okay_products_upsert', 'okay_translate'], $names($this->principal([Scope::CATALOG_WRITE], ['products'])));
        $this->assertSame(['okay_products_upsert', 'okay_feature_create', 'okay_translate'], $names($this->principal([Scope::CATALOG_WRITE], ['products', 'features'])));
    }

    public function testBatchOver50Rejected(): void
    {
        $this->writer->expects($this->never())->method('upsert');
        $items = array_fill(0, 51, ['name' => 'X', 'variants' => [['sku' => 'A', 'price' => 1]]]);

        $result = $this->upsert()->call(['items' => $items], $this->full(), $this->ctx());

        $this->assertTrue($result->isError);
        $this->assertStringContainsString('50', $result->text);
        $this->assertSame([], $result->structured);
        $this->assertSame(AuditEntry::STATUS_ERROR, $this->entries[0]->status);
    }

    public function testBatchShapeErrors(): void
    {
        $this->writer->expects($this->never())->method($this->anything());
        foreach ([[], ['items' => []], ['items' => 'x'], ['items' => ['a' => []]], ['items' => [[]], 'dry_run' => 'yes'], ['items' => [[]], 'extra' => 1]] as $args) {
            $this->assertTrue($this->upsert()->call($args, $this->full(), $this->ctx())->isError, json_encode($args));
        }
    }

    public function testExactly50ItemsAccepted(): void
    {
        $this->writer->expects($this->exactly(50))->method('upsert')
            ->willReturnCallback(fn(int $i): ItemResult => $this->item($i, ItemResult::CREATED, 100 + $i));
        $items = array_fill(0, 50, ['name' => 'X', 'variants' => [['sku' => 'A', 'price' => 1]]]);

        $result = $this->upsert()->call(['items' => $items], $this->full(), $this->ctx());

        $this->assertFalse($result->isError);
        $this->assertSame(50, $result->structured['summary']['created']);
        $this->assertCount(50, $this->entries);
    }

    public function testPartialBatchFailureKeepsOtherItems(): void
    {
        $this->writer->method('upsert')->willReturnCallback(function (int $i): ItemResult {
            return match ($i) {
                0 => $this->item(0, ItemResult::CREATED, 11, [], ['name' => ['before' => null, 'after' => 'A']]),
                2 => throw new \RuntimeException('boom'),
                3 => $this->item(3, ItemResult::ERROR, null, ['variants[0].price: a new variant needs a price > 0']),
                default => $this->item($i, ItemResult::UNCHANGED, 12),
            };
        });
        $ok = ['name' => 'N', 'variants' => [['sku' => 'S', 'price' => 5]]];
        $items = [$ok, ['name' => 'Bad', 'variants' => 'nope'], $ok, $ok, $ok];

        $result = $this->upsert()->call(['items' => $items], $this->full(), $this->ctx());

        $this->assertFalse($result->isError);
        $statuses = array_column($result->structured['results'], 'status');
        $this->assertSame(['created', 'error', 'error', 'error', 'unchanged'], $statuses);
        $this->assertSame([0, 1, 2, 3, 4], array_column($result->structured['results'], 'index'));
        $this->assertSame(11, $result->structured['results'][0]['product_id']);
        $this->assertSame(12, $result->structured['results'][4]['product_id']);
        $this->assertSame(['created' => 1, 'updated' => 0, 'deleted' => 0, 'unchanged' => 1, 'error' => 3, 'denied' => 0, 'dry_run' => 0], $result->structured['summary']);
        $this->assertStringStartsWith("1 created, 1 unchanged, 3 error\n", $result->text);
        $this->assertSame(
            [AuditEntry::STATUS_OK, AuditEntry::STATUS_ERROR, AuditEntry::STATUS_ERROR, AuditEntry::STATUS_ERROR, AuditEntry::STATUS_OK],
            array_map(static fn(AuditEntry $e): string => $e->status, $this->entries),
        );
        $this->assertStringNotContainsString('boom', json_encode($result->structured));
    }

    public function testDeniedFieldWritesDeniedAudit(): void
    {
        $this->writer->expects($this->never())->method('upsert');
        $principal = $this->principal([Scope::CATALOG_WRITE], ['products']);

        $result = $this->upsert()->call(
            ['items' => [['name' => 'N', 'variants' => [['sku' => 'S', 'price' => 5, 'stock' => 3]]]]],
            $principal,
            $this->ctx(),
        );

        $row = $result->structured['results'][0];
        $this->assertSame('denied', $row['status']);
        $this->assertStringContainsString('prices:write', implode(' ', $row['errors']));
        $this->assertSame(AuditEntry::STATUS_DENIED, $this->entries[0]->status);
        $this->assertSame('okay_products_upsert', $this->entries[0]->tool);
        $this->assertSame(1, $result->structured['summary']['denied']);
        $this->assertTrue($result->isError);
    }

    public function testNonScopeValidationErrorIsErrorNotDenied(): void
    {
        $this->writer->expects($this->never())->method('upsert');

        $result = $this->upsert()->call(['items' => [['name' => '', 'variants' => [['sku' => 'S']]]]], $this->full(), $this->ctx());

        $this->assertSame('error', $result->structured['results'][0]['status']);
        $this->assertSame(AuditEntry::STATUS_ERROR, $this->entries[0]->status);
    }

    public function testCatalogWriteOnlyTokenCannotCreateProduct(): void
    {
        $this->writer->expects($this->never())->method('upsert');
        $principal = $this->principal([Scope::CATALOG_WRITE], ['products']);

        foreach ([['sku' => 'S', 'price' => 5], ['sku' => 'S']] as $variant) {
            $row = $this->upsert()->call(['items' => [['name' => 'N', 'variants' => [$variant]]]], $principal, $this->ctx())->structured['results'][0];

            $this->assertSame('denied', $row['status']);
            $this->assertSame(['creating a product requires the prices:write scope'], $row['errors']);
        }
        $this->assertSame([AuditEntry::STATUS_DENIED, AuditEntry::STATUS_DENIED], array_map(static fn(AuditEntry $e): string => $e->status, $this->entries));
    }

    public function testCatalogWriteOnlyTokenStillUpdatesFoundProduct(): void
    {
        $this->reader->expects($this->once())->method('locateProductIds')->with(null, ['S'])->willReturn([42]);
        $this->writer->expects($this->once())->method('upsert')->willReturn($this->item(0, ItemResult::UPDATED, 42));

        $row = $this->upsert()->call(['items' => [['name' => 'N', 'variants' => [['sku' => 'S']]]]], $this->principal([Scope::CATALOG_WRITE], ['products']), $this->ctx())->structured['results'][0];

        $this->assertSame('updated', $row['status']);
    }

    public function testRejectedItemOfFoundProductCarriesProductId(): void
    {
        $this->writer->expects($this->never())->method('upsert');
        $this->reader->method('locateProductIds')->willReturnCallback(static fn(?int $id, array $skus): array => $id === 7 || $skus === ['S'] ? [42] : []);

        $bySku = $this->upsert()->call(['items' => [['variants' => [['sku' => 'S']], 'images' => ['http://cdn.example/a.jpg']]]], $this->full(), $this->ctx())->structured['results'][0];
        $byId = $this->upsert()->call(['items' => [['product_id' => 7, 'images' => ['https://localhost/x.jpg']]]], $this->full(), $this->ctx())->structured['results'][0];
        $unknown = $this->upsert()->call(['items' => [['name' => 'N', 'variants' => [['sku' => 'Q', 'price' => 1]], 'images' => ['http://x.example/a.jpg']]]], $this->full(), $this->ctx())->structured['results'][0];

        $this->assertSame(['error', 42], [$bySku['status'], $bySku['product_id']]);
        $this->assertSame(['images[0]: must use https'], $bySku['errors']);
        $this->assertSame(['error', 42], [$byId['status'], $byId['product_id']]);
        $this->assertSame(['error', null], [$unknown['status'], $unknown['product_id']]);
        $this->assertSame(42, $this->entries[0]->entityId);
    }

    public function testUpsertLinksFeaturesOnlyForManagersWithFeaturesPermission(): void
    {
        $calls = [];
        $this->writer->method('upsert')->willReturnCallback(function (int $i, $in, bool $dry, bool $link) use (&$calls): ItemResult {
            $calls[] = $link;

            return $this->item($i, ItemResult::UPDATED, 5);
        });
        $item = ['items' => [['product_id' => 5, 'features' => [['feature_id' => 1, 'value' => 'V']]]]];

        $this->upsert()->call($item, $this->principal(Scope::ALL, ['products']), $this->ctx());
        $this->upsert()->call($item, $this->principal(Scope::ALL, ['products', 'features']), $this->ctx());

        $this->assertSame([false, true], $calls);
    }

    public function testCategoryCreateCopiesParentFeaturesByDefaultWhenAllowed(): void
    {
        $this->reader->method('languageId')->willReturn(null);
        $copies = [];
        $this->writer->method('createCategory')->willReturnCallback(function (string $n, ?int $p, ?int $l, bool $d, bool $copy) use (&$copies): ItemResult {
            $copies[] = $copy;

            return $this->item(0, ItemResult::CREATED, 50);
        });
        $tool = new CategoryCreateTool($this->writer, $this->reader, $this->audit, new NullLogger());
        $withFeatures = $this->principal([Scope::CATALOG_WRITE], ['products', 'categories', 'features']);
        $withoutFeatures = $this->principal([Scope::CATALOG_WRITE], ['products', 'categories']);

        $tool->call(['items' => [['name' => 'A', 'parent_id' => 4], ['name' => 'B'], ['name' => 'C', 'parent_id' => 4, 'copy_features_from_parent' => false]]], $withFeatures, $this->ctx());
        $tool->call(['items' => [['name' => 'D', 'parent_id' => 4]]], $withoutFeatures, $this->ctx());
        $denied = $tool->call(['items' => [['name' => 'E', 'parent_id' => 4, 'copy_features_from_parent' => true]]], $withoutFeatures, $this->ctx())->structured['results'][0];
        $invalid = $tool->call(['items' => [['name' => 'F', 'copy_features_from_parent' => true], ['name' => 'G', 'parent_id' => 4, 'copy_features_from_parent' => 1]]], $withFeatures, $this->ctx())->structured['results'];

        $this->assertSame([true, false, false, false], $copies);
        $this->assertSame('denied', $denied['status']);
        $this->assertStringContainsString('"features"', $denied['errors'][0]);
        $this->assertSame(['error', 'error'], array_column($invalid, 'status'));
    }

    public function testFeatureCreatePassesCleanInputToWriter(): void
    {
        $this->reader->method('languageId')->willReturnCallback(static fn(?string $c): ?int => $c === null ? null : 2);
        $this->writer->expects($this->once())->method('createFeature')->with('Voltage', [3, 4], 2, true)
            ->willReturn($this->item(0, ItemResult::DRY_RUN, null, [], ['name' => ['before' => null, 'after' => 'Voltage']]));
        $tool = new FeatureCreateTool($this->writer, $this->reader, $this->audit, new NullLogger());

        $ok = $tool->call(['items' => [['name' => ' <i>Voltage</i> ', 'category_ids' => [3, 4, 3], 'lang' => 'ru']], 'dry_run' => true], $this->full(), $this->ctx());
        $bad = $tool->call(['items' => [['name' => 'X', 'category_ids' => [0]], ['name' => 'X', 'category_ids' => 'a'], ['name' => ''], ['name' => 'X', 'in_filter' => true]]], $this->full(), $this->ctx());

        $this->assertSame('dry_run', $ok->structured['results'][0]['status']);
        $this->assertSame('feature', $this->entries[0]->entityType);
        $this->assertSame(array_fill(0, 4, 'error'), array_column($bad->structured['results'], 'status'));
        $this->assertStringContainsString('hidden', $tool->description());
    }

    public function testTranslateChecksEntityPermissionFieldsAndLanguage(): void
    {
        $this->reader->method('languageId')->willReturnCallback(static fn(?string $c): int => $c === 'ru' ? 1 : throw new \InvalidArgumentException('Unknown lang "' . $c . '"'));
        $this->writer->expects($this->exactly(2))->method('translate')->willReturnCallback(
            fn(string $entity, int $id, int $lang, array $fields, bool $dry): ItemResult => $this->item(0, ItemResult::UPDATED, $id, [], ['fields' => ['before' => null, 'after' => $fields]]),
        );
        $tool = new TranslateTool($this->writer, $this->reader, $this->audit, new NullLogger(), $this->createStub(ModuleSettings::class));
        $principal = $this->principal([Scope::CATALOG_WRITE], ['products', 'categories', 'features']);

        $result = $tool->call(['items' => [
            ['entity' => 'category', 'id' => 3, 'lang' => 'ru', 'name' => ' <b>Кат</b> ', 'meta_title' => 'T', 'description' => '<p onclick="x()">Опис</p><script>x</script>'],
            ['entity' => 'feature_value', 'id' => 9, 'lang' => 'ru', 'value' => 'Rouge'],
            ['entity' => 'brand', 'id' => 3, 'lang' => 'ru', 'name' => 'B'],
            ['entity' => 'feature_value', 'id' => 9, 'lang' => 'ru', 'name' => 'X'],
            ['entity' => 'feature', 'id' => 9, 'lang' => 'ru', 'name' => 'X', 'meta_title' => 'T'],
            ['entity' => 'category', 'id' => 3, 'name' => 'X'],
            ['entity' => 'category', 'id' => 3, 'lang' => 'xx', 'name' => 'X'],
            ['entity' => 'product', 'id' => 3, 'lang' => 'ru', 'name' => 'X'],
            ['entity' => 'category', 'id' => 3, 'lang' => 'ru'],
        ]], $principal, $this->ctx());

        $rows = $result->structured['results'];
        $this->assertSame(['updated', 'updated', 'denied', 'error', 'error', 'error', 'error', 'error', 'error'], array_column($rows, 'status'));
        $this->assertSame(['name' => 'Кат', 'meta_title' => 'T', 'description' => '<p>Опис</p>'], $rows[0]['changes']['fields']['after']);
        $this->assertSame(['value' => 'Rouge'], $rows[1]['changes']['fields']['after']);
        $this->assertSame(3, $rows[0]['entity_id']);
        $this->assertStringContainsString('"brands"', $rows[2]['errors'][0]);
        $this->assertSame(['name: unknown field for feature_value'], $rows[3]['errors']);
        $this->assertSame(['meta_title: unknown field for feature'], $rows[4]['errors']);
        $this->assertSame(['category', 'feature_value', 'brand'], array_map(static fn(AuditEntry $e): ?string => $e->entityType, array_slice($this->entries, 0, 3)));
    }

    public function testTranslateEncodesQuotesOnlyInFieldsWithARawAttributeSink(): void
    {
        $this->reader->method('languageId')->willReturn(1);
        $this->writer->method('translate')->willReturnCallback(
            fn(string $entity, int $id, int $lang, array $fields, bool $dry): ItemResult => $this->item(0, ItemResult::UPDATED, $id, [], ['fields' => ['before' => null, 'after' => $fields]]),
        );
        $tool = new TranslateTool($this->writer, $this->reader, $this->audit, new NullLogger(), $this->createStub(ModuleSettings::class));
        $principal = $this->principal([Scope::CATALOG_WRITE], ['products', 'categories', 'features', 'brands']);

        $rows = $tool->call(['items' => [
            ['entity' => 'feature', 'id' => 9, 'lang' => 'ru', 'description' => 'x" onmouseover="alert(document.domain)" data-x="'],
            ['entity' => 'feature', 'id' => 9, 'lang' => 'ru', 'name' => "SEC f' autofocus", 'description' => '<p>Tip</p>'],
            ['entity' => 'feature_value', 'id' => 9, 'lang' => 'ru', 'value' => '15.6"'],
            ['entity' => 'category', 'id' => 3, 'lang' => 'ru', 'meta_title' => 'a"b', 'description' => '<p>c"d</p>'],
            ['entity' => 'category', 'id' => 3, 'lang' => 'ru', 'name' => 'C"at', 'meta_description' => 'm"d'],
            ['entity' => 'brand', 'id' => 3, 'lang' => 'ru', 'name' => 'B"r'],
        ]], $principal, $this->ctx())->structured['results'];

        $this->assertSame(['description' => 'x&quot; onmouseover=&quot;alert(document.domain)&quot; data-x=&quot;'], $rows[0]['changes']['fields']['after']);
        $this->assertSame(['name' => 'SEC f&#039; autofocus', 'description' => 'Tip'], $rows[1]['changes']['fields']['after']);
        $this->assertSame(['value' => '15.6"'], $rows[2]['changes']['fields']['after']);
        $this->assertSame(['meta_title' => 'a"b', 'description' => '<p>c"d</p>'], $rows[3]['changes']['fields']['after']);
        $this->assertSame(['name' => 'C&quot;at', 'meta_description' => 'm"d'], $rows[4]['changes']['fields']['after']);
        $this->assertSame(['name' => 'B"r'], $rows[5]['changes']['fields']['after']);
        $this->assertStringContainsString('feature: name, description (plain text)', $tool->description());
    }

    public function testAngleBracketReferencesAreRefusedByEveryNameAndTranslation(): void
    {
        $this->reader->method('languageId')->willReturn(1);
        $this->writer->expects($this->never())->method($this->anything());
        $principal = $this->principal([Scope::CATALOG_WRITE], ['products', 'categories', 'features', 'brands']);
        $bad = '&#60img src=x onerror=alert(1)>';
        $problem = 'must not contain &lt;, &gt; or another character reference to "<" or ">"';
        [, $brand, $category, , , $feature, $translate] = $this->tools();

        foreach ([$brand, $category, $feature] as $tool) {
            $row = $tool->call(['items' => [['name' => $bad]]], $principal, $this->ctx())->structured['results'][0];
            $this->assertSame(['error', ['name: ' . $problem]], [$row['status'], $row['errors']], $tool->name());
        }
        $rows = $translate->call(['items' => [
            ['entity' => 'category', 'id' => 3, 'lang' => 'ru', 'name' => $bad],
            ['entity' => 'feature', 'id' => 9, 'lang' => 'ru', 'description' => '&lt;b&gt;'],
            ['entity' => 'feature_value', 'id' => 9, 'lang' => 'ru', 'value' => '&amp;lt;i'],
            ['entity' => 'brand', 'id' => 9, 'lang' => 'ru', 'meta_title' => '&LT;x'],
        ]], $principal, $this->ctx())->structured['results'];
        $this->assertSame(
            [['name: ' . $problem], ['description: ' . $problem], ['value: ' . $problem], ['meta_title: ' . $problem]],
            array_column($rows, 'errors'),
        );
    }

    public function testUpsertResolvesEachImageHostOncePerCallAndCapsDistinctHosts(): void
    {
        $this->reader->method('locateProductIds')->willReturn([]);
        $this->writer->method('upsert')->willReturnCallback(fn(int $i): ItemResult => $this->item($i, ItemResult::CREATED, 100 + $i));

        $asked = [];
        $tool = new ProductsUpsertTool($this->writer, $this->reader, $this->audit, new NullLogger(), $this->createStub(ModuleSettings::class), static function (string $host) use (&$asked): array {
            $asked[] = $host;

            return ['93.184.216.34'];
        });
        foreach ([false, true] as $dryRun) {
            $asked = [];
            $items = [];
            for ($i = 1; $i <= 11; $i++) {
                $items[] = ['name' => "N$i", 'variants' => [['sku' => "S$i", 'price' => 5]], 'images' => ["https://h$i.example.com/a.jpg", 'https://h1.example.com/b.jpg']];
            }

            $results = $tool->call(['items' => $items, 'dry_run' => $dryRun], $this->full(), $this->ctx())->structured['results'];

            $this->assertSame(array_map(static fn(int $i): string => "h$i.example.com", range(1, 10)), $asked);
            $this->assertSame(['images[0]: at most 10 different image hosts per call; split the batch'], $results[10]['errors']);
            $this->assertSame('created', $results[9]['status']);
        }
    }

    public function testOverlongNamesAreRefusedWithALengthErrorNotCut(): void
    {
        $this->reader->method('languageId')->willReturn(1);
        $this->writer->expects($this->never())->method($this->anything());
        $principal = $this->principal([Scope::CATALOG_WRITE], ['products', 'categories', 'features', 'brands']);
        [, , $category, , , , $translate] = $this->tools();

        $row = $category->call(['items' => [['name' => str_repeat('a', 251) . '&#600']]], $principal, $this->ctx())->structured['results'][0];
        $this->assertSame(['name: must be 1 to 255 characters'], $row['errors']);
        $row = $translate->call(['items' => [['entity' => 'brand', 'id' => 3, 'lang' => 'ru', 'meta_title' => str_repeat('a', 509) . '&#600']]], $principal, $this->ctx())->structured['results'][0];
        $this->assertSame(['meta_title: must be at most 512 characters'], $row['errors']);
    }

    /** The schema advertises maxLength on what the agent sends; only the varchar(255) name columns hold the encoded form. */
    public function testQuotedFieldsCountRawLengthAndRefuseWhatTheColumnCannotHold(): void
    {
        $this->reader->method('languageId')->willReturn(2);
        $this->writer->expects($this->once())->method('createCategory')
            ->with(str_repeat('a', 248) . '&quot;', $this->anything())
            ->willReturn($this->item(0, ItemResult::CREATED, 6, [], []));
        $this->writer->expects($this->once())->method('translate')
            ->with('feature', 3, 2, ['description' => str_repeat('d', 1995) . str_repeat('&quot;', 5)], false)
            ->willReturn($this->item(0, ItemResult::UPDATED, 3, [], []));
        $principal = $this->principal([Scope::CATALOG_WRITE], ['products', 'categories', 'features', 'brands']);
        [, , $category, , , , $translate] = $this->tools();
        $overflow = 'name: too long once quotes are stored as HTML entities (a quote takes 6 of the 255 characters)';

        $rows = $category->call(['items' => [
            ['name' => str_repeat('a', 248) . '"'],
            ['name' => str_repeat('a', 250) . '""'],
            ['name' => str_repeat('a', 256)],
        ]], $principal, $this->ctx())->structured['results'];
        $this->assertSame([], $rows[0]['errors']);
        $this->assertSame([$overflow], $rows[1]['errors']);
        $this->assertSame(['name: must be 1 to 255 characters'], $rows[2]['errors']);

        $rows = $translate->call(['items' => [
            ['entity' => 'feature', 'id' => 3, 'lang' => 'ru', 'description' => str_repeat('d', 1995) . '"""""'],
            ['entity' => 'feature', 'id' => 3, 'lang' => 'ru', 'name' => str_repeat('a', 250) . '""'],
            ['entity' => 'feature', 'id' => 3, 'lang' => 'ru', 'description' => str_repeat('d', 2001)],
        ]], $principal, $this->ctx())->structured['results'];
        $this->assertSame([], $rows[0]['errors']);
        $this->assertSame([$overflow], $rows[1]['errors']);
        $this->assertSame(['description: must be at most 2000 characters'], $rows[2]['errors']);
    }

    public function testPricesRefuseASkuThatCouldOpenATag(): void
    {
        $this->writer->expects($this->never())->method('updateVariant');

        foreach (['<img src=x onerror=alert(1)>', '&lt;b&gt;', '&#x3C;svg'] as $sku) {
            $row = $this->prices()->call(['items' => [['sku' => $sku, 'price' => 5]]], $this->full(), $this->ctx())->structured['results'][0];
            $this->assertSame(['sku: must not contain "<", ">" or a character reference to them (&lt;, &#60; ...)'], $row['errors'], $sku);
        }
    }

    public function testOnlyNamesWithARawAttributeSinkStoreQuotesEncoded(): void
    {
        $this->reader->method('languageId')->willReturn(null);
        $this->writer->expects($this->once())->method('createFeature')->with('SEC f&quot; autofocus onfocus=&quot;alert(11)&quot; x=&quot;', [], null, false)
            ->willReturn($this->item(0, ItemResult::CREATED, 5, [], []));
        $this->writer->expects($this->once())->method('createCategory')->with('SEC c&quot; onmouseover=&quot;alert(15)', $this->anything())
            ->willReturn($this->item(0, ItemResult::CREATED, 6, [], []));
        $this->writer->expects($this->once())->method('createBrand')->with("B's", null, false)
            ->willReturn($this->item(0, ItemResult::CREATED, 7, [], []));

        new FeatureCreateTool($this->writer, $this->reader, $this->audit, new NullLogger())
            ->call(['items' => [['name' => 'SEC f" autofocus onfocus="alert(11)" x="']]], $this->full(), $this->ctx());
        new CategoryCreateTool($this->writer, $this->reader, $this->audit, new NullLogger())
            ->call(['items' => [['name' => 'SEC c" onmouseover="alert(15)']]], $this->full(), $this->ctx());
        new BrandCreateTool($this->writer, $this->reader, $this->audit, new NullLogger())
            ->call(['items' => [['name' => "B's"]]], $this->full(), $this->ctx());
    }

    public function testHtmlFieldsKeepOnlyClassesListedInSettings(): void
    {
        $settings = $this->createStub(ModuleSettings::class);
        $settings->method('allowedClasses')->willReturn(['block-info']);
        $html = '<p class="block-info fn_compare">a</p>';
        $expected = '<p class="block-info">a</p>';
        $principal = $this->principal([Scope::CATALOG_WRITE, Scope::BLOG_WRITE], ['products', 'categories', 'blog']);

        $products = [];
        $this->writer->method('upsert')->willReturnCallback(function (int $i, ProductInput $in) use (&$products): ItemResult {
            $products[] = $in->description;
            return $this->item($i, ItemResult::UPDATED, 1);
        });
        new ProductsUpsertTool($this->writer, $this->reader, $this->audit, new NullLogger(), $settings)
            ->call(['items' => [['product_id' => 1, 'description' => $html]]], $principal, $this->ctx());
        $this->assertSame([$expected], $products);

        $this->reader->method('languageId')->willReturn(1);
        $translated = [];
        $this->writer->method('translate')->willReturnCallback(function (string $e, int $id, int $l, array $fields) use (&$translated): ItemResult {
            $translated[] = $fields['description'];
            return $this->item(0, ItemResult::UPDATED, $id);
        });
        new TranslateTool($this->writer, $this->reader, $this->audit, new NullLogger(), $settings)
            ->call(['items' => [['entity' => 'category', 'id' => 3, 'lang' => 'ru', 'description' => $html]]], $principal, $this->ctx());
        $this->assertSame([$expected], $translated);

        $posts = [];
        $blogWriter = $this->createStub(McpBlogWriter::class);
        $blogWriter->method('upsertPost')->willReturnCallback(function (int $i, PostInput $in) use (&$posts): ItemResult {
            $posts[] = $in->description;
            return $this->item($i, ItemResult::UPDATED, 5);
        });
        new PostUpsertTool($this->writer, $blogWriter, $this->createStub(McpBlogReader::class), $this->createStub(McpImageStore::class), $this->audit, new NullLogger(), $settings)
            ->call(['items' => [['id' => 5, 'description' => $html]]], $principal, $this->ctx());
        $this->assertSame([$expected], $posts);
    }

    public function testDryRunIsPassedToWriterAndAudited(): void
    {
        $this->writer->expects($this->once())->method('upsert')
            ->with(0, $this->anything(), true)
            ->willReturn($this->item(0, ItemResult::DRY_RUN, null, [], ['name' => ['before' => null, 'after' => 'N']]));

        $result = $this->upsert()->call(
            ['items' => [['name' => 'N', 'variants' => [['sku' => 'S', 'price' => 5]]]], 'dry_run' => true],
            $this->full(),
            $this->ctx(),
        );

        $this->assertSame('dry_run', $result->structured['results'][0]['status']);
        $this->assertSame(AuditEntry::STATUS_DRY_RUN, $this->entries[0]->status);
        $this->assertSame('product', $this->entries[0]->entityType);
        $this->assertStringContainsString('dry run', $result->text);
    }

    public function testWriteIsNotDryRunByDefault(): void
    {
        $this->writer->expects($this->once())->method('upsert')->with(0, $this->anything(), false)
            ->willReturn($this->item(0, ItemResult::UPDATED, 5));

        $this->upsert()->call(['items' => [['product_id' => 5, 'name' => 'N']]], $this->full(), $this->ctx());
    }

    public function testAuditFailureNeverBreaksTheCall(): void
    {
        $this->auditFails = true;
        $this->writer->method('upsert')->willReturn($this->item(0, ItemResult::UPDATED, 5));

        $result = $this->upsert()->call(['items' => [['product_id' => 5, 'name' => 'N']]], $this->full(), $this->ctx());

        $this->assertFalse($result->isError);
        $this->assertSame('updated', $result->structured['results'][0]['status']);
    }

    public function testUnknownTopLevelAndItemArgumentsRejected(): void
    {
        $this->writer->expects($this->never())->method($this->anything());

        $this->assertTrue($this->prices()->call(['items' => [['sku' => 'A', 'price' => 1]], 'bogus' => 1], $this->full(), $this->ctx())->isError);

        $row = $this->prices()->call(['items' => [['sku' => 'A', 'price' => 1, 'visible' => true]]], $this->full(), $this->ctx())->structured['results'][0];
        $this->assertSame('error', $row['status']);
        $this->assertStringContainsString('visible', implode(' ', $row['errors']));
    }

    public function testPricesUpdateStockNeedsStockScope(): void
    {
        $this->writer->expects($this->never())->method('updateVariant');
        $principal = $this->principal([Scope::PRICES_WRITE], ['products']);

        $result = $this->prices()->call(['items' => [['sku' => 'A', 'price' => 5, 'stock' => 3]]], $principal, $this->ctx());

        $this->assertSame('denied', $result->structured['results'][0]['status']);
        $this->assertStringContainsString('stock:write', implode(' ', $result->structured['results'][0]['errors']));
        $this->assertSame(AuditEntry::STATUS_DENIED, $this->entries[0]->status);
    }

    public function testPricesUpdatePassesValuesToWriter(): void
    {
        $this->writer->expects($this->exactly(3))->method('updateVariant')->willReturnCallback(
            function (?int $id, ?string $sku, ?float $price, ?float $compare, bool $stockProvided, ?int $stock, bool $dry): ItemResult {
                static $n = 0;
                match ($n++) {
                    0 => $this->assertSame([9, null, 12.5, null, true, null, false], [$id, $sku, $price, $compare, $stockProvided, $stock, $dry]),
                    1 => $this->assertSame([null, 'SKU-1', null, 20.0, false, null, false], [$id, $sku, $price, $compare, $stockProvided, $stock, $dry]),
                    2 => $this->assertSame([null, 'SKU-2', null, null, true, 4, false], [$id, $sku, $price, $compare, $stockProvided, $stock, $dry]),
                };

                return $this->item(0, ItemResult::UPDATED, 5);
            },
        );

        $result = $this->prices()->call(['items' => [
            ['variant_id' => 9, 'price' => 12.5, 'stock' => null],
            ['sku' => 'SKU-1', 'compare_price' => 20],
            ['sku' => 'SKU-2', 'stock' => 4],
        ]], $this->full(), $this->ctx());

        $this->assertSame(3, $result->structured['summary']['updated']);
        $this->assertSame(5, $result->structured['results'][0]['product_id']);
    }

    public function testPricesUpdateValidation(): void
    {
        $this->writer->expects($this->never())->method('updateVariant');
        $bad = [
            ['price' => 1],
            ['variant_id' => 1, 'sku' => 'A', 'price' => 1],
            ['sku' => 'A'],
            ['sku' => 'A', 'price' => '5'],
            ['sku' => 'A', 'price' => 1.234],
            ['sku' => 'A', 'price' => -1],
            ['sku' => 'A', 'price' => 1, 'stock' => 1.5],
            ['sku' => 'A', 'stock' => 8388608],
            ['sku' => 'A', 'compare_price' => null],
            ['variant_id' => 0, 'price' => 1],
            ['sku' => '', 'price' => 1],
        ];

        $result = $this->prices()->call(['items' => $bad], $this->full(), $this->ctx());

        $this->assertSame(array_fill(0, count($bad), 'error'), array_column($result->structured['results'], 'status'));
    }

    public function testVisibilitySetNeedsPublishScope(): void
    {
        $this->writer->expects($this->never())->method('setVisibility');
        $tool = $this->visibility();
        $this->assertSame(Scope::CATALOG_PUBLISH, $tool->requiredScope());

        $registry = new ToolRegistry([$tool]);
        $this->assertSame([], $registry->listFor($this->principal([Scope::CATALOG_WRITE, Scope::PRICES_WRITE])));
        $this->assertCount(1, $registry->listFor($this->principal([Scope::CATALOG_PUBLISH], ['products'])));
    }

    public function testVisibilityEntityPermissionCheckedPerItem(): void
    {
        $this->writer->expects($this->once())->method('setVisibility')->with('product', 5, true, false)
            ->willReturn($this->item(0, ItemResult::UPDATED, 5, [], ['visible' => ['before' => 0, 'after' => 1]]));
        $principal = $this->principal([Scope::CATALOG_PUBLISH], ['products']);

        $result = $this->visibility()->call(['items' => [
            ['entity_type' => 'product', 'id' => 5, 'visible' => true],
            ['entity_type' => 'category', 'id' => 6, 'visible' => true],
            ['entity_type' => 'brand', 'id' => 7, 'visible' => false],
        ]], $principal, $this->ctx());

        $this->assertSame(['updated', 'denied', 'denied'], array_column($result->structured['results'], 'status'));
        $this->assertSame(5, $result->structured['results'][0]['entity_id']);
        $this->assertSame(
            [AuditEntry::STATUS_OK, AuditEntry::STATUS_DENIED, AuditEntry::STATUS_DENIED],
            array_map(static fn(AuditEntry $e): string => $e->status, $this->entries),
        );
        $this->assertSame(['product', 'category', 'brand'], array_map(static fn(AuditEntry $e): ?string => $e->entityType, $this->entries));
    }

    public function testVisibilityValidation(): void
    {
        $this->writer->expects($this->never())->method('setVisibility');
        $result = $this->visibility()->call(['items' => [
            ['entity_type' => 'order', 'id' => 1, 'visible' => true],
            ['entity_type' => 'product', 'id' => 0, 'visible' => true],
            ['entity_type' => 'product', 'id' => 1, 'visible' => 'yes'],
            ['entity_type' => 'product', 'id' => 1],
        ]], $this->full(), $this->ctx());

        $this->assertSame(array_fill(0, 4, 'error'), array_column($result->structured['results'], 'status'));
    }

    public function testImageAndPostVisibilityToolsSchemasScopesAndPermissions(): void
    {
        $image = new ImageSetTool($this->writer, $this->createStub(McpImageStore::class), $this->audit, new NullLogger());
        $publish = new PostVisibilitySetTool($this->writer, $this->createStub(McpBlogWriter::class), $this->audit, new NullLogger());

        foreach ([$image, $publish] as $tool) {
            $schema = $tool->inputSchema();
            $this->assertSame(50, $schema['properties']['items']['maxItems']);
            $this->assertObjectSchemasClosed($schema, $tool->name());
            $this->assertTrue($tool->annotations()['destructiveHint'], $tool->name());
        }
        $this->assertSame(['okay_image_set', Scope::CATALOG_WRITE, ['products']], [$image->name(), $image->requiredScope(), $image->requiredPermissions()]);
        $this->assertSame(['category', 'brand', 'product'], $image->inputSchema()['properties']['items']['items']['properties']['entity']['enum']);
        $this->assertSame(['okay_post_visibility_set', Scope::BLOG_PUBLISH, ['blog']], [$publish->name(), $publish->requiredScope(), $publish->requiredPermissions()]);
        $this->assertStringContainsString('public', $publish->description());

        $names = static fn(Principal $p): array => array_map(static fn(ToolInterface $t): string => $t->name(), new ToolRegistry([$image, $publish])->listFor($p));
        $this->assertSame([], $names($this->principal([Scope::BLOG_WRITE], ['blog'])));
        $this->assertSame(['okay_post_visibility_set'], $names($this->principal([Scope::BLOG_PUBLISH], ['blog'])));
        $this->assertSame(['okay_image_set'], $names($this->principal([Scope::CATALOG_WRITE], ['products'])));
    }

    public function testSeoFilterPatternsSetSchemaScopeAndPermissions(): void
    {
        $tool = new SeoFilterPatternsSetTool(
            $this->writer,
            $this->createStub(McpSeoPatternsWriter::class),
            $this->createStub(McpCatalogReader::class),
            $this->audit,
            new NullLogger(),
            $this->createStub(ModuleSettings::class),
        );
        $item = $tool->inputSchema()['properties']['items']['items'];

        $this->assertObjectSchemasClosed($tool->inputSchema(), $tool->name());
        $this->assertSame(['okay_seo_filter_patterns_set', Scope::CATALOG_WRITE, ['products', 'seo_filter_patterns']], [$tool->name(), $tool->requiredScope(), $tool->requiredPermissions()]);
        $this->assertSame(['category_id', 'type'], $item['required']);
        $this->assertSame(['brand', 'feature', 'brand_feature', 'feature_feature'], $item['properties']['type']['enum']);
        $this->assertSame(50, $tool->inputSchema()['properties']['items']['maxItems']);

        $names = static fn(Principal $p): array => array_map(static fn(ToolInterface $t): string => $t->name(), new ToolRegistry([$tool])->listFor($p));
        $this->assertSame([], $names($this->principal([Scope::CATALOG_WRITE], ['products'])));
        $this->assertSame(['okay_seo_filter_patterns_set'], $names($this->principal([Scope::CATALOG_WRITE], ['products', 'seo_filter_patterns'])));
    }

    public function testProductSeoPatternsSetSchemaScopeAndPermissions(): void
    {
        $tool = new ProductSeoPatternsSetTool(
            $this->writer,
            $this->createStub(McpSeoPatternsWriter::class),
            $this->createStub(McpCatalogReader::class),
            $this->audit,
            new NullLogger(),
            $this->createStub(ModuleSettings::class),
        );
        $item = $tool->inputSchema()['properties']['items']['items'];

        $this->assertObjectSchemasClosed($tool->inputSchema(), $tool->name());
        $this->assertSame(['okay_product_seo_patterns_set', Scope::CATALOG_WRITE, ['products', 'seo_patterns']], [$tool->name(), $tool->requiredScope(), $tool->requiredPermissions()]);
        $this->assertSame(['category_id'], $item['required']);
        $this->assertSame(['default'], $item['properties']['scope']['enum']);
        $this->assertSame(50, $tool->inputSchema()['properties']['items']['maxItems']);

        $names = static fn(Principal $p): array => array_map(static fn(ToolInterface $t): string => $t->name(), new ToolRegistry([$tool])->listFor($p));
        $this->assertSame([], $names($this->principal([Scope::CATALOG_WRITE], ['products', 'seo_filter_patterns'])));
        $this->assertSame(['okay_product_seo_patterns_set'], $names($this->principal([Scope::CATALOG_WRITE], ['products', 'seo_patterns'])));
    }

    public function testFeatureAliasesSetSchemaScopeAndPermissions(): void
    {
        $tool = new FeatureAliasesSetTool(
            $this->writer,
            $this->createStub(McpSeoPatternsWriter::class),
            $this->createStub(McpCatalogReader::class),
            $this->audit,
            new NullLogger(),
        );
        $item = $tool->inputSchema()['properties']['items']['items'];

        $this->assertObjectSchemasClosed($tool->inputSchema(), $tool->name());
        $this->assertSame(['okay_feature_aliases_set', Scope::CATALOG_WRITE, ['products', 'features_aliases']], [$tool->name(), $tool->requiredScope(), $tool->requiredPermissions()]);
        $this->assertSame(['op'], $item['required']);
        $this->assertSame(['alias', 'feature_value', 'option_value'], $item['properties']['op']['enum']);
        $this->assertSame(50, $tool->inputSchema()['properties']['items']['maxItems']);

        $names = static fn(Principal $p): array => array_map(static fn(ToolInterface $t): string => $t->name(), new ToolRegistry([$tool])->listFor($p));
        $this->assertSame([], $names($this->principal([Scope::CATALOG_WRITE], ['products', 'seo_patterns'])));
        $this->assertSame(['okay_feature_aliases_set'], $names($this->principal([Scope::CATALOG_WRITE], ['products', 'features_aliases'])));
    }

    public function testProductFixSchemaScopeAndPermissions(): void
    {
        $tool = new ProductFixTool($this->writer, $this->createStub(McpCatalogFixer::class), $this->audit, new NullLogger());
        $item = $tool->inputSchema()['properties']['items']['items'];

        $this->assertObjectSchemasClosed($tool->inputSchema(), $tool->name());
        $this->assertSame(['okay_product_fix', Scope::CATALOG_WRITE, ['products']], [$tool->name(), $tool->requiredScope(), $tool->requiredPermissions()]);
        $this->assertSame(['product_id'], $item['required']);
        $this->assertSame(['product_id', 'remove_categories', 'set_features', 'variants'], array_keys($item['properties']));
        $this->assertSame(50, $tool->inputSchema()['properties']['items']['maxItems']);
    }

    public function testProductFixPassesScopeAndPermissionToFixer(): void
    {
        $fixer = $this->createMock(McpCatalogFixer::class);
        $fixer->expects($this->exactly(2))->method('fixProduct')
            ->willReturnCallback(fn(int $index, int $productId, array $ops, bool $canWriteSku, bool $dryRun, bool $canLink): ItemResult => $this->item($index, ItemResult::DRY_RUN, $productId, [], ['sku' => [$canWriteSku, $canLink, $ops]]));
        $tool = new ProductFixTool($this->writer, $fixer, $this->audit, new NullLogger());
        $item = ['product_id' => 7, 'variants' => [['variant_id' => 3, 'sku' => ' ABC ']]];

        $plainItem = ['product_id' => 7, 'remove_categories' => [5]];
        $plain = $tool->call(['items' => [$plainItem], 'dry_run' => true], $this->principal([Scope::CATALOG_WRITE], ['products']), $this->ctx());
        $full = $tool->call(['items' => [$item], 'dry_run' => true], $this->principal([Scope::CATALOG_WRITE, Scope::STOCK_WRITE], ['products', 'features']), $this->ctx());

        $this->assertSame([false, false, ['remove_categories' => [5]]], $plain->structured['results'][0]['changes']['sku']);
        $this->assertSame([true, true], array_slice($full->structured['results'][0]['changes']['sku'], 0, 2));
    }

    public function testProductFixSkuWithoutStockWriteIsDeniedInAudit(): void
    {
        $fixer = $this->createMock(McpCatalogFixer::class);
        $fixer->expects($this->never())->method('fixProduct');
        $tool = new ProductFixTool($this->writer, $fixer, $this->audit, new NullLogger());

        $result = $tool->call(
            ['items' => [['product_id' => 7, 'variants' => [['variant_id' => 3, 'sku' => 'ABC']]]]],
            $this->principal([Scope::CATALOG_WRITE], ['products']),
            $this->ctx(),
        );

        $row = $result->structured['results'][0];
        $this->assertSame('denied', $row['status']);
        $this->assertStringContainsString('stock:write', implode(' ', $row['errors']));
        $this->assertSame(AuditEntry::STATUS_DENIED, $this->entries[0]->status);
        $this->assertSame('okay_product_fix', $this->entries[0]->tool);
    }

    public function testProductFixRefusesBadShapesBeforeTheFixer(): void
    {
        $fixer = $this->createMock(McpCatalogFixer::class);
        $fixer->expects($this->never())->method('fixProduct');
        $tool = new ProductFixTool($this->writer, $fixer, $this->audit, new NullLogger());

        $result = $tool->call(['items' => [
            ['product_id' => 7],
            ['product_id' => 7, 'remove_categories' => []],
            ['product_id' => 7, 'remove_categories' => ['a']],
            ['product_id' => 7, 'set_features' => [['feature_id' => 1]]],
            ['product_id' => 7, 'set_features' => [['feature_id' => 1, 'value' => 'a', 'x' => 1]]],
            ['product_id' => 7, 'variants' => [['variant_id' => 1, 'sku' => 5]]],
            ['product_id' => 0, 'remove_categories' => [1]],
            ['product_id' => 7, 'remove_categories' => [1], 'price' => 1],
        ]], $this->principal([Scope::CATALOG_WRITE], ['products']), $this->ctx());

        $this->assertSame(array_fill(0, 8, 'error'), array_column($result->structured['results'], 'status'));
    }

    public function testFeatureValuesMergeSchemaScopeAndPermissions(): void
    {
        $tool = new FeatureValuesMergeTool($this->writer, $this->createStub(McpCatalogFixer::class), $this->audit, new NullLogger());
        $item = $tool->inputSchema()['properties']['items']['items'];

        $this->assertObjectSchemasClosed($tool->inputSchema(), $tool->name());
        $this->assertSame(['okay_feature_values_merge', Scope::CATALOG_WRITE, ['products', 'features']], [$tool->name(), $tool->requiredScope(), $tool->requiredPermissions()]);
        $this->assertSame(['from_value_id', 'to_value_id', 'value_id', 'rename_to'], array_keys($item['properties']));
        $this->assertSame(50, $tool->inputSchema()['properties']['items']['maxItems']);

        $names = static fn(Principal $p): array => array_map(static fn(ToolInterface $t): string => $t->name(), new ToolRegistry([$tool])->listFor($p));
        $this->assertSame([], $names($this->principal([Scope::CATALOG_WRITE], ['products'])));
        $this->assertSame(['okay_feature_values_merge'], $names($this->principal([Scope::CATALOG_WRITE], ['products', 'features'])));
    }

    public function testFeatureValuesMergeRoutesItemsAndRefusesBadShapes(): void
    {
        $fixer = $this->createMock(McpCatalogFixer::class);
        $fixer->expects($this->once())->method('startCall');
        $fixer->expects($this->once())->method('mergeValues')->with(0, 4, 5, true)
            ->willReturn($this->item(0, ItemResult::DRY_RUN, 5, [], []));
        $fixer->expects($this->once())->method('renameValue')->with(1, 7, 'Годинник', true)
            ->willReturn($this->item(1, ItemResult::DRY_RUN, 7, [], []));
        $tool = new FeatureValuesMergeTool($this->writer, $fixer, $this->audit, new NullLogger());

        $result = $tool->call(['items' => [
            ['from_value_id' => 4, 'to_value_id' => 5],
            ['value_id' => 7, 'rename_to' => '  Годинник '],
            ['from_value_id' => 4, 'to_value_id' => 5, 'rename_to' => 'x'],
            ['from_value_id' => 4],
            ['value_id' => 7],
            [],
            ['from_value_id' => 0, 'to_value_id' => 5],
            ['value_id' => 7, 'rename_to' => 5],
            ['value_id' => 7, 'rename_to' => 'x', 'lang' => 'ru'],
        ], 'dry_run' => true], $this->principal([Scope::CATALOG_WRITE], ['products', 'features']), $this->ctx());

        $this->assertSame(['dry_run', 'dry_run', ...array_fill(0, 7, 'error')], array_column($result->structured['results'], 'status'));
    }

    public function testCatalogTextsUpdateSchemaScopeAndPermissions(): void
    {
        $tool = new CatalogTextsUpdateTool($this->writer, $this->createStub(McpCatalogReader::class), $this->audit, new NullLogger(), $this->createStub(ModuleSettings::class));
        $item = $tool->inputSchema()['properties']['items']['items'];

        $this->assertObjectSchemasClosed($tool->inputSchema(), $tool->name());
        $this->assertSame(['okay_catalog_texts_update', Scope::CATALOG_WRITE, ['products']], [$tool->name(), $tool->requiredScope(), $tool->requiredPermissions()]);
        $this->assertSame(['category', 'brand'], $item['properties']['entity']['enum']);
        $this->assertSame(['entity', 'id'], $item['required']);
        $this->assertEqualsCanonicalizing(['entity', 'id', 'lang', 'name', 'name_h1', 'annotation', 'description', 'meta_title', 'meta_keywords', 'meta_description'], array_keys($item['properties']));
    }

    public function testImageSetChecksEntityAndPermissionBeforeDownloading(): void
    {
        $store = $this->createMock(McpImageStore::class);
        $store->expects($this->never())->method('payloadFor');
        $tool = new ImageSetTool($this->writer, $store, $this->audit, new NullLogger());
        $url = 'https://cdn.example.com/a.png';

        $result = $tool->call(['items' => [
            ['entity' => 'category', 'id' => 6, 'url' => $url],
            ['entity' => 'product', 'id' => 5, 'image' => 0, 'url' => $url],
            ['entity' => 'post', 'id' => 5, 'url' => $url],
            ['entity' => 'brand', 'id' => 0, 'url' => $url],
            ['entity' => 'brand', 'id' => 1, 'url' => $url, 'visible' => true],
            ['entity' => 'brand', 'id' => 1, 'image' => 1, 'url' => $url],
        ]], $this->principal([Scope::CATALOG_WRITE], ['products', 'brands']), $this->ctx());

        $this->assertSame(['denied', 'error', 'error', 'error', 'error', 'error'], array_column($result->structured['results'], 'status'));
        $this->assertStringContainsString('image: must be a positive integer', implode(' ', $result->structured['results'][1]['errors']));
        $this->assertStringContainsString('okay_post_upsert', implode(' ', $result->structured['results'][2]['errors']));
        $this->assertStringContainsString('image: only for entity product', implode(' ', $result->structured['results'][5]['errors']));
        $this->assertSame(AuditEntry::STATUS_DENIED, $this->entries[0]->status);
        $this->assertSame(['category', 'product', 'unknown', 'brand', 'brand', 'brand'], array_map(static fn(AuditEntry $e): ?string => $e->entityType, $this->entries));
    }

    public function testPostUpsertRefusesTwoImageSourcesWithoutWriting(): void
    {
        $blogWriter = $this->createMock(McpBlogWriter::class);
        $blogWriter->expects($this->never())->method('upsertPost');
        $store = $this->createMock(McpImageStore::class);
        $store->expects($this->never())->method('payloadFor');
        $tool = new PostUpsertTool($this->writer, $blogWriter, $this->createStub(McpBlogReader::class), $store, $this->audit, new NullLogger(), $this->createStub(ModuleSettings::class));

        $result = $tool->call(['items' => [
            ['name' => 'X', 'image' => ['url' => 'https://cdn.example.com/a.png', 'data_base64' => 'AAAA', 'filename' => 'a.png']],
        ]], $this->principal([Scope::BLOG_WRITE], ['blog']), $this->ctx());

        $this->assertSame('error', $result->structured['results'][0]['status']);
        $this->assertStringContainsString('exactly one source', implode(' ', $result->structured['results'][0]['errors']));
    }

    public function testBrandCreate(): void
    {
        $this->reader->method('languageId')->willReturnCallback(static fn(?string $c): ?int => $c === null ? null : 2);
        $this->writer->expects($this->once())->method('createBrand')->with('Acme', 2, true)
            ->willReturn($this->item(0, ItemResult::DRY_RUN, null, [], ['name' => ['before' => null, 'after' => 'Acme']]));

        $tool = new BrandCreateTool($this->writer, $this->reader, $this->audit, new NullLogger());
        $result = $tool->call(['items' => [['name' => '  <b>Acme</b> ', 'lang' => 'ua']], 'dry_run' => true], $this->principal([Scope::CATALOG_WRITE], ['brands']), $this->ctx());

        $this->assertSame('dry_run', $result->structured['results'][0]['status']);
        $this->assertSame('brand', $this->entries[0]->entityType);
    }

    public function testBrandCreateInvalidInputAndUnknownLang(): void
    {
        $this->reader->method('languageId')->willThrowException(new \InvalidArgumentException('Unknown lang "xx"'));
        $this->writer->expects($this->never())->method('createBrand');

        $tool = new BrandCreateTool($this->writer, $this->reader, $this->audit, new NullLogger());
        $result = $tool->call(['items' => [['name' => ''], ['name' => 5], ['name' => 'A', 'lang' => 'xx'], ['name' => str_repeat('a', 300)]]], $this->full(), $this->ctx());

        $this->assertSame(array_fill(0, 4, 'error'), array_column($result->structured['results'], 'status'));
    }

    public function testCategoryCreate(): void
    {
        $this->reader->method('languageId')->willReturn(null);
        $this->writer->expects($this->exactly(2))->method('createCategory')->willReturnCallback(
            function (string $name, ?int $parent, ?int $lang, bool $dry): ItemResult {
                static $n = 0;
                $this->assertSame($n++ === 0 ? [null] : [4], [$parent]);

                return $this->item(0, ItemResult::CREATED, 40 + $n);
            },
        );

        $tool = new CategoryCreateTool($this->writer, $this->reader, $this->audit, new NullLogger());
        $result = $tool->call(['items' => [['name' => 'Root'], ['name' => 'Child', 'parent_id' => 4], ['name' => 'Bad', 'parent_id' => 0]]], $this->full(), $this->ctx());

        $this->assertSame(['created', 'created', 'error'], array_column($result->structured['results'], 'status'));
        $this->assertSame(41, $result->structured['results'][0]['entity_id']);
        $this->assertArrayNotHasKey('product_id', $result->structured['results'][0]);
    }

    public function testTextContentCarriesErrorsIdsAndChanges(): void
    {
        $this->writer->method('upsert')->willReturnOnConsecutiveCalls(
            $this->item(0, ItemResult::DRY_RUN, null, [], ['name' => ['before' => null, 'after' => 'Чайник']]),
            $this->item(1, ItemResult::ERROR, null, ['variants[0].price: a new variant needs a price > 0']),
        );
        $ok = ['name' => 'N', 'variants' => [['sku' => 'S', 'price' => 5]]];

        $result = $this->upsert()->call(['items' => [$ok, $ok], 'dry_run' => true], $this->full(), $this->ctx());

        [$line, $json] = explode("\n", $result->text, 2);
        $this->assertStringContainsString('1 error', $line);
        $this->assertStringContainsString('a new variant needs a price > 0', $json);
        $this->assertStringContainsString('Чайник', $json);
        $this->assertSame($result->structured, json_decode($json, true));
    }

    public function testStockDenialBeatsValueValidation(): void
    {
        $this->writer->expects($this->never())->method('updateVariant');
        $principal = $this->principal([Scope::PRICES_WRITE], ['products']);

        $row = $this->prices()->call(['items' => [['sku' => 'A', 'price' => 'oops', 'stock' => 1]]], $principal, $this->ctx())->structured['results'][0];

        $this->assertSame('denied', $row['status']);
        $this->assertSame(AuditEntry::STATUS_DENIED, $this->entries[0]->status);
    }

    public function testVisibilityPermissionDenialBeatsValueValidation(): void
    {
        $principal = $this->principal([Scope::CATALOG_PUBLISH], ['products']);

        $row = $this->visibility()->call(['items' => [['entity_type' => 'brand', 'id' => 'x', 'visible' => 'y']]], $principal, $this->ctx())->structured['results'][0];

        $this->assertSame('denied', $row['status']);
    }

    public function testPricesSkuIsNormalisedLikeUpsert(): void
    {
        $this->writer->expects($this->once())->method('updateVariant')
            ->with(null, 'ABC', 5.0, null, false, null, false)
            ->willReturn($this->item(0, ItemResult::UPDATED, 1));

        $this->prices()->call(['items' => [['sku' => "ABC\u{00A0}", 'price' => 5]]], $this->full(), $this->ctx());
    }

    public function testSchemaDetails(): void
    {
        [$upsert, , , , $prices] = $this->tools();
        $this->assertSame(0, $prices->inputSchema()['properties']['items']['items']['properties']['price']['exclusiveMinimum']);
        $variant = $upsert->inputSchema()['properties']['items']['items']['properties']['variants']['items']['properties'];
        $this->assertSame(0, $variant['price']['exclusiveMinimum']);
        $this->assertSame(8388607, $variant['stock']['maximum']);
        foreach ($this->tools() as $tool) {
            $this->assertFalse($tool->inputSchema()['properties']['dry_run']['default']);
        }
    }

    public function testInternalItemErrorCarriesRequestReference(): void
    {
        $this->writer->method('upsert')->willThrowException(new \RuntimeException('secret detail'));

        $result = $this->upsert()->call(['items' => [['product_id' => 1, 'name' => 'N']]], $this->full(), $this->ctx());

        $errors = implode(' ', $result->structured['results'][0]['errors']);
        $this->assertStringContainsString('Reference: req1', $errors);
        $this->assertStringNotContainsString('secret detail', $result->text);
    }
}
