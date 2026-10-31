<?php
/*
 * Kontrol Merkezi — Faz 7: Planlı Görevler ve Raporlama Motoru
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;
use Throwable;

final class Reports
{
    /**
     * Aggregates real operational data across services, metrics, backups, updates, security, and tasks.
     * Strictly NO fake/demo data. Cleanly handles empty or missing data states.
     */
    public static function summary(string $period = '7d'): array
    {
        $since = match ($period) {
            '24h' => time() - 86400,
            '30d' => time() - (30 * 86400),
            default => time() - (7 * 86400),
        };

        return [
            'period' => $period,
            'since' => $since,
            'generated_at' => time(),
            'uptime' => self::uptimeStats($since),
            'metrics_trends' => self::metricsTrends($since),
            'crashes' => self::crashHistory($since),
            'backups' => self::backupStats($since),
            'updates' => self::updateHistory($since),
            'security' => self::securityEvents($since),
            'protection' => self::protectionStats($since),
            'tasks' => self::taskStats($since),
        ];
    }

    /**
     * Uptime statistics and outages from events.
     */
    public static function uptimeStats(int $since): array
    {
        if (!Db::configured()) {
            return [
                'uptime_pct' => 100.0,
                'total_downtime_sec' => 0,
                'outages_count' => 0,
                'outages' => [],
            ];
        }

        try {
            $rows = Db::all(
                "SELECT id, type, source, message, severity, created_at, resolved_at FROM events WHERE type IN ('core_down', 'ssh_unreachable') AND created_at >= ? ORDER BY created_at DESC",
                [$since]
            );
        } catch (Throwable) {
            $rows = [];
        }

        $now = time();
        $totalDowntime = 0;
        $outages = [];

        foreach ($rows as $r) {
            $start = max($since, (int) $r['created_at']);
            $end = !empty($r['resolved_at']) ? min($now, (int) $r['resolved_at']) : $now;
            $duration = max(0, $end - $start);
            $totalDowntime += $duration;

            $outages[] = [
                'id' => (int) $r['id'],
                'type' => (string) $r['type'],
                'source' => (string) $r['source'],
                'message' => (string) $r['message'],
                'created_at' => (int) $r['created_at'],
                'resolved_at' => !empty($r['resolved_at']) ? (int) $r['resolved_at'] : null,
                'duration_sec' => $duration,
            ];
        }

        $periodTotalSec = max(1, $now - $since);
        $uptimePct = round(max(0.0, min(100.0, 100.0 - (($totalDowntime / $periodTotalSec) * 100.0))), 2);

        return [
            'uptime_pct' => $uptimePct,
            'total_downtime_sec' => $totalDowntime,
            'outages_count' => count($outages),
            'outages' => $outages,
        ];
    }

    /**
     * CPU, RAM, and Disk trends from metrics history.
     */
    public static function metricsTrends(int $since): array
    {
        $default = [
            'avg_cpu' => 0.0,
            'max_cpu' => 0.0,
            'avg_ram' => 0.0,
            'max_ram' => 0.0,
            'avg_disk' => 0.0,
            'max_disk' => 0.0,
            'samples' => 0,
        ];

        if (!Db::configured()) {
            return $default;
        }

        try {
            $row = Db::one(
                "SELECT COUNT(*) as samples, AVG(cpu_usage) as avg_cpu, MAX(cpu_usage) as max_cpu, AVG(ram_usage) as avg_ram, MAX(ram_usage) as max_ram, AVG(disk_usage) as avg_disk, MAX(disk_usage) as max_disk FROM metrics WHERE recorded_at >= ?",
                [$since]
            );

            if (!$row || empty($row['samples'])) {
                return $default;
            }

            return [
                'avg_cpu' => round((float) ($row['avg_cpu'] ?? 0), 1),
                'max_cpu' => round((float) ($row['max_cpu'] ?? 0), 1),
                'avg_ram' => round((float) ($row['avg_ram'] ?? 0), 1),
                'max_ram' => round((float) ($row['max_ram'] ?? 0), 1),
                'avg_disk' => round((float) ($row['avg_disk'] ?? 0), 1),
                'max_disk' => round((float) ($row['max_disk'] ?? 0), 1),
                'samples' => (int) $row['samples'],
            ];
        } catch (Throwable) {
            return $default;
        }
    }

    /**
     * Core dump and crash incident history.
     */
    public static function crashHistory(int $since): array
    {
        if (!Db::configured()) {
            return ['count' => 0, 'crashes' => []];
        }

        try {
            $rows = Db::all(
                "SELECT id, action, target, details, created_at FROM audit_log WHERE action IN ('crash.delete', 'crash.ai_diagnose') AND created_at >= ? ORDER BY created_at DESC LIMIT 50",
                [$since]
            );
        } catch (Throwable) {
            $rows = [];
        }

        $crashes = [];
        foreach ($rows as $r) {
            $crashes[] = [
                'id' => (int) $r['id'],
                'action' => (string) $r['action'],
                'target' => (string) ($r['target'] ?? ''),
                'created_at' => (int) $r['created_at'],
            ];
        }

        return [
            'count' => count($crashes),
            'crashes' => $crashes,
        ];
    }

    /**
     * Backup statistics and success rate.
     */
    public static function backupStats(int $since): array
    {
        if (!Db::configured()) {
            return [
                'total' => 0,
                'succeeded' => 0,
                'failed' => 0,
                'success_rate' => 0.0,
                'backups' => [],
            ];
        }

        try {
            $rows = Db::all(
                "SELECT id, action, target, details, created_at FROM audit_log WHERE action LIKE 'backup.%' AND created_at >= ? ORDER BY created_at DESC",
                [$since]
            );
        } catch (Throwable) {
            $rows = [];
        }

        $total = 0;
        $succeeded = 0;
        $failed = 0;
        $backups = [];

        foreach ($rows as $r) {
            $action = (string) $r['action'];
            if ($action === 'backup.delete') {
                continue;
            }
            $total++;
            $details = !empty($r['details']) ? json_decode((string) $r['details'], true) : [];
            $isSuccess = ($details['success'] ?? true) && !str_contains($action, 'failed');
            if ($isSuccess) {
                $succeeded++;
            } else {
                $failed++;
            }

            $backups[] = [
                'id' => (int) $r['id'],
                'action' => $action,
                'target' => (string) ($r['target'] ?? ''),
                'status' => $isSuccess ? 'success' : 'failed',
                'created_at' => (int) $r['created_at'],
            ];
        }

        $rate = $total > 0 ? round(($succeeded / $total) * 100.0, 1) : 100.0;

        return [
            'total' => $total,
            'succeeded' => $succeeded,
            'failed' => $failed,
            'success_rate' => $rate,
            'backups' => $backups,
        ];
    }

    /**
     * Update history.
     */
    public static function updateHistory(int $since): array
    {
        if (!Db::configured()) {
            return ['count' => 0, 'updates' => []];
        }

        try {
            $rows = Db::all(
                "SELECT id, version, channel, status, installed_at FROM update_history WHERE installed_at >= ? ORDER BY installed_at DESC",
                [$since]
            );
            return [
                'count' => count($rows),
                'updates' => $rows,
            ];
        } catch (Throwable) {
            return ['count' => 0, 'updates' => []];
        }
    }

    /**
     * Security events (failed logins, blocked IP rules, etc.).
     */
    public static function securityEvents(int $since): array
    {
        if (!Db::configured()) {
            return ['count' => 0, 'breakdown' => [], 'events' => []];
        }

        try {
            $rows = Db::all(
                "SELECT id, action, target, user_id, ip, created_at FROM audit_log WHERE action IN ('auth.login_failed', 'ip_rule.blocked', 'installer.blocked', 'totp.failed') AND created_at >= ? ORDER BY created_at DESC LIMIT 100",
                [$since]
            );
        } catch (Throwable) {
            $rows = [];
        }

        $breakdown = [];
        $events = [];

        foreach ($rows as $r) {
            $act = (string) $r['action'];
            $breakdown[$act] = ($breakdown[$act] ?? 0) + 1;
            $events[] = [
                'id' => (int) $r['id'],
                'action' => $act,
                'target' => (string) ($r['target'] ?? ''),
                'ip' => (string) ($r['ip'] ?? ''),
                'created_at' => (int) $r['created_at'],
            ];
        }

        return [
            'count' => count($events),
            'breakdown' => $breakdown,
            'events' => $events,
        ];
    }

    /**
     * Protection findings and audit statistics.
     */
    public static function protectionStats(int $since): array
    {
        if (!Db::configured()) {
            return [
                'total_findings' => 0,
                'open_findings' => 0,
                'accepted_findings' => 0,
                'resolved_findings' => 0,
                'by_severity' => [],
                'findings' => [],
            ];
        }

        try {
            $rows = Db::all(
                "SELECT id, finding_id, category, severity, title, status, risk_accepted, first_seen_at, last_seen_at, created_at "
                . "FROM protection_findings WHERE updated_at >= ? OR created_at >= ? ORDER BY last_seen_at DESC LIMIT 100",
                [$since, $since]
            );

            $bySeverity = ['critical' => 0, 'high' => 0, 'medium' => 0, 'low' => 0, 'info' => 0];
            $open = 0;
            $accepted = 0;
            $resolved = 0;

            foreach ($rows as $r) {
                $sev = (string) ($r['severity'] ?? 'info');
                $bySeverity[$sev] = ($bySeverity[$sev] ?? 0) + 1;

                if (!empty($r['risk_accepted'])) {
                    $accepted++;
                } elseif ($r['status'] === 'resolved') {
                    $resolved++;
                } else {
                    $open++;
                }
            }

            return [
                'total_findings' => count($rows),
                'open_findings' => $open,
                'accepted_findings' => $accepted,
                'resolved_findings' => $resolved,
                'by_severity' => $bySeverity,
                'findings' => $rows,
            ];
        } catch (Throwable) {
            return [
                'total_findings' => 0,
                'open_findings' => 0,
                'accepted_findings' => 0,
                'resolved_findings' => 0,
                'by_severity' => [],
                'findings' => [],
            ];
        }
    }

    /**
     * Scheduled task execution statistics.
     */
    public static function taskStats(int $since): array
    {
        if (!Db::configured()) {
            return [
                'total_runs' => 0,
                'succeeded' => 0,
                'failed' => 0,
                'skipped' => 0,
                'success_rate' => 0.0,
                'avg_duration_ms' => 0,
            ];
        }

        try {
            $row = Db::one(
                "SELECT COUNT(*) as total_runs, "
                . "SUM(CASE WHEN status = 'success' THEN 1 ELSE 0 END) as succeeded, "
                . "SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed, "
                . "SUM(CASE WHEN status = 'skipped' THEN 1 ELSE 0 END) as skipped, "
                . "AVG(duration_ms) as avg_duration "
                . "FROM task_runs WHERE started_at >= ?",
                [$since]
            );

            if (!$row || empty($row['total_runs'])) {
                return [
                    'total_runs' => 0,
                    'succeeded' => 0,
                    'failed' => 0,
                    'skipped' => 0,
                    'success_rate' => 100.0,
                    'avg_duration_ms' => 0,
                ];
            }

            $total = (int) $row['total_runs'];
            $succeeded = (int) ($row['succeeded'] ?? 0);
            $failed = (int) ($row['failed'] ?? 0);
            $skipped = (int) ($row['skipped'] ?? 0);
            $rate = $total > 0 ? round(($succeeded / $total) * 100.0, 1) : 100.0;

            return [
                'total_runs' => $total,
                'succeeded' => $succeeded,
                'failed' => $failed,
                'skipped' => $skipped,
                'success_rate' => $rate,
                'avg_duration_ms' => (int) round((float) ($row['avg_duration'] ?? 0)),
            ];
        } catch (Throwable) {
            return [
                'total_runs' => 0,
                'succeeded' => 0,
                'failed' => 0,
                'skipped' => 0,
                'success_rate' => 0.0,
                'avg_duration_ms' => 0,
            ];
        }
    }

    /**
     * Protects CSV cells against CSV / Formula Injection attacks (DDE execution in Excel, LibreOffice, Calc).
     * Any cell starting with =, +, -, @, \t, or \r is prepended with a single quote (').
     */
    public static function sanitizeCsvCell(mixed $val): string
    {
        $str = is_scalar($val) ? (string) $val : '';
        // Mask any secrets
        $str = Worker::maskSecrets($str);

        // Formula injection protection
        if ($str !== '' && preg_match('/^[=+\-@\t\r]/', $str)) {
            $str = "'" . $str;
        }

        // CSV standard quotes escaping
        if (str_contains($str, '"') || str_contains($str, ',') || str_contains($str, "\n") || str_contains($str, "\r")) {
            $str = '"' . str_replace('"', '""', $str) . '"';
        }

        return $str;
    }

    /**
     * Exports reporting data as an Excel-friendly CSV with UTF-8 BOM and formula injection protection.
     */
    public static function exportCsv(string $type, string $period = '7d'): string
    {
        $since = match ($period) {
            '24h' => time() - 86400,
            '30d' => time() - (30 * 86400),
            default => time() - (7 * 86400),
        };

        // UTF-8 BOM for Microsoft Excel Turkish character support
        $csv = "\xEF\xBB\xBF";

        switch ($type) {
            case 'tasks':
                $headers = ['Görev Adı', 'Başlangıç', 'Bitiş', 'Durum', 'Süre (ms)', 'Özet / Hata'];
                $csv .= implode(',', array_map([self::class, 'sanitizeCsvCell'], $headers)) . "\r\n";
                if (Db::configured()) {
                    $runs = Db::all('SELECT task_name, started_at, finished_at, status, duration_ms, output FROM task_runs WHERE started_at >= ? ORDER BY started_at DESC LIMIT 500', [$since]);
                    foreach ($runs as $r) {
                        $row = [
                            $r['task_name'],
                            date('Y-m-d H:i:s', (int) $r['started_at']),
                            date('Y-m-d H:i:s', (int) $r['finished_at']),
                            $r['status'],
                            (string) $r['duration_ms'],
                            mb_substr((string) ($r['output'] ?? ''), 0, 300),
                        ];
                        $csv .= implode(',', array_map([self::class, 'sanitizeCsvCell'], $row)) . "\r\n";
                    }
                }
                break;

            case 'security':
                $headers = ['Tarih', 'Eylem', 'Hedef', 'Kullanıcı ID', 'IP Adresi'];
                $csv .= implode(',', array_map([self::class, 'sanitizeCsvCell'], $headers)) . "\r\n";
                if (Db::configured()) {
                    $sec = Db::all("SELECT action, target, user_id, ip, created_at FROM audit_log WHERE action IN ('auth.login_failed', 'ip_rule.blocked', 'installer.blocked', 'totp.failed') AND created_at >= ? ORDER BY created_at DESC LIMIT 500", [$since]);
                    foreach ($sec as $r) {
                        $row = [
                            date('Y-m-d H:i:s', (int) $r['created_at']),
                            $r['action'],
                            $r['target'] ?? '',
                            (string) ($r['user_id'] ?? ''),
                            $r['ip'] ?? '',
                        ];
                        $csv .= implode(',', array_map([self::class, 'sanitizeCsvCell'], $row)) . "\r\n";
                    }
                }
                break;

            case 'backups':
                $headers = ['Tarih', 'Eylem', 'Hedef / Dosya', 'Durum'];
                $csv .= implode(',', array_map([self::class, 'sanitizeCsvCell'], $headers)) . "\r\n";
                if (Db::configured()) {
                    $b = self::backupStats($since);
                    foreach ($b['backups'] as $r) {
                        $row = [
                            date('Y-m-d H:i:s', (int) $r['created_at']),
                            $r['action'],
                            $r['target'],
                            $r['status'],
                        ];
                        $csv .= implode(',', array_map([self::class, 'sanitizeCsvCell'], $row)) . "\r\n";
                    }
                }
                break;

            case 'outages':
                $headers = ['Tarih', 'Tür', 'Kaynak', 'Süre (sn)', 'Mesaj'];
                $csv .= implode(',', array_map([self::class, 'sanitizeCsvCell'], $headers)) . "\r\n";
                if (Db::configured()) {
                    $outages = self::uptimeStats($since)['outages'];
                    foreach ($outages as $o) {
                        $row = [
                            date('Y-m-d H:i:s', (int) $o['created_at']),
                            $o['type'],
                            $o['source'],
                            (string) $o['duration_sec'],
                            $o['message'],
                        ];
                        $csv .= implode(',', array_map([self::class, 'sanitizeCsvCell'], $row)) . "\r\n";
                    }
                }
                break;

            case 'protection':
                $headers = ['İlk Görülme', 'Son Görülme', 'Kategori', 'Önem', 'Başlık', 'Durum', 'Risk Kabul'];
                $csv .= implode(',', array_map([self::class, 'sanitizeCsvCell'], $headers)) . "\r\n";
                if (Db::configured()) {
                    $stats = self::protectionStats($since);
                    foreach ($stats['findings'] as $f) {
                        $row = [
                            date('Y-m-d H:i:s', (int) ($f['first_seen_at'] ?? $f['created_at'])),
                            date('Y-m-d H:i:s', (int) ($f['last_seen_at'] ?? $f['created_at'])),
                            $f['category'] ?? '',
                            $f['severity'] ?? '',
                            $f['title'] ?? '',
                            $f['status'] ?? '',
                            !empty($f['risk_accepted']) ? 'Evet' : 'Hayır',
                        ];
                        $csv .= implode(',', array_map([self::class, 'sanitizeCsvCell'], $row)) . "\r\n";
                    }
                }
                break;

            case 'summary':
            default:
                $summary = self::summary($period);
                $headers = ['Metrik / Alan', 'Değer'];
                $csv .= implode(',', array_map([self::class, 'sanitizeCsvCell'], $headers)) . "\r\n";

                $rows = [
                    ['Rapor Dönemi', $period],
                    ['Oluşturulma Zamanı', date('Y-m-d H:i:s', (int) $summary['generated_at'])],
                    ['Çalışma Süresi (Uptime %)', (string) $summary['uptime']['uptime_pct'] . '%'],
                    ['Toplam Kesinti Sayısı', (string) $summary['uptime']['outages_count']],
                    ['Toplam Kesinti Süresi (sn)', (string) $summary['uptime']['total_downtime_sec']],
                    ['Ortalama CPU (%)', (string) $summary['metrics_trends']['avg_cpu'] . '%'],
                    ['Zirve CPU (%)', (string) $summary['metrics_trends']['max_cpu'] . '%'],
                    ['Ortalama RAM (%)', (string) $summary['metrics_trends']['avg_ram'] . '%'],
                    ['Zirve RAM (%)', (string) $summary['metrics_trends']['max_ram'] . '%'],
                    ['Ortalama Disk (%)', (string) $summary['metrics_trends']['avg_disk'] . '%'],
                    ['Yedek Başarı Oranı (%)', (string) $summary['backups']['success_rate'] . '%'],
                    ['Toplam Görev Çalıştırması', (string) $summary['tasks']['total_runs']],
                    ['Başarılı Görev Sayısı', (string) $summary['tasks']['succeeded']],
                    ['Başarısız Görev Sayısı', (string) $summary['tasks']['failed']],
                    ['Görev Başarı Oranı (%)', (string) $summary['tasks']['success_rate'] . '%'],
                    ['Güvenlik Olayları Sayısı', (string) $summary['security']['count']],
                    ['Toplam Koruma Bulgusu', (string) ($summary['protection']['total_findings'] ?? 0)],
                    ['Açık Koruma Bulgusu', (string) ($summary['protection']['open_findings'] ?? 0)],
                ];

                foreach ($rows as $r) {
                    $csv .= implode(',', array_map([self::class, 'sanitizeCsvCell'], $r)) . "\r\n";
                }
                break;
        }

        return $csv;
    }
}
