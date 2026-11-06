<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

/**
 * Finds Metin2 installations on the server without any input:
 *  - core folders = folders containing a CONFIG file (PORT read from it)
 *  - db folder    = folder with conf.txt (BIND_PORT read from it)
 *  - auth         = core whose folder name contains "auth"
 *  - binaries     = executable game* / db* files inside those folders (game, game_r, game32 …)
 *  - share/quest/conf, start/stop/clear scripts, and which cores are running right now
 *
 * Several copies (backups, test servers) become separate candidates; the running one — or the
 * most complete one — is recommended. Nothing is saved here.
 */
final class Detect
{
    /** Searched with depth 7. $HOME and promising top-level folders are added at run time. */
    private const ROOTS = ['/usr/game', '/usr/home', '/home', '/root', '/opt', '/srv', '/var/game', '/game', '/data', '/storage', '/mnt', '/usr/local/game'];
    private const SKIP_RE = '#/(backup|backups|yedek|old|bak|trash|\.trash|tmp|\.cache)[^/]*/#i';
    private const MAX_CANDIDATES = 6;

    public static function run(Ssh $ssh): array
    {
        // plain words on purpose: they are word-split by `for d in $dirs` (constants, no spaces)
        $roots = implode(' ', self::ROOTS);
        // Pass 1: where are CONFIG / conf.txt / scripts, what is running.
        $script = <<<SH
dirs="$roots \$HOME"
extra=\$(find / -maxdepth 2 -type d \( -iname '*game*' -o -iname '*metin*' -o -iname 'm2*' -o -iname 'srv*' -o -iname '*server*' \) 2>/dev/null | grep -v -E '^/(proc|dev|sys|boot|rescue|lib|libexec|bin|sbin|etc|usr/(src|ports|lib|libexec|include|share|bin|sbin|obj))' | head -n 20)
search=\$(for d in \$dirs \$extra; do [ -d "\$d" ] && echo "\$d"; done | sort -u)
echo @@CORES
for d in \$search; do find "\$d" -maxdepth 7 \( -type f -o -type l \) -name CONFIG 2>/dev/null; done | sort -u | head -n 400 | while IFS= read -r f; do
  p=\$(grep -m1 -E '^[[:space:]]*PORT[[:space:]]*:' "\$f" 2>/dev/null | tr -dc '0-9')
  printf '%s\t%s\n' "\$(dirname "\$f")" "\$p"
done
echo @@DB
for d in \$search; do find "\$d" -maxdepth 7 \( -type f -o -type l \) -name conf.txt 2>/dev/null; done | sort -u | head -n 100 | while IFS= read -r f; do
  if grep -q -i -E '^[[:space:]]*(BIND_PORT|SQL_PLAYER|SQL_ACCOUNT)' "\$f" 2>/dev/null; then
    p=\$(grep -m1 -i -E '^[[:space:]]*BIND_PORT' "\$f" 2>/dev/null | tr -dc '0-9')
    printf '%s\t%s\n' "\$(dirname "\$f")" "\$p"
  fi
done
scripts=\$(for d in \$search; do find "\$d" -maxdepth 5 -type f \( -name 'start*.sh' -o -name 'baslat*.sh' -o -name 'close*.sh' -o -name 'stop*.sh' -o -name 'kapat*.sh' -o -name 'clear*.sh' -o -name 'clean*.sh' -o -name 'temizle*.sh' -o -name 'admin*.sh' -o -name 'yonetim*.sh' -o -name 'menu*.sh' -o -name 'admin_panel.py' \) 2>/dev/null; done | sort -u | head -n 120)
echo @@SCRIPTS
echo "\$scripts"
echo @@MENUS
echo "\$scripts" | grep -E '/(admin|yonetim|menu)[^/]*\.sh\$' | head -n 5 | while IFS= read -r f; do
  [ -f "\$f" ] || continue
  head -n 80 "\$f" 2>/dev/null | grep -i -E '(ba.{0,2}lat|start|kapat|durdur|stop|temizle|clear)' | grep -E '[0-9]' | head -n 25 | while IFS= read -r line; do
    printf '%s\t%s\n' "\$f" "\$line"
  done
done
echo @@RUNNING
for p in \$(pgrep game 2>/dev/null) \$(pgrep -x db 2>/dev/null); do procstat -f "\$p" 2>/dev/null | awk '\$3 == "cwd" { print \$NF }'; done | sort -u
echo @@END
SH;
        $res = $ssh->run($script, 85); // stays under Cloudflare's 100 s request limit
        $sec = self::sections($res['out']);
        if (!isset($sec['END'])) {
            // the scan itself broke (shell error) — say so instead of "nothing found"
            error_log('Detect pass 1: ' . trim($res['err']));
            throw new Http\ApiError('Sunucu taraması tamamlanamadı: ' . (trim($res['err']) !== '' ? mb_substr(trim($res['err']), 0, 300) : 'beklenmeyen çıktı'), 502, 'detect_failed');
        }

        $cores = [];
        foreach ($sec['CORES'] ?? [] as $line) {
            [$dir, $port] = array_pad(explode("\t", $line, 2), 2, '');
            if ($dir === '' || preg_match(self::SKIP_RE, $dir . '/')) {
                continue;
            }
            $cores[$dir] = ['path' => $dir, 'port' => ctype_digit($port) ? (int) $port : null, 'kind' => stripos(basename($dir), 'auth') !== false ? 'auth' : 'game'];
        }
        $dbs = [];
        foreach ($sec['DB'] ?? [] as $line) {
            [$dir, $port] = array_pad(explode("\t", $line, 2), 2, '');
            if ($dir !== '' && !preg_match(self::SKIP_RE, $dir . '/') && !isset($cores[$dir])) {
                $dbs[$dir] = ['path' => $dir, 'port' => ctype_digit($port) ? (int) $port : null, 'kind' => 'db'];
            }
        }
        $running = $sec['RUNNING'] ?? [];
        $scripts = array_values(array_filter($sec['SCRIPTS'] ?? [], static fn($s) => !preg_match(self::SKIP_RE, $s)));
        $menus = self::parseMenus($sec['MENUS'] ?? []);

        if (!$cores) {
            return [
                'found' => false,
                'message' => 'Sunucuda kanal klasörü (içinde CONFIG dosyası olan klasör) bulunamadı. Dosyalar arşiv (.tar.gz/.zip) olarak yüklendiyse önce açın; '
                    . 'oyun sıradışı bir yerdeyse yolu elle girin.',
                'candidates' => [],
                'evidence' => ['running' => $running, 'scripts' => $scripts],
            ];
        }

        // Group cores into installations by their channel folder.
        $groups = [];
        foreach ($cores as $c) {
            $key = preg_match('/^core\d*$/i', basename($c['path'])) ? dirname($c['path'], 2) : dirname($c['path']);
            $groups[$key][] = $c;
        }
        // Merge nested keys (e.g. /x/srv1 and /x/srv1/ch1 for mixed flat/nested layouts).
        uksort($groups, static fn($a, $b) => strlen($a) <=> strlen($b));
        $merged = [];
        foreach ($groups as $key => $list) {
            foreach ($merged as $mk => $_) {
                if (str_starts_with($key, $mk . '/')) {
                    $merged[$mk] = array_merge($merged[$mk], $list);
                    continue 2;
                }
            }
            $merged[$key] = $list;
        }
        foreach ($dbs as $db) {
            foreach (array_keys($merged) as $mk) {
                if ($db['path'] === $mk || str_starts_with($db['path'], $mk . '/') || dirname($db['path']) === dirname($mk) || dirname($db['path']) === $mk) {
                    $merged[$mk][] = $db;
                    break;
                }
            }
        }

        $candidates = [];
        foreach ($merged as $srvGuess => $list) {
            $srv = self::commonDir(array_column($list, 'path'));
            if (count($list) === 1 || in_array($srv, array_column($list, 'path'), true)) {
                $srv = $srvGuess;
            }
            $runningHere = count(array_filter($list, static fn($c) => in_array($c['path'], $running, true)));
            $candidates[] = ['srv' => $srv, 'cores' => $list, 'running' => $runningHere, 'root' => self::rootFor($srv, $scripts), 'scripts' => $scripts, 'menus' => $menus];
        }
        usort($candidates, static fn($a, $b) => [$b['running'], count($b['cores'])] <=> [$a['running'], count($a['cores'])]);
        $candidates = array_slice($candidates, 0, self::MAX_CANDIDATES);

        // Pass 2: inside every candidate, search (not guess) quest / proto / share / sources / backup
        // folders and the binary names.
        $probe = [];
        foreach ($candidates as $i => $cand) {
            // cores directly in root (no separate srv folder): share may be a sibling, look one level up —
            // unless that would be a system folder like /usr/home.
            $up = dirname($cand['root']);
            $base = $cand['root'] === $cand['srv'] && !in_array($up, ['/', '/usr', '/usr/home', '/home', '/opt', '/srv', '/root', '/mnt', '/data', '/storage', '/usr/local'], true)
                ? $up : $cand['root'];
            $b = Ssh::q($base);
            $skip = "! -path '*/backup*' ! -path '*/yedek*' ! -path '*/old/*'";
            // quest folders: "Q+" when it really is a quest build folder (locale_list / make.sh / qc)
            $probe[] = "find $b -maxdepth 7 -type d -name quest -path '*/locale/*' $skip 2>/dev/null | head -n 20 | while IFS= read -r q; do "
                . "if [ -f \"\$q/locale_list\" ] || [ -f \"\$q/make.sh\" ] || [ -f \"\$q/qc\" ]; then echo \"Q{$i}+ \$q\"; else echo \"Q{$i} \$q\"; fi; done";
            $probe[] = "find $b -maxdepth 7 \( -type f -o -type l \) -name 'item_proto*' $skip 2>/dev/null | head -n 5 | sed 's#^#P{$i} #'";
            $probe[] = "find $b -maxdepth 4 -type d -name share $skip 2>/dev/null | head -n 5 | sed 's#^#S{$i} #'";
            $probe[] = "find $b -maxdepth 6 -type d -path '*/game/src' $skip 2>/dev/null | head -n 3 | sed 's#^#X{$i} #'";
            $probe[] = "find $b -maxdepth 2 -type d \\( -iname 'backup*' -o -iname 'yedek*' \\) 2>/dev/null | head -n 3 | sed 's#^#K{$i} #'";
            foreach ($cand['cores'] as $c) {
                $pattern = $c['kind'] === 'db' ? 'db*' : 'game*';
                $probe[] = 'b=$(find ' . Ssh::q($c['path']) . ' -maxdepth 1 \( -type f -o -type l \) -name ' . Ssh::q($pattern)
                    . ' ! -name "*.core" ! -name "*.txt" ! -name "*.log" ! -name "*.bak" 2>/dev/null | head -n 1); '
                    . '[ -n "$b" ] && echo "B' . $i . ' ' . $c['kind'] . ' $(basename "$b")"';
            }
        }
        $found = [];
        if ($probe) {
            foreach (explode("\n", $ssh->run(implode("\n", $probe) . "\ntrue", 90)['out']) as $line) {
                if (preg_match('/^([QPSXKB])(\d+)(\+?) (.+)$/', trim($line), $m)) {
                    $found[(int) $m[2]][$m[1] . $m[3]][] = $m[4];
                }
            }
        }

        $out = [];
        foreach ($candidates as $i => $cand) {
            $out[] = self::profileFor($cand, $found[$i] ?? []);
        }
        $best = $out[0];
        $total = count($best['cores_list']);
        return [
            'found' => true,
            'profile' => $best['profile'],
            'candidates' => $out,
            'message' => $total . ' servis bulundu' . ($best['running'] ? ', ' . $best['running'] . ' tanesi şu an çalışıyor' : '') . '.'
                . (count($out) > 1 ? ' Sunucuda ' . count($out) . ' oyun kopyası var; çalışan / en eksiksiz olan seçildi.' : ''),
            'evidence' => ['running' => $running, 'scripts' => $scripts, 'other_copies' => count($out) - 1],
        ];
    }

