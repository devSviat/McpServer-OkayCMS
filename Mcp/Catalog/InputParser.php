<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Catalog;

use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\AngleBracketReference;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\HtmlSanitizer;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\ImageUrlValidator;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\InputTooLarge;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\TextField;

/** Gate between untrusted agent input and the catalog writer: strict types, no coercion. */
class InputParser
{
    // Column widths of ok_products / ok_lang_products / ok_variants.
    private const int NAME_MAX = 512;
    private const int META_MAX = 512;
    private const int VARIANT_NAME_MAX = 255;
    private const int FEATURE_VALUE_MAX = 512;
    private const int MAX_IMAGES = 10;
    private const int MAX_VARIANTS = 100;
    private const int MAX_CATEGORIES = 50;
    private const int MAX_FEATURES = 100;

    private const array PRODUCT_KEYS = [
        'product_id', 'name', 'annotation', 'description', 'meta_title', 'meta_keywords',
        'meta_description', 'brand', 'categories', 'main_category', 'variants', 'images',
        'features', 'lang',
    ];
    private const array VARIANT_KEYS = ['sku', 'name', 'price', 'compare_price', 'stock', 'currency_id'];

    /** @var list<string> */
    private array $errors = [];

    /** @var list<string> errors of the last parse() that exist only because the token lacks a scope */
    private array $scopeDenials = [];

    /** @param list<string> $allowedClasses CSS classes HtmlSanitizer keeps */
    public function __construct(
        private readonly ImageUrlValidator $images = new ImageUrlValidator(),
        private readonly array $allowedClasses = [],
    ) {
    }

    /** @return ProductInput|list<string> */
    public function parse(array $raw, Principal $principal): ProductInput|array
    {
        $this->errors = [];
        $this->scopeDenials = [];

        $this->checkKeys($raw, self::PRODUCT_KEYS, '');

        $productId = $this->optionalId($raw, 'product_id', 'product_id');
        $name = $this->optionalText($raw, 'name', 'name', self::NAME_MAX, true);
        $annotation = $this->optionalHtml($raw, 'annotation');
        $description = $this->optionalHtml($raw, 'description');
        $metaTitle = $this->optionalText($raw, 'meta_title', 'meta_title', self::META_MAX);
        $metaKeywords = $this->optionalText($raw, 'meta_keywords', 'meta_keywords', self::META_MAX);
        $metaDescription = $this->optionalText($raw, 'meta_description', 'meta_description', self::META_MAX);

        [$brandId, $brandName] = $this->brand($raw);
        $categories = $this->categories($raw);
        $mainCategory = $this->idOrName($raw, 'main_category', 'main_category');
        $variants = $this->variants($raw, $principal, $productId !== null);
        $imageUrls = $this->images($raw);
        $features = $this->features($raw);
        $lang = $this->lang($raw);

        if ($this->errors !== []) {
            return $this->errors;
        }

        return new ProductInput(
            $productId, $name, $annotation, $description, $metaTitle, $metaKeywords, $metaDescription,
            $brandId, $brandName, $categories, $mainCategory, $variants, $imageUrls, $features, $lang,
        );
    }

    /** @return list<string> subset of the errors returned by the last parse() caused by a missing scope */
    public function scopeDenials(): array
    {
        return $this->scopeDenials;
    }

    private function denied(string $path, string $scope): void
    {
        $this->error($path, 'requires the ' . $scope . ' scope');
        $this->scopeDenials[] = $this->errors[array_key_last($this->errors)];
    }

    private function error(string $path, string $message): void
    {
        $this->errors[] = $path . ': ' . $message;
    }

    /** @param list<string> $allowed */
    private function checkKeys(array $raw, array $allowed, string $prefix): void
    {
        foreach (array_keys($raw) as $key) {
            if ($key === 'visible') {
                $this->error($prefix . 'visible', 'not accepted; publishing is a separate tool');
            } elseif (!in_array($key, $allowed, true)) {
                $this->error($prefix . (string) $key, 'unknown field');
            }
        }
    }

    private function isId(mixed $value): bool
    {
        return is_int($value) && $value > 0;
    }

    private function optionalId(array $raw, string $key, string $path): ?int
    {
        if (!array_key_exists($key, $raw)) {
            return null;
        }
        if (!$this->isId($raw[$key])) {
            $this->error($path, 'must be a positive integer');
            return null;
        }

        return $raw[$key];
    }

    private function idOrName(array $raw, string $key, string $path): int|string|null
    {
        if (!array_key_exists($key, $raw)) {
            return null;
        }

        return $this->idOrNameValue($raw[$key], $path);
    }

    private function idOrNameValue(mixed $value, string $path): int|string|null
    {
        if ($this->isId($value)) {
            return $value;
        }
        if (is_string($value)) {
            try {
                $name = TextField::clean($value);
            } catch (AngleBracketReference $e) {
                $this->error($path, $e->getMessage());
                return null;
            }
            if (mb_strlen($name) > self::NAME_MAX) {
                $this->error($path, 'must be at most ' . self::NAME_MAX . ' characters');
                return null;
            }
            if ($name !== '') {
                return $name;
            }
        }
        $this->error($path, 'must be a positive integer id or a non-empty exact name');

        return null;
    }

