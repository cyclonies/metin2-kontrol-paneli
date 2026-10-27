<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;

/** Start / stop / restart actions and dashboard quick actions. */
final class Control
{
    public const SERVER_ACTIONS = ['start', 'stop', 'restart', 'clear'];
    public const SERVICE_ACTIONS = ['start', 'stop', 'restart'];
    public const QUICK_ACTIONS = ['quest', 'backup', 'cores'];

    /** @param array{start?: ?string, stop?: ?string} $inputs answers for menu-style start/stop scripts */
    public static function server(Ssh $ssh, string $action, array $actor, array $inputs = [], ?string $channels = null): array
    {
        $p = Servers::profile($ssh->server);
        $start = Profile::get('start', $p);
        $stop = Profile::get('stop', $p);
        if (in_array($action, ['stop', 'restart'], true)) {
            $stop = self::answerPrompt($ssh, $stop, $inputs['stop'] ?? null, 'stop');
        }
        if (in_array($action, ['start', 'restart'], true)) {
            $start = self::answerPrompt($ssh, $start, $inputs['start'] ?? null, 'start');
        }
        if (in_array($action, ['start', 'restart'], true) && !empty($channels) && $channels !== 'all') {
            if (preg_match('/^[0-9\s]+$/', $channels)) {
                $chStr = trim($channels);
                if (str_contains($start, 'admin_panel.py')) {
                    $start = preg_replace('/admin_panel\.py\s+start/', 'start.py --whichchan=' . Ssh::q($chStr), $start);
                } elseif (str_contains($start, 'start.py')) {
                    $start .= ' --whichchan=' . Ssh::q($chStr);
                } else {
                    $start .= ' --whichchan=' . Ssh::q($chStr);
                }
            }
        }
        $result = match ($action) {
            'start' => ['job' => self::background($ssh, $start, 'start')],
            'stop' => ['job' => self::background($ssh, $stop, 'stop')],
            // stop scripts usually return before every core has saved; give them time
            'restart' => ['job' => self::background($ssh, "( $stop ); sleep 10; ( $start )", 'restart')],
            'clear' => ['output' => self::foreground($ssh, Profile::get('clear', $p), 120)],
            default => throw ApiError::validation('action', 'Geçersiz işlem.'),
        };
        Audit::log('server.' . $action . (!empty($channels) && $channels !== 'all' ? " (CH: $channels)" : ''), $actor, $p['root']);
        return $result;
    }

    public static function service(Ssh $ssh, string $name, string $action, array $actor): array
    {
        $p = Servers::profile($ssh->server);
        $core = null;
        foreach (Profile::cores($p) as $c) {
            if ($c['name'] === $name) {
                $core = $c;
            }
        }
        if ($core === null) {
            throw ApiError::notFound('Servis bulunamadı. Dizin yapısı değişmiş olabilir; sayfayı yenileyin.');
        }
        $dir = Ssh::q($core['path']);
        $bin = Ssh::q('./' . $core['bin']);
        $coreBin = $core['bin'];
        $coreName = $core['name'];
        $startCmd = "cd $dir && chmod u+x $bin && nohup $bin </dev/null >/dev/null 2>&1 &";
        $stopCmd = "if [ -f $dir/pid ]; then kill -INT \"\$(cat $dir/pid)\"; "
            . "elif pgrep -f " . Ssh::q($coreBin) . " >/dev/null 2>&1; then pkill -INT -f " . Ssh::q($coreBin) . "; "
            . "elif pgrep -f " . Ssh::q($coreName) . " >/dev/null 2>&1; then pkill -INT -f " . Ssh::q($coreName) . "; "
            . ($core['port'] ? "elif sockstat -46l -P tcp -p {$core['port']} | awk 'NR==2{print \$3}' | grep -E '^[0-9]+$' >/dev/null; then kill -INT \"\$(sockstat -46l -P tcp -p {$core['port']} | awk 'NR==2{print \$3}')\"; " : "")
            . "else echo 'Süreç zaten durmuş'; fi";
        $cmd = match ($action) {
            'start' => $startCmd,
            'stop' => $stopCmd,
            'restart' => "( $stopCmd ); sleep 5; $startCmd",
            default => throw ApiError::validation('action', 'Geçersiz işlem.'),
        };
        $job = self::background($ssh, $cmd, 'svc-' . preg_replace('/[^A-Za-z0-9_-]/', '', $core['name']));
        Audit::log('service.' . $action, $actor, $core['name']);
        return ['job' => $job];
    }

    public static function quick(Ssh $ssh, string $id, array $actor): array
    {
        $p = Servers::profile($ssh->server);
        $q = [Ssh::class, 'q'];
        $result = match ($id) {
            'quest' => ['output' => self::foreground($ssh, 'if [ -f ' . $q(Profile::get('root', $p) . '/main/admin_panel.py') . ' ]; then cd ' . $q(Profile::get('root', $p) . '/main') . ' && python3 admin_panel.py 777; else cd ' . $q(Profile::get('root', $p)) . ' && python3 admin_panel.py 777; fi', 300)],
            'backup' => ['job' => self::background(
                $ssh,
                'mkdir -p ' . $q(Profile::get('backup', $p)) . ' && tar -czf ' . $q(Profile::get('backup', $p)) . '/oyun_$(date +%Y-%m-%d_%H%M).tar.gz '
                    . $q(Profile::get('srv', $p)) . ' ' . $q(Profile::get('share', $p)) . ' && ls -lh ' . $q(Profile::get('backup', $p)) . ' | tail -n 5',
                'backup'
            )],
            'cores' => ['output' => self::foreground($ssh, 'find ' . $q(Profile::get('root', $p)) . ' -name "*.core" -type f -mtime -7 -exec ls -lh {} \; 2>/dev/null | head -n 50; echo "---"; echo "Son 7 günde oluşan core dosyaları listelendi."', 120)],
            default => throw ApiError::validation('id', 'Geçersiz işlem.'),
        };
        Audit::log('quick.' . $id, $actor);
        return $result;
    }

