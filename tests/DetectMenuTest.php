<?php
declare(strict_types=1);

namespace Tests;

use M2\Detect;
use PHPUnit\Framework\TestCase;

/**
 * Menü tarzı yönetim betiklerinin (tek admin.sh + sayı parametresi) algılanması.
 */
final class DetectMenuTest extends TestCase
{
    public function testParsesBracketStyleMenu(): void
    {
        $menus = Detect::parseMenus([
            "/usr/home/admin.sh\t[1] Sunucuyu Başlat          [5] Yedek Oluştur",
            "/usr/home/admin.sh\t[2] Sunucuyu Kapat           [6] Source( Kaynak) DERLE (Tree)",
            "/usr/home/admin.sh\t[3] Günlük Log/Core Dosyalarını Temizle   [7] HATA AYIKLAMA(Tree)",
        ]);

        $this->assertSame(['start' => 1, 'stop' => 2, 'clear' => 3], $menus['/usr/home/admin.sh']);
    }

    public function testParsesDashStyleMenu(): void
    {
        $menus = Detect::parseMenus([
            "/usr/home/admin.sh\t1 - Sunucuyu başlat",
            "/usr/home/admin.sh\t2 - Sunucuyu durdur",
            "/usr/home/admin.sh\t3 - Logları temizle",
            "/usr/home/admin.sh\t4 - Quest derle",
        ]);

        $this->assertSame(1, $menus['/usr/home/admin.sh']['start']);
        $this->assertSame(2, $menus['/usr/home/admin.sh']['stop']);
        $this->assertSame(3, $menus['/usr/home/admin.sh']['clear']);
    }

    public function testIgnoresLinesWithoutAKnownAction(): void
    {
        $menus = Detect::parseMenus([
            "/usr/home/admin.sh\t8 - Sistem Durumu",
            "/usr/home/admin.sh\t9 - Çıkış",
            "/usr/home/admin.sh\tgecersiz satir",
            "",
        ]);

        $this->assertFalse(isset($menus["/usr/home/admin.sh"]), "Bilinen islem yoksa kayit olusmamali");
    }

    public function testFirstOccurrenceWinsPerAction(): void
    {
        $menus = Detect::parseMenus([
            "/usr/home/admin.sh\t1 - Sunucuyu başlat",
            "/usr/home/admin.sh\t7 - Sunucuyu başlat (hata ayiklama)",
        ]);

        $this->assertSame(1, $menus['/usr/home/admin.sh']['start']);
    }

    public function testSeparateFilesAreKeptApart(): void
    {
        $menus = Detect::parseMenus([
            "/usr/home/admin.sh\t3 - Logları temizle",
            "/opt/metin2/yonetim.sh\t5 - Logları temizle",
        ]);

        $this->assertSame(3, $menus['/usr/home/admin.sh']['clear']);
        $this->assertSame(5, $menus['/opt/metin2/yonetim.sh']['clear']);
    }
}
