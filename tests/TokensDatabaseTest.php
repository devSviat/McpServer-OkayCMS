<?php

namespace Modules\Sviat\McpServer;

use Aura\Sql\ExtendedPdo;
use Okay\Core\Config;
use Okay\Core\EntityFactory;
use Okay\Core\Managers;
use Okay\Core\ServiceLocator;
use Okay\Core\Settings;
use Okay\Entities\ManagersEntity;
use Okay\Modules\Sviat\McpServer\Helpers\McpTokensHelper;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\TokenAuthenticator;
use Okay\Modules\Sviat\McpServer\Init\Init;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\TokenCodec;
use Okay\Modules\Sviat\McpServer\ModuleSettings;
use PHPUnit\Framework\TestCase;

/**
 * Видача й перевірка токена на живій MariaDB. Фейковий менеджер й токени живуть
 * у транзакції, що відкочується; без бази чи таблиць модуля тест пропускається.
 */
class TokensDatabaseTest extends TestCase
{
    private ExtendedPdo $pdo;
    private string $prefix;
    private bool $inTransaction = false;
    private McpTokensHelper $helper;
    private TokenAuthenticator $authenticator;
    private int $managerId;
    private string $originalTimezone;

    protected function setUp(): void
    {
        $this->originalTimezone = date_default_timezone_get();
        try {
            $locator = ServiceLocator::getInstance();
            $this->pdo = $locator->getService(ExtendedPdo::class);
            $this->prefix = (string) $locator->getService(Config::class)->get('db_prefix');
            $this->pdo->query("SELECT 1 FROM {$this->prefix}sviat__mcp_tokens LIMIT 1");
        } catch (\PDOException $e) {
            $this->markTestSkipped('немає бази або таблиць McpServer: ' . $e->getMessage());
        }
        $this->assertMatchesRegularExpression('/^[a-z0-9_]*$/i', $this->prefix);

        $this->pdo->beginTransaction();
        $this->inTransaction = true;

        $entities = $locator->getService(EntityFactory::class);
        $this->managerId = (int) $entities->get(ManagersEntity::class)->add([
            'login' => 'mcp-test-manager',
            'password' => 'plain-test-password',
            'permissions' => null,
        ]);
        $this->assertGreaterThan(0, $this->managerId);

        $this->helper = new McpTokensHelper($entities);
        $this->authenticator = new TokenAuthenticator($entities, $locator->getService(Managers::class));
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->originalTimezone);
        if ($this->inTransaction && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        $this->inTransaction = false;
    }

    /** Повторне встановлення після видалення модуля в ядрі: таблиці й налаштування лишились від минулого разу. */
    public function testReinstallRevokesEveryTokenAndSwitchesTheServerOff(): void
    {
        $locator = ServiceLocator::getInstance();
        $settings = new ModuleSettings($locator->getService(Settings::class));
        $wasEnabled = $settings->enabled();
        $active = $this->helper->issue($this->managerId, 'test', ['catalog:read'], null, [], $this->managerId);
        $second = $this->helper->issue($this->managerId, 'test 2', ['catalog:read'], null, [], $this->managerId);
        $this->helper->revoke($second->id);
        $revokedAt = $this->rawRow($second->id)['revoked_at'];
        $settings->setEnabled(true);
        $this->assertNotNull($this->authenticator->authenticate($active->plaintext, '203.0.113.9', new \DateTimeImmutable()));

        try {
            $init = new class (0, 'Sviat', 'McpServer') extends Init {
                public function resetForTest(): void
                {
                    $this->revokeLeftoverAccess();
                }
            };
            $init->resetForTest();

            $this->assertNull($this->authenticator->authenticate($active->plaintext, '203.0.113.9', new \DateTimeImmutable()));
            $this->assertNotNull($this->rawRow($active->id)['revoked_at']);
            $this->assertSame($revokedAt, $this->rawRow($second->id)['revoked_at']);
            $this->assertSame(0, (int) $this->pdo->fetchValue("SELECT COUNT(*) FROM {$this->prefix}sviat__mcp_tokens WHERE revoked_at IS NULL"));
            $this->assertFalse($settings->enabled());
        } finally {
            $settings->setEnabled($wasEnabled);
        }
    }

