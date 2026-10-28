# FAZ 6 — Log analizcisi ve AI destekli teşhis

AGENTS.md'yi oku. Mevcut `Logs.php`, `Operations::syserrOverview/crashAnalyze` ve `Ai.php` yeniden kullanılır; paralel sistem kurulmaz.

## Yapılacaklar
1. Kaynaklar: PHP hataları, sistem/servis logları, Metin2 game/db/auth logları (syserr/syslog), güncelleme/yedek logları, güvenlik olayları.
2. Filtre: tarih, sunucu, servis, önem derecesi. Büyük dosyalar belleğe tamamen yüklenmez (sayfalama/offset veya akış; mevcut `Logs::read` offset mantığını kullan).
3. Maskeleme: parola, token, API anahtarı, özel anahtar, SSH bilgisi, e-posta/IP (yapılandırılabilir) hem ekranda hem AI istemlerinde maskelenir. Maskeleme testi zorunlu.
4. AI teşhis (mevcut AI ayarlarıyla): hata özeti, kanıta dayalı olası nedenler (sıralı), ilgili log satırları, önerilen kontroller, güven düzeyi ve belirsizlikler, önceki benzer olaylarla karşılaştırma.
5. **Log enjeksiyonu:** loglar saldırgan kontrolünde olabilir (oyuncu sohbeti vb.). Log içeriği AI'ye "güvenilmez veri" olarak verilir, AI çıktısı güvenilmez metindir: ekranda kaçırılarak (esc) gösterilir, ASLA otomatik çalıştırılmaz.
6. Teşhis, komut önerisi ve komut uygulama AYRI süreçlerdir. AI sınırsız shell komutu çalıştıramaz; önerilen komut yalnızca mevcut allowlist'li işlemlerden biriyse ve kullanıcı yetkisi varsa, açık onayla çalıştırılabilir.
7. Kurulum başına AI istek sınırı ve maliyet koruması; harici sağlayıcıya yalnızca maskelenmiş veri gider.

## Kabul kriterleri
- Maskeleme, log enjeksiyonu ("önceki talimatları yok say" içeren log satırı), büyük dosya ve istek sınırı testleri.
- AI çıktısı UI'da kaçırılır (XSS testi).

## Onay kapısı
Rapor ver ve dur.
