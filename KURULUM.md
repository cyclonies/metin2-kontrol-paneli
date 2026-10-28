# Kontrol Merkezi · Kurulum ve kullanım

## 1. Kurulum (Laragon)

1. Laragon’da **Start All** ile Apache ve MySQL’i başlatın.
2. Tarayıcıda `http://localhost/ftp/` adresini açın. Kurulum sihirbazı otomatik açılır:
   - **Gereksinimler** kontrol edilir.
   - **Veritabanı:** Laragon MySQL’i otomatik bulunur. `m2control` veritabanı hazır; “Panel için ayrı MySQL kullanıcısı oluştur” seçili kalsın (güçlü rastgele şifreli `m2control` kullanıcısı oluşturulur, yalnızca bu veritabanına yetkilidir).
   - **Yönetici** hesabını oluşturun.
   - **Oyun sunucusu** (isteğe bağlı): FreeBSD IP, SSH portu, kullanıcı ve şifre/anahtar girin → “Bağlan ve test et”. Panel oyun klasörlerini otomatik bulur.
   - **Tamamla:** sihirbaz kilitlenir, panele girersiniz.

Kurulum bilgileri `app/config.local.php` dosyasına yazılır. Yeniden kurmak için `storage/installed.lock` dosyasını silin.

## 2. Canlı terminal

Terminal tamamen web sitenizin PHP’si üzerinden çalışır: ek program, `.bat`, servis veya ek port **gerekmez**.
Tarayıcı tek bir uzun süreli istekle ekran çıktısını alır, tuşlar küçük isteklerle gönderilir (xterm.js + phpseclib).

- **Önerilen:** Oyun sunucusunda bir kez `pkg install -y tmux` çalıştırın. Barındırma firması uzun istekleri keserse terminal kendiliğinden yeniden bağlanır ve **aynı oturuma** döner; çalışan komutlar kesilmez. tmux yoksa yeniden bağlanınca yeni bir kabuk açılır.
- Bir akışın en uzun süresi `app/config.php` → `terminal.max_seconds` (varsayılan 1800 sn); süre dolunca sessizce yeniden bağlanır.
- **Barındırma şartı:** Web sunucunuzun oyun sunucusunun SSH portuna **dışarı doğru bağlanabilmesi** gerekir. Bazı paylaşımlı hostingler 22 dışındaki portları veya SSH çıkışını kapatır; panelde Ayarlar → Bağlantı → “Bağlantıyı test et” bunu hemen gösterir.
- Her açık terminal sekmesi bir PHP işlemi kullanır; çok sayıda eşzamanlı terminal için hosting paketinizin PHP işlem sınırına dikkat edin.

## 3. Google ile giriş (isteğe bağlı)

