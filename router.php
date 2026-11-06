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
