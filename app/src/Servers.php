<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;
use M2\Http\Input;
use phpseclib3\Crypt\PublicKeyLoader;
use Throwable;

final class Servers
{
    public static function current(): array
    {
        $s = Db::one('SELECT * FROM servers ORDER BY id LIMIT 1');
        if ($s !== null) {
            return $s;
        }
        $now = time();
        Db::insert('servers', [
            'name' => 'm2srv-01',
            'profile' => json_encode(Profile::DEFAULT, JSON_UNESCAPED_SLASHES),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        return Db::one('SELECT * FROM servers ORDER BY id LIMIT 1');
    }

    public static function profile(array $server): array
    {
        $raw = json_decode((string) ($server['profile'] ?? ''), true);
        return Profile::normalize(is_array($raw) ? $raw : [], false);
    }

    /**
     * Where the saved layout came from: 'default' (never set — auto-detect may fill it), 'auto'
     * (filled by auto-detect) or 'manual' (saved by a person; never overwritten automatically).
     * Rows saved before this flag existed count as manual when they differ from the defaults.
     */
    public static function profileSource(array $server): string
    {
        $raw = json_decode((string) ($server['profile'] ?? ''), true);
        $src = is_array($raw) ? ($raw['source'] ?? null) : null;
        if (in_array($src, ['default', 'auto', 'manual'], true)) {
            return $src;
        }
        return self::profile($server) == Profile::DEFAULT ? 'default' : 'manual';
    }

    public static function configured(array $s): bool
    {
        return $s['host'] !== '' && $s['username'] !== '' && !empty($s['secret_enc']);
    }

    /** Everything the browser may know about the server (no secrets). */
    public static function view(array $s, bool $withConnection = true): array
    {
        $p = self::profile($s);
        $out = [
            'id' => (int) $s['id'],
            'name' => $s['name'],
            'configured' => self::configured($s),
            'profile' => $p + ['template' => Profile::template($p)],
            'profile_source' => self::profileSource($s),
            'tokens' => Profile::tokens($p),
            'cores' => Profile::cores($p),
        ];
        if ($withConnection) {
            $out['connection'] = [
                'host' => $s['host'],
                'port' => (int) $s['port'],
                'username' => $s['username'],
                'auth_type' => $s['auth_type'],
                'has_secret' => !empty($s['secret_enc']),
                'has_passphrase' => !empty($s['passphrase_enc']),
                'host_key' => $s['host_key'],
            ];
        } else {
            $out['connection'] = ['host' => $s['host'], 'port' => (int) $s['port'], 'username' => $s['username']];
        }
        return $out;
    }

    /**
     * Saves connection details. An empty secret keeps the stored one. Changing host/port forgets
     * the trusted host key so the next connection records the new server's key.
     */
    public static function saveConnection(Input $in, ?array $actor): array
    {
        $s = self::current();
        $name = $in->str('name', 1, 60, 'Sunucu adı', $s['name']);
        $host = $in->str('host', 1, 255, 'Sunucu adresi');
        if (!filter_var($host, FILTER_VALIDATE_IP) && !preg_match('/^(?=.{1,253}$)([A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)(\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*$/', $host)) {
            throw ApiError::validation('host', 'Geçerli bir IP adresi veya alan adı girin.');
        }
        $port = $in->int('port', 1, 65535, 'Port', 22);
        $username = $in->str('username', 1, 64, 'Kullanıcı');
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_.-]{0,63}$/', $username)) {
            throw ApiError::validation('username', 'Geçersiz SSH kullanıcı adı.');
        }
        $type = $in->enum('auth_type', ['key', 'password'], 'Kimlik doğrulama');
        $secret = $in->any('secret', 64 * 1024, $type === 'key' ? 'Özel anahtar' : 'Şifre');
        $passphrase = $in->any('passphrase', 1024, 'Anahtar parolası');

        $data = ['name' => $name, 'host' => $host, 'port' => $port, 'username' => $username, 'auth_type' => $type, 'updated_at' => time()];
        $typeChanged = $type !== $s['auth_type'];

        if ($secret !== '') {
            if ($type === 'key') {
                $secret = trim(str_replace("\r\n", "\n", $secret)) . "\n";
                try {
                    PublicKeyLoader::load($secret, $passphrase !== '' ? $passphrase : false);
                } catch (Throwable) {
                    throw ApiError::validation('secret', 'Özel anahtar okunamadı. OpenSSH/PEM/PuTTY (.ppk) biçiminde olmalı; parolalıysa parolayı da girin.');
                }
                $data['passphrase_enc'] = $passphrase !== '' ? Crypto::encrypt($passphrase) : null;
            } else {
                $data['passphrase_enc'] = null;
            }
            $data['secret_enc'] = Crypto::encrypt($secret);
        } elseif ($typeChanged || empty($s['secret_enc'])) {
            throw ApiError::validation('secret', $type === 'key' ? 'Özel anahtarı yapıştırın.' : 'SSH şifresini girin.');
        } elseif ($type === 'key' && $passphrase !== '') {
            $data['passphrase_enc'] = Crypto::encrypt($passphrase);
        }
        if ($host !== $s['host'] || $port !== (int) $s['port']) {
            $data['host_key'] = null;
        }
        Db::update('servers', $data, 'id = ?', [$s['id']]);
        Audit::log('server.connection', $actor, "$username@$host:$port", ['auth' => $type, 'secret_changed' => $secret !== '']);
        return self::current();
    }

    public static function saveProfile(array $input, ?array $actor, string $source = 'manual'): array
    {
        $s = self::current();
        $p = Profile::normalize($input, true);
        $stored = $p + ['source' => in_array($source, ['auto', 'manual'], true) ? $source : 'manual'];
        Db::update('servers', ['profile' => json_encode($stored, JSON_UNESCAPED_SLASHES), 'updated_at' => time()], 'id = ?', [$s['id']]);
        Audit::log($source === 'auto' ? 'server.profile_auto' : 'server.profile', $actor, $p['root'], ['template' => Profile::template($p), 'check' => $p['check']]);
        return self::current();
    }

    public static function trustHostKey(int $id, string $fingerprint, ?array $actor): void
    {
        Db::update('servers', ['host_key' => $fingerprint, 'updated_at' => time()], 'id = ?', [$id]);
        Audit::log('server.host_key_trusted', $actor, $fingerprint);
    }

    /** @return array{0: string, 1: ?string} [secret, passphrase] */
    public static function credentials(array $s): array
    {
        return [(string) Crypto::decrypt($s['secret_enc']), Crypto::decrypt($s['passphrase_enc'])];
    }
}
