<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Catalog;

/** The writer's sku lookup is collation-insensitive: skus differing only by case are one variant. */
final readonly class VariantInput
{
    public function __construct(
        public string $sku,
        public ?string $name,
        public ?float $price,
        public ?float $comparePrice,
        public bool $stockProvided,
        public ?int $stock,
        public ?int $currencyId,
    ) {}
}
