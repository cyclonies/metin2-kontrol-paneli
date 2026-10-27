<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

namespace M2;

/**
 * Catalog of protection tools for FreeBSD game servers. Every port origin was checked against the
 * FreeBSD ports tree. Tools are detected on the server by origin (so flavoured package names like
 * py38-fail2ban match) and each installed one gets its own window in the panel:
 * PF / fail2ban / sshguard / blacklistd have dedicated windows, all others a generic one with
 * service control, config files and ready commands.
 *
 * Fields: name, cat, kind (base|pkg), origin, desc, docs, m2 (recommended for game servers),
 * service (rc.d name), config (files), cmds ([label, command]), scan (has a scan job),
 * special (dedicated window), heavy (needs a lot of RAM/CPU), note (warning).
 */
final class SecurityTools
{
    public const CATEGORIES = [
        'firewall' => 'Güvenlik duvarı',
        'brute' => 'Saldırı ve kaba kuvvet engelleme',
        'traffic' => 'DDoS ve trafik izleme',
        'ids' => 'Ağ saldırı tespiti (IDS / IPS)',
        'hids' => 'Sunucu bütünlüğü (HIDS)',
        'audit' => 'Tarama ve denetim',
        'access' => 'Erişim güvenliği',
        'monitor' => 'Log ve servis izleme',
    ];

