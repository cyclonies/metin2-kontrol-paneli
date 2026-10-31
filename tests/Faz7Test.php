<?php
declare(strict_types=1);

namespace Tests;

use M2\Db;
use M2\Preflight;
use M2\Settings;
use PHPUnit\Framework\TestCase;

final class Faz7Test extends TestCase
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

            $pdo->exec('CREATE TABLE IF NOT EXISTS crash_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                group_id INTEGER NOT NULL,
                core_path TEXT NOT NULL,
                service TEXT NOT NULL,
                crashed_at INTEGER NOT NULL,
                is_after_deploy INTEGER NOT NULL DEFAULT 0,
                created_at INTEGER NOT NULL
            )');

            self::$sqlitePdo = $pdo;
        }

        Db::use(self::$sqlitePdo);
        return self::$sqlitePdo;
    }

    private function resetDb(): void
    {
        $pdo = $this->getTestDb();
        $pdo->exec('DELETE FROM crash_events');
        $pdo->exec('DELETE FROM settings');
    }

    private function createHealthyMockSsh(): object
    {
        return new class {
            public array $server = [
                'host' => '127.0.0.1',
                'profile' => '{"root":"/usr/game","srv":"/usr/game/share","cores":"channel1/core1 13000\ndb\nauth 11002"}'
            ];
            public function run(string $cmd, int $timeout = 30): array
            {
                if (str_contains($cmd, 'df -k')) {
                    return ['ok' => true, 'out' => "/dev/ada0p3 100000000 20000000 80000000 20% /usr/game\n"];
                }
                if (str_contains($cmd, 'nc -z') || str_contains($cmd, 'sockstat -4l -p 3306')) {
                    return ['ok' => true, 'code' => 0, 'out' => "USER COMMAND PID PROTO LOCAL ADDRESS\nmysql mysqld 888 tcp4 *:3306 *:*\n"];
                }
                if (str_contains($cmd, 'stat -f %z') || str_contains($cmd, 'stat -c %s')) {
                    return ['ok' => true, 'out' => "10485760\n"]; // 10MB binary
                }
                if (str_contains($cmd, 'kill -0')) {
                    return ['ok' => false, 'code' => 1, 'out' => "DEAD\n"];
                }
                if (str_contains($cmd, 'sockstat -4l -p 13000') || str_contains($cmd, 'sockstat -4l -p 11002')) {
                    return ['ok' => true, 'out' => ""]; // Not listening
                }
                return ['ok' => true, 'out' => ''];
            }
        };
    }

    public function testAllChecksPassHealthyFixture(): void
    {
        $this->resetDb();
        $ssh = $this->createHealthyMockSsh();

        $res = Preflight::check($ssh, 'all');

        $this->assertTrue($res['ok'], 'All healthy checks must result in ok=true');
        $this->assertFalse($res['has_issues'], 'No warnings or errors should be present');
        $this->assertEmpty($res['errors']);
        $this->assertEmpty($res['warnings']);
        $this->assertSame('ok', $res['checks']['disk']['status']);
        $this->assertSame('ok', $res['checks']['database']['status']);
        $this->assertSame('ok', $res['checks']['files']['status']);
    }

    public function testLowDiskSpaceFailure(): void
    {
        $this->resetDb();
        $ssh = new class {
            public array $server = [
                'host' => '127.0.0.1',
                'profile' => '{"root":"/usr/game","srv":"/usr/game/share","cores":"channel1/core1 13000"}'
            ];
            public function run(string $cmd, int $timeout = 30): array
            {
                if (str_contains($cmd, 'df -k')) {
                    // Only 100 MB free (less than 500 MB threshold)
                    return ['ok' => true, 'out' => "/dev/ada0p3 100000000 99900000 100000 99% /usr/game\n"];
                }
                if (str_contains($cmd, 'stat ')) return ['ok' => true, 'out' => "10485760\n"];
                return ['ok' => true, 'code' => 0, 'out' => ''];
            }
        };

        $res = Preflight::check($ssh, 'all');

        $this->assertFalse($res['ok'], 'Low disk space must set ok=false');
        $this->assertTrue($res['has_issues']);
        $this->assertSame('error', $res['checks']['disk']['status']);
        $this->assertNotEmpty($res['errors']);
        $this->assertSame('disk', $res['errors'][0]['check']);
    }

    public function testDatabaseUnreachableWarning(): void
    {
        $this->resetDb();
        $ssh = new class {
            public array $server = [
                'host' => '127.0.0.1',
                'profile' => '{"root":"/usr/game","srv":"/usr/game/share","cores":"channel1/core1 13000"}'
            ];
            public function run(string $cmd, int $timeout = 30): array
            {
                if (str_contains($cmd, 'df -k')) {
                    return ['ok' => true, 'out' => "/dev/ada0p3 100000000 20000000 80000000 20% /usr/game\n"];
                }
                if (str_contains($cmd, 'nc -z') || str_contains($cmd, 'sockstat -4l -p 3306')) {
                    // Port 3306 closed
                    return ['ok' => false, 'code' => 1, 'out' => ""];
                }
                if (str_contains($cmd, 'stat ')) return ['ok' => true, 'out' => "10485760\n"];
                return ['ok' => true, 'out' => ''];
            }
        };

        $res = Preflight::check($ssh, 'channel1/core1');

        $this->assertTrue($res['has_issues']);
        $this->assertSame('warning', $res['checks']['database']['status']);
        $this->assertNotEmpty($res['warnings']);
        $this->assertSame('database', $res['warnings'][0]['check']);
    }

    public function testMissingRequiredBinaryError(): void
    {
        $this->resetDb();
        $ssh = new class {
            public array $server = [
                'host' => '127.0.0.1',
                'profile' => '{"root":"/usr/game","srv":"/usr/game/share","cores":"channel1/core1 13000"}'
            ];
            public function run(string $cmd, int $timeout = 30): array
            {
                if (str_contains($cmd, 'df -k')) {
                    return ['ok' => true, 'out' => "/dev/ada0p3 100000000 20000000 80000000 20% /usr/game\n"];
                }
                if (str_contains($cmd, 'nc -z') || str_contains($cmd, '3306')) return ['ok' => true, 'code' => 0, 'out' => '3306'];
                if (str_contains($cmd, 'stat ')) {
                    // Binary missing (size 0)
                    return ['ok' => false, 'code' => 1, 'out' => "0\n"];
                }
                return ['ok' => true, 'out' => ''];
            }
        };

        $res = Preflight::check($ssh, 'channel1/core1');

        $this->assertFalse($res['ok'], 'Missing binary must result in ok=false');
        $this->assertSame('error', $res['checks']['files']['status']);
        $this->assertNotEmpty($res['errors']);
        $this->assertSame('files', $res['errors'][0]['check']);
    }

    public function testAlreadyRunningAndPortConflictWarning(): void
    {
        $this->resetDb();
        $ssh = new class {
            public array $server = [
                'host' => '127.0.0.1',
                'profile' => '{"root":"/usr/game","srv":"/usr/game/share","cores":"channel1/core1 13000"}'
            ];
            public function run(string $cmd, int $timeout = 30): array
            {
                if (str_contains($cmd, 'df -k')) {
                    return ['ok' => true, 'out' => "/dev/ada0p3 100000000 20000000 80000000 20% /usr/game\n"];
                }
                if (str_contains($cmd, 'nc -z') || str_contains($cmd, '3306')) return ['ok' => true, 'code' => 0, 'out' => '3306'];
                if (str_contains($cmd, 'stat ')) return ['ok' => true, 'out' => "10485760\n"];
                if (str_contains($cmd, 'kill -0')) {
                    return ['ok' => true, 'code' => 0, 'out' => "ALIVE\n"]; // Already running
                }
                if (str_contains($cmd, 'sockstat -4l -p 13000')) {
                    return ['ok' => true, 'out' => "USER COMMAND PID PROTO LOCAL ADDRESS\ngame game 999 tcp4 *:13000 *:*\n"];
                }
                return ['ok' => true, 'out' => ''];
            }
        };

        $res = Preflight::check($ssh, 'channel1/core1');

        $this->assertTrue($res['has_issues']);
        $this->assertSame('warning', $res['checks']['running']['status']);
        $this->assertNotEmpty($res['warnings']);
    }

    public function testRecentCrashesWarning(): void
    {
        $this->resetDb();
        $now = time();

        // Record a recent crash for channel1
        Db::insert('crash_events', [
            'group_id' => 1,
            'core_path' => '/usr/game/cores/channel1/core1/game.core',
            'service' => 'channel1_core1',
            'crashed_at' => $now - 3600,
            'is_after_deploy' => 0,
            'created_at' => $now,
        ]);

        $ssh = $this->createHealthyMockSsh();
        $res = Preflight::check($ssh, 'channel1/core1');

        $this->assertTrue($res['has_issues']);
        $this->assertSame('warning', $res['checks']['crashes']['status']);
        $this->assertNotEmpty($res['warnings']);
    }

    public function testUnconfiguredServerState(): void
    {
        $this->resetDb();
        $ssh = new class {
            public array $server = ['host' => ''];
            public function run(string $cmd, int $timeout = 30): array { return ['ok' => true, 'out' => '']; }
        };

        $res = Preflight::check($ssh, 'all');

        $this->assertFalse($res['has_server']);
        $this->assertTrue($res['ok']);
        $this->assertFalse($res['has_issues']);
        $this->assertEmpty($res['errors']);
        $this->assertEmpty($res['warnings']);
    }
}
