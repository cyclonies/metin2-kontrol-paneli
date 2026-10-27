<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

/**
 * Dosya ve sürüm bütünlüğü kontrol mekanizması.
 * Release paketlerindeki app/manifest.json dosyasını temel alarak
 * çekirdek dosyaların hash doğrulamalarını yapar.
 */
final class Integrity
{
    private const MANIFEST_FILE = __DIR__ . '/../manifest.json';

    /**
     * Tüm çekirdek PHP dosyalarını tarayarak bir manifest haritası üretir.
     * CI/CD release adımı veya sürüm güncelleme motoru tarafından kullanılır.
     *
     * @return array{version: string, generated_at: int, files: array<string, string>}
     */
    public static function generateManifest(): array
    {
        $root = dirname(__DIR__, 2);
        $manifest = [
            'version' => Brand::VERSION,
            'generated_at' => time(),
            'files' => [],
        ];

        $dirs = [
            $root . '/app/src',
            $root . '/api',
            $root . '/auth',
        ];

        $singleFiles = [
            $root . '/app/bootstrap.php',
            $root . '/app/config.php',
            $root . '/index.php',
            $root . '/panel.php',
            $root . '/install.php',
        ];

        foreach ($dirs as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                    $manifest['files'][$rel] = hash_file('sha256', $file->getPathname());
                }
            }
        }

        foreach ($singleFiles as $filePath) {
            if (is_file($filePath)) {
                $rel = str_replace('\\', '/', substr($filePath, strlen($root) + 1));
                $manifest['files'][$rel] = hash_file('sha256', $filePath);
            }
        }

        ksort($manifest['files']);
        return $manifest;
    }

    /**
     * Mevcut çekirdek dosyaların manifest hash'leriyle uyuşup uyuşmadığını denetler.
     *
     * @return array{
     *     ok: bool,
     *     manifest_present: bool,
     *     version: string,
     *     checked_files: int,
     *     modified: string[],
     *     missing: string[],
     *     status: 'valid'|'tampered'|'no_manifest'
     * }
     */
    public static function check(): array
    {
        $root = dirname(__DIR__, 2);
        if (!is_file(self::MANIFEST_FILE)) {
            return [
                'ok' => true,
                'manifest_present' => false,
                'version' => Brand::VERSION,
                'checked_files' => 0,
                'modified' => [],
                'missing' => [],
                'status' => 'no_manifest',
            ];
        }

        $raw = file_get_contents(self::MANIFEST_FILE);
        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['files']) || !is_array($data['files'])) {
            return [
                'ok' => false,
                'manifest_present' => true,
                'version' => Brand::VERSION,
                'checked_files' => 0,
                'modified' => ['app/manifest.json (geçersiz biçim)'],
                'missing' => [],
                'status' => 'tampered',
            ];
        }

        $modified = [];
        $missing = [];
        $checked = 0;

        foreach ($data['files'] as $relPath => $expectedHash) {
            $checked++;
            // Normalize path to prevent path traversal
            $cleanRel = ltrim(str_replace(['\\', '..'], ['/', ''], (string) $relPath), '/');
            $fullPath = $root . '/' . $cleanRel;

            if (!is_file($fullPath)) {
                $missing[] = $cleanRel;
                continue;
            }

            $actualHash = hash_file('sha256', $fullPath);
            if (!hash_equals($expectedHash, $actualHash)) {
                $modified[] = $cleanRel;
            }
        }

        $isOk = empty($modified) && empty($missing);

        return [
            'ok' => $isOk,
            'manifest_present' => true,
            'version' => (string) ($data['version'] ?? Brand::VERSION),
            'checked_files' => $checked,
            'modified' => $modified,
            'missing' => $missing,
            'status' => $isOk ? 'valid' : 'tampered',
        ];
    }

    /**
     * Bootstrap aşamasında çağrılan koruma kontrolü.
     * Manifest mevcutsa ve ihlal tespit edilirse güvenlik günlüğüne kayıt düşer.
     */
    public static function guard(): void
    {
        // Yalnızca manifest dosyası mevcutsa kontrol et (geliştirme ortamında yük olmaması için)
        if (!is_file(self::MANIFEST_FILE)) {
            return;
        }

        $result = self::check();
        if (!$result['ok']) {
            $details = sprintf(
                'Dosya bütünlüğü ihlali! Değiştirilen: %s, Eksik: %s',
                implode(', ', $result['modified']),
                implode(', ', $result['missing'])
            );
            $logLine = sprintf("[%s] [INTEGRITY_TAMPER] %s\n", date('Y-m-d H:i:s'), $details);
            @file_put_contents(Config::storage('logs/security.log'), $logLine, FILE_APPEND | LOCK_EX);
            error_log('[INTEGRITY] ' . $details);
            if (Db::configured()) {
                try {
                    Audit::log('integrity.tamper', null, 'core_files', ['details' => $details]);
                } catch (\Throwable) {
                    // Sessizce geç
                }
            }
        }
    }
}
