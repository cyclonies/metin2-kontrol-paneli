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
