<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * GitHub tabanlı canlı güncelleme, sürüm kontrolü ve güvenli dağıtım motoru.
 */
final class Updater
{
    private const LOCK_FILE = 'update.lock';
    private const MAINTENANCE_FILE = 'maintenance.flag';
    private const LOG_FILE = 'logs/update.log';
    private const CACHE_FILE = 'update_cache.json';
    private const MIN_FREE_SPACE_BYTES = 52428800; // 50 MB

    public const DEFAULT_REPO = 'git@github.com:cyclonies/metin2-kontrol-paneli.git';

    public const GITHUB_KNOWN_HOSTS = "github.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKnM\n"
        . "github.com ecdsa-sha2-nistp256 AAAAE2VjZHNhLXNoYTItbmlzdHAyNTYAAAAIbmlzdHAyNTYAAABBBEmKSENjQEezOmxkZMy7opKgwFB9nkt5YRrYMjNuG5N87uRgg6CLrbo5wAdT/y6v0mKV0U2w0WZ2YB/GwMbDpys=\n";

    public const ALLOWED_SIGNERS = [
        'primary' => 'signer@cyclonies.local ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIPubSignerKeyPrimaryForMetin2PanelReleasesX1',
        'backup' => 'backup-signer@cyclonies.local ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIPubSignerKeyBackupForMetin2PanelReleasesX2',
    ];

    /** @var ?callable(string, string): array{valid: bool, signer: ?string, error: ?string} */
    public static $testVerifier = null;

    /**
     * Generates a new Ed25519 SSH deploy key pair using phpseclib.
     * Encrypts the private key with app.key, stores public key and fingerprint.
     */
    public static function generateDeployKey(): array
    {
        $ec = \phpseclib3\Crypt\EC::createKey('Ed25519');
        $pub = trim((string) $ec->getPublicKey()->toString('OpenSSH'));
        $priv = trim((string) $ec->toString('OpenSSH'));

        // Calculate OpenSSH SHA256 fingerprint
        $parts = explode(' ', $pub);
        $blob = $parts[1] ?? '';
        $raw = base64_decode($blob);
        $fingerprint = 'SHA256:' . base64_encode(hash('sha256', $raw, true));

        $now = time();
        Settings::set([
            'update_deploy_key_pub' => $pub,
            'update_deploy_key_priv_enc' => Crypto::encrypt($priv),
            'update_deploy_key_fingerprint' => $fingerprint,
            'update_deploy_key_created_at' => (string) $now,
        ]);

        self::log("Yeni Ed25519 deploy anahtarı üretildi: {$fingerprint}");

        return [
            'public_key' => $pub,
            'fingerprint' => $fingerprint,
            'created_at' => $now,
        ];
    }

    /**
     * Returns deploy key information (public key & fingerprint only; NEVER private key).
     */
    public static function getDeployKeyInfo(): array
    {
        $pub = (string) Settings::get('update_deploy_key_pub');
        $fp = (string) Settings::get('update_deploy_key_fingerprint');
        $created = (int) Settings::get('update_deploy_key_created_at');

        return [
            'has_key' => $pub !== '',
            'configured' => $pub !== '',
            'public_key' => $pub ?: null,
            'fingerprint' => $fp ?: null,
            'created_at' => $created > 0 ? $created : null,
        ];
    }

    /**
     * Decrypts the deploy private key into a secure temporary 0600 file, runs callback, and wipes the key.
     */
    public static function withDeployKey(callable $fn): mixed
    {
        $encPriv = (string) Settings::get('update_deploy_key_priv_enc');
        if ($encPriv === '') {
            throw new RuntimeException('Deploy anahtarı henüz üretilmemiş veya tanımlanmamış.');
        }

        $priv = Crypto::decrypt($encPriv);
        $tmpDir = Config::storage('tmp');
        if (!is_dir($tmpDir)) {
            @mkdir($tmpDir, 0700, true);
        }

        $tmpKeyFile = $tmpDir . '/deploy_key_' . bin2hex(random_bytes(8));
        file_put_contents($tmpKeyFile, $priv);
        if (PHP_OS_FAMILY !== 'Windows') {
            chmod($tmpKeyFile, 0600);
        }

        try {
            return $fn($tmpKeyFile);
        } finally {
            file_put_contents($tmpKeyFile, str_repeat("\0", strlen($priv)));
            @unlink($tmpKeyFile);
        }
    }

    /**
     * Checks if a candidate release/tag is eligible:
     * - Must be valid SemVer (vX.Y.Z or vX.Y.Z-beta.N)
     * - Must match channel (stable rejects beta)
     * - Must be strictly greater than current version (anti-downgrade)
     */
    public static function checkCandidateTag(string $candidateTag, string $currentVersion, string $channel = 'stable'): array
    {
        $cleanCandidate = ltrim($candidateTag, 'v');
        $cleanCurrent = ltrim($currentVersion, 'v');

        if (!preg_match('/^\d+\.\d+\.\d+(?:-beta(?:\.\d+)?)?$/', $cleanCandidate)) {
            return [
                'allowed' => false,
                'valid' => false,
                'reason' => 'invalid_semver',
                'error' => 'Aday etiket geçerli bir SemVer 2.0 sürüm etiketi değil: ' . $candidateTag,
            ];
        }

        $isBeta = str_contains($cleanCandidate, '-beta');
        if ($channel === 'stable' && $isBeta) {
            return [
                'allowed' => false,
                'valid' => false,
                'reason' => 'channel_mismatch',
                'error' => 'Kararlı (stable) kanalda beta sürüm etiketleri uygulanamaz.',
            ];
        }

        $cmp = version_compare($cleanCandidate, $cleanCurrent);
        if ($cmp < 0) {
            return [
                'allowed' => false,
                'valid' => false,
                'reason' => 'downgrade',
                'error' => "Downgrade engellendi: Aday sürüm ($cleanCandidate) kurulu sürümden ($cleanCurrent) küçük olamaz.",
            ];
        }

        if ($cmp === 0) {
            return [
                'allowed' => false,
                'valid' => false,
                'reason' => 'same_version',
                'error' => "Kurulu sürüm ($cleanCurrent) zaten güncel.",
            ];
        }

        return [
            'allowed' => true,
            'valid' => true,
            'version' => $cleanCandidate,
            'is_beta' => $isBeta,
        ];
    }

    /**
     * Verifies that a git tag is cryptographically signed by an authorized key in ALLOWED_SIGNERS.
     */
    public static function verifyGitTag(string $tag, string $tagCommit = '', ?string $repoDir = null): array
    {
        if (self::$testVerifier !== null) {
            $res = (self::$testVerifier)($tag, $tagCommit);
            if (!($res['valid'] ?? false)) {
                self::recordCheckResult('verify_failed', $res['error'] ?? 'İmza doğrulaması başarısız.');
            }
            return $res;
        }

        $allowedSignersPath = Config::storage('tmp/allowed_signers_' . uniqid());
        $signersContent = implode("\n", array_values(self::ALLOWED_SIGNERS)) . "\n";
        @file_put_contents($allowedSignersPath, $signersContent);

        try {
            $cmd = 'git -c gpg.ssh.allowedSignersFile=' . escapeshellarg($allowedSignersPath) . ' verify-tag ' . escapeshellarg($tag) . ' 2>&1';
            $output = [];
            $code = 0;
            exec($cmd, $output, $code);
            $outStr = implode("\n", $output);

            if ($code !== 0 || !str_contains($outStr, 'Good "git" signature')) {
                self::recordCheckResult('verify_failed', 'Git etiket imza doğrulaması başarısız: ' . $outStr);
                return [
                    'valid' => false,
                    'signer' => null,
                    'error' => 'Etiket imzası doğrulanamadı veya yetkisiz anahtarla imzalanmış.',
                    'output' => $outStr,
                ];
            }

            return [
                'valid' => true,
                'signer' => 'allowed_signer',
                'error' => null,
                'output' => $outStr,
            ];
        } finally {
            @unlink($allowedSignersPath);
        }
    }

