<?php
declare(strict_types=1);

namespace Tests;

use M2\Build;
use M2\Files;
use M2\Http\ApiError;
use M2\Operations;
use M2\Settings;
use PHPUnit\Framework\TestCase;

final class SecurityAndFilesTest extends TestCase
{
    public function testSensitivePatternsDetection(): void
    {
        $this->assertTrue(Files::isSensitive('conf.txt'));
        $this->assertTrue(Files::isSensitive('/usr/game/main/srv1/conf.txt'));
        $this->assertTrue(Files::isSensitive('CONFIG'));
        $this->assertTrue(Files::isSensitive('/usr/game/ch1/core1/CONFIG'));
        $this->assertTrue(Files::isSensitive('my.conf'));
        $this->assertTrue(Files::isSensitive('.my.cnf'));
        $this->assertTrue(Files::isSensitive('.m2panel-my.cnf'));
        $this->assertTrue(Files::isSensitive('password.txt'));
        $this->assertTrue(Files::isSensitive('server.key'));
        $this->assertTrue(Files::isSensitive('id_rsa'));
        $this->assertTrue(Files::isSensitive('.env'));
        $this->assertTrue(Files::isSensitive('/etc/master.passwd'));
        $this->assertTrue(Files::isSensitive('/root/secret'));

        // Normal files should not be marked sensitive
        $this->assertFalse(Files::isSensitive('start.sh'));
        $this->assertFalse(Files::isSensitive('item_proto.txt'));
        $this->assertFalse(Files::isSensitive('quest_list'));
        $this->assertFalse(Files::isSensitive('game.cpp'));
    }

    public function testNormalizeDiffPathInsideRoot(): void
    {
        $root = '/usr/game';
        $norm = Operations::normalizeDiffPath('main/srv1/CONFIG', $root);
        $this->assertSame('/usr/game/main/srv1/CONFIG', $norm);

        $normAbs = Operations::normalizeDiffPath('/usr/game/main/srv1/CONFIG', $root);
        $this->assertSame('/usr/game/main/srv1/CONFIG', $normAbs);
    }

    public function testNormalizeDiffPathRejectsTraversal(): void
    {
        $root = '/usr/game';
        $this->expectException(ApiError::class);
        Operations::normalizeDiffPath('../../../etc/passwd', $root);
    }

    public function testNormalizeDiffPathRejectsDifferentRootPrefix(): void
    {
        $root = '/usr/game';
        $this->expectException(ApiError::class);
        Operations::normalizeDiffPath('/usr/game_other/file.txt', $root);
    }

    public function testBuildDeployScriptPreservesDefaultChmod777AndSupportsSafePerms(): void
    {
        // 1. deploy_safe_perms setting must exist and default to false
        $this->assertArrayHasKey('deploy_safe_perms', Settings::DEFAULTS);
        $this->assertFalse(Settings::DEFAULTS['deploy_safe_perms'], 'deploy_safe_perms must default to false');

        $sampleTargets = [
            [
                'real' => '/usr/game/share/bin/game',
                'links' => ['/usr/game/cores/channel1/game', '/usr/game/cores/game99/game'],
                'services' => ['ch1_core1', 'game99']
            ]
        ];

        // 2. Default script (safePerms = false) MUST use chmod 777 as required by Metin2 server operation
        $defaultScript = Build::generateDeployScript('/tmp/game_build', $sampleTargets, false);
        $this->assertStringContainsString('chmod 777 "$real.new"', $defaultScript, 'Default deploy script must use chmod 777 for target binary');
        $this->assertStringContainsString("chmod 777 '/usr/game/cores/channel1/game' '/usr/game/cores/game99/game'", $defaultScript, 'Default deploy script must use chmod 777 for symlinks');
        $this->assertStringNotContainsString('chmod 755', $defaultScript, 'Default deploy script must not contain chmod 755');

        // 3. When deploy_safe_perms is explicitly enabled, it must use chmod 755
        $safeScript = Build::generateDeployScript('/tmp/game_build', $sampleTargets, true);
        $this->assertStringContainsString('chmod 755 "$real.new"', $safeScript, 'Safe deploy script must use chmod 755 for target binary');
        $this->assertStringContainsString("chmod 755 '/usr/game/cores/channel1/game' '/usr/game/cores/game99/game'", $safeScript, 'Safe deploy script must use chmod 755 for symlinks');
        $this->assertStringNotContainsString('chmod 777', $safeScript, 'Safe deploy script must not contain chmod 777');

        // 4. Source file inspection: ensure chmod 777 is present and not removed
        $buildSrc = (string) file_get_contents(dirname(__DIR__) . '/app/src/Build.php');
        $this->assertStringContainsString('chmod $perm', $buildSrc, 'Build deploy script must use dynamic perm based on deploy_safe_perms');
        $this->assertStringContainsString("'755' : '777'", $buildSrc, 'Build deploy script must choose 755 only when safe perms enabled, else 777');
    }

