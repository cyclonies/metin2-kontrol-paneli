<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;
use phpseclib3\Net\SFTP;

/**
 * Builds Metin2 server sources on the game server — any source tree, not one fixed layout.
 *
 *  sources()  finds source trees (folders with game/src + db/src Makefiles, or a CMake project)
 *  analyze()  reads every Makefile / CMakeLists, works out compilers, tools and libraries, checks
 *             what exists and maps what is missing to FreeBSD packages
 *  deps()     installs packages with pkg (background job)
 *  start()    runs the build detached (nohup), component by component, into a log
 *  status()   progress, steps, error lines, rule-based diagnosis, produced binaries
 *  deploy()   installs a produced game/db binary (old one is backed up, swap is atomic)
 */
final class Build
{
    private const PATH_RE = '#^/[A-Za-z0-9._/+@~-]{1,250}$#';
    private const PKG_RE = '/^[A-Za-z0-9][A-Za-z0-9._+-]{0,79}$/';
    private const COMP_RE = '#^[A-Za-z0-9._/-]{1,120}$#';

    /** Libraries that come with FreeBSD itself. */
    private const BASE_LIBS = ['c', 'm', 'md', 'z', 'pthread', 'thr', 'rt', 'util', 'kvm', 'crypt', 'c++', 'cxxrt', 'stdc++', 'gcc', 'gcc_s',
        'ssl', 'crypto', 'execinfo', 'elf', 'dl', 'bz2', 'lzma', 'ncurses', 'ncursesw', 'termcap', 'edit', 'readline', 'supc++', 'procstat', 'archive', 'bsdxml', 'sbuf', 'jail', 'geom', 'ipsec'];

    /** library name (without lib/-l) → package */
    private const LIB_PKGS = [
        'mysqlclient' => '@mysql', 'mysqlclient_r' => '@mysql', 'mariadb' => 'mariadb106-client',
        'IL' => 'devil', 'ILU' => 'devil', 'ILUT' => 'devil',
        'cryptopp' => 'cryptopp', 'lzo2' => 'lzo2', 'lzo' => 'lzo2', 'zstd' => 'zstd', 'lz4' => 'liblz4',
        'iconv' => 'libiconv', 'gtest' => 'googletest', 'gmock' => 'googletest',
        'jpeg' => 'jpeg-turbo', 'png' => 'png', 'png16' => 'png', 'tiff' => 'tiff', 'mng' => 'libmng', 'lcms' => 'lcms', 'lcms2' => 'lcms2',
        'jasper' => 'jasper', 'jbig' => 'jbigkit', 'fmt' => 'libfmt', 'spdlog' => 'spdlog', 'curl' => 'curl', 'minizip' => 'minizip',
        'python2.7' => 'python27', 'python3.9' => 'python39', 'python3.11' => 'python311',
        'lua5.1' => 'lua51', 'lua-5.1' => 'lua51', 'lua5.2' => 'lua52', 'lua5.3' => 'lua53', 'lua5.4' => 'lua54', 'luajit' => 'luajit',
        'tbb' => 'onetbb', 'jemalloc' => 'jemalloc', 'tcmalloc' => 'google-perftools', 'unwind' => 'libunwind', 'xml2' => 'libxml2',
        'event' => 'libevent', 'sodium' => 'libsodium', 'argon2' => 'libargon2', 'yaml-cpp' => 'yaml-cpp', 'pcre' => 'pcre', 'pcre2-8' => 'pcre2',
        'gmp' => 'gmp', 'mpfr' => 'mpfr', 'intl' => 'gettext-runtime', 'protobuf' => 'protobuf', 'hiredis' => 'hiredis',
    ];

    /** include folder under /usr/local/include → package */
    private const INC_PKGS = ['mysql' => '@mysql', 'boost' => 'boost-libs', 'IL' => 'devil', 'cryptopp' => 'cryptopp', 'lzo' => 'lzo2',
        'fmt' => 'libfmt', 'spdlog' => 'spdlog', 'gtest' => 'googletest', 'python2.7' => 'python27', 'lua51' => 'lua51', 'lua53' => 'lua53'];

    private const TOOL_PKGS = ['gmake' => 'gmake', 'makedepend' => 'makedepend', 'cmake' => 'cmake', 'ninja' => 'ninja', 'bison' => 'bison',
        'svnversion' => 'subversion', 'svn' => 'subversion', 'git' => 'git', 'python' => 'python3', 'python3' => 'python3', 'python2' => 'python27',
        'pkg-config' => 'pkgconf', 'ccache' => 'ccache', 'gperf' => 'gperf', 'autoconf' => 'autoconf', 'automake' => 'automake', 'libtool' => 'libtool'];

    /* ================================================================== sources */

    /** @return array<int, array{root: string, kind: string, components: string[], top: bool, files: string[]}> */
    public static function sources(Ssh $ssh): array
    {
        $prof = Servers::profile($ssh->server);
        $hint = Profile::get('srcs', $prof);
        $script = <<<'SH'
for d in "$HINT" /usr/home /home /root /opt /srv /usr/game /usr/src/metin2 "$HOME" $(find /usr -mindepth 1 -maxdepth 1 -type d ! -name src ! -name ports ! -name local ! -name include ! -name lib ! -name lib32 ! -name libexec ! -name libdata ! -name share ! -name obj ! -name bin ! -name sbin ! -name tests 2>/dev/null) /usr/local/src /usr/local/game; do
  [ -d "$d" ] && echo "$d"
done | sort -u | while IFS= read -r d; do
  find "$d" -maxdepth 6 \( -name .git -o -name node_modules -o -name obj -o -name .obj \) -prune -o -type f \( -path '*/game/src/Makefile' -o -path '*/game/src/makefile' -o -path '*/game/src/CMakeLists.txt' -o -path '*/game/CMakeLists.txt' -o -path '*/db/src/Makefile' -o -path '*/db/src/makefile' \) -print 2>/dev/null
done | sort -u | head -n 60
SH;
        $out = $ssh->run('HINT=' . Ssh::q($hint) . "\n" . $script, 85)['out']; // < Cloudflare's 100 s
        $roots = [];
        foreach (preg_split('/\R/', trim($out)) ?: [] as $f) {
            if ($f === '' || preg_match('#/(backup|yedek|old|bak)[^/]*/#i', $f)) {
                continue;
            }
            $root = preg_match('#/(game|db)/src/[^/]+$#', $f) ? dirname($f, 3) : dirname($f, 2);
            $roots[$root][] = $f;
        }
        $roots = array_filter($roots, static fn($r) => (bool) preg_match(self::PATH_RE, $r), ARRAY_FILTER_USE_KEY);
        if (!$roots) {
            return [];
        }
        // second look: what each root contains (components, top-level build file)
        $probe = '';
        foreach (array_keys($roots) as $i => $r) {
            $q = Ssh::q($r);
            $probe .= "echo \"@@ROOT $i\"; [ -f $q/Makefile ] && echo TOP; [ -f $q/CMakeLists.txt ] && echo CMAKE; "
                . "find $q -maxdepth 3 \\( -name Makefile -o -name makefile \\) -type f 2>/dev/null | sed 's#^$r/##' | head -n 40; "
                . "stat -f '@@MTIME %m' $q 2>/dev/null || true\n";
        }
        $info = [];
        $cur = null;
        foreach (preg_split('/\R/', $ssh->run($probe, 60)['out']) ?: [] as $line) {
            if (preg_match('/^@@ROOT (\d+)$/', $line, $m)) {
                $cur = (int) $m[1];
                $info[$cur] = ['top' => false, 'cmake' => false, 'makefiles' => [], 'mtime' => 0];
            } elseif ($cur !== null && $line === 'TOP') {
                $info[$cur]['top'] = true;
            } elseif ($cur !== null && $line === 'CMAKE') {
                $info[$cur]['cmake'] = true;
            } elseif ($cur !== null && preg_match('/^@@MTIME (\d+)/', $line, $m)) {
                $info[$cur]['mtime'] = (int) $m[1];
            } elseif ($cur !== null && trim($line) !== '' && str_contains($line, '/')) {
                $info[$cur]['makefiles'][] = trim($line);
            }
        }
        $list = [];
        foreach (array_keys($roots) as $i => $r) {
            $inf = $info[$i] ?? ['top' => false, 'cmake' => false, 'makefiles' => [], 'mtime' => 0];
            $kind = $inf['cmake'] && !$inf['makefiles'] ? 'cmake' : 'make';
            $list[] = [
                'root' => $r,
                'kind' => $kind,
                'components' => $kind === 'make' ? self::orderComponents(array_map('dirname', $inf['makefiles'])) : ['(cmake)'],
                'top' => $inf['top'],
                'mtime' => $inf['mtime'],
                'preferred' => $r === $hint || str_starts_with($hint, $r . '/'),
            ];
        }
        usort($list, static fn($a, $b) => [$b['preferred'], count($b['components'])] <=> [$a['preferred'], count($a['components'])]);
        return $list;
    }

    /** Libraries first (in the classic order), then anything else, then game and db last. */
    public static function orderComponents(array $dirs): array
    {
        $dirs = array_values(array_unique(array_filter($dirs, static fn($d) => $d !== '.' && $d !== '' && !preg_match('#(^|/)(include|test|tests|doc|docs|example|examples|cmake)(/|$)#i', $d))));
        $classic = ['libthecore', 'libpoly', 'libgame', 'liblua', 'libsql', 'libserverkey', 'libxtrap', 'libdevil', 'libmysql'];
        $rank = static function (string $d) use ($classic): array {
            $top = explode('/', $d)[0];
            if (($p = array_search($top, $classic, true)) !== false) {
                return [0, $p, $d];
            }
            if (str_starts_with(strtolower($top), 'lib')) {
                return [1, 0, $d];
            }
            if ($top === 'game') {
                return [3, 0, $d];
            }
            if ($top === 'db') {
                return [4, 0, $d];
            }
            return [2, 0, $d];
        };
        usort($dirs, static fn($a, $b) => $rank($a) <=> $rank($b));
        // liblua/Makefile drives liblua/src: building both would compile twice — keep the outer one
        return array_values(array_filter($dirs, static fn($d) => !in_array(dirname($d), $dirs, true)));
    }

