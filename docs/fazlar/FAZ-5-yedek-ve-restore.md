# FAZ 5 — Otomatik yedekleme ve geri yükleme doğrulaması

AGENTS.md'yi oku. `Operations::backupsList/backupCreate/backupDelete/backupRestore` genişletilir; mevcut `admin_panel.py bak1/bak2` akışı ve yedek klasörleri korunur.

## Yapılacaklar
1. Zamanlanmış yedek (worker, Faz 2): dosya, veritabanı ve yapılandırma yedekleri ayrı türler. Saklama süresi ve yedek sayısı politikası (0 = kapalı); otomatik temizlik YALNIZCA panelin kendi yedek klasörlerinde.
2. Her yedek için SHA-256 manifesti; bütünlük kontrolü.
3. Yedek doğrulama: arşiv içeriği okunabilir mi, SQL dump okunabilir mi, beklenen dosya/tablolar var mı.
4. **Restore testi:** yalnızca izole geçici ortamda; veritabanı için YALNIZCA `m2restore_test_` önekli geçici DB'ye yükle, silme işlemi de yalnızca bu önekle sınırlı. Üretim verisinin üzerine otomatik test yazma. Disk alanı ön kontrolü. Sonuç ve doğrulama hataları kaydedilir.
5. Gerçek geri yükleme: açık onay + öncesinde otomatik güvenlik yedeği; yol doğrulaması Faz 1'deki `realpath` kuralıyla.
6. Yedek ve geri yükleme geçmişi (audit + `task_runs`); başarısız yedek olay merkezine düşer.
7. Yedekler hassas veridir: erişim yetkisi (İzleyici erişemez), parola/token log'a yazılmaz. MySQL kimliği `Mysql::prepare` seçenek dosyasıyla (komut satırında parola yok).

## Kabul kriterleri
- Bozuk arşiv, eksik tablo, disk dolu, yanlış önekli DB senaryoları test edilir (fixture/mock).
- Silme politikası yalnızca izinli klasörlerde çalışır (test).

## Onay kapısı
Rapor ver ve dur.
