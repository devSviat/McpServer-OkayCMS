<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Catalog;

final readonly class ItemResult
{
    public const string CREATED = 'created';
    public const string UPDATED = 'updated';
    public const string DELETED = 'deleted';
    public const string UNCHANGED = 'unchanged';
    public const string ERROR = 'error';
    public const string DRY_RUN = 'dry_run';

    /**
     * @param string $status one of the status constants
     * @param list<string> $errors
     * @param array<string, mixed> $changes
     */
    public function __construct(
        public int $index,
        public string $status,
        public ?int $productId,
        public array $errors,
        public array $changes,
    ) {}

    /** @return array{index:int, status:string, product_id:?int, errors:list<string>, changes:array<string, mixed>} */
    public function toArray(): array
    {
        return [
            'index' => $this->index,
            'status' => $this->status,
            'product_id' => $this->productId,
            'errors' => $this->errors,
            'changes' => $this->changes,
        ];
    }
}
