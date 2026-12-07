<?php

namespace Okay\Modules\Sviat\McpServer\Helpers;

use Okay\Admin\Helpers\BackendBlogCategoriesHelper;
use Okay\Admin\Helpers\BackendBlogHelper;
use Okay\Admin\Helpers\BackendValidateHelper;
use Okay\Core\Entity\UrlUniqueValidator;
use Okay\Core\EntityFactory;
use Okay\Core\Languages;
use Okay\Core\Modules\Extender\ExtenderFacade;
use Okay\Core\Settings;
use Okay\Entities\AuthorsEntity;
use Okay\Entities\BlogCategoriesEntity;
use Okay\Entities\BlogEntity;
use Okay\Entities\ProductsEntity;
use Okay\Entities\RouterCacheEntity;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ImagePayload;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ItemResult;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\PostInput;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\StoredImage;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\WriteRejected;

/**
 * Пише статті й категорії блогу тим самим шляхом, що й адмінка (PostAdmin), щоб екстендери
 * модулів спрацьовували так само. Лок, транзакцію й перехоплення помилок дає McpCatalogWriter::atomic().
 */
class McpBlogWriter
{
    use RunsInLanguage;

    private const array POST_TEXT_FIELDS = [
        'name' => 'name',
        'annotation' => 'annotation',
        'description' => 'description',
        'metaTitle' => 'meta_title',
        'metaKeywords' => 'meta_keywords',
        'metaDescription' => 'meta_description',
    ];

    public function __construct(
        EntityFactory $entityFactory,
        Languages $languages,
        private Settings $settings,
        private UrlUniqueValidator $urlUniqueValidator,
        private BackendValidateHelper $validateHelper,
        private BackendBlogHelper $blogHelper,
        private BackendBlogCategoriesHelper $categoriesHelper,
        private McpCatalogReader $catalogReader,
        private McpAuditHelper $audit,
        private McpCatalogWriter $catalogWriter,
        private McpImageStore $imageStore,
    ) {
        $this->entityFactory = $entityFactory;
        $this->languages = $languages;
    }