    /**
     * Many start scripts are menus ("KAÇ KANAL AÇMAK İSTİYORSUN? 1 - 1 KANAL …") that wait for a key.
     * Run in the background they read nothing and start nothing. When the script reads input, the
     * options are parsed from it and the user's choice is piped in.
     */
    private static function answerPrompt(Ssh $ssh, string $cmd, ?string $input, string $which = 'start'): string
    {
        if (!preg_match('#(?:cd\s+(\S+)\s*&&\s*)?(?:sh|bash|\./)\s*([\w./-]+\.sh)#', $cmd, $m)) {
            return $cmd;
        }
        $file = str_starts_with($m[2], '/') ? $m[2] : rtrim($m[1] ?: '.', '/') . '/' . ltrim($m[2], './');
        $text = $ssh->c instanceof \phpseclib3\Net\SFTP ? $ssh->c->get($file) : false;
        if (!is_string($text) || !preg_match('/^\s*read\s+(-\w+\s+)*\w+/m', $text)) {
            return $cmd; // not interactive
        }
        $options = [];
        if (preg_match_all('/^\s*([A-Za-z0-9]{1,8})\*?\)\s*$/m', $text, $cm)) {
            foreach ($cm[1] as $v) {
                $label = preg_match('/(?:^|[\s"\\\\n])' . preg_quote($v, '/') . '\s*-\s*([^\n"\\\\]{1,60})/', $text, $lm) ? trim(preg_replace('/\\\\033\[[0-9;]*m/', '', $lm[1])) : $v;
                $options[$v] = ['value' => $v, 'label' => "$v — $label"];
            }
        }
        $question = preg_match('/echo\s+-?e?\s*"?(?:\\\\033\[[0-9;]*m)?\s*([^"\n]*\?)/u', $text, $qm) ? trim($qm[1]) : 'Betik bir seçim istiyor.';
        if ($input === null || $input === '') {
            throw new ApiError(($which === 'stop' ? 'Kapatma' : 'Başlatma') . ' betiği soru soruyor: ' . $question, 409, 'start_input_required',
                ['which' => $which, 'question' => $question, 'options' => array_values($options), 'script' => $file]);
        }
        if (!preg_match('/^[A-Za-z0-9 ._-]{1,32}$/', $input) || ($options && !isset($options[$input]))) {
            throw ApiError::validation('input', 'Geçersiz seçim.');
        }
        return 'printf \'%s\n\' ' . Ssh::q($input) . ' | ( ' . $cmd . ' )';
    }

    /** Last output of a background job. */
    public static function jobLog(Ssh $ssh, string $tag): string
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $tag)) {
            throw ApiError::validation('job', 'Geçersiz iş.');
        }
        $newLog = self::logPath($ssh, $tag);
        $legacyLog = '/tmp/m2panel-' . preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($ssh->server['username'] ?? 'default')) . '-' . $tag . '.log';
        $cmd = 'if [ -f ' . Ssh::q($newLog) . ' ]; then tail -c 20000 ' . Ssh::q($newLog) . '; elif [ -f ' . Ssh::q($legacyLog) . ' ]; then tail -c 20000 ' . Ssh::q($legacyLog) . '; else echo "(henüz çıktı yok)"; fi';
        $res = $ssh->run($cmd, 15);
        return self::clean($res['out']);
    }

    private static function logDir(Ssh $ssh): string
    {
        $u = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($ssh->server['username'] ?? 'default'));
        return '/var/tmp/m2panel-' . ($u !== '' ? $u : 'default');
    }

    private static function logPath(Ssh $ssh, string $tag): string
    {
        return self::logDir($ssh) . '/' . $tag . '.log';
    }

    /**
     * Detached run: output goes to a log file, nohup survives the SSH session closing, and the
     * request returns immediately (start scripts keep running for a long time).
     */
    private static function background(Ssh $ssh, string $cmd, string $tag): string
    {
        $dir = self::logDir($ssh);
        $log = self::logPath($ssh, $tag);
        $ssh->run('mkdir -p ' . Ssh::q($dir) . ' && chmod 0700 ' . Ssh::q($dir), 10);
        $inner = 'echo "== ' . date('Y-m-d H:i:s') . ' =="; ' . $cmd . '; echo "== tamamlandı (çıkış kodu: $?) =="';
        $ssh->run('nohup /bin/sh -c ' . Ssh::q($inner) . ' > ' . Ssh::q($log) . ' 2>&1 < /dev/null &', 20);
        return $tag;
    }

    private static function foreground(Ssh $ssh, string $cmd, int $timeout): string
    {
        $res = $ssh->run($cmd, $timeout);
        $out = trim($res['out'] . ($res['err'] !== '' ? "\n" . $res['err'] : ''));
        if ($res['code'] !== null && $res['code'] !== 0) {
            $out .= "\n\n(çıkış kodu: {$res['code']})";
        }
        return self::clean($out === '' ? '(çıktı yok)' : $out);
    }

    /** Converts legacy-encoded output and limits size. */
    private static function clean(string $s): string
    {
        $s = Text::toUtf8($s)['text'];
        return mb_strlen($s) > 20000 ? '…' . mb_substr($s, -20000) : $s;
    }
}
