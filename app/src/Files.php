<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;
use M2\Http\Response;
use phpseclib3\Net\SFTP;

/**
 * SFTP file manager. Users who already have the terminal (admin, operator) can browse the whole
 * server — the shell gives them that anyway. Everyone else is kept inside the game root. Paths are
 * normalised lexically and then resolved on the server (realpath), so ".." and symlinks cannot
 * escape the allowed root. Relative paths start at the game root ("home").
 */
final class Files
{
    private const LIST_LIMIT = 5000;

    private string $root;
    private string $home;
    private ?string $rootReal = null;
    private ?array $user = null;

    public const SENSITIVE_PATTERNS = [
        'conf.txt', 'CONFIG', '*.conf', '*.cnf', '.my.cnf', '.m2panel-my.cnf',
        '*pass*', '*.key', '*.pem', 'id_rsa*', '*.env', '.htpasswd',
    ];

    public static function isSensitive(string $path): bool
    {
        $path = str_replace('\\', '/', trim($path));
        if ($path === '/etc' || str_starts_with($path, '/etc/') || $path === '/root' || str_starts_with($path, '/root/')) {
            return true;
        }
        $parts = explode('/', trim($path, '/'));
        if (!empty($parts) && ($parts[0] === 'etc' || $parts[0] === 'root')) {
            return true;
        }
        $base = basename($path);
        $extra = Config::get('files.sensitive_patterns', []);
        $patterns = array_merge(self::SENSITIVE_PATTERNS, is_array($extra) ? $extra : []);
        foreach ($patterns as $pattern) {
            if (fnmatch((string) $pattern, $base, FNM_CASEFOLD)) {
                return true;
            }
        }
        return false;
    }

    public function guardViewer(string $path): void
    {
        if ($this->user !== null && ($this->user['role'] ?? '') === 'viewer' && self::isSensitive($path)) {
            throw new ApiError('İzleyici rolü hassas yapılandırma ve anahtar dosyalarını görüntüleyemez veya indiremez.', 403, 'sensitive_file_restricted');
        }
    }

    public function __construct(private readonly Ssh $ssh, ?array $user = null)
    {
        $this->user = $user;
        $this->home = Profile::get('root', Servers::profile($ssh->server));
        $this->root = $user !== null && Users::can($user, 'terminal') ? '/' : $this->home;
        $ssh->c->disableStatCache();
    }

    public function home(): string
    {
        return $this->home;
    }

    public function root(): string
    {
        return $this->root;
    }

