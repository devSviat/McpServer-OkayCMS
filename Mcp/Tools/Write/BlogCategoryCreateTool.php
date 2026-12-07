<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Write;

use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpBlogWriter;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogReader;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogWriter;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ItemResult;
use Psr\Log\LoggerInterface;

final class BlogCategoryCreateTool extends AbstractWriteTool
{
    public function __construct(
        McpCatalogWriter $writer,
        private McpBlogWriter $blogWriter,
        private McpCatalogReader $reader,
        McpAuditHelper $audit,
        LoggerInterface $logger,
    ) {
        parent::__construct($writer, $audit, $logger);
    }

    public function name(): string
    {
        return 'okay_blog_category_create';
    }

    public function description(): string
    {
        return 'Create blog categories (batch of up to ' . self::MAX_ITEMS . '). New categories are always hidden and cannot be published with this API. '
            . 'A category with the same name under the same parent is reported as an error with the id of the existing one, nothing is changed. '
            . 'Omit parent_id for a top-level category (find parent ids with okay_blog_info). Run with dry_run: true first.';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true];
    }

    public function requiredScope(): string
    {
        return Scope::BLOG_WRITE;
    }

    public function requiredPermissions(): array
    {
        return ['blog', 'blog_categories'];
    }

    protected function itemSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                'parent_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Existing parent blog category. Omit for top level.'],
                'lang' => self::langProperty(),
            ],
            'required' => ['name'],
            'additionalProperties' => false,
        ];
    }

    protected function entityType(array $item): string
    {
        return 'blog_category';
    }

    protected function process(int $index, array $item, Principal $principal, bool $dryRun): ItemResult
    {
        self::rejectUnknownKeys($item, ['name', 'parent_id', 'lang']);
        $name = self::cleanName($item['name'] ?? null);
        $parentId = array_key_exists('parent_id', $item) ? self::positiveId($item['parent_id'], 'parent_id') : null;
        $langId = self::languageId($item, $this->reader);

        return $this->blogWriter->createCategory($name, $parentId, $langId, $dryRun);
    }
}
