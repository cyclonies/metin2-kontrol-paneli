<?php
declare(strict_types=1);

namespace Tests;

use M2\AutoPack;
use PHPUnit\Framework\TestCase;

/**
 * Yayın akışı: paketleme ile canlıya alma ayrıdır.
 *
 * Oyuncuların hangi sürümü gördüğünü metin2torrent.config.xml içindeki crcversion belirler.
 * Bu yüzden yeni sürüm hazırlanır ama onaylanana kadar kimse görmez; onay tek bir değeri
 * değiştirir ve geri alma da aynı yoldan yapılır.
 */
final class AutoPackReleaseFlowTest extends TestCase
{
    /** Canlı config'in gerçek yapısı (notice, port, seeding, patcher exe tanımı dahil). */
    private const LIVE_CONFIG = '<torrent_config notice_ver="1" notice_url="https://ornek.test/kurallar/"'
        . ' notice_width="680" notice_height="500" port_range="6881~6891"'
        . ' bandwidth_range="5:10:25:50:75:100:150:200:250:500:1000" foreground_speed="0"'
        . ' background_speed="10" run_path="metin2.bin" max_uploads_per_session="16"'
        . ' max_connections_per_session="200" max_uploads_per_torrent="4"'
        . ' max_connections_per_torrent="50" seeding_duration="21600" cur_patcher_path="metin2.exe"'
        . ' new_patcher_path="metin2.exe" new_patcher_crc32="0x7c81fbec">' . "\n"
        . '  <foreground_patch crcpatch_url="https://ornek.test/" crcversion="0.0.0.1"/>' . "\n"
        . '</torrent_config>' . "\n";

    private string $dir = '';
    private string $origStorage = '';

