<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

/**
 * Creates a complete backup of the panel: database, config.local.php, and app.key.
 *
 *   php app/bin/backup-panel.php [hedef_klasör]
 *
 * Permissions are set to 0600 so sensitive credentials remain protected.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/bootstrap.php';

use M2\Config;
use M2\Db;

$outDir = rtrim($argv[1] ?? Config::storage('backups'), '/\\');
if (!is_dir($outDir)) {
    if (!@mkdir($outDir, 0700, true) && !is_dir($outDir)) {
        fwrite(STDERR, "Hata: Hedef klasör oluşturulamadı: $outDir\n");
        exit(1);
    }
}
@chmod($outDir, 0700);

$dbConfig = Config::get('db');
if (!is_array($dbConfig) || empty($dbConfig['name'])) {
    fwrite(STDERR, "Hata: Panel veritabanı yapılandırması bulunamadı.\n");
    exit(1);
}

$date = date('Y-m-d_His');
$tmpSql = $outDir . "/panel_db_{$date}.sql";
$backupArchive = $outDir . "/panel_backup_{$date}.tar.gz";

$host = escapeshellarg((string) ($dbConfig['host'] ?? '127.0.0.1'));
$port = (int) ($dbConfig['port'] ?? 3306);
$name = escapeshellarg((string) $dbConfig['name']);
$user = escapeshellarg((string) ($dbConfig['user'] ?? 'root'));
$pass = (string) ($dbConfig['pass'] ?? '');

$cnf = "[client]\nuser=" . (string) ($dbConfig['user'] ?? 'root') . "\npassword=" . $pass . "\n";
$cnfFile = $outDir . "/.dump_" . bin2hex(random_bytes(8)) . ".cnf";
file_put_contents($cnfFile, $cnf, LOCK_EX);
@chmod($cnfFile, 0600);

try {
    $cmd = "mysqldump --defaults-extra-file=" . escapeshellarg($cnfFile) . " -h $host -P $port $name > " . escapeshellarg($tmpSql);
    exec($cmd, $out, $code);
    if ($code !== 0 || !is_file($tmpSql) || filesize($tmpSql) === 0) {
        fwrite(STDERR, "Hata: mysqldump çalıştırılamadı (çıkış kodu: $code). Alternatif PDO dökümü deneniyor...\n");
        // Fallback: Dump tables via PDO if mysqldump CLI is not in PATH
        $tables = Db::col("SHOW TABLES");
        $dumpHandle = fopen($tmpSql, 'w');
        fwrite($dumpHandle, "-- Kontrol Merkezi Panel DB Dökümü\n-- Tarih: " . date('Y-m-d H:i:s') . "\n\n");
        foreach ($tables as $t) {
            $create = Db::one("SHOW CREATE TABLE `$t`");
            fwrite($dumpHandle, "DROP TABLE IF EXISTS `$t`;\n" . ($create['Create Table'] ?? '') . ";\n\n");
            $rows = Db::all("SELECT * FROM `$t`");
            foreach ($rows as $row) {
                $cols = array_map(static fn($c) => '`' . $c . '`', array_keys($row));
                $vals = array_map(static fn($v) => $v === null ? 'NULL' : Db::pdo()->quote((string) $v), array_values($row));
                fwrite($dumpHandle, "INSERT INTO `$t` (" . implode(', ', $cols) . ") VALUES (" . implode(', ', $vals) . ");\n");
            }
            fwrite($dumpHandle, "\n");
        }
        fclose($dumpHandle);
    }

    $tar = new PharData(substr($backupArchive, 0, -3));
    $tar->addFile($tmpSql, 'database.sql');

    $configFile = dirname(__DIR__) . '/config.local.php';
    if (is_file($configFile)) {
        $tar->addFile($configFile, 'config.local.php');
    }

    $keyFile = Config::storage('app.key');
    if (is_file($keyFile)) {
        $tar->addFile($keyFile, 'app.key');
    }

    $tar->compress(Phar::GZ);
    unset($tar);
    @unlink(substr($backupArchive, 0, -3)); // remove uncompressed tar

    @chmod($backupArchive, 0600);
    $sizeFmt = round(filesize($backupArchive) / 1024, 1) . ' KB';
    echo "Panel yedeği başarıyla oluşturuldu:\n";
    echo "  Konum: {$backupArchive}\n";
    echo "  Boyut: {$sizeFmt}\n";
    echo "  İzinler: 0600 (yalnızca sahip okuyabilir)\n";
} finally {
    @unlink($cnfFile);
    @unlink($tmpSql);
}
