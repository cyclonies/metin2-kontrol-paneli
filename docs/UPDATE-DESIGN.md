# UPDATE-DESIGN.md — Özel Depodan İmzalı Otomatik Güncelleme Mimarisi

Bu belge, Metin2 Kontrol Merkezi'nin özel (private) GitHub deposundan otomatik, güvenli, kriptografik olarak imzalanmış ve geri alınabilir (rollback destekli) güncelleme mimarisini tanımlar.

---

## 1. Mimari Genel Bakış ve Temel İlkeler

### A. Lisans ve Sunucu Bağımsızlığı
- **Lisans Sistemi Yoktur:** Panel kodu içinde lisans sunucusu, merkezi "phone-home" telemetrisi veya uzaktan zorla kapatma mekanizması bulunmaz.
- **Tekil Kurulum Modeli:** Her müşteri paneli kendi sunucusunda izole bir biçimde çalışır. Tek bir paylaşımlı çok-kiracılı (multi-tenant) sistem yoktur.
- **İtme (Push) Değil, Çekme (Pull):** Merkezden müşteriye doğrudan SSH veya webhook ile kod/komut itilmez. Güncellemeler müşteri sunucusundaki arka plan worker tarafından GitHub'dan çekilir (pull).

### B. Dürüst Güvenlik Sınırları (Threat Model & Honest Boundaries)
1. **Müşteri Tarafı Sınırları:** Panel kaynak kodu ve deploy anahtarı müşterinin sunucusunda yer alır. Panel arayüzü ve API seviyesinde `admin` rolü dahil tüm müşterilerin deploy anahtarına, repoya veya kaynak kod geçmişine erişimi engellenir. Ancak sunucuda işletim sistemi düzeyinde `root` veya veritabanında doğrudan erişimi olan bir müşteri, teknik olarak diski veya veritabanını inceleyebilir. Uygulama seviyesindeki kısıtlamalar yetkisiz web kullanıcılarını ve panel operatörlerini engeller; sunucu sahibini fiziksel/kök düzeyinde engellemez.
2. **Tedarik Zinciri Koruması:** GitHub hesabı veya özel depo güvenliği ihlal edilse dahi, müşterilere yetkisiz kod dağıtılamaz. Çünkü güncellemeler yalnızca **çevrimdışı/donanım anahtarıyla imzalanmış git etiketleri** (`allowed_signers`) doğrulanarak kabul edilir. İmza doğrulamasından geçmeyen hiçbir kod çalıştırılmaz.

---

## 2. Erişim Yöntemi Karşılaştırması (A vs B)

| Kriter | Yöntem A (Varsayılan): Salt Okunur Deploy Anahtarı | Yöntem B: CI ile İmzalı Statik Paket Dağıtımı |
| :--- | :--- | :--- |
| **İşleyiş** | Kurulumda sunucu başına Ed25519 SSH anahtar çifti üretilir. Açık anahtar GitHub'da depoya salt okunur eklenir. | GitHub Actions, imzalı sürüm paketini (.tar.gz + .sig) oluşturur ve genel bir CDN/statik depolama alanına yükler. |
| **Müşteri Sunucusundaki Gizli Bilgi** | Sunucuda depoya ait salt okunur deploy anahtarı bulunur (app.key ile şifreli). | Sunucuda depoya ait **hiçbir kimlik bilgisi (anahtar/token) bulunmaz**. |
| **Gizli Bilgi Sızma Riski** | Kök erişimi olan müşteri repoyu salt okunur klonlayabilir; ancak diğer müşterileri etkileyemez. | Sıfır anahtar sızıntısı riski. |
| **Repo Gizliliği** | Depo adresi ve içerik dış dünyaya tamamen kapalıdır. | İmzalı paket adresi ve ikili dağıtım dışarıya açık olabilir. |
| **Kullanım Kolaylığı** | Her müşteri kurulumunda GitHub'a Deploy Key eklenmesi gerekir. | GitHub tarafında kurulum başı işlem gerekmez; genel URL'den imzalı paket çekilir. |

**Tavsiye ve Uygulama Kararı:**
Faz 8 kapsamında **Yöntem A** birincil altyapı olarak kurgulanmıştır. Her kurulum için bağımsız Ed25519 SSH deploy anahtarı oluşturulur; istenildiğinde bir müşterinin anahtarı GitHub'dan silinerek güncelleme kanalı anında kapatılabilir.