    public const TOOLS = [
        /* ---------------- firewall ---------------- */
        'pf' => ['name' => 'PF güvenlik duvarı', 'cat' => 'firewall', 'kind' => 'base', 'origin' => null, 'special' => 'pf', 'm2' => true,
            'desc' => 'FreeBSD’nin yerleşik güvenlik duvarı. Yalnızca SSH ve oyun portlarını açar, veritabanını dışarı kapatır, IP başına bağlantı / hız sınırıyla flood saldırılarını keser. Diğer araçların engelleri buradan uygulanır.',
            'docs' => 'https://docs.freebsd.org/en/books/handbook/firewalls/#firewalls-pf'],
        'ipfw' => ['name' => 'IPFW', 'cat' => 'firewall', 'kind' => 'base', 'origin' => null, 'service' => 'ipfw',
            'desc' => 'FreeBSD’nin diğer yerleşik güvenlik duvarı (dummynet ile bant genişliği sınırlama). PF ile aynı anda kullanmayın.',
            'docs' => 'https://docs.freebsd.org/en/books/handbook/firewalls/#firewalls-ipfw', 'note' => 'PF açıkken IPFW’yi etkinleştirmeyin; kurallar çakışır.',
            'cmds' => [['Kuralları listele', 'ipfw list'], ['Sayaçlar', 'ipfw -a list']]],

        /* ---------------- brute force / IPS ---------------- */
        'sshguard' => ['name' => 'SSHGuard', 'cat' => 'brute', 'kind' => 'pkg', 'origin' => 'security/sshguard', 'special' => 'sshguard', 'service' => 'sshguard', 'm2' => true,
            'desc' => 'SSH (ve diğer servislerin) loglarını izler, şifre deneyen IP’leri PF tablosuna ekleyip engeller. Hafif ve ayarsız çalışır.',
            'docs' => 'https://www.sshguard.net/docs/', 'config' => ['/usr/local/etc/sshguard.conf']],
        'fail2ban' => ['name' => 'Fail2ban', 'cat' => 'brute', 'kind' => 'pkg', 'origin' => 'security/py-fail2ban', 'special' => 'fail2ban', 'service' => 'fail2ban', 'm2' => true,
            'desc' => 'Log dosyalarında başarısız girişleri sayar, sınırı aşan IP’leri belirli süre yasaklar. Jail (kural) bazında ayrıntılı ayar.',
            'docs' => 'https://github.com/fail2ban/fail2ban/wiki', 'config' => ['/usr/local/etc/fail2ban/jail.local']],
        'blacklistd' => ['name' => 'blacklistd / blocklistd', 'cat' => 'brute', 'kind' => 'base', 'origin' => null, 'special' => 'blacklistd', 'service' => 'blacklistd',
            'desc' => 'FreeBSD’nin yerleşik engelleyicisi; sshd başarısız girişleri doğrudan bildirir (log okumaz). PF ile çalışır.',
            'docs' => 'https://docs.freebsd.org/en/books/handbook/firewalls/#firewalls-blacklistd'],
        'crowdsec' => ['name' => 'CrowdSec', 'cat' => 'brute', 'kind' => 'pkg', 'origin' => 'security/crowdsec', 'service' => 'crowdsec', 'm2' => true,
            'desc' => 'Modern, topluluk destekli saldırı tespit motoru: loglardan saldırı kalıplarını bulur, dünya genelinde paylaşılan kötü IP listelerini kullanır. Engellemeyi “firewall bouncer” yapar.',
            'docs' => 'https://docs.crowdsec.net/docs/getting_started/install_crowdsec_freebsd', 'config' => ['/usr/local/etc/crowdsec/config.yaml', '/usr/local/etc/crowdsec/acquis.yaml'],
            'cmds' => [['Kararlar (engellenenler)', 'cscli decisions list'], ['Uyarılar', 'cscli alerts list'], ['Ölçümler', 'cscli metrics'], ['Yüklü senaryolar', 'cscli collections list'], ['FreeBSD koleksiyonu kur', 'cscli collections install crowdsecurity/freebsd crowdsecurity/sshd']]],
        'crowdsec-bouncer' => ['name' => 'CrowdSec PF bouncer', 'cat' => 'brute', 'kind' => 'pkg', 'origin' => 'security/crowdsec-firewall-bouncer', 'service' => 'crowdsec_firewall',
            'desc' => 'CrowdSec’in verdiği engelleme kararlarını PF tablolarına (crowdsec-blacklists) uygular. CrowdSec ile birlikte kurulur.',
            'docs' => 'https://docs.crowdsec.net/blog/crowdsec_firewall_freebsd', 'config' => ['/usr/local/etc/crowdsec/bouncers/crowdsec-firewall-bouncer.yaml'],
            'note' => 'PF kurallarına crowdsec-blacklists tablosu ve engel satırı eklenmelidir.',
            'cmds' => [['Bouncer listesi', 'cscli bouncers list'], ['PF tablosu', 'pfctl -t crowdsec-blacklists -T show | head -n 50']]],
        'bruteblock' => ['name' => 'bruteblock', 'cat' => 'brute', 'kind' => 'pkg', 'origin' => 'security/bruteblock',
            'desc' => 'IPFW tabanlı basit kaba kuvvet engelleyici (syslog’dan okur). IPFW kullananlar için.', 'docs' => 'https://www.freshports.org/security/bruteblock/'],

        /* ---------------- traffic / DDoS ---------------- */
        'iftop' => ['name' => 'iftop', 'cat' => 'traffic', 'kind' => 'pkg', 'origin' => 'net-mgmt/iftop', 'm2' => true,
            'desc' => 'Hangi IP ile ne kadar trafik olduğunu canlı gösterir; flood’u başlatan adresi bulmanın en hızlı yolu.', 'docs' => 'https://www.ex-parrot.com/pdw/iftop/',
            'cmds' => [['Canlı trafik (IP bazında)', 'iftop -nNP -i {if}'], ['Yalnızca oyun portları', 'iftop -nNP -i {if} -f "tcp portrange 11000-30000"']]],
        'nload' => ['name' => 'nload', 'cat' => 'traffic', 'kind' => 'pkg', 'origin' => 'net/nload',
            'desc' => 'Arayüzün gelen / giden bant genişliğini grafikle gösterir.', 'docs' => 'https://www.freshports.org/net/nload/', 'cmds' => [['Canlı bant genişliği', 'nload {if}']]],
        'bmon' => ['name' => 'bmon', 'cat' => 'traffic', 'kind' => 'pkg', 'origin' => 'net/bmon',
            'desc' => 'Ağ arayüzlerinin bant genişliği ve paket sayılarını izler.', 'docs' => 'https://github.com/tgraf/bmon', 'cmds' => [['Arayüz izleme', 'bmon']]],
        'vnstat' => ['name' => 'vnStat', 'cat' => 'traffic', 'kind' => 'pkg', 'origin' => 'net/vnstat', 'service' => 'vnstat',
            'desc' => 'Günlük / aylık trafik istatistiklerini kaydeder; ani artışlar saldırı işaretidir.', 'docs' => 'https://humdi.net/vnstat/',
            'cmds' => [['Özet', 'vnstat'], ['Saatlik', 'vnstat -h'], ['Canlı', 'vnstat -l -i {if}']]],
        'trafshow' => ['name' => 'trafshow', 'cat' => 'traffic', 'kind' => 'pkg', 'origin' => 'net/trafshow',
            'desc' => 'Bağlantı bazında anlık trafik tablosu.', 'docs' => 'https://www.freshports.org/net/trafshow/', 'cmds' => [['Bağlantılar', 'trafshow -n -i {if}']]],
        'ntopng' => ['name' => 'ntopng', 'cat' => 'traffic', 'kind' => 'pkg', 'origin' => 'net/ntopng', 'service' => 'ntopng', 'heavy' => true,
            'desc' => 'Web arayüzlü ayrıntılı trafik analizi (port 3000). Çok bellek kullanır.', 'docs' => 'https://www.ntop.org/guides/ntopng/'],
        'tcpdump' => ['name' => 'tcpdump', 'cat' => 'traffic', 'kind' => 'base', 'origin' => null,
            'desc' => 'Paket yakalama (FreeBSD ile gelir). Saldırının türünü (SYN flood, UDP flood) görmek için.', 'docs' => 'https://man.freebsd.org/cgi/man.cgi?query=tcpdump',
            'cmds' => [['SYN paketleri (flood kontrolü)', 'tcpdump -ni {if} "tcp[tcpflags] & tcp-syn != 0 and tcp[tcpflags] & tcp-ack == 0" -c 200'], ['UDP trafiği', 'tcpdump -ni {if} udp -c 200']]],

        /* ---------------- IDS / IPS ---------------- */
        'suricata' => ['name' => 'Suricata', 'cat' => 'ids', 'kind' => 'pkg', 'origin' => 'security/suricata', 'service' => 'suricata', 'heavy' => true,
            'desc' => 'Yüksek performanslı ağ saldırı tespit / önleme sistemi (IDS/IPS); bilinen saldırı imzalarını ağ trafiğinde arar.',
            'docs' => 'https://docs.suricata.io/', 'config' => ['/usr/local/etc/suricata/suricata.yaml'], 'cmds' => [['Son uyarılar', 'tail -n 50 /var/log/suricata/fast.log'], ['Kuralları güncelle', 'suricata-update']]],
        'snort3' => ['name' => 'Snort 3', 'cat' => 'ids', 'kind' => 'pkg', 'origin' => 'security/snort3', 'service' => 'snort', 'heavy' => true,
            'desc' => 'Köklü ağ saldırı tespit sistemi (imza tabanlı).', 'docs' => 'https://www.snort.org/documents'],
        'zeek' => ['name' => 'Zeek', 'cat' => 'ids', 'kind' => 'pkg', 'origin' => 'security/zeek', 'heavy' => true,
            'desc' => 'Ağ trafiğini ayrıntılı kayda geçiren güvenlik izleme platformu (eski adı Bro).', 'docs' => 'https://docs.zeek.org/', 'cmds' => [['Durum', 'zeekctl status']]],

        /* ---------------- HIDS / integrity ---------------- */
        'ossec' => ['name' => 'OSSEC HIDS', 'cat' => 'hids', 'kind' => 'pkg', 'origin' => 'security/ossec-hids-local', 'service' => 'ossec-hids',
            'desc' => 'Sunucu tabanlı saldırı tespiti: log analizi, dosya bütünlüğü, rootkit tespiti ve anında uyarı.', 'docs' => 'https://www.ossec.net/docs/',
            'config' => ['/usr/local/ossec-hids/etc/ossec.conf'], 'cmds' => [['Uyarılar', 'tail -n 60 /usr/local/ossec-hids/logs/alerts/alerts.log']]],
        'wazuh-agent' => ['name' => 'Wazuh agent', 'cat' => 'hids', 'kind' => 'pkg', 'origin' => 'security/wazuh-agent', 'service' => 'wazuh-agent',
            'desc' => 'OSSEC’in devamı; bir Wazuh yöneticisine bağlanarak dosya bütünlüğü, rootkit ve güvenlik açığı izlemesi yapar.', 'docs' => 'https://documentation.wazuh.com/',
            'config' => ['/var/ossec/etc/ossec.conf'], 'note' => 'Çalışması için ayrı bir Wazuh yönetici sunucusu gerekir.'],
        'aide' => ['name' => 'AIDE', 'cat' => 'hids', 'kind' => 'pkg', 'origin' => 'security/aide', 'scan' => true, 'm2' => true,
            'desc' => 'Dosya bütünlüğü denetimi: sistem ve oyun dosyalarının parmak izini alır, sonradan değişen / eklenen dosyaları bildirir (arka kapı tespiti).',
            'docs' => 'https://aide.github.io/', 'config' => ['/usr/local/etc/aide.conf']],
        'samhain' => ['name' => 'Samhain', 'cat' => 'hids', 'kind' => 'pkg', 'origin' => 'security/samhain', 'service' => 'samhain',
            'desc' => 'Dosya bütünlüğü ve gizli süreç tespiti yapan HIDS.', 'docs' => 'https://www.la-samhna.de/samhain/'],
        'tripwire' => ['name' => 'Tripwire', 'cat' => 'hids', 'kind' => 'pkg', 'origin' => 'security/tripwire',
            'desc' => 'Klasik dosya bütünlüğü denetleyicisi.', 'docs' => 'https://github.com/Tripwire/tripwire-open-source'],

        /* ---------------- audit / scanning ---------------- */
        'pkgaudit' => ['name' => 'pkg audit', 'cat' => 'audit', 'kind' => 'base', 'origin' => null, 'scan' => true, 'm2' => true,
            'desc' => 'Kurulu paketleri FreeBSD güvenlik açığı veritabanıyla (VuXML) karşılaştırır.', 'docs' => 'https://man.freebsd.org/cgi/man.cgi?query=pkg-audit'],
        'lynis' => ['name' => 'Lynis', 'cat' => 'audit', 'kind' => 'pkg', 'origin' => 'security/lynis', 'scan' => true, 'm2' => true,
            'desc' => 'Sistemi baştan sona denetler, sertleştirme puanı ve öneri listesi verir.', 'docs' => 'https://cisofy.com/lynis/'],
        'rkhunter' => ['name' => 'Rootkit Hunter', 'cat' => 'audit', 'kind' => 'pkg', 'origin' => 'security/rkhunter', 'scan' => true,
            'desc' => 'Arka kapı, rootkit ve şüpheli dosya değişikliklerini tarar.', 'docs' => 'https://rkhunter.sourceforge.net/'],
        'chkrootkit' => ['name' => 'chkrootkit', 'cat' => 'audit', 'kind' => 'pkg', 'origin' => 'security/chkrootkit', 'scan' => true,
            'desc' => 'Bilinen rootkit izlerini arar.', 'docs' => 'http://www.chkrootkit.org/'],
        'clamav' => ['name' => 'ClamAV', 'cat' => 'audit', 'kind' => 'pkg', 'origin' => 'security/clamav', 'scan' => true, 'service' => 'clamav_clamd', 'heavy' => true,
            'desc' => 'Yüklenen dosyalarda zararlı yazılım arar (bellek kullanımı yüksektir).', 'docs' => 'https://www.clamav.net/'],
        'nmap' => ['name' => 'Nmap', 'cat' => 'audit', 'kind' => 'pkg', 'origin' => 'security/nmap', 'scan' => true, 'm2' => true,
            'desc' => 'Sunucuda dinleyen portları ve servis sürümlerini listeler: unutulmuş açık port (ör. 3306) var mı görün.', 'docs' => 'https://nmap.org/book/man.html'],
        'ssh-audit' => ['name' => 'ssh-audit', 'cat' => 'audit', 'kind' => 'pkg', 'origin' => 'security/py-ssh-audit', 'scan' => true,
            'desc' => 'SSH sunucusunun şifreleme ayarlarını denetler, zayıf algoritmaları gösterir.', 'docs' => 'https://github.com/jtesta/ssh-audit'],

        /* ---------------- access ---------------- */
        'google-auth' => ['name' => 'Google Authenticator (SSH 2FA)', 'cat' => 'access', 'kind' => 'pkg', 'origin' => 'security/pam_google_authenticator',
            'desc' => 'SSH girişine telefon kodu (TOTP) ekler: şifre çalınsa bile giriş yapılamaz.', 'docs' => 'https://github.com/google/google-authenticator-libpam',
            'note' => 'sshd ve PAM ayarı gerektirir; yanlış ayar SSH’yi kilitleyebilir. Panelin bağlantısı için ayrı kullanıcı / anahtar kullanın.',
            'cmds' => [['Kendi hesabın için kur', 'google-authenticator -t -d -f -r 3 -R 30 -w 3']]],
        'fwknop' => ['name' => 'fwknop', 'cat' => 'access', 'kind' => 'pkg', 'origin' => 'security/fwknop', 'service' => 'fwknopd',
            'desc' => 'Tek paket yetkilendirme (SPA): SSH portu kapalı kalır, yalnızca şifreli “anahtar paket” gönderen IP’ye kısa süre açılır.', 'docs' => 'https://www.cipherdyne.org/fwknop/docs/'],
        'knock' => ['name' => 'knock (port knocking)', 'cat' => 'access', 'kind' => 'pkg', 'origin' => 'security/knock', 'service' => 'knockd',
            'desc' => 'Belirli portlara sırayla “vurulduğunda” SSH’yi açan klasik port knocking.', 'docs' => 'https://github.com/jvinet/knock'],
        'wireguard' => ['name' => 'WireGuard', 'cat' => 'access', 'kind' => 'pkg', 'origin' => 'net/wireguard-tools', 'service' => 'wireguard',
            'desc' => 'Hızlı VPN: yönetim (SSH, veritabanı) yalnızca VPN üzerinden açılır, internete kapanır.', 'docs' => 'https://www.wireguard.com/quickstart/', 'cmds' => [['Durum', 'wg show']]],
        'openvpn' => ['name' => 'OpenVPN', 'cat' => 'access', 'kind' => 'pkg', 'origin' => 'security/openvpn', 'service' => 'openvpn',
            'desc' => 'Yaygın VPN sunucusu; yönetim erişimini VPN arkasına almak için.', 'docs' => 'https://openvpn.net/community-resources/'],
        'doas' => ['name' => 'doas', 'cat' => 'access', 'kind' => 'pkg', 'origin' => 'security/doas',
            'desc' => 'sudo’nun sade alternatifi: root yerine yetkili kullanıcıyla çalışmak için.', 'docs' => 'https://man.openbsd.org/doas'],
        'sudo' => ['name' => 'sudo', 'cat' => 'access', 'kind' => 'pkg', 'origin' => 'security/sudo',
            'desc' => 'Yetkili komut çalıştırma ve kayıt.', 'docs' => 'https://www.sudo.ws/docs/'],

        /* ---------------- monitoring ---------------- */
        'monit' => ['name' => 'Monit', 'cat' => 'monitor', 'kind' => 'pkg', 'origin' => 'sysutils/monit', 'service' => 'monit', 'm2' => true,
            'desc' => 'Servisleri izler, düşeni otomatik yeniden başlatır (ör. mysql, sshd); disk / CPU sınırında uyarır.', 'docs' => 'https://mmonit.com/monit/documentation/',
            'config' => ['/usr/local/etc/monitrc'], 'cmds' => [['Durum', 'monit summary']]],
        'logwatch' => ['name' => 'Logwatch', 'cat' => 'monitor', 'kind' => 'pkg', 'origin' => 'sysutils/logwatch',
            'desc' => 'Günlük log özeti (girişler, hatalar, saldırı denemeleri).', 'docs' => 'https://sourceforge.net/projects/logwatch/', 'cmds' => [['Bugünün özeti', 'logwatch --output stdout --range today --detail med']]],
        'logcheck' => ['name' => 'logcheck', 'cat' => 'monitor', 'kind' => 'pkg', 'origin' => 'security/logcheck', 'special' => 'logcheck',
            'desc' => 'Loglarda olağan dışı satırları bulup saatlik rapor hâlinde sunar.', 'docs' => 'https://logcheck.org/',
            'config' => ['/usr/local/etc/logcheck/logcheck.conf', '/usr/local/etc/logcheck/logcheck.logfiles']],
        'arpwatch' => ['name' => 'arpwatch', 'cat' => 'monitor', 'kind' => 'pkg', 'origin' => 'net-mgmt/arpwatch', 'service' => 'arpwatch',
            'desc' => 'Ağdaki MAC / IP değişikliklerini izler (ARP sahteciliği tespiti).', 'docs' => 'https://ee.lbl.gov/'],
        'auditd' => ['name' => 'auditd (güvenlik olay kaydı)', 'cat' => 'monitor', 'kind' => 'base', 'origin' => null, 'service' => 'auditd',
            'desc' => 'FreeBSD’nin yerleşik güvenlik denetim kaydı: giriş, yetki ve dosya olaylarını kaydeder.', 'docs' => 'https://docs.freebsd.org/en/books/handbook/audit/',
            'cmds' => [['Son girişler', 'praudit -l /var/audit/current 2>/dev/null | tail -n 30']]],
    ];