    /* ================================================================== analyze */

    public static function analyze(Ssh $ssh, string $root): array
    {
        $root = self::checkRoot($root);
        $q = Ssh::q($root);
        $script = <<<SH
R=$q
echo "@@SYS"; uname -m; freebsd-version 2>/dev/null || uname -r; sysctl -n hw.ncpu 2>/dev/null || echo 1; id -u; [ -d /usr/lib32 ] && echo lib32 || echo nolib32
command -v pkg >/dev/null 2>&1 && echo pkg || echo nopkg
echo "@@PKGS"; pkg query '%n-%v' 2>/dev/null | grep -i -E '^(mysql|mariadb|percona)[0-9]*-(client|server)' | head -n 5
echo "@@FILES"
cd "\$R" || exit 3
find . -maxdepth 4 \( -name .git -o -name obj -o -name .obj \) -prune -o -type f \( -name Makefile -o -name makefile -o -name CMakeLists.txt -o -name '*.mk' \) -print 2>/dev/null | head -n 60 | while IFS= read -r f; do
  echo "@@FILE \$f"; head -c 65536 "\$f"; echo
done
echo "@@END"
SH;
        $res = $ssh->run($script, 60);
        if ($res['code'] === 3) {
            throw ApiError::notFound("Kaynak klasörü bulunamadı: $root");
        }
        $out = $res['out'];
        $sys = [];
        if (preg_match('/@@SYS\R(.*?)@@PKGS/s', $out, $m)) {
            $sys = array_values(array_filter(array_map('trim', preg_split('/\R/', $m[1]) ?: []), static fn($x) => $x !== '')); // keep "0" (uid of root)
        }
        $mysqlPkgs = preg_match('/@@PKGS\R(.*?)@@FILES/s', $out, $m) ? array_filter(array_map('trim', preg_split('/\R/', $m[1]) ?: [])) : [];
        $files = [];
        if (preg_match_all('/^@@FILE \.\/(.+?)\R(.*?)(?=^@@FILE |^@@END)/ms', $out, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $x) {
                $files[$x[1]] = $x[2];
            }
        }
        self::$lastFiles = $files;
        $arch = $sys[0] ?? '';
        $info = [
            'arch' => $arch,
            'os' => $sys[1] ?? '',
            'ncpu' => max(1, (int) ($sys[2] ?? 1)),
            'root_user' => ($sys[3] ?? '') === '0',
            'lib32' => ($sys[4] ?? '') === 'lib32',
            'has_pkg' => ($sys[5] ?? '') === 'pkg',
            'mysql_installed' => array_values($mysqlPkgs),
        ];

        $makefiles = array_filter($files, static fn($k) => !str_ends_with($k, 'CMakeLists.txt'), ARRAY_FILTER_USE_KEY);
        $kind = $makefiles ? 'make' : ($files ? 'cmake' : 'none');
        $components = $kind === 'make' ? self::orderComponents(array_map('dirname', array_keys(array_filter($makefiles, static fn($k) => preg_match('#(^|/)(Makefile|makefile)$#', $k), ARRAY_FILTER_USE_KEY)))) : [];

        // ---- requirements from the build files
        $req = [];
        $add = static function (string $type, string $name, string $check, ?string $pkg, string $from) use (&$req) {
            $key = $type . ':' . $name;
            $req[$key] ??= ['type' => $type, 'name' => $name, 'check' => $check, 'pkg' => $pkg, 'from' => []];
            if (!in_array($from, $req[$key]['from'], true)) {
                $req[$key]['from'][] = $from;
            }
        };
        $needsGnu = false;
        $m32 = false;
        foreach ($files as $path => $text) {
            $dir = dirname($path);
            $text = preg_replace('/\\\\\R/', ' ', $text) ?? $text; // join continued lines
            $active = implode("\n", array_filter(preg_split('/\R/', $text) ?: [], static fn($l) => !preg_match('/^\s*#/', $l)));
            if (str_ends_with($path, 'CMakeLists.txt')) {
                $add('tool', 'cmake', 'cmd', 'cmake', $path);
                foreach (self::cmakePackages($active) as [$n, $pkg]) {
                    $add('lib', $n, 'cmake', $pkg, $path);
                }
                continue;
            }
            if (preg_match('/\$\((shell|wildcard|patsubst|subst|foreach|filter|addprefix)\b|^\s*ifeq\b|^\s*ifneq\b|^\s*ifdef\b|^\s*-?include\s/m', $active)) {
                $needsGnu = true;
            }
            if (preg_match_all('/^\s*(?:CC|CXX|CPP|LD)\s*[:?+]?=\s*(?:ccache\s+)?(\S+)/m', $active, $cm)) {
                foreach ($cm[1] as $cc) {
                    if (!str_contains($cc, '$')) {
                        $add('compiler', basename($cc), 'cmd', self::compilerPkg(basename($cc)), $path);
                    }
                }
            }
            if (preg_match('/\bmakedepend\b/', $active)) {
                $add('tool', 'makedepend', 'cmd', 'makedepend', $path);
            }
            foreach (['bison', 'svnversion', 'git', 'python2', 'python3', 'ctags', 'gperf', 'ccache'] as $tool) {
                if (preg_match('/(^|[\s(`$;|])' . preg_quote($tool, '/') . '(\s|$|\))/m', $active)) {
                    $add('tool', $tool, 'cmd', self::map('tool_pkgs')[$tool] ?? null, $path);
                }
            }
            if (preg_match('/(^|\s)-m32(\s|$)/m', $active)) {
                $m32 = true;
            }
            $libDirs = [];
            if (preg_match_all('/(?:^|\s)-L\s*(\S+)/', $active, $lm)) {
                foreach ($lm[1] as $ld) {
                    if (!str_contains($ld, '$')) {
                        $libDirs[] = str_starts_with($ld, '/') ? $ld : self::joinPath($root . '/' . $dir, $ld);
                    }
                }
            }
            if (preg_match_all('/(?:^|[\s=])-l([A-Za-z0-9_+.-]+)/', $active, $lm)) {
                foreach (array_unique($lm[1]) as $lib) {
                    if (in_array($lib, self::BASE_LIBS, true) || preg_match('/^(thecore|poly|game|gamelib|lua|lualib|sql|serverkey|xtrap|theora)$/', $lib)) {
                        continue; // base system or built from this source tree
                    }
                    $pkg = self::libPkg($lib);
                    $add('lib', $lib, 'lib:' . implode(':', array_unique($libDirs)), $pkg, $path);
                }
            }
            if (preg_match_all('#(?:^|[\s=])((?:\.\./|\./|/)[A-Za-z0-9_./+-]+\.(?:a|so(?:\.\d+)*))(?=\s|$)#m', $active, $am)) {
                foreach (array_unique($am[1]) as $file) {
                    $abs = str_starts_with($file, '/') ? $file : self::joinPath($root . '/' . $dir, $file);
                    if (str_starts_with($abs, $root . '/') && preg_match('#/(libthecore|libpoly|libgame|liblua|libsql|libserverkey|libxtrap)/#', $abs)) {
                        continue; // produced by this build
                    }
                    $lib = preg_replace('/^lib|\.(a|so)(\.\d+)*$/', '', basename($abs));
                    $pkg = str_starts_with($abs, $root . '/') || !str_starts_with($abs, '/usr/local/') ? null
                        : (str_contains($abs, '/mysql/') ? '@mysql' : self::libPkg((string) $lib));
                    $add('file', $abs, 'file', $pkg, $path);
                }
            }
            if (preg_match_all('#(?:^|\s)-I\s*(/usr/local/include/[A-Za-z0-9_.+-]+)#', $active, $im)) {
                foreach (array_unique($im[1]) as $inc) {
                    $add('include', $inc, 'dir', self::map('inc_pkgs')[basename($inc)] ?? null, $path);
                }
            }
            if (preg_match_all('#(?:^|\s)-I\s*((?:\.\./|\./)[A-Za-z0-9_./+-]+)#', $active, $im)) {
                foreach (array_unique($im[1]) as $inc) {
                    $abs = self::joinPath($root . '/' . $dir, $inc);
                    if (!str_starts_with($abs, $root . '/') && !str_starts_with($abs, dirname($root) . '/')) {
                        continue;
                    }
                    $add('include', $abs, 'dir', null, $path);
                }
            }
        }
        if ($kind === 'make') {
            $add('tool', $needsGnu ? 'gmake' : 'make', 'cmd', $needsGnu ? 'gmake' : null, 'Makefile');
        }
        if ($m32 && $arch === 'amd64') {
            $add('file', '/usr/lib32/libc.so', 'file', null, '-m32 (32-bit derleme)');
        }

        // ---- check everything on the server in one go
        $checks = [];
        $i = 0;
        foreach ($req as $key => $r) {
            $id = 'C' . $i++;
            $req[$key]['id'] = $id;
            $n = Ssh::q($r['name']);
            if ($r['check'] === 'cmd') {
                $checks[] = "command -v $n >/dev/null 2>&1 && echo \"$id 1\" || echo \"$id 0\"";
            } elseif ($r['check'] === 'file') {
                // missing? check if .so exists for a required .a (e.g. googletest pkg only provides .so on FreeBSD 14)
                // or look for the same file in the standard places (e.g. libexecinfo moved into base)
                $b = Ssh::q(basename($r['name']));
                $checks[] = "if [ -e $n ]; then echo \"$id 1\"; "
                    . "elif echo $n | grep -q '\\.a$' && [ -e \"\$(echo $n | sed 's/\\.a\$/.so/')\" ]; then "
                    . "ln -s \"\$(echo $n | sed 's/\\.a\$/.so/')\" $n 2>/dev/null && echo \"$id 1\" || echo \"$id 0\"; "
                    . "else echo \"$id 0\"; for a in /usr/lib /usr/local/lib /lib /usr/local/lib/mysql; do [ -e \"\$a\"/$b ] && [ \"\$a\"/$b != $n ] && echo \"$id alt \$a/\"$b && break; done; fi";
            } elseif ($r['check'] === 'dir') {
                $checks[] = "[ -d $n ] && echo \"$id 1\" || echo \"$id 0\"";
            } elseif ($r['check'] === 'cmake') {
                $checks[] = "echo \"$id 2\""; // CMake finds it itself; cannot tell beforehand
            } else { // lib:dir1:dir2
                $dirs = array_merge(array_filter(explode(':', substr($r['check'], 4))), ['/usr/lib', '/usr/local/lib', '/lib', '/usr/local/lib/mysql']);
                $tests = [];
                foreach (array_unique($dirs) as $d) {
                    $base = Ssh::q($d . '/lib' . $r['name']);
                    $tests[] = "[ -e $base.a ] || [ -e $base.so ] || ls $base.so.* >/dev/null 2>&1";
                }
                $checks[] = '{ ' . implode(' || ', $tests) . "; } && echo \"$id 1\" || echo \"$id 0\"";
            }
        }
        $found = [];
        $alts = [];
        if ($checks) {
            foreach (preg_split('/\R/', $ssh->run(implode("\n", $checks), 60)['out']) ?: [] as $line) {
                if (preg_match('/^(C\d+) (\d)$/', trim($line), $m)) {
                    $found[$m[1]] = (int) $m[2];
                } elseif (preg_match('#^(C\d+) alt (/\S+)$#', trim($line), $m)) {
                    $alts[$m[1]] = $m[2];
                }
            }
        }
        $mysqlPkg = self::mysqlPkg($info['mysql_installed'], $info['os']);
        $items = [];
        $missingPkgs = [];
        $fixes = [];
        foreach ($req as $r) {
            $state = $found[$r['id']] ?? 0;
            $pkg = $r['pkg'] === '@mysql' ? $mysqlPkg : $r['pkg'];
            $alt = $alts[$r['id']] ?? null;
            $fix = null;
            if ($state === 0 && $alt !== null && $r['type'] === 'file') {
                // the Makefile names an old location; the same file exists elsewhere → rewrite the path
                $files = array_values(array_filter($r['from'], static fn($f) => isset(self::$lastFiles[$f]) && str_contains(self::$lastFiles[$f], $r['name'])));
                if ($files) {
                    $fix = ['id' => substr(md5($r['name'] . '>' . $alt), 0, 10), 'find' => $r['name'], 'replace' => $alt, 'files' => $files,
                        'reason' => basename($r['name']) . " artık {$alt} konumunda; Makefile eski yolu gösteriyor."];
                    $fixes[] = $fix;
                }
            }
            $items[] = ['type' => $r['type'], 'name' => $r['name'], 'ok' => $state === 1, 'unknown' => $state === 2, 'pkg' => $fix ? null : $pkg,
                'fix' => $fix['id'] ?? null, 'alt' => $alt, 'from' => array_slice($r['from'], 0, 4)];
            if ($state === 0 && $pkg !== null && $fix === null) {
                $missingPkgs[$pkg] = true;
            }
        }
        usort($items, static fn($a, $b) => [$a['ok'], $a['type'], $a['name']] <=> [$b['ok'], $b['type'], $b['name']]);
        $missingNoPkg = array_values(array_filter($items, static fn($x) => !$x['ok'] && !$x['unknown'] && $x['pkg'] === null && $x['fix'] === null));

        return [
            'root' => $root,
            'kind' => $kind,
            'components' => $components,
            'system' => $info,
            'make' => $needsGnu ? 'gmake' : 'make',
            'm32' => $m32,
            'requirements' => $items,
            'missing_packages' => array_keys($missingPkgs),
            'missing_unresolved' => $missingNoPkg,
            'fixes' => $fixes,
            'ready' => !$missingPkgs && !$missingNoPkg && !$fixes,
        ];
    }

