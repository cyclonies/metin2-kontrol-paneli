# FAZ 2 — Arka plan çalışanı (worker)

AGENTS.md'yi oku. Faz 3, 5 ve 7 bu faza dayanır.

## Neden
Mevcut watchdog yalnızca tarayıcıda sayfa açıkken çalışır. Alarm, yedek, rapor ve planlı görevler için panelden bağımsız bir çalışan gerekir.

## Yapılacaklar
1. `app/bin/worker.php` (yalnızca CLI): kayıtlı görevleri sırayla çalıştırır, bir turda biter (cron/zamanlayıcı tekrar çağırır).
2. Çalıştırma biçimleri ve belgeleri (KURULUM.md): Linux/FreeBSD `cron` veya systemd timer, Docker için ayrı `worker` servisi (`docker-compose.yml`), Windows/Laragon için Görev Zamanlayıcı.
3. Eşzamanlılık: MySQL `GET_LOCK` (görev başına) + azami çalışma süresi; çakışan çalışma atlanır.
4. Yeni migration: `scheduled_tasks` (ad, aktif, sıklık, son çalışma, son sonuç, hata sayısı, sonraki deneme) ve `task_runs` (başlangıç, bitiş, durum, kısa çıktı). Tüm zamanlar UTC.
5. Kontrollü retry (üstel bekleme, azami deneme), hata sayacı, görev çıktısında gizli bilgi maskeleme.
6. Mevcut watchdog mantığını (`Operations::watchdogInspect`) worker görevi olarak da çalıştır; mevcut tarayıcı davranışı ve API değişmesin.
7. Worker sağlığı: son çalışma zamanı panelde görünsün; worker 2 aralıktan uzun süre çalışmazsa uyarı üret (Faz 3 olay merkezine bağlanacak).
8. Worker sunucuya yalnızca mevcut `Ssh::connect()` altyapısıyla bağlanır; yeni kimlik bilgisi saklamaz.

## Kabul kriterleri
- İki worker aynı anda başlatılınca görev yalnızca bir kez çalışır (test).
- Zaman aşımı ve retry testleri; maskeleme testi.
- Panel worker olmadan da (mevcut davranışla) çalışmaya devam eder.

## Onay kapısı
Rapor ver ve dur.
