<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Auth;

interface AuthenticatorInterface
{
    /**
     * Повертає null за будь-якої причини відмови. $reason — коротка мітка для журналу
     * (без токена й хешу); клієнтові її не показують.
     */
    public function authenticate(?string $token, string $ip, \DateTimeImmutable $now, ?string &$reason = null): ?Principal;
}
