# FAZ 1 — Güvenlik denetimi ve düzeltmeler

AGENTS.md'yi oku. Kritik/Yüksek açıklar kapanmadan sonraki faza geçme.

## A. Önceden DOĞRULANMIŞ bulgular (önce bunları düzelt, her biri için birim testi yaz)
**Yüksek**
1. `Operations::fileDiff` (rota `ops/diff`, `files.read` yetkisi = İzleyici de çağırır): yalnızca `..` engelli, mutlak yol serbest → İzleyici sunucudaki her dosyayı okuyabilir. Düzeltme: `file1` ve `file2` oyun kökü (`Profile::get('root')`) altında olmalı (lexical normalize + sunucuda `realpath`); dışarıdaysa 403.
2. İzleyici için hassas dosya engeli (tek yerde, genişletilebilir desen listesi: `conf.txt`, `CONFIG`, `*.conf`, `*.cnf`, `.my.cnf`, `.m2panel-my.cnf`, `*pass*`, `*.key`, `*.pem`, `id_rsa*`, `*.env`, `.htpasswd`, /etc ve /root altı). `files/read`, `files/download`, `ops/diff`, `ops/quest/read` yalnızca İzleyici için 403. Operatör/Yönetici davranışı değişmez.
3. `Operations.php` (yedek oluşturma ~337, geri yükleme ~584): koda gömülü `mysql -u root -pdev` / `mysqldump -u root -pdev`. `Mysql::prepare()` seçenek dosyasına geç; conf.txt okunamazsa tahmin etmeden hata ver.
4. Kurulum sihirbazı herkese açık: `install.php` eylemleri `db_detect`, `db_test`, `db_setup` sahiplik/IP kontrolü yapmıyor (ilk gelen paneli sahiplenir, SSRF). Kurulum bitmeden yalnızca loopback ve özel ağ adreslerinden kabul et (`install.allow_ips` ile genişletilebilir); `db_detect` boş şifreli root'u yalnızca loopback'te denesin; `catch (Throwable)` istisna mesajını dışarı vermesin; `installed.lock` var ama DB yapılandırması yoksa sihirbazı açma.
5. `Build.php` ~909 ve ~922: deploy `chmod 777` → `755`.
6. `ops/watchdog/toggle`: `Settings::set('watchdog_enabled', ...)` string veriyor, fonksiyon dizi bekliyor (strict_types → hata). `Settings::set(['watchdog_enabled' => ...])` yap. `GET ops/watchdog` yan etkili (olası yeniden başlatma): yan etkiyi POST `ops/watchdog/tick` olarak ayır, panel.js yoklamasını buna bağla; yanıt biçimi aynı kalsın.

**Orta**
7. `backupDelete`/`backupRestore`: yol kontrolü "yolda `backup` geçiyor mu" → `realpath` ile `Profile::get('backup')`, `<oyun_kökü>/../baks` veya `/var/backups/m2panel-*` altında olmalı. `crashAnalyze`/`crashDelete`: `str_starts_with($file, $root . '/')`.
8. `Installer::setupDatabase`: panel kullanıcısı `'%'` yerine localhost/127.0.0.1/::1 (uzak DB ise yalnızca panelin bağlandığı host).
9. `Request::ip()`: `trust_proxy` açıkken en soldaki X-Forwarded-For alınıyor (sahte IP → izin listesi ve giriş sınırı atlatma). `config.php`'ye `trust_proxy_header` (ör. `CF-Connecting-IP`) ekle; geçerli IP doğrula; varsayılan davranış değişmesin.
10. `me/profile`: e-posta değişiminde mevcut şifre (veya Google-only hesapta TOTP) iste (`confirmIdentity` kalıbı); panel.js Hesabım formunu minimum değişiklikle güncelle.
11. `Catalog`: uzak katalogda yalnızca https; DNS çözümlenen tüm IP'ler (yönlendirmeler dahil) loopback/özel/link-local ise reddet; uzak katalogdan gelen `cmds` alanlarını yok say. Yerel `app/catalog.json` davranışı aynı kalsın.
12. `storage/` varsayılan olarak web kökünde; koruma yalnızca Apache `.htaccess`'e bağlı. `Crypto::key()` anahtarı önce 0600 ile oluştur sonra yaz. KURULUM.md'ye nginx/IIS kapatma örnekleri. `docker-compose.yml`: web portu `127.0.0.1:${PANEL_PORT:-8080}:80`; zayıf `MYSQL_*` varsayılanlarını kaldır (`${VAR:?mesaj}`). Dockerfile: `expose_php=Off`, `session.use_strict_mode=1`, `session.cookie_httponly=1`.
13. `Files.php`: `chmod` setuid/setgid/sticky yalnızca Yönetici; `protectedPath` kritik klasörlerin ALTINDAKİ öğelerin silme/yeniden adlandırmasını da engellesin (/bin, /sbin, /lib, /libexec, /boot, /rescue, /compat, /dev, /proc, /sys, /usr/bin, /usr/sbin, /usr/lib, /usr/libexec, /usr/share, /etc/ssh, /etc/passwd, /etc/master.passwd, /etc/pf.conf, /var/db/mysql); başarısız yüklemede `.m2p-upload` artığını temizle.
14. `Control.php`: arka plan iş log'ları `/tmp/m2panel-*.log` (öngörülebilir yol, symlink riski) → `/var/tmp/m2panel-<kullanıcı>/` (mkdir -m 700); `logPath` ve `jobLog` tutarlı.

