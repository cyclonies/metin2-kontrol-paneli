<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

/**
 * Arka plan çalışanı (Worker) CLI yürütme noktası.
 *
 * Kayıtlı ve zamanı gelmiş görevleri (scheduled_tasks) sırayla yürütür, tek bir turda tamamlanır.
 * Linux/FreeBSD cron, systemd timer, Docker worker veya Windows Görev Zamanlayıcı tarafından periyodik çağrılır.
 *
 * Kullanım:
 *   php app/bin/worker.php [--verbose|-v]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Bu komut dosyası yalnızca CLI (komut satırı) üzerinden çalıştırılabilir.\n");
}

require dirname(__DIR__) . '/bootstrap.php';

use M2\Worker;

$args = $argv ?? [];
$verbose = in_array('-v', $args, true) || in_array('--verbose', $args, true);

$result = Worker::runAll($verbose);

if ($verbose) {
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
}

if (!($result['ok'] ?? false)) {
    if (!$verbose) {
        fwrite(STDERR, "Worker hatası: " . ($result['error'] ?? 'Bilinmeyen hata') . "\n");
    }
    exit(1);
}

exit(0);
