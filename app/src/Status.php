<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use Throwable;

/**
 * Server health and per-service state, collected via SSH (FreeBSD priority, Linux secondary).
 * Pure parsers are testable with fixtures without requiring a live server.
 */
final class Status
{
    public const CACHE_TTL = 3; // saniye (hızlı canlı güncelleme)

    /**
     * Canlı sunucudan tüm metrikleri ve servis durumlarını toplar.
     */
    public static function collect(Ssh $ssh): array
    {
        $p = Servers::profile($ssh->server);
        $cores = Profile::cores($p);
        $root = Profile::get('root', $p);
        $ports = array_values(array_unique(array_filter(array_column($cores, 'port'))));
        $gamePorts = array_values(array_unique(array_filter(array_map(
            static fn($c) => $c['kind'] === 'game' ? $c['port'] : null, $cores
        ))));

        $q = [Ssh::class, 'q'];
        $s = [];
        $s[] = 'echo @@TIME; date +%s 2>/dev/null';
        $s[] = 'echo @@UNAME; uname -srm 2>/dev/null';
        $s[] = 'echo @@SYS';
        $s[] = 'sysctl hw.ncpu hw.physmem hw.pagesize vm.stats.vm.v_page_count vm.stats.vm.v_free_count vm.stats.vm.v_inactive_count vm.stats.vm.v_cache_count vm.stats.vm.v_laundry_count kern.boottime vm.loadavg 2>/dev/null || cat /proc/meminfo /proc/loadavg /proc/uptime 2>/dev/null';
        $s[] = 'echo @@CP1; sysctl -n kern.cp_time 2>/dev/null; sleep 0.5; echo @@CP2; sysctl -n kern.cp_time 2>/dev/null';
        $s[] = 'echo @@DF; df -k ' . $q($root) . ' 2>/dev/null | tail -n 1';
        $s[] = 'echo @@SWAP; swapinfo -k 2>/dev/null || cat /proc/swaps 2>/dev/null';
        $s[] = 'echo @@NET; netstat -inb 2>/dev/null || cat /proc/net/dev 2>/dev/null';
        $s[] = 'echo @@PS; ps -ax -o pid= -o pcpu= -o rss= -o etime= -o command= 2>/dev/null || ps -axo pid=,pcpu=,rss=,etime=,comm= 2>/dev/null';
        $s[] = 'echo @@PID';
        foreach ($cores as $c) {
            $s[] = 'printf "%s\t%s\n" ' . $q($c['path']) . ' "$(cat ' . $q($c['path'] . '/pid') . ' 2>/dev/null | head -n 1)"';
        }
        if ($ports) {
            $s[] = 'echo @@PORTS; sockstat -46l -P tcp -p ' . implode(',', $ports) . ' 2>/dev/null || ss -tlpn 2>/dev/null';
        }
        if ($gamePorts) {
            $s[] = 'echo @@CONN; sockstat -46c -P tcp -p ' . implode(',', $gamePorts) . ' 2>/dev/null | tail -n +2 | wc -l';
        }
        $s[] = 'echo @@END';

        $res = $ssh->run(implode("\n", $s), 30);
        $sec = self::sections($res['out']);

        $sys = self::parseFreeBsdSysctl($sec['SYS'] ?? []);
        $ps = self::parsePs($sec['PS'] ?? []);

        $pidFiles = [];
        foreach ($sec['PID'] ?? [] as $line) {
            [$path, $pid] = array_pad(explode("\t", $line, 2), 2, '');
            $pidFiles[$path] = ctype_digit(trim($pid)) ? (int) trim($pid) : null;
        }

        $listening = self::parsePorts($sec['PORTS'] ?? []);

        $method = $p['check'];
        $services = [];
        $running = 0;
        $unknown = 0;
        foreach ($cores as $c) {
            $pid = null;
            $state = 'stopped';
            $filePid = $pidFiles[$c['path']] ?? null;
            $fileAlive = $filePid !== null && isset($ps[$filePid]) && self::sameProgram($ps[$filePid]['comm'], $c['bin']);

            if ($method === 'port' && $c['port'] !== null) {
                if (isset($listening[$c['port']])) {
                    $state = 'running';
                    $pid = $listening[$c['port']]['pid'];
                } elseif ($fileAlive) {
                    $state = 'running';
                    $pid = $filePid;
                }
            } elseif ($fileAlive) {
                $state = 'running';
                $pid = $filePid;
            } elseif ($method === 'process' && $filePid === null) {
                $state = self::countProgram($ps, $c['bin']) > 0 ? 'unknown' : 'stopped';
            }

            $proc = $pid !== null ? ($ps[$pid] ?? null) : null;
            if ($state === 'running') {
                $running++;
            } elseif ($state === 'unknown') {
                $unknown++;
            }
            $services[] = $c + [
                'status' => $state,
                'pid' => $pid,
                'cpu' => $proc['cpu'] ?? null,
                'mem_mb' => $proc ? round($proc['rss_kb'] / 1024, 1) : null,
                'uptime' => $proc['uptime'] ?? null,
            ];
        }
        $total = count($cores);
        $summaryState = match (true) {
            $total === 0 => 'unknown',
            $running === $total => 'running',
            $running === 0 && $unknown === 0 => 'stopped',
            $running === 0 => 'unknown',
            default => 'partial',
        };

        $result = [
            'checked_at' => time(),
            'method' => $method,
            'services' => $services,
            'summary' => ['state' => $summaryState, 'running' => $running, 'total' => $total],
            'metrics' => self::metrics($sys, $sec, $ps, $p),
            'stale' => false,
            'age_seconds' => 0,
        ];

        // Cache dosyasını güncelle
        self::saveCache($result);

        return $result;
    }

