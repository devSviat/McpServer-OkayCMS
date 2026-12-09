<?php

namespace Okay\Modules\Sviat\McpServer\Backend\Controllers;

use Okay\Admin\Controllers\IndexAdmin;
use Okay\Core\Request;
use Okay\Entities\ManagersEntity;
use Okay\Modules\Sviat\McpServer\Backend\AdminDate;
use Okay\Modules\Sviat\McpServer\Helpers\McpTokensHelper;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\IpAllowlist;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\IssuedToken;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope;
use Okay\Modules\Sviat\McpServer\Mcp\Http\IncomingRequest;
use Okay\Modules\Sviat\McpServer\Mcp\Http\OriginNormalizer;
use Okay\Modules\Sviat\McpServer\Mcp\RateLimiter;
use Okay\Modules\Sviat\McpServer\ModuleSettings;

class McpTokensAdmin extends IndexAdmin
{
    public const string EXPIRY_NEVER = 'never';
    public const string DEFAULT_EXPIRY = '90';
    public const array EXPIRY_DAYS = ['7' => 7, '30' => 30, '90' => 90, '365' => 365];
    public const int PASSWORD_ATTEMPTS_PER_MINUTE = 5;
    public const int MAX_NAME_LENGTH = 100;
    public const int MAX_IP_ENTRIES = 20;
    public const int MAX_ORIGINS = 20;
    public const int MAX_CLASSES = 20;
    public const int MIN_RATE_LIMIT = 1;
    public const int MAX_RATE_LIMIT = 10000;
    public const string VIEW_CREATE = 'create';
    public const string VIEW_SETTINGS = 'settings';
    public const string VIEW_REVOKED = 'revoked';
    public const int REVOKED_PAGE_SIZE = 20;
    private const string LIST_TEMPLATE = 'tokens.tpl';
    private const string CREATE_TEMPLATE = 'token_create.tpl';
    private const string SETTINGS_TEMPLATE = 'settings.tpl';
    private const string CREATED_TEMPLATE = 'token_created.tpl';
    private const string REVOKED_TEMPLATE = 'tokens_revoked.tpl';
    private const string NONCE_SESSION_KEY = 'sviat__mcp_create_nonces';
    /** Кілька ключів, щоб форма, відкрита в другій вкладці, теж спрацювала; кожен одноразовий. */
    private const int MAX_NONCES = 5;
    private const array STATUS_ORDER = ['active' => 0, 'expired' => 1, 'revoked' => 2];

    private bool $badInput = false;

    public function fetch(
        McpTokensHelper $tokensHelper,
        ModuleSettings $moduleSettings,
        ManagersEntity $managersEntity,
        RateLimiter $rateLimiter,
    ): void {
        $form = $this->defaultForm($moduleSettings);
        $action = $this->request->method('post') ? (string) $this->request->post('action') : '';
        $view = (string) $this->request->get('view', 'string');

        if ($action !== '') {
            // На стоку цей запит виконується до перевірки сесії в index.php, тож без власної
            // перевірки видача токена була б доступна міжсайтовим запитом.
            if (!$this->request->checkSession()) {
                $this->response->setStatusCode(403);
                $this->response->setContent('Session expired', RESPONSE_TEXT);
                return;
            }

            switch ($action) {
                case 'create':
                    $form = $this->readCreateForm($form);
                    $issued = $this->create($form, $tokensHelper, $managersEntity, $rateLimiter);
                    if ($issued !== null) {
                        $this->renderCreated($issued, (string) $form['name'], $moduleSettings);
                        return;
                    }
                    $view = self::VIEW_CREATE;
                    break;
                case 'revoke':
                    $this->revoke($tokensHelper);
                    return;
                case 'server':
                    $this->switchServer($moduleSettings);
                    return;
                case 'settings':
                    $form = $this->readSettingsForm($form);
                    if ($this->saveSettings($form, $moduleSettings)) {
                        return;
                    }
                    $view = self::VIEW_SETTINGS;
                    break;
            }
        }

        match ($view) {
            self::VIEW_CREATE => $this->renderCreate($form, $managersEntity),
            self::VIEW_SETTINGS => $this->renderSettings($form, $moduleSettings),
            self::VIEW_REVOKED => $this->renderRevoked($tokensHelper, $managersEntity),
            default => $this->renderList($tokensHelper, $managersEntity, $moduleSettings),
        };
    }

