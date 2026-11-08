<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 * OtoPack Dağıtım Merkezi (AutoPack Studio)
 */
declare(strict_types=1);

namespace M2;

use RuntimeException;
use Throwable;

final class AutoPack
{
    public const STAGING_DIR = 'patch/staging';
    public const PUBLIC_DIR = 'patch/public';
    public const HISTORY_DIR = 'patch/history';
    public const STATE_FILE = 'patch/state.json';
    public const JOB_FILE = 'patch/publish-job.json';

    /** ZIP açarken kabul edilen azami dosya sayısı ve toplam açılmış boyut (zip bomb koruması). */
    public const ZIP_MAX_ENTRIES = 200000;
    public const ZIP_MAX_TOTAL_BYTES = 21474836480; // 20 GB

    /** Onay bekleyen sürümü test etmek için kullanılan ayrı launcher yapılandırması. */
    public const TEST_CONFIG_FILE = 'metin2torrent.config.test.xml';

    /** Yarım kalmış sürüm klasörünü işaretleyen dosya adı. */
    public const INCOMPLETE_MARKER = '.publish-incomplete';

    /** Tek bir HTTP isteğinde harcanacak azami süre (saniye). */
    public const STEP_BUDGET = 20;

    /**
     * Dizinlerin varlığını doğrular ve oluşturur.
     */
    public static function initDirectories(): void
    {
        $dirs = [
            Config::storage(self::STAGING_DIR),
            self::publicDir(),
            Config::storage(self::HISTORY_DIR),
            self::publicDir() . '/images',
            self::publicDir() . '/css',
            self::publicDir() . '/patch',
            self::publicDir() . '/patch/images',
            self::publicDir() . '/patch/css',
        ];
        foreach ($dirs as $d) {
            if (!is_dir($d)) {
                @mkdir($d, 0755, true);
            }
        }
    }

    /**
     * LZO CLI binary yolunu döner (Windows: app/bin/mt2lz.exe).
     */
    public static function getBinPath(): string
    {
        $root = dirname(__DIR__, 2);
        if (DIRECTORY_SEPARATOR === '\\') {
            return $root . '/app/bin/mt2lz.exe';
        }

        $linuxBin = $root . '/app/bin/mt2lz';
        if (is_file($linuxBin)) {
            if (!is_executable($linuxBin)) {
                @chmod($linuxBin, 0755);
            }
            // Başka bir mimaride (ör. Linux x86-64) derlenmiş bir dosya burada duruyorsa
            // FreeBSD'de "Exec format error" verir. Bu yüzden gerçekten çalıştığı
            // doğrulanmadan kullanılmaz; çalışmıyorsa aşağıda yerel olarak derlenir.
            if (self::binIsRunnable($linuxBin)) {
                return $linuxBin;
            }
            @unlink($linuxBin);
        }

        /*
         * Hazır derlenmiş ikili: paylaşımlı barındırmada C derleyicisi bulunmaz, bu yüzden
         * yaygın platformlar için önceden derlenmiş sürümler depoda gelir. Yalnızca o makinede
         * gerçekten çalıştığı doğrulandıktan sonra kullanılır; çalışmıyorsa aşağıda kaynaktan
         * derlemeye düşülür.
         */
        $prebuilt = $root . '/app/bin/mt2lz.' . strtolower(PHP_OS_FAMILY === 'Darwin' ? 'darwin' : (string) php_uname('s'))
            . '-' . strtolower((string) php_uname('m'));
        if (is_file($prebuilt)) {
            @chmod($prebuilt, 0755);
            if (self::binIsRunnable($prebuilt)) {
                // Genel ada kopyalanır ki sonraki çağrılar doğrudan bulsun.
                if (@copy($prebuilt, $linuxBin)) {
                    @chmod($linuxBin, 0755);
                    if (self::binIsRunnable($linuxBin)) {
                        return $linuxBin;
                    }
                }
                return $prebuilt;
            }
        }

        // On Linux / FreeBSD: On-the-fly compilation if binary doesn't exist
        $srcC = $root . '/app/bin/mt2lz.c';
        $miniLzoC = $root . '/app/bin/minilzo.c';
        if (is_file($srcC) && is_file($miniLzoC)) {
            foreach (['gcc', 'clang', 'cc'] as $compiler) {
                $check = @shell_exec("which {$compiler} 2>/dev/null");
                if ($check && trim($check) !== '') {
                    $cmd = "{$compiler} -O2 " . escapeshellarg($srcC) . " " . escapeshellarg($miniLzoC) . " -o " . escapeshellarg($linuxBin) . " 2>&1";
                    @shell_exec($cmd);
                    if (is_file($linuxBin)) {
                        @chmod($linuxBin, 0755);
                        return $linuxBin;
                    }
                }
            }
        }

        return $linuxBin;
    }

    /**
     * Binary'nin bu makinede gerçekten çalışabildiğini doğrular.
     *
     * Argümansız çağrıda mt2lz kullanım metnini basar; yanlış mimaride derlenmiş bir
     * dosya ise kabuk tarafından çalıştırılamaz (126/127 veya boş çıktı).
     */
    private static function binIsRunnable(string $bin): bool
    {
        static $cache = [];
        if (array_key_exists($bin, $cache)) {
            return $cache[$bin];
        }

        /*
         * Program argümansız çağrıldığında kullanım metnini basar ve 1 ile çıkar; bu normaldir.
         * Çıkış kodunu şart koşmak çalışan bir ikiliyi reddedip her seferinde yeniden derlemeye
         * yol açıyordu. Ölçüt, programın gerçekten çalışıp kendi kullanım metnini basabilmesi:
         * yanlış mimaride bir dosya kabuk tarafından çalıştırılamaz ve hiç çıktı vermez.
         */
        $out = [];
        $code = 0;
        @exec(escapeshellarg($bin) . ' 2>&1', $out, $code);
        $text = implode("\n", $out);

        return $cache[$bin] = (stripos($text, 'mt2lz') !== false && stripos($text, 'compress') !== false);
    }

    /**
     * Tek bir dosyayı LZO1X formatında sıkıştırır ve 4-baytlık Metin2 başlığı ekler.
     *
     * @return array{ok: bool, crc32: string, real_size: int, lz_size: int}
     */
    public static function compressFile(string $inputPath, string $outputPath): array
    {
        if (!is_file($inputPath)) {
            throw new RuntimeException("Girdi dosyası bulunamadı: {$inputPath}");
        }

        $outDir = dirname($outputPath);
        if (!is_dir($outDir)) {
            @mkdir($outDir, 0755, true);
        }

        $bin = self::getBinPath();
        if (is_file($bin)) {
            if (DIRECTORY_SEPARATOR !== '\\' && !is_executable($bin)) {
                @chmod($bin, 0755);
            }
            $cmd = escapeshellarg($bin) . ' compress ' . escapeshellarg($inputPath) . ' ' . escapeshellarg($outputPath);
            $output = shell_exec($cmd);
            if ($output) {
                $res = json_decode(trim($output), true);
                if (is_array($res) && !empty($res['ok'])) {
                    return [
                        'ok' => true,
                        'crc32' => (string) $res['crc32'],
                        'real_size' => (int) $res['real_size'],
                        'lz_size' => (int) $res['lz_size'],
                    ];
                }
            }
        }

        // Fallback: Python veya saf kopyalama kontrolü
        throw new RuntimeException("LZO sıkıştırıcı çalıştırılamadı: {$bin}");
    }

    /**
     * Dosyanın CRC32 ve bayt boyutunu hesaplar.
     */
    public static function calcCrc32(string $filePath): array
    {
        if (!is_file($filePath)) {
            throw new RuntimeException("Dosya bulunamadı: {$filePath}");
        }
        $size = filesize($filePath);
        $crc = hash_file('crc32b', $filePath);
        return [
            'crc32' => strtolower((string) $crc),
            'size' => $size !== false ? (int) $size : 0,
        ];
    }

    /**
     * Gerçek uygulama storage dizini mi kullanılıyor (birim testlerde izole temp dizini kullanılır).
     */
    public static function isDefaultStorage(): bool
    {
        $cur = rtrim(str_replace('\\', '/', (string) Config::get('storage_path')), '/');
        $def = rtrim(str_replace('\\', '/', dirname(__DIR__, 2) . '/storage'), '/');
        return $cur === $def;
    }

    /**
     * PC üzerinde önceden taranmış Client dosya manifestosunu döner.
     *
     * @return array<string,mixed>
     */
    public static function getClientManifest(): array
    {
        if (!self::isDefaultStorage()) {
            return [];
        }
        $paths = [
            Config::storage('patch/client_manifest.json'),
            dirname(__DIR__, 2) . '/app/bin/client_manifest.json',
        ];
        foreach ($paths as $p) {
            if (is_file($p)) {
                $raw = (string) @file_get_contents($p);
                if (str_starts_with($raw, "\xEF\xBB\xBF")) {
                    $raw = substr($raw, 3);
                }
                $data = json_decode($raw, true);
                if (is_array($data) && !empty($data['files']) && is_array($data['files'])) {
                    return $data;
                }
            }
        }
        return [];
    }

    /**
     * Yüklenen veya arşivden çıkan bir dosya yolunu Metin2 Client yapısına göre normalize eder.
     * Örneğin doğrudan "root" veya "locale.epk" yüklendiyse "pack/root" / "pack/locale.epk" yapar.
     */
    public static function normalizeStagingRelPath(string $rel): string
    {
        $rel = ltrim(str_replace('\\', '/', trim($rel)), '/');
        // Sürüm öneki varsa (örn. 0.0.0.1/pack/root) kırp
        if (preg_match('#^[0-9]+(?:\.[0-9]+){1,3}/(.+)$#', $rel, $m)) {
            $rel = $m[1];
        }
        // Üst klasör adı "Client/" ise kırp
        if (stripos($rel, 'client/') === 0) {
            $rel = substr($rel, 7);
        }
        if (str_ends_with(strtolower($rel), '.lz')) {
            $rel = substr($rel, 0, -3);
        }
        if (!str_contains($rel, '/')) {
            $lower = strtolower($rel);
            if ($lower === 'mss32.dll') {
                return 'miles/mss32.dll';
            }
            $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
            $rootExts = ['exe', 'dll', 'bin', 'xml', 'cfg', 'ini', 'txt', 'py', 'html', 'htm', 'css', 'png', 'jpg', 'jpeg', 'ico', 'inf'];
            if ($ext === '' || in_array($ext, ['epk', 'eix', 'pck', 'idx'], true) || !in_array($ext, $rootExts, true)) {
                return 'pack/' . $rel;
            }
        }
        return $rel;
    }

    /**
     * Staging (hazırlık) klasöründeki dosyaları aktif crclist ile kıyaslayarak tarar.
     */
    public static function scanStaging(): array
    {
        self::initDirectories();
        $stagingDir = Config::storage(self::STAGING_DIR);
        $activeCrclist = self::getActiveCrclist();

        $files = [];
        $added = 0;
        $modified = 0;
        $unchanged = 0;
        $totalBytes = 0;

        if (is_dir($stagingDir)) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($stagingDir, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $item) {
                if (!$item->isFile()) {
                    continue;
                }
                $fullPath = $item->getPathname();
                $relPath = str_replace('\\', '/', substr($fullPath, strlen($stagingDir) + 1));
                
                // Sistem, yedek ve geçici dosyaları yoksay
                $lowerRel = strtolower($relPath);
                if (str_starts_with($relPath, '.') || str_ends_with($lowerRel, '.tmp') || str_contains($lowerRel, '.yedek') || str_contains($lowerRel, '.duzeltilmis')) {
                    continue;
                }

                $meta = self::calcCrc32($fullPath);
                $crc = $meta['crc32'];
                $size = $meta['size'];
                $totalBytes += $size;

                $status = 'new';
                if (isset($activeCrclist[$relPath])) {
                    if ($activeCrclist[$relPath]['crc32'] === $crc && $activeCrclist[$relPath]['size'] === $size) {
                        $status = 'unchanged';
                        $unchanged++;
                    } else {
                        $status = 'modified';
                        $modified++;
                    }
                } else {
                    $added++;
                }

                $files[$relPath] = [
                    'path' => $relPath,
                    'size' => $size,
                    'size_fmt' => self::formatBytes($size),
                    'crc32' => $crc,
                    'status' => $status,
                    'mtime' => $item->getMTime(),
                ];
            }
        }

        // Uzak sunucuda Staging dizininde henüz ham dosya yoksa, PC'den taranmış manifestoyu dahil et
        $manifest = self::getClientManifest();
        if (!empty($manifest['files']) && is_array($manifest['files'])) {
            foreach ($manifest['files'] as $mf) {
                $relPath = (string) ($mf['path'] ?? '');
                if ($relPath === '' || isset($files[$relPath])) {
                    continue;
                }
                $crc = strtolower((string) ($mf['crc32'] ?? ''));
                $size = (int) ($mf['size'] ?? 0);
                $mtime = (int) ($mf['mtime'] ?? time());
                $totalBytes += $size;

                $status = 'new';
                if (isset($activeCrclist[$relPath])) {
                    if ($activeCrclist[$relPath]['crc32'] === $crc && $activeCrclist[$relPath]['size'] === $size) {
                        $status = 'unchanged';
                        $unchanged++;
                    } else {
                        $status = 'modified';
                        $modified++;
                    }
                } else {
                    $added++;
                }

                $files[$relPath] = [
                    'path' => $relPath,
                    'size' => $size,
                    'size_fmt' => self::formatBytes($size),
                    'crc32' => $crc,
                    'status' => $status,
                    'mtime' => $mtime,
                ];
            }
        }

