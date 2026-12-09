<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Write;

use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogFixer;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogWriter;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ItemResult;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\AngleBracketReference;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\TextField;
use Psr\Log\LoggerInterface;

final class FeatureValuesMergeTool extends AbstractWriteTool
{
    private const array MERGE_KEYS = ['from_value_id', 'to_value_id'];
    private const array RENAME_KEYS = ['value_id', 'rename_to'];

    public function __construct(
        McpCatalogWriter $writer,
        private McpCatalogFixer $fixer,
        McpAuditHelper $audit,
        LoggerInterface $logger,
    ) {
        parent::__construct($writer, $audit, $logger);
    }

    public function name(): string
    {
        return 'okay_feature_values_merge';
    }

    public function description(): string
    {
        return 'Merge duplicate feature values or rename one (batch of up to ' . self::MAX_ITEMS . '). Each item is either {from_value_id, to_value_id} or {value_id, rename_to}. '
            . 'Merge: both values must belong to the same feature; products of from_value_id are moved to to_value_id (a product that has both keeps one link), then from_value_id is deleted with its translations and case values (aliases). '
            . 'The result shows the number of products, the filter address part (translit) of both values, languages where from_value_id had a translation that to_value_id lacks (not copied), '
            . 'and a warning when brand + feature landing pages of the deleted value will answer 404 (no redirect is made). '
            . 'Rename: changes the text in the main language only; the filter address (translit) and the translations stay; a text another value of the feature already has is refused, merge instead. '
            . 'The change is public at once. Run with dry_run: true first.';
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true];
    }

    public function requiredScope(): string
    {
        return Scope::CATALOG_WRITE;
    }

    public function requiredPermissions(): array
    {
        return ['products', 'features'];
    }

    protected function beginCall(): void
    {
        $this->fixer->startCall();
    }

    protected function itemSchema(): array
    {
        $id = static fn(string $description): array => ['type' => 'integer', 'minimum' => 1, 'description' => $description];

        return [
            'type' => 'object',
            'properties' => [
                'from_value_id' => $id('Merge: the value to remove; its products move to to_value_id.'),
                'to_value_id' => $id('Merge: the value that stays; the same feature as from_value_id.'),
                'value_id' => $id('Rename: the value to rename.'),
                'rename_to' => ['type' => 'string', 'minLength' => 1, 'maxLength' => McpCatalogFixer::VALUE_MAX, 'description' => 'Rename: the new text in the main language.'],
            ],
            'additionalProperties' => false,
        ];
    }

    protected function entityType(array $item): string
    {
        return 'feature_value';
    }

    protected function process(int $index, array $item, Principal $principal, bool $dryRun): ItemResult
    {
        self::rejectUnknownKeys($item, [...self::MERGE_KEYS, ...self::RENAME_KEYS]);
        $isMerge = array_intersect(self::MERGE_KEYS, array_keys($item)) !== [];
        $isRename = array_intersect(self::RENAME_KEYS, array_keys($item)) !== [];
        if ($isMerge === $isRename) {
            throw new ItemRefused(['pass either from_value_id and to_value_id (merge) or value_id and rename_to (rename), not both and not neither']);
        }

        if ($isMerge) {
            self::requireAll($item, self::MERGE_KEYS);

            return $this->fixer->mergeValues(
                $index,
                self::positiveId($item['from_value_id'], 'from_value_id'),
                self::positiveId($item['to_value_id'], 'to_value_id'),
                $dryRun,
            );
        }
        self::requireAll($item, self::RENAME_KEYS);

        return $this->fixer->renameValue($index, self::positiveId($item['value_id'], 'value_id'), $this->newText($item['rename_to']), $dryRun);
    }

    /**
     * @param array<string, mixed> $item
     * @param list<string> $keys
     */
    private static function requireAll(array $item, array $keys): void
    {
        $missing = array_diff($keys, array_keys($item));
        if ($missing !== []) {
            throw new ItemRefused(array_map(static fn(string $key): string => $key . ': required', array_values($missing)));
        }
    }

    private function newText(mixed $value): string
    {
        if (!is_string($value)) {
            throw new ItemRefused(['rename_to: must be a string']);
        }
        try {
            $text = TextField::clean($value);
        } catch (AngleBracketReference $e) {
            throw new ItemRefused(['rename_to: ' . $e->getMessage()]);
        }
        if ($text === '' || mb_strlen($text) > McpCatalogFixer::VALUE_MAX) {
            throw new ItemRefused(['rename_to: must be 1 to ' . McpCatalogFixer::VALUE_MAX . ' characters']);
        }

        return $text;
    }
}
