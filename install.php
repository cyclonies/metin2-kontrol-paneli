<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

use M2\Api;
use M2\Crypto;
use M2\Db;
use M2\Detect;
use M2\Http\ApiError;
use M2\Http\Input;
use M2\Http\Request;
use M2\Http\Response;
use M2\Installer;
use M2\Page;
use M2\Servers;
use M2\Session;
use M2\Ssh;

require __DIR__ . '/app/bootstrap.php';

Response::securityHeaders();
Session::start();
$installed = Installer::installed();
$hasLock = Installer::hasLock();
$dbConfigured = Db::configured();

if ($hasLock && !$dbConfigured) {
    error_log('[install] storage/installed.lock exists but database configuration is missing.');
    if (isset($_GET['action'])) {
        Response::json(['ok' => false, 'error' => ['code' => 'config_missing', 'message' => 'Yapılandırma eksik: storage/installed.lock mevcut ancak veritabanı ayarları bulunamadı.']], 500);
    }
    http_response_code(500);
    exit('<!doctype html><html lang="tr"><head><meta charset="utf-8"><title>Yapılandırma Eksik</title><link rel="stylesheet" href="' . Page::asset('assets/css/app.css') . '"></head><body class="wizard-body"><div class="wizard"><main class="wizard__card wizard__card--center"><h1>Yapılandırma Eksik</h1><p class="muted">Panel kurulum kilidi (storage/installed.lock) mevcut ancak veritabanı bağlantı yapılandırması (app/config.local.php) bulunamadı. Sihirbaz açılamaz. Lütfen sunucu yapılandırmanızı kontrol edin veya kilidi temizleyin.</p></main></div></body></html>');
}

if (!$installed && !Installer::isAllowedInstallerIp(Request::ip())) {
    error_log('[install] Forbidden installer access attempt from IP: ' . Request::ip());
    if (isset($_GET['action'])) {
        Response::json(['ok' => false, 'error' => ['code' => 'forbidden', 'message' => 'Kurulum sihirbazına yalnızca yerel veya özel ağ adreslerinden erişilebilir.']], 403);
    }
    http_response_code(403);
    exit('<!doctype html><html lang="tr"><head><meta charset="utf-8"><title>Erişim Engellendi</title><link rel="stylesheet" href="' . Page::asset('assets/css/app.css') . '"></head><body class="wizard-body"><div class="wizard"><main class="wizard__card wizard__card--center"><h1>Erişim Engellendi</h1><p class="muted">Kurulum sihirbazına yalnızca yerel veya izin verilen özel ağ IP adreslerinden erişilebilir.</p></main></div></body></html>');
}

