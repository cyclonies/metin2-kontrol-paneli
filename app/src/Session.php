<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;
use M2\Http\Request;

final class Session
{
    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.sid_length', '48');
        ini_set('session.sid_bits_per_character', '6');
        ini_set('session.gc_maxlifetime', (string) (int) Config::get('session.absolute_lifetime', 43200));
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '200');
        session_save_path(Config::storage('sessions'));
        session_name((string) Config::get('session.name', 'M2SID'));
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => (Request::basePath() ?: '') . '/',
            'secure' => Request::isHttps(),
            'httponly' => true,
            'samesite' => 'Lax', // Lax so the Google sign-in redirect keeps the session
        ]);
        session_start();
    }

    /** Releases the session lock so slow requests (SSH/SFTP) do not block each other. */
    public static function close(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return $_SESSION[$key] ?? $default;
    }

    public static function set(string $key, mixed $value): void
    {
        $_SESSION[$key] = $value;
    }

    public static function forget(string $key): void
    {
        unset($_SESSION[$key]);
    }

    /** New id after privilege changes (login) to prevent session fixation. Keeps the CSRF token. */
    public static function regenerate(): void
    {
        session_regenerate_id(true);
    }

    public static function destroy(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'],
                'httponly' => true, 'samesite' => $p['samesite'] ?? 'Lax',
            ]);
            session_destroy();
        }
    }

    public static function csrfToken(): string
    {
        if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
            $_SESSION['csrf'] = Crypto::token(32);
        }
        return $_SESSION['csrf'];
    }

    /** Every state-changing request must echo the token in X-CSRF-Token and come from our origin. */
    public static function verifyCsrf(): void
    {
        $sent = Request::header('X-CSRF-Token') ?? '';
        $known = $_SESSION['csrf'] ?? '';
        if (!is_string($known) || $known === '' || !hash_equals($known, $sent)) {
            // 403, not 419: Apache turns unknown status codes into 500.
            throw new ApiError('Oturum doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.', 403, 'csrf');
        }
        $origin = Request::header('Origin');
        if ($origin !== null && $origin !== '' && $origin !== 'null') {
            $originHost = parse_url($origin, PHP_URL_HOST) . (parse_url($origin, PHP_URL_PORT) ? ':' . parse_url($origin, PHP_URL_PORT) : '');
            if (strcasecmp($originHost, Request::host()) !== 0) {
                throw new ApiError('İstek kaynağı doğrulanamadı.', 403, 'bad_origin');
            }
        } elseif ($referer = Request::header('Referer')) {
            $refererHost = parse_url($referer, PHP_URL_HOST) . (parse_url($referer, PHP_URL_PORT) ? ':' . parse_url($referer, PHP_URL_PORT) : '');
            if (strcasecmp($refererHost, Request::host()) !== 0) {
                throw new ApiError('İstek kaynağı doğrulanamadı.', 403, 'bad_origin');
            }
        }
    }
}
