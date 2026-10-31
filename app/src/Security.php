<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

use M2\Http\ApiError;

/**
 * Attack protection for the game server.
 *
 *  - overview(): which protection tools exist / run, attack summary from auth.log, the IPs with
 *    the most connections to the game ports, firewall state
 *  - one panel per tool (PF firewall, fail2ban, sshguard, blacklistd, scanners), each with its own
 *    status and actions
 *  - PF: a Metin2 ruleset (SSH + game ports open, database closed, per-IP flood limits, block
 *    tables for fail2ban / sshguard / blacklistd). Applying it is guarded by a dead-man switch:
 *    the old state comes back automatically after 120 s unless the panel can still reach the
 *    server and the admin confirms — a wrong rule can never lock you out for good. The address
 *    the panel connects from is always whitelisted.
 */
final class Security
{
    private const IP_RE = '/^(?:(?:25[0-5]|2[0-4]\d|1?\d?\d)\.){3}(?:25[0-5]|2[0-4]\d|1?\d?\d)(?:\/(?:3[0-2]|[12]?\d))?$|^[0-9a-fA-F:]{2,39}(?:\/\d{1,3})?$/';
    private const PF_FILE = '/etc/pf.m2panel.conf';
    private const BLOCK_FILE = '/etc/pf.m2panel.block';
    private const PENDING = '/var/run/m2panel-pf-pending';
    private const ROLLBACK_SECONDS = 120;

    /* ================================================================== overview */

    public static function overview(Ssh $ssh): array
    {
        $p = Servers::profile($ssh->server);
        $script = <<<'SH'
echo "@@@SYS"; echo "${SSH_CLIENT%% *}"; route -n get default 2>/dev/null | awk '/interface:/{print $2}'; sshd -T 2>/dev/null | awk '/^port /{print $2}' | tr '\n' ' '; echo
echo "@@@PF"
if kldstat -q -m pf 2>/dev/null; then
  pfctl -s info 2>/dev/null | head -n 1
  echo "rules $(pfctl -s rules 2>/dev/null | wc -l | tr -d ' ')"
  echo "states $(pfctl -s states 2>/dev/null | wc -l | tr -d ' ')"
  for t in $(pfctl -s Tables 2>/dev/null); do echo "table $t $(pfctl -t "$t" -T show 2>/dev/null | wc -l | tr -d ' ')"; done
  pfctl -s info 2>/dev/null | awk '/match|state-limit|src-limit|synproxy/ {print "counter", $1, $2}'
else echo "Status: not-loaded"; fi
[ -f /var/run/m2panel-pf-pending ] && echo "pending $(cat /var/run/m2panel-pf-pending)"
echo "enable $(sysrc -n pf_enable 2>/dev/null)"; [ -f /etc/pf.m2panel.conf ] && echo "m2conf yes"; [ -f /etc/pf.conf ] && echo "pfconf yes"
echo "@@@TOOLS"
pkg query '%o	%v	%n' 2>/dev/null | sed 's/^/O /'
for b in blacklistd blocklistd; do [ -x /usr/sbin/$b ] && echo "B blacklistd $b"; done
[ -x /sbin/ipfw ] && echo "B ipfw ipfw"; [ -x /usr/sbin/tcpdump ] && echo "B tcpdump tcpdump"; [ -x /usr/sbin/auditd ] && echo "B auditd auditd"; echo "B pkgaudit pkg"
kldstat -q -m ipfw 2>/dev/null && echo "R ipfw"
pgrep -q -x 'blacklistd|blocklistd' 2>/dev/null && echo "R blacklistd"
command -v fail2ban-client >/dev/null 2>&1 && fail2ban-client ping >/dev/null 2>&1 && echo "R fail2ban"
@@SERVICES@@
echo "@@@AUTH"
grep -h -E 'Failed password|Invalid user|authentication error|Did not receive identification|maximum authentication attempts|Bad protocol version' /var/log/auth.log 2>/dev/null | tail -n 20000 \
 | sed -nE 's/^([A-Z][a-z]{2} +[0-9]+ [0-9:]+).* from ([0-9a-fA-F.:]+).*/\2 \1/p' \
 | awk '{c[$1]++; last[$1]=$2" "$3" "$4} END {for (ip in c) print c[ip], ip, last[ip]}' | sort -rn | head -n 15
echo "@@@AUTHTOTAL"; grep -c -E 'Failed password|Invalid user|authentication error' /var/log/auth.log 2>/dev/null; grep -c 'Accepted ' /var/log/auth.log 2>/dev/null
echo "@@@CONNS"
sockstat -4 -6 -c 2>/dev/null | awk 'NR>1 {split($6, l, ":"); split($7, r, ":"); n=split($6, a, ":"); lp=a[n]; m=split($7, b, ":"); ip=$7; sub(":[0-9]+$", "", ip); if (ip != "127.0.0.1" && ip != "*" && ip !~ /^::1/) print lp, ip}' \
 | sort | uniq -c | sort -rn | head -n 30
echo "@@@END"
SH;
        $svc = '';
        Catalog::refresh();
        foreach (SecurityTools::all() as $k => $t) {
            if (!empty($t['service']) && !in_array($k, ['blacklistd', 'fail2ban', 'ipfw'], true)) {
                $n = $t['service'];
                $svc .= "if [ -x /usr/local/etc/rc.d/$n ] || [ -x /etc/rc.d/$n ]; then service $n onestatus >/dev/null 2>&1 && echo \"R $k\"; fi; "
                    . "case \"\$(sysrc -n " . str_replace("-", "_", $n) . "_enable 2>/dev/null)\" in [Yy][Ee][Ss]) echo \"E $k\";; esac\n";
            } elseif (!empty($t['service'])) {
                $svc .= "case \"\$(sysrc -n " . str_replace("-", "_", $t["service"]) . "_enable 2>/dev/null)\" in [Yy][Ee][Ss]) echo \"E $k\";; esac\n";
            }
        }
        // own tools marked "already on the system": present when their rc.d script exists (or no service)
        foreach (SecurityTools::all() as $k => $t) {
            if (!empty($t['custom']) && ($t['kind'] ?? '') === 'base') {
                $svc .= !empty($t['service'])
                    ? "{ [ -x /usr/local/etc/rc.d/{$t['service']} ] || [ -x /etc/rc.d/{$t['service']} ]; } && echo \"B $k custom\"
"
                    : "echo \"B $k custom\"
";
            }
        }
        $script = str_replace('@@SERVICES@@', $svc, $script);
        $out = $ssh->run($script, 45)['out'];
        $sec = self::sections($out);
        $sys = $sec['SYS'] ?? [];
        $panelIp = trim($sys[0] ?? '');
        $origins = [];
        $pkgNames = [];
        $base = [];
        $running = [];
        $enabled = [];
        foreach ($sec['TOOLS'] ?? [] as $l) {
            if (preg_match('/^O (\S+)\s+(\S+)(?:\s+(\S+))?/', $l, $m)) {
                $origins[$m[1]] = $m[2];
                $pkgNames[$m[1]] = $m[3] ?? null;
            } elseif (preg_match('/^B (\S+) (\S+)/', $l, $m)) {
                $base[$m[1]] = $m[2];
            } elseif (preg_match('/^R (\S+)/', $l, $m)) {
                $running[$m[1]] = true;
            } elseif (preg_match('/^E (\S+)/', $l, $m)) {
                $enabled[$m[1]] = true;
            }
        }
        $pf = self::parsePf($sec['PF'] ?? []);
        $gamePorts = [];
        foreach (Profile::cores($p) as $c) {
            if ($c['kind'] !== 'db' && $c['port']) {
                $gamePorts[] = (int) $c['port'];
            }
        }
        $attackers = [];
        $trMonths = [
            'Jan' => 'Ocak', 'Feb' => 'Şubat', 'Mar' => 'Mart', 'Apr' => 'Nisan', 'May' => 'Mayıs', 'Jun' => 'Haziran',
            'Jul' => 'Temmuz', 'Aug' => 'Ağustos', 'Sep' => 'Eylül', 'Oct' => 'Ekim', 'Nov' => 'Kasım', 'Dec' => 'Aralık'
        ];
        foreach ($sec['AUTH'] ?? [] as $l) {
            if (preg_match('/^(\d+) (\S+) ([A-Za-z]{3})\s+(\d+)\s+(\d{2}:\d{2}:\d{2})$/', $l, $m)) {
                $trM = $trMonths[$m[3]] ?? $m[3];
                $attackers[] = ['ip' => $m[2], 'count' => (int) $m[1], 'last' => "{$m[4]} {$trM} {$m[5]}"];
            } elseif (preg_match('/^(\d+) (\S+) (.+)$/', $l, $m)) {
                $attackers[] = ['ip' => $m[2], 'count' => (int) $m[1], 'last' => $m[3]];
            }
        }
        $conns = [];
        foreach ($sec['CONNS'] ?? [] as $l) {
            if (preg_match('/^\s*(\d+) (\d+) (\S+)$/', $l, $m) && in_array((int) $m[2], $gamePorts, true)) {
                $conns[] = ['ip' => $m[3], 'port' => (int) $m[2], 'count' => (int) $m[1]];
            }
        }
        $list = [];
        $cats = SecurityTools::categories();
        foreach (array_keys(SecurityTools::all()) as $k) {
            $t = SecurityTools::get($k);
            $installed = $k === 'pf' ? true : ($t['origin'] ? isset($origins[$t['origin']]) : isset($base[$k]));
            $run = match (true) {
                $k === 'pf' => $pf['enabled'],
                $t['service'] !== null || $k === 'ipfw' => !empty($running[$k]),
                default => null,
            };
            $list[] = [
                'key' => $k, 'name' => $t['name'], 'cat' => $t['cat'], 'category' => $cats[$t['cat']] ?? $t['cat'], 'kind' => $t['kind'], 'custom' => !empty($t['custom']),
                'origin' => $t['origin'], 'desc' => $t['desc'], 'docs' => $t['docs'], 'm2' => $t['m2'], 'heavy' => $t['heavy'], 'note' => $t['note'],
                'special' => $t['special'], 'scan' => $t['scan'], 'service' => $t['service'], 'has_cmds' => (bool) $t['cmds'],
                'installed' => $installed, 'running' => $installed ? $run : null, 'boot' => !empty($enabled[$k]),
                'version' => $t['origin'] ? ($origins[$t['origin']] ?? null) : null,
                'package' => $t['origin'] ? ($pkgNames[$t['origin']] ?? null) : null,
                'binary' => $k === 'blacklistd' ? ($base['blacklistd'] ?? null) : null,
                'link' => $t['origin'] ? 'https://www.freshports.org/' . $t['origin'] . '/' : $t['docs'],
            ];
        }
        $totals = $sec['AUTHTOTAL'] ?? [];
        return [
            'panel_ip' => $panelIp,
            'interface' => $sys[1] ?? '',
            'ssh_ports' => array_values(array_filter(array_map('intval', preg_split('/\s+/', trim($sys[2] ?? '22'))))) ?: [22],
            'game_ports' => $gamePorts,
            'pf' => $pf,
            'tools' => $list,
            'categories' => SecurityTools::categories(),
            'catalog' => Catalog::status(),
            'auth' => ['failed' => (int) ($totals[0] ?? 0), 'accepted' => (int) ($totals[1] ?? 0), 'attackers' => $attackers],
            'connections' => $conns,
            'blocked_total' => array_sum(array_map(static fn($t) => $t['count'], array_filter($pf['tables'], static fn($t) => $t['name'] !== 'm2_allow'))),
        ];
    }

