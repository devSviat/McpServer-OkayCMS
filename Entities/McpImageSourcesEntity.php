<?php

namespace Okay\Modules\Sviat\McpServer\Entities;

use Okay\Core\Entity\Entity;

/**
 * The URL an image row was added from. The core replaces the URL in images.filename with a
 * local name (600.jpg, 600_4.jpg) on first download and keeps no other record of it.
 */
class McpImageSourcesEntity extends Entity
{
    protected static $fields = [
        'id',
        'image_id',
        'product_id',
        'url',
    ];

    protected static $defaultOrderFields = ['id'];
    protected static $table = 'sviat__mcp_image_sources';
    protected static $tableAlias = 'mis';
}
