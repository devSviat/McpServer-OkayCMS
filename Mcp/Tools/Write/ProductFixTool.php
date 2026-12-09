<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Write;

use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogFixer;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogWriter;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\FieldRules;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ItemResult;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\AngleBracketReference;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\TextField;
use Psr\Log\LoggerInterface;

final class ProductFixTool extends AbstractWriteTool
{
    private const int FEATURE_VALUE_MAX = 512;
    private const int LIST_MAX = 50;

    public function __construct(
        McpCatalogWriter $writer,
        private McpCatalogFixer $fixer,
        McpAuditHelper $audit,
        LoggerInterface $logger,
    ) {
        parent::__construct($writer, $audit, $logger);
    }

    public function name(): string
    {
        return 'okay_product_fix';
    }

    public function description(): string
    {
        return 'Fix data of existing products, including removing or replacing it (batch of up to ' . self::MAX_ITEMS . '); okay_products_upsert only adds. '
            . 'Each item is one product_id with one or more operations, applied together or not at all: '
            . '"remove_categories" removes the product from categories (the main category cannot be removed, change main_category with okay_products_upsert first; at least one category stays); '
            . '"set_features" replaces all values of a feature in the product with one value (matched by text like okay_products_upsert, created when missing; an empty value removes the feature from the product; a feature not linked to the main category is linked, which needs the manager permission "features"); '
            . '"variants" changes the sku of a variant of the product (edge spaces are trimmed; a sku that another variant has is refused; needs the stock:write scope, because stock is synced by sku, and the result warns to check the stock after the next sync). '
            . 'The result shows before and after of every operation. The change is public at once. Run with dry_run: true first.';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true];
    }

    public function requiredScope(): string
    {
        return Scope::CATALOG_WRITE;
    }

    public function requiredPermissions(): array
    {
        return ['products'];
    }

    protected function itemSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'product_id' => ['type' => 'integer', 'minimum' => 1],
                'remove_categories' => [
                    'type' => 'array',
                    'maxItems' => self::LIST_MAX,
                    'items' => ['type' => 'integer', 'minimum' => 1],
                    'description' => 'Category ids to remove the product from. Ids the product is not in are ignored.',
                ],
                'set_features' => [
                    'type' => 'array',
                    'maxItems' => self::LIST_MAX,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'feature_id' => ['type' => 'integer', 'minimum' => 1],
                            'value' => ['type' => 'string', 'maxLength' => self::FEATURE_VALUE_MAX, 'description' => 'The only value the product keeps for the feature; empty removes the feature from the product.'],
                        ],
                        'required' => ['feature_id', 'value'],
                        'additionalProperties' => false,
                    ],
                ],
                'variants' => [
                    'type' => 'array',
                    'maxItems' => self::LIST_MAX,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'variant_id' => ['type' => 'integer', 'minimum' => 1],
                            'sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => FieldRules::SKU_MAX, 'description' => 'The new sku. Needs stock:write.'],
                        ],
                        'required' => ['variant_id', 'sku'],
                        'additionalProperties' => false,
                    ],
                    'description' => 'Sku changes of variants of this product. Needs stock:write.',
                ],
            ],
            'required' => ['product_id'],
            'additionalProperties' => false,
        ];
    }

    protected function entityType(array $item): string
    {
        return 'product';
    }

    protected function idKey(): string
    {
        return 'product_id';
    }

    protected function process(int $index, array $item, Principal $principal, bool $dryRun): ItemResult
    {
        self::rejectUnknownKeys($item, ['product_id', 'remove_categories', 'set_features', 'variants']);
        $productId = self::positiveId($item['product_id'] ?? null, 'product_id');

        $ops = [];
        if (array_key_exists('remove_categories', $item)) {
            $ops['remove_categories'] = $this->idList($item['remove_categories'], 'remove_categories');
        }
        if (array_key_exists('set_features', $item)) {
            $ops['set_features'] = $this->features($item['set_features']);
        }
        if (array_key_exists('variants', $item)) {
            $ops['variants'] = $this->variants($item['variants']);
            if (!$principal->allows(Scope::STOCK_WRITE, [])) {
                throw new ItemRefused(['variants: changing a sku requires the ' . Scope::STOCK_WRITE . ' scope, because stock is synced by sku'], true, $productId);
            }
        }
        if ($ops === []) {
            throw new ItemRefused(['remove_categories, set_features or variants: at least one operation is required'], false, $productId);
        }

        return $this->fixer->fixProduct(
            $index,
            $productId,
            $ops,
            $principal->allows(Scope::STOCK_WRITE, []),
            $dryRun,
            in_array('features', $principal->managerPermissions, true),
        );
    }

    /** @return list<int> */
    private function idList(mixed $value, string $field): array
    {
        $list = self::list($value, $field);
        $ids = [];
        foreach ($list as $i => $id) {
            $ids[] = self::positiveId($id, $field . '[' . $i . ']');
        }

        return $ids;
    }

    /** @return list<array{feature_id: int, value: string}> */
    private function features(mixed $value): array
    {
        $features = [];
        foreach (self::list($value, 'set_features') as $i => $row) {
            $path = 'set_features[' . $i . ']';
            $row = self::row($row, $path, ['feature_id', 'value']);
            if (!is_string($row['value'] ?? null)) {
                throw new ItemRefused([$path . '.value: must be a string, empty to remove the feature']);
            }
            try {
                $text = TextField::clean($row['value']);
            } catch (AngleBracketReference $e) {
                throw new ItemRefused([$path . '.value: ' . $e->getMessage()]);
            }
            if (mb_strlen($text) > self::FEATURE_VALUE_MAX) {
                throw new ItemRefused([$path . '.value: must be at most ' . self::FEATURE_VALUE_MAX . ' characters']);
            }
            $features[] = ['feature_id' => self::positiveId($row['feature_id'] ?? null, $path . '.feature_id'), 'value' => $text];
        }

        return $features;
    }

    /** @return list<array{variant_id: int, sku: string}> */
    private function variants(mixed $value): array
    {
        $variants = [];
        foreach (self::list($value, 'variants') as $i => $row) {
            $path = 'variants[' . $i . ']';
            $row = self::row($row, $path, ['variant_id', 'sku']);
            if (!is_string($row['sku'] ?? null)) {
                throw new ItemRefused([$path . '.sku: must be a string']);
            }
            $variants[] = ['variant_id' => self::positiveId($row['variant_id'] ?? null, $path . '.variant_id'), 'sku' => $row['sku']];
        }

        return $variants;
    }

    /** @return list<mixed> */
    private static function list(mixed $value, string $field): array
    {
        if (!is_array($value) || !array_is_list($value) || $value === [] || count($value) > self::LIST_MAX) {
            throw new ItemRefused([$field . ': must be a list of 1 to ' . self::LIST_MAX . ' elements']);
        }

        return $value;
    }

    /**
     * @param list<string> $allowed
     * @return array<string, mixed>
     */
    private static function row(mixed $row, string $path, array $allowed): array
    {
        if (!is_array($row) || ($row !== [] && array_is_list($row))) {
            throw new ItemRefused([$path . ': must be an object']);
        }
        $unknown = array_diff(array_keys($row), $allowed);
        if ($unknown !== []) {
            throw new ItemRefused(array_map(static fn(int|string $key): string => $path . '.' . $key . ': unknown field', array_values($unknown)));
        }

        return $row;
    }
}
