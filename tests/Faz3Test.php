<?php
declare(strict_types=1);

namespace Tests;

use M2\Db;
use M2\Events;
use M2\Http\ApiError;
use M2\Operations;
use M2\Settings;
use PHPUnit\Framework\TestCase;

final class Faz3Test extends TestCase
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

            $pdo->exec('CREATE TABLE IF NOT EXISTS update_history (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                version TEXT NOT NULL,
                status TEXT NOT NULL,
                installed_at INTEGER NOT NULL
            )');

            $pdo->exec('CREATE TABLE IF NOT EXISTS crash_groups (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                signature TEXT UNIQUE NOT NULL,
                first_seen INTEGER NOT NULL,
                last_seen INTEGER NOT NULL,
                count INTEGER NOT NULL DEFAULT 1,
                service TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT "open",
                top_frame TEXT NOT NULL,
                signal_name TEXT NOT NULL,
                sample_output TEXT NOT NULL,
                created_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL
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
        $pdo->exec('DELETE FROM crash_groups');
        $pdo->exec('DELETE FROM events');
        $pdo->exec('DELETE FROM update_history');
        $pdo->exec('DELETE FROM settings');
    }

    public function testCrashSignatureNormalization(): void
    {
        // GDB backtrace 1 with hex addresses & pointers
        $gdbOutput1 = <<<TXT
Program terminated with signal SIGSEGV, Segmentation fault.
#0  0x000000080123abcd in CHARACTER::GetPlayerID (this=0x805432100) at char.cpp:123
#1  0x000000080123abce in CHARACTER::Dead (this=0x805432100, pkKiller=0x805432200) at char_battle.cpp:456
#2  0x000000080123abcf in CHARACTER::Damage (this=0x805432100, pAttacker=0x805432200, dam=500, type=1) at char_battle.cpp:789
#3  0x000000080123abd0 in CInputMain::Attack (this=0x806111222, ch=0x805432200, p=0x7fffffffe000) at input_main.cpp:100
#4  0x000000080123abd1 in CInputMain::Process (this=0x806111222, ch=0x805432200) at input_main.cpp:250
#5  0x000000080123abd2 in socket_loop () at main.cpp:500
TXT;

        // GDB backtrace 2 with different hex addresses & memory pointers
        $gdbOutput2 = <<<TXT
Program terminated with signal SIGSEGV, Segmentation fault.
#0  0x000000080999ffff in CHARACTER::GetPlayerID (this=0x809988770) at char.cpp:123
#1  0x000000080999fffe in CHARACTER::Dead (this=0x809988770, pkKiller=0x809988990) at char_battle.cpp:456
#2  0x000000080999fffd in CHARACTER::Damage (this=0x809988770, pAttacker=0x809988990, dam=500, type=1) at char_battle.cpp:789
#3  0x000000080999fffc in CInputMain::Attack (this=0x807777888, ch=0x809988990, p=0x7fffffffd100) at input_main.cpp:100
#4  0x000000080999fffb in CInputMain::Process (this=0x807777888, ch=0x809988990) at input_main.cpp:250
#5  0x000000080999fffa in socket_loop () at main.cpp:500
TXT;

        $sigInfo1 = Operations::crashSignature($gdbOutput1);
        $sigInfo2 = Operations::crashSignature($gdbOutput2);

        $this->assertSame($sigInfo1['signature'], $sigInfo2['signature'], 'Different memory addresses must normalize to identical signature');
        $this->assertStringContainsString('CHARACTER::GetPlayerID', $sigInfo1['top_frame']);
        $this->assertNotEmpty($sigInfo1['signature']);

        // LLDB style backtrace
        $lldbOutput = <<<TXT
* thread #1, stop reason = signal SIGBUS
  * frame #0: 0x0000000100012345 game`CHARACTER::GetPlayerID(this=0x00007fff5fbff8b0) at char.cpp:123
    frame #1: 0x0000000100012346 game`CHARACTER::Dead(this=0x00007fff5fbff8b0, pkKiller=0x00007fff5fbff9c0) at char_battle.cpp:456
TXT;
        $lldbSig = Operations::crashSignature($lldbOutput);
        $this->assertNotEmpty($lldbSig['signature']);
        $this->assertStringContainsString('CHARACTER::GetPlayerID', $lldbSig['top_frame']);
    }

    public function testRecordCrashEventAndGrouping(): void
    {
        $this->resetDb();

        $sig = hash('sha256', 'test_crash_signature');
        $topFrame = 'CHARACTER::GetPlayerID () at char.cpp:123';
        $signal = 'SIGSEGV';
        $output = 'Sample crash dump';

        // Event 1
        $res1 = Operations::recordCrashEvent(
            $sig,
            '/usr/game/cores/channel1/game.core',
            'channel1',
            1000,
            $topFrame,
            $signal,
            $output
        );

        $this->assertSame(1, $res1['count']);

        $groups = Db::all('SELECT * FROM crash_groups WHERE signature = ?', [$sig]);
        $this->assertCount(1, $groups);
        $this->assertSame(1, (int) $groups[0]['count']);
        $this->assertSame(1000, (int) $groups[0]['first_seen']);
        $this->assertSame(1000, (int) $groups[0]['last_seen']);

        // Event 2 (same signature, later timestamp)
        $res2 = Operations::recordCrashEvent(
            $sig,
            '/usr/game/cores/channel2/game.core',
            'channel2',
            2000,
            $topFrame,
            $signal,
            $output
        );

        $this->assertSame(2, $res2['count']);
        $groupsAfter = Db::all('SELECT * FROM crash_groups WHERE signature = ?', [$sig]);
        $this->assertCount(1, $groupsAfter, 'Must not duplicate group row');
        $this->assertSame(2, (int) $groupsAfter[0]['count']);
        $this->assertSame(1000, (int) $groupsAfter[0]['first_seen']);
        $this->assertSame(2000, (int) $groupsAfter[0]['last_seen']);

        $events = Db::all('SELECT * FROM crash_events WHERE group_id = ?', [$groupsAfter[0]['id']]);
        $this->assertCount(2, $events);
    }

    public function testDeployCorrelation(): void
    {
        $this->resetDb();
        $pdo = $this->getTestDb();

        // Record a deploy at T = 5000
        $pdo->exec('INSERT INTO update_history (version, status, installed_at) VALUES ("v2.0", "installed", 5000)');

        $sig1 = hash('sha256', 'crash_before_deploy');
        $resBefore = Operations::recordCrashEvent(
            $sig1,
            '/usr/game/cores/db/db.core',
            'db',
            4000,
            'DBManager::Query ()',
            'SIGSEGV',
            'raw bt'
        );
        $this->assertSame(0, $resBefore['is_after_deploy'], 'Crash prior to deploy must be marked is_after_deploy = 0');

        $sig2 = hash('sha256', 'crash_after_deploy');
        $resAfter = Operations::recordCrashEvent(
            $sig2,
            '/usr/game/cores/channel1/game.core',
            'channel1',
            6000,
            'CHARACTER::GetPlayerID ()',
            'SIGSEGV',
            'raw bt'
        );
        $this->assertSame(1, $resAfter['is_after_deploy'], 'Crash after deploy must be marked is_after_deploy = 1');
    }

    public function testRepeatThresholdTriggersAlert(): void
    {
        $this->resetDb();

        // Set threshold = 3
        Settings::set('crash_repeat_threshold', '3');

        $sig = hash('sha256', 'alert_threshold_test');
        $topFrame = 'ITEM::Remove () at item.cpp:55';

        // 1st crash
        Operations::recordCrashEvent($sig, '/usr/game/cores/ch1/game.core', 'ch1', 1000, $topFrame, 'SIGSEGV', 'bt');
        $events1 = Db::all('SELECT * FROM events WHERE source = ?', ["crash:group:{$sig}"]);
        $this->assertCount(0, $events1, 'No alert before reaching threshold');

        // 2nd crash
        Operations::recordCrashEvent($sig, '/usr/game/cores/ch1/game.core', 'ch1', 1050, $topFrame, 'SIGSEGV', 'bt');
        $events2 = Db::all('SELECT * FROM events WHERE source = ?', ["crash:group:{$sig}"]);
        $this->assertCount(0, $events2, 'No alert before reaching threshold');

        // 3rd crash -> should trigger Events::record
        Operations::recordCrashEvent($sig, '/usr/game/cores/ch1/game.core', 'ch1', 1100, $topFrame, 'SIGSEGV', 'bt');
        $events3 = Db::all('SELECT * FROM events WHERE source = ?', ["crash:group:{$sig}"]);
        $this->assertCount(1, $events3, 'Must trigger alert when repeat count reaches threshold');
        $this->assertSame(Events::TYPE_SERVICE_DOWN, $events3[0]['type']);
        $this->assertStringContainsString('Tekrarlayan çökme tespit edildi (3 kez)', $events3[0]['message']);
    }

    public function testStaticScanNoWritingCommands(): void
    {
        $this->resetDb();

        $mockSsh = new class {
            public array $server = [
                'profile' => '{"root":"/usr/game","srv":"/usr/game/share","cores":""}'
            ];
            public array $cmds = [];
            public function run(string $cmd, int $timeout = 30): array
            {
                $this->cmds[] = $cmd;
                if (str_contains($cmd, 'find ')) {
                    return [
                        'ok' => true,
                        'code' => 0,
                        'out' => "/usr/game/cores/channel1/game.core\t10485760\t1700000000\n",
                        'err' => '',
                    ];
                }
                if (str_contains($cmd, 'which gdb')) {
                    return ['ok' => true, 'code' => 0, 'out' => '/usr/local/bin/gdb', 'err' => ''];
                }
                if (str_contains($cmd, 'gdb -batch')) {
                    return [
                        'ok' => true,
                        'code' => 0,
                        'out' => "Program terminated with signal SIGSEGV, Segmentation fault.\n#0 0x80123 in foo () at bar.cpp:1\n#1 0x80456 in main () at main.cpp:10",
                        'err' => '',
                    ];
                }
                return ['ok' => true, 'code' => 0, 'out' => '', 'err' => ''];
            }
        };

        $scanResult = Operations::scanAndGroupCrashes($mockSsh);
        $this->assertGreaterThanOrEqual(1, $scanResult['scanned_count']);

        // Verify that no writing/destructive commands were executed
        $forbiddenTokens = ['rm ', 'unlink ', 'mv ', 'cp ', 'chmod ', 'chown ', 'kill ', 'killall ', 'cat >', ' > ', ' >> '];
        foreach ($mockSsh->cmds as $cmd) {
            foreach ($forbiddenTokens as $tok) {
                $this->assertStringNotContainsString($tok, $cmd, "Read-only crash scan must never execute: {$tok}");
            }
        }
    }

    public function testListCrashGroupsAndStatusUpdate(): void
    {
        $this->resetDb();

        $sig = hash('sha256', 'group_list_test');
        Operations::recordCrashEvent(
            $sig,
            '/usr/game/cores/auth/auth.core',
            'auth',
            time(),
            'AuthManager::Login ()',
            'SIGABRT',
            'Sample bt'
        );

        $list = Operations::listCrashGroups();
        $this->assertCount(1, $list['groups']);
        $this->assertSame('open', $list['groups'][0]['status']);
        $this->assertArrayHasKey('trend', $list);
        $this->assertCount(7, $list['trend']);

        // Update status to 'incelendi'
        $actor = ['id' => 1, 'username' => 'tester', 'ip' => '127.0.0.1'];
        $up = Operations::updateCrashGroupStatus($sig, 'incelendi', $actor);
        $this->assertSame('incelendi', $up['status']);

        $listAfter = Operations::listCrashGroups(['status' => 'incelendi']);
        $this->assertCount(1, $listAfter['groups']);
        $this->assertSame('incelendi', $listAfter['groups'][0]['status']);

        // Invalid status throws
        $this->expectException(ApiError::class);
        Operations::updateCrashGroupStatus($sig, 'gecersiz_durum', $actor);
    }

    public function testDeleteCrashGroupAndCleanupSuggestion(): void
    {
        $this->resetDb();

        $sig = hash('sha256', 'quest_crash_group_test');
        Operations::recordCrashEvent(
            $sig,
            '/usr/home/share/locale/europe/quest/qc.core',
            'share_locale_europe_quest',
            time(),
            '?? ()',
            'SIGABRT, Aborted',
            'Sample bt'
        );

        $list = Operations::listCrashGroups();
        $this->assertCount(1, $list['groups']);
        $this->assertSame('rm -f /usr/home/share/locale/europe/quest/*.core', $list['groups'][0]['cleanup_suggestion']);

        $actor = ['id' => 1, 'username' => 'tester', 'ip' => '127.0.0.1'];
        $del = Operations::deleteCrashGroup($sig, $actor);
        $this->assertTrue($del['deleted']);

        $listAfter = Operations::listCrashGroups();
        $this->assertCount(0, $listAfter['groups']);
        $eventsLeft = Db::all('SELECT * FROM crash_events');
        $this->assertCount(0, $eventsLeft);
    }
}
