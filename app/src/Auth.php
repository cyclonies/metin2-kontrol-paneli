<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;
use M2\Http\Request;

final class Auth
{
    /** Verified against when the user does not exist, so response time does not reveal valid usernames. */
    private const DUMMY_HASH = '$argon2id$v=19$m=65536,t=4,p=1$T09QUGY5RUZoQzJCVmIuNw$yT4OdLwhrAvsbqLHO2vgYbmsmwaJpPxyB+9A8wLDd0w';

    private const MAX_USER_FAILURES = 5;      // then the account is locked for LOCK_MINUTES
    private const LOCK_MINUTES = 15;
    private const MAX_IP_FAILURES = 20;       // per IP within IP_WINDOW
    private const IP_WINDOW = 900;
    private const PENDING_TTL = 300;          // seconds to enter the 2FA code
    private const PENDING_TRIES = 5;

    private static array|false|null $user = null;

    /* ------------------------------------------------------------------ current user */

    public static function user(): ?array
    {
        if (self::$user !== null) {
            return self::$user ?: null;
        }
        $uid = Session::get('uid');
        if (!is_int($uid)) {
            self::$user = false;
            return null;
        }
        $u = Users::find($uid);
        $now = time();
        $idle = max(5, (int) Settings::get('session_timeout_min')) * 60;
        $absolute = (int) Config::get('session.absolute_lifetime', 43200);
        $valid = $u !== null
            && (bool) $u['is_active']
            && (int) $u['session_epoch'] === Session::get('epoch')
            && $now - (int) Session::get('auth_at', 0) <= $absolute
            && $now - (int) Session::get('seen_at', 0) <= $idle;
        if (!$valid) {
            self::forgetLogin();
            self::$user = false;
            return null;
        }
        // Background polling (status, logs) must not keep an idle session alive.
        if (Request::header('X-M2-Passive') !== '1' && $now - (int) Session::get('seen_at', 0) >= 15) {
            Session::set('seen_at', $now);
        }
        return self::$user = $u;
    }

    /** What the user must do before using the panel: 'password', '2fa' or null. */
    public static function restriction(array $u): ?string
    {
        if ((bool) $u['must_change_password']) {
            return 'password';
        }
        if ((bool) Settings::get('require_2fa') && !(bool) $u['totp_enabled']) {
            return '2fa';
        }
        return null;
    }

    public static function require(?string $perm = null, bool $allowRestricted = false): array
    {
        $u = self::user() ?? throw new ApiError('Oturumunuz sona erdi. Lütfen tekrar giriş yapın.', 401, 'unauthenticated');
        if (!$allowRestricted && ($r = self::restriction($u)) !== null) {
            $msg = $r === 'password' ? 'Devam etmeden önce şifrenizi değiştirmelisiniz.' : 'Devam etmeden önce iki adımlı doğrulamayı açmalısınız.';
            throw new ApiError($msg, 403, 'restricted', ['restriction' => $r]);
        }
        if ($perm !== null && !Users::can($u, $perm)) {
            throw ApiError::forbidden();
        }
        return $u;
    }

    /* ------------------------------------------------------------------ password login */

    public static function login(string $login, string $password): array
    {
        $ip = Request::ip();
        self::throttleIp($ip);

        $user = Users::findByLogin($login);
        $hash = $user['password_hash'] ?? null;
        $ok = password_verify($password, $hash ?? self::DUMMY_HASH);

        if ($user !== null && $user['locked_until'] !== null && (int) $user['locked_until'] > time()) {
            self::recordAttempt($ip, $login, false);
            $min = (int) ceil(((int) $user['locked_until'] - time()) / 60);
            throw new ApiError("Çok fazla hatalı deneme nedeniyle hesap kilitlendi. $min dakika sonra tekrar deneyin.", 423, 'locked');
        }
        if ($user === null || $hash === null || !$ok) {
            self::recordAttempt($ip, $login, false);
            if ($user !== null) {
                self::registerFailure($user);
            }
            throw new ApiError('Kullanıcı adı veya şifre hatalı.', 401, 'invalid_credentials');
        }
        if (!(bool) $user['is_active']) {
            self::recordAttempt($ip, $login, false);
            throw new ApiError('Hesabınız devre dışı bırakılmış. Yöneticinizle iletişime geçin.', 403, 'inactive');
        }
        if (password_needs_rehash($hash, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT)) {
            Db::exec('UPDATE users SET password_hash = ? WHERE id = ?', [Users::hashPassword($password), $user['id']]);
        }
        self::recordAttempt($ip, $login, true);
        return self::afterPrimaryFactor($user, 'password');
    }

    /** Password or Google verified; continue with 2FA when it is enabled. */
    public static function afterPrimaryFactor(array $user, string $method): array
    {
        if ((bool) $user['totp_enabled']) {
            Session::regenerate();
            Session::set('pending', [
                'uid' => (int) $user['id'],
                'epoch' => (int) $user['session_epoch'],
                'method' => $method,
                'at' => time(),
                'tries' => 0,
            ]);
            return ['next' => 'totp'];
        }
        self::complete($user, $method);
        return ['next' => 'done'];
    }

    public static function pendingUser(): ?array
    {
        $p = Session::get('pending');
        if (!is_array($p) || time() - (int) $p['at'] > self::PENDING_TTL) {
            return null;
        }
        return $p;
    }