    public function setUp(): void
    {
        $this->origStorage = (string) \M2\Config::get('storage_path');
        $this->dir = sys_get_temp_dir() . '/m2ap_' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0777, true);
        \M2\Config::set('storage_path', $this->dir . '/storage');
    }

    public function tearDown(): void
    {
        if ($this->origStorage !== '') {
            \M2\Config::set('storage_path', $this->origStorage);
        }
        if ($this->dir !== '' && is_dir($this->dir)) {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($items as $item) {
                if ($item->isDir()) {
                    @rmdir($item->getPathname());
                } else {
                    @unlink($item->getPathname());
                }
            }
            @rmdir($this->dir);
        }
    }

    /**
     * Var olan config ezilmez: launcher ayarları korunur, yalnızca sürüm ve adres güncellenir.
     */
    public function testExistingConfigIsPreservedAndOnlyVersionChanges(): void
    {
        file_put_contents($this->dir . '/metin2torrent.config.xml', self::LIVE_CONFIG);

        $res = AutoPack::writeConfigXml($this->dir, 'https://ornek.test/', '0.0.0.9');
        $this->assertSame('preserved', $res['mode']);

        $after = (string) file_get_contents($this->dir . '/metin2torrent.config.xml');

        foreach ([
            'notice_url' => 'https://ornek.test/kurallar/',
            'port_range' => '6881~6891',
            'seeding_duration' => '21600',
            'new_patcher_crc32' => '0x7c81fbec',
            'cur_patcher_path' => 'metin2.exe',
            'run_path' => 'metin2.bin',
            'max_connections_per_session' => '200',
        ] as $attr => $expected) {
            $this->assertSame($expected, $this->attr($after, $attr), "$attr korunmalı");
        }

        $this->assertSame('0.0.0.9', $this->attr($after, 'crcversion'));
        $this->assertSame('https://ornek.test/', $this->attr($after, 'crcpatch_url'));
    }

    /** Config yoksa sıfırdan üretilir (ilk kurulum). */
    public function testConfigIsGeneratedWhenMissing(): void
    {
        $res = AutoPack::writeConfigXml($this->dir, 'https://ornek.test/', '0.0.0.3');
        $this->assertSame('generated', $res['mode']);

        $xml = (string) file_get_contents($this->dir . '/metin2torrent.config.xml');
        $this->assertSame('0.0.0.3', $this->attr($xml, 'crcversion'));
        $this->assertStringContainsString('<foreground_patch', $xml);
    }

    /** Aynı dosya üzerinde arka arkaya sürüm güncellemesi ayarları bozmaz. */
    public function testRepeatedUpdatesDoNotDegradeConfig(): void
    {
        file_put_contents($this->dir . '/metin2torrent.config.xml', self::LIVE_CONFIG);

        foreach (['0.0.0.2', '0.0.0.3', '0.0.0.2'] as $v) {
            AutoPack::writeConfigXml($this->dir, 'https://ornek.test/', $v);
        }

        $after = (string) file_get_contents($this->dir . '/metin2torrent.config.xml');
        $this->assertSame('0.0.0.2', $this->attr($after, 'crcversion'), 'geri alma da tek değer değiştirir');
        $this->assertSame('6881~6891', $this->attr($after, 'port_range'));
        $this->assertSame('metin2.bin', $this->attr($after, 'run_path'));
        $this->assertSame(1, substr_count($after, '<foreground_patch'), 'etiket çoğalmamalı');
    }

    /** crclist üretilmemiş bir sürüm canlıya alınamaz. */
    public function testActivateRefusesVersionWithoutCrclist(): void
    {
        $msg = '';
        try {
            AutoPack::activate('9.9.9.9', ['id' => 1, 'username' => 'test']);
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
        }
        $this->assertStringContainsString('crclist bulunamadı', $msg);
    }

    /** Sürüm numarası doğrulanır (yol gezinmesi engellenir). */
    public function testActivateRejectsInvalidVersionStrings(): void
    {
        foreach (['../../etc', 'sürüm 1', ''] as $bad) {
            $threw = false;
            try {
                AutoPack::activate($bad, []);
            } catch (\Throwable) {
                $threw = true;
            }
            $this->assertTrue($threw, "reddedilmeliydi: '$bad'");
        }
    }

    /**
     * Yarıda kesilen yayın: üretilmiş parçalar korunur, iş kaldığı yerden devam eder
     * ve tamamlanmayan sürüm canlıya alınamaz.
     */
    public function testInterruptedPublishResumesAndCannotGoLive(): void
    {
        $staging = \M2\Config::storage(AutoPack::STAGING_DIR);
        $publicDir = AutoPack::publicDir();
        $version = '0.0.9.1';
        $verDir = $publicDir . '/' . $version;

        $backup = [];
        foreach ([AutoPack::STATE_FILE, AutoPack::JOB_FILE, AutoPack::PUBLIC_DIR . '/metin2torrent.config.xml'] as $rel) {
            $path = \M2\Config::storage($rel);
            $backup[$path] = is_file($path) ? (string) file_get_contents($path) : null;
            @unlink($path);
        }

        AutoPack::initDirectories();
        @mkdir($staging . '/pack', 0755, true);
        $files = [];
        foreach (['pack/a.epk', 'pack/b.epk', 'pack/c.epk'] as $i => $rel) {
            $files[] = $staging . '/' . $rel;
            file_put_contents($staging . '/' . $rel, str_repeat('EPK_' . $i, 2048));
        }

        try {
            $start = AutoPack::publishStart($version, 'kesintili yayın testi', ['username' => 'test']);
            $this->assertSame($version, (string) $start['version']);
            $queued = (int) $start['total_files'];
            $this->assertTrue($queued >= 3, 'kuyruk en az test dosyalarını içermeli');
            $this->assertTrue(is_file($verDir . '/' . AutoPack::INCOMPLETE_MARKER), 'yarım kalma işareti konmalı');

            // Tek dosya işlenecek kadar bütçe ver: iş bitmemeli.
            $step = AutoPack::publishStep(0);
            $this->assertFalse((bool) $step['finished'], 'bütçe dolunca iş durmalı');
            $this->assertTrue(
                $step['done_files'] >= 1 && $step['done_files'] < $queued,
                'kısmi işlenmiş olmalı, gelen: ' . $step['done_files'] . '/' . $queued
            );

            // Tamamlanmamış sürüm canlıya alınamaz.
            $msg = '';
            try {
                AutoPack::activate($version, ['username' => 'test']);
            } catch (\Throwable $e) {
                $msg = $e->getMessage();
            }
            $this->assertStringContainsString('tamamlanmamış', $msg);

            // Aynı sürümle yeniden başlatmak işi sıfırlamaz, kaldığı yerden devam eder.
            $again = AutoPack::publishStart($version, 'kesintili yayın testi', ['username' => 'test']);
            $this->assertTrue((bool) ($again['resumed'] ?? false), 'yarıda kalan iş devralınmalı');
            $this->assertSame($step['done_files'], $again['done_files'], 'ilerleme korunmalı');

            // Bitir: işaret kalkar ve sürüm canlıya alınabilir olur.
            do {
                $res = AutoPack::publishStep(86400);
            } while (empty($res['finished']));

            $this->assertSame($queued, (int) $res['total_files']);
            $this->assertFalse(is_file($verDir . '/' . AutoPack::INCOMPLETE_MARKER), 'işaret kaldırılmalı');
            $this->assertTrue(is_file($verDir . '/crclist'));
            $this->assertTrue((bool) AutoPack::activate($version, ['username' => 'test'])['ok']);
        } finally {
            foreach ($files as $f) {
                @unlink($f);
            }
            foreach ($backup as $path => $content) {
                if ($content === null) {
                    @unlink($path);
                } else {
                    @file_put_contents($path, $content);
                }
            }
            @unlink(\M2\Config::storage(AutoPack::HISTORY_DIR . '/' . $version . '.json'));
            foreach (glob($verDir . '/pack/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($verDir . '/pack');
            foreach (glob($verDir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @unlink($verDir . '/' . AutoPack::INCOMPLETE_MARKER);
            @rmdir($verDir);
        }
    }

    private function attr(string $xml, string $name): ?string
    {
        return preg_match('/\b' . preg_quote($name, '/') . '="([^"]*)"/', $xml, $m) ? $m[1] : null;
    }
}
