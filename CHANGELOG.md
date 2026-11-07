# Değişiklik Günlüğü

Sürüm notlarının tamamı `docs/releases/` altında ve GitHub Releases sayfasında tutulur.

## [1.3.0] — Gigabayt ölçeğinde yayın

Client paketleri orijinal haliyle dağıtılıyor (`root.epk` 700 MB ise 700 MB olarak). Yayın
işi artık bu boyutlarda gerçekten tamamlanıyor.

- `publishStart()` + `publishStep()`: yayın süre bütçesine bölünerek yürütülür, istek zaman
  aşımına düşmez. Kesinti olursa aynı sürümle yeniden başlatmak kaldığı yerden devam eder.
- Gerçek ilerleme yüzdesi (işlenen bayt). Yeni uçlar: `autopack/publish/start`, `/step`,
  `/progress`, `/cancel`.
- `.publish-incomplete` işareti: yarım kalmış paket canlıya alınamaz.
- Üretilen her `.lz` dosyası boyut ve başlık doğrulamasından geçer.
- Değişmeyen dosyalar kopyalanmak yerine hardlink ile devralınır (1.19 GB'lık yayın 0.39 sn,
  diskte ek kopya yok). Yetersiz disk alanı ve 32-bit 2 GB sınırı önceden denetlenir.
- 1.19 GB yayın ölçümde 2 MB zirve bellekle tamamlandı.

Ayrıntılar: [`docs/releases/v1.3.0.md`](docs/releases/v1.3.0.md)

## [1.2.0] — AutoPack onaylı yayın akışı

Paketleme artık güncellemeyi canlıya almıyor. Hazırlanan sürüm onay bekler, oyuncular
görmez; yalnızca panelden **Canlıya Al** denildiğinde launcher'a düşer.

- `publish()` sürümü hazırlar ve `pending_version` olarak işaretler; launcher'ın okuduğu
  `crcversion` değerine dokunmaz.
- Yeni `activate()` tek işi yapar: `crcversion` değerini yeni sürüme çevirir. `rollback()`
  da aynı yoldan geçer.
- Yeni API ucu: `POST autopack/activate`. Panelde "Onay bekliyor" rozeti ve "Canlıya Al" düğmesi.
- `writeConfigXml()` var olan `metin2torrent.config.xml` ayarlarını korur; yalnızca
  `crcversion` ve `crcpatch_url` güncellenir.
- `mt2lz` ikilisi kullanılmadan önce o makinede çalıştığı doğrulanır; yanlış mimaride
  derlenmiş ikili atılıp kaynaktan yerel olarak derlenir.
- Test koşucusu `setUp()` metodunu çağırmıyordu (düzeltildi). AutoPack testleri artık
  gerçek `storage/patch/public` ağacını silmiyor.

Ayrıntılar: [`docs/releases/v1.2.0.md`](docs/releases/v1.2.0.md)

## Daha eski sürümler

v1.1.4 ve öncesi için GitHub Releases sayfasına bakın:
https://github.com/cyclonies/metin2-kontrol-paneli/releases
