# 🛡️ Metin2 Kontrol Merkezi

<p align="center">
  <strong>FreeBSD Tabanlı Metin2 Sunucuları için Gelişmiş Web Yönetim Paneli</strong><br>
  <em>Hızlı, güvenli, modern ve bağımsız sunucu kontrolü, canlı terminal, derleme motoru ve güvenlik otomasyonu.</em>
</p>

<p align="center">
  <img src="https://img.shields.io/badge/PHP-8.1%20%7C%208.2%20%7C%208.3-777bb4?logo=php&logoColor=white" alt="PHP Version">
  <img src="https://img.shields.io/badge/FreeBSD-12%20%7C%2013%20%7C%2014-ab2b28?logo=freebsd&logoColor=white" alt="FreeBSD">
  <img src="https://img.shields.io/badge/CI-GitHub%20Actions-2088FF?logo=githubactions&logoColor=white" alt="CI Status">
  <img src="https://img.shields.io/badge/Tests-97%2F97%20Passing-brightgreen" alt="Tests">
  <img src="https://img.shields.io/badge/License-Proprietary-blue.svg" alt="License">
</p>

---

## 🌟 Öne Çıkan Özellikler

### 💻 1. Canlı Web Terminali (SSH & Tmux)
- **Ek eklentisiz, saf PHP:** Harici `.bat`, daemon veya ekstra port gerektirmez. Web soket yerine uzun süreli optimize edilmiş HTTP akışı (`xterm.js` + `phpseclib3`) ile çalışır.
- **Kesintisiz Oturum (Tmux Entegrasyonu):** Tarayıcı kapansa veya internet kopsa dahi çalışan komutlar arkaplanda sürmeye devam eder; yeniden bağlandığınızda aynı ekrana dönersiniz.
- **Hazır Komut Kütüphanesi:** Sık kullanılan FreeBSD ve Metin2 komutlarını tek tıkla çalıştırma olanağı.

### ⚙️ 2. Game & DB Derleme (Build Engine)
- **Otomatik Algılama:** Kaynak dizinindeki Makefile veya CMake yapılandırmasını otomatik tespit eder.
- **Akıllı Eksik Paket & Makefile Onarımı:** Eksik derleyici (`clang`, `gcc`), kütüphaneler (`boost`, `cryptopp`, `devil`, `lzo`) ve başlık yollarını analiz eder, FreeBSD paket karşılıklarını bulur ve eski sistem yollarını tek tıkla günceller.
- **Güvenli Dağıtım:** Çıkan ikilileri (`game_r`, `db_r`) eski sürümleri otomatik `.bak` olarak yedekleyerek kanallara yerleştirir.
- **Yapay Zekâ Analizi:** Claude / LLM API desteği ile derleme hatalarını analiz edip çözüm önerileri üretir.

### 📦 3. Paket & Sistem Yöneticisi
- **Doğrudan Depo Entegrasyonu:** Sunucunun FreeBSD pkg reposundan veya yerel ports ağacından (`/usr/ports`) kütüphane ve derleyicileri yükleyip kaldırır.
- **Desteği Biten Sürümlere Özel Ports Desteği:** Desteği bitmiş FreeBSD sürümlerinde resmi ports ağacını otomatik açarak kaynaktan derleme imkanı sunar.
- **Kütüphane Koruma (`m2panel-compat`):** Paket güncellemeleri sırasında oyun çekirdeklerinin bağımlı olduğu kütüphaneleri güvenli klasöre yedekleyerek oyunun bozulmasını engeller.