    /** Builds a profile (relative to {root}/{share}) for one candidate. */
    private static function profileFor(array $cand, array $f): array
    {
        $root = $cand['root'];
        $srv = $cand['srv'];

        // quest: a real build folder first, Turkish locale preferred
        $quests = array_merge($f['Q+'] ?? [], $f['Q'] ?? []);
        usort($quests, static fn($a, $b) => [!in_array($a, $f['Q+'] ?? [], true), !preg_match('#/locale/(turkey|tr|tur)[^/]*/#i', $a . '/'), strlen($a)]
            <=> [!in_array($b, $f['Q+'] ?? [], true), !preg_match('#/locale/(turkey|tr|tur)[^/]*/#i', $b . '/'), strlen($b)]);
        $quest = $quests[0] ?? null;

        // proto/conf: the folder that holds item_proto (shortest path wins)
        $protos = $f['P'] ?? [];
        usort($protos, static fn($a, $b) => strlen($a) <=> strlen($b));
        $conf = $protos ? dirname($protos[0]) : null;

        // share: derived from the quest path (…/share/locale/x/quest), else from conf, else a "share" folder
        $share = null;
        if ($quest !== null && ($pos = strpos($quest, '/locale/')) !== false) {
            $share = substr($quest, 0, $pos);
        } elseif ($conf !== null) {
            $share = basename($conf) === 'conf' ? dirname($conf) : $conf;
        } elseif (!empty($f['S'])) {
            $share = $f['S'][0];
        }
        $share ??= $root . '/share';
        $quest ??= $share . '/locale/turkey/quest';
        $conf ??= $share . '/conf';
        $srcs = !empty($f['X']) ? dirname($f['X'][0], 2) : $root . '/Srcs/Server';
        $backup = $f['K'][0] ?? $root . '/backup';

        $bins = ['game' => [], 'db' => []];
        foreach ($f['B'] ?? [] as $b) {
            [$kind, $name] = explode(' ', $b, 2);
            $bins[$kind === 'db' ? 'db' : 'game'][] = $name;
        }
        $mostCommon = static function (array $names, string $default): string {
            if (!$names) {
                return $default;
            }
            $counts = array_count_values($names);
            arsort($counts);
            $name = (string) array_key_first($counts);
            return preg_match('/^[A-Za-z0-9._-]{1,64}$/', $name) ? $name : $default;
        };

        $list = $cand['cores'];
        usort($list, static fn($a, $b) => [['db' => 0, 'auth' => 1, 'game' => 2][$a['kind']], $a['path']] <=> [['db' => 0, 'auth' => 1, 'game' => 2][$b['kind']], $b['path']]);
        $lines = array_map(static function (array $c) use ($srv): string {
            $rel = str_starts_with($c['path'], $srv . '/') ? substr($c['path'], strlen($srv) + 1) : $c['path'];
            return $rel . ($c['port'] ? ' ' . $c['port'] : '');
        }, $list);

        $rootScripts = array_values(array_filter($cand['scripts'], static fn($s) => dirname($s) === $root));
        $scriptIn = static function (array $prefixes) use ($rootScripts): ?string {
            foreach ($prefixes as $prefix) {
                foreach ($rootScripts as $s) {
                    if (str_starts_with(strtolower(basename($s)), $prefix)) {
                        return basename($s);
                    }
                }
            }
            return null;
        };
        $startCmd = null;
        $stopCmd = null;
        $clearCmd = null;

        $hasAdminPanel = false;
        $adminPanelDir = $root;
        foreach ($cand['scripts'] as $s) {
            if (basename($s) === 'admin_panel.py') {
                $hasAdminPanel = true;
                $adminPanelDir = dirname($s);
                break;
            }
        }

        $rel = static fn(string $path, string $base, string $token) => $path === $base ? $token : (str_starts_with($path, $base . '/') ? $token . substr($path, strlen($base)) : $path);

        if ($hasAdminPanel) {
            $apRel = $rel($adminPanelDir, $root, '{root}');
            $startCmd = "cd $apRel && python3 admin_panel.py start";
            $stopCmd = "cd $apRel && python3 admin_panel.py stop";
            $clearCmd = "cd $apRel && python3 admin_panel.py clear";
        } else {
            $start = $scriptIn(['start', 'baslat']);
            $stop = $scriptIn(['close', 'stop', 'kapat']);
            $clear = $scriptIn(['clear', 'clean', 'temizle']);
            if ($start) $startCmd = "cd {root} && sh $start";
            if ($stop) $stopCmd = "cd {root} && sh $stop";
            if ($clear) $clearCmd = "cd {root} && sh $clear";

            // Ayrı betik yoksa menü tarzı yönetim betiğini kullan: "sh admin.sh 1 / 2 / 3"
            foreach (($cand['menus'] ?? []) as $file => $actions) {
                $dir = dirname($file);
                if ($dir !== $root && !str_starts_with($root, $dir . '/')) {
                    continue;   // bu kurulumla ilgisi yok
                }
                $menuRel = $rel($dir, $root, '{root}');
                $name = basename($file);
                if ($startCmd === null && isset($actions['start'])) {
                    $startCmd = "cd $menuRel && sh $name {$actions['start']}";
                }
                if ($stopCmd === null && isset($actions['stop'])) {
                    $stopCmd = "cd $menuRel && sh $name {$actions['stop']}";
                }
                if ($clearCmd === null && isset($actions['clear'])) {
                    $clearCmd = "cd $menuRel && sh $name {$actions['clear']}";
                }
            }
        }

        $profile = array_filter([
            'root' => $root,
            'srv' => $rel($srv, $root, '{root}'),
            'share' => $rel($share, $root, '{root}'),
            'quest' => $rel($quest, $share, '{share}'),
            'conf' => $rel($conf, $share, '{share}'),
            'srcs' => $rel($srcs, $root, '{root}'),
            'backup' => $rel($backup, $root, '{root}'),
            'cores' => implode("\n", $lines),
            'game' => $mostCommon($bins['game'], 'game'),
            'db' => $mostCommon($bins['db'], 'db'),
            'start' => $startCmd,
            'stop' => $stopCmd,
            'clear' => $clearCmd,
        ], static fn($v) => $v !== null);

        return [
            'root' => $root,
            'srv' => $srv,
            'share' => $share,
            'quest' => $quest,
            'conf' => $conf,
            'running' => $cand['running'],
            'cores_list' => $lines,
            'found' => [
                'quest' => $quests !== [],
                'conf' => $protos !== [],
                'srcs' => !empty($f['X']),
                'scripts' => $start !== null,
            ],
            'profile' => $profile,
        ];
    }

