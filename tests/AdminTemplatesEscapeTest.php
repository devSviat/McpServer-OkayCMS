<?php

namespace Modules\Sviat\McpServer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Шаблони адмінки не мають автоекранування, тож кожне виведення змінної екранується вручну.
 * Перевірка йде і за джерелом (кожен тег), і за результатом рендеру з ворожими значеннями.
 */
class AdminTemplatesEscapeTest extends TestCase
{
    private const string DIR = __DIR__ . '/../../../../Okay/Modules/Sviat/McpServer/Backend/design/html/';
    private const string HOSTILE = '<script>x</script>';

    private ?string $workDir = null;

    protected function tearDown(): void
    {
        if ($this->workDir !== null) {
            foreach (glob($this->workDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->workDir);
        }
        unset($_SESSION['id']);
    }

    /** @return iterable<string, array{string}> */
    public static function templates(): iterable
    {
        foreach (['tokens.tpl', 'tokens_revoked.tpl', 'mcp_token_list.tpl', 'token_create.tpl', 'settings.tpl', 'token_created.tpl', 'audit.tpl', 'audit_reads.tpl', 'mcp_reads_list.tpl', 'mcp_alert.tpl', 'mcp_toggle_head.tpl'] as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('templates')]
    public function testEveryOutputTagIsEscaped(string $name): void
    {
        $source = (string) file_get_contents(self::DIR . $name);
        preg_match_all('/\{\$[^{}]*\}/', $source, $tags);

        $this->assertNotEmpty($tags[0]);
        foreach ($tags[0] as $tag) {
            if (preg_match('/^\{\$\w+\s*=/', $tag) === 1) {
                continue;
            }
            $this->assertStringContainsString('|escape', $tag, $name . ': ' . $tag);
        }
    }

    #[DataProvider('templates')]
    public function testNoRawScriptOrUnescapedTagsInSource(string $name): void
    {
        $source = (string) file_get_contents(self::DIR . $name);

        $this->assertStringNotContainsString('<script', $source);
        $this->assertDoesNotMatchRegularExpression('/\|\s*(raw|nofilter)\b/', $source);
    }

    public function testTokensPageEscapesHostileValues(): void
    {
        $html = $this->render('tokens.tpl', [
            'tokens' => [(object) [
                'id' => 1, 'name' => self::HOSTILE, 'hint' => self::HOSTILE, 'manager_login' => self::HOSTILE,
                'scopes' => [['code' => self::HOSTILE, 'key' => null], ['code' => 'catalog:read', 'key' => 'catalog_read']], 'expires_at' => self::HOSTILE, 'last_used_at' => self::HOSTILE,
                'last_used_ip' => self::HOSTILE, 'status' => 'active',
            ]],
            'server_enabled' => true,
            'endpoint_url' => self::HOSTILE,
            'message_error' => self::HOSTILE,
        ]);

        $this->assertStringNotContainsString(self::HOSTILE, $html);
        $this->assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $html);
    }

    public function testCreatePageEscapesHostileValues(): void
    {
        $html = $this->render('token_create.tpl', self::createVars([
            'form' => ['name' => self::HOSTILE, 'manager_id' => 1, 'scopes' => [], 'expiry' => 'never', 'ip_allowlist' => self::HOSTILE],
            'scope_options' => [['code' => self::HOSTILE, 'key' => null], ['code' => 'catalog:publish', 'key' => 'catalog_publish']],
            'create_nonce' => self::HOSTILE,
            'may_pick_manager' => true,
            'manager_options' => [(object) ['id' => 1, 'login' => self::HOSTILE]],
            'expiry_options' => ['90', 'never'],
            'message_error' => 'bad_ip',
            'error_detail' => self::HOSTILE,
        ]));

        $this->assertStringNotContainsString(self::HOSTILE, $html);
        $this->assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $html);
        $this->assertMatchesRegularExpression('/<input[^>]*name="password"[^>]*type="password"[^>]*value=""/', $html);
        $this->assertStringContainsString('name="nonce"', $html);
        $this->assertStringContainsString('name="session_id"', $html);
    }

