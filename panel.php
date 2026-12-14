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

require __DIR__ . '/app/bootstrap.php';

$nonce = Page::begin();
if (Auth::user() === null) {
    Response::redirect(M2\Url::to('home'));
}
$csrf = Session::csrfToken();
$e = [Page::class, 'e'];
?><!doctype html>
<!-- Kontrol Merkezi -->
<html lang="tr">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="csrf-token" content="<?= $e($csrf) ?>">
  <title><?= $e(M2\Brand::NAME) ?></title>
  <meta name="theme-color" content="#0a0d13">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?= Page::asset('assets/vendor/xterm.css') ?>">
  <link rel="stylesheet" href="<?= Page::asset('assets/css/app.css') ?>">
  <?= Page::headMeta() ?>
  <?= Page::themeScript($nonce) ?>
</head>
<body class="is-booting">
<div class="app" id="app">

  <!-- ================= Sidebar ================= -->
  <aside class="sidebar" id="sidebar" aria-label="Ana menü">
    <div class="sidebar__head">
      <?= Page::brand('', null, '#dashboard') ?>
      <button class="icon-btn sidebar__close" data-nav-close aria-label="Menüyü kapat"><i data-i="x"></i></button>
    </div>

    <div class="server-card" id="server-card">
      <div class="server-card__top">
        <span class="status-dot" id="srv-dot"></span>
        <strong id="srv-name">Sunucu</strong>
      </div>
      <div class="server-card__meta">
        <span class="server-card__meta-text" id="srv-meta">Yükleniyor…</span>
        <button type="button" class="meta-ip-btn" id="srv-ip-toggle" title="IP Adresini Göster / Gizle" aria-label="IP adresini göster veya gizle" hidden><i data-i="eye"></i></button>
      </div>
    </div>

    <nav class="nav">
      <div class="nav__label">Yönetim</div>
      <a class="nav__link" href="#dashboard" data-view-link="dashboard" data-perm="dashboard" data-tip="Genel Bakış"><i data-i="grid"></i><span>Genel Bakış</span></a>
      <a class="nav__link" href="#files" data-view-link="files" data-perm="files.read" data-tip="Dosya Yöneticisi"><i data-i="folder"></i><span>Dosya Yöneticisi</span><em class="nav__tag">SFTP</em></a>
      <a class="nav__link" href="#terminal" data-view-link="terminal" data-perm="terminal" data-tip="Terminal"><i data-i="terminal"></i><span>Terminal</span><em class="nav__tag">SSH</em></a>
      <a class="nav__link" href="#logs" data-view-link="logs" data-perm="logs.read" data-tip="Loglar"><i data-i="list"></i><span>Loglar</span><em class="nav__count" id="err-count" hidden>0</em></a>
      <a class="nav__link" href="#build" data-view-link="build" data-perm="build" data-tip="Derleme"><i data-i="code"></i><span>Derleme</span><em class="nav__tag" id="build-tag" hidden>…</em></a>
      <a class="nav__link" href="#packages" data-view-link="packages" data-perm="build" data-tip="Paketler"><i data-i="package"></i><span>Paketler</span></a>

      <div class="nav__label">DevOps & Analiz</div>
      <a class="nav__link" href="#crashes" data-view-link="crashes" data-perm="logs.read" data-tip="Syserr & Çökme"><i data-i="alert"></i><span>Syserr & Çökme</span><em class="nav__count nav__count--warn" id="syserr-nav-count" hidden>!</em></a>
      <a class="nav__link" href="#backups" data-view-link="backups" data-perm="settings.manage" data-tip="Yedek Yöneticisi"><i data-i="database"></i><span>Yedekler</span></a>
      <a class="nav__link" href="#quests" data-view-link="quests" data-perm="files.write" data-tip="Quest Derleyici"><i data-i="zap"></i><span>Quest Derleyici</span></a>
      <a class="nav__link" href="#performance" data-view-link="performance" data-perm="dashboard" data-tip="Performans & RAM"><i data-i="activity"></i><span>Performans & RAM</span></a>
      <a class="nav__link" href="#proto" data-view-link="proto" data-perm="files.read" data-tip="Proto Denetimi"><i data-i="list"></i><span>Proto Denetimi</span></a>
      <a class="nav__link" href="#diff" data-view-link="diff" data-perm="files.read" data-tip="Dosya Karşılaştırıcı"><i data-i="columns"></i><span>Dosya Diff</span></a>
      <a class="nav__link" href="#autopack" data-view-link="autopack" data-perm="settings.manage" data-tip="OtoPack Dağıtımı"><i data-i="download-cloud"></i><span>OtoPack Dağıtımı</span><em class="nav__tag">Yama</em></a>
      <a class="nav__link" href="#protection" data-view-link="protection" data-perm="protection.view" data-tip="Koruma &amp; İzleme"><i data-i="shield"></i><span>Koruma</span><em class="nav__count nav__count--warn" id="protection-nav-count" hidden>!</em></a>
      <a class="nav__link" href="#timeline" data-view-link="timeline" data-perm="timeline.view" data-tip="Zaman Çizelgesi"><i data-i="clock"></i><span>Zaman Çizelgesi</span></a>
      <a class="nav__link" href="#serverinfo" data-view-link="serverinfo" data-perm="serverinfo.view" data-tip="Sunucu Kimlik Kartı"><i data-i="cpu"></i><span>Sunucu Kimlik Kartı</span></a>
      <div class="nav__label" data-perm="settings.manage">Güvenlik</div>
      <div class="nav__accordion" id="sec-nav-accordion" data-perm="settings.manage">
        <a class="nav__link nav__link--parent" href="#security" data-view-link="security" data-tip="Güvenlik Merkezi" id="sec-nav-toggle">
          <i data-i="shield"></i><span>Güvenlik Merkezi</span>
          <em class="nav__count nav__count--warn" id="sec-count" hidden>!</em>
          <span class="nav__chevron" id="sec-chevron" aria-hidden="true"><i data-i="chevron-down"></i></span>
        </a>
        <div id="nav-security" class="nav__sub"></div>
      </div>
      <div class="nav__label">Hesap ve sistem</div>
      <a class="nav__link" href="#users" data-view-link="users" data-perm="users.manage" data-tip="Kullanıcılar"><i data-i="users"></i><span>Kullanıcılar</span></a>
      <a class="nav__link" href="#settings" data-view-link="settings" data-tip="Ayarlar"><i data-i="settings"></i><span>Ayarlar</span></a>
      <a class="nav__link" href="#account" data-view-link="account" data-tip="Hesabım"><i data-i="user"></i><span>Hesabım</span></a>
    </nav>

    <div class="sidebar__foot">
      <button class="nav__link" id="collapse-btn" data-tip="Genişlet"><i data-i="panel-left"></i><span>Menüyü daralt</span></button>
      <div class="user-chip">
        <span id="chip-avatar"></span>
        <div class="user-chip__text"><strong id="chip-name"></strong><small id="chip-role"></small></div>
        <button class="icon-btn icon-btn--sm" data-logout aria-label="Çıkış yap" title="Çıkış yap"><i data-i="logout"></i></button>
      </div>
    </div>
  </aside>
  <div class="backdrop" data-nav-close></div>

  <!-- ================= Main ================= -->
  <div class="main">
    <header class="topbar">
      <button class="icon-btn topbar__menu" id="menu-btn" aria-label="Menüyü aç"><i data-i="menu"></i></button>
      <div class="topbar__title">
        <span class="crumb-muted" id="crumb-server">Sunucu</span><i data-i="chevron-right"></i><strong id="page-title">Genel Bakış</strong>
      </div>
      <button class="search-trigger" id="palette-btn" aria-label="Komut paleti">
        <i data-i="search"></i><span>Ara veya komut çalıştır…</span><kbd>Ctrl K</kbd>
      </button>
      <div class="topbar__actions">
        <span class="pill" id="srv-pill" title="Sunucu durumu"><span class="status-dot"></span><span>Bekleniyor</span></span>
        <button class="icon-btn" data-theme-toggle aria-label="Açık / koyu tema" title="Açık / koyu tema"><i data-i="sun" class="show-dark"></i><i data-i="moon" class="show-light"></i></button>
        <button class="icon-btn" id="notif-btn" aria-label="Son işlemler" aria-haspopup="menu" aria-expanded="false"><i data-i="bell"></i></button>
        <button class="avatar-btn" id="user-btn" aria-label="Hesap menüsü" aria-haspopup="menu" aria-expanded="false"><span id="top-avatar"></span></button>
      </div>
    </header>

    <div class="top-progress" id="top-progress" aria-hidden="true"><span></span></div>
    <div class="page-loader" id="page-loader" role="status" aria-live="polite" hidden>
      <div class="page-loader__card">
        <span class="page-loader__spin" aria-hidden="true"></span>
        <div><strong id="page-loader-title">Sunucu yükleniyor…</strong><small id="page-loader-sub"></small></div>
      </div>
    </div>
    <main class="content" id="content">

      <!-- ============ DASHBOARD ============ -->
      <section class="view" data-view="dashboard" aria-labelledby="h-dash">
        <div class="page-head">
          <div>
            <h1 id="h-dash">Genel Bakış</h1>
            <div class="page-head__meta" id="dash-meta">
              <span><i data-i="server"></i><span id="meta-system">—</span></span>
              <span class="meta-host-box"><i data-i="globe"></i><span class="mono" id="meta-host">—</span><button type="button" class="meta-ip-btn" id="meta-ip-toggle" title="IP Adresini Göster / Gizle" aria-label="IP adresini göster veya gizle"><i data-i="eye"></i></button></span>
              <span><i data-i="folder"></i><a class="mono link" id="meta-root" href="#settings" data-goto-settings="set-paths">—</a></span>
              <span><i data-i="clock"></i>Sunucu açık: <strong id="meta-uptime">—</strong></span>
            </div>
          </div>
          <div class="page-head__actions" data-perm="server.control">
            <button class="btn btn--secondary" data-action="restart" id="btn-restart" disabled><i data-i="refresh"></i>Yeniden başlat</button>
            <button class="btn btn--danger-soft" data-action="stop" id="btn-stop" disabled><i data-i="square"></i>Durdur</button>
            <button class="btn btn--primary" data-action="start" id="btn-start" disabled><i data-i="play"></i>Başlat</button>
          </div>
        </div>

        <div class="empty-card" id="dash-setup" hidden>
          <div class="empty-icon"><i data-i="plug"></i></div>
          <h2>Sunucu bağlantısı ayarlanmamış</h2>
          <p class="muted">Panelin FreeBSD sunucunuza SSH ile bağlanabilmesi için adres ve giriş bilgilerini girin.</p>
          <a class="btn btn--primary" href="#settings" data-goto-settings="set-conn" data-perm="settings.manage"><i data-i="settings"></i>Bağlantıyı ayarla</a>
          <p class="muted sm" data-perm-not="settings.manage">Bağlantıyı bir yönetici ayarlamalı.</p>
        </div>
        <div class="notice notice--error" id="dash-error" hidden></div>

        <div id="dash-body">
          <div class="stats" id="stats"></div>
          <div class="grid-dash">
            <div class="card card--flush">
              <div class="card__head">
                <div>
                  <h2>Servisler</h2>
                  <p class="muted sm" id="svc-sub">Veritabanı, auth ve kanal çekirdekleri</p>
                </div>
                <div class="card__tools">
                  <span class="muted sm hide-sm" id="svc-summary"></span>
                  <button class="btn btn--primary btn--sm" id="btn-svc-start-chan" data-perm="server.control"><i data-i="play"></i><span>Kanalları Başlat</span></button>
                  <button class="btn btn--danger-soft btn--sm" id="btn-svc-stop-chan" data-perm="server.control"><i data-i="square"></i><span>Kanalları Durdur</span></button>
                  <button class="btn btn--ghost btn--sm" id="svc-refresh"><i data-i="refresh"></i><span class="hide-sm">Yenile</span></button>
                </div>
              </div>
              <div class="channel-strip" id="channel-strip">
                <span class="channel-strip__title"><i data-i="layers"></i> Kanallar:</span>
                <div class="channel-strip__list" id="channel-strip-list" style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;">
                  <span class="muted sm">Kanallar taranıyor…</span>
                </div>
              </div>
              <div class="table-wrap">
                <table class="table">
                  <thead>
                    <tr>
                      <th>Servis</th><th>Durum</th><th class="hide-sm">Port</th><th class="hide-xl">PID</th>
                      <th>CPU</th><th class="hide-md">Bellek</th><th class="hide-md">Süre</th><th class="ta-r"></th>
                    </tr>
                  </thead>
                  <tbody id="svc-body"></tbody>
                </table>
              </div>
            </div>
            <div class="stack">
              <div class="card" data-perm="server.control">
                <div class="card__head"><h2>Hızlı işlemler</h2></div>
                <div class="quick" id="quick"></div>
              </div>
              <div class="card">
                <div class="card__head"><h2>Son işlemler</h2><a class="link sm" href="#users" data-perm="audit.view" data-goto-audit>Tümü</a></div>
                <ul class="activity" id="activity"><li class="muted sm">Yükleniyor…</li></ul>
              </div>
            </div>
          </div>
        </div>
      </section>

      <!-- ============ FILES ============ -->
      <section class="view" data-view="files" aria-labelledby="h-files">
        <div class="page-head">
          <div>
            <h1 id="h-files">Dosya Yöneticisi</h1>
            <p>SFTP üzerinden güvenli dosya erişimi. Dosyaları sürükleyip bırakarak yükleyebilirsiniz.</p>
          </div>
          <div class="page-head__actions" data-perm="files.write">
            <button class="btn btn--secondary" id="fm-newdir"><i data-i="folder-plus"></i>Yeni klasör</button>
            <button class="btn btn--secondary" id="fm-newfile"><i data-i="file-plus"></i>Yeni dosya</button>
            <button class="btn btn--primary" id="fm-upload"><i data-i="upload"></i>Yükle</button>
          </div>
        </div>

        <div class="card card--flush fm" id="fm">
          <div class="fm__bar">
            <nav class="crumbs" id="crumbs" aria-label="Konum"></nav>
            <div class="fm__tools">
              <label class="input-wrap"><i data-i="search"></i><input class="input input--sm" id="fm-search" placeholder="Bu klasörde ara" autocomplete="off"></label>
              <button class="icon-btn" id="fm-home" aria-label="Oyun dizinine dön" title="Oyun dizinine dön" hidden><i data-i="home"></i></button>
              <button class="icon-btn" id="fm-goto" aria-label="Klasöre git" title="Klasöre git (tam yol)" hidden><i data-i="arrow-right"></i></button>
              <button class="icon-btn" id="fm-refresh" aria-label="Yenile" title="Yenile"><i data-i="refresh"></i></button>
            </div>
          </div>
          <div class="fm__selbar" id="selbar" hidden>
            <span id="sel-count"></span>
            <button class="btn btn--secondary btn--sm" id="sel-download"><i data-i="download"></i>İndir</button>
            <button class="btn btn--danger-soft btn--sm" id="sel-delete" data-perm="files.write"><i data-i="trash"></i>Sil</button>
            <button class="btn btn--ghost btn--sm" id="sel-clear">Seçimi kaldır</button>
          </div>
          <div class="table-wrap">
            <table class="table table--files">
              <thead>
                <tr>
                  <th class="col-check"><input type="checkbox" class="check" id="check-all" aria-label="Tümünü seç"></th>
                  <th><button class="th-sort" data-sort="name">Ad<i data-i="chevron-down"></i></button></th>
                  <th class="hide-sm"><button class="th-sort" data-sort="size">Boyut<i data-i="chevron-down"></i></button></th>
                  <th class="hide-md">İzinler</th>
                  <th class="hide-sm"><button class="th-sort" data-sort="mtime">Değiştirilme<i data-i="chevron-down"></i></button></th>
                  <th class="ta-r"></th>
                </tr>
              </thead>
              <tbody id="fm-body"></tbody>
            </table>
          </div>
          <div class="fm__empty" id="fm-empty" hidden>
            <i data-i="folder"></i>
            <strong id="fm-empty-title">Bu klasör boş</strong>
            <span id="fm-empty-text"></span>
          </div>
          <div class="fm__loading" id="fm-loading" hidden><span class="spinner"></span>Yükleniyor…</div>
          <div class="fm__foot">
            <span id="fm-info"></span>
            <span class="mono" id="fm-target"></span>
          </div>
          <div class="dropzone" aria-hidden="true">
            <div><i data-i="upload"></i><strong>Dosyaları buraya bırakın</strong><span id="dz-path"></span></div>
          </div>
        </div>
        <input type="file" id="file-input" multiple hidden>
      </section>

      <!-- ============ TERMINAL ============ -->
      <section class="view view--terminal" data-view="terminal" aria-labelledby="h-term">
        <div class="page-head hide-sm">
          <div>
            <h1 id="h-term">Terminal</h1>
            <p>Tarayıcı içi SSH oturumu. Sağdaki kütüphaneden bir komuta tıklayın, terminale yazılsın.</p>
          </div>
        </div>
        <div class="term-layout">
          <div class="term-window" id="term-window">
            <div class="term-tabs">
              <div class="term-tabs__list" id="term-tabs" role="tablist"></div>
              <div class="term-tabs__tools">
                <span class="term-status" id="term-status"><span class="status-dot"></span><span class="hide-sm">Bağlı değil</span></span>
                <button class="term-btn" id="lib-toggle" aria-label="Komut kütüphanesi" title="Komut kütüphanesi"><i data-i="book"></i></button>
                <button class="term-btn" id="term-reconnect" aria-label="Yeniden bağlan" title="Yeniden bağlan"><i data-i="refresh"></i></button>
                <button class="term-btn" id="term-full" aria-label="Tam ekran" title="Tam ekran"><i data-i="maximize"></i></button>
              </div>
            </div>
            <div class="term-stage" id="term-stage">
              <div class="term-overlay" id="term-overlay" hidden>
                <div class="term-overlay__box">
                  <span class="spinner" id="term-overlay-spin"></span>
                  <strong id="term-overlay-title">Bağlanıyor…</strong>
                  <p id="term-overlay-text"></p>
                  <button class="btn btn--primary btn--sm" id="term-overlay-btn" hidden><i data-i="refresh"></i>Yeniden bağlan</button>
                </div>
              </div>
            </div>
            <div class="term-keys" aria-label="Özel tuşlar">
              <button data-key="lib" class="term-keys__lib">Komutlar</button>
              <button data-key="tab">Tab</button>
              <button data-key="ctrlc">Ctrl+C</button>
              <button data-key="up">↑</button>
              <button data-key="down">↓</button>
              <button data-key="ctrll">Ctrl+L</button>
              <button data-key="esc">Esc</button>
            </div>
          </div>

          <aside class="cmdlib" id="cmdlib" aria-label="Komut kütüphanesi">
            <div class="cmdlib__head">
              <div class="seg cmdlib__tabs" role="tablist">
                <button class="is-active" data-lib-tab="ready" role="tab"><i data-i="zap"></i>Hazır komutlar</button>
                <button data-lib-tab="user" role="tab"><i data-i="star"></i>Komutlarım<span class="seg__count" id="ucmd-count">0</span></button>
              </div>
              <button class="icon-btn icon-btn--sm cmdlib__close" data-lib-close aria-label="Kütüphaneyi kapat"><i data-i="x"></i></button>
            </div>
            <div class="cmdlib__search">
              <label class="input-wrap"><i data-i="search"></i><input class="input input--sm" id="lib-q" placeholder="Komut ara… (quest, mysql, port)" autocomplete="off" spellcheck="false"></label>
              <div class="cmdlib__profile">
                <i data-i="folder"></i><span>Yapı:</span><code id="lib-root"></code>
                <a href="#settings" class="link" data-goto-settings="set-paths" data-perm="settings.manage">Değiştir</a>
              </div>
            </div>
            <div class="cmdlib__body" id="lib-body"></div>
            <div class="cmdlib__foot" id="lib-foot"></div>
          </aside>
        </div>
        <div class="lib-backdrop" data-lib-close></div>
        <input type="file" id="lib-import" accept=".json,application/json" hidden>
      </section>

      <!-- ============ LOGS ============ -->
      <section class="view" data-view="logs" aria-labelledby="h-logs">
        <div class="page-head">
          <div>
            <h1 id="h-logs">Loglar</h1>
            <p>Çekirdeklerin syserr / syslog dosyalarını canlı izleyin ve filtreleyin.</p>
          </div>
          <div class="page-head__actions">
            <button class="btn btn--secondary" id="log-download"><i data-i="download"></i>Dosyayı indir</button>
            <button class="btn btn--danger-soft" id="log-clear" data-perm="logs.clear"><i data-i="eraser"></i>Temizle</button>
          </div>
        </div>
        <div class="card card--flush">
          <div class="log-bar">
            <div class="log-bar__left">
              <select class="input input--sm select" id="log-service" aria-label="Servis"></select>
              <div class="seg" id="log-file" role="tablist">
                <button class="is-active" data-file="syserr">syserr</button>
                <button data-file="syslog">syslog</button>
              </div>
            </div>
            <div class="log-bar__right">
              <select class="input input--sm select" id="log-level" aria-label="Seviye">
                <option value="">Tüm seviyeler</option>
                <option value="ERROR">Sadece ERROR</option>
                <option value="WARN">Sadece WARN</option>
                <option value="INFO">Sadece INFO</option>
              </select>
              <label class="input-wrap"><i data-i="search"></i><input class="input input--sm" id="log-q" placeholder="Loglarda ara" autocomplete="off"></label>
              <label class="switch"><input type="checkbox" id="log-follow" checked><span class="switch__track"></span><span>Canlı</span></label>
            </div>
          </div>
          <div class="log" id="log" role="log" aria-live="off"></div>
          <div class="log-foot"><span id="log-info"></span><span class="mono" id="log-path"></span></div>
        </div>
      </section>

      <!-- ============ BUILD ============ -->
      <section class="view" data-view="build" aria-labelledby="h-build">
        <div class="page-head">
          <div>
            <h1 id="h-build">Derleme</h1>
            <p>Kaynak kodu (game, db ve kütüphaneler) sunucuda derleyin. Eksik paketler bulunur ve kurulur, hatalar açıklanır, çıkan dosya tek tıkla kurulur.</p>
          </div>
          <div class="page-head__actions">
            <button class="btn btn--secondary" id="b-rescan"><i data-i="search"></i>Kaynakları tara</button>
          </div>
        </div>

        <div class="build-grid">
          <div class="build-col">
            <div class="card" id="b-source-card">
              <div class="card__head"><div><h2>1 · Kaynak kod</h2><p class="muted sm">Sunucudaki kaynak klasörleri otomatik bulunur (game/src ve db/src Makefile’ı ya da CMake projesi).</p></div></div>
              <div class="field">
                <label class="label" for="b-root">Kaynak klasörü</label>
                <select class="input select mono" id="b-root-select" aria-label="Bulunan kaynaklar"></select>
                <input class="input mono" id="b-root" name="root" placeholder="/usr/src/Server" spellcheck="false" autocomplete="off">
                <span class="hint">Listede yoksa tam yolu yazın: içinde <code>game/</code> ve <code>db/</code> klasörleri olan klasör.</span>
                <p class="field__error" hidden></p>
              </div>
              <div class="b-comps" id="b-comps" hidden>
                <div class="b-comps__head"><span class="label">Derlenecek bileşenler</span><button type="button" class="link sm" id="b-comps-all">Tümünü seç</button></div>
                <div class="b-comps__list" id="b-comps-list"></div>
              </div>
              <div class="b-opts">
                <label class="checkbox"><input type="checkbox" class="check" id="b-clean">Temiz derleme (önce <code>make clean</code>)</label>
                <label class="checkbox"><input type="checkbox" class="check" id="b-autofix" checked>Eksik paket / yol hatası olursa düzelt ve tekrar dene</label>
                <div class="field"><label class="label" for="b-jobs">Paralel iş (-j)</label><input class="input" id="b-jobs" type="number" min="0" max="64" placeholder="Otomatik (işlemci sayısı)"></div>
              </div>
              <div class="card__foot">
                <button type="button" class="btn btn--secondary" id="b-analyze"><i data-i="check-circle"></i>Ön kontrol</button>
                <button type="button" class="btn btn--primary" id="b-start"><i data-i="play"></i>Derlemeyi başlat</button>
              </div>
            </div>

            <div class="card" id="b-req-card" hidden>
              <div class="card__head"><div><h2>2 · Gereksinimler</h2><p class="muted sm" id="b-req-sub"></p></div><span class="badge" id="b-req-badge"></span></div>
              <div class="b-sys" id="b-sys"></div>
              <div class="b-actions" id="b-req-actions"></div>
              <div class="b-req" id="b-req"></div>
            </div>
          </div>

          <div class="build-col">
            <div class="card card--flush" id="b-run-card">
              <div class="b-run-head">
                <div class="b-run-title"><span class="status-dot" id="b-dot"></span><strong id="b-title">Henüz derleme yok</strong><span class="muted sm" id="b-time"></span></div>
                <div class="b-run-actions">
                  <span class="badge badge--warning" data-job-offline hidden title="İş sunucuda çalışmaya devam ediyor; panel yeniden bağlanmayı deniyor.">Bağlantı koptu · iş sürüyor</span>
                  <span class="badge badge--warning" id="b-warn" hidden></span>
                  <button class="btn btn--danger-soft btn--sm" id="b-stop" hidden><i data-i="square"></i>Durdur</button>
                  <button class="btn btn--secondary btn--sm" id="b-clear" hidden><i data-i="trash-2"></i>Temizle</button>
                </div>
              </div>
              <div class="b-steps" id="b-steps"></div>
              <div class="b-log" id="b-log" role="log" aria-live="off"><div class="b-log__empty">Derleme başlatınca çıktı burada canlı akar.</div></div>
              <div class="b-log-foot"><label class="switch"><input type="checkbox" id="b-follow" checked><span class="switch__track"></span><span>Sona kaydır</span></label><label class="switch"><input type="checkbox" id="b-errors-only"><span class="switch__track"></span><span>Yalnızca hata / uyarı</span></label></div>
            </div>

            <div class="card" id="b-diag-card" hidden>
              <div class="card__head"><div><h2>Ne oldu?</h2><p class="muted sm">Hata satırları otomatik okundu.</p></div>
                <button class="btn btn--secondary btn--sm" id="b-ai"><i data-i="zap"></i>Yapay zekâ ile analiz et</button></div>
              <div id="b-diag"></div>
              <div id="b-ai-out" hidden></div>
            </div>

            <div class="card" id="b-art-card" hidden>
              <div class="card__head"><div><h2>3 · Çıkan dosyalar</h2><p class="muted sm">Sunucuya kurunca eskisi <code>.bak-tarih</code> olarak yedeklenir. Çalışan kanallar etkilenmez; yeni sürüm yeniden başlatınca devreye girer.</p></div></div>
              <div id="b-art"></div>
            </div>

            <div class="card" id="b-rb-card" hidden>
              <div class="card__head">
                <div><h2>4 · Kurulumu geri al</h2><p class="muted sm">Yeni ikili sorun çıkardığında önceki sürüme dönün. Şu anki dosya da yedeklenir, yani geri alma da geri alınabilir.</p></div>
                <div class="card__tools">
                  <select class="input input--sm select" id="b-rb-kind" aria-label="Servis türü">
                    <option value="game">game servisleri</option>
                    <option value="db">db servisleri</option>
                  </select>
                  <button class="btn btn--secondary btn--sm" id="b-rb-refresh" type="button"><i data-i="history"></i>Yedekleri listele</button>
                </div>
              </div>
              <div id="b-rb"></div>
            </div>
          </div>
        </div>
      </section>

      <!-- ============ PACKAGES ============ -->
      <section class="view" data-view="packages" aria-labelledby="h-pk">
        <div class="page-head">
          <div>
            <h1 id="h-pk">Paketler</h1>
            <p>Derleyiciler, kütüphaneler, veritabanı ve sunucu araçları. Sunucunun paket deposu kapalıysa kaynaktan (ports) kurulur.</p>
          </div>
          <div class="page-head__actions">
            <div class="seg" role="tablist" id="pk-tabs">
              <button class="is-active" data-pk-tab="pkg">Paket yükleyici</button>
              <button data-pk-tab="sys" data-perm="settings.manage">Sistem ve veritabanı</button>
            </div>
            <button class="btn btn--secondary" id="pk-refresh"><i data-i="refresh"></i>Yenile</button>
          </div>
        </div>

        <div class="card job-mini" data-job-mini hidden>
          <div class="job-mini__head">
            <span class="status-dot" data-jm="dot"></span><strong data-jm="title"></strong>
            <span class="badge badge--warning" data-job-offline hidden>Bağlantı koptu · iş sürüyor</span>
            <span class="muted sm" data-jm="time"></span>
            <button type="button" class="btn btn--danger-soft btn--sm" data-jm="cancel" data-job-cancel hidden><i data-i="square"></i>İptal et</button>
            <a class="link sm" href="#build">Tam çıktı</a>
          </div>
          <p class="job-mini__now" data-jm="now" hidden></p>
          <pre class="job-mini__log" data-jm="log"></pre>
        </div>

        <div data-pk-pane="pkg">
          <div class="pk-mode" id="pk-mode"></div>
          <div class="pk-toolbar">
            <label class="input-wrap pk-search"><i data-i="search"></i><input class="input" id="pk-q" placeholder="Paket ara (ör. gcc, python, mysql, tmux)" autocomplete="off" spellcheck="false"></label>
            <button class="btn btn--secondary" id="pk-search-server"><i data-i="globe"></i>Tüm depoda ara</button>
            <label class="checkbox"><input type="checkbox" class="check" id="pk-m2">Metin2 için önerilenler</label>
            <label class="checkbox"><input type="checkbox" class="check" id="pk-inst">Kurulu olanlar</label>
            <button class="btn btn--secondary" id="pk-add-own"><i data-i="plus"></i>Kendi paketimi ekle</button>
          </div>
          <p class="cat-line" id="pk-catalog"></p>
          <div class="card" id="pk-results" hidden></div>
          <div id="pk-cats"><div class="card"><p class="muted">Yükleniyor…</p></div></div>
          <div class="pk-bar" id="pk-bar" hidden>
            <span id="pk-bar-text"></span>
            <button class="btn btn--ghost btn--sm" id="pk-clear">Seçimi temizle</button>
            <button class="btn btn--danger-soft btn--sm" id="pk-remove"><i data-i="trash"></i>Kaldır</button>
            <button class="btn btn--primary btn--sm" id="pk-install"><i data-i="download"></i>Kur</button>
          </div>
        </div>

        <div data-pk-pane="sys" hidden>
          <div id="sys-body"><div class="card"><p class="muted">Yükleniyor…</p></div></div>
        </div>
      </section>

      <!-- ============ SECURITY ============ -->
      <section class="view" data-view="security" aria-labelledby="h-sec">
        <div class="page-head">
          <div>
            <h1 id="h-sec">Güvenlik Merkezi</h1>
            <p id="sec-sub">Saldırı durumu, güvenlik duvarı ve kaba kuvvet engelleyiciler. Kurulu her koruma aracının kendi penceresi sol menüde görünür.</p>
          </div>
          <div class="page-head__actions">
            <div class="seg" role="tablist" id="sec-tabs"></div>
            <button class="btn btn--secondary" id="sec-refresh"><i data-i="refresh"></i>Yenile</button>
          </div>
        </div>
        <div class="card job-mini" data-job-mini hidden>
          <div class="job-mini__head">
            <span class="status-dot" data-jm="dot"></span><strong data-jm="title"></strong>
            <span class="badge badge--warning" data-job-offline hidden>Bağlantı koptu · iş sürüyor</span>
            <span class="muted sm" data-jm="time"></span>
            <button type="button" class="btn btn--danger-soft btn--sm" data-jm="cancel" data-job-cancel hidden><i data-i="square"></i>İptal et</button>
            <a class="link sm" href="#build">Tam çıktı</a>
          </div>
          <p class="job-mini__now" data-jm="now" hidden></p>
          <pre class="job-mini__log" data-jm="log"></pre>
        </div>
        <div class="result result--warn sec-pending" id="sec-pending" hidden></div>
        <div id="sec-body"><div class="card"><p class="muted">Yükleniyor…</p></div></div>
      </section>

      <!-- ============ CRASHES & SYSERR ============ -->
      <section class="view" data-view="crashes" aria-labelledby="h-crashes">
        <div class="page-head">
          <div>
            <h1 id="h-crashes">Syserr &amp; Çökme Merkezi</h1>
            <p>Tüm çekirdeklerin syserr hata radarı, GDB Core Dump (çökme) analizörü ve AI çözüm asistanı.</p>
          </div>
          <div class="page-head__actions">
            <label class="switch" title="Çöken kanalları otomatik yeniden başlat">
              <input type="checkbox" id="watchdog-toggle">
              <span class="switch__track"></span>
              <span class="bold">Otomatik Watchdog</span>
            </label>
            <button class="btn btn--danger-soft btn--sm" id="btn-clear-all-syserr"><i data-i="trash"></i><span>Tüm Syserr'leri Temizle</span></button>
            <button class="btn btn--secondary btn--sm" id="btn-refresh-crashes"><i data-i="refresh"></i><span>Yenile</span></button>
          </div>
        </div>

        <div class="seg seg--page" id="crashes-tabs" role="tablist">
          <button class="is-active" data-ctab="radar"><i data-i="alert"></i>Syserr Radarı</button>
          <button data-ctab="cores"><i data-i="activity"></i>Core Dump (Çökmeler)</button>
          <button data-ctab="watchdog"><i data-i="refresh"></i>Watchdog Bilgi</button>
        </div>

        <!-- Tab 1: Syserr Radarı -->
        <div id="pane-syserr-radar">
          <div class="grid grid--3 mb-3" id="syserr-summary-cards"></div>
          <div class="card card--flush">
            <div class="table-wrap">
              <table class="table">
                <thead><tr><th>Çekirdek</th><th>Durum</th><th>Boyut</th><th>Son Değişiklik</th><th>Son Hatalar</th><th class="ta-r">İşlem</th></tr></thead>
                <tbody id="syserr-radar-body"><tr><td colspan="6" class="muted ta-c">Taranıyor…</td></tr></tbody>
              </table>
            </div>
          </div>
        </div>

        <!-- Tab 2: Core Dumps -->
        <div id="pane-core-dumps" hidden>
          <div class="card card--flush mb-3" id="crash-groups-card">
            <div class="card__head">
              <div>
                <h2>Çökme Grupları (Kök Neden Analizi)</h2>
                <p class="muted sm">Benzer çağrı yığını (call stack) imzasına sahip çökmeler kök nedenlerine göre gruplanır.</p>
              </div>
              <div>
                <button class="btn btn--secondary btn--sm" id="btn-scan-crash-groups"><i data-i="refresh"></i><span>Grupları Tara</span></button>
              </div>
            </div>
            <div class="table-wrap">
              <table class="table">
                <thead>
                  <tr>
                    <th>Servis / İmza</th>
                    <th>En Üst Çerçeve</th>
                    <th>Tekrar</th>
                    <th>İlk / Son Görülme</th>
                    <th>Durum</th>
                    <th class="ta-r">İşlem / Öneri</th>
                  </tr>
                </thead>
                <tbody id="crash-groups-list-body">
                  <tr><td colspan="6" class="muted ta-c">Çökme grupları yükleniyor…</td></tr>
                </tbody>
              </table>
            </div>
          </div>

          <div class="card card--flush">
            <div class="card__head"><div><h2>Sunucudaki Core Dump Dosyaları</h2><p class="muted sm">GDB ile stacktrace ve çökme analizi yapabilirsiniz.</p></div></div>
            <div class="table-wrap">
              <table class="table">
                <thead><tr><th>Core Dosyası</th><th>Uygulama</th><th>Boyut</th><th>Oluşma Tarihi</th><th class="ta-r">İşlem</th></tr></thead>
                <tbody id="crashes-list-body"><tr><td colspan="5" class="muted ta-c">Core dosyası aranıyor…</td></tr></tbody>
              </table>
            </div>
          </div>
          <div class="card mt-3" id="gdb-result-card" hidden>
            <div class="card__head">
              <div><h2 id="gdb-title">GDB Çökme Analizi</h2><p class="muted sm" id="gdb-sub"></p></div>
              <div><button class="btn btn--primary btn--sm" id="btn-gdb-ai"><i data-i="zap"></i><span>AI ile Çözüm İste</span></button></div>
            </div>
            <div class="result result--info mb-2" id="gdb-ai-box" hidden></div>
            <pre class="job-mini__log" id="gdb-output" style="max-height:450px;overflow:auto"></pre>
          </div>
        </div>

        <!-- Tab 3: Watchdog -->
        <div id="pane-watchdog" hidden>
          <div class="card">
            <h3>Otomatik İyileştirme (Watchdog) Nasıl Çalışır?</h3>
            <p class="muted sm">Sunucuda beklenmedik bir şekilde çöken veya duran çekirdekler (db, auth, kanallar) panel tarafından anında algılanarak otomatik olarak yeniden başlatılır. Sonsuz döngüleri engellemek için 15 dakikada en fazla 3 kurtarma denemesi yapılır.</p>
            <div class="mt-3" id="watchdog-live-status"></div>
          </div>
        </div>
      </section>

      <!-- ============ BACKUPS ============ -->
      <section class="view" data-view="backups" aria-labelledby="h-backups">
        <div class="page-head">
          <div>
            <h1 id="h-backups">Yedekleme &amp; Geri Yükleme Yöneticisi</h1>
            <p>Sunucu ve veritabanı yedeklerini görüntüleyin, doğrudan indirin veya tek tıkla geri yükleyin (rollback).</p>
          </div>
          <div class="page-head__actions">
            <button class="btn btn--primary btn--sm" id="btn-create-backup"><i data-i="plus"></i><span>Yeni Yedek Al</span></button>
            <button class="btn btn--secondary btn--sm" id="btn-refresh-backups"><i data-i="refresh"></i><span>Yenile</span></button>
          </div>
        </div>
        <div class="card card--flush">
          <div class="table-wrap">
            <table class="table">
              <thead><tr><th>Yedek Dosyası</th><th>Tür</th><th>Konum</th><th>Boyut</th><th>Tarih</th><th class="ta-r">İşlemler</th></tr></thead>
              <tbody id="backups-table-body"><tr><td colspan="6" class="muted ta-c">Yedekler yükleniyor…</td></tr></tbody>
            </table>
          </div>
        </div>

        <div class="card" id="bk-offsite"></div>
      </section>

      <!-- ============ QUESTS ============ -->
      <section class="view" data-view="quests" aria-labelledby="h-quests">
        <div class="page-head">
          <div>
            <h1 id="h-quests">Akıllı Quest Derleyici &amp; Editör</h1>
            <p>Quest ve Lua dosyalarını UTF-8 Türkçe karakter korumalı olarak düzenleyin, saniyeler içinde <code>qc</code> ile derleyin.</p>
          </div>
          <div class="page-head__actions">
            <button class="btn btn--secondary btn--sm" id="btn-save-current-quest" disabled><i data-i="save"></i><span>Kaydet</span></button>
            <button class="btn btn--primary btn--sm" id="btn-compile-current-quest" disabled><i data-i="zap"></i><span>Questi Derle (QC)</span></button>
            <button class="btn btn--secondary btn--sm" id="btn-refresh-quests"><i data-i="refresh"></i><span>Yenile</span></button>
          </div>
        </div>
        <div class="grid grid--2" style="grid-template-columns: 290px 1fr; gap:16px;">
          <!-- Quest File Tree -->
          <div class="card card--flush" style="max-height: calc(100vh - 190px); display:flex; flex-direction:column;">
            <div style="padding:10px 12px; border-bottom:1px solid var(--border);">
              <input class="input" id="quest-search" placeholder="Quest ara… (ör. dungeon, horse)" autocomplete="off">
            </div>
            <div style="flex:1; overflow-y:auto; padding:6px;" id="quest-files-tree">Yükleniyor…</div>
          </div>
          <!-- Quest Editor Container -->
          <div class="card card--flush" style="display:flex; flex-direction:column; max-height: calc(100vh - 190px);">
            <div style="padding:8px 16px; border-bottom:1px solid var(--border); display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:8px;">
              <div style="display:flex; align-items:center; gap:8px;">
                <strong id="current-quest-title">Bir quest seçin</strong>
                <span class="badge badge--info" id="quest-lang-badge" hidden>Lua</span>
                <span class="badge badge--success" id="quest-enc-badge" hidden>UTF-8</span>
              </div>
              <div class="table-actions">
                <span class="muted sm" id="quest-meta-info"></span>
                <button class="btn btn--primary-soft btn--sm" id="btn-editor-mode-toggle" title="Renklendirmeyi aç/kapat"><i data-i="code"></i><span>Renklendir</span></button>
              </div>
            </div>
            <div style="position:relative; flex:1; min-height:360px; display:flex; overflow:hidden;">
              <textarea class="code-area" id="quest-editor" spellcheck="false" style="width:100%; height:100%; border:none; resize:none; font:12.5px/1.6 var(--mono); padding:14px; background:var(--surface); color:var(--text); tab-size:4;" placeholder="Sol listeden düzenlemek istediğiniz bir quest dosyası seçin…" disabled></textarea>
              <pre id="quest-syntax-preview" class="code-block" style="position:absolute; inset:0; margin:0; padding:14px; font:12.5px/1.6 var(--mono); pointer-events:none; overflow:auto; background:var(--surface); display:none;"></pre>
            </div>
            <div style="border-top:1px solid var(--border); padding:10px 16px; background:var(--surface-2);">
              <div style="display:flex; align-items:center; justify-content:space-between;">
                <strong style="font-size:12.5px;">QC Derleyici Çıktısı</strong>
                <span id="qc-status-indicator" class="badge">Bekliyor</span>
              </div>
              <pre class="job-mini__log mt-1" id="quest-qc-output" style="max-height:120px; overflow:auto; margin:0; font-size:11.5px;">Derleme bekleniyor…</pre>
            </div>
          </div>
        </div>
      </section>

      <!-- ============ PERFORMANCE ============ -->
      <section class="view" data-view="performance" aria-labelledby="h-perf">
        <div class="page-head">
          <div>
            <h1 id="h-perf">Bellek Sızıntısı &amp; Performans Takibi</h1>
            <p>Her çekirdeğin (DB, Auth, CH1, CH2, CH99) anlık RAM/CPU tüketimi ve port bağlantı analizi.</p>
          </div>
          <div class="page-head__actions">
            <button class="btn btn--secondary btn--sm" id="btn-refresh-perf"><i data-i="refresh"></i><span>Yenile</span></button>
          </div>
        </div>
        <div class="grid grid--3 mb-3" id="perf-summary-cards"></div>
        <div class="card card--flush">
          <div class="card__head"><div><h2>Çekirdek Bazlı RAM &amp; İşlemci Tüketimi</h2><p class="muted sm">1.2 GB üzerindeki 32-bit çekirdekler bellek sızıntısı riski taşır.</p></div></div>
          <div class="table-wrap">
            <table class="table">
              <thead><tr><th>Çekirdek</th><th>Durum</th><th>Port</th><th>PID</th><th>RAM Tüketimi</th><th>CPU %</th><th>Uptime</th><th>Sızıntı Durumu</th></tr></thead>
              <tbody id="perf-table-body"><tr><td colspan="8" class="muted ta-c">Yükleniyor…</td></tr></tbody>
            </table>
          </div>
        </div>

        <div class="card card--flush mt-3" id="perf-trends-card">
          <div class="card__head">
            <div>
              <h2>24 Saatlik Bellek Eğilimi &amp; Sızıntı Analizi</h2>
              <p class="muted sm">Her çekirdeğin kesintisiz çalışma segmentindeki doğrusal RSS artış hızı ve güncelleme öncesi/sonrası bellek farkı.</p>
            </div>
            <div>
              <button class="btn btn--secondary btn--sm" id="btn-sample-now"><i data-i="activity"></i><span>Şimdi Örnekle</span></button>
            </div>
          </div>
          <div class="table-wrap">
            <table class="table">
              <thead>
                <tr>
                  <th>Çekirdek</th>
                  <th>Mevcut RSS</th>
                  <th>Büyüme Hızı (Eğim)</th>
                  <th>Toplam Artış</th>
                  <th>Yeniden Başlatma</th>
                  <th>Son Sürüm Farkı</th>
                  <th>Sızıntı Durumu</th>
                </tr>
              </thead>
              <tbody id="perf-trends-body">
                <tr><td colspan="7" class="muted ta-c">Eğilim analizi yükleniyor…</td></tr>
              </tbody>
            </table>
          </div>
        </div>

        <!-- Disk & ZFS Health Card -->
        <div class="card card--flush mt-3" id="disk-health-card">
          <div class="card__head">
            <div>
              <h2>Disk &amp; ZFS Sağlığı</h2>
              <p class="muted sm">ZFS depolama havuzları, veri setleri, dosya sistemi dolulukları ve SMART donanım durumu.</p>
            </div>
            <div>
              <button class="btn btn--secondary btn--sm" id="btn-refresh-disk-health"><i data-i="refresh-cw"></i><span>Diskleri Tara</span></button>
            </div>
          </div>

          <div class="grid grid--3 p-3 gap-2" id="disk-health-summary-cards"></div>

          <div class="p-3" id="disk-health-suggestion-box"></div>

          <div class="table-wrap">
            <table class="table">
              <thead>
                <tr>
                  <th>Depolama / Havuz / Mount</th>
                  <th>Tür</th>
                  <th>Toplam</th>
                  <th>Kullanılan</th>
                  <th>Boş</th>
                  <th>Doluluk %</th>
                  <th>Sağlık Durumu</th>
                </tr>
              </thead>
              <tbody id="disk-health-table-body">
                <tr><td colspan="7" class="muted ta-c">Disk sağlığı verileri yükleniyor…</td></tr>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- ============ DIFF ============ -->
      <section class="view" data-view="diff" aria-labelledby="h-diff">
        <div class="page-head">
          <div>
            <h1 id="h-diff">Görsel Dosya Karşılaştırıcı (Diff)</h1>
            <p>Sunucu dosyalarını veya bir dosya ile otomatik alınan <code>.m2panel.bak</code> yedeğini yan yana renkli diff olarak karşılaştırın.</p>
          </div>
          <div class="page-head__actions">
            <button class="btn btn--primary btn--sm" id="btn-run-diff"><i data-i="columns"></i><span>Karşılaştır</span></button>
          </div>
        </div>
        <div class="card mb-3">
          <div class="grid grid--2" style="gap:12px;">
            <div>
              <label class="label">Orijinal / Güncel Dosya</label>
              <input class="input mono" id="diff-file1" placeholder="/usr/home/main/srv1/chan/ch1_core1/CONFIG veya game/src/char.cpp">
            </div>
            <div>
              <label class="label">Karşılaştırılacak Dosya (Boşsa .m2panel.bak kullanılır)</label>
              <input class="input mono" id="diff-file2" placeholder="Boş bırakırsanız otomatik .m2panel.bak yedeğiyle karşılaştırır">
            </div>
          </div>
        </div>
        <div class="card card--flush" id="diff-result-card" hidden>
          <div class="card__head" style="padding:10px 16px; border-bottom:1px solid var(--border);">
            <div id="diff-stats-box"></div>
          </div>
          <div id="diff-output-container" class="diff-viewer"></div>
        </div>
      </section>

      <!-- ============ PROTO ============ -->
      <section class="view" data-view="proto" aria-labelledby="h-proto">
        <div class="page-head">
          <div>
            <h1 id="h-proto">Proto Denetimi</h1>
            <p><code>item_proto</code> / <code>mob_proto</code> yapı hatalarını bulur (sütun kayması, tekrar eden vnum, isim dosyası uyumsuzluğu) ve listeden satır satır düzeltir (önce/sonra önizlemesiyle) ya da aramadan tek alanı değiştirir. Kayıttan önce <code>.m2panel.bak</code> alınır; değişiklik db yeniden başlatılınca devreye girer.</p>
          </div>
          <div class="page-head__actions">
            <select class="input input--sm" id="proto-kind" aria-label="Proto türü"><option value="item">item_proto</option><option value="mob">mob_proto</option></select>
            <button class="btn btn--primary btn--sm" id="btn-proto-check"><i data-i="shield"></i><span>Denetle</span></button>
          </div>
        </div>
        <div class="card mb-3" id="proto-check-box"><p class="muted sm">Dosyayı taramak için “Denetle”ye basın.</p></div>
        <div class="card">
          <form id="proto-find-form" style="display:flex; gap:8px; margin-bottom:12px;">
            <input class="input" id="proto-q" placeholder="vnum (ör. 27001) veya isim (ör. iksir)" autocomplete="off" spellcheck="false" aria-label="Proto ara">
            <button class="btn btn--secondary btn--sm" type="submit"><i data-i="search"></i><span>Ara</span></button>
          </form>
          <div id="proto-results"></div>
        </div>
      </section>

      <!-- ============ PROTECTION (K1) ============ -->
      <section class="view" data-view="protection" aria-labelledby="h-protection">
        <div class="page-head">
          <div>
            <h1 id="h-protection">Koruma ve Güvenlik İzleme</h1>
            <p>Korunan yollar, salt-okunur güvenlik denetimleri ve risk yönetimi altyapısı (K1).</p>
          </div>
          <div class="page-head__actions">
            <button class="btn btn--secondary" id="prot-refresh-btn"><i data-i="refresh-cw"></i>Yenile</button>
            <button class="btn btn--secondary" id="prot-audit-perms-btn" title="777 ve dosya izinlerini salt-okunur tara (Oyun davranışı korunur)"><i data-i="shield"></i>İzin Denetimi</button>
            <button class="btn btn--secondary" id="prot-audit-ports-btn" title="Dinlenen portları ve Metin2 servislerini listele"><i data-i="wifi"></i>Port Denetimi</button>
            <button class="btn btn--secondary" id="prot-audit-secrets-btn" title="Web kök dizininde .env, app.key ve sızıntı denetimi"><i data-i="lock"></i>Gizli Bilgi Denetimi</button>
            <button class="btn btn--secondary" id="prot-scan-traces-btn" title="Cron, SSH anahtarları, şüpheli süreçler ve web kabuğu taraması"><i data-i="search"></i>Şüpheli İz Taraması</button>
            <button class="btn btn--primary" id="prot-add-path-btn" data-perm="protection.manage"><i data-i="plus"></i>Korunan Yol Ekle</button>
          </div>
        </div>

        <!-- Protection Summary Metrics -->
        <div class="stats mb-3">
          <div class="stat">
            <div class="stat__head"><div class="stat__icon"><i data-i="shield"></i></div><span>Toplam Bulgu</span></div>
            <div class="stat__value" id="prot-stat-total">0</div>
            <div class="stat__sub">Tespit edilen güvenlik kayıtları</div>
          </div>
          <div class="stat stat--warning">
            <div class="stat__head"><div class="stat__icon"><i data-i="alert-triangle"></i></div><span>Açık Bulgular</span></div>
            <div class="stat__value text-warn" id="prot-stat-open">0</div>
            <div class="stat__sub">İnceleme bekleyen kontroller</div>
          </div>
          <div class="stat">
            <div class="stat__head"><div class="stat__icon tone-info"><i data-i="check-circle"></i></div><span>Kabul Edilen Riskler</span></div>
            <div class="stat__value text-info" id="prot-stat-accepted">0</div>
            <div class="stat__sub">Gerekçeli onaylanmış durumlar</div>
          </div>
          <div class="stat">
            <div class="stat__head"><div class="stat__icon"><i data-i="folder"></i></div><span>Korunan Yollar</span></div>
            <div class="stat__value" id="prot-stat-paths">0</div>
            <div class="stat__sub">İzlenen ve sınırlanan yollar</div>
          </div>
        </div>

        <!-- Protection Score Banner (K7) -->
        <div class="card mb-4" id="prot-score-card" style="background:var(--bg-subtle);border-left:4px solid var(--primary);">
          <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
            <div>
              <div style="display:flex;align-items:center;gap:8px;">
                <span class="badge badge--success" id="prot-score-grade" style="font-size:1rem;padding:4px 10px;">A (100/100)</span>
                <strong>Açıklanabilir Sunucu Koruma Skoru</strong>
              </div>
              <p class="muted text-xs mt-1" id="prot-score-explanation">Koruma skoru yükleniyor…</p>
            </div>
            <div style="display:flex;gap:8px;">
              <button class="btn btn--sm btn--secondary" id="prot-export-json-btn"><i data-i="download"></i>JSON Raporu</button>
              <button class="btn btn--sm btn--secondary" id="prot-export-csv-btn"><i data-i="file-text"></i>CSV Raporu</button>
            </div>
          </div>
        </div>

        <div class="seg seg--page" id="prot-tabs" role="tablist">
          <button class="is-active" data-ptab="findings"><i data-i="alert-triangle"></i>Güvenlik Bulguları</button>
          <button data-ptab="paths"><i data-i="folder-lock"></i>Korunan Yollar Kaydı</button>
          <button data-ptab="baselines"><i data-i="shield-check"></i>Bütünlük Baseline (K2)</button>
          <button data-ptab="exceptions"><i data-i="file-minus"></i>Dinamik İstisnalar (K2)</button>
        </div>

        <!-- 1. Bulgular Tab -->
        <div id="prot-panel-findings">
          <div class="card p-3 mb-3">
            <div class="filters-row d-flex gap-3 flex-wrap align-items-end">
              <div class="flex-1" style="min-width:180px;">
                <label class="label sm">Kategori</label>
                <select class="input select input--sm" id="prot-filter-cat">
                  <option value="">Tüm Kategoriler</option>
                  <option value="permissions">İzinler (Permissions)</option>
                  <option value="integrity">Bütünlük (Integrity)</option>
                  <option value="config">Yapılandırma (Config)</option>
                  <option value="secrets">Gizli Bilgiler (Secrets)</option>
                  <option value="network">Ağ &amp; Portlar (Network)</option>
                </select>
              </div>
              <div class="flex-1" style="min-width:160px;">
                <label class="label sm">Önem Seviyesi</label>
                <select class="input select input--sm" id="prot-filter-sev">
                  <option value="">Tüm Seviyeler</option>
                  <option value="critical">Kritik</option>
                  <option value="high">Yüksek</option>
                  <option value="medium">Orta</option>
                  <option value="low">Düşük</option>
                  <option value="info">Bilgi</option>
                </select>
              </div>
              <div class="flex-1" style="min-width:160px;">
                <label class="label sm">Durum</label>
                <select class="input select input--sm" id="prot-filter-status">
                  <option value="">Tüm Durumlar</option>
                  <option value="open" selected>Açık (İncelenmemiş)</option>
                  <option value="accepted">Kabul Edilen Risk</option>
                  <option value="resolved">Çözülmüş</option>
                </select>
              </div>
              <div style="padding-bottom:6px;">
                <label class="check sm">
                  <input type="checkbox" id="prot-filter-gamedefault">
                  <span>Sadece Oyun Varsayılanları</span>
                </label>
              </div>
            </div>
          </div>

          <div class="card card--flush">
            <div class="table-wrap">
              <table class="table" id="prot-findings-table">
                <thead>
                  <tr>
                    <th style="width:100px;">Önem</th>
                    <th style="width:120px;">Kategori</th>
                    <th>Başlık &amp; Kontrol</th>
                    <th>Hedef Yol</th>
                    <th style="width:140px;">Oyun Varsayılanı</th>
                    <th style="width:120px;">Durum</th>
                    <th style="width:150px;">Son Görülme</th>
                    <th style="width:120px;text-align:right;">İşlem</th>
                  </tr>
                </thead>
                <tbody id="prot-findings-tbody">
                  <tr><td colspan="8" class="text-center muted" style="padding:24px;">Bulgular yükleniyor…</td></tr>
                </tbody>
              </table>
            </div>
          </div>
        </div>

        <!-- 2. Korunan Yollar Tab -->
        <div id="prot-panel-paths" hidden>
          <div class="card card--flush">
            <div class="table-wrap">
              <table class="table" id="prot-paths-table">
                <thead>
                  <tr>
                    <th>Yol (Path)</th>
                    <th style="width:100px;">Tür</th>
                    <th style="width:120px;">Özyinelemeli</th>
                    <th>Açıklama</th>
                    <th style="width:150px;">Kayıt Tarihi</th>
                    <th style="width:90px;text-align:right;">İşlem</th>
                  </tr>
                </thead>
                <tbody id="prot-paths-tbody">
                  <tr><td colspan="6" class="text-center muted" style="padding:24px;">Korunan yollar yükleniyor…</td></tr>
                </tbody>
              </table>
            </div>
          </div>
        </div>

        <!-- 3. Bütünlük Baseline Tab (K2) -->
        <div id="prot-panel-baselines" hidden>
          <div class="card mb-3" style="display:flex;justify-content:space-between;align-items:center;">
            <div>
              <strong>Onaylı Bütünlük Başlangıç Değerleri (Baselines)</strong>
              <p class="muted text-xs">İlk baseline kayıtları otomatik güvenli sayılmaz; yetkili onayı gerektirir. Doğrulama taraması salt-okunurdur ve dosyalara dokunmaz.</p>
            </div>
            <button class="btn btn--sm btn--primary" id="prot-add-baseline-btn" data-perm="protection.manage"><i data-i="plus"></i>Baseline Ekle</button>
          </div>
          <div class="card card--flush">
            <div class="table-wrap">
              <table class="table" id="prot-baselines-table">
                <thead>
                  <tr>
                    <th>Dosya Yolu</th>
                    <th>SHA-256 Hash</th>
                    <th style="width:90px;">Boyut</th>
                    <th style="width:120px;">Durum</th>
                    <th style="width:140px;">Oluşturan</th>
                    <th style="width:140px;">Onaylayan</th>
                    <th style="width:130px;text-align:right;">İşlem</th>
                  </tr>
                </thead>
                <tbody id="prot-baselines-tbody">
                  <tr><td colspan="7" class="text-center muted" style="padding:24px;">Baseline verileri yükleniyor…</td></tr>
                </tbody>
              </table>
            </div>
          </div>
        </div>

        <!-- 4. Dinamik İstisnalar Tab (K2) -->
        <div id="prot-panel-exceptions" hidden>
          <div class="card mb-3" style="display:flex;justify-content:space-between;align-items:center;">
            <div>
              <strong>Dinamik ve Değişken Dosya İstisnaları</strong>
              <p class="muted text-xs">Loglar, PID dosyaları, quest durumları ve soketler gibi oyun esnasında doğal olarak değişen dosyalar için kural tanımları.</p>
            </div>
            <button class="btn btn--sm btn--primary" id="prot-add-exception-btn" data-perm="protection.manage"><i data-i="plus"></i>İstisna Ekle</button>
          </div>
          <div class="card card--flush">
            <div class="table-wrap">
              <table class="table" id="prot-exceptions-table">
                <thead>
                  <tr>
                    <th>Yol / Kalıp</th>
                    <th style="width:140px;">Dinamik Oyun Dosyası</th>
                    <th>Gerekçe</th>
                    <th style="width:140px;">Tanımlayan</th>
                    <th style="width:90px;text-align:right;">İşlem</th>
                  </tr>
                </thead>
                <tbody id="prot-exceptions-tbody">
                  <tr><td colspan="5" class="text-center muted" style="padding:24px;">İstisnalar yükleniyor…</td></tr>
                </tbody>
              </table>
            </div>
          </div>
        </div>

        <!-- Modal: Risk Kabul Et -->
        <dialog class="modal" id="prot-modal-accept" style="max-width:550px;">
          <form class="modal__card" id="prot-form-accept">
            <div class="modal__head">
              <h3>Güvenlik Riskini Kabul Et</h3>
              <button type="button" class="icon-btn" data-modal-close aria-label="Kapat"><i data-i="x"></i></button>
            </div>
            <div class="modal__body">
              <p class="muted text-sm mb-3">Bu bulguyu sistem veya oyun işleyişi gereği kabul edilmiş risk olarak işaretleyin. Bu işlem denetim kaydına yazılacaktır.</p>
              <div class="mb-3">
                <label class="label">Bulgu ID / Hedef Yol</label>
                <input class="input mono" id="prot-accept-target" readonly>
                <input type="hidden" id="prot-accept-id">
              </div>
              <div class="mb-3">
                <label class="check">
                  <input type="checkbox" id="prot-accept-is-gamedefault">
                  <span>Bu durum Metin2 sunucu mimarisi için zorunlu oyun varsayılanıdır (örn: chmod 777)</span>
                </label>
              </div>
              <div class="mb-3">
                <label class="label">Kabul Gerekçesi (Zorunlu, en az 5 karakter)</label>
                <textarea class="input" id="prot-accept-reason" rows="3" required placeholder="Neden bu riskin kabul edildiğini, iş veya teknik zorunluluğu detaylandırın..."></textarea>
              </div>
            </div>
            <div class="modal__foot" style="justify-content:flex-end;display:flex;gap:8px;">
              <button type="button" class="btn btn--secondary" data-modal-close>Vazgeç</button>
              <button type="submit" class="btn btn--primary">Riski Kabul Et ve Kaydet</button>
            </div>
          </form>
        </dialog>

        <!-- Modal: Korunan Yol Ekle -->
        <dialog class="modal" id="prot-modal-add-path" style="max-width:550px;">
          <form class="modal__card" id="prot-form-add-path">
            <div class="modal__head">
              <h3>Yeni Korunan Yol Kaydı</h3>
              <button type="button" class="icon-btn" data-modal-close aria-label="Kapat"><i data-i="x"></i></button>
            </div>
            <div class="modal__body">
              <div class="mb-3">
                <label class="label">Yol (Tam Dosya veya Dizin Yolu)</label>
                <input class="input mono" id="prot-new-path" required placeholder="/usr/game/share/bin/game">
              </div>
              <div class="mb-3">
                <label class="label">Yol Türü</label>
                <select class="input select" id="prot-new-type">
                  <option value="file">Dosya (File)</option>
                  <option value="directory">Dizin (Directory)</option>
                </select>
              </div>
              <div class="mb-3">
                <label class="check">
                  <input type="checkbox" id="prot-new-recursive">
                  <span>Alt dizinleri de kapsasın (Recursive boundary)</span>
                </label>
              </div>
              <div class="mb-3">
                <label class="label">Açıklama</label>
                <input class="input" id="prot-new-desc" placeholder="Bu yolun koruma amacı ve bağlamı">
              </div>
            </div>
            <div class="modal__foot" style="justify-content:flex-end;display:flex;gap:8px;">
              <button type="button" class="btn btn--secondary" data-modal-close>Vazgeç</button>
              <button type="submit" class="btn btn--primary">Kaydet</button>
            </div>
          </form>
        </dialog>

        <!-- Modal: Bulgu Detayı & Maskelenmiş Kanıt -->
        <dialog class="modal" id="prot-modal-detail" style="max-width:650px;">
          <div class="modal__card">
            <div class="modal__head">
              <h3 id="prot-detail-title">Bulgu Detayı</h3>
              <button type="button" class="icon-btn" data-modal-close aria-label="Kapat"><i data-i="x"></i></button>
            </div>
            <div class="modal__body">
              <div id="prot-detail-content"></div>
            </div>
            <div class="modal__foot" style="justify-content:flex-end;display:flex;gap:8px;">
              <button type="button" class="btn btn--secondary" data-modal-close>Kapat</button>
            </div>
          </div>
        </dialog>

        <!-- Modal: Baseline Ekle (K2) -->
        <dialog class="modal" id="prot-modal-add-baseline" style="max-width:550px;">
          <form class="modal__card" id="prot-form-add-baseline">
            <div class="modal__head">
              <h3>Bütünlük Baseline Oluştur</h3>
              <button type="button" class="icon-btn" data-modal-close aria-label="Kapat"><i data-i="x"></i></button>
            </div>
            <div class="modal__body">
              <p class="muted text-xs mb-3">Oluşturulan baseline 'Onay Bekliyor' (pending_approval) olarak kaydedilir. Güvenlik gereği yetkili kullanıcı tarafından açıkça onaylanmalıdır.</p>
              <div class="mb-3">
                <label class="label">Dosya Yolu</label>
                <input class="input mono" id="prot-base-path" required placeholder="/usr/game/share/bin/game">
              </div>
              <div class="mb-3">
                <label class="label">SHA-256 Hash</label>
                <input class="input mono" id="prot-base-sha256" required minlength="64" maxlength="64" placeholder="64 karakterlik sha256 hash değeri">
              </div>
              <div class="mb-3">
                <label class="label">Dosya Boyutu (Bayt)</label>
                <input class="input" type="number" id="prot-base-size" required min="0" placeholder="Örn: 10485760">
              </div>
              <div class="mb-3">
                <label class="label">Dosya Türü</label>
                <input class="input" id="prot-base-type" value="executable" placeholder="executable, elf, script, binary, config">
              </div>
            </div>
            <div class="modal__foot" style="justify-content:flex-end;display:flex;gap:8px;">
              <button type="button" class="btn btn--secondary" data-modal-close>Vazgeç</button>
              <button type="submit" class="btn btn--primary">Baseline Kaydet</button>
            </div>
          </form>
        </dialog>

        <!-- Modal: İstisna Ekle (K2) -->
        <dialog class="modal" id="prot-modal-add-exception" style="max-width:550px;">
          <form class="modal__card" id="prot-form-add-exception">
            <div class="modal__head">
              <h3>Dinamik Dosya İstisnası Ekle</h3>
              <button type="button" class="icon-btn" data-modal-close aria-label="Kapat"><i data-i="x"></i></button>
            </div>
            <div class="modal__body">
              <div class="mb-3">
                <label class="label">Yol / Kalıp</label>
                <input class="input mono" id="prot-exc-path" required placeholder="/usr/game/cores/core1/syserr">
              </div>
              <div class="mb-3">
                <label class="check">
                  <input type="checkbox" id="prot-exc-isdynamic" checked>
                  <span>Dinamik oyun dosyası (log, pid, socket vb.)</span>
                </label>
              </div>
              <div class="mb-3">
                <label class="label">İstisna Gerekçesi</label>
                <textarea class="input" id="prot-exc-reason" required rows="2" placeholder="Neden bu dosyanın değişken olduğu ve alarm üretmemesi gerektiği..."></textarea>
              </div>
            </div>
            <div class="modal__foot" style="justify-content:flex-end;display:flex;gap:8px;">
              <button type="button" class="btn btn--secondary" data-modal-close>Vazgeç</button>
              <button type="submit" class="btn btn--primary">İstisna Kaydet</button>
            </div>
          </form>
        </dialog>
      </section>

      <!-- ============ TIMELINE ============ -->
      <section class="view" data-view="timeline" aria-labelledby="h-timeline">
        <div class="page-head">
          <div>
            <h1 id="h-timeline">Olay Zaman Çizelgesi</h1>
            <p>Sistem alarmları, kullanıcı işlemleri, arka plan görevleri ve dağıtım geçmişinin birleşik kronolojisi.</p>
          </div>
          <div class="page-head__actions">
            <button class="btn btn--secondary" id="timeline-export-btn"><i data-i="download"></i><span>CSV Dışa Aktar</span></button>
            <button class="btn btn--primary" id="timeline-add-note-btn"><i data-i="plus"></i><span>Not Ekle</span></button>
            <button class="btn btn--secondary btn--sm" id="timeline-refresh-btn"><i data-i="refresh-cw"></i><span>Yenile</span></button>
          </div>
        </div>

        <!-- Filters Toolbar -->
        <div class="card p-3 mb-3">
          <div class="filters-row d-flex gap-3 flex-wrap align-items-end">
            <div class="flex-1" style="min-width:180px;">
              <label class="label sm">Kaynak</label>
              <select class="input select input--sm" id="timeline-filter-source">
                <option value="all">Tüm Kaynaklar</option>
                <option value="events">Sistem Olayları</option>
                <option value="audit">Denetim İzi (Audit)</option>
                <option value="task">Arka Plan Görevleri</option>
                <option value="update">Güncellemeler</option>
                <option value="note">Operatör Notları</option>
              </select>
            </div>
            <div class="flex-1" style="min-width:180px;">
              <label class="label sm">Önem Derecesi</label>
              <select class="input select input--sm" id="timeline-filter-severity">
                <option value="all">Tümü (Bilgi, Uyarı, Kritik)</option>
                <option value="info">Bilgi (Info)</option>
                <option value="warning">Uyarı (Warning)</option>
                <option value="critical">Kritik (Critical)</option>
              </select>
            </div>
            <div class="flex-1" style="min-width:200px;">
              <label class="label sm">Arama</label>
              <input type="text" class="input input--sm" id="timeline-filter-search" placeholder="Başlık, mesaj, kullanıcı…">
            </div>
            <div class="d-flex gap-1" style="padding-bottom:1px;">
              <button class="btn btn--secondary btn--sm" id="timeline-apply-filter">Filtrele</button>
              <button class="btn btn--secondary-soft btn--sm" id="timeline-reset-filter">Temizle</button>
            </div>
          </div>
        </div>

        <!-- Timeline Content -->
        <div id="timeline-container">
          <div class="ta-c muted p-4">Zaman çizelgesi yükleniyor…</div>
        </div>

        <!-- Pagination -->
        <div class="d-flex justify-content-between align-items-center mt-3" id="timeline-pagination" hidden>
          <div class="sm muted" id="timeline-page-info">Sayfa 1 / 1 (Toplam 0 kayıt)</div>
          <div class="d-flex gap-1">
            <button class="btn btn--secondary btn--sm" id="timeline-prev-page">Önceki</button>
            <button class="btn btn--secondary btn--sm" id="timeline-next-page">Sonraki</button>
          </div>
        </div>
      </section>

      <!-- ============ SERVERINFO (Faz 8) ============ -->
      <section class="view" data-view="serverinfo" aria-labelledby="h-serverinfo">
        <div class="page-head">
          <div>
            <h1 id="h-serverinfo">Sunucu Kimlik Kartı</h1>
            <p>Donanım, işletim sistemi, çekirdek, paketler, binary bütünlüğü ve port durumunun salt-okunur kimlik kartı.</p>
          </div>
          <div class="page-head__actions">
            <button class="btn btn--secondary" id="serverinfo-diff-btn"><i data-i="git-commit"></i><span>Farkı İncele (Diff)</span></button>
            <button class="btn btn--secondary" id="serverinfo-export-md-btn"><i data-i="download"></i><span>Markdown İndir</span></button>
            <button class="btn btn--secondary" id="serverinfo-export-json-btn"><i data-i="download"></i><span>JSON İndir</span></button>
            <button class="btn btn--primary" id="serverinfo-snapshot-btn"><i data-i="camera"></i><span>Şimdi Oluştur</span></button>
          </div>
        </div>

        <!-- Servercard Content -->
        <div id="serverinfo-container">
          <div class="card p-3 mb-3">
            <div class="d-flex justify-content-between align-items-center">
              <div>
                <strong>Son Anlık Görüntü: </strong><span id="serverinfo-last-time">Yükleniyor…</span>
                <span class="muted ms-3">Özet İmzası: <code id="serverinfo-hash">-</code></span>
              </div>
              <div class="d-flex align-items-center gap-2">
                <label class="sm muted"><input type="checkbox" id="serverinfo-mask-toggle" checked> IP'leri Maskele</label>
                <button class="btn btn--secondary-soft btn--sm" id="serverinfo-refresh-btn"><i data-i="refresh-cw"></i></button>
              </div>
            </div>
          </div>

          <div class="grid grid--2 gap-3 mb-3">
            <!-- OS & Hardware -->
            <div class="card p-3">
              <h3 class="mb-2"><i data-i="server"></i> İşletim Sistemi ve Donanım</h3>
              <table class="table table--sm">
                <tbody>
                  <tr><th style="width:35%">İşletim Sistemi</th><td id="serverinfo-os">-</td></tr>
                  <tr><th>Kernel / Userland</th><td id="serverinfo-kernel">-</td></tr>
                  <tr><th>İşlemci (CPU)</th><td id="serverinfo-cpu">-</td></tr>
                  <tr><th>Bellek (RAM)</th><td id="serverinfo-ram">-</td></tr>
                  <tr><th>MySQL Sürümü</th><td id="serverinfo-mysql">-</td></tr>
                  <tr><th>Panel Sürümü</th><td id="serverinfo-panel-ver">-</td></tr>
                </tbody>
              </table>
            </div>

            <!-- Stats & Counts -->
            <div class="card p-3">
              <h3 class="mb-2"><i data-i="hash"></i> Sistem Sayımları & Bütünlük</h3>
              <table class="table table--sm">
                <tbody>
                  <tr><th style="width:40%">Quest Dosyası</th><td id="serverinfo-cnt-quest">0</td></tr>
                  <tr><th>Locale Dosyası</th><td id="serverinfo-cnt-locale">0</td></tr>
                  <tr><th>Kurulu Paket Sayısı</th><td id="serverinfo-cnt-pkgs">0</td></tr>
                  <tr><th>Dinleyen Port Sayısı</th><td id="serverinfo-cnt-ports">0</td></tr>
                  <tr><th>Oyun Çekirdekleri</th><td id="serverinfo-cnt-cores">0</td></tr>
                  <tr><th>Ayar Dosyaları (Hash)</th><td id="serverinfo-cnt-configs">0</td></tr>
                </tbody>
              </table>
            </div>
          </div>

          <!-- Network & Ports -->
          <div class="grid grid--2 gap-3 mb-3">
            <div class="card p-3">
              <h3 class="mb-2"><i data-i="globe"></i> Ağ Arayüzleri</h3>
              <div id="serverinfo-interfaces-list" class="sm">-</div>
            </div>
            <div class="card p-3">
              <h3 class="mb-2"><i data-i="radio"></i> Dinleyen Portlar</h3>
              <div style="max-height: 220px; overflow-y: auto;" id="serverinfo-ports-list" class="sm">-</div>
            </div>
          </div>

          <!-- Binaries & Configs Integrity -->
          <div class="card p-3 mb-3">
            <h3 class="mb-2"><i data-i="shield-check"></i> Oyun Çekirdekleri ve Yapılandırma Bütünlüğü (SHA256)</h3>
            <div style="max-height: 250px; overflow-y: auto;" id="serverinfo-binaries-list" class="sm">-</div>
          </div>

          <!-- Packages & Cron -->
          <div class="grid grid--2 gap-3 mb-3">
            <div class="card p-3">
              <h3 class="mb-2"><i data-i="package"></i> Kurulu Paketler</h3>
              <div style="max-height: 220px; overflow-y: auto;" id="serverinfo-packages-list" class="sm">-</div>
            </div>
            <div class="card p-3">
              <h3 class="mb-2"><i data-i="clock"></i> Crontab Girdileri</h3>
              <div style="max-height: 220px; overflow-y: auto;" id="serverinfo-cron-list" class="sm">-</div>
            </div>
          </div>
        </div>

        <!-- Diff Modal -->
        <dialog class="modal modal--lg" id="serverinfo-diff-modal">
          <div class="modal__card">
            <div class="modal__head">
              <h2>Anlık Görüntüler Arası Fark (Diff)</h2>
              <button class="btn btn--icon" id="serverinfo-diff-close" aria-label="Kapat"><i data-i="x"></i></button>
            </div>
            <div class="modal__body" id="serverinfo-diff-content">
              Yükleniyor…
            </div>
          </div>
        </dialog>
      </section>

      <!-- ============ AUTOPACK (OTO-PATCH DAĞITIM MERKEZİ) ============ -->
      <section class="view" data-view="autopack" aria-labelledby="h-autopack">
        <div class="page-head">
          <div>
            <h1 id="h-autopack">OtoPack Dağıtım Merkezi</h1>
            <p>Metin2 TorrentPatch / Riot Client stili otomatik yama oluşturma, LZO1X sıkıştırma ve anlık sürüm dağıtımı.</p>
          </div>
          <div class="page-head__actions">
            <button type="button" class="btn btn--secondary" id="autopack-btn-sync"><i data-i="folder-sync"></i><span>Client'tan Senkronize Et</span></button>
            <label class="btn btn--secondary" style="cursor:pointer;margin:0;" id="autopack-btn-upload-zip-lbl" title="ZIP arşivi veya doğrudan Pack/Client dosyalarını (root, locale, metin2.bin vb.) parçalı olarak Staging'e yükleyin"><i data-i="archive"></i><span>Zip / Dosya Yükle</span><input type="file" id="autopack-file-zip" multiple style="display:none;"></label>
            <button type="button" class="btn btn--secondary" id="autopack-btn-scan"><i data-i="refresh-cw"></i><span>Staging'i Tara</span></button>
            <button type="button" class="btn btn--secondary" id="autopack-btn-preview"><i data-i="play-circle"></i><span>Patcher'ı Önizle</span></button>
            <button type="button" class="btn btn--primary" id="autopack-btn-publish"><i data-i="upload-cloud"></i><span>Yeni Sürüm Yayınla</span></button>
            <button type="button" class="btn btn--success" id="autopack-btn-activate" hidden title="Hazırlanan sürümü oyunculara açar"><i data-i="check-circle"></i><span>Canlıya Al</span></button>
          </div>
        </div>

        <!-- Metrics Cards -->
        <div class="grid grid--4" style="margin-bottom:16px;">
          <div class="card" style="padding:16px;">
            <div style="font-size:12px;color:var(--muted);margin-bottom:6px;">Aktif Yama Sürümü</div>
            <div style="display:flex;align-items:baseline;gap:8px;">
              <strong style="font-size:24px;font-family:var(--mono);color:var(--accent);" id="autopack-metric-version">v0.0.0.1</strong>
              <span class="badge badge--success" id="autopack-metric-badge">Canlıda</span>
              <span class="badge badge--warning" id="autopack-metric-pending" hidden>Onay bekliyor</span>
            </div>
            <div class="muted sm" style="margin-top:4px;" id="autopack-metric-date">Yayınlanma: Bekleniyor</div>
          </div>

          <div class="card" style="padding:16px;">
            <div style="font-size:12px;color:var(--muted);margin-bottom:6px;">Staging Bekleyen Dosyalar</div>
            <div style="display:flex;align-items:baseline;gap:8px;">
              <strong style="font-size:24px;color:var(--text);" id="autopack-metric-staging">0</strong>
              <span class="badge badge--info" id="autopack-metric-staging-badge">Hazır</span>
            </div>
            <div class="muted sm" style="margin-top:4px;" id="autopack-metric-staging-sub">0 yeni, 0 değişen</div>
          </div>

          <div class="card" style="padding:16px;">
            <div style="font-size:12px;color:var(--muted);margin-bottom:6px;">Yayınlanan Toplam Dosya</div>
            <div style="display:flex;align-items:baseline;gap:8px;">
              <strong style="font-size:24px;color:var(--text);" id="autopack-metric-published">0</strong>
              <span class="badge" id="autopack-metric-size-badge">0 KB</span>
            </div>
            <div class="muted sm" style="margin-top:4px;" id="autopack-metric-published-sub">LZO1X Sıkıştırılmış</div>
          </div>

          <div class="card" style="padding:16px;">
            <div style="font-size:12px;color:var(--muted);margin-bottom:6px;">Dağıtım URL & Config</div>
            <div style="display:flex;align-items:center;gap:6px;margin-top:2px;">
              <code class="mono" style="font-size:12px;background:var(--surface-2);padding:2px 6px;border-radius:4px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:180px;" id="autopack-metric-url">/</code>
              <a href="/metin2torrent.config.xml" id="autopack-metric-config-link" target="_blank" class="btn btn--icon btn--sm" title="metin2torrent.config.xml aç"><i data-i="external-link"></i></a>
            </div>
            <div class="muted sm" style="margin-top:4px;">metin2torrent.config.xml aktif</div>
          </div>
        </div>

        <!-- Sub Tabs Navigation -->
        <div class="tabs-modern tabs-scroll">
          <button type="button" class="btn btn--ghost btn--sm is-active" data-autopack-tab="staging"><i data-i="files"></i>Staging Dosyaları & Değişiklikler (Diff)</button>
          <button type="button" class="btn btn--ghost btn--sm" data-autopack-tab="history"><i data-i="history"></i>Sürüm Geçmişi & Rollback</button>
          <button type="button" class="btn btn--ghost btn--sm" data-autopack-tab="news"><i data-i="layout"></i>Patcher Duyuru & Haberler (index.html)</button>
          <button type="button" class="btn btn--ghost btn--sm" data-autopack-tab="live"><i data-i="activity"></i>Test & Canlı İzleme</button>
          <button type="button" class="btn btn--ghost btn--sm" data-autopack-tab="settings"><i data-i="settings"></i>Patcher Yapılandırması</button>
        </div>

        <!-- Tab 1: Staging & Diff -->
        <div id="autopack-view-staging" class="autopack-tab-pane">
          <div class="card" style="margin-bottom:16px;">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;margin-bottom:12px;">
              <div style="display:flex;align-items:center;gap:8px;">
                <span class="badge badge--primary" id="autopack-filter-summary">Tüm Dosyalar (0)</span>
                <div class="btn-group">
                  <button type="button" class="btn btn--sm btn--secondary is-active" data-autopack-filter="all">Tümü</button>
                  <button type="button" class="btn btn--sm btn--ghost" data-autopack-filter="changed">Yalnızca Değişen & Yeni</button>
                  <button type="button" class="btn btn--sm btn--ghost" data-autopack-filter="unchanged">Aynı</button>
                  <button type="button" class="btn btn--sm btn--ghost" data-autopack-filter="deleted">Silinen</button>
                </div>
              </div>
              <div style="display:flex;align-items:center;gap:8px;">
                <input type="search" class="input input--sm ap-search" id="autopack-search" placeholder="Dosya adı veya yol ara (root.epk, locale...)...">
              </div>
            </div>

            <div class="table-wrap" style="max-height:520px;overflow-y:auto;">
              <table class="table table--compact">
                <thead>
                  <tr>
                    <th style="width:100px;">Durum</th>
                    <th>Dosya Yolu</th>
                    <th style="width:110px;">Ham Boyut</th>
                    <th style="width:110px;">CRC32 (Hex)</th>
                    <th style="width:140px;">Son Düzenleme</th>
                    <th style="width:90px;text-align:right;">İşlem</th>
                  </tr>
                </thead>
                <tbody id="autopack-staging-tbody">
                  <tr>
                    <td colspan="6" class="muted text-center" style="padding:24px;">Staging taranıyor veya dosya bulunmuyor. Client'tan dosyaları çekmek için "Client'tan Senkronize Et" butonuna basabilirsiniz.</td>
                  </tr>
                </tbody>
              </table>
            </div>

            <div class="card__foot" style="margin-top:12px;padding-top:12px;border-top:1px solid var(--border);display:flex;justify-content:space-between;align-items:center;font-size:12px;color:var(--muted);">
              <div>
                <i data-i="info"></i> Staging klasörü: <code class="mono">storage/patch/staging/</code> • Otomatik LZO1X sıkıştırma ve IEEE 802.3 CRC32 hesaplanır.
              </div>
              <div id="autopack-staging-total-info">0 dosya seçili</div>
            </div>
          </div>
        </div>

        <!-- Tab 2: Sürüm Geçmişi & Rollback -->
        <div id="autopack-view-history" class="autopack-tab-pane" hidden>
          <div class="card" style="margin-bottom:16px;">
            <div class="card-head-modern" style="padding-bottom:12px;margin-bottom:14px;">
              <div class="card-head-modern__left">
                <div class="card-head-modern__icon"><i data-i="history"></i></div>
                <div>
                  <h3 class="card-head-modern__title">Yayınlanan Yama Sürümleri</h3>
                  <p class="card-head-modern__desc">Daha önce yayınlanmış tüm güncellemeler ve anında geri alma (Rollback).</p>
                </div>
              </div>
            </div>

            <div class="table-wrap">
              <table class="table">
                <thead>
                  <tr>
                    <th style="width:120px;">Sürüm</th>
                    <th style="width:180px;">Yayınlanma Tarihi</th>
                    <th style="width:110px;">Dosya Sayısı</th>
                    <th style="width:120px;">Toplam Boyut</th>
                    <th>Yama Notu</th>
                    <th style="width:130px;text-align:right;">İşlem</th>
                  </tr>
                </thead>
                <tbody id="autopack-history-tbody">
                  <tr>
                    <td colspan="6" class="muted text-center" style="padding:24px;">Henüz yayınlanmış bir sürüm bulunmuyor.</td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>
        </div>

        <!-- Tab 3: Patcher Duyuru & Haberler -->
        <div id="autopack-view-news" class="autopack-tab-pane" hidden>
          <div class="grid grid--2" style="align-items:start;gap:16px;">
            <!-- Left: Edit Form -->
            <div class="card" style="padding:16px;">
              <div class="card-head-modern" style="padding-bottom:12px;margin-bottom:14px;">
                <div class="card-head-modern__left">
                  <div class="card-head-modern__icon"><i data-i="layout"></i></div>
                  <div>
                    <h3 class="card-head-modern__title">Patcher İçi Duyuru & Tema Editörü</h3>
                    <p class="card-head-modern__desc">Launcher açıldığında görünen haber ve banner alanını anlık canlı yönetin.</p>
                  </div>
                </div>
              </div>

              <form id="autopack-news-form">
                <!-- Skin Selection -->
                <div class="field" style="margin-bottom:12px;">
                  <label class="label" for="ap-news-skin-select">Patcher Tasarım Şablonu (1202 × 702 px Uyumlu)</label>
                  <div class="select-wrap">
                    <select class="input" id="ap-news-skin-select">
                      <option value="official" selected>Resmi Metin2 Klasik (1202 × 702 px)</option>
                      <option value="modern">Modern Cyber-Flame NextGen (1202 × 702 px)</option>
                      <option value="minimal">Karanlık Altın Minimal (1000 × 600 px)</option>
                      <option value="custom">Özel HTML Tasarım (Yükle / Yapıştır)</option>
                    </select>
                  </div>
                  <span class="hint">Tüm şablonlar Metin2 TorrentPatch pencere boyut standardına (1202×702) tam uyumludur.</span>
                </div>

                <!-- Custom HTML upload & editor (Only visible when skin === 'custom') -->
                <div id="ap-news-custom-box" hidden style="margin-bottom:14px;background:var(--surface-2);border:1px dashed var(--border);border-radius:8px;padding:12px;">
                  <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
                    <label class="label" style="margin:0;" for="ap-news-custom-html">Özel Tasarım HTML & CSS Kodu</label>
                    <label class="btn btn--secondary btn--xs" style="cursor:pointer;margin:0;">
                      <i data-i="upload-cloud"></i> HTML Yükle
                      <input type="file" id="ap-news-upload-file" accept=".html,.htm" style="display:none;">
                    </label>
                  </div>
                  <textarea class="input mono" id="ap-news-custom-html" rows="7" placeholder="<!DOCTYPE html>&#10;<html>... kendi tasarımınızı buraya yapıştırın veya dosya yükleyin ...</html>" style="font-size:12px;"></textarea>
                  <span class="hint">Yüklediğiniz veya yazdığınız kod sağ taraftaki önizlemede anında canlı görüntülenir.</span>
                </div>

                <!-- Editor Sub-Tabs -->
                <div class="tabs tabs-scroll tabs-scroll--tight">
                  <button type="button" class="tab-btn is-active" data-ap-subtab="images" style="padding:6px 12px;font-size:12px;border:none;background:none;cursor:pointer;font-weight:600;border-bottom:2px solid var(--accent);color:var(--text);"><i data-i="image"></i> Logo & Görseller</button>
                  <button type="button" class="tab-btn" data-ap-subtab="links" style="padding:6px 12px;font-size:12px;border:none;background:none;cursor:pointer;font-weight:600;color:var(--muted);"><i data-i="link"></i> Üst Menü Linkleri</button>
                  <button type="button" class="tab-btn" data-ap-subtab="texts" style="padding:6px 12px;font-size:12px;border:none;background:none;cursor:pointer;font-weight:600;color:var(--muted);"><i data-i="type-in"></i> Manşet & Yazılar</button>
                </div>

                <!-- Section 1: Logo & Görseller -->
                <div id="ap-tab-images" class="ap-subtab-pane">
                  <div style="display:flex;flex-direction:column;gap:10px;margin-bottom:14px;">
                    
                    <!-- Logo Row -->
                    <div style="background:var(--surface-2);border:1px solid var(--border);border-radius:6px;padding:10px;display:flex;align-items:center;justify-content:space-between;gap:12px;">
                      <div style="display:flex;align-items:center;gap:10px;">
                        <img id="ap-thumb-logo" src="/images/logo.png" style="height:32px;max-width:130px;object-fit:contain;background:#09090b;padding:2px;border-radius:4px;border:1px solid var(--border);" alt="Logo">
                        <div>
                          <strong style="font-size:12px;display:block;">Launcher Logosu (logo.png)</strong>
                          <span class="muted sm">Önerilen: 400 × 96 px şeffaf PNG</span>
                        </div>
                      </div>
                      <label class="btn btn--secondary btn--sm" style="cursor:pointer;margin:0;">
                        <i data-i="upload-cloud"></i> Değiştir
                        <input type="file" id="ap-upload-logo" data-ap-upload="logo" accept="image/*" style="display:none;">
                      </label>
                    </div>

                    <!-- Sol Resim (sag.jpg) Row -->
                    <div style="background:var(--surface-2);border:1px solid var(--border);border-radius:6px;padding:10px;display:flex;align-items:center;justify-content:space-between;gap:12px;">
                      <div style="display:flex;align-items:center;gap:10px;">
                        <img id="ap-thumb-sag" src="/images/sag.jpg" style="height:38px;width:84px;object-fit:cover;border-radius:4px;border:1px solid var(--border);" alt="Sol Manşet">
                        <div>
                          <strong style="font-size:12px;display:block;">Sol Geniş Vitrin (sag.jpg)</strong>
                          <span class="muted sm">Geniş Manşet: 682 × 309 px</span>
                        </div>
                      </div>
                      <label class="btn btn--secondary btn--sm" style="cursor:pointer;margin:0;">
                        <i data-i="upload-cloud"></i> Değiştir
                        <input type="file" id="ap-upload-sag" data-ap-upload="sag" accept="image/*" style="display:none;">
                      </label>
                    </div>

                    <!-- Sağ Resim (sol.jpg) Row -->
                    <div style="background:var(--surface-2);border:1px solid var(--border);border-radius:6px;padding:10px;display:flex;align-items:center;justify-content:space-between;gap:12px;">
                      <div style="display:flex;align-items:center;gap:10px;">
                        <img id="ap-thumb-sol" src="/images/sol.jpg" style="height:38px;width:42px;object-fit:cover;border-radius:4px;border:1px solid var(--border);" alt="Sağ Vitrin">
                        <div>
                          <strong style="font-size:12px;display:block;">Sağ Yan Vitrin (sol.jpg)</strong>
                          <span class="muted sm">Alevli Canavar: 341 × 309 px</span>
                        </div>
                      </div>
                      <label class="btn btn--secondary btn--sm" style="cursor:pointer;margin:0;">
                        <i data-i="upload-cloud"></i> Değiştir
                        <input type="file" id="ap-upload-sol" data-ap-upload="sol" accept="image/*" style="display:none;">
                      </label>
                    </div>

                    <!-- Arka Plan (arka.jpg) Row -->
                    <div style="background:var(--surface-2);border:1px solid var(--border);border-radius:6px;padding:10px;display:flex;align-items:center;justify-content:space-between;gap:12px;">
                      <div style="display:flex;align-items:center;gap:10px;">
                        <img id="ap-thumb-arka" src="/images/arka.jpg" style="height:38px;width:84px;object-fit:cover;border-radius:4px;border:1px solid var(--border);" alt="Arka Plan">
                        <div>
                          <strong style="font-size:12px;display:block;">Launcher Arka Planı (arka.jpg)</strong>
                          <span class="muted sm">Savaşçı/Sura Fonu: 1188 × 548 px</span>
                        </div>
                      </div>
                      <label class="btn btn--secondary btn--sm" style="cursor:pointer;margin:0;">
                        <i data-i="upload-cloud"></i> Değiştir
                        <input type="file" id="ap-upload-arka" data-ap-upload="arka" accept="image/*" style="display:none;">
                      </label>
                    </div>

                  </div>
                </div>

                <!-- Section 2: Üst Menü Linkleri -->
                <div id="ap-tab-links" class="ap-subtab-pane" hidden>
                  <div style="font-weight:600;font-size:12px;color:var(--text);margin-bottom:8px;">1. Sıra (Büyük Menü)</div>
                  <div class="ap-grid ap-grid--3">
                    <div class="field">
                      <label class="label sm" for="ap-link-account">HESABIM Linki</label>
                      <input class="input input--sm mono" type="text" id="ap-link-account" placeholder="http://.../user" value="http://www.runikmt2.com/user">
                    </div>
                    <div class="field">
                      <label class="label sm" for="ap-link-events">ETKİNLİKLER Linki</label>
                      <input class="input input--sm mono" type="text" id="ap-link-events" placeholder="http://.../konular" value="http://www.runikmt2.com/konular">
                    </div>
                    <div class="field">
                      <label class="label sm" for="ap-link-register">KAYIT OL Linki</label>
                      <input class="input input--sm mono" type="text" id="ap-link-register" placeholder="http://.../kayit-ol" value="http://www.runikmt2.com/kayit-ol">
                    </div>
                  </div>

                  <div style="font-weight:600;font-size:12px;color:var(--text);margin-bottom:8px;">2. Sıra (Alt Menü & Sosyal)</div>
                  <div class="ap-grid ap-grid--2">
                    <div class="field">
                      <label class="label sm" for="ap-link-website">SİTEMİZ</label>
                      <input class="input input--sm mono" type="text" id="ap-link-website" placeholder="http://.../anasayfa" value="http://www.runikmt2.com/anasayfa">
                    </div>
                    <div class="field">
                      <label class="label sm" for="ap-link-wiki">WİKİ</label>
                      <input class="input input--sm mono" type="text" id="ap-link-wiki" placeholder="http://.../wiki" value="http://www.runikmt2.com/">
                    </div>
                    <div class="field">
                      <label class="label sm" for="ap-link-support">DESTEK</label>
                      <input class="input input--sm mono" type="text" id="ap-link-support" placeholder="http://.../destek" value="http://www.runikmt2.com/destek">
                    </div>
                    <div class="field">
                      <label class="label sm" for="ap-link-blog">BLOG</label>
                      <input class="input input--sm mono" type="text" id="ap-link-blog" placeholder="http://.../blog" value="http://www.runikmt2.com/konular">
                    </div>
                    <div class="field">
                      <label class="label sm" for="ap-link-youtube">YOUTUBE ▶</label>
                      <input class="input input--sm mono" type="text" id="ap-link-youtube" placeholder="https://youtube.com/..." value="http://www.runikmt2.com/test/test/">
                    </div>
                    <div class="field">
                      <label class="label sm" for="ap-link-facebook">FACEBOOK f</label>
                      <input class="input input--sm mono" type="text" id="ap-link-facebook" placeholder="https://facebook.com/..." value="https://www.facebook.com/runikmt2official/">
                    </div>
                  </div>
                </div>

                <!-- Section 3: Manşet & Yazılar -->
                <div id="ap-tab-texts" class="ap-subtab-pane" hidden>
                  <div class="field" style="margin-bottom:10px;">
                    <label class="label sm" for="ap-news-server-status">Sunucu Durumu Rozeti</label>
                    <input class="input input--sm" type="text" id="ap-news-server-status" placeholder="ONLINE (Kararlı)" value="ONLINE (Kararlı)">
                  </div>

                  <div style="background:var(--surface-2);border:1px solid var(--border);border-radius:6px;padding:10px;margin-bottom:10px;">
                    <div style="font-weight:600;font-size:12px;color:var(--accent);margin-bottom:6px;">1. Sol Kutu (Geniş Vitrin)</div>
                    <div class="field" style="margin-bottom:8px;">
                      <label class="label sm" for="ap-news-banner-title">Başlık</label>
                      <input class="input input--sm" type="text" id="ap-news-banner-title" placeholder="Şan ve şöhret için savaş!" value="Şan ve şöhret için savaş!">
                    </div>
                    <div class="field" style="margin-bottom:8px;">
                      <label class="label sm" for="ap-news-banner-desc">Açıklama</label>
                      <textarea class="input" id="ap-news-banner-desc" rows="2" style="font-size:12px;" placeholder="Güney kesimlerinin efsaneleşmiş savaşlarından...">Güney kesimlerinin efsaneleşmiş savaşlarından kendini kurtarabilecek misin? Herkes kendi topraklarının peşinde! Bu rekabette avcı mı olacaksın yoksa avlanan mı? Bu efsanevi rekabette çan sesleri çoktan duyulmaya başladı; şimdi işe koyulma vakti! Hırs git gide zirveye yükselmeye devam ediyor...</textarea>
                    </div>
                  </div>

                  <div style="background:var(--surface-2);border:1px solid var(--border);border-radius:6px;padding:10px;margin-bottom:10px;">
                    <div style="font-weight:600;font-size:12px;color:var(--accent);margin-bottom:6px;">2. Sağ Kutu (Alevli Canavar Vitrini)</div>
                    <div class="field" style="margin-bottom:8px;">
                      <label class="label sm" for="ap-news-second-title">Başlık</label>
                      <input class="input input--sm" type="text" id="ap-news-second-title" placeholder="Runik Metin2'ye hosgeldiniz!" value="Runik Metin2'ye hosgeldiniz!">
                    </div>
                    <div class="field" style="margin-bottom:8px;">
                      <label class="label sm" for="ap-news-second-desc">Açıklama</label>
                      <textarea class="input" id="ap-news-second-desc" rows="2" style="font-size:12px;" placeholder="Efsanevi rekabette çan sesleri...">Efsanevi rekabette çan sesleri duyulmaya başladı!</textarea>
                    </div>
                  </div>
                </div>
                <div class="card__foot" style="padding-top:12px;border-top:1px solid var(--border);display:flex;justify-content:space-between;align-items:center;">
                  <span class="muted sm" style="display:flex;align-items:center;gap:4px;"><span style="width:7px;height:7px;background:var(--success);border-radius:50%;display:inline-block;"></span> Yazarken sağda canlı güncellenir</span>
                  <button type="submit" class="btn btn--primary" id="ap-news-save-btn"><i data-i="save"></i>Duyuruları Kaydet ve Yayınla</button>
                </div>
              </form>
            </div>

            <!-- Right: Live Iframe Preview & Dimensions -->
            <div class="card" style="padding:16px;">
              <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;flex-wrap:wrap;gap:8px;">
                <div style="font-weight:600;font-size:13px;display:flex;align-items:center;gap:6px;">
                  <i data-i="monitor"></i> Patcher Canlı Önizleme
                  <span class="badge badge--success" style="font-size:10px;padding:1px 6px;">CANLI</span>
                </div>
                <div class="ap-toolbar">
                  <div class="btn-group" style="display:inline-flex;">
                    <button type="button" class="btn btn--sm btn--secondary is-active" id="ap-preview-mode-frame" title="Tam 1202×702 Metin2 Patcher Penceresi"><i data-i="layout"></i>Tam Patcher (1202×702)</button>
                    <button type="button" class="btn btn--sm btn--ghost" id="ap-preview-mode-raw" title="Yalnızca İframe İçeriği"><i data-i="files"></i>İframe</button>
                  </div>
                  <button type="button" class="btn btn--icon btn--sm btn--ghost" id="ap-preview-btn-modal" title="1:1 Büyüt (Modalda Aç)"><i data-i="maximize"></i></button>
                  <button type="button" class="btn btn--ghost btn--sm" id="ap-news-refresh-iframe" title="Sunucudan Yeniden Çek"><i data-i="refresh-cw"></i>Yenile</button>
                </div>
              </div>

              <!-- Patcher Outer Frame (Scaled 1202 x 702 container) -->
              <div id="ap-preview-wrapper" style="border:1px solid var(--border);border-radius:8px;overflow:hidden;background:#0d1117;box-shadow:inset 0 0 14px rgba(0,0,0,0.6);position:relative;">
                
                <!-- Metin2 Launcher Simulated Shell (Visible in 'frame' mode) -->
                <div id="ap-simulated-shell" style="background:#0c0a09;border-bottom:1px solid #45341d;padding:8px 12px;display:flex;justify-content:space-between;align-items:center;font-size:11px;color:#c7b69b;">
                  <div style="display:flex;align-items:center;gap:8px;">
                    <span style="display:inline-block;width:10px;height:10px;background:#e52e2e;border-radius:2px;border:1px solid #8e1f1f;"></span>
                    <strong style="color:#f59e0b;letter-spacing:0.5px;">Metin2 TorrentPatch</strong>
                    <span class="muted sm">| 1202 × 702 Standart</span>
                  </div>
                  <div style="display:flex;gap:8px;font-family:monospace;font-size:11px;">
                    <span style="cursor:pointer;" title="Simüle Küçült">_</span>
                    <span style="cursor:pointer;color:#ef4444;" title="Simüle Kapat">✕</span>
                  </div>
                </div>

                <!-- Main Iframe Container -->
                <div id="ap-iframe-holder" style="width:100%;min-height:260px;position:relative;background:#060709;overflow:hidden;">
                  <iframe id="ap-news-preview-frame" style="width:1202px;height:548px;border:none;display:block;transform-origin:0 0;" title="Patcher News Preview"></iframe>
                </div>

                <!-- Metin2 Bottom Progress Bar Simulation -->
                <div id="ap-simulated-bottom" style="background:#0c0a09;border-top:1px solid #45341d;padding:10px 14px;display:flex;justify-content:space-between;align-items:center;font-size:11px;">
                  <div style="display:flex;flex-direction:column;gap:3px;flex:1;max-width:65%;">
                    <div style="display:flex;justify-content:space-between;color:#a8a29e;font-size:10px;">
                      <span>İndirme bitti! Oyun güncel.</span>
                      <span class="mono">100%</span>
                    </div>
                    <div style="height:6px;background:#1c1815;border:1px solid #5a4625;border-radius:2px;overflow:hidden;">
                      <div style="width:100%;height:100%;background:linear-gradient(90deg, #b45309, #22c55e);"></div>
                    </div>
                  </div>
                  <div style="display:flex;align-items:center;gap:10px;">
                    <span style="font-size:16px;cursor:pointer;" title="Ayarlar">⚙</span>
                    <button type="button" class="btn btn--sm" style="background:linear-gradient(180deg,#22c55e,#15803d);color:#fff;font-weight:bold;border:1px solid #4ade80;padding:4px 18px;border-radius:4px;cursor:pointer;">OYUNA BAŞLA</button>
                  </div>
                </div>
              </div>

              <div style="display:flex;justify-content:space-between;align-items:center;margin-top:8px;" class="muted sm">
                <span>Oyuncuların launcher'ında görüntülenen gerçek sayfa: <code class="mono">/index.html</code></span>
                <span class="mono">1202 × 702 px</span>
              </div>
            </div>
          </div>
        </div>

        <!-- Tab 4: Patcher Yapılandırması -->
        <!-- Tab: Test kanalı & canlı izleme -->
        <div id="autopack-view-live" class="autopack-tab-pane" hidden>
          <div class="card" style="margin-bottom:16px;">
            <div class="card__head">
              <div><h2>Onay bekleyen sürümü test et</h2>
                <p class="muted sm">Canlıya almadan önce kendin dene. Oyuncuların gördüğü <code>metin2torrent.config.xml</code> dosyasına dokunulmaz; test launcher'ını aşağıdaki adrese yönlendirirsin.</p></div>
              <div class="card__tools">
                <button type="button" class="btn btn--secondary btn--sm" id="ap-test-refresh"><i data-i="refresh-cw"></i>Durumu yenile</button>
              </div>
            </div>
            <div id="ap-test-body"></div>
          </div>

          <div class="card">
            <div class="card__head">
              <div><h2>Launcher telemetrisi</h2>
                <p class="muted sm">Güncelleme gerçekten iniyor mu? Patcher erişim kaydından okunur; oyuncu tarafında hiçbir değişiklik gerekmez.</p></div>
              <div class="card__tools">
                <select class="input input--sm select" id="ap-telem-hours" aria-label="Zaman aralığı">
                  <option value="1">son 1 saat</option>
                  <option value="24" selected>son 24 saat</option>
                  <option value="168">son 7 gün</option>
                </select>
                <button type="button" class="btn btn--secondary btn--sm" id="ap-telem-refresh"><i data-i="activity"></i>Yenile</button>
              </div>
            </div>
            <div id="ap-telem-body"></div>
          </div>
        </div>

        <div id="autopack-view-settings" class="autopack-tab-pane" hidden>
          <div class="card" style="max-width:860px;margin-bottom:16px;padding:16px;">
            <div class="card-head-modern" style="padding-bottom:12px;margin-bottom:14px;">
              <div class="card-head-modern__left">
                <div class="card-head-modern__icon"><i data-i="settings"></i></div>
                <div>
                  <h3 class="card-head-modern__title">Patcher & Dağıtım Yapılandırması</h3>
                  <p class="card-head-modern__desc">OtoPack sunucu yolları, client dizini ve istemci başlatıcı ayarları.</p>
                </div>
              </div>
            </div>

            <form id="autopack-settings-form">
              <div class="field" style="margin-bottom:14px;">
                <label class="label" for="ap-set-client-path">Yerel Client / Geliştirme Klasörü</label>
                <div class="input-with-icon">
                  <span class="input-icon-left"><i data-i="folder"></i></span>
                  <input class="input mono" type="text" id="ap-set-client-path" name="client_path" placeholder="C:\Users\...\Client" value="C:\Users\Ozan\Desktop\İşler\anka2_v5.0_Stable\Client">
                </div>
                <span class="hint">"Client'tan Senkronize Et" butonuna basıldığında bu klasördeki pack, root, locale vb. dosyalar taranır.</span>
              </div>

              <div class="field" style="margin-bottom:14px;">
                <label class="label" for="ap-set-patch-url">Yama Dağıtım URL'si (Patch Base URL)</label>
                <div class="input-with-icon">
                  <span class="input-icon-left"><i data-i="globe"></i></span>
                  <input class="input mono" type="text" id="ap-set-patch-url" name="patch_url" placeholder="https://patcher.ozantunc.com.tr/" value="">
                </div>
                <span class="hint">metin2torrent.config.xml içindeki <code class="mono">crcpatch_url</code> parametresine yazılır.</span>
              </div>

              <div class="field" style="margin-bottom:14px;">
                <label class="label" for="ap-set-public-dir">Yayın Klasörü (Patcher Docroot)</label>
                <p class="muted sm">Paketlerin yazılacağı, web'den servis edilen klasör. Boş bırakılırsa panelin kendi <code>storage/patch/public</code> dizini kullanılır — orası web'e kapalıdır, oyuncular erişemez.</p>
                <div class="input-row">
                  <input class="input mono" type="text" id="ap-set-public-dir" name="public_dir" placeholder="/var/www/vhosts/ornek.com/patcher.ornek.com" value="">
                  <button type="button" class="btn btn--secondary" id="ap-find-docroot"><i data-i="search"></i>Klasörü bul</button>
                </div>
                <div id="ap-public-dir-warn"></div>
                <div id="ap-docroot-list"></div>
              </div>
              <div id="ap-packaging-warn"></div>
              <div class="field" style="margin-bottom:14px;">
                <label class="label" for="ap-set-run-path">Başlatılacak Oyun İkili Dosyası (Run Path)</label>
                <div class="input-with-icon">
                  <span class="input-icon-left"><i data-i="play"></i></span>
                  <input class="input mono" type="text" id="ap-set-run-path" name="run_path" placeholder="metin2client.bin" value="metin2client.bin">
                </div>
                <span class="hint">Patcher'da "OYUNA BAŞLA" butonuna tıklandığında çalıştırılacak dosya adı.</span>
              </div>

              <div class="card__foot" style="margin-top:16px;padding-top:14px;border-top:1px solid var(--border);display:flex;justify-content:flex-end;">
                <button type="submit" class="btn btn--primary" id="ap-set-save-btn"><i data-i="save"></i>Ayarları Kaydet</button>
              </div>
            </form>
          </div>
        </div>

        <!-- Publish Modal -->
        <dialog class="modal modal--md" id="autopack-publish-modal">
          <div class="modal__card">
            <div class="modal__head">
              <h2>Yeni Yama Sürümü Yayınla</h2>
              <button class="btn btn--icon" id="autopack-publish-close" aria-label="Kapat"><i data-i="x"></i></button>
            </div>
            <div class="modal__body">
              <p style="font-size:13px;color:var(--text);margin-bottom:14px;">
                Staging alanındaki tüm değişen ve yeni dosyalar <strong>LZO1X (mt2lz)</strong> algoritması ile sıkıştırılarak <code class="mono">crclist</code> güncellenecek ve canlıya alınacaktır.
              </p>

              <div class="field" style="margin-bottom:14px;">
                <label class="label" for="autopack-pub-version">Sürüm Numarası (Torrent Formatı: X.X.X.X)</label>
                <input class="input mono" type="text" id="autopack-pub-version" value="0.0.0.2" placeholder="0.0.0.2" required>
                <span class="hint">Metin2 TorrentPatch standardı 4 haneli sürüm gerektirir (Örn: 0.0.0.2).</span>
              </div>

              <div class="field" style="margin-bottom:14px;">
                <label class="label" for="autopack-pub-changelog">Yama Notları / Değişiklik Özeti</label>
                <textarea class="input" id="autopack-pub-changelog" rows="4" placeholder="- Yeni zindan dosyaları eklendi&#10;- root.epk zırh modelleri güncellendi"></textarea>
              </div>

              <div id="autopack-publish-summary" style="background:var(--surface-2);border:1px solid var(--border);border-radius:8px;padding:12px;font-size:12px;color:var(--muted);margin-bottom:14px;">
                Yayınlanacak dosya analizi yapılıyor…
              </div>

              <div id="autopack-publish-progress" hidden style="margin-bottom:14px;">
                <div style="font-size:12px;font-weight:600;margin-bottom:6px;" id="autopack-publish-status-text">LZO sıkıştırma başlatılıyor…</div>
                <div style="height:6px;background:var(--border);border-radius:3px;overflow:hidden;">
                  <div id="autopack-publish-bar" style="height:100%;width:0%;background:var(--accent);transition:width 0.3s ease;"></div>
                </div>
              </div>
            </div>
            <div class="modal__foot" style="display:flex;justify-content:flex-end;gap:8px;">
              <button type="button" class="btn btn--secondary" id="autopack-publish-cancel">Vazgeç</button>
              <button type="button" class="btn btn--primary" id="autopack-publish-confirm"><i data-i="upload-cloud"></i>Sıkıştır & Yayınla</button>
            </div>
          </div>
        </dialog>

        <!-- Patcher Interactive Preview Modal (Exact 1202 × 702 px) -->
        <dialog class="modal modal--xl ap-preview-dlg" id="autopack-preview-modal">
          <div class="ap-preview-canvas" style="width:1202px;height:702px;background:#000;border:2px solid #5a4625;border-radius:4px;overflow:hidden;box-shadow:0 12px 50px rgba(0,0,0,0.95);display:flex;flex-direction:column;justify-content:space-between;font-family:'Segoe UI',sans-serif;margin:0 auto;">
            <!-- Patcher Top Bar (36px) -->
            <div style="height:36px;background:linear-gradient(180deg,#241912 0%,#140d09 100%);border-bottom:1px solid #5a3c1c;display:flex;align-items:center;justify-content:space-between;padding:0 14px;user-select:none;">
              <div style="display:flex;align-items:center;gap:10px;">
                <span style="display:inline-block;width:10px;height:10px;background:#e52e2e;border:1px solid #8e1f1f;border-radius:2px;"></span>
                <span style="color:#d4af37;font-weight:bold;letter-spacing:1px;font-size:13px;">METIN2 TORRENT PATCH</span>
                <span style="font-size:11px;color:#8a7662;" id="autopack-prev-status-text">| 1202 × 702 Standart Pencere</span>
              </div>
              <div style="display:flex;align-items:center;gap:12px;">
                <span style="color:#8a7662;font-family:monospace;cursor:pointer;" title="Simüle Küçült">_</span>
                <button type="button" class="btn btn--icon btn--sm" id="autopack-prev-close" style="color:#d4af37;background:rgba(0,0,0,0.4);border:1px solid #5a3c1c;padding:2px 6px;cursor:pointer;"><i data-i="x"></i></button>
              </div>
            </div>

            <!-- News Iframe Container (Full 594px height filling the 1202x702 frame) -->
            <div style="flex:1;width:100%;height:594px;background:#000;overflow:hidden;position:relative;">
              <iframe id="autopack-prev-iframe" src="/index.html" style="width:100%;height:100%;border:none;display:block;"></iframe>
            </div>

            <!-- Patcher Bottom Controls (72px) -->
            <div style="height:72px;background:#130e0b;border-top:2px solid #4a3219;padding:12px 20px;display:flex;align-items:center;justify-content:space-between;gap:16px;user-select:none;">
              <div style="flex:1;max-width:70%;">
                <div style="display:flex;justify-content:space-between;font-size:11.5px;color:#baa080;margin-bottom:6px;">
                  <span id="autopack-prev-step-text">Dosyalar kontrol edildi. Oyun oynamaya hazır.</span>
                  <span id="autopack-prev-pct-text" class="mono" style="color:#4ade80;font-weight:bold;">100%</span>
                </div>
                <div style="height:10px;background:#20140c;border:1px solid #4a3219;border-radius:2px;overflow:hidden;">
                  <div style="height:100%;width:100%;background:linear-gradient(90deg,#9e2a14,#df4b26,#22c55e);"></div>
                </div>
              </div>

              <div style="display:flex;align-items:center;gap:14px;">
                <span style="font-size:18px;color:#d4af37;cursor:pointer;" title="Ayarlar (Config)">⚙</span>
                <button type="button" class="btn btn--lg" style="background:linear-gradient(180deg,#3ea427 0%,#247414 100%);border:1px solid #57d436;color:#ffffff;font-weight:900;letter-spacing:1px;font-size:15px;padding:10px 36px;box-shadow:0 0 15px rgba(62,164,39,0.4);border-radius:4px;cursor:pointer;">
                  OYUNA BAŞLA
                </button>
              </div>
            </div>
          </div>
        </dialog>
      </section>

      <!-- ============ USERS ============ -->
      <section class="view" data-view="users" aria-labelledby="h-users">
        <div class="page-head">
          <div>
            <h1 id="h-users">Kullanıcılar</h1>
            <p>Panel hesapları, roller ve denetim kaydı.</p>
          </div>
          <div class="page-head__actions">
            <button class="btn btn--primary" id="user-add"><i data-i="plus"></i>Kullanıcı ekle</button>
          </div>
        </div>
        <div class="seg seg--page" id="users-tabs" role="tablist">
          <button class="is-active" data-utab="list"><i data-i="users"></i>Kullanıcılar</button>
          <button data-utab="audit"><i data-i="shield"></i>Denetim kaydı</button>
        </div>
        <div class="card card--flush" id="users-list">
          <div class="table-wrap">
            <table class="table">
              <thead><tr><th>Kullanıcı</th><th>Rol</th><th class="hide-sm">Güvenlik</th><th class="hide-md">Son giriş</th><th class="ta-r"></th></tr></thead>
              <tbody id="users-body"></tbody>
            </table>
          </div>
          <div class="roles-help">
            <div><span class="badge badge--primary">Yönetici</span> Her şey: kullanıcılar, ayarlar, denetim kaydı.</div>
            <div><span class="badge badge--info">Operatör</span> Sunucuyu başlatma/durdurma, dosya yazma, terminal.</div>
            <div><span class="badge">İzleyici</span> Sadece görüntüleme: durum, dosyalar, loglar.</div>
          </div>
        </div>
        <div class="card card--flush" id="users-audit" hidden>
          <div class="audit" id="audit-list"></div>
          <div class="pagination-bar" id="audit-pagination" hidden>
            <div class="pagination-info" id="audit-page-info"></div>
            <div class="pagination" id="audit-page-controls"></div>
          </div>
        </div>
      </section>

      <!-- ============ ACCOUNT ============ -->
      <section class="view" data-view="account" aria-labelledby="h-acc">
        <div class="page-head">
          <div>
            <h1 id="h-acc">Hesabım</h1>
            <p>Profil, şifre ve iki adımlı doğrulama.</p>
          </div>
        </div>
        <div class="account">
          <div class="card account-profile">
            <div class="account-avatar">
              <div class="account-avatar__img" id="acc-avatar"></div>
              <div class="account-avatar__actions">
                <button class="btn btn--secondary btn--sm" id="acc-avatar-upload"><i data-i="upload"></i>Fotoğraf yükle</button>
                <button class="btn btn--ghost btn--sm" id="acc-avatar-remove" hidden><i data-i="trash"></i>Kaldır</button>
                <span class="hint">JPG, PNG, GIF veya WebP · en fazla 5 MB. Kare olarak kırpılır.</span>
              </div>
              <input type="file" id="acc-avatar-input" accept="image/jpeg,image/png,image/gif,image/webp" hidden>
            </div>
            <form id="acc-profile" class="form-grid" novalidate>
              <div class="field col-3"><label class="label" for="acc-name">Ad soyad</label><input class="input" id="acc-name" name="display_name" maxlength="60"><p class="field__error" hidden></p></div>
              <div class="field col-3"><label class="label" for="acc-email">E-posta</label><input class="input" id="acc-email" name="email" type="email" maxlength="190"><p class="field__error" hidden></p></div>
              <div class="field col-3"><span class="label">Kullanıcı adı</span><div class="readonly mono" id="acc-username"></div></div>
              <div class="field col-3"><span class="label">Rol</span><div class="readonly" id="acc-role"></div></div>
              <div class="field col-6" id="acc-profile-confirm-wrap" hidden>
                <label class="label" for="acc-profile-confirm" id="acc-profile-confirm-label">Mevcut şifre (E-posta değişikliği için)</label>
                <div class="input-wrap"><input class="input" id="acc-profile-confirm" name="current_password" type="password" autocomplete="current-password"><button type="button" class="icon-btn icon-btn--sm input-wrap__btn" data-toggle-pass="acc-profile-confirm" aria-label="Şifreyi göster"><i data-i="eye"></i></button></div>
                <p class="field__error" hidden></p>
              </div>
              <div class="col-6 card__foot card__foot--flat"><span class="muted sm grow" id="acc-last"></span><button class="btn btn--primary" type="submit"><i data-i="save"></i>Kaydet</button></div>
            </form>
          </div>

          <form class="card" id="acc-password" novalidate>
            <div class="card__head"><div><h2>Şifre</h2><p class="muted sm" id="acc-pw-sub">Şifrenizi değiştirdiğinizde diğer cihazlardaki oturumlar kapanır.</p></div></div>
            <div class="form-grid">
              <div class="field col-6" id="acc-pw-current-field"><label class="label" for="acc-pw-current">Mevcut şifre</label>
                <div class="input-wrap"><input class="input" id="acc-pw-current" name="current_password" type="password" autocomplete="current-password"><button type="button" class="icon-btn icon-btn--sm input-wrap__btn" data-toggle-pass="acc-pw-current" aria-label="Şifreyi göster"><i data-i="eye"></i></button></div>
                <p class="field__error" hidden></p></div>
              <div class="field col-3"><label class="label" for="acc-pw-new">Yeni şifre</label>
                <div class="input-wrap"><input class="input" id="acc-pw-new" name="new_password" type="password" autocomplete="new-password"><button type="button" class="icon-btn icon-btn--sm input-wrap__btn" data-toggle-pass="acc-pw-new" aria-label="Şifreyi göster"><i data-i="eye"></i></button></div>
                <div class="meter-pw" id="acc-pw-meter"><span></span><span></span><span></span><span></span></div>
                <p class="field__error" hidden></p></div>
              <div class="field col-3"><label class="label" for="acc-pw-new2">Yeni şifre (tekrar)</label>
                <div class="input-wrap"><input class="input" id="acc-pw-new2" name="new_password_confirm" type="password" autocomplete="new-password"><button type="button" class="icon-btn icon-btn--sm input-wrap__btn" data-toggle-pass="acc-pw-new2" aria-label="Şifreyi göster"><i data-i="eye"></i></button></div>
                <p class="field__error" hidden></p></div>
            </div>
            <div class="card__foot"><button class="btn btn--primary" type="submit"><i data-i="lock"></i>Şifreyi değiştir</button></div>
          </form>

          <div class="card" id="acc-2fa">
            <div class="card__head">
              <div><h2>İki adımlı doğrulama</h2><p class="muted sm">Girişte şifrenin yanında telefonunuzdaki uygulamanın ürettiği kod istenir.</p></div>
              <span class="badge" id="acc-2fa-badge"></span>
            </div>
            <div id="acc-2fa-body"></div>
          </div>
        </div>
      </section>

      <!-- ============ SETTINGS ============ -->
      <section class="view" data-view="settings" aria-labelledby="h-set">
        <div class="page-head">
          <div>
            <h1 id="h-set">Ayarlar</h1>
            <p>Sunucu bağlantısı, dizin yapısı, güvenlik ve görünüm.</p>
          </div>
        </div>
        <div class="settings">
          <nav class="settings__nav" aria-label="Ayar bölümleri">
            <a class="nav__link is-active" href="#set-paths" data-set-link data-perm="settings.manage"><i data-i="folder"></i><span>Dizin Yapısı &amp; Profil</span></a>
            <a class="nav__link" href="#set-conn" data-set-link data-perm="settings.manage"><i data-i="plug"></i><span>SSH / SFTP Bağlantısı</span></a>
            <a class="nav__link" href="#set-sec" data-set-link data-perm="settings.manage"><i data-i="shield"></i><span>Güvenlik &amp; Entegrasyon</span></a>
            <a class="nav__link" href="#set-updates" data-set-link data-perm="settings.manage"><i data-i="download"></i><span>Sürüm Güncelleme</span></a>
            <a class="nav__link" href="#set-look" data-set-link><i data-i="monitor"></i><span>Görünüm</span></a>
          </nav>

          <div class="settings__body settings__body--fluid">

            <!-- ============ 1. DİZİN YAPISI VE PROFİL (IMAGE 2) ============ -->
            <form class="card" id="set-paths" novalidate data-perm="settings.manage">
              <div class="top-callout-banner">
                <div class="settings-breadcrumbs">
                  <span>Ayarlar</span>
                  <i data-i="chevron-right" style="width:12px;height:12px;"></i>
                  <strong>Oyun Dizini ve Profil</strong>
                </div>
                <div class="top-callout-info">
                  <i data-i="info"></i>
                  <span>Bu ayar, Metin2 sunucunuzun dizin yollarını ve çalışma profilini belirtir. Doğru yapılandırma, tüm servislerin sorunsuz çalışmasını sağlar.</span>
                </div>
              </div>

              <!-- Card 1: Sunucu Profili (4 Segmented Pill Cards) -->
              <div class="field mb-3">
                <label class="label" style="font-weight:600;font-size:13.5px;margin-bottom:10px;">Sunucu Profili</label>
                <div class="tpl-card-grid" id="p-template">
                  <div class="tpl-card is-active" data-tpl="classic">Ana Sunucu (main)</div>
                  <div class="tpl-card" data-tpl="flat">Srv1 Kökte</div>
                  <div class="tpl-card" data-tpl="channel">Channel / Core</div>
                  <div class="tpl-card" data-tpl="custom">Özel Profil</div>
                </div>
              </div>

              <!-- Card 2: Oyun Kök Dizini -->
              <div class="field mb-3">
                <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:6px;flex-wrap:wrap;gap:8px;">
                  <label class="label" for="p-root" style="margin-bottom:0;font-weight:600;">Oyun Kök Dizini</label>
                  <div style="display:flex;align-items:center;gap:6px;font-size:12px;color:var(--muted);">
                    <span>Önerilen yollar:</span>
                    <div class="chips" id="p-root-chips" style="display:inline-flex;gap:4px;">
                      <button type="button" class="chip" data-root="/home/metin2">/home/metin2</button>
                      <button type="button" class="chip" data-root="/opt/metin2">/opt/metin2</button>
                      <button type="button" class="chip" data-root="/var/www/metin2">/var/www/metin2</button>
                      <button type="button" class="chip" data-root="/mnt/game">/mnt/game</button>
                    </div>
                  </div>
                </div>
                <div class="input-with-icon">
                  <span class="input-icon-left"><i data-i="folder"></i></span>
                  <input class="input mono" id="p-root" name="root" data-pk="root" placeholder="/home/metin2" spellcheck="false">
                  <span class="input-action-right" style="color:var(--muted);"><i data-i="folder"></i></span>
                </div>
                <p class="field__error" hidden></p>
              </div>

              <!-- 6 Path Inputs (3 Columns x 2 Rows) -->
              <div class="form-grid mb-3">
                <div class="field col-2">
                  <label class="label" for="p-srv">Channel Dizini <code class="tok">@srv</code></label>
                  <div class="input-with-icon">
                    <span class="input-icon-left"><i data-i="folder"></i></span>
                    <input class="input mono" id="p-srv" name="srv" data-pk="srv" placeholder="/home/metin2/channel" spellcheck="false">
                    <span class="input-action-right" style="color:var(--muted);"><i data-i="folder"></i></span>
                  </div>
                  <span class="path-preview" data-preview="srv"></span>
                  <p class="field__error" hidden></p>
                </div>

                <div class="field col-2">
                  <label class="label" for="p-share">Share Dizini <code class="tok">@share</code></label>
                  <div class="input-with-icon">
                    <span class="input-icon-left"><i data-i="folder"></i></span>
                    <input class="input mono" id="p-share" name="share" data-pk="share" placeholder="/home/metin2/share" spellcheck="false">
                    <span class="input-action-right" style="color:var(--muted);"><i data-i="folder"></i></span>
                  </div>
                  <span class="path-preview" data-preview="share"></span>
                  <p class="field__error" hidden></p>
                </div>

                <div class="field col-2">
                  <label class="label" for="p-quest">Quest Dizini <code class="tok">@quest</code></label>
                  <div class="input-with-icon">
                    <span class="input-icon-left"><i data-i="folder"></i></span>
                    <input class="input mono" id="p-quest" name="quest" data-pk="quest" placeholder="/home/metin2/quest" spellcheck="false">
                    <span class="input-action-right" style="color:var(--muted);"><i data-i="folder"></i></span>
                  </div>
                  <span class="path-preview" data-preview="quest"></span>
                  <p class="field__error" hidden></p>
                </div>

                <div class="field col-2">
                  <label class="label" for="p-conf">Proto / Conf Dizini <code class="tok">@conf</code></label>
                  <div class="input-with-icon">
                    <span class="input-icon-left"><i data-i="folder"></i></span>
                    <input class="input mono" id="p-conf" name="conf" data-pk="conf" placeholder="/home/metin2/pack" spellcheck="false">
                    <span class="input-action-right" style="color:var(--muted);"><i data-i="folder"></i></span>
                  </div>
                  <span class="path-preview" data-preview="conf"></span>
                  <p class="field__error" hidden></p>
                </div>

                <div class="field col-2">
                  <label class="label" for="p-srcs">Source Dizini <code class="tok">@srcs</code></label>
                  <div class="input-with-icon">
                    <span class="input-icon-left"><i data-i="folder"></i></span>
                    <input class="input mono" id="p-srcs" name="srcs" data-pk="srcs" placeholder="/home/metin2/src" spellcheck="false">
                    <span class="input-action-right" style="color:var(--muted);"><i data-i="folder"></i></span>
                  </div>
                  <span class="path-preview" data-preview="srcs"></span>
                  <p class="field__error" hidden></p>
                </div>

                <div class="field col-2">
                  <label class="label" for="p-backup">Yedek Dizini <code class="tok">@backup</code></label>
                  <div class="input-with-icon">
                    <span class="input-icon-left"><i data-i="folder"></i></span>
                    <input class="input mono" id="p-backup" name="backup" data-pk="backup" placeholder="/home/metin2/backup" spellcheck="false">
                    <span class="input-action-right" style="color:var(--muted);"><i data-i="folder"></i></span>
                  </div>
                  <span class="path-preview" data-preview="backup"></span>
                  <p class="field__error" hidden></p>
                </div>
              </div>

              <!-- Komutlar (3 Columns) -->
              <div class="card-section-title">Komutlar</div>
              <div class="form-grid mb-3">
                <div class="field col-2">
                  <label class="label" for="p-start">Başlatma Komutu</label>
                  <div class="input-with-icon">
                    <span class="input-icon-left"><i data-i="play"></i></span>
                    <input class="input mono" id="p-start" name="start" data-pk="start" placeholder="./start.sh" spellcheck="false">
                  </div>
                  <p class="field__error" hidden></p>
                </div>

                <div class="field col-2">
                  <label class="label" for="p-stop">Kapatma Komutu</label>
                  <div class="input-with-icon">
                    <span class="input-icon-left"><i data-i="square"></i></span>
                    <input class="input mono" id="p-stop" name="stop" data-pk="stop" placeholder="./stop.sh" spellcheck="false">
                  </div>
                  <p class="field__error" hidden></p>
                </div>

                <div class="field col-2">
                  <label class="label" for="p-clear">Temizlik Komutu</label>
                  <div class="input-with-icon">
                    <span class="input-icon-left"><i data-i="trash"></i></span>
                    <input class="input mono" id="p-clear" name="clear" data-pk="clear" placeholder="./cleanup.sh" spellcheck="false">
                  </div>
                  <p class="field__error" hidden></p>
                </div>
              </div>

              <!-- Binary Adları (2 Columns) -->
              <div class="card-section-title">Binary Adları</div>
              <div class="form-grid mb-3">
                <div class="field col-3">
                  <label class="label" for="p-game">Oyun Binary Adı</label>
                  <div class="input-with-icon">
                    <span class="input-icon-left"><i data-i="cpu"></i></span>
                    <input class="input mono" id="p-game" name="game" data-pk="game" placeholder="metin2.bin" spellcheck="false">
                  </div>
                  <p class="field__error" hidden></p>
                </div>

                <div class="field col-3">
                  <label class="label" for="p-db">DB Binary Adı</label>
                  <div class="input-with-icon">
                    <span class="input-icon-left"><i data-i="database"></i></span>
                    <input class="input mono" id="p-db" name="db" data-pk="db" placeholder="db" spellcheck="false">
                  </div>
                  <p class="field__error" hidden></p>
                </div>
              </div>

              <!-- Sunucu Listesi -->
              <div style="display:flex;align-items:center;justify-content:space-between;margin:18px 0 8px;">
                <label class="label" for="p-cores" style="margin-bottom:0;font-weight:600;">Sunucu Listesi</label>
                <div style="display:flex;align-items:center;gap:8px;">
                  <button type="button" class="btn btn--secondary btn--sm" id="p-detect"><i data-i="search"></i>Otomatik algıla</button>
                  <button type="button" class="btn btn--ghost btn--sm" id="p-example-cores" style="padding:3px 10px;font-size:12px;"><i data-i="file-text"></i>Örnek Liste</button>
                </div>
              </div>
              <textarea class="input mono" id="p-cores" name="cores" data-pk="cores" rows="5" spellcheck="false" placeholder="db 15000&#10;auth 11002&#10;chan/ch1_core1 13000&#10;chan/ch1_core2 13001&#10;chan/ch99 19999"></textarea>
              <span class="hint" style="display:block;margin-top:6px;">Klasörler kanal dizinine göredir. Her satıra: klasör ve port yazın (örn: chan/ch1_core1 13000).</span>
              <p class="field__error" hidden></p>

              <!-- Oyun açık mı? -->
              <div class="card-section-title">Oyun açık mı?</div>
              <div class="check-card-grid" id="p-check">
                <div class="check-card is-active" data-check="port">
                  <div class="check-card__head">
                    <div class="check-card__title">
                      <span class="check-card__radio"></span>
                      <span>Port</span>
                    </div>
                    <span class="check-card__badge"><i data-i="check"></i></span>
                  </div>
                  <p class="check-card__desc">Belirtilen portun açık olup olmadığını kontrol eder.</p>
                </div>

                <div class="check-card" data-check="pid">
                  <div class="check-card__head">
                    <div class="check-card__title">
                      <span class="check-card__radio"></span>
                      <span>pid dosyası</span>
                    </div>
                    <span class="check-card__badge"><i data-i="check"></i></span>
                  </div>
                  <p class="check-card__desc">PID dosyası kontrolü ile sunucu durumunu tespit eder.</p>
                </div>

                <div class="check-card" data-check="process">
                  <div class="check-card__head">
                    <div class="check-card__title">
                      <span class="check-card__radio"></span>
                      <span>Süreç adı</span>
                    </div>
                    <span class="check-card__badge"><i data-i="check"></i></span>
                  </div>
                  <p class="check-card__desc">Süreç adını kontrol ederek sunucu durumunu tespit eder.</p>
                </div>
              </div>
              <span class="hint" id="p-check-hint" style="display:none;"></span>

              <div class="result" id="paths-result" hidden style="margin-top:14px;"></div>
              <div class="cands" id="paths-cands" hidden style="margin-top:14px;"></div>

              <div class="card__foot" style="margin-top:18px;padding-top:18px;border-top:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;">
                <button type="button" class="btn btn--secondary" id="p-reset"><i data-i="refresh"></i>Varsayılana dön</button>
                <button type="submit" class="btn btn--primary" id="p-save"><i data-i="save"></i>Yapıyı kaydet</button>
              </div>
            </form>

            <!-- ============ 2. SSH / SFTP BAĞLANTISI ============ -->
            <form class="card" id="set-conn" novalidate data-perm="settings.manage">
              <div class="card-head-modern">
                <div class="card-head-modern__left">
                  <div class="card-head-modern__icon"><i data-i="plug"></i></div>
                  <div>
                    <h2 class="card-head-modern__title">SSH / SFTP Bağlantısı</h2>
                    <p class="card-head-modern__desc">Panel bu bilgilerle FreeBSD sunucunuza bağlanır. Anahtar ve şifreler şifreli saklanır, tarayıcıya geri gönderilmez.</p>
                  </div>
                </div>
                <span class="badge" id="conn-badge"></span>
              </div>

              <!-- Top 4 Metric Cards for Connection -->
              <div class="metric-grid">
                <div class="metric-card">
                  <div class="metric-card__icon"><i data-i="plug"></i></div>
                  <div class="metric-card__content">
                    <div class="metric-card__label">Bağlantı Durumu</div>
                    <div class="metric-card__val" id="conn-metric-val">
                      <span style="display:inline-flex;align-items:center;gap:6px;color:#10b981;">
                        <span style="width:8px;height:8px;border-radius:50%;background:#10b981;display:inline-block;"></span>Hazır
                      </span>
                    </div>
                    <div class="metric-card__sub" id="conn-metric-sub">FreeBSD SSH/SFTP</div>
                  </div>
                </div>

                <div class="metric-card">
                  <div class="metric-card__icon"><i data-i="hash"></i></div>
                  <div class="metric-card__content">
                    <div class="metric-card__label">SSH Portu &amp; Protokol</div>
                    <div class="metric-card__val" id="conn-metric-port">Port 22</div>
                    <div class="metric-card__sub">OpenSSH v2.0</div>
                  </div>
                </div>

                <div class="metric-card">
                  <div class="metric-card__icon"><i data-i="key"></i></div>
                  <div class="metric-card__content">
                    <div class="metric-card__label">Kimlik Doğrulama</div>
                    <div class="metric-card__val" id="conn-metric-auth">RSA / Ed25519</div>
                    <div class="metric-card__sub">Özel anahtar korumalı</div>
                  </div>
                </div>

                <div class="metric-card">
                  <div class="metric-card__icon"><i data-i="activity"></i></div>
                  <div class="metric-card__content">
                    <div class="metric-card__label">Gecikme &amp; Güvenlik</div>
                    <div class="metric-card__val" id="conn-metric-lat">Doğrudan Soket</div>
                    <div class="metric-card__sub">Host Key MITM koruması aktif</div>
                  </div>
                </div>
              </div>

              <!-- Form Inputs for Connection -->
              <div class="form-grid mb-3">
                <div class="field col-6">
                  <label class="label" for="c-name">Sunucu adı</label>
                  <div class="input-with-icon">
                    <span class="input-icon-left"><i data-i="monitor"></i></span>
                    <input class="input" id="c-name" name="name" maxlength="60" placeholder="Örn: Metin2 Ana Sunucu">
                  </div>
                  <p class="field__error" hidden></p>
                </div>

                <div class="field col-4">
                  <label class="label" for="c-host">IP adresi veya alan adı</label>
                  <div class="input-with-icon">
                    <span class="input-icon-left"><i data-i="globe"></i></span>
                    <input class="input mono" id="c-host" name="host" placeholder="192.168.1.100" spellcheck="false" autocomplete="off">
                  </div>
                  <p class="field__error" hidden></p>
                </div>

                <div class="field col-2">
                  <label class="label" for="c-port">Port</label>
                  <div class="input-with-icon">
                    <span class="input-icon-left"><i data-i="hash"></i></span>
                    <input class="input mono" id="c-port" name="port" type="number" min="1" max="65535" value="22">
                  </div>
                  <p class="field__error" hidden></p>
                </div>

                <div class="field col-3">
                  <label class="label" for="c-user">Kullanıcı adı</label>
                  <div class="input-with-icon">
                    <span class="input-icon-left"><i data-i="user"></i></span>
                    <input class="input mono" id="c-user" name="user" value="root" spellcheck="false" autocomplete="off">
                  </div>
                  <p class="field__error" hidden></p>
                </div>

                <div class="field col-3">
                  <label class="label">Kimlik doğrulama yöntemi</label>
                  <div class="seg-pill" id="c-auth" style="width:100%;display:flex;">
                    <button type="button" data-m="key" class="is-active" style="flex:1;"><i data-i="key"></i>Özel anahtar</button>
                    <button type="button" data-m="pass" style="flex:1;"><i data-i="lock"></i>Parola</button>
                  </div>
                </div>

                <div class="field col-6" data-cauth="pass" hidden>
                  <label class="label" for="c-password">Parola</label>
                  <div class="input-with-icon">
                    <span class="input-icon-left"><i data-i="lock"></i></span>
                    <input class="input" id="c-password" name="pass" type="password" autocomplete="new-password">
                    <div class="input-action-right">
                      <button type="button" class="btn btn--ghost btn--sm" id="c-pass-toggle-btn" style="padding:2px 8px;font-size:11.5px;"><i data-i="eye"></i><span>Göster</span></button>
                    </div>
                  </div>
                  <span class="hint" id="c-pass-hint"></span>
                  <p class="field__error" hidden></p>
                </div>

                <div class="field col-6" data-cauth="key">
                  <label class="label" for="c-key-sel">Özel anahtar seçimi</label>
                  <select class="input select" id="c-key-sel"></select>
                  <span class="hint">storage/keys klasöründeki anahtarlar listelenir.</span>
                </div>

                <div class="field col-6" data-cauth="key" id="c-key-custom" hidden>
                  <label class="label" for="c-key">Özel anahtar içeriği (OpenSSH / RSA / Ed25519)</label>
                  <textarea class="input mono" id="c-key" name="key" rows="4" placeholder="-----BEGIN OPENSSH PRIVATE KEY-----" spellcheck="false"></textarea>
                  <span class="hint" id="c-key-hint"></span>
                  <p class="field__error" hidden></p>
                  <div class="field" style="margin-top:10px;">
                    <label class="label" for="c-passphrase">Anahtar parolası (passphrase, varsa)</label>
                    <input class="input" id="c-passphrase" name="passphrase" type="password" autocomplete="new-password">
                    <span class="hint" id="c-passphrase-hint"></span>
                    <p class="field__error" hidden></p>
                  </div>
                </div>

                <div class="field col-6">
                  <label class="checkbox" style="align-items:flex-start;gap:12px;cursor:pointer;">
                    <input type="checkbox" class="check" id="c-hostkey" name="verify_hostkey" value="1" style="margin-top:2px;">
                    <span style="font-size:13px;line-height:1.5;color:var(--text-2);">
                      <strong style="color:var(--text);font-weight:600;display:block;margin-bottom:2px;">SSH sunucu anahtarını doğrula (Host Key Verification)</strong>
                      Ortadaki adam (MITM) saldırılarını engeller. İlk bağlantıda sunucu anahtarı güvenilir olarak kaydedilir.
                    </span>
                  </label>
                </div>
              </div>

              <div class="result" id="conn-result" hidden style="margin-top:12px;"></div>

              <div class="card__foot" style="margin-top:18px;padding-top:18px;border-top:1px solid var(--border);display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
                <button type="button" class="btn btn--secondary" id="c-test"><i data-i="plug"></i>Bağlantıyı Test Et</button>
                <button type="submit" class="btn btn--primary"><i data-i="save"></i>Bilgileri Kaydet</button>
              </div>
            </form>

            <!-- ============ 3. GÜVENLİK VE ENTEGRASYONLAR (IMAGE 3) ============ -->
            <div id="set-sec" data-perm="settings.manage">
              <div class="card-head-modern">
                <div class="card-head-modern__left">
                  <div class="card-head-modern__icon"><i data-i="shield"></i></div>
                  <div>
                    <h2 class="card-head-modern__title">Güvenlik ve Entegrasyonlar</h2>
                    <p class="card-head-modern__desc">Harici servis bağlantıları, sistem araçları, yapay zekâ asistanı ve güvenlik politikalarını yönetin.</p>
                  </div>
                </div>
              </div>

              <!-- Entegrasyon Kartı 1: Paket ve Güvenlik Kataloğu -->
              <form class="card" id="set-catalog-form" novalidate style="margin-bottom:16px;">
                <div class="card-head-modern" style="padding-bottom:12px;margin-bottom:14px;">
                  <div class="card-head-modern__left">
                    <div class="card-head-modern__icon"><i data-i="package"></i></div>
                    <div>
                      <h3 class="card-head-modern__title">Paket ve Güvenlik Kataloğu</h3>
                      <p class="card-head-modern__desc">Paket ve güvenlik verilerini yerel veya uzak katalogdan yönetin.</p>
                    </div>
                  </div>
                  <label class="switch" style="display:flex;align-items:center;gap:8px;cursor:pointer;">
                    <input type="checkbox" name="enabled">
                    <span class="switch__track"></span>
                    <span style="font-size:12px;font-weight:600;">Katalog sistemini etkinleştir</span>
                  </label>
                </div>

                <div class="field mb-3">
                  <label class="label" for="cat-url">Katalog Adresi</label>
                  <div class="input-with-icon">
                    <span class="input-icon-left"><i data-i="globe"></i></span>
                    <input class="input mono" id="cat-url" name="url" placeholder="https://katalog.metin2.com (veya yerel için boş bırakın)" spellcheck="false">
                  </div>
                  <span class="hint">Resmi paket ve güvenlik verilerinin çekileceği güvenli API adresi. Boş bırakılırsa yerel katalog kullanılır.</span>
                  <p class="field__error" hidden></p>
                </div>

                <div class="result" id="cat-status" hidden style="margin-bottom:14px;"></div>

                <div class="card__foot" style="padding-top:14px;border-top:1px solid var(--border);display:flex;justify-content:flex-end;gap:10px;">
                  <button type="button" class="btn btn--secondary" id="cat-refresh"><i data-i="refresh"></i>Şimdi güncelle</button>
                  <button type="submit" class="btn btn--primary"><i data-i="save"></i>Kaydet</button>
                </div>
              </form>

              <!-- Entegrasyon Kartı 2: Canlı Terminal -->
              <div class="card" id="set-term" style="margin-bottom:16px;">
                <div class="card-head-modern" style="padding-bottom:12px;margin-bottom:14px;">
                  <div class="card-head-modern__left">
                    <div class="card-head-modern__icon"><i data-i="terminal"></i></div>
                    <div>
                      <h3 class="card-head-modern__title">Canlı Terminal</h3>
                      <p class="card-head-modern__desc">Web tabanlı güvenli terminal oturumu.</p>
                    </div>
                  </div>
                  <label class="switch" style="display:flex;align-items:center;gap:8px;cursor:pointer;">
                    <input type="checkbox" id="term-tmux-switch" checked>
                    <span class="switch__track"></span>
                    <span style="font-size:12px;font-weight:600;">Kalıcı oturum (tmux) etkinleştir</span>
                  </label>
                </div>

                <div style="display:flex;align-items:center;justify-content:space-between;padding:12px 16px;background:var(--surface-2);border:1px solid var(--border);border-radius:8px;margin-bottom:14px;flex-wrap:wrap;gap:10px;">
                  <div style="display:flex;align-items:center;gap:10px;">
                    <span style="width:10px;height:10px;border-radius:50%;background:#10b981;box-shadow:0 0 8px #10b981;display:inline-block;"></span>
                    <div>
                      <strong style="font-size:13px;color:var(--text);">Sunucu bağlantısı aktif</strong>
                      <span class="muted sm" style="display:block;" id="term-badge">tmux oturum koruması devrede</span>
                    </div>
                  </div>
                  <button type="button" class="btn btn--primary btn--sm" id="term-check"><i data-i="shield"></i>Sunucuyu kontrol et</button>
                </div>
              </div>

              <!-- Entegrasyon Kartı 3: Google ile Giriş Entegrasyonu -->
              <form class="card" id="set-google" novalidate style="margin-bottom:16px;">
                <div class="card-head-modern" style="padding-bottom:12px;margin-bottom:14px;">
                  <div class="card-head-modern__left">
                    <div class="card-head-modern__icon"><i data-i="globe"></i></div>
                    <div>
                      <h3 class="card-head-modern__title">Google ile Giriş Entegrasyonu</h3>
                      <p class="card-head-modern__desc">Google OAuth 2.0 kimlik doğrulama ile tek tıkla güvenli giriş.</p>
                    </div>
                  </div>
                  <label class="switch" style="display:flex;align-items:center;gap:8px;cursor:pointer;">
                    <input type="checkbox" name="enabled">
                    <span class="switch__track"></span>
                    <span style="font-size:12px;font-weight:600;">Entegrasyonu etkinleştir</span>
                  </label>
                </div>

                <div class="grid-2col-modern" style="margin-bottom:14px;">
                  <!-- Left: Kurulum Adımları Guide -->
                  <div class="guide-steps-box">
                    <div class="guide-steps-box__head"><i data-i="info"></i>Kurulum Adımları</div>
                    <div class="guide-step-item">
                      <span class="guide-step-num">1</span>
                      <div>Google Cloud Console'a gidin ve yeni bir OAuth 2.0 İstemci Kimliği oluşturun.</div>
                    </div>
                    <div class="guide-step-item">
                      <span class="guide-step-num">2</span>
                      <div>Yetkilendirilmiş yönlendirme URI'si alanına sağdaki Redirect URI'yi yapıştırın.</div>
                    </div>
                    <div class="guide-step-item">
                      <span class="guide-step-num">3</span>
                      <div>Oluşturulan Client ID ve Client Secret bilgilerini sağdaki alanlara girip kaydedin.</div>
                    </div>
                  </div>

                  <!-- Right: Inputs -->
                  <div>
                    <div class="field mb-2">
                      <label class="label">Redirect URI (Kopyalanabilir)</label>
                      <div class="copy-box"><code id="g-redirect"></code><button type="button" class="btn btn--ghost btn--sm" id="g-copy"><i data-i="copy"></i>Kopyala</button></div>
                    </div>

                    <div class="field mb-2">
                      <label class="label" for="g-id">Client ID</label>
                      <div class="input-with-icon">
                        <span class="input-icon-left"><i data-i="user"></i></span>
                        <input class="input mono" id="g-id" name="client_id" placeholder="Google Client ID" spellcheck="false">
                      </div>
                      <p class="field__error" hidden></p>
                    </div>

                    <div class="field mb-3">
                      <label class="label" for="g-secret">Client Secret</label>
                      <div class="input-with-icon">
                        <span class="input-icon-left"><i data-i="lock"></i></span>
                        <input class="input mono" id="g-secret" name="client_secret" type="password" placeholder="Google Client Secret" autocomplete="new-password" spellcheck="false">
                        <div class="input-action-right">
                          <button type="button" class="btn btn--ghost btn--sm" id="g-secret-toggle" style="padding:2px 8px;font-size:11.5px;"><i data-i="eye"></i></button>
                        </div>
                      </div>
                      <span class="hint" id="g-secret-hint"></span>
                      <p class="field__error" hidden></p>
                    </div>

                    <div style="display:flex;justify-content:flex-end;">
                      <button type="submit" class="btn btn--primary"><i data-i="save"></i>Kaydet</button>
                    </div>
                  </div>
                </div>
              </form>

              <!-- 2x2 Grid for Security & AI -->
              <div class="grid-2col-modern mb-3">
                <!-- Card 4 (Left): Yapay Zekâ Sağlayıcısı -->
                <form class="card" id="set-ai" novalidate style="margin-bottom:0;display:flex;flex-direction:column;">
                  <div class="card-head-modern" style="padding-bottom:12px;margin-bottom:14px;">
                    <div class="card-head-modern__left">
                      <div class="card-head-modern__icon"><i data-i="brain"></i></div>
                      <div>
                        <h3 class="card-head-modern__title">Yapay Zekâ Sağlayıcısı</h3>
                        <p class="card-head-modern__desc">Hata analizi ve kod üretimi için AI desteği.</p>
                      </div>
                    </div>
                    <label class="switch" style="display:flex;align-items:center;gap:8px;cursor:pointer;">
                      <input type="checkbox" name="enabled">
                      <span class="switch__track"></span>
                      <span style="font-size:12px;font-weight:600;">Etkinleştir</span>
                    </label>
                  </div>

                  <div class="form-grid" style="flex:1;">
                    <div class="field col-6">
                      <label class="label">Sağlayıcı</label>
                      <select class="input select" id="ai-provider-select">
                        <option value="openai">OpenAI (ChatGPT)</option>
                        <option value="gemini">Google Gemini</option>
                        <option value="claude">Anthropic Claude</option>
                      </select>
                    </div>

                    <div class="field col-6">
                      <label class="label" for="ai-model">Model</label>
                      <select class="input select" id="ai-model" name="model"></select>
                      <p class="field__error" hidden></p>
                    </div>

                    <div class="field col-6">
                      <label class="label" for="ai-key" id="ai-key-title">API Anahtarı</label>
                      <div class="input-with-icon">
                        <span class="input-icon-left"><i data-i="key"></i></span>
                        <input class="input mono" id="ai-key" name="api_key" type="password" autocomplete="new-password" spellcheck="false" placeholder="sk-proj-… / AIzaSy…">
                        <div class="input-action-right">
                          <button type="button" class="btn btn--ghost btn--sm" id="ai-key-toggle-btn" style="padding:2px 8px;font-size:11.5px;"><i data-i="eye"></i><span>Göster</span></button>
                        </div>
                      </div>
                      <span class="hint" id="ai-key-hint" style="margin-top:4px;">Seçilen sağlayıcı üzerinden aldığınız gizli API anahtarı.</span>
                      <p class="field__error" hidden></p>
                    </div>
                  </div>

                  <div class="result" id="ai-result" hidden style="margin-top:12px;"></div>

                  <div class="card__foot" style="margin-top:14px;padding-top:14px;border-top:1px solid var(--border);">
                    <button type="button" class="btn btn--ghost btn--sm" id="ai-remove" hidden>Anahtarı sil</button>
                    <button type="button" class="btn btn--secondary" id="ai-test"><i data-i="plug"></i>Bağlantıyı test et</button>
                    <button type="submit" class="btn btn--primary"><i data-i="save"></i>Kaydet</button>
                  </div>
                </form>

                <!-- Card 5 (Right): Panel Güvenliği -->
                <form class="card" id="set-sec-form" novalidate style="margin-bottom:0;display:flex;flex-direction:column;">
                  <div class="card-head-modern" style="padding-bottom:12px;margin-bottom:14px;">
                    <div class="card-head-modern__left">
                      <div class="card-head-modern__icon"><i data-i="shield"></i></div>
                      <div>
                        <h3 class="card-head-modern__title">Panel Güvenliği</h3>
                        <p class="card-head-modern__desc">Oturum ve erişim kısıtlamaları.</p>
                      </div>
                    </div>
                  </div>

                  <div class="form-grid" style="flex:1;">
                    <div class="field col-3">
                      <label class="label" for="sec-rate-limit">Dakika Başına İstek Limiti</label>
                      <input class="input" type="number" id="sec-rate-limit" name="rate_limit" value="60" min="10" max="600">
                    </div>

                    <div class="field col-3">
                      <label class="label" for="sec-timeout">Oturum Zaman Aşımı</label>
                      <select class="input select" id="sec-timeout" name="session_timeout_min">
                        <option value="15">15 dakika</option>
                        <option value="30" selected>30 dakika</option>
                        <option value="60">60 dakika</option>
                        <option value="240">4 saat</option>
                        <option value="720">12 saat</option>
                      </select>
                    </div>

                    <div class="field col-6">
                      <div class="policy-list">
                        <div class="policy-row" style="padding:6px 0;">
                          <div class="policy-row__left">
                            <div class="policy-row__icon"><i data-i="lock"></i></div>
                            <div class="policy-row__info">
                              <strong>İki adımlı doğrulama (2FA)</strong>
                              <p>Tüm kullanıcılar için zorunlu kıl</p>
                            </div>
                          </div>
                          <label class="switch"><input type="checkbox" name="require_2fa"><span class="switch__track"></span></label>
                        </div>

                        <div class="policy-row" style="padding:6px 0;">
                          <div class="policy-row__left">
                            <div class="policy-row__icon"><i data-i="list"></i></div>
                            <div class="policy-row__info">
                              <strong>Denetim Kayıtları (Audit Log)</strong>
                              <p>Tüm kritik işlemleri veritabanına kaydet</p>
                            </div>
                          </div>
                          <label class="switch"><input type="checkbox" name="audit_log_enabled" checked><span class="switch__track"></span></label>
                        </div>

                        <div class="policy-row" style="padding:6px 0;">
                          <div class="policy-row__left">
                            <div class="policy-row__icon"><i data-i="alert"></i></div>
                            <div class="policy-row__info">
                              <strong>Kritik işlemlerde onay penceresi</strong>
                              <p>Durdurma, silme ve derleme öncesi onay sor</p>
                            </div>
                          </div>
                          <label class="switch"><input type="checkbox" name="confirm_critical" checked><span class="switch__track"></span></label>
                        </div>
                      </div>
                    </div>

                    <div class="field col-6" style="margin-top:6px;">
                      <label class="label">İzin verilen IP adresleri (boşsa tümü serbest · IP: <code id="sec-ip"></code>)</label>
                      <textarea class="input mono" name="ip_allowlist" rows="2" placeholder="Örn: 85.105.0.0/16" spellcheck="false"></textarea>
                    </div>
                  </div>

                  <div class="card__foot" style="margin-top:14px;padding-top:14px;border-top:1px solid var(--border);">
                    <button type="submit" class="btn btn--primary"><i data-i="save"></i>Güvenlik Ayarlarını Kaydet</button>
                  </div>
                </form>

                <!-- Card 6: Yedekleme ve Geri Yükleme -->
                <div class="card" style="margin-bottom:0;display:flex;flex-direction:column;">
                  <div class="card-head-modern" style="padding-bottom:12px;margin-bottom:12px;">
                    <div class="card-head-modern__left">
                      <div class="card-head-modern__icon"><i data-i="database"></i></div>
                      <div>
                        <h3 class="card-head-modern__title">Yedekleme ve Geri Yükleme</h3>
                        <p class="card-head-modern__desc">Oyun ve veritabanı anlık görüntüleri.</p>
                      </div>
                    </div>
                    <button type="button" class="btn btn--primary btn--sm" id="sec-btn-create-backup"><i data-i="plus"></i>Yedek Oluştur</button>
                  </div>

                  <div class="muted sm" style="margin-bottom:12px;display:flex;justify-content:space-between;align-items:center;">
                    <span>Son Başarılı Yedek: <strong id="sec-last-backup-text">2 saat önce</strong></span>
                    <span class="badge" id="sec-backup-count-badge">3 / 10 yedek</span>
                  </div>

                  <div class="table-wrap" style="flex:1;max-height:220px;overflow-y:auto;border:1px solid var(--border);border-radius:8px;">
                    <table class="table table--compact">
                      <thead>
                        <tr>
                          <th>Yedek Adı</th>
                          <th>Boyut</th>
                          <th>Tarih</th>
                          <th class="ta-r">İşlem</th>
                        </tr>
                      </thead>
                      <tbody id="sec-backups-tbody">
                        <tr><td colspan="4" class="muted ta-c">Yedekler yükleniyor…</td></tr>
                      </tbody>
                    </table>
                  </div>
                </div>

                <!-- Card 7: Denetim Kayıtları -->
                <div class="card" style="margin-bottom:0;display:flex;flex-direction:column;">
                  <div class="card-head-modern" style="padding-bottom:12px;margin-bottom:12px;">
                    <div class="card-head-modern__left">
                      <div class="card-head-modern__icon"><i data-i="list"></i></div>
                      <div>
                        <h3 class="card-head-modern__title">Denetim Kayıtları</h3>
                        <p class="card-head-modern__desc">Son yönetici ve sistem hareketleri.</p>
                      </div>
                    </div>
                    <button type="button" class="btn btn--secondary btn--sm" id="sec-btn-export-audit"><i data-i="download"></i>Logları Dışa Aktar</button>
                  </div>

                  <div class="filter-bar-mini">
                    <input class="input" type="text" placeholder="Tarih aralığı…" id="audit-filter-date" style="max-width:120px;">
                    <select class="input select" id="audit-filter-user" style="max-width:130px;">
                      <option value="">Tüm Kullanıcılar</option>
                      <option value="admin">admin</option>
                      <option value="operator">operator</option>
                    </select>
                    <select class="input select" id="audit-filter-action" style="max-width:130px;">
                      <option value="">Tüm İşlemler</option>
                      <option value="login">Giriş</option>
                      <option value="settings">Ayar Güncelleme</option>
                      <option value="start">Başlatma</option>
                    </select>
                    <input class="input" type="search" placeholder="İşlem ara…" id="audit-filter-search" style="flex:1;min-width:100px;">
                  </div>

                  <div class="table-wrap" style="flex:1;max-height:220px;overflow-y:auto;border:1px solid var(--border);border-radius:8px;">
                    <table class="table table--compact">
                      <thead>
                        <tr>
                          <th>Kullanıcı</th>
                          <th>İşlem</th>
                          <th>IP Adresi</th>
                          <th>Zaman</th>
                        </tr>
                      </thead>
                      <tbody id="sec-audit-tbody">
                        <tr><td colspan="4" class="muted ta-c">Kayıtlar yükleniyor…</td></tr>
                      </tbody>
                    </table>
                  </div>
                </div>
              </div>
            </div>

            <!-- ============ 4. SÜRÜM YÖNETİMİ & CANLI GÜNCELLEME ============ -->
            <div class="card" id="set-updates" data-perm="settings.manage">
              <div class="card-head-modern">
                <div class="card-head-modern__left">
                  <div class="card-head-modern__icon"><i data-i="download"></i></div>
                  <div>
                    <h2 class="card-head-modern__title">Sürüm Yönetimi &amp; Canlı Güncelleme</h2>
                    <p class="card-head-modern__desc">GitHub releases tabanlı sürüm denetimi, otomatik yedekleme ve tek tıkla güncelleme.</p>
                  </div>
                </div>
                <span class="badge badge--success" id="upd-status-badge">v<?= Page::e(\M2\Brand::VERSION) ?></span>
              </div>

              <!-- Top 4 Metric Summary Cards -->
              <div class="metric-grid">
                <div class="metric-card">
                  <div class="metric-card__icon"><i data-i="github"></i></div>
                  <div class="metric-card__content">
                    <div class="metric-card__label">GitHub Bağlantısı</div>
                    <div class="metric-card__val" id="upd-metric-conn-val">
                      <span style="display:inline-flex;align-items:center;gap:6px;color:#10b981;">
                        <span style="width:8px;height:8px;border-radius:50%;background:#10b981;display:inline-block;"></span>Bağlı
                      </span>
                    </div>
                    <div class="metric-card__sub" id="upd-metric-conn-sub">api.github.com • Aktif</div>
                  </div>
                </div>

                <div class="metric-card">
                  <div class="metric-card__icon"><i data-i="layers"></i></div>
                  <div class="metric-card__content">
                    <div class="metric-card__label">Mevcut Sürüm</div>
                    <div class="metric-card__val" id="upd-cur-ver">v<?= Page::e(\M2\Brand::VERSION) ?></div>
                    <div class="metric-card__sub" id="upd-cur-sub">Aktif sürüm devrede</div>
                  </div>
                </div>

                <div class="metric-card">
                  <div class="metric-card__icon"><i data-i="download"></i></div>
                  <div class="metric-card__content">
                    <div class="metric-card__label">Sonraki Sürüm</div>
                    <div class="metric-card__val">
                      <span id="upd-latest-ver">v<?= Page::e(\M2\Brand::VERSION) ?></span>
                      <span class="badge badge--success" id="upd-channel-tag">Kararlı</span>
                    </div>
                    <div class="metric-card__sub" id="upd-latest-sub">Sisteminiz güncel</div>
                  </div>
                </div>

                <div class="metric-card">
                  <div class="metric-card__icon"><i data-i="clock"></i></div>
                  <div class="metric-card__content">
                    <div class="metric-card__label">Son Kontrol</div>
                    <div class="metric-card__val" id="upd-last-check-val">Az önce</div>
                    <div class="metric-card__sub" id="upd-last-check-sub">Otomatik (her 6 saatte)</div>
                  </div>
                </div>
              </div>

              <!-- 2 Column Section: GitHub Bağlantısı (Left) & Güncelleme Politikası (Right) -->
              <div class="grid-2col-modern mb-3">
                <!-- Card A: GitHub Bağlantısı -->
                <form class="card" id="upd-settings-form" novalidate style="margin-bottom:0;">
                  <div class="card-head-modern" style="padding-bottom:12px;margin-bottom:14px;">
                    <div class="card-head-modern__left">
                      <div class="card-head-modern__icon"><i data-i="github"></i></div>
                      <div>
                        <h3 class="card-head-modern__title">GitHub bağlantısı</h3>
                        <p class="card-head-modern__desc">Resmi GitHub deposu ve erişim tokenı.</p>
                      </div>
                    </div>
                  </div>

                  <div class="form-grid">
                    <div class="field col-3">
                      <label class="label" for="upd-owner">GitHub Kullanıcı / Organizasyon</label>
                      <div class="input-with-icon">
                        <span class="input-icon-left"><i data-i="user"></i></span>
                        <input class="input mono" id="upd-owner" name="owner" placeholder="cyclonies" value="cyclonies" maxlength="64">
                      </div>
                      <p class="field__error" hidden></p>
                    </div>

                    <div class="field col-3">
                      <label class="label" for="upd-repo">Depo Adı (Repository)</label>
                      <div class="input-with-icon">
                        <span class="input-icon-left"><i data-i="layers"></i></span>
                        <input class="input mono" id="upd-repo" name="repo" placeholder="metin2-kontrol-paneli" value="metin2-kontrol-paneli" maxlength="64">
                      </div>
                      <p class="field__error" hidden></p>
                    </div>

                    <div class="field col-6">
                      <label class="label" for="upd-channel">Güncelleme Kanalı</label>
                      <select class="input select" id="upd-channel" name="channel">
                        <option value="stable" selected>Kararlı (Stable) — Üretim ortamları için önerilen</option>
                        <option value="beta">Beta — Yeni özellikleri erkenden deneyin</option>
                        <option value="nightly">Geliştirici (Nightly) — Günlük test sürümleri</option>
                      </select>
                      <p class="field__error" hidden></p>
                    </div>

                    <div class="field col-6">
                      <label class="label" for="upd-token">Kişisel Erişim Tokenı (GitHub PAT)</label>
                      <div class="input-with-icon">
                        <span class="input-icon-left"><i data-i="key"></i></span>
                        <input class="input mono" id="upd-token" name="token" type="password" autocomplete="new-password" spellcheck="false" placeholder="ghp_••••••••••••••••••••••••••••••••••••">
                        <div class="input-action-right">
                          <button type="button" class="btn btn--ghost btn--sm" id="upd-token-toggle-btn" style="padding:2px 8px;font-size:11.5px;"><i data-i="eye"></i><span>Göster</span></button>
                        </div>
                      </div>
                      <span class="hint" id="upd-token-hint" style="margin-top:4px;">Gizli depolar için 'repo' yetkili Personal Access Token gerekir. Açık depolarda boş bırakılabilir.</span>
                      <p class="field__error" hidden></p>
                    </div>
                  </div>

                  <div class="card__foot" style="margin-top:14px;padding-top:14px;border-top:1px solid var(--border);display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;">
                    <button type="button" class="btn btn--secondary" id="upd-btn-test-conn"><i data-i="plug"></i>Bağlantıyı test et</button>
                    <button type="submit" class="btn btn--primary" id="upd-btn-save"><i data-i="save"></i>Ayarları kaydet</button>
                  </div>
                  <div id="upd-test-result" class="result" hidden style="margin-top:12px;"></div>
                </form>

                <!-- Card B: Güncelleme Politikası (FERAH VE GENİŞ DÜZEN) -->
                <div class="card" style="margin-bottom:0;display:flex;flex-direction:column;">
                  <div class="card-head-modern" style="padding-bottom:12px;margin-bottom:14px;">
                    <div class="card-head-modern__left">
                      <div class="card-head-modern__icon"><i data-i="shield"></i></div>
                      <div>
                        <h3 class="card-head-modern__title">Güncelleme politikası</h3>
                        <p class="card-head-modern__desc">Otomasyon ve güvenlik onayları.</p>
                      </div>
                    </div>
                  </div>

                  <!-- Full Width Policy Rows - Ferah ve Sıkışıklık Giderilmiş Yerleşim -->
                  <div class="policy-list" style="margin-bottom:16px;">
                    <div class="policy-row">
                      <div class="policy-row__left">
                        <div class="policy-row__icon"><i data-i="refresh"></i></div>
                        <div class="policy-row__info">
                          <strong>Otomatik kontrol</strong>
                          <p>Yeni sürümleri arka planda periyodik denetle</p>
                        </div>
                      </div>
                      <label class="switch"><input type="checkbox" id="upd-auto-check" name="auto_check" value="1" checked><span class="switch__track"></span></label>
                    </div>

                    <div class="policy-row">
                      <div class="policy-row__left">
                        <div class="policy-row__icon"><i data-i="download"></i></div>
                        <div class="policy-row__info">
                          <strong>Otomatik kurulum</strong>
                          <p>Yeni sürüm geldiğinde onay beklemeden kur</p>
                        </div>
                      </div>
                      <label class="switch"><input type="checkbox" id="upd-auto-install" name="auto_install"><span class="switch__track"></span></label>
                    </div>

                    <div class="policy-row">
                      <div class="policy-row__left">
                        <div class="policy-row__icon"><i data-i="lock"></i></div>
                        <div class="policy-row__info">
                          <strong>Yönetici onayı şartı</strong>
                          <p>Güncelleme öncesi süper yönetici parolasını sor</p>
                        </div>
                      </div>
                      <label class="switch"><input type="checkbox" id="upd-admin-confirm" name="admin_confirm" checked><span class="switch__track"></span></label>
                    </div>

                    <div class="policy-row">
                      <div class="policy-row__left">
                        <div class="policy-row__icon"><i data-i="clock"></i></div>
                        <div class="policy-row__info">
                          <strong>Kontrol sıklığı</strong>
                          <p>Sürümler ne sıklıkla denetlensin?</p>
                        </div>
                      </div>
                      <select class="input input--sm select" id="upd-check-interval" style="width:160px;min-width:140px;">
                        <option value="1">Her saat</option>
                        <option value="6" selected>Her 6 saatte bir</option>
                        <option value="24">Günde bir kez</option>
                        <option value="168">Haftada bir kez</option>
                      </select>
                    </div>
                  </div>

                  <!-- Right Info Callout: Ferah, tam genişlikte alt bilgi alanı -->
                  <div class="info-callout" style="margin-top:auto;">
                    <div class="info-callout__head"><i data-i="info"></i>Önemli</div>
                    <div class="info-callout__desc">Güncelleme motoru güvenliği:</div>
                    <ul class="info-callout__list">
                      <li>İşlem öncesi tam kod ve veritabanı yedeği otomatik alınır.</li>
                      <li>Her güncelleme paketi SHA-256 imzasıyla doğrulanır.</li>
                      <li>Kurulum başarısız olursa sistem otomatik geri yüklenir.</li>
                      <li>Kullanıcı verileri ve özel yapılandırmalar korunur.</li>
                    </ul>
                  </div>
                </div>
              </div>

              <!-- Card C: Sürüm ve Dağıtım (Full-Width, 3 Columns) -->
              <div class="card" style="margin-bottom:16px;">
                <div class="card-head-modern" style="padding-bottom:12px;margin-bottom:14px;">
                  <div class="card-head-modern__left">
                    <div class="card-head-modern__icon"><i data-i="package"></i></div>
                    <div>
                      <h3 class="card-head-modern__title">Sürüm ve dağıtım</h3>
                      <p class="card-head-modern__desc">Aktif sürüm ve dağıtım durumu.</p>
                    </div>
                  </div>
                  <div style="display:flex;align-items:center;gap:8px;">
                    <button type="button" class="btn btn--secondary btn--sm" id="upd-btn-check-now"><i data-i="refresh"></i>Sürümleri Denetle</button>
                    <button type="button" class="btn btn--ghost btn--sm" id="upd-btn-diff" hidden><i data-i="file-text"></i>Değişiklikleri Gör</button>
                  </div>
                </div>

                <div class="release-dist-grid">
                  <!-- Col 1: Current Release Details -->
                  <div style="background:var(--surface-2);border:1px solid var(--border);border-radius:10px;padding:16px;">
                    <div style="font-size:12px;color:var(--muted);margin-bottom:4px;">Yüklü Sürüm Bilgisi</div>
                    <div style="display:flex;align-items:baseline;gap:8px;margin-bottom:8px;">
                      <strong style="font-size:22px;color:var(--text);font-family:var(--mono);" id="upd-detail-ver">v<?= Page::e(\M2\Brand::VERSION) ?></strong>
                      <span class="badge badge--success">Kararlı</span>
                    </div>
                    <div class="muted sm" style="line-height:1.6;">
                      <div>Yayınlanma: <strong id="upd-detail-date"><?= date('d/m/Y') ?></strong></div>
                      <div>Paket İmzası: <code class="mono" style="font-size:11px;" id="upd-detail-sha">Doğrulandı (sha256)</code></div>
                      <div>Kaynak: <span id="upd-detail-source">GitHub Releases</span></div>
                    </div>
                  </div>

                  <!-- Col 2: Pipeline Steps -->
                  <div style="background:var(--surface-2);border:1px solid var(--border);border-radius:10px;padding:16px;">
                    <div style="font-size:12px;color:var(--muted);margin-bottom:10px;">Otomatik Güncelleme Adımları</div>
                    <div class="process-steps">
                      <div class="process-step">
                        <span class="process-step-num done" id="step-1-num"><i data-i="check"></i></span>
                        <div class="process-step-text"><strong>1. Otomatik Yedekleme</strong><small>Kod ve veritabanı yedeği</small></div>
                      </div>
                      <div class="process-step">
                        <span class="process-step-num done" id="step-2-num"><i data-i="check"></i></span>
                        <div class="process-step-text"><strong>2. SHA-256 Doğrulama</strong><small>Paket bütünlük kontrolü</small></div>
                      </div>
                      <div class="process-step">
                        <span class="process-step-num done" id="step-3-num"><i data-i="check"></i></span>
                        <div class="process-step-text"><strong>3. Atomik Dosya Güncellemesi</strong><small>Kesintisiz dosya yerleşimi</small></div>
                      </div>
                      <div class="process-step">
                        <span class="process-step-num done" id="step-4-num"><i data-i="check"></i></span>
                        <div class="process-step-text"><strong>4. Veritabanı Geçişi</strong><small>Migration ve cache temizliği</small></div>
                      </div>
                    </div>
                  </div>

                  <!-- Col 3: Actions & Rollback -->
                  <div style="background:var(--surface-2);border:1px solid var(--border);border-radius:10px;padding:16px;display:flex;flex-direction:column;justify-content:space-between;">
                    <div>
                      <div style="font-size:12px;color:var(--muted);margin-bottom:4px;">Güncelleme Durumu</div>
                      <div id="upd-action-status-text" style="font-size:14px;font-weight:600;color:var(--text);margin-bottom:10px;">
                        Sisteminiz en son sürüme sahip.
                      </div>
                      <p class="muted sm" id="upd-action-status-desc" style="line-height:1.5;">
                        Tüm modüller kararlı kanaldaki son sürümle senkronize çalışıyor.
                      </p>
                    </div>

                    <div style="display:flex;flex-direction:column;gap:8px;margin-top:14px;">
                      <button type="button" class="btn btn--primary" id="upd-btn-install" disabled style="width:100%;"><i data-i="download"></i>Güncellemeyi Şimdi Kur</button>
                      <button type="button" class="btn btn--ghost btn--sm" id="upd-btn-rollback" style="width:100%;color:var(--muted);"><i data-i="rotate-ccw"></i>Önceki Sürüme Geri Dön</button>
                    </div>
                  </div>
                </div>
              </div>

              <!-- Modals for Updates -->
              <div class="modal-overlay" id="upd-diff-modal" hidden>
                <div class="modal modal--lg" role="dialog" aria-modal="true">
                  <div class="modal__head">
                    <h3 id="upd-diff-title">Sürüm Değişiklikleri (Changelog)</h3>
                    <button type="button" class="btn-icon" data-modal-close aria-label="Kapat"><i data-i="x"></i></button>
                  </div>
                  <div class="modal__body" id="upd-diff-content" style="max-height:60vh;overflow-y:auto;font-size:13px;line-height:1.6;">
                    Yükleniyor…
                  </div>
                </div>
              </div>

              <div class="modal-overlay" id="upd-confirm-modal" hidden>
                <div class="modal modal--sm" role="dialog" aria-modal="true">
                  <div class="modal__head">
                    <h3>Yönetici Onayı Gerekli</h3>
                    <button type="button" class="btn-icon" data-modal-close aria-label="Kapat"><i data-i="x"></i></button>
                  </div>
                  <div class="modal__body">
                    <p style="font-size:13px;margin-bottom:12px;">Güncelleme işlemini başlatmak için lütfen yönetici parolanızı onaylayın.</p>
                    <div class="field">
                      <label class="label" for="upd-admin-pass">Yönetici Parolası</label>
                      <input class="input" type="password" id="upd-admin-pass" placeholder="••••••••" autocomplete="current-password">
                    </div>
                  </div>
                  <div class="modal__foot">
                    <button type="button" class="btn btn--ghost" data-modal-close>İptal</button>
                    <button type="button" class="btn btn--primary" id="upd-confirm-submit">Güncellemeyi Başlat</button>
                  </div>
                </div>
              </div>
            </div>

            <!-- ============ 5. GÖRÜNÜM ============ -->
            <div class="card" id="set-look">
              <div class="card-head-modern" style="padding-bottom:12px;margin-bottom:14px;">
                <div class="card-head-modern__left">
                  <div class="card-head-modern__icon"><i data-i="monitor"></i></div>
                  <div>
                    <h3 class="card-head-modern__title">Görünüm</h3>
                    <p class="card-head-modern__desc">Arayüz tema ve renk tercihleri.</p>
                  </div>
                </div>
              </div>

              <div class="theme-grid-v2" role="radiogroup" aria-label="Tema Seçimi">
                <!-- Açık -->
                <label class="theme-card-v2" id="theme-card-light">
                  <div class="theme-card-v2__preview">
                    <div class="tp-tile-light">
                      <div class="tp-s"></div>
                      <div class="tp-m"><div class="tp-b acc"></div><div class="tp-b"></div><div class="tp-b"></div></div>
                    </div>
                  </div>
                  <div class="theme-card-v2__info">
                    <strong>Açık</strong>
                    <p>Gündüz kullanımı için aydınlık tema</p>
                  </div>
                  <input type="radio" name="theme" value="light">
                </label>

                <!-- Koyu -->
                <label class="theme-card-v2" id="theme-card-dark">
                  <div class="theme-card-v2__preview">
                    <div class="tp-tile-dark">
                      <div class="tp-s"></div>
                      <div class="tp-m"><div class="tp-b acc"></div><div class="tp-b"></div><div class="tp-b"></div></div>
                    </div>
                  </div>
                  <div class="theme-card-v2__info">
                    <strong>Koyu</strong>
                    <p>Göz yormayan koyu renk paleti</p>
                  </div>
                  <input type="radio" name="theme" value="dark">
                </label>

                <!-- Sistem -->
                <label class="theme-card-v2" id="theme-card-system">
                  <div class="theme-card-v2__preview">
                    <div class="tp-tile-sys">
                      <div class="tp-half-l"></div>
                      <div class="tp-half-d"></div>
                    </div>
                  </div>
                  <div class="theme-card-v2__info">
                    <strong>Sistem</strong>
                    <p>İşletim sistemi temasına otomatik uyar</p>
                  </div>
                  <input type="radio" name="theme" value="system">
                </label>
              </div>
            </div>
          </div>
        </div>
      </section>

    </main>
    <footer class="app-footer" data-brand-footer><?= Page::credits() ?><span class="app-footer__ver">v<?= $e(M2\Brand::VERSION) ?></span></footer>
  </div>