---

## 3. Anahtar Yönetimi ve Kimlik Bilgisi Yaşam Döngüsü

### A. Deploy Anahtarı Üretimi ve Saklanması
1. **Ed25519 SSH Anahtar Çifti:** Kurulum anında veya Sistem Yöneticisi ekranında yerel olarak üretilir (`phpseclib` veya `ssh-keygen`).
2. **Özel Anahtar Şifreleme:** Özel anahtar (Private Key), `storage/app.key` kullanılarak AES-256-GCM ile şifrelenir ve `settings` tablosunda saklanır. Asla düz metin olarak diskte bırakılmaz; yalnızca `git fetch` komutu esnasında bellek içi / `storage/tmp/` altında `0600` izniyle geçici bir FIFO veya dosyaya yazılıp işlem biter bitmez silinir.
3. **Açık Anahtar (Public Key):** Arayüzde yalnızca `sistem` rolüne gösterilir. GitHub deposuna *Deploy Key* (Read-Only) olarak eklenir.
4. **Sabitlenmiş GitHub Sunucu Parmak İzleri (Pinned Host Keys):**
   İlk bağlantıda güven (TOFU) uygulanmaz. `known_hosts` içeriği panel koduna sabitlenir:
   ```
   github.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKnM
   github.com ecdsa-sha2-nistp256 AAAAE2VjZHNhLXNoYTItbmlzdHAyNTYAAAAIbmlzdHAyNTYAAABBBEmKSENjQEezOmxkZMy7opKgwFB9nkt5YRrYMjNuG5N87uRgg6CLrbo5wAdT/y6v0mKV0U2w0WZ2YB/GwMbDpys=
   ```
   SSH bağlantısı `StrictHostKeyChecking=yes`, `IdentitiesOnly=yes`, `UserKnownHostsFile=...` parametreleriyle çalıştırılır.

### B. İmza Doğrulama Anahtarları (`allowed_signers`)
- **Yayıncı Anahtarları:** Geliştirici ekibin git etiketlerini imzalamak için kullandığı SSH Ed25519 açık anahtarlarıdır.
- Panel kodunda `app/src/Updater.php` veya `config/allowed_signers` içinde gömülüdür:
  - `primary`: Ana yayıncı açık anahtarı
  - `backup`: Acil durum yedek yayıncı açık anahtarı
- **Özel İmza Anahtarı:** Hiçbir müşteride, sunucuda veya GitHub Actions CI ortamında yer almaz. Yalnızca yetkili geliştiricinin donanım güvenlik anahtarında (YubiKey vb.) veya çevrimdışı makinesinde saklanır.
- **Anahtar Döndürme (Key Rotation):**
  Yeni bir yayıncı anahtarına geçileceğinde, yeni anahtar listesi mevcut yedek anahtarla imzalanmış bir panel sürümü aracılığıyla dağıtılır. Ele geçirilen anahtar bir sonraki sürümde `allowed_signers` listesinden çıkarılır.

---

## 4. Kanal Modeli ve Sürümleme

### A. SemVer 2.0 Standartları
- Etiket biçimi: `vMAJOR.MINOR.PATCH` (Örn: `v2.4.0`)
- Ön-sürüm etiketi: `vMAJOR.MINOR.PATCH-beta.N` (Örn: `v2.4.1-beta.1`)

### B. Dağıtım Kanalları
1. **`stable` (Varsayılan):** Yalnızca kararlı sürümleri (`vX.Y.Z`) kabul eder. Ön-sürüm (`-beta`) etiketlerini yok sayar.
2. **`beta`:** Kararlı sürümlerin yanı sıra beta etiketlerini de (`-beta.N`) kabul eder. Geliştirme ve test sunucuları için kullanılır.

*Not: Kanal seçimi yalnızca `sistem` rolü tarafından değiştirilebilir. Müşteri Yöneticisi kanalı değiştiremez.*

---

## 5. Panelde Doğrulama Sırası (Verification Pipeline)

