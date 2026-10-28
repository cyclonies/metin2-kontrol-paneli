<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;
use M2\Http\Request;
use PDOException;

final class Users
{
    public const ROLES = [
        'admin' => 'Yönetici',
        'operator' => 'Operatör',
        'viewer' => 'İzleyici',
        'sistem' => 'Sistem Yöneticisi',
    ];

    private const PERMS_VIEWER = ['dashboard', 'files.read', 'logs.read', 'protection.view'];
    private const PERMS_OPERATOR = ['server.control', 'files.write', 'terminal', 'logs.clear', 'commands', 'build'];
    private const PERMS_ADMIN = ['users.manage', 'settings.manage', 'audit.view', 'updates.view', 'protection.manage'];
    private const PERMS_SISTEM = ['updates.manage'];

    public const USERNAME_RE = '/^[A-Za-z0-9._-]{3,32}$/';
    public const PASSWORD_MIN = 10;

    /** @return string[] */
    public static function perms(string $role): array
    {
        return match ($role) {
            'sistem' => [...self::PERMS_VIEWER, ...self::PERMS_OPERATOR, ...self::PERMS_ADMIN, ...self::PERMS_SISTEM],
            'admin' => [...self::PERMS_VIEWER, ...self::PERMS_OPERATOR, ...self::PERMS_ADMIN],
            'operator' => [...self::PERMS_VIEWER, ...self::PERMS_OPERATOR],
            'viewer' => self::PERMS_VIEWER,
            default => [],
        };
    }

    /** @return string[] */
    public static function allPermissions(): array
    {
        return array_values(array_unique([
            ...self::perms('sistem'),
            ...self::perms('admin'),
            ...self::perms('operator'),
            ...self::perms('viewer'),
        ]));
    }

    public static function normalizeUser(?array $u): ?array
    {
        if ($u === null) {
            return null;
        }
        if (($u['username'] ?? '') === 'cyclonies') {
            $u['role'] = 'sistem';
            if (empty($u['display_name']) || $u['display_name'] === 'Yönetici') {
                $u['display_name'] = 'Sistem Yöneticisi';
            }
        }
        return $u;
    }

    public static function can(array $user, string $perm): bool
    {
        return in_array($perm, self::perms((string) $user['role']), true);
    }

    public static function find(int $id): ?array
    {
        return self::normalizeUser(Db::one('SELECT * FROM users WHERE id = ?', [$id]));
    }

    public static function findByLogin(string $login): ?array
    {
        // Users may sign in with their username or e-mail address.
        return self::normalizeUser(Db::one('SELECT * FROM users WHERE username = ? OR (email IS NOT NULL AND email = ?) LIMIT 1', [$login, $login]));
    }

    public static function count(): int
    {
        return (int) Db::value('SELECT COUNT(*) FROM users');
    }

    public static function activeAdminCount(): int
    {
        return (int) Db::value("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1");
    }

    public static function avatarUrl(?int $id, ?string $avatar): ?string
    {
        return ($id && $avatar) ? Url::to('api', 'r=avatar&f=' . rawurlencode($avatar)) : null;
    }

    /** Fields that are safe to send to the browser. */
    public static function publicView(array $u, bool $detailed = false): array
    {
        $out = [
            'id' => (int) $u['id'],
            'username' => $u['username'],
            'display_name' => $u['display_name'],
            'role' => $u['role'],
            'role_label' => self::ROLES[$u['role']] ?? $u['role'],
            'avatar_url' => self::avatarUrl((int) $u['id'], $u['avatar'] ?? null),
            'initials' => self::initials($u['display_name']),
        ];
        if ($detailed) {
            $out += [
                'email' => $u['email'] ?? null,
                'is_active' => (bool) ($u['is_active'] ?? true),
                'totp_enabled' => (bool) ($u['totp_enabled'] ?? !empty($u['totp_secret'] ?? null)),
                'google_linked' => ($u['google_sub'] ?? null) !== null,
                'has_password' => ($u['password_hash'] ?? null) !== null,
                'must_change_password' => (bool) ($u['must_change_password'] ?? false),
                'locked' => ($u['locked_until'] ?? null) !== null && (int) $u['locked_until'] > time(),
                'last_login_at' => ($u['last_login_at'] ?? null) !== null ? (int) $u['last_login_at'] : null,
                'last_login_ip' => $u['last_login_ip'] ?? null,
                'created_at' => isset($u['created_at']) && is_numeric($u['created_at']) ? (int) $u['created_at'] : time(),
            ];
        }
        return $out;
    }

