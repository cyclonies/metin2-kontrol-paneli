<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;
use M2\Http\Input;
use M2\Http\Request;
use M2\Http\Response;
use Throwable;

/**
 * JSON API front controller: api/?r=<route>.
 *
 * Route options: auth (default true), perm, restricted (allowed while the user must still change
 * the password / enable 2FA), session (keep the session writable; otherwise it is released early
 * so slow SSH requests do not block each other).
 */
final class Api
{
    public static function handle(): never
    {
        Response::securityHeaders();
        try {
            if (!Installer::installed()) {
                throw new ApiError('Panel henüz kurulmamış.', 503, 'not_installed', ['install_url' => Url::to('install')]);
            }
            self::checkIp();
            Session::start();

            $route = trim((string) ($_GET['r'] ?? ''), '/');
            $method = Request::method();
            $routes = self::routes();
            $def = $routes["$method $route"] ?? null;
            if ($def === null) {
                $other = $method === 'GET' ? "POST $route" : "GET $route";
                throw isset($routes[$other]) ? new ApiError('Yöntem desteklenmiyor.', 405, 'method') : ApiError::notFound('Uç nokta bulunamadı.');
            }
            if ($method !== 'GET') {
                Session::verifyCsrf();
                // A change must finish even when the visitor's connection drops halfway
                // (Cloudflare 100 s limit, closed tab, mobile network): never stop mid-operation.
                ignore_user_abort(true);
                @set_time_limit(300);
            }
            $user = ($def['auth'] ?? true) ? Auth::require($def['perm'] ?? null, $def['restricted'] ?? false) : null;
            if (!($def['session'] ?? false)) {
                Session::close();
            }
            $data = ($def['fn'])($user);
            Response::json(['ok' => true] + ($data ?? []));
        } catch (ApiError $e) {
            Response::json(['ok' => false, 'error' => ['code' => $e->errorCode, 'message' => $e->getMessage()] + $e->extra], $e->status);
        } catch (Throwable $e) {
            error_log('[api] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            if (str_starts_with(get_class($e), 'phpseclib3\\')) {
                // The SSH/SFTP connection dropped in the middle of an operation.
                Response::json(['ok' => false, 'error' => ['code' => 'ssh_closed', 'message' => 'Sunucu bağlantısı işlem sırasında koptu. Lütfen tekrar deneyin.']], 502);
            }
            $msg = Config::get('debug') ? $e->getMessage() : 'Beklenmeyen bir sunucu hatası oluştu. Ayrıntılar storage/logs/php-error.log dosyasında.';
            Response::json(['ok' => false, 'error' => ['code' => 'server_error', 'message' => $msg]], 500);
        }
    }

    public static function checkIp(): void
    {
        $entries = IpRules::parse((string) Settings::get('ip_allowlist'));
        if (!IpRules::allowed(Request::ip(), $entries)) {
            throw new ApiError('Bu IP adresinden (' . Request::ip() . ') panele erişim izni yok.', 403, 'ip_blocked');
        }
    }

    /** Session payload used by every page on load. */
    public static function sessionPayload(): array
    {
        $u = Auth::user();
        return [
            'csrf' => Session::csrfToken(),
            'app_name' => Brand::NAME,
            'google' => Settings::googleReady(),
            'pending_2fa' => Auth::pendingUser() !== null,
            'user' => $u ? self::me($u) : null,
        ];
    }

    private static function me(array $u): array
    {
        return Users::publicView($u, true) + [
            'perms' => Users::perms($u['role']),
            'restriction' => Auth::restriction($u),
            'require_2fa' => (bool) Settings::get('require_2fa'),
            'confirm_critical' => (bool) Settings::get('confirm_critical'),
            'recovery_codes_left' => $u['totp_enabled'] ? count(json_decode((string) $u['recovery_codes'], true) ?: []) : null,
        ];
    }

