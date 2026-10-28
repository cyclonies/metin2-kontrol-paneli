<?php
declare(strict_types=1);

namespace Tests;

use M2\Control;
use M2\Users;
use PHPUnit\Framework\TestCase;

final class ServiceAndChannelHealthTest extends TestCase
{
    public function testThreeLayersHealthyState(): void
    {
        $core = [
            'name' => 'ch1_core1',
            'path' => '/usr/game/cores/ch1',
            'port' => 13010,
            'bin' => 'game',
            'kind' => 'game',
        ];
        $procInfo = [
            'pid' => 1236,
            'cpu' => 2.4,
            'rss_kb' => 512000,
            'uptime' => 7200,
        ];
        $listeningPorts = [
            13010 => ['pid' => 1236, 'comm' => 'game'],
        ];
        $crashes = [];
        $syserr = "SYSERR: normal log info without errors";

        $eval = Control::evaluateThreeLayers($core, $procInfo, $listeningPorts, $crashes, $syserr);

        $this->assertTrue($eval['process']['alive']);
        $this->assertSame(1236, $eval['process']['pid']);
        $this->assertTrue($eval['port']['listening']);
        $this->assertSame(13010, $eval['port']['port']);
        $this->assertSame('healthy', $eval['app']['status']);
        $this->assertFalse($eval['app']['has_crash']);
        $this->assertFalse($eval['app']['syserr_errors']);
        $this->assertSame('healthy', $eval['overall']);
    }

    public function testThreeLayersStoppedState(): void
    {
        $core = [
            'name' => 'auth',
            'path' => '/usr/game/cores/auth',
            'port' => 11002,
            'bin' => 'auth',
            'kind' => 'auth',
        ];
        $procInfo = null;
        $listeningPorts = [];
        $crashes = [];

        $eval = Control::evaluateThreeLayers($core, $procInfo, $listeningPorts, $crashes);

        $this->assertFalse($eval['process']['alive']);
        $this->assertNull($eval['process']['pid']);
        $this->assertFalse($eval['port']['listening']);
        $this->assertSame('stopped', $eval['overall']);
    }

    public function testThreeLayersDesyncStateProcessAlivePortClosed(): void
    {
        // Process is running (e.g. deadlock or freeze during startup), but port is not listening
        $core = [
            'name' => 'ch1_core2',
            'path' => '/usr/game/cores/ch1_core2',
            'port' => 13011,
            'bin' => 'game',
            'kind' => 'game',
        ];
        $procInfo = [
            'pid' => 5555,
            'cpu' => 0.0,
            'rss_kb' => 100000,
            'uptime' => 30,
        ];
        $listeningPorts = []; // Port 13011 is not open!

        $eval = Control::evaluateThreeLayers($core, $procInfo, $listeningPorts, []);

        $this->assertTrue($eval['process']['alive']);
        $this->assertFalse($eval['port']['listening']);
        $this->assertSame('desync', $eval['overall']);
    }

    public function testThreeLayersDegradedStateDueToRecentCrash(): void
    {
        $core = [
            'name' => 'ch2_core1',
            'path' => '/usr/game/cores/ch2',
            'port' => 13020,
            'bin' => 'game',
            'kind' => 'game',
        ];
        $procInfo = [
            'pid' => 9999,
            'cpu' => 1.2,
            'rss_kb' => 450000,
            'uptime' => 120,
        ];
        $listeningPorts = [
            13020 => ['pid' => 9999, 'comm' => 'game'],
        ];
        // Crash happened 1 hour ago
        $crashes = [
            [
                'path' => '/usr/game/cores/ch2/game.core',
                'size' => 104857600,
                'mtime' => time() - 3600,
            ],
        ];

        $eval = Control::evaluateThreeLayers($core, $procInfo, $listeningPorts, $crashes);

        $this->assertTrue($eval['process']['alive']);
        $this->assertTrue($eval['port']['listening']);
        $this->assertTrue($eval['app']['has_crash']);
        $this->assertSame('critical', $eval['app']['status']);
        $this->assertSame('degraded', $eval['overall']);
    }

