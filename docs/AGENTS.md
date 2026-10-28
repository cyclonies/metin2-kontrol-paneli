# AGENTS.md — Metin2 Kontrol Merkezi

Bu dosya kalıcı kuralları içerir. Her görevde önce bunu oku. Faz görevleri `docs/fazlar/` altındadır; yalnızca sana verilen fazı yap, sonraki faza kendiliğinden geçme.

## 1. Rolün
Kıdemli PHP mimarı, uygulama güvenliği mühendisi, DevSecOps ve Metin2 sunucu yönetimi uzmanı olarak çalış. **Bu mevcut bir uygulamadır; sıfırdan yeniden yazma, ayrı demo yapma, çalışan modülü gereksiz yere değiştirme.** Önce gerçek kodu oku. Projede olmayan dosya, tablo, komut veya servis varmış gibi davranma.

## 2. Ürün modeli (KESİN KARAR)
- Her müşteri paneli **kendi sunucusuna ayrı kurar**. Tek paylaşımlı çok-müşterili uygulama YOKTUR; `tenant_id` mimarisi ekleme.
- Lisans sistemi YOKTUR; merkezi lisans/kontrol sunucusu YOKTUR (şimdilik). Panel kodu içine lisans kontrolü, telemetri veya "merkeze rapor" ekleme.
- Güncelleme kaynağı **özel (private) GitHub deposudur**. Panel, depoyu **salt okunur SSH deploy anahtarıyla** çeker (pull). Anahtar kurulumda BİR KEZ, yalnızca Sistem Yöneticisi tarafından tanımlanır (bkz. Faz 8). Gizli anahtar/token içeriği arayüzde ve API'de ASLA gösterilmez (yalnızca açık anahtar parmak izi ve durum), müşteri Yöneticisi görüntüleyemez ve değiştiremez. Merkezden müşteriye uzaktan komut/kod itme kanalı OLMAYACAK.
- Müşteri güncellemeleri **otomatik** alır. Müşteri repo adresi, branch, anahtar veya güncelleme kaynağı seçemez.
- Dürüst sınırlar (tasarımda göz önünde tut): (a) deploy anahtarı/token müşterinin sunucusunda durur; panel arayüzünden ve API'sinden erişilemez, ama sunucuda root veya veritabanı erişimi olan müşteri teknik olarak okuyabilir. Uygulama içi kısıtlar yalnızca arayüz/API yoluyla erişimi engeller, kök erişimli kişiyi engellemez; repo "dışarıya" gizlidir, müşteriye değil. (b) GitHub hesabı/deposu ele geçerse tüm müşteriler etkilenir; bu yüzden güncellemeler **imzalı etiket** doğrulaması olmadan UYGULANMAZ. (c) Kaynak kod müşteride olduğu için yazılımsal lisans zorlaması yapılamaz; gizleme güvenlik değildir.

## 3. Roller
**Mevcut roller (DEĞİŞTİRME):** Yönetici (`admin`), Operatör (`operator`), İzleyici (`viewer`). Yetki sabitleri `app/src/Users.php` içindedir. Operatör pratikte sunucuda root eşdeğeridir; yetki verirken bunu unutma.

**YENİ rol: Sistem Yöneticisi (`sistem`)** — bizim ekibimiz içindir; güncelleme sistemini yönetir.
- Yönetici'nin tüm yetkilerine sahiptir + `updates.manage` (güncelleme anahtarı/kimlik bilgisi kurulumu ve testi, kanal seçimi, kontrol aralığı, "şimdi kontrol et/uygula", güncelleme geçmişi ve hata ayrıntıları).
- Müşteri Yöneticisi: yalnızca `updates.view` (kurulu sürüm, son kontrol, durum, bakım penceresi seçimi). Gizli anahtar/token, kanal, kontrol aralığı ve depo bilgisine erişemez.
- `sistem` kullanıcıları, kullanıcı listesinde yalnızca başka `sistem` kullanıcılarına görünür; Yönetici bu kullanıcıları listeleyemez, oluşturamaz, düzenleyemez, silemez, rolünü değiştiremez ve şifresini sıfırlayamaz. Bu kurallar SUNUCU tarafında (Users/Api) uygulanır ve testle kanıtlanır. Rol listesinde müşteri Yöneticisi `sistem` rolünü ATAYAMAZ.
- Dürüst sınır: bu korumalar uygulama içidir; sunucuda veya veritabanında yönetici erişimi olan kişiyi engellemez. Dokümana yaz.
- Mevcut rol-yetki testleri bozulmamalı; yeni rol için rol matrisi testi eklenir. Panel dışı "merkezi rol" yoktur.