Güncelleme süreci katı ve sıralı bir doğrulama zincirini takip eder. Adımlardan herhangi biri başarısız olursa işlem **kapalı-başarısız (fail-closed)** ilkesiyle durdurulur ve mevcut çalışan sisteme dokunulmaz.

```mermaid
flowchart TD
    A["Worker update.check tetiklenir"] --> B["1. git fetch --tags (Yalnızca etiketler)"]
    B -->|Bağlantı Hatası| ErrAuth["auth_failed / network Olayı Kaydet ve Dur"]
    B -->|Başarılı| C["2. SemVer Aday Etiket Seçimi (Kanal Filtresi)"]
    C -->|Yeni Sürüm Yok| Idle["Beklemeye Geç"]
    C -->|Aday Var| D{"3. Anti-Downgrade Kontrolü"}
    D -->|Aday <= Kurulu Sürüm| RejectDowngrade["Downgrade Engellendi - Dur"]
    D -->|Aday > Kurulu Sürüm| E{"4. Kriptografik İmza Doğrulaması"}
    E -->|İmzasız / Geçersiz Anahtar| RejectSig["verify_failed Uyarısı - Dur"]
    E -->|Geçerli İmza| F{"5. Sistem ve Ortam Uyumluluğu"}
    F -->|PHP / Uzantı Uyumsuz| RejectEnv["Uyumsuz Ortam Uyarısı - Dur"]
    F -->|Uyumlu| G["6. Güvenli Hazırlık Dizinine Çıkarma (git archive)"]
    G -->|Zip-Slip / Symlink Tehdidi| RejectSecurity["Güvenlik İhlali - Dur"]
    G -->|Temiz| H["Hazırlık Tamamlandı -> Bakım Penceresini Bekle"]
```

### Adım Adım Doğrulama Detayları:
1. **`git fetch --tags`:** Çalışma dizinine dokunmadan yalnızca etiket metaverilerini ve commit nesnelerini çeker.
2. **SemVer Aday Seçimi:** Seçili kanalın kurallarına göre kurulu sürümden daha yüksek en büyük sürüm belirlenir.
3. **Anti-Downgrade Kontrolü:** Aday sürüm kurulu sürümden küçük veya eşit olamaz. Etiket silinip aynı adla farklı bir commit'e kaydırılmışsa commit SHA takibi ile tespit edilir ve reddedilir.
4. **İmza Doğrulaması:** `git verify-tag` komutu gömülü `allowed_signers` dosyası ile yürütülür. İmzasız veya yetkisiz anahtarla imzalanmış commit'ler kesinlikle reddedilir.
5. **Ortam Uyumluluğu:** Sürüm paketindeki `app/config.php` veya `manifest.json` incelenerek PHP sürümü (`PHP_VERSION_ID`), gerekli uzantılar (`pdo_mysql`, `mbstring`, `openssl` vb.) ve disk alanı kontrol edilir.
6. **Güvenli Çıkarma (`git archive`):** Çalışma ağacında `git pull` veya `git checkout` yapılmaz. Doğrulanan etiket `git archive` ile izole bir geçici dizine (`storage/tmp/update_staging_...`) açılır.
   - Kök dizin dışına taşma (Path Traversal / Zip-Slip) kontrol edilir.
   - Symlink (sembolik link) dosyaları güvenlik gereği ayıklanır veya reddedilir.
   - Korunan yollar (`storage/`, `app/config.local.php`, `.env`) çıkarma işleminden hariç tutulur.

---

## 6. Uygulama ve Rollback Planı

### A. Uygulama Önkoşulları ve Bakım Penceresi
- **Worker Eşzamanlılık Koruması:** Güncelleme işlemi web isteği içinde değil, arka plan worker (`app/bin/worker.php`) bağlamında çalışır. MySQL `GET_LOCK('m2p_updater', 0)` ve yerel dosya kilidi (`storage/tmp/updater.lock`) ile çift çalışma engellenir.
- **Bakım Penceresi:** Güncellemeler müşteri Yöneticisi'nin seçtiği zaman aralığında (varsayılan `04:00 - 06:00`) uygulanır. Aktif bir build, derleme veya yedekleme işlemi varsa güncelleme ertelenir.
- **Sistem Yöneticisi İstisnası:** `sistem` rolü acil durumlar için "Şimdi Uygula" tetikleyicisi kullanabilir.

