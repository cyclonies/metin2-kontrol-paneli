<?php
declare(strict_types=1);

namespace Tests;

use M2\Db;
use M2\DiskHealth;
use M2\Events;
use M2\Settings;
use PHPUnit\Framework\TestCase;

final class Faz6Test extends TestCase
{
    private static ?\PDO $sqlitePdo = null;

    private function getTestDb(): \PDO
    {
        self::requireExtension('pdo_sqlite');
        if (self::$sqlitePdo === null) {
            $pdo = new \PDO('sqlite::memory:');
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);

            $pdo->exec('CREATE TABLE IF NOT EXISTS settings (
                name TEXT PRIMARY KEY,
                value TEXT NOT NULL
            )');

            $pdo->exec('CREATE TABLE IF NOT EXISTS events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                type TEXT NOT NULL,
                severity TEXT NOT NULL,
                source TEXT NOT NULL,
                message TEXT NOT NULL,
                threshold_val TEXT NULL,
                current_val TEXT NULL,
                first_seen_at INTEGER NOT NULL,
                last_seen_at INTEGER NOT NULL,
                repeat_count INTEGER NOT NULL DEFAULT 1,
                status TEXT NOT NULL DEFAULT "open",
                resolved_at INTEGER NULL,
                meta TEXT NULL,
                created_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL
            )');

            self::$sqlitePdo = $pdo;
        }

