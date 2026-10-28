<?php
declare(strict_types=1);

$uri = urldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/');

// Serve existing static files as-is
if ($uri !== '/' && file_exists(__DIR__ . $uri) && !is_dir(__DIR__ . $uri)) {
    return false;
}

// Pretty routing matching .htaccess
if ($uri === '/' || $uri === '/anasayfa') {
    require __DIR__ . '/index.php';
    return;
}

if ($uri === '/panel') {
    require __DIR__ . '/panel.php';
    return;
}

if ($uri === '/kurulum') {
    require __DIR__ . '/install.php';
    return;
}

if (str_starts_with($uri, '/api')) {
    require __DIR__ . '/api/index.php';
    return;
}

if (file_exists(__DIR__ . $uri . '.php')) {
    require __DIR__ . $uri . '.php';
    return;
}

// Default fallback
require __DIR__ . '/index.php';
