<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use M2\Http\Request;

/**
 * Panel addresses without ".php": anasayfa, panel, kurulum, api …
 *
 * The .htaccess maps these names to the PHP files and marks every request with M2_PRETTY.
 * On a host without mod_rewrite (or nginx without the rules) the mark is missing and the
 * classic file names are used, so the panel keeps working everywhere.
 */
final class Url
{
    /** name => [address with rewriting, address without] */
    public const ROUTES = [
        'home' => ['anasayfa', 'index.php'],
        'panel' => ['panel', 'panel.php'],
        'install' => ['kurulum', 'install.php'],
        'api' => ['api/', 'api/'],
        'google' => ['google-giris', 'auth/google.php'],
    ];

    public static function pretty(): bool
    {
        foreach (['M2_PRETTY', 'REDIRECT_M2_PRETTY', 'REDIRECT_REDIRECT_M2_PRETTY'] as $k) {
            if (($_SERVER[$k] ?? getenv($k)) === '1') {
                return true;
            }
        }
        return false;
    }

    /** Address relative to the panel folder, e.g. "panel" or "kurulum?x=1". */
    public static function to(string $name, string $query = ''): string
    {
        $r = self::ROUTES[$name] ?? self::ROUTES['home'];
        return $r[self::pretty() ? 0 : 1] . ($query !== '' ? '?' . ltrim($query, '?') : '');
    }

    /** Absolute path from the site root, e.g. "/ftp/panel". */
    public static function path(string $name, string $query = ''): string
    {
        return Request::basePath() . '/' . self::to($name, $query);
    }

    /** All addresses for the browser scripts (meta tag). */
    public static function all(): array
    {
        $out = [];
        foreach (array_keys(self::ROUTES) as $name) {
            $out[$name] = self::to($name);
        }
        return $out;
    }
}
