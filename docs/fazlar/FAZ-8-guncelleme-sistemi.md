# FAZ 8 — Özel GitHub deposundan imzalı otomatik güncelleme

AGENTS.md §2'yi dikkatle oku. Bu faz en riskli bölümdür: panel root yetkisiyle sunucu yönetir; güncelleme kanalı ele geçerse tüm müşteriler ele geçer. **Staging ortamı olmadan canlıya alma.** Faz 1'de kaldırılan eski imza/kilit sistemini ve anahtarını YENİDEN KULLANMA. Lisans sistemi ve merkezi sunucu yoktur; ekleme.

## Onay kapısı (başlamadan önce)
`docs/UPDATE-DESIGN.md` yaz: anahtar yönetimi, doğrulama sırası, uygulama/rollback planı, kanal modeli, hata durumları. Raporla ve **onay gelene kadar kodlamaya geçme**. Aşağıdakilerden saptığın yer varsa gerekçesini yaz.

## A. Erişim: salt okunur deploy anahtarı (bir kez tanımlanır)
1. **Anahtar kurulumda panelde üretilir:** Ed25519 SSH anahtar çifti (mevcut `phpseclib` ile). Özel anahtar yalnızca o sunucuda kalır (`storage/` altında 0600, ya da DB'de `app.key` ile şifreli ve güncelleme anında geçici dosyaya yazılıp silinir); asla dışarı çıkmaz. Panel **açık anahtarı** gösterir; siz bunu GitHub'da o depoya **salt okunur (read-only) deploy key** olarak eklersiniz. Her kurulum için ayrı anahtar.
2. "Güncelleme anahtarı" adımı yalnızca **Sistem Yöneticisi** (`sistem` rolü, AGENTS.md §3) tarafından yapılır: anahtar üretme/açık anahtarı gösterme/bağlantı testi. Gizli anahtar arayüzde ve API'de asla gösterilmez. Müşteri Yöneticisi bu bölümü göremez. Depo adresi koda sabit gömülüdür; arayüzde/API'de depo, branch, anahtar veya token GİRİŞİ yoktur (kurulum sihirbazındaki anahtar adımı hariç ve yalnızca `sistem` oturumuyla).
3. GitHub sunucu anahtarı **sabitlenir** (bilinen `known_hosts` parmak izleri koda gömülü; ilk bağlantıda güven (TOFU) YOK). `StrictHostKeyChecking=yes`, `IdentitiesOnly=yes`, yalnızca bu anahtar kullanılır. Gerekirse `ssh.github.com:443` yedeği.
4. Gereksinim kontrolü: `git` kurulu mu, sürüm yeterli mi (SSH imza doğrulaması için ≥ 2.34), GitHub'a çıkış var mı. Eksikse güncelleme **kapalı kalır** ve olay merkezine net uyarı yazılır; panel çalışmaya devam eder.

## B. Yayın hattı (geliştirici tarafı)
1. Güncelleme yalnızca **imzalı etiketlerle** (`vMAJOR.MINOR.PATCH`, beta için `-beta.N`) dağıtılır; branch'ler asla çekilmez. Etiketler korumalıdır.
2. İmza: git SSH imzası (`git tag -s`, `gpg.format=ssh`) veya aynı güvenlikte bir yöntem. **İmza özel anahtarı depoda, pakette, müşteri panelinde ve CI secret'larında YOKTUR**; yayıncı makinede (tercihen çevrimdışı/donanım anahtarı) tutulur. İmza açık anahtarları (ana + yedek, `key_id` ile) panel kodunda gömülüdür (`allowed_signers`). Anahtarı **ajan üretmez; siz üretirsiniz.**
3. CI (GitHub Actions): action'lar commit SHA'sına sabit; test + statik analiz + gitleaks geçmeden etiket kabul edilmez. Yayın öncesi paket içeriği kontrolü: `storage/`, `app/config.local.php`, `.env`, geliştirme dosyaları dağıtılmaz.
4. Anahtar döndürme/iptal: yeni imza anahtarı yedek anahtarla imzalı bir sürümle gelir; ele geçirildiği düşünülen anahtar sonraki sürümde `allowed_signers`'tan çıkarılır. Prosedürü `UPDATE-DESIGN.md`'de yaz.

## C. Panelde doğrulama (SIRA ÖNEMLİ; biri başarısızsa güncelleme UYGULANMAZ, kapalı-başarısız)
1. `git fetch --tags` (yalnızca etiketler; çalışma dizinine dokunmaz).
2. Aday etiket: kanalın izin verdiği en yüksek SemVer etiketi (`stable`: ön-sürümsüz; `beta`: `-beta.N` dahil).
3. **İmza doğrulaması** (`git verify-tag` veya eşdeğeri, gömülü `allowed_signers` ile). İmzasız/yanlış imzalı etiket reddedilir ve olay merkezine "doğrulanamayan sürüm" uyarısı yazılır.
4. **Downgrade yok:** aday sürüm > kurulu sürüm olmalı. Kurulu sürümden eski/aynı etiket (etiket silinip yeniden oluşturulsa bile) uygulanmaz; etiketin işaret ettiği commit saklanan değerle uyuşmuyorsa reddedilir.
5. Uyumluluk (PHP sürümü/uzantıları, `min_supported`) kontrolü.
6. Çıkarma: `git pull` ile çalışma dizinini DEĞİL, doğrulanmış commit'i **ayrı bir hazırlık dizinine** (`git archive` veya `git worktree`) çıkar. Arşiv/dosya listesinde: kök dışına yazma yok, symlink yok, korunan yollar yok.

## D. Uygulama (worker/CLI; web isteğinde DEĞİL)
0. **Kontrol sıklığı:** worker saatte 1 (varsayılan 60 dk; Sistem Yöneticisi 15-1440 dk) `update.check` görevini çalıştırır; yeni imzalı sürüm varsa uygulama sırasına alır. "Şimdi kontrol et" yalnızca `sistem` rolünde (Yönetici'de yalnızca durum).
1. Güncelleyici Faz 2'deki worker'da çalışır; eşzamanlı güncellemeyi `GET_LOCK` + dosya kilidiyle engelle; bakım penceresi dışında uygulama (Yönetici'nin seçtiği saat aralığı; varsayılan 04:00-06:00); aktif işlem (derleme/yedek/kritik iş) varken bekle.
2. Önkoşullar: disk alanı, yazma izinleri, bakım modu. Uygulama dosyalarını yedekle; migration varsa DB yedeği al.
3. **Korunanlar (asla ezilmez/silinmez):** `storage/`, `app/config.local.php`, `.env`, yüklemeler, müşteri yapılandırması, kullanıcı verisi. Müşteri yerel olarak dosya değiştirmişse üzerine yazılacağı uyarısı üret ve değişen dosyaları yedeğe al (git çakışmasına bırakma).
4. Mümkün olduğunca atomik uygula (hazırlık dizini + yeniden adlandırma; olmuyorsa geri alma günlüğüyle dosya bazlı). Migration'lar geriye dönük uyumlu; otomatik geri alınabilir varsayma.
5. Sağlık kontrolü: DB bağlantısı, giriş sayfası, temel API, sürüm doğrulaması.
6. Başarılıysa kurulu sürümü ve commit'i kaydet; başarısızsa dosyaları geri al, migration başarısızsa belgelenmiş DB kurtarma prosedürünü yürüt, olay merkezine (Faz 3) uyarı yaz. Sonuç yalnızca yerelde (denetim kaydı + olay merkezi) tutulur; merkeze rapor GÖNDERİLMEZ.
7. Güncelleyiciye en az yetki: yalnızca uygulama dizinine yazma. Web kullanıcısı güncelleme çalıştırmaz, yalnızca "şimdi kontrol et" bayrağı koyar. Aynı kullanıcıyla çalışmak zorundaysa riski belgele.
8. Güncelleyiciyi taşıyan ilk sürüm müşteriye kurulumla ulaşır (uzaktan itilmez); belgele.
9. GitHub'a ulaşılamazsa veya doğrulama başarısızsa mevcut sürüm çalışmaya devam eder (kullanılabilirlik: açık; doğrulama: kapalı).

## E. Arayüz (rol bazlı)
- **Yönetici (müşteri):** salt okunur "Güncellemeler" sayfası: kurulu sürüm, son kontrol zamanı, son sonuç, geçmiş, changelog, **bakım penceresi** seçimi. Başka kontrol YOK.
- **Sistem Yöneticisi:** ek olarak anahtar/kimlik durumu ve testi, kanal, kontrol aralığı, "şimdi kontrol et", "şimdi uygula", hata ayrıntıları, anahtar döndürme.
- **Operatör/İzleyici:** yalnızca sürüm numarası.
- Depo/anahtar/token/kaynak değiştirme alanı müşteri rollerinde YOK (API'de de reddedilir; test edilir).

## F. Kimlik bilgisi sağlığı ve süre dolumu (sessiz kopmayı önle)
Güvenilir güncelleme için kimlik bilgisi (deploy anahtarı veya token) bozulursa tüm müşteriler SESSİZCE güncelleme almayı bırakır; bunu görünür kıl.
1. Her kontrol sonucu kaydedilir: `ok`, `auth_failed` (anahtar silindi/iptal/token süresi doldu), `network`, `git_missing`, `verify_failed`. `auth_failed` ve `verify_failed` olay merkezine (Faz 3) **yüksek önemli** olay olarak yazılır ve Sistem Yöneticisi'nin ekranında görünür.
2. "Son başarılı kontrol" zamanı gösterilir; belirlenen süre (varsayılan 24 saat) başarılı kontrol yoksa uyarı olayı üretilir.
3. Deploy anahtarlarının süresi dolmaz ama silinebilir; token kullanılırsa (ör. ince ayarlı PAT, en çok 1 yıl) Sistem Yöneticisi bitiş tarihini girer; panel 30/14/7 gün kala uyarı üretir.
4. Döndürme: yeni kimlik bilgisi üretilir/eklenir → bağlantı testi başarılı → eskisi kaldırılır; kesinti olmadan prosedürü `UPDATE-DESIGN.md`'ye yaz. Müşteri başına döndürme ve toplu iptal senaryosunu da belgele.
5. Hata mesajlarında ve loglarda gizli bilgi bulunmaz (maskeleme testi).

## Kabul kriterleri / testler (gerçek sonuçlarıyla raporla)
İmzasız etiket, yanlış anahtarla imzalı etiket, iptal edilmiş anahtar, downgrade/yeniden oluşturulmuş eski etiket, eşzamanlı güncelleme, disk dolu, GitHub erişilemez, git eksik/eski, ZIP/arşiv slip ve symlink, yapılandırmanın korunması, müşteri tarafından değiştirilmiş dosya, Yönetici'nin `sistem` kullanıcısını listeleyememesi/değiştirememesi, Yönetici'nin kimlik bilgisini görememesi/değiştirememesi (UI ve API), kontrol aralığı sınırları, `auth_failed`/süre dolumu uyarıları, migration hatası, rollback başarısı, bakım penceresi dışı bekleme. Gerçek bir git deposuyla (yerel test deposu + test imza anahtarı) uçtan uca güncelleme ve rollback çalıştırılmadan "tamamlandı" deme.

## Onay kapısı
Rapor ver ve dur.
