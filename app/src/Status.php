<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

/** Server health and per-service state, collected with a single SSH command (FreeBSD). */
final class Status
{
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
        $s[] = 'sysctl hw.ncpu hw.physmem hw.pagesize vm.stats.vm.v_free_count vm.stats.vm.v_inactive_count vm.stats.vm.v_cache_count vm.stats.vm.v_laundry_count kern.boottime vm.loadavg 2>/dev/null';
        $s[] = 'echo @@CP1; sysctl -n kern.cp_time 2>/dev/null; sleep 0.5; echo @@CP2; sysctl -n kern.cp_time 2>/dev/null';
        $s[] = 'echo @@DF; df -k ' . $q($root) . ' 2>/dev/null | tail -n 1';
        $s[] = 'echo @@PS; ps -ax -o pid= -o pcpu= -o rss= -o etime= -o command= 2>/dev/null || ps -axo pid=,pcpu=,rss=,etime=,comm= 2>/dev/null';
        $s[] = 'echo @@PID';
        foreach ($cores as $c) {
            $s[] = 'printf "%s\t%s\n" ' . $q($c['path']) . ' "$(cat ' . $q($c['path'] . '/pid') . ' 2>/dev/null | head -n 1)"';
        }
        if ($ports) {
            $s[] = 'echo @@PORTS; sockstat -46l -P tcp -p ' . implode(',', $ports) . ' 2>/dev/null';
        }
        if ($gamePorts) {
            $s[] = 'echo @@CONN; sockstat -46c -P tcp -p ' . implode(',', $gamePorts) . ' 2>/dev/null | tail -n +2 | wc -l';
        }
        $s[] = 'echo @@END';

        $res = $ssh->run(implode("\n", $s), 30);
        $sec = self::sections($res['out']);

        $sys = [];
        foreach ($sec['SYS'] ?? [] as $line) {
            if (preg_match('/^([\w.]+):\s*(.*)$/', $line, $m)) {
                $sys[$m[1]] = trim($m[2]);
            }
        }
        $ps = [];
        foreach ($sec['PS'] ?? [] as $line) {
            if (preg_match('/^\s*(\d+)\s+([\d.]+)\s+(\d+)\s+(\S+)\s+(.+)$/', $line, $m)) {
                $ps[(int) $m[1]] = ['cpu' => (float) $m[2], 'rss_kb' => (int) $m[3], 'uptime' => self::etime($m[4]), 'comm' => trim($m[5])];
            }
        }
        $pidFiles = [];
        foreach ($sec['PID'] ?? [] as $line) {
            [$path, $pid] = array_pad(explode("\t", $line, 2), 2, '');
            $pidFiles[$path] = ctype_digit(trim($pid)) ? (int) trim($pid) : null;
        }
        $listening = [];
        foreach ($sec['PORTS'] ?? [] as $line) {
            $cols = preg_split('/\s+/', trim($line)) ?: [];
            if (count($cols) >= 6 && ctype_digit($cols[2]) && preg_match('/:(\d+)$/', $cols[5], $m)) {
                $listening[(int) $m[1]] ??= ['pid' => (int) $cols[2], 'comm' => $cols[1]];
            }
        }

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

        return [
            'checked_at' => time(),
            'method' => $method,
            'services' => $services,
            'summary' => ['state' => $summaryState, 'running' => $running, 'total' => $total],
            'metrics' => self::metrics($sys, $sec, $ps, $p),
        ];
    }

    private static function metrics(array $sys, array $sec, array $ps, array $p): array
    {
        $ncpu = isset($sys['hw.ncpu']) ? (int) $sys['hw.ncpu'] : null;
        $phys = isset($sys['hw.physmem']) ? (int) $sys['hw.physmem'] : null;
        $page = isset($sys['hw.pagesize']) ? (int) $sys['hw.pagesize'] : 4096;
        $memUsed = null;
        if ($phys !== null && isset($sys['vm.stats.vm.v_free_count'])) {
            $freePages = (int) $sys['vm.stats.vm.v_free_count']
                + (int) ($sys['vm.stats.vm.v_inactive_count'] ?? 0)
                + (int) ($sys['vm.stats.vm.v_cache_count'] ?? 0);
            $memUsed = max(0, $phys - $freePages * $page);
        }
        $load = null;
        if (isset($sys['vm.loadavg']) && preg_match_all('/[\d.]+/', $sys['vm.loadavg'], $m) && count($m[0]) >= 3) {
            $load = array_map('floatval', array_slice($m[0], 0, 3));
        }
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

        $disk = null;
        $cols = preg_split('/\s+/', trim($sec['DF'][0] ?? '')) ?: [];
        if (count($cols) >= 4 && ctype_digit($cols[1]) && ctype_digit($cols[2])) {
            $disk = ['total' => (int) $cols[1] * 1024, 'used' => (int) $cols[2] * 1024, 'mount' => end($cols)];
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
            'boot_time' => $boot,
            'uptime_sec' => $uptimeSec,
            'server_time' => $serverTime,
            'connections' => $conn,
            'game_processes' => self::countProgram($ps, $p['game']),
        ];
    }

    /** @return array<string, string[]> lines grouped by @@MARKER */
    private static function sections(string $out): array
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

    /** "user nice sys intr idle" → int[5] */
    private static function cpTime(string $line): ?array
    {
        $parts = preg_split('/\s+/', trim($line)) ?: [];
        if (count($parts) < 5) {
            return null;
        }
        return array_map('intval', array_slice($parts, 0, 5));
    }

    /** ps etime "[[dd-]hh:]mm:ss" → seconds */
    private static function etime(string $s): ?int
    {
        if (!preg_match('/^(?:(\d+)-)?(?:(\d+):)?(\d+):(\d+)$/', $s, $m)) {
            return null;
        }
        return ((int) ($m[1] ?: 0)) * 86400 + ((int) ($m[2] ?: 0)) * 3600 + (int) $m[3] * 60 + (int) $m[4];
    }

    /** FreeBSD truncates comm to 19 characters. */
    private static function sameProgram(string $comm, string $bin): bool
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

    private static function countProgram(array $ps, string $bin): int
    {
        return count(array_filter($ps, static fn($p) => self::sameProgram($p['comm'], $bin)));
    }
}
