<?php

namespace Modules\Sviat\McpServer;

use Okay\Core\BackendPostRedirectGet;
use Okay\Core\Design;
use Okay\Core\Managers;
use Okay\Core\Request;
use Okay\Core\Response;
use Okay\Core\Settings;
use Okay\Entities\ManagersEntity;
use Okay\Modules\Sviat\McpServer\Backend\Controllers\McpTokensAdmin;
use Okay\Modules\Sviat\McpServer\Helpers\McpTokensHelper;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\IssuedToken;
use Okay\Modules\Sviat\McpServer\Mcp\RateLimiter;
use Okay\Modules\Sviat\McpServer\ModuleSettings;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Видача токена з адмінки: усі відмови перевіряються за тим, що issue() не викликався,
 * а не за текстом повідомлення.
 */
#[AllowMockObjectsWithoutExpectations]
class TokensAdminTest extends TestCase
{
    private const string PASSWORD = 'fake-password-1';
    private const array ALL_PERMISSIONS = ['products', 'categories', 'brands', 'orders', 'managers', 'sviat__mcp'];
    private const string PLAINTEXT = 'okmcp_FAKEFAKEFAKE';

    /** @var array<string, mixed> */
    private array $assigned = [];
    /** @var list<string> */
    private array $headers = [];
    private ?string $content = null;
    private ?int $statusCode = null;
    /** @var array<string, mixed> */
    private array $settingsStore = [];
    private bool $sessionOk = true;
    /** Вміст сесійного сховища ключів; null — ключа в сесії немає. */
    private mixed $sessionNonces = ['nonce-1'];
    /** @var list<array{string, int}> */
    private array $hits = [];
    private int $peekResult = 0;
    /** @var list<string> */
    private array $messages = [];

    protected function tearDown(): void
    {
        $_POST = [];
        $_GET = [];
        unset($_SERVER['REQUEST_METHOD'], $_SESSION['sviat__mcp_create_nonces']);
    }

    protected function setUp(): void
    {
        $_SERVER['HTTP_HOST'] = 'shop.example';
        $_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
        $_SERVER['SERVER_PORT'] = '80';
        $this->settingsStore = [];
        $this->sessionOk = true;
        $this->sessionNonces = ['nonce-1'];
        $this->peekResult = 0;
        $this->hits = [];
        $this->assigned = [];
        $this->headers = [];
        $this->content = null;
        $this->statusCode = null;
        $this->messages = [];
    }

    private function manager(int $id, array $permissions): object
    {
        return (object) ['id' => $id, 'login' => 'm' . $id, 'password' => 'hash' . $id, 'permissions' => $permissions];
    }

