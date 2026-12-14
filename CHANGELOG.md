# Değişiklik Günlüğü

Sürüm notlarının tamamı `docs/releases/` altında ve GitHub Releases sayfasında tutulur.

## [1.5.10] — Proto Denetimi: listeden satır bazında "Düzelt"

- **Proto Denetimi'nde satır bazında düzeltme:** denetim listesindeki her sorunun yanında **Düzelt** düğmesi var (`files.write` yetkisi). Satır sütun adlarıyla açılır, ne yapılacağı seçilir, kaydetmeden önce önce/sonra önizlemesi gösterilir (`GET proto/fix-plan`, `POST proto/fix` + `dry_run`).
  - **Sütun sayısı:** fazla sütunda hangi sütunun silineceği, eksik sütunda hangi konuma hangi değerin ekleneceği seçilir. En yakın sağlam satıra göre öneri işaretlenir; sonuçları farklı eşit öneriler varsa seçim kullanıcıya bırakılır. Aynı sütun sayısındaki diğer satırlara toplu uygulanabilir ("önerisi aynı olanları seç").
  - **Tekrar / çakışma:** aynı vnum'u kullanan satırlar ve farklı oldukları sütunlar yan yana gösterilir; her satır için "kalsın / sil / vnum değiştir" seçilir (boş vnum önerilir, en az bir satır kalmak zorunda).
  - **Geçersiz vnum:** yeni vnum verilir ya da satır silinir.
  - **Yetim isim:** isim dosyasından silinir ya da bir şablon satır kopyalanarak proto'ya eklenir.
  - **İsmi yok:** isim dosyasına vnum sırasına göre isim satırı eklenir.
- Her işlem satırın kimliğiyle gelir; dosya arada değiştiyse hiçbir şey yazılmaz (409). Kullanılan bir vnum'a taşıma, başlık satırına dokunma ve aynı satıra iki işlem reddedilir. Kodlama, satır sonları ve dokunulmayan baytlar korunur; kayıttan önce `.m2panel.bak` yedeği alınır ve işlem denetim kaydına `proto.fix` olarak yazılır.
- Denetim temiz çıktığında eski sorun listesi bellekte kalıyordu; artık sıfırlanıyor.

## [1.5.9] — Proto Denetimi: item_proto / mob_proto yapı kontrolü ve güvenli alan düzeltme

- **Proto Denetimi (yeni sayfa):**
  - `item_proto.txt` / `mob_proto.txt` taranır: başlıkla tutmayan sütun sayısı, geçersiz vnum, tekrar eden vnum ve çakışan aralıklar, `*_names.txt` ile uyumsuz (ismi olmayan / yetim) kayıtlar listelenir (`GET proto/check`).
  - vnum veya isimle arama; satır sütun adlarıyla açılır ve tek alan düzeltilebilir (`GET proto/find`, `POST proto/save`, `files.write` yetkisi ve denetim kaydı ile).
  - Kayıt yalnızca değişen alanı yazar, dosyanın kodlaması korunur; öncesinde `.m2panel.bak` yedeği alınır (Dosya Diff ile karşılaştırılabilir). Sekme/satır sonu içeren, boş veya bu arada değişmiş alanlar reddedilir.
- **Düzeltme:** Güvenlik puanı rozetindeki tanımsız `badge--warn` sınıfı `badge--warning` olarak düzeltildi.

## [1.5.8] — Çökme gruplarını silme özelliği ve gerçek core dosya yolu temizlik önerisi

- **Çökme Grupları (Kök Neden Analizi):**
  - Sunucudan silinmiş veya eski çökme grubu kayıtlarını veritabanından temizleyebilmek için `POST ops/crashes/group-delete` uç noktası ve her satıra kırmızı **"Sil"** butonu eklendi (`logs.clear` yetkisi ve denetim kaydı ile).
  - **"Temizlik Önerisi"** butonu artık sabit `/usr/game/cores/[servis]/*.core` şablonu yerine ilgili çökme olayının gerçek dosya yolundan (`crash_events.core_path`) üretilen doğru dizini kopyalar.

## [1.5.7] — Güvenlik (Protection) butonlarında CSP uyumlu event delegation düzeltmesi