    /** Second step: 6-digit authenticator code or a one-time recovery code. */
    public static function verifySecondFactor(string $code): array
    {
        $p = self::pendingUser();
        if ($p === null) {
            Session::forget('pending');
            throw new ApiError('Doğrulama süresi doldu. Lütfen tekrar giriş yapın.', 401, 'two_factor_expired');
        }
        $user = Users::find((int) $p['uid']);
        if ($user === null || !(bool) $user['is_active'] || (int) $user['session_epoch'] !== (int) $p['epoch'] || !(bool) $user['totp_enabled']) {
            Session::forget('pending');
            throw new ApiError('Doğrulama geçersiz. Lütfen tekrar giriş yapın.', 401, 'two_factor_expired');
        }
        $ip = Request::ip();
        self::throttleIp($ip);
        $p['tries']++;
        Session::set('pending', $p);
        if ($p['tries'] > self::PENDING_TRIES) {
            Session::forget('pending');
            throw new ApiError('Çok fazla hatalı kod girildi. Lütfen tekrar giriş yapın.', 429, 'too_many_attempts');
        }

        $code = trim($code);
        $usedRecovery = false;
        if (preg_match('/^\d{3}\s?\d{3}$/', $code)) {
            $secret = Crypto::decrypt($user['totp_secret']) ?? '';
            $step = Totp::verify($secret, $code, (int) $user['totp_last_step']);
            if ($step === null) {
                self::recordAttempt($ip, $user['username'], false);
                throw new ApiError('Kod hatalı veya süresi geçmiş. Uygulamadaki güncel kodu girin.', 401, 'invalid_code');
            }
            Db::exec('UPDATE users SET totp_last_step = ? WHERE id = ?', [$step, $user['id']]);
        } else {
            if (!self::consumeRecoveryCode($user, $code)) {
                self::recordAttempt($ip, $user['username'], false);
                throw new ApiError('Kod hatalı. 6 haneli kodu veya yedek kodlarınızdan birini girin.', 401, 'invalid_code');
            }
            $usedRecovery = true;
        }
        self::recordAttempt($ip, $user['username'], true);
        self::complete($user, $p['method'] . '+2fa');
        $left = $usedRecovery ? count(json_decode((string) Db::value('SELECT recovery_codes FROM users WHERE id = ?', [$user['id']]), true) ?: []) : null;
        return ['next' => 'done', 'recovery_codes_left' => $left];
    }

    private static function consumeRecoveryCode(array $user, string $code): bool
    {
        $normalized = strtolower(preg_replace('/[^a-z0-9]/i', '', $code) ?? '');
        if (strlen($normalized) !== 10) {
            return false;
        }
        $normalized = substr($normalized, 0, 5) . '-' . substr($normalized, 5);
        $hash = Crypto::hash($normalized);
        return (bool) Db::tx(function () use ($user, $hash) {
            $codes = json_decode((string) Db::value('SELECT recovery_codes FROM users WHERE id = ? FOR UPDATE', [$user['id']]), true) ?: [];
            $idx = array_search($hash, $codes, true);
            if ($idx === false) {
                return false;
            }
            array_splice($codes, (int) $idx, 1);
            Db::exec('UPDATE users SET recovery_codes = ? WHERE id = ?', [json_encode($codes), $user['id']]);
            Audit::log('auth.recovery_code_used', $user, null, ['left' => count($codes)]);
            return true;
        });
    }

    public static function complete(array $user, string $method): void
    {
        Session::regenerate();
        Session::forget('pending');
        $now = time();
        Session::set('uid', (int) $user['id']);
        Session::set('epoch', (int) $user['session_epoch']);
        Session::set('auth_at', $now);
        Session::set('seen_at', $now);
        Session::set('method', $method);
        Users::touchLogin((int) $user['id']);
        self::$user = null;
        Audit::log('auth.login', $user, null, ['method' => $method, 'ua' => Request::userAgent()]);
    }

    /** After the user changed their own password: other sessions die, this one stays. */
    public static function refreshEpoch(int $uid): void
    {
        Session::regenerate();
        Session::set('epoch', (int) Db::value('SELECT session_epoch FROM users WHERE id = ?', [$uid]));
        self::$user = null;
    }

    public static function logout(): void
    {
        $u = self::user();
        if ($u !== null) {
            Audit::log('auth.logout', $u);
        }
        Session::destroy();
        self::$user = false;
    }

    private static function forgetLogin(): void
    {
        foreach (['uid', 'epoch', 'auth_at', 'seen_at', 'method'] as $k) {
            Session::forget($k);
        }
    }

    /* ------------------------------------------------------------------ brute-force protection */

    private static function throttleIp(string $ip): void
    {
        $failures = (int) Db::value(
            'SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND success = 0 AND created_at > ?',
            [$ip, time() - self::IP_WINDOW]
        );
        if ($failures >= self::MAX_IP_FAILURES) {
            throw new ApiError('Bu IP adresinden çok fazla hatalı deneme yapıldı. 15 dakika sonra tekrar deneyin.', 429, 'too_many_attempts');
        }
    }

    private static function registerFailure(array $user): void
    {
        $failures = (int) $user['failed_logins'] + 1;
        $lockUntil = $failures >= self::MAX_USER_FAILURES ? time() + self::LOCK_MINUTES * 60 : null;
        Db::exec(
            'UPDATE users SET failed_logins = ?, locked_until = ? WHERE id = ?',
            [$lockUntil ? 0 : $failures, $lockUntil, $user['id']]
        );
        if ($lockUntil) {
            Audit::log('auth.locked', $user, null, ['minutes' => self::LOCK_MINUTES]);
        }
    }

    private static function recordAttempt(string $ip, string $login, bool $success): void
    {
        Db::insert('login_attempts', [
            'ip' => $ip,
            'username' => mb_substr($login, 0, 190),
            'success' => $success ? 1 : 0,
            'created_at' => time(),
        ]);
        if (random_int(1, 100) === 1) {
            Db::exec('DELETE FROM login_attempts WHERE created_at < ?', [time() - 30 * 86400]);
        }
    }
}