    /**
     * @param array<string, mixed> $post
     * @param array<int, object> $known менеджери, яких «знає» база
     */
    private function submit(object $actor, array $post, array $known, ?McpTokensHelper $tokens = null, array $tokenRows = []): McpTokensHelper
    {
        $tokens ??= $this->createStub(McpTokensHelper::class);
        $tokens->method('listAll')->willReturn($tokenRows);
        // Та сама вибірка, що й SQL у хелпера (її перевіряє TokensDatabaseTest).
        $select = static function (array $filter) use ($tokenRows): array {
            $rows = array_values(array_filter($tokenRows, static fn(object $r): bool => empty($r->revoked_at) !== $filter['revoked']
                && (!isset($filter['manager_id']) || (int) $r->manager_id === $filter['manager_id'])));
            usort($rows, $filter['revoked']
                ? static fn(object $a, object $b): int => [$b->revoked_at, $b->id] <=> [$a->revoked_at, $a->id]
                : static fn(object $a, object $b): int => $b->id <=> $a->id);

            return $rows;
        };
        $tokens->method('countForAdmin')->willReturnCallback(static fn(array $filter): int => count($select($filter)));
        $tokens->method('findForAdmin')->willReturnCallback(
            static fn(array $filter, int $page, ?int $limit): array => $limit === null
                ? $select($filter)
                : array_slice($select($filter), ($page - 1) * $limit, $limit),
        );

        $_POST = $post;
        unset($_SESSION['sviat__mcp_create_nonces']);
        if ($this->sessionNonces !== null) {
            $_SESSION['sviat__mcp_create_nonces'] = $this->sessionNonces;
        }
        $_SERVER['REQUEST_METHOD'] = $post === [] ? 'GET' : 'POST';
        $sessionOk = &$this->sessionOk;
        $request = new class($sessionOk) extends Request {
            public function __construct(private bool &$sessionOk) {}

            public function checkSession()
            {
                return $this->sessionOk;
            }
        };

        $response = $this->createStub(Response::class);
        $response->method('addHeader')->willReturnCallback(function (string $header) use ($response) {
            $this->headers[] = $header;
            return $response;
        });
        $response->method('setContent')->willReturnCallback(function ($content) use ($response) {
            $this->content = (string) $content;
            return $response;
        });
        $response->method('setStatusCode')->willReturnCallback(function (int $code) use ($response) {
            $this->statusCode = $code;
            return $response;
        });

        $design = $this->createStub(Design::class);
        $design->method('assign')->willReturnCallback(function (string $name, mixed $value) {
            $this->assigned[$name] = $value;
        });
        $design->method('fetch')->willReturnCallback(static fn(string $template) => 'rendered:' . $template);

        $managers = $this->createStub(Managers::class);
        $managers->method('access')->willReturnCallback(
            static fn(string $permission, object $manager) => in_array($permission, (array) $manager->permissions, true)
        );
        $managers->method('getAllPermissions')->willReturn(self::ALL_PERMISSIONS);
        $managers->method('setManagerPermissions')->willReturnCallback(static function (object $manager) {
            if ($manager->permissions === null) {
                $manager->permissions = self::ALL_PERMISSIONS;
            }
        });
        $managers->method('checkPassword')->willReturnCallback(
            static fn(string $password, string $hash) => $password === self::PASSWORD && $hash === 'hash' . substr($hash, 4)
        );

        $redirect = $this->createStub(BackendPostRedirectGet::class);
        $redirect->method('storeMessageSuccess')->willReturnCallback(function (string $m) { $this->messages[] = 'ok:' . $m; });
        $redirect->method('storeMessageError')->willReturnCallback(function (string $m) { $this->messages[] = 'err:' . $m; });

        // Деструктор справжнього класу читає $request, а заглушка конструктор не викликає.
        new \ReflectionProperty(BackendPostRedirectGet::class, 'request')->setValue($redirect, $request);

        $managersEntity = $this->createStub(ManagersEntity::class);
        $managersEntity->method('get')->willReturnCallback(static fn(int $id) => $known[$id] ?? null);
        $managersEntity->method('find')->willReturn(array_values($known));

        $limiter = $this->createStub(RateLimiter::class);
        $limiter->method('peek')->willReturnCallback(fn() => $this->peekResult);
        $limiter->method('hit')->willReturnCallback(function (string $bucket, int $limit) {
            $this->hits[] = [$bucket, $limit];
            return 0;
        });

        $controller = new McpTokensAdmin($actor, 'McpTokensAdmin', 'fetch');
        foreach (['request' => $request, 'response' => $response, 'design' => $design, 'managers' => $managers, 'postRedirectGet' => $redirect] as $property => $value) {
            new \ReflectionProperty($controller, $property)->setValue($controller, $value);
        }

        $controller->fetch($tokens, new ModuleSettings($this->settingsStub()), $managersEntity, $limiter);

        return $tokens;
    }

    private function settingsStub(): Settings
    {
        $settings = $this->createStub(Settings::class);
        $settings->method('get')->willReturnCallback(fn($name) => $this->settingsStore[$name] ?? null);
        $settings->method('set')->willReturnCallback(function ($name, $value) use ($settings) {
            $this->settingsStore[$name] = $value;
            return $settings;
        });

        return $settings;
    }

    private function issuingHelper(bool $expected): McpTokensHelper
    {
        $helper = $this->createMock(McpTokensHelper::class);
        $helper->expects($expected ? self::once() : self::never())->method('issue')
            ->willReturn(new IssuedToken(7, self::PLAINTEXT));

        return $helper;
    }

