<?php
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;
use Throwable;

/**
 * Kontrol Merkezi — Arka Plan Çalışanı (Background Worker)
 *
 * Görevleri MySQL GET_LOCK() ile eşzamanlı çakışmaları engelleyerek sırayla yürütür.
 * Üstel geri çekilme (exponential backoff) ile hata yönetimi ve gizli bilgi maskeleme uygular.
 */
final class Worker
{
    public const DEFAULT_INTERVAL = 60;
    public const MAX_BACKOFF = 3600;

    /** @var array<string, callable> */
    private static array $handlers = [];

    /**
     * Özel görev işleyicisi kaydeder.
     */
    public static function registerHandler(string $name, callable $fn): void
    {
        self::$handlers[$name] = $fn;
    }

    /**
     * Tüm zamanı gelmiş görevleri çalıştırır.
     *
     * @return array<string, mixed>
     */
    public static function runAll(bool $verbose = false): array
    {
        $now = time();
        self::touchHeartbeat($now);

        if (!Db::configured()) {
            return ['ok' => false, 'error' => 'Database not configured'];
        }

        try {
            Db::migrate();
            $tasks = Db::all(
                'SELECT * FROM scheduled_tasks WHERE active = 1 AND next_run_at <= ? ORDER BY next_run_at ASC',
                [$now]
            );
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'error' => 'Veritabanı bağlantı hatası: ' . self::maskSecrets($e->getMessage()),
            ];
        }

        $results = [];

        foreach ($tasks as $task) {
            $taskName = (string) $task['name'];
            $lockName = 'm2p_task_' . preg_replace('/[^a-zA-Z0-9_]/', '_', $taskName);

            // MySQL GET_LOCK: timeout 0 (eğer başka bir işlem bu görevi çalıştırıyorsa beklemeden atla)
            $locked = false;
            try {
                $locked = (int) Db::val("SELECT GET_LOCK(?, 0)", [$lockName]) === 1;
            } catch (Throwable) {
                $locked = true; // DB kilitleme desteklemiyorsa tekil çalıştır
            }

            if (!$locked) {
                $results[$taskName] = ['status' => 'skipped', 'reason' => 'locked_by_another_process'];
                continue;
            }

            $startedAt = time();
            $startMicro = microtime(true);
            $status = 'success';
            $outputStr = '';
            $errorMsg = null;

            try {
                $res = self::execute($task);
                $outputStr = is_string($res) ? $res : (json_encode($res, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: 'ok');
            } catch (Throwable $e) {
                $status = 'failed';
                $errorMsg = $e->getMessage();
                $outputStr = "HATA: " . $errorMsg;
            } finally {
                $endMicro = microtime(true);
                $finishedAt = time();
                $durationMs = (int) round(($endMicro - $startMicro) * 1000);

                // Gizli bilgileri maskele
                $safeOutput = self::maskSecrets($outputStr);
                $safeError = $errorMsg !== null ? self::maskSecrets($errorMsg) : null;

                if ($status === 'success') {
                    $nextRun = $finishedAt + max(10, (int) $task['interval_sec']);
                    Db::exec(
                        'UPDATE scheduled_tasks SET last_run_at = ?, last_status = ?, last_error = NULL, error_count = 0, next_run_at = ?, updated_at = ? WHERE id = ?',
                        [$finishedAt, 'success', $nextRun, $finishedAt, $task['id']]
                    );
                } else {
                    $errCount = (int) $task['error_count'] + 1;
                    $backoff = min(self::MAX_BACKOFF, (int) $task['interval_sec'] * (2 ** min($errCount, 6)));
                    $nextRun = $finishedAt + $backoff;
                    Db::exec(
                        'UPDATE scheduled_tasks SET last_run_at = ?, last_status = ?, last_error = ?, error_count = ?, next_run_at = ?, updated_at = ? WHERE id = ?',
                        [$finishedAt, 'failed', $safeError, $errCount, $nextRun, $finishedAt, $task['id']]
                    );
                }

                // task_runs tablosuna kaydet
                try {
                    Db::exec(
                        'INSERT INTO task_runs (task_id, task_name, started_at, finished_at, status, output, duration_ms) VALUES (?, ?, ?, ?, ?, ?, ?)',
                        [$task['id'], $taskName, $startedAt, $finishedAt, $status, mb_substr($safeOutput, 0, 5000), $durationMs]
                    );
                } catch (Throwable) {
                    // Log kaydı başarısız olsa da görevi kitleme
                }

                // Kilidi serbest bırak
                try {
                    Db::exec("SELECT RELEASE_LOCK(?)", [$lockName]);
                } catch (Throwable) {
                    // ignore
                }
            }

            $results[$taskName] = [
                'status' => $status,
                'duration_ms' => $durationMs,
                'error' => $safeError,
            ];
        }

        return [
            'ok' => true,
            'ran_at' => $now,
            'task_count' => count($tasks),
            'tasks' => $results,
        ];
    }

