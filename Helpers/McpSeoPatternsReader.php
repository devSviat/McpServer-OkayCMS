<?php

namespace Okay\Modules\Sviat\McpServer\Helpers;

use Okay\Core\EntityFactory;
use Okay\Core\Languages;
use Okay\Core\Modules\Extender\ExtenderFacade;
use Okay\Core\Settings;
use Okay\Entities\CategoriesEntity;
use Okay\Entities\FeaturesAliasesEntity;
use Okay\Entities\FeaturesAliasesValuesEntity;
use Okay\Entities\FeaturesEntity;
use Okay\Entities\FeaturesValuesAliasesValuesEntity;
use Okay\Entities\FeaturesValuesEntity;
use Okay\Entities\SEOFilterPatternsEntity;

class McpSeoPatternsReader
{
    use RunsInLanguage;

    public const array FILTER_FIELDS = ['h1', 'meta_title', 'meta_keywords', 'meta_description', 'annotation', 'description'];
    public const array PRODUCT_FIELDS = ['auto_h1', 'auto_meta_title', 'auto_meta_keywords', 'auto_meta_desc', 'auto_annotation', 'auto_description'];
    public const int MAX_VALUES_LIMIT = 100;

    public function __construct(
        private EntityFactory $entityFactory,
        private Languages $languages,
        private Settings $settings,
    ) {}

    /**
     * Усі шаблони фільтрів категорії (0 — загальні) з назвами властивостей.
     *
     * @return list<array<string, mixed>>
     */
    public function filterPatterns(int $categoryId, ?int $langId): array
    {
        $patterns = $this->inLanguage($langId, function () use ($categoryId): array {
            if ($categoryId > 0) {
                $this->requireCategory($categoryId);
            }
            /** @var SEOFilterPatternsEntity $entity */
            $entity = $this->entityFactory->get(SEOFilterPatternsEntity::class);
            $rows = array_values((array) $entity->find(['category_id' => $categoryId]));

            $featureIds = [];
            foreach ($rows as $row) {
                foreach ([$row->feature_id, $row->second_feature_id] as $featureId) {
                    if ($featureId !== null) {
                        $featureIds[(int) $featureId] = (int) $featureId;
                    }
                }
            }
            $names = $this->featureNames(array_values($featureIds));

            $result = [];
            foreach ($rows as $row) {
                $featureId = $row->feature_id === null ? null : (int) $row->feature_id;
                $secondId = $row->second_feature_id === null ? null : (int) $row->second_feature_id;
                $fields = [];
                foreach (self::FILTER_FIELDS as $field) {
                    $fields[$field] = (string) ($row->{$field} ?? '');
                }
                $result[] = [
                    'id' => (int) $row->id,
                    'type' => (string) $row->type,
                    'feature_id' => $featureId,
                    'feature_name' => $featureId === null ? null : ($names[$featureId] ?? null),
                    'second_feature_id' => $secondId,
                    'second_feature_name' => $secondId === null ? null : ($names[$secondId] ?? null),
                    'fields' => $fields,
                ];
            }

            return $result;
        });

        return ExtenderFacade::execute(__METHOD__, $patterns, func_get_args());
    }

    /**
     * Шаблон товарів категорії (own) і те, що вітрина застосує з урахуванням спадкування:
     * найближчий предок із заповненим полем, далі загальний шаблон мови (from_category_id = null).
     *
     * @return array{own: array<string, string>, effective: array<string, array{value: string, from_category_id: int|null}>}
     */
    public function productPatterns(int $categoryId, ?int $langId): array
    {
        $patterns = $this->inLanguage($langId, function () use ($categoryId, $langId): array {
            $default = $this->defaultProductPattern($langId);
            if ($categoryId === 0) {
                $effective = [];
                foreach (self::PRODUCT_FIELDS as $field) {
                    $effective[$field] = ['value' => $default[$field], 'from_category_id' => null];
                }

                return ['own' => $default, 'effective' => $effective];
            }

            $category = $this->requireCategory($categoryId);
            $own = [];
            foreach (self::PRODUCT_FIELDS as $field) {
                $own[$field] = (string) ($category->{$field} ?? '');
            }

            $effective = [];
            foreach (self::PRODUCT_FIELDS as $field) {
                $effective[$field] = ['value' => $default[$field], 'from_category_id' => null];
                foreach (array_reverse((array) $category->path) as $ancestor) {
                    if (!empty($ancestor->{$field})) {
                        $effective[$field] = ['value' => (string) $ancestor->{$field}, 'from_category_id' => (int) $ancestor->id];
                        break;
                    }
                }
            }

            return ['own' => $own, 'effective' => $effective];
        });

        return ExtenderFacade::execute(__METHOD__, $patterns, func_get_args());
    }

