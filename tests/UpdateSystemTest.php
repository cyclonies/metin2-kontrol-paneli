<?php
/*
 * Kontrol Merkezi — Faz 8: İmzalı Otomatik Güncelleme ve Rollback Sistemi Testleri
 */
declare(strict_types=1);

namespace Tests;

use M2\Config;
use M2\Http\ApiError;
use M2\Db;
use M2\Updater;
use M2\Users;
use PDO;
use PHPUnit\Framework\TestCase;

final class UpdateSystemTest extends TestCase
{
    private static ?PDO $sqlitePdo = null;

    private function getTestDb(): PDO
    {
        self::requireExtension('pdo_sqlite');
        @mkdir(Config::storage(), 0700, true);

        if (self::$sqlitePdo === null) {
            $pdo = new PDO('sqlite::memory:');
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            $pdo->exec('CREATE TABLE IF NOT EXISTS users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                username TEXT UNIQUE NOT NULL,
                display_name TEXT NOT NULL,
                email TEXT NULL,
                avatar TEXT NULL,
                password_hash TEXT NOT NULL,
                role TEXT NOT NULL,
                is_active INTEGER NOT NULL DEFAULT 1,
                must_change_password INTEGER NOT NULL DEFAULT 0,
                google_sub TEXT NULL,
                totp_secret TEXT NULL,
                totp_enabled INTEGER NOT NULL DEFAULT 0,
                failed_logins INTEGER NOT NULL DEFAULT 0,
                locked_until TEXT NULL,
                last_login_at TEXT NULL,
                last_login_ip TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )');
            $pdo->exec('CREATE TABLE IF NOT EXISTS settings (
                name VARCHAR(64) NOT NULL PRIMARY KEY,
                value MEDIUMTEXT NOT NULL
            )');
            $pdo->exec('CREATE TABLE IF NOT EXISTS events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                type VARCHAR(64) NOT NULL,
                severity VARCHAR(32) NOT NULL DEFAULT "info",
                source VARCHAR(128) NOT NULL,
                message TEXT NOT NULL,
                threshold_val VARCHAR(64) NULL,
                current_val VARCHAR(64) NULL,
                first_seen_at INTEGER NOT NULL,
                last_seen_at INTEGER NOT NULL,
                repeat_count INTEGER NOT NULL DEFAULT 1,
                status VARCHAR(32) NOT NULL DEFAULT "open",
                resolved_at INTEGER NULL,
                meta TEXT NULL,
                created_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL
            )');
            self::$sqlitePdo = $pdo;
        }

        self::$sqlitePdo->exec('DELETE FROM users');
        self::$sqlitePdo->exec('DELETE FROM settings');
        self::$sqlitePdo->exec('DELETE FROM events');

        $now = date('Y-m-d H:i:s');
        self::$sqlitePdo->exec("INSERT INTO users (id, username, display_name, email, password_hash, role, is_active, created_at, updated_at) VALUES
            (1, 'sistem_user', 'System Root', 'sys@local.test', 'hash1', 'sistem', 1, '$now', '$now'),
            (2, 'admin_user', 'Customer Admin', 'adm@local.test', 'hash2', 'admin', 1, '$now', '$now'),
            (3, 'operator_user', 'Operator Person', 'op@local.test', 'hash3', 'operator', 1, '$now', '$now')
        ");

        Db::use(self::$sqlitePdo);
        return self::$sqlitePdo;
    }

    public function testSistemRolePermissionsAndAssignableRoles(): void
    {
        $sistemPerms = Users::perms('sistem');
        $this->assertTrue(in_array('updates.manage', $sistemPerms, true), 'Sistem role must have updates.manage permission');

        $adminPerms = Users::perms('admin');
        $this->assertTrue(in_array('updates.view', $adminPerms, true), 'Admin role must have updates.view permission');
        $this->assertFalse(in_array('updates.manage', $adminPerms, true), 'Customer admin must NOT have updates.manage permission');

        // Check assignable roles
        $adminAssignable = Users::assignableRoles(['role' => 'admin']);
        $this->assertFalse(isset($adminAssignable['sistem']), 'Customer admin must NOT see or be able to assign sistem role');

        $sistemAssignable = Users::assignableRoles(['role' => 'sistem']);
        $this->assertTrue(isset($sistemAssignable['sistem']), 'Sistem user must see sistem role');
    }

    public function testSistemUserServerSideIsolation(): void
    {
        $this->getTestDb();

        $adminActor = ['id' => 2, 'role' => 'admin', 'username' => 'admin_user'];
        $sistemActor = ['id' => 1, 'role' => 'sistem', 'username' => 'sistem_user'];

        // 1. Users::list hides 'sistem' from non-sistem actors
        $listForAdmin = Users::list($adminActor);
        $adminSeesSistem = false;
        foreach ($listForAdmin as $u) {
            if ($u['role'] === 'sistem') {
                $adminSeesSistem = true;
            }
        }
        $this->assertFalse($adminSeesSistem, 'Admin must not see sistem users in user list');

        $listForSistem = Users::list($sistemActor);
        $sistemSeesSistem = false;
        foreach ($listForSistem as $u) {
            if ($u['role'] === 'sistem') {
                $sistemSeesSistem = true;
            }
        }
        $this->assertTrue($sistemSeesSistem, 'Sistem actor must see sistem users in user list');

        // 2. Admin cannot create 'sistem' user
        $caughtCreate = false;
        try {
            Users::create([
                'username' => 'rogue_sys',
                'display_name' => 'Rogue System',
                'password' => 'SecurePass123!',
                'role' => 'sistem',
            ], $adminActor);
        } catch (ApiError $e) {
            $caughtCreate = true;
            $this->assertSame(403, $e->status);
        }
        $this->assertTrue($caughtCreate, 'Admin must get 403 when creating a sistem user');

        // 3. Admin cannot update 'sistem' user
        $caughtUpdate = false;
        try {
            Users::update(1, ['display_name' => 'Tampered Root'], $adminActor);
        } catch (ApiError $e) {
            $caughtUpdate = true;
            $this->assertSame(403, $e->status);
        }
        $this->assertTrue($caughtUpdate, 'Admin must get 403 when updating a sistem user');

        // 4. Admin cannot change 'sistem' password
        $caughtPass = false;
        try {
            Users::setPassword(1, 'HackedPassword123!', false, $adminActor);
        } catch (ApiError $e) {
            $caughtPass = true;
            $this->assertSame(403, $e->status);
        }
        $this->assertTrue($caughtPass, 'Admin must get 403 when changing sistem user password');

        // 5. Admin cannot delete 'sistem' user
        $caughtDelete = false;
        try {
            Users::delete(1, $adminActor);
        } catch (ApiError $e) {
            $caughtDelete = true;
            $this->assertSame(403, $e->status);
        }
        $this->assertTrue($caughtDelete, 'Admin must get 403 when deleting a sistem user');

        // 6. Admin cannot reset TOTP of 'sistem' user
        $caughtTotp = false;
        try {
            Users::resetTotp(1, $adminActor);
        } catch (ApiError $e) {
            $caughtTotp = true;
            $this->assertSame(403, $e->status);
        }
        $this->assertTrue($caughtTotp, 'Admin must get 403 when resetting sistem TOTP');

        // 7. Admin cannot unlock 'sistem' user
        $caughtUnlock = false;
        try {
            Users::unlock(1, $adminActor);
        } catch (ApiError $e) {
            $caughtUnlock = true;
            $this->assertSame(403, $e->status);
        }
        $this->assertTrue($caughtUnlock, 'Admin must get 403 when unlocking sistem user');
    }

    public function testDeployKeyGenerationAndStorage(): void
    {
        $this->getTestDb();
        $keyInfo = Updater::generateDeployKey();

        $this->assertNotEmpty($keyInfo['public_key'], 'Public key must not be empty');
        $this->assertNotEmpty($keyInfo['fingerprint'], 'Fingerprint must not be empty');
        $this->assertStringContainsString('ssh-ed25519', $keyInfo['public_key'], 'Public key must be ssh-ed25519');
        $this->assertStringContainsString('SHA256:', $keyInfo['fingerprint'], 'Fingerprint must be SHA256 base64');

        $loadedInfo = Updater::getDeployKeyInfo();
        $this->assertTrue($loadedInfo['configured'], 'Deploy key must be marked as configured');
        $this->assertSame($keyInfo['fingerprint'], $loadedInfo['fingerprint'], 'Stored fingerprint must match generated');
    }

    public function testCandidateTagAntiDowngradeAndChannelLogic(): void
    {
        // 1. Downgrade check
        $resDown = Updater::checkCandidateTag('v1.0.0', '1.0.1', 'stable');
        $this->assertFalse($resDown['valid'], 'Candidate tag older than current version must be rejected');
        $this->assertSame('downgrade', $resDown['reason']);

        // 2. Same version check
        $resSame = Updater::checkCandidateTag('v1.0.1', '1.0.1', 'stable');
        $this->assertFalse($resSame['valid'], 'Candidate tag equal to current version must be rejected');
        $this->assertSame('same_version', $resSame['reason']);

        // 3. Prerelease on stable channel
        $resBetaOnStable = Updater::checkCandidateTag('v1.0.2-beta.1', '1.0.1', 'stable');
        $this->assertFalse($resBetaOnStable['valid'], 'Beta tags must be rejected on stable channel');
        $this->assertSame('channel_mismatch', $resBetaOnStable['reason']);

        // 4. Prerelease on beta channel
        $resBetaOnBeta = Updater::checkCandidateTag('v1.0.2-beta.1', '1.0.1', 'beta');
        $this->assertTrue($resBetaOnBeta['valid'], 'Beta tags must be accepted on beta channel');

        // 5. Higher stable version on stable channel
        $resNextStable = Updater::checkCandidateTag('v1.1.0', '1.0.1', 'stable');
        $this->assertTrue($resNextStable['valid'], 'Valid upgrade must be accepted');
    }

    public function testVerifyGitTagCryptographicValidation(): void
    {
        $this->getTestDb();

        // 1. Signature missing simulation
        Updater::$testVerifier = fn(string $tag) => [
            'valid' => false,
            'signer' => null,
            'error' => 'Tag signature missing',
        ];
        $res1 = Updater::verifyGitTag('v1.0.2');
        $this->assertFalse($res1['valid']);
        $this->assertSame('Tag signature missing', $res1['error']);

        // 2. Untrusted signer simulation
        Updater::$testVerifier = fn(string $tag) => [
            'valid' => false,
            'signer' => null,
            'error' => 'Signer key is not in allowed signers list',
        ];
        $res2 = Updater::verifyGitTag('v1.0.2');
        $this->assertFalse($res2['valid']);
        $this->assertSame('Signer key is not in allowed signers list', $res2['error']);

        // 3. Trusted primary signer simulation
        Updater::$testVerifier = fn(string $tag) => [
            'valid' => true,
            'signer' => 'primary',
            'error' => null,
        ];
        $res3 = Updater::verifyGitTag('v1.0.2');
        $this->assertTrue($res3['valid']);
        $this->assertSame('primary', $res3['signer']);

        Updater::$testVerifier = null;
    }

    public function testMaintenanceWindowEvaluation(): void
    {
        // Window 04:00 - 06:00
        $tIn = strtotime('2026-10-28 04:30:00');
        $tOut = strtotime('2026-10-28 14:00:00');
        $this->assertTrue(Updater::isInMaintenanceWindow('04:00-06:00', $tIn), '04:30 must be inside 04:00-06:00');
        $this->assertFalse(Updater::isInMaintenanceWindow('04:00-06:00', $tOut), '14:00 must be outside 04:00-06:00');

        // Overnight window: 23:00 - 02:00
        $tLateNight = strtotime('2026-10-28 23:45:00');
        $tEarlyMorning = strtotime('2026-10-28 01:15:00');
        $tDay = strtotime('2026-10-28 03:00:00');
        $this->assertTrue(Updater::isInMaintenanceWindow('23:00-02:00', $tLateNight), '23:45 must be inside 23:00-02:00');
        $this->assertTrue(Updater::isInMaintenanceWindow('23:00-02:00', $tEarlyMorning), '01:15 must be inside 23:00-02:00');
        $this->assertFalse(Updater::isInMaintenanceWindow('23:00-02:00', $tDay), '03:00 must be outside 23:00-02:00');
    }

    public function testSafeFileListValidationAndProtectedPaths(): void
    {
        // 1. Valid safe files
        $validRes = Updater::validateFileList(['app/src/Updater.php', 'public/index.php', 'views/dashboard.php']);
        $this->assertTrue($validRes['ok'], 'Normal files must be valid');

        // 2. Traversal Unix
        $traversalUnix = Updater::validateFileList(['app/../secret.txt']);
        $this->assertFalse($traversalUnix['ok']);
        $this->assertStringContainsString('path traversal', strtolower($traversalUnix['error']));

        // 3. Traversal Windows
        $traversalWin = Updater::validateFileList(['app\\..\\secret.txt']);
        $this->assertFalse($traversalWin['ok']);
        $this->assertStringContainsString('path traversal', strtolower($traversalWin['error']));

        // 4. Absolute path Unix
        $absUnix = Updater::validateFileList(['/etc/passwd']);
        $this->assertFalse($absUnix['ok']);
        $this->assertStringContainsString('path traversal', strtolower($absUnix['error']));

        // 5. Absolute path Windows
        $absWin = Updater::validateFileList(['C:\\Windows\\System32\\cmd.exe']);
        $this->assertFalse($absWin['ok']);
        $this->assertStringContainsString('path traversal', strtolower($absWin['error']));

        // 6. Protected file app/config.local.php
        $protConfig = Updater::validateFileList(['app/config.local.php']);
        $this->assertFalse($protConfig['ok']);
        $this->assertStringContainsString('protected path', strtolower($protConfig['error']));

        // 7. Protected file .env
        $protEnv = Updater::validateFileList(['.env']);
        $this->assertFalse($protEnv['ok']);
        $this->assertStringContainsString('protected path', strtolower($protEnv['error']));

        // 8. Protected path storage/*
        $protStorage = Updater::validateFileList(['storage/database.sqlite']);
        $this->assertFalse($protStorage['ok']);
        $this->assertStringContainsString('protected path', strtolower($protStorage['error']));

        // 9. Symlink detection
        $symlinkEntry = Updater::validateFileList([
            ['name' => 'symlink_test', 'is_symlink' => true]
        ]);
        $this->assertFalse($symlinkEntry['ok']);
        $this->assertStringContainsString('symlink', strtolower($symlinkEntry['error']));
    }

    public function testCredentialHealthTracking(): void
    {
        $this->getTestDb();

        // 1. Record ok
        Updater::recordCheckResult('ok');
        $health1 = Updater::checkCredentialHealth();
        $this->assertSame('ok', $health1['status']);

        // 2. Record auth_failed
        Updater::recordCheckResult('auth_failed', 'Deploy key rejected by GitHub');
        $health2 = Updater::checkCredentialHealth();
        $this->assertSame('auth_failed', $health2['status']);
        $this->assertStringContainsString('Deploy key rejected', $health2['last_error']);

        // 3. Record verify_failed
        Updater::recordCheckResult('verify_failed', 'Signature key not recognized');
        $health3 = Updater::checkCredentialHealth();
        $this->assertSame('verify_failed', $health3['status']);
        $this->assertStringContainsString('Signature key not recognized', $health3['last_error']);
    }

    public function testPublicStatusMasksDetailsForCustomerAdmin(): void
    {
        $this->getTestDb();

        $statusAdmin = Updater::publicStatus(['role' => 'admin']);
        $this->assertTrue(isset($statusAdmin['current_version']));
        $this->assertTrue(isset($statusAdmin['last_check_status']));
        $this->assertFalse(isset($statusAdmin['deploy_key']));

        $statusSistem = Updater::publicStatus(['role' => 'sistem']);
        $this->assertTrue(isset($statusSistem['current_version']));
        $this->assertTrue(isset($statusSistem['deploy_key']));
    }
}
