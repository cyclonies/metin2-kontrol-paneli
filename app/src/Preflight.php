<?php
declare(strict_types=1);

namespace M2;

final class Preflight
{
    /**
     * Başlatma öncesi kontrolleri (preflight) yan etkisiz olarak yürütür.
     * Hiçbir zaman engelleme yapmaz; uyarı ve hataları listeler.
     */
    public static function check(object $ssh, string $target = 'all'): array
    {
        $server = $ssh->server ?? [];
        if (empty($server['host'])) {
            return [
                'enabled' => true,
                'has_server' => false,
                'ok' => true,
                'has_issues' => false,
                'target' => $target,
                'errors' => [],
                'warnings' => [],
                'checks' => [],
            ];
        }

        $p = Servers::profile($server);
        $root = Profile::get('root', $p);
        $allCores = Profile::cores($p);

        // Hedef çekirdekleri belirle
        $targetCores = [];
        $target = trim($target);
        if ($target === 'all' || $target === 'server' || $target === '') {
            $targetCores = $allCores;
        } elseif ($target === 'db') {
            $targetCores = array_filter($allCores, fn($c) => $c['kind'] === 'db' || $c['name'] === 'db');
        } elseif ($target === 'auth') {
            $targetCores = array_filter($allCores, fn($c) => $c['kind'] === 'auth' || $c['name'] === 'auth');
        } elseif (preg_match('/^[0-9\s,]+$/', $target)) {
            // Kanallar verilmiş (örn: '1 2' veya '1,2')
            $chList = array_map('intval', preg_split('/[\s,]+/', $target) ?: []);
            $targetCores = array_filter($allCores, function ($c) use ($chList) {
                $chNum = Profile::channelNumber($c);
                return $chNum !== null && in_array($chNum, $chList, true);
            });
        } else {
            // Tek bir çekirdek adı
            $targetCores = array_filter($allCores, fn($c) => $c['name'] === $target || ($c['rel'] ?? '') === $target);
        }
        if (empty($targetCores)) {
            $targetCores = $allCores;
        }

        $errors = [];
        $warnings = [];
        $checks = [];

        // 1. Boş Disk Kontrolü (Free disk check)
        $dfRes = $ssh->run('df -k ' . Ssh::q($root) . ' 2>/dev/null || df -k / 2>/dev/null', 10);
        $dfs = DiskHealth::parseDf($dfRes['out'] ?? '');
        $rootDf = !empty($dfs) ? $dfs[0] : null;

        $diskCheck = ['name' => 'Boş Disk', 'status' => 'ok', 'message' => 'Disk alanı yeterli'];
        if ($rootDf) {
            $freeMb = (int) ($rootDf['avail_kb'] / 1024);
            $capPct = $rootDf['cap_pct'];

            if ($freeMb < 500) {
                $diskCheck = ['name' => 'Boş Disk', 'status' => 'error', 'message' => "Disk alanı kritik seviyede düşük ({$freeMb} MB boş)."];
                $errors[] = ['check' => 'disk', 'message' => $diskCheck['message']];
            } elseif ($capPct >= 95) {
                $diskCheck = ['name' => 'Boş Disk', 'status' => 'error', 'message' => "Disk doluluğu %{$capPct} kritik seviyede."];
                $errors[] = ['check' => 'disk', 'message' => $diskCheck['message']];
            } elseif ($capPct >= 85) {
                $diskCheck = ['name' => 'Boş Disk', 'status' => 'warning', 'message' => "Disk doluluğu %{$capPct} yüksek."];
                $warnings[] = ['check' => 'disk', 'message' => $diskCheck['message']];
            }
        }
        $checks['disk'] = $diskCheck;

        // 2. Veritabanı Ulaşılabilirliği (Parola KULLANMADAN port/servis kontrolü)
        $dbCheck = ['name' => 'Veritabanı Ulaşılabilirliği', 'status' => 'ok', 'message' => 'MySQL/MariaDB aktif'];
        $hasGameCore = false;
        foreach ($targetCores as $c) {
            if (($c['kind'] ?? '') === 'game') {
                $hasGameCore = true;
                break;
            }
        }

        if ($hasGameCore) {
            $ncRes = $ssh->run('nc -z 127.0.0.1 3306 2>/dev/null || sockstat -4l -p 3306 2>/dev/null', 5);
            $dbListening = str_contains($ncRes['out'] ?? '', '3306') || ($ncRes['code'] ?? 1) === 0;

            if (!$dbListening) {
                $dbCheck = [
                    'name' => 'Veritabanı Ulaşılabilirliği',
                    'status' => 'warning',
                    'message' => 'MySQL / MariaDB (port 3306) kapalı veya ulaşılamıyor. Oyun çekirdekleri başlamayabilir.',
                ];
                $warnings[] = ['check' => 'database', 'message' => $dbCheck['message']];
            }
        }
        $checks['database'] = $dbCheck;

        // 3. Port Çakışması ve Zaten Çalışıyor Kontrolü
        $portConflict = false;
        $alreadyRunning = false;
        $runningCores = [];

        foreach ($targetCores as $c) {
            $port = (int) ($c['port'] ?? 0);
            $pidFile = rtrim($root, '/') . '/' . ltrim((string) ($c['rel'] ?? $c['name']), '/') . '/pid';

            // Zaten çalışıyor mu?
            $pidCheckRes = $ssh->run('if [ -f ' . Ssh::q($pidFile) . ' ]; then kill -0 $(cat ' . Ssh::q($pidFile) . ' 2>/dev/null) 2>/dev/null && echo "ALIVE"; fi', 5);
            if (trim($pidCheckRes['out'] ?? '') === 'ALIVE') {
                $alreadyRunning = true;
                $runningCores[] = $c['name'];
            }

            // Port başka bir process tarafından tutuluyor mu?
            if ($port > 0) {
                $portRes = $ssh->run('sockstat -4l -p ' . $port . ' 2>/dev/null || ss -tlpn sport = :' . $port . ' 2>/dev/null', 5);
                if (str_contains($portRes['out'] ?? '', (string) $port)) {
                    // Port meşgul, eğer bu çekirdeğin kendi pid'i değilse çakışma
                    if (!in_array($c['name'], $runningCores, true)) {
                        $portConflict = true;
                        $warnings[] = [
                            'check' => 'port',
                            'message' => "Port {$port} ({$c['name']}) başka bir süreç tarafından kullanılıyor.",
                        ];
                    }
                }
            }
        }

        $checks['port'] = [
            'name' => 'Port Çakışması',
            'status' => $portConflict ? 'warning' : 'ok',
            'message' => $portConflict ? 'Port çakışması tespit edildi' : 'Tüm portlar müsait',
        ];

        $checks['running'] = [
            'name' => 'Çalışma Durumu',
            'status' => $alreadyRunning ? 'warning' : 'ok',
            'message' => $alreadyRunning ? 'Bazı hedef çekirdekler zaten çalışıyor: ' . implode(', ', $runningCores) : 'Hedef çekirdekler durmuş durumda',
        ];
        if ($alreadyRunning) {
            $warnings[] = ['check' => 'running', 'message' => $checks['running']['message']];
        }

        // 4. Gerekli Dosyaların Varlığı (Yalnızca STAT)
        $filesCheck = ['name' => 'Gerekli Dosyalar (Stat)', 'status' => 'ok', 'message' => 'Binary ve yapılandırma dosyaları mevcut'];
        $missingFiles = [];

        foreach ($targetCores as $c) {
            $bin = (string) ($c['bin'] ?? 'game');
            $binPath = rtrim($root, '/') . '/share/bin/' . $bin;
            // Alternatif: srv kökünde veya core dizininde
            $coreDir = rtrim($root, '/') . '/' . ltrim((string) ($c['rel'] ?? $c['name']), '/');

            // Stat ile kontrol
            $statRes = $ssh->run('stat -f %z ' . Ssh::q($binPath) . ' 2>/dev/null || stat -c %s ' . Ssh::q($binPath) . ' 2>/dev/null || echo "0"', 5);
            $size = (int) trim($statRes['out'] ?? '0');
            if ($size === 0) {
                // Core dizininde symlink kontrolü
                $statCoreBin = $ssh->run('stat -f %z ' . Ssh::q($coreDir . '/' . $bin) . ' 2>/dev/null || stat -c %s ' . Ssh::q($coreDir . '/' . $bin) . ' 2>/dev/null || echo "0"', 5);
                if ((int) trim($statCoreBin['out'] ?? '0') === 0) {
                    $missingFiles[] = $bin . " ({$c['name']})";
                }
            }
        }

        if (!empty($missingFiles)) {
            $filesCheck = [
                'name' => 'Gerekli Dosyalar (Stat)',
                'status' => 'error',
                'message' => 'Gerekli çalıştırılabilir dosyalar eksik: ' . implode(', ', array_unique($missingFiles)),
            ];
            $errors[] = ['check' => 'files', 'message' => $filesCheck['message']];
        }
        $checks['files'] = $filesCheck;

        // 5. Güncelleme / Bakım Kilidi
        $maintCheck = ['name' => 'Bakım Kilidi', 'status' => 'ok', 'message' => 'Bakım kilidi yok'];
        $isMaint = false;
        try {
            $lockFile = Config::storage('maintenance.lock');
            if (is_file($lockFile) || (bool) Settings::get('maintenance_mode')) {
                $isMaint = true;
            }
        } catch (\Throwable) {}

        if ($isMaint) {
            $maintCheck = ['name' => 'Bakım Kilidi', 'status' => 'warning', 'message' => 'Sistemde bakım modu veya güncelleme kilidi devrede.'];
            $warnings[] = ['check' => 'maintenance', 'message' => $maintCheck['message']];
        }
        $checks['maintenance'] = $maintCheck;

        // 6. Son Çökme Özeti (Faz 3 entegrasyonu)
        $crashCheck = ['name' => 'Son Çökme Geçmişi', 'status' => 'ok', 'message' => 'Son 24 saatte çökme kaydı yok'];
        if (Db::configured()) {
            try {
                $oneDayAgo = time() - 86400;
                $recentCrashes = Db::all(
                    'SELECT count(*) as total_crashes, service FROM crash_events WHERE crashed_at >= ? GROUP BY service',
                    [$oneDayAgo]
                );
                $crashServices = [];
                foreach ($recentCrashes as $rc) {
                    $svc = (string) $rc['service'];
                    foreach ($targetCores as $tc) {
                        if (str_contains($tc['name'], $svc) || str_contains($svc, $tc['name'])) {
                            $crashServices[] = "{$svc} ({$rc['total_crashes']} kez)";
                            break;
                        }
                    }
                }
                if (!empty($crashServices)) {
                    $crashCheck = [
                        'name' => 'Son Çökme Geçmişi',
                        'status' => 'warning',
                        'message' => 'Hedef servislerde son 24 saatte çökme tespit edilmiş: ' . implode(', ', $crashServices),
                    ];
                    $warnings[] = ['check' => 'crashes', 'message' => $crashCheck['message']];
                }
            } catch (\Throwable) {}
        }
        $checks['crashes'] = $crashCheck;

        return [
            'enabled' => true,
            'has_server' => true,
            'ok' => (count($errors) === 0),
            'has_issues' => (count($errors) > 0 || count($warnings) > 0),
            'target' => $target,
            'errors' => $errors,
            'warnings' => $warnings,
            'checks' => $checks,
        ];
    }
}
