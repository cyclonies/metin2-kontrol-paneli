# FAZ 7 — Planlı görevler ve raporlama

AGENTS.md'yi oku. Faz 2'deki worker ve `scheduled_tasks` altyapısı kullanılır; ikinci bir zamanlayıcı kurulmaz.

## Yapılacaklar
1. Panelde "Planlı Görevler" sayfası: sağlık kontrolü, yedekleme, yedek bütünlük testi, güncelleme kontrolü, log analizi, güvenli geçici dosya temizliği (yalnızca `storage/tmp` ve panelin kendi artıkları), rapor üretimi.
2. Her görevde: aktif/pasif, sıklık, son çalışma, sonuç, hata sayısı, kontrollü retry, "şimdi çalıştır" (yetkili rol, tekrar tıklamaya karşı korumalı), aynı görevin eşzamanlı çalışmasını engelleme.
3. Raporlar (gerçek veriden): çalışma süresi ve kesintiler, CPU/RAM/disk eğilimleri, servis çökme geçmişi, yedek başarı oranı, güncelleme geçmişi, güvenlik olayları, görev sonuçları. Sahte/demo veri YOK.
4. Dışa aktarma: CSV'de formül enjeksiyonu koruması (`=`, `+`, `-`, `@`, sekme ile başlayan hücrelerin önüne `'`), UTF-8 BOM (Excel için).
5. Rapor erişimi rol bazlıdır; raporlarda gizli bilgi bulunmaz.

## Kabul kriterleri
- Idempotency, eşzamanlılık, retry, CSV enjeksiyonu testleri.
- Boş veri ve eksik veri durumları UI'da doğru gösterilir.

## Onay kapısı
Rapor ver ve dur.
