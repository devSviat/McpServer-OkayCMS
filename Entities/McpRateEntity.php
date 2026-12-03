<?php

namespace Okay\Modules\Sviat\McpServer\Entities;

use Okay\Core\Entity\Entity;

class McpRateEntity extends Entity
{
    protected static $fields = [
        'bucket',
        'window_start',
        'hits',
    ];

    protected static $defaultOrderFields = ['window_start DESC'];
    protected static $table = 'sviat__mcp_rate';
    protected static $tableAlias = 'mr';
}
