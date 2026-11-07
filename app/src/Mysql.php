<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;

/**
 * MySQL login for terminal commands without typing a password. The game's own account is read
 * from the db core's conf.txt (SQL_ACCOUNT = "host db user password port") and written to a
 * private option file (~/.m2panel-my.cnf, mode 600) over SFTP — so the password never appears
 * in the terminal, in shell history or in `ps`. Commands then use --defaults-file.
 *
 * --defaults-extra-file DEĞİL: o seçenek sistemin kendi seçenek dosyalarını (ör. kullanıcının
 * ~/.my.cnf dosyası) da okumaya devam eder. Orada eski/yanlış bir şifre kalmışsa her mysql ve
 * mysqldump çağrısı "Access denied" ile başarısız olur; --defaults-file yalnızca bu dosyayı okur.
 */
final class Mysql
{
    private const FILE = '.m2panel-my.cnf';

    /** @return array{file: string, user: string, source: string} */
    public static function prepare(Ssh $ssh, ?array $actor): array
    {
        $sftp = $ssh->c;
        if (!$sftp instanceof \phpseclib3\Net\SFTP) {
            throw new \LogicException('SFTP connection required');
        }
        $profile = Servers::profile($ssh->server);
        $confPath = Profile::coreDir('db', $profile) . '/conf.txt';
        $conf = $sftp->get($confPath);
        if (!is_string($conf) || $conf === '') {
            throw new ApiError("MySQL bilgisi okunamadı: $confPath bulunamadı. Ayarlar → Dizin yapısı’nda db servisinin yolunu kontrol edin.", 404, 'mysql_conf_missing');
        }
        $login = self::parse($conf);
        if ($login === null) {
            throw new ApiError("$confPath içinde SQL_ACCOUNT / SQL_PLAYER satırı bulunamadı.", 422, 'mysql_conf_invalid');
        }

        $home = rtrim((string) $sftp->realpath('.'), '/');
        if ($home === '') {
            throw new ApiError('Sunucuda ev dizini bulunamadı.', 502, 'mysql_home');
        }
        $file = $home . '/' . self::FILE;
        $lines = ['[client]', 'user=' . self::quote($login['user']), 'password=' . self::quote($login['pass'])];
        if ($login['host'] !== '' && $login['host'] !== 'localhost') {
            $lines[] = 'host=' . self::quote($login['host']);
        }
        if ($login['port'] > 0) {
            $lines[] = 'port=' . $login['port'];
        }
        // create empty → restrict → fill: the password is never readable by others, not even briefly
        if (!$sftp->put($file, '') || !$sftp->chmod(0600, $file) || !$sftp->put($file, implode("\n", $lines) . "\n")) {
            throw new ApiError('MySQL giriş dosyası sunucuya yazılamadı.', 502, 'mysql_write');
        }
        Audit::log('mysql.login_file', $actor, $login['user'] . '@' . ($login['host'] ?: 'localhost'), ['from' => $confPath]);
        return ['file' => $file, 'user' => $login['user'], 'source' => $confPath];
    }

    /** @return array{host: string, user: string, pass: string, port: int}|null */
    public static function parse(string $conf): ?array
    {
        $found = [];
        foreach (preg_split('/\R/', $conf) ?: [] as $line) {
            if (preg_match('/^\s*(SQL_[A-Z]+)\s*=\s*"?([^"]*)"?\s*$/i', $line, $m)) {
                $parts = preg_split('/\s+/', trim($m[2])) ?: [];
                if (count($parts) >= 4) {
                    $found[strtoupper($m[1])] = ['host' => $parts[0], 'user' => $parts[2], 'pass' => $parts[3], 'port' => (int) ($parts[4] ?? 0)];
                }
            }
        }
        return $found['SQL_ACCOUNT'] ?? $found['SQL_PLAYER'] ?? $found['SQL_COMMON'] ?? ($found ? reset($found) : null);
    }

    /** Option-file value: double-quoted, with \ and " escaped. */
    private static function quote(string $v): string
    {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $v) . '"';
    }
}
