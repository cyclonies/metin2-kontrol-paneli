<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;

/**
 * Package installer for the game server.
 *
 * Works in whichever mode the server supports, checked live every time:
 *  - pkg   : binary packages from the FreeBSD repository (fast)
 *  - ports : the repository is gone (EOL release, e.g. FreeBSD 13 after April 2026) → packages are
 *            compiled from the ports tree; the matching tree for the exact release can be fetched
 *  - none  : neither works → explain (upgrade) instead of failing silently
 *
 * The catalog below names each package by its port origin (category/name). FreshPorts links,
 * ports-mode builds and availability checks all use that origin. Version families (gcc, llvm,
 * python …) are expanded from what the repository / ports tree really offers on this server.
 */
final class Packages
{
    private const NAME_RE = '/^[A-Za-z0-9][A-Za-z0-9._+-]{0,79}$/';
    private const ORIGIN_RE = '#^[a-z0-9_-]+/[A-Za-z0-9._+-]+$#';

    /** Version families: listed from the live repo (pkg regex) or ports tree (glob). */
    public const FAMILIES = [
        'gcc' => ['cat' => 'compilers', 'title' => 'GCC', 'desc' => 'GNU C/C++ derleyicisi. Metin2 kaynakları çoğunlukla belirli bir sürüm ister (Makefile’daki CC = g++9 gibi).', 'pkg' => '^gcc[0-9]+$', 'ports' => 'lang/gcc[0-9]*', 'm2' => true],
        'llvm' => ['cat' => 'compilers', 'title' => 'LLVM / Clang', 'desc' => 'Clang derleyicisinin ayrı sürümleri (temel sistemdeki clang dışında).', 'pkg' => '^llvm[0-9]+$', 'ports' => 'devel/llvm[0-9]*'],
        'python' => ['cat' => 'languages', 'title' => 'Python', 'desc' => 'Python yorumlayıcısı. Bazı derleme betikleri ve araçlar ister.', 'pkg' => '^python(2[0-9]|3[0-9]+)$', 'ports' => 'lang/python[23][0-9]*'],
        'lua' => ['cat' => 'languages', 'title' => 'Lua', 'desc' => 'Lua yorumlayıcısı ve kütüphanesi.', 'pkg' => '^lua5[0-9]$', 'ports' => 'lang/lua5[0-9]'],
        'perl' => ['cat' => 'languages', 'title' => 'Perl', 'desc' => 'Perl 5. Birçok port ve betik gerektirir.', 'pkg' => '^perl5(\.[0-9]+)?$', 'ports' => 'lang/perl5.[0-9]*'],
        'php' => ['cat' => 'languages', 'title' => 'PHP', 'desc' => 'PHP (web paneli, item shop, sitede kullanılır).', 'pkg' => '^php[0-9]+$', 'ports' => 'lang/php[0-9]*'],
        'node' => ['cat' => 'languages', 'title' => 'Node.js', 'desc' => 'JavaScript çalışma ortamı.', 'pkg' => '^node[0-9]+$', 'ports' => 'www/node[0-9]*'],
        'mysql-server' => ['cat' => 'databases', 'title' => 'MySQL Server', 'desc' => 'Oyun veritabanı sunucusu. Mevcut kurulumla aynı ana sürümü seçin; sürüm değiştirmek veri dönüşümü ister.', 'pkg' => '^mysql[0-9]+-server$', 'ports' => 'databases/mysql[0-9]*-server', 'm2' => true],
        'mysql-client' => ['cat' => 'databases', 'title' => 'MySQL Client', 'desc' => 'mysql komutu ve libmysqlclient (game/db derlemesi bunu ister).', 'pkg' => '^mysql[0-9]+-client$', 'ports' => 'databases/mysql[0-9]*-client', 'm2' => true],
        'mariadb-server' => ['cat' => 'databases', 'title' => 'MariaDB Server', 'desc' => 'MySQL uyumlu veritabanı sunucusu.', 'pkg' => '^mariadb[0-9]+-server$', 'ports' => 'databases/mariadb[0-9]*-server'],
        'mariadb-client' => ['cat' => 'databases', 'title' => 'MariaDB Client', 'desc' => 'MariaDB istemcisi ve kütüphanesi.', 'pkg' => '^mariadb[0-9]+-client$', 'ports' => 'databases/mariadb[0-9]*-client'],
    ];

