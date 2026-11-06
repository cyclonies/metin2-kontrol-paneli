<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;
use Throwable;

/** Start / stop / restart actions and dashboard quick actions. */
final class Control
{
    public const SERVER_ACTIONS = ['start', 'stop', 'restart', 'clear'];
    public const SERVICE_ACTIONS = ['start', 'stop', 'restart'];
    public const QUICK_ACTIONS = [
        'quest', 'backup', 'cores',
        'cleanall', 'db_backup', 'gen', 'search_ports', 'symlink', 'fullrestart', 'pkg_install',
    ];

    /** @param array{start?: ?string, stop?: ?string} $inputs answers for menu-style start/stop scripts */
    public static function server(Ssh $ssh, string $action, array $actor, array $inputs = [], ?string $channels = null, bool $force = false): array
    {
        $p = Servers::profile($ssh->server);
        $start = Profile::get('start', $p);
        $stop = Profile::get('stop', $p);
        $cores = Profile::cores($p);

        // Kanal bazlı durdurma / yeniden başlatma
        if ($action === 'stop' && !empty($channels) && $channels !== 'all') {
            return self::stopChannels($ssh, $channels, $actor, $force);
        }
        if ($action === 'restart' && !empty($channels) && $channels !== 'all') {
            self::stopChannels($ssh, $channels, $actor, $force);
            $action = 'start';
        }

        $explicitChannels = !empty($channels) && $channels !== 'all';

        if (in_array($action, ['start', 'restart'], true)) {
            if ($explicitChannels) {
                // Operatör kanalları açıkça seçtiyse niyet budur: "kapalı kalsın" işaretini kaldır.
                try {
                    self::clearManualStopsForChannels($cores, self::resolveChannels($cores, (string) $channels));
                } catch (Throwable) {}
            } elseif (self::stateEnforceEnabled()) {
                /*
                 * Kanal seçilmeden "başlat" / "yeniden başlat" denildiğinde sunucunun kendi
                 * betiği (ör. admin.sh) bütün kanalları açardı ve operatörün kapattığı kanallar
                 * geri gelirdi. Artık açılacak liste "tüm kanallar - kapalı işaretliler" olarak
                 * hesaplanıp betiğe iletilir; betiğin ifade edemediği durumları da
                 * reconcileChannels() düzeltir.
                 */
                $closed = self::closedChannels($cores);
                if ($closed) {
                    $open = [];
                    foreach ($cores as $c) {
                        $ch = Profile::channelNumber($c);
                        if ($ch !== null && !in_array($ch, $closed, true)) {
                            $open[$ch] = true;
                        }
                    }
                    $openList = array_keys($open);
                    sort($openList, SORT_NUMERIC);
                    if ($openList) {
                        $channels = implode(' ', $openList);
                        $explicitChannels = true;
                    }
                }
            }
        }

        if (in_array($action, ['start', 'restart'], true) && $explicitChannels) {
            if (preg_match('/^[0-9\s]+$/', $channels)) {
                $chStr = trim($channels);
                if (str_contains($start, 'admin_panel.py')) {
                    $start = preg_replace('/admin_panel\.py\s+start/', 'start.py --whichchan=' . Ssh::q($chStr), $start);
                } elseif (str_contains($start, 'start.py')) {
                    $start .= ' --whichchan=' . Ssh::q($chStr);
                } elseif (str_contains($start, 'admin.sh')) {
                    $chCount = max(1, count(preg_split('/\s+/', $chStr)));
                    $start = preg_replace('/admin\.sh\s+1\b/', 'admin.sh 1 ' . $chCount, $start);
                }
            }
        }

        if (in_array($action, ['stop', 'restart'], true)) {
            $stop = self::answerPrompt($ssh, $stop, $inputs['stop'] ?? null, 'stop');
        }
        if (in_array($action, ['start', 'restart'], true)) {
            $start = self::answerPrompt($ssh, $start, $inputs['start'] ?? null, 'start');
        }
        $result = match ($action) {
            'start' => ['job' => self::background($ssh, $start, 'start')],
            'stop' => ['job' => self::background($ssh, $stop, 'stop')],
            // stop scripts usually return before every core has saved; give them time
            'restart' => ['job' => self::background($ssh, "( $stop ); sleep 10; ( $start )", 'restart')],
            'clear' => ['output' => self::foreground($ssh, self::clearCommand($p), 120)],
            default => throw ApiError::validation('action', 'Geçersiz işlem.'),
        };
        Status::invalidate();
        Audit::log('server.' . $action . ($explicitChannels ? " (CH: $channels)" : ''), $actor, $p['root']);
        return $result;
    }