    /**
     * First-time configuration a package does not do itself, run right before its service is started
     * (idempotent: an existing setting / file is left alone). Built in only: shell never comes from a
     * remote catalog. {if} = the server's network interface.
     */
    private const SETUP = [
        // without an interface the rc script starts "arpwatch -i  -f …" and it exits with its usage text
        'arpwatch' => <<<'SH'
[ -n "$(sysrc -n arpwatch_interfaces 2>/dev/null)" ] || { sysrc arpwatch_interfaces={if}; echo "== arpwatch ağ kartı: {if}"; }
d=$(sysrc -n arpwatch_dir 2>/dev/null || echo /usr/local/arpwatch); mkdir -p "$d"
# its rc script creates the data file only for "start", not for "onestart": arpwatch then exits at once
for i in $(sysrc -n arpwatch_interfaces); do [ -e "$d/arp.$i.dat" ] || { touch "$d/arp.$i.dat"; echo "== $d/arp.$i.dat oluşturuldu"; }; done
SH,
        // the package ships only monitrc.sample; monit refuses to start without monitrc
        'monit' => <<<'SH'
C=/usr/local/etc/monitrc
if [ ! -f $C ]; then
  p=$(openssl rand -hex 12 2>/dev/null || date +%s%N | sha256)
  m=$(ls /usr/local/etc/rc.d/ 2>/dev/null | grep -E '^(mysql-server|mysql)$' | head -n 1)
  {
    echo '# Kontrol Merkezi tarafından oluşturuldu (örnek: monitrc.sample)'
    echo 'set daemon 30'
    echo 'set log syslog'
    echo 'set httpd port 2812 and'
    echo '    use address localhost'
    echo '    allow localhost'
    echo "    allow admin:$p"
    echo ''
    echo 'check system $HOST'
    echo '    if loadavg (5min) > 4 then alert'
    echo '    if memory usage > 90% then alert'
    echo ''
    echo 'check filesystem kok with path /'
    echo '    if space usage > 90% then alert'
    if [ -n "$m" ]; then
      echo ''
      echo '# MySQL düşerse yeniden başlatılır'
      echo 'check process mysqld matching "mysqld"'
      echo "    start program = \"/usr/sbin/service $m start\" with timeout 120 seconds"
      echo "    stop program = \"/usr/sbin/service $m stop\""
    fi
  } > $C
  chmod 600 $C
  echo "== $C oluşturuldu (sistem yükü, bellek, disk$( [ -n "$m" ] && echo ', MySQL' ) izleniyor)"
fi
monit -t 2>&1
SH,
    ];

    /** The first-time setup shell for a tool, or '' when it needs none. */
    public static function setup(string $key, string $if): string
    {
        $sh = self::SETUP[$key] ?? '';
        return $sh === '' ? '' : str_replace('{if}', preg_match('/^[a-z][a-z0-9]{0,14}$/', $if) ? $if : 'em0', $sh) . "\n";
    }

    /** All tools: built-in, central catalog and the owner's own (via Catalog). */
    public static function all(): array
    {
        return Catalog::security()['tools'];
    }

    public static function categories(): array
    {
        return Catalog::security()['categories'];
    }

    public static function get(string $key): ?array
    {
        $t = self::all()[$key] ?? null;
        return $t ? $t + ['key' => $key, 'service' => null, 'config' => [], 'cmds' => [], 'scan' => false, 'special' => null, 'heavy' => false, 'note' => null, 'm2' => false, 'custom' => false] : null;
    }
}
