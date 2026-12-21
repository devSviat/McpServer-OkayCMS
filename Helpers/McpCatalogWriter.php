<?php

namespace Okay\Modules\Sviat\McpServer\Helpers;

use Aura\Sql\ExtendedPdo;
use Okay\Admin\Helpers\BackendBrandsHelper;
use Okay\Admin\Helpers\BackendCategoriesHelper;
use Okay\Admin\Helpers\BackendFeaturesHelper;
use Okay\Admin\Helpers\BackendProductsHelper;
use Okay\Admin\Helpers\BackendValidateHelper;
use Okay\Admin\Helpers\BackendVariantsHelper;
use Okay\Core\Entity\UrlUniqueValidator;
use Okay\Core\EntityFactory;
use Okay\Core\Languages;
use Okay\Core\Modules\Extender\ExtenderFacade;
use Okay\Core\Settings;
use Okay\Core\Translit;
use Okay\Entities\BrandsEntity;
use Okay\Entities\CategoriesEntity;
use Okay\Entities\CurrenciesEntity;
use Okay\Entities\FeaturesEntity;
use Okay\Entities\FeaturesValuesEntity;
use Okay\Entities\ImagesEntity;
use Okay\Entities\ProductsEntity;
use Okay\Entities\RouterCacheEntity;
use Okay\Entities\VariantsEntity;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ItemResult;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ProductInput;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\VariantInput;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\WriteRejected;
use Okay\Modules\Sviat\McpServer\Entities\McpImageSourcesEntity;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\ImageUrlValidator;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\TextField;
use Psr\Log\LoggerInterface;

/**
 * Пише в каталог лише злиттям. Хелпери адмінки замінюють набори цілком (форма пересилає все),
 * тож у них іде повний набір: наявний з бази плюс вхідний. Нічого, чого нема у вході, не зникає.
 */
class McpCatalogWriter
{
    private const int ROWS_LIMIT = 10000;
    private const int URL_MAX = 200;
    private const string SAVEPOINT = 'sviat_mcp_item';
    private const string INTERNAL_ERROR = 'internal error while writing; nothing was saved';
    private const string LOCK_SUFFIX = '.sviat_mcp_write';
    private const int LOCK_TIMEOUT_SECONDS = 10;

    /**
     * Бренди для пошуку за назвою, за мовою: без цього кожен елемент пачки читав усі бренди.
     * Живе один запит (один виклик інструмента); createBrandItem читає свіжий список і скидає кеш.
     *
     * @var array<int, list<object>>
     */
    private array $brandsByLanguage = [];

    /** Вхідне поле => колонка товару. */
    private const array PRODUCT_TEXT_FIELDS = [
        'name' => 'name',
        'annotation' => 'annotation',
        'description' => 'description',
        'metaTitle' => 'meta_title',
        'metaKeywords' => 'meta_keywords',
        'metaDescription' => 'meta_description',
    ];

    public function __construct(
        private EntityFactory $entityFactory,
        private Languages $languages,
        private ExtendedPdo $pdo,
        private Settings $settings,
        private UrlUniqueValidator $urlUniqueValidator,
        private McpCatalogReader $reader,
        private McpAuditHelper $audit,
        private BackendValidateHelper $validateHelper,
        private BackendProductsHelper $productsHelper,
        private BackendVariantsHelper $variantsHelper,
        private BackendFeaturesHelper $featuresHelper,
        private BackendBrandsHelper $brandsHelper,
        private BackendCategoriesHelper $categoriesHelper,
        private LoggerInterface $logger,
        private int $lockTimeoutSeconds = self::LOCK_TIMEOUT_SECONDS,
    ) {}

