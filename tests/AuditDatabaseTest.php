<?php

namespace Modules\Sviat\McpServer;

use Aura\Sql\ExtendedPdo;
use Okay\Core\Config;
use Okay\Core\EntityFactory;
use Okay\Core\ServiceLocator;
use Okay\Core\Settings;
use Okay\Entities\ManagersEntity;
use Okay\Modules\Sviat\McpServer\Helpers\McpAuditHelper;
use Okay\Modules\Sviat\McpServer\Helpers\McpTokensHelper;
use Okay\Modules\Sviat\McpServer\Mcp\AuditEntry;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Principal;
use PHPUnit\Framework\TestCase;

/** Журнал аудиту на живій MariaDB; рядки живуть у транзакції, що відкочується. */
class AuditDatabaseTest extends TestCase
{
    private ExtendedPdo $pdo;
    private string $prefix;
    private Settings $settings;
    private EntityFactory $entities;
    private McpAuditHelper $audit;
    private bool $inTransaction = false;
    private string $originalTimezone;

    protected function setUp(): void
    {
        $this->originalTimezone = date_default_timezone_get();
        try {
            $locator = ServiceLocator::getInstance();
            $this->pdo = $locator->getService(ExtendedPdo::class);
            $this->prefix = (string) $locator->getService(Config::class)->get('db_prefix');
            $this->pdo->query("SELECT 1 FROM {$this->prefix}sviat__mcp_audit LIMIT 1");
            $this->pdo->query("SELECT 1 FROM {$this->prefix}sviat__mcp_read_counters LIMIT 1");
        } catch (\PDOException $e) {
            $this->markTestSkipped('немає бази або таблиць McpServer: ' . $e->getMessage());
        }
        $this->assertMatchesRegularExpression('/^[a-z0-9_]*$/i', $this->prefix);

        $this->pdo->beginTransaction();
        $this->inTransaction = true;

        $this->settings = $locator->getService(Settings::class);
        $this->entities = $locator->getService(EntityFactory::class);
        $this->audit = new McpAuditHelper($this->entities, $this->settings);
        $this->pdo->perform("DELETE FROM {$this->prefix}sviat__mcp_audit");
        $this->pdo->perform("DELETE FROM {$this->prefix}sviat__mcp_read_counters");
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->originalTimezone);
        if ($this->inTransaction && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        $this->inTransaction = false;
    }

    private function principal(int $tokenId = 7, int $managerId = 3): Principal
    {
        return new Principal($tokenId, $managerId, ['catalog:read'], []);
    }

    private function rows(): array
    {
        return $this->pdo->fetchAll("SELECT * FROM {$this->prefix}sviat__mcp_audit ORDER BY id");
    }

    public function testDiffOnlyChangedKeys(): void
    {
        $diff = $this->audit->diff(
            ['name' => 'A', 'price' => '10', 'stock' => 5, 'gone' => 'x'],
            ['name' => 'B', 'price' => 10, 'stock' => 5, 'added' => 'y'],
        );

        $this->assertSame(['name', 'gone', 'added'], array_keys($diff));
        $this->assertSame(['before' => 'A', 'after' => 'B'], $diff['name']);
        $this->assertSame(['before' => null, 'after' => 'y'], $diff['added']);
    }

    public function testDiffTruncatesLongText(): void
    {
        $long = str_repeat('Привіт', 1000);
        $diff = $this->audit->diff(['d' => 'short'], ['d' => $long]);

        $after = $diff['d']['after'];
        $this->assertLessThanOrEqual(2048, strlen($after));
        $this->assertStringEndsWith('…[truncated]', $after);
        $this->assertTrue(mb_check_encoding($after, 'UTF-8'));
        $this->assertSame('short', $diff['d']['before']);
        $this->assertSame('ok', $this->audit->diff([], ['d' => 'ok'])['d']['after']);
    }

    public function testRecordStoresRowWithUnescapedUnicode(): void
    {
        $changes = $this->audit->diff(['name' => 'Стара'], ['name' => 'Нова']);
        $this->audit->record(
            $this->principal(),
            str_repeat('1', 60),
            'req-0123456789abcdefXYZ',
            new AuditEntry('okay_product_update', AuditEntry::STATUS_OK, 'product', 42, $changes),
        );

        $row = $this->rows()[0];
        $this->assertSame('7', (string) $row['token_id']);
        $this->assertSame('3', (string) $row['manager_id']);
        $this->assertSame(45, strlen($row['ip']));
        $this->assertSame('req-0123456789ab', $row['request_id']);
        $this->assertSame('product', $row['entity_type']);
        $this->assertSame('42', (string) $row['entity_id']);
        $this->assertStringContainsString('Нова', $row['changes']);
        $this->assertSame($changes, json_decode($row['changes'], true));
    }