</div>

<!-- ================= Overlays ================= -->
<div class="menu" id="menu" role="menu" hidden></div>

<div class="modal-overlay palette-overlay" id="palette" hidden>
  <div class="palette" role="dialog" aria-modal="true" aria-label="Komut paleti">
    <div class="palette__search">
      <i data-i="search"></i>
      <input id="palette-input" placeholder="Sayfa veya komut ara…" autocomplete="off" spellcheck="false" role="combobox" aria-controls="palette-list" aria-expanded="true">
      <kbd>Esc</kbd>
    </div>
    <div class="palette__list" id="palette-list" role="listbox"></div>
    <div class="palette__foot"><span><kbd>↑</kbd><kbd>↓</kbd> gezin</span><span><kbd>↵</kbd> çalıştır</span><span><kbd>Esc</kbd> kapat</span></div>
  </div>
</div>

<div class="modal-overlay" id="editor" hidden>
  <div class="modal modal--editor" role="dialog" aria-modal="true" aria-labelledby="ed-title">
    <div class="editor__head">
      <div class="editor__file">
        <span id="ed-icon"></span>
        <div><strong id="ed-title"></strong><small id="ed-path"></small></div>
        <span class="badge badge--warning" id="ed-dirty" hidden>Kaydedilmedi</span>
      </div>
      <div class="editor__tools">
        <select class="input input--sm select" id="ed-tab-size" title="TAB Genişliği" aria-label="TAB Genişliği">
          <option value="4">TAB: 4</option>
          <option value="2">TAB: 2</option>
          <option value="8">TAB: 8</option>
        </select>
        <button type="button" class="btn btn--secondary btn--sm" id="ed-ws-toggle" title="Boşluk ve TAB Karakterlerini Göster (Notepad++ Stili)">
          <i data-i="eye"></i><span class="hide-sm">Karakterleri Göster</span>
        </button>
        <select class="input input--sm select" id="ed-encoding" title="Karakter kodlaması" aria-label="Karakter kodlaması">
          <option value="utf-8">UTF-8</option>
          <option value="windows-1254">Türkçe (Windows-1254)</option>
          <option value="cp949">Korece (CP949)</option>
          <option value="iso-8859-9">ISO-8859-9</option>
        </select>
        <button type="button" class="btn btn--secondary btn--sm" id="ed-history" title="Bu dosyanın önceki sürümleri"><i data-i="history"></i><span class="hide-sm">Geçmiş</span></button>
        <button class="btn btn--secondary btn--sm" id="ed-close">Kapat</button>
        <button class="btn btn--primary btn--sm" id="ed-save" data-perm="files.write"><i data-i="save"></i>Kaydet<kbd class="hide-sm">Ctrl S</kbd></button>
      </div>
    </div>
    <div class="editor__body">
      <pre class="editor__gutter" id="ed-gutter" aria-hidden="true"></pre>
      <div class="editor__code-wrap">
        <pre class="editor__hl" id="ed-hl" aria-hidden="true"><code id="ed-code"></code></pre>
        <textarea class="editor__text" id="ed-text" spellcheck="false" wrap="off" autocapitalize="off" autocorrect="off" aria-label="Dosya içeriği"></textarea>
      </div>
    </div>
    <div class="editor__foot"><span id="ed-lang"></span><span id="ed-tab-info"></span><span id="ed-pos"></span><span id="ed-enc"></span><span id="ed-eol"></span><span id="ed-size"></span></div>
  </div>