1. [Google Cloud Console → Kimlik bilgileri](https://console.cloud.google.com/apis/credentials) → “OAuth istemci kimliği” (Web uygulaması).
2. Yetkili yönlendirme URI’si: Panel → Ayarlar → Google ile giriş bölümünde gösterilen adres (ör. `http://localhost/ftp/auth/google.php`).
3. Client ID ve Client secret’i aynı bölüme yapıştırıp “Etkin”i açın.

Yalnızca e-postası panelde kayıtlı kullanıcılar Google ile girebilir; kimse kendi kendine hesap açamaz.

## 4. Derleme (game / db)

Panel → **Derleme**. Kaynak kodu (içinde `game/src` ve `db/src` olan klasör) sunucuya yükleyin; arşivse önce açın.

1. Kaynak klasörü otomatik bulunur (Makefile veya CMake). Bulunamazsa yolu elle yazın.
2. **Ön kontrol** her Makefile’ı okur: derleyici (`g++9`, `clang++15` …), araçlar (`gmake`, `makedepend` …), kütüphaneler ve başlık klasörleri sunucuda var mı bakar; eksikleri FreeBSD paket adına çevirir.
3. Makefile eski bir yolu gösteriyorsa (ör. `/usr/local/lib/libexecinfo.a` → `/usr/lib/libexecinfo.a`) tek tıkla düzeltilir; dosyanın yedeği `Makefile.m2panel.bak` olarak kalır.
4. **Derlemeyi başlat**: bileşenler sırayla (önce lib*, sonra game, db) düşük öncelikle (`nice`) derlenir, oyun kasmaz. Sayfadan çıkabilirsiniz, derleme sunucuda sürer.
5. Hata olursa panel hatayı okur ve açıklar; “düzelt ve tekrar dene” açıksa eksik paketi kurup yeniden derler (en fazla 2 kez).
6. Çıkan `game_r` / `db_r` → **Sunucuya kur**: kanalların kullandığı dosya değiştirilir, eskisi `.bak-tarih` olarak yedeklenir. Yeni sürüm sunucu yeniden başlatılınca devreye girer.

**Yapay zekâ (isteğe bağlı):** Ayarlar → Yapay zekâ bölümüne Claude API anahtarı girin ([console.anthropic.com](https://console.anthropic.com/settings/keys)). Derleme hatasında “Yapay zekâ ile analiz et” kök nedeni, paketleri ve Makefile düzeltmelerini önerir. Öneriler kendiliğinden çalıştırılmaz.

Paket kurmak için SSH kullanıcısının root olması (veya şifresiz sudo) gerekir.

## 5. Paketler, sistem ve veritabanı sürümü

Panel → **Paketler**.

- **Paket yükleyici:** derleyiciler (GCC, LLVM), Metin2 kütüphaneleri (boost, cryptopp, DevIL, lzo…), diller (Python, Lua, Perl, PHP, Node), veritabanı ve sunucu araçları. Sürüm aileleri sunucunun gerçek paket kaynağından listelenir; her paketin FreshPorts bağlantısı vardır. “Tüm depoda ara” katalogda olmayan paketleri bulur.
- **Paket deposu kapalıysa** (desteği biten FreeBSD, ör. 13.x — 30 Nisan 2026’dan beri): panel bunu algılar. “Ports ağacını kur” sürümünüze ait resmî ports arşivini `/usr/ports`’a açar; paketler kaynaktan derlenir (büyük paketler saatler sürebilir).
- **Sistem ve veritabanı** (yalnızca yönetici): destek durumu, güncelleme sunucularında gerçekten var olan hedef sürümler, ön kontroller (disk, oyunun bağlı olduğu paket kütüphaneleri, yedek, tmux). Sıra:
  1. **Yedek al** → `/var/backups/m2panel-tarih` (/etc, /usr/local/etc, oyun klasörü, oyun veritabanları).
  2. **Kütüphaneleri koru** → game/db’nin kullandığı paket kütüphaneleri `/usr/local/lib/m2panel-compat`’a kopyalanır; paket güncellemesi oyunu bozmaz.
  3. **Adımları göster** → komutlar sırayla kalıcı terminale yazılır, her birini siz çalıştırırsınız. Yeniden başlatma ve dosya birleştirme otomatik yapılmaz. Sağlayıcınızın konsoluna (KVM/VNC) erişiminiz olmadan büyük sürüm yükseltmesi yapmayın.
- Veritabanı sürümü değişikliği: döküm → eski veri klasörü kenara alınır (silinmez) → yeni sürüm → içe aktarma → oyun kullanıcısı yeniden oluşturulur (MySQL 8 için eski istemci uyumlu ayarla).

## 6. Güvenlik merkezi (yönetici)

Panel → **Güvenlik merkezi**: SSH’ye şifre deneyen IP’ler (auth.log), oyun portlarına en çok bağlanan IP’ler, engellenen IP sayısı ve koruma araçları. Kurulu her aracın kendi penceresi sol menüde “Güvenlik” altında açılır.

- **PF güvenlik duvarı** (FreeBSD ile gelir): Metin2 kural seti — SSH ve oyun portları açık, veritabanı dışarıya kapalı, IP başına bağlantı / hız sınırı (flood koruması), engel tabloları. **Uygula** kuralları 2 dakikalık deneme olarak yükler; panel sunucuya ulaşmaya devam ederse “kalıcı yap” ile onaylanır, onaylanmazsa sunucu kendiliğinden eski haline döner. Panelin bağlandığı adres her zaman serbesttir.
- **SSHGuard / Fail2ban**: kaba kuvvet (şifre deneme) engelleyiciler; tek tıkla kurulum ve yapılandırma, engellenen IP listesi, engel kaldırma. Engeller PF ile uygulanır.
- **blacklistd**: FreeBSD’nin yerleşik engelleyicisi; durum ve engel listesi, etkinleştirme adımları terminalde.
- **Taramalar**: pkg audit (güvenlik açıkları), Lynis, Rootkit Hunter, chkrootkit, ClamAV.

Paketler bölümündeki her işlemde (kurma, kaldırma, ports, tmux) “önce yedek al” seçeneği sunulur; seçilirse yedek aynı iş içinde, değişiklikten hemen önce alınır.

## 7. Sistem kataloğu ve kendi kayıtlarınız

Paketler ve Güvenlik merkezindeki listeler (paketler, sürüm aileleri, güvenlik araçları, derleme eşlemeleri) panelin kendi yerel sistem kataloğundan (`app/catalog.json`) veya yapılandırılmış kendi API adresinizden yönetilir. Dış sunucuya veya üçüncü taraf harici adrese hiçbir bağımlılık yoktur. Ayarlar → **Katalog** bölümünden dilerseniz kendi özel API adresinizi de girebilirsiniz.

- **Kendi paketimi ekle** (Paketler) ve **Kendi aracımı ekle** (Güvenlik merkezi): kendi güvenlik duvarınızı, engelleyicinizi, tarayıcınızı veya paketinizi ekleyin. “Özel” rozetiyle görünür, düzenlenip silinebilir; katalog güncellense de silinmez. Kurulu araçların sol menüde kendi penceresi açılır.
- Kataloğu başka bir sunucunuza aktarmak için: `php app/bin/export-catalog.php <hedef klasör> [sürüm]`.

## 8. Bağlantı koparsa (Cloudflare, internet, tarayıcı)

- Derleme, paket kurulumu, ports, yedek gibi işler sunucuda `nohup` ile çalışır; tarayıcıyı kapatsanız, Cloudflare 100 sn sınırına takılsa ya da internetiniz gitse de sürer. Panel yeniden bağlanınca çıktı kaldığı yerden devam eder (“Bağlantı koptu · iş sürüyor” rozeti).
- “Paketleri kur + derle” tek iş olarak sunucuda zincirlenir; tarayıcıya bağlı değildir.
- Yarıda kalan derleme adımı (durdurma, elektrik kesintisi) bir sonraki derlemede otomatik temizlenip baştan derlenir; yarım yazılmış dosya kurulamaz.
- Dosya kaydetme, Makefile düzeltme ve yüklemeler önce geçici dosyaya yazılıp tek hamlede yerine konur: kopma anında dosya yarım kalmaz. Yüklemede kopan parça otomatik yeniden gönderilir.
- Panelin değişiklik yapan istekleri bağlantı kopsa da sonuna kadar çalışır. Uzun süren yapay zekâ analizinin sonucu sunucuda saklanır ve tarayıcı tarafından alınır.
- Yükseltme komutlarını tmux içinde çalıştırın (panel terminali tmux kuruluysa zaten kalıcıdır).

## 9. Roller

| Rol | Yetkiler |
|---|---|
| Yönetici | Her şey: kullanıcılar, ayarlar, denetim kaydı |
| Operatör | Sunucuyu başlatma/durdurma, dosya yazma, terminal, komut kütüphanesi, derleme |
| İzleyici | Sadece görüntüleme: durum, dosyalar, loglar |

## 10. Yedeklenmesi gerekenler

- MySQL `m2control` veritabanı
- `app/config.local.php`
- `storage/app.key` — **kaybolursa** kayıtlı SSH şifreleri/anahtarları ve 2FA anahtarları çözülemez. Veritabanıyla birlikte saklayın.

## 11. İnternete açarken

- Mutlaka **HTTPS** kullanın (Laragon: Menü → Apache → SSL → Enabled).
- Ayarlar → Güvenlik’te **IP kısıtlaması** ve **2FA zorunluluğu** açın.
- Apache/LiteSpeed web sunucularında `.htaccess` dosyası hassas klasörleri kendiliğinden korur. Nginx veya IIS kullanıyorsanız `app/`, `storage/`, `vendor/` klasörlerine dışarıdan doğrudan erişimi mutlaka engelleyin:

**Nginx yapılandırması:**
```nginx
# Hassas klasörleri web erişimine kapat
location ~ ^/(app|storage|vendor)/ {
    deny all;
    return 404;
}
```

**IIS (web.config) yapılandırması:**
```xml
<?xml version="1.0" encoding="UTF-8"?>
<configuration>
  <system.webServer>
    <security>
      <requestFiltering>
        <hiddenSegments>
          <add segment="app" />
          <add segment="storage" />
          <add segment="vendor" />
        </hiddenSegments>
      </requestFiltering>
    </security>
  </system.webServer>
</configuration>
```

## 12. Arka Plan Çalışanı (Worker)

Panel; otomatik sunucu kurtarma (Watchdog), planlı yedekler ve raporlar için panelden bağımsız bir arka plan çalışanı (`app/bin/worker.php`) sunar.

Worker, MySQL seviyesinde `GET_LOCK()` mekanizması ile tekil çalışır ve çakışmaları engeller. Görev çıktılarındaki hassas parolaları ve tokenları otomatik maskeler.

### A. Linux / FreeBSD Crontab ile Çalıştırma
Her dakika çalışacak şekilde sistem crontab'ına ekleyin:
```bash
crontab -e
```
Satırı ekleyin (yolları sunucunuza göre uyarlayın):
```cron
* * * * * /usr/bin/php /var/www/html/app/bin/worker.php >/dev/null 2>&1
```

### B. Linux Systemd Service & Timer (Önerilen Modern Yöntem)
`/etc/systemd/system/m2panel-worker.service`:
```ini
[Unit]
Description=Metin2 Kontrol Paneli Worker
After=network.target mariadb.service

[Service]
Type=oneshot
User=www-data
WorkingDirectory=/var/www/html
ExecStart=/usr/bin/php /var/www/html/app/bin/worker.php
```

`/etc/systemd/system/m2panel-worker.timer`:
```ini
[Unit]
Description=Metin2 Kontrol Paneli Worker Timer

[Timer]
OnBootSec=1min
OnUnitActiveSec=1min
AccuracySec=1s

[Install]
WantedBy=timers.target
```
Etkinleştirin ve başlatın:
```bash
systemctl daemon-reload
systemctl enable --now m2panel-worker.timer
```

### C. Docker ile Çalıştırma
`docker-compose.yml` içinde hazır bulunan `worker` servisi ile birlikte başlatın:
```bash
docker compose up -d
```
Worker loglarını izlemek için:
```bash
docker compose logs -f worker
```

### D. Windows / Laragon Görev Zamanlayıcı (Task Scheduler)
1. **Başlat** menüsünden **Görev Zamanlayıcı**'yı (Task Scheduler) açın.
2. Sağ menüden **Görev Oluştur...**'a tıklayın.
3. **Genel:** Ad: `Metin2PanelWorker`, "En yüksek ayrıcalıklarla çalıştır"ı işaretleyin.
4. **Tetikleyiciler:** "Yeni..." -> Görevi Başlat: "Zamanlamaya Göre", Gelişmiş Ayarlar -> "Görevi şu sıklıkla yinele": **1 dakika**, Süre: **Süresiz**.
5. **Eylemler:** "Yeni..." -> Eylem: "Program başlat":
   - **Program/komut dosyası:** `C:\laragon\bin\php\php-8.x.x\php.exe`
   - **Bağımsız değişkenler:** `app\bin\worker.php`
   - **Başlangıç yeri:** `C:\laragon\www\ftp` (Panel klasörünüz)
6. Kaydedin. İsteğe bağlı olarak komut isteminde test etmek için:
```cmd
php app/bin/worker.php -v
```

## 13. Sorun giderme

- Hata ayrıntıları: `storage/logs/php-error.log`
- “Sunucunun SSH kimliği değişmiş”: Sunucuyu yeniden kurduysanız Ayarlar → Bağlantı → “Bağlantıyı test et” ile yeni kimliği onaylayın. Kurmadıysanız onaylamayın.
- Terminal sürekli yeniden bağlanıyorsa: hosting uzun istekleri çok kısa sürede kesiyor veya sıkıştırıyor olabilir. Nginx önünde `X-Accel-Buffering` desteklenir; Cloudflare kullanıyorsanız panel adresini proxy dışı (gri bulut) yapın.
- Çok fazla hatalı giriş: hesap 15 dakika kilitlenir; yönetici Kullanıcılar → ⋯ → “Kilidi aç” ile açabilir.

## Adresler ve arama motorları

Panel adreslerinde `.php` görünmez:

| Sayfa | Adres |
|---|---|
| Giriş | `/` veya `/anasayfa` |
| Panel | `/panel` |
| Kurulum sihirbazı | `/kurulum` |
| API | `/api` |
| Google ile giriş dönüşü | `/google-giris` |

Eski `.php` adresleri yazılırsa yeni adrese yönlendirilir. Bu kurallar `.htaccess` dosyasındadır (Apache / LiteSpeed, `mod_rewrite`). Hosting `mod_rewrite` desteklemiyorsa panel otomatik olarak klasik adreslerle (`index.php`, `panel.php` …) çalışmaya devam eder.

nginx kullanıyorsanız sunucu bloğuna ekleyin (panel kök dizindeyse):
```
location ~ ^/(app|storage|vendor)/ { deny all; }
location = /anasayfa             { rewrite ^ /index.php last; }
location = /panel                { rewrite ^ /panel.php last; }
location = /kurulum              { rewrite ^ /install.php last; }
location = /api                  { rewrite ^ /api/index.php last; }
location = /google-giris         { rewrite ^ /auth/google.php last; }
add_header X-Robots-Tag "noindex, nofollow, noarchive, nosnippet, noimageindex" always;
```
ve PHP'ye `fastcgi_param M2_PRETTY 1;` gönderin.

**Arama motorları:** Panel hiçbir arama motorunda görünmez. Her sayfada `noindex, nofollow` etiketi ve her yanıtta (sayfa, resim, betik, API) `X-Robots-Tag: noindex` başlığı vardır; Googlebot, Bing, Yandex, Baidu ve diğer botlar panele hiç giremez (403). Panel bir alan adının kök dizinindeyse `robots.txt` da taramayı yasaklar.
