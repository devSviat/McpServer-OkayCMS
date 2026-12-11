<?php

namespace Okay\Modules\Sviat\McpServer\Helpers;

use Okay\Core\Database;
use Okay\Core\EntityFactory;
use Okay\Core\Languages;
use Okay\Core\Modules\Extender\ExtenderFacade;
use Okay\Core\QueryFactory;
use Okay\Entities\FeaturesValuesEntity;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\FieldRules;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ItemResult;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\LandingUrls;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\WriteRejected;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\TextField;
use Psr\Log\LoggerInterface;

/**
 * Виправлення даних товару, які щось прибирають або замінюють. upsert лише додає, тому ці
 * операції живуть окремо й іменовані явно. Лок, транзакцію й перехоплення помилок дає
 * McpCatalogWriter::atomic(); записи йдуть тими самими хелперами ядра, що й в upsert.
 */
class McpCatalogFixer
{
    use RunsInLanguage;

    public const int VALUE_MAX = 512;

    private const string SKU_WARNING = 'stock is synced by sku: check the stock of the changed variant(s) after the next sync';
    private const int UNDO_LIST_MAX = 500;
    private const string LANDING_UNAVAILABLE = 'landing check unavailable: old filter URLs were not checked';
    private const array OPS = ['remove_categories', 'set_features', 'variants'];

    public function __construct(
        private QueryFactory $queryFactory,
        private Database $db,
        private McpCatalogWriter $writer,
        private McpAuditHelper $audit,
        EntityFactory $entityFactory,
        Languages $languages,
        private LoggerInterface $logger,
        /** @var (\Closure(): list<string>)|null адреси посадкових сторінок; null там, де їх нема (сток) */
        private ?\Closure $landingUrls = null,
    ) {
        $this->entityFactory = $entityFactory;
        $this->languages = $languages;
    }

    /** @var list<string>|null */
    private ?array $landingCache = null;
    private bool $landingCheckFailed = false;

    /** Інструмент живе весь запит, а карта посадкових дорога: рахуємо раз на виклик. */
    public function startCall(): void
    {
        $this->landingCache = null;
        $this->landingCheckFailed = false;
        ExtenderFacade::execute(__METHOD__, null, func_get_args());
    }

    private function resetLanguageCaches(): void
    {
    }