    public function testFreshInstallWithoutTokensTableOnlySwitchesTheServerOff(): void
    {
        $locator = ServiceLocator::getInstance();
        $settings = new ModuleSettings($locator->getService(Settings::class));
        $wasEnabled = $settings->enabled();
        $active = $this->helper->issue($this->managerId, 'test', ['catalog:read'], null, [], $this->managerId);
        $settings->setEnabled(true);

        try {
            $init = new class (0, 'Sviat', 'McpServer') extends Init {
                public function resetForTest(): void
                {
                    $this->revokeLeftoverAccess();
                }

                public function tableExistsForTest(string $table): bool
                {
                    return $this->tableExists($table);
                }

                protected function tableExists(string $table): bool
                {
                    return $table === '__sviat__mcp_tokens' ? false : parent::tableExists($table);
                }
            };
            $init->resetForTest();

            $this->assertNull($this->rawRow($active->id)['revoked_at']);
            $this->assertFalse($settings->enabled());
            $this->assertTrue($init->tableExistsForTest('__sviat__mcp_audit'));
            $this->assertFalse($init->tableExistsForTest('__sviat__mcp_absent'));
        } finally {
            $settings->setEnabled($wasEnabled);
        }
    }

    private function rawRow(int $id): array
    {
        return $this->pdo->fetchOne("SELECT * FROM {$this->prefix}sviat__mcp_tokens WHERE id = :id", ['id' => $id]);
    }

    public function testIssueStoresOnlyHash(): void
    {
        $issued = $this->helper->issue($this->managerId, 'test', ['catalog:read'], null, [], $this->managerId);

        $row = $this->rawRow($issued->id);
        $this->assertSame(TokenCodec::hash($issued->plaintext), $row['token_hash']);
        $this->assertSame(TokenCodec::hint($issued->plaintext), $row['token_hint']);
        foreach ($row as $column => $value) {
            $this->assertStringNotContainsString($issued->plaintext, (string) $value, $column);
        }
        $this->assertStringNotContainsString($issued->plaintext, print_r($issued, true));
    }

    public function testIssuedTokenAuthenticates(): void
    {
        $issued = $this->helper->issue($this->managerId, 'test', ['catalog:read', 'stock:write'], null, ['127.0.0.0/8'], $this->managerId);
        $now = new \DateTimeImmutable();

        $principal = $this->authenticator->authenticate($issued->plaintext, '127.0.0.1', $now);

        $this->assertNotNull($principal);
        $this->assertSame($issued->id, $principal->tokenId);
        $this->assertSame($this->managerId, $principal->managerId);
        $this->assertSame(['catalog:read', 'stock:write'], $principal->scopes);
        $this->assertNull($this->authenticator->authenticate($issued->plaintext, '10.0.0.1', $now));
    }

    public function testRevokedTokenStopsAuthenticating(): void
    {
        $issued = $this->helper->issue($this->managerId, 'test', ['catalog:read'], null, [], $this->managerId);
        $this->helper->revoke($issued->id);

        $this->assertNull($this->authenticator->authenticate($issued->plaintext, '127.0.0.1', new \DateTimeImmutable()));
    }

    public function testPasswordChangeInvalidatesIssuedToken(): void
    {
        $issued = $this->helper->issue($this->managerId, 'test', ['catalog:read'], null, [], $this->managerId);
        ServiceLocator::getInstance()->getService(EntityFactory::class)->get(ManagersEntity::class)
            ->update($this->managerId, ['password' => 'another-plain-password']);

        $this->assertNull($this->authenticator->authenticate($issued->plaintext, '127.0.0.1', new \DateTimeImmutable()));
    }

    public function testTouchChangesOnlyUsageColumns(): void
    {
        $issued = $this->helper->issue($this->managerId, 'test', ['catalog:read'], null, [], $this->managerId);
        $before = $this->rawRow($issued->id);

        $this->helper->touch($issued->id, '127.0.0.1', new \DateTimeImmutable('2030-01-02 03:04:05'));

        $after = $this->rawRow($issued->id);
        $this->assertSame('2030-01-02 03:04:05', $after['last_used_at']);
        $this->assertSame('127.0.0.1', $after['last_used_ip']);
        unset($before['last_used_at'], $before['last_used_ip'], $after['last_used_at'], $after['last_used_ip']);
        $this->assertSame($before, $after);
    }

