<?php

namespace Okay\Modules\Sviat\McpServer\Helpers;

use Okay\Core\Config;
use Okay\Core\EntityFactory;
use Okay\Core\Languages;
use Okay\Core\Modules\Extender\ExtenderFacade;
use Okay\Core\Request;
use Okay\Entities\AuthorsEntity;
use Okay\Entities\BlogCategoriesEntity;
use Okay\Entities\BlogEntity;
use Okay\Entities\ProductsEntity;
use Okay\Entities\VariantsEntity;

class McpBlogReader
{
    use RunsInLanguage;

    private const int LIST_LIMIT = McpCatalogReader::LIST_LIMIT;
    private const int CHILD_ROWS_LIMIT = 10000;

    public function __construct(
        private EntityFactory $entityFactory,
        private Languages $languages,
        private Config $config,
        private ?string $rootUrl = null,
    ) {}

    /**
     * @param array{text?: string, category_id?: int, visible?: bool, page?: int, limit?: int} $filter
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function posts(array $filter, ?int $langId): array
    {
        $criteria = [];
        if (isset($filter['text'])) {
            $criteria['keyword'] = $filter['text'];
        }
        if (isset($filter['category_id'])) {
            $criteria['category_id'] = $filter['category_id'];
        }
        if (isset($filter['visible'])) {
            $criteria['visible'] = $filter['visible'] ? 1 : 0;
        }
        $window = ['page' => $filter['page'] ?? 1, 'limit' => $filter['limit'] ?? 20];

        $result = $this->inLanguage($langId, function () use ($criteria, $window): array {
            /** @var BlogEntity $posts */
            $posts = $this->entityFactory->get(BlogEntity::class);
            $items = [];
            foreach ((array) $posts->cols(['id', 'name', 'url', 'visible', 'main_category_id', 'author_id', 'date', 'updated_date'])->find($criteria + $window) as $post) {
                $items[] = [
                    'id' => (int) $post->id,
                    'name' => (string) $post->name,
                    'url' => (string) $post->url,
                    'visible' => (bool) $post->visible,
                    'main_category_id' => $post->main_category_id === null ? null : (int) $post->main_category_id,
                    'author_id' => $post->author_id === null ? null : (int) $post->author_id,
                    'date' => $post->date === null ? null : (string) $post->date,
                    'updated_date' => $post->updated_date === null ? null : (string) $post->updated_date,
                ];
            }
            $total = (int) $this->entityFactory->get(BlogEntity::class)->count($criteria);

