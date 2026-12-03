<?php

namespace Modules\Sviat\McpServer;

use Okay\Modules\Sviat\McpServer\Helpers\McpTokensHelper;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\AuthenticatorInterface;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\Http\IncomingRequest;
use Okay\Modules\Sviat\McpServer\Mcp\Pipeline;
use Okay\Modules\Sviat\McpServer\Mcp\Protocol;
use Okay\Modules\Sviat\McpServer\Mcp\RateLimiter;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\ToolRegistry;
use Okay\Modules\Sviat\McpServer\ModuleSettings;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[AllowMockObjectsWithoutExpectations]
class PipelineTest extends TestCase
{
    private const TOKEN = 'okmcp_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const INIT = '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18"}}';
    private const LIST = '{"jsonrpc":"2.0","id":2,"method":"tools/list"}';

    private ModuleSettings&MockObject $settings;
    private AuthenticatorInterface&MockObject $authenticator;
    private McpTokensHelper&MockObject $tokens;
    private RateLimiter&MockObject $limiter;
    private \DateTimeImmutable $now;
    /** @var list<string> */
    private array $hitBuckets = [];

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2030-06-01 12:00:00');
        $this->hitBuckets = [];
        $this->settings = $this->settingsMock(enabled: true, allowHttp: false);
        $this->authenticator = $this->createMock(AuthenticatorInterface::class);
        $this->authenticator->method('authenticate')->willReturnCallback(
            static fn(?string $token) => $token === self::TOKEN ? new Principal(7, 3, ['catalog:read'], ['products']) : null,
        );
        $this->tokens = $this->createMock(McpTokensHelper::class);
        $this->limiter = $this->createMock(RateLimiter::class);
        $this->limiter->method('hit')->willReturnCallback(function (string $bucket) {
            $this->hitBuckets[] = $bucket;
            return 0;
        });
    }

    private function settingsMock(bool $enabled, bool $allowHttp): ModuleSettings&MockObject
    {
        $settings = $this->createMock(ModuleSettings::class);
        $settings->method('enabled')->willReturn($enabled);
        $settings->method('allowHttp')->willReturn($allowHttp);
        $settings->method('allowedOrigins')->willReturn(['https://allowed.example']);
        $settings->method('ratePerToken')->willReturn(120);
        $settings->method('rateFailedPerIp')->willReturn(10);

        return $settings;
    }

    private function pipeline(): Pipeline
    {
        return new Pipeline(
            $this->settings,
            $this->authenticator,
            $this->tokens,
            $this->limiter,
            new Protocol(new ToolRegistry([]), static fn(): string => '1.0.0', new NullLogger(), $this->createStub(\Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper::class)),
            new NullLogger(),
        );
    }

    /** @param array<string, string> $headers */
    private function request(
        string $body = self::INIT,
        array $headers = [],
        string $method = 'POST',
        bool $https = true,
        string $ip = '203.0.113.5',
    ): IncomingRequest {
        $headers += [
            'content-type' => 'application/json',
            'authorization' => 'Bearer ' . self::TOKEN,
        ];

        return new IncomingRequest($method, $https, $headers, $body, $ip);
    }

    public function testDisabledModuleIs404(): void
    {
        $this->settings = $this->settingsMock(enabled: false, allowHttp: false);

        $this->assertSame(404, $this->pipeline()->handle($this->request(), $this->now)->status);
    }

    public function testPlainHttpIs403UnlessAllowed(): void
    {
        $this->assertSame(403, $this->pipeline()->handle($this->request(https: false), $this->now)->status);

        $this->settings = $this->settingsMock(enabled: true, allowHttp: true);
        $this->assertSame(200, $this->pipeline()->handle($this->request(https: false), $this->now)->status);
    }

    public function testNonPostIs405WithAllow(): void
    {
        foreach (['GET', 'DELETE', 'PUT'] as $method) {
            $response = $this->pipeline()->handle($this->request(method: $method), $this->now);
            $this->assertSame(405, $response->status, $method);
            $this->assertSame('POST', $response->headers['Allow']);
        }
    }

    public function testForeignOriginIs403AndAllowedOriginPasses(): void
    {
        $this->assertSame(403, $this->pipeline()->handle($this->request(headers: ['origin' => 'https://evil.example']), $this->now)->status);
        $this->assertSame(403, $this->pipeline()->handle($this->request(headers: ['origin' => 'null']), $this->now)->status);
        $this->assertSame(200, $this->pipeline()->handle($this->request(headers: ['origin' => 'https://allowed.example']), $this->now)->status);
        $this->assertSame(200, $this->pipeline()->handle($this->request(), $this->now)->status);
    }

    public function testContentTypeMustBeJson(): void
    {
        $this->assertSame(415, $this->pipeline()->handle($this->request(headers: ['content-type' => 'text/plain']), $this->now)->status);
        $this->assertSame(415, $this->pipeline()->handle($this->request(headers: ['content-type' => '']), $this->now)->status);
        $this->assertSame(200, $this->pipeline()->handle($this->request(headers: ['content-type' => 'Application/JSON; charset=utf-8']), $this->now)->status);
    }

    public function testOversizedBodyIs413(): void
    {
        $this->assertSame(413, $this->pipeline()->handle($this->request(body: str_repeat('a', 1048577)), $this->now)->status);
        $this->assertSame(413, $this->pipeline()->handle($this->request(headers: ['content-length' => '1048577']), $this->now)->status);
    }

    public function testLockedIpStillLetsAValidTokenThrough(): void
    {
        $limiter = $this->createMock(RateLimiter::class);
        $limiter->expects($this->never())->method('peek');
        $limiter->expects($this->once())->method('hit')->with('t:7', 120, $this->now->getTimestamp())->willReturn(0);
        $this->limiter = $limiter;

        $this->assertSame(200, $this->pipeline()->handle($this->request(), $this->now)->status);
    }

    public function testFailureOverTheIpBudgetIs429FromTheSameHit(): void
    {
        $limiter = $this->createMock(RateLimiter::class);
        $limiter->expects($this->never())->method('peek');
        $limiter->expects($this->once())->method('hit')->with('ipfail:203.0.113.5', 10, $this->now->getTimestamp())->willReturn(17);
        $this->limiter = $limiter;

        $response = $this->pipeline()->handle($this->request(headers: ['authorization' => 'Bearer okmcp_' . str_repeat('b', 43)]), $this->now);

        $this->assertSame(429, $response->status);
        $this->assertSame('17', $response->headers['Retry-After']);
    }

    public function testMalformedTokenNeverReachesTheTokenTable(): void
    {
        $this->authenticator = $this->createMock(AuthenticatorInterface::class);
        $this->authenticator->expects($this->never())->method('authenticate');

        foreach (['Bearer wrong', 'Bearer okmcp_short', 'Bearer okmcp_' . str_repeat('a', 44), 'Bearer okmcp_' . str_repeat('a', 42) . '!'] as $header) {
            $this->assertSame(401, $this->pipeline()->handle($this->request(headers: ['authorization' => $header]), $this->now)->status, $header);
        }
        $this->assertSame(401, $this->pipeline()->handle(new IncomingRequest('POST', true, ['content-type' => 'application/json'], self::INIT, '203.0.113.5'), $this->now)->status);
        $this->assertSame(array_fill(0, 5, 'ipfail:203.0.113.5'), $this->hitBuckets);
    }

    /** Атомарний лічильник у базі віддає кожному запиту свій номер; рішення лише за ним. */
    public function testIpBudgetAdmitsExactlyTheLimitOfFailures(): void
    {
        $counts = [];
        $limiter = $this->createMock(RateLimiter::class);
        $limiter->expects($this->never())->method('peek');
        $limiter->method('hit')->willReturnCallback(static function (string $bucket, int $limit) use (&$counts): int {
            $counts[$bucket] = ($counts[$bucket] ?? 0) + 1;

            return $counts[$bucket] <= $limit ? 0 : 30;
        });
        $this->limiter = $limiter;

        $statuses = [];
        for ($i = 0; $i < 60; $i++) {
            $statuses[] = $this->pipeline()->handle($this->request(headers: ['authorization' => 'Bearer okmcp_' . str_repeat('c', 43)]), $this->now)->status;
        }

        $this->assertSame(['401' => 10, '429' => 50], array_map(intval(...), array_count_values(array_map(strval(...), $statuses))));
        $this->assertSame(200, $this->pipeline()->handle($this->request(), $this->now)->status);
    }

    /** A flood from one IP must not flood the log: only failures inside the budget are written. */
    public function testAuthFailuresAreLoggedOnlyWhileTheIpIsWithinItsBudget(): void
    {
        $counts = [];
        $this->limiter = $this->createMock(RateLimiter::class);
        $this->limiter->method('hit')->willReturnCallback(static function (string $bucket, int $limit) use (&$counts): int {
            $counts[$bucket] = ($counts[$bucket] ?? 0) + 1;

            return $counts[$bucket] <= $limit ? 0 : 30;
        });
        $logged = [];
        $logger = new class ($logged) extends \Psr\Log\AbstractLogger {
            public function __construct(private array &$lines) {}

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->lines[] = [$level, (string) $message, $context];
            }
        };
        $pipeline = new Pipeline(
            $this->settings, $this->authenticator, $this->tokens, $this->limiter,
            new Protocol(new ToolRegistry([]), static fn(): string => '1.0.0', new NullLogger(), $this->createStub(\Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper::class)),
            $logger,
        );

        $pipeline->handle($this->request(headers: ['authorization' => 'Bearer wrong']), $this->now);
        for ($i = 0; $i < 59; $i++) {
            $pipeline->handle($this->request(headers: ['authorization' => 'Bearer okmcp_' . str_repeat('c', 43)]), $this->now);
        }

        $this->assertCount(10, $logged);
        $this->assertSame(['debug', 'MCP: автентифікацію відхилено'], [$logged[0][0], $logged[0][1]]);
        $this->assertSame(['reason' => 'malformed', 'ip' => '203.0.113.5'], $logged[0][2]);
        $this->assertStringNotContainsString(str_repeat('c', 43), json_encode($logged));
    }

    public function testAuthFailureIs401AndCountsIpFail(): void
    {
        $response = $this->pipeline()->handle($this->request(headers: ['authorization' => 'Bearer wrong']), $this->now);

        $this->assertSame(401, $response->status);
        $this->assertSame('Bearer', $response->headers['WWW-Authenticate']);
        $this->assertSame(['ipfail:203.0.113.5'], $this->hitBuckets);
    }

    public function testSuccessfulAuthDoesNotSpendFailureBudget(): void
    {
        $this->pipeline()->handle($this->request(), $this->now);

        $this->assertSame(['t:7'], $this->hitBuckets);
    }

    public function testSameBodyForAllAuthFailures(): void
    {
        $bodies = [];
        foreach ([[], ['authorization' => 'Bearer unknown'], ['authorization' => 'Basic abc'], ['x-okay-mcp-token' => 'revoked']] as $headers) {
            $request = new IncomingRequest('POST', true, $headers + ['content-type' => 'application/json'], self::INIT, '203.0.113.5');
            $response = $this->pipeline()->handle($request, $this->now);
            $this->assertSame(401, $response->status);
            $bodies[] = [$response->body, $response->headers];
        }

        $this->assertCount(1, array_unique(array_map(serialize(...), $bodies)));
    }

    public function testTokenRateLimitIs429WithRetryAfter(): void
    {
        $limiter = $this->createMock(RateLimiter::class);
        $limiter->expects($this->once())->method('hit')->with('t:7', 120, $this->now->getTimestamp())->willReturn(42);
        $this->limiter = $limiter;

        $response = $this->pipeline()->handle($this->request(), $this->now);

        $this->assertSame(429, $response->status);
        $this->assertSame('42', $response->headers['Retry-After']);
    }

    public function testRateLimiterFailureFailsClosed(): void
    {
        $limiter = $this->createMock(RateLimiter::class);
        $limiter->method('hit')->willThrowException(new \RuntimeException('db down'));
        $this->limiter = $limiter;
        $this->assertSame(503, $this->pipeline()->handle($this->request(headers: ['authorization' => 'Bearer wrong']), $this->now)->status);

        $limiter = $this->createMock(RateLimiter::class);
        $limiter->method('hit')->willThrowException(new \RuntimeException('db down'));
        $this->limiter = $limiter;
        $response = $this->pipeline()->handle($this->request(), $this->now);
        $this->assertSame(503, $response->status);
        $this->assertStringNotContainsString('db down', (string) $response->body);
    }

    public function testAuthenticatorFailureIs500Generic(): void
    {
        $this->authenticator = $this->createMock(AuthenticatorInterface::class);
        $this->authenticator->method('authenticate')->willThrowException(new \RuntimeException('secret detail'));

        $response = $this->pipeline()->handle($this->request(), $this->now);

        $this->assertSame(500, $response->status);
        $this->assertStringNotContainsString('secret detail', (string) $response->body);
    }

    public function testUnsupportedProtocolVersionIs400ExceptOnInitialize(): void
    {
        $response = $this->pipeline()->handle($this->request(self::LIST, ['mcp-protocol-version' => '1999-01-01']), $this->now);
        $this->assertSame(400, $response->status);

        $this->assertSame(200, $this->pipeline()->handle($this->request(self::LIST), $this->now)->status);
        $this->assertSame(200, $this->pipeline()->handle($this->request(self::LIST, ['mcp-protocol-version' => '2025-11-25']), $this->now)->status);
        $this->assertSame(200, $this->pipeline()->handle($this->request(self::INIT, ['mcp-protocol-version' => '1999-01-01']), $this->now)->status);
    }

    public function testNotificationIs202WithoutBody(): void
    {
        $response = $this->pipeline()->handle($this->request('{"jsonrpc":"2.0","method":"notifications/initialized"}'), $this->now);

        $this->assertSame(202, $response->status);
        $this->assertNull($response->body);
    }

    public function testInitializeIs200Json(): void
    {
        $this->tokens->expects($this->once())->method('touch')->with(7, '203.0.113.5', $this->now);

        $response = $this->pipeline()->handle($this->request(), $this->now);

        $this->assertSame(200, $response->status);
        $this->assertSame('application/json', $response->headers['Content-Type']);
        $decoded = json_decode((string) $response->body, true);
        $this->assertSame('2025-06-18', $decoded['result']['protocolVersion']);
    }

    public function testToolsListIsEmptyList(): void
    {
        $decoded = json_decode((string) $this->pipeline()->handle($this->request(self::LIST), $this->now)->body, true);

        $this->assertSame([], $decoded['result']['tools']);
    }

    public function testBadJsonIsJsonRpcParseError(): void
    {
        $response = $this->pipeline()->handle($this->request('{nope'), $this->now);

        $this->assertSame(200, $response->status);
        $this->assertSame(-32700, json_decode((string) $response->body, true)['error']['code']);
    }

    public function testBatchIsInvalidRequest(): void
    {
        $response = $this->pipeline()->handle($this->request('[' . self::INIT . ']'), $this->now);

        $this->assertSame(-32600, json_decode((string) $response->body, true)['error']['code']);
    }

    public function testUnexpectedFailureAfterAuthIsInternalErrorWithoutDetails(): void
    {
        $this->tokens->method('touch')->willThrowException(new \RuntimeException('secret detail'));

        $response = $this->pipeline()->handle($this->request(), $this->now);

        $this->assertSame(200, $response->status);
        $error = json_decode((string) $response->body, true)['error'];
        $this->assertSame(-32603, $error['code']);
        $this->assertStringNotContainsString('secret detail', (string) $response->body);
        $this->assertMatchesRegularExpression('/[0-9a-f]{16}/', $error['message']);
    }

    public function testNoStoreHeaderEverywhere(): void
    {
        $requests = [
            $this->request(method: 'GET'),
            $this->request(https: false),
            $this->request(headers: ['content-type' => 'text/plain']),
            $this->request(headers: ['authorization' => 'Bearer wrong']),
            $this->request(),
            $this->request('{"jsonrpc":"2.0","method":"notifications/initialized"}'),
            $this->request(self::LIST, ['mcp-protocol-version' => '1999-01-01']),
        ];
        foreach ($requests as $i => $request) {
            $response = $this->pipeline()->handle($request, $this->now);
            $this->assertSame('no-store', $response->headers['Cache-Control'] ?? null, "запит {$i}, статус {$response->status}");
        }
    }

    public function testHttpsViaForwardedProto(): void
    {
        $server = ['REQUEST_METHOD' => 'POST', 'HTTP_X_FORWARDED_PROTO' => 'HTTPS', 'REMOTE_ADDR' => '203.0.113.5'];
        $this->assertTrue(IncomingRequest::fromServer($server, '')->https);
        $this->assertTrue(IncomingRequest::fromServer(['HTTPS' => 'on'] + $server, '')->https);
        $this->assertFalse(IncomingRequest::fromServer(['HTTPS' => 'off', 'HTTP_X_FORWARDED_PROTO' => 'http'] + $server, '')->https);
        $this->assertFalse(IncomingRequest::fromServer(['REQUEST_METHOD' => 'POST'], '')->https);
    }

    public function testFromServerNormalisesHeadersAndIp(): void
    {
        $request = IncomingRequest::fromServer([
            'REQUEST_METHOD' => 'post',
            'REMOTE_ADDR' => 'not-an-ip',
            'CONTENT_TYPE' => 'application/json',
            'CONTENT_LENGTH' => '2',
            'HTTP_AUTHORIZATION' => 'Bearer x',
            'HTTP_X_OKAY_MCP_TOKEN' => 'y',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.9',
        ], '{}');

        $this->assertSame('POST', $request->method);
        $this->assertSame('0.0.0.0', $request->ip);
        $this->assertSame('Bearer x', $request->headers['authorization']);
        $this->assertSame('y', $request->headers['x-okay-mcp-token']);
        $this->assertSame('application/json', $request->headers['content-type']);
        $this->assertSame('2', $request->headers['content-length']);
        $this->assertSame('2001:db8::1', IncomingRequest::fromServer(['REMOTE_ADDR' => '2001:db8::1'], '')->ip);
    }
}
