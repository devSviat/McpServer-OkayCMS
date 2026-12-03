<?php

namespace Modules\Sviat\McpServer;

use Okay\Modules\Sviat\McpServer\Mcp\Http\OriginNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OriginNormalizerTest extends TestCase
{
    public static function cases(): iterable
    {
        yield 'plain' => ['https://app.example', 'https://app.example'];
        yield 'uppercase' => ['HTTPS://App.Example', 'https://app.example'];
        yield 'default https port stripped' => ['https://app.example:443', 'https://app.example'];
        yield 'default http port stripped' => ['http://app.example:80', 'http://app.example'];
        yield 'custom port kept' => ['https://app.example:8443', 'https://app.example:8443'];
        yield 'non default port for scheme kept' => ['https://app.example:80', 'https://app.example:80'];
        yield 'trailing slash' => ['https://app.example/', 'https://app.example'];
        yield 'ipv6' => ['http://[::1]:3000', 'http://[::1]:3000'];
        yield 'null' => ['null', null];
        yield 'wildcard' => ['*', null];
        yield 'wildcard host' => ['https://*.example', null];
        yield 'no scheme' => ['app.example', null];
        yield 'ftp' => ['ftp://app.example', null];
        yield 'path' => ['https://app.example/x', null];
        yield 'query' => ['https://app.example?x=1', null];
        yield 'userinfo' => ['https://user@app.example', null];
        yield 'port zero' => ['https://app.example:0', null];
        yield 'port too big' => ['https://app.example:70000', null];
        yield 'leading dot' => ['https://.app.example', null];
        yield 'trailing dot' => ['https://app.example.', null];
        yield 'empty label' => ['https://app..example', null];
        yield 'label starts with dash' => ['https://-app.example', null];
        yield 'label ends with dash' => ['https://app-.example', null];
        yield 'inner dash ok' => ['https://my-app.example', 'https://my-app.example'];
        yield 'empty' => ['', null];
        yield 'spaces inside' => ['https://app .example', null];
    }

    #[DataProvider('cases')]
    public function testNormalize(string $input, ?string $expected): void
    {
        $this->assertSame($expected, OriginNormalizer::normalize($input));
    }
}
