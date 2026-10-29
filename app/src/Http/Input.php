<?php
declare(strict_types=1);

namespace M2\Http;

/** Typed, validated access to request data. Every method throws ApiError(422) on bad input. */
final class Input
{
    public function __construct(private readonly array $data)
    {
    }

    public static function body(): self
    {
        return new self(Request::body());
    }

    public static function query(): self
    {
        return new self($_GET);
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->data) && $this->data[$key] !== null;
    }

    public function raw(string $key): mixed
    {
        return $this->data[$key] ?? null;
    }

    /** Trimmed single-line string. */
    public function str(string $key, int $min = 0, int $max = 255, ?string $label = null, ?string $default = null): string
    {
        $v = $this->data[$key] ?? $default;
        if ($v === null) {
            $v = '';
        }
        if (!is_string($v) && !is_int($v) && !is_float($v)) {
            throw ApiError::validation($key, ($label ?? $key) . ' geçersiz.');
        }
        $v = trim((string) $v);
        if (preg_match('/[\x00-\x1F\x7F]/u', $v) || !mb_check_encoding($v, 'UTF-8')) {
            throw ApiError::validation($key, ($label ?? $key) . ' geçersiz karakter içeriyor.');
        }
        $len = mb_strlen($v);
        if ($len < $min) {
            throw ApiError::validation($key, $min <= 1 ? ($label ?? $key) . ' gerekli.' : ($label ?? $key) . " en az $min karakter olmalı.");
        }
        if ($len > $max) {
            throw ApiError::validation($key, ($label ?? $key) . " en fazla $max karakter olabilir.");
        }
        return $v;
    }

    public function optStr(string $key, int $min = 0, int $max = 255, ?string $default = null): ?string
    {
        if (!isset($this->data[$key]) || $this->data[$key] === '') {
            return $default;
        }
        return $this->str($key, $min, $max, $key, $default);
    }

    /** Multi-line text (keeps newlines/tabs, normalises CRLF). */
    public function text(string $key, int $max, ?string $label = null, bool $trim = true): string
    {
        $v = $this->data[$key] ?? '';
        if (!is_string($v)) {
            throw ApiError::validation($key, ($label ?? $key) . ' geçersiz.');
        }
        if (!mb_check_encoding($v, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $v)) {
            throw ApiError::validation($key, ($label ?? $key) . ' geçersiz karakter içeriyor.');
        }
        $v = str_replace("\r\n", "\n", $v);
        if ($trim) {
            $v = trim($v);
        }
        if (strlen($v) > $max) {
            throw ApiError::validation($key, ($label ?? $key) . ' çok uzun.');
        }
        return $v;
    }

    /** Raw string that may contain any character (file contents, passwords). */
    public function any(string $key, int $maxBytes, ?string $label = null): string
    {
        $v = $this->data[$key] ?? '';
        if (!is_string($v)) {
            throw ApiError::validation($key, ($label ?? $key) . ' geçersiz.');
        }
        if (strlen($v) > $maxBytes) {
            throw ApiError::validation($key, ($label ?? $key) . ' çok büyük.');
        }
        return $v;
    }

    public function int(string $key, int $min = PHP_INT_MIN, int $max = PHP_INT_MAX, ?string $label = null, ?int $default = null): int
    {
        $v = $this->data[$key] ?? $default;
        if (is_string($v) && preg_match('/^-?\d+$/', trim($v))) {
            $v = (int) trim($v);
        }
        if (!is_int($v)) {
            throw ApiError::validation($key, ($label ?? $key) . ' bir sayı olmalı.');
        }
        if ($v < $min || $v > $max) {
            throw ApiError::validation($key, ($label ?? $key) . " $min ile $max arasında olmalı.");
        }
        return $v;
    }

    public function bool(string $key, bool $default = false): bool
    {
        $v = $this->data[$key] ?? $default;
        return match (true) {
            is_bool($v) => $v,
            $v === 1, $v === '1', $v === 'true', $v === 'on' => true,
            default => false,
        };
    }

    /** @param string[] $allowed */
    public function enum(string $key, array $allowed, ?string $label = null, ?string $default = null): string
    {
        $v = $this->data[$key] ?? $default;
        if (!is_string($v) || !in_array($v, $allowed, true)) {
            throw ApiError::validation($key, ($label ?? $key) . ' geçersiz.');
        }
        return $v;
    }

    /** @return string[] */
    public function strList(string $key, int $maxItems, int $maxLen = 4096): array
    {
        $v = $this->data[$key] ?? [];
        if (!is_array($v) || count($v) > $maxItems) {
            throw ApiError::validation($key, "$key geçersiz.");
        }
        $out = [];
        foreach ($v as $item) {
            if (!is_string($item) || $item === '' || strlen($item) > $maxLen) {
                throw ApiError::validation($key, "$key geçersiz.");
            }
            $out[] = $item;
        }
        return $out;
    }
}
