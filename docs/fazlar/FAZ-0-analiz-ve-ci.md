# FAZ 0 — Analiz, geri dönüş noktası, test ve CI altyapısı

AGENTS.md'yi oku. Bu fazda ürün davranışı DEĞİŞMEZ.

## Yapılacaklar
1. Git durumunu kontrol et. Depo yoksa `git init`, `.gitignore`'a uy (storage/ içeriği, `app/config.local.php`, `app.key` hariç), `baseline` commit at. Varsa commit edilmemiş değişikliklere dokunma ve baseline etiketi koy.
2. Özellik envanteri çıkar: `docs/ENVANTER.md` (rota tablosu, rol-yetki matrisi, modüller, DB tabloları, ayarlar, dış bağımlılıklar).
3. Test altyapısı kur (dev bağımlılığı): PHPUnit, PHPStan, `composer test` ve `package.json` içinde docker gerektirmeyen test betiği.
4. CI (GitHub Actions): `php -l`, `node --check`, PHPUnit, PHPStan, `composer audit`, `npm audit`, gitleaks (mevcut `.gitleaks.toml`'a uy), CodeQL. Action'ları commit SHA'sına sabitle.
5. Rota-tablosu testi: her `perm` değeri `Users` rol listelerinde var mı; durum değiştiren GET rotası var mı (bilinen istisnalar listelensin).
6. Mevcut hataları test yazmadan DÜZELTME; yalnızca listele (Faz 1 düzeltir).

## Kabul kriterleri
- `composer test` ve CI yeşil; hiçbir ürün davranışı değişmedi.
- `docs/ENVANTER.md` gerçek koddan üretildi.

## Onay kapısı
Rapor ver ve dur.
