<?php

namespace Okay\Modules\Sviat\McpServer;

use Okay\Core\Settings;

/**
 * Налаштування модуля. Ядро десеріалізує кожне збережене значення, тому тип перевіряється
 * при читанні: рядок із поля адмінки міг повернутись масивом чи об'єктом.
 */
class ModuleSettings
{
    public const string PREFIX = 'sviat__mcp__';

    public const int DEFAULT_RATE_PER_TOKEN = 120;
    public const int DEFAULT_RATE_FAILED_PER_IP = 10;

    public function __construct(private Settings $settings)
    {
    }

    public function enabled(): bool
    {
        return $this->flag('enabled');
    }

    public function setEnabled(bool $enabled): void
    {
        $this->settings->set(self::PREFIX . 'enabled', $enabled ? 1 : 0);
    }

    /** @return list<string> */
    public function allowedOrigins(): array
    {
        $value = $this->settings->get(self::PREFIX . 'allowed_origins');
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, static fn(mixed $origin) => is_string($origin) && $origin !== ''));
    }

    /** @param list<string> $origins */
    public function setAllowedOrigins(array $origins): void
    {
        $clean = array_values(array_unique(array_filter(
            array_map(trim(...), $origins),
            static fn(string $origin) => $origin !== '',
        )));
        $this->settings->set(self::PREFIX . 'allowed_origins', $clean);
    }

    public function ratePerToken(): int
    {
        return $this->positiveInt('rate_per_token', self::DEFAULT_RATE_PER_TOKEN);
    }

    public function setRatePerToken(int $limit): void
    {
        $this->settings->set(self::PREFIX . 'rate_per_token', max(1, $limit));
    }

    public function rateFailedPerIp(): int
    {
        return $this->positiveInt('rate_failed_per_ip', self::DEFAULT_RATE_FAILED_PER_IP);
    }

    public function setRateFailedPerIp(int $limit): void
    {
        $this->settings->set(self::PREFIX . 'rate_failed_per_ip', max(1, $limit));
    }

    public function allowHttp(): bool
    {
        return $this->flag('allow_http');
    }

    public function setAllowHttp(bool $allow): void
    {
        $this->settings->set(self::PREFIX . 'allow_http', $allow ? 1 : 0);
    }

    private function flag(string $name): bool
    {
        $value = $this->settings->get(self::PREFIX . $name);

        return is_scalar($value) && (int) $value === 1;
    }

    private function positiveInt(string $name, int $default): int
    {
        $value = $this->settings->get(self::PREFIX . $name);

        return is_scalar($value) && (int) $value > 0 ? (int) $value : $default;
    }
}
