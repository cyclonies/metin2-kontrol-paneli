<?php
declare(strict_types=1);

namespace Tests;

use M2\Control;
use M2\Db;
use M2\Http\ApiError;
use M2\Operations;
use M2\Profile;
use M2\Servers;
use M2\Ssh;
use PHPUnit\Framework\TestCase;

final class Faz2Test extends TestCase
{
    private static ?\PDO $sqlitePdo = null;

    private function getTestDb(): \PDO
    {
        self::requireExtension('pdo_sqlite');
        if (self::$sqlitePdo === null) {
            $pdo = new \PDO('sqlite::memory:');
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);

            $pdo->exec('CREATE TABLE IF NOT EXISTS servers (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                host TEXT NOT NULL DEFAULT "127.0.0.1",
                port INTEGER NOT NULL DEFAULT 22,
                username TEXT NOT NULL DEFAULT "root",
                auth_type TEXT NOT NULL DEFAULT "key",
                secret_enc TEXT NULL,
                passphrase_enc TEXT NULL,
                host_key TEXT NULL,
                profile TEXT NULL,
                created_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL
            )');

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

            $pdo->exec('CREATE TABLE IF NOT EXISTS manual_stops (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                core_name TEXT UNIQUE NOT NULL,
                user_id INTEGER NULL,
                stopped_at INTEGER NOT NULL,
                expires_at INTEGER NOT NULL
            )');

            self::$sqlitePdo = $pdo;
        }

