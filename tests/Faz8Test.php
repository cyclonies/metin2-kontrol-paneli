<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 * Faz 8 Birim Testleri: Sunucu Kimlik Kartı (Server Identity Card)
 */
declare(strict_types=1);

namespace Tests;

use M2\ServerCard;
use M2\Users;
use M2\Db;
use M2\Worker;
use PHPUnit\Framework\TestCase;

final class Faz8Test extends TestCase
{
    public function testParseOsKernel(): void
    {
        $unameFb = "FreeBSD srv01.example.test 13.2-RELEASE-p4 FreeBSD 13.2-RELEASE-p4 amd64";
        $fbVer = "13.2-RELEASE-p4\n13.2-RELEASE-p4";
        $resFb = ServerCard::parseOsKernel($unameFb, $fbVer);

        $this->assertTrue($resFb['os'] === 'FreeBSD', "OS FreeBSD olarak algılanmalı");
        $this->assertTrue($resFb['release'] === '13.2-RELEASE-p4', "Sürüm 13.2-RELEASE-p4 olmalı");
        $this->assertTrue($resFb['arch'] === 'amd64', "Mimari amd64 olmalı");
        $this->assertTrue($resFb['freebsd_kernel'] === '13.2-RELEASE-p4', "Kernel sürümü eşleşmeli");
        $this->assertTrue($resFb['freebsd_userland'] === '13.2-RELEASE-p4', "Userland sürümü eşleşmeli");

        $unameLinux = "Linux srv02.example.test 5.15.0-88-generic #98-Ubuntu SMP Mon Oct 2 15:18:56 UTC 2023 x86_64";
        $resLinux = ServerCard::parseOsKernel($unameLinux, '');
        $this->assertTrue($resLinux['os'] === 'Linux', "OS Linux olarak algılanmalı");
        $this->assertTrue($resLinux['arch'] === 'x86_64', "Linux mimarisi x86_64 olmalı");
    }

    public function testParseCpuRam(): void
    {
        $sysctlOut = "Intel(R) Xeon(R) CPU E5-2680 v4 @ 2.40GHz\n8\n17179869184";
        $res = ServerCard::parseCpuRam($sysctlOut);

        $this->assertTrue(str_contains($res['cpu_model'], 'Intel(R) Xeon(R)'), "CPU modeli çözülmeli");
        $this->assertTrue($res['cpu_cores'] === 8, "CPU çekirdek sayısı 8 olmalı");
        $this->assertTrue($res['ram_bytes'] === 17179869184, "RAM bayt değeri 17179869184 olmalı");
        $this->assertTrue(str_contains($res['ram_formatted'], '16 GB'), "RAM 16 GB olarak biçimlendirilmeli");

        // Named sysctl format
        $namedSysctl = "hw.model: AMD EPYC 7763 64-Core Processor\nhw.ncpu: 16\nhw.physmem: 34359738368";
        $resNamed = ServerCard::parseCpuRam($namedSysctl);
        $this->assertTrue(str_contains($resNamed['cpu_model'], 'AMD EPYC'), "İsimli sysctl CPU modeli çözülmeli");
        $this->assertTrue($resNamed['cpu_cores'] === 16, "İsimli sysctl çekirdek 16 olmalı");
        $this->assertTrue(str_contains($resNamed['ram_formatted'], '32 GB'), "RAM 32 GB olmalı");
    }

    public function testParseDisks(): void
    {
        $dfOut = "Filesystem  1K-blocks    Used    Avail Capacity  Mounted on\n" .
                 "/dev/ada0p2  40616140 8521030 28845819    23%    /\n" .
                 "zroot/var    10485760 1048576  9437184    10%    /var";
        $disks = ServerCard::parseDisks($dfOut);

        $this->assertTrue(count($disks) === 2, "2 disk satırı ayrıştırılmalı");
        $this->assertTrue($disks[0]['filesystem'] === '/dev/ada0p2', "Dosya sistemi adı eşleşmeli");
        $this->assertTrue($disks[0]['capacity_pct'] === 23, "Doluluk yüzdesi 23 olmalı");
        $this->assertTrue($disks[0]['mounted_on'] === '/', "Bağlantı noktası / olmalı");
        $this->assertTrue($disks[1]['capacity_pct'] === 10, "ZFS var doluluk yüzdesi 10 olmalı");
    }