    /** build files read by the last analyze() (path relative to root → text) */
    private static array $lastFiles = [];

    /**
     * Everything the AI needs about the last job: status, analysis, the end of the log and the
     * build files of the failed step (plus the top-level one).
     */
    public static function aiContext(Ssh $ssh): array
    {
        $status = self::status($ssh, PHP_INT_MAX);
        if (($status['state'] ?? 'none') === 'none') {
            throw new ApiError('Henüz bir derleme / kurulum işi yok.', 409, 'build_none');
        }
        $root = (string) ($status['meta']['root'] ?? '');
        $analysis = null;
        $files = [];
        if ($root !== '') {
            try {
                $analysis = self::analyze($ssh, $root);
                $failed = array_column(array_filter($status['steps'], static fn($s) => $s['state'] === 'failed'), 'name');
                foreach (self::$lastFiles as $rel => $text) {
                    $dir = dirname($rel);
                    if ($rel === 'Makefile' || $rel === 'CMakeLists.txt' || in_array($dir, $failed, true)) {
                        $files[$rel] = $text;
                    }
                }
                $files = array_slice($files, 0, 4, true);
            } catch (ApiError) {
                // source moved / deleted: analyse without it
            }
        }
        $log = $ssh->run('tail -c 12000 ' . Ssh::q(self::workDir($ssh) . '/job.log') . ' 2>/dev/null', 20)['out'];
        return ['status' => $status, 'analysis' => $analysis, 'files' => $files, 'log' => Text::toUtf8($log)['text']];
    }

    /**
     * Applies the Makefile path fixes found by analyze(). The fix list is recomputed on the
     * server side (the browser only names fix ids), every touched file is backed up once as
     * <file>.m2panel.bak, and only whole path tokens are replaced.
     */
    public static function applyFixes(Ssh $ssh, string $root, array $ids, array $actor): array
    {
        $a = self::analyze($ssh, $root);
        $sftp = self::sftp($ssh);
        $done = [];
        foreach ($a['fixes'] as $fix) {
            if ($ids && !in_array($fix['id'], $ids, true)) {
                continue;
            }
            foreach ($fix['files'] as $rel) {
                if (str_contains($rel, '..')) {
                    continue;
                }
                $path = $a['root'] . '/' . $rel;
                $text = $sftp->get($path);
                if (!is_string($text)) {
                    continue;
                }
                $new = preg_replace('#(?<![\w./-])' . preg_quote($fix['find'], '#') . '(?![\w./-])#', $fix['replace'], $text);
                if ($new === null || $new === $text) {
                    continue;
                }
                if (!$sftp->file_exists($path . '.m2panel.bak')) {
                    $sftp->put($path . '.m2panel.bak', $text);
                }
                if ($ssh->putAtomic($path, $new)) {
                    $done[] = ['file' => $rel, 'find' => $fix['find'], 'replace' => $fix['replace']];
                }
            }
        }
        if ($done) {
            Audit::log('build.fix', $actor, $a['root'], ['changes' => $done]);
        }
        return ['applied' => $done];
    }

    /* ================================================================== packages */

    public static function deps(Ssh $ssh, array $packages, array $actor): array
    {
        $pkgs = array_values(array_unique(array_filter($packages, static fn($p) => is_string($p) && preg_match(self::PKG_RE, $p))));
        if (!$pkgs) {
            throw ApiError::validation('packages', 'Kurulacak paket yok.');
        }
        if (count($pkgs) > 40) {
            throw ApiError::validation('packages', 'Tek seferde en fazla 40 paket kurulabilir.');
        }
        $script = Packages::installScript(array_map(static fn($p) => ['name' => $p, 'origin' => Packages::originOf($p)], $pkgs));
        $job = self::runJob($ssh, $script, 'deps', ['packages' => $pkgs, 'steps' => ['paketler']]);
        Audit::log('build.deps', $actor, implode(' ', $pkgs));
        return $job;
    }

    /* ================================================================== build */

    /**
     * Starts a build. $packages are installed first IN THE SAME server-side job, so the chain
     * "install → build" keeps going even if the browser / Cloudflare / the user's internet drops.
     * A step that was cut off last time (stop, reboot, kill) is cleaned first: a half-written .o
     * file looks up to date to make and would break the link otherwise.
     */
    public static function start(Ssh $ssh, string $root, array $components, bool $clean, int $jobs, array $actor, array $packages = []): array
    {
        $root = self::checkRoot($root);
        $a = self::analyze($ssh, $root);
        $prev = self::status($ssh, PHP_INT_MAX);
        $jobs = max(1, min(64, $jobs ?: $a['system']['ncpu']));
        $forceClean = [];
        if (($prev['type'] ?? '') === 'build' && !empty($prev['interrupted']) && ($prev['meta']['root'] ?? '') === $root) {
            $forceClean = array_column(array_filter($prev['steps'], static fn($s) => in_array($s['state'], ['running', 'failed'], true)), 'name');
        }
        [$script, $steps] = self::script($a, $root, $components, $clean, $jobs, $forceClean);
        $pkgs = array_values(array_unique(array_filter($packages, static fn($p) => is_string($p) && preg_match(self::PKG_RE, $p))));
        if ($pkgs) {
            $script = Packages::installScript(array_map(static fn($p) => ['name' => $p, 'origin' => Packages::originOf($p)], $pkgs)) . $script;
            array_unshift($steps, 'paketler');
        }
        $job = self::runJob($ssh, $script, 'build', ['root' => $root, 'steps' => $steps, 'jobs' => $jobs, 'clean' => $clean, 'packages' => $pkgs, 'recovered' => $forceClean]);
        Audit::log('build.start', $actor, $root, ['steps' => $steps, 'jobs' => $jobs, 'clean' => $clean, 'packages' => $pkgs, 'recovered' => $forceClean]);
        return $job + ['recovered' => $forceClean];
    }

