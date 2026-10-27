<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

final class IpRules
{
    /** @return string[] valid entries; throws on an invalid line when $strict */
    public static function parse(string $text, bool $strict = false): array
    {
        $out = [];
        foreach (preg_split('/\R/', $text) ?: [] as $i => $line) {
            $line = trim(preg_replace('/#.*/', '', $line) ?? '');
            if ($line === '') {
                continue;
            }
            if (!self::validEntry($line)) {
                if ($strict) {
                    throw new Http\ApiError('Geçersiz IP / CIDR (satır ' . ($i + 1) . "): $line", 422, 'validation', ['field' => 'ip_allowlist']);
                }
                continue;
            }
            $out[] = $line;
        }
        return $out;
    }

    public static function validEntry(string $entry): bool
    {
        if (str_contains($entry, '/')) {
            [$ip, $bits] = explode('/', $entry, 2);
            if (!ctype_digit($bits) || !filter_var($ip, FILTER_VALIDATE_IP)) {
                return false;
            }
            $max = str_contains($ip, ':') ? 128 : 32;
            return (int) $bits <= $max;
        }
        return (bool) filter_var($entry, FILTER_VALIDATE_IP);
    }

    public static function allowed(string $ip, array $entries): bool
    {
        if (!$entries) {
            return true;
        }
        foreach ($entries as $entry) {
            if (self::matches($ip, $entry)) {
                return true;
            }
        }
        return false;
    }

    public static function matches(string $ip, string $entry): bool
    {
        $bits = null;
        if (str_contains($entry, '/')) {
            [$entry, $b] = explode('/', $entry, 2);
            $bits = (int) $b;
        }
        $a = @inet_pton($ip);
        $b = @inet_pton($entry);
        if ($a === false || $b === false) {
            return false;
        }
        // IPv4-mapped IPv6 (::ffff:1.2.3.4) compared as IPv4
        if (strlen($a) === 16 && strlen($b) === 4 && str_starts_with($a, str_repeat("\0", 10) . "\xff\xff")) {
            $a = substr($a, 12);
        }
        if (strlen($a) !== strlen($b)) {
            return false;
        }
        $bits ??= strlen($a) * 8;
        $bytes = intdiv($bits, 8);
        if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) {
            return false;
        }
        $rem = $bits % 8;
        if ($rem === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rem)) & 0xFF;
        return (ord($a[$bytes]) & $mask) === (ord($b[$bytes]) & $mask);
    }
}
