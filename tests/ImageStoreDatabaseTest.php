<?php

namespace Modules\Sviat\McpServer;

use Aura\Sql\ExtendedPdo;
use Okay\Core\Config;
use Okay\Core\EntityFactory;
use Okay\Core\ServiceLocator;
use Okay\Core\Translit;
use Okay\Entities\BlogEntity;
use Okay\Entities\BrandsEntity;
use Okay\Entities\CategoriesEntity;
use Okay\Entities\ImagesEntity;
use Okay\Entities\ProductsEntity;
use Okay\Modules\Sviat\McpServer\Helpers\McpImageStore;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ImagePayload;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\WriteRejected;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\ImageUrlValidator;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** store() і discardPrevious() з реальними сутностями в тимчасовому корені; база в транзакції, що відкочується. */
class ImageStoreDatabaseTest extends TestCase
{
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private ExtendedPdo $pdo;
    private EntityFactory $entities;
    private Config $config;
    private bool $inTransaction = false;
    private string $root = '';
    private int $post;

    protected function setUp(): void
    {
        try {
            $locator = ServiceLocator::getInstance();
            $this->pdo = $locator->getService(ExtendedPdo::class);
            $prefix = (string) $locator->getService(Config::class)->get('db_prefix');
            $this->pdo->query("SELECT 1 FROM {$prefix}blog LIMIT 1");
        } catch (\PDOException $e) {
            $this->markTestSkipped('немає бази: ' . $e->getMessage());
        }
        $this->pdo->beginTransaction();
        $this->inTransaction = true;

        $this->config = $locator->getService(Config::class);
        $this->entities = $locator->getService(EntityFactory::class);

        $this->root = sys_get_temp_dir() . '/mcp-image-store-' . bin2hex(random_bytes(6)) . '/';
        foreach (['original_blog_dir', 'resized_blog_dir', 'original_categories_dir', 'resized_categories_dir', 'original_brands_dir', 'resized_brands_dir', 'original_images_dir', 'resized_images_dir'] as $key) {
            mkdir($this->root . $this->config->get($key), 0777, true);
        }

        $this->post = (int) $this->entities->get(BlogEntity::class)->add(['name' => 'Mcpimg post', 'url' => 'mcpimg-post', 'visible' => 0, 'image' => 'old.png']);
        $this->put('original_blog_dir', 'old.png');
        $this->put('resized_blog_dir', 'old.100x100.png');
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
        if ($this->root !== '' && is_dir($this->root)) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->root);
        }
    }

    private function put(string $dirKey, string $name): void
    {
        file_put_contents($this->root . $this->config->get($dirKey) . $name, 'x');
    }

    private function path(string $dirKey, string $name): string
    {
        return $this->root . $this->config->get($dirKey) . $name;
    }

    private function store(?string $root = null): McpImageStore
    {
        return new McpImageStore(
            $this->config,
            $this->entities,
            new Translit(),
            new ImageUrlValidator(static fn(string $host): ?array => null),
            new NullLogger(),
            static fn(string $url, string $ip): array => throw new \LogicException('no network in this test'),
            $root ?? $this->root,
        );
    }

    private function png(string $baseName = 'photo'): ImagePayload
    {
        return new ImagePayload(base64_decode(self::PNG), 'png', $baseName);
    }

    private function postImage(): string
    {
        return (string) $this->entities->get(BlogEntity::class)->get($this->post)->image;
    }

    public function testStoresPostImageAndKeepsTheOldOneUntilDiscarded(): void
    {
        $this->put('resized_blog_dir', 'old.100x100.png.webp');
        $this->put('resized_blog_dir', 'older.100x100.png');
        $store = $this->store();

        $stored = $store->store('post', $this->post, $this->png());

        $this->assertSame('photo.png', $stored->name);
        $this->assertSame('old.png', $stored->previous);
        $this->assertSame(base64_decode(self::PNG), file_get_contents($this->path('original_blog_dir', 'photo.png')));
        $this->assertSame('photo.png', $this->postImage());
        $this->assertFileExists($this->path('original_blog_dir', 'old.png'));
        $this->assertFileExists($this->path('resized_blog_dir', 'old.100x100.png'));

        $store->discardPrevious('post', $stored->previous);

        $this->assertFileDoesNotExist($this->path('original_blog_dir', 'old.png'));
        $this->assertFileDoesNotExist($this->path('resized_blog_dir', 'old.100x100.png'));
        $this->assertFileDoesNotExist($this->path('resized_blog_dir', 'old.100x100.png.webp'));
        $this->assertFileExists($this->path('resized_blog_dir', 'older.100x100.png'));
        $this->assertFileExists($this->path('original_blog_dir', 'photo.png'));
    }

    public function testDiscardKeepsANameAnotherRowStillUses(): void
    {
        $this->entities->get(BlogEntity::class)->add(['name' => 'Mcpimg other', 'url' => 'mcpimg-other', 'visible' => 0, 'image' => 'old.png']);
        $store = $this->store();

        $stored = $store->store('post', $this->post, $this->png());
        $store->discardPrevious('post', $stored->previous);

        $this->assertFileExists($this->path('original_blog_dir', 'old.png'));
        $this->assertFileExists($this->path('resized_blog_dir', 'old.100x100.png'));
    }

    public function testDiscardIgnoresNamesWithAPath(): void
    {
        $this->entities->get(BlogEntity::class)->update($this->post, ['image' => '']);
        mkdir($this->root . 'files/originals/x');
        file_put_contents($this->root . 'files/originals/x/keep.png', 'x');

        $this->store()->discardPrevious('post', '../x/keep.png');
        $this->store()->discardPrevious('post', '..');

        $this->assertFileExists($this->root . 'files/originals/x/keep.png');
    }

    public function testSecondImageWithTheSameNameGetsASuffix(): void
    {
        $this->put('original_blog_dir', 'photo.png');

        $name = $this->store()->store('post', $this->post, $this->png())->name;

        $this->assertSame('photo_1.png', $name);
        $this->assertSame('x', file_get_contents($this->path('original_blog_dir', 'photo.png')));
        $this->assertSame('photo_1.png', $this->postImage());

        $this->assertSame('photo_2.png', $this->store()->store('post', $this->post, $this->png())->name);
        $this->assertFileExists($this->path('original_blog_dir', 'photo_1.png'));
    }

    public function testNameOfTheCurrentImageIsNotReusedWhenItsFileIsMissing(): void
    {
        $this->entities->get(BlogEntity::class)->update($this->post, ['image' => 'photo.png']);

        $name = $this->store()->store('post', $this->post, $this->png())->name;

        $this->assertSame('photo_1.png', $name);
        $this->assertFileExists($this->path('original_blog_dir', 'photo_1.png'));
        $this->assertSame('photo_1.png', $this->postImage());
    }

    public function testEmptyBaseNameFallsBackToEntityAndId(): void
    {
        $name = $this->store()->store('post', $this->post, $this->png(''))->name;

        $this->assertSame('post-' . $this->post . '.png', $name);
    }

    public function testWriteFailureLeavesFieldAndOldFileAlone(): void
    {
        $missingRoot = $this->root . 'missing/';

        try {
            $this->store($missingRoot)->store('post', $this->post, $this->png());
            $this->fail('expected WriteRejected');
        } catch (WriteRejected $e) {
            $this->assertStringContainsString('could not save', $e->getMessage());
        }

        $this->assertSame('old.png', $this->postImage());
        $this->assertFileExists($this->path('original_blog_dir', 'old.png'));
        $this->assertDirectoryDoesNotExist($missingRoot);
        $this->assertFileDoesNotExist($this->path('original_blog_dir', 'photo.png'));
    }

    public function testMissingEntityWritesNothing(): void
    {
        try {
            $this->store()->store('post', 2_000_000_000, $this->png());
            $this->fail('expected WriteRejected');
        } catch (WriteRejected) {
        }

        $this->assertFileDoesNotExist($this->path('original_blog_dir', 'photo.png'));
    }

    public function testUnknownEntityIsRefused(): void
    {
        $this->expectException(WriteRejected::class);

        $this->store()->store('product', $this->post, $this->png());
    }

    public function testCategoryAndBrandUseTheirOwnDirectories(): void
    {
        $category = (int) $this->entities->get(CategoriesEntity::class)->add(['name' => 'Mcpimg category', 'url' => 'mcpimg-category', 'parent_id' => 0, 'visible' => 0]);
        $brand = (int) $this->entities->get(BrandsEntity::class)->add(['name' => 'Mcpimg brand', 'url' => 'mcpimg-brand', 'visible' => 0]);

        $this->assertSame('cat.png', $this->store()->store('category', $category, $this->png('cat'))->name);
        $this->assertSame('brand.png', $this->store()->store('brand', $brand, $this->png('brand'))->name);

        $this->assertFileExists($this->path('original_categories_dir', 'cat.png'));
        $this->assertFileExists($this->path('original_brands_dir', 'brand.png'));
        $this->assertSame('cat.png', $this->entities->get(CategoriesEntity::class)->get($category)->image);
        $this->assertSame('brand.png', $this->entities->get(BrandsEntity::class)->get($brand)->image);
    }

    /** @return array{int, int} product id and its image row id with filename old.png */
    private function productWithImage(string $url = 'mcpimg-product'): array
    {
        $product = (int) $this->entities->get(ProductsEntity::class)->add(['name' => 'Mcpimg product', 'url' => $url, 'visible' => 0]);
        $row = (int) $this->entities->get(ImagesEntity::class)->add(['product_id' => $product, 'filename' => 'old.png', 'position' => 3]);

        return [$product, $row];
    }

    public function testProductImageStoreKeepsRowAndReplacesFilename(): void
    {
        [$product, $row] = $this->productWithImage();
        $this->put('original_images_dir', 'old.png');
        $this->put('resized_images_dir', 'old.600x600.png');
        $this->put('resized_images_dir', 'old.600x600.png.webp');
        $store = $this->store();

        $stored = $store->store('product_image', $row, $this->png());

        $image = $this->entities->get(ImagesEntity::class)->get($row);
        $this->assertSame(['photo.png', 'old.png'], [$stored->name, $stored->previous]);
        $this->assertSame(['photo.png', $product, 3], [(string) $image->filename, (int) $image->product_id, (int) $image->position]);
        $this->assertSame('photo.png', $store->currentImage('product_image', $row));
        $this->assertFileExists($this->path('original_images_dir', 'photo.png'));

        $store->discardPrevious('product_image', $stored->previous);

        $this->assertFileDoesNotExist($this->path('original_images_dir', 'old.png'));
        $this->assertFileDoesNotExist($this->path('resized_images_dir', 'old.600x600.png'));
        $this->assertFileDoesNotExist($this->path('resized_images_dir', 'old.600x600.png.webp'));
    }

    public function testProductImageDiscardKeepsFileUsedByAnotherProduct(): void
    {
        [, $row] = $this->productWithImage();
        $this->productWithImage('mcpimg-product-copy');
        $this->put('original_images_dir', 'old.png');
        $this->put('resized_images_dir', 'old.600x600.png');
        $store = $this->store();

        $store->discardPrevious('product_image', $store->store('product_image', $row, $this->png())->previous);

        $this->assertFileExists($this->path('original_images_dir', 'old.png'));
        $this->assertFileExists($this->path('resized_images_dir', 'old.600x600.png'));
    }

    public function testProductImageEmptyBaseNameUsesProductId(): void
    {
        [$product, $row] = $this->productWithImage();

        $this->assertSame('product-' . $product . '.png', $this->store()->store('product_image', $row, $this->png(''))->name);
    }

    public function testProductImageSkipsANameAnotherRowStillPointsAt(): void
    {
        [, $row] = $this->productWithImage();
        [$other] = $this->productWithImage('mcpimg-product-dangling');
        $this->entities->get(ImagesEntity::class)->add(['product_id' => $other, 'filename' => 'photo.png', 'position' => 1]);

        $this->assertSame('photo_1.png', $this->store()->store('product_image', $row, $this->png())->name);
    }
}
