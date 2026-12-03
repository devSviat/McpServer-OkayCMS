<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools;

use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;

interface ToolInterface
{
    public function name(): string;

    public function description(): string;

    /** @return array<string, mixed> JSON Schema */
    public function inputSchema(): array;

    /** @return array<string, bool> readOnlyHint, destructiveHint, idempotentHint */
    public function annotations(): array;

    public function requiredScope(): string;

    /** @return list<string> */
    public function requiredPermissions(): array;

    /** @param array<string, mixed> $args */
    public function call(array $args, Principal $principal, CallContext $ctx): ToolResult;
}
