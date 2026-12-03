<?php

namespace Modules\Sviat\McpServer;

use Okay\Modules\Sviat\McpServer\Mcp\Auth\IpAllowlist;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class IpAllowlistTest extends TestCase
{
    public static function cases(): iterable
    {
        yield 'v4 /12 last address' => ['10.16.0.0/12', '10.31.255.255', true];
        yield 'v4 /12 first address' => ['10.16.0.0/12', '10.16.0.0', true];
        yield 'v4 /12 just outside above' => ['10.16.0.0/12', '10.32.0.0', false];
        yield 'v4 /12 just outside below' => ['10.16.0.0/12', '10.15.255.255', false];
        yield 'v6 /33 inside' => ['2001:db8::/33', '2001:db8:7fff::1', true];
        yield 'v6 /33 just outside' => ['2001:db8::/33', '2001:db8:8000::1', false];
        yield 'v4 /0 any v4' => ['0.0.0.0/0', '203.0.113.9', true];
        yield 'v4-mapped remote address matches v4 cidr' => ['10.0.0.0/8', '::ffff:10.0.0.1', true];
        yield 'v4-mapped remote address matches v4 single' => ['203.0.113.9', '::FFFF:203.0.113.9', true];
        yield 'v4-mapped remote address outside v4 cidr' => ['10.0.0.0/8', '::ffff:11.0.0.1', false];
        yield 'plain v6 never matches v4 cidr' => ['0.0.0.0/0', '2001:db8::1', false];
        yield 'plain v6 still matches v6 cidr' => ['2001:db8::/32', '2001:db8::1', true];
        yield 'v4-compatible v6 is not mapped' => ['10.0.0.0/8', '::10.0.0.1', false];
        yield 'empty list is unrestricted' => ['', '203.0.113.9', true];
    }

    #[DataProvider('cases')]
    public function testPermits(string $list, string $ip, bool $expected): void
    {
        $this->assertSame($expected, IpAllowlist::permits($list, $ip));
    }

    public static function entries(): iterable
    {
        yield 'v4' => ['203.0.113.9', true];
        yield 'v4 cidr' => ['10.0.0.0/8', true];
        yield 'v6' => ['2001:db8::1', true];
        yield 'v6 cidr' => ['2001:db8::/33', true];
        yield 'garbage' => ['not-an-ip', false];
        yield 'empty' => ['', false];
        yield 'v4 prefix too long' => ['10.0.0.0/33', false];
        yield 'v6 prefix too long' => ['2001:db8::/129', false];
        yield 'two slashes' => ['10.0.0.0/8/8', false];
        yield 'non numeric prefix' => ['10.0.0.0/x', false];
        yield 'wildcard' => ['*', false];
        yield 'hostname' => ['example.com', false];
    }

    #[DataProvider('entries')]
    public function testIsValidEntry(string $entry, bool $expected): void
    {
        $this->assertSame($expected, IpAllowlist::isValidEntry($entry));
    }
}