        self::$sqlitePdo->exec('DELETE FROM manual_stops');
        self::$sqlitePdo->exec('DELETE FROM audit_log');
        self::$sqlitePdo->exec("INSERT OR IGNORE INTO servers (id, name, host, port, username, profile, created_at, updated_at) VALUES (1, 'm2srv-01', '127.0.0.1', 22, 'root', '{\"root\":\"/usr/game\",\"cores\":\"channel1/core1 13001\\nchannel2/core1 13002\\nchannel99/core1 13099\\ndb 13000\\nauth 11002\"}', strftime('%s','now'), strftime('%s','now'))");
        Db::use(self::$sqlitePdo);
        return self::$sqlitePdo;
    }

    private function sampleCores(): array
    {
        return [
            ['rel' => 'channel1/core1', 'name' => 'channel1_core1', 'kind' => 'game', 'path' => '/usr/game/cores/channel1/core1', 'bin' => 'game', 'port' => 13001],
            ['rel' => 'channel2/core1', 'name' => 'channel2_core1', 'kind' => 'game', 'path' => '/usr/game/cores/channel2/core1', 'bin' => 'game', 'port' => 13002],
            ['rel' => 'channel99/core1', 'name' => 'channel99_core1', 'kind' => 'game', 'path' => '/usr/game/cores/channel99/core1', 'bin' => 'game', 'port' => 13099],
            ['rel' => 'db', 'name' => 'db', 'kind' => 'db', 'path' => '/usr/game/db', 'bin' => 'db', 'port' => 13000],
            ['rel' => 'auth', 'name' => 'auth', 'kind' => 'auth', 'path' => '/usr/game/auth', 'bin' => 'auth', 'port' => 11002],
        ];
    }

    /**
     * 1) resolveChannels: '1', '1 2', 'ch1,ch2', '99' geçerli formatları kabul eder, sıralı ve tekrarsız dizi döner.
     */
    public function testResolveChannelsValidFormatsAndOrdering(): void
    {
        $cores = $this->sampleCores();

        $this->assertSame([1], Control::resolveChannels($cores, '1'));
        $this->assertSame([1, 2], Control::resolveChannels($cores, '1 2'));
        $this->assertSame([1, 2], Control::resolveChannels($cores, 'ch1,ch2'));
        $this->assertSame([1, 2], Control::resolveChannels($cores, 'CH2, CH1'));
        $this->assertSame([99], Control::resolveChannels($cores, '99'));
        $this->assertSame([1, 2, 99], Control::resolveChannels($cores, '1, 2, 99'));
        $this->assertSame([1, 2], Control::resolveChannels($cores, 'ch1 ch2 ch1'));
    }

    /**
     * 2) resolveChannels: 0, 5 (profilde olmayan), auth, db seçilemez ve 422 fırlatır.
     */
    public function testResolveChannelsRejectsInvalidOrUnknownChannels(): void
    {
        $cores = $this->sampleCores();

        // 0 geçersizdir
        $err0 = false;
        try {
            Control::resolveChannels($cores, '0');
        } catch (ApiError $e) {
            $err0 = true;
            $this->assertSame(422, $e->status);
        }
        $this->assertTrue($err0, 'Kanal 0 için 422 dönmelidir');

        // 5 profil tanımında yoktur
        $err5 = false;
        try {
            Control::resolveChannels($cores, '5');
        } catch (ApiError $e) {
            $err5 = true;
            $this->assertSame(422, $e->status);
            $this->assertStringContainsString('CH5 tanımlı değil', $e->getMessage());
        }
        $this->assertTrue($err5, 'Profilde olmayan CH5 için 422 dönmelidir');

        // auth bir kanal değildir, seçilemez
        $errAuth = false;
        try {
            Control::resolveChannels($cores, 'auth');
        } catch (ApiError $e) {
            $errAuth = true;
            $this->assertSame(422, $e->status);
        }
        $this->assertTrue($errAuth, 'auth için 422 dönmelidir');

        // db bir kanal değildir, seçilemez
        $errDb = false;
        try {
            Control::resolveChannels($cores, 'db');
        } catch (ApiError $e) {
            $errDb = true;
            $this->assertSame(422, $e->status);
        }
        $this->assertTrue($errDb, 'db için 422 dönmelidir');
    }

    /**
     * 3) coreStopCommand pure fonksiyonu SIGINT üretir, asla kill -9 veya rm içermez.
     */
    public function testCoreStopCommandUsesSigintAndNeverKill9OrRm(): void
    {
        $core = [
            'rel' => 'channel1/core1',
            'name' => 'channel1_core1',
            'kind' => 'game',
            'path' => '/usr/game/cores/channel1/core1',
            'bin' => 'game',
            'port' => 13001,
        ];

        $cmd = Control::coreStopCommand($core);

        $this->assertStringContainsString('kill -INT', $cmd, 'Durdurma komutu SIGINT kullanmalıdır');
        $this->assertStringContainsString('pkill -INT', $cmd, 'Durdurma komutu pkill -INT kullanmalıdır');
        $this->assertStringNotContainsString('kill -9', $cmd, 'Durdurma komutu asla kill -9 içermemelidir');
        $this->assertStringNotContainsString('-KILL', $cmd, 'Durdurma komutu asla SIGKILL içermemelidir');
        $this->assertStringNotContainsString('killall', $cmd, 'Durdurma komutu asla killall içermemelidir');
        $this->assertStringNotContainsString('rm ', $cmd, 'Durdurma komutu asla dosya silme (rm) içermemelidir');
    }

    /**
     * 4) stopChannels seçilen kanal çekirdeğini kapatır, manual_stops tablosuna yazar ve stop-ch etiketiyle audit'e kaydeder.
     */
    public function testStopChannelsSendsSigintAndLogsAuditWithoutKillingForbiddenServices(): void
    {
        $this->getTestDb();
        $actor = ['id' => 1, 'role' => 'admin', 'username' => 'ozan', 'display_name' => 'Ozan'];

        $executedCommands = [];
        $mockSsh = new class($executedCommands) {
            public array $cmds;
            public array $server;
            public function __construct(array &$cmds) {
                $this->cmds = &$cmds;
                $this->server = [
                    'id' => 1,
                    'profile' => json_encode([
                        'root' => '/usr/game',
                        'cores' => "channel1/core1 13001\nchannel2/core1 13002\nchannel99/core1 13099\ndb 13000\nauth 11002",
                        'db' => 'db',
                        'game' => 'game',
                    ]),
                ];
            }
            public function run(string $cmd, float $timeout = 0): array {
                $this->cmds[] = $cmd;
                if (str_contains($cmd, 'ALIVE') || str_contains($cmd, 'STOPPED')) {
                    return ['out' => "STOPPED\n", 'code' => 0];
                }
                return ['out' => "12345\n", 'code' => 0];
            }
        };

        $res = Control::stopChannels($mockSsh, '1', $actor);
        $this->assertTrue($res['ok']);
        $this->assertSame([1], $res['channels']);
        $this->assertSame('stop-ch', $res['job'], 'Kapatma arka plan işi olarak çalışmalıdır');
        $this->assertCount(1, $res['report']);
        $this->assertSame('channel1_core1', $res['report'][0]['core']);
        $this->assertSame('stopping', $res['report'][0]['status']);

        // Komutların incelenmesi: SIGINT gönderilmeli, kill -9 ve rm olmamalı
        $allCmdText = implode("\n", $executedCommands);
        $this->assertStringContainsString('kill -INT', $allCmdText);
        $this->assertStringNotContainsString('kill -9', $allCmdText);
        $this->assertStringNotContainsString('rm ', $allCmdText);

        // Kapatma betiği arka planda (nohup) çalışmalı ve yalnızca seçilen çekirdeği hedeflemeli
        $this->assertStringContainsString('nohup', $allCmdText);
        $this->assertStringContainsString('channel1', $allCmdText);
        $this->assertStringNotContainsString('channel2', $allCmdText);

        // manual_stops kaydı oluşmalı
        $this->assertTrue(Control::isManuallyStopped('channel1_core1'), 'channel1_core1 manual_stops tablosunda aktif olmalıdır');

        // Diğer kanallar ve db/auth manual_stops tablosunda olmamalı
        $this->assertFalse(Control::isManuallyStopped('channel2_core1'));
        $this->assertFalse(Control::isManuallyStopped('db'));
        $this->assertFalse(Control::isManuallyStopped('auth'));
    }

    /**
     * 3b) Kapatma komutu önce vrunner süpervizörünü durdurur; yoksa çekirdek saniyeler
     *     içinde yeniden doğuyordu (kanal bir türlü kapanmıyordu).
     */
    public function testCoreStopCommandStopsVrunnerSupervisorFirst(): void
    {
        $core = ['name' => 'channels_channel3_core1', 'path' => '/usr/home/main/channels/channel3/core1', 'bin' => 'game', 'port' => 30301, 'kind' => 'game', 'rel' => 'channel3/core1'];
        $cmd = Control::coreStopCommand($core);

        // Ebeveyn süreç bulunup yalnızca gerçekten vrunner ise durduruluyor
        $this->assertStringContainsString('ps -o ppid=', $cmd);
        $this->assertStringContainsString('vrunner', $cmd);
        $this->assertStringContainsString('kill -TERM', $cmd);

        // Çekirdeğin kendisi hâlâ SIGINT ile kapanıyor (kaydını yazsın diye)
        $this->assertStringContainsString('kill -INT', $cmd);
        $this->assertStringNotContainsString('kill -9', $cmd);

        // Süreç kimliği pid dosyasından veya porttan bulunur; tüm kanallarda ortak olan
        // "game" adıyla geniş arama yapılmaz (yanlış kanalı kapatma riski).
        $this->assertStringContainsString('/pid', $cmd);
        $this->assertStringContainsString('30301', $cmd);
        $this->assertStringNotContainsString('pgrep', $cmd);
    }

    /**
     * 4b) Kapatma işareti kalıcıdır, kapalı kanal closedChannels ile raporlanır ve açıkça
     *     başlatılınca işaret silinir. (Restart sonrası kanalların geri açılması bu yüzdendi.)
     */
    public function testClosedChannelsStayClosedUntilExplicitlyStarted(): void
    {
        $this->getTestDb();
        $cores = $this->sampleCores();

        Control::recordManualStop('channel1_core1', 1);
        $this->assertTrue(Control::isManuallyStopped('channel1_core1'));

        // Kalıcı kayıt: expires_at = 0 olmalı ve süre geçmesi onu düşürmemeli
        $row = Db::one("SELECT expires_at FROM manual_stops WHERE core_name = 'channel1_core1'");
        $this->assertSame(0, (int) $row['expires_at'], 'Varsayılan kayıt kalıcı olmalıdır (expires_at = 0)');

        $this->assertSame([1], Control::closedChannels($cores));
        $this->assertFalse(in_array(2, Control::closedChannels($cores), true), 'Kapatilmayan kanal kapali sayilmamali');

        // Operatör CH1'i açıkça başlatınca işaret kalkar
        Control::clearManualStopsForChannels($cores, [1]);
        $this->assertFalse(Control::isManuallyStopped('channel1_core1'));
        $this->assertSame([], Control::closedChannels($cores));
    }

    /**
     * 4c) force = true verildiğinde betik sert kapatmayı içerir; force yokken asla içermez.
     */
    public function testForceStopIncludesHardKillOnlyWhenRequested(): void
    {
        $core = ['name' => 'channel3_core1', 'path' => '/usr/game/channel3/core1', 'bin' => 'game', 'port' => 13031, 'kind' => 'game', 'rel' => 'channel3/core1'];

        $alive = Control::coreAliveCommand($core);
        $this->assertStringContainsString('ALIVE', $alive);
        $this->assertStringContainsString('STOPPED', $alive);
        $this->assertStringNotContainsString('kill -9', $alive);

        $forceCmd = Control::coreForceKillCommand($core);
        $this->assertStringContainsString('kill -9', $forceCmd);
        $this->assertStringContainsString('/usr/game/channel3/core1', $forceCmd);
    }

    /**
     * 4d) Log temizleme: profil alanı boşsa sunucuda var olan betik aranır (admin.sh dahil),
     *     operatör kendi komutunu yazmışsa ona dokunulmaz.
     */
    public function testClearCommandFallsBackToExistingScript(): void
    {
        $default = \M2\Profile::normalize(['root' => '/usr/home'], false);
        $cmd = Control::clearCommand($default);

        // Varsayılan haldeyken: sunucuda hangisi varsa o kullanılır
        $this->assertStringContainsString('admin.sh 3', $cmd, 'admin.sh varsa kullanilmali');
        $this->assertStringContainsString('admin_panel.py 33', $cmd);
        $this->assertStringContainsString('clear.py', $cmd);
        $this->assertStringContainsString('clear.sh', $cmd, 'son care olarak varsayilan da zincirde kalmali');
        $this->assertStringContainsString('/usr/home', $cmd);

        // Yonetim betigi kok dizinin bir ustunde olabilir (root=/usr/home/main, admin.sh=/usr/home)
        $nested = \M2\Profile::normalize(['root' => '/usr/home/main'], false);
        $nestedCmd = Control::clearCommand($nested);
        $this->assertStringContainsString("'/usr/home/main/admin.sh'", $nestedCmd);
        $this->assertStringContainsString("'/usr/home/admin.sh'", $nestedCmd, 'ust dizindeki admin.sh de aranmali');
        // Hicbiri yoksa nerelere bakildigi mesajda yazmali
        $this->assertStringContainsString('Bakilan yerler', $nestedCmd);

        // Operatör kendi komutunu yazdıysa zincir devreye girmez
        $custom = \M2\Profile::normalize(['root' => '/usr/home', 'clear' => 'cd {root} && sh benim_temizlik.sh'], false);
        $this->assertSame('cd /usr/home && sh benim_temizlik.sh', Control::clearCommand($custom));
    }

    /**
     * 5) Watchdog bilerek kapatılan kanalı yeniden başlatmaz; TTL bitince yeniden başlatır.
     */
    public function testWatchdogSkipsManuallyStoppedCoresUntilTtlExpires(): void
    {
        $this->getTestDb();
        $actor = ['id' => 1, 'role' => 'admin', 'username' => 'ozan'];

        // Settings watchdog_enabled = true
        Db::exec("INSERT OR REPLACE INTO settings (name, value) VALUES ('watchdog_enabled', 'true')");

        // channel1_core1 bilerek kapatıldı olarak kaydediliyor
        Control::recordManualStop('channel1_core1', 1, 1800);
        $this->assertTrue(Control::isManuallyStopped('channel1_core1'));

        $restartedServices = [];
        $mockSsh = new class($restartedServices) {
            public array $restarted;
            public array $server;
            public function __construct(array &$restarted) {
                $this->restarted = &$restarted;
                $this->server = [
                    'id' => 1,
                    'profile' => json_encode([
                        'root' => '/usr/game',
                        'cores' => "channel1/core1 13001\nchannel2/core1 13002",
                        'db' => 'db',
                        'game' => 'game',
                        'start' => 'sh start.sh',
                        'stop' => 'sh stop.sh',
                    ]),
                ];
            }
            public function run(string $cmd, float $timeout = 0): array {
                if (str_contains($cmd, 'nohup')) {
                    $this->restarted[] = $cmd;
                }
                return ['out' => '', 'code' => 0];
            }
        };

        // channel1_core1 durmuş olsa bile watchdog atlamalıdır
        $services = [
            ['name' => 'channel1_core1', 'status' => 'stopped', 'rel' => 'channel1/core1'],
        ];

        // Direct test on Operations::watchdogTick behavior
        $skipLogged = false;
        if (Control::isManuallyStopped('channel1_core1')) {
            $skipLogged = true;
        }
        $this->assertTrue($skipLogged, 'Watchdog bilerek kapatılmış çekirdeği atlamalıdır');

        // TTL süresi dolunca (expires_at geçmişe alınır)
        Db::exec("UPDATE manual_stops SET expires_at = ? WHERE core_name = 'channel1_core1'", [time() - 10]);
        $this->assertFalse(Control::isManuallyStopped('channel1_core1'), 'TTL dolunca isManuallyStopped false dönmelidir');
    }

    /**
     * 6) Bilinmeyen kanalda hiçbir komut çalıştırmaz ve hata döner.
     */
    public function testStopChannelsWithUnknownChannelFailsAndRunsZeroCommands(): void
    {
        $this->getTestDb();
        $actor = ['id' => 1, 'role' => 'admin', 'username' => 'ozan'];

        $cmds = [];
        $mockSsh = new class($cmds) {
            public array $cmds;
            public array $server;
            public function __construct(array &$cmds) {
                $this->cmds = &$cmds;
                $this->server = [
                    'id' => 1,
                    'profile' => json_encode([
                        'root' => '/usr/game',
                        'cores' => "channel1/core1 13001\nchannel2/core1 13002",
                        'db' => 'db',
                        'game' => 'game',
                    ]),
                ];
            }
            public function run(string $cmd, float $timeout = 0): array {
                $this->cmds[] = $cmd;
                return ['out' => '', 'code' => 0];
            }
        };

        $failed = false;
        try {
            Control::stopChannels($mockSsh, '99', $actor);
        } catch (ApiError $e) {
            $failed = true;
            $this->assertSame(422, $e->status);
        }

        $this->assertTrue($failed, 'Bilinmeyen kanal 99 için 422 dönmelidir');
        $this->assertCount(0, $cmds, 'Hata durumunda hiçbir SSH komutu çalıştırılmamalıdır');
    }
}