### 🛡️ 4. Güvenlik Merkezi & Güvenlik Duvarı (PF)
- **PF (Packet Filter) Entegrasyonu:** Metin2 sunucuları için optimize edilmiş flood koruması, IP başına bağlantı sınırı ve otomatik kural yükleyici.
- **Otomatik Geri Alma (Fail-Safe):** Yapılan kural değişiklikleri 2 dakikalık test modunda çalışır; bağlantı teyit edilmezse sunucu kendini eski haline döndürür, kilitlenmeyi önler.
- **Kaba Kuvvet Koruması:** SSHGuard, Fail2ban ve `blacklistd` entegrasyonu ile şüpheli IP'leri izleme ve anında engelleme.
- **Güvenlik Taramaları:** `pkg audit`, Lynis, Rootkit Hunter, chkrootkit ve ClamAV ile tek tıkla zafiyet taraması.

### 🔄 5. Güvenli Güncelleme & GitHub Entegrasyonu
- **Tek Tıkla Canlı Güncelleme:** GitHub API ve SSH Deploy Key entegrasyonu ile paneli panel üzerinden güncelleyin.
- **Otomatik Ön-Yedekleme:** Her güncelleme öncesi veritabanı ve dosyaların anlık yedeği alınır.
- **Ed25519 Dijital İmza Doğrulaması:** Yetkisiz veya değiştirilmiş paketlerin yüklenmesi kriptografik imzalar ile engellenir.
- **Yol Geçişi (Path Traversal) & Korumalı Dosya Güvenliği:** `.env`, `app/config.local.php` ve `storage/*` gibi hassas veriler asla ezilmez.

### 👥 6. Çoklu Kullanıcı & Rol Yönetimi
- **Detaylı Yetkilendirme:** Sistem Yöneticisi (`sistem`), Yönetici (`admin`), Operatör (`operator`), İzleyici (`viewer`).
- **2FA (İki Faktörlü Doğrulama):** TOTP (Google Authenticator) ile ekstra güvenlik katmanı.
- **Google OAuth Entegrasyonu:** Yetkili personelin Google hesaplarıyla tek tıkla giriş yapabilmesi.
- **Denetim Kaydı (Audit Log):** Panelde yapılan her kritik işlemi (IP, tarih, kullanıcı, işlem) anlık ve değiştirilemez şekilde kayıt altına alır.

---

## 📋 Sistem Gereksinimleri

### Web Sunucusu (Panelin Çalışacağı Ortam):
- **PHP:** `8.1`, `8.2` veya `8.3`
- **Gerekli PHP Eklentileri:** `pdo_mysql`, `sodium`, `openssl`, `curl`, `mbstring`, `gd`, `zip`
- **Web Sunucu:** Apache (`mod_rewrite` aktif) veya Nginx
- **Veritabanı:** MySQL 5.7+ / MariaDB 10.4+

### Oyun Sunucusu (Yönetilecek Sunucu):
- **İşletim Sistemi:** FreeBSD 11.x, 12.x, 13.x, 14.x (32-bit veya 64-bit)
- **Erişim:** SSH bağlantısı (Root veya `sudo` yetkili kullanıcı)
- **Önerilen Paket:** `pkg install -y tmux`

---

## 🚀 Kurulum

### Adım 1: Projeyi İndirin
```bash
git clone https://github.com/cyclonies/metin2-kontrol-paneli.git
cd metin2-kontrol-paneli
```

### Adım 2: Bağımlılıkları Yükleyin
```bash
composer install --prefer-dist --no-dev --optimize-autoloader
```

### Adım 3: Web Sunucusunu Başlatın
- **Laragon / XAMPP:** Projeyi `www` veya `htdocs` altına taşıyın ve Apache/MySQL servislerini başlatın.
- **Docker:**
  ```bash
  docker compose up -d --build
  ```

### Adım 4: Kurulum Sihirbazını Tamamlayın
Tarayıcınızdan panele gidin:
👉 `http://localhost/kurulum` veya `http://localhost:8080/kurulum` (veya `http://localhost/install.php`)

1. **Gereksinimler:** Ortamınızın PHP eklentileri taranır.
2. **Veritabanı:** MySQL bilgilerinizi girin; panel tabloları otomatik oluşturur.
3. **Yönetici Hesabı:** İlk Sistem Yöneticisi hesabınızı oluşturun.
4. **Oyun Sunucusu:** FreeBSD IP ve SSH bilgilerinizi girip "Bağlantıyı Test Et"e basın.
5. **Tamamla:** Sihirbaz güvenlik için kilitlenir ve doğrudan panele yönlendirilirsiniz.

