<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Auth;

/** Єдине місце, де відкритий токен існує поза запитом клієнта: показується один раз при створенні. */
final readonly class IssuedToken
{
    public function __construct(
        public int $id,
        #[\SensitiveParameter] public string $plaintext,
    ) {}

    public function __debugInfo(): array
    {
        return ['id' => $this->id, 'plaintext' => '[REDACTED]'];
    }
}
