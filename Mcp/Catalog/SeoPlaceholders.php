<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Catalog;

/**
 * Підстановки, які вітрина реально підставляє в шаблони (CategoryMetadataHelper::getParts
 * і ProductMetadataHelper::getParts). Усе інше MetadataTemplate::compile мовчки викидає.
 */
final class SeoPlaceholders
{
    public const array FILTER = [
        '{$category}',
        '{$category_h1}',
        '{$category_url}',
        '{$sitename}',
        '{$brand}',
        '{$feature_name}',
        '{$feature_val}',
        '{$feature_name_2}',
        '{$feature_val_2}',
        '{$products_count}',
        '{$product_min_price}',
        '{$product_max_price}',
    ];

    public const array PRODUCT = [
        '{$product}',
        '{$brand}',
        '{$brand_route}',
        '{$category}',
        '{$category_h1}',
        '{$price}',
        '{$compare_price}',
        '{$sku}',
        '{$sitename}',
    ];

    /** Для другої властивості шаблону вітрина додає до імені суфікс _2. */
    public const array ALIAS_PREFIXES = ['f_alias_', 'o_alias_'];

    /**
     * @param list<string> $variables змінні відмінків (FeaturesAliasesEntity.variable)
     * @return list<string>
     */
    public static function aliasForms(array $variables): array
    {
        $forms = [];
        foreach ($variables as $variable) {
            foreach (self::ALIAS_PREFIXES as $prefix) {
                $forms[] = '{$' . $prefix . $variable . '}';
                $forms[] = '{$' . $prefix . $variable . '_2}';
            }
        }

        return $forms;
    }

    /**
     * @param list<string> $featureAutoIds auto_name_id / auto_value_id властивостей без дужок
     * @return list<string>
     */
    public static function forKind(string $kind, array $aliasVariables, array $featureAutoIds): array
    {
        if ($kind === 'product') {
            return [...self::PRODUCT, ...array_map(static fn(string $id): string => '{$' . $id . '}', $featureAutoIds)];
        }

        return [...self::FILTER, ...self::aliasForms($aliasVariables)];
    }

    /**
     * Підстановки з тексту, яких вітрина не знає, без повторів.
     *
     * @param 'filter'|'product'|'alias' $kind
     * @param list<string> $aliasVariables
     * @param list<string> $featureAutoIds
     * @return list<string>
     */
    public static function unknown(string $text, string $kind, array $aliasVariables, array $featureAutoIds): array
    {
        preg_match_all('/\{\$[^{}\s]*\}/u', $text, $found);
        $known = array_flip([...self::forKind($kind, $aliasVariables, $featureAutoIds), ...self::blockMarkers()]);

        return array_values(array_unique(array_filter(
            $found[0],
            static fn(string $token): bool => !isset($known[$token]),
        )));
    }

    /**
     * Блоки умовного тексту є лише у форку ядра; на стоку клас відсутній, і маркери невідомі.
     *
     * @return list<string>
     */
    private static function blockMarkers(): array
    {
        if (!class_exists(\Okay\Core\MetadataTemplate::class)) {
            return [];
        }

        return [
            constant(\Okay\Core\MetadataTemplate::class . '::BLOCK_START'),
            constant(\Okay\Core\MetadataTemplate::class . '::BLOCK_END'),
        ];
    }
}
