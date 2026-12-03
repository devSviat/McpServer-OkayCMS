<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Http;

final readonly class OutgoingResponse
{
    /** @param array<string, string> $headers */
    public function __construct(
        public int $status,
        public array $headers = [],
        public ?string $body = null,
    ) {}
}
