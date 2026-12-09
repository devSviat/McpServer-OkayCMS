<?php

namespace Modules\Sviat\McpServer;

use Aura\Sql\ExtendedPdo;
use Okay\Core\Config;
use Okay\Core\EntityFactory;
use Okay\Core\Languages;
use Okay\Core\Modules\Extender\ExtenderFacade;
use Okay\Core\Modules\Extender\ExtensionInterface;
use Okay\Core\ServiceLocator;
use Okay\Core\Settings;
use Okay\Core\Translit;
use Okay\Entities\BrandsEntity;
use Okay\Entities\CategoriesEntity;
use Okay\Entities\BlogCategoriesEntity;
use Okay\Entities\BlogEntity;
use Okay\Entities\ImagesEntity;
use Okay\Entities\ProductsEntity;
use Okay\Modules\Sviat\McpServer\Entities\McpImageSourcesEntity;
use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpBlogReader;
use Okay\Modules\Sviat\McpServer\Helpers\McpBlogWriter;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogReader;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogWriter;
use Okay\Modules\Sviat\McpServer\Helpers\McpImageStore;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ImagePayload;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ItemResult;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\StoredImage;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\ImageUrlValidator;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\CallContext;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\ToolInterface;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\ToolRegistry;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\BlogCategoryCreateTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\ImageSetTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\PostUpsertTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Write\PostVisibilitySetTool;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Okay\Modules\Sviat\McpServer\ModuleSettings;

/**
 * Запис блогу й картинок з реальним writer-ом; база в транзакції, що відкочується, файли — у
 * тимчасовому корені, завантаження підмінене.
 */
class BlogWriteToolsDatabaseTest extends TestCase
{
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private Config $config;
    private string $root = '';
    private int $fetches = 0;
    /** Анонімний нащадок з полем afterStore, див. imageStore(). */
    private McpImageStore $imageStore;
    private ImageSetTool $imageSet;
    private PostVisibilitySetTool $visibility;
    private ExtendedPdo $pdo;
    private EntityFactory $entities;
    private Languages $languages;
    private McpAuditHelper $audit;
    private McpBlogWriter $blogWriter;
    private PostUpsertTool $upsert;
    private BlogCategoryCreateTool $categoryCreate;
    private string $prefix;
    private bool $inTransaction = false;

    private int $categoryOne;
    private int $categoryTwo;
    private int $productA;
    private int $productB;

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
        $this->pdo->beginTransaction();
        $this->inTransaction = true;

        $config = $locator->getService(Config::class);
        $this->config = $config;
        $this->entities = $locator->getService(EntityFactory::class);
        $this->languages = $locator->getService(Languages::class);
        $this->audit = new McpAuditHelper($this->entities, $locator->getService(Settings::class));
        $catalogReader = new McpCatalogReader($this->entities, $this->languages, $config, 'https://shop.example');
        $blogReader = new McpBlogReader($this->entities, $this->languages, $config, 'https://shop.example');

        $this->root = sys_get_temp_dir() . '/mcp-blog-write-' . bin2hex(random_bytes(6)) . '/';
        foreach (['original_blog_dir', 'resized_blog_dir', 'original_categories_dir', 'resized_categories_dir', 'original_brands_dir', 'resized_brands_dir', 'original_images_dir', 'resized_images_dir'] as $key) {
            mkdir($this->root . $config->get($key), 0777, true);
        }
        $this->imageStore = $this->imageStore();

        $services = require dirname(__DIR__, 4) . '/Okay/Modules/Sviat/McpServer/Init/services.php';
        $catalogWriter = new McpCatalogWriter(...$this->arguments($services, McpCatalogWriter::class, [
            McpCatalogReader::class => $catalogReader,
            McpAuditHelper::class => $this->audit,
        ]));
        $this->blogWriter = new McpBlogWriter(...$this->arguments($services, McpBlogWriter::class, [
            McpCatalogReader::class => $catalogReader,
            McpAuditHelper::class => $this->audit,
            McpCatalogWriter::class => $catalogWriter,
            McpImageStore::class => $this->imageStore,
        ]));
        $this->upsert = new PostUpsertTool($catalogWriter, $this->blogWriter, $blogReader, $this->imageStore, $this->audit, new NullLogger(), $this->createStub(ModuleSettings::class));
        $this->categoryCreate = new BlogCategoryCreateTool($catalogWriter, $this->blogWriter, $catalogReader, $this->audit, new NullLogger());
        $this->imageSet = new ImageSetTool($catalogWriter, $this->imageStore, $this->audit, new NullLogger());
        $this->visibility = new PostVisibilitySetTool($catalogWriter, $this->blogWriter, $this->audit, new NullLogger());

