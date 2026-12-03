<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools;

final readonly class CallContext
{
    public function __construct(
        public string $requestId,
        public string $ip,
        public bool $dryRunAllowed = true,
    ) {}
}
