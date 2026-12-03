<?php

namespace Okay\Modules\Sviat\McpServer\Mcp;

final readonly class AuditEntry
{
    public const string STATUS_OK = 'ok';
    public const string STATUS_ERROR = 'error';
    public const string STATUS_DENIED = 'denied';
    public const string STATUS_DRY_RUN = 'dry_run';

    /** @param array<string, mixed>|null $changes */
    public function __construct(
        public string $tool,
        public string $status,
        public ?string $entityType = null,
        public ?int $entityId = null,
        public ?array $changes = null,
    ) {
        if (!in_array($status, [self::STATUS_OK, self::STATUS_ERROR, self::STATUS_DENIED, self::STATUS_DRY_RUN], true)) {
            throw new \InvalidArgumentException('Невідомий статус аудиту');
        }
        if ($tool === '' || strlen($tool) > 64) {
            throw new \InvalidArgumentException('Назва інструмента аудиту має бути 1..64 байти');
        }
        if ($entityType !== null && strlen($entityType) > 32) {
            throw new \InvalidArgumentException('entity_type аудиту має бути не довшим за 32 байти');
        }
    }
}
