# FAZ 4 — Servis yöneticisi ve CH sağlık haritası

AGENTS.md'yi oku. Mevcut `Control.php`, `Profile.php`, `Detect.php`, `Status.php` genişletilir; Auth/DB/game/channel başlatma akışları (AGENTS.md §5) DEĞİŞMEZ.

## Yapılacaklar
1. Sabit yol/servis adı varsayma; bileşenleri mevcut Profile (core listesi) üzerinden yapılandırılabilir tanımla (Auth, DB, game, channel/CH, diğer).
2. Servis kartı: durum, process kimliği, başlangıç zamanı ve çalışma süresi, son hata, ilgili loglar, bağımlılıklar (örn. DB → Auth → game), işlem geçmişi (mevcut `Audit` üzerinden).
3. Başlat/durdur/yeniden başlat: mevcut `Control` akışını kullan; komutlar allowlist; bağımlılık sırası uyarısı; aynı anda tekrar tıklamayı engelle; riskli işlemde açık onay.
4. **CH sağlık haritası:** her kanal için üç AYRI katman: (a) process çalışıyor mu, (b) port dinliyor mu, (c) uygulama seviyesi belirti (son syserr/syslog hatası, çökme/core, çalışma süresi). Port açık olması tek başına "sağlıklı" demek DEĞİLDİR; üç katman ayrı gösterilir.
5. Çökme/core tespiti mevcut `crashList` ile entegre; yeniden başlatma otomasyonu yalnızca mevcut watchdog ayarına bağlı.
6. Olaylar Faz 3 olay merkezine yazılır.

## Kabul kriterleri
- Servis/CH durum ayrıştırıcıları fixture ile test edilir; üç katman ayrımı testlidir.
- Gerçek oyun sunucusunda canlı test yapılamadıysa raporda açıkça belirtilir.

## Onay kapısı
Rapor ver ve dur.
