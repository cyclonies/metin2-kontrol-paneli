<?php
declare(strict_types=1);

namespace Tests;

use M2\AutoPack;
use M2\Build;
use M2\Config;
use M2\FileHistory;
use PHPUnit\Framework\TestCase;

/**
 * Güvenlik denetiminde bulunan açıkların kapandığını ve yeni özelliklerin sözleşmesini doğrular.
 */
final class PanelHardeningTest extends TestCase
{
    /**
     * Sürüm numarası yol gezinmesine izin vermez.
     *
     * Eski desen yalnızca eğik çizgiyi engelliyordu; '..' ve '.' desene uyuyordu, bu yüzden
     * activate('..') yayın klasörünün bir üstüne çıkabiliyordu.
     */
    public function testActivateRejectsPathTraversalVersions(): void
    {
        foreach (['..', '.', '...', '....', '../', 'a.b', '0.0.0.1.2.3', '', ' ', '0,0,0,1'] as $bad) {
            $threw = false;
            try {
                AutoPack::activate($bad, []);
            } catch (\Throwable) {
                $threw = true;
            }
            $this->assertTrue($threw, "reddedilmeliydi: '" . $bad . "'");
        }
    }

    /** Yayın klasörü panelin kendi dosyalarını veya sistem dizinlerini gösteremez. */
    public function testPublicDirRejectsDangerousPaths(): void
    {
        $appRoot = dirname(__DIR__);

        foreach (['/', '/etc', '/root', '/usr', '/var/www', '/var/www/vhosts', '/home', '/tmp',
                  $appRoot, dirname($appRoot), 'relative/path', '/var/www/../etc',
                  Config::storage(''), Config::storage('backups')] as $bad) {
            $threw = false;
            try {
                AutoPack::assertSafePublicDir($bad);
            } catch (\Throwable) {
                $threw = true;
            }
            $this->assertTrue($threw, "reddedilmeliydi: '" . $bad . "'");
        }

        // Varsayılan yayın klasörü ve ayrı bir alan adı klasörü kabul edilir.
        AutoPack::assertSafePublicDir(Config::storage(AutoPack::PUBLIC_DIR));
        AutoPack::assertSafePublicDir('/var/www/vhosts/ornek.com/patcher.ornek.com');
        $this->assertTrue(true);
    }

    /** Kurulum yedeği dışındaki bir yol geri yüklenemez (rastgele dosya kopyalanamaz). */
    public function testRollbackRejectsNonBackupPaths(): void
    {
        foreach (['/etc/passwd', '/usr/home/game1/game', '/tmp/x.bak-2026', '/a/b.bak-20260101-9999',
                  '/a/b.bak-20260101-010101/../../etc/passwd', 'relative.bak-20260101-010101',
                  '/a/b.bak-2026-01-01', '/a/b.BAK-20260101-010101'] as $bad) {
            $threw = false;
            try {
                Build::backupTargetFor($bad);
            } catch (\Throwable) {
                $threw = true;
            }
            $this->assertTrue($threw, "reddedilmeliydi: '" . $bad . "'");
        }

        // Geçerli bir yedek yolu, ait olduğu hedefi verir.
        $this->assertSame('/usr/home/game1/game', Build::backupTargetFor('/usr/home/game1/game.bak-20261107-203000'));
    }

    /** Dosya geçmişi: içerik bayt bayt saklanır, CRLF ve kodlama korunur. */
    public function testFileHistoryKeepsBytesExactly(): void
    {
        $server = ['id' => 'unit-test-srv'];
        $path = '/unit-test/conf.txt';

        try {
            $v1 = "HOSTNAME: CH1\r\nPORT: 13000\r\n";
            $v2 = "HOSTNAME: CH1\r\nPORT: 13001\r\n";

            $id1 = FileHistory::snapshot($server, $path, $v1, ['username' => 'test']);
            FileHistory::snapshot($server, $path, $v2, ['username' => 'test']);

            $this->assertNotEmpty($id1);
            $this->assertSame($v1, FileHistory::content($server, $path, (string) $id1), 'bayt bayt aynı olmalı');
            $this->assertSame(2, count(FileHistory::versions($server, $path)));

            // Aynı içerik tekrar saklanmaz.
            $this->assertNull(FileHistory::snapshot($server, $path, $v2, ['username' => 'test']));
        } finally {
            FileHistory::forget($server, $path);
        }
    }

    /** Geçmiş sürüm kimliği doğrulanır: yol gezinmesi engellenir. */
    public function testFileHistoryRejectsBadVersionIds(): void
    {
        $server = ['id' => 'unit-test-srv'];

        foreach (['../../etc/passwd', 'latest', '20260101-010101-ZZZZZZ', '20260101-010101', '..'] as $bad) {
            $threw = false;
            try {
                FileHistory::content($server, '/unit-test/x.txt', $bad);
            } catch (\Throwable) {
                $threw = true;
            }
            $this->assertTrue($threw, "reddedilmeliydi: '" . $bad . "'");
        }
    }

    /** Test yapılandırması, crclist'i olmayan bir sürüm için yazılamaz. */
    public function testTestConfigRequiresPackagedVersion(): void
    {
        $msg = '';
        try {
            AutoPack::writeTestConfig('9.9.9.8');
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
        }
        $this->assertStringContainsString('crclist', $msg);
    }