    /* ================================================================== PF */

    /** Metin2 ruleset from the current layout. All values are validated. */
    public static function pfRules(Ssh $ssh, array $opt): array
    {
        $o = self::overview($ssh);
        $if = preg_match('/^[a-z][a-z0-9_.]{0,15}$/', $o['interface']) ? $o['interface'] : 'em0';
        $ports = static function (mixed $v, array $default): array {
            $list = is_array($v) ? $v : preg_split('/[\s,]+/', (string) $v);
            $out = array_values(array_unique(array_filter(array_map('intval', $list ?: []), static fn($p) => $p >= 1 && $p <= 65535)));
            return $out ?: $default;
        };
        $ssh_ = $o['ssh_ports'];
        $game = $ports($opt['game_ports'] ?? null, $o['game_ports']);
        $extra = isset($opt['extra_ports']) && trim((string) (is_array($opt['extra_ports']) ? implode(' ', $opt['extra_ports']) : $opt['extra_ports'])) !== '' ? $ports($opt['extra_ports'], []) : [];
        $web = !empty($opt['web']) ? [80, 443] : [];
        $allow = array_values(array_unique(array_filter(array_merge([$o['panel_ip']], preg_split('/[\s,]+/', (string) ($opt['allow'] ?? '')) ?: []), static fn($ip) => $ip !== '' && preg_match(self::IP_RE, $ip))));
        $connMax = max(10, min(1000, (int) ($opt['game_conn_max'] ?? 60)));
        $connRate = max(5, min(500, (int) ($opt['game_conn_rate'] ?? 30)));
        $icmp = !isset($opt['icmp']) || !empty($opt['icmp']);
        $fmt = static fn(array $p) => '{ ' . implode(' ', $p) . ' }';

        $rules = "# m2panel — Metin2 güvenlik duvarı (" . date('Y-m-d H:i') . ")\n"
            . "# Panelden üretildi. Elle değiştirirseniz bir sonraki “Uygula” üzerine yazar.\n\n"
            . "ext_if = \"$if\"\n"
            . 'ssh_ports = "' . $fmt($ssh_) . "\"\n"
            . ($game ? 'game_ports = "' . $fmt($game) . "\"\n" : '')
            . ($web ? 'web_ports = "' . $fmt($web) . "\"\n" : '')
            . ($extra ? 'extra_ports = "' . $fmt($extra) . "\"\n" : '')
            . "\ntable <m2_allow> persist { " . implode(' ', $allow) . " }\n"
            . 'table <m2_block> persist file "' . self::BLOCK_FILE . "\"\n"
            . "table <sshguard> persist\n\n"
            . "set skip on lo0\nset block-policy drop\nset loginterface \$ext_if\n"
            . "scrub in on \$ext_if all fragment reassemble\n\n"
            . "# engellenenler\n"
            . "block in quick on \$ext_if from <m2_block>\n"
            . "block in quick on \$ext_if from <sshguard>\n"
            . "anchor \"f2b/*\"\n"
            . "anchor \"blacklistd/*\" in on \$ext_if\n"
            . "anchor \"blocklistd/*\" in on \$ext_if\n\n"
            . "# panel ve yönetici adresleri: her zaman serbest (kilitlenmeyi önler)\n"
            . "pass in quick on \$ext_if from <m2_allow> flags any keep state\n\n"
            . "block in on \$ext_if all\n"
            . "pass out all keep state\n\n"
            . "# SSH: aşırı deneme yapan IP otomatik <m2_block>'a\n"
            . "pass in on \$ext_if proto tcp to port \$ssh_ports flags any keep state (max-src-conn 15, max-src-conn-rate 8/30, overload <m2_block> flush global)\n"
            . ($game ? "# oyun: IP başına bağlantı ve hız sınırı (flood koruması)\npass in on \$ext_if proto tcp to port \$game_ports flags any keep state (max-src-conn $connMax, max-src-conn-rate $connRate/5, overload <m2_block> flush global)\n" : '')
            . ($web ? "pass in on \$ext_if proto tcp to port \$web_ports flags any keep state (max-src-conn 100, max-src-conn-rate 60/5, overload <m2_block> flush global)\n" : '')
            . ($extra ? "pass in on \$ext_if proto { tcp udp } to port \$extra_ports keep state\n" : '')
            . ($icmp ? "pass in on \$ext_if inet proto icmp icmp-type { echoreq unreach } keep state\npass in on \$ext_if inet6 proto icmp6 keep state\n" : '');
        return ['rules' => $rules, 'interface' => $if, 'allow' => $allow, 'ssh_ports' => $ssh_, 'game_ports' => $game, 'web' => (bool) $web, 'extra' => $extra, 'panel_ip' => $o['panel_ip']];
    }