    /** @return array<string, mixed> */
    private function createPost(array $override = []): array
    {
        return $override + [
            'action' => 'create',
            'name' => 'Claude Code',
            'scopes' => ['catalog:read'],
            'expiry' => '90',
            'ip_allowlist' => '',
            'password' => self::PASSWORD,
            'nonce' => 'nonce-1',
        ];
    }

    public function testWrongPasswordRefuses(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        $this->submit($actor, $this->createPost(['password' => 'wrong']), [1 => $actor], $this->issuingHelper(false));

        $this->assertSame('wrong_password', $this->assigned['message_error']);
        $this->assertSame([['adminpw:1', 5]], $this->hits);
        $this->assertSame('rendered:token_create.tpl', $this->content, 'помилка лишає людину на сторінці форми');
    }

    public function testEmptyPasswordRefuses(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        $this->submit($actor, $this->createPost(['password' => '']), [1 => $actor], $this->issuingHelper(false));

        $this->assertSame('wrong_password', $this->assigned['message_error']);
    }

    public function testPasswordAttemptsAreRateLimited(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        $this->peekResult = 30;
        $this->submit($actor, $this->createPost(), [1 => $actor], $this->issuingHelper(false));

        $this->assertSame('too_many_attempts', $this->assigned['message_error']);
        $this->assertSame([], $this->hits, 'заблокована спроба не повинна продовжувати вікно');
    }

    public function testCorrectPasswordIssuesForSelf(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        $helper = $this->createMock(McpTokensHelper::class);
        $helper->expects(self::once())->method('issue')->with(
            1, 'Claude Code', ['catalog:read'], self::isInstanceOf(\DateTimeImmutable::class), ['203.0.113.9', '10.0.0.0/8'], 1,
        )->willReturn(new IssuedToken(7, self::PLAINTEXT));

        $this->submit($actor, $this->createPost(['ip_allowlist' => "203.0.113.9, 10.0.0.0/8\n"]), [1 => $actor], $helper);

        $this->assertSame('rendered:token_created.tpl', $this->content);
        $this->assertSame([], $this->hits);
    }

    public function testNeverExpiryPassesNull(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        $helper = $this->createMock(McpTokensHelper::class);
        $helper->expects(self::once())->method('issue')
            ->with(1, 'n', ['catalog:read'], null, [], 1)
            ->willReturn(new IssuedToken(7, self::PLAINTEXT));

        $this->submit($actor, $this->createPost(['name' => 'n', 'expiry' => 'never']), [1 => $actor], $helper);

        $this->assertSame('rendered:token_created.tpl', $this->content);
    }

    public function testCreatedPageHasNoStore(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        $this->submit($actor, $this->createPost(), [1 => $actor], $this->issuingHelper(true));

        $this->assertNotEmpty(array_filter($this->headers, static fn(string $h) => str_starts_with($h, 'Cache-Control:') && str_contains($h, 'no-store')));
        $this->assertSame(self::PLAINTEXT, $this->assigned['created_token']);
        $this->assertSame(
            "claude mcp add --transport http --scope user okay http://shop.example/mcp --header 'Authorization: Bearer \${OKAY_MCP_TOKEN}'",
            $this->assigned['command_claude'],
            'змінна в одинарних лапках: розкриває її Claude Code, а не оболонка',
        );
        $this->assertSame(
            'codex mcp add okay --url http://shop.example/mcp --bearer-token-env-var OKAY_MCP_TOKEN',
            $this->assigned['command_codex'],
            'Codex отримує назву змінної, а не сам токен',
        );
        $this->assertStringNotContainsString(self::PLAINTEXT, $this->assigned['command_claude'] . $this->assigned['command_codex']);
    }