</div>

<div class="modal-overlay" id="fh-modal" hidden>
  <div class="modal modal--output" role="dialog" aria-modal="true" aria-labelledby="fh-title">
    <div class="modal__body">
      <h3 class="modal__title" id="fh-title">Dosya geçmişi</h3>
      <p class="modal__text" id="fh-sub">Panelden yapılan her kaydetmede dosyanın eski hâli saklanır.</p>
      <div id="fh-list"></div>
      <pre class="output" id="fh-preview" hidden></pre>
    </div>
    <div class="modal__foot">
      <span class="grow"></span>
      <button class="btn btn--secondary" id="fh-close">Kapat</button>
    </div>
  </div>
</div>

<div class="modal-overlay" id="output-modal" hidden>
  <div class="modal modal--output" role="dialog" aria-modal="true" aria-labelledby="out-title">
    <div class="modal__body">
      <h3 class="modal__title" id="out-title">Çıktı</h3>
      <p class="modal__text" id="out-sub"></p>
      <pre class="output" id="out-text"></pre>
    </div>
    <div class="modal__foot">
      <button class="btn btn--ghost" id="out-refresh" hidden><i data-i="refresh"></i>Yenile</button>
      <span class="grow"></span>
      <button class="btn btn--secondary" id="out-copy"><i data-i="copy"></i>Kopyala</button>
      <button class="btn btn--primary" data-close-output>Kapat</button>
    </div>
  </div>
