<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Sanitizer;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;

/**
 * Rebuilds agent-written HTML from an allowlist. The result is printed raw on the
 * storefront, so nothing from the parsed tree is copied except allowlisted elements,
 * allowlisted attributes with checked values, and re-escaped text. Quotes in text stay
 * raw, as the admin editor stores them: themes reuse these fields in escaped attributes
 * (og:description from annotation|strip_tags|escape), where &quot; would show as text.
 */
class HtmlSanitizer
{
    private const string XHTML_NS = 'http://www.w3.org/1999/xhtml';

    private const array ALLOWED = [
        'p', 'br', 'strong', 'b', 'em', 'i', 'u', 'ul', 'ol', 'li', 'h2', 'h3', 'h4',
        'table', 'thead', 'tbody', 'tr', 'th', 'td', 'a', 'img', 'blockquote', 'span',
    ];

    // products.description is TEXT (65535 bytes); parser time and memory grow with nesting depth, so size is capped before parsing.
    public const int MAX_BYTES = 65535;
    private const int MAX_DEPTH = 200;

    private const array VOID = ['br', 'img'];

    private const array DROPPED_WITH_CONTENT = [
        'script', 'style', 'iframe', 'object', 'embed', 'form', 'template', 'noscript',
        'svg', 'math', 'textarea', 'select', 'button', 'input', 'title', 'xmp',
        'plaintext', 'noembed', 'noframes',
    ];

    /**
     * @param list<string> $allowedClasses class names kept in a class attribute; every other class is dropped
     * @throws InputTooLarge when the input exceeds MAX_BYTES
     */
    public static function clean(string $html, array $allowedClasses = []): string
    {
        if (strlen($html) > self::MAX_BYTES) {
            throw new InputTooLarge('HTML is longer than ' . self::MAX_BYTES . ' bytes');
        }
        if (trim($html) === '') {
            return '';
        }

        $document = HTMLDocument::createFromString(
            '<!doctype html><body>' . mb_scrub($html),
            LIBXML_NOERROR,
            'UTF-8'
        );
        $body = $document->body;
        if ($body === null) {
            return '';
        }

        return self::renderChildren($body, 0, $allowedClasses);
    }

    /** @param list<string> $allowedClasses */
    private static function renderChildren(Node $parent, int $depth, array $allowedClasses): string
    {
        $out = '';
        foreach ($parent->childNodes as $child) {
            if ($child instanceof Text) {
                $out .= htmlspecialchars($child->data, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
            } elseif ($child instanceof Element) {
                $out .= self::renderElement($child, $depth + 1, $allowedClasses);
            }
        }

        return $out;
    }

    /** @param list<string> $allowedClasses */
    private static function renderElement(Element $element, int $depth, array $allowedClasses): string
    {
        if ($depth > self::MAX_DEPTH) {
            return htmlspecialchars((string) $element->textContent, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        $name = strtolower($element->localName);

        if ($element->namespaceURI !== self::XHTML_NS || in_array($name, self::DROPPED_WITH_CONTENT, true)) {
            return '';
        }
        if (!in_array($name, self::ALLOWED, true)) {
            return self::renderChildren($element, $depth, $allowedClasses);
        }
        // A relative src makes every visitor's browser send a GET to the shop itself (e.g. /cart?delete=1).
        if ($name === 'img' && self::absoluteHttps($element->getAttribute('src')) === null) {
            return '';
        }

        $open = '<' . $name . self::renderAttributes($element, $name, $allowedClasses) . '>';
        if (in_array($name, self::VOID, true)) {
            return $open;
        }

        return $open . self::renderChildren($element, $depth, $allowedClasses) . '</' . $name . '>';
    }

    /** @param list<string> $allowedClasses */
    private static function renderAttributes(Element $element, string $name, array $allowedClasses): string
    {
        $attributes = [];

        // Theme scripts bind behaviour to classes (e.g. fn_* in OkayCMS themes), so only classes the manager listed pass.
        if ($allowedClasses !== [] && $element->hasAttribute('class')) {
            $tokens = preg_split('/[\t\n\f\r ]+/', (string) $element->getAttribute('class'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $kept = array_values(array_unique(array_filter($tokens, static fn(string $token) => in_array($token, $allowedClasses, true))));
            if ($kept !== []) {
                $attributes['class'] = implode(' ', $kept);
            }
        }

        if ($name === 'a' && self::isSafeUrl($element->getAttribute('href'), ['http', 'https', 'mailto'])) {
            $attributes['href'] = $element->getAttribute('href');
        }
        if ($name === 'img') {
            $attributes['src'] = (string) self::absoluteHttps($element->getAttribute('src'));
            if ($element->hasAttribute('alt')) {
                $attributes['alt'] = $element->getAttribute('alt');
            }
        }
        if ($element->hasAttribute('title')) {
            $attributes['title'] = $element->getAttribute('title');
        }
        if ($name === 'td' || $name === 'th') {
            foreach (['colspan', 'rowspan'] as $span) {
                $value = trim((string) $element->getAttribute($span));
                if (preg_match('/^[1-9][0-9]{0,3}$/', $value)) {
                    $attributes[$span] = $value;
                }
            }
        }

        // The core fills {$...} in descriptions with strtr after this, so a placeholder in an attribute
        // would receive a raw category or brand name; &#123; reads the same and no longer matches.
        $out = '';
        foreach ($attributes as $attribute => $value) {
            $out .= ' ' . $attribute . '="' . strtr(htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), ['{' => '&#123;']) . '"';
        }

        return $out;
    }

    /** Browsers strip tabs and newlines anywhere in a URL, so a URL with them is refused instead of guessed at. */
    private static function absoluteHttps(?string $url): ?string
    {
        $url = trim((string) $url, " \t\n\r\f");

        return preg_match('~^https://[^/\\\\\x00-\x20\x7F][^\x00-\x1F\x7F]*\z~i', $url) === 1 ? $url : null;
    }

    /** Browsers drop whitespace and control characters inside the scheme, so the check drops them first. */
    private static function isSafeUrl(?string $url, array $schemes): bool
    {
        if ($url === null) {
            return false;
        }
        $url = preg_replace('/[\x00-\x20\x7F]+/', '', $url) ?? '';
        if ($url === '') {
            return false;
        }
        if (preg_match('~^[/\\\\]{2}~', $url)) {
            return false;
        }
        if (preg_match('/^([a-z][a-z0-9+.\-]*):/i', $url, $m)) {
            return in_array(strtolower($m[1]), $schemes, true);
        }

        return true;
    }
}