    /**
     * Створює товар (прихованим) або зливає вхід у знайдений. Товар шукається лише за
     * product_id або sku варіантів. Елемент пишеться в одній транзакції: помилка — нічого.
     *
     * @param bool $canLinkFeatures менеджер має право features: характеристику, не прив'язану
     *                              до основної категорії товару, можна прив'язати
     */
    public function upsert(int $index, ProductInput $in, bool $dryRun, bool $canLinkFeatures = false): ItemResult
    {
        $result = $this->guarded($index, function () use ($index, $in, $dryRun, $canLinkFeatures): ItemResult {
            try {
                $langId = $this->reader->languageId($in->lang);
            } catch (\InvalidArgumentException $e) {
                throw new WriteRejected(['lang: ' . $e->getMessage()]);
            }

            return $this->inLanguage($langId, fn(): ItemResult => $this->atomically(
                fn(): ItemResult => $this->upsertItem($index, $in, $dryRun, $canLinkFeatures),
                !$dryRun,
            ));
        });

        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /** Бренд створюється прихованим; така сама назва (без регістру) — помилка з id наявного. */
    public function createBrand(string $name, ?int $langId, bool $dryRun): ItemResult
    {
        $result = $this->guarded(0, fn(): ItemResult => $this->inLanguage($this->knownLanguage($langId), fn(): ItemResult => $this->atomically(
            fn(): ItemResult => $this->createBrandItem(trim($name), $dryRun),
            !$dryRun,
        )));

        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /**
     * Категорія створюється прихованою; дубль — та сама назва в того самого батька.
     * $copyParentFeatures прив'язує до неї характеристики батька, як очікує адмінка.
     */
    public function createCategory(string $name, ?int $parentId, ?int $langId, bool $dryRun, bool $copyParentFeatures = false): ItemResult
    {
        $result = $this->guarded(0, fn(): ItemResult => $this->inLanguage($this->knownLanguage($langId), fn(): ItemResult => $this->atomically(
            fn(): ItemResult => $this->createCategoryItem(trim($name), (int) $parentId, $dryRun, $copyParentFeatures),
            !$dryRun,
        )));
        $this->entityFactory->get(CategoriesEntity::class)->initCategories();

        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /**
     * Характеристика створюється поза фільтром каталогу (in_filter = 0). Та сама назва без
     * регістру в мові виклику — наявна характеристика (unchanged або лише нові прив'язки).
     *
     * @param list<int> $categoryIds прив'язуються лише додаванням
     */
    public function createFeature(string $name, array $categoryIds, ?int $langId, bool $dryRun): ItemResult
    {
        $result = $this->guarded(0, fn(): ItemResult => $this->inLanguage($this->knownLanguage($langId), fn(): ItemResult => $this->atomically(
            fn(): ItemResult => $this->createFeatureItem(trim($name), $categoryIds, $dryRun),
            !$dryRun,
        )));

        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /**
     * Пише текстові поля одного запису в рядок неосновної мови. Основна мова — спільна назва,
     * її зміна перейменувала б сутність для всіх, тому тут відмова.
     *
     * @param string $entity category|brand|feature|feature_value
     * @param array<string, string> $fields уже очищені поля lang-таблиці
     */
    public function translate(string $entity, int $id, int $langId, array $fields, bool $dryRun): ItemResult
    {
        $result = $this->guarded(0, function () use ($entity, $id, $langId, $fields, $dryRun): ItemResult {
            $this->knownLanguage($langId);
            if ($langId === (int) ($this->languages->getMainLanguage()->id ?? 0)) {
                throw new WriteRejected(['lang: this is the main language of the shop; its texts are the shared names; for categories and brands use okay_catalog_texts_update, features are renamed in the admin'], $id);
            }

            return $this->inLanguage($langId, fn(): ItemResult => $this->atomically(
                fn(): ItemResult => $this->translateItem($entity, $id, $fields, $dryRun),
                !$dryRun,
            ));
        });

        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /**
     * Texts and meta of a category or brand in any language, the main one included. Same path as
     * translate(): admin helpers, then a read-back of every field.
     *
     * @param string $entity category|brand
     * @param int|null $langId null means the main language
     * @param array<string, string> $fields already cleaned lang-table fields
     */
    public function updateTexts(string $entity, int $id, ?int $langId, array $fields, bool $dryRun): ItemResult
    {
        $result = $this->guarded(0, function () use ($entity, $id, $langId, $fields, $dryRun): ItemResult {
            if (!in_array($entity, ['category', 'brand'], true)) {
                throw new WriteRejected(['entity: must be category or brand'], $id);
            }
            $mainId = (int) ($this->languages->getMainLanguage()->id ?? 0);
            $langId ??= $mainId;
            $this->knownLanguage($langId);

            $result = $this->inLanguage($langId, fn(): ItemResult => $this->atomically(
                fn(): ItemResult => $this->translateItem($entity, $id, $fields, $dryRun),
                !$dryRun,
            ));
            // A feed may take product_type in its own language, so a rename in any language can reach a feed.
            if ($entity === 'category' && isset($result->changes['name'])
                && in_array($result->status, [ItemResult::UPDATED, ItemResult::DRY_RUN], true)) {
                $result = new ItemResult($result->index, $result->status, $result->productId, $result->errors, $result->changes + [
                    'warning' => 'the category name is part of product_type in product feeds (Google Merchant) of this language for every product of this category; '
                        . 'feed rules and ad campaigns that match on product_type will see the new name',
                ]);
            }

            return $result;
        });

        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /** @param string $entityType product|category|brand */
    public function setVisibility(string $entityType, int $id, bool $visible, bool $dryRun): ItemResult
    {
        $result = $this->guarded(0, fn(): ItemResult => $this->atomically(
            fn(): ItemResult => $this->setVisibilityItem($entityType, $id, $visible, $dryRun),
            !$dryRun,
        ));

        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /**
     * Ціна, стара ціна й залишок одного варіанта. sku шукається без регістру й мусить
     * вказувати рівно на один варіант. stock = null — необмежений залишок.
     */
    public function updateVariant(?int $variantId, ?string $sku, ?float $price, ?float $comparePrice, bool $stockProvided, ?int $stock, bool $dryRun): ItemResult
    {
        $result = $this->guarded(0, fn(): ItemResult => $this->atomically(
            fn(): ItemResult => $this->updateVariantItem($variantId, $sku, $price, $comparePrice, $stockProvided, $stock, $dryRun),
            !$dryRun,
        ));

        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /**
     * Додає URL картинок у кінець галереї товару рядками ImagesEntity, як CSV-імпорт ядра;
     * файл ядро завантажить при першому ресайзі. Хука ядра на цьому шляху нема — він тут.
     *
     * @param list<string> $urls
     * @return list<int> id доданих картинок
     */
    public function appendImages(int $productId, array $urls): array
    {
        /** @var ImagesEntity $images */
        $images = $this->entityFactory->get(ImagesEntity::class);
        $position = 0;
        foreach ((array) $images->find(['product_id' => $productId, 'limit' => self::ROWS_LIMIT]) as $image) {
            $position = max($position, (int) $image->position);
        }

        /** @var McpImageSourcesEntity $sources */
        $sources = $this->entityFactory->get(McpImageSourcesEntity::class);
        $ids = [];
        foreach ($urls as $url) {
            $id = $this->entityFactory->get(ImagesEntity::class)->add(['product_id' => $productId, 'filename' => $url, 'position' => ++$position]);
            if ($id) {
                $ids[] = (int) $id;
                $sources->add(['image_id' => (int) $id, 'product_id' => $productId, 'url' => ImageUrlValidator::normalize($url)]);
            }
        }

        return ExtenderFacade::execute(__METHOD__, $ids, func_get_args());
    }

    /**
     * Для письма поза каталогом (блог): той самий лок, транзакція й перехоплення помилок елемента,
     * щоб будь-які записи модуля не перетиналися.
     *
     * @param callable(): ItemResult $work
     */
    public function atomic(int $index, callable $work, bool $commit): ItemResult
    {
        $result = $this->guarded($index, fn(): ItemResult => $this->atomically($work, $commit));

        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /** @param callable(): ItemResult $work */
    private function guarded(int $index, callable $work): ItemResult
    {
        try {
            return $work();
        } catch (WriteRejected $e) {
            return new ItemResult($index, ItemResult::ERROR, $e->entityId, $e->errors, []);
        } catch (\Throwable $e) {
            $this->logger->error('McpServer catalog write failed: ' . $e::class . ': ' . $e->getMessage());
            return new ItemResult($index, ItemResult::ERROR, null, [self::INTERNAL_ERROR], []);
        }
    }

    /**
     * Елемент пишеться цілком або ніяк. Усередині чужої транзакції (тести, виклик з іншого
     * коду) — через SAVEPOINT, щоб не зафіксувати й не відкотити чужу роботу.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function atomically(callable $work, bool $commit): mixed
    {
        $this->lock();
        try {
            return $this->inTransaction($work, $commit);
        } finally {
            $this->unlock();
        }
    }

    /**
     * Хелпери ядра видаляють за останніми зафіксованими даними, а злиття читає знімок
     * REPEATABLE READ: два паралельні записи загубили б зміни одне одного, а два створення
     * з тим самим новим sku дали б два товари. Тому запис і читання перед ним — під одним
     * іменованим локом бази; береться до транзакції, щоб знімок почався вже під локом.
     */
    private function lock(): void
    {
        $acquired = $this->pdo->fetchValue('SELECT GET_LOCK(CONCAT(DATABASE(), :suffix), :timeout)', [
            'suffix' => self::LOCK_SUFFIX,
            'timeout' => $this->lockTimeoutSeconds,
        ]);
        if ((string) $acquired !== '1') {
            throw new WriteRejected(['catalog is busy, retry']);
        }
    }

    /**
     * Викликається з finally: виняток звідси підмінив би справжню помилку елемента або
     * перетворив би вже зафіксований запис на «нічого не збережено». Лок, який не вдалося
     * зняти, база знімає сама, коли закривається з'єднання.
     */
    private function unlock(): void
    {
        try {
            $this->pdo->fetchValue('SELECT RELEASE_LOCK(CONCAT(DATABASE(), :suffix))', ['suffix' => self::LOCK_SUFFIX]);
        } catch (\Throwable $e) {
            $this->logger->error('McpServer catalog lock release failed: ' . $e::class . ': ' . $e->getMessage());
        }
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function inTransaction(callable $work, bool $commit): mixed
    {
        $nested = $this->pdo->inTransaction();
        if ($nested) {
            $this->pdo->exec('SAVEPOINT ' . self::SAVEPOINT);
        } else {
            $this->pdo->beginTransaction();
        }

        try {
            $result = $work();
        } catch (\Throwable $e) {
            $this->rollback($nested);
            throw $e;
        }

        if (!$commit) {
            $this->rollback($nested);
        } elseif ($nested) {
            $this->pdo->exec('RELEASE SAVEPOINT ' . self::SAVEPOINT);
        } else {
            $this->pdo->commit();
        }

        return $result;
    }

    private function rollback(bool $nested): void
    {
        if ($nested) {
            $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT);
            $this->pdo->exec('RELEASE SAVEPOINT ' . self::SAVEPOINT);
        } elseif ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    private function knownLanguage(?int $langId): ?int
    {
        if ($langId === null) {
            return null;
        }
        foreach ($this->languages->getAllLanguages() as $language) {
            if ((int) $language->id === $langId) {
                return $langId;
            }
        }

        // Languages::setLangId() мовчки підставив би основну мову.
        throw new WriteRejected(['lang: unknown language id ' . $langId]);
    }

    /**
     * Мова в core — глобальний стан (і сесія): ставимо на час запису й повертаємо назад.
     * Дерево категорій кешується в сутності разом із мовою, тож після повернення скидаємо кеш.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function inLanguage(?int $langId, callable $work): mixed
    {
        $previous = $this->languages->getLangId();
        if ($langId === null || $langId === $previous) {
            return $work();
        }
        if ($previous === null) {
            throw new WriteRejected(['lang: languages are not configured in this shop; omit "lang"']);
        }

        $previousSession = $_SESSION['lang_id'] ?? null;
        $this->languages->setLangId($langId);
        try {
            $this->entityFactory->get(CategoriesEntity::class)->initCategories();
            return $work();
        } finally {
            $this->languages->setLangId((int) $previous);
            if ($previousSession === null) {
                unset($_SESSION['lang_id']);
            } else {
                $_SESSION['lang_id'] = $previousSession;
            }
            $this->entityFactory->get(CategoriesEntity::class)->initCategories();
        }
    }

    private function upsertItem(int $index, ProductInput $in, bool $dryRun, bool $canLinkFeatures): ItemResult
    {
        $product = $this->locate($in);
        $refs = $this->resolveReferences($in, $product === null ? null : (int) $product->id);

        return $product === null
            ? $this->create($index, $in, $refs, $dryRun, $canLinkFeatures)
            : $this->update($index, $product, $in, $refs, $dryRun, $canLinkFeatures);
    }

    /** Знайдений товар або null (тоді створення). Неоднозначність — помилка, а не вибір. */
    private function locate(ProductInput $in): ?object
    {
        $wanted = [];
        foreach ($in->variants as $variant) {
            $wanted[mb_strtolower($variant->sku)] = $variant->sku;
        }

        $owners = [];
        if ($wanted !== []) {
            /** @var VariantsEntity $variants */
            $variants = $this->entityFactory->get(VariantsEntity::class);
            foreach ((array) $variants->find(['sku' => array_values($wanted), 'limit' => self::ROWS_LIMIT]) as $row) {
                $key = mb_strtolower((string) $row->sku);
                if (isset($wanted[$key])) {
                    $owners[$key][(int) $row->product_id] = true;
                }
            }
        }

        $errors = [];
        $found = [];
        foreach ($owners as $key => $productIds) {
            if (count($productIds) > 1) {
                $errors[] = sprintf('variants: sku "%s" belongs to several products (ids %s)', $wanted[$key], implode(', ', array_keys($productIds)));
            }
            foreach (array_keys($productIds) as $productId) {
                $found[$productId][] = $wanted[$key];
            }
        }
        if ($errors === [] && count($found) > 1) {
            $parts = [];
            foreach ($found as $productId => $skus) {
                $parts[] = 'product ' . $productId . ': ' . implode(', ', $skus);
            }
            $errors[] = 'variants: skus belong to different products (' . implode('; ', $parts) . ')';
        }
        if ($errors !== []) {
            throw new WriteRejected($errors, $in->productId);
        }

        $productId = $in->productId;
        if ($productId !== null && $found !== [] && array_key_first($found) !== $productId) {
            $foreign = array_key_first($found);
            throw new WriteRejected([sprintf('variants: sku "%s" belongs to product %d, not to product_id %d', $found[$foreign][0], $foreign, $productId)], $productId);
        }
        $productId ??= array_key_first($found);
        if ($productId === null) {
            return null;
        }

        $product = $this->product($productId);
        if ($product === null) {
            throw new WriteRejected(['product_id: product ' . $productId . ' not found'], $productId);
        }

        return $product;
    }

    /**
     * Усі посилання перевіряються до першого запису: бренд, категорії, характеристики, валюти.
     *
     * @return array{brand_id: ?int, categories: list<int>, main_category: ?int, features: array<int, string>, value_ids: array<int, ?int>}
     */
    private function resolveReferences(ProductInput $in, ?int $productId): array
    {
        $errors = [];

        $brandId = null;
        if ($in->brandId !== null) {
            /** @var BrandsEntity $brands */
            $brands = $this->entityFactory->get(BrandsEntity::class);
            if (empty($brands->get($in->brandId))) {
                $errors[] = 'brand: brand ' . $in->brandId . ' not found';
            } else {
                $brandId = $in->brandId;
            }
        } elseif ($in->brandName !== null) {
            $matches = $this->brandIdsByName($in->brandName);
            if (count($matches) === 1) {
                $brandId = $matches[0];
            } else {
                $errors[] = $matches === []
                    ? sprintf('brand: no brand named "%s"; create it with okay_brand_create', $in->brandName)
                    : sprintf('brand: several brands are named "%s" (ids %s); pass an id', $in->brandName, implode(', ', $matches));
            }
        }

        $categories = [];
        foreach ($in->categories as $i => $reference) {
            $id = $this->categoryId($reference, "categories[$i]", $errors);
            if ($id !== null && !in_array($id, $categories, true)) {
                $categories[] = $id;
            }
        }
        $mainCategory = $in->mainCategory === null ? null : $this->categoryId($in->mainCategory, 'main_category', $errors);

        $features = [];
        $knownFeatures = $this->existingFeatureIds(array_column($in->features, 'feature_id'));
        foreach ($in->features as $i => $feature) {
            if (!in_array($feature['feature_id'], $knownFeatures, true)) {
                $errors[] = "features[$i].feature_id: feature {$feature['feature_id']} not found";
                continue;
            }
            $value = trim($feature['value']);
            // Ядро перевіряє значення через empty(), тож «0» мовчки не записало б.
            if ($value === '0') {
                $errors[] = "features[$i].value: \"0\" is not accepted by the shop";
                continue;
            }
            // Порожній трансліт ядро зіставило б з будь-яким значенням без трансліту.
            if (Translit::translitAlpha(TextField::plain($value)) === '') {
                $errors[] = "features[$i].value: must contain letters or digits";
                continue;
            }
            $features[$feature['feature_id']] = $value;
        }

        /** @var CurrenciesEntity $currencies */
        $currencies = $this->entityFactory->get(CurrenciesEntity::class);
        foreach ($in->variants as $i => $variant) {
            if ($variant->currencyId === null) {
                continue;
            }
            $currency = $currencies->get($variant->currencyId);
            if (empty($currency)) {
                $errors[] = "variants[$i].currency_id: currency {$variant->currencyId} not found";
            } elseif (empty($currency->enabled)) {
                // Ціна у вимкненій валюті на вітрині не перераховується так, як очікує власник.
                $errors[] = "variants[$i].currency_id: currency {$variant->currencyId} is disabled";
            }
        }

        if ($errors !== []) {
            throw new WriteRejected($errors, $productId);
        }

        $valueIds = $this->existingValueIds($features);

        return ['brand_id' => $brandId, 'categories' => $categories, 'main_category' => $mainCategory, 'features' => $features, 'value_ids' => $valueIds];
    }

    /**
     * @param list<int> $featureIds
     * @return list<int>
     */
    public function existingFeatureIds(array $featureIds): array
    {
        $featureIds = array_values(array_unique($featureIds));
        if ($featureIds === []) {
            return ExtenderFacade::execute(__METHOD__, [], func_get_args());
        }
        /** @var FeaturesEntity $features */
        $features = $this->entityFactory->get(FeaturesEntity::class);

        $result = array_map(intval(...), array_values((array) $features->cols(['id'])->find(['id' => $featureIds, 'limit' => count($featureIds)])));
        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /**
     * Наявні значення характеристик з тим самим текстом (без регістру й крайніх пробілів):
     * спершу в мові запису, далі в основній. Ядро шукає лише за транслітом, тож значення з
     * ручним транслітом (напр. «fra») інакше дублювалось би. Кілька збігів — найстаріше.
     * Не кешується між елементами: значення, створене попереднім елементом, має знайтися.
     *
     * @param array<int, string> $features feature_id => текст
     * @return array<int, ?int>
     */
    public function existingValueIds(array $features): array
    {
        $found = $this->valueIdsByText($features);
        $missing = array_diff_key($features, array_filter($found, static fn(?int $id): bool => $id !== null));
        $current = $this->languages->getLangId();
        $main = (int) ($this->languages->getMainLanguage()->id ?? 0);
        if ($missing !== [] && $current !== null && $main > 0 && $current !== $main) {
            $found = array_filter($found, static fn(?int $id): bool => $id !== null)
                + $this->inLanguage($main, fn(): array => $this->valueIdsByText($missing));
        }

        $result = [];
        foreach (array_keys($features) as $featureId) {
            $result[$featureId] = $found[$featureId] ?? null;
        }

        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /**
     * @param array<int, string> $features
     * @return array<int, ?int>
     */
    private function valueIdsByText(array $features): array
    {
        if ($features === []) {
            return [];
        }
        $needles = array_map(TextField::matchKey(...), $features);
        /** @var FeaturesValuesEntity $values */
        $values = $this->entityFactory->get(FeaturesValuesEntity::class);
        $ids = [];
        // Колація бази без регістру звужує вибірку, точну пару характеристика + текст перевіряє PHP.
        foreach ((array) $values->find([
            'feature_id' => array_keys($features),
            'value' => self::quoteForms($features),
            'limit' => self::ROWS_LIMIT,
        ]) as $row) {
            $featureId = (int) $row->feature_id;
            if (isset($needles[$featureId]) && TextField::matchKey((string) $row->value) === $needles[$featureId]) {
                $ids[$featureId][] = (int) $row->id;
            }
        }

        $result = array_fill_keys(array_keys($features), null);
        foreach ($ids as $featureId => $found) {
            $result[$featureId] = min($found);
        }

        return $result;
    }

    /**
     * Картка товару в адмінці показує й пересилає лише характеристики основної категорії,
     * тож значення непривʼязаної характеристики перше ж збереження там стерло б. Прив'язуємо
     * так само, як ядро для нових характеристик (addFeatureCategory), лише з правом features.
     *
     * @param list<int> $featureIds
     * @return list<int> характеристики, які треба прив'язати до $categoryId
     */
    public function featuresToLink(array $featureIds, int $categoryId, bool $canLink, ?int $productId): array
    {
        $missing = [];
        if ($featureIds !== []) {
            /** @var FeaturesEntity $features */
            $features = $this->entityFactory->get(FeaturesEntity::class);
            $linked = array_map(intval(...), array_values((array) $features->cols(['id'])->find([
                'id' => $featureIds,
                'category_id' => $categoryId,
                'limit' => count($featureIds),
            ])));
            $missing = array_values(array_diff($featureIds, $linked));
        }
        if ($missing !== [] && !$canLink) {
            throw new WriteRejected(array_map(
                static fn(int $featureId): string => sprintf('features: feature %d is not linked to category %d (the main category of the product); linking it needs the manager permission "features"', $featureId, $categoryId),
                $missing,
            ), $productId);
        }

        $result = $missing;
        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /** @param list<int> $featureIds */
    public function linkFeatures(array $featureIds, int $categoryId, ?int $productId): void
    {
        /** @var FeaturesEntity $features */
        $features = $this->entityFactory->get(FeaturesEntity::class);
        foreach ($featureIds as $featureId) {
            $features->addFeatureCategory($featureId, $categoryId);
            if (!in_array($categoryId, array_map(intval(...), (array) $features->getFeatureCategories($featureId)), true)) {
                throw new WriteRejected(['write did not persist (categories_features[' . $featureId . ']); nothing was saved, see the shop log'], $productId);
            }
        }

        ExtenderFacade::execute(__METHOD__, null, func_get_args());
    }

    /** @param list<string> $errors */
    private function categoryId(int|string $reference, string $path, array &$errors): ?int
    {
        /** @var CategoriesEntity $categories */
        $categories = $this->entityFactory->get(CategoriesEntity::class);
        if (is_int($reference)) {
            if (empty($categories->get($reference))) {
                $errors[] = "$path: category $reference not found";
                return null;
            }
            return $reference;
        }

        $matches = $this->byName((array) $categories->find(), $reference);
        if (count($matches) === 1) {
            return $matches[0];
        }
        $errors[] = $matches === []
            ? sprintf('%s: no category named "%s"; create it with okay_category_create', $path, $reference)
            : sprintf('%s: several categories are named "%s" (ids %s); pass an id', $path, $reference, implode(', ', $matches));

        return null;
    }

    /**
     * Точна назва без урахування регістру — в поточній мові.
     *
     * @param iterable<object> $rows
     * @return list<int>
     */
    private function byName(iterable $rows, string $name): array
    {
        $needle = TextField::matchKey($name);
        $ids = [];
        foreach ($rows as $row) {
            if (TextField::matchKey((string) $row->name) === $needle) {
                $ids[] = (int) $row->id;
            }
        }

        return $ids;
    }

    /**
     * Колація бази порівнює без регістру, але `&quot;` і `"` для неї різні рядки: шукаємо обидві форми.
     *
     * @param array<array-key, string> $texts
     * @return list<string>
     */
    private static function quoteForms(array $texts): array
    {
        $forms = [];
        foreach ($texts as $text) {
            $plain = trim(TextField::plain($text));
            $forms[] = $plain;
            $forms[] = TextField::encodeQuotes($plain);
        }

        return array_values(array_unique($forms));
    }

    /**
     * Збіг із кешу перевіряється в базі (виклик іде під локом елемента): бренд могли
     * перейменувати чи видалити поза модулем. Непідтверджений збіг читає список заново.
     *
     * @return list<int>
     */
    private function brandIdsByName(string $name): array
    {
        $langId = (int) $this->languages->getLangId();
        $matches = $this->byName($this->brandsByLanguage[$langId] ??= $this->allBrands(), $name);
        if (count($matches) === 1) {
            $brand = $this->entityFactory->get(BrandsEntity::class)->get($matches[0]);
            if (!empty($brand) && $this->byName([$brand], $name) === $matches) {
                return $matches;
            }
        }
        $this->brandsByLanguage[$langId] = $this->allBrands();

        return $this->byName($this->brandsByLanguage[$langId], $name);
    }

    /** @return list<object> */
    private function allBrands(): array
    {
        /** @var BrandsEntity $brands */
        $brands = $this->entityFactory->get(BrandsEntity::class);
        $count = (int) $this->entityFactory->get(BrandsEntity::class)->count();

        return array_values((array) $brands->find(['limit' => max(1, $count)]));
    }

    /** @param array{brand_id: ?int, categories: list<int>, main_category: ?int, features: array<int, string>, value_ids: array<int, ?int>} $refs */
    private function create(int $index, ProductInput $in, array $refs, bool $dryRun, bool $canLinkFeatures): ItemResult
    {
        $errors = [];
        if ($in->name === null || $in->name === '') {
            $errors[] = 'name: required to create a product';
        }
        if ($in->variants === []) {
            $errors[] = 'variants: at least one variant with sku and price is required to create a product';
        }
        foreach ($in->variants as $i => $variant) {
            // Прихований товар із ціною 0 став би живим товаром за 0 у момент публікації.
            if ($variant->price === null || $variant->price <= 0) {
                $errors[] = "variants[$i].price: a new variant needs a price > 0";
            }
        }
        if ($refs['categories'] === [] && $refs['main_category'] === null) {
            $errors[] = 'categories: at least one category is required to create a product';
        }
        if ($errors !== []) {
            throw new WriteRejected($errors);
        }

        $categoryIds = $this->withMainFirst($refs['categories'], $refs['main_category'] ?? $refs['categories'][0]);
        $toLink = $this->featuresToLink(array_keys($refs['features']), $categoryIds[0], $canLinkFeatures, null);
        $fields = [
            'name' => (string) $in->name,
            'url' => $this->uniqueProductUrl((string) $in->name),
            'visible' => 0,
            'brand_id' => $refs['brand_id'],
        ];
        foreach (self::PRODUCT_TEXT_FIELDS as $property => $column) {
            if ($column !== 'name') {
                $fields[$column] = $in->{$property} ?? '';
            }
        }
        $this->validateProduct((object) ($fields + ['id' => null]), $categoryIds, null);

        $images = array_values(array_unique($in->imageUrls));
        $after = $fields + ['categories' => $categoryIds, 'main_category_id' => $categoryIds[0], 'images' => $images];
        foreach ($in->variants as $variant) {
            $after['variants[' . $variant->sku . ']'] = $this->newVariantFields($variant);
        }
        foreach ($refs['features'] as $featureId => $value) {
            $after['features[' . $featureId . ']'] = ['value' => $value, 'value_id' => $refs['value_ids'][$featureId] ?? null];
        }
        foreach ($toLink as $featureId) {
            $after['categories_features[' . $featureId . ']'] = $categoryIds[0];
        }
        $changes = $this->audit->diff([], $after);

        if ($dryRun) {
            return new ItemResult($index, ItemResult::DRY_RUN, null, [], $changes);
        }

        $product = (object) $fields;
        $prepared = $this->productsHelper->prepareAdd($product);
        // Публікація — окреме право (catalog:publish), тож екстендер не може зробити товар видимим.
        $prepared->visible = 0;
        $productId = (int) $this->productsHelper->add($prepared);
        if ($productId <= 0) {
            throw new WriteRejected(['product: the shop did not create the product']);
        }
        /** @var RouterCacheEntity $routerCache */
        $routerCache = $this->entityFactory->get(RouterCacheEntity::class);
        $routerCache->deleteByUrl(RouterCacheEntity::TYPE_PRODUCT, $fields['url']);

        $saved = $this->savedProduct($productId);
        $this->writeCategories($saved, $categoryIds);
        $newVariants = array_map(fn(VariantInput $v): object => (object) $this->newVariantFields($v), $in->variants);
        $this->writeVariants($saved, $newVariants);
        $this->appendImagesAndMain($productId, $images);
        $this->linkFeatures($toLink, $categoryIds[0], $productId);
        $this->writeFeatures($saved, [], $refs['features'], $refs['value_ids'], $categoryIds);

        $this->verifyCreated($productId, $fields, $categoryIds, $in, $images, $refs['features'], $refs['value_ids']);

        return new ItemResult($index, ItemResult::CREATED, $productId, [], $changes);
    }

    /** @param array{brand_id: ?int, categories: list<int>, main_category: ?int, features: array<int, string>, value_ids: array<int, ?int>} $refs */
    private function update(int $index, object $product, ProductInput $in, array $refs, bool $dryRun, bool $canLinkFeatures): ItemResult
    {
        $productId = (int) $product->id;
        $state = $this->state($productId);
        $before = [];
        $after = [];

        $productFields = [];
        foreach (self::PRODUCT_TEXT_FIELDS as $property => $column) {
            $value = $in->{$property};
            if ($value !== null && (string) $product->{$column} !== $value) {
                $productFields[$column] = $value;
                $before[$column] = (string) $product->{$column};
                $after[$column] = $value;
            }
        }
        if ($refs['brand_id'] !== null && (int) $product->brand_id !== $refs['brand_id']) {
            $productFields['brand_id'] = $refs['brand_id'];
            $before['brand_id'] = $product->brand_id === null ? null : (int) $product->brand_id;
            $after['brand_id'] = $refs['brand_id'];
        }

        $currentCategories = $state['categories'];
        $currentMain = (int) $product->main_category_id ?: null;
        $categoryIds = $currentCategories;
        foreach ($refs['categories'] as $id) {
            if (!in_array($id, $categoryIds, true)) {
                $categoryIds[] = $id;
            }
        }
        $main = $refs['main_category'] ?? $currentMain ?? ($categoryIds[0] ?? null);
        $categoriesChanged = $categoryIds !== $currentCategories || ($refs['main_category'] !== null && $refs['main_category'] !== $currentMain);
        if ($categoriesChanged) {
            $categoryIds = $this->withMainFirst($categoryIds, (int) $main);
            $before['categories'] = $currentCategories;
            $after['categories'] = $categoryIds;
            if ($main !== $currentMain) {
                $before['main_category_id'] = $currentMain;
                $after['main_category_id'] = $main;
            }
        }

        [$variantList, $variantsChanged] = $this->mergeVariants($state['variants'], $in->variants, $before, $after);

        $newImages = [];
        $seen = [];
        foreach ($in->imageUrls as $url) {
            $key = ImageUrlValidator::normalize($url);
            if (!isset($seen[$key]) && !$this->imagePresent($key, $state['images'])) {
                $newImages[] = $url;
            }
            $seen[$key] = true;
        }
        if ($newImages !== []) {
            $before['images'] = array_column($state['images'], 'filename');
            $after['images'] = [...$before['images'], ...$newImages];
        }

        $featuresToSet = $this->featuresToSet($state['features'], $refs['features'], $refs['value_ids'], $productId);
        foreach ($featuresToSet as $featureId => $value) {
            $before['features[' . $featureId . ']'] = null;
            $after['features[' . $featureId . ']'] = ['value' => $value, 'value_id' => $refs['value_ids'][$featureId] ?? null];
        }
        $toLink = [];
        if ($featuresToSet !== []) {
            if ($main === null) {
                throw new WriteRejected(['features: the product has no category to show feature values in; pass categories'], $productId);
            }
            $toLink = $this->featuresToLink(array_keys($featuresToSet), (int) $main, $canLinkFeatures, $productId);
            foreach ($toLink as $featureId) {
                $before['categories_features[' . $featureId . ']'] = null;
                $after['categories_features[' . $featureId . ']'] = (int) $main;
            }
        }

        if ($productFields === [] && !$categoriesChanged && !$variantsChanged && $newImages === [] && $featuresToSet === []) {
            return new ItemResult($index, ItemResult::UNCHANGED, $productId, [], []);
        }

        $this->validateProduct(
            (object) ['id' => $productId, 'name' => $productFields['name'] ?? (string) $product->name, 'url' => (string) $product->url],
            $categoryIds,
            $productId,
        );
        $changes = $this->audit->diff($before, $after);

        if ($dryRun) {
            return new ItemResult($index, ItemResult::DRY_RUN, $productId, [], $changes);
        }

        if ($productFields !== []) {
            $prepared = $this->productsHelper->prepareUpdate((object) (['id' => $productId] + $productFields));
            $this->productsHelper->update($prepared);
        }
        $saved = $this->savedProduct($productId);
        if ($categoriesChanged) {
            $this->writeCategories($saved, $categoryIds);
        }
        if ($variantsChanged) {
            $this->writeVariants($saved, $variantList);
        }
        if ($newImages !== []) {
            $this->appendImagesAndMain($productId, $newImages);
        }
        if ($featuresToSet !== []) {
            $this->linkFeatures($toLink, (int) $main, $productId);
            $this->writeFeatures($saved, $state['features'], $featuresToSet, $refs['value_ids'], $categoryIds);
        }

        $this->verifyUpdated($productId, $state, $productFields, $categoriesChanged ? $categoryIds : null, $main, $in->variants, $newImages, $featuresToSet, $refs['value_ids']);
        $this->dropStaleRoute((string) $product->url, $productId);

        return new ItemResult($index, ItemResult::UPDATED, $productId, [], $changes);
    }

    /**
     * Значення характеристик у v1 лише додаються: характеристика без значення отримує його,
     * те саме значення (без регістру) — без змін, інше наявне — помилка, бо заміна видалила б
     * значення товару.
     *
     * @param array<int, list<array{id: int, value: string}>> $current
     * @param array<int, string> $wanted
     * @param array<int, ?int> $valueIds наявні значення, знайдені за текстом
     * @return array<int, string>
     */
    private function featuresToSet(array $current, array $wanted, array $valueIds, int $productId): array
    {
        $toSet = [];
        $errors = [];
        foreach ($wanted as $featureId => $value) {
            $existing = $current[$featureId] ?? [];
            if ($existing === []) {
                $toSet[$featureId] = $value;
                continue;
            }
            if (($valueIds[$featureId] ?? null) !== null && in_array($valueIds[$featureId], array_column($existing, 'id'), true)) {
                continue;
            }
            $texts = array_column($existing, 'value');
            if (in_array(TextField::matchKey($value), array_map(TextField::matchKey(...), $texts), true)) {
                continue;
            }
            $errors[] = sprintf('features: feature %d already has value(s) "%s"; changing feature values is not supported via MCP v1', $featureId, implode('", "', $texts));
        }
        if ($errors !== []) {
            throw new WriteRejected($errors, $productId);
        }

        return $toSet;
    }

    /**
     * Екстендери хелперів ядра чекають повний товар, як у ProductAdmin (напр. повідомлення
     * про надходження читає $product->visible), а не заглушку з id.
     */
    public function savedProduct(int $productId): object
    {
        $product = $this->productsHelper->getProduct($productId);
        if (empty($product->id)) {
            throw new WriteRejected(['product: the product could not be read back; nothing was saved'], $productId);
        }

        $result = $product;
        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /**
     * Повний список для BackendVariantsHelper::updateVariants: кожен наявний варіант (лише id —
     * Entity::update без полів нічого не пише) або id зі зміненими полями, далі нові.
     * Сирі рядки з бази назад не йдуть: VariantsEntity підміняє stock = NULL на max_order_amount.
     *
     * @param list<array<string, mixed>> $current
     * @param list<VariantInput> $input
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return array{0: list<object>, 1: bool}
     */
    private function mergeVariants(array $current, array $input, array &$before, array &$after): array
    {
        $bySku = [];
        foreach ($current as $position => $variant) {
            $bySku[mb_strtolower($variant['sku'])] ??= $position;
        }

        $list = array_map(static fn(array $v): object => (object) ['id' => $v['id']], $current);
        $changed = false;
        $errors = [];
        foreach ($input as $i => $variant) {
            $position = $bySku[mb_strtolower($variant->sku)] ?? null;
            if ($position === null) {
                if ($variant->price === null || $variant->price <= 0) {
                    $errors[] = "variants[$i].price: a new variant needs a price > 0";
                    continue;
                }
                $fields = $this->newVariantFields($variant);
                $list[] = (object) $fields;
                $before['variants[' . $variant->sku . ']'] = null;
                $after['variants[' . $variant->sku . ']'] = $fields;
                $changed = true;
                continue;
            }

            if ($variant->price !== null && $variant->price <= 0) {
                $errors[] = "variants[$i].price: must be > 0";
                continue;
            }
            $existing = $current[$position];
            $key = 'variants[' . $existing['sku'] . ']';
            foreach ($this->variantChanges($existing, $variant) as $field => $value) {
                $list[$position]->{$field} = $value;
                $before[$key . '.' . $field] = $existing[$field];
                $after[$key . '.' . $field] = $value;
                $changed = true;
            }
        }
        if ($errors !== []) {
            throw new WriteRejected($errors);
        }

        return [$list, $changed];
    }

    /**
     * @param array<string, mixed> $existing
     * @return array<string, mixed>
     */
    private function variantChanges(array $existing, VariantInput $variant): array
    {
        $changes = [];
        if ($variant->name !== null && $variant->name !== $existing['name']) {
            $changes['name'] = $variant->name;
        }
        if ($variant->price !== null && !self::sameMoney($variant->price, $existing['price'])) {
            $changes['price'] = $variant->price;
        }
        if ($variant->comparePrice !== null && !self::sameMoney($variant->comparePrice, $existing['compare_price'])) {
            $changes['compare_price'] = $variant->comparePrice;
        }
        if ($variant->stockProvided && $variant->stock !== $existing['stock']) {
            $changes['stock'] = $variant->stock;
        }
        if ($variant->currencyId !== null && $variant->currencyId !== $existing['currency_id']) {
            $changes['currency_id'] = $variant->currencyId;
        }

        return $changes;
    }

    /** @return array<string, mixed> */
    private function newVariantFields(VariantInput $variant): array
    {
        $fields = [
            'sku' => $variant->sku,
            'name' => $variant->name ?? '',
            'price' => (float) $variant->price,
            // Залишок без stock:write — 0, а не «необмежено».
            'stock' => $variant->stockProvided ? $variant->stock : 0,
            'currency_id' => $variant->currencyId ?? $this->mainCurrencyId(),
        ];
        if ($variant->comparePrice !== null) {
            $fields['compare_price'] = $variant->comparePrice;
        }

        return $fields;
    }

    private function mainCurrencyId(): int
    {
        /** @var CurrenciesEntity $currencies */
        $currencies = $this->entityFactory->get(CurrenciesEntity::class);

        return (int) ($currencies->getMainCurrency()->id ?? 0);
    }

    /**
     * Поточний стан колекцій товару — основа злиття й перевірки після запису.
     * Це повний стан: writeVariants, writeCategories і writeFeatures видаляють усе, чого в списку нема,
     * тож екстендер, що прибере елементи, призведе до їх видалення.
     *
     * @return array{
     *     categories: list<int>,
     *     variants: list<array{id: int, sku: string, name: string, price: float, compare_price: float, stock: ?int, currency_id: ?int}>,
     *     images: list<array{id: int, filename: string, source: ?string}>,
     *     features: array<int, list<array{id: int, value: string}>>
     * }
     */
    public function state(int $productId): array
    {
        /** @var CategoriesEntity $categoriesEntity */
        $categoriesEntity = $this->entityFactory->get(CategoriesEntity::class);
        $categories = [];
        foreach ((array) $categoriesEntity->getProductCategories([$productId]) as $link) {
            $categories[] = (int) $link->category_id;
        }

        $variants = $this->variantsState($productId);

        /** @var ImagesEntity $imagesEntity */
        $imagesEntity = $this->entityFactory->get(ImagesEntity::class);
        /** @var McpImageSourcesEntity $sourcesEntity */
        $sourcesEntity = $this->entityFactory->get(McpImageSourcesEntity::class);
        $sources = [];
        foreach ((array) $sourcesEntity->find(['product_id' => $productId, 'limit' => self::ROWS_LIMIT]) as $source) {
            $sources[(int) $source->image_id] = (string) $source->url;
        }
        $images = [];
        foreach ((array) $imagesEntity->find(['product_id' => $productId, 'limit' => self::ROWS_LIMIT]) as $image) {
            $images[] = ['id' => (int) $image->id, 'filename' => (string) $image->filename, 'source' => $sources[(int) $image->id] ?? null];
        }

        /** @var FeaturesValuesEntity $valuesEntity */
        $valuesEntity = $this->entityFactory->get(FeaturesValuesEntity::class);
        $features = [];
        foreach ((array) $valuesEntity->find(['product_id' => $productId, 'limit' => self::ROWS_LIMIT]) as $value) {
            $features[(int) $value->feature_id][] = ['id' => (int) $value->id, 'value' => (string) $value->value];
        }

        $result = ['categories' => $categories, 'variants' => $variants, 'images' => $images, 'features' => $features];
        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /** @return list<array{id: int, sku: string, name: string, price: float, compare_price: float, stock: ?int, currency_id: ?int}> */
    public function variantsState(int $productId): array
    {
        /** @var VariantsEntity $variantsEntity */
        $variantsEntity = $this->entityFactory->get(VariantsEntity::class);
        $variants = [];
        foreach ((array) $variantsEntity->find(['product_id' => $productId, 'limit' => self::ROWS_LIMIT]) as $variant) {
            $variants[] = [
                'id' => (int) $variant->id,
                'sku' => (string) $variant->sku,
                'name' => (string) $variant->name,
                'price' => (float) $variant->price,
                'compare_price' => (float) $variant->compare_price,
                'stock' => (int) $variant->infinity === 1 ? null : (int) $variant->stock,
                'currency_id' => $variant->currency_id === null ? null : (int) $variant->currency_id,
            ];
        }

        $result = $variants;
        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /**
     * Поки ядро не завантажило картинку, у images.filename лежить сам URL (сирий чи закодований).
     * Після завантаження там локальне ім'я на зразок 600_4.jpg, тож збіг шукаємо за джерелом,
     * яке модуль записав у свою таблицю. Ім'я файлу не порівнюємо: інша картинка з тим самим
     * іменем інакше вважалася б уже доданою.
     *
     * @param string $key URL after ImageUrlValidator::normalize()
     * @param list<array{id: int, filename: string, source: ?string}> $images
     */
    private function imagePresent(string $key, array $images): bool
    {
        foreach ($images as $image) {
            $filename = $image['filename'];
            if (stripos($filename, 'https%3A') === 0) {
                $filename = rawurldecode($filename);
            }
            if ($image['source'] === $key || ImageUrlValidator::normalize($filename) === $key) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $urls */
    private function appendImagesAndMain(int $productId, array $urls): void
    {
        if ($urls === []) {
            return;
        }
        $this->appendImages($productId, $urls);

        /** @var ProductsEntity $products */
        $products = $this->entityFactory->get(ProductsEntity::class);
        $product = $products->cols(['main_image_id'])->get($productId);
        if (!empty($product->main_image_id)) {
            return;
        }
        /** @var ImagesEntity $images */
        $images = $this->entityFactory->get(ImagesEntity::class);
        $first = $images->findOne(['product_id' => $productId]);
        if (is_object($first)) {
            $this->entityFactory->get(ProductsEntity::class)->update($productId, ['main_image_id' => (int) $first->id]);
        }
    }

    /**
     * updateProductsCategories видаляє всі зв'язки товару й ставить переданий список; перший
     * стає основною категорією. Тому сюди йде повний злитий набір з основною першою.
     *
     * @param list<int> $categoryIds
     */
    public function writeCategories(object $product, array $categoryIds): void
    {
        $categories = $this->categoryObjects($categoryIds);
        $prepared = $this->productsHelper->prepareUpdateProductsCategories($product, $categories);
        $this->productsHelper->updateProductsCategories($product, $prepared);
        // Адреса товару містить шлях головної категорії й береться з кешу маршрутів; адмінка
        // скидає його при кожному збереженні товару, інакше лишилась би стара адреса (404).
        /** @var RouterCacheEntity $routerCache */
        $routerCache = $this->entityFactory->get(RouterCacheEntity::class);
        $routerCache->deleteByUrl(RouterCacheEntity::TYPE_PRODUCT, (string) $product->url);

        ExtenderFacade::execute(__METHOD__, null, func_get_args());
    }

    /**
     * updateVariants видаляє варіанти товару, яких нема у списку, тож список повний.
     *
     * @param list<object> $variants
     */
    public function writeVariants(object $product, array $variants): void
    {
        $prepared = $this->variantsHelper->prepareUpdateVariants($variants);
        $this->variantsHelper->updateVariants($product, $prepared);

        ExtenderFacade::execute(__METHOD__, null, func_get_args());
    }

    /**
     * updateProductFeatures спершу видаляє всі значення товару. Наявні значення інших
     * характеристик повертаються за id з порожнім текстом: ядро тоді лише відновлює зв'язок і
     * не перейменовує значення (з текстом воно перейменувало б його для всіх товарів).
     * Значення, знайдене за текстом, теж іде за id з порожнім текстом; інакше — шляхом «за
     * текстом»: ядро знайде наявне за транслітом або створить.
     *
     * @param array<int, list<array{id: int, value: string}>> $current
     * @param array<int, string> $set
     * @param array<int, ?int> $valueIds
     * @param list<int> $categoryIds
     */
    public function writeFeatures(object $product, array $current, array $set, array $valueIds, array $categoryIds): void
    {
        $ids = [];
        $texts = [];
        foreach ($current as $featureId => $values) {
            if (array_key_exists($featureId, $set)) {
                continue;
            }
            foreach ($values as $value) {
                $ids[$featureId][] = $value['id'];
                $texts[$featureId][] = '';
            }
        }
        foreach ($set as $featureId => $value) {
            $existingId = $valueIds[$featureId] ?? null;
            $ids[$featureId] = [$existingId ?? ''];
            $texts[$featureId] = [$existingId === null ? $value : ''];
        }

        $this->featuresHelper->updateProductFeatures($product, $ids, $texts, [], [], $this->categoryObjects($categoryIds));

        ExtenderFacade::execute(__METHOD__, null, func_get_args());
    }

    /**
     * @param list<int> $ids
     * @return list<object>
     */
    private function categoryObjects(array $ids): array
    {
        /** @var CategoriesEntity $categories */
        $categories = $this->entityFactory->get(CategoriesEntity::class);
        $objects = [];
        foreach ($ids as $id) {
            $objects[] = $categories->get($id) ?: (object) ['id' => $id];
        }

        return $objects;
    }

    /**
     * @param list<int> $ids
     * @return list<int>
     */
    private function withMainFirst(array $ids, int $main): array
    {
        return [$main, ...array_values(array_filter($ids, static fn(int $id): bool => $id !== $main))];
    }

    /** @param list<int> $categoryIds */
    private function validateProduct(object $product, array $categoryIds, ?int $productId): void
    {
        $error = (string) $this->validateHelper->getProductValidateError($product, $this->categoryObjects($categoryIds));
        if ($error === '') {
            return;
        }
        $hint = match ($error) {
            'empty_categories' => 'the product has no categories; pass categories',
            'url_exists', 'global_url_exists' => 'the product url is already used by another page',
            default => 'the shop rejected the product',
        };

        throw new WriteRejected(['product: ' . $hint . ' (' . $error . ')'], $productId);
    }

    /** Як у CSV-імпорті ядра: трансліт назви, зайнятий url — суфікс -2, -3… */
    private function uniqueProductUrl(string $name): string
    {
        $base = preg_replace('/-{2,}/', '-', str_replace('.', '', (string) Translit::translit(TextField::plain($name)))) ?? '';
        $base = trim(substr($base, 0, self::URL_MAX), '-_');
        if ($base === '') {
            $base = 'product';
        }

        $url = $base;
        for ($suffix = 2; $this->productUrlTaken($url); $suffix++) {
            $url = $base . '-' . $suffix;
        }

        return $url;
    }

    private function productUrlTaken(string $url): bool
    {
        /** @var ProductsEntity $products */
        $products = $this->entityFactory->get(ProductsEntity::class);
        if (!empty($products->get($url))) {
            return true;
        }

        return $this->settings->get('global_unique_url') && !$this->urlUniqueValidator->validateGlobal($url, ProductsEntity::class, null);
    }

    /**
     * @param callable(string): bool $taken
     * @throws WriteRejected
     */
    public function uniqueUrl(string $name, callable $taken): string
    {
        $base = preg_replace('/-{2,}/', '-', str_replace('.', '', (string) Translit::translit(TextField::plain($name)))) ?? '';
        $base = trim(substr($base, 0, self::URL_MAX), '-_');
        if ($base === '') {
            throw new WriteRejected(['name: must contain letters or digits to build a url']);
        }

        $url = $base;
        for ($suffix = 2; $taken($url); $suffix++) {
            $url = $base . '-' . $suffix;
        }

        return ExtenderFacade::execute(__METHOD__, $url, func_get_args());
    }

    private function dropStaleRoute(string $previousUrl, int $productId): void
    {
        $current = $this->product($productId);
        if ($current !== null && (string) $current->url !== $previousUrl) {
            /** @var RouterCacheEntity $routerCache */
            $routerCache = $this->entityFactory->get(RouterCacheEntity::class);
            $routerCache->deleteByUrl(RouterCacheEntity::TYPE_PRODUCT, [$previousUrl, (string) $current->url]);
        }
    }

    public function product(int $id): ?object
    {
        /** @var ProductsEntity $products */
        $products = $this->entityFactory->get(ProductsEntity::class);
        $product = $products->get($id);

        $result = empty($product) ? null : $product;
        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /**
     * Помилки SQL ядро ковтає (лише лог), тож успіх визначає повторне читання.
     *
     * @param array<string, mixed> $fields
     * @param list<int> $categoryIds
     * @param list<string> $images
     * @param array<int, string> $features
     * @param array<int, ?int> $valueIds
     */
    private function verifyCreated(int $productId, array $fields, array $categoryIds, ProductInput $in, array $images, array $features, array $valueIds): void
    {
        $product = $this->product($productId);
        $problems = [];
        if ($product === null) {
            throw new WriteRejected(['product: the created product could not be read back; nothing was saved']);
        }
        if ((int) $product->visible !== 0) {
            $problems[] = 'product became visible';
        }
        if ((string) $product->name !== $fields['name']) {
            $problems[] = 'name';
        }
        $state = $this->state($productId);
        if (array_diff($categoryIds, $state['categories']) !== [] || (int) $product->main_category_id !== $categoryIds[0]) {
            $problems[] = 'categories';
        }
        $problems = [...$problems, ...$this->variantProblems($state['variants'], $in->variants, [])];
        if (count($state['variants']) !== count($in->variants)) {
            $problems[] = 'variants count';
        }
        foreach ($images as $url) {
            if (!in_array($url, array_column($state['images'], 'filename'), true)) {
                $problems[] = 'images';
                break;
            }
        }
        $problems = [...$problems, ...$this->featureProblems($state['features'], $features, $valueIds)];

        $this->failIf($problems, $productId);
    }

    /**
     * Кожна записана характеристика має рівно одне значення, а знайдене за текстом — той самий id.
     *
     * @param array<int, list<array{id: int, value: string}>> $linked
     * @param array<int, string> $features
     * @param array<int, ?int> $valueIds
     * @return list<string>
     */
    private function featureProblems(array $linked, array $features, array $valueIds): array
    {
        $problems = [];
        foreach (array_keys($features) as $featureId) {
            $now = $linked[$featureId] ?? [];
            $expected = $valueIds[$featureId] ?? null;
            if (count($now) !== 1 || ($expected !== null && (int) $now[0]['id'] !== $expected)) {
                $problems[] = 'features[' . $featureId . ']';
            }
        }

        return $problems;
    }

    /**
     * @param array{categories: list<int>, variants: list<array<string, mixed>>, images: list<array{id: int, filename: string, source: ?string}>, features: array<int, list<array{id: int, value: string}>>} $before
     * @param array<string, mixed> $productFields
     * @param list<int>|null $categoryIds
     * @param list<VariantInput> $variants
     * @param list<string> $newImages
     * @param array<int, string> $features
     * @param array<int, ?int> $valueIds
     */
    private function verifyUpdated(int $productId, array $before, array $productFields, ?array $categoryIds, ?int $main, array $variants, array $newImages, array $features, array $valueIds): void
    {
        $product = $this->product($productId);
        if ($product === null) {
            throw new WriteRejected(['product: the product could not be read back; nothing was saved'], $productId);
        }
        $problems = [];
        foreach ($productFields as $column => $value) {
            if ((string) $product->{$column} !== (string) $value) {
                $problems[] = $column;
            }
        }

        $state = $this->state($productId);
        if (array_diff($before['categories'], $state['categories']) !== []) {
            $problems[] = 'categories lost';
        }
        if ($categoryIds !== null && (array_diff($categoryIds, $state['categories']) !== [] || (int) $product->main_category_id !== $main)) {
            $problems[] = 'categories';
        }

        $ids = array_column($state['variants'], 'id');
        if (array_diff(array_column($before['variants'], 'id'), $ids) !== []) {
            $problems[] = 'variants lost';
        }
        $problems = [...$problems, ...$this->variantProblems($state['variants'], $variants, $before['variants'])];

        if (array_diff(array_column($before['images'], 'id'), array_column($state['images'], 'id')) !== []) {
            $problems[] = 'images lost';
        }
        foreach ($newImages as $url) {
            if (!in_array($url, array_column($state['images'], 'filename'), true)) {
                $problems[] = 'images';
                break;
            }
        }

        foreach ($before['features'] as $featureId => $values) {
            if (array_key_exists($featureId, $features)) {
                continue;
            }
            $now = array_column($state['features'][$featureId] ?? [], 'id');
            if (array_diff(array_column($values, 'id'), $now) !== []) {
                $problems[] = 'features[' . $featureId . '] lost';
            }
        }
        $problems = [...$problems, ...$this->featureProblems($state['features'], $features, $valueIds)];

        $this->failIf($problems, $productId);
    }

    /**
     * Кожен вхідний варіант є в товарі з тими полями, що просили записати; поля, яких не
     * передали, для наявних варіантів лишились як були.
     *
     * @param list<array<string, mixed>> $now
     * @param list<VariantInput> $input
     * @param list<array<string, mixed>> $before
     * @return list<string>
     */
    private function variantProblems(array $now, array $input, array $before): array
    {
        $bySku = [];
        foreach ($now as $variant) {
            $bySku[mb_strtolower((string) $variant['sku'])][] = $variant;
        }
        $beforeById = array_column($before, null, 'id');

        $problems = [];
        foreach ($input as $variant) {
            $found = $bySku[mb_strtolower($variant->sku)] ?? [];
            if (count($found) !== 1) {
                $problems[] = 'variants[' . $variant->sku . ']';
                continue;
            }
            $row = $found[0];
            $old = $beforeById[$row['id']] ?? null;
            $expected = $old === null ? $this->newVariantFields($variant) : array_replace($old, $this->variantChanges($old, $variant));
            foreach (['name', 'stock', 'currency_id'] as $field) {
                if (array_key_exists($field, $expected) && $expected[$field] !== $row[$field]) {
                    $problems[] = 'variants[' . $variant->sku . '].' . $field;
                }
            }
            foreach (['price', 'compare_price'] as $field) {
                if (array_key_exists($field, $expected) && !self::sameMoney((float) $expected[$field], $row[$field])) {
                    $problems[] = 'variants[' . $variant->sku . '].' . $field;
                }
            }
            if ($old !== null && $row['sku'] !== $old['sku']) {
                $problems[] = 'variants[' . $variant->sku . '].sku';
            }
        }

        return $problems;
    }

    /** @param list<string> $problems */
    private function failIf(array $problems, ?int $entityId): void
    {
        if ($problems !== []) {
            throw new WriteRejected(['write did not persist (' . implode(', ', array_unique($problems)) . '); nothing was saved, see the shop log'], $entityId);
        }
    }

    private function createBrandItem(string $name, bool $dryRun): ItemResult
    {
        $existing = $this->byName($this->allBrands(), $name);
        if ($existing !== []) {
            throw new WriteRejected([sprintf('brand "%s" already exists (id %d)', $name, $existing[0])], $existing[0]);
        }

        /** @var BrandsEntity $brands */
        $brands = $this->entityFactory->get(BrandsEntity::class);
        $url = $this->uniqueUrl($name, fn(string $url): bool => !empty($brands->get($url))
            || ($this->settings->get('global_unique_url') && !$this->urlUniqueValidator->validateGlobal($url, BrandsEntity::class, null)));
        $brand = (object) ['id' => null, 'name' => $name, 'url' => $url, 'visible' => 0];

        $error = (string) $this->validateHelper->getBrandsValidateError($brand);
        if ($error !== '') {
            throw new WriteRejected(['brand: the shop rejected the brand (' . $error . ')']);
        }
        $changes = $this->audit->diff([], ['name' => $name, 'url' => $url, 'visible' => 0]);
        if ($dryRun) {
            return new ItemResult(0, ItemResult::DRY_RUN, null, [], $changes);
        }

        unset($brand->id);
        $prepared = $this->brandsHelper->prepareAdd($brand);
        $prepared->visible = 0;
        $id = (int) $this->brandsHelper->add($prepared);
        $this->brandsByLanguage = [];
        $created = $id > 0 ? $this->entityFactory->get(BrandsEntity::class)->get($id) : null;
        if (empty($created) || (int) $created->visible !== 0 || (string) $created->name !== $name) {
            throw new WriteRejected(['brand: write did not persist; nothing was saved, see the shop log']);
        }

        return new ItemResult(0, ItemResult::CREATED, $id, [], $changes);
    }

    private function createCategoryItem(string $name, int $parentId, bool $dryRun, bool $copyParentFeatures): ItemResult
    {
        /** @var CategoriesEntity $categories */
        $categories = $this->entityFactory->get(CategoriesEntity::class);
        if ($parentId !== 0 && empty($categories->get($parentId))) {
            throw new WriteRejected(['parent_id: category ' . $parentId . ' not found']);
        }

        $siblings = array_filter((array) $categories->find(), static fn(object $c): bool => (int) $c->parent_id === $parentId);
        $existing = $this->byName($siblings, $name);
        if ($existing !== []) {
            throw new WriteRejected([sprintf('category "%s" already exists under this parent (id %d)', $name, $existing[0])], $existing[0]);
        }

        $url = $this->uniqueUrl($name, fn(string $url): bool => !empty($this->entityFactory->get(CategoriesEntity::class)->get($url))
            || ($this->settings->get('global_unique_url') && !$this->urlUniqueValidator->validateGlobal($url, CategoriesEntity::class, null)));
        $category = (object) ['id' => null, 'name' => $name, 'url' => $url, 'parent_id' => $parentId, 'visible' => 0];

        $error = (string) $this->validateHelper->getCategoryValidateError($category);
        if ($error !== '') {
            throw new WriteRejected(['category: the shop rejected the category (' . $error . ')']);
        }
        $after = ['name' => $name, 'url' => $url, 'parent_id' => $parentId, 'visible' => 0];
        $parentFeatures = $copyParentFeatures && $parentId !== 0 ? $this->categoryFeatureIds($parentId) : [];
        if ($parentFeatures !== []) {
            $after['features'] = $parentFeatures;
        }
        $changes = $this->audit->diff([], $after);
        if ($dryRun) {
            return new ItemResult(0, ItemResult::DRY_RUN, null, [], $changes);
        }

        unset($category->id);
        $prepared = $this->categoriesHelper->prepareAdd($category);
        $prepared->visible = 0;
        $id = (int) $this->categoriesHelper->add($prepared);
        $created = $id > 0 ? $this->entityFactory->get(CategoriesEntity::class)->get($id) : null;
        if (empty($created) || (int) $created->visible !== 0 || (int) $created->parent_id !== $parentId) {
            throw new WriteRejected(['category: write did not persist; nothing was saved, see the shop log']);
        }
        foreach ($parentFeatures as $featureId) {
            $this->linkFeatures([$featureId], $id, null);
        }

        return new ItemResult(0, ItemResult::CREATED, $id, [], $changes);
    }

    /** @return list<int> зростаючі id характеристик, прив'язаних до категорії */
    private function categoryFeatureIds(int $categoryId): array
    {
        /** @var FeaturesEntity $features */
        $features = $this->entityFactory->get(FeaturesEntity::class);
        $ids = [];
        foreach ((array) $features->find(['category_id' => $categoryId, 'limit' => self::ROWS_LIMIT]) as $feature) {
            $ids[] = (int) $feature->id;
        }
        sort($ids);

        return array_values(array_unique($ids));
    }

    /**
     * Як existingValueIds: спершу мова виклику, тоді основна — назва в основній мові
     * спільна, і без цього переклад ще не перекладеної характеристики створив би дубль.
     *
     * @return list<int>
     */
    private function featureIdsByName(string $name): array
    {
        $byName = function () use ($name): array {
            /** @var FeaturesEntity $features */
            $features = $this->entityFactory->get(FeaturesEntity::class);
            $count = (int) $features->count();

            return $this->byName((array) $features->find(['limit' => max(1, $count)]), $name);
        };
        $current = $this->languages->getLangId();
        $main = (int) ($this->languages->getMainLanguage()->id ?? 0);
        $found = $byName();
        if ($found === [] && $current !== null && $main > 0 && $current !== $main) {
            $found = $this->inLanguage($main, $byName);
        }

        return $found;
    }

    /** @param list<int> $categoryIds */
    private function createFeatureItem(string $name, array $categoryIds, bool $dryRun): ItemResult
    {
        /** @var CategoriesEntity $categories */
        $categories = $this->entityFactory->get(CategoriesEntity::class);
        $errors = [];
        foreach ($categoryIds as $i => $categoryId) {
            if (empty($categories->get($categoryId))) {
                $errors[] = "category_ids[$i]: category $categoryId not found";
            }
        }
        if ($errors !== []) {
            throw new WriteRejected($errors);
        }

        /** @var FeaturesEntity $features */
        $features = $this->entityFactory->get(FeaturesEntity::class);
        $existing = $this->featureIdsByName($name);
        if ($existing !== []) {
            $featureId = min($existing);
            $linked = array_map(intval(...), (array) $features->getFeatureCategories($featureId));
            sort($linked);
            $missing = array_values(array_diff($categoryIds, $linked));
            if ($missing === []) {
                return new ItemResult(0, ItemResult::UNCHANGED, $featureId, [], []);
            }
            $merged = [...$linked, ...$missing];
            sort($merged);
            $changes = $this->audit->diff(['categories' => $linked], ['categories' => $merged]);
            if (!$dryRun) {
                foreach ($missing as $categoryId) {
                    $this->linkFeatures([$featureId], $categoryId, $featureId);
                }
            }

            return new ItemResult(0, $dryRun ? ItemResult::DRY_RUN : ItemResult::UPDATED, $featureId, [], $changes);
        }

        $url = $this->uniqueFeatureUrl($name);
        $feature = (object) ['id' => null, 'name' => $name, 'url' => $url, 'auto_name_id' => '', 'auto_value_id' => '', 'in_filter' => 0, 'visible' => 1];
        $error = (string) $this->validateHelper->getFeatureValidateError($feature);
        if ($error !== '') {
            throw new WriteRejected(['feature: the shop rejected the feature (' . $error . ')']);
        }
        $linked = $categoryIds;
        sort($linked);
        $after = ['name' => $name, 'url' => $url, 'in_filter' => 0, 'visible' => 1];
        if ($linked !== []) {
            $after['categories'] = $linked;
        }
        $changes = $this->audit->diff([], $after);
        if ($dryRun) {
            return new ItemResult(0, ItemResult::DRY_RUN, null, [], $changes);
        }

        unset($feature->id);
        $prepared = $this->featuresHelper->prepareAdd($feature);
        // Показ у фільтрі вмикає власник в адмінці: нова характеристика ще без перевірених значень.
        $prepared->in_filter = 0;
        $id = (int) $this->featuresHelper->add($prepared);
        $created = $id > 0 ? $this->entityFactory->get(FeaturesEntity::class)->get($id) : null;
        if (empty($created) || (int) $created->in_filter !== 0 || (string) $created->name !== $name) {
            throw new WriteRejected(['feature: write did not persist; nothing was saved, see the shop log']);
        }
        foreach ($linked as $categoryId) {
            $this->linkFeatures([$id], $categoryId, null);
        }

        return new ItemResult(0, ItemResult::CREATED, $id, [], $changes);
    }

    /**
     * Url, який підставила б форма FeatureAdmin (generate_url у backend/design/html/index.tpl):
     * лише пари транслітерації, без спецсимволів translitAlpha. Зайнятий url — правило
     * FeaturesEntity::add: остання цифра +1, інакше дописати 2.
     */
    private function uniqueFeatureUrl(string $name): string
    {
        $url = TextField::plain($name);
        foreach (Translit::getTranslitPairs() as $pair) {
            $url = str_replace(explode('-', $pair['from']), explode('-', $pair['to']), $url);
        }
        $url = strtolower((string) preg_replace('/[^0-9a-z]+/i', '', $url));
        if ($url === '') {
            throw new WriteRejected(['name: must contain letters or digits to build a url']);
        }
        /** @var FeaturesEntity $features */
        $features = $this->entityFactory->get(FeaturesEntity::class);
        while (!empty($features->get($url))) {
            $url = preg_match('/(.+)([0-9]+)$/', $url, $parts) === 1 ? $parts[1] . ((int) $parts[2] + 1) : $url . '2';
        }

        return $url;
    }

    /** @param array<string, string> $fields */
    private function translateItem(string $entity, int $id, array $fields, bool $dryRun): ItemResult
    {
        $entityClass = match ($entity) {
            'category' => CategoriesEntity::class,
            'brand' => BrandsEntity::class,
            'feature' => FeaturesEntity::class,
            'feature_value' => FeaturesValuesEntity::class,
            default => throw new WriteRejected(['entity: must be one of category, brand, feature, feature_value']),
        };
        $current = $this->entityFactory->get($entityClass)->get($id);
        if (empty($current)) {
            throw new WriteRejected([str_replace('_', ' ', $entity) . ' ' . $id . ' not found'], $id);
        }

        $before = [];
        $after = [];
        foreach ($fields as $field => $value) {
            $old = (string) ($current->{$field} ?? '');
            if ($old !== $value) {
                $before[$field] = $old;
                $after[$field] = $value;
            }
        }
        if ($after === []) {
            return new ItemResult(0, ItemResult::UNCHANGED, $id, [], []);
        }
        if ($entity === 'feature_value' && isset($after['value'])) {
            $this->rejectValueClash((int) $current->feature_id, $id, $after['value']);
        }
        $changes = $this->audit->diff($before, $after);
        if ($dryRun) {
            return new ItemResult(0, ItemResult::DRY_RUN, $id, [], $changes);
        }

        // Хелпери адмінки, щоб спрацювали екстендери; значення адмінка пише сутністю напряму.
        $object = (object) $after;
        match ($entity) {
            'category' => $this->categoriesHelper->update($id, $this->categoriesHelper->prepareUpdate($id, $object)),
            'brand' => $this->brandsHelper->update($id, $this->brandsHelper->prepareUpdate($object)),
            'feature' => $this->featuresHelper->update($id, $this->featuresHelper->prepareUpdate($object)),
            'feature_value' => $this->entityFactory->get(FeaturesValuesEntity::class)->update($id, $object),
        };

        $saved = $this->entityFactory->get($entityClass)->get($id);
        $problems = [];
        foreach ($after as $field => $value) {
            if ((string) ($saved->{$field} ?? '') !== $value) {
                $problems[] = $field;
            }
        }
        $this->failIf($problems, $id);

        return new ItemResult(0, ItemResult::UPDATED, $id, [], $changes);
    }

    /** Два значення з однаковим текстом у фільтрі цієї мови виглядали б як дубль. */
    private function rejectValueClash(int $featureId, int $valueId, string $text): void
    {
        $needle = TextField::matchKey($text);
        /** @var FeaturesValuesEntity $values */
        $values = $this->entityFactory->get(FeaturesValuesEntity::class);
        foreach ((array) $values->find(['feature_id' => $featureId, 'value' => self::quoteForms([$text]), 'limit' => self::ROWS_LIMIT]) as $row) {
            if ((int) $row->id !== $valueId && TextField::matchKey((string) $row->value) === $needle) {
                throw new WriteRejected([sprintf('value: feature %d already has the value "%s" (value_id %d) in this language', $featureId, (string) $row->value, (int) $row->id)], $valueId);
            }
        }
    }

    private function setVisibilityItem(string $entityType, int $id, bool $visible, bool $dryRun): ItemResult
    {
        [$entityClass, $helper] = match ($entityType) {
            'product' => [ProductsEntity::class, $this->productsHelper],
            'category' => [CategoriesEntity::class, $this->categoriesHelper],
            'brand' => [BrandsEntity::class, $this->brandsHelper],
            default => throw new WriteRejected(['entity_type: must be one of product, category, brand']),
        };

        $current = $this->entityFactory->get($entityClass)->get($id);
        if (empty($current)) {
            throw new WriteRejected([$entityType . ' ' . $id . ' not found'], $id);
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
            $helper->enable([$id]);
        } else {
            $helper->disable([$id]);
        }
        if ((int) ($this->entityFactory->get($entityClass)->get($id)->visible ?? -1) !== $wanted) {
            throw new WriteRejected(['visible: write did not persist; nothing was saved, see the shop log'], $id);
        }

        return new ItemResult(0, ItemResult::UPDATED, $id, [], $changes);
    }

    private function updateVariantItem(?int $variantId, ?string $sku, ?float $price, ?float $comparePrice, bool $stockProvided, ?int $stock, bool $dryRun): ItemResult
    {
        if ($price !== null && $price <= 0) {
            throw new WriteRejected(['price: must be > 0']);
        }
        $variant = $this->findVariant($variantId, $sku);
        $productId = (int) $variant->product_id;
        $existing = [
            'name' => (string) $variant->name,
            'price' => (float) $variant->price,
            'compare_price' => (float) $variant->compare_price,
            'stock' => (int) $variant->infinity === 1 ? null : (int) $variant->stock,
            'currency_id' => $variant->currency_id === null ? null : (int) $variant->currency_id,
        ];
        $input = new VariantInput((string) $variant->sku, null, $price, $comparePrice, $stockProvided, $stock, null);
        $fields = $this->variantChanges($existing, $input);
        if ($fields === []) {
            return new ItemResult(0, ItemResult::UNCHANGED, $productId, [], []);
        }
        $changes = $this->audit->diff(array_intersect_key($existing, $fields), $fields);
        if ($dryRun) {
            return new ItemResult(0, ItemResult::DRY_RUN, $productId, [], $changes);
        }

        // Через хелпер ядра з повним набором варіантів товару, щоб спрацювали його екстендери.
        $before = $this->variantsState($productId);
        $list = [];
        foreach ($before as $current) {
            $list[] = (object) ($current['id'] === (int) $variant->id ? ['id' => $current['id']] + $fields : ['id' => $current['id']]);
        }
        $this->writeVariants($this->savedProduct($productId), $list);

        $after = $this->variantsState($productId);
        $problems = $this->variantProblems($after, [$input], [['id' => (int) $variant->id, 'sku' => (string) $variant->sku] + $existing]);
        if (array_diff(array_column($before, 'id'), array_column($after, 'id')) !== []) {
            $problems[] = 'variants lost';
        }
        $this->failIf($problems, $productId);

        return new ItemResult(0, ItemResult::UPDATED, $productId, [], $changes);
    }

    private function findVariant(?int $variantId, ?string $sku): object
    {
        /** @var VariantsEntity $variants */
        $variants = $this->entityFactory->get(VariantsEntity::class);
        if ($variantId !== null) {
            $variant = $variants->get($variantId);
            if (empty($variant)) {
                throw new WriteRejected(['variant_id: variant ' . $variantId . ' not found']);
            }
            if ($sku !== null && mb_strtolower((string) $variant->sku) !== mb_strtolower($sku)) {
                throw new WriteRejected(['sku: does not match variant ' . $variantId]);
            }

            return $variant;
        }
        if ($sku === null || $sku === '') {
            throw new WriteRejected(['variant_id or sku is required']);
        }

        $matches = array_values(array_filter(
            (array) $variants->find(['sku' => $sku, 'limit' => self::ROWS_LIMIT]),
            static fn(object $v): bool => mb_strtolower((string) $v->sku) === mb_strtolower($sku),
        ));
        if (count($matches) !== 1) {
            throw new WriteRejected([$matches === []
                ? sprintf('sku: no variant with sku "%s"', $sku)
                : sprintf('sku: "%s" matches %d variants; pass variant_id', $sku, count($matches))]);
        }

        return $matches[0];
    }

    private static function sameMoney(float $a, float $b): bool
    {
        return round($a, 2) === round($b, 2);
    }
}
