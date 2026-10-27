/*!
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
/* Hazır komut kütüphanesi — Metin2 sunucu yönetimi + FreeBSD.

   Satır biçimi: [başlık, komut, bayraklar, açıklama]

   Yol etiketleri (sorulmaz, Ayarlar → Dizin yapısı'ndan otomatik dolar):
     {{@root}}   oyun kök dizini            ör. /usr/game, /home/game
     {{@srv}}    kanal/çekirdek dizini      ör. /usr/game/srv1
     {{@auth}} {{@dbdir}}  auth ve db klasörleri (servis listesinden)
     {{@share}}  share dizini
     {{@quest}}  quest dizini
     {{@conf}}   proto/conf dizini
     {{@srcs}}   kaynak kod (Server) dizini
     {{@backup}} yedek dizini
     {{@start}} {{@stop}} {{@clear}}  başlatma / kapatma / temizlik komutu
     {{@game}} {{@db}}                 game ve db binary adları

   Değişkenler (tıklandığında sorulur): {{ad}} veya {{ad:varsayılan}}
     {{kanal}} profildeki servis listesinden seçilir, çekirdeğin tam yolunu verir

   Bayraklar: d = kritik (onay ister) · i = etkileşimli · f = sürekli çalışır (Ctrl+C)

   Not: Komut ikamesi için $(...) yerine `...` kullanıldı; hem sh hem tcsh'de çalışır. */
'use strict';