    /** @return array<string, mixed> */
    private function defaultForm(ModuleSettings $moduleSettings): array
    {
        return [
            'name' => '',
            'manager_id' => (int) $this->manager->id,
            'scopes' => [Scope::CATALOG_READ],
            'expiry' => self::DEFAULT_EXPIRY,
            'ip_allowlist' => '',
            'allowed_origins' => implode("\n", $moduleSettings->allowedOrigins()),
            'allowed_classes' => implode("\n", $moduleSettings->allowedClasses()),
            'rate_per_token' => $moduleSettings->ratePerToken(),
            'rate_failed_per_ip' => $moduleSettings->rateFailedPerIp(),
            'allow_http' => $moduleSettings->allowHttp(),
        ];
    }

    /**
     * @param array<string, mixed> $form
     * @return array<string, mixed>
     */
    private function readCreateForm(array $form): array
    {
        $scopes = $this->request->post('scopes');
        $form['name'] = trim($this->textInput('name'));
        $form['manager_id'] = (int) $this->request->post('manager_id', 'integer') ?: (int) $this->manager->id;
        $form['scopes'] = [];
        foreach (is_array($scopes) ? $scopes : [] as $scope) {
            if (is_string($scope)) {
                $form['scopes'][] = $scope;
            } else {
                $this->badInput = true;
            }
        }
        if ($scopes !== null && !is_array($scopes)) {
            $this->badInput = true;
        }
        $form['expiry'] = $this->textInput('expiry');
        $form['ip_allowlist'] = $this->textInput('ip_allowlist');

        return $form;
    }

    /** Масив чи інший не-рядок у текстовому полі — помилка, а не мовчазне «Array». */
    private function textInput(string $name): string
    {
        $value = $this->request->post($name);
        if ($value === null) {
            return '';
        }
        if (!is_string($value)) {
            $this->badInput = true;
            return '';
        }

        return $value;
    }

    /** Наданий ключ вилучається зі списку за будь-якого результату спроби. */
    private function consumeNonce(): bool
    {
        $valid = $this->validNonces();
        $given = $this->request->post('nonce');
        $found = false;
        if (is_string($given) && $given !== '') {
            foreach ($valid as $index => $nonce) {
                if (hash_equals($nonce, $given)) {
                    unset($valid[$index]);
                    $found = true;
                    break;
                }
            }
        }
        $_SESSION[self::NONCE_SESSION_KEY] = array_values($valid);

        return $found;
    }

    private function newNonce(): string
    {
        $nonce = bin2hex(random_bytes(16));
        $_SESSION[self::NONCE_SESSION_KEY] = array_slice([...$this->validNonces(), $nonce], -self::MAX_NONCES);

        return $nonce;
    }

    /** @return list<string> */
    private function validNonces(): array
    {
        $stored = $_SESSION[self::NONCE_SESSION_KEY] ?? [];

        return is_array($stored) ? array_values(array_filter($stored, static fn(mixed $n) => is_string($n) && $n !== '')) : [];
    }

