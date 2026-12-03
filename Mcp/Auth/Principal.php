<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Auth;

final readonly class Principal
{
    /**
     * @param list<string> $scopes
     * @param list<string> $managerPermissions
     */
    public function __construct(
        public int $tokenId,
        public int $managerId,
        public array $scopes,
        public array $managerPermissions,
    ) {}

    /**
     * Права токена й менеджера перетинаються: потрібен і scope токена, і кожне право менеджера.
     *
     * @param list<string> $permissions
     */
    public function allows(string $scope, array $permissions): bool
    {
        if (!in_array($scope, $this->scopes, true)) {
            return false;
        }

        return array_diff($permissions, $this->managerPermissions) === [];
    }
}
