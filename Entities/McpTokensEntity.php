<?php

namespace Okay\Modules\Sviat\McpServer\Entities;

use Okay\Core\Entity\Entity;

class McpTokensEntity extends Entity
{
    protected static $fields = [
        'id',
        'name',
        'token_hash',
        'token_hint',
        'manager_id',
        'scopes',
        'ip_allowlist',
        'expires_at',
        'created_at',
        'created_by_manager_id',
        'last_used_at',
        'last_used_ip',
        'revoked_at',
        'manager_password_fingerprint',
    ];

    protected static $defaultOrderFields = ['id DESC'];
    protected static $table = 'sviat__mcp_tokens';
    protected static $tableAlias = 'mt';

    public const string ORDER_REVOKED_NEWEST = 'revoked_newest';

    protected function customOrder($order = null, array $orderFields = [], array $additionalData = [])
    {
        if ($order === self::ORDER_REVOKED_NEWEST) {
            $orderFields = ['revoked_at DESC', 'id DESC'];
        }

        return parent::customOrder($order, $orderFields, $additionalData);
    }

    protected function filter__revoked(bool $revoked): void
    {
        $this->select->where($revoked ? 'mt.revoked_at IS NOT NULL' : 'mt.revoked_at IS NULL');
    }
}