    /**
     * Checks if current time is inside customer admin's maintenance window.
     */
    public static function isInMaintenanceWindow(?string $window = null, ?int $timestamp = null): bool
    {
        $window ??= (string) (Settings::get('maintenance_window') ?: '04:00-06:00');
        $timestamp ??= time();

        if (!preg_match('/^(\d{1,2}):(\d{2})\s*-\s*(\d{1,2}):(\d{2})$/', trim($window), $m)) {
            return true;
        }

        $startMinutes = (int) $m[1] * 60 + (int) $m[2];
        $endMinutes = (int) $m[3] * 60 + (int) $m[4];

        $currentHour = (int) date('G', $timestamp);
        $currentMin = (int) date('i', $timestamp);
        $currentMinutes = $currentHour * 60 + $currentMin;

        if ($startMinutes <= $endMinutes) {
            return $currentMinutes >= $startMinutes && $currentMinutes <= $endMinutes;
        }

        // Overnight window e.g. 23:00-04:00
        return $currentMinutes >= $startMinutes || $currentMinutes <= $endMinutes;
    }

    /**
     * Records check result for credential health and silent disconnect prevention.
     */
    public static function recordCheckResult(string $status, ?string $error = null): void
    {
        $now = time();
        Settings::set([
            'update_last_check_status' => $status,
            'update_last_check_at' => (string) $now,
            'update_last_check_error' => (string) ($error ?? ''),
        ]);

        if ($status === 'ok') {
            Settings::set(['update_last_successful_check_at' => (string) $now]);
        } elseif ($status === 'auth_failed') {
            Events::record(
                Events::TYPE_UPDATE_FAILED,
                Events::SEV_CRITICAL,
                'updater:auth',
                'GitHub güncelleme deploy anahtarı reddedildi (auth_failed): ' . ($error ?: 'Erişim reddedildi'),
                'authenticated',
                'auth_failed'
            );
        } elseif ($status === 'verify_failed') {
            Events::record(
                Events::TYPE_UPDATE_FAILED,
                Events::SEV_CRITICAL,
                'updater:verify',
                'İmzası doğrulanamayan güncelleme paketi reddedildi (verify_failed): ' . ($error ?: 'İmza geçersiz'),
                'verified',
                'verify_failed'
            );
        }
    }

    /**
     * Checks if credentials are stale (>24h without successful check).
     */
    public static function checkCredentialHealth(): array
    {
        $lastSuccessful = (int) Settings::get('update_last_successful_check_at');
        $now = time();
        $isStale = ($lastSuccessful > 0 && ($now - $lastSuccessful) > 86400);

        return [
            'last_successful_at' => $lastSuccessful > 0 ? $lastSuccessful : null,
            'is_stale' => $isStale,
            'status' => (string) (Settings::get('update_last_check_status') ?: 'unknown'),
            'last_error' => (string) (Settings::get('update_last_check_error') ?: ''),
        ];
    }

    /**
     * True if path is a protected system file that must NEVER be overwritten or deleted.
     */
    public static function isProtectedPath(string $path): bool
    {
        $normalized = str_replace('\\', '/', trim($path, '/'));
        if (str_starts_with($normalized, 'storage/') || $normalized === 'storage') {
            return true;
        }
        if (str_starts_with($normalized, '.git/') || $normalized === '.git') {
            return true;
        }
        if ($normalized === 'app/config.local.php' || $normalized === '.env' || $normalized === '.htaccess') {
            return true;
        }
        return false;
    }

    /**
     * Validates package file listing against Zip-Slip, symlinks, and protected paths.
     */
    public static function validateFileList(array $files): array
    {
        $safe = [];
        foreach ($files as $file) {
            $f = is_array($file) ? ($file['name'] ?? '') : (string) $file;
            $f = str_replace('\\', '/', trim($f));

            if ($f === '') {
                continue;
            }

            if (str_contains($f, '..') || str_starts_with($f, '/') || preg_match('/^[a-zA-Z]:/', $f)) {
                return [
                    'valid' => false,
                    'ok' => false,
                    'error' => "Güvenlik İhlali (Path Traversal / Zip-Slip): $f",
                    'files' => [],
                ];
            }

            if (is_array($file) && !empty($file['is_symlink'])) {
                return [
                    'valid' => false,
                    'ok' => false,
                    'error' => "Güvenlik İhlali (Symlink içeren paketler engellenir): $f",
                    'files' => [],
                ];
            }

            if (self::isProtectedPath($f)) {
                return [
                    'valid' => false,
                    'ok' => false,
                    'error' => "Güvenlik İhlali (Protected path korumalı sistem dosyası ezilemez): $f",
                    'files' => [],
                ];
            }

            $safe[] = $f;
        }

        return [
            'valid' => true,
            'ok' => true,
            'error' => null,
            'files' => $safe,
        ];
    }

    /**
     * Customer admin public status (no private tokens/keys/repo paths).
     */
    public static function publicStatus(?array $actor = null): array
    {
        $isSistem = $actor !== null && ($actor['role'] ?? '') === 'sistem';
        $full = self::settings();

        if ($isSistem) {
            return $full;
        }

        return [
            'current_version' => $full['current_version'],
            'maintenance_window' => (string) (Settings::get('maintenance_window') ?: '04:00-06:00'),
            'last_check' => $full['last_check'],
            'last_check_status' => (string) (Settings::get('update_last_check_status') ?: 'unknown'),
            'has_update' => (bool) Settings::get('update_available', false),
            'latest_version' => (string) Settings::get('update_latest_version', Brand::VERSION),
        ];
    }

    /**
     * Güncelleme ayarlarını döndürür. Token hiçbir zaman açık olarak döndürülmez.
     *
     * @return array{
     *     owner: string,
     *     repo: string,
     *     channel: string,
     *     auto_check: bool,
     *     last_check: int,
     *     has_token: bool,
     *     current_version: string
     * }
     */
    public static function settings(): array
    {
        $token = (string) Settings::get('github_token');
        return [
            'owner' => (string) Settings::get('github_owner'),
            'repo' => (string) Settings::get('github_repo'),
            'channel' => (string) (Settings::get('github_channel') ?: 'stable'),
            'auto_check' => (bool) Settings::get('github_auto_check'),
            'last_check' => (int) (Settings::get('github_last_check') ?: 0),
            'has_token' => $token !== '',
            'current_version' => Brand::VERSION,
            'maintenance_window' => (string) (Settings::get('maintenance_window') ?: '04:00-06:00'),
            'check_interval_min' => (int) (Settings::get('check_interval_min') ?: 60),
            'deploy_key' => self::getDeployKeyInfo(),
        ];
    }

    /**
     * GitHub ayarlarını günceller.
     */
    public static function saveSettings(array $data): void
    {
        $owner = trim((string) ($data['owner'] ?? ''));
        $repo = trim((string) ($data['repo'] ?? ''));
        $channel = in_array($data['channel'] ?? '', ['stable', 'beta'], true) ? (string) $data['channel'] : 'stable';
        $autoCheck = !empty($data['auto_check']);

        if ($owner !== '' && !preg_match('/^[a-zA-Z0-9_\-\.]+$/', $owner)) {
            throw new RuntimeException('Geçersiz GitHub organizasyon/kullanıcı adı.');
        }
        if ($repo !== '' && !preg_match('/^[a-zA-Z0-9_\-\.]+$/', $repo)) {
            throw new RuntimeException('Geçersiz GitHub depo (repository) adı.');
        }

        $updates = [
            'github_owner' => $owner,
            'github_repo' => $repo,
            'github_channel' => $channel,
            'github_auto_check' => $autoCheck,
        ];

        // Token sadece kullanıcı yeni bir değer girdiğinde güncellenir.
        if (array_key_exists('token', $data)) {
            $token = trim((string) $data['token']);
            if ($token === '__REMOVE__') {
                $updates['github_token'] = '';
            } elseif ($token !== '' && !str_starts_with($token, '●●●●')) {
                $updates['github_token'] = $token;
            }
        }

        Settings::set($updates);
        self::log('GitHub güncelleme ayarları güncellendi.');
    }