    public function testReleasePackageExcludesSensitiveFilesAndLocalDatabases(): void
    {
        $releaseYml = (string) file_get_contents(dirname(__DIR__) . '/.github/workflows/release.yml');
        $this->assertStringContainsString('storage/app.key', $releaseYml);
        $this->assertStringContainsString('storage/*.key', $releaseYml);
        $this->assertStringContainsString('app/config.local.php', $releaseYml);
        $this->assertStringContainsString('.env*', $releaseYml);
        $this->assertStringContainsString('*.git*', $releaseYml);
        $this->assertStringContainsString('storage/sessions/*', $releaseYml);
        $this->assertStringContainsString('storage/logs/*', $releaseYml);
        $this->assertStringContainsString('storage/*.sqlite*', $releaseYml);
        $this->assertStringContainsString('storage/*.db*', $releaseYml);
        $this->assertStringContainsString('storage/installed.lock', $releaseYml);

        $gitIgnore = (string) file_get_contents(dirname(__DIR__) . '/.gitignore');
        $this->assertStringContainsString('.env', $gitIgnore);
        $this->assertStringContainsString('app/config.local.php', $gitIgnore);
        $this->assertStringContainsString('storage/app.key', $gitIgnore);
        $this->assertStringContainsString('storage/*.key', $gitIgnore);
        $this->assertStringContainsString('storage/*.sqlite*', $gitIgnore);
        $this->assertStringContainsString('storage/*.db*', $gitIgnore);
    }

    public function testWatchdogToggleRouteCallsSettingsSetWithArray(): void
    {
        $apiSrc = (string) file_get_contents(dirname(__DIR__) . '/app/src/Api.php');
        $this->assertStringContainsString("Settings::set(['watchdog_enabled' =>", $apiSrc, 'Watchdog toggle route must pass array to Settings::set');
    }

    public function testNoForbiddenLegacyReferencesInApp(): void
    {
        $appFiles = glob(dirname(__DIR__) . '/app/src/*.php') ?: [];
        foreach ($appFiles as $file) {
            $content = (string) file_get_contents($file);
            $this->assertDoesNotMatchRegularExpression('/\b(onur|ergat|erğat|turkmmo|KEY_FP|release\.sig)\b/ui', $content, "Legacy reference found in $file");
        }
    }

    public function testNoBackdoorResetFlagInIndex(): void
    {
        $indexSrc = (string) file_get_contents(dirname(__DIR__) . '/index.php');
        $this->assertStringNotContainsString('reset_cyclonies.flag', $indexSrc, 'Backdoor reset flag must not exist in index.php');
        $this->assertStringNotContainsString('33530362a', $indexSrc, 'Hardcoded password must not exist in index.php');
        $this->assertFalse(file_exists(dirname(__DIR__) . '/storage/reset_cyclonies.flag'), 'reset_cyclonies.flag file must not exist');
    }
}
