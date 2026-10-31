<?php
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;

final class Timeline
{
    public const SOURCE_EVENTS = 'events';
    public const SOURCE_AUDIT = 'audit';
    public const SOURCE_TASK = 'task';
    public const SOURCE_UPDATE = 'update';
    public const SOURCE_NOTE = 'note';

    /**
     * Mevcut tüm kaynaklardan olayları çekip tek bir kronolojik akışta birleştirir.
     * Yan etkisizdir (yeni veri toplama/yazma yapmaz).
     */
    public static function list(array $filters = []): array
    {
        if (!Db::configured()) {
            return [
                'items' => [],
                'total' => 0,
                'page' => 1,
                'limit' => 50,
                'pages' => 1,
            ];
        }

        $now = time();
        $since = isset($filters['since']) && is_numeric($filters['since']) ? (int) $filters['since'] : ($now - (7 * 86400));
        $until = isset($filters['until']) && is_numeric($filters['until']) ? (int) $filters['until'] : $now;
        $sourceFilter = trim((string) ($filters['source'] ?? 'all'));
        $severityFilter = trim((string) ($filters['severity'] ?? 'all'));
        $search = trim((string) ($filters['search'] ?? ''));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $limit = min(200, max(1, (int) ($filters['limit'] ?? 50)));

        $items = [];

        // 1. Events (Sistem alarmları, donanım/servis metrikleri, çökmeler)
        if ($sourceFilter === 'all' || $sourceFilter === self::SOURCE_EVENTS) {
            try {
                $rows = Db::all(
                    'SELECT id, type, severity, source, message, first_seen_at, last_seen_at, repeat_count, status, meta, created_at
                     FROM events WHERE last_seen_at >= ? AND last_seen_at <= ? ORDER BY last_seen_at DESC LIMIT 500',
                    [$since, $until]
                );
                foreach ($rows as $r) {
                    $sev = (string) ($r['severity'] ?? 'info');
                    $src = (string) ($r['source'] ?? '');
                    $targetScreen = 'dashboard';
                    if (str_starts_with($src, 'crash:')) {
                        $targetScreen = 'crashes';
                    } elseif (str_starts_with($src, 'disk:')) {
                        $targetScreen = 'dashboard';
                    }

                    $items[] = [
                        'id' => 'event_' . $r['id'],
                        'source' => self::SOURCE_EVENTS,
                        'source_title' => 'Sistem Olayı',
                        'timestamp' => (int) $r['last_seen_at'],
                        'time_fmt' => date('Y-m-d H:i:s', (int) $r['last_seen_at']),
                        'severity' => in_array($sev, ['info', 'warning', 'critical'], true) ? $sev : 'info',
                        'title' => '[Olay] ' . $r['type'],
                        'message' => Worker::maskSecrets((string) $r['message']),
                        'actor' => ['username' => 'Sistem', 'role' => 'system'],
                        'source_ref' => 'event:' . $r['id'],
                        'target_screen' => $targetScreen,
                        'details' => [
                            'repeats' => (int) ($r['repeat_count'] ?? 1),
                            'status' => $r['status'] ?? 'open',
                            'source' => $r['source'] ?? '',
                        ],
                    ];
                }
            } catch (\Throwable) {}
        }

        // 2. Audit Log (Kullanıcı eylemleri: servis kontrol, yedek, ayarlar, kanal kapatma)
        if ($sourceFilter === 'all' || $sourceFilter === self::SOURCE_AUDIT) {
            try {
                $rows = Db::all(
                    'SELECT id, user_id, username, ip, action, target, details, created_at
                     FROM audit_log WHERE created_at >= ? AND created_at <= ? ORDER BY created_at DESC LIMIT 500',
                    [$since, $until]
                );
                foreach ($rows as $r) {
                    $action = (string) ($r['action'] ?? '');
                    $target = (string) ($r['target'] ?? '');
                    $details = $r['details'] ?? '';

                    $sev = 'info';
                    if (str_starts_with($action, 'auth.failed')) {
                        $sev = 'warning';
                    } elseif (str_contains($action, 'stop') || str_contains($action, 'delete') || str_contains($action, 'restore')) {
                        $sev = 'warning';
                    }

                    $targetScreen = 'audit';
                    if (str_starts_with($action, 'server.') || str_starts_with($action, 'service.') || str_starts_with($action, 'control.')) {
                        $targetScreen = 'control';
                    } elseif (str_starts_with($action, 'backup.')) {
                        $targetScreen = 'backups';
                    } elseif (str_starts_with($action, 'update.')) {
                        $targetScreen = 'updates';
                    } elseif (str_starts_with($action, 'protection.')) {
                        $targetScreen = 'protection';
                    } elseif (str_starts_with($action, 'crash.') || str_starts_with($action, 'syserr.')) {
                        $targetScreen = 'crashes';
                    }

                    $msg = '';
                    if ($target !== '') {
                        $msg .= 'Hedef: ' . $target;
                    }
                    if ($details) {
                        $dStr = is_string($details) ? $details : json_encode($details, JSON_UNESCAPED_SLASHES);
                        $msg .= ($msg !== '' ? ' | ' : '') . $dStr;
                    }

                    $items[] = [
                        'id' => 'audit_' . $r['id'],
                        'source' => self::SOURCE_AUDIT,
                        'source_title' => 'Denetim İzi (Audit)',
                        'timestamp' => (int) $r['created_at'],
                        'time_fmt' => date('Y-m-d H:i:s', (int) $r['created_at']),
                        'severity' => $sev,
                        'title' => '[Audit] ' . $action,
                        'message' => Worker::maskSecrets($msg ?: $action),
                        'actor' => [
                            'id' => $r['user_id'] ? (int) $r['user_id'] : null,
                            'username' => $r['username'] ?: 'Sistem',
                            'ip' => $r['ip'] ?? '',
                        ],
                        'source_ref' => 'audit:' . $r['id'],
                        'target_screen' => $targetScreen,
                        'details' => [
                            'action' => $action,
                            'target' => $target,
                        ],
                    ];
                }
            } catch (\Throwable) {}
        }

        // 3. Task Runs (Zamanlanmış görevler ve arka plan işleri)
        if ($sourceFilter === 'all' || $sourceFilter === self::SOURCE_TASK) {
            try {
                $rows = Db::all(
                    'SELECT id, task_id, task_name, started_at, finished_at, status, output, duration_ms
                     FROM task_runs WHERE finished_at >= ? AND finished_at <= ? ORDER BY finished_at DESC LIMIT 300',
                    [$since, $until]
                );
                foreach ($rows as $r) {
                    $st = (string) ($r['status'] ?? 'success');
                    $sev = match ($st) {
                        'failed' => 'critical',
                        'timeout' => 'warning',
                        default => 'info',
                    };

                    $outSnippet = mb_substr(trim((string) ($r['output'] ?? '')), 0, 200);
                    $taskName = (string) ($r['task_name'] ?? 'görev');

                    $items[] = [
                        'id' => 'task_' . $r['id'],
                        'source' => self::SOURCE_TASK,
                        'source_title' => 'Arka Plan Görevi',
                        'timestamp' => (int) $r['finished_at'],
                        'time_fmt' => date('Y-m-d H:i:s', (int) $r['finished_at']),
                        'severity' => $sev,
                        'title' => '[Görev] ' . $taskName . ' (' . $st . ')',
                        'message' => Worker::maskSecrets($outSnippet ?: ("Süre: " . ($r['duration_ms'] ?? 0) . "ms")),
                        'actor' => ['username' => 'Worker', 'role' => 'system'],
                        'source_ref' => 'task:' . $r['id'],
                        'target_screen' => ($taskName === 'watchdog' ? 'crashes' : 'dashboard'),
                        'details' => [
                            'task_name' => $taskName,
                            'status' => $st,
                            'duration_ms' => (int) ($r['duration_ms'] ?? 0),
                        ],
                    ];
                }
            } catch (\Throwable) {}
        }

        // 4. Update History (Sistem güncellemeleri ve dağıtımlar)
        if ($sourceFilter === 'all' || $sourceFilter === self::SOURCE_UPDATE) {
            try {
                $rows = Db::all(
                    'SELECT id, version, from_version, status, git_commit, installed_by, installed_at, duration_ms, details
                     FROM update_history WHERE installed_at >= ? AND installed_at <= ? ORDER BY installed_at DESC LIMIT 100',
                    [$since, $until]
                );
                foreach ($rows as $r) {
                    $st = (string) ($r['status'] ?? '');
                    $sev = ($st === 'failed') ? 'critical' : 'info';
                    $v = (string) ($r['version'] ?? '—');
                    $user = (string) ($r['installed_by'] ?? 'Sistem');

                    $items[] = [
                        'id' => 'update_' . $r['id'],
                        'source' => self::SOURCE_UPDATE,
                        'source_title' => 'Sistem Güncellemesi',
                        'timestamp' => (int) $r['installed_at'],
                        'time_fmt' => date('Y-m-d H:i:s', (int) $r['installed_at']),
                        'severity' => $sev,
                        'title' => '[Güncelleme] Sürüm: ' . $v,
                        'message' => Worker::maskSecrets("Durum: {$st} | Yükleyen: {$user} | Commit: " . substr((string) ($r['git_commit'] ?? ''), 0, 7)),
                        'actor' => ['username' => $user, 'role' => 'admin'],
                        'source_ref' => 'update:' . $r['id'],
                        'target_screen' => 'updates',
                        'details' => [
                            'version' => $v,
                            'status' => $st,
                        ],
                    ];
                }
            } catch (\Throwable) {}
        }

        // 5. Timeline Notes (Operatör ve yönetici açıklamaları)
        if ($sourceFilter === 'all' || $sourceFilter === self::SOURCE_NOTE) {
            try {
                $rows = Db::all(
                    'SELECT id, user_id, author, text, source_ref, created_at
                     FROM timeline_notes WHERE created_at >= ? AND created_at <= ? ORDER BY created_at DESC LIMIT 300',
                    [$since, $until]
                );
                foreach ($rows as $r) {
                    $items[] = [
                        'id' => 'note_' . $r['id'],
                        'source' => self::SOURCE_NOTE,
                        'source_title' => 'Operatör Notu',
                        'timestamp' => (int) $r['created_at'],
                        'time_fmt' => date('Y-m-d H:i:s', (int) $r['created_at']),
                        'severity' => 'info',
                        'title' => '[Not] ' . ($r['author'] ?: 'Operatör'),
                        'message' => Worker::maskSecrets((string) $r['text']),
                        'actor' => [
                            'id' => $r['user_id'] ? (int) $r['user_id'] : null,
                            'username' => $r['author'] ?: 'Operatör',
                        ],
                        'source_ref' => (string) ($r['source_ref'] ?: ('note:' . $r['id'])),
                        'target_screen' => null,
                        'details' => [
                            'source_ref' => $r['source_ref'] ?? '',
                        ],
                    ];
                }
            } catch (\Throwable) {}
        }

        // Filtreleme (Önem & Arama)
        if ($severityFilter !== 'all') {
            $items = array_values(array_filter($items, static fn($it) => $it['severity'] === $severityFilter));
        }

        if ($search !== '') {
            $sLower = mb_strtolower($search);
            $items = array_values(array_filter($items, static function ($it) use ($sLower) {
                return str_contains(mb_strtolower($it['title']), $sLower)
                    || str_contains(mb_strtolower($it['message']), $sLower)
                    || str_contains(mb_strtolower($it['actor']['username'] ?? ''), $sLower)
                    || str_contains(mb_strtolower($it['source_ref'] ?? ''), $sLower);
            }));
        }

        // Kronolojik sıralama (Zaman damgasına göre DESC, ardından ID DESC)
        usort($items, static function (array $a, array $b) {
            if ($a['timestamp'] === $b['timestamp']) {
                return strcmp($b['id'], $a['id']);
            }
            return $b['timestamp'] <=> $a['timestamp'];
        });

        $total = count($items);
        $offset = ($page - 1) * $limit;
        $pageItems = array_slice($items, $offset, $limit);

        return [
            'items' => $pageItems,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'pages' => (int) ceil($total / $limit) ?: 1,
            'filter' => [
                'since' => $since,
                'until' => $until,
                'source' => $sourceFilter,
                'severity' => $severityFilter,
                'search' => $search,
            ],
        ];
    }

