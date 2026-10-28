<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;

/** Incremental log reading over SFTP: the browser polls with the byte offset it has seen. */
final class Logs
{
    public const FILES = ['syserr', 'syslog'];
    private const FIRST_READ = 64 * 1024;
    private const MAX_READ = 256 * 1024;
    private const MAX_LINES = 2000;

    /** Log path for a service from the profile — the browser never sends a free path. */
    public static function path(array $server, string $service, string $file): string
    {
        if (!in_array($file, self::FILES, true)) {
            throw ApiError::validation('file', 'Geçersiz log dosyası.');
        }
        foreach (Profile::cores(Servers::profile($server)) as $c) {
            if ($c['name'] === $service) {
                return $c['path'] . '/' . $file;
            }
        }
        throw ApiError::notFound('Servis bulunamadı.');
    }

    public static function read(Ssh $ssh, string $path, ?int $offset, string $file): array
    {
        $sftp = $ssh->c;
        $sftp->disableStatCache();
        $size = $sftp->filesize($path);
        if ($size === false) {
            throw new ApiError("Log dosyası bulunamadı: $path", 404, 'log_missing');
        }
        $reset = $offset === null || $offset > $size; // first read, or the file was truncated/rotated
        if ($reset) {
            $start = max(0, $size - self::FIRST_READ);
        } else {
            $start = max($offset, $size - self::MAX_READ);
        }
        $len = $size - $start;
        $data = $len > 0 ? $sftp->get($path, false, $start, $len) : '';
        if ($data === false) {
            throw new ApiError('Log dosyası okunamadı (izin yok olabilir).', 403, 'log_read');
        }

        $bufStart = $start;
        if ($start > 0 && ($reset || $start !== $offset)) {
            $nl = strpos($data, "\n");
            $cut = $nl === false ? strlen($data) : $nl + 1;   // skip the partial first line
            $data = (string) substr($data, $cut);
            $bufStart += $cut;
        }
        $lastNl = strrpos($data, "\n");
        if ($lastNl === false) {
            // no complete line yet; a single huge line without newline is taken as is
            $complete = strlen($data) >= self::MAX_READ ? $data : '';
            $newOffset = $bufStart + strlen($complete);
        } else {
            $complete = substr($data, 0, $lastNl);
            $newOffset = $bufStart + $lastNl + 1;
        }

        $lines = [];
        if ($complete !== '') {
            $text = Text::toUtf8($complete)['text'];
            foreach (explode("\n", str_replace("\r", '', $text)) as $line) {
                if ($line === '') {
                    continue;
                }
                $lines[] = ['lvl' => self::level($line, $file), 'text' => mb_substr($line, 0, 4000)];
            }
            if (count($lines) > self::MAX_LINES) {
                $lines = array_slice($lines, -self::MAX_LINES);
            }
        }
        return ['path' => $path, 'size' => $size, 'offset' => $newOffset, 'reset' => $reset, 'lines' => $lines];
    }

    public static function sources(): array
    {
        return [
            'local' => [
                ['key' => 'php_error', 'name' => 'PHP Hata Günlüğü (php-error.log)', 'path' => Config::storage('logs/php-error.log')],
                ['key' => 'security', 'name' => 'Güvenlik Olay Günlüğü (security.log)', 'path' => Config::storage('logs/security.log')],
                ['key' => 'worker', 'name' => 'Worker Arka Plan Günlüğü (worker.log)', 'path' => Config::storage('logs/worker.log')],
            ],
            'remote' => [
                ['key' => 'syserr', 'name' => 'Metin2 Çekirdek Hata Logu (syserr)'],
                ['key' => 'syslog', 'name' => 'Metin2 Sistem Logu (syslog)'],
            ],
        ];
    }