    /** Test yapılandırması canlı config'e dokunmaz, ayarları ondan devralır. */
    public function testTestConfigDoesNotTouchLiveConfig(): void
    {
        $pub = AutoPack::publicDir();
        $version = '9.9.9.7';
        $verDir = $pub . '/' . $version;
        $livePath = $pub . '/metin2torrent.config.xml';
        $backup = is_file($livePath) ? (string) file_get_contents($livePath) : null;

        $live = '<torrent_config notice_url="https://ornek.test/kurallar/" port_range="6881~6891">' . "\n"
            . '  <foreground_patch crcpatch_url="https://ornek.test/" crcversion="1.0.0.0"/>' . "\n"
            . '</torrent_config>' . "\n";

        try {
            @mkdir($verDir, 0755, true);
            file_put_contents($verDir . '/crclist', "aabbccdd 10 0 0 pack/root.epk\r\n");
            file_put_contents($livePath, $live);

            $res = AutoPack::writeTestConfig($version);
            $test = (string) file_get_contents($res['path']);

            $this->assertSame($live, (string) file_get_contents($livePath), 'canlı config değişmemeli');
            $this->assertStringContainsString('crcversion="' . $version . '"', $test);
            $this->assertStringContainsString('notice_url="https://ornek.test/kurallar/"', $test, 'launcher ayarları devralınmalı');
            $this->assertStringContainsString('port_range="6881~6891"', $test);

            $st = AutoPack::testConfigStatus();
            $this->assertTrue($st['exists']);
            $this->assertSame($version, $st['version']);

            AutoPack::removeTestConfig();
            $this->assertFalse(AutoPack::testConfigStatus()['exists']);
        } finally {
            AutoPack::removeTestConfig();
            @unlink($verDir . '/crclist');
            @rmdir($verDir);
            if ($backup === null) {
                @unlink($livePath);
            } else {
                @file_put_contents($livePath, $backup);
            }
        }
    }

    /** Telemetri: erişim kaydından sürüm başına istemci ve hata sayısı çıkarılır. */
    public function testTelemetryParsesAccessLog(): void
    {
        $log = sys_get_temp_dir() . '/m2telem_' . bin2hex(random_bytes(4)) . '.log';
        $now = time();
        $stamp = static fn(int $ago): string => date('d/M/Y:H:i:s O', $now - $ago);

        $lines = [];
        foreach (range(1, 5) as $i) {
            $lines[] = "10.0.0.{$i} - - [{$stamp(600)}] \"GET /metin2torrent.config.xml HTTP/1.1\" 200 612 \"-\" \"Launcher\"";
            $lines[] = "10.0.0.{$i} - - [{$stamp(500)}] \"GET /0.0.5.1/crclist HTTP/1.1\" 200 1000 \"-\" \"Launcher\"";
            $lines[] = "10.0.0.{$i} - - [{$stamp(400)}] \"GET /0.0.5.1/pack/root.epk.lz HTTP/1.1\" 200 5000000 \"-\" \"Launcher\"";
        }
        $lines[] = "10.0.9.9 - - [{$stamp(300)}] \"GET /0.0.5.1/pack/yok.epk.lz HTTP/1.1\" 404 162 \"-\" \"Launcher\"";
        $lines[] = "10.0.8.8 - - [{$stamp(200)}] \"GET /0.0.4.0/crclist HTTP/1.1\" 206 500 \"-\" \"Launcher\"";
        // Pencere dışında kalmalı
        $lines[] = "10.0.7.7 - - [{$stamp(864000)}] \"GET /metin2torrent.config.xml HTTP/1.1\" 200 612 \"-\" \"Launcher\"";

        file_put_contents($log, implode("\n", $lines) . "\n");

        try {
            $t = AutoPack::telemetry(24, 20971520, $log);

            $this->assertTrue($t['available']);
            $this->assertSame(5, $t['launcher_clients'], 'eski kayıt sayılmamalı');
            $this->assertSame(1, $t['errors']);
            $this->assertSame(1, $t['partial_responses']);

            $byVersion = [];
            foreach ($t['versions'] as $v) {
                $byVersion[$v['version']] = $v;
            }

            $this->assertSame(6, $byVersion['0.0.5.1']['clients'], '5 indiren + 1 hata alan');
            $this->assertSame(5, $byVersion['0.0.5.1']['crclist_hits']);
            $this->assertSame(6, $byVersion['0.0.5.1']['file_hits']);
            $this->assertSame(1, $byVersion['0.0.5.1']['errors']);
            $this->assertSame(1, $byVersion['0.0.4.0']['clients']);
        } finally {
            @unlink($log);
        }
    }

    /** Telemetri, erişim kaydı okunamadığında hata atmaz, sebebini bildirir. */
    public function testTelemetryReportsMissingLogGracefully(): void
    {
        $t = AutoPack::telemetry(24, 1024, '/nonexistent/path/access_log');
        $this->assertTrue($t['ok']);
        // Ortamda gerçek bir kayıt dosyası bulunabilir; bulunmazsa sebep bildirilir.
        if ($t['available'] === false) {
            $this->assertNotEmpty($t['reason']);
        } else {
            $this->assertNotEmpty($t['log']);
        }
    }

    /** ZIP açma sınırları tanımlı ve makul. */
    public function testZipLimitsAreDefined(): void
    {
        $this->assertTrue(AutoPack::ZIP_MAX_ENTRIES > 1000);
        $this->assertTrue(AutoPack::ZIP_MAX_TOTAL_BYTES >= 1073741824, 'client paketleri için en az 1 GB olmalı');
    }
}
