<?php
declare(strict_types=1);

namespace M2\Http;

use M2\Config;

final class Request
{
    private static ?array $body = null;

    public static function method(): string
    {
        return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    }

    /**
     * Gerçek istemci IP'si. Proxy başlıkları (X-Forwarded-For, CF-Connecting-IP…) yalnızca
     * istek GERÇEKTEN güvenilen bir proxy'den geldiğinde okunur; aksi halde herkes bu başlığı
     * ekleyip IP izin listesini ve giriş deneme sınırını atlatabilirdi.
     */
    public static function ip(): string
    {
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
        if (self::fromTrustedProxy($remote)) {
            $customHeader = Config::get('trust_proxy_header');
            if (is_string($customHeader) && $customHeader !== '') {
                $val = trim((string) self::header($customHeader));
                if (filter_var($val, FILTER_VALIDATE_IP)) {
                    return $val;
                }
            }
            if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
                $cf = trim((string) $_SERVER['HTTP_CF_CONNECTING_IP']);
                if (filter_var($cf, FILTER_VALIDATE_IP)) {
                    return $cf;
                }
            }
            if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
                $parts = array_map('trim', explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR']));
                for ($i = count($parts) - 1; $i >= 0; $i--) {
                    if (filter_var($parts[$i], FILTER_VALIDATE_IP)) {
                        return $parts[$i];
                    }
                }
            }
        }
        return $remote;
    }

    /**
     * trust_proxy açık VE isteği gönderen adres trust_proxy_ips listesindeyse true.
     * Liste boş bırakılırsa yalnızca loopback / özel ağ adresleri (aynı makinedeki veya
     * LAN'daki ters proxy) güvenilir sayılır. Cloudflare gibi bir servisin arkasındaysanız
     * kendi IP aralıklarını config'teki trust_proxy_ips listesine ekleyin.
     */
    private static function fromTrustedProxy(string $remote): bool
    {
        if (!Config::get('trust_proxy')) {
            return false;
        }
        $configured = Config::get('trust_proxy_ips', []);
        $entries = is_array($configured) ? array_values(array_filter($configured, 'is_string')) : [];
        if (!$entries) {
            $entries = ['127.0.0.0/8', '::1/128', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', 'fc00::/7'];
        }
        foreach ($entries as $entry) {
            if (\M2\IpRules::matches($remote, $entry)) {
                return true;
            }
        }
        return false;
    }

    public static function isHttps(): bool
    {
        $configured = Config::get('base_url');
        if (is_string($configured) && str_starts_with($configured, 'https://')) {
            return true;
        }
        if (self::fromTrustedProxy((string) ($_SERVER['REMOTE_ADDR'] ?? ''))) {
            $proto = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
            $cfVisitor = (string) ($_SERVER['HTTP_CF_VISITOR'] ?? '');
            if ($proto === 'https'
                || str_contains($cfVisitor, '"scheme":"https"')
                || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_SSL'] ?? '')) === 'on'
                || strtolower((string) ($_SERVER['HTTP_FRONT_END_HTTPS'] ?? '')) === 'on'
            ) {
                return true;
            }
        }
        return (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
    }

    public static function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        $v = $_SERVER[$key] ?? null;
        return is_string($v) ? $v : null;
    }

    public static function host(): string
    {
        $host = (string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost');
        // Host header is client controlled: allow only hostname[:port] characters.
        return preg_match('/^[A-Za-z0-9.\-\[\]:]+$/', $host) ? $host : 'localhost';
    }

    /** URL path of the panel folder, e.g. "/ftp" or "" when installed at the web root. */
    public static function basePath(): string
    {
        $configured = Config::get('base_url');
        if (is_string($configured) && $configured !== '') {
            return rtrim((string) parse_url($configured, PHP_URL_PATH), '/');
        }
        $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
        $dir = rtrim(dirname($script), '/');
        foreach (['/api', '/auth'] as $sub) {
            if (str_ends_with($dir, $sub)) {
                $dir = substr($dir, 0, -strlen($sub));
            }
        }
        return $dir === '.' ? '' : $dir;
    }

    public static function baseUrl(): string
    {
        $configured = Config::get('base_url');
        if (is_string($configured) && $configured !== '') {
            return rtrim($configured, '/');
        }
        return (self::isHttps() ? 'https' : 'http') . '://' . self::host() . self::basePath();
    }

    /** JSON body (or form fields for multipart uploads). */
    public static function body(): array
    {
        if (self::$body !== null) {
            return self::$body;
        }
        $type = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
        if (str_contains($type, 'application/json')) {
            $raw = file_get_contents('php://input');
            if ($raw === '' || $raw === false) {
                return self::$body = [];
            }
            $data = json_decode($raw, true);
            if (!is_array($data)) {
                throw new ApiError('İstek gövdesi geçerli JSON değil.', 400, 'invalid_json');
            }
            return self::$body = $data;
        }
        return self::$body = $_POST;
    }

    public static function query(string $key, mixed $default = null): mixed
    {
        return $_GET[$key] ?? $default;
    }

    public static function userAgent(): string
    {
        return mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 300);
    }
}