    /** The shell script for a build (separate so it can be checked without running it). */
    public static function script(array $a, string $root, array $components, bool $clean, int $jobs, array $forceClean = []): array
    {
        $q = Ssh::q($root);

        if ($a['kind'] === 'cmake') {
            $script = "echo \"@@STEP cmake\"\ncd $q || exit 1\n"
                . "cmake -S . -B build -DCMAKE_BUILD_TYPE=Release || { echo \"@@FAIL cmake \$?\"; exit 1; }\necho \"@@OK cmake\"\n"
                . "echo \"@@STEP derleme\"\nnice -n 15 cmake --build build -j $jobs || { echo \"@@FAIL derleme \$?\"; exit 1; }\necho \"@@OK derleme\"\n";
            $steps = ['cmake', 'derleme'];
        } else {
            $all = $a['components'];
            $selected = $components ? array_values(array_filter($all, static fn($c) => in_array($c, $components, true))) : $all;
            if (!$selected) {
                throw ApiError::validation('components', 'Derlenecek bileşen seçin.');
            }
            $make = $a['make'] === 'gmake' ? 'gmake' : 'make';
            $script = "MAKE_BIN=$make\ncommand -v \$MAKE_BIN >/dev/null 2>&1 || MAKE_BIN=make\n";
            foreach ($selected as $c) {
                if (!preg_match(self::COMP_RE, $c) || str_contains($c, '..')) {
                    continue;
                }
                $dir = Ssh::q($root . '/' . $c);
                $script .= <<<SH
echo "@@STEP $c"
cd $dir || { echo "@@FAIL $c 1"; exit 1; }
mf=Makefile; [ -f Makefile ] || mf=makefile
if grep -q -E '^dep[[:space:]]*:' \$mf 2>/dev/null; then
  grep -q 'Depend' \$mf && [ ! -f Depend ] && touch Depend
  \$MAKE_BIN dep >/dev/null 2>&1 || echo "(dep adımı uyarı verdi, devam)"
fi

SH;
                if ($clean || in_array($c, $forceClean, true)) {
                    $script .= "\$MAKE_BIN clean >/dev/null 2>&1 || true\n";
                }
                // objdir rules in old Makefiles are not -j safe on the first run: create common ones
                $script .= "for o in .obj obj OBJDIR; do grep -q \"^OBJDIR[[:space:]]*=[[:space:]]*\$o\" \$mf 2>/dev/null && mkdir -p \$o; done\n"
                    . "nice -n 15 \$MAKE_BIN -j $jobs || { c=\$?; echo \"@@FAIL $c \$c\"; exit \$c; }\necho \"@@OK $c\"\n";
            }
            $steps = $selected;
        }
        return [$script, $steps];
    }

    public static function stop(Ssh $ssh, array $actor): void
    {
        $w = self::workDir($ssh);
        $ssh->run('p=$(cat ' . Ssh::q($w . '/pid') . ' 2>/dev/null); [ -n "$p" ] || exit 0; '
            . 'g=$(ps -o pgid= -p "$p" 2>/dev/null | tr -d " "); [ -n "$g" ] && kill -TERM -"$g" 2>/dev/null; kill -TERM "$p" 2>/dev/null; '
            . 'sleep 1; [ -n "$g" ] && kill -KILL -"$g" 2>/dev/null; echo stopped > ' . Ssh::q($w . '/state') . '; true', 20);
        Audit::log('build.stop', $actor);
    }

    public static function clear(Ssh $ssh, array $actor): void
    {
        $w = self::workDir($ssh);
        $ssh->run('rm -rf ' . Ssh::q($w) . ' 2>/dev/null; true', 15);
        Audit::log('build.clear', $actor);
    }

    /**
     * A ports download hanging on a dead mirror: end that one fetch so the port moves on to its next
     * mirror. Only fetch processes of the job's own process group are touched.
     */
    public static function skipFetch(Ssh $ssh, array $actor): int
    {
        $w = self::workDir($ssh);
        $out = $ssh->run('p=$(cat ' . Ssh::q($w . '/pid') . ' 2>/dev/null); [ -n "$p" ] || exit 0; '
            . 'g=$(ps -o pgid= -p "$p" 2>/dev/null | tr -d " "); [ -n "$g" ] || exit 0; '
            . 'for f in $(ps -axo pid=,pgid=,comm= | awk -v g="$g" \'$2==g && $3=="fetch" {print $1}\'); do kill -TERM "$f" 2>/dev/null && echo "$f"; done', 20)['out'];
        $n = count(array_filter(preg_split('/\R/', trim($out)) ?: []));
        Audit::log('build.skip_fetch', $actor, (string) $n);
        return $n;
    }