    public function testRecordWithoutPrincipalAndChanges(): void
    {
        $this->audit->record(null, '203.0.113.9', 'r1', new AuditEntry('okay_x', AuditEntry::STATUS_DENIED));

        $row = $this->rows()[0];
        $this->assertSame('0', (string) $row['token_id']);
        $this->assertNull($row['changes']);
        $this->assertNull($row['entity_type']);
    }

    public function testCreatedAtUsesDefaultTimezone(): void
    {
        date_default_timezone_set('Pacific/Auckland');
        $this->audit->record($this->principal(), '203.0.113.9', 'r1', new AuditEntry('okay_x', AuditEntry::STATUS_OK));

        $stored = new \DateTimeImmutable($this->rows()[0]['created_at'], new \DateTimeZone('Pacific/Auckland'));
        $this->assertLessThan(5, abs(time() - $stored->getTimestamp()));
    }

    public function testAuditNeverContainsTokenPlaintext(): void
    {
        $managerId = (int) $this->entities->get(ManagersEntity::class)->add([
            'login' => 'mcp-audit-manager',
            'password' => 'plain-test-password',
            'permissions' => null,
        ]);
        $issued = new McpTokensHelper($this->entities)->issue($managerId, 'audit', ['catalog:read'], null, [], $managerId);
        $principal = new Principal($issued->id, $managerId, ['catalog:read'], []);

        $this->audit->record($principal, '203.0.113.9', 'r1', new AuditEntry('okay_x', AuditEntry::STATUS_OK, 'product', 1));

        $this->assertStringNotContainsString($issued->plaintext, json_encode($this->rows(), JSON_THROW_ON_ERROR));
    }

    public function testGcRemovesOldRowsOncePerDay(): void
    {
        $insert = "INSERT INTO {$this->prefix}sviat__mcp_audit "
            . '(created_at, token_id, manager_id, ip, tool, status, request_id) VALUES (:c, 1, 1, \'::1\', \'old\', \'ok\', \'r\')';
        $this->pdo->perform($insert, ['c' => date('Y-m-d H:i:s', strtotime('-181 days'))]);
        $this->pdo->perform($insert, ['c' => date('Y-m-d H:i:s', strtotime('-179 days'))]);

        $this->settings->set('sviat__mcp__audit_gc_at', time() - 3600);
        $this->audit->record($this->principal(), '::1', 'r1', new AuditEntry('okay_x', AuditEntry::STATUS_OK));
        $this->assertCount(3, $this->rows(), 'чистка раніше ніж через добу');

        $this->settings->set('sviat__mcp__audit_gc_at', time() - 86400);
        $this->audit->record($this->principal(), '::1', 'r2', new AuditEntry('okay_x', AuditEntry::STATUS_OK));
        $this->assertCount(3, $this->rows());
        $this->assertSame(0, (int) $this->pdo->fetchValue(
            "SELECT COUNT(*) FROM {$this->prefix}sviat__mcp_audit WHERE created_at < :c",
            ['c' => date('Y-m-d H:i:s', strtotime('-180 days'))],
        ));
    }

    public function testFindFiltersOrdersAndCounts(): void
    {
        foreach ([[1, 'okay_a', 'ok'], [2, 'okay_b', 'error'], [1, 'okay_b', 'denied']] as $i => [$token, $tool, $status]) {
            $this->audit->record($this->principal($token), '::1', "r{$i}", new AuditEntry($tool, $status));
        }

        $all = $this->audit->find([], 1, 2);
        $this->assertSame(3, $all['total']);
        $this->assertCount(2, $all['items']);
        $this->assertSame('r2', $all['items'][0]->request_id);

        $this->assertSame(2, $this->audit->find(['token_id' => 1], 1, 10)['total']);
        $this->assertSame(2, $this->audit->find(['tool' => 'okay_b'], 1, 10)['total']);
        $byStatus = $this->audit->find(['status' => 'error'], 1, 10);
        $this->assertSame(1, $byStatus['total']);
        $this->assertSame('r1', $byStatus['items'][0]->request_id);
        $this->assertCount(1, $this->audit->find([], 2, 2)['items']);
    }

    public function testFindFiltersByManagerAndTokenTogether(): void
    {
        foreach ([[1, 3], [2, 3], [2, 4]] as $i => [$token, $manager]) {
            $this->audit->record($this->principal($token, $manager), '::1', "m{$i}", new AuditEntry('okay_a', 'ok'));
        }

        $this->assertSame(2, $this->audit->find(['manager_id' => 3], 1, 10)['total']);
        $this->assertSame(1, $this->audit->find(['manager_id' => 3, 'token_id' => 2], 1, 10)['total']);
        $this->assertSame(0, $this->audit->find(['manager_id' => 3, 'token_id' => 99], 1, 10)['total'], 'токен чужого менеджера не розширює вибірку');
    }

