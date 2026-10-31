<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;

/**
 * Directory layout of a Metin2 "files" package on the server. Mirrors the logic in panel.js
 * (Profile) — this PHP version is the authority, the browser only previews.
 */
final class Profile
{
    public const CLASSIC_CORES = "db 15000\nauth 11002\nch1/core1 13010\nch1/core2 13011\nch2/core1 13020\nch2/core2 13021\ngame99 13099";

    public const TEMPLATES = [
        'classic' => ['srv' => '{root}/main/srv1', 'share' => '{root}/main/share', 'cores' => self::CLASSIC_CORES],
        'flat' => ['srv' => '{root}/srv1', 'share' => '{root}/share', 'cores' => self::CLASSIC_CORES],
        'channel' => ['srv' => '{root}/srv1', 'share' => '{root}/share', 'cores' => "db 15000\nauth 11002\nchannel1/core1 13010\nchannel1/core2 13011\nchannel2/core1 13020\nchannel2/core2 13021\nchannel99/core1 13099"],
    ];

    public const DEFAULT = [
        'root' => '/usr/game',
        'srv' => '{root}/main/srv1',
        'share' => '{root}/main/share',
        'quest' => '{share}/locale/turkey/quest',
        'conf' => '{share}/conf',
        'srcs' => '{root}/Srcs/Server',
        'backup' => '{root}/backup',
        'start' => 'cd {root} && sh start.sh',
        'stop' => 'cd {root} && sh close.sh',
        'clear' => 'cd {root} && sh clear.sh',
        'game' => 'game',
        'db' => 'db',
        'cores' => self::CLASSIC_CORES,
        'check' => 'port',
    ];

    public const PATH_KEYS = ['root', 'srv', 'share', 'quest', 'conf', 'srcs', 'backup'];
    private const CMD_KEYS = ['start', 'stop', 'clear'];
    private const PATH_RE = '/^[A-Za-z0-9._\/{}+@~-]{1,255}$/';
    private const BIN_RE = '/^[A-Za-z0-9._-]{1,64}$/';
    private const REF_RE = '/\{(root|srv|share|quest|conf|srcs|backup|game|db)\}/';

    /** Validates user input. Throws ApiError(422) naming the offending field. */
    public static function normalize(array $in, bool $strict = true): array
    {
        $d = self::DEFAULT;
        foreach (self::PATH_KEYS as $k) {
            $v = trim((string) ($in[$k] ?? $d[$k]));
            if (!preg_match(self::PATH_RE, $v) || str_contains($v, '..')) {
                if ($strict) {
                    throw ApiError::validation($k, "Geçersiz yol: $v (boşluk ve özel karakter kullanmayın).");
                }
                $v = $d[$k];
            }
            $d[$k] = $v;
        }
        if (!str_starts_with($d['root'], '/') || str_contains($d['root'], '{') || $d['root'] === '/') {
            if ($strict) {
                throw ApiError::validation('root', 'Kök dizin / ile başlayan tam bir yol olmalı (ör. /usr/game).');
            }
            $d['root'] = self::DEFAULT['root'];
        }
        $d['root'] = rtrim($d['root'], '/');
        foreach (self::CMD_KEYS as $k) {
            $v = trim((string) ($in[$k] ?? $d[$k]));
            if ($v === '' || mb_strlen($v) > 500 || preg_match('/[\x00-\x1F\x7F]/', $v)) {
                if ($strict) {
                    throw ApiError::validation($k, 'Komut boş olamaz, tek satır ve en fazla 500 karakter olmalı.');
                }
                $v = self::DEFAULT[$k];
            }
            $d[$k] = $v;
        }
        foreach (['game', 'db'] as $k) {
            $v = trim((string) ($in[$k] ?? $d[$k]));
            if (!preg_match(self::BIN_RE, $v)) {
                if ($strict) {
                    throw ApiError::validation($k, 'Binary adı yalnızca harf, rakam, nokta, tire ve alt çizgi içerebilir.');
                }
                $v = self::DEFAULT[$k];
            }
            $d[$k] = $v;
        }
        $lines = [];
        foreach (preg_split('/\R/', (string) ($in['cores'] ?? $d['cores'])) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (!preg_match('/^(\/?[A-Za-z0-9._\/{}-]+?)\/?(?:\s+(\d{1,5}))?$/', $line, $m) || str_contains($m[1], '..')) {
                if ($strict) {
                    throw ApiError::validation('cores', "Hatalı servis satırı: “{$line}”. Biçim: klasör [port]");
                }
                continue;
            }
            if (isset($m[2]) && ((int) $m[2] < 1 || (int) $m[2] > 65535)) {
                if ($strict) {
                    throw ApiError::validation('cores', "Geçersiz port: {$m[2]}");
                }
                continue;
            }
            $lines[] = $m[1] . (isset($m[2]) ? ' ' . (int) $m[2] : '');
        }
        if (!$lines || count($lines) > 64) {
            if ($strict) {
                throw ApiError::validation('cores', 'En az 1, en fazla 64 servis tanımlayın.');
            }
            $lines = explode("\n", self::CLASSIC_CORES);
        }
        $d['cores'] = implode("\n", $lines);
        $d['check'] = in_array($in['check'] ?? $d['check'], ['port', 'pid', 'process'], true) ? (string) ($in['check'] ?? $d['check']) : 'port';
        return $d;
    }

