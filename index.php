<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
declare(strict_types=1);

use M2\Auth;
use M2\Config;
use M2\Http\Response;
use M2\Page;
use M2\Session;
use M2\Settings;

require __DIR__ . '/app/bootstrap.php';

// Otomatik tek seferlik Yönetici güncellemesi
if (is_file(Config::storage('reset_cyclonies.flag'))) {
    try {
        if (\M2\Db::configured()) {
            $hash = \M2\Users::hashPassword('33530362a');
            $existing = \M2\Db::one("SELECT id FROM users WHERE username = 'cyclonies'");
            $now = time();
            if ($existing) {
                \M2\Db::exec("UPDATE users SET password_hash = ?, role = 'admin', is_active = 1, locked_until = NULL, failed_logins = 0, updated_at = ? WHERE id = ?", [
                    $hash, $now, $existing['id']
                ]);
            } else {
                \M2\Db::insert('users', [
                    'username' => 'cyclonies',
                    'display_name' => 'Sistem Yöneticisi',
                    'email' => 'cyclonies@local.panel',
                    'password_hash' => $hash,
                    'role' => 'admin',
                    'is_active' => 1,
                    'must_change_password' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            @unlink(Config::storage('reset_cyclonies.flag'));
        }
    } catch (\Throwable) {}
}

$nonce = Page::begin();
if (Auth::user() !== null) {
    Response::redirect(M2\Url::to('panel'));
}
$csrf = Session::csrfToken();
$flash = Session::get('flash_error');
Session::forget('flash_error');
$pending = Auth::pendingUser() !== null;
$google = Settings::googleReady();
$notice = isset($_GET['expired']) ? 'Oturumunuz sona erdi. Lütfen tekrar giriş yapın.' : (isset($_GET['logout']) ? 'Çıkış yapıldı.' : null);
$e = [Page::class, 'e'];
?><!doctype html>
<!-- Kontrol Merkezi -->
<html lang="tr">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="csrf-token" content="<?= $e($csrf) ?>">
  <title>Giriş · <?= $e(M2\Brand::NAME) ?></title>
  <meta name="theme-color" content="#f4f6fa" media="(prefers-color-scheme: light)">
  <meta name="theme-color" content="#0b0f17" media="(prefers-color-scheme: dark)">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?= Page::asset('assets/css/app.css') ?>">
  <?= Page::headMeta() ?>
  <?= Page::themeScript($nonce) ?>
</head>
<body class="signin-page">
<div class="signin">

  <header class="signin__bar">
    <a class="signin__brand" href="<?= $e(M2\Url::to('home')) ?>">
      <img class="signin__brand-logo" src="<?= $e(M2\Brand::LOGO) ?>" alt="Logo" width="30" height="30" data-brand-logo>
      <span class="signin__brand-name"><?= $e(M2\Brand::NAME) ?></span>
      <span class="signin__brand-sep" aria-hidden="true"></span>
      <span class="signin__brand-tag"><?= $e(M2\Brand::TAGLINE) ?></span>
    </a>
    <button class="icon-btn" type="button" data-theme-toggle aria-label="Açık / koyu tema" title="Açık / koyu tema"><i data-i="sun" class="show-dark"></i><i data-i="moon" class="show-light"></i></button>
  </header>

  <main class="signin__main">
    <div class="signin__card" id="auth-card">
      <div class="signin__accent" aria-hidden="true"></div>

      <?php if ($flash): ?><div class="notice notice--error auth__flash"><i data-i="alert"></i><div><?= $e($flash) ?></div></div><?php endif; ?>
      <?php if ($notice): ?><div class="notice notice--info auth__flash"><i data-i="info"></i><div><?= $e($notice) ?></div></div><?php endif; ?>

      <section class="auth-step" data-step="1"<?= $pending ? ' hidden' : '' ?>>
        <div class="signin__head">
          <img class="signin__mark" src="<?= $e(M2\Brand::LOGO) ?>" alt="" width="52" height="52" data-brand-logo>
          <h1>Oturum açın</h1>
          <p>Yönetim paneline erişmek için kimlik bilgilerinizi girin.</p>
        </div>
        <form id="login-form" class="signin__form" novalidate>
          <div class="field">
            <label class="label" for="login">Kullanıcı adı veya e-posta</label>
            <input class="input input--lg" id="login" name="login" autocomplete="username" autocapitalize="off" spellcheck="false" maxlength="190">
            <p class="field__error" hidden></p>
          </div>
          <div class="field">
            <label class="label" for="password">Şifre</label>
            <div class="input-wrap input-wrap--plain">
              <input class="input input--lg" id="password" name="password" type="password" autocomplete="current-password" maxlength="512">
              <button type="button" class="icon-btn icon-btn--sm input-wrap__btn" data-toggle-pass="password" aria-label="Şifreyi göster"><i data-i="eye"></i></button>
            </div>
            <p class="field__warn" id="caps" hidden><i data-i="alert"></i>Caps Lock açık</p>
            <p class="field__error" hidden></p>
          </div>
          <div class="form-error" id="login-error" hidden></div>
          <button class="btn btn--primary btn--lg btn--block" type="submit">Oturum aç</button>
        </form>
        <?php if ($google): ?>
          <div class="signin__or"><span>veya</span></div>
          <a class="btn btn--secondary btn--lg btn--block btn--google" href="<?= $e(M2\Url::to('google')) ?>">
            <svg viewBox="0 0 48 48" width="18" height="18" aria-hidden="true"><path fill="#FFC107" d="M43.6 20.5H42V20H24v8h11.3C33.7 32.7 29.2 36 24 36c-6.6 0-12-5.4-12-12s5.4-12 12-12c3.1 0 5.8 1.2 7.9 3.1l5.7-5.7C34 6.1 29.3 4 24 4 12.9 4 4 12.9 4 24s8.9 20 20 20 20-8.9 20-20c0-1.3-.1-2.3-.4-3.5z"/><path fill="#FF3D00" d="m6.3 14.7 6.6 4.8C14.7 15.1 19 12 24 12c3.1 0 5.8 1.2 7.9 3.1l5.7-5.7C34 6.1 29.3 4 24 4 16.3 4 9.7 8.3 6.3 14.7z"/><path fill="#4CAF50" d="M24 44c5.2 0 9.9-2 13.4-5.2l-6.2-5.2C29.2 35.1 26.7 36 24 36c-5.2 0-9.6-3.3-11.3-7.9l-6.5 5C9.5 39.6 16.2 44 24 44z"/><path fill="#1976D2" d="M43.6 20.5H42V20H24v8h11.3c-.8 2.2-2.2 4.2-4.1 5.6l6.2 5.2C37 39.2 44 34 44 24c0-1.3-.1-2.3-.4-3.5z"/></svg>
            Google hesabıyla devam et
          </a>
        <?php endif; ?>
      </section>

      <section class="auth-step" data-step="2"<?= $pending ? '' : ' hidden' ?>>
        <button class="btn btn--ghost btn--sm auth__back" id="back-btn" type="button"><i data-i="arrow-left"></i>Geri</button>
        <div class="signin__head">
          <div class="signin__shield"><i data-i="shield"></i></div>
          <h1>İki adımlı doğrulama</h1>
          <p id="otp-hint">Doğrulama uygulamanızdaki (Google Authenticator vb.) 6 haneli kodu girin.</p>
        </div>
        <form id="otp-form" novalidate>
          <div class="otp" role="group" aria-label="Doğrulama kodu" id="otp-cells">
            <input inputmode="numeric" maxlength="1" placeholder=" " autocomplete="one-time-code" aria-label="1. hane">
            <input inputmode="numeric" maxlength="1" placeholder=" " aria-label="2. hane">
            <input inputmode="numeric" maxlength="1" placeholder=" " aria-label="3. hane">
            <input inputmode="numeric" maxlength="1" placeholder=" " aria-label="4. hane">
            <input inputmode="numeric" maxlength="1" placeholder=" " aria-label="5. hane">
            <input inputmode="numeric" maxlength="1" placeholder=" " aria-label="6. hane">
          </div>
          <div class="field" id="recovery-field" hidden>
            <label class="label" for="recovery">Yedek kod</label>
            <input class="input input--lg mono" id="recovery" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="xxxxx-xxxxx" maxlength="16">
          </div>
          <p class="field__error" id="otp-err" hidden></p>
          <button class="btn btn--primary btn--lg btn--block" type="submit">Doğrula ve devam et</button>
        </form>
        <p class="auth__resend"><button type="button" class="link" id="use-recovery">Telefonuma erişemiyorum, yedek kod kullan</button></p>
      </section>

      <div class="signin__trust">
        <span><i data-i="lock"></i><?= M2\Http\Request::isHttps() ? 'TLS ile şifreli bağlantı' : 'Şifresiz bağlantı — HTTPS önerilir' ?></span>
        <span><i data-i="shield"></i>Girişler kayıt altına alınır</span>
      </div>
    </div>

    <p class="signin__note">Yetkisiz erişim girişimleri kaydedilir ve engellenir.</p>
  </main>

  <footer class="signin__footer">
    <?= Page::credits() ?>
    <span class="signin__ver">v<?= $e(M2\Brand::VERSION) ?></span>
  </footer>
</div>

<script src="<?= Page::asset('assets/js/core.js') ?>"></script>
<script src="<?= Page::asset('assets/js/api.js') ?>"></script>
<script src="<?= Page::asset('assets/js/login.js') ?>"></script>
</body>
</html>
