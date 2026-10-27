<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use RuntimeException;

final class Crypto
{
    private static array $keys = [];

    /** 32-byte key stored base64 in storage/<file>; created on first use. */
    public static function key(string $file = 'app.key'): string
    {
        if (isset(self::$keys[$file])) {
            return self::$keys[$file];
        }
        $path = Config::storage($file);
        if (!is_file($path)) {
            $key = random_bytes(32);
            $oldUmask = umask(0077);
            try {
                $content = base64_encode($key) . "\n";
                $fp = @fopen($path, 'xb');
                if ($fp === false) {
                    if (is_file($path)) {
                        return self::key($file);
                    }
                    throw new RuntimeException("Key file cannot be created: $file");
                }
                fwrite($fp, $content);
                fflush($fp);
                fclose($fp);
                @chmod($path, 0600);
            } finally {
                umask($oldUmask);
            }
        } else {
            $key = base64_decode(trim((string) file_get_contents($path)), true);
            if ($key === false || strlen($key) !== 32) {
                throw new RuntimeException("Key file is corrupt: $file");
            }
        }
        return self::$keys[$file] = $key;
    }

    /** Encrypts secrets at rest (SSH keys, passwords, TOTP secrets). */
    public static function encrypt(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return 'v1:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, self::key()));
    }

    public static function decrypt(?string $encoded): ?string
    {
        if ($encoded === null || $encoded === '') {
            return null;
        }
        if (!str_starts_with($encoded, 'v1:')) {
            throw new RuntimeException('Unknown ciphertext format.');
        }
        $raw = base64_decode(substr($encoded, 3), true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new RuntimeException('Ciphertext is corrupt.');
        }
        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            self::key()
        );
        if ($plain === false) {
            throw new RuntimeException('Encrypted data cannot be read (storage/app.key may have changed).');
        }
        return $plain;
    }

    /** URL-safe random token. */
    public static function token(int $bytes = 32): string
    {
        return self::b64url(random_bytes($bytes));
    }

    public static function b64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function b64urlDecode(string $data): string|false
    {
        $data = strtr($data, '-_', '+/');
        return base64_decode($data . str_repeat('=', (4 - strlen($data) % 4) % 4), true);
    }

    /** Keyed hash for values we only need to compare (recovery codes). */
    public static function hash(string $value): string
    {
        return hash_hmac('sha256', $value, self::key());
    }
}
