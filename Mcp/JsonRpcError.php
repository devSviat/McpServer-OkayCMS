<?php

namespace Okay\Modules\Sviat\McpServer\Mcp;

final readonly class JsonRpcError
{
    public function __construct(
        public int $code,
        public string $message,
        public int|string|null $id = null,
    ) {}
}