    /**
     * Cache'ten veya canlı sunucudan verileri döndürür.
     * Bayat veri (stale) durumunu net olarak bildirir.
     */
    public static function cached(Ssh|\Closure|null $ssh = null, bool $force = false): array
    {
        $now = time();
        $cached = self::readCache();

        if ($cached !== null && !$force) {
            $age = $now - (int) ($cached['checked_at'] ?? 0);
            if ($age <= self::CACHE_TTL) {
                $cached['stale'] = false;
                $cached['age_seconds'] = $age;
                return $cached;
            }
        }

        // Cache eski veya force istenmişse ve SSH varsa canlı çek
        if ($ssh !== null) {
            try {
                $sshObj = $ssh instanceof \Closure ? $ssh() : $ssh;
                return self::collect($sshObj);
            } catch (Throwable $e) {
                if ($cached !== null) {
                    $age = $now - (int) ($cached['checked_at'] ?? 0);
                    $cached['stale'] = true;
                    $cached['stale_reason'] = 'Canlı veri alınamadı, SSH bağlantı hatası: ' . $e->getMessage();
                    $cached['age_seconds'] = $age;
                    return $cached;
                }
                throw $e;
            }
        }

        // SSH yoksa ve mevcut cache varsa bayat olarak dön
        if ($cached !== null) {
            $age = $now - (int) ($cached['checked_at'] ?? 0);
            $cached['stale'] = $age > self::CACHE_TTL;
            $cached['stale_reason'] = $age > self::CACHE_TTL ? "Veri {$age} saniyedir güncellenmedi (beklenen: <" . self::CACHE_TTL . "s)" : null;
            $cached['age_seconds'] = $age;
            return $cached;
        }

        return [
            'checked_at' => null,
            'method' => 'unknown',
            'services' => [],
            'summary' => ['state' => 'unknown', 'running' => 0, 'total' => 0],
            'metrics' => [],
            'stale' => true,
            'stale_reason' => 'Henüz toplanmış sunucu metriği bulunamadı.',
            'age_seconds' => null,
        ];
    }

    public static function invalidate(): void
    {
        $file = Config::storage('tmp/server_metrics_cache.json');
        if (is_file($file)) {
            @unlink($file);
        }
    }

    private static function saveCache(array $data): void
    {
        @file_put_contents(
            Config::storage('tmp/server_metrics_cache.json'),
            json_encode($data, JSON_UNESCAPED_SLASHES)
        );
    }

    private static function readCache(): ?array
    {
        $file = Config::storage('tmp/server_metrics_cache.json');
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        return is_array($data) ? $data : null;
    }

