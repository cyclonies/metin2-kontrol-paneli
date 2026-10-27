<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

/**
 * Writes the panel's built-in catalog as JSON files (e.g. for a self-hosted catalog feed).
 *
 *   php app/bin/export-catalog.php <target folder> [version]
 *
 * Existing files are overwritten; meta.json keeps its notes. Command line only.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/bootstrap.php';

$target = rtrim($argv[1] ?? '', '/\\');
if ($target === '' || !is_dir($target)) {
    fwrite(STDERR, "Kullanım: php app/bin/export-catalog.php <hedef klasör> [sürüm]\n");
    exit(1);
}
$version = $argv[2] ?? date('Y.m.d');
$e = M2\Catalog::export();

// the exported document must pass the panel's own validation without losing anything
[$checked, $skipped] = M2\Catalog::validate(['schema' => M2\Catalog::SCHEMA, 'version' => $version, 'name' => 'x'] + $e);
if ($skipped > 0) {
    fwrite(STDERR, "Uyarı: $skipped kayıt panel doğrulamasından geçmedi.\n");
}
$flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
$metaFile = $target . '/meta.json';
$old = is_file($metaFile) ? (json_decode((string) file_get_contents($metaFile), true) ?: []) : [];
$meta = [
    'schema' => M2\Catalog::SCHEMA,
    'name' => $old['name'] ?? 'Kontrol Merkezi kataloğu',
    'version' => $version,
    'updated' => date('c'),
    'notes' => $old['notes'] ?? 'Paket kataloğu, güvenlik araçları kütüphanesi ve derleme bağımlılık eşlemeleri.',
];
file_put_contents($target . '/packages.json', json_encode($e['packages'], $flags) . "\n");
file_put_contents($target . '/security.json', json_encode($e['security'], $flags) . "\n");
file_put_contents($target . '/build.json', json_encode($e['build'], $flags) . "\n");
file_put_contents($metaFile, json_encode($meta, $flags) . "\n");
printf("Yazıldı: %s (sürüm %s) — %d paket, %d aile, %d güvenlik aracı\n", $target, $version,
    array_sum(array_map(static fn($c) => count($c['items']), $e['packages']['categories'])), count($e['packages']['families']), count($e['security']['tools']));