        // Silinen dosyalar
        $deleted = 0;
        foreach ($activeCrclist as $path => $oldItem) {
            if (!isset($files[$path])) {
                $deleted++;
                $files[$path] = [
                    'path' => $path,
                    'size' => $oldItem['size'],
                    'size_fmt' => self::formatBytes($oldItem['size']),
                    'crc32' => $oldItem['crc32'],
                    'status' => 'deleted',
                    'mtime' => 0,
                ];
            }
        }

        ksort($files);

        return [
            'files' => array_values($files),
            'summary' => [
                'total_files' => count($files) - $deleted,
                'added' => $added,
                'modified' => $modified,
                'unchanged' => $unchanged,
                'deleted' => $deleted,
                /*
                 * Staging'de olmayan her dosya "silinmiş" sayılır ve yeni crclist'e girmez;
                 * yani oyuncunun client'ından kalkar. Staging'e yalnızca değişen dosyaları
                 * koymak, geri kalan her şeyi silmek anlamına gelir. Bu yüzden ayrıca uyarılır.
                 */
                'partial_warning' => $deleted > 0 && $unchanged === 0 && $added + $modified < $deleted
                    ? "Staging'de yalnızca {$added} yeni / {$modified} değişmiş dosya var ama etkin sürümde "
                        . "{$deleted} dosya daha kayıtlı. Bu hâliyle yayınlarsanız o {$deleted} dosya "
                        . 'oyuncuların client\'ından silinir. Staging her zaman client\'ın TAMAMINI içermelidir.'
                    : '',
                'total_bytes' => $totalBytes,
                'total_size_fmt' => self::formatBytes($totalBytes),
                'has_changes' => ($added > 0 || $modified > 0 || $deleted > 0),
            ],
        ];
    }

    public static function getClientPath(): string
    {
        $state = self::getState();
        if (!empty($state['client_path'])) {
            return (string) $state['client_path'];
        }
        try {
            $saved = trim((string) Settings::get('autopack_client_path'));
            if ($saved !== '') {
                return $saved;
            }
        } catch (\Throwable) {}

        $winDefault = 'C:\\Users\\Ozan\\Desktop\\İşler\\Anka2_v5.0_Stable\\Client';
        if (DIRECTORY_SEPARATOR === '\\' && is_dir($winDefault)) {
            return $winDefault;
        }

        return $winDefault;
    }

    /**
     * Kullanıcının yüklediği .zip arşivini güvenli şekilde Staging klasörüne açar.
     */
    public static function extractZipToStaging(array $file): array
    {
        self::initDirectories();
        $tmp = (string) ($file['tmp_name'] ?? '');
        $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            throw new RuntimeException('Dosya boyutu sunucu tek-istek limitini aştı. Lütfen parçalı yükleyiciyi kullanın.');
        }
        if ($err !== UPLOAD_ERR_OK || $tmp === '' || (!is_uploaded_file($tmp) && !is_file($tmp))) {
            throw new RuntimeException("Dosya yüklenirken hata oluştu (Kod: {$err}).");
        }

        return self::extractZipFileToStaging($tmp);
    }

    /**
     * Diskteki bir .zip dosyasını Staging klasörüne açar.
     */
    public static function extractZipFileToStaging(string $tmp): array
    {
        self::initDirectories();
        $zip = new \ZipArchive();
        if ($zip->open($tmp) !== true) {
            throw new RuntimeException("Geçersiz veya bozuk ZIP arşivi. Lütfen .rar veya .7z yerine standart .zip seçin ya da doğrudan dosyaları yükleyin.");
        }

        $stagingDir = Config::storage(self::STAGING_DIR);
        $extracted = 0;
        $writtenTotal = 0;

        if ($zip->numFiles > self::ZIP_MAX_ENTRIES) {
            $zip->close();
            throw new RuntimeException('ZIP arşivi çok fazla dosya içeriyor (en fazla ' . self::ZIP_MAX_ENTRIES . ').');
        }

        $rawNames = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $n = str_replace('\\', '/', $zip->getNameIndex($i));
            if (!str_contains($n, '..') && !str_starts_with($n, '/') && !str_ends_with($n, '/')) {
                $rawNames[] = $n;
            }
        }

        $prefixToStrip = '';
        if (!empty($rawNames)) {
            $first = ltrim($rawNames[0], '/');
            $slashPos = strpos($first, '/');
            if ($slashPos !== false) {
                $candidate = substr($first, 0, $slashPos + 1);
                $reserved = ['pack/', 'lib/', 'miles/', 'd3d9/', 'mark/', 'upload/', 'screenshot/'];
                if (!in_array(strtolower($candidate), $reserved, true)) {
                    $allMatch = true;
                    foreach ($rawNames as $rn) {
                        if (!str_starts_with(ltrim($rn, '/'), $candidate)) {
                            $allMatch = false;
                            break;
                        }
                    }
                    if ($allMatch) {
                        $prefixToStrip = $candidate;
                    }
                }
            }
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $origName = $zip->getNameIndex($i);
            $name = str_replace('\\', '/', $origName);
            if (str_contains($name, '..') || str_starts_with($name, '/')) {
                continue;
            }
            if ($prefixToStrip !== '' && str_starts_with($name, $prefixToStrip)) {
                $name = substr($name, strlen($prefixToStrip));
            }
            if ($name === '' || str_ends_with($name, '/')) {
                continue;
            }
            $lowerName = strtolower($name);
            if (str_contains($lowerName, '.yedek') || str_contains($lowerName, '.duzeltilmis') || str_ends_with($lowerName, '.tmp') || str_ends_with($lowerName, '.log')) {
                continue;
            }

            $name = self::normalizeStagingRelPath($name);
            $stat = $zip->statIndex($i);
            $entrySize = is_array($stat) ? (int) ($stat['size'] ?? 0) : 0;
            $writtenTotal += $entrySize;
            if ($writtenTotal > self::ZIP_MAX_TOTAL_BYTES) {
                $zip->close();
                throw new RuntimeException(
                    'ZIP içeriği izin verilen toplam boyutu aşıyor (' . self::formatBytes(self::ZIP_MAX_TOTAL_BYTES) . ').'
                );
            }

            $stream = $zip->getStream($origName);
            if ($stream) {
                $targetFile = $stagingDir . '/' . $name;
                @mkdir(dirname($targetFile), 0755, true);
                $out = @fopen($targetFile, 'wb');
                if ($out === false) {
                    fclose($stream);
                    throw new RuntimeException("Dosya yazılamadı: {$name}");
                }
                $copied = stream_copy_to_stream($stream, $out);
                fclose($stream);
                fclose($out);
                if ($copied === false) {
                    throw new RuntimeException("Dosya diske yazılamadı: {$name}");
                }
                $extracted++;
            }
        }
        $zip->close();

        return [
            'ok' => true,
            'extracted_count' => $extracted,
            'message' => "ZIP arşivi başarıyla Staging dizinine açıldı ({$extracted} dosya).",
        ];
    }

    /**
     * Büyük ZIP veya Client/Pack dosyalarını 1.5 MB parçalar (chunk) halinde alır.
     * Böylece PHP upload_max_filesize / post_max_size veya Cloudflare 100 MB sınırına takılmaz.
     */
    public static function uploadChunk(int $userId, string $uploadId, string $relName, int $index, int $total, array $file): array
    {
        self::initDirectories();
        if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $uploadId)) {
            throw new RuntimeException('Geçersiz yükleme kimliği.');
        }
        if ($index < 0 || $total < 1 || $index >= $total || $total > 200000) {
            throw new RuntimeException('Geçersiz parça numarası.');
        }
        $tmpUpload = (string) ($file['tmp_name'] ?? '');
        $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err !== UPLOAD_ERR_OK || $tmpUpload === '' || (!is_uploaded_file($tmpUpload) && !is_file($tmpUpload))) {
            throw new RuntimeException("Dosya parçası alınamadı (Kod: {$err}).");
        }

        $partPath = Config::storage("tmp/ap_up_{$userId}_{$uploadId}.part");
        @mkdir(dirname($partPath), 0755, true);

        if ($index === 0 && is_file($partPath)) {
            @unlink($partPath);
        }

        $in = @fopen($tmpUpload, 'rb');
        $out = @fopen($partPath, 'ab');
        if ($in === false || $out === false) {
            if ($in) fclose($in);
            if ($out) fclose($out);
            throw new RuntimeException('Geçici dosya diske yazılamadı.');
        }
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);

        if ($index < $total - 1) {
            return [
                'ok' => true,
                'done' => false,
                'received' => $index + 1,
                'total' => $total,
            ];
        }

        // Son parça tamamlandı: ZIP ise aç, tekil client/pack dosyası ise doğrudan Staging'e yerleştir
        $cleanName = str_replace('\\', '/', trim($relName));
        if (str_contains($cleanName, '..')) {
            @unlink($partPath);
            throw new RuntimeException('Geçersiz dosya yolu.');
        }

        if (str_ends_with(strtolower($cleanName), '.zip')) {
            try {
                $res = self::extractZipFileToStaging($partPath);
                @unlink($partPath);
                return $res + ['done' => true];
            } catch (\Throwable $e) {
                @unlink($partPath);
                throw $e;
            }
        }

        $normRel = self::normalizeStagingRelPath($cleanName);
        $targetFile = Config::storage(self::STAGING_DIR) . '/' . $normRel;
        @mkdir(dirname($targetFile), 0755, true);
        if (!@rename($partPath, $targetFile)) {
            @copy($partPath, $targetFile);
            @unlink($partPath);
        }

        return [
            'ok' => true,
            'done' => true,
            'extracted_count' => 1,
            'path' => $normRel,
            'message' => "Dosya Staging dizinine eklendi: {$normRel}",
        ];
    }

    /**
     * Geliştirme Client klasöründen değişen/güncellenen dosyaları staging'e çeker.
     * Uzak sunucuda çalışırken yerel Windows dizini yoksa, taranmış PC manifestosunu ve sunucudaki mevcut dosyaları senkronize eder.
     */
    public static function syncFromClient(?string $clientPath = null): array
    {
        self::initDirectories();
        $targetDir = trim($clientPath ?? '');
        if ($targetDir === '') {
            $targetDir = self::getClientPath();
        }
        if ($targetDir === '' || !is_dir($targetDir)) {
            $manifest = self::getClientManifest();
            if (!empty($manifest['files']) && is_array($manifest['files'])) {
                self::bootstrapFromManifest($manifest);
                $count = count($manifest['files']);
                $fmt = self::formatBytes((int) ($manifest['total_real_bytes'] ?? 0));
                return [
                    'ok' => true,
                    'client_path' => (string) ($manifest['client_path'] ?? $targetDir),
                    'synced_count' => $count,
                    'synced_files' => array_map(static fn($f) => (string) ($f['path'] ?? ''), $manifest['files']),
                    'message' => "PC Client tarama verisi ({$count} dosya, {$fmt}) başarıyla senkronize edildi ve crclist güncellendi.",
                ];
            }
            $msg = $targetDir !== ''
                ? "Belirtilen Metin2 Client klasörü bulunamadı: '{$targetDir}'."
                : "Metin2 Client yolu henüz ayarlanmamış.";
            throw new RuntimeException("{$msg} Uzak sunucu (Linux) ortamında yerel Windows bilgisayarındaki dizinlere doğrudan erişilemez. Lütfen güncellenen dosyalarınızı 'Zip Yükle' butonuyla yükleyin.");
        }

        $stagingDir = Config::storage(self::STAGING_DIR);
        $copied = [];
        $ignoredPatterns = [
            'temp', 'screenshot', 'syserr.txt', 'syslog.txt',
            '.log', '.tmp', '.dmp', 'desktop.ini', 'thumbs.db',
            '.yedek', '.duzeltilmis', '.bak', 'bgm/', 'upload/', 'userdata/', 'mark/',
        ];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($targetDir, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $item) {
            if (!$item->isFile()) {
                continue;
            }
            $fullPath = $item->getPathname();
            $rel = str_replace('\\', '/', substr($fullPath, strlen($targetDir) + 1));

            // İhmal filtreleri
            $lower = strtolower($rel);
            $skip = false;
            foreach ($ignoredPatterns as $ign) {
                if (str_contains($lower, $ign)) {
                    $skip = true;
                    break;
                }
            }
            if ($skip) {
                continue;
            }

            // Yalnızca pack ve ana istemci dosyaları
            if (!str_starts_with($rel, 'pack/') && !in_array($lower, ['metin2.bin', 'metin2client.bin', 'config.exe', 'mss32.dll', 'miles/mss32.dll', 'devil.dll', 'granny2.dll'], true)) {
                if (!str_ends_with($lower, '.dll') && !str_ends_with($lower, '.exe') && !str_ends_with($lower, '.bin')) {
                    continue;
                }
            }

            $dest = $stagingDir . '/' . $rel;
            $destDir = dirname($dest);
            if (!is_dir($destDir)) {
                @mkdir($destDir, 0755, true);
            }

            // Dosya boyut veya mtime farklıysa kopyala
            if (!is_file($dest) || filesize($dest) !== $item->getSize() || filemtime($dest) < $item->getMTime()) {
                copy($fullPath, $dest);
                $copied[] = $rel;
            }
        }

        $state = self::getState();
        $state['client_path'] = $targetDir;
        self::saveState($state);
        try {
            Settings::set('autopack_client_path', $targetDir);
        } catch (\Throwable) {}

        return [
            'ok' => true,
            'client_path' => $targetDir,
            'synced_count' => count($copied),
            'synced_files' => $copied,
            'message' => count($copied) > 0
                ? count($copied) . ' dosya Client klasöründen Staging dizinine senkronize edildi.'
                : 'Tüm Client dosyaları zaten güncel (Staging ile birebir eşleşiyor).',
        ];
    }

    /**
     * PC'den taranmış manifestoyu kullanarak aktif sürüm crclist ve state kaydını hazırlar.
     *
     * @param array<string,mixed> $manifest
     */
    public static function bootstrapFromManifest(array $manifest): void
    {
        if (empty($manifest['files']) || !is_array($manifest['files'])) {
            return;
        }
        $state = self::getState();
        $ver = !empty($state['active_version']) ? (string) $state['active_version'] : '0.0.0.1';
        $publicDir = self::publicDir();
        $verDir = $publicDir . '/' . $ver;
        if (!is_dir($verDir)) {
            @mkdir($verDir, 0755, true);
        }

        $lines = [];
        $totalReal = 0;
        $totalLz = 0;
        foreach ($manifest['files'] as $mf) {
            $path = (string) ($mf['path'] ?? '');
            $crc = strtolower((string) ($mf['crc32'] ?? ''));
            $size = (int) ($mf['size'] ?? 0);
            $lzSize = (int) ($mf['lz_size'] ?? $size);
            if ($path === '' || $crc === '') {
                continue;
            }
            $lines[] = sprintf('%s %u 0 0 %s', $crc, $size, $path);
            $totalReal += $size;
            $totalLz += $lzSize;
        }

        if ($lines !== []) {
            @file_put_contents($verDir . '/crclist', implode("\r\n", $lines) . "\r\n");
            $defaultVerDir = Config::storage(self::PUBLIC_DIR . '/' . $ver);
            if ($defaultVerDir !== $verDir) {
                @mkdir($defaultVerDir, 0755, true);
                @file_put_contents($defaultVerDir . '/crclist', implode("\r\n", $lines) . "\r\n");
            }
        }

        $baseUrl = self::getBaseUrl();
        self::writeConfigXml($publicDir, $baseUrl, $ver);

        $now = (int) ($manifest['scanned_at'] ?? time());
        $snapshot = [
            'version' => $ver,
            'prev_version' => '0.0.0.0',
            'published_at' => $now,
            'published_date' => date('d/m/Y H:i:s', $now),
            'actor' => 'sistem',
            'changelog' => 'PC Client tam paket taraması (' . count($lines) . ' dosya)',
            'total_files' => count($lines),
            'compressed_count' => count($lines),
            'reused_count' => 0,
            'total_real_bytes' => $totalReal,
            'total_lz_bytes' => $totalLz,
            'config_url' => $baseUrl . 'metin2torrent.config.xml',
            'live' => true,
        ];

        $historyDir = Config::storage(self::HISTORY_DIR);
        @mkdir($historyDir, 0755, true);
        if (!is_file($historyDir . '/' . $ver . '.json')) {
            @file_put_contents($historyDir . '/' . $ver . '.json', json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }

        $state['active_version'] = $ver;
        $state['last_published_at'] = $state['last_published_at'] ?: $now;
        $state['client_path'] = (string) ($manifest['client_path'] ?? self::getClientPath());
        if (empty($state['history'])) {
            $state['history'] = [$snapshot];
        }
        self::saveState($state);
    }

    /**
     * Sürüm numarasını doğrular ve normalize eder.
     */
    private static function assertVersion(string $version): string
    {
        $version = trim($version);
        if ($version === '' || !preg_match('/^[0-9]+(\.[0-9]+){1,3}$/', $version)) {
            throw new RuntimeException("Geçersiz sürüm numarası: '{$version}'. Örnek: 0.0.0.2");
        }
        return $version;
    }

    /**
     * Yayın öncesi ortam denetimi.
     *
     * Client paketleri (root.epk gibi) tek başına yüz megabaytları aşar, toplam 2-3 GB olur.
     * Bu yüzden iş başlamadan önce 32-bit sınırı ve boş disk alanı denetlenir; yarı yazılmış
     * bir .lz üretip oyuncuya bozuk paket göndermek yerine baştan anlaşılır bir hata verilir.
     *
     * @param array<int,array<string,mixed>> $files scanStaging() çıktısındaki dosyalar
     */
    private static function preflight(array $files, string $verDir): void
    {
        $is32bit = PHP_INT_SIZE < 8;
        $needBytes = 0;

        foreach ($files as $f) {
            if (($f['status'] ?? '') === 'deleted') {
                continue;
            }
            $size = (int) ($f['size'] ?? 0);
            if ($is32bit && $size >= 2147483647) {
                throw new RuntimeException(
                    'Bu dosya 32-bit PHP ile paketlenemez (2 GB sınırı): ' . ($f['path'] ?? '?')
                    . '. Paketlemeyi 64-bit PHP kurulu bir makinede yapın.'
                );
            }
            // .lz çıktısı en kötü durumda kaynaktan bir miktar büyük olabilir (LZO worst case).
            $needBytes += $size + intdiv($size, 16) + 64 + 3;
        }

        $freeBase = is_dir($verDir) ? $verDir : dirname($verDir);
        $free = @disk_free_space($freeBase);
        if ($free !== false && $needBytes > 0 && $free < $needBytes) {
            throw new RuntimeException(sprintf(
                'Yetersiz disk alanı: yayın için yaklaşık %s gerekiyor, kullanılabilir alan %s. '
                . 'Eski sürüm klasörlerini silip yeniden deneyin.',
                self::formatBytes($needBytes),
                self::formatBytes((int) $free)
            ));
        }
    }

    /**
     * Yayın işini başlatır: dosya listesi hesaplanır ve iş dosyasına yazılır.
     *
     * İşin kendisi publishStep() ile parça parça yürütülür; böylece 2-3 GB'lık bir client
     * paketi tek bir HTTP isteğini zaman aşımına düşürmez ve panel gerçek yüzde gösterebilir.
     */
    public static function publishStart(string $targetVersion, string $changelog = '', array $actor = []): array
    {
        self::initDirectories();
        $targetVersion = self::assertVersion($targetVersion);

        $stagingDir = Config::storage(self::STAGING_DIR);
        if (!is_dir($stagingDir)) {
            throw new RuntimeException('Yayınlanacak dosya bulunamadı. Staging klasörü boş.');
        }

        $publicDir = self::publicDir();
        $verDir = $publicDir . '/' . $targetVersion;
        if (!is_dir($verDir)) {
            @mkdir($verDir, 0755, true);
        }

        $existing = self::getJob();
        if ($existing !== null && (string) $existing['version'] === $targetVersion && empty($existing['finished'])) {
            // Yarıda kalmış aynı sürüm: baştan başlatmak yerine kaldığı yerden devam edilir.
            return self::jobProgress($existing, false) + ['resumed' => true];
        }

        $scan = self::scanStaging();
        $queue = [];
        $totalRealBytes = 0;
        foreach ($scan['files'] as $f) {
            if (($f['status'] ?? '') === 'deleted') {
                continue; // Silinen dosya yeni crclist'e girmez
            }
            $queue[] = [
                'path' => (string) $f['path'],
                'crc32' => (string) $f['crc32'],
                'size' => (int) $f['size'],
                'status' => (string) $f['status'],
            ];
            $totalRealBytes += (int) $f['size'];
        }

        if ($queue === []) {
            throw new RuntimeException('Staging klasöründe paketlenecek dosya yok.');
        }

        self::preflight($queue, $verDir);

        $state = self::getState();
        $job = [
            'version' => $targetVersion,
            'changelog' => $changelog,
            'actor' => $actor,
            'prev_version' => (string) ($state['active_version'] ?? '0.0.0.0'),
            'started_at' => time(),
            'queue' => $queue,
            'cursor' => 0,
            'lines' => [],
            'compressed' => 0,
            'reused' => 0,
            'lz_bytes' => 0,
            'real_bytes' => 0,
            'done_bytes' => 0,
            'total_bytes' => $totalRealBytes,
            'total_files' => count($queue),
            'current' => '',
            'finished' => false,
        ];

        // Yarım kalmış sürüm işaretlenir: activate() bu işareti görürse canlıya almayı reddeder.
        @file_put_contents($verDir . '/' . self::INCOMPLETE_MARKER, (string) time());
        self::saveJob($job);

        return [
            'ok' => true,
            'version' => $targetVersion,
            'total_files' => count($queue),
            'total_bytes' => $totalRealBytes,
            'total_size_fmt' => self::formatBytes($totalRealBytes),
            'percent' => 0,
            'finished' => false,
        ];
    }

    /**
     * Yayın işinin bir parçasını yürütür ve ilerlemeyi döner.
     *
     * Verilen süre bütçesi dolunca durur; arayüz bitene kadar yeniden çağırır. Böylece web
     * sunucusunun istek zaman aşımı ne olursa olsun iş kaldığı yerden devam eder.
     */
    public static function publishStep(?int $budgetSeconds = null): array
    {
        $job = self::getJob();
        if ($job === null) {
            throw new RuntimeException('Devam eden bir yayın işi yok. Önce yayını başlatın.');
        }

        if (!empty($job['finished'])) {
            return self::jobProgress($job, true);
        }

        // 0 bütçe "her çağrıda bir dosya" anlamına gelir; testler ve çok yavaş diskler için.
        $budget = max(0, $budgetSeconds ?? self::STEP_BUDGET);
        $deadline = microtime(true) + $budget;

        $stagingDir = Config::storage(self::STAGING_DIR);
        $publicDir = self::publicDir();
        $targetVersion = (string) $job['version'];
        $verDir = $publicDir . '/' . $targetVersion;
        $prevVerDir = $publicDir . '/' . (string) $job['prev_version'];

        @ignore_user_abort(true);

        $total = count($job['queue']);
        while ($job['cursor'] < $total) {
            $f = $job['queue'][$job['cursor']];
            $rel = (string) $f['path'];
            $job['current'] = $rel;

            // Tek bir dosya dakikalar sürebilir; her dosyada süre sınırı sıfırlanır.
            @set_time_limit(0);

            $srcFile = $stagingDir . '/' . $rel;
            $dstLz = $verDir . '/' . $rel . '.lz';
            $dstLzDir = dirname($dstLz);
            if (!is_dir($dstLzDir)) {
                @mkdir($dstLzDir, 0755, true);
            }

            $size = (int) $f['size'];
            $prevLz = $prevVerDir . '/' . $rel . '.lz';
            $rootLz = dirname(__DIR__, 2) . '/' . $targetVersion . '/' . $rel . '.lz';

            if ($f['status'] === 'unchanged' && is_file($prevLz)) {
                if (!is_file($dstLz)) {
                    if (!@link($prevLz, $dstLz) && !@copy($prevLz, $dstLz)) {
                        throw new RuntimeException("Önceki sürümden devralınamadı: {$rel}");
                    }
                }
                $lzSize = filesize($dstLz);
                $job['lz_bytes'] += ($lzSize !== false ? (int) $lzSize : 0);
                $job['reused']++;
            } elseif (self::lzAlreadyValid($dstLz, $size)) {
                $job['lz_bytes'] += (int) filesize($dstLz);
                $job['compressed']++;
            } elseif (is_file($srcFile)) {
                $comp = self::compressFile($srcFile, $dstLz);
                self::assertLzIntact($dstLz, $size, (int) $comp['lz_size'], $rel);
                $job['lz_bytes'] += (int) $comp['lz_size'];
                $job['compressed']++;
            } elseif (is_file($rootLz)) {
                if (!is_file($dstLz)) {
                    @link($rootLz, $dstLz) || @copy($rootLz, $dstLz);
                }
                $lzSize = @filesize($dstLz) ?: @filesize($rootLz);
                $job['lz_bytes'] += ($lzSize !== false ? (int) $lzSize : $size);
                $job['reused']++;
            } else {
                // PC'den taranmış manifesto kaydı (ham dosya uzak sunucuda değilse yalnızca crclist'e eklenir)
                $job['lz_bytes'] += $size;
                $job['reused']++;
            }

            // crclist satır formatı: <crc32> <real_size> 0 0 <rel_path>
            $job['lines'][] = sprintf('%s %u 0 0 %s', $f['crc32'], $size, $rel);
            $job['real_bytes'] += $size;
            $job['done_bytes'] += $size;
            $job['cursor']++;

            if (microtime(true) >= $deadline) {
                break;
            }
        }

        if ($job['cursor'] >= $total) {
            $job['finished'] = true;
            self::saveJob($job);
            return self::finalizePublish($job);
        }

        self::saveJob($job);
        return self::jobProgress($job, false);
    }

    /**
     * Daha önce üretilmiş bir .lz dosyasının bu kaynak için kullanılabilir olup olmadığını söyler.
     */
    private static function lzAlreadyValid(string $lzPath, int $expectedRealSize): bool
    {
        if (!is_file($lzPath)) {
            return false;
        }
        try {
            self::assertLzIntact($lzPath, $expectedRealSize, (int) filesize($lzPath), basename($lzPath));
            return true;
        } catch (\Throwable) {
            @unlink($lzPath);
            return false;
        }
    }

    /**
     * Üretilen .lz dosyasının bozulmadığını ucuz yolla doğrular.
     *
     * Metin2 .lz başlığındaki ilk 4 bayt, sıkıştırılmamış boyutu little-endian olarak tutar.
     * Diski dolduran ya da yarıda kesilen bir yazma işlemi burada yakalanır.
     */
    private static function assertLzIntact(string $lzPath, int $expectedRealSize, int $expectedLzSize, string $rel): void
    {
        $onDisk = @filesize($lzPath);
        if ($onDisk === false || (int) $onDisk !== $expectedLzSize) {
            throw new RuntimeException(
                "Sıkıştırılmış dosya diske tam yazılamadı: {$rel} (disk alanı dolmuş olabilir)"
            );
        }

        $fh = @fopen($lzPath, 'rb');
        if ($fh === false) {
            throw new RuntimeException("Sıkıştırılmış dosya okunamadı: {$rel}");
        }
        $header = (string) fread($fh, 4);
        fclose($fh);

        if (strlen($header) !== 4) {
            throw new RuntimeException("Sıkıştırılmış dosya başlığı eksik: {$rel}");
        }
        $unpacked = unpack('Vsize', $header);
        if (!is_array($unpacked) || (int) $unpacked['size'] !== $expectedRealSize) {
            throw new RuntimeException(
                "Sıkıştırılmış dosya başlığı kaynak boyutuyla uyuşmuyor: {$rel}"
            );
        }
    }

    /**
     * İş bittiğinde crclist, sürüm geçmişi ve durumu yazar.
     */
    private static function finalizePublish(array $job): array
    {
        $targetVersion = (string) $job['version'];
        $publicDir = self::publicDir();
        $verDir = $publicDir . '/' . $targetVersion;
        $historyDir = Config::storage(self::HISTORY_DIR);
        $changelog = (string) $job['changelog'];
        $actor = is_array($job['actor'] ?? null) ? $job['actor'] : [];
        $prevVersion = (string) $job['prev_version'];
        $crclistLines = $job['lines'];
        $compressedCount = (int) $job['compressed'];
        $reusedCount = (int) $job['reused'];
        $totalLzBytes = (int) $job['lz_bytes'];
        $totalRealBytes = (int) $job['real_bytes'];
        $state = self::getState();

        // 1. crclist dosyasını yaz
        $crclistContent = implode("\r\n", $crclistLines) . "\r\n";
        file_put_contents($verDir . '/crclist', $crclistContent);

        /*
         * 2. metin2torrent.config.xml'e BİLEREK DOKUNULMAZ.
         *
         * Oyuncuların hangi sürümü göreceğini bu dosyadaki crcversion belirler. Paketleme ile
         * canlıya alma ayrıldığı için yeni sürüm burada yalnızca hazırlanır ve "onay bekliyor"
         * durumunda kalır; dosyalar sunucuda durur ama hiçbir oyuncu onları görmez. Canlıya
         * almak için activate() çağrılır. Hatalı bir paket çıktığında tek yapılacak, eski
         * sürümü yeniden activate etmektir.
         */
        $baseUrl = self::getBaseUrl();

        // 3. Durumu ve sürüm geçmişini kaydet
        $snapshot = [
            'version' => $targetVersion,
            'prev_version' => $prevVersion,
            'published_at' => time(),
            'published_date' => date('d/m/Y H:i:s'),
            'actor' => $actor['username'] ?? 'sistem',
            'changelog' => $changelog,
            'total_files' => count($crclistLines),
            'compressed_count' => $compressedCount,
            'reused_count' => $reusedCount,
            'total_real_bytes' => $totalRealBytes,
            'total_lz_bytes' => $totalLzBytes,
            'config_url' => $baseUrl . 'metin2torrent.config.xml',
            'live' => false,
        ];

        file_put_contents($historyDir . '/' . $targetVersion . '.json', json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        // Sürüm artık eksiksiz: yarım kalma işareti kaldırılır ve iş dosyası temizlenir.
        @unlink($verDir . '/' . self::INCOMPLETE_MARKER);
        self::clearJob();

        // Onay bekleyen sürüm hemen test edilebilir olsun: ayrı test yapılandırması yazılır.
        $testCfg = null;
        try {
            $testCfg = self::writeTestConfig($targetVersion);
        } catch (\Throwable) {
            // Test yapılandırması yazılamazsa yayın yine geçerlidir.
        }

        $state['pending_version'] = $targetVersion;
        $state['last_published_at'] = time();
        $state['history'] = array_slice(array_merge([$snapshot], $state['history'] ?? []), 0, 50);
        self::saveState($state);

        try {
            Audit::log('autopack_published', $actor, "v{$targetVersion}", [
                'files' => count($crclistLines),
                'compressed' => $compressedCount,
                'changelog' => $changelog,
            ]);
        } catch (\Throwable) {}

        return [
            'ok' => true,
            'version' => $targetVersion,
            'pending' => true,
            'active_version' => (string) ($state['active_version'] ?? ''),
            'total_files' => count($crclistLines),
            'compressed' => $compressedCount,
            'reused' => $reusedCount,
            'real_size_fmt' => self::formatBytes($totalRealBytes),
            'lz_size_fmt' => self::formatBytes($totalLzBytes),
            'finished' => true,
            'running' => false,
            'percent' => 100,
            'test_url' => $testCfg['url'] ?? '',
            'done_files' => count($crclistLines),
            'done_bytes' => $totalRealBytes,
            'total_bytes' => $totalRealBytes,
            'done_size_fmt' => self::formatBytes($totalRealBytes),
            'total_size_fmt' => self::formatBytes($totalRealBytes),
            'current' => '',
            'message' => "AutoPack v{$targetVersion} paketlendi ve ONAY BEKLİYOR. Oyuncular henüz göremez; "
                . 'kontrol ettikten sonra "Canlıya Al" ile yayına alın.',
        ];
    }

    /**
     * Staging'deki dosyaları paketler (tek çağrıda, baştan sona).
     *
     * CLI ve testler için pratik sarmalayıcı; arayüz publishStart() + publishStep() kullanır.
     */
    public static function publish(string $targetVersion, string $changelog = '', array $actor = []): array
    {
        self::publishStart($targetVersion, $changelog, $actor);

        // Süre bütçesi büyük tutulur: burada amaç parçalamak değil, işi bitirmek.
        do {
            $res = self::publishStep(86400);
        } while (empty($res['finished']));

        return $res;
    }

    /**
     * Devam eden yayın işinin ilerlemesini döner (arayüz bunu yoklar).
     */
    public static function publishProgress(): array
    {
        $job = self::getJob();
        if ($job === null) {
            return ['ok' => true, 'running' => false];
        }
        return self::jobProgress($job, !empty($job['finished']));
    }

    /**
     * Yarım kalmış bir yayın işini iptal eder ve üretilmiş parçaları temizler.
     */
    public static function publishCancel(array $actor = []): array
    {
        $job = self::getJob();
        if ($job === null) {
            return ['ok' => true, 'cancelled' => false, 'message' => 'Devam eden yayın işi yok.'];
        }

        $version = (string) $job['version'];
        $verDir = self::publicDir() . '/' . $version;

        // Yalnızca crclist üretilmemiş (yani hiç canlıya alınmamış) bir sürüm silinir.
        if (is_dir($verDir) && !is_file($verDir . '/crclist')) {
            self::removeTree($verDir);
        }
        self::clearJob();

        try {
            Audit::log('autopack_publish_cancelled', $actor, "v{$version}", [
                'done_files' => (int) ($job['cursor'] ?? 0),
                'total_files' => (int) ($job['total_files'] ?? 0),
            ]);
        } catch (\Throwable) {}

        return [
            'ok' => true,
            'cancelled' => true,
            'version' => $version,
            'message' => "Yarım kalan v{$version} yayını iptal edildi ve üretilen parçalar silindi.",
        ];
    }

    /** @param array<string,mixed> $job */
    private static function jobProgress(array $job, bool $finished): array
    {
        $totalBytes = max(1, (int) ($job['total_bytes'] ?? 1));
        $doneBytes = (int) ($job['done_bytes'] ?? 0);
        $percent = (int) floor(($doneBytes / $totalBytes) * 100);

        return [
            'ok' => true,
            'running' => !$finished,
            'finished' => $finished,
            'version' => (string) ($job['version'] ?? ''),
            'percent' => max(0, min(100, $percent)),
            'done_files' => (int) ($job['cursor'] ?? 0),
            'total_files' => (int) ($job['total_files'] ?? 0),
            'done_bytes' => $doneBytes,
            'total_bytes' => (int) ($job['total_bytes'] ?? 0),
            'done_size_fmt' => self::formatBytes($doneBytes),
            'total_size_fmt' => self::formatBytes((int) ($job['total_bytes'] ?? 0)),
            'compressed' => (int) ($job['compressed'] ?? 0),
            'reused' => (int) ($job['reused'] ?? 0),
            'current' => (string) ($job['current'] ?? ''),
        ];
    }

    /** @return array<string,mixed>|null */
    private static function getJob(): ?array
    {
        $file = Config::storage(self::JOB_FILE);
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        return is_array($data) && isset($data['queue'], $data['version']) ? $data : null;
    }

    /** @param array<string,mixed> $job */
    private static function saveJob(array $job): void
    {
        $file = Config::storage(self::JOB_FILE);
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        // Atomik yazma: yarım yazılmış bir iş dosyası işi tamamen kaybettirir.
        $tmp = $file . '.tmp';
        file_put_contents($tmp, json_encode($job, JSON_UNESCAPED_SLASHES));
        @rename($tmp, $file);
    }

    private static function clearJob(): void
    {
        @unlink(Config::storage(self::JOB_FILE));
    }

    /**
     * Bir klasörü içeriğiyle birlikte siler.
     */
    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }

    /**
     * Hazırlanmış bir sürümü canlıya alır.
     *
     * Tek yaptığı, metin2torrent.config.xml içindeki crcversion değerini o sürüme çevirmektir;
     * dosya kopyalanmaz, taşınmaz. Launcher bir sonraki açılışta yeni sürümü görür. Geri almak
     * da aynı şekilde tek adımdır: önceki sürümü yeniden canlıya almak yeterlidir.
     */
    public static function activate(string $targetVersion, array $actor = []): array
    {
        self::initDirectories();
        $targetVersion = trim($targetVersion);
        /*
         * GÜVENLİK: eski desen ('[0-9A-Za-z._-]') yalnızca eğik çizgiyi engelliyordu, ama '..'
         * ve '.' bu desene uyuyordu. activate('..') çağrısı yayın klasörünün bir üstüne
         * çıkabiliyordu. Artık sürüm, publish()'in ürettiği biçimin dışına çıkamaz.
         */
        if ($targetVersion === '' || !preg_match('/^[0-9]+(\.[0-9]+){1,3}$/', $targetVersion)) {
            throw new RuntimeException("Geçersiz sürüm numarası: {$targetVersion}");
        }

        $publicDir = self::publicDir();
        $verDir = $publicDir . '/' . $targetVersion;
        // Yarım kalmış bir paketi canlıya almak, oyuncuya eksik dosya indirtir.
        // Bu denetim crclist denetiminden önce gelir: yayın sürerken doğru sebep gösterilir.
        if (is_file($verDir . '/' . self::INCOMPLETE_MARKER)) {
            throw new RuntimeException(
                "Bu sürümün paketlenmesi tamamlanmamış: {$targetVersion}. Yayını yeniden çalıştırın."
            );
        }

        $crclist = $verDir . '/crclist';
        if (!is_file($crclist)) {
            throw new RuntimeException(
                "Bu sürüm canlıya alınamaz: {$targetVersion}/crclist bulunamadı. Önce sürümü yayınlayın."
            );
        }

        $state = self::getState();
        $previous = (string) ($state['active_version'] ?? '');

        $cfg = self::writeConfigXml($publicDir, self::getBaseUrl(), $targetVersion);

        $state['active_version'] = $targetVersion;
        $state['activated_at'] = time();
        $state['previous_version'] = $previous;
        if ((string) ($state['pending_version'] ?? '') === $targetVersion) {
            unset($state['pending_version']);
        }
        if (!empty($state['history']) && is_array($state['history'])) {
            foreach ($state['history'] as $i => $h) {
                if (is_array($h) && (string) ($h['version'] ?? '') === $targetVersion) {
                    $state['history'][$i]['live'] = true;
                    $state['history'][$i]['activated_at'] = $state['activated_at'];
                }
            }
        }
        self::saveState($state);

        try {
            Audit::log('autopack_activated', $actor, "v{$targetVersion}", [
                'previous_version' => $previous,
                'config_mode' => $cfg['mode'],
            ]);
        } catch (\Throwable) {
        }

        return [
            'ok' => true,
            'version' => $targetVersion,
            'previous_version' => $previous,
            'config_mode' => $cfg['mode'],
            'message' => "v{$targetVersion} canlıya alındı. Oyuncular launcher'ı açtığında güncellemeyi görecek.",
        ];
    }

    /**
     * Önceki bir AutoPack sürümüne anında geri dönüş yapar (Rollback).
     */
    public static function rollback(string $targetVersion, array $actor = []): array
    {
        self::initDirectories();
        $historyDir = Config::storage(self::HISTORY_DIR);
        $publicDir = self::publicDir();
        $snapFile = $historyDir . '/' . $targetVersion . '.json';

        if (!is_file($snapFile)) {
            throw new RuntimeException("Geri alınacak sürüm kaydı bulunamadı: {$targetVersion}");
        }

        $verDir = $publicDir . '/' . $targetVersion;
        if (!is_file($verDir . '/crclist')) {
            throw new RuntimeException("Sürüme ait crclist dosyası mevcut değil: {$targetVersion}");
        }

        // Geri alma da canlıya almanın ta kendisidir: yalnızca crcversion değişir.
        $res = self::activate($targetVersion, $actor);

        try {
            Audit::log('autopack_rollback', $actor, "v{$targetVersion}", [
                'reverted_to' => $targetVersion,
                'previous_version' => $res['previous_version'] ?? '',
            ]);
        } catch (\Throwable) {}

        return [
            'ok' => true,
            'version' => $targetVersion,
            'previous_version' => $res['previous_version'] ?? '',
            'message' => "AutoPack aktif sürümü başarıyla v{$targetVersion} noktasına geri alındı.",
        ];
    }

    /**
     * Aktif crclist dosyasını ayrıştırıp dizi olarak döner.
     */
    public static function getActiveCrclist(): array
    {
        $state = self::getState();
        $activeVer = (string) ($state['active_version'] ?? '');
        if ($activeVer === '') {
            return [];
        }

        $candidates = [
            self::publicDir() . '/' . $activeVer . '/crclist',
            Config::storage(self::PUBLIC_DIR . '/' . $activeVer . '/crclist'),
            dirname(__DIR__, 2) . '/' . $activeVer . '/crclist',
        ];
        $crclistPath = '';
        foreach ($candidates as $c) {
            if (is_file($c)) {
                $crclistPath = $c;
                break;
            }
        }
        if ($crclistPath === '') {
            return [];
        }

        $content = file_get_contents($crclistPath);
        if ($content === false) {
            return [];
        }

        $items = [];
        $lines = explode("\n", str_replace("\r", "", $content));
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $parts = preg_split('/\s+/', $line, 5);
            if (count($parts) >= 5) {
                $normPath = str_replace('\\', '/', trim($parts[4]));
                $items[$normPath] = [
                    'crc32' => strtolower($parts[0]),
                    'size' => (int) $parts[1],
                    'path' => $normPath,
                ];
            }
        }
        return $items;
    }

    /**
     * Patcher'ın haber sayfasını (patch/index.html) döner veya varsayılanı üretir.
     */
    /**
     * Patcher görsellerini (logo, arka, sag, sol, you, face) kaydeder.
     */
    public static function saveImage(string $targetName, array $file): array
    {
        self::initDirectories();
        $allowed = ['logo', 'arka', 'sag', 'sol', 'you', 'face'];
        $clean = strtolower(trim($targetName));
        if (!in_array($clean, $allowed, true)) {
            throw new RuntimeException("Geçersiz görsel adı: {$clean}");
        }

        $tmp = $file['tmp_name'] ?? '';
        $orig = $file['name'] ?? '';
        $err = $file['error'] ?? UPLOAD_ERR_NO_FILE;

        if ($err !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
            throw new RuntimeException("Dosya yüklenirken hata oluştu.");
        }

        $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
        if (!in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true)) {
            throw new RuntimeException("Yalnızca resim dosyaları (.png, .jpg, .webp) yüklenebilir.");
        }

        $imagesDir = self::publicDir() . '/patch/images';
        $rootImagesDir = self::publicDir() . '/images';
        if (!is_dir($imagesDir)) {
            @mkdir($imagesDir, 0755, true);
        }
        if (!is_dir($rootImagesDir)) {
            @mkdir($rootImagesDir, 0755, true);
        }

        $targetExt = in_array($clean, ['logo', 'you', 'face'], true) ? 'png' : 'jpg';
        $dest = $imagesDir . '/' . $clean . '.' . $targetExt;
        $destRoot = $rootImagesDir . '/' . $clean . '.' . $targetExt;
        if (!move_uploaded_file($tmp, $dest)) {
            copy($tmp, $dest);
        }
        @copy($dest, $destRoot);

        return [
            'ok' => true,
            'name' => basename($dest),
            'url' => '/images/' . basename($dest) . '?t=' . time(),
        ];
    }

    public static function saveImageBase64(string $targetName, string $dataUrl): array
    {
        self::initDirectories();
        $allowed = ['logo', 'arka', 'sag', 'sol', 'you', 'face'];
        $clean = strtolower(trim($targetName));
        if (!in_array($clean, $allowed, true)) {
            throw new RuntimeException("Geçersiz görsel adı: {$clean}");
        }

        if (preg_match('/^data:image\/(\w+);base64,(.+)$/', $dataUrl, $matches)) {
            $binary = base64_decode($matches[2]);
        } else {
            throw new RuntimeException("Geçersiz resim verisi.");
        }

        $imagesDir = self::publicDir() . '/patch/images';
        $rootImagesDir = self::publicDir() . '/images';
        if (!is_dir($imagesDir)) {
            @mkdir($imagesDir, 0755, true);
        }
        if (!is_dir($rootImagesDir)) {
            @mkdir($rootImagesDir, 0755, true);
        }

        $targetExt = in_array($clean, ['logo', 'you', 'face'], true) ? 'png' : 'jpg';
        $dest = $imagesDir . '/' . $clean . '.' . $targetExt;
        $destRoot = $rootImagesDir . '/' . $clean . '.' . $targetExt;
        file_put_contents($dest, $binary);
        @file_put_contents($destRoot, $binary);

        return [
            'ok' => true,
            'name' => basename($dest),
            'url' => '/images/' . basename($dest) . '?t=' . time(),
        ];
    }

    public static function getNews(): array
    {
        self::initDirectories();
        $newsFile = self::publicDir() . '/patch/index.html';
        $configFile = self::publicDir() . '/patch/news_data.json';

        if (is_file($configFile)) {
            $data = json_decode((string) file_get_contents($configFile), true);
            if (is_array($data)) {
                return $data;
            }
        }

        // Varsayılan resmi Metin2 temalı haber yapısı
        return [
            'title' => 'Test Metin2 — Resmi Duyuru & Güncelleme Merkezi',
            'server_name' => Brand::NAME,
            'badge' => 'Yeni Güncelleme Yayında',
            'articles' => [
                [
                    'title' => 'Şan ve Şöhret İçin Savaş Başladı!',
                    'date' => date('d/m/Y'),
                    'tag' => 'Etkinlik',
                    'desc' => 'Efsanevi krallık savaşları ve yeni zindanlar açıldı. Oyuna giriş yaparak maceraya katılın!',
                    'image' => 'assets/img/news1.jpg',
                ],
                [
                    'title' => 'Haftalık Bakım ve İyileştirmeler Tamamlandı',
                    'date' => date('d/m/Y'),
                    'tag' => 'Güncelleme',
                    'desc' => 'Oyun içi kararlılık güncellemeleri ve koruma yamaları uygulandı.',
                    'image' => 'assets/img/news2.jpg',
                ],
            ],
        ];
    }

    /**
     * Patcher haber sayfasını (HTML ve JSON) kaydeder.
     */
    public static function saveNews(array $newsData): bool
    {
        self::initDirectories();
        $publicDir = self::publicDir() . '/patch';
        $rootDir = self::publicDir();
        $json = json_encode($newsData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        @file_put_contents($publicDir . '/news_data.json', $json);
        @file_put_contents($rootDir . '/news_data.json', $json);

        $html = self::renderNewsHtml($newsData);
        @file_put_contents($rootDir . '/index.html', $html);

        // css/style.css dosyasını da root css/ altına senkronize et
        if (is_file($publicDir . '/css/style.css') && !is_file($rootDir . '/css/style.css')) {
            @copy($publicDir . '/css/style.css', $rootDir . '/css/style.css');
        }

        return file_put_contents($publicDir . '/index.html', $html) !== false;
    }

    /**
     * Patcher iframe'i için karanlık Metin2 tasarımlı HTML üretir.
     */
    public static function renderNewsHtml(array $d): string
    {
        $skin = (string) ($d['skin'] ?? 'official');

        // Kullanıcı kendi özel HTML kodunu verdiyse doğrudan onu sun
        if ($skin === 'custom' && !empty($d['custom_html'])) {
            return (string) $d['custom_html'];
        }

        $serverName = htmlspecialchars($d['server_name'] ?? Brand::NAME, ENT_QUOTES, 'UTF-8');
        $serverStatus = htmlspecialchars($d['server_status'] ?? $d['badge'] ?? 'ONLINE (Kararlı)', ENT_QUOTES, 'UTF-8');
        $bannerTitle = htmlspecialchars($d['banner_title'] ?? 'ŞAN VE ŞÖHRET İÇİN SAVAŞ!', ENT_QUOTES, 'UTF-8');
        $bannerDesc = htmlspecialchars($d['banner_desc'] ?? 'Efsanevi krallık savaşları ve yeni zindanlar açıldı.', ENT_QUOTES, 'UTF-8');
        $bannerLink = htmlspecialchars($d['banner_link'] ?? '#', ENT_QUOTES, 'UTF-8');
        $items = $d['items'] ?? $d['articles'] ?? [];

        if ($skin === 'modern') {
            return self::renderModernSkin($serverName, $serverStatus, $bannerTitle, $bannerDesc, $bannerLink, $items);
        }
        if ($skin === 'minimal') {
            return self::renderMinimalSkin($serverName, $serverStatus, $bannerTitle, $bannerDesc, $bannerLink, $items);
        }
        $links = (array)($d['links'] ?? []);
        $secondTitle = (string)($d['second_title'] ?? '');
        $secondDesc = (string)($d['second_desc'] ?? '');
        return self::renderOfficialSkin($serverName, $serverStatus, $bannerTitle, $bannerDesc, $bannerLink, $items, $links, $secondTitle, $secondDesc);
    }

    /**
     * Orijinal Metin2 Resmi TorrentPatcher Teması (1202 x 702 px)
     */
    public static function renderOfficialSkin(string $serverName, string $serverStatus, string $bannerTitle, string $bannerDesc, string $bannerLink, array $items, array $links = [], string $secondTitle = '', string $secondDesc = ''): string
    {
        $time = time();
        $bannerTitle = htmlspecialchars($bannerTitle !== '' ? $bannerTitle : 'Şan ve şöhret için savaş!', ENT_QUOTES, 'UTF-8');
        $bannerDesc = htmlspecialchars($bannerDesc !== '' ? $bannerDesc : 'Güney kesimlerinin efsaneleşmiş savaşlarından kendini kurtarabilecek misin? Herkes kendi topraklarının peşinde! Bu rekabette avcı mı olacaksın yoksa avlanan mı?', ENT_QUOTES, 'UTF-8');
        
        $secondTitle = htmlspecialchars($secondTitle !== '' ? $secondTitle : (string)($items[0]['title'] ?? "{$serverName}'ye Hoş Geldiniz!"), ENT_QUOTES, 'UTF-8');
        $secondDesc = htmlspecialchars($secondDesc !== '' ? $secondDesc : (string)($items[0]['desc'] ?? $items[0]['date'] ?? 'Efsanevi rekabette çan sesleri duyulmaya başladı!'), ENT_QUOTES, 'UTF-8');

        $accLink = htmlspecialchars($links['account'] ?? '#', ENT_QUOTES, 'UTF-8');
        $eventLink = htmlspecialchars($links['events'] ?? '#', ENT_QUOTES, 'UTF-8');
        $regLink = htmlspecialchars($links['register'] ?? '#', ENT_QUOTES, 'UTF-8');
        $siteLink = htmlspecialchars($links['website'] ?? '#', ENT_QUOTES, 'UTF-8');
        $wikiLink = htmlspecialchars($links['wiki'] ?? '#', ENT_QUOTES, 'UTF-8');
        $supLink = htmlspecialchars($links['support'] ?? '#', ENT_QUOTES, 'UTF-8');
        $blogLink = htmlspecialchars($links['blog'] ?? '#', ENT_QUOTES, 'UTF-8');
        $ytLink = htmlspecialchars($links['youtube'] ?? '#', ENT_QUOTES, 'UTF-8');
        $fbLink = htmlspecialchars($links['facebook'] ?? '#', ENT_QUOTES, 'UTF-8');

        return <<<HTML
<!DOCTYPE html>
<html lang="tr" dir="ltr">
<head>
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{$serverName}</title>
    <link rel="stylesheet" href="css/style.css">
    <style>
      * { box-sizing: border-box; }
      html, body {
        overflow: hidden;
        margin: 0;
        padding: 0;
        width: 100% !important;
        height: 100% !important;
        min-height: 548px !important;
        background: #0c0704;
        font-family: 'Segoe UI', Tahoma, Arial, sans-serif;
        user-select: none;
      }
      #bg_wrapper {
        position: fixed;
        top: 0;
        left: 0;
        width: 100%;
        height: 100%;
        z-index: 0;
        overflow: hidden;
        background: #0c0704;
      }
      #bg_wrapper img {
        width: 100%;
        height: 100%;
        object-fit: cover;
        display: block;
      }
      #content_wrapper {
        width: 1057px;
        height: 548px;
        margin: 0 auto;
        position: relative;
        z-index: 1;
      }
      #logo_wrapper {
        padding-top: 6px;
      }
      .navi li {
        display: inline-block;
        list-style-type: none;
        margin: 0 15px 0 0;
        vertical-align: middle;
      }
      .navi a {
        color: #f4cc6a;
        text-decoration: none;
        font-weight: bold;
        transition: color 0.15s;
        display: inline-block;
        vertical-align: middle;
      }
      .navi a:hover {
        color: #fff9d5;
        text-shadow: 0 0 6px rgba(244,204,106,0.6);
      }
      #navi_wrapper1 {
        border-bottom: 1px solid #7a4e21;
        margin-top: 10px;
        width: 584px;
      }
      #navi_wrapper1 li {
        font-size: 20px;
      }
      #navi_wrapper2 {
        width: 760px;
        float: left;
        margin-top: 4px;
        white-space: nowrap;
      }
      #navi_wrapper2 li {
        font-size: 14px;
      }
      #navi2 img {
        position: relative;
        top: -1px;
        border: 0;
        vertical-align: middle;
        margin-left: 2px;
      }
      .clearfix:after {
        content: ".";
        clear: both;
        display: block;
        visibility: hidden;
        height: 0;
      }
      .panel_wrapper {
        position: relative;
        text-align: center;
        width: 100%;
        margin-top: 18px;
        clear: both;
      }
      .panel_wrapper ul {
        margin: 0 auto;
        padding: 0;
        list-style: none;
        display: block;
        width: 1035px;
        text-align: left;
      }
      .panel_wrapper ul li.panel {
        float: left;
        display: inline-block;
        height: 309px;
        list-style-type: none;
        overflow: hidden;
        border: 1px solid #716c5a;
        padding: 2px;
        background: #0c0602;
        position: relative;
        box-shadow: 0 4px 15px rgba(0,0,0,0.8);
      }
      .panel_wrapper ul li.panel:first-child {
        margin-right: 12px;
      }
      .panel_wrapper ul li.panel img {
        display: block;
        width: 100%;
        height: 100%;
        object-fit: cover;
      }
      .panel_wrapper .caption {
        background: rgba(0,0,0,0.72);
        bottom: 0;
        left: 0;
        right: 0;
        padding: 12px 18px 16px;
        position: absolute;
        height: 115px;
        text-align: center;
        box-sizing: border-box;
      }
      .caption h3 {
        text-transform: uppercase;
        color: #fff;
        font-size: 15px;
        margin: 0 0 6px;
        font-weight: 800;
        letter-spacing: 0.5px;
        text-shadow: 1px 1px 2px #000;
      }
      .caption p {
        color: #eaeaea;
        font-size: 12px;
        line-height: 1.45;
        margin: 0;
      }
    </style>
