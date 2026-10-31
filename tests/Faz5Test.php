<?php
declare(strict_types=1);

namespace Tests;

use M2\Db;
use M2\Events;
use M2\ResourceMonitor;
use M2\Settings;
use PHPUnit\Framework\TestCase;

final class Faz5Test extends TestCase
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

            $pdo->exec('CREATE TABLE IF NOT EXISTS process_samples (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                core TEXT NOT NULL,
                recorded_at INTEGER NOT NULL,
                rss_kb INTEGER NOT NULL,
                vsz_kb INTEGER NOT NULL DEFAULT 0,
                cpu_pct REAL NOT NULL DEFAULT 0,
                etime_sec INTEGER NOT NULL DEFAULT 0
            )');

            $pdo->exec('CREATE TABLE IF NOT EXISTS update_history (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                version TEXT NOT NULL,
                status TEXT NOT NULL,
                installed_at INTEGER NOT NULL
            )');

            self::$sqlitePdo = $pdo;
        }

        Db::use(self::$sqlitePdo);
        return self::$sqlitePdo;
    }

    private function resetDb(): void
    {
        $pdo = $this->getTestDb();
        $pdo->exec('DELETE FROM process_samples');
        $pdo->exec('DELETE FROM events');
        $pdo->exec('DELETE FROM update_history');
        $pdo->exec('DELETE FROM settings');
    }

    public function testPsOutputParsing(): void
    {
        $psRaw = "  PID    RSS    VSZ     ELAPSED COMMAND\n"
            . " 1234 245760 524288    01:45:10 /usr/game/cores/channel1/core1/game\n"
            . " 1235 150000 300000       45:20 /usr/game/cores/db/db\n"
            . " 1236 180000 350000 1-04:20:15 /usr/game/cores/auth/auth\n";

        $procs = ResourceMonitor::parseProcessListing($psRaw);
        $this->assertCount(3, $procs);

        $this->assertSame(245760, $procs[1234]['rss_kb']);
        $this->assertSame(524288, $procs[1234]['vsz_kb']);
        $this->assertSame(3600 + 45 * 60 + 10, $procs[1234]['etime_sec']);
        $this->assertStringContainsString('channel1/core1/game', $procs[1234]['comm']);

        // Check 1-04:20:15 = 1 day, 4 hours, 20 mins, 15 secs
        $expectedAuthEtime = 86400 + (4 * 3600) + (20 * 60) + 15;
        $this->assertSame($expectedAuthEtime, $procs[1236]['etime_sec']);
    }

    public function testPureLinearTrendCalculation(): void
    {
        $now = 1700000000;

        // Simulate steady memory growth over 6 hours (growing +60 MB every hour)
        $growingSamples = [];
        for ($i = 0; $i < 7; $i++) {
            $growingSamples[] = [
                'core' => 'ch1_core1',
                'recorded_at' => $now + ($i * 3600),
                'rss_kb' => (200 + ($i * 60)) * 1024,
                'vsz_kb' => 500 * 1024,
                'etime_sec' => 3600 + ($i * 3600),
            ];
        }

        $trends = ResourceMonitor::analyzeMemoryTrends($growingSamples, 86400, [], 50.0, 6);
        $this->assertArrayHasKey('ch1_core1', $trends);
        $t = $trends['ch1_core1'];

        $this->assertTrue($t['has_leak'], 'Leak should be detected when slope >= 50MB/h and growth >= 50MB');
        $this->assertSame('Şüpheli Büyüme (Olası Sızıntı)', $t['badge']);
        $this->assertEquals(60.0, $t['slope_mb_per_hour']);
        $this->assertEquals(360.0, $t['total_growth_mb']);

        // Simulate stable memory (flat line around 300MB)
        $flatSamples = [];
        for ($i = 0; $i < 7; $i++) {
            $flatSamples[] = [
                'core' => 'db',
                'recorded_at' => $now + ($i * 3600),
                'rss_kb' => (300 + ($i % 2)) * 1024,
                'vsz_kb' => 400 * 1024,
                'etime_sec' => 10000 + ($i * 3600),
            ];
        }

        $flatTrends = ResourceMonitor::analyzeMemoryTrends($flatSamples, 86400, [], 50.0, 6);
        $this->assertFalse($flatTrends['db']['has_leak']);
        $this->assertSame('Normal', $flatTrends['db']['badge']);
        $this->assertTrue($flatTrends['db']['slope_mb_per_hour'] < 5.0);
    }

    public function testRestartWindowSplitting(): void
    {
        $now = 1700000000;

        // 3 samples before restart, then core restarts (etime drops from 15000 to 100)
        $samples = [
            ['core' => 'auth', 'recorded_at' => $now, 'rss_kb' => 200 * 1024, 'etime_sec' => 10000],
            ['core' => 'auth', 'recorded_at' => $now + 3600, 'rss_kb' => 300 * 1024, 'etime_sec' => 13600],
            ['core' => 'auth', 'recorded_at' => $now + 7200, 'rss_kb' => 400 * 1024, 'etime_sec' => 17200],
            // RESTART OCCURS HERE (etime resets to 100s)
            ['core' => 'auth', 'recorded_at' => $now + 10800, 'rss_kb' => 150 * 1024, 'etime_sec' => 100],
            ['core' => 'auth', 'recorded_at' => $now + 14400, 'rss_kb' => 155 * 1024, 'etime_sec' => 3700],
            ['core' => 'auth', 'recorded_at' => $now + 18000, 'rss_kb' => 160 * 1024, 'etime_sec' => 7300],
        ];

        $trends = ResourceMonitor::analyzeMemoryTrends($samples, 86400, [], 50.0, 3);
        $t = $trends['auth'];

        $this->assertSame(1, $t['restarts_detected'], 'Should detect 1 restart');
        $this->assertSame(3, $t['active_segment_samples'], 'Active segment should only have post-restart samples');
        $this->assertFalse($t['has_leak'], 'Post-restart segment is stable (growth only 10MB)');
    }

    public function testLeakThresholdTriggersEvent(): void
    {
        $this->resetDb();

        $trends = [
            'channel1' => [
                'core' => 'channel1',
                'has_leak' => true,
                'slope_mb_per_hour' => 75.5,
                'total_growth_mb' => 250.0,
            ],
            'db' => [
                'core' => 'db',
                'has_leak' => false,
                'slope_mb_per_hour' => 1.2,
                'total_growth_mb' => 3.0,
            ],
        ];

        $alerted = ResourceMonitor::checkAndAlertLeaks($trends);

        $this->assertSame(['channel1'], $alerted);

        $evs = Db::all('SELECT * FROM events WHERE source = ?', ['leak:core:channel1']);
        $this->assertCount(1, $evs);
        $this->assertSame(Events::TYPE_RAM_THRESHOLD, $evs[0]['type']);
        $this->assertSame(Events::SEV_WARNING, $evs[0]['severity']);
        $this->assertStringContainsString('+75.5 MB artış', $evs[0]['message']);
    }

    public function testPrePostDeployComparison(): void
    {
        $deployTime = 1700010000;

        $samples = [
            // Before deploy (Average: 200 MB)
            ['core' => 'game', 'recorded_at' => $deployTime - 7200, 'rss_kb' => 190 * 1024, 'etime_sec' => 1000],
            ['core' => 'game', 'recorded_at' => $deployTime - 3600, 'rss_kb' => 210 * 1024, 'etime_sec' => 4600],
            // After deploy (Average: 300 MB)
            ['core' => 'game', 'recorded_at' => $deployTime + 3600, 'rss_kb' => 290 * 1024, 'etime_sec' => 3600],
            ['core' => 'game', 'recorded_at' => $deployTime + 7200, 'rss_kb' => 310 * 1024, 'etime_sec' => 7200],
        ];

        $trends = ResourceMonitor::analyzeMemoryTrends($samples, 86400, [$deployTime]);
        $t = $trends['game'];

        $this->assertNotNull($t['deploy_comparison']);
        $this->assertEquals(200.0, $t['deploy_comparison']['avg_pre_mb']);
        $this->assertEquals(300.0, $t['deploy_comparison']['avg_post_mb']);
        $this->assertEquals(100.0, $t['deploy_comparison']['diff_mb']);
    }

    public function testRetentionCleanupOnlyDeletesOwnTable(): void
    {
        $this->resetDb();
        $now = time();

        // Old samples (10 days old)
        Db::insert('process_samples', ['core' => 'ch1', 'recorded_at' => $now - (10 * 86400), 'rss_kb' => 100000]);
        Db::insert('process_samples', ['core' => 'ch2', 'recorded_at' => $now - (9 * 86400), 'rss_kb' => 100000]);

        // Recent samples (1 day old)
        Db::insert('process_samples', ['core' => 'ch1', 'recorded_at' => $now - 86400, 'rss_kb' => 200000]);

        // Unrelated table: events
        Db::insert('events', [
            'type' => 'test',
            'severity' => 'info',
            'source' => 'test',
            'message' => 'Do not delete me',
            'first_seen_at' => $now - (10 * 86400),
            'last_seen_at' => $now - (10 * 86400),
            'created_at' => $now - (10 * 86400),
            'updated_at' => $now - (10 * 86400),
        ]);

        // Clean with 7 days retention
        $deleted = ResourceMonitor::cleanupSamples(7);
        $this->assertSame(2, $deleted, 'Should delete 2 old samples');

        $remainingSamples = Db::all('SELECT * FROM process_samples');
        $this->assertCount(1, $remainingSamples);
        $this->assertSame(200000, (int) $remainingSamples[0]['rss_kb']);

        // Ensure other tables were NOT touched
        $events = Db::all('SELECT * FROM events');
        $this->assertCount(1, $events, 'Retention cleanup must strictly operate ONLY on process_samples');
    }

    public function testStaleOrEmptyDataHandling(): void
    {
        $trends = ResourceMonitor::analyzeMemoryTrends([], 86400);
        $this->assertEmpty($trends);

        // Single sample cannot calculate slope, must handle safely
        $single = [['core' => 'solo', 'recorded_at' => 1000, 'rss_kb' => 50000, 'etime_sec' => 100]];
        $trendsSingle = ResourceMonitor::analyzeMemoryTrends($single, 86400);
        $this->assertArrayHasKey('solo', $trendsSingle);
        $this->assertEquals(0.0, $trendsSingle['solo']['slope_mb_per_hour']);
        $this->assertFalse($trendsSingle['solo']['has_leak']);
    }
}