    /**
     * Görev tipine göre handler'ı çalıştırır.
     */
    private static function execute(array $task): mixed
    {
        $handler = (string) $task['handler'];

        if (isset(self::$handlers[$handler])) {
            return (self::$handlers[$handler])($task);
        }

        return match ($handler) {
            'watchdog' => self::watchdogTask(),
            'server_metrics' => self::serverMetricsTask(),
            'scheduled_backup' => self::scheduledBackupTask(),
            'backup_integrity_check' => self::backupIntegrityCheckTask(),
            'update_check' => self::updateCheckTask(),
            'log_analysis' => self::logAnalysisTask(),
            'temp_cleanup' => self::tempCleanupTask(),
            'report_generation' => self::reportGenerationTask(),
            'protection_audit' => self::protectionAuditTask(),
            'crash_group_scan' => self::crashGroupScanTask(),
            'resource_sample' => self::resourceSampleTask(),
            'disk_health' => self::diskHealthTask(),
            'server_card_snapshot' => self::serverCardSnapshotTask(),
            default => throw new \InvalidArgumentException("Bilinmeyen görev işleyicisi: {$handler}"),
        };
    }

    /**
     * Watchdog görevini yürütür (mevcut Operations::watchdogTick altyapısını kullanır).
     */
    public static function watchdogTask(): array
    {
        $enabled = (bool) Settings::get('watchdog_enabled');
        if (!$enabled) {
            return ['enabled' => false, 'message' => 'Watchdog devre dışı.'];
        }

        $server = Servers::current();
        if (empty($server['host'])) {
            return ['enabled' => false, 'message' => 'Sunucu bağlantısı henüz yapılandırılmadı.'];
        }

        $systemActor = ['id' => null, 'username' => 'system:worker', 'role' => 'admin'];
        $ssh = Ssh::connect(null, null, $systemActor);

        return Operations::watchdogTick($ssh, $systemActor);
    }

    /**
     * Canlı sunucu metriklerini toplayıp cache'e yazar ve alarm eşiklerini inceler.
     */
    public static function serverMetricsTask(): array
    {
        $server = Servers::current();
        if (empty($server['host'])) {
            return ['ok' => false, 'message' => 'Sunucu yapılandırılmadı.'];
        }

        $systemActor = ['id' => null, 'username' => 'system:worker', 'role' => 'admin'];
        try {
            $ssh = Ssh::connect(null, null, $systemActor);
            $status = Status::collect($ssh);
            $events = Events::evaluateMetrics($status, $systemActor);
            Events::resolveOpen(Events::TYPE_SSH_UNREACHABLE, 'server:ssh', 'SSH bağlantısı başarılı');
            return [
                'ok' => true,
                'checked_at' => $status['checked_at'],
                'events_generated' => count($events),
                'summary' => $status['summary'],
            ];
        } catch (Throwable $e) {
            Events::record(
                Events::TYPE_SSH_UNREACHABLE,
                Events::SEV_CRITICAL,
                'server:ssh',
                'Sunucuya SSH ile bağlanılamadı: ' . self::maskSecrets($e->getMessage()),
                'connected',
                'disconnected'
            );
            throw $e;
        }
    }