    private function optionalText(array $raw, string $key, string $path, int $max, bool $nonEmpty = false): ?string
    {
        if (!array_key_exists($key, $raw)) {
            return null;
        }
        if (!is_string($raw[$key])) {
            $this->error($path, 'must be a string');
            return null;
        }
        try {
            $clean = TextField::clean($raw[$key]);
        } catch (AngleBracketReference $e) {
            $this->error($path, $e->getMessage());
            return null;
        }
        if (mb_strlen($clean) > $max) {
            $this->error($path, 'must be at most ' . $max . ' characters');
            return null;
        }
        if ($nonEmpty && $clean === '') {
            $this->error($path, 'must not be empty');
            return null;
        }

        return $clean;
    }

    private function optionalHtml(array $raw, string $key): ?string
    {
        if (!array_key_exists($key, $raw)) {
            return null;
        }
        if (!is_string($raw[$key])) {
            $this->error($key, 'must be a string');
            return null;
        }
        try {
            $clean = HtmlSanitizer::clean($raw[$key], $this->allowedClasses);
        } catch (InputTooLarge) {
            $this->error($key, 'HTML is too large');
            return null;
        }
        // Re-escaping can grow the text several times over (& becomes &amp;), past the TEXT column.
        if (strlen($clean) > HtmlSanitizer::MAX_BYTES) {
            $this->error($key, 'too long after cleaning (max ' . HtmlSanitizer::MAX_BYTES . ' bytes)');
            return null;
        }

        return $clean;
    }

    /** @return array{0: ?int, 1: ?string} */
    private function brand(array $raw): array
    {
        $brand = $this->idOrName($raw, 'brand', 'brand');

        return is_int($brand) ? [$brand, null] : [null, $brand];
    }

    /** @return list<int|string> */
    private function categories(array $raw): array
    {
        if (!array_key_exists('categories', $raw)) {
            return [];
        }
        if (!is_array($raw['categories']) || !array_is_list($raw['categories'])) {
            $this->error('categories', 'must be a list');
            return [];
        }
        $result = [];
        if (count($raw['categories']) > self::MAX_CATEGORIES) {
            $this->error('categories', 'at most ' . self::MAX_CATEGORIES . ' categories per item');
            return [];
        }
        foreach ($raw['categories'] as $i => $value) {
            $category = $this->idOrNameValue($value, "categories[$i]");
            if ($category !== null && !in_array($category, $result, true)) {
                $result[] = $category;
            }
        }

        return $result;
    }

    /** @return list<VariantInput> */
    private function variants(array $raw, Principal $principal, bool $isUpdate): array
    {
        if (!array_key_exists('variants', $raw)) {
            if (!$isUpdate) {
                $this->error('variants', 'product_id or at least one variant with sku is required');
            }
            return [];
        }
        if (!is_array($raw['variants']) || !array_is_list($raw['variants']) || $raw['variants'] === []) {
            $this->error('variants', 'must be a non-empty list of objects');
            return [];
        }

        if (count($raw['variants']) > self::MAX_VARIANTS) {
            $this->error('variants', 'at most ' . self::MAX_VARIANTS . ' variants per item');
            return [];
        }
        $result = [];
        $seen = [];
        foreach ($raw['variants'] as $i => $item) {
            $path = "variants[$i]";
            if (!is_array($item) || ($item !== [] && array_is_list($item))) {
                $this->error($path, 'must be an object');
                continue;
            }
            $variant = $this->variant($item, $path, $principal);
            if ($variant === null) {
                continue;
            }
            // The database collation is case-insensitive; accent folding is not replicated here,
            // so the writer's lookup stays the final authority on identity.
            $key = mb_strtolower($variant->sku);
            if (isset($seen[$key])) {
                $this->error("$path.sku", 'duplicate sku within the item');
                continue;
            }
            $seen[$key] = true;
            $result[] = $variant;
        }

        return $result;
    }

