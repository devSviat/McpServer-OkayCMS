<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Catalog;

use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\TextField;

/** Value rules shared by every write entry point, so a price means the same thing everywhere. */
final class FieldRules
{
    // ok_variants.price / compare_price are decimal(14,2).
    public const float PRICE_MAX = 999999999999.99;
    // ok_variants.stock is mediumint(9) on both stock 4.5.3 and the fork.
    public const int STOCK_MAX = 8388607;

    public const int SKU_MAX = 255;
    private const string ANY_SPACE_EDGE = '/^[\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]+|[\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]+$/u';

    private function __construct() {}

    /** Canonical sku: invisible characters and any edge whitespace (incl. non-breaking) removed. */
    public static function normalizeSku(string $raw): string
    {
        return preg_replace(self::ANY_SPACE_EDGE, '', TextField::sku($raw)) ?? '';
    }

    /**
     * Core admin order pages and the auto-generated product description print the sku raw,
     * so a sku must not be able to open a tag there.
     *
     * @return string|null why a normalized sku is unsafe to store
     */
    public static function skuProblem(string $sku): ?string
    {
        if (strpbrk($sku, '<>') !== false || TextField::hasAngleReference($sku)) {
            return 'must not contain "<", ">" or a character reference to them (&lt;, &#60; ...)';
        }

        return null;
    }

    /** @return string|null why the value is not a valid money amount */
    public static function moneyProblem(mixed $value): ?string
    {
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value) || $value < 0
            || $value > self::PRICE_MAX || !self::hasAtMostTwoDecimals((float) $value)) {
            return 'must be a JSON number from 0 to ' . self::PRICE_MAX . ' with at most 2 decimals';
        }

        return null;
    }

    /** Call only for a value that passed moneyProblem(). */
    public static function normalizeMoney(int|float $value): float
    {
        // Adding 0.0 turns -0.0 into 0.0.
        return round((float) $value, 2) + 0.0;
    }

    /** @return string|null why the value is not a valid stock (null itself means unlimited) */
    public static function stockProblem(mixed $value): ?string
    {
        if ($value !== null && (!is_int($value) || $value < 0 || $value > self::STOCK_MAX)) {
            return 'must be an integer from 0 to ' . self::STOCK_MAX . ' or null (unlimited)';
        }

        return null;
    }

    private static function hasAtMostTwoDecimals(float $value): bool
    {
        $cents = $value * 100;

        return abs($cents - round($cents)) <= 1e-12 * max(1.0, abs($cents));
    }
}