    public function testGcContinuesNextRequestWhileBacklogRemains(): void
    {
        $audit = new McpAuditHelper($this->entities, $this->settings, 2);
        $insert = "INSERT INTO {$this->prefix}sviat__mcp_audit "
            . '(created_at, token_id, manager_id, ip, tool, status, request_id) VALUES (:c, 1, 1, \'::1\', \'old\', \'ok\', \'r\')';
        $old = date('Y-m-d H:i:s', strtotime('-200 days'));
        for ($i = 0; $i < 50; $i++) {
            $this->pdo->perform($insert, ['c' => $old]);
        }
        $oldCount = fn(): int => (int) $this->pdo->fetchValue(
            "SELECT COUNT(*) FROM {$this->prefix}sviat__mcp_audit WHERE tool = 'old'"
        );

        $this->settings->set('sviat__mcp__audit_gc_at', 0);
        $audit->record($this->principal(), '::1', 'r1', new AuditEntry('okay_x', AuditEntry::STATUS_OK));
        $this->assertSame(10, $oldCount(), '20 пачок по 2 за запис');
        $this->assertLessThan(time() - 86400 + 120, (int) $this->settings->get('sviat__mcp__audit_gc_at'));

        $this->settings->set('sviat__mcp__audit_gc_at', time() - 86400);
        $audit->record($this->principal(), '::1', 'r2', new AuditEntry('okay_x', AuditEntry::STATUS_OK));
        $this->assertSame(0, $oldCount());
        $this->assertGreaterThan(time() - 60, (int) $this->settings->get('sviat__mcp__audit_gc_at'));
    }