    public function testSettingsPageEscapesHostileValues(): void
    {
        $html = $this->render('settings.tpl', [
            'form' => ['allowed_origins' => self::HOSTILE, 'rate_per_token' => self::HOSTILE, 'rate_failed_per_ip' => self::HOSTILE, 'allow_http' => false],
            'message_error' => 'bad_origin',
            'error_detail' => self::HOSTILE,
        ]);

        $this->assertStringNotContainsString(self::HOSTILE, $html);
        $this->assertStringContainsString('T:sviat_mcp__not_saved', $html);
        $this->assertStringContainsString('<div class="toggle_body_wrap fn_card on" id="mcp_settings_more">', $html, 'помилка в прихованому полі розгортає розділ');
    }

    public function testServerSwitchSitsAboveTheListAndMatchesState(): void
    {
        $off = $this->render('tokens.tpl', ['tokens' => [], 'server_enabled' => false, 'endpoint_url' => '/mcp']);
        $this->assertMatchesRegularExpression('/value="server".*name="enabled" value="1".*T:sviat_mcp__server_turn_on.*T:sviat_mcp__no_tokens/s', $off);

        $on = $this->render('tokens.tpl', ['tokens' => [], 'server_enabled' => true, 'endpoint_url' => '/mcp']);
        $this->assertStringContainsString('T:sviat_mcp__server_turn_off', $on);
        $this->assertStringNotContainsString('name="enabled"', $on, 'без поля сервер вимикається');
    }

    public function testEmptyListStartsWithTurningTheServerOnOnlyWhileItIsOff(): void
    {
        $off = $this->render('tokens.tpl', ['tokens' => [], 'server_enabled' => false, 'endpoint_url' => '/mcp']);
        $this->assertMatchesRegularExpression('/<li>T:sviat_mcp__step_server_on<\/li>.*T:sviat_mcp__step_create.*T:sviat_mcp__step_copy/s', $off);

        $on = $this->render('tokens.tpl', ['tokens' => [], 'server_enabled' => true, 'endpoint_url' => '/mcp']);
        $this->assertStringNotContainsString('step_server_on', $on);
        $this->assertStringContainsString('T:sviat_mcp__step_create', $on);
    }

    public function testCreatedPageOffersACheckForCodexToo(): void
    {
        $html = $this->render('token_created.tpl', ['created_token' => 'okmcp_x', 'command_claude' => 'c', 'command_codex' => 'x', 'server_enabled' => true]);

        $this->assertMatchesRegularExpression('/T:sviat_mcp__check_codex_text.*<code id="mcp_command_check_codex" class="mcp_command">codex mcp list<\/code>/s', $html);
    }

    public function testCreatedPageGivesEachSystemACommandThatOpensTheFileAndALineWithTheToken(): void
    {
        $html = $this->render('token_created.tpl', ['created_token' => 'okmcp_x', 'command_claude' => 'c', 'command_codex' => 'x', 'server_enabled' => true]);

        $this->assertMatchesRegularExpression('/T:sviat_mcp__env_macos_open.*touch ~\/\.zshrc &amp;&amp; open -e ~\/\.zshrc.*T:sviat_mcp__env_macos_paste/s', $html);
        $this->assertMatchesRegularExpression('/T:sviat_mcp__env_linux_open.*>nano ~\/\.zshrc<.*T:sviat_mcp__env_linux_paste/s', $html);
        $this->assertSame(2, substr_count($html, 'data-mcp-format="export OKAY_MCP_TOKEN=\'%s\'"'), 'рядок з токеном і для macOS, і для Linux');
        $this->assertStringContainsString('data-mcp-format="setx OKAY_MCP_TOKEN &quot;%s&quot;"', $html);
    }