- **Güvenlik & Bütünlük Butonları (Detay, Risk Kabul, Sil, Doğrula, Onayla):**
  - Sıkı Content Security Policy (`script-src 'self' 'nonce-...'`) altında inline `onclick="..."` özelliklerinin tarayıcı tarafından engellenmesi sebebiyle "Detay" ve tablo içi butonların çalışmaması sorunu çözüldü.
  - Tablo içindeki tüm butonlar veri niteliklerine (`data-prot-detail`, `data-prot-accept`, `data-prot-del-path`, `data-prot-verify-base`, `data-prot-approve-base`, `data-prot-del-exc`) dönüştürüldü ve merkezi delegated olay dinleyicisi ile CSP tam uyumlu hale getirildi.
  - Modal açılışları güvenli API ve fallback kontrolleriyle güçlendirildi.

## [1.5.6] — Disk sağlığı tablosunda doluluk yüzdesi ve formatlı boyut düzeltmesi

- **Disk Sağlığı Tablosu (`ops/disk-health`):**
  - "Doluluk %" sütununda görünen `%undefined` hatası giderildi (`capacity_pct` ve `cap_pct` çift yönlü eşleştirildi).
  - "Toplam", "Kullanılan" ve "Boş" sütunlarında ham KB değerlerinin yerine okunabilir boyut formatı (`GB`, `MB`, `TB`) eklendi.

## [1.5.5] — Güvenlik bulgusu detay penceresi ve dinamik sürüm yayınlanma tarihi

- **Güvenlik Bulgusu Detay Butonu:**
  - "Detay" butonuna tıklandığında modalın açılmaması veya gereksiz ağ isteği beklemesi sorunu giderildi; önceden listelenmiş bulgular doğrudan bellek üzerinden anında açılacak şekilde optimize edildi.
  - Denetim ve değişiklik geçmişi (`audit_history`) ayrıştırması güvenli hale getirildi.
  - Tüm `<dialog>` pencereleri için `[data-modal-close]` delegated kapatma işleyicisi eklendi (Kapat / X düğmeleri).
- **Yüklü Sürüm Kartı Dinamik Yayın Tarihi:**
  - `panel.php` içindeki sabit şablon tarihi (`06/11/2026`) ve sahte SHA karması kaldırıldı. Yayınlanma tarihi GitHub sürüm tarihi veya güncel tarih ile dinamik olarak bağlandı.

## [1.5.4] — Core Dump tespiti open_basedir ve finding_id sütun boyutu düzeltmeleri

- **Core Dump Taraması ve open_basedir Koruması:**
  - `Operations::guessBinaryForCore()` fonksiyonundaki yerel dosya varlık kontrolleri (`is_file`, `is_link`) kaldırıldı. Uzak FreeBSD sunucusundaki dosya yolları Plesk'in `open_basedir` kısıtlamasına takılmadan doğrudan SSH üzerinden ve `find` komutu içinde kontrol edilecek şekilde optimize edildi.
  - "Sunucudaki Core Dump Dosyaları" listesinde ve çökme analizi sırasında oluşan 500 sunucu hatası giderildi.
- **Güvenlik Bulgusu (Protection Findings) Veritabanı Boyutu:**
  - `pfind_` öneki ile SHA256 karmasından oluşan bulgu kimliği (`finding_id`) 70 karakter uzunluğunda olduğundan, veritabanındaki 64 karakterlik `VARCHAR(64)` sınırı aşılarak `Data too long for column 'finding_id'` hatası oluşuyordu.
  - `finding_id` sütun boyutu `VARCHAR(128)` olarak genişletildi ve `Db` geçişi (migration 18) eklendi.

## [1.5.3] — Anlık durum yenileme, otomatik yedekleme, FreeBSD 14 paket uyumluluğu ve 8GB+ RAM tespiti

- **Anlık Durum ve Hızlı Yenileme:**
  - Panel durum önbelleği (`CACHE_TTL`) 30 saniyeden 3 saniyeye düşürüldü.
  - Bir işlem (başlatma, durdurma, yeniden başlatma vb.) yapıldığında veya manuel "Yenile" tıklandığında önbellek bypass edilerek (`fresh=1`) anlık veri çekilmesi sağlandı.
  - SSH bağlantısı lazy (tembel) hale getirilerek gereksiz soket bağlantıları engellendi.
  - Arayüz durum kontrol sıklığı eylem anında 1.5 saniyeye, gösterge panelinde 4 saniyeye optimize edildi.