### B. Yedekleme ve Atomik Değiştirme
1. **Ön Yedekleme:**
   - Değiştirilecek mevcut PHP ve JS dosyaları `storage/backups/pre_update_vX.Y.Z.tar.gz` olarak arşivlenir.
   - Eğer yeni sürümde veritabanı migration'ları varsa, veritabanının anlık SQL yedeği alınır.
2. **Korunan Yolların Dokunulmazlığı:**
   - `storage/` dizini (oturumlar, loglar, anahtarlar, yedekler)
   - `app/config.local.php` (veritabanı şifreleri, portlar)
   - `.env` ve müşteri sertifikaları
   Asla silinmez, üzerine yazılmaz. Müşteri tarafından kaynak kodda yerel değişiklik yapılmışsa tespit edilir ve pre-update yedeğinde saklanır.
3. **Atomik Dosya Geçişi:**
   Hazırlık dizinindeki doğrulanmış dosyalar sırayla kopyalanır. Değiştirilen dosyalar işlem günlüğüne (`storage/tmp/update_manifest.log`) yazılır.

### C. Doğrulama ve Otomatik Rollback
Güncelleme dosyaları yerleştirildikten hemen sonra arka planda dahili sağlık kontrolü çalıştırılır:
1. `php -l` ile tüm PHP dosyalarının sözdizimi taranır.
2. `Db::migrate()` çalıştırılarak yeni migration'lar uygulanır.
3. Dahili HTTP sağlık kontrolü (Login sayfası ve `api/health` uç noktası HTTP 200 dönüyor mu?) doğrulanır.
4. **Hata Durumunda Rollback:**
   - Herhangi bir adım hata verirse, `update_manifest.log` ve `pre_update` yedeği kullanılarak eski dosyalar geri yüklenir.
   - Eğer DB migration yarıda kaldıysa, migration kurtarma günlüğü işletilir.
   - Olay merkezine `CRITICAL` önem derecesinde `update_rollback_executed` olayı yazılır.
   - Panel eski sürümde kesintisiz çalışmaya devam eder.
5. **Başarı Durumu:**
   - Yeni sürüm numarası ve commit SHA'sı `update_history` tablosuna kaydedilir.
   - Olay merkezine `INFO` önem derecesinde güncelleme başarı kaydı düşülür.
   - Geçici hazırlık dizinleri temizlenir.

---

## 7. Kimlik Bilgisi Sağlığı ve Sessiz Kopmayı Önleme

Deploy anahtarı silindiğinde veya ağ kesintisi olduğunda müşterinin aylarca güncelleme almadan sessizce geride kalmasını önlemek için:

1. **Denetim Durumları:**
   Her güncelleme denetimi sonucunda durum kaydedilir:
   - `ok`: Kontrol başarılı, depoya erişildi.
   - `auth_failed`: Deploy anahtarı GitHub'dan silinmiş veya yetkisiz.
   - `verify_failed`: İmzası geçersiz veya bozuk sürüm bulundu.
   - `network_failed`: GitHub'a erişilemiyor (DNS, güvenlik duvarı).
   - `git_missing`: Sunucuda `git` kurulu değil veya sürümü yetersiz (< 2.34).
2. **Olay Merkezi Uyarıları:**
   - `auth_failed` veya `verify_failed` tespit edildiği anda Olay Merkezi'ne `CRITICAL` seviyesinde alarm düşer.
   - Son başarılı kontrolden bu yana 24 saat geçtiyse Sistem Yöneticisi ekranında sarı uyarı rozeti belirir.
3. **Kişisel Erişim Belirteci (PAT / Fine-grained Token) Desteği:**
   Deploy key yerine PAT kullanılmışsa, token bitiş tarihine 30 gün, 14 gün ve 7 gün kala otomatik uyarı bildirimleri üretilir.
4. **Anahtar Döndürme (Rotation):**
   Sistem Yöneticisi tek tıklamayla yeni bir Ed25519 anahtar çifti oluşturabilir. Yeni açık anahtar GitHub'a eklendikten sonra "Bağlantıyı Test Et" butonu ile doğrulanır ve eski anahtar güvenle sistemden silinir.

---

## 8. Rol Bazlı Yetkilendirme Matrisi

