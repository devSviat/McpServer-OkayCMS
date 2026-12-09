<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Write;

use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\AngleBracketReference;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\HtmlSanitizer;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\InputTooLarge;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\TextField;

/** Cleaning of the lang-table texts shared by okay_translate and okay_catalog_texts_update. */
trait CleansTextFields
{
    // feature.description is MEDIUMTEXT on both cores, so only names can outgrow their column once encoded.
    private const array VARCHAR_FIELDS = ['name'];

    /** Без цих полів запис перейменував би сутність порожнім рядком. */
    private const array NON_EMPTY = ['name', 'value'];

    /** @param list<string> $allowedClasses */
    private static function cleanTextField(string $field, mixed $value, ?int $max, bool $encodeQuotes, array $allowedClasses): string
    {
        if (!is_string($value)) {
            throw new ItemRefused([$field . ': must be a string']);
        }
        if ($max === null) {
            try {
                $clean = HtmlSanitizer::clean($value, $allowedClasses);
            } catch (InputTooLarge) {
                throw new ItemRefused([$field . ': HTML is too large']);
            }
            if (strlen($clean) > HtmlSanitizer::MAX_BYTES) {
                throw new ItemRefused([$field . ': too long after cleaning (max ' . HtmlSanitizer::MAX_BYTES . ' bytes)']);
            }

            return $clean;
        }

        try {
            $clean = TextField::clean($value);
        } catch (AngleBracketReference $e) {
            throw new ItemRefused([$field . ': ' . $e->getMessage()]);
        }
        if (mb_strlen($clean) > $max) {
            throw new ItemRefused([$field . ': must be at most ' . $max . ' characters']);
        }
        if ($clean === '' && in_array($field, self::NON_EMPTY, true)) {
            throw new ItemRefused([$field . ': must not be empty']);
        }
        if (!$encodeQuotes) {
            return $clean;
        }

        return in_array($field, self::VARCHAR_FIELDS, true) ? self::encodedName($field, $clean, $max) : TextField::encodeQuotes($clean);
    }
}