</head>
<body>
    <div id="bg_wrapper">
        <img src="images/arka.jpg?v={$time}" alt="">
    </div>
    <div id="content_wrapper">
        <div id="logo_wrapper">
            <img src="images/logo.png?v={$time}" alt="{$serverName}" width="400" height="96">
        </div>
        <div id="navi_wrapper1">
            <ul id="navi1" class="navi">
                <li class="first_li"><a href="{$accLink}" target="_blank">HESABIM</a></li>
                <li><a href="{$eventLink}" target="_blank">ETKİNLİKLER</a></li>
                <li><a href="{$regLink}" target="_blank">KAYIT OL</a></li>
            </ul>
        </div>
        <div class="clearfix">
            <div id="navi_wrapper2">
                <ul id="navi2" class="navi">
                    <li><a href="{$siteLink}" target="_blank">SİTEMİZ</a></li>
                    <li><a href="{$wikiLink}" target="_blank">WİKİ</a></li>
                    <li><a href="{$supLink}" target="_blank">DESTEK</a></li>
                    <li><a href="{$blogLink}" target="_blank">BLOG</a></li>
                    <li><a href="{$ytLink}" target="_blank">YOUTUBE <img src="images/you.png?v={$time}" alt="" width="16" height="10"></a></li>
                    <li><a href="{$fbLink}" target="_blank">FACEBOOK <img src="images/face.png?v={$time}" alt="" width="14" height="14"></a></li>
                </ul>
            </div>
        </div>
        <div id="double-single" class="panel_wrapper">
            <ul class="clearfix">
                <li class="panel" style="width: 682px;">
                    <img src="images/sag.jpg?v={$time}" width="682" height="309" alt="{$bannerTitle}">
                    <div class="caption">
                        <h3>{$bannerTitle}</h3>
                        <p>{$bannerDesc}</p>
                    </div>
                </li>
                <li class="panel" style="width: 341px;">
                    <img src="images/sol.jpg?v={$time}" width="341" height="309" alt="{$secondTitle}">
                    <div class="caption">
                        <h3>{$secondTitle}</h3>
                        <p>{$secondDesc}</p>
                    </div>
                </li>
            </ul>
        </div>
    </div>