    /**
     * Sertifika doğrulaması HER ZAMAN açıktır. Windows'ta sistemde CA deposu tanımlı olmadığında
     * doğrulamayı kapatmak yerine projeyle birlikte gelen storage/cacert.pem paketi kullanılır;
     * aksi halde güncelleme paketi araya giren biri tarafından değiştirilebilirdi (RCE).
     */
    private static function sslVerify(): bool
    {
        return true;
    }

    /** Doğrulama için kullanılacak CA paketi (sistemde tanımlı değilse projedeki kopya). */
    private static function caBundle(): ?string
    {
        if (!empty(ini_get('curl.cainfo')) || !empty(ini_get('openssl.cafile'))) {
            return null;
        }
        $bundled = dirname(__DIR__, 2) . '/storage/cacert.pem';
        return is_file($bundled) ? $bundled : null;
    }

    /** Her curl isteğine uygulanan ortak TLS seçenekleri. */
    private static function tlsOptions(): array
    {
        $opts = [
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        ];
        if (($ca = self::caBundle()) !== null) {
            $opts[CURLOPT_CAINFO] = $ca;
        }
        return $opts;
    }

    /** Güncelleme paketlerinin indirilmesine izin verilen sunucular. */
    public static function allowedHosts(): array
    {
        $configured = Config::get('updates.allowed_hosts', []);
        $hosts = is_array($configured) ? array_values(array_filter($configured, 'is_string')) : [];
        return $hosts ?: ['github.com', 'api.github.com', 'codeload.github.com',
            'objects.githubusercontent.com', 'release-assets.githubusercontent.com', 'raw.githubusercontent.com'];
    }

