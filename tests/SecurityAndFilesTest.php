<?php
declare(strict_types=1);

namespace Tests;

use M2\Files;
use M2\Http\ApiError;
use M2\Operations;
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

    public function testBuildDeployScriptUsesSecureChmod755Not777(): void
    {
        $buildSrc = (string) file_get_contents(dirname(__DIR__) . '/app/src/Build.php');
        $this->assertStringNotContainsString('chmod 777', $buildSrc, 'Build deploy script must use chmod 755 instead of 777');
        $this->assertStringContainsString('chmod 755', $buildSrc, 'Build deploy script must use chmod 755');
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
}
