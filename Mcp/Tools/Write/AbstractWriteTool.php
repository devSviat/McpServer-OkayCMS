<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Write;

use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogReader;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogWriter;
use Okay\Modules\Sviat\McpServer\Mcp\AuditEntry;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ItemResult;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\WriteRejected;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\AngleBracketReference;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\TextField;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\CallContext;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\ToolInterface;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\ToolResult;
use Psr\Log\LoggerInterface;

/**
 * Batch envelope shared by the write tools: validates `items` / `dry_run`, runs each item on its own,
 * and writes one audit row per item. One failing item never affects the others.
 */
abstract class AbstractWriteTool implements ToolInterface
{
    public const int MAX_ITEMS = 50;
    private const int NAME_MAX = 255;

    private const string DENIED = 'denied';
    private const array SUMMARY_ORDER = [
        ItemResult::CREATED, ItemResult::UPDATED, ItemResult::DELETED, ItemResult::UNCHANGED, ItemResult::ERROR, self::DENIED, ItemResult::DRY_RUN,
    ];
    private const string INTERNAL_ERROR = 'internal error; the item was not saved, see the shop log.';

    public function __construct(
        protected McpCatalogWriter $writer,
        private McpAuditHelper $audit,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param array<string, mixed> $item a JSON object, still untrusted
     * @throws ItemRefused
     */
    abstract protected function process(int $index, array $item, Principal $principal, bool $dryRun): ItemResult;

    /** @return array<string, mixed> JSON Schema of one element of `items` */
    abstract protected function itemSchema(): array;

    /** Entity type recorded in the audit row. */
    abstract protected function entityType(array $item): string;

    /** Result key of the id: `product_id` or `entity_id`. */
    protected function idKey(): string
    {
        return 'entity_id';
    }

    final public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'items' => [
                    'type' => 'array',
                    'description' => 'Items to process, 1 to ' . self::MAX_ITEMS . '. Each item is handled independently; one failing item does not stop the others.',
                    'minItems' => 1,
                    'maxItems' => self::MAX_ITEMS,
                    'items' => $this->itemSchema(),
                ],
                'dry_run' => [
                    'type' => 'boolean',
                    'default' => false,
                    'description' => 'If true, validate and report the changes without writing anything. Default false. Use it first.',
                ],
            ],
            'required' => ['items'],
            'additionalProperties' => false,
        ];
    }

    /** Resets per-call state; the tool object itself lives for the whole PHP request. */
    protected function beginCall(): void
    {
    }

    final public function call(array $args, Principal $principal, CallContext $ctx): ToolResult
    {
        try {
            [$items, $dryRun] = $this->batch($args);
        } catch (\InvalidArgumentException $e) {
            $this->writeAudit($principal, $ctx, new AuditEntry($this->name(), AuditEntry::STATUS_ERROR));

            return new ToolResult(true, [], $e->getMessage());
        }
        $this->beginCall();

        $results = [];
        $summary = array_fill_keys(self::SUMMARY_ORDER, 0);
        foreach ($items as $index => $item) {
            [$result, $auditStatus] = $this->runItem($index, $item, $principal, $dryRun, $ctx->requestId);
            $summary[$result['status']]++;
            $results[] = $result;

            $entityId = $result[$this->idKey()] ?? null;
            $this->writeAudit($principal, $ctx, new AuditEntry(
                $this->name(),
                $auditStatus,
                is_array($item) ? $this->entityType($item) : null,
                is_int($entityId) ? $entityId : null,
                $result['changes'] === [] ? null : $result['changes'],
            ));
        }

        $failed = $summary[ItemResult::ERROR] + $summary[self::DENIED];

        $structured = ['results' => $results, 'summary' => $summary];

        return new ToolResult(
            $failed === count($items),
            $structured,
            ($dryRun ? 'dry run: ' : '') . self::summaryText($summary) . "\n"
                . json_encode($structured, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        );
    }

    /**
     * @param array<string, mixed> $args
     * @return array{0: list<mixed>, 1: bool}
     */
    private function batch(array $args): array
    {
        $unknown = array_diff(array_keys($args), ['items', 'dry_run']);
        if ($unknown !== []) {
            throw new \InvalidArgumentException('Unknown argument(s): ' . implode(', ', array_map(strval(...), $unknown)));
        }
        $items = $args['items'] ?? null;
        if (!is_array($items) || !array_is_list($items) || $items === []) {
            throw new \InvalidArgumentException('"items" must be a non-empty array');
        }
        if (count($items) > self::MAX_ITEMS) {
            throw new \InvalidArgumentException('"items" holds ' . count($items) . ' elements; at most ' . self::MAX_ITEMS . ' per call, split the batch');
        }
        $dryRun = $args['dry_run'] ?? false;
        if (!is_bool($dryRun)) {
            throw new \InvalidArgumentException('"dry_run" must be a boolean');
        }

        return [$items, $dryRun];
    }

    /** @return array{0: array<string, mixed>, 1: string} the result row and the audit status */
    private function runItem(int $index, mixed $item, Principal $principal, bool $dryRun, string $requestId): array
    {
        try {
            if (!is_array($item) || ($item !== [] && array_is_list($item))) {
                throw new ItemRefused(['item must be an object']);
            }
            $result = $this->process($index, $item, $principal, $dryRun);

            return [
                $this->row($index, $result->status, $result->productId, $result->errors, $result->changes),
                match ($result->status) {
                    ItemResult::ERROR => AuditEntry::STATUS_ERROR,
                    ItemResult::DRY_RUN => AuditEntry::STATUS_DRY_RUN,
                    default => AuditEntry::STATUS_OK,
                },
            ];
        } catch (ItemRefused $e) {
            return [
                $this->row($index, $e->denied ? self::DENIED : ItemResult::ERROR, $e->entityId, $e->errors, []),
                $e->denied ? AuditEntry::STATUS_DENIED : AuditEntry::STATUS_ERROR,
            ];
        } catch (WriteRejected $e) {
            return [$this->row($index, ItemResult::ERROR, $e->entityId, $e->errors, []), AuditEntry::STATUS_ERROR];
        } catch (\Throwable $e) {
            $this->logger->error('McpServer: ' . $this->name() . ' item ' . $index . ' failed (request ' . $requestId . '): ' . $e->getMessage());

            return [$this->row($index, ItemResult::ERROR, null, [self::INTERNAL_ERROR . ' Reference: ' . $requestId], []), AuditEntry::STATUS_ERROR];
        }
    }

    /**
     * @param list<string> $errors
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private function row(int $index, string $status, ?int $id, array $errors, array $changes): array
    {
        return ['index' => $index, 'status' => $status, $this->idKey() => $id, 'errors' => $errors, 'changes' => $changes];
    }

    /** Failure of the audit log must not undo or hide a write that has already happened. */
    private function writeAudit(Principal $principal, CallContext $ctx, AuditEntry $entry): void
    {
        try {
            $this->audit->record($principal, $ctx->ip, $ctx->requestId, $entry);
        } catch (\Throwable $e) {
            $this->logger->error('McpServer: audit write failed for ' . $this->name() . ': ' . $e->getMessage());
        }
    }

    /** @param array<string, int> $summary */
    private static function summaryText(array $summary): string
    {
        $parts = [];
        foreach ($summary as $status => $count) {
            if ($count > 0) {
                $parts[] = $count . ' ' . str_replace('_', ' ', $status);
            }
        }

        return implode(', ', $parts);
    }

    /**
     * @param array<string, mixed> $item
     * @param list<string> $allowed
     * @throws ItemRefused
     */
    protected static function rejectUnknownKeys(array $item, array $allowed): void
    {
        $unknown = array_diff(array_keys($item), $allowed);
        if ($unknown !== []) {
            throw new ItemRefused(array_map(static fn(int|string $key): string => $key . ': unknown field', array_values($unknown)));
        }
    }

    protected static function positiveId(mixed $value, string $field): int
    {
        if (!is_int($value) || $value < 1) {
            throw new ItemRefused([$field . ': must be a positive integer']);
        }

        return $value;
    }

    protected static function cleanName(mixed $value, bool $encodeQuotes = false): string
    {
        if (!is_string($value)) {
            throw new ItemRefused(['name: must be a string']);
        }
        try {
            $name = TextField::clean($value);
        } catch (AngleBracketReference $e) {
            throw new ItemRefused(['name: ' . $e->getMessage()]);
        }
        if ($name === '' || mb_strlen($name) > self::NAME_MAX) {
            throw new ItemRefused(['name: must be 1 to ' . self::NAME_MAX . ' characters']);
        }

        return $encodeQuotes ? self::encodedName('name', $name, self::NAME_MAX) : $name;
    }

    /** @throws ItemRefused */
    protected static function encodedName(string $field, string $name, int $columnLength): string
    {
        return TextField::encodeQuotesWithin($name, $columnLength) ?? throw new ItemRefused([
            $field . ': too long once quotes are stored as HTML entities (a quote takes 6 of the ' . $columnLength . ' characters)',
        ]);
    }

    /**
     * @param array<string, mixed> $item
     * @throws ItemRefused
     */
    protected static function languageId(array $item, McpCatalogReader $reader): ?int
    {
        if (!array_key_exists('lang', $item)) {
            return null;
        }
        if (!is_string($item['lang'])) {
            throw new ItemRefused(['lang: must be a language code']);
        }
        try {
            return $reader->languageId($item['lang']);
        } catch (\InvalidArgumentException $e) {
            throw new ItemRefused(['lang: ' . $e->getMessage()]);
        }
    }

    protected static function langProperty(): array
    {
        return ['type' => 'string', 'description' => 'Language code from okay_shop_info (e.g. "ua"). Defaults to the shop main language.'];
    }
}