    /** [name, origin, title, description, metin2-relevant] */
    public const CATALOG = [
        'build' => ['Derleme araçları', [
            ['gmake', 'devel/gmake', 'GNU Make', 'Metin2 Makefile’larının neredeyse hepsi GNU make ister.', true],
            ['makedepend', 'devel/makedepend', 'makedepend', 'Makefile “dep” adımında bağımlılık listesi üretir.', true],
            ['cmake', 'devel/cmake', 'CMake', 'Yeni nesil kaynakların derleme sistemi.', false],
            ['ninja', 'devel/ninja', 'Ninja', 'Hızlı derleme sistemi (CMake ile).', false],
            ['ccache', 'devel/ccache', 'ccache', 'Derleyici önbelleği; tekrar derlemeleri çok hızlandırır.', false],
            ['bison', 'devel/bison', 'Bison', 'Ayrıştırıcı üreteci (bazı lua/qc derlemeleri).', false],
            ['autoconf', 'devel/autoconf', 'Autoconf', 'configure betikleri üretir.', false],
            ['automake', 'devel/automake', 'Automake', 'Makefile.in üretir.', false],
            ['libtool', 'devel/libtool', 'Libtool', 'Paylaşımlı kütüphane derleme yardımcısı.', false],
            ['pkgconf', 'devel/pkgconf', 'pkgconf', 'Kütüphane bayraklarını bulur (pkg-config).', false],
            ['binutils', 'devel/binutils', 'GNU Binutils', 'GNU ld, as, objdump.', false],
            ['gdb', 'devel/gdb', 'GDB', 'Hata ayıklayıcı; game.core dosyalarını incelemek için.', true],
            ['git', 'devel/git', 'Git', 'Kaynak kodu sürüm kontrolü.', false],
            ['subversion', 'devel/subversion', 'Subversion', 'svn / svnversion (eski kaynaklar sürüm numarası için ister).', false],
        ]],
        'compilers' => ['Derleyiciler', []],
        'libs' => ['Metin2 kütüphaneleri', [
            ['boost-libs', 'devel/boost-libs', 'Boost', 'C++ kütüphaneleri (game/db).', true],
            ['cryptopp', 'security/cryptopp', 'Crypto++', 'Şifreleme kütüphanesi (game).', true],
            ['devil', 'graphics/devil', 'DevIL', 'Görüntü kütüphanesi (harita / guild işaretleri).', true],
            ['lzo2', 'archivers/lzo2', 'LZO', 'Paket sıkıştırma.', true],
            ['zstd', 'archivers/zstd', 'Zstandard', 'Sıkıştırma (yeni MySQL istemcileri ister).', true],
            ['libiconv', 'converters/libiconv', 'libiconv', 'Karakter seti dönüşümü.', true],
            ['libfmt', 'devel/libfmt', '{fmt}', 'Biçimlendirme kütüphanesi (yeni kaynaklar).', false],
            ['spdlog', 'devel/spdlog', 'spdlog', 'Loglama kütüphanesi (yeni kaynaklar).', false],
            ['googletest', 'devel/googletest', 'GoogleTest', 'Test kütüphanesi.', false],
            ['minizip', 'archivers/minizip', 'minizip', 'zip okuma/yazma.', false],
            ['jpeg-turbo', 'graphics/jpeg-turbo', 'libjpeg-turbo', 'JPEG kütüphanesi (DevIL bağımlılığı).', false],
            ['png', 'graphics/png', 'libpng', 'PNG kütüphanesi.', false],
            ['tiff', 'graphics/tiff', 'libtiff', 'TIFF kütüphanesi.', false],
            ['gmp', 'math/gmp', 'GMP', 'Büyük sayı aritmetiği.', false],
            ['libevent', 'devel/libevent', 'libevent', 'Olay döngüsü kütüphanesi.', false],
            ['libsodium', 'security/libsodium', 'libsodium', 'Modern şifreleme.', false],
            ['onetbb', 'devel/onetbb', 'oneTBB', 'Paralel programlama kütüphanesi.', false],
        ]],
        'languages' => ['Diller', [
            ['py312-pip', 'devel/py-pip', 'pip (Python)', 'Python paket yöneticisi.', false],
        ]],
        'databases' => ['Veritabanı', [
            ['phpmyadmin5', 'databases/phpmyadmin5', 'phpMyAdmin', 'Web’den veritabanı yönetimi.', false],
        ]],
        'tools' => ['Sunucu araçları', [
            ['tmux', 'sysutils/tmux', 'tmux', 'Kalıcı terminal oturumu (panel terminali kullanır).', true],
            ['screen', 'sysutils/screen', 'GNU Screen', 'Kalıcı terminal oturumu.', false],
            ['htop', 'sysutils/htop', 'htop', 'Canlı süreç izleme.', true],
            ['nano', 'editors/nano', 'nano', 'Kolay metin düzenleyici.', true],
            ['vim', 'editors/vim', 'Vim', 'Metin düzenleyici.', false],
            ['mc', 'misc/mc', 'Midnight Commander', 'Konsol dosya yöneticisi.', false],
            ['bash', 'shells/bash', 'Bash', 'Bash kabuğu.', false],
            ['zsh', 'shells/zsh', 'Zsh', 'Zsh kabuğu.', false],
            ['wget', 'ftp/wget', 'wget', 'Dosya indirme.', false],
            ['curl', 'ftp/curl', 'curl', 'HTTP istemcisi.', false],
            ['rsync', 'net/rsync', 'rsync', 'Hızlı dosya eşitleme / yedek aktarma.', true],
            ['zip', 'archivers/zip', 'zip', 'zip arşivi oluşturma.', false],
            ['unzip', 'archivers/unzip', 'unzip', 'zip arşivi açma.', true],
            ['7-zip', 'archivers/7-zip', '7-Zip', '7z / rar dahil çok biçimli arşiv aracı.', false],
            ['ncdu', 'sysutils/ncdu', 'ncdu', 'Disk kullanımını klasör klasör gösterir.', false],
            ['tree', 'sysutils/tree', 'tree', 'Klasör ağacını listeler.', false],
            ['lsof', 'sysutils/lsof', 'lsof', 'Açık dosya / port gösterir.', false],
            ['sudo', 'security/sudo', 'sudo', 'Yetkili komut çalıştırma.', false],
            ['smartmontools', 'sysutils/smartmontools', 'smartmontools', 'Disk sağlığı (SMART).', false],
        ]],
        'web' => ['Web ve güvenlik', [
            ['nginx', 'www/nginx', 'nginx', 'Web sunucusu (site, item shop).', false],
            ['apache24', 'www/apache24', 'Apache 2.4', 'Web sunucusu.', false],
            ['py312-fail2ban', 'security/py-fail2ban', 'Fail2ban', 'Kaba kuvvet saldırılarını engeller (SSH).', false],
            ['iftop', 'net-mgmt/iftop', 'iftop', 'Anlık ağ trafiği.', false],
            ['openssl', 'security/openssl', 'OpenSSL (port)', 'Temel sistemdekinden yeni OpenSSL.', false],
            ['ca_root_nss', 'security/ca_root_nss', 'CA sertifikaları', 'HTTPS indirmeleri için kök sertifikalar.', true],
        ]],
    ];