    /** Progress of the current / last job. $offset = bytes of the log the browser already has. */
    public static function status(Ssh $ssh, int $offset = 0): array
    {
        $script = <<<'SH'
cd "$W" 2>/dev/null || { echo '@@@NONE'; exit 0; }
echo '@@@STATE'; cat state 2>/dev/null
echo '@@@META'; cat meta.json 2>/dev/null; echo
echo '@@@ALIVE'; p=$(cat pid 2>/dev/null); if [ -n "$p" ] && kill -0 "$p" 2>/dev/null; then echo 1; else echo 0; fi
echo '@@@SIZE'; wc -c < job.log 2>/dev/null | tr -d ' '
echo '@@@STEPS'; grep -E '^@@(STEP|OK|FAIL|DONE)' job.log 2>/dev/null | tail -n 200
echo '@@@ERRORS'; grep -n -E '(error:|Error [0-9]+|undefined reference|No such file or directory|not found|cannot find|Stop\.|fatal|ld: |Need an operator|Missing dependency|Permission denied|No space left|Killed|No package|pkg: )' job.log 2>/dev/null | grep -v -E '^[0-9]+:@@' | head -n 80
echo '@@@WARNCOUNT'; grep -c 'warning:' job.log 2>/dev/null
echo '@@@MYSQL'; pkg query '%n' 2>/dev/null | grep -E '^(mysql|mariadb|percona)[0-9]+-(client|server)$' | head -n 1; freebsd-version 2>/dev/null
echo '@@@PORTS'
if [ "$(cat state 2>/dev/null)" = running ] && grep -q '^===> ' job.log 2>/dev/null; then
  # ports builds: what is already done, the last ports header, the process tree (-> make chain, current step)
  grep -E '^===>  Installing for ' job.log | sed 's#^===>  Installing for #done #'
  grep -E '^===>  ' job.log | tail -n 1 | sed 's#^#last #'
  # what the job is doing this very second: its process tree, the latest download attempts, log silence
  echo "jobpid $(cat pid 2>/dev/null)"
  echo "idle $(( $(date +%s) - $(stat -f %m job.log 2>/dev/null || date +%s) ))"
  ps -axww -o pid= -o ppid= -o etime= -o args= 2>/dev/null | sed 's#^ *#proc #'
  tail -n 120 job.log | grep -E "^(=> |fetch: )" | sed 's#^#fetch #'
fi
echo '@@@PROGRESS'
if [ "$(cat state 2>/dev/null)" = running ]; then
  # ports: "<pkg>: derlenecek port sayısı N" before each package, one "Installing for" per finished port
  awk '/^== [^ ]+: derlenecek port sayısı [0-9]+/ {t = $6; n = 0; k++; name = $2} /^===>  Installing for / {n++} END {if (t) print "ports", t, n, k, name}' job.log 2>/dev/null
  # pkg: "[3/10] Installing …"
  grep -E '^\[[0-9]+/[0-9]+\] ' job.log 2>/dev/null | tail -n 1 | sed -E 's#^\[([0-9]+)/([0-9]+)\] .*#pkg \1 \2#'
fi
echo '@@@ARTIFACTS'
r=$(cat root 2>/dev/null)
if [ -f started ] && [ -n "$r" ] && [ -d "$r" ]; then
  find "$r" -maxdepth 4 -type f -newer started \( -name 'game*' -o -name 'db*' \) ! -name '*.o' ! -name '*.a' ! -name '*.c*' ! -name '*.h*' ! -name '*.d' ! -name '*.txt' -perm -100 2>/dev/null | head -n 10 | while IFS= read -r f; do
    echo "$f|$(stat -f '%z|%m' "$f")|$(file -b "$f" | cut -c1-90)"
  done
fi
echo '@@@LOG'
sz=$(wc -c < job.log 2>/dev/null | tr -d ' '); sz=${sz:-0}
# first look at a long log: start at its last 200 KB
if [ "$OFF" -le 1 ] && [ "$sz" -gt 200000 ]; then OFF=$((sz - 200000 + 1)); fi
echo "$OFF"
tail -c +"$OFF" job.log 2>/dev/null | head -c 200000
SH;
        $out = $ssh->run('W=' . Ssh::q(self::workDir($ssh)) . '; OFF=' . (max(0, $offset) + 1) . "\n" . $script, 30)['out'];
        if (str_starts_with(trim($out), '@@@NONE')) {
            return ['state' => 'none'];
        }
        [$head, $log] = array_pad(explode("@@@LOG\n", $out, 2), 2, '');
        [$from, $log] = array_pad(explode("\n", $log, 2), 2, ''); // first line: where this chunk starts (1-based)
        $from = max(1, (int) $from);
        $section = static function (string $name) use ($head): string {
            return preg_match('/^@@@' . $name . '\R(.*?)(?=^@@@[A-Z]+\R|\z)/ms', $head, $m) ? $m[1] : '';
        };
        $state = trim($section('STATE'));
        $alive = trim($section('ALIVE')) === '1';
        $meta = json_decode(trim($section('META')), true) ?: [];
        $interrupted = $state === 'stopped';
        if ($state === 'running' && !$alive && time() - (int) ($meta['started_at'] ?? 0) > 8) {
            $state = 'failed'; // the job died without writing its result (reboot, kill -9, power loss)
            $interrupted = true;
        }
        $steps = [];
        foreach (preg_split('/\R/', $section('STEPS')) ?: [] as $l) {
            if (preg_match('/^@@STEP (.+)$/', $l, $m)) {
                $steps[trim($m[1])] = 'running';
            } elseif (preg_match('/^@@OK (.+)$/', $l, $m)) {
                $steps[trim($m[1])] = 'ok';
            } elseif (preg_match('/^@@FAIL (\S+)/', $l, $m)) {
                $steps[$m[1]] = 'failed';
            }
        }
        $list = [];
        foreach ($meta['steps'] ?? array_keys($steps) as $s) {
            $st = $steps[$s] ?? ($state === 'running' ? 'waiting' : 'skipped');
            if ($st === 'running' && $state !== 'running') {
                $st = 'failed'; // stopped / killed in the middle of this step
            }
            $list[] = ['name' => $s, 'state' => $st];
        }
        $errors = array_values(array_filter(array_map(static fn($e) => trim(Text::toUtf8($e)['text']), preg_split('/\R/', $section('ERRORS')) ?: [])));
        $artifacts = [];
        foreach (preg_split('/\R/', $section('ARTIFACTS')) ?: [] as $l) {
            $p = explode('|', trim($l));
            if (count($p) >= 4 && str_contains($p[3], 'ELF')) {
                $artifacts[] = ['path' => $p[0], 'size' => (int) $p[1], 'mtime' => (int) $p[2], 'type' => $p[3], 'kind' => str_starts_with(basename($p[0]), 'db') ? 'db' : 'game'];
            }
        }
        $ports = null;
        if ($state === 'running' && trim($section('PORTS')) !== '') {
            $ports = ['chain' => [], 'done' => [], 'port' => null, 'phase' => null, 'idle' => null, 'activity' => null];
            $procs = $fetch = [];
            $jobPid = 0;
            foreach (preg_split('/\R/', trim($section('PORTS'))) ?: [] as $l) {
                [$k, $v] = array_pad(explode(' ', $l, 2), 2, '');
                if ($k === 'proc' && preg_match('/^(\d+)\s+(\d+)\s+(\S+)\s+(.*)$/', $v, $m)) {
                    $procs[(int) $m[1]] = ['ppid' => (int) $m[2], 'secs' => self::etime($m[3]), 'args' => $m[4]];
                } elseif ($k === 'fetch') {
                    $fetch[] = $v;
                } elseif ($k === 'jobpid') {
                    $jobPid = (int) $v;
                } elseif ($k === 'idle') {
                    $ports['idle'] = max(0, (int) $v);
                } elseif ($k === 'done' && $v !== '') {
                    $ports['done'][] = trim($v);
                } elseif ($k === 'last' && preg_match('/^===>\s+(Fetching|Extracting|Patching|Applying|Configuring|Building|Staging|Installing|Generating|Cleaning)\b.*?\b(?:for|by|to) ([\w.+,-]+-[0-9][\w.,_+-]*)/', $v, $m)) {
                    $ports['phase'] = $m[1];
                    $ports['port'] = $m[2];
                } elseif ($k === 'last' && preg_match('/^===>\s+([\w.+,-]+-[0-9][\w.,_+-]*) depends on/', $v, $m)) {
                    $ports['phase'] = 'Depends';
                    $ports['port'] = $m[1];
                }
            }
            // outer port first, then each dependency down to the one being built now (process-tree order; pids wrap around)
            $path = self::treePath($procs, $jobPid);
            foreach ($path as $pid) {
                if (preg_match('#^make -C /usr/ports/(\S+)#', $procs[$pid]['args'], $m)) {
                    $ports['chain'][] = $m[1];
                }
            }
            $ports['activity'] = $path ? self::activity($procs[end($path)], $fetch) : null;
        }
        $progress = null;
        if ($state === 'running') {
            foreach (preg_split('/\R/', trim($section('PROGRESS'))) ?: [] as $l) {
                $f = explode(' ', trim($l));
                if ($f[0] === 'ports' && count($f) >= 4 && (int) $f[1] > 0) {
                    // the job is still running, so never show 100 % before it says done
                    $progress = ['unit' => 'port', 'done' => min((int) $f[2], (int) $f[1]), 'total' => (int) $f[1],
                        'package' => rtrim($f[4] ?? '', ':'), 'index' => (int) $f[3], 'count' => count($meta['packages'] ?? []) ?: 1];
                } elseif ($f[0] === 'pkg' && count($f) === 3 && (int) $f[2] > 0 && !$progress) {
                    $progress = ['unit' => 'paket', 'done' => max(0, (int) $f[1] - 1), 'total' => (int) $f[2], 'package' => null, 'index' => 1, 'count' => 1];
                }
            }
            if ($progress) {
                // several packages in one job: each one is an equal share of the bar
                $count = max($progress['count'], $progress['index']);
                $progress['percent'] = min(99, (int) floor((($progress['index'] - 1) + $progress['done'] / $progress['total']) * 100 / $count));
            }
        }
        return [
            'state' => $state ?: 'none',
            'ports' => $ports,
            'progress' => $progress,
            'type' => $meta['type'] ?? 'build',
            'meta' => $meta,
            'steps' => $list,
            'errors' => $errors,
            'warnings' => (int) trim($section('WARNCOUNT')),
            'diagnosis' => self::diagnose($errors, (static function (string $s): string {
                $l = preg_split('/\R/', trim($s)) ?: [];
                return self::mysqlPkg(array_slice($l, 0, -1), (string) end($l));
            })($section('MYSQL'))),
            'artifacts' => $artifacts,
            'log' => Text::toUtf8($log)['text'],
            'offset' => $from - 1 + strlen($log),   // bytes the browser has after this chunk
            'size' => (int) trim($section('SIZE')),
            'skipped' => $from > 1 && $offset === 0,
            'started_at' => $meta['started_at'] ?? null,
            'interrupted' => $interrupted,
            'alive' => $alive,
        ];
    }

    /** ps etime ([[dd-]hh:]mm:ss) → seconds */
    private static function etime(string $t): int
    {
        $days = 0;
        if (str_contains($t, '-')) {
            [$d, $t] = explode('-', $t, 2);
            $days = (int) $d;
        }
        $secs = 0;
        foreach (explode(':', $t) as $part) {
            $secs = $secs * 60 + (int) $part;
        }
        return $days * 86400 + $secs;
    }

    /**
     * The deepest process under the job tells what is happening right now: a download (which
     * mirror, how long it has been waiting, how the previous ones failed), a compiler run or a
     * configure script.
     */
    /** Pids from the job down to its deepest running descendant. */
    private static function treePath(array $procs, int $jobPid): array
    {
        if (!$jobPid || !isset($procs[$jobPid])) {
            return [];
        }
        $children = [];
        foreach ($procs as $pid => $p) {
            $children[$p['ppid']][] = $pid;
        }
        $best = [$jobPid];
        $walk = static function (array $path) use (&$walk, &$best, $children): void {
            if (count($path) >= count($best)) {
                $best = $path;
            }
            foreach ($children[end($path)] ?? [] as $c) {
                $walk([...$path, $c]);
            }
        };
        $walk([$jobPid]);
        return $best;
    }

    private static function activity(array $p, array $fetchLog): array
    {
        $args = $p['args'];
        if (preg_match('#(?:^|/)fetch\s.*?((?:https?|ftp)://([^/\s]+)\S*/([^/\s]+))\s*$#', $args, $m)) {
            // attempts for this file since ports reported it missing
            $start = 0;
            foreach ($fetchLog as $i => $l) {
                if (str_contains($l, "doesn't seem to exist") || str_contains($l, 'Fetching all distfiles')) {
                    $start = $i + 1;
                }
            }
            $tries = 0;
            $failed = [];
            foreach (array_slice($fetchLog, $start) as $l) {
                if (str_starts_with($l, '=> Attempting to fetch')) {
                    $tries++;
                } elseif (preg_match('#^fetch: (?:https?|ftp)://([^/\s]+)\S*: (.+)$#', $l, $f)) {
                    $failed[] = ['host' => $f[1], 'reason' => trim($f[2])];
                }
            }
            return ['kind' => 'fetch', 'file' => $m[3], 'host' => $m[2], 'try' => max(1, $tries), 'secs' => $p['secs'], 'failed' => array_slice($failed, -3), 'failed_total' => max(0, $tries - 1),
                'distcache' => str_contains(implode("\n", $fetchLog), 'distcache.FreeBSD.org')];
        }
        if (preg_match('#(?:^|/)(cc|c\+\+|clang\+*|g\+\+|gcc\d*|ld(?:\.lld)?)\s.*?([\w.+-]+\.(?:c|cc|cpp|cxx|C))\b#', $args, $m) && !str_starts_with($m[2], 'conftest')) {
            return ['kind' => 'compile', 'tool' => $m[1], 'file' => $m[2], 'secs' => $p['secs']];
        }
        if (preg_match('#\./configure|/configure\b|conftest#', $args)) {
            return ['kind' => 'configure', 'secs' => $p['secs']];
        }
        $cmd = preg_replace('#^\S*/#', '', $args);
        return ['kind' => 'other', 'cmd' => mb_substr((string) $cmd, 0, 80), 'secs' => $p['secs']];
    }

