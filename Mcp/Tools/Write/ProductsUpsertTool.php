<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Write;

use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogReader;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogWriter;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\FieldRules;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\InputParser;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ItemResult;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\ImageUrlValidator;
use Okay\Modules\Sviat\McpServer\ModuleSettings;
use Psr\Log\LoggerInterface;

final class ProductsUpsertTool extends AbstractWriteTool
{
    /** Як ліміт варіантів у InputParser: більший список однаково відхиляється. */
    private const int MAX_LOOKUP_SKUS = 100;

    private ImageUrlValidator $images;

    /** @param (\Closure(string): (list<string>|null))|null $resolver for tests; DNS by default */
    public function __construct(
        McpCatalogWriter $writer,
        private McpCatalogReader $reader,
        McpAuditHelper $audit,
        LoggerInterface $logger,
        private ModuleSettings $settings,
        private readonly ?\Closure $resolver = null,
    ) {
        parent::__construct($writer, $audit, $logger);
        $this->images = new ImageUrlValidator($resolver);
    }

    protected function beginCall(): void
    {
        $this->images = new ImageUrlValidator($this->resolver);
    }

    public function name(): string
    {
        return 'okay_products_upsert';
    }

    public function description(): string
    {
        return 'Create or update products (batch of up to ' . self::MAX_ITEMS . '). A product is found by product_id or by the sku of its variants, otherwise it is created. '
            . 'Merge semantics: only the fields you send change; nothing is ever deleted (categories, images and variants are only added, feature values can only be added, never changed or removed). '
            . 'The sku of an existing variant is immutable. New products are always created hidden; use okay_visibility_set to publish. '
            . 'A new variant needs price > 0. Price, compare_price and currency_id need the prices:write scope, stock needs stock:write. Creating a product also needs prices:write, because a new variant needs a price. '
            . 'brand and categories accept an id or an exact name of an existing entity (use okay_brand_create / okay_category_create first). '
            . 'Texts (name, annotation, description, meta_*) are written only in the language of the call ("lang", default: main language); other languages keep their old texts, update them with another call that passes their "lang". '
            . 'A feature value is matched to an existing value of the feature by text (case-insensitive, in the language of the call, then in the main language); a new value is created only when none matches. '
            . 'A feature that is not linked to the main category of the product is linked to it when the manager has the "features" permission (shown in changes as categories_features[<feature_id>]); otherwise the item is an error. '
            . 'Images are checked before anything is written: one invalid image rejects the whole item, so drop it and retry. '
            . 'Run with dry_run: true first to see the changes.';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true];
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
        $id = ['type' => 'integer', 'minimum' => 1];
        $idOrName = ['oneOf' => [$id, ['type' => 'string', 'minLength' => 1, 'maxLength' => 512]]];

        return [
            'type' => 'object',
            'properties' => [
                'product_id' => $id + ['description' => 'Existing product to update. Omit to match by variant sku or create.'],
                'name' => ['type' => 'string', 'maxLength' => 512],
                'annotation' => ['type' => 'string', 'description' => 'Short HTML description (sanitized).'],
                'description' => ['type' => 'string', 'description' => 'Full HTML description (sanitized).'],
                'meta_title' => ['type' => 'string', 'maxLength' => 512],
                'meta_keywords' => ['type' => 'string', 'maxLength' => 512],
                'meta_description' => ['type' => 'string', 'maxLength' => 512],
                'brand' => $idOrName + ['description' => 'Brand id or exact name of an existing brand.'],
                'categories' => [
                    'type' => 'array',
                    'maxItems' => 50,
                    'items' => $idOrName,
                    'description' => 'Category ids or exact names; added to the product, existing ones are kept.',
                ],
                'main_category' => $idOrName,
                'variants' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => 100,
                    'description' => 'Matched by sku (case-insensitive). Unlisted variants are left untouched.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => FieldRules::SKU_MAX],
                            'name' => ['type' => 'string', 'maxLength' => 255],
                            'price' => ['type' => 'number', 'exclusiveMinimum' => 0, 'description' => 'Must be > 0. At most 2 decimals. Needs prices:write.'],
                            'compare_price' => ['type' => 'number', 'minimum' => 0, 'description' => 'Needs prices:write.'],
                            'stock' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => FieldRules::STOCK_MAX, 'description' => 'null means unlimited. Needs stock:write.'],
                            'currency_id' => $id + ['description' => 'Needs prices:write.'],
                        ],
                        'required' => ['sku'],
                        'additionalProperties' => false,
                    ],
                ],
                'images' => [
                    'type' => 'array',
                    'maxItems' => 10,
                    'items' => ['type' => 'string'],
                    'description' => 'Public https image URLs, appended to the gallery.',
                ],
                'features' => [
                    'type' => 'array',
                    'maxItems' => 100,
                    'description' => 'Feature values to add; an existing value of the feature is never changed.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'feature_id' => $id,
                            'value' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 512],
                        ],
                        'required' => ['feature_id', 'value'],
                        'additionalProperties' => false,
                    ],
                ],
                'lang' => self::langProperty(),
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
        $parser = new InputParser($this->images, $this->settings->allowedClasses());
        $input = $parser->parse($item, $principal);

        $productId = is_int($item['product_id'] ?? null) && $item['product_id'] > 0 ? $item['product_id'] : null;
        $found = $this->reader->locateProductIds($productId, self::skus($item));
        // Без цього агент бачив би лише «потрібна ціна > 0» й не знав, що з цим токеном товар не створити.
        if ($found === [] && $productId === null && !$principal->allows(Scope::PRICES_WRITE, [])) {
            throw new ItemRefused(['creating a product requires the ' . Scope::PRICES_WRITE . ' scope'], true);
        }
        if (is_array($input)) {
            throw new ItemRefused($input, $parser->scopeDenials() !== [], count($found) === 1 ? $found[0] : null);
        }

        return $this->writer->upsert($index, $input, $dryRun, in_array('features', $principal->managerPermissions, true));
    }

    /**
     * @param array<string, mixed> $item
     * @return list<string>
     */
    private static function skus(array $item): array
    {
        $skus = [];
        $variants = is_array($item['variants'] ?? null) ? array_slice($item['variants'], 0, self::MAX_LOOKUP_SKUS) : [];
        foreach ($variants as $variant) {
            if (is_array($variant) && is_string($variant['sku'] ?? null)) {
                $sku = FieldRules::normalizeSku($variant['sku']);
                if ($sku !== '' && mb_strlen($sku) <= FieldRules::SKU_MAX && FieldRules::skuProblem($sku) === null) {
                    $skus[] = $sku;
                }
            }
        }

        return array_values(array_unique($skus));
    }
}
