<?php
/*
 * Kontrol Merkezi — Faz 7: Planlı Görevler ve Raporlama Testleri
 */
declare(strict_types=1);

namespace Tests;

use M2\Config;
use M2\Db;
use M2\Reports;
use M2\Worker;
use M2\Http\ApiError;
use PHPUnit\Framework\TestCase;

final class ScheduledTasksAndReportsTest extends TestCase
{
    public function testCsvFormulaInjectionProtection(): void
    {
        // 1. Equal sign command injection
        $cell1 = "=cmd|' /C calc'!A0";
        $sanitized1 = Reports::sanitizeCsvCell($cell1);
        $this->assertTrue(str_starts_with($sanitized1, "'="), "Equal sign formula must be prepended with single quote");

        // 2. Plus sign formula
        $cell2 = "+12345+SUM(A1:A5)";
        $sanitized2 = Reports::sanitizeCsvCell($cell2);
        $this->assertTrue(str_starts_with($sanitized2, "'+"), "Plus sign formula must be prepended with single quote");

        // 3. Minus sign formula
        $cell3 = "-2+5";
        $sanitized3 = Reports::sanitizeCsvCell($cell3);
        $this->assertTrue(str_starts_with($sanitized3, "'-"), "Minus sign formula must be prepended with single quote");

        // 4. At sign formula
        $cell4 = "@SUM(A1:A10)";
        $sanitized4 = Reports::sanitizeCsvCell($cell4);
        $this->assertTrue(str_starts_with($sanitized4, "'@"), "At sign formula must be prepended with single quote");

        // 5. Tab / Carriage return injection
        $cell5 = "\tcmd.exe";
        $sanitized5 = Reports::sanitizeCsvCell($cell5);
        $this->assertTrue(str_starts_with($sanitized5, "'\t"), "Tab injection must be prepended with single quote");

        // 6. Normal safe text
        $cell6 = "Metin2 Game Server CH1";
        $sanitized6 = Reports::sanitizeCsvCell($cell6);
        $this->assertSame("Metin2 Game Server CH1", $sanitized6, "Normal text must not be altered");

        // 7. Text containing commas and quotes
        $cell7 = 'Hello, "World"';
        $sanitized7 = Reports::sanitizeCsvCell($cell7);
        $this->assertSame('"Hello, ""World"""', $sanitized7, "Quotes and commas must follow standard CSV escaping");

        // 8. Secret masking inside CSV cell
        $cell8 = "Database connection: --password=SuperSecretPassword123";
        $sanitized8 = Reports::sanitizeCsvCell($cell8);
        $this->assertFalse(str_contains($sanitized8, "SuperSecretPassword123"), "Secrets must be masked in CSV cells");
    }

    public function testCsvExportFormatAndUtf8Bom(): void
    {
        $csvSummary = Reports::exportCsv('summary', '7d');
        // Excel UTF-8 BOM is EF BB BF
        $this->assertTrue(str_starts_with($csvSummary, "\xEF\xBB\xBF"), "CSV export must begin with UTF-8 BOM for Excel");
        $this->assertTrue(str_contains($csvSummary, "Rapor Dönemi"), "CSV summary must include header/rows in Turkish");

        $csvTasks = Reports::exportCsv('tasks', '7d');
        $this->assertTrue(str_starts_with($csvTasks, "\xEF\xBB\xBF"), "Tasks CSV must start with BOM");
        $this->assertTrue(str_contains($csvTasks, "Görev Adı"), "Tasks CSV must include column headers");
    }

    public function testTempCleanupSafety(): void
    {
        $tmpDir = Config::storage('tmp');
        if (!is_dir($tmpDir)) {
            @mkdir($tmpDir, 0755, true);
        }

        $oldFile = $tmpDir . '/test_old_orphan_' . uniqid() . '.tmp';
        $recentFile = $tmpDir . '/test_recent_' . uniqid() . '.tmp';
        $hiddenFile = $tmpDir . '/.keep_test_' . uniqid();

        file_put_contents($oldFile, 'old temporary garbage');
        file_put_contents($recentFile, 'fresh temporary working data');
        file_put_contents($hiddenFile, 'hidden protect');

        // Set modification time of oldFile to 3 days ago (259200s ago)
        touch($oldFile, time() - 259200);
        // Set modification time of recentFile to now
        touch($recentFile, time());
        touch($hiddenFile, time() - 259200);

        try {
            $res = Worker::tempCleanupTask();

            $this->assertTrue($res['ok']);
            $this->assertTrue($res['deleted_files'] >= 1, "Must delete at least the old file");
            $this->assertFalse(file_exists($oldFile), "Old temp file must be deleted");
            $this->assertTrue(file_exists($recentFile), "Recent temp file must be preserved");
            $this->assertTrue(file_exists($hiddenFile), "Hidden dotfiles must be preserved");
        } finally {
            @unlink($oldFile);
            @unlink($recentFile);
            @unlink($hiddenFile);
        }
    }

    public function testReportsSummaryHandlesEmptyAndMissingData(): void
    {
        $summary = Reports::summary('24h');

        $this->assertSame('24h', $summary['period']);
        $this->assertNotEmpty($summary['generated_at']);

        // Uptime stats
        $this->assertTrue(isset($summary['uptime']['uptime_pct']));
        $this->assertTrue($summary['uptime']['uptime_pct'] >= 0.0 && $summary['uptime']['uptime_pct'] <= 100.0);
        $this->assertTrue(is_array($summary['uptime']['outages']));

        // Metrics trends
        $this->assertTrue(isset($summary['metrics_trends']['avg_cpu']));
        $this->assertTrue(isset($summary['metrics_trends']['avg_ram']));
        $this->assertTrue(isset($summary['metrics_trends']['avg_disk']));

        // Backup stats
        $this->assertTrue(isset($summary['backups']['success_rate']));
        $this->assertTrue(is_array($summary['backups']['backups']));

        // Security events
        $this->assertTrue(isset($summary['security']['count']));
        $this->assertTrue(is_array($summary['security']['events']));

        // Task stats
        $this->assertTrue(isset($summary['tasks']['total_runs']));
        $this->assertTrue(isset($summary['tasks']['success_rate']));
    }

    public function testScheduledTasksMigrationContainsAllSevenTasks(): void
    {
        $ref = new \ReflectionMethod(Db::class, 'migrations');
        $ref->setAccessible(true);
        $migrations = $ref->invoke(null);

        $allSql = '';
        foreach ($migrations as $sqls) {
            $allSql .= ' ' . implode(' ', $sqls);
        }

        $expectedTasks = [
            'watchdog',
            'server_metrics',
            'scheduled_backup',
            'backup_integrity_check',
            'update_check',
            'log_analysis',
            'temp_cleanup',
            'report_generation',
        ];

        foreach ($expectedTasks as $taskName) {
            $this->assertTrue(
                str_contains($allSql, "'{$taskName}'"),
                "Migration SQL must register scheduled task: {$taskName}"
            );
        }
    }
}