---

## 🧪 Testleri Çalıştırma

Panel, sıfır hata toleransıyla geliştirilmiş 97 adet otomatik birim ve entegrasyon testine sahiptir.

```bash
php tests/run.php
```

Test çıktısı:
```text
--- Running Kontrol Merkezi Unit Tests ---

  ✔ ApiAuthTest::testLoginWithValidCredentials
  ✔ ServerConnectionTest::testSshConnectionSuccess
  ✔ UpdateSystemTest::testValidateManifestStructure
  ✔ SecurityAndFilesTest::testPathTraversalProtection
  ...
  -----------------------------------------
  Total: 97 | Passed: 97 | Failed: 0
```

---

## 📁 Proje Dizin Yapısı

```text
├── api/                  # REST API uç noktaları
├── app/
│   ├── src/              # PHP çekirdek sınıfları (M2 Namespace)
│   │   ├── Auth.php      # Kimlik doğrulama, oturum ve 2FA
│   │   ├── Db.php        # Veritabanı katmanı ve migrasyonlar
│   │   ├── Ssh.php       # FreeBSD SSH & SFTP motoru
│   │   ├── Updater.php   # GitHub canlı güncelleme sistemi
│   │   └── Users.php     # Rol ve izin yönetimi
│   └── catalog.json      # Yerel paket ve araç kataloğu
├── assets/               # CSS, JavaScript (panel.js) ve görseller
├── storage/              # Yedekler, geçici dosyalar ve anahtarlar
├── tests/                # Otomatik test paketi
├── install.php           # İlk kurulum sihirbazı
├── panel.php             # Ana yönetim konsolu
└── docker-compose.yml    # Docker çalıştırma profili
```

---

## 🚀 Yeni Özellikler ve Kullanım Notları

### 1. Kanal Bazlı Seçici Durdurma ve Yeniden Başlatma
- **Kanal Seçimi:** Yönetim arayüzünde "Kapat" veya "Yeniden Başlat" seçeneklerinde belirli kanallar seçilebilir (ör. `ch1`, `ch1,ch2` veya `1,2`).
- **Güvenli Sinyal:** Çekirdekler `kill -9` yerine yalnızca `kill -INT` (`SIGINT`) ile durdurulur; veri kaybı önlenir.
- **DB ve Auth Korunması:** DB ve Auth çekirdekleri kanal kapatma akışlarında ASLA kapatılmaz.
- **Elle Kapatma Koruyucusu (Manual Stops):** Bir kanal operatör tarafından bilerek kapatıldığında, `manual_stops` tablosuna 30 dakikalık TTL ile kaydedilir. Watchdog bu süre zarfında bu çekirdekleri "çökmüş" saymaz ve otomatik yeniden başlatmaz.

### 2. Çökme Kök Neden Gruplama ve Core Analizi
- **Normalleştirilmiş İmzalar:** Core dump dosyaları GDB/LLDB ile analiz edilir; bellek adresleri sıfırlanarak ve sinyaller ayıklanarak çökmeler `crash_groups` altında tekilleştirilir.
- **Dağıtım (Deploy) İlişkilendirmesi:** Çökmenin son binary derlemesi veya güncelleme sonrasında başlayıp başlamadığı otomatik tespit edilir.
- **Tekrarlama Eşiği:** Aynı çökme 1 saat içinde 3 kez tekrarlarsa kritik olay (`Events::record`) tetiklenir.

### 3. Birleşik Olay Zaman Çizelgesi (Event Timeline)
- **Tek Kronoloji:** Sistem alarmları, denetim (audit) logları, zamanlanmış görevler (worker), panel güncellemeleri ve operatör notları tek bir zaman akışında birleştirilir.
- **CSV Dışa Aktarımı:** Formül enjeksiyonuna karşı (`=`, `+`, `-`, `@` karakterleri filtrelenerek) güvenli CSV indirme olanağı.
- **Operatör Notları:** Yetkili operatörler sistem akışına manuel not düşebilir.