    /**
     * Applies the ruleset with a dead-man switch: syntax check → current rules saved → new rules
     * loaded and PF enabled → a detached timer restores the old state after 120 s unless
     * pfConfirm() runs first (which only works if the panel can still reach the server).
     */
    public static function pfApply(Ssh $ssh, array $opt, array $actor): array
    {
        $gen = self::pfRules($ssh, $opt);
        if (!$gen['allow']) {
            throw new ApiError('Panelin bağlandığı adres bulunamadı; kilitlenme riski nedeniyle uygulanmadı.', 409, 'pf_no_allow');
        }
        $sftp = $ssh->c;
        $tmp = self::PF_FILE . '.new';
        $sftp->put($tmp, $gen['rules']);
        $secs = self::ROLLBACK_SECONDS;
        $script = <<<SH
[ "\$(id -u)" = 0 ] || { echo "@@ERR root gerekli"; exit 1; }
kldstat -q -m pf || kldload pf || { echo "@@ERR pf modülü yüklenemedi"; exit 1; }
touch /etc/pf.m2panel.block
out=\$(pfctl -nf /etc/pf.m2panel.conf.new 2>&1) || { echo "@@ERR Kural hatası: \$out"; exit 1; }
was=\$(pfctl -s info 2>/dev/null | head -n 1 | grep -c Enabled)
if [ -f /etc/pf.m2panel.conf ]; then cp -p /etc/pf.m2panel.conf /var/run/m2panel-pf-prev.rules; elif [ -f /etc/pf.conf ]; then cp -p /etc/pf.conf /var/run/m2panel-pf-prev.rules; else pfctl -sr > /var/run/m2panel-pf-prev.rules 2>/dev/null; fi
[ -f /var/run/m2panel-pf-pending ] && { echo "@@ERR Bekleyen bir uygulama var; önce onaylayın veya 2 dk bekleyin"; exit 1; }
date +%s > /var/run/m2panel-pf-pending
# dead-man switch: undo unless confirmed in time
nohup /bin/sh -c 'sleep $secs; if [ -f /var/run/m2panel-pf-pending ]; then rm -f /var/run/m2panel-pf-pending; if [ "'\$was'" = 1 ] && [ -s /var/run/m2panel-pf-prev.rules ]; then pfctl -f /var/run/m2panel-pf-prev.rules; else pfctl -d; fi; logger -t m2panel "pf: onaylanmadı, eski duruma dönüldü"; fi' >/dev/null 2>&1 </dev/null &
pfctl -f /etc/pf.m2panel.conf.new 2>&1 | grep -v -E 'ALTQ|^No ALTQ' ; pfctl -e 2>/dev/null
pfctl -s info | head -n 1
echo "@@OK"
SH;
        $out = $ssh->run($script, 30)['out'];
        if (preg_match('/^@@ERR (.+)$/ms', $out, $m)) {
            $sftp->delete($tmp);
            throw new ApiError(trim($m[1]), 409, 'pf_apply_failed');
        }
        Audit::log('security.pf_apply', $actor, $gen['interface'], ['allow' => $gen['allow'], 'game' => $gen['game_ports'], 'web' => $gen['web']]);
        return ['applied' => true, 'rollback_in' => $secs, 'output' => trim(str_replace('@@OK', '', $out))];
    }