    /** Incremental log reading for local panel files using bounded chunk offsets. */
    public static function readLocal(string $fileKey, ?int $offset = null, int $maxBytes = self::MAX_READ): array
    {
        $map = [
            'php_error' => Config::storage('logs/php-error.log'),
            'security' => Config::storage('logs/security.log'),
            'worker' => Config::storage('logs/worker.log'),
        ];

        if (!isset($map[$fileKey])) {
            throw ApiError::validation('source', 'Geçersiz yerel log kaynağı.');
        }

        $path = $map[$fileKey];
        if (!file_exists($path)) {
            return [
                'path' => $path,
                'size' => 0,
                'offset' => 0,
                'reset' => true,
                'lines' => [],
            ];
        }

        $size = (int) @filesize($path);
        $reset = $offset === null || $offset > $size;
        if ($reset) {
            $start = max(0, $size - self::FIRST_READ);
        } else {
            $start = max($offset, $size - $maxBytes);
        }

        $len = $size - $start;
        $data = '';
        if ($len > 0) {
            $fp = @fopen($path, 'rb');
            if ($fp !== false) {
                if ($start > 0) {
                    fseek($fp, $start);
                }
                $data = (string) fread($fp, min($len, $maxBytes));
                fclose($fp);
            }
        }

        $bufStart = $start;
        if ($start > 0 && ($reset || $start !== $offset)) {
            $nl = strpos($data, "\n");
            $cut = $nl === false ? strlen($data) : $nl + 1;
            $data = (string) substr($data, $cut);
            $bufStart += $cut;
        }

        $lastNl = strrpos($data, "\n");
        if ($lastNl === false) {
            $complete = strlen($data) >= $maxBytes ? $data : '';
            $newOffset = $bufStart + strlen($complete);
        } else {
            $complete = substr($data, 0, $lastNl);
            $newOffset = $bufStart + $lastNl + 1;
        }

        $lines = [];
        if ($complete !== '') {
            $text = Text::toUtf8($complete)['text'];
            foreach (explode("\n", str_replace("\r", '', $text)) as $line) {
                if ($line === '') {
                    continue;
                }
                $lines[] = [
                    'lvl' => self::level($line, $fileKey),
                    'text' => mb_substr($line, 0, 4000),
                ];
            }
            if (count($lines) > self::MAX_LINES) {
                $lines = array_slice($lines, -self::MAX_LINES);
            }
        }

        return [
            'path' => $path,
            'size' => $size,
            'offset' => $newOffset,
            'reset' => $reset,
            'lines' => $lines,
        ];
    }

    /**
     * Filters log lines by level, search keyword, and optional timestamp boundaries.
     */
    public static function filterLines(array $lines, array $filters = []): array
    {
        $level = !empty($filters['level']) ? strtoupper(trim((string) $filters['level'])) : null;
        $search = !empty($filters['search']) ? trim((string) $filters['search']) : null;
        if ($search === null && !empty($filters['query'])) {
            $search = trim((string) $filters['query']);
        }
        $since = !empty($filters['since']) ? (string) $filters['since'] : null;
        $until = !empty($filters['until']) ? (string) $filters['until'] : null;

        if ($level === null && $search === null && $since === null && $until === null) {
            return $lines;
        }

        return array_values(array_filter($lines, static function (array $l) use ($level, $search, $since, $until) {
            if ($level !== null && ($l['lvl'] ?? '') !== $level) {
                return false;
            }
            if ($search !== null && stripos((string) ($l['text'] ?? ''), $search) === false) {
                return false;
            }
            if ($since !== null || $until !== null) {
                if (preg_match('/(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2})/', (string) ($l['text'] ?? ''), $m)) {
                    $ts = strtotime($m[1]);
                    if ($since !== null && $ts < strtotime($since)) {
                        return false;
                    }
                    if ($until !== null && $ts > strtotime($until)) {
                        return false;
                    }
                }
            }
            return true;
        }));
    }

    /**
     * Mask sensitive data (passwords, keys, tokens, optional IP and emails) in text.
     */
    public static function mask(string $text, bool $maskIps = false, bool $maskEmails = false): string
    {
        return Ai::maskForAi($text, $maskIps, $maskEmails);
    }

    public static function clear(Ssh $ssh, string $path): void
    {
        if (!$ssh->c->file_exists($path)) {
            throw new ApiError("Log dosyası bulunamadı: $path", 404, 'log_missing');
        }
        if ($ssh->c->put($path, '') === false) {
            throw new ApiError('Log dosyası temizlenemedi (izin yok olabilir).', 403, 'log_clear');
        }
    }

    private static function level(string $line, string $file): string
    {
        if (preg_match('/\b(SYSERR|ERROR|FATAL|CRITICAL|core dumped|Segmentation)\b/i', $line)) {
            return 'ERROR';
        }
        if (preg_match('/\bWARN(ING)?\b/i', $line)) {
            return 'WARN';
        }
        return $file === 'syserr' ? 'ERROR' : 'INFO';
    }
}