    /**
     * Operatör veya yöneticinin zaman çizelgesine not eklemesini sağlar.
     */
    public static function addNote(array $actor, string $text, ?string $sourceRef = null): array
    {
        $text = trim($text);
        if ($text === '') {
            throw ApiError::validation('text', 'Not metni boş olamaz.');
        }
        if (mb_strlen($text) > 2000) {
            throw ApiError::validation('text', 'Not metni en fazla 2000 karakter olabilir.');
        }

        // Hassas bilgileri / parolaları maskele
        $cleanText = Worker::maskSecrets($text);
        $author = trim((string) ($actor['username'] ?? 'Operatör'));
        $userId = isset($actor['id']) ? (int) $actor['id'] : null;
        $now = time();

        $cleanRef = $sourceRef ? mb_substr(trim($sourceRef), 0, 128) : null;

        $id = Db::insert('timeline_notes', [
            'user_id' => $userId,
            'author' => $author,
            'text' => $cleanText,
            'source_ref' => $cleanRef,
            'created_at' => $now,
        ]);

        Audit::log('timeline.note_add', $actor, $cleanRef ?: (string) $id, [
            'preview' => mb_substr($cleanText, 0, 100),
        ]);

        return [
            'id' => $id,
            'author' => $author,
            'text' => $cleanText,
            'source_ref' => $cleanRef,
            'created_at' => $now,
        ];
    }