    /**
     * Menü tarzı yönetim betiklerini ("1 - Sunucuyu başlat", "[3] Logları temizle") okuyup
     * hangi numaranın hangi işlemi yaptığını çıkarır.
     *
     * Bu düzen bu ekosistemde çok yaygın: tek bir admin.sh dosyası sayı parametresiyle
     * başlatma, kapatma ve temizleme yapar. Eskiden yalnızca start.sh/close.sh/clear.sh gibi
     * ayrı dosyalar aranıyordu, bu yüzden böyle kurulumlarda ne betik ne de komutlar
     * algılanabiliyordu.
     *
     * @param string[] $lines "dosya yolu<TAB>menü satırı" biçiminde satırlar
     * @return array<string, array{start?: int, stop?: int, clear?: int}>
     */
    public static function parseMenus(array $lines): array
    {
        $out = [];
        foreach ($lines as $raw) {
            [$file, $text] = array_pad(explode("\t", $raw, 2), 2, '');
            if ($file === '' || $text === '') {
                continue;
            }
            // Bir satırda birden çok seçenek olabilir: "[1] Başlat   [5] Yedek"
            if (!preg_match_all('/\[?(\d{1,2})\]?\s*[-).:]?\s*([^\[\]]{3,60})/u', $text, $m, PREG_SET_ORDER)) {
                continue;
            }
            foreach ($m as $hit) {
                $num = (int) $hit[1];
                $label = mb_strtolower(trim($hit[2]), 'UTF-8');
                if ($num <= 0) {
                    continue;
                }
                $action = match (true) {
                    (bool) preg_match('/(başlat|baslat|start)/u', $label) => 'start',
                    (bool) preg_match('/(kapat|durdur|stop)/u', $label) => 'stop',
                    (bool) preg_match('/(temizle|clear|clean)/u', $label) => 'clear',
                    default => null,
                };
                // Aynı işlem için ilk görülen numara geçerlidir (menü sırası).
                if ($action !== null && !isset($out[$file][$action])) {
                    $out[$file][$action] = $num;
                }
            }
        }
        return $out;
    }

