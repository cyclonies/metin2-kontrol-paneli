<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use Throwable;

/**
 * Kontrol Merkezi — Olay ve Alarm Yönetim Merkezi (Event & Alert Center)
 *
 * Servis çökmeleri, kaynak aşımı, güvenlik alarmları ve sistem olaylarını takip eder.
 * Cooldown, flapping (sürekli aç-kapa) koruması ve bildirim dağıtımı sağlar.
 */
final class Events
{
    public const SEV_INFO = 'info';
    public const SEV_WARNING = 'warning';
    public const SEV_CRITICAL = 'critical';

    public const STATUS_OPEN = 'open';
    public const STATUS_ACKNOWLEDGED = 'acknowledged';
    public const STATUS_RESOLVED = 'resolved';

    public const TYPE_SERVICE_DOWN = 'service_down';
    public const TYPE_SSH_UNREACHABLE = 'ssh_unreachable';
    public const TYPE_CPU_THRESHOLD = 'cpu_threshold';
    public const TYPE_RAM_THRESHOLD = 'ram_threshold';
    public const TYPE_DISK_THRESHOLD = 'disk_threshold';
    public const TYPE_UPDATE_FAILED = 'update_failed';
    public const TYPE_BACKUP_FAILED = 'backup_failed';
    public const TYPE_SECURITY_EVENT = 'security_event';
    public const TYPE_WORKER_STALLED = 'worker_stalled';

    public const DEFAULT_COOLDOWN = 300; // 5 dakika
    public const FLAPPING_WINDOW = 600;   // 10 dakika
    public const FLAPPING_THRESHOLD = 3;  // 10 dk içinde 3+ kez durum değişimi

    /** @var NotificationChannel[] */
    private static array $channels = [];

    /**
     * Yeni bir bildirim kanalı kaydeder.
     */
    public static function registerChannel(NotificationChannel $channel): void
    {
        self::$channels[$channel->id()] = $channel;
    }

    /**
     * Kayıtlı bildirim kanallarını listeler.
     *
     * @return array<string, array{id: string, title: string, available: bool}>
     */
    public static function listChannels(): array
    {
        $list = [
            'panel' => [
                'id' => 'panel',
                'title' => 'Panel İçi Olay Merkezi',
                'available' => true,
            ],
        ];

        foreach (self::$channels as $id => $ch) {
            $list[$id] = [
                'id' => $ch->id(),
                'title' => $ch->title(),
                'available' => $ch->isAvailable(),
            ];
        }

        return $list;
    }

    /**
     * Olay kaydeder veya açık eşleşen olayın tekrar sayısını günceller.
     *
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    public static function record(
        string $type,
        string $severity,
        string $source,
        string $message,
        ?string $thresholdVal = null,
        ?string $currentVal = null,
        array $meta = []
    ): array {
        $now = time();

        // Flapping (dalgalanma) kontrolü
        $flapping = self::checkFlapping($type, $source, $now);
        if ($flapping) {
            $severity = self::SEV_CRITICAL;
            $meta['flapping'] = true;
            $message = "[FLAPPING TESPİT EDİLDİ] " . $message;
        }

        if (Db::configured()) {
            try {
                // Açık veya incelenmekte olan aynı tip ve kaynaktaki olayı bul
                $existing = Db::row(
                    'SELECT id, repeat_count, first_seen_at, last_seen_at, status FROM events WHERE type = ? AND source = ? AND status IN (?, ?) ORDER BY id DESC LIMIT 1',
                    [$type, $source, self::STATUS_OPEN, self::STATUS_ACKNOWLEDGED]
                );

                if ($existing) {
                    $id = (int) $existing['id'];
                    $repeats = (int) $existing['repeat_count'] + 1;
                    Db::exec(
                        'UPDATE events SET last_seen_at = ?, repeat_count = ?, message = ?, current_val = ?, severity = ?, meta = ?, updated_at = ? WHERE id = ?',
                        [$now, $repeats, $message, $currentVal, $severity, json_encode($meta, JSON_UNESCAPED_SLASHES), $now, $id]
                    );

                    $event = [
                        'id' => $id,
                        'type' => $type,
                        'severity' => $severity,
                        'source' => $source,
                        'message' => $message,
                        'threshold_val' => $thresholdVal,
                        'current_val' => $currentVal,
                        'first_seen_at' => (int) $existing['first_seen_at'],
                        'last_seen_at' => $now,
                        'repeat_count' => $repeats,
                        'status' => $existing['status'],
                        'meta' => $meta,
                    ];
                    self::dispatch($event);
                    return $event;
                }

                // Yeni olay oluştur
                $id = Db::insert('events', [
                    'type' => $type,
                    'severity' => $severity,
                    'source' => $source,
                    'message' => $message,
                    'threshold_val' => $thresholdVal,
                    'current_val' => $currentVal,
                    'first_seen_at' => $now,
                    'last_seen_at' => $now,
                    'repeat_count' => 1,
                    'status' => self::STATUS_OPEN,
                    'meta' => json_encode($meta, JSON_UNESCAPED_SLASHES),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $event = [
                    'id' => $id,
                    'type' => $type,
                    'severity' => $severity,
                    'source' => $source,
                    'message' => $message,
                    'threshold_val' => $thresholdVal,
                    'current_val' => $currentVal,
                    'first_seen_at' => $now,
                    'last_seen_at' => $now,
                    'repeat_count' => 1,
                    'status' => self::STATUS_OPEN,
                    'meta' => $meta,
                ];
                self::dispatch($event);
                return $event;
            } catch (Throwable) {
                // DB arızası durumunda yerel fallback'e yaz
            }
        }

        // DB yoksa veya hata verdiyse yerel depoya kaydet
        return self::recordFallback($type, $severity, $source, $message, $thresholdVal, $currentVal, $meta, $now);
    }

    /**
     * Olayı onaylandı (acknowledged) olarak işaretler.
     */
    public static function acknowledge(int $id, array $actor): bool
    {
        $now = time();
        if (!Db::configured()) {
            return false;
        }

        $res = Db::exec(
            'UPDATE events SET status = ?, updated_at = ? WHERE id = ? AND status = ?',
            [self::STATUS_ACKNOWLEDGED, $now, $id, self::STATUS_OPEN]
        );

        if ($res > 0) {
            Audit::log('events.acknowledge', $actor, "event #{$id}");
            return true;
        }

        return false;
    }

