<?php
declare(strict_types=1);

namespace Tests;

use M2\Http\ApiError;
use M2\Operations;
use M2\Users;
use PHPUnit\Framework\TestCase;

final class BackupAndRestoreTest extends TestCase
{
    public function testValidateArchiveListingValid(): void
    {
        $tarOutput = "drwxr-xr-x root/wheel 0 2026-10-28 01:00 main/\n"
            . "-rwxr-xr-x root/wheel 12500000 2026-10-28 01:00 main/srv1/game\n"
            . "-rwxr-xr-x root/wheel 8500000 2026-10-28 01:00 main/srv1/db\n"
            . "drwxr-xr-x root/wheel 0 2026-10-28 01:00 main/share/\n";

        $res = Operations::validateArchiveListing($tarOutput, ['game', 'db', 'share']);
        $this->assertTrue($res['valid']);
        $this->assertNull($res['error']);
        $this->assertSame(4, $res['files_count']);
        $this->assertCount(0, $res['missing']);
    }

    public function testValidateArchiveListingCorruptedOrEmpty(): void
    {
        $res = Operations::validateArchiveListing("", ['game']);
        $this->assertFalse($res['valid']);
        $this->assertNotNull($res['error']);

        $res2 = Operations::validateArchiveListing("   \n\n  ", ['game']);
        $this->assertFalse($res2['valid']);
    }

    public function testValidateArchiveListingMissingExpectedFiles(): void
    {
        $tarOutput = "main/srv1/auth\nmain/share/locale\n";
        $res = Operations::validateArchiveListing($tarOutput, ['game', 'db']);
        $this->assertFalse($res['valid']);
        $this->assertCount(2, $res['missing']);
        $this->assertTrue(in_array('game', $res['missing'], true));
        $this->assertTrue(in_array('db', $res['missing'], true));
    }

    public function testValidateSqlDumpContentValid(): void
    {
        $sqlSnippet = "-- MySQL dump\n"
            . "CREATE TABLE `player` (\n  `id` int(11) NOT NULL,\n  `name` varchar(32) NOT NULL\n);\n"
            . "INSERT INTO `player` VALUES (1, 'TestChar');\n"
            . "CREATE TABLE `item` (\n  `id` int(11) NOT NULL\n);\n";

        $res = Operations::validateSqlDumpContent($sqlSnippet, ['CREATE TABLE', 'INSERT INTO']);
        $this->assertTrue($res['valid']);
        $this->assertNull($res['error']);
        $this->assertCount(2, $res['tables']);
        $this->assertTrue(in_array('player', $res['tables'], true));
        $this->assertTrue(in_array('item', $res['tables'], true));
    }

    public function testValidateSqlDumpContentMissingTableOrEmpty(): void
    {
        $resEmpty = Operations::validateSqlDumpContent("");
        $this->assertFalse($resEmpty['valid']);

        $resNoTables = Operations::validateSqlDumpContent("-- Just comments\nSELECT 1;");
        $this->assertFalse($resNoTables['valid']);
        $this->assertCount(0, $resNoTables['tables']);
    }

    public function testIsSafeRestoreDatabaseNameOnlyAllowsM2RestoreTestPrefix(): void
    {
        // Allowed isolated test databases
        $this->assertTrue(Operations::isSafeRestoreDatabaseName('m2restore_test_1793148000'));
        $this->assertTrue(Operations::isSafeRestoreDatabaseName('m2restore_test_sandbox_1'));
        $this->assertTrue(Operations::isSafeRestoreDatabaseName('m2restore_test_abc123'));

        // Prohibited production databases or malicious strings
        $this->assertFalse(Operations::isSafeRestoreDatabaseName('player'));
        $this->assertFalse(Operations::isSafeRestoreDatabaseName('account'));
        $this->assertFalse(Operations::isSafeRestoreDatabaseName('common'));
        $this->assertFalse(Operations::isSafeRestoreDatabaseName('m2control'));
        $this->assertFalse(Operations::isSafeRestoreDatabaseName('mysql'));
        $this->assertFalse(Operations::isSafeRestoreDatabaseName('m2restore_test_; DROP DATABASE player;'));
        $this->assertFalse(Operations::isSafeRestoreDatabaseName('../m2restore_test_123'));
        $this->assertFalse(Operations::isSafeRestoreDatabaseName(''));
    }

    public function testIsAllowedRetentionDirectoryOnlyAllowsProfileBackupAndVarBackups(): void
    {
        $profileBackup = '/usr/game/backup';

        // Allowed directories
        $this->assertTrue(Operations::isAllowedRetentionDirectory('/usr/game/backup', $profileBackup));
        $this->assertTrue(Operations::isAllowedRetentionDirectory('/usr/game/backup/daily', $profileBackup));
        $this->assertTrue(Operations::isAllowedRetentionDirectory('/var/backups/m2panel-20261028', $profileBackup));

        // Prohibited system or parent directories
        $this->assertFalse(Operations::isAllowedRetentionDirectory('/', $profileBackup));
        $this->assertFalse(Operations::isAllowedRetentionDirectory('/var', $profileBackup));
        $this->assertFalse(Operations::isAllowedRetentionDirectory('/var/backups', $profileBackup));
        $this->assertFalse(Operations::isAllowedRetentionDirectory('/usr', $profileBackup));
        $this->assertFalse(Operations::isAllowedRetentionDirectory('/usr/game', $profileBackup));
        $this->assertFalse(Operations::isAllowedRetentionDirectory('/etc', $profileBackup));
        $this->assertFalse(Operations::isAllowedRetentionDirectory('/root', $profileBackup));
    }

    public function testCheckDiskSpaceSufficient(): void
    {
        // 100MB backup -> requires 300MB
        $backupSize = 100 * 1024 * 1024;

        // 300MB available -> pass
        $this->assertTrue(Operations::checkDiskSpaceSufficient(300 * 1024 * 1024, $backupSize, 3));

        // 500MB available -> pass
        $this->assertTrue(Operations::checkDiskSpaceSufficient(500 * 1024 * 1024, $backupSize, 3));

        // 299MB available -> fail
        $this->assertFalse(Operations::checkDiskSpaceSufficient(299 * 1024 * 1024, $backupSize, 3));

        // 50MB available -> fail
        $this->assertFalse(Operations::checkDiskSpaceSufficient(50 * 1024 * 1024, $backupSize, 3));
    }

    public function testBackupPermissionsRequireSettingsManage(): void
    {
        $adminPerms = Users::perms('admin');
        $operatorPerms = Users::perms('operator');
        $viewerPerms = Users::perms('viewer');

        // Only admin has settings.manage; operator and viewer must be forbidden
        $this->assertTrue(in_array('settings.manage', $adminPerms, true));
        $this->assertFalse(in_array('settings.manage', $operatorPerms, true));
        $this->assertFalse(in_array('settings.manage', $viewerPerms, true));
    }
}