    public function testParseNetworkInterfacesAndIpMasking(): void
    {
        $ifconfigOut = <<<EOT
em0: flags=8843<UP,BROADCAST,RUNNING,SIMPLEX,MULTICAST> metric 0 mtu 1500
	options=810099<RXCSUM,VLAN_MTU,VLAN_HWTAGGING,VLAN_HWCSUM,TSO4>
	ether 08:00:27:12:34:56
	inet 192.168.1.150 netmask 0xffffff00 broadcast 192.168.1.255
	media: Ethernet autoselect (1000baseT <full-duplex>)
	status: active
lo0: flags=8049<UP,LOOPBACK,RUNNING,MULTICAST> metric 0 mtu 16384
	inet 127.0.0.1 netmask 0xff000000
	groups: lo
EOT;

        $masked = ServerCard::parseNetworkInterfaces($ifconfigOut, true);
        $this->assertTrue(count($masked) === 2, "2 arayüz ayrıştırılmalı");
        $this->assertTrue($masked[0]['name'] === 'em0', "İlk arayüz em0 olmalı");
        $this->assertTrue($masked[0]['status'] === 'active', "em0 durumu active olmalı");
        $this->assertTrue($masked[0]['mac'] === '08:00:27:12:34:56', "MAC adresi eşleşmeli");
        $this->assertTrue($masked[0]['ips'][0] === '192.168.***.***', "IP maskelenmiş olmalı: " . $masked[0]['ips'][0]);

        $unmasked = ServerCard::parseNetworkInterfaces($ifconfigOut, false);
        $this->assertTrue($unmasked[0]['ips'][0] === '192.168.1.150', "Maskesiz IP orijinal olmalı");
    }

    public function testParsePackages(): void
    {
        $pkgOut = "boost-all-1.81.0               FreeBSD Ports Collection Boost libraries\n" .
                 "gmake-4.3_2                    GNU version of make utility\n" .
                 "mysql57-server-5.7.42          Multithreaded SQL database\n" .
                 "python27-2.7.18_3              Python 2.7 interpreter";

        $pkgs = ServerCard::parsePackages($pkgOut);
        $this->assertTrue(count($pkgs) === 4, "4 paket ayrıştırılmalı");
        $this->assertTrue($pkgs[0]['name'] === 'boost-all', "Alfabetik sıralamada ilk boost-all olmalı");
        $this->assertTrue($pkgs[0]['version'] === '1.81.0', "boost-all sürümü 1.81.0 olmalı");
        $this->assertTrue($pkgs[2]['name'] === 'mysql57-server', "mysql57-server bulunmalı");
    }

    public function testParseListeningPorts(): void
    {
        $sockstat = "USER     COMMAND    PID   FD PROTO  LOCAL ADDRESS         FOREIGN ADDRESS\n" .
                    "root     sshd       840   3  tcp4   *:22                  *:*\n" .
                    "mysql    mysqld     1024  21 tcp4   *:3306                *:*\n" .
                    "root     game       2055  4  tcp4   *:13000               *:*";

        $ports = ServerCard::parseListeningPorts($sockstat);
        $this->assertTrue(count($ports) === 3, "3 port ayrıştırılmalı");
        $this->assertTrue($ports[0]['port'] === 22, "İlk port 22 olmalı (port sırasına göre)");
        $this->assertTrue($ports[0]['command'] === 'sshd', "Port 22 servisi sshd olmalı");
        $this->assertTrue($ports[1]['port'] === 3306, "İkinci port 3306 olmalı");
        $this->assertTrue($ports[2]['port'] === 13000, "Üçüncü port 13000 olmalı");
    }