    /**
     * Where a built game / db binary has to go — found on the server, not guessed:
     * every service of that kind in the directory layout, its binary (profile name, or the
     * game* / db* executable actually sitting in the folder), symlinks resolved to the real file
     * (/usr/game/cores/ch1/game → /usr/game/share/game), and the current size / md5 of it.
     *
     * @return array{targets: array<int, array{real: string, services: string[], links: string[], size: ?int, mtime: ?int, md5: ?string, exists: bool}>, missing: string[]}
     */
    public static function targets(Ssh $ssh, string $kind, ?string $artifact = null): array
    {
        $p = Servers::profile($ssh->server);
        $lines = [];
        foreach (Profile::cores($p) as $c) {
            if (($kind === 'db') === ($c['kind'] === 'db')) {
                $lines[] = 'probe ' . Ssh::q($c['name']) . ' ' . Ssh::q($c['path']) . ' ' . Ssh::q($c['bin']);
            }
        }
        if (!$lines) {
            throw ApiError::validation('kind', 'Dizin yapısında bu türde servis yok. Ayarlar → Dizin yapısı’nı kontrol edin (Otomatik algıla).');
        }
        $pattern = Ssh::q($kind === 'db' ? 'db*' : 'game*');
        $script = <<<SH
sum() { md5 -q "\$1" 2>/dev/null || md5sum "\$1" 2>/dev/null | cut -d' ' -f1; }
probe() {
  name=\$1; dir=\$2; bin=\$3
  [ -d "\$dir" ] || { echo "M|\$name|\$dir"; return; }
  f="\$dir/\$bin"
  if [ ! -e "\$f" ]; then
    f=\$(find "\$dir" -maxdepth 1 \( -type f -o -type l \) -name $pattern ! -name '*.core' ! -name '*.txt' ! -name '*.log' ! -name '*.bak*' ! -name '*.o' 2>/dev/null | head -n 1)
  fi
  [ -n "\$f" ] || { echo "M|\$name|\$dir"; return; }
  r=\$(realpath "\$f" 2>/dev/null) || r="\$f"
  if [ -f "\$r" ]; then
    echo "T|\$name|\$f|\$r|\$(stat -f '%z|%m' "\$r" 2>/dev/null)|\$(sum "\$r")"
  else
    echo "T|\$name|\$f|\$r|||"
  fi
}

SH;
        if ($artifact !== null && preg_match(self::PATH_RE, $artifact) && !str_contains($artifact, '..')) {
            $lines[] = 'echo "A|$(sum ' . Ssh::q($artifact) . ')"';
        }
        $out = $ssh->run($script . implode("\n", $lines), 60)['out'];
        $artifactMd5 = preg_match('/^A\|([0-9a-f]{32})$/m', $out, $am) ? $am[1] : null;
        $targets = [];
        $missing = [];
        foreach (preg_split('/\R/', $out) ?: [] as $l) {
            $x = explode('|', trim($l));
            if ($x[0] === 'M' && isset($x[1])) {
                $missing[] = $x[1];
            } elseif ($x[0] === 'T' && count($x) >= 7) {
                $real = $x[3];
                $targets[$real] ??= ['real' => $real, 'services' => [], 'links' => [], 'size' => $x[4] !== '' ? (int) $x[4] : null,
                    'mtime' => $x[5] !== '' ? (int) $x[5] : null, 'md5' => $x[6] !== '' ? $x[6] : null, 'exists' => $x[4] !== ''];
                $targets[$real]['services'][] = $x[1];
                if ($x[2] !== $real) {
                    $targets[$real]['links'][] = $x[2];
                }
            }
        }
        return ['targets' => array_values($targets), 'missing' => $missing, 'artifact_md5' => $artifactMd5];
    }

    /**
     * Installs a built binary over every real file the services of that kind run. The old file is
     * kept as <name>.bak-<date>, the new one gets mode 777 (Metin2 default, or 755 if deploy_safe_perms is active),
     * the swap is atomic (running processes keep the old copy until restart) and the result is
     * verified with md5.
     */
    public static function deploy(Ssh $ssh, string $artifact, string $kind, array $actor): array
    {
        if (!preg_match(self::PATH_RE, $artifact) || str_contains($artifact, '..')) {
            throw ApiError::validation('artifact', 'Geçersiz dosya yolu.');
        }
        // only from a finished, successful build: a binary from a cut-off link step can be half written
        $st = self::status($ssh, PHP_INT_MAX);
        if (($st['state'] ?? '') === 'running') {
            throw new ApiError('Şu anda bir iş çalışıyor; bitmesini bekleyin.', 409, 'build_busy');
        }
        if (($st['type'] ?? '') === 'build' && ($st['state'] ?? '') !== 'done' && in_array($artifact, array_column($st['artifacts'] ?? [], 'path'), true)) {
            throw new ApiError('Bu dosya başarısız / yarıda kalmış bir derlemeden. Önce derlemeyi başarıyla tamamlayın.', 409, 'build_not_done');
        }
        $found = self::targets($ssh, $kind);
        if (!$found['targets']) {
            throw new ApiError('Hedef bulunamadı: ' . $kind . ' servislerinin klasöründe çalıştırılabilir dosya yok (' . implode(', ', $found['missing']) . ').', 409, 'deploy_no_target');
        }
        $safePerms = (bool) (Settings::get('deploy_safe_perms') ?? false);
        $script = self::generateDeployScript($artifact, $found['targets'], $safePerms);
        $out = $ssh->run($script, 180)['out'];
        $installed = [];
        if (preg_match_all('/^@@DONE (.+)$/m', $out, $m)) {
            foreach ($m[1] as $line) {
                [$real, $old, $now, $bak] = array_pad(explode('|', $line), 4, '');
                $t = current(array_filter($found['targets'], static fn($x) => $x['real'] === $real)) ?: ['services' => []];
                $installed[] = ['path' => $real, 'services' => $t['services'], 'backup' => $old !== '' ? $bak : null, 'identical' => $old !== '' && $old === $now, 'md5' => $now];
            }
        }
        $errs = preg_match_all('/^@@ERR (.+)$/m', $out, $e) ? $e[1] : [];
        if (!$installed) {
            throw new ApiError('Kurulum yapılamadı: ' . ($errs ? implode('; ', $errs) : 'bilinmeyen hata'), 502, 'deploy_failed');
        }
        Audit::log('build.deploy', $actor, $artifact, ['kind' => $kind, 'targets' => array_column($installed, 'path'), 'identical' => array_column($installed, 'identical')]);
        return ['installed' => $installed, 'errors' => $errs, 'missing' => $found['missing'], 'identical' => !in_array(false, array_column($installed, 'identical'), true)];
    }

    /**
     * Kurulumda bırakılan yedekleri (<hedef>.bak-<tarih>) listeler.
     *
     * deploy() her kurulumda eski ikiliyi yedekliyor ama geri dönüş yolu yoktu; yeni core
     * çöktüğünde elle SSH'a girip dosya taşımak gerekiyordu. Buradan listelenir, rollback()
     * ile tek adımda geri yüklenir.
     *
     * @return array{backups: array<int,array<string,mixed>>, targets: array<int,array<string,mixed>>}
     */
    public static function deployBackups(Ssh $ssh, string $kind): array
    {
        $found = self::targets($ssh, $kind);
        if (!$found['targets']) {
            return ['backups' => [], 'targets' => []];
        }

        $lines = [];
        foreach ($found['targets'] as $t) {
            $lines[] = 'scan ' . Ssh::q($t['real']);
        }

        $script = <<<SH
sum() { md5 -q "\$1" 2>/dev/null || md5sum "\$1" 2>/dev/null | cut -d' ' -f1; }
scan() {
  real=\$1
  for f in "\$real".bak-*; do
    [ -f "\$f" ] || continue
    echo "B|\$real|\$f|\$(stat -f '%z|%m' "\$f" 2>/dev/null || stat -c '%s|%Y' "\$f" 2>/dev/null)|\$(sum "\$f")"
  done
}

SH;
        $out = $ssh->run($script . implode("\n", $lines), 60)['out'];

        $backups = [];
        foreach (preg_split('/\R/', $out) ?: [] as $l) {
            $x = explode('|', trim($l));
            if (($x[0] ?? '') !== 'B' || count($x) < 6) {
                continue;
            }
            $current = current(array_filter($found['targets'], static fn($t) => $t['real'] === $x[1])) ?: [];
            $backups[] = [
                'target' => $x[1],
                'path' => $x[2],
                'size' => (int) $x[3],
                'mtime' => (int) $x[4],
                'md5' => $x[5],
                'services' => $current['services'] ?? [],
                // Şu an kurulu olanla aynı mı: aynıysa geri almanın bir etkisi olmaz.
                'is_current' => isset($current['md5']) && $current['md5'] === $x[5],
            ];
        }

        usort($backups, static fn($a, $b) => $b['mtime'] <=> $a['mtime']);

        return ['backups' => $backups, 'targets' => $found['targets']];
    }

    /**
     * Bir yedek yolunu doğrular ve ait olduğu hedef dosyayı döner.
     *
     * GÜVENLİK: yol yalnızca "<hedef>.bak-<tarih>" biçiminde olabilir. Böylece geri alma ucu,
     * sunucudaki herhangi bir dosyayı çalıştırılabilir hedeflerin üstüne kopyalamak için
     * kullanılamaz. Hedefin gerçekten bu türdeki servislere ait olduğu rollback() içinde
     * ayrıca denetlenir.
     */
    public static function backupTargetFor(string $backupPath): string
    {
        if (!preg_match(self::PATH_RE, $backupPath) || str_contains($backupPath, '..')) {
            throw ApiError::validation('backup', 'Geçersiz dosya yolu.');
        }
        if (!preg_match('/^(.+)\.bak-(\d{8}-\d{6})$/', $backupPath, $m)) {
            throw ApiError::validation('backup', 'Yalnızca kurulum yedekleri (.bak-<tarih>) geri yüklenebilir.');
        }

        return $m[1];
    }