</div>

<div class="modal-overlay" id="user-modal" hidden>
  <form class="modal" id="user-form" role="dialog" aria-modal="true" aria-labelledby="um-title" novalidate>
    <div class="modal__body">
      <h3 class="modal__title" id="um-title">Kullanıcı ekle</h3>
      <p class="modal__text" id="um-sub">Yeni kullanıcı, verdiğiniz rolün yetkileriyle panele girebilir.</p>
      <div class="form-grid">
        <div class="field col-3"><label class="label" for="um-name">Ad soyad</label><input class="input" id="um-name" name="display_name" maxlength="60"><p class="field__error" hidden></p></div>
        <div class="field col-3"><label class="label" for="um-username">Kullanıcı adı</label><input class="input mono" id="um-username" name="username" maxlength="32" autocapitalize="off" spellcheck="false"><p class="field__error" hidden></p></div>
        <div class="field col-6"><label class="label" for="um-email">E-posta <span class="muted">(Google ile giriş için)</span></label><input class="input" id="um-email" name="email" type="email" maxlength="190"><p class="field__error" hidden></p></div>
        <div class="field col-6"><span class="label">Rol</span>
          <div class="role-cards" id="um-roles">
            <label class="role-card"><input type="radio" name="role" value="viewer"><span><strong>İzleyici</strong><small>Sadece görüntüler</small></span></label>
            <label class="role-card"><input type="radio" name="role" value="operator" checked><span><strong>Operatör</strong><small>Sunucuyu yönetir</small></span></label>
            <label class="role-card"><input type="radio" name="role" value="admin"><span><strong>Yönetici</strong><small>Tam yetki</small></span></label>
          </div>
          <p class="field__error" hidden></p>
        </div>
        <div class="field col-6" id="um-pass-block">
          <span class="label">Şifre</span>
          <div class="seg" id="um-pass-mode">
            <button type="button" data-pm="generate" class="is-active"><i data-i="zap"></i>Geçici şifre üret</button>
            <button type="button" data-pm="manual"><i data-i="lock"></i>Kendim belirleyeyim</button>
            <button type="button" data-pm="google"><i data-i="globe"></i>Sadece Google</button>
          </div>
          <span class="hint" id="um-pass-hint">Kullanıcı ilk girişte şifresini değiştirmek zorunda olur.</span>
        </div>
        <div class="field col-6" id="um-pass-field" hidden>
          <label class="label" for="um-pass">Şifre</label>
          <div class="input-wrap">
            <input class="input" id="um-pass" name="password" type="password" autocomplete="new-password">
            <button type="button" class="icon-btn icon-btn--sm input-wrap__btn" data-toggle-pass="um-pass" aria-label="Şifreyi göster"><i data-i="eye"></i></button>
          </div>
          <p class="field__error" hidden></p>
        </div>
        <label class="checkbox col-6" id="um-active-wrap" hidden><input type="checkbox" class="check" id="um-active" checked><span>Hesap etkin (kapalıysa giriş yapamaz, açık oturumları kapanır)</span></label>
      </div>
    </div>
    <div class="modal__foot">
      <button type="button" class="btn btn--secondary" data-close-user>Vazgeç</button>
      <button type="submit" class="btn btn--primary"><i data-i="save"></i><span id="um-submit">Kullanıcıyı oluştur</span></button>
    </div>
  </form>
