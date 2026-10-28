# Uygulama sırası ve kullanım

## Nasıl kullanılır
1. `AGENTS.md` dosyasını proje köküne, `docs/` klasörünü proje köküne kopyalayın.
2. Codex'e her seferinde YALNIZCA bir faz verin:
   `AGENTS.md'yi ve docs/fazlar/FAZ-N-....md dosyasını oku, yalnızca bu fazı uygula.`
3. Faz raporunu okuyun, onaylayın, sonra bir sonraki faza geçin.

## Sıra
0 → 1 → 2 → 3 → 4 → 5 → 6 → 7 → 8

| Faz | Konu | Not |
|---|---|---|
| 0 | Analiz, git, test ve CI | Davranış değişmez |
| 1 | Güvenlik + imza/kilit temizliği | Kritik açıklar kapanmadan ilerleme |
| 2 | Arka plan çalışanı (worker) | 3, 5, 7, 8 buna dayanır |
| 3 | İzleme ve olay merkezi | |
| 4 | Servis yöneticisi ve CH haritası | |
| 5 | Yedek ve restore doğrulaması | |
| 6 | Log analizi ve AI teşhis | |
| 7 | Planlı görevler ve raporlama | |
| 8 | Özel GitHub'dan imzalı otomatik güncelleme | Önce tasarım onayı; staging şart |

## Faz 8 için sizden gerekenler
- GitHub'da depo ve korumalı etiket kuralları.
- AGENTS.md §9 madde 5: erişim yöntemi kararı (A: sunucuda SSH deploy anahtarı, B: herkese açık imzalı paket).
- Kendi `sistem` kullanıcınızın oluşturulması (müşteri Yöneticisi bu rolü atayamaz).
- İmza anahtar çiftinin sizin tarafınızdan (tercihen çevrimdışı) üretilmesi ve yedeklenmesi; açık anahtarın koda eklenmesi.
- Her yeni müşteri için: panelde üretilen açık anahtarı GitHub'a salt okunur deploy key olarak ekleme (müşteri başına ayrı).
- Faz 0-7 bitmeden Faz 8'e geçmeyin; güncelleyici, worker ve olay merkezine dayanır.

## Kaldırılan
Merkezi kontrol düzlemi/lisans fazı kaldırıldı (lisans sistemi yok). İleride müşteri başına sürüm görünürlüğü veya askıya alma istenirse ayrı bir faz olarak eklenir.