    private static function metrics(array $sys, array $sec, array $ps, array $p): array
    {
        $ncpu = isset($sys['hw.ncpu']) ? (int) $sys['hw.ncpu'] : null;
        $page = isset($sys['hw.pagesize']) ? (int) $sys['hw.pagesize'] : 4096;
        $pageCount = isset($sys['vm.stats.vm.v_page_count']) ? (int) $sys['vm.stats.vm.v_page_count'] : 0;
        $phys = $pageCount > 0 ? (int) ($pageCount * $page) : (isset($sys['hw.physmem']) ? (int) $sys['hw.physmem'] : null);
        $memUsed = null;
        if ($phys !== null && isset($sys['vm.stats.vm.v_free_count'])) {
            $freePages = (int) $sys['vm.stats.vm.v_free_count']
                + (int) ($sys['vm.stats.vm.v_inactive_count'] ?? 0)
                + (int) ($sys['vm.stats.vm.v_cache_count'] ?? 0);
            $memUsed = max(0, $phys - (int) ($freePages * $page));
        }

        $load = self::parseLoadavg($sys['vm.loadavg'] ?? '');

        $serverTime = isset($sec['TIME'][0]) && ctype_digit(trim($sec['TIME'][0])) ? (int) trim($sec['TIME'][0]) : time();
        $boot = isset($sys['kern.boottime']) && preg_match('/sec\s*=\s*(\d+)/', $sys['kern.boottime'], $m) ? (int) $m[1] : null;
        $uptimeSec = $boot ? max(0, $serverTime - $boot) : null;

        $cpu = null;
        $a = self::cpTime($sec['CP1'][0] ?? '');
        $b = self::cpTime($sec['CP2'][0] ?? '');
        if ($a && $b) {
            $total = array_sum($b) - array_sum($a);
            $idle = $b[4] - $a[4];
            if ($total > 0) {
                $cpu = round(max(0, min(100, 100 * (1 - $idle / $total))), 1);
            }
        }

        $disk = self::parseDf($sec['DF'][0] ?? '');
        $swap = self::parseSwapinfo($sec['SWAP'] ?? []);
        $net = self::parseNetstat($sec['NET'] ?? []);
        if (empty($net)) {
            $net = self::parseProcNetDev($sec['NET'] ?? []);
        }

        $conn = isset($sec['CONN'][0]) && ctype_digit(trim($sec['CONN'][0])) ? (int) trim($sec['CONN'][0]) : null;

        return [
            'system' => $sec['UNAME'][0] ?? null,
            'cpu_pct' => $cpu,
            'ncpu' => $ncpu,
            'load' => $load,
            'mem_total' => $phys,
            'mem_used' => $memUsed,
            'disk' => $disk,
            'swap' => $swap,
            'network' => $net,
            'boot_time' => $boot,
            'uptime_sec' => $uptimeSec,
            'server_time' => $serverTime,
            'connections' => $conn,
            'game_processes' => self::countProgram($ps, $p['game']),
        ];
    }

    /* =====================================================================
       Saf (Pure) Ayrıştırıcı Fonksiyonlar (Fixture Testleri İçin)
       ===================================================================== */

    /** @return array<string, string[]> lines grouped by @@MARKER */
    public static function sections(string $out): array
    {
        $sections = [];
        $current = null;
        foreach (preg_split('/\R/', $out) ?: [] as $line) {
            if (preg_match('/^@@([A-Z0-9]+)$/', trim($line), $m)) {
                $current = $m[1];
                $sections[$current] = [];
                continue;
            }
            if ($current !== null && trim($line) !== '') {
                $sections[$current][] = rtrim($line);
            }
        }
        return $sections;
    }

    /** FreeBSD sysctl çıktısını anahtar-değer sözlüğüne çevirir. */
    public static function parseFreeBsdSysctl(array $lines): array
    {
        $sys = [];
        foreach ($lines as $line) {
            if (preg_match('/^([\w.]+):\s*(.*)$/', $line, $m)) {
                $sys[$m[1]] = trim($m[2]);
            }
        }
        return $sys;
    }

