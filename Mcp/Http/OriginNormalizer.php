<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Http;

final class OriginNormalizer
{
    private const array DEFAULT_PORTS = ['http' => 80, 'https' => 443];

    private function __construct() {}

    /**
     * Приводить до вигляду заголовка Origin (`scheme://host[:port]`, нижній регістр, порт за
     * замовчуванням прибрано): пайплайн порівнює рядки без жодної нормалізації.
     * `null` для будь-чого, що не є чистим origin, зокрема для `*` і `null`.
     */
    public static function normalize(string $input): ?string
    {
        $input = trim($input);
        if (preg_match('~^(https?)://([^/?#@\s*]+)/?$~i', $input, $m) !== 1) {
            return null;
        }

        $scheme = strtolower($m[1]);
        $authority = strtolower($m[2]);
        if (preg_match('~^(\[[0-9a-f:.]+\]|[a-z0-9.-]+)(?::(\d{1,5}))?$~', $authority, $parts) !== 1) {
            return null;
        }

        $host = $parts[1];
        $validHost = $host[0] === '['
            ? filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            : self::isValidHostname($host);
        if (!$validHost) {
            return null;
        }

        $port = isset($parts[2]) ? (int) $parts[2] : null;
        if ($port !== null && ($port < 1 || $port > 65535)) {
            return null;
        }

        return $scheme . '://' . $host . ($port === null || $port === self::DEFAULT_PORTS[$scheme] ? '' : ':' . $port);
    }

    private static function isValidHostname(string $host): bool
    {
        foreach (explode('.', $host) as $label) {
            if (preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/', $label) !== 1) {
                return false;
            }
        }

        return true;
    }
}