### 4. Kaynak İzleme ve Bellek Sızıntısı Tespiti
- **Periyodik Örnekleme:** 10 dakikada bir çekirdek bazında RSS/VSZ bellek kullanımı `process_samples` tablosuna yazılır.
- **Lineer Regresyon Analizi:** Süreç çalışma süresi (`etime`) sıfırlandığında yeniden başlama penceresi ayrılır ve saf regresyon eğimi (`slope`) ile bellek sızıntısı hesaplanır.

### 5. Disk ve ZFS Sağlığı
- **Salt-Okunur İnceleme:** ZFS havuzları (`zpool status`), doluluk oranları ve SMART sağlık çıktıları incelenir.
- **Anlık Görüntü (Snapshot) Önerisi:** Tehlikeli durum tespit edildiğinde doğrudan çalıştırılabilir ve kopyalanabilir `zfs snapshot` önerisi üretilir (panel otomatik çalıştırmaz).

### 6. Başlatma Öncesi Sağlık Kontrolü (Preflight)
- **7 Adımlı Kontrol:** Sunucu başlatılmadan veya yeniden başlatılmadan önce;
  1. Disk Boş Alanı (500 MB altı hata, %95 üstü hata, %85 üstü uyarı)
  2. Veritabanı Erişimi (MySQL/MariaDB soket veya TCP erişimi)
  3. Port Çakışması (Dinleyen portun açık olup olmadığı)
  4. Dosya ve İzin Varlığı (`game`, `db`, `CONFIG` dosyalarının `stat` kontrolü)
  5. Süreç Durumu (Çekirdeğin halihazırda çalışıp çalışmadığı)
  6. Bakım Modu Kilidi
  7. Son 1 Saatlik Çökme Özeti
- **Kullanıcı Onayı:** Hata veya uyarı durumunda operatörün onay vermesi için bilgilendirici modal açılır ("Yine de Başlat" seçeneğiyle).

### 7. Sunucu Kimlik Kartı ve Bütünlük Denetimi
- **Sistem İmzası:** Donanım (CPU, RAM), OS/Kernel, ağ arayüzleri, dinleyen portlar, kurulu paketler, crontab ve oyun çekirdeklerinin SHA256 bütünlük imzaları tek ekranda toplanır.
- **Ayar Güvenliği:** Yapılandırma dosyalarının yalnızca adı ve SHA256 hash'i saklanır; içerik veya parola asla depolanmaz.
- **Diff Motoru:** İki anlık görüntü arasındaki paket, binary, port ve cron farkları tek tıkla incelenebilir.
- **Dışa Aktarma:** Kimlik kartı Markdown veya JSON formatında tek tıkla indirilebilir.

### 8. CLI Çevrimdışı Harici Yedek Çözücü
- Harici yedekler X25519 açık anahtar mühürleme ve Libsodium secretstream ile parçalı şifrelenir.
- Çözmek için panele ihtiyaç duyulmaz; bağımsız CLI aracı kullanılabilir:
  ```bash
  php app/bin/decrypt-backup.php --key=private_key.hex backup.json output.tar.gz
  ```

---

## 🔒 Güvenlik Uyarıları
- `storage/app.key` dosyasını asla silmeyin veya açıkta paylaşmayın. Bu anahtar kayıtlı SSH şifrelerinizi ve 2FA verilerinizi şifrelemektedir.
- Canlı ortama çıkarken mutlaka **HTTPS** kullanınız.
- `.env` ve `app/config.local.php` dosyalarınız `.gitignore` ile korunmaktadır.

---

<p align="center">
  Geliştirici & Bakım: <strong>cyclonies</strong><br>
  Metin2 Kontrol Merkezi Projesi © 2026
</p>
