<?php

namespace Modules\Sviat\McpServer;

use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\AngleBracketReference;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\TextField;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TextFieldTest extends TestCase
{
    public static function cases(): iterable
    {
        yield 'tags stripped' => ['<b>Чайник</b> <script>alert(1)</script>', 'Чайник alert(1)'];
        yield 'nested tag trick' => ['<<b>script>alert(1)<</b>/script>', 'alert(1)'];
        yield 'whitespace collapsed' => ["  a \t\n  b  ", 'a b'];
        yield 'nbsp and unicode spaces' => ["a\u{00A0}\u{2003}\u{3000}\u{202F}b", 'a b'];
        yield 'control chars removed' => ["a\x00b\x07c\x7Fd", 'abcd'];
        yield 'bidi overrides removed' => ["a\u{202E}b\u{2066}c\u{2069}d\u{202A}", 'abcd'];
        yield 'entities not decoded' => ['a &amp; b &#600; &#x3cf; AT&T', 'a &amp; b &#600; &#x3cf; AT&T'];
        yield 'bidi marks and zero-width removed' => ["a\u{200E}b\u{200F}c\u{061C}d\u{200B}e\u{2060}f\u{FEFF}g", 'abcdefg'];
        yield 'zwj kept in names' => ["👨\u{200D}👩", "👨\u{200D}👩"];
        yield 'invalid utf-8 scrubbed' => ["a\xFFb", 'a?b'];
        yield 'quotes stay as typed' => ['Кабель 15.6" it\'s `x`', 'Кабель 15.6" it\'s `x`'];
    }

    public static function quotedCases(): iterable
    {
        yield 'quotes encoded' => ['SEC f" autofocus onfocus="alert(11)" x="', 'SEC f&quot; autofocus onfocus=&quot;alert(11)&quot; x=&quot;'];
        yield 'apostrophe and backtick encoded' => ["it's `x`", 'it&#039;s &#096;x&#096;'];
        yield 'encoded quotes kept as they are' => ['a &quot;b&quot; c&#039;s', 'a &quot;b&quot; c&#039;s'];
        yield 'tags still stripped' => ['<b>x</b>"', 'x&quot;'];
    }

    #[DataProvider('quotedCases')]
    public function testCleanForRawAttributeSinksEncodesQuotes(string $input, string $expected): void
    {
        $this->assertSame($expected, TextField::encodeQuotes(TextField::clean($input)));
    }

    public function testEncodedFormMustFitTheColumn(): void
    {
        $this->assertSame('a&quot;b', TextField::encodeQuotesWithin('a"b', 8));
        $this->assertNull(TextField::encodeQuotesWithin('a"b', 7));
        $this->assertSame(str_repeat('я', 255), TextField::encodeQuotesWithin(str_repeat('я', 255), 255));
    }

    /** У сирий текстовий вузол шаблону розмітку можна внести лише тегом, а теги не проходять. */
    public function testNoTagCanBeOpenedFromCleanText(): void
    {
        foreach (['a<b', '<1>', '</ b>', '<!x>y', '<?x?>y', '<<b>>x', "<\0script>", 'x</', '<svg/onload=1>', '< script>x'] as $input) {
            $this->assertDoesNotMatchRegularExpression('~<[a-z/!?]~i', TextField::clean($input), $input);
        }
    }

    public static function angleReferences(): iterable
    {
        foreach (['&lt;img', 'x &lt y', '&LT;b', '&Gt;', '&#60img', '&#060;', '&#x3C;', '&#x003c', '&#62;', '&#X3E', '&gt;',
                     '&amp;lt;img src=x onerror=alert(1)&amp;gt;', '&amp;#60;img', '&amp;amp;lt;i'] as $input) {
            yield $input => [$input];
        }
    }

    #[DataProvider('angleReferences')]
    public function testReferenceToAnAngleBracketIsRefused(string $input): void
    {
        try {
            TextField::clean('Чайник ' . $input);
            $this->fail('accepted: ' . $input);
        } catch (AngleBracketReference $e) {
            $this->assertSame(AngleBracketReference::PROBLEM, $e->getMessage());
        }
    }

    /**
     * Feeds entities.tpl:109 prints the category name raw into title="", and bootstrap-select hands
     * that attribute to jQuery .html(): the browser decodes the text twice before parsing tags.
     */
    public function testRawTitleSinkDecodedTwiceNeverYieldsAnAngleBracket(): void
    {
        $payloads = ['&lt;img src=x onerror=alert(1)&gt;', '&#60img src=x onerror=alert(1)>', '&amp;lt;img src=x onerror=alert(1)&amp;gt;',
            '&#x3C;svg onload=alert(1)&#x3E;', 'a < b', 'Кабель 15.6"', 'AT&amp;T', '<img src=x onerror=alert(1)>'];
        // Сток 4.5.3 іде зі Smarty 4 (клас \Smarty), форк зі Smarty 5 (\Smarty\Smarty).
        $smarty = class_exists(\Smarty\Smarty::class) ? new \Smarty\Smarty() : new \Smarty();
        foreach ($payloads as $payload) {
            try {
                $name = TextField::encodeQuotes(TextField::clean($payload));
            } catch (AngleBracketReference) {
                continue;
            }
            $smarty->assign('category', (object) ['id' => 1, 'name' => $name]);
            $html = $smarty->fetch('eval:<select><option value="{$category->id}" title="{$category->name}" >{$category->name}</option></select>');
            $title = \Dom\HTMLDocument::createFromString('<!doctype html><body>' . $html, LIBXML_NOERROR)->querySelector('option')->getAttribute('title');
            // .html(title) is innerHTML: parse the attribute value once more and look for elements.
            $body = \Dom\HTMLDocument::createFromString('<!doctype html><body>' . $title, LIBXML_NOERROR)->body;
            $this->assertSame(0, $body->childElementCount, $payload . ' -> ' . $title);
            // Tag-open state per the HTML tokenizer: "<" followed by a letter, "/", "!" or "?".
            $this->assertDoesNotMatchRegularExpression('~<[a-z/!?]~i', html_entity_decode((string) $title, ENT_QUOTES | ENT_HTML5), $payload);
        }
    }

    #[DataProvider('cases')]
    public function testClean(string $input, string $expected): void
    {
        $this->assertSame($expected, TextField::clean($input));
    }

    public function testCleanIsIdempotent(): void
    {
        foreach (['x" onmouseover="alert(1)', "it's `x`", 'a &quot;b', 'Кабель 3.5" jack'] as $input) {
            $once = TextField::encodeQuotes(TextField::clean($input));
            $this->assertSame($once, TextField::encodeQuotes(TextField::clean($once)), $input);
            $this->assertStringNotContainsString('"', $once);
            $this->assertStringNotContainsString("'", $once);
            $this->assertStringNotContainsString('`', $once);
        }
    }

    public function testMatchKeyTreatsEncodedAndPlainQuotesAsTheSameName(): void
    {
        $this->assertSame(TextField::matchKey('Кабель 3.5" Jack'), TextField::matchKey(' кабель 3.5&quot; jack '));
        $this->assertSame(TextField::matchKey("it's"), TextField::matchKey('IT&#039;S'));
        $this->assertSame(TextField::matchKey("it's"), TextField::matchKey('it&#39;s'));
        $this->assertSame(TextField::matchKey('`a`'), TextField::matchKey('&#096;a&#96;'));
        $this->assertNotSame(TextField::matchKey('a"b'), TextField::matchKey('ab'));
    }

    public function testPlainUndoesOnlyQuoteEncoding(): void
    {
        $this->assertSame('a"b\'c`d &amp; &lt;', TextField::plain('a&quot;b&#039;c&#096;d &amp; &lt;'));
    }

    public function testSkuOnlyTrimsAndKeepsCase(): void
    {
        $this->assertSame('Ab-12 x', TextField::sku("  Ab-12 x \n"));
        $this->assertSame('AB1', TextField::sku("A\u{200B}\u{200C}B\u{200D}\u{FEFF}1"));
        $this->assertSame('AB1', TextField::sku("A\x00B\u{202E}1"));
    }
}