    public static function expand(string $str, array $d): string
    {
        for ($i = 0; $i < 6 && preg_match(self::REF_RE, $str); $i++) {
            $str = (string) preg_replace_callback(self::REF_RE, static fn($m) => (string) ($d[$m[1]] ?? ''), $str);
        }
        return trim($str);
    }

    public static function path(string $str, array $d): string
    {
        $p = preg_replace('#/{2,}#', '/', self::expand($str, $d)) ?? '';
        return strlen($p) > 1 ? rtrim($p, '/') : $p;
    }

    public static function get(string $key, array $d): string
    {
        return in_array($key, self::PATH_KEYS, true) ? self::path((string) $d[$key], $d) : self::expand((string) $d[$key], $d);
    }

    /** @return array<int, array{rel: string, path: string, port: ?int, name: string, kind: string}> */
    public static function cores(array $d): array
    {
        $srv = self::get('srv', $d);
        $out = [];
        foreach (explode("\n", (string) $d['cores']) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $parts = preg_split('/\s+/', $line) ?: [];
            $rel = rtrim($parts[0], '/');
            $path = str_starts_with($rel, '/') ? self::path($rel, $d) : self::path($srv . '/' . ltrim($rel, './'), $d);
            $base = basename($rel);
            $kind = $base === 'db' ? 'db' : ($base === 'auth' ? 'auth' : 'game');
            $name = str_starts_with($rel, '/')
                ? implode('_', array_slice(array_filter(explode('/', $rel)), -2))
                : str_replace('/', '_', $rel);
            $coreItem = [
                'rel' => $rel,
                'path' => $path,
                'port' => isset($parts[1]) ? (int) $parts[1] : null,
                'name' => $name,
                'kind' => $kind,
                'bin' => $kind === 'db' ? $d['db'] : $d['game'],
            ];
            $coreItem['channel'] = self::channelNumber($coreItem);
            $out[] = $coreItem;
        }
        return $out;
    }

    /**
     * Çekirdek bilgisinden kanal numarasını çıkarır (yalnızca kind === 'game').
     */
    public static function channelNumber(array $core): ?int
    {
        if (($core['kind'] ?? '') !== 'game') {
            return null;
        }
        $target = ($core['rel'] ?? '') . ' ' . ($core['name'] ?? '');
        if (preg_match('/(?:ch|channel)_?(\d+)/i', $target, $m)) {
            return (int) $m[1];
        }
        return null;
    }

    public static function coreDir(string $kind, array $d): string
    {
        foreach (self::cores($d) as $c) {
            if ($c['kind'] === $kind) {
                return $c['path'];
            }
        }
        return self::get('srv', $d) . '/' . $kind;
    }

    /** Values for {{@token}} placeholders in the command library. */
    public static function tokens(array $d): array
    {
        $t = [];
        foreach (self::PATH_KEYS as $k) {
            $t[$k] = self::get($k, $d);
        }
        foreach (self::CMD_KEYS as $k) {
            $t[$k] = self::get($k, $d);
        }
        $t['game'] = $d['game'];
        $t['db'] = $d['db'];
        $t['auth'] = self::coreDir('auth', $d);
        $t['dbdir'] = self::coreDir('db', $d);
        return $t;
    }

    public static function apply(string $cmd, array $d): string
    {
        $t = self::tokens($d);
        return (string) preg_replace_callback('/\{\{\s*@(\w+)\s*\}\}/', static fn($m) => $t[$m[1]] ?? $m[0], $cmd);
    }

    public static function template(array $d): string
    {
        foreach (self::TEMPLATES as $name => $tpl) {
            if ($tpl['srv'] === $d['srv'] && $tpl['share'] === $d['share'] && trim($tpl['cores']) === trim($d['cores'])) {
                return $name;
            }
        }
        return 'custom';
    }
}