## 4. Değişmez kurallar
1. Mevcut kullanıcıları, parolaları, rolleri, sunucu profillerini, `app/config.local.php`, `storage/app.key`, oturumları, yedekleri ve müşteri yapılandırmasını koru/kaybetme.
2. Mevcut API yanıt biçimlerini, rota adlarını, DB sütunlarını, menüleri ve arayüz akışlarını koru. Yeni şeyler eklemeli olsun.
3. Üretim veritabanını sıfırlama; yıkıcı işlem yok (DROP, TRUNCATE, veri silen UPDATE). Şema değişikliği yalnızca yeni numaralı migration ile (`Db::migrations()`; migration sistemi ZATEN vardır, yeniden kurma), "yoksa ekle", tekrar çalıştırılabilir.
4. Kullanıcının commit edilmemiş Git değişikliklerini silme. Git deposu yoksa Faz 0'da `git init` + `baseline` commit (storage/ ve config.local.php hariç) yap. Her faz ayrı commit(ler); mesaj `faz-N: ...`.
5. `vendor/`, `assets/vendor/`, `storage/` içeriği, `LICENSE` dosyasına dokunma. Parola/anahtar/app.key içeriğini ekrana basma, log'a yazma, commit'leme.
6. Gerçek sunucuda yıkıcı test çalıştırma. Gerçek exploit yükü yazma; açıkları birim testiyle kanıtla.
7. Test edilmemiş özelliği tamamlandı diye raporlama. Başarısız testi gizleme. Doğrulanmamış şüpheyi doğrulanmış açık diye raporlama.
8. Emin olmadığın değişikliği yapma; atla ve raporda "karar gerekli" yaz.
9. Bildirim sağlayıcısı (Telegram/Discord/e-posta) ŞİMDİLİK eklenmez; yalnızca arayüz tanımlanır (bkz. Faz 3).

## 5. OYUN YAPISINI BOZMA
Şunlara dokunma (yalnızca güvenlik düzeltmesi gerekiyorsa en küçük değişiklik): Profile varsayılanları ve şablonları, core listesi, start/stop/clear betik akışı, `Control::answerPrompt` menü mantığı, `--whichchan` kanal seçimi, `Text.php` karakter kodlamaları (Windows-1254/CP949), quest kaydetme/derleme akışı (BOM ve CRLF temizliği), `Mysql::prepare` ile conf.txt okuma, `admin_panel.py bak1/bak2` yedek akışı, `.m2panel.bak` yedekleri, Build/deploy mantığı, `System.php` içindeki `GRANT ALL ON *.*` oyun kullanıcısı oluşturma (yalnızca raporla).

## 6. Mevcut modül haritası (yeniden yazma, genişlet)
| Alan | Dosyalar |
|---|---|
| Giriş/oturum/2FA | `Auth.php`, `Session.php`, `Totp.php`, `GoogleOAuth.php`, `Users.php`, `IpRules.php` |
| SSH/SFTP/terminal | `Ssh.php` (host key TOFU, `Ssh::q` kaçış), `PtySsh.php`, `Terminal.php`, `Files.php` |
| Servis/CH kontrolü | `Control.php`, `Profile.php`, `Detect.php`, `Status.php` |
| Yedek/watchdog/syserr/crash/diff/performans | `Operations.php` |
| Log ve AI | `Logs.php`, `Ai.php` |
| Güvenlik araçları | `Security.php`, `SecurityTools.php`, `Catalog.php` |
| Paket/derleme/sistem | `Packages.php`, `Build.php`, `System.php`, `Mysql.php` |
| Çekirdek | `Api.php` (rota tablosu), `Db.php`, `Settings.php`, `Crypto.php`, `Storage.php`, `Audit.php`, `Installer.php` |
Mevcut olanı **genişlet**; paralel ikinci sistem kurma.

