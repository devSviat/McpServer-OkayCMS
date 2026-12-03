<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Write;

use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\FieldRules;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ItemResult;

final class PricesUpdateTool extends AbstractWriteTool
{
    public function name(): string
    {
        return 'okay_prices_update';
    }

    public function description(): string
    {
        return 'Change price, compare_price and/or stock of existing variants (batch of up to ' . self::MAX_ITEMS . '). '
            . 'Identify a variant by exactly one of variant_id or sku; at least one value is required. '
            . 'Price must be > 0 with at most 2 decimals. Changing stock needs the stock:write scope; stock null means unlimited. '
            . 'Only the values you send change; sku is never changed. Run with dry_run: true first.';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true];
    }

    public function requiredScope(): string
    {
        return Scope::PRICES_WRITE;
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
                'variant_id' => ['type' => 'integer', 'minimum' => 1],
                'sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => FieldRules::SKU_MAX],
                'price' => ['type' => 'number', 'exclusiveMinimum' => 0, 'description' => 'Must be > 0, at most 2 decimals.'],
                'compare_price' => ['type' => 'number', 'minimum' => 0],
                'stock' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => FieldRules::STOCK_MAX, 'description' => 'null means unlimited. Needs stock:write.'],
            ],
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
        self::rejectUnknownKeys($item, ['variant_id', 'sku', 'price', 'compare_price', 'stock']);
        if (array_key_exists('variant_id', $item) === array_key_exists('sku', $item)) {
            throw new ItemRefused(['variant_id / sku: pass exactly one']);
        }

        if (array_key_exists('stock', $item) && !$principal->allows(Scope::STOCK_WRITE, [])) {
            throw new ItemRefused(['stock: requires the ' . Scope::STOCK_WRITE . ' scope'], true);
        }

        $variantId = array_key_exists('variant_id', $item) ? self::positiveId($item['variant_id'], 'variant_id') : null;
        $sku = array_key_exists('sku', $item) ? self::sku($item['sku']) : null;
        $price = self::money($item, 'price');
        $comparePrice = self::money($item, 'compare_price');

        $stockProvided = array_key_exists('stock', $item);
        if (!$stockProvided && $price === null && $comparePrice === null) {
            throw new ItemRefused(['price, compare_price or stock: at least one value is required']);
        }
        $stockProblem = $stockProvided ? FieldRules::stockProblem($item['stock']) : null;
        if ($stockProblem !== null) {
            throw new ItemRefused(['stock: ' . $stockProblem]);
        }

        return $this->writer->updateVariant($variantId, $sku, $price, $comparePrice, $stockProvided, $stockProvided ? $item['stock'] : null, $dryRun);
    }

    private static function sku(mixed $value): string
    {
        $sku = is_string($value) ? FieldRules::normalizeSku($value) : '';
        if ($sku === '' || mb_strlen($sku) > FieldRules::SKU_MAX) {
            throw new ItemRefused(['sku: must be a string of 1 to ' . FieldRules::SKU_MAX . ' characters']);
        }
        $problem = FieldRules::skuProblem($sku);
        if ($problem !== null) {
            throw new ItemRefused(['sku: ' . $problem]);
        }

        return $sku;
    }

    /** @param array<string, mixed> $item */
    private static function money(array $item, string $key): ?float
    {
        if (!array_key_exists($key, $item)) {
            return null;
        }
        $problem = FieldRules::moneyProblem($item[$key]);
        if ($problem !== null) {
            throw new ItemRefused([$key . ': ' . $problem]);
        }

        return FieldRules::normalizeMoney($item[$key]);
    }
}