- **Otomatik Zamanlanmış Yedekleme:**
  - Günlük otomatik oyun/veritabanı yedeklemesi için ayarlar (`scheduled_backup_enabled`, `scheduled_backup_type`, `backup_retention_days`, `backup_max_count`) ve `Db` geçişi (migration 17) eklendi.
  - Plesk zamanlanmış görevler veya sistem cron'u üzerinden `app/bin/worker.php` ile arka planda güvenle çalışacak şekilde yapılandırıldı.
- **FreeBSD 14 Paket Uyumluluğu:**
  - FreeBSD 14 depolarında Python 3.11 paketlerinin kaldırılıp Python 3.12 (`py312-fail2ban`, `py312-pip` vb.) varsayılan olmasına uyum sağlandı.
  - Paket kataloğu güncellendi; `pkg install` sırasında sürüm veya origin (örn. `security/py-fail2ban`) bazlı akıllı alternatif çözümleme ve geri dönüş (fallback) mantığı eklendi.
- **8 GB+ RAM Tespiti (FreeBSD 32-bit / PAE):**
  - 32-bit FreeBSD çekirdeklerinde `hw.physmem` sysctl değerinin 4 GB ($2^{32}-1$) ile sınırlı kalması sorunu çözüldü.
  - Sunucu bellek tespiti `vm.stats.vm.v_page_count * hw.pagesize` üzerinden yapılarak 8 GB ve üzeri fiziksel RAM'in panelde eksiksiz ve doğru görüntülenmesi sağlandı.

## [1.5.1] — PC Client (42 dosya) taraması, parçalı ZIP/dosya yükleme ve kök dizin patcher düzeltmesi

## [1.5.0] — Paketleme derleyicisiz çalışıyor, terminal sessiz kalmıyor

- Önceden derlenmiş LZO ikilisi (`mt2lz.linux-x86_64`) sürümle geliyor: C derleyicisi olmayan
  sunucularda da paketleme yapılabiliyor. Hazır ikili yalnızca o makinede çalıştığı
  doğrulandıktan sonra kullanılıyor.
- `binIsRunnable()` çıkış kodu 0 bekliyordu; program argümansız çağrıldığında kullanım metnini
  basıp 1 döner. Sağlam ikili reddedilip her seferinde yeniden derleniyordu — düzeltildi.
- Terminal "Bağlanıyor"da kalıyordu: vekil sunucu akışın ilk kilobaytlarını tamponluyordu.
  Dolgu 16 KB'a çıkarıldı, `Content-Encoding: identity` eklendi, aşama bildirimleri ve
  12 saniyelik sessizlik uyarısı kondu.

Ayrıntılar: [`docs/releases/v1.5.0.md`](docs/releases/v1.5.0.md)

## [1.4.4] — Sessiz düşüşler görünür oldu

- Yayın klasörü kaydediliyor ama kullanılamıyorsa panel sessizce varsayılana düşüyordu; arayüz
  etkin değeri gösterdiği için kutu boşalıyordu. Artık ayarlanan değer gösteriliyor ve
  kullanılamama sebebi (klasör yok / yazma izni yok) yazılıyor.
- Sunucunun paketleme yapıp yapamayacağı (shell_exec, LZO ikilisi) baştan bildiriliyor.
- Staging'de olmayan dosyalar "silinmiş" sayılıp oyuncunun client'ından kalkıyordu; yarım
  staging ile yayınlama artık açıkça uyarılıyor.

Ayrıntılar: [`docs/releases/v1.4.4.md`](docs/releases/v1.4.4.md)

## [1.4.3] — Yayın klasörü panelden seçiliyor

`autopack_public_dir` ayarının arayüzde alanı yoktu; paketler web'e kapalı dizinde kalıyordu.
Alan ve **Klasörü bul** düğmesi eklendi: panel kendi mutlak yolundan komşu alan adı
klasörlerini tarayıp yazılabilirlik ve içerik ipuçlarıyla listeliyor, tek tıkla seçiliyor.
Yani docroot'u bulmak için SSH veya `plesk bin` erişimi gerekmiyor. Panelin kendi dizini,
sistem dizinleri ve panel `storage/`'ı seçilemiyor.

Yeni uç: `GET autopack/docroot-candidates`. `POST autopack/settings` artık `public_dir` alıyor.

Ayrıntılar: [`docs/releases/v1.4.3.md`](docs/releases/v1.4.3.md)

## [1.4.2] — Güncelleyici hatası ve eksik dağıtım paketleri

