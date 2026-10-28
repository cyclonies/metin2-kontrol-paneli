# FAZ 3 — Canlı sunucu izleme ve olay/alarm merkezi

AGENTS.md'yi oku. Önceki fazlar tamamlanmış olmalı. Mevcut `Status.php`, `Operations::performanceStats` ve `Logs.php` genişletilir; ikinci bir izleme sistemi kurulmaz.

## Yapılacaklar
1. Ölçümler (SSH üzerinden, mevcut profil/sunucu bağlantısıyla): CPU ve load average, RAM/swap, disk (kullanım ve boş alan), ağ trafiği, SSH erişilebilirliği, process/servis durumları, yapılandırılmış oyun portları, son kontrol zamanı.
2. Komutlar FreeBSD öncelikli (`sysctl`, `top`, `netstat`, `df`), Linux ikincil. Çıktı ayrıştırıcıları saf fonksiyon olsun ve gerçek sunucu olmadan **fixture** dosyalarıyla test edilsin.
3. Örnekleme aralığı, komut zaman aşımı ve cache. Sunucuyu yormayacak sıklık; worker (Faz 2) toplar, panel cache'ten okur.
4. Veri alınamazsa eski metriği canlıymış gibi gösterme: "son güncelleme" zamanı ve bağlantı sorunu belirtilir.
5. Olay merkezi (yeni migration `events`): servis çökmesi, SSH erişim kaybı, disk/RAM/CPU eşiği, güncelleme başarısızlığı, yedek hatası, güvenlik olayı, worker durması. Alanlar: tür, önem, kaynak, eşik, ilk/son görülme, tekrar sayısı, durum (açık/onaylandı/çözüldü).
6. Alarm kuralları: eşik, önem derecesi, cooldown, tekrar bildirim aralığı, olay geçmişi. Flapping (sürekli aç-kapa) koruması.
7. Bildirim: yalnızca panel içi olay merkezi uygulanır. `NotificationChannel` arayüzü tanımla (Telegram/Discord/e-posta sonra takılabilsin); gerçek sağlayıcıyı VARMIŞ gibi gösterme.
8. UI: mevcut tasarım dili, boş/yükleniyor/hata durumları, sahte veri yok.

## Kabul kriterleri
- Fixture tabanlı ayrıştırıcı testleri (FreeBSD ve Linux çıktıları); eşik/cooldown/flapping testleri; bayat veri testi.
- İzleme komutları kullanıcı girdisi içermez (allowlist); `Ssh::q` kuralı korunur.

## Onay kapısı
Rapor ver ve dur.
