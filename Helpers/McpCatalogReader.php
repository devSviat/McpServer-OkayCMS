<?php

namespace Okay\Modules\Sviat\McpServer\Helpers;

use Okay\Core\Config;
use Okay\Core\EntityFactory;
use Okay\Core\Languages;
use Okay\Core\Modules\Extender\ExtenderFacade;
use Okay\Core\Request;
use Okay\Entities\BrandsEntity;
use Okay\Entities\CategoriesEntity;
use Okay\Entities\CurrenciesEntity;
use Okay\Entities\FeaturesEntity;
use Okay\Entities\FeaturesValuesEntity;
use Okay\Entities\ImagesEntity;
use Okay\Entities\LanguagesEntity;
use Okay\Entities\ProductsEntity;
use Okay\Entities\VariantsEntity;

class McpCatalogReader
{
    use RunsInLanguage;

    public const int LIST_LIMIT = 1000;
    private const int CHILD_ROWS_LIMIT = 10000;
    private const array SEARCH_COLUMNS = ['id', 'name', 'url', 'visible', 'brand_id', 'main_category_id'];

    public function __construct(
        private EntityFactory $entityFactory,
        private Languages $languages,
        private Config $config,
        private ?string $rootUrl = null,
    ) {}

    /** Невідомий код мови — InvalidArgumentException зі списком доступних. */
    public function languageId(?string $code): ?int
    {
        if ($code === null) {
            return ExtenderFacade::execute(__METHOD__, null, func_get_args());
        }

        $known = [];
        foreach ($this->languages->getAllLanguages() as $language) {
            $label = (string) $language->label;
            if (strcasecmp($label, $code) === 0) {
                return ExtenderFacade::execute(__METHOD__, (int) $language->id, func_get_args());
            }
            $known[] = $label;
        }

        throw new \InvalidArgumentException('Unknown lang "' . $code . '"; available: ' . implode(', ', $known));
    }

    /**
     * @param array{text?: string, category_id?: int, brand_id?: int, visible?: bool} $filter
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function search(array $filter, int $page, int $limit, ?int $langId): array
    {
        $criteria = [];
        if (isset($filter['text'])) {
            $criteria['keyword'] = $filter['text'];
        }
        if (isset($filter['category_id'])) {
            $criteria['category_id'] = $filter['category_id'];
        }
        if (isset($filter['brand_id'])) {
            $criteria['brand_id'] = $filter['brand_id'];
        }
        if (isset($filter['visible'])) {
            $criteria['visible'] = $filter['visible'] ? 1 : 0;
        }

        $result = $this->inLanguage($langId, function () use ($criteria, $page, $limit): array {
            /** @var ProductsEntity $products */
            $products = $this->entityFactory->get(ProductsEntity::class);
            // Лише колонки відповіді: ядро робить SELECT DISTINCT через тимчасову таблицю, і тексти
            // товару в ній сповільнюють сторінку (8 тис. товарів: ~120 мс проти ~90 мс).
            $found = array_values((array) $products->cols(self::SEARCH_COLUMNS)->find($criteria + ['page' => $page, 'limit' => $limit]));
            $total = (int) $this->entityFactory->get(ProductsEntity::class)->count($criteria);

            $variants = $this->variantsByProduct(array_map(static fn(object $p): int => (int) $p->id, $found));
            $items = [];
            foreach ($found as $product) {
                $items[] = [
                    'id' => (int) $product->id,
                    'name' => (string) $product->name,
                    'url' => (string) $product->url,
                    'visible' => (bool) $product->visible,
                    'brand_id' => $product->brand_id === null ? null : (int) $product->brand_id,
                    'main_category_id' => $product->main_category_id === null ? null : (int) $product->main_category_id,
                    'variants' => $variants[(int) $product->id] ?? [],
                ];
            }