    /**
     * Olayı çözüldü (resolved) olarak işaretler.
     */
    public static function resolve(int $id, array $actor, ?string $note = null): bool
    {
        $now = time();
        if (!Db::configured()) {
            return false;
        }

        $row = Db::row('SELECT meta FROM events WHERE id = ?', [$id]);
        $meta = $row && !empty($row['meta']) ? (json_decode((string) $row['meta'], true) ?: []) : [];
        if ($note !== null) {
            $meta['resolution_note'] = $note;
            $meta['resolved_by'] = $actor['username'] ?? 'system';
        }

        $res = Db::exec(
            'UPDATE events SET status = ?, resolved_at = ?, meta = ?, updated_at = ? WHERE id = ? AND status != ?',
            [self::STATUS_RESOLVED, $now, json_encode($meta, JSON_UNESCAPED_SLASHES), $now, $id, self::STATUS_RESOLVED]
        );

        if ($res > 0) {
            Audit::log('events.resolve', $actor, "event #{$id}", ['note' => $note]);
            return true;
        }

        return false;
    }

    /**
     * Belirli bir tip ve kaynaktaki tüm açık olayları çözüldü yapar (örneğin servis yeniden ayağa kalktığında).
     */
    public static function resolveOpen(string $type, string $source, string $note = ''): int
    {
        $now = time();
        if (!Db::configured()) {
            return 0;
        }

        try {
            return Db::exec(
                'UPDATE events SET status = ?, resolved_at = ?, updated_at = ? WHERE type = ? AND source = ? AND status IN (?, ?)',
                [self::STATUS_RESOLVED, $now, $now, $type, $source, self::STATUS_OPEN, self::STATUS_ACKNOWLEDGED]
            );
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * Olayları listeler.
     *
     * @param array{status?: string, severity?: string, type?: string} $filters
     * @return array{events: array<mixed>, total: int}
     */
    public static function list(array $filters = [], int $limit = 50, int $offset = 0): array
    {
        if (!Db::configured()) {
            $fallback = self::readFallback();
            return ['events' => array_slice(array_reverse($fallback), $offset, $limit), 'total' => count($fallback)];
        }

        try {
            $where = [];
            $params = [];

            if (!empty($filters['status'])) {
                $where[] = 'status = ?';
                $params[] = $filters['status'];
            }
            if (!empty($filters['severity'])) {
                $where[] = 'severity = ?';
                $params[] = $filters['severity'];
            }
            if (!empty($filters['type'])) {
                $where[] = 'type = ?';
                $params[] = $filters['type'];
            }

            $wSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
            $total = (int) Db::val("SELECT COUNT(*) FROM events $wSql", $params);

            $rows = Db::all(
                "SELECT * FROM events $wSql ORDER BY id DESC LIMIT $limit OFFSET $offset",
                $params
            );

            foreach ($rows as &$r) {
                $r['meta'] = !empty($r['meta']) ? json_decode((string) $r['meta'], true) : null;
            }

            return ['events' => $rows, 'total' => $total];
        } catch (Throwable) {
            $fallback = self::readFallback();
            return ['events' => array_slice(array_reverse($fallback), $offset, $limit), 'total' => count($fallback)];
        }
    }

    /**
     * Olay istatistik özeti döner.
     *
     * @return array{open_total: int, critical: int, warning: int, info: int}
     */
    public static function summary(): array
    {
        if (!Db::configured()) {
            return ['open_total' => 0, 'critical' => 0, 'warning' => 0, 'info' => 0];
        }

        try {
            $rows = Db::all(
                'SELECT severity, COUNT(*) as cnt FROM events WHERE status IN (?, ?) GROUP BY severity',
                [self::STATUS_OPEN, self::STATUS_ACKNOWLEDGED]
            );

            $summary = ['open_total' => 0, 'critical' => 0, 'warning' => 0, 'info' => 0];
            foreach ($rows as $r) {
                $cnt = (int) $r['cnt'];
                $summary['open_total'] += $cnt;
                if (isset($summary[$r['severity']])) {
                    $summary[$r['severity']] = $cnt;
                }
            }
            return $summary;
        } catch (Throwable) {
            return ['open_total' => 0, 'critical' => 0, 'warning' => 0, 'info' => 0];
        }
    }

    /**
     * Sunucu metriklerini inceler ve eşikleri aşan durumlarda olay üretir.
     *
     * @param array<string, mixed> $status Status::collect veya cached çıktısı
     * @return array<string, mixed> Üretilen olaylar ve çözülen durumlar
     */
    public static function evaluateMetrics(array $status, ?array $actor = null): array
    {
        $evaluated = [];
        $metrics = $status['metrics'] ?? [];
        $services = $status['services'] ?? [];
        $summary = $status['summary'] ?? [];

        // 1. Servis durumları (Eğer tüm sunucu bilinçli olarak durdurulmamışsa)
        if (($summary['state'] ?? '') !== 'stopped') {
            foreach ($services as $s) {
                $sName = (string) ($s['name'] ?? 'service');
                $statusState = (string) ($s['status'] ?? 'unknown');

                if ($statusState === 'stopped') {
                    if (Control::isManuallyStopped($sName)) {
                        continue; // Bilerek kapatıldı (manual stop), service_down üretme
                    }
                    $evaluated[] = self::record(
                        self::TYPE_SERVICE_DOWN,
                        self::SEV_CRITICAL,
                        $sName,
                        "Servis beklenmedik şekilde durdu: {$sName}",
                        'running',
                        'stopped',
                        ['service' => $s]
                    );
                } elseif ($statusState === 'running') {
                    // Servis çalışıyorsa açık serv_down olayını çöz
                    self::resolveOpen(self::TYPE_SERVICE_DOWN, $sName, 'Servis normale döndü');
                }
            }
        }

        // 2. CPU Kullanımı Eşiği (> %90)
        $cpu = $metrics['cpu_pct'] ?? null;
        if ($cpu !== null) {
            if ($cpu >= 90.0) {
                $evaluated[] = self::record(
                    self::TYPE_CPU_THRESHOLD,
                    self::SEV_WARNING,
                    'server:cpu',
                    "Yüksek CPU kullanımı: %{$cpu}",
                    '%90',
                    "%{$cpu}",
                    ['cpu_pct' => $cpu]
                );
            } else {
                self::resolveOpen(self::TYPE_CPU_THRESHOLD, 'server:cpu', 'CPU kullanımı normale döndü');
            }
        }

        // 3. RAM Kullanımı Eşiği (> %90)
        $memTotal = $metrics['mem_total'] ?? null;
        $memUsed = $metrics['mem_used'] ?? null;
        if ($memTotal && $memUsed && $memTotal > 0) {
            $ramPct = round(($memUsed / $memTotal) * 100, 1);
            if ($ramPct >= 90.0) {
                $evaluated[] = self::record(
                    self::TYPE_RAM_THRESHOLD,
                    self::SEV_WARNING,
                    'server:ram',
                    "Yüksek bellek (RAM) kullanımı: %{$ramPct}",
                    '%90',
                    "%{$ramPct}",
                    ['ram_pct' => $ramPct, 'used_bytes' => $memUsed, 'total_bytes' => $memTotal]
                );
            } else {
                self::resolveOpen(self::TYPE_RAM_THRESHOLD, 'server:ram', 'Bellek kullanımı normale döndü');
            }
        }

        // 4. Disk Kullanımı Eşiği (> %85)
        $disk = $metrics['disk'] ?? null;
        if ($disk && isset($disk['total'], $disk['used']) && $disk['total'] > 0) {
            $diskPct = round(($disk['used'] / $disk['total']) * 100, 1);
            $mount = $disk['mount'] ?? 'root';
            if ($diskPct >= 85.0) {
                $evaluated[] = self::record(
                    self::TYPE_DISK_THRESHOLD,
                    self::SEV_CRITICAL,
                    "disk:{$mount}",
                    "Kritik disk doluluğu ({$mount}): %{$diskPct}",
                    '%85',
                    "%{$diskPct}",
                    ['disk_pct' => $diskPct, 'disk' => $disk]
                );
            } else {
                self::resolveOpen(self::TYPE_DISK_THRESHOLD, "disk:{$mount}", 'Disk doluluğu normale döndü');
            }
        }

        // 5. Worker Sağlık Kontrolü (Worker 2 aralıktan uzun süredir durmuşsa)
        $wHealth = Worker::health();
        if ($wHealth['overdue']) {
            $evaluated[] = self::record(
                self::TYPE_WORKER_STALLED,
                self::SEV_WARNING,
                'worker',
                'Arka plan çalışanı (worker) gecikmiş veya durmuş görünüyor.',
                '120s',
                ($wHealth['seconds_ago'] ?? 'null') . 's'
            );
        } else {
            self::resolveOpen(self::TYPE_WORKER_STALLED, 'worker', 'Arka plan çalışanı aktif ve sağlıklı');
        }

        return $evaluated;
    }

    /**
     * Flapping (kısa aralıklarla tekrarlanan durum değişimi) kontrolü.
     */
    private static function checkFlapping(string $type, string $source, int $now): bool
    {
        $trackerFile = Config::storage('tmp/flapping_tracker.json');
        $tracker = is_file($trackerFile) ? (json_decode((string) file_get_contents($trackerFile), true) ?: []) : [];

        $key = "{$type}:{$source}";
        $history = $tracker[$key] ?? [];

        // 10 dakikadan eski kayıtları temizle
        $history = array_values(array_filter($history, static fn($t) => is_numeric($t) && (int) $t > $now - self::FLAPPING_WINDOW));
        $history[] = $now;

        $tracker[$key] = $history;
        @file_put_contents($trackerFile, json_encode($tracker));

        return count($history) >= self::FLAPPING_THRESHOLD;
    }

    /**
     * Bildirim kanallarına olayı dağıtır.
     */
    private static function dispatch(array $event): void
    {
        foreach (self::$channels as $ch) {
            try {
                if ($ch->isAvailable()) {
                    $ch->send($event);
                }
            } catch (Throwable) {
                // Harici kanal hatası panelin akışını bozamaz
            }
        }
    }

    /**
     * Veritabanı yokken yerel geçici depolamaya yazar.
     */
    private static function recordFallback(
        string $type,
        string $severity,
        string $source,
        string $message,
        ?string $thresholdVal,
        ?string $currentVal,
        array $meta,
        int $now
    ): array {
        $file = Config::storage('tmp/events_fallback.json');
        $events = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];

        $event = [
            'id' => count($events) + 1,
            'type' => $type,
            'severity' => $severity,
            'source' => $source,
            'message' => $message,
            'threshold_val' => $thresholdVal,
            'current_val' => $currentVal,
            'first_seen_at' => $now,
            'last_seen_at' => $now,
            'repeat_count' => 1,
            'status' => self::STATUS_OPEN,
            'meta' => $meta,
        ];

        $events[] = $event;
        if (count($events) > 100) {
            $events = array_slice($events, -100);
        }

        @file_put_contents($file, json_encode($events, JSON_UNESCAPED_SLASHES));
        return $event;
    }

    /**
     * @return array<mixed>
     */
    private static function readFallback(): array
    {
        $file = Config::storage('tmp/events_fallback.json');
        if (!is_file($file)) {
            return [];
        }
        return json_decode((string) file_get_contents($file), true) ?: [];
    }
}
