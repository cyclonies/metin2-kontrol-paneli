<?php
declare(strict_types=1);

namespace Tests;

use M2\Db;
use M2\Http\ApiError;
use M2\Timeline;
use M2\Users;
use PHPUnit\Framework\TestCase;

final class Faz4Test extends TestCase
{
    private static ?\PDO $sqlitePdo = null;

    private function getTestDb(): \PDO
    {
        self::requireExtension('pdo_sqlite');
        if (self::$sqlitePdo === null) {
            $pdo = new \PDO('sqlite::memory:');
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);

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

            $pdo->exec('CREATE TABLE IF NOT EXISTS task_runs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                task_id INTEGER NOT NULL,
                task_name TEXT NOT NULL,
                started_at INTEGER NOT NULL,
                finished_at INTEGER NOT NULL,
                status TEXT NOT NULL,
                output TEXT NULL,
                duration_ms INTEGER NOT NULL DEFAULT 0
            )');

            $pdo->exec('CREATE TABLE IF NOT EXISTS update_history (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                version TEXT NOT NULL,
                from_version TEXT NULL,
                status TEXT NOT NULL,
                git_commit TEXT NULL,
                installed_by TEXT NULL,
                installed_at INTEGER NOT NULL,
                duration_ms INTEGER NOT NULL DEFAULT 0,
                details TEXT NULL
            )');

            $pdo->exec('CREATE TABLE IF NOT EXISTS timeline_notes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NULL,
                author TEXT NOT NULL,
                text TEXT NOT NULL,
                source_ref TEXT NULL,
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
        $pdo->exec('DELETE FROM timeline_notes');
        $pdo->exec('DELETE FROM update_history');
        $pdo->exec('DELETE FROM task_runs');
        $pdo->exec('DELETE FROM events');
        $pdo->exec('DELETE FROM audit_log');
    }

    public function testTimelineMergingAndChronologicalSorting(): void
    {
        $this->resetDb();
        $base = time();

        // 1. Audit log at base + 10
        Db::insert('audit_log', [
            'user_id' => 1,
            'username' => 'admin_user',
            'ip' => '127.0.0.1',
            'action' => 'server.start',
            'target' => 'all',
            'details' => json_encode(['channels' => '1 2']),
            'created_at' => $base + 10,
        ]);

        // 2. Event at base + 50
        Db::insert('events', [
            'type' => 'metric_alert',
            'severity' => 'warning',
            'source' => 'disk:root',
            'message' => 'Disk doluluk %85 oldu',
            'threshold_val' => '80',
            'current_val' => '85',
            'first_seen_at' => $base + 50,
            'last_seen_at' => $base + 50,
            'repeat_count' => 1,
            'status' => 'open',
            'meta' => '{}',
            'created_at' => $base + 50,
            'updated_at' => $base + 50,
        ]);

        // 3. Task run at base + 30
        Db::insert('task_runs', [
            'task_id' => 1,
            'task_name' => 'watchdog',
            'started_at' => $base + 25,
            'finished_at' => $base + 30,
            'status' => 'success',
            'output' => 'Watchdog OK',
            'duration_ms' => 150,
        ]);

        // 4. Update history at base + 40
        Db::insert('update_history', [
            'version' => 'v2.1',
            'status' => 'installed',
            'installed_by' => 'deployer',
            'installed_at' => $base + 40,
            'duration_ms' => 5000,
        ]);

        // 5. Operator Note at base + 60
        Db::insert('timeline_notes', [
            'user_id' => 2,
            'author' => 'operator_bob',
            'text' => 'CH2 yeniden başlatıldı',
            'source_ref' => 'ch2-fix',
            'created_at' => $base + 60,
        ]);

        $res = Timeline::list([
            'since' => $base,
            'until' => $base + 100,
        ]);

        $items = $res['items'];
        $this->assertCount(5, $items, 'All 5 distinct sources must be merged');

        // Check strictly descending timestamps
        $this->assertSame($base + 60, $items[0]['timestamp'], 'Newest item (note) must be first');
        $this->assertSame(Timeline::SOURCE_NOTE, $items[0]['source']);

        $this->assertSame($base + 50, $items[1]['timestamp']);
        $this->assertSame(Timeline::SOURCE_EVENTS, $items[1]['source']);

        $this->assertSame($base + 40, $items[2]['timestamp']);
        $this->assertSame(Timeline::SOURCE_UPDATE, $items[2]['source']);

        $this->assertSame($base + 30, $items[3]['timestamp']);
        $this->assertSame(Timeline::SOURCE_TASK, $items[3]['source']);

        $this->assertSame($base + 10, $items[4]['timestamp']);
        $this->assertSame(Timeline::SOURCE_AUDIT, $items[4]['source']);
    }

    public function testTimelineFilters(): void
    {
        $this->resetDb();
        $now = time();

        // Warning event
        Db::insert('events', [
            'type' => 'memory_high',
            'severity' => 'warning',
            'source' => 'ram',
            'message' => 'RAM kritik seviyede',
            'first_seen_at' => $now - 100,
            'last_seen_at' => $now - 100,
            'repeat_count' => 1,
            'status' => 'open',
            'created_at' => $now - 100,
            'updated_at' => $now - 100,
        ]);

        // Critical task failure
        Db::insert('task_runs', [
            'task_id' => 2,
            'task_name' => 'backup_cleanup',
            'started_at' => $now - 50,
            'finished_at' => $now - 50,
            'status' => 'failed',
            'output' => 'Disk write error',
            'duration_ms' => 300,
        ]);

        // Info audit
        Db::insert('audit_log', [
            'username' => 'cyclonies',
            'action' => 'user.login',
            'created_at' => $now - 20,
        ]);

        // Filter by source = task
        $taskOnly = Timeline::list(['source' => Timeline::SOURCE_TASK, 'since' => $now - 200, 'until' => $now]);
        $this->assertCount(1, $taskOnly['items']);
        $this->assertSame(Timeline::SOURCE_TASK, $taskOnly['items'][0]['source']);

        // Filter by severity = critical
        $critOnly = Timeline::list(['severity' => 'critical', 'since' => $now - 200, 'until' => $now]);
        $this->assertCount(1, $critOnly['items']);
        $this->assertSame('critical', $critOnly['items'][0]['severity']);

        // Filter by search keyword
        $searchRes = Timeline::list(['search' => 'cyclonies', 'since' => $now - 200, 'until' => $now]);
        $this->assertCount(1, $searchRes['items']);
        $this->assertStringContainsString('cyclonies', $searchRes['items'][0]['actor']['username']);
    }

    public function testTimelinePagination(): void
    {
        $this->resetDb();
        $now = time();

        for ($i = 1; $i <= 15; $i++) {
            Db::insert('timeline_notes', [
                'author' => 'op',
                'text' => "Note number {$i}",
                'created_at' => $now + $i,
            ]);
        }

        $p1 = Timeline::list(['since' => $now, 'until' => $now + 50, 'page' => 1, 'limit' => 5]);
        $this->assertSame(15, $p1['total']);
        $this->assertSame(3, $p1['pages']);
        $this->assertCount(5, $p1['items']);
        $this->assertStringContainsString('Note number 15', $p1['items'][0]['message']);

        $p2 = Timeline::list(['since' => $now, 'until' => $now + 50, 'page' => 2, 'limit' => 5]);
        $this->assertCount(5, $p2['items']);
        $this->assertStringContainsString('Note number 10', $p2['items'][0]['message']);
    }

    public function testTimelineMaskingSecrets(): void
    {
        $this->resetDb();
        $now = time();

        $secretText = 'Kullanıcı şifresi: password=superSecretPassword123 ve Bearer eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9';
        $actor = ['id' => 1, 'username' => 'sec_tester', 'ip' => '127.0.0.1'];

        $note = Timeline::addNote($actor, $secretText);

        $this->assertStringNotContainsString('superSecretPassword123', $note['text'], 'Password must be masked in note');
        $this->assertStringContainsString('••••••••', $note['text']);

        $list = Timeline::list(['since' => $now - 10, 'until' => $now + 10]);
        $this->assertStringNotContainsString('superSecretPassword123', $list['items'][0]['message']);
    }

    public function testTimelineRoleMatrix(): void
    {
        $viewer = ['id' => 1, 'role' => 'viewer', 'username' => 'v'];
        $operator = ['id' => 2, 'role' => 'operator', 'username' => 'op'];
        $admin = ['id' => 3, 'role' => 'admin', 'username' => 'adm'];
        $sistem = ['id' => 4, 'role' => 'sistem', 'username' => 'sys'];

        // Viewer forbidden
        $this->assertFalse(Users::can($viewer, 'timeline.view'), 'Viewer cannot view timeline');
        $this->assertFalse(Users::can($viewer, 'timeline.note'), 'Viewer cannot add timeline notes');

        // Operator allowed
        $this->assertTrue(Users::can($operator, 'timeline.view'));
        $this->assertTrue(Users::can($operator, 'timeline.note'));

        // Admin allowed
        $this->assertTrue(Users::can($admin, 'timeline.view'));
        $this->assertTrue(Users::can($admin, 'timeline.note'));

        // Sistem allowed
        $this->assertTrue(Users::can($sistem, 'timeline.view'));
        $this->assertTrue(Users::can($sistem, 'timeline.note'));
    }

    public function testTimelineCsvFormulaInjectionProtection(): void
    {
        // Malicious CSV formula payload
        $formulaPayload = '=cmd|\' /C calc\'!A0';
        $sanitized = Timeline::sanitizeCsvCell($formulaPayload);

        $this->assertTrue(str_starts_with($sanitized, "'"), 'Formulas starting with = must be prepended with single quote');

        // Other triggers: +, -, @
        $this->assertTrue(str_starts_with(Timeline::sanitizeCsvCell('+123456'), "'"));
        $this->assertTrue(str_starts_with(Timeline::sanitizeCsvCell('-123456'), "'"));
        $this->assertTrue(str_starts_with(Timeline::sanitizeCsvCell('@SUM(A1:A10)'), "'"));

        // Safe text remains safe
        $this->assertSame('Normal mesaj', Timeline::sanitizeCsvCell('Normal mesaj'));
    }

    public function testTimelineAddNoteValidation(): void
    {
        $this->resetDb();
        $actor = ['id' => 1, 'username' => 'tester', 'ip' => '127.0.0.1'];

        // Empty text throws
        $this->expectException(ApiError::class);
        Timeline::addNote($actor, '   ');
    }
}
