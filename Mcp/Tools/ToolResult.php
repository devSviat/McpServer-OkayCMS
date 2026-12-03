<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools;

final readonly class ToolResult
{
    /**
     * @param array<mixed> $structured порожній або асоціативний: MCP вимагає JSON-об'єкт, списки обгортати як ['items' => ...]
     */
    public function __construct(
        public bool $isError,
        public array $structured,
        public string $text,
    ) {
        if ($structured !== [] && array_is_list($structured)) {
            throw new \InvalidArgumentException('structuredContent must be an associative array');
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $result = ['content' => [['type' => 'text', 'text' => $this->text]]];
        if ($this->structured !== []) {
            $result['structuredContent'] = $this->structured;
        }
        $result['isError'] = $this->isError;

        return $result;
    }
}
