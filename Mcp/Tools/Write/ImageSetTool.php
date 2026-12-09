<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Write;

use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogWriter;
use Okay\Modules\Sviat\McpServer\Helpers\McpImageStore;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ImagePayload;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ItemResult;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\WriteRejected;
use Psr\Log\LoggerInterface;

final class ImageSetTool extends AbstractWriteTool
{
    /** Manager permission an entity type needs on top of the `products` one of the tool. */
    private const array ENTITY_PERMISSION = ['category' => 'categories', 'brand' => 'brands', 'product' => 'products'];

    public function __construct(
        McpCatalogWriter $writer,
        private McpImageStore $imageStore,
        McpAuditHelper $audit,
        LoggerInterface $logger,
    ) {
        parent::__construct($writer, $audit, $logger);
    }

    public function name(): string
    {
        return 'okay_image_set';
    }

    public function description(): string
    {
        return 'Set the image of categories or brands, or replace one image of a product (batch of up to ' . self::MAX_ITEMS . '). '
            . 'Give exactly one source per item: url (a public https URL that answers 200 without a redirect) or data_base64 with filename. '
            . 'JPEG, PNG, GIF or WebP up to 5 MB; the whole request is limited to 1 MB, so prefer url; at most ' . McpImageStore::MAX_DOWNLOADS_PER_CALL . ' url downloads per call. '
            . 'The new image replaces the current one under a new file name, and the old file with its resized copies is deleted. '
            . 'For a product, image is the number of the image in the images list of okay_product_get, from 1; without it the main image is replaced. '
            . 'New product images are added through okay_products_upsert, post covers through okay_post_upsert. '
            . 'Each item needs the manager permission for its entity. Run with dry_run: true first: it checks the image without saving it.';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false];
    }

    public function requiredScope(): string
    {
        return Scope::CATALOG_WRITE;
    }

    public function requiredPermissions(): array
    {
        return ['products'];
    }

    protected function beginCall(): void
    {
        $this->imageStore->beginCall();
    }

    protected function itemSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'entity' => ['type' => 'string', 'enum' => array_keys(self::ENTITY_PERMISSION)],
                'id' => ['type' => 'integer', 'minimum' => 1],
                'image' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Product only: number of the image in okay_product_get images, from 1. Omit to replace the main image.'],
                'url' => ['type' => 'string', 'description' => 'Public https URL of the image itself; redirects are refused.'],
                'data_base64' => ['type' => 'string', 'description' => 'Image bytes in base64, together with filename.'],
                'filename' => ['type' => 'string', 'description' => 'Original file name; the saved name is built from it.'],
            ],
            'required' => ['entity', 'id'],
            'additionalProperties' => false,
        ];
    }

    protected function entityType(array $item): string
    {
        $type = $item['entity'] ?? null;

        return is_string($type) && isset(self::ENTITY_PERMISSION[$type]) ? $type : 'unknown';
    }

    protected function process(int $index, array $item, Principal $principal, bool $dryRun): ItemResult
    {
        self::rejectUnknownKeys($item, ['entity', 'id', 'image', 'url', 'data_base64', 'filename']);
        $entity = $item['entity'] ?? null;
        if (!is_string($entity) || !isset(self::ENTITY_PERMISSION[$entity])) {
            throw new ItemRefused(['entity: must be one of ' . implode(', ', array_keys(self::ENTITY_PERMISSION))
                . '; post covers go through okay_post_upsert']);
        }
        if (!in_array(self::ENTITY_PERMISSION[$entity], $principal->managerPermissions, true)) {
            throw new ItemRefused(['entity: the manager lacks the "' . self::ENTITY_PERMISSION[$entity] . '" permission'], true);
        }
        $id = self::positiveId($item['id'] ?? null, 'id');
        if ($entity === 'product') {
            return $this->processProduct($index, $item, $id, $dryRun);
        }
        if (array_key_exists('image', $item)) {
            throw new ItemRefused(['image: only for entity product'], false, $id);
        }

        if ($this->imageStore->currentImage($entity, $id) === null) {
            throw new ItemRefused([$entity . ' ' . $id . ' not found'], false, $id);
        }

        // Downloaded before the catalog lock is taken: a fetch may take up to McpImageStore::TIMEOUT seconds.
        try {
            $payload = $this->imageStore->payloadFor(array_diff_key($item, ['entity' => true, 'id' => true]));
        } catch (WriteRejected $e) {
            throw new ItemRefused($e->errors, false, $id);
        }

        return $this->imageStore->attach($entity, $payload, fn(\Closure $store): ItemResult => $this->writer->atomic(
            $index,
            fn(): ItemResult => $this->write($index, $entity, $id, $payload, $store, $dryRun),
            !$dryRun,
        ));
    }

    /** @param array<string, mixed> $item */
    private function processProduct(int $index, array $item, int $productId, bool $dryRun): ItemResult
    {
        $number = array_key_exists('image', $item) ? self::positiveId($item['image'], 'image') : null;
        try {
            $this->imageStore->productImageRow($productId, $number);
            $payload = $this->imageStore->payloadFor(array_diff_key($item, ['entity' => true, 'id' => true, 'image' => true]));
        } catch (WriteRejected $e) {
            throw new ItemRefused($e->errors, false, $productId);
        }
        $url = is_string($item['url'] ?? null) ? $item['url'] : null;

        return $this->imageStore->attach('product_image', $payload, fn(\Closure $store): ItemResult => $this->writer->atomic(
            $index,
            fn(): ItemResult => $this->writeProduct($index, $productId, $number, $url, $payload, $store, $dryRun),
            !$dryRun,
        ));
    }

    /** @param \Closure(int): \Okay\Modules\Sviat\McpServer\Mcp\Catalog\StoredImage $store */
    private function writeProduct(int $index, int $productId, ?int $number, ?string $url, ImagePayload $payload, \Closure $store, bool $dryRun): ItemResult
    {
        // Resolved again under the catalog lock: another writer may have reordered or removed images since.
        [$row, $resolved] = $this->imageStore->productImageRow($productId, $number);
        $context = ['image_number' => $resolved, 'previous' => (string) $this->imageStore->currentImage('product_image', $row)];
        if ($dryRun) {
            return new ItemResult($index, ItemResult::DRY_RUN, $productId, [], $payload->auditChanges(null) + $context);
        }

        $stored = $store($row);
        if ($this->imageStore->currentImage('product_image', $row) !== $stored->name) {
            throw new WriteRejected(['image: write did not persist; nothing was saved, see the shop log'], $productId);
        }
        $this->imageStore->replaceProductImageSource($row, $productId, $url);

        return new ItemResult($index, ItemResult::UPDATED, $productId, [], $payload->auditChanges($stored->name) + $context);
    }

    /** @param \Closure(int): \Okay\Modules\Sviat\McpServer\Mcp\Catalog\StoredImage $store */
    private function write(int $index, string $entity, int $id, ImagePayload $payload, \Closure $store, bool $dryRun): ItemResult
    {
        if ($this->imageStore->currentImage($entity, $id) === null) {
            throw new WriteRejected([$entity . ' ' . $id . ' not found'], $id);
        }
        if ($dryRun) {
            return new ItemResult($index, ItemResult::DRY_RUN, $id, [], $payload->auditChanges(null));
        }

        $stored = $store($id);
        if ($this->imageStore->currentImage($entity, $id) !== $stored->name) {
            throw new WriteRejected(['image: write did not persist; nothing was saved, see the shop log'], $id);
        }

        return new ItemResult($index, ItemResult::UPDATED, $id, [], $payload->auditChanges($stored->name));
    }
}