    /** Over plain http with allow_http off, /mcp answers 403, so both pages must say so. */
    public function testHttpSiteWithoutAllowHttpWarnsThatTheEndpointRefuses(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        try {
            // [HTTPS, X-Forwarded-Proto, SERVER_PORT, allow_http, warning]; /mcp ignores port 443 alone.
            foreach ([[false, null, 80, null, true], [false, null, 80, 1, false], [true, null, 80, null, false],
                         [false, 'https', 80, null, false], [false, null, 443, null, true]] as [$https, $proto, $port, $allowHttp, $expected]) {
                $_SERVER['HTTPS'] = $https ? 'on' : 'off';
                $_SERVER['SERVER_PORT'] = $port;
                if ($proto === null) {
                    unset($_SERVER['HTTP_X_FORWARDED_PROTO']);
                } else {
                    $_SERVER['HTTP_X_FORWARDED_PROTO'] = $proto;
                }
                $this->settingsStore = ['sviat__mcp__allow_http' => $allowHttp];

                $this->submit($actor, $this->createPost(), [1 => $actor], $this->issuingHelper(true));
                $this->assertSame([true, $expected], [$this->content === 'rendered:token_created.tpl', $this->assigned['http_blocked']]);

                $_GET['view'] = McpTokensAdmin::VIEW_SETTINGS;
                $this->submit($actor, [], [1 => $actor]);
                unset($_GET['view']);
                $this->assertSame(['rendered:settings.tpl', $expected], [$this->content, $this->assigned['http_blocked']]);
            }
        } finally {
            unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO'], $_SERVER['SERVER_PORT']);
        }
    }

    public function testPasswordNeverReachesTemplate(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        $this->submit($actor, $this->createPost(['password' => 'wrong-but-distinct-secret']), [1 => $actor], $this->issuingHelper(false));

        $this->assertStringNotContainsString('wrong-but-distinct-secret', serialize($this->assigned));
    }

    public function testPostWithoutSessionIdRejected(): void
    {
        $this->sessionOk = false;
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        $this->submit($actor, $this->createPost(), [1 => $actor], $this->issuingHelper(false));

        $this->assertSame(403, $this->statusCode);
        $this->assertSame([], $this->hits, 'пароль не повинен навіть перевірятись');
    }

    public function testRevokeAndSettingsAlsoNeedSession(): void
    {
        $this->sessionOk = false;
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        $helper = $this->createMock(McpTokensHelper::class);
        $helper->expects(self::never())->method('revoke');
        $this->submit($actor, ['action' => 'revoke', 'token_id' => 5], [1 => $actor], $helper, [(object) ['id' => 5, 'manager_id' => 1]]);
        $this->submit($actor, ['action' => 'settings', 'rate_per_token' => '5', 'rate_failed_per_ip' => '5'], [1 => $actor]);
        $this->submit($actor, ['action' => 'server', 'enabled' => '1'], [1 => $actor]);

        $this->assertSame([], $this->settingsStore);
    }

    public function testCannotGrantScopeBeyondOwnPermissions(): void
    {
        $actor = $this->manager(1, ['sviat__mcp']);
        $this->submit($actor, $this->createPost(), [1 => $actor], $this->issuingHelper(false));

        $this->assertSame('scope_not_allowed', $this->assigned['message_error']);
    }

    public function testUnknownScopeRefused(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        $this->submit($actor, $this->createPost(['scopes' => ['catalog:read', 'admin:all']]), [1 => $actor], $this->issuingHelper(false));

        $this->assertSame('scope_not_allowed', $this->assigned['message_error']);
    }

    public function testNoScopesRefused(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        $this->submit($actor, $this->createPost(['scopes' => []]), [1 => $actor], $this->issuingHelper(false));

        $this->assertSame('scope_not_allowed', $this->assigned['message_error']);
    }

    public function testOtherManagerNeedsManagersPermission(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        $other = $this->manager(2, ['products']);
        $this->submit($actor, $this->createPost(['manager_id' => 2]), [1 => $actor, 2 => $other], $this->issuingHelper(false));

        $this->assertSame('managers_permission_required', $this->assigned['message_error']);
        $this->assertSame([], $this->hits);
    }

    public function testOtherManagerIssuedWithManagersPermission(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products', 'managers']);
        $other = $this->manager(2, ['products']);
        $helper = $this->createMock(McpTokensHelper::class);
        $helper->expects(self::once())->method('issue')
            ->with(2, 'Claude Code', ['catalog:read'], self::anything(), [], 1)
            ->willReturn(new IssuedToken(7, self::PLAINTEXT));

        $this->submit($actor, $this->createPost(['manager_id' => 2]), [1 => $actor, 2 => $other], $helper);

        $this->assertSame('rendered:token_created.tpl', $this->content);
    }

