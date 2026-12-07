<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Read;

use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpBlogReader;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogReader;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope;
use Psr\Log\LoggerInterface;

abstract class AbstractBlogReadTool extends AbstractReadTool
{
    public function __construct(
        protected McpBlogReader $blog,
        McpCatalogReader $reader,
        McpAuditHelper $audit,
        LoggerInterface $logger,
    ) {
        parent::__construct($reader, $audit, $logger);
    }

    public function requiredScope(): string
    {
        return Scope::BLOG_READ;
    }

    public function requiredPermissions(): array
    {
        return ['blog'];
    }
}
