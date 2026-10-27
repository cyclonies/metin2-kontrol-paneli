<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;

/** Metin2 files are often Windows-1254 (Turkish) or CP949 (Korean) instead of UTF-8. */
final class Text
{
    /** API name => mbstring name */
    public const ENCODINGS = [
        'utf-8' => 'UTF-8',
        'windows-1254' => 'Windows-1254',
        'cp949' => 'UHC',
        'iso-8859-9' => 'ISO-8859-9',
    ];

    /** @return array{text: string, encoding: string, bom: bool} */
    public static function toUtf8(string $data, ?string $encoding = null): array
    {
        $bom = str_starts_with($data, "\xEF\xBB\xBF");
        if ($bom) {
            $data = substr($data, 3);
        }
        if ($encoding === null || !isset(self::ENCODINGS[$encoding])) {
            $encoding = ($bom || mb_check_encoding($data, 'UTF-8')) ? 'utf-8' : 'windows-1254';
        }
        $text = $encoding === 'utf-8'
            ? mb_scrub($data, 'UTF-8')
            : mb_convert_encoding($data, 'UTF-8', self::ENCODINGS[$encoding]);
        return ['text' => $text, 'encoding' => $encoding, 'bom' => $bom];
    }

    /** Refuses to silently replace characters the target encoding cannot hold. */
    public static function fromUtf8(string $text, string $encoding, bool $bom = false): string
    {
        if (!isset(self::ENCODINGS[$encoding])) {
            throw ApiError::validation('encoding', 'Desteklenmeyen karakter kodlaması.');
        }
        if ($encoding === 'utf-8') {
            return ($bom ? "\xEF\xBB\xBF" : '') . $text;
        }
        $converted = mb_convert_encoding($text, self::ENCODINGS[$encoding], 'UTF-8');
        if (mb_convert_encoding($converted, 'UTF-8', self::ENCODINGS[$encoding]) !== $text) {
            throw ApiError::validation('content', "Dosya $encoding kodlamasında; bu kodlamada olmayan karakterler eklediniz (ör. emoji veya başka dil harfleri).");
        }
        return $converted;
    }

    public static function isBinary(string $data): bool
    {
        return str_contains(substr($data, 0, 8192), "\0");
    }
}
