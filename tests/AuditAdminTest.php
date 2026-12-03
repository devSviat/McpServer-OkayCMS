<?php

namespace Modules\Sviat\McpServer;

use Okay\Core\Design;
use Okay\Core\Managers;
use Okay\Core\Request;
use Okay\Core\Response;
use Okay\Modules\Sviat\McpServer\Backend\Controllers\McpAuditAdmin;
use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpTokensHelper;
use Okay\Modules\Sviat\McpServer\Mcp\Tools\ToolRegistry;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class AuditAdminTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $assigned = [];

    protected function tearDown(): void
    {
        $_GET = [];
    }

    /**
     * @param array<string, mixed> $query
     * @param array{items: list<object>, total: int} $result
     * @return array{filter: array, page: int, limit: int}
     */
    private function open(array $query, array $result = ['items' => [], 'total' => 0], array $actorPermissions = ['managers'], array $tokens = [], array $reads = ['items' => [], 'total' => 0]): array
    {
        $_GET = $query;
        $this->assigned = [];
        $seen = [];

        $helper = $this->createStub(McpAuditHelper::class);
        $helper->method('find')->willReturnCallback(function (array $filter, int $page, int $limit) use (&$seen, $result) {
            $seen = ['filter' => $filter, 'page' => $page, 'limit' => $limit];
            return $result;
        });
        $helper->method('findReads')->willReturnCallback(function (array $filter, int $page, int $limit) use (&$seen, $reads) {
            $seen['reads'] = ['filter' => $filter, 'page' => $page, 'limit' => $limit];
            return $reads;
        });

        $response = $this->createStub(Response::class);
        $design = $this->createStub(Design::class);
        $design->method('assign')->willReturnCallback(function (string $name, mixed $value) {
            $this->assigned[$name] = $value;
        });

        $managers = $this->createStub(Managers::class);
        $managers->method('access')->willReturnCallback(static fn(string $p, object $m) => in_array($p, $m->permissions, true));

        $controller = new McpAuditAdmin((object) ['id' => 4, 'permissions' => $actorPermissions], 'McpAuditAdmin', 'fetch');
        foreach (['managers' => $managers, 'request' => new \ReflectionClass(Request::class)->newInstanceWithoutConstructor(), 'response' => $response, 'design' => $design] as $property => $value) {
            new \ReflectionProperty($controller, $property)->setValue($controller, $value);
        }
        $tokensHelper = $this->createStub(McpTokensHelper::class);
        $tokensHelper->method('listAll')->willReturn($tokens);
        $controller->fetch($helper, $tokensHelper, new ToolRegistry([]));

        return $seen;
    }

    public function testValidFilterIsForwardedWithPageSize50(): void
    {
        $seen = $this->open(['token_id' => '7', 'tool' => 'okay_prices_update', 'status' => 'denied', 'page' => '3']);

        $this->assertSame(['token_id' => 7, 'tool' => 'okay_prices_update', 'status' => 'denied'], $seen['filter']);
        $this->assertSame(3, $seen['page']);
        $this->assertSame(50, $seen['limit']);
    }

    public function testMalformedFilterValuesAreDropped(): void
    {
        $seen = $this->open(['token_id' => '-5', 'tool' => "x' OR 1=1 --", 'status' => 'bogus', 'page' => '0']);

        $this->assertSame([], $seen['filter']);
        $this->assertSame(1, $seen['page']);
    }

    public function testChangesArePrettyPrintedAndPagesCounted(): void
    {
        $item = (object) ['changes' => '{"price":{"before":"1","after":"2"}}'];
        $this->open(['page' => '2'], ['items' => [$item], 'total' => 120]);

        $this->assertStringContainsString("\n    \"price\"", $this->assigned['items'][0]->changes_pretty);
        $this->assertSame(3, $this->assigned['pages_count']);
        $this->assertSame(2, $this->assigned['current_page']);
    }

    public function testPageBeyondTheLastShowsTheLastOne(): void
    {
        $seen = $this->open(['page' => '9'], ['items' => [], 'total' => 120]);

        $this->assertSame(3, $seen['page']);
        $this->assertSame(3, $this->assigned['current_page']);
        $this->assertSame(3, $this->assigned['pages_count']);
    }

    public function testShowAllFromCorePaginationStaysPagedForLongLog(): void
    {
        $seen = $this->open(['page' => 'all'], ['items' => [], 'total' => 120]);

        $this->assertSame(1, $seen['page']);
        $this->assertSame(50, $seen['limit']);
        $this->assertSame(1, $this->assigned['current_page']);
        $this->assertSame(3, $this->assigned['pages_count']);
        $this->assertFalse($this->assigned['show_all'], 'довгий журнал: «Показати все» ядра сховано, бо не спрацює');
    }

    public function testShowAllFromCorePaginationListsShortLogOnOnePage(): void
    {
        $seen = $this->open(['page' => 'all'], ['items' => [], 'total' => 80]);

        $this->assertSame(1, $seen['page']);
        $this->assertSame(McpAuditHelper::MAX_LIMIT, $seen['limit']);
        $this->assertSame(1, $this->assigned['pages_count']);
        $this->assertTrue($this->assigned['show_all'], 'короткий журнал: «Показати все» ядра працює');
    }

    public function testReadCountersFollowTokenToolAndOwnerButNotStatus(): void
    {
        $row = (object) ['day' => '2026-12-03 00:00:00', 'token_id' => 7, 'tool' => 'okay_shop_info', 'hits' => 12, 'first_at' => '2026-12-03 09:05:00', 'last_at' => '2026-12-03 17:40:00'];
        $seen = $this->open(['token_id' => '7', 'tool' => 'okay_shop_info'], actorPermissions: ['sviat__mcp'], reads: ['items' => [$row], 'total' => 11]);

        $this->assertEquals(['token_id' => 7, 'manager_id' => 4, 'tool' => 'okay_shop_info'], $seen['reads']['filter']);
        $this->assertSame(McpAuditAdmin::READS_PREVIEW, $seen['reads']['limit']);
        $this->assertSame('03.12.2026', $this->assigned['reads'][0]->day);
        $this->assertSame('09:05–17:40', $this->assigned['reads'][0]->period);
        $this->assertSame(12, $this->assigned['reads'][0]->hits);
        $this->assertTrue($this->assigned['reads_more']);

        $seen = $this->open(['status' => 'error'], reads: ['items' => [$row], 'total' => 1]);
        $this->assertArrayNotHasKey('reads', $seen);
        $this->assertSame([], $this->assigned['reads']);
    }

    public function testReadsViewIsPagedWithCorePagination(): void
    {
        $seen = $this->open(['view' => 'reads', 'page' => '2'], reads: ['items' => [], 'total' => 120]);

        $this->assertSame(['page' => 2, 'limit' => 50], array_intersect_key($seen['reads'], ['page' => 1, 'limit' => 1]));
        $this->assertArrayNotHasKey('filter', $seen, 'журнал змін на цьому виді не читається');
        $this->assertSame(3, $this->assigned['pages_count']);
    }

    public function testNoRecordsMeansNoPagination(): void
    {
        $this->open([]);

        $this->assertSame(0, $this->assigned['pages_count']);
        $this->assertSame(1, $this->assigned['current_page']);
    }

    public function testTruncatedChangesShowTheirHeadWithMarker(): void
    {
        $stored = json_encode(['_truncated' => true, 'head' => '{"name":{"before":"Чайник'], JSON_UNESCAPED_UNICODE);
        $this->open([], ['items' => [(object) ['changes' => $stored]], 'total' => 1]);

        $this->assertSame('{"name":{"before":"Чайник' . "\n" . McpAuditHelper::TRUNCATION_MARKER, $this->assigned['items'][0]->changes_pretty);
    }

    public function testMalformedChangesJsonIsShownRaw(): void
    {
        $this->open([], ['items' => [(object) ['changes' => '{not json']], 'total' => 1]);

        $this->assertSame('{not json', $this->assigned['items'][0]->changes_pretty);
    }

    public function testCreatedAtUsesTheTokensListFormat(): void
    {
        $this->open([], ['items' => [(object) ['created_at' => '2026-12-03 14:05:09', 'changes' => null]], 'total' => 1]);

        $this->assertSame('03.12.2026 14:05', $this->assigned['items'][0]->created_at);
    }

    public function testPageIsClampedToUpperBound(): void
    {
        $seen = $this->open(['page' => '999999999']);

        $this->assertSame(100000, $seen['page']);
    }

    public function testWithoutManagersPermissionOnlyOwnActivityIsShown(): void
    {
        $seen = $this->open(['token_id' => '9', 'manager_id' => '1'], actorPermissions: ['sviat__mcp']);

        $this->assertSame(4, $seen['filter']['manager_id']);
        $this->assertSame(9, $seen['filter']['token_id']);
    }

    public function testManagersPermissionSeesEveryone(): void
    {
        $seen = $this->open(['token_id' => '9']);

        $this->assertArrayNotHasKey('manager_id', $seen['filter']);
    }

    public function testTokenNamesReplaceIdsAndOptionsFollowVisibility(): void
    {
        $tokens = [
            (object) ['id' => 7, 'name' => 'own', 'manager_id' => 4, 'revoked_at' => null],
            (object) ['id' => 8, 'name' => 'foreign', 'manager_id' => 9, 'revoked_at' => '2026-01-01 00:00:00'],
        ];
        $item = (object) ['token_id' => 7, 'tool' => 'okay_shop_info', 'entity_type' => 'product', 'changes' => null];

        $this->open([], ['items' => [$item], 'total' => 1], ['sviat__mcp'], $tokens);
        $this->assertSame('own', $this->assigned['items'][0]->token_name);
        $this->assertTrue($this->assigned['items'][0]->entity_known);
        $this->assertFalse($this->assigned['items'][0]->tool_known, 'порожній реєстр не знає інструмента');
        $this->assertSame([['id' => 7, 'name' => 'own', 'revoked' => false]], $this->assigned['token_options']);

        $this->open([], ['items' => [], 'total' => 0], ['managers'], $tokens);
        $this->assertCount(2, $this->assigned['token_options']);
    }
}