**Düşük / hata**
15. `Terminal.php`: belgelerde tmux ile kalıcı oturum vaat ediliyor ama `$tmux = false` sabit. Düzelt: tmux varsa `m2p_<uid>_<tab>` (yalnızca tam sayılardan) oturumunda aç (`new-session -A`), `close`/kill gerçekten kapatsın, `persistent` doğru olsun; yoksa mevcut davranışa düş. Eşzamanlı terminal sınırı (varsayılan 3). `Storage::cleanTmp()` terminal açılışında da çalışsın (`term_*` dosyaları birikiyor). Gerçek bir SSH/tmux ortamında test edilmeden "tamamlandı" deme.
16. `catalog/public` rotası hiçbir rolde olmayan `public` yetkisini istiyor (ölü rota): JS'te kullanılıyorsa `build` yetkisine bağla, değilse kaldır. `Control::quick('quest')` sabit `/usr/home/main` yolu: profil kökünden türet, yoksa eski yola düş. `composer.json` `ext-pdo_sqlite` → `ext-pdo_mysql`. `Ai.php` Gemini anahtarını URL yerine `x-goog-api-key` başlığıyla gönder. `Users::saveAvatar` piksel sınırı 40M → 16M.
17. `storage/logs/php-error.log` hataları: `Catalog::readCache()` private çağrısı ve `Undefined array key "state"` panel kodunda gerçekten oluşuyor mu? Kaynağı bul, en küçük değişiklikle düzelt; yalnızca eski test betiklerinden geliyorsa öyle raporla.

## B. İmza/kilit mekanizmasını ve kişi referanslarını KALDIR
- Sil: `app/src/Integrity.php`, `app/release.json`, `app/release.sig`, `app/bin/release-sign.php`.
- `app/bootstrap.php`: `Integrity::guard()` çağrısını ve yorumunu kaldır.
- `app/src/Brand.php`: `AUTHOR`, `CREDIT`, `AUTHOR_URL`, `RELEASE_URL`, `LINKS`, `KEY_FP` sabitlerini kaldır (`NAME`, `TAGLINE`, `LOGO*`, `FAVICON`, `VERSION` kalsın).
- `app/src/Page.php` ~67: `m2-release` meta etiketi (`Brand::KEY_FP`); `app/src/Catalog.php` ~496: User-Agent'tan `Brand::KEY_FP` kısmı.
- `assets/js/panel.js` ~5555 ve ~5567: "onur ergat" temizleyen regex ve `'onurergat'` URL kontrolü; `.htaccess` ~38-42: `.turkmmo` eski yönlendirmeleri; `KURULUM.md`: boş "Lisans ve dijital imza" bölümü; `.gitleaks.toml`: `release.json` izni.
- Tüm projede (vendor, .git hariç) ara ve kalıntı bırakma: `Onur`, `Erğat`, `Ergat`, `turkmmo`, `Integrity`, `release.json`, `release.sig`, `KEY_FP`, `lockPage`, `AUTHOR`.
- NOT: Bu eski sistemin yerini Faz 8'deki yeni imzalı güncelleme sistemi alır; eski anahtarı/imza altyapısını yeniden kullanma.

## C. Ajanın kendi taraması
Yukarıdakilere ek olarak şunları denetle ve her bulguya önem ver (Critical/High/Medium/Low/Info), dosya:satır, kök neden, etki, düzeltme, test: oturum sabitleme, 2FA atlatma, CSRF/XSS/SQLi/IDOR, brute-force sınırları, komut enjeksiyonu (Build, Packages, System, Operations, Security, SecurityTools, Mysql, Catalog, Detect, Status), path traversal/symlink, TOCTOU, ZIP/arşiv açma, hassas dosyalara web erişimi, gizli bilgi sızıntısı, bağımlılık açıkları. Zaten var olan korumaları (CSP+nonce, HSTS, Argon2id, TOTP tekrar koruması, CSRF+Origin, host key sabitleme, `Ssh::q` kullanımı) yeniden yazma.

## Kabul kriterleri
- Her düzeltme için, düzeltmeden ÖNCE başarısız olan, sonra geçen test.
- `composer test`, `php -l`, `node --check` yeşil. Oyun yapısı (AGENTS.md §5) değişmedi.
- Rapor: bulgu tablosu (ne, nerede, önem, durum: Düzeltildi / Düzeltilmedi + neden / Karar gerekli) ve davranışı değişen yerler (İzleyici kısıtları, kurulum IP koruması, e-posta değişiminde şifre, watchdog POST).

## Onay kapısı
Rapor ver ve dur.
