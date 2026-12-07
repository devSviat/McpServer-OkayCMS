<?php

namespace Modules\Sviat\McpServer;

use Aura\Sql\ExtendedPdo;
use Okay\Core\Config;
use Okay\Core\EntityFactory;
use Okay\Core\Languages;
use Okay\Core\ServiceLocator;
use Okay\Core\Settings;
use Okay\Entities\AuthorsEntity;
use Okay\Entities\BlogCategoriesEntity;
use Okay\Entities\BlogEntity;
use Okay\Entities\ProductsEntity;
use Okay\Entities\VariantsEntity;
use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpBlogReader;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogReader;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\CallContext;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Read\BlogInfoTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Read\PostGetTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\Read\PostsSearchTool;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\ToolInterface;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\ToolRegistry;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\ToolResult;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** Інструменти читання блогу на живій MariaDB; фікстура живе в транзакції, що відкочується. */
class BlogReadToolsDatabaseTest extends TestCase
{
    private const string URL = 'mcpbr-post';

    private ExtendedPdo $pdo;
    private EntityFactory $entities;
    private Languages $languages;
    private McpBlogReader $blog;
    private McpCatalogReader $catalog;
    private bool $inTransaction = false;

    private int $postId;
    private int $categoryId;
    private int $otherCategoryId;
    private int $authorId;
    private int $productA;
    private int $productB;

    protected function setUp(): void
    {
        try {
            $locator = ServiceLocator::getInstance();
            $this->pdo = $locator->getService(ExtendedPdo::class);
            $prefix = (string) $locator->getService(Config::class)->get('db_prefix');
            $this->pdo->query("SELECT 1 FROM {$prefix}sviat__mcp_audit LIMIT 1");
            $this->pdo->query("SELECT 1 FROM {$prefix}sviat__mcp_read_counters LIMIT 1");
        } catch (\PDOException $e) {
            $this->markTestSkipped('немає бази або таблиць McpServer: ' . $e->getMessage());
        }

        $this->pdo->beginTransaction();
        $this->inTransaction = true;

        $this->entities = $locator->getService(EntityFactory::class);
        $this->languages = $locator->getService(Languages::class);
        $config = $locator->getService(Config::class);
        $this->blog = new McpBlogReader($this->entities, $this->languages, $config, 'https://shop.example');
        $this->catalog = new McpCatalogReader($this->entities, $this->languages, $config, 'https://shop.example');

        $this->createFixture();
    }

