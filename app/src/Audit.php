<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use M2\Http\Request;
use Throwable;

final class Audit
{
    /** Never throws: an audit failure must not break the action itself. */
    public static function log(string $action, ?array $user = null, ?string $target = null, array $details = []): void
    {
        try {
            Db::insert('audit_log', [
                'user_id' => $user['id'] ?? null,
                'username' => $user['username'] ?? null,
                'ip' => Request::ip(),
                'action' => $action,
                'target' => $target !== null ? mb_substr($target, 0, 500) : null,
                'details' => $details ? json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                'created_at' => time(),
            ]);
            if (random_int(1, 500) === 1) {
                Db::exec('DELETE FROM audit_log WHERE created_at < ?', [time() - 180 * 86400]);
            }
        } catch (Throwable $e) {
            error_log('Audit write failed: ' . $e->getMessage());
        }
    }

    public static function count(?int $userId = null): int
    {
        $where = $userId !== null ? ' WHERE user_id = ?' : '';
        $params = $userId !== null ? [$userId] : [];
        return (int) Db::value('SELECT COUNT(*) FROM audit_log' . $where, $params);
    }

    public static function paginate(int $page = 1, int $perPage = 20, ?int $userId = null): array
    {
        $page = max(1, $page);
        $perPage = max(5, min(100, $perPage));
        $total = self::count($userId);
        $totalPages = max(1, (int) ceil($total / $perPage));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * $perPage;

        $where = [];
        $params = [];
        if ($userId !== null) {
            $where[] = 'a.user_id = ?';
            $params[] = $userId;
        }
        $sql = 'SELECT a.id, a.user_id, a.username, a.ip, a.action, a.target, a.details, a.created_at, u.display_name, u.avatar
                FROM audit_log a LEFT JOIN users u ON u.id = a.user_id'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . " ORDER BY a.id DESC LIMIT $perPage OFFSET $offset";

        $entries = array_map(static function (array $r): array {
            $r['details'] = $r['details'] ? json_decode($r['details'], true) : null;
            $r['avatar_url'] = Users::avatarUrl($r['user_id'] ? (int) $r['user_id'] : null, $r['avatar']);
            unset($r['avatar']);
            return $r;
        }, Db::all($sql, $params));

        return [
            'entries' => $entries,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => $totalPages,
        ];
    }

    public static function list(int $limit = 100, ?int $userId = null, int $beforeId = 0): array
    {
        $where = [];
        $params = [];
        if ($userId !== null) {
            $where[] = 'a.user_id = ?';
            $params[] = $userId;
        }
        if ($beforeId > 0) {
            $where[] = 'a.id < ?';
            $params[] = $beforeId;
        }
        $sql = 'SELECT a.id, a.user_id, a.username, a.ip, a.action, a.target, a.details, a.created_at, u.display_name, u.avatar
                FROM audit_log a LEFT JOIN users u ON u.id = a.user_id'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY a.id DESC LIMIT ' . max(1, min(500, $limit));
        return array_map(static function (array $r): array {
            $r['details'] = $r['details'] ? json_decode($r['details'], true) : null;
            $r['avatar_url'] = Users::avatarUrl($r['user_id'] ? (int) $r['user_id'] : null, $r['avatar']);
            unset($r['avatar']);
            return $r;
        }, Db::all($sql, $params));
    }
}
