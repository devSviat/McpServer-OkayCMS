<?php

namespace Modules\Sviat\McpServer;

use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Mcp\AuditEntry;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use Okay\Modules\Sviat\McpServer\Mcp\JsonRpc;
use Okay\Modules\Sviat\McpServer\Mcp\JsonRpcError;
use Okay\Modules\Sviat\McpServer\Mcp\Protocol;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\CallContext;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\ToolInterface;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\ToolRegistry;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\ToolResult;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

class ProtocolTest extends TestCase
{
    private LoggerInterface $logger;

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        $this->logged = [];
        $this->logger = new class ($this->logged) extends AbstractLogger {
            public function __construct(private array &$sink) {}

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $exception = $context['exception'] ?? null;
                unset($context['exception']);
                $this->sink[] = $message . ' ' . json_encode($context) . ' ' . ($exception instanceof \Throwable ? $exception->getMessage() : '');
            }
        };
    }

    /** @var list<AuditEntry> */
    private array $audited = [];
    private bool $auditFails = false;

    private function protocol(ToolInterface ...$tools): Protocol
    {
        $audit = $this->createStub(McpAuditHelper::class);
        $audit->method('record')->willReturnCallback(function ($p, $ip, $rid, AuditEntry $e): void {
            if ($this->auditFails) {
                throw new \RuntimeException('audit down');
            }
            $this->audited[] = $e;
        });

        return new Protocol(new ToolRegistry($tools), static fn(): string => '1.0.0', $this->logger, $audit);
    }

    private function reader(): Principal
    {
        return new Principal(1, 1, ['catalog:read'], ['sviat__mcp']);
    }

    private function ctx(): CallContext
    {
        return new CallContext('req-123', '127.0.0.1');
    }

    private function fakeTool(string $name, string $scope, ?\Closure $body = null, array $permissions = []): ToolInterface
    {
        return new class ($name, $scope, $body, $permissions) implements ToolInterface {
            public function __construct(private string $n, private string $scope, private ?\Closure $body, private array $permissions) {}

            public function name(): string { return $this->n; }
            public function description(): string { return 'Fake ' . $this->n; }
            public function inputSchema(): array { return ['type' => 'object', 'properties' => new \stdClass()]; }
            public function annotations(): array { return ['readOnlyHint' => true]; }
            public function requiredScope(): string { return $this->scope; }
            public function requiredPermissions(): array { return $this->permissions; }

            public function call(array $args, Principal $principal, CallContext $ctx): ToolResult
            {
                if ($this->body !== null) {
                    return ($this->body)($args);
                }
                return new ToolResult(false, ['ok' => true], 'done');
            }
        };
    }

    public function testInitializeEchoesSupportedClientVersion(): void
    {
        $response = $this->protocol()->handle(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18']],
            $this->reader(),
            $this->ctx(),
        );

        $this->assertSame('2025-06-18', $response['result']['protocolVersion']);
        $this->assertSame(['tools' => ['listChanged' => false]], $response['result']['capabilities']);
        $this->assertSame('okay-mcp', $response['result']['serverInfo']['name']);
        $this->assertSame('1.0.0', $response['result']['serverInfo']['version']);
        $this->assertNotSame('', $response['result']['instructions']);
        $this->assertSame(1, $response['id']);
    }

    public function testInitializeFallsBackToNewestForUnknownVersion(): void
    {
        $response = $this->protocol()->handle(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '1999-01-01']],
            $this->reader(),
            $this->ctx(),
        );

        $this->assertSame('2025-11-25', $response['result']['protocolVersion']);
    }

    public function testNotificationReturnsNull(): void
    {
        $this->assertNull($this->protocol()->handle(
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            $this->reader(),
            $this->ctx(),
        ));
    }

    public function testPing(): void
    {
        $response = $this->protocol()->handle(['jsonrpc' => '2.0', 'id' => 'a', 'method' => 'ping'], $this->reader(), $this->ctx());

        $this->assertEquals(new \stdClass(), $response['result']);
    }

    public function testBatchArrayIsRejected(): void
    {
        $decoded = JsonRpc::decode('[{"jsonrpc":"2.0","id":1,"method":"ping"}]');

        $this->assertInstanceOf(JsonRpcError::class, $decoded);
        $this->assertSame(-32600, $decoded->code);
    }

    public function testScalarBodyIsRejected(): void
    {
        $decoded = JsonRpc::decode('42');

        $this->assertInstanceOf(JsonRpcError::class, $decoded);
        $this->assertSame(-32600, $decoded->code);
    }

    public function testSyntaxErrorIsParseError(): void
    {
        $decoded = JsonRpc::decode('{nope');

        $this->assertInstanceOf(JsonRpcError::class, $decoded);
        $this->assertSame(-32700, $decoded->code);
    }

    public function testDeepJsonRejected(): void
    {
        $body = str_repeat('[', 40) . str_repeat(']', 40);
        $decoded = JsonRpc::decode('{"a":' . $body . '}');

        $this->assertInstanceOf(JsonRpcError::class, $decoded);
        $this->assertContains($decoded->code, [-32700, -32600]);
    }

    public function testValidObjectIsDecoded(): void
    {
        $this->assertSame(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'],
            JsonRpc::decode('{"jsonrpc":"2.0","id":1,"method":"ping"}'),
        );
    }

    public function testMessageWithoutMethodIsInvalidRequest(): void
    {
        $response = $this->protocol()->handle(['jsonrpc' => '2.0', 'id' => 1], $this->reader(), $this->ctx());

        $this->assertSame(-32600, $response['error']['code']);
    }

    public function testUnknownMethod(): void
    {
        $response = $this->protocol()->handle(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'resources/list'], $this->reader(), $this->ctx());

        $this->assertSame(-32601, $response['error']['code']);
        $this->assertSame(7, $response['id']);
    }

    public function testToolsListShowsOnlyAllowedTools(): void
    {
        $protocol = $this->protocol($this->fakeTool('read_tool', 'catalog:read'), $this->fakeTool('write_tool', 'catalog:write'));

        $response = $protocol->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $this->reader(), $this->ctx());

        $tools = $response['result']['tools'];
        $this->assertCount(1, $tools);
        $this->assertSame('read_tool', $tools[0]['name']);
        foreach (['name', 'description', 'inputSchema', 'annotations'] as $key) {
            $this->assertArrayHasKey($key, $tools[0]);
        }
    }

    public function testToolsCallReturnsToolResult(): void
    {
        $protocol = $this->protocol($this->fakeTool('read_tool', 'catalog:read'));

        $response = $protocol->handle(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'read_tool', 'arguments' => []]],
            $this->reader(),
            $this->ctx(),
        );

        $this->assertSame(
            ['content' => [['type' => 'text', 'text' => 'done']], 'structuredContent' => ['ok' => true], 'isError' => false],
            $response['result'],
        );
    }

    public function testCallOfHiddenToolIsDenied(): void
    {
        $protocol = $this->protocol($this->fakeTool('write_tool', 'catalog:write'));
        $hidden = $protocol->handle(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'write_tool']],
            $this->reader(),
            $this->ctx(),
        );
        $missing = $protocol->handle(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'nope']],
            $this->reader(),
            $this->ctx(),
        );

        $this->assertSame(-32602, $hidden['error']['code']);
        $this->assertStringContainsString('Unknown tool', $hidden['error']['message']);
        $this->assertSame($missing, $hidden);
    }

    public function testToolWithMissingManagerPermissionIsHiddenAndDenied(): void
    {
        $protocol = $this->protocol($this->fakeTool('guarded', 'catalog:read', null, ['products']));

        $list = $protocol->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $this->reader(), $this->ctx());
        $call = $protocol->handle(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'guarded']],
            $this->reader(),
            $this->ctx(),
        );
        $unknown = $protocol->handle(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'nope']],
            $this->reader(),
            $this->ctx(),
        );

        $this->assertSame([], $list['result']['tools']);
        $this->assertSame(-32602, $call['error']['code']);
        $this->assertSame($unknown, $call);

        $withPermission = new Principal(1, 1, ['catalog:read'], ['products']);
        $this->assertCount(1, $protocol->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $withPermission, $this->ctx())['result']['tools']);
    }

    public function testErrorResultOmitsStructuredContent(): void
    {
        $boom = $this->fakeTool('read_tool', 'catalog:read', function (): never {
            throw new \RuntimeException('x');
        });

        $response = $this->protocol($boom)->handle(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'read_tool']],
            $this->reader(),
            $this->ctx(),
        );

        $decoded = json_decode(json_encode($response), false);
        $this->assertFalse(property_exists($decoded->result, 'structuredContent'));
        $this->assertTrue($decoded->result->isError);
    }

    public function testToolResultRejectsListAsStructuredContent(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ToolResult(false, [1, 2], 'x');
    }

    public function testToolsCallRejectsInvalidParams(): void
    {
        $protocol = $this->protocol($this->fakeTool('read_tool', 'catalog:read'));

        foreach ([[], ['name' => 5], ['name' => 'read_tool', 'arguments' => 'x']] as $params) {
            $response = $protocol->handle(
                ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => $params],
                $this->reader(),
                $this->ctx(),
            );
            $this->assertSame(-32602, $response['error']['code']);
        }
    }

    public function testToolExceptionDoesNotLeakTrace(): void
    {
        $boom = $this->fakeTool('read_tool', 'catalog:read', function (): never {
            throw new \RuntimeException('secret path /var/www');
        });

        $response = $this->protocol($boom)->handle(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'read_tool', 'arguments' => []]],
            $this->reader(),
            $this->ctx(),
        );

        $this->assertTrue($response['result']['isError']);
        $text = $response['result']['content'][0]['text'];
        $this->assertStringContainsString('req-123', $text);
        $this->assertStringNotContainsString('/var/www', $text);
        $this->assertStringNotContainsString('/var/www', json_encode($response));
        $this->assertStringContainsString('req-123', $this->logged[0]);
        $this->assertStringContainsString('/var/www', $this->logged[0]);
    }

    private function callByName(Protocol $protocol, string $name): array
    {
        return $protocol->handle(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name]],
            $this->reader(),
            $this->ctx(),
        );
    }

    public function testRefusedKnownToolWritesDeniedAuditAndSameResponse(): void
    {
        $protocol = $this->protocol($this->fakeTool('write_tool', 'catalog:write'));

        $denied = $this->callByName($protocol, 'write_tool');
        $unknown = $this->callByName($protocol, 'nope');

        $this->assertSame($unknown['error'], $denied['error']);
        $this->assertCount(1, $this->audited);
        $this->assertSame('write_tool', $this->audited[0]->tool);
        $this->assertSame(AuditEntry::STATUS_DENIED, $this->audited[0]->status);
    }

    public function testUnknownNamesAreNotAudited(): void
    {
        $protocol = $this->protocol();

        $this->callByName($protocol, 'nope');
        $this->callByName($protocol, str_repeat('x', 500));

        $this->assertSame([], $this->audited);
    }

    public function testAuditFailureDoesNotChangeDeniedResponse(): void
    {
        $protocol = $this->protocol($this->fakeTool('write_tool', 'catalog:write'));
        $expected = $this->callByName($protocol, 'nope');
        $this->auditFails = true;

        $this->assertSame($expected['error'], $this->callByName($protocol, 'write_tool')['error']);
    }

    public function testToolExceptionWritesErrorAuditRow(): void
    {
        $boom = $this->fakeTool('read_tool', 'catalog:read', function (): never {
            throw new \RuntimeException('boom');
        });

        $this->callByName($this->protocol($boom), 'read_tool');

        $this->assertCount(1, $this->audited);
        $this->assertSame('read_tool', $this->audited[0]->tool);
        $this->assertSame(AuditEntry::STATUS_ERROR, $this->audited[0]->status);
    }
}