    private function variant(array $item, string $path, Principal $principal): ?VariantInput
    {
        $before = count($this->errors);
        $this->checkKeys($item, self::VARIANT_KEYS, "$path.");

        $sku = '';
        if (!isset($item['sku']) || !is_string($item['sku'])) {
            $this->error("$path.sku", 'required string');
        } else {
            $sku = FieldRules::normalizeSku($item['sku']);
            if ($sku === '') {
                $this->error("$path.sku", 'must not be empty');
            } elseif (($problem = FieldRules::skuProblem($sku)) !== null) {
                $this->error("$path.sku", $problem);
            } elseif (mb_strlen($sku) > FieldRules::SKU_MAX) {
                $this->error("$path.sku", 'must be at most ' . FieldRules::SKU_MAX . ' characters');
            }
        }

        $name = $this->optionalText($item, 'name', "$path.name", self::VARIANT_NAME_MAX);

        $canPrice = $principal->allows(Scope::PRICES_WRITE, []);
        $price = $this->money($item, 'price', $path, $canPrice);
        $comparePrice = $this->money($item, 'compare_price', $path, $canPrice);

        $currencyId = null;
        if (array_key_exists('currency_id', $item)) {
            if (!$canPrice) {
                $this->denied("$path.currency_id", Scope::PRICES_WRITE);
            } else {
                $currencyId = $this->optionalId($item, 'currency_id', "$path.currency_id");
            }
        }

        $stockProvided = array_key_exists('stock', $item);
        $stock = null;
        if ($stockProvided) {
            $problem = FieldRules::stockProblem($item['stock']);
            if (!$principal->allows(Scope::STOCK_WRITE, [])) {
                $this->denied("$path.stock", Scope::STOCK_WRITE);
            } elseif ($problem !== null) {
                $this->error("$path.stock", $problem);
            } else {
                $stock = $item['stock'];
            }
        }

        if (count($this->errors) > $before) {
            return null;
        }

        return new VariantInput($sku, $name, $price, $comparePrice, $stockProvided, $stock, $currencyId);
    }

    private function money(array $item, string $key, string $path, bool $allowed): ?float
    {
        if (!array_key_exists($key, $item)) {
            return null;
        }
        $field = "$path.$key";
        if (!$allowed) {
            $this->denied($field, Scope::PRICES_WRITE);
            return null;
        }
        $problem = FieldRules::moneyProblem($item[$key]);
        if ($problem !== null) {
            $this->error($field, $problem);
            return null;
        }

        return FieldRules::normalizeMoney($item[$key]);
    }

    /** @return list<string> */
    private function images(array $raw): array
    {
        if (!array_key_exists('images', $raw)) {
            return [];
        }
        if (!is_array($raw['images']) || !array_is_list($raw['images'])) {
            $this->error('images', 'must be a list of https URLs');
            return [];
        }
        if (count($raw['images']) > self::MAX_IMAGES) {
            $this->error('images', 'at most ' . self::MAX_IMAGES . ' images per item');
            return [];
        }
        $result = [];
        foreach ($raw['images'] as $i => $url) {
            if (!is_string($url)) {
                $this->error("images[$i]", 'must be a string URL');
                continue;
            }
            $problem = $this->images->check($url);
            if ($problem !== null) {
                $this->error("images[$i]", $problem);
                continue;
            }
            if (!in_array($url, $result, true)) {
                $result[] = $url;
            }
        }

        return $result;
    }

    /** @return list<array{feature_id:int, value:string}> */
    private function features(array $raw): array
    {
        if (!array_key_exists('features', $raw)) {
            return [];
        }
        if (!is_array($raw['features']) || !array_is_list($raw['features'])) {
            $this->error('features', 'must be a list of {feature_id, value}');
            return [];
        }
        if (count($raw['features']) > self::MAX_FEATURES) {
            $this->error('features', 'at most ' . self::MAX_FEATURES . ' features per item');
            return [];
        }
        $result = [];
        $seen = [];
        foreach ($raw['features'] as $i => $item) {
            $path = "features[$i]";
            if (!is_array($item) || !$this->isId($item['feature_id'] ?? null)) {
                $this->error($path . '.feature_id', 'must be a positive integer');
                continue;
            }
            $unknown = array_diff(array_keys($item), ['feature_id', 'value']);
            if ($unknown !== []) {
                $this->error($path, 'unknown field ' . implode(', ', array_map(strval(...), $unknown)));
                continue;
            }
            try {
                $value = is_string($item['value'] ?? null) ? TextField::clean($item['value']) : '';
            } catch (AngleBracketReference $e) {
                $this->error($path . '.value', $e->getMessage());
                continue;
            }
            if (mb_strlen($value) > self::FEATURE_VALUE_MAX) {
                $this->error($path . '.value', 'must be at most ' . self::FEATURE_VALUE_MAX . ' characters');
                continue;
            }
            if ($value === '') {
                $this->error($path . '.value', 'must be a non-empty string');
                continue;
            }
            if (isset($seen[$item['feature_id']])) {
                $this->error($path . '.feature_id', 'duplicate feature within the item');
                continue;
            }
            $seen[$item['feature_id']] = true;
            $result[] = ['feature_id' => $item['feature_id'], 'value' => $value];
        }

        return $result;
    }

    private function lang(array $raw): ?string
    {
        if (!array_key_exists('lang', $raw)) {
            return null;
        }
        if (!is_string($raw['lang']) || !preg_match('/^[a-z0-9_-]{1,10}\z/i', $raw['lang'])) {
            $this->error('lang', 'must be a language code such as "uk"');
            return null;
        }

        return strtolower($raw['lang']);
    }
}