    public function testAuditLinksCatalogEntitiesToTheirAdminPages(): void
    {
        $row = static fn(string $type, int $id) => (object) [
            'created_at' => '', 'ip' => '', 'token_id' => 1, 'request_id' => '', 'tool' => 'okay_products_upsert', 'status' => 'ok',
            'entity_type' => $type, 'entity_id' => $id, 'token_name' => 't', 'tool_known' => true, 'entity_known' => true, 'changes_pretty' => '',
        ];
        $html = $this->render('audit.tpl', [
            'items' => [$row('product', 5), $row('category', 6), $row('brand', 7), $row('feature', 8), $row('feature_value', 9)],
            'filter' => ['token_id' => '', 'tool' => '', 'status' => ''], 'statuses' => ['ok'], 'token_options' => [], 'tool_names' => [],
            'total' => 5, 'current_page' => 1, 'pages_count' => 1,
        ]);

        $this->assertStringContainsString('<a href="/admin?x=1&controller=ProductAdmin">#5</a>', $html);
        $this->assertStringContainsString('<a href="/admin?x=1&controller=CategoryAdmin">#6</a>', $html);
        $this->assertStringContainsString('<a href="/admin?x=1&controller=BrandAdmin">#7</a>', $html);
        $this->assertStringContainsString('<a href="/admin?x=1&controller=FeatureAdmin">#8</a>', $html);
        $this->assertStringContainsString(' #9</div>', $html, 'значення властивості не має власної сторінки');
    }

    public function testListLinksToRevokedPageInsteadOfFoldingThem(): void
    {
        $html = $this->render('tokens.tpl', [
            'tokens' => [self::tokenView(1, 'live-one', 'active')], 'revoked_count' => 27,
            'endpoint_url' => '/mcp', 'server_enabled' => true,
        ]);

        $this->assertSame(1, preg_match('/<p class="mcp_revoked_link"><a href="[^"]+">T:sviat_mcp__revoked_list<\/a><\/p>/', $html));
        $this->assertStringNotContainsString('fn_toggle_wrap', $html);
        $this->assertStringContainsString('live-one', $html);

        $none = $this->render('tokens.tpl', ['tokens' => [self::tokenView(1, 'live-one', 'active')], 'revoked_count' => 0, 'endpoint_url' => '/mcp', 'server_enabled' => true]);
        $this->assertStringNotContainsString('mcp_revoked_link', $none);
    }

    public function testRevokedPageShowsRevokeTimeAndCorePaginationWithoutActions(): void
    {
        $gone = self::tokenView(2, 'gone-one', 'revoked');
        $gone->revoked_at = self::HOSTILE;
        $html = $this->render('tokens_revoked.tpl', ['tokens' => [$gone], 'revoked_count' => 21, 'current_page' => 2, 'pages_count' => 2]);

        $this->assertStringContainsString('gone-one', $html);
        $this->assertStringContainsString('T:sviat_mcp__col_revoked', $html);
        $this->assertStringNotContainsString(self::HOSTILE, $html);
        $this->assertStringNotContainsString('name="action" value="revoke"', $html);
        $this->assertStringNotContainsString('T:sviat_mcp__col_status', $html);
        $this->assertStringContainsString('PAGES 2/2', $html);
        $this->assertStringContainsString('T:sviat_mcp__revoked_title (21)', $html);

        $empty = $this->render('tokens_revoked.tpl', ['tokens' => [], 'revoked_count' => 0, 'current_page' => 1, 'pages_count' => 0]);
        $this->assertStringContainsString('T:sviat_mcp__revoked_empty', $empty);
    }

    private static function tokenView(int $id, string $name, string $status): object
    {
        return (object) [
            'id' => $id, 'name' => $name, 'hint' => 'ABCDEFGH', 'manager_login' => 'm', 'scopes' => [],
            'expires_at' => '', 'last_used_at' => '', 'last_used_ip' => '', 'revoked_at' => '', 'status' => $status,
        ];
    }

    public function testAdvancedFieldsOpenOnlyWhenTheyHoldAValueOrAnError(): void
    {
        $closed = $this->render('token_create.tpl', self::createVars());
        $this->assertStringContainsString('<div class="toggle_body_wrap fn_card" id="mcp_create_more">', $closed);
        $this->assertStringContainsString('aria-expanded="false" aria-controls="mcp_create_more"', $closed);

        $open = $this->render('token_create.tpl', self::createVars(['message_error' => 'bad_ip', 'error_detail' => 'x']));
        $this->assertStringContainsString('<div class="toggle_body_wrap fn_card on" id="mcp_create_more">', $open);
        $this->assertStringContainsString('aria-expanded="true" aria-controls="mcp_create_more"', $open);

        $settings = $this->render('settings.tpl', ['form' => ['allowed_origins' => '', 'rate_per_token' => 120, 'rate_failed_per_ip' => 10, 'allow_http' => false]]);
        $this->assertStringContainsString('<div class="toggle_body_wrap fn_card" id="mcp_settings_more">', $settings);
    }