    public function testThreeLayersDegradedStateDueToSyserrFatalError(): void
    {
        $core = [
            'name' => 'db',
            'path' => '/usr/game/cores/db',
            'port' => 15000,
            'bin' => 'db',
            'kind' => 'db',
        ];
        $procInfo = [
            'pid' => 1111,
            'cpu' => 0.5,
            'rss_kb' => 250000,
            'uptime' => 1800,
        ];
        $listeningPorts = [
            15000 => ['pid' => 1111, 'comm' => 'db'],
        ];
        $syserr = "SYSERR: Oct 28 03:00:00 :: Fatal error: table player_index corrupted\nSYSERR: aborting";

        $eval = Control::evaluateThreeLayers($core, $procInfo, $listeningPorts, [], $syserr);

        $this->assertTrue($eval['process']['alive']);
        $this->assertTrue($eval['port']['listening']);
        $this->assertTrue($eval['app']['syserr_errors']);
        $this->assertSame('degraded', $eval['app']['status']);
        $this->assertSame('degraded', $eval['overall']);
    }

    public function testAnalyzeDependenciesBlocksStartWhenDbDown(): void
    {
        $services = [
            ['name' => 'db', 'status' => 'stopped', 'kind' => 'db'],
            ['name' => 'auth', 'status' => 'stopped', 'kind' => 'auth'],
            ['name' => 'ch1_core1', 'status' => 'stopped', 'kind' => 'game'],
        ];

        $dep = Control::analyzeDependencies($services, 'ch1_core1', 'start');
        $this->assertFalse($dep['can_proceed']);
        $this->assertTrue($dep['blocking']);
        $this->assertStringContainsString('DB', $dep['warning']);
    }

    public function testAnalyzeDependenciesAllowsStartWhenDbRunning(): void
    {
        $services = [
            ['name' => 'db', 'status' => 'running', 'kind' => 'db'],
            ['name' => 'auth', 'status' => 'running', 'kind' => 'auth'],
            ['name' => 'ch1_core1', 'status' => 'stopped', 'kind' => 'game'],
        ];

        $dep = Control::analyzeDependencies($services, 'ch1_core1', 'start');
        $this->assertTrue($dep['can_proceed']);
        $this->assertFalse($dep['blocking']);
        $this->assertNull($dep['warning']);
    }

    public function testAnalyzeDependenciesWarnsWhenStoppingDbWithActiveChannels(): void
    {
        $services = [
            ['name' => 'db', 'status' => 'running', 'kind' => 'db'],
            ['name' => 'auth', 'status' => 'running', 'kind' => 'auth'],
            ['name' => 'ch1_core1', 'status' => 'running', 'kind' => 'game'],
        ];

        $dep = Control::analyzeDependencies($services, 'db', 'stop');
        $this->assertNotNull($dep['warning']);
        $this->assertStringContainsString('durdurulursa', $dep['warning']);
    }

    public function testRoutePermissionsForHealthMapAndServiceCard(): void
    {
        $adminPerms = Users::perms('admin');
        $operatorPerms = Users::perms('operator');
        $viewerPerms = Users::perms('viewer');

        // dashboard perm is shared across admin, operator, and viewer
        $this->assertTrue(in_array('dashboard', $adminPerms, true));
        $this->assertTrue(in_array('dashboard', $operatorPerms, true));
        $this->assertTrue(in_array('dashboard', $viewerPerms, true));

        // server.control perm is allowed for admin and operator, but not viewer
        $this->assertTrue(in_array('server.control', $adminPerms, true));
        $this->assertTrue(in_array('server.control', $operatorPerms, true));
        $this->assertFalse(in_array('server.control', $viewerPerms, true));
    }
}
