<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;
use M2\Http\Request;

/**
 * "Google ile giriş" — OpenID Connect authorization code flow with PKCE, state and nonce.
 * Only existing panel users can sign in: the Google e-mail must match a user's e-mail
 * (the account is then linked by Google's stable subject id). Nobody can self-register.
 */
final class GoogleOAuth
{
    private const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const ISSUERS = ['accounts.google.com', 'https://accounts.google.com'];
    private const FLOW_TTL = 600;

    public static function redirectUri(): string
    {
        return Request::baseUrl() . '/' . Url::to('google');
    }

    public static function authorizationUrl(): string
    {
        if (!Settings::googleReady()) {
            throw new ApiError('Google ile giriş etkin değil.', 400, 'google_disabled');
        }
        $state = Crypto::token(24);
        $nonce = Crypto::token(24);
        $verifier = Crypto::token(48);
        Session::set('google_flow', ['state' => $state, 'nonce' => $nonce, 'verifier' => $verifier, 'at' => time()]);

        return self::AUTH_URL . '?' . http_build_query([
            'client_id' => Settings::get('google_client_id'),
            'redirect_uri' => self::redirectUri(),
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => Crypto::b64url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
            'access_type' => 'online',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Validates the callback and returns ['next' => 'done'|'totp'].
     * Throws ApiError with a user-facing message on any problem.
     */
    public static function handleCallback(array $query): array
    {
        $flow = Session::get('google_flow');
        Session::forget('google_flow');

        if (isset($query['error'])) {
            throw new ApiError($query['error'] === 'access_denied' ? 'Google girişi iptal edildi.' : 'Google girişi başarısız oldu.', 400, 'google_error');
        }
        if (!is_array($flow) || time() - (int) $flow['at'] > self::FLOW_TTL) {
            throw new ApiError('Google giriş isteğinin süresi doldu. Tekrar deneyin.', 400, 'google_expired');
        }
        $state = is_string($query['state'] ?? null) ? $query['state'] : '';
        $code = is_string($query['code'] ?? null) ? $query['code'] : '';
        if ($state === '' || !hash_equals((string) $flow['state'], $state) || $code === '') {
            throw new ApiError('Google giriş isteği doğrulanamadı. Tekrar deneyin.', 400, 'google_state');
        }

        $tokens = self::exchange($code, (string) $flow['verifier']);
        $claims = self::claims((string) ($tokens['id_token'] ?? ''), (string) $flow['nonce']);

        $sub = (string) $claims['sub'];
        $email = mb_strtolower((string) $claims['email']);
        $user = Db::one('SELECT * FROM users WHERE google_sub = ?', [$sub]);
        if ($user === null) {
            $user = Db::one('SELECT * FROM users WHERE email = ? AND google_sub IS NULL', [$email]);
            if ($user === null) {
                Audit::log('auth.google_unknown', null, $email);
                throw new ApiError("$email adresi panelde kayıtlı değil. Yöneticinizden bu e-posta ile kullanıcı oluşturmasını isteyin.", 403, 'google_no_account');
            }
            Db::exec('UPDATE users SET google_sub = ?, updated_at = ? WHERE id = ?', [$sub, time(), $user['id']]);
            Audit::log('auth.google_linked', $user, $email);
            $user = Users::find((int) $user['id']);
        }
        if (!(bool) $user['is_active']) {
            throw new ApiError('Hesabınız devre dışı bırakılmış. Yöneticinizle iletişime geçin.', 403, 'inactive');
        }
        if ($user['locked_until'] !== null && (int) $user['locked_until'] > time()) {
            throw new ApiError('Hesap geçici olarak kilitli. Biraz sonra tekrar deneyin.', 423, 'locked');
        }
        return Auth::afterPrimaryFactor($user, 'google');
    }

    private static function exchange(string $code, string $verifier): array
    {
        $ch = curl_init(self::TOKEN_URL);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'code' => $code,
                'client_id' => Settings::get('google_client_id'),
                'client_secret' => Settings::get('google_client_secret'),
                'redirect_uri' => self::redirectUri(),
                'grant_type' => 'authorization_code',
                'code_verifier' => $verifier,
            ]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            error_log('Google token request failed: ' . $err);
            throw new ApiError('Google sunucusuna bağlanılamadı. İnternet bağlantısını kontrol edin.', 502, 'google_unreachable');
        }
        $data = json_decode((string) $body, true);
        if ($status !== 200 || !is_array($data)) {
            error_log('Google token error ' . $status . ': ' . substr((string) $body, 0, 300));
            $hint = ($data['error'] ?? '') === 'redirect_uri_mismatch'
                ? ' Google Cloud’daki yönlendirme adresi şu olmalı: ' . self::redirectUri()
                : '';
            throw new ApiError('Google girişi doğrulanamadı.' . $hint, 502, 'google_token');
        }
        return $data;
    }

    /**
     * The ID token comes straight from Google's token endpoint over verified TLS, which OpenID
     * Connect accepts in place of a signature check. The claims are still validated strictly.
     */
    private static function claims(string $idToken, string $nonce): array
    {
        $parts = explode('.', $idToken);
        $payload = count($parts) === 3 ? Crypto::b64urlDecode($parts[1]) : false;
        $c = $payload !== false ? json_decode($payload, true) : null;
        $now = time();
        $valid = is_array($c)
            && in_array($c['iss'] ?? '', self::ISSUERS, true)
            && ($c['aud'] ?? null) === Settings::get('google_client_id')
            && (int) ($c['exp'] ?? 0) > $now - 60
            && (int) ($c['iat'] ?? 0) < $now + 300
            && hash_equals($nonce, (string) ($c['nonce'] ?? ''))
            && !empty($c['sub']) && !empty($c['email']);
        if (!$valid) {
            throw new ApiError('Google kimlik bilgisi doğrulanamadı.', 401, 'google_claims');
        }
        if (($c['email_verified'] ?? false) !== true && ($c['email_verified'] ?? '') !== 'true') {
            throw new ApiError('Google hesabınızın e-posta adresi doğrulanmamış.', 403, 'google_unverified');
        }
        return $c;
    }
}
