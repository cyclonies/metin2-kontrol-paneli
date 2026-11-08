<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;
use phpseclib3\Net\SSH2;
use Throwable;

/**
 * Live terminal in pure PHP — no extra daemon, works on ordinary web hosting.
 *
 *   POST terminal/open    → session id
 *   GET  terminal/stream  → one long request that owns the SSH shell and streams its output
 *                           as newline-delimited JSON ({"t":"o","d":"<base64>"})
 *   POST terminal/input   → keystrokes / resize, queued in a file the stream drains every ~40 ms
 *   POST terminal/close   → ends the session
 *
 * When tmux exists on the game server the shell runs inside it, so if the hosting cuts the long
 * request the browser reconnects to the very same session (running commands keep going).
 */
final class Terminal
{
    private const SID_RE = '/^[a-f0-9]{32}$/';
    private const ALIVE_WINDOW = 30;      // seconds without a heartbeat → stream is gone
    private const POLL = 0.04;            // seconds to wait for shell output per loop
    private const HEARTBEAT = 15;

    /* ------------------------------------------------------------------ open */

    public static function open(array $user, int $tab, int $cols, int $rows): array
    {
        /*
         * PHP'nin yerleşik geliştirme sunucusu (php -S) tek iş parçacığıdır: uzun ömürlü
         * terminal akışı tek işçiyi tutar, bu sırada gelen hiçbir istek (input, boyut, durum)
         * işlenemez ve ekran "Sunucuya bağlanılıyor..." durumunda asılı kalır. Linux'ta
         * PHP_CLI_SERVER_WORKERS ile çoklu işçi açılabilir, Windows'ta bu da desteklenmez.
         * Sessizce beklemek yerine durumu açıkça söyle.
         */
        if (PHP_SAPI === 'cli-server' && (int) (getenv('PHP_CLI_SERVER_WORKERS') ?: 1) < 2) {
            throw new ApiError(
                'Canlı terminal, PHP\'nin yerleşik geliştirme sunucusunda (php -S) çalışmaz: '
                . 'bu sunucu aynı anda tek istek işler, terminal akışı açıkken diğer istekler sıraya girer. '
                . 'Paneli Apache veya nginx altında çalıştırın; Linux/macOS\'te geçici çözüm olarak '
                . 'PHP_CLI_SERVER_WORKERS=4 ile başlatabilirsiniz (Windows\'ta desteklenmez).',
                501,
                'terminal_needs_real_server'
            );
        }

        if (random_int(1, 100) === 1) {
            Storage::cleanTmp();
        }

        $maxConcurrent = (int) Config::get('terminal.max_concurrent', Config::get('terminal.max_per_user', 3));
        $active = self::activeCountForUser((int) $user['id']);
        if ($active >= $maxConcurrent) {
            throw new ApiError("Kullanıcı başına en fazla $maxConcurrent eşzamanlı terminal açılabilir. Lütfen açık sekmelerden birini kapatın.", 429, 'terminal_limit_exceeded');
        }

        $server = Servers::current();
        if (!Servers::configured($server)) {
            throw new ApiError('Sunucu bağlantısı henüz ayarlanmamış. Ayarlar → Bağlantı bölümünden bilgileri girin.', 409, 'server_not_configured');
        }
        if (empty($server['host_key'])) {
            throw new ApiError('Sunucunun SSH kimliği henüz doğrulanmadı. Ayarlar → Bağlantı → “Bağlantıyı test et” ile doğrulayın.', 409, 'host_key_unknown');
        }
        $sid = bin2hex(random_bytes(16));
        [$meta, $in] = self::paths($sid);
        self::writeMeta($meta, [
            'uid' => (int) $user['id'],
            'tab' => $tab,
            'cols' => max(20, min(500, $cols)),
            'rows' => max(5, min(200, $rows)),
            'created' => time(),
        ]);
        file_put_contents($in, '', LOCK_EX);
        Audit::log('terminal.open', $user, $server['username'] . '@' . $server['host']);
        return ['sid' => $sid];
    }

    /* ------------------------------------------------------------------ stream */

