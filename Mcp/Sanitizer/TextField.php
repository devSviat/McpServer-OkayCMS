<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Sanitizer;

class TextField
{
    private const array QUOTE_ENTITIES = ['"' => '&quot;', "'" => '&#039;', '`' => '&#096;'];
    private const array QUOTE_FORMS = [
        '&quot;' => '"', '&#34;' => '"', '&#034;' => '"', '&#x22;' => '"',
        '&#039;' => "'", '&#39;' => "'", '&apos;' => "'", '&#x27;' => "'",
        '&#096;' => '`', '&#96;' => '`', '&#x60;' => '`',
    ];

    private const string INVISIBLE_COMMON = '\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{200B}\x{200E}\x{200F}\x{061C}\x{2060}\x{FEFF}\x{202A}-\x{202E}\x{2066}-\x{2069}';
    private const string ANY_SPACE = '/[\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]+/u';
    // Browsers decode &lt and &#60 without ";" and before letters (&#60img is "<img"), so no ";" or
    // word boundary is required; a numeric reference only ends where its digits end.
    private const string ANGLE_REFERENCE = '/&(?:lt|gt|#0*6[02](?![0-9])|#x0*3[ce](?![0-9a-f]))/i';
    // Covers &amp;lt; printed raw into an attribute and then handed to jQuery .html(): two decodes.
    private const int DECODE_ROUNDS = 3;

    /**
     * Quotes stay as typed, like the core admin stores them; templates escape these fields.
     * Fields that core templates print raw inside an attribute go through encodeQuotes() afterwards.
     *
     * @throws AngleBracketReference when the text holds a reference that decodes to "<" or ">":
     *         core sinks print these fields raw, some into jQuery .html(), where it would open a tag
     */
    public static function clean(string $value): string
    {
        $value = self::strip(mb_scrub($value), '');

        // Defence in depth: a second pass catches tags that a first pass rejoins.
        do {
            $before = $value;
            $value = strip_tags($value);
        } while ($value !== $before);

        $value = trim(preg_replace(self::ANY_SPACE, ' ', $value) ?? '');
        if (self::hasAngleReference($value)) {
            throw new AngleBracketReference();
        }

        return $value;
    }

    /** True when the text, decoded up to three times, holds a character reference to "<" or ">". */
    public static function hasAngleReference(string $value): bool
    {
        for ($round = 0; $round < self::DECODE_ROUNDS; $round++) {
            if (preg_match(self::ANGLE_REFERENCE, $value) === 1) {
                return true;
            }
            $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($decoded === $value) {
                return false;
            }
            $value = $decoded;
        }

        return preg_match(self::ANGLE_REFERENCE, $value) === 1;
    }

    /** Lookup key for names and values: the same name can be stored with raw or encoded quotes. */
    public static function matchKey(string $value): string
    {
        return mb_strtolower(trim(self::plain($value)));
    }

    public static function encodeQuotes(string $value): string
    {
        return strtr($value, self::QUOTE_ENTITIES);
    }

    /** Undoes only the quote encoding, e.g. for a url slug or a translit. */
    public static function plain(string $value): string
    {
        return str_ireplace(array_keys(self::QUOTE_FORMS), array_values(self::QUOTE_FORMS), $value);
    }

    /**
     * For a column that stores the encoded form: each quote grows to 6 characters there.
     * Null when the encoded text would not fit $columnLength.
     */
    public static function encodeQuotesWithin(string $value, int $columnLength): ?string
    {
        $encoded = self::encodeQuotes($value);

        return mb_strlen($encoded) <= $columnLength ? $encoded : null;
    }

    /** Joiners are legitimate inside names (emoji, Persian) but never in a SKU. */
    public static function sku(string $value): string
    {
        return trim(self::strip(mb_scrub($value), '\x{200C}\x{200D}'));
    }

    private static function strip(string $value, string $extra): string
    {
        return preg_replace('/[' . self::INVISIBLE_COMMON . $extra . ']/u', '', $value) ?? '';
    }
}