    public const CATEGORY_ORDER = ['build', 'compilers', 'libs', 'languages', 'databases', 'tools', 'web'];

    /* ================================================================== state */

    /** Mode, system facts, installed packages and the catalog with live availability. */
    public static function overview(Ssh $ssh, bool $refresh = false): array
    {
        Catalog::refresh($refresh);
        $C = Catalog::packages();
        $CATALOG = $C['catalog'];
        $FAMILIES = $C['families'];
        $famPkg = implode('|', array_map(static fn($f) => '(' . trim($f['pkg'], '^$') . ')', $FAMILIES)) ?: 'm2p-none';
        $names = [];
        foreach ($CATALOG as [, $items]) {
            foreach ($items as $it) {
                $names[] = preg_quote($it[0], '/');
                if (str_contains($it[1], '/py-')) {
                    $base = substr(strrchr($it[1], '/') ?: '', 4);
                    if ($base !== '') {
                        $names[] = 'py[0-9]+-' . preg_quote($base, '/');
                    }
                } elseif (str_starts_with($it[0], 'phpmyadmin')) {
                    $names[] = 'phpmyadmin[0-9]*.*';
                }
            }
        }
        $rx = Ssh::q('^((' . implode('|', $names) . ')|' . $famPkg . ')$');
        $globs = implode(' ', array_map(static fn($f) => '/usr/ports/' . $f['ports'], $FAMILIES));
        $origins = [];
        foreach ($CATALOG as [, $items]) {
            foreach ($items as $it) {
                $origins[] = $it[1];
            }
        }
        $ol = implode(' ', array_map([Ssh::class, 'q'], $origins));
        $upd = $refresh ? 'env ASSUME_ALWAYS_YES=yes pkg update -f >/dev/null 2>&1' : 'env ASSUME_ALWAYS_YES=yes pkg update -q >/dev/null 2>&1';
        $script = <<<SH
echo "@@SYS"; uname -m; freebsd-version -u 2>/dev/null || uname -r; id -u; pkg config ABI 2>/dev/null; pkg -v 2>/dev/null
echo "@@REPO"; if $upd; then echo ok; else echo fail; pkg -vv 2>/dev/null | grep -m1 'url' | sed 's/.*: *"\\(.*\\)".*/\\1/'; fi
echo "@@PORTS"; if [ -f /usr/ports/Makefile ]; then echo yes; stat -f %m /usr/ports/Makefile 2>/dev/null; else echo no; fi
echo "@@INSTALLED"; pkg query '%n\t%v\t%o' 2>/dev/null
echo "@@AVAIL"; pkg rquery -x '%n\t%v\t%o' $rx 2>/dev/null
echo "@@PORTSAVAIL"
if [ -f /usr/ports/Makefile ]; then
  for o in $ol; do [ -f "/usr/ports/\$o/Makefile" ] && echo "\$o"; done
  for d in $globs; do [ -f "\$d/Makefile" ] && echo "\${d#/usr/ports/}"; done
fi
echo "@@END"
SH;
        $out = $ssh->run($script, 85)['out'];
        $sec = self::sections($out);
        $sys = $sec['SYS'] ?? [];
        $repoOk = ($sec['REPO'][0] ?? '') === 'ok';
        $ports = ($sec['PORTS'][0] ?? '') === 'yes';
        $mode = $repoOk ? 'pkg' : ($ports ? 'ports' : 'none');
        $installed = [];
        foreach ($sec['INSTALLED'] ?? [] as $l) {
            $p = explode("\t", $l);
            if (count($p) >= 3) {
                $installed[$p[0]] = ['version' => $p[1], 'origin' => $p[2]];
            }
        }
        $avail = [];
        $availByOrigin = [];
        foreach ($sec['AVAIL'] ?? [] as $l) {
            $p = explode("\t", $l);
            if (count($p) >= 3) {
                $avail[$p[0]] = ['version' => $p[1], 'origin' => $p[2]];
                $availByOrigin[$p[2]] = ['name' => $p[0], 'version' => $p[1], 'origin' => $p[2]];
            }
        }
        $portsAvail = array_flip($sec['PORTSAVAIL'] ?? []);
        $installedByOrigin = [];
        foreach ($installed as $n => $i) {
            $installedByOrigin[$i['origin']] = $n;
        }

        $item = static function (string $name, string $origin, string $title, string $desc, bool $m2) use ($installed, $avail, $availByOrigin, $portsAvail, $mode, $installedByOrigin): array {
            $inst = $installed[$name] ?? (isset($installedByOrigin[$origin]) ? $installed[$installedByOrigin[$origin]] + ['name' => $installedByOrigin[$origin]] : null);
            $av = $avail[$name] ?? ($availByOrigin[$origin] ?? null);
            $realName = $inst['name'] ?? ($av['name'] ?? $name);
            return [
                'name' => $realName, 'origin' => $origin, 'title' => $title, 'desc' => $desc, 'm2' => $m2,
                'installed' => $inst['version'] ?? null,
                'available' => $mode === 'pkg' ? ($av['version'] ?? null) : ($mode === 'ports' && isset($portsAvail[$origin]) ? 'ports' : null),
                'link' => 'https://www.freshports.org/' . $origin . '/',
            ];
        };

        $cats = [];
        foreach ($C['order'] as $key) {
            if (!isset($CATALOG[$key])) {
                continue;
            }
            [$label, $items] = $CATALOG[$key];
            $list = [];
            foreach ($items as $it) {
                [$n, $o, $t, $d, $m2] = $it;
                $list[] = $item($n, $o, $t, $d, $m2) + ['custom' => !empty($it[5])];
            }
            $fams = [];
            foreach ($FAMILIES as $fk => $f) {
                if ($f['cat'] !== $key) {
                    continue;
                }
                // versions = repo names (pkg) or port folders (ports) + whatever is installed
                $versions = [];
                $rx = '/' . $f['pkg'] . '/';
                foreach ($mode === 'pkg' ? $avail : [] as $n => $a) {
                    if (preg_match($rx, $n)) {
                        $versions[$n] = $item($n, $a['origin'], $f['title'] . ' ' . self::versionLabel($n), '', !empty($f['m2']));
                        $versions[$n]['available'] = $a['version'];
                    }
                }
                if ($mode === 'ports') {
                    $glob = '#^' . str_replace(['.', '*', '[0-9]', '[23]'], ['\.', '.*', '[0-9]', '[23]'], $f['ports']) . '$#';
                    foreach (array_keys($portsAvail) as $o) {
                        $n = basename((string) $o);
                        // the glob is wide (lang/php* also matches php81-extensions): the name must be a real version
                        if (preg_match($glob, (string) $o) && preg_match($rx, $n)) {
                            $versions[$n] = $item($n, (string) $o, $f['title'] . ' ' . self::versionLabel($n), '', !empty($f['m2']));
                        }
                    }
                }
                foreach ($installed as $n => $i) {
                    if (preg_match($rx, $n) && !isset($versions[$n])) {
                        $versions[$n] = $item($n, $i['origin'], $f['title'] . ' ' . self::versionLabel($n), '', !empty($f['m2']));
                    }
                }
                uksort($versions, static fn($a, $b) => self::versionKey($b) <=> self::versionKey($a));
                $fams[] = ['key' => $fk, 'title' => $f['title'], 'desc' => $f['desc'], 'm2' => !empty($f['m2']), 'versions' => array_values($versions)];
            }
            $cats[] = ['key' => $key, 'label' => $label, 'items' => $list, 'families' => $fams];
        }

        $release = $sys[1] ?? '';
        return [
            'mode' => $mode,
            'system' => ['arch' => $sys[0] ?? '', 'release' => $release, 'root' => ($sys[2] ?? '') === '0', 'abi' => $sys[3] ?? '', 'pkg' => $sys[4] ?? ''],
            'repo' => ['ok' => $repoOk, 'url' => $sec['REPO'][1] ?? null],
            'ports' => ['present' => $ports, 'updated' => isset($sec['PORTS'][1]) ? (int) $sec['PORTS'][1] : null, 'source' => self::portsUrls($sys[0] ?? '', $release)],
            'eol' => !$repoOk && preg_match('/^(\d+)\./', $release, $m) ? (int) $m[1] : null,
            'installed_count' => count($installed),
            'catalog' => Catalog::status(),
            'categories' => $cats,
            'links' => [
                'upgrade' => 'https://docs.freebsd.org/en/books/handbook/cutting-edge/#freebsdupdate-upgrade',
                'ports' => 'https://docs.freebsd.org/en/books/handbook/ports/',
                'eol' => 'https://www.freebsd.org/security/unsupported/',
                'freshports' => 'https://www.freshports.org/',
            ],
        ];
    }