    public static function routes(): array
    {
        $in = static fn() => Input::body();
        $q = static fn() => Input::query();

        return [
            /* ---------------- session & sign-in ---------------- */
            'GET session' => ['auth' => false, 'session' => true, 'fn' => fn() => self::sessionPayload()],

            'POST auth/login' => ['auth' => false, 'session' => true, 'fn' => function () use ($in) {
                $i = $in();
                $r = Auth::login($i->str('login', 1, 190, 'Kullanıcı adı'), $i->any('password', 512, 'Şifre'));
                return $r + ['session' => self::sessionPayload()];
            }],
            'POST auth/totp' => ['auth' => false, 'session' => true, 'fn' => function () use ($in) {
                $r = Auth::verifySecondFactor($in()->str('code', 1, 32, 'Kod'));
                return $r + ['session' => self::sessionPayload()];
            }],
            'POST auth/logout' => ['auth' => false, 'session' => true, 'fn' => function () {
                Auth::logout();
                return [];
            }],

            /* ---------------- own account ---------------- */
            'POST me/profile' => ['restricted' => true, 'fn' => function (array $u) use ($in) {
                $i = $in();
                $data = ['display_name' => $i->str('display_name', 1, 60, 'Ad soyad')];
                if ($i->has('email')) {
                    $newEmail = $i->str('email', 0, 190, 'E-posta');
                    $data['email'] = $newEmail;
                    $curEmail = (string) ($u['email'] ?? '');
                    if (strtolower(trim($newEmail)) !== strtolower(trim($curEmail))) {
                        if ($u['password_hash'] !== null) {
                            $pwd = $i->any('current_password', 512, 'Mevcut şifre');
                            if (!password_verify($pwd, $u['password_hash'])) {
                                throw ApiError::validation('current_password', 'E-posta adresini değiştirmek için mevcut şifrenizi doğru girmelisiniz.');
                            }
                        } else {
                            if (empty($u['totp_enabled']) || empty($u['totp_secret'])) {
                                throw ApiError::validation('code', 'Şifresi bulunmayan hesaplarda e-posta değiştirebilmek için 2FA kurulumu zorunludur.');
                            }
                            $code = $i->str('code', 1, 32, 'Doğrulama kodu');
                            $secret = Crypto::decrypt($u['totp_secret']) ?? '';
                            $step = Totp::verify($secret, $code, (int) ($u['totp_last_step'] ?? 0));
                            if ($step === null) {
                                throw ApiError::validation('code', 'İki adımlı doğrulama (TOTP) kodu hatalı veya süresi geçmiş.');
                            }
                            Db::exec('UPDATE users SET totp_last_step = ? WHERE id = ?', [$step, $u['id']]);
                        }
                    }
                }
                return ['user' => self::me(Users::update((int) $u['id'], $data, $u))];
            }],
            'POST me/password' => ['restricted' => true, 'session' => true, 'fn' => function (array $u) use ($in) {
                $i = $in();
                $new = $i->any('new_password', 512, 'Yeni şifre');
                if ($new !== $i->any('new_password_confirm', 512)) {
                    throw ApiError::validation('new_password_confirm', 'Şifreler eşleşmiyor.');
                }
                if ($u['password_hash'] !== null && !password_verify($i->any('current_password', 512), $u['password_hash'])) {
                    throw ApiError::validation('current_password', 'Mevcut şifre hatalı.');
                }
                if ($u['password_hash'] !== null && password_verify($new, $u['password_hash'])) {
                    throw ApiError::validation('new_password', 'Yeni şifre eskisiyle aynı olamaz.');
                }
                Users::setPassword((int) $u['id'], $new);
                Auth::refreshEpoch((int) $u['id']);
                Audit::log('me.password', $u);
                return ['user' => self::me(Users::find((int) $u['id']))];
            }],
            'POST me/avatar' => ['restricted' => true, 'fn' => function (array $u) {
                $user = Users::saveAvatar((int) $u['id'], $_FILES['avatar'] ?? []);
                Audit::log('me.avatar', $u);
                return ['user' => self::me($user)];
            }],
            'POST me/avatar/delete' => ['restricted' => true, 'fn' => function (array $u) {
                Users::removeAvatar((int) $u['id']);
                return ['user' => self::me(Users::find((int) $u['id']))];
            }],
            'POST me/totp/setup' => ['restricted' => true, 'session' => true, 'fn' => function (array $u) {
                if ($u['totp_enabled']) {
                    throw new ApiError('İki adımlı doğrulama zaten açık.', 409, 'totp_enabled');
                }
                $secret = Totp::newSecret();
                Session::set('totp_setup', ['secret' => $secret, 'at' => time()]);
                return [
                    'secret' => $secret,
                    'uri' => Totp::uri($secret, $u['username'], Brand::NAME),
                ];
            }],
            'POST me/totp/enable' => ['restricted' => true, 'session' => true, 'fn' => function (array $u) use ($in) {
                $setup = Session::get('totp_setup');
                if (!is_array($setup) || time() - (int) $setup['at'] > 900) {
                    throw new ApiError('Kurulum süresi doldu. QR kodu yeniden oluşturun.', 409, 'totp_setup_expired');
                }
                $step = Totp::verify($setup['secret'], $in()->str('code', 6, 7, 'Kod'));
                if ($step === null) {
                    throw ApiError::validation('code', 'Kod hatalı. Telefonunuzun saatinin doğru olduğundan emin olun.');
                }
                [$plain, $hashes] = Totp::recoveryCodes();
                Db::exec(
                    'UPDATE users SET totp_secret = ?, totp_enabled = 1, totp_last_step = ?, recovery_codes = ?,
                     session_epoch = session_epoch + 1, updated_at = ? WHERE id = ?',
                    [Crypto::encrypt($setup['secret']), $step, json_encode($hashes), time(), $u['id']]
                );
                Session::forget('totp_setup');
                Auth::refreshEpoch((int) $u['id']);
                Audit::log('me.2fa_enabled', $u);
                return ['recovery_codes' => $plain, 'user' => self::me(Users::find((int) $u['id']))];
            }],
            'POST me/totp/disable' => ['restricted' => true, 'fn' => function (array $u) use ($in) {
                if (Settings::get('require_2fa')) {
                    throw new ApiError('Yönetici iki adımlı doğrulamayı zorunlu tuttuğu için kapatılamaz.', 403, 'totp_required');
                }
                self::confirmIdentity($u, $in());
                Db::exec('UPDATE users SET totp_secret = NULL, totp_enabled = 0, totp_last_step = 0, recovery_codes = NULL, updated_at = ? WHERE id = ?', [time(), $u['id']]);
                Audit::log('me.2fa_disabled', $u);
                return ['user' => self::me(Users::find((int) $u['id']))];
            }],
            'POST me/totp/recovery' => ['restricted' => true, 'fn' => function (array $u) use ($in) {
                if (!$u['totp_enabled']) {
                    throw new ApiError('İki adımlı doğrulama kapalı.', 409, 'totp_disabled');
                }
                self::confirmIdentity($u, $in());
                [$plain, $hashes] = Totp::recoveryCodes();
                Db::exec('UPDATE users SET recovery_codes = ?, updated_at = ? WHERE id = ?', [json_encode($hashes), time(), $u['id']]);
                Audit::log('me.recovery_regenerated', $u);
                return ['recovery_codes' => $plain];
            }],
            'GET avatar' => ['restricted' => true, 'fn' => fn() => Users::serveAvatar((string) Request::query('f', ''))],

            /* ---------------- users (admin) ---------------- */
            'GET users' => ['perm' => 'users.manage', 'fn' => fn(array $u) => ['users' => Users::list($u), 'roles' => Users::assignableRoles($u)]],
            'POST users/create' => ['perm' => 'users.manage', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $generate = $i->bool('generate_password');
                $googleOnly = $i->bool('google_only');
                $password = $googleOnly ? null : ($generate ? Users::generatePassword() : $i->any('password', 512, 'Şifre'));
                $user = Users::create([
                    'username' => $i->str('username', 3, 32, 'Kullanıcı adı'),
                    'display_name' => $i->str('display_name', 1, 60, 'Ad soyad'),
                    'email' => $i->str('email', 0, 190, 'E-posta'),
                    'role' => $i->enum('role', array_keys(Users::ROLES), 'Rol'),
                    'password' => $password,
                    'must_change_password' => $generate || $i->bool('must_change_password'),
                ], $u);
                return ['user' => Users::publicView($user, true), 'temp_password' => $generate ? $password : null];
            }],
            'POST users/update' => ['perm' => 'users.manage', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $data = [
                    'display_name' => $i->str('display_name', 1, 60, 'Ad soyad'),
                    'email' => $i->str('email', 0, 190, 'E-posta'),
                    'role' => $i->enum('role', array_keys(Users::ROLES), 'Rol'),
                    'is_active' => $i->bool('is_active', true),
                ];
                return ['user' => Users::publicView(Users::update($i->int('id', 1), $data, $u), true)];
            }],
            'POST users/password' => ['perm' => 'users.manage', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $id = $i->int('id', 1);
                $generate = $i->bool('generate');
                $password = $generate ? Users::generatePassword() : $i->any('password', 512, 'Şifre');
                Users::setPassword($id, $password, true, $u);
                Audit::log('user.password_reset', $u, (string) (Users::find($id)['username'] ?? $id));
                return ['temp_password' => $generate ? $password : null];
            }],
            'POST users/2fa-reset' => ['perm' => 'users.manage', 'fn' => function (array $u) use ($in) {
                Users::resetTotp($in()->int('id', 1), $u);
                return [];
            }],
            'POST users/unlock' => ['perm' => 'users.manage', 'fn' => function (array $u) use ($in) {
                Users::unlock($in()->int('id', 1), $u);
                return [];
            }],
            'POST users/delete' => ['perm' => 'users.manage', 'fn' => function (array $u) use ($in) {
                Users::delete($in()->int('id', 1), $u);
                return [];
            }],
            'GET audit' => ['perm' => 'audit.view', 'fn' => function () use ($q) {
                $i = $q();
                $userId = $i->has('user_id') ? $i->int('user_id', 1) : null;
                if ($i->has('page')) {
                    $page = $i->int('page', 1, 100000, 'page', 1);
                    $perPage = $i->int('limit', 5, 100, 'limit', 20);
                    return Audit::paginate($page, $perPage, $userId);
                }
                $limit = $i->int('limit', 1, 500, 'limit', 20);
                $before = $i->int('before', 0, PHP_INT_MAX, 'before', 0);
                $total = Audit::count($userId);
                return [
                    'entries' => Audit::list($limit, $userId, $before),
                    'total' => $total,
                    'total_pages' => max(1, (int) ceil($total / $limit)),
                    'page' => 1,
                    'per_page' => $limit,
                ];
            }],
            'GET activity' => ['perm' => 'dashboard', 'fn' => function () {
                $rows = Db::all(
                    "SELECT a.id, a.user_id, a.username, a.action, a.target, a.created_at, u.display_name, u.avatar
                     FROM audit_log a LEFT JOIN users u ON u.id = a.user_id
                     WHERE a.action LIKE 'server.%' OR a.action LIKE 'service.%' OR a.action LIKE 'quick.%'
                        OR a.action LIKE 'files.%' OR a.action LIKE 'terminal.%' OR a.action = 'auth.login'
                     ORDER BY a.id DESC LIMIT 8"
                );
                foreach ($rows as &$r) {
                    $r['avatar_url'] = Users::avatarUrl($r['user_id'] ? (int) $r['user_id'] : null, $r['avatar']);
                    unset($r['avatar']);
                }
                return ['entries' => $rows];
            }],

            /* ---------------- settings (admin) ---------------- */
            'GET settings' => ['perm' => 'settings.manage', 'fn' => fn() => [
                'security' => [
                    'session_timeout_min' => (int) Settings::get('session_timeout_min'),
                    'require_2fa' => (bool) Settings::get('require_2fa'),
                    'confirm_critical' => (bool) Settings::get('confirm_critical'),
                    'ip_allowlist' => (string) Settings::get('ip_allowlist'),
                    'your_ip' => Request::ip(),
                ],
                'ai' => self::aiSettings(),
                'google' => [
                    'enabled' => (bool) Settings::get('google_enabled'),
                    'client_id' => (string) Settings::get('google_client_id'),
                    'has_secret' => (string) Settings::get('google_client_secret') !== '',
                    'redirect_uri' => GoogleOAuth::redirectUri(),
                ],
            ]],
            'POST settings/security' => ['perm' => 'settings.manage', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $allow = $i->text('ip_allowlist', 10000, 'IP listesi');
                $entries = IpRules::parse($allow, true);
                if ($entries && !IpRules::allowed(Request::ip(), $entries)) {
                    throw ApiError::validation('ip_allowlist', 'Listede şu anki IP adresiniz (' . Request::ip() . ') yok; kaydederseniz panele erişiminiz kesilir.');
                }
                if ($i->bool('require_2fa') && !$u['totp_enabled']) {
                    // Otherwise the admin would lock themselves into the 2FA setup screen.
                    throw ApiError::validation('require_2fa', 'Bu kuralı açmadan önce kendi hesabınızda iki adımlı doğrulamayı açın (Hesabım → İki adımlı doğrulama).');
                }
                Settings::set([
                    'session_timeout_min' => $i->int('session_timeout_min', 5, 1440, 'Oturum zaman aşımı'),
                    'require_2fa' => $i->bool('require_2fa'),
                    'confirm_critical' => $i->bool('confirm_critical'),
                    'ip_allowlist' => implode("\n", $entries),
                ]);
                Audit::log('settings.security', $u);
                return [];
            }],
            'POST settings/google' => ['perm' => 'settings.manage', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $enabled = $i->bool('enabled');
                $clientId = $i->str('client_id', 0, 255, 'Client ID');
                $secret = $i->str('client_secret', 0, 255, 'Client secret');
                if ($clientId !== '' && !preg_match('/^[\w.-]+\.apps\.googleusercontent\.com$/', $clientId)) {
                    throw ApiError::validation('client_id', 'Client ID “…apps.googleusercontent.com” ile bitmeli.');
                }
                $values = ['google_enabled' => $enabled, 'google_client_id' => $clientId];
                if ($secret !== '') {
                    $values['google_client_secret'] = $secret;
                }
                Settings::set($values);
                if ($enabled && !Settings::googleReady()) {
                    Settings::set(['google_enabled' => false]);
                    throw ApiError::validation('client_secret', 'Google girişini açmak için Client ID ve Client secret gerekli.');
                }
                Audit::log('settings.google', $u, null, ['enabled' => $enabled]);
                return [];
            }],

            /* ---------------- server ---------------- */
            'GET server' => ['perm' => 'dashboard', 'fn' => fn(array $u) => ['server' => Servers::view(Servers::current(), Users::can($u, 'settings.manage'))]],
            'POST server/connection' => ['perm' => 'settings.manage', 'fn' => fn(array $u) => ['server' => Servers::view(Servers::saveConnection($in(), $u))]],
            'POST server/profile' => ['perm' => 'settings.manage', 'fn' => fn(array $u) => ['server' => Servers::view(Servers::saveProfile(Request::body(), $u))]],
            'POST server/test' => ['perm' => 'settings.manage', 'fn' => function (array $u) use ($in) {
                $accept = $in()->str('accept_fingerprint', 0, 120);
                return self::testConnection($u, $accept !== '' ? $accept : null);
            }],
            'POST server/detect' => ['perm' => 'settings.manage', 'fn' => fn(array $u) => Detect::run(Ssh::connect(null, null, $u))],
            'POST server/autodetect' => ['perm' => 'settings.manage', 'fn' => function (array $u) {
                $body = Request::body();
                return self::autoDetect($u, !empty($body['force']));
            }],

            /* ---------------- status & control ---------------- */
            'GET status' => ['perm' => 'dashboard', 'fn' => fn() => ['status' => Status::cached(fn() => Ssh::connect(), (bool) Request::query('fresh'))]],
            'POST control' => ['perm' => 'server.control', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $inputs = [];
                foreach (['start', 'stop'] as $k) {
                    if ($i->has("input_$k")) {
                        $inputs[$k] = $i->str("input_$k", 0, 32, 'Seçim');
                    }
                }
                $channels = $i->has('channels') ? $i->str('channels', 0, 64, 'Kanallar') : null;
                // force: kanal SIGINT ile kapanmazsa sert kapatma (önceden rotada yoktu, bu yüzden
                // "zorla kapatmayı deneyin" hatası panelden tetiklenemiyordu).
                return Control::server(Ssh::connect(null, null, $u), $i->enum('action', Control::SERVER_ACTIONS, 'İşlem'), $u, $inputs, $channels, $i->bool('force'));
            }],
            'POST control/service' => ['perm' => 'server.control', 'fn' => function (array $u) use ($in) {
                $i = $in();
                return Control::service(
                    Ssh::connect(null, null, $u),
                    $i->str('name', 1, 128, 'Servis'),
                    $i->enum('action', Control::SERVICE_ACTIONS, 'İşlem'),
                    $u,
                    $i->bool('force')
                );
            }],
            'GET control/health-map' => ['perm' => 'dashboard', 'fn' => fn(array $u) => Control::healthMap(Ssh::connect(null, null, $u))],
            'GET control/service-card' => ['perm' => 'dashboard', 'fn' => function (array $u) use ($q) {
                return Control::serviceCard(Ssh::connect(null, null, $u), $q()->str('name', 1, 128, 'Servis'));
            }],
            'POST control/quick' => ['perm' => 'server.control', 'fn' => function (array $u) use ($in) {
                return Control::quick(Ssh::connect(null, null, $u), $in()->enum('id', Control::QUICK_ACTIONS, 'İşlem'), $u, $in()->bool('force'));
            }],
            'GET control/job' => ['perm' => 'server.control', 'fn' => function () use ($q) {
                return ['output' => Control::jobLog(Ssh::connect(), $q()->str('job', 1, 64, 'İş'))];
            }],
            'GET control/preflight' => ['perm' => 'server.control', 'fn' => function (array $u) use ($q) {
                if (!Settings::get('preflight_enabled', true)) {
                    return ['enabled' => false, 'ok' => true, 'has_issues' => false, 'errors' => [], 'warnings' => []];
                }
                $target = $q()->optStr('target', 1, 100) ?: 'all';
                $server = Servers::current();
                if (empty($server['host'])) {
                    return ['enabled' => true, 'has_server' => false, 'ok' => true, 'has_issues' => false, 'errors' => [], 'warnings' => []];
                }
                $ssh = Ssh::connect(null, null, $u);
                return Preflight::check($ssh, $target);
            }],

            /* ---------------- files ---------------- */
            'GET files/list' => ['perm' => 'files.read', 'fn' => fn(array $u) => (new Files(Ssh::connect(), $u))->list((string) Request::query('path', ''))],
            'GET files/read' => ['perm' => 'files.read', 'fn' => function (array $u) use ($q) {
                $i = $q();
                $enc = $i->has('encoding') ? $i->enum('encoding', array_keys(Text::ENCODINGS), 'Kodlama') : null;
                return (new Files(Ssh::connect(), $u))->read((string) Request::query('path', ''), $enc);
            }],
            'GET files/download' => ['perm' => 'files.read', 'fn' => function (array $u) {
                $path = (string) Request::query('path', '');
                Audit::log('files.download', $u, $path);
                (new Files(Ssh::connect(), $u))->download($path);
            }],
            'POST files/write' => ['perm' => 'files.write', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $r = (new Files(Ssh::connect(), $u))->write(
                    $i->str('path', 1, 4096, 'Yol'),
                    $i->any('content', (int) Config::get('files.editor_max_bytes', 2097152) * 2, 'İçerik'),
                    $i->enum('encoding', array_keys(Text::ENCODINGS), 'Kodlama', 'utf-8'),
                    $i->enum('eol', ['lf', 'crlf'], 'Satır sonu', 'lf'),
                    $i->bool('bom'),
                    $i->has('mtime') ? $i->int('mtime', 0) : null,
                );
                Audit::log('files.write', $u, $r['path']);
                return $r;
            }],
            /*
             * Yapılandırma dosyalarının sürüm geçmişi: panelden yapılan her kaydetmede eski
             * içerik saklanır, buradan görülüp geri yüklenebilir.
             */
            'GET files/history' => ['perm' => 'files.read', 'fn' => function (array $u) use ($q) {
                $ssh = Ssh::connect();
                $files = new Files($ssh, $u);
                $path = $files->guard($q()->str('path', 1, 4096, 'Yol'), false);
                $files->guardViewer($path);
                return ['path' => $path, 'versions' => FileHistory::versions($ssh->server, $path)];
            }],
            'GET files/history/content' => ['perm' => 'files.read', 'fn' => function (array $u) use ($q) {
                $i = $q();
                $ssh = Ssh::connect();
                $files = new Files($ssh, $u);
                $path = $files->guard($i->str('path', 1, 4096, 'Yol'), false);
                $files->guardViewer($path);
                return [
                    'path' => $path,
                    'content' => FileHistory::content($ssh->server, $path, $i->str('id', 1, 64, 'Sürüm')),
                ];
            }],
            'POST files/history/restore' => ['perm' => 'files.write', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $ssh = Ssh::connect(null, null, $u);
                $files = new Files($ssh, $u);
                $path = $files->guard($i->str('path', 1, 4096, 'Yol'), false);
                $files->guardViewer($path);
                $id = $i->str('id', 1, 64, 'Sürüm');
                $content = FileHistory::content($ssh->server, $path, $id);
                // Bayt bayt geri yazılır: satır sonu ve kodlama dönüştürülmez.
                $r = $files->restoreBytes($path, $content, $u);
                Audit::log('files.history_restore', $u, $path, ['version' => $id]);
                return $r + ['restored_version' => $id];
            }],
            'POST files/create' => ['perm' => 'files.write', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $path = rtrim($i->str('dir', 1, 4096, 'Klasör'), '/') . '/' . $i->str('name', 1, 255, 'Dosya adı');
                $r = (new Files(Ssh::connect(), $u))->write($path, '', 'utf-8', 'lf', false, null, true);
                Audit::log('files.create', $u, $r['path']);
                return $r;
            }],
            'POST files/mkdir' => ['perm' => 'files.write', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $p = (new Files(Ssh::connect(), $u))->mkdir($i->str('dir', 1, 4096, 'Klasör'), $i->str('name', 1, 255, 'Klasör adı'));
                Audit::log('files.mkdir', $u, $p);
                return ['path' => $p];
            }],
            'POST files/rename' => ['perm' => 'files.write', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $from = $i->str('path', 1, 4096, 'Yol');
                $to = (new Files(Ssh::connect(), $u))->rename($from, $i->str('name', 1, 255, 'Yeni ad'));
                Audit::log('files.rename', $u, "$from → $to");
                return ['path' => $to];
            }],
            'POST files/chmod' => ['perm' => 'files.write', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $mode = $i->str('mode', 3, 4, 'İzin');
                $p = (new Files(Ssh::connect(), $u))->chmod($i->str('path', 1, 4096, 'Yol'), $mode);
                Audit::log('files.chmod', $u, "$mode $p");
                return ['path' => $p];
            }],
            'POST files/delete' => ['perm' => 'files.write', 'fn' => function (array $u) use ($in) {
                $r = (new Files(Ssh::connect(), $u))->delete($in()->strList('paths', 500));
                if ($r['deleted']) {
                    Audit::log('files.delete', $u, implode(', ', array_slice($r['deleted'], 0, 10)) . (count($r['deleted']) > 10 ? ' …' : ''), ['count' => count($r['deleted'])]);
                }
                return $r;
            }],
            'POST files/upload' => ['perm' => 'files.write', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $r = (new Files(Ssh::connect(), $u))->uploadChunk(
                    (int) $u['id'],
                    $i->str('upload_id', 16, 64),
                    $i->str('dir', 1, 4096, 'Klasör'),
                    $i->str('name', 1, 255, 'Dosya adı'),
                    $i->int('index', 0),
                    $i->int('total', 1),
                    $i->bool('overwrite'),
                    $_FILES['chunk'] ?? [],
                );
                if ($r['done']) {
                    Audit::log('files.upload', $u, $r['path'], ['size' => $r['size']]);
                }
                return $r;
            }],

            /* ---------------- logs ---------------- */
            'GET logs' => ['perm' => 'logs.read', 'fn' => function () use ($q) {
                $i = $q();
                $ssh = Ssh::connect();
                $file = $i->enum('file', Logs::FILES, 'Dosya');
                $path = Logs::path($ssh->server, $i->str('service', 1, 128, 'Servis'), $file);
                return Logs::read($ssh, $path, $i->has('offset') && $i->raw('offset') !== '' ? $i->int('offset', 0) : null, $file);
            }],
            'GET logs/sources' => ['perm' => 'logs.read', 'fn' => fn() => Logs::sources()],
            'GET logs/local' => ['perm' => 'logs.read', 'fn' => function () use ($q) {
                $i = $q();
                $source = $i->enum('source', ['php_error', 'security', 'worker'], 'Log kaynağı');
                $offset = $i->has('offset') && $i->raw('offset') !== '' ? $i->int('offset', 0) : null;
                $res = Logs::readLocal($source, $offset);
                if ($i->has('level') || $i->has('search')) {
                    $res['lines'] = Logs::filterLines($res['lines'], [
                        'level' => $i->optStr('level', 1, 20),
                        'search' => $i->optStr('search', 1, 100),
                    ]);
                }
                return $res;
            }],
            'POST logs/diagnose' => ['perm' => 'logs.read', 'fn' => function () use ($in) {
                $i = $in();
                $rawLog = $i->any('log', 100000, 'Log metni');
                $rawLog = mb_convert_encoding($rawLog, 'UTF-8', 'UTF-8');
                $ctx = $i->raw('context', []);
                return ['diagnosis' => Ai::diagnoseLog($rawLog, is_array($ctx) ? $ctx : [])];
            }],
            'POST logs/clear' => ['perm' => 'logs.clear', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $ssh = Ssh::connect(null, null, $u);
                $path = Logs::path($ssh->server, $i->str('service', 1, 128, 'Servis'), $i->enum('file', Logs::FILES, 'Dosya'));
                Logs::clear($ssh, $path);
                Audit::log('files.log_clear', $u, $path);
                return ['path' => $path];
            }],

            /* ---------------- command library & terminal ---------------- */
            'GET commands' => ['perm' => 'commands', 'fn' => fn(array $u) => ['commands' => Commands::list((int) $u['id'])]],
            'POST commands/save' => ['perm' => 'commands', 'fn' => fn(array $u) => ['command' => Commands::save((int) $u['id'], $in())]],
            'POST commands/delete' => ['perm' => 'commands', 'fn' => function (array $u) use ($in) {
                Commands::delete((int) $u['id'], $in()->int('id', 1));
                return [];
            }],
            'POST commands/import' => ['perm' => 'commands', 'fn' => fn(array $u) => [
                'added' => Commands::import((int) $u['id'], Request::body()['commands'] ?? null),
                'commands' => Commands::list((int) $u['id']),
            ]],
            /* ---------------- build ---------------- */
            'GET build/sources' => ['perm' => 'build', 'fn' => fn() => ['sources' => Build::sources(Ssh::connect()), 'ai' => Ai::ready()]],
            'POST build/analyze' => ['perm' => 'build', 'fn' => fn() => ['analysis' => Build::analyze(Ssh::connect(), Request::query('root') ?: $in()->str('root', 2, 250, 'Kaynak yolu'))]],
            'GET build/analyze' => ['perm' => 'build', 'fn' => fn() => ['analysis' => Build::analyze(Ssh::connect(), Request::query('root') ?: $in()->str('root', 2, 250, 'Kaynak yolu'))]],
            'POST build/fix' => ['perm' => 'build', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $ssh = Ssh::connect(null, null, $u);
                $r = Build::applyFixes($ssh, $i->str('root', 2, 250, 'Kaynak yolu'), $i->strList('ids', 50, 32), $u);
                return $r + ['analysis' => Build::analyze($ssh, $i->str('root', 2, 250, 'Kaynak yolu'))];
            }],
            'POST build/deps' => ['perm' => 'build', 'fn' => fn(array $u) => ['job' => Build::deps(Ssh::connect(null, null, $u), $in()->strList('packages', 40, 80), $u)]],
            'POST build/start' => ['perm' => 'build', 'fn' => function (array $u) use ($in) {
                $i = $in();
                return ['job' => Build::start(Ssh::connect(null, null, $u), $i->str('root', 2, 250, 'Kaynak yolu'), $i->strList('components', 60, 120), $i->bool('clean'), $i->int('jobs', 0, 64, 'İş sayısı', 0), $u, $i->strList('packages', 40, 80))];
            }],
            'POST build/stop' => ['perm' => 'build', 'fn' => function (array $u) {
                Build::stop(Ssh::connect(null, null, $u), $u);
                return [];
            }],
            'POST build/clear' => ['perm' => 'build', 'fn' => function (array $u) {
                Build::clear(Ssh::connect(null, null, $u), $u);
                return [];
            }],
            'POST build/skip-fetch' => ['perm' => 'build', 'fn' => fn(array $u) => ['skipped' => Build::skipFetch(Ssh::connect(null, null, $u), $u)]],
            'GET build/status' => ['perm' => 'build', 'fn' => fn() => ['status' => Build::status(Ssh::connect(), $q()->int('offset', 0, PHP_INT_MAX, 'offset', 0))]],
            'GET build/targets' => ['perm' => 'build', 'fn' => function () use ($q) {
                $i = $q();
                return Build::targets(Ssh::connect(), $i->enum('kind', ['game', 'db'], 'Tür'), $i->has('artifact') ? $i->str('artifact', 2, 250, 'Dosya') : null);
            }],
            // Kurulum yedeklerini listeler ve bir kurulumu geri alır.
            'GET build/deploy-backups' => ['perm' => 'build', 'fn' => function () use ($q) {
                return Build::deployBackups(Ssh::connect(), $q()->enum('kind', ['game', 'db'], 'Tür'));
            }],
            'POST build/rollback' => ['perm' => 'build', 'fn' => function (array $u) use ($in) {
                $i = $in();
                return Build::rollback(
                    Ssh::connect(null, null, $u),
                    $i->str('backup', 2, 250, 'Yedek dosyası'),
                    $i->enum('kind', ['game', 'db'], 'Tür'),
                    $u
                );
            }],
            'POST build/deploy' => ['perm' => 'build', 'fn' => function (array $u) use ($in) {
                $i = $in();
                return Build::deploy(Ssh::connect(null, null, $u), $i->str('artifact', 2, 250, 'Dosya'), $i->enum('kind', ['game', 'db'], 'Tür'), $u);
            }],
            // The AI answer can take longer than Cloudflare's 100 s: the result is also written to a file
            // that the browser polls (GET build/ai) when the POST is cut off.
            'POST build/ai' => ['perm' => 'build', 'fn' => function (array $u) use ($in) {
                if (!Ai::ready()) {
                    throw new ApiError('Yapay zekâ kapalı. Ayarlar → Yapay zekâ bölümünden Claude API anahtarını girip etkinleştirin.', 409, 'ai_not_configured');
                }
                $file = self::aiFile($u, $in()->str('id', 8, 40, 'id'));
                file_put_contents($file, json_encode(['state' => 'pending', 'at' => time()]));
                try {
                    $r = Ai::analyzeBuild(Build::aiContext(Ssh::connect(null, null, $u)));
                    file_put_contents($file, json_encode(['state' => 'done', 'ai' => $r], JSON_UNESCAPED_UNICODE));
                } catch (ApiError $e) {
                    file_put_contents($file, json_encode(['state' => 'error', 'code' => $e->errorCode, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE));
                    throw $e;
                }
                Audit::log('build.ai', $u, $r['model']);
                return ['ai' => $r];
            }],
            'GET build/ai' => ['perm' => 'build', 'fn' => function (array $u) use ($q) {
                $file = self::aiFile($u, $q()->str('id', 8, 40, 'id'));
                $j = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
                if (!is_array($j)) {
                    return ['state' => 'unknown'];
                }
                if (($j['state'] ?? '') === 'pending' && time() - (int) ($j['at'] ?? 0) > 300) {
                    return ['state' => 'error', 'message' => 'Yapay zekâ yanıtı zaman aşımına uğradı.'];
                }
                return $j;
            }],

            /* ---------------- packages ---------------- */
            'GET packages' => ['perm' => 'build', 'fn' => fn() => Packages::overview(Ssh::connect(), $q()->bool('refresh'))],
            'GET packages/search' => ['perm' => 'build', 'fn' => fn() => Packages::search(Ssh::connect(), $q()->str('q', 2, 40, 'Arama'))],
            'POST packages/install' => ['perm' => 'build', 'fn' => function (array $u) {
                $items = Request::body()['packages'] ?? null;
                if (!is_array($items) || count($items) > 40) {
                    throw ApiError::validation('packages', 'Paket listesi geçersiz.');
                }
                return ['job' => Packages::install(Ssh::connect(null, null, $u), $items, $u, !empty(Request::body()['backup']))];
            }],
            'POST packages/remove' => ['perm' => 'build', 'fn' => function (array $u) use ($in) {
                $i = $in();
                return ['job' => Packages::remove(Ssh::connect(null, null, $u), $i->strList('packages', 40, 80), $u, $i->bool('backup'), $i->bool('autoremove'))];
            }],
            'POST packages/ports' => ['perm' => 'build', 'fn' => fn(array $u) => ['job' => Packages::setupPorts(Ssh::connect(null, null, $u), $u, $in()->bool('backup'))]],
            /* ---------------- catalog (central + own entries) ---------------- */
            'GET catalog' => ['perm' => 'build', 'fn' => fn() => ['catalog' => Catalog::status(), 'custom' => Catalog::custom(), 'tool_categories' => Catalog::security()['categories'],
                'package_categories' => array_map(static fn($c) => $c[0], Catalog::packages()['catalog'])]],
            'POST catalog/refresh' => ['perm' => 'settings.manage', 'fn' => fn() => ['catalog' => Catalog::refresh(true)]],
            'POST settings/catalog' => ['perm' => 'settings.manage', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $url = rtrim(trim($i->str('url', 0, 200, 'Adres')), '/');
                if ($url !== '' && !preg_match('#^https?://[A-Za-z0-9.-]+(:\d+)?(/[A-Za-z0-9._~/-]*)?$#', $url)) {
                    throw ApiError::validation('url', 'Adres http(s):// ile başlamalı.');
                }
                Settings::set(['catalog_enabled' => $i->bool('enabled'), 'catalog_url' => $url]);
                Audit::log('settings.catalog', $u, $url ?: 'Yerel katalog', ['enabled' => $i->bool('enabled')]);
                return ['catalog' => Catalog::refresh(true)];
            }],
            'POST catalog/custom/package' => ['perm' => 'build', 'fn' => fn(array $u) => ['package' => Catalog::saveCustomPackage(Request::body(), $u)]],
            'POST catalog/custom/tool' => ['perm' => 'settings.manage', 'fn' => fn(array $u) => ['tool' => Catalog::saveCustomTool(Request::body(), $u)]],
            'POST catalog/custom/delete' => ['perm' => 'build', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $type = $i->enum('type', ['package', 'tool'], 'Tür');
                if ($type === 'tool' && !Users::can($u, 'settings.manage')) {
                    throw new ApiError('Güvenlik araçlarını yalnızca yönetici değiştirebilir.', 403, 'forbidden');
                }
                Catalog::deleteCustom($type, $i->str('id', 1, 80, 'Kayıt'), $u);
                return [];
            }],

            'GET system/backups' => ['perm' => 'build', 'fn' => fn() => System::backups(Ssh::connect())],

            /* ---------------- security (admin: a firewall rule can lock people out) ---------------- */
            'GET security' => ['perm' => 'settings.manage', 'fn' => fn() => Security::overview(Ssh::connect())],
            'POST security/pf/preview' => ['perm' => 'settings.manage', 'fn' => fn() => Security::pfRules(Ssh::connect(), Request::body())],
            'POST security/pf/apply' => ['perm' => 'settings.manage', 'fn' => fn(array $u) => Security::pfApply(Ssh::connect(null, null, $u), Request::body(), $u)],
            'POST security/pf/confirm' => ['perm' => 'settings.manage', 'fn' => fn(array $u) => Security::pfConfirm(Ssh::connect(null, null, $u), $u)],
            'POST security/pf/disable' => ['perm' => 'settings.manage', 'fn' => fn(array $u) => Security::pfDisable(Ssh::connect(null, null, $u), $u)],
            'GET security/table' => ['perm' => 'settings.manage', 'fn' => fn() => Security::tableList(Ssh::connect(), $q()->str('name', 1, 64, 'Tablo'))],
            'POST security/block' => ['perm' => 'settings.manage', 'fn' => function (array $u) use ($in) {
                $i = $in();
                return Security::block(Ssh::connect(null, null, $u), $i->str('ip', 3, 64, 'IP'), $i->bool('block', true), $u);
            }],
            'GET security/fail2ban' => ['perm' => 'settings.manage', 'fn' => fn() => Security::fail2ban(Ssh::connect())],
            'POST security/fail2ban/setup' => ['perm' => 'settings.manage', 'fn' => fn(array $u) => Security::fail2banSetup(Ssh::connect(null, null, $u), Request::body(), $u)],
            'POST security/fail2ban/action' => ['perm' => 'settings.manage', 'fn' => function (array $u) use ($in) {
                $i = $in();
                return Security::fail2banAction(Ssh::connect(null, null, $u), $i->enum('action', ['start', 'stop', 'restart', 'ban', 'unban'], 'İşlem'),
                    $i->has('jail') ? $i->str('jail', 1, 40, 'Jail') : null, $i->has('ip') ? $i->str('ip', 3, 64, 'IP') : null, $u);
            }],
            'POST security/remove' => ['perm' => 'settings.manage', 'fn' => function (array $u) use ($in) {
                $i = $in();
                return ['job' => Security::remove(Ssh::connect(null, null, $u), $i->str('key', 1, 40, 'Araç'), $u, $i->bool('backup'), $i->bool('autoremove'))];
            }],
            'GET security/logcheck' => ['perm' => 'settings.manage', 'fn' => fn() => Security::logcheck(Ssh::connect())],
            'POST security/logcheck/setup' => ['perm' => 'settings.manage', 'fn' => fn(array $u) => Security::logcheckSetup(Ssh::connect(null, null, $u), $u)],
            'POST security/logcheck/run' => ['perm' => 'settings.manage', 'fn' => fn() => Security::logcheckRun(Ssh::connect())],
            'POST security/logcheck/clear' => ['perm' => 'settings.manage', 'fn' => function (array $u) {
                Security::logcheckClear(Ssh::connect(null, null, $u), $u);
                return [];
            }],
            'GET security/sshguard' => ['perm' => 'settings.manage', 'fn' => fn() => Security::sshguard(Ssh::connect())],
            'POST security/sshguard/setup' => ['perm' => 'settings.manage', 'fn' => fn(array $u) => Security::sshguardSetup(Ssh::connect(null, null, $u), Request::body(), $u)],
            'GET security/blacklistd' => ['perm' => 'settings.manage', 'fn' => fn() => Security::blacklistd(Ssh::connect())],
            'POST security/scan' => ['perm' => 'settings.manage', 'fn' => fn(array $u) => ['job' => Security::scan(Ssh::connect(null, null, $u), $in()->enum('tool', array_keys(array_filter(SecurityTools::all(), static fn($t) => !empty($t['scan']))), 'Tarama'), $u)]],
            'GET security/tool' => ['perm' => 'settings.manage', 'fn' => fn() => Security::tool(Ssh::connect(), $q()->str('key', 1, 40, 'Araç'))],
            'POST security/service' => ['perm' => 'settings.manage', 'fn' => function (array $u) use ($in) {
                $i = $in();
                return Security::service(Ssh::connect(null, null, $u), $i->str('key', 1, 40, 'Araç'), $i->enum('action', ['start', 'stop', 'restart', 'enable', 'disable'], 'İşlem'), $u);
            }],

            /* ---------------- system & database versions (admin) ---------------- */
            'GET system' => ['perm' => 'settings.manage', 'fn' => fn() => System::overview(Ssh::connect())],
            'POST system/backup' => ['perm' => 'settings.manage', 'fn' => fn(array $u) => ['job' => System::backup(Ssh::connect(null, null, $u), $u)]],
            'POST system/protect-libs' => ['perm' => 'settings.manage', 'fn' => fn(array $u) => ['job' => System::protectLibs(Ssh::connect(null, null, $u), $u)]],
            'POST system/os-plan' => ['perm' => 'settings.manage', 'fn' => function (array $u) use ($in) {
                $plan = System::osPlan(Ssh::connect(null, null, $u), $in()->str('target', 4, 30, 'Sürüm'));
                Audit::log('system.os_plan', $u, $plan['from'] . ' → ' . $plan['target']);
                return ['plan' => $plan];
            }],
            'POST system/db-plan' => ['perm' => 'settings.manage', 'fn' => fn(array $u) => ['plan' => System::dbPlan(Ssh::connect(null, null, $u), $in()->str('target', 4, 40, 'Sürüm'), $u)]],
            'POST settings/ai' => ['perm' => 'settings.manage', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $key = $i->str('api_key', 0, 500, 'API anahtarı');
                $model = $i->enum('model', array_keys(Ai::MODELS), 'Model');
                $provider = Ai::provider($model);
                if ($key !== '') {
                    if (strlen($key) < 15) {
                        throw ApiError::validation('api_key', 'API anahtarı en az 15 karakter olmalı.');
                    }
                    if ($provider === 'claude' && !str_starts_with($key, 'sk-ant-')) {
                        throw ApiError::validation('api_key', 'Claude API anahtarı “sk-ant-” ile başlar.');
                    }
                    if ($provider === 'openai' && !str_starts_with($key, 'sk-')) {
                        throw ApiError::validation('api_key', 'OpenAI API anahtarı “sk-” ile başlar.');
                    }
                }
                $values = ['ai_enabled' => $i->bool('enabled'), 'ai_model' => $model];
                if ($key !== '') {
                    $values['ai_api_key'] = $key;
                }
                if ($i->bool('remove_key')) {
                    $values['ai_api_key'] = '';
                    $values['ai_enabled'] = false;
                }
                Settings::set($values);
                if ($values['ai_enabled'] && !Ai::ready()) {
                    Settings::set(['ai_enabled' => false]);
                    throw ApiError::validation('api_key', 'Yapay zekâyı açmak için API anahtarı gerekli.');
                }
                Audit::log('settings.ai', $u, $values['ai_model'], ['enabled' => $values['ai_enabled'], 'key_changed' => $key !== '']);
                return ['ai' => self::aiSettings()];
            }],
            'POST settings/ai/test' => ['perm' => 'settings.manage', 'fn' => fn() => Ai::test()],

            /* ---------------- github updates & integrity (admin) ---------------- */
            'GET settings/updates' => ['perm' => 'settings.manage', 'fn' => function (array $u) {
                return [
                    'status' => Updater::publicStatus($u),
                    'settings' => $u['role'] === 'sistem' ? Updater::settings() : ['maintenance_window' => Settings::get('maintenance_window', '04:00-06:00')],
                    'check' => Updater::check(false),
                    'history' => Updater::getHistory(),
                    'backups' => Updater::getBackups(),
                    'deploy_key' => $u['role'] === 'sistem' ? Updater::getDeployKeyInfo() : null,
                ];
            }],
            'POST settings/updates/save' => ['perm' => 'settings.manage', 'fn' => function (array $u) {
                $body = Request::body();
                if ($u['role'] !== 'sistem') {
                    if (isset($body['maintenance_window'])) {
                        Settings::set(['maintenance_window' => (string) $body['maintenance_window']]);
                    }
                    Audit::log('settings.updates', $u);
                    return ['status' => Updater::publicStatus($u)];
                }

                Updater::saveSettings($body);
                Audit::log('settings.updates', $u);
                return [
                    'settings' => Updater::settings(),
                    'check' => Updater::check(true),
                ];
            }],
            'GET settings/updates/key' => ['perm' => 'updates.manage', 'fn' => fn() => [
                'deploy_key' => Updater::getDeployKeyInfo(),
            ]],
            'POST settings/updates/key/generate' => ['perm' => 'updates.manage', 'fn' => function (array $u) {
                $keyInfo = Updater::generateDeployKey();
                Audit::log('updates.key_generate', $u, null, ['fingerprint' => $keyInfo['fingerprint']]);
                return ['deploy_key' => $keyInfo];
            }],
            'POST settings/updates/check' => ['perm' => 'settings.manage', 'fn' => function (array $u) {
                if ($u['role'] !== 'sistem' && !Users::can($u, 'updates.manage')) {
                    throw ApiError::forbidden('Güncelleme kontrolü başlatma yetkiniz yok; yalnızca Sistem Yöneticisi çalıştırabilir.');
                }
                return ['check' => Updater::check(true)];
            }],
            'POST settings/updates/test' => ['perm' => 'settings.manage', 'fn' => function (array $u) {
                if ($u['role'] !== 'sistem' && !Users::can($u, 'updates.manage')) {
                    throw ApiError::forbidden('Bağlantı testi yetkiniz yok; yalnızca Sistem Yöneticisi çalıştırabilir.');
                }
                return ['test' => Updater::testConnection(Request::body())];
            }],
            'POST settings/updates/preflight' => ['perm' => 'settings.manage', 'fn' => fn() => [
                'preflight' => Updater::preflight(),
            ]],
            'POST settings/updates/apply' => ['perm' => 'settings.manage', 'fn' => function (array $u) use ($in) {
                if ($u['role'] !== 'sistem' && !Users::can($u, 'updates.manage')) {
                    throw ApiError::forbidden('Güncelleme uygulama yetkiniz yok; yalnızca Sistem Yöneticisi çalıştırabilir.');
                }
                $i = $in();
                $version = $i->str('version', 1, 32, 'Sürüm');
                $downloadUrl = $i->has('download_url') ? $i->str('download_url', 5, 2000, 'İndirme URL') : null;
                if ($downloadUrl !== null && $downloadUrl !== '') {
                    // Keyfi adresten kod yüklenmesini (ve iç ağa istek atılmasını) engelle.
                    try {
                        Updater::assertAllowedUrl($downloadUrl);
                    } catch (\RuntimeException $e) {
                        throw ApiError::validation('download_url', $e->getMessage());
                    }
                }
                $sha256 = $i->has('sha256') ? $i->str('sha256', 32, 128, 'SHA-256') : null;
                if ($sha256 !== null && $sha256 !== '' && !preg_match('/^[a-f0-9]{64}$/i', trim($sha256))) {
                    throw ApiError::validation('sha256', 'SHA-256 özeti 64 haneli onaltılık bir değer olmalı.');
                }
                /*
                 * Updater::apply() sebebi açıkça anlatan hatalar atıyor ("bu sürüm için
                 * yayınlanmış SHA-256 özeti yok" gibi). Yakalanmadığında kullanıcı
                 * "beklenmeyen bir sunucu hatası" görüyor ve ne yapacağını bilemiyordu.
                 */
                try {
                    return Updater::apply($version, $downloadUrl, $sha256, $u);
                } catch (\RuntimeException $e) {
                    throw new ApiError($e->getMessage(), 409, 'update_failed');
                }
            }],
            'POST settings/updates/rollback' => ['perm' => 'settings.manage', 'fn' => function (array $u) use ($in) {
                if ($u['role'] !== 'sistem' && !Users::can($u, 'updates.manage')) {
                    throw ApiError::forbidden('Geri alma yetkiniz yok; yalnızca Sistem Yöneticisi çalıştırabilir.');
                }
                $file = $in()->str('backup_file', 1, 255, 'Yedek dosyası');
                try {
                    return Updater::rollback($file, $u);
                } catch (\RuntimeException $e) {
                    throw new ApiError($e->getMessage(), 409, 'rollback_failed');
                }
            }],
            'GET settings/updates/logs' => ['perm' => 'settings.manage', 'fn' => fn() => [
                'logs' => Updater::getLogs(200),
            ]],

            /* =========================================================
             * AUTOPACK / YAMA DAĞITIM MERKEZİ (RIOT STİLİ)
             * ========================================================= */
            'GET autopack/status' => ['perm' => 'settings.manage', 'fn' => fn() => [
                'status' => AutoPack::getStatus(),
            ]],
            'POST autopack/scan' => ['perm' => 'settings.manage', 'fn' => function () {
                try {
                    return ['scan' => AutoPack::scanStaging()];
                } catch (\RuntimeException $e) {
                    throw new ApiError($e->getMessage(), 400);
                }
            }],
            'POST autopack/sync' => ['perm' => 'settings.manage', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $path = $i->has('client_path') ? $i->str('client_path', 1, 500, 'Client Yolu') : null;
                try {
                    return AutoPack::syncFromClient($path);
                } catch (\RuntimeException $e) {
                    throw new ApiError($e->getMessage(), 400);
                }
            }],
            'POST autopack/publish' => ['perm' => 'settings.manage', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $ver = $i->str('version', 1, 32, 'Sürüm');
                $note = $i->has('changelog') ? $i->str('changelog', 0, 5000, 'Değişiklik Notu') : '';
                try {
                    return AutoPack::publish($ver, $note, $u);
                } catch (\RuntimeException $e) {
                    throw new ApiError($e->getMessage(), 400);
                }
            }],
            /*
             * Yayın parça parça yürütülür. 2-3 GB'lık bir client paketi tek istekte
             * sıkıştırılamaz; start ile iş kurulur, step ile bütçe dolana kadar işlenir,
             * arayüz bitene kadar step'i yeniden çağırır.
             */
            'POST autopack/publish/start' => ['perm' => 'settings.manage', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $ver = $i->str('version', 1, 32, 'Sürüm');
                $note = $i->has('changelog') ? $i->str('changelog', 0, 5000, 'Değişiklik Notu') : '';
                try {
                    return AutoPack::publishStart($ver, $note, $u);
                } catch (\RuntimeException $e) {
                    throw new ApiError($e->getMessage(), 400);
                }
            }],
            'POST autopack/publish/step' => ['perm' => 'settings.manage', 'fn' => function () {
                try {
                    return AutoPack::publishStep();
                } catch (\RuntimeException $e) {
                    throw new ApiError($e->getMessage(), 400);
                }
            }],
            'GET autopack/publish/progress' => ['perm' => 'settings.manage', 'fn' => fn() => AutoPack::publishProgress()],
            'POST autopack/publish/cancel' => ['perm' => 'settings.manage', 'fn' => function (array $u) {
                try {
                    return AutoPack::publishCancel($u);
                } catch (\RuntimeException $e) {
                    throw new ApiError($e->getMessage(), 400);
                }
            }],
            // Hazırlanmış sürümü canlıya alır: yalnızca crcversion değişir, dosya taşınmaz.
            'POST autopack/activate' => ['perm' => 'settings.manage', 'fn' => function (array $u) use ($in) {
                $ver = $in()->str('version', 1, 32, 'Sürüm');
                try {
                    return AutoPack::activate($ver, $u);
                } catch (\RuntimeException $e) {
                    throw new ApiError($e->getMessage(), 400);
                }
            }],
            /*
             * Onay bekleyen sürümü canlıya almadan test etme: ayrı bir launcher yapılandırması
             * yazılır, oyuncuların gördüğü config'e dokunulmaz.
             */
            // Yayın klasörü adaylarını bulur: SSH veya Plesk CLI gerekmeden docroot seçimi.
            'GET autopack/docroot-candidates' => ['perm' => 'settings.manage', 'fn' => fn() => AutoPack::docrootCandidates()],
            'GET autopack/test-config' => ['perm' => 'settings.manage', 'fn' => fn() => AutoPack::testConfigStatus()],
            'POST autopack/test-config' => ['perm' => 'settings.manage', 'fn' => function () use ($in) {
                try {
                    return AutoPack::writeTestConfig($in()->str('version', 1, 32, 'Sürüm'));
                } catch (\RuntimeException $e) {
                    throw new ApiError($e->getMessage(), 400);
                }
            }],
            'POST autopack/test-config/remove' => ['perm' => 'settings.manage', 'fn' => fn() => AutoPack::removeTestConfig()],
            // Launcher telemetrisi: güncelleme gerçekten iniyor mu?
            'GET autopack/telemetry' => ['perm' => 'settings.manage', 'fn' => function () use ($q) {
                return AutoPack::telemetry($q()->int('hours', 1, 720, 'Saat', 24));
            }],
            'POST autopack/rollback' => ['perm' => 'settings.manage', 'fn' => function (array $u) use ($in) {
                $ver = $in()->str('version', 1, 32, 'Sürüm');
                try {
                    return AutoPack::rollback($ver, $u);
                } catch (\RuntimeException $e) {
                    throw new ApiError($e->getMessage(), 400);
                }
            }],
            'GET autopack/news' => ['perm' => 'settings.manage', 'fn' => fn() => [
                'news' => AutoPack::getNews(),
            ]],
            'POST autopack/news' => ['perm' => 'settings.manage', 'fn' => function (array $u) {
                $data = Request::body();
                try {
                    AutoPack::saveNews(is_array($data) ? $data : []);
                    return ['ok' => true, 'message' => 'Patcher haberleri başarıyla güncellendi.'];
                } catch (\RuntimeException $e) {
                    throw new ApiError($e->getMessage(), 400);
                }
            }],
            'POST autopack/image' => ['perm' => 'settings.manage', 'fn' => function (array $u) {
                $target = (string) ($_POST['target'] ?? '');
                try {
                    if (!empty($_FILES['file'])) {
                        return AutoPack::saveImage($target, $_FILES['file']);
                    }
                    $body = Request::body();
                    if (is_array($body) && !empty($body['data_url'])) {
                        return AutoPack::saveImageBase64((string)($body['target'] ?? $target), (string)$body['data_url']);
                    }
                    throw new ApiError("Yüklenecek görsel verisi bulunamadı.", 400);
                } catch (\RuntimeException $e) {
                    throw new ApiError($e->getMessage(), 400);
                }
            }],
            'POST autopack/upload-zip' => ['perm' => 'settings.manage', 'fn' => function (array $u) {
                if (empty($_FILES['file'])) {
                    throw new ApiError("Dosya sunucuya ulaşmadı (boyut limiti aşılmış olabilir). Lütfen tekrar deneyin.", 400);
                }
                try {
                    $origName = (string) ($_FILES['file']['name'] ?? 'upload.zip');
                    if (!str_ends_with(strtolower($origName), '.zip')) {
                        return AutoPack::uploadChunk((int) ($u['id'] ?? 1), 'single_' . bin2hex(random_bytes(8)), $origName, 0, 1, $_FILES['file']);
                    }
                    return AutoPack::extractZipToStaging($_FILES['file']);
                } catch (\RuntimeException $e) {
                    throw new ApiError($e->getMessage(), 400);
                }
            }],
            'POST autopack/upload-chunk' => ['perm' => 'settings.manage', 'fn' => function (array $u) use ($in) {
                $i = $in();
                if (empty($_FILES['chunk'])) {
                    throw new ApiError("Dosya parçası alınamadı.", 400);
                }
                try {
                    return AutoPack::uploadChunk(
                        (int) ($u['id'] ?? 1),
                        $i->str('upload_id', 8, 64, 'Yükleme ID'),
                        $i->str('name', 1, 500, 'Dosya adı'),
                        $i->int('index', 0, 200000, 'Parça sırası'),
                        $i->int('total', 1, 200000, 'Toplam parça'),
                        $_FILES['chunk']
                    );
                } catch (\RuntimeException $e) {
                    throw new ApiError($e->getMessage(), 400);
                }
            }],
            'POST autopack/settings' => ['perm' => 'settings.manage', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $patchUrl = null;
                if ($i->has('patch_url')) {
                    $patchUrl = $i->str('patch_url', 0, 500, 'Yama Adresi');
                } elseif ($i->has('base_url')) {
                    $patchUrl = $i->str('base_url', 0, 500, 'Yama Adresi');
                }

                $clientPath = $i->has('client_path') ? $i->str('client_path', 0, 500, 'Client Yolu') : null;
                $runPath = $i->has('run_path') ? $i->str('run_path', 1, 100, 'Çalıştırma Yolu') : null;

                // Yayın klasörü: patcher'ın web'den servis edildiği dizin.
                $publicDir = $i->has('public_dir') ? $i->str('public_dir', 0, 500, 'Yayın Klasörü') : null;

                try {
                    $saved = AutoPack::saveSettings($patchUrl, $clientPath, $runPath, $publicDir);
                } catch (\RuntimeException $e) {
                    throw ApiError::validation('public_dir', $e->getMessage());
                }
                return [
                    'ok' => true,
                    'message' => 'OtoPack ayarları başarıyla kaydedildi.',
                    'settings' => $saved,
                    'base_url' => AutoPack::getBaseUrl(),
                    'patch_url' => AutoPack::getBaseUrl(),
                    'public_dir' => AutoPack::publicDir(),
                ];
            }],

            'POST terminal/mysql' => ['perm' => 'terminal', 'fn' => fn(array $u) => Mysql::prepare(Ssh::connect(null, null, $u), $u)],
            'POST terminal/open' => ['perm' => 'terminal', 'fn' => function (array $u) use ($in) {
                $i = $in();
                return Terminal::open($u, $i->int('tab', 1, 20, 'tab', 1), $i->int('cols', 1, 1000, 'cols', 120), $i->int('rows', 1, 500, 'rows', 32));
            }],
            'GET terminal/stream' => ['perm' => 'terminal', 'fn' => fn(array $u) => Terminal::stream($u, (string) Request::query('sid', ''))],
            'POST terminal/input' => ['perm' => 'terminal', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $msg = [];
                if ($i->has('d')) {
                    $msg['d'] = $i->any('d', 65536, 'Girdi');
                }
                if ($i->has('cols') && $i->has('rows')) {
                    $msg['cols'] = $i->int('cols', 20, 500);
                    $msg['rows'] = $i->int('rows', 5, 200);
                }
                if ($msg) {
                    Terminal::input($u, $i->str('sid', 32, 32), $msg);
                }
                return [];
            }],
            'POST terminal/close' => ['perm' => 'terminal', 'fn' => function (array $u) use ($in) {
                $i = $in();
                Terminal::close($u, $i->str('sid', 32, 32), $i->bool('kill'));
                return [];
            }],
            /* ---------------- operations (devops & troubleshooting) ---------------- */
            'GET ops/syserr' => ['perm' => 'logs.read', 'fn' => fn() => Operations::syserrOverview(Ssh::connect())],
            'POST ops/syserr/clear-all' => ['perm' => 'logs.clear', 'fn' => fn(array $u) => Operations::clearAllSyserr(Ssh::connect(null, null, $u), $u)],
            'GET ops/crashes' => ['perm' => 'logs.read', 'fn' => fn() => ['crashes' => Operations::crashList(Ssh::connect())]],
            'POST ops/crashes/analyze' => ['perm' => 'logs.read', 'fn' => fn(array $u) => Operations::crashAnalyze(Ssh::connect(null, null, $u), $in()->str('file', 1, 500, 'Core dosyası'))],
            'POST ops/crashes/delete' => ['perm' => 'logs.clear', 'fn' => function (array $u) use ($in) {
                Operations::crashDelete(Ssh::connect(null, null, $u), $in()->str('file', 1, 500, 'Core dosyası'), $u);
                return ['deleted' => true];
            }],
            'POST ops/crashes/ai' => ['perm' => 'logs.read', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $log = $i->any('log', 100000, 'Log içeriği');
                $log = mb_convert_encoding($log, 'UTF-8', 'UTF-8');
                return ['ai' => Ai::analyzeError($i->str('type', 1, 50, 'Hata türü'), $log, $i->raw('extra', []))];
            }],
            'POST ops/crash/diagnose' => ['perm' => 'logs.read', 'fn' => function (array $u) use ($in) {
                $ssh = Ssh::connect(null, null, $u);
                $file = $in()->str('file', 1, 500, 'Core dosyası');
                return Operations::crashAiDiagnose($ssh, $file, $u);
            }],
            'GET ops/crashes/groups' => ['perm' => 'logs.read', 'fn' => function () {
                $status = Request::query('status', '');
                $service = Request::query('service', '');
                $filters = array_filter(['status' => $status, 'service' => $service]);
                return Operations::listCrashGroups($filters);
            }],
            'POST ops/crashes/group-status' => ['perm' => 'logs.clear', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $sig = $i->str('signature', 1, 64, 'İmza');
                $status = $i->enum('status', ['open', 'incelendi', 'kabul'], 'Durum');
                return Operations::updateCrashGroupStatus($sig, $status, $u);
            }],
            'POST ops/crashes/group-delete' => ['perm' => 'logs.clear', 'fn' => function (array $u) use ($in) {
                $sig = $in()->str('signature', 1, 64, 'İmza');
                return Operations::deleteCrashGroup($sig, $u);
            }],
            'POST ops/crashes/group-scan' => ['perm' => 'logs.read', 'fn' => function (array $u) {
                $ssh = Ssh::connect(null, null, $u);
                return Operations::scanAndGroupCrashes($ssh);
            }],
            'GET ops/resources/trends' => ['perm' => 'dashboard', 'fn' => function () use ($q) {
                $win = $q()->int('window', 3600, 7 * 86400, 'Zaman penceresi', 86400);
                return ['trends' => ResourceMonitor::getTrends($win)];
            }],
            'POST ops/resources/sample-now' => ['perm' => 'server.control', 'fn' => function (array $u) {
                $ssh = Ssh::connect(null, null, $u);
                $sampled = ResourceMonitor::sampleProcesses($ssh);
                $cleaned = ResourceMonitor::cleanupSamples();
                $trends = ResourceMonitor::getTrends(86400);
                $alerted = ResourceMonitor::checkAndAlertLeaks($trends);
                return [
                    'sampled_cores' => count($sampled),
                    'cleaned_rows' => $cleaned,
                    'alerted_cores' => $alerted,
                ];
            }],
            'GET ops/disk-health' => ['perm' => 'dashboard', 'fn' => function (array $u) {
                $ssh = Ssh::connect(null, null, $u);
                return DiskHealth::check($ssh);
            }],
            'POST ops/disk-health/check' => ['perm' => 'dashboard', 'fn' => function (array $u) {
                $ssh = Ssh::connect(null, null, $u);
                return DiskHealth::check($ssh);
            }],
            'GET timeline' => ['perm' => 'timeline.view', 'fn' => function () use ($q) {
                $query = $q();
                $filters = [
                    'since' => $query->int('since', 0, PHP_INT_MAX, 'Başlangıç', 0),
                    'until' => $query->int('until', 0, PHP_INT_MAX, 'Bitiş', 0),
                    'source' => $query->optStr('source', 1, 32),
                    'severity' => $query->optStr('severity', 1, 32),
                    'search' => $query->optStr('search', 1, 200),
                    'page' => $query->int('page', 1, 10000, 'Sayfa', 1),
                    'limit' => $query->int('limit', 1, 200, 'Limit', 50),
                ];
                return Timeline::list(array_filter($filters, fn($v) => $v !== null && $v !== '' && $v !== 0) + [
                    'since' => $filters['since'] ?: null,
                    'until' => $filters['until'] ?: null,
                    'page' => $filters['page'],
                    'limit' => $filters['limit'],
                ]);
            }],
            'POST timeline/note' => ['perm' => 'timeline.note', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $text = $i->str('text', 1, 2000, 'Not');
                $sourceRef = $i->optStr('source_ref', 1, 128);
                return Timeline::addNote($u, $text, $sourceRef);
            }],
            'GET timeline/export' => ['perm' => 'timeline.view', 'fn' => function () use ($q) {
                $query = $q();
                $filters = [
                    'since' => $query->int('since', 0, PHP_INT_MAX, 'Başlangıç', 0),
                    'until' => $query->int('until', 0, PHP_INT_MAX, 'Bitiş', 0),
                    'source' => $query->optStr('source', 1, 32),
                    'severity' => $query->optStr('severity', 1, 32),
                    'search' => $query->optStr('search', 1, 200),
                ];
                return [
                    'filename' => 'timeline_' . date('Ymd_His') . '.csv',
                    'csv' => Timeline::exportCsv(array_filter($filters, fn($v) => $v !== null && $v !== '' && $v !== 0)),
                ];
            }],
            /* ---------------- serverinfo (Faz 8) ---------------- */
            'GET serverinfo/card' => ['perm' => 'serverinfo.view', 'fn' => function (array $u) use ($q) {
                $maskIps = $q()->optStr('mask_ips', 1, 10) !== '0';
                $latest = ServerCard::getLatestSnapshot();
                if ($latest) {
                    $card = json_decode($latest['card_json'], true) ?: [];
                    return [
                        'ok' => true,
                        'has_snapshot' => true,
                        'snapshot_id' => (int)$latest['id'],
                        'created_at' => (int)$latest['created_at'],
                        'summary_hash' => $latest['summary_hash'],
                        'card' => $card,
                    ];
                }
                $server = Servers::current();
                if (empty($server['host'])) {
                    return [
                        'ok' => true,
                        'has_snapshot' => false,
                        'configured' => false,
                        'card' => ServerCard::unconfiguredCard(),
                        'message' => 'Sunucu bağlantısı yapılandırılmadı.',
                    ];
                }
                $ssh = Ssh::connect(null, null, $u);
                $card = ServerCard::collect($ssh, $maskIps);
                return [
                    'ok' => true,
                    'has_snapshot' => false,
                    'configured' => true,
                    'summary_hash' => ServerCard::computeSummaryHash($card),
                    'card' => $card,
                ];
            }],
            'POST serverinfo/card/snapshot' => ['perm' => 'serverinfo.view', 'fn' => function (array $u) {
                $server = Servers::current();
                if (empty($server['host'])) {
                    throw new ApiError('Sunucu yapılandırılmadı.', 400);
                }
                $ssh = Ssh::connect(null, null, $u);
                $card = ServerCard::collect($ssh, true);
                $saved = ServerCard::saveSnapshot($card);
                Audit::log('serverinfo.snapshot', $u, 'server_cards:' . $saved['id'], ['summary_hash' => $saved['summary_hash']]);
                return ['ok' => true, 'snapshot' => $saved, 'card' => $card];
            }],
            'GET serverinfo/card/history' => ['perm' => 'serverinfo.view', 'fn' => function () use ($q) {
                $limit = $q()->int('limit', 1, 100, 'Limit', 20);
                return ['ok' => true, 'items' => ServerCard::listSnapshots($limit)];
            }],
            'GET serverinfo/card/diff' => ['perm' => 'serverinfo.view', 'fn' => function () use ($q) {
                $query = $q();
                $oldId = $query->int('old_id', 0, PHP_INT_MAX, 'Eski ID', 0);
                $newId = $query->int('new_id', 0, PHP_INT_MAX, 'Yeni ID', 0);

                $oldSnap = $oldId > 0 ? ServerCard::getSnapshot($oldId) : null;
                $newSnap = $newId > 0 ? ServerCard::getSnapshot($newId) : null;

                if (!$newSnap) {
                    $recent = ServerCard::listSnapshots(2);
                    if (count($recent) < 2) {
                        return ['ok' => true, 'has_diff' => false, 'message' => 'Farkı karşılaştırmak için en az 2 anlık görüntü gereklidir.'];
                    }
                    $newSnap = ServerCard::getSnapshot((int)$recent[0]['id']);
                    $oldSnap = ServerCard::getSnapshot((int)$recent[1]['id']);
                }
                if (!$oldSnap) {
                    return ['ok' => true, 'has_diff' => false, 'message' => 'Karşılaştırılacak eski anlık görüntü bulunamadı.'];
                }
                $oldCard = json_decode($oldSnap['card_json'], true) ?: [];
                $newCard = json_decode($newSnap['card_json'], true) ?: [];
                $diff = ServerCard::diff($oldCard, $newCard);
                return [
                    'ok' => true,
                    'has_diff' => true,
                    'old_id' => (int)$oldSnap['id'],
                    'old_created_at' => (int)$oldSnap['created_at'],
                    'new_id' => (int)$newSnap['id'],
                    'new_created_at' => (int)$newSnap['created_at'],
                    'diff' => $diff,
                ];
            }],
            'GET serverinfo/card/export' => ['perm' => 'serverinfo.view', 'fn' => function () use ($q) {
                $query = $q();
                $id = $query->int('id', 0, PHP_INT_MAX, 'ID', 0);
                $format = $query->optStr('format', 1, 16) ?: 'json';
                $format = in_array(strtolower($format), ['json', 'markdown', 'md'], true) ? strtolower($format) : 'json';
                if ($format === 'md') $format = 'markdown';

                $snap = $id > 0 ? ServerCard::getSnapshot($id) : ServerCard::getLatestSnapshot();
                if (!$snap) {
                    throw new ApiError('Dışa aktarılacak sunucu kartı anlık görüntüsü bulunamadı.', 404);
                }
                $card = json_decode($snap['card_json'], true) ?: [];
                $content = ServerCard::export($card, $format);
                return [
                    'ok' => true,
                    'format' => $format,
                    'content' => $content,
                    'summary_hash' => $snap['summary_hash'],
                    'created_at' => (int)$snap['created_at'],
                ];
            }],

            'POST ops/quest/compile' => ['perm' => 'files.write', 'fn' => fn(array $u) => Operations::questCompile(Ssh::connect(null, null, $u), $in()->str('file', 1, 250, 'Quest dosyası'), $u)],
            'GET ops/quest/list' => ['perm' => 'files.read', 'fn' => fn() => Operations::questList(Ssh::connect())],
            'GET ops/quest/read' => ['perm' => 'files.read', 'fn' => fn(array $u) => Operations::questRead(Ssh::connect(), $q()->str('file', 1, 250, 'Dosya'), $u)],
            'GET proto/check' => ['perm' => 'files.read', 'fn' => fn(array $u) => Proto::inspect(Ssh::connect(), $u, $q()->enum('kind', array_keys(Proto::KINDS), 'Tür'))],
            'GET proto/find' => ['perm' => 'files.read', 'fn' => function (array $u) use ($q) {
                $i = $q();
                return Proto::search(Ssh::connect(), $u, $i->enum('kind', array_keys(Proto::KINDS), 'Tür'), $i->str('q', 1, 100, 'Arama'));
            }],
            'GET proto/fix-plan' => ['perm' => 'files.read', 'fn' => function (array $u) use ($q) {
                $i = $q();
                return Proto::fixPlan(
                    Ssh::connect(), $u,
                    $i->enum('kind', array_keys(Proto::KINDS), 'Tür'),
                    $i->int('line', 1, 10_000_000, 'Satır'),
                    $i->enum('type', ['columns', 'vnum', 'duplicate', 'orphan_name', 'missing_name'], 'Sorun türü'),
                );
            }],
            'POST proto/fix' => ['perm' => 'files.write', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $ops = $i->raw('ops');
                if (!is_array($ops) || $ops === [] || count($ops) > 1000 || array_filter($ops, static fn($o) => !is_array($o))) {
                    throw ApiError::validation('ops', 'Düzeltme listesi geçersiz (en fazla 1000).');
                }
                $ops = array_map(static fn(array $o) => [
                    'op' => is_string($o['op'] ?? null) ? $o['op'] : '',
                    'line' => (int) ($o['line'] ?? 0),
                    'hash' => is_string($o['hash'] ?? null) ? $o['hash'] : '',
                    'col' => (int) ($o['col'] ?? -1),
                    'value' => is_string($o['value'] ?? null) ? substr($o['value'], 0, 1024) : null,
                    'vnum' => is_string($o['vnum'] ?? null) ? substr($o['vnum'], 0, 32) : null,
                ], array_values($ops));
                return Proto::fix(
                    Ssh::connect(null, null, $u), $u,
                    $i->enum('kind', array_keys(Proto::KINDS), 'Tür'),
                    $i->enum('file', array_keys(Proto::FIX_OPS), 'Dosya'),
                    $ops,
                    $i->bool('dry_run'),
                );
            }],
            'POST proto/save' => ['perm' => 'files.write', 'fn' => function (array $u) use ($in) {
                $i = $in();
                return Proto::save(
                    Ssh::connect(null, null, $u), $u,
                    $i->enum('kind', array_keys(Proto::KINDS), 'Tür'),
                    $i->str('vnum', 1, 32, 'vnum'),
                    $i->int('col', 1, 500, 'Sütun'),
                    (string) ($i->raw('old') ?? ''),
                    $i->any('value', 1024, 'Değer'),
                );
            }],
            'POST ops/quest/save' => ['perm' => 'files.write', 'fn' => fn(array $u) => Operations::questSave(Ssh::connect(null, null, $u), $in()->str('file', 1, 250, 'Quest dosyası'), (string) ($in()->raw('content') ?? ''), $u)],
            // backupsList() zaten ['backups' => [...], 'count' => N] döndürüyor; bir kez daha
            // sarmalanınca istemciye {"backups":{"backups":[...]}} gidiyordu ve arayüz listeyi
            // dizi sanıp length'ine baktığı için hep "yedek yok" diyordu.
            'GET ops/backups' => ['perm' => 'settings.manage', 'fn' => fn() => Operations::backupsList(Ssh::connect())],
            'POST ops/backups/create' => ['perm' => 'settings.manage', 'fn' => fn(array $u) => Operations::backupCreate(Ssh::connect(null, null, $u), $in()->enum('type', ['all', 'db', 'files'], 'Yedek türü'), $u)],
            'POST ops/backups/delete' => ['perm' => 'settings.manage', 'fn' => function (array $u) use ($in) {
                Operations::backupDelete(Ssh::connect(null, null, $u), $in()->str('path', 1, 500, 'Yedek yolu'), $u);
                return ['deleted' => true];
            }],
            'POST ops/backups/restore' => ['perm' => 'settings.manage', 'fn' => fn(array $u) => Operations::backupRestore(Ssh::connect(null, null, $u), $in()->str('path', 1, 500, 'Yedek yolu'), $u, $in()->bool('confirm'))],
            'POST ops/backups/test-restore' => ['perm' => 'settings.manage', 'fn' => fn(array $u) => Operations::backupTestRestore(Ssh::connect(null, null, $u), $in()->str('path', 1, 500, 'Yedek yolu'), $u)],
            /*
             * Yedeği oyun sunucusundan panel sunucusuna indirir: aynı makinede duran yedek,
             * disk ölünce yedek değildir.
             */
            'POST ops/backups/pull' => ['perm' => 'settings.manage', 'fn' => fn(array $u) => Operations::backupPull(Ssh::connect(null, null, $u), $in()->str('path', 1, 500, 'Yedek yolu'), $u)],
            'GET ops/backups/offsite' => ['perm' => 'settings.manage', 'fn' => fn() => Operations::offsiteList()],
            'POST ops/backups/offsite/delete' => ['perm' => 'settings.manage', 'fn' => fn(array $u) => Operations::offsiteDelete($in()->str('name', 1, 200, 'Dosya adı'), $u)],
            'POST ops/backups/verify-sha256' => ['perm' => 'settings.manage', 'fn' => fn(array $u) => Operations::backupVerifySha256(Ssh::connect(null, null, $u), $in()->str('path', 1, 500, 'Yedek yolu'))],
            'POST ops/diff' => ['perm' => 'files.read', 'fn' => fn(array $u) => Operations::fileDiff(Ssh::connect(), $in()->str('file1', 1, 500, 'Dosya 1'), $in()->optStr('file2', 0, 500), $u)],
            'GET ops/perf' => ['perm' => 'dashboard', 'fn' => fn() => Operations::performanceStats(Ssh::connect())],
            'GET ops/watchdog' => ['perm' => 'server.control', 'fn' => function (array $u) {
                $res = Operations::watchdogStatus(Ssh::connect(null, null, $u));
                $res['worker'] = Worker::health();
                return $res;
            }],
            'GET ops/worker' => ['perm' => 'server.control', 'fn' => fn() => [
                'health' => Worker::health(),
                'tasks' => Db::configured() ? Db::all('SELECT id, name, active, interval_sec, last_run_at, last_status, last_error, error_count, next_run_at FROM scheduled_tasks ORDER BY id ASC') : [],
                'recent_runs' => Db::configured() ? Db::all('SELECT id, task_name, started_at, finished_at, status, duration_ms, LEFT(output, 200) as summary FROM task_runs ORDER BY id DESC LIMIT 20') : [],
            ]],
            'GET tasks' => ['perm' => 'dashboard', 'fn' => fn() => Worker::listTasks()],
            'POST tasks/run-now' => ['perm' => 'settings.manage', 'fn' => fn(array $u) => Worker::runNow($in()->int('id', 1), $u)],
            'POST tasks/toggle' => ['perm' => 'settings.manage', 'fn' => fn(array $u) => Worker::toggleTask($in()->int('id', 1), $in()->bool('active'), $u)],
            'POST tasks/update' => ['perm' => 'settings.manage', 'fn' => fn(array $u) => Worker::updateTask($in()->int('id', 1), $in()->int('interval_sec', 10, 604800), $in()->bool('active'), $u)],
            'GET reports/summary' => ['perm' => 'dashboard', 'fn' => fn() => Reports::summary($q()->optStr('period', 1, 10) ?: '7d')],
            'GET reports/export' => ['perm' => 'audit.view', 'fn' => function () use ($q) {
                $type = $q()->optStr('type', 1, 32) ?: 'summary';
                $period = $q()->optStr('period', 1, 10) ?: '7d';
                return [
                    'filename' => 'report_' . $type . '_' . date('Ymd_His') . '.csv',
                    'csv' => Reports::exportCsv($type, $period),
                ];
            }],
            'POST ops/watchdog/tick' => ['perm' => 'server.control', 'fn' => fn(array $u) => Operations::watchdogTick(Ssh::connect(null, null, $u), $u)],
            'POST ops/watchdog/toggle' => ['perm' => 'server.control', 'fn' => function (array $u) use ($in) {
                $en = $in()->bool('enabled');
                Settings::set(['watchdog_enabled' => $en ? '1' : '0']);
                Audit::log('watchdog.toggle', $u, $en ? 'enabled' : 'disabled');
                return ['enabled' => $en];
            }],

            /* ---------------- events & alerts ---------------- */
            'GET events' => ['perm' => 'dashboard', 'fn' => function () use ($q) {
                $query = $q();
                $filters = array_filter([
                    'status' => $query->has('status') ? $query->str('status', 1, 24) : null,
                    'severity' => $query->has('severity') ? $query->str('severity', 1, 16) : null,
                    'type' => $query->has('type') ? $query->str('type', 1, 64) : null,
                ]);
                $limit = $query->int('limit', 1, 200, 'Limit', 50);
                $offset = $query->int('offset', 0, PHP_INT_MAX, 'Offset', 0);
                return Events::list($filters, $limit, $offset) + ['summary' => Events::summary()];
            }],
            'GET events/summary' => ['perm' => 'dashboard', 'fn' => fn() => [
                'summary' => Events::summary(),
            ]],
            'POST events/ack' => ['perm' => 'server.control', 'fn' => function (array $u) use ($in) {
                $id = $in()->int('id', 1, PHP_INT_MAX, 'Olay ID');
                $ok = Events::acknowledge($id, $u);
                if (!$ok) {
                    throw ApiError::notFound('Olay bulunamadı veya onaylanamaz durumda.');
                }
                return ['acknowledged' => true, 'id' => $id];
            }],
            'POST events/resolve' => ['perm' => 'server.control', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $id = $i->int('id', 1, PHP_INT_MAX, 'Olay ID');
                $note = $i->has('note') ? $i->str('note', 0, 500) : null;
                $ok = Events::resolve($id, $u, $note);
                if (!$ok) {
                    throw ApiError::notFound('Olay bulunamadı veya zaten çözülmüş.');
                }
                return ['resolved' => true, 'id' => $id];
            }],
            'GET events/channels' => ['perm' => 'server.control', 'fn' => fn() => [
                'channels' => Events::listChannels(),
            ]],

            /* ---------------- K1: Protection & Monitoring ---------------- */
            'GET protection/summary' => ['perm' => 'protection.view', 'fn' => function (array $u) {
                $srv = Servers::current();
                return Protection::summary('default', (int) $srv['id']);
            }],
            'GET protection/paths' => ['perm' => 'protection.view', 'fn' => function (array $u) {
                $srv = Servers::current();
                return ['paths' => Protection::listPaths('default', (int) $srv['id'])];
            }],
            'POST protection/paths/add' => ['perm' => 'protection.manage', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $srv = Servers::current();
                $p = Protection::registerPath(
                    'default',
                    (int) $srv['id'],
                    $i->str('path', 2, 500, 'Yol'),
                    $i->enum('path_type', ['file', 'directory'], 'Yol türü'),
                    $i->bool('is_recursive'),
                    $i->optStr('description', 0, 255) ?? ''
                );
                Audit::log('protection.path_add', $u, $p['path']);
                return ['path' => $p];
            }],
            'POST protection/paths/delete' => ['perm' => 'protection.manage', 'fn' => function (array $u) use ($in) {
                $srv = Servers::current();
                $id = $in()->int('id', 1, PHP_INT_MAX, 'ID');
                $ok = Protection::removePath('default', (int) $srv['id'], $id);
                Audit::log('protection.path_delete', $u, (string) $id);
                return ['deleted' => $ok];
            }],
            'GET protection/findings' => ['perm' => 'protection.view', 'fn' => function (array $u) use ($q) {
                $query = $q();
                $srv = Servers::current();
                $filters = array_filter([
                    'category' => $query->optStr('category', 1, 64),
                    'severity' => $query->optStr('severity', 1, 32),
                    'status' => $query->optStr('status', 1, 32),
                ]);
                if ($query->has('is_game_default')) {
                    $filters['is_game_default'] = $query->bool('is_game_default');
                }
                if ($query->has('risk_accepted')) {
                    $filters['risk_accepted'] = $query->bool('risk_accepted');
                }
                return ['findings' => Protection::listFindings('default', (int) $srv['id'], $filters)];
            }],
            'GET protection/finding' => ['perm' => 'protection.view', 'fn' => function (array $u) use ($q) {
                $srv = Servers::current();
                $findingId = $q()->str('finding_id', 5, 128, 'Bulgu ID');
                $f = Protection::getFinding('default', (int) $srv['id'], $findingId);
                if (!$f) {
                    throw ApiError::notFound('Bulgu bulunamadı.');
                }
                return ['finding' => $f];
            }],
            'POST protection/findings/accept-risk' => ['perm' => 'protection.manage', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $srv = Servers::current();
                $findingId = $i->str('finding_id', 5, 128, 'Bulgu ID');
                $reason = $i->str('reason', 5, 2000, 'Risk kabul gerekçesi');
                $isGameDefault = $i->bool('is_game_default');
                return Protection::acceptRisk('default', (int) $srv['id'], $findingId, $u['display_name'], $reason, $isGameDefault);
            }],
            'POST protection/findings/resolve' => ['perm' => 'protection.manage', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $srv = Servers::current();
                $findingId = $i->str('finding_id', 5, 128, 'Bulgu ID');
                $note = $i->optStr('note', 0, 1000) ?? '';
                return Protection::resolveFinding('default', (int) $srv['id'], $findingId, $u['display_name'], $note);
            }],
            'POST protection/exec-readonly' => ['perm' => 'protection.manage', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $srv = Servers::current();
                $cmdKey = $i->str('command_key', 1, 64, 'Komut anahtarı');
                $args = (array) ($i->has('args') ? $i->any('args', 4096) : []);
                $ssh = Ssh::connect(null, null, $u);
                if (isset($args['path'])) {
                    Protection::validateExecReadOnlyPath((string) $args['path'], $ssh);
                }
                return Protection::executeReadOnly($ssh, 'default', (int) $srv['id'], $cmdKey, $args, $u);
            }],

            /* ---------------- K2 integrity routes ---------------- */
            'GET integrity/baselines' => ['perm' => 'protection.view', 'fn' => function (array $u) {
                $srv = Servers::current();
                return ['baselines' => Protection::listBaselines('default', (int) $srv['id'])];
            }],
            'POST integrity/baselines/create' => ['perm' => 'protection.manage', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $srv = Servers::current();
                $path = $i->str('path', 2, 500, 'Dosya yolu');
                $sha256 = $i->str('sha256', 64, 64, 'SHA-256');
                $size = $i->int('size', 0, PHP_INT_MAX, 'Boyut');
                $fileType = $i->optStr('file_type', 1, 64) ?? 'regular';
                $perms = $i->optStr('permissions', 1, 10);
                return ['baseline' => Protection::createBaseline('default', (int) $srv['id'], $path, $sha256, $size, $fileType, $perms, $u['display_name'])];
            }],
            'POST integrity/baselines/approve' => ['perm' => 'protection.manage', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $srv = Servers::current();
                $id = $i->int('id', 1, PHP_INT_MAX, 'Baseline ID');
                return Protection::approveBaseline('default', (int) $srv['id'], $id, $u['display_name']);
            }],
            'POST integrity/verify' => ['perm' => 'protection.view', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $srv = Servers::current();
                $path = $i->str('path', 2, 500, 'Dosya yolu');
                return Protection::verifyIntegrity(Ssh::connect(null, null, $u), 'default', (int) $srv['id'], $path, $u);
            }],
            'GET integrity/exceptions' => ['perm' => 'protection.view', 'fn' => function (array $u) {
                $srv = Servers::current();
                return ['exceptions' => Protection::listExceptions('default', (int) $srv['id'])];
            }],
            'POST integrity/exceptions/add' => ['perm' => 'protection.manage', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $srv = Servers::current();
                $path = $i->str('path', 2, 500, 'Dosya yolu');
                $reason = $i->str('reason', 3, 500, 'Gerekçe');
                $isDynamic = $i->bool('is_game_dynamic');
                return ['exception' => Protection::addException('default', (int) $srv['id'], $path, $reason, $u['display_name'], $isDynamic)];
            }],
            'POST integrity/exceptions/delete' => ['perm' => 'protection.manage', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $srv = Servers::current();
                $id = $i->int('id', 1, PHP_INT_MAX, 'ID');
                return ['deleted' => Protection::removeException('default', (int) $srv['id'], $id)];
            }],

            /* ---------------- K3 audits routes ---------------- */
            'POST protection/audit/permissions' => ['perm' => 'protection.manage', 'fn' => function (array $u) {
                $srv = Servers::current();
                return Protection::auditPermissions(Ssh::connect(null, null, $u), 'default', (int) $srv['id'], $u);
            }],
            'POST protection/audit/ports' => ['perm' => 'protection.manage', 'fn' => function (array $u) {
                $srv = Servers::current();
                return Protection::auditListeningPorts(Ssh::connect(null, null, $u), 'default', (int) $srv['id'], $u);
            }],
            'POST protection/audit/secrets' => ['perm' => 'protection.manage', 'fn' => function (array $u) use ($in) {
                $srv = Servers::current();
                $webRoot = $in()->str('webroot', 2, 500, 'Web kök dizini');
                return Protection::auditWebSecrets(Ssh::connect(null, null, $u), 'default', (int) $srv['id'], $webRoot, $u);
            }],

            /* ---------------- K4 suspicious traces route ---------------- */
            'POST protection/scan/suspicious-traces' => ['perm' => 'protection.manage', 'fn' => function (array $u) use ($in) {
                $srv = Servers::current();
                $i = $in();
                $options = [
                    'scan_cron' => $i->bool('scan_cron'),
                    'scan_ssh_keys' => $i->bool('scan_ssh_keys'),
                    'scan_processes' => $i->bool('scan_processes'),
                    'scan_webshell' => $i->bool('scan_webshell'),
                    'web_path' => $i->optStr('web_path', 2, 500),
                ];
                return Protection::scanSuspiciousTraces(Ssh::connect(null, null, $u), 'default', (int) $srv['id'], $options, $u);
            }],

            /* ---------------- K5 versioning and rollback routes ---------------- */
            'GET integrity/versions' => ['perm' => 'protection.view', 'fn' => function (array $u) use ($q) {
                $srv = Servers::current();
                $path = $q()->str('path', 2, 500, 'Dosya yolu');
                return ['versions' => Protection::listFileVersions('default', (int) $srv['id'], $path)];
            }],
            'POST integrity/versions/create' => ['perm' => 'protection.manage', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $srv = Servers::current();
                $path = $i->str('path', 2, 500, 'Dosya yolu');
                $desc = $i->optStr('description', 0, 255) ?? '';
                return ['version' => Protection::createFileVersion(Ssh::connect(null, null, $u), 'default', (int) $srv['id'], $path, $u['display_name'], $desc)];
            }],
            'POST integrity/rollback/preview' => ['perm' => 'protection.manage', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $srv = Servers::current();
                $vId = $i->int('version_id', 1, PHP_INT_MAX, 'Sürüm ID');
                return Protection::previewRollback(Ssh::connect(null, null, $u), 'default', (int) $srv['id'], $vId, $u);
            }],
            'POST integrity/rollback/execute' => ['perm' => 'protection.manage', 'fn' => function (array $u) use ($in) {
                $i = $in();
                self::confirmIdentity($u, $i);
                $srv = Servers::current();
                $vId = $i->int('version_id', 1, PHP_INT_MAX, 'Sürüm ID');
                return Protection::executeRollback(Ssh::connect(null, null, $u), 'default', (int) $srv['id'], $vId, $u);
            }],

            /* ---------------- K6 encrypted export and drill routes ---------------- */
            'POST protection/backup/export' => ['perm' => 'protection.manage', 'fn' => function (array $u) use ($in) {
                $i = $in();
                self::confirmIdentity($u, $i);
                $srv = Servers::current();
                $passphrase = $i->str('passphrase', 8, 128, 'Şifreleme parolası');
                return Protection::exportEncryptedBackup('default', (int) $srv['id'], $passphrase, $u);
            }],
            'POST protection/backup/drill' => ['perm' => 'protection.manage', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $package = $i->str('package', 10, 10000000, 'Şifreli yedek paketi');
                $passphrase = $i->str('passphrase', 8, 128, 'Şifreleme parolası');
                return Protection::simulateRecoveryDrill($package, $passphrase, $u);
            }],

            /* ---------------- K7 score, reporting and terminal warning routes ---------------- */
            'GET protection/score' => ['perm' => 'protection.view', 'fn' => function (array $u) {
                $srv = Servers::current();
                return Protection::computeProtectionScore('default', (int) $srv['id']);
            }],
            'GET protection/report' => ['perm' => 'protection.view', 'fn' => function (array $u) use ($q) {
                $srv = Servers::current();
                $fmt = $q()->optStr('format', 1, 10) ?? 'json';
                $fmt = in_array(strtolower($fmt), ['csv', 'json'], true) ? strtolower($fmt) : 'json';
                $report = Protection::exportProtectionReport('default', (int) $srv['id'], $fmt);
                if ($fmt === 'csv') {
                    header('Content-Type: text/csv; charset=UTF-8');
                    header('Content-Disposition: attachment; filename="protection-report-' . date('Ymd-His') . '.csv"');
                    echo $report;
                    exit;
                }
                return ['report' => $report];
            }],
            'POST terminal/check-warning' => ['perm' => 'terminal', 'fn' => function (array $u) use ($in) {
                $cmd = $in()->str('command', 1, 4096, 'Komut');
                return ['warning' => Protection::checkTerminalCommandWarning($cmd)];
            }],
            'POST terminal/warning-decision' => ['perm' => 'terminal', 'fn' => function (array $u) use ($in) {
                $i = $in();
                $srv = Servers::current();
                $cmd = $i->str('command', 1, 4096, 'Komut');
                $decision = $i->enum('decision', ['confirmed', 'cancelled'], 'Karar');
                $reason = $i->optStr('reason', 0, 500) ?? '';
                Protection::logTerminalWarningDecision('default', (int) $srv['id'], $cmd, $decision, $reason, $u);
                return ['ok' => true];
            }],
        ];
    }

    /** Password (or a TOTP code for Google-only accounts) before sensitive changes. */
    private static function confirmIdentity(array $u, Input $i): void
    {
        if ($u['password_hash'] !== null) {
            if (!password_verify($i->any('password', 512), $u['password_hash'])) {
                throw ApiError::validation('password', 'Şifre hatalı.');
            }
            return;
        }
        $secret = Crypto::decrypt($u['totp_secret']) ?? '';
        $step = $secret !== '' ? Totp::verify($secret, $i->str('code', 0, 7), (int) $u['totp_last_step']) : null;
        if ($step === null) {
            throw ApiError::validation('code', 'Doğrulama kodu hatalı.');
        }
        Db::exec('UPDATE users SET totp_last_step = ? WHERE id = ?', [$step, $u['id']]);
    }

    /**
     * Scans the server and saves the best layout — but only while the layout was never set by a
     * person ('default' or earlier 'auto'), unless $force. A manual layout is never overwritten.
     */
    private static function autoDetect(array $u, bool $force): array
    {
        $result = Detect::run(Ssh::connect(null, null, $u));
        $source = Servers::profileSource(Servers::current());
        $applied = false;
        $error = null;
        if ($result['found'] && ($force || $source !== 'manual')) {
            try {
                Servers::saveProfile($result['profile'] + Servers::profile(Servers::current()), $u, 'auto');
                $applied = true;
            } catch (ApiError $e) {
                $error = 'Bulunan yapı kaydedilemedi: ' . $e->getMessage();
            }
        }
        return $result + ['applied' => $applied, 'skipped_manual' => $result['found'] && !$applied && $error === null, 'error' => $error, 'server' => Servers::view(Servers::current())];
    }

    private static function aiFile(array $u, string $id): string
    {
        if (!preg_match('/^[A-Za-z0-9_-]{8,40}$/', $id)) {
            throw ApiError::validation('id', 'Geçersiz istek.');
        }
        // old results are cleaned up by age
        foreach (glob(Config::storage('tmp/ai_*.json')) ?: [] as $f) {
            if (filemtime($f) < time() - 86400) {
                @unlink($f);
            }
        }
        return Config::storage('tmp/ai_' . (int) $u['id'] . '_' . $id . '.json');
    }

    private static function aiSettings(): array
    {
        return [
            'enabled' => (bool) Settings::get('ai_enabled'),
            'has_key' => (string) Settings::get('ai_api_key') !== '',
            'model' => Ai::model(),
            'provider' => Ai::provider(),
            'models' => Ai::MODELS,
        ];
    }

    private static function testConnection(?array $u, ?string $accept): array
    {
        $started = microtime(true);
        $ssh = Ssh::connect(null, $accept, $u);
        $r = $ssh->run('uname -srm; id -un; printf "%s\n" "${SHELL:-?}"; command -v tmux >/dev/null 2>&1 && echo tmux=1 || echo tmux=0', 20);
        $lines = array_values(array_filter(array_map('trim', explode("\n", $r['out']))));
        $tmux = in_array('tmux=1', $lines, true);
        $lines = array_values(array_filter($lines, static fn($l) => !str_starts_with($l, 'tmux=')));
        $ms = (int) round((microtime(true) - $started) * 1000);
        Audit::log('server.test', $u, $ssh->server['host'], ['ms' => $ms]);
        return [
            'system' => $lines[0] ?? '?',
            'user' => $lines[1] ?? '?',
            'shell' => $lines[2] ?? '?',
            'fingerprint' => $ssh->server['host_key'],
            'ms' => $ms,
            'freebsd' => str_starts_with($lines[0] ?? '', 'FreeBSD'),
            'tmux' => $tmux,
        ];
    }

    /** Used by the installer wizard (no signed-in user yet). */
    public static function installerTestConnection(): array
    {
        return self::testConnection(null, null);
    }
}
