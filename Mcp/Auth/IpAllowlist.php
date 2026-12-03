<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Auth;

final class IpAllowlist
{
    private function __construct() {}

    /**
     * Порожній список — без обмеження. Непорожній, але без жодного коректного запису —
     * забороняє все (fail closed). IPv4 ніколи не збігається з IPv6 діапазоном. Сервер на
     * dual-stack сокеті віддає IPv4-клієнта як ::ffff:a.b.c.d, тож така адреса звіряється як IPv4.
     */
    public static function permits(string $allowlist, string $ip): bool
    {
        $entries = array_filter(array_map(trim(...), explode(',', $allowlist)), static fn(string $e): bool => $e !== '');
        if ($entries === []) {
            return true;
        }

        $address = inet_pton($ip);
        if ($address === false) {
            return false;
        }
        if (strlen($address) === 16 && str_starts_with($address, str_repeat("\0", 10) . "\xFF\xFF")) {
            $address = substr($address, 12);
        }

        foreach ($entries as $entry) {
            if (self::matches($entry, $address)) {
                return true;
            }
        }

        return false;
    }

    /** Для форми адмінки: непрочитаний запис при перевірці мовчки нічого не дозволяє, тому його не зберігаємо. */
    public static function isValidEntry(string $entry): bool
    {
        $parts = explode('/', trim($entry));
        if (count($parts) > 2 || filter_var($parts[0], FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if (count($parts) === 1) {
            return true;
        }

        $maxBits = str_contains($parts[0], ':') ? 128 : 32;

        return preg_match('/^\d{1,3}$/', $parts[1]) === 1 && (int) $parts[1] <= $maxBits;
    }

    private static function matches(string $entry, string $address): bool
    {
        $parts = explode('/', $entry);
        if (count($parts) > 2) {
            return false;
        }

        $network = filter_var($parts[0], FILTER_VALIDATE_IP) !== false ? inet_pton($parts[0]) : false;
        if ($network === false || strlen($network) !== strlen($address)) {
            return false;
        }

        $maxBits = strlen($network) * 8;
        if (count($parts) === 1) {
            return hash_equals($network, $address);
        }

        if (preg_match('/^\d{1,3}$/', $parts[1]) !== 1 || (int) $parts[1] > $maxBits) {
            return false;
        }

        $bits = (int) $parts[1];
        $fullBytes = intdiv($bits, 8);
        if (substr($network, 0, $fullBytes) !== substr($address, 0, $fullBytes)) {
            return false;
        }

        $remainder = $bits % 8;
        if ($remainder === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainder)) & 0xFF;

        return (ord($network[$fullBytes]) & $mask) === (ord($address[$fullBytes]) & $mask);
    }
}