    /**
     * Порядок свідомий: одноразовий ключ, далі право на цільового менеджера (він існує, і видавець
     * покриває всі його права), потім пароль (із лічильником спроб), і лише після цього значення
     * форми. Відмова за правами не витрачає спроб пароля.
     *
     * @param array<string, mixed> $form
     */
    private function create(
        array $form,
        McpTokensHelper $tokensHelper,
        ManagersEntity $managersEntity,
        RateLimiter $rateLimiter,
    ): ?IssuedToken {
        $actorId = (int) $this->manager->id;
        $targetId = (int) $form['manager_id'];

        // Одноразовий ключ спалюється при будь-якій спробі: повторне надсилання форми
        // (оновлення сторінки з токеном) не повинно мовчки видати другий токен.
        if (!$this->consumeNonce()) {
            return $this->fail('form_already_submitted');
        }
        if ($this->badInput) {
            return $this->fail('bad_input');
        }

        if ($targetId !== $actorId && !$this->managers->access('managers', $this->manager)) {
            return $this->fail('managers_permission_required');
        }

        $target = $targetId === $actorId ? $this->manager : $managersEntity->get($targetId);
        if (!is_object($target)) {
            return $this->fail('manager_not_found');
        }

        if ($targetId !== $actorId && !$this->actorCovers($target)) {
            return $this->fail('managers_permission_required');
        }

        if (!$this->passwordConfirmed($managersEntity, $rateLimiter, $actorId)) {
            return null;
        }

        if ((string) $form['name'] === '' || mb_strlen((string) $form['name']) > self::MAX_NAME_LENGTH) {
            return $this->fail('bad_name');
        }

        $allowed = $this->allowedScopes($target);
        $scopes = array_values(array_unique($form['scopes']));
        if ($scopes === [] || array_diff($scopes, $allowed) !== []) {
            return $this->fail('scope_not_allowed');
        }

        $expiresAt = $this->expiryFrom((string) $form['expiry']);
        if ($expiresAt === false) {
            return $this->fail('bad_expiry');
        }

        $entries = preg_split('/[\s,]+/', (string) $form['ip_allowlist'], -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($entries) > self::MAX_IP_ENTRIES) {
            return $this->fail('too_many_ips');
        }
        foreach ($entries as $entry) {
            if (!IpAllowlist::isValidEntry($entry)) {
                $this->design->assign('error_detail', $entry);
                return $this->fail('bad_ip');
            }
        }

        return $tokensHelper->issue($targetId, (string) $form['name'], $scopes, $expiresAt, $entries, $actorId);
    }

    private function fail(string $code): null
    {
        $this->design->assign('message_error', $code);

        return null;
    }

    /**
     * Пароль перевіряється тим самим Managers::checkPassword, що й вхід. Лічильник рахує лише
     * помилки: викрадена сесія не повинна давати безкоштовного підбору пароля.
     */
    private function passwordConfirmed(ManagersEntity $managersEntity, RateLimiter $rateLimiter, int $actorId): bool
    {
        $bucket = 'adminpw:' . $actorId;
        if ($rateLimiter->peek($bucket, self::PASSWORD_ATTEMPTS_PER_MINUTE, time()) > 0) {
            $this->fail('too_many_attempts');
            return false;
        }

        $password = $this->request->post('password');
        if (!is_string($password)) {
            $this->fail('bad_input');
            return false;
        }
        $stored = $managersEntity->get($actorId);
        if ($password !== '' && is_object($stored) && $this->managers->checkPassword($password, (string) $stored->password)) {
            return true;
        }

        $rateLimiter->hit($bucket, self::PASSWORD_ATTEMPTS_PER_MINUTE, time());
        $this->fail('wrong_password');

        return false;
    }

    /**
     * Токен діє з правами цільового менеджера, тож видавець має покривати їх усі: інакше
     * через токен він отримав би права, яких сам не має (NULL у базі означає повний доступ).
     * Береться лише те, що існує зараз, як і в ManagerProfilePolicy::canManage() форку.
     */
    private function actorCovers(object $target): bool
    {
        foreach ([$target, $this->manager] as $manager) {
            if (!is_array($manager->permissions)) {
                $this->managers->setManagerPermissions($manager);
            }
        }
        if (!is_array($target->permissions) || !is_array($this->manager->permissions)) {
            return false;
        }

        $live = array_intersect($target->permissions, $this->managers->getAllPermissions());

        return array_diff($live, $this->manager->permissions) === [];
    }

    /** @return list<string> */
    private function allowedScopes(object $target): array
    {
        if (!is_array($target->permissions)) {
            $this->managers->setManagerPermissions($target);
        }
        if (!$this->managers->access('products', $target)) {
            return [];
        }

        $allowed = [];
        foreach (Scope::REQUIRED_MANAGER_PERMISSION as $scope => $permission) {
            if ($this->managers->access($permission, $target)) {
                $allowed[] = $scope;
            }
        }

        return $allowed;
    }