    /**
     * Без id створює статтю (прихованою), з id зливає вхід у наявну: змінюється лише передане.
     * Списки категорій і рекомендованих товарів, якщо передані, замінюються цілком.
     * Картинку ($image уже завантажено й перевірено) записує McpImageStore у тій самій транзакції.
     */
    public function upsertPost(int $index, PostInput $in, bool $dryRun, ?ImagePayload $image = null): ItemResult
    {
        $write = fn(?\Closure $storeImage): ItemResult => $this->catalogWriter->atomic($index, function () use ($index, $in, $dryRun, $image, $storeImage): ItemResult {
            try {
                $langId = $this->catalogReader->languageId($in->lang);
            } catch (\InvalidArgumentException $e) {
                throw new WriteRejected(['lang: ' . $e->getMessage()], $in->postId);
            }

            $this->recheckReferences($in);

            return $this->inLanguage($langId, fn(): ItemResult => $in->postId === null
                ? $this->createPost($index, $in, $dryRun, $image, $storeImage)
                : $this->updatePost($index, $in, $dryRun, $image, $storeImage));
        }, !$dryRun);
        $result = $image === null ? $write(null) : $this->imageStore->attach('post', $image, $write);

        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /** Категорія створюється прихованою; дубль — та сама назва в того самого батька. */
    public function createCategory(string $name, ?int $parentId, ?int $langId, bool $dryRun): ItemResult
    {
        $result = $this->catalogWriter->atomic(0, fn(): ItemResult => $this->inLanguage(
            $langId,
            fn(): ItemResult => $this->createCategoryItem(trim($name), (int) $parentId, $dryRun),
        ), !$dryRun);
        $this->entityFactory->get(BlogCategoriesEntity::class)->initCategories();

        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    public function setPostVisibility(int $id, bool $visible, bool $dryRun): ItemResult
    {
        $result = $this->catalogWriter->atomic(0, fn(): ItemResult => $this->setVisibilityItem($id, $visible, $dryRun), !$dryRun);

        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /** Перевірка у PostInput йшла до лока: тут те саме на свіжих даних. */
    private function recheckReferences(PostInput $in): void
    {
        $this->entityFactory->get(BlogCategoriesEntity::class)->initCategories();
        if ($in->authorId !== null && empty($this->entityFactory->get(AuthorsEntity::class)->get($in->authorId))) {
            throw new WriteRejected(['author_id: unknown author id ' . $in->authorId], $in->postId);
        }
        if ($in->relatedProductIds !== null && $in->relatedProductIds !== []) {
            $ids = $in->relatedProductIds;
            $existing = array_map(intval(...), (array) $this->entityFactory->get(ProductsEntity::class)->cols(['id'])->find(['id' => $ids, 'limit' => count($ids)]));
            $missing = array_values(array_diff($ids, $existing));
            if ($missing !== []) {
                throw new WriteRejected(['related_product_ids: unknown product id(s) ' . implode(', ', $missing) . '; nothing was changed'], $in->postId);
            }
        }
    }

    /** @param (\Closure(int): StoredImage)|null $storeImage given together with $image */
    private function createPost(int $index, PostInput $in, bool $dryRun, ?ImagePayload $image, ?\Closure $storeImage): ItemResult
    {
        if ($in->name === null || $in->name === '') {
            throw new WriteRejected(['name: required to create a post']);
        }

        $url = $in->url ?? $this->catalogWriter->uniqueUrl($in->name, fn(string $url): bool => $this->postUrlTaken($url));
        $fields = [
            'name' => $in->name,
            'url' => $url,
            'visible' => 0,
            'date' => $in->date ?? date('Y-m-d H:i:s'),
        ];
        foreach (self::POST_TEXT_FIELDS as $property => $column) {
            if ($column !== 'name') {
                $fields[$column] = $in->{$property} ?? '';
            }
        }
        foreach ([
            'author_id' => $in->authorId,
            'read_time' => $in->readTime,
            'show_table_content' => (int) ($in->showTableContent ?? true),
            'updated_date' => $in->updatedDate,
        ] as $column => $value) {
            if ($value !== null) {
                $fields[$column] = $value;
            }
        }
        $this->validatePost(null, $fields['name'], $fields['url']);

        $categories = $in->categoryIds === null ? null : $this->categoryObjects($in->categoryIds);
        $after = $fields + ['categories' => $in->categoryIds ?? [], 'related_product_ids' => $in->relatedProductIds ?? []];
        $changes = $this->audit->diff([], $after);
        if ($dryRun) {
            return new ItemResult($index, ItemResult::DRY_RUN, null, [], $changes + ($image?->auditChanges(null) ?? []));
        }

        $prepared = $this->blogHelper->prepareAdd((object) $fields);
        // Публікація — окреме право (blog:publish), тож екстендер не може зробити статтю видимою.
        $prepared->visible = 0;
        $postId = (int) $this->blogHelper->add($prepared);
        if ($postId <= 0) {
            throw new WriteRejected(['post: the shop did not create the post']);
        }
        $this->entityFactory->get(RouterCacheEntity::class)->deleteByUrl(RouterCacheEntity::TYPE_POST, $url);

        $this->writeRelations($postId, $categories, $in->relatedProductIds);
        $changes += $this->storeImage($postId, $image, $storeImage, $fields);
        $this->verify($postId, $fields, $in->categoryIds, $in->relatedProductIds, $postId);

        return new ItemResult($index, ItemResult::CREATED, $postId, [], $changes);
    }

    /** @param (\Closure(int): StoredImage)|null $storeImage given together with $image */
    private function updatePost(int $index, PostInput $in, bool $dryRun, ?ImagePayload $image, ?\Closure $storeImage): ItemResult
    {
        $postId = (int) $in->postId;
        $post = $this->entityFactory->get(BlogEntity::class)->get($postId);
        if (empty($post)) {
            throw new WriteRejected(['id: post ' . $postId . ' not found'], $postId);
        }

        $before = [];
        $after = [];
        $fields = [];
        $wanted = [
            'name' => $in->name, 'url' => $in->url, 'annotation' => $in->annotation, 'description' => $in->description,
            'meta_title' => $in->metaTitle, 'meta_keywords' => $in->metaKeywords, 'meta_description' => $in->metaDescription,
            'author_id' => $in->authorId, 'read_time' => $in->readTime,
            'show_table_content' => $in->showTableContent === null ? null : (int) $in->showTableContent,
            'date' => $in->date, 'updated_date' => $in->updatedDate,
        ];
        foreach ($wanted as $column => $value) {
            if ($value !== null && (string) $post->{$column} !== (string) $value) {
                $fields[$column] = $value;
                $before[$column] = $post->{$column};
                $after[$column] = $value;
            }
        }

        $currentCategories = $this->postCategoryIds($postId);
        $categoriesChanged = false;
        if ($in->categoryIds !== null) {
            $currentMain = $post->main_category_id === null ? null : (int) $post->main_category_id;
            $categoriesChanged = $in->categoryIds !== $currentCategories || $in->categoryIds[0] !== $currentMain;
            if ($categoriesChanged) {
                $before['categories'] = $currentCategories;
                $after['categories'] = $in->categoryIds;
            }
        }
        $currentRelated = $this->relatedIds($postId);
        $relatedChanged = $in->relatedProductIds !== null && $in->relatedProductIds !== $currentRelated;
        if ($relatedChanged) {
            $before['related_product_ids'] = $currentRelated;
            $after['related_product_ids'] = $in->relatedProductIds;
        }

        if ($fields === [] && !$categoriesChanged && !$relatedChanged && $image === null) {
            return new ItemResult($index, ItemResult::UNCHANGED, $postId, [], []);
        }

        $this->validatePost($postId, (string) ($fields['name'] ?? $post->name), (string) ($fields['url'] ?? $post->url), $postId);
        $categories = $categoriesChanged ? $this->categoryObjects((array) $in->categoryIds) : null;
        $changes = $this->audit->diff($before, $after);
        if ($dryRun) {
            return new ItemResult($index, ItemResult::DRY_RUN, $postId, [], $changes + ($image?->auditChanges(null) ?? []));
        }

        if ($fields !== []) {
            $prepared = $this->blogHelper->prepareUpdate((object) (['id' => $postId] + $fields));
            unset($prepared->visible);
            $this->blogHelper->update($postId, $prepared);
            $this->entityFactory->get(RouterCacheEntity::class)->deleteByUrl(RouterCacheEntity::TYPE_POST, [(string) $post->url, (string) ($fields['url'] ?? $post->url)]);
        }
        $this->writeRelations($postId, $categories, $relatedChanged ? $in->relatedProductIds : null);
        $changes += $this->storeImage($postId, $image, $storeImage, $fields);
        $this->verify($postId, $fields + ['visible' => (int) $post->visible], $categoriesChanged ? $in->categoryIds : null, $relatedChanged ? $in->relatedProductIds : null, $postId);

        return new ItemResult($index, ItemResult::UPDATED, $postId, [], $changes);
    }

    /**
     * Пише картинку після рядка статті й додає її ім'я в $fields, щоб verify() перечитав і його.
     *
     * @param (\Closure(int): StoredImage)|null $storeImage
     * @param array<string, mixed> $fields
     * @return array<string, mixed> зміни для аудиту
     */
    private function storeImage(int $postId, ?ImagePayload $image, ?\Closure $storeImage, array &$fields): array
    {
        if ($image === null) {
            return [];
        }
        if ($storeImage === null) {
            throw new \LogicException('image without a store callback');
        }
        $stored = $storeImage($postId);
        $fields['image'] = $stored->name;

        return $image->auditChanges($stored->name);
    }

    /**
     * @param list<object>|null $categories
     * @param list<int>|null $relatedIds
     */
    private function writeRelations(int $postId, ?array $categories, ?array $relatedIds): void
    {
        $post = (object) ['id' => $postId];
        if ($categories !== null) {
            $prepared = $this->blogHelper->prepareUpdatePostCategories($post, $categories);
            $this->blogHelper->updatePostCategories($post, $prepared);
        }
        if ($relatedIds !== null) {
            $links = array_map(static fn(int $id): object => (object) ['post_id' => $postId, 'related_id' => $id], $relatedIds);
            $prepared = $this->blogHelper->prepareUpdateRelatedProducts($post, $links);
            $this->blogHelper->updateRelatedProducts($post, $prepared);
        }
    }

    /**
     * Перечитує записане: хелпери й екстендери ядра можуть тихо щось не зберегти.
     *
     * @param array<string, mixed> $fields
     * @param list<int>|null $categoryIds
     * @param list<int>|null $relatedIds
     */
    private function verify(int $postId, array $fields, ?array $categoryIds, ?array $relatedIds, ?int $entityId): void
    {
        $saved = $this->entityFactory->get(BlogEntity::class)->get($postId);
        $problems = [];
        if (empty($saved)) {
            $problems[] = 'post';
        } else {
            foreach ($fields as $column => $value) {
                if ((string) $saved->{$column} !== (string) $value) {
                    $problems[] = $column;
                }
            }
            if ($categoryIds !== null && ($this->postCategoryIds($postId) !== $categoryIds || (int) $saved->main_category_id !== $categoryIds[0])) {
                $problems[] = 'category_ids';
            }
        }
        if ($relatedIds !== null && $this->relatedIds($postId) !== $relatedIds) {
            $problems[] = 'related_product_ids';
        }
        if ($problems !== []) {
            throw new WriteRejected(['write did not persist (' . implode(', ', array_unique($problems)) . '); nothing was saved, see the shop log'], $entityId);
        }
    }

    private function validatePost(?int $postId, string $name, string $url, ?int $entityId = null): void
    {
        $error = (string) $this->validateHelper->getBlogValidateError((object) ['id' => $postId, 'name' => $name, 'url' => $url]);
        if ($error === '') {
            return;
        }
        $hint = match ($error) {
            'url_exists', 'global_url_exists' => 'the post url is already used by another page',
            'url_wrong' => 'the post url must not start or end with "-"',
            default => 'the shop rejected the post',
        };

        throw new WriteRejected(['post: ' . $hint . ' (' . $error . ')'], $entityId);
    }

    private function postUrlTaken(string $url): bool
    {
        return !empty($this->entityFactory->get(BlogEntity::class)->get($url))
            || ($this->settings->get('global_unique_url') && !$this->urlUniqueValidator->validateGlobal($url, BlogEntity::class, null));
    }

    /** @return list<int> у порядку позицій */
    private function postCategoryIds(int $postId): array
    {
        return array_map(
            static fn(object $link): int => (int) $link->category_id,
            (array) $this->entityFactory->get(BlogCategoriesEntity::class)->getPostCategories([$postId]),
        );
    }

    /** @return list<int> у порядку показу */
    private function relatedIds(int $postId): array
    {
        return array_map(
            static fn(object $link): int => (int) $link->related_id,
            (array) $this->entityFactory->get(BlogEntity::class)->getRelatedProducts(['post_id' => $postId]),
        );
    }

    /**
     * @param list<int> $ids
     * @return list<object> категорії в заданому порядку
     */
    private function categoryObjects(array $ids): array
    {
        $found = [];
        foreach ((array) $this->entityFactory->get(BlogCategoriesEntity::class)->find(['id' => $ids]) as $category) {
            $found[(int) $category->id] = $category;
        }
        $missing = array_diff($ids, array_keys($found));
        if ($missing !== []) {
            throw new WriteRejected(['category_ids: unknown blog category id(s) ' . implode(', ', $missing)]);
        }

        return array_map(static fn(int $id): object => $found[$id], $ids);
    }

    private function createCategoryItem(string $name, int $parentId, bool $dryRun): ItemResult
    {
        /** @var BlogCategoriesEntity $categories */
        $categories = $this->entityFactory->get(BlogCategoriesEntity::class);
        $categories->initCategories();
        if ($parentId !== 0 && empty($categories->get($parentId))) {
            throw new WriteRejected(['parent_id: blog category ' . $parentId . ' not found']);
        }

        foreach ((array) $categories->find() as $sibling) {
            if ((int) $sibling->parent_id === $parentId && mb_strtolower((string) $sibling->name) === mb_strtolower($name)) {
                throw new WriteRejected([sprintf('blog category "%s" already exists under this parent (id %d)', $name, $sibling->id)], (int) $sibling->id);
            }
        }

        $url = $this->catalogWriter->uniqueUrl($name, fn(string $url): bool => !empty($categories->get($url))
            || ($this->settings->get('global_unique_url') && !$this->urlUniqueValidator->validateGlobal($url, BlogCategoriesEntity::class, null)));
        $category = (object) ['id' => null, 'name' => $name, 'url' => $url, 'parent_id' => $parentId, 'visible' => 0];

        $error = (string) $this->validateHelper->getBlogCategoryValidateError($category);
        if ($error !== '') {
            throw new WriteRejected(['blog category: the shop rejected the category (' . $error . ')']);
        }
        $changes = $this->audit->diff([], ['name' => $name, 'url' => $url, 'parent_id' => $parentId, 'visible' => 0]);
        if ($dryRun) {
            return new ItemResult(0, ItemResult::DRY_RUN, null, [], $changes);
        }

        unset($category->id);
        $prepared = $this->categoriesHelper->prepareAdd($category);
        $prepared->visible = 0;
        $id = (int) $this->categoriesHelper->add($prepared);
        $categories->initCategories();
        $created = $id > 0 ? $categories->get($id) : null;
        if (empty($created) || (int) $created->visible !== 0 || (int) $created->parent_id !== $parentId || (string) $created->name !== $name) {
            throw new WriteRejected(['blog category: write did not persist; nothing was saved, see the shop log']);
        }

        return new ItemResult(0, ItemResult::CREATED, $id, [], $changes);
    }

    private function setVisibilityItem(int $id, bool $visible, bool $dryRun): ItemResult
    {
        $current = $this->entityFactory->get(BlogEntity::class)->get($id);
        if (empty($current)) {
            throw new WriteRejected(['post ' . $id . ' not found'], $id);
        }
        $wanted = $visible ? 1 : 0;
        if ((int) $current->visible === $wanted) {
            return new ItemResult(0, ItemResult::UNCHANGED, $id, [], []);
        }
        $changes = $this->audit->diff(['visible' => (int) $current->visible], ['visible' => $wanted]);
        if ($dryRun) {
            return new ItemResult(0, ItemResult::DRY_RUN, $id, [], $changes);
        }

        if ($visible) {
            $this->blogHelper->enable([$id]);
        } else {
            $this->blogHelper->disable([$id]);
        }
        if ((int) ($this->entityFactory->get(BlogEntity::class)->get($id)->visible ?? -1) !== $wanted) {
            throw new WriteRejected(['visible: write did not persist; nothing was saved, see the shop log'], $id);
        }

        return new ItemResult(0, ItemResult::UPDATED, $id, [], $changes);
    }

    private function resetLanguageCaches(): void
    {
        $this->entityFactory->get(BlogCategoriesEntity::class)->initCategories();
    }
}