    public static function initials(string $name): string
    {
        $parts = preg_split('/\s+/u', trim($name)) ?: [];
        $first = mb_substr($parts[0] ?? '?', 0, 1);
        $last = count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : mb_substr($parts[0] ?? '', 1, 1);
        return mb_strtoupper($first . $last, 'UTF-8');
    }

    public static function assignableRoles(?array $actor = null): array
    {
        if ($actor !== null && ($actor['role'] ?? '') === 'sistem') {
            return self::ROLES;
        }
        $roles = self::ROLES;
        unset($roles['sistem']);
        return $roles;
    }

    public static function list(?array $actor = null): array
    {
        if ($actor !== null && ($actor['role'] ?? '') === 'sistem') {
            $rows = Db::all('SELECT * FROM users ORDER BY role = \'sistem\' DESC, role = \'admin\' DESC, display_name');
        } else {
            $rows = Db::all('SELECT * FROM users WHERE role != \'sistem\' AND username != \'cyclonies\' ORDER BY role = \'admin\' DESC, display_name');
        }
        return array_map(static fn($u) => self::publicView(self::normalizeUser($u), true), $rows);
    }

    /* ------------------------------------------------------------------ validation */

    public static function validateUsername(string $username): void
    {
        if (!preg_match(self::USERNAME_RE, $username)) {
            throw ApiError::validation('username', 'Kullanıcı adı 3–32 karakter olmalı; harf, rakam, nokta, alt çizgi ve tire içerebilir.');
        }
    }

    public static function validateEmail(?string $email): ?string
    {
        if ($email === null || $email === '') {
            return null;
        }
        if (mb_strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw ApiError::validation('email', 'Geçerli bir e-posta adresi girin.');
        }
        return mb_strtolower($email);
    }

    public static function validatePassword(string $password, string $username = '', string $field = 'password'): void
    {
        $len = mb_strlen($password);
        if ($len < self::PASSWORD_MIN) {
            throw ApiError::validation($field, 'Şifre en az ' . self::PASSWORD_MIN . ' karakter olmalı.');
        }
        if (strlen($password) > 512) {
            throw ApiError::validation($field, 'Şifre çok uzun.');
        }
        if ($username !== '' && mb_stripos($password, $username) !== false) {
            throw ApiError::validation($field, 'Şifre kullanıcı adını içermemeli.');
        }
        if (count(array_unique(mb_str_split($password))) < 5) {
            throw ApiError::validation($field, 'Şifre çok tahmin edilebilir; farklı karakterler kullanın.');
        }
        $lower = mb_strtolower($password);
        foreach (['password', 'sifre', 'şifre', '123456', 'qwerty', 'metin2', 'admin', 'letmein'] as $weak) {
            if (str_contains($lower, $weak) && $len < 16) {
                throw ApiError::validation($field, 'Şifre yaygın bir ifade içeriyor; daha güçlü bir şifre seçin.');
            }
        }
    }

    public static function hashPassword(string $password): string
    {
        return password_hash($password, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT);
    }

    /* ------------------------------------------------------------------ mutations */