    public static function stream(array $user, string $sid): never
    {
        $meta = self::meta($user, $sid);
        [$metaFile, $inFile] = self::paths($sid);
        self::prepareOutput();

        $emit = static function (array $msg): void {
            echo json_encode($msg, JSON_UNESCAPED_SLASHES) . "\n";
            flush();
        };
        if (!empty($meta['closed'])) {
            $emit(['t' => 'err', 'code' => 'terminal_closed', 'm' => 'Bu terminal oturumu kapatılmış. Yeniden bağlanın.']);
            exit;
        }
        /*
         * Araya giren vekil sunucular (Plesk'te nginx -> Apache -> PHP-FPM zinciri) yanitin
         * ilk kilobaytlarini tamponlar ve akis tarayiciya hic ulasmaz; terminal sonsuza kadar
         * "Sunucuya baglaniliyor" durumunda kalir. 2 KB tipik tampon boyutlarinin altinda
         * kaldigi icin yetmiyordu; 16 KB hem nginx'in hem Apache'nin varsayilanlarini asar.
         */
        echo json_encode(['t' => 'pad', 'd' => str_repeat(' ', self::PAD_BYTES)]) . "\n";
        flush();

        // Asama bildirimleri: kullanici nerede beklendigini gorur, sessiz bekleme olmaz.
        $stage = static function (string $code, string $text) use ($emit): void {
            $emit(['t' => 'stage', 'code' => $code, 'm' => $text]);
        };
        $stage('ssh', 'Oyun sunucusuna SSH ile bağlanılıyor…');

        try {
            $ssh = Ssh::connect(null, null, $user, PtySsh::class);
            /** @var PtySsh $c */
            $c = $ssh->c;

            $c->setTimeout(5);
            $sessionName = sprintf('m2p_%d_%d', (int) $meta['uid'], (int) $meta['tab']);
            $useTmux = (bool) Config::get('terminal.use_tmux', false);

            if ($useTmux) {
                $tmuxCheck = trim((string) $c->exec('which tmux 2>/dev/null || command -v tmux 2>/dev/null'));
                $tmux = ($tmuxCheck !== '');
            } else {
                $tmux = false;
            }

            if ($tmux) {
                $shell = 'tmux new-session -A -s ' . Ssh::q($sessionName) . ' 2>/dev/null || exec "${SHELL:-/bin/sh}"';
            } else {
                $shell = 'exec "${SHELL:-/bin/sh}"';
            }

            $stage('shell', 'Kabuk açılıyor…');
            $c->setTerminal('xterm-256color');
            $c->setWindowSize($meta['cols'], $meta['rows']);
            $c->enablePTY();
            $c->setTimeout(15);
            if (!$c->exec('/bin/sh -c ' . Ssh::q('LANG=en_US.UTF-8; LC_CTYPE=en_US.UTF-8; export LANG LC_CTYPE; ' . $shell))) {
                throw new ApiError('Sunucuda kabuk açılamadı.', 502, 'shell_failed');
            }
        } catch (ApiError $e) {
            $emit(['t' => 'err', 'code' => $e->errorCode, 'm' => $e->getMessage()]);
            exit;
        } catch (Throwable $e) {
            error_log('[terminal] open: ' . $e->getMessage());
            $emit(['t' => 'err', 'code' => 'shell_failed', 'm' => 'Sunucuda terminal oturumu açılamadı.']);
            exit;
        }

        $emit(['t' => 'ready', 'persistent' => $tmux]);
        touch($metaFile);

        $maxSeconds = max(60, (int) Config::get('terminal.max_seconds', 1800));
        $started = time();
        $lastBeat = time();
        $reason = 'closed';

        try {
            while (true) {
                $c->setTimeout(self::POLL);
                $data = $c->read('', SSH2::READ_NEXT);
                if (is_string($data) && $data !== '') {
                    $emit(['t' => 'o', 'd' => base64_encode($data)]);
                }
                if (!$c->isPTYOpen() || !$c->isConnected()) {
                    $reason = 'closed';
                    break;
                }

                foreach (self::drain($inFile) as $msg) {
                    if (!empty($msg['close'])) {
                        $reason = 'closed';
                        break 2;
                    }
                    $c->setTimeout(10);
                    if (isset($msg['d']) && is_string($msg['d']) && $msg['d'] !== '') {
                        $c->write($msg['d']);
                    }
                    if (isset($msg['cols'], $msg['rows'])) {
                        $c->resize((int) $msg['cols'], (int) $msg['rows']);
                    }
                }

                $now = time();
                if ($now - $lastBeat >= self::HEARTBEAT) {
                    $emit(['t' => 'hb']);
                    touch($metaFile);
                    $lastBeat = $now;
                }
                if (connection_aborted()) {
                    $reason = 'aborted';
                    break;
                }
                if ($now - $started >= $maxSeconds) {
                    $reason = 'limit';
                    break;
                }
            }
        } catch (Throwable $e) {
            error_log('[terminal] loop: ' . get_class($e) . ' ' . $e->getMessage());
            $reason = 'dropped';
        }

        if (!connection_aborted()) {
            $emit(['t' => 'end', 'reason' => $reason, 'persistent' => $tmux]);
        }
        self::markClosed($metaFile); // a session id is never reused; the browser opens a new one
        $ssh->disconnect();
        exit;
    }

    /* ------------------------------------------------------------------ input / close */

