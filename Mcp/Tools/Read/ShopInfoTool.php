<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Tools\Read;

final class ShopInfoTool extends AbstractReadTool
{
    public function name(): string
    {
        return 'okay_shop_info';
    }

    public function description(): string
    {
        return 'Shop base URL, languages (codes accepted by the "lang" argument of other tools) and currencies. '
            . 'Currency rate converts a variant price into the main currency (is_main); no settings or credentials are exposed.';
    }

    public function inputSchema(): array
    {
        return self::schema([]);
    }

    public function requiredPermissions(): array
    {
        return ['products'];
    }

    protected function read(array $args): array
    {
        return $this->reader->shopInfo();
    }
}
