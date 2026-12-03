<?php

namespace Modules\Sviat\McpServer;

use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\InputParser;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ItemResult;
use Okay\Modules\Sviat\McpServer\Mcp\Catalog\ProductInput;
use Okay\Modules\Sviat\McpServer\Mcp\Sanitizer\ImageUrlValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class InputParserTest extends TestCase
{
    private function principal(array $scopes = [Scope::CATALOG_WRITE, Scope::PRICES_WRITE, Scope::STOCK_WRITE]): Principal
    {
        return new Principal(1, 1, $scopes, ['products']);
    }

    private function parse(array $raw, ?Principal $p = null): ProductInput|array
    {
        return new InputParser(new ImageUrlValidator(static fn(string $host): array => ['93.184.216.34']))->parse($raw, $p ?? $this->principal());
    }

    private function assertErrorMentions(array $raw, string $needle, ?Principal $p = null): void
    {
        $result = $this->parse($raw, $p);
        $this->assertIsArray($result);
        $this->assertNotEmpty(array_filter($result, static fn (string $e) => str_contains($e, $needle)), implode('; ', $result));
    }

    public function testMinimalValid(): void
    {
        $r = $this->parse(['name' => 'Чайник', 'variants' => [['sku' => 'A1']]]);
        $this->assertInstanceOf(ProductInput::class, $r);
        $this->assertSame('Чайник', $r->name);
        $this->assertSame('A1', $r->variants[0]->sku);
        $this->assertFalse($r->variants[0]->stockProvided);
        $this->assertNull($r->productId);
    }

    public function testFullValid(): void
    {
        $r = $this->parse([
            'product_id' => 5, 'name' => 'N', 'annotation' => '<p>a</p>', 'meta_title' => 'T',
            'brand' => 'Acme', 'categories' => [1, 'Чайники'], 'main_category' => 1, 'lang' => 'uk',
            'images' => ['https://example.com/a.jpg'],
            'features' => [['feature_id' => 3, 'value' => 'Red']],
            'variants' => [['sku' => 'A', 'price' => 19.99, 'compare_price' => 25, 'stock' => null, 'currency_id' => 2]],
        ]);
        $this->assertInstanceOf(ProductInput::class, $r);
        $this->assertSame(5, $r->productId);
        $this->assertNull($r->brandId);
        $this->assertSame('Acme', $r->brandName);
        $this->assertSame([1, 'Чайники'], $r->categories);
        $this->assertSame('uk', $r->lang);
        $v = $r->variants[0];
        $this->assertSame(19.99, $v->price);
        $this->assertSame(25.0, $v->comparePrice);
        $this->assertTrue($v->stockProvided);
        $this->assertNull($v->stock);
        $this->assertSame(2, $v->currencyId);
    }

    public function testProductFieldsKeepQuotesAsTyped(): void
    {
        $r = $this->parse([
            'name' => 'Кабель 3.5" jack', 'meta_title' => "it's", 'meta_keywords' => 'a`b', 'meta_description' => 'x" onfocus="y',
            'annotation' => '<p>a"b</p>', 'description' => 'c"d', 'brand' => 'B"r', 'categories' => ['C"at'],
            'features' => [['feature_id' => 3, 'value' => '15.6"']],
            'variants' => [['sku' => 'A', 'name' => 'V"1']],
        ]);

        $this->assertInstanceOf(ProductInput::class, $r);
        $this->assertSame('Кабель 3.5" jack', $r->name);
        $this->assertSame("it's", $r->metaTitle);
        $this->assertSame('a`b', $r->metaKeywords);
        $this->assertSame('x" onfocus="y', $r->metaDescription);
        $this->assertSame('<p>a"b</p>', $r->annotation);
        $this->assertSame('c"d', $r->description);
        $this->assertSame('B"r', $r->brandName);
        $this->assertSame(['C"at'], $r->categories);
        $this->assertSame('15.6"', $r->features[0]['value']);
        $this->assertSame('V"1', $r->variants[0]->name);
    }

    public function testBrandById(): void
    {
        $r = $this->parse(['brand' => 7, 'variants' => [['sku' => 'A']]]);
        $this->assertSame(7, $r->brandId);
        $this->assertNull($r->brandName);
    }

    public function testVisibleFieldRejected(): void
    {
        $this->assertErrorMentions(['visible' => 1, 'variants' => [['sku' => 'A']]], 'visible');
    }

    public function testVisibleInsideVariantRejected(): void
    {
        $this->assertErrorMentions(['variants' => [['sku' => 'A', 'visible' => true]]], 'variants[0].visible');
    }

    public function testPriceWithoutScopeRejected(): void
    {
        $p = $this->principal([Scope::CATALOG_WRITE]);
        foreach (['price', 'compare_price', 'currency_id'] as $f) {
            $this->assertErrorMentions(['variants' => [['sku' => 'A', $f => 1]]], 'variants[0].' . $f, $p);
        }
    }

    public function testStockWithoutScopeRejected(): void
    {
        $this->assertErrorMentions(['variants' => [['sku' => 'A', 'stock' => 1]]], 'variants[0].stock', $this->principal([Scope::CATALOG_WRITE]));
    }

    public static function ambiguousValues(): iterable
    {
        yield 'price string' => ['price', '1 299,50'];
        yield 'price numeric string' => ['price', '12.5'];
        yield 'price bool' => ['price', true];
        yield 'price negative' => ['price', -1];
        yield 'price 3 decimals' => ['price', 1.005];
        yield 'price null' => ['price', null];
        yield 'price nan-ish array' => ['price', [1]];
        yield 'compare_price string' => ['compare_price', '5'];
        yield 'compare_price null' => ['compare_price', null];
        yield 'stock string' => ['stock', '5'];
        yield 'stock bool' => ['stock', true];
        yield 'stock float' => ['stock', 1.5];
        yield 'stock negative' => ['stock', -1];
        yield 'currency string' => ['currency_id', '1'];
        yield 'currency zero' => ['currency_id', 0];
        yield 'currency bool' => ['currency_id', true];
    }

    #[DataProvider('ambiguousValues')]
    public function testInputNormalisationRejectsAmbiguousValues(string $field, mixed $value): void
    {
        $this->assertErrorMentions(['variants' => [['sku' => 'A', $field => $value]]], 'variants[0].' . $field);
    }

    public function testPriceFloatNoiseAccepted(): void
    {
        foreach ([19.99, 0.1 + 0.2 - 0.2, 1299.5, 0, 0.0] as $price) {
            $r = $this->parse(['variants' => [['sku' => 'A', 'price' => $price]]]);
            $this->assertInstanceOf(ProductInput::class, $r, (string) $price);
        }
    }

    public function testStockZeroAndNullAccepted(): void
    {
        $r = $this->parse(['variants' => [['sku' => 'A', 'stock' => 0], ['sku' => 'B', 'stock' => null]]]);
        $this->assertSame(0, $r->variants[0]->stock);
        $this->assertTrue($r->variants[0]->stockProvided);
        $this->assertNull($r->variants[1]->stock);
        $this->assertTrue($r->variants[1]->stockProvided);
    }

    public function testIdsRejectBoolStringZero(): void
    {
        foreach (['product_id' => '5', 'brand' => true, 'main_category' => 0] as $key => $value) {
            $this->assertErrorMentions([$key => $value, 'variants' => [['sku' => 'A']]], $key);
        }
        $this->assertErrorMentions(['categories' => [true], 'variants' => [['sku' => 'A']]], 'categories[0]');
        $this->assertErrorMentions(['product_id' => 0, 'variants' => [['sku' => 'A']]], 'product_id');
    }

    public function testSkuTrimmed(): void
    {
        $r = $this->parse(['variants' => [['sku' => "  A\u{200B}1 \n"]]]);
        $this->assertSame('A1', $r->variants[0]->sku);
    }

    public static function skuPayloads(): iterable
    {
        yield 'tag' => ['<img src=x onerror=alert(1)>'];
        yield 'tag after stripping spaces' => [" \u{200B}<svg onload=alert(1)>"];
        yield 'named reference' => ['&lt;img src=x onerror=alert(1)&gt;'];
        yield 'numeric reference without semicolon' => ['&#60img src=x onerror=alert(1)>'];
        yield 'double encoded' => ['&amp;lt;img src=x onerror=alert(1)&amp;gt;'];
        yield 'lone greater-than' => ['A>B'];
    }

    /** Stock admin orders.tpl:373 and order.tpl:206 print {$purchase->sku} raw into HTML text. */
    #[DataProvider('skuPayloads')]
    public function testSkuThatCouldOpenATagInTheAdminOrderRowIsRefused(string $sku): void
    {
        $result = $this->parse(['variants' => [['sku' => $sku]]]);
        if ($result instanceof ProductInput) {
            // Сток 4.5.3 іде зі Smarty 4 (клас \Smarty), форк зі Smarty 5 (\Smarty\Smarty).
            $smarty = class_exists(\Smarty\Smarty::class) ? new \Smarty\Smarty() : new \Smarty();
            $smarty->assign('purchase', (object) ['sku' => $result->variants[0]->sku]);
            $html = $smarty->fetch('eval:<div class="purchases_bodyng purchases_table_orders_sku">{$purchase->sku|default:"&mdash;"}</div>');
            $cell = \Dom\HTMLDocument::createFromString('<!doctype html><body>' . $html, LIBXML_NOERROR)->querySelector('div');
            $this->assertSame(0, $cell->childElementCount, $html);
            $this->assertDoesNotMatchRegularExpression('~<[a-z/!?]~i', html_entity_decode($cell->textContent, ENT_QUOTES | ENT_HTML5), $html);
            return;
        }
        $this->assertContains('variants[0].sku: must not contain "<", ">" or a character reference to them (&lt;, &#60; ...)', $result);
    }

    public function testOrdinarySkuSymbolsStayAccepted(): void
    {
        $r = $this->parse(['variants' => [['sku' => 'AB-12/3 #4 & 5"']]]);
        $this->assertSame('AB-12/3 #4 & 5"', $r->variants[0]->sku);
    }

    public function testAngleBracketReferenceIsRefusedInEveryTextField(): void
    {
        $bad = '&#60img src=x onerror=alert(1)>';
        $result = $this->parse([
            'name' => $bad, 'meta_title' => $bad, 'brand' => $bad, 'categories' => [$bad],
            'features' => [['feature_id' => 1, 'value' => $bad]],
            'variants' => [['sku' => 'S', 'name' => $bad]],
        ]);
        $this->assertIsArray($result);
        foreach (['name', 'meta_title', 'brand', 'categories[0]', 'features[0].value', 'variants[0].name'] as $path) {
            $this->assertContains($path . ': must not contain &lt;, &gt; or another character reference to "<" or ">"', $result, implode('; ', $result));
        }
    }

    public function testEmptySkuRejected(): void
    {
        $this->assertErrorMentions(['variants' => [['sku' => " \u{200B} "]]], 'variants[0].sku');
        $this->assertErrorMentions(['variants' => [['name' => 'x']]], 'variants[0].sku');
    }

    public function testDuplicateSkuRejected(): void
    {
        $this->assertErrorMentions(['variants' => [['sku' => 'A'], ['sku' => ' A ']]], 'variants[1].sku');
    }

    public function testTooManyImages(): void
    {
        $urls = array_map(static fn (int $i) => "https://example.com/$i.jpg", range(1, 11));
        $this->assertErrorMentions(['images' => $urls, 'variants' => [['sku' => 'A']]], 'images');
    }

    public function testImageValidatorRejects(): void
    {
        $this->assertErrorMentions(['images' => ['http://example.com/a.jpg'], 'variants' => [['sku' => 'A']]], 'images[0]');
        $this->assertErrorMentions(['images' => [5], 'variants' => [['sku' => 'A']]], 'images[0]');
    }

    public function testDuplicateImagesCollapsed(): void
    {
        $r = $this->parse(['images' => ['https://example.com/a.jpg', 'https://example.com/b.jpg', 'https://example.com/a.jpg'], 'variants' => [['sku' => 'A']]]);
        $this->assertSame(['https://example.com/a.jpg', 'https://example.com/b.jpg'], $r->imageUrls);
    }

    public function testUnknownKeyRejected(): void
    {
        $this->assertErrorMentions(['foo' => 1, 'variants' => [['sku' => 'A']]], 'foo');
        $this->assertErrorMentions(['variants' => [['sku' => 'A', 'bar' => 1]]], 'variants[0].bar');
    }

    public function testHtmlFieldsSanitized(): void
    {
        $r = $this->parse(['description' => '<p>ok</p><script>alert(1)</script>', 'annotation' => '<b>x</b><img src=x onerror=alert(1)>', 'variants' => [['sku' => 'A']]]);
        $this->assertStringNotContainsString('script', $r->description);
        $this->assertStringContainsString('ok', $r->description);
        $this->assertStringNotContainsString('onerror', $r->annotation);
    }

    public function testOversizedHtmlBecomesFieldError(): void
    {
        $this->assertErrorMentions(['description' => str_repeat('a', 70000), 'variants' => [['sku' => 'A']]], 'description');
    }

    public function testHtmlTooLongAfterCleaningBecomesFieldError(): void
    {
        $result = $this->parse(['description' => str_repeat('&', 65535), 'variants' => [['sku' => 'A']]]);

        $this->assertSame(['description: too long after cleaning (max 65535 bytes)'], $result);
    }

    public function testEmptyNameAfterCleaningRejected(): void
    {
        $this->assertErrorMentions(['name' => '<b></b>  ', 'variants' => [['sku' => 'A']]], 'name');
    }

    public function testTextFieldsCleanedAndKeptAtTheLimit(): void
    {
        $r = $this->parse(['name' => '<i>' . str_repeat('я', 512) . '</i>', 'meta_title' => '<b>T</b>', 'variants' => [['sku' => 'A', 'name' => str_repeat('b', 255)]]]);
        $this->assertSame(512, mb_strlen($r->name));
        $this->assertSame('T', $r->metaTitle);
        $this->assertSame(255, mb_strlen($r->variants[0]->name));
    }

    /** Silent truncation could cut "&#600" down to "&#60", a reference to "<". */
    public function testOverlongTextIsRefusedNotTruncated(): void
    {
        $result = $this->parse([
            'name' => str_repeat('я', 513), 'meta_title' => str_repeat('a', 509) . '&#600', 'brand' => str_repeat('b', 513),
            'features' => [['feature_id' => 1, 'value' => str_repeat('v', 513)]],
            'variants' => [['sku' => 'A', 'name' => str_repeat('b', 252) . '&#600']],
        ]);
        $this->assertIsArray($result);
        foreach (['name' => 512, 'meta_title' => 512, 'brand' => 512, 'features[0].value' => 512, 'variants[0].name' => 255] as $path => $max) {
            $this->assertContains("$path: must be at most $max characters", $result, implode('; ', $result));
        }
    }

    public function testFeatures(): void
    {
        $r = $this->parse(['features' => [['feature_id' => 3, 'value' => ' <b>Red</b> ']], 'variants' => [['sku' => 'A']]]);
        $this->assertSame([['feature_id' => 3, 'value' => 'Red']], $r->features);

        foreach ([
            [['feature_id' => 3, 'value' => 'a'], ['feature_id' => 3, 'value' => 'b']],
            [['feature_id' => '3', 'value' => 'a']],
            [['feature_id' => 3, 'value' => '<b></b>']],
            [['feature_id' => 3, 'value' => 5]],
            [['feature_id' => 3]],
        ] as $features) {
            $this->assertErrorMentions(['features' => $features, 'variants' => [['sku' => 'A']]], 'features');
        }
    }

    public function testVariantsMustBeNonEmptyList(): void
    {
        $this->assertErrorMentions(['variants' => []], 'variants');
        $this->assertErrorMentions(['variants' => 'x'], 'variants');
    }

    public function testUpdateWithoutVariantsAllowedWhenProductIdGiven(): void
    {
        $r = $this->parse(['product_id' => 9, 'name' => 'New']);
        $this->assertInstanceOf(ProductInput::class, $r);
        $this->assertSame([], $r->variants);
    }

    public function testNoVariantsWithoutProductIdRejected(): void
    {
        $this->assertErrorMentions(['name' => 'New'], 'variants');
    }

    public function testErrorsAreCollected(): void
    {
        $r = $this->parse(['visible' => 1, 'foo' => 2, 'variants' => [['sku' => 'A', 'price' => '1']]]);
        $this->assertIsArray($r);
        $this->assertGreaterThanOrEqual(3, count($r));
    }

    public function testPriceUpperBound(): void
    {
        foreach (['price', 'compare_price'] as $f) {
            foreach ([1e20, PHP_INT_MAX, 1000000000000, 999999999999.99 + 1] as $v) {
                $this->assertErrorMentions(['variants' => [['sku' => 'A', $f => $v]]], 'variants[0].' . $f);
            }
            $r = $this->parse(['variants' => [['sku' => 'A', $f => 999999999999.99]]]);
            $this->assertInstanceOf(ProductInput::class, $r);
        }
    }

    public function testStockUpperBound(): void
    {
        $this->assertErrorMentions(['variants' => [['sku' => 'A', 'stock' => 8388608]]], 'variants[0].stock');
        $this->assertErrorMentions(['variants' => [['sku' => 'A', 'stock' => PHP_INT_MAX]]], 'variants[0].stock');
        $this->assertInstanceOf(ProductInput::class, $this->parse(['variants' => [['sku' => 'A', 'stock' => 8388607]]]));
    }

    public function testSkuDuplicateIsCaseInsensitive(): void
    {
        $this->assertErrorMentions(['variants' => [['sku' => 'ABC'], ['sku' => 'abc']]], 'variants[1].sku');
        $this->assertErrorMentions(['variants' => [['sku' => 'АБВ'], ['sku' => 'абв']]], 'variants[1].sku');
    }

    public function testOverlongSkuRejectedNotTruncated(): void
    {
        $this->assertErrorMentions(['variants' => [['sku' => str_repeat('a', 256)]]], 'variants[0].sku');
        $r = $this->parse(['variants' => [['sku' => str_repeat('a', 255)]]]);
        $this->assertSame(255, strlen($r->variants[0]->sku));
    }

    public function testSkuTrimsUnicodeSpaces(): void
    {
        $r = $this->parse(['variants' => [['sku' => "\u{00A0}\u{3000}A1\u{2003} "]]]);
        $this->assertSame('A1', $r->variants[0]->sku);
        $this->assertErrorMentions(['variants' => [['sku' => "\u{00A0}\u{3000}"]]], 'variants[0].sku');
    }

    public function testMissingVariantsMessage(): void
    {
        $this->assertErrorMentions(['name' => 'x'], 'product_id or at least one variant with sku is required');
    }

    public function testLangFormat(): void
    {
        foreach (["uk\n", '', 'u k', 'toolongcode1', 5] as $bad) {
            $this->assertErrorMentions(['lang' => $bad, 'variants' => [['sku' => 'A']]], 'lang');
        }
        $this->assertSame('pt-br', $this->parse(['lang' => 'pt-BR', 'variants' => [['sku' => 'A']]])->lang);
    }

    public function testNegativeZeroNormalised(): void
    {
        $r = $this->parse(['variants' => [['sku' => 'A', 'price' => -0.0]]]);
        $this->assertSame('0.0', var_export($r->variants[0]->price, true));
    }

    public function testTightDecimalCheck(): void
    {
        foreach ([19.9999999995, 4e-10, 0.001] as $v) {
            $this->assertErrorMentions(['variants' => [['sku' => 'A', 'price' => $v]]], 'variants[0].price');
        }
        foreach ([19.99, 0.07, 1.15, 999999999999.99] as $v) {
            $this->assertInstanceOf(ProductInput::class, $this->parse(['variants' => [['sku' => 'A', 'price' => $v]]]), (string) $v);
        }
    }

    public function testPerItemCaps(): void
    {
        $variants = array_map(static fn (int $i) => ['sku' => "S$i"], range(1, 101));
        $this->assertErrorMentions(['variants' => $variants], 'variants');
        $this->assertInstanceOf(ProductInput::class, $this->parse(['variants' => array_slice($variants, 0, 100)]));

        $cats = range(1, 51);
        $this->assertErrorMentions(['categories' => $cats, 'variants' => [['sku' => 'A']]], 'categories');

        $features = array_map(static fn (int $i) => ['feature_id' => $i, 'value' => 'v'], range(1, 101));
        $this->assertErrorMentions(['features' => $features, 'variants' => [['sku' => 'A']]], 'features');
    }

    public function testItemResult(): void
    {
        $r = new ItemResult(2, 'error', null, ['x'], []);
        $this->assertSame(['index' => 2, 'status' => 'error', 'product_id' => null, 'errors' => ['x'], 'changes' => []], $r->toArray());
    }
}
