<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

/*
 * Google sign-in: without parameters it redirects to Google; Google redirects back here with
 * ?code&state. Register this exact address in Google Cloud as an "Authorized redirect URI".
 */

use M2\Api;
use M2\GoogleOAuth;
use M2\Http\ApiError;
use M2\Http\Request;
use M2\Http\Response;
use M2\Installer;
use M2\Session;

require dirname(__DIR__) . '/app/bootstrap.php';

Response::securityHeaders();
header('Cache-Control: no-store');
$base = Request::basePath();

if (!Installer::installed()) {
    Response::redirect(M2\Url::path('install'));
}
try {
    Api::checkIp();
} catch (ApiError $e) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit($e->getMessage());
}

Session::start();
try {
    if (isset($_GET['code']) || isset($_GET['error'])) {
        $result = GoogleOAuth::handleCallback($_GET);
        Response::redirect($result['next'] === 'totp' ? M2\Url::path('home', 'step=2fa') : M2\Url::path('panel'));
    }
    Response::redirect(GoogleOAuth::authorizationUrl());
} catch (ApiError $e) {
    Session::set('flash_error', $e->getMessage());
    Response::redirect(M2\Url::path('home'));
} catch (Throwable $e) {
    error_log('[google] ' . $e->getMessage());
    Session::set('flash_error', 'Google ile giriş sırasında beklenmeyen bir hata oluştu.');
    Response::redirect(M2\Url::path('home'));
}
