<?php
declare(strict_types=1);

namespace M2;

final class DiskHealth
{
    /**
     * zpool list -H çıktısını ayrıştırır (Saf fonksiyon).
     * Format: name  size  alloc  free  frag  cap  dedup  health  altroot
     */
    public static function parseZpoolList(string $raw): array
    {
        $pools = [];
        $lines = preg_split('/\R/', trim($raw)) ?: [];

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, 'no pools available')) {
                continue;
            }

            $cols = preg_split('/\t+|\s{2,}/', $line) ?: [];
            if (count($cols) >= 5) {
                $name = $cols[0];
                $size = $cols[1];
                $alloc = $cols[2];
                $free = $cols[3];
                $frag = $cols[4] ?? '-';
                $cap = rtrim($cols[5] ?? '0%', '%');
                $dedup = $cols[6] ?? '1.00x';
                $health = strtoupper($cols[7] ?? 'ONLINE');

                $pools[] = [
                    'name' => $name,
                    'size' => $size,
                    'alloc' => $alloc,
                    'free' => $free,
                    'frag' => $frag,
                    'cap_pct' => is_numeric($cap) ? (int) $cap : 0,
                    'dedup' => $dedup,
                    'health' => $health,
                    'is_healthy' => ($health === 'ONLINE'),
                ];
            }
        }

        return $pools;
    }

    /**
     * zpool status -x çıktısını ayrıştırır (Saf fonksiyon).
     */
    public static function parseZpoolStatus(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '' || str_contains($raw, 'all pools are healthy')) {
            return [
                'healthy' => true,
                'status' => 'all pools are healthy',
                'errors' => 0,
            ];
        }

        // Hata veya bozulma tespiti
        $hasDegraded = preg_match('/(?:state|status):\s*(DEGRADED|FAULTED|UNAVAIL)/i', $raw, $m);
        $statusWord = $hasDegraded ? strtoupper($m[1]) : 'WARNING';

        return [
            'healthy' => false,
            'status' => $statusWord,
            'output' => mb_substr($raw, 0, 1000),
            'errors' => 1,
        ];
    }

    /**
     * zfs list -H -o name,used,avail,mountpoint çıktısını ayrıştırır (Saf fonksiyon).
     */
    public static function parseZfsList(string $raw): array
    {
        $datasets = [];
        $lines = preg_split('/\R/', trim($raw)) ?: [];

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, 'no datasets available')) {
                continue;
            }

            $cols = preg_split('/\t+|\s{2,}/', $line) ?: [];
            if (count($cols) >= 4) {
                $datasets[] = [
                    'name' => $cols[0],
                    'used' => $cols[1],
                    'avail' => $cols[2],
                    'mountpoint' => $cols[3],
                ];
            }
        }

        return $datasets;
    }

    /**
     * zfs list -t snapshot çıktısını ayrıştırır ve en son snapshot yaşını bulur.
     */
    public static function parseZfsSnapshots(string $raw): array
    {
        $snapshots = [];
        $lines = preg_split('/\R/', trim($raw)) ?: [];

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, 'no datasets available')) {
                continue;
            }

            $cols = preg_split('/\t+|\s{2,}/', $line) ?: [];
            if (count($cols) >= 2) {
                $name = $cols[0];
                $creationStr = $cols[1];
                $ts = strtotime($creationStr) ?: 0;

                $dataset = explode('@', $name)[0] ?? $name;

                $snapshots[] = [
                    'name' => $name,
                    'dataset' => $dataset,
                    'creation' => $creationStr,
                    'timestamp' => $ts,
                ];
            }
        }

        return $snapshots;
    }

    /**
     * df -k çıktısını ayrıştırır (Saf fonksiyon).
     */
    public static function parseDf(string $raw): array
    {
        $filesystems = [];
        $lines = preg_split('/\R/', trim($raw)) ?: [];

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || preg_match('/^Filesystem\s+/i', $line)) {
                continue;
            }

            // Örnek: /dev/ada0p3  51606144  8256980  39220672  17%  /
            if (preg_match('/^(\S+)\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)%\s+(.+)$/', $line, $m)) {
                $fs = $m[1];
                $totalKb = (int) $m[2];
                $usedKb = (int) $m[3];
                $availKb = (int) $m[4];
                $capPct = (int) $m[5];
                $mount = trim($m[6]);

                $filesystems[] = [
                    'filesystem' => $fs,
                    'total_kb' => $totalKb,
                    'used_kb' => $usedKb,
                    'avail_kb' => $availKb,
                    'cap_pct' => $capPct,
                    'capacity_pct' => $capPct,
                    'total_fmt' => self::formatKb($totalKb),
                    'used_fmt' => self::formatKb($usedKb),
                    'avail_fmt' => self::formatKb($availKb),
                    'mount' => $mount,
                ];
            }
        }

        return $filesystems;
    }

    public static function formatKb(int $kb): string
    {
        if ($kb >= 1024 * 1024 * 1024) {
            return round($kb / (1024 * 1024 * 1024), 2) . ' TB';
        }
        if ($kb >= 1024 * 1024) {
            return round($kb / (1024 * 1024), 1) . ' GB';
        }
        if ($kb >= 1024) {
            return round($kb / 1024, 0) . ' MB';
        }
        return $kb . ' KB';
    }

    /**
     * smartctl çıktısını ayrıştırır (Saf fonksiyon).
     */
    public static function parseSmartctl(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '' || str_contains($raw, 'not found') || str_contains($raw, 'command not found')) {
            return [
                'available' => false,
                'status' => 'not_installed',
                'passed' => true,
            ];
        }

        $passed = str_contains($raw, 'PASSED') || str_contains($raw, 'SMART overall-health self-assessment test result: PASSED');
        $failed = str_contains($raw, 'FAILED!') || str_contains($raw, 'FAILURE');

        return [
            'available' => true,
            'status' => $failed ? 'FAILED' : ($passed ? 'PASSED' : 'UNKNOWN'),
            'passed' => !$failed,
            'summary' => $passed ? 'SMART Sağlık Testi Geçti' : ($failed ? 'SMART Donanım Arızası!' : 'SMART Bilgisi Alındı'),
        ];
    }

    /**
     * Sunucu üzerinde ZFS, df ve SMART sağlık kontrollerini salt-okunur olarak yürütür.
     * Panel ASLA kendiliğinden snapshot OLUŞTURMAZ; yalnızca kopyalanabilir öneri metni üretir.
     */
    public static function check(object $ssh): array
    {
        $now = time();
        $warnThreshold = (int) (Settings::get('disk_warn_pct') ?: 80);
        $critThreshold = (int) (Settings::get('disk_crit_pct') ?: 90);

        // 1. ZFS kurulu mu?
        $hasZpool = trim($ssh->run('which zpool 2>/dev/null || echo ""', 5)['out']) !== '';
        $hasZfs = trim($ssh->run('which zfs 2>/dev/null || echo ""', 5)['out']) !== '';

        $pools = [];
        $poolStatus = ['healthy' => true, 'status' => 'ZFS yok'];
        $datasets = [];
        $snapshots = [];

        if ($hasZpool) {
            $poolListOut = $ssh->run('zpool list -H 2>/dev/null', 10)['out'] ?? '';
            $pools = self::parseZpoolList($poolListOut);

            $poolStatOut = $ssh->run('zpool status -x 2>/dev/null', 10)['out'] ?? '';
            $poolStatus = self::parseZpoolStatus($poolStatOut);
        }

        if ($hasZfs) {
            $zfsListOut = $ssh->run('zfs list -H -o name,used,avail,mountpoint 2>/dev/null', 10)['out'] ?? '';
            $datasets = self::parseZfsList($zfsListOut);

            $snapOut = $ssh->run('zfs list -t snapshot -H -o name,creation -s creation 2>/dev/null', 10)['out'] ?? '';
            $snapshots = self::parseZfsSnapshots($snapOut);
        }

        // 2. df -k sorgusu (Daima çalışır)
        $dfOut = $ssh->run('df -k 2>/dev/null', 10)['out'] ?? '';
        $filesystems = self::parseDf($dfOut);

        // 3. smartctl kontrolü
        $hasSmartctl = trim($ssh->run('which smartctl 2>/dev/null || echo ""', 5)['out']) !== '';
        $smartResult = [
            'available' => false,
            'status' => 'not_installed',
            'passed' => true,
        ];
        if ($hasSmartctl) {
            $smartOut = $ssh->run('smartctl -H /dev/ada0 2>/dev/null || smartctl -H /dev/da0 2>/dev/null || smartctl -H /dev/sda 2>/dev/null || echo ""', 10)['out'] ?? '';
            $smartResult = self::parseSmartctl($smartOut);
        }

        // 4. Bulguların değerlendirilmesi
        $findings = [];

        // Pool sağlığı
        foreach ($pools as $p) {
            if (!$p['is_healthy']) {
                $findings[] = [
                    'severity' => 'critical',
                    'type' => 'zpool_degraded',
                    'title' => "ZFS Havuz Arızası ({$p['name']})",
                    'message' => "Havuz durumu: {$p['health']}. Veri kaybını önlemek için diskleri kontrol edin.",
                ];
            }
            if ($p['cap_pct'] >= $critThreshold) {
                $findings[] = [
                    'severity' => 'critical',
                    'type' => 'zpool_capacity_critical',
                    'title' => "ZFS Havuz Doluluğu Kritik (%{$p['cap_pct']})",
                    'message' => "Havuz {$p['name']} kapasite eşiğini aştı (%{$critThreshold}).",
                ];
            } elseif ($p['cap_pct'] >= $warnThreshold) {
                $findings[] = [
                    'severity' => 'warning',
                    'type' => 'zpool_capacity_warning',
                    'title' => "ZFS Havuz Doluluk Uyarısı (%{$p['cap_pct']})",
                    'message' => "Havuz {$p['name']} %{$warnThreshold} seviyesini aştı.",
                ];
            }
        }

        // df doluluğu
        foreach ($filesystems as $fs) {
            if ($fs['cap_pct'] >= $critThreshold) {
                $findings[] = [
                    'severity' => 'critical',
                    'type' => 'disk_capacity_critical',
                    'title' => "Disk Alanı Kritik: {$fs['mount']} (%{$fs['cap_pct']})",
                    'message' => "{$fs['filesystem']} diskinde boş alan kritik seviyede (%{$fs['cap_pct']}).",
                ];
            } elseif ($fs['cap_pct'] >= $warnThreshold) {
                $findings[] = [
                    'severity' => 'warning',
                    'type' => 'disk_capacity_warning',
                    'title' => "Disk Alanı Uyarısı: {$fs['mount']} (%{$fs['cap_pct']})",
                    'message' => "{$fs['filesystem']} diskinde doluluk %{$fs['cap_pct']}.",
                ];
            }
        }

        // SMART arızası
        if ($smartResult['available'] && !$smartResult['passed']) {
            $findings[] = [
                'severity' => 'critical',
                'type' => 'smart_failure',
                'title' => 'Fiziksel Disk SMART Arızası',
                'message' => 'Fiziksel disk donanım sağlık kontrolünden geçemedi (SMART FAILED). Acil donanım değişimi önerilir.',
            ];
        }

        // Snapshot yaşı ve öneri metinleri
        $suggestedDataset = !empty($datasets) ? $datasets[0]['name'] : (!empty($pools) ? $pools[0]['name'] : 'zroot');
        $snapshotSuggestion = "zfs snapshot {$suggestedDataset}@pre-" . date('Ymd_His');

        $latestSnapshotAgeDays = null;
        if (!empty($snapshots)) {
            $latestSnap = end($snapshots);
            if ($latestSnap['timestamp'] > 0) {
                $latestSnapshotAgeDays = round(($now - $latestSnap['timestamp']) / 86400, 1);
                if ($latestSnapshotAgeDays > 7.0) {
                    $findings[] = [
                        'severity' => 'info',
                        'type' => 'zfs_snapshot_stale',
                        'title' => "Eski ZFS Snapshot ({$latestSnapshotAgeDays} gün)",
                        'message' => "En son ZFS anlık görüntüsü {$latestSnapshotAgeDays} gün önce alınmış. Güncelleme öncesi yeni snapshot almanız önerilir.",
                    ];
                }
            }
        }

        // 5. Kritik bulguları Olay Merkezine (Events) kaydet
        foreach ($findings as $f) {
            if ($f['severity'] === 'critical') {
                Events::record(
                    Events::TYPE_DISK_THRESHOLD,
                    Events::SEV_CRITICAL,
                    "disk:health:{$f['type']}",
                    $f['title'] . ': ' . $f['message']
                );
            }
        }

        return [
            'checked_at' => $now,
            'has_zfs' => $hasZfs || $hasZpool,
            'pools' => $pools,
            'pool_status' => $poolStatus,
            'datasets' => $datasets,
            'snapshots' => $snapshots,
            'latest_snapshot_age_days' => $latestSnapshotAgeDays,
            'filesystems' => $filesystems,
            'smart' => $smartResult,
            'findings' => $findings,
            'snapshot_suggestion' => $snapshotSuggestion,
        ];
    }
}