</div>

<div class="modal-overlay" id="cmd-modal" hidden>
  <form class="modal" id="cmd-form" role="dialog" aria-modal="true" aria-labelledby="cm-title" novalidate>
    <div class="modal__body">
      <h3 class="modal__title" id="cm-title">Yeni komut</h3>
      <p class="modal__text">Sık kullandığınız komutları kaydedin. Tek tıkla terminale yazılsın.</p>
      <div class="form-stack">
        <div class="field"><label class="label" for="cm-name">Başlık</label><input class="input" id="cm-name" name="title" maxlength="60" placeholder="ör. Kanal 1’i yeniden başlat" autocomplete="off"><p class="field__error" hidden></p></div>
        <div class="field">
          <label class="label" for="cm-cmd">Komut</label>
          <textarea class="input mono" id="cm-cmd" name="cmd" rows="3" spellcheck="false" placeholder="cd {{kanal}} && ./{{@game}} &"></textarea>
          <div class="chips" id="cm-tokens" aria-label="Yol etiketi ekle">
            <span class="hint">Ekle:</span>
            <button type="button" class="chip" data-tok="{{@root}}">@root</button>
            <button type="button" class="chip" data-tok="{{@srv}}">@srv</button>
            <button type="button" class="chip" data-tok="{{@quest}}">@quest</button>
            <button type="button" class="chip" data-tok="{{@conf}}">@conf</button>
            <button type="button" class="chip" data-tok="{{@backup}}">@backup</button>
            <button type="button" class="chip" data-tok="{{kanal}}">kanal seç</button>
            <button type="button" class="chip" data-tok="{{@start}}">@start</button>
            <button type="button" class="chip" data-tok="{{@stop}}">@stop</button>
          </div>
          <span class="hint"><code>@</code> ile başlayan yol etiketleri Ayarlar → Dizin yapısı’ndan otomatik dolar. Kendi değişkeniniz için <code>{{ad}}</code> veya <code>{{ad:değer}}</code> yazın; komut seçildiğinde sorulur.</span>
          <div class="cm-vars" id="cm-vars" hidden></div>
          <p class="field__error" hidden></p>
        </div>
        <div class="field"><label class="label" for="cm-cat">Kategori</label><input class="input" id="cm-cat" name="cat" list="cm-cats" maxlength="40" placeholder="Genel" autocomplete="off"><datalist id="cm-cats"></datalist><p class="field__error" hidden></p></div>
        <div class="field"><label class="label" for="cm-desc">Açıklama <span class="muted">(isteğe bağlı)</span></label><input class="input" id="cm-desc" name="desc" maxlength="140" autocomplete="off"><p class="field__error" hidden></p></div>
        <label class="checkbox"><input type="checkbox" class="check" id="cm-danger"><span>Kritik komut: çalıştırmadan önce onay iste</span></label>
      </div>
    </div>
    <div class="modal__foot">
      <button type="button" class="btn btn--secondary" data-cm-cancel>Vazgeç</button>
      <button type="submit" class="btn btn--primary"><i data-i="save"></i>Kaydet</button>
    </div>
  </form>
</div>

<!-- Shown when the user must change the password or set up 2FA before using the panel -->
<div class="modal-overlay gate" id="gate" hidden>
  <div class="modal modal--gate" role="dialog" aria-modal="true" aria-labelledby="gate-title">
    <div class="modal__body">
      <div class="dlg-icon dlg-icon--primary"><i data-i="shield"></i></div>
      <h3 class="modal__title" id="gate-title"></h3>
      <p class="modal__text" id="gate-text"></p>
      <div id="gate-body"></div>
    </div>
    <div class="modal__foot"><button class="btn btn--ghost" data-logout><i data-i="logout"></i>Çıkış yap</button></div>
  </div>
</div>

<script src="<?= Page::asset('assets/vendor/xterm.js') ?>"></script>
<script src="<?= Page::asset('assets/vendor/xterm-addon-fit.js') ?>"></script>
<script src="<?= Page::asset('assets/vendor/qrcode.js') ?>"></script>
<script src="<?= Page::asset('assets/js/core.js') ?>"></script>
<script src="<?= Page::asset('assets/js/api.js') ?>"></script>
<script src="<?= Page::asset('assets/js/commands.js') ?>"></script>
<script src="<?= Page::asset('assets/js/panel.js') ?>"></script>
</body>
</html>