| Yetki / Ekran Alanı | `sistem` (Sistem Yöneticisi) | `admin` (Müşteri Yöneticisi) | `operator` | `viewer` |
| :--- | :---: | :---: | :---: | :---: |
| **Kurulu Sürümü Görme** | Evet | Evet | Evet | Evet |
| **Son Kontrol Durumu ve Changelog** | Evet | Evet | Hayır | Hayır |
| **Bakım Penceresi Seçimi (Saat aralığı)** | Evet | Evet | Hayır | Hayır |
| **Dağıtım Kanalı Seçimi (`stable` / `beta`)** | Evet | **Hayır** (Erişemez) | Hayır | Hayır |
| **Kontrol Sıklığı Ayarlama (15-1440 dk)** | Evet | **Hayır** (Erişemez) | Hayır | Hayır |
| **"Şimdi Kontrol Et / Şimdi Uygula"** | Evet | **Hayır** (Salt okunur) | Hayır | Hayır |
| **Deploy Anahtarı Parmak İzi & Bağlantı Testi** | Evet | **Hayır** (Görünmez) | Hayır | Hayır |
| **Yeni Deploy Anahtarı Üretme / Döndürme** | Evet | **Hayır** (Görünmez) | Hayır | Hayır |
| **`sistem` Kullanıcılarını Görme/Yönetme** | Evet | **Hayır (Listede gizlenir, düzenlenemez)** | Hayır | Hayır |

> [!IMPORTANT]
> **Sunucu Tarafı Güvenlik:** Müşteri Yöneticisi (`admin`) API üzerinden `POST updates/check`, `POST updates/apply`, `POST updates/channel` veya `POST updates/key` istekleri gönderirse, istekler sunucu tarafında HTTP 403 `forbidden` ile kesin olarak reddedilir. Yetki kontrolleri arayüz gizlemesine değil, `Users::can()` ve API katmanına dayanır.

---

## 9. Kabul Kriterleri ve Doğrulama Test Planı

Faz 8 kodlaması tamamlandığında `tests/UpdateSystemTest.php` suite'inde aşağıdaki test senaryoları koşulacaktır:

1. **İmza Doğrulama Testleri:**
   - Geçerli `allowed_signers` anahtarıyla imzalanmış test etiketinin başarıyla doğrulanması.
   - İmzasız etiketin (`unsigned`) reddedilmesi ve `verify_failed` olayı üretilmesi.
   - Bilinmeyen veya yetkisiz anahtarla imzalanmış etiketin reddedilmesi.
2. **Anti-Downgrade Testleri:**
   - Kurulu sürümden daha eski bir sürümün (`v1.0.0` kurulu iken `v0.9.0`) reddedilmesi.
   - Aynı sürümün (`v1.0.0` üzerine `v1.0.0`) tekrar yüklenmesinin engellenmesi.
3. **Güvenlik & Yol İzolasyonu Testleri:**
   - Paket içerisindeki path traversal (`../../etc/passwd`) girişiminin yakalanması.
   - Paket içerisindeki symlink bağlantılarının ayıklanması.
   - `storage/`, `.env` ve `app/config.local.php` dosyalarının üzerine yazılmasının engellenmesi.
4. **Yetkilendirme Sınırları Testleri:**
   - `admin` rolünün `sistem` kullanıcılarını listeleyemediğinin, düzenleyemediğinin veya silemediğinin kanıtlanması.
   - `admin` rolünün güncelleme anahtarı veya kanal değiştirme API uç noktalarına erişemediğinin (`403 Forbidden`) kanıtlanması.
5. **Eşzamanlılık ve Kilit Testi:**
   - Aynı anda iki güncelleme işlemi tetiklendiğinde ikincisinin kilit (`task_locked`) ile engellenmesi.
6. **Rollback ve Kurtarma Testi:**
   - Yapay olarak bozuk bir güncelleme paketi (PHP syntax error içeren) enjekte edildiğinde sistemin pre-update yedeğine geri döndüğünün (rollback) ve panelin çalışır kaldığının kanıtlanması.
7. **CSV / Log Maskeleme Testi:**
   - Deploy anahtarı veya token değerlerinin loglarda veya hata mesajlarında maskelendiğinin doğrulanması.