    public function testCheckboxesUseTheSystemCheckboxWithALabelPerInput(): void
    {
        $html = $this->render('token_create.tpl', self::createVars([
            'form' => ['name' => '', 'manager_id' => 1, 'scopes' => ['catalog:write'], 'expiry' => '90', 'ip_allowlist' => ''],
            'scope_options' => [['code' => 'catalog:read', 'key' => 'catalog_read'], ['code' => 'catalog:write', 'key' => 'catalog_write']],
        ]));
        $html .= $this->render('settings.tpl', ['form' => ['allowed_origins' => '', 'rate_per_token' => 120, 'rate_failed_per_ip' => 10, 'allow_http' => true]]);

        preg_match_all('/<input\b[^>]*type="checkbox"[^>]*>/', $html, $inputs);
        $this->assertCount(3, $inputs[0], 'два права й allow_http');
        $ids = [];
        foreach ($inputs[0] as $input) {
            $this->assertStringContainsString('class="hidden_check"', $input);
            $this->assertSame(1, preg_match('/\bid="([^"]+)"/', $input, $id), $input);
            $this->assertStringContainsString('<label class="okay_ckeckbox" for="' . $id[1] . '">', $html);
            $ids[] = $id[1];
        }
        $this->assertSame(['mcp_scope_1', 'mcp_scope_2', 'mcp_allow_http'], $ids);
        $this->assertMatchesRegularExpression('/<input[^>]*id="mcp_scope_2"[^>]*value="catalog:write"[^>]*checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*id="mcp_scope_1"[^>]*checked/', $html);
        $this->assertMatchesRegularExpression('/<input[^>]*id="mcp_allow_http"[^>]*checked/', $html);
    }

