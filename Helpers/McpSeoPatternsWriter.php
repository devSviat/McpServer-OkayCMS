<?php

namespace Okay\Modules\Sviat\McpServer\Helpers;

use Okay\Core\Database;
use Okay\Core\EntityFactory;
use Okay\Core\Languages;
use Okay\Core\Modules\Extender\ExtenderFacade;
use Okay\Core\QueryFactory;
use Okay\Core\Settings;
use Okay\Entities\CategoriesEntity;
use Okay\Entities\FeaturesAliasesEntity;
use Okay\Entities\FeaturesAliasesValuesEntity;
use Okay\Entities\FeaturesEntity;
use Okay\Entities\FeaturesValuesAliasesValuesEntity;
use Okay\Entities\FeaturesValuesEntity;
use Okay\Entities\SEOFilterPatternsEntity;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ItemResult;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\SeoPlaceholders;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\WriteRejected;

/**
 * Пише SEO-шаблони тим самим шляхом, що й адмінка: через сутності, без скидання кешу
 * (адмінка його не чистить). Лок, транзакцію й перехоплення помилок дає McpCatalogWriter::atomic().
 */
class McpSeoPatternsWriter
{
    use RunsInLanguage;

    public const array FILTER_TYPES = ['brand', 'feature', 'brand_feature', 'feature_feature'];
    public const array ALIAS_OPS = ['alias', 'feature_value', 'option_value'];

    /** Унікальний індекс змінної покриває лише 100 перших символів. */
    public const int ALIAS_VARIABLE_MAX = 100;

    private const int UNDO_LIST_MAX = 500;

    public function __construct(
        EntityFactory $entityFactory,
        Languages $languages,
        private QueryFactory $queryFactory,
        private Database $db,
        private McpSeoPatternsReader $reader,
        private McpAuditHelper $audit,
        private McpCatalogWriter $catalogWriter,
        private Settings $settings,
    ) {
        $this->entityFactory = $entityFactory;
        $this->languages = $languages;
    }

