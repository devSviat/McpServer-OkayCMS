<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Auth;

final class TokenCodec
{
    public const string PREFIX = 'okmcp_';
    private const int HINT_LENGTH = 8;

    private function __construct() {}

    public static function generate(): string
    {
        return self::PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /** Без солі: токен високоентропійний, це не пароль. */
    public static function hash(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }

    public static function hint(#[\SensitiveParameter] string $token): string
    {
        return substr($token, strlen(self::PREFIX), self::HINT_LENGTH);
    }

    /** Форма, яку дає generate(): інше не може бути виданим токеном, і базу заради нього не питаємо. */
    public static function isWellFormed(#[\SensitiveParameter] ?string $token): bool
    {
        return $token !== null && preg_match('/^' . self::PREFIX . '[A-Za-z0-9_-]{43}\z/', $token) === 1;
    }

    /** Приймає лише заголовки: токен із query string навмисно недосяжний. */
    public static function extract(array $lowercasedHeaders): ?string
    {
        $authorization = $lowercasedHeaders['authorization'] ?? '';
        if (is_string($authorization) && preg_match('/^bearer[ \t]+(\S+)$/i', trim($authorization), $m) === 1) {
            return $m[1];
        }

        $fallback = $lowercasedHeaders['x-okay-mcp-token'] ?? '';
        if (is_string($fallback) && preg_match('/^\S+$/', trim($fallback)) === 1) {
            return trim($fallback);
        }

        return null;
    }

    /** Прив'язує токен до поточного пароля менеджера: зміна пароля знецінює токен. */
    public static function passwordFingerprint(string $managerPasswordHash): string
    {
        return hash('sha256', $managerPasswordHash);
    }
}
