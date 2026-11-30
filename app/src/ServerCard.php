<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 * Faz 8: Sunucu Kimlik Kartı (Server Identity Card)
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;

final class ServerCard
{
    /**
     * IP adreslerini maskeler (varsayılan: son iki okteti maskeler).
     */
    public static function maskIp(string $ip): string
    {
        $ip = trim($ip);
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $parts = explode('.', $ip);
            if (count($parts) === 4) {
                return $parts[0] . '.' . $parts[1] . '.***.***';
            }
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $parts = explode(':', $ip);
            if (count($parts) >= 3) {
                return $parts[0] . ':' . $parts[1] . ':****:****';
            }
        }
        return '***.***.***.***';
    }

    /**
     * OS ve Kernel çıktısını ayrıştırır.
     */
    public static function parseOsKernel(string $unameOut, string $freebsdVerOut): array
    {
        $uname = trim($unameOut);
        $os = 'Bilinmiyor';
        $release = '';
        $arch = '';

        if (stripos($uname, 'FreeBSD') !== false) {
            $os = 'FreeBSD';
        } elseif (stripos($uname, 'Linux') !== false) {
            $os = 'Linux';
        }

        // Release: version pattern (e.g. 13.2-RELEASE-p4 or 5.15.0-88-generic)
        if (preg_match('/\b(\d+\.\d+-[A-Za-z0-9._-]+)\b/', $uname, $rm)) {
            $release = $rm[1];
        }

        $parts = preg_split('/\s+/', $uname);
        if (count($parts) >= 2) {
            $arch = end($parts) ?: '';
            if ($release === '' && count($parts) >= 3) {
                $release = $parts[1] ?? '';
            }
        }

        $fbLines = array_values(array_filter(array_map('trim', explode("\n", $freebsdVerOut))));
        $fbKernel = $fbLines[0] ?? $release;
        $fbUserland = $fbLines[1] ?? $fbKernel;

        return [
            'uname' => $uname,
            'os' => $os,
            'release' => $release,
            'arch' => $arch,
            'freebsd_kernel' => $fbKernel,
            'freebsd_userland' => $fbUserland,
        ];
    }

    /**
     * CPU ve RAM (sysctl) çıktısını ayrıştırır.
     */
    public static function parseCpuRam(string $sysctlOut): array
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $sysctlOut))));
        $model = 'Bilinmiyor';
        $cores = 0;
        $ramBytes = 0;
        $pageCount = 0;
        $pageSize = 4096;

        foreach ($lines as $line) {
            if (preg_match('/^hw\.model:\s*(.+)$/i', $line, $m)) {
                $model = trim($m[1]);
            } elseif (preg_match('/^hw\.ncpu:\s*(\d+)$/i', $line, $m)) {
                $cores = (int)$m[1];
            } elseif (preg_match('/^hw\.physmem:\s*(\d+)$/i', $line, $m)) {
                $ramBytes = (int)$m[1];
            } elseif (preg_match('/^vm\.stats\.vm\.v_page_count:\s*(\d+)$/i', $line, $m)) {
                $pageCount = (int)$m[1];
            } elseif (preg_match('/^hw\.pagesize:\s*(\d+)$/i', $line, $m)) {
                $pageSize = (int)$m[1];
            }
        }

        // sysctl -n formatı (anahtarsız doğrudan satırlar)
        if ($model === 'Bilinmiyor' && count($lines) >= 3) {
            $model = $lines[0];
            $cores = (int)$lines[1];
            $ramBytes = (int)$lines[2];
            if (isset($lines[3], $lines[4]) && ctype_digit($lines[3]) && ctype_digit($lines[4]) && (int)$lines[3] > 0) {
                $pageCount = (int)$lines[3];
                $pageSize = (int)$lines[4] > 0 ? (int)$lines[4] : 4096;
            }
        }

        if ($pageCount > 0) {
            $ramBytes = $pageCount * $pageSize;
        }

        $ramGb = $ramBytes > 0 ? round($ramBytes / (1024 * 1024 * 1024), 2) : 0;
        $ramFormatted = $ramGb > 0 ? "{$ramGb} GB" : 'Bilinmiyor';

        return [
            'cpu_model' => $model,
            'cpu_cores' => $cores,
            'ram_bytes' => $ramBytes,
            'ram_formatted' => $ramFormatted,
        ];
    }

    /**
     * Disk (df) çıktısını ayrıştırır.
     */
    public static function parseDisks(string $dfOut): array
    {
        $lines = explode("\n", trim($dfOut));
        $disks = [];
        $headerSkipped = false;

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') continue;
            if (!$headerSkipped) {
                $headerSkipped = true;
                continue;
            }
            $cols = preg_split('/\s+/', $line);
            if (count($cols) >= 6) {
                $fs = $cols[0];
                $totalKb = (int)$cols[1];
                $usedKb = (int)$cols[2];
                $availKb = (int)$cols[3];
                $cap = rtrim($cols[4], '%');
                $mount = $cols[5];
                $disks[] = [
                    'filesystem' => $fs,
                    'total_mb' => round($totalKb / 1024, 1),
                    'used_mb' => round($usedKb / 1024, 1),
                    'avail_mb' => round($availKb / 1024, 1),
                    'capacity_pct' => (int)$cap,
                    'mounted_on' => $mount,
                ];
            }
        }
        return $disks;
    }

    /**
     * Ağ arayüzlerini (ifconfig) ayrıştırır.
     */
    public static function parseNetworkInterfaces(string $ifconfigOut, bool $maskIps = true): array
    {
        $interfaces = [];
        $lines = explode("\n", $ifconfigOut);
        $currentIf = null;

        foreach ($lines as $line) {
            if (preg_match('/^([a-zA-Z0-9._-]+):\s*flags=/i', $line, $m)) {
                $ifName = $m[1];
                $currentIf = $ifName;
                $interfaces[$ifName] = [
                    'name' => $ifName,
                    'status' => 'unknown',
                    'mac' => null,
                    'ips' => [],
                ];
            } elseif ($currentIf !== null) {
                if (preg_match('/status:\s*(\w+)/i', $line, $sm)) {
                    $interfaces[$currentIf]['status'] = strtolower($sm[1]);
                } elseif (preg_match('/ether\s+([0-9a-f:]{17})/i', $line, $em)) {
                    $interfaces[$currentIf]['mac'] = strtolower($em[1]);
                } elseif (preg_match('/inet\s+(\d+\.\d+\.\d+\.\d+)/i', $line, $im)) {
                    $ip = $im[1];
                    $interfaces[$currentIf]['ips'][] = $maskIps ? self::maskIp($ip) : $ip;
                }
            }
        }

        return array_values($interfaces);
    }

    /**
     * Paket listesini (pkg info) ayrıştırır.
     */
    public static function parsePackages(string $pkgOut): array
    {
        $packages = [];
        $lines = explode("\n", trim($pkgOut));

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') continue;
            // Format: boost-all-1.81.0   Boost C++ Libraries
            if (preg_match('/^([a-zA-Z0-9_.\-]+?)-([0-9][a-zA-Z0-9_.\-,]*)\s+(.*)$/', $line, $m)) {
                $packages[] = [
                    'name' => $m[1],
                    'version' => $m[2],
                    'full' => $m[1] . '-' . $m[2],
                    'comment' => trim($m[3]),
                ];
            } elseif (preg_match('/^([^\s]+)\s+(.*)$/', $line, $m)) {
                $packages[] = [
                    'name' => $m[1],
                    'version' => '',
                    'full' => $m[1],
                    'comment' => trim($m[2]),
                ];
            }
        }

        usort($packages, fn($a, $b) => strcmp($a['name'], $b['name']));
        return $packages;
    }

    /**
     * Dinleyen portları (sockstat) ayrıştırır.
     */
    public static function parseListeningPorts(string $sockstatOut): array
    {
        $ports = [];
        $lines = explode("\n", trim($sockstatOut));
        $headerPassed = false;

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') continue;
            if (!$headerPassed) {
                if (stripos($line, 'USER') !== false && stripos($line, 'COMMAND') !== false) {
                    $headerPassed = true;
                }
                continue;
            }
            $cols = preg_split('/\s+/', $line);
            if (count($cols) >= 6) {
                $user = $cols[0];
                $cmd = $cols[1];
                $pid = (int)$cols[2];
                $proto = $cols[4];
                $addr = $cols[5];
                $port = 0;
                if (preg_match('/:(\d+)$/', $addr, $pm)) {
                    $port = (int)$pm[1];
                }
                $ports[] = [
                    'user' => $user,
                    'command' => $cmd,
                    'pid' => $pid,
                    'proto' => $proto,
                    'address' => $addr,
                    'port' => $port,
                ];
            }
        }

        usort($ports, fn($a, $b) => $a['port'] <=> $b['port']);
        return $ports;
    }

    /**
     * Cron girdilerini (crontab -l) ayrıştırır.
     */
    public static function parseCron(string $cronOut): array
    {
        $entries = [];
        $lines = explode("\n", trim($cronOut));

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $entries[] = $line;
        }

        return $entries;
    }

    /**
     * MySQL sürüm çıktısını ayrıştırır.
     */
    public static function parseMysqlVersion(string $mysqlVerOut): string
    {
        $out = trim($mysqlVerOut);
        if ($out === '') return 'Bilinmiyor';
        if (preg_match('/Distrib\s+([0-9a-zA-Z._-]+)/i', $out, $m)) {
            return $m[1];
        }
        if (preg_match('/Ver\s+([0-9a-zA-Z._-]+)/i', $out, $m)) {
            return $m[1];
        }
        return substr($out, 0, 64);
    }

    /**
     * Executes a command on the SSH connection safely supporting exec/run.
     */
    private static function runCmd(object $ssh, string $cmd): string
    {
        if (method_exists($ssh, 'exec')) {
            return (string)$ssh->exec($cmd);
        }
        if (method_exists($ssh, 'run')) {
            $r = $ssh->run($cmd);
            return is_array($r) ? (string)($r['out'] ?? '') : (string)$r;
        }
        return '';
    }

    /**
     * Sunucu kimlik kartını salt okunur komutlarla toplar.
     */
    public static function collect(?object $ssh = null, bool $maskIps = true): array
    {
        if ($ssh === null) {
            try {
                $server = Servers::current();
                if (empty($server['host'])) {
                    return self::unconfiguredCard();
                }
                $ssh = Ssh::connect();
            } catch (\Throwable) {
                return self::unconfiguredCard();
            }
        }

        // Salt okunur sorgular
        $uname = self::runCmd($ssh, 'uname -srm 2>/dev/null');
        $fbVer = self::runCmd($ssh, 'freebsd-version -ku 2>/dev/null || true');
        $sysctl = self::runCmd($ssh, 'sysctl -n hw.model hw.ncpu hw.physmem vm.stats.vm.v_page_count hw.pagesize 2>/dev/null || sysctl -n hw.model hw.ncpu hw.physmem 2>/dev/null');
        $df = self::runCmd($ssh, 'df -k 2>/dev/null');
        $ifconfig = self::runCmd($ssh, 'ifconfig 2>/dev/null');
        $pkg = self::runCmd($ssh, 'pkg info 2>/dev/null');
        $sockstat = self::runCmd($ssh, 'sockstat -4l 2>/dev/null');
        $cron = self::runCmd($ssh, 'crontab -l 2>/dev/null');
        $mysqlVer = self::runCmd($ssh, 'mysql --version 2>/dev/null || mysqld --version 2>/dev/null');

        $osKernel = self::parseOsKernel($uname, $fbVer);
        $cpuRam = self::parseCpuRam($sysctl);
        $disks = self::parseDisks($df);
        $interfaces = self::parseNetworkInterfaces($ifconfig, $maskIps);
        $packages = self::parsePackages($pkg);
        $ports = self::parseListeningPorts($sockstat);
        $cronEntries = self::parseCron($cron);
        $mysql = self::parseMysqlVersion($mysqlVer);

        // Oyun çekirdekleri ve yapılandırma dosyalarının SHA256 özetleri
        $serverObj = $ssh->server ?? null;
        if ($serverObj === null) {
            try {
                $serverObj = Servers::current();
            } catch (\Throwable) {
                $serverObj = [];
            }
        }
        $profile = !empty($serverObj) ? Servers::profile($serverObj) : [];
        $cores = !empty($profile) ? Profile::cores($profile) : [];
        $base = !empty($profile) ? rtrim(Profile::get('srv', $profile), '/') : '/usr/game';

        $binaries = [];
        $configs = [];

        foreach ($cores as $c) {
            $rel = $c['rel'] ?? '';
            $binName = $c['bin'] ?? ($c['kind'] === 'db' ? 'db' : 'game');
            $binPath = "{$base}/{$rel}/{$binName}";

            // stat & sha256
            $binStat = trim(self::runCmd($ssh, 'stat -f "%z %m" ' . Ssh::q($binPath) . ' 2>/dev/null'));
            $binHash = trim(self::runCmd($ssh, 'sha256 -q ' . Ssh::q($binPath) . ' 2>/dev/null || sha256sum ' . Ssh::q($binPath) . ' 2>/dev/null | awk \'{print $1}\''));

            $size = 0;
            $mtime = 0;
            if ($binStat !== '' && preg_match('/^(\d+)\s+(\d+)$/', $binStat, $sm)) {
                $size = (int)$sm[1];
                $mtime = (int)$sm[2];
            }

            $binaries[] = [
                'name' => $c['name'] ?? $rel,
                'rel' => $rel,
                'bin' => $binName,
                'size' => $size,
                'mtime' => $mtime,
                'sha256' => $binHash ?: null,
            ];

            // Yapılandırma dosyaları (YALNIZCA dosya yolu ve sha256, içerik YOK)
            $cfgName = ($c['kind'] === 'db') ? 'conf.txt' : 'CONFIG';
            $cfgPath = "{$base}/{$rel}/{$cfgName}";
            $cfgHash = trim(self::runCmd($ssh, 'sha256 -q ' . Ssh::q($cfgPath) . ' 2>/dev/null || sha256sum ' . Ssh::q($cfgPath) . ' 2>/dev/null | awk \'{print $1}\''));
            if ($cfgHash !== '') {
                $configs[] = [
                    'path' => "{$rel}/{$cfgName}",
                    'sha256' => $cfgHash,
                ];
            }
        }

        // Quest ve locale dosya sayıları
        $questDir = !empty($profile) ? Profile::get('quest', $profile) : "{$base}/share/locale/turkey/quest";
        $localeDir = !empty($profile) ? Profile::get('share', $profile) . '/locale/turkey' : "{$base}/share/locale/turkey";
        $questCount = (int)trim(self::runCmd($ssh, 'find ' . Ssh::q($questDir) . ' -type f 2>/dev/null | wc -l'));
        $localeCount = (int)trim(self::runCmd($ssh, 'find ' . Ssh::q($localeDir) . ' -type f 2>/dev/null | wc -l'));

        $panelVer = defined('M2\Config::VERSION') ? Config::VERSION : '1.0.0';

        $card = [
            'collected_at' => time(),
            'panel_version' => $panelVer,
            'os_kernel' => $osKernel,
            'cpu_ram' => $cpuRam,
            'disks' => $disks,
            'interfaces' => $interfaces,
            'packages' => $packages,
            'listening_ports' => $ports,
            'crontab' => $cronEntries,
            'mysql_version' => $mysql,
            'binaries' => $binaries,
            'configs' => $configs,
            'counts' => [
                'quest_files' => $questCount,
                'locale_files' => $localeCount,
                'packages_total' => count($packages),
                'ports_total' => count($ports),
            ],
        ];

        return $card;
    }

    /**
     * Boş/yapılandırılmamış durum kartı.
     */
    public static function unconfiguredCard(): array
    {
        return [
            'collected_at' => time(),
            'panel_version' => '1.0.0',
            'configured' => false,
            'os_kernel' => ['os' => 'Yapılandırılmadı', 'release' => '', 'arch' => '', 'uname' => ''],
            'cpu_ram' => ['cpu_model' => '', 'cpu_cores' => 0, 'ram_bytes' => 0, 'ram_formatted' => ''],
            'disks' => [],
            'interfaces' => [],
            'packages' => [],
            'listening_ports' => [],
            'crontab' => [],
            'mysql_version' => '',
            'binaries' => [],
            'configs' => [],
            'counts' => ['quest_files' => 0, 'locale_files' => 0, 'packages_total' => 0, 'ports_total' => 0],
        ];
    }

    /**
     * Kartın özet SHA256 imzasını hesaplar.
     */
    public static function computeSummaryHash(array $card): string
    {
        $sigData = [
            'os' => $card['os_kernel'] ?? [],
            'cpu_ram' => $card['cpu_ram'] ?? [],
            'packages' => array_map(fn($p) => ($p['name'] ?? '') . ':' . ($p['version'] ?? ''), $card['packages'] ?? []),
            'binaries' => array_map(fn($b) => ($b['rel'] ?? '') . ':' . ($b['sha256'] ?? ''), $card['binaries'] ?? []),
            'configs' => array_map(fn($c) => ($c['path'] ?? '') . ':' . ($c['sha256'] ?? ''), $card['configs'] ?? []),
            'ports' => array_map(fn($p) => ($p['port'] ?? 0) . ':' . ($p['proto'] ?? ''), $card['listening_ports'] ?? []),
            'cron' => $card['crontab'] ?? [],
        ];
        return hash('sha256', (string)json_encode($sigData, JSON_UNESCAPED_SLASHES));
    }

    /**
     * Anlık görüntüyü veritabanına kaydeder.
     */
    public static function saveSnapshot(array $card): array
    {
        $hash = self::computeSummaryHash($card);
        $time = time();
        $json = json_encode($card, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        Db::exec(
            "INSERT INTO server_cards (created_at, card_json, summary_hash) VALUES (?, ?, ?)",
            [$time, $json, $hash]
        );
        $id = (int)Db::lastInsertId();

        return [
            'id' => $id,
            'created_at' => $time,
            'summary_hash' => $hash,
        ];
    }

    /**
     * En son kaydedilen anlık görüntüyü getirir.
     */
    public static function getLatestSnapshot(): ?array
    {
        return Db::one("SELECT id, created_at, card_json, summary_hash FROM server_cards ORDER BY id DESC LIMIT 1");
    }

    /**
     * Belirli bir anlık görüntüyü ID ile getirir.
     */
    public static function getSnapshot(int $id): ?array
    {
        return Db::one("SELECT id, created_at, card_json, summary_hash FROM server_cards WHERE id = ?", [$id]);
    }

    /**
     * Anlık görüntü geçmişini listeler.
     */
    public static function listSnapshots(int $limit = 20): array
    {
        return Db::all(
            "SELECT id, created_at, summary_hash FROM server_cards ORDER BY id DESC LIMIT ?",
            [$limit]
        );
    }

    /**
     * İki kart arasındaki farkları hesaplar.
     */
    public static function diff(array $oldCard, array $newCard): array
    {
        $diff = [
            'has_changes' => false,
            'packages' => ['added' => [], 'removed' => [], 'changed' => []],
            'binaries' => ['added' => [], 'removed' => [], 'changed' => []],
            'configs' => ['added' => [], 'removed' => [], 'changed' => []],
            'ports' => ['opened' => [], 'closed' => []],
            'cron' => ['added' => [], 'removed' => []],
        ];

        // 1. Paketler
        $oldPkgs = [];
        foreach ($oldCard['packages'] ?? [] as $p) {
            $oldPkgs[$p['name']] = $p['version'] ?? '';
        }
        $newPkgs = [];
        foreach ($newCard['packages'] ?? [] as $p) {
            $newPkgs[$p['name']] = $p['version'] ?? '';
        }

        foreach ($newPkgs as $name => $ver) {
            if (!isset($oldPkgs[$name])) {
                $diff['packages']['added'][] = ['name' => $name, 'version' => $ver];
            } elseif ($oldPkgs[$name] !== $ver) {
                $diff['packages']['changed'][] = ['name' => $name, 'old' => $oldPkgs[$name], 'new' => $ver];
            }
        }
        foreach ($oldPkgs as $name => $ver) {
            if (!isset($newPkgs[$name])) {
                $diff['packages']['removed'][] = ['name' => $name, 'version' => $ver];
            }
        }

        // 2. Binary dosyaları
        $oldBins = [];
        foreach ($oldCard['binaries'] ?? [] as $b) {
            $oldBins[$b['rel']] = $b['sha256'] ?? '';
        }
        $newBins = [];
        foreach ($newCard['binaries'] ?? [] as $b) {
            $newBins[$b['rel']] = $b['sha256'] ?? '';
        }

        foreach ($newBins as $rel => $sha) {
            if (!isset($oldBins[$rel])) {
                $diff['binaries']['added'][] = ['rel' => $rel, 'sha256' => $sha];
            } elseif ($oldBins[$rel] !== $sha) {
                $diff['binaries']['changed'][] = ['rel' => $rel, 'old_sha256' => $oldBins[$rel], 'new_sha256' => $sha];
            }
        }
        foreach ($oldBins as $rel => $sha) {
            if (!isset($newBins[$rel])) {
                $diff['binaries']['removed'][] = ['rel' => $rel, 'sha256' => $sha];
            }
        }

        // 3. Yapılandırma dosyaları
        $oldCfgs = [];
        foreach ($oldCard['configs'] ?? [] as $c) {
            $oldCfgs[$c['path']] = $c['sha256'] ?? '';
        }
        $newCfgs = [];
        foreach ($newCard['configs'] ?? [] as $c) {
            $newCfgs[$c['path']] = $c['sha256'] ?? '';
        }

        foreach ($newCfgs as $path => $sha) {
            if (!isset($oldCfgs[$path])) {
                $diff['configs']['added'][] = ['path' => $path, 'sha256' => $sha];
            } elseif ($oldCfgs[$path] !== $sha) {
                $diff['configs']['changed'][] = ['path' => $path, 'old_sha256' => $oldCfgs[$path], 'new_sha256' => $sha];
            }
        }
        foreach ($oldCfgs as $path => $sha) {
            if (!isset($newCfgs[$path])) {
                $diff['configs']['removed'][] = ['path' => $path, 'sha256' => $sha];
            }
        }

        // 4. Dinleyen Portlar
        $oldPorts = [];
        foreach ($oldCard['listening_ports'] ?? [] as $p) {
            $oldPorts[($p['port'] ?? 0) . '/' . ($p['proto'] ?? 'tcp')] = $p;
        }
        $newPorts = [];
        foreach ($newCard['listening_ports'] ?? [] as $p) {
            $newPorts[($p['port'] ?? 0) . '/' . ($p['proto'] ?? 'tcp')] = $p;
        }

        foreach ($newPorts as $key => $p) {
            if (!isset($oldPorts[$key])) {
                $diff['ports']['opened'][] = $p;
            }
        }
        foreach ($oldPorts as $key => $p) {
            if (!isset($newPorts[$key])) {
                $diff['ports']['closed'][] = $p;
            }
        }

        // 5. Cron
        $oldCron = $oldCard['crontab'] ?? [];
        $newCron = $newCard['crontab'] ?? [];
        $diff['cron']['added'] = array_values(array_diff($newCron, $oldCron));
        $diff['cron']['removed'] = array_values(array_diff($oldCron, $newCron));

        if (!empty($diff['packages']['added']) || !empty($diff['packages']['removed']) || !empty($diff['packages']['changed']) ||
            !empty($diff['binaries']['added']) || !empty($diff['binaries']['removed']) || !empty($diff['binaries']['changed']) ||
            !empty($diff['configs']['added']) || !empty($diff['configs']['removed']) || !empty($diff['configs']['changed']) ||
            !empty($diff['ports']['opened']) || !empty($diff['ports']['closed']) ||
            !empty($diff['cron']['added']) || !empty($diff['cron']['removed'])) {
            $diff['has_changes'] = true;
        }

        return $diff;
    }

    /**
     * Kartı Markdown formatına çevirir.
     */
    public static function toMarkdown(array $card): string
    {
        $timeStr = gmdate('Y-m-d H:i:s', $card['collected_at'] ?? time()) . ' UTC';
        $hash = self::computeSummaryHash($card);
        $os = $card['os_kernel'] ?? [];
        $cpu = $card['cpu_ram'] ?? [];
        $mysql = $card['mysql_version'] ?? 'Bilinmiyor';
        $panelVer = $card['panel_version'] ?? '1.0.0';

        $md = [];
        $md[] = "# Sunucu Kimlik Kartı";
        $md[] = "";
        $md[] = "- **Toplanma Zamanı:** {$timeStr}";
        $md[] = "- **Özet İmzası (SHA256):** `{$hash}`";
        $md[] = "- **Panel Sürümü:** {$panelVer}";
        $md[] = "";

        $md[] = "## İşletim Sistemi ve Çekirdek";
        $md[] = "- **İşletim Sistemi:** " . ($os['os'] ?? 'Bilinmiyor') . " " . ($os['release'] ?? '') . " (" . ($os['arch'] ?? '') . ")";
        $md[] = "- **Kernel / Userland:** " . ($os['freebsd_kernel'] ?? '-') . " / " . ($os['freebsd_userland'] ?? '-');
        $md[] = "- **Uname:** " . ($os['uname'] ?? '-');
        $md[] = "- **MySQL / DB Sürümü:** {$mysql}";
        $md[] = "";

        $md[] = "## Donanım ve Kaynaklar";
        $md[] = "- **İşlemci (CPU):** " . ($cpu['cpu_model'] ?? 'Bilinmiyor') . " (" . ($cpu['cpu_cores'] ?? 0) . " Çekirdek)";
        $md[] = "- **Bellek (RAM):** " . ($cpu['ram_formatted'] ?? '0 GB') . " (" . ($cpu['ram_bytes'] ?? 0) . " bayt)";
        $md[] = "";

        $md[] = "## Disk Durumu";
        $md[] = "| Dosya Sistemi | Toplam (MB) | Kullanılan (MB) | Boş (MB) | Doluluk | Bağlantı Noktası |";
        $md[] = "| --- | --- | --- | --- | --- | --- |";
        foreach ($card['disks'] ?? [] as $d) {
            $md[] = "| {$d['filesystem']} | {$d['total_mb']} | {$d['used_mb']} | {$d['avail_mb']} | %{$d['capacity_pct']} | {$d['mounted_on']} |";
        }
        $md[] = "";

        $md[] = "## Ağ Arayüzleri";
        $md[] = "| Arayüz | Durum | IP Adresleri | MAC |";
        $md[] = "| --- | --- | --- | --- |";
        foreach ($card['interfaces'] ?? [] as $if) {
            $ips = implode(', ', $if['ips'] ?? []);
            $md[] = "| {$if['name']} | {$if['status']} | {$ips} | " . ($if['mac'] ?? '-') . " |";
        }
        $md[] = "";

        $md[] = "## Dinleyen Portlar";
        $md[] = "| Port | Protokol | Servis | PID | Kullanıcı |";
        $md[] = "| --- | --- | --- | --- | --- |";
        foreach ($card['listening_ports'] ?? [] as $p) {
            $md[] = "| {$p['port']} | {$p['proto']} | {$p['command']} | {$p['pid']} | {$p['user']} |";
        }
        $md[] = "";

        $md[] = "## Oyun Binary ve Yapılandırma Bütünlüğü";
        $md[] = "| Çekirdek / Yol | Boyut | Değiştirilme (mtime) | SHA256 |";
        $md[] = "| --- | --- | --- | --- |";
        foreach ($card['binaries'] ?? [] as $b) {
            $mtimeStr = ($b['mtime'] ?? 0) > 0 ? gmdate('Y-m-d H:i:s', $b['mtime']) : '-';
            $md[] = "| {$b['name']} ({$b['bin']}) | " . round(($b['size'] ?? 0) / 1048576, 2) . " MB | {$mtimeStr} | `" . ($b['sha256'] ?? '-') . "` |";
        }
        foreach ($card['configs'] ?? [] as $c) {
            $md[] = "| {$c['path']} (Ayar) | - | - | `" . ($c['sha256'] ?? '-') . "` |";
        }
        $md[] = "";

        $md[] = "## Dosya Sayıları";
        $md[] = "- **Quest Dosyaları:** " . ($card['counts']['quest_files'] ?? 0);
        $md[] = "- **Locale Dosyaları:** " . ($card['counts']['locale_files'] ?? 0);
        $md[] = "- **Toplam Paket Sayısı:** " . ($card['counts']['packages_total'] ?? 0);
        $md[] = "- **Toplam Dinleyen Port:** " . ($card['counts']['ports_total'] ?? 0);
        $md[] = "";

        $md[] = "## Crontab Girdileri";
        if (empty($card['crontab'])) {
            $md[] = "_Crontab girdisi bulunamadı veya boş._";
        } else {
            foreach ($card['crontab'] as $cr) {
                $md[] = "- `{$cr}`";
            }
        }
        $md[] = "";

        $md[] = "## Kurulu Paketler (" . count($card['packages'] ?? []) . ")";
        foreach ($card['packages'] ?? [] as $pkg) {
            $md[] = "- **{$pkg['name']}** ({$pkg['version']}) — {$pkg['comment']}";
        }
        $md[] = "";

        return implode("\n", $md);
    }

    /**
     * Dışa aktarma (JSON veya Markdown).
     */
    public static function export(array $card, string $format = 'json'): string
    {
        if ($format === 'markdown') {
            return self::toMarkdown($card);
        }
        return (string)json_encode($card, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