    /** Keeps the new rules: this request reaching the server proves the panel was not locked out. */
    public static function pfConfirm(Ssh $ssh, array $actor): array
    {
        $script = <<<'SH'
[ -f /var/run/m2panel-pf-pending ] || { echo "@@ERR Onay süresi doldu; eski kurallara dönüldü. Kuralları kontrol edip yeniden uygulayın."; exit 1; }
rm -f /var/run/m2panel-pf-pending
[ -f /etc/pf.conf ] && [ ! -f /etc/pf.conf.m2panel-orig ] && cp -p /etc/pf.conf /etc/pf.conf.m2panel-orig
mv -f /etc/pf.m2panel.conf.new /etc/pf.m2panel.conf
sysrc pf_enable=YES pf_rules=/etc/pf.m2panel.conf >/dev/null
echo "@@OK"
SH;
        $out = $ssh->run($script, 20)['out'];
        if (preg_match('/^@@ERR (.+)$/m', $out, $m)) {
            throw new ApiError($m[1], 409, 'pf_confirm_late');
        }
        Audit::log('security.pf_confirm', $actor);
        return ['confirmed' => true];
    }

    public static function pfDisable(Ssh $ssh, array $actor): array
    {
        $ssh->run('pfctl -d 2>/dev/null; sysrc pf_enable=NO >/dev/null; rm -f /var/run/m2panel-pf-pending; true', 20);
        Audit::log('security.pf_disable', $actor);
        return ['disabled' => true];
    }

    /** Blocks / unblocks an address in <m2_block> (kept across reboots in the table file). */
    public static function block(Ssh $ssh, string $ip, bool $on, array $actor): array
    {
        $ip = trim($ip);
        if (!preg_match(self::IP_RE, $ip)) {
            throw ApiError::validation('ip', 'Geçerli bir IP adresi girin.');
        }
        $o = self::overview($ssh);
        if ($on && ($ip === $o['panel_ip'] || in_array($ip, ['127.0.0.1', '::1'], true))) {
            throw ApiError::validation('ip', 'Panelin kendi bağlantı adresi engellenemez.');
        }
        if (!$o['pf']['enabled']) {
            throw new ApiError('Engelleme için PF güvenlik duvarı açık olmalı (Güvenlik → PF).', 409, 'pf_off');
        }
        $q = Ssh::q($ip);
        $f = Ssh::q(self::BLOCK_FILE);
        $cmd = $on
            ? "pfctl -t m2_block -T add $q && pfctl -k $q >/dev/null 2>&1; grep -qxF $q $f 2>/dev/null || echo $q >> $f"
            : "pfctl -t m2_block -T delete $q; pfctl -t sshguard -T delete $q 2>/dev/null; for a in \$(pfctl -a 'f2b' -s Anchors 2>/dev/null); do for t in \$(pfctl -a \"\$a\" -s Tables 2>/dev/null); do pfctl -a \"\$a\" -t \"\$t\" -T delete $q 2>/dev/null; done; done; for a in \$(pfctl -a 'blacklistd' -s Anchors 2>/dev/null) \$(pfctl -a 'blocklistd' -s Anchors 2>/dev/null); do for t in \$(pfctl -a \"\$a\" -s Tables 2>/dev/null); do pfctl -a \"\$a\" -t \"\$t\" -T delete $q 2>/dev/null; done; done; grep -vxF $q $f > $f.tmp 2>/dev/null; mv -f $f.tmp $f; true";
        $ssh->run($cmd, 20);
        Audit::log($on ? 'security.block' : 'security.unblock', $actor, $ip);
        return ['ip' => $ip, 'blocked' => $on];
    }

    public static function tableList(Ssh $ssh, string $table): array
    {
        if (!preg_match('/^[A-Za-z0-9_\/-]{1,64}$/', $table)) {
            throw ApiError::validation('table', 'Geçersiz tablo.');
        }
        $anchor = str_contains($table, '/') ? '-a ' . Ssh::q(dirname($table)) . ' ' : '';
        $out = $ssh->run("pfctl {$anchor}-t " . Ssh::q(basename($table)) . ' -T show -v 2>/dev/null | head -n 2000', 20)['out'];
        $ips = [];
        foreach (preg_split('/\R/', $out) ?: [] as $l) {
            if (preg_match('/^\s+(\S+)\s*$/', $l, $m) && preg_match(self::IP_RE, $m[1])) {
                $ips[] = ['ip' => $m[1]];
            } elseif (preg_match('/Cleared:\s+(.+)$/', $l, $m) && $ips) {
                $ips[count($ips) - 1]['since'] = trim($m[1]);
            }
        }
        return ['table' => $table, 'items' => $ips];
    }

    /* ================================================================== fail2ban */

    public static function fail2ban(Ssh $ssh): array
    {
        $script = <<<'SH'
command -v fail2ban-client >/dev/null 2>&1 || { echo "@@NOTINSTALLED"; exit 0; }
if ! fail2ban-client ping >/dev/null 2>&1; then echo "@@STOPPED"; [ -f /usr/local/etc/fail2ban/jail.local ] && echo "@@CONFIG"; exit 0; fi
for j in $(fail2ban-client status 2>/dev/null | sed -n 's/.*Jail list:[[:space:]]*//p' | tr ',' ' '); do
  echo "@@JAIL $j"; fail2ban-client status "$j" 2>/dev/null
done
fail2ban-client --version 2>/dev/null | head -n 1 | sed 's/^/@@VERSION /'
SH;
        $out = $ssh->run($script, 30)['out'];
        if (str_contains($out, '@@NOTINSTALLED')) {
            return ['installed' => false, 'running' => false, 'jails' => []];
        }
        if (str_contains($out, '@@STOPPED')) {
            return ['installed' => true, 'running' => false, 'configured' => str_contains($out, '@@CONFIG'), 'jails' => []];
        }
        $jails = [];
        foreach (preg_split('/^@@JAIL /m', $out) ?: [] as $chunk) {
            if (!preg_match('/^([\w.-]+)\R/', $chunk, $m)) {
                continue;
            }
            $num = static fn(string $label) => preg_match('/' . $label . ':\s*(\d+)/', $chunk, $x) ? (int) $x[1] : 0;
            $ips = preg_match('/Banned IP list:\s*(.*)$/m', $chunk, $x) ? array_values(array_filter(preg_split('/\s+/', trim($x[1])) ?: [])) : [];
            $jails[] = ['name' => $m[1], 'failed' => $num('Currently failed'), 'failed_total' => $num('Total failed'), 'banned' => $num('Currently banned'), 'banned_total' => $num('Total banned'), 'ips' => $ips];
        }
        return ['installed' => true, 'running' => true, 'configured' => true, 'jails' => $jails, 'version' => preg_match('/@@VERSION (.+)/', $out, $v) ? trim($v[1]) : null];
    }

