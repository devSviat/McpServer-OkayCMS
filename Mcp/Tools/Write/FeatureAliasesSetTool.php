<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Write;

use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogReader;
use Okay\Modules\Sviat\McpServer\Helpers\McpCatalogWriter;
use Okay\Modules\Sviat\McpServer\Helpers\McpSeoPatternsWriter;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ItemResult;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\AngleBracketReference;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\TextField;
use Psr\Log\LoggerInterface;

final class FeatureAliasesSetTool extends AbstractWriteTool
{
    private const int TEXT_MAX = 255;

    /** Keys each op accepts besides `op` and `lang`. */
    private const array OP_KEYS = [
        'alias' => ['id', 'variable', 'name', 'delete', 'confirm_variable'],
        'feature_value' => ['feature_id', 'alias_id', 'value'],
        'option_value' => ['feature_value_id', 'alias_id', 'value'],
    ];

    public function __construct(
        McpCatalogWriter $writer,
        private McpSeoPatternsWriter $patternsWriter,
        private McpCatalogReader $reader,
        McpAuditHelper $audit,
        LoggerInterface $logger,
    ) {
        parent::__construct($writer, $audit, $logger);
    }

    public function name(): string
    {
        return 'okay_feature_aliases_set';
    }

    public function description(): string
    {
        return 'Create, rename or delete grammatical cases (aliases) and write their values (batch of up to ' . self::MAX_ITEMS . '). Each item has "op": '
            . '"alias" creates a case (name, optional variable: a-z, 0-9, _; taken is refused; omitted means the shop generates one from the name and the result shows it), '
            . 'renames it (id and name; the variable never changes) or deletes it (id or variable, delete: true and confirm_variable equal to its variable; this also deletes the case values of all features and feature values in all languages); '
            . '"feature_value" sets the case text of a feature (feature_id, alias_id, value) for one language; '
            . '"option_value" sets the case text of a feature value (feature_value_id, alias_id, value) for one language. '
            . 'The language is "lang", the main language when omitted. An empty value clears the text; a feature text empty in all languages removes its row. '
            . 'Texts are plain text up to ' . self::TEXT_MAX . ' characters. Templates use the cases as {$f_alias_<variable>} and {$o_alias_<variable>}; read the current ones with okay_seo_patterns_get (kind alias). '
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
        return ['products', 'features_aliases'];
    }

    protected function itemSchema(): array
    {
        $id = static fn(string $description): array => ['type' => 'integer', 'minimum' => 1, 'description' => $description];

        return [
            'type' => 'object',
            'properties' => [
                'op' => ['type' => 'string', 'enum' => McpSeoPatternsWriter::ALIAS_OPS],
                'lang' => self::langProperty(),
                'id' => $id('op alias: the case to rename or delete.'),
                'variable' => ['type' => 'string', 'maxLength' => McpSeoPatternsWriter::ALIAS_VARIABLE_MAX, 'description' => 'op alias: a-z, 0-9 and _. Names a new case, or finds the case to delete.'],
                'name' => ['type' => 'string', 'maxLength' => self::TEXT_MAX, 'description' => 'op alias: the name of the case in the language.'],
                'delete' => ['type' => 'boolean', 'description' => 'op alias: delete the case and its values in all languages; needs confirm_variable.'],
                'confirm_variable' => ['type' => 'string', 'description' => 'op alias with delete: must equal the variable of the case.'],
                'feature_id' => $id('op feature_value: the feature.'),
                'feature_value_id' => $id('op option_value: the feature value.'),
                'alias_id' => $id('op feature_value and option_value: the case.'),
                'value' => ['type' => 'string', 'maxLength' => self::TEXT_MAX, 'description' => 'op feature_value and option_value: the text in the case; empty clears it.'],
            ],
            'required' => ['op'],
            'additionalProperties' => false,
        ];
    }

