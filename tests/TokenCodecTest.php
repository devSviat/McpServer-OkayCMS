<?php

namespace Modules\Sviat\McpServer;

use Okay\Modules\Sviat\McpServer\Mcp\Auth\TokenCodec;
use PHPUnit\Framework\TestCase;

class TokenCodecTest extends TestCase
{
    public function testGeneratedTokenFormat(): void
    {
        $token = TokenCodec::generate();

        $this->assertMatchesRegularExpression('/^okmcp_[A-Za-z0-9_-]{43}$/', $token);
        $this->assertNotSame($token, TokenCodec::generate());
    }

    public function testHashIsSha256Hex(): void
    {
        $this->assertSame(hash('sha256', 'okmcp_abc'), TokenCodec::hash('okmcp_abc'));
    }

    public function testHintIsEightCharsAfterPrefix(): void
    {
        $this->assertSame('abcdefgh', TokenCodec::hint('okmcp_abcdefghIJKL'));
    }

    public function testExtractBearerAndFallbackHeader(): void
    {
        $this->assertSame('okmcp_x', TokenCodec::extract(['authorization' => 'Bearer okmcp_x']));
        $this->assertSame('okmcp_x', TokenCodec::extract(['authorization' => 'bEaReR   okmcp_x']));
        $this->assertSame('okmcp_y', TokenCodec::extract(['x-okay-mcp-token' => 'okmcp_y']));
        $this->assertSame('okmcp_x', TokenCodec::extract(['authorization' => 'Bearer okmcp_x', 'x-okay-mcp-token' => 'okmcp_y']));
        $this->assertSame('okmcp_y', TokenCodec::extract(['authorization' => 'Basic dXNlcjpwYXNz', 'x-okay-mcp-token' => 'okmcp_y']));
        $this->assertNull(TokenCodec::extract([]));
        $this->assertNull(TokenCodec::extract(['authorization' => 'Bearer ']));
        $this->assertNull(TokenCodec::extract(['authorization' => 'Bearer a b']));
        $this->assertNull(TokenCodec::extract(['x-okay-mcp-token' => '  ']));
    }

    public function testExtractIgnoresQueryString(): void
    {
        $params = (new \ReflectionMethod(TokenCodec::class, 'extract'))->getParameters();

        $this->assertCount(1, $params);
        $this->assertSame('lowercasedHeaders', $params[0]->getName());
    }

    public function testPasswordFingerprintIsSha256OfHash(): void
    {
        $this->assertSame(hash('sha256', 'stored-hash'), TokenCodec::passwordFingerprint('stored-hash'));
        $this->assertNotSame(TokenCodec::passwordFingerprint('a'), TokenCodec::passwordFingerprint('b'));
    }
}
