<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 * K1: Koruma Altyapısı (Protected Paths, Read-Only Remote Commands, Findings & Risk Acceptance)
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;
use Throwable;

final class Protection
{
    public const SEVERITIES = ['info', 'low', 'medium', 'high', 'critical'];
    public const CATEGORIES = ['permissions', 'integrity', 'config', 'secrets', 'network'];
    public const CONFIDENCES = ['low', 'medium', 'high'];
    public const STATUSES = ['open', 'accepted', 'resolved'];
    public const MAX_CMD_OUTPUT = 131072; // 128 KB output limit

    /**
     * Strict read-only command allowlist.
     * Each entry specifies the executable template and regex validations for its parameters.
     */
    public const READONLY_ALLOWLIST = [
        'file_stat' => [
            'desc' => 'Dosya veya dizin izin ve sahiplik bilgisi (stat)',
            'args' => [
                'path' => '#^/[A-Za-z0-9._/+@~-]{1,350}$#',
            ],
            'template' => 'stat -f "%%Sp %%Su %%Sg %%z %%m %%N" %s 2>/dev/null || stat -c "%%A %%U %%G %%s %%Y %%n" %s 2>/dev/null',
            'argc' => 1,
            'duplicate_arg' => true,
        ],
        'file_hash' => [
            'desc' => 'Dosya sha256 bütünlük kontrolü',
            'args' => [
                'path' => '#^/[A-Za-z0-9._/+@~-]{1,350}$#',
            ],
            'template' => 'sha256 -q %s 2>/dev/null || sha256sum %s 2>/dev/null | cut -d" " -f1',
            'argc' => 1,
            'duplicate_arg' => true,
        ],
        'file_head' => [
            'desc' => 'Dosyanın ilk satırlarını güvenli okuma',
            'args' => [
                'lines' => '/^[1-9][0-9]{0,2}$/', // max 999 lines
                'path' => '#^/[A-Za-z0-9._/+@~-]{1,350}$#',
            ],
            'template' => 'head -n %s %s 2>/dev/null',
            'argc' => 2,
        ],
        'list_dir' => [
            'desc' => 'Dizin listesi (ls -la)',
            'args' => [
                'path' => '#^/[A-Za-z0-9._/+@~-]{1,350}$#',
            ],
            'template' => 'ls -la %s 2>/dev/null',
            'argc' => 1,
        ],
        'find_files' => [
            'desc' => 'Dizin içindeki dosyaları listeleme',
            'args' => [
                'path' => '#^/[A-Za-z0-9._/+@~-]{1,350}$#',
                'maxdepth' => '/^[1-5]$/',
            ],
            'template' => 'find %s -maxdepth %s -type f 2>/dev/null',
            'argc' => 2,
        ],
        'check_process' => [
            'desc' => 'Çalışan süreç kontrolü (pgrep)',
            'args' => [
                'pattern' => '/^[A-Za-z0-9._-]{1,64}$/',
            ],
            'template' => 'pgrep -lf %s 2>/dev/null || ps aux | grep -v grep | grep %s',
            'argc' => 1,
            'duplicate_arg' => true,
        ],
        'check_ports' => [
            'desc' => 'Dinlenen portlar kontrolü (sockstat/netstat)',
            'args' => [],
            'template' => 'sockstat -4 -l 2>/dev/null || netstat -tuln 2>/dev/null || ss -tuln 2>/dev/null',
            'argc' => 0,
        ],
        'disk_usage' => [
            'desc' => 'Disk alanı kontrolü',
            'args' => [
                'path' => '#^/[A-Za-z0-9._/+@~-]{1,350}$#',
            ],
            'template' => 'df -k %s 2>/dev/null',
            'argc' => 1,
        ],
        'file_type' => [
            'desc' => 'Dosya türü tanımlama (ELF/text/binary)',
            'args' => [
                'path' => '#^/[A-Za-z0-9._/+@~-]{1,350}$#',
            ],
            'template' => 'file -b %s 2>/dev/null',
            'argc' => 1,
        ],
        'scan_cron' => [
            'desc' => 'Kullanıcı ve sistem zamanlanmış görevleri (crontab)',
            'args' => [],
            'template' => 'crontab -l 2>/dev/null; cat /etc/crontab /etc/cron.d/* 2>/dev/null | grep -v "^#" | grep -v "^$" | head -n 50',
            'argc' => 0,
        ],
        'scan_ssh_keys' => [
            'desc' => 'SSH yetkili anahtarlar dosyası (authorized_keys)',
            'args' => [
                'path' => '#^/[A-Za-z0-9._/+@~-]{1,350}$#',
            ],
            'template' => 'cat %s 2>/dev/null | grep -v "^#" | grep -v "^$" | head -n 30',
            'argc' => 1,
        ],
        'scan_processes' => [
            'desc' => 'Çalışan süreçler kaynak ve komut listesi (ps)',
            'args' => [],
            'template' => 'ps aux -o pid,user,%%cpu,%%mem,command 2>/dev/null | head -n 80',
            'argc' => 0,
        ],
        'scan_webshell' => [
            'desc' => 'Web dizininde şüpheli kod kalıplarını arama',
            'args' => [
                'path' => '#^/[A-Za-z0-9._/+@~-]{1,350}$#',
            ],
            'template' => 'grep -rn -m 10 --include="*.php" --include="*.cgi" -E "(eval\(|base64_decode\(|gzinflate\(|passthru\(|shell_exec\()" %s 2>/dev/null | head -n 30',
            'argc' => 1,
        ],
    ];

    /* ================================================================== 6.1 Korunan Yollar */

