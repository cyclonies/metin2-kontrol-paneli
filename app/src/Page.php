<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;
use M2\Http\Request;
use M2\Http\Response;

/** Shared start for the HTML pages (anasayfa, panel). */
final class Page
{
    /** Sends headers and returns the CSP nonce for inline scripts. */
    public static function begin(): string
    {
        if (!Installer::installed()) {
            Response::redirect(Url::path('install'));
        }
        try {
            Api::checkIp();
        } catch (ApiError $e) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            exit($e->getMessage());
        }
        Session::start();
        $nonce = base64_encode(random_bytes(16));
        Response::pageHeaders($nonce);
        return $nonce;
    }

    public static function e(mixed $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Asset URL with a version stamp from the file's modification time. Browsers cache CSS/JS for
     * a week; a changed file gets a new URL, so an update can never run old JS against new HTML.
     */
    public static function asset(string $path): string
    {
        $file = dirname(__DIR__, 2) . '/' . ltrim($path, '/');
        $v = is_file($file) ? substr(md5((string) filemtime($file) . filesize($file)), 0, 10) : '0';
        return self::e($path . '?v=' . $v);
    }

    /* ------------------------------------------------------------------ branding */

    public static function appName(): string
    {
        return Brand::NAME;
    }

    /** Favicon + app name for scripts (document titles) + the release fingerprint for core.js. */
    public static function headMeta(): string
    {
        return '<meta name="robots" content="noindex, nofollow, noarchive, nosnippet, noimageindex, notranslate">'
            . '<meta name="googlebot" content="noindex, nofollow, noarchive, nosnippet, noimageindex, notranslate">'
            . '<meta name="m2-urls" content="' . self::e(json_encode(Url::all(), JSON_UNESCAPED_SLASHES)) . '">'
            . '<link rel="icon" href="' . self::e(Brand::FAVICON) . '" sizes="16x16 32x32">'
            . '<link rel="apple-touch-icon" href="' . self::e(Brand::LOGO_LARGE) . '">'
            . '<meta name="application-name" content="' . self::e(Brand::NAME) . '">';
    }

    /** Logo + name. $sub overrides the tagline (e.g. "Kurulum sihirbazı"). */
    public static function brand(string $class = '', ?string $sub = null, ?string $href = null): string
    {
        $tag = $href !== null ? 'a' : 'span';
        $hrefAttr = $href !== null ? ' href="' . self::e($href) . '"' : '';
        return "<$tag class=\"brand $class\"$hrefAttr>"
            . '<img class="brand__logo" src="' . self::e(Brand::LOGO) . '" alt="Logo" width="34" height="34" data-brand-logo>'
            . '<span class="brand__text"><strong>' . self::e(Brand::NAME) . '</strong><small>'
            . self::e($sub ?? Brand::TAGLINE) . '</small></span>'
            . "</$tag>";
    }

    public static function credits(): string
    {
        return '<span class="credits">© ' . date('Y') . ' <strong>' . self::e(Brand::NAME) . '</strong></span>';
    }

    /** Inline script that applies the saved theme before first paint (no flash). */
    public static function themeScript(string $nonce): string
    {
        return '<script nonce="' . self::e($nonce) . '">(function(){try{var p=localStorage.getItem("m2-theme")||"system";'
            . 'var d=p==="dark"||(p==="system"&&matchMedia("(prefers-color-scheme: dark)").matches);'
            . 'document.documentElement.dataset.theme=d?"dark":"light"}catch(e){document.documentElement.dataset.theme="light"}})();</script>';
    }
}