    /** df -k çıktısını ayrıştırır (FreeBSD ve Linux uyumlu). */
    public static function parseDf(string $line): ?array
    {
        $cols = preg_split('/\s+/', trim($line)) ?: [];
        if (count($cols) < 5) {
            return null;
        }
        // FreeBSD: Filesystem 1024-blocks Used Avail Capacity Mounted on
        // Linux:   Filesystem 1K-blocks   Used Available Use% Mounted on
        if (ctype_digit($cols[1]) && ctype_digit($cols[2])) {
            $totalKb = (int) $cols[1];
            $usedKb = (int) $cols[2];
            $availKb = isset($cols[3]) && ctype_digit($cols[3]) ? (int) $cols[3] : max(0, $totalKb - $usedKb);
            $mount = end($cols);
            $pct = $totalKb > 0 ? round(($usedKb / $totalKb) * 100, 1) : 0.0;

            return [
                'total' => $totalKb * 1024,
                'used' => $usedKb * 1024,
                'free' => $availKb * 1024,
                'pct' => $pct,
                'mount' => $mount,
            ];
        }
        return null;
    }

    /** ps çıktısını (pid, pcpu, rss_kb, etime, comm) ayrıştırır. */
    public static function parsePs(array $lines): array
    {
        $ps = [];
        foreach ($lines as $line) {
            if (preg_match('/^\s*(\d+)\s+([\d.]+)\s+(\d+)\s+(\S+)\s+(.+)$/', $line, $m)) {
                $ps[(int) $m[1]] = [
                    'cpu' => (float) $m[2],
                    'rss_kb' => (int) $m[3],
                    'uptime' => self::etime($m[4]),
                    'comm' => trim($m[5]),
                ];
            }
        }
        return $ps;
    }

    /** sockstat / ss dinlenen port çıktısını ayrıştırır. */
    public static function parsePorts(array $lines): array
    {
        $listening = [];
        foreach ($lines as $line) {
            $line = trim($line);
            // FreeBSD sockstat: USER COMMAND PID FD PROTO LOCAL ADDRESS FOREIGN ADDRESS
            $cols = preg_split('/\s+/', $line) ?: [];
            if (count($cols) >= 6 && ctype_digit($cols[2]) && preg_match('/:(\d+)$/', $cols[5], $m)) {
                $listening[(int) $m[1]] ??= ['pid' => (int) $cols[2], 'comm' => $cols[1]];
                continue;
            }
            // Linux ss: LISTEN 0 128 0.0.0.0:13000 0.0.0.0:* users:(("game",pid=1234,fd=4))
            if (preg_match('/:(\d+)\s+.*pid=(\d+)/', $line, $m)) {
                $comm = preg_match('/"([^"]+)"/', $line, $cm) ? $cm[1] : 'unknown';
                $listening[(int) $m[1]] ??= ['pid' => (int) $m[2], 'comm' => $comm];
            }
        }
        return $listening;
    }

    /** FreeBSD swapinfo -k çıktısını ayrıştırır. */
    public static function parseSwapinfo(array $lines): ?array
    {
        // Örnek: Device 1K-blocks Used Avail Capacity
        //        /dev/ada0p3 2097152 0 2097152 0%
        foreach ($lines as $line) {
            $cols = preg_split('/\s+/', trim($line)) ?: [];
            if (count($cols) >= 4 && ctype_digit($cols[1]) && ctype_digit($cols[2])) {
                $total = (int) $cols[1] * 1024;
                $used = (int) $cols[2] * 1024;
                return [
                    'total' => $total,
                    'used' => $used,
                    'free' => max(0, $total - $used),
                    'pct' => $total > 0 ? round(($used / $total) * 100, 1) : 0.0,
                ];
            }
        }
        return null;
    }

    /** FreeBSD netstat -inb çıktısını ayrıştırır. */
    public static function parseNetstat(array $lines): array
    {
        // Name Mtu Network Address Ipkts Ierrs Idrop Ibytes Opkts Oerrs Obytes Coll
        // em0  1500 <Link#1> ... 12345 0 0 1024000 54321 0 2048000 0
        $interfaces = [];
        foreach ($lines as $line) {
            $cols = preg_split('/\s+/', trim($line)) ?: [];
            if (count($cols) >= 11 && str_contains($cols[2] ?? '', '<Link')) {
                $iface = $cols[0];
                if ($iface === 'lo0') {
                    continue; // loopback atla
                }
                $ibytes = isset($cols[7]) && ctype_digit($cols[7]) ? (int) $cols[7] : 0;
                $obytes = isset($cols[10]) && ctype_digit($cols[10]) ? (int) $cols[10] : 0;
                $interfaces[$iface] = [
                    'rx_bytes' => $ibytes,
                    'tx_bytes' => $obytes,
                ];
            }
        }
        return $interfaces;
    }