    public function testListAllHidesHashes(): void
    {
        $issued = $this->helper->issue($this->managerId, 'listed', ['catalog:read'], null, [], $this->managerId);

        $mine = array_values(array_filter($this->helper->listAll(), static fn(object $r): bool => (int) $r->id === $issued->id));

        $this->assertCount(1, $mine);
        $this->assertObjectNotHasProperty('token_hash', $mine[0]);
        $this->assertObjectNotHasProperty('manager_password_fingerprint', $mine[0]);
        $this->assertSame(TokenCodec::hint($issued->plaintext), $mine[0]->token_hint);
    }

    public function testIssueRejectsUnknownScopeAndMissingManager(): void
    {
        try {
            $this->helper->issue($this->managerId, 'x', ['root:all'], null, [], $this->managerId);
            $this->fail('очікувався виняток для невідомого scope');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->helper->issue(999_999_999, 'x', ['catalog:read'], null, [], $this->managerId);
    }

    public function testUtcExpiryIsHonouredAtExactInstantUnderLocalTimezone(): void
    {
        date_default_timezone_set('Europe/Kyiv');
        $expiry = new \DateTimeImmutable('2030-06-01 12:00:00', new \DateTimeZone('UTC'));
        $issued = $this->helper->issue($this->managerId, 'test', ['catalog:read'], $expiry, [], $this->managerId);

        $this->assertSame('2030-06-01 15:00:00', $this->rawRow($issued->id)['expires_at']);
        $this->assertNotNull($this->authenticator->authenticate($issued->plaintext, '127.0.0.1', $expiry->modify('-1 second')));
        $this->assertNull($this->authenticator->authenticate($issued->plaintext, '127.0.0.1', $expiry));
    }

    public function testRevokeKeepsFirstRevocationTime(): void
    {
        $issued = $this->helper->issue($this->managerId, 'test', ['catalog:read'], null, [], $this->managerId);
        $this->pdo->perform("UPDATE {$this->prefix}sviat__mcp_tokens SET revoked_at = '2020-01-02 03:04:05' WHERE id = :id", ['id' => $issued->id]);

        $this->helper->revoke($issued->id);

        $this->assertSame('2020-01-02 03:04:05', $this->rawRow($issued->id)['revoked_at']);
    }

    public function testAdminPagesSelectRevokedNewestFirstPerManagerInSql(): void
    {
        $this->pdo->perform("DELETE FROM {$this->prefix}sviat__mcp_tokens");
        $ids = [];
        foreach (range(1, 5) as $n) {
            $ids[$n] = $this->helper->issue($this->managerId, 'tok' . $n, ['catalog:read'], null, [], $this->managerId)->id;
        }
        $foreign = $this->helper->issue($this->managerId, 'foreign', ['catalog:read'], null, [], $this->managerId)->id;
        $this->pdo->perform("UPDATE {$this->prefix}sviat__mcp_tokens SET manager_id = manager_id + 1000 WHERE id = :id", ['id' => $foreign]);
        foreach ([2 => '2026-01-03 10:00:00', 3 => '2026-01-01 10:00:00', 4 => '2026-01-02 10:00:00'] as $n => $at) {
            $this->pdo->perform("UPDATE {$this->prefix}sviat__mcp_tokens SET revoked_at = :at WHERE id = :id", ['at' => $at, 'id' => $ids[$n]]);
        }
        $this->pdo->perform("UPDATE {$this->prefix}sviat__mcp_tokens SET revoked_at = '2026-01-05 10:00:00' WHERE id = :id", ['id' => $foreign]);

        $revoked = ['revoked' => true];
        $this->assertSame(4, $this->helper->countForAdmin($revoked));
        $this->assertSame(3, $this->helper->countForAdmin($revoked + ['manager_id' => $this->managerId]));
        $this->assertSame(2, $this->helper->countForAdmin(['revoked' => false, 'manager_id' => $this->managerId]));

        $page = $this->helper->findForAdmin($revoked + ['manager_id' => $this->managerId], 1, 2);
        $this->assertSame([$ids[2], $ids[4]], array_map(static fn(object $t): int => (int) $t->id, $page));
        $this->assertSame([$ids[3]], array_map(static fn(object $t): int => (int) $t->id, $this->helper->findForAdmin($revoked + ['manager_id' => $this->managerId], 2, 2)));
        $this->assertObjectNotHasProperty('token_hash', $page[0]);
        $this->assertObjectNotHasProperty('manager_password_fingerprint', $page[0]);

        $current = $this->helper->findForAdmin(['revoked' => false], 1, null);
        $this->assertEqualsCanonicalizing([$ids[1], $ids[5]], array_map(static fn(object $t): int => (int) $t->id, $current));
    }
}