    /** Writes a safe default (sshd jail, PF ban action, panel address ignored) and starts it. */
    public static function fail2banSetup(Ssh $ssh, array $opt, array $actor): array
    {
        $o = self::overview($ssh);
        $bantime = max(60, min(2592000, (int) ($opt['bantime'] ?? 3600)));
        $maxretry = max(2, min(50, (int) ($opt['maxretry'] ?? 5)));
        $findtime = max(60, min(86400, (int) ($opt['findtime'] ?? 600)));
        $ignore = implode(' ', array_filter(['127.0.0.1/8', '::1', $o['panel_ip']]));
        $ports = implode(',', $o['ssh_ports']);
        $conf = "# m2panel tarafından oluşturuldu\n[DEFAULT]\nbantime = $bantime\nfindtime = $findtime\nmaxretry = $maxretry\nbanaction = pf\nbanaction_allports = pf[actiontype=<allports>]\nignoreip = $ignore\n\n"
            . "[sshd]\nenabled = true\nport = $ports\nlogpath = /var/log/auth.log\nbackend = auto\n";
        $sftp = $ssh->c;
        $sftp->mkdir('/usr/local/etc/fail2ban', 0755, true);
        if ($sftp->file_exists('/usr/local/etc/fail2ban/jail.local')) {
            $ssh->run('cp -p /usr/local/etc/fail2ban/jail.local /usr/local/etc/fail2ban/jail.local.m2panel-bak-$(date +%Y%m%d%H%M%S)', 15);
        }
        $ssh->putAtomic('/usr/local/etc/fail2ban/jail.local', $conf);
        $out = $ssh->run('sysrc fail2ban_enable=YES >/dev/null; service fail2ban restart 2>&1 || service fail2ban start 2>&1; sleep 2; fail2ban-client ping 2>&1', 40)['out'];
        Audit::log('security.fail2ban_setup', $actor, null, ['bantime' => $bantime, 'maxretry' => $maxretry]);
        return ['ok' => str_contains($out, 'pong'), 'output' => trim($out), 'pf_needed' => !$o['pf']['enabled']];
    }

    public static function fail2banAction(Ssh $ssh, string $action, ?string $jail, ?string $ip, array $actor): array
    {
        $j = $jail !== null && preg_match('/^[\w.-]{1,40}$/', $jail) ? Ssh::q($jail) : null;
        if ($ip !== null && !preg_match(self::IP_RE, $ip)) {
            throw ApiError::validation('ip', 'Geçerli bir IP adresi girin.');
        }
        $cmd = match ($action) {
            'start' => 'sysrc fail2ban_enable=YES >/dev/null; service fail2ban start 2>&1',
            'stop' => 'service fail2ban stop 2>&1',
            'restart' => 'service fail2ban restart 2>&1',
            'unban' => $j && $ip ? "fail2ban-client set $j unbanip " . Ssh::q($ip) . ' 2>&1' : throw ApiError::validation('ip', 'Jail ve IP gerekli.'),
            'ban' => $j && $ip ? "fail2ban-client set $j banip " . Ssh::q($ip) . ' 2>&1' : throw ApiError::validation('ip', 'Jail ve IP gerekli.'),
            default => throw ApiError::validation('action', 'Geçersiz işlem.'),
        };
        $out = $ssh->run($cmd, 40)['out'];
        Audit::log('security.fail2ban_' . $action, $actor, trim(($jail ?? '') . ' ' . ($ip ?? '')));
        return ['output' => trim($out)];
    }

    /* ================================================================== sshguard */

    public static function sshguard(Ssh $ssh): array
    {
        $out = $ssh->run('pkg info -e sshguard 2>/dev/null && echo INSTALLED; pgrep -q sshguard && echo RUNNING; sysrc -n sshguard_enable 2>/dev/null; grep -E "^(BACKEND|FILES|THRESHOLD|BLOCK_TIME|DETECTION_TIME)=" /usr/local/etc/sshguard.conf 2>/dev/null', 20)['out'];
        $conf = [];
        foreach (preg_split('/\R/', $out) ?: [] as $l) {
            if (preg_match('/^(\w+)="?([^"]*)"?$/', $l, $m)) {
                $conf[$m[1]] = $m[2];
            }
        }
        $installed = str_contains($out, 'INSTALLED');
        return ['installed' => $installed, 'running' => str_contains($out, 'RUNNING'), 'config' => $conf,
            'blocked' => $installed ? self::tableList($ssh, 'sshguard')['items'] : []];
    }

    public static function sshguardSetup(Ssh $ssh, array $opt, array $actor): array
    {
        $o = self::overview($ssh);
        $threshold = max(10, min(200, (int) ($opt['threshold'] ?? 30)));
        $blockTime = max(60, min(86400, (int) ($opt['block_time'] ?? 1800)));
        $conf = "# m2panel tarafından oluşturuldu\nBACKEND=\"/usr/local/libexec/sshg-fw-pf\"\nFILES=\"/var/log/auth.log\"\nTHRESHOLD=$threshold\nBLOCK_TIME=$blockTime\nDETECTION_TIME=1800\n"
            . 'WHITELIST_FILE=/usr/local/etc/sshguard.whitelist' . "\n";
        $white = "127.0.0.1\n::1\n" . ($o['panel_ip'] ? $o['panel_ip'] . "\n" : '');
        if ($ssh->c->file_exists('/usr/local/etc/sshguard.conf')) {
            $ssh->run('cp -p /usr/local/etc/sshguard.conf /usr/local/etc/sshguard.conf.m2panel-bak-$(date +%Y%m%d%H%M%S)', 15);
        }
        $ssh->putAtomic('/usr/local/etc/sshguard.conf', $conf);
        $ssh->putAtomic('/usr/local/etc/sshguard.whitelist', $white);
        $out = $ssh->run('sysrc sshguard_enable=YES >/dev/null; service sshguard restart 2>&1 || service sshguard start 2>&1; sleep 1; pgrep -q sshguard && echo RUNNING', 30)['out'];
        Audit::log('security.sshguard_setup', $actor, null, ['threshold' => $threshold, 'block_time' => $blockTime]);
        return ['ok' => str_contains($out, 'RUNNING'), 'output' => trim(str_replace('RUNNING', '', $out)), 'pf_needed' => !$o['pf']['enabled']];
    }

    /* ================================================================== blacklistd */

    public static function blacklistd(Ssh $ssh): array
    {
        $out = $ssh->run('for b in blocklistd blacklistd; do [ -x /usr/sbin/$b ] && { echo "BIN $b"; break; }; done; '
            . 'pgrep -q -x "blacklistd|blocklistd" && echo RUNNING; sshd -T 2>/dev/null | grep -iE "^use(black|block)list" ; '
            . 'c=$(command -v blocklistctl || command -v blacklistctl); [ -n "$c" ] && $c dump -b 2>/dev/null | head -n 300', 20)['out'];
        $bin = preg_match('/^BIN (\S+)/m', $out, $m) ? $m[1] : null;
        $items = [];
        foreach (preg_split('/\R/', $out) ?: [] as $l) {
            if (preg_match('/^\s*([0-9a-fA-F.:]+)\/(\d+):(\d+)\s+(\d+)\/(\S+)\s+(.*)$/', $l, $x)) {
                $items[] = ['ip' => $x[1], 'port' => (int) $x[3], 'fails' => (int) $x[4], 'since' => trim($x[6])];
            }
        }
        return ['installed' => $bin !== null, 'binary' => $bin, 'running' => str_contains($out, 'RUNNING'),
            'sshd' => (bool) preg_match('/^use(black|block)list yes/im', $out), 'blocked' => $items];
    }