</body>
</html>
HTML;
    }

    /**
     * Modern Siber-Alev NextGen Teması (1202 x 702 px)
     */
    public static function renderModernSkin(string $serverName, string $serverStatus, string $bannerTitle, string $bannerDesc, string $bannerLink, array $items): string
    {
        $cards = '';
        foreach ($items as $it) {
            $title = htmlspecialchars((string) ($it['title'] ?? ''), ENT_QUOTES, 'UTF-8');
            $date = htmlspecialchars((string) ($it['date'] ?? ''), ENT_QUOTES, 'UTF-8');
            $cards .= <<<CARD
            <div class="cyber-card">
              <div class="cyber-date">{$date}</div>
              <div class="cyber-title">{$title}</div>
            </div>
CARD;
        }

        return <<<HTML
<!DOCTYPE html>
<html lang="tr">
<head>
  <meta charset="UTF-8">
  <title>{$serverName} — NextGen</title>
  <style>
    * { margin:0; padding:0; box-sizing:border-box; }
    body {
      background: #090a0f radial-gradient(circle at 50% 0%, #1e1338 0%, #090a0f 70%);
      color: #f1f5f9;
      font-family: 'Inter', system-ui, sans-serif;
      height: 100vh;
      overflow: hidden;
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      padding: 24px;
      border: 1px solid rgba(139, 92, 246, 0.3);
    }
    .cyber-head { display:flex; justify-content:space-between; align-items:center; }
    .cyber-logo { font-size: 24px; font-weight: 900; background: linear-gradient(135deg, #a855f7, #ec4899); -webkit-background-clip: text; -webkit-text-fill-color: transparent; }
    .cyber-status { background: rgba(168,85,247,0.15); border: 1px solid #a855f7; color: #d8b4fe; font-size: 11px; padding: 4px 12px; border-radius: 9999px; }
    .cyber-body { display: grid; grid-template-columns: 1.5fr 1fr; gap: 20px; flex: 1; margin: 20px 0; }
    .cyber-hero {
      background: linear-gradient(180deg, rgba(30,27,75,0.7), rgba(15,13,35,0.9));
      border: 1px solid rgba(139,92,246,0.3);
      border-radius: 12px;
      padding: 24px;
      display: flex;
      flex-direction: column;
      justify-content: flex-end;
    }
    .cyber-hero h2 { font-size: 22px; margin-bottom: 8px; color: #fff; }
    .cyber-hero p { color: #94a3b8; font-size: 13px; line-height: 1.5; margin-bottom: 16px; }
    .cyber-btn { background: #8b5cf6; color: #fff; padding: 8px 18px; border-radius: 6px; text-decoration: none; align-self: flex-start; font-weight: 600; font-size: 12px; }
    .cyber-news { display: flex; flex-direction: column; gap: 10px; }
    .cyber-card { background: rgba(30,41,59,0.5); border: 1px solid rgba(148,163,184,0.15); border-radius: 8px; padding: 12px; }
    .cyber-date { font-size: 10px; color: #a855f7; font-weight: 700; margin-bottom: 4px; }
    .cyber-title { font-size: 13px; font-weight: 600; }
    .cyber-foot { display: flex; justify-content: space-between; align-items: center; }
    .cyber-launch { background: linear-gradient(135deg, #10b981, #059669); border: none; color: #fff; font-weight: 800; padding: 10px 32px; border-radius: 8px; cursor: pointer; box-shadow: 0 0 20px rgba(16,185,129,0.4); }
  </style>
</head>
<body>
  <div class="cyber-head">
    <div class="cyber-logo">{$serverName}</div>
    <div class="cyber-status">{$serverStatus}</div>
  </div>
  <div class="cyber-body">
    <div class="cyber-hero">
      <h2>{$bannerTitle}</h2>
      <p>{$bannerDesc}</p>
      <a href="{$bannerLink}" target="_blank" class="cyber-btn">İncele</a>
    </div>
    <div class="cyber-news">
      {$cards}
    </div>
  </div>
  <div class="cyber-foot">
    <div style="font-size:11px;color:#64748b;">Nebity Engine • v0.0.0.2</div>
    <div style="font-size:11px;color:#8b5cf6;">Güvenli Bağlantı</div>
  </div>
</body>
</html>
HTML;
    }

    /**
     * Karanlık Altın Minimal Teması (1000 x 600 px)
     */
    public static function renderMinimalSkin(string $serverName, string $serverStatus, string $bannerTitle, string $bannerDesc, string $bannerLink, array $items): string
    {
        $rows = '';
        foreach ($items as $it) {
            $title = htmlspecialchars((string) ($it['title'] ?? ''), ENT_QUOTES, 'UTF-8');
            $date = htmlspecialchars((string) ($it['date'] ?? ''), ENT_QUOTES, 'UTF-8');
            $rows .= "<div style=\"display:flex;justify-content:space-between;padding:8px 0;border-bottom:1px solid #222;\"><span style=\"color:#e2e8f0;\">{$title}</span><span style=\"color:#64748b;font-size:11px;\">{$date}</span></div>";
        }

        return <<<HTML
<!DOCTYPE html>
<html lang="tr">
<head>
  <meta charset="UTF-8">
  <title>{$serverName}</title>
  <style>
    body { background: #0c0d0e; color: #d1d5db; font-family: sans-serif; padding: 20px; font-size: 13px; margin: 0; }
    h1 { color: #f59e0b; font-size: 18px; margin-bottom: 4px; }
    .badge { color: #10b981; font-size: 11px; font-weight: bold; margin-bottom: 16px; }
    .banner { background: #16181a; border: 1px solid #2d3139; padding: 16px; border-radius: 6px; margin-bottom: 16px; }
  </style>
</head>
<body>
  <h1>{$serverName}</h1>
  <div class="badge">● {$serverStatus}</div>
  <div class="banner">
    <h3 style="color:#fff;margin:0 0 6px;">{$bannerTitle}</h3>
    <p style="color:#9ca3af;margin:0 0 10px;font-size:12px;">{$bannerDesc}</p>
    <a href="{$bannerLink}" style="color:#f59e0b;font-weight:bold;text-decoration:none;font-size:12px;" target="_blank">Devamını Oku &rarr;</a>
  </div>
  <div style="font-weight:bold;color:#9ca3af;font-size:11px;margin-bottom:8px;text-transform:uppercase;">Son Duyurular</div>
  {$rows}
</body>
</html>
HTML;
    }

    /**
     * TorrentPatch XML yapılandırmasını üretir.
     */
    public static function generateConfigXml(string $baseUrl, string $version): string
    {
        $runPath = trim((string) Settings::get('autopack_run_path', 'metin2client.bin'));
        if ($runPath === '') {
            $state = self::getState();
            $runPath = trim((string) ($state['run_path'] ?? 'metin2client.bin'));
        }
        if ($runPath === '') {
            $runPath = 'metin2client.bin';
        }
        $baseUrl = rtrim($baseUrl, '/') . '/';
        return <<<XML
<?xml version="1.0" encoding="utf-8"?>
<torrent_config run_path="{$runPath}">
    <foreground_patch crcpatch_url="{$baseUrl}" crcversion="{$version}"/>
</torrent_config>
XML;
    }

    public static function saveSettings(?string $patchUrl, ?string $clientPath, ?string $runPath, ?string $publicDir = null): array
    {
        $res = [];
        $state = self::getState();
        if ($patchUrl !== null) {
            $cleanUrl = trim($patchUrl);
            if ($cleanUrl !== '') {
                $cleanUrl = rtrim($cleanUrl, '/') . '/';
            }
            try {
                Settings::set('autopack_base_url', $cleanUrl);
            } catch (\Throwable) {}
            $state['patch_url'] = $cleanUrl;
            $res['patch_url'] = $cleanUrl;
        }
        if ($clientPath !== null) {
            $cleanClient = trim($clientPath);
            try {
                Settings::set('autopack_client_path', $cleanClient);
            } catch (\Throwable) {}
            $state['client_path'] = $cleanClient;
            $res['client_path'] = $cleanClient;
        }
        if ($runPath !== null && trim($runPath) !== '') {
            $cleanRun = trim($runPath);
            try {
                Settings::set('autopack_run_path', $cleanRun);
            } catch (\Throwable) {}
            $state['run_path'] = $cleanRun;
            $res['run_path'] = $cleanRun;
        }
        if ($publicDir !== null) {
            $cleanDir = rtrim(str_replace('\\', '/', trim($publicDir)), '/');
            if ($cleanDir !== '') {
                self::assertSafePublicDir($cleanDir);
            }
            try {
                Settings::set('autopack_public_dir', $cleanDir);
            } catch (\Throwable) {
            }
            $state['public_dir'] = $cleanDir;
            $res['public_dir'] = $cleanDir;

            // Kaydedildi ama kullanılabilir mi? Değilse paketler varsayılan dizine gider.
            if ($cleanDir !== '') {
                if (!is_dir($cleanDir)) {
                    @mkdir($cleanDir, 0755, true);
                }
                if (!is_dir($cleanDir)) {
                    $res['public_dir_warning'] = 'Klasör kaydedildi ama sunucuda bulunamadı ve oluşturulamadı. '
                        . 'Paketler siz bu klasörü oluşturana kadar panelin kendi dizinine yazılır ve oyuncular erişemez.';
                } elseif (!is_writable($cleanDir)) {
                    $res['public_dir_warning'] = 'Klasör kaydedildi ama panelin oraya yazma izni yok. '
                        . 'Paketler izin verilene kadar panelin kendi dizinine yazılır.';
                }
            }
        }
        self::saveState($state);

        if (!empty($state['active_version'])) {
            // Var olan config korunur; yalnızca sürüm ve adres güncellenir.
            $targetUrl = !empty($state['patch_url']) ? $state['patch_url'] : self::getBaseUrl();
            self::writeConfigXml(self::publicDir(), $targetUrl, (string) $state['active_version']);
            if (is_dir(self::publicDir() . '/patch')) {
                self::writeConfigXml(self::publicDir() . '/patch', $targetUrl, (string) $state['active_version']);
            }
        }

        return $res;
    }

    /**
     * AutoPack durumunu ve panelde gösterilecek metrikleri döner.
     */
    public static function getStatus(): array
    {
        self::initDirectories();
        $state = self::getState();
        if ((empty($state['active_version']) || empty($state['history'])) && self::isDefaultStorage()) {
            $manifest = self::getClientManifest();
            if (!empty($manifest['files'])) {
                self::bootstrapFromManifest($manifest);
                $state = self::getState();
            }
        }
        $scan = self::scanStaging();
        $activeVer = (string) ($state['active_version'] ?? 'Henüz Yok');
        $clientPath = self::getClientPath();
        $baseUrl = self::getBaseUrl();
        $runPath = 'metin2client.bin';
        try {
            $runPath = trim((string) Settings::get('autopack_run_path', ''));
        } catch (\Throwable) {}
        if ($runPath === '') {
            $runPath = trim((string) ($state['run_path'] ?? 'metin2client.bin'));
        }
        if ($runPath === '') {
            $runPath = 'metin2client.bin';
        }

        $pendingVer = trim((string) ($state['pending_version'] ?? ''));
        $pendingReady = $pendingVer !== '' && is_file(self::publicDir() . '/' . $pendingVer . '/crclist');
        $publicDirStatus = self::publicDirStatus();
        $packaging = self::packagingStatus();

        return [
            'active_version' => $activeVer,
            'pending_version' => $pendingVer,
            'pending_ready' => $pendingReady,
            'public_dir' => $publicDirStatus['effective'],
            'public_dir_setting' => $publicDirStatus['configured'],
            'public_dir_ok' => $publicDirStatus['ok'],
            'public_dir_reason' => $publicDirStatus['reason'],
            'packaging_ok' => $packaging['ok'],
            'packaging_reason' => $packaging['reason'],
            'last_published_at' => $state['last_published_at'] ?? 0,
            'last_published_fmt' => !empty($state['last_published_at']) ? date('d/m/Y H:i', (int) $state['last_published_at']) : 'Hiç yayınlanmadı',
            'base_url' => $baseUrl,
            'patch_url' => $baseUrl,
            'run_path' => $runPath,
            'client_path' => $clientPath,
            'client_path_exists' => is_dir($clientPath),
            'bin_available' => is_file(self::getBinPath()),
            'scan' => $scan,
            'history' => $state['history'] ?? [],
        ];
    }

    /**
     * Yayın klasörü.
     *
     * Varsayılan: storage/patch/public. "autopack_public_dir" ayarı doluysa doğrudan oraya
     * yazılır. Panel ile patcher aynı sunucuda olduğunda bu ayarı patcher'ın web köküne
     * vermek, yayınlanan dosyaların ayrıca taşınması ihtiyacını tamamen ortadan kaldırır.
     */
    /**
     * Launcher telemetrisi: patcher erişim kaydından güncellemenin gerçekten indiğini okur.
     *
     * İstemcide hiçbir değişiklik gerektirmez; web sunucusunun erişim kaydı zaten her isteği
     * yazıyor. Canlıya aldıktan sonra "kaç kişi hangi sürümü çekti, indirmeler tamamlandı mı"
     * sorusunun cevabı buradan gelir. Erişim kaydı yolu ayarlanmamışsa olağan Plesk/nginx
     * konumları denenir.
     *
     * @return array<string,mixed>
     */
    public static function telemetry(int $hours = 24, int $maxBytes = 20971520, ?string $logPath = null): array
    {
        $log = $logPath !== null && $logPath !== '' && is_file($logPath) && is_readable($logPath)
            ? $logPath
            : self::accessLogPath();
        if ($log === '') {
            return [
                'ok' => true,
                'available' => false,
                'reason' => 'Patcher erişim kaydı bulunamadı. AutoPack ayarlarından erişim kaydı '
                    . 'dosyasının yolunu girin (ör. /var/www/vhosts/ornek.com/logs/patcher/access_log).',
                'log' => '',
            ];
        }

        $since = time() - max(1, $hours) * 3600;
        $lines = self::tailFile($log, $maxBytes);

        $versions = [];
        $configHits = 0;
        $configIps = [];
        $partial = 0;
        $errors = 0;
        $bytes = 0;
        $firstSeen = 0;
        $lastSeen = 0;

        foreach ($lines as $line) {
            // Birleşik günlük biçimi: IP - - [tarih] "GET /yol HTTP/1.1" durum bayt ...
            if (!preg_match('#^(\S+) \S+ \S+ \[([^\]]+)\] "(?:GET|HEAD) ([^" ]+)[^"]*" (\d{3}) (\d+|-)#', $line, $m)) {
                continue;
            }

            $ts = strtotime(str_replace(':', ' ', substr($m[2], 0, 11)) . substr($m[2], 11));
            if ($ts === false) {
                $ts = strtotime($m[2]);
            }
            if ($ts === false || $ts < $since) {
                continue;
            }

            $ip = $m[1];
            $path = urldecode($m[3]);
            $status = (int) $m[4];
            $sent = $m[5] === '-' ? 0 : (int) $m[5];

            $firstSeen = $firstSeen === 0 ? $ts : min($firstSeen, $ts);
            $lastSeen = max($lastSeen, $ts);
            $bytes += $sent;

            if ($status >= 400) {
                $errors++;
            } elseif ($status === 206) {
                $partial++;
            }

            if (str_contains($path, 'metin2torrent.config')) {
                $configHits++;
                $configIps[$ip] = true;
                continue;
            }

            // /<sürüm>/crclist veya /<sürüm>/<dosya>.lz
            if (preg_match('#/([0-9]+(?:\.[0-9]+){1,3})/(crclist|.+\.lz)$#', $path, $v)) {
                $ver = $v[1];
                $versions[$ver] ??= ['version' => $ver, 'crclist_hits' => 0, 'file_hits' => 0, 'bytes' => 0, 'ips' => [], 'errors' => 0];
                if ($v[2] === 'crclist') {
                    $versions[$ver]['crclist_hits']++;
                } else {
                    $versions[$ver]['file_hits']++;
                }
                $versions[$ver]['bytes'] += $sent;
                $versions[$ver]['ips'][$ip] = true;
                if ($status >= 400) {
                    $versions[$ver]['errors']++;
                }
            }
        }

        $out = [];
        foreach ($versions as $v) {
            $out[] = [
                'version' => $v['version'],
                'clients' => count($v['ips']),
                'crclist_hits' => $v['crclist_hits'],
                'file_hits' => $v['file_hits'],
                'errors' => $v['errors'],
                'bytes' => $v['bytes'],
                'size_fmt' => self::formatBytes($v['bytes']),
            ];
        }
        usort($out, static fn($a, $b) => $b['clients'] <=> $a['clients']);

        $state = self::getState();

        return [
            'ok' => true,
            'available' => true,
            'log' => $log,
            'hours' => $hours,
            'active_version' => (string) ($state['active_version'] ?? ''),
            'pending_version' => (string) ($state['pending_version'] ?? ''),
            'launcher_opens' => $configHits,
            'launcher_clients' => count($configIps),
            'partial_responses' => $partial,
            'errors' => $errors,
            'bytes' => $bytes,
            'size_fmt' => self::formatBytes($bytes),
            'first_seen' => $firstSeen,
            'last_seen' => $lastSeen,
            'versions' => $out,
            'truncated' => count($lines) > 0 && filesize($log) > $maxBytes,
        ];
    }

    /**
     * Patcher erişim kaydının yolunu bulur: ayar varsa onu, yoksa olağan konumları dener.
     */
    public static function accessLogPath(): string
    {
        try {
            $configured = trim((string) Settings::get('autopack_access_log'));
        } catch (\Throwable) {
            $configured = '';
        }

        if ($configured !== '') {
            return is_file($configured) && is_readable($configured) ? $configured : '';
        }

        // Yayın klasörü .../<alan adı> ise Plesk günlükleri .../logs/<alan adı>/ altındadır.
        $publicDir = self::publicDir();
        $domain = basename($publicDir);
        $subscription = dirname($publicDir);
        $candidates = [
            $subscription . '/logs/' . $domain . '/access_log',
            $subscription . '/logs/' . $domain . '/proxy_access_log',
            $subscription . '/logs/access_log',
            '/var/log/nginx/' . $domain . '.access.log',
            '/var/log/apache2/' . $domain . '-access.log',
        ];
        foreach ($candidates as $c) {
            if (is_file($c) && is_readable($c)) {
                return $c;
            }
        }

        return '';
    }

    /**
     * Dosyanın son $maxBytes baytını satır satır okur.
     *
     * Erişim kayıtları yüzlerce megabayt olabilir; tamamını belleğe almak panelin isteğini
     * öldürür. Sondan okunur ve ilk (yarım kalmış olabilecek) satır atılır.
     *
     * @return array<int,string>
     */
    private static function tailFile(string $path, int $maxBytes): array
    {
        $size = @filesize($path);
        if ($size === false || $size === 0) {
            return [];
        }

        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return [];
        }

        if ($size > $maxBytes) {
            fseek($fh, -$maxBytes, SEEK_END);
            fgets($fh); // yarım satırı at
        }

        $lines = [];
        while (($line = fgets($fh)) !== false) {
            $lines[] = rtrim($line, "\r\n");
        }
        fclose($fh);

        return $lines;
    }

    /**
     * Yayın klasörü için aday dizinleri bulur.
     *
     * Çoğu paylaşımlı/Plesk kurulumunda SSH ya da `plesk bin` erişimi yoktur, bu yüzden
     * docroot'u komut satırından öğrenmek mümkün değildir. Buna gerek de yok: panel zaten
     * o sunucuda çalışıyor ve kendi mutlak yolunu biliyor. Bir üst dizin, aynı aboneliğin
     * alan adı klasörlerini barındırır; burada taranıp yazılabilirlik ve içerik ipuçlarıyla
     * birlikte listelenir, kullanıcı tek tıkla seçer.
     *
     * @return array<string,mixed>
     */
    public static function docrootCandidates(): array
    {
        $panelDir = rtrim(str_replace('\\', '/', dirname(__DIR__, 2)), '/');
        $parent = rtrim(str_replace('\\', '/', dirname($panelDir)), '/');
        $current = self::publicDir();

        $items = [];
        $note = '';

        /*
         * Panel doğrudan aboneliğin altındaysa bir üst dizin alan adı klasörlerini içerir.
         * httpdocs gibi bir docroot'un altındaysa, asıl alan adı klasörleri bir üstte olur;
         * o yüzden iki seviye birden taranır.
         */
        $roots = [$parent];
        if (in_array(strtolower(basename($parent)), ['httpdocs', 'public_html', 'www', 'htdocs'], true)) {
            $roots[] = rtrim(str_replace('\\', '/', dirname($parent)), '/');
        }

        $entries = [];
        foreach ($roots as $root) {
            $list = @scandir($root);
            if ($list === false) {
                continue;
            }
            foreach ($list as $name) {
                $entries[] = [$root, $name];
            }
        }

        if ($entries === []) {
            $note = 'Üst dizin okunamadı (büyük olasılıkla open_basedir kısıtlaması). '
                . 'Yayın klasörünü elle girebilirsiniz.';
        }

        foreach ($entries as [$root, $name]) {
            if ($name === '.' || $name === '..' || str_starts_with($name, '.')) {
                continue;
            }
            $path = $root . '/' . $name;
            if (!is_dir($path)) {
                continue;
            }

            // Abonelik altındaki hizmet klasörleri docroot değildir.
            if (in_array($name, ['logs', 'conf', 'statistics', 'anon_ftp', 'bin', 'etc', 'pd', 'tmp', 'var', 'cgi-bin', '.well-known'], true)) {
                continue;
            }

            $isPanel = $path === $panelDir;
            $hasIndex = is_file($path . '/index.php') || is_file($path . '/index.html');
            $isPatcher = is_file($path . '/metin2torrent.config.xml')
                || is_dir($path . '/patch')
                || str_contains(strtolower($name), 'patch');

            $items[] = [
                'path' => $path,
                'name' => $name,
                'writable' => is_writable($path),
                'has_index' => $hasIndex,
                'looks_like_patcher' => $isPatcher,
                'is_panel' => $isPanel,
                'is_current' => $path === rtrim(str_replace('\\', '/', $current), '/'),
                // Panelin kendi klasörü ve kapsayıcı dizinler seçilemez.
                'selectable' => !$isPanel && self::isSelectablePublicDir($path),
            ];
        }

        // Patcher'a benzeyenler önce, sonra yazılabilir olanlar.
        usort($items, static function ($a, $b) {
            return [$b['looks_like_patcher'], $b['writable'], $a['name']]
                <=> [$a['looks_like_patcher'], $a['writable'], $b['name']];
        });

        return [
            'ok' => true,
            'panel_dir' => $panelDir,
            'parent_dir' => $parent,
            'current' => $current,
            'default_dir' => Config::storage(self::PUBLIC_DIR),
            'candidates' => $items,
            'note' => $note,
            'hint' => 'Patcher için ayrı bir alan adı (ör. patcher.' . self::guessDomain($panelDir) . ') '
                . 'oluşturup onun klasörünü seçmek en temizi. Panelin kendi klasörü seçilemez.',
        ];
    }

    /**
     * Panelin bulunduğu alan adından ana alan adını tahmin eder (yalnızca ipucu metni için).
     */
    private static function guessDomain(string $panelDir): string
    {
        $name = basename($panelDir);
        $parts = explode('.', $name);
        return count($parts) >= 2 ? implode('.', array_slice($parts, -2)) : 'ornek.com';
    }

    /**
     * assertSafePublicDir()'in istisna atmayan hâli: listeleme sırasında kullanılır.
     */
    private static function isSelectablePublicDir(string $dir): bool
    {
        try {
            self::assertSafePublicDir($dir);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Yayın klasörünün güvenli bir yer olduğunu doğrular.
     *
     * Bu klasöre index.html yazılır, sürüm klasörleri açılır ve iptal durumunda silinir.
     * Yanlış bir yol (panelin kendi kök dizini, /etc, / gibi) girildiğinde panel kendi
     * dosyalarının üstüne yazabilir. Bu yüzden yol baştan reddedilir.
     */
    public static function assertSafePublicDir(string $dir): void
    {
        $dir = rtrim(str_replace('\\', '/', trim($dir)), '/');

        if ($dir === '' || !preg_match('#^(/|[A-Za-z]:/)#', $dir)) {
            throw new RuntimeException('Yayın klasörü tam yol olmalıdır (ör. /var/www/vhosts/ornek.com/patcher.ornek.com).');
        }
        if (str_contains($dir, '..') || preg_match('/[\x00-\x1F]/', $dir)) {
            throw new RuntimeException('Yayın klasörü geçersiz karakter içeriyor.');
        }

        $forbidden = ['/', '/etc', '/root', '/usr', '/var', '/var/www', '/var/www/vhosts', '/bin', '/sbin', '/boot', '/dev', '/proc', '/sys', '/home', '/tmp'];
        if (in_array($dir, $forbidden, true)) {
            throw new RuntimeException("Yayın klasörü olarak sistem dizini kullanılamaz: {$dir}");
        }

        // Panelin kendi dosyalarının bulunduğu ağaç: üstüne yazmak paneli bozar.
        $appRoot = rtrim(str_replace('\\', '/', dirname(__DIR__, 2)), '/');
        if ($dir === $appRoot || str_starts_with($appRoot . '/', $dir . '/')) {
            throw new RuntimeException(
                'Yayın klasörü panelin kurulu olduğu dizin veya onu kapsayan bir dizin olamaz. '
                . 'Patcher için ayrı bir alan adı klasörü kullanın.'
            );
        }

        // storage/ içindeki varsayılan yayın klasörü dışında, panel storage'ına yazmak yasak:
        // orada yedekler, loglar ve oturum dosyaları duruyor; web'e açılması paneli ifşa eder.
        $storageRoot = rtrim(str_replace('\\', '/', Config::storage('')), '/');
        $defaultPublic = rtrim(str_replace('\\', '/', Config::storage(self::PUBLIC_DIR)), '/');
        if ($dir !== $defaultPublic && ($dir === $storageRoot || str_starts_with($dir . '/', $storageRoot . '/'))) {
            throw new RuntimeException(
                'Yayın klasörü panelin storage dizini içinde olamaz (yedekler ve loglar orada). '
                . 'Patcher için web sunucusunda ayrı bir klasör kullanın.'
            );
        }
    }

    /**
     * Ayarlanan yayın klasörünün gerçekten kullanılabilir olup olmadığını söyler.
     *
     * publicDir() kullanılamayan bir yolda sessizce varsayılana düşer. Sessiz düşüş,
     * paketlerin web'e kapalı bir dizine yazılıp kimsenin fark etmemesi demek; bu yüzden
     * ayarlanan değer ile fiilen kullanılan değer panelde ayrı ayrı gösterilir.
     *
     * @return array{configured: string, effective: string, ok: bool, reason: string}
     */
    /**
     * Bu sunucunun paketleme yapıp yapamayacağını söyler.
     *
     * Paketleme, LZO sıkıştırıcısını bir dış süreç olarak çalıştırmayı gerektirir. Paylaşımlı
     * barındırmada exec/shell_exec çoğu zaman kapalıdır ve C derleyicisi bulunmaz; o durumda
     * paketleme sunucuda hiç yapılamaz ve yerelde yapılıp sonuç yüklenmelidir. Bunu önceden
     * bilmek, 2-3 GB'lık bir client'ı boşuna yüklemekten kurtarır.
     *
     * @return array{ok: bool, reason: string, exec: bool, binary: string}
     */
    public static function packagingStatus(): array
    {
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        $execOk = function_exists('shell_exec') && !in_array('shell_exec', $disabled, true);

        if (!$execOk) {
            return [
                'ok' => false,
                'exec' => false,
                'binary' => '',
                'reason' => 'Bu sunucuda shell_exec kapalı, bu yüzden LZO sıkıştırması çalıştırılamıyor. '
                    . 'Paketlemeyi kendi bilgisayarınızda yapıp sonucu yayın klasörüne yükleyin.',
            ];
        }

        try {
            $bin = self::getBinPath();
        } catch (\Throwable $e) {
            return ['ok' => false, 'exec' => true, 'binary' => '', 'reason' => $e->getMessage()];
        }

        if (!is_file($bin)) {
            return [
                'ok' => false,
                'exec' => true,
                'binary' => $bin,
                'reason' => 'LZO sıkıştırıcı bulunamadı ve bu sunucuda derlenemedi (C derleyicisi yok olabilir).',
            ];
        }

        return ['ok' => true, 'exec' => true, 'binary' => $bin, 'reason' => ''];
    }

    public static function publicDirStatus(): array
    {
        $configured = '';
        try {
            $configured = rtrim(str_replace('\\', '/', trim((string) Settings::get('autopack_public_dir'))), '/');
        } catch (\Throwable) {
        }

        $effective = self::publicDir();

        if ($configured === '') {
            return [
                'configured' => '',
                'effective' => $effective,
                'ok' => true,
                'reason' => '',
            ];
        }

        $ok = is_dir($configured) && is_writable($configured);
        $reason = '';
        if (!is_dir($configured)) {
            $reason = 'Klasör sunucuda yok ve oluşturulamadı. Alan adını (alt alan adını) oluşturduğunuzdan ve yolun doğru olduğundan emin olun.';
        } elseif (!is_writable($configured)) {
            $reason = 'Klasör var ama panelin yazma izni yok.';
        }

        return [
            'configured' => $configured,
            'effective' => $effective,
            'ok' => $ok,
            'reason' => $reason,
        ];
    }

    public static function publicDir(): string
    {
        try {
            $dir = trim((string) Settings::get('autopack_public_dir'));
            if ($dir !== '') {
                $dir = rtrim(str_replace('\\', '/', $dir), '/');
                if (!is_dir($dir)) {
                    @mkdir($dir, 0755, true);
                }
                if (is_dir($dir) && is_writable($dir)) {
                    return $dir;
                }
            }
        } catch (\Throwable) {
        }
        return Config::storage(self::PUBLIC_DIR);
    }

    /**
     * metin2torrent.config.xml yazar.
     *
     * Dosya zaten varsa ÜZERİNE YAZMAZ: yalnızca foreground_patch etiketindeki crcversion ve
     * crcpatch_url değerlerini günceller. Canlı config'de notice sayfası, port aralığı,
     * hız/seeding ayarları ve patcher exe tanımı gibi launcher'ın çalışması için gerekli
     * ayarlar bulunur; bunların korunması şarttır.
     *
     * @return array{mode: string, path: string}
     */
    public static function writeConfigXml(string $publicDir, string $baseUrl, string $version, string $fileName = 'metin2torrent.config.xml'): array
    {
        $path = $publicDir . '/' . $fileName;
        $existing = is_file($path) ? (string) file_get_contents($path) : '';

        if ($existing !== '' && stripos($existing, '<foreground_patch') !== false) {
            $url = rtrim($baseUrl, '/') . '/';
            $updated = preg_replace_callback(
                '/<foreground_patch\b[^>]*?\/?>/i',
                static function (array $m) use ($url, $version): string {
                    $tag = $m[0];
                    $tag = preg_match('/\bcrcversion\s*=\s*"[^"]*"/i', $tag)
                        ? (string) preg_replace('/\bcrcversion\s*=\s*"[^"]*"/i', 'crcversion="' . $version . '"', $tag)
                        : (string) preg_replace('/\s*(\/?>)$/', ' crcversion="' . $version . '"$1', $tag);
                    $tag = preg_match('/\bcrcpatch_url\s*=\s*"[^"]*"/i', $tag)
                        ? (string) preg_replace('/\bcrcpatch_url\s*=\s*"[^"]*"/i', 'crcpatch_url="' . $url . '"', $tag)
                        : (string) preg_replace('/\s*(\/?>)$/', ' crcpatch_url="' . $url . '"$1', $tag);
                    return $tag;
                },
                $existing,
                1
            );
            if (is_string($updated) && $updated !== '') {
                file_put_contents($path, $updated);
                return ['mode' => 'preserved', 'path' => $path];
            }
        }

        /*
         * Test config'i üretilirken canlı config varsa onun ayarları temel alınır: aksi hâlde
         * test launcher'ı canlıdan farklı ayarlarla çalışır ve test anlamını yitirir.
         */
        $live = $publicDir . '/metin2torrent.config.xml';
        if ($fileName !== 'metin2torrent.config.xml' && is_file($live)) {
            $base = (string) file_get_contents($live);
            if ($base !== '' && stripos($base, '<foreground_patch') !== false) {
                file_put_contents($path, $base);
                return self::writeConfigXml($publicDir, $baseUrl, $version, $fileName);
            }
        }

        file_put_contents($path, self::generateConfigXml($baseUrl, $version));
        return ['mode' => 'generated', 'path' => $path];
    }

    /**
     * Onay bekleyen sürüm için ayrı bir launcher yapılandırması yazar.
     *
     * Oyuncuların gördüğü metin2torrent.config.xml'e dokunulmaz. Test launcher'ını
     * metin2torrent.config.test.xml adresine yönlendirip yeni sürümü indirir, oyuna girer ve
     * kontrol edersin; bu sırada oyuncular eski sürümde kalır. Canlıya almak hâlâ ayrı bir adım.
     */
    public static function writeTestConfig(string $version): array
    {
        $publicDir = self::publicDir();
        $verDir = $publicDir . '/' . $version;
        if (!is_file($verDir . '/crclist')) {
            throw new RuntimeException("Test yapılandırması yazılamadı: {$version}/crclist bulunamadı.");
        }

        /*
         * Test yapılandırması her seferinde canlı config'ten yeniden türetilir. Eski test
         * dosyasını koruyup üstüne yazmak, canlıda sonradan değişen launcher ayarlarının
         * teste yansımamasına yol açardı; o zaman test gerçek durumu temsil etmez.
         */
        if (is_file($publicDir . '/metin2torrent.config.xml')) {
            @unlink($publicDir . '/' . self::TEST_CONFIG_FILE);
        }

        $res = self::writeConfigXml($publicDir, self::getBaseUrl(), $version, self::TEST_CONFIG_FILE);

        return [
            'ok' => true,
            'version' => $version,
            'mode' => $res['mode'],
            'path' => $res['path'],
            'url' => rtrim(self::getBaseUrl(), '/') . '/' . self::TEST_CONFIG_FILE,
        ];
    }

    /**
     * Test yapılandırmasını kaldırır (test bittiğinde).
     */
    public static function removeTestConfig(): array
    {
        $path = self::publicDir() . '/' . self::TEST_CONFIG_FILE;
        $existed = is_file($path);
        if ($existed) {
            @unlink($path);
        }
        return ['ok' => true, 'removed' => $existed];
    }

    /**
     * Test yapılandırmasının durumu: hangi sürümü gösteriyor?
     */
    public static function testConfigStatus(): array
    {
        $path = self::publicDir() . '/' . self::TEST_CONFIG_FILE;
        if (!is_file($path)) {
            return ['exists' => false, 'version' => '', 'url' => rtrim(self::getBaseUrl(), '/') . '/' . self::TEST_CONFIG_FILE];
        }
        $xml = (string) file_get_contents($path);
        $version = preg_match('/\bcrcversion\s*=\s*"([^"]*)"/i', $xml, $m) ? $m[1] : '';

        return [
            'exists' => true,
            'version' => $version,
            'url' => rtrim(self::getBaseUrl(), '/') . '/' . self::TEST_CONFIG_FILE,
            'mtime' => (int) @filemtime($path),
        ];
    }

    public static function getBaseUrl(): string
    {
        try {
            $url = (string) Settings::get('autopack_base_url');
            if ($url !== '') {
                return rtrim($url, '/') . '/';
            }
        } catch (\Throwable) {}
        $state = self::getState();
        if (!empty($state['patch_url'])) {
            return rtrim((string) $state['patch_url'], '/') . '/';
        }
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        return "{$proto}://{$host}/";
    }

    public static function getState(): array
    {
        $file = Config::storage(self::STATE_FILE);
        if (is_file($file)) {
            $data = json_decode((string) file_get_contents($file), true);
            if (is_array($data)) {
                return $data;
            }
        }
        return ['active_version' => null, 'last_published_at' => null, 'history' => []];
    }

    public static function saveState(array $state): void
    {
        $file = Config::storage(self::STATE_FILE);
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        file_put_contents($file, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    private static function formatBytes(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return round($bytes / 1073741824, 2) . ' GB';
        }
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 2) . ' MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024, 1) . ' KB';
        }
        return $bytes . ' B';
    }
}