    /**
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private static function createVars(array $override = []): array
    {
        return $override + [
            'form' => ['name' => '', 'manager_id' => 1, 'scopes' => [], 'expiry' => '90', 'ip_allowlist' => ''],
            'scope_options' => [], 'may_pick_manager' => false, 'manager_options' => [], 'expiry_options' => ['90'], 'create_nonce' => 'n',
        ];
    }

    public function testOnlyRevokedTokensDoNotClaimNoneWereCreated(): void
    {
        $html = $this->render('tokens.tpl', ['tokens' => [], 'revoked_count' => 1, 'endpoint_url' => '/mcp', 'server_enabled' => true]);

        $this->assertStringContainsString('T:sviat_mcp__no_active_tokens', $html);
        $this->assertStringNotContainsString('T:sviat_mcp__no_tokens<', $html);
    }

    public function testCreatedPageEscapesHostileValuesAndShowsTokenReadonly(): void
    {
        $html = $this->render('token_created.tpl', [
            'created_name' => self::HOSTILE,
            'created_token' => 'okmcp_"><script>x</script>',
            'command_claude' => self::HOSTILE,
            'command_codex' => self::HOSTILE,
            'server_enabled' => false,
        ]);

        $this->assertStringNotContainsString(self::HOSTILE, $html);
        $this->assertMatchesRegularExpression('/<input id="mcp_token_value"[^>]*\breadonly\b/', $html);
        $this->assertStringContainsString('&quot;&gt;&lt;script&gt;', $html);
    }

    public function testAuditPageEscapesHostileValues(): void
    {
        $html = $this->render('audit.tpl', [
            'items' => [(object) [
                'created_at' => self::HOSTILE, 'ip' => self::HOSTILE, 'token_id' => self::HOSTILE, 'request_id' => self::HOSTILE,
                'tool' => self::HOSTILE, 'status' => self::HOSTILE, 'entity_type' => self::HOSTILE, 'entity_id' => self::HOSTILE,
                'token_name' => self::HOSTILE, 'tool_known' => false, 'entity_known' => false,
                'changes_pretty' => '{"description":{"after":"<img src=x onerror=alert(1)>"}}',
            ]],
            'filter' => ['token_id' => self::HOSTILE, 'tool' => self::HOSTILE, 'status' => self::HOSTILE],
            'statuses' => [self::HOSTILE],
            'token_options' => [['id' => self::HOSTILE, 'name' => self::HOSTILE, 'revoked' => true]],
            'tool_names' => [self::HOSTILE],
            'total' => self::HOSTILE, 'current_page' => 1, 'pages_count' => 2,
        ]);

        $this->assertStringNotContainsString(self::HOSTILE, $html);
        $this->assertStringContainsString('PAGES 1/2', $html, 'пагінація ядра, а не власна');
        $this->assertStringNotContainsString('mcp_pager', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
    }

    public function testReadCountersEscapeHostileValues(): void
    {
        $read = (object) [
            'day' => self::HOSTILE, 'token_id' => self::HOSTILE, 'token_name' => self::HOSTILE, 'tool' => self::HOSTILE,
            'tool_known' => false, 'hits' => self::HOSTILE, 'period' => self::HOSTILE,
        ];
        $common = [
            'filter' => ['token_id' => '', 'tool' => '', 'status' => ''], 'statuses' => [], 'token_options' => [], 'tool_names' => [],
        ];

        $page = $this->render('audit.tpl', $common + [
            'items' => [], 'reads' => [$read], 'reads_total' => 11, 'reads_more' => true, 'total' => 0, 'current_page' => 1, 'pages_count' => 0,
        ]);
        $this->assertStringNotContainsString(self::HOSTILE, $page);
        $this->assertStringContainsString('(11)', $page);

        $view = $this->render('audit_reads.tpl', $common + ['reads' => [$read], 'total' => self::HOSTILE, 'current_page' => 1, 'pages_count' => 2]);
        $this->assertStringNotContainsString(self::HOSTILE, $view);
        $this->assertStringContainsString('PAGES 1/2', $view);
    }

    /** @param array<string, mixed> $vars */
    private function render(string $template, array $vars): string
    {
        $this->workDir = sys_get_temp_dir() . '/mcp-tpl-' . bin2hex(random_bytes(4));
        mkdir($this->workDir);
        mkdir($this->workDir . '/c');
        mkdir($this->workDir . '/t');
        file_put_contents($this->workDir . '/t/svg_icon.tpl', '');
        file_put_contents($this->workDir . '/t/pagination.tpl', '<ul class="pagination fn_pagination">PAGES {$current_page|escape}/{$pages_count|escape}</ul>');
        $_SESSION['id'] = 'abc"><script>x</script>';

        // Сток 4.5.3 іде зі Smarty 4 (клас \Smarty), форк зі Smarty 5 (\Smarty\Smarty).
        $smarty = class_exists(\Smarty\Smarty::class) ? new \Smarty\Smarty() : new \Smarty();
        // Design ядра глушить попередження шаблонів; без цього Smarty 4 стоку попереджає про кожну
        // незадану змінну, а PHPUnit рахує їх навіть під маскою error_reporting.
        $smarty->muteUndefinedOrNullWarnings();
        $smarty->setCompileDir($this->workDir . '/c');
        $smarty->setTemplateDir([self::DIR, $this->workDir . '/t']);
        $smarty->registerPlugin('function', 'url', static fn(array $params) => '/admin?x=1' . (isset($params['controller']) ? '&controller=' . $params['controller'] : ''));
        // Design ядра (сток і форк) реєструє sprintf як модифікатор; голий Smarty 5 його не має.
        $smarty->registerPlugin('modifier', 'sprintf', sprintf(...));
        foreach ($vars as $name => $value) {
            $smarty->assign($name, $value);
        }
        $smarty->assign('btr', new class {
            public function __get(string $key): string
            {
                return 'T:' . $key;
            }

            public function getTranslation(string $key): string
            {
                return 'T:' . $key;
            }
        });
        $smarty->assign('message_success', $vars['message_success'] ?? null);

        $html = $smarty->fetch($template);
        foreach (glob($this->workDir . '/c/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->workDir . '/c');
        foreach (glob($this->workDir . '/t/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->workDir . '/t');

        return $html;
    }
}
