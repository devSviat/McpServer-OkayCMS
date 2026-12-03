<?php

namespace Okay\Modules\Sviat\McpServer\Entities;

use Okay\Core\Entity\Entity;

class McpAuditEntity extends Entity
{
    protected static $fields = [
        'id',
        'created_at',
        'token_id',
        'manager_id',
        'ip',
        'tool',
        'status',
        'entity_type',
        'entity_id',
        'changes',
        'request_id',
    ];

    protected static $defaultOrderFields = ['created_at DESC', 'id DESC'];
    protected static $table = 'sviat__mcp_audit';
    protected static $tableAlias = 'ma';

    protected function filter__created_before(string $moment): void
    {
        $this->select->where('ma.created_at < :created_before');
        $this->select->bindValue('created_before', $moment);
    }
}