    public function testParseCronAndMysql(): void
    {
        $cronOut = "# Metin2 Cron jobs\n" .
                   "0 4 * * * /root/backup.sh >/dev/null 2>&1\n" .
                   "\n" .
                   "*/10 * * * * /usr/local/bin/check_load.sh\n";

        $cron = ServerCard::parseCron($cronOut);
        $this->assertTrue(count($cron) === 2, "Yorum ve boşluklar atlanıp 2 cron satırı bulunmalı");
        $this->assertTrue(str_contains($cron[0], 'backup.sh'), "İlk cron girdisi backup.sh olmalı");

        $myVerOut = "mysql  Ver 15.1 Distrib 10.6.12-MariaDB, for FreeBSD13.2 (amd64) using  EditLine wrapper";
        $ver = ServerCard::parseMysqlVersion($myVerOut);
        $this->assertTrue($ver === '10.6.12-MariaDB', "MariaDB sürümü 10.6.12-MariaDB olarak çözülmeli: {$ver}");

        $myVer57 = "mysql  Ver 14.14 Distrib 5.7.42, for FreeBSD13.2 (amd64)";
        $ver57 = ServerCard::parseMysqlVersion($myVer57);
        $this->assertTrue($ver57 === '5.7.42', "MySQL 5.7 sürümü 5.7.42 olarak çözülmeli");
    }

    public function testServerCardCollectionWithMockSsh(): void
    {
        $mockSsh = new class {
            public function exec(string $cmd): string {
                if (str_starts_with($cmd, 'uname')) return "FreeBSD srv01 13.2-RELEASE-p4 amd64";
                if (str_starts_with($cmd, 'freebsd-version')) return "13.2-RELEASE-p4\n13.2-RELEASE-p4";
                if (str_starts_with($cmd, 'sysctl')) return "Intel Xeon\n4\n8589934592";
                if (str_starts_with($cmd, 'df')) return "Filesystem 1K-blocks Used Avail Capacity Mounted\n/dev/da0 20000000 5000000 15000000 25% /";
                if (str_starts_with($cmd, 'ifconfig')) return "em0: flags=8843<UP>\n ether 00:11:22:33:44:55\n inet 10.0.0.50 netmask 0xff000000\n status: active";
                if (str_starts_with($cmd, 'pkg')) return "gmake-4.3_2 GNU make\nboost-1.81 Boost";
                if (str_starts_with($cmd, 'sockstat')) return "USER COMMAND PID FD PROTO LOCAL ADDRESS FOREIGN ADDRESS\nroot game 100 4 tcp4 *:13000 *:*";
                if (str_starts_with($cmd, 'crontab')) return "0 2 * * * /bin/echo ok";
                if (str_starts_with($cmd, 'mysql')) return "mysql Ver 15.1 Distrib 10.6.12-MariaDB";
                if (str_starts_with($cmd, 'stat')) return "18874368 1700000000";
                if (str_starts_with($cmd, 'sha256')) return "e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855";
                if (str_starts_with($cmd, 'find')) return "42";
                return '';
            }
        };

        $card = ServerCard::collect($mockSsh, true);

        $this->assertTrue($card['os_kernel']['os'] === 'FreeBSD', "OS FreeBSD olmalı");
        $this->assertTrue($card['cpu_ram']['cpu_cores'] === 4, "CPU çekirdek 4 olmalı");
        $this->assertTrue(count($card['packages']) === 2, "2 paket toplanmalı");
        $this->assertTrue(count($card['listening_ports']) === 1, "1 port toplanmalı");
        $this->assertTrue($card['mysql_version'] === '10.6.12-MariaDB', "MySQL sürümü eşleşmeli");

        $hash = ServerCard::computeSummaryHash($card);
        $this->assertTrue(strlen($hash) === 64, "Summary hash 64 karakter SHA256 olmalı");
    }