    /** Lexical normalisation + jail check. Relative paths are relative to the root. */
    public function normalize(string $path): string
    {
        $path = trim($path);
        if ($path === '' || $path === '~') {
            return $this->home;
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $path) || strlen($path) > 4096) {
            throw ApiError::validation('path', 'Geçersiz yol.');
        }
        if ($path[0] !== '/') {
            $path = $this->home . '/' . $path;
        }
        $parts = [];
        foreach (explode('/', $path) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $seg;
        }
        $norm = '/' . implode('/', $parts);
        if (!$this->inside($norm, $this->root)) {
            throw new ApiError('Bu konum oyun kök dizininin (' . $this->root . ') dışında. Tüm sunucuya erişim yalnızca terminal yetkisi olan kullanıcılara açıktır.', 403, 'outside_root');
        }
        return $norm;
    }

    /** Also resolves symlinks on the server. Use for anything that reads or writes data. */
    public function guard(string $path, bool $mustExist = true): string
    {
        $norm = $this->normalize($path);
        $sftp = $this->ssh->c;
        $this->rootReal ??= ($sftp->realpath($this->root) ?: $this->root);
        $target = $mustExist ? $norm : dirname($norm);
        $real = $sftp->realpath($target);
        if ($real === false || ($mustExist && !$sftp->file_exists($norm))) {
            throw ApiError::notFound(($mustExist ? 'Dosya veya klasör bulunamadı: ' : 'Hedef klasör bulunamadı: ') . $target);
        }
        if (!$this->inside($real, $this->rootReal) && !$this->inside($real, $this->root)) {
            throw new ApiError('Bu konum bir bağlantı (symlink) üzerinden oyun kök dizininin dışına çıkıyor.', 403, 'outside_root');
        }
        return $norm;
    }

    /** System folders (and the game root itself) that the full-access file manager must never delete. */
    private function protectedPath(string $path): bool
    {
        static $system = ['/bin', '/boot', '/compat', '/dev', '/etc', '/home', '/lib', '/libexec', '/media', '/mnt', '/net', '/proc', '/rescue',
            '/root', '/sbin', '/sys', '/tmp', '/usr', '/var', '/usr/bin', '/usr/home', '/usr/include', '/usr/lib', '/usr/lib32', '/usr/libdata',
            '/usr/libexec', '/usr/local', '/usr/local/bin', '/usr/local/etc', '/usr/local/lib', '/usr/local/include', '/usr/local/libexec',
            '/usr/local/sbin', '/usr/local/share', '/usr/ports', '/usr/sbin', '/usr/share', '/usr/src', '/var/db', '/var/log', '/var/run', '/var/db/mysql'];

        static $criticalPrefixes = [
            '/bin', '/sbin', '/lib', '/libexec', '/boot', '/rescue', '/compat',
            '/dev', '/proc', '/sys', '/usr/bin', '/usr/sbin', '/usr/lib',
            '/usr/libexec', '/usr/share', '/etc/ssh', '/etc/passwd',
            '/etc/master.passwd', '/etc/pf.conf', '/var/db/mysql',
        ];

        $path = rtrim($path, '/') ?: '/';
        if ($path === '/' || in_array($path, $system, true) || $path === rtrim($this->home, '/')) {
            return true;
        }

        foreach ($criticalPrefixes as $crit) {
            $c = rtrim($crit, '/');
            if ($path === $c || str_starts_with($path, $c . '/')) {
                return true;
            }
        }

        return false;
    }

        private function inside(string $path, string $root): bool
    {
        $root = rtrim($root, '/');
        return $path === $root || str_starts_with($path, $root . '/') || $root === '';
    }

    /* ------------------------------------------------------------------ read */

    public function list(string $path): array
    {
        $path = $this->guard($path);
        $sftp = $this->ssh->c;
        if (!$sftp->is_dir($path)) {
            throw ApiError::validation('path', 'Bu bir klasör değil.');
        }
        $raw = $sftp->rawlist($path);
        if ($raw === false) {
            throw new ApiError('Klasör okunamadı (izin yok olabilir): ' . $path, 403, 'list_failed');
        }
        $items = [];
        foreach ($raw as $name => $a) {
            $name = (string) $name;
            if ($name === '.' || $name === '..') {
                continue;
            }
            $type = match ((int) ($a['type'] ?? 0)) {
                NET_SFTP_TYPE_DIRECTORY => 'dir',
                NET_SFTP_TYPE_SYMLINK => 'link',
                default => 'file',
            };
            $linkDir = false;
            if ($type === 'link') {
                $linkDir = (bool) $sftp->is_dir($path . '/' . $name);
            }
            $mode = (int) ($a['mode'] ?? $a['permissions'] ?? 0);
            $items[] = [
                'name' => Text::toUtf8($name)['text'],
                'type' => $type === 'link' ? ($linkDir ? 'dir' : 'file') : $type,
                'link' => $type === 'link',
                'size' => $type === 'dir' || $linkDir ? null : (int) ($a['size'] ?? 0),
                'mtime' => (int) ($a['mtime'] ?? 0),
                'perm' => self::permString($mode, $type === 'dir' || $linkDir),
                'mode' => sprintf('%03o', $mode & 0777),
                'exec' => ($mode & 0111) !== 0 && $type !== 'dir',
            ];
            if (count($items) >= self::LIST_LIMIT) {
                break;
            }
        }
        usort($items, static function (array $x, array $y): int {
            if (($x['type'] === 'dir') !== ($y['type'] === 'dir')) {
                return $x['type'] === 'dir' ? -1 : 1;
            }
            return strnatcasecmp($x['name'], $y['name']);
        });
        return ['path' => $path, 'root' => $this->root, 'home' => $this->home, 'items' => $items, 'truncated' => count($raw) - 2 > self::LIST_LIMIT];
    }

    public function read(string $path, ?string $encoding = null): array
    {
        $path = $this->guard($path);
        $this->guardViewer($path);
        $sftp = $this->ssh->c;
        $stat = $sftp->stat($path);
        if ($stat === false || (int) ($stat['type'] ?? 0) === NET_SFTP_TYPE_DIRECTORY) {
            throw ApiError::validation('path', 'Bu bir dosya değil.');
        }
        $max = (int) Config::get('files.editor_max_bytes', 2 * 1024 * 1024);
        if ((int) $stat['size'] > $max) {
            throw new ApiError('Dosya editörde açılamayacak kadar büyük (' . round($stat['size'] / 1048576, 1) . ' MB). İndirerek açabilirsiniz.', 413, 'file_too_large');
        }
        $data = $sftp->get($path);
        if ($data === false) {
            throw new ApiError('Dosya okunamadı (izin yok olabilir).', 403, 'read_failed');
        }
        if (Text::isBinary($data)) {
            throw new ApiError('Bu bir binary dosya; editörde açılamaz. İndirerek kullanabilirsiniz.', 415, 'binary_file');
        }
        $eol = str_contains($data, "\r\n") ? 'crlf' : 'lf';
        $t = Text::toUtf8($data, $encoding);
        return [
            'path' => $path,
            'content' => str_replace("\r\n", "\n", $t['text']),
            'encoding' => $t['encoding'],
            'bom' => $t['bom'],
            'eol' => $eol,
            'size' => (int) $stat['size'],
            'mtime' => (int) ($stat['mtime'] ?? 0),
            'writable' => true,
        ];
    }

    /* ------------------------------------------------------------------ write */

    /**
     * @param int|null $expectedMtime when given and the file changed meanwhile → 409, nothing written
     */
    /**
     * Saklanan bir sürümü bayt bayt geri yazar.
     *
     * write() yolundan geçmez: orada satır sonu ve karakter kodlaması dönüştürülür, bu da
     * Windows'ta yazılmış (CRLF) ya da UTF-8 olmayan bir conf dosyasını sessizce bozardı.
     * Geri yükleme, dosyayı eskiden neyse tam olarak o hâle döndürmek zorundadır.
     *
     * @return array{path: string, size: int, mtime: int}
     */
    public function restoreBytes(string $path, string $data, array $actor = []): array
    {
        $sftp = $this->ssh->c;
        $path = $this->guard($path, false);
        $this->guardViewer($path);

        // Şu anki hâli de sakla: geri alma da geri alınabilir olsun.
        try {
            $before = $sftp->get($path);
            if (is_string($before)) {
                FileHistory::snapshot($this->ssh->server, $path, $before, $actor ?: ($this->user ?? []), 'restore');
            }
        } catch (\Throwable) {
        }

        if (!$this->ssh->putAtomic($path, $data)) {
            throw new ApiError('Dosya yazılamadı (izin yok olabilir).', 403, 'write_failed');
        }

        $stat = $sftp->stat($path);
        return ['path' => $path, 'size' => strlen($data), 'mtime' => (int) ($stat['mtime'] ?? time())];
    }

    public function write(string $path, string $content, string $encoding, string $eol, bool $bom, ?int $expectedMtime, bool $create = false): array
    {
        $sftp = $this->ssh->c;
        $path = $create ? $this->guard($path, false) : $this->guard($path);
        if ($create) {
            if ($sftp->file_exists($path)) {
                throw new ApiError('Bu adda bir dosya zaten var.', 409, 'exists');
            }
            $this->validName(basename($path));
        } elseif ($expectedMtime !== null) {
            $stat = $sftp->stat($path);
            if ($stat !== false && (int) ($stat['mtime'] ?? 0) !== $expectedMtime) {
                throw new ApiError('Dosya siz düzenlerken başka biri tarafından değiştirilmiş. Kaydetmek değişikliklerin üzerine yazar.', 409, 'modified', ['mtime' => (int) $stat['mtime']]);
            }
        }
        /*
         * Değişiklik yazılmadan önce dosyanın o anki hâli saklanır. Böylece bir ayarı yanlış
         * değiştirdiğinde eski sürüme dönebiliyorsun; denetim günlüğü yalnızca "değiştirildi"
         * diyor, neyin neye döndüğünü söylemiyor.
         */
        if (!$create) {
            try {
                $before = $sftp->get($path);
                if (is_string($before)) {
                    FileHistory::snapshot($this->ssh->server, $path, $before, $this->user ?? [], 'write');
                }
            } catch (\Throwable) {
                // Geçmiş en iyi çaba ile tutulur: alınamazsa kaydetmeyi engellemez.
            }
        }

        $text = str_replace("\r\n", "\n", $content);
        if ($eol === 'crlf') {
            $text = str_replace("\n", "\r\n", $text);
        }
        $data = Text::fromUtf8($text, $encoding, $bom);
        $ok = $create ? $sftp->put($path, $data) !== false : $this->ssh->putAtomic($path, $data);
        if (!$ok) {
            throw new ApiError('Dosya yazılamadı (izin yok olabilir).', 403, 'write_failed');
        }
        $stat = $sftp->stat($path);
        return ['path' => $path, 'size' => strlen($data), 'mtime' => (int) ($stat['mtime'] ?? time())];
    }

    public function mkdir(string $dir, string $name): string
    {
        $this->validName($name);
        $dir = $this->guard($dir);
        $path = $this->normalize($dir . '/' . $name);
        if ($this->ssh->c->file_exists($path)) {
            throw new ApiError('Bu adda bir dosya veya klasör zaten var.', 409, 'exists');
        }
        if (!$this->ssh->c->mkdir($path, 0755)) {
            throw new ApiError('Klasör oluşturulamadı (izin yok olabilir).', 403, 'mkdir_failed');
        }
        return $path;
    }

    public function rename(string $from, string $newName): string
    {
        $this->validName($newName);
        $from = $this->guard($from);
        if ($from === $this->root || $this->protectedPath($from)) {
            throw ApiError::validation('path', 'Bu klasör sistem için gerekli; yeniden adlandırılamaz.');
        }
        $to = $this->normalize(dirname($from) . '/' . $newName);
        if ($this->ssh->c->file_exists($to)) {
            throw new ApiError('Bu adda bir dosya veya klasör zaten var.', 409, 'exists');
        }
        if (!$this->ssh->c->rename($from, $to)) {
            throw new ApiError('Yeniden adlandırılamadı (izin yok olabilir).', 403, 'rename_failed');
        }
        return $to;
    }

    public function chmod(string $path, string $mode): string
    {
        if (!preg_match('/^[0-7]{3,4}$/', $mode)) {
            throw ApiError::validation('mode', '3 veya 4 haneli oktal bir değer girin (ör. 755).');
        }
        $isAdmin = ($this->user !== null && ($this->user['role'] ?? '') === 'admin');
        if (strlen($mode) === 4 && !$isAdmin) {
            throw new ApiError('4 basamaklı özel izinler (setuid/setgid/sticky bit) yalnızca yönetici (admin) tarafından verilebilir. Lütfen 3 basamaklı izin girin (ör. 755).', 403, 'admin_required');
        }
        $path = $this->guard($path);
        if ($this->ssh->c->chmod(octdec($mode), $path) === false) {
            throw new ApiError('İzinler değiştirilemedi (dosyanın sahibi olmayabilirsiniz).', 403, 'chmod_failed');
        }
        return $path;
    }

    /** @return array{deleted: string[], failed: array<int, array{path: string, error: string}>} */
    public function delete(array $paths): array
    {
        $deleted = [];
        $failed = [];
        foreach ($paths as $p) {
            try {
                $path = $this->guard($p);
                if ($path === $this->root || $this->protectedPath($path)) {
                    throw ApiError::validation('paths', 'Bu klasör sistem veya oyun için gerekli; silinemez.');
                }
                if (!$this->ssh->c->delete($path, true)) {
                    throw new ApiError('Silinemedi (izin yok olabilir).', 403, 'delete_failed');
                }
                $deleted[] = $path;
            } catch (ApiError $e) {
                $failed[] = ['path' => $p, 'error' => $e->getMessage()];
            }
        }
        return ['deleted' => $deleted, 'failed' => $failed];
    }

    /* ------------------------------------------------------------------ transfer */

    /**
     * Chunked upload: chunks are appended to a local temp file, the last one pushes it over SFTP.
     * This avoids PHP's upload_max_filesize and lets the browser show real progress.
     */
    public function uploadChunk(int $userId, string $uploadId, string $dir, string $name, int $index, int $total, bool $overwrite, array $file): array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{16,64}$/', $uploadId)) {
            throw ApiError::validation('upload_id', 'Geçersiz yükleme.');
        }
        $this->validName($name);
        if ($index < 0 || $total < 1 || $index >= $total || $total > 100000) {
            throw ApiError::validation('index', 'Geçersiz parça.');
        }
        if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
            throw new ApiError('Dosya parçası alınamadı. Tekrar deneyin.', 400, 'chunk_missing');
        }
        $tmp = Config::storage("tmp/up_{$userId}_{$uploadId}.part");
        $meta = $tmp . '.json';
        // Retries after a dropped connection (Cloudflare, mobile network) must be harmless:
        $doneFile = $tmp . '.done';
        if ($index === $total - 1 && is_file($doneFile)) {
            return (array) json_decode((string) file_get_contents($doneFile), true); // finished meanwhile
        }
        $m = is_file($meta) ? json_decode((string) file_get_contents($meta), true) : null;
        if (is_array($m) && !empty($m['finishing']) && $index === $total - 1) {
            return ['done' => false, 'finishing' => true]; // first request is still copying to the server
        }
        if (is_array($m) && (int) $m['next'] === $index + 1 && (int) $m['total'] === $total && $index >= 0) {
            return ['done' => false, 'received' => $index + 1, 'repeated' => true]; // this chunk already arrived
        }
        if ($index === 0) {
            $dir = $this->guard($dir);
            $remote = $this->normalize($dir . '/' . $name);
            if (!$overwrite && $this->ssh->c->file_exists($remote)) {
                throw new ApiError("“{$name}” bu klasörde zaten var.", 409, 'exists', ['name' => $name]);
            }
            $m = ['remote' => $remote, 'next' => 0, 'total' => $total];
            file_put_contents($meta, json_encode($m), LOCK_EX);
            @unlink($tmp);
        }
        if (!is_array($m) || (int) $m['next'] !== $index || (int) $m['total'] !== $total) {
            throw new ApiError('Yükleme sırası bozuldu. Dosyayı yeniden yükleyin.', 409, 'upload_order');
        }
        $in = fopen((string) $file['tmp_name'], 'rb');
        $out = fopen($tmp, 'ab');
        if ($in === false || $out === false) {
            throw new ApiError('Geçici dosya yazılamadı.', 500, 'tmp_write');
        }
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);

        if ($index < $total - 1) {
            $m['next'] = $index + 1;
            file_put_contents($meta, json_encode($m), LOCK_EX);
            return ['done' => false, 'received' => $index + 1];
        }
        $remote = (string) $m['remote'];
        $this->guard(dirname($remote));
        $m['finishing'] = true;
        file_put_contents($meta, json_encode($m), LOCK_EX);
        // copied under a temporary name, then renamed: the target is never left half written
        $part = dirname($remote) . '/.' . basename($remote) . '.m2p-upload';
        $ok = false;
        try {
            $ok = $this->ssh->c->put($part, $tmp, SFTP::SOURCE_LOCAL_FILE);
            if ($ok) {
                $r = $this->ssh->run('mv -f ' . Ssh::q($part) . ' ' . Ssh::q($remote) . ' && echo OK', 30);
                $ok = trim($r['out']) === 'OK';
            }
        } catch (\Throwable $e) {
            $ok = false;
            throw $e;
        } finally {
            if (!$ok) {
                try {
                    $this->ssh->c->delete($part);
                } catch (\Throwable) {
                    // Ignore cleanup error
                }
            }
            @unlink($tmp);
            @unlink($meta);
        }
        if (!$ok) {
            throw new ApiError('Dosya sunucuya yazılamadı (izin veya disk alanı).', 403, 'upload_failed');
        }
        $result = ['done' => true, 'path' => $remote, 'size' => (int) $this->ssh->c->filesize($remote)];
        file_put_contents($doneFile, json_encode($result)); // answer for a retried last chunk
        Storage::cleanTmp();
        return $result;
    }

    public function download(string $path): never
    {
        $path = $this->guard($path);
        $this->guardViewer($path);
        $sftp = $this->ssh->c;
        $stat = $sftp->stat($path);
        if ($stat === false || (int) ($stat['type'] ?? 0) === NET_SFTP_TYPE_DIRECTORY) {
            throw ApiError::validation('path', 'Klasörler indirilemez; terminalden arşivleyip (tar) indirin.');
        }
        @set_time_limit(0);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        $name = basename($path);
        $ascii = preg_replace('/[^A-Za-z0-9._-]/', '_', $name);
        Response::securityHeaders();
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . (int) $stat['size']);
        header("Content-Disposition: attachment; filename=\"$ascii\"; filename*=UTF-8''" . rawurlencode($name));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        // A callback streams each chunk straight to the browser (php://output cannot be fstat'ed).
        $sftp->get($path, static function (string $chunk): void {
            echo $chunk;
            flush();
        });
        exit;
    }

    private function validName(string $name): void
    {
        if ($name === '' || $name === '.' || $name === '..' || str_contains($name, '/') || strlen($name) > 255
            || preg_match('/[\x00-\x1F\x7F]/', $name)) {
            throw ApiError::validation('name', 'Geçersiz dosya adı.');
        }
    }

    private static function permString(int $mode, bool $dir): string
    {
        $s = $dir ? 'd' : '-';
        foreach ([6, 3, 0] as $shift) {
            $b = ($mode >> $shift) & 7;
            $s .= ($b & 4 ? 'r' : '-') . ($b & 2 ? 'w' : '-') . ($b & 1 ? 'x' : '-');
        }
        return $s;
    }
}