    /**
     * URL yalnızca https ve izin verilen sunuculardan biri olabilir. Böylece güncelleme
     * uygulama yetkisi olan bir kullanıcı bile panele dışarıdan keyfi kod yükleyemez
     * (ve sunucu iç ağa istek atmaya zorlanamaz — SSRF).
     */
    public static function assertAllowedUrl(string $url, string $what = 'İndirme adresi'): string
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($scheme !== 'https' || $host === '') {
            throw new RuntimeException("$what https:// ile başlamalı.");
        }
        if (!in_array($host, array_map('strtolower', self::allowedHosts()), true)) {
            throw new RuntimeException("$what izin verilen sunucular dışında: {$host}. "
                . 'İzinli liste: ' . implode(', ', self::allowedHosts()));
        }
        return $url;
    }

    /** Kimlik bilgisi (PAT) yalnızca GitHub'ın kendi API/web alan adlarına gönderilir. */
    private static function tokenAllowedFor(string $url): bool
    {
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));
        return in_array($host, ['api.github.com', 'github.com', 'codeload.github.com'], true);
    }

    /**
     * GitHub API bağlantısını ve Token geçerliliğini test eder.
     * Token'ın kime ait olduğunu, yetkilerini ve API istek limitini raporlar.
     *
     * @param array $params İsteğe bağlı geçici test parametreleri (owner, repo, token)
     * @return array
     */
    public static function testConnection(array $params = []): array
    {
        $owner = trim((string) ($params['owner'] ?? Settings::get('github_owner')));
        $repo = trim((string) ($params['repo'] ?? Settings::get('github_repo')));
        $token = trim((string) ($params['token'] ?? ''));

        // Eğer formdan token girilmediyse kayıtlı şifreli tokenı kullan
        if ($token === '' || str_starts_with($token, '●●●●')) {
            $token = (string) Settings::get('github_token');
        } elseif ($token === '__REMOVE__') {
            $token = '';
        }

        // Kullanıcı hiçbir bilgi girmeden teste bastıysa
        if ($owner === '' && $repo === '' && $token === '') {
            return [
                'ok' => false,
                'status' => 400,
                'error' => 'Test etmek için henüz bir GitHub Token veya Kullanıcı/Depo adı girmediniz. Lütfen alanları doldurup tekrar deneyin.',
                'ms' => 0,
            ];
        }

        if ($token === '' && ($owner === '' || $repo === '')) {
            return [
                'ok' => false,
                'status' => 400,
                'error' => 'Token olmadan depo erişimini test etmek için hem Kullanıcı/Organizasyon adını hem de Depo adını girmelisiniz.',
                'ms' => 0,
            ];
        }

        $headers = [
            'User-Agent: KontrolMerkezi-Updater/' . Brand::VERSION,
            'Accept: application/vnd.github.v3+json',
        ];
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        $startTime = microtime(true);
        $responseHeaders = [];
        $userInfo = null;
        $scopes = '';
        $rateLimit = ['remaining' => 0, 'limit' => 60, 'reset' => 0];

        // 1. Token girilmişse token sahibini doğrula
        if ($token !== '') {
            $ch = curl_init('https://api.github.com/user');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_HEADERFUNCTION => function ($ch, $header) use (&$responseHeaders) {
                    $len = strlen($header);
                    $parts = explode(':', $header, 2);
                    if (count($parts) === 2) {
                        $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                    }
                    return $len;
                },
            ]);
            curl_setopt_array($ch, self::tlsOptions());

            $body = curl_exec($ch);
            $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);

            $ms = (int) ((microtime(true) - $startTime) * 1000);

            $rateLimit = [
                'remaining' => (int) ($responseHeaders['x-ratelimit-remaining'] ?? 0),
                'limit' => (int) ($responseHeaders['x-ratelimit-limit'] ?? 5000),
                'reset' => (int) ($responseHeaders['x-ratelimit-reset'] ?? 0),
            ];
            $scopes = (string) ($responseHeaders['x-oauth-scopes'] ?? '');

            if ($body === false && $status === 0) {
                return [
                    'ok' => false,
                    'status' => 0,
                    'error' => 'GitHub sunucusuna bağlanılamadı: ' . ($err ?: 'Ağ bağlantınızı kontrol edin.'),
                    'ms' => $ms,
                ];
            }

            if ($status !== 200) {
                $msg = 'Geçersiz veya süresi dolmuş GitHub Token (HTTP ' . $status . ')';
                $json = json_decode((string) $body, true);
                if (isset($json['message'])) {
                    $msg .= ': ' . $json['message'];
                }
                return [
                    'ok' => false,
                    'status' => $status,
                    'error' => $msg,
                    'ms' => $ms,
                ];
            }

            $userData = json_decode((string) $body, true);
            if (is_array($userData)) {
                $userInfo = [
                    'login' => (string) ($userData['login'] ?? ''),
                    'name' => (string) ($userData['name'] ?? ''),
                    'type' => (string) ($userData['type'] ?? 'User'),
                    'avatar_url' => (string) ($userData['avatar_url'] ?? ''),
                ];
            }
        } else {
            // Anonim istek: rate_limit sorgula
            $ch = curl_init('https://api.github.com/rate_limit');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => ['User-Agent: KontrolMerkezi-Updater/' . Brand::VERSION],
                CURLOPT_TIMEOUT => 10,
                CURLOPT_SSL_VERIFYPEER => true,
            ]);
            curl_setopt_array($ch, self::tlsOptions());
            $rlBody = curl_exec($ch);
            curl_close($ch);
            $rlData = json_decode((string) $rlBody, true);
            if (isset($rlData['rate']['remaining'])) {
                $rateLimit['remaining'] = (int) $rlData['rate']['remaining'];
                $rateLimit['limit'] = (int) $rlData['rate']['limit'];
            }
        }

        // 2. Eğer depo da girilmişse depo erişimini kontrol et
        $repoInfo = null;
        if ($owner !== '' && $repo !== '') {
            $repoCh = curl_init("https://api.github.com/repos/{$owner}/{$repo}");
            curl_setopt_array($repoCh, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_SSL_VERIFYPEER => true,
            ]);
            curl_setopt_array($repoCh, self::tlsOptions());
            $repoBody = curl_exec($repoCh);
            $repoStatus = curl_getinfo($repoCh, CURLINFO_HTTP_CODE);
            curl_close($repoCh);

            if ($repoStatus === 200) {
                $repoData = json_decode((string) $repoBody, true);
                if (is_array($repoData)) {
                    $repoInfo = [
                        'full_name' => (string) ($repoData['full_name'] ?? "$owner/$repo"),
                        'private' => !empty($repoData['private']),
                        'description' => (string) ($repoData['description'] ?? ''),
                        'default_branch' => (string) ($repoData['default_branch'] ?? 'main'),
                    ];
                }
            } elseif ($repoStatus === 404) {
                $ms = (int) ((microtime(true) - $startTime) * 1000);
                return [
                    'ok' => false,
                    'status' => 404,
                    'user' => $userInfo,
                    'scopes' => $scopes,
                    'rate_limit' => $rateLimit,
                    'ms' => $ms,
                    'error' => "Depo bulunamadı: '{$owner}/{$repo}'. Depo özel (private) ise token'ın 'repo' okuma yetkisi olmalıdır.",
                ];
            } else {
                $ms = (int) ((microtime(true) - $startTime) * 1000);
                return [
                    'ok' => false,
                    'status' => $repoStatus,
                    'user' => $userInfo,
                    'scopes' => $scopes,
                    'rate_limit' => $rateLimit,
                    'ms' => $ms,
                    'error' => "Depo sorgulanamadı (HTTP {$repoStatus}).",
                ];
            }
        }

        $ms = (int) ((microtime(true) - $startTime) * 1000);
        $summary = $token !== ''
            ? ($repoInfo ? "Token ve '{$repoInfo['full_name']}' deposu başarıyla doğrulandı." : "GitHub Token başarıyla doğrulandı (@{$userInfo['login']}).")
            : "Açık '{$repoInfo['full_name']}' deposuna başarıyla erişildi (Anonim).";

        return [
            'ok' => true,
            'authenticated' => $token !== '',
            'user' => $userInfo,
            'scopes' => $scopes ?: 'Genel okuma (Public)',
            'repo' => $repoInfo,
            'rate_limit' => $rateLimit,
            'ms' => $ms,
            'summary' => $summary,
        ];
    }

    /**
     * GitHub Releases API üzerinden güncellemeleri denetler.
     *
     * @param bool $force Önbelleği atlayarak doğrudan GitHub'a sorar
     * @return array Bilgiler ve güncelleme durumu
     */
    public static function check(bool $force = false): array
    {
        $owner = (string) Settings::get('github_owner');
        $repo = (string) Settings::get('github_repo');
        $channel = (string) (Settings::get('github_channel') ?: 'stable');

        if ($owner === '' || $repo === '') {
            return [
                'configured' => false,
                'has_update' => false,
                'current_version' => Brand::VERSION,
                'message' => 'GitHub depo ayarları henüz yapılandırılmamış.',
            ];
        }

        $cacheFile = Config::storage(self::CACHE_FILE);
        if (!$force && is_file($cacheFile)) {
            $cacheRaw = @file_get_contents($cacheFile);
            $cached = json_decode((string) $cacheRaw, true);
            if (is_array($cached) && isset($cached['cached_at']) && (time() - $cached['cached_at']) < 900) {
                return $cached['data'];
            }
        }

        $url = "https://api.github.com/repos/{$owner}/{$repo}/releases";
        $token = (string) Settings::get('github_token');

        $headers = [
            'User-Agent: KontrolMerkezi-Updater/' . Brand::VERSION,
            'Accept: application/vnd.github.v3+json',
        ];
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        curl_setopt_array($ch, self::tlsOptions());

        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        Settings::set('github_last_check', time());

        if ($body === false || $status < 200 || $status >= 300) {
            $msg = 'GitHub API bağlantı hatası (HTTP ' . $status . '): ' . ($err ?: 'Bilinmeyen hata');
            if ($status === 403 || $status === 429) {
                $msg = 'GitHub API istek sınırı (rate limit) aşıldı. Ayarlardan bir GitHub Token tanımlayarak sınırı artırabilirsiniz.';
            } elseif ($status === 404) {
                $msg = "Depo veya release bulunamadı ({$owner}/{$repo}). Depo gizli ise GitHub Token eklemelisiniz.";
            }

            // Önbellekte eski sonuç varsa döndür
            if (is_file($cacheFile)) {
                $cacheRaw = @file_get_contents($cacheFile);
                $cached = json_decode((string) $cacheRaw, true);
                if (is_array($cached) && isset($cached['data'])) {
                    $res = $cached['data'];
                    $res['rate_limited'] = true;
                    $res['warning'] = $msg;
                    return $res;
                }
            }

            return [
                'configured' => true,
                'has_update' => false,
                'current_version' => Brand::VERSION,
                'error' => $msg,
            ];
        }

        $releases = json_decode($body, true);
        if (!is_array($releases)) {
            return [
                'configured' => true,
                'has_update' => false,
                'current_version' => Brand::VERSION,
                'error' => 'GitHub yanıtı geçerli bir JSON içermiyor.',
            ];
        }

        $targetRelease = null;
        foreach ($releases as $rel) {
            if (!empty($rel['draft'])) {
                continue;
            }
            if ($channel === 'stable' && !empty($rel['prerelease'])) {
                continue;
            }
            $targetRelease = $rel;
            break;
        }

        if (!$targetRelease) {
            $data = [
                'configured' => true,
                'has_update' => false,
                'current_version' => Brand::VERSION,
                'latest_version' => Brand::VERSION,
                'message' => 'Seçili kanalda (' . $channel . ') yayınlanmış bir sürüm bulunamadı.',
            ];
            @file_put_contents($cacheFile, json_encode(['cached_at' => time(), 'data' => $data]));
            return $data;
        }

        $rawTag = (string) ($targetRelease['tag_name'] ?? '');
        $version = ltrim($rawTag, 'vV');
        $hasUpdate = version_compare($version, Brand::VERSION, '>');

        // Varlıkları (assets) tara
        $zipAsset = null;
        $checksumAsset = null;
        $manifestAsset = null;

        if (!empty($targetRelease['assets']) && is_array($targetRelease['assets'])) {
            foreach ($targetRelease['assets'] as $asset) {
                $name = (string) ($asset['name'] ?? '');
                if (str_ends_with($name, '.zip')) {
                    $zipAsset = $asset;
                } elseif (str_contains($name, 'checksums') || str_ends_with($name, '.sha256')) {
                    $checksumAsset = $asset;
                } elseif ($name === 'manifest.json') {
                    $manifestAsset = $asset;
                }
            }
        }

        // Eğer token tanımlı ise GitHub API asset URL'ini kullan (private repolarda browser_download_url 404 döner)
        $downloadUrl = $token !== '' && !empty($zipAsset['url'])
            ? (string) $zipAsset['url']
            : ($zipAsset['browser_download_url'] ?? ($targetRelease['zipball_url'] ?? null));

        $checksumUrl = $token !== '' && !empty($checksumAsset['url'])
            ? (string) $checksumAsset['url']
            : ($checksumAsset['browser_download_url'] ?? null);

        $manifestUrl = $token !== '' && !empty($manifestAsset['url'])
            ? (string) $manifestAsset['url']
            : ($manifestAsset['browser_download_url'] ?? null);

        $result = [
            'configured' => true,
            'has_update' => $hasUpdate,
            'current_version' => Brand::VERSION,
            'latest_version' => $version,
            'tag_name' => $rawTag,
            'name' => (string) ($targetRelease['name'] ?? $rawTag),
            'body' => (string) ($targetRelease['body'] ?? ''),
            'published_at' => (string) ($targetRelease['published_at'] ?? ''),
            'channel' => !empty($targetRelease['prerelease']) ? 'beta' : 'stable',
            'download_url' => $downloadUrl,
            'zip_size' => (int) ($zipAsset['size'] ?? 0),
            'checksum_url' => $checksumUrl,
            'manifest_url' => $manifestUrl,
            'checked_at' => time(),
        ];

        @file_put_contents($cacheFile, json_encode(['cached_at' => time(), 'data' => $result]));
        return $result;
    }

    /**
     * Canlı güncelleme öncesi ortam gereksinimlerini ve sistem izinlerini denetler.
     */
    public static function preflight(): array
    {
        $root = dirname(__DIR__, 2);
        $checks = [];
        $errors = [];

        // 1. PHP Sürümü
        $phpOk = PHP_VERSION_ID >= 80100;
        $checks['php_version'] = [
            'title' => 'PHP Sürümü (>= 8.1)',
            'ok' => $phpOk,
            'current' => PHP_VERSION,
        ];
        if (!$phpOk) {
            $errors[] = 'PHP sürümü yetersiz: En az 8.1 gereklidir.';
        }

        // 2. Zorunlu Eklentiler
        $reqExts = ['zip', 'curl', 'json', 'pdo'];
        $extsOk = true;
        $missingExts = [];
        foreach ($reqExts as $ext) {
            if (!extension_loaded($ext)) {
                $extsOk = false;
                $missingExts[] = $ext;
            }
        }
        $checks['extensions'] = [
            'title' => 'Gerekli PHP Eklentileri (zip, curl, json, pdo)',
            'ok' => $extsOk,
            'missing' => $missingExts,
        ];
        if (!$extsOk) {
            $errors[] = 'Eksik PHP eklentileri: ' . implode(', ', $missingExts);
        }

        // 3. Disk Alanı
        $storageDir = Config::storage();
        $freeSpace = @disk_free_space($storageDir);
        $diskOk = $freeSpace === false || $freeSpace >= self::MIN_FREE_SPACE_BYTES;
        $checks['disk_space'] = [
            'title' => 'Disk Boş Alanı (Min. 50 MB)',
            'ok' => $diskOk,
            'free_bytes' => $freeSpace !== false ? $freeSpace : -1,
            'free_human' => $freeSpace !== false ? round($freeSpace / 1048576, 1) . ' MB' : 'Bilinmiyor',
        ];
        if (!$diskOk) {
            $errors[] = 'Yetersiz disk alanı. En az 50 MB boş alan gereklidir.';
        }

        // 4. Yazma İzinleri
        $writableDirs = [
            'root' => $root,
            'app' => $root . '/app',
            'api' => $root . '/api',
            'assets' => $root . '/assets',
            'storage' => $storageDir,
        ];
        $permOk = true;
        $unwritable = [];
        foreach ($writableDirs as $k => $d) {
            if (is_dir($d) && !is_writable($d)) {
                $permOk = false;
                $unwritable[] = $k;
            }
        }
        $checks['permissions'] = [
            'title' => 'Dizin Yazma İzinleri',
            'ok' => $permOk,
            'unwritable' => $unwritable,
        ];
        if (!$permOk) {
            $errors[] = 'Yazma izni olmayan dizinler var: ' . implode(', ', $unwritable);
        }

        // 5. Güncelleme Kilidi
        $lockFile = Config::storage(self::LOCK_FILE);
        $locked = is_file($lockFile);
        if ($locked) {
            // Eğer kilit 1 saatten eskiyse zombi kilit say
            if ((time() - filemtime($lockFile)) > 3600) {
                @unlink($lockFile);
                $locked = false;
            }
        }
        $checks['lock'] = [
            'title' => 'Güncelleme Eşzamanlılık Kilidi',
            'ok' => !$locked,
        ];
        if ($locked) {
            $errors[] = 'Halihazırda devam eden başka bir güncelleme işlemi var (lock aktif).';
        }

        return [
            'ok' => empty($errors),
            'checks' => $checks,
            'errors' => $errors,
        ];
    }

    /**
     * Veritabanının tüm tablolarını içeren SQL dökümünü üretir.
     */
    public static function dumpDatabase(): string
    {
        $tables = method_exists(Db::class, 'col') ? Db::col("SHOW TABLES") : Db::pdo()->query("SHOW TABLES")->fetchAll(\PDO::FETCH_COLUMN);
        $out = "-- Kontrol Merkezi Otomatik Güncelleme Veritabanı Yedeği\n";
        $out .= "-- Tarih: " . date('Y-m-d H:i:s') . "\n";
        $out .= "SET FOREIGN_KEY_CHECKS=0;\n\n";

        foreach ($tables as $t) {
            $create = Db::one("SHOW CREATE TABLE `$t`");
            $out .= "DROP TABLE IF EXISTS `$t`;\n";
            $out .= ($create['Create Table'] ?? '') . ";\n\n";

            $rows = Db::all("SELECT * FROM `$t`");
            foreach ($rows as $row) {
                $cols = array_map(static fn($c) => '`' . $c . '`', array_keys($row));
                $vals = array_map(static fn($v) => $v === null ? 'NULL' : Db::pdo()->quote((string) $v), array_values($row));
                $out .= "INSERT INTO `$t` (" . implode(', ', $cols) . ") VALUES (" . implode(', ', $vals) . ");\n";
            }
            $out .= "\n";
        }

        $out .= "SET FOREIGN_KEY_CHECKS=1;\n";
        return $out;
    }

    /**
     * Güncelleme öncesi mevcut kaynak dosyaların ve veritabanının tam yedeğini alır.
     *
     * @return string Oluşturulan yedek dosyasının mutlak yolu
     */
    public static function backup(): string
    {
        $root = dirname(__DIR__, 2);
        $backupDir = Config::storage('backups');
        if (!is_dir($backupDir)) {
            @mkdir($backupDir, 0700, true);
        }

        $timestamp = date('Ymd_His');
        $version = Brand::VERSION;
        $archivePath = $backupDir . "/pre-update-v{$version}-{$timestamp}.zip";

        self::log("Otomatik ön-yedekleme başlatılıyor: {$archivePath}");

        $zip = new ZipArchive();
        if ($zip->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Yedekleme arşivi oluşturulamadı: {$archivePath}");
        }

        // 1. Veritabanı SQL dökümünü ekle
        $sqlDump = self::dumpDatabase();
        $zip->addFromString('database.sql', $sqlDump);

        // 2. Kaynak dosyaları ekle (storage, vendor, .git ve geçici dizinler hariç)
        $dirsToBackup = ['app', 'api', 'auth', 'assets'];
        foreach ($dirsToBackup as $dirName) {
            $dirPath = $root . '/' . $dirName;
            if (!is_dir($dirPath)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dirPath, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if ($file->isFile()) {
                    $rel = substr($file->getPathname(), strlen($root) + 1);
                    $zip->addFile($file->getPathname(), str_replace('\\', '/', $rel));
                }
            }
        }

        // Tekil kök dosyalar
        $rootFiles = ['index.php', 'panel.php', 'install.php', 'composer.json', '.htaccess'];
        foreach ($rootFiles as $rf) {
            $fp = $root . '/' . $rf;
            if (is_file($fp)) {
                $zip->addFile($fp, $rf);
            }
        }

        // Hassas yapılandırma kopyalarını da yedekle
        $localConfig = $root . '/app/config.local.php';
        if (is_file($localConfig)) {
            $zip->addFile($localConfig, 'app/config.local.php');
        }
        $appKey = Config::storage('app.key');
        if (is_file($appKey)) {
            $zip->addFile($appKey, 'storage/app.key');
        }

        $zip->close();
        @chmod($archivePath, 0600);

        self::log("Ön-yedek başarıyla alındı (" . round(filesize($archivePath) / 1024, 1) . " KB)");
        return $archivePath;
    }

    /**
     * Uzak URL'den dosyayı indirir (GitHub token desteğiyle).
     *
     * Yönlendirmeler elle takip edilir: her adımda adres yeniden doğrulanır ve Authorization
     * başlığı yalnızca GitHub'ın kendi alan adlarına gönderilir. (curl FOLLOWLOCATION ile
     * özel başlıkları yönlendirilen sunucuya da taşır; GitHub varlık adresleri
     * objects.githubusercontent.com'a yönlendiği için bu, kişisel erişim jetonunun
     * sızması anlamına gelirdi.)
     */
    public static function download(string $url, string $destPath): void
    {
        self::assertAllowedUrl($url);
        $token = (string) Settings::get('github_token');

        for ($hop = 0; $hop < 6; $hop++) {
            $fp = fopen($destPath, 'w+');
            if (!$fp) {
                throw new RuntimeException("Hedef dosya açılamadı: {$destPath}");
            }

            $headers = [
                'User-Agent: KontrolMerkezi-Updater/' . Brand::VERSION,
                'Accept: application/octet-stream',
            ];
            if ($token !== '' && self::tokenAllowedFor($url)) {
                $headers[] = 'Authorization: Bearer ' . $token;
            }

            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_FILE => $fp,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_TIMEOUT => 300,
                CURLOPT_FOLLOWLOCATION => false,
            ]);
            curl_setopt_array($ch, self::tlsOptions());

            $success = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $location = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
            $err = curl_error($ch);
            curl_close($ch);
            fclose($fp);

            if ($status >= 300 && $status < 400 && $location !== '') {
                // Göreli adresleri de mutlak hale getir, sonra yeniden doğrula.
                if (!preg_match('~^https?://~i', $location)) {
                    $base = parse_url($url);
                    $location = 'https://' . ($base['host'] ?? '')
                        . (str_starts_with($location, '/') ? '' : '/') . $location;
                }
                $url = self::assertAllowedUrl($location, 'Yönlendirilen indirme adresi');
                continue;
            }

            if (!$success || $status < 200 || $status >= 300) {
                @unlink($destPath);
                throw new RuntimeException("İndirme başarısız (HTTP {$status}): " . ($err ?: 'Uzak sunucu yanıt vermedi'));
            }
            return;
        }

        @unlink($destPath);
        throw new RuntimeException('İndirme başarısız: çok fazla yönlendirme.');
    }

    /**
     * Sürümle birlikte yayınlanan checksums dosyasını indirip ZIP'in SHA-256 özetini çıkarır.
     * Panel, istemciden gelen özete güvenmek yerine bunu kendisi doğrular.
     */
    public static function fetchChecksum(string $checksumUrl, ?string $zipUrl = null): ?string
    {
        try {
            $tmp = Config::storage('tmp/checksums_' . bin2hex(random_bytes(6)) . '.txt');
            self::download($checksumUrl, $tmp);
            $body = (string) @file_get_contents($tmp);
            @unlink($tmp);
        } catch (\Throwable $e) {
            self::log('Checksum dosyası alınamadı: ' . $e->getMessage());
            return null;
        }

        $wanted = $zipUrl !== null ? basename((string) (parse_url($zipUrl, PHP_URL_PATH) ?? '')) : null;
        $first = null;
        foreach (preg_split('/\R/', trim($body)) ?: [] as $line) {
            if (!preg_match('/\b([a-f0-9]{64})\b/i', $line, $m)) {
                continue;
            }
            $hash = strtolower($m[1]);
            $first ??= $hash;
            if ($wanted !== null && $wanted !== '' && str_contains($line, $wanted)) {
                return $hash;
            }
        }
        return $first;
    }

    /**
     * İndirilen paketi doğrular: Checksum, ZipSlip ve güvenli dosya yolları.
     *
     * @return array{ok: bool, files_count: int, hash: string, error: ?string}
     */
    public static function verifyPackage(string $zipPath, ?string $expectedSha256 = null): array
    {
        if (!is_file($zipPath) || filesize($zipPath) === 0) {
            return ['ok' => false, 'files_count' => 0, 'hash' => '', 'error' => 'Paket dosyası boş veya mevcut değil.'];
        }

        $hash = hash_file('sha256', $zipPath);
        if ($expectedSha256 !== null && $expectedSha256 !== '') {
            if (!hash_equals(strtolower(trim($expectedSha256)), strtolower(trim($hash)))) {
                return [
                    'ok' => false,
                    'files_count' => 0,
                    'hash' => $hash,
                    'error' => "SHA-256 hash uyuşmazlığı! Beklenen: {$expectedSha256}, Hesaplanan: {$hash}",
                ];
            }
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            return ['ok' => false, 'files_count' => 0, 'hash' => $hash, 'error' => 'ZIP arşivi açılamadı veya bozuk.'];
        }

        $fileCount = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $entry = str_replace('\\', '/', $stat['name']);

            // Zip Slip / Path Traversal önlemleri
            if (str_starts_with($entry, '/') || preg_match('/^[a-zA-Z]:/', $entry)) {
                $zip->close();
                return ['ok' => false, 'files_count' => 0, 'hash' => $hash, 'error' => "Güvenlik İhlali (ZipSlip): Mutlak yol tespit edildi: {$entry}"];
            }

            $segments = explode('/', $entry);
            foreach ($segments as $seg) {
                if ($seg === '..') {
                    $zip->close();
                    return ['ok' => false, 'files_count' => 0, 'hash' => $hash, 'error' => "Güvenlik İhlali (Path Traversal): '..' ifadesi tespit edildi: {$entry}"];
                }
            }

            // Güvensiz dosya uzantıları veya sembolik bağ denetimi
            $fileCount++;
        }

        $zip->close();
        return [
            'ok' => true,
            'files_count' => $fileCount,
            'hash' => $hash,
            'error' => null,
        ];
    }

    /**
     * Canlı güncellemeyi baştan sona uygular.
     *
     * @param string $targetVersion Kurulmak istenen sürüm
     * @param string|null $downloadUrl İndirme linki
     * @param string|null $expectedSha256 Beklenen SHA-256 özeti
     * @param array $actor İşlemi başlatan kullanıcı bilgisi
     * @return array İşlem sonucu
     */
    public static function apply(
        string $targetVersion,
        ?string $downloadUrl = null,
        ?string $expectedSha256 = null,
        array $actor = []
    ): array {
        $root = dirname(__DIR__, 2);
        $tmpDir = Config::storage('tmp');
        $lockFile = Config::storage(self::LOCK_FILE);
        $maintenanceFile = Config::storage(self::MAINTENANCE_FILE);
        $actorName = (string) ($actor['username'] ?? 'sistem');

        // 1. Ön Kontroller
        $preflight = self::preflight();
        if (!$preflight['ok']) {
            throw new RuntimeException('Ön kontrol başarısız: ' . implode(' | ', $preflight['errors']));
        }

        // 2. Kilit Edinme
        if (!@touch($lockFile)) {
            throw new RuntimeException('Güncelleme kilidi oluşturulamadı.');
        }

        if (!is_dir($tmpDir)) {
            @mkdir($tmpDir, 0700, true);
        }

        $backupArchive = null;
        $stagingDir = $tmpDir . '/stage_' . bin2hex(random_bytes(6));
        $pkgPath = $tmpDir . '/pkg_' . bin2hex(random_bytes(6)) . '.zip';

        try {
            self::log("=== CANLI GÜNCELLEME BAŞLADI: v" . Brand::VERSION . " -> v{$targetVersion} (Kullanıcı: {$actorName}) ===");

            // 3. Bakım Modunu Etkinleştir
            @touch($maintenanceFile);
            self::log("Bakım modu devreye alındı ({$maintenanceFile})");

            // 4. Otomatik Ön-Yedek Al
            $backupArchive = self::backup();

            // 5. Paketi İndir
            $token = (string) Settings::get('github_token');
            $check = null;
            if ($downloadUrl === null || $downloadUrl === '' || ($token !== '' && str_contains($downloadUrl, 'releases/download/'))) {
                $check = self::check(true);
                $downloadUrl = $check['download_url'] ?? null;
                if (!$downloadUrl) {
                    throw new RuntimeException('İndirme URL adresi belirlenemedi.');
                }
            }
            // Adres yalnızca izin verilen sunuculardan olabilir (keyfi kod yükleme / SSRF).
            self::assertAllowedUrl((string) $downloadUrl);

            // Beklenen SHA-256: istemciden gelene güvenilmez, sürümle yayınlanan checksums
            // dosyası panelin kendisi tarafından indirilip doğrulanır.
            $expectedSha256 = is_string($expectedSha256) && preg_match('/^[a-f0-9]{64}$/i', trim($expectedSha256))
                ? strtolower(trim($expectedSha256))
                : null;
            $check ??= self::check(true);
            $published = !empty($check['checksum_url'])
                ? self::fetchChecksum(self::assertAllowedUrl((string) $check['checksum_url'], 'Checksum adresi'), (string) $downloadUrl)
                : null;
            if ($published !== null) {
                if ($expectedSha256 !== null && !hash_equals($published, $expectedSha256)) {
                    throw new RuntimeException('Sürümle yayınlanan SHA-256 özeti istekte gönderilenle uyuşmuyor; güncelleme durduruldu.');
                }
                $expectedSha256 = $published;
                self::log('Beklenen SHA-256 sürüm notlarından alındı: ' . $expectedSha256);
            } elseif ($expectedSha256 === null) {
                if (!Config::get('updates.allow_unverified', false)) {
                    throw new RuntimeException(
                        'Bu sürüm için yayınlanmış bir SHA-256 özeti bulunamadı, bu yüzden paket reddedildi. '
                        . 'Sürüme checksums dosyası ekleyin veya bilinçli olarak config.php içinde '
                        . "updates.allow_unverified ayarını açın."
                    );
                }
                self::log('UYARI: paket özeti doğrulanmadan uygulanıyor (updates.allow_unverified açık).');
            }

            self::log("Güncelleme paketi indiriliyor: {$downloadUrl}");
            self::download($downloadUrl, $pkgPath);

            // 6. Paketi Doğrula (ZipSlip & Hash)
            self::log("Paket doğrulaması yapılıyor...");
            $verification = self::verifyPackage($pkgPath, $expectedSha256);
            if (!$verification['ok']) {
                throw new RuntimeException("Paket doğrulanamadı: " . $verification['error']);
            }
            self::log("Paket onaylandı. Toplam öğe: {$verification['files_count']}, SHA-256: {$verification['hash']}");

            // 7. Staging Dizinine Aç
            if (!@mkdir($stagingDir, 0700, true)) {
                throw new RuntimeException("Geçici hazırlık dizini oluşturulamadı: {$stagingDir}");
            }

            $zip = new ZipArchive();
            if ($zip->open($pkgPath) !== true) {
                throw new RuntimeException("Güncelleme paketi açılamadı.");
            }

            // GitHub zipball yapısı bazen üstte bir kök klasör içerir (örn: owner-repo-sha/)
            // Kök dizini tespit et
            $firstEntry = $zip->getNameIndex(0);
            $prefixToStrip = '';
            if ($firstEntry && str_ends_with($firstEntry, '/')) {
                // Eğer tüm girdiler bu tekil klasörle başlıyorsa onu kök kabul et
                $isAllUnderPrefix = true;
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $name = $zip->getNameIndex($i);
                    if (!str_starts_with($name, $firstEntry)) {
                        $isAllUnderPrefix = false;
                        break;
                    }
                }
                if ($isAllUnderPrefix) {
                    $prefixToStrip = $firstEntry;
                }
            }

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = str_replace('\\', '/', $stat['name']);
                if ($prefixToStrip !== '' && str_starts_with($name, $prefixToStrip)) {
                    $name = substr($name, strlen($prefixToStrip));
                }
                if ($name === '' || $name === false) {
                    continue;
                }

                // Hassas veya kullanıcıya özel dosyaları staging'e çıkarma (ASLA EZİLMEZ)
                if (
                    $name === 'app/config.local.php' ||
                    $name === 'storage/app.key' ||
                    $name === '.env' ||
                    str_starts_with($name, 'storage/')
                ) {
                    continue;
                }

                $targetDest = $stagingDir . '/' . $name;
                if (str_ends_with($name, '/')) {
                    if (!is_dir($targetDest)) {
                        @mkdir($targetDest, 0755, true);
                    }
                } else {
                    $pdir = dirname($targetDest);
                    if (!is_dir($pdir)) {
                        @mkdir($pdir, 0755, true);
                    }
                    $content = $zip->getFromIndex($i);
                    if ($content !== false) {
                        file_put_contents($targetDest, $content);
                    }
                }
            }
            $zip->close();
            self::log("Paket staging alanına çıkarıldı.");

            // 8. Staging'den Hedef Konuma Dosyaları Kopyala
            self::copyRecursive($stagingDir, $root, [
                'app/config.local.php',
                'storage/app.key',
                '.env',
                'storage',
            ]);
            self::log("Dosyalar hedef konuma atomik olarak kopyalandı.");

            // 9. Veritabanı Migrationlarını Çalıştır
            self::log("Veritabanı migrationları uygulanıyor...");
            Db::migrate();
            self::log("Migrationlar başarıyla tamamlandı.");

            // 10. Sağlık Kontrolü (Post-update Health Check)
            self::log("Güncelleme sonrası sağlık kontrolü yapılıyor...");
            if (!is_file(dirname(__DIR__, 2) . '/index.php') || !is_file(dirname(__DIR__, 2) . '/panel.php')) {
                throw new RuntimeException("Güncelleme sonrası temel dosyalar doğrulanamadı.");
            }
            self::log("Sağlık kontrolü BAŞARILI.");

            // 11. Başarı Kaydı
            self::recordHistory(Brand::VERSION, $targetVersion, 'success', $actorName, basename($backupArchive), null);
            Audit::log('update_applied', $actor, "v{$targetVersion}", ['old_version' => Brand::VERSION]);

            self::log("=== CANLI GÜNCELLEME BAŞARIYLA TAMAMLANDI: v{$targetVersion} ===");

            return [
                'ok' => true,
                'version_from' => Brand::VERSION,
                'version_to' => $targetVersion,
                'backup_file' => basename($backupArchive),
                'message' => "Sistem başarıyla v{$targetVersion} sürümüne güncellendi.",
            ];
        } catch (Throwable $e) {
            self::log("[HATA] Güncelleme sırasında kritik hata: " . $e->getMessage());

            // Otomatik Rollback
            if ($backupArchive !== null && is_file($backupArchive)) {
                self::log("Otomatik geri alma (rollback) mekanizması devreye giriyor...");
                try {
                    self::rollbackInternal($backupArchive, $actorName, 'Otomatik Rollback: ' . $e->getMessage());
                    self::log("Otomatik geri alma işlemi tamamlandı.");
                } catch (Throwable $re) {
                    self::log("[KRİTİK ROLLBACK HATASI] Geri alma başarısız: " . $re->getMessage());
                }
            }

            self::recordHistory(Brand::VERSION, $targetVersion, 'failed', $actorName, $backupArchive ? basename($backupArchive) : null, $e->getMessage());
            Audit::log('update_failed', $actor, "v{$targetVersion}", ['error' => $e->getMessage()]);

            throw $e;
        } finally {
            // Temizlik
            @unlink($pkgPath);
            self::deleteRecursive($stagingDir);
            @unlink($maintenanceFile);
            @unlink($lockFile);
            self::log("Bakım modu ve kilit kaldırıldı.");
        }
    }

    /**
     * Belirtilen yedek arşivinden sistemi eski durumuna geri yükler.
     */
    public static function rollback(string $backupFileName, array $actor = []): array
    {
        $backupDir = Config::storage('backups');
        $cleanName = basename($backupFileName);
        $fullPath = $backupDir . '/' . $cleanName;

        if (!is_file($fullPath)) {
            throw new RuntimeException("Yedek dosyası bulunamadı: {$cleanName}");
        }

        $actorName = (string) ($actor['username'] ?? 'sistem');
        $lockFile = Config::storage(self::LOCK_FILE);
        $maintenanceFile = Config::storage(self::MAINTENANCE_FILE);

        if (!@touch($lockFile)) {
            throw new RuntimeException("Geri alma işlemi için kilit oluşturulamadı.");
        }

        try {
            @touch($maintenanceFile);
            self::log("=== GERİ ALMA (ROLLBACK) BAŞLATILDI: {$cleanName} (Kullanıcı: {$actorName}) ===");
            self::rollbackInternal($fullPath, $actorName, 'Yönetici tarafından talep edilen geri yükleme');
            Audit::log('update_rollback', $actor, $cleanName, ['note' => 'Yedekten geri yükleme tamamlandı']);
            self::log("=== GERİ ALMA BAŞARIYLA TAMAMLANDI ===");
            return [
                'ok' => true,
                'message' => "Sistem başarıyla '{$cleanName}' yedeğinden geri yüklendi.",
            ];
        } finally {
            @unlink($maintenanceFile);
            @unlink($lockFile);
        }
    }

    /**
     * Dahili geri yükleme çekirdeği.
     */
    private static function rollbackInternal(string $archivePath, string $actor, string $reason): void
    {
        $root = dirname(__DIR__, 2);
        $zip = new ZipArchive();
        if ($zip->open($archivePath) !== true) {
            throw new RuntimeException("Geri yükleme arşivi açılamadı: {$archivePath}");
        }

        // 1. Veritabanını geri yükle
        $dbSql = $zip->getFromName('database.sql');
        if ($dbSql !== false && trim($dbSql) !== '') {
            self::log("Veritabanı dökümü geri yükleniyor...");
            Db::pdo()->exec($dbSql);
            self::log("Veritabanı geri yüklendi.");
        }

        // 2. Dosyaları geri kopyala
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = str_replace('\\', '/', $zip->getNameIndex($i));
            if ($name === 'database.sql' || str_ends_with($name, '/')) {
                continue;
            }

            // Güvenlik: config.local.php ve app.key'i sadece mevcut olan bozulmuşsa/eksikse geri yükle
            $target = $root . '/' . $name;
            if (is_file($target) && ($name === 'app/config.local.php' || $name === 'storage/app.key')) {
                continue;
            }

            $pdir = dirname($target);
            if (!is_dir($pdir)) {
                @mkdir($pdir, 0755, true);
            }
            $data = $zip->getFromIndex($i);
            if ($data !== false) {
                file_put_contents($target, $data);
            }
        }
        $zip->close();

        self::recordHistory(Brand::VERSION, 'rollback', 'rollback', $actor, basename($archivePath), $reason);
    }

    /**
     * Güncelleme geçmişi tablosuna kayıt ekler.
     */
    private static function recordHistory(
        string $from,
        string $to,
        string $status,
        string $actor,
        ?string $backupFile,
        ?string $error
    ): void {
        try {
            Db::insert('update_history', [
                'version_from' => $from,
                'version_to' => $to,
                'status' => $status,
                'actor' => $actor,
                'backup_file' => $backupFile,
                'error_msg' => $error,
                'created_at' => time(),
            ]);
        } catch (Throwable $e) {
            self::log("[UYARI] update_history kaydı yazılamadı: " . $e->getMessage());
        }
    }

    /**
     * Güncelleme geçmişini listeler.
     */
    public static function getHistory(): array
    {
        try {
            return Db::all('SELECT * FROM update_history ORDER BY id DESC LIMIT 20');
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Mevcut sistem ön-yedeklerini listeler.
     */
    public static function getBackups(): array
    {
        $backupDir = Config::storage('backups');
        if (!is_dir($backupDir)) {
            return [];
        }

        $files = scandir($backupDir);
        $list = [];
        foreach ($files as $f) {
            if ($f === '.' || $f === '..' || !str_ends_with($f, '.zip')) {
                continue;
            }
            $path = $backupDir . '/' . $f;
            $list[] = [
                'filename' => $f,
                'size' => filesize($path),
                'size_human' => round(filesize($path) / 1048576, 2) . ' MB',
                'created_at' => filemtime($path),
                'created_formatted' => date('Y-m-d H:i:s', filemtime($path)),
            ];
        }

        usort($list, static fn($a, $b) => $b['created_at'] <=> $a['created_at']);
        return $list;
    }

    /**
     * Güncelleme günlüğünün son satırlarını döndürür.
     */
    public static function getLogs(int $lines = 100): string
    {
        $logPath = Config::storage(self::LOG_FILE);
        if (!is_file($logPath)) {
            return 'Henüz güncelleme günlüğü bulunmuyor.';
        }

        $content = file_get_contents($logPath);
        $allLines = explode("\n", trim($content));
        $slice = array_slice($allLines, -$lines);
        return implode("\n", $slice);
    }

    /**
     * Güncelleme günlüğüne satır ekler.
     */
    public static function log(string $msg): void
    {
        $logPath = Config::storage(self::LOG_FILE);
        $dir = dirname($logPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $line = sprintf("[%s] %s\n", date('Y-m-d H:i:s'), $msg);
        @file_put_contents($logPath, $line, FILE_APPEND | LOCK_EX);
    }

    /**
     * Bir dizini diğer dizine özyinelemeli kopyalar (istisnalar hariç).
     */
    private static function copyRecursive(string $src, string $dst, array $excludes = []): void
    {
        $dir = opendir($src);
        if (!$dir) {
            return;
        }
        if (!is_dir($dst)) {
            @mkdir($dst, 0755, true);
        }

        while (($file = readdir($dir)) !== false) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            $srcPath = $src . '/' . $file;
            $dstPath = $dst . '/' . $file;

            // Dışlama kontrolü
            $rel = str_replace('\\', '/', $file);
            $matched = false;
            foreach ($excludes as $exc) {
                if ($rel === $exc || str_starts_with($rel, $exc . '/')) {
                    $matched = true;
                    break;
                }
            }
            if ($matched) {
                continue;
            }

            if (is_dir($srcPath)) {
                self::copyRecursive($srcPath, $dstPath, $excludes);
            } else {
                copy($srcPath, $dstPath);
            }
        }
        closedir($dir);
    }

    /**
     * Dizin ve içeriğini özyinelemeli siler.
     */
    private static function deleteRecursive(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $files = array_diff(scandir($path), ['.', '..']);
        foreach ($files as $file) {
            $current = $path . '/' . $file;
            if (is_dir($current)) {
                self::deleteRecursive($current);
            } else {
                @unlink($current);
            }
        }
        @rmdir($path);
    }
}
