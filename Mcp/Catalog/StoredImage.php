<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Catalog;

/** Result of McpImageStore::store(): pass $previous to discardPrevious() once the transaction commits. */
final readonly class StoredImage
{
    /** @param string $previous the entity's image before the write, '' if it had none */
    public function __construct(
        public string $name,
        public string $previous,
    ) {
    }
}
