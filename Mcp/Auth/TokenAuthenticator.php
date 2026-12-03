<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Auth;

use Okay\Core\EntityFactory;
use Okay\Core\Managers;
use Okay\Entities\ManagersEntity;
use Okay\Modules\Sviat\McpServer\Entities\McpTokensEntity;

final class TokenAuthenticator implements AuthenticatorInterface
{
    public function __construct(
        private EntityFactory $entityFactory,
        private Managers $managers,
    ) {}

    public function authenticate(#[\SensitiveParameter] ?string $token, string $ip, \DateTimeImmutable $now, ?string &$reason = null): ?Principal
    {
        $reason = null;

        return $this->resolve($token, $ip, $now, $reason);
    }

    private function resolve(?string $token, string $ip, \DateTimeImmutable $now, ?string &$reason): ?Principal
    {
        if ($token === null || !str_starts_with($token, TokenCodec::PREFIX)) {
            $reason = 'no_token';
            return null;
        }

        $hash = TokenCodec::hash($token);
        /** @var McpTokensEntity $tokens */
        $tokens = $this->entityFactory->get(McpTokensEntity::class);
        $row = $tokens->findOne(['token_hash' => $hash]);
        if (!is_object($row)) {
            $reason = 'unknown_token';
            return null;
        }

        if (!hash_equals((string) $row->token_hash, $hash)) {
            $reason = 'hash_mismatch';
            return null;
        }

        if (!empty($row->revoked_at)) {
            $reason = 'revoked';
            return null;
        }

        if (!empty($row->expires_at)) {
            try {
                $expiresAt = new \DateTimeImmutable((string) $row->expires_at, new \DateTimeZone(date_default_timezone_get()));
            } catch (\Exception) {
                $reason = 'bad_expiry';
                return null;
            }
            if ($expiresAt <= $now) {
                $reason = 'expired';
                return null;
            }
        }

        /** @var ManagersEntity $managersEntity */
        $managersEntity = $this->entityFactory->get(ManagersEntity::class);
        $manager = $managersEntity->get((int) $row->manager_id);
        if (!is_object($manager)) {
            $reason = 'manager_missing';
            return null;
        }

        if (!hash_equals((string) $row->manager_password_fingerprint, TokenCodec::passwordFingerprint((string) $manager->password))) {
            $reason = 'password_changed';
            return null;
        }

        if (!IpAllowlist::permits((string) $row->ip_allowlist, $ip)) {
            $reason = 'ip_not_allowed';
            return null;
        }

        // ManagersEntity::get() уже розгортає permissions у масив (NULL → усі права);
        // повторний виклик перетворив би масив на ['Array'].
        if (!is_array($manager->permissions)) {
            $this->managers->setManagerPermissions($manager);
        }
        $permissions = is_array($manager->permissions) ? array_values($manager->permissions) : [];

        $scopes = [];
        foreach (array_filter(array_map(trim(...), explode(',', (string) $row->scopes))) as $scope) {
            $required = Scope::REQUIRED_MANAGER_PERMISSION[$scope] ?? null;
            if ($required !== null && $this->managers->access($required, $manager) && !in_array($scope, $scopes, true)) {
                $scopes[] = $scope;
            }
        }

        if (!$this->managers->access('products', $manager)) {
            $reason = 'no_products_permission';
            return null;
        }

        if ($scopes === []) {
            $reason = 'no_effective_scopes';
            return null;
        }

        return new Principal((int) $row->id, (int) $manager->id, $scopes, $permissions);
    }
}