    public static function normalizePath(string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            return '/';
        }
        $parts = [];
        $segments = explode('/', str_replace('\\', '/', $path));
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($parts);
            } else {
                $parts[] = $segment;
            }
        }
        return '/' . implode('/', $parts);
    }

    /**
     * Default protected paths seeded for Metin2 server infrastructure.
     * Note: Initial registration NEVER changes file permissions or ownership on the server.
     */
    public static function defaultPaths(int $serverId = 1, string $tenantId = 'default'): array
    {
        return [
            ['path' => '/usr/game/share/bin/game', 'path_type' => 'file', 'is_recursive' => false, 'description' => 'Metin2 Game ana binary'],
            ['path' => '/usr/game/share/bin/db', 'path_type' => 'file', 'is_recursive' => false, 'description' => 'Metin2 DB ana binary'],
            ['path' => '/usr/game/cores', 'path_type' => 'directory', 'is_recursive' => true, 'description' => 'Kanal çalışma dizinleri ve sembolik bağlar'],
            ['path' => '/usr/game/share/locale', 'path_type' => 'directory', 'is_recursive' => true, 'description' => 'Oyun locale, proto ve quest verileri'],
            ['path' => '/usr/game/share/data', 'path_type' => 'directory', 'is_recursive' => true, 'description' => 'Oyun konfigürasyon ve veri dizini'],
            ['path' => 'app/config.local.php', 'path_type' => 'file', 'is_recursive' => false, 'description' => 'Panel yerel veritabanı ve kimlik bilgileri'],
            ['path' => 'storage/app.key', 'path_type' => 'file', 'is_recursive' => false, 'description' => 'Panel ana şifreleme anahtarı'],
        ];
    }

    public static function ensureDefaultPaths(string $tenantId = 'default', int $serverId = 1): void
    {
        if (!Db::configured()) {
            return;
        }
        try {
            $existingCount = (int) Db::one(
                'SELECT COUNT(*) as c FROM protected_paths WHERE tenant_id = ? AND server_id = ?',
                [$tenantId, $serverId]
            )['c'];

            if ($existingCount === 0) {
                $now = time();
                foreach (self::defaultPaths($serverId, $tenantId) as $p) {
                    Db::insert('protected_paths', [
                        'tenant_id' => $tenantId,
                        'server_id' => $serverId,
                        'path' => $p['path'],
                        'path_type' => $p['path_type'],
                        'is_recursive' => $p['is_recursive'] ? 1 : 0,
                        'allow_read' => 1,
                        'allow_write' => 0,
                        'description' => $p['description'],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        } catch (Throwable) {}
    }

    public static function registerPath(
        string $tenantId,
        int $serverId,
        string $path,
        string $type = 'file',
        bool $isRecursive = false,
        string $description = ''
    ): array {
        $path = self::normalizePath($path);
        if ($path === '/' || strlen($path) < 2) {
            throw ApiError::validation('path', 'Kök dizin tek başına korunan yol olarak kaydedilemez.');
        }
        if (!in_array($type, ['file', 'directory'], true)) {
            throw ApiError::validation('path_type', 'Yol türü file veya directory olmalıdır.');
        }

        $now = time();
        $id = (int) Db::insert('protected_paths', [
            'tenant_id' => $tenantId,
            'server_id' => $serverId,
            'path' => $path,
            'path_type' => $type,
            'is_recursive' => $isRecursive ? 1 : 0,
            'allow_read' => 1,
            'allow_write' => 0,
            'description' => mb_substr(trim($description), 0, 255),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [
            'id' => $id,
            'tenant_id' => $tenantId,
            'server_id' => $serverId,
            'path' => $path,
            'path_type' => $type,
            'is_recursive' => $isRecursive,
            'description' => $description,
            'created_at' => $now,
        ];
    }

    public static function listPaths(string $tenantId, int $serverId): array
    {
        if (!Db::configured()) {
            return [];
        }
        self::ensureDefaultPaths($tenantId, $serverId);
        return Db::all(
            'SELECT id, tenant_id, server_id, path, path_type, is_recursive, allow_read, allow_write, description, created_at, updated_at
             FROM protected_paths
             WHERE tenant_id = ? AND server_id = ?
             ORDER BY path_type DESC, path ASC',
            [$tenantId, $serverId]
        );
    }

    public static function removePath(string $tenantId, int $serverId, int $id): bool
    {
        $res = Db::exec(
            'DELETE FROM protected_paths WHERE id = ? AND tenant_id = ? AND server_id = ?',
            [$id, $tenantId, $serverId]
        );
        return $res > 0;
    }

    /**
     * Server-side boundary check: validates that a target path or symlink destination
     * stays within expected boundaries and prevents path traversal escapes.
     */
    public static function validatePathBoundary(string $tenantId, int $serverId, string $candidatePath, ?string $realResolvedPath = null): array
    {
        $normalized = self::normalizePath($candidatePath);

        // Path traversal rejection
        if (str_contains($candidatePath, '..') || str_contains($candidatePath, "\0")) {
            return [
                'ok' => false,
                'error' => 'Path traversal veya geçersiz karakter tespit edildi.',
                'path' => $normalized,
                'escaped' => true,
            ];
        }

        // Sensitive system locations check
        $systemForbidden = ['/etc/shadow', '/etc/master.passwd', '/proc', '/dev', '/sys'];
        foreach ($systemForbidden as $forbidden) {
            if ($normalized === $forbidden || str_starts_with($normalized, $forbidden . '/')) {
                return [
                    'ok' => false,
                    'error' => 'Sistem hassas dizinlerine erişim sınırlandırılmıştır (' . $forbidden . ').',
                    'path' => $normalized,
                    'escaped' => true,
                ];
            }
        }

        // If realpath / symlink target is provided, verify it does not escape to arbitrary outside root
        if ($realResolvedPath !== null) {
            $realNorm = self::normalizePath($realResolvedPath);
            foreach ($systemForbidden as $forbidden) {
                if ($realNorm === $forbidden || str_starts_with($realNorm, $forbidden . '/')) {
                    return [
                        'ok' => false,
                        'error' => 'Sembolik bağ hedefi hassas sistem dizinine işaret ediyor (' . $realNorm . ').',
                        'path' => $normalized,
                        'real_path' => $realNorm,
                        'escaped' => true,
                    ];
                }
            }
        }

        return [
            'ok' => true,
            'path' => $normalized,
            'real_path' => $realResolvedPath ? self::normalizePath($realResolvedPath) : $normalized,
            'escaped' => false,
        ];
    }

    /**
     * POST protection/exec-readonly için yol argümanlarına sıkı jail ve güvenlik kontrolü.
     */
    public static function validateExecReadOnlyPath(string $path, ?object $ssh = null): void
    {
        $normalized = self::normalizePath($path);
        if (str_contains($path, '..') || str_contains($path, "\0")) {
            throw ApiError::validation('path', 'Path traversal yasaklandı.');
        }

        // Server-side realpath check if SSH object provided
        if ($ssh !== null && method_exists($ssh, 'run')) {
            try {
                $rpRes = $ssh->run('realpath ' . Ssh::q($path) . ' 2>/dev/null', 5);
                $rpOut = trim((string) ($rpRes['out'] ?? ''));
                if ($rpOut !== '' && str_starts_with($rpOut, '/')) {
                    $normalized = self::normalizePath($rpOut);
                }
            } catch (\Throwable) {}
        }

        // Yasaklı sistem dizinleri
        $systemForbidden = ['/root', '/etc/ssh', '/var/db/mysql', '/etc/shadow', '/etc/master.passwd', '/proc', '/dev', '/sys'];
        foreach ($systemForbidden as $forbidden) {
            if ($normalized === $forbidden || str_starts_with($normalized, $forbidden . '/')) {
                throw ApiError::validation('path', 'Yasaklı sistem dizinine erişim engellendi (' . $forbidden . ').');
            }
        }

        if (preg_match('#^/home/[^/]+/\.ssh(?:/|$)#', $normalized) || str_contains($normalized, '/.ssh')) {
            throw ApiError::validation('path', 'SSH dizinlerine erişim engellendi.');
        }

        // Files::isSensitive engeli
        if (Files::isSensitive($normalized)) {
            throw ApiError::validation('path', 'Hassas dosyalara erişim sınırlandırılmıştır.');
        }
    }

    public static function isPathProtected(string $tenantId, int $serverId, string $candidatePath): bool
    {
        $norm = self::normalizePath($candidatePath);
        $paths = self::listPaths($tenantId, $serverId);

        foreach ($paths as $p) {
            $pNorm = self::normalizePath((string) $p['path']);
            if ($p['path_type'] === 'file' && $norm === $pNorm) {
                return true;
            }
            if ($p['path_type'] === 'directory') {
                if ($norm === $pNorm) {
                    return true;
                }
                if ($p['is_recursive'] && str_starts_with($norm, rtrim($pNorm, '/') . '/')) {
                    return true;
                }
            }
        }
        return false;
    }

    /* ================================================================== 6.2 Yalnızca Okuyan Uzak Komut Katmanı */

    public static function executeReadOnly(
        object $ssh,
        string $tenantId,
        int $serverId,
        string $commandKey,
        array $args,
        array $actor
    ): array {
        $startMs = (int) (microtime(true) * 1000);

        // 1. Yetki ve Sunucu İzolasyon Doğrulaması (Yalnızca protection.manage: admin ve sistem)
        if (!Users::can($actor, 'protection.manage')) {
            throw new ApiError('Komut çalıştırma yetkiniz bulunmuyor.', 403, 'forbidden');
        }

        $activeServer = Servers::current();
        if ((int) $activeServer['id'] !== $serverId) {
            throw new ApiError('Erişim sınırı ihlali: Aktif sunucu bağlamı hedef sunucu ile eşleşmiyor.', 403, 'server_boundary_violation');
        }

        // 2. Allowlist Kontrolü
        if (!isset(self::READONLY_ALLOWLIST[$commandKey])) {
            self::logCommand($tenantId, $serverId, (int) ($actor['id'] ?? 0), $commandKey, '', 'rejected', 'Komut allowlist dışı');
            throw ApiError::validation('command', 'İstenen komut salt-okunur allowlist içerisinde yer almıyor: ' . htmlspecialchars($commandKey));
        }

        $def = self::READONLY_ALLOWLIST[$commandKey];

        // 3. Argüman Doğrulama ve Güvenli Kaçış (Injection Koruma)
        $escapedArgs = [];
        foreach ($def['args'] as $argName => $regex) {
            $val = (string) ($args[$argName] ?? '');
            if ($val === '') {
                throw ApiError::validation($argName, "Gerekli '$argName' parametresi eksik.");
            }

            // Shell metakarakter kontrolü
            if (preg_match('/[;&|`$<>\r\n\0]/', $val)) {
                self::logCommand($tenantId, $serverId, (int) ($actor['id'] ?? 0), $commandKey, $val, 'rejected', 'Metakarakter enjeksiyonu engellendi');
                throw ApiError::validation($argName, 'Güvenlik ihlali: Parametre shell metakarakteri içeremez.');
            }

            // Regex kontrolü
            if (!preg_match($regex, $val)) {
                throw ApiError::validation($argName, "Parametre formatı geçersiz: $argName");
            }

            // Path argümanları için sınır ve realpath kontrolü
            if ($argName === 'path') {
                $realResolved = null;
                if (method_exists($ssh, 'run')) {
                    try {
                        $rpRes = $ssh->run('realpath ' . Ssh::q($val) . ' 2>/dev/null', 5);
                        $rpOut = trim((string) ($rpRes['out'] ?? ''));
                        if ($rpOut !== '' && str_starts_with($rpOut, '/')) {
                            $realResolved = $rpOut;
                        }
                    } catch (\Throwable) {}
                }
                $boundaryCheck = self::validatePathBoundary($tenantId, $serverId, $val, $realResolved);
                if (!$boundaryCheck['ok']) {
                    throw ApiError::validation('path', $boundaryCheck['error']);
                }
            }

            $escapedArgs[$argName] = Ssh::q($val);
        }

        // 4. Komut Şablonunu Oluşturma
        if (!empty($def['duplicate_arg']) && count($escapedArgs) === 1) {
            $argVal = reset($escapedArgs);
            $cmd = sprintf($def['template'], $argVal, $argVal);
        } elseif ($def['argc'] > 0) {
            $cmd = vsprintf($def['template'], array_values($escapedArgs));
        } else {
            $cmd = $def['template'];
        }

        // 5. Kesinlikle Değiştirici / Tehlikeli Komut İçermediğini Teyit Et
        $dangerousWords = ['\brm\b', '\bkill\b', '\bkillall\b', '\bpkill\b', '\bchmod\b', '\bchown\b', '\bmv\b', '\bcp\b', '\bsh\b', '\bbash\b', '\bsed\b', '\btruncate\b', '\bdd\b'];
        foreach ($dangerousWords as $pattern) {
            if (preg_match('/' . $pattern . '/i', $cmd)) {
                self::logCommand($tenantId, $serverId, (int) ($actor['id'] ?? 0), $commandKey, $cmd, 'rejected', 'Zararlı komut engellendi');
                throw new ApiError('Güvenlik kuralı: Bu katmanda sistem durumunu değiştiren komutlar çalıştırılamaz.', 403, 'unsafe_command');
            }
        }

        // 6. Zaman Aşımı ve Boyut Sınırlı Çalıştırma
        $timeout = 15;
        $status = 'success';
        $out = '';
        try {
            $res = $ssh->run($cmd, $timeout);
            $out = (string) ($res['out'] ?? $res['output'] ?? '');
            if (strlen($out) > self::MAX_CMD_OUTPUT) {
                $out = substr($out, 0, self::MAX_CMD_OUTPUT) . "\n... [Çıktı boyutu 128KB limitini aştığı için kesildi]";
            }
        } catch (Throwable $e) {
            $status = str_contains($e->getMessage(), 'timed out') ? 'timeout' : 'failed';
            $out = 'Hata: ' . $e->getMessage();
        }

        if (in_array($commandKey, ['file_head', 'scan_ssh_keys'], true)) {
            $out = self::maskSensitiveEvidence($out);
            $out = Worker::maskSecrets($out);
        }

        $durationMs = (int) ((microtime(true) * 1000) - $startMs);
        self::logCommand($tenantId, $serverId, (int) ($actor['id'] ?? 0), $commandKey, $cmd, $status, mb_substr($out, 0, 500), $durationMs);

        return [
            'command_key' => $commandKey,
            'status' => $status,
            'output' => $out,
            'duration_ms' => $durationMs,
        ];
    }

    private static function logCommand(
        string $tenantId,
        int $serverId,
        int $userId,
        string $commandKey,
        string $command,
        string $status,
        ?string $outputSnippet = null,
        int $durationMs = 0
    ): void {
        if (!Db::configured()) {
            return;
        }
        try {
            Db::insert('protection_command_log', [
                'tenant_id' => $tenantId,
                'server_id' => $serverId,
                'user_id' => $userId,
                'command_key' => $commandKey,
                'executed_command' => mb_substr($command, 0, 1000),
                'status' => $status,
                'output_snippet' => mb_substr((string) $outputSnippet, 0, 1000),
                'execution_time_ms' => $durationMs,
                'created_at' => time(),
            ]);
        } catch (Throwable) {}
    }

    /* ================================================================== 6.3 Bulgu Tablosu & Risk Kabulü */

    public static function maskSensitiveEvidence(string $text): string
    {
        // Mask passwords / api keys / secrets in key=value, key: value, json or raw formats
        $text = (string) preg_replace_callback(
            '/([a-z0-9_-]*(?:password|pass|secret|token|key|cred)[a-z0-9_-]*)\s*[:=]\s*(?:"([^"]+)"|\'([^\']+)\'|([^\s,;]+))/i',
            function ($m) {
                $key = $m[1];
                $val = $m[2] !== '' ? $m[2] : ($m[3] !== '' ? $m[3] : $m[4]);
                $prefix = substr($val, 0, min(2, strlen($val)));
                return $key . ': "' . $prefix . '****"';
            },
            $text
        );
        // Mask RSA / ED25519 private keys
        $text = (string) preg_replace('/-----BEGIN [A-Z0-9_ ]+PRIVATE KEY-----[\s\S]*?-----END [A-Z0-9_ ]+PRIVATE KEY-----/s', "-----BEGIN PRIVATE KEY-----\n[MASKELENDİ: ÖZEL ANAHTAR]\n-----END PRIVATE KEY-----", $text);
        // Mask bcrypt / argon hashes
        $text = (string) preg_replace('/\$2[aby]\$\d{2}\$[A-Za-z0-9.\/]{53}/', '$2y$10$****[HASH_MASKED]****', $text);
        return $text;
    }

    public static function recordFinding(string $tenantId, int $serverId, array $data): array
    {
        $targetPath = self::normalizePath((string) ($data['target_path'] ?? ''));
        $checkName = (string) ($data['check_name'] ?? 'general_check');
        $findingId = 'pfind_' . hash('sha256', "{$tenantId}:{$serverId}:{$checkName}:{$targetPath}");

        $category = (string) ($data['category'] ?? 'permissions');
        if (!in_array($category, self::CATEGORIES, true)) {
            $category = 'permissions';
        }

        $severity = (string) ($data['severity'] ?? 'info');
        if (!in_array($severity, self::SEVERITIES, true)) {
            $severity = 'info';
        }

        $confidence = (string) ($data['confidence'] ?? 'high');
        if (!in_array($confidence, self::CONFIDENCES, true)) {
            $confidence = 'high';
        }

        $isGameDefault = !empty($data['is_game_default']);
        $evidence = self::maskSensitiveEvidence((string) ($data['evidence'] ?? ''));
        $title = mb_substr((string) ($data['title'] ?? 'Güvenlik Bulgusu'), 0, 255);
        $message = (string) ($data['message'] ?? '');
        $now = time();

        if (Db::configured()) {
            $existing = Db::one(
                'SELECT id, risk_accepted, status, first_seen_at, audit_history FROM protection_findings WHERE finding_id = ?',
                [$findingId]
            );

            if ($existing) {
                Db::exec(
                    'UPDATE protection_findings SET last_seen_at = ?, severity = ?, message = ?, evidence = ?, updated_at = ? WHERE id = ?',
                    [$now, $severity, $message, $evidence, $now, $existing['id']]
                );
                return ['finding_id' => $findingId, 'status' => $existing['status'], 'updated' => true];
            }

            Db::insert('protection_findings', [
                'finding_id' => $findingId,
                'tenant_id' => $tenantId,
                'server_id' => $serverId,
                'category' => $category,
                'severity' => $severity,
                'target_path' => mb_substr($targetPath, 0, 255),
                'check_name' => $checkName,
                'title' => $title,
                'message' => $message,
                'evidence' => $evidence,
                'confidence' => $confidence,
                'is_game_default' => $isGameDefault ? 1 : 0,
                'risk_accepted' => 0,
                'status' => 'open',
                'first_seen_at' => $now,
                'last_seen_at' => $now,
                'audit_history' => json_encode([
                    ['action' => 'detected', 'time' => $now, 'detail' => 'İlk bulgu tespiti']
                ], JSON_UNESCAPED_UNICODE),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        if (in_array($severity, ['critical', 'high'], true) && !$isGameDefault) {
            try {
                $sev = $severity === 'critical' ? Events::SEV_CRITICAL : Events::SEV_WARNING;
                Events::record(Events::TYPE_SECURITY_ALERT, $sev, "protection:{$findingId}", $title, null, null, [
                    'tenant_id' => $tenantId,
                    'server_id' => $serverId,
                    'finding_id' => $findingId,
                    'category' => $category,
                ]);
            } catch (\Throwable) {}
        }

        return ['finding_id' => $findingId, 'status' => 'open', 'created' => true];
    }

    public static function listFindings(string $tenantId, int $serverId, array $filters = []): array
    {
        if (!Db::configured()) {
            return [];
        }

        $sql = 'SELECT id, finding_id, tenant_id, server_id, category, severity, target_path, check_name, title,
                       message, evidence, confidence, is_game_default, risk_accepted, accepted_by, accepted_at,
                       accepted_reason, status, first_seen_at, last_seen_at, audit_history, created_at, updated_at
                FROM protection_findings
                WHERE tenant_id = ? AND server_id = ?';
        $params = [$tenantId, $serverId];

        if (!empty($filters['category']) && in_array($filters['category'], self::CATEGORIES, true)) {
            $sql .= ' AND category = ?';
            $params[] = $filters['category'];
        }

        if (!empty($filters['severity']) && in_array($filters['severity'], self::SEVERITIES, true)) {
            $sql .= ' AND severity = ?';
            $params[] = $filters['severity'];
        }

        if (!empty($filters['status']) && in_array($filters['status'], self::STATUSES, true)) {
            $sql .= ' AND status = ?';
            $params[] = $filters['status'];
        }

        if (isset($filters['is_game_default']) && $filters['is_game_default'] !== '') {
            $sql .= ' AND is_game_default = ?';
            $params[] = (int) (bool) $filters['is_game_default'];
        }

        if (isset($filters['risk_accepted']) && $filters['risk_accepted'] !== '') {
            $sql .= ' AND risk_accepted = ?';
            $params[] = (int) (bool) $filters['risk_accepted'];
        }

        $sql .= ' ORDER BY CASE severity
                    WHEN "critical" THEN 1
                    WHEN "high" THEN 2
                    WHEN "medium" THEN 3
                    WHEN "low" THEN 4
                    ELSE 5 END ASC, last_seen_at DESC';

        $rows = Db::all($sql, $params);
        return array_map(static function ($r) {
            $r['audit_history'] = json_decode((string) ($r['audit_history'] ?? '[]'), true) ?: [];
            return $r;
        }, $rows);
    }

    public static function getFinding(string $tenantId, int $serverId, string $findingId): ?array
    {
        if (!Db::configured()) {
            return null;
        }
        $r = Db::one(
            'SELECT * FROM protection_findings WHERE finding_id = ? AND tenant_id = ? AND server_id = ?',
            [$findingId, $tenantId, $serverId]
        );
        if (!$r && ctype_digit($findingId)) {
            $r = Db::one(
                'SELECT * FROM protection_findings WHERE id = ? AND tenant_id = ? AND server_id = ?',
                [(int) $findingId, $tenantId, $serverId]
            );
        }
        if ($r) {
            $r['audit_history'] = json_decode((string) ($r['audit_history'] ?? '[]'), true) ?: [];
        }
        return $r;
    }

    public static function acceptRisk(
        string $tenantId,
        int $serverId,
        string $findingId,
        string $actorName,
        string $reason,
        bool $isGameDefault = false
    ): array {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) < 5) {
            throw ApiError::validation('reason', 'Risk kabulü için geçerli ve açıklayıcı bir gerekçe girilmelidir (en az 5 karakter).');
        }

        $f = self::getFinding($tenantId, $serverId, $findingId);
        if (!$f) {
            throw ApiError::notFound('Bulgu bulunamadı.');
        }

        $now = time();
        $history = $f['audit_history'];
        $history[] = [
            'action' => 'accept_risk',
            'actor' => $actorName,
            'time' => $now,
            'reason' => $reason,
            'is_game_default' => $isGameDefault,
        ];

        Db::exec(
            'UPDATE protection_findings SET
                risk_accepted = 1,
                accepted_by = ?,
                accepted_at = ?,
                accepted_reason = ?,
                status = "accepted",
                is_game_default = ?,
                audit_history = ?,
                updated_at = ?
             WHERE id = ?',
            [
                $actorName,
                $now,
                $reason,
                $isGameDefault ? 1 : (int) $f['is_game_default'],
                json_encode($history, JSON_UNESCAPED_UNICODE),
                $now,
                $f['id'],
            ]
        );

        Audit::log('protection.accept_risk', ['display_name' => $actorName], $findingId, [
            'path' => $f['target_path'],
            'reason' => $reason,
            'is_game_default' => $isGameDefault,
        ]);

        return ['ok' => true, 'finding_id' => $findingId, 'status' => 'accepted'];
    }

    public static function resolveFinding(
        string $tenantId,
        int $serverId,
        string $findingId,
        string $actorName,
        string $note = ''
    ): array {
        $f = self::getFinding($tenantId, $serverId, $findingId);
        if (!$f) {
            throw ApiError::notFound('Bulgu bulunamadı.');
        }

        $now = time();
        $history = $f['audit_history'];
        $history[] = [
            'action' => 'resolved',
            'actor' => $actorName,
            'time' => $now,
            'note' => trim($note),
        ];

        Db::exec(
            'UPDATE protection_findings SET
                status = "resolved",
                audit_history = ?,
                updated_at = ?
             WHERE id = ?',
            [
                json_encode($history, JSON_UNESCAPED_UNICODE),
                $now,
                $f['id'],
            ]
        );

        Audit::log('protection.resolve', ['display_name' => $actorName], $findingId, [
            'path' => $f['target_path'],
            'note' => $note,
        ]);

        return ['ok' => true, 'finding_id' => $findingId, 'status' => 'resolved'];
    }

    public static function summary(string $tenantId, int $serverId): array
    {
        if (!Db::configured()) {
            return [
                'total' => 0,
                'open' => 0,
                'accepted' => 0,
                'resolved' => 0,
                'critical' => 0,
                'high' => 0,
                'medium' => 0,
                'low' => 0,
                'info' => 0,
                'game_defaults' => 0,
                'protected_paths_count' => 0,
            ];
        }

        self::ensureDefaultPaths($tenantId, $serverId);

        $counts = Db::one(
            'SELECT
                COUNT(*) as total,
                SUM(CASE WHEN status = "open" THEN 1 ELSE 0 END) as open_count,
                SUM(CASE WHEN status = "accepted" THEN 1 ELSE 0 END) as accepted_count,
                SUM(CASE WHEN status = "resolved" THEN 1 ELSE 0 END) as resolved_count,
                SUM(CASE WHEN severity = "critical" AND status = "open" THEN 1 ELSE 0 END) as critical_count,
                SUM(CASE WHEN severity = "high" AND status = "open" THEN 1 ELSE 0 END) as high_count,
                SUM(CASE WHEN severity = "medium" AND status = "open" THEN 1 ELSE 0 END) as medium_count,
                SUM(CASE WHEN severity = "low" AND status = "open" THEN 1 ELSE 0 END) as low_count,
                SUM(CASE WHEN is_game_default = 1 THEN 1 ELSE 0 END) as game_defaults_count
             FROM protection_findings
             WHERE tenant_id = ? AND server_id = ?',
            [$tenantId, $serverId]
        );

        $pathsCount = (int) Db::one(
            'SELECT COUNT(*) as c FROM protected_paths WHERE tenant_id = ? AND server_id = ?',
            [$tenantId, $serverId]
        )['c'];

        return [
            'total' => (int) ($counts['total'] ?? 0),
            'open' => (int) ($counts['open_count'] ?? 0),
            'accepted' => (int) ($counts['accepted_count'] ?? 0),
            'resolved' => (int) ($counts['resolved_count'] ?? 0),
            'critical' => (int) ($counts['critical_count'] ?? 0),
            'high' => (int) ($counts['high_count'] ?? 0),
            'medium' => (int) ($counts['medium_count'] ?? 0),
            'low' => (int) ($counts['low_count'] ?? 0),
            'game_defaults' => (int) ($counts['game_defaults_count'] ?? 0),
            'protected_paths_count' => $pathsCount,
        ];
    }

    /* ================================================================== 7. K2 Dosya Bütünlüğü İzleme */

    public static function createBaseline(
        string $tenantId,
        int $serverId,
        string $path,
        string $sha256,
        int $size,
        string $fileType,
        ?string $permissions,
        string $creator,
        bool $requireApproval = true
    ): array {
        $path = self::normalizePath($path);
        $boundary = self::validatePathBoundary($tenantId, $serverId, $path);
        if (!$boundary['ok']) {
            throw ApiError::validation('path', $boundary['error']);
        }

        $now = time();
        $status = $requireApproval ? 'pending_approval' : 'approved';
        $approvedBy = $requireApproval ? null : $creator;
        $approvedAt = $requireApproval ? null : $now;

        $id = (int) Db::insert('file_integrity_baselines', [
            'tenant_id' => $tenantId,
            'server_id' => $serverId,
            'path' => $path,
            'sha256' => strtolower(trim($sha256)),
            'size' => $size,
            'file_type' => mb_substr($fileType, 0, 64),
            'permissions' => $permissions ? mb_substr($permissions, 0, 10) : null,
            'status' => $status,
            'approved_by' => $approvedBy,
            'approved_at' => $approvedAt,
            'created_by' => $creator,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        Audit::log('integrity.baseline_create', ['display_name' => $creator], $path, [
            'sha256' => $sha256,
            'status' => $status,
        ]);

        return [
            'id' => $id,
            'tenant_id' => $tenantId,
            'server_id' => $serverId,
            'path' => $path,
            'sha256' => $sha256,
            'size' => $size,
            'status' => $status,
            'created_at' => $now,
        ];
    }

    public static function approveBaseline(string $tenantId, int $serverId, int $baselineId, string $approver): array
    {
        $b = Db::one(
            'SELECT * FROM file_integrity_baselines WHERE id = ? AND tenant_id = ? AND server_id = ?',
            [$baselineId, $tenantId, $serverId]
        );
        if (!$b) {
            throw ApiError::notFound('Baseline kaydı bulunamadı.');
        }

        $now = time();
        // Supersede any previously approved baseline for this path
        Db::exec(
            'UPDATE file_integrity_baselines SET status = "superseded", updated_at = ? WHERE tenant_id = ? AND server_id = ? AND path = ? AND status = "approved"',
            [$now, $tenantId, $serverId, $b['path']]
        );

        Db::exec(
            'UPDATE file_integrity_baselines SET status = "approved", approved_by = ?, approved_at = ?, updated_at = ? WHERE id = ?',
            [$approver, $now, $now, $baselineId]
        );

        Audit::log('integrity.baseline_approve', ['display_name' => $approver], $b['path'], [
            'baseline_id' => $baselineId,
            'sha256' => $b['sha256'],
        ]);

        return ['ok' => true, 'id' => $baselineId, 'status' => 'approved'];
    }

    public static function listBaselines(string $tenantId, int $serverId): array
    {
        if (!Db::configured()) {
            return [];
        }
        return Db::all(
            'SELECT * FROM file_integrity_baselines WHERE tenant_id = ? AND server_id = ? ORDER BY path ASC, id DESC',
            [$tenantId, $serverId]
        );
    }

    public static function getApprovedBaseline(string $tenantId, int $serverId, string $path): ?array
    {
        $path = self::normalizePath($path);
        return Db::one(
            'SELECT * FROM file_integrity_baselines WHERE tenant_id = ? AND server_id = ? AND path = ? AND status = "approved" ORDER BY id DESC LIMIT 1',
            [$tenantId, $serverId, $path]
        );
    }

    public static function addException(
        string $tenantId,
        int $serverId,
        string $path,
        string $reason,
        string $creator,
        bool $isGameDynamic = true
    ): array {
        $path = self::normalizePath($path);
        $reason = trim($reason);
        if ($reason === '') {
            throw ApiError::validation('reason', 'İstisna için geçerli bir gerekçe girilmelidir.');
        }

        $now = time();
        $id = (int) Db::insert('file_integrity_exceptions', [
            'tenant_id' => $tenantId,
            'server_id' => $serverId,
            'path' => $path,
            'reason' => $reason,
            'is_game_dynamic' => $isGameDynamic ? 1 : 0,
            'created_by' => $creator,
            'created_at' => $now,
        ]);

        Audit::log('integrity.exception_add', ['display_name' => $creator], $path, [
            'reason' => $reason,
            'is_game_dynamic' => $isGameDynamic,
        ]);

        return ['id' => $id, 'path' => $path, 'reason' => $reason];
    }

    public static function removeException(string $tenantId, int $serverId, int $id): bool
    {
        return Db::exec(
            'DELETE FROM file_integrity_exceptions WHERE id = ? AND tenant_id = ? AND server_id = ?',
            [$id, $tenantId, $serverId]
        ) > 0;
    }

    public static function listExceptions(string $tenantId, int $serverId): array
    {
        if (!Db::configured()) {
            return [];
        }
        return Db::all(
            'SELECT * FROM file_integrity_exceptions WHERE tenant_id = ? AND server_id = ? ORDER BY path ASC',
            [$tenantId, $serverId]
        );
    }

    public static function isPathExcepted(string $tenantId, int $serverId, string $path): bool
    {
        $path = self::normalizePath($path);
        $r = Db::one(
            'SELECT id FROM file_integrity_exceptions WHERE tenant_id = ? AND server_id = ? AND path = ?',
            [$tenantId, $serverId, $path]
        );
        return $r !== null;
    }

    public static function determineChangeOrigin(string $path, int $approxChangeTime): array
    {
        $path = self::normalizePath($path);
        $timeWindowStart = $approxChangeTime - 300;
        $timeWindowEnd = $approxChangeTime + 300;

        $matchingAudit = Db::one(
            'SELECT * FROM audit_log
             WHERE (target = ? OR target LIKE ?)
               AND action IN ("build.deploy", "files.write", "files.upload", "files.delete", "files.chmod", "updater.apply")
               AND created_at BETWEEN ? AND ?
             ORDER BY id DESC LIMIT 1',
            [$path, "%$path%", $timeWindowStart, $timeWindowEnd]
        );

        if ($matchingAudit) {
            return [
                'origin' => 'panel_operation',
                'operation' => $matchingAudit['action'],
                'actor' => $matchingAudit['username'] ?? 'panel_user',
                'operation_id' => (string) $matchingAudit['id'],
                'time' => (int) $matchingAudit['created_at'],
            ];
        }

        // Do not guess: if not traceable in panel audit, mark as unknown_origin or external_change
        return [
            'origin' => 'unknown_origin',
            'operation' => null,
            'actor' => null,
            'operation_id' => null,
            'time' => null,
        ];
    }

    public static function verifyIntegrity(
        object $ssh,
        string $tenantId,
        int $serverId,
        string $path,
        array $actor
    ): array {
        $path = self::normalizePath($path);
        $now = time();

        $baseline = self::getApprovedBaseline($tenantId, $serverId, $path);
        $isExcepted = self::isPathExcepted($tenantId, $serverId, $path);

        // Fetch live hash via read-only allowlist command
        $hashRes = self::executeReadOnly($ssh, $tenantId, $serverId, 'file_hash', ['path' => $path], $actor);
        $liveHash = trim(explode(' ', trim($hashRes['output']))[0] ?? '');

        // Fetch live stat
        $statRes = self::executeReadOnly($ssh, $tenantId, $serverId, 'file_stat', ['path' => $path], $actor);
        $statParts = preg_split('/\s+/', trim($statRes['output'])) ?: [];
        $liveSize = isset($statParts[3]) && is_numeric($statParts[3]) ? (int) $statParts[3] : 0;

        $status = 'match';
        $changeOrigin = 'none';
        $finding = null;

        if (!$baseline) {
            $status = 'baseline_missing';
        } elseif ($liveHash === '' || str_starts_with($liveHash, 'Hata:')) {
            $status = 'missing';
            $originInfo = self::determineChangeOrigin($path, $now);
            $changeOrigin = $originInfo['origin'];

            if (!$isExcepted) {
                $finding = self::recordFinding($tenantId, $serverId, [
                    'category' => 'integrity',
                    'severity' => 'high',
                    'target_path' => $path,
                    'check_name' => 'file_integrity_missing',
                    'title' => 'Korunan Dosya Bulunamadı (Bütünlük İhlali)',
                    'message' => "Onaylı baseline kaydı bulunan '$path' dosyası sunucuda bulunamadı.",
                    'evidence' => "Beklenen sha256: {$baseline['sha256']}, Kaynak analizi: {$changeOrigin}",
                    'confidence' => 'high',
                    'is_game_default' => false,
                ]);
            }
        } elseif ($liveHash !== $baseline['sha256']) {
            $status = 'changed';
            $originInfo = self::determineChangeOrigin($path, $now);
            $changeOrigin = $originInfo['origin'];

            if (!$isExcepted) {
                // Record finding ONLY: do NOT restore, delete, or touch file permissions
                $finding = self::recordFinding($tenantId, $serverId, [
                    'category' => 'integrity',
                    'severity' => 'high',
                    'target_path' => $path,
                    'check_name' => 'file_integrity_mismatch',
                    'title' => 'Dosya Bütünlüğü Bozuldu / Değişiklik Tespit Edildi',
                    'message' => "Korunan '$path' dosyasının hash değeri onaylı baseline ile eşleşmiyor. Kaynak: $changeOrigin",
                    'evidence' => "Mevcut sha256: {$liveHash}, Beklenen sha256: {$baseline['sha256']}, Boyut: {$liveSize} B, Değişiklik kaynağı: {$changeOrigin}",
                    'confidence' => 'high',
                    'is_game_default' => false,
                ]);
            }
        }

        // Record scan result
        Db::insert('file_integrity_scans', [
            'tenant_id' => $tenantId,
            'server_id' => $serverId,
            'path' => $path,
            'scan_sha256' => $liveHash,
            'scan_size' => $liveSize,
            'baseline_sha256' => $baseline['sha256'] ?? null,
            'status' => $status,
            'change_origin' => $changeOrigin,
            'operation_id' => $originInfo['operation_id'] ?? null,
            'details' => json_encode([
                'is_excepted' => $isExcepted,
                'actor' => $actor['display_name'] ?? 'system',
            ], JSON_UNESCAPED_UNICODE),
            'scanned_at' => $now,
        ]);

        return [
            'path' => $path,
            'status' => $status,
            'change_origin' => $changeOrigin,
            'live_sha256' => $liveHash,
            'baseline_sha256' => $baseline['sha256'] ?? null,
            'is_excepted' => $isExcepted,
            'finding' => $finding,
        ];
    }

    /* ================================================================== 8. K3 İzin, Sahiplik, Port ve Gizli Bilgi Denetimleri */

    /**
     * 8.1 İzin ve Sahiplik Denetimi
     * Metin2 sunucu işleyişi için zorunlu olan 777 izinlerini 'oyun varsayılanı' (is_game_default)
     * olarak işaretler. İzinleri ASLA otomatik olarak değiştirmez veya düşürmez.
     */
    public static function auditPermissions(object $ssh, string $tenantId, int $serverId, array $actor): array
    {
        $paths = self::listPaths($tenantId, $serverId);
        $findings = [];
        $auditedCount = 0;

        foreach ($paths as $p) {
            $path = (string) $p['path'];
            $auditedCount++;

            try {
                $statRes = self::executeReadOnly($ssh, $tenantId, $serverId, 'file_stat', ['path' => $path], $actor);
                $rawStat = trim($statRes['output'] ?? '');
                if ($rawStat === '' || str_starts_with($rawStat, 'Hata:')) {
                    continue;
                }

                $parts = preg_split('/\s+/', $rawStat) ?: [];
                $perms = $parts[0] ?? '';
                $owner = $parts[1] ?? 'unknown';
                $group = $parts[2] ?? 'unknown';

                // Check for 777 or world-writable (rwxrwxrwx or rw-rw-rw-)
                $isWorldWritable = str_ends_with($perms, 'rwx') || str_ends_with($perms, 'rw-') || str_contains($perms, '777');
                $isMetin2GamePath = str_contains($path, '/game') || str_contains($path, '/cores') || str_contains($path, '/share') || str_contains($path, '/srv1');

                if ($isWorldWritable) {
                    $finding = self::recordFinding($tenantId, $serverId, [
                        'category' => 'permissions',
                        'severity' => $isMetin2GamePath ? 'low' : 'medium',
                        'target_path' => $path,
                        'check_name' => 'extended_permissions_777',
                        'title' => $isMetin2GamePath
                            ? 'Metin2 Geniş İzin Yapılandırması (chmod 777 — Oyun Varsayılanı)'
                            : 'Genişletilmiş Dosya İzni (World Writable)',
                        'message' => $isMetin2GamePath
                            ? "Metin2 sunucusunun çalıştırma betikleri ve kanallar arası veri paylaşımı gereği '$path' üzerinde chmod 777 izinleri mevcuttur. Panel bu izinleri otomatik olarak DEĞİŞTİRMEZ. İsteğe bağlı kısıtlı model 'deploy_safe_perms' ayarı ile etkinleştirilebilir."
                            : "'$path' dosyası herkes tarafından yazılabilir izinlere ($perms) sahip.",
                        'evidence' => "İzinler: $perms, Sahip: $owner:$group, Yol: $path",
                        'confidence' => 'high',
                        'is_game_default' => $isMetin2GamePath,
                    ]);
                    $findings[] = $finding;
                }
            } catch (\Throwable $e) {
                error_log("Permission audit failed for $path: " . $e->getMessage());
            }
        }

        return [
            'audited_count' => $auditedCount,
            'findings_count' => count($findings),
            'findings' => $findings,
        ];
    }

    /**
     * 8.2 Dinlenen Portlar ve Metin2 Servis Eşleme
     * sockstat / netstat salt-okunur çıktısını ayrıştırır ve bilinen servislerle eşler.
     */
    public static function auditListeningPorts(object $ssh, string $tenantId, int $serverId, array $actor): array
    {
        $portsRes = self::executeReadOnly($ssh, $tenantId, $serverId, 'check_ports', [], $actor);
        $output = trim($portsRes['output'] ?? '');

        // Bilinen standart port eşlemeleri
        $knownPorts = [
            22 => 'SSH Yönetim',
            80 => 'Web HTTP',
            443 => 'Web HTTPS',
            3306 => 'MySQL / MariaDB Veritabanı',
            11002 => 'Metin2 Auth (Giriş) Servisi',
            13000 => 'Metin2 db_cache / DB Servisi',
            13001 => 'Metin2 Channel 1 Core 1',
            13002 => 'Metin2 Channel 1 Core 2',
            13003 => 'Metin2 Channel 1 Core 3',
            13004 => 'Metin2 Channel 1 Core 4',
            13061 => 'Metin2 Channel 1 Game99 / OX',
            13099 => 'Metin2 Game99 Özel Haritalar',
        ];

        $detectedPorts = [];
        $suspiciousPorts = [];

        $lines = explode("\n", $output);
        foreach ($lines as $line) {
            $line = trim($line);
            // Match TCP/UDP listening port in sockstat or netstat (e.g. *:13000, 127.0.0.1:3306, 0.0.0.0:11002, :::80)
            if (preg_match('/(?:\*|(?:\d{1,3}\.){3}\d{1,3}|\[?::\]?)[:.](\d{1,5})\s+/i', $line . ' ', $matches)) {
                $portNum = (int) $matches[1];
                if ($portNum > 0 && $portNum <= 65535 && !in_array($portNum, $detectedPorts, true)) {
                    $detectedPorts[] = $portNum;

                    // Evaluate if port is known
                    $serviceName = $knownPorts[$portNum] ?? null;
                    if (!$serviceName && ($portNum >= 13000 && $portNum <= 13999)) {
                        $serviceName = "Metin2 Oyun Kanal Portu (CH Aralığı: $portNum)";
                    }

                    if (!$serviceName) {
                        $suspiciousPorts[] = [
                            'port' => $portNum,
                            'line' => mb_substr($line, 0, 120),
                        ];
                    }
                }
            }
        }

        $findings = [];
        foreach ($suspiciousPorts as $sp) {
            $f = self::recordFinding($tenantId, $serverId, [
                'category' => 'network',
                'severity' => 'medium',
                'target_path' => '/network/port:' . $sp['port'],
                'check_name' => 'unexpected_listening_port',
                'title' => 'Bilinmeyen veya Beklenmeyen Dinlenen Port: ' . $sp['port'],
                'message' => "Sunucuda Metin2 veya standart sistem portları haricinde açık bir dinleme soketi ({$sp['port']}) tespit edildi.",
                'evidence' => "Soket çıktısı: " . $sp['line'],
                'confidence' => 'medium',
                'is_game_default' => false,
            ]);
            $findings[] = $f;
        }

        return [
            'total_detected' => count($detectedPorts),
            'detected_ports' => $detectedPorts,
            'unexpected_count' => count($suspiciousPorts),
            'findings' => $findings,
        ];
    }

    /**
     * 8.3 Hassas Dosya ve Gizli Bilgi Sızıntı Denetimi
     * Web erişilebilir dizinde .env, app.key, config.local.php, .sqlite, .git gibi
     * hassas dosya ve yapılandırmaların açıkta olup olmadığını salt-okunur kontrol eder.
     */
    public static function auditWebSecrets(object $ssh, string $tenantId, int $serverId, string $webRoot, array $actor): array
    {
        $webRoot = self::normalizePath($webRoot);
        $sensitiveTargets = [
            '.env' => 'Ortam değişkenleri ve veritabanı şifreleri',
            'storage/app.key' => 'Uygulama şifreleme anahtarı',
            'app/config.local.php' => 'Yerel panel yapılandırması',
            '.git/HEAD' => 'Git kaynak kod deposu geçmişi',
            'database.sqlite' => 'Yerel SQLite veritabanı',
            'storage/logs/app.log' => 'Sistem ve erişim logları',
        ];

        $findings = [];
        $checkedFiles = 0;

        foreach ($sensitiveTargets as $relFile => $desc) {
            $fullPath = rtrim($webRoot, '/') . '/' . $relFile;
            $checkedFiles++;

            try {
                $statRes = self::executeReadOnly($ssh, $tenantId, $serverId, 'file_stat', ['path' => $fullPath], $actor);
                $raw = trim($statRes['output'] ?? '');
                if ($raw !== '' && !str_starts_with($raw, 'Hata:') && !str_contains($raw, 'No such file')) {
                    // File exists in web root!
                    // Read sample snippet safely
                    $sample = '';
                    try {
                        $headRes = self::executeReadOnly($ssh, $tenantId, $serverId, 'file_head', ['lines' => '3', 'path' => $fullPath], $actor);
                        $sample = self::maskSensitiveEvidence(trim($headRes['output'] ?? ''));
                    } catch (\Throwable) {
                        $sample = '[İçerik okunamadı]';
                    }

                    $f = self::recordFinding($tenantId, $serverId, [
                        'category' => 'secrets',
                        'severity' => 'critical',
                        'target_path' => $fullPath,
                        'check_name' => 'web_exposed_secret',
                        'title' => 'Web Kök Dizininde Açıkta Duran Hassas Dosya: ' . basename($fullPath),
                        'message' => "Web kök dizininde doğrudan erişilebilir olabilecek '$fullPath' ($desc) dosyası tespit edildi.",
                        'evidence' => "Yol: $fullPath, İnceleme örneği (Maskelenmiş): \n" . $sample,
                        'confidence' => 'high',
                        'is_game_default' => false,
                    ]);
                    $findings[] = $f;
                }
            } catch (\Throwable $e) {
                error_log("Secrets audit error on $fullPath: " . $e->getMessage());
            }
        }

        return [
            'checked_count' => $checkedFiles,
            'exposed_count' => count($findings),
            'findings' => $findings,
        ];
    }

    /* ================================================================== 9. K4 Şüpheli İz Taraması */

    /**
     * Yetkisiz cron job'ları, SSH yetkili anahtarları, şüpheli süreçler ve web kabukları için
     * kaynak tüketimi sınırlandırılmış (CPU/RAM bounded) salt-okunur tarama yapar.
     * Bulunan izleri ASLA otomatik olarak silmez veya sonlandırmaz.
     */
    public static function scanSuspiciousTraces(
        object $ssh,
        string $tenantId,
        int $serverId,
        array $options,
        array $actor
    ): array {
        $findings = [];
        $scannedModules = [];

        // 1. Cron Job Taraması
        if ($options['scan_cron'] ?? true) {
            $scannedModules[] = 'cron';
            try {
                $cronRes = self::executeReadOnly($ssh, $tenantId, $serverId, 'scan_cron', [], $actor);
                $cronLines = explode("\n", trim($cronRes['output'] ?? ''));

                $suspiciousPatterns = [
                    'curl.*\|\s*(?:sh|bash)',
                    'wget.*\|\s*(?:sh|bash)',
                    '/dev/tcp/',
                    '\bnc\s+-(?:e|c)\b',
                    'base64\s+-d.*\|\s*(?:sh|bash)',
                    'python.*import\s+(?:socket|pty)',
                    '/tmp/[a-zA-Z0-9._-]+',
                    '/dev/shm/[a-zA-Z0-9._-]+',
                ];

                foreach ($cronLines as $line) {
                    $line = trim($line);
                    if ($line === '' || str_starts_with($line, '#')) continue;

                    foreach ($suspiciousPatterns as $pat) {
                        if (preg_match('#' . $pat . '#i', $line)) {
                            $findings[] = self::recordFinding($tenantId, $serverId, [
                                'category' => 'config',
                                'severity' => 'high',
                                'target_path' => '/etc/crontab',
                                'check_name' => 'suspicious_cron_job',
                                'title' => 'Zamanlanmış Görevlerde Şüpheli Komut (Crontab)',
                                'message' => "Zamanlanmış görevler arasında şüpheli dış bağlantı veya geçici dizin komutu tespit edildi.",
                                'evidence' => "Cron girdisi: " . mb_substr(self::maskSensitiveEvidence($line), 0, 200),
                                'confidence' => 'high',
                                'is_game_default' => false,
                            ]);
                            break;
                        }
                    }
                }
            } catch (\Throwable $e) {
                error_log("Cron scan error: " . $e->getMessage());
            }
        }

        // 2. SSH Yetkili Anahtarlar Taraması
        if ($options['scan_ssh_keys'] ?? true) {
            $scannedModules[] = 'ssh_keys';
            $keyPaths = ['/root/.ssh/authorized_keys', '/etc/ssh/authorized_keys'];
            foreach ($keyPaths as $kp) {
                try {
                    $keyRes = self::executeReadOnly($ssh, $tenantId, $serverId, 'scan_ssh_keys', ['path' => $kp], $actor);
                    $keyLines = explode("\n", trim($keyRes['output'] ?? ''));
                    foreach ($keyLines as $kline) {
                        $kline = trim($kline);
                        if ($kline === '' || str_starts_with($kline, '#')) continue;

                        // Check for suspicious key comment names or unknown origins
                        if (preg_match('/(?:backdoor|tunnel|temp|hack|botnet|anon)/i', $kline)) {
                            $findings[] = self::recordFinding($tenantId, $serverId, [
                                'category' => 'secrets',
                                'severity' => 'critical',
                                'target_path' => $kp,
                                'check_name' => 'suspicious_ssh_authorized_key',
                                'title' => 'SSH Yetkili Anahtarlarında Şüpheli Giriş Kaydı',
                                'message' => "'$kp' dosyasında şüpheli açıklama içeren yetkili SSH anahtarı bulundu.",
                                'evidence' => "Anahtar satırı (Maskeli): " . mb_substr(self::maskSensitiveEvidence($kline), 0, 150),
                                'confidence' => 'high',
                                'is_game_default' => false,
                            ]);
                        }
                    }
                } catch (\Throwable) {}
            }
        }

        // 3. Çalışan Süreçler Taraması (Process Scan)
        if ($options['scan_processes'] ?? true) {
            $scannedModules[] = 'processes';
            try {
                $psRes = self::executeReadOnly($ssh, $tenantId, $serverId, 'scan_processes', [], $actor);
                $psLines = explode("\n", trim($psRes['output'] ?? ''));

                $badProcessRegex = '/(?:xmrig|minerd|masscan|kdevtmpfsi|kinsing|pnscan|\/tmp\/|\/dev\/shm\/|\/var\/tmp\/)/i';
                foreach ($psLines as $pline) {
                    $pline = trim($pline);
                    if ($pline === '' || str_starts_with($pline, 'PID') || str_starts_with($pline, 'USER')) continue;

                    if (preg_match($badProcessRegex, $pline)) {
                        $findings[] = self::recordFinding($tenantId, $serverId, [
                            'category' => 'integrity',
                            'severity' => 'critical',
                            'target_path' => '/proc/suspicious_process',
                            'check_name' => 'suspicious_running_process',
                            'title' => 'Geçici Dizinden veya Zararlı Kalıptan Çalışan Süreç',
                            'message' => "Sunucuda geçici dizinden veya bilinen şüpheli süreç isimlerinden çalışan bir işlem tespit edildi.",
                            'evidence' => "Süreç bilgisi: " . mb_substr(self::maskSensitiveEvidence($pline), 0, 180),
                            'confidence' => 'high',
                            'is_game_default' => false,
                        ]);
                    }
                }
            } catch (\Throwable $e) {
                error_log("Process scan error: " . $e->getMessage());
            }
        }

        // 4. Web Kabukları (Web Shell) Taraması
        $webPath = $options['web_path'] ?? null;
        if ($webPath && ($options['scan_webshell'] ?? true)) {
            $scannedModules[] = 'webshell';
            try {
                $shellRes = self::executeReadOnly($ssh, $tenantId, $serverId, 'scan_webshell', ['path' => $webPath], $actor);
                $shellLines = explode("\n", trim($shellRes['output'] ?? ''));
                foreach ($shellLines as $sline) {
                    $sline = trim($sline);
                    if ($sline === '' || str_starts_with($sline, 'Hata:')) continue;

                    // Match grep output: filename:line:code
                    $parts = explode(':', $sline, 3);
                    $file = $parts[0] ?? $webPath;
                    $snippet = $parts[2] ?? $sline;

                    $findings[] = self::recordFinding($tenantId, $serverId, [
                        'category' => 'integrity',
                        'severity' => 'critical',
                        'target_path' => $file,
                        'check_name' => 'suspicious_webshell_pattern',
                        'title' => 'Olası Web Kabuğu (Web Shell) / Şüpheli Kod Kalıbı',
                        'message' => "'$file' dosyasında potansiyel web kabuğu kodu veya tehlikeli dinamik fonksiyon kullanımı tespit edildi.",
                        'evidence' => "Kod örneği: " . mb_substr(self::maskSensitiveEvidence($snippet), 0, 150),
                        'confidence' => 'medium',
                        'is_game_default' => false,
                    ]);
                }
            } catch (\Throwable $e) {
                error_log("Webshell scan error: " . $e->getMessage());
            }
        }

        return [
            'modules_scanned' => $scannedModules,
            'total_findings' => count($findings),
            'findings' => $findings,
        ];
    }

    /* ================================================================== 10. K5 Dosya Sürüm Geçmişi ve Kontrollü Geri Alma */

    public static function isVersionablePath(string $path): bool
    {
        // Disallow path traversal / null before normalization
        if (str_contains($path, '..') || str_contains($path, "\0")) {
            return false;
        }

        $path = self::normalizePath($path);
        $base = basename($path);

        // Strictly forbidden sensitive files
        $forbiddenNames = ['.env', 'app.key', 'config.local.php', 'database.sqlite'];
        if (in_array(strtolower($base), $forbiddenNames, true)) {
            return false;
        }

        $forbiddenPatterns = [
            '#\.(?:sqlite|db|key|pem|log)$#i',
            '#/(?:logs|sessions|\.git)/#i',
            '#/sess_[a-zA-Z0-9]+#i',
            '#/id_(?:rsa|ed25519|dsa|ecdsa)#i',
        ];
        foreach ($forbiddenPatterns as $pat) {
            if (preg_match($pat, $path)) {
                return false;
            }
        }

        return true;
    }

    public static function createFileVersion(
        object $ssh,
        string $tenantId,
        int $serverId,
        string $path,
        string $creator,
        string $description = ''
    ): array {
        $path = self::normalizePath($path);
        if (!self::isVersionablePath($path)) {
            throw ApiError::validation('path', "Bu dosya güvenlik gereği sürüm geçmişine dahil edilemez (.env, app.key, veritabanı, log ve oturum dosyaları kısıtlıdır): $path");
        }

        if (!self::isPathProtected($tenantId, $serverId, $path)) {
            throw ApiError::validation('path', "Sürüm geçmişi yalnızca kayıtlı korunan yollar için oluşturulabilir: $path");
        }

        // Read file content
        $content = '';
        if (isset($ssh->c) && $ssh->c instanceof \phpseclib3\Net\SFTP) {
            $content = (string) $ssh->c->get($path);
        } else {
            // Read via read-only allowlist command
            $readRes = self::executeReadOnly($ssh, $tenantId, $serverId, 'file_head', ['lines' => '999', 'path' => $path], ['role' => 'admin', 'id' => 1]);
            $content = (string) ($readRes['output'] ?? '');
        }

        if ($content === '') {
            throw ApiError::validation('path', 'Dosya içeriği okunamadı veya dosya boş.');
        }

        $sha256 = hash('sha256', $content);
        $size = strlen($content);
        $enc = Crypto::encrypt($content);

        // Next version number
        $latest = (int) Db::value(
            'SELECT MAX(version_num) FROM file_versions WHERE tenant_id = ? AND server_id = ? AND path = ?',
            [$tenantId, $serverId, $path]
        );
        $versionNum = $latest + 1;
        $now = time();

        $id = (int) Db::insert('file_versions', [
            'tenant_id' => $tenantId,
            'server_id' => $serverId,
            'path' => $path,
            'version_num' => $versionNum,
            'sha256' => $sha256,
            'size' => $size,
            'content_enc' => $enc,
            'description' => mb_substr($description, 0, 255),
            'created_by' => $creator,
            'created_at' => $now,
        ]);

        Audit::log('integrity.version_create', ['display_name' => $creator], $path, [
            'version_num' => $versionNum,
            'sha256' => $sha256,
            'size' => $size,
        ]);

        return [
            'id' => $id,
            'path' => $path,
            'version_num' => $versionNum,
            'sha256' => $sha256,
            'size' => $size,
            'created_at' => $now,
        ];
    }

    public static function listFileVersions(string $tenantId, int $serverId, string $path): array
    {
        $path = self::normalizePath($path);
        if (!Db::configured()) {
            return [];
        }

        return Db::all(
            'SELECT id, tenant_id, server_id, path, version_num, sha256, size, description, created_by, created_at
             FROM file_versions
             WHERE tenant_id = ? AND server_id = ? AND path = ?
             ORDER BY version_num DESC',
            [$tenantId, $serverId, $path]
        );
    }

    public static function previewRollback(
        object $ssh,
        string $tenantId,
        int $serverId,
        int $versionId,
        array $actor
    ): array {
        $enabled = (bool) Settings::get('rollback_enabled', false);
        $v = Db::one(
            'SELECT * FROM file_versions WHERE id = ? AND tenant_id = ? AND server_id = ?',
            [$versionId, $tenantId, $serverId]
        );
        if (!$v) {
            throw ApiError::notFound('Sürüm kaydı bulunamadı.');
        }

        $decrypted = Crypto::decrypt($v['content_enc']) ?? '';
        $path = (string) $v['path'];

        // Read live file
        $liveContent = '';
        if (isset($ssh->c) && $ssh->c instanceof \phpseclib3\Net\SFTP) {
            $liveContent = (string) $ssh->c->get($path);
        } else {
            $liveContent = '';
        }
        $liveSha256 = hash('sha256', $liveContent);

        return [
            'rollback_enabled' => $enabled,
            'version_id' => $versionId,
            'path' => $path,
            'target_version' => (int) $v['version_num'],
            'target_sha256' => $v['sha256'],
            'live_sha256' => $liveSha256,
            'identical' => $liveSha256 === $v['sha256'],
            'target_size' => (int) $v['size'],
            'live_size' => strlen($liveContent),
            'dry_run' => true,
        ];
    }

    public static function executeRollback(
        object $ssh,
        string $tenantId,
        int $serverId,
        int $versionId,
        array $actor
    ): array {
        if (!Settings::get('rollback_enabled', false)) {
            throw ApiError::validation('rollback', 'Kontrollü geri alma özelliği sistem ayarlarında devre dışı bırakılmıştır. Etkinleştirmek için Ayarlar bölümünü kullanın.');
        }

        $v = Db::one(
            'SELECT * FROM file_versions WHERE id = ? AND tenant_id = ? AND server_id = ?',
            [$versionId, $tenantId, $serverId]
        );
        if (!$v) {
            throw ApiError::notFound('Sürüm kaydı bulunamadı.');
        }

        $path = (string) $v['path'];
        if (!self::isVersionablePath($path)) {
            throw ApiError::validation('path', "Bu dosya geri alma işlemine izin verilmeyen korumalı bir dosyadır: $path");
        }

        $decrypted = Crypto::decrypt($v['content_enc']) ?? '';
        if (hash('sha256', $decrypted) !== $v['sha256']) {
            throw new ApiError('Geri alma hatası: Şifresi çözülen sürümün SHA-256 hash doğrulaması başarısız oldu.', 500, 'integrity_corrupt');
        }

        // Automatic safety backup before rollback
        $now = time();
        $backupPath = $path . '.m2p-pre-rollback-' . $now;
        if (isset($ssh->c) && ($ssh->c instanceof \phpseclib3\Net\SFTP || method_exists($ssh->c, 'get'))) {
            $live = (string) $ssh->c->get($path);
            if ($live !== '') {
                $ssh->putAtomic($backupPath, $live);
            }
        }

        // Atomic write preserving existing permissions (including 777) and symlinks
        $written = false;
        if (method_exists($ssh, 'putAtomic')) {
            $written = $ssh->putAtomic($path, $decrypted);
        }

        if (!$written) {
            throw new ApiError("Geri alma işlemi başarısız: '$path' atomik olarak yazılamadı.", 500, 'rollback_write_failed');
        }

        Audit::log('integrity.rollback_execute', $actor, $path, [
            'restored_version' => (int) $v['version_num'],
            'sha256' => $v['sha256'],
            'backup_path' => $backupPath,
        ]);

        return [
            'ok' => true,
            'path' => $path,
            'restored_version' => (int) $v['version_num'],
            'sha256' => $v['sha256'],
            'backup_path' => $backupPath,
        ];
    }

    /* ================================================================== 11. K6 Şifreli Dış Yedek ve Kurtarma Tatbikatı */

    public static function generateRecoveryKeyPair(): array
    {
        $kp = sodium_crypto_box_keypair();
        $pk = sodium_crypto_box_publickey($kp);
        $sk = sodium_crypto_box_secretkey($kp);
        $pkB64 = base64_encode($pk);
        $skB64 = base64_encode($sk);

        Settings::set('backup_recovery_public_key', $pkB64);

        return [
            'public_key' => $pkB64,
            'private_key' => $skB64,
        ];
    }

    public static function exportEncryptedBackup(
        string $tenantId,
        int $serverId,
        ?string $passphrase,
        array $actor
    ): array {
        if (!Db::configured()) {
            throw new ApiError('Veritabanı bağlantısı yapılandırılmamış.', 500);
        }

        // Export data sets (strictly excluding sensitive panel secrets: app.key, config.local.php, .env)
        $data = [
            'protected_paths' => Db::all('SELECT * FROM protected_paths WHERE tenant_id = ? AND server_id = ?', [$tenantId, $serverId]),
            'baselines' => Db::all('SELECT * FROM file_integrity_baselines WHERE tenant_id = ? AND server_id = ?', [$tenantId, $serverId]),
            'exceptions' => Db::all('SELECT * FROM file_integrity_exceptions WHERE tenant_id = ? AND server_id = ?', [$tenantId, $serverId]),
            'findings' => Db::all('SELECT * FROM protection_findings WHERE tenant_id = ? AND server_id = ?', [$tenantId, $serverId]),
            'file_versions' => Db::all('SELECT id, tenant_id, server_id, path, version_num, sha256, size, content_enc, description, created_by, created_at FROM file_versions WHERE tenant_id = ? AND server_id = ?', [$tenantId, $serverId]),
            'settings' => [
                'deploy_safe_perms' => Settings::get('deploy_safe_perms', false),
                'rollback_enabled' => Settings::get('rollback_enabled', false),
            ],
        ];

        $jsonPayload = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $payloadChecksum = hash('sha256', $jsonPayload);

        $now = time();
        $manifest = [
            'schema_version' => '1.0',
            'exported_at' => $now,
            'exported_by' => $actor['display_name'] ?? 'system',
            'tenant_id' => $tenantId,
            'server_id' => $serverId,
            'payload_checksum' => $payloadChecksum,
            'counts' => [
                'protected_paths' => count($data['protected_paths']),
                'baselines' => count($data['baselines']),
                'exceptions' => count($data['exceptions']),
                'findings' => count($data['findings']),
                'file_versions' => count($data['file_versions']),
            ],
        ];

        $package = [
            'manifest' => $manifest,
            'payload' => $data,
        ];

        $rawToEncrypt = json_encode($package, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $encContainer = [];

        if (!empty($passphrase)) {
            // Argon2id mode
            if (strlen($passphrase) < 8) {
                throw ApiError::validation('passphrase', 'Dış yedek şifreleme parolası en az 8 karakter olmalıdır.');
            }
            $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
            $streamKey = sodium_crypto_pwhash(
                SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES,
                $passphrase,
                $salt,
                SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,
                SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,
                SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13
            );
            $encContainer['mode'] = 'argon2id_passphrase';
            $encContainer['salt'] = base64_encode($salt);
        } else {
            // X25519 sealed box mode
            $pubKeyB64 = (string) Settings::get('backup_recovery_public_key');
            if ($pubKeyB64 === '') {
                $pair = self::generateRecoveryKeyPair();
                $pubKeyB64 = $pair['public_key'];
            }
            $pubKeyBin = base64_decode($pubKeyB64, true);
            $streamKey = random_bytes(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES);
            $sealedKey = sodium_crypto_box_seal($streamKey, $pubKeyBin);

            $encContainer['mode'] = 'x25519_seal';
            $encContainer['sealed_key'] = base64_encode($sealedKey);
        }

        // Encrypt with libsodium secretstream (chunked & verified)
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($streamKey);
        $encContainer['header'] = base64_encode($header);

        $chunkSize = 65536;
        $chunks = [];
        $len = strlen($rawToEncrypt);
        $offset = 0;
        while ($offset < $len) {
            $isLast = ($offset + $chunkSize >= $len);
            $chunk = substr($rawToEncrypt, $offset, $chunkSize);
            $tag = $isLast ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
            $encChunk = sodium_crypto_secretstream_xchacha20poly1305_push($state, $chunk, '', $tag);
            $chunks[] = base64_encode($encChunk);
            $offset += $chunkSize;
        }
        if (empty($chunks)) {
            $encChunk = sodium_crypto_secretstream_xchacha20poly1305_push($state, '', '', SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
            $chunks[] = base64_encode($encChunk);
        }
        $encContainer['chunks'] = $chunks;

        $encContainerJson = json_encode($encContainer);

        $backupDir = dirname(__DIR__, 2) . '/storage/backups';
        if (!is_dir($backupDir)) {
            @mkdir($backupDir, 0750, true);
        }

        $fileName = 'protection-export-' . $now . '-' . bin2hex(random_bytes(4)) . '.enc';
        $fullPath = $backupDir . '/' . $fileName;
        file_put_contents($fullPath, $encContainerJson);

        Audit::log('protection.backup_export', $actor, $fileName, [
            'manifest' => $manifest,
            'file_size' => strlen($encContainerJson),
            'mode' => $encContainer['mode'],
        ]);

        return [
            'ok' => true,
            'file_name' => $fileName,
            'file_size' => strlen($encContainerJson),
            'manifest' => $manifest,
            'mode' => $encContainer['mode'],
        ];
    }

    public static function simulateRecoveryDrill(
        string $encContainerJson,
        ?string $keyOrPassphrase,
        array $actor
    ): array {
        $container = json_decode($encContainerJson, true);
        if (!is_array($container) || empty($container['header']) || empty($container['chunks'])) {
            // Also support legacy format if testing backward compatibility, or throw drill_decrypt_failed
            if (!empty($container['salt']) && !empty($container['ciphertext'])) {
                $salt = base64_decode((string) $container['salt'], true);
                $iv = base64_decode((string) $container['iv'], true);
                $tag = base64_decode((string) $container['tag'], true);
                $ciphertext = base64_decode((string) $container['ciphertext'], true);
                $key = hash_pbkdf2('sha256', (string) $keyOrPassphrase, $salt, 10000, 32, true);
                $decrypted = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
                if ($decrypted === false) {
                    throw new ApiError('Kurtarma tatbikatı başarısız: Parola hatalı veya şifreli yedek verisi bozulmuş.', 400, 'drill_decrypt_failed');
                }
                $package = json_decode($decrypted, true);
            } else {
                throw ApiError::validation('package', 'Geçersiz veya bozuk şifreli yedek paketi formatı.');
            }
        } else {
            $mode = $container['mode'] ?? 'argon2id_passphrase';
            $header = base64_decode((string) $container['header'], true);
            $streamKey = null;

            if ($mode === 'x25519_seal') {
                $privKeyRaw = is_file((string) $keyOrPassphrase) ? trim((string) file_get_contents($keyOrPassphrase)) : trim((string) $keyOrPassphrase);
                $privKeyBin = base64_decode($privKeyRaw, true);
                if ($privKeyBin === false || strlen($privKeyBin) !== SODIUM_CRYPTO_BOX_SECRETKEYBYTES) {
                    if (strlen($privKeyRaw) === SODIUM_CRYPTO_BOX_SECRETKEYBYTES) {
                        $privKeyBin = $privKeyRaw;
                    } else {
                        throw new ApiError('Kurtarma tatbikatı başarısız: Geçersiz özel anahtar.', 400, 'drill_decrypt_failed');
                    }
                }
                $sealedKey = base64_decode((string) ($container['sealed_key'] ?? ''), true);
                try {
                    $pubKey = sodium_crypto_box_publickey_from_secretkey($privKeyBin);
                    $keypair = sodium_crypto_box_keypair_from_secretkey_and_publickey($privKeyBin, $pubKey);
                    $streamKey = sodium_crypto_box_seal_open($sealedKey, $keypair);
                } catch (\Throwable) {
                    $streamKey = false;
                }
                if ($streamKey === false) {
                    throw new ApiError('Kurtarma tatbikatı başarısız: Parola veya anahtar hatalı.', 400, 'drill_decrypt_failed');
                }
            } elseif ($mode === 'argon2id_passphrase') {
                if (empty($keyOrPassphrase)) {
                    throw new ApiError('Kurtarma tatbikatı başarısız: Parola gereklidir.', 400, 'drill_decrypt_failed');
                }
                $salt = base64_decode((string) ($container['salt'] ?? ''), true);
                if ($salt === false || strlen($salt) !== SODIUM_CRYPTO_PWHASH_SALTBYTES) {
                    throw new ApiError('Kurtarma tatbikatı başarısız: Bozuk tuz verisi.', 400, 'drill_decrypt_failed');
                }
                $streamKey = sodium_crypto_pwhash(
                    SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES,
                    $keyOrPassphrase,
                    $salt,
                    SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,
                    SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,
                    SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13
                );
            } else {
                throw ApiError::validation('package', 'Bilinmeyen şifreleme modu.');
            }

            if (!$header || strlen($header) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES) {
                throw new ApiError('Kurtarma tatbikatı başarısız: Bozuk akış başlığı.', 400, 'drill_decrypt_failed');
            }

            try {
                $pullState = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $streamKey);
            } catch (\Throwable) {
                throw new ApiError('Kurtarma tatbikatı başarısız: Parola veya anahtar hatalı.', 400, 'drill_decrypt_failed');
            }

            $plaintext = '';
            foreach ($container['chunks'] as $chunkB64) {
                $chunkCipher = base64_decode((string) $chunkB64, true);
                if ($chunkCipher === false) {
                    throw new ApiError('Kurtarma tatbikatı başarısız: Bozuk parça verisi.', 400, 'drill_decrypt_failed');
                }
                $res = sodium_crypto_secretstream_xchacha20poly1305_pull($pullState, $chunkCipher);
                if ($res === false) {
                    throw new ApiError('Kurtarma tatbikatı başarısız: Parola hatalı veya şifreli yedek verisi bozulmuş.', 400, 'drill_decrypt_failed');
                }
                [$msg, $tag] = $res;
                $plaintext .= $msg;
            }
            $package = json_decode($plaintext, true);
        }

        if (!is_array($package) || empty($package['manifest']) || !isset($package['payload'])) {
            throw new ApiError('Kurtarma tatbikatı başarısız: Paket manifestosu veya veri yükü doğrulanamadı.', 400, 'drill_invalid_manifest');
        }

        $manifest = $package['manifest'];
        $payload = $package['payload'];

        // Verify checksum
        $recalculated = hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if ($recalculated !== $manifest['payload_checksum']) {
            throw new ApiError('Kurtarma tatbikatı başarısız: Veri yükü SHA-256 sağlama toplamı eşleşmiyor.', 400, 'drill_checksum_mismatch');
        }

        // Isolated in-memory SQLite staging verification: NEVER touches live MySQL or game files
        $stagingPdo = new \PDO('sqlite::memory:');
        $stagingPdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        $stagingPdo->exec('CREATE TABLE staging_paths (id INT, path TEXT, path_type TEXT)');
        $stagingPdo->exec('CREATE TABLE staging_baselines (id INT, path TEXT, sha256 TEXT)');
        $stagingPdo->exec('CREATE TABLE staging_findings (id INT, finding_id TEXT, title TEXT)');

        $verifiedCounts = [
            'paths' => 0,
            'baselines' => 0,
            'findings' => 0,
        ];

        foreach ($payload['protected_paths'] as $p) {
            $stmt = $stagingPdo->prepare('INSERT INTO staging_paths (id, path, path_type) VALUES (?, ?, ?)');
            $stmt->execute([$p['id'] ?? 1, $p['path'] ?? '', $p['path_type'] ?? 'file']);
            $verifiedCounts['paths']++;
        }

        foreach ($payload['baselines'] as $b) {
            $stmt = $stagingPdo->prepare('INSERT INTO staging_baselines (id, path, sha256) VALUES (?, ?, ?)');
            $stmt->execute([$b['id'] ?? 1, $b['path'] ?? '', $b['sha256'] ?? '']);
            $verifiedCounts['baselines']++;
        }

        foreach ($payload['findings'] as $f) {
            $stmt = $stagingPdo->prepare('INSERT INTO staging_findings (id, finding_id, title) VALUES (?, ?, ?)');
            $stmt->execute([$f['id'] ?? 1, $f['finding_id'] ?? '', $f['title'] ?? '']);
            $verifiedCounts['findings']++;
        }

        Audit::log('protection.recovery_drill', $actor, $manifest['tenant_id'], [
            'status' => 'success',
            'manifest' => $manifest,
            'verified_counts' => $verifiedCounts,
            'staging_isolated' => true,
            'live_server_touched' => false,
        ]);

        return [
            'ok' => true,
            'status' => 'success',
            'staging_isolated' => true,
            'live_server_touched' => false,
            'manifest' => $manifest,
            'verified_counts' => $verifiedCounts,
            'message' => 'Kurtarma tatbikatı izole staging ortamında başarıyla tamamlandı. Canlı sunucuya veya veritabanına dokunulmadı.',
        ];
    }

    public static function uploadOffsiteSftp(string $filePath, array $sftpConfig, array $actor, ?object $client = null): array
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw ApiError::validation('file', 'Yüklenecek yedek dosyası bulunamadı.');
        }

        $remoteDir = rtrim((string) ($sftpConfig['remote_dir'] ?? '/backups'), '/');
        $pinnedHostKey = (string) ($sftpConfig['host_key'] ?? '');
        $retentionCount = (int) ($sftpConfig['retention_count'] ?? 10);

        if ($client !== null) {
            $sftp = $client;
        } else {
            $host = (string) ($sftpConfig['host'] ?? '');
            $port = (int) ($sftpConfig['port'] ?? 22);
            $user = (string) ($sftpConfig['username'] ?? '');
            $secret = (string) ($sftpConfig['secret'] ?? '');

            if ($host === '' || $user === '' || $secret === '') {
                throw ApiError::validation('sftp', 'SFTP bağlantı bilgileri eksik.');
            }

            $sftp = new \phpseclib3\Net\SFTP($host, $port, 15);
            $hostKey = $sftp->getServerPublicHostKey();
            if ($hostKey) {
                $fp = Ssh::fingerprint($hostKey);
                if ($pinnedHostKey !== '' && !hash_equals($pinnedHostKey, $fp)) {
                    throw new ApiError('Uzak SFTP sunucusunun anahtarı uyuşmuyor.', 409, 'host_key_mismatch');
                }
            }

            if (!$sftp->login($user, $secret)) {
                throw new ApiError('Uzak SFTP sunucusuna giriş başarısız.', 502, 'sftp_login_failed');
            }
        }

        $fileName = basename($filePath);
        $remoteTemp = $remoteDir . '/' . $fileName . '.partial';
        $remoteFinal = $remoteDir . '/' . $fileName;

        if (!$sftp->is_dir($remoteDir)) {
            $sftp->mkdir($remoteDir, 0755, true);
        }

        $localContent = file_get_contents($filePath);
        if (!$sftp->put($remoteTemp, $localContent)) {
            throw new ApiError('Yedek dosyası SFTP sunucusuna yüklenemedi.', 502, 'sftp_upload_failed');
        }

        // Verify remote size
        $remoteSize = $sftp->size($remoteTemp);
        $localSize = strlen($localContent);
        if ($remoteSize !== $localSize) {
            $sftp->delete($remoteTemp);
            throw new ApiError('SFTP yükleme doğrulaması başarısız: Uzak boyut eşleşmiyor.', 502, 'sftp_size_mismatch');
        }

        // Rename .partial to final
        if (!$sftp->rename($remoteTemp, $remoteFinal)) {
            throw new ApiError('SFTP yükleme tamamlanamadı: Dosya yeniden adlandırılamadı.', 502, 'sftp_rename_failed');
        }

        // Retention policy cleanup (delete older backups if count > retentionCount)
        $retentionStatus = 'tamamlandı';
        if ($retentionCount > 0) {
            try {
                $list = $sftp->rawlist($remoteDir) ?: [];
                $backups = [];
                foreach ($list as $fn => $info) {
                    if (str_ends_with($fn, '.enc') && !str_ends_with($fn, '.partial')) {
                        $backups[$fn] = $info['mtime'] ?? 0;
                    }
                }
                arsort($backups);
                $toDelete = array_slice(array_keys($backups), $retentionCount);
                foreach ($toDelete as $oldFile) {
                    $delOk = $sftp->delete($remoteDir . '/' . $oldFile);
                    if (!$delOk) {
                        $retentionStatus = 'uygulanamadı';
                        break;
                    }
                }
            } catch (\Throwable) {
                $retentionStatus = 'uygulanamadı';
            }
        }

        Audit::log('protection.sftp_upload', $actor, $fileName, [
            'remote_path' => $remoteFinal,
            'size' => $localSize,
            'retention_status' => $retentionStatus,
        ]);

        return [
            'ok' => true,
            'file_name' => $fileName,
            'remote_path' => $remoteFinal,
            'size' => $localSize,
            'retention_status' => $retentionStatus,
        ];
    }

    /* ================================================================== 12. K7 Koruma Skoru, Rapor Entegrasyonu ve Terminal Uyarıları */

    /**
     * Açıklanabilir ve ağırlıklı koruma skoru hesaplar.
     * Metin2 için zorunlu olan ve 'oyun varsayılanı' olarak işaretlenmiş 777 izinlerini
     * cezalandırmaz (puan kırmaz); gerekçeli açıklama üretir.
     */
    public static function computeProtectionScore(string $tenantId, int $serverId): array
    {
        $findings = self::listFindings($tenantId, $serverId);
        $score = 100;

        $penalties = [];
        $exemptedGameDefaults = [];
        $acceptedRisks = [];

        $penaltyWeights = [
            'critical' => 25,
            'high' => 15,
            'medium' => 8,
            'low' => 3,
            'info' => 0,
        ];

        foreach ($findings as $f) {
            $sev = $f['severity'] ?? 'info';
            $isGameDefault = !empty($f['is_game_default']);
            $riskAccepted = !empty($f['risk_accepted']);
            $status = $f['status'] ?? 'open';

            // Resolved findings do not reduce score
            if ($status === 'resolved') {
                continue;
            }

            // Metin2 Game Defaults (e.g., chmod 777) are exempted from penalty
            if ($isGameDefault) {
                $exemptedGameDefaults[] = [
                    'finding_id' => $f['finding_id'],
                    'title' => $f['title'],
                    'path' => $f['target_path'],
                    'reason' => 'Metin2 sunucu mimarisi ve oyun motoru gereksinimi (chmod 777 / paylaşımlı kanallar) olduğu için puan kırılmadı.',
                ];
                continue;
            }

            // Accepted risks with documented reason do not reduce score
            if ($riskAccepted) {
                $acceptedRisks[] = [
                    'finding_id' => $f['finding_id'],
                    'title' => $f['title'],
                    'path' => $f['target_path'],
                    'accepted_by' => $f['accepted_by'] ?? 'admin',
                    'reason' => $f['accepted_reason'] ?? '',
                ];
                continue;
            }

            // Unaccepted open findings reduce score
            $weight = $penaltyWeights[$sev] ?? 0;
            if ($weight > 0) {
                $score -= $weight;
                $penalties[] = [
                    'finding_id' => $f['finding_id'],
                    'severity' => $sev,
                    'title' => $f['title'],
                    'path' => $f['target_path'],
                    'penalty' => -$weight,
                ];
            }
        }

        $finalScore = max(0, min(100, $score));

        $grade = 'A';
        $gradeDesc = 'Mükemmel / Üst Düzey Güvenlik';
        if ($finalScore < 60) {
            $grade = 'D';
            $gradeDesc = 'Kritik Risk / Acil İnceleme Gerekli';
        } elseif ($finalScore < 75) {
            $grade = 'C';
            $gradeDesc = 'Orta Düzey / İnceleme Bekleyen Bulgular Mevcut';
        } elseif ($finalScore < 90) {
            $grade = 'B';
            $gradeDesc = 'İyi Düzey / Küçük Düzeltmeler Önerilir';
        }

        $explanation = sprintf(
            'Genel koruma puanı: %d/100 (Derece: %s — %s). %d açık bulgu için puan kesintisi uygulandı. %d adet Metin2 oyun varsayılanı (chmod 777 vb.) oyun işleyişi gereği skordan düşülmedi. %d adet risk yetkili gerekçesiyle kabul edildi.',
            $finalScore,
            $grade,
            $gradeDesc,
            count($penalties),
            count($exemptedGameDefaults),
            count($acceptedRisks)
        );

        return [
            'score' => $finalScore,
            'grade' => $grade,
            'grade_description' => $gradeDesc,
            'total_findings' => count($findings),
            'open_penalties_count' => count($penalties),
            'penalties' => $penalties,
            'exempted_game_defaults_count' => count($exemptedGameDefaults),
            'exempted_game_defaults' => $exemptedGameDefaults,
            'accepted_risks_count' => count($acceptedRisks),
            'accepted_risks' => $acceptedRisks,
            'explanation' => $explanation,
        ];
    }

    /**
     * Koruma bulgularını ve skorunu raporlama modülüne entegre eder (JSON veya CSV formatında).
     * CSV çıktısında formül enjeksiyonu koruması uygulanır.
     */
    public static function exportProtectionReport(string $tenantId, int $serverId, string $format = 'json'): array|string
    {
        $scoreData = self::computeProtectionScore($tenantId, $serverId);
        $findings = self::listFindings($tenantId, $serverId);
        $summary = self::summary($tenantId, $serverId);

        $report = [
            'generated_at' => time(),
            'tenant_id' => $tenantId,
            'server_id' => $serverId,
            'summary' => $summary,
            'score' => $scoreData,
            'findings' => $findings,
        ];

        if ($format === 'json') {
            return $report;
        }

        // CSV Format with Formula Injection Protection (prepending ' if cell begins with =, +, -, @)
        $sanitizeCsvCell = static function ($val): string {
            $s = (string) $val;
            if ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                $s = "'" . $s;
            }
            return '"' . str_replace('"', '""', $s) . '"';
        };

        $lines = [];
        $lines[] = "\xEF\xBB\xBF" . implode(',', ['Bulgu ID', 'Kategori', 'Onem', 'Durum', 'Oyun Varsayilani', 'Hedef Yol', 'Baslik', 'Gerekce', 'Ilk Tespit', 'Son Gorulme']);

        foreach ($findings as $f) {
            $lines[] = implode(',', [
                $sanitizeCsvCell($f['finding_id']),
                $sanitizeCsvCell($f['category']),
                $sanitizeCsvCell($f['severity']),
                $sanitizeCsvCell($f['status']),
                $sanitizeCsvCell($f['is_game_default'] ? 'Evet' : 'Hayir'),
                $sanitizeCsvCell($f['target_path']),
                $sanitizeCsvCell($f['title']),
                $sanitizeCsvCell($f['accepted_reason'] ?? ''),
                $sanitizeCsvCell(date('Y-m-d H:i:s', (int) $f['first_seen_at'])),
                $sanitizeCsvCell(date('Y-m-d H:i:s', (int) $f['last_seen_at'])),
            ]);
        }

        return implode("\r\n", $lines);
    }

    /**
     * Terminalde tehlikeli komut çalıştırılmak istendiğinde uyarı kontrolü yapar.
     * Komutu otomatik olarak engellemez; risk derecesini bildirip bilinçli onay ister.
     */
    public static function checkTerminalCommandWarning(string $command): ?array
    {
        $command = trim($command);
        if ($command === '') {
            return null;
        }

        $dangerousPatterns = [
            '#\brm\s+-(?:r|rf|fr)\s+(?:/|/\*|~|\$HOME)\b#i' => [
                'level' => 'critical',
                'message' => 'Kök veya ana dizin üzerinde özyinelemeli silme (rm -rf /) tüm sistemi kalıcı olarak yok edebilir.',
            ],
            '#\bchmod\s+-(?:R)\s+777\s+/\b#i' => [
                'level' => 'critical',
                'message' => 'Tüm kök dizine özyinelemeli chmod 777 verilmesi sistem kimlik doğrulamasını bozabilir.',
            ],
            '#\b(?:shutdown|reboot|poweroff|init\s+0)\b#i' => [
                'level' => 'high',
                'message' => 'Sunucuyu kapatma veya yeniden başlatma komutu oyun kanallarının aniden kesilmesine yol açar.',
            ],
            '#\b(?:mkfs|fdisk|dd\s+if=.*of=/dev/)\b#i' => [
                'level' => 'critical',
                'message' => 'Doğrudan disk blok aygıtına yazma veya dosya sistemi oluşturma komutu veri kaybı riski taşır.',
            ],
            '#\b(?:killall|pkill)\s+-9\s+(?:mysqld|mariadbd|game|db)\b#i' => [
                'level' => 'high',
                'message' => 'Veritabanı veya oyun süreçlerini zorla öldürmek (SIGKILL -9) tablo bozulmalarına ve veri kaybına neden olabilir.',
            ],
            '#\bDROP\s+DATABASE\b#i' => [
                'level' => 'critical',
                'message' => 'Veritabanını tamamen silme komutu (DROP DATABASE) geri döndürülemez veri kaybına yol açar.',
            ],
        ];

        foreach ($dangerousPatterns as $pat => $meta) {
            if (preg_match($pat, $command)) {
                return [
                    'warning' => true,
                    'danger_level' => $meta['level'],
                    'command' => mb_substr($command, 0, 150),
                    'message' => $meta['message'],
                ];
            }
        }

        return null;
    }

    /**
     * Terminal tehlikeli komut uyarısı onay/red kararını denetim günlüğüne yazar.
     */
    public static function logTerminalWarningDecision(
        string $tenantId,
        int $serverId,
        string $command,
        string $decision, // 'confirmed' or 'cancelled'
        string $reason,
        array $actor
    ): void {
        Audit::log('terminal.dangerous_command_decision', $actor, mb_substr($command, 0, 150), [
            'tenant_id' => $tenantId,
            'server_id' => $serverId,
            'decision' => $decision,
            'reason' => trim($reason),
            'timestamp' => time(),
        ]);
    }
}
