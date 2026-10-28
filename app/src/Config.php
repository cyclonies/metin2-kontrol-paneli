<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

final class Config
{
    private static array $values = [];

    public static function load(string ...$files): void
    {
        foreach ($files as $file) {
            if (is_file($file)) {
                $data = require $file;
                if (is_array($data)) {
                    self::$values = array_replace_recursive(self::$values, $data);
                }
            }
        }
    }

    /** Dot notation: Config::get('ssh.exec_timeout') */
    public static function get(string $key, mixed $default = null): mixed
    {
        $value = self::$values;
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }
        return $value;
    }

    public static function set(string $key, mixed $val): void
    {
        $keys = explode('.', $key);
        $target = &self::$values;
        while (count($keys) > 1) {
            $part = array_shift($keys);
            if (!isset($target[$part]) || !is_array($target[$part])) {
                $target[$part] = [];
            }
            $target = &$target[$part];
        }
        $target[array_shift($keys)] = $val;
    }

    public static function storage(string $relative = ''): string
    {
        $base = rtrim(str_replace('\\', '/', (string) self::get('storage_path')), '/');
        $full = $relative === '' ? $base : $base . '/' . ltrim($relative, '/');
        if ($relative !== '') {
            $dir = dirname($full);
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
        }
        return $full;
    }
}