    protected function tearDown(): void
    {
        if ($this->inTransaction && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        $this->inTransaction = false;
        if (isset($this->entities)) {
            $this->entities->get(BlogCategoriesEntity::class)->initCategories();
        }
    }

    private function createFixture(): void
    {
        $categories = $this->entities->get(BlogCategoriesEntity::class);
        $this->categoryId = (int) $categories->add(['name' => 'Mcpbr news', 'url' => 'mcpbr-news', 'parent_id' => 0, 'visible' => 1]);
        $this->otherCategoryId = (int) $categories->add(['name' => 'Mcpbr tips', 'url' => 'mcpbr-tips', 'parent_id' => 0, 'visible' => 0]);
        $this->authorId = (int) $this->entities->get(AuthorsEntity::class)->add(['name' => 'Mcpbr author', 'url' => 'mcpbr-author', 'visible' => 1]);

        $products = $this->entities->get(ProductsEntity::class);
        $variants = $this->entities->get(VariantsEntity::class);
        $this->productA = (int) $products->add(['name' => 'Mcpbr product A', 'url' => 'mcpbr-product-a', 'visible' => 1]);
        $this->productB = (int) $products->add(['name' => 'Mcpbr product B', 'url' => 'mcpbr-product-b', 'visible' => 0]);
        $variants->add(['product_id' => $this->productA, 'sku' => 'MCPBR-A', 'price' => 1, 'position' => 1]);
        $variants->add(['product_id' => $this->productB, 'sku' => 'MCPBR-B', 'price' => 1, 'position' => 1]);

        $blog = $this->entities->get(BlogEntity::class);
        $this->postId = (int) $blog->add([
            'name' => 'Mcpbr стаття',
            'url' => self::URL,
            'visible' => 0,
            'main_category_id' => $this->categoryId,
            'author_id' => $this->authorId,
            'annotation' => 'Анотація',
            'description' => '<p>Текст</p>',
            'meta_title' => 'Мета назва',
            'meta_keywords' => 'мета ключі',
            'meta_description' => 'Мета опис',
            'date' => '2026-12-01',
            'updated_date' => '2026-12-02',
            'read_time' => 7,
            'show_table_content' => 1,
        ]);
        $categories->addPostCategory($this->postId, $this->otherCategoryId, 1);
        $categories->addPostCategory($this->postId, $this->categoryId, 2);
        $blog->addRelatedProduct($this->postId, $this->productB, 1);
        $blog->addRelatedProduct($this->postId, $this->productA, 2);
    }

    private function principal(): Principal
    {
        return new Principal(7, 3, ['blog:read'], ['blog']);
    }

    private function tool(string $class): ToolInterface
    {
        $audit = new McpAuditHelper($this->entities, ServiceLocator::getInstance()->getService(Settings::class));

        return new $class($this->blog, $this->catalog, $audit, new NullLogger());
    }

    private function call(string $class, array $args = []): ToolResult
    {
        return $this->tool($class)->call($args, $this->principal(), new CallContext('req-1', '127.0.0.1'));
    }

    public function testPostGetByIdAndUrlReturnsCard(): void
    {
        foreach ([['id' => $this->postId], ['url' => self::URL]] as $args) {
            $result = $this->call(PostGetTool::class, $args);

            $this->assertFalse($result->isError, $result->text);
            $card = $result->structured;
            $this->assertSame($this->postId, $card['id']);
            $this->assertSame('Mcpbr стаття', $card['name']);
            $this->assertSame(self::URL, $card['url']);
            $this->assertFalse($card['visible']);
            $this->assertSame('Анотація', $card['annotation']);
            $this->assertSame('<p>Текст</p>', $card['description']);
            $this->assertSame('Мета назва', $card['meta_title']);
            $this->assertSame('мета ключі', $card['meta_keywords']);
            $this->assertSame('Мета опис', $card['meta_description']);
            $this->assertSame([$this->categoryId, $this->otherCategoryId], $card['category_ids']);
            $this->assertSame($this->authorId, $card['author_id']);
            $this->assertStringStartsWith('2026-12-01', $card['date']);
            $this->assertStringStartsWith('2026-12-02', $card['updated_date']);
            $this->assertSame(7, $card['read_time']);
            $this->assertTrue($card['show_table_content']);
            $this->assertNull($card['image_url']);
            $this->assertSame(
                [
                    ['id' => $this->productB, 'name' => 'Mcpbr product B', 'sku' => 'MCPBR-B', 'visible' => false],
                    ['id' => $this->productA, 'name' => 'Mcpbr product A', 'sku' => 'MCPBR-A', 'visible' => true],
                ],
                $card['related_products'],
            );
            json_encode($card, JSON_THROW_ON_ERROR);
        }
    }

    public function testPostGetImageUrlIsBuiltFromOriginalDir(): void
    {
        $this->entities->get(BlogEntity::class)->update($this->postId, ['image' => 'mcpbr cover.jpg']);

        $card = $this->call(PostGetTool::class, ['id' => $this->postId])->structured;

        $this->assertStringStartsWith('https://shop.example/', $card['image_url']);
        $this->assertStringEndsWith('/mcpbr%20cover.jpg', $card['image_url']);
    }

    public function testPostGetErrors(): void
    {
        $this->assertStringContainsString('not found', $this->call(PostGetTool::class, ['url' => 'mcpbr-none'])->text);
        $this->assertTrue($this->call(PostGetTool::class, [])->isError);
        $this->assertTrue($this->call(PostGetTool::class, ['id' => $this->postId, 'url' => self::URL])->isError);
        $this->assertTrue($this->call(PostGetTool::class, ['id' => $this->postId, 'lang' => 'xx'])->isError);
    }

    public function testPostGetInOtherLanguageUsesItsTextsAndRestoresLanguage(): void
    {
        $before = (int) $this->languages->getLangId();
        $other = null;
        foreach ($this->languages->getAllLanguages() as $language) {
            if ((int) $language->id !== $before) {
                $other = $language;
            }
        }
        $this->assertNotNull($other, 'для перевірки потрібні щонайменше дві мови');

        $this->languages->setLangId((int) $other->id);
        $this->entities->get(BlogEntity::class)->update($this->postId, ['name' => 'Mcpbr статья', 'annotation' => 'Аннотация']);
        $this->languages->setLangId($before);

        $card = $this->call(PostGetTool::class, ['id' => $this->postId, 'lang' => (string) $other->label])->structured;

        $this->assertSame('Mcpbr статья', $card['name']);
        $this->assertSame('Аннотация', $card['annotation']);
        $this->assertSame($before, $this->languages->getLangId());
        $this->assertSame('Mcpbr стаття', $this->call(PostGetTool::class, ['id' => $this->postId])->structured['name']);
    }

    public function testPostsSearchFindsHiddenPostByTextAndFilters(): void
    {
        $found = $this->call(PostsSearchTool::class, ['text' => 'Mcpbr']);
        $this->assertFalse($found->isError, $found->text);
        $this->assertSame([$this->postId], array_column($found->structured['items'], 'id'));
        $this->assertSame(1, $found->structured['total']);
        $this->assertSame(1, $found->structured['page']);
        $this->assertSame(20, $found->structured['limit']);
        $item = $found->structured['items'][0];
        $this->assertSame(['id', 'name', 'url', 'visible', 'main_category_id', 'author_id', 'date', 'updated_date'], array_keys($item));
        $this->assertFalse($item['visible']);
        $this->assertStringStartsWith('2026-12-02', $item['updated_date']);

        $hidden = $this->call(PostsSearchTool::class, ['text' => 'Mcpbr', 'visible' => false]);
        $this->assertSame([$this->postId], array_column($hidden->structured['items'], 'id'));
        $visible = $this->call(PostsSearchTool::class, ['text' => 'Mcpbr', 'visible' => true]);
        $this->assertSame([], $visible->structured['items']);
        $this->assertSame(0, $visible->structured['total']);

        $byCategory = $this->call(PostsSearchTool::class, ['text' => 'Mcpbr', 'category_id' => $this->otherCategoryId]);
        $this->assertSame([$this->postId], array_column($byCategory->structured['items'], 'id'));
        $none = $this->call(PostsSearchTool::class, ['text' => 'Mcpbr', 'category_id' => $this->categoryId + 100000]);
        $this->assertSame([], $none->structured['items']);
    }

    public function testPostsSearchPaginationAndLimits(): void
    {
        $this->entities->get(BlogEntity::class)->add(['name' => 'Mcpbr second', 'url' => 'mcpbr-second', 'visible' => 1, 'date' => '2026-12-02']);

        $page = $this->call(PostsSearchTool::class, ['text' => 'Mcpbr', 'limit' => 1, 'page' => 2]);
        $this->assertSame(2, $page->structured['total']);
        $this->assertSame(2, $page->structured['page']);
        $this->assertCount(1, $page->structured['items']);

        $this->assertTrue($this->call(PostsSearchTool::class, ['limit' => 500])->isError);
        $this->assertTrue($this->call(PostsSearchTool::class, ['page' => 0])->isError);
        $this->assertTrue($this->call(PostsSearchTool::class, ['page' => 100001])->isError);
        $this->assertTrue($this->call(PostsSearchTool::class, ['visible' => 'yes'])->isError);
        $this->assertTrue($this->call(PostsSearchTool::class, ['colour' => 'red'])->isError);
    }

    public function testBlogInfoListsCategoriesAndAuthors(): void
    {
        $info = $this->call(BlogInfoTool::class)->structured;

        $this->assertSame(['categories', 'authors'], array_keys($info));
        $this->assertContains(
            ['id' => $this->categoryId, 'parent_id' => 0, 'name' => 'Mcpbr news', 'url' => 'mcpbr-news', 'visible' => true],
            $info['categories'],
        );
        $this->assertContains(
            ['id' => $this->otherCategoryId, 'parent_id' => 0, 'name' => 'Mcpbr tips', 'url' => 'mcpbr-tips', 'visible' => false],
            $info['categories'],
        );
        $this->assertContains(['id' => $this->authorId, 'name' => 'Mcpbr author'], $info['authors']);
    }

    public function testExistingProductIdsDropsUnknown(): void
    {
        $this->assertEqualsCanonicalizing(
            [$this->productA, $this->productB],
            $this->blog->existingProductIds([$this->productA, $this->productB, $this->productB + 100000]),
        );
        $this->assertSame([], $this->blog->existingProductIds([]));
    }

    public function testToolMetadata(): void
    {
        $expected = [
            BlogInfoTool::class => 'okay_blog_info',
            PostsSearchTool::class => 'okay_posts_search',
            PostGetTool::class => 'okay_post_get',
        ];
        foreach ($expected as $class => $name) {
            $tool = $this->tool($class);
            $this->assertSame($name, $tool->name());
            $this->assertSame('blog:read', $tool->requiredScope());
            $this->assertSame(['blog'], $tool->requiredPermissions());
            $this->assertTrue($tool->annotations()['readOnlyHint']);
            $this->assertFalse($tool->inputSchema()['additionalProperties']);
        }
    }

    public function testBlogToolsNeedBothTokenScopeAndManagerPermission(): void
    {
        $registry = new ToolRegistry([]);
        foreach ([BlogInfoTool::class, PostsSearchTool::class, PostGetTool::class] as $class) {
            $registry->add($this->tool($class));
        }
        $names = static fn(Principal $p): array => array_map(static fn(ToolInterface $t): string => $t->name(), $registry->listFor($p));

        $this->assertCount(3, $names(new Principal(1, 1, ['blog:read'], ['blog'])));
        $this->assertSame([], $names(new Principal(1, 1, ['blog:read'], ['products'])));
        $this->assertSame([], $names(new Principal(1, 1, ['catalog:read'], ['products', 'blog'])));
    }
}
