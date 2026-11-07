<?php
declare(strict_types=1);

namespace Tests;

use M2\AutoPack;
use M2\Config;
use PHPUnit\Framework\TestCase;

final class AutoPackTest extends TestCase
{
    private function initTestDirs(): array
    {
        AutoPack::initDirectories();
        return [
            Config::storage(AutoPack::STAGING_DIR),
            Config::storage(AutoPack::PUBLIC_DIR),
        ];
    }

    public function testDirectoryInitialization(): void
    {
        [$staging, $public] = $this->initTestDirs();
        $this->assertTrue(is_dir($staging), 'Staging dizini oluşturulmalıdır.');
        $this->assertTrue(is_dir($public), 'Public patch dizini oluşturulmalıdır.');
        $this->assertTrue(is_dir(Config::storage(AutoPack::HISTORY_DIR)), 'History dizini oluşturulmalıdır.');
    }

    public function testCalcCrc32AndCompression(): void
    {
        $this->initTestDirs();
        $tmpFile = tempnam(sys_get_temp_dir(), 'm2_test_');
        file_put_contents($tmpFile, 'METIN2_AUTOPACK_UNIT_TEST_SAMPLE_DATA_12345');

        $crcMeta = AutoPack::calcCrc32($tmpFile);
        $this->assertNotEmpty($crcMeta['crc32'], 'CRC32 boş olmamalıdır.');
        $this->assertEquals(strlen('METIN2_AUTOPACK_UNIT_TEST_SAMPLE_DATA_12345'), $crcMeta['size']);

        $tmpLz = tempnam(sys_get_temp_dir(), 'm2_lz_');
        $comp = AutoPack::compressFile($tmpFile, $tmpLz);
        $this->assertTrue($comp['ok']);
        $this->assertEquals($crcMeta['crc32'], $comp['crc32']);
        $this->assertGreaterThan(4, $comp['lz_size']);

        // .lz dosyasının ilk 4 baytını kontrol et (uncompressed size little-endian uint32 olmalı)
        $fh = fopen($tmpLz, 'rb');
        $header = fread($fh, 4);
        fclose($fh);
        $unpacked = unpack('Vsize', $header);
        $this->assertEquals($crcMeta['size'], $unpacked['size']);

        @unlink($tmpFile);
        @unlink($tmpLz);
    }

    public function testPublishAndRollbackWorkflow(): void
    {
        [$staging, $public] = $this->initTestDirs();

        // 1. Staging'e test dosyaları yerleştir
        $packDir = $staging . '/pack';
        if (!is_dir($packDir)) {
            @mkdir($packDir, 0755, true);
        }
        file_put_contents($packDir . '/root.epk', 'ROOT_EPK_V1_CONTENT');
        file_put_contents($staging . '/metin2client.bin', 'CLIENT_BIN_V1_CONTENT');

        // 2. Taramayı test et
        $scan = AutoPack::scanStaging();
        $this->assertGreaterThanOrEqual(2, $scan['summary']['total_files']);

        // 3. v0.0.0.1 Yayınla
        $pub1 = AutoPack::publish('0.0.0.1', 'v1 test sürümü', ['username' => 'test_admin']);
        $this->assertTrue($pub1['ok']);
        $this->assertEquals('0.0.0.1', $pub1['version']);

        // crclist kontrolü
        $crclistPath = $public . '/0.0.0.1/crclist';
        $this->assertTrue(is_file($crclistPath), 'crclist dosyası bulunmalıdır.');
        $content = file_get_contents($crclistPath);
        $this->assertStringContainsString('pack/root.epk', $content);
        $this->assertStringContainsString('metin2client.bin', $content);

        // XML kontrolü
        $xmlPath = $public . '/metin2torrent.config.xml';
        $this->assertTrue(is_file($xmlPath), 'metin2torrent.config.xml bulunmalıdır.');
        $xmlContent = file_get_contents($xmlPath);
        $this->assertStringContainsString('crcversion="0.0.0.1"', $xmlContent);

        // 4. v0.0.0.2 Güncelle ve Yayınla
        file_put_contents($packDir . '/root.epk', 'ROOT_EPK_V2_MODIFIED_CONTENT');
        $pub2 = AutoPack::publish('0.0.0.2', 'v2 güncellemesi', ['username' => 'test_admin']);
        $this->assertTrue($pub2['ok']);

        $xmlContent2 = file_get_contents($xmlPath);
        $this->assertStringContainsString('crcversion="0.0.0.2"', $xmlContent2);

        // 5. Rollback yap
        $roll = AutoPack::rollback('0.0.0.1', ['username' => 'test_admin']);
        $this->assertTrue($roll['ok']);
        $xmlContentRolled = file_get_contents($xmlPath);
        $this->assertStringContainsString('crcversion="0.0.0.1"', $xmlContentRolled);
    }

    public function testNewsGeneration(): void
    {
        $this->initTestDirs();
        $news = [
            'server_name' => 'Kraliyet Metin2',
            'badge' => 'Sezon 2',
            'articles' => [
                ['title' => 'Büyük Turnuva Başladı', 'date' => '07/11/2026', 'tag' => 'Turnuva', 'desc' => '1.ye 10.000 TL ödül!'],
            ],
        ];

        $saved = AutoPack::saveNews($news);
        $this->assertTrue($saved);

        $htmlPath = Config::storage(AutoPack::PUBLIC_DIR . '/patch/index.html');
        $this->assertTrue(is_file($htmlPath), 'index.html bulunmalıdır.');
        $html = file_get_contents($htmlPath);
        $this->assertStringContainsString('Kraliyet Metin2', $html);
        $this->assertStringContainsString('Büyük Turnuva Başladı', $html);

        $rootHtmlPath = Config::storage(AutoPack::PUBLIC_DIR . '/index.html');
        $this->assertTrue(is_file($rootHtmlPath), 'Root index.html de eşzamanlı olarak bulunmalıdır.');
    }

    public function testSaveSettingsAndUrlPersistence(): void
    {
        $this->initTestDirs();
        $targetUrl = 'https://patcher.ozantunc.com.tr/';
        $res = AutoPack::saveSettings($targetUrl, null, 'metin2client.bin');
        $this->assertEquals($targetUrl, $res['patch_url']);

        $this->assertEquals($targetUrl, AutoPack::getBaseUrl());
        $status = AutoPack::getStatus();
        $this->assertEquals($targetUrl, $status['base_url']);
        $this->assertEquals($targetUrl, $status['patch_url']);
    }
}
