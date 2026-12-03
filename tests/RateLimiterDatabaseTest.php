<?php

namespace Modules\Sviat\McpServer;

use Aura\Sql\ExtendedPdo;
use Okay\Core\Config;
use Okay\Core\Database;
use Okay\Core\QueryFactory;
use Okay\Core\ServiceLocator;
use Okay\Core\Settings;
use Okay\Modules\Sviat\McpServer\Mcp\RateLimiter;
use PHPUnit\Framework\TestCase;

/** Лічильник на живій MariaDB; рядки живуть у транзакції, що відкочується. */
class RateLimiterDatabaseTest extends TestCase
{
    private const int NOW = 1_800_000_030;

    private ExtendedPdo $pdo;
    private string $prefix;
    private Settings $settings;
    private RateLimiter $limiter;
    private bool $inTransaction = false;

    protected function setUp(): void
    {
        try {
            $locator = ServiceLocator::getInstance();
            $this->pdo = $locator->getService(ExtendedPdo::class);
            $this->prefix = (string) $locator->getService(Config::class)->get('db_prefix');
            $this->pdo->query("SELECT 1 FROM {$this->prefix}sviat__mcp_rate LIMIT 1");
        } catch (\PDOException $e) {
            $this->markTestSkipped('немає бази або таблиць McpServer: ' . $e->getMessage());
        }
        $this->assertMatchesRegularExpression('/^[a-z0-9_]*$/i', $this->prefix);

        $this->pdo->beginTransaction();
        $this->inTransaction = true;

        $this->settings = $locator->getService(Settings::class);
        $this->limiter = new RateLimiter(
            $locator->getService(QueryFactory::class),
            $locator->getService(Database::class),
            $this->settings,
        );
    }

    protected function tearDown(): void
    {
        if ($this->inTransaction && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        $this->inTransaction = false;
    }

    private function bucketRows(string $bucket): array
    {
        return $this->pdo->fetchAll(
            "SELECT window_start, hits FROM {$this->prefix}sviat__mcp_rate WHERE bucket = :b ORDER BY window_start",
            ['b' => $bucket],
        );
    }

    public function testLimitAllowsExactlyLimitHits(): void
    {
        for ($i = 1; $i <= 120; $i++) {
            $this->assertSame(0, $this->limiter->hit('t:900001', 120, self::NOW), "запит {$i}");
        }

        $retry = $this->limiter->hit('t:900001', 120, self::NOW);
        $this->assertGreaterThan(0, $retry);
        $this->assertSame(30, $retry);
        $this->assertSame(121, (int) $this->bucketRows('t:900001')[0]['hits']);
    }

    public function testWindowResets(): void
    {
        $this->limiter->hit('t:900002', 1, self::NOW);
        $this->assertGreaterThan(0, $this->limiter->hit('t:900002', 1, self::NOW));

        $this->assertSame(0, $this->limiter->hit('t:900002', 1, self::NOW + 60));
    }

    public function testBucketsAreIndependent(): void
    {
        $this->limiter->hit('t:900003', 1, self::NOW);
        $this->assertGreaterThan(0, $this->limiter->hit('t:900003', 1, self::NOW));

        $this->assertSame(0, $this->limiter->hit('t:900004', 1, self::NOW));
        $this->assertSame(0, $this->limiter->hit('ipfail:2001:db8::1', 1, self::NOW));
    }

    public function testPeekDoesNotCountAndBlocksOnlyWhenBudgetIsSpent(): void
    {
        $this->assertSame(0, $this->limiter->peek('ipfail:900007', 2, self::NOW));
        $this->assertSame([], $this->bucketRows('ipfail:900007'));

        $this->limiter->hit('ipfail:900007', 2, self::NOW);
        $this->assertSame(0, $this->limiter->peek('ipfail:900007', 2, self::NOW));

        $this->limiter->hit('ipfail:900007', 2, self::NOW);
        $this->assertSame(30, $this->limiter->peek('ipfail:900007', 2, self::NOW));
        $this->assertSame(2, (int) $this->bucketRows('ipfail:900007')[0]['hits']);

        $this->assertSame(0, $this->limiter->peek('ipfail:900007', 2, self::NOW + 60));
    }

    public function testTooLongBucketIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->limiter->hit(str_repeat('a', 101), 1, self::NOW);
    }

    public function testGcRemovesOldWindowsAtMostOncePerMinute(): void
    {
        $insert = "INSERT INTO {$this->prefix}sviat__mcp_rate (bucket, window_start, hits) VALUES (:b, :w, 1)";
        $this->pdo->perform($insert, ['b' => 't:900005', 'w' => self::NOW - 700]);
        $this->pdo->perform($insert, ['b' => 't:900005', 'w' => self::NOW - 100]);

        $this->settings->set('sviat__mcp__rate_gc_at', self::NOW - 30);
        $this->limiter->hit('t:900006', 10, self::NOW);
        $this->assertCount(2, $this->bucketRows('t:900005'), 'чистка раніше ніж через 60 с');

        $this->settings->set('sviat__mcp__rate_gc_at', self::NOW - 60);
        $this->limiter->hit('t:900006', 10, self::NOW);
        $rows = $this->bucketRows('t:900005');
        $this->assertCount(1, $rows);
        $this->assertSame(self::NOW - 100, (int) $rows[0]['window_start']);
        $this->assertSame((string) self::NOW, (string) $this->settings->get('sviat__mcp__rate_gc_at'));
    }
}
