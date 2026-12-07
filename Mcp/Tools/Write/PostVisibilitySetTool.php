<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Write;

use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpBlogWriter;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogWriter;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ItemResult;
use Psr\Log\LoggerInterface;

final class PostVisibilitySetTool extends AbstractWriteTool
{
    public function __construct(
        McpCatalogWriter $writer,
        private McpBlogWriter $blogWriter,
        McpAuditHelper $audit,
        LoggerInterface $logger,
    ) {
        parent::__construct($writer, $audit, $logger);
    }

    public function name(): string
    {
        return 'okay_post_visibility_set';
    }

    public function description(): string
    {
        return 'Publish (visible: true) or hide (visible: false) blog posts (batch of up to ' . self::MAX_ITEMS . '). '
            . 'Publishing makes the post public on the shop site at once, so review it with okay_post_get first. '
            . 'This is the only way to make an agent-created post visible. Run with dry_run: true first.';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true];
    }

    public function requiredScope(): string
    {
        return Scope::BLOG_PUBLISH;
    }

    public function requiredPermissions(): array
    {
        return ['blog'];
    }

    protected function itemSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer', 'minimum' => 1],
                'visible' => ['type' => 'boolean'],
            ],
            'required' => ['id', 'visible'],
            'additionalProperties' => false,
        ];
    }

    protected function entityType(array $item): string
    {
        return 'post';
    }

    protected function process(int $index, array $item, Principal $principal, bool $dryRun): ItemResult
    {
        self::rejectUnknownKeys($item, ['id', 'visible']);
        $id = self::positiveId($item['id'] ?? null, 'id');
        if (!is_bool($item['visible'] ?? null)) {
            throw new ItemRefused(['visible: must be a boolean'], false, $id);
        }

        return $this->blogWriter->setPostVisibility($id, $item['visible'], $dryRun);
    }
}