            return ['items' => $items, 'total' => $total];
        });

        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /** @return array<string, mixed>|null */
    public function post(int|string $idOrUrl, ?int $langId): ?array
    {
        $card = $this->inLanguage($langId, function () use ($idOrUrl): ?array {
            /** @var BlogEntity $posts */
            $posts = $this->entityFactory->get(BlogEntity::class);
            $post = $posts->get($idOrUrl);
            if (empty($post)) {
                return null;
            }

            return $this->card($post);
        });

        return ExtenderFacade::execute(__METHOD__, $card, func_get_args());
    }

    /** @return list<array{id: int, parent_id: int, name: string, url: string, visible: bool}> */
    public function blogCategories(?int $langId): array
    {
        $categories = $this->inLanguage($langId, function (): array {
            /** @var BlogCategoriesEntity $entity */
            $entity = $this->entityFactory->get(BlogCategoriesEntity::class);
            $entity->initCategories();

            $rows = [];
            foreach ((array) $entity->find() as $category) {
                $rows[] = [
                    'id' => (int) $category->id,
                    'parent_id' => (int) $category->parent_id,
                    'name' => (string) $category->name,
                    'url' => (string) $category->url,
                    'visible' => (bool) $category->visible,
                ];
            }

            return $rows;
        });

        return ExtenderFacade::execute(__METHOD__, $categories, func_get_args());
    }

    /** @return list<array{id: int, name: string}> */
    public function authors(?int $langId): array
    {
        $authors = $this->inLanguage($langId, function (): array {
            /** @var AuthorsEntity $entity */
            $entity = $this->entityFactory->get(AuthorsEntity::class);
            $rows = [];
            foreach ((array) $entity->find(['limit' => self::LIST_LIMIT]) as $author) {
                $rows[] = ['id' => (int) $author->id, 'name' => (string) $author->name];
            }

            return $rows;
        });

        return ExtenderFacade::execute(__METHOD__, $authors, func_get_args());
    }

    /**
     * @param list<int> $ids
     * @return list<int>
     */
    public function existingProductIds(array $ids): array
    {
        $existing = [];
        if ($ids !== []) {
            /** @var ProductsEntity $products */
            $products = $this->entityFactory->get(ProductsEntity::class);
            // Із однією колонкою find() повертає самі значення, а не об'єкти.
            foreach ((array) $products->cols(['id'])->find(['id' => $ids, 'limit' => count($ids)]) as $id) {
                $existing[] = (int) $id;
            }
        }

        return ExtenderFacade::execute(__METHOD__, $existing, func_get_args());
    }

    /** @return array<string, mixed> */
    private function card(object $post): array
    {
        $postId = (int) $post->id;

        return [
            'id' => $postId,
            'name' => (string) $post->name,
            'url' => (string) $post->url,
            'visible' => (bool) $post->visible,
            'annotation' => (string) $post->annotation,
            'description' => (string) $post->description,
            'meta_title' => (string) $post->meta_title,
            'meta_keywords' => (string) $post->meta_keywords,
            'meta_description' => (string) $post->meta_description,
            'category_ids' => $this->postCategoryIds($post),
            'author_id' => $post->author_id === null ? null : (int) $post->author_id,
            'date' => $post->date === null ? null : (string) $post->date,
            'updated_date' => $post->updated_date === null ? null : (string) $post->updated_date,
            'read_time' => (int) $post->read_time,
            'show_table_content' => (bool) $post->show_table_content,
            'image_url' => $this->imageUrl((string) $post->image),
            'related_products' => $this->relatedProducts($postId),
        ];
    }

    /**
     * Головна категорія першою, решта за позицією.
     *
     * @return list<int>
     */
    private function postCategoryIds(object $post): array
    {
        /** @var BlogCategoriesEntity $categories */
        $categories = $this->entityFactory->get(BlogCategoriesEntity::class);
        $ids = array_map(
            static fn(object $link): int => (int) $link->category_id,
            (array) $categories->getPostCategories([(int) $post->id]),
        );

        $main = $post->main_category_id === null ? null : (int) $post->main_category_id;
        if ($main !== null && in_array($main, $ids, true)) {
            array_unshift($ids, $main);
        }

        return array_values(array_unique($ids));
    }

    private function imageUrl(string $filename): ?string
    {
        if ($filename === '') {
            return null;
        }
        if (preg_match('~^https?://~i', $filename) === 1) {
            return $filename;
        }

        return rtrim($this->rootUrl ?? Request::getRootUrl(), '/') . '/' . trim((string) $this->config->get('original_blog_dir'), '/') . '/' . rawurlencode($filename);
    }

    /** @return list<array{id: int, name: string, sku: string|null, visible: bool}> */
    private function relatedProducts(int $postId): array
    {
        /** @var BlogEntity $posts */
        $posts = $this->entityFactory->get(BlogEntity::class);
        $ids = array_map(
            static fn(object $link): int => (int) $link->related_id,
            (array) $posts->getRelatedProducts(['post_id' => $postId]),
        );
        if ($ids === []) {
            return [];
        }

        /** @var ProductsEntity $products */
        $products = $this->entityFactory->get(ProductsEntity::class);
        $byId = [];
        foreach ((array) $products->cols(['id', 'name', 'visible'])->find(['id' => $ids, 'limit' => count($ids)]) as $product) {
            $byId[(int) $product->id] = $product;
        }

        /** @var VariantsEntity $variants */
        $variants = $this->entityFactory->get(VariantsEntity::class);
        $skuOf = [];
        foreach ((array) $variants->find(['product_id' => $ids, 'limit' => self::CHILD_ROWS_LIMIT]) as $variant) {
            $skuOf[(int) $variant->product_id] ??= (string) $variant->sku;
        }

        $related = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $related[] = [
                    'id' => $id,
                    'name' => (string) $byId[$id]->name,
                    'sku' => $skuOf[$id] ?? null,
                    'visible' => (bool) $byId[$id]->visible,
                ];
            }
        }

        return $related;
    }

    private function resetLanguageCaches(): void
    {
        $this->entityFactory->get(BlogCategoriesEntity::class)->initCategories();
    }
}
