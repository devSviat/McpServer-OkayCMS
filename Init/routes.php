<?php

namespace Okay\Modules\Sviat\McpServer\Init;

use Okay\Modules\Sviat\McpServer\Controllers\McpController;

return [
    'Sviat_McpServer_endpoint' => [
        'slug' => '/mcp',
        'always_active' => true,
        'params' => [
            'controller' => McpController::class,
            'method' => 'handle',
        ],
    ],
];