    /**
     * Bir kurulumu geri alır: seçilen .bak-<tarih> dosyası yeniden kurulur.
     *
     * Geri almanın kendisi de yedeklenir (geri alma da geri alınabilir), takas atomiktir ve
     * sonuç md5 ile doğrulanır. Dönüşte hangi servislerin yeniden başlatılması gerektiği
     * bildirilir: çalışan süreçler yeniden başlatılana kadar eski kopyayı kullanmaya devam eder.
     */
    public static function rollback(Ssh $ssh, string $backupPath, string $kind, array $actor): array
    {
        $target = self::backupTargetFor($backupPath);

        $st = self::status($ssh, PHP_INT_MAX);
        if (($st['state'] ?? '') === 'running') {
            throw new ApiError('Şu anda bir iş çalışıyor; bitmesini bekleyin.', 409, 'build_busy');
        }

        $found = self::targets($ssh, $kind);
        $known = current(array_filter($found['targets'], static fn($t) => $t['real'] === $target));
        if (!$known) {
            throw new ApiError('Bu yedek, bu türdeki servislerin çalıştırdığı bir dosyaya ait değil.', 409, 'rollback_unknown_target');
        }

        $safePerms = (bool) (Settings::get('deploy_safe_perms') ?? false);
        $perm = $safePerms ? '755' : '777';
        $b = Ssh::q($backupPath);
        $r = Ssh::q($target);

        $script = "sum() { md5 -q \"\$1\" 2>/dev/null || md5sum \"\$1\" 2>/dev/null | cut -d' ' -f1; }\n"
            . "b=$b; real=$r\n"
            . "[ -f \"\$b\" ] || { echo '@@ERR Yedek dosyası bulunamadı'; exit 1; }\n"
            . "file -b \"\$b\" | grep -q ELF || { echo '@@ERR Yedek dosyası çalıştırılabilir bir program değil'; exit 1; }\n"
            . "want=\$(sum \"\$b\"); stamp=\$(date +%Y%m%d-%H%M%S)\n"
            // Geri alma öncesi şu anki dosya da yedeklenir: yanlış yöne dönülürse geri dönülebilir.
            . "if [ -f \"\$real\" ]; then cp -p \"\$real\" \"\$real.bak-\$stamp\" || { echo '@@ERR mevcut dosya yedeklenemedi'; exit 1; }; fi\n"
            . "if cp \"\$b\" \"\$real.new\" && chmod $perm \"\$real.new\" && mv -f \"\$real.new\" \"\$real\"; then\n"
            . "  now=\$(sum \"\$real\")\n"
            . "  if [ \"\$now\" = \"\$want\" ]; then echo \"@@DONE \$real|\$now|\$real.bak-\$stamp\"; else echo '@@ERR doğrulama başarısız (md5 farklı)'; fi\n"
            . "else rm -f \"\$real.new\"; echo '@@ERR kopyalanamadı'; fi\n";

        $out = $ssh->run($script, 120)['out'];

        if (!preg_match('/^@@DONE (.+)$/m', $out, $d)) {
            $err = preg_match('/^@@ERR (.+)$/m', $out, $e) ? $e[1] : 'bilinmeyen hata';
            throw new ApiError('Geri alma yapılamadı: ' . $err, 502, 'rollback_failed');
        }

        [$real, $md5, $newBackup] = array_pad(explode('|', $d[1]), 3, '');

        Audit::log('build.rollback', $actor, $backupPath, [
            'kind' => $kind,
            'target' => $real,
            'md5' => $md5,
            'previous_kept_as' => $newBackup,
            'services' => $known['services'] ?? [],
        ]);

        return [
            'restored' => [
                'target' => $real,
                'from' => $backupPath,
                'md5' => $md5,
                'previous_kept_as' => $newBackup,
                'services' => $known['services'] ?? [],
            ],
            'message' => 'Önceki ikili geri yüklendi. Değişikliğin etkili olması için ilgili servisleri '
                . 'yeniden başlatmanız gerekiyor: ' . implode(', ', $known['services'] ?? []),
        ];
    }

    /**
     * Generates deployment shell script.
     * Metin2 game servers require chmod 777 by default for channel binaries and symlinks.
     * When deploy_safe_perms is enabled, chmod 755 is used instead.
     *
     * @param array<int, array{real: string, links: string[], services?: string[]}> $targets
     */
    public static function generateDeployScript(string $artifact, array $targets, bool $safePerms = false): string
    {
        $perm = $safePerms ? '755' : '777';
        $a = Ssh::q($artifact);
        $script = "sum() { md5 -q \"\$1\" 2>/dev/null || md5sum \"\$1\" 2>/dev/null | cut -d' ' -f1; }\n"
            . "[ -f $a ] || { echo '@@ERR Derlenen dosya bulunamadı'; exit 1; }\n"
            . "file -b $a | grep -q ELF || { echo '@@ERR Seçilen dosya çalıştırılabilir bir program değil'; exit 1; }\n"
            . "new=\$(sum $a); echo \"@@NEW \$new\"\n"
            . "stamp=\$(date +%Y%m%d-%H%M%S)\n";
        foreach ($targets as $t) {
            $r = Ssh::q($t['real']);
            $script .= "real=$r\n"
                . "if [ -d \"\$(dirname \"\$real\")\" ]; then\n"
                . "  old=''; skip=''; if [ -f \"\$real\" ]; then old=\$(sum \"\$real\"); cp -p \"\$real\" \"\$real.bak-\$stamp\" || { echo \"@@ERR yedek alınamadı: \$real\"; skip=1; }; fi\n"
                . "  if [ -n \"\$skip\" ]; then :\n"
                . "  elif cp $a \"\$real.new\" && chmod $perm \"\$real.new\" && mv -f \"\$real.new\" \"\$real\"; then\n"
                . "    now=\$(sum \"\$real\"); [ \"\$now\" = \"\$new\" ] && echo \"@@DONE \$real|\$old|\$now|\$real.bak-\$stamp\" || echo \"@@ERR doğrulama başarısız (md5 farklı): \$real\"\n"
                . "  else echo \"@@ERR kopyalanamadı: \$real\"; fi\n"
                . "else echo \"@@ERR klasör yok: \$real\"; fi\n";
        }
        // the services' own links / files: make sure they are executable too
        $links = [];
        foreach ($targets as $t) {
            foreach ($t['links'] ?? [] as $l) {
                $links[] = Ssh::q($l);
            }
        }
        if ($links) {
            $script .= "chmod $perm " . implode(' ', $links) . " 2>/dev/null; true\n";
        }
        return $script;
    }

    /* ================================================================== diagnosis */

    /**
     * Rule-based reading of compiler / linker / pkg errors. Gives a Turkish explanation and,
     * where possible, the package that fixes it — no AI needed for the common cases.
     * @return array<int, array{title: string, detail: string, packages: string[]}>
     */
    public static function diagnose(array $errors, string $mysqlPkg = 'mysql80-client'): array
    {
        $out = [];
        $seen = [];
        $push = static function (string $key, string $title, string $detail, array $pkgs = []) use (&$out, &$seen) {
            if (isset($seen[$key])) {
                return;
            }
            $seen[$key] = true;
            $out[] = ['title' => $title, 'detail' => $detail, 'packages' => array_values(array_filter($pkgs))];
        };
        foreach ($errors as $line) {
            $l = (string) preg_replace('/^\d+:/', '', $line);
            if (preg_match('/(?:^|[\s:\/])([A-Za-z][A-Za-z0-9+._-]*): (?:not found|Command not found|No such file or directory)\s*$/', $l, $m)
                && (self::compilerPkg(basename($m[1])) !== null || isset(self::map('tool_pkgs')[basename($m[1])]))) {
                $tool = basename($m[1]);
                $pkg = self::compilerPkg($tool) ?? self::map('tool_pkgs')[$tool] ?? null;
                $push("tool:$tool", "“{$tool}” programı sunucuda yok", $pkg ? "Makefile bu programı kullanıyor. “{$pkg}” paketi kurulunca düzelir." : 'Makefile bu programı kullanıyor; kurulu değil.', [$pkg]);
            } elseif (preg_match('/cannot find -l([A-Za-z0-9_+.-]+)|unable to find library -l([A-Za-z0-9_+.-]+)/', $l, $m)) {
                $lib = $m[1] ?: $m[2];
                $pkg = self::libPkg($lib);
                $push("lib:$lib", "lib{$lib} kütüphanesi bulunamadı", $pkg ? "Bağlama (link) aşaması lib{$lib} arıyor. “{$pkg}” paketi kurun." : "Bağlama aşaması lib{$lib} arıyor. Kaynaktaki Extern/lib klasöründe olmalı ya da kurulmalı.", [$pkg === '@mysql' ? $mysqlPkg : $pkg]);
            } elseif (preg_match('#(/usr/local/lib/[^\s:]+\.(?:a|so[.\d]*))[^\n]*(No such file|not found)#', $l, $m)) {
                $lib = (string) preg_replace('/^lib|\.(a|so)(\.\d+)*$/', '', basename($m[1]));
                $pkg = str_contains($m[1], '/mysql/') ? $mysqlPkg : self::libPkg($lib);
                $pkg = $pkg === '@mysql' ? $mysqlPkg : $pkg;
                $push('file:' . $m[1], basename($m[1]) . ' dosyası yok', "Makefile bu dosyayı doğrudan istiyor: {$m[1]}" . ($pkg ? " — “{$pkg}” paketiyle gelir." : ''), [$pkg]);
            } elseif (preg_match('/fatal error: ([^:\s]+): No such file or directory|fatal error: \'([^\']+)\' file not found/', $l, $m)) {
                $h = $m[1] ?: $m[2];
                $pkg = match (true) {
                    str_starts_with($h, 'mysql') || $h === 'mysql.h' => $mysqlPkg,
                    str_starts_with($h, 'boost/') => 'boost-libs',
                    str_starts_with($h, 'IL/') => 'devil',
                    str_starts_with($h, 'cryptopp/') => 'cryptopp',
                    str_starts_with($h, 'lzo/') => 'lzo2',
                    str_starts_with($h, 'fmt/') => 'libfmt',
                    str_starts_with($h, 'gtest/') => 'googletest',
                    str_starts_with($h, 'Python.h') => 'python3',
                    str_starts_with($h, 'execinfo.h') => null,
                    default => null,
                };
                $push("inc:$h", "Başlık dosyası bulunamadı: $h", $pkg ? "“{$pkg}” paketi bu dosyayı sağlar." : 'Kaynak içindeki bir dosya eksik ya da include yolu (-I) yanlış. Kaynak dosyaların tamamen yüklendiğini kontrol edin.', [$pkg]);
            } elseif (preg_match('/undefined reference to `?([^\'`]+)/', $l, $m)) {
                $sym = trim($m[1], "'` ");
                $push('undef', 'Bağlama hatası (undefined reference)', "Örnek: {$sym}. Genelde kütüphaneler bu kaynakla derlenmemiş (önce lib* bileşenlerini derleyin), sıra yanlış ya da farklı derleyiciyle derlenmiş eski .a dosyaları kalmış. “Temiz derleme” ile tümünü yeniden derleyin.");
            } elseif (preg_match('/-m32|lib32|i386 architecture of input file|incompatible with i386:x86-64/', $l)) {
                $push('m32', '32/64 bit uyuşmazlığı', 'Kaynak -m32 ile 32-bit derleniyor ama sunucu 64-bit ya da kütüphaneler farklı mimaride. 64-bit FreeBSD’de lib32 kurulu olmalı veya Makefile’dan -m32 kaldırılmalı.');
            } elseif (preg_match('/pkg: No packages available|No package\(s\) matching|pkg: .*not found in the repositories/', $l)) {
                $push('pkgname', 'Paket depoda bulunamadı', 'FreeBSD sürümünüzün deposunda bu ad yok. Paket adı sürüme göre değişebilir (ör. mysql56 artık yok → mysql57/mysql80). Yapay zekâ analizi doğru adı önerebilir.');
            } elseif (preg_match('/pkg: .*(Unable to update repository|No address record|Operation timed out|failed to fetch)/i', $l)) {
                $push('net', 'Paket deposuna ulaşılamıyor', 'Sunucunun internet / DNS bağlantısını kontrol edin. Çok eski FreeBSD sürümlerinin depoları kapatılmıştır (EOL); o durumda sürüm yükseltmek gerekir.');
            } elseif (preg_match('/No space left on device|file system full/i', $l)) {
                $push('disk', 'Disk dolu', 'Derleme diske yazamadı. Eski .bak dosyalarını, core dosyalarını ve logları silip yeniden deneyin (Dosya Yöneticisi → /usr/game, /var/tmp, /tmp).');
            } elseif (preg_match('/(^|\s)Killed(\s|$)|virtual memory exhausted|Cannot allocate memory|out of memory/i', $l)) {
                $push('mem', 'Bellek yetmedi', 'Derleyici bellek yetersizliğinden durduruldu. Paralel iş sayısını (-j) 1 yapın; gerekirse swap ekleyin.');
            } elseif (preg_match('/Permission denied/', $l)) {
                $push('perm', 'Yetki hatası', 'Kaynak klasörüne yazma izni yok ya da bir program çalıştırılamıyor. SSH kullanıcısının klasöre yazabildiğini kontrol edin (root önerilir).');
            } elseif (preg_match('/Missing dependency operator|Need an operator|Unassociated shell command|Unknown directive/', $l)) {
                $push('bsdmake', 'Makefile GNU make ister', 'Bu Makefile BSD make ile çalışmaz; “gmake” paketi kurulmalı (panel kuruluysa otomatik gmake kullanır).', ['gmake']);
            } elseif (preg_match('/error: (?:\'[^\']+\' (?:was not declared|has not been declared|is not a member)|no matching function|ISO C\+\+ forbids|narrowing conversion|invalid conversion)/', $l)) {
                $push('cxx', 'Kod derleyici sürümüyle uyumsuz', 'Kaynak, Makefile’daki derleyiciden farklı bir sürüm için yazılmış olabilir (ör. eski kaynak + yeni gcc). Makefile’daki CC/CXX’i kaynağın beklediği sürüme (g++9, g++7 …) ayarlayın veya hatayı yapay zekâyla inceleyin.');
            }
        }
        return $out;
    }