    /** @param array{d?: string, cols?: int, rows?: int} $msg */
    public static function input(array $user, string $sid, array $msg): void
    {
        $meta = self::meta($user, $sid);
        [$metaFile, $inFile] = self::paths($sid);
        clearstatcache(true, $metaFile);
        $mtime = (int) @filemtime($metaFile);
        $connecting = time() - (int) $meta['created'] < self::ALIVE_WINDOW;
        if (!empty($meta['closed']) || (!$connecting && time() - $mtime > self::ALIVE_WINDOW)) {
            throw new ApiError('Terminal bağlantısı kapanmış.', 409, 'terminal_closed');
        }
        if (filesize($inFile) > 1024 * 1024) {
            throw new ApiError('Terminal yanıt vermiyor.', 409, 'terminal_closed');
        }
        file_put_contents($inFile, json_encode($msg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
    }

    /** Ends the stream; with $kill the tmux session on the server is closed too. */
    public static function close(array $user, string $sid, bool $kill): void
    {
        $meta = self::meta($user, $sid);
        [$metaFile, $inFile] = self::paths($sid);
        file_put_contents($inFile, json_encode(['close' => true]) . "\n", FILE_APPEND | LOCK_EX);
        if ($kill) {
            try {
                $ssh = Ssh::connect(null, null, $user);
                $sessionName = sprintf('m2p_%d_%d', (int) $meta['uid'], (int) $meta['tab']);
                $ssh->run('tmux kill-session -t ' . Ssh::q($sessionName) . ' 2>/dev/null; true', 15);
                $ssh->disconnect();
            } catch (Throwable) {
                // nothing to kill (no tmux / server unreachable)
            }
        }
        self::markClosed($metaFile); // old files are swept by Storage::cleanTmp()
    }

    public static function activeCountForUser(int $uid): int
    {
        $dir = Config::storage('tmp');
        if (!is_dir($dir)) {
            return 0;
        }
        $count = 0;
        $now = time();
        $files = glob($dir . '/term_*.json');
        if (!is_array($files)) {
            return 0;
        }
        foreach ($files as $file) {
            $mtime = (int) @filemtime($file);
            if ($now - $mtime > self::ALIVE_WINDOW) {
                continue;
            }
            $meta = json_decode((string) @file_get_contents($file), true);
            if (is_array($meta) && (int) ($meta['uid'] ?? 0) === $uid && empty($meta['closed'])) {
                $count++;
            }
        }
        return $count;
    }

    /* ------------------------------------------------------------------ helpers */

    /** @return array{0: string, 1: string} */
    private static function paths(string $sid): array
    {
        $base = Config::storage('tmp/term_' . $sid);
        return [$base . '.json', $base . '.in'];
    }

    private static function meta(array $user, string $sid): array
    {
        if (!preg_match(self::SID_RE, $sid)) {
            throw new ApiError('Geçersiz terminal oturumu.', 404, 'terminal_gone');
        }
        [$metaFile] = self::paths($sid);
        $meta = is_file($metaFile) ? json_decode((string) file_get_contents($metaFile), true) : null;
        if (!is_array($meta) || (int) $meta['uid'] !== (int) $user['id']) {
            throw new ApiError('Terminal oturumu bulunamadı. Yeniden bağlanın.', 404, 'terminal_gone');
        }
        return $meta;
    }

    private static function writeMeta(string $file, array $meta): void
    {
        file_put_contents($file, json_encode($meta), LOCK_EX);
    }

    private static function markClosed(string $file): void
    {
        $meta = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (is_array($meta) && empty($meta['closed'])) {
            $meta['closed'] = true;
            self::writeMeta($file, $meta);
        }
    }

    /** Reads and clears the input queue atomically. @return array<int, array> */
    private static function drain(string $file): array
    {
        clearstatcache(true, $file);
        if (!is_file($file) || filesize($file) === 0) {
            return [];
        }
        $fh = fopen($file, 'c+');
        if ($fh === false) {
            return [];
        }
        $raw = '';
        if (flock($fh, LOCK_EX)) {
            $raw = (string) stream_get_contents($fh);
            ftruncate($fh, 0);
            rewind($fh);
            flock($fh, LOCK_UN);
        }
        fclose($fh);
        $out = [];
        foreach (explode("\n", $raw) as $line) {
            if ($line !== '' && is_array($msg = json_decode($line, true))) {
                $out[] = $msg;
            }
        }
        return $out;
    }

    /** Akisin vekil tamponunu asmasi icin gonderilen ilk dolgu (bayt). */
    private const PAD_BYTES = 16384;

    /** No output buffering or compression: every chunk must reach the browser immediately. */
    private static function prepareOutput(): void
    {
        @set_time_limit(0);
        ignore_user_abort(true);
        @ini_set('zlib.output_compression', '0');
        @ini_set('implicit_flush', '1');
        if (function_exists('apache_setenv')) {
            @apache_setenv('no-gzip', '1');
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/x-ndjson; charset=utf-8');
        header('Cache-Control: no-cache, no-store, no-transform');
        header('X-Accel-Buffering: no');   // nginx
        // Apache mod_deflate akisin tamamini tamponlayabilir; kimlik kodlamasi bunu engeller.
        header('Content-Encoding: identity');
        header('X-Content-Type-Options: nosniff');
    }
}