    public function testDiffEngineDetection(): void
    {
        $card1 = [
            'packages' => [
                ['name' => 'boost-all', 'version' => '1.81.0'],
                ['name' => 'gmake', 'version' => '4.3_2'],
            ],
            'binaries' => [
                ['rel' => 'channel1/core1', 'sha256' => 'hash_bin_v1'],
            ],
            'configs' => [
                ['path' => 'channel1/core1/CONFIG', 'sha256' => 'hash_cfg_v1'],
            ],
            'listening_ports' => [
                ['port' => 13000, 'proto' => 'tcp4', 'command' => 'game'],
            ],
            'crontab' => ['0 4 * * * /backup.sh'],
        ];

        $card2 = [
            'packages' => [
                ['name' => 'boost-all', 'version' => '1.82.0'],
                ['name' => 'curl', 'version' => '8.4.0'],
            ],
            'binaries' => [
                ['rel' => 'channel1/core1', 'sha256' => 'hash_bin_v2'],
            ],
            'configs' => [
                ['path' => 'channel1/core1/CONFIG', 'sha256' => 'hash_cfg_v1'],
            ],
            'listening_ports' => [
                ['port' => 13000, 'proto' => 'tcp4', 'command' => 'game'],
                ['port' => 13001, 'proto' => 'tcp4', 'command' => 'game'],
            ],
            'crontab' => ['0 4 * * * /backup.sh', '*/5 * * * * /check.sh'],
        ];

        $diff = ServerCard::diff($card1, $card2);

        $this->assertTrue($diff['has_changes'] === true, "Değişiklik tespit edilmeli");
        $this->assertTrue(count($diff['packages']['added']) === 1 && $diff['packages']['added'][0]['name'] === 'curl', "curl paketi eklenmiş olmalı");
        $this->assertTrue(count($diff['packages']['removed']) === 1 && $diff['packages']['removed'][0]['name'] === 'gmake', "gmake paketi silinmiş olmalı");
        $this->assertTrue(count($diff['packages']['changed']) === 1 && $diff['packages']['changed'][0]['name'] === 'boost-all', "boost-all güncellenmiş olmalı");
        $this->assertTrue(count($diff['binaries']['changed']) === 1, "Binary hash değişimi tespit edilmeli");
        $this->assertTrue(count($diff['ports']['opened']) === 1 && $diff['ports']['opened'][0]['port'] === 13001, "Port 13001 yeni açılmış olmalı");
        $this->assertTrue(count($diff['cron']['added']) === 1, "Yeni cron satırı tespit edilmeli");

        $diffIdentical = ServerCard::diff($card1, $card1);
        $this->assertTrue($diffIdentical['has_changes'] === false, "Aynı kartlar arasında has_changes false olmalı");
    }

    public function testMarkdownAndJsonExport(): void
    {
        $card = [
            'collected_at' => 1700000000,
            'panel_version' => '1.0.0',
            'os_kernel' => ['os' => 'FreeBSD', 'release' => '13.2-RELEASE-p4', 'arch' => 'amd64', 'uname' => 'FreeBSD 13.2', 'freebsd_kernel' => '13.2', 'freebsd_userland' => '13.2'],
            'cpu_ram' => ['cpu_model' => 'Intel Xeon', 'cpu_cores' => 8, 'ram_bytes' => 17179869184, 'ram_formatted' => '16 GB'],
            'mysql_version' => '10.6.12-MariaDB',
            'disks' => [['filesystem' => '/dev/da0', 'total_mb' => 20000, 'used_mb' => 5000, 'avail_mb' => 15000, 'capacity_pct' => 25, 'mounted_on' => '/']],
            'interfaces' => [['name' => 'em0', 'status' => 'active', 'mac' => '00:11:22:33:44:55', 'ips' => ['192.168.***.***']]],
            'packages' => [['name' => 'gmake', 'version' => '4.3_2', 'comment' => 'GNU make']],
            'listening_ports' => [['user' => 'root', 'command' => 'game', 'pid' => 2000, 'proto' => 'tcp4', 'address' => '*:13000', 'port' => 13000]],
            'binaries' => [['name' => 'channel1/core1', 'bin' => 'game', 'size' => 15000000, 'mtime' => 1700000000, 'sha256' => 'abcdef123456']],
            'configs' => [['path' => 'channel1/core1/CONFIG', 'sha256' => '123456abcdef']],
            'counts' => ['quest_files' => 100, 'locale_files' => 500, 'packages_total' => 1, 'ports_total' => 1],
            'crontab' => ['0 3 * * * /backup.sh'],
        ];

        $md = ServerCard::export($card, 'markdown');
        $this->assertTrue(str_contains($md, '# Sunucu Kimlik Kartı'), "Markdown başlığı içermeli");
        $this->assertTrue(str_contains($md, 'FreeBSD 13.2-RELEASE-p4'), "İşletim sistemi markdown'da bulunmalı");
        $this->assertTrue(str_contains($md, '10.6.12-MariaDB'), "MySQL sürümü bulunmalı");
        $this->assertTrue(str_contains($md, 'channel1/core1'), "Binary bilgisi bulunmalı");

        $json = ServerCard::export($card, 'json');
        $decoded = json_decode($json, true);
        $this->assertTrue(is_array($decoded), "JSON geçerli bir diziye çözülmeli");
        $this->assertTrue($decoded['os_kernel']['os'] === 'FreeBSD', "JSON içeriği FreeBSD içermeli");
    }

