<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;
use M2\Http\Input;
use PDO;
use PDOException;
use Throwable;

/**
 * Installation wizard backend. The browser session that completes the database step "owns" the
 * installation; nobody else can create the first administrator in the meantime.
 */
final class Installer
{
    private const DB_NAME_RE = '/^[A-Za-z0-9_]{1,64}$/';
    private const APP_DB_USER = 'panel_user';

    public static function hasLock(): bool
    {
        return is_file(Config::storage('installed.lock'));
    }

    public static function installed(): bool
    {
        return self::hasLock() && Db::configured();
    }

    public static function isLoopbackIp(string $ip): bool
    {
        return $ip === '127.0.0.1' || $ip === '::1' || str_starts_with($ip, '127.');
    }

    public static function isAllowedInstallerIp(string $ip): bool
    {
        $allowed = ['127.0.0.0/8', '::1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'];
        $extra = Config::get('install.allow_ips', []);
        if (is_string($extra) && trim($extra) !== '') {
            $extra = IpRules::parse($extra);
        }
        if (is_array($extra)) {
            $allowed = array_merge($allowed, $extra);
        }
        return IpRules::allowed($ip, $allowed);
    }

    /* ------------------------------------------------------------------ step 1 */

    public static function requirements(): array
    {
        $checks = [];
        $add = static function (string $key, string $label, bool $ok, string $detail, bool $required = true) use (&$checks) {
            $checks[] = compact('key', 'label', 'ok', 'detail', 'required');
        };
        $add('php', 'PHP 8.1 veya üstü', PHP_VERSION_ID >= 80100, 'Sürüm: ' . PHP_VERSION);
        foreach (['pdo_mysql' => 'MySQL (PDO)', 'sodium' => 'Sodium (şifreleme)', 'openssl' => 'OpenSSL', 'curl' => 'cURL (Google girişi)',
                  'mbstring' => 'mbstring (Türkçe karakter)', 'gd' => 'GD (profil fotoğrafı)', 'json' => 'JSON'] as $ext => $label) {
            $add('ext_' . $ext, $label, extension_loaded($ext), extension_loaded($ext) ? 'Yüklü' : "php.ini içinde extension=$ext satırını açın");
        }
        $add('vendor', 'Composer bağımlılıkları', is_file(dirname(__DIR__, 2) . '/vendor/autoload.php'), 'phpseclib');
        $storage = Config::storage();
        $add('storage', 'storage/ klasörü yazılabilir', is_writable($storage), $storage);
        $appDir = dirname(__DIR__);
        $local = $appDir . '/config.local.php';
        $add('config', 'app/ klasörü yazılabilir (ayar dosyası için)', is_file($local) ? is_writable($local) : is_writable($appDir), $local);
        $htaccess = is_file(dirname(__DIR__, 2) . '/.htaccess');
        $add('htaccess', 'Gizli klasörler web’e kapalı', $htaccess, $htaccess ? '.htaccess mevcut (Apache)' : 'Nginx kullanıyorsanız app/, storage/, vendor/ klasörlerini kapatın', false);
        $add('https', 'HTTPS', Http\Request::isHttps(), Http\Request::isHttps() ? 'Bağlantı şifreli' : 'Yerel ağda sorun değil; internete açarken HTTPS kullanın', false);
        $limit = (int) ini_get('max_execution_time');
        $add('timelimit', 'Uzun süreli istek (canlı terminal)', true, $limit === 0 ? 'Sınırsız' : "max_execution_time = {$limit} sn; terminal gerektiğinde otomatik yeniden bağlanır", false);

        return [
            'checks' => $checks,
            'ok' => !array_filter($checks, static fn($c) => $c['required'] && !$c['ok']),
        ];
    }

    /* ------------------------------------------------------------------ step 2: database */

    /** Tries the usual local defaults (Laragon/XAMPP: root without password) ONLY from loopback requests. */
    public static function detectDatabase(?string $clientIp = null): array
    {
        $clientIp ??= Http\Request::ip();
        if (!self::isLoopbackIp($clientIp)) {
            return ['found' => false];
        }
        foreach ([['127.0.0.1', 3306, 'root', ''], ['localhost', 3306, 'root', '']] as [$host, $port, $user, $pass]) {
            try {
                $pdo = Db::connect($host, $port, null, $user, $pass);
                return ['found' => true, 'host' => $host, 'port' => $port, 'user' => $user, 'server' => self::serverInfo($pdo)];
            } catch (PDOException) {
            }
        }
        return ['found' => false];
    }

    public static function testDatabase(Input $in): array
    {
        [$pdo, $c] = self::adminConnection($in);
        $name = self::dbName($in);
        $state = self::databaseState($pdo, $name);
        return ['server' => self::serverInfo($pdo), 'database' => $state, 'can_create_user' => self::canCreateUsers($pdo)];
    }