    /**
     * Zamanlanmış yedekleme görevini yürütür.
     */
    public static function scheduledBackupTask(): array
    {
        $enabled = (bool) Settings::get('scheduled_backup_enabled', 0);
        if (!$enabled) {
            return ['enabled' => false, 'message' => 'Zamanlanmış yedekleme devre dışı.'];
        }

        $server = Servers::current();
        if (empty($server['host'])) {
            return ['ok' => false, 'message' => 'Sunucu yapılandırılmadı.'];
        }

        $type = (string) (Settings::get('scheduled_backup_type') ?: 'db');
        $systemActor = ['id' => null, 'username' => 'system:worker', 'role' => 'admin'];
        $ssh = Ssh::connect(null, null, $systemActor);

        $res = Operations::backupCreate($ssh, $type, $systemActor);
        if (!($res['success'] ?? false)) {
            Events::record(
                Events::TYPE_BACKUP_FAILED,
                Events::SEV_CRITICAL,
                'backup:scheduled',
                'Zamanlanmış yedekleme başarısız: ' . ($res['output'] ?? 'Bilinmeyen hata'),
                null,
                null,
                ['type' => $type]
            );
        }

        return $res;
    }

    /**
     * Yedek bütünlük testini (backup integrity / sha256 / listing) yürütür.
     */
    public static function backupIntegrityCheckTask(): array
    {
        $server = Servers::current();
        if (empty($server['host'])) {
            return ['ok' => false, 'message' => 'Sunucu yapılandırılmadı.'];
        }

        $systemActor = ['id' => null, 'username' => 'system:worker', 'role' => 'admin'];
        $ssh = Ssh::connect(null, null, $systemActor);
        $backups = Operations::backupsList($ssh);

        if (empty($backups)) {
            return ['ok' => true, 'status' => 'skipped', 'message' => 'Kontrol edilecek yedek bulunamadı.'];
        }

        $latest = $backups[0];
        $verification = Operations::backupVerifySha256($ssh, $latest['path']);

        return [
            'ok' => true,
            'backup' => $latest['name'],
            'verified' => $verification['verified'],
            'sha256' => $verification['sha256'],
        ];
    }

    /**
     * Güncelleme kontrolü görevini yürütür.
     */
    public static function updateCheckTask(): array
    {
        try {
            $res = Updater::check(false);
            return [
                'ok' => true,
                'has_update' => !empty($res['has_update']),
                'current_version' => $res['current'] ?? null,
                'latest_version' => $res['latest'] ?? null,
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'error' => self::maskSecrets($e->getMessage()),
            ];
        }
    }

    /**
     * Log analizcisi görevini yürütür (syserr ve hata taraması).
     */
    public static function logAnalysisTask(): array
    {
        $server = Servers::current();
        if (empty($server['host'])) {
            return ['ok' => false, 'message' => 'Sunucu yapılandırılmadı.'];
        }

        $systemActor = ['id' => null, 'username' => 'system:worker', 'role' => 'admin'];
        $ssh = Ssh::connect(null, null, $systemActor);
        $overview = Operations::syserrOverview($ssh);

        return [
            'ok' => true,
            'total_errors' => $overview['total_errors'] ?? 0,
            'error_cores_count' => $overview['error_cores_count'] ?? 0,
        ];
    }

