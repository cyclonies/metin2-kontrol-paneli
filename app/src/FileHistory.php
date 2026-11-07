<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;

/**
 * Sunucudaki yapılandırma dosyalarının sürüm geçmişi.
 *
 * Panelden bir dosya kaydedildiğinde (conf.txt, CONFIG, Makefile…) eski içeriği burada
 * saklanır. Denetim günlüğü "değiştirildi" diyor ama neyin neye döndüğünü söylemiyordu;
 * bir satırı yanlış değiştirdiğinde eski haline dönmenin bir yolu yoktu.
 *
 * Anlık görüntüler oyun sunucusunda değil panelin storage dizininde tutulur: oyun
 * klasörleri kirlenmez, dosya sunucuda silinse bile geçmiş durur.
 */
final class FileHistory
{
    private const DIR = 'filehist';

    /** Dosya başına tutulan azami sürüm sayısı. */
    public const KEEP_PER_FILE = 30;

    /** Bundan büyük dosyalar için anlık görüntü alınmaz (yapılandırma dosyaları küçüktür). */
    public const MAX_SNAPSHOT_BYTES = 1048576;

    /**
     * Dosyanın o anki içeriğini saklar. Değişiklik yazılmadan ÖNCE çağrılır.
     *
     * @param array<string,mixed> $actor
     */
    public static function snapshot(array $server, string $path, string $content, array $actor, string $event = 'write'): ?string
    {
        if (strlen($content) > self::MAX_SNAPSHOT_BYTES) {
            return null;
        }

        $dir = self::dirFor($server, $path);
        $hash = hash('sha256', $content);

        /*
         * Aynı içerik en son saklanansa yeniden saklanmaz. Karşılaştırma ayrı bir işaretçi
         * dosyasından yapılır: aynı saniye içinde birden fazla kayıt olduğunda sürümleri
         * zaman damgasına göre sıralamak hangisinin en yeni olduğunu güvenilir söylemiyor.
         */
        $pointer = $dir . '/latest.json';
        if (is_file($pointer)) {
            $last = json_decode((string) file_get_contents($pointer), true);
            if (is_array($last) && ($last['hash'] ?? '') === $hash) {
                return null;
            }
        }

        $id = date('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $blob = $dir . '/' . $id . '.gz';
        $gz = gzencode($content, 6);
        if ($gz === false || @file_put_contents($blob, $gz) === false) {
            return null;
        }

        $meta = [
            'id' => $id,
            'path' => $path,
            'server' => self::serverKey($server),
            'event' => $event,
            'hash' => $hash,
            'size' => strlen($content),
            'gz_size' => strlen($gz),
            'at' => time(),
            'at_ms' => (int) round(microtime(true) * 1000),
            'by' => (string) ($actor['username'] ?? 'sistem'),
        ];
        @file_put_contents($dir . '/' . $id . '.json', json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        @file_put_contents($pointer, json_encode(['id' => $id, 'hash' => $hash, 'at_ms' => $meta['at_ms']], JSON_UNESCAPED_SLASHES));

        self::prune($dir);

        return $id;
    }

    /**
     * Bir dosyanın sürümlerini yeniden eskiye doğru listeler.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function versions(array $server, string $path): array
    {
        $dir = self::dirFor($server, $path, false);
        if (!is_dir($dir)) {
            return [];
        }

        $out = [];
        foreach (glob($dir . '/*.json') ?: [] as $f) {
            if (basename($f) === 'latest.json') {
                continue;
            }
            $meta = json_decode((string) file_get_contents($f), true);
            if (!is_array($meta) || !isset($meta['id'])) {
                continue;
            }
            $meta['has_content'] = is_file($dir . '/' . $meta['id'] . '.gz');
            $out[] = $meta;
        }

        // Aynı saniye içindeki kayıtlar için milisaniye alanı belirleyici olur.
        usort($out, static fn($a, $b) => ($b['at_ms'] ?? (($b['at'] ?? 0) * 1000)) <=> ($a['at_ms'] ?? (($a['at'] ?? 0) * 1000)));

        return $out;
    }

    /**
     * Saklanan bir sürümün içeriğini döner.
     */
    public static function content(array $server, string $path, string $id): string
    {
        self::assertId($id);
        $file = self::dirFor($server, $path, false) . '/' . $id . '.gz';
        if (!is_file($file)) {
            throw ApiError::notFound('Bu sürüm artık saklanmıyor.');
        }
        $raw = @file_get_contents($file);
        $data = $raw === false ? false : @gzdecode($raw);
        if ($data === false) {
            throw new ApiError('Saklanan sürüm okunamadı.', 500, 'history_unreadable');
        }
        return $data;
    }

    /**
     * Bir dosyanın geçmişini tamamen siler (dosya sunucudan kaldırıldığında kullanılabilir).
     */
    public static function forget(array $server, string $path): void
    {
        $dir = self::dirFor($server, $path, false);
        if (!is_dir($dir)) {
            return;
        }
        foreach (glob($dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($dir);
    }

    /**
     * Sürüm kimliği yalnızca ürettiğimiz biçimde olabilir: yol gezinmesini engeller.
     */
    private static function assertId(string $id): void
    {
        if (!preg_match('/^\d{8}-\d{6}-[0-9a-f]{6}$/', $id)) {
            throw ApiError::validation('id', 'Geçersiz sürüm kimliği.');
        }
    }

    private static function serverKey(array $server): string
    {
        $id = (string) ($server['id'] ?? '');
        if ($id !== '') {
            return $id;
        }
        return (string) ($server['host'] ?? 'local') . ':' . (string) ($server['port'] ?? '22');
    }

    /**
     * Dosya yolu doğrudan klasör adı olarak kullanılamaz (uzunluk ve karakter sınırları),
     * bu yüzden sunucu + yol karmasından sabit uzunlukta bir ad üretilir.
     */
    private static function dirFor(array $server, string $path, bool $create = true): string
    {
        $key = hash('sha256', self::serverKey($server) . '|' . $path);
        $dir = Config::storage(self::DIR . '/' . substr($key, 0, 2) . '/' . substr($key, 2, 30));
        if ($create && !is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        return $dir;
    }

    /**
     * En yeni KEEP_PER_FILE sürümü tutar, eskilerini siler.
     */
    private static function prune(string $dir): void
    {
        $metas = array_values(array_filter(glob($dir . '/*.json') ?: [], static fn($f) => basename($f) !== 'latest.json'));
        if (count($metas) <= self::KEEP_PER_FILE) {
            return;
        }

        usort($metas, static fn($a, $b) => filemtime($b) <=> filemtime($a));
        foreach (array_slice($metas, self::KEEP_PER_FILE) as $old) {
            @unlink($old);
            @unlink(preg_replace('/\.json$/', '.gz', $old) ?? '');
        }
    }
}
