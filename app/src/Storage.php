<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use RuntimeException;

/** Creates the storage folder layout and keeps it closed to the web. */
final class Storage
{
    private const DIRS = ['', 'sessions', 'tmp', 'logs', 'avatars', 'cache'];

    public static function ensure(): void
    {
        $base = Config::storage();
        foreach (self::DIRS as $dir) {
            $path = $dir === '' ? $base : $base . '/' . $dir;
            if (!is_dir($path) && !@mkdir($path, 0700, true) && !is_dir($path)) {
                throw new RuntimeException("Storage folder cannot be created: $path");
            }
        }
        self::guard($base);
    }

    private static function guard(string $base): void
    {
        $htaccess = $base . '/.htaccess';
        if (!is_file($htaccess)) {
            file_put_contents($htaccess, "Require all denied\n", LOCK_EX);
        }
        if (!is_file($base . '/index.html')) {
            file_put_contents($base . '/index.html', '', LOCK_EX);
        }
    }

    /** Deletes stale temp files (abandoned uploads). */
    public static function cleanTmp(int $maxAge = 86400): void
    {
        $dir = Config::storage('tmp');
        foreach (glob($dir . '/*') ?: [] as $file) {
            if (is_file($file) && filemtime($file) < time() - $maxAge) {
                @unlink($file);
            }
        }
    }
}