    /** Live search in the repository (pkg) or ports tree (ports). */
    public static function search(Ssh $ssh, string $q): array
    {
        if (!preg_match('/^[A-Za-z0-9._+-]{2,40}$/', $q)) {
            throw ApiError::validation('q', 'En az 2 karakter; harf, rakam, nokta, tire.');
        }
        $qq = Ssh::q($q);
        $script = <<<SH
if env ASSUME_ALWAYS_YES=yes pkg update -q >/dev/null 2>&1; then
  echo "@@MODE pkg"
  pkg rquery -x '%n\t%v\t%o\t%c' $qq 2>/dev/null | head -n 80
elif [ -f /usr/ports/Makefile ]; then
  echo "@@MODE ports"
  find /usr/ports -mindepth 2 -maxdepth 2 -type d -iname "*"$qq"*" 2>/dev/null | head -n 80 | while IFS= read -r d; do
    c=\$(grep -m1 '^COMMENT' "\$d/Makefile" 2>/dev/null | sed 's/^COMMENT[?]*=[[:space:]]*//')
    printf '%s\tports\t%s\t%s\n' "\$(basename "\$d")" "\${d#/usr/ports/}" "\$c"
  done
else
  echo "@@MODE none"
fi
echo "@@INSTALLED"; pkg query '%n\t%v' 2>/dev/null
SH;
        $out = $ssh->run($script, 60)['out'];
        $mode = preg_match('/^@@MODE (\w+)/m', $out, $m) ? $m[1] : 'none';
        [$res, $inst] = array_pad(explode('@@INSTALLED', $out, 2), 2, '');
        $installed = [];
        foreach (preg_split('/\R/', trim($inst)) ?: [] as $l) {
            $p = explode("\t", $l);
            if (count($p) >= 2) {
                $installed[$p[0]] = $p[1];
            }
        }
        $items = [];
        foreach (preg_split('/\R/', $res) ?: [] as $l) {
            $p = explode("\t", trim($l));
            if (count($p) >= 3 && preg_match(self::NAME_RE, $p[0])) {
                $items[] = ['name' => $p[0], 'available' => $p[1], 'origin' => $p[2], 'desc' => Text::toUtf8($p[3] ?? '')['text'],
                    'installed' => $installed[$p[0]] ?? null, 'link' => 'https://www.freshports.org/' . $p[2] . '/'];
            }
        }
        // exact name first, then shorter names
        usort($items, static fn($a, $b) => [$a['name'] !== $q, strlen($a['name'])] <=> [$b['name'] !== $q, strlen($b['name'])]);
        return ['mode' => $mode, 'items' => $items];
    }