Panelden güncelleme "Beklenmeyen bir sunucu hatası" veriyordu. İki sorun üst üste binmişti:

- v1.2.0 – v1.4.1 sürümlerinde `panel-release-X.zip` ve `checksums.sha256` yoktu (dört etiket
  tek seferde gönderilince GitHub iş akışı olayı üretmedi). Güncelleyici doğrulanmamış paketi
  doğru biçimde reddediyordu. Dağıtım iş akışı artık elle de tetiklenebiliyor.
- `Updater::apply()` sebebi açıkça yazıyordu ama API rotası istisnayı yakalamıyordu; kullanıcı
  yalnızca genel bir sunucu hatası görüyordu. Güncelleme ve geri alma uçları hatayı gösteriyor.
- İş akışı `generate_release_notes: true` ile elle yazılmış notların üstüne yazabiliyordu;
  artık `docs/releases/<etiket>.md` varsa release gövdesi ondan geliyor.

Ayrıntılar: [`docs/releases/v1.4.2.md`](docs/releases/v1.4.2.md)

## [1.4.1] — Mobil düzen: yatay kayma giderildi

Telefonda sayfanın yana kaymasının sebebi ölçülerek bulundu (başsız Chrome'da 320/360/390/412 px).
19 görünüm ve tüm modallar dört genişlikte de temiz.

- OtoPack sekme şeridi sarmıyordu ve sayfayı genişletiyordu → kendi içinde kayıyor.
- Patcher yapılandırmasındaki 3'lü/2'li ızgaralar dar ekranda sütun azaltıyor.
- Arama kutusunun sabit 260 px genişliği, önizleme araç çubuğunun sarmaması düzeltildi.
- 1202 × 702 patcher önizlemesi dar ekranda orantılı küçülüyor.
- Önizleme yüksekliği sabit 550/640 px yerine ölçeğe göre hesaplanıyor.
- Saniyelik sayaç sayfa arka plandayken duruyor; resize dinleyicisi tek çizim karesine toplandı.

Ayrıntılar: [`docs/releases/v1.4.1.md`](docs/releases/v1.4.1.md)

## [1.4.0] — Güvenlik denetimi, geri alma yolları ve canlı izleme

**Güvenlik denetimi** (komut enjeksiyonu, yol gezinmesi, yetki haritası, CSRF/oturum, yükleme,
SSRF, XSS). Kapatılan açıklar:
- `AutoPack::activate()` sürüm deseni `..` ve `.` kabul ediyordu → yol gezinmesi.
- `autopack_public_dir` hiç doğrulanmıyordu → panelin kendi dosyalarının üstüne yazma riski.
- ZIP açma her girdiyi belleğe alıyordu → büyük client zip'i isteği öldürüyordu; dosya sayısı
  ve toplam boyut sınırı eklendi.

Düzeltilen hatalar:
- Panelden yedek geri yükleme hiç çalışmıyordu (arayüz `confirm` göndermiyordu, 422).
  Başarısız geri yükleme artık "tamamlandı" diye bildirilmiyor.
- `renderIcons` diye bir fonksiyon yoktu; 2 yerde çağrılıp `ReferenceError` atıyordu → `hydrateIcons`.
- Güvenlik sayfasındaki yedek widget'ının "Geri Yükle" düğmeleri hiçbir yere bağlı değildi.

Yeni özellikler:
- **Kurulumu geri al:** `.bak-<tarih>` yedekleri listelenir, tek adımda dönülür, md5 doğrulanır,
  geri alma da geri alınabilir.
- **Yapılandırma sürüm geçmişi:** panelden kaydedilen her dosyanın eski hâli saklanır; düzenleyicide
  Geçmiş düğmesi, önizleme ve bayt bayt geri yükleme (CRLF ve kodlama korunur).
- **Bekleyen sürümü test etme:** `metin2torrent.config.test.xml` ile canlıya almadan dene; oyuncular
  eski sürümde kalır.
- **Launcher telemetrisi:** patcher erişim kaydından sürüm başına istemci, hata ve trafik.
- **Yedeği panele kopyala:** yedek ayrı makineye SFTP ile iner, boyut ve SHA-256 doğrulanır,
  en yeni 10 kopya tutulur. Yanında izole test geri yükleme düğmesi.

Ayrıntılar: [`docs/releases/v1.4.0.md`](docs/releases/v1.4.0.md)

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
