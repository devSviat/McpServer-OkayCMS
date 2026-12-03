<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Catalog;

final readonly class ProductInput
{
    /**
     * Variants are matched by sku case-insensitively (database collation).
     * `lang` is a language code: the parser has no database, so the writer resolves it to an id.
     *
     * @param list<int|string> $categories
     * @param list<VariantInput> $variants
     * @param list<string> $imageUrls
     * @param list<array{feature_id:int, value:string}> $features
     */
    public function __construct(
        public ?int $productId,
        public ?string $name,
        public ?string $annotation,
        public ?string $description,
        public ?string $metaTitle,
        public ?string $metaKeywords,
        public ?string $metaDescription,
        public ?int $brandId,
        public ?string $brandName,
        public array $categories,
        public int|string|null $mainCategory,
        public array $variants,
        public array $imageUrls,
        public array $features,
        public ?string $lang,
    ) {}
}