    public function testScopeCappedByTargetManagerPermissions(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products', 'managers', 'orders']);
        $other = $this->manager(2, ['orders']);
        $this->submit($actor, $this->createPost(['manager_id' => 2]), [1 => $actor, 2 => $other], $this->issuingHelper(false));

        $this->assertSame('scope_not_allowed', $this->assigned['message_error']);
    }

    public function testActorCannotGrantWhatTheyLackToAnotherManager(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'managers']);
        $other = $this->manager(2, ['products']);
        $this->submit($actor, $this->createPost(['manager_id' => 2, 'password' => 'wrong']), [1 => $actor, 2 => $other], $this->issuingHelper(false));

        $this->assertSame('managers_permission_required', $this->assigned['message_error']);
        $this->assertSame([], $this->hits, 'перевірка покриття йде до пароля');
    }

    public function testWrongPasswordForCoveredTargetIsStillRateLimited(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products', 'managers']);
        $other = $this->manager(2, ['products']);
        $this->submit($actor, $this->createPost(['manager_id' => 2, 'password' => 'wrong']), [1 => $actor, 2 => $other], $this->issuingHelper(false));

        $this->assertSame('wrong_password', $this->assigned['message_error']);
        $this->assertSame([['adminpw:1', 5]], $this->hits);
    }

    public function testActorWithoutCategoriesCannotIssueForFullAdmin(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products', 'managers']);
        $admin = $this->manager(2, self::ALL_PERMISSIONS);
        $admin->permissions = null;
        $this->submit($actor, $this->createPost(['manager_id' => 2, 'scopes' => ['catalog:write']]), [1 => $actor, 2 => $admin], $this->issuingHelper(false));

        $this->assertSame('managers_permission_required', $this->assigned['message_error']);
    }

    public function testFullAdminActorMayIssueForFullAdmin(): void
    {
        $actor = $this->manager(1, self::ALL_PERMISSIONS);
        $admin = $this->manager(2, []);
        $admin->permissions = null;
        $this->submit($actor, $this->createPost(['manager_id' => 2]), [1 => $actor, 2 => $admin], $this->issuingHelper(true));

        $this->assertSame('rendered:token_created.tpl', $this->content);
    }

    public function testReusedOrMissingNonceIssuesNothing(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        $this->submit($actor, $this->createPost(['nonce' => 'stale']), [1 => $actor], $this->issuingHelper(false));
        $this->assertSame('form_already_submitted', $this->assigned['message_error']);
        $this->assertSame([], $this->hits);

        $this->sessionNonces = null;
        $this->submit($actor, $this->createPost(), [1 => $actor], $this->issuingHelper(false));
        $this->assertSame('form_already_submitted', $this->assigned['message_error']);
    }

    public function testNonceIsConsumedByTheAttemptAndRenewedOnForm(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        $this->submit($actor, $this->createPost(['password' => 'wrong']), [1 => $actor], $this->issuingHelper(false));

        $this->assertNotContains('nonce-1', $_SESSION['sviat__mcp_create_nonces']);
        $this->assertContains($this->assigned['create_nonce'], $_SESSION['sviat__mcp_create_nonces']);
    }

    public function testSuccessLeavesNoUsableNonce(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        $this->submit($actor, $this->createPost(), [1 => $actor], $this->issuingHelper(true));

        $this->assertSame([], $_SESSION['sviat__mcp_create_nonces']);
    }

    public function testFormFromSecondTabStillWorksAndEachNonceIsSingleUse(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        $this->sessionNonces = ['nonce-1', 'nonce-2'];

        $this->submit($actor, $this->createPost(['nonce' => 'nonce-2']), [1 => $actor], $this->issuingHelper(true));
        $this->assertSame(['nonce-1'], $_SESSION['sviat__mcp_create_nonces']);

        $this->sessionNonces = $_SESSION['sviat__mcp_create_nonces'];
        $this->submit($actor, $this->createPost(['nonce' => 'nonce-2']), [1 => $actor], $this->issuingHelper(false));
        $this->assertSame('form_already_submitted', $this->assigned['message_error']);

        $this->sessionNonces = $_SESSION['sviat__mcp_create_nonces'];
        $this->submit($actor, $this->createPost(['nonce' => 'nonce-1']), [1 => $actor], $this->issuingHelper(true));
    }

    public function testNonceListIsBounded(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        $this->sessionNonces = ['n1', 'n2', 'n3', 'n4', 'n5'];
        $_GET['view'] = McpTokensAdmin::VIEW_CREATE;
        $this->submit($actor, [], [1 => $actor]);

        $this->assertSame(['n2', 'n3', 'n4', 'n5', $this->assigned['create_nonce']], $_SESSION['sviat__mcp_create_nonces']);

        $this->sessionNonces = $_SESSION['sviat__mcp_create_nonces'];
        $this->submit($actor, $this->createPost(['nonce' => 'n1']), [1 => $actor], $this->issuingHelper(false));
        $this->assertSame('form_already_submitted', $this->assigned['message_error']);
    }

    public function testMalformedNonceStorageIsTreatedAsEmpty(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        $this->sessionNonces = 'nonce-1';
        $this->submit($actor, $this->createPost(), [1 => $actor], $this->issuingHelper(false));

        $this->assertSame('form_already_submitted', $this->assigned['message_error']);
    }

    public function testNonStringInputIsRejectedNotCast(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        foreach ([['password' => ['x']], ['name' => ['x']], ['ip_allowlist' => ['1.1.1.1']], ['scopes' => ['catalog:read', ['x']]], ['scopes' => 'catalog:read'], ['expiry' => ['90']]] as $override) {
            $this->assigned = [];
            $this->submit($actor, $this->createPost($override), [1 => $actor], $this->issuingHelper(false));
            $this->assertSame('bad_input', $this->assigned['message_error'], json_encode($override));
        }
    }

    public function testManagerOptionsCarryNoPasswordHashes(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products', 'managers']);
        $_GET['view'] = McpTokensAdmin::VIEW_CREATE;
        $this->submit($actor, [], [1 => $actor]);

        $this->assertSame([['id' => 1, 'login' => 'm1']], array_map(static fn(object $o) => (array) $o, $this->assigned['manager_options']));
    }

    public function testUnknownTargetManagerRefused(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products', 'managers']);
        $this->submit($actor, $this->createPost(['manager_id' => 99, 'password' => 'wrong']), [1 => $actor], $this->issuingHelper(false));

        $this->assertSame('manager_not_found', $this->assigned['message_error']);
        $this->assertSame([], $this->hits, 'відмова за ціллю не повинна витрачати спроб пароля');
        $this->assertNotContains('nonce-1', $_SESSION['sviat__mcp_create_nonces'], 'ключ спалюється й тут');
    }

    public function testMalformedIpEntryRefused(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        $this->submit($actor, $this->createPost(['ip_allowlist' => '10.0.0.0/8, 10.0.0.999']), [1 => $actor], $this->issuingHelper(false));

        $this->assertSame('bad_ip', $this->assigned['message_error']);
        $this->assertSame('10.0.0.999', $this->assigned['error_detail']);
    }

    public function testUnknownExpiryAndBlankNameRefused(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        $this->submit($actor, $this->createPost(['expiry' => '3650']), [1 => $actor], $this->issuingHelper(false));
        $this->assertSame('bad_expiry', $this->assigned['message_error']);

        $this->submit($actor, $this->createPost(['name' => '   ']), [1 => $actor], $this->issuingHelper(false));
        $this->assertSame('bad_name', $this->assigned['message_error']);
    }

    public function testDefaultFormIsCatalogReadFor90Days(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        $_GET['view'] = McpTokensAdmin::VIEW_CREATE;
        $this->submit($actor, [], [1 => $actor]);

        $this->assertSame('rendered:token_create.tpl', $this->content);
        $this->assertSame(['catalog:read'], $this->assigned['form']['scopes']);
        $this->assertSame('90', $this->assigned['form']['expiry']);
        $this->assertSame([], $this->assigned['manager_options'], 'вибір менеджера лише з правом managers');
        $this->assertSame(['7', '30', '90', '365', 'never'], $this->assigned['expiry_options']);
    }

    public function testListShowsStatusesAndHidesOthersTokensWithoutManagersPermission(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        $other = $this->manager(2, ['products']);
        $row = static fn(int $id, int $manager, array $extra = []) => (object) ($extra + [
            'id' => $id, 'name' => 'n' . $id, 'token_hint' => 'ABCDEFGH', 'manager_id' => $manager, 'scopes' => 'catalog:read',
            'expires_at' => null, 'last_used_at' => null, 'last_used_ip' => null, 'revoked_at' => null,
        ]);

        $this->submit($actor, [], [1 => $actor, 2 => $other], null, [
            $row(10, 1),
            $row(11, 1, ['expires_at' => '2000-01-01 00:00:00']),
            $row(12, 1, ['revoked_at' => '2000-01-01 00:00:00']),
            $row(13, 2),
        ]);

        $statuses = array_column(array_map(static fn(object $t) => (array) $t, $this->assigned['tokens']), 'status', 'id');
        $this->assertSame([10 => 'active', 11 => 'expired'], $statuses, 'відкликані — на окремій сторінці');
        $this->assertSame(1, $this->assigned['revoked_count']);
        $this->assertSame('rendered:tokens.tpl', $this->content);
    }

    public function testRevokedPageListsOnlyOwnRevokedTokensWithoutManagersPermission(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        $_GET = ['view' => 'revoked'];
        $this->submit($actor, [], [1 => $actor], null, [
            self::row(10, 1),
            self::row(12, 1, ['revoked_at' => '2026-01-02 10:00:00']),
            self::row(13, 2, ['revoked_at' => '2026-01-03 10:00:00']),
        ]);

        $this->assertSame('rendered:tokens_revoked.tpl', $this->content);
        $this->assertSame([12], array_map(static fn(object $t) => $t->id, $this->assigned['tokens']));
        $this->assertSame(1, $this->assigned['revoked_count']);
        $this->assertSame('02.01.2026 10:00', $this->assigned['tokens'][0]->revoked_at);
    }

    public function testRevokedPageIsNewestFirstAndPagedByCoreVariables(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'managers']);
        $rows = [];
        for ($id = 1; $id <= 45; $id++) {
            $rows[] = self::row($id, $id % 2 + 1, ['revoked_at' => sprintf('2026-01-01 %02d:%02d:00', intdiv($id, 60), $id % 60)]);
        }
        $rows[] = self::row(99, 1);

        $_GET = ['view' => 'revoked', 'page' => '2'];
        $this->submit($actor, [], [1 => $actor], null, $rows);
        $this->assertSame(3, $this->assigned['pages_count']);
        $this->assertSame(2, $this->assigned['current_page']);
        $this->assertSame(range(25, 6), array_map(static fn(object $t) => $t->id, $this->assigned['tokens']));
        $this->assertSame(45, $this->assigned['revoked_count']);

        $_GET = ['view' => 'revoked', 'page' => '9'];
        $this->submit($actor, [], [1 => $actor], null, $rows);
        $this->assertSame(3, $this->assigned['current_page']);
        $this->assertSame(range(5, 1), array_map(static fn(object $t) => $t->id, $this->assigned['tokens']));

        $_GET = ['view' => 'revoked', 'page' => 'all'];
        $this->submit($actor, [], [1 => $actor], null, $rows);
        $this->assertSame(1, $this->assigned['pages_count']);
        $this->assertCount(45, $this->assigned['tokens']);
    }

    /** @param array<string, mixed> $extra */
    private static function row(int $id, int $manager, array $extra = []): object
    {
        return (object) ($extra + [
            'id' => $id, 'name' => 'n' . $id, 'token_hint' => 'ABCDEFGH', 'manager_id' => $manager, 'scopes' => 'catalog:read',
            'expires_at' => null, 'last_used_at' => null, 'last_used_ip' => null, 'revoked_at' => null,
        ]);
    }

    public function testRevokeOnlyOwnTokenWithoutManagersPermission(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        $helper = $this->createMock(McpTokensHelper::class);
        $helper->expects(self::once())->method('revoke')->with(5);
        $this->submit($actor, ['action' => 'revoke', 'token_id' => 5], [1 => $actor], $helper, [(object) ['id' => 5, 'manager_id' => 1]]);
        $this->assertSame(['ok:revoked'], $this->messages);

        $this->messages = [];
        $foreign = $this->createMock(McpTokensHelper::class);
        $foreign->expects(self::never())->method('revoke');
        $this->submit($actor, ['action' => 'revoke', 'token_id' => 6], [1 => $actor], $foreign, [(object) ['id' => 6, 'manager_id' => 2]]);
        $this->assertSame(['err:token_not_found'], $this->messages);
    }

    public function testSettingsSaveNormalisesOrigins(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        $this->submit($actor, [
            'action' => 'settings', 'allow_http' => '',
            'allowed_origins' => "HTTPS://App.Example:443\r\nhttp://localhost:3000\n\nhttps://app.example",
            'allowed_classes' => "block-info\r\n\n  note block-info",
            'rate_per_token' => '60', 'rate_failed_per_ip' => '5',
        ], [1 => $actor]);

        $settings = new ModuleSettings($this->settingsStub());
        $this->assertFalse($settings->enabled(), 'вимикач сервера живе окремо від налаштувань');
        $this->assertSame(['ok:settings_saved'], $this->messages);
        $this->assertSame(['https://app.example', 'http://localhost:3000'], $settings->allowedOrigins());
        $this->assertSame(['block-info', 'note'], $settings->allowedClasses());
        $this->assertSame(60, $settings->ratePerToken());
        $this->assertSame(5, $settings->rateFailedPerIp());
        $this->assertFalse($settings->allowHttp());
    }

    public static function badSettings(): iterable
    {
        yield 'null origin' => [['allowed_origins' => 'null'], 'bad_origin'];
        yield 'wildcard origin' => [['allowed_origins' => '*'], 'bad_origin'];
        yield 'origin with path' => [['allowed_origins' => 'https://a.example/x'], 'bad_origin'];
        yield 'rate zero' => [['rate_per_token' => '0'], 'bad_rate'];
        yield 'rate too high' => [['rate_failed_per_ip' => '10001'], 'bad_rate'];
        yield 'rate text' => [['rate_per_token' => '12abc'], 'bad_rate'];
        yield 'class with quote' => [['allowed_classes' => 'block-info"x'], 'bad_class'];
        yield 'class starting with digit' => [['allowed_classes' => '1col'], 'bad_class'];
        yield 'class with dot' => [['allowed_classes' => '.block-info'], 'bad_class'];
        yield 'too many classes' => [['allowed_classes' => implode("\n", array_map(static fn(int $i) => "c$i", range(1, 21)))], 'too_many_classes'];
        yield 'too many origins' => [['allowed_origins' => implode("\n", array_map(static fn(int $i) => "https://a$i.example", range(1, 21)))], 'too_many_origins'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badSettings')]
    public function testBadSettingsSaveNothing(array $override, string $error): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        $this->submit($actor, $override + [
            'action' => 'settings', 'allowed_origins' => '',
            'rate_per_token' => '60', 'rate_failed_per_ip' => '5',
        ], [1 => $actor]);

        $this->assertSame($error, $this->assigned['message_error']);
        $this->assertSame('rendered:settings.tpl', $this->content);
        $this->assertSame([], $this->settingsStore, 'частково збережені налаштування гірші за відмову');
    }

    public function testServerSwitchTurnsOnAndOffWithoutTouchingOtherSettings(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        $this->submit($actor, ['action' => 'server', 'enabled' => '1'], [1 => $actor]);
        $this->assertTrue(new ModuleSettings($this->settingsStub())->enabled());
        $this->assertSame(['ok:server_on'], $this->messages);

        $this->messages = [];
        $this->submit($actor, ['action' => 'server'], [1 => $actor]);
        $this->assertFalse(new ModuleSettings($this->settingsStub())->enabled());
        $this->assertSame(['ok:server_off'], $this->messages);
        $this->assertSame(['sviat__mcp__enabled'], array_keys($this->settingsStore));
    }

    public function testListPageDoesNotIssueAFormKey(): void
    {
        $actor = $this->manager(1, ['sviat__mcp', 'products']);
        $this->submit($actor, [], [1 => $actor]);

        $this->assertSame('rendered:tokens.tpl', $this->content);
        $this->assertArrayNotHasKey('create_nonce', $this->assigned);
    }
}
