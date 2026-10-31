<?php
declare(strict_types=1);

namespace Tests;

use M2\Api;
use M2\Db;
use M2\Files;
use M2\Http\ApiError;
use M2\Protection;
use M2\Users;
use PHPUnit\Framework\TestCase;

final class Faz1Test extends TestCase
{
    private static ?\PDO $sqlitePdo = null;

    private function getTestDb(): \PDO
    {
        self::requireExtension('pdo_sqlite');
        if (self::$sqlitePdo === null) {
            $pdo = new \PDO('sqlite::memory:');
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);

            $pdo->exec('CREATE TABLE IF NOT EXISTS users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                username TEXT UNIQUE NOT NULL,
                display_name TEXT NOT NULL,
                email TEXT NULL,
                avatar TEXT NULL,
                password_hash TEXT NOT NULL,
                role TEXT NOT NULL DEFAULT "viewer",
                is_active INTEGER NOT NULL DEFAULT 1,
                created_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL
            )');

            $pdo->exec('CREATE TABLE IF NOT EXISTS servers (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                host TEXT NOT NULL DEFAULT "127.0.0.1",
                port INTEGER NOT NULL DEFAULT 22,
                username TEXT NOT NULL DEFAULT "root",
                auth_type TEXT NOT NULL DEFAULT "key",
                secret_enc TEXT NULL,
                passphrase_enc TEXT NULL,
                host_key TEXT NULL,
                profile TEXT NULL,
                created_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL
            )');

            $pdo->exec('CREATE TABLE IF NOT EXISTS settings (
                name TEXT PRIMARY KEY,
                value TEXT NOT NULL
            )');

            $pdo->exec('CREATE TABLE IF NOT EXISTS audit_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NULL,
                username TEXT NULL,
                ip TEXT NULL,
                action TEXT NOT NULL,
                target TEXT NULL,
                details TEXT NULL,
                created_at INTEGER NOT NULL
            )');

            $pdo->exec('CREATE TABLE IF NOT EXISTS protected_paths (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id TEXT NOT NULL DEFAULT "default",
                server_id INTEGER NOT NULL DEFAULT 1,
                path TEXT NOT NULL,
                path_type TEXT NOT NULL DEFAULT "file",
                is_recursive INTEGER NOT NULL DEFAULT 0,
                allow_read INTEGER NOT NULL DEFAULT 1,
                allow_write INTEGER NOT NULL DEFAULT 0,
                description TEXT NOT NULL DEFAULT "",
                created_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL,
                UNIQUE(tenant_id, server_id, path)
            )');

            $pdo->exec('CREATE TABLE IF NOT EXISTS protection_findings (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                finding_id TEXT UNIQUE NOT NULL,
                tenant_id TEXT NOT NULL DEFAULT "default",
                server_id INTEGER NOT NULL DEFAULT 1,
                category TEXT NOT NULL,
                severity TEXT NOT NULL DEFAULT "info",
                target_path TEXT NOT NULL,
                check_name TEXT NOT NULL,
                title TEXT NOT NULL,
                message TEXT NOT NULL,
                evidence TEXT NULL,
                confidence TEXT NOT NULL DEFAULT "high",
                is_game_default INTEGER NOT NULL DEFAULT 0,
                risk_accepted INTEGER NOT NULL DEFAULT 0,
                accepted_by TEXT NULL,
                accepted_at INTEGER NULL,
                accepted_reason TEXT NULL,
                status TEXT NOT NULL DEFAULT "open",
                first_seen_at INTEGER NOT NULL,
                last_seen_at INTEGER NOT NULL,
                audit_history TEXT NULL,
                created_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL
            )');

            $pdo->exec('CREATE TABLE IF NOT EXISTS file_integrity_baselines (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id TEXT NOT NULL DEFAULT "default",
                server_id INTEGER NOT NULL DEFAULT 1,
                path TEXT NOT NULL,
                sha256 TEXT NOT NULL,
                size INTEGER NOT NULL DEFAULT 0,
                file_type TEXT NOT NULL DEFAULT "regular",
                permissions TEXT NULL,
                status TEXT NOT NULL DEFAULT "pending_approval",
                approved_by TEXT NULL,
                approved_at INTEGER NULL,
                created_by TEXT NOT NULL,
                created_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL
            )');

            $pdo->exec('CREATE TABLE IF NOT EXISTS file_integrity_exceptions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id TEXT NOT NULL DEFAULT "default",
                server_id INTEGER NOT NULL DEFAULT 1,
                path TEXT NOT NULL,
                change_type TEXT NOT NULL,
                reason TEXT NOT NULL,
                created_by TEXT NOT NULL,
                created_at INTEGER NOT NULL
            )');

            $pdo->exec('CREATE TABLE IF NOT EXISTS file_versions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id TEXT NOT NULL DEFAULT "default",
                server_id INTEGER NOT NULL DEFAULT 1,
                path TEXT NOT NULL,
                version_num INTEGER NOT NULL DEFAULT 1,
                sha256 TEXT NOT NULL,
                size INTEGER NOT NULL DEFAULT 0,
                content_enc TEXT NOT NULL,
                description TEXT NOT NULL DEFAULT "",
                created_by TEXT NOT NULL,
                created_at INTEGER NOT NULL
            )');

            self::$sqlitePdo = $pdo;
        }

