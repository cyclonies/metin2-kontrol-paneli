<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP;
use phpseclib3\Net\SSH2;
use Throwable;

/** One SSH connection per request; SFTP and command execution share it. */
final class Ssh
{
    /** @param SFTP|SSH2 $c SFTP for normal requests, PtySsh for the live terminal */
    private function __construct(public readonly SSH2 $c, public readonly array $server)
    {
    }

    /**
     * @param string|null $acceptFingerprint pass the new fingerprint to deliberately trust a changed host key
     * @param class-string<SSH2> $class
     */
    public static function connect(?array $server = null, ?string $acceptFingerprint = null, ?array $actor = null, string $class = SFTP::class): self
    {
        $server ??= Servers::current();
        if (!Servers::configured($server)) {
            throw new ApiError('Sunucu bağlantısı henüz ayarlanmamış. Ayarlar → Bağlantı bölümünden bilgileri girin.', 409, 'server_not_configured');
        }
        $target = $server['host'] . ':' . $server['port'];
        try {
            $sftp = new $class($server['host'], (int) $server['port'], (int) Config::get('ssh.connect_timeout', 12));
            $hostKey = $sftp->getServerPublicHostKey();
        } catch (Throwable $e) {
            error_log("SSH connect $target: " . $e->getMessage());
            throw new ApiError("Sunucuya bağlanılamadı ($target). Adres, port ve güvenlik duvarını kontrol edin.", 502, 'ssh_unreachable');
        }
        if (!is_string($hostKey) || $hostKey === '') {
            throw new ApiError("Sunucuya bağlanılamadı ($target): SSH el sıkışması tamamlanamadı.", 502, 'ssh_unreachable');
        }

        $fp = self::fingerprint($hostKey);
        $known = (string) ($server['host_key'] ?? '');
        if ($known === '') {
            Servers::trustHostKey((int) $server['id'], $fp, $actor); // trust on first use
            $server['host_key'] = $fp;
        } elseif (!hash_equals($known, $fp)) {
            if ($acceptFingerprint !== null && hash_equals($acceptFingerprint, $fp)) {
                Servers::trustHostKey((int) $server['id'], $fp, $actor);
                $server['host_key'] = $fp;
            } else {
                throw new ApiError(
                    'Sunucunun SSH kimliği değişmiş! Sunucuyu yeniden kurmadıysanız bu bir saldırı olabilir. '
                    . 'Değişikliği siz yaptıysanız Ayarlar → Bağlantı → “Bağlantıyı test et” ile yeni anahtarı onaylayın.',
                    409, 'host_key_mismatch', ['expected' => $known, 'actual' => $fp]
                );
            }
        }

        [$secret, $passphrase] = Servers::credentials($server);
        try {
            $ok = $server['auth_type'] === 'key'
                ? $sftp->login($server['username'], PublicKeyLoader::load($secret, $passphrase ?? false))
                : $sftp->login($server['username'], $secret);
        } catch (Throwable $e) {
            error_log("SSH login $target: " . $e->getMessage());
            $ok = false;
        }
        if (!$ok) {
            throw new ApiError('SSH girişi reddedildi. Kullanıcı adı ve anahtar/şifreyi kontrol edin.', 502, 'ssh_auth_failed');
        }
        $sftp->setTimeout((int) Config::get('ssh.exec_timeout', 60));
        return new self($sftp, $server);
    }

    /**
     * Runs a script with /bin/sh (the login shell may be tcsh on FreeBSD).
     * @return array{out: string, err: string, code: ?int}
     */
    public function run(string $script, ?int $timeout = null): array
    {
        $this->c->setTimeout($timeout ?? (int) Config::get('ssh.exec_timeout', 60));
        $this->c->enableQuietMode();
        try {
            $out = $this->c->exec(self::wrap($script));
            $err = $this->c->getStdError();
            $code = $this->c->getExitStatus();
            $timedOut = $this->c->isTimeout();
        } catch (Throwable $e) {
            error_log('SSH exec: ' . $e->getMessage());
            throw new ApiError('Sunucu bağlantısı komut sırasında koptu.', 502, 'ssh_exec');
        } finally {
            $this->c->disableQuietMode();
        }
        if ($timedOut) {
            throw new ApiError('Komut zaman aşımına uğradı.', 504, 'ssh_timeout');
        }
        return ['out' => (string) $out, 'err' => (string) $err, 'code' => $code === false ? null : (int) $code];
    }

    /**
     * Executes a script and returns stdout as string.
     */
    public function exec(string $script, ?int $timeout = null): string
    {
        return $this->run($script, $timeout)['out'] ?? '';
    }

    /**
     * One-line command that runs $script with /bin/sh under any login shell. root's shell on
     * FreeBSD is tcsh, which rejects line breaks inside quotes ("Unmatched '''") and treats "!"
     * specially — so the script travels base64-encoded (only [A-Za-z0-9+/=]) and sh decodes it.
     */
    public static function wrap(string $script): string
    {
        $b = base64_encode(str_replace("\r\n", "\n", $script)); // a stray CR breaks sh ("done\r")
        return "/bin/sh -c 'eval \"\$(echo $b | b64decode -r 2>/dev/null || echo $b | base64 -d 2>/dev/null || echo $b | openssl base64 -d -A)\"'";
    }

    /**
     * Writes a file so it is either completely old or completely new — never half written, even
     * if the connection drops in the middle (browser, Cloudflare, SSH). Data goes to a temp file in
     * the same folder, gets the original's mode/owner, then is renamed over the original. Symlinks
     * are followed, so a link stays a link.
     */
    public function putAtomic(string $path, string $data): bool
    {
        $sftp = $this->c;
        if (!$sftp instanceof \phpseclib3\Net\SFTP) {
            throw new \LogicException('SFTP connection required');
        }
        $real = $sftp->realpath($path);
        $real = is_string($real) && $real !== '' ? $real : $path;
        $tmp = dirname($real) . '/.' . basename($real) . '.m2p-' . bin2hex(random_bytes(4));
        if ($sftp->put($tmp, $data) === false) {
            return $sftp->put($real, $data) !== false; // folder not writable: plain write
        }
        $r = $this->run('f=' . self::q($real) . '; t=' . self::q($tmp) . '; '
            . 'if [ -e "$f" ]; then m=$(stat -f %Lp "$f" 2>/dev/null || stat -c %a "$f"); o=$(stat -f %u:%g "$f" 2>/dev/null || stat -c %u:%g "$f"); '
            . 'chmod "$m" "$t" 2>/dev/null; chown "$o" "$t" 2>/dev/null; fi; '
            . 'if mv -f "$t" "$f"; then echo OK; else rm -f "$t"; echo FAIL; fi', 30);
        if (trim($r['out']) === 'OK') {
            return true;
        }
        return $sftp->put($real, $data) !== false;
    }

    /** POSIX single-quote escaping. */
    public static function q(string $s): string
    {
        return "'" . str_replace("'", "'\\''", $s) . "'";
    }

    /** OpenSSH-style fingerprint, e.g. SHA256:abc… (same format as `ssh-keygen -lf`). */
    public static function fingerprint(string $hostKey): string
    {
        $parts = explode(' ', trim($hostKey));
        $blob = base64_decode($parts[1] ?? '', true);
        return 'SHA256:' . rtrim(base64_encode(hash('sha256', $blob !== false && $blob !== '' ? $blob : $hostKey, true)), '=');
    }

    public function disconnect(): void
    {
        try {
            $this->c->disconnect();
        } catch (Throwable) {
        }
    }
}