const READY_COMMANDS = [
  {
    cat: 'Sunucu kontrolü', icon: 'server', tone: 'success', items: [
      ['Sunucuyu başlat', '{{@start}}', '', 'db, auth ve tüm kanalları sırayla başlatır.'],
      ['Sunucuyu kapat', '{{@stop}}', 'd', 'Kanalları ve db’yi kayıt yaparak düzgün şekilde kapatır.'],
      ['Sunucuyu yeniden başlat', '{{@stop}} && sleep 10 && {{@start}}', 'd', 'Kapatır, 10 saniye bekler ve tekrar başlatır.'],
      ['Log ve core temizliği', '{{@clear}}', '', 'syslog, syserr, PTS ve core dosyalarını temizler.'],
      ['Tek çekirdeği başlat', 'cd {{kanal}} && ./{{@game}} &', '', 'Sadece seçilen kanal çekirdeğini başlatır.'],
      ['Tek çekirdeği kapat', 'kill -INT `cat {{kanal}}/pid`', 'd', 'Çekirdeğin pid dosyasındaki sürece kapatma sinyali gönderir.'],
      ['Auth sunucusunu yeniden başlat', 'kill -INT `cat {{@auth}}/pid`; sleep 3; cd {{@auth}} && ./{{@game}} &', 'd', 'Giriş sorunlarında yalnızca auth’u yeniden başlatır.'],
      ['DB’yi başlat', 'cd {{@dbdir}} && ./{{@db}} &', '', 'Veritabanı köprüsünü tek başına başlatır.'],
      ['Tüm kanalları zorla kapat', 'killall -9 {{@game}}', 'd', 'Kayıt yapmadan anında kapatır. Sadece donma durumunda kullanın.'],
      ['DB’yi zorla kapat', 'killall -9 {{@db}}', 'd', 'Kayıt yapmadan db sürecini öldürür.'],
      ['Çalışan game/db süreçleri', 'ps aux | grep -E "{{@game}}|{{@db}}" | grep -v grep', '', 'Hangi çekirdeklerin ayakta olduğunu gösterir.'],
      ['Dinlenen oyun portları', 'sockstat -4l | grep -E "{{@game}}|{{@db}}"', '', 'game ve db süreçlerinin dinlediği portlar.'],
      ['Port dinleniyor mu?', 'sockstat -4l | grep {{port:13010}}', '', 'Belirli bir kanal portunun açık olup olmadığını kontrol eder.'],
      ['Porttaki bağlantı sayısı', 'netstat -an -p tcp | grep ESTABLISHED | grep -c ".{{port:13010}} "', '', 'Kanala bağlı aktif TCP bağlantı sayısı.'],
    ],
  },
  {
    cat: 'Log ve hata takibi', icon: 'list', tone: 'warning', items: [
      ['syserr canlı izle', 'tail -f {{kanal}}/syserr', 'f', 'Yeni hatalar geldikçe ekrana yazar. Ctrl+C ile durur.'],
      ['syslog canlı izle', 'tail -f {{kanal}}/syslog', 'f', 'Oyun olaylarını canlı izler. Ctrl+C ile durur.'],
      ['Tüm kanalların son hataları', 'tail -n 15 {{@srv}}/*/*/syserr', '', 'Bütün çekirdeklerin syserr dosyalarının son satırları.'],
      ['Auth logu', 'tail -n 50 {{@auth}}/syslog', '', 'Giriş denemeleri ve oturum anahtarları.'],
      ['DB logu', 'tail -n 50 {{@dbdir}}/syslog', '', 'Önbellek kayıtları ve yavaş sorgular.'],
      ['Loglarda kelime ara', 'grep -rn "{{kelime:cannot find}}" {{@srv}} --include=syserr', '', 'Tüm syserr dosyalarında arama yapar.'],
      ['Log dosyası boyutları', 'find {{@srv}} -name syslog -exec du -h {} \\;', '', 'Şişen log dosyalarını tespit edin.'],
      ['Core dump dosyalarını bul', 'find {{@root}} -name "*.core" -ls', '', 'Çökme sonrası oluşan core dosyaları.'],
      ['Çökme analizi (gdb)', 'cd {{kanal}} && gdb -batch -ex "bt full" {{@game}} {{@game}}.core', '', 'Çöken çekirdeğin hata yığınını (backtrace) çıkarır.'],
      ['Sistem mesajları', 'tail -n 50 /var/log/messages', '', 'FreeBSD çekirdek ve servis mesajları.'],
    ],
  },
  {
    cat: 'Quest', icon: 'code', tone: 'primary', items: [
      ['Tüm questleri derle', 'cd /usr/home/main && python3 admin_panel.py 777', '', 'Derledikten sonra oyunda /reload q ile yükleyin.'],
      ['Tek quest derle', 'cd {{@quest}} && ./qc {{dosya:biolog.quest}}', '', 'Yalnızca belirtilen quest dosyasını derler.'],
      ['locale_list’i göster', 'cat {{@quest}}/locale_list', '', 'Derlenecek quest dosyalarının listesi.'],
      ['Quest dosyalarını listele', 'ls -la {{@quest}}', '', ''],
      ['Questlerde ara', 'grep -rn "{{kelime:pc.give_item2}}" {{@quest}} --include=*.quest', '', 'Fonksiyon veya metin geçen questleri bulur.'],
      ['Derlenmiş questleri sil', 'rm -rf {{@quest}}/object', 'd', 'Temiz derleme öncesi object klasörünü siler.'],
    ],
  },
  {
    cat: 'Proto ve veri dosyaları', icon: 'file', tone: 'info', items: [
      ['item_proto’da vnum ara', "awk -F'\\t' '$1=={{vnum:27001}}' {{@conf}}/item_proto.txt", '', 'Eşyanın proto satırını gösterir.'],
      ['mob_proto’da vnum ara', "awk -F'\\t' '$1=={{vnum:101}}' {{@conf}}/mob_proto.txt", '', 'Yaratığın proto satırını gösterir.'],
      ['Eşya adı ara', 'grep -in "{{ad:iksir}}" {{@conf}}/item_names.txt', '', 'Ada göre vnum bulur.'],
      ['Yaratık adı ara', 'grep -in "{{ad:kurt}}" {{@conf}}/mob_names.txt', '', 'Ada göre vnum bulur.'],
      ['item_proto yedeği al', 'cp {{@conf}}/item_proto.txt {{@backup}}/item_proto_`date +%F`.txt', '', 'Düzenlemeden önce tarihli yedek.'],
      ['mob_proto yedeği al', 'cp {{@conf}}/mob_proto.txt {{@backup}}/mob_proto_`date +%F`.txt', '', ''],
      ['Proto satır sayıları', 'wc -l {{@conf}}/*_proto.txt', '', 'Toplam eşya ve yaratık kaydı.'],
    ],
  },
  {
    cat: 'Veritabanı (MySQL)', icon: 'database', tone: 'info', items: [
      ['MySQL durumu', 'service mysql-server status', '', ''],
      ['MySQL’i yeniden başlat', 'service mysql-server restart', 'd', 'Oyun açıkken yapılırsa db bağlantısı kopar.'],
      ['MySQL konsolu', 'mysql -u {{kullanici:root}} -p', 'i', 'Etkileşimli SQL konsolu açar.'],
      ['Veritabanları', 'mysql -u root -p -e "SHOW DATABASES;"', 'i', ''],
      ['Aktif sorgular', 'mysql -u root -p -e "SHOW FULL PROCESSLIST;"', 'i', 'Takılan veya yavaş sorguları gösterir.'],
      ['Hesap bilgisi', 'mysql -u root -p -e "SELECT id, login, status, create_time FROM account.account WHERE login=\'{{hesap}}\';"', 'i', ''],
      ['Karakter bilgisi', 'mysql -u root -p -e "SELECT id, name, level, gold, account_id FROM player.player WHERE name=\'{{karakter}}\';"', 'i', ''],
      ['Hesabı banla', 'mysql -u root -p -e "UPDATE account.account SET status=\'BLOCK\' WHERE login=\'{{hesap}}\';"', 'di', 'Hesabın giriş yapmasını engeller.'],
      ['Banı kaldır', 'mysql -u root -p -e "UPDATE account.account SET status=\'OK\' WHERE login=\'{{hesap}}\';"', 'i', ''],
      ['GM listesi', 'mysql -u root -p -e "SELECT mAccount, mName, mAuthority FROM common.gmlist;"', 'i', ''],
      ['GM yetkisi ver', 'mysql -u root -p -e "INSERT INTO common.gmlist (mAccount, mName, mContactIP, mServerIP, mAuthority) VALUES (\'{{hesap}}\', \'{{karakter}}\', \'\', \'ALL\', \'{{yetki:IMPLEMENTOR}}\');"', 'di', 'Yetki: IMPLEMENTOR, HIGH_WIZARD, GOD, LOW_WIZARD, PLAYER.'],
      ['Tüm veritabanı yedeği', 'mysqldump -u root -p --all-databases | gzip > {{@backup}}/db_`date +%F_%H%M`.sql.gz', 'i', ''],
      ['player veritabanı yedeği', 'mysqldump -u root -p player | gzip > {{@backup}}/player_`date +%F`.sql.gz', 'i', ''],
      ['Yedekten geri yükle', 'gunzip < {{@backup}}/{{dosya:player_2026-10-13.sql.gz}} | mysql -u root -p {{veritabani:player}}', 'di', 'Mevcut verinin üzerine yazar!'],
      ['Tabloları kontrol et ve onar', 'mysqlcheck -u root -p --auto-repair --all-databases', 'di', 'Bozuk tabloları onarır; oyun kapalıyken çalıştırın.'],
    ],
  },
  {
    cat: 'Kaynak kodu derleme', icon: 'cpu', tone: 'primary', items: [
      ['game derle', 'cd {{@srcs}}/game/src && gmake -j{{is:4}}', '', ''],
      ['db derle', 'cd {{@srcs}}/db/src && gmake -j{{is:4}}', '', ''],
      ['Temiz derleme (game)', 'cd {{@srcs}}/game/src && gmake clean && gmake -j{{is:4}}', '', 'Tüm object dosyalarını silip baştan derler.'],
      ['Sadece derleme hatalarını göster', 'cd {{@srcs}}/game/src && gmake 2>&1 | grep -iE "error"', '', 'Uzun çıktıda yalnızca hata satırları.'],
      ['Derleyici sürümü', 'clang --version', '', ''],
      ['Binary bilgisi', 'file {{kanal}}/{{@game}}', '', '32/64 bit ve derleme türünü gösterir.'],
      ['Kütüphane bağımlılıkları', 'ldd {{kanal}}/{{@game}}', '', 'Eksik .so kütüphanelerini tespit eder.'],
      ['Derleme araçlarını kur', 'pkg install -y gmake gdb makedepend', '', 'root yetkisi gerekir.'],
    ],
  },
  {
    cat: 'Sistem (FreeBSD)', icon: 'monitor', tone: 'neutral', items: [
      ['FreeBSD sürümü', 'freebsd-version -ku', '', 'Çekirdek ve kullanıcı alanı sürümü.'],
      ['Sistem bilgisi', 'uname -a', '', ''],
      ['Çalışma süresi ve yük', 'uptime', '', ''],
      ['Canlı süreç izleme', 'top -SH', 'i', 'q ile çıkılır.'],
      ['Belleğe göre süreçler', 'top -b -o res | head -20', '', ''],
      ['Donanım bilgisi', 'sysctl hw.model hw.ncpu hw.physmem', '', ''],
      ['Disk kullanımı', 'df -h', '', ''],
      ['Oyun klasörü boyutları', 'du -sh {{@root}}/* | sort -h', '', ''],
      ['100 MB üzeri dosyalar', 'find {{@root}} -type f -size +100M -exec ls -lh {} \\;', '', ''],
      ['Disk G/Ç istatistiği', 'iostat -x -w 1 -c 5', '', ''],
      ['ZFS havuz durumu', 'zpool status', '', ''],
      ['ZFS veri kümeleri', 'zfs list', '', ''],
      ['Açık oturumlar', 'who', '', ''],
      ['Son girişler', 'last | head -20', '', ''],
      ['Sunucuyu yeniden başlat (reboot)', 'shutdown -r now', 'd', 'Tüm makineyi yeniden başlatır! Önce oyunu kapatın.'],
    ],
  },
  {
    cat: 'Paket ve güncelleme', icon: 'package', tone: 'warning', items: [
      ['Paket listesini güncelle', 'pkg update', '', ''],
      ['Paketleri yükselt', 'pkg upgrade', 'd', 'MySQL gibi servisleri de yükseltebilir.'],
      ['Paket ara', 'pkg search {{paket:mysql}}', '', ''],
      ['Paket kur', 'pkg install -y {{paket:gmake}}', '', ''],
      ['Kurulu paketler', 'pkg info', '', ''],
      ['Güvenlik açığı denetimi', 'pkg audit -F', '', 'Kurulu paketlerdeki bilinen açıkları listeler.'],
      ['Gereksiz paketleri temizle', 'pkg autoremove -y && pkg clean -y', '', ''],
      ['Sistem güncellemelerini indir', 'freebsd-update fetch', '', ''],
      ['Sistem güncellemelerini kur', 'freebsd-update install', 'd', 'Kurulumdan sonra yeniden başlatma gerekebilir.'],
    ],
  },
  {
    cat: 'Ağ ve güvenlik', icon: 'shield', tone: 'danger', items: [
      ['Dinlenen tüm portlar', 'sockstat -4l', '', ''],
      ['Aktif bağlantılar', 'netstat -an -p tcp | grep ESTABLISHED', '', ''],
      ['IP başına bağlantı (saldırı tespiti)', "netstat -an -p tcp | grep ESTABLISHED | awk '{print $5}' | sed 's/\\.[0-9]*$//' | sort | uniq -c | sort -rn | head -20", '', 'En çok bağlantı açan IP adresleri.'],
      ['PF kurallarını göster', 'pfctl -sr', '', ''],
      ['PF durum özeti', 'pfctl -si', '', ''],
      ['IP engelle (PF)', 'pfctl -t blacklist -T add {{ip}}', 'd', 'pf.conf içinde “blacklist” tablosu tanımlı olmalı.'],
      ['IP engelini kaldır', 'pfctl -t blacklist -T delete {{ip}}', '', ''],
      ['Engelli IP listesi', 'pfctl -t blacklist -T show', '', ''],
      ['IPFW kuralları', 'ipfw list', '', 'PF yerine IPFW kullanılıyorsa.'],
      ['Başarısız SSH girişleri', 'grep -E "Failed password|Invalid user" /var/log/auth.log | tail -20', '', ''],
      ['Ağ arayüzleri', 'ifconfig', '', ''],
      ['Bağlantı testi', 'ping -c 4 {{host:8.8.8.8}}', '', ''],
    ],
  },
  {
    cat: 'Süreç yönetimi', icon: 'activity', tone: 'primary', items: [
      ['Süreç ağacı', 'ps auxd | grep -E "{{@game}}|{{@db}}" | grep -v grep', '', ''],
      ['Süreci durdur', 'kill -INT {{pid}}', '', 'Düzgün kapatma sinyali (SIGINT).'],
      ['Süreci zorla öldür', 'kill -9 {{pid}}', 'd', ''],
      ['Süreç detayları', 'procstat {{pid}}', '', ''],
      ['Sürecin çalıştığı klasör', 'procstat -f {{pid}} | grep cwd', '', 'Hangi game sürecinin hangi çekirdek olduğunu gösterir.'],
      ['Açık dosya sayısı', 'fstat -u `whoami` | wc -l', '', 'Dosya tanıtıcı sınırına yaklaşılıyor mu?'],
      ['Kaynak limitleri', 'ulimit -a', '', 'sh içindir; tcsh kullanıyorsanız: limit'],
    ],
  },
  {
    cat: 'Yedekleme', icon: 'archive', tone: 'success', items: [
      ['Oyun dosyalarını arşivle', 'tar -czf {{@backup}}/oyun_`date +%F`.tar.gz {{@srv}} {{@share}}', '', 'Kanal ve share klasörlerinin tarihli arşivi.'],
      ['Yedekleri listele', 'ls -lh {{@backup}}', '', ''],
      ['Yedek bütünlüğünü kontrol et', 'gzip -t {{@backup}}/{{dosya:backup_2026-10-13.tar.gz}} && echo "Arşiv sağlam"', '', ''],
      ['Eski yedekleri sil', 'find {{@backup}} -type f -mtime +{{gun:7}} -delete', 'd', 'Belirtilen günden eski yedekleri kalıcı olarak siler.'],
      ['Yedeği uzak sunucuya gönder', 'scp {{@backup}}/{{dosya}} {{kullanici:root}}@{{host}}:/backup/', 'i', ''],
    ],
  },
  {
    cat: 'Zamanlanmış görevler (cron)', icon: 'clock', tone: 'info', items: [
      ['Cron görevlerini listele', 'crontab -l', '', ''],
      ['Cron görevlerini düzenle', 'crontab -e', 'i', 'Varsayılan editörde açılır.'],
      ['Her gece 04:00 arşiv yedeği', '(crontab -l; echo "0 4 * * * tar -czf {{@backup}}/oyun_gece.tar.gz {{@srv}} {{@share}}") | crontab -', 'd', 'Mevcut görevlere otomatik yedek ekler.'],
      ['Her gün 06:00 temizlik', '(crontab -l; echo "0 6 * * * {{@clear}}") | crontab -', 'd', ''],
      ['Cron logu', 'tail -n 30 /var/log/cron', '', ''],
    ],
  },
  {
    cat: 'Dosya ve izinler', icon: 'folder', tone: 'warning', items: [
      ['Çalıştırma izni ver', 'chmod +x {{@srv}}/*/{{@game}} {{@srv}}/*/*/{{@game}} {{@dbdir}}/{{@db}}', '', '“Permission denied” hatasında.'],
      ['Sahipliği düzelt', 'chown -R {{kullanici:metin2}}:{{kullanici:metin2}} {{@root}}', '', 'root yetkisi gerekir.'],
      ['Dosya ara', 'find {{@root}} -name "{{ad:CONFIG}}"', '', ''],
      ['Son değişen dosyalar', 'find {{@root}} -type f -mmin -{{dakika:60}} -ls', '', ''],
      ['Arşiv aç', 'tar -xzf {{dosya}} -C {{hedef:.}}', '', ''],
      ['Klasörü sıkıştır', 'tar -czf {{arsiv:arsiv.tar.gz}} {{klasor}}', '', ''],
      ['Dosya sil', 'rm -f {{dosya}}', 'd', ''],
    ],
  },
  {
    cat: 'Dizin yapısını bulma', icon: 'search', tone: 'neutral', items: [
      ['CONFIG dosyalarını bul', 'find / -name CONFIG -path "*core*" 2>/dev/null', '', 'Kanal çekirdeklerinin nerede olduğunu gösterir.'],
      ['game binary’lerini bul', 'find / -type f -name "{{@game}}" -perm -u+x 2>/dev/null', '', ''],
      ['start.sh dosyalarını bul', 'find / -name "start*.sh" -not -path "/proc/*" 2>/dev/null', '', 'Başlatma betiğinin yerini bulur.'],
      ['Çalışan game’lerin klasörleri', 'pgrep {{@game}} | xargs -n1 procstat -f | grep cwd', '', 'Açık olan her çekirdeğin hangi klasörde çalıştığı.'],
    ],
  },
];

/* Değişken adları için okunur etiketler */
const VAR_LABELS = {
  kanal: 'Kanal / çekirdek',
  port: 'Port',
  dosya: 'Dosya',
  kelime: 'Aranacak ifade',
  vnum: 'Vnum',
  ad: 'Ad',
  kullanici: 'Kullanıcı',
  hesap: 'Hesap adı (login)',
  karakter: 'Karakter adı',
  yetki: 'GM yetkisi',
  veritabani: 'Veritabanı',
  is: 'Paralel iş sayısı (-j)',
  paket: 'Paket adı',
  ip: 'IP adresi',
  host: 'Sunucu / IP',
  pid: 'PID',
  gun: 'Gün',
  dakika: 'Dakika',
  hedef: 'Hedef klasör',
  arsiv: 'Arşiv adı',
  klasor: 'Klasör',
};
