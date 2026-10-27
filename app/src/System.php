<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;

/**
 * Operating-system and database version changes — the risky part, done carefully:
 *
 *  overview()     facts + pre-flight: support status, upgrade targets that really exist on the
 *                 update servers, free space, which /usr/local libraries the game binaries need
 *                 (and would lose when packages are upgraded), backups, tmux, MySQL version.
 *  backup()       job: /etc, /usr/local/etc, the game folder and a mysqldump of the game databases
 *  protectLibs()  job: copies the libraries game/db need into a private folder known to the
 *                 runtime linker, so a package upgrade cannot break the game binaries
 *  osPlan()/dbPlan() step-by-step commands. They are typed into the persistent (tmux) terminal for
 *                 the admin to run one by one — reboots, config merges and prompts are never run
 *                 unattended from a web request.
 */
final class System
{
    /** End of support (security) — source: https://www.freebsd.org/security/unsupported/ */
    private const EOL = ['11' => '2021-09-30', '12' => '2023-12-31', '13' => '2026-04-30', '14' => '2028-11-30'];
    private const BACKUP_ROOT = '/var/backups';
    private const COMPAT_DIR = '/usr/local/lib/m2panel-compat';

    public static function overview(Ssh $ssh): array
    {
        $p = Servers::profile($ssh->server);
        $bins = [];
        foreach (['game', 'db'] as $kind) {
            foreach (Build::targets($ssh, $kind)['targets'] as $t) {
                $bins[$t['real']] = $kind;
            }
        }
        $binList = implode(' ', array_map([Ssh::class, 'q'], array_keys($bins)));
        $script = <<<SH
echo "@@SYS"; uname -m; freebsd-version -u 2>/dev/null || uname -r; freebsd-version -k 2>/dev/null || uname -r; id -u; sysctl -n kern.boottime | sed 's/^{ sec = \\([0-9]*\\).*/\\1/'
arch=\$(uname -m); rel=\$(freebsd-version -u 2>/dev/null || uname -r); rel=\${rel%%-p*}; maj=\${rel%%.*}; min=\${rel#*.}; min=\${min%%-*}
echo "@@TARGETS"
for v in \$(i=\$((min+1)); while [ \$i -le 9 ]; do echo "\$maj.\$i"; i=\$((i+1)); done) \$(n=\$((maj+1)); i=0; while [ \$i -le 5 ]; do echo "\$n.\$i"; i=\$((i+1)); done); do
  fetch -q -s -T 8 "http://update.freebsd.org/\$v-RELEASE/\$arch/latest.ssl" >/dev/null 2>&1 && echo "\$v"
done
echo "@@REPOS"
for m in \$maj \$((maj+1)); do fetch -q -s -T 8 "http://pkg.freebsd.org/FreeBSD:\$m:\$arch/quarterly/packagesite.pkg" >/dev/null 2>&1 && echo "\$m ok" || echo "\$m no"; done
echo "@@DF"; df -k / /var /usr 2>/dev/null | awk 'NR>1 {print \$6, \$4}' | sort -u
echo "@@LIBS"
for b in $binList; do [ -f "\$b" ] && ldd "\$b" 2>/dev/null | awk -v b="\$b" '/=>/ && \$3 ~ /^\\/usr\\/local\\// {print b"\\t"\$3}'; done | sort -u | while IFS="\$(printf '\\t')" read -r b l; do
  o=\$(pkg which -q "\$l" 2>/dev/null); printf '%s\\t%s\\t%s\\n' "\$b" "\$l" "\${o:-?}"
done
echo "@@COMPAT"; [ -d "/usr/local/lib/m2panel-compat" ] && ls /usr/local/lib/m2panel-compat 2>/dev/null; [ -f /usr/local/libdata/ldconfig/m2panel ] && echo "@ldconfig"
echo "@@COMPATPKG"; pkg query '%n' 2>/dev/null | grep -E '^compat[0-9]+x'
echo "@@BACKUPS"; ls -1d /var/backups/m2panel-* 2>/dev/null | tail -n 5 | while IFS= read -r d; do printf '%s\\t%s\\n' "\$d" "\$(du -sk "\$d" | cut -f1)"; done
echo "@@TMUX"; command -v tmux >/dev/null 2>&1 && echo yes || echo no
echo "@@GAME"; pgrep -x game >/dev/null 2>&1 || pgrep -f '/game\$' >/dev/null 2>&1; pgrep game 2>/dev/null | wc -l | tr -d ' '
echo "@@DB"
mysql --version 2>/dev/null | head -n 1
pkg query '%n\\t%v' 2>/dev/null | grep -E '^(mysql|mariadb|percona)[0-9]+-(server|client)'
d=\$(sysrc -n mysql_dbdir 2>/dev/null); [ -n "\$d" ] || d=/var/db/mysql; echo "dir \$d \$(du -sk "\$d" 2>/dev/null | cut -f1)"
service mysql-server status >/dev/null 2>&1 && echo "running yes" || { pgrep mysqld >/dev/null && echo "running yes" || echo "running no"; }
echo "@@DBAVAIL"
if env ASSUME_ALWAYS_YES=yes pkg update -q >/dev/null 2>&1; then pkg rquery -x '%n\\t%v' '^(mysql|mariadb)[0-9]+-server$' 2>/dev/null;
elif [ -f /usr/ports/Makefile ]; then for d in /usr/ports/databases/mysql[0-9]*-server /usr/ports/databases/mariadb[0-9]*-server; do [ -f "\$d/Makefile" ] && printf '%s\\tports\\n' "\$(basename "\$d")"; done; fi
echo "@@END"
SH;
        $out = $ssh->run($script, 85)['out'];
        $sec = [];
        $cur = null;
        foreach (preg_split('/\R/', $out) ?: [] as $line) {
            if (preg_match('/^@@([A-Z]+)$/', trim($line), $m)) {
                $cur = $m[1];
                $sec[$cur] = [];
            } elseif ($cur !== null && trim($line) !== '') {
                $sec[$cur][] = rtrim($line);
            }
        }
        $sys = $sec['SYS'] ?? [];
        $arch = $sys[0] ?? '';
        $release = $sys[1] ?? '';
        $major = (int) $release;
        $repos = [];
        foreach ($sec['REPOS'] ?? [] as $l) {
            [$m, $ok] = array_pad(explode(' ', $l), 2, '');
            $repos[(int) $m] = $ok === 'ok';
        }
        $targets = [];
        foreach ($sec['TARGETS'] ?? [] as $v) {
            if (preg_match('/^\d+\.\d+$/', $v)) {
                $tMajor = (int) $v;
                $targets[] = ['version' => $v . '-RELEASE', 'major' => $tMajor > $major, 'repo' => $repos[$tMajor] ?? false, 'eol' => self::EOL[(string) $tMajor] ?? null];
            }
        }
        $libs = [];
        foreach ($sec['LIBS'] ?? [] as $l) {
            $x = explode("\t", $l);
            if (count($x) >= 3) {
                $libs[] = ['binary' => $x[0], 'lib' => $x[1], 'package' => $x[2]];
            }
        }
        $compat = array_values(array_filter($sec['COMPAT'] ?? [], static fn($x) => $x !== '@ldconfig'));
        $protected = in_array('@ldconfig', $sec['COMPAT'] ?? [], true);
        $unprotected = array_values(array_filter($libs, static fn($l) => !in_array(basename($l['lib']), $compat, true)));
        $df = [];
        foreach ($sec['DF'] ?? [] as $l) {
            [$mnt, $kb] = array_pad(explode(' ', $l), 2, '0');
            $df[$mnt] = (int) $kb * 1024;
        }
        $backups = [];
        foreach ($sec['BACKUPS'] ?? [] as $l) {
            [$d, $kb] = array_pad(explode("\t", $l), 2, '0');
            $backups[] = ['path' => $d, 'size' => (int) $kb * 1024];
        }
        $db = ['version' => null, 'packages' => [], 'dir' => '/var/db/mysql', 'size' => null, 'running' => false];
        foreach ($sec['DB'] ?? [] as $l) {
            if (str_starts_with($l, 'mysql ') || str_contains($l, 'Distrib') || str_contains($l, 'Ver ')) {
                $db['version'] = preg_match('/Distrib ([0-9.]+)/', $l, $m) || preg_match('/Ver ([0-9.]+)/', $l, $m) ? $m[1] : $l;
            } elseif (preg_match('/^dir (\S+) (\d*)/', $l, $m)) {
                $db['dir'] = $m[1];
                $db['size'] = $m[2] !== '' ? (int) $m[2] * 1024 : null;
            } elseif (preg_match('/^running (yes|no)/', $l, $m)) {
                $db['running'] = $m[1] === 'yes';
            } elseif (str_contains($l, "\t")) {
                [$n, $v] = explode("\t", $l, 2);
                $db['packages'][] = ['name' => $n, 'version' => $v];
            }
        }
        $dbServer = current(array_filter($db['packages'], static fn($x) => str_ends_with($x['name'], '-server'))) ?: null;
        $dbAvail = [];
        foreach ($sec['DBAVAIL'] ?? [] as $l) {
            [$n, $v] = array_pad(explode("\t", $l), 2, '');
            if ($dbServer === null || $n !== $dbServer['name']) {
                $dbAvail[] = ['name' => $n, 'version' => $v];
            }
        }
        usort($dbAvail, static fn($a, $b) => strnatcmp($b['name'], $a['name']));

        $eol = self::EOL[(string) $major] ?? null;
        $checks = [];
        $add = static function (string $level, string $title, string $detail) use (&$checks) {
            $checks[] = ['level' => $level, 'title' => $title, 'detail' => $detail];
        };
        if ($eol !== null && $eol < date('Y-m-d')) {
            $add('danger', "FreeBSD $major desteği bitti ($eol)", 'Güvenlik güncellemesi ve hazır paket gelmiyor. Paketler artık yalnızca ports ile (kaynaktan) kurulabilir.');
        }
        if (!($repos[$major] ?? false)) {
            $add('warning', 'Paket deposu kapalı', "FreeBSD:$major:$arch deposu sunucularda yok.");
        }
        if ($arch === 'i386') {
            $add('info', '32-bit (i386) sistem', 'FreeBSD 15 ve sonrası i386’yı desteklemiyor; bu sunucu için son yükseltme hedefi FreeBSD 14.');
        }
        $freeRoot = min(array_filter([$df['/'] ?? null, $df['/var'] ?? null]) ?: [0]);
        if ($freeRoot < 3 * 1024 ** 3) {
            $add('danger', 'Disk alanı az', 'Sürüm yükseltmesi için / ve /var’da en az 3 GB boş alan gerekir.');
        }
        if ($unprotected) {
            $add('danger', 'Oyun dosyaları paket kütüphanelerine bağlı', count($unprotected) . ' kütüphane (' . implode(', ', array_unique(array_map(static fn($l) => basename($l['lib']), $unprotected)))
                . ') paketlerden geliyor. Paketler güncellenince silinirse game/db açılmaz → önce “Kütüphaneleri koru”.');
        }
        if (!$backups) {
            $add('warning', 'Yedek yok', 'Sürüm değiştirmeden önce panelden yedek alın.');
        }
        if (($sec['TMUX'][0] ?? 'no') !== 'yes') {
            $add('warning', 'tmux kurulu değil', 'Yükseltme komutları tmux içinde çalışmalı; bağlantı (Cloudflare, internet) koparsa işlem yarıda kalmaz. Paketler’den tmux’u kurun.');
        }
        if ((int) ($sec['GAME'][0] ?? 0) > 0) {
            $add('info', 'Oyun çalışıyor', 'Yükseltme ve veritabanı değişikliğinden önce oyunu kapatın (plan bunu ilk adım olarak içerir).');
        }

        return [
            'os' => [
                'arch' => $arch, 'release' => $release, 'kernel' => $sys[2] ?? '', 'major' => $major,
                'root' => ($sys[3] ?? '') === '0', 'boot' => isset($sys[4]) ? (int) $sys[4] : null,
                'eol' => $eol, 'supported' => $eol === null || $eol >= date('Y-m-d'), 'repo' => $repos[$major] ?? false,
            ],
            'targets' => $targets,
            'disk' => $df,
            'libs' => $libs,
            'protected' => ['dir' => self::COMPAT_DIR, 'files' => $compat, 'ldconfig' => $protected, 'missing' => $unprotected],
            'compat_packages' => $sec['COMPATPKG'] ?? [],
            'backups' => $backups,
            'tmux' => ($sec['TMUX'][0] ?? 'no') === 'yes',
            'game_running' => (int) ($sec['GAME'][0] ?? 0),
            'db' => $db + ['server' => $dbServer, 'available' => $dbAvail],
            'checks' => $checks,
            'links' => [
                'eol' => 'https://www.freebsd.org/security/unsupported/',
                'upgrade' => 'https://docs.freebsd.org/en/books/handbook/cutting-edge/#freebsdupdate-upgrade',
                'releases' => 'https://www.freebsd.org/releases/',
                'mysql_upgrade' => 'https://dev.mysql.com/doc/refman/8.0/en/upgrade-paths.html',
            ],
        ];
    }

    /* ================================================================== jobs */

    /** Full safety copy: configs, the game folder and a dump of the game databases. */
    public static function backup(Ssh $ssh, array $actor): array
    {
        [$script, $dbs, $root] = self::backupScript($ssh, $actor);
        $job = Build::runJob($ssh, $script, 'backup', ['steps' => ['yedek']]);
        Audit::log('system.backup', $actor, $root, ['databases' => $dbs]);
        return $job;
    }

    /** Recent panel backups (for the "back up first" reminder). */
    public static function backups(Ssh $ssh): array
    {
        $out = $ssh->run('ls -1d /var/backups/m2panel-2* 2>/dev/null | tail -n 5 | while IFS= read -r d; do printf "%s\t%s\t%s\n" "$d" "$(stat -f %m "$d")" "$(du -sk "$d" | cut -f1)"; done', 20)['out'];
        $list = [];
        foreach (preg_split('/\R/', trim($out)) ?: [] as $l) {
            $x = explode("\t", $l);
            if (count($x) === 3) {
                $list[] = ['path' => $x[0], 'time' => (int) $x[1], 'size' => (int) $x[2] * 1024];
            }
        }
        return ['backups' => array_reverse($list), 'last' => $list ? end($list)['time'] : null];
    }

    /** The backup as a shell body — also prepended to package jobs ("back up first"). */
    public static function backupScript(Ssh $ssh, array $actor): array
    {
        $p = Servers::profile($ssh->server);
        $root = Profile::get('root', $p);
        $dbs = [];
        $cnf = null;
        try {
            $login = Mysql::prepare($ssh, $actor);
            $cnf = $login['file'];
            $conf = $ssh->c->get($login['source']);
            if (is_string($conf) && preg_match_all('/^\s*SQL_[A-Z]+\s*=\s*"?\s*\S+\s+(\S+)/mi', $conf, $m)) {
                $dbs = array_values(array_unique(array_filter($m[1], static fn($d) => preg_match('/^[A-Za-z0-9_]{1,64}$/', $d))));
            }
        } catch (ApiError) {
            // no conf.txt → configs + files only
        }
        $dbq = implode(' ', array_map([Ssh::class, 'q'], $dbs));
        $cnfq = $cnf !== null ? Ssh::q($cnf) : "''";
        $rq = Ssh::q($root);
        $script = <<<SH
echo "@@STEP yedek"
umask 077
d=/var/backups/m2panel-\$(date +%Y%m%d-%H%M%S); mkdir -p "\$d" || { echo "@@FAIL yedek 1"; exit 1; }
echo "== Hedef: \$d"
echo "== Sistem ayarları (/etc, /usr/local/etc)"; tar -czf "\$d/etc.tgz" -C / etc usr/local/etc 2>/dev/null || echo "(bazı dosyalar okunamadı)"
echo "== Oyun klasörü ($root)"; tar -czf "\$d/game.tgz" --exclude '*.core' --exclude 'syslog' --exclude 'syserr' -C / \$(echo $rq | sed 's#^/##') || { echo "Oyun klasörü yedeklenemedi"; echo "@@FAIL yedek 1"; exit 1; }
if [ -n "$dbq" ] && [ -f $cnfq ]; then
  echo "== Veritabanları: $dbq"
  mysqldump --defaults-extra-file=$cnfq --single-transaction --routines --events --databases $dbq > "\$d/databases.sql" 2> "\$d/mysqldump.err" \\
    || mysqldump --defaults-extra-file=$cnfq --single-transaction --databases $dbq > "\$d/databases.sql" 2> "\$d/mysqldump.err" \\
    || { cat "\$d/mysqldump.err"; echo "Veritabanı yedeği alınamadı"; echo "@@FAIL yedek 1"; exit 1; }
  gzip -f "\$d/databases.sql"; rm -f "\$d/mysqldump.err"
else
  echo "== Veritabanı bilgisi (conf.txt) bulunamadı; veritabanı yedeği atlandı."
fi
pkg query '%n-%v' > "\$d/packages.txt" 2>/dev/null
freebsd-version -ku > "\$d/freebsd-version.txt" 2>/dev/null
echo "== Boyutlar:"; ls -lh "\$d"
echo "@@OK yedek"
SH;
        return [$script, $dbs, $root];
    }

    /**
     * Copies every /usr/local library the game and db binaries load into a private folder and
     * registers it with the runtime linker (after the normal folders, so nothing changes today).
     * When a package upgrade removes e.g. libssl.so.11 or gcc9's libstdc++, the game still starts.
     */
    public static function protectLibs(Ssh $ssh, array $actor): array
    {
        $bins = [];
        foreach (['game', 'db'] as $kind) {
            foreach (Build::targets($ssh, $kind)['targets'] as $t) {
                $bins[] = Ssh::q($t['real']);
            }
        }
        if (!$bins) {
            throw new ApiError('game / db dosyaları bulunamadı (Ayarlar → Dizin yapısı).', 409, 'no_binaries');
        }
        $list = implode(' ', $bins);
        $dir = Ssh::q(self::COMPAT_DIR);
        $script = <<<SH
echo "@@STEP kütüphaneler"
[ "\$(id -u)" = 0 ] || { echo "root gerekli"; echo "@@FAIL kütüphaneler 1"; exit 1; }
mkdir -p $dir || { echo "@@FAIL kütüphaneler 1"; exit 1; }
n=0
for l in \$(for b in $list; do ldd "\$b" 2>/dev/null | awk '/=>/ && \$3 ~ /^\\/usr\\/local\\// {print \$3}'; done | sort -u); do
  r=\$(realpath "\$l"); cp -p "\$r" $dir/"\$(basename "\$l")" && echo "== korundu: \$l" && n=\$((n+1))
done
mkdir -p /usr/local/libdata/ldconfig && echo $dir > /usr/local/libdata/ldconfig/m2panel
service ldconfig restart >/dev/null 2>&1 || ldconfig -m $dir
echo "== \$n kütüphane $dir klasörüne kopyalandı ve çalışma zamanı bağlayıcısına eklendi."
for b in $list; do if ldd "\$b" 2>&1 | grep -q 'not found'; then echo "UYARI: \$b için eksik kütüphane var:"; ldd "\$b" | grep 'not found'; fi; done
echo "@@OK kütüphaneler"
SH;
        $job = Build::runJob($ssh, $script, 'libs', ['steps' => ['kütüphaneler']]);
        Audit::log('system.protect_libs', $actor, self::COMPAT_DIR);
        return $job;
    }

    /* ================================================================== plans */

    /**
     * Commands for an OS upgrade, in order, with what each does. Each has a risk level and
     * whether a reboot follows. The panel only TYPES them into the tmux terminal.
     */
    public static function osPlan(Ssh $ssh, string $target): array
    {
        $o = self::overview($ssh);
        $t = current(array_filter($o['targets'], static fn($x) => $x['version'] === $target));
        if (!$t) {
            throw ApiError::validation('target', 'Bu sürüm güncelleme sunucularında yok veya geçerli değil.');
        }
        $p = Servers::profile($ssh->server);
        $major = $t['major'];
        $from = $o['os']['major'];
        $steps = [];
        $s = static function (string $title, string $cmd, string $note, string $risk = 'low', bool $reboot = false) use (&$steps) {
            $steps[] = ['title' => $title, 'cmd' => $cmd, 'note' => $note, 'risk' => $risk, 'reboot' => $reboot];
        };
        $s('Kalıcı oturum aç', 'printenv TMUX >/dev/null && echo "Zaten kalıcı oturumdasınız (tmux)." || tmux new -A -s yukseltme', 'Bağlantı (Cloudflare, internet, tarayıcı) koparsa komutlar sunucuda çalışmaya devam eder; panel terminali yeniden bağlanınca aynı ekrana dönersiniz. Panel terminali tmux kuruluysa zaten kalıcıdır.');
        $s('Oyunu kapat', Profile::get('stop', $p), 'Kanallar ve db kapanır; oyuncular düşer.', 'medium');
        $s('Güncellemeleri indir', "env PAGER=cat freebsd-update -r $target upgrade", 'Dosyaları indirir, değişiklikleri listeler. Sorulara “y” ile cevap verin. /etc dosyalarında birleştirme isterse açılan düzenleyicide çakışma işaretlerini (<<<< ==== >>>>) silip kaydedin.', 'medium');
        $s('Çekirdeği kur', 'env PAGER=cat freebsd-update install', 'Yeni çekirdeği kurar. Henüz yeniden başlatılmadı.', 'high');
        $s('Yeniden başlat', 'shutdown -r now', 'Sunucu yeni çekirdekle açılır (1-3 dk). Açılmazsa sağlayıcınızın konsolundan (KVM/VNC) eski çekirdeği seçin: boot menüsünde “kernel.old”.', 'high', true);
        $s('Kullanıcı alanını kur', 'env PAGER=cat freebsd-update install', 'Açıldıktan sonra panel terminalinde tekrar çalıştırın.', 'high');
        if ($major) {
            $s('Paket yöneticisini yenile', 'pkg-static install -f -y pkg', "pkg aracını yeni sürüm (FreeBSD $target) için yeniden kurar.", 'medium');
            $s('Tüm paketleri yeniden kur', 'pkg-static upgrade -f -y', 'Bütün paketler yeni sürüm için yeniden kurulur. Depoda artık olmayan eski paketler (ör. mysql56, gcc9, openssl111) kalabilir veya kaldırılabilir; game/db kütüphaneleri “Kütüphaneleri koru” ile güvende.', 'high');
            $s("Eski sürüm uyumluluğu (compat{$from}x)", "pkg install -y misc/compat{$from}x", "FreeBSD $from için derlenmiş game/db dosyalarının çalışması için eski temel kütüphaneler.", 'low');
            $s('Eski temel dosyaları temizle', 'env PAGER=cat freebsd-update install', 'Kullanılmayan eski sistem kütüphanelerini kaldırır.', 'medium');
            $s('Son kez yeniden başlat', 'shutdown -r now', 'Her şey yeni sürümle açılır.', 'high', true);
        }
        $s('Sürümü kontrol et', 'freebsd-version -ku; uname -a', 'İki satırda da yeni sürüm görünmeli.');
        $s('Oyun dosyaları kontrolü', 'ldd ' . implode(' ', array_map(static fn($b) => Ssh::q($b), array_unique(array_column($o['libs'], 'binary')) ?: ['/usr/game/share/game'])) . ' | grep -E "not found|=>" | head -n 40', '“not found” satırı olmamalı. Varsa Derleme sayfasından game/db’yi yeniden derleyin.');
        $s('Oyunu başlat', Profile::get('start', $p), 'Kanallar sırayla açılır.', 'low');
        return [
            'target' => $target, 'major' => $major, 'from' => $o['os']['release'],
            'blockers' => array_values(array_filter($o['checks'], static fn($c) => $c['level'] === 'danger')),
            'repo_after' => $t['repo'], 'eol_after' => $t['eol'],
            'steps' => $steps,
            'backups' => $o['backups'],
            'protected' => $o['protected'],
        ];
    }

    /**
     * Switching MySQL/MariaDB server version: dump → move the old data aside (kept) → install the
     * new server → import → recreate the game user (with old-client compatible auth).
     */
    public static function dbPlan(Ssh $ssh, string $target, array $actor): array
    {
        if (!preg_match('/^(mysql|mariadb)(\d)(\d+)-server$/', $target, $tm)) {
            throw ApiError::validation('target', 'Geçersiz veritabanı paketi.');
        }
        $o = self::overview($ssh);
        if (!in_array($target, array_column($o['db']['available'], 'name'), true)) {
            throw ApiError::validation('target', 'Bu sürüm sunucunun paket kaynağında (pkg / ports) yok.');
        }
        $p = Servers::profile($ssh->server);
        $login = Mysql::prepare($ssh, $actor);
        $conf = (string) $ssh->c->get($login['source']);
        $acc = Mysql::parse($conf);
        if ($acc === null) {
            throw new ApiError('db/conf.txt içinde veritabanı kullanıcısı bulunamadı.', 409, 'db_conf');
        }
        // helper files (mode 600) in the newest backup dir: user re-creation + compatibility config
        $isMysql8 = $tm[1] === 'mysql' && (int) $tm[2] >= 8;
        $prep = '/var/backups/m2panel-db-switch';
        $sftp = $ssh->c;
        $sftp->mkdir($prep, 0700, true);
        $u = addslashes($acc['user']);
        $pw = addslashes($acc['pass']);
        $create = $isMysql8
            ? "CREATE USER IF NOT EXISTS '$u'@'localhost' IDENTIFIED WITH mysql_native_password BY '$pw';\nCREATE USER IF NOT EXISTS '$u'@'127.0.0.1' IDENTIFIED WITH mysql_native_password BY '$pw';\n"
            : "CREATE USER '$u'@'localhost' IDENTIFIED BY '$pw';\nCREATE USER '$u'@'127.0.0.1' IDENTIFIED BY '$pw';\n";
        $sql = $create . "GRANT ALL PRIVILEGES ON *.* TO '$u'@'localhost';\nGRANT ALL PRIVILEGES ON *.* TO '$u'@'127.0.0.1';\nFLUSH PRIVILEGES;\n";
        $cnf = "[mysqld]\n# Metin2 uyumluluğu (m2panel)\nsql_mode = NO_ENGINE_SUBSTITUTION\n"
            . ($isMysql8 ? ((int) ($tm[2] . $tm[3]) >= 84 ? "mysql_native_password = ON\n" : "default_authentication_plugin = mysql_native_password\n") : '')
            . "character-set-server = latin1\ncollation-server = latin1_swedish_ci\n";
        foreach (["$prep/users.sql" => $sql, "$prep/m2-compat.cnf" => $cnf] as $f => $data) {
            $sftp->put($f, '');
            $sftp->chmod(0600, $f);
            $sftp->put($f, $data);
        }
        $old = $o['db']['server']['name'] ?? null;
        $client = preg_replace('/-server$/', '-client', $target);
        $dir = $o['db']['dir'];
        $latest = end($o['backups']);
        $dump = $latest ? $latest['path'] . '/databases.sql.gz' : null;
        $confDir = $tm[1] === 'mysql' ? '/usr/local/etc/mysql/conf.d' : '/usr/local/etc/mysql/conf.d';
        $steps = [];
        $s = static function (string $title, string $cmd, string $note, string $risk = 'low') use (&$steps) {
            $steps[] = ['title' => $title, 'cmd' => $cmd, 'note' => $note, 'risk' => $risk, 'reboot' => false];
        };
        $s('Kalıcı oturum aç', 'printenv TMUX >/dev/null && echo "Zaten kalıcı oturumdasınız (tmux)." || tmux new -A -s veritabani', 'Bağlantı koparsa işlem sunucuda yarıda kalmaz.');
        $s('Oyunu kapat', Profile::get('stop', $p), 'db ve kanallar kapanmalı; veritabanına yazan bir şey kalmamalı.', 'medium');
        $s('Yedeği kontrol et', $dump ? 'ls -lh ' . Ssh::q($dump) . ' && gzip -t ' . Ssh::q($dump) . ' && echo YEDEK-SAGLAM' : 'echo "Önce panelden yedek alın!"', $dump ? 'YEDEK-SAGLAM yazmalı. Yazmıyorsa devam etmeyin.' : 'Panelde “Yedek al” ile yedek oluşturun.', 'high');
        $s('Veritabanını durdur', 'service mysql-server stop', '', 'medium');
        $s('Eski verileri kenara al (silinmez)', 'mv ' . Ssh::q($dir) . ' ' . Ssh::q($dir . '.old-' . date('Ymd')), 'Geri dönmek gerekirse bu klasör eski sürümle aynen kullanılabilir.', 'medium');
        if ($old) {
            $s('Eski sürümü kaldır', "pkg delete -y $old " . preg_replace('/-server$/', '-client', $old), 'Yalnızca programlar kaldırılır; veriler bir önceki adımda kenara alındı.', 'high');
        }
        $s('Yeni sürümü kur', "pkg install -y $target $client || make -C /usr/ports/databases/$target BATCH=yes install clean", 'Paket deposu kapalıysa ports ile derlenir (uzun sürebilir).', 'high');
        $s('Uyumluluk ayarı', "mkdir -p $confDir && cp $prep/m2-compat.cnf $confDir/ && chmod 644 $confDir/m2-compat.cnf", 'Eski Metin2 kaynaklarının çalışması için sql_mode ve kimlik doğrulama ayarı.' . ($isMysql8 ? ' (MySQL 8: mysql_native_password)' : ''));
        $s('Veritabanını başlat', 'sysrc mysql_enable=YES && service mysql-server start', 'İlk açılışta boş veri klasörü hazırlanır.', 'medium');
        if ($dump) {
            $s('Verileri geri yükle', 'gzip -dc ' . Ssh::q($dump) . ' | mysql -u root', 'Oyun veritabanları yeni sürüme aktarılır.', 'high');
        }
        $s('Oyun kullanıcısını oluştur', "mysql -u root < $prep/users.sql", 'db/conf.txt’deki kullanıcı ve şifre (dosyadan okunur, ekranda görünmez).', 'medium');
        $s('Kontrol', 'mysql --defaults-extra-file=' . Ssh::q($login['file']) . ' -e "SHOW DATABASES; SELECT VERSION();"', 'Oyun veritabanları ve yeni sürüm görünmeli.');
        $s('Oyunu başlat', Profile::get('start', $p), 'Kanallar açılınca syserr’de “mysql” hatası olmamalı (Loglar).', 'low');
        $s('MySQL root şifresi koy (önerilir)', "mysql -u root -e \"ALTER USER 'root'@'localhost' IDENTIFIED BY 'BURAYA-GUCLU-SIFRE';\"", 'Yeni kurulumda root şifresizdir. Komutu terminale yazdıktan sonra şifreyi değiştirip Enter’a basın.', 'medium');
        Audit::log('system.db_plan', $actor, ($old ?? '-') . ' → ' . $target);
        return [
            'from' => $old, 'to' => $target, 'mysql8' => $isMysql8, 'dump' => $dump,
            'warnings' => array_values(array_filter([
                $dump ? null : 'Henüz yedek yok: planı uygulamadan önce “Yedek al” çalıştırın.',
                $isMysql8 ? 'MySQL 8 eski Metin2 kaynaklarında sorun çıkarabilir (sql_mode, şifre eklentisi). Uyumluluk ayarı bunları kapatır; yine de önce bir test sunucusunda denemek en güvenlisi.' : null,
                $old && preg_match('/(\d)(\d+)-/', $old, $om) && $tm[1] === 'mysql' && (int) ($tm[2] . $tm[3]) - (int) ($om[1] . $om[2]) > 25 ? 'Büyük sürüm atlaması: veriler dosya olarak değil, yedekten (SQL) aktarılır — bu yüzden güvenli.' : null,
            ])),
            'steps' => $steps,
        ];
    }
}
