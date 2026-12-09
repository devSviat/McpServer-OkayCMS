<?php

namespace Modules\Sviat\McpServer;

use Dom\HTMLDocument;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\HtmlSanitizer;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\InputTooLarge;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class HtmlSanitizerTest extends TestCase
{
    public static function cases(): iterable
    {
        yield 'script dropped with content' => ['<script>alert(1)</script>p', 'p'];
        yield 'onerror removed, relative img dropped' => ['a<img src=x onerror=alert(1)>b', 'ab'];
        yield 'data src img dropped' => ['<img src="data:image/svg+xml,%3Csvg%20onload=alert(1)%3E">', ''];
        yield 'http src img dropped' => ['<img src="http://e.x/a.jpg">', ''];
        yield 'https src kept' => ['<img src="https://e.x/a.jpg" alt="a">', '<img src="https://e.x/a.jpg" alt="a">'];
        yield 'absolute https img kept' => ['<img src="https://cdn.example/x.jpg">', '<img src="https://cdn.example/x.jpg">'];
        yield 'root-relative img dropped' => ['<p>a<img src="/cart?delete=1">b</p>', '<p>ab</p>'];
        yield 'protocol-relative img dropped' => ['<img src="//evil/x">', ''];
        yield 'protocol-relative img with path dropped' => ['<img src="//evil.x/a.jpg">', ''];
        yield 'backslash protocol-relative img dropped' => ['<img src="\\\\evil.x/a.jpg">', ''];
        yield 'img without src dropped' => ['<img alt="a">', ''];
        yield 'https without host img dropped' => ['<img src="https:/x.jpg">', ''];
        yield 'javascript href' => ['<a href="javascript:alert(1)">x</a>', '<a>x</a>'];
        yield 'mixed case, leading space' => ['<a href=" JaVaScRiPt:alert(1)">x</a>', '<a>x</a>'];
        yield 'entity-encoded scheme' => ['<a href="&#106;ava&#x09;script&colon;alert(1)">x</a>', '<a>x</a>'];
        yield 'tab inside scheme' => ["<a href=\"java\tscript:alert(1)\">x</a>", '<a>x</a>'];
        yield 'vbscript' => ['<a href="vbscript:x">x</a>', '<a>x</a>'];
        yield 'data href' => ['<a href="data:text/html,<script>alert(1)</script>">x</a>', '<a>x</a>'];
        yield 'tel href not in allowlist' => ['<a href="tel:+380501234567">x</a>', '<a>x</a>'];
        yield 'mailto kept' => ['<a href="mailto:a@e.x">x</a>', '<a href="mailto:a@e.x">x</a>'];
        yield 'relative href kept' => ['<a href="/catalog/x?a=1&b=2">x</a>', '<a href="/catalog/x?a=1&amp;b=2">x</a>'];
        yield 'protocol-relative href dropped' => ['<a href="//evil.x">x</a>', '<a>x</a>'];
        yield 'quote in href cannot break out' => ['<a href=\'https://e.x/"onmouseover="alert(1)\'>x</a>', '<a href="https://e.x/&quot;onmouseover=&quot;alert(1)">x</a>'];
        yield 'svg dropped whole' => ['<svg><script>alert(1)</script><a href="javascript:1"><text>x</text></a></svg>z', 'z'];
        yield 'math dropped whole' => ['<math><mi xlink:href="javascript:1">y</mi></math>z', 'z'];
        yield 'iframe dropped with content' => ['a<iframe src="https://e.x">inner</iframe>b', 'ab'];
        yield 'object and embed' => ['<object data="x">o</object><embed src="x">e', 'e'];
        yield 'form and controls dropped' => ['<form action="x"><input value="a"><button>b</button>c</form>d', 'd'];
        yield 'textarea and select dropped' => ['<textarea><b>x</b></textarea><select><option>o</option></select>t', 't'];
        yield 'style tag text dropped' => ['<style>*{x:y}</style>t', 't'];
        yield 'title, xmp, plaintext, noembed, noframes' => ['<title>t</title><xmp><b>x</b></xmp><noembed>n</noembed><noframes>f</noframes>ok', 'ok'];
        yield 'plaintext swallows the rest' => ['a<plaintext><img src=x onerror=alert(1)>', 'a'];
        yield 'style attribute removed' => ['<p style="x">a</p>', '<p>a</p>'];
        yield 'event handler on allowed tag' => ['<b onmouseover="alert(1)">x</b>', '<b>x</b>'];
        yield 'class and id removed' => ['<p class="a" id="b" data-x="1">a</p>', '<p>a</p>'];
        yield 'unknown tag unwrapped' => ['<font color=red>a</font><div>b</div><center>c</center>', 'abc'];
        yield 'comment cannot hide markup' => ['a<!--<img src=x onerror=alert(1)>-->b', 'ab'];
        yield 'conditional comment' => ['a<!--[if IE]><script>alert(1)</script><![endif]-->b', 'ab'];
        yield 'cdata and pi' => ['a<![CDATA[<script>alert(1)</script>]]>b<?php echo 1 ?>c', 'aalert(1)]]&gt;bc'];
        yield 'escaped text stays text' => ['&lt;img src=x onerror=alert(1)&gt;', '&lt;img src=x onerror=alert(1)&gt;'];
        yield 'unclosed tag' => ['<b>x', '<b>x</b>'];
        yield 'colspan kept' => ['<table><tr><td colspan=2>a', '<table><tbody><tr><td colspan="2">a</td></tr></tbody></table>'];
        yield 'bad colspan dropped' => ['<table><tr><td colspan="2 onclick=x" rowspan="-1">a', '<table><tbody><tr><td>a</td></tr></tbody></table>'];
        yield 'title and alt kept' => ['<img src="https://e.x/a.jpg" alt="x&quot;y" title="t">', '<img src="https://e.x/a.jpg" alt="x&quot;y" title="t">'];
        yield 'editor markup survives' => ['<p>Дзвонили</p><ul><li><strong>двічі</strong></li></ul><h2>H</h2>', '<p>Дзвонили</p><ul><li><strong>двічі</strong></li></ul><h2>H</h2>'];
        yield 'h1 and h5 unwrapped' => ['<h1>a</h1><h5>b</h5>', 'ab'];
        yield 'cyrillic and emoji' => ['<p>Привіт, світе 🎉 їжак ґанок</p>', '<p>Привіт, світе 🎉 їжак ґанок</p>'];
        yield 'plain ampersand' => ['a & b', 'a &amp; b'];
        yield 'quotes in text stay as typed' => ['<p>it\'s 15.6"</p>', '<p>it\'s 15.6"</p>'];
        yield 'br is void' => ['a<br/>b<br>c', 'a<br>b<br>c'];
        yield 'null byte in tag name is an unknown tag' => ["<scr\0ipt>alert(1)</scr\0ipt>", 'alert(1)'];
        yield 'empty' => ['', ''];
        yield 'noscript mXSS' => ['<noscript><p title="</noscript><img src=x onerror=alert(1)>">', ''];
        yield 'template content dropped' => ['<template><img src=x onerror=alert(1)></template>t', 't'];
        yield 'math/svg namespace confusion mXSS' => ['<math><mtext><table><mglyph><style><img src=x onerror=alert(1)>', ''];
        yield 'nested form mXSS' => ['<form><math><mtext></form><form><mglyph><style></math><img src onerror=alert(1)>', ''];
    }

    #[DataProvider('cases')]
    public function testClean(string $input, string $expected): void
    {
        $this->assertSame($expected, HtmlSanitizer::clean($input));
    }

    #[DataProvider('cases')]
    public function testIdempotentAndHasNoActiveMarkup(string $input, string $expectedUnused): void
    {
        $once = HtmlSanitizer::clean($input);
        $this->assertSame($once, HtmlSanitizer::clean($once));

        $allowed = ['p', 'br', 'strong', 'b', 'em', 'i', 'u', 'ul', 'ol', 'li', 'h2', 'h3', 'h4',
            'table', 'thead', 'tbody', 'tr', 'th', 'td', 'a', 'img', 'blockquote', 'span'];
        $document = HTMLDocument::createFromString('<!doctype html><body>' . $once, LIBXML_NOERROR);
        foreach ($document->body->querySelectorAll('*') as $element) {
            $this->assertContains(strtolower($element->localName), $allowed);
            foreach ($element->attributes as $attribute) {
                $this->assertStringStartsNotWith('on', strtolower($attribute->name));
                $this->assertNotSame('style', strtolower($attribute->name));
            }
        }
    }

    public static function classCases(): iterable
    {
        yield 'listed class kept' => ['<p class="block-info">a</p>', '<p class="block-info">a</p>'];
        yield 'unlisted classes dropped, listed kept' => ['<p class="fn_compare block-info x">a</p>', '<p class="block-info">a</p>'];
        yield 'only unlisted: no attribute' => ['<p class="fn_wishlist">a</p>', '<p>a</p>'];
        yield 'match is exact and case-sensitive' => ['<p class="Block-info block-info-x">a</p>', '<p>a</p>'];
        yield 'duplicates and whitespace collapsed' => ["<span class=\"  note\tblock-info  note \">a</span>", '<span class="note block-info">a</span>'];
        yield 'quote cannot break out' => ['<p class=\'block-info" onclick="alert(1)\'>a</p>', '<p>a</p>'];
        yield 'unwrapped tag loses its class' => ['<div class="block-info">a</div>', 'a'];
        yield 'dropped tag stays dropped' => ['<script class="block-info">x</script>t', 't'];
    }

    #[DataProvider('classCases')]
    public function testListedClassesPass(string $input, string $expected): void
    {
        $once = HtmlSanitizer::clean($input, ['block-info', 'note']);
        $this->assertSame($expected, $once);
        $this->assertSame($once, HtmlSanitizer::clean($once, ['block-info', 'note']));
    }

    public function testNoListMeansNoClass(): void
    {
        $this->assertSame('<p>a</p>', HtmlSanitizer::clean('<p class="block-info">a</p>'));
    }

    public function testAttributeLeavesNoUnsafeUrlAfterReparse(): void
    {
        $once = HtmlSanitizer::clean('<a href="javascript&colon;alert(1)">a</a><img src="javascript:alert(1)">');
        $document = HTMLDocument::createFromString('<!doctype html><body>' . $once, LIBXML_NOERROR);
        $this->assertNull($document->body->querySelector('[href]'));
        $this->assertNull($document->body->querySelector('[src]'));
    }

    public function testOversizedInputIsRejectedBeforeParsing(): void
    {
        $this->assertSame(65535, strlen(str_repeat('a', 65535)));
        $this->assertSame(str_repeat('a', 65535), HtmlSanitizer::clean(str_repeat('a', 65535)));
        $this->expectException(InputTooLarge::class);
        HtmlSanitizer::clean(str_repeat('a', 65536));
    }

    public function testDeepNestingIsFlattenedAndFast(): void
    {
        $html = str_repeat('<div>', 10000) . 'deep<script>x</script>';
        $started = microtime(true);
        $out = HtmlSanitizer::clean($html);
        $this->assertLessThan(2.0, microtime(true) - $started);
        $this->assertStringContainsString('deep', $out);

        $spans = HtmlSanitizer::clean(str_repeat('<span>', 4000) . 'x' . str_repeat('</span>', 4000));
        $this->assertSame(200, substr_count($spans, '<span>'));
        $this->assertSame(200, self::maxDepth($spans));
    }

    public static function placeholderInAttribute(): iterable
    {
        yield 'title breaks out with a quote' => ['<p title="{$category_h1}">x</p>', 'X" onmouseover="alert(1)" x="'];
        yield 'href becomes javascript' => ['<a href="{$category_h1}">x</a>', 'javascript:alert(1)'];
        yield 'img alt breaks out' => ['<img src="https://e.x/a.jpg" alt="{$brand}">', 'X" onerror="alert(1)'];
    }

    /** Ядро підставляє змінні в описи категорій і брендів через strtr уже після очищення (на форку це MetadataTemplate::compile), тож підстановка в атрибуті отримала б сире значення. */
    #[DataProvider('placeholderInAttribute')]
    public function testPlaceholderInAttributeIsNotSubstituted(string $input, string $value): void
    {
        $compiled = strtr(HtmlSanitizer::clean($input), ['{$category_h1}' => $value, '{$brand}' => $value]);

        $this->assertStringNotContainsString('alert', $compiled);
    }

    public function testPlaceholderInTextStillSubstituted(): void
    {
        $compiled = strtr(HtmlSanitizer::clean('<p>{$category}</p>'), ['{$category}' => 'Кавоварки']);

        $this->assertSame('<p>Кавоварки</p>', $compiled);
    }

    private static function maxDepth(string $html): int
    {
        $depth = $max = 0;
        preg_match_all('~<(/?)span>~', $html, $m);
        foreach ($m[1] as $closing) {
            $depth += $closing === '' ? 1 : -1;
            $max = max($max, $depth);
        }

        return $max;
    }
}