    /**
     * Log temizleme komutunu üretir.
     *
     * Profilde özel bir komut girilmişse doğrudan o çalışır. Alan boş bırakıldığında
     * Profile::DEFAULT devreye giriyor ve bu varsayılan (sh clear.sh) çoğu kurulumda
     * bulunmadığı için "sh: cannot open clear.sh" (çıkış kodu 127) alınıyordu: betik
     * hiç çalışmadığı hâlde kullanıcı temizlik yapıldığını sanabiliyordu. Varsayılan
     * haldeyken sunucuda gerçekten var olan betik aranır.
     */
    public static function clearCommand(array $p): string
    {
        $configured = Profile::get('clear', $p);
        $raw = trim((string) ($p['clear'] ?? Profile::DEFAULT['clear']));
        if ($raw !== Profile::DEFAULT['clear']) {
            return $configured;
        }

        $root = Profile::get('root', $p);

        /*
         * Yaygın bir kurulumda yönetim betiği kök dizinin BİR ÜSTÜNDE durur
         * (ör. root = /usr/home/main iken admin.sh = /usr/home/admin.sh), bu yüzden
         * üst dizine de bakılır.
         */
        $parent = dirname($root);
        $searched = [$root . '/main/admin_panel.py', $root . '/admin.sh'];

        $chain = 'if [ -f ' . Ssh::q($root . '/main/admin_panel.py') . ' ]; then cd ' . Ssh::q($root . '/main') . ' && python3 admin_panel.py 33; '
            . 'elif [ -f ' . Ssh::q($root . '/admin.sh') . ' ]; then cd ' . Ssh::q($root) . ' && sh admin.sh 3; ';

        if ($parent !== $root && $parent !== '' && $parent !== '/' && $parent !== '.') {
            $chain .= 'elif [ -f ' . Ssh::q($parent . '/admin.sh') . ' ]; then cd ' . Ssh::q($parent) . ' && sh admin.sh 3; ';
            $searched[] = $parent . '/admin.sh';
        }

        $searched[] = $root . '/clear.py';
        $searched[] = $root . '/clear.sh';

        return $chain
            . 'elif [ -f ' . Ssh::q($root . '/clear.py') . ' ]; then cd ' . Ssh::q($root) . ' && python3 clear.py; '
            . 'elif [ -f ' . Ssh::q($root . '/clear.sh') . ' ]; then ' . $configured . '; '
            . 'else echo ' . Ssh::q('Temizleme betigi bulunamadi. Bakilan yerler: ' . implode(', ', $searched)
                . ' -- Ayarlar > Profil bolumunden temizleme komutunu elle girin (or. cd /usr/home && sh admin.sh 3).')
            . '; exit 127; fi';
    }

    /**
     * Tek bir çekirdeği durdurmak için güvenli SIGINT stop komutunu üretir (pure fonksiyon).
     */
    public static function coreStopCommand(array $core): string
    {
        $dir = Ssh::q($core['path']);
        $coreName = $core['name'];
        $port = $core['port'] ?? null;

        /*
         * Çekirdekler "./vrunner --daemon --file=game" ile başlatılıyor ve vrunner bir
         * süpervizördür: çocuğu ölünce saniyeler içinde yenisini başlatır. Yalnızca oyun
         * sürecine SIGINT göndermek bu yüzden kanalı kapatmıyordu; panelde kapalı görünen
         * çekirdek birkaç saniye sonra yeniden "çalışıyor" oluyordu.
         *
         * Bu yüzden sıra şudur: önce oyun sürecinin EBEVEYNİ olan vrunner durdurulur
         * (yalnızca komut adı gerçekten vrunner ise), sonra çekirdeğe SIGINT gönderilir ki
         * kaydını yazıp düzgün kapansın. Süreç kimliği önce pid dosyasından, yoksa dinlenen
         * porttan, o da yoksa süreç adından bulunur.
         */
        $find = '_pid=""; '
            . "if [ -f $dir/pid ]; then _pid=\$(cat $dir/pid 2>/dev/null); fi; "
            . ($port ? "if [ -z \"\$_pid\" ]; then _pid=\$(sockstat -46l -P tcp -p {$port} 2>/dev/null | awk 'NR==2{print \$3}'); fi; " : '')
            // NOT: "pgrep -f game" gibi geniş bir arama bilerek yok: tüm kanalların süreci
            // aynı ada sahip olduğu için yanlış kanalı kapatma riski taşır.
            ;

        $stopParent = '_vr=$(ps -o ppid= -p "$_pid" 2>/dev/null | tr -d " "); '
            . 'if [ -n "$_vr" ] && [ "$_vr" -gt 1 ] 2>/dev/null; then '
            . 'case "$(ps -o comm= -p "$_vr" 2>/dev/null)" in *vrunner*) kill -TERM "$_vr" 2>/dev/null || true ;; esac; fi; ';

        return $find
            . 'if [ -n "$_pid" ] && kill -0 "$_pid" 2>/dev/null; then '
            . $stopParent
            . 'kill -INT "$_pid" 2>/dev/null || true; '
            . 'else pkill -INT -f ' . Ssh::q($coreName) . ' 2>/dev/null || echo "Surec zaten durmus"; fi';
    }

    /**
     * Kanal parametresini ayrıştırır, doğrular ve sıralı, tekil kanal numaraları dizisi döndürür.
     */
    public static function resolveChannels(array $cores, string $channels): array
    {
        $availableChannels = [];
        foreach ($cores as $c) {
            $chNum = Profile::channelNumber($c);
            if ($chNum !== null) {
                $availableChannels[$chNum] = true;
            }
        }

        $tokens = preg_split('/[\s,]+/', trim($channels)) ?: [];
        $selected = [];

        foreach ($tokens as $token) {
            $token = trim($token);
            if ($token === '') continue;

            if (preg_match('/^(?:ch|channel)?_?(\d+)$/i', $token, $m)) {
                $num = (int) $m[1];
                if ($num <= 0) {
                    throw new ApiError("Geçersiz kanal formatı: {$token}", 422, 'invalid_channel');
                }
                if (!isset($availableChannels[$num])) {
                    throw new ApiError("Profilde CH{$num} tanımlı değil.", 422, 'unknown_channel');
                }
                $selected[$num] = true;
            } else {
                throw new ApiError("Geçersiz kanal formatı: {$token}", 422, 'invalid_channel');
            }
        }

        if (empty($selected)) {
            throw new ApiError('En az bir geçerli kanal belirtilmelidir.', 422, 'invalid_channel');
        }

        $result = array_keys($selected);
        sort($result, SORT_NUMERIC);
        return $result;
    }