    /**
     * Усі операції елемента застосовуються разом або жодна.
     *
     * @param array{remove_categories?: list<int>, set_features?: list<array{feature_id: int, value: string}>, variants?: list<array{variant_id: int, sku: string}>} $ops
     * @param bool $canWriteSku токен має scope stock:write: залишки синхронізуються за артикулом
     * @param bool $canLinkFeatures менеджер має право features: характеристику, не прив'язану до
     *                              основної категорії, можна прив'язати
     */
    public function fixProduct(int $index, int $productId, array $ops, bool $canWriteSku, bool $dryRun, bool $canLinkFeatures = false): ItemResult
    {
        $result = $this->writer->atomic(
            $index,
            fn(): ItemResult => $this->fix($index, $productId, $ops, $canWriteSku, $dryRun, $canLinkFeatures),
            !$dryRun,
        );

        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /** @param array<string, mixed> $ops */
    private function fix(int $index, int $productId, array $ops, bool $canWriteSku, bool $dryRun, bool $canLinkFeatures): ItemResult
    {
        $unknown = array_diff(array_keys($ops), self::OPS);
        if ($unknown !== [] || array_intersect(array_keys($ops), self::OPS) === []) {
            throw new WriteRejected(['ops: pass at least one of ' . implode(', ', self::OPS)], $productId);
        }
        $product = $this->writer->product($productId)
            ?? throw new WriteRejected(['product_id: product ' . $productId . ' not found']);
        $state = $this->writer->state($productId);
        $main = (int) $product->main_category_id ?: ($state['categories'][0] ?? 0);

        $before = [];
        $after = [];
        $categoryIds = $state['categories'];

        $removeCategories = $this->categoriesToRemove($ops['remove_categories'] ?? [], $state['categories'], $main, $productId);
        if ($removeCategories !== []) {
            $categoryIds = [$main, ...array_values(array_diff($state['categories'], $removeCategories, [$main]))];
            $before['categories'] = $state['categories'];
            $after['categories'] = $categoryIds;
        }

        $skuChanges = [];
        if (($ops['variants'] ?? []) !== []) {
            if (!$canWriteSku) {
                throw new WriteRejected(['variants: changing a sku requires the ' . Scope::STOCK_WRITE . ' scope, because stock is synced by sku'], $productId);
            }
            $skuChanges = $this->skuChanges($ops['variants'], $state['variants'], $productId);
            foreach ($skuChanges as $variantId => $sku) {
                $before['variants[' . $variantId . '].sku'] = $this->currentSku($state['variants'], $variantId);
                $after['variants[' . $variantId . '].sku'] = $sku;
            }
        }

        $featuresToSet = [];
        $featuresToRemove = [];
        $valueIds = [];
        $toLink = [];
        if (($ops['set_features'] ?? []) !== []) {
            [$featuresToSet, $featuresToRemove, $valueIds] = $this->featureChanges($ops['set_features'], $state['features'], $productId);
            foreach ([...array_keys($featuresToSet), ...$featuresToRemove] as $featureId) {
                $before['features[' . $featureId . ']'] = array_column($state['features'][$featureId] ?? [], 'value');
                $after['features[' . $featureId . ']'] = isset($featuresToSet[$featureId])
                    ? ['value' => $featuresToSet[$featureId], 'value_id' => $valueIds[$featureId] ?? null]
                    : null;
            }
            if ($featuresToSet !== []) {
                if ($main <= 0) {
                    throw new WriteRejected(['features: the product has no main category to show feature values in'], $productId);
                }
                $toLink = $this->writer->featuresToLink(array_keys($featuresToSet), $main, $canLinkFeatures, $productId);
                foreach ($toLink as $featureId) {
                    $before['categories_features[' . $featureId . ']'] = null;
                    $after['categories_features[' . $featureId . ']'] = $main;
                }
            }
        }

        // Кожна гілка вище пише в $before і $after той самий ключ.
        if ($before === []) {
            return new ItemResult($index, ItemResult::UNCHANGED, $productId, [], []);
        }
        $changes = $this->audit->diff($before, $after);
        if ($skuChanges !== []) {
            $changes['warning'] = self::SKU_WARNING;
        }
        if ($dryRun) {
            return new ItemResult($index, ItemResult::DRY_RUN, $productId, [], $changes);
        }

        $saved = $this->writer->savedProduct($productId);
        if ($removeCategories !== []) {
            $this->writer->writeCategories($saved, $categoryIds);
        }
        if ($skuChanges !== []) {
            $this->writeSkus($saved, $state['variants'], $skuChanges);
        }
        if ($featuresToSet !== [] || $featuresToRemove !== []) {
            $this->writer->linkFeatures($toLink, $main, $productId);
            $touched = [...array_keys($featuresToSet), ...$featuresToRemove];
            $this->writer->writeFeatures($saved, array_diff_key($state['features'], array_flip($touched)), $featuresToSet, $valueIds, $categoryIds);
        }

        $this->verify($productId, $removeCategories === [] ? null : $categoryIds, $skuChanges, $featuresToSet, $featuresToRemove);

        return new ItemResult($index, ItemResult::UPDATED, $productId, [], $changes);
    }

    /**
     * @param list<int> $requested
     * @param list<int> $linked
     * @return list<int> категорії, які справді треба прибрати (не прив'язані — пропускаються)
     */
    private function categoriesToRemove(array $requested, array $linked, int $main, int $productId): array
    {
        $remove = array_values(array_intersect(array_unique($requested), $linked));
        if ($remove === []) {
            return [];
        }
        if ($main > 0 && in_array($main, $remove, true)) {
            throw new WriteRejected(['remove_categories: category ' . $main . ' is the main category of the product; change main_category with okay_products_upsert first'], $productId);
        }
        if (array_diff($linked, $remove) === []) {
            throw new WriteRejected(['remove_categories: the product must stay in at least one category'], $productId);
        }

        return $remove;
    }

    /**
     * @param list<array{feature_id: int, value: string}> $requested
     * @param array<int, list<array{id: int, value: string}>> $current
     * @return array{0: array<int, string>, 1: list<int>, 2: array<int, ?int>} значення для запису, властивості для видалення, наявні id значень
     */
    private function featureChanges(array $requested, array $current, int $productId): array
    {
        $wanted = [];
        foreach ($requested as $op) {
            $featureId = $op['feature_id'];
            if (array_key_exists($featureId, $wanted)) {
                throw new WriteRejected(['set_features: feature ' . $featureId . ' is given twice'], $productId);
            }
            $wanted[$featureId] = trim($op['value']);
        }
        $known = $this->writer->existingFeatureIds(array_keys($wanted));
        $missing = array_diff(array_keys($wanted), $known);
        if ($missing !== []) {
            throw new WriteRejected(array_map(static fn(int $id): string => 'set_features: unknown feature ' . $id, array_values($missing)), $productId);
        }

        $valueIds = $this->writer->existingValueIds(array_filter($wanted, static fn(string $value): bool => $value !== ''));
        $toSet = [];
        $toRemove = [];
        foreach ($wanted as $featureId => $value) {
            $existing = $current[$featureId] ?? [];
            if ($value === '') {
                if ($existing !== []) {
                    $toRemove[] = $featureId;
                }
                continue;
            }
            $sameValue = count($existing) === 1 && (
                ($valueIds[$featureId] ?? null) === $existing[0]['id']
                || TextField::matchKey($value) === TextField::matchKey($existing[0]['value'])
            );
            if (!$sameValue) {
                $toSet[$featureId] = $value;
            }
        }

        return [$toSet, $toRemove, $valueIds];
    }

    /**
     * @param list<array{variant_id: int, sku: string}> $requested
     * @param list<array{id: int, sku: string, name: string, price: float, compare_price: float, stock: ?int, currency_id: ?int}> $variants
     * @return array<int, string> variant_id => новий артикул, лише змінені
     */
    private function skuChanges(array $requested, array $variants, int $productId): array
    {
        $own = array_column($variants, 'sku', 'id');
        $changes = [];
        $taken = [];
        foreach ($requested as $op) {
            $variantId = $op['variant_id'];
            if (!array_key_exists($variantId, $own)) {
                throw new WriteRejected(['variants: variant ' . $variantId . ' does not belong to product ' . $productId], $productId);
            }
            if (isset($taken[$variantId])) {
                throw new WriteRejected(['variants: variant ' . $variantId . ' is given twice'], $productId);
            }
            $taken[$variantId] = true;
            $sku = FieldRules::normalizeSku($op['sku']);
            $problem = $sku === '' ? 'must not be empty' : (mb_strlen($sku) > FieldRules::SKU_MAX ? 'must be at most ' . FieldRules::SKU_MAX . ' characters' : FieldRules::skuProblem($sku));
            if ($problem !== null) {
                throw new WriteRejected(['variants[' . $variantId . '].sku: ' . $problem], $productId);
            }
            if ($sku !== $own[$variantId]) {
                $changes[$variantId] = $sku;
            }
        }

        $newKeys = [];
        foreach ($changes as $variantId => $sku) {
            $key = mb_strtolower($sku);
            if (isset($newKeys[$key])) {
                throw new WriteRejected(['variants: sku "' . $sku . '" is given to two variants'], $productId);
            }
            $newKeys[$key] = true;
            $owner = $this->variantWithSku($sku, $variantId);
            if ($owner !== null) {
                throw new WriteRejected(['variants[' . $variantId . '].sku: sku "' . $sku . '" already belongs to variant ' . $owner], $productId);
            }
        }

        return $changes;
    }

    /**
     * Артикули в базі бувають із пробілами по краях, тому шукаємо за підрядком, а збіг після
     * нормалізації перевіряє PHP.
     */
    private function variantWithSku(string $sku, int $exceptVariantId): ?int
    {
        $select = $this->queryFactory->newSelect();
        $select->cols(['id', 'sku'])->from('__variants')->where('sku LIKE :sku')
            ->bindValue('sku', '%' . addcslashes($sku, '\\%_') . '%');
        $this->db->query($select);
        foreach ((array) $this->db->results() as $variant) {
            if ((int) $variant->id !== $exceptVariantId && mb_strtolower(FieldRules::normalizeSku((string) $variant->sku)) === mb_strtolower($sku)) {
                return (int) $variant->id;
            }
        }

        return null;
    }

    /** @param list<array{id: int, sku: string}> $variants */
    private function currentSku(array $variants, int $variantId): string
    {
        return (string) array_column($variants, 'sku', 'id')[$variantId];
    }

    /**
     * Той самий повний список, що в updateVariantItem: updateVariants видаляє варіанти, яких
     * у списку нема; для незмінених іде лише id.
     *
     * @param list<array{id: int, sku: string}> $variants
     * @param array<int, string> $skuChanges
     */
    private function writeSkus(object $product, array $variants, array $skuChanges): void
    {
        $list = [];
        foreach ($variants as $variant) {
            $list[] = (object) (array_key_exists($variant['id'], $skuChanges) ? ['id' => $variant['id'], 'sku' => $skuChanges[$variant['id']]] : ['id' => $variant['id']]);
        }
        $this->writer->writeVariants($product, $list);
    }

    /**
     * Помилки SQL ядро ковтає (лише лог), тож успіх визначає повторне читання; виняток відкочує елемент.
     *
     * @param list<int>|null $categoryIds
     * @param array<int, string> $skuChanges
     * @param array<int, string> $featuresToSet
     * @param list<int> $featuresToRemove
     */
    private function verify(int $productId, ?array $categoryIds, array $skuChanges, array $featuresToSet, array $featuresToRemove): void
    {
        $state = $this->writer->state($productId);
        $problems = [];
        if ($categoryIds !== null && $state['categories'] !== $categoryIds) {
            $problems[] = 'categories';
        }
        $skus = array_column($state['variants'], 'sku', 'id');
        foreach ($skuChanges as $variantId => $sku) {
            if (($skus[$variantId] ?? null) !== $sku) {
                $problems[] = 'variants[' . $variantId . '].sku';
            }
        }
        foreach ($featuresToSet as $featureId => $value) {
            $texts = array_map(TextField::matchKey(...), array_column($state['features'][$featureId] ?? [], 'value'));
            if ($texts !== [TextField::matchKey($value)]) {
                $problems[] = 'features[' . $featureId . ']';
            }
        }
        foreach ($featuresToRemove as $featureId) {
            if (($state['features'][$featureId] ?? []) !== []) {
                $problems[] = 'features[' . $featureId . ']';
            }
        }
        if ($problems !== []) {
            throw new WriteRejected(['write did not persist (' . implode(', ', $problems) . '); nothing was saved, see the shop log'], $productId);
        }
    }

    /**
     * Зливає значення властивості `from` у `to`: товари перев'язуються, `from` видаляється разом
     * з перекладами та аліасами (це робить сутність ядра).
     */
    public function mergeValues(int $index, int $fromId, int $toId, bool $dryRun): ItemResult
    {
        // Карта посадкових дорога й лише читає: рахуємо до іменованого локу, щоб його не тримати.
        $warning = $this->landingWarning($fromId);
        $result = $this->writer->atomic($index, fn(): ItemResult => $this->merge($index, $fromId, $toId, $dryRun, $warning), !$dryRun);

        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /** Перейменовує значення основною мовою; translit і переклади не змінюються. */
    public function renameValue(int $index, int $valueId, string $name, bool $dryRun): ItemResult
    {
        $result = $this->writer->atomic(
            $index,
            fn(): ItemResult => $this->inLanguage((int) $this->languages->getMainLanguage()->id, fn(): ItemResult => $this->rename($index, $valueId, $name, $dryRun)),
            !$dryRun,
        );

        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    private function merge(int $index, int $fromId, int $toId, bool $dryRun, ?string $warning): ItemResult
    {
        if ($fromId === $toId) {
            throw new WriteRejected(['to_value_id: must differ from from_value_id']);
        }
        $from = $this->value($fromId, 'from_value_id');
        $to = $this->value($toId, 'to_value_id');
        if ((int) $from->feature_id !== (int) $to->feature_id) {
            throw new WriteRejected(['to_value_id: both values must belong to the same feature (from_value_id is in feature ' . $from->feature_id . ', to_value_id in ' . $to->feature_id . ')']);
        }

        $productIds = $this->productIdsOf($fromId);
        $optionAliases = $this->optionAliasesOf($fromId);
        // Ключі для відновлення вручну йдуть першими: журнал обрізає довгі записи з кінця.
        $changes = [
            'from_value_id' => $fromId,
            'from_texts' => $this->textsOf($fromId),
            'products' => count($productIds),
            'products_total' => count($productIds),
            'product_ids' => array_slice($productIds, 0, self::UNDO_LIST_MAX),
            'translit' => ['from' => (string) $from->translit, 'to' => (string) $to->translit],
            'to_index' => ['from' => (int) $from->to_index, 'to' => (int) $to->to_index],
        ];
        $missing = $this->missingTranslations($fromId, $toId);
        if ($missing !== []) {
            $changes['missing_translations'] = $missing;
        }
        if ($optionAliases !== []) {
            $changes['dropped_option_aliases'] = count($optionAliases);
            $changes['deleted_option_aliases'] = array_slice($optionAliases, 0, self::UNDO_LIST_MAX);
        }
        $notes = $warning === null ? [] : [$warning];
        if ((int) $from->to_index === 1 && (int) $to->to_index === 0) {
            $notes[] = 'the surviving value is not indexed (to_index 0): filter pages of the surviving value are noindex, while the deleted value was indexed';
        }
        if ($notes !== []) {
            $changes['warning'] = implode('; ', $notes);
        }
        if ($dryRun) {
            return new ItemResult($index, ItemResult::DRY_RUN, $toId, [], $changes);
        }

        $this->relink($fromId, $toId);
        $this->entityFactory->get(FeaturesValuesEntity::class)->delete($fromId);
        $this->verifyMerged($fromId, $toId, $productIds);

        return new ItemResult($index, ItemResult::UPDATED, $toId, [], $changes);
    }

    private function rename(int $index, int $valueId, string $name, bool $dryRun): ItemResult
    {
        $value = $this->value($valueId, 'value_id');
        $current = (string) $value->value;
        if ($name === $current) {
            return new ItemResult($index, ItemResult::UNCHANGED, $valueId, [], []);
        }
        if ($this->otherValueWithText((int) $value->feature_id, $valueId, $name) !== null) {
            throw new WriteRejected(['rename_to: another value of the feature already has the text "' . $name . '"; merge them with from_value_id and to_value_id instead']);
        }
        $changes = ['value' => ['before' => $current, 'after' => $name]];
        if ($dryRun) {
            return new ItemResult($index, ItemResult::DRY_RUN, $valueId, [], $changes);
        }

        $this->entityFactory->get(FeaturesValuesEntity::class)->update($valueId, ['value' => $name]);
        $saved = $this->value($valueId, 'value_id');
        if ((string) $saved->value !== $name || (string) $saved->translit !== (string) $value->translit) {
            throw new WriteRejected(['write did not persist (value); nothing was saved, see the shop log']);
        }

        return new ItemResult($index, ItemResult::UPDATED, $valueId, [], $changes);
    }

    private function value(int $id, string $field): object
    {
        $value = $this->entityFactory->get(FeaturesValuesEntity::class)->get($id);

        return $value ?: throw new WriteRejected([$field . ': feature value ' . $id . ' not found']);
    }

    private function countLinks(int $valueId): int
    {
        $select = $this->queryFactory->newSelect();
        $select->cols(['COUNT(*) AS cnt'])->from('__products_features_values')->where('value_id = :id')->bindValue('id', $valueId);
        $this->db->query($select);

        return (int) $this->db->result('cnt');
    }

    /** @return list<array{alias_id: int, lang: string, value: string}> */
    private function optionAliasesOf(int $valueId): array
    {
        $select = $this->queryFactory->newSelect();
        $select->cols(['feature_alias_id', 'lang_id', 'value'])->from('__features_values_aliases_values')
            ->where('feature_value_id = :id')->orderBy(['feature_alias_id ASC', 'lang_id ASC'])->bindValue('id', $valueId);
        $this->db->query($select);
        $labels = $this->languageLabels();

        $rows = [];
        foreach ((array) $this->db->results() as $row) {
            $rows[] = ['alias_id' => (int) $row->feature_alias_id, 'lang' => $labels[(int) $row->lang_id] ?? (string) $row->lang_id, 'value' => (string) $row->value];
        }

        return $rows;
    }

    /** @return array<string, string> код мови => текст значення */
    private function textsOf(int $valueId): array
    {
        $select = $this->queryFactory->newSelect();
        $select->cols(['lang_id', 'value'])->from('__lang_features_values')->where('feature_value_id = :id')->orderBy(['lang_id ASC'])->bindValue('id', $valueId);
        $this->db->query($select);
        $labels = $this->languageLabels();

        $texts = [];
        foreach ((array) $this->db->results() as $row) {
            if (trim((string) $row->value) !== '') {
                $texts[$labels[(int) $row->lang_id] ?? (string) $row->lang_id] = (string) $row->value;
            }
        }

        return $texts;
    }

    /** @return array<int, string> */
    private function languageLabels(): array
    {
        $labels = [];
        foreach ((array) $this->languages->getAllLanguages() as $language) {
            $labels[(int) $language->id] = (string) $language->label;
        }

        return $labels;
    }

    /**
     * Переклади не копіюються автоматично: текст `from` міг бути гіршим за відсутній.
     *
     * @return list<string> коди мов, де `from` має переклад, а `to` ні
     */
    private function missingTranslations(int $fromId, int $toId): array
    {
        $select = $this->queryFactory->newSelect();
        $select->cols(['lang_id', 'feature_value_id', 'value'])->from('__lang_features_values')
            ->where('feature_value_id IN (:ids)')->bindValue('ids', [$fromId, $toId]);
        $this->db->query($select);

        $has = [$fromId => [], $toId => []];
        foreach ((array) $this->db->results() as $row) {
            if (trim((string) $row->value) !== '') {
                $has[(int) $row->feature_value_id][] = (int) $row->lang_id;
            }
        }
        $labels = $this->languageLabels();

        return array_values(array_map(
            static fn(int $langId): string => $labels[$langId] ?? (string) $langId,
            array_diff($has[$fromId], $has[$toId]),
        ));
    }

    /** @return list<int> */
    private function productIdsOf(int $valueId): array
    {
        $select = $this->queryFactory->newSelect();
        $select->cols(['product_id'])->from('__products_features_values')->where('value_id = :id')->bindValue('id', $valueId);
        $this->db->query($select);

        return array_map(intval(...), (array) $this->db->results('product_id'));
    }

    /** IGNORE пропускає товари, що вже мають `to`, тож дублів зв'язку не буде. */
    private function relink(int $fromId, int $toId): void
    {
        $sql = $this->queryFactory->newSqlQuery();
        $sql->setStatement('INSERT IGNORE INTO `__products_features_values` (`product_id`, `value_id`) SELECT `product_id`, :to FROM `__products_features_values` WHERE `value_id` = :from')
            ->bindValues(['from' => $fromId, 'to' => $toId]);
        $this->db->query($sql);
    }

    /**
     * Помилки SQL ядро ковтає (лише лог), тож успіх визначає повторне читання; виняток відкочує елемент.
     *
     * @param list<int> $productIds товари, що мали `from`
     */
    private function verifyMerged(int $fromId, int $toId, array $productIds): void
    {
        $stillThere = $this->entityFactory->get(FeaturesValuesEntity::class)->get($fromId) || $this->countLinks($fromId) > 0;
        $notLinked = array_diff($productIds, $this->productIdsOf($toId));
        if ($stillThere || $notLinked !== []) {
            throw new WriteRejected(['write did not persist (merge); nothing was saved, see the shop log']);
        }
    }

    /**
     * Той самий збіг, що в upsert: колація бази без регістру звужує вибірку, а точне порівняння
     * за matchKey робить PHP. Значення `exceptId` виключене, тож зміна регістру власного тексту дозволена.
     */
    private function otherValueWithText(int $featureId, int $exceptId, string $text): ?int
    {
        $plain = trim(TextField::plain($text));
        $select = $this->queryFactory->newSelect();
        $select->cols(['fv.id', 'lv.value'])->from('__features_values AS fv')
            ->join('INNER', '__lang_features_values AS lv', 'lv.feature_value_id = fv.id AND lv.lang_id = :lang')
            ->where('fv.feature_id = :feature')->where('fv.id != :except')->where('lv.value IN (:texts)')
            ->bindValues(['lang' => (int) $this->languages->getLangId(), 'feature' => $featureId, 'except' => $exceptId, 'texts' => array_values(array_unique([$plain, TextField::encodeQuotes($plain)]))]);
        $this->db->query($select);
        $needle = TextField::matchKey($text);
        foreach ((array) $this->db->results() as $row) {
            if (TextField::matchKey((string) $row->value) === $needle) {
                return (int) $row->id;
            }
        }

        return null;
    }

    /** Перевірка лише інформує: її збій ніколи не блокує злиття. */
    private function landingWarning(int $fromId): ?string
    {
        if ($this->landingUrls === null) {
            return null;
        }
        if ($this->landingCheckFailed) {
            return self::LANDING_UNAVAILABLE;
        }
        try {
            $from = $this->entityFactory->get(FeaturesValuesEntity::class)->get($fromId);
            $translit = (string) ($from->translit ?? '');
            if (!$from || $translit === '') {
                return null;
            }

            $select = $this->queryFactory->newSelect();
            $select->cols(['url'])->from('__features')
                ->where('id = :id AND index_with_brand = 1 AND in_filter = 1 AND visible = 1')->bindValue('id', (int) $from->feature_id);
            $this->db->query($select);
            $featureUrl = (string) $this->db->result('url');
            if ($featureUrl === '') {
                return null;
            }

            $this->landingCache ??= ($this->landingUrls)();
            $hits = LandingUrls::withValue($this->landingCache, $featureUrl, $translit);
        } catch (\Throwable $e) {
            $this->logger->warning('McpServer landing check failed: ' . $e::class . ': ' . $e->getMessage());
            $this->landingCheckFailed = true;

            return self::LANDING_UNAVAILABLE;
        }
        if ($hits === []) {
            return null;
        }
        $shown = array_slice($hits, 0, 5);

        return 'the brand + feature landing pages of the merged value will answer 404 (no redirect is made): '
            . implode(', ', $shown) . (count($hits) > count($shown) ? ' and ' . (count($hits) - count($shown)) . ' more' : '');
    }
}
