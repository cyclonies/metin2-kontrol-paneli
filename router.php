<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 *
 * Yalnızca yerel geliştirme sunucusu (php -S) için yönlendirici.
 * .htaccess kuralları burada geçerli olmadığından, erişilebilir yollar
 * aşağıdaki beyaz listeyle sınırlıdır: istek yolundan türetilen hiçbir
 * .php dosyası doğrudan include edilmez.
 */
declare(strict_types=1);

$uri = (string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/');
$uri = '/' . trim(urldecode($uri), '/');

// Gizli klasörler ve dosyalar asla sunulmaz (.htaccess ile aynı davranış).
$firstSegment = strtolower(explode('/', trim($uri, '/'))[0] ?? '');
if (in_array($firstSegment, ['app', 'storage', 'vendor', 'bridge', 'node_modules', 'tests', '.git'], true)
    || str_contains($uri, '..')
    || preg_match('~(^|/)\.(?!well-known/)~', $uri)
) {
    http_response_code(403);
    exit('Forbidden');
}

// AutoPack / Patcher yama dağıtımı (storage/patch/public)
$isPatcherRoot = ($uri === '/metin2torrent.config.xml' || $uri === '/crclist' || $uri === '/index.html' || str_starts_with($uri, '/images/') || str_starts_with($uri, '/css/') || str_starts_with($uri, '/kurallar/') || preg_match('#^/([0-9]+\.[0-9]+.*)#', $uri));
if (str_starts_with($uri, '/patch/') || $isPatcherRoot) {
    if (str_starts_with($uri, '/patch/')) {
        $rel = substr($uri, 7);
    } else {
        $rel = ltrim($uri, '/');
    }
    $patchFile = __DIR__ . '/storage/patch/public/' . $rel;
    if (!is_file($patchFile) && !str_contains($rel, '..')) {
        if (is_file(__DIR__ . '/' . $rel) && !str_ends_with(strtolower($rel), '.php')) {
            $patchFile = __DIR__ . '/' . $rel;
        } elseif (str_starts_with($rel, 'patch/')) {
            $alt = __DIR__ . '/storage/patch/public/' . substr($rel, 6);
            if (is_file($alt)) {
                $patchFile = $alt;
            }
        } else {
            $alt = __DIR__ . '/storage/patch/public/patch/' . $rel;
            if (is_file($alt)) {
                $patchFile = $alt;
            }
        }
    }
    if (!is_file($patchFile) && !str_contains($rel, '..') && ($rel === 'metin2torrent.config.xml' || str_ends_with($rel, '/crclist') || $rel === 'crclist')) {
        try {
            require_once __DIR__ . '/app/bootstrap.php';
            \M2\AutoPack::getStatus();
            $pubDir = \M2\AutoPack::publicDir();
            if (is_file($pubDir . '/' . $rel)) {
                $patchFile = $pubDir . '/' . $rel;
            } elseif (is_file(__DIR__ . '/storage/patch/public/' . $rel)) {
                $patchFile = __DIR__ . '/storage/patch/public/' . $rel;
            }
        } catch (\Throwable) {}
    }

    if (is_file($patchFile) && !str_contains($rel, '..')) {
        $ext = strtolower(pathinfo($patchFile, PATHINFO_EXTENSION));
        $contentType = match ($ext) {
            'xml' => 'text/xml; charset=utf-8',
            'html', 'htm' => 'text/html; charset=utf-8',
            'css' => 'text/css; charset=utf-8',
            'lz' => 'application/octet-stream',
            'txt' => 'text/plain; charset=utf-8',
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'ico' => 'image/x-icon',
            default => 'application/octet-stream',
        };
        header('Content-Type: ' . $contentType);
        header('Content-Length: ' . (string) filesize($patchFile));
        header('Access-Control-Allow-Origin: *');
        header('Cache-Control: no-cache, no-store, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');
        readfile($patchFile);
        return;
    }
}

// Statik dosyalar (assets/…) olduğu gibi sunulur; PHP dosyaları hariç.
if ($uri !== '/' && !str_ends_with(strtolower($uri), '.php')
    && is_file(__DIR__ . $uri) && !is_dir(__DIR__ . $uri)
) {
    return false;
}

// Kısa adresler → panel dosyaları (.htaccess içindeki eşlemenin aynısı).
$routes = [
    '/' => 'index.php',
    '/anasayfa' => 'index.php',
    '/index.php' => 'index.php',
    '/panel' => 'panel.php',
    '/panel.php' => 'panel.php',
    '/kurulum' => 'install.php',
    '/install.php' => 'install.php',
    '/google-giris' => 'auth/google.php',
    '/auth/google.php' => 'auth/google.php',
    '/favicon.ico' => 'assets/img/favicon.ico',
];

if (isset($routes[$uri])) {
    if (str_ends_with($routes[$uri], '.ico')) {
        header('Content-Type: image/x-icon');
        readfile(__DIR__ . '/' . $routes[$uri]);
        return;
    }
    require __DIR__ . '/' . $routes[$uri];
    return;
}

if ($uri === '/api' || str_starts_with($uri, '/api/')) {
    require __DIR__ . '/api/index.php';
    return;
}

// Bilinmeyen adresler: giriş sayfası (dosya sistemine düşülmez).
require __DIR__ . '/index.php';
