<?php
declare(strict_types=1);

namespace Tests;

use M2\Config;
use M2\Events;
use M2\NotificationChannel;
use M2\Status;
use PHPUnit\Framework\TestCase;

final class EventsAndMetricsTest extends TestCase
{
    private string $fixturesDir;

    public function __construct()
    {
        $this->fixturesDir = __DIR__ . '/fixtures';
    }

    public function testPureParserFreeBsdSysctl(): void
    {
        $content = (string) file_get_contents($this->fixturesDir . '/freebsd_sysctl.txt');
        $lines = preg_split('/\R/', $content) ?: [];
        $sys = Status::parseFreeBsdSysctl($lines);

        $this->assertSame('4', $sys['hw.ncpu']);
        $this->assertSame('8589934592', $sys['hw.physmem']);
        $this->assertSame('4096', $sys['hw.pagesize']);

        $load = Status::parseLoadavg($sys['vm.loadavg']);
        $this->assertNotNull($load);
        $this->assertSame(0.45, $load[0]);
        $this->assertSame(0.52, $load[1]);
        $this->assertSame(0.60, $load[2]);
    }

    public function testPureParserFreeBsdDf(): void
    {
        $content = (string) file_get_contents($this->fixturesDir . '/freebsd_df.txt');
        $lines = array_filter(preg_split('/\R/', $content) ?: []);
        $dfLine = end($lines);
        $df = Status::parseDf($dfLine);

        $this->assertNotNull($df);
        $this->assertSame(51606144 * 1024, $df['total']);
        $this->assertSame(8256980 * 1024, $df['used']);
        $this->assertSame(39220672 * 1024, $df['free']);
        $this->assertSame('/', $df['mount']);
        $this->assertTrue($df['pct'] >= 16.0 && $df['pct'] <= 18.0);
    }

    public function testPureParserFreeBsdSwapinfo(): void
    {
        $content = (string) file_get_contents($this->fixturesDir . '/freebsd_swapinfo.txt');
        $lines = preg_split('/\R/', $content) ?: [];
        $swap = Status::parseSwapinfo($lines);

        $this->assertNotNull($swap);
        $this->assertSame(4194304 * 1024, $swap['total']);
        $this->assertSame(0, $swap['used']);
        $this->assertSame(4194304 * 1024, $swap['free']);
        $this->assertSame(0.0, $swap['pct']);
    }

    public function testPureParserFreeBsdNetstat(): void
    {
        $content = (string) file_get_contents($this->fixturesDir . '/freebsd_netstat.txt');
        $lines = preg_split('/\R/', $content) ?: [];
        $net = Status::parseNetstat($lines);

        $this->assertTrue(isset($net['em0']));
        $this->assertSame(128000000, $net['em0']['rx_bytes']);
        $this->assertSame(96000000, $net['em0']['tx_bytes']);
        // loopback should be skipped
        $this->assertFalse(isset($net['lo0']));
    }

    public function testPureParserFreeBsdPsAndEtime(): void
    {
        $content = (string) file_get_contents($this->fixturesDir . '/freebsd_ps.txt');
        $lines = preg_split('/\R/', $content) ?: [];
        $ps = Status::parsePs($lines);

        $this->assertTrue(isset($ps[1234]));
        $this->assertSame(1.5, $ps[1234]['cpu']);
        $this->assertSame(245760, $ps[1234]['rss_kb']);
        $this->assertSame(3600 + 45 * 60 + 10, $ps[1234]['uptime']);

        // Check 10 days formatting: 10-04:20:15
        $this->assertTrue(isset($ps[1]));
        $this->assertSame(10 * 86400 + 4 * 3600 + 20 * 60 + 15, $ps[1]['uptime']);
    }

    public function testPureParserFreeBsdSockstat(): void
    {
        $content = (string) file_get_contents($this->fixturesDir . '/freebsd_sockstat.txt');
        $lines = preg_split('/\R/', $content) ?: [];
        $ports = Status::parsePorts($lines);

        $this->assertTrue(isset($ports[11002]));
        $this->assertSame(1234, $ports[11002]['pid']);
        $this->assertSame('auth', $ports[11002]['comm']);

        $this->assertTrue(isset($ports[13000]));
        $this->assertSame(1236, $ports[13000]['pid']);
        $this->assertSame('game', $ports[13000]['comm']);
    }

    public function testPureParserLinuxDf(): void
    {
        $content = (string) file_get_contents($this->fixturesDir . '/linux_df.txt');
        $lines = array_filter(preg_split('/\R/', $content) ?: []);
        $dfLine = end($lines);
        $df = Status::parseDf($dfLine);

        $this->assertNotNull($df);
        $this->assertSame(51474020 * 1024, $df['total']);
        $this->assertSame(15442200 * 1024, $df['used']);
        $this->assertSame(33415440 * 1024, $df['free']);
        $this->assertSame('/', $df['mount']);
        $this->assertTrue($df['pct'] >= 29.0 && $df['pct'] <= 31.0);
    }

    public function testPureParserLinuxMeminfo(): void
    {
        $content = (string) file_get_contents($this->fixturesDir . '/linux_proc_meminfo.txt');
        $lines = preg_split('/\R/', $content) ?: [];
        $mem = Status::parseProcMeminfo($lines);

        $this->assertSame(8192000 * 1024, $mem['mem_total']);
        $this->assertSame((8192000 - 4096000) * 1024, $mem['mem_used']);
        $this->assertSame(2097152 * 1024, $mem['swap_total']);
        $this->assertSame(0, $mem['swap_used']);
    }