    private static function rootFor(string $srv, array $scripts): string
    {
        $root = null;
        foreach ($scripts as $s) {
            $dir = dirname($s);
            if (($srv === $dir || str_starts_with($srv, $dir . '/')) && ($root === null || strlen($dir) > strlen($root))) {
                $root = $dir;
            }
        }
        if ($root !== null && $root !== '/') {
            return $root;
        }
        return match (true) {
            (bool) preg_match('#/main/srv\d*$#', $srv) => dirname($srv, 2),
            (bool) preg_match('#/srv\d*$#', $srv) => dirname($srv),
            (bool) preg_match('#/(channels?|cores?)$#i', $srv) => dirname($srv),
            default => $srv,
        };
    }

    private static function commonDir(array $paths): string
    {
        $parts = array_map(static fn($p) => explode('/', trim($p, '/')), $paths);
        $common = [];
        foreach ($parts[0] as $i => $seg) {
            foreach ($parts as $p) {
                if (($p[$i] ?? null) !== $seg) {
                    break 2;
                }
            }
            $common[] = $seg;
        }
        return '/' . implode('/', $common);
    }

    private static function sections(string $out): array
    {
        $sections = [];
        $current = null;
        foreach (preg_split('/\R/', $out) ?: [] as $line) {
            if (preg_match('/^@@([A-Z]+)$/', trim($line), $m)) {
                $current = $m[1];
                $sections[$current] = [];
            } elseif ($current !== null && trim($line) !== '') {
                $sections[$current][] = trim($line);
            }
        }
        return $sections;
    }
}