    /** @return \DateTimeImmutable|null|false false — невідомий варіант строку */
    private function expiryFrom(string $choice): \DateTimeImmutable|null|false
    {
        if ($choice === self::EXPIRY_NEVER) {
            return null;
        }
        if (!isset(self::EXPIRY_DAYS[$choice])) {
            return false;
        }

        return new \DateTimeImmutable('+' . self::EXPIRY_DAYS[$choice] . ' days');
    }

    /** The agent gets the address this page was opened on; /mcp refuses it the same way when it is not https. */
    private static function httpBlocked(ModuleSettings $moduleSettings): bool
    {
        return !IncomingRequest::isHttps($_SERVER) && !$moduleSettings->allowHttp();
    }

    private function renderCreated(IssuedToken $issued, string $name, ModuleSettings $moduleSettings): void
    {
        $url = Request::getRootUrl() . '/mcp';
        $this->design->assign('server_enabled', $moduleSettings->enabled());
        $this->design->assign('created_name', $name);
        $this->design->assign('created_token', $issued->plaintext);
        $this->design->assign('created_url', $url);
        $this->design->assign('http_blocked', self::httpBlocked($moduleSettings));
        // Одинарні лапки: оболонка не підставляє змінну, і в конфіг Claude Code потрапляє ${OKAY_MCP_TOKEN},
        // яку він розкриває сам під час запуску. Подвійні лапки поклали б туди сам токен.
        $this->design->assign('command_claude', 'claude mcp add --transport http --scope user okay ' . $url . " --header 'Authorization: Bearer \${OKAY_MCP_TOKEN}'");
        $this->design->assign('command_codex', 'codex mcp add okay --url ' . $url . ' --bearer-token-env-var OKAY_MCP_TOKEN');

        $this->response->addHeader('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        $this->response->addHeader('Pragma: no-cache');
        $this->response->setContent($this->design->fetch(self::CREATED_TEMPLATE));
    }

    private function revoke(McpTokensHelper $tokensHelper): void
    {
        $id = (int) $this->request->post('token_id', 'integer');
        $visible = array_filter($tokensHelper->listAll(), fn(object $token) => $this->mayManage($token));
        $ids = array_map(static fn(object $token) => (int) $token->id, $visible);

        if (in_array($id, $ids, true)) {
            $tokensHelper->revoke($id);
            $this->postRedirectGet->storeMessageSuccess('revoked');
        } else {
            $this->postRedirectGet->storeMessageError('token_not_found');
        }
        $this->postRedirectGet->redirect();
    }

    private function mayManage(object $token): bool
    {
        return (int) $token->manager_id === (int) $this->manager->id || $this->managers->access('managers', $this->manager);
    }

    /** Головний вимикач живе окремо від налаштувань, щоб його було видно вгорі списку токенів. */
    private function switchServer(ModuleSettings $moduleSettings): void
    {
        $enabled = (bool) $this->request->post('enabled', 'boolean');
        $moduleSettings->setEnabled($enabled);
        $this->postRedirectGet->storeMessageSuccess($enabled ? 'server_on' : 'server_off');
        $this->postRedirectGet->redirect();
    }

    /**
     * @param array<string, mixed> $form
     * @return array<string, mixed>
     */
    private function readSettingsForm(array $form): array
    {
        $form['allowed_origins'] = $this->textInput('allowed_origins');
        $form['allowed_classes'] = $this->textInput('allowed_classes');
        $form['rate_per_token'] = $this->textInput('rate_per_token');
        $form['rate_failed_per_ip'] = $this->textInput('rate_failed_per_ip');
        $form['allow_http'] = (bool) $this->request->post('allow_http', 'boolean');

        return $form;
    }

    /**
     * Нічого не записується, поки хоч одне значення хибне: напівзбережені налаштування гірші за відмову.
     *
     * @param array<string, mixed> $form
     */
    private function saveSettings(array $form, ModuleSettings $moduleSettings): bool
    {
        if ($this->badInput) {
            $this->fail('bad_input');
            return false;
        }

        $lines = preg_split('/\R/', (string) $form['allowed_origins'], -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $origins = [];
        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $normalized = OriginNormalizer::normalize($line);
            if ($normalized === null) {
                $this->design->assign('error_detail', trim($line));
                $this->fail('bad_origin');
                return false;
            }
            $origins[] = $normalized;
        }
        $origins = array_values(array_unique($origins));
        if (count($origins) > self::MAX_ORIGINS) {
            $this->fail('too_many_origins');
            return false;
        }

        $classes = preg_split('/\s+/', (string) $form['allowed_classes'], -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($classes as $class) {
            if (preg_match(ModuleSettings::CLASS_PATTERN, $class) !== 1) {
                $this->design->assign('error_detail', $class);
                $this->fail('bad_class');
                return false;
            }
        }
        $classes = array_values(array_unique($classes));
        if (count($classes) > self::MAX_CLASSES) {
            $this->fail('too_many_classes');
            return false;
        }

        $perToken = $this->boundedInt((string) $form['rate_per_token']);
        $failedPerIp = $this->boundedInt((string) $form['rate_failed_per_ip']);
        if ($perToken === null || $failedPerIp === null) {
            $this->fail('bad_rate');
            return false;
        }

        $moduleSettings->setAllowedOrigins($origins);
        $moduleSettings->setAllowedClasses($classes);
        $moduleSettings->setRatePerToken($perToken);
        $moduleSettings->setRateFailedPerIp($failedPerIp);
        $moduleSettings->setAllowHttp((bool) $form['allow_http']);

        $this->postRedirectGet->storeMessageSuccess('settings_saved');
        $this->postRedirectGet->redirect();

        return true;
    }

    private function boundedInt(string $value): ?int
    {
        if (preg_match('/^\d{1,5}$/', trim($value)) !== 1) {
            return null;
        }
        $number = (int) $value;

        return $number >= self::MIN_RATE_LIMIT && $number <= self::MAX_RATE_LIMIT ? $number : null;
    }

    private function renderList(McpTokensHelper $tokensHelper, ManagersEntity $managersEntity, ModuleSettings $moduleSettings): void
    {
        $current = $this->ownerFilter(['revoked' => false]);
        $tokens = $this->tokenViews(
            $tokensHelper->findForAdmin($current, 1, null),
            $managersEntity,
        );
        usort($tokens, static fn(object $a, object $b) => self::STATUS_ORDER[$a->status] <=> self::STATUS_ORDER[$b->status]);

        $this->design->assign('tokens', $tokens);
        $this->design->assign('revoked_count', $tokensHelper->countForAdmin($this->ownerFilter(['revoked' => true])));
        $this->design->assign('server_enabled', $moduleSettings->enabled());
        $this->design->assign('endpoint_url', Request::getRootUrl() . '/mcp');
        $this->response->setContent($this->design->fetch(self::LIST_TEMPLATE));
    }

    /** Відкликані лише накопичуються, тож у них окрема сторінка з пагінацією ядра, свіжі зверху. */
    private function renderRevoked(McpTokensHelper $tokensHelper, ManagersEntity $managersEntity): void
    {
        $filter = $this->ownerFilter(['revoked' => true]);
        $total = $tokensHelper->countForAdmin($filter);
        $limit = $this->request->get('page') === 'all' ? max(1, $total) : self::REVOKED_PAGE_SIZE;
        $pagesCount = (int) ceil($total / $limit);
        $page = min(max(1, (int) $this->request->get('page', 'integer')), max(1, $pagesCount));

        $this->design->assign('tokens', $total === 0 ? [] : $this->tokenViews($tokensHelper->findForAdmin($filter, $page, $limit), $managersEntity));
        $this->design->assign('revoked_count', $total);
        $this->design->assign('pages_count', $pagesCount);
        $this->design->assign('current_page', $page);
        $this->response->setContent($this->design->fetch(self::REVOKED_TEMPLATE));
    }

    /**
     * Менеджер без права managers керує лише своїми токенами, тож і бачить лише їх.
     *
     * @param array{revoked: bool} $filter
     * @return array{revoked: bool, manager_id?: int}
     */
    private function ownerFilter(array $filter): array
    {
        if (!$this->managers->access('managers', $this->manager)) {
            $filter['manager_id'] = (int) $this->manager->id;
        }

        return $filter;
    }

    /**
     * Рядки токенів у вигляді для шаблонів.
     *
     * @param list<object> $rows
     * @return list<object>
     */
    private function tokenViews(array $rows, ManagersEntity $managersEntity): array
    {
        $now = new \DateTimeImmutable();
        $logins = $rows === [] ? [] : $this->managerLogins($managersEntity);
        $tokens = [];
        foreach ($rows as $row) {
            $tokens[] = (object) [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
                'hint' => (string) $row->token_hint,
                'manager_login' => $logins[(int) $row->manager_id] ?? '#' . (int) $row->manager_id,
                'scopes' => array_map(self::scopeView(...), array_values(array_filter(explode(',', (string) $row->scopes)))),
                'expires_at' => AdminDate::display($row->expires_at ?? null),
                'last_used_at' => AdminDate::display($row->last_used_at ?? null),
                'last_used_ip' => (string) ($row->last_used_ip ?? ''),
                'revoked_at' => AdminDate::display($row->revoked_at ?? null),
                'status' => $this->statusOf($row, $now),
            ];
        }

        return $tokens;
    }

    /** @param array<string, mixed> $form */
    private function renderCreate(array $form, ManagersEntity $managersEntity): void
    {
        $mayPickManager = $this->managers->access('managers', $this->manager);
        $options = [];
        if ($mayPickManager) {
            foreach ($this->managerLogins($managersEntity) as $id => $login) {
                $options[] = (object) ['id' => $id, 'login' => $login];
            }
        }

        $this->design->assign('form', $form);
        $this->design->assign('scope_options', array_map(self::scopeView(...), $this->allowedScopes($this->manager)));
        $this->design->assign('may_pick_manager', $mayPickManager);
        $this->design->assign('manager_options', $options);
        $this->design->assign('create_nonce', $this->newNonce());
        $this->design->assign('expiry_options', [...array_map(strval(...), array_keys(self::EXPIRY_DAYS)), self::EXPIRY_NEVER]);
        $this->response->setContent($this->design->fetch(self::CREATE_TEMPLATE));
    }

    /** @param array<string, mixed> $form */
    private function renderSettings(array $form, ModuleSettings $moduleSettings): void
    {
        $this->design->assign('form', $form);
        $this->design->assign('http_blocked', self::httpBlocked($moduleSettings));
        $this->response->setContent($this->design->fetch(self::SETTINGS_TEMPLATE));
    }

    /** @return array<int, string> */
    private function managerLogins(ManagersEntity $managersEntity): array
    {
        $logins = [];
        foreach ((array) $managersEntity->find() as $row) {
            $logins[(int) $row->id] = (string) $row->login;
        }

        return $logins;
    }

    /**
     * Ключ перекладу назви й пояснення scope; для коду поза Scope::ALL — null, і показується сам код.
     *
     * @return array{code: string, key: ?string}
     */
    private static function scopeView(string $scope): array
    {
        return ['code' => $scope, 'key' => in_array($scope, Scope::ALL, true) ? str_replace(':', '_', $scope) : null];
    }

    private function statusOf(object $row, \DateTimeImmutable $now): string
    {
        if (!empty($row->revoked_at)) {
            return 'revoked';
        }
        if (!empty($row->expires_at)) {
            try {
                $expires = new \DateTimeImmutable((string) $row->expires_at, new \DateTimeZone(date_default_timezone_get()));
            } catch (\Exception) {
                return 'expired';
            }
            if ($expires <= $now) {
                return 'expired';
            }
        }

        return 'active';
    }
}
