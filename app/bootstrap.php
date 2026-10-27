<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

use M2\Config;
use M2\Storage;

if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    exit('This panel requires PHP 8.1 or newer.');
}

$autoload = dirname(__DIR__) . '/vendor/autoload.php';
if (!is_file($autoload)) {
    http_response_code(500);
    exit('Dependencies are missing. Run "composer install" in the panel folder.');
}
require $autoload;

Config::load(__DIR__ . '/config.php', __DIR__ . '/config.local.php');

date_default_timezone_set((string) Config::get('timezone', 'UTC'));
mb_internal_encoding('UTF-8');
error_reporting(E_ALL);
ini_set('display_errors', Config::get('debug') ? '1' : '0');
ini_set('log_errors', '1');

// Turn notices/warnings into exceptions so nothing fails silently.
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

Storage::ensure();
ini_set('error_log', Config::storage('logs/php-error.log'));

// Bakım modu kontrolü (Güncelleme esnasında aktif)
if (is_file(Config::storage('maintenance.flag')) && PHP_SAPI !== 'cli') {
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
    // Güncelleme durumunu sorgulayan API isteklerine izin ver
    if (!str_contains($uri, 'settings/updates')) {
        http_response_code(503);
        if (str_contains($uri, '/api') || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')) {
            header('Content-Type: application/json; charset=utf-8');
            header('Retry-After: 30');
            exit(json_encode([
                'ok' => false,
                'error' => 'Sistem bakım modunda: Güncelleme işlemi devam ediyor. Lütfen birazdan tekrar deneyin.',
                'maintenance' => true,
            ], JSON_UNESCAPED_UNICODE));
        }
        exit('<!doctype html><html lang="tr"><head><meta charset="utf-8"><title>Bakım Modu · Kontrol Merkezi</title><style>body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;display:flex;align-items:center;justify-content:center;height:100vh;margin:0;background:#0b0f17;color:#f3f4f6;text-align:center;}h1{margin-bottom:12px;font-size:24px;}p{color:#9ca3af;font-size:15px;}</style></head><body><div><h1>Sistem Güncelleniyor</h1><p>Kontrol Merkezi şu anda güncellenmektedir. Lütfen birkaç saniye sonra sayfayı yenileyin.</p></div></body></html>');
    }
}

// Dosya bütünlük koruması (manifest varsa denetler)
M2\Integrity::guard();