/* ------------------------------------------------------------------ wizard API */
if (isset($_GET['action'])) {
    try {
        if ($installed) {
            throw new ApiError('Kurulum zaten tamamlanmış. Yeniden kurmak için storage/installed.lock dosyasını silin.', 409, 'installed');
        }
        if (Request::method() !== 'GET') {
            Session::verifyCsrf();
        }
        $owner = static function (): void {
            Installer::requireOwner();
        };
        $data = match ((string) $_GET['action']) {
            'state' => (function (): array {
                $isOwner = true;
                try {
                    Installer::requireOwner();
                } catch (ApiError) {
                    $isOwner = false;
                }
                $db = Db::configured() && $isOwner;
                $server = $db ? Servers::current() : null;
                return [
                    'db' => $db,
                    'admins' => $db ? (int) Db::value("SELECT COUNT(*) FROM users WHERE role = 'admin'") : 0,
                    'server' => $server !== null && Servers::configured($server),
                ];
            })(),
            'requirements' => Installer::requirements(),
            'db_detect' => Installer::detectDatabase(),
            'db_test' => Installer::testDatabase(Input::body()),
            'db_setup' => Installer::setupDatabase(Input::body()),
            'admin' => Installer::createAdmin(Input::body()),
            'server_save' => (function () use ($owner): array {
                $owner();
                return ['server' => Servers::view(Servers::saveConnection(Input::body(), null))];
            })(),
            'server_test' => (function () use ($owner): array {
                $owner();
                return Api::installerTestConnection();
            })(),
            'server_detect' => (function () use ($owner): array {
                $owner();
                $r = Detect::run(Ssh::connect());
                $r['applied'] = false;
                if ($r['found']) {
                    // saved right away: the panel opens with the right channels, share and quest paths
                    try {
                        Servers::saveProfile($r['profile'] + Servers::profile(Servers::current()), null, 'auto');
                        $r['applied'] = true;
                    } catch (ApiError $e) {
                        $r['error'] = $e->getMessage();
                    }
                }
                return $r;
            })(),
            'profile_save' => (function () use ($owner): array {
                $owner();
                return ['server' => Servers::view(Servers::saveProfile(Request::body(), null))];
            })(),
            'finish' => Installer::finish(),
            default => throw ApiError::notFound('Bilinmeyen işlem.'),
        };
        Response::json(['ok' => true] + $data);
    } catch (ApiError $e) {
        Response::json(['ok' => false, 'error' => ['code' => $e->errorCode, 'message' => $e->getMessage()] + $e->extra], $e->status);
    } catch (Throwable $e) {
        error_log('[install] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        Response::json(['ok' => false, 'error' => ['code' => 'server_error', 'message' => 'Sunucu hatası oluştu. Lütfen hata loglarını kontrol edin.']], 500);
    }
}

/* ------------------------------------------------------------------ page */
$nonce = base64_encode(random_bytes(16));
Response::pageHeaders($nonce);
$csrf = Session::csrfToken();
$base = Request::basePath();
?><!doctype html>
<!-- Kontrol Merkezi -->
<html lang="tr">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="csrf-token" content="<?= Page::e($csrf) ?>">
  <title>Kurulum · <?= Page::e(Page::appName()) ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?= Page::asset('assets/css/app.css') ?>">
  <?= Page::headMeta() ?>
  <?= Page::themeScript($nonce) ?>
</head>
<body class="wizard-body">
<div class="wizard">
  <header class="wizard__top">
    <?= Page::brand('', 'Kurulum sihirbazı') ?>
    <button class="icon-btn" type="button" data-theme-toggle aria-label="Açık / koyu tema"><i data-i="sun" class="show-dark"></i><i data-i="moon" class="show-light"></i></button>
  </header>

<?php if ($installed): ?>
  <main class="wizard__card wizard__card--center">
    <div class="wizard__done-icon"><i data-i="check"></i></div>
    <h1>Kurulum tamamlanmış</h1>
    <p class="muted">Panel bu sunucuda zaten kurulu. Yeniden kurmak isterseniz <code>storage/installed.lock</code> dosyasını silin.</p>
    <a class="btn btn--primary btn--lg" href="<?= Page::e(M2\Url::to('home')) ?>">Giriş sayfasına git<i data-i="arrow-right"></i></a>
  </main>
<?php else: ?>
  <div class="wizard__layout">
    <ol class="steps" id="steps">
      <li data-step="1"><span class="steps__dot">1</span><span><strong>Gereksinimler</strong><small>Sunucu uyumluluğu</small></span></li>
      <li data-step="2"><span class="steps__dot">2</span><span><strong>Veritabanı</strong><small>MySQL / MariaDB</small></span></li>
      <li data-step="3"><span class="steps__dot">3</span><span><strong>Yönetici</strong><small>İlk hesap</small></span></li>
      <li data-step="4"><span class="steps__dot">4</span><span><strong>Oyun sunucusu</strong><small>İsteğe bağlı</small></span></li>
      <li data-step="5"><span class="steps__dot">5</span><span><strong>Tamamla</strong><small>Panele geçiş</small></span></li>
    </ol>

    <main class="wizard__card" id="wizard" aria-live="polite">

      <!-- 1. Requirements -->
      <section class="wstep" data-step="1">
        <div class="wstep__head">
          <h1>Hoş geldiniz</h1>
          <p>Paneli birkaç adımda kuracağız. Önce sunucunun uygunluğunu kontrol ediyoruz.</p>
        </div>
        <ul class="checks" id="req-list"><li class="checks__loading"><span class="spinner"></span>Kontrol ediliyor…</li></ul>
        <div class="wstep__foot">
          <button class="btn btn--ghost" id="req-retry" type="button"><i data-i="refresh"></i>Tekrar kontrol et</button>
          <button class="btn btn--primary" id="req-next" type="button" disabled>Devam<i data-i="arrow-right"></i></button>
        </div>
      </section>

      <!-- 2. Database -->
      <section class="wstep" data-step="2" hidden>
        <div class="wstep__head">
          <h1>Veritabanı</h1>
          <p>Panel kullanıcıları, ayarlar ve denetim kayıtları MySQL’de tutulur.</p>
        </div>
        <div class="notice" id="db-detect" hidden></div>
        <form id="db-form" class="form-grid" novalidate autocomplete="off">
          <div class="field col-4"><label class="label" for="db-host">MySQL sunucusu</label><input class="input mono" id="db-host" name="host" value="127.0.0.1"><p class="field__error" hidden></p></div>
          <div class="field col-2"><label class="label" for="db-port">Port</label><input class="input mono" id="db-port" name="port" value="3306" inputmode="numeric"><p class="field__error" hidden></p></div>
          <div class="field col-3"><label class="label" for="db-user">Yetkili kullanıcı</label><input class="input mono" id="db-user" name="user" value="root"><p class="field__error" hidden></p></div>
          <div class="field col-3"><label class="label" for="db-pass">Şifre</label><input class="input mono" id="db-pass" name="pass" type="password" placeholder="Laragon’da boş"><p class="field__error" hidden></p></div>
          <div class="field col-6"><label class="label" for="db-name">Veritabanı adı</label><input class="input mono" id="db-name" name="name" value="server_panel"><span class="hint">Yoksa oluşturulur. Varsa ve boşsa kullanılır; önceki bir panel kurulumu varsa veriler korunur.</span><p class="field__error" hidden></p></div>
          <label class="checkbox col-6" id="db-create-user-wrap"><input type="checkbox" class="check" id="db-create-user" checked><span>Panel için ayrı bir MySQL kullanıcısı oluştur <span class="muted">(önerilir: <code>panel_user</code>, güçlü rastgele şifre, yalnızca bu veritabanına yetki)</span></span></label>
        </form>
        <div class="result" id="db-result" hidden></div>
        <div class="wstep__foot">
          <button class="btn btn--ghost" type="button" data-back><i data-i="arrow-left"></i>Geri</button>
          <span class="grow"></span>
          <button class="btn btn--secondary" type="button" id="db-test"><i data-i="zap"></i>Bağlantıyı test et</button>
          <button class="btn btn--primary" type="button" id="db-setup">Kur ve devam et<i data-i="arrow-right"></i></button>
        </div>
      </section>

      <!-- 3. Admin -->
      <section class="wstep" data-step="3" hidden>
        <div class="wstep__head">
          <h1>Yönetici hesabı</h1>
          <p>Panelin tam yetkili ilk kullanıcısı. Diğer kullanıcıları daha sonra panelden ekleyebilirsiniz.</p>
        </div>
        <form id="admin-form" class="form-grid" novalidate autocomplete="off">
          <div class="field col-3"><label class="label" for="ad-name">Ad soyad</label><input class="input" id="ad-name" name="display_name" maxlength="60" placeholder="ör. Yönetici"><p class="field__error" hidden></p></div>
          <div class="field col-3"><label class="label" for="ad-username">Kullanıcı adı</label><input class="input mono" id="ad-username" name="username" maxlength="32" placeholder="admin" autocapitalize="off" spellcheck="false"><p class="field__error" hidden></p></div>
          <div class="field col-6"><label class="label" for="ad-email">E-posta <span class="muted">(isteğe bağlı, Google ile giriş için gerekli)</span></label><input class="input" id="ad-email" name="email" type="email" maxlength="190"><p class="field__error" hidden></p></div>
          <div class="field col-3"><label class="label" for="ad-pass">Şifre</label>
            <div class="input-wrap"><input class="input" id="ad-pass" name="password" type="password" autocomplete="new-password"><button type="button" class="icon-btn icon-btn--sm input-wrap__btn" data-toggle-pass="ad-pass" aria-label="Şifreyi göster"><i data-i="eye"></i></button></div>
            <div class="meter-pw" id="ad-meter"><span></span><span></span><span></span><span></span></div>
            <p class="field__error" hidden></p></div>
          <div class="field col-3"><label class="label" for="ad-pass2">Şifre (tekrar)</label><input class="input" id="ad-pass2" name="password_confirm" type="password" autocomplete="new-password"><p class="field__error" hidden></p></div>
          <p class="hint col-6">En az 10 karakter; kullanıcı adını içermemeli. Uzun bir parola cümlesi en güvenlisidir.</p>
        </form>
        <div class="wstep__foot">
          <span class="grow"></span>
          <button class="btn btn--primary" type="button" id="admin-save">Hesabı oluştur<i data-i="arrow-right"></i></button>
        </div>
      </section>

      <!-- 4. Game server -->
      <section class="wstep" data-step="4" hidden>
        <div class="wstep__head">
          <h1>Oyun sunucusu</h1>
          <p>FreeBSD sunucunuza SSH ile bağlanacağız. Bu adımı atlayıp daha sonra Ayarlar’dan da yapabilirsiniz.</p>
        </div>
        <form id="srv-form" class="form-grid" novalidate autocomplete="off">
          <div class="field col-4"><label class="label" for="sv-host">Sunucu adresi (IP)</label><input class="input mono" id="sv-host" name="host" placeholder="185.112.40.18"><p class="field__error" hidden></p></div>
          <div class="field col-2"><label class="label" for="sv-port">SSH portu</label><input class="input mono" id="sv-port" name="port" value="22" inputmode="numeric"><p class="field__error" hidden></p></div>
          <div class="field col-3"><label class="label" for="sv-user">SSH kullanıcısı</label><input class="input mono" id="sv-user" name="username" placeholder="root veya oyun kullanıcısı"><p class="field__error" hidden></p></div>
          <div class="field col-3"><span class="label">Kimlik doğrulama</span>
            <div class="seg" id="sv-auth"><button type="button" data-m="password" class="is-active"><i data-i="lock"></i>Şifre</button><button type="button" data-m="key"><i data-i="key"></i>SSH anahtarı</button></div></div>
          <div class="field col-6" data-auth="password"><label class="label" for="sv-pass">SSH şifresi</label><input class="input" id="sv-pass" type="password" autocomplete="new-password"><p class="field__error" hidden></p></div>
          <div class="field col-6" data-auth="key" hidden><label class="label" for="sv-key">Özel anahtar</label><textarea class="input mono" id="sv-key" rows="5" spellcheck="false" placeholder="-----BEGIN OPENSSH PRIVATE KEY----- … (PuTTY .ppk da olur)"></textarea><p class="field__error" hidden></p></div>
          <div class="field col-6" data-auth="key" hidden><label class="label" for="sv-passphrase">Anahtar parolası <span class="muted">(varsa)</span></label><input class="input" id="sv-passphrase" type="password" autocomplete="new-password"></div>
        </form>
        <div class="result" id="srv-result" hidden></div>
        <div class="result" id="srv-detect" hidden></div>
        <div class="wstep__foot">
          <button class="btn btn--ghost" type="button" id="srv-skip">Bu adımı atla</button>
          <span class="grow"></span>
          <button class="btn btn--secondary" type="button" id="srv-test"><i data-i="plug"></i>Bağlan ve test et</button>
          <button class="btn btn--primary" type="button" id="srv-next" disabled>Devam<i data-i="arrow-right"></i></button>
        </div>
      </section>

      <!-- 5. Finish -->
      <section class="wstep" data-step="5" hidden>
        <div class="wstep__head">
          <div class="wizard__done-icon"><i data-i="check"></i></div>
          <h1>Her şey hazır</h1>
          <p>Kurulumu tamamladığınızda bu sihirbaz kilitlenir ve panele yönlendirilirsiniz.</p>
        </div>
        <ul class="summary" id="summary"></ul>
        <div class="notice notice--info">
          <i data-i="terminal"></i>
          <div><strong>Canlı terminal</strong> ek bir kurulum gerektirmez. Oyun sunucusunda <code>tmux</code> kuruluysa (<code>pkg install -y tmux</code>) bağlantı koptuğunda kaldığınız oturuma dönersiniz.</div>
        </div>
        <div class="wstep__foot">
          <span class="grow"></span>
          <button class="btn btn--primary btn--lg" type="button" id="finish">Kurulumu tamamla ve panele gir<i data-i="arrow-right"></i></button>
        </div>
      </section>
    </main>
  </div>
<?php endif; ?>
  <footer class="wizard__footer"><?= Page::credits() ?></footer>
</div>
<script src="<?= Page::asset('assets/js/core.js') ?>"></script>
<script src="<?= Page::asset('assets/js/api.js') ?>"></script>
<?php if (!$installed): ?><script src="<?= Page::asset('assets/js/install.js') ?>"></script><?php endif; ?>
</body>
</html>
