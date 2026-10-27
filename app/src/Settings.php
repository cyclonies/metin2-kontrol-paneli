<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

/** Runtime settings editable from the panel (stored in the database). */
final class Settings
{
    public const DEFAULTS = [
        'session_timeout_min' => 30,
        'require_2fa' => false,
        'confirm_critical' => true,
        'ip_allowlist' => '',
        'google_enabled' => false,
        'google_client_id' => '',
        'google_client_secret' => '',   // stored encrypted
        'ai_enabled' => false,
        'ai_api_key' => '',             // stored encrypted
        'ai_openai_key' => '',          // stored encrypted
        'ai_gemini_key' => '',          // stored encrypted
        'ai_claude_key' => '',          // stored encrypted
        'ai_model' => 'gpt-6',
        'catalog_enabled' => true,      // fetch packages / security tools from the central catalog
        'catalog_url' => '',            // '' = yerel katalog (app/catalog.json) veya kendi API adresiniz
        'custom_catalog' => [],         // the owner's own packages and tools
        'watchdog_enabled' => false,    // auto-restarts crashed/stopped cores
        'github_owner' => '',           // GitHub repository owner / organization
        'github_repo' => '',            // GitHub repository name
        'github_channel' => 'stable',   // 'stable' or 'beta'
        'github_token' => '',           // Personal access token for private repos / higher rate limit (encrypted)
        'github_auto_check' => true,    // Periodically check for updates
        'github_last_check' => 0,       // Timestamp of last update check
    ];

    private const ENCRYPTED = [
        'google_client_secret',
        'ai_api_key',
        'ai_openai_key',
        'ai_gemini_key',
        'ai_claude_key',
        'github_token',
    ];

    private static ?array $cache = null;

    public static function all(): array
    {
        if (self::$cache === null) {
            $values = self::DEFAULTS;
            if (Db::configured()) {
                foreach (Db::all('SELECT name, value FROM settings') as $row) {
                    if (array_key_exists($row['name'], self::DEFAULTS)) {
                        $values[$row['name']] = json_decode($row['value'], true);
                    }
                }
            }
            self::$cache = $values;
        }
        return self::$cache;
    }

    public static function get(string $key): mixed
    {
        $v = self::all()[$key] ?? null;
        if (in_array($key, self::ENCRYPTED, true) && is_string($v) && $v !== '') {
            return Crypto::decrypt($v);
        }
        return $v;
    }

    public static function set(array|string $keyOrValues, mixed $singleValue = null): void
    {
        $values = is_array($keyOrValues) ? $keyOrValues : [$keyOrValues => $singleValue];
        Db::tx(function () use ($values) {
            foreach ($values as $key => $value) {
                if (!array_key_exists($key, self::DEFAULTS)) {
                    continue;
                }
                if (in_array($key, self::ENCRYPTED, true) && is_string($value) && $value !== '') {
                    $value = Crypto::encrypt($value);
                }
                Db::exec(
                    'INSERT INTO settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)',
                    [$key, json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]
                );
            }
        });
        self::$cache = null;
    }

    public static function googleReady(): bool
    {
        return (bool) self::get('google_enabled')
            && self::get('google_client_id') !== ''
            && (string) self::get('google_client_secret') !== '';
    }
}
