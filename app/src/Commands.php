<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;
use M2\Http\Input;

/** Personal command library ("Komutlarım"). */
final class Commands
{
    private const MAX_PER_USER = 500;

    public static function list(int $userId): array
    {
        return array_map([self::class, 'view'], Db::all(
            'SELECT * FROM user_commands WHERE user_id = ? ORDER BY cat, title', [$userId]
        ));
    }

    private static function view(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'title' => $r['title'],
            'cmd' => $r['cmd'],
            'cat' => $r['cat'],
            'desc' => $r['descr'],
            'danger' => (bool) $r['danger'],
        ];
    }

    private static function validated(Input $in): array
    {
        $cmd = $in->text('cmd', 2000, 'Komut');
        if ($cmd === '') {
            throw ApiError::validation('cmd', 'Komut gerekli.');
        }
        return [
            'title' => $in->str('title', 1, 60, 'Başlık'),
            'cmd' => $cmd,
            'cat' => $in->str('cat', 0, 40, 'Kategori') ?: 'Genel',
            'descr' => $in->str('desc', 0, 140, 'Açıklama'),
            'danger' => $in->bool('danger') ? 1 : 0,
        ];
    }

    public static function save(int $userId, Input $in): array
    {
        $data = self::validated($in);
        $id = $in->has('id') ? $in->int('id', 1) : null;
        $now = time();
        if ($id !== null) {
            $n = Db::update('user_commands', $data + ['updated_at' => $now], 'id = ? AND user_id = ?', [$id, $userId]);
            if ($n === 0 && !Db::value('SELECT 1 FROM user_commands WHERE id = ? AND user_id = ?', [$id, $userId])) {
                throw ApiError::notFound('Komut bulunamadı.');
            }
        } else {
            if ((int) Db::value('SELECT COUNT(*) FROM user_commands WHERE user_id = ?', [$userId]) >= self::MAX_PER_USER) {
                throw ApiError::validation('title', 'En fazla ' . self::MAX_PER_USER . ' komut kaydedebilirsiniz.');
            }
            $id = Db::insert('user_commands', $data + ['user_id' => $userId, 'created_at' => $now, 'updated_at' => $now]);
        }
        return self::view(Db::one('SELECT * FROM user_commands WHERE id = ?', [$id]));
    }

    public static function delete(int $userId, int $id): void
    {
        if (Db::exec('DELETE FROM user_commands WHERE id = ? AND user_id = ?', [$id, $userId]) === 0) {
            throw ApiError::notFound('Komut bulunamadı.');
        }
    }

    /** Skips invalid entries and exact duplicates; returns how many were added. */
    public static function import(int $userId, mixed $list): int
    {
        if (!is_array($list) || count($list) > self::MAX_PER_USER) {
            throw ApiError::validation('commands', 'Geçersiz dosya içeriği.');
        }
        $existing = [];
        foreach (Db::all('SELECT title, cmd FROM user_commands WHERE user_id = ?', [$userId]) as $r) {
            $existing[$r['title'] . "\0" . $r['cmd']] = true;
        }
        $count = count($existing);
        $added = 0;
        Db::tx(function () use ($list, $userId, &$existing, &$added, $count) {
            foreach ($list as $item) {
                if (!is_array($item) || $count + $added >= self::MAX_PER_USER) {
                    continue;
                }
                try {
                    $data = self::validated(new Input($item));
                } catch (ApiError) {
                    continue;
                }
                $key = $data['title'] . "\0" . $data['cmd'];
                if (isset($existing[$key])) {
                    continue;
                }
                $existing[$key] = true;
                $now = time();
                Db::insert('user_commands', $data + ['user_id' => $userId, 'created_at' => $now, 'updated_at' => $now]);
                $added++;
            }
        });
        return $added;
    }
}