    /** Linux /proc/net/dev çıktısını ayrıştırır. */
    public static function parseProcNetDev(array $lines): array
    {
        $interfaces = [];
        foreach ($lines as $line) {
            if (preg_match('/^\s*([a-zA-Z0-9_-]+):\s*(\d+)\s+\d+\s+\d+\s+\d+\s+\d+\s+\d+\s+\d+\s+\d+\s+(\d+)/', $line, $m)) {
                $iface = $m[1];
                if ($iface === 'lo') {
                    continue;
                }
                $interfaces[$iface] = [
                    'rx_bytes' => (int) $m[2],
                    'tx_bytes' => (int) $m[3],
                ];
            }
        }
        return $interfaces;
    }

    /** Linux /proc/meminfo çıktısını ayrıştırır. */
    public static function parseProcMeminfo(array $lines): array
    {
        $info = [];
        foreach ($lines as $line) {
            if (preg_match('/^(\w+):\s*(\d+)/', $line, $m)) {
                $info[$m[1]] = (int) $m[2] * 1024; // kB -> Bytes
            }
        }
        $total = $info['MemTotal'] ?? 0;
        $avail = $info['MemAvailable'] ?? ($info['MemFree'] ?? 0);
        $used = max(0, $total - $avail);

        $swapTotal = $info['SwapTotal'] ?? 0;
        $swapFree = $info['SwapFree'] ?? 0;
        $swapUsed = max(0, $swapTotal - $swapFree);

        return [
            'mem_total' => $total,
            'mem_used' => $used,
            'swap_total' => $swapTotal,
            'swap_used' => $swapUsed,
        ];
    }

    /** Load average değerini ayrıştırır (1, 5, 15 dk). */
    public static function parseLoadavg(string $str): ?array
    {
        if (preg_match_all('/[\d.]+/', $str, $m) && count($m[0]) >= 3) {
            return array_map('floatval', array_slice($m[0], 0, 3));
        }
        return null;
    }

    /** "user nice sys intr idle" → int[5] */
    public static function cpTime(string $line): ?array
    {
        $parts = preg_split('/\s+/', trim($line)) ?: [];
        if (count($parts) < 5) {
            return null;
        }
        return array_map('intval', array_slice($parts, 0, 5));
    }

    /** ps etime "[[dd-]hh:]mm:ss" → seconds */
    public static function etime(string $s): ?int
    {
        if (!preg_match('/^(?:(\d+)-)?(?:(\d+):)?(\d+):(\d+)$/', $s, $m)) {
            return null;
        }
        return ((int) ($m[1] ?: 0)) * 86400 + ((int) ($m[2] ?: 0)) * 3600 + (int) $m[3] * 60 + (int) $m[4];
    }

    /** FreeBSD truncates comm to 19 characters. */
    public static function sameProgram(string $comm, string $bin): bool
    {
        if ($comm === $bin || (strlen($comm) >= 19 && str_starts_with($bin, $comm))) {
            return true;
        }
        if (str_contains($comm, $bin) || str_contains($bin, $comm)) {
            return true;
        }
        // Match Metin2 MartySama and custom core names (srv1-ch1-core1, srv1-auth, etc.)
        if (($bin === 'game' || str_contains($bin, 'game')) && (str_contains($comm, 'core') || str_contains($comm, 'chan') || str_contains($comm, 'auth'))) {
            return true;
        }
        if (($bin === 'db' || str_contains($bin, 'db')) && str_contains($comm, 'db')) {
            return true;
        }
        return false;
    }

    public static function countProgram(array $ps, string $bin): int
    {
        return count(array_filter($ps, static fn($p) => self::sameProgram($p['comm'], $bin)));
    }
}
