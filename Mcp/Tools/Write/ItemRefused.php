<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Write;

/** Item-level refusal raised before the writer is reached; `denied` marks a missing scope or permission. */
final class ItemRefused extends \RuntimeException
{
    /** @param list<string> $errors */
    public function __construct(
        public readonly array $errors,
        public readonly bool $denied = false,
        public readonly ?int $entityId = null,
    ) {
        parent::__construct(implode('; ', $errors));
    }
}