    /**
     * Creates the database (and optionally a dedicated MySQL user), applies the schema and writes
     * app/config.local.php. Returns whether an existing installation was found.
     */
    public static function setupDatabase(Input $in): array
    {
        [$pdo, $c] = self::adminConnection($in);
        $name = self::dbName($in);
        $state = self::databaseState($pdo, $name);
        if ($state['conflict']) {
            throw ApiError::validation('name', $state['message']);
        }
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

        $dbUser = $c['user'];
        $dbPass = $c['pass'];
        if ($in->bool('create_user') && self::canCreateUsers($pdo)) {
            $dbUser = self::APP_DB_USER;
            $dbPass = self::randomPassword();
            $hosts = ['localhost', '127.0.0.1', '::1'];
            $isLocal = in_array(strtolower((string) $c['host']), ['localhost', '127.0.0.1', '::1', ''], true);
            if (!$isLocal) {
                try {
                    $clientHost = (string) $pdo->query("SELECT SUBSTRING_INDEX(USER(), '@', -1)")->fetchColumn();
                    if ($clientHost !== '' && !in_array($clientHost, $hosts, true) && $clientHost !== '%') {
                        $hosts[] = $clientHost;
                    }
                } catch (\Throwable) {
                    // Fallback to local loopback hosts
                }
            }
            foreach ($hosts as $h) {
                $acct = "'" . $dbUser . "'@'" . $h . "'";
                $pdo->exec("CREATE USER IF NOT EXISTS $acct IDENTIFIED BY " . $pdo->quote($dbPass));
                $pdo->exec("ALTER USER $acct IDENTIFIED BY " . $pdo->quote($dbPass));
                $pdo->exec("GRANT ALL PRIVILEGES ON `$name`.* TO $acct");
            }
        }

        // Verify with the credentials the panel will actually use, then build the schema.
        try {
            $app = Db::connect($c['host'], $c['port'], $name, $dbUser, $dbPass);
        } catch (PDOException $e) {
            throw new ApiError('Veritabanı oluşturuldu ama panel kullanıcısıyla bağlanılamadı: ' . self::pdoMessage($e), 500, 'db_verify');
        }
        Db::use($app);
        Db::migrate();

        self::writeLocalConfig(['db' => [
            'host' => $c['host'], 'port' => $c['port'], 'name' => $name, 'user' => $dbUser, 'pass' => $dbPass,
        ]]);
        Config::load(dirname(__DIR__) . '/config.local.php');

        $owner = Crypto::token(32);
        Session::set('install_owner', $owner);
        file_put_contents(Config::storage('install.owner'), Crypto::hash($owner), LOCK_EX);

        $admins = (int) Db::value("SELECT COUNT(*) FROM users WHERE role = 'admin'");
        return ['database' => $name, 'db_user' => $dbUser, 'dedicated_user' => $dbUser === self::APP_DB_USER, 'existing_admins' => $admins];
    }

    /* ------------------------------------------------------------------ step 3+ */

    public static function requireOwner(): void
    {
        $file = Config::storage('install.owner');
        $token = Session::get('install_owner');
        if (!is_file($file) || !is_string($token) || !hash_equals(trim((string) file_get_contents($file)), Crypto::hash($token))) {
            throw new ApiError('Kurulum oturumu doğrulanamadı. Veritabanı adımından tekrar başlayın.', 403, 'install_owner');
        }
        if (!Db::configured()) {
            throw new ApiError('Önce veritabanı adımını tamamlayın.', 409, 'install_order');
        }
    }

    public static function createAdmin(Input $in): array
    {
        self::requireOwner();
        if ((int) Db::value("SELECT COUNT(*) FROM users WHERE role = 'admin'") > 0) {
            throw new ApiError('Bu veritabanında zaten bir yönetici var.', 409, 'admin_exists');
        }
        $password = $in->any('password', 512, 'Şifre');
        if ($password !== $in->any('password_confirm', 512)) {
            throw ApiError::validation('password_confirm', 'Şifreler eşleşmiyor.');
        }
        $user = Users::create([
            'username' => $in->str('username', 3, 32, 'Kullanıcı adı'),
            'display_name' => $in->str('display_name', 1, 60, 'Ad soyad'),
            'email' => $in->str('email', 0, 190, 'E-posta'),
            'role' => 'admin',
            'password' => $password,
        ], null);
        Session::set('install_admin', (int) $user['id']);
        return ['user' => Users::publicView($user)];
    }

    public static function finish(): array
    {
        self::requireOwner();
        $adminId = Session::get('install_admin');
        if ((int) Db::value("SELECT COUNT(*) FROM users WHERE role = 'admin'") === 0) {
            throw new ApiError('Önce yönetici hesabını oluşturun.', 409, 'install_order');
        }
        Servers::current(); // make sure the server row exists
        file_put_contents(Config::storage('installed.lock'), date('c') . "\n", LOCK_EX);
        @unlink(Config::storage('install.owner'));
        Session::forget('install_owner');
        Audit::log('install.finish', is_int($adminId) ? Users::find($adminId) : null);

        // Sign the new administrator in so the wizard can go straight to the panel.
        if (is_int($adminId) && ($u = Users::find($adminId)) !== null) {
            Auth::complete($u, 'install');
            return ['signed_in' => true];
        }
        return ['signed_in' => false];
    }

    /* ------------------------------------------------------------------ helpers */