    /* ================================================================== helpers */

    /**
     * Runs a script detached on the server (nohup): it does not depend on this HTTP request, the
     * SSH session, the browser or Cloudflare. Progress is read back from job.log / state.
     * One job at a time per server (builds, package installs, ports setup, backups share the lock).
     */
    public static function runJob(Ssh $ssh, string $body, string $type, array $meta): array
    {
        self::ensureIdle($ssh);
        $sftp = self::sftp($ssh);
        $w = self::workDir($ssh);
        $sftp->mkdir($w, 0700, true);
        $meta = ['type' => $type, 'started_at' => time()] + $meta;
        $script = "#!/bin/sh\nW=" . Ssh::q($w) . "\ncd \"\$W\" || exit 1\necho \$\$ > pid\necho running > state\ntouch started\n"
            . "echo \"== \$(date '+%Y-%m-%d %H:%M:%S') · \$(uname -sr) · \$(id -un)\"\n"
            . "( cd / && \n" . $body . "\n)\ncode=\$?\ncd \"\$W\"\n"
            . "if [ \$code -eq 0 ]; then echo '@@DONE'; echo done > state; else echo \"== hata ile bitti (çıkış kodu \$code)\"; echo failed > state; fi\n"
            . "rm -f pid\n";
        if (!$sftp->put($w . '/job.sh', $script) || !$sftp->put($w . '/meta.json', json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))) {
            throw new ApiError('İş betiği sunucuya yazılamadı.', 502, 'build_write');
        }
        $sftp->put($w . '/root', (string) ($meta['root'] ?? ''));
        $ssh->run('cd ' . Ssh::q($w) . ' && rm -f job.log state && echo running > state && nohup /bin/sh job.sh > job.log 2>&1 < /dev/null &', 20);
        return ['type' => $type, 'started' => true];
    }

    public static function ensureIdle(Ssh $ssh): void
    {
        $w = Ssh::q(self::workDir($ssh));
        $r = $ssh->run("p=\$(cat $w/pid 2>/dev/null); [ -n \"\$p\" ] && kill -0 \"\$p\" 2>/dev/null && echo busy || echo idle", 15)['out'];
        if (trim($r) === 'busy') {
            throw new ApiError('Şu anda bir derleme / kurulum işi sürüyor. Bitmesini bekleyin veya durdurun.', 409, 'build_busy');
        }
    }

    private static function workDir(Ssh $ssh): string
    {
        $home = rtrim((string) self::sftp($ssh)->realpath('.'), '/');
        return ($home !== '' ? $home : '/tmp') . '/.m2panel/build';
    }

    private static function sftp(Ssh $ssh): SFTP
    {
        if (!$ssh->c instanceof SFTP) {
            throw new \LogicException('SFTP connection required');
        }
        return $ssh->c;
    }

    private static function checkRoot(string $root): string
    {
        $root = rtrim(trim($root), '/');
        if (!preg_match(self::PATH_RE, $root) || str_contains($root, '..') || substr_count($root, '/') < 2) {
            throw ApiError::validation('root', 'Geçersiz kaynak yolu (tam yol girin, ör. /usr/src/Server).');
        }
        return $root;
    }

    private static function joinPath(string $base, string $rel): string
    {
        $parts = [];
        foreach (explode('/', $base . '/' . $rel) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($parts);
            } else {
                $parts[] = $seg;
            }
        }
        return '/' . implode('/', $parts);
    }

    public static function compilerPkg(string $bin): ?string
    {
        return match (true) {
            (bool) preg_match('/^(?:g\+\+|gcc|cpp|gfortran)(\d{1,2})$/', $bin, $m) => 'gcc' . $m[1],
            in_array($bin, ['g++', 'gcc'], true) => 'gcc',
            (bool) preg_match('/^clang(?:\+\+)?(?:-|)(\d{2})$/', $bin, $m) => 'llvm' . $m[1],
            default => null, // cc, c++, clang, clang++: FreeBSD base
        };
    }

    /** Library / include / tool → package maps, as shipped (the catalog may extend them). */
    public static function builtinMaps(): array
    {
        return ['lib_pkgs' => self::LIB_PKGS, 'inc_pkgs' => self::INC_PKGS, 'tool_pkgs' => self::TOOL_PKGS];
    }

    private static function map(string $name): array
    {
        $m = Catalog::build()[$name] ?? [];
        return $m + (self::builtinMaps()[$name] ?? []);
    }

    public static function libPkg(string $lib): ?string
    {
        $libs = self::map('lib_pkgs');
        if (isset($libs[$lib])) {
            return $libs[$lib];
        }
        if (str_starts_with($lib, 'boost_')) {
            return 'boost-libs';
        }
        if (preg_match('/^python(\d)\.(\d+)/', $lib, $m)) {
            return 'python' . $m[1] . $m[2];
        }
        return null;
    }

    /** Matches the client to an installed MySQL/MariaDB server, else a current default. */
    public static function mysqlPkg(array $installed, string $os): string
    {
        foreach ($installed as $p) {
            if (preg_match('/^((?:mysql|mariadb|percona)\d+)-(client|server)/', $p, $m)) {
                return $m[1] . '-client';
            }
        }
        return (int) $os >= 14 ? 'mysql84-client' : 'mysql80-client';
    }

    /** find_package(X) → package */
    private static function cmakePackages(string $text): array
    {
        $map = ['Boost' => 'boost-libs', 'MySQL' => '@mysql', 'MariaDB' => 'mariadb106-client', 'CryptoPP' => 'cryptopp', 'cryptopp' => 'cryptopp',
            'DevIL' => 'devil', 'LZO' => 'lzo2', 'fmt' => 'libfmt', 'spdlog' => 'spdlog', 'GTest' => 'googletest', 'OpenSSL' => null, 'Threads' => null,
            'ZLIB' => null, 'Lua' => 'lua53', 'Python3' => 'python3', 'Python' => 'python3', 'PkgConfig' => 'pkgconf', 'zstd' => 'zstd'];
        $out = [];
        if (preg_match_all('/find_package\s*\(\s*([A-Za-z0-9_+-]+)/i', $text, $m)) {
            foreach (array_unique($m[1]) as $n) {
                if (array_key_exists($n, $map) && $map[$n] !== null) {
                    $out[] = [$n, $map[$n]];
                }
            }
        }
        return $out;
    }
}