    /**
     * Створює, змінює або видаляє шаблон фільтра за ключем. 0 у властивостях уже замінено на null.
     * Нове створюється з порожніми полями інших мов, видалення зачіпає всі мови.
     *
     * @param array{category_id: int, type: string, feature_id: int|null, second_feature_id: int|null} $key
     * @param array<string, string> $fields уже очищені поля lang-таблиці
     */
    public function setFilterPattern(int $index, array $key, ?int $langId, array $fields, bool $delete, bool $dryRun): ItemResult
    {
        $result = $this->catalogWriter->atomic($index, function () use ($index, $key, $langId, $fields, $delete, $dryRun): ItemResult {
            $this->knownLanguage($langId);

            return $this->inLanguage($langId, fn(): ItemResult => $this->setFilterPatternItem($index, $key, $fields, $delete, $dryRun));
        }, !$dryRun);
        $result = $this->withLanguage($result, $langId);

        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /**
     * @param array{category_id: int, type: string, feature_id: int|null, second_feature_id: int|null} $key
     * @param array<string, string> $fields
     */
    private function setFilterPatternItem(int $index, array $key, array $fields, bool $delete, bool $dryRun): ItemResult
    {
        $categoryId = $key['category_id'];
        if ($categoryId > 0 && empty($this->entityFactory->get(CategoriesEntity::class)->get($categoryId))) {
            throw new WriteRejected(['category_id: category ' . $categoryId . ' not found']);
        }

        $rows = $this->rowsByKey($key);
        if (count($rows) > 1) {
            throw new WriteRejected(['the database holds ' . count($rows) . ' patterns with this key (ids ' . implode(', ', $rows) . '); remove the duplicates in the admin first']);
        }
        $patternId = $rows[0] ?? null;

        if ($delete) {
            return $this->deletePattern($index, $patternId, $dryRun, $key);
        }

        $this->checkKey($key);
        if ($patternId === null) {
            $this->refuseReversedOrder($key);
        }

        $warning = $this->warnings($key, $fields);
        if ($patternId === null) {
            return $this->createPattern($index, $key, $fields, $warning, $dryRun);
        }

        return $this->updatePattern($index, $patternId, $fields, $warning, $dryRun);
    }

    /**
     * Змінює шаблон товарів категорії або (category_id 0) загальний шаблон мови. Поля, яких не передали,
     * лишаються як є; порожній рядок очищає поле.
     *
     * @param array<string, string> $fields уже очищені поля auto_*
     */
    public function setProductPattern(int $index, int $categoryId, ?int $langId, array $fields, bool $dryRun): ItemResult
    {
        $result = $this->catalogWriter->atomic($index, function () use ($index, $categoryId, $langId, $fields, $dryRun): ItemResult {
            $this->knownLanguage($langId);

            return $this->inLanguage($langId, fn(): ItemResult => $this->setProductPatternItem($index, $categoryId, $fields, $dryRun));
        }, !$dryRun);
        $result = $this->withLanguage($result, $langId);

        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /** @param array<string, string> $fields */
    private function setProductPatternItem(int $index, int $categoryId, array $fields, bool $dryRun): ItemResult
    {
        $categories = $this->entityFactory->get(CategoriesEntity::class);
        if ($categoryId > 0) {
            $categories->initCategories();
            if (empty($categories->get($categoryId))) {
                throw new WriteRejected(['category_id: category ' . $categoryId . ' not found']);
            }
        } elseif (!$this->defaultPatternRowExists()) {
            // Settings::update без жодного рядка копіює значення в усі мови, а не лише в поточну.
            throw new WriteRejected(['the general product pattern is not saved yet; save it once in the admin (SEO templates) before writing it here']);
        }

        $before = $this->currentProductFields($categoryId);
        $changed = array_filter($fields, static fn(string $value, string $field): bool => $value !== $before[$field], ARRAY_FILTER_USE_BOTH);
        if ($changed === []) {
            return new ItemResult($index, ItemResult::UNCHANGED, $categoryId > 0 ? $categoryId : null, [], []);
        }

        $changes = $this->audit->diff(array_intersect_key($before, $changed), $changed);
        $warning = $this->productWarnings($categoryId, $changed);
        $changes += $warning === [] ? [] : ['warning' => implode('; ', $warning)];
        $entityId = $categoryId > 0 ? $categoryId : null;
        if ($dryRun) {
            return new ItemResult($index, ItemResult::DRY_RUN, $entityId, [], $changes);
        }

        if ($categoryId > 0) {
            $categories->update($categoryId, $changed);
        } else {
            // Тип параметра Settings::update — string; масив адмінка теж зберігає через serialize().
            $this->settings->update('default_products_seo_pattern', serialize($changed + $this->reader->storedDefaultProductPattern(null)));
            $this->settings->initSettings();
        }
        $actual = $this->currentProductFields($categoryId);
        foreach ($changed as $field => $value) {
            if ($actual[$field] !== $value) {
                throw new WriteRejected([$field . ': the shop stored a different value than was sent; nothing was saved']);
            }
        }

        return new ItemResult($index, ItemResult::UPDATED, $entityId, [], $changes);
    }

    /** @return array<string, string> */
    private function currentProductFields(int $categoryId): array
    {
        if ($categoryId === 0) {
            $stored = $this->reader->storedDefaultProductPattern(null);
            $fields = [];
            foreach (McpSeoPatternsReader::PRODUCT_FIELDS as $field) {
                $fields[$field] = (string) ($stored[$field] ?? '');
            }

            return $fields;
        }

        $categories = $this->entityFactory->get(CategoriesEntity::class);
        $categories->initCategories();
        $category = $categories->get($categoryId);
        $fields = [];
        foreach (McpSeoPatternsReader::PRODUCT_FIELDS as $field) {
            $fields[$field] = (string) ($category->{$field} ?? '');
        }

        return $fields;
    }

    private function defaultPatternRowExists(): bool
    {
        $select = $this->queryFactory->newSelect();
        $select->cols(['COUNT(*) AS cnt'])->from('__settings_lang')->where('param = :param')->bindValue('param', 'default_products_seo_pattern');
        $this->db->query($select);

        return (int) $this->db->result('cnt') > 0;
    }

    /**
     * @param array<string, string> $fields
     * @return list<string>
     */
    private function productWarnings(int $categoryId, array $fields): array
    {
        $aliasVariables = $this->reader->aliasVariables();
        $autoIds = $this->reader->featureAutoIds();
        $unknown = [];
        foreach ($fields as $text) {
            foreach (SeoPlaceholders::unknown($text, 'product', $aliasVariables, $autoIds) as $placeholder) {
                $unknown[$placeholder] = $placeholder;
            }
        }

        $warning = [];
        if ($categoryId === 0) {
            $warning[] = 'this is the general pattern: it applies to up to ' . $this->productsUnderDefault(array_keys($fields)) . ' visible products in categories where neither the category nor its ancestors set the field';
        }
        if ($unknown !== []) {
            $warning[] = 'unknown placeholder(s) ' . implode(', ', $unknown) . ': the storefront drops them unless a module adds them; see "placeholders" of okay_seo_patterns_get';
        }

        return $warning;
    }

    /**
     * Верхня межа: власна анотація чи опис товару не віднімаються. Рахуються товари, чия категорія
     * не має поля ні в собі, ні в предках, у будь-якому з змінюваних полів.
     *
     * @param list<string> $fieldNames
     */
    private function productsUnderDefault(array $fieldNames): int
    {
        $categories = $this->entityFactory->get(CategoriesEntity::class);
        $categories->initCategories();
        $open = [];
        foreach ((array) $categories->find() as $category) {
            foreach ($fieldNames as $field) {
                $covered = false;
                foreach ((array) $category->path as $ancestor) {
                    if (!empty($ancestor->{$field})) {
                        $covered = true;
                        break;
                    }
                }
                if (!$covered) {
                    $open[] = (int) $category->id;
                    break;
                }
            }
        }
        if ($open === []) {
            return 0;
        }

        $query = $this->queryFactory->newSqlQuery();
        $query->setStatement(
            'SELECT COUNT(DISTINCT p.id) AS cnt FROM __products AS p JOIN __products_categories AS pc ON pc.product_id = p.id '
            . 'WHERE p.visible = 1 AND pc.category_id IN (' . implode(',', $open) . ')'
        );
        $this->db->query($query);

        return (int) $this->db->result('cnt');
    }

    /**
     * Пише відмінок, аліас властивості або аліас значення. Поля вже очищені й перевірені за формою інструментом.
     *
     * @param array<string, mixed> $item
     *   alias: id|variable, name, delete, confirm_variable;
     *   feature_value: feature_id, alias_id, value;
     *   option_value: feature_value_id, alias_id, value
     */
    public function setAlias(int $index, string $op, array $item, ?int $langId, bool $dryRun): ItemResult
    {
        $result = $this->catalogWriter->atomic($index, function () use ($index, $op, $item, $langId, $dryRun): ItemResult {
            $this->knownLanguage($langId);

            return $this->inLanguage($langId, fn(): ItemResult => match ($op) {
                'alias' => $this->setCase($index, $item, $dryRun),
                'feature_value' => $this->setFeatureAlias($index, $item, $dryRun),
                'option_value' => $this->setOptionAlias($index, $item, $dryRun),
                default => throw new WriteRejected(['op: must be one of ' . implode(', ', self::ALIAS_OPS)]),
            });
        }, !$dryRun);
        $result = $this->withLanguage($result, $langId);

        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /** @param array<string, mixed> $item */
    private function setCase(int $index, array $item, bool $dryRun): ItemResult
    {
        $id = $item['id'] ?? null;
        $variable = $item['variable'] ?? null;
        $existing = null;
        if ($id !== null) {
            $existing = $this->caseById((int) $id) ?? throw new WriteRejected(['id: case ' . $id . ' not found']);
        } elseif (!empty($item['delete'])) {
            $existing = $this->caseByVariable((string) $variable) ?? throw new WriteRejected(['variable: no case with this variable']);
        }

        if (!empty($item['delete'])) {
            return $this->deleteCase($index, $existing, (string) ($item['confirm_variable'] ?? ''), $dryRun);
        }
        if ($existing === null) {
            return $this->createCase($index, (string) $item['name'], $variable === null ? null : (string) $variable, $dryRun);
        }
        if ($variable !== null && $variable !== (string) $existing->variable) {
            throw new WriteRejected(['variable: the variable of an existing case cannot be changed (it is ' . $existing->variable . ')']);
        }

        return $this->renameCase($index, $existing, (string) $item['name'], $dryRun);
    }

    private function createCase(int $index, string $name, ?string $variable, bool $dryRun): ItemResult
    {
        if ($variable !== null) {
            if (preg_match('/^[a-z0-9_]+$/', $variable) !== 1 || strlen($variable) > self::ALIAS_VARIABLE_MAX) {
                throw new WriteRejected(['variable: only a-z, 0-9 and _, 1 to ' . self::ALIAS_VARIABLE_MAX . ' characters']);
            }
            if ($this->caseByVariable($variable) !== null) {
                throw new WriteRejected(['variable: "' . $variable . '" is already taken']);
            }
        }

        // Сутність сама добирає вільну змінну з назви, тож і попередній перегляд проходить через add():
        // dry_run відкочує транзакцію.
        $entity = $this->entityFactory->get(FeaturesAliasesEntity::class);
        $id = (int) $entity->add($variable === null ? ['name' => $name] : ['name' => $name, 'variable' => $variable]);
        $created = $id > 0 ? $this->caseById($id) : null;
        if ($created === null) {
            throw new WriteRejected(['the shop did not create the case']);
        }
        $final = (string) $created->variable;
        if (preg_match('/^[a-z0-9_]+$/', $final) !== 1 || strlen($final) > self::ALIAS_VARIABLE_MAX) {
            throw new WriteRejected(['variable: the shop generated "' . $final . '" from the name, which is unusable; pass "variable" explicitly']);
        }
        if ((string) $created->name !== $name) {
            throw new WriteRejected(['name: the shop stored a different value than was sent; nothing was saved']);
        }

        $changes = $this->audit->diff([], ['variable' => $final, 'name' => $name]);

        return $dryRun
            ? new ItemResult($index, ItemResult::DRY_RUN, null, [], $changes)
            : new ItemResult($index, ItemResult::CREATED, $id, [], $changes);
    }

    private function renameCase(int $index, object $existing, string $name, bool $dryRun): ItemResult
    {
        $id = (int) $existing->id;
        if ((string) $existing->name === $name) {
            return new ItemResult($index, ItemResult::UNCHANGED, $id, [], []);
        }
        $changes = ['variable' => (string) $existing->variable] + $this->audit->diff(['name' => (string) $existing->name], ['name' => $name]);
        if ($dryRun) {
            return new ItemResult($index, ItemResult::DRY_RUN, $id, [], $changes);
        }

        $this->entityFactory->get(FeaturesAliasesEntity::class)->update($id, ['name' => $name]);
        if ((string) ($this->caseById($id)->name ?? '') !== $name) {
            throw new WriteRejected(['name: the shop stored a different value than was sent; nothing was saved']);
        }

        return new ItemResult($index, ItemResult::UPDATED, $id, [], $changes);
    }

    private function deleteCase(int $index, object $existing, string $confirmVariable, bool $dryRun): ItemResult
    {
        $id = (int) $existing->id;
        $variable = (string) $existing->variable;
        if ($confirmVariable !== $variable) {
            throw new WriteRejected(['confirm_variable: deleting a case also deletes its values in all languages; pass confirm_variable "' . $variable . '"']);
        }

        $featureRows = $this->aliasRowIds('__features_aliases_values', 'feature_alias_id', $id);
        $optionRows = $this->countRows('__features_values_aliases_values', 'feature_alias_id', $id);
        $optionValues = $this->optionValuesOf($id);
        $changes = [
            'alias_id' => $id,
            'variable' => $variable,
            'names' => $this->caseNames($id),
            'feature_values_deleted' => $this->featureValuesOf($featureRows),
            'option_values_deleted' => array_slice($optionValues, 0, self::UNDO_LIST_MAX),
        ] + $this->audit->diff(['variable' => $variable, 'name' => (string) $existing->name], [])
            + ['feature_values_removed' => count($featureRows), 'option_values_removed' => $optionRows];
        if ($dryRun) {
            return new ItemResult($index, ItemResult::DRY_RUN, $id, [], $changes);
        }

        // Сутність відмінка чистить аліаси значень і мовні рядки, але не аліаси властивостей (адмінка видаляє їх окремо).
        if ($featureRows !== []) {
            $this->entityFactory->get(FeaturesAliasesValuesEntity::class)->delete($featureRows);
        }
        $this->entityFactory->get(FeaturesAliasesEntity::class)->delete($id);
        if ($this->caseById($id) !== null
            || $this->aliasRowIds('__features_aliases_values', 'feature_alias_id', $id) !== []
            || $this->countRows('__features_values_aliases_values', 'feature_alias_id', $id) > 0) {
            throw new WriteRejected(['the shop did not delete the case with its values; nothing was saved']);
        }

        return new ItemResult($index, ItemResult::DELETED, $id, [], $changes);
    }

    /** @param array<string, mixed> $item */
    private function setFeatureAlias(int $index, array $item, bool $dryRun): ItemResult
    {
        $featureId = (int) $item['feature_id'];
        $aliasId = (int) $item['alias_id'];
        $value = (string) $item['value'];
        if (empty($this->entityFactory->get(FeaturesEntity::class)->get($featureId))) {
            throw new WriteRejected(['feature_id: feature ' . $featureId . ' not found']);
        }
        $alias = $this->caseById($aliasId) ?? throw new WriteRejected(['alias_id: case ' . $aliasId . ' not found']);

        $rows = $this->featureAliasRowIds($featureId, $aliasId);
        if (count($rows) > 1) {
            throw new WriteRejected(['the database holds ' . count($rows) . ' rows for this feature and case (ids ' . implode(', ', $rows) . '); remove the duplicates in the admin first']);
        }
        $rowId = $rows[0] ?? null;
        $values = $this->entityFactory->get(FeaturesAliasesValuesEntity::class);
        $before = $rowId === null ? '' : $this->featureAliasValue($rowId);
        $changes = ['variable' => (string) $alias->variable];

        if ($rowId === null && $value === '') {
            return new ItemResult($index, ItemResult::UNCHANGED, null, [], []);
        }
        $remove = $rowId !== null && $value === '' && $this->otherLanguageValues($rowId) === 0;
        if ($rowId !== null && !$remove && $before === $value) {
            return new ItemResult($index, ItemResult::UNCHANGED, $rowId, [], []);
        }

        $changes += $this->audit->diff(['value' => $before], ['value' => $value]);
        if ($remove) {
            $changes['row'] = 'removed: the value is empty in all languages';
        }
        if ($dryRun) {
            return new ItemResult($index, ItemResult::DRY_RUN, $rowId, [], $changes);
        }

        if ($remove) {
            $values->delete($rowId);
            if ($this->featureAliasRowIds($featureId, $aliasId) !== []) {
                throw new WriteRejected(['the shop did not delete the row; nothing was saved']);
            }

            return new ItemResult($index, ItemResult::DELETED, $rowId, [], $changes);
        }

        $status = ItemResult::UPDATED;
        if ($rowId === null) {
            // add() копіює мовні поля в усі мови, тож рядок додається без значення, а значення пишеться лише в поточну.
            $rowId = (int) $values->add(['feature_id' => $featureId, 'feature_alias_id' => $aliasId]);
            if ($rowId <= 0) {
                throw new WriteRejected(['the shop did not create the alias']);
            }
            $status = ItemResult::CREATED;
        }
        $values->update($rowId, ['value' => $value]);
        if ($this->featureAliasValue($rowId) !== $value) {
            throw new WriteRejected(['value: the shop stored a different value than was sent; nothing was saved']);
        }

        return new ItemResult($index, $status, $rowId, [], $changes);
    }

    /** @param array<string, mixed> $item */
    private function setOptionAlias(int $index, array $item, bool $dryRun): ItemResult
    {
        $valueId = (int) $item['feature_value_id'];
        $aliasId = (int) $item['alias_id'];
        $value = (string) $item['value'];
        $featureValue = $this->entityFactory->get(FeaturesValuesEntity::class)->get($valueId);
        if (empty($featureValue)) {
            throw new WriteRejected(['feature_value_id: feature value ' . $valueId . ' not found']);
        }
        $alias = $this->caseById($aliasId) ?? throw new WriteRejected(['alias_id: case ' . $aliasId . ' not found']);

        $langId = (int) $this->languages->getLangId();
        $stored = $this->optionAliasValues($valueId, $aliasId, $langId);
        $before = $stored[0] ?? '';
        $changes = ['variable' => (string) $alias->variable];

        if ($stored === [] && $value === '') {
            return new ItemResult($index, ItemResult::UNCHANGED, $valueId, [], []);
        }
        if ($stored !== [] && $value !== '' && $stored === [$value]) {
            return new ItemResult($index, ItemResult::UNCHANGED, $valueId, [], []);
        }

        $status = match (true) {
            $value === '' => ItemResult::DELETED,
            $stored === [] => ItemResult::CREATED,
            default => ItemResult::UPDATED,
        };
        $changes += $this->audit->diff(['value' => $before], ['value' => $value]);
        if ($dryRun) {
            return new ItemResult($index, ItemResult::DRY_RUN, $valueId, [], $changes);
        }

        // Сутність не має update і delete, тож, як адмінка, рядок мови видаляється й додається наново.
        $delete = $this->queryFactory->newDelete();
        $delete->from(FeaturesValuesAliasesValuesEntity::getTable())
            ->where('feature_value_id = :feature_value_id AND feature_alias_id = :feature_alias_id AND lang_id = :lang_id')
            ->bindValues(['feature_value_id' => $valueId, 'feature_alias_id' => $aliasId, 'lang_id' => $langId]);
        $this->db->query($delete);

        if ($value !== '') {
            $row = new \stdClass();
            $row->feature_value_id = $valueId;
            $row->feature_alias_id = $aliasId;
            $row->feature_id = (int) $featureValue->feature_id;
            $row->lang_id = $langId;
            $row->value = $value;
            $this->entityFactory->get(FeaturesValuesAliasesValuesEntity::class)->add($row);
        }
        if ($this->optionAliasValues($valueId, $aliasId, $langId) !== ($value === '' ? [] : [$value])) {
            throw new WriteRejected(['value: the shop stored a different value than was sent; nothing was saved']);
        }

        return new ItemResult($index, $status, $valueId, [], $changes);
    }

    /** Сутність шукає за поточною мовою, тож викликається лише всередині inLanguage(). */
    private function caseById(int $id): ?object
    {
        $found = $this->entityFactory->get(FeaturesAliasesEntity::class)->get($id);

        return empty($found) ? null : $found;
    }

    private function caseByVariable(string $variable): ?object
    {
        $found = $this->entityFactory->get(FeaturesAliasesEntity::class)->get($variable);

        return empty($found) ? null : $found;
    }

    /** @return list<int> */
    private function aliasRowIds(string $table, string $column, int $aliasId): array
    {
        $select = $this->queryFactory->newSelect();
        $select->cols(['id'])->from($table)->where($column . ' = :alias_id')->orderBy(['id ASC'])->bindValue('alias_id', $aliasId);
        $this->db->query($select);

        return array_map(intval(...), (array) $this->db->results('id'));
    }

    private function countRows(string $table, string $column, int $aliasId): int
    {
        $select = $this->queryFactory->newSelect();
        $select->cols(['COUNT(*) AS cnt'])->from($table)->where($column . ' = :alias_id')->bindValue('alias_id', $aliasId);
        $this->db->query($select);

        return (int) $this->db->result('cnt');
    }

    /** @return list<int> */
    private function featureAliasRowIds(int $featureId, int $aliasId): array
    {
        $select = $this->queryFactory->newSelect();
        $select->cols(['id'])->from('__features_aliases_values')
            ->where('feature_id = :feature_id AND feature_alias_id = :feature_alias_id')
            ->orderBy(['id ASC'])
            ->bindValues(['feature_id' => $featureId, 'feature_alias_id' => $aliasId]);
        $this->db->query($select);

        return array_map(intval(...), (array) $this->db->results('id'));
    }

    /** @return array<string, array<string, string>> код мови => поля шаблону */
    private function patternLanguages(int $patternId): array
    {
        $select = $this->queryFactory->newSelect();
        $select->cols(['lang_id', ...McpSeoPatternsReader::FILTER_FIELDS])->from('__lang_seo_filter_patterns')
            ->where('seo_filter_pattern_id = :id')->orderBy(['lang_id ASC'])->bindValue('id', $patternId);
        $this->db->query($select);
        $labels = $this->languageLabels();

        $languages = [];
        foreach ((array) $this->db->results() as $row) {
            $fields = [];
            foreach (McpSeoPatternsReader::FILTER_FIELDS as $field) {
                $fields[$field] = (string) ($row->{$field} ?? '');
            }
            $languages[$labels[(int) $row->lang_id] ?? (string) $row->lang_id] = $fields;
        }

        return $languages;
    }

    /** @return array<string, string> код мови => назва відмінка */
    private function caseNames(int $aliasId): array
    {
        $select = $this->queryFactory->newSelect();
        $select->cols(['lang_id', 'name'])->from('__lang_features_aliases')->where('feature_alias_id = :id')->orderBy(['lang_id ASC'])->bindValue('id', $aliasId);
        $this->db->query($select);
        $labels = $this->languageLabels();

        $names = [];
        foreach ((array) $this->db->results() as $row) {
            $names[$labels[(int) $row->lang_id] ?? (string) $row->lang_id] = (string) $row->name;
        }

        return $names;
    }

    /**
     * @param list<int> $rowIds
     * @return list<array{feature_id: int, values: array<string, string>}>
     */
    private function featureValuesOf(array $rowIds): array
    {
        if ($rowIds === []) {
            return [];
        }
        $select = $this->queryFactory->newSelect();
        $select->cols(['id', 'feature_id'])->from('__features_aliases_values')->where('id IN (:ids)')->orderBy(['id ASC'])->bindValue('ids', $rowIds);
        $this->db->query($select);
        $features = [];
        foreach ((array) $this->db->results() as $row) {
            $features[(int) $row->id] = (int) $row->feature_id;
        }

        $select = $this->queryFactory->newSelect();
        $select->cols(['feature_alias_value_id', 'lang_id', 'value'])->from('__lang_features_aliases_values')
            ->where('feature_alias_value_id IN (:ids)')->orderBy(['lang_id ASC'])->bindValue('ids', $rowIds);
        $this->db->query($select);
        $labels = $this->languageLabels();
        $texts = [];
        foreach ((array) $this->db->results() as $row) {
            $texts[(int) $row->feature_alias_value_id][$labels[(int) $row->lang_id] ?? (string) $row->lang_id] = (string) $row->value;
        }

        $rows = [];
        foreach ($features as $rowId => $featureId) {
            $rows[] = ['feature_id' => $featureId, 'values' => $texts[$rowId] ?? []];
        }

        return array_slice($rows, 0, self::UNDO_LIST_MAX);
    }

    /** @return list<array{feature_value_id: int, feature_id: int, lang: string, value: string}> */
    private function optionValuesOf(int $aliasId): array
    {
        $select = $this->queryFactory->newSelect();
        $select->cols(['feature_value_id', 'feature_id', 'lang_id', 'value'])->from('__features_values_aliases_values')
            ->where('feature_alias_id = :id')->orderBy(['feature_value_id ASC', 'lang_id ASC'])->bindValue('id', $aliasId)->limit(self::UNDO_LIST_MAX);
        $this->db->query($select);
        $labels = $this->languageLabels();

        $rows = [];
        foreach ((array) $this->db->results() as $row) {
            $rows[] = [
                'feature_value_id' => (int) $row->feature_value_id,
                'feature_id' => (int) $row->feature_id,
                'lang' => $labels[(int) $row->lang_id] ?? (string) $row->lang_id,
                'value' => (string) $row->value,
            ];
        }

        return $rows;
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

    /** Усі записи пишуться однією мовою; без неї журнал не показує, у який переклад пішла зміна. */
    private function withLanguage(ItemResult $result, ?int $langId): ItemResult
    {
        if ($result->changes === []) {
            return $result;
        }
        $id = $langId ?? (int) $this->languages->getLangId();

        return new ItemResult($result->index, $result->status, $result->productId, $result->errors, $result->changes + ['lang' => $this->languageLabels()[$id] ?? (string) $id]);
    }

    /** get() сутності додає колонку з джойну, якого сам не робить, тож читаємо через findOne(). */
    private function featureAliasValue(int $rowId): string
    {
        $row = $this->entityFactory->get(FeaturesAliasesValuesEntity::class)->findOne(['id' => $rowId]);

        return (string) ($row->value ?? '');
    }

    /** Непорожні значення рядка в мовах, крім поточної. */
    private function otherLanguageValues(int $rowId): int
    {
        $select = $this->queryFactory->newSelect();
        $select->cols(['COUNT(*) AS cnt'])->from('__lang_features_aliases_values')
            ->where('feature_alias_value_id = :row_id AND lang_id <> :lang_id AND value <> \'\'')
            ->bindValues(['row_id' => $rowId, 'lang_id' => (int) $this->languages->getLangId()]);
        $this->db->query($select);

        return (int) $this->db->result('cnt');
    }

    /** @return list<string> */
    private function optionAliasValues(int $valueId, int $aliasId, int $langId): array
    {
        $select = $this->queryFactory->newSelect();
        $select->cols(['value'])->from(FeaturesValuesAliasesValuesEntity::getTable())
            ->where('feature_value_id = :feature_value_id AND feature_alias_id = :feature_alias_id AND lang_id = :lang_id')
            ->bindValues(['feature_value_id' => $valueId, 'feature_alias_id' => $aliasId, 'lang_id' => $langId]);
        $this->db->query($select);

        return array_map(strval(...), array_values((array) $this->db->results('value')));
    }

    /**
     * @param array{category_id: int, type: string, feature_id: int|null, second_feature_id: int|null} $key
     */
    private function deletePattern(int $index, ?int $patternId, bool $dryRun, array $key): ItemResult
    {
        if ($patternId === null) {
            throw new WriteRejected(['no filter pattern with this key']);
        }
        $before = $this->currentFields($patternId);
        // Ключ і тексти всіх мов потрібні, щоб відновити видалений шаблон вручну.
        $changes = ['key' => $key, 'languages' => $this->patternLanguages($patternId)] + $this->audit->diff($before, []);
        $warning = $this->scopeWarning($key);
        $changes += $warning === [] ? [] : ['warning' => implode('; ', $warning)];
        if ($dryRun) {
            return new ItemResult($index, ItemResult::DRY_RUN, $patternId, [], $changes);
        }

        $this->entityFactory->get(SEOFilterPatternsEntity::class)->delete($patternId);
        if ($this->rowsByKey($key) !== []) {
            throw new WriteRejected(['the shop did not delete the pattern'], $patternId);
        }

        return new ItemResult($index, ItemResult::DELETED, $patternId, [], $changes);
    }

    /**
     * @param array{category_id: int, type: string, feature_id: int|null, second_feature_id: int|null} $key
     * @param array<string, string> $fields
     * @param list<string> $warning
     */
    private function createPattern(int $index, array $key, array $fields, array $warning, bool $dryRun): ItemResult
    {
        $emptyLanguages = $this->otherLanguageCodes();
        $changes = $this->audit->diff([], $fields) + $this->noteChanges($warning, $emptyLanguages);
        if ($dryRun) {
            return new ItemResult($index, ItemResult::DRY_RUN, null, [], $changes);
        }

        // add() копіює мовні поля в усі мови, тож рядок додається без них, а поля пишуться лише в поточну.
        $patternId = (int) $this->entityFactory->get(SEOFilterPatternsEntity::class)->add($key);
        if ($patternId <= 0) {
            throw new WriteRejected(['the shop did not create the pattern']);
        }
        $this->entityFactory->get(SEOFilterPatternsEntity::class)->update($patternId, $fields);
        $this->verify($patternId, $fields);

        return new ItemResult($index, ItemResult::CREATED, $patternId, [], $changes);
    }

    /**
     * @param array<string, string> $fields
     * @param list<string> $warning
     */
    private function updatePattern(int $index, int $patternId, array $fields, array $warning, bool $dryRun): ItemResult
    {
        $before = $this->currentFields($patternId);
        $changed = array_filter($fields, static fn(string $value, string $field): bool => $value !== ($before[$field] ?? ''), ARRAY_FILTER_USE_BOTH);
        if ($changed === []) {
            return new ItemResult($index, ItemResult::UNCHANGED, $patternId, [], []);
        }

        $changes = $this->audit->diff(array_intersect_key($before, $changed), $changed) + $this->noteChanges($warning, []);
        if ($dryRun) {
            return new ItemResult($index, ItemResult::DRY_RUN, $patternId, [], $changes);
        }

        $this->entityFactory->get(SEOFilterPatternsEntity::class)->update($patternId, $changed);
        $this->verify($patternId, $changed);

        return new ItemResult($index, ItemResult::UPDATED, $patternId, [], $changes);
    }

    /**
     * Шаблон з порожнім ключем — «будь-яка властивість», тож зберігається NULL, а шукається
     * null-safe порівнянням: Entity::find не вміє IS NULL.
     *
     * @param array{category_id: int, type: string, feature_id: int|null, second_feature_id: int|null} $key
     * @return list<int>
     */
    private function rowsByKey(array $key): array
    {
        $select = $this->queryFactory->newSelect();
        $select->cols(['p.id'])
            ->from('__seo_filter_patterns AS p')
            ->where('p.category_id = :category_id')
            ->where('p.type = :type')
            ->where('p.feature_id <=> :feature_id')
            ->where('p.second_feature_id <=> :second_feature_id')
            ->orderBy(['p.id ASC'])
            ->bindValues($key);
        $this->db->query($select);

        return array_map(intval(...), (array) $this->db->results('id'));
    }

    /**
     * Вітрина шукає пару (A, B) в обох порядках, але порядок визначає, яка властивість стане
     * {$feature_name}, а яка {$feature_name_2}: тихо переписати його не можна.
     *
     * @param array{category_id: int, type: string, feature_id: int|null, second_feature_id: int|null} $key
     */
    private function refuseReversedOrder(array $key): void
    {
        if ($key['type'] !== 'feature_feature' || $key['feature_id'] === null || $key['second_feature_id'] === null) {
            return;
        }
        $reversed = $this->rowsByKey(['feature_id' => $key['second_feature_id'], 'second_feature_id' => $key['feature_id']] + $key);
        if ($reversed === []) {
            return;
        }

        $names = $this->featureNames([$key['feature_id'], $key['second_feature_id']]);
        $first = $key['second_feature_id'];
        $second = $key['feature_id'];
        throw new WriteRejected([
            'the pattern already exists with the features in the reverse order (pattern ' . $reversed[0] . '); the order decides which one is {$feature_name} and which {$feature_name_2}. '
            . 'Pass feature_id ' . $first . ' (' . ($names[$first] ?? '?') . ') and second_feature_id ' . $second . ' (' . ($names[$second] ?? '?') . ')',
        ], $reversed[0]);
    }

    /**
     * @param array{category_id: int, type: string, feature_id: int|null, second_feature_id: int|null} $key
     */
    private function checkKey(array $key): void
    {
        $type = $key['type'];
        $first = $key['feature_id'];
        $second = $key['second_feature_id'];
        if (!in_array($type, self::FILTER_TYPES, true)) {
            throw new WriteRejected(['type: must be one of ' . implode(', ', self::FILTER_TYPES)]);
        }
        if ($type === 'brand' && ($first !== null || $second !== null)) {
            throw new WriteRejected(['type brand takes no features; drop feature_id and second_feature_id']);
        }
        if ($type !== 'feature_feature' && $second !== null) {
            throw new WriteRejected(['second_feature_id: only the type feature_feature takes a second feature']);
        }
        if ($second !== null && $first === null) {
            throw new WriteRejected(['second_feature_id: needs feature_id as well']);
        }
        if ($first !== null && $first === $second) {
            throw new WriteRejected(['second_feature_id: must differ from feature_id']);
        }

        $ids = array_values(array_filter([$first, $second], static fn(?int $id): bool => $id !== null));
        if ($ids === []) {
            return;
        }
        $filter = ['id' => $ids, 'in_filter' => 1, 'limit' => count($ids)];
        if ($key['category_id'] > 0) {
            $filter['category_id'] = $key['category_id'];
        }
        $found = array_map(intval(...), (array) $this->entityFactory->get(FeaturesEntity::class)->cols(['id'])->find($filter));
        foreach ($ids as $id) {
            if (!in_array($id, $found, true)) {
                throw new WriteRejected([
                    'feature ' . $id . ' is unknown, is not shown in the filter (in_filter)' . ($key['category_id'] > 0 ? ' or is not linked to category ' . $key['category_id'] : ''),
                ]);
            }
        }
    }

    /**
     * Попередження не блокують запис: модулі додають свої підстановки через Extender на getParts.
     *
     * @param array{category_id: int, type: string, feature_id: int|null, second_feature_id: int|null} $key
     * @param array<string, string> $fields
     * @return list<string>
     */
    private function warnings(array $key, array $fields): array
    {
        $aliasVariables = $this->reader->aliasVariables();
        $unknown = [];
        foreach ($fields as $text) {
            foreach (SeoPlaceholders::unknown($text, 'filter', $aliasVariables, []) as $placeholder) {
                $unknown[$placeholder] = $placeholder;
            }
        }

        $warning = $this->scopeWarning($key);
        if ($unknown !== []) {
            $warning[] = 'unknown placeholder(s) ' . implode(', ', $unknown) . ': the storefront drops them unless a module adds them; see "placeholders" of okay_seo_patterns_get';
        }

        return $warning;
    }

    /**
     * Верхня межа: видимі категорії без власного шаблону з цим ключем.
     *
     * @param array{category_id: int, type: string, feature_id: int|null, second_feature_id: int|null} $key
     * @return list<string>
     */
    private function scopeWarning(array $key): array
    {
        if ($key['category_id'] !== 0) {
            return [];
        }
        // Aura Select проквотував би ідентифікатори підзапиту й зламав його, тож запит сирий.
        $query = $this->queryFactory->newSqlQuery();
        $query->setStatement(
            'SELECT COUNT(*) AS cnt FROM __categories AS c WHERE c.visible = 1 AND NOT EXISTS ('
            . 'SELECT 1 FROM __seo_filter_patterns AS p WHERE p.category_id = c.id AND p.type = :type '
            . 'AND p.feature_id <=> :feature_id AND p.second_feature_id <=> :second_feature_id)'
        );
        $query->bindValues(['type' => $key['type'], 'feature_id' => $key['feature_id'], 'second_feature_id' => $key['second_feature_id']]);
        $this->db->query($query);

        return ['this is the general pattern: it applies to up to ' . (int) $this->db->result('cnt') . ' visible categories without their own pattern with this key'];
    }

    /**
     * @param list<string> $warning
     * @param list<string> $emptyLanguages
     * @return array<string, mixed>
     */
    private function noteChanges(array $warning, array $emptyLanguages): array
    {
        $notes = [];
        if ($warning !== []) {
            $notes['warning'] = implode('; ', $warning);
        }
        if ($emptyLanguages !== []) {
            $notes['empty_languages'] = $emptyLanguages;
        }

        return $notes;
    }

    /**
     * Порожнє поле на вітрині означає «шаблону немає», тож у цих мовах сторінка візьме автоматичні meta.
     *
     * @return list<string>
     */
    private function otherLanguageCodes(): array
    {
        $current = $this->languages->getLangId();
        $codes = [];
        foreach ($this->languages->getAllLanguages() as $language) {
            if ((int) $language->id !== (int) $current) {
                $codes[] = (string) $language->label;
            }
        }

        return $codes;
    }

    /** @return array<string, string> */
    private function currentFields(int $patternId): array
    {
        $row = $this->entityFactory->get(SEOFilterPatternsEntity::class)->get($patternId);
        $fields = [];
        foreach (McpSeoPatternsReader::FILTER_FIELDS as $field) {
            $fields[$field] = (string) ($row->{$field} ?? '');
        }

        return $fields;
    }

    /** @param array<string, string> $expected */
    private function verify(int $patternId, array $expected): void
    {
        $actual = $this->currentFields($patternId);
        foreach ($expected as $field => $value) {
            if ($actual[$field] !== $value) {
                throw new WriteRejected([$field . ': the shop stored a different value than was sent; nothing was saved'], $patternId);
            }
        }
    }

    /**
     * @param list<int> $featureIds
     * @return array<int, string>
     */
    private function featureNames(array $featureIds): array
    {
        $names = [];
        foreach ((array) $this->entityFactory->get(FeaturesEntity::class)->cols(['id', 'name'])->find(['id' => $featureIds]) as $feature) {
            $names[(int) $feature->id] = (string) $feature->name;
        }

        return $names;
    }

    /** Languages::setLangId() мовчки підставив би основну мову. */
    private function knownLanguage(?int $langId): void
    {
        if ($langId === null) {
            return;
        }
        foreach ($this->languages->getAllLanguages() as $language) {
            if ((int) $language->id === $langId) {
                return;
            }
        }

        throw new WriteRejected(['lang: unknown language id ' . $langId]);
    }

    private function resetLanguageCaches(): void
    {
        $this->entityFactory->get(CategoriesEntity::class)->initCategories();
        $this->settings->initSettings();
    }
}