    /**
     * CSV hücresini Formül Enjeksiyonu (DDE / Excel saldırıları) ve özel karakterlere karşı korur.
     */
    public static function sanitizeCsvCell(mixed $val): string
    {
        $str = is_scalar($val) ? (string) $val : '';
        $str = Worker::maskSecrets($str);

        // Formula injection koruması (=, +, -, @, \t, \r ile başlayan hücrelerin başına tek tırnak koy)
        if ($str !== '' && preg_match('/^[=+\-@\t\r]/', $str)) {
            $str = "'" . $str;
        }

        // CSV standart kaçırma (çift tırnak ve virgül)
        if (str_contains($str, '"') || str_contains($str, ',') || str_contains($str, "\n") || str_contains($str, "\r")) {
            $str = '"' . str_replace('"', '""', $str) . '"';
        }

        return $str;
    }

    /**
     * Zaman çizelgesi verilerini CSV olarak dışa aktarır.
     */
    public static function exportCsv(array $filters = []): string
    {
        $filters['page'] = 1;
        $filters['limit'] = 2000; // İndirme için üst sınır
        $res = self::list($filters);
        $items = $res['items'] ?? [];

        $headers = ['Zaman (UTC)', 'Kaynak', 'Önem', 'Başlık', 'Mesaj', 'Kullanıcı/Aktör', 'İlişkili Referans'];
        $csv = "\xEF\xBB\xBF"; // UTF-8 BOM
        $csv .= implode(',', array_map([self::class, 'sanitizeCsvCell'], $headers)) . "\r\n";

        foreach ($items as $it) {
            $row = [
                $it['time_fmt'] ?? '',
                $it['source_title'] ?? $it['source'] ?? '',
                $it['severity'] ?? 'info',
                $it['title'] ?? '',
                $it['message'] ?? '',
                $it['actor']['username'] ?? '',
                $it['source_ref'] ?? '',
            ];
            $csv .= implode(',', array_map([self::class, 'sanitizeCsvCell'], $row)) . "\r\n";
        }

        return $csv;
    }
}
