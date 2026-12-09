<?php

namespace Modules\Sviat\McpServer;

use Okay\Modules\Sviat\McpServer\Mcp\Catalog\SeoPlaceholders;
use PHPUnit\Framework\TestCase;

class SeoPlaceholdersTest extends TestCase
{
    public function testKnownFilterPlaceholdersAndAliasFormsPass(): void
    {
        $text = '{$category} {$brand} {$f_alias_gen} {$o_alias_gen_2} {$f_alias_gen_2}';

        $this->assertSame([], SeoPlaceholders::unknown($text, 'filter', ['gen'], []));
    }

    public function testUnknownAndWrongKindPlaceholdersAreListedOnce(): void
    {
        $text = '{$product} {$typo} {$typo} {$f_alias_missing}';

        $this->assertSame(['{$product}', '{$typo}', '{$f_alias_missing}'], SeoPlaceholders::unknown($text, 'filter', ['gen'], []));
    }

    public function testProductKindAcceptsFeatureAutoIds(): void
    {
        $text = '{$product} {$colour} {$colour_value} {$nope}';

        $this->assertSame(['{$nope}'], SeoPlaceholders::unknown($text, 'product', [], ['colour', 'colour_value']));
    }

    public function testTextWithoutPlaceholdersAndPlainBracesPass(): void
    {
        $this->assertSame([], SeoPlaceholders::unknown('Plain {text} $price', 'product', [], []));
    }

    public function testForkBlockMarkersAreKnownWhenTheClassExists(): void
    {
        if (!class_exists(\Okay\Core\MetadataTemplate::class)) {
            $this->markTestSkipped('MetadataTemplate is fork only');
        }
        $start = constant(\Okay\Core\MetadataTemplate::class . '::BLOCK_START');
        $end = constant(\Okay\Core\MetadataTemplate::class . '::BLOCK_END');

        $this->assertSame(['{$typo}'], SeoPlaceholders::unknown($start . '{$category} {$typo}' . $end, 'filter', [], []));
        $this->assertSame([], SeoPlaceholders::unknown($start . '{$product}' . $end, 'product', [], []));
    }
}