    /* ================================================================== removing a tool */

    /** Uninstalls a tool's package: its service is stopped and taken out of rc.conf first. */
    public static function remove(Ssh $ssh, string $key, array $actor, bool $backup, bool $autoremove): array
    {
        $t = SecurityTools::get($key) ?? throw ApiError::notFound('Bilinmeyen araç.');
        $tool = current(array_filter(self::overview($ssh)['tools'], static fn($x) => $x['key'] === $key)) ?: [];
        if ($t['kind'] !== 'pkg' || empty($tool['installed']) || empty($tool['package'])) {
            throw ApiError::validation('key', 'Bu araç paket olarak kurulu değil (FreeBSD ile gelen araçlar kaldırılamaz).');
        }
        $pre = '';
        if ($t['service']) {
            $svc = Ssh::q($t['service']);
            $enable = Ssh::q($t['service'] . '_enable');
            $pre = "echo \"== {$t['service']} servisi durduruluyor ve açılıştan çıkarılıyor\"\n"
                . "\$SUDO service $svc onestop 2>&1 || true\n\$SUDO sysrc -x $enable 2>/dev/null || true\n";
        }
        return Packages::remove($ssh, [$tool['package']], $actor, $backup, $autoremove, $pre);
    }

    /* ================================================================== logcheck */

    private const LOGCHECK_MAIL = '/var/mail/logcheck';

    /**
     * logcheck runs from its own crontab every hour and mails what it finds to the local "logcheck"
     * mailbox. The window shows that mailbox, whether every watched log is readable for the logcheck
     * user (FreeBSD's auth.log is root-only by default, so nothing ever arrives) and the schedule.
     */
    public static function logcheck(Ssh $ssh): array
    {
        $script = <<<'SH'
C=/usr/local/etc/logcheck
echo '@@CONF'; grep -E '^(REPORTLEVEL|SENDMAILTO)=' $C/logcheck.conf 2>/dev/null
echo '@@FILES'
grep -vE '^[[:space:]]*(#|$)' $C/logcheck.logfiles 2>/dev/null | while read -r f; do
  if [ -e "$f" ]; then
    r=0; env SHELL=/bin/sh su -m logcheck -c "test -r $f" 2>/dev/null && r=1
    echo "$f|1|$r|$(stat -f '%Sp|%Su:%Sg' "$f")"
  else echo "$f|0|0||"; fi
done
echo '@@CRON'; crontab -l -u logcheck 2>/dev/null | grep -vE '^[[:space:]]*(#|$)'
echo '@@CRONRUN'; pgrep -qx cron && echo 1 || echo 0
echo '@@LASTOK'; ls -t /var/db/logcheck/offset.* /var/lib/logcheck/offset.* 2>/dev/null | head -n 1 | xargs stat -f %m 2>/dev/null
echo '@@MAIL'; tail -c 600000 /var/mail/logcheck 2>/dev/null
echo; echo '@@ROOTMAIL'; tail -c 300000 /var/mail/root 2>/dev/null
SH;
        $out = $ssh->run($script, 30)['out'];
        $sec = static fn(string $n): string => preg_match('/^@@' . $n . '\R(.*?)(?=^@@[A-Z]+\R|\z)/ms', $out, $m) ? $m[1] : '';
        $conf = [];
        foreach (preg_split('/\R/', $sec('CONF')) ?: [] as $l) {
            if (preg_match('/^(\w+)="?([^"]*)"?$/', trim($l), $m)) {
                $conf[$m[1]] = $m[2];
            }
        }
        $files = [];
        foreach (preg_split('/\R/', trim($sec('FILES'))) ?: [] as $l) {
            $p = explode('|', $l);
            if (count($p) >= 5) {
                $files[] = ['path' => $p[0], 'exists' => $p[1] === '1', 'readable' => $p[2] === '1', 'mode' => $p[3], 'owner' => $p[4]];
            }
        }
        $cron = array_values(array_filter(array_map('trim', preg_split('/\R/', $sec('CRON')) ?: [])));
        $last = trim($sec('LASTOK'));
        return [
            'installed' => $ssh->run('pkg info -e logcheck 2>/dev/null && echo 1', 10)['out'] !== '',
            'level' => $conf['REPORTLEVEL'] ?? 'server',
            'mailto' => $conf['SENDMAILTO'] ?? 'logcheck',
            'files' => $files,
            'blocked' => array_values(array_filter($files, static fn($f) => $f['exists'] && !$f['readable'])),
            'cron' => $cron,
            'cron_running' => trim($sec('CRONRUN')) === '1',
            'last_ok' => ctype_digit($last) ? (int) $last : null,
            // its crontab says MAILTO=root: failed hourly runs land in root's mailbox
            'mails' => (static function (array $a, array $b): array {
                $all = [...$a, ...array_filter($b, static fn($m) => str_starts_with($m['subject'], 'Cron <logcheck@'))];
                usort($all, static fn($x, $y) => ($y['time'] ?? 0) <=> ($x['time'] ?? 0));
                return array_slice($all, 0, 20);
            })(self::mbox(Text::toUtf8($sec('MAIL'))['text']), self::mbox(Text::toUtf8($sec('ROOTMAIL'))['text'])),
        ];
    }

