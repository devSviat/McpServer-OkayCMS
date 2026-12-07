<?php

namespace Modules\Sviat\McpServer;

use Okay\Core\EntityFactory;
use Okay\Core\Managers;
use Okay\Entities\ManagersEntity;
use Okay\Modules\Sviat\McpServer\Entities\McpTokensEntity;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\TokenAuthenticator;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\TokenCodec;
use PHPUnit\Framework\TestCase;

class TokenAuthenticatorTest extends TestCase
{
    private const TOKEN = 'okmcp_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const PASSWORD_HASH = 'fake-password-hash';

    private ?object $tokenRow = null;
    private ?object $managerRow = null;
    /** @var list<array<string, mixed>> */
    private array $tokenFilters = [];
    private bool $entityExpandsPermissions = true;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2030-06-01 12:00:00');
        $this->tokenFilters = [];
        $this->entityExpandsPermissions = true;
        $this->tokenRow = (object) [
            'id' => 7,
            'token_hash' => TokenCodec::hash(self::TOKEN),
            'manager_id' => 3,
            'scopes' => 'catalog:read,catalog:write',
            'ip_allowlist' => '',
            'expires_at' => null,
            'revoked_at' => null,
            'manager_password_fingerprint' => TokenCodec::passwordFingerprint(self::PASSWORD_HASH),
        ];
        $this->managerRow = (object) ['id' => 3, 'password' => self::PASSWORD_HASH, 'permissions' => 'products,categories'];
    }

    private function authenticator(): TokenAuthenticator
    {
        $tokens = $this->createStub(McpTokensEntity::class);
        $tokens->method('findOne')->willReturnCallback(function (array $filter) {
            $this->tokenFilters[] = $filter;
            return $this->tokenRow !== null && ($filter['token_hash'] ?? null) === $this->tokenRow->token_hash ? clone $this->tokenRow : null;
        });
        $managers = $this->createStub(ManagersEntity::class);
        $core = new Managers();
        $core->addModulePermission('sviat__mcp', 'Sviat.McpServer');
        $managers->method('get')->willReturnCallback(function ($id) use ($core) {
            if ($this->managerRow === null || (int) $id !== $this->managerRow->id) {
                return null;
            }
            $manager = clone $this->managerRow;
            if ($this->entityExpandsPermissions) {
                $core->setManagerPermissions($manager);
            }

            return $manager;
        });
        $factory = $this->createStub(EntityFactory::class);
        $factory->method('get')->willReturnCallback(fn(string $class) => match ($class) {
            McpTokensEntity::class => $tokens,
            ManagersEntity::class => $managers,
        });

        return new TokenAuthenticator($factory, $core);
    }

    public function testValidTokenYieldsPrincipal(): void
    {
        $principal = $this->authenticator()->authenticate(self::TOKEN, '203.0.113.5', $this->now);

        $this->assertNotNull($principal);
        $this->assertSame(7, $principal->tokenId);
        $this->assertSame(3, $principal->managerId);
        $this->assertSame(['catalog:read', 'catalog:write'], $principal->scopes);
        $this->assertSame(['products', 'categories'], $principal->managerPermissions);
    }

    public function testNoToken(): void
    {
        $this->assertNull($this->authenticator()->authenticate(null, '203.0.113.5', $this->now));
        $this->assertNull($this->authenticator()->authenticate('', '203.0.113.5', $this->now));
        $this->assertSame([], $this->tokenFilters);
    }

    public function testUnknownToken(): void
    {
        $this->assertNull($this->authenticator()->authenticate('okmcp_bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', '203.0.113.5', $this->now));
    }

    public function testLookupIsByHashNeverByPlaintext(): void
    {
        $this->authenticator()->authenticate(self::TOKEN, '203.0.113.5', $this->now);

        $this->assertSame([['token_hash' => TokenCodec::hash(self::TOKEN)]], $this->tokenFilters);
    }

    public function testStoredHashMismatchIsRejected(): void
    {
        $tokens = $this->createStub(McpTokensEntity::class);
        $other = clone $this->tokenRow;
        $other->token_hash = TokenCodec::hash('okmcp_other');
        $tokens->method('findOne')->willReturn($other);
        $factory = $this->createStub(EntityFactory::class);
        $factory->method('get')->willReturn($tokens);

        $auth = new TokenAuthenticator($factory, new Managers());

        $this->assertNull($auth->authenticate(self::TOKEN, '203.0.113.5', $this->now));
    }

    public function testRevokedToken(): void
    {
        $this->tokenRow->revoked_at = '2030-05-01 00:00:00';

        $this->assertNull($this->authenticator()->authenticate(self::TOKEN, '203.0.113.5', $this->now));
    }

    public function testExpiredToken(): void
    {
        $this->tokenRow->expires_at = '2030-05-31 12:00:00';

        $this->assertNull($this->authenticator()->authenticate(self::TOKEN, '203.0.113.5', $this->now));
    }

    public function testExpiryBoundaryIsExpired(): void
    {
        $this->tokenRow->expires_at = '2030-06-01 12:00:00';
        $this->assertNull($this->authenticator()->authenticate(self::TOKEN, '203.0.113.5', $this->now));

        $this->tokenRow->expires_at = '2030-06-01 12:00:01';
        $this->assertNotNull($this->authenticator()->authenticate(self::TOKEN, '203.0.113.5', $this->now));
    }

    public function testDeletedManager(): void
    {
        $this->managerRow = null;

        $this->assertNull($this->authenticator()->authenticate(self::TOKEN, '203.0.113.5', $this->now));
    }

    public function testPasswordChangeInvalidatesToken(): void
    {
        $this->managerRow->password = 'another-password-hash';

        $this->assertNull($this->authenticator()->authenticate(self::TOKEN, '203.0.113.5', $this->now));
    }

    public function testIpOutsideAllowlist(): void
    {
        $this->tokenRow->ip_allowlist = '198.51.100.0/24, 192.0.2.9';

        $this->assertNull($this->authenticator()->authenticate(self::TOKEN, '203.0.113.5', $this->now));
        $this->assertNotNull($this->authenticator()->authenticate(self::TOKEN, '198.51.100.77', $this->now));
        $this->assertNotNull($this->authenticator()->authenticate(self::TOKEN, '192.0.2.9', $this->now));
        $this->assertNull($this->authenticator()->authenticate(self::TOKEN, '192.0.2.10', $this->now));
    }

    public function testIpv6InsideAllowlist(): void
    {
        $this->tokenRow->ip_allowlist = '2001:db8::/32';

        $this->assertNotNull($this->authenticator()->authenticate(self::TOKEN, '2001:db8:1::5', $this->now));
        $this->assertNull($this->authenticator()->authenticate(self::TOKEN, '2001:db9::1', $this->now));
    }

    public function testIpFamiliesNeverCross(): void
    {
        $this->tokenRow->ip_allowlist = '0.0.0.0/0';
        $this->assertNull($this->authenticator()->authenticate(self::TOKEN, '2001:db8::1', $this->now));

        $this->tokenRow->ip_allowlist = '::/0';
        $this->assertNull($this->authenticator()->authenticate(self::TOKEN, '203.0.113.5', $this->now));
    }

    public function testMalformedAllowlistFailsClosed(): void
    {
        foreach (['garbage', '10.0.0.0/33', '10.0.0.0/-1', '10.0.0.0/abc', '::/129', '300.1.1.1'] as $entry) {
            $this->tokenRow->ip_allowlist = $entry;
            $this->assertNull($this->authenticator()->authenticate(self::TOKEN, '10.0.0.1', $this->now), $entry);
        }
    }

    public function testMalformedEntryIsIgnoredNextToValidOne(): void
    {
        $this->tokenRow->ip_allowlist = 'garbage,10.0.0.0/8';

        $this->assertNotNull($this->authenticator()->authenticate(self::TOKEN, '10.1.2.3', $this->now));
        $this->assertNull($this->authenticator()->authenticate(self::TOKEN, '11.1.2.3', $this->now));
    }

    public function testMalformedClientIpIsDeniedUnderAllowlist(): void
    {
        $this->tokenRow->ip_allowlist = '0.0.0.0/0';

        $this->assertNull($this->authenticator()->authenticate(self::TOKEN, 'not-an-ip', $this->now));
    }

    public function testManagerWithoutProductsPermission(): void
    {
        $this->managerRow->permissions = 'orders,users';

        $this->assertNull($this->authenticator()->authenticate(self::TOKEN, '203.0.113.5', $this->now));
    }

    public function testManagerWithEmptyPermissionsIsRejected(): void
    {
        $this->managerRow->permissions = '';

        $this->assertNull($this->authenticator()->authenticate(self::TOKEN, '203.0.113.5', $this->now));
    }

    public function testScopesIntersectManagerPermissions(): void
    {
        $this->tokenRow->scopes = 'catalog:read,bogus:scope,stock:write';
        $this->managerRow->permissions = 'products';

        $principal = $this->authenticator()->authenticate(self::TOKEN, '203.0.113.5', $this->now);

        $this->assertSame(['catalog:read', 'stock:write'], $principal->scopes);
        $this->assertSame(['products'], $principal->managerPermissions);
    }

    public function testTokenWithOnlyUnknownScopesIsRejected(): void
    {
        $this->tokenRow->scopes = 'bogus:scope';

        $this->assertNull($this->authenticator()->authenticate(self::TOKEN, '203.0.113.5', $this->now));
    }

    public function testNullPermissionsManagerStillLimitedByScopes(): void
    {
        $this->managerRow->permissions = null;
        $this->tokenRow->scopes = 'catalog:read,prices:write';

        $principal = $this->authenticator()->authenticate(self::TOKEN, '203.0.113.5', $this->now);

        $this->assertNotNull($principal);
        $this->assertSame(['catalog:read', 'prices:write'], $principal->scopes);
        $this->assertContains('products', $principal->managerPermissions);
        $this->assertContains('sviat__mcp', $principal->managerPermissions);
        $this->assertFalse($principal->allows('catalog:write', ['products']));
        $this->assertFalse($principal->allows('stock:write', ['products']));
        $this->assertTrue($principal->allows('prices:write', ['products']));
    }

    public function testRawPermissionsFromEntityAreExpandedOnce(): void
    {
        $this->entityExpandsPermissions = false;
        $this->managerRow->permissions = null;

        $principal = $this->authenticator()->authenticate(self::TOKEN, '203.0.113.5', $this->now);

        $this->assertNotNull($principal);
        $this->assertContains('products', $principal->managerPermissions);
        $this->assertNotContains('Array', $principal->managerPermissions);
    }

    public function testFailureReasonIsReportedWithoutTokenValue(): void
    {
        $this->tokenRow->revoked_at = '2030-05-01 00:00:00';
        $reason = 'stale';

        $this->assertNull($this->authenticator()->authenticate(self::TOKEN, '203.0.113.5', $this->now, $reason));

        $this->assertIsString($reason);
        $this->assertMatchesRegularExpression('/^[a-z_]+$/', $reason);
        $this->assertStringNotContainsString(TokenCodec::hash(self::TOKEN), $reason);
    }

    public function testScopeConstants(): void
    {
        $this->assertSame(
            ['catalog:read', 'catalog:write', 'prices:write', 'stock:write', 'catalog:publish', 'blog:read', 'blog:write', 'blog:publish'],
            Scope::ALL,
        );
        $this->assertSame(Scope::ALL, array_keys(Scope::REQUIRED_MANAGER_PERMISSION));
        $this->assertSame(['products', 'products', 'products', 'products', 'products', 'blog', 'blog', 'blog'], array_values(Scope::REQUIRED_MANAGER_PERMISSION));
    }
}