        $categories = $this->entities->get(BlogCategoriesEntity::class);
        $this->categoryOne = (int) $categories->add(['name' => 'Mcpbw one', 'url' => 'mcpbw-one', 'parent_id' => 0, 'visible' => 1]);
        $this->categoryTwo = (int) $categories->add(['name' => 'Mcpbw two', 'url' => 'mcpbw-two', 'parent_id' => 0, 'visible' => 1]);
        $products = $this->entities->get(ProductsEntity::class);
        $this->productA = (int) $products->add(['name' => 'Mcpbw product A', 'url' => 'mcpbw-product-a', 'visible' => 1]);
        $this->productB = (int) $products->add(['name' => 'Mcpbw product B', 'url' => 'mcpbw-product-b', 'visible' => 1]);
    }

    protected function tearDown(): void
    {
        if ($this->inTransaction && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        $this->inTransaction = false;
        if (isset($this->entities)) {
            $this->entities->get(BlogCategoriesEntity::class)->initCategories();
            $this->entities->get(CategoriesEntity::class)->initCategories();
        }
        if ($this->root !== '' && is_dir($this->root)) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->root);
        }
    }

    /** Справжній store() у тимчасовому корені; afterStore дає зламати запис уже після файлу. */
    private function imageStore(): McpImageStore
    {
        $fetch = function (string $url, string $ip): array {
            $this->fetches++;

            return ['status' => 200, 'location' => null, 'body' => base64_decode(self::PNG)];
        };

        return new class ($this->config, $this->entities, new Translit(), new ImageUrlValidator(static fn(string $host): ?array => $host === 'cdn.example.com' ? ['93.184.216.34'] : null), new NullLogger(), $fetch, $this->root) extends McpImageStore {
            public ?\Closure $afterStore = null;

            public function store(string $entity, int $id, ImagePayload $p): StoredImage
            {
                $stored = parent::store($entity, $id, $p);
                if ($this->afterStore !== null) {
                    ($this->afterStore)($entity, $id);
                }

                return $stored;
            }
        };
    }

    /** @return list<string> */
    private function files(string $dirKey): array
    {
        $names = array_map('basename', glob($this->root . $this->config->get($dirKey) . '*') ?: []);
        sort($names);

        return $names;
    }

    private function put(string $dirKey, string $name): void
    {
        file_put_contents($this->root . $this->config->get($dirKey) . $name, 'x');
    }

    /**
     * @param array<string, mixed> $services
     * @param array<class-string, object> $overrides
     * @return list<object>
     */
    private function arguments(array $services, string $class, array $overrides): array
    {
        $arguments = [];
        foreach ($services[$class]['arguments'] as $reference) {
            $name = $reference->getName();
            $arguments[] = $overrides[$name] ?? ServiceLocator::getInstance()->getService($name);
        }

        return $arguments;
    }

    private function principal(): Principal
    {
        return new Principal(1, 1, [Scope::BLOG_WRITE], ['blog']);
    }

    /** @param array<string, mixed> $item */
    private function post(array $item, bool $dryRun = false): array
    {
        $result = $this->upsert->call(['items' => [$item], 'dry_run' => $dryRun], $this->principal(), new CallContext('req', '127.0.0.1'));

        return $result->structured['results'][0];
    }

    private function category(array $item, bool $dryRun = false): array
    {
        $result = $this->categoryCreate->call(['items' => [$item], 'dry_run' => $dryRun], $this->principal(), new CallContext('req', '127.0.0.1'));

        return $result->structured['results'][0];
    }

    private function scalar(string $sql, array $args = []): mixed
    {
        return $this->pdo->fetchValue($sql, $args);
    }

    private function postRow(int $id): object
    {
        return $this->entities->get(BlogEntity::class)->get($id);
    }

    /** @return list<int> */
    private function related(int $postId): array
    {
        return array_map(
            static fn(object $r): int => (int) $r->related_id,
            (array) $this->entities->get(BlogEntity::class)->getRelatedProducts(['post_id' => $postId]),
        );
    }

    private function postCount(): int
    {
        return (int) $this->scalar("SELECT COUNT(*) FROM {$this->prefix}blog");
    }

    private function auditRows(string $entityType): int
    {
        return (int) $this->scalar("SELECT COUNT(*) FROM {$this->prefix}sviat__mcp_audit WHERE entity_type = ?", [$entityType]);
    }

    private function nonMainLanguage(): object
    {
        $main = (int) $this->languages->getMainLanguage()->id;
        foreach ($this->languages->getAllLanguages() as $language) {
            if ((int) $language->id !== $main) {
                return $language;
            }
        }
        $this->markTestSkipped('потрібні принаймні дві мови');
    }

    public function testCreateBuildsUniqueUrlFromNameAndIsHidden(): void
    {
        $first = $this->post(['name' => 'Mcpbw Привіт світ']);
        $second = $this->post(['name' => 'Mcpbw Привіт світ']);

        $this->assertSame('created', $first['status'], implode('; ', $first['errors']));
        $this->assertSame('created', $second['status'], implode('; ', $second['errors']));
        $one = $this->postRow($first['entity_id']);
        $two = $this->postRow($second['entity_id']);
        $this->assertNotSame('', $one->url);
        $this->assertSame($one->url . '-2', $two->url);
        $this->assertEquals(0, $one->visible);
        $this->assertEquals(0, $two->visible);
        $this->assertEqualsWithDelta(time(), strtotime((string) $one->date), 120);
    }

    public function testShowTableContentDefaultsToOnAndCanBeOff(): void
    {
        $default = $this->post(['name' => 'Mcpbw toc default']);
        $off = $this->post(['name' => 'Mcpbw toc off', 'show_table_content' => false]);

        $this->assertEquals(1, $this->postRow($default['entity_id'])->show_table_content);
        $this->assertEquals(0, $this->postRow($off['entity_id'])->show_table_content);
    }

    public function testVisibleInInputIsRefusedAndNothingCreated(): void
    {
        $before = $this->postCount();

        $result = $this->post(['name' => 'Mcpbw sneaky', 'visible' => true]);

        $this->assertSame('error', $result['status']);
        $this->assertStringContainsString('visible', implode(' ', $result['errors']));
        $this->assertSame($before, $this->postCount());
    }

    public function testDescriptionIsSanitized(): void
    {
        $result = $this->post([
            'name' => 'Mcpbw html',
            'annotation' => '<p onclick="x()">Hi</p>',
            'description' => '<p onclick="steal()">Text</p><script>alert(1)</script>',
        ]);

        $this->assertSame('created', $result['status'], implode('; ', $result['errors']));
        $post = $this->postRow($result['entity_id']);
        $this->assertStringNotContainsString('script', $post->description);
        $this->assertStringNotContainsString('onclick', $post->description);
        $this->assertStringNotContainsString('onclick', $post->annotation);
        $this->assertStringContainsString('Text', $post->description);
    }

    public function testRelatedProductsReplaceInGivenOrderAndAbsentFieldKeepsList(): void
    {
        $created = $this->post(['name' => 'Mcpbw related', 'related_product_ids' => [$this->productB, $this->productA]]);
        $id = $created['entity_id'];
        $this->assertSame('created', $created['status'], implode('; ', $created['errors']));
        $this->assertSame([$this->productB, $this->productA], $this->related($id));

        $this->post(['id' => $id, 'related_product_ids' => [$this->productA]]);
        $this->assertSame([$this->productA], $this->related($id));

        $untouched = $this->post(['id' => $id, 'annotation' => 'Only text']);
        $this->assertSame('updated', $untouched['status']);
        $this->assertSame([$this->productA], $this->related($id));
    }

    public function testUnknownRelatedProductRejectsWholeItem(): void
    {
        $id = $this->post(['name' => 'Mcpbw guard', 'annotation' => 'Old', 'related_product_ids' => [$this->productA]])['entity_id'];

        $result = $this->post(['id' => $id, 'annotation' => 'New', 'related_product_ids' => [$this->productA, 999999]]);

        $this->assertSame('error', $result['status']);
        $this->assertStringContainsString('999999', implode(' ', $result['errors']));
        $this->assertSame([$this->productA], $this->related($id));
        $this->assertSame('Old', $this->postRow($id)->annotation);
    }

    public function testCategoryIdsFirstIsMainAndUnknownIsRefused(): void
    {
        $created = $this->post(['name' => 'Mcpbw cats', 'category_ids' => [$this->categoryTwo, $this->categoryOne]]);

        $this->assertSame('created', $created['status'], implode('; ', $created['errors']));
        $id = $created['entity_id'];
        $this->assertEquals($this->categoryTwo, $this->postRow($id)->main_category_id);
        $links = (array) $this->entities->get(BlogCategoriesEntity::class)->getPostCategories([$id]);
        $this->assertSame([$this->categoryTwo, $this->categoryOne], array_map(static fn(object $l): int => (int) $l->category_id, $links));

        $this->post(['id' => $id, 'category_ids' => [$this->categoryOne]]);
        $this->assertEquals($this->categoryOne, $this->postRow($id)->main_category_id);

        $bad = $this->post(['id' => $id, 'category_ids' => [999999]]);
        $this->assertSame('error', $bad['status']);
        $this->assertEquals($this->categoryOne, $this->postRow($id)->main_category_id);
    }

    public function testLangWritesOnlyThatLanguage(): void
    {
        $other = $this->nonMainLanguage();
        $main = (int) $this->languages->getMainLanguage()->id;
        $id = $this->post(['name' => 'Mcpbw main name', 'annotation' => 'Main annotation'])['entity_id'];
        $langBefore = $this->languages->getLangId();

        $result = $this->post(['id' => $id, 'lang' => (string) $other->label, 'name' => 'Mcpbw other name', 'annotation' => 'Other annotation']);

        $this->assertSame('updated', $result['status'], implode('; ', $result['errors']));
        $this->assertSame($langBefore, $this->languages->getLangId());
        $row = fn(int $lang): array => $this->pdo->fetchOne("SELECT name, annotation FROM {$this->prefix}lang_blog WHERE blog_id = ? AND lang_id = ?", [$id, $lang]);
        $this->assertSame(['name' => 'Mcpbw main name', 'annotation' => 'Main annotation'], $row($main));
        $this->assertSame(['name' => 'Mcpbw other name', 'annotation' => 'Other annotation'], $row((int) $other->id));
    }

    public function testUpdateOfMissingPostIsError(): void
    {
        $result = $this->post(['id' => 999999, 'name' => 'Mcpbw ghost']);

        $this->assertSame('error', $result['status']);
    }

    public function testSameInputTwiceIsUnchanged(): void
    {
        $item = [
            'name' => 'Mcpbw twice', 'annotation' => '<p>A</p>', 'category_ids' => [$this->categoryTwo, $this->categoryOne],
            'related_product_ids' => [$this->productB, $this->productA], 'date' => '2026-01-02 03:04:05', 'updated_date' => '2026-02-03',
        ];
        $created = $this->post($item);
        $this->assertSame('created', $created['status'], implode('; ', $created['errors']));

        $again = $this->post(['id' => $created['entity_id']] + $item);

        $this->assertSame('unchanged', $again['status'], implode('; ', $again['errors']));
        $this->assertSame([], $again['changes']);
    }

    public function testDryRunWritesNothing(): void
    {
        $posts = $this->postCount();
        $relations = (int) $this->scalar("SELECT COUNT(*) FROM {$this->prefix}blog_categories_relation");

        $result = $this->post(['name' => 'Mcpbw dry', 'category_ids' => [$this->categoryOne], 'related_product_ids' => [$this->productA]], true);

        $this->assertSame('dry_run', $result['status']);
        $this->assertNotSame([], $result['changes']);
        $this->assertSame($posts, $this->postCount());
        $this->assertSame($relations, (int) $this->scalar("SELECT COUNT(*) FROM {$this->prefix}blog_categories_relation"));
    }

    public function testEveryCallWritesPostAuditRow(): void
    {
        $before = $this->auditRows('post');

        $this->post(['name' => 'Mcpbw audit']);
        $this->post(['name' => 'Mcpbw audit', 'visible' => true]);
        $this->post(['name' => 'Mcpbw audit dry'], true);

        $this->assertSame($before + 3, $this->auditRows('post'));
    }

    private function principalFor(array $scopes, array $permissions): Principal
    {
        return new Principal(1, 1, $scopes, $permissions);
    }

    /** @param array<string, mixed> $item */
    private function setImage(array $item, array $permissions = ['products', 'categories', 'brands'], bool $dryRun = false): array
    {
        $result = $this->imageSet->call(['items' => [$item], 'dry_run' => $dryRun], $this->principalFor([Scope::CATALOG_WRITE], $permissions), new CallContext('req', '127.0.0.1'));

        return $result->structured['results'][0];
    }

    public function testPostImageFromUrlIsStoredAndReplacingItRemovesTheOldFile(): void
    {
        $created = $this->post(['name' => 'Mcpbw cover', 'image' => ['url' => 'https://cdn.example.com/covers/first.png?sig=secret']]);

        $this->assertSame('created', $created['status'], implode('; ', $created['errors']));
        $id = $created['entity_id'];
        $this->assertSame('first.png', $this->postRow($id)->image);
        $this->assertSame(['first.png'], $this->files('original_blog_dir'));
        $this->assertSame(['source' => 'cdn.example.com/covers/first.png', 'file' => 'first.png'], $created['changes']['image']);
        $this->assertEquals(0, $this->postRow($id)->visible);

        $replaced = $this->post(['id' => $id, 'image' => ['data_base64' => self::PNG, 'filename' => 'Second Cover.PNG']]);

        $this->assertSame('updated', $replaced['status'], implode('; ', $replaced['errors']));
        $this->assertSame('second-cover.png', $this->postRow($id)->image);
        $this->assertSame(['second-cover.png'], $this->files('original_blog_dir'));
        $this->assertSame('file, ' . strlen(base64_decode(self::PNG)) . ' bytes', $replaced['changes']['image']['source']);
    }

    public function testPostImageDryRunDownloadsButWritesNothing(): void
    {
        $id = $this->post(['name' => 'Mcpbw dry cover'])['entity_id'];
        $posts = $this->postCount();

        $create = $this->post(['name' => 'Mcpbw dry new', 'image' => ['url' => 'https://cdn.example.com/a.png']], true);
        $update = $this->post(['id' => $id, 'image' => ['url' => 'https://cdn.example.com/b.png']], true);

        $this->assertSame(['dry_run', 'dry_run'], [$create['status'], $update['status']], implode('; ', [...$create['errors'], ...$update['errors']]));
        $this->assertSame(['source' => 'cdn.example.com/b.png'], $update['changes']['image']);
        $this->assertSame(2, $this->fetches);
        $this->assertSame([], $this->files('original_blog_dir'));
        $this->assertSame($posts, $this->postCount());
        $this->assertSame('', (string) $this->postRow($id)->image);
    }

    public function testPostImageBadSourceRejectsTheItem(): void
    {
        $posts = $this->postCount();

        $both = $this->post(['name' => 'Mcpbw both', 'image' => ['url' => 'https://cdn.example.com/a.png', 'data_base64' => self::PNG, 'filename' => 'a.png']]);
        $unreachable = $this->post(['name' => 'Mcpbw private', 'image' => ['url' => 'https://inside.example.net/a.png']]);

        $this->assertSame('error', $both['status']);
        $this->assertSame('error', $unreachable['status']);
        $this->assertSame(0, $this->fetches);
        $this->assertSame($posts, $this->postCount());
        $this->assertSame([], $this->files('original_blog_dir'));
    }

    public function testFailedPostWriteAfterStoreLeavesNoNewFileAndKeepsTheOldImage(): void
    {
        $id = (int) $this->entities->get(BlogEntity::class)->add(['name' => 'Mcpbw old cover', 'url' => 'mcpbw-old-cover', 'visible' => 0, 'image' => 'old.png']);
        $this->put('original_blog_dir', 'old.png');
        $this->put('resized_blog_dir', 'old.100x100.png');
        // Something after store() changes the row behind the writer's back, so verify() fails and the item rolls back.
        $this->imageStore->afterStore = function (string $entity, int $postId): void {
            $this->entities->get(BlogEntity::class)->update($postId, ['image' => 'clobbered.png']);
        };

        $result = $this->post(['id' => $id, 'annotation' => 'New', 'image' => ['url' => 'https://cdn.example.com/new.png']]);

        $this->assertSame('error', $result['status']);
        $this->assertSame('old.png', $this->postRow($id)->image);
        $this->assertSame('', (string) $this->postRow($id)->annotation);
        $this->assertSame(['old.png'], $this->files('original_blog_dir'));
        $this->assertSame(['old.100x100.png'], $this->files('resized_blog_dir'));
    }

    public function testImageSetForCategoryAndBrand(): void
    {
        $category = (int) $this->entities->get(CategoriesEntity::class)->add(['name' => 'Mcpbw cat', 'url' => 'mcpbw-cat', 'parent_id' => 0, 'visible' => 1, 'image' => 'old-cat.png']);
        $this->put('original_categories_dir', 'old-cat.png');
        $brand = (int) $this->entities->get(BrandsEntity::class)->add(['name' => 'Mcpbw brand', 'url' => 'mcpbw-brand', 'visible' => 1]);
        $this->entities->get(CategoriesEntity::class)->initCategories();

        $dry = $this->setImage(['entity' => 'category', 'id' => $category, 'url' => 'https://cdn.example.com/cat.png'], dryRun: true);
        $this->assertSame('dry_run', $dry['status'], implode('; ', $dry['errors']));
        $this->assertSame(['old-cat.png'], $this->files('original_categories_dir'));

        $set = $this->setImage(['entity' => 'category', 'id' => $category, 'url' => 'https://cdn.example.com/cat.png?x=1']);
        $this->assertSame('updated', $set['status'], implode('; ', $set['errors']));
        $this->entities->get(CategoriesEntity::class)->initCategories();
        $this->assertSame('cat.png', $this->entities->get(CategoriesEntity::class)->get($category)->image);
        $this->assertSame(['cat.png'], $this->files('original_categories_dir'));

        $branded = $this->setImage(['entity' => 'brand', 'id' => $brand, 'data_base64' => self::PNG, 'filename' => 'logo.png']);
        $this->assertSame('updated', $branded['status'], implode('; ', $branded['errors']));
        $this->assertSame('logo.png', $this->entities->get(BrandsEntity::class)->get($brand)->image);
        $this->assertSame(['logo.png'], $this->files('original_brands_dir'));
    }

    public function testImageSetAuditRowHasSourceAndFile(): void
    {
        $brand = (int) $this->entities->get(BrandsEntity::class)->add(['name' => 'Mcpbw audited', 'url' => 'mcpbw-audited', 'visible' => 1]);

        $this->setImage(['entity' => 'brand', 'id' => $brand, 'url' => 'https://cdn.example.com/logos/audited.png?token=secret']);
        $this->setImage(['entity' => 'brand', 'id' => $brand, 'data_base64' => self::PNG, 'filename' => 'x.png']);

        $rows = $this->pdo->fetchAll("SELECT status, entity_type, entity_id, changes FROM {$this->prefix}sviat__mcp_audit WHERE tool = 'okay_image_set' ORDER BY id DESC LIMIT 2");
        $this->assertCount(2, $rows);
        [$file, $url] = $rows;
        $this->assertSame(['ok', 'brand', $brand], [$url['status'], $url['entity_type'], (int) $url['entity_id']]);
        $this->assertSame(['image' => ['source' => 'cdn.example.com/logos/audited.png', 'file' => 'audited.png']], json_decode($url['changes'], true));
        $this->assertSame(['image' => ['source' => 'file, ' . strlen(base64_decode(self::PNG)) . ' bytes', 'file' => 'x.png']], json_decode($file['changes'], true));
        $this->assertStringNotContainsString('secret', $url['changes']);
    }

    public function testImageSetRefusals(): void
    {
        $category = (int) $this->entities->get(CategoriesEntity::class)->add(['name' => 'Mcpbw guarded', 'url' => 'mcpbw-guarded', 'parent_id' => 0, 'visible' => 1]);
        $this->entities->get(CategoriesEntity::class)->initCategories();
        $url = 'https://cdn.example.com/a.png';

        $denied = $this->setImage(['entity' => 'category', 'id' => $category, 'url' => $url], ['products', 'brands']);
        $product = $this->setImage(['entity' => 'product', 'id' => $this->productA, 'url' => $url]);
        $post = $this->setImage(['entity' => 'post', 'id' => 1, 'url' => $url]);
        $this->assertSame(0, $this->fetches);
        $missing = $this->setImage(['entity' => 'category', 'id' => 999999, 'url' => $url]);

        $this->assertSame('denied', $denied['status']);
        $this->assertSame('error', $product['status']);
        $this->assertStringContainsString('okay_products_upsert', implode(' ', $product['errors']));
        $this->assertSame('error', $post['status']);
        $this->assertSame('error', $missing['status']);
        $this->assertStringContainsString('not found', implode(' ', $missing['errors']));
        $this->assertSame(0, $this->fetches, 'an unknown id must not trigger a download');
        $this->assertSame([], $this->files('original_categories_dir'));
        $this->assertSame([], $this->files('original_brands_dir'));
    }

    public function testPostVisibilityToolPublishesAndHides(): void
    {
        $id = $this->post(['name' => 'Mcpbw publish'])['entity_id'];
        $publisher = $this->principalFor([Scope::BLOG_PUBLISH], ['blog']);
        $call = fn(bool $visible, bool $dryRun = false): array => $this->visibility->call(
            ['items' => [['id' => $id, 'visible' => $visible]], 'dry_run' => $dryRun],
            $publisher,
            new CallContext('req', '127.0.0.1'),
        )->structured['results'][0];

        $this->assertSame('dry_run', $call(true, true)['status']);
        $this->assertEquals(0, $this->postRow($id)->visible);
        $this->assertSame('updated', $call(true)['status']);
        $this->assertEquals(1, $this->postRow($id)->visible);
        $this->assertSame('updated', $call(false)['status']);
        $this->assertEquals(0, $this->postRow($id)->visible);
    }

    public function testPostVisibilityToolIsHiddenFromBlogWriteOnlyTokens(): void
    {
        $registry = new ToolRegistry([$this->upsert, $this->visibility]);
        $names = static fn(Principal $p): array => array_map(static fn(ToolInterface $t): string => $t->name(), $registry->listFor($p));

        $this->assertSame(['okay_post_upsert'], $names($this->principalFor([Scope::BLOG_WRITE], ['blog'])));
        $this->assertSame(['okay_post_visibility_set'], $names($this->principalFor([Scope::BLOG_PUBLISH], ['blog'])));
        $this->assertSame([], $names($this->principalFor([Scope::BLOG_PUBLISH], ['products'])));
    }

    public function testExplicitUrlTakenByAnotherPostIsRefused(): void
    {
        $this->post(['name' => 'Mcpbw first', 'url' => 'mcpbw-taken']);

        $result = $this->post(['name' => 'Mcpbw second', 'url' => 'mcpbw-taken']);

        $this->assertSame('error', $result['status']);
    }

    public function testSetPostVisibility(): void
    {
        $id = $this->post(['name' => 'Mcpbw visibility'])['entity_id'];

        $dry = $this->blogWriter->setPostVisibility($id, true, true);
        $this->assertSame(ItemResult::DRY_RUN, $dry->status);
        $this->assertEquals(0, $this->postRow($id)->visible);

        $shown = $this->blogWriter->setPostVisibility($id, true, false);
        $this->assertSame(ItemResult::UPDATED, $shown->status, implode('; ', $shown->errors));
        $this->assertEquals(1, $this->postRow($id)->visible);

        $this->assertSame(ItemResult::UNCHANGED, $this->blogWriter->setPostVisibility($id, true, false)->status);
        $this->assertSame(ItemResult::UPDATED, $this->blogWriter->setPostVisibility($id, false, false)->status);
        $this->assertEquals(0, $this->postRow($id)->visible);
        $this->assertSame(ItemResult::ERROR, $this->blogWriter->setPostVisibility(999999, true, false)->status);
    }

    public function testBlogCategoryCreateIsHiddenUniqueAndRejectsDuplicates(): void
    {
        $dry = $this->category(['name' => 'Mcpbw fresh'], true);
        $this->assertSame('dry_run', $dry['status']);

        $created = $this->category(['name' => 'Mcpbw fresh']);
        $this->assertSame('created', $created['status'], implode('; ', $created['errors']));
        $row = $this->entities->get(BlogCategoriesEntity::class)->get($created['entity_id']);
        $this->assertEquals(0, $row->visible);
        $this->assertEquals(0, $row->parent_id);

        $duplicate = $this->category(['name' => 'mcpbw FRESH']);
        $this->assertSame('error', $duplicate['status']);
        $this->assertStringContainsString((string) $created['entity_id'], implode(' ', $duplicate['errors']));

        $child = $this->category(['name' => 'Mcpbw fresh', 'parent_id' => $created['entity_id']]);
        $this->assertSame('created', $child['status'], implode('; ', $child['errors']));
        $this->assertEquals($created['entity_id'], $this->entities->get(BlogCategoriesEntity::class)->get($child['entity_id'])->parent_id);

        $this->assertSame('error', $this->category(['name' => 'Mcpbw orphan', 'parent_id' => 999999])['status']);
        $this->assertSame('error', $this->category(['name' => 'Mcpbw sneaky', 'visible' => true])['status']);
        $this->assertGreaterThan(0, $this->auditRows('blog_category'));
    }

    public function testUrlDownloadsAreLimitedPerCallAndTheBudgetResets(): void
    {
        $items = [];
        for ($i = 1; $i <= McpImageStore::MAX_DOWNLOADS_PER_CALL + 2; $i++) {
            $items[] = ['name' => 'Mcpbw budget ' . $i, 'image' => ['url' => 'https://cdn.example.com/b' . $i . '.png']];
        }
        $call = fn(array $batch) => $this->upsert->call(['items' => $batch, 'dry_run' => true], $this->principal(), new CallContext('req', '127.0.0.1'))->structured['results'];

        $results = $call($items);

        $this->assertSame(McpImageStore::MAX_DOWNLOADS_PER_CALL, $this->fetches);
        $this->assertSame(['dry_run', 'error', 'error'], [$results[0]['status'], ...array_column(array_slice($results, -2), 'status')]);
        $this->assertStringContainsString('too many image downloads in one call (max 10)', implode(' ', $results[10]['errors']));

        $this->fetches = 0;
        $this->assertSame('dry_run', $call([$items[0]])[0]['status']);
        $this->assertSame(1, $this->fetches);
    }

    public function testBase64ImagesDoNotUseTheDownloadBudget(): void
    {
        $items = [];
        for ($i = 1; $i <= McpImageStore::MAX_DOWNLOADS_PER_CALL + 2; $i++) {
            $items[] = ['name' => 'Mcpbw inline ' . $i, 'image' => ['data_base64' => self::PNG, 'filename' => 'i' . $i . '.png']];
        }

        $results = $this->upsert->call(['items' => $items, 'dry_run' => true], $this->principal(), new CallContext('req', '127.0.0.1'))->structured['results'];

        $this->assertSame(['dry_run'], array_values(array_unique(array_column($results, 'status'))));
    }

    public function testThrowingStoreExtenderLeavesNoOrphanFile(): void
    {
        ThrowingStoreExtender::register();
        $id = $this->post(['name' => 'Mcpbw extender'])['entity_id'];
        ThrowingStoreExtender::$throw = true;
        try {
            $result = $this->post(['id' => $id, 'image' => ['url' => 'https://cdn.example.com/orphan.png']]);
        } finally {
            ThrowingStoreExtender::$throw = false;
        }

        $this->assertSame('error', $result['status']);
        $this->assertSame([], $this->files('original_blog_dir'));
        $this->assertSame('', (string) $this->postRow($id)->image);
    }

    public function testBlogCategoryCreateNeedsTheBlogCategoriesManagerPermission(): void
    {
        $registry = new ToolRegistry([$this->categoryCreate]);
        $names = static fn(Principal $p): array => array_map(static fn(ToolInterface $t): string => $t->name(), $registry->listFor($p));

        $this->assertSame(['blog', 'blog_categories'], $this->categoryCreate->requiredPermissions());
        $this->assertSame([], $names($this->principalFor([Scope::BLOG_WRITE], ['products', 'blog'])));
        $this->assertSame(['okay_blog_category_create'], $names($this->principalFor([Scope::BLOG_WRITE], ['products', 'blog', 'blog_categories'])));
    }

    /**
     * Рядки images товару з позиціями 1..n і файлами (оригінал + ресайз) для локальних імен.
     *
     * @param list<string> $filenames
     * @return list<int> ids рядків у порядку позицій
     */
    private function productImages(int $product, array $filenames): array
    {
        $ids = [];
        foreach ($filenames as $i => $filename) {
            $ids[] = (int) $this->entities->get(ImagesEntity::class)->add(['product_id' => $product, 'filename' => $filename, 'position' => $i + 1]);
            if (!str_contains($filename, '/')) {
                $this->put('original_images_dir', $filename);
                $this->put('resized_images_dir', preg_replace('/\.(\w+)$/', '.600x600.$1', $filename));
                $this->put('resized_images_dir', preg_replace('/\.(\w+)$/', '.600x600.$1.webp', $filename));
            }
        }

        return $ids;
    }

    private function imageRow(int $id): object
    {
        return $this->entities->get(ImagesEntity::class)->get($id);
    }

    public function testProductImageReplacesSecondImageInPlace(): void
    {
        [$first, $second] = $this->productImages($this->productA, ['a1.png', 'a2.png']);
        $this->entities->get(ProductsEntity::class)->update($this->productA, ['main_image_id' => $first]);

        $set = $this->setImage(['entity' => 'product', 'id' => $this->productA, 'image' => 2, 'url' => 'https://cdn.example.com/new.png']);

        $this->assertSame('updated', $set['status'], implode('; ', $set['errors']));
        $this->assertSame($this->productA, $set['entity_id']);
        $row = $this->imageRow($second);
        $this->assertSame(['new.png', $this->productA, 2], [(string) $row->filename, (int) $row->product_id, (int) $row->position]);
        $this->assertSame('a1.png', (string) $this->imageRow($first)->filename);
        $this->assertSame($first, (int) $this->entities->get(ProductsEntity::class)->get($this->productA)->main_image_id);
        $this->assertSame(['a1.png', 'new.png'], $this->files('original_images_dir'));
        $this->assertSame(['a1.600x600.png', 'a1.600x600.png.webp'], $this->files('resized_images_dir'));
        $this->assertSame(['image_number' => 2, 'previous' => 'a2.png'], array_intersect_key($set['changes'], ['image_number' => 1, 'previous' => 1]));

        $audit = $this->pdo->fetchOne("SELECT status, entity_type, entity_id FROM {$this->prefix}sviat__mcp_audit WHERE tool = 'okay_image_set' ORDER BY id DESC LIMIT 1");
        $this->assertSame(['ok', 'product', $this->productA], [$audit['status'], $audit['entity_type'], (int) $audit['entity_id']]);
    }

    public function testProductImageWithoutNumberReplacesMain(): void
    {
        [$first, $second] = $this->productImages($this->productA, ['a1.png', 'a2.png']);
        $this->entities->get(ProductsEntity::class)->update($this->productA, ['main_image_id' => $second]);
        [$onlyFirst] = $this->productImages($this->productB, ['b1.png', 'b2.png']);
        $this->entities->get(ProductsEntity::class)->update($this->productB, ['main_image_id' => 0]);

        $main = $this->setImage(['entity' => 'product', 'id' => $this->productA, 'data_base64' => self::PNG, 'filename' => 'main.png']);
        $noMain = $this->setImage(['entity' => 'product', 'id' => $this->productB, 'data_base64' => self::PNG, 'filename' => 'first.png']);

        $this->assertSame('updated', $main['status'], implode('; ', $main['errors']));
        $this->assertSame(['a1.png', 'main.png'], [(string) $this->imageRow($first)->filename, (string) $this->imageRow($second)->filename]);
        $this->assertSame('updated', $noMain['status'], implode('; ', $noMain['errors']));
        $this->assertSame('first.png', (string) $this->imageRow($onlyFirst)->filename);
    }

    public function testProductImageRefusedWithoutDownloadForMissingImage(): void
    {
        $this->productImages($this->productA, ['a1.png']);
        $url = 'https://cdn.example.com/a.png';

        $outOfRange = $this->setImage(['entity' => 'product', 'id' => $this->productA, 'image' => 2, 'url' => $url]);
        $zero = $this->setImage(['entity' => 'product', 'id' => $this->productA, 'image' => 0, 'url' => $url]);
        $noImages = $this->setImage(['entity' => 'product', 'id' => $this->productB, 'url' => $url]);
        $missing = $this->setImage(['entity' => 'product', 'id' => 999999, 'url' => $url]);
        $forCategory = $this->setImage(['entity' => 'brand', 'id' => 1, 'image' => 1, 'url' => $url]);

        $this->assertSame(['error', 'error', 'error', 'error', 'error'], array_column([$outOfRange, $zero, $noImages, $missing, $forCategory], 'status'));
        $this->assertStringContainsString('has 1 image', implode(' ', $outOfRange['errors']));
        $this->assertStringContainsString('okay_products_upsert', implode(' ', $noImages['errors']));
        $this->assertStringContainsString('not found', implode(' ', $missing['errors']));
        $this->assertSame(0, $this->fetches);
        $this->assertSame(['a1.png'], $this->files('original_images_dir'));
    }

    public function testProductImageReplacesARowThatStillHoldsAUrl(): void
    {
        [$row] = $this->productImages($this->productA, ['https://cdn.example.com/raw/x.jpg']);

        $set = $this->setImage(['entity' => 'product', 'id' => $this->productA, 'url' => 'https://cdn.example.com/y.png']);

        $this->assertSame('updated', $set['status'], implode('; ', $set['errors']));
        $this->assertSame('y.png', (string) $this->imageRow($row)->filename);
        $this->assertSame(['y.png'], $this->files('original_images_dir'));
    }

    public function testProductImageDryRunWritesNothing(): void
    {
        [$row] = $this->productImages($this->productA, ['a1.png']);

        $dry = $this->setImage(['entity' => 'product', 'id' => $this->productA, 'image' => 1, 'url' => 'https://cdn.example.com/new.png'], dryRun: true);

        $this->assertSame('dry_run', $dry['status'], implode('; ', $dry['errors']));
        $this->assertSame('a1.png', (string) $this->imageRow($row)->filename);
        $this->assertSame(['a1.png'], $this->files('original_images_dir'));
        $this->assertSame(['a1.600x600.png', 'a1.600x600.png.webp'], $this->files('resized_images_dir'));
    }

    public function testProductImageKeepsAFileAnotherProductUses(): void
    {
        [$row] = $this->productImages($this->productA, ['shared.png']);
        $this->entities->get(ImagesEntity::class)->add(['product_id' => $this->productB, 'filename' => 'shared.png', 'position' => 1]);

        $set = $this->setImage(['entity' => 'product', 'id' => $this->productA, 'url' => 'https://cdn.example.com/own.png']);

        $this->assertSame('updated', $set['status'], implode('; ', $set['errors']));
        $this->assertSame('own.png', (string) $this->imageRow($row)->filename);
        $this->assertSame(['own.png', 'shared.png'], $this->files('original_images_dir'));
    }

    public function testProductImageUpdatesSources(): void
    {
        [$first, $second] = $this->productImages($this->productA, ['a1.png', 'a2.png']);
        $sources = $this->entities->get(McpImageSourcesEntity::class);
        $sources->add(['image_id' => $first, 'product_id' => $this->productA, 'url' => 'https://old.example.com/a1.png']);
        $sources->add(['image_id' => $second, 'product_id' => $this->productA, 'url' => 'https://old.example.com/a2.png']);

        $this->setImage(['entity' => 'product', 'id' => $this->productA, 'image' => 1, 'url' => 'https://cdn.example.com/New.png?v=1']);
        $this->setImage(['entity' => 'product', 'id' => $this->productA, 'image' => 2, 'data_base64' => self::PNG, 'filename' => 'file.png']);

        $bySource = static fn(int $id): array => array_map(static fn(object $s): string => (string) $s->url, array_values((array) $sources->find(['image_id' => $id])));
        $this->assertSame([ImageUrlValidator::normalize('https://cdn.example.com/New.png?v=1')], $bySource($first));
        $this->assertSame([], $bySource($second));
    }

}

/** Тригер ядра статичний, тож реєструється раз; кидає лише коли ввімкнено. */
class ThrowingStoreExtender implements ExtensionInterface
{
    public static bool $throw = false;
    private static bool $registered = false;

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }
        ServiceLocator::getInstance()->getService(ExtenderFacade::class)->newQueueExtension(
            ['class' => McpImageStore::class, 'method' => 'store'],
            ['class' => self::class, 'method' => 'fail'],
        );
        self::$registered = true;
    }

    public function fail(mixed $output): void
    {
        if (self::$throw) {
            throw new \RuntimeException('extender failed');
        }
    }
}