    public function testEntryRejectsValuesThatWouldLoseTheRow(): void
    {
        foreach ([
            fn() => new AuditEntry('okay_x', 'bogus'),
            fn() => new AuditEntry(str_repeat('t', 65), AuditEntry::STATUS_OK),
            fn() => new AuditEntry('okay_x', AuditEntry::STATUS_OK, str_repeat('e', 33)),
        ] as $make) {
            try {
                $make();
                $this->fail('очікувався InvalidArgumentException');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testDiffTreatsEqualNumbersAsUnchanged(): void
    {
        $diff = $this->audit->diff(
            ['a' => '10.00', 'b' => '10.50', 'c' => '5', 'd' => '1.5'],
            ['a' => 10, 'b' => 10.5, 'c' => '5.0', 'd' => 1.6],
        );

        $this->assertSame(['d'], array_keys($diff));
    }

    public function testFindClampsLimit(): void
    {
        for ($i = 0; $i < 105; $i++) {
            $this->audit->record($this->principal(), '::1', "r{$i}", new AuditEntry('okay_x', AuditEntry::STATUS_OK));
        }

        $result = $this->audit->find([], 1, 1000);
        $this->assertCount(100, $result['items']);
        $this->assertSame(105, $result['total']);
    }

    private function counters(): array
    {
        return $this->pdo->fetchAll("SELECT * FROM {$this->prefix}sviat__mcp_read_counters ORDER BY id");
    }

    public function testCountReadKeepsOneRowPerTokenToolAndDay(): void
    {
        $this->audit->countRead($this->principal(7, 3), 'okay_a');
        $this->audit->countRead($this->principal(7, 3), 'okay_a');
        $this->audit->countRead($this->principal(7, 3), 'okay_a');
        $this->audit->countRead($this->principal(7, 3), 'okay_b');
        $this->audit->countRead($this->principal(8, 3), 'okay_a');

        $rows = $this->counters();
        $this->assertSame([], $this->rows(), 'успішне читання не пише окремих рядків');
        $this->assertSame(
            [['7', 'okay_a', '3'], ['7', 'okay_b', '1'], ['8', 'okay_a', '1']],
            array_map(static fn(array $r): array => [(string) $r['token_id'], $r['tool'], (string) $r['hits']], $rows),
        );
        $this->assertSame(date('Y-m-d') . ' 00:00:00', $rows[0]['day']);
        $this->assertSame('3', (string) $rows[0]['manager_id']);
        $this->assertLessThanOrEqual($rows[0]['last_at'], $rows[0]['first_at']);
    }

    public function testRepeatedReadsDoNotSpendCounterIds(): void
    {
        $this->audit->countRead($this->principal(7, 3), 'okay_a');
        $this->audit->countRead($this->principal(7, 3), 'okay_a');
        $this->audit->countRead($this->principal(7, 3), 'okay_a');
        $this->audit->countRead($this->principal(7, 3), 'okay_b');

        $ids = array_map(static fn(array $r): int => (int) $r['id'], $this->counters());
        $this->assertSame([$ids[0], $ids[0] + 1], $ids, 'повторне читання оновлює рядок, а не витрачає id');
    }

    public function testCounterIdIsUnsignedBigint(): void
    {
        $column = $this->pdo->fetchOne("SHOW COLUMNS FROM {$this->prefix}sviat__mcp_read_counters LIKE 'id'");
        $this->assertMatchesRegularExpression('/^bigint(\(\d+\))? unsigned$/', $column['Type']);
    }

    public function testFindReadsFiltersByManagerTokenAndTool(): void
    {
        $this->audit->countRead($this->principal(7, 3), 'okay_a');
        $this->audit->countRead($this->principal(7, 3), 'okay_b');
        $this->audit->countRead($this->principal(8, 4), 'okay_a');

        $this->assertSame(3, $this->audit->findReads([], 1, 10)['total']);
        $this->assertSame(2, $this->audit->findReads(['manager_id' => 3], 1, 10)['total']);
        $this->assertSame(0, $this->audit->findReads(['manager_id' => 3, 'token_id' => 8], 1, 10)['total']);
        $this->assertSame(2, $this->audit->findReads(['tool' => 'okay_a'], 1, 10)['total']);
        $this->assertCount(1, $this->audit->findReads([], 2, 2)['items']);
    }

    public function testLongChangesAreCappedAsValidJsonWithUtf8Head(): void
    {
        $changes = [];
        for ($i = 0; $i < 400; $i++) {
            $changes["field_{$i}"] = ['before' => str_repeat('а', 60), 'after' => str_repeat('б', 60)];
        }

        $this->audit->record($this->principal(), '::1', 'r1', new AuditEntry('okay_x', AuditEntry::STATUS_OK, 'product', 1, $changes));

        $stored = (string) $this->rows()[0]['changes'];
        $this->assertLessThanOrEqual(McpAuditHelper::MAX_CHANGES_BYTES, strlen($stored));
        $decoded = json_decode($stored, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['_truncated', 'head'], array_keys($decoded));
        $this->assertTrue($decoded['_truncated']);
        $this->assertTrue(mb_check_encoding($decoded['head'], 'UTF-8'));
        $this->assertStringStartsWith('{"field_0":{"before":"аа', $decoded['head']);
        $this->assertGreaterThan(McpAuditHelper::MAX_CHANGES_BYTES / 4, strlen($decoded['head']), 'голова не порожня');
    }

    public function testShortChangesAreStoredWhole(): void
    {
        $changes = ['name' => ['before' => 'a', 'after' => 'b']];
        $this->audit->record($this->principal(), '::1', 'r1', new AuditEntry('okay_x', AuditEntry::STATUS_OK, 'product', 1, $changes));

        $this->assertSame($changes, json_decode((string) $this->rows()[0]['changes'], true));
    }

    public function testGcKeepsWritesLongerThanRefusalsAndReadCounters(): void
    {
        $insert = "INSERT INTO {$this->prefix}sviat__mcp_audit "
            . '(created_at, token_id, manager_id, ip, tool, status, request_id) VALUES (:c, 1, 1, \'::1\', :t, :s, \'r\')';
        $ago = static fn(int $days): string => date('Y-m-d H:i:s', strtotime("-{$days} days"));
        foreach ([
            ['ok-181', 'ok', 181], ['ok-179', 'ok', 179],
            ['error-91', 'error', 91], ['error-89', 'error', 89],
            ['denied-91', 'denied', 91], ['dry-91', 'dry_run', 91],
        ] as [$tool, $status, $days]) {
            $this->pdo->perform($insert, ['c' => $ago($days), 't' => $tool, 's' => $status]);
        }
        $counter = "INSERT INTO {$this->prefix}sviat__mcp_read_counters "
            . '(day, token_id, manager_id, tool, hits, first_at, last_at) VALUES (:d, 1, 1, :t, 5, :d, :d)';
        $this->pdo->perform($counter, ['d' => date('Y-m-d 00:00:00', strtotime('-91 days')), 't' => 'read-91']);
        $this->pdo->perform($counter, ['d' => date('Y-m-d 00:00:00', strtotime('-89 days')), 't' => 'read-89']);

        $this->settings->set('sviat__mcp__audit_gc_at', 0);
        $this->audit->countRead($this->principal(), 'okay_today');

        $this->assertSame(['ok-179', 'error-89'], array_column($this->rows(), 'tool'));
        $this->assertSame(['read-89', 'okay_today'], array_column($this->counters(), 'tool'));
    }
}