    public function testPureParserLinuxNetDev(): void
    {
        $content = (string) file_get_contents($this->fixturesDir . '/linux_proc_net_dev.txt');
        $lines = preg_split('/\R/', $content) ?: [];
        $net = Status::parseProcNetDev($lines);

        $this->assertTrue(isset($net['eth0']));
        $this->assertSame(64000000, $net['eth0']['rx_bytes']);
        $this->assertSame(48000000, $net['eth0']['tx_bytes']);
        $this->assertFalse(isset($net['lo']));
    }

    public function testMetricThresholdEvaluationTriggersEvents(): void
    {
        $mockStatus = [
            'summary' => ['state' => 'partial'],
            'services' => [
                ['name' => 'auth', 'status' => 'stopped', 'path' => '/cores/auth'],
                ['name' => 'ch1_core1', 'status' => 'running', 'path' => '/cores/ch1'],
            ],
            'metrics' => [
                'cpu_pct' => 95.5,
                'mem_total' => 1000000000,
                'mem_used' => 950000000, // 95%
                'disk' => [
                    'total' => 1000000000,
                    'used' => 900000000, // 90%
                    'mount' => '/usr/home',
                ],
            ],
        ];

        $events = Events::evaluateMetrics($mockStatus);
        $this->assertTrue(count($events) >= 4);

        $types = array_column($events, 'type');
        $this->assertTrue(in_array(Events::TYPE_SERVICE_DOWN, $types, true));
        $this->assertTrue(in_array(Events::TYPE_CPU_THRESHOLD, $types, true));
        $this->assertTrue(in_array(Events::TYPE_RAM_THRESHOLD, $types, true));
        $this->assertTrue(in_array(Events::TYPE_DISK_THRESHOLD, $types, true));
    }

    public function testFlappingProtectionElevatesSeverity(): void
    {
        $type = 'test_flapping_type';
        $source = 'test_core_' . time();

        $trackerFile = Config::storage('tmp/flapping_tracker.json');
        @unlink($trackerFile);

        // Record 1st event
        $ev1 = Events::record($type, Events::SEV_INFO, $source, 'First flip');
        $this->assertFalse($ev1['meta']['flapping'] ?? false);

        // Record 2nd event
        $ev2 = Events::record($type, Events::SEV_INFO, $source, 'Second flip');
        $this->assertFalse($ev2['meta']['flapping'] ?? false);

        // Record 3rd event (hits threshold -> flapping activated)
        $ev3 = Events::record($type, Events::SEV_INFO, $source, 'Third flip');
        $this->assertTrue($ev3['meta']['flapping'] ?? false);
        $this->assertSame(Events::SEV_CRITICAL, $ev3['severity']);
        $this->assertStringContainsString('FLAPPING', $ev3['message']);

        @unlink($trackerFile);
    }

    public function testStaleMetricsDetection(): void
    {
        $cacheFile = Config::storage('tmp/server_metrics_cache.json');
        @unlink($cacheFile);

        // No cache -> stale true
        $res = Status::cached(null, false);
        $this->assertTrue($res['stale']);
        $this->assertNotNull($res['stale_reason']);

        // Fresh cache (10s old) -> stale false
        $fresh = [
            'checked_at' => time() - 10,
            'method' => 'port',
            'services' => [],
            'summary' => ['state' => 'running', 'running' => 1, 'total' => 1],
            'metrics' => ['cpu_pct' => 12.0],
        ];
        file_put_contents($cacheFile, json_encode($fresh));
        $resFresh = Status::cached(null, false);
        $this->assertFalse($resFresh['stale']);
        $this->assertSame(10, $resFresh['age_seconds']);

        // Stale cache (200s old > 90s TTL) -> stale true
        $stale = [
            'checked_at' => time() - 200,
            'method' => 'port',
            'services' => [],
            'summary' => ['state' => 'running', 'running' => 1, 'total' => 1],
            'metrics' => ['cpu_pct' => 12.0],
        ];
        file_put_contents($cacheFile, json_encode($stale));
        $resStale = Status::cached(null, false);
        $this->assertTrue($resStale['stale']);
        $this->assertTrue(str_contains($resStale['stale_reason'], 'saniyedir güncellenmedi'));

        @unlink($cacheFile);
    }

    public function testNotificationChannelInterface(): void
    {
        $channels = Events::listChannels();
        $this->assertTrue(isset($channels['panel']));
        $this->assertTrue($channels['panel']['available']);

        // Any external channels not configured must not be shown as available
        $this->assertFalse(isset($channels['telegram']));
        $this->assertFalse(isset($channels['discord']));

        // Custom dummy channel registration test
        $dummy = new class implements NotificationChannel {
            public function id(): string { return 'mock_chan'; }
            public function title(): string { return 'Mock Channel'; }
            public function isAvailable(): bool { return false; }
            public function send(array $event): bool { return false; }
        };

        Events::registerChannel($dummy);
        $updated = Events::listChannels();
        $this->assertTrue(isset($updated['mock_chan']));
        $this->assertFalse($updated['mock_chan']['available']);
    }

    public function testMonitoringCommandsAllowlistSafety(): void
    {
        // Verify Status::collect command templates are free of unquoted user input
        $ref = new \ReflectionClass(Status::class);
        $file = (string) $ref->getFileName();
        $code = (string) file_get_contents($file);

        // Must use Ssh quoting for profile paths and root
        $this->assertTrue(str_contains($code, 'Ssh::class') && str_contains($code, "'q'"));

        // Must not contain raw $_GET or $_POST in Status or Events
        $this->assertStringNotContainsString('$_GET', $code);
        $this->assertStringNotContainsString('$_POST', $code);
        $this->assertStringNotContainsString('$_REQUEST', $code);
    }
}
