<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

final class Integrity
{
    /**
     * Generates a manifest of project files with their SHA-256 hashes.
     *
     * @param string|null $baseDir Base directory to scan (defaults to project root)
     * @return array{version: string, generated_at: string, files: array<string, string>}
     */
    public static function generateManifest(?string $baseDir = null): array
    {
        $root = $baseDir ?? dirname(__DIR__, 2);
        $manifest = [
            'version' => Brand::VERSION,
            'generated_at' => date('c'),
            'files' => [],
        ];

        $excludePrefixes = [
            '.git',
            'tests',
            'storage/backups',
            'storage/sessions',
            'storage/logs',
            'storage/tmp',
            'node_modules',
            '.phpunit.cache',
        ];

        $excludeFiles = [
            'app/config.local.php',
            'app/manifest.json',
            '.env',
            'phpunit.xml',
            'checksums.sha256',
        ];

        $rdi = new \RecursiveDirectoryIterator($root, \RecursiveDirectoryIterator::SKIP_DOTS);
        $rii = new \RecursiveIteratorIterator($rdi, \RecursiveIteratorIterator::LEAVES_ONLY);

        foreach ($rii as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $realPath = str_replace('\\', '/', $file->getPathname());
            $relPath = ltrim(str_replace(str_replace('\\', '/', $root), '', $realPath), '/');

            $skip = false;
            foreach ($excludePrefixes as $prefix) {
                if (str_starts_with($relPath, $prefix . '/') || $relPath === $prefix) {
                    $skip = true;
                    break;
                }
            }
            if ($skip || in_array($relPath, $excludeFiles, true) || str_ends_with($relPath, '.key') || str_ends_with($relPath, '.lock') || str_ends_with($relPath, '.zip')) {
                continue;
            }

            $manifest['files'][$relPath] = hash_file('sha256', $file->getPathname());
        }

        ksort($manifest['files']);
        return $manifest;
    }
}