    protected function entityType(array $item): string
    {
        return match ($item['op'] ?? null) {
            'feature_value' => 'feature_alias_value',
            'option_value' => 'feature_value_alias',
            default => 'feature_alias',
        };
    }

    protected function process(int $index, array $item, Principal $principal, bool $dryRun): ItemResult
    {
        $op = $item['op'] ?? null;
        if (!is_string($op) || !in_array($op, McpSeoPatternsWriter::ALIAS_OPS, true)) {
            throw new ItemRefused(['op: must be one of ' . implode(', ', McpSeoPatternsWriter::ALIAS_OPS)]);
        }
        self::rejectUnknownKeys($item, ['op', 'lang', ...self::OP_KEYS[$op]]);
        $langId = self::languageId($item, $this->reader);

        $fields = match ($op) {
            'alias' => $this->caseFields($item),
            'feature_value' => [
                'feature_id' => self::positiveId($item['feature_id'] ?? null, 'feature_id'),
                'alias_id' => self::positiveId($item['alias_id'] ?? null, 'alias_id'),
                'value' => self::text($item, 'value', true),
            ],
            default => [
                'feature_value_id' => self::positiveId($item['feature_value_id'] ?? null, 'feature_value_id'),
                'alias_id' => self::positiveId($item['alias_id'] ?? null, 'alias_id'),
                'value' => self::text($item, 'value', true),
            ],
        };

        $result = $this->patternsWriter->setAlias($index, $op, $fields, $langId, $dryRun);

        return new ItemResult($index, $result->status, $result->productId, $result->errors, $result->changes);
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function caseFields(array $item): array
    {
        $delete = $item['delete'] ?? false;
        if (!is_bool($delete)) {
            throw new ItemRefused(['delete: must be a boolean']);
        }
        $fields = ['delete' => $delete];
        if (array_key_exists('id', $item)) {
            $fields['id'] = self::positiveId($item['id'], 'id');
        }
        if (array_key_exists('variable', $item)) {
            $variable = $item['variable'];
            if (!is_string($variable) || preg_match('/^[a-z0-9_]+$/', $variable) !== 1 || strlen($variable) > McpSeoPatternsWriter::ALIAS_VARIABLE_MAX) {
                throw new ItemRefused(['variable: only a-z, 0-9 and _, 1 to ' . McpSeoPatternsWriter::ALIAS_VARIABLE_MAX . ' characters']);
            }
            $fields['variable'] = $variable;
        }

        if ($delete) {
            if (!isset($fields['id']) && !isset($fields['variable'])) {
                throw new ItemRefused(['delete: pass id or variable of the case']);
            }
            if (array_key_exists('name', $item)) {
                throw new ItemRefused(['name: cannot be combined with delete']);
            }
            $confirm = $item['confirm_variable'] ?? null;
            if (!is_string($confirm) || $confirm === '') {
                throw new ItemRefused(['confirm_variable: deleting a case also deletes its values in all languages; pass its variable']);
            }
            $fields['confirm_variable'] = $confirm;

            return $fields;
        }

        if (array_key_exists('confirm_variable', $item)) {
            throw new ItemRefused(['confirm_variable: only with delete: true']);
        }
        $fields['name'] = self::text($item, 'name', false);

        return $fields;
    }

    /** @param array<string, mixed> $item */
    private static function text(array $item, string $field, bool $allowEmpty): string
    {
        $raw = $item[$field] ?? null;
        if (!is_string($raw)) {
            throw new ItemRefused([$field . ': must be a string']);
        }
        try {
            $clean = TextField::clean($raw);
        } catch (AngleBracketReference $e) {
            throw new ItemRefused([$field . ': ' . $e->getMessage()]);
        }
        if (mb_strlen($clean) > self::TEXT_MAX) {
            throw new ItemRefused([$field . ': must be at most ' . self::TEXT_MAX . ' characters']);
        }
        if ($clean === '' && !$allowEmpty) {
            throw new ItemRefused([$field . ': must not be empty']);
        }

        return $clean;
    }
}