    public function testCardMaskingAndNoSecrets(): void
    {
        $card = [
            'os_kernel' => ['os' => 'FreeBSD'],
            'configs' => [
                ['path' => 'db/conf.txt', 'sha256' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855'],
            ],
            'interfaces' => [
                ['name' => 'em0', 'status' => 'active', 'ips' => [ServerCard::maskIp('203.0.113.195')]],
            ],
        ];

        $json = json_encode($card);
        $this->assertTrue(!str_contains($json, '203.0.113.195'), "IP maskelenmiş olmalı, orijinal IP JSON'da bulunmamalı");
        $this->assertTrue(!str_contains(strtolower($json), 'password'), "Parola anahtarı bulunmamalı");
        $this->assertTrue(!str_contains(strtolower($json), 'private_key'), "Özel anahtar bulunmamalı");
    }

    public function testRoleMatrixAndViewerRestriction(): void
    {
        $viewerPerms = Users::perms('viewer');
        $this->assertTrue(!in_array('serverinfo.view', $viewerPerms, true), "İzleyici rolü serverinfo.view yetkisine sahip olmamalı!");

        $opPerms = Users::perms('operator');
        $this->assertTrue(in_array('serverinfo.view', $opPerms, true), "Operatör serverinfo.view yetkisine sahip olmalı");

        $adminPerms = Users::perms('admin');
        $this->assertTrue(in_array('serverinfo.view', $adminPerms, true), "Admin serverinfo.view yetkisine sahip olmalı");

        $sistemPerms = Users::perms('sistem');
        $this->assertTrue(in_array('serverinfo.view', $sistemPerms, true), "Sistem serverinfo.view yetkisine sahip olmalı");
    }

    public function testStaticScanNoWritingOrDestructiveCommands(): void
    {
        $code = file_get_contents(__DIR__ . '/../app/src/ServerCard.php');
        $dangerous = ['rm -', 'kill -9', 'pkill -9', 'chmod ', 'chown ', 'DROP ', 'DELETE ', 'TRUNCATE ', '> /dev/', '>> /'];

        foreach ($dangerous as $danger) {
            $this->assertTrue(!str_contains($code, $danger), "ServerCard.php içinde tehlikeli/yazıcı komut bulunmamalı: {$danger}");
        }
    }

    public function testTurkmmoQuickActionsRegistrationAndValidation(): void
    {
        $expected = ['quest', 'backup', 'cores', 'cleanall', 'db_backup', 'gen', 'search_ports', 'symlink', 'fullrestart', 'pkg_install'];
        foreach ($expected as $act) {
            $this->assertTrue(in_array($act, \M2\Control::QUICK_ACTIONS, true), "Hızlı işlem {$act} Control::QUICK_ACTIONS içinde kayıtlı olmalı");
        }
    }
}