    /**
     * Manuel durdurulan çekirdeği DB'ye kaydeder.
     *
     * $ttlSec = 0 (varsayılan) kaydı KALICI yapar: kanal, operatör onu açıkça başlatana kadar
     * kapalı sayılır. Eskiden 30 dakikalık TTL vardı ve süre dolunca panel kanalın bilerek
     * kapatıldığını unutuyordu; sunucu yeniden başlatıldığında kapalı kanallar geri açılıyordu.
     */
    public static function recordManualStop(string $coreName, ?int $userId = null, int $ttlSec = 0): void
    {
        if (!Db::configured()) return;
        $now = time();
        $expires = $ttlSec > 0 ? $now + $ttlSec : 0;
        try {
            Db::exec("DELETE FROM manual_stops WHERE core_name = ?", [$coreName]);
            Db::exec(
                "INSERT INTO manual_stops (core_name, user_id, stopped_at, expires_at) VALUES (?, ?, ?, ?)",
                [$coreName, $userId, $now, $expires]
            );
        } catch (\Throwable) {}
    }

    /**
     * Manuel durdurma kaydını temizler (servis başlatıldığında çağrılır).
     */
    public static function clearManualStop(string $coreName): void
    {
        if (!Db::configured()) return;
        try {
            Db::exec("DELETE FROM manual_stops WHERE core_name = ?", [$coreName]);
        } catch (\Throwable) {}
    }

    /**
     * Çekirdeğin bilinçli olarak durdurulup durdurulmadığını ve TTL'in geçerli olup olmadığını kontrol eder.
     */
    public static function isManuallyStopped(string $coreName): bool
    {
        if (!Db::configured()) return false;
        try {
            $row = Db::one("SELECT expires_at FROM manual_stops WHERE core_name = ?", [$coreName]);
            if (!$row) return false;
            $expires = (int) $row['expires_at'];
            return $expires === 0 || $expires > time();
        } catch (\Throwable) {
            return false;
        }
    }

