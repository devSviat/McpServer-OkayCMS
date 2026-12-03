<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Http;

final readonly class IncomingRequest
{
    public const int MAX_BODY_BYTES = 1048576;

    /** @param array<string, string> $headers імена в нижньому регістрі */
    public function __construct(
        public string $method,
        public bool $https,
        public array $headers,
        public string $body,
        public string $ip,
    ) {}

    public static function fromGlobals(): self
    {
        $declared = $_SERVER['CONTENT_LENGTH'] ?? '';
        $tooLarge = is_string($declared) && ctype_digit($declared) && (int) $declared > self::MAX_BODY_BYTES;

        // Тіло зайвого розміру не читаємо взагалі: конвеєр відповість 413 за заголовком.
        $body = $tooLarge ? '' : (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY_BYTES + 1);

        return self::fromServer($_SERVER, $body);
    }

    /** @param array<string, mixed> $server */
    public static function fromServer(array $server, string $body): self
    {
        $headers = [];
        foreach ($server as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
            }
        }
        foreach (['CONTENT_TYPE', 'CONTENT_LENGTH'] as $key) {
            if (isset($server[$key]) && is_string($server[$key])) {
                $headers[strtolower(str_replace('_', '-', $key))] = $server[$key];
            }
        }
        if (!isset($headers['authorization']) && is_string($server['REDIRECT_HTTP_AUTHORIZATION'] ?? null)) {
            $headers['authorization'] = $server['REDIRECT_HTTP_AUTHORIZATION'];
        }

        $method = is_string($server['REQUEST_METHOD'] ?? null) ? strtoupper($server['REQUEST_METHOD']) : '';

        // Лише REMOTE_ADDR: X-Forwarded-For підробляється клієнтом і зламав би ліміти та allowlist.
        $remote = $server['REMOTE_ADDR'] ?? null;
        $ip = is_string($remote) && filter_var($remote, FILTER_VALIDATE_IP) !== false ? $remote : '0.0.0.0';

        return new self($method, self::isHttps($server), $headers, $body, $ip);
    }

    /**
     * The one https test for /mcp and for the admin's warning about it.
     *
     * @param array<string, mixed> $server
     */
    public static function isHttps(array $server): bool
    {
        $https = $server['HTTPS'] ?? '';
        if (is_string($https) && $https !== '' && strtolower($https) !== 'off') {
            return true;
        }

        $proto = $server['HTTP_X_FORWARDED_PROTO'] ?? '';

        return is_string($proto) && strtolower($proto) === 'https';
    }
}