    /** @return array{0: PDO, 1: array{host: string, port: int, user: string, pass: string}} */
    private static function adminConnection(Input $in): array
    {
        $host = $in->str('host', 1, 255, 'Sunucu');
        if (!filter_var($host, FILTER_VALIDATE_IP) && !preg_match('/^[A-Za-z0-9.-]{1,255}$/', $host)) {
            throw ApiError::validation('host', 'Geçersiz MySQL sunucu adresi.');
        }
        $c = [
            'host' => $host,
            'port' => $in->int('port', 1, 65535, 'Port', 3306),
            'user' => $in->str('user', 1, 80, 'Kullanıcı'),
            'pass' => $in->any('pass', 256, 'Şifre'),
        ];
        try {
            return [Db::connect($c['host'], $c['port'], null, $c['user'], $c['pass']), $c];
        } catch (PDOException $e) {
            throw new ApiError('MySQL’e bağlanılamadı: ' . self::pdoMessage($e), 422, 'db_connect', ['field' => 'host']);
        }
    }

    private static function dbName(Input $in): string
    {
        $name = $in->str('name', 1, 64, 'Veritabanı adı');
        if (!preg_match(self::DB_NAME_RE, $name) || in_array(strtolower($name), ['mysql', 'sys', 'information_schema', 'performance_schema'], true)) {
            throw ApiError::validation('name', 'Veritabanı adı harf, rakam ve alt çizgiden oluşmalı.');
        }
        return $name;
    }

    private static function databaseState(PDO $pdo, string $name): array
    {
        $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
        $st->execute([$name]);
        if ((int) $st->fetchColumn() === 0) {
            return ['exists' => false, 'tables' => 0, 'ours' => false, 'conflict' => false, 'message' => 'Veritabanı yok; kurulumda oluşturulacak.'];
        }
        $st = $pdo->prepare('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?');
        $st->execute([$name]);
        $tables = array_map('strtolower', $st->fetchAll(PDO::FETCH_COLUMN));
        $ours = in_array('schema_migrations', $tables, true) && in_array('users', $tables, true);
        $conflict = false;
        $message = $tables ? 'Veritabanı mevcut.' : 'Veritabanı mevcut ve boş; kullanılacak.';
        if ($ours) {
            $message = 'Bu veritabanında önceki bir panel kurulumu var; veriler korunacak.';
        } elseif (array_intersect($tables, ['users', 'settings', 'servers', 'audit_log', 'login_attempts', 'user_commands'])) {
            $conflict = true;
            $message = 'Bu veritabanında başka bir uygulamanın aynı adlı tabloları var. Farklı bir veritabanı adı seçin.';
        } elseif ($tables) {
            $message = 'Veritabanında başka tablolar var (' . count($tables) . '). Ayrı bir veritabanı kullanmanız önerilir.';
        }
        return ['exists' => true, 'tables' => count($tables), 'ours' => $ours, 'conflict' => $conflict, 'message' => $message];
    }

    private static function canCreateUsers(PDO $pdo): bool
    {
        try {
            $grants = implode("\n", $pdo->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN));
            return (bool) preg_match('/GRANT ALL PRIVILEGES ON \*\.\*.*WITH GRANT OPTION|CREATE USER/i', $grants);
        } catch (Throwable) {
            return false;
        }
    }

    private static function serverInfo(PDO $pdo): string
    {
        return (string) $pdo->query('SELECT VERSION()')->fetchColumn();
    }

    private static function pdoMessage(PDOException $e): string
    {
        $code = $e->errorInfo[1] ?? null;
        return match ((int) $code) {
            1045 => 'kullanıcı adı veya şifre hatalı.',
            1044 => 'bu kullanıcının veritabanı oluşturma yetkisi yok.',
            2002 => 'sunucu yanıt vermiyor. MySQL çalışıyor mu? (Laragon’da “Start All”)',
            2005 => 'sunucu adresi çözümlenemedi.',
            default => preg_replace('/^SQLSTATE\[\w+\]\s*(\[\d+\])?\s*/', '', $e->getMessage()) ?? 'bilinmeyen hata',
        };
    }

    private static function randomPassword(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        $out = '';
        for ($i = 0; $i < 28; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return $out;
    }

    /** Merges keys into app/config.local.php (atomic write). */
    public static function writeLocalConfig(array $values): void
    {
        $file = dirname(__DIR__) . '/config.local.php';
        $current = is_file($file) ? (require $file) : [];
        $merged = array_replace_recursive(is_array($current) ? $current : [], $values);
        $php = "<?php\n// Kontrol Merkezi\n// Kurulum sihirbazı tarafından oluşturuldu: " . date('Y-m-d H:i') . ". Bu dosyayı kimseyle paylaşmayın.\nreturn "
            . var_export($merged, true) . ";\n";
        $tmp = $file . '.tmp';
        if (file_put_contents($tmp, $php, LOCK_EX) === false || !rename($tmp, $file)) {
            @unlink($tmp);
            throw new ApiError('Ayar dosyası yazılamadı: ' . $file . ' (klasör izinlerini kontrol edin).', 500, 'config_write');
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
    }
}