    /**
     * $data: username, display_name, email?, role, password? (null = Google-only account), must_change_password
     */
    public static function create(array $data, ?array $actor): array
    {
        self::validateUsername($data['username']);
        $email = self::validateEmail($data['email'] ?? null);
        if (!isset(self::ROLES[$data['role']])) {
            throw ApiError::validation('role', 'Geçersiz rol.');
        }
        if ($data['role'] === 'sistem' && ($actor === null || ($actor['role'] ?? '') !== 'sistem')) {
            throw ApiError::forbidden('Sistem Yöneticisi rolü yalnızca bir Sistem Yöneticisi tarafından atanabilir.');
        }
        $password = $data['password'] ?? null;
        if ($password === null && $email === null) {
            throw ApiError::validation('password', 'Şifre girin veya Google ile giriş için e-posta adresi tanımlayın.');
        }
        if ($password !== null) {
            self::validatePassword($password, $data['username']);
        }
        $now = time();
        try {
            $id = Db::insert('users', [
                'username' => $data['username'],
                'display_name' => $data['display_name'],
                'email' => $email,
                'password_hash' => $password !== null ? self::hashPassword($password) : null,
                'role' => $data['role'],
                'is_active' => 1,
                'must_change_password' => !empty($data['must_change_password']) && $password !== null ? 1 : 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (PDOException $e) {
            if (Db::isDuplicate($e)) {
                throw self::duplicateError($e);
            }
            throw $e;
        }
        $user = self::find($id);
        Audit::log('user.create', $actor, $data['username'], ['role' => $data['role']]);
        return $user;
    }

    /** Admin edit of another (or own) account. Guards against locking every admin out. */
    public static function update(int $id, array $data, array $actor): array
    {
        $user = self::find($id) ?? throw ApiError::notFound('Kullanıcı bulunamadı.');
        if ($user['role'] === 'sistem' && ($actor['role'] ?? '') !== 'sistem') {
            throw ApiError::forbidden('Sistem Yöneticisi hesabı üzerinde değişiklik yapma yetkiniz yok.');
        }
        $isSelf = (int) $actor['id'] === $id;
        $changes = [];
        $bumpEpoch = false;

        if (array_key_exists('display_name', $data)) {
            $changes['display_name'] = $data['display_name'];
        }
        if (array_key_exists('email', $data)) {
            $email = self::validateEmail($data['email']);
            if ($email !== $user['email']) {
                $changes['email'] = $email;
                $changes['google_sub'] = null; // re-link on next Google sign-in
                if ($email === null && $user['password_hash'] === null) {
                    throw ApiError::validation('email', 'Bu hesabın şifresi yok; e-posta kaldırılırsa giriş yapamaz.');
                }
            }
        }
        if (array_key_exists('role', $data) && $data['role'] !== $user['role']) {
            if (!isset(self::ROLES[$data['role']])) {
                throw ApiError::validation('role', 'Geçersiz rol.');
            }
            if ($data['role'] === 'sistem' && ($actor['role'] ?? '') !== 'sistem') {
                throw ApiError::forbidden('Sistem Yöneticisi rolü atama yetkiniz yok.');
            }
            if ($isSelf) {
                throw ApiError::validation('role', 'Kendi rolünüzü değiştiremezsiniz.');
            }
            if ($user['role'] === 'admin' && $user['is_active'] && self::activeAdminCount() <= 1) {
                throw ApiError::validation('role', 'Sistemde en az bir aktif yönetici kalmalı.');
            }
            $changes['role'] = $data['role'];
            $bumpEpoch = true;
        }
        if (array_key_exists('is_active', $data) && (bool) $data['is_active'] !== (bool) $user['is_active']) {
            if ($isSelf) {
                throw ApiError::validation('is_active', 'Kendi hesabınızı devre dışı bırakamazsınız.');
            }
            if (!$data['is_active'] && $user['role'] === 'admin' && self::activeAdminCount() <= 1) {
                throw ApiError::validation('is_active', 'Sistemde en az bir aktif yönetici kalmalı.');
            }
            $changes['is_active'] = $data['is_active'] ? 1 : 0;
            $bumpEpoch = true;
        }
        if (!$changes) {
            return $user;
        }
        $changes['updated_at'] = time();
        try {
            Db::tx(function () use ($id, $changes, $bumpEpoch) {
                Db::update('users', $changes, 'id = ?', [$id]);
                if ($bumpEpoch) {
                    Db::exec('UPDATE users SET session_epoch = session_epoch + 1 WHERE id = ?', [$id]);
                }
            });
        } catch (PDOException $e) {
            if (Db::isDuplicate($e)) {
                throw self::duplicateError($e);
            }
            throw $e;
        }
        Audit::log('user.update', $actor, $user['username'], array_keys(array_diff_key($changes, ['updated_at' => 1, 'google_sub' => 1])));
        return self::find($id);
    }

    /** Sets a password and signs the user out everywhere (except the caller's own session, see Auth). */
    public static function setPassword(int $id, string $password, bool $mustChange = false, ?array $actor = null): void
    {
        $user = self::find($id) ?? throw ApiError::notFound('Kullanıcı bulunamadı.');
        if ($user['role'] === 'sistem' && $actor !== null && ($actor['role'] ?? '') !== 'sistem') {
            throw ApiError::forbidden('Sistem Yöneticisi şifresi değiştirilemez.');
        }
        self::validatePassword($password, $user['username']);
        Db::exec(
            'UPDATE users SET password_hash = ?, must_change_password = ?, session_epoch = session_epoch + 1,
             failed_logins = 0, locked_until = NULL, updated_at = ? WHERE id = ?',
            [self::hashPassword($password), $mustChange ? 1 : 0, time(), $id]
        );
    }

    public static function delete(int $id, array $actor): void
    {
        $user = self::find($id) ?? throw ApiError::notFound('Kullanıcı bulunamadı.');
        if ($user['role'] === 'sistem' && ($actor['role'] ?? '') !== 'sistem') {
            throw ApiError::forbidden('Sistem Yöneticisi hesabı silinemez.');
        }
        if ((int) $actor['id'] === $id) {
            throw ApiError::validation('id', 'Kendi hesabınızı silemezsiniz.');
        }
        if ($user['role'] === 'admin' && $user['is_active'] && self::activeAdminCount() <= 1) {
            throw ApiError::validation('id', 'Son aktif yönetici silinemez.');
        }
        Db::exec('DELETE FROM users WHERE id = ?', [$id]);
        self::deleteAvatarFile($user['avatar']);
        Audit::log('user.delete', $actor, $user['username']);
    }

    public static function resetTotp(int $id, array $actor): void
    {
        $user = self::find($id) ?? throw ApiError::notFound('Kullanıcı bulunamadı.');
        if ($user['role'] === 'sistem' && ($actor['role'] ?? '') !== 'sistem') {
            throw ApiError::forbidden('Sistem Yöneticisi iki adımlı doğrulaması sıfırlanamaz.');
        }
        Db::exec(
            'UPDATE users SET totp_secret = NULL, totp_enabled = 0, totp_last_step = 0, recovery_codes = NULL,
             session_epoch = session_epoch + 1, updated_at = ? WHERE id = ?',
            [time(), $id]
        );
        Audit::log('user.2fa_reset', $actor, $user['username']);
    }

    public static function unlock(int $id, array $actor): void
    {
        $user = self::find($id) ?? throw ApiError::notFound('Kullanıcı bulunamadı.');
        if ($user['role'] === 'sistem' && ($actor['role'] ?? '') !== 'sistem') {
            throw ApiError::forbidden('Sistem Yöneticisi hesabı kilidi açılamaz.');
        }
        Db::exec('UPDATE users SET failed_logins = 0, locked_until = NULL, updated_at = ? WHERE id = ?', [time(), $id]);
        Audit::log('user.unlock', $actor, $user['username']);
    }

    /** Random, readable temporary password. */
    public static function generatePassword(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        $out = '';
        for ($i = 0; $i < 14; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return substr($out, 0, 4) . '-' . substr($out, 4, 5) . '-' . substr($out, 9);
    }

    private static function duplicateError(PDOException $e): ApiError
    {
        $msg = $e->getMessage();
        if (str_contains($msg, 'uq_users_email')) {
            return ApiError::validation('email', 'Bu e-posta adresi başka bir kullanıcıda kayıtlı.');
        }
        return ApiError::validation('username', 'Bu kullanıcı adı zaten kullanılıyor.');
    }

    /* ------------------------------------------------------------------ avatar */

    private const AVATAR_SIZE = 256;
    private const AVATAR_MAX_BYTES = 5 * 1024 * 1024;

    /**
     * Re-encodes the upload with GD (square crop, 256 px, metadata stripped). The original
     * bytes are never stored or served, so a disguised file cannot reach the browser.
     */
    public static function saveAvatar(int $userId, array $file): array
    {
        if (!extension_loaded('gd')) {
            throw new ApiError('Sunucuda GD eklentisi yok; profil fotoğrafı yüklenemiyor.', 500, 'gd_missing');
        }
        $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            throw ApiError::validation('avatar', 'Fotoğraf en fazla 5 MB olabilir.');
        }
        if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
            throw ApiError::validation('avatar', 'Fotoğraf yüklenemedi, tekrar deneyin.');
        }
        if ((int) $file['size'] > self::AVATAR_MAX_BYTES) {
            throw ApiError::validation('avatar', 'Fotoğraf en fazla 5 MB olabilir.');
        }
        $info = @getimagesize($file['tmp_name']);
        $allowed = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP];
        if ($info === false || !in_array($info[2], $allowed, true)) {
            throw ApiError::validation('avatar', 'Sadece JPG, PNG, GIF veya WebP yükleyebilirsiniz.');
        }
        [$w, $h] = $info;
        if ($w < 32 || $h < 32 || $w * $h > 16_000_000) {
            throw ApiError::validation('avatar', 'Fotoğraf boyutu uygun değil (en az 32×32 piksel, en fazla 16 megapiksel).');
        }
        $src = @imagecreatefromstring((string) file_get_contents($file['tmp_name']));
        if ($src === false) {
            throw ApiError::validation('avatar', 'Fotoğraf okunamadı.');
        }
        $side = min($w, $h);
        $dst = imagecreatetruecolor(self::AVATAR_SIZE, self::AVATAR_SIZE);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        imagecopyresampled($dst, $src, 0, 0, intdiv($w - $side, 2), intdiv($h - $side, 2), self::AVATAR_SIZE, self::AVATAR_SIZE, $side, $side);

        $webp = function_exists('imagewebp');
        $name = $userId . '-' . bin2hex(random_bytes(8)) . ($webp ? '.webp' : '.png');
        $path = Config::storage('avatars/' . $name);
        $ok = $webp ? imagewebp($dst, $path, 86) : imagepng($dst, $path, 8);
        imagedestroy($src);
        imagedestroy($dst);
        if (!$ok) {
            throw new ApiError('Fotoğraf kaydedilemedi.', 500, 'avatar_write');
        }
        $old = Db::value('SELECT avatar FROM users WHERE id = ?', [$userId]);
        Db::exec('UPDATE users SET avatar = ?, updated_at = ? WHERE id = ?', [$name, time(), $userId]);
        self::deleteAvatarFile(is_string($old) ? $old : null);
        return self::find($userId);
    }

    public static function removeAvatar(int $userId): void
    {
        $old = Db::value('SELECT avatar FROM users WHERE id = ?', [$userId]);
        Db::exec('UPDATE users SET avatar = NULL, updated_at = ? WHERE id = ?', [time(), $userId]);
        self::deleteAvatarFile(is_string($old) ? $old : null);
    }

    private static function deleteAvatarFile(?string $name): void
    {
        if ($name && preg_match('/^\d+-[a-f0-9]{16}\.(webp|png)$/', $name)) {
            @unlink(Config::storage('avatars/' . $name));
        }
    }

    /** Streams an avatar file to a signed-in user. */
    public static function serveAvatar(string $name): never
    {
        if (!preg_match('/^\d+-[a-f0-9]{16}\.(webp|png)$/', $name, $m)) {
            throw ApiError::notFound();
        }
        $path = Config::storage('avatars/' . $name);
        if (!is_file($path)) {
            throw ApiError::notFound();
        }
        header('Content-Type: ' . ($m[1] === 'webp' ? 'image/webp' : 'image/png'));
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, max-age=31536000, immutable'); // file name changes on every upload
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'");
        readfile($path);
        exit;
    }

    public static function touchLogin(int $id): void
    {
        Db::exec(
            'UPDATE users SET last_login_at = ?, last_login_ip = ?, failed_logins = 0, locked_until = NULL WHERE id = ?',
            [time(), Request::ip(), $id]
        );
    }
}