    /** Bilerek kapatılmış (kalıcı veya TTL'i geçerli) tüm çekirdek adları. */
    public static function manuallyStoppedCores(): array
    {
        if (!Db::configured()) return [];
        try {
            $now = time();
            $rows = Db::all("SELECT core_name FROM manual_stops WHERE expires_at = 0 OR expires_at > ?", [$now]);
            return array_values(array_map(static fn(array $r) => (string) $r['core_name'], $rows));
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Kapalı tutulması gereken kanal numaraları: bir kanalın TÜM çekirdekleri bilerek
     * kapatılmışsa o kanal kapalı sayılır.
     */
    public static function closedChannels(array $cores): array
    {
        $marked = self::manuallyStoppedCores();
        if (!$marked) return [];

        $byChannel = [];
        foreach ($cores as $c) {
            $ch = Profile::channelNumber($c);
            if ($ch === null) continue;
            $byChannel[$ch][] = (string) $c['name'];
        }

        $closed = [];
        foreach ($byChannel as $ch => $names) {
            $stopped = array_filter($names, static fn(string $n) => in_array($n, $marked, true));
            if (count($stopped) === count($names)) {
                $closed[] = (int) $ch;
            }
        }
        sort($closed, SORT_NUMERIC);
        return $closed;
    }

    /** Operatör bir kanalı açıkça başlattığında o kanalın "kapalı kalsın" işaretini siler. */
    public static function clearManualStopsForChannels(array $cores, array $channels): void
    {
        foreach ($cores as $c) {
            $ch = Profile::channelNumber($c);
            if ($ch !== null && in_array($ch, $channels, true)) {
                self::clearManualStop((string) $c['name']);
            }
        }
    }

    /** Kanal durumu zorlaması açık mı (varsayılan: açık). */
    public static function stateEnforceEnabled(): bool
    {
        $v = Settings::get('channel_state_enforce');
        if ($v === null || $v === '') return true;
        return !in_array(strtolower((string) $v), ['0', 'false', 'off', 'no'], true);
    }

    /**
     * Kapalı işaretli olduğu hâlde çalışır durumda bulunan kanal çekirdeklerini tekrar kapatır.
     *
     * Sunucunun kendi başlatma betiği (ör. admin.sh) kanal seçimini her zaman ifade edemediği
     * için bu adım son söz sahibidir: operatörün bıraktığı duruma geri döndürür.
     * db ve auth'a asla dokunmaz.
     */
    public static function reconcileChannels(object $ssh, array $actor): array
    {
        if (!self::stateEnforceEnabled()) {
            return ['enabled' => false, 'stopped' => []];
        }
        $marked = self::manuallyStoppedCores();
        if (!$marked) {
            return ['enabled' => true, 'stopped' => []];
        }

        try {
            $cores = Profile::cores(Servers::profile($ssh->server));
            $status = Status::cached($ssh);
        } catch (Throwable) {
            return ['enabled' => true, 'stopped' => []];
        }

        $state = [];
        foreach (($status['services'] ?? []) as $svc) {
            $state[(string) ($svc['name'] ?? '')] = (string) ($svc['status'] ?? '');
        }

        $stopped = [];
        foreach ($cores as $c) {
            $name = (string) $c['name'];
            if (Profile::channelNumber($c) === null) continue;          // db / auth
            if (!in_array($name, $marked, true)) continue;
            if (($state[$name] ?? 'stopped') !== 'running') continue;
            try {
                $ssh->run(self::coreStopCommand($c), 10);
                $stopped[] = $name;
            } catch (Throwable) {}
        }

        if ($stopped) {
            Status::invalidate();
            Audit::log('channel.reconcile', $actor, implode(',', $stopped), [
                'reason' => 'Kanal kapalı işaretliydi ama çalışıyordu; operatörün bıraktığı duruma döndürüldü',
                'cores' => $stopped,
            ]);
        }

        return ['enabled' => true, 'stopped' => $stopped];
    }

    /** Çekirdeğin ayakta olup olmadığını "ALIVE"/"STOPPED" olarak basan komut (pure). */
    public static function coreAliveCommand(array $core): string
    {
        $dir = Ssh::q($core['path']);
        return "if [ -f $dir/pid ] && kill -0 \$(cat $dir/pid 2>/dev/null) 2>/dev/null; then echo 'ALIVE'; "
            . ($core['port'] ? "elif sockstat -46l -P tcp -p {$core['port']} 2>/dev/null | grep -E ':[0-9]+' >/dev/null; then echo 'ALIVE'; " : "")
            . "elif [ -n \"\$(fstat $dir 2>/dev/null | awk 'NR>1 {print \$3}')\" ]; then echo 'ALIVE'; "
            . "else echo 'STOPPED'; fi";
    }

    /** Yalnızca force ile kullanılan sert kapatma komutu (pure). */
    public static function coreForceKillCommand(array $core): string
    {
        $dir = Ssh::q($core['path']);
        return "for p in \$(fstat $dir 2>/dev/null | awk 'NR>1 {print \$3}'); do kill -9 \$p 2>/dev/null || true; done; "
            . ($core['port'] ? "for p in \$(sockstat -46l -P tcp -p {$core['port']} 2>/dev/null | awk 'NR>1 {print \$3}'); do kill -9 \$p 2>/dev/null || true; done; " : "")
            . "rm -f $dir/pid";
    }

    /**
     * Belirtilen kanallara ait game çekirdeklerini SIGINT ile güvenli şekilde kapatır.
     */
    public static function stopChannels(object $ssh, string $channels, array $actor, bool $force = false): array
    {
        $p = Servers::profile($ssh->server);
        $cores = Profile::cores($p);
        $resolved = self::resolveChannels($cores, $channels);

        $targetCores = [];
        foreach ($cores as $c) {
            $ch = Profile::channelNumber($c);
            if ($ch !== null && in_array($ch, $resolved, true)) {
                $targetCores[] = $c;
            }
        }

        $timeoutSec = (int) (Settings::get('channel_stop_timeout_sec') ?: 60);
        $timeoutSec = max(5, min(600, $timeoutSec));

        $tag = 'stop-ch';
        if (self::isJobRunning($ssh, $tag)) {
            throw new ApiError('Bir kanal kapatma işlemi hâlâ sürüyor. Lütfen tamamlanmasını bekleyin.', 409, 'job_running');
        }

        /*
         * Kapatma tek bir arka plan betiği olarak sunucuda çalışır.
         *
         * Eskiden her çekirdek için PHP tarafında sırayla $timeoutSec kadar beklenirdi; 6
         * çekirdekli bir seçim (ör. CH3 + CH4) 360 saniyeye kadar sürebildiği için istek
         * Api.php'deki set_time_limit(300) sınırına takılıyor ve kullanıcıya hiç yanıt
         * dönmüyordu. Artık yanıt anında döner, ilerleme iş kaydından (control/job) izlenir.
         */
        $steps = [];
        $steps[] = 'echo ' . Ssh::q('Kapatilacak kanallar: CH' . implode(', CH', $resolved)
            . ' (' . count($targetCores) . ' cekirdek, cekirdek basina en fazla ' . $timeoutSec . ' sn)');

        $report = [];
        foreach ($targetCores as $c) {
            $ch = Profile::channelNumber($c);
            $label = 'CH' . $ch . ' / ' . $c['name'];
            $alive = self::coreAliveCommand($c);

            $steps[] = 'echo ' . Ssh::q('--- ' . $label . ': SIGINT gonderiliyor');
            $steps[] = '( ' . self::coreStopCommand($c) . ' ) >/dev/null 2>&1 || true';
            $steps[] = 'i=0; while [ $i -lt ' . $timeoutSec . ' ]; do '
                . '[ "$(' . $alive . ')" = "STOPPED" ] && break; sleep 1; i=$((i+1)); done';

            if ($force) {
                $steps[] = 'if [ "$(' . $alive . ')" = "STOPPED" ]; then echo ' . Ssh::q($label . ': durdu')
                    . '; else ( ' . self::coreForceKillCommand($c) . ' ) >/dev/null 2>&1; echo '
                    . Ssh::q($label . ': yanit vermedi, zorla kapatildi') . '; fi';
            } else {
                $steps[] = 'if [ "$(' . $alive . ')" = "STOPPED" ]; then echo ' . Ssh::q($label . ': durdu')
                    . '; else echo ' . Ssh::q($label . ': UYARI - ' . $timeoutSec
                    . ' sn icinde kapanmadi, zorla kapatmayi deneyin') . '; fi';
            }

            $report[] = [
                'core' => $c['name'],
                'channel' => $ch,
                'status' => 'stopping',
            ];
        }

        // Niyet kaydı kalıcıdır: kanal, açıkça başlatılana kadar kapalı kalır.
        foreach ($targetCores as $c) {
            self::recordManualStop((string) $c['name'], (int) ($actor['id'] ?? 0));
        }

        $job = self::background($ssh, implode('; ', $steps), $tag);
        Status::invalidate();

        Audit::log('server.stop', $actor, 'CH: ' . implode(',', $resolved), [
            'channels' => $resolved,
            'cores' => array_column($targetCores, 'name'),
            'tag' => 'stop-ch',
            'force' => $force,
            'timeout_sec' => $timeoutSec,
            'report' => $report,
        ]);

        return [
            'ok' => true,
            'job' => $job,
            'channels' => $resolved,
            'timeout_sec' => $timeoutSec,
            'force' => $force,
            'report' => $report,
        ];
    }

    public static function service(Ssh $ssh, string $name, string $action, array $actor, bool $force = false): array
    {
        $p = Servers::profile($ssh->server);
        $core = null;
        foreach (Profile::cores($p) as $c) {
            if ($c['name'] === $name) {
                $core = $c;
                break;
            }
        }
        if ($core === null) {
            throw ApiError::notFound('Servis bulunamadı. Dizin yapısı değişmiş olabilir; sayfayı yenileyin.');
        }

        $tag = 'svc-' . preg_replace('/[^A-Za-z0-9_-]/', '', $core['name']);
        if (self::isJobRunning($ssh, $tag)) {
            throw new ApiError('Bu servis için bir işlem zaten yürütülüyor. Lütfen tamamlanmasını bekleyin.', 409, 'job_running');
        }

        // Bağımlılık kontrolü
        $status = Status::cached($ssh);
        $depCheck = self::analyzeDependencies($status['services'] ?? [], $name, $action);
        if (!$force && !empty($depCheck['blocking'])) {
            throw new ApiError($depCheck['warning'] ?? 'Bağımlılık hatası', 409, 'dependency_warning', $depCheck);
        }

        $dir = Ssh::q($core['path']);
        $bin = Ssh::q('./' . $core['bin']);
        $startCmd = "cd $dir && if [ -x ./vrunner ]; then ./vrunner --daemon --pid-path=pid --file={$core['bin']} >/dev/null 2>&1 & else chmod u+x $bin && nohup $bin </dev/null >/dev/null 2>&1 & fi";
        $stopCmd = self::coreStopCommand($core);
        $cmd = match ($action) {
            'start' => $startCmd,
            'stop' => $stopCmd,
            'restart' => "( $stopCmd ); sleep 5; $startCmd",
            default => throw ApiError::validation('action', 'Geçersiz işlem.'),
        };
        $job = self::background($ssh, $cmd, $tag);
        Audit::log('service.' . $action, $actor, $core['name']);

        if ($action === 'start' || $action === 'restart') {
            self::clearManualStop($core['name']);
            Events::resolveOpen(Events::TYPE_SERVICE_DOWN, $core['name'], "Servis manuel {$action} işlemi ile başlatıldı");
        }
        Status::invalidate();

        return ['job' => $job, 'warnings' => $depCheck['warnings'] ?? []];
    }

    /**
     * Arka plan görevinin hala sürüp sürmediğini denetler (aynı anda mükerrer tıklamayı önler).
     */
    public static function isJobRunning(object $ssh, string $tag): bool
    {
        $log = self::logPath($ssh, $tag);
        $cmd = 'if [ -f ' . Ssh::q($log) . ' ]; then '
            . 'if tail -n 2 ' . Ssh::q($log) . ' 2>/dev/null | grep -F "tamamlandı" >/dev/null; then echo "DONE"; '
            . 'elif pgrep -f ' . Ssh::q($tag . '.log') . ' >/dev/null 2>&1; then echo "RUNNING"; '
            . 'else echo "DONE"; fi; '
            . 'else echo "NOT_RUNNING"; fi';
        try {
            $res = $ssh->run($cmd, 5);
            return trim($res['out']) === 'RUNNING';
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Üç katmanlı CH/Servis sağlık analizi (Saf/Pure fonksiyon, fixture testlerine uygun).
     *
     * Katman 1: Process çalışıyor mu (PID, CPU, RAM)
     * Katman 2: Port dinliyor mu (Port, listening state, PID eşleşmesi)
     * Katman 3: Uygulama seviyesi sağlık (Crash/core varlığı, syserr hataları, uptime)
     *
     * @param array<string, mixed> $core
     * @param array<string, mixed>|null $procInfo
     * @param array<int, array{pid: int, comm: string}> $listeningPorts
     * @param array<int, array<string, mixed>> $crashes
     */
    public static function evaluateThreeLayers(
        array $core,
        ?array $procInfo,
        array $listeningPorts,
        array $crashes = [],
        ?string $syserrTail = null
    ): array {
        // 1. Process Katmanı
        $procAlive = $procInfo !== null && !empty($procInfo['pid']);
        $pid = $procAlive ? (int) $procInfo['pid'] : null;
        $layerProcess = [
            'alive' => $procAlive,
            'pid' => $pid,
            'cpu' => $procAlive ? (float) ($procInfo['cpu'] ?? 0) : null,
            'mem_mb' => $procAlive ? (float) ($procInfo['mem_mb'] ?? (round(($procInfo['rss_kb'] ?? 0) / 1024, 1))) : null,
            'uptime' => $procAlive ? ($procInfo['uptime'] ?? null) : null,
        ];

        // 2. Port Katmanı
        $port = isset($core['port']) && is_numeric($core['port']) ? (int) $core['port'] : null;
        $portListening = false;
        $matchedPid = null;
        if ($port !== null && isset($listeningPorts[$port])) {
            $portListening = true;
            $matchedPid = $listeningPorts[$port]['pid'] ?? null;
        }
        $layerPort = [
            'required' => $port !== null,
            'port' => $port,
            'listening' => $portListening,
            'matched_pid' => $matchedPid,
        ];

        // 3. Uygulama Katmanı
        $coreDir = rtrim((string) ($core['path'] ?? ''), '/');
        $matchingCrashes = [];
        $now = time();
        foreach ($crashes as $cr) {
            $crPath = (string) ($cr['path'] ?? '');
            $crDir = rtrim(dirname($crPath), '/');
            if ($crDir === $coreDir || str_contains($crPath, $coreDir)) {
                $matchingCrashes[] = $cr;
            }
        }

        $recentCrash = null;
        foreach ($matchingCrashes as $cr) {
            $mtime = (int) ($cr['mtime'] ?? 0);
            if ($mtime > $now - 86400) { // Son 24 saat
                $recentCrash = $cr;
                break;
            }
        }

        $syserrErrors = false;
        if ($syserrTail !== null && $syserrTail !== '') {
            if (preg_match('/(?i)\b(fatal|segfault|assertion|error|critical|abort)\b/', $syserrTail)) {
                $syserrErrors = true;
            }
        }

        $appStatus = 'healthy';
        if ($recentCrash !== null) {
            $appStatus = 'critical';
        } elseif ($syserrErrors) {
            $appStatus = 'degraded';
        }

        $layerApp = [
            'status' => $appStatus,
            'has_crash' => $recentCrash !== null,
            'crash_count' => count($matchingCrashes),
            'recent_crash' => $recentCrash,
            'syserr_errors' => $syserrErrors,
            'syserr_preview' => $syserrTail ? mb_substr(trim($syserrTail), -300) : null,
        ];

        // Genel Sağlık Durumu
        $overall = match (true) {
            !$procAlive && !$portListening => 'stopped',
            $procAlive && ($port === null || $portListening) && $appStatus === 'healthy' => 'healthy',
            $procAlive && ($port === null || $portListening) && ($appStatus === 'degraded' || $appStatus === 'critical') => 'degraded',
            default => 'desync', // Süreç var ama port dinlemiyor, veya port açık ama süreç yok
        };

        return [
            'process' => $layerProcess,
            'port' => $layerPort,
            'app' => $layerApp,
            'overall' => $overall,
        ];
    }

    /**
     * Bağımlılık sıralaması ve risk analizini yapar.
     *
     * @param array<int, array<string, mixed>> $services
     */
    public static function analyzeDependencies(array $services, string $targetName, string $action): array
    {
        $dbRunning = false;
        $authRunning = false;
        $runningCores = [];

        foreach ($services as $s) {
            $name = (string) ($s['name'] ?? '');
            $status = (string) ($s['status'] ?? 'stopped');
            $kind = (string) ($s['kind'] ?? '');

            if ($status === 'running') {
                $runningCores[] = $name;
                if ($name === 'db' || $kind === 'db') {
                    $dbRunning = true;
                }
                if ($name === 'auth' || $kind === 'auth') {
                    $authRunning = true;
                }
            }
        }

        $targetKind = 'game';
        if ($targetName === 'db' || str_contains($targetName, 'db')) {
            $targetKind = 'db';
        } elseif ($targetName === 'auth' || str_contains($targetName, 'auth')) {
            $targetKind = 'auth';
        }

        $blocking = false;
        $warnings = [];

        if ($action === 'start') {
            if ($targetKind !== 'db' && !$dbRunning) {
                $blocking = true;
                $warnings[] = "Veritabanı (DB) servisi çalışmıyor. '{$targetName}' başlatılmadan önce DB servisinin başlatılması zorunludur.";
            }
            if ($targetKind === 'game' && !$authRunning) {
                $warnings[] = "Giriş (Auth) servisi çalışmıyor. Oyuncular kanallara giriş yapamayabilir.";
            }
        } elseif ($action === 'stop') {
            if ($targetKind === 'db') {
                $dependents = array_filter($runningCores, static fn($n) => $n !== 'db');
                if (!empty($dependents)) {
                    $warnings[] = "DB servisi durdurulursa çalışan " . count($dependents) . " servis (" . implode(', ', array_slice($dependents, 0, 5)) . ") veri yazamaz ve kilitlenebilir.";
                }
            }
        }

        return [
            'can_proceed' => !$blocking,
            'blocking' => $blocking,
            'warning' => !empty($warnings) ? implode(' ', $warnings) : null,
            'warnings' => $warnings,
            'db_running' => $dbRunning,
            'auth_running' => $authRunning,
        ];
    }

    /**
     * Tüm CH'lerin ve servislerin 3 katmanlı sağlık haritasını döner.
     */
    public static function healthMap(Ssh $ssh): array
    {
        $p = Servers::profile($ssh->server);
        $cores = Profile::cores($p);
        $status = Status::cached($ssh);
        $crashes = Operations::crashList($ssh);

        $listeningPorts = [];
        $servicesByName = [];
        foreach ($status['services'] ?? [] as $s) {
            $servicesByName[$s['name']] = $s;
            if (!empty($s['port']) && ($s['status'] ?? '') === 'running') {
                $listeningPorts[(int) $s['port']] = ['pid' => (int) ($s['pid'] ?? 0), 'comm' => $s['bin'] ?? 'game'];
            }
        }

        $channels = [];
        $allCoresHealth = [];

        foreach ($cores as $c) {
            $name = $c['name'];
            $sInfo = $servicesByName[$name] ?? null;
            $health = self::evaluateThreeLayers($c, $sInfo, $listeningPorts, $crashes);

            // Kanal grubunu belirle (örn. ch1_core1 -> ch1, auth -> auth, db -> db)
            $chKey = 'general';
            if ($c['kind'] === 'db') {
                $chKey = 'DB';
            } elseif ($c['kind'] === 'auth') {
                $chKey = 'Auth';
            } elseif (preg_match('/(ch(?:annel)?[0-9]+)/i', $name, $m)) {
                $chKey = strtoupper($m[1]);
            } elseif (preg_match('/(game[0-9]*)/i', $name, $m)) {
                $chKey = strtoupper($m[1]);
            }

            $channels[$chKey][] = [
                'core' => $c,
                'health' => $health,
            ];
            $allCoresHealth[$name] = $health;
        }

        // Kanal bazlı özet durumlar
        $channelSummaries = [];
        foreach ($channels as $key => $items) {
            $overallStates = array_column(array_column($items, 'health'), 'overall');
            $chState = 'healthy';
            if (in_array('desync', $overallStates, true) || in_array('degraded', $overallStates, true)) {
                $chState = 'degraded';
            } elseif (in_array('stopped', $overallStates, true)) {
                $chState = count(array_filter($overallStates, fn($s) => $s === 'stopped')) === count($overallStates) ? 'stopped' : 'partial';
            }

            $channelSummaries[$key] = [
                'name' => $key,
                'state' => $chState,
                'cores' => $items,
                'total_cores' => count($items),
            ];
        }

        return [
            'checked_at' => $status['checked_at'] ?? time(),
            'channels' => $channelSummaries,
            'cores' => $allCoresHealth,
            'crashes_total' => count($crashes),
            'summary' => $status['summary'] ?? [],
        ];
    }

    /**
     * Tek bir servis için detaylı servis kartı bilgilerini döner.
     */
    public static function serviceCard(Ssh $ssh, string $name): array
    {
        $p = Servers::profile($ssh->server);
        $target = null;
        foreach (Profile::cores($p) as $c) {
            if ($c['name'] === $name) {
                $target = $c;
                break;
            }
        }
        if ($target === null) {
            throw ApiError::notFound("Servis bulunamadı: {$name}");
        }

        $healthMap = self::healthMap($ssh);
        $health = $healthMap['cores'][$name] ?? null;

        // Son syserr log satırları
        $syserrTail = null;
        try {
            $syserrPath = $target['path'] . '/syserr';
            $res = $ssh->run("tail -n 20 " . Ssh::q($syserrPath) . " 2>/dev/null", 5);
            $syserrTail = trim($res['out']);
        } catch (Throwable) {
            // ignore
        }

        // Audit geçmişi
        $auditHistory = [];
        if (Db::configured()) {
            try {
                $auditHistory = Db::all(
                    'SELECT action, username, created_at, meta FROM audit WHERE target = ? ORDER BY id DESC LIMIT 10',
                    [$name]
                );
            } catch (Throwable) {
                // ignore
            }
        }

        $status = Status::cached($ssh);
        $depAnalysis = self::analyzeDependencies($status['services'] ?? [], $name, 'start');

        return [
            'core' => $target,
            'health' => $health,
            'dependencies' => $depAnalysis,
            'syserr_tail' => $syserrTail,
            'audit_history' => $auditHistory,
        ];
    }

    public static function quick(Ssh $ssh, string $id, array $actor, bool $force = false): array
    {
        $p = Servers::profile($ssh->server);
        $q = [Ssh::class, 'q'];
        $root = Profile::get('root', $p);
        $questDir = Profile::get('quest', $p);
        $backupDir = Profile::get('backup', $p);

        if ($id === 'pkg_install' && !$force) {
            $checkCmd = 'pkg info cryptopp ccache gmake devil lzo2 python27 makedepend binutils 2>/dev/null';
            $checkOut = trim($ssh->run($checkCmd, 10)['out'] ?? '');
            $installed = [];
            foreach (['cryptopp', 'ccache', 'gmake', 'devil', 'lzo2', 'python27', 'makedepend', 'binutils'] as $pkg) {
                if (stripos($checkOut, $pkg) !== false) {
                    $installed[] = $pkg;
                }
            }
            if (count($installed) >= 3) {
                return [
                    'already_installed' => true,
                    'installed_packages' => $installed,
                    'message' => 'Gerekli derleme ve sistem paketleri (' . implode(', ', $installed) . ' vb.) sunucunuzda zaten kurulu durumda. Tekrar kurmanıza gerek yoktur.',
                ];
            }
        }

        $result = match ($id) {
            'quest' => ['output' => self::foreground($ssh, 'if [ -f /usr/home/admin.sh ]; then cd /usr/home && sh admin.sh 4; elif [ -f ' . $q($root . '/main/admin_panel.py') . ' ]; then cd ' . $q($root . '/main') . ' && python3 admin_panel.py 777; elif [ -f ' . $q($questDir . '/make.sh') . ' ]; then cd ' . $q($questDir) . ' && sh make.sh; elif [ -f ' . $q($questDir . '/pre_qc.py') . ' ]; then cd ' . $q($questDir) . ' && python3 pre_qc.py -ac; else cd ' . $q($questDir) . ' && if [ -r quest_list ]; then rm -rf object && mkdir object && while read l; do [ -n "$l" ] && ./qc "$l"; done < quest_list; fi; fi', 300)],
            'backup' => ['job' => self::background(
                $ssh,
                'if [ -f /usr/home/admin.sh ]; then cd /usr/home && sh admin.sh 5; elif [ -f ' . $q($root . '/main/admin_panel.py') . ' ]; then cd ' . $q($root . '/main') . ' && python3 admin_panel.py 5; else mkdir -p ' . $q($backupDir) . ' && tar -czf ' . $q($backupDir) . '/oyun_$(date +%Y-%m-%d_%H%M).tar.gz ' . $q(Profile::get('srv', $p)) . ' ' . $q(Profile::get('share', $p)) . ' && ls -lh ' . $q($backupDir) . ' | tail -n 5; fi',
                'backup'
            )],
            'cores' => ['output' => self::foreground($ssh, 'find ' . $q($root) . ' -name "*.core" -type f -mtime -7 -exec ls -lh {} \; 2>/dev/null | head -n 50; echo "---"; echo "Son 7 günde oluşan core dosyaları listelendi."', 120)],
            'cleanall' => ['output' => self::foreground($ssh, 'if [ -f ' . $q($root . '/main/admin_panel.py') . ' ]; then cd ' . $q($root . '/main') . ' && python3 admin_panel.py 33; elif [ -f ' . $q($root . '/clear.py') . ' ]; then cd ' . $q($root) . ' && python3 clear.py; else ' . self::clearCommand($p) . '; fi', 180)],
            'db_backup' => ['job' => self::background($ssh, 'if [ -f ' . $q($root . '/main/admin_panel.py') . ' ]; then cd ' . $q($root . '/main') . ' && python3 admin_panel.py 4; elif [ -d ' . $q($root . '/baks/db') . ' ]; then make -C ' . $q($root . '/baks/db') . ' dump; else mkdir -p ' . $q($backupDir) . ' && mysqldump --all-databases | gzip > ' . $q($backupDir . '/mysql_$(date +%Y-%m-%d_%H%M).sql.gz') . '; fi', 'db_backup')],
            'gen' => ['output' => self::foreground($ssh, 'if [ -f ' . $q($root . '/main/admin_panel.py') . ' ]; then cd ' . $q($root . '/main') . ' && python3 admin_panel.py 666; elif [ -f ' . $q($root . '/gen.py') . ' ]; then cd ' . $q($root) . ' && python3 gen.py; else echo "gen.py bulunamadı."; fi', 120)],
            'search_ports' => ['output' => self::foreground($ssh, 'if [ -f ' . $q($root . '/main/admin_panel.py') . ' ]; then cd ' . $q($root . '/main') . ' && python3 admin_panel.py 999; else grep -r "PORT" ' . $q($root) . '/srv1/ 2>/dev/null | head -n 40; fi', 120)],
            'symlink' => ['output' => self::foreground($ssh, 'if [ -f ' . $q($root . '/main/admin_panel.py') . ' ]; then cd ' . $q($root . '/main') . ' && python3 admin_panel.py 888; else echo "symlink betiği bulunamadı."; fi', 120)],
            'fullrestart' => ['job' => self::background($ssh, 'if [ -f /usr/home/admin.sh ]; then cd /usr/home && sh admin.sh 2 && sleep 2 && sh admin.sh 1; elif [ -f ' . $q($root . '/main/admin_panel.py') . ' ]; then cd ' . $q($root . '/main') . ' && python3 admin_panel.py 111b; else ' . Profile::get('clear', $p) . ' && ' . Profile::get('stop', $p) . ' && sleep 3 && ' . Profile::get('start', $p) . '; fi', 'fullrestart')],
            'pkg_install' => ['job' => self::background($ssh, 'pkg install -y boost-all cryptopp ccache llvm-devel gmake devil lzo2 python27 openssl makedepend subversion binutils', 'pkg_install')],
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

    private static function logDir(object $ssh): string
    {
        $u = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($ssh->server['username'] ?? 'default'));
        return '/var/tmp/m2panel-' . ($u !== '' ? $u : 'default');
    }

    private static function logPath(object $ssh, string $tag): string
    {
        return self::logDir($ssh) . '/' . $tag . '.log';
    }

    /**
     * Detached run: output goes to a log file, nohup survives the SSH session closing, and the
     * request returns immediately (start scripts keep running for a long time).
     */
    private static function background(object $ssh, string $cmd, string $tag): string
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