    /**
     * Güvenli geçici dosya temizliği: YALNIZCA storage/tmp içindeki 24 saatten eski dosyaları temizler.
     */
    public static function tempCleanupTask(): array
    {
        $tmpDir = Config::storage('tmp');
        if (!is_dir($tmpDir)) {
            return ['ok' => true, 'deleted_files' => 0, 'bytes_reclaimed' => 0];
        }

        $count = 0;
        $bytes = 0;
        $now = time();
        $cutoff = $now - 86400; // 24 hours

        $iter = new \DirectoryIterator($tmpDir);
        foreach ($iter as $fileInfo) {
            if ($fileInfo->isDot() || $fileInfo->isDir()) {
                continue;
            }
            $fname = $fileInfo->getFilename();
            if (str_starts_with($fname, '.')) {
                continue;
            }
            if ($fileInfo->getMTime() < $cutoff) {
                $size = $fileInfo->getSize();
                if (@unlink($fileInfo->getPathname())) {
                    $count++;
                    $bytes += $size;
                }
            }
        }

        return [
            'ok' => true,
            'deleted_files' => $count,
            'bytes_reclaimed' => $bytes,
        ];
    }

    /**
     * Periyodik rapor üretimi ve özetleme görevi.
     */
    public static function reportGenerationTask(): array
    {
        $summary = Reports::summary('24h');
        return [
            'ok' => true,
            'generated_at' => $summary['generated_at'],
            'uptime_pct' => $summary['uptime']['uptime_pct'] ?? 100.0,
        ];
    }

    /**
     * Planlı görevleri ve geçmiş çalıştırma kayıtlarını listeler.
     */
    public static function listTasks(): array
    {
        if (!Db::configured()) {
            return ['tasks' => [], 'recent_runs' => []];
        }

        return [
            'tasks' => Db::all('SELECT id, name, handler, active, interval_sec, last_run_at, last_status, last_error, error_count, next_run_at FROM scheduled_tasks ORDER BY id ASC'),
            'recent_runs' => Db::all('SELECT id, task_id, task_name, started_at, finished_at, status, duration_ms, LEFT(output, 200) as summary FROM task_runs ORDER BY id DESC LIMIT 50'),
        ];
    }