            return ['items' => $items, 'total' => $total];
        });

        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /** @return array<string, mixed>|null */
    public function product(?int $id, ?string $url, ?string $sku, ?int $langId): ?array
    {
        $card = $this->inLanguage($langId, function () use ($id, $url, $sku): ?array {
            $productId = $id;
            if ($productId === null && $sku !== null) {
                /** @var VariantsEntity $variants */
                $variants = $this->entityFactory->get(VariantsEntity::class);
                $variant = $variants->findOne(['sku' => $sku]);
                if (!is_object($variant)) {
                    return null;
                }
                $productId = (int) $variant->product_id;
            }

            /** @var ProductsEntity $products */
            $products = $this->entityFactory->get(ProductsEntity::class);
            $product = $productId !== null ? $products->get($productId) : ($url !== null ? $products->get($url) : null);
            if (empty($product)) {
                return null;
            }

            return $this->card($product);
        });

        return ExtenderFacade::execute(__METHOD__, $card, func_get_args());
    }

    /**
     * Наявні товари, на які вказує елемент запису: за id або за sku варіантів (без регістру).
     *
     * @param list<string> $skus
     * @return list<int>
     */
    public function locateProductIds(?int $productId, array $skus): array
    {
        $ids = [];
        if ($productId !== null) {
            /** @var ProductsEntity $products */
            $products = $this->entityFactory->get(ProductsEntity::class);
            if (!empty($products->get($productId))) {
                $ids[] = $productId;
            }
        }
        if ($skus !== []) {
            $wanted = array_map(mb_strtolower(...), $skus);
            /** @var VariantsEntity $variants */
            $variants = $this->entityFactory->get(VariantsEntity::class);
            foreach ((array) $variants->find(['sku' => $skus, 'limit' => self::CHILD_ROWS_LIMIT]) as $variant) {
                if (in_array(mb_strtolower((string) $variant->sku), $wanted, true)) {
                    $ids[] = (int) $variant->product_id;
                }
            }
        }
        $ids = array_values(array_unique($ids));

        return ExtenderFacade::execute(__METHOD__, $ids, func_get_args());
    }

    /** @return list<array<string, mixed>> */
    public function categoriesTree(?int $langId): array
    {
        $tree = $this->inLanguage($langId, function (): array {
            /** @var CategoriesEntity $categories */
            $categories = $this->entityFactory->get(CategoriesEntity::class);
            $categories->initCategories();

            $childrenOf = [];
            foreach ((array) $categories->find() as $category) {
                $childrenOf[(int) $category->parent_id][] = $category;
            }

            return $this->branch($childrenOf, 0);
        });

        return ExtenderFacade::execute(__METHOD__, $tree, func_get_args());
    }

    public const array TEXT_FIELDS = ['name', 'name_h1', 'annotation', 'description', 'meta_title', 'meta_keywords', 'meta_description'];

    /**
     * Texts and meta of one category or brand in the given language (main when null).
     *
     * @param string $entity category|brand
     * @return array<string, mixed>|null null when the row does not exist
     */
    public function catalogTexts(string $entity, int $id, ?int $langId): ?array
    {
        $class = match ($entity) {
            'category' => CategoriesEntity::class,
            'brand' => BrandsEntity::class,
            default => throw new \InvalidArgumentException('entity must be category or brand'),
        };
        $texts = $this->inLanguage($langId, function () use ($class, $entity, $id): ?array {
            $entities = $this->entityFactory->get($class);
            // CategoriesEntity::get() reads a per-request tree built in whatever language came first.
            if ($entities instanceof CategoriesEntity) {
                $entities->initCategories();
            }
            $row = $entities->get($id);
            if (empty($row)) {
                return null;
            }
            $texts = ['entity' => $entity, 'id' => (int) $row->id];
            foreach (self::TEXT_FIELDS as $field) {
                $texts[$field] = (string) ($row->{$field} ?? '');
            }

            return $texts + ['url' => (string) $row->url, 'visible' => (bool) $row->visible];
        });

        return ExtenderFacade::execute(__METHOD__, $texts, func_get_args());
    }

    /** @return list<array<string, mixed>> */
    public function brands(?int $langId): array
    {
        $brands = $this->inLanguage($langId, function (): array {
            /** @var BrandsEntity $entity */
            $entity = $this->entityFactory->get(BrandsEntity::class);
            $rows = [];
            foreach ((array) $entity->find(['limit' => self::LIST_LIMIT]) as $brand) {
                $rows[] = [
                    'id' => (int) $brand->id,
                    'name' => (string) $brand->name,
                    'url' => (string) $brand->url,
                    'visible' => (bool) $brand->visible,
                ];
            }

            return $rows;
        });

        return ExtenderFacade::execute(__METHOD__, $brands, func_get_args());
    }

    /** @return list<array<string, mixed>> */
    public function features(?int $categoryId, ?int $langId): array
    {
        $features = $this->inLanguage($langId, function () use ($categoryId): array {
            /** @var FeaturesEntity $entity */
            $entity = $this->entityFactory->get(FeaturesEntity::class);
            $criteria = ['limit' => self::LIST_LIMIT];
            if ($categoryId !== null) {
                $criteria['category_id'] = $categoryId;
            }

            $rows = [];
            foreach ((array) $entity->find($criteria) as $feature) {
                $rows[] = [
                    'id' => (int) $feature->id,
                    'name' => (string) $feature->name,
                    'url' => (string) $feature->url,
                    'visible' => (bool) $feature->visible,
                    'in_filter' => (bool) $feature->in_filter,
                ];
            }

            return $rows;
        });

        return ExtenderFacade::execute(__METHOD__, $features, func_get_args());
    }

    /** @return array<string, mixed> */
    public function shopInfo(): array
    {
        /** @var LanguagesEntity $languagesEntity */
        $languagesEntity = $this->entityFactory->get(LanguagesEntity::class);
        $mainLanguageId = (int) ($this->languages->getMainLanguage()->id ?? 0);
        $languages = [];
        foreach ((array) $languagesEntity->find(['limit' => self::LIST_LIMIT]) as $language) {
            $languages[] = [
                'id' => (int) $language->id,
                'code' => (string) $language->label,
                'name' => (string) ($language->name ?? ''),
                'is_main' => (int) $language->id === $mainLanguageId,
            ];
        }

        /** @var CurrenciesEntity $currenciesEntity */
        $currenciesEntity = $this->entityFactory->get(CurrenciesEntity::class);
        $currencies = [];
        foreach (array_values((array) $currenciesEntity->find(['limit' => self::LIST_LIMIT])) as $index => $currency) {
            $from = (float) $currency->rate_from;
            $currencies[] = [
                'id' => (int) $currency->id,
                'code' => (string) $currency->code,
                'sign' => (string) ($currency->sign ?? ''),
                'rate' => $from > 0 ? round((float) $currency->rate_to / $from, 6) : null,
                'is_main' => $index === 0,
                'enabled' => (bool) $currency->enabled,
            ];
        }

        $info = [
            'base_url' => $this->rootUrl ?? Request::getRootUrl(),
            'languages' => $languages,
            'currencies' => $currencies,
        ];

        return ExtenderFacade::execute(__METHOD__, $info, func_get_args());
    }

    /** @return array<string, mixed> */
    private function card(object $product): array
    {
        $productId = (int) $product->id;

        $brand = null;
        if (!empty($product->brand_id)) {
            /** @var BrandsEntity $brands */
            $brands = $this->entityFactory->get(BrandsEntity::class);
            $found = $brands->get((int) $product->brand_id);
            if (!empty($found)) {
                $brand = ['id' => (int) $found->id, 'name' => (string) $found->name];
            }
        }

        return [
            'id' => $productId,
            'name' => (string) $product->name,
            'url' => (string) $product->url,
            'visible' => (bool) $product->visible,
            'brand' => $brand,
            'main_category_id' => $product->main_category_id === null ? null : (int) $product->main_category_id,
            'categories' => $this->productCategories($productId),
            'variants' => $this->variantsByProduct([$productId])[$productId] ?? [],
            'images' => $this->productImages($productId),
            'features' => $this->productFeatures($productId),
            'annotation' => (string) $product->annotation,
            'description' => (string) $product->description,
            'meta_title' => (string) $product->meta_title,
            'meta_keywords' => (string) $product->meta_keywords,
            'meta_description' => (string) $product->meta_description,
        ];
    }

    /** @return list<array{id: int, name: string}> */
    private function productCategories(int $productId): array
    {
        /** @var CategoriesEntity $categories */
        $categories = $this->entityFactory->get(CategoriesEntity::class);
        $all = (array) $categories->find();

        $result = [];
        foreach ((array) $categories->getProductCategories([$productId]) as $link) {
            $category = $all[(int) $link->category_id] ?? null;
            if ($category !== null) {
                $result[] = ['id' => (int) $category->id, 'name' => (string) $category->name];
            }
        }

        return $result;
    }

    /**
     * stock: null означає необмежений залишок; VariantsEntity підміняє його max_order_amount,
     * тож істину читаємо з прапора infinity.
     *
     * @param list<int> $productIds
     * @return array<int, list<array<string, mixed>>>
     */
    private function variantsByProduct(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        /** @var VariantsEntity $variants */
        $variants = $this->entityFactory->get(VariantsEntity::class);
        $byProduct = [];
        foreach ((array) $variants->find(['product_id' => $productIds, 'limit' => self::CHILD_ROWS_LIMIT]) as $variant) {
            $byProduct[(int) $variant->product_id][] = [
                'id' => (int) $variant->id,
                'sku' => (string) $variant->sku,
                'name' => (string) $variant->name,
                'price' => (float) $variant->price,
                'compare_price' => $variant->compare_price === null ? null : (float) $variant->compare_price,
                'stock' => (int) $variant->infinity === 1 ? null : (int) $variant->stock,
                'currency_id' => $variant->currency_id === null ? null : (int) $variant->currency_id,
            ];
        }

        return $byProduct;
    }

    /** @return list<string> */
    private function productImages(int $productId): array
    {
        /** @var ImagesEntity $images */
        $images = $this->entityFactory->get(ImagesEntity::class);
        $base = rtrim($this->rootUrl ?? Request::getRootUrl(), '/') . '/' . trim((string) $this->config->get('original_images_dir'), '/') . '/';

        $urls = [];
        foreach ((array) $images->find(['product_id' => $productId, 'limit' => self::CHILD_ROWS_LIMIT]) as $image) {
            $filename = (string) $image->filename;
            $urls[] = preg_match('~^https?://~i', $filename) === 1 ? $filename : $base . rawurlencode($filename);
        }

        return $urls;
    }

    /** @return list<array{feature_id: int, feature_name: string, value_id: int, value: string}> */
    private function productFeatures(int $productId): array
    {
        /** @var FeaturesValuesEntity $values */
        $values = $this->entityFactory->get(FeaturesValuesEntity::class);
        $rows = array_values((array) $values->find(['product_id' => $productId, 'limit' => self::CHILD_ROWS_LIMIT]));
        if ($rows === []) {
            return [];
        }

        /** @var FeaturesEntity $features */
        $features = $this->entityFactory->get(FeaturesEntity::class);
        $names = [];
        foreach ((array) $features->find(['id' => array_values(array_unique(array_map(static fn(object $v): int => (int) $v->feature_id, $rows))), 'limit' => self::CHILD_ROWS_LIMIT]) as $feature) {
            $names[(int) $feature->id] = (string) $feature->name;
        }

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'feature_id' => (int) $row->feature_id,
                'feature_name' => $names[(int) $row->feature_id] ?? '',
                'value_id' => (int) $row->id,
                'value' => (string) $row->value,
            ];
        }

        return $result;
    }

    /**
     * @param array<int, list<object>> $childrenOf
     * @return list<array<string, mixed>>
     */
    private function branch(array $childrenOf, int $parentId): array
    {
        $nodes = [];
        foreach ($childrenOf[$parentId] ?? [] as $category) {
            $nodes[] = [
                'id' => (int) $category->id,
                'name' => (string) $category->name,
                'parent_id' => (int) $category->parent_id,
                'visible' => (bool) $category->visible,
                'children' => $this->branch($childrenOf, (int) $category->id),
            ];
        }

        return $nodes;
    }

    private function resetLanguageCaches(): void
    {
        $this->entityFactory->get(CategoriesEntity::class)->initCategories();
    }
}