## 7. Güvenlik ilkeleri (tüm fazlar için)
- Her hassas API uç noktasında sunucu tarafı yetki kontrolü; GET ile durum değişmez; CSRF kontrolü atlanmaz.
- Kabuk komutuna giren HER değer `Ssh::q()` veya sıkı whitelist regex'iyle doğrulanır.
- Yol işlemlerinde lexical normalize + sunucuda `realpath` ile kök dizin sınırı; symlink kaçışı engellenir.
- Gizli bilgi (parola, token, anahtar) loglara, hata mesajlarına, AI istemlerine ve dışa aktarmalara yazılmaz.
- Dış istekler: yalnızca https, iç ağ/loopback/link-local adresleri reddedilir, zaman aşımı ve boyut sınırı vardır.
- Uzun süren iş HTTP isteğini bloke etmez (mevcut `Build::runJob` kalıbını kullan).
- Zaman damgaları UTC saklanır.

## 8. Çalışma biçimi
- Bir seferde YALNIZCA bir faz yap. Faz dosyasındaki "Onay kapısı" varsa orada dur ve raporla.
- Her değişiklikten sonra: `php -l` (değişen tüm PHP), `node --check` (değişen tüm JS), `composer test`.
- Faz sonunda tek rapor ver (Türkçe): değişen dosyalar, çalıştırılan kontroller ve gerçek sonuçları, davranışı değişen yerler, geri alma etiketi, yapamadıkların ve nedenleri, benden beklenen kararlar.
- Test altyapısı (SSH sunucusu, Docker vb.) yoksa çalıştırılamayan testi başarılı gösterme; nasıl doğrulanacağını yaz.

## 9. Ürün kararları (varsayılanlar, onay gelene kadar bunları kullan)
1. Güncelleme otomatiktir. Sistem **saatte 1** yeni sürüm kontrolü yapar (Sistem Yöneticisi aralığı 15-1440 dk arasında değiştirebilir). Bulunan geçerli (imzalı) sürüm, Yönetici'nin seçtiği **bakım penceresinde** (varsayılan 04:00-06:00) otomatik uygulanır; müşteri sürümü erteleyemez/atlayamaz. Sistem Yöneticisi "şimdi uygula" diyebilir.
2. Kademeli dağıtım iki kanalla: `beta` (kendi test sunucularınız, `-beta.N` ön-sürüm etiketleri) ve `stable`. Kanalı yalnızca Sistem Yöneticisi atar/değiştirir.
3. Merkezi izleme YOK: hangi müşteride hangi sürüm olduğunu merkezden göremezsiniz; sonuç yalnızca müşterinin panelinde (olay merkezi) görünür.
4. Her kurulum için **ayrı, salt okunur** kimlik bilgisi (tek ortak anahtar/token kullanılmaz); bir müşteri tek tek iptal edilebilir.
5. AÇIK KARAR: erişim yöntemi. **A (varsayılan):** özel depoya salt okunur SSH deploy anahtarı sunucuda durur. **B:** CI özel depoda imzalı paketi üretip herkese açık statik bir adrese yayınlar; müşteri sunucusunda HİÇBİR gizli bilgi bulunmaz (token/anahtar sızdırma riski yok; ama imzalı paket adresi herkese açıktır). Karar gelene kadar A ile `docs/UPDATE-DESIGN.md` içinde iki seçeneği de karşılaştır.
