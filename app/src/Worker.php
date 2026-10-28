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

        $server = Servers::get();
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
        $server = Servers::get();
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

        $server = Servers::get();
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
