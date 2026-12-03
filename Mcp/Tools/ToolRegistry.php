<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools;

use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;

final class ToolRegistry
{
    /** @var array<string, ToolInterface> */
    private array $tools = [];

    /** @param list<ToolInterface> $tools */
    public function __construct(array $tools)
    {
        foreach ($tools as $tool) {
            $this->tools[$tool->name()] = $tool;
        }
    }

    public function add(ToolInterface $tool): void
    {
        $this->tools[$tool->name()] = $tool;
    }

    /** @return list<ToolInterface> */
    public function listFor(Principal $principal): array
    {
        return array_values(array_filter(
            $this->tools,
            static fn(ToolInterface $tool): bool => $principal->allows($tool->requiredScope(), $tool->requiredPermissions()),
        ));
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->tools);
    }

    public function find(string $name): ?ToolInterface
    {
        return $this->tools[$name] ?? null;
    }
}
