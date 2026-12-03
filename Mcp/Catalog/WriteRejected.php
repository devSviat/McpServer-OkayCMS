<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Catalog;

/** Item-level refusal: the writer rolls the item back and reports these messages to the agent. */
final class WriteRejected extends \RuntimeException
{
    /** @param list<string> $errors */
    public function __construct(
        public readonly array $errors,
        public readonly ?int $entityId = null,
    ) {
        parent::__construct(implode('; ', $errors));
    }
}