    /** Newest-first messages of a (tail of an) mbox file. */
    private static function mbox(string $raw): array
    {
        $msgs = [];
        foreach (preg_split('/^(?=From \S+ +\w{3} \w{3} +\d+ [\d:]+ \d{4}\s*$)/m', $raw) ?: [] as $chunk) {
            if (!str_starts_with($chunk, 'From ')) {
                continue; // the tail cut a message in half
            }
            [$head, $body] = array_pad(preg_split('/\R\R/', $chunk, 2), 2, '');
            $head = preg_replace('/\R[ \t]+/', ' ', $head); // unfold
            $h = static fn(string $k): string => preg_match('/^' . $k . ':\s*(.*)$/mi', $head, $m) ? trim($m[1]) : '';
            if (stripos($h('Content-Transfer-Encoding'), 'quoted-printable') !== false) {
                $body = quoted_printable_decode($body);
            } elseif (stripos($h('Content-Transfer-Encoding'), 'base64') !== false) {
                $body = (string) base64_decode($body);
            }
            $subject = function_exists('iconv_mime_decode') ? (string) @iconv_mime_decode($h('Subject'), ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') : $h('Subject');
            $time = strtotime($h('Date')) ?: null;
            $body = rtrim($body);
            $msgs[] = [
                'subject' => $subject ?: '(konu yok)',
                'time' => $time,
                'kind' => str_starts_with($subject, 'Cron <') ? 'cron' : (stripos($subject, 'alert') !== false ? 'alert' : 'report'),
                'lines' => substr_count($body, "\n") + 1,
                'body' => mb_strlen($body) > 40000 ? mb_substr($body, 0, 40000) . "\n… (kısaltıldı)" : $body,
            ];
        }
        return array_reverse($msgs);
    }

    /**
     * Lets the logcheck user read every log it watches: group logcheck + group read now, and the same
     * owner / mode in newsyslog.conf so the next rotation keeps it (backup of newsyslog.conf first).
     */
    public static function logcheckSetup(Ssh $ssh, array $actor): array
    {
        $script = <<<'SH'
C=/usr/local/etc/logcheck
N=/etc/newsyslog.conf
cp -p $N "$N.m2panel-bak-$(date +%Y%m%d%H%M%S)" || { echo "newsyslog.conf yedeklenemedi"; exit 1; }
for f in $(grep -vE '^[[:space:]]*(#|$)' $C/logcheck.logfiles 2>/dev/null); do
  [ -e "$f" ] || continue
  env SHELL=/bin/sh su -m logcheck -c "test -r $f" 2>/dev/null && { echo "== $f zaten okunabiliyor"; continue; }
  chgrp logcheck "$f" && chmod g+r "$f" && echo "== $f: grup logcheck, grup okuma izni verildi"
  # rotation must keep it: owner root:logcheck and a group-readable mode in its newsyslog line
  awk -v f="$f" '
    function gr(m,  g) { g = substr(m, 2, 1) + 0; if (g < 4) g += 4; return substr(m, 1, 1) g substr(m, 3) }
    $1 == f && $2 ~ /:/ && $3 ~ /^[0-7]+$/ { $2 = "root:logcheck"; $3 = gr($3); hit = 1 }
    $1 == f && $2 ~ /^[0-7]+$/ { $2 = "root:logcheck\t" gr($2); hit = 1 }
    { print }
    END { if (!hit) print "@@NOENTRY" > "/dev/stderr" }' $N > $N.m2tmp 2> $N.m2err
  if grep -q NOENTRY $N.m2err; then echo "   (newsyslog.conf içinde $f satırı yok; döndürmede izin değişmez)"; else cat $N.m2tmp > $N && echo "   newsyslog.conf güncellendi (döndürmeden sonra da okunabilir kalır)"; fi
  rm -f $N.m2tmp $N.m2err
done
newsyslog -n >/dev/null 2>$N.m2chk; if grep -qiE "malformed|syntax|error|bad " $N.m2chk; then echo "newsyslog.conf hatalı görünüyor, yedek geri yükleniyor:"; cat $N.m2chk; cp -p "$(ls -t $N.m2panel-bak-* | head -n 1)" $N; fi; rm -f $N.m2chk
SH;
        $out = trim($ssh->run($script, 40)['out']);
        Audit::log('security.logcheck_setup', $actor);
        return ['output' => $out] + self::logcheck($ssh);
    }

    /** Runs logcheck right now in test mode (-t: the hourly run will still report these lines). */
    public static function logcheckRun(Ssh $ssh): array
    {
        $out = $ssh->run('env SHELL=/bin/sh su -m logcheck -c "/usr/bin/nice -n 10 /usr/local/sbin/logcheck -o -t" 2>&1 | head -c 400000; echo; echo "@@RC $?"', 240)['out'];
        $out = Text::toUtf8($out)['text'];
        $out = trim(preg_replace('/@@RC \d+\s*$/', '', $out));
        return ['output' => $out];
    }

    public static function logcheckClear(Ssh $ssh, array $actor): void
    {
        $ssh->run(': > ' . self::LOGCHECK_MAIL . ' 2>/dev/null; true', 15);
        Audit::log('security.logcheck_clear', $actor);
    }

    /* ================================================================== scans */

    public static function scan(Ssh $ssh, string $tool, array $actor): array
    {
        $body = match ($tool) {
            'pkgaudit' => "echo \"@@STEP pkg-audit\"\npkg audit -F 2>&1; c=\$?\necho \"== çıkış kodu \$c (0: açık yok, 1: açık bulundu)\"\n[ \$c -le 1 ] && echo \"@@OK pkg-audit\" || { echo \"@@FAIL pkg-audit \$c\"; exit \$c; }\n",
            'rkhunter' => "echo \"@@STEP rkhunter\"\nrkhunter --update --nocolors >/dev/null 2>&1; rkhunter --check --sk --nocolors --rwo 2>&1; echo \"== bitti (uyarılar yukarıda; boşsa sorun bulunmadı)\"\necho \"@@OK rkhunter\"\n",
            'chkrootkit' => "echo \"@@STEP chkrootkit\"\nchkrootkit -q 2>&1; echo \"== bitti (“INFECTED” satırı yoksa temiz)\"\necho \"@@OK chkrootkit\"\n",
            'lynis' => "echo \"@@STEP lynis\"\nlynis audit system --quick --no-colors 2>&1 | grep -E 'Hardening index|Warnings|Suggestions|^\\s+[!*-]|WARNING|Tests performed' | head -n 300\necho \"@@OK lynis\"\n",
            'clamav' => "echo \"@@STEP clamav\"\nfreshclam --quiet 2>&1; clamscan -r -i --no-summary " . Ssh::q(Profile::get('root', Servers::profile($ssh->server))) . " /tmp /var/tmp 2>&1 | head -n 300; echo \"== bitti\"\necho \"@@OK clamav\"\n",
            'aide' => "echo \"@@STEP aide\"\nmkdir -p /var/db/aide/databases\nif [ ! -f /var/db/aide/databases/aide.db ]; then echo \"== İlk çalıştırma: dosyaların parmak izi alınıyor (sonraki taramalar değişiklikleri gösterir)…\"; aide --init 2>&1 | tail -n 20; [ -f /var/db/aide/databases/aide.db.new ] && mv /var/db/aide/databases/aide.db.new /var/db/aide/databases/aide.db; else aide --check 2>&1 | head -n 400; fi\necho \"@@OK aide\"\n",
            'nmap' => "echo \"@@STEP nmap\"\necho \"== Sunucuda dinleyen TCP portları ve servisler:\"\nnmap -sT -sV --open -Pn -p- --max-retries 1 -T4 127.0.0.1 2>&1 | grep -vE '^(Starting|Host is up|Nmap done|Service detection)'\necho \"== Dışarıya açık olmaması gerekenler: 3306 (MySQL), db/P2P portları. Güvenlik duvarı bunları kapatır.\"\necho \"@@OK nmap\"\n",
            'ssh-audit' => "echo \"@@STEP ssh-audit\"\nssh-audit -n -l warn 127.0.0.1 2>&1 | head -n 200\necho \"@@OK ssh-audit\"\n",
            default => throw ApiError::validation('tool', 'Geçersiz tarama.'),
        };
        $job = Build::runJob($ssh, $body, 'scan', ['steps' => [$tool === 'pkgaudit' ? 'pkg-audit' : $tool], 'tool' => $tool]);
        Audit::log('security.scan', $actor, $tool);
        return $job;
    }

    /* ================================================================== generic tool window */

    public static function tool(Ssh $ssh, string $key): array
    {
        $t = SecurityTools::get($key) ?? throw ApiError::notFound('Bilinmeyen araç.');
        $o = self::overview($ssh);
        $state = current(array_filter($o['tools'], static fn($x) => $x['key'] === $key)) ?: [];
        $files = [];
        if ($t['config']) {
            $q = implode(' ', array_map([Ssh::class, 'q'], $t['config']));
            foreach (preg_split('/\R/', trim($ssh->run("for f in $q; do if [ -f \"\$f\" ]; then printf '%s\\t%s\\t%s\\n' \"\$f\" \"\$(stat -f %z \"\$f\")\" \"\$(stat -f %m \"\$f\")\"; else printf '%s\\t-\\t-\\n' \"\$f\"; fi; done", 20)['out'])) ?: [] as $l) {
                $x = explode("\t", $l);
                if (count($x) === 3) {
                    $files[] = ['path' => $x[0], 'exists' => $x[1] !== '-', 'size' => $x[1] !== '-' ? (int) $x[1] : null, 'mtime' => $x[2] !== '-' ? (int) $x[2] : null];
                }
            }
        }
        $status = null;
        if ($t['service'] && ($state['installed'] ?? false)) {
            $status = trim($ssh->run('service ' . Ssh::q($t['service']) . ' onestatus 2>&1 | head -n 5', 20)['out']);
        }
        $if = $o['interface'] ?: 'em0';
        $cmds = array_map(static fn($c) => ['label' => $c[0], 'cmd' => str_replace('{if}', $if, $c[1])], $t['cmds']);
        return $state + ['files' => $files, 'status_text' => $status, 'cmds' => $cmds, 'note' => $t['note'], 'docs' => $t['docs']];
    }

    public static function service(Ssh $ssh, string $key, string $action, array $actor): array
    {
        $t = SecurityTools::get($key) ?? throw ApiError::notFound('Bilinmeyen araç.');
        if (!$t['service']) {
            throw ApiError::validation('key', 'Bu araç bir servis değil.');
        }
        if ($key === 'ipfw' && in_array($action, ['start', 'enable'], true)) {
            $pfOn = str_contains($ssh->run('pfctl -s info 2>/dev/null | head -n 1', 10)['out'], 'Enabled');
            if ($pfOn) {
                throw new ApiError('PF güvenlik duvarı açıkken IPFW başlatılamaz (kurallar çakışır, kilitlenme riski).', 409, 'ipfw_pf_conflict');
            }
            throw new ApiError('IPFW varsayılan olarak tüm trafiği keser; kural yazılmadan başlatmak sunucuyu kilitler. Güvenlik duvarı için PF penceresini kullanın.', 409, 'ipfw_unsafe');
        }
        $n = Ssh::q($t['service']);
        $cmd = match ($action) {
            'start' => "service $n onestart 2>&1",
            'stop' => "service $n onestop 2>&1",
            'restart' => "service $n onerestart 2>&1",
            'enable' => "sysrc " . str_replace("-", "_", $t["service"]) . "_enable=YES 2>&1 && service $n onestart 2>&1",
            'disable' => "sysrc " . str_replace("-", "_", $t["service"]) . "_enable=NO 2>&1; service $n onestop 2>&1",
            default => throw ApiError::validation('action', 'Geçersiz işlem.'),
        };
        // first-time settings the package left out (no interface, no config file…)
        $setup = in_array($action, ['start', 'restart', 'enable'], true) && empty($t['custom'])
            ? SecurityTools::setup($key, (string) (self::overview($ssh)['interface'] ?? '')) : '';
        $out = $ssh->run($setup . $cmd . '; sleep 1; service ' . $n . ' onestatus 2>&1 | head -n 3', 90)['out'];
        Audit::log('security.service_' . $action, $actor, $key);
        return ['output' => Text::toUtf8(trim($out))['text']];
    }

    /* ================================================================== helpers */

    private static function parsePf(array $lines): array
    {
        $pf = ['loaded' => true, 'enabled' => false, 'rules' => 0, 'states' => 0, 'tables' => [], 'counters' => [], 'pending' => null, 'boot' => false, 'managed' => false];
        foreach ($lines as $l) {
            if (str_contains($l, 'not-loaded')) {
                $pf['loaded'] = false;
            } elseif (preg_match('/^Status:\s*(Enabled|Disabled)/', $l, $m)) {
                $pf['enabled'] = $m[1] === 'Enabled';
            } elseif (preg_match('/^rules (\d+)/', $l, $m)) {
                $pf['rules'] = (int) $m[1];
            } elseif (preg_match('/^states (\d+)/', $l, $m)) {
                $pf['states'] = max(0, (int) $m[1]);
            } elseif (preg_match('/^table (\S+) (\d+)/', $l, $m)) {
                $pf['tables'][] = ['name' => $m[1], 'count' => (int) $m[2]];
            } elseif (preg_match('/^counter (\S+) (\d+)/', $l, $m)) {
                $pf['counters'][$m[1]] = (int) $m[2];
            } elseif (preg_match('/^pending (\d+)/', $l, $m)) {
                $pf['pending'] = (int) $m[1];
            } elseif (preg_match('/^enable (\S+)/', $l, $m)) {
                $pf['boot'] = strtoupper($m[1]) === 'YES';
            } elseif ($l === 'm2conf yes') {
                $pf['managed'] = true;
            }
        }
        return $pf;
    }

    private static function sections(string $out): array
    {
        $sec = [];
        $cur = null;
        foreach (preg_split('/\R/', $out) ?: [] as $line) {
            if (preg_match('/^@@@([A-Z]+)$/', trim($line), $m)) {
                $cur = $m[1];
                $sec[$cur] = [];
            } elseif ($cur !== null && trim($line) !== '') {
                $sec[$cur][] = trim($line);
            }
        }
        return $sec;
    }
}