        Db::use(self::$sqlitePdo);
        return self::$sqlitePdo;
    }

    private function resetDb(): void
    {
        $pdo = $this->getTestDb();
        $pdo->exec('DELETE FROM events');
        $pdo->exec('DELETE FROM settings');
    }

    public function testHealthyZpoolAndZfsParsing(): void
    {
        $zpoolListRaw = "zroot\t200G\t45G\t155G\t12%\t22%\t1.00x\tONLINE\t-\n";
        $pools = DiskHealth::parseZpoolList($zpoolListRaw);

        $this->assertCount(1, $pools);
        $this->assertSame('zroot', $pools[0]['name']);
        $this->assertSame('200G', $pools[0]['size']);
        $this->assertSame('45G', $pools[0]['alloc']);
        $this->assertSame(22, $pools[0]['cap_pct']);
        $this->assertSame('ONLINE', $pools[0]['health']);
        $this->assertTrue($pools[0]['is_healthy']);

        $zpoolStatusRaw = "all pools are healthy\n";
        $stat = DiskHealth::parseZpoolStatus($zpoolStatusRaw);
        $this->assertTrue($stat['healthy']);

        $zfsListRaw = "zroot/game\t15G\t135G\t/usr/game\nzroot/var\t10G\t140G\t/var\n";
        $datasets = DiskHealth::parseZfsList($zfsListRaw);
        $this->assertCount(2, $datasets);
        $this->assertSame('/usr/game', $datasets[0]['mountpoint']);
    }

    public function testDegradedZpoolDetection(): void
    {
        $this->resetDb();

        $degradedStatusRaw = <<<TXT
  pool: zroot
 state: DEGRADED
status: One or more devices has experienced an unrecoverable error.
action: Replace the device using 'zpool replace'.
  scan: scrub repaired 0B in 00:15:20 with 0 errors
config:

	NAME        STATE     READ WRITE CKSUM
	zroot       DEGRADED     0     0     0
	  mirror-0  DEGRADED     0     0     0
	    ada0p3  ONLINE       0     0     0
	    ada1p3  FAULTED     15     2     0  too many errors

errors: No known data errors
TXT;

        $stat = DiskHealth::parseZpoolStatus($degradedStatusRaw);
        $this->assertFalse($stat['healthy']);
        $this->assertSame('DEGRADED', $stat['status']);

        // Check via mock SSH
        $mockSsh = new class($degradedStatusRaw) {
            public string $statusOut;
            public function __construct(string $so) { $this->statusOut = $so; }
            public function run(string $cmd, int $timeout = 30): array
            {
                if (str_contains($cmd, 'which zpool')) return ['ok' => true, 'out' => '/sbin/zpool'];
                if (str_contains($cmd, 'zpool list')) return ['ok' => true, 'out' => "zroot\t200G\t45G\t155G\t12%\t22%\t1.00x\tDEGRADED\t-\n"];
                if (str_contains($cmd, 'zpool status')) return ['ok' => true, 'out' => $this->statusOut];
                if (str_contains($cmd, 'which zfs')) return ['ok' => true, 'out' => ''];
                if (str_contains($cmd, 'df -k')) return ['ok' => true, 'out' => "/dev/zroot 200000 45000 155000 22% /\n"];
                if (str_contains($cmd, 'which smartctl')) return ['ok' => true, 'out' => ''];
                return ['ok' => true, 'out' => ''];
            }
        };

        $res = DiskHealth::check($mockSsh);
        $this->assertFalse($res['pools'][0]['is_healthy']);

        $criticals = array_filter($res['findings'], fn($f) => $f['severity'] === 'critical');
        $this->assertNotEmpty($criticals, 'Must generate critical finding for DEGRADED pool');

        // Check Events recorded
        $evs = Db::all('SELECT * FROM events WHERE type = ?', [Events::TYPE_DISK_THRESHOLD]);
        $this->assertNotEmpty($evs);
    }

    public function testDiskCapacityThresholds(): void
    {
        $this->resetDb();
        Settings::set('disk_warn_pct', '80');
        Settings::set('disk_crit_pct', '90');

        $dfRaw = <<<TXT
Filesystem 1024-blocks Used Available Capacity Mounted on
/dev/ada0p3 100000000 82000000 18000000 82% /
/dev/ada0p4 50000000 47000000 3000000 94% /usr/game
TXT;

        $dfs = DiskHealth::parseDf($dfRaw);
        $this->assertCount(2, $dfs);
        $this->assertSame(82, $dfs[0]['cap_pct']);
        $this->assertSame(94, $dfs[1]['cap_pct']);

        $mockSsh = new class($dfRaw) {
            public string $df;
            public function __construct(string $df) { $this->df = $df; }
            public function run(string $cmd, int $timeout = 30): array
            {
                if (str_contains($cmd, 'which zpool') || str_contains($cmd, 'which zfs') || str_contains($cmd, 'which smartctl')) {
                    return ['ok' => true, 'out' => ''];
                }
                if (str_contains($cmd, 'df -k')) return ['ok' => true, 'out' => $this->df];
                return ['ok' => true, 'out' => ''];
            }
        };

        $res = DiskHealth::check($mockSsh);
        $warns = array_filter($res['findings'], fn($f) => $f['severity'] === 'warning');
        $crits = array_filter($res['findings'], fn($f) => $f['severity'] === 'critical');

        $this->assertNotEmpty($warns, '82% should trigger warning');
        $this->assertNotEmpty($crits, '94% should trigger critical');
    }

    public function testNoZfsEnvironmentFallback(): void
    {
        $this->resetDb();

        $mockSsh = new class {
            public function run(string $cmd, int $timeout = 30): array
            {
                if (str_contains($cmd, 'which zpool') || str_contains($cmd, 'which zfs') || str_contains($cmd, 'which smartctl')) {
                    return ['ok' => true, 'out' => ''];
                }
                if (str_contains($cmd, 'df -k')) {
                    return ['ok' => true, 'out' => "/dev/sda1 50000000 15000000 35000000 30% /\n"];
                }
                return ['ok' => true, 'out' => ''];
            }
        };

        $res = DiskHealth::check($mockSsh);
        $this->assertFalse($res['has_zfs'], 'Must detect no ZFS environment');
        $this->assertSame('ZFS yok', $res['pool_status']['status']);
        $this->assertCount(1, $res['filesystems']);
        $this->assertSame(30, $res['filesystems'][0]['cap_pct']);
    }

    public function testNoSmartctlFallback(): void
    {
        $mockSsh = new class {
            public function run(string $cmd, int $timeout = 30): array
            {
                if (str_contains($cmd, 'which smartctl')) return ['ok' => true, 'out' => ''];
                if (str_contains($cmd, 'which zpool') || str_contains($cmd, 'which zfs')) return ['ok' => true, 'out' => ''];
                if (str_contains($cmd, 'df -k')) return ['ok' => true, 'out' => "/dev/root 10000 2000 8000 20% /\n"];
                return ['ok' => true, 'out' => ''];
            }
        };

        $res = DiskHealth::check($mockSsh);
        $this->assertFalse($res['smart']['available']);
        $this->assertSame('not_installed', $res['smart']['status']);
        $this->assertTrue($res['smart']['passed']);
    }

    public function testStaticScanNoWritingCommands(): void
    {
        $executedCommands = [];
        $mockSsh = new class($executedCommands) {
            public array $cmds = [];
            public function run(string $cmd, int $timeout = 30): array
            {
                $this->cmds[] = $cmd;
                return ['ok' => true, 'out' => ''];
            }
        };

        DiskHealth::check($mockSsh);

        $forbidden = [
            'zfs snapshot',
            'zfs destroy',
            'zfs create',
            'zfs rollback',
            'zpool create',
            'zpool destroy',
            'rm ',
            'unlink ',
            'mv ',
            'dd ',
            'mkfs',
            'chflags',
            ' > ',
            ' >> ',
        ];

        foreach ($mockSsh->cmds as $cmd) {
            foreach ($forbidden as $f) {
                $this->assertStringNotContainsString($f, $cmd, "Disk check must never execute destructive command: {$f}");
            }
        }
    }

    public function testSnapshotSuggestionGenerated(): void
    {
        $mockSsh = new class {
            public function run(string $cmd, int $timeout = 30): array
            {
                if (str_contains($cmd, 'which zpool')) return ['ok' => true, 'out' => '/sbin/zpool'];
                if (str_contains($cmd, 'which zfs')) return ['ok' => true, 'out' => '/sbin/zfs'];
                if (str_contains($cmd, 'zpool list')) return ['ok' => true, 'out' => "tank\t500G\t100G\t400G\t10%\t20%\t1.00x\tONLINE\t-\n"];
                if (str_contains($cmd, 'zfs list -H')) return ['ok' => true, 'out' => "tank/game\t50G\t350G\t/usr/game\n"];
                if (str_contains($cmd, 'df -k')) return ['ok' => true, 'out' => "/dev/tank 500000 100000 400000 20% /\n"];
                return ['ok' => true, 'out' => ''];
            }
        };

        $res = DiskHealth::check($mockSsh);
        $this->assertNotEmpty($res['snapshot_suggestion']);
        $this->assertTrue(str_starts_with($res['snapshot_suggestion'], 'zfs snapshot tank/game@pre-'));
    }
}
