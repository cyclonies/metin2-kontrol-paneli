<?php
declare(strict_types=1);

namespace M2\Http;

use M2\Config;

final class Response
{
    public static function securityHeaders(): void
    {
        @header_remove('X-Powered-By');
        // the panel must never appear in Google or any other search engine
        header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet, noimageindex, notranslate');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: same-origin');
        header('Cross-Origin-Opener-Policy: same-origin');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
        if (Request::isHttps()) {
            header('Strict-Transport-Security: max-age=31536000');
        }
    }

    /** CSP for HTML pages: everything (including the live terminal) talks to our own origin only. */
    public static function pageHeaders(string $nonce): void
    {
        self::securityHeaders();
        header('Cache-Control: no-store');
        header("Content-Security-Policy: default-src 'self'; "
            . "script-src 'self' 'nonce-$nonce'; "
            . "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; "
            . "font-src 'self' https://fonts.gstatic.com; "
            . "img-src 'self' data: blob:; "
            . "connect-src 'self'; "
            . "frame-ancestors 'none'; base-uri 'self'; form-action 'self'; object-src 'none'");
    }

    public static function json(array $data, int $status = 200): never
    {
        if (!headers_sent()) {
            self::securityHeaders();
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    public static function redirect(string $url): never
    {
        header('Location: ' . $url, true, 302);
        exit;
    }
}