    /* ================================================================== jobs */

    /**
     * Shell for installing packages in whatever mode works at run time.
     * @param array<int, array{name: string, origin: ?string}> $items
     */
    public static function installScript(array $items): string
    {
        $items = array_values(array_filter($items, static fn($i) => preg_match(self::NAME_RE, $i['name']) && ($i['origin'] === null || preg_match(self::ORIGIN_RE, $i['origin']))));
        if (!$items) {
            throw ApiError::validation('packages', 'Kurulacak paket yok.');
        }
        $names = implode(' ', array_map(static fn($i) => Ssh::q($i['name']), $items));
        $pairs = implode(' ', array_map(static fn($i) => Ssh::q($i['name'] . '|' . ($i['origin'] ?? '')), $items));
        return <<<SH
echo "@@STEP paketler"
SUDO=""
if [ "\$(id -u)" != "0" ]; then
  if command -v sudo >/dev/null 2>&1; then SUDO="sudo -n"; else echo "Paket kurmak için root gerekli (sudo da yok)."; echo "@@FAIL paketler 1"; exit 1; fi
fi
export ASSUME_ALWAYS_YES=yes BATCH=yes DISABLE_VULNERABILITIES=yes
command -v pkg >/dev/null 2>&1 || \$SUDO env ASSUME_ALWAYS_YES=yes /usr/sbin/pkg bootstrap -f || true
if \$SUDO pkg update; then
  echo "== Kip: pkg (hazır paket)"
  if ! \$SUDO pkg install -y $names; then
    echo ""; echo "Toplu kurulum başarısız; paketler tek tek deneniyor…"
    failed=""
    for pair in $pairs; do
      p="\${pair%%|*}"; o="\${pair#*|}"
      if \$SUDO pkg install -y "\$p"; then
        continue
      elif [ -n "\$o" ] && \$SUDO pkg install -y "\$o"; then
        continue
      fi
      failed="\$failed \$p"
    done
    [ -z "\$failed" ] || { echo "Kurulamayan paketler:\$failed"; echo "@@FAIL paketler 1"; exit 1; }
  fi
elif [ -f /usr/ports/Makefile ]; then
  echo "== Paket deposuna ulaşılamadı (sürüm desteği bitmiş olabilir). Kip: ports — kaynaktan derlenecek."
  echo "== Uyarı: büyük portlar (gcc, llvm, mysql) tek işlemcide saatler sürebilir."
  # FreeBSD's own copy of every distfile first; dead upstream mirrors no longer stall the build for minutes
  DISTCACHE='http://distcache.FreeBSD.org/ports-distfiles/\${DIST_SUBDIR}/'
  failed=""
  for pair in $pairs; do
    n=\${pair%%|*}; o=\${pair#*|}
    if pkg info -e "\$n" 2>/dev/null || { [ -n "\$o" ] && pkg query '%o' 2>/dev/null | grep -qx "\$o"; }; then echo "== \$n zaten kurulu"; continue; fi
    [ -n "\$o" ] && [ -f "/usr/ports/\$o/Makefile" ] || o=\$(ls -d /usr/ports/*/"\$n" 2>/dev/null | head -n 1 | sed 's#^/usr/ports/##')
    if [ -z "\$o" ] || [ ! -f "/usr/ports/\$o/Makefile" ]; then echo "== \$n ports ağacında yok"; failed="\$failed \$n"; continue; fi
    # how many ports this will build (missing dependencies + the port itself): the panel turns it into a percentage
    m=\$(\$SUDO make -C "/usr/ports/\$o" missing 2>/dev/null | wc -l | tr -d ' ')
    echo "== \$n: derlenecek port sayısı \$((\${m:-0} + 1)) (eksik bağımlılık \${m:-0} + kendisi)"
    echo "== \$n derleniyor (/usr/ports/\$o)"
    if \$SUDO nice -n 15 make -C "/usr/ports/\$o" BATCH=yes DISABLE_VULNERABILITIES=yes "MASTER_SITE_OVERRIDE=\$DISTCACHE" "FETCH_ARGS=-Fpr -T 45" install clean; then echo "== \$n kuruldu"; else failed="\$failed \$n"; fi
  done
  [ -z "\$failed" ] || { echo "Kurulamayan paketler:\$failed"; echo "@@FAIL paketler 1"; exit 1; }
else
  echo "Paket deposuna ulaşılamıyor ve ports ağacı yok."
  echo "Panel → Paketler → “Ports ağacını kur” ile kaynaktan derlemeyi açın ya da FreeBSD sürümünü yükseltin."
  echo "@@FAIL paketler 1"; exit 1
fi
echo "@@OK paketler"

SH;
    }

    public static function install(Ssh $ssh, array $items, array $actor, bool $backup = false): array
    {
        $clean = [];
        foreach ($items as $i) {
            $name = is_array($i) ? (string) ($i['name'] ?? '') : (string) $i;
            $origin = is_array($i) && !empty($i['origin']) ? (string) $i['origin'] : null;
            if (preg_match(self::NAME_RE, $name) && ($origin === null || preg_match(self::ORIGIN_RE, $origin))) {
                $clean[$name] = ['name' => $name, 'origin' => $origin ?? self::originOf($name)];
            }
        }
        if (!$clean || count($clean) > 40) {
            throw ApiError::validation('packages', '1–40 paket seçin.');
        }
        // a second database server next to the running one = conflicting packages / broken data dir
        $servers = array_filter(array_keys($clean), static fn($n) => (bool) preg_match('/^(mysql|mariadb|percona)\d+-server$/', $n));
        if ($servers) {
            $have = trim($ssh->run("pkg query '%n' 2>/dev/null | grep -E '^(mysql|mariadb|percona)[0-9]+-server\$' | head -n 1", 15)['out']);
            if ($have !== '' && !in_array($have, $servers, true)) {
                throw new ApiError("Sunucuda zaten $have kurulu. Veritabanı sürümü değiştirmek veriyi taşımayı gerektirir: Paketler → Sistem ve veritabanı → “Veritabanı sürümünü değiştir” adımlarını kullanın.", 409, 'db_switch_required');
            }
        }
        [$pre, $steps] = self::backupFirst($ssh, $actor, $backup);
        $job = Build::runJob($ssh, $pre . self::installScript(array_values($clean)), 'pkg', ['packages' => array_keys($clean), 'origins' => array_values(array_filter(array_column($clean, 'origin'))), 'steps' => [...$steps, 'paketler'], 'backup' => $backup]);
        Audit::log('packages.install', $actor, implode(' ', array_keys($clean)), ['backup' => $backup]);
        return $job;
    }

    /** Removes packages — refused when other installed packages still need them. */
    /**
     * $autoremove: afterwards also delete dependencies nothing needs any more (a ports build can bring
     * dozens). $pre: shell run right before the delete (e.g. stop the tool's service).
     */
    public static function remove(Ssh $ssh, array $names, array $actor, bool $backup = false, bool $autoremove = false, string $pre = ''): array
    {
        $names = array_values(array_unique(array_filter($names, static fn($n) => is_string($n) && preg_match(self::NAME_RE, $n))));
        if (!$names) {
            throw ApiError::validation('packages', 'Kaldırılacak paket seçin.');
        }
        if (array_intersect($names, ['pkg'])) {
            throw ApiError::validation('packages', 'pkg kaldırılamaz.');
        }
        $q = implode(' ', array_map([Ssh::class, 'q'], $names));
        $deps = trim($ssh->run("for n in $q; do r=\$(pkg query '%rn' \"\$n\" 2>/dev/null | tr '\\n' ' '); [ -n \"\$r\" ] && echo \"\$n: \$r\"; done; true", 30)['out']);
        if ($deps !== '') {
            throw new ApiError("Bu paketleri başka paketler kullanıyor, kaldırılırsa onlar da bozulur:\n$deps", 409, 'pkg_in_use');
        }
        $script = "echo \"@@STEP kaldırma\"\nSUDO=''; [ \"\$(id -u)\" = 0 ] || SUDO='sudo -n'\n" . $pre
            . "\$SUDO env ASSUME_ALWAYS_YES=yes pkg delete -y $q || { echo \"@@FAIL kaldırma 1\"; exit 1; }\n"
            . ($autoremove ? "echo \"== Artık kullanılmayan bağımlılıklar kaldırılıyor\"\n\$SUDO env ASSUME_ALWAYS_YES=yes pkg autoremove -y || echo \"(bağımlılık temizliği başarısız; paket yine de kaldırıldı)\"\n" : '')
            . "echo \"@@OK kaldırma\"\n";
        [$pre, $steps] = self::backupFirst($ssh, $actor, $backup);
        $job = Build::runJob($ssh, $pre . $script, 'pkg', ['packages' => $names, 'steps' => [...$steps, 'kaldırma'], 'remove' => true, 'autoremove' => $autoremove, 'backup' => $backup]);
        Audit::log('packages.remove', $actor, implode(' ', $names));
        return $job;
    }

    /** Downloads the ports tree that matches this exact release and unpacks it to /usr/ports. */
    /** "Back up first": the backup runs in the same job, before the change (never skipped by a dropped connection). */
    private static function backupFirst(Ssh $ssh, array $actor, bool $backup): array
    {
        if (!$backup) {
            return ['', []];
        }
        [$script] = System::backupScript($ssh, $actor);
        // a failed backup stops the job: nothing is changed without the requested safety copy
        // own subshell: its umask 077 must not leak into the install that follows
        return ["(\n" . $script . "\n) || exit 1\n", ['yedek']];
    }

    public static function setupPorts(Ssh $ssh, array $actor, bool $backup = false): array
    {
        $script = <<<'SH'
echo "@@STEP ports"
[ "$(id -u)" = 0 ] || { echo "Ports ağacını kurmak için root gerekli."; echo "@@FAIL ports 1"; exit 1; }
if [ -f /usr/ports/Makefile ]; then echo "/usr/ports zaten var."; echo "@@OK ports"; exit 0; fi
arch=$(uname -m); rel=$(freebsd-version -u 2>/dev/null || uname -r); rel=${rel%%-p*}
echo "== Sürüm: $rel / $arch"
f=/var/tmp/m2panel-ports.txz; ok=""
for u in "https://download.freebsd.org/releases/$arch/$rel/ports.txz" "http://ftp-archive.freebsd.org/pub/FreeBSD-Archive/old-releases/$arch/$rel/ports.txz"; do
  echo "== İndiriliyor: $u"
  if fetch -o "$f" "$u"; then ok=1; break; fi
done
[ -n "$ok" ] || { echo "Bu sürüm için ports.txz bulunamadı."; echo "@@FAIL ports 1"; exit 1; }
echo "== Arşiv kontrol ediliyor…"
# release ports.txz holds "usr/ports/…" (extract at /), a snapshot may hold "ports/…" (extract at /usr)
first=$(tar -tf "$f" 2>/dev/null | head -n 20 | grep -m1 -E '^(\./)?(usr/)?ports/')
case "$first" in
  usr/ports/*|./usr/ports/*) dest=/ ;;
  ports/*|./ports/*) dest=/usr ;;
  *) echo "Arşiv beklenen yapıda değil (ilk girdi: $first)."; rm -f "$f"; echo "@@FAIL ports 1"; exit 1 ;;
esac
echo "== Açılıyor: /usr/ports (≈1 GB)…"
[ -d /usr/ports ] && [ -z "$(ls -A /usr/ports)" ] && rmdir /usr/ports
tar -xf "$f" -C "$dest" || { echo "Arşiv açılamadı (disk dolu olabilir)."; rm -f "$f"; echo "@@FAIL ports 1"; exit 1; }
rm -f "$f"
[ -f /usr/ports/Makefile ] || { echo "Açıldı ama /usr/ports/Makefile yok."; echo "@@FAIL ports 1"; exit 1; }
echo "== $(ls /usr/ports | wc -l | tr -d ' ') kategori hazır."
echo "@@OK ports"
SH;
        [$pre, $steps] = self::backupFirst($ssh, $actor, $backup);
        $job = Build::runJob($ssh, $pre . $script, 'ports', ['steps' => [...$steps, 'ports'], 'backup' => $backup]);
        Audit::log('packages.ports_setup', $actor);
        return $job;
    }

    /* ================================================================== helpers */

    /** Catalog origin for a package name (pkg names mostly equal the port folder name). */
    public static function originOf(string $name): ?string
    {
        $C = Catalog::packages();
        foreach ($C['catalog'] as [, $items]) {
            foreach ($items as $it) {
                if ($it[0] === $name) {
                    return $it[1];
                }
            }
        }
        foreach ($C['families'] as $f) {
            if (@preg_match('/' . $f['pkg'] . '/', $name)) {
                return dirname($f['ports']) . '/' . $name;
            }
        }
        return null;
    }

    /** Sortable number: llvm90 is 9.0 (old naming), llvm14 is 14; python311 is 3.11 … */
    private static function versionKey(string $name): float
    {
        $l = self::versionLabel($name);
        return preg_match('/^(\d+)(?:\.(\d+))?/', $l, $m) ? (float) ($m[1] . '.' . str_pad($m[2] ?? '0', 3, '0', STR_PAD_LEFT)) : 0.0;
    }

    private static function versionLabel(string $name): string
    {
        if (preg_match('/^llvm([4-9])0$/', $name, $m)) {
            return $m[1] . '.0';
        }
        if (preg_match('/^gcc([3-4])(\d)$/', $name, $m)) {
            return $m[1] . '.' . $m[2];
        }
        if (preg_match('/^(?:gcc|llvm|lua|node|php)(\d+)$/', $name, $m)) {
            return match (true) {
                str_starts_with($name, 'lua') => '5.' . substr($m[1], 1),
                str_starts_with($name, 'php') => substr($m[1], 0, 1) . '.' . substr($m[1], 1),
                default => $m[1],
            };
        }
        if (preg_match('/^python(\d)(\d+)$/', $name, $m)) {
            return $m[1] . '.' . $m[2];
        }
        if (preg_match('/^mariadb(1\d)(\d+)-/', $name, $m)) {
            return $m[1] . '.' . $m[2];          // mariadb106 → 10.6, mariadb1011 → 10.11, mariadb114 → 11.4
        }
        if (preg_match('/^(mysql|mariadb)(\d)(\d+)-/', $name, $m)) {
            return $m[2] . '.' . $m[3];
        }
        if ($name === 'perl5') {
            return 'varsayılan';
        }
        if (preg_match('/^perl5\.(\d+)$/', $name, $m)) {
            return '5.' . $m[1];
        }
        return $name;
    }

    private static function portsUrls(string $arch, string $release): array
    {
        $rel = preg_replace('/-p\d+$/', '', $release);
        return [
            "https://download.freebsd.org/releases/$arch/$rel/ports.txz",
            "http://ftp-archive.freebsd.org/pub/FreeBSD-Archive/old-releases/$arch/$rel/ports.txz",
        ];
    }

    private static function sections(string $out): array
    {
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
        return $sec;
    }
}
