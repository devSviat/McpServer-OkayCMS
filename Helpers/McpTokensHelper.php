<?php

namespace Okay\Modules\Sviat\McpServer\Helpers;

use Okay\Core\EntityFactory;
use Okay\Core\Modules\Extender\ExtenderFacade;
use Okay\Entities\ManagersEntity;
use Okay\Modules\Sviat\McpServer\Entities\McpTokensEntity;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\IssuedToken;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\Scope;
use Okay\Modules\Sviat\McpServer\Mcp\Auth\TokenCodec;

class McpTokensHelper
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private EntityFactory $entityFactory,
    ) {}

    /**
     * Єдиний шлях, яким відкритий токен покидає модуль; у базі лишається тільки хеш.
     *
     * @param list<string> $scopes
     * @param list<string> $ipAllowlist
     */
    public function issue(
        int $managerId,
        string $name,
        array $scopes,
        ?\DateTimeImmutable $expiresAt,
        array $ipAllowlist,
        int $createdBy,
    ): IssuedToken {
        $scopes = array_values(array_unique($scopes));
        if ($scopes === [] || array_diff($scopes, Scope::ALL) !== []) {
            throw new \InvalidArgumentException('Токен потребує непорожнього списку відомих scope');
        }

        /** @var ManagersEntity $managers */
        $managers = $this->entityFactory->get(ManagersEntity::class);
        $manager = $managers->get($managerId);
        if (empty($manager)) {
            throw new \InvalidArgumentException('Менеджера не існує');
        }

        $plaintext = TokenCodec::generate();
        /** @var McpTokensEntity $tokens */
        $tokens = $this->entityFactory->get(McpTokensEntity::class);
        $id = (int) $tokens->add([
            'name' => $name,
            'token_hash' => TokenCodec::hash($plaintext),
            'token_hint' => TokenCodec::hint($plaintext),
            'manager_id' => $managerId,
            'scopes' => implode(',', $scopes),
            'ip_allowlist' => implode(',', array_filter(array_map(trim(...), $ipAllowlist))),
            'expires_at' => $expiresAt === null ? null : self::format($expiresAt),
            'created_at' => self::format(new \DateTimeImmutable()),
            'created_by_manager_id' => $createdBy,
            'manager_password_fingerprint' => TokenCodec::passwordFingerprint((string) $manager->password),
        ]);

        return ExtenderFacade::execute(__METHOD__, new IssuedToken($id, $plaintext), func_get_args());
    }

    public function revoke(int $id): void
    {
        /** @var McpTokensEntity $tokens */
        $tokens = $this->entityFactory->get(McpTokensEntity::class);
        $existing = $tokens->get($id);
        if (is_object($existing) && empty($existing->revoked_at)) {
            $tokens->update($id, ['revoked_at' => self::format(new \DateTimeImmutable())]);
        }

        ExtenderFacade::execute(__METHOD__, null, func_get_args());
    }

    /** @return int скільки токенів відкликано */
    public function revokeAllActive(): int
    {
        /** @var McpTokensEntity $tokens */
        $tokens = $this->entityFactory->get(McpTokensEntity::class);
        $ids = array_map(intval(...), (array) $tokens->cols(['id'])->find(['revoked' => false]));
        if ($ids !== []) {
            $tokens->update($ids, ['revoked_at' => self::format(new \DateTimeImmutable())]);
        }

        return ExtenderFacade::execute(__METHOD__, count($ids), func_get_args());
    }

    /**
     * Без token_hash і відбитка пароля: список іде в адмінку, а хеш — це вже достатньо для підбору.
     *
     * @return list<object>
     */
    public function listAll(): array
    {
        /** @var McpTokensEntity $tokens */
        $tokens = $this->entityFactory->get(McpTokensEntity::class);
        $rows = array_map(static function (object $row): object {
            unset($row->token_hash, $row->manager_password_fingerprint);
            return $row;
        }, array_values((array) $tokens->noLimit()->find()));

        return ExtenderFacade::execute(__METHOD__, $rows, func_get_args());
    }

    /**
     * Сторінка токенів для адмінки без token_hash і відбитка пароля. Відкликані — свіжі зверху.
     *
     * @param array{revoked: bool, manager_id?: int} $filter
     * @param int|null $limit null — усі рядки
     * @return list<object>
     */
    public function findForAdmin(array $filter, int $page, ?int $limit): array
    {
        $criteria = array_intersect_key($filter, ['revoked' => 1, 'manager_id' => 1]);
        /** @var McpTokensEntity $tokens */
        $tokens = $this->entityFactory->get(McpTokensEntity::class);
        if (!empty($criteria['revoked'])) {
            $tokens->order(McpTokensEntity::ORDER_REVOKED_NEWEST);
        }
        $rows = array_map(static function (object $row): object {
            unset($row->token_hash, $row->manager_password_fingerprint);
            return $row;
        }, array_values((array) ($limit === null
            ? $tokens->noLimit()->find($criteria)
            : $tokens->find($criteria + ['page' => max(1, $page), 'limit' => max(1, $limit)]))));

        return ExtenderFacade::execute(__METHOD__, $rows, func_get_args());
    }

    /** @param array{revoked: bool, manager_id?: int} $filter */
    public function countForAdmin(array $filter): int
    {
        $criteria = array_intersect_key($filter, ['revoked' => 1, 'manager_id' => 1]);
        $count = (int) $this->entityFactory->get(McpTokensEntity::class)->count($criteria);

        return ExtenderFacade::execute(__METHOD__, $count, func_get_args());
    }

    public function touch(int $id, string $ip, \DateTimeImmutable $now): void
    {
        /** @var McpTokensEntity $tokens */
        $tokens = $this->entityFactory->get(McpTokensEntity::class);
        $tokens->update($id, [
            'last_used_at' => self::format($now),
            'last_used_ip' => $ip,
        ]);

        ExtenderFacade::execute(__METHOD__, null, func_get_args());
    }

    /** Базові дати зберігаються в часовому поясі PHP за замовчуванням; автентифікатор читає їх так само. */
    private static function format(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format(self::DATETIME_FORMAT);
    }
}