    /**
     * Görevi "Şimdi Çalıştır" komutuyla anında yürütür.
     * Çift tıklamaya ve eşzamanlı çalıştırmaya karşı kilit (GET_LOCK) korumalıdır.
     */
    public static function runNow(int $taskId, array $actor): array
    {
        if (!Db::configured()) {
            throw new ApiError('Veritabanı yapılandırılmamış.', 500, 'db_error');
        }

        $task = Db::one('SELECT * FROM scheduled_tasks WHERE id = ?', [$taskId]);
        if (!$task) {
            throw ApiError::notFound('Görev bulunamadı.');
        }

        $taskName = (string) $task['name'];
        $lockName = 'm2p_task_' . preg_replace('/[^a-zA-Z0-9_]/', '_', $taskName);

        $locked = false;
        try {
            $locked = (int) Db::val("SELECT GET_LOCK(?, 0)", [$lockName]) === 1;
        } catch (Throwable) {
            $locked = true;
        }

        if (!$locked) {
            throw new ApiError("Bu görev ('{$taskName}') şu anda zaten çalışıyor. Lütfen bitmesini bekleyin.", 409, 'task_locked');
        }

        $startedAt = time();
        $startMicro = microtime(true);
        $status = 'success';
        $outputStr = '';
        $errorMsg = null;

        try {
            $res = self::execute($task);
            $outputStr = is_string($res) ? $res : (json_encode($res, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: 'ok');
        } catch (Throwable $e) {
            $status = 'failed';
            $errorMsg = $e->getMessage();
            $outputStr = "HATA: " . $errorMsg;
        } finally {
            $endMicro = microtime(true);
            $finishedAt = time();
            $durationMs = (int) round(($endMicro - $startMicro) * 1000);

            $safeOutput = self::maskSecrets($outputStr);
            $safeError = $errorMsg !== null ? self::maskSecrets($errorMsg) : null;

            if ($status === 'success') {
                $nextRun = $finishedAt + max(10, (int) $task['interval_sec']);
                Db::exec(
                    'UPDATE scheduled_tasks SET last_run_at = ?, last_status = ?, last_error = NULL, error_count = 0, next_run_at = ?, updated_at = ? WHERE id = ?',
                    [$finishedAt, 'success', $nextRun, $finishedAt, $task['id']]
                );
            } else {
                $errCount = (int) $task['error_count'] + 1;
                $backoff = min(self::MAX_BACKOFF, (int) $task['interval_sec'] * (2 ** min($errCount, 6)));
                $nextRun = $finishedAt + $backoff;
                Db::exec(
                    'UPDATE scheduled_tasks SET last_run_at = ?, last_status = ?, last_error = ?, error_count = ?, next_run_at = ?, updated_at = ? WHERE id = ?',
                    [$finishedAt, 'failed', $safeError, $errCount, $nextRun, $finishedAt, $task['id']]
                );
            }

            try {
                Db::exec(
                    'INSERT INTO task_runs (task_id, task_name, started_at, finished_at, status, output, duration_ms) VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [$task['id'], $taskName, $startedAt, $finishedAt, $status, mb_substr($safeOutput, 0, 5000), $durationMs]
                );
            } catch (Throwable) {
            }

            try {
                Db::exec("SELECT RELEASE_LOCK(?)", [$lockName]);
            } catch (Throwable) {
            }
        }

        Audit::log('task.run_now', $actor, $taskName, [
            'status' => $status,
            'duration_ms' => $durationMs,
        ]);

        return [
            'ok' => $status === 'success',
            'task' => $taskName,
            'status' => $status,
            'duration_ms' => $durationMs,
            'output' => $safeOutput,
            'error' => $safeError,
        ];
    }

    /**
     * Güvenlik ve koruma denetimini yürütür (izinsiz değişiklikler, portlar, şüpheli izler).
     */
    public static function protectionAuditTask(): array
    {
        $server = Servers::current();
        if (empty($server['host'])) {
            return ['ok' => false, 'message' => 'Sunucu yapılandırılmadı.'];
        }

        $systemActor = ['id' => null, 'username' => 'system:worker', 'role' => 'admin'];
        try {
            $ssh = Ssh::connect(null, null, $systemActor);
            $serverId = (int) ($server['id'] ?? 1);
            $p = Protection::auditPermissions($ssh, 'default', $serverId, $systemActor);
            $l = Protection::auditListeningPorts($ssh, 'default', $serverId, $systemActor);
            $s = Protection::scanSuspiciousTraces($ssh, 'default', $serverId, [], $systemActor);

            return [
                'ok' => true,
                'findings_count' => count($p['findings'] ?? []) + count($l['findings'] ?? []) + count($s['findings'] ?? []),
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => self::maskSecrets($e->getMessage())];
        }
    }

    /**
     * Süreç kaynak örneklemesi ve bellek sızıntısı tespiti görevini yürütür.
     */
    public static function resourceSampleTask(): array
    {
        $server = Servers::current();
        if (empty($server['host'])) {
            return ['ok' => false, 'message' => 'Sunucu yapılandırılmadı.'];
        }

        $systemActor = ['id' => null, 'username' => 'system:worker', 'role' => 'admin'];
        try {
            $ssh = Ssh::connect(null, null, $systemActor);
            $sampled = ResourceMonitor::sampleProcesses($ssh);
            $cleaned = ResourceMonitor::cleanupSamples();
            $trends = ResourceMonitor::getTrends(86400);
            $alerted = ResourceMonitor::checkAndAlertLeaks($trends);

            return [
                'ok' => true,
                'sampled_cores' => count($sampled),
                'cleaned_rows' => $cleaned,
                'alerted_cores' => $alerted,
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => self::maskSecrets($e->getMessage())];
        }
    }

    /**
     * ZFS, disk kapasitesi ve SMART donanım sağlığı kontrolü görevini yürütür.
     */
    /**
     * Günlük pasif sunucu kimlik kartı anlık görüntüsü alır.
     */
    public static function serverCardSnapshotTask(): array
    {
        $server = Servers::current();
        if (empty($server['host'])) {
            return ['ok' => false, 'message' => 'Sunucu yapılandırılmadı.'];
        }

        $systemActor = ['id' => null, 'username' => 'system:worker', 'role' => 'admin'];
        try {
            $ssh = Ssh::connect(null, null, $systemActor);
            $card = ServerCard::collect($ssh, true);
            $res = ServerCard::saveSnapshot($card);
            return [
                'ok' => true,
                'id' => $res['id'] ?? null,
                'summary_hash' => $res['summary_hash'] ?? null,
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => self::maskSecrets($e->getMessage())];
        }
    }

    public static function diskHealthTask(): array
    {
        $server = Servers::current();
        if (empty($server['host'])) {
            return ['ok' => false, 'message' => 'Sunucu yapılandırılmadı.'];
        }

        $systemActor = ['id' => null, 'username' => 'system:worker', 'role' => 'admin'];
        try {
            $ssh = Ssh::connect(null, null, $systemActor);
            $res = DiskHealth::check($ssh);
            return [
                'ok' => true,
                'findings_count' => count($res['findings'] ?? []),
                'has_zfs' => !empty($res['has_zfs']),
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => self::maskSecrets($e->getMessage())];
        }
    }

    /**
     * 30 dakikada bir pasif olarak yeni core dosyalarını tarar ve gruplar (core silmez).
     */
    public static function crashGroupScanTask(): array
    {
        $server = Servers::current();
        if (empty($server['host'])) {
            return ['ok' => false, 'message' => 'Sunucu yapılandırılmadı.'];
        }

        $systemActor = ['id' => null, 'username' => 'system:worker', 'role' => 'admin'];
        try {
            $ssh = Ssh::connect(null, null, $systemActor);
            $res = Operations::scanAndGroupCrashes($ssh);
            return [
                'ok' => true,
                'scanned' => count($res['processed'] ?? []),
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => self::maskSecrets($e->getMessage())];
        }
    }

    /**
     * Görevin aktiflik durumunu açar veya kapatır.
     */
    public static function toggleTask(int $taskId, bool $active, array $actor): array
    {
        $task = Db::one('SELECT * FROM scheduled_tasks WHERE id = ?', [$taskId]);
        if (!$task) {
            throw ApiError::notFound('Görev bulunamadı.');
        }

        Db::exec('UPDATE scheduled_tasks SET active = ?, updated_at = ? WHERE id = ?', [
            $active ? 1 : 0,
            time(),
            $taskId,
        ]);

        Audit::log('task.toggle', $actor, (string) $task['name'], ['active' => $active]);

        return ['id' => $taskId, 'active' => $active];
    }

    /**
     * Görevin sıklığını ve aktiflik durumunu günceller.
     */
    public static function updateTask(int $taskId, int $intervalSec, bool $active, array $actor): array
    {
        $task = Db::one('SELECT * FROM scheduled_tasks WHERE id = ?', [$taskId]);
        if (!$task) {
            throw ApiError::notFound('Görev bulunamadı.');
        }

        $intervalSec = max(10, min(604800, $intervalSec)); // 10s - 7d

        Db::exec('UPDATE scheduled_tasks SET interval_sec = ?, active = ?, updated_at = ? WHERE id = ?', [
            $intervalSec,
            $active ? 1 : 0,
            time(),
            $taskId,
        ]);

        Audit::log('task.update', $actor, (string) $task['name'], [
            'interval_sec' => $intervalSec,
            'active' => $active,
        ]);

        return ['id' => $taskId, 'interval_sec' => $intervalSec, 'active' => $active];
    }

    /**
     * Çıktılardaki parolaları, tokenları ve anahtarları maskeler.
     */
    public static function maskSecrets(string $text): string
    {
        if ($text === '') {
            return '';
        }

        // 1. SSH / PGP Özel anahtar blokları
        $text = (string) preg_replace(
            '/(-----BEGIN [A-Z0-9 ]+PRIVATE KEY-----)[\s\S]+?(-----END [A-Z0-9 ]+PRIVATE KEY-----)/',
            "$1\n[FILTERED PRIVATE KEY]\n$2",
            $text
        );

        // 2. GitHub PAT tokenları
        $text = (string) preg_replace(
            '/(gh[pousr]_[A-Za-z0-9_]{16,}|github_pat_[A-Za-z0-9_]{22,})/',
            'ghp_••••••••',
            $text
        );

        // 3. MySQL --password ve -p argümanları
        $text = (string) preg_replace('/(?<=\s|^)(--password=)([\'"]?)[^\s\'"]+\2/i', '$1[FILTERED]', $text);
        $text = (string) preg_replace('/(?<=\s|^)(-p)([\'"]?)(?![\s\'"])[^\s\'"]+\2/', '$1[FILTERED]', $text);

        // 4. Anahtar-değer gizli alanları (password, secret, token, api_key vb.)
        $text = (string) preg_replace(
            '/(?i)\b(password|passphrase|secret|token|api[_-]?key|client[_-]?secret)\b(\s*[:=]\s*)(?!\[FILTERED\]|•)[^\s,;]+/',
            '$1$2••••••••',
            $text
        );

        // 5. Authorization / Bearer başlıkları
        $text = (string) preg_replace(
            '/(?i)(authorization:\s*Bearer\s+)[A-Za-z0-9._~+\/-]+=*/',
            '$1••••••••',
            $text
        );

        return $text;
    }

    /**
     * Worker kalp atışını (heartbeat) kaydeder.
     */
    public static function touchHeartbeat(int $timestamp): void
    {
        try {
            if (Db::configured()) {
                Settings::set(['worker_last_seen_at' => (string) $timestamp]);
            }
        } catch (Throwable) {
            // DB erişilemezse yerel geçici dosyaya yaz
        }

        @file_put_contents(
            Config::storage('tmp/worker_heartbeat.json'),
            json_encode(['last_seen_at' => $timestamp], JSON_UNESCAPED_SLASHES)
        );
    }

    /**
     * Worker sağlık durumunu döner.
     *
     * @return array{last_seen_at: ?int, is_healthy: bool, overdue: bool, seconds_ago: ?int}
     */
    public static function health(): array
    {
        $lastSeen = null;

        try {
            if (Db::configured()) {
                $val = Settings::get('worker_last_seen_at');
                if ($val !== null && is_numeric($val)) {
                    $lastSeen = (int) $val;
                }
            }
        } catch (Throwable) {
            // fallback to file
        }

        if ($lastSeen === null) {
            $file = Config::storage('tmp/worker_heartbeat.json');
            if (is_file($file)) {
                $data = json_decode((string) file_get_contents($file), true);
                if (isset($data['last_seen_at'])) {
                    $lastSeen = (int) $data['last_seen_at'];
                }
            }
        }

        if ($lastSeen === null) {
            return [
                'last_seen_at' => null,
                'is_healthy' => false,
                'overdue' => true,
                'seconds_ago' => null,
            ];
        }

        $now = time();
        $diff = max(0, $now - $lastSeen);
        $overdueThreshold = 2 * self::DEFAULT_INTERVAL; // 2 aralıktan (120 sn) uzun sürerse gecikmiş
        $overdue = $diff > $overdueThreshold;

        return [
            'last_seen_at' => $lastSeen,
            'is_healthy' => !$overdue,
            'overdue' => $overdue,
            'seconds_ago' => $diff,
        ];
    }
}