        self::$sqlitePdo->exec("INSERT OR IGNORE INTO servers (id, name, host, port, username, created_at, updated_at) VALUES (1, 'm2srv-01', '127.0.0.1', 22, 'root', strftime('%s','now'), strftime('%s','now'))");
        Db::use(self::$sqlitePdo);
        return self::$sqlitePdo;
    }

    /**
     * 1) cyclonies kullanıcısı dinamik sistem rolü kazanmaz; rol yalnızca DB'deki role değerinden gelir.
     */
    public function testCycloniesUsernameDoesNotAutoEscalateRole(): void
    {
        $u1 = Users::normalizeUser(['id' => 2, 'username' => 'cyclonies', 'role' => 'admin', 'display_name' => 'Cyclonies']);
        $this->assertSame('admin', $u1['role'], 'cyclonies adı admin rolüyle oluşturulduysa admin kalmalıdır, sistem olmamalıdır');

        $u2 = Users::normalizeUser(['id' => 3, 'username' => 'cyclonies', 'role' => 'operator', 'display_name' => 'Cyclonies']);
        $this->assertSame('operator', $u2['role'], 'cyclonies adı operator rolüyle oluşturulduysa operator kalmalıdır');

        $u3 = Users::normalizeUser(['id' => 4, 'username' => 'cyclonies', 'role' => 'viewer', 'display_name' => 'Cyclonies']);
        $this->assertSame('viewer', $u3['role'], 'cyclonies adı viewer rolüyle oluşturulduysa viewer kalmalıdır');

        $u4 = Users::normalizeUser(['id' => 1, 'username' => 'cyclonies', 'role' => 'sistem', 'display_name' => 'Cyclonies']);
        $this->assertSame('sistem', $u4['role'], 'Yalnızca DB role değeri sistem olduğunda sistem rolü geçerli olmalıdır');
    }

    /**
     * 2) Kaynak ağacında reset_cyclonies veya koda yazılı backdoor sıfırlama bulunmamalıdır.
     */
    public function testNoHardcodedBackdoorOrResetCycloniesInSource(): void
    {
        $root = dirname(__DIR__);
        $dirs = [$root . '/app', $root . '/assets/js'];

        foreach ($dirs as $dir) {
            if (!is_dir($dir)) continue;
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));
            foreach ($iterator as $file) {
                if ($file->isDir()) continue;
                $ext = pathinfo($file->getFilename(), PATHINFO_EXTENSION);
                if (!in_array($ext, ['php', 'js', 'html'], true)) continue;

                $content = file_get_contents($file->getPathname());
                $this->assertStringNotContainsString('reset_cyclonies', $content, "Dosyada reset_cyclonies referansı bulundu: " . $file->getPathname());
                $this->assertStringNotContainsString('cyclonies_reset', $content, "Dosyada backdoor referansı bulundu: " . $file->getPathname());
            }
        }
    }

    /**
     * 3) Koruma yetkileri: İzleyici rolü protection.view ve protection.manage yetkilerine sahip DEĞİLDİR.
     */
    public function testViewerCannotAccessProtection(): void
    {
        $viewer = ['id' => 10, 'username' => 'izleyici', 'role' => 'viewer'];
        $operator = ['id' => 11, 'username' => 'operator1', 'role' => 'operator'];
        $admin = ['id' => 12, 'username' => 'admin1', 'role' => 'admin'];

        $this->assertFalse(Users::can($viewer, 'protection.view'), 'İzleyici protection.view yetkisine sahip olmamalıdır');
        $this->assertFalse(Users::can($viewer, 'protection.manage'), 'İzleyici protection.manage yetkisine sahip olmamalıdır');

        $this->assertTrue(Users::can($operator, 'protection.view'), 'Operatör protection.view yetkisine sahip olmalıdır');
        $this->assertFalse(Users::can($operator, 'protection.manage'), 'Operatör protection.manage yetkisine sahip olmamalıdır');

        $this->assertTrue(Users::can($admin, 'protection.view'), 'Admin protection.view yetkisine sahip olmalıdır');
        $this->assertTrue(Users::can($admin, 'protection.manage'), 'Admin protection.manage yetkisine sahip olmalıdır');

        // Api rotalarının yetki kontrolleri
        $routes = Api::routes();
        $this->assertSame('protection.manage', $routes['POST protection/exec-readonly']['perm']);
        $this->assertSame('protection.manage', $routes['POST protection/audit/permissions']['perm']);
        $this->assertSame('protection.manage', $routes['POST protection/audit/ports']['perm']);
        $this->assertSame('protection.manage', $routes['POST protection/audit/secrets']['perm']);
        $this->assertSame('protection.manage', $routes['POST protection/scan/suspicious-traces']['perm']);
    }

    /**
     * 3.1) POST protection/exec-readonly yol argümanları için sınır ve sensitive dosya kontrolleri.
     */
    public function testValidateExecReadOnlyPathEnforcesJailAndRejectsSensitive(): void
    {
        // Traversal rejection
        $traversalBlocked = false;
        try {
            Protection::validateExecReadOnlyPath('/usr/game/cores/../../etc/shadow');
        } catch (ApiError $e) {
            $traversalBlocked = true;
        }
        $this->assertTrue($traversalBlocked, 'Path traversal engellenmelidir');

        // Sensitive forbidden systems (/root, /etc/ssh, /var/db/mysql)
        $rootBlocked = false;
        try {
            Protection::validateExecReadOnlyPath('/root/.bash_history');
        } catch (ApiError $e) {
            $rootBlocked = true;
        }
        $this->assertTrue($rootBlocked, '/root erişimi engellenmelidir');

        $sshBlocked = false;
        try {
            Protection::validateExecReadOnlyPath('/etc/ssh/sshd_config');
        } catch (ApiError $e) {
            $sshBlocked = true;
        }
        $this->assertTrue($sshBlocked, '/etc/ssh erişimi engellenmelidir');

        $mysqlBlocked = false;
        try {
            Protection::validateExecReadOnlyPath('/var/db/mysql/user.MYD');
        } catch (ApiError $e) {
            $mysqlBlocked = true;
        }
        $this->assertTrue($mysqlBlocked, '/var/db/mysql erişimi engellenmelidir');

        // Files::isSensitive rejection
        $sensitiveBlocked = false;
        try {
            Protection::validateExecReadOnlyPath('/usr/game/cores/channel1/CONFIG');
        } catch (ApiError $e) {
            $sensitiveBlocked = true;
        }
        $this->assertTrue($sensitiveBlocked, 'Files::isSensitive olan CONFIG engellenmelidir');
    }

    /**
     * 4) Dış yedek: X25519 anahtar çifti oluşturma, crypto_box_seal + libsodium secretstream şifreleme ve decrypt-backup.php CLI çözümü.
     */
    public function testOffsiteBackupX25519EncryptionAndCliDecryptor(): void
    {
        $this->getTestDb();
        $tenant = 'default';
        $server = 1;
        $actor = ['id' => 1, 'role' => 'admin', 'display_name' => 'Ozan', 'username' => 'ozan'];

        // 1. Generate keypair
        $kp = Protection::generateRecoveryKeyPair();
        $this->assertNotEmpty($kp['public_key']);
        $this->assertNotEmpty($kp['private_key']);

        // 2. Export encrypted backup using public key
        $res = Protection::exportEncryptedBackup($tenant, $server, null, $actor);
        $this->assertTrue($res['ok']);
        $this->assertNotEmpty($res['file_name']);

        $backupFile = dirname(__DIR__) . '/storage/backups/' . $res['file_name'];
        $this->assertTrue(file_exists($backupFile));

        $rawEnc = file_get_contents($backupFile);
        $this->assertStringNotContainsString('payload_checksum', $rawEnc, 'Şifrelenmiş içerik açık metin içermemelidir');

        // 3. Test decrypt-backup.php CLI tool with valid key
        $decryptBin = dirname(__DIR__) . '/app/bin/decrypt-backup.php';
        $outDecrypted = sys_get_temp_dir() . '/m2_test_dec_' . uniqid() . '.json';
        $keyFile = sys_get_temp_dir() . '/m2_test_key_' . uniqid() . '.key';
        file_put_contents($keyFile, $kp['private_key']);

        $cmd = escapeshellcmd(PHP_BINARY) . ' ' . escapeshellarg($decryptBin) . ' --key=' . escapeshellarg($keyFile) . ' ' . escapeshellarg($backupFile) . ' ' . escapeshellarg($outDecrypted);
        exec($cmd, $out, $code);
        $this->assertSame(0, $code, 'decrypt-backup.php doğru anahtarla 0 çıkış kodu vermelidir');
        $this->assertTrue(file_exists($outDecrypted));

        $decData = json_decode((string) file_get_contents($outDecrypted), true);
        $this->assertIsArray($decData);
        $this->assertArrayHasKey('manifest', $decData);
        $this->assertArrayHasKey('payload', $decData);
        $this->assertSame($tenant, $decData['manifest']['tenant_id']);

        // 4. Test wrong key rejection
        $wrongKp = Protection::generateRecoveryKeyPair();
        $wrongKeyFile = sys_get_temp_dir() . '/m2_wrong_key_' . uniqid() . '.key';
        file_put_contents($wrongKeyFile, $wrongKp['private_key']);
        $outWrong = sys_get_temp_dir() . '/m2_test_dec_wrong_' . uniqid() . '.json';

        $cmdWrong = escapeshellcmd(PHP_BINARY) . ' ' . escapeshellarg($decryptBin) . ' --key=' . escapeshellarg($wrongKeyFile) . ' ' . escapeshellarg($backupFile) . ' ' . escapeshellarg($outWrong);
        exec($cmdWrong, $outW, $codeWrong);
        $this->assertNotSame(0, $codeWrong, 'decrypt-backup.php yanlış anahtarla başarısız olmalıdır');

        // 5. Test corrupt chunk rejection
        $corruptFile = sys_get_temp_dir() . '/m2_corrupt_' . uniqid() . '.bin';
        $corruptData = $rawEnc;
        // Tamper with bytes in ciphertext area
        $corruptData[strlen($corruptData) - 20] = chr(ord($corruptData[strlen($corruptData) - 20]) ^ 0xFF);
        file_put_contents($corruptFile, $corruptData);

        $outCorrupt = sys_get_temp_dir() . '/m2_test_dec_corrupt_' . uniqid() . '.json';
        $cmdCorrupt = escapeshellcmd(PHP_BINARY) . ' ' . escapeshellarg($decryptBin) . ' --key=' . escapeshellarg($keyFile) . ' ' . escapeshellarg($corruptFile) . ' ' . escapeshellarg($outCorrupt);
        exec($cmdCorrupt, $outC, $codeCorrupt);
        $this->assertNotSame(0, $codeCorrupt, 'decrypt-backup.php bozulmuş parçayı tespit edip reddetmelidir');

        // Cleanup
        @unlink($backupFile);
        @unlink($outDecrypted);
        @unlink($outWrong);
        @unlink($outCorrupt);
        @unlink($keyFile);
        @unlink($wrongKeyFile);
        @unlink($corruptFile);
    }

    /**
     * 5) Gerçek SFTP yükleme akışı: .partial yükleme, boyut doğrulama, atomik yeniden adlandırma ve silme yetkisi yoksa saklama temizliği toleransı.
     */
    public function testUploadOffsiteSftpPartialUploadAndRetentionTolerance(): void
    {
        $this->getTestDb();
        $tenant = 'default';
        $server = 1;
        $actor = ['id' => 1, 'role' => 'admin', 'display_name' => 'Ozan', 'username' => 'ozan'];

        // Create a local dummy backup file
        $backupDir = dirname(__DIR__) . '/storage/backups';
        if (!is_dir($backupDir)) mkdir($backupDir, 0755, true);
        $localName = 'test-backup-' . time() . '.enc';
        $localPath = $backupDir . '/' . $localName;
        $dummyContent = 'KONTROL-MERKEZI-ENCRYPTED-BACKUP-PAYLOAD-SAMPLE';
        file_put_contents($localPath, $dummyContent);

        $mockSftp = new class($dummyContent) {
            public string $data;
            public array $uploadedFiles = [
                '/backups/old1.enc' => 'old1',
                '/backups/old2.enc' => 'old2',
                '/backups/old3.enc' => 'old3',
                '/backups/old4.enc' => 'old4',
                '/backups/old5.enc' => 'old5',
                '/backups/old6.enc' => 'old6',
            ];
            public array $renamedFiles = [];
            public function __construct(string $data) { $this->data = $data; }

            public function is_dir(string $dir): bool { return true; }
            public function mkdir(string $dir): bool { return true; }

            public function put(string $remote, string $data): bool {
                $this->uploadedFiles[$remote] = is_file($data) ? (string) file_get_contents($data) : $data;
                return true;
            }

            public function size(string $remote): int {
                return isset($this->uploadedFiles[$remote]) ? strlen($this->uploadedFiles[$remote]) : -1;
            }

            public function rename(string $from, string $to): bool {
                if (!isset($this->uploadedFiles[$from])) return false;
                $this->uploadedFiles[$to] = $this->uploadedFiles[$from];
                unset($this->uploadedFiles[$from]);
                $this->renamedFiles[$from] = $to;
                return true;
            }

            public function rawlist(string $dir = '.'): array {
                $res = [];
                foreach ($this->uploadedFiles as $path => $content) {
                    $fn = basename($path);
                    $res[$fn] = ['filename' => $fn, 'mtime' => time()];
                }
                return $res;
            }

            public function delete(string $path): bool {
                // Silme yetkisi yok simülasyonu
                return false;
            }
        };

        $res = Protection::uploadOffsiteSftp($localPath, ['remote_dir' => '/backups', 'retention_count' => 5], $actor, $mockSftp);
        $this->assertTrue($res['ok']);
        $this->assertSame($localName, $res['file_name']);
        $this->assertSame(strlen($dummyContent), $res['size']);

        // .partial yüklenip sonra asıl ada dönüştürülmüş olmalı
        $this->assertArrayHasKey('/backups/' . $localName . '.partial', $mockSftp->renamedFiles);
        $this->assertSame('/backups/' . $localName, $mockSftp->renamedFiles['/backups/' . $localName . '.partial']);

        // Silme yetkisi yoksa saklama temizliği hata üretmemeli, retention_status = 'uygulanamadı' olmalı
        $this->assertSame('uygulanamadı', $res['retention_status']);

        @unlink($localPath);
    }
}