    /**
     * Перелік відмінків і, якщо задано властивість, її аліаси та сторінка значень з їхніми аліасами.
     *
     * @return array<string, mixed>
     */
    public function aliases(?int $featureId, ?int $langId, int $page, int $limit): array
    {
        $limit = max(1, min($limit, self::MAX_VALUES_LIMIT));
        $page = max(1, $page);

        $result = $this->inLanguage($langId, function () use ($featureId, $page, $limit): array {
            /** @var FeaturesAliasesEntity $aliasesEntity */
            $aliasesEntity = $this->entityFactory->get(FeaturesAliasesEntity::class);
            $aliases = [];
            foreach ((array) $aliasesEntity->find() as $alias) {
                $aliases[] = ['id' => (int) $alias->id, 'variable' => (string) $alias->variable, 'name' => (string) $alias->name];
            }
            $result = ['aliases' => $aliases];
            if ($featureId === null) {
                return $result;
            }

            $names = $this->featureNames([$featureId]);
            if (!isset($names[$featureId])) {
                throw new \InvalidArgumentException('Feature ' . $featureId . ' not found');
            }

            /** @var FeaturesAliasesValuesEntity $featureAliases */
            $featureAliases = $this->entityFactory->get(FeaturesAliasesValuesEntity::class);
            $ownAliases = [];
            foreach ((array) $featureAliases->find(['feature_id' => $featureId]) as $row) {
                $ownAliases[] = ['alias_id' => (int) $row->feature_alias_id, 'variable' => (string) $row->variable, 'value' => (string) ($row->value ?? '')];
            }

            /** @var FeaturesValuesEntity $valuesEntity */
            $valuesEntity = $this->entityFactory->get(FeaturesValuesEntity::class);
            $found = array_values((array) $valuesEntity->find(['feature_id' => $featureId, 'page' => $page, 'limit' => $limit]));
            $total = (int) $this->entityFactory->get(FeaturesValuesEntity::class)->count(['feature_id' => $featureId]);

            $byValue = $this->valueAliases($featureId, array_map(static fn(object $v): int => (int) $v->id, $found));
            $items = [];
            foreach ($found as $value) {
                $items[] = [
                    'id' => (int) $value->id,
                    'value' => (string) $value->value,
                    'aliases' => $byValue[(int) $value->id] ?? [],
                ];
            }

            $result['feature'] = [
                'id' => $featureId,
                'name' => $names[$featureId],
                'aliases' => $ownAliases,
                'values' => ['items' => $items, 'total' => $total, 'page' => $page, 'limit' => $limit],
            ];

            return $result;
        });

        return ExtenderFacade::execute(__METHOD__, $result, func_get_args());
    }

    /** @return list<string> */
    public function aliasVariables(): array
    {
        $variables = [];
        /** @var FeaturesAliasesEntity $entity */
        $entity = $this->entityFactory->get(FeaturesAliasesEntity::class);
        foreach ((array) $entity->find() as $alias) {
            $variables[] = (string) $alias->variable;
        }

        return ExtenderFacade::execute(__METHOD__, $variables, func_get_args());
    }

    /**
     * auto_name_id і auto_value_id властивостей: вітрина підставляє їх у шаблони товарів як {$<id>}.
     *
     * @return list<string>
     */
    public function featureAutoIds(): array
    {
        /** @var FeaturesEntity $entity */
        $entity = $this->entityFactory->get(FeaturesEntity::class);
        $ids = [];
        foreach ((array) $entity->cols(['id', 'auto_name_id', 'auto_value_id'])->find() as $feature) {
            foreach ([$feature->auto_name_id ?? null, $feature->auto_value_id ?? null] as $autoId) {
                if (is_string($autoId) && $autoId !== '') {
                    $ids[$autoId] = $autoId;
                }
            }
        }

        return ExtenderFacade::execute(__METHOD__, array_values($ids), func_get_args());
    }

    /**
     * @param list<int> $featureIds
     * @return array<int, string>
     */
    private function featureNames(array $featureIds): array
    {
        if ($featureIds === []) {
            return [];
        }
        /** @var FeaturesEntity $entity */
        $entity = $this->entityFactory->get(FeaturesEntity::class);
        $names = [];
        foreach ((array) $entity->find(['id' => $featureIds]) as $feature) {
            $names[(int) $feature->id] = (string) $feature->name;
        }

        return $names;
    }

    /**
     * Сутність фільтрує за поточною мовою, тож викликати лише всередині inLanguage().
     *
     * @param list<int> $valueIds
     * @return array<int, list<array{alias_id: int, variable: string, value: string}>>
     */
    private function valueAliases(int $featureId, array $valueIds): array
    {
        if ($valueIds === []) {
            return [];
        }
        /** @var FeaturesValuesAliasesValuesEntity $entity */
        $entity = $this->entityFactory->get(FeaturesValuesAliasesValuesEntity::class);
        $byValue = [];
        foreach ((array) $entity->find(['feature_id' => $featureId, 'feature_value_id' => $valueIds]) as $row) {
            $byValue[(int) $row->feature_value_id][] = [
                'alias_id' => (int) $row->feature_alias_id,
                'variable' => (string) $row->variable,
                'value' => (string) $row->value,
            ];
        }

        return $byValue;
    }

    /** @return array<string, string> */
    private function defaultProductPattern(?int $langId): array
    {
        $stored = $this->storedDefaultProductPattern($langId);

        $pattern = [];
        foreach (self::PRODUCT_FIELDS as $field) {
            $pattern[$field] = (string) ($stored[$field] ?? '');
        }

        return $pattern;
    }

    /**
     * Масив налаштування як він лежить у базі, з усіма ключами; писач змінює в ньому лише передані.
     *
     * @return array<string, mixed>
     */
    public function storedDefaultProductPattern(?int $langId): array
    {
        $raw = null;
        foreach ((array) $this->settings->getSettings($langId) as $setting) {
            if ($setting->param === 'default_products_seo_pattern') {
                $raw = $setting->value;
                break;
            }
        }
        $stored = is_string($raw) ? @unserialize($raw, ['allowed_classes' => false]) : [];

        return ExtenderFacade::execute(__METHOD__, is_array($stored) ? $stored : [], func_get_args());
    }

    private function requireCategory(int $categoryId): object
    {
        $categories = $this->entityFactory->get(CategoriesEntity::class);
        $categories->initCategories();
        $category = $categories->get($categoryId);
        if (empty($category)) {
            throw new \InvalidArgumentException('Category ' . $categoryId . ' not found');
        }

        return $category;
    }

    private function resetLanguageCaches(): void
    {
        $this->entityFactory->get(CategoriesEntity::class)->initCategories();
    }
}
