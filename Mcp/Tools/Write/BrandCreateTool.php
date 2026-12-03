<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Write;

use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogReader;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogWriter;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ItemResult;
use Psr\Log\LoggerInterface;

final class BrandCreateTool extends AbstractWriteTool
{
    public function __construct(
        McpCatalogWriter $writer,
        private McpCatalogReader $reader,
        McpAuditHelper $audit,
        LoggerInterface $logger,
    ) {
        parent::__construct($writer, $audit, $logger);
    }

    public function name(): string
    {
        return 'okay_brand_create';
    }

    public function description(): string
    {
        return 'Create brands (batch of up to ' . self::MAX_ITEMS . '). New brands are always hidden; publish with okay_visibility_set. '
            . 'A brand whose name already exists (case-insensitive) is reported as an error with the id of the existing one, nothing is changed. '
            . 'Run with dry_run: true first.';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true];
    }

    public function requiredScope(): string
    {
        return Scope::CATALOG_WRITE;
    }

    public function requiredPermissions(): array
    {
        return ['brands'];
    }

    protected function itemSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                'lang' => self::langProperty(),
            ],
            'required' => ['name'],
            'additionalProperties' => false,
        ];
    }

    protected function entityType(array $item): string
    {
        return 'brand';
    }

    protected function process(int $index, array $item, Principal $principal, bool $dryRun): ItemResult
    {
        self::rejectUnknownKeys($item, ['name', 'lang']);
        $name = self::cleanName($item['name'] ?? null);
        $langId = self::languageId($item, $this->reader);

        return $this->writer->createBrand($name, $langId, $dryRun);
    }
}
