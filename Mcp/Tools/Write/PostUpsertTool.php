<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Write;

use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpBlogReader;
use Okay\Modules\Sviat\McpServer\Helpers\McpBlogWriter;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogWriter;
use Okay\Modules\Sviat\McpServer\Helpers\McpImageStore;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ItemResult;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\PostInput;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\WriteRejected;
use Okay\Modules\Sviat\McpServer\ModuleSettings;
use Psr\Log\LoggerInterface;

final class PostUpsertTool extends AbstractWriteTool
{
    public function __construct(
        McpCatalogWriter $writer,
        private McpBlogWriter $blogWriter,
        private McpBlogReader $blogReader,
        private McpImageStore $imageStore,
        McpAuditHelper $audit,
        LoggerInterface $logger,
        private ModuleSettings $settings,
    ) {
        parent::__construct($writer, $audit, $logger);
    }

    public function name(): string
    {
        return 'okay_post_upsert';
    }

    public function description(): string
    {
        return 'Create or update blog posts (batch of up to ' . self::MAX_ITEMS . '). Without id a post is created, with id it is updated. '
            . 'Merge semantics: only the fields you send change. New posts are always hidden; publish with okay_post_visibility_set. '
            . 'url is built from the name when omitted. annotation and description are HTML (sanitized). '
            . 'category_ids replaces the post categories, the first one is the main category (find ids with okay_blog_info). '
            . 'related_product_ids replaces the related products in the given order; one unknown product id rejects the whole item. '
            . 'Texts are written only in the language of the call ("lang", default: main language). '
            . 'image sets the cover: a public https URL that answers 200 without a redirect, or data_base64 with filename; '
            . 'JPEG, PNG, GIF or WebP up to 5 MB. It replaces the current cover, and the old file is deleted. '
            . 'A bad image rejects the whole item; at most ' . McpImageStore::MAX_DOWNLOADS_PER_CALL . ' url downloads per call. '
            . 'Run with dry_run: true first to see the changes.';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false];
    }

    public function requiredScope(): string
    {
        return Scope::BLOG_WRITE;
    }

    public function requiredPermissions(): array
    {
        return ['blog'];
    }

    protected function beginCall(): void
    {
        $this->imageStore->beginCall();
    }

    protected function itemSchema(): array
    {
        $id = ['type' => 'integer', 'minimum' => 1];

        return [
            'type' => 'object',
            'properties' => [
                'id' => $id + ['description' => 'Existing post to update. Omit to create.'],
                'name' => ['type' => 'string', 'maxLength' => 512],
                'url' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Slug: a-z, 0-9, "-", "_". Omit on create to build it from the name.'],
                'annotation' => ['type' => 'string', 'description' => 'Short HTML text (sanitized).'],
                'description' => ['type' => 'string', 'description' => 'Full HTML text (sanitized).'],
                'meta_title' => ['type' => 'string', 'maxLength' => 512],
                'meta_keywords' => ['type' => 'string', 'maxLength' => 512],
                'meta_description' => ['type' => 'string', 'maxLength' => 512],
                'category_ids' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 20, 'items' => $id, 'description' => 'Blog category ids; the first is the main one. Replaces the current list.'],
                'author_id' => $id,
                'read_time' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 65535, 'description' => 'Minutes.'],
                'show_table_content' => ['type' => 'boolean'],
                'date' => ['type' => 'string', 'description' => 'Publication date, e.g. "2026-12-31 10:00:00". Defaults to now on create.'],
                'updated_date' => ['type' => 'string', 'description' => 'Last update date, e.g. "2026-12-31".'],
                'related_product_ids' => ['type' => 'array', 'maxItems' => 50, 'items' => $id, 'description' => 'Replaces the related products in the given order; [] clears them.'],
                'image' => [
                    'type' => 'object',
                    'description' => 'Cover image, replaces the current one: exactly one of url or data_base64 with filename. JPEG, PNG, GIF or WebP, up to 5 MB.',
                    'properties' => [
                        'url' => ['type' => 'string', 'description' => 'Public https URL of the image itself; redirects are refused.'],
                        'data_base64' => ['type' => 'string', 'description' => 'Image bytes in base64. The whole request is limited to 1 MB.'],
                        'filename' => ['type' => 'string', 'description' => 'Original file name; the saved name is built from it.'],
                    ],
                    'additionalProperties' => false,
                ],
                'lang' => self::langProperty(),
            ],
            'additionalProperties' => false,
        ];
    }

    protected function entityType(array $item): string
    {
        return 'post';
    }

    protected function process(int $index, array $item, Principal $principal, bool $dryRun): ItemResult
    {
        $input = PostInput::fromArray($item, $this->blogReader, $this->settings->allowedClasses());
        // Downloaded before the writer takes the catalog lock: a fetch may take up to McpImageStore::TIMEOUT seconds.
        try {
            $image = $input->image === null ? null : $this->imageStore->payloadFor($input->image);
        } catch (WriteRejected $e) {
            throw new ItemRefused($e->errors, false, $input->postId);
        }

        return $this->blogWriter->upsertPost($index, $input, $dryRun, $image);
    }
}
