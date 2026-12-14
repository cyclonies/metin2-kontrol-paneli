/*!
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
/* panel (talks to the PHP API in api/) */
'use strict';

const APP_NAME = document.querySelector('meta[name="application-name"]')?.content || 'Panel';

document.addEventListener('DOMContentLoaded', async () => {
  const app = $('#app');
  const wait = ms => new Promise(r => setTimeout(r, ms));
  const store = {
    get(k, d) { try { const v = localStorage.getItem(k); return v === null ? d : JSON.parse(v); } catch { return d; } },
    set(k, v) { try { localStorage.setItem(k, JSON.stringify(v)); } catch { /* private mode */ } },
  };

  let ME = null;        // signed-in user (session.user)
  let SERVER = null;    // server view: name, configured, profile, tokens, cores, connection
  let STATUS = null;    // last /status result
  const can = p => !!ME && ME.perms.includes(p);

  Api.onUnauthenticated = () => { location.href = M2URL.home + '?expired=1'; };

  /** Standard error toast; returns true when the error was shown. */
  function fail(err, title) {
    if (!err) return false;
    if (err.name === 'AbortError') return true;
    if (err.code === 'restricted' && err.extra?.restriction) { openGate(err.extra.restriction); return true; }
    toast(err.message || 'İşlem başarısız.', { type: 'danger', title: title || undefined, timeout: 6500 });
    return true;
  }

  /* =====================================================================
     Overlays, menus, output viewer
     ===================================================================== */
  function openOverlay(el) {
    clearTimeout(el._t);
    el.hidden = false;
    void el.offsetWidth;
    el.classList.add('is-open');
  }
  function closeOverlay(el) {
    el.classList.remove('is-open');
    el._t = setTimeout(() => { el.hidden = true; }, 180);
  }

  const menu = $('#menu');
  let menuAnchor = null;
  function openMenu(anchor, items, { header = '', cls = '' } = {}) {
    if (menuAnchor === anchor && !menu.hidden) { closeMenu(); return; }
    closeMenu();
    menuAnchor = anchor;
    menu.className = 'menu' + (cls ? ' ' + cls : '');
    menu.innerHTML = header + items.filter(Boolean).map((it, i) => it === '-'
      ? '<div class="menu__sep" role="separator"></div>'
      : `<button class="menu__item${it.danger ? ' is-danger' : ''}" role="menuitem" data-idx="${i}">${icon(it.icon)}<span>${esc(it.label)}</span>${it.kbd ? `<kbd>${it.kbd}</kbd>` : ''}</button>`
    ).join('');
    menu._items = items.filter(Boolean);
    menu.hidden = false;
    const r = anchor.getBoundingClientRect();
    const mw = menu.offsetWidth, mh = menu.offsetHeight;
    const left = Math.max(8, Math.min(r.right - mw, innerWidth - mw - 8));
    let top = r.bottom + 6;
    if (top + mh > innerHeight - 8) top = Math.max(8, r.top - mh - 6);
    menu.style.left = left + 'px';
    menu.style.top = top + 'px';
    anchor.setAttribute('aria-expanded', 'true');
  }
  function closeMenu() {
    if (menu.hidden) return;
    menu.hidden = true;
    menuAnchor && menuAnchor.setAttribute('aria-expanded', 'false');
    menuAnchor = null;
  }
  menu.addEventListener('click', e => {
    const b = e.target.closest('[data-idx]');
    if (!b) return;
    const it = menu._items[+b.dataset.idx];
    closeMenu();
    it && it.run && it.run();
  });
  document.addEventListener('mousedown', e => {
    if (!menu.hidden && !menu.contains(e.target) && !(menuAnchor && menuAnchor.contains(e.target))) closeMenu();
  });
  window.addEventListener('resize', closeMenu);
  window.addEventListener('scroll', e => { if (!menu.contains(e.target)) closeMenu(); }, true);

  function toastAction(message, { title, type = 'info', action, onAction, timeout = 8000 }) {
    const t = toast(message, { title, type, timeout });
    if (action) {
      const b = document.createElement('button');
      b.className = 'link sm toast__action';
      b.textContent = action;
      b.addEventListener('click', () => { t.close(); onAction(); });
      $('.toast__body', t.el).appendChild(b);
    }
    return t;
  }

  const outModal = $('#output-modal');
  let outJob = null;

  function ansiToHtml(str) {
    if (!str) return '';
    let text = esc(str);
    const colors = {
      30: '#6b7280', 31: '#ef4444', 32: '#22c55e', 33: '#eab308',
      34: '#3b82f6', 35: '#d946ef', 36: '#06b6d4', 37: '#f3f4f6',
      90: '#9ca3af', 91: '#f87171', 92: '#4ade80', 93: '#fde047',
      94: '#60a5fa', 95: '#f472b6', 96: '#22d3ee', 97: '#ffffff'
    };
    let curFg = null, bold = false, underline = false, openSpan = false;
    const re = /(?:\x1b|\u001b|←|\\033|\\e)\[([0-9;]*)m/g;
    let out = '', lastIdx = 0, match;
    while ((match = re.exec(text)) !== null) {
      out += text.slice(lastIdx, match.index);
      lastIdx = re.lastIndex;
      const codes = match[1] ? match[1].split(';').map(x => parseInt(x, 10)) : [0];
      for (const code of codes) {
        if (code === 0) { curFg = null; bold = false; underline = false; }
        else if (code === 1) { bold = true; }
        else if (code === 4) { underline = true; }
        else if (colors[code]) { curFg = colors[code]; }
      }
      if (openSpan) { out += '</span>'; openSpan = false; }
      if (curFg || bold || underline) {
        const styles = [];
        if (curFg) styles.push('color:' + curFg);
        if (bold) styles.push('font-weight:700');
        if (underline) styles.push('text-decoration:underline');
        out += '<span style="' + styles.join(';') + '">';
        openSpan = true;
      }
    }
    out += text.slice(lastIdx);
    if (openSpan) out += '</span>';
    return out.replace(/(?:\x1b|\u001b|←|\\033|\\e)\[[0-9;]*[A-Za-z]/g, '');
  }

  function renderOutput(raw) {
    const pre = $('#out-text');
    if (!raw) {
      pre.textContent = '';
      return;
    }
    pre.innerHTML = ansiToHtml(raw);
  }

  async function showOutput(title, text, { sub = '', job = null } = {}) {
    outJob = job;
    $('#out-title').textContent = title;
    $('#out-sub').textContent = sub;
    $('#out-sub').hidden = !sub;
    renderOutput(text ?? '');
    $('#out-refresh').hidden = !job;
    openOverlay(outModal);
    if (job) await refreshJob();
  }
  async function refreshJob() {
    if (!outJob) return;
    const pre = $('#out-text');
    try {
      const r = await Api.get('control/job', { job: outJob });
      renderOutput(r.output || '(henüz çıktı yok)');
      pre.scrollTop = pre.scrollHeight;
    } catch (e) { pre.textContent = e.message; }
  }
  $('#out-refresh').addEventListener('click', e => withLoading(e.currentTarget, async () => {
    await refreshJob();
    toast('Çıktı yenilendi.', { type: 'success', timeout: 2000 });
  }));
  $('#out-copy').addEventListener('click', () => copyText($('#out-text').innerText || $('#out-text').textContent, 'Çıktı panoya kopyalandı'));
  $$('[data-close-output]').forEach(b => b.addEventListener('click', () => closeOverlay(outModal)));
  outModal.addEventListener('mousedown', e => { if (e.target === outModal) closeOverlay(outModal); });

  function copyText(text, msg = 'Panoya kopyalandı') {
    const done = () => toast(msg, { type: 'success' });
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(done, () => fallbackCopy(text) && done());
    } else if (fallbackCopy(text)) {
      done();
    } else {
      toast(text, { title: 'Kopyalanamadı, elle seçin' });
    }
  }
  function fallbackCopy(text) {
    const ta = document.createElement('textarea');
    ta.value = text;
    ta.style.cssText = 'position:fixed;left:-9999px;top:0';
    document.body.appendChild(ta);
    ta.select();
    let ok = false;
    try { ok = document.execCommand('copy'); } catch { ok = false; }
    ta.remove();
    return ok;
  }
  function downloadText(name, text) {
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob([text], { type: 'text/plain;charset=utf-8' }));
    a.download = name;
    a.click();
    setTimeout(() => URL.revokeObjectURL(a.href), 1000);
  }

  /* =====================================================================
     Permissions & user chrome
     ===================================================================== */
  function applyPerms() {
    $$('[data-perm]').forEach(el => { el.hidden = !can(el.dataset.perm); });
    $$('[data-perm-not]').forEach(el => { el.hidden = can(el.dataset.permNot); });
  }

  function renderMe() {
    $('#chip-avatar').innerHTML = avatarHTML(ME);
    $('#top-avatar').innerHTML = avatarHTML(ME);
    $('#chip-name').textContent = ME.display_name;
    $('#chip-role').textContent = ME.role_label;
  }

  async function logout() {
    try { await Api.post('auth/logout', {}); } catch { /* session may already be gone */ }
    location.href = M2URL.home + '?logout=1';
  }
  $$('[data-logout]').forEach(b => b.addEventListener('click', e => { e.preventDefault(); logout(); }));

  /* =====================================================================
     Navigation
     ===================================================================== */
  const VIEWS = {
    dashboard: { title: 'Genel Bakış', perm: 'dashboard' },
    files: { title: 'Dosya Yöneticisi', perm: 'files.read' },
    terminal: { title: 'Terminal', perm: 'terminal' },
    logs: { title: 'Loglar', perm: 'logs.read' },
    build: { title: 'Derleme', perm: 'build' },
    packages: { title: 'Paketler', perm: 'build' },
    crashes: { title: 'Syserr & Çökme Merkezi', perm: 'logs.read' },
    backups: { title: 'Yedek Yöneticisi', perm: 'settings.manage' },
    quests: { title: 'Quest Derleyici', perm: 'files.write' },
    performance: { title: 'Performans & Bellek', perm: 'dashboard' },
    proto: { title: 'Proto Denetimi', perm: 'files.read' },
    diff: { title: 'Dosya Karşılaştırıcı', perm: 'files.read' },
    autopack: { title: 'OtoPack Dağıtımı', perm: 'settings.manage' },
    protection: { title: 'Koruma ve Güvenlik İzleme', perm: 'protection.view' },
    timeline: { title: 'Olay Zaman Çizelgesi', perm: 'timeline.view' },
    serverinfo: { title: 'Sunucu Kimlik Kartı', perm: 'serverinfo.view' },
    security: { title: 'Güvenlik Merkezi', perm: 'settings.manage' },
    'sec-pf': { title: 'Güvenlik duvarı (PF)', perm: 'settings.manage', section: 'security', tab: 'pf' },
    'sec-fail2ban': { title: 'Fail2ban', perm: 'settings.manage', section: 'security', tab: 'fail2ban' },
    'sec-sshguard': { title: 'SSHGuard', perm: 'settings.manage', section: 'security', tab: 'sshguard' },
    'sec-blacklistd': { title: 'blacklistd', perm: 'settings.manage', section: 'security', tab: 'blacklistd' },
    'sec-logcheck': { title: 'logcheck', perm: 'settings.manage', section: 'security', tab: 'logcheck' },
    'sec-scan': { title: 'Güvenlik taramaları', perm: 'settings.manage', section: 'security', tab: 'scan' },
    users: { title: 'Kullanıcılar', perm: 'users.manage' },
    settings: { title: 'Ayarlar', perm: null },
    account: { title: 'Hesabım', perm: null },
  };
  let current = null;
  const allowed = v => VIEWS[v] && (!VIEWS[v].perm || can(VIEWS[v].perm));

  /**
   * "Sunucu yükleniyor…" — a thin bar for every request, and a loader card over the page while a
   * newly opened page fetches its data from the game server (SSH can take a moment).
   */
  const Loader = {
    n: 0, get: 0, watch: false, since: 0, timer: null, slow: null,
    init() {
      window.addEventListener('m2:req', e => {
        this.n = Math.max(0, this.n + e.detail.d);
        if (e.detail.method === 'GET') this.get = Math.max(0, this.get + e.detail.d);
        this.update();
      });
    },
    view(title) {
      this.watch = true;
      this.since = Date.now();
      $('#page-loader-title').textContent = SERVER?.configured ? 'Sunucu yükleniyor…' : 'Yükleniyor…';
      $('#page-loader-sub').textContent = (SERVER?.configured ? `${SERVER.connection.username}@${SERVER.connection.host} · ` : '') + title;
      clearTimeout(this.timer);
      clearTimeout(this.slow);
      // only show it when loading is not instant; never longer than 30 s
      this.timer = setTimeout(() => this.update(), 220);
      this.slow = setTimeout(() => { $('#page-loader-title').textContent = 'Sunucu yanıt vermekte gecikiyor…'; }, 8000);
      setTimeout(() => { if (this.watch) this.done(); }, 30000);
      setTimeout(() => { if (this.watch && this.get === 0) this.done(); }, 260);
    },
    update() {
      $('#top-progress').classList.toggle('is-on', this.n > 0);
      if (!this.watch) return;
      if (this.get === 0) { if (Date.now() - this.since > 200) this.done(); return; }
      if (Date.now() - this.since >= 200) $('#page-loader').hidden = false;
    },
    done() {
      this.watch = false;
      clearTimeout(this.timer);
      clearTimeout(this.slow);
      $('#page-loader').hidden = true;
    },
  };
  Loader.init();

  function setView(name) {
    if (!allowed(name)) name = 'dashboard';
    app.classList.remove('nav-open');
    if (name === current) { if (VIEWS[name]?.section === 'security') Sec.enter(VIEWS[name].tab); return; }
    const prev = current;
    current = name;
    const section = VIEWS[name].section || name;
    if (section === 'security') {
      const secAcc = $('#sec-nav-accordion');
      if (secAcc) secAcc.classList.remove('is-collapsed');
    }
    $$('.view').forEach(v => v.classList.toggle('is-active', v.dataset.view === section));
    $$('[data-view-link]').forEach(a => {
      const on = a.dataset.viewLink === name;
      a.classList.toggle('is-active', on);
      on ? a.setAttribute('aria-current', 'page') : a.removeAttribute('aria-current');
    });
    $('#page-title').textContent = VIEWS[name].title;
    Loader.done();
    if (name !== 'terminal') Loader.view(VIEWS[name].title);
    document.title = `${VIEWS[name].title} · ${APP_NAME}`;
    window.scrollTo(0, 0);
    if (prev === 'logs') Logs.stop();
    if (name === 'dashboard') { Status.refresh({ passive: false }); Activity.load(); }
    if (name === 'files' && FM.path === null) FM.cd('');
    if (name === 'terminal') Term.ensure();
    if (name === 'logs') Logs.start();
    if (name === 'build') Build.enter();
    if (name === 'packages') { if (!Pkgs.data) Pkgs.load(); Build.refresh(); }
    if (name === 'crashes') Crashes.enter();
    if (name === 'backups') Backups.enter();
    if (name === 'quests') Quests.enter();
    if (name === 'performance') Perf.enter();
    if (name === 'diff') Diff.enter();
    if (name === 'proto') ProtoView.enter();
    if (name === 'protection') Prot.enter();
    if (name === 'timeline') TimelineView.enter();
    if (name === 'serverinfo') ServerCardView.enter();
    if (name === 'autopack') AutoPack.enter();
    if (section === 'security') { Sec.enter(VIEWS[name].tab || 'overview'); Build.refresh(); }
    if (name === 'users') Users.load();
    if (name === 'account') Account.render();
    if (name === 'settings') Settings.load();
    Status.schedule();
  }
  const go = v => { if (location.hash === '#' + v) setView(v); else location.hash = v; };
  window.addEventListener('hashchange', () => {
    const h = location.hash.slice(1);
    if (VIEWS[h]) setView(h);
  });

  $('#menu-btn').addEventListener('click', () => app.classList.add('nav-open'));
  $$('[data-nav-close]').forEach(b => b.addEventListener('click', () => app.classList.remove('nav-open')));
  $$('[data-view-link]').forEach(a => a.addEventListener('click', () => app.classList.remove('nav-open')));
  if (store.get('m2-collapsed', false)) app.classList.add('is-collapsed');
  $('#collapse-btn').addEventListener('click', () => store.set('m2-collapsed', app.classList.toggle('is-collapsed')));

  const secAcc = $('#sec-nav-accordion');
  const secChevron = $('#sec-chevron');
  const secToggle = $('#sec-nav-toggle');
  if (secAcc) {
    if (store.get('m2-sec-collapsed', true) && !location.hash.startsWith('#sec')) {
      secAcc.classList.add('is-collapsed');
    }
    secChevron?.addEventListener('click', e => {
      e.preventDefault();
      e.stopPropagation();
      const col = secAcc.classList.toggle('is-collapsed');
      store.set('m2-sec-collapsed', col);
    });
    secToggle?.addEventListener('click', e => {
      if (current === 'security' || current.startsWith('sec-')) {
        e.preventDefault();
        const col = secAcc.classList.toggle('is-collapsed');
        store.set('m2-sec-collapsed', col);
      } else {
        secAcc.classList.remove('is-collapsed');
        store.set('m2-sec-collapsed', false);
      }
    });
  }

  document.addEventListener('click', e => {
    const a = e.target.closest('[data-goto-settings]');
    if (!a) return;
    e.preventDefault();
    Lib.close();
    go('settings');
    setTimeout(() => Settings.focusSection(a.dataset.gotoSettings), 120);
  });

  /* =====================================================================
     Gate: password change / 2FA setup required before using the panel
     ===================================================================== */
  const gate = $('#gate');
  function openGate(restriction) {
    if (!gate.hidden) return;
    const body = $('#gate-body');
    if (restriction === 'password') {
      $('#gate-title').textContent = 'Yeni bir şifre belirleyin';
      $('#gate-text').textContent = 'Hesabınız geçici bir şifreyle oluşturuldu veya şifreniz sıfırlandı. Devam etmek için kendi şifrenizi belirleyin.';
      body.innerHTML = `<form class="form-stack" id="gate-pw" novalidate>
        <div class="field"><label class="label" for="g-cur">Mevcut (geçici) şifre</label><input class="input" id="g-cur" name="current_password" type="password" autocomplete="current-password"><p class="field__error" hidden></p></div>
        <div class="field"><label class="label" for="g-new">Yeni şifre</label><input class="input" id="g-new" name="new_password" type="password" autocomplete="new-password">
          <div class="meter-pw" id="g-meter"><span></span><span></span><span></span><span></span></div><p class="field__error" hidden></p></div>
        <div class="field"><label class="label" for="g-new2">Yeni şifre (tekrar)</label><input class="input" id="g-new2" name="new_password_confirm" type="password" autocomplete="new-password"><p class="field__error" hidden></p></div>
        <button class="btn btn--primary btn--block" type="submit">Şifreyi kaydet ve devam et</button></form>`;
      const f = $('#gate-pw');
      bindFieldErrorReset(f);
      bindPasswordMeter($('#g-new'), $('#g-meter'));
      if (!ME.has_password) $('#g-cur').closest('.field').hidden = true;
      f.addEventListener('submit', async e => {
        e.preventDefault();
        clearFieldErrors(f);
        await withLoading($('button[type=submit]', f), async () => {
          try {
            await Api.post('me/password', Object.fromEntries(new FormData(f)));
            toast('Şifreniz güncellendi.', { type: 'success' });
            setTimeout(() => location.reload(), 600);
          } catch (err) { if (!showFieldError(f, err)) fail(err); }
        });
      });
    } else {
      $('#gate-title').textContent = 'İki adımlı doğrulamayı açın';
      $('#gate-text').textContent = 'Yönetici, tüm hesaplar için iki adımlı doğrulamayı zorunlu tuttu. Telefonunuza Google Authenticator (veya benzeri) kurup aşağıdaki adımları izleyin.';
      body.innerHTML = '<div id="gate-2fa"></div>';
      TwoFactor.setup($('#gate-2fa'), () => location.reload());
    }
    hydrateIcons(gate);
    openOverlay(gate);
  }

  /* =====================================================================
     Profile preview (mirrors app/src/Profile.php; the server is the authority)
     ===================================================================== */
  const CLASSIC_CORES = 'db 15000\nauth 11002\nch1/core1 13010\nch1/core2 13011\nch2/core1 13020\nch2/core2 13021\ngame99 13099';
  const TEMPLATES = {
    classic: { srv: '{root}/main/srv1', share: '{root}/main/share', cores: CLASSIC_CORES },
    flat: { srv: '{root}/srv1', share: '{root}/share', cores: CLASSIC_CORES },
    channel: { srv: '{root}/srv1', share: '{root}/share', cores: 'db 15000\nauth 11002\nchannel1/core1 13010\nchannel1/core2 13011\nchannel2/core1 13020\nchannel2/core2 13021\nchannel99/core1 13099' },
  };
  const PROFILE_DEFAULT = {
    root: '/usr/game', ...TEMPLATES.classic, quest: '{share}/locale/turkey/quest', conf: '{share}/conf', srcs: '{root}/Srcs/Server',
    backup: '{root}/backup', start: 'cd {root} && sh start.sh', stop: 'cd {root} && sh close.sh', clear: 'cd {root} && sh clear.sh',
    game: 'game', db: 'db', check: 'port',
  };
  const PATH_KEYS = ['root', 'srv', 'share', 'quest', 'conf', 'srcs', 'backup'];
  const REF_RE = /\{(root|srv|share|quest|conf|srcs|backup|game|db)\}/g;
  const P = {
    expand(str, d) {
      let s = String(str ?? '');
      for (let i = 0; i < 6 && /\{(root|srv|share|quest|conf|srcs|backup|game|db)\}/.test(s); i++) s = s.replace(REF_RE, (_, k) => d[k] ?? '');
      return s.trim();
    },
    get(k, d) {
      const v = this.expand(d[k], d);
      return PATH_KEYS.includes(k) ? (v.replace(/\/{2,}/g, '/').replace(/(.)\/+$/, '$1')) : v;
    },
    template(d) {
      return Object.keys(TEMPLATES).find(k => ['srv', 'share', 'cores'].every(f => (TEMPLATES[k][f] || '').trim() === String(d[f] || '').trim())) || 'custom';
    },
    checkHint: {
      port: 'Önerilen. Her servisin portu dinleniyorsa açık sayılır; hangi kanalın kapalı olduğu net görünür.',
      pid: 'Her servis klasöründeki pid dosyasındaki süreç yaşıyor mu diye bakar. Port tanımlı değilse iyi bir seçenek.',
      process: 'pid dosyası yoksa yalnızca game/db süreç sayısına bakar; hangi kanalın kapalı olduğunu ayırt edemez.',
    },
  };

  /* =====================================================================
     Server info & status polling
     ===================================================================== */
  async function loadServer() {
    const r = await Api.get('server');
    SERVER = r.server;
    renderServerChrome();
    Lib.render();
    Logs.fillServices();
    Quick.render();
  }

  /** After a new layout is saved, every view that depends on it is refreshed. */
  function applyServer(server) {
    SERVER = server;
    renderServerChrome();
    Lib.render();
    Logs.fillServices();
    Quick.render();
    STATUS = null;
    FM.path = null;
    if (current === 'settings' && can('settings.manage')) Settings.fillPaths(SERVER.profile);
    Status.refresh({ passive: false });
  }

  /**
   * Automatic scan of the uploaded game files (channels, db/auth, share, quest, proto, scripts).
   * Runs by itself while the layout was never set by a person; a manual layout is only replaced
   * when the user presses "Otomatik algıla" (force).
   */
  const AutoDetect = {
    busy: false,
    last: null,
    shouldRun() {
      return can('settings.manage') && !!SERVER?.configured && SERVER.profile_source === 'default';
    },
    async run({ force = false, quiet = false } = {}) {
      if (this.busy) return null;
      this.busy = true;
      if (quiet) toast('Sunucuda oyun dosyaları taranıyor (kanallar, share, quest)… Bulunan yapı otomatik kaydedilecek.', { title: 'Otomatik algılama' });
      try {
        const r = await Api.post('server/autodetect', { force });
        this.last = r;
        if (r.applied) {
          applyServer(r.server);
          const c = r.candidates[0];
          toast(`${c.root} · ${c.cores_list.length} servis · quest: ${c.quest}`, { type: 'success', title: 'Oyun yapısı otomatik bulundu', timeout: 9000 });
        } else if (quiet && !r.found) {
          toast(r.message, { type: 'warning', title: 'Oyun dosyaları bulunamadı', timeout: 9000 });
        } else if (quiet && r.error) {
          toast(r.error, { type: 'warning', title: 'Otomatik algılama' });
        }
        return r;
      } catch (e) {
        if (!quiet) throw e;
        return null;
      } finally { this.busy = false; }
    },
    /** Once per browser session, when the panel opens with an unset layout. */
    maybeRun() {
      if (!this.shouldRun()) return;
      try {
        if (sessionStorage.getItem('m2-autodetect')) return;
        sessionStorage.setItem('m2-autodetect', '1');
      } catch { /* storage blocked: run anyway */ }
      this.run({ quiet: true });
    },
  };

  const STATE_UI = {
    running: ['success', 'is-online', 'Çalışıyor'],
    partial: ['warning', 'is-busy', 'Kısmen çalışıyor'],
    stopped: ['danger', 'is-offline', 'Durdu'],
    unknown: ['warning', '', 'Belirsiz'],
    error: ['danger', 'is-offline', 'Bağlanılamıyor'],
    unset: ['', '', 'Ayarlanmadı'],
    loading: ['', 'is-busy', 'Kontrol ediliyor'],
  };

  let showIp = store.get('m2-show-ip', false);

  function maskIpText(val) {
    if (!val || showIp) return val;
    return String(val).replace(/\b(?:\d{1,3}\.){3}\d{1,3}\b/g, m => m.split('.').map(p => '•'.repeat(Math.max(2, p.length))).join('.'));
  }

  function handleIpToggle() {
    showIp = !showIp;
    store.set('m2-show-ip', showIp);
    renderServerChrome();
    Activity?.render?.();
    const auditTab = $('#tab-users-audit');
    if (auditTab && !auditTab.hidden) Users.loadAudit();
    if ($('#sec-audit-tbody')) Settings.loadIntegratedAudit();
  }

  function renderMetaHost() {
    const hostEl = $('#meta-host');
    const toggleBtn = $('#meta-ip-toggle');
    if (!hostEl) return;
    if (!SERVER?.configured) {
      hostEl.textContent = '—';
      if (toggleBtn) toggleBtn.hidden = true;
      return;
    }
    const c = SERVER.connection || {};
    const full = `${c.host}:${c.port}`;
    if (toggleBtn) {
      toggleBtn.hidden = false;
      toggleBtn.innerHTML = icon(showIp ? 'eye-off' : 'eye');
      toggleBtn.title = showIp ? 'IP Adresini Gizle' : 'IP Adresini Göster';
    }
    if (showIp) {
      hostEl.textContent = full;
    } else {
      const hostPart = String(c.host || '');
      const maskedHost = hostPart.split('.').map(p => '•'.repeat(Math.max(2, p.length))).join('.');
      hostEl.textContent = (maskedHost || '••••••••••••') + `:${c.port}`;
    }
  }

  $('#meta-ip-toggle')?.addEventListener('click', handleIpToggle);
  $('#srv-ip-toggle')?.addEventListener('click', handleIpToggle);

  let liveUptimeSec = null;
  let liveUptimeAnchor = 0;

  function updateLiveUptime() {
    const el = $('#meta-uptime');
    if (!el || liveUptimeSec == null) return;
    const elapsed = Math.floor((Date.now() - liveUptimeAnchor) / 1000);
    const total = Math.max(0, liveUptimeSec + elapsed);
    el.textContent = fmtDuration(total);
  }

  /*
   * Saniyelik sayaç yalnızca sayfa önplandayken ve sayaç ekranda varken çalışır.
   * Mobilde arka plandaki sekmenin her saniye uyanması boşuna pil harcıyordu.
   */
  let uptimeTimer = null;
  function startUptimeTicker() {
    if (uptimeTimer || document.hidden) return;
    uptimeTimer = setInterval(() => {
      if (document.hidden || !document.getElementById('meta-uptime')) return;
      updateLiveUptime();
    }, 1000);
  }
  function stopUptimeTicker() {
    if (!uptimeTimer) return;
    clearInterval(uptimeTimer);
    uptimeTimer = null;
  }
  document.addEventListener('visibilitychange', () => {
    if (document.hidden) {
      stopUptimeTicker();
    } else {
      updateLiveUptime();
      startUptimeTicker();
    }
  });
  startUptimeTicker();

  function renderServerChrome() {
    if (!SERVER) return;
    $('#srv-name').textContent = SERVER.name;
    $('#crumb-server').textContent = SERVER.name;
    const c = SERVER.connection || {};
    const srvMetaEl = $('#srv-meta');
    const srvToggleBtn = $('#srv-ip-toggle');
    if (srvMetaEl) {
      if (!SERVER.configured) {
        srvMetaEl.textContent = 'Bağlantı ayarlanmadı';
        if (srvToggleBtn) srvToggleBtn.hidden = true;
      } else {
        if (srvToggleBtn) {
          srvToggleBtn.hidden = false;
          srvToggleBtn.innerHTML = icon(showIp ? 'eye-off' : 'eye');
          srvToggleBtn.title = showIp ? 'IP Adresini Gizle' : 'IP Adresini Göster';
        }
        if (showIp) {
          srvMetaEl.textContent = `${c.username}@${c.host}`;
        } else {
          const hostPart = String(c.host || '');
          const maskedHost = hostPart.split('.').map(p => '•'.repeat(Math.max(2, p.length))).join('.');
          srvMetaEl.textContent = `${c.username}@${maskedHost || '••••••••••••'}`;
        }
      }
    }
    renderMetaHost();
    $('#meta-root').textContent = SERVER.tokens.root;
    $('#lib-root').textContent = SERVER.tokens.root;
    $('#lib-root').title = `Kanal dizini: ${SERVER.tokens.srv}`;

    const state = !SERVER.configured ? 'unset' : Status.lastError ? 'error' : STATUS?.stale ? 'error' : STATUS ? STATUS.summary.state : 'loading';
    const [tone, dot, label] = STATE_UI[state];
    const text = state === 'partial' ? `Kısmen (${STATUS.summary.running}/${STATUS.summary.total})` : label;
    const pill = $('#srv-pill');
    pill.className = 'pill' + (tone ? ' pill--' + tone : '');
    pill.innerHTML = `<span class="status-dot ${dot}"></span><span>${esc(text)}</span>`;
    pill.title = Status.lastError ? Status.lastError.message : STATUS?.stale_reason ? STATUS.stale_reason : 'Sunucu durumu';
    $('#srv-dot').className = 'status-dot ' + dot;

    const s = STATUS?.summary.state;
    const ready = SERVER.configured && STATUS && !Status.lastError && !Status.acting;
    $('#btn-start').disabled = !ready;
    $('#btn-stop').disabled = !ready || s === 'stopped';
    $('#btn-restart').disabled = !ready || s === 'stopped';
    $('#btn-start').title = 'Kanalları seçerek veya tümünü başlat';
    $('#btn-stop').title = 'Kanalları seçerek veya tümünü durdur';
    const btnSvcStop = $('#btn-svc-stop-chan');
    if (btnSvcStop) btnSvcStop.disabled = !ready || s === 'stopped';
    $('#btn-restart').title = `${SERVER.tokens.stop}  →  ${SERVER.tokens.start}`;
  }

  const Status = {
    timer: null,
    busy: false,
    acting: false,
    fast: 0,
    lastError: null,
    hist: { cpu: [], mem: [], conn: [] },

    async refresh({ passive = true, fresh = false } = {}) {
      if (this.busy || !SERVER || !SERVER.configured || !can('dashboard')) { renderDashboard(); return; }
      this.busy = true;
      try {
        const query = fresh || this.fast > 0 ? { fresh: 1 } : null;
        const r = await Api.get('status', query, { passive });
        STATUS = r.status;
        this.lastError = null;
        const m = STATUS.metrics;
        this.push('cpu', m.cpu_pct);
        this.push('mem', m.mem_total ? m.mem_used / m.mem_total * 100 : null);
        this.push('conn', m.connections);
      } catch (e) {
        if (e.code === 'restricted') { fail(e); return; }
        this.lastError = e;
      } finally {
        this.busy = false;
      }
      renderServerChrome();
      renderDashboard();
    },
    push(k, v) {
      if (v === null || v === undefined) return;
      this.hist[k].push(v);
      if (this.hist[k].length > 30) this.hist[k].shift();
    },
    schedule() {
      clearTimeout(this.timer);
      if (!SERVER || !SERVER.configured) return;
      const interval = this.fast > 0 ? 1500 : current === 'dashboard' ? 4000 : 15000;
      if (this.fast > 0) this.fast--;
      this.timer = setTimeout(async () => {
        if (!document.hidden) await this.refresh();
        this.schedule();
      }, interval);
    },
    boost(n = 14) { this.fast = n; this.schedule(); },
  };
  document.addEventListener('visibilitychange', () => { if (!document.hidden && current === 'dashboard') Status.refresh(); });

  /* ---------- dashboard rendering ---------- */
  function spark(vals, max) {
    if (vals.length < 2) return '';
    const w = 120, h = 40;
    const mx = max || Math.max(...vals, 1) * 1.2;
    const step = w / (vals.length - 1);
    const pts = vals.map((v, i) => [i * step, h - (v / mx) * (h - 6) - 3]);
    const line = pts.map((p, i) => (i ? 'L' : 'M') + p[0].toFixed(1) + ' ' + p[1].toFixed(1)).join(' ');
    return `<svg class="spark" viewBox="0 0 ${w} ${h}" preserveAspectRatio="none" aria-hidden="true"><path class="spark__area" d="${line} L${w} ${h} L0 ${h}Z"/><path class="spark__line" d="${line}"/></svg>`;
  }
  function stat({ ic, label, value, unit = '', sub, data, max, tone = '' }) {
    return `<div class="stat${tone ? ' stat--' + tone : ''}">
      <div class="stat__head"><span class="stat__icon">${icon(ic)}</span>${label}</div>
      <div class="stat__value">${value}${unit ? `<small>${unit}</small>` : ''}</div>
      <div class="stat__sub">${sub}</div>
      ${data ? spark(data, max) : ''}
    </div>`;
  }
  const num = (v, d = 0) => (v === null || v === undefined || Number.isNaN(v)) ? '—' : Number(v).toFixed(d).replace('.', ',');

  function renderDashboard() {
    if (!SERVER) return;
    const unset = !SERVER.configured;
    $('#dash-setup').hidden = !unset;
    $('#dash-body').hidden = unset;
    const errBox = $('#dash-error');
    if (Status.lastError && !unset) {
      errBox.innerHTML = `${icon('alert')}<div><strong>Sunucuya ulaşılamıyor.</strong> ${esc(Status.lastError.message)}`
        + (can('settings.manage') ? ' <a class="link" href="#settings" data-goto-settings="set-conn">Bağlantı ayarları</a>' : '') + '</div>';
      errBox.hidden = false;
    } else {
      errBox.hidden = true;
    }
    if (unset) return;

    const m = STATUS?.metrics || {};
    $('#meta-system').textContent = m.system || '—';
    if (m.uptime_sec != null) {
      liveUptimeSec = Number(m.uptime_sec);
      liveUptimeAnchor = Date.now();
      updateLiveUptime();
    } else if (m.server_time && m.boot_time) {
      liveUptimeSec = Math.max(0, Number(m.server_time) - Number(m.boot_time));
      liveUptimeAnchor = Date.now();
      updateLiveUptime();
    } else if (m.boot_time) {
      liveUptimeSec = Math.max(0, Math.floor(Date.now() / 1000) - Number(m.boot_time));
      liveUptimeAnchor = Date.now();
      updateLiveUptime();
    } else {
      $('#meta-uptime').textContent = '—';
    }

    const cpu = m.cpu_pct;
    const memPct = m.mem_total ? m.mem_used / m.mem_total * 100 : null;
    const diskPct = m.disk ? m.disk.used / m.disk.total * 100 : null;
    const toneOf = v => v === null || v === undefined ? '' : v >= 90 ? 'danger' : v >= 75 ? 'warning' : '';
    $('#stats').innerHTML = [
      stat({ ic: 'cpu', label: 'CPU kullanımı', value: num(cpu), unit: '%', sub: m.ncpu ? `${m.ncpu} çekirdek · yük ${m.load ? m.load.map(x => num(x, 2)).join(' ') : '—'}` : 'Ölçülüyor…', data: Status.hist.cpu, max: 100, tone: toneOf(cpu) }),
      stat({ ic: 'memory', label: 'Bellek', value: m.mem_used ? fmtBytes(m.mem_used).replace(/ (\w+)$/, '<small> $1</small>') : '—', sub: m.mem_total ? `${fmtBytes(m.mem_total)} toplam · %${num(memPct)}` : '—', data: Status.hist.mem, max: 100, tone: toneOf(memPct) }),
      stat({ ic: 'drive', label: 'Disk', value: m.disk ? fmtBytes(m.disk.used).replace(/ (\w+)$/, '<small> $1</small>') : '—', sub: m.disk ? `${fmtBytes(m.disk.total)} · %${num(diskPct)} dolu · ${esc(m.disk.mount)}` : '—', tone: toneOf(diskPct) }),
      stat({ ic: 'users', label: 'Oyun bağlantıları', value: m.connections ?? '—', sub: `${m.game_processes ?? '—'} game süreci çalışıyor`, data: Status.hist.conn, tone: 'success' }),
    ].join('');

    const body = $('#svc-body');
    const services = STATUS?.services || SERVER.cores.map(c => ({ ...c, status: 'loading' }));
    const ctl = can('server.control');
    body.innerHTML = services.map((s, i) => {
      const [desc, ic] = describeCore(s);
      const st = {
        running: ['success', 'is-online', 'Çalışıyor'], stopped: ['danger', 'is-offline', 'Durdu'],
        unknown: ['warning', '', 'Belirsiz'], loading: ['', 'is-busy', '…'],
      }[s.status] || ['', '', s.status];
      const on = s.status === 'running';
      const cpuPct = on && s.cpu !== null ? Math.min(100, s.cpu) : 0;
      return `<tr>
        <td><div class="svc"><span class="svc__icon">${icon(ic)}</span><div style="min-width:0" title="${esc(s.path)}"><strong>${esc(s.name)}</strong><small>${esc(desc)}</small></div></div></td>
        <td><span class="badge${st[0] ? ' badge--' + st[0] : ''}"><span class="status-dot ${st[1]}"></span>${st[2]}</span></td>
        <td class="hide-sm mono">${s.port || '—'}</td>
        <td class="hide-xl mono muted">${on && s.pid ? s.pid : "—"}</td>
        <td><div class="meter"><div class="meter__bar"><span class="${cpuPct > 70 ? 'is-hot' : ''}" style="width:${cpuPct}%"></span></div><span class="mono">${on && s.cpu !== null ? num(s.cpu, 1) + '%' : '—'}</span></div></td>
        <td class="hide-md mono">${on && s.mem_mb !== null ? num(s.mem_mb, 0) + ' MB' : '—'}</td>
        <td class="hide-md muted nowrap">${on && s.uptime ? fmtDuration(s.uptime) : "—"}</td>
        <td class="ta-r"><button class="icon-btn icon-btn--sm" data-svc="${i}" aria-label="${esc(s.name)} işlemleri" aria-haspopup="menu">${icon('more')}</button></td>
      </tr>`;
    }).join('');
    body._services = services;
    const sum = STATUS?.summary;
    $('#svc-summary').textContent = sum ? `${sum.running}/${sum.total} servis çalışıyor` : '';
    $('#svc-sub').textContent = STATUS ? `Kontrol: ${{ port: 'port', pid: 'pid dosyası', process: 'süreç adı' }[STATUS.method]} · ${new Date(STATUS.checked_at * 1000).toLocaleTimeString('tr-TR')}` : 'Veritabanı, auth ve kanal çekirdekleri';

    // Live Channel Strip Render
    const chanMap = new Map();
    services.forEach(s => {
      const m = (s.rel || '').match(/(?:ch|channel)_?(\d+)/i);
      if (m) {
        const num = parseInt(m[1], 10);
        if (!chanMap.has(num)) chanMap.set(num, { num, total: 0, running: 0 });
        chanMap.get(num).total++;
        if (s.status === 'running') chanMap.get(num).running++;
      }
    });
    const stripList = $('#channel-strip-list');
    if (stripList) {
      if (chanMap.size === 0) {
        stripList.innerHTML = '<span class="muted sm">Kanal bilgisi taranıyor…</span>';
      } else {
        const sortedChans = [...chanMap.values()].sort((a, b) => a.num - b.num);
        stripList.innerHTML = sortedChans.map(ch => {
          const on = ch.running > 0;
          const full = ch.running === ch.total;
          const dotCls = full ? 'is-online' : on ? 'is-busy' : 'is-offline';
          const name = ch.num === 99 ? 'CH 99 (Game99)' : `CH ${ch.num}`;
          return `<button type="button" class="channel-pill ${on ? 'is-online' : 'is-offline'}" data-start-chan="${ch.num}" title="${name} kanalını yönetmek veya başlatmak için tıklayın">
            <span class="status-dot ${dotCls}"></span>
            <span>${name}</span>
            <small style="opacity:.8;font-weight:normal;">(${ch.running}/${ch.total})</small>
          </button>`;
        }).join('');
      }
    }

    if (!ctl) $$('.quick__item').forEach(b => { b.disabled = true; });
  }

  function describeCore(s) {
    const base = s.rel.replace(/\/+$/, '').split('/').pop();
    if (s.kind === 'db' || base === 'db') return ['Veritabanı köprüsü', 'database'];
    if (s.kind === 'auth' || base === 'auth') return ['Kimlik doğrulama', 'key'];
    const m = s.rel.match(/(?:ch|channel)_?(\d+)(?:\/|_)?(?:core)?_?(\d+)?/i);
    if (m && m[1] === '99') return ['Ortak harita sunucusu', 'globe'];
    if (m) return [`Kanal ${m[1]}${m[2] ? ' · Çekirdek ' + m[2] : ''}`, 'server'];
    if (/99/.test(base)) return ['Ortak harita sunucusu', 'globe'];
    return ['Oyun çekirdeği', 'server'];
  }

  $('#svc-refresh').addEventListener('click', e => withLoading(e.currentTarget, async () => {
    try {
      await Status.refresh({ passive: false, fresh: true });
      toast('Sunucu ve kanal durumları güncellendi.', { type: 'success', title: 'Yenilendi', timeout: 3000 });
    } catch (err) {
      toast(err.message || 'Durum alınamadı.', { type: 'danger', title: 'Hata' });
    }
  }));
  $('#svc-body').addEventListener('click', e => {
    const b = e.target.closest('[data-svc]');
    if (!b) return;
    const s = $('#svc-body')._services[+b.dataset.svc];
    const items = [];
    if (can('server.control')) {
      items.push(
        s.status === 'running'
          ? { icon: 'square', label: 'Durdur', danger: true, run: () => serviceAction(s, 'stop') }
          : { icon: 'play', label: 'Başlat', run: () => serviceAction(s, 'start') },
        { icon: 'refresh', label: 'Yeniden başlat', run: () => serviceAction(s, 'restart') },
        { icon: 'list', label: 'Son işlem çıktısı', run: () => showOutput(`${s.name} çıktısı`, '', { job: 'svc-' + s.name.replace(/[^A-Za-z0-9_-]/g, '') }) },
        '-',
      );
    }
    if (can('logs.read')) items.push({ icon: 'alert', label: 'Loglarını göster', run: () => { Logs.select(s.name, 'syserr'); go('logs'); } });
    if (can('files.read')) items.push({ icon: 'folder', label: 'Klasörünü aç', run: () => { go('files'); FM.cd(s.path); } });
    if (can('terminal')) items.push({ icon: 'terminal', label: 'syserr canlı izle', run: () => { go('terminal'); Term.whenReady(() => Term.run(`tail -f ${s.path}/syserr`)); } });
    openMenu(b, items);
  });

  async function serviceAction(s, action) {
    const verbs = { start: 'başlat', stop: 'durdur', restart: 'yeniden başlat' };
    if (action !== 'start' && ME.confirm_critical) {
      const ok = await dialog({ title: `${s.name} ${verbs[action]}ılsın mı?`, message: 'Bu çekirdeğe bağlı oyuncuların bağlantısı kesilir.', confirmText: action === 'stop' ? 'Durdur' : 'Yeniden başlat', tone: action === 'stop' ? 'danger' : 'primary', iconName: 'alert' });
      if (!ok) return;
    }
    try {
      const r = await Api.post('control/service', { name: s.name, action });
      toastAction(`${s.name} için komut gönderildi. Durum birkaç saniye içinde güncellenecek.`, { title: 'İşlem başlatıldı', type: 'success', action: 'Çıktıyı gör', onAction: () => showOutput(`${s.name} çıktısı`, '', { job: r.job }) });
      Status.boost();
      Activity.load();
    } catch (e) { fail(e); }
  }

  async function chooseChannelsModal() {
    const chanMap = new Map();
    (SERVER?.cores || []).forEach(c => {
      const m = c.rel.match(/(?:ch|channel)_?(\d+)/i);
      if (m) {
        const num = parseInt(m[1], 10);
        if (!chanMap.has(num)) {
          chanMap.set(num, {
            num,
            name: num === 99 ? 'CH 99 (Game99)' : `CH ${num}`,
            desc: num === 99 ? 'Ortak / Zindan Haritaları' : `Kanal ${num}`,
            cores: 0
          });
        }
        chanMap.get(num).cores++;
      }
    });

    if (chanMap.size === 0) {
      [1, 2, 3, 4, 99].forEach(num => {
        chanMap.set(num, {
          num,
          name: num === 99 ? 'CH 99 (Game99)' : `CH ${num}`,
          desc: num === 99 ? 'Ortak / Zindan Haritaları' : `Kanal ${num}`,
          cores: 1
        });
      });
    }

    const chans = [...chanMap.values()].sort((a, b) => a.num - b.num);
    const runningServices = STATUS?.services || [];
    chans.forEach(ch => {
      let runCount = 0;
      let totalCount = 0;
      runningServices.forEach(s => {
        const m = (s.rel || '').match(/(?:ch|channel)_?(\d+)/i);
        if (m && parseInt(m[1], 10) === ch.num) {
          totalCount++;
          if (s.status === 'running') runCount++;
        }
      });
      ch.running = runCount;
      if (totalCount > 0) ch.cores = totalCount;
    });

    const savedStr = store.get('m2-selected-channels', '1 2 99');
    const saved = savedStr.split(/\s+/).map(x => parseInt(x, 10));

    return new Promise(resolve => {
      const ov = document.createElement('div');
      ov.className = 'modal-overlay';
      ov.innerHTML = `<div class="modal modal--md" role="dialog" aria-modal="true" aria-labelledby="dlg-start-title">
        <div class="modal__body">
          <div class="dlg-icon dlg-icon--primary">${icon('play')}</div>
          <h3 class="modal__title" id="dlg-start-title">Sunucuyu / Kanalları Başlat</h3>
          <div class="modal__text">Açmak istediğiniz kanalları seçin. Veritabanı (DB) ve Auth süreçleri otomatik olarak başlatılır.</div>
          
          <div class="chan-tools">
            <span>Kullanılabilir Kanallar</span>
            <div>
              <button type="button" data-sel="all">Tümünü Seç</button> · 
              <button type="button" data-sel="none">Seçimi Kaldır</button>
            </div>
          </div>

          <div class="chan-grid">
            ${chans.map(ch => {
              const active = saved.includes(ch.num);
              const isRunning = ch.running > 0;
              const badgeCls = isRunning ? 'chan-card__badge--on' : 'chan-card__badge--off';
              const statusText = isRunning
                ? (ch.running === ch.cores ? 'Açık' : `${ch.running}/${ch.cores}`)
                : 'Kapalı';
              const titleHtml = ch.num === 99
                ? `<span>CH 99 <span class="chan-card__tag">(Game99)</span></span>`
                : `<span>CH ${ch.num}</span>`;
              return `<label class="chan-card${active ? ' is-active' : ''}" data-num="${ch.num}">
                <input type="checkbox" name="chan" value="${ch.num}"${active ? ' checked' : ''}>
                <div class="chan-card__head">
                  <div class="chan-card__title">${titleHtml}</div>
                  <span class="chan-card__badge ${badgeCls}">
                    <span class="chan-card__dot"></span>${statusText}
                  </span>
                </div>
                <div class="chan-card__desc">${esc(ch.desc)} · <span class="muted">${ch.cores} çekirdek</span></div>
              </label>`;
            }).join('')}
          </div>
          
          <div class="notice notice--info" style="margin-top:10px;font-size:12.5px;">
            <span><strong>İpucu:</strong> Zindan ve özel haritaların sorunsuz açılması için CH 99'u açık tutmanız önerilir.</span>
          </div>
        </div>
        <div class="modal__foot" style="display:flex;align-items:center;gap:8px;">
          <button class="btn btn--secondary" data-act="all">Tümünü Başlat (Hepsini Aç)</button>
          <div style="flex:1"></div>
          <button class="btn btn--secondary" data-act="cancel">Vazgeç</button>
          <button class="btn btn--primary" data-act="selected">Seçilenleri Başlat</button>
        </div>
      </div>`;
      
      document.body.appendChild(ov);
      void ov.offsetWidth;
      ov.classList.add('is-open');

      const cards = ov.querySelectorAll('.chan-card');
      cards.forEach(card => {
        const chk = card.querySelector('input');
        chk.addEventListener('change', () => {
          card.classList.toggle('is-active', chk.checked);
        });
      });

      ov.querySelector('[data-sel="all"]')?.addEventListener('click', () => {
        cards.forEach(c => {
          c.querySelector('input').checked = true;
          c.classList.add('is-active');
        });
      });

      ov.querySelector('[data-sel="none"]')?.addEventListener('click', () => {
        cards.forEach(c => {
          c.querySelector('input').checked = false;
          c.classList.remove('is-active');
        });
      });

      const close = res => {
        ov.classList.remove('is-open');
        setTimeout(() => ov.remove(), 180);
        resolve(res);
      };

      ov.addEventListener('click', e => {
        if (e.target === ov) close(null);
        const btn = e.target.closest('[data-act]');
        if (!btn) return;
        const act = btn.dataset.act;
        if (act === 'cancel') {
          close(null);
        } else if (act === 'all') {
          close('all');
        } else if (act === 'selected') {
          const selected = [...ov.querySelectorAll('input[name="chan"]:checked')].map(i => i.value);
          if (selected.length === 0) {
            toast('En az bir kanal seçmelisiniz veya "Tümünü Başlat" butonunu kullanın.', { type: 'error' });
            return;
          }
          store.set('m2-selected-channels', selected.join(' '));
          close(selected.join(' '));
        }
      });
    });
  }

  async function chooseStopChannelsModal() {
    const chanMap = new Map();
    (SERVER?.cores || []).forEach(c => {
      const m = c.rel.match(/(?:ch|channel)_?(\d+)/i);
      if (m) {
        const num = parseInt(m[1], 10);
        if (!chanMap.has(num)) {
          chanMap.set(num, {
            num,
            name: num === 99 ? 'CH 99 (Game99)' : `CH ${num}`,
            desc: num === 99 ? 'Ortak / Zindan Haritaları' : `Kanal ${num}`,
            cores: 0, running: 0
          });
        }
        chanMap.get(num).cores++;
      }
    });
    const runningServices = STATUS?.services || [];
    chanMap.forEach(ch => {
      let runCount = 0;
      runningServices.forEach(s => {
        const m = (s.rel || '').match(/(?:ch|channel)_?(\d+)/i);
        if (m && parseInt(m[1], 10) === ch.num && s.status === 'running') runCount++;
      });
      ch.running = runCount;
    });
    const runningChans = [...chanMap.values()].filter(ch => ch.running > 0).sort((a, b) => a.num - b.num);
    return new Promise(resolve => {
      const ov = document.createElement('div');
      ov.className = 'modal-overlay';
      ov.innerHTML = `<div class="modal modal--md" role="dialog" aria-modal="true" aria-labelledby="dlg-stop-title">
        <div class="modal__body">
          <div class="dlg-icon dlg-icon--danger">${icon('square')}</div>
          <h3 class="modal__title" id="dlg-stop-title">Sunucuyu / Kanalları Durdur</h3>
          <div class="modal__text">Kapatmak istediğiniz kanalları seçin veya tüm sunucuyu durdurun.</div>
          ${runningChans.length ? `
          <div class="chan-tools">
            <span>Çalışan Kanallar</span>
            <div>
              <button type="button" data-sel="all">Tümünü Seç</button> · 
              <button type="button" data-sel="none">Seçimi Kaldır</button>
            </div>
          </div>
          <div class="chan-grid">
            ${runningChans.map(ch => `
              <label class="chan-card" data-num="${ch.num}">
                <input type="checkbox" name="chan" value="${ch.num}">
                <div class="chan-card__head">
                  <div class="chan-card__title">CH ${ch.num}</div>
                  <span class="chan-card__badge chan-card__badge--on">
                    <span class="chan-card__dot"></span>Açık (${ch.running}/${ch.cores})
                  </span>
                </div>
                <div class="chan-card__desc">${esc(ch.desc)}</div>
              </label>
            `).join('')}
          </div>` : '<div class="notice notice--info" style="margin-top:10px;">Şu an çalışan açık kanal bulunmuyor.</div>'}
        </div>
        <div class="modal__foot" style="display:flex;align-items:center;gap:8px;">
          <button class="btn btn--danger" data-act="all">Tümünü Kapat (Hepsini Durdur)</button>
          <div style="flex:1"></div>
          <button class="btn btn--secondary" data-act="cancel">Vazgeç</button>
          ${runningChans.length ? '<button class="btn btn--primary" data-act="selected">Seçilenleri Kapat</button>' : ''}
        </div>
      </div>`;
      document.body.appendChild(ov);
      void ov.offsetWidth;
      ov.classList.add('is-open');
      const cards = ov.querySelectorAll('.chan-card');
      cards.forEach(card => {
        const chk = card.querySelector('input');
        chk.addEventListener('change', () => {
          card.classList.toggle('is-active', chk.checked);
        });
      });
      ov.querySelector('[data-sel="all"]')?.addEventListener('click', () => {
        cards.forEach(c => {
          c.querySelector('input').checked = true;
          c.classList.add('is-active');
        });
      });
      ov.querySelector('[data-sel="none"]')?.addEventListener('click', () => {
        cards.forEach(c => {
          c.querySelector('input').checked = false;
          c.classList.remove('is-active');
        });
      });
      const close = res => {
        ov.classList.remove('is-open');
        setTimeout(() => ov.remove(), 180);
        resolve(res);
      };
      ov.addEventListener('click', e => {
        if (e.target === ov) close(null);
        const btn = e.target.closest('[data-act]');
        if (!btn) return;
        const act = btn.dataset.act;
        if (act === 'cancel') close(null);
        else if (act === 'all') close('all');
        else if (act === 'selected') {
          const selected = [...ov.querySelectorAll('input[name="chan"]:checked')].map(i => i.value);
          if (selected.length === 0) {
            toast('Lütfen en az bir kanal seçin veya "Tümünü Kapat" butonuna basın.', { type: 'error' });
            return;
          }
          close(selected.join(' '));
        }
      });
    });
  }

    async function runPreflightModal(target) {
    try {
      const q = target ? ('?target=' + encodeURIComponent(target)) : '';
      const res = await Api.get('control/preflight' + q);
      if (!res.has_issues || !res.enabled) {
        return true; // No issues or disabled, proceed immediately
      }

      const errors = res.errors || [];
      const warnings = res.warnings || [];

      let itemsHtml = '';
      errors.forEach(e => {
        itemsHtml += `<div class="result result--danger mb-2"><strong>Hata:</strong> ${esc(e.message)}</div>`;
      });
      warnings.forEach(w => {
        itemsHtml += `<div class="result result--warn mb-2"><strong>Uyarı:</strong> ${esc(w.message)}</div>`;
      });

      const messageHtml = `
        <p class="mb-2">Sunucu başlatılmadan önce yapılan kontrollerde aşağıdaki uyarı ve durumlar tespit edildi:</p>
        <div style="max-height:260px; overflow-y:auto;">${itemsHtml}</div>
        <p class="mt-2 text-sm muted">"Yine de Başlat" seçeneği ile bu uyarıları göz ardı ederek başlatma işlemini sürdürebilirsiniz.</p>
      `;

      const proceed = await dialog({
        title: 'Başlatma Öncesi Kontrol (Preflight)',
        confirmText: 'Yine de Başlat',
        tone: errors.length > 0 ? 'danger' : 'primary',
        iconName: 'alert',
        message: messageHtml,
      });

      return !!proceed;
    } catch (e) {
      // Preflight API error should never block server start
      return true;
    }
  }

async function serverAction(kind, preselectedChannels = null) {
    let chosenChannels = preselectedChannels;
    if (!chosenChannels) {
      if (kind === 'start') {
        chosenChannels = await chooseChannelsModal();
        if (!chosenChannels) return;
      } else if (kind === 'stop') {
        chosenChannels = await chooseStopChannelsModal();
        if (!chosenChannels) return;
      }
    }
    const t = SERVER.tokens;
    const texts = {
      start: ['Sunucu başlatılsın mı?', t.start, 'Başlat', 'primary'],
      stop: ['Sunucu durdurulsun mu?', t.stop, 'Sunucuyu durdur', 'danger'],
      restart: ['Sunucu yeniden başlatılsın mı?', `${t.stop}  →  ${t.start}`, 'Yeniden başlat', 'primary'],
    };
    const [title, cmd, confirmText, tone] = texts[kind];
    let force = false;
    if (kind !== 'start' && ME.confirm_critical) {
      const conns = STATUS?.metrics?.connections;
      let confirmMsg = `Tüm kanallar kapanacak${conns ? ` ve <strong>${conns}</strong> aktif bağlantı kesilecek` : ''}. Çalışacak komut:<code class="code-block">${esc(cmd)}</code>`;
      const perChannel = chosenChannels && chosenChannels !== 'all';
      if (perChannel) {
        const chList = chosenChannels.split(' ').map(c => 'CH' + c).join(' ve ');
        confirmMsg = `${chList} kapatılacak, auth ve db çalışmaya devam edecek.${conns ? ` ${conns} oyuncunun bağlantısı kesilecek.` : ''}`;
      }
      // Kanal bazlı kapatmada kapatma biçimi seçilebilir: güvenli SIGINT, veya yanıt vermezse zorla.
      const fields = perChannel ? [{
        name: 'mode', label: 'Kapatma biçimi', value: 'safe',
        options: [
          { value: 'safe', label: 'Güvenli kapat (SIGINT — çekirdek kaydını yazıp kapanır)' },
          { value: 'force', label: 'Yanıt vermezse zorla kapat (kill -9)' },
        ],
        hint: 'Güvenli kapatma her çekirdek için ayarlanan süre kadar bekler; işlem arka planda sürer.',
      }] : null;
      const res = await dialog({
        title, confirmText, tone, iconName: 'alert',
        message: confirmMsg, fields,
      });
      if (!res) return;
      if (fields) force = res.mode === 'force';
    }
        if (kind === 'start' || kind === 'restart') {
      const preflightOk = await runPreflightModal(chosenChannels || 'all');
      if (!preflightOk) return;
    }
Status.acting = true;
    renderServerChrome();
    try {
      let r;
      const body = { action: kind };
      if (chosenChannels) {
        body.channels = chosenChannels;
      }
      if (force) body.force = true;
      // start / stop scripts that are menus ("how many channels?"): ask, remember the last answer
      for (let round = 0; round < 3 && !r; round++) {
        try {
          r = await Api.post('control', body);
        } catch (e) {
          if (e.code !== 'start_input_required') throw e;
          const which = e.extra.which || 'start';
          const saved = store.get('m2-input-' + which, null);
          const opts = e.extra.options || [];
          const v = await dialog({
            title: which === 'stop' ? 'Kapatma betiği soruyor' : 'Başlatma betiği soruyor', iconName: which === 'stop' ? 'square' : 'play',
            confirmText: 'Devam', tone: which === 'stop' ? 'danger' : 'primary',
            message: `<code class="code-block">${esc(e.extra.question || '')}</code><span class="muted sm">${esc(e.extra.script || '')}</span>`,
            fields: [opts.length
              ? { name: 'input', label: 'Seçim', options: opts.map(o => ({ value: o.value, label: o.label })),
                value: opts.some(o => o.value === saved) ? saved : (which === 'stop' && opts.find(o => /t[uü]m|all|hepsi/i.test(o.label))?.value) || opts[0].value }
              : { name: 'input', label: 'Cevap', value: saved || '', placeholder: 'ör. 2' }],
          });
          if (!v || !v.input) return;
          store.set('m2-input-' + which, v.input);
          body['input_' + which] = v.input;
        }
      }
      if (!r) return;
      const startMsg = chosenChannels && chosenChannels !== 'all'
        ? `Başlatma komutu sunucuda çalışıyor (Seçilen Kanallar: ${chosenChannels}).`
        : 'Başlatma komutu sunucuda çalışıyor. Servisler sırayla açılacak.';
      const stopMsg = chosenChannels && chosenChannels !== 'all'
        ? `Kapatma arka planda sürüyor (CH: ${chosenChannels}${r.timeout_sec ? `, çekirdek başına en fazla ${r.timeout_sec} sn` : ''}). Çıktıdan ilerlemeyi izleyebilirsiniz.`
        : 'Kapatma komutu sunucuda çalışıyor.';
      toastAction(kind === 'start' ? startMsg : kind === 'stop' ? stopMsg : 'Yeniden başlatma sürüyor (kapatma → 10 sn bekleme → başlatma).',
        { title: 'Komut gönderildi', type: 'success', action: 'Çıktıyı gör', onAction: () => showOutput('Komut çıktısı', '', { job: r.job, sub: cmd }) });
      Status.boost(kind === 'restart' ? 20 : 14);
      Activity.load();
    } catch (e) { fail(e); } finally {
      Status.acting = false;
      renderServerChrome();
    }
  }
  $$('[data-action]').forEach(b => b.addEventListener('click', () => { if (!b.disabled) serverAction(b.dataset.action); }));
  $('#btn-svc-start-chan')?.addEventListener('click', () => serverAction('start'));
  $('#btn-svc-stop-chan')?.addEventListener('click', () => serverAction('stop'));
  $('#channel-strip')?.addEventListener('click', async e => {
    const pill = e.target.closest('[data-start-chan]');
    if (!pill) return;
    const num = parseInt(pill.dataset.startChan, 10);
    const isOnline = pill.classList.contains('is-online');
    if (isOnline) {
      const choice = await dialog({
        title: `CH ${num} Yönetimi`,
        message: `Kanal ${num} şu anda aktif çalışıyor. Yapmak istediğiniz işlemi seçin:`,
        confirmText: 'İşlemi Uygula',
        cancelText: 'Vazgeç',
        tone: 'primary',
        iconName: 'server',
        fields: [{
          name: 'action',
          label: 'İşlem',
          options: [
            { value: 'stop', label: 'Bu kanalı kapat' },
            { value: 'restart', label: 'Bu kanalı yeniden başlat' }
          ],
          value: 'stop'
        }]
      });
      if (!choice || !choice.action) return;
      serverAction(choice.action, String(num));
    } else {
      serverAction('start', String(num));
    }
  });

  /* ---------- quick actions ---------- */
  const Quick = {
    items: [
      { id: 'quest', icon: 'code', tone: 'primary', title: 'Quest derle', cmd: () => 'sh admin.sh 4', out: true },
      { id: 'clear', icon: 'eraser', tone: 'warning', title: 'Logları temizle', cmd: () => SERVER.tokens?.clear || 'sh admin.sh 3', out: true },
      { id: 'backup', icon: 'archive', tone: 'success', title: 'Oyun & DB yedeği', cmd: () => 'sh admin.sh 5', job: true },
      { id: 'fullrestart', icon: 'refresh', tone: 'danger', title: 'Tam yeniden başlat', cmd: () => 'sh admin.sh 2 && 1', job: true },
      { id: 'cores', icon: 'alert', tone: 'danger', title: 'Çökme kontrolü (.core)', cmd: () => 'find *.core', out: true },
      { id: 'pkg_install', icon: 'package', tone: 'primary', title: 'Gerekli paketleri kur', cmd: () => 'pkg install -y ...', job: true },
    ],
    render() {
      if (!SERVER) return;
      $('#quick').innerHTML = this.items.map(q => `<button class="quick__item" data-quick="${q.id}" title="${esc(q.cmd(SERVER.tokens))}"${SERVER.configured ? '' : ' disabled'}>
          <span class="quick__icon tone-${q.tone}">${icon(q.icon)}</span>
          <span class="quick__text"><strong>${q.title}</strong><code>${esc(q.cmd(SERVER.tokens))}</code></span>
          <span class="spinner"></span></button>`).join('');
    },
    async run(id) {
      const q = this.items.find(x => x.id === id);
      const btn = $(`[data-quick="${id}"]`);
      if (!q || btn.classList.contains('is-busy')) return;
      btn.classList.add('is-busy');
      try {
        const r = id === 'clear' ? await Api.post('control', { action: 'clear' }) : await Api.post('control/quick', { id });
        if (r.already_installed) {
          const force = await dialog({
            title: 'Paketler Zaten Kurulu',
            message: `${esc(r.message)}<br><br><span class="muted sm">Gerekli tüm paketler sunucunuzda kurulu olduğu için tekrar kurulum yapılması önerilmez. Yine de zorla yeniden kurmak ister misiniz?</span>`,
            iconName: 'package',
            tone: 'primary',
            confirmText: 'Yine de Kur',
            cancelText: 'Vazgeç (Önerilen)',
          });
          if (force) {
            btn.classList.add('is-busy');
            const rForce = await Api.post('control/quick', { id, force: true });
            if (rForce.job) toastAction('Paket kurulumu arka planda başlatıldı.', { title: q.title, type: 'success', action: 'Çıktıyı gör', onAction: () => showOutput(q.title, '', { job: rForce.job }) });
          }
          return;
        }
        if (r.output !== undefined) showOutput(q.title, r.output, { sub: q.cmd(SERVER.tokens) });
        if (r.job) toastAction('İşlem arka planda sürüyor.', { title: q.title, type: 'success', action: 'Çıktıyı gör', onAction: () => showOutput(q.title, '', { job: r.job }) });
        Activity.load();
      } catch (e) { fail(e, q.title); } finally {
        btn.classList.remove('is-busy');
      }
    },
  };
  $('#quick').addEventListener('click', e => { const b = e.target.closest('[data-quick]'); if (b) Quick.run(b.dataset.quick); });

  /* ---------- activity / audit labels ---------- */
  const ACTION_TEXT = {
    'auth.login': 'giriş yaptı', 'auth.logout': 'çıkış yaptı', 'auth.locked': 'hesabı kilitlendi (çok fazla hatalı deneme)',
    'auth.google_linked': 'Google hesabını bağladı', 'auth.google_unknown': 'tanımsız Google hesabıyla girmeye çalıştı', 'auth.recovery_code_used': 'yedek kodla giriş yaptı',
    'server.start': 'sunucuyu başlattı', 'server.stop': 'sunucuyu durdurdu', 'server.restart': 'sunucuyu yeniden başlattı', 'server.clear': 'temizlik çalıştırdı',
    'server.connection': 'bağlantı ayarlarını değiştirdi', 'server.profile': 'dizin yapısını değiştirdi', 'server.test': 'bağlantıyı test etti', 'server.host_key_trusted': 'sunucu kimliğini onayladı',
    'service.start': 'servisi başlattı', 'service.stop': 'servisi durdurdu', 'service.restart': 'servisi yeniden başlattı',
    'quick.quest': 'questleri derledi', 'quick.backup': 'oyun yedeği aldı', 'quick.cores': 'core dosyalarını taradı',
    'files.write': 'dosyayı düzenledi', 'files.create': 'dosya oluşturdu', 'files.mkdir': 'klasör oluşturdu', 'files.rename': 'yeniden adlandırdı',
    'files.chmod': 'izinleri değiştirdi', 'files.delete': 'sildi', 'files.upload': 'dosya yükledi', 'files.download': 'dosya indirdi', 'files.log_clear': 'log dosyasını temizledi',
    'terminal.open': 'terminal oturumu açtı',
    'user.create': 'kullanıcı oluşturdu', 'user.update': 'kullanıcıyı güncelledi', 'user.delete': 'kullanıcıyı sildi', 'user.password_reset': 'kullanıcının şifresini sıfırladı',
    'user.2fa_reset': 'kullanıcının 2FA’sını sıfırladı', 'user.unlock': 'kullanıcının kilidini açtı',
    'me.password': 'şifresini değiştirdi', 'me.avatar': 'profil fotoğrafını değiştirdi', 'me.2fa_enabled': 'iki adımlı doğrulamayı açtı', 'me.2fa_disabled': 'iki adımlı doğrulamayı kapattı', 'me.recovery_regenerated': 'yedek kodlarını yeniledi',
    'settings.security': 'güvenlik ayarlarını değiştirdi', 'settings.google': 'Google giriş ayarlarını değiştirdi', 'install.finish': 'kurulumu tamamladı',
  };
  const ACTION_TONE = a => a.startsWith('auth.locked') || a.endsWith('.stop') || a.endsWith('.delete') || a === 'auth.google_unknown' ? 'danger'
    : a.startsWith('server.') || a.startsWith('service.') ? 'success' : a.startsWith('files.') ? 'info' : a.startsWith('user.') || a.startsWith('settings.') ? 'warning' : 'neutral';
  const ACTION_ICON = a => ({ auth: 'key', server: 'server', service: 'server', quick: 'zap', files: 'file', terminal: 'terminal', user: 'users', me: 'user', settings: 'settings', install: 'check' })[a.split('.')[0]] || 'activity';

  function activityHTML(e) {
    const who = { display_name: e.display_name || e.username || 'Sistem', avatar_url: e.avatar_url, initials: (e.display_name || e.username || '?').slice(0, 2).toUpperCase() };
    const maskedTarget = e.target ? maskIpText(e.target) : '';
    const maskedIp = e.ip ? maskIpText(e.ip) : '';
    return `<li>
      ${avatarHTML(who, 'avatar--sm')}
      <div><p><strong>${esc(who.display_name)}</strong> ${esc(ACTION_TEXT[e.action] || e.action)}${maskedTarget ? ` <code class="act-target">${esc(maskedTarget)}</code>` : ''}</p>
      <time title="${new Date(e.created_at * 1000).toLocaleString('tr-TR')}">${timeAgo(e.created_at)}${maskedIp ? ' · ' + esc(maskedIp) : ''}</time></div>
    </li>`;
  }

  const Activity = {
    entries: [],
    render() {
      const el = $('#activity');
      if (el) el.innerHTML = this.entries.length ? this.entries.map(activityHTML).join('') : '<li class="muted sm">Henüz işlem yok.</li>';
    },
    async load() {
      if (!can('dashboard')) return;
      try {
        const r = await Api.get('activity', null, { passive: true });
        this.entries = r.entries;
        this.render();
        const lastSeen = store.get('m2-activity-seen', 0);
        $('#notif-btn').classList.toggle('has-dot', r.entries.some(e => e.id > lastSeen && e.user_id !== ME.id));
      } catch { /* dashboard keeps working without it */ }
    },
  };
  $('#notif-btn').addEventListener('click', e => {
    const header = `<div class="menu__head"><strong>Son işlemler</strong>${can('audit.view') ? '<a class="link sm" href="#users" data-goto-audit>Tümü</a>' : ''}</div>
      <ul class="activity activity--menu">${Activity.entries.length ? Activity.entries.map(activityHTML).join('') : '<li class="muted sm">Henüz işlem yok.</li>'}</ul>`;
    openMenu(e.currentTarget, [], { header, cls: 'menu--notifs' });
    if (Activity.entries[0]) store.set('m2-activity-seen', Activity.entries[0].id);
    $('#notif-btn').classList.remove('has-dot');
  });
  document.addEventListener('click', e => {
    if (!e.target.closest('[data-goto-audit]')) return;
    e.preventDefault();
    closeMenu();
    go('users');
    setTimeout(() => Users.tab('audit'), 80);
  });

  $('#user-btn').addEventListener('click', e => {
    const header = `<div class="menu__head menu__user">${avatarHTML(ME)}<div><strong>${esc(ME.display_name)}</strong><small>${esc(ME.username)} · ${esc(ME.role_label)}</small></div></div>`;
    openMenu(e.currentTarget, [
      { icon: 'user', label: 'Hesabım', run: () => go('account') },
      { icon: 'settings', label: 'Ayarlar', run: () => go('settings') },
      { icon: 'moon', label: 'Temayı değiştir', run: () => Theme.toggle() },
      { icon: 'command', label: 'Komut paleti', kbd: 'Ctrl K', run: openPalette },
      '-',
      { icon: 'logout', label: 'Çıkış yap', danger: true, run: logout },
    ], { header });
  });

  /* =====================================================================
     File manager (SFTP)
     ===================================================================== */
  const fmBody = $('#fm-body');
  const kindOf = it => {
    if (it.type === 'dir') return 'dir';
    const n = it.name.toLowerCase();
    if (n.endsWith('.py')) return 'py';
    if (n.endsWith('.lua')) return 'lua';
    if (n.endsWith('.quest') || n === 'quest_functions' || n === 'locale_list') return 'quest';
    if (n.endsWith('.sh') || n.endsWith('.bash')) return 'sh';
    if (/\.(gz|tar|zip|tgz|7z|bz2|xz|rar)$/.test(n)) return 'arc';
    if (/\.sql$/.test(n) || n.endsWith('.sql')) return 'sql';
    if (n.endsWith('.json')) return 'json';
    if (/\.(xml|html|htm)$/.test(n)) return 'xml';
    if (/\.(cpp|c|h|hpp|cc|cxx)$/.test(n)) return 'cpp';
    if (/\.(md|markdown)$/.test(n)) return 'md';
    if (/\.(yml|yaml)$/.test(n)) return 'yaml';
    if (n === 'config' || n === 'cmd' || n.startsWith('.') || /\.(conf|cfg|ini)$/.test(n) || n === 'conf.txt') return 'cfg';
    if (it.exec || n.endsWith('.core') || /\.(so|o|a)$/.test(n)) return 'bin';
    return 'txt';
  };
  const KIND_ICON = { dir: 'folder', py: 'code', lua: 'code', quest: 'code', cpp: 'code', sh: 'terminal', arc: 'archive', bin: 'cpu', sql: 'database', cfg: 'settings', json: 'file-text', xml: 'code', md: 'file-text', yaml: 'settings', txt: 'file' };
  const ficon = k => `<span class="ficon ficon--${k}">${icon(KIND_ICON[k])}</span>`;
  const joinPath = (a, b) => (a === '/' ? '' : a) + '/' + b;
  const fmtDate = t => {
    if (!t) return '—';
    const d = new Date(t * 1000), n = new Date();
    const time = d.toLocaleTimeString('tr-TR', { hour: '2-digit', minute: '2-digit' });
    if (d.toDateString() === n.toDateString()) return 'Bugün ' + time;
    const y = new Date(n); y.setDate(n.getDate() - 1);
    if (d.toDateString() === y.toDateString()) return 'Dün ' + time;
    return d.toLocaleDateString('tr-TR', { day: '2-digit', month: 'short', year: 'numeric' });
  };
  const EDITOR_MAX = 2 * 1024 * 1024;

  const FM = {
    path: null,
    root: '',
    items: [],
    sel: new Set(),
    sort: { key: 'name', dir: 1 },
    req: 0,

    async cd(path) {
      const id = ++this.req;
      $('#fm-loading').hidden = false;
      fmBody.style.opacity = '.45';
      try {
        const r = await Api.get('files/list', { path });
        if (id !== this.req) return;
        this.path = r.path;
        this.root = r.root;
        this.home = r.home || r.root;
        $('#fm-home').hidden = this.root === this.home;
        $('#fm-goto').hidden = this.root === this.home;
        this.items = r.items;
        this.sel.clear();
        $('#fm-search').value = '';
        this.render();
        if (r.truncated) toast('Bu klasörde çok fazla dosya var; ilk 5000 tanesi gösteriliyor.', { type: 'warning' });
      } catch (e) {
        if (id !== this.req) return;
        if (this.path === null) {
          this.items = [];
          this.render(e.message);
        } else {
          fail(e);
        }
      } finally {
        if (id === this.req) {
          $('#fm-loading').hidden = true;
          fmBody.style.opacity = '';
        }
      }
    },
    reload() { return this.cd(this.path ?? ''); },
    find(name) { return this.items.find(i => i.name === name); },
    visible() {
      const q = $('#fm-search').value.trim().toLocaleLowerCase('tr');
      const { key, dir } = this.sort;
      return this.items
        .filter(i => !q || i.name.toLocaleLowerCase('tr').includes(q))
        .sort((a, b) => {
          if ((a.type === 'dir') !== (b.type === 'dir')) return a.type === 'dir' ? -1 : 1;
          const v = key === 'size' ? (a.size || 0) - (b.size || 0) : key === 'mtime' ? a.mtime - b.mtime : a.name.localeCompare(b.name, 'tr', { numeric: true });
          return v * dir;
        });
    },
    render(error) {
      const list = this.visible();
      const q = $('#fm-search').value.trim();
      const rows = [];
      if (this.path && this.path !== this.root && !q) {
        rows.push(`<tr class="is-parent"><td class="col-check"></td><td colspan="5"><button class="fname" data-up>${ficon('dir')}<span class="fname__text"><span class="fname__name">..</span><span class="fname__meta muted">Üst klasör</span></span></button></td></tr>`);
      }
      const write = can('files.write');
      list.forEach(it => {
        const k = kindOf(it);
        const sel = this.sel.has(it.name);
        rows.push(`<tr class="${sel ? 'is-selected' : ''}" data-name="${esc(it.name)}">
          <td class="col-check"><input type="checkbox" class="check" data-check ${sel ? 'checked' : ''} aria-label="${esc(it.name)} seç"></td>
          <td><button class="fname" data-open title="${esc(it.name)}">${ficon(k)}<span class="fname__text"><span class="fname__name">${esc(it.name)}${it.link ? ' <span class="badge badge--outline">bağlantı</span>' : ''}</span><span class="fname__meta muted show-sm">${it.type === 'dir' ? 'Klasör' : fmtBytes(it.size)} · ${fmtDate(it.mtime)}</span></span></button></td>
          <td class="hide-sm mono muted">${it.type === 'dir' ? '—' : fmtBytes(it.size)}</td>
          <td class="hide-md"><span class="perm" title="${it.mode}">${it.perm}</span></td>
          <td class="hide-sm muted">${fmtDate(it.mtime)}</td>
          <td class="ta-r"><button class="icon-btn icon-btn--sm" data-menu aria-label="${esc(it.name)} işlemleri" aria-haspopup="menu">${icon('more')}</button></td>
        </tr>`);
      });
      fmBody.innerHTML = rows.join('');

      $('#fm-empty').hidden = list.length > 0;
      $('#fm-empty-title').textContent = error ? 'Klasör açılamadı' : q ? 'Sonuç bulunamadı' : 'Bu klasör boş';
      $('#fm-empty-text').textContent = error || (q ? `“${q}” ile eşleşen dosya yok.` : write ? 'Dosya yüklemek için sürükleyip bırakın veya “Yükle”ye tıklayın.' : '');

      const crumbs = $('#crumbs');
      if (this.path) {
        const full = this.root === '/';
        const rel = (full ? this.path : this.path.slice(this.root.length)).split('/').filter(Boolean);
        let acc = full ? '' : this.root;
        let html = full
          ? `<button class="crumb" data-path="/" title="Sunucunun kökü">${icon('drive')}/</button>`
          : `<button class="crumb" data-path="${esc(this.root)}" title="Oyun kök dizini">${icon('home')}${esc(this.root)}</button>`;
        rel.forEach(s => { acc += '/' + s; html += `${icon('chevron-right', 'crumb__sep')}<button class="crumb" data-path="${esc(acc)}">${esc(s)}</button>`; });
        crumbs.innerHTML = html;
        crumbs.scrollLeft = 1e4;
      }
      $('#dz-path').textContent = this.path || '';
      const dirs = this.items.filter(i => i.type === 'dir').length;
      const total = this.items.reduce((s, i) => s + (i.size || 0), 0);
      $('#fm-info').textContent = this.path ? `${dirs} klasör, ${this.items.length - dirs} dosya · ${fmtBytes(total)}` : '';
      $('#fm-target').textContent = SERVER?.configured ? `sftp://${SERVER.connection.username}@${SERVER.connection.host}` : '';
      $$('.th-sort').forEach(b => {
        const on = b.dataset.sort === this.sort.key;
        b.classList.toggle('is-active', on);
        b.classList.toggle('is-desc', on && this.sort.dir < 0);
      });
      this.updateSel();
    },
    updateSel() {
      const visible = this.visible().map(i => i.name);
      [...this.sel].forEach(n => { if (!this.find(n)) this.sel.delete(n); });
      const n = this.sel.size;
      $('#selbar').hidden = n === 0;
      $('#sel-count').textContent = `${n} öğe seçildi`;
      const all = $('#check-all');
      const selVisible = visible.filter(v => this.sel.has(v)).length;
      all.checked = visible.length > 0 && selVisible === visible.length;
      all.indeterminate = selVisible > 0 && selVisible < visible.length;
      $$('tr[data-name]', fmBody).forEach(tr => {
        const on = this.sel.has(tr.dataset.name);
        tr.classList.toggle('is-selected', on);
        const c = $('[data-check]', tr);
        if (c) c.checked = on;
      });
    },
  };

  function openItem(it) {
    const path = joinPath(FM.path, it.name);
    if (it.type === 'dir') return FM.cd(path);
    if (kindOf(it) === 'arc' || kindOf(it) === 'bin' || it.size > EDITOR_MAX) return download(path, it.size);
    Editor.open(path, it);
  }

  function itemMenu(it) {
    const path = joinPath(FM.path, it.name);
    const write = can('files.write');
    return [
      it.type === 'dir' ? { icon: 'folder', label: 'Aç', run: () => FM.cd(path) } : { icon: 'code', label: write ? 'Düzenle' : 'Görüntüle', run: () => Editor.open(path, it) },
      it.type !== 'dir' && { icon: 'download', label: 'İndir', run: () => download(path, it.size) },
      it.type === 'dir' && can('terminal') && { icon: 'terminal', label: 'Terminalde aç', run: () => { go('terminal'); Term.whenReady(() => Term.run(`cd ${path} && ls -la`)); } },
      write && { icon: 'edit', label: 'Yeniden adlandır', run: () => rename(it) },
      write && { icon: 'lock', label: 'İzinleri değiştir', run: () => chmod(it) },
      { icon: 'copy', label: 'Yolu kopyala', run: () => copyText(path, 'Yol panoya kopyalandı') },
      write && '-',
      write && { icon: 'trash', label: 'Sil', danger: true, run: () => removeItems([it]) },
    ];
  }

  fmBody.addEventListener('click', e => {
    if (e.target.closest('[data-up]')) return FM.cd(FM.path.slice(0, FM.path.lastIndexOf('/')) || '/');
    const tr = e.target.closest('tr[data-name]');
    if (!tr) return;
    const it = FM.find(tr.dataset.name);
    if (!it) return;
    const m = e.target.closest('[data-menu]');
    if (m) return openMenu(m, itemMenu(it));
    if (e.target.closest('[data-open]')) return openItem(it);
  });
  fmBody.addEventListener('change', e => {
    if (!e.target.matches('[data-check]')) return;
    const name = e.target.closest('tr').dataset.name;
    e.target.checked ? FM.sel.add(name) : FM.sel.delete(name);
    FM.updateSel();
  });
  fmBody.addEventListener('contextmenu', e => {
    const tr = e.target.closest('tr[data-name]');
    if (!tr) return;
    e.preventDefault();
    openMenu($('[data-menu]', tr), itemMenu(FM.find(tr.dataset.name)));
  });
  $('#check-all').addEventListener('change', e => {
    FM.visible().forEach(i => (e.target.checked ? FM.sel.add(i.name) : FM.sel.delete(i.name)));
    FM.updateSel();
  });
  $('#crumbs').addEventListener('click', e => { const b = e.target.closest('[data-path]'); if (b) FM.cd(b.dataset.path); });
  $$('.th-sort').forEach(b => b.addEventListener('click', () => {
    const k = b.dataset.sort;
    FM.sort = { key: k, dir: FM.sort.key === k ? -FM.sort.dir : (k === 'name' ? 1 : -1) };
    FM.render();
  }));
  $('#fm-search').addEventListener('input', () => FM.render());
  $('#fm-refresh').addEventListener('click', e => withLoading(e.currentTarget, async () => {
    await FM.reload();
    toast('Dosya listesi güncellendi.', { type: 'success', timeout: 2000 });
  }));
  $('#fm-home').addEventListener('click', () => FM.cd(FM.home || ''));
  $('#fm-goto').addEventListener('click', async () => {
    const v = await dialog({ title: 'Klasöre git', confirmText: 'Git', iconName: 'folder', input: { label: 'Tam yol', value: FM.path || '/', placeholder: '/usr/home', mono: true } });
    if (v) FM.cd(v);
  });
  $('#sel-clear').addEventListener('click', () => { FM.sel.clear(); FM.updateSel(); });
  $('#sel-delete').addEventListener('click', () => removeItems([...FM.sel].map(n => FM.find(n)).filter(Boolean)));
  $('#sel-download').addEventListener('click', async () => {
    const files = [...FM.sel].map(n => FM.find(n)).filter(i => i && i.type !== 'dir');
    if (!files.length) return toast('Klasörler indirilemez; terminalde tar ile arşivleyip indirebilirsiniz.', { type: 'info' });
    for (const f of files) { await download(joinPath(FM.path, f.name), f.size); await wait(400); }
  });

  async function download(path, size) {
    const url = Api.url('files/download', { path });
    if (size > 200 * 1024 * 1024) { location.href = url; return; }   // large: let the browser stream it
    const t = toast(path.split('/').pop(), { title: 'İndiriliyor…', timeout: 0 });
    try {
      const res = await fetch(url, { credentials: 'same-origin' });
      if ((res.headers.get('Content-Type') || '').includes('application/json')) {
        const j = await res.json();
        throw new ApiError(j.error?.code, j.error?.message || 'İndirilemedi.');
      }
      const blob = await res.blob();
      const a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = path.split('/').pop();
      a.click();
      setTimeout(() => URL.revokeObjectURL(a.href), 2000);
    } catch (e) { fail(e, 'İndirme başarısız'); } finally { t.close(); }
  }

  const validName = n => n && !/[\/\0]/.test(n) && n !== '.' && n !== '..';

  $('#fm-newdir').addEventListener('click', async () => {
    const name = await dialog({ title: 'Yeni klasör', input: { label: 'Klasör adı', placeholder: 'yeni_klasor' }, confirmText: 'Oluştur' });
    if (!name) return;
    if (!validName(name)) return toast('Geçersiz klasör adı.', { type: 'danger' });
    try { await Api.post('files/mkdir', { dir: FM.path, name }); toast(`${name} oluşturuldu.`, { type: 'success' }); FM.reload(); } catch (e) { fail(e); }
  });
  $('#fm-newfile').addEventListener('click', async () => {
    const name = await dialog({ title: 'Yeni dosya', input: { label: 'Dosya adı', placeholder: 'ornek.quest', mono: true }, confirmText: 'Oluştur ve düzenle' });
    if (!name) return;
    if (!validName(name)) return toast('Geçersiz dosya adı.', { type: 'danger' });
    try {
      const r = await Api.post('files/create', { dir: FM.path, name });
      await FM.reload();
      Editor.open(r.path, { name });
    } catch (e) { fail(e); }
  });

  async function rename(it) {
    const name = await dialog({ title: 'Yeniden adlandır', input: { label: 'Yeni ad', value: it.name, mono: true }, confirmText: 'Kaydet' });
    if (!name || name === it.name) return;
    if (!validName(name)) return toast('Geçersiz ad.', { type: 'danger' });
    try { await Api.post('files/rename', { path: joinPath(FM.path, it.name), name }); toast(`Yeni ad: ${name}`, { type: 'success' }); FM.reload(); } catch (e) { fail(e); }
  }
  async function chmod(it) {
    const v = await dialog({ title: 'İzinleri değiştir', message: `<span class="mono">${esc(it.name)}</span> · şu an <span class="mono">${it.perm}</span> (${it.mode})`, input: { label: 'Oktal değer (örn. 755)', value: it.mode, mono: true }, confirmText: 'Uygula' });
    if (!v) return;
    if (!/^[0-7]{3,4}$/.test(v)) return toast('3 veya 4 haneli oktal bir değer girin (örn. 644).', { type: 'danger' });
    try { await Api.post('files/chmod', { path: joinPath(FM.path, it.name), mode: v }); toast(`chmod ${v} ${it.name}`, { type: 'success', title: 'İzinler güncellendi' }); FM.reload(); } catch (e) { fail(e); }
  }
  async function removeItems(items) {
    if (!items.length) return;
    const one = items.length === 1;
    const ok = await dialog({
      title: one ? `“${items[0].name}” silinsin mi?` : `${items.length} öğe silinsin mi?`,
      message: `${items.some(i => i.type === 'dir') ? 'Klasörler içerikleriyle birlikte silinir. ' : ''}Bu işlem geri alınamaz.`,
      confirmText: 'Kalıcı olarak sil', tone: 'danger', iconName: 'trash',
    });
    if (!ok) return;
    try {
      const r = await Api.post('files/delete', { paths: items.map(i => joinPath(FM.path, i.name)) });
      if (r.deleted.length) toast(one ? `${items[0].name} silindi.` : `${r.deleted.length} öğe silindi.`, { type: 'success' });
      r.failed.forEach(f => toast(`${f.path.split('/').pop()}: ${f.error}`, { type: 'danger', title: 'Silinemedi' }));
      FM.reload();
    } catch (e) { fail(e); }
  }

  /* ---------- chunked upload with progress ---------- */
  const CHUNK = 4 * 1024 * 1024;
  const fileInput = $('#file-input');
  $('#fm-upload').addEventListener('click', () => fileInput.click());
  fileInput.addEventListener('change', () => { uploadFiles([...fileInput.files]); fileInput.value = ''; });

  const uploadId = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), b => b.toString(16).padStart(2, '0')).join('');

  async function uploadFiles(files) {
    if (!files.length || !can('files.write')) return;
    const dest = FM.path;
    const total = files.reduce((s, f) => s + f.size, 0);
    const t = toast(`${files.length === 1 ? files[0].name : files.length + ' dosya'} · ${fmtBytes(total)} → ${dest}`, { title: 'Yükleniyor…', timeout: 0 });
    const bar = document.createElement('div');
    bar.className = 'toast__progress';
    bar.innerHTML = '<span></span>';
    $('.toast__body', t.el).appendChild(bar);
    let done = 0;
    let okCount = 0;
    for (const f of files) {
      let overwrite = false;
      for (let attempt = 0; attempt < 2; attempt++) {
        try {
          await uploadOne(f, dest, overwrite, loaded => {
            bar.firstChild.style.width = Math.min(100, ((done + loaded) / Math.max(total, 1)) * 100) + '%';
          });
          okCount++;
          break;
        } catch (e) {
          if (e.code === 'exists' && !overwrite) {
            overwrite = await dialog({ title: `“${f.name}” zaten var`, message: 'Sunucudaki dosyanın üzerine yazılsın mı?', confirmText: 'Üzerine yaz', tone: 'danger', iconName: 'alert' });
            if (overwrite) continue;
          } else {
            fail(e, `${f.name} yüklenemedi`);
          }
          break;
        }
      }
      done += f.size;
    }
    t.close();
    if (okCount) toast(`${okCount} dosya ${dest} konumuna yüklendi.`, { type: 'success', title: 'Yükleme tamamlandı' });
    if (FM.path === dest) FM.reload();
  }

  async function uploadOne(file, dir, overwrite, onProgress) {
    const id = uploadId();
    const chunks = Math.max(1, Math.ceil(file.size / CHUNK));
    for (let i = 0; i < chunks; i++) {
      const fd = new FormData();
      fd.append('upload_id', id);
      fd.append('dir', dir);
      fd.append('name', file.name);
      fd.append('index', String(i));
      fd.append('total', String(chunks));
      fd.append('overwrite', overwrite ? '1' : '0');
      fd.append('chunk', file.slice(i * CHUNK, (i + 1) * CHUNK), 'chunk');
      // A dropped connection (Cloudflare, Wi-Fi, mobile) retries the same chunk; the server
      // recognises repeats, so nothing is written twice.
      for (let attempt = 1, waited = 0; ; attempt++) {
        try {
          const r = await Api.upload('files/upload', fd, loaded => onProgress(i * CHUNK + loaded));
          if (r.finishing) { // the first request is still copying the file to the game server
            if ((waited += 3) > 900) throw new ApiError('timeout', 'Sunucuya aktarım çok uzun sürdü.');
            await new Promise(res => setTimeout(res, 3000));
            continue;
          }
          break;
        } catch (e) {
          const transient = e.code === 'network' || (e.code === 'bad_response' && (!e.status || e.status >= 500));
          if (!transient || attempt >= 6) throw e;
          await new Promise(res => setTimeout(res, 1500 * attempt));
        }
      }
    }
    onProgress(file.size);
  }

  const fmCard = $('#fm');
  let dragDepth = 0;
  const hasFiles = e => [...(e.dataTransfer?.types || [])].includes('Files');
  fmCard.addEventListener('dragenter', e => { if (!hasFiles(e) || !can('files.write')) return; e.preventDefault(); dragDepth++; fmCard.classList.add('is-drag'); });
  fmCard.addEventListener('dragover', e => { if (hasFiles(e)) e.preventDefault(); });
  fmCard.addEventListener('dragleave', () => { if (--dragDepth <= 0) { dragDepth = 0; fmCard.classList.remove('is-drag'); } });
  fmCard.addEventListener('drop', e => {
    e.preventDefault();
    dragDepth = 0;
    fmCard.classList.remove('is-drag');
    if (can('files.write')) uploadFiles([...e.dataTransfer.files].filter(f => f.size > 0 || f.type));
  });
  window.addEventListener('dragover', e => { if (hasFiles(e)) e.preventDefault(); });
  window.addEventListener('drop', e => { if (hasFiles(e)) e.preventDefault(); });

  /* =====================================================================
     Syntax Highlighter Engine
     ===================================================================== */
  const Syntax = {
    highlight(code, lang, showWs = false) {
      if (!code) return '';
      const escHtml = s => {
        let res = s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
        if (showWs) {
          res = res.replace(/\t/g, '<span class="hl-tab">\t</span>').replace(/ /g, '<span class="hl-space"> </span>');
        }
        return res;
      };
      let patterns = [];

      if (lang === 'py') {
        patterns = [
          { type: 'comment', rx: /#[^\n]*/ },
          { type: 'string', rx: /(?:"""[\s\S]*?"""|'''[\s\S]*?'''|"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*')/ },
          { type: 'keyword', rx: /\b(?:def|class|import|from|return|if|elif|else|for|while|try|except|finally|with|as|pass|break|continue|yield|lambda|global|nonlocal|raise|assert|async|await|None|True|False|and|or|not|in|is)\b/ },
          { type: 'function', rx: /\b[a-zA-Z_]\w*(?=\s*\()/ },
          { type: 'builtin', rx: /\b(?:print|len|range|int|str|float|list|dict|set|tuple|open|type|super|isinstance|sum|min|max|enumerate|zip|all|any)\b/ },
          { type: 'number', rx: /\b(?:\d+\.?\d*|0x[0-9a-fA-F]+)\b/ },
        ];
      } else if (lang === 'lua') {
        patterns = [
          { type: 'comment', rx: /(?:--\[\[[\s\S]*?\]\]|--[^\n]*)/ },
          { type: 'string', rx: /(?:"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*'|\[\[[\s\S]*?\]\])/ },
          { type: 'keyword', rx: /\b(?:and|break|do|else|elseif|end|false|for|function|goto|if|in|local|nil|not|or|repeat|return|then|true|until|while)\b/ },
          { type: 'builtin', rx: /\b(?:assert|collectgarbage|dofile|error|getmetatable|ipairs|load|loadfile|next|pairs|pcall|print|rawequal|rawget|rawlen|rawset|require|select|setmetatable|tonumber|tostring|type|xpcall|string|table|math|io|os|debug|bit32|utf8|coroutine)\b/ },
          { type: 'property', rx: /\b(?:pc|npc|item|d|game|q|party|guild|arena|oxevent|building|affect|ds)\b/ },
          { type: 'function', rx: /\b[a-zA-Z_]\w*(?=\s*[\(:])/ },
          { type: 'number', rx: /\b(?:\d+\.?\d*|0x[0-9a-fA-F]+)\b/ },
        ];
      } else if (lang === 'quest') {
        patterns = [
          { type: 'comment', rx: /(?:--\[\[[\s\S]*?\]\]|--[^\n]*)/ },
          { type: 'string', rx: /(?:"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*'|\[\[[\s\S]*?\]\])/ },
          { type: 'keyword', rx: /\b(?:quest|state|when|begin|end|with|if|then|else|elseif|for|while|repeat|until|return|break|function|local|nil|true|false|and|or|not)\b/ },
          { type: 'builtin', rx: /\b(?:say|say_title|say_reward|say_item|notice|notice_all|notice_multiline|chat|syschat|select|select2|input|wait|letter|send_letter|clear_letter|set_skin|setdelay|setbg|addimage|addmapsignal|clearmapsignal|set_state|setstate|restart_quest|complete_quest)\b/ },
          { type: 'property', rx: /\b(?:pc|npc|item|d|game|q|party|guild|arena|oxevent|building|affect|ds)\b/ },
          { type: 'function', rx: /\b[a-zA-Z_]\w*(?=\s*[\(:])/ },
          { type: 'number', rx: /\b(?:\d+\.?\d*|0x[0-9a-fA-F]+)\b/ },
        ];
      } else if (lang === 'sh') {
        patterns = [
          { type: 'comment', rx: /#[^\n]*/ },
          { type: 'string', rx: /(?:"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*')/ },
          { type: 'variable', rx: /\$[a-zA-Z_0-9{}]+/ },
          { type: 'keyword', rx: /\b(?:if|then|else|elif|fi|case|esac|for|while|until|do|done|in|function|select|time|return|exit|echo|printf|cd|sh|bash|python3|python|kill|sleep)\b/ },
          { type: 'number', rx: /\b\d+\b/ },
        ];
      } else if (lang === 'sql') {
        patterns = [
          { type: 'comment', rx: /(?:--[^\n]*|\/\*[\s\S]*?\*\/)/ },
          { type: 'string', rx: /(?:'(?:''|\\.|[^'\\])*'|"(?:\\.|[^"\\])*")/ },
          { type: 'keyword', rx: /\b(?:SELECT|FROM|WHERE|INSERT|INTO|UPDATE|DELETE|JOIN|LEFT|RIGHT|INNER|OUTER|ON|AND|OR|NOT|NULL|ORDER|BY|GROUP|HAVING|LIMIT|OFFSET|AS|CREATE|TABLE|ALTER|DROP|KEY|PRIMARY|FOREIGN|DATABASE|IF|EXISTS|DEFAULT|SET|VALUES|COUNT|MAX|MIN|AVG|SUM)\b/i },
          { type: 'number', rx: /\b\d+\b/ },
        ];
      } else if (lang === 'json') {
        patterns = [
          { type: 'property', rx: /"(?:\\.|[^"\\])*"(?=\s*:)/ },
          { type: 'string', rx: /"(?:\\.|[^"\\])*"/ },
          { type: 'keyword', rx: /\b(?:true|false|null)\b/ },
          { type: 'number', rx: /-?\b\d+\.?\d*(?:[eE][+-]?\d+)?\b/ },
        ];
      } else if (lang === 'cpp') {
        patterns = [
          { type: 'comment', rx: /(?:\/\/[^\n]*|\/\*[\s\S]*?\*\/)/ },
          { type: 'string', rx: /(?:"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*')/ },
          { type: 'preprocessor', rx: /#[a-zA-Z_]\w*/ },
          { type: 'keyword', rx: /\b(?:int|char|bool|float|double|void|unsigned|long|short|const|static|struct|class|enum|public|private|protected|virtual|template|typename|return|if|else|for|while|do|switch|case|break|continue|default|new|delete|sizeof|typedef|using|namespace|nullptr|true|false)\b/ },
          { type: 'function', rx: /\b[a-zA-Z_]\w*(?=\s*\()/ },
          { type: 'number', rx: /\b(?:\d+\.?\d*|0x[0-9a-fA-F]+)\b/ },
        ];
      } else if (lang === 'cfg') {
        patterns = [
          { type: 'comment', rx: /[#;][^\n]*/ },
          { type: 'section', rx: /^\[[^\n\]]+\]/m },
          { type: 'property', rx: /^[a-zA-Z0-9_.-]+(?=\s*[:=])/m },
          { type: 'number', rx: /\b\d+\b/ },
        ];
      }

      if (!patterns.length) return escHtml(code);

      const combined = new RegExp(patterns.map(p => '(' + p.rx.source + ')').join('|'), 'g');
      let html = '';
      let lastIndex = 0;
      let match;

      while ((match = combined.exec(code)) !== null) {
        if (match.index > lastIndex) {
          html += escHtml(code.slice(lastIndex, match.index));
        }
        let type = 'text';
        for (let i = 0; i < patterns.length; i++) {
          if (match[i + 1] !== undefined) {
            type = patterns[i].type;
            break;
          }
        }
        html += `<span class="hl-${type}">${escHtml(match[0])}</span>`;
        lastIndex = combined.lastIndex;
      }
      if (lastIndex < code.length) {
        html += escHtml(code.slice(lastIndex));
      }
      return html;
    }
  };

  /* =====================================================================
     Editor
     ===================================================================== */
  const editor = $('#editor'), edText = $('#ed-text'), edGutter = $('#ed-gutter'), edCode = $('#ed-code'), edHl = $('#ed-hl');
  const ENC_LABEL = { 'utf-8': 'UTF-8', 'windows-1254': 'Windows-1254', cp949: 'CP949', 'iso-8859-9': 'ISO-8859-9' };
  const langOf = name => {
    const k = kindOf({ name, type: 'file' });
    const labels = {
      py: 'Python',
      lua: 'Lua',
      quest: 'Quest (Lua)',
      sh: 'Shell',
      sql: 'SQL',
      json: 'JSON',
      xml: 'XML / HTML',
      cpp: 'C / C++',
      md: 'Markdown',
      yaml: 'YAML',
      cfg: 'Yapılandırma (Config)',
      txt: 'Düz Metin'
    };
    return labels[k] || 'Metin';
  };

  const Editor = {
    file: null,
    orig: '',
    showWs: !!store.get('m2-ed-ws', false),
    tabSize: store.get('m2-ed-tab', '4'),
    applyTabSettings() {
      const ts = this.tabSize || '4';
      edText.style.tabSize = ts;
      edText.style.setProperty('-moz-tab-size', ts);
      if (edHl) {
        edHl.style.tabSize = ts;
        edHl.style.setProperty('-moz-tab-size', ts);
      }
      const wsBtn = $('#ed-ws-toggle');
      if (wsBtn) {
        wsBtn.classList.toggle('btn--primary', this.showWs);
        wsBtn.classList.toggle('btn--secondary', !this.showWs);
      }
      const sel = $('#ed-tab-size');
      if (sel) sel.value = ts;
      const tabInfo = $('#ed-tab-info');
      if (tabInfo) {
        tabInfo.textContent = `TAB: ${ts} · ${this.showWs ? 'Görünmez Karakterler: Açık' : 'Görünmez Karakterler: Kapalı'}`;
      }
    },
    async open(path, it = {}, encoding = null) {
      const name = path.split('/').pop();
      try {
        const r = await Api.get('files/read', { path, encoding: encoding || undefined });
        this.file = { path: r.path, name, encoding: r.encoding, eol: r.eol, bom: r.bom, mtime: r.mtime };
        this.orig = r.content;
        edText.value = r.content;
      } catch (e) {
        if (e.code === 'binary_file' || e.code === 'file_too_large') {
          const ok = await dialog({ title: 'Editörde açılamıyor', message: esc(e.message), confirmText: 'İndir', iconName: 'download' });
          if (ok) download(path, it.size);
          return;
        }
        return fail(e);
      }
      const ro = !can('files.write');
      edText.readOnly = ro;
      $('#ed-title').textContent = name + (ro ? ' (salt okunur)' : '');
      $('#ed-path').textContent = this.file.path;
      $('#ed-icon').innerHTML = ficon(kindOf({ name, type: 'file' }));
      $('#ed-lang').textContent = langOf(name);
      $('#ed-encoding').value = this.file.encoding;
      $('#ed-enc').textContent = ENC_LABEL[this.file.encoding] + (this.file.bom ? ' BOM' : '');
      $('#ed-eol').textContent = this.file.eol.toUpperCase();
      this.applyTabSettings();
      this.update();
      if (editor.hidden) openOverlay(editor);
      setTimeout(() => { edText.focus(); edText.setSelectionRange(0, 0); edText.scrollTop = 0; edGutter.scrollTop = 0; if (edHl) { edHl.scrollTop = 0; edHl.scrollLeft = 0; } }, 60);
    },
    update() {
      const n = edText.value.split('\n').length;
      edGutter.textContent = Array.from({ length: n }, (_, i) => i + 1).join('\n');
      $('#ed-dirty').hidden = edText.value === this.orig;
      $('#ed-size').textContent = fmtBytes(new Blob([edText.value]).size);
      this.pos();
      this.renderHighlight();
    },
    renderHighlight() {
      if (!edCode || !this.file) return;
      const k = kindOf({ name: this.file.name, type: 'file' });
      edCode.innerHTML = Syntax.highlight(edText.value, k, this.showWs);
    },
    pos() {
      const lines = edText.value.slice(0, edText.selectionStart).split('\n');
      $('#ed-pos').textContent = `Sat ${lines.length}, Süt ${lines[lines.length - 1].length + 1}`;
    },
    async save(force = false) {
      if (!this.file || !can('files.write')) return;
      const btn = $('#ed-save');
      await withLoading(btn, async () => {
        try {
          const r = await Api.post('files/write', {
            path: this.file.path, content: edText.value, encoding: this.file.encoding, eol: this.file.eol, bom: this.file.bom,
            mtime: force ? undefined : this.file.mtime,
          });
          this.file.mtime = r.mtime;
          this.orig = edText.value;
          this.update();
          toast(`${this.file.path} sunucuya yazıldı.`, { type: 'success', title: 'Kaydedildi' });
          if (FM.path && this.file.path.startsWith(FM.path + '/')) FM.reload();
        } catch (e) {
          if (e.code === 'modified') {
            const ok = await dialog({ title: 'Dosya değişmiş', message: esc(e.message), confirmText: 'Yine de kaydet', tone: 'danger', iconName: 'alert' });
            if (ok) await this.save(true);
            return;
          }
          fail(e, 'Kaydedilemedi');
        }
      });
    },
    /* ---------- sürüm geçmişi ---------- */

    /**
     * Dosyanın saklanan önceki sürümlerini listeler.
     * Denetim günlüğü yalnızca "değiştirildi" diyor; burada neyin neye döndüğü görülür.
     */
    async history(btn) {
      if (!this.file) return;
      const path = this.file.path;
      const list = $('#fh-list');
      const preview = $('#fh-preview');
      const run = async () => {
        try {
          const r = await Api.get('files/history', { path });
          this.versions = r.versions || [];
          $('#fh-sub').textContent = path;
          if (preview) { preview.hidden = true; preview.textContent = ''; }
          if (!this.versions.length) {
            list.innerHTML = `<div class="log__empty">Bu dosyanın saklanmış bir önceki sürümü yok. `
              + `Panelden ilk kez kaydettiğinizde eski hâli buraya düşer.</div>`;
          } else {
            list.innerHTML = this.versions.map((v, i) => `<div class="b-art">
                <span class="b-art__icon">${icon(v.event === 'restore' ? 'rotate-ccw' : 'history')}</span>
                <div class="b-art__main"><strong>${esc(timeAgo(v.at))}</strong>
                  <small class="muted">${esc(v.by)} · ${fmtBytes(v.size)}${v.event === 'restore' ? ' · geri alma öncesi' : ''}</small></div>
                <div class="b-art__acts">
                  <button class="btn btn--ghost btn--sm" data-fh-view="${i}">${icon('eye')}Göster</button>
                  <button class="btn btn--secondary btn--sm" data-fh-restore="${i}"${can('files.write') ? '' : ' disabled title="Yetkiniz yok"'}>${icon('rotate-ccw')}Bu sürüme dön</button>
                </div>
              </div>`).join('');
          }
          hydrateIcons($('#fh-modal'));
          openOverlay($('#fh-modal'));
        } catch (e) { fail(e); }
      };
      btn ? await withLoading(btn, run) : await run();
    },

    async viewVersion(i) {
      const v = this.versions?.[i];
      if (!v || !this.file) return;
      try {
        const r = await Api.get('files/history/content', { path: this.file.path, id: v.id });
        const preview = $('#fh-preview');
        preview.textContent = r.content;
        preview.hidden = false;
        preview.scrollTop = 0;
      } catch (e) { fail(e); }
    },

    async restoreVersion(i) {
      const v = this.versions?.[i];
      if (!v || !this.file) return;
      const ok = await dialog({
        title: 'Bu sürüme dönülsün mü?', confirmText: 'Geri yükle', tone: 'warning', iconName: 'rotate-ccw',
        message: `<code class="code-block">${esc(this.file.path)}</code>`
          + `<strong>${esc(timeAgo(v.at))}</strong> hâline (${fmtBytes(v.size)}, ${esc(v.by)}) dönülecek. `
          + 'Dosya bayt bayt eski hâline yazılır; satır sonu ve karakter kodlaması değişmez. '
          + 'Şu anki içerik de geçmişe eklenir, yani bu işlem de geri alınabilir.'
          + '<div class="notice notice--warning"><div>Bir yapılandırma dosyasıysa değişikliğin etkili olması için ilgili servisi yeniden başlatmanız gerekir.</div></div>',
      });
      if (!ok) return;
      try {
        await Api.post('files/history/restore', { path: this.file.path, id: v.id });
        closeOverlay($('#fh-modal'));
        toast('Dosya önceki sürümüne döndürüldü.', { type: 'success', title: 'Geri yüklendi' });
        await this.open(this.file.path, {}, this.file.encoding);
      } catch (e) { fail(e); }
    },

    async close() {
      if (edText.value !== this.orig) {
        const ok = await dialog({ title: 'Kaydedilmemiş değişiklikler', message: 'Yaptığınız değişiklikler kaybolacak. Yine de kapatılsın mı?', confirmText: 'Kaydetmeden kapat', tone: 'danger', iconName: 'alert' });
        if (!ok) return;
      }
      closeOverlay(editor);
    },
  };
  if ($('#ed-history')) $('#ed-history').addEventListener('click', e => Editor.history(e.currentTarget));
  if ($('#fh-close')) $('#fh-close').addEventListener('click', () => closeOverlay($('#fh-modal')));
  if ($('#fh-list')) $('#fh-list').addEventListener('click', e => {
    const view = e.target.closest('[data-fh-view]');
    if (view) { Editor.viewVersion(Number(view.dataset.fhView)); return; }
    const rb = e.target.closest('[data-fh-restore]');
    if (rb && !rb.disabled) Editor.restoreVersion(Number(rb.dataset.fhRestore));
  });
  edText.addEventListener('input', () => Editor.update());
  edText.addEventListener('scroll', () => {
    edGutter.scrollTop = edText.scrollTop;
    if (edHl) {
      edHl.scrollTop = edText.scrollTop;
      edHl.scrollLeft = edText.scrollLeft;
    }
  });
  ['keyup', 'click'].forEach(ev => edText.addEventListener(ev, () => Editor.pos()));
  edText.addEventListener('keydown', e => {
    if (e.key === 'Tab' && !edText.readOnly) {
      e.preventDefault();
      edText.setRangeText('\t', edText.selectionStart, edText.selectionEnd, 'end');
      Editor.update();
    }
  });
  $('#ed-tab-size')?.addEventListener('change', e => {
    Editor.tabSize = e.target.value;
    store.set('m2-ed-tab', Editor.tabSize);
    Editor.applyTabSettings();
    Editor.renderHighlight();
  });
  $('#ed-ws-toggle')?.addEventListener('click', () => {
    Editor.showWs = !Editor.showWs;
    store.set('m2-ed-ws', Editor.showWs);
    Editor.applyTabSettings();
    Editor.renderHighlight();
  });
  editor.addEventListener('keydown', e => {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') { e.preventDefault(); Editor.save(); }
  });
  $('#ed-save').addEventListener('click', () => Editor.save());
  $('#ed-close').addEventListener('click', () => Editor.close());
  $('#ed-encoding').addEventListener('change', async e => {
    const enc = e.target.value;
    if (edText.value !== Editor.orig) {
      const ok = await dialog({ title: 'Kodlama değiştirilsin mi?', message: 'Dosya seçilen kodlamayla yeniden okunacak; kaydedilmemiş değişiklikler kaybolur.', confirmText: 'Yeniden oku', tone: 'danger' });
      if (!ok) { e.target.value = Editor.file.encoding; return; }
    }
    Editor.open(Editor.file.path, {}, enc);
  });

  /* =====================================================================
     Terminal (xterm.js ↔ bridge/server.js ↔ SSH)
     ===================================================================== */
  const Term = (() => {
    const stage = $('#term-stage'), tabsEl = $('#term-tabs'), win = $('#term-window');
    const overlay = $('#term-overlay');
    const sessions = [];
    let cur = null;
    let seq = 0;
    const waiting = [];
    const narrow = () => matchMedia('(max-width: 640px)').matches;

    const THEME = {
      background: '#0b0f17', foreground: '#d5dae3', cursor: '#5eead4', cursorAccent: '#0b0f17', selectionBackground: 'rgba(122,162,255,.35)',
      black: '#1b2230', red: '#f87171', green: '#4ade80', yellow: '#fbbf24', blue: '#7aa2ff', magenta: '#c084fc', cyan: '#5eead4', white: '#d5dae3',
      brightBlack: '#6b7488', brightRed: '#fca5a5', brightGreen: '#86efac', brightYellow: '#fde68a', brightBlue: '#a5c0ff', brightMagenta: '#d8b4fe', brightCyan: '#99f6e4', brightWhite: '#ffffff',
    };

    function setState(s, state, message = '') {
      s.state = state;
      s.message = message;
      renderTabs();
      if (s !== cur) return;
      const st = $('#term-status');
      const map = {
        connecting: ['is-busy', 'Bağlanıyor…'], reconnecting: ['is-busy', 'Yeniden bağlanıyor…'],
        connected: ['is-online', s.persistent ? 'Bağlı · kalıcı oturum' : 'Bağlı'],
        closed: ['is-offline', 'Bağlantı kapandı'], error: ['is-offline', 'Bağlanamadı'], idle: ['', 'Bağlı değil'],
      };
      const [dot, label] = map[state] || map.idle;
      st.innerHTML = `<span class="status-dot ${dot}"></span><span class="hide-sm">${label}</span>`;
      st.title = state === 'connected' && !s.persistent ? 'Sunucuda tmux yok: bağlantı yenilenirse yeni kabuk açılır. Kurmak için: pkg install -y tmux' : '';
      overlay.hidden = state === 'connected' || state === 'reconnecting';
      $('#term-overlay-spin').hidden = state !== 'connecting';
      $('#term-overlay-title').textContent = { connecting: 'Sunucuya bağlanılıyor…', closed: 'Oturum kapandı', error: 'Bağlantı kurulamadı', idle: 'Bağlı değil' }[state] || '';
      $('#term-overlay-text').textContent = message;
      $('#term-overlay-btn').hidden = state === 'connecting';
      if (state === 'connected') {
        s.term.focus();
        while (waiting.length) waiting.shift()();
      }
    }

    function renderTabs() {
      tabsEl.innerHTML = sessions.map(s => `<div class="term-tab${s === cur ? ' is-active' : ''}" role="tab" aria-selected="${s === cur}">
          <button class="term-tab__name" data-open-sid="${s.id}"><span class="status-dot ${s.state === 'connected' ? 'is-online' : s.state === 'connecting' ? 'is-busy' : 'is-offline'}"></span><span>${esc(s.name)}</span></button>
          ${sessions.length > 1 ? `<button class="term-tab__x" data-close-sid="${s.id}" aria-label="${esc(s.name)} oturumunu kapat">${icon('x')}</button>` : ''}
        </div>`).join('') + `<button class="term-tab term-tab--add" id="term-add" aria-label="Yeni oturum" title="Yeni oturum">${icon('plus')}</button>`;
    }

    function create() {
      if (typeof Terminal === 'undefined') {
        overlay.hidden = false;
        $('#term-overlay-title').textContent = 'Terminal bileşeni yüklenemedi';
        return null;
      }
      seq++;
      const el = document.createElement('div');
      el.className = 'term-host';
      stage.appendChild(el);
      const term = new Terminal({
        cursorBlink: true, fontFamily: '"JetBrains Mono", "Cascadia Code", Consolas, monospace', fontSize: narrow() ? 12 : 13.5,
        lineHeight: 1.15, scrollback: 5000, theme: THEME, allowTransparency: false, macOptionIsMeta: true,
      });
      const fit = new FitAddon.FitAddon();
      term.loadAddon(fit);
      term.open(el);
      // tab number = tmux session slot on the server (1–20); reusing the lowest free one means a
      // page reload re-attaches tab 1 to the same running session
      let tab = 1;
      while (sessions.some(x => x.tab === tab) && tab < 20) tab++;
      const s = {
        id: seq, tab, name: (SERVER?.name || 'sunucu') + (tab > 1 ? ` (${tab})` : ''), term, fit, el,
        sid: null, ctrl: null, state: 'idle', message: '', persistent: false, retries: 0, closed: false,
        pending: '', sending: false, rt: null,
      };
      term.onData(d => send(s, d));
      term.onResize(({ cols, rows }) => {
        clearTimeout(s.rt);
        s.rt = setTimeout(() => {
          if (s.sid && s.state === 'connected') Api.post('terminal/input', { sid: s.sid, cols, rows }).catch(() => { /* next resize retries */ });
        }, 250);
      });
      sessions.push(s);
      activate(s);
      connect(s);
      return s;
    }

    function activate(s) {
      cur = s;
      sessions.forEach(x => { x.el.hidden = x !== s; });
      renderTabs();
      requestAnimationFrame(() => { try { s.fit.fit(); } catch { /* hidden */ } });
      setState(s, s.state, s.message);
    }

    const b64bytes = d => Uint8Array.from(atob(d), c => c.charCodeAt(0));

    /**
     * terminal/open → long-lived GET terminal/stream (newline-delimited JSON) holding the SSH
     * shell in PHP; keystrokes go out as small POSTs. No WebSocket and no extra server process.
     */
    async function connect(s, { silent = false } = {}) {
      if (s.ctrl) s.ctrl.abort();
      const ctrl = new AbortController();
      s.ctrl = ctrl;
      if (!silent) setState(s, 'connecting');
      try { s.fit.fit(); } catch { /* not visible yet */ }
      let sid;
      try {
        sid = (await Api.post('terminal/open', { tab: s.tab, cols: s.term.cols, rows: s.term.rows })).sid;
      } catch (e) {
        if (!ctrl.signal.aborted) setState(s, 'error', e.message);
        return;
      }
      if (ctrl.signal.aborted) return;
      s.sid = sid;
      let res;
      try {
        res = await fetch(Api.url('terminal/stream', { sid }), {
          credentials: 'same-origin', signal: ctrl.signal,
          headers: { Accept: 'application/x-ndjson', 'X-M2-Passive': '1' },
        });
      } catch {
        if (!ctrl.signal.aborted) retry(s, 'Terminal akışı başlatılamadı. Ağ bağlantınızı kontrol edin.');
        return;
      }
      if ((res.headers.get('Content-Type') || '').includes('application/json')) {
        const j = await res.json().catch(() => null);
        if (j?.error?.code === 'unauthenticated') return Api.onUnauthenticated();
        setState(s, 'error', j?.error?.message || `Terminal açılamadı (HTTP ${res.status}).`);
        return;
      }

      const reader = res.body.getReader();
      const dec = new TextDecoder();
      let buf = '';
      let ended = null;
      /*
       * Hicbir bayt gelmiyorsa sorun SSH degil, araya giren vekilin akisi tamponlamasidir.
       * Sessizce beklemek yerine bunu soyleriz.
       */
      let gotBytes = false;
      const bufferHint = setTimeout(() => {
        if (!gotBytes && !ctrl.signal.aborted) {
          setState(s, 'connecting', 'Sunucudan veri gelmiyor — barındırma akışı tamponluyor olabilir.');
        }
      }, 12000);
      try {
        for (;;) {
          const { value, done } = await reader.read();
          if (done) break;
          gotBytes = true;
          buf += dec.decode(value, { stream: true });
          let nl;
          while ((nl = buf.indexOf('\n')) >= 0) {
            const line = buf.slice(0, nl);
            buf = buf.slice(nl + 1);
            if (!line.trim()) continue;
            let m;
            try { m = JSON.parse(line); } catch { continue; }
            if (m.t === 'o') {
              s.term.write(b64bytes(m.d));
            } else if (m.t === 'stage') {
              // Akis calisiyor ama henuz hazir degil: nerede beklendigini goster.
              setState(s, 'connecting', m.m);
            } else if (m.t === 'ready') {
              s.persistent = !!m.persistent;
              s.retries = 0;
              setState(s, 'connected');
              flushInput(s);
            } else if (m.t === 'err') {
              ended = { err: m.m };
            } else if (m.t === 'end') {
              ended = m;
            }
          }
        }
      } catch {
        // network drop / proxy cut → handled below
      } finally {
        clearTimeout(bufferHint);
      }
      if (ctrl.signal.aborted || s.closed) return;
      if (ended?.err) { setState(s, 'error', ended.err); return; }
      if (ended?.reason === 'closed') {
        setState(s, 'closed', 'Kabuk kapandı (exit). Yeni oturum için “Yeniden bağlan”a basın.');
        return;
      }
      retry(s); // time limit, dropped connection or the hosting cut the long request
    }

    function retry(s, msg) {
      s.retries++;
      if (s.retries > 5) {
        setState(s, 'error', msg || 'Bağlantı art arda koptu. Barındırma firması uzun süren istekleri engelliyor olabilir.');
        return;
      }
      if (!s.persistent && s.state === 'connected') {
        s.term.write('\r\n\x1b[33m[bağlantı yenilendi — yeni kabuk açılıyor]\x1b[0m\r\n');
      }
      setState(s, 'reconnecting');
      setTimeout(() => { if (!s.closed) connect(s, { silent: true }); }, Math.min(400 * s.retries, 3000));
    }

    /** Keystrokes are batched (~8 ms) and sent strictly one request after another to keep order. */
    function updateCmdBuf(s, data) {
      if (!s.cmdBuf) s.cmdBuf = '';
      for (let i = 0; i < data.length; i++) {
        const c = data[i];
        if (c === '\x7f' || c === '\x08') {
          s.cmdBuf = s.cmdBuf.slice(0, -1);
        } else if (c === '\x03' || c === '\x15') {
          s.cmdBuf = '';
        } else if (c >= ' ' && c <= '~') {
          s.cmdBuf += c;
        }
      }
    }

    function sendRaw(s, data) {
      if (s.state !== 'connected' && s.state !== 'reconnecting') return;
      s.pending += data;
      if (!s.sending) setTimeout(() => flushInput(s), 8);
    }

    async function send(s, data) {
      if (s.state !== 'connected' && s.state !== 'reconnecting') return;
      if (!s.cmdBuf) s.cmdBuf = '';
      if (data.includes('\r') || data.includes('\n')) {
        const parts = data.split(/[\r\n]+/);
        if (parts[0]) updateCmdBuf(s, parts[0]);
        const cmd = s.cmdBuf.trim();
        s.cmdBuf = '';
        if (cmd) {
          try {
            const res = await Api.post('terminal/check-warning', { command: cmd });
            if (res && res.warning) {
              const msg = '⚠️ KRİTİK KOMUT UYARISI (' + (res.warning.level || 'uyarı').toUpperCase() + '):\n\n' + res.warning.message + '\n\nKomut: ' + cmd + '\n\nBu komutu yine de çalıştırmak istiyor musunuz?';
              if (window.confirm(msg)) {
                await Api.post('terminal/warning-decision', { command: cmd, decision: 'confirmed' }).catch(() => {});
                sendRaw(s, data);
              } else {
                await Api.post('terminal/warning-decision', { command: cmd, decision: 'cancelled' }).catch(() => {});
                sendRaw(s, '\x03');
              }
              return;
            }
          } catch {}
        }
        sendRaw(s, data);
        return;
      }
      updateCmdBuf(s, data);
      sendRaw(s, data);
    }
    async function flushInput(s) {
      if (s.sending || !s.pending || !s.sid || s.state !== 'connected') return;
      s.sending = true;
      const d = s.pending;
      s.pending = '';
      try {
        await Api.post('terminal/input', { sid: s.sid, d });
      } catch (e) {
        if (e.code === 'terminal_closed' || e.code === 'terminal_gone') s.pending = d + s.pending; // resent after reconnect
        else fail(e);
      } finally {
        s.sending = false;
        if (s.pending && s.state === 'connected') flushInput(s);
      }
    }

    function closeSession(id) {
      const i = sessions.findIndex(x => x.id === id);
      if (i < 0 || sessions.length === 1) return;
      const s = sessions[i];
      s.closed = true;
      if (s.ctrl) s.ctrl.abort();
      if (s.sid) Api.post('terminal/close', { sid: s.sid, kill: true }).catch(() => { /* already gone */ });
      s.term.dispose();
      s.el.remove();
      sessions.splice(i, 1);
      if (s === cur) activate(sessions[Math.max(0, i - 1)]);
      else renderTabs();
    }

    tabsEl.addEventListener('click', e => {
      const o = e.target.closest('[data-open-sid]'), c = e.target.closest('[data-close-sid]');
      if (c) closeSession(+c.dataset.closeSid);
      else if (o) { const s = sessions.find(x => x.id === +o.dataset.openSid); if (s) activate(s); }
      else if (e.target.closest('#term-add')) create();
    });
    $('#term-reconnect').addEventListener('click', () => { if (cur) { cur.retries = 0; connect(cur); } });
    $('#term-overlay-btn').addEventListener('click', () => { if (cur) { cur.retries = 0; connect(cur); } });

    new ResizeObserver(() => { if (cur && current === 'terminal') { try { cur.fit.fit(); } catch { /* ignore */ } } }).observe(stage);

    const KEYS = { tab: '\t', ctrlc: '\x03', up: '\x1b[A', down: '\x1b[B', ctrll: '\x0c', esc: '\x1b' };
    $$('.term-keys [data-key]').forEach(b => {
      b.addEventListener('mousedown', e => e.preventDefault());
      b.addEventListener('click', () => {
        const k = b.dataset.key;
        if (k === 'lib') { Lib.toggle(); return; }
        if (cur) { send(cur, KEYS[k]); cur.term.focus(); }
      });
    });

    function fullscreen(on = !win.classList.contains('is-full')) {
      win.classList.toggle('is-full', on);
      document.body.classList.toggle('no-scroll', on);
      $('#term-full').innerHTML = icon(on ? 'minimize' : 'maximize');
      setTimeout(() => { try { cur && cur.fit.fit(); } catch { /* ignore */ } cur && cur.term.focus(); }, 50);
    }
    $('#term-full').addEventListener('click', () => fullscreen());

    function connected() { return cur && cur.state === 'connected'; }
    function requireConnected() {
      if (connected()) return true;
      toast('Terminal bağlı değil. Bağlantı kurulduktan sonra tekrar deneyin.', { type: 'warning' });
      return false;
    }

    return {
      ensure() { if (!sessions.length) create(); else setTimeout(() => { try { cur.fit.fit(); } catch { /* ignore */ } cur.term.focus(); }, 60); },
      /** Runs fn once the active session is connected (used when jumping here from other pages). */
      whenReady(fn) { if (connected()) fn(); else waiting.push(fn); },
      /** Puts a command on the prompt without running it (Ctrl+U clears the current line first). */
      type(cmd) { if (!requireConnected()) return false; send(cur, '\x15' + cmd); cur.term.focus(); return true; },
      run(cmd) { if (!requireConnected()) return false; send(cur, '\x15' + cmd + '\r'); cur.term.focus(); return true; },
      fullscreen,
      isFull: () => win.classList.contains('is-full'),
    };
  })();

  /* =====================================================================
     Command library (ready commands from commands.js + "Komutlarım" from the API)
     ===================================================================== */
  const VAR_RE = /\{\{\s*([^@}:\s][^}:]*?)\s*(?::([^}]*))?\}\}/g;
  const TOKEN_RE = /\{\{\s*@(\w+)\s*\}\}/g;
  const READY = READY_COMMANDS.map((c, ci) => ({
    ...c,
    items: c.items.map(([title, cmd, flags = '', desc = ''], i) => ({
      id: `r${ci}-${i}`, title, cmd, desc, cat: c.cat, ready: true,
      danger: flags.includes('d'), inter: flags.includes('i'), follow: flags.includes('f'),
    })),
  }));
  const READY_FLAT = READY.flatMap(c => c.items);
  const applyTokens = cmd => String(cmd).replace(TOKEN_RE, (m, k) => (SERVER?.tokens?.[k] ?? m));

  const Lib = (() => {
    const el = $('#cmdlib'), body = $('#lib-body'), foot = $('#lib-foot'), q = $('#lib-q');
    const layout = $('.term-layout'), backdrop = $('.lib-backdrop');
    const modal = $('#cmd-modal'), form = $('#cmd-form');
    const narrow = matchMedia('(max-width: 1180px)');
    let tab = 'ready';
    let editing = null;
    let user = [];
    let loaded = false;
    const openCats = store.get('m2-lib-open', { 0: true });
    const norm = s => String(s).toLocaleLowerCase('tr');

    async function load() {
      if (loaded || !can('commands')) return;
      try {
        const r = await Api.get('commands');
        user = r.commands.map(c => ({ ...c, id: 'u' + c.id, dbid: c.id }));
        loaded = true;
        render();
      } catch (e) { fail(e); }
    }
    const find = id => READY_FLAT.find(c => c.id === id) || user.find(c => c.id === id);

    const codeHTML = cmd => {
      const t = SERVER?.tokens || {};
      return esc(cmd)
        .replace(TOKEN_RE, (m, k) => (t[k] != null ? `<span class="cmd__path" title="{{@${k}}}">${esc(t[k])}</span>` : m))
        .replace(VAR_RE, (_, n) => `<span class="cmd__var">${n.trim()}</span>`);
    };
    const match = (c, s) => !s || norm(`${c.title} ${applyTokens(c.cmd)} ${c.desc} ${c.cat}`).includes(s);

    function itemHTML(c) {
      const flags = (c.danger ? '<span class="cmd__flag cmd__flag--d">kritik</span>' : '')
        + (c.inter ? '<span class="cmd__flag cmd__flag--i">etkileşimli</span>' : '')
        + (c.follow ? '<span class="cmd__flag cmd__flag--f">canlı</span>' : '');
      return `<div class="cmd" data-cid="${c.id}">
        <button class="cmd__main" data-cmd-type title="${esc(c.desc ? c.desc + ' · ' : '')}Tıkla: terminale yaz">
          <span class="cmd__title"><span>${esc(c.title)}</span>${flags}</span>
          <code class="cmd__code">${codeHTML(c.cmd)}</code>
        </button>
        <div class="cmd__actions">
          <button class="icon-btn icon-btn--sm cmd__run" data-cmd-run aria-label="${esc(c.title)}: çalıştır" title="Çalıştır">${icon('play')}</button>
          <button class="icon-btn icon-btn--sm" data-cmd-more aria-label="${esc(c.title)}: diğer işlemler" aria-haspopup="menu" title="Diğer">${icon('more')}</button>
        </div>
      </div>`;
    }
    function catHTML(key, name, ic, tone, items, open) {
      return `<details class="cmdcat" data-cat="${esc(key)}"${open ? ' open' : ''}>
        <summary><span class="cmdcat__icon tone-${tone}">${icon(ic)}</span><span class="cmdcat__name">${esc(name)}</span><span class="cmdcat__count">${items.length}</span>${icon('chevron-down', 'cmdcat__chev')}</summary>
        <div class="cmdcat__list">${items.map(itemHTML).join('')}</div>
      </details>`;
    }
    const emptyHTML = (ic, title, text, btn) => `<div class="cmdlib__empty"><div class="empty-icon">${icon(ic)}</div><strong>${title}</strong><p>${text}</p>${btn ? `<button class="btn btn--primary btn--sm" data-lib-new>${icon('plus')}İlk komutunu ekle</button>` : ''}</div>`;

    function render() {
      $('#ucmd-count').textContent = user.length;
      $$('[data-lib-tab]').forEach(b => { const on = b.dataset.libTab === tab; b.classList.toggle('is-active', on); b.setAttribute('aria-selected', on); });
      const s = norm(q.value.trim());
      let html = '';
      if (tab === 'ready') {
        READY.forEach((c, ci) => {
          const items = c.items.filter(x => match(x, s));
          if (items.length) html += catHTML(String(ci), c.cat, c.icon, c.tone, items, s ? true : !!openCats[ci]);
        });
        if (!html) html = emptyHTML('search', 'Sonuç bulunamadı', `“${esc(q.value)}” ile eşleşen hazır komut yok.`);
        foot.innerHTML = `<span>${icon('type-in')}Tıkla: terminale yaz</span><span>${icon('play')}Çalıştır</span><span class="muted" style="margin-left:auto">${READY_FLAT.length} komut</span>`;
      } else {
        if (!loaded) {
          html = '<div class="cmdlib__empty"><span class="spinner"></span></div>';
        } else if (!user.length) {
          html = emptyHTML('star', 'Henüz komut eklemediniz', 'Sık kullandığınız komutları kaydedin ya da hazır bir komutu <strong>⋯ → Komutlarıma kopyala</strong> ile alıp kendi yolunuza göre düzenleyin.', true);
        } else {
          const groups = new Map();
          user.filter(c => match(c, s)).forEach(c => { const k = c.cat || 'Genel'; if (!groups.has(k)) groups.set(k, []); groups.get(k).push(c); });
          groups.forEach((items, k) => { html += catHTML('u:' + k, k, 'star', 'primary', items, s ? true : openCats['u:' + k] !== false); });
          if (!html) html = emptyHTML('search', 'Sonuç bulunamadı', `“${esc(q.value)}” ile eşleşen komutunuz yok.`);
        }
        foot.innerHTML = `<button class="btn btn--primary btn--sm" data-lib-new>${icon('plus')}Yeni komut</button>
          <button class="btn btn--ghost btn--sm" data-lib-import title="JSON dosyasından içe aktar">${icon('upload')}İçe aktar</button>
          <button class="btn btn--ghost btn--sm" data-lib-export title="JSON olarak dışa aktar"${user.length ? '' : ' disabled'}>${icon('download')}Dışa aktar</button>`;
      }
      body.innerHTML = html;
      $$('details.cmdcat', body).forEach(d => d.addEventListener('toggle', () => {
        if (q.value.trim()) return;
        openCats[d.dataset.cat] = d.open;
        store.set('m2-lib-open', openCats);
      }));
    }
    function flash(row) {
      if (!row) return;
      row.classList.remove('is-flash');
      void row.offsetWidth;
      row.classList.add('is-flash');
    }

    function varsOf(cmd) {
      const m = new Map();
      for (const x of cmd.matchAll(VAR_RE)) { const n = x[1].trim(); if (!m.has(n)) m.set(n, x[2] ?? ''); }
      return [...m];
    }
    function kanalOptions() {
      const cores = SERVER?.cores || [];
      const games = cores.filter(c => c.kind === 'game');
      return [...games, ...cores.filter(c => c.kind !== 'game')].map(c => ({ value: c.path, label: `${c.rel}${c.port ? '  ·  ' + c.port : ''}` }));
    }
    async function fill(c) {
      const vars = varsOf(c.cmd);
      if (!vars.length) return applyTokens(c.cmd);
      const mem = store.get('m2-vars', {});
      const vals = await dialog({
        title: c.title,
        message: `Komuttaki değişkenleri doldurun. Girdiğiniz değerler bir sonraki sefer için hatırlanır.<code class="code-block">${codeHTML(c.cmd)}</code>`,
        fields: vars.map(([n, d]) => {
          if (n === 'kanal') {
            const options = kanalOptions();
            const value = options.some(o => o.value === mem.kanal) ? mem.kanal : options[0]?.value;
            return { name: n, label: VAR_LABELS[n] || n, options, value, mono: true, hint: 'Liste Ayarlar → Dizin yapısı’ndaki servislerden gelir.' };
          }
          return { name: n, label: VAR_LABELS[n] || n, value: mem[n] ?? d, placeholder: d, mono: true };
        }),
        confirmText: 'Devam',
        iconName: 'edit',
      });
      if (!vals) return null;
      const defaults = Object.fromEntries(vars);
      const missing = vars.filter(([n]) => !vals[n] && !defaults[n]).map(([n]) => VAR_LABELS[n] || n);
      if (missing.length) { toast(`Boş bırakılan: ${missing.join(', ')}`, { type: 'warning', title: 'Eksik değer' }); return null; }
      Object.entries(vals).forEach(([k, v]) => { if (v) mem[k] = v; });
      store.set('m2-vars', mem);
      return applyTokens(c.cmd.replace(VAR_RE, (_, n) => vals[n.trim()] || defaults[n.trim()]));
    }

    /**
     * "mysql -u root -p …" would stop at "Enter password:". The panel writes the game's DB login
     * (from db/conf.txt) to a private option file on the server and uses that instead.
     */
    const MYSQL_RE = /\b(mysql|mysqldump)\s+-u\s*root\s+-p(?=\s|$)/g;
    let mysqlLogin = null;
    async function withMysqlLogin(cmd) {
      if (!cmd.match(MYSQL_RE)) return cmd;
      try {
        mysqlLogin ??= await Api.post('terminal/mysql', {});
        return cmd.replace(MYSQL_RE, (_, bin) => `${bin} --defaults-file=${mysqlLogin.file}`);
      } catch (e) {
        toast(`${e.message} Komut şifre soracak: MySQL root şifresini terminale yazıp Enter’a basın (yazarken görünmez).`, { type: 'warning', title: 'MySQL şifresi', timeout: 9000 });
        return cmd;
      }
    }

    async function typeCmd(c, row) {
      const cmd = await fill(c).then(x => x == null ? x : withMysqlLogin(x));
      if (cmd == null) return;
      if (current !== 'terminal') { go('terminal'); Term.whenReady(() => Term.type(cmd)); return; }
      if (Term.type(cmd)) { flash(row); if (narrow.matches) close(); }
    }
    async function runCmd(c) {
      let cmd = await fill(c);
      if (cmd == null) return;
      cmd = await withMysqlLogin(cmd);
      if (c.danger && ME.confirm_critical) {
        const ok = await dialog({ title: 'Kritik komut çalıştırılsın mı?', message: `Bu komut sunucuda doğrudan çalıştırılacak:<code class="code-block">${esc(cmd)}</code>`, confirmText: 'Çalıştır', tone: 'danger', iconName: 'alert' });
        if (!ok) return;
      }
      if (narrow.matches) close();
      if (current !== 'terminal') { go('terminal'); Term.whenReady(() => Term.run(cmd)); return; }
      Term.run(cmd);
    }
    function moreMenu(c, anchor) {
      const row = anchor.closest('.cmd');
      openMenu(anchor, [
        { icon: 'type-in', label: 'Terminale yaz', run: () => typeCmd(c, row) },
        { icon: 'play', label: 'Çalıştır', run: () => runCmd(c) },
        { icon: 'copy', label: 'Panoya kopyala', run: () => copyText(applyTokens(c.cmd), 'Komut panoya kopyalandı') },
        '-',
        c.ready && { icon: 'star', label: 'Komutlarıma kopyala', run: () => edit({ title: c.title, cmd: c.cmd, cat: c.cat, desc: c.desc, danger: c.danger }) },
        !c.ready && { icon: 'edit', label: 'Düzenle', run: () => edit(c) },
        !c.ready && { icon: 'copy', label: 'Çoğalt', run: () => duplicate(c) },
        !c.ready && { icon: 'trash', label: 'Sil', danger: true, run: () => remove(c) },
      ]);
    }
    async function saveCommand(data) {
      const r = await Api.post('commands/save', data);
      const c = { ...r.command, id: 'u' + r.command.id, dbid: r.command.id };
      const i = user.findIndex(x => x.dbid === c.dbid);
      if (i >= 0) user[i] = c; else user.push(c);
      return c;
    }
    async function duplicate(c) {
      try {
        const d = await saveCommand({ title: (c.title + ' (kopya)').slice(0, 60), cmd: c.cmd, cat: c.cat, desc: c.desc, danger: c.danger });
        render();
        flash(body.querySelector(`[data-cid="${d.id}"]`));
        toast('Komut çoğaltıldı.', { type: 'success' });
      } catch (e) { fail(e); }
    }
    async function remove(c) {
      const ok = await dialog({ title: `“${c.title}” silinsin mi?`, message: 'Bu komut kütüphanenizden kaldırılacak.', confirmText: 'Sil', tone: 'danger', iconName: 'trash' });
      if (!ok) return;
      try {
        await Api.post('commands/delete', { id: c.dbid });
        user = user.filter(x => x !== c);
        render();
        toast('Komut silindi.', { type: 'success' });
      } catch (e) { fail(e); }
    }

    /* add / edit modal */
    function updateVars() {
      const raw = $('#cm-cmd').value;
      const v = varsOf(raw);
      const hasTok = /\{\{\s*@\w+\s*\}\}/.test(raw);
      const box = $('#cm-vars');
      box.hidden = !v.length && !hasTok;
      box.innerHTML = (v.length ? `<span>Sorulacak: ${v.map(([n, d]) => `<span class="cmd__var">${esc(n)}${d ? ' = ' + esc(d) : ''}</span>`).join(' ')}</span>` : '')
        + (hasTok ? `<code class="code-block">${codeHTML(raw)}</code>` : '');
    }
    function edit(c = null) {
      editing = c && c.dbid ? c : null;
      $('#cm-title').textContent = editing ? 'Komutu düzenle' : c ? 'Komutlarıma kopyala' : 'Yeni komut';
      $('#cm-name').value = c?.title || '';
      $('#cm-cmd').value = c?.cmd || '';
      $('#cm-cat').value = c?.cat || '';
      $('#cm-desc').value = c?.desc || '';
      $('#cm-danger').checked = !!c?.danger;
      $('#cm-cats').innerHTML = [...new Set(['Genel', ...user.map(u => u.cat || 'Genel')])].map(x => `<option value="${esc(x)}">`).join('');
      clearFieldErrors(form);
      updateVars();
      closeMenu();
      openOverlay(modal);
      setTimeout(() => { const f = $('#cm-name'); f.focus(); f.select(); }, 40);
    }
    const closeModal = () => closeOverlay(modal);
    bindFieldErrorReset(form);
    $('#cm-cmd').addEventListener('input', updateVars);
    $('#cm-tokens').addEventListener('click', e => {
      const b = e.target.closest('[data-tok]');
      if (!b) return;
      const ta = $('#cm-cmd');
      ta.focus();
      ta.setRangeText(b.dataset.tok, ta.selectionStart, ta.selectionEnd, 'end');
      updateVars();
    });
    $('[data-cm-cancel]', modal).addEventListener('click', closeModal);
    modal.addEventListener('mousedown', e => { if (e.target === modal) closeModal(); });
    form.addEventListener('submit', async e => {
      e.preventDefault();
      clearFieldErrors(form);
      const data = {
        title: $('#cm-name').value.trim(), cmd: $('#cm-cmd').value.trim(), cat: $('#cm-cat').value.trim() || 'Genel',
        desc: $('#cm-desc').value.trim(), danger: $('#cm-danger').checked,
      };
      if (!data.title) return showFieldError(form, { field: 'title', message: 'Başlık gerekli.' });
      if (!data.cmd) return showFieldError(form, { field: 'cmd', message: 'Komut gerekli.' });
      if (editing) data.id = editing.dbid;
      await withLoading($('button[type=submit]', form), async () => {
        try {
          const c = await saveCommand(data);
          const wasEdit = !!editing;
          editing = null;
          closeModal();
          q.value = '';
          openCats['u:' + c.cat] = true;
          show('user');
          requestAnimationFrame(() => { const row = body.querySelector(`[data-cid="${c.id}"]`); row?.scrollIntoView({ block: 'nearest' }); flash(row); });
          toast(wasEdit ? 'Komut güncellendi.' : `“${c.title}” komutlarınıza eklendi.`, { type: 'success' });
        } catch (err) { if (!showFieldError(form, err)) fail(err); }
      });
    });

    function exportCmds() {
      const data = { app: 'server-panel', version: 1, exported: new Date().toISOString(), commands: user.map(({ title, cmd, cat, desc, danger }) => ({ title, cmd, cat, desc, danger })) };
      downloadText('m2-komutlarim.json', JSON.stringify(data, null, 2));
    }
    $('#lib-import').addEventListener('change', async e => {
      const file = e.target.files[0];
      e.target.value = '';
      if (!file) return;
      try {
        const data = JSON.parse(await file.text());
        const list = Array.isArray(data) ? data : data.commands;
        if (!Array.isArray(list)) throw new Error('format');
        const r = await Api.post('commands/import', { commands: list });
        user = r.commands.map(c => ({ ...c, id: 'u' + c.id, dbid: c.id }));
        show('user');
        toast(r.added ? `${r.added} komut içe aktarıldı.` : 'Yeni komut bulunamadı; hepsi zaten listenizde.', { type: r.added ? 'success' : 'info' });
      } catch (err) {
        toast(err instanceof ApiError ? err.message : 'Dosya okunamadı. bu panelden dışa aktarılmış bir .json dosyası seçin.', { type: 'danger', title: 'İçe aktarma başarısız' });
      }
    });

    layout.classList.toggle('lib-hidden', store.get('m2-lib-hidden', false));
    function open() { el.classList.add('is-open'); backdrop.classList.add('is-open'); }
    function close() { el.classList.remove('is-open'); backdrop.classList.remove('is-open'); }
    function toggle() {
      if (narrow.matches) { el.classList.contains('is-open') ? close() : open(); return; }
      store.set('m2-lib-hidden', layout.classList.toggle('lib-hidden'));
    }
    function show(t) {
      if (t) tab = t;
      if (tab === 'user') load();
      render();
      if (narrow.matches) open(); else { layout.classList.remove('lib-hidden'); store.set('m2-lib-hidden', false); }
    }
    narrow.addEventListener('change', close);

    $('#lib-toggle').addEventListener('click', toggle);
    $$('[data-lib-close]').forEach(b => b.addEventListener('click', close));
    $$('[data-lib-tab]').forEach(b => b.addEventListener('click', () => { tab = b.dataset.libTab; if (tab === 'user') load(); render(); body.scrollTop = 0; }));
    q.addEventListener('input', render);
    q.addEventListener('keydown', e => { if (e.key === 'Escape' && q.value) { e.stopPropagation(); q.value = ''; render(); } });
    body.addEventListener('click', e => {
      if (e.target.closest('[data-lib-new]')) return edit();
      const row = e.target.closest('.cmd');
      const c = row && find(row.dataset.cid);
      if (!c) return;
      const more = e.target.closest('[data-cmd-more]');
      if (more) return moreMenu(c, more);
      if (e.target.closest('[data-cmd-run]')) return runCmd(c);
      if (e.target.closest('[data-cmd-type]')) return typeCmd(c, row);
    });
    foot.addEventListener('click', e => {
      if (e.target.closest('[data-lib-new]')) edit();
      else if (e.target.closest('[data-lib-import]')) $('#lib-import').click();
      else if (e.target.closest('[data-lib-export]')) exportCmds();
    });

    function paletteItems(withReady) {
      const toItem = (c, group, ic) => ({ group, label: c.title, icon: ic, hint: c.cat, run: () => typeCmd(c) });
      return [...user.map(c => toItem(c, 'Komutlarım', 'star')), ...(withReady ? READY_FLAT.map(c => toItem(c, 'Hazır komutlar', 'zap')) : [])];
    }

    return {
      render, show, toggle, close, edit, load, paletteItems,
      drawerOpen: () => narrow.matches && el.classList.contains('is-open'),
      modalOpen: () => !modal.hidden,
      closeModal,
    };
  })();

  /* =====================================================================
     Logs (incremental polling by byte offset)
     ===================================================================== */
  /* =====================================================================
     Background jobs on the game server (shared lock): labels + mini progress card
     ===================================================================== */
  const JOB_TYPES = {
    build: { title: 'Derleme', running: 'Derleniyor…', tag: 'derleniyor', done: 'Derleme bitti.', failed: 'Derleme başarısız.' },
    deps: { title: 'Paket kurulumu', running: 'Paketler kuruluyor…', tag: 'pkg', done: 'Paketler kuruldu.', failed: 'Paket kurulumu başarısız. Ayrıntılar çıktıda.' },
    pkg: { title: 'Paket işlemi', running: 'Paket işlemi sürüyor…', tag: 'pkg', done: 'Paket işlemi tamamlandı.', failed: 'Paket işlemi başarısız. Ayrıntılar çıktıda.' },
    ports: { title: 'Ports ağacı', running: 'Ports ağacı indiriliyor…', tag: 'ports', done: 'Ports ağacı hazır: paketler artık kaynaktan derlenebilir.', failed: 'Ports ağacı kurulamadı.' },
    backup: { title: 'Yedek', running: 'Yedek alınıyor…', tag: 'yedek', done: 'Yedek alındı (/var/backups).', failed: 'Yedek alınamadı. Ayrıntılar çıktıda.' },
    libs: { title: 'Kütüphane koruma', running: 'Kütüphaneler korunuyor…', tag: 'kütüphane', done: 'Oyun kütüphaneleri koruma altına alındı.', failed: 'Kütüphaneler korunamadı.' },
    scan: { title: 'Güvenlik taraması', running: 'Taranıyor…', tag: 'tarama', done: 'Tarama bitti; sonuç çıktıda.', failed: 'Tarama başarısız.' },
  };

  /** Is the running package job installing this package (by name or ports origin)? */
  function jobInstalling(name, origin) {
    const s = Build.status;
    if (!s || s.state !== 'running' || !['pkg', 'deps'].includes(s.type) || s.meta?.remove) return false;
    const m = s.meta || {};
    return (m.packages || []).includes(name) || (!!origin && ((m.origins || []).includes(origin) || (s.ports?.chain || [])[0] === origin));
  }
  /** Is the running package job removing this package? */
  function jobRemoving(name) {
    const s = Build.status;
    return !!(s && s.state === 'running' && s.type === 'pkg' && s.meta?.remove && name && (s.meta.packages || []).includes(name));
  }
  /** Ports build progress in words: which port is being worked on, for what, how many are done. */
  /** "%45" for the job titles (empty when the job's size is not known yet). */
  const jobPct = s => s?.state === 'running' && s.progress ? ` · %${s.progress.percent}` : '';

  function jobNow(s) {
    if (s?.state !== 'running') return '';
    const pr = s.progress;
    const bar = pr ? `<div class="job-pct"><strong>%${pr.percent}</strong><span class="job-pct__bar"><i style="width:${pr.percent}%"></i></span>`
      + `<span class="muted sm">${pr.done} / ${pr.total} ${pr.unit} tamamlandı${pr.count > 1 ? ` · paket ${pr.index} / ${pr.count}${pr.package ? ` (${esc(pr.package)})` : ''}` : ''}</span></div>` : '';
    const p = s.ports;
    if (!p || !p.port) return bar;
    const dur = sec => sec >= 60 ? `${Math.floor(sec / 60)} dk ${sec % 60} sn` : `${sec} sn`;
    const chain = p.chain || [];
    const names = chain.map(o => o.split('/').pop());
    const target = names[0] || (s.meta?.packages || []).join(', ');
    const phase = { Fetching: 'kaynak kodu indiriliyor', Extracting: 'arşivden açılıyor', Patching: 'yamalanıyor', Applying: 'yamalanıyor', Configuring: 'yapılandırılıyor', Building: 'derleniyor', Staging: 'kuruluyor', Installing: 'kuruluyor', Generating: 'kuruluyor', Cleaning: 'temizleniyor', Depends: 'bağımlılıkları kontrol ediliyor' }[p.phase] || 'işleniyor';
    const reason = r => /not found|file unavailable/i.test(r) ? 'dosya yok' : /timed out/i.test(r) ? 'yanıt yok' : /refused/i.test(r) ? 'bağlantı reddedildi' : r;
    const a = p.activity;
    let now;
    if (a?.kind === 'fetch') {
      now = `<strong>${esc(p.port)}</strong> için kaynak dosyası <code>${esc(a.file)}</code> indiriliyor — `
        + `<strong>${a.try}. sunucu</strong> deneniyor (<code>${esc(a.host)}</code>) · bekleme: <strong>${dur(a.secs)}</strong>`;
      if (a.failed_total) now += `<br><span class="muted">Önceki ${a.failed_total} sunucu başarısız: ${a.failed.map(f => `${esc(f.host)} (${esc(reason(f.reason))})`).join(', ')}${a.failed_total > a.failed.length ? '…' : ''}</span>`;
      if (a.secs > 40) now += `<br>Bu sunucu yanıt vermiyor; ports zaman aşımını bekliyor (her ölü sunucu birkaç dakika sürebilir). İş takılmadı, sıradaki sunucuya geçecek. `
        + `<button type="button" class="btn btn--secondary btn--sm" data-skip-fetch>${icon('arrow-right')}Bu sunucuyu atla</button>`
        + (a.distcache ? '' : `<br><span class="muted">Daha hızlısı: işi durdurup paketi yeniden kurun — yeni kurulumlar önce FreeBSD’nin kendi dosya önbelleğini dener; biten portlar yeniden derlenmez.</span>`);
    } else if (a?.kind === 'compile') {
      now = `<strong>${esc(p.port)}</strong> derleniyor — <code>${esc(a.file)}</code> (${esc(a.tool)})`;
    } else if (a?.kind === 'configure') {
      now = `<strong>${esc(p.port)}</strong> yapılandırılıyor (configure: sistem özellikleri test ediliyor)`;
    } else {
      now = `<strong>${esc(p.port)}</strong> ${phase}${a?.cmd ? ` · <code>${esc(a.cmd)}</code>` : ''}`;
    }
    const chainTxt = names.length > 1 ? `<br><span class="muted">Sıra: ${names.map((n, i) => i === names.length - 1 ? `<strong>${esc(n)}</strong>` : esc(n)).join(' → ')} — ${esc(target)} bunlara ihtiyaç duyduğu için önce sağdan sola derleniyor.</span>` : '';
    return `${bar}<strong>Şu an:</strong> ${now}${chainTxt}`
      + `<br><span class="muted">${p.done.length} port tamamlandı · <strong>${esc(target)} henüz kurulmadı</strong>`
      + (p.idle != null ? ` · son çıktı ${p.idle < 5 ? 'şimdi' : dur(p.idle) + ' önce'}` : '')
      + ' · iş bitince “tamamlandı” bildirimi gelir.</span>';
  }
  document.addEventListener('click', async e => {
    const c = e.target.closest('[data-job-cancel]');
    if (!c) return;
    const s = Build.status;
    const T = JOB_TYPES[s?.type] || JOB_TYPES.pkg;
    if (!await dialog({ title: `${T.title} iptal edilsin mi?`, tone: 'danger', iconName: 'square', confirmText: 'İptal et',
      message: 'Sunucudaki iş hemen durdurulur. O ana kadar tamamen kurulmuş bağımlılıklar kurulu kalır (yeniden kurarsanız tekrar derlenmez); yarım kalan paket kurulmamış sayılır. İsterseniz daha sonra kaldırabilirsiniz.' })) return;
    withLoading(c, async () => {
      try { await Api.post('build/stop', {}); toast('İş iptal edildi.', { type: 'success', title: T.title }); Build.refresh(true); } catch (err) { fail(err); }
    });
  });
  document.addEventListener('click', e => {
    const b = e.target.closest('[data-skip-fetch]');
    if (!b) return;
    withLoading(b, async () => {
      try {
        const r = await Api.post('build/skip-fetch', {});
        toast(r.skipped ? 'Yanıt vermeyen sunucu atlandı; sıradaki deneniyor.' : 'Şu an bekleyen bir indirme yok.', { type: r.skipped ? 'success' : 'info' });
        Build.refresh(true);
      } catch (err) { fail(err); }
    });
  });

  const JobMini = {
    render(s) {
      const old = s && s.state !== 'running' && Date.now() / 1000 - (s.started_at || 0) > 1200;
      const hide = !s || s.state === 'none' || s.type === 'build' || old;
      const T = s ? (JOB_TYPES[s.type] || JOB_TYPES.pkg) : null;
      const lines = hide ? [] : [...$$('#b-log .ln')].slice(-14).map(l => l.textContent);
      $$('[data-job-mini]').forEach(card => {
        card.hidden = hide;
        if (hide) return;
        const q = k => card.querySelector(`[data-jm="${k}"]`);
        const running = s.state === 'running';
        q('dot').className = 'status-dot ' + (running ? 'is-busy' : s.state === 'done' ? 'is-online' : 'is-offline');
        q('title').textContent = running ? T.running + jobPct(s) : s.state === 'done' ? T.title + ' tamamlandı' : T.title + (s.state === 'stopped' ? ' durduruldu' : ' başarısız');
        const sec = Math.max(0, Math.floor(Date.now() / 1000) - (s.started_at || 0));
        q('time').textContent = `${Math.floor(sec / 60)}:${String(sec % 60).padStart(2, '0')}`;
        q('cancel').hidden = !running;
        const now = jobNow(s);
        q('now').hidden = !now;
        q('now').innerHTML = now;
        const log = q('log');
        log.textContent = lines.join('\n');
        log.scrollTop = log.scrollHeight;
      });
    },
  };

  /**
   * "Back up your server first — just in case." Shown before every package / system change.
   * Returns null (cancelled) or { backup: true|false }. With backup the copy runs in the SAME
   * server job right before the change.
   */
  let backupInfo = null;
  async function backupGate({ title, message = '', confirmText = 'Devam', tone = 'primary', iconName = 'download', autoremove = false }) {
    if (!backupInfo || Date.now() - backupInfo.at > 60000) {
      try { backupInfo = { ...(await Api.get('system/backups', undefined, { passive: true })), at: Date.now() }; } catch { backupInfo = { last: null, backups: [], at: Date.now() }; }
    }
    const last = backupInfo.last;
    const fresh = last && Date.now() / 1000 - last < 6 * 3600;
    const v = await dialog({
      title, confirmText, tone, iconName,
      message: message + `<div class="notice notice--warning backup-warn"><div><strong>Sunucunuzu yedekleyin — ne olur ne olmaz.</strong><br>`
        + (last ? `Son yedek: <strong>${esc(timeAgo(last))}</strong> (${esc(new Date(last * 1000).toLocaleString('tr'))}).` : '<strong>Panelden alınmış hiç yedek yok.</strong>')
        + ` Yedek; sistem ayarlarını, oyun klasörünü ve oyun veritabanlarını <code>/var/backups</code> altına alır.</div></div>`,
      fields: [{ name: 'backup', label: 'Yedek', value: fresh ? '0' : '1', options: [
        { value: '1', label: 'Önce yedek al, sonra devam et (önerilen)' },
        { value: '0', label: fresh ? 'Yedeksiz devam et (son yedek yeni)' : 'Yedeksiz devam et' },
      ] }, ...(autoremove ? [{ name: 'autoremove', label: 'Bağımlılıklar', value: '1', options: [
        { value: '1', label: 'Kullanılmayan bağımlılıkları da kaldır (önerilen)' },
        { value: '0', label: 'Yalnızca bu paketi kaldır' },
      ] }] : [])],
    });
    if (!v) return null;
    backupInfo = null; // a new backup may be taken
    return { backup: v.backup === '1', autoremove: v.autoremove === '1' };
  }

  /** Starts a server job from any page and follows it. */
  async function startJob(route, body, msg) {
    try {
      const r = await Api.post(route, body || {});
      Build.resetLog();
      toast(msg + '\nİş sunucuda çalışır; sayfayı kapatsanız veya bağlantı kopsa da devam eder. Bitince ayrıca bildirilir.', { title: 'İş başlatıldı (henüz bitmedi)', timeout: 8000 });
      Build.refresh(true);
      return r;
    } catch (e) { fail(e); return null; }
  }

  /* =====================================================================
     Catalog: source line + the owner's own packages / tools
     ===================================================================== */
  const CatalogUI = {
    custom: null,
    line(st) {
      if (!st) return '';
      const when = st.fetched_at ? ` · ${timeAgo(st.checked_at || st.fetched_at)} kontrol edildi` : '';
      const own = st.custom.packages + st.custom.tools;
      const src = st.source === 'remote'
        ? `${icon('globe')}Katalog: <strong>${esc(st.name || st.url)}</strong> · sürüm ${esc(st.version)}${when}`
        : `${icon('book')}Katalog: <strong>yerleşik</strong>${st.enabled ? (st.error ? ` · merkezi katalog: <span class="text-warn">${esc(st.error)}</span>` : ' · merkezi katalog henüz alınmadı') : ' · merkezi katalog kapalı'}`;
      return src + (own ? ` · <span class="badge badge--own">${own} özel kayıt</span>` : '')
        + (can('settings.manage') ? ` <a class="link" href="#settings" data-goto-settings="set-catalog">Ayarlar</a>` : '');
    },
    async load() {
      try { const r = await Api.get('catalog', undefined, { passive: true }); this.custom = r; } catch { this.custom = null; }
      return this.custom;
    },
    async addPackage(existing = null) {
      const meta = this.custom || await this.load();
      const cats = Object.entries(meta?.package_categories || {}).map(([value, label]) => ({ value, label }));
      if (!cats.some(c => c.value === 'custom')) cats.push({ value: 'custom', label: 'Benim paketlerim' });
      const v = await dialog({
        title: existing ? 'Paketi düzenle' : 'Kendi paketini ekle', iconName: 'plus', confirmText: 'Kaydet', wide: true,
        message: 'FreeBSD paket adını ve port yolunu yazın (FreshPorts’ta “Port details” başlığında görünür, ör. <code>sysutils/htop</code>). Paket bu panelin kataloğuna eklenir; merkezi katalog güncellense de silinmez.',
        fields: [
          { name: 'name', label: 'Paket adı', value: existing?.name || '', placeholder: 'ör. htop', mono: true },
          { name: 'origin', label: 'Port yolu (kategori/ad)', value: existing?.origin || '', placeholder: 'ör. sysutils/htop', mono: true },
          { name: 'title', label: 'Görünen ad', value: existing?.title || '', placeholder: 'ör. htop' },
          { name: 'desc', label: 'Açıklama', value: existing?.desc || '', textarea: true, rows: 2 },
          { name: 'cat', label: 'Kategori', options: cats, value: existing?.cat || 'custom' },
        ],
      });
      if (!v) return;
      try {
        await Api.post('catalog/custom/package', v);
        toast(`${v.name} kataloğa eklendi.`, { type: 'success' });
        await this.load();
        Pkgs.load();
      } catch (e) { fail(e); }
    },
    async addTool(existing = null) {
      const meta = this.custom || await this.load();
      const cats = Object.entries(meta?.tool_categories || {}).map(([value, label]) => ({ value, label }));
      const v = await dialog({
        title: existing ? 'Aracı düzenle' : 'Kendi güvenlik aracını ekle', iconName: 'shield', confirmText: 'Kaydet', wide: true,
        message: 'Güvenlik duvarı, engelleyici, tarayıcı… FreeBSD’de çalışan her aracı ekleyebilirsiniz. Kurulunca sol menüde kendi penceresi açılır (servis kontrolü, ayar dosyaları, hazır komutlar).',
        fields: [
          { name: 'name', label: 'Ad', value: existing?.name || '', placeholder: 'ör. Benim güvenlik duvarım' },
          { name: 'cat', label: 'Kategori', options: cats, value: existing?.cat || 'firewall' },
          { name: 'kind', label: 'Kaynak', options: [{ value: 'pkg', label: 'Paket / port (kurulabilir)' }, { value: 'base', label: 'Sistemde zaten var / elle kuruldu' }], value: existing?.kind || 'pkg' },
          { name: 'origin', label: 'Port yolu (paket ise)', value: existing?.origin || '', placeholder: 'ör. security/sshguard', mono: true },
          { name: 'service', label: 'Servis adı (rc.d, varsa)', value: existing?.service || '', placeholder: 'ör. sshguard', mono: true },
          { name: 'desc', label: 'Açıklama', value: existing?.desc || '', textarea: true, rows: 2 },
          { name: 'config', label: 'Ayar dosyaları (her satıra bir tam yol)', value: (existing?.config || []).join('\n'), textarea: true, rows: 2, mono: true, placeholder: '/usr/local/etc/arac.conf' },
          { name: 'cmds', label: 'Hazır komutlar (her satıra “Etiket | komut”)', value: (existing?.cmds || []).map(c => c[0] + ' | ' + c[1]).join('\n'), textarea: true, rows: 3, mono: true, placeholder: 'Durum | arac status' },
          { name: 'docs', label: 'Belge bağlantısı', value: existing?.docs || '', placeholder: 'https://…', mono: true },
        ],
      });
      if (!v) return;
      if (existing) v.key = existing.key;
      try {
        await Api.post('catalog/custom/tool', v);
        toast(`${v.name} güvenlik kütüphanesine eklendi.`, { type: 'success' });
        await this.load();
        await Sec.load();
      } catch (e) { fail(e); }
    },
    async remove(type, id) {
      if (!await dialog({ title: 'Özel kayıt silinsin mi?', tone: 'danger', iconName: 'trash', confirmText: 'Sil', message: `<code>${esc(id)}</code> katalogdan kaldırılır. Sunucuda kuruluysa paketin kendisi silinmez.` })) return;
      try {
        await Api.post('catalog/custom/delete', { type, id });
        toast('Silindi.', { type: 'success' });
        await this.load();
        type === 'package' ? Pkgs.load() : Sec.load();
      } catch (e) { fail(e); }
    },
    find(type, id) {
      const list = type === 'package' ? this.custom?.custom.packages : this.custom?.custom.tools;
      return (list || []).find(x => (type === 'package' ? x.name : x.key) === id) || null;
    },
  };

  /* =====================================================================
     Package installer
     ===================================================================== */
  const Pkgs = {
    data: null,
    sel: new Map(),   // name → {name, origin, installed}
    async load(refresh = false) {
      try {
        this.data = await Api.get('packages', refresh ? { refresh: 1 } : undefined);
        this.render();
      } catch (e) {
        $('#pk-cats').innerHTML = `<div class="card"><p class="muted">${esc(e.message)}</p></div>`;
      }
    },
    modeBanner() {
      const d = this.data;
      const s = d.system;
      const L = d.links;
      if (d.mode === 'pkg') {
        return `<div class="result result--ok"><span class="result__icon">${icon('check')}</span><div><strong>Hazır paket deposu çalışıyor</strong> · ${esc(s.abi)} · ${d.installed_count} paket kurulu. Paketler saniyeler içinde kurulur.</div></div>`;
      }
      if (d.mode === 'ports') {
        return `<div class="result result--warn"><span class="result__icon">${icon('alert')}</span><div><strong>Paket deposu kapalı — kaynaktan (ports) kurulum</strong><br>FreeBSD ${esc(s.release)} için hazır paket sunulmuyor${d.eol ? ' (sürüm desteği bitti)' : ''}. Seçtiğiniz paketler sunucuda derlenir: küçük araçlar dakikalar, gcc / llvm / mysql gibi büyük paketler <strong>saatler</strong> sürebilir. ${d.ports.updated ? 'Ports ağacı: ' + new Date(d.ports.updated * 1000).toLocaleDateString('tr') : ''}<br><a class="link" href="${esc(L.upgrade)}" target="_blank" rel="noopener">Kalıcı çözüm: FreeBSD sürümünü yükseltmek</a></div></div>`;
      }
      return `<div class="result result--error"><span class="result__icon">${icon('x')}</span><div><strong>Paket deposu kapalı ve ports ağacı yok</strong><br>FreeBSD ${esc(s.release)} (${esc(s.arch)}) için FreeBSD artık hazır paket yayınlamıyor${d.eol ? ' — sürüm desteği bitti' : ''}. İki yol var:
        <ol class="steps-help"><li><strong>Ports ağacını kurun</strong> (önerilen, hemen): bu sürümün resmî ports arşivi (~45 MB) indirilip <code>/usr/ports</code>’a açılır; paketler kaynaktan derlenir.<div class="b-actions" style="margin-top:8px"><button class="btn btn--primary btn--sm" id="pk-ports">${icon('download')}Ports ağacını kur</button></div></li>
        <li><strong>FreeBSD’yi yükseltin</strong> (kalıcı): “Sistem ve veritabanı” sekmesindeki adımlarla. <a class="link" href="${esc(L.eol)}" target="_blank" rel="noopener">Desteklenmeyen sürümler</a></li></ol></div></div>`;
    },
    matches(it, q) {
      if (!q) return true;
      return (it.name + ' ' + it.title + ' ' + (it.desc || '') + ' ' + it.origin).toLocaleLowerCase('tr').includes(q);
    },
    itemHTML(it, compact = false) {
      const usable = it.installed || it.available;
      const checked = this.sel.has(it.name);
      const state = it.installed ? `<span class="badge badge--success">kurulu ${esc(it.installed)}</span>` : jobInstalling(it.name, it.origin) ? '<span class="badge badge--warning">kuruluyor…</span>' : it.available ? `<span class="badge badge--outline">${it.available === 'ports' ? 'ports' : esc(it.available)}</span>` : '<span class="badge">kaynakta yok</span>';
      if (compact) {
        return `<label class="pk-chip${it.installed ? ' is-installed' : ''}${usable ? '' : ' is-off'}" title="${esc(it.origin)}${it.available && it.available !== 'ports' ? ' · ' + esc(it.available) : ''}">
          <input type="checkbox" class="check" data-pk="${esc(it.name)}" data-origin="${esc(it.origin)}"${checked ? ' checked' : ''}${usable ? '' : ' disabled'}>
          <span>${esc(it.title.replace(/^.*? (?=[0-9])/, ''))}</span>${it.installed ? icon('check') : ''}</label>`;
      }
      return `<label class="pk-item${it.installed ? ' is-installed' : ''}${usable ? '' : ' is-off'}">
        <input type="checkbox" class="check" data-pk="${esc(it.name)}" data-origin="${esc(it.origin)}"${checked ? ' checked' : ''}${usable ? '' : ' disabled'}>
        <span class="pk-item__body">
          <span class="pk-item__top"><strong>${esc(it.title)}</strong>${it.m2 ? '<span class="badge badge--primary">Metin2</span>' : ''}${it.custom ? '<span class="badge badge--own">Özel</span>' : ''}${state}${it.custom ? `<span class="own-acts"><button type="button" class="icon-btn icon-btn--sm" data-own-edit="package|${esc(it.name)}" title="Düzenle">${icon('edit')}</button><button type="button" class="icon-btn icon-btn--sm" data-own-del="package|${esc(it.name)}" title="Sil">${icon('trash')}</button></span>` : ''}</span>
          <span class="pk-item__desc">${esc(it.desc || '')}</span>
          <span class="pk-item__meta mono">${esc(it.name)} · <a class="link" href="${esc(it.link)}" target="_blank" rel="noopener">${esc(it.origin)}</a></span>
        </span>
      </label>`;
    },
    render() {
      const d = this.data;
      if (!d) return;
      $('#pk-mode').innerHTML = this.modeBanner();
      $('#pk-catalog').innerHTML = CatalogUI.line(d.catalog);
      const q = $('#pk-q').value.trim().toLocaleLowerCase('tr');
      const onlyM2 = $('#pk-m2').checked, onlyInst = $('#pk-inst').checked;
      const keep = it => this.matches(it, q) && (!onlyM2 || it.m2) && (!onlyInst || it.installed);
      $('#pk-cats').innerHTML = d.categories.map(c => {
        const items = c.items.filter(keep);
        const fams = c.families.map(f => {
          const vs = f.versions.filter(v => keep({ ...v, title: f.title + ' ' + v.title, desc: f.desc, m2: f.m2 }));
          if (!vs.length && (q || onlyInst || onlyM2)) return '';
          return `<div class="pk-fam"><div class="pk-fam__head"><strong>${esc(f.title)}</strong>${f.m2 ? '<span class="badge badge--primary">Metin2</span>' : ''}</div><p class="pk-fam__desc">${esc(f.desc)}</p>
            <div class="pk-fam__list">${vs.length ? vs.map(v => this.itemHTML(v, true)).join('') : `<span class="muted sm">${d.mode === 'none' ? 'Paket kaynağı yok (yukarıya bakın).' : 'Bu kaynakta sürüm bulunamadı.'}</span>`}</div></div>`;
        }).join('');
        if (!items.length && !fams) return '';
        return `<div class="card pk-cat"><div class="card__head"><h2>${esc(c.label)}</h2></div>${fams ? `<div class="pk-fams">${fams}</div>` : ''}${items.length ? `<div class="pk-grid">${items.map(it => this.itemHTML(it)).join('')}</div>` : ''}</div>`;
      }).join('') || '<div class="card"><p class="muted">Eşleşen paket yok. “Tüm depoda ara” ile sunucunun deposunda arayın.</p></div>';
      hydrateIcons($('[data-view="packages"]'));
      this.renderBar();
    },
    renderBar() {
      const n = this.sel.size;
      $('#pk-bar').hidden = !n;
      const inst = [...this.sel.values()].filter(x => x.installed).length;
      $('#pk-bar-text').textContent = `${n} paket seçildi` + (inst ? ` (${inst} kurulu)` : '');
      $('#pk-remove').hidden = !inst;
    },
    findItem(name) {
      for (const c of this.data?.categories || []) {
        for (const it of c.items) if (it.name === name) return it;
        for (const f of c.families) for (const v of f.versions) if (v.name === name) return v;
      }
      return (this.searchItems || []).find(x => x.name === name) || null;
    },
    toggle(input) {
      const name = input.dataset.pk;
      if (input.checked) {
        const it = this.findItem(name);
        this.sel.set(name, { name, origin: input.dataset.origin || null, installed: !!it?.installed });
      } else this.sel.delete(name);
      this.renderBar();
    },
    async searchServer(btn) {
      const q = $('#pk-q').value.trim();
      if (q.length < 2) { toast('En az 2 karakter yazın.', { type: 'warning' }); return; }
      await withLoading(btn, async () => {
        const box = $('#pk-results');
        try {
          const r = await Api.get('packages/search', { q });
          this.searchItems = r.items.map(x => ({ ...x, title: x.name, m2: false }));
          box.hidden = false;
          box.innerHTML = `<div class="card__head"><div><h2>Depoda “${esc(q)}”</h2><p class="muted sm">${r.mode === 'pkg' ? 'Hazır paket deposu' : r.mode === 'ports' ? 'Ports ağacı' : 'Paket kaynağı yok'} · ${r.items.length} sonuç</p></div><button class="icon-btn" id="pk-results-x" aria-label="Kapat">${icon('x')}</button></div>`
            + (r.items.length ? `<div class="pk-grid">${this.searchItems.map(it => this.itemHTML(it)).join('')}</div>` : '<p class="muted">Sonuç yok.</p>');
          hydrateIcons(box);
        } catch (e) { fail(e); }
      });
    },
    async install(btn) {
      const items = [...this.sel.values()].filter(x => !x.installed);
      if (!items.length) { toast('Seçilenlerin hepsi zaten kurulu.', { type: 'info' }); return; }
      const mode = this.data?.mode;
      if (mode === 'none') { toast('Önce ports ağacını kurun veya sistemi yükseltin (yukarıdaki uyarı).', { type: 'warning', timeout: 8000 }); return; }
      const big = items.filter(x => /^(gcc|llvm|mysql|mariadb|node|boost|php|python)/.test(x.name));
      const g = await backupGate({
        title: `${items.length} paket kurulsun mu?`, confirmText: 'Kur', iconName: 'download',
        message: `<code class="code-block">${esc(items.map(x => x.name).join(' '))}</code>`
          + (mode === 'ports' ? `Kaynaktan derlenecek (ports).${big.length ? ` <strong>${esc(big.map(x => x.name).join(', '))}</strong> çok uzun sürebilir (tek işlemcide saatler); oyun düşük öncelikle etkilenmeden çalışmaya devam eder.` : ''}` : 'Hazır paket deposundan kurulacak.')
          + ' Bağımlılıklar otomatik kurulur.',
      });
      if (!g) return;
      await withLoading(btn, async () => {
        if (await startJob('packages/install', { packages: items.map(({ name, origin }) => ({ name, origin })), backup: g.backup }, (g.backup ? 'Önce yedek alınıyor, ardından ' : '') + `${items.length} paket kuruluyor.`)) { this.sel.clear(); this.renderBar(); }
      });
    },
    async remove(btn) {
      const names = [...this.sel.values()].filter(x => x.installed).map(x => x.name);
      if (!names.length) return;
      const g = await backupGate({
        title: 'Paketler kaldırılsın mı?', tone: 'danger', iconName: 'trash', confirmText: 'Kaldır', autoremove: true,
        message: `<code class="code-block">${esc(names.join(' '))}</code>Başka paketlerin ihtiyaç duyduğu paketler kaldırılmaz (panel önce kontrol eder). game/db dosyalarının kullandığı bir kütüphaneyi kaldırmak oyunun açılmasını engelleyebilir.`,
      });
      if (!g) return;
      await withLoading(btn, async () => {
        if (await startJob('packages/remove', { packages: names, backup: g.backup, autoremove: g.autoremove }, (g.backup ? 'Önce yedek alınıyor, ardından ' : '') + `${names.length} paket kaldırılıyor.`)) { this.sel.clear(); this.renderBar(); }
      });
    },
  };

  /* =====================================================================
     System & database versions (guarded, step by step)
     ===================================================================== */
  const Sys = {
    data: null,
    plan: null,
    done: new Set(),
    async load() {
      if (!can('settings.manage')) return;
      try {
        this.data = await Api.get('system');
        this.render();
      } catch (e) { $('#sys-body').innerHTML = `<div class="card"><p class="muted">${esc(e.message)}</p></div>`; }
    },
    render() {
      const d = this.data;
      const os = d.os, db = d.db;
      const lvl = { danger: ['x', 'error'], warning: ['alert', 'warn'], info: ['info', 'info'] };
      const fmtD = ts => ts ? new Date(ts * 1000).toLocaleString('tr') : '—';
      const best = [...d.targets].reverse().find(t => t.repo) || d.targets[d.targets.length - 1];
      const targetOpt = t => `<option value="${esc(t.version)}"${t === best ? ' selected' : ''}>${esc(t.version)} · ${t.major ? 'büyük sürüm' : 'ara sürüm'} · ${t.repo ? 'paket deposu var' : 'paket deposu yok'}${t.eol ? ' · destek ' + esc(t.eol) + '’e kadar' : ''}</option>`;
      $('#sys-body').innerHTML = `
        <div class="sys-grid">
          <div class="card">
            <div class="card__head"><div><h2>İşletim sistemi</h2><p class="muted sm">FreeBSD ${esc(os.release)} · ${esc(os.arch)} · çekirdek ${esc(os.kernel)}</p></div>
              <span class="badge ${os.supported ? 'badge--success' : 'badge--danger'}">${os.supported ? 'Destekleniyor' : 'Desteği bitti'}${os.eol ? ' · ' + esc(os.eol) : ''}</span></div>
            <div class="sys-facts"><span>${icon('package')}Paket deposu: <strong>${os.repo ? 'açık' : 'kapalı'}</strong></span><span>${icon('clock')}Açılış: ${fmtD(os.boot)}</span><span>${icon('drive')}Boş alan: ${Object.entries(d.disk).map(([m, b]) => esc(m) + ' ' + fmtBytes(b)).join(', ')}</span><span>${icon('terminal')}tmux: ${d.tmux ? 'var' : 'yok'}</span></div>
            <div class="sys-checks">${d.checks.map(c => `<div class="result result--${lvl[c.level][1]}"><span class="result__icon">${icon(lvl[c.level][0])}</span><div><strong>${esc(c.title)}</strong><br>${esc(c.detail)}</div></div>`).join('')}</div>
          </div>

          <div class="card">
            <div class="card__head"><div><h2>1 · Güvenli hazırlık</h2><p class="muted sm">Sürüm değiştirmeden önce. Her ikisi de mevcut sistemde hiçbir şeyi bozmaz.</p></div></div>
            <div class="sys-step">
              <div><strong>Yedek al</strong><p class="muted sm">/etc, /usr/local/etc, oyun klasörü ve oyun veritabanlarının dökümü → <code>/var/backups/m2panel-tarih</code></p>
                ${d.backups.length ? `<ul class="mini-list">${d.backups.slice(-3).reverse().map(b => `<li><code>${esc(b.path)}</code> · ${fmtBytes(b.size)}</li>`).join('')}</ul>` : '<p class="text-warn sm">Henüz yedek yok.</p>'}</div>
              <button class="btn btn--secondary btn--sm" id="sys-backup">${icon('archive')}Yedek al</button>
            </div>
            <div class="sys-step">
              <div><strong>Oyun kütüphanelerini koru</strong><p class="muted sm">game/db’nin kullandığı ${d.libs.length ? esc([...new Set(d.libs.map(l => l.lib.split('/').pop()))].join(', ')) : 'paket kütüphaneleri'} → <code>${esc(d.protected.dir)}</code>. Paketler güncellenip silinse de oyun açılır.</p>
                <p class="sm ${d.protected.missing.length ? 'text-warn' : 'text-ok'}">${d.protected.missing.length ? d.protected.missing.length + ' bağlantı korunmuyor' : 'Hepsi korunuyor ✓'}</p></div>
              <button class="btn btn--secondary btn--sm" id="sys-libs">${icon('shield')}Kütüphaneleri koru</button>
            </div>
            ${d.tmux ? '' : `<div class="sys-step"><div><strong>tmux kur</strong><p class="muted sm">Yükseltme komutları bağlantı kopsa da sürsün diye.</p></div><button class="btn btn--secondary btn--sm" id="sys-tmux">${icon('download')}tmux kur</button></div>`}
          </div>
        </div>

        <div class="card">
          <div class="card__head"><div><h2>2 · FreeBSD sürümünü yükselt</h2><p class="muted sm">Hedefler FreeBSD güncelleme sunucularında gerçekten var olanlardır. Komutlar kalıcı terminale yazılır; her birini siz çalıştırırsınız — yeniden başlatma ve dosya birleştirmeleri otomatik yapılmaz.</p></div></div>
          ${d.targets.length ? `<div class="sys-row"><select class="input select" id="sys-target">${d.targets.map(targetOpt).join('')}</select><button class="btn btn--primary" id="sys-os-plan">${icon('list')}Adımları göster</button><a class="link sm" href="${esc(d.links.upgrade)}" target="_blank" rel="noopener">FreeBSD el kitabı</a></div>` : '<p class="muted">Güncelleme sunucularında daha yeni bir sürüm bulunamadı.</p>'}
          <div id="sys-os-out"></div>
        </div>

        <div class="card">
          <div class="card__head"><div><h2>3 · Veritabanı sürümü</h2><p class="muted sm">${db.server ? `Kurulu: <strong>${esc(db.server.name)}</strong> (${esc(db.version || db.server.version)})` : 'Kurulu veritabanı sunucusu bulunamadı'} · veri ${db.size != null ? fmtBytes(db.size) : '—'} (${esc(db.dir)}) · ${db.running ? 'çalışıyor' : 'durmuş'}</p></div></div>
          ${db.available.length ? `<div class="sys-row"><select class="input select" id="sys-db-target">${db.available.map(x => `<option value="${esc(x.name)}">${esc(x.name)} · ${esc(x.version)}</option>`).join('')}</select><button class="btn btn--primary" id="sys-db-plan">${icon('list')}Adımları göster</button><a class="link sm" href="${esc(d.links.mysql_upgrade)}" target="_blank" rel="noopener">MySQL yükseltme yolları</a></div>`
            : `<p class="muted">Paket kaynağında başka veritabanı sürümü yok${os.repo ? '' : ' (depo kapalı; ports ağacı kurulunca ports’taki sürümler listelenir)'}.</p>`}
          <div id="sys-db-out"></div>
        </div>`;
      hydrateIcons($('#sys-body'));
    },
    planHTML(plan, kind) {
      const risk = { low: ['', 'düşük'], medium: ['badge--warning', 'orta'], high: ['badge--danger', 'yüksek'] };
      const warn = [...(plan.blockers || []).map(b => b.title + ': ' + b.detail), ...(plan.warnings || [])];
      return `${warn.length ? `<div class="sys-checks">${warn.map(w => `<div class="result result--warn"><span class="result__icon">${icon('alert')}</span><div>${esc(w)}</div></div>`).join('')}</div>` : ''}
        <ol class="sys-plan">${plan.steps.map((st, i) => `<li class="${this.done.has(kind + i) ? 'is-done' : ''}">
          <div class="sys-plan__head"><label class="checkbox"><input type="checkbox" class="check" data-plan-done="${kind + i}"${this.done.has(kind + i) ? ' checked' : ''}><strong>${esc(st.title)}</strong></label>
            <span class="badge ${risk[st.risk][0]}">risk: ${risk[st.risk][1]}</span>${st.reboot ? '<span class="badge badge--danger">yeniden başlatır</span>' : ''}</div>
          ${st.note ? `<p class="muted sm">${esc(st.note)}</p>` : ''}
          <div class="sys-plan__cmd"><code>${esc(st.cmd)}</code>
            <button class="icon-btn icon-btn--sm" data-plan-copy="${kind}:${i}" title="Kopyala">${icon('copy')}</button>
            ${can('terminal') ? `<button class="btn btn--secondary btn--sm" data-plan-type="${kind}:${i}">${icon('type-in')}Terminale yaz</button>` : ''}</div>
        </li>`).join('')}</ol>`;
    },
    async showPlan(kind, btn) {
      const target = $(kind === 'os' ? '#sys-target' : '#sys-db-target').value;
      const ok = await dialog({
        title: kind === 'os' ? `FreeBSD ${target} planı` : `${target} planı`, tone: 'warning', iconName: 'alert', confirmText: 'Anladım, adımları göster',
        message: kind === 'os'
          ? 'Sürüm yükseltme <strong>sunucunun açılmamasıyla</strong> sonuçlanabilir. Sağlayıcınızın konsoluna (KVM / VNC / rescue) erişiminiz olduğundan emin olun. Önce yedek alın ve kütüphaneleri koruyun.'
          : 'Veritabanı sürümü değiştirmek oyun verisini taşımayı gerektirir. Eski veri klasörü silinmez, kenara alınır; ama önce mutlaka yedek alın ve oyunu kapatın.',
      });
      if (!ok) return;
      await withLoading(btn, async () => {
        try {
          const { plan } = await Api.post(kind === 'os' ? 'system/os-plan' : 'system/db-plan', { target });
          this.plan = { ...(this.plan || {}), [kind]: plan };
          $(kind === 'os' ? '#sys-os-out' : '#sys-db-out').innerHTML = this.planHTML(plan, kind);
          hydrateIcons($('#sys-body'));
        } catch (e) { fail(e); }
      });
    },
    async typeStep(ref) {
      const [kind, i] = ref.split(':');
      const st = this.plan?.[kind]?.steps[+i];
      if (!st) return;
      if (st.risk === 'high' && !await dialog({ title: st.title, tone: 'danger', iconName: 'alert', confirmText: 'Terminale yaz',
        message: `Yüksek riskli adım:<code class="code-block">${esc(st.cmd)}</code>${esc(st.note || '')}<br>Komut terminale yazılır ama çalıştırılmaz; Enter’a siz basarsınız.` })) return;
      go('terminal');
      Term.whenReady(() => Term.type(st.cmd));
    },
  };

  $$('[data-pk-tab]').forEach(b => b.addEventListener('click', () => {
    $$('[data-pk-tab]').forEach(x => x.classList.toggle('is-active', x === b));
    $$('[data-pk-pane]').forEach(p => { p.hidden = p.dataset.pkPane !== b.dataset.pkTab; });
    if (b.dataset.pkTab === 'sys' && !Sys.data) Sys.load();
  }));
  $('#pk-refresh').addEventListener('click', e => withLoading(e.currentTarget, () => ($('[data-pk-tab="sys"]').classList.contains('is-active') ? Sys.load() : Pkgs.load(true))));
  $('#pk-q').addEventListener('input', () => Pkgs.render());
  $('#pk-q').addEventListener('keydown', e => { if (e.key === 'Enter') Pkgs.searchServer($('#pk-search-server')); });
  $('#pk-m2').addEventListener('change', () => Pkgs.render());
  $('#pk-inst').addEventListener('change', () => Pkgs.render());
  $('#pk-search-server').addEventListener('click', e => Pkgs.searchServer(e.currentTarget));
  $('#pk-add-own').addEventListener('click', () => CatalogUI.addPackage());
  // own entries: edit / delete buttons inside package and tool cards (also inside <label>)
  document.addEventListener('click', async e => {
    const add = e.target.closest('[data-own-add-tool]');
    if (add) { e.preventDefault(); return CatalogUI.addTool(); }
    const ed = e.target.closest('[data-own-edit]');
    const del = e.target.closest('[data-own-del]');
    if (!ed && !del) return;
    e.preventDefault();
    e.stopPropagation();
    const [type, id] = (ed || del).dataset[ed ? 'ownEdit' : 'ownDel'].split('|');
    if (del) return CatalogUI.remove(type, id);
    if (!CatalogUI.custom) await CatalogUI.load();
    const item = CatalogUI.find(type, id);
    type === 'package' ? CatalogUI.addPackage(item) : CatalogUI.addTool(item);
  }, true);
  $('#pk-install').addEventListener('click', e => Pkgs.install(e.currentTarget));
  $('#pk-remove').addEventListener('click', e => Pkgs.remove(e.currentTarget));
  $('#pk-clear').addEventListener('click', () => { Pkgs.sel.clear(); Pkgs.render(); $('#pk-results').querySelectorAll('[data-pk]').forEach(i => { i.checked = false; }); });
  document.querySelector('[data-view="packages"]').addEventListener('change', e => {
    const cb = e.target.closest('[data-pk]');
    if (cb) Pkgs.toggle(cb);
    const done = e.target.closest('[data-plan-done]');
    if (done) { done.checked ? Sys.done.add(done.dataset.planDone) : Sys.done.delete(done.dataset.planDone); done.closest('li').classList.toggle('is-done', done.checked); }
  });
  document.querySelector('[data-view="packages"]').addEventListener('click', e => {
    if (e.target.closest('#pk-results-x')) { $('#pk-results').hidden = true; return; }
    if (e.target.closest('#pk-ports')) {
      backupGate({ title: 'Ports ağacı kurulsun mu?', iconName: 'download', confirmText: 'Kur',
        message: `Bu sürümün resmî ports arşivi indirilip <code>/usr/ports</code> klasörüne açılır:<code class="code-block">${esc((Pkgs.data?.ports.source || []).join('\n'))}</code>Mevcut hiçbir şey değişmez; yalnızca paketleri kaynaktan derleyebilmek için gerekli tarifler eklenir.` })
        .then(g => g && startJob('packages/ports', { backup: g.backup }, 'Ports ağacı indiriliyor (~45 MB).'));
      return;
    }
    const b = e.target.closest('button');
    if (!b) return;
    if (b.id === 'sys-backup') withLoading(b, () => startJob('system/backup', {}, 'Yedek alınıyor.'));
    else if (b.id === 'sys-libs') withLoading(b, () => startJob('system/protect-libs', {}, 'Kütüphaneler korunuyor.'));
    else if (b.id === 'sys-tmux') backupGate({ title: 'tmux kurulsun mu?' }).then(g => g && withLoading(b, () => startJob('packages/install', { packages: [{ name: 'tmux', origin: 'sysutils/tmux' }], backup: g.backup }, 'tmux kuruluyor.')));
    else if (b.id === 'sys-os-plan') Sys.showPlan('os', b);
    else if (b.id === 'sys-db-plan') Sys.showPlan('db', b);
    else if (b.dataset.planType) Sys.typeStep(b.dataset.planType);
    else if (b.dataset.planCopy) { const [k, i] = b.dataset.planCopy.split(':'); copyText(Sys.plan[k].steps[+i].cmd, 'Komut kopyalandı'); }
  });

  /* =====================================================================
     Security centre: attack overview + one window per protection tool
     ===================================================================== */
  const Sec = {
    data: null,
    tab: 'overview',
    extra: {},
    timer: null,
    TABS: [
      ['overview', 'Genel bakış', null],
      ['pf', 'Güvenlik duvarı', 'pf'],
      ['fail2ban', 'Fail2ban', 'fail2ban'],
      ['sshguard', 'SSHGuard', 'sshguard'],
      ['blacklistd', 'blacklistd', 'blacklistd'],
      ['logcheck', 'logcheck', 'logcheck'],
      ['scan', 'Taramalar', null],
    ],
    tool(k) { return this.data?.tools.find(t => t.key === k); },
    visibleTab(k, tool) { return !tool || k === 'pf' || this.tool(tool)?.installed; },

    async load(navOnly = false) {
      if (!can('settings.manage') || !SERVER?.configured) return;
      try {
        this.data = await Api.get('security', undefined, { passive: navOnly });
      } catch (e) {
        if (!navOnly) $('#sec-body').innerHTML = `<div class="card"><p class="muted">${esc(e.message)}</p></div>`;
        return;
      }
      this.renderNav();
      this.renderPending();
      if (VIEWS[current]?.section === 'security' || current === 'security') this.render();
    },
    enter(tab) {
      this.tab = tab || 'overview';
      if (!this.data) { this.load(); return; }
      this.render();
    },

    /** Left menu: one entry per protection tool that is there (eklentilere göre pencereler). */
    renderNav() {
      const d = this.data;
      const dot = t => `<span class="status-dot ${t.running ? 'is-online' : t.running === false ? 'is-offline' : 'is-idle'}"></span>`;
      const items = [['sec-pf', 'Güvenlik duvarı', this.tool('pf')]];
      for (const t of d.tools) {
        if (!t.installed || t.key === 'pf') continue;
        const generic = !t.special && (t.service || t.has_cmds);
        if (generic) VIEWS['sec-t-' + t.key] = { title: t.name, perm: 'settings.manage', section: 'security', tab: 'tool:' + t.key };
        // tools that ship with FreeBSD are always "installed": list them only when actually in use
        if (t.kind === 'base' && !t.running && !t.boot) continue;
        if (t.special) items.push(['sec-' + t.key, t.name.split(' / ')[0], t]);
        else if (generic) items.push(['sec-t-' + t.key, t.name, t]);
      }
      items.push(['sec-scan', 'Taramalar', null]);
      const navSec = $('#nav-security');
      if (navSec) {
        navSec.innerHTML = items.map(([v, label, t]) => `<a class="nav__link nav__link--sub${current === v ? ' is-active' : ''}" href="#${v}" data-view-link="${v}" data-tip="${esc(label)}">${t ? dot(t) : icon('search')}<span>${esc(label)}</span></a>`).join('');
        hydrateIcons(navSec);
      }
      const warn = !d.pf.enabled || d.pf.pending;
      const secCount = $('#sec-count');
      if (secCount) {
        secCount.hidden = !warn;
        secCount.title = d.pf.pending ? 'Güvenlik duvarı onay bekliyor' : 'Güvenlik duvarı kapalı';
      }
      const h = location.hash.slice(1);
      if (h.startsWith('sec-t-') && VIEWS[h] && current !== h) setView(h);
    },
    renderTabs() {
      const cur = this.tab;
      $('#sec-tabs').innerHTML = this.TABS.filter(([k, , t]) => this.visibleTab(k, t))
        .map(([k, label]) => `<button class="${k === cur ? 'is-active' : ''}" data-sec-tab="${k}">${esc(label)}</button>`).join('');
      $('#h-sec').textContent = cur === 'overview' ? 'Güvenlik Merkezi' : cur.startsWith('tool:') ? (this.tool(cur.slice(5))?.name || 'Araç') : (VIEWS['sec-' + cur]?.title || 'Güvenlik Merkezi');
    },

    /* ---- dead-man switch banner ---- */
    renderPending() {
      const box = $('#sec-pending');
      clearInterval(this.timer);
      const p = this.data?.pf.pending;
      if (!p) { box.hidden = true; return; }
      const deadline = p + 120;
      const tick = () => {
        const left = Math.max(0, Math.round(deadline - Date.now() / 1000));
        if (!left) { clearInterval(this.timer); box.innerHTML = `<span class="result__icon">${icon('alert')}</span><div><strong>Onay süresi doldu.</strong> Güvenlik duvarı eski durumuna döndü. Kuralları kontrol edip yeniden uygulayabilirsiniz.</div>`; setTimeout(() => this.load(), 3000); return; }
        box.innerHTML = `<span class="result__icon">${icon('clock')}</span><div><strong>Yeni güvenlik duvarı kuralları deneme modunda — ${left} sn</strong><br>Panel sunucuya hâlâ ulaşabiliyorsa kuralları kalıcı yapın. Onaylamazsanız süre sonunda eski duruma otomatik dönülür (kilitlenme olmaz).<div class="b-actions" style="margin:8px 0 0"><button class="btn btn--primary btn--sm" data-pf-confirm>${icon('check')}Bağlantı çalışıyor — kalıcı yap</button></div></div>`;
      };
      box.hidden = false;
      tick();
      this.timer = setInterval(tick, 1000);
    },

    render() {
      if (!this.data) return;
      this.renderTabs();
      if (this.tab.startsWith('tool:')) { this.renderTool(this.tab.slice(5)); return; }
      const fn = { overview: 'renderOverview', pf: 'renderPf', fail2ban: 'renderF2b', sshguard: 'renderSshguard', blacklistd: 'renderBl', logcheck: 'renderLogcheck', scan: 'renderScan' }[this.tab] || 'renderOverview';
      this[fn]();
      hydrateIcons($('#sec-body'));
    },

    statusPill(t) {
      if (!t.installed) return jobInstalling(t.name, t.origin) ? '<span class="badge badge--warning">kuruluyor…</span>' : '<span class="badge">kurulu değil</span>';
      if (jobRemoving(t.package)) return '<span class="badge badge--warning">kaldırılıyor…</span>';
      if (t.running === true) return '<span class="badge badge--success">çalışıyor</span>';
      if (t.running === false) return '<span class="badge badge--warning">kapalı</span>';
      return '<span class="badge badge--success">kurulu</span>';
    },
    ipTable(rows, cols, blockable) {
      if (!rows.length) return '<p class="muted sm">Kayıt yok.</p>';
      const pfOn = this.data.pf.enabled;
      return `<div class="table-wrap"><table class="table sec-table"><thead><tr>${cols.map(c => `<th>${esc(c[0])}</th>`).join('')}${blockable ? '<th></th>' : ''}</tr></thead><tbody>`
        + rows.map(r => `<tr>${cols.map(c => `<td class="${c[2] || ''}">${c[1](r)}</td>`).join('')}${blockable ? `<td class="ta-r"><button class="btn btn--danger-soft btn--sm" data-sec-block="${esc(r.ip)}"${pfOn ? '' : ' disabled title="Önce güvenlik duvarını açın"'}>${icon('shield')}Engelle</button></td>` : ''}</tr>`).join('')
        + '</tbody></table></div>';
    },

    renderOverview() {
      const d = this.data;
      const active = d.tools.filter(t => ['pf', 'fail2ban', 'sshguard', 'blacklistd'].includes(t.key) && t.running).length;
      const stat = (ic, label, val, tone = '') => `<div class="stat-card ${tone}"><span class="stat-card__icon">${icon(ic)}</span><div><small>${esc(label)}</small><strong>${val}</strong></div></div>`;
      const cat = this.catalogHTML();
      $('#sec-body').innerHTML = `
        <div class="sec-stats">
          ${stat('alert', 'Başarısız SSH girişi (auth.log)', d.auth.failed, d.auth.failed > 50 ? 'is-danger' : '')}
          ${stat('users', 'Deneme yapan IP', d.auth.attackers.length)}
          ${stat('shield', 'Engellenen IP', d.blocked_total)}
          ${stat('server', 'Güvenlik duvarı', d.pf.enabled ? 'Açık' : 'Kapalı', d.pf.enabled ? 'is-ok' : 'is-danger')}
          ${stat('check-circle', 'Çalışan koruma', active)}
        </div>
        ${d.pf.enabled ? '' : `<div class="result result--error sec-callout"><span class="result__icon">${icon('alert')}</span><div><strong>Güvenlik duvarı kapalı — sunucudaki her port internete açık.</strong><br>Veritabanı (3306), oyun içi P2P portları ve diğer servisler dışarıdan erişilebilir; flood saldırısına karşı sınır yok. PF penceresinden Metin2 kurallarını tek tıkla uygulayabilirsiniz (kilitlenmeye karşı 2 dakikalık geri alma korumasıyla).<div class="b-actions" style="margin:8px 0 0"><a class="btn btn--primary btn--sm" href="#sec-pf">${icon('shield')}Güvenlik duvarını kur</a></div></div></div>`}
        <div class="sec-grid">
          <div class="card"><div class="card__head"><div><h2>SSH’ye şifre deneyen IP’ler</h2><p class="muted sm">/var/log/auth.log · panelin kendi adresi: <code>${esc(d.panel_ip || '—')}</code></p></div></div>
            ${this.ipTable(d.auth.attackers, [['IP', r => `<code>${esc(r.ip)}</code>`], ['Deneme', r => r.count, 'mono'], ['Son', r => esc(trSyslogDate(r.last)), 'muted']], true)}</div>
          <div class="card"><div class="card__head"><div><h2>Oyun portlarına en çok bağlanan IP’ler</h2><p class="muted sm">Şu anki bağlantılar (sockstat). Tek IP’den çok sayıda bağlantı flood işareti olabilir.</p></div></div>
            ${this.ipTable(d.connections, [['IP', r => `<code>${esc(r.ip)}</code>`], ['Port', r => r.port, 'mono'], ['Bağlantı', r => r.count, 'mono']], true)}</div>
        </div>
        <div class="card"><div class="card__head"><div><h2>Koruma araçları kütüphanesi</h2><p class="muted sm">${d.tools.length} araç, ${Object.keys(d.categories).length} kategori · kurulanların penceresi sol menüde açılır.</p></div><button class="btn btn--secondary btn--sm" data-own-add-tool>${icon('plus')}Kendi aracımı ekle</button></div>
          <p class="cat-line">${CatalogUI.line(d.catalog)}</p>
          <div class="pk-toolbar"><label class="input-wrap pk-search"><i data-i="search"></i><input class="input" id="sec-q" placeholder="Araç ara (ör. ddos, ssh, vpn, tarama)" autocomplete="off" value="${esc(this.extra.q || '')}"></label>
            <label class="checkbox"><input type="checkbox" class="check" id="sec-f-m2"${this.extra.m2 ? ' checked' : ''}>Önerilenler</label>
            <label class="checkbox"><input type="checkbox" class="check" id="sec-f-inst"${this.extra.inst ? ' checked' : ''}>Kurulu olanlar</label></div>
          <div id="sec-catalog">${cat}</div></div>`;
    },
    catalogHTML() {
      const d = this.data;
      const q = (this.extra.q || '').toLocaleLowerCase('tr');
      const keep = t => (!this.extra.m2 || t.m2) && (!this.extra.inst || t.installed)
        && (!q || (t.name + ' ' + t.desc + ' ' + t.category + ' ' + (t.origin || '')).toLocaleLowerCase('tr').includes(q));
      const card = t => `<div class="sec-tool${t.installed ? ' is-installed' : ''}">
          <div class="sec-tool__top"><strong>${esc(t.name)}</strong>${t.m2 ? '<span class="badge badge--primary">Önerilen</span>' : ''}${t.custom ? '<span class="badge badge--own">Özel</span>' : ''}${this.statusPill(t)}${t.heavy ? '<span class="badge badge--outline" title="Çok bellek / işlemci kullanır">ağır</span>' : ''}${t.custom ? `<span class="own-acts"><button type="button" class="icon-btn icon-btn--sm" data-own-edit="tool|${esc(t.key)}" title="Düzenle">${icon('edit')}</button><button type="button" class="icon-btn icon-btn--sm" data-own-del="tool|${esc(t.key)}" title="Sil">${icon('trash')}</button></span>` : ''}</div>
          <span class="sec-tool__cat">${t.kind === 'base' ? 'FreeBSD ile gelir' : esc(t.origin)}${t.version ? ' · ' + esc(t.version) : ''}</span>
          <p>${esc(t.desc)}</p>
          ${t.note ? `<p class="sec-tool__note">${icon('alert')}${esc(t.note)}</p>` : ''}
          <div class="sec-tool__acts">
            ${this.windowLink(t)}
            ${t.scan && t.installed ? `<button class="btn btn--secondary btn--sm" data-sec-scan="${esc(t.key)}">${icon('search')}Tara</button>` : ''}
            ${!t.installed && t.origin ? (jobInstalling(t.name, t.origin) ? `<a class="btn btn--secondary btn--sm" href="#build">${icon('refresh')}Kurulumu izle</a>` : `<button class="btn btn--primary btn--sm" data-sec-install="${esc(t.key)}">${icon('download')}Kur</button>`) : ''}
            ${this.removeBtn(t)}
            <a class="link sm" href="${esc(t.link)}" target="_blank" rel="noopener">${t.origin ? 'FreshPorts' : 'Belgeler'}</a>
          </div></div>`;
      const html = Object.entries(d.categories).map(([k, label]) => {
        const list = d.tools.filter(t => t.cat === k && keep(t));
        if (!list.length) return '';
        const inst = d.tools.filter(t => t.cat === k && t.installed).length;
        return `<div class="sec-cat"><h3 class="sec-cat__title">${esc(label)} <span class="muted sm">${inst}/${d.tools.filter(t => t.cat === k).length} kurulu</span></h3><div class="sec-tools">${list.map(card).join('')}</div></div>`;
      }).join('');
      return html || '<p class="muted">Eşleşen araç yok.</p>';
    },
    removeBtn(t, big = false) {
      if (!t?.installed || !t.package || t.kind !== 'pkg' || jobRemoving(t.package)) return '';
      return `<button type="button" class="btn btn--danger-soft btn--sm" data-sec-remove="${esc(t.key)}">${icon('trash')}Kaldır</button>`;
    },
    async remove(key) {
      const t = this.tool(key);
      if (!t?.package) return;
      const g = await backupGate({
        title: `${t.name} kaldırılsın mı?`, tone: 'danger', iconName: 'trash', confirmText: 'Kaldır', autoremove: true,
        message: `<code class="code-block">pkg delete ${esc(t.package)}</code>${t.service ? `Önce <code>${esc(t.service)}</code> servisi durdurulur ve açılışta başlatma ayarı silinir. ` : ''}Ayar dosyaları yerinde kalır; yeniden kurarsanız aynı ayarlarla çalışır.`,
      });
      if (!g) return;
      await startJob('security/remove', { key, backup: g.backup, autoremove: g.autoremove }, (g.backup ? 'Önce yedek alınıyor, ardından ' : '') + `${t.name} kaldırılıyor.`);
    },
    windowLink(t) {
      if (t.key === 'pf' || (t.special && t.installed)) return `<a class="btn btn--secondary btn--sm" href="#sec-${t.key}">${icon('arrow-right')}Pencereyi aç</a>`;
      if (t.installed && (t.service || t.has_cmds)) return `<a class="btn btn--secondary btn--sm" href="#sec-t-${t.key}">${icon('arrow-right')}Pencereyi aç</a>`;
      return '';
    },

    /** Window for any installed tool without a dedicated one: service, config files, commands. */
    async renderTool(key) {
      const t = this.tool(key);
      if (!t) { $('#sec-body').innerHTML = '<div class="card"><p class="muted">Araç bulunamadı.</p></div>'; return; }
      if (!t.installed) { $('#sec-body').innerHTML = this.notInstalled(t); hydrateIcons($('#sec-body')); return; }
      $('#sec-body').innerHTML = `<div class="card"><p class="muted">${esc(t.name)} durumu okunuyor…</p></div>`;
      let d;
      try { d = await Api.get('security/tool', { key }); } catch (e) { $('#sec-body').innerHTML = `<div class="card"><p class="muted">${esc(e.message)}</p></div>`; return; }
      if (this.tab !== 'tool:' + key) return; // user moved on
      const svc = d.service ? `<div class="b-actions">
          ${d.running ? `<button class="btn btn--secondary btn--sm" data-svc="restart">${icon('refresh')}Yeniden başlat</button><button class="btn btn--ghost btn--sm" data-svc="stop">${icon('square')}Durdur</button>`
                      : `<button class="btn btn--primary btn--sm" data-svc="start">${icon('play')}Başlat</button>`}
          ${d.boot ? `<button class="btn btn--ghost btn--sm" data-svc="disable">Açılışta başlatma</button>` : `<button class="btn btn--secondary btn--sm" data-svc="enable">${icon('check')}Açılışta başlat</button>`}
        </div>${d.status_text ? `<pre class="sec-status">${esc(d.status_text)}</pre>` : ''}` : '<p class="muted sm">Bu araç servis olarak çalışmaz; aşağıdaki komutlarla kullanılır.</p>';
      $('#sec-body').innerHTML = `${d.note ? `<div class="result result--warn"><span class="result__icon">${icon('alert')}</span><div>${esc(d.note)}</div></div>` : ''}
        <div class="sec-grid">
          <div class="card"><div class="card__head"><div><h2>${esc(d.name)}</h2><p class="muted sm">${esc(d.category)} · ${d.origin ? esc(d.origin) + (d.version ? ' · ' + esc(d.version) : '') : 'FreeBSD ile gelir'}</p></div>${this.statusPill(d)}</div>
            <p class="sec-tool__desc">${esc(d.desc)}</p>
            ${svc}
            ${d.files.length ? `<h3 class="sec-h3">Ayar dosyaları</h3><ul class="sec-files">${d.files.map(f => `<li><code>${esc(f.path)}</code>${f.exists ? ` <span class="muted sm">${fmtBytes(f.size)} · ${timeAgo(f.mtime)}</span> <button class="link sm" data-open-file="${esc(f.path)}">Düzenle</button>` : ' <span class="muted sm">yok</span>'}</li>`).join('')}</ul>` : ''}
            <div class="card__foot">${this.removeBtn(t)}<a class="link sm" href="${esc(d.docs)}" target="_blank" rel="noopener">Belgeler</a>${d.origin ? `<a class="link sm" href="https://www.freshports.org/${esc(d.origin)}/" target="_blank" rel="noopener">FreshPorts</a>` : ''}</div>
          </div>
          <div class="card"><div class="card__head"><div><h2>Hazır komutlar</h2><p class="muted sm">Terminale yazılır; Enter’a siz basarsınız. Canlı izleme komutlarından q veya Ctrl+C ile çıkılır.</p></div></div>
            ${d.cmds.length ? `<ol class="sys-plan">${d.cmds.map(c => `<li><div class="sys-plan__head"><strong>${esc(c.label)}</strong></div><div class="sys-plan__cmd"><code>${esc(c.cmd)}</code>${can('terminal') ? `<button class="btn btn--secondary btn--sm" data-term-type="${esc(c.cmd)}">${icon('type-in')}Terminale yaz</button>` : ''}</div></li>`).join('')}</ol>` : '<p class="muted sm">Bu araç için hazır komut yok.</p>'}
          </div>
        </div>`;
      hydrateIcons($('#sec-body'));
    },

    renderPf() {
      const d = this.data, pf = d.pf;
      const st = !pf.loaded ? ['badge', 'Yüklü değil'] : pf.enabled ? ['badge badge--success', 'Açık'] : ['badge badge--warning', 'Kapalı'];
      const opt = this.extra.pfOpt || {};
      $('#sec-body').innerHTML = `
        <div class="sec-grid">
          <div class="card"><div class="card__head"><div><h2>Durum</h2><p class="muted sm">PF · arayüz <code>${esc(d.interface)}</code></p></div><span class="${st[0]}">${st[1]}</span></div>
            <div class="sys-facts"><span>${icon('list')}Kural: ${pf.rules}</span><span>${icon('activity')}Bağlantı durumu: ${pf.states}</span><span>${icon('refresh')}Açılışta: ${pf.boot ? 'açık' : 'kapalı'}</span><span>${icon('settings')}${pf.managed ? 'Panel kuralları' : 'Panel kuralı yok'}</span></div>
            ${pf.tables.length ? `<div class="sec-chips">${pf.tables.map(t => `<button class="pk-chip" data-pf-table="${esc(t.name)}">${esc(t.name)} <strong>${t.count}</strong></button>`).join('')}</div>` : ''}
            <div id="pf-table-out"></div>
            ${pf.enabled ? `<div class="sec-row"><input class="input mono" id="pf-block-ip" placeholder="IP adresi (ör. 203.0.113.7)"><button class="btn btn--danger-soft" id="pf-block-btn">${icon('shield')}Engelle</button></div>` : ''}
            ${pf.enabled ? `<div class="card__foot"><button class="btn btn--ghost" id="pf-disable">Güvenlik duvarını kapat</button></div>` : ''}
          </div>
          <form class="card" id="pf-form" novalidate><div class="card__head"><div><h2>Metin2 kural seti</h2><p class="muted sm">Dizin yapısındaki servislerden hazırlandı. Uygulamadan önce önizleyin.</p></div></div>
            <div class="form-grid">
              <div class="field col-12"><label class="label">Oyun portları (auth + kanallar)</label><input class="input mono" name="game_ports" value="${esc(opt.game_ports ?? d.game_ports.join(' '))}"><span class="hint">db portu bilerek yok: veritabanı dışarıya kapalı kalır.</span></div>
              <div class="field col-6"><label class="label">IP başına en çok bağlantı</label><input class="input" type="number" name="game_conn_max" min="10" max="1000" value="${esc(opt.game_conn_max ?? 60)}"></div>
              <div class="field col-6"><label class="label">5 sn’de en çok yeni bağlantı</label><input class="input" type="number" name="game_conn_rate" min="5" max="500" value="${esc(opt.game_conn_rate ?? 30)}"><span class="hint">Aşan IP otomatik engellenir.</span></div>
              <div class="field col-12"><label class="label">Her zaman serbest IP’ler (yönetici)</label><input class="input mono" name="allow" value="${esc(opt.allow ?? '')}" placeholder="ör. evinizin IP’si"><span class="hint">Panelin bağlandığı <code>${esc(d.panel_ip)}</code> otomatik eklenir; panel asla kilitlenmez.</span></div>
              <div class="field col-6"><label class="label">Ek açık portlar</label><input class="input mono" name="extra_ports" value="${esc(opt.extra_ports ?? '')}" placeholder="ör. 8080 21"></div>
              <div class="col-6 sec-checks2"><label class="checkbox"><input type="checkbox" class="check" name="web"${opt.web ? ' checked' : ''}>Web (80, 443) açık</label><label class="checkbox"><input type="checkbox" class="check" name="icmp"${opt.icmp === false ? '' : ' checked'}>Ping’e cevap ver</label></div>
            </div>
            <pre class="sec-rules" id="pf-rules" hidden></pre>
            <div class="card__foot"><button type="button" class="btn btn--secondary" id="pf-preview">${icon('eye')}Önizle</button><button type="submit" class="btn btn--primary">${icon('shield')}Uygula (2 dk deneme)</button></div>
          </form>
        </div>`;
    },
    pfOptions() {
      const f = $('#pf-form').elements;
      const o = { game_ports: f.game_ports.value, game_conn_max: f.game_conn_max.value, game_conn_rate: f.game_conn_rate.value, allow: f.allow.value, extra_ports: f.extra_ports.value, web: f.web.checked, icmp: f.icmp.checked };
      this.extra.pfOpt = o;
      return o;
    },

    async renderF2b() {
      const t = this.tool('fail2ban');
      if (!t?.installed) { $('#sec-body').innerHTML = this.notInstalled(t); return; }
      $('#sec-body').innerHTML = '<div class="card"><p class="muted">Fail2ban durumu okunuyor…</p></div>';
      let f;
      try { f = await Api.get('security/fail2ban'); } catch (e) { $('#sec-body').innerHTML = `<div class="card"><p class="muted">${esc(e.message)}</p></div>`; return; }
      const pfWarn = this.data.pf.enabled ? '' : `<div class="result result--warn"><span class="result__icon">${icon('alert')}</span><div>Fail2ban yasakları PF güvenlik duvarıyla uygulanır. <a class="link" href="#sec-pf">Önce güvenlik duvarını açın</a>.</div></div>`;
      const setup = `<form class="card" id="f2b-setup"><div class="card__head"><div><h2>${f.configured ? 'Yeniden yapılandır' : 'SSH korumasını kur'}</h2><p class="muted sm">sshd jail’i, PF yasaklama, panelin adresi muaf. Mevcut jail.local yedeklenir.</p></div></div>
          <div class="form-grid"><div class="field col-4"><label class="label">Deneme sınırı</label><input class="input" type="number" name="maxretry" value="5" min="2" max="50"></div>
          <div class="field col-4"><label class="label">Süre penceresi (sn)</label><input class="input" type="number" name="findtime" value="600" min="60"></div>
          <div class="field col-4"><label class="label">Yasak süresi (sn)</label><input class="input" type="number" name="bantime" value="3600" min="60"></div></div>
          <div class="card__foot"><button class="btn btn--primary" type="submit">${icon('shield')}Kur ve başlat</button></div></form>`;
      if (!f.running) {
        $('#sec-body').innerHTML = pfWarn + `<div class="card"><div class="card__head"><div><h2>Fail2ban</h2><p class="muted sm">Kurulu ama çalışmıyor.</p></div><span class="badge badge--warning">kapalı</span></div>${f.configured ? `<button class="btn btn--secondary btn--sm" data-f2b="start">${icon('play')}Başlat</button>` : ''}</div>` + setup;
        hydrateIcons($('#sec-body'));
        return;
      }
      const jails = f.jails.map(j => `<div class="card"><div class="card__head"><div><h2>Jail: ${esc(j.name)}</h2><p class="muted sm">Şu an başarısız: ${j.failed} · toplam: ${j.failed_total} · yasaklı: <strong>${j.banned}</strong> · toplam yasak: ${j.banned_total}</p></div></div>
          ${j.ips.length ? `<div class="sec-chips">${j.ips.map(ip => `<span class="pk-chip is-installed"><code>${esc(ip)}</code><button class="icon-btn icon-btn--sm" data-f2b-unban="${esc(j.name)}|${esc(ip)}" title="Yasağı kaldır">${icon('x')}</button></span>`).join('')}</div>` : '<p class="muted sm">Yasaklı IP yok.</p>'}
          <div class="sec-row"><input class="input mono" data-f2b-ip="${esc(j.name)}" placeholder="IP yasakla"><button class="btn btn--danger-soft btn--sm" data-f2b-ban="${esc(j.name)}">${icon('shield')}Yasakla</button></div></div>`).join('');
      $('#sec-body').innerHTML = pfWarn + `<div class="card"><div class="card__head"><div><h2>Fail2ban</h2><p class="muted sm">${esc(f.version || '')} · ${f.jails.length} jail</p></div><span class="badge badge--success">çalışıyor</span></div>
          <div class="b-actions"><button class="btn btn--secondary btn--sm" data-f2b="restart">${icon('refresh')}Yeniden başlat</button><button class="btn btn--ghost btn--sm" data-f2b="stop">${icon('square')}Durdur</button></div></div>`
        + jails + setup;
      hydrateIcons($('#sec-body'));
    },

    async renderSshguard() {
      const t = this.tool('sshguard');
      if (!t?.installed) { $('#sec-body').innerHTML = this.notInstalled(t); return; }
      $('#sec-body').innerHTML = '<div class="card"><p class="muted">SSHGuard durumu okunuyor…</p></div>';
      let g;
      try { g = await Api.get('security/sshguard'); } catch (e) { $('#sec-body').innerHTML = `<div class="card"><p class="muted">${esc(e.message)}</p></div>`; return; }
      const pfWarn = this.data.pf.enabled ? '' : `<div class="result result--warn"><span class="result__icon">${icon('alert')}</span><div>SSHGuard engellemeleri PF’in <code>&lt;sshguard&gt;</code> tablosuyla uygulanır. <a class="link" href="#sec-pf">Önce güvenlik duvarını açın</a> (panel kuralları bu tabloyu içerir).</div></div>`;
      $('#sec-body').innerHTML = pfWarn + `<div class="sec-grid">
        <div class="card"><div class="card__head"><div><h2>SSHGuard</h2><p class="muted sm">${g.config.BACKEND ? 'Arka uç: <code>' + esc(g.config.BACKEND.split('/').pop()) + '</code> · eşik ' + esc(g.config.THRESHOLD || '30') + ' · engel ' + esc(g.config.BLOCK_TIME || '120') + ' sn' : 'Yapılandırılmamış'}</p></div>${g.running ? '<span class="badge badge--success">çalışıyor</span>' : '<span class="badge badge--warning">kapalı</span>'}</div>
          <h3 class="sec-h3">Engellenen IP’ler (${g.blocked.length})</h3>
          ${g.blocked.length ? `<div class="sec-chips">${g.blocked.map(x => `<span class="pk-chip is-installed"><code>${esc(x.ip)}</code><button class="icon-btn icon-btn--sm" data-sec-unblock="${esc(x.ip)}" title="Engeli kaldır">${icon('x')}</button></span>`).join('')}</div>` : '<p class="muted sm">Engellenen IP yok.</p>'}</div>
        <form class="card" id="sg-setup"><div class="card__head"><div><h2>${g.config.BACKEND ? 'Yeniden yapılandır' : 'Kur ve başlat'}</h2><p class="muted sm">PF arka ucu, /var/log/auth.log, panelin adresi beyaz listede. Mevcut ayar dosyası yedeklenir.</p></div></div>
          <div class="form-grid"><div class="field col-6"><label class="label">Eşik (saldırı puanı)</label><input class="input" type="number" name="threshold" value="${esc(g.config.THRESHOLD || 30)}" min="10" max="200"><span class="hint">Her başarısız deneme ≈10 puan.</span></div>
          <div class="field col-6"><label class="label">Engel süresi (sn)</label><input class="input" type="number" name="block_time" value="${esc(g.config.BLOCK_TIME || 1800)}" min="60"></div></div>
          <div class="card__foot"><button class="btn btn--primary" type="submit">${icon('shield')}Uygula ve başlat</button></div></form></div>`;
      hydrateIcons($('#sec-body'));
    },

    /** logcheck: is it able to read its logs, when it runs, and the reports it mailed. */
    async renderLogcheck(fresh = null) {
      const t = this.tool('logcheck');
      if (!t?.installed) { $('#sec-body').innerHTML = this.notInstalled(t); hydrateIcons($('#sec-body')); return; }
      let d = fresh;
      if (!d) {
        if (!this.lc) $('#sec-body').innerHTML = '<div class="card"><p class="muted">logcheck durumu okunuyor…</p></div>';
        try { d = await Api.get('security/logcheck'); } catch (e) { $('#sec-body').innerHTML = `<div class="card"><p class="muted">${esc(e.message)}</p></div>`; return; }
      }
      if (this.tab !== 'logcheck') return;
      this.lc = d;
      const hourly = d.cron.some(l => /^2 \* \* \* \*/.test(l));
      const next = new Date(); next.setMinutes(2, 0, 0); if (next <= new Date()) next.setHours(next.getHours() + 1);
      const hhmm = x => x.toLocaleTimeString('tr', { hour: '2-digit', minute: '2-digit' });
      const kinds = { alert: ['badge badge--danger', 'Güvenlik uyarısı'], report: ['badge badge--primary', 'Rapor'], cron: ['badge badge--warning', 'Çalışma hatası'] };
      const blocked = d.blocked.length
        ? `<div class="result result--error sec-callout"><span class="result__icon">${icon('alert')}</span><div><strong>logcheck şu an çalışamıyor.</strong> ${d.blocked.map(f => `<code>${esc(f.path)}</code>`).join(', ')} yalnızca root tarafından okunabiliyor (${esc(d.blocked[0].mode)} ${esc(d.blocked[0].owner)}); saatlik kontrol her seferinde “Could not run logtail” hatası verir ve hiç rapor gelmez.
            <br>Düzeltme: dosyanın grubu <code>logcheck</code> yapılır ve gruba yalnızca okuma izni verilir; aynı ayar <code>/etc/newsyslog.conf</code> satırına da yazılır ki log döndürüldüğünde kaybolmasın (önce yedeklenir). Başka hiçbir kullanıcının izni değişmez.
            <div class="b-actions" style="margin:8px 0 0"><button class="btn btn--primary btn--sm" data-lc="setup">${icon('check')}İzinleri düzelt</button></div></div></div>`
        : '';
      const mails = d.mails.length
        ? d.mails.map((m, i) => {
            const k = kinds[m.kind] || ['badge badge--muted', esc(m.kind || 'Rapor')];
            return `<details class="lc-mail"${i === 0 ? ' open' : ''}><summary><span class="${k[0]}">${k[1]}</span><strong>${esc(m.subject)}</strong><span class="muted sm">${m.time ? esc(new Date(m.time * 1000).toLocaleString('tr')) + ' · ' + esc(timeAgo(m.time)) : ''} · ${m.lines} satır</span></summary><pre class="lc-pre">${esc(m.body)}</pre></details>`;
          }).join('')
        : `<p class="muted sm">Henüz rapor yok. logcheck yalnızca loglarda olağan dışı bir satır bulduğunda rapor gönderir${hourly && !d.blocked.length ? `; sıradaki kontrol <strong>${hhmm(next)}</strong>` : ''}. Beklemeden görmek için “Şimdi kontrol et”.</p>`;
      $('#sec-body').innerHTML = `${blocked}
        <div class="sec-grid">
          <div class="card"><div class="card__head"><div><h2>logcheck</h2><p class="muted sm">${esc(t.origin)}${t.version ? ' · ' + esc(t.version) : ''} · seviye <code>${esc(d.level)}</code></p></div>${d.blocked.length ? '<span class="badge badge--danger">çalışamıyor</span>' : '<span class="badge badge--success">hazır</span>'}</div>
            <div class="sys-facts">
              <span>${icon('clock')}${hourly ? `Her saat başı xx:02 (sıradaki ${hhmm(next)})` : d.cron.length ? 'Zamanlama: özel' : 'Zamanlanmamış'}</span>
              <span>${icon('activity')}cron ${d.cron_running ? 'çalışıyor' : '<strong>çalışmıyor</strong>'}</span>
              <span>${icon('check')}Son başarılı kontrol: ${d.last_ok ? esc(timeAgo(d.last_ok)) : 'henüz yok'}</span>
            </div>
            <h3 class="sec-h3">İzlenen loglar</h3>
            <ul class="sec-files">${d.files.map(f => `<li><code>${esc(f.path)}</code> ${!f.exists ? '<span class="badge">yok</span>' : f.readable ? '<span class="badge badge--success">okunabiliyor</span>' : '<span class="badge badge--danger">okunamıyor</span>'} <span class="muted sm">${esc(f.mode)} ${esc(f.owner)}</span></li>`).join('')}</ul>
            <h3 class="sec-h3">Ayar dosyaları</h3>
            <ul class="sec-files"><li><code>/usr/local/etc/logcheck/logcheck.conf</code> <button class="link sm" data-open-file="/usr/local/etc/logcheck/logcheck.conf">Düzenle</button></li>
              <li><code>/usr/local/etc/logcheck/logcheck.logfiles</code> <span class="muted sm">(izlenecek log listesi)</span> <button class="link sm" data-open-file="/usr/local/etc/logcheck/logcheck.logfiles">Düzenle</button></li></ul>
            <div class="card__foot"><button class="btn btn--primary btn--sm" data-lc="run">${icon('search')}Şimdi kontrol et</button><button class="btn btn--secondary btn--sm" data-lc="refresh">${icon('refresh')}Yenile</button>${this.removeBtn(t)}<a class="link sm" href="https://logcheck.org/" target="_blank" rel="noopener">Belgeler</a></div>
          </div>
          <div class="card"><div class="card__head"><div><h2>Raporlar (${d.mails.length})</h2><p class="muted sm">logcheck’in gönderdiği raporlar (<code>/var/mail/${esc(d.mailto)}</code>) ve saatlik çalışmanın hataları.</p></div>${d.mails.length ? `<button class="btn btn--ghost btn--sm" data-lc="clear">${icon('trash')}Temizle</button>` : ''}</div>
            ${mails}
          </div>
        </div>
        <div class="card" id="lc-run-card" hidden><div class="card__head"><div><h2>Anlık kontrol sonucu</h2><p class="muted sm">Deneme kipinde çalıştı (<code>logcheck -o -t</code>): bu satırlar saatlik raporda da yer almaya devam eder.</p></div></div><pre class="lc-pre" id="lc-run-out"></pre></div>`;
      hydrateIcons($('#sec-body'));
    },

    async renderBl() {
      $('#sec-body').innerHTML = '<div class="card"><p class="muted">blacklistd durumu okunuyor…</p></div>';
      let b;
      try { b = await Api.get('security/blacklistd'); } catch (e) { $('#sec-body').innerHTML = `<div class="card"><p class="muted">${esc(e.message)}</p></div>`; return; }
      const name = b.binary || 'blacklistd';
      const steps = [
        [`sysrc ${name}_enable=YES && service ${name} start`, `${name} servisini açar.`],
        [`grep -q '^UseBlacklist' /etc/ssh/sshd_config || echo 'UseBlacklist yes' >> /etc/ssh/sshd_config`, 'sshd’nin başarısız girişleri bildirmesini sağlar.'],
        ['sshd -t && service sshd reload', 'Ayarı kontrol edip sshd’yi yeniler (açık oturumlar kopmaz). sshd -t hata verirse reload yapılmaz.'],
      ];
      $('#sec-body').innerHTML = `<div class="sec-grid"><div class="card"><div class="card__head"><div><h2>${esc(name)}</h2><p class="muted sm">FreeBSD ile gelir · sshd ${b.sshd ? 'bildiriyor' : 'bildirmiyor (UseBlacklist kapalı)'}</p></div>${b.running ? '<span class="badge badge--success">çalışıyor</span>' : '<span class="badge badge--warning">kapalı</span>'}</div>
          <h3 class="sec-h3">Engellenenler (${b.blocked.length})</h3>
          ${b.blocked.length ? this.ipTable(b.blocked, [['IP', r => `<code>${esc(r.ip)}</code>`], ['Port', r => r.port, 'mono'], ['Deneme', r => r.fails, 'mono'], ['Zaman', r => esc(r.since), 'muted']], false) : '<p class="muted sm">Kayıt yok.</p>'}</div>
        <div class="card"><div class="card__head"><div><h2>Etkinleştirme</h2><p class="muted sm">sshd ayarına dokunduğu için adımlar terminalde sizin onayınızla çalışır. PF açık olmalı (panel kuralları blacklistd tablosunu içerir).</p></div></div>
          <ol class="sys-plan">${steps.map(([c, n], i) => `<li><div class="sys-plan__head"><strong>${esc(n)}</strong></div><div class="sys-plan__cmd"><code>${esc(c)}</code>${can('terminal') ? `<button class="btn btn--secondary btn--sm" data-term-type="${esc(c)}">${icon('type-in')}Terminale yaz</button>` : ''}</div></li>`).join('')}</ol>
          <a class="link sm" href="${esc(this.tool('blacklistd')?.docs || '#')}" target="_blank" rel="noopener">FreeBSD el kitabı: blacklistd</a></div></div>`;
      hydrateIcons($('#sec-body'));
    },

    renderScan() {
      const keys = this.data.tools.filter(t => t.scan).map(t => t.key);
      $('#sec-body').innerHTML = `<div class="card"><div class="card__head"><div><h2>Güvenlik taramaları</h2><p class="muted sm">Taramalar sunucuda arka planda çalışır; sonuç yukarıdaki iş kartında ve Derleme sayfasındaki tam çıktıda görünür.</p></div></div>
        <div class="sec-tools">${keys.map(k => this.tool(k)).filter(Boolean).map(t => `<div class="sec-tool${t.installed ? ' is-installed' : ''}">
          <div class="sec-tool__top"><strong>${esc(t.name)}</strong>${this.statusPill(t)}</div><span class="sec-tool__cat">${esc(t.category)}</span><p>${esc(t.desc)}</p>
          <div class="sec-tool__acts">${t.installed ? `<button class="btn btn--primary btn--sm" data-sec-scan="${t.key}">${icon('search')}Tara</button>` : `<button class="btn btn--secondary btn--sm" data-sec-install="${t.key}">${icon('download')}Kur</button>`}<a class="link sm" href="${esc(t.link)}" target="_blank" rel="noopener">Belgeler</a></div></div>`).join('')}</div></div>`;
    },
    notInstalled(t) {
      if (!t) return '';
      return `<div class="card"><div class="card__head"><div><h2>${esc(t.name)}</h2><p class="muted sm">${esc(t.desc)}</p></div><span class="badge">kurulu değil</span></div>
        <div class="b-actions"><button class="btn btn--primary" data-sec-install="${esc(t.key)}">${icon('download')}Kur</button><a class="link sm" href="${esc(t.link)}" target="_blank" rel="noopener">Belgeler</a></div></div>`;
    },

    async install(key) {
      const t = this.tool(key);
      if (!t?.origin) return;
      const name = { fail2ban: 'py311-fail2ban', 'ssh-audit': 'py311-ssh-audit', ossec: 'ossec-hids-local', 'google-auth': 'pam_google_authenticator' }[key] || t.origin.split('/')[1];
      const g = await backupGate({ title: `${t.name} kurulsun mu?`, confirmText: 'Kur', message: `<code class="code-block">${esc(t.origin)}</code>${esc(t.desc)}` });
      if (!g) return;
      await startJob('packages/install', { packages: [{ name, origin: t.origin }], backup: g.backup }, (g.backup ? 'Önce yedek alınıyor, ardından ' : '') + `${t.name} kuruluyor. Bitince penceresi sol menüde açılır.`);
    },
    async pfApply(btn) {
      const o = this.pfOptions();
      const ok = await dialog({
        title: 'Güvenlik duvarı uygulansın mı?', tone: 'warning', iconName: 'shield', confirmText: 'Uygula',
        message: `Kurallar <strong>2 dakikalık deneme</strong> olarak yüklenir. Panel sunucuya ulaşmaya devam ederse “kalıcı yap” ile onaylarsınız; ulaşamazsa (ör. yanlış port) sunucu 2 dakika sonra <strong>kendiliğinden eski haline döner</strong>.<br>Panelin adresi (<code>${esc(this.data.panel_ip)}</code>) her zaman serbesttir. Oyuncuların açık bağlantıları kopmaz.`,
      });
      if (!ok) return;
      await withLoading(btn, async () => {
        try {
          await Api.post('security/pf/apply', o);
          toast('Kurallar deneme modunda yüklendi. Bağlantı çalışıyorsa “kalıcı yap”a basın.', { title: 'Güvenlik duvarı', type: 'success', timeout: 9000 });
          await this.load();
          this.tab = 'pf';
          this.render();
        } catch (e) { fail(e); }
      });
    },
  };
  $('#sec-refresh').addEventListener('click', e => withLoading(e.currentTarget, () => Sec.load()));
  $('#sec-tabs').addEventListener('click', e => {
    const b = e.target.closest('[data-sec-tab]');
    if (b) location.hash = b.dataset.secTab === 'overview' ? 'security' : 'sec-' + b.dataset.secTab;
  });
  $('#sec-pending').addEventListener('click', e => {
    const b = e.target.closest('[data-pf-confirm]');
    if (!b) return;
    withLoading(b, async () => {
      try { await Api.post('security/pf/confirm', {}); toast('Güvenlik duvarı kalıcı yapıldı; açılışta da devreye girer.', { type: 'success', title: 'Onaylandı' }); }
      catch (err) { fail(err); }
      Sec.load();
    });
  });
  document.querySelector('[data-view="security"]').addEventListener('submit', e => {
    e.preventDefault();
    const f = e.target;
    const btn = $('button[type=submit]', f);
    if (f.id === 'pf-form') return Sec.pfApply(btn);
    const vals = Object.fromEntries([...f.elements].filter(x => x.name).map(x => [x.name, x.value]));
    const route = f.id === 'f2b-setup' ? 'security/fail2ban/setup' : f.id === 'sg-setup' ? 'security/sshguard/setup' : null;
    if (!route) return;
    withLoading(btn, async () => {
      try {
        const r = await Api.post(route, vals);
        toast(r.ok ? 'Yapılandırıldı ve başlatıldı.' + (r.pf_needed ? ' Engellerin uygulanması için güvenlik duvarını da açın.' : '') : 'Yapılandırıldı ama başlatılamadı:\n' + (r.output || ''), { type: r.ok ? 'success' : 'warning', timeout: 9000 });
        await Sec.load();
      } catch (err) { fail(err); }
    });
  });
  document.querySelector('[data-view="security"]').addEventListener('input', e => {
    if (e.target.id !== 'sec-q') return;
    Sec.extra.q = e.target.value;
    $('#sec-catalog').innerHTML = Sec.catalogHTML();
    hydrateIcons($('#sec-catalog'));
  });
  document.querySelector('[data-view="security"]').addEventListener('change', e => {
    if (e.target.id === 'sec-f-m2' || e.target.id === 'sec-f-inst') {
      Sec.extra[e.target.id === 'sec-f-m2' ? 'm2' : 'inst'] = e.target.checked;
      $('#sec-catalog').innerHTML = Sec.catalogHTML();
      hydrateIcons($('#sec-catalog'));
    }
  });
  document.querySelector('[data-view="security"]').addEventListener('click', async e => {
    const b = e.target.closest('button');
    if (!b) return;
    if (b.dataset.svc) {
      const key = Sec.tab.slice(5);
      const t = Sec.tool(key);
      if (['stop', 'disable'].includes(b.dataset.svc) && !await dialog({ title: `${t?.name || key} durdurulsun mu?`, tone: 'danger', iconName: 'square', confirmText: 'Durdur', message: 'Bu koruma kapalı kalır; saldırılara karşı bu katman çalışmaz.' })) return;
      return withLoading(b, async () => {
        try { const r = await Api.post('security/service', { key, action: b.dataset.svc }); toast(r.output || 'Tamam', { title: t?.name, type: 'success', timeout: 7000 }); await Sec.load(); }
        catch (err) { fail(err); }
      });
    }
    if (b.dataset.openFile) { Editor.open(b.dataset.openFile, { name: b.dataset.openFile.split('/').pop() }); return; }
    if (b.dataset.secInstall) return Sec.install(b.dataset.secInstall);
    if (b.dataset.secRemove) return Sec.remove(b.dataset.secRemove);
    if (b.dataset.lc) {
      const act = b.dataset.lc;
      if (act === 'clear' && !await dialog({ title: 'Raporlar silinsin mi?', tone: 'danger', iconName: 'trash', confirmText: 'Sil', message: 'logcheck posta kutusundaki tüm raporlar silinir. Loglara dokunulmaz.' })) return;
      return withLoading(b, async () => {
        try {
          if (act === 'refresh') return await Sec.renderLogcheck();
          if (act === 'setup') {
            const r = await Api.post('security/logcheck/setup', {});
            toast(r.blocked.length ? 'Bazı loglar hâlâ okunamıyor; ayrıntılar çıktıda.' : 'İzinler düzeltildi. logcheck artık tüm logları okuyabiliyor.', { type: r.blocked.length ? 'warning' : 'success', title: 'logcheck', timeout: 9000 });
            await Sec.renderLogcheck(r);
            const pre = $('#lc-run-out'); if (pre) { pre.textContent = r.output; $('#lc-run-card').hidden = false; $('#lc-run-card h2').textContent = 'Yapılan değişiklikler'; }
            return;
          }
          if (act === 'clear') { await Api.post('security/logcheck/clear', {}); toast('Raporlar silindi.', { type: 'success' }); return await Sec.renderLogcheck(); }
          if (act === 'run') {
            const r = await Api.post('security/logcheck/run', {});
            const card = $('#lc-run-card');
            const why = /Could not run logtail/.test(r.output) && Sec.lc?.blocked.length
              ? `

→ Sebep: ${Sec.lc.blocked.map(f => f.path).join(', ')} logcheck kullanıcısı tarafından okunamıyor. Yukarıdaki “İzinleri düzelt” düğmesiyle giderilir.` : '';
            $('#lc-run-out').textContent = (r.output || 'Olağan dışı satır bulunmadı — loglar temiz.') + why;
            card.hidden = false;
            card.scrollIntoView({ behavior: 'smooth', block: 'start' });
          }
        } catch (err) { fail(err); }
      });
    }
    if (b.dataset.secScan) return withLoading(b, () => startJob('security/scan', { tool: b.dataset.secScan }, 'Tarama başladı.'));
    if (b.dataset.termType) { go('terminal'); Term.whenReady(() => Term.type(b.dataset.termType)); return; }
    if (b.id === 'pf-preview') {
      return withLoading(b, async () => {
        try { const r = await Api.post('security/pf/preview', Sec.pfOptions()); const pre = $('#pf-rules'); pre.textContent = r.rules; pre.hidden = false; } catch (err) { fail(err); }
      });
    }
    if (b.id === 'pf-disable') {
      if (!await dialog({ title: 'Güvenlik duvarı kapatılsın mı?', tone: 'danger', iconName: 'alert', confirmText: 'Kapat', message: 'Tüm portlar yeniden dışarıya açılır; engellenen IP’ler serbest kalır. Açılışta da devreye girmez.' })) return;
      return withLoading(b, async () => { try { await Api.post('security/pf/disable', {}); toast('Güvenlik duvarı kapatıldı.', { type: 'warning' }); await Sec.load(); } catch (err) { fail(err); } });
    }
    const block = b.dataset.secBlock || (b.id === 'pf-block-btn' ? $('#pf-block-ip').value.trim() : null);
    if (block) {
      if (!await dialog({ title: `${block} engellensin mi?`, tone: 'danger', iconName: 'shield', confirmText: 'Engelle', message: 'Bu adresten gelen tüm bağlantılar kesilir ve sunucu yeniden başlasa da engel kalır.' })) return;
      return withLoading(b, async () => { try { await Api.post('security/block', { ip: block, block: true }); toast(`${block} engellendi.`, { type: 'success' }); await Sec.load(); } catch (err) { fail(err); } });
    }
    const unblock = b.dataset.secUnblock;
    if (unblock) return withLoading(b, async () => { try { await Api.post('security/block', { ip: unblock, block: false }); toast(`${unblock} engeli kaldırıldı.`, { type: 'success' }); await Sec.load(); } catch (err) { fail(err); } });
    if (b.dataset.pfTable) {
      return withLoading(b, async () => {
        try {
          const r = await Api.get('security/table', { name: b.dataset.pfTable });
          $('#pf-table-out').innerHTML = `<h3 class="sec-h3">&lt;${esc(r.table)}&gt; (${r.items.length})</h3>` + (r.items.length ? `<div class="sec-chips">${r.items.map(x => `<span class="pk-chip"><code>${esc(x.ip)}</code>${r.table === 'm2_allow' ? '' : `<button class="icon-btn icon-btn--sm" data-sec-unblock="${esc(x.ip)}" title="Engeli kaldır">${icon('x')}</button>`}</span>`).join('')}</div>` : '<p class="muted sm">Boş.</p>');
          hydrateIcons($('#pf-table-out'));
        } catch (err) { fail(err); }
      });
    }
    if (b.dataset.f2b) return withLoading(b, async () => { try { const r = await Api.post('security/fail2ban/action', { action: b.dataset.f2b }); toast(r.output || 'Tamam', { type: 'success' }); await Sec.load(); } catch (err) { fail(err); } });
    if (b.dataset.f2bUnban) {
      const [jail, ip] = b.dataset.f2bUnban.split('|');
      return withLoading(b, async () => { try { await Api.post('security/fail2ban/action', { action: 'unban', jail, ip }); toast(`${ip} yasağı kaldırıldı.`, { type: 'success' }); Sec.render(); } catch (err) { fail(err); } });
    }
    if (b.dataset.f2bBan) {
      const jail = b.dataset.f2bBan, ip = document.querySelector(`[data-f2b-ip="${CSS.escape(jail)}"]`).value.trim();
      if (!ip) return;
      return withLoading(b, async () => { try { await Api.post('security/fail2ban/action', { action: 'ban', jail, ip }); toast(`${ip} yasaklandı.`, { type: 'success' }); Sec.render(); } catch (err) { fail(err); } });
    }
  });

  /* =====================================================================
     Build: source detection → requirements → packages → build → deploy
     ===================================================================== */
  const Build = {
    sources: null,
    analysis: null,
    status: null,
    offset: 0,
    startedAt: null,
    timer: null,
    tick: null,
    aiReady: false,
    pendingBuild: null,   // build options to start once a package job finishes
    autoTries: 0,
    triedPkgs: new Set(),
    lines: 0,
    MAX_LINES: 6000,

    root() { return $('#b-root').value.trim(); },

    async enter() {
      if (!this.sources) await this.loadSources();
      await this.refresh(true);
    },
    leave() { /* polling continues at a slower pace while a job runs (nav badge) */ },

    /* ---------- sources ---------- */
    async loadSources(force = false) {
      const sel = $('#b-root-select');
      sel.innerHTML = '<option>Sunucu taranıyor…</option>';
      sel.disabled = true;
      try {
        const r = await Api.get('build/sources');
        this.sources = r.sources;
        this.aiReady = r.ai;
        const keep = force ? this.root() : (store.get('m2-build-root', '') || '');
        sel.innerHTML = r.sources.map((s, i) => `<option value="${i}">${esc(s.root)} · ${s.kind === 'cmake' ? 'CMake' : s.components.length + ' bileşen'}</option>`).join('')
          + '<option value="manual">Elle yol gir…</option>';
        sel.disabled = false;
        let idx = r.sources.findIndex(s => s.root === keep);
        if (idx < 0) idx = keep && !r.sources.length ? -1 : 0;
        if (idx >= 0 && r.sources[idx]) { sel.value = String(idx); $('#b-root').value = r.sources[idx].root; $('#b-root').hidden = true; }
        else { sel.value = 'manual'; $('#b-root').value = keep; $('#b-root').hidden = false; }
        if (!r.sources.length && !keep) {
          $('#b-root').hidden = false;
          toast('Sunucuda game/src veya db/src içeren kaynak bulunamadı. Kaynak dosyalarını yükleyip (arşivse açıp) “Kaynakları tara”ya basın ya da yolu elle girin.', { type: 'warning', title: 'Kaynak bulunamadı', timeout: 9000 });
        }
        if (this.root()) await this.analyze();
      } catch (e) { sel.innerHTML = '<option value="manual">Elle yol gir…</option>'; sel.disabled = false; $('#b-root').hidden = false; fail(e); }
    },
    selectSource() {
      const v = $('#b-root-select').value;
      if (v === 'manual') { $('#b-root').hidden = false; $('#b-root').focus(); return; }
      $('#b-root').hidden = true;
      $('#b-root').value = this.sources[+v].root;
      this.analyze();
    },
    renderComponents(list) {
      const wrap = $('#b-comps');
      if (!list?.length) { wrap.hidden = true; return; }
      const saved = store.get('m2-build-comps:' + this.root(), null);
      $('#b-comps-list').innerHTML = list.map(c => `<label class="b-comp"><input type="checkbox" class="check" value="${esc(c)}"${!saved || saved.includes(c) ? ' checked' : ''}><span class="mono">${esc(c)}</span></label>`).join('');
      wrap.hidden = false;
    },
    selectedComponents() {
      const all = $$('#b-comps-list input');
      const on = all.filter(i => i.checked).map(i => i.value);
      return on.length === all.length ? [] : on; // [] = all
    },

    /* ---------- analysis ---------- */
    async analyze(btn = null) {
      const root = this.root();
        clearFieldErrors($('#b-source-card'));
      if (!root) { $('#b-root').hidden = false; showFieldError($('#b-source-card'), { field: 'root', message: 'Kaynak klasörünü seçin veya yazın.' }); return null; }
      const run = async () => {
        try {
          const r = await Api.post('build/analyze', { root });
          this.analysis = r.analysis;
          store.set('m2-build-root', root);
          this.renderComponents(r.analysis.components);
          this.renderAnalysis();
          return r.analysis;
        } catch (e) {
          if (!showFieldError($('#b-source-card'), { field: 'root', message: e.message }) || !(e.field === 'root' || e.code === 'not_found')) fail(e);
          return null;
        }
      };
      return btn ? withLoading(btn, run) : run();
    },
    renderAnalysis() {
      const a = this.analysis;
      if (!a) return;
      const card = $('#b-req-card');
      card.hidden = false;
      const sys = a.system;
      $('#b-sys').innerHTML = [
        ['server', `FreeBSD ${esc(sys.os)} · ${esc(sys.arch)}`],
        ['cpu', `${sys.ncpu} işlemci`],
        ['user', sys.root_user ? 'root' : '<span class="text-warn">root değil</span>'],
        ['package', a.kind === 'cmake' ? 'CMake' : esc(a.make)],
        a.m32 ? ['info', '32-bit (-m32)'] : null,
      ].filter(Boolean).map(([ic, t]) => `<span>${icon(ic)}${t}</span>`).join('');
      const bad = a.requirements.filter(r => !r.ok && !r.unknown);
      const okCount = a.requirements.filter(r => r.ok).length;
      $('#b-req-sub').textContent = `${a.requirements.length} gereksinim Makefile’lardan okundu · ${okCount} hazır`;
      const badge = $('#b-req-badge');
      badge.className = 'badge ' + (a.ready ? 'badge--success' : 'badge--warning');
      badge.textContent = a.ready ? 'Derlemeye hazır' : `${bad.length} eksik`;

      const acts = [];
      if (a.fixes.length) acts.push(`<button class="btn btn--primary btn--sm" data-b-fix>${icon('edit')}Makefile yollarını düzelt (${a.fixes.length})</button>`);
      if (a.missing_packages.length) acts.push(`<button class="btn btn--primary btn--sm" data-b-deps="${esc(a.missing_packages.join(' '))}">${icon('download')}Eksik paketleri kur: ${esc(a.missing_packages.join(', '))}</button>`);
      if (!sys.root_user && a.missing_packages.length) acts.push('<span class="muted sm">Paket kurmak için SSH kullanıcısı root olmalı (veya şifresiz sudo).</span>');
      $('#b-req-actions').innerHTML = acts.join('');
      $('#b-req-actions').hidden = !acts.length;

      const typeLabel = { compiler: 'derleyici', tool: 'araç', lib: 'kütüphane', file: 'dosya', include: 'başlıklar' };
      const rows = [...bad, ...a.requirements.filter(r => r.unknown), ...a.requirements.filter(r => r.ok)];
      $('#b-req').innerHTML = rows.map(r => {
        const fix = r.fix ? a.fixes.find(f => f.id === r.fix) : null;
        const state = r.ok ? 'ok' : r.unknown ? 'unknown' : 'missing';
        const hint = r.ok ? '' : fix ? `→ <code>${esc(fix.replace)}</code> (Makefile düzeltilecek)` : r.unknown ? 'CMake derlerken kontrol eder' : r.pkg ? `paket: <code>${esc(r.pkg)}</code>` : '<span class="text-warn">paketi bilinmiyor — kaynakta eksik olabilir</span>';
        return `<div class="b-req__row is-${state}" title="${esc(r.from.join(', '))}">
          <span class="b-req__icon">${icon(r.ok ? 'check' : r.unknown ? 'info' : 'x')}</span>
          <span class="b-req__name mono">${esc(r.name)}</span>
          <span class="b-req__type">${typeLabel[r.type] || r.type}</span>
          <span class="b-req__hint">${hint}</span>
        </div>`;
      }).join('');
      hydrateIcons(card);
    },
    async applyFixes(btn) {
      return withLoading(btn, async () => {
        try {
          const r = await Api.post('build/fix', { root: this.root(), ids: [] });
          this.analysis = r.analysis;
          this.renderAnalysis();
          toast(r.applied.map(x => `${x.file}: ${x.find} → ${x.replace}`).join('\n') || 'Değişiklik gerekmedi.', { type: 'success', title: 'Makefile düzeltildi (yedek: .m2panel.bak)', timeout: 8000 });
        } catch (e) { fail(e); }
      });
    },

    /* ---------- jobs ---------- */
    options() {
      const comps = this.selectedComponents();
      store.set('m2-build-comps:' + this.root(), comps.length ? comps : null);
      return { root: this.root(), components: comps, clean: $('#b-clean').checked, jobs: +$('#b-jobs').value || 0 };
    },
    /**
     * Installs packages. With build options the packages and the build run as ONE job on the
     * server, so the chain does not depend on this browser tab or the connection.
     */
    async installPackages(pkgs, buildOpts = null, ask = true) {
      pkgs = [...new Set(pkgs.filter(Boolean))];
      if (!pkgs.length) return false;
      if (ask && !await dialog({
        title: 'Paketler kurulsun mu?', confirmText: buildOpts ? 'Kur ve derle' : 'Kur', iconName: 'download',
        message: `Sunucuda şu paketler kurulacak:<code class="code-block">${esc(pkgs.join(' '))}</code>Paket deposu kapalıysa (desteği bitmiş FreeBSD) ports ile kaynaktan derlenir; bu uzun sürebilir.${buildOpts ? '<br>Ardından derleme <strong>aynı iş içinde</strong> başlar — tarayıcıyı kapatsanız da devam eder.' : ''}`,
      })) return false;
      pkgs.forEach(p => this.triedPkgs.add(p));
      if (buildOpts) return this.launch({ ...buildOpts, packages: pkgs });
      try {
        await Api.post('build/deps', { packages: pkgs });
        this.resetLog();
        toast('Paket kurulumu sunucuda başladı. Çıktı canlı akıyor.', { title: 'Kuruluyor' });
        this.refresh(true);
        return true;
      } catch (e) { fail(e); return false; }
    },
    async start(btn) {
      const a = this.analysis || await this.analyze();
      if (!a) return;
      const opts = this.options();
      if (a.kind === 'make' && !$$('#b-comps-list input:checked').length) { toast('En az bir bileşen seçin.', { type: 'warning' }); return; }
      const auto = $('#b-autofix').checked;
      if (auto && a.fixes.length) {
        try { const r = await Api.post('build/fix', { root: opts.root, ids: [] }); this.analysis = r.analysis; this.renderAnalysis(); } catch (e) { fail(e); return; }
      }
      this.autoTries = 0;
      this.triedPkgs.clear();
      const missing = this.analysis.missing_packages;
      if (missing.length) {
        if (auto) return withLoading(btn || $('#b-start'), () => this.installPackages(missing, opts, false));
        const go2 = await dialog({ title: 'Eksik paketler var', message: `Derleme muhtemelen başarısız olur. Önce kurulsun mu?<code class="code-block">${esc(missing.join(' '))}</code>`, confirmText: 'Kur ve derle', cancelText: 'Yine de derle' });
        if (go2) return this.installPackages(missing, opts, false);
      }
      await withLoading(btn || $('#b-start'), () => this.launch(opts));
    },
    async launch(opts) {
      try {
        const r = await Api.post('build/start', opts);
        this.resetLog();
        $('#b-ai-out').hidden = true;
        const rec = r.job?.recovered || [];
        toast((opts.packages?.length ? `Önce ${opts.packages.join(', ')} kurulacak, ardından derleme başlayacak. ` : '') + 'İş sunucuda çalışıyor; sayfadan çıkabilir, tarayıcıyı kapatabilirsiniz.'
          + (rec.length ? `\nGeçen sefer yarıda kalan ${rec.join(', ')} temizlenip baştan derlenecek.` : ''), { title: 'Derleme başladı', type: 'success', timeout: 8000 });
        this.refresh(true);
        return true;
      } catch (e) { fail(e); return false; }
    },
    async stop() {
      if (!await dialog({ title: 'Derleme durdurulsun mu?', message: 'Çalışan make süreçleri sonlandırılır. Yarım kalan nesne dosyaları bir sonraki derlemede yeniden derlenir.', confirmText: 'Durdur', tone: 'danger', iconName: 'square' })) return;
      try { await Api.post('build/stop', {}); this.pendingBuild = null; this.refresh(true); } catch (e) { fail(e); }
    },
    async clear() {
      try {
        await Api.post('build/clear', {});
        this.status = { state: 'none' };
        this.resetLog();
        this.render();
        toast('Derleme günlüğü ve hata durumu temizlendi.', { type: 'success' });
      } catch (e) { fail(e); }
    },

    /* ---------- status polling ---------- */
    resetLog() { this.offset = 0; this.lines = 0; this.startedAt = null; $('#b-log').innerHTML = ''; },
    schedule(ms) {
      clearTimeout(this.timer);
      this.timer = setTimeout(() => this.refresh(), ms);
    },
    async refresh(force = false) {
      if (!can('build')) return;
      let s;
      try {
        const r = await Api.get('build/status', { offset: this.offset }, { passive: !force });
        s = r.status;
      } catch (e) {
        if (current === 'build' && force && e.code !== 'network' && e.code !== 'bad_response') fail(e);
        // connection lost (Cloudflare, internet): the job keeps running on the server; keep trying
        this.offline = true;
        this.renderOffline();
        this.schedule(this.status?.state === 'running' ? 5000 : 15000);
        return;
      }
      if (this.offline) {
        this.offline = false;
        this.renderOffline();
        if (this.status?.state === 'running') toast('Bağlantı geri geldi; iş sunucuda kesintisiz sürdü.', { type: 'success', title: 'Yeniden bağlandı' });
      }
      const prev = this.status;
      if (s.state !== 'none' && s.started_at !== this.startedAt) {
        // a different job than the one we have the log of
        if (this.startedAt !== null || this.offset > 0) { this.offset = 0; this.lines = 0; $('#b-log').innerHTML = ''; this.status = null; return this.refresh(force); }
        this.startedAt = s.started_at;
      }
      this.status = s;
      if (s.skipped && this.offset === 0) this.appendLog('== (çıktının başı uzun olduğu için gösterilmiyor; son kısım aşağıda)');
      if (s.log) this.appendLog(s.log);
      if (typeof s.offset === 'number' && s.offset >= this.offset) this.offset = s.offset;
      this.render();
      const running = s.state === 'running';
      if (prev && prev.state === 'running' && !running) await this.finished(s);
      if (s.size > this.offset) this.schedule(200);            // more of the log is waiting
      else if (running) this.schedule(current === 'build' || current === 'packages' ? 1500 : 6000);
    },
    renderOffline() {
      $$('[data-job-offline]').forEach(el => { el.hidden = !this.offline; });
    },
    async finished(s) {
      const other = JOB_TYPES[s.type];
      if (s.type !== 'build') {
        const ok = s.state === 'done';
        toast(ok ? other.done : other.failed, { type: ok ? 'success' : 'danger', title: other.title, timeout: 9000 });
        if (s.type === 'deps' && ok && this.root()) await this.analyze();
        if (['pkg', 'ports', 'deps'].includes(s.type) && current === 'packages') Pkgs.load();
        if (['backup', 'libs', 'pkg'].includes(s.type) && current === 'packages') Sys.load();
        if (['pkg', 'scan', 'backup'].includes(s.type) && VIEWS[current]?.section === 'security' || current === 'security') Sec.load();
        return;
      }
      if (s.state === 'done') {
        const n = s.artifacts.length;
        toast(n ? `${n} dosya üretildi. Aşağıdan sunucuya kurabilirsiniz.` : 'Derleme bitti.', { type: 'success', title: 'Derleme başarılı', timeout: 9000 });
        return;
      }
      if (s.state === 'failed' && $('#b-autofix').checked && this.autoTries < 2) {
        // known errors → install the package / fix the path, then build again (twice at most)
        const pkgs = [...new Set(s.diagnosis.flatMap(d => d.packages))].filter(p => !this.triedPkgs.has(p));
        const a = this.root() ? await this.analyze() : null;
        if (a?.fixes.length) {
          this.autoTries++;
          try { await Api.post('build/fix', { root: this.root(), ids: [] }); } catch (e) { fail(e); return; }
          toast('Makefile’daki eski yollar düzeltildi; derleme yeniden başlıyor.', { title: 'Otomatik düzeltme' });
          await this.launch({ ...this.options() });
          return;
        }
        if (pkgs.length) {
          this.autoTries++;
          toast(`Eksik görünen ${pkgs.join(', ')} kuruluyor; ardından derleme yeniden başlayacak.`, { title: 'Otomatik düzeltme' });
          await this.installPackages(pkgs, { ...this.options() }, false);
          return;
        }
      }
      if (s.state === 'failed') {
        toast(this.aiReady ? 'Hatalar aşağıda açıklandı. Daha ayrıntılı çözüm için “Yapay zekâ ile analiz et”.' : 'Hatalar aşağıda açıklandı.', { type: 'danger', title: 'Derleme başarısız', timeout: 9000 });
      }
    },

    appendLog(text) {
      const box = $('#b-log');
      $('.b-log__empty', box)?.remove();
      const frag = document.createDocumentFragment();
      for (const raw of text.replace(/\r/g, '').split('\n')) {
        if (raw === '' && !frag.childNodes.length && box.lastChild?.dataset?.partial !== '1') continue;
        let cls = 'ln';
        let line = raw;
        const m = /^@@(STEP|OK|FAIL|DONE)\s*(.*)$/.exec(raw);
        if (m) {
          cls += ' ln--' + m[1].toLowerCase();
          line = { STEP: `▶ ${m[2]}`, OK: `✓ ${m[2]} tamam`, FAIL: `✗ ${m[2].split(' ')[0]} başarısız`, DONE: '✓ Tüm adımlar tamamlandı' }[m[1]];
        } else if (/(error:|Error \d+|undefined reference|cannot find|fatal|Stop\.|not found|No such file)/.test(raw)) cls += ' is-err';
        else if (/warning:/.test(raw)) cls += ' is-warn';
        else if (/^== /.test(raw)) cls += ' ln--head';
        const div = document.createElement('div');
        div.className = cls;
        div.textContent = line;
        frag.appendChild(div);
        this.lines++;
      }
      box.appendChild(frag);
      while (this.lines > this.MAX_LINES && box.firstChild) { box.firstChild.remove(); this.lines--; }
      if ($('#b-follow').checked) box.scrollTop = box.scrollHeight;
    },

    render() {
      const s = this.status;
      const tag = $('#build-tag');
      if (!s || s.state === 'none') {
        $('#b-title').textContent = 'Henüz derleme yok';
        $('#b-dot').className = 'status-dot';
        $('#b-time').textContent = '';
        $('#b-warn').hidden = true;
        $('#b-stop').hidden = true;
        if ($('#b-clear')) $('#b-clear').hidden = true;
        $('#b-steps').innerHTML = '';
        $('#b-log').innerHTML = '<div class="b-log__empty">Derleme başlatınca çıktı burada canlı akar.</div>';
        $('#b-diag-card').hidden = true;
        $('#b-art-card').hidden = true;
        $('#b-start').disabled = false;
        tag.hidden = true;
        return;
      }
      const running = s.state === 'running';
      const T = JOB_TYPES[s.type] || JOB_TYPES.build;
      const labels = { running: T.running, done: T.title + ' tamamlandı', failed: T.title + ' başarısız', stopped: 'Durduruldu' };
      $('#b-title').textContent = (labels[s.state] || s.state) + jobPct(s) + (s.interrupted && s.state !== 'stopped' ? ' (yarıda kesildi)' : '');
      $('#b-dot').className = 'status-dot ' + (running ? 'is-busy' : s.state === 'done' ? 'is-online' : 'is-offline');
      tag.hidden = !running;
      tag.textContent = T.tag;
      JobMini.render(s);
      clearInterval(this.tick);
      const showTime = () => {
        const sec = Math.max(0, Math.floor(Date.now() / 1000) - (s.started_at || 0));
        const mmss = `${Math.floor(sec / 60)}:${String(sec % 60).padStart(2, '0')}`;
        $('#b-time').textContent = (running ? '' : 'süre ') + mmss + (s.meta?.root ? ' · ' + s.meta.root : '');
      };
      if (s.started_at) { showTime(); if (running) this.tick = setInterval(showTime, 1000); }
      $('#b-stop').hidden = !running;
      if ($('#b-clear')) $('#b-clear').hidden = running || s.state === 'none';
      $('#b-warn').hidden = !s.warnings;
      $('#b-warn').textContent = `${s.warnings} uyarı`;
      $('#b-start').disabled = running;

      const stepIcon = { ok: 'check', failed: 'x', running: 'refresh', waiting: 'clock', skipped: 'minimize' };
      const now = jobNow(s);
      $('#b-steps').innerHTML = s.steps.map(st => `<span class="b-step is-${st.state}">${icon(stepIcon[st.state] || 'clock')}${esc(st.name)}</span>`).join('')
        + (now ? `<p class="b-now">${now}</p>` : '');
      // package lists show "kuruluyor…" while a job runs: redraw them when that set changes
      const busy = running && ['pkg', 'deps'].includes(s.type) ? JSON.stringify([s.meta?.packages, s.ports?.chain?.[0]]) : '';
      if (busy !== this.busyKey) {
        this.busyKey = busy;
        if (current === 'packages' && Pkgs.data) Pkgs.render();
        if ($('#sec-catalog') && Sec.data) { $('#sec-catalog').innerHTML = Sec.catalogHTML(); hydrateIcons($('#sec-catalog')); }
      }

      // diagnosis
      const diag = $('#b-diag-card');
      const showDiag = s.state === 'failed' || (s.errors.length && !running && s.state !== 'done');
      diag.hidden = !showDiag;
      if (showDiag) {
        const allPkgs = [...new Set(s.diagnosis.flatMap(d => d.packages))];
        $('#b-diag').innerHTML = (s.diagnosis.length ? s.diagnosis.map(d => `<div class="b-diag">
            <strong>${esc(d.title)}</strong><p>${esc(d.detail)}</p>
            ${d.packages.length ? `<button class="btn btn--secondary btn--sm" data-b-deps="${esc(d.packages.join(' '))}">${icon('download')}${esc(d.packages.join(', '))} kur</button>` : ''}
          </div>`).join('') : '<p class="muted">Bilinen bir hata kalıbı bulunamadı. Hata satırları:</p>')
          + (s.errors.length ? `<details class="b-errs"${s.diagnosis.length ? '' : ' open'}><summary>${s.errors.length} hata satırı</summary><pre>${esc(s.errors.slice(0, 40).join('\n'))}</pre></details>` : '')
          + (allPkgs.length > 1 ? `<div class="b-actions"><button class="btn btn--primary btn--sm" data-b-deps="${esc(allPkgs.join(' '))}" data-b-rebuild>${icon('download')}Hepsini kur ve yeniden derle</button></div>` : '');
        $('#b-ai').innerHTML = `${icon('zap')}${this.aiReady ? 'Yapay zekâ ile analiz et' : 'Yapay zekâyı bağla'}`;
      }

      // artifacts
      const art = $('#b-art-card');
      art.hidden = !s.artifacts.length;
      $('#b-art').innerHTML = s.artifacts.map((f, i) => `<div class="b-art">
          <span class="b-art__icon">${icon(f.kind === 'db' ? 'database' : 'cpu')}</span>
          <div class="b-art__main"><strong class="mono">${esc(f.path.split('/').pop())}</strong>
            <small class="muted mono">${esc(f.path)}</small>
            <small class="muted">${fmtBytes(f.size)} · ${timeAgo(f.mtime)} · ${esc(f.type)}</small></div>
          <div class="b-art__acts">
            <select class="input input--sm select" data-art-kind="${i}" aria-label="Tür"><option value="game"${f.kind === 'game' ? ' selected' : ''}>game olarak</option><option value="db"${f.kind === 'db' ? ' selected' : ''}>db olarak</option></select>
            <button class="btn btn--primary btn--sm" data-deploy="${i}"${can('server.control') ? '' : ' disabled title="Yetkiniz yok"'}>${icon('upload')}Sunucuya kur</button>
          </div>
        </div>`).join('');
      hydrateIcons($('#b-run-card'));
    },

    /* ---------- AI ---------- */
    async ai(btn) {
      if (!this.aiReady) {
        if (!can('settings.manage')) { toast('Yapay zekâyı bir yönetici Ayarlar → Yapay zekâ bölümünden bağlamalı.', { type: 'warning' }); return; }
        go('settings');
        setTimeout(() => Settings.focusSection('set-ai'), 150);
        return;
      }
      const out = $('#b-ai-out');
      out.hidden = false;
      out.innerHTML = `<div class="result result--info"><span class="result__icon">${icon('zap')}</span><div>Claude hata çıktısını ve Makefile’ları inceliyor… (10-40 sn)</div></div>`;
      await withLoading(btn, async () => {
        try {
          const id = (crypto.randomUUID?.() || String(Date.now()) + Math.random().toString(16).slice(2)).replace(/[^A-Za-z0-9_-]/g, '').slice(0, 36);
          let ai;
          try {
            ai = (await Api.post('build/ai', { id })).ai;
          } catch (e) {
            if (e.code !== 'network' && e.code !== 'bad_response') throw e;
            // the request was cut off (proxy limit) but the server keeps working: wait for its result
            for (let i = 0; i < 100 && !ai; i++) {
              await new Promise(r => setTimeout(r, 3000));
              let r;
              try { r = await Api.get('build/ai', { id }, { passive: true }); } catch { continue; }
              if (r.state === 'done') ai = r.ai;
              else if (r.state === 'error') throw new ApiError('ai_error', r.message || 'Yapay zekâ analizi başarısız.');
            }
            if (!ai) throw new ApiError('timeout', 'Yapay zekâ yanıtı alınamadı; tekrar deneyin.');
          }
          const list = (arr, fn) => arr.length ? arr.map(fn).join('') : '';
          out.innerHTML = `<div class="b-ai">
            <div class="b-ai__head">${icon('zap')}<strong>Claude analizi</strong><span class="badge badge--outline">${esc(ai.model)}</span>${ai.confidence ? `<span class="badge">${esc('güven: ' + ai.confidence)}</span>` : ''}</div>
            <p class="b-ai__sum">${esc(ai.summary)}</p>
            ${ai.cause ? `<p class="b-ai__cause">${esc(ai.cause)}</p>` : ''}
            ${ai.packages.length ? `<div class="b-ai__sec"><span class="label">Önerilen paketler</span><div class="b-actions"><code>${esc(ai.packages.join(' '))}</code><button class="btn btn--primary btn--sm" data-b-deps="${esc(ai.packages.join(' '))}" data-b-rebuild>${icon('download')}Kur ve yeniden derle</button></div></div>` : ''}
            ${ai.file_fixes.length ? `<div class="b-ai__sec"><span class="label">Dosya düzeltmeleri</span>${list(ai.file_fixes, f => `<div class="b-ai__fix"><strong class="mono">${esc(f.file)}${f.line ? ':' + f.line : ''}</strong><p>${esc(f.explanation)}</p>${f.patch ? `<pre>${esc(f.patch)}</pre>` : ''}</div>`)}</div>` : ''}
            ${ai.commands.length ? `<div class="b-ai__sec"><span class="label">Komutlar (elle çalıştırın)</span>${list(ai.commands, (c, i) => `<div class="b-ai__cmd"><code>${esc(c)}</code><button class="icon-btn icon-btn--sm" data-ai-copy="${i}" title="Kopyala">${icon('copy')}</button>${can('terminal') ? `<button class="icon-btn icon-btn--sm" data-ai-term="${i}" title="Terminale yaz">${icon('type-in')}</button>` : ''}</div>`)}</div>` : ''}
          </div>`;
          out._cmds = ai.commands;
        } catch (e) {
          out.innerHTML = `<div class="result result--error"><span class="result__icon">${icon('x')}</span><div>${esc(e.message)}</div></div>`;
        }
      });
    },

    async deploy(i) {
      const f = this.status.artifacts[i];
      const kind = $(`[data-art-kind="${i}"]`).value;
      let found;
      try { found = await Api.get('build/targets', { kind, artifact: f.path }); } catch (e) { fail(e); return; }
      if (!found.targets.length) {
        toast(`${kind} servislerinin klasöründe çalıştırılabilir dosya bulunamadı${found.missing.length ? ' (' + found.missing.join(', ') + ')' : ''}. Ayarlar → Dizin yapısı → Otomatik algıla ile yapıyı yenileyin.`, { type: 'danger', title: 'Hedef bulunamadı', timeout: 10000 });
        return;
      }
      const same = found.artifact_md5 && found.targets.every(t => t.md5 === found.artifact_md5);
      const rows = found.targets.map(t => `<li><code>${esc(t.real)}</code><br><small class="muted">${esc(t.services.join(', '))}${t.links.length ? ' · bağlantılar: ' + esc(t.links.map(l => l.split('/').slice(-2).join('/')).join(', ')) : ''}${t.exists ? ' · şu anki: ' + fmtBytes(t.size) + ', ' + timeAgo(t.mtime) : ' · şu an dosya yok'}${t.md5 && t.md5 === found.artifact_md5 ? ' · <b>aynı dosya</b>' : ''}</small></li>`).join('');
      const ok = await dialog({
        title: `${kind} sunucuya kurulsun mu?`, confirmText: same ? 'Yine de kur' : 'Kur', tone: same ? 'warning' : 'primary', iconName: 'upload',
        message: `<code class="code-block">${esc(f.path)}</code>Otomatik bulunan hedef${found.targets.length > 1 ? 'ler' : ''}:<ul class="mini-list">${rows}</ul>`
          + (same ? '<div class="notice notice--warning"><div><strong>Derlenen dosya şu an kurulu olanla birebir aynı (md5).</strong> Kaynakta değişiklik yok ya da değişiklik derlenmedi; kurmak hiçbir şeyi değiştirmez.</div></div>' : '')
          + (found.missing.length ? `<p class="muted sm">Dosyası bulunamayan servis: ${esc(found.missing.join(', '))}</p>` : '')
          + 'Eskisi <code>.bak-tarih</code> olarak yedeklenir, yenisine <code>777</code> izni verilir. Çalışan servisler yeniden başlatılınca yeni sürümü kullanır.',
      });
      if (!ok) return;
      try {
        const r = await Api.post('build/deploy', { artifact: f.path, kind });
        const lines = r.installed.map(x => `${x.path} (${x.services.join(', ')})`).join('\n');
        if (r.identical) {
          toast(`${lines}\nYeni dosya eskisiyle aynı; çalışan sürüm değişmeyecek.`, { type: 'warning', title: 'Kuruldu ama dosya aynı', timeout: 12000 });
        } else {
          toastAction(`${lines}\nmd5 doğrulandı · izin 777 · yedek alındı. Yeni sürüm yeniden başlatınca devreye girer.`, { type: 'success', title: 'Yeni sürüm kuruldu', timeout: 15000, action: can('server.control') ? 'Şimdi yeniden başlat' : undefined, onAction: () => serverAction('restart') });
        }
        if (r.errors.length) toast(r.errors.join('\n'), { type: 'danger', title: 'Bazı hedefler kurulamadı', timeout: 12000 });
        this.loadRollback();
      } catch (e) { fail(e); }
    },

    /* ---------- kurulumu geri alma ---------- */

    /**
     * Kurulumda bırakılan .bak-<tarih> yedeklerini listeler.
     * Yeni core çöktüğünde elle SSH'a girmek yerine buradan tek adımda dönülür.
     */
    async loadRollback(btn) {
      const card = $('#b-rb-card');
      if (!card) return;
      const kind = $('#b-rb-kind')?.value || 'game';
      const body = $('#b-rb');
      const run = async () => {
        try {
          const r = await Api.get('build/deploy-backups', { kind });
          this.backups = r.backups || [];
          card.hidden = false;
          if (!this.backups.length) {
            body.innerHTML = `<div class="log__empty">${esc(kind)} servisleri için kurulum yedeği yok. `
              + `Bir kurulum yaptığınızda eski ikili burada görünür.</div>`;
            hydrateIcons(card);
            return;
          }
          body.innerHTML = this.backups.map((b, i) => `<div class="b-art">
              <span class="b-art__icon">${icon('history')}</span>
              <div class="b-art__main"><strong class="mono">${esc(b.path.split('/').pop())}</strong>
                <small class="muted mono">${esc(b.target)}</small>
                <small class="muted">${fmtBytes(b.size)} · ${timeAgo(b.mtime)} · ${esc((b.services || []).join(', '))}`
                + `${b.is_current ? ' · <b>şu an kurulu olan</b>' : ''}</small></div>
              <div class="b-art__acts">
                <button class="btn btn--secondary btn--sm" data-b-rollback="${i}"`
                + `${can('server.control') && !b.is_current ? '' : ' disabled title="' + (b.is_current ? 'Bu dosya şu an kurulu' : 'Yetkiniz yok') + '"'}>`
                + `${icon('rotate-ccw')}Bu sürüme dön</button>
              </div>
            </div>`).join('');
          hydrateIcons(card);
        } catch (e) { fail(e); }
      };
      btn ? await withLoading(btn, run) : await run();
    },

    async rollback(i) {
      const b = this.backups?.[i];
      if (!b) return;
      const kind = $('#b-rb-kind')?.value || 'game';
      const ok = await dialog({
        title: 'Önceki ikiliye dönülsün mü?', confirmText: 'Geri al', tone: 'warning', iconName: 'rotate-ccw',
        message: `<code class="code-block">${esc(b.path)}</code>`
          + `Şu dosyanın üstüne yazılacak:<ul class="mini-list"><li><code>${esc(b.target)}</code>`
          + `<br><small class="muted">${esc((b.services || []).join(', '))}</small></li></ul>`
          + 'Şu anki dosya da <code>.bak-tarih</code> olarak yedeklenir, yani bu işlem de geri alınabilir. '
          + 'md5 doğrulanır. Çalışan servisler <strong>yeniden başlatılana kadar</strong> eski kopyayı kullanmaya devam eder.',
      });
      if (!ok) return;
      try {
        const r = await Api.post('build/rollback', { backup: b.path, kind });
        toastAction(r.message, {
          type: 'success', title: 'Geri alındı', timeout: 15000,
          action: can('server.control') ? 'Şimdi yeniden başlat' : undefined,
          onAction: () => serverAction('restart'),
        });
        this.loadRollback();
      } catch (e) { fail(e); }
    },
  };
  if ($('#b-rb-refresh')) $('#b-rb-refresh').addEventListener('click', e => Build.loadRollback(e.currentTarget));
  if ($('#b-rb-kind')) $('#b-rb-kind').addEventListener('change', () => Build.loadRollback());
  if ($('#b-rb')) $('#b-rb').addEventListener('click', e => {
    const btn = e.target.closest('[data-b-rollback]');
    if (btn && !btn.disabled) Build.rollback(Number(btn.dataset.bRollback));
  });
  $('#b-rescan').addEventListener('click', e => withLoading(e.currentTarget, () => Build.loadSources(true)));
  $('#b-root-select').addEventListener('change', () => Build.selectSource());
  $('#b-root').addEventListener('change', () => Build.analyze());
  $('#b-root').addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); Build.analyze(); } });
  $('#b-analyze').addEventListener('click', e => Build.analyze(e.currentTarget));
  $('#b-start').addEventListener('click', e => Build.start(e.currentTarget));
  $('#b-stop').addEventListener('click', () => Build.stop());
  if ($('#b-clear')) $('#b-clear').addEventListener('click', () => Build.clear());
  $('#b-ai').addEventListener('click', e => Build.ai(e.currentTarget));
  $('#b-comps-all').addEventListener('click', () => $$('#b-comps-list input').forEach(i => { i.checked = true; }));
  $('#b-errors-only').addEventListener('change', e => $('#b-log').classList.toggle('only-err', e.target.checked));
  document.querySelector('[data-view="build"]').addEventListener('click', e => {
    const deps = e.target.closest('[data-b-deps]');
    if (deps) { Build.installPackages(deps.dataset.bDeps.split(' '), deps.hasAttribute('data-b-rebuild') || $('#b-autofix').checked ? Build.options() : null); return; }
    if (e.target.closest('[data-b-fix]')) { Build.applyFixes(e.target.closest('[data-b-fix]')); return; }
    const dep = e.target.closest('[data-deploy]');
    if (dep) { withLoading(dep, () => Build.deploy(+dep.dataset.deploy)); return; }
    const out = $('#b-ai-out');
    const cp = e.target.closest('[data-ai-copy]');
    if (cp) { copyText(out._cmds[+cp.dataset.aiCopy], 'Komut kopyalandı'); return; }
    const tm = e.target.closest('[data-ai-term]');
    if (tm) { const c = out._cmds[+tm.dataset.aiTerm]; go('terminal'); Term.whenReady(() => Term.type(c)); }
  });

  const Logs = {
    service: null,
    file: 'syserr',
    offset: null,
    lines: [],
    path: '',
    timer: null,
    req: 0,
    active: false,

    fillServices() {
      if (!SERVER) return;
      const sel = $('#log-service');
      const cores = SERVER.cores;
      if (!this.service || !cores.some(c => c.name === this.service)) {
        this.service = (cores.find(c => c.kind === 'game') || cores[0])?.name || null;
      }
      sel.innerHTML = cores.map(c => `<option value="${esc(c.name)}"${c.name === this.service ? ' selected' : ''}>${esc(c.rel)}</option>`).join('');
    },
    select(service, file) {
      this.service = service;
      this.file = file || this.file;
      $('#log-service').value = service;
      $$('#log-file button').forEach(b => b.classList.toggle('is-active', b.dataset.file === this.file));
      this.reset();
    },
    reset() {
      this.offset = null;
      this.lines = [];
      this.render(true);
      if (this.active) this.poll();
    },
    start() {
      this.active = true;
      this.fillServices();
      if (!SERVER?.configured) {
        $('#log').innerHTML = '<div class="log__empty">Sunucu bağlantısı ayarlanmamış.</div>';
        return;
      }
      this.poll();
    },
    stop() {
      this.active = false;
      clearTimeout(this.timer);
    },
    async poll() {
      clearTimeout(this.timer);
      if (!this.active || !this.service) return;
      const id = ++this.req;
      try {
        const r = await Api.get('logs', { service: this.service, file: this.file, offset: this.offset ?? undefined }, { passive: true });
        if (id !== this.req) return;
        this.path = r.path;
        if (r.reset) this.lines = [];
        const fresh = r.lines.length;
        this.lines.push(...r.lines);
        if (this.lines.length > 3000) this.lines.splice(0, this.lines.length - 3000);
        this.offset = r.offset;
        this.render(r.reset, r.reset ? 0 : fresh);
      } catch (e) {
        if (id !== this.req) return;
        $('#log').innerHTML = `<div class="log__empty">${icon('alert')} ${esc(e.message)}</div>`;
        $('#log-info').textContent = '';
      }
      if (this.active && $('#log-follow').checked) this.timer = setTimeout(() => this.poll(), 2500);
    },
    filtered() {
      const lvl = $('#log-level').value;
      const q = $('#log-q').value.trim().toLocaleLowerCase('tr');
      return this.lines.filter(r => (!lvl || r.lvl === lvl) && (!q || r.text.toLocaleLowerCase('tr').includes(q)));
    },
    rowHTML(r, fresh) {
      const q = $('#log-q').value.trim();
      let msg = esc(r.text);
      if (q) {
        const re = new RegExp(esc(q).replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'gi');
        msg = msg.replace(re, m => `<mark>${m}</mark>`);
      }
      return `<div class="log__row log__row--${r.lvl}${fresh ? ' is-new' : ''}"><span class="log__lvl">${r.lvl}</span><span class="log__msg">${msg}</span></div>`;
    },
    render(full = true, fresh = 0) {
      const el = $('#log');
      const atBottom = el.scrollHeight - el.scrollTop - el.clientHeight < 60;
      const rows = this.filtered();
      if (full || fresh === 0 || rows.length < fresh) {
        el.innerHTML = rows.length ? rows.slice(-1500).map(r => this.rowHTML(r)).join('') : `<div class="log__empty">${this.offset === null ? '<span class="spinner"></span>' : 'Gösterilecek kayıt yok.'}</div>`;
        if (full || atBottom) el.scrollTop = el.scrollHeight;
      } else {
        $('.log__empty', el)?.remove();
        const lvl = $('#log-level').value, q = $('#log-q').value.trim().toLocaleLowerCase('tr');
        const add = this.lines.slice(-fresh).filter(r => (!lvl || r.lvl === lvl) && (!q || r.text.toLocaleLowerCase('tr').includes(q)));
        el.insertAdjacentHTML('beforeend', add.map(r => this.rowHTML(r, true)).join(''));
        while (el.childElementCount > 1500) el.firstElementChild.remove();
        if (atBottom && $('#log-follow').checked) el.scrollTop = el.scrollHeight;
      }
      const errs = this.lines.filter(r => r.lvl === 'ERROR').length;
      const warns = this.lines.filter(r => r.lvl === 'WARN').length;
      $('#log-info').textContent = this.offset === null ? 'Yükleniyor…' : `${this.lines.length} satır · ${errs} hata · ${warns} uyarı`;
      $('#log-path').textContent = this.path;
    },
  };
  $('#log-service').addEventListener('change', e => { Logs.service = e.target.value; Logs.reset(); });
  $('#log-file').addEventListener('click', e => {
    const b = e.target.closest('[data-file]');
    if (!b) return;
    Logs.file = b.dataset.file;
    $$('#log-file button').forEach(x => x.classList.toggle('is-active', x === b));
    Logs.reset();
  });
  $('#log-level').addEventListener('change', () => Logs.render(true));
  $('#log-q').addEventListener('input', () => Logs.render(true));
  $('#log-follow').addEventListener('change', e => { if (e.target.checked) Logs.poll(); else clearTimeout(Logs.timer); });
  $('#log-download').addEventListener('click', () => { if (Logs.path) download(Logs.path, 0); });
  $('#log-clear').addEventListener('click', async () => {
    const ok = await dialog({ title: `${Logs.file} temizlensin mi?`, message: `<span class="mono">${esc(Logs.path)}</span> dosyası sıfırlanacak.`, confirmText: 'Temizle', tone: 'danger', iconName: 'eraser' });
    if (!ok) return;
    try {
      await Api.post('logs/clear', { service: Logs.service, file: Logs.file });
      toast('Log dosyası temizlendi.', { type: 'success' });
      Logs.reset();
    } catch (e) { fail(e); }
  });

  /* =====================================================================
     Two-factor setup (account page and the forced gate)
     ===================================================================== */
  const TwoFactor = {
    async setup(container, onDone) {
      container.innerHTML = '<div class="totp-loading"><span class="spinner"></span></div>';
      let r;
      try { r = await Api.post('me/totp/setup', {}); } catch (e) { container.innerHTML = `<div class="notice notice--error">${icon('alert')}<div>${esc(e.message)}</div></div>`; return; }
      let qrSvg = '';
      try {
        const qr = qrcode(0, 'M');
        qr.addData(r.uri);
        qr.make();
        qrSvg = qr.createSvgTag({ cellSize: 5, margin: 2, scalable: true });
      } catch { qrSvg = ''; }
      const pretty = r.secret.replace(/(.{4})/g, '$1 ').trim();
      container.innerHTML = `<div class="totp-setup">
        <div class="totp-qr">${qrSvg}</div>
        <ol class="totp-steps">
          <li>Telefonunuza <strong>Google Authenticator</strong>, Microsoft Authenticator veya Authy kurun.</li>
          <li>Uygulamada “+” → <strong>QR kodu tara</strong> ile soldaki kodu okutun.<br><span class="muted sm">Tarayamıyorsanız bu anahtarı elle girin:</span>
            <div class="copy-box copy-box--sm"><code>${esc(pretty)}</code><button type="button" class="btn btn--ghost btn--sm" data-copy-secret>${icon('copy')}Kopyala</button></div></li>
          <li>Uygulamanın gösterdiği <strong>6 haneli kodu</strong> girin:
            <form class="totp-confirm" novalidate>
              <input class="input input--lg mono totp-code" inputmode="numeric" maxlength="7" autocomplete="one-time-code" placeholder="123456" aria-label="Doğrulama kodu">
              <button class="btn btn--primary btn--lg" type="submit">Doğrula ve aç</button>
            </form>
            <p class="field__error totp-err" hidden></p></li>
        </ol></div>`;
      $('[data-copy-secret]', container).addEventListener('click', () => copyText(r.secret, 'Anahtar kopyalandı'));
      const f = $('.totp-confirm', container);
      const input = $('.totp-code', f);
      input.focus();
      input.addEventListener('input', () => { input.value = input.value.replace(/[^\d]/g, '').slice(0, 6); if (input.value.length === 6) f.requestSubmit(); });
      f.addEventListener('submit', async e => {
        e.preventDefault();
        const err = $('.totp-err', container);
        err.hidden = true;
        await withLoading($('button', f), async () => {
          try {
            const res = await Api.post('me/totp/enable', { code: input.value });
            ME = res.user;
            this.showCodes(container, res.recovery_codes, onDone);
          } catch (ex) {
            err.innerHTML = icon('alert') + esc(ex.message);
            err.hidden = false;
            input.select();
          }
        });
      });
    },
    showCodes(container, codes, onDone) {
      container.innerHTML = `<div class="notice notice--ok">${icon('check')}<div><strong>İki adımlı doğrulama açıldı.</strong> Telefonunuza erişemezseniz giriş için bu yedek kodları kullanabilirsiniz. Her kod <strong>bir kez</strong> geçerlidir.</div></div>
        <div class="recovery">${codes.map(c => `<code>${esc(c)}</code>`).join('')}</div>
        <div class="recovery__actions">
          <button type="button" class="btn btn--secondary btn--sm" data-rc-copy>${icon('copy')}Kopyala</button>
          <button type="button" class="btn btn--secondary btn--sm" data-rc-dl>${icon('download')}.txt olarak indir</button>
          <span class="grow"></span>
          <button type="button" class="btn btn--primary" data-rc-done>Kodları kaydettim</button>
        </div>`;
      const text = `${APP_NAME} · yedek kodlar (${ME.username}) — ${new Date().toLocaleString('tr-TR')}\nHer kod bir kez kullanılabilir.\n\n${codes.join('\n')}\n`;
      $('[data-rc-copy]', container).addEventListener('click', () => copyText(codes.join('\n'), 'Yedek kodlar kopyalandı'));
      $('[data-rc-dl]', container).addEventListener('click', () => downloadText('yedek-kodlar.txt', text));
      $('[data-rc-done]', container).addEventListener('click', () => onDone && onDone());
    },
  };

  /* =====================================================================
     Account page
     ===================================================================== */
  const Account = {
    render() {
      $('#acc-avatar').innerHTML = avatarHTML(ME, 'avatar--xl');
      $('#acc-avatar-remove').hidden = !ME.avatar_url;
      $('#acc-name').value = ME.display_name;
      $('#acc-email').value = ME.email || '';
      $('#acc-username').textContent = ME.username;
      $('#acc-role').innerHTML = `<span class="badge badge--${ME.role === 'admin' ? 'primary' : ME.role === 'operator' ? 'info' : 'neutral'}">${esc(ME.role_label)}</span>`;
      $('#acc-last').textContent = ME.last_login_at ? `Son giriş: ${new Date(ME.last_login_at * 1000).toLocaleString('tr-TR')} · ${ME.last_login_ip || ''}` : '';
      $('#acc-pw-current-field').hidden = !ME.has_password;
      $('#acc-pw-sub').textContent = ME.has_password ? 'Şifrenizi değiştirdiğinizde diğer cihazlardaki oturumlar kapanır.' : 'Hesabınız yalnızca Google ile giriş yapıyor. İsterseniz bir şifre de belirleyebilirsiniz.';
      if (typeof checkEmailChange === 'function') checkEmailChange();
      this.render2fa();
    },
    render2fa() {
      const badge = $('#acc-2fa-badge');
      badge.className = 'badge ' + (ME.totp_enabled ? 'badge--success' : 'badge--warning');
      badge.textContent = ME.totp_enabled ? 'Açık' : 'Kapalı';
      const body = $('#acc-2fa-body');
      if (ME.totp_enabled) {
        const left = ME.recovery_codes_left ?? 0;
        body.innerHTML = `<div class="setting-row"><div><strong>Yedek kodlar</strong><p>${left} kullanılmamış yedek kod kaldı.${left <= 3 ? ' <span class="text-warn">Az kaldı; yenilemeniz önerilir.</span>' : ''}</p></div>
            <button class="btn btn--secondary btn--sm" id="tf-regen">${icon('refresh')}Yenile</button></div>
          <div class="setting-row"><div><strong>Kapat</strong><p>${ME.require_2fa ? 'Yönetici iki adımlı doğrulamayı zorunlu tuttuğu için kapatılamaz.' : 'Hesabınız yalnızca şifreyle korunur.'}</p></div>
            <button class="btn btn--danger-soft btn--sm" id="tf-disable"${ME.require_2fa ? ' disabled' : ''}>${icon('x')}Kapat</button></div>`;
        $('#tf-regen').addEventListener('click', async () => {
          const auth = await this.askIdentity('Yeni yedek kodlar oluşturulsun mu?', 'Eski yedek kodların hepsi geçersiz olur.');
          if (!auth) return;
          try {
            const r = await Api.post('me/totp/recovery', auth);
            ME.recovery_codes_left = r.recovery_codes.length;
            TwoFactor.showCodes(body, r.recovery_codes, () => this.render2fa());
          } catch (e) { fail(e); }
        });
        $('#tf-disable').addEventListener('click', async () => {
          const auth = await this.askIdentity('İki adımlı doğrulama kapatılsın mı?', 'Hesabınızın güvenliği azalır.');
          if (!auth) return;
          try {
            const r = await Api.post('me/totp/disable', auth);
            ME = r.user;
            toast('İki adımlı doğrulama kapatıldı.', { type: 'warning' });
            this.render2fa();
          } catch (e) { fail(e); }
        });
      } else {
        body.innerHTML = `<div class="setting-row"><div><strong>Hesabınızı koruyun</strong><p>Şifreniz ele geçirilse bile telefonunuz olmadan kimse giriş yapamaz.</p></div>
          <button class="btn btn--primary btn--sm" id="tf-setup">${icon('shield')}Kurulumu başlat</button></div>`;
        $('#tf-setup').addEventListener('click', () => TwoFactor.setup(body, () => { this.render2fa(); toast('İki adımlı doğrulama aktif.', { type: 'success' }); }));
      }
    },
    /** Password (or a TOTP code for Google-only accounts) before sensitive 2FA changes. */
    async askIdentity(title, message) {
      const field = ME.has_password
        ? { name: 'password', label: 'Şifreniz' }
        : { name: 'code', label: 'Uygulamadaki 6 haneli kod', mono: true };
      const v = await dialog({ title, message: esc(message), fields: [field], confirmText: 'Onayla', tone: 'danger', iconName: 'shield' });
      if (!v || !v[field.name]) return null;
      return v;
    },
  };

  $('#acc-avatar-upload').addEventListener('click', () => $('#acc-avatar-input').click());
  $('#acc-avatar-input').addEventListener('change', async e => {
    const file = e.target.files[0];
    e.target.value = '';
    if (!file) return;
    if (file.size > 5 * 1024 * 1024) return toast('Fotoğraf en fazla 5 MB olabilir.', { type: 'danger' });
    const fd = new FormData();
    fd.append('avatar', file);
    const btn = $('#acc-avatar-upload');
    await withLoading(btn, async () => {
      try {
        const r = await Api.upload('me/avatar', fd);
        ME = r.user;
        renderMe();
        Account.render();
        toast('Profil fotoğrafınız güncellendi.', { type: 'success' });
      } catch (err) { fail(err); }
    });
  });
  $('#acc-avatar-remove').addEventListener('click', async () => {
    try {
      const r = await Api.post('me/avatar/delete', {});
      ME = r.user;
      renderMe();
      Account.render();
    } catch (e) { fail(e); }
  });
  const accProfile = $('#acc-profile');
  bindFieldErrorReset(accProfile);
  const emailInput = $('#acc-email');
  const confirmWrap = $('#acc-profile-confirm-wrap');
  const confirmInput = $('#acc-profile-confirm');
  const confirmLabel = $('#acc-profile-confirm-label');
  function checkEmailChange() {
    if (!confirmWrap) return;
    const changing = emailInput && (emailInput.value.trim().toLowerCase() !== (ME?.email || '').toLowerCase());
    confirmWrap.hidden = !changing;
    if (confirmInput) {
      if (ME?.has_password) {
        confirmInput.type = 'password';
        confirmInput.name = 'current_password';
        if (confirmLabel) confirmLabel.textContent = 'Mevcut şifre (E-posta değişikliği için)';
      } else {
        confirmInput.type = 'text';
        confirmInput.name = 'code';
        if (confirmLabel) confirmLabel.textContent = '2FA Doğrulama Kodu (E-posta değişikliği için)';
      }
    }
  }
  if (emailInput) emailInput.addEventListener('input', checkEmailChange);
  accProfile.addEventListener('submit', async e => {
    e.preventDefault();
    clearFieldErrors(accProfile);
    await withLoading($('button[type=submit]', accProfile), async () => {
      try {
        const payload = { display_name: $('#acc-name').value, email: $('#acc-email').value };
        if (confirmInput && !confirmWrap.hidden && confirmInput.value) {
          if (ME?.has_password) {
            payload.current_password = confirmInput.value;
          } else {
            payload.code = confirmInput.value;
          }
        }
        const r = await Api.post('me/profile', payload);
        ME = r.user;
        renderMe();
        if (confirmInput) confirmInput.value = '';
        checkEmailChange();
        toast('Profil bilgileriniz kaydedildi.', { type: 'success' });
      } catch (err) { if (!showFieldError(accProfile, err)) fail(err); }
    });
  });
  const accPw = $('#acc-password');
  bindFieldErrorReset(accPw);
  bindPasswordMeter($('#acc-pw-new'), $('#acc-pw-meter'));
  accPw.addEventListener('submit', async e => {
    e.preventDefault();
    clearFieldErrors(accPw);
    const d = Object.fromEntries(new FormData(accPw));
    if (d.new_password !== d.new_password_confirm) return showFieldError(accPw, { field: 'new_password_confirm', message: 'Şifreler eşleşmiyor.' });
    await withLoading($('button[type=submit]', accPw), async () => {
      try {
        const r = await Api.post('me/password', d);
        ME = r.user;
        accPw.reset();
        bindPasswordMeter($('#acc-pw-new'), $('#acc-pw-meter'));
        Account.render();
        toast('Şifreniz değiştirildi. Diğer cihazlardaki oturumlar kapatıldı.', { type: 'success' });
      } catch (err) { if (!showFieldError(accPw, err)) fail(err); }
    });
  });

  /* =====================================================================
     Crashes & Syserr Radar & Watchdog
     ===================================================================== */
  const Crashes = {
    tab: 'radar',
    radarData: null,
    crashesData: null,
    lastGdbResult: null,

    async enter() {
      this.bindEvents();
      this.setTab(this.tab);
      await this.refresh();
    },

    bindEvents() {
      if (this._bound) return;
      this._bound = true;
      $$('#crashes-tabs button').forEach(b => b.addEventListener('click', () => this.setTab(b.dataset.ctab)));
      $('#btn-refresh-crashes')?.addEventListener('click', () => this.refresh());
      $('#btn-clear-all-syserr')?.addEventListener('click', () => this.clearAllSyserr());
      $('#watchdog-toggle')?.addEventListener('change', e => this.toggleWatchdog(e.target.checked));
      $('#btn-gdb-ai')?.addEventListener('click', () => this.askGdbAi());
      $('#btn-scan-crash-groups')?.addEventListener('click', () => this.scanCrashGroups());
    },

    setTab(tab) {
      this.tab = tab;
      $$('#crashes-tabs button').forEach(b => b.classList.toggle('is-active', b.dataset.ctab === tab));
      $('#pane-syserr-radar').hidden = tab !== 'radar';
      $('#pane-core-dumps').hidden = tab !== 'cores';
      $('#pane-watchdog').hidden = tab !== 'watchdog';
      if (tab === 'radar') this.loadRadar();
      if (tab === 'cores') this.loadCrashes();
      if (tab === 'watchdog') this.loadWatchdog();
    },

    async refresh() {
      if (this.tab === 'radar') await this.loadRadar();
      else if (this.tab === 'cores') await this.loadCrashes();
      else if (this.tab === 'watchdog') await this.loadWatchdog();
    },

    async loadRadar() {
      const body = $('#syserr-radar-body');
      body.innerHTML = '<tr><td colspan="6" class="muted ta-c">Syserr taranıyor…</td></tr>';
      try {
        const r = await Api.get('ops/syserr');
        this.radarData = r;
        const cores = Object.values(r.cores || {});
        const errCount = r.error_cores_count || 0;
        const navCount = $('#syserr-nav-count');
        if (navCount) {
          navCount.hidden = errCount === 0;
          navCount.textContent = String(errCount);
        }

        $('#syserr-summary-cards').innerHTML = `
          <div class="op-summary-card">
            <h3>Toplam Hata Boyutu</h3>
            <div class="val">${esc(r.total_size_fmt || '0 B')}</div>
            <div class="sub">${cores.length} çekirdek tarandı</div>
          </div>
          <div class="op-summary-card">
            <h3>Hata Veren Çekirdek</h3>
            <div class="val ${errCount > 0 ? 'text-warn' : ''}">${errCount}</div>
            <div class="sub">${errCount > 0 ? 'İnceleme önerilir' : 'Tüm çekirdekler temiz'}</div>
          </div>
          <div class="op-summary-card">
            <h3>Son Tarama</h3>
            <div class="val" style="font-size:16px;">${new Date((r.checked_at || Date.now() / 1000) * 1000).toLocaleTimeString()}</div>
            <div class="sub">Canlı dosya boyutu kontrolü</div>
          </div>
        `;

        if (!cores.length) {
          body.innerHTML = '<tr><td colspan="6" class="muted ta-c">Yapılandırılmış çekirdek bulunamadı.</td></tr>';
          return;
        }

        body.innerHTML = cores.map(c => {
          const hasErr = c.has_error;
          const previewText = c.preview && c.preview.length ? c.preview.join(' | ') : 'Hata kaydı yok';
          return `<tr>
            <td><strong>${esc(c.name)}</strong><br><small class="muted mono">${esc(c.path)}</small></td>
            <td><span class="badge ${hasErr ? 'badge--danger' : 'badge--success'}">${hasErr ? '⚠️ Hatalı' : 'Temiz'}</span></td>
            <td class="mono ${hasErr ? 'bold text-warn' : 'muted'}">${esc(c.size_fmt || '0 B')}</td>
            <td class="muted sm">${c.mtime ? new Date(c.mtime * 1000).toLocaleString('tr-TR') : '—'}</td>
            <td style="max-width:320px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;" title="${esc(previewText)}"><code class="sm">${esc(previewText)}</code></td>
            <td class="ta-r nowrap">
              <div class="table-actions">
                ${hasErr ? `<button class="btn btn--primary-soft btn--sm" data-ai-syserr="${esc(c.name)}" title="Yapay zeka ile hata analizi">${icon('zap')}<span>AI Teşhis</span></button>` : ''}
                <button class="btn btn--secondary btn--sm" data-view-syserr="${esc(c.name)}" title="Bu çekirdeğin loglarını aç">${icon('list')}<span>Loglar</span></button>
              </div>
            </td>
          </tr>`;
        }).join('');

        $$('[data-ai-syserr]', body).forEach(b => b.addEventListener('click', () => this.askSyserrAi(b.dataset.aiSyserr)));
        $$('[data-view-syserr]', body).forEach(b => b.addEventListener('click', () => { location.hash = 'logs'; }));
      } catch (e) {
        body.innerHTML = `<tr><td colspan="6" class="text-danger ta-c">${esc(e.message)}</td></tr>`;
      }
    },

    async askSyserrAi(coreName) {
      const c = this.radarData?.cores?.[coreName];
      if (!c) return;
      const logText = (c.preview || []).join('\n') || `Syserr for ${coreName} (size: ${c.size_fmt})`;
      dialog({
        title: `AI Teşhisi — ${coreName} Syserr`,
        body: `<div class="p-2"><p class="muted sm">Syserr log içeriği inceleniyor…</p><div id="syserr-ai-res" class="result result--info mt-2">Yapay zeka analiz ediyor…</div></div>`,
        ok: 'Kapat',
        wide: 'xl',
      });
      try {
        const r = await Api.post('ops/crashes/ai', { type: 'syserr', log: logText, extra: { core: coreName } });
        const resBox = $('#syserr-ai-res');
        if (resBox) {
          const unesc = s => (s == null ? '' : String(s))
            .replace(/&#039;/g, "'")
            .replace(/&#39;/g, "'")
            .replace(/&quot;/g, '"')
            .replace(/&lt;/g, '<')
            .replace(/&gt;/g, '>')
            .replace(/&amp;/g, '&');
          resBox.className = "mt-3";
          resBox.innerHTML = `
            <div class="ai-diag-card">
              <div class="ai-diag-section">
                <div class="ai-diag-section__title">
                  ${icon('alert-circle')} <span>Hata Özeti</span>
                  ${r.ai.confidence ? `<span class="badge badge--info ml-auto">Güven: ${esc(unesc(r.ai.confidence))}</span>` : ''}
                </div>
                <div class="ai-diag-section__body">${esc(unesc(r.ai.summary || ''))}</div>
                ${r.ai.file_hint ? `<div class="mt-2 sm"><strong>Kaynak / Dosya:</strong> <code style="padding:2px 8px;border-radius:4px;background:var(--surface-3);font-family:var(--mono);">${esc(unesc(r.ai.file_hint))}</code></div>` : ''}
              </div>
              <div class="ai-diag-section ai-diag-section--cause">
                <div class="ai-diag-section__title">
                  ${icon('activity')} <span>Kök Neden</span>
                </div>
                <div class="ai-diag-section__body">${esc(unesc(r.ai.cause || r.ai.explanation || 'Analiz tamamlandı.'))}</div>
              </div>
              <div class="ai-diag-section ai-diag-section--solution">
                <div class="ai-diag-section__title">
                  ${icon('check-circle')} <span>Önerilen Çözüm & Adımlar</span>
                </div>
                <div class="ai-diag-section__body">${esc(unesc(r.ai.solution || r.ai.suggestion || ''))}</div>
                ${r.ai.prevention ? `<div class="mt-3 pt-2" style="border-top:1px dashed var(--border);"><small class="muted"><strong>Önlem:</strong> ${esc(unesc(r.ai.prevention))}</small></div>` : ''}
              </div>
            </div>
          `;
          hydrateIcons();
        }
      } catch (e) {
        const resBox = $('#syserr-ai-res');
        if (resBox) resBox.innerHTML = `<span class="text-danger">AI Hatası: ${esc(e.message)}</span>`;
      }
    },

    async clearAllSyserr() {
      const ok = await dialog({
        title: 'Tüm Syserr Logları Temizlensin mi?',
        message: 'Tüm çekirdeklerdeki (auth, db, kanallar) <code>syserr.txt</code> ve hata logları sıfırlanacaktır. Bu işlem geri alınamaz.',
        confirmText: 'Evet, Tümünü Temizle',
        cancelText: 'Vazgeç',
        tone: 'danger',
        iconName: 'trash',
      });
      if (!ok) return;
      try {
        const r = await Api.post('ops/syserr/clear-all');
        const navCount = $('#syserr-nav-count');
        if (navCount) { navCount.hidden = true; navCount.textContent = '0'; }
        toast(`${r.cleared_count || 'Tüm'} log dosyası temizlendi.`, { type: 'success' });
        await this.loadRadar();
      } catch (e) { fail(e); }
    },

        async loadCrashGroups() {
      const body = $('#crash-groups-list-body');
      if (!body) return;
      try {
        const r = await Api.get('ops/crashes/groups');
        const groups = r.groups || [];
        if (!groups.length) {
          body.innerHTML = '<tr><td colspan="6" class="muted ta-c">Henüz gruplanmış çökme kaydı bulunmuyor.</td></tr>';
          return;
        }

        body.innerHTML = groups.map(g => {
          const firstSeenStr = g.first_seen ? new Date(g.first_seen * 1000).toLocaleString('tr-TR') : '—';
          const lastSeenStr = g.last_seen ? new Date(g.last_seen * 1000).toLocaleString('tr-TR') : '—';
          const cleanCmd = g.cleanup_suggestion || `rm -f /usr/game/cores/${g.service || 'game'}/*.core`;
          const shortSig = (g.signature || '').substring(0, 8);
          return `<tr>
            <td>
              <span class="badge badge--warning">${esc(g.service || 'game')}</span>
              <br><small class="mono muted" title="${esc(g.signature)}">${esc(shortSig)}…</small>
            </td>
            <td>
              <code class="sm" title="${esc(g.top_frame || '')}">${esc(g.top_frame || '—')}</code>
              ${g.signal_name ? `<br><small class="text-danger">${esc(g.signal_name)}</small>` : ''}
            </td>
            <td>
              <span class="badge ${g.count >= 3 ? 'badge--danger' : 'badge--info'}">${g.count} kez</span>
            </td>
            <td class="sm muted">
              <div>İlk: ${esc(firstSeenStr)}</div>
              <div>Son: ${esc(lastSeenStr)}</div>
            </td>
            <td>
              <select class="input input--sm crash-group-status-sel" data-sig="${esc(g.signature)}">
                <option value="open" ${g.status === 'open' ? 'selected' : ''}>Açık</option>
                <option value="incelendi" ${g.status === 'incelendi' ? 'selected' : ''}>İncelendi</option>
                <option value="kabul" ${g.status === 'kabul' ? 'selected' : ''}>Kabul Edildi</option>
              </select>
            </td>
            <td class="ta-r nowrap">
              <div class="table-actions">
                ${g.sample_output ? `<button class="btn btn--secondary btn--sm" data-view-sample="${esc(g.signature)}" title="Örnek Backtrace Çıktısı">${icon('file-text')}<span>Backtrace</span></button>` : ''}
                <button class="btn btn--secondary btn--sm" data-copy-clean="${esc(cleanCmd)}" title="Temizlik komutunu kopyala">${icon('copy')}<span>Temizlik Önerisi</span></button>
                ${can('logs.clear') ? `<button class="btn btn--danger-soft btn--sm" data-del-group="${esc(g.signature)}" title="Çökme grubu kaydını sil">${icon('trash')}<span>Sil</span></button>` : ''}
              </div>
            </td>
          </tr>`;
        }).join('');

        $$('.crash-group-status-sel', body).forEach(sel => {
          sel.addEventListener('change', async (e) => {
            const sig = e.target.dataset.sig;
            const newStatus = e.target.value;
            try {
              await Api.post('ops/crashes/group-status', { signature: sig, status: newStatus });
              toast('Çökme durumu güncellendi.', { type: 'success' });
            } catch (err) {
              fail(err);
            }
          });
        });

        $$('[data-copy-clean]', body).forEach(b => {
          b.addEventListener('click', () => {
            if (navigator.clipboard) {
              navigator.clipboard.writeText(b.dataset.copyClean);
            }
            toast('Temizlik komutu panoya kopyalandı:\n' + b.dataset.copyClean, { type: 'info' });
          });
        });

        $$('[data-view-sample]', body).forEach(b => {
          b.addEventListener('click', () => {
            const g = groups.find(x => x.signature === b.dataset.viewSample);
            if (!g) return;
            dialog({
              title: `Örnek Backtrace: ${g.service} (${(g.signature || '').substring(0, 8)})`,
              body: `<div class="p-2"><pre class="job-mini__log" style="max-height:400px;overflow:auto;">${esc(g.sample_output || 'Backtrace bulunamadı.')}</pre></div>`,
              ok: 'Kapat'
            });
          });
        });

        $$('[data-del-group]', body).forEach(b => {
          b.addEventListener('click', () => this.deleteCrashGroup(b.dataset.delGroup));
        });
      } catch (e) {
        body.innerHTML = `<tr><td colspan="6" class="text-danger ta-c">${esc(e.message)}</td></tr>`;
      }
    },

    async deleteCrashGroup(signature) {
      const ok = await dialog({
        title: 'Çökme Grubu Kaydı Silinsin mi?',
        message: 'Bu çökme grubu ve ilişkili geçmiş olay kayıtları panel veritabanından silinecektir.',
        confirmText: 'Evet, Sil',
        cancelText: 'Vazgeç',
        tone: 'danger',
        iconName: 'trash',
      });
      if (!ok) return;
      try {
        await Api.post('ops/crashes/group-delete', { signature });
        toast('Çökme grubu kaydı temizlendi.', { type: 'success' });
        await this.loadCrashGroups();
      } catch (e) {
        fail(e);
      }
    },

    async scanCrashGroups() {
      try {
        toast('Çökmeler taranıyor ve gruplanıyor…', { type: 'info' });
        const r = await Api.post('ops/crashes/group-scan');
        toast(`Tarama tamamlandı: ${r.scanned_count || 0} core analiz edildi, ${r.grouped_count || 0} grup güncellendi.`, { type: 'success' });
        await this.loadCrashGroups();
        await this.loadCrashes();
      } catch (e) {
        fail(e);
      }
    },

async loadCrashes() {
      this.loadCrashGroups();
      const body = $('#crashes-list-body');
      body.innerHTML = '<tr><td colspan="5" class="muted ta-c">Core dump dosyaları aranıyor…</td></tr>';
      try {
        const r = await Api.get('ops/crashes');
        this.crashesData = r;
        const list = r.crashes || [];
        if (!list.length) {
          body.innerHTML = '<tr><td colspan="5" class="muted ta-c">Sunucuda hiç core dump (çökme) dosyası bulunamadı. Tüm çekirdekler sağlıklı.</td></tr>';
          return;
        }
        body.innerHTML = list.map(c => `<tr>
          <td><strong class="text-danger">${esc(c.name)}</strong><br><small class="mono muted">${esc(c.path)}</small></td>
          <td><span class="badge badge--warning">${esc(c.bin ? c.bin.split('/').pop() : 'game')}</span></td>
          <td class="mono">${esc(c.size_fmt || '—')}</td>
          <td class="muted sm">${esc(c.time_fmt || '—')}</td>
          <td class="ta-r nowrap">
            <div class="table-actions">
              <button class="btn btn--primary btn--sm" data-gdb-file="${esc(c.path)}" title="GDB ile stacktrace analizi yap">${icon('activity')}<span>GDB Analizi</span></button>
              <button class="btn btn--danger-soft btn--sm" data-del-core="${esc(c.path)}" title="Core dosyasını sil">${icon('trash')}<span>Sil</span></button>
            </div>
          </td>
        </tr>`).join('');

        $$('[data-gdb-file]', body).forEach(b => b.addEventListener('click', () => this.analyzeGdb(b.dataset.gdbFile)));
        $$('[data-del-core]', body).forEach(b => b.addEventListener('click', () => this.deleteCore(b.dataset.delCore)));
      } catch (e) {
        body.innerHTML = `<tr><td colspan="5" class="text-danger ta-c">${esc(e.message)}</td></tr>`;
      }
    },

    async analyzeGdb(coreFile) {
      const card = $('#gdb-result-card');
      card.hidden = false;
      $('#gdb-title').textContent = `GDB Analizi: ${coreFile.split('/').pop()}`;
      $('#gdb-sub').textContent = 'Analiz ediliyor…';
      $('#gdb-ai-box').hidden = true;
      $('#gdb-output').textContent = 'GDB çalıştırılıyor (backtrace full)…';
      try {
        const r = await Api.post('ops/crashes/analyze', { file: coreFile });
        this.lastGdbResult = r;
        $('#gdb-sub').textContent = `Sinyal: ${r.signal || 'Bilinmiyor'} · En Üst Frame: ${r.top_frame || '—'}`;
        $('#gdb-output').textContent = r.output || 'GDB çıktısı yok.';
      } catch (e) {
        $('#gdb-output').textContent = 'GDB Analiz Hatası: ' + e.message;
      }
    },

    async askGdbAi() {
      if (!this.lastGdbResult) return;
      const aiBox = $('#gdb-ai-box');
      aiBox.hidden = false;
      aiBox.innerHTML = 'AI analiz ediyor… Lütfen bekleyin.';
      try {
        const r = await Api.post('ops/crashes/ai', { type: 'gdb_crash', log: this.lastGdbResult.output, extra: { signal: this.lastGdbResult.signal, top_frame: this.lastGdbResult.top_frame } });
        aiBox.innerHTML = `<strong>AI Teşhisi:</strong><p>${esc(r.ai.cause || r.ai.explanation || 'Analiz tamamlandı.')}</p><strong>Önerilen C++ Çözümü:</strong><p>${esc(r.ai.solution || r.ai.suggestion || '')}</p>`;
      } catch (e) {
        aiBox.innerHTML = `<span class="text-danger">AI Hatası: ${esc(e.message)}</span>`;
      }
    },

    async deleteCore(coreFile) {
      const fn = coreFile.split('/').pop();
      const ok = await dialog({
        title: 'Core Dump Dosyası Silinsin mi?',
        message: `<code>${esc(fn)}</code> çökme döküm dosyası kalıcı olarak sunucudan silinecektir.`,
        confirmText: 'Evet, Sil',
        cancelText: 'Vazgeç',
        tone: 'danger',
        iconName: 'trash',
      });
      if (!ok) return;
      try {
        await Api.post('ops/crashes/delete', { file: coreFile });
        toast('Core dosyası silindi.', { type: 'success' });
        await this.loadCrashes();
      } catch (e) { fail(e); }
    },

    async loadWatchdog() {
      try {
        const r = await Api.post('ops/watchdog/tick');
        const tog = $('#watchdog-toggle');
        if (tog) tog.checked = !!r.enabled;
        const box = $('#watchdog-live-status');
        if (box) {
          const w = r.worker || {};
          const wStatusText = w.is_healthy ? '<span class="badge badge--success">Çalışıyor</span>' : '<span class="badge badge--warn">Gecikmiş / Bekleniyor</span>';
          box.innerHTML = `
            <div class="result ${r.enabled ? 'result--success' : 'result--warn'}">
              <strong>Watchdog Durumu: ${r.enabled ? 'AKTİF (Self-Healing Devrede)' : 'DEVRE DIŞI'}</strong>
              <p class="sm mt-1">${r.restarted && r.restarted.length ? `Son kurtarılan servisler: ${r.restarted.join(', ')}` : 'Şu ana kadar beklenmedik çökme veya durma tespit edilmedi.'}</p>
              <div class="sm text-muted mt-2">Arka Plan Çalışanı (Worker): ${wStatusText} ${w.seconds_ago !== null && w.seconds_ago !== undefined ? `(${w.seconds_ago} sn önce)` : ''}</div>
            </div>
          `;
        }
      } catch (e) {
        try {
          const r = await Api.get('ops/watchdog');
          const tog = $('#watchdog-toggle');
          if (tog) tog.checked = !!r.enabled;
        } catch { /* ignore */ }
      }
    },

    async toggleWatchdog(enabled) {
      if (!enabled) {
        const ok = await dialog({
          title: 'Watchdog Kapatılsın mı?',
          message: 'Otomatik Watchdog kapatıldığında düşen veya çöken oyun kanalları otomatik olarak yeniden başlatılmaz.',
          confirmText: 'Evet, Kapat',
          cancelText: 'Vazgeç',
          tone: 'warning',
          iconName: 'alert',
        });
        if (!ok) {
          const tog = $('#watchdog-toggle');
          if (tog) tog.checked = true;
          return;
        }
      }
      try {
        await Api.post('ops/watchdog/toggle', { enabled });
        toast(`Watchdog ${enabled ? 'etkinleştirildi (Çöken çekirdekler otomatik yeniden başlatılacak)' : 'kapatıldı'}.`, { type: 'success' });
        await this.loadWatchdog();
      } catch (e) { fail(e); }
    },
  };

  /* =====================================================================
     Backups (Vault)
     ===================================================================== */
  const Backups = {
    async enter() {
      this.bindEvents();
      await this.load();
    },

    bindEvents() {
      if (this._bound) return;
      this._bound = true;
      $('#btn-refresh-backups')?.addEventListener('click', () => this.load());
      $('#btn-create-backup')?.addEventListener('click', () => this.createBackup());
    },

    async load() {
      const body = $('#backups-table-body');
      body.innerHTML = '<tr><td colspan="6" class="muted ta-c">Yedekler taranıyor…</td></tr>';
      try {
        const r = await Api.get('ops/backups');
        const list = r.backups || [];
        if (!list.length) {
          body.innerHTML = '<tr><td colspan="6" class="muted ta-c">Henüz yedek dosyası bulunamadı. "Yeni Yedek Al" butonunu kullanarak yedek oluşturabilirsiniz.</td></tr>';
          return;
        }
        body.innerHTML = list.map(b => {
          const kindLabel = b.kind === 'database' ? 'Veritabanı (DB)' : (b.kind === 'files' ? 'Oyun Dosyaları' : 'Panel / Sistem');
          const kindBadge = b.kind === 'database' ? 'badge--info' : 'badge--primary';
          return `<tr>
            <td><strong>${esc(b.name)}</strong></td>
            <td><span class="badge ${kindBadge}">${esc(kindLabel)}</span></td>
            <td><small class="mono muted">${esc(b.path)}</small></td>
            <td class="mono">${esc(b.size_fmt || '—')}</td>
            <td class="muted sm">${esc(b.time_fmt || '—')}</td>
            <td class="ta-r nowrap">
              <div class="table-actions">
                <a class="btn btn--secondary btn--sm" href="api/?r=files/download&path=${encodeURIComponent(b.path)}" download title="Bilgisayara İndir">${icon('download')}<span>İndir</span></a>
                <button class="btn btn--secondary btn--sm" data-pull-bak="${esc(b.path)}" title="Panel sunucusuna kopyala (oyun sunucusu dışına)">${icon('upload-cloud')}<span>Panele Kopyala</span></button>
                <button class="btn btn--ghost btn--sm" data-test-bak="${esc(b.path)}" title="Üretime dokunmadan geri yükleme denemesi">${icon('shield-check')}<span>Test Et</span></button>
                <button class="btn btn--primary-soft btn--sm" data-restore-bak="${esc(b.path)}" title="Geri Yükle">${icon('refresh')}<span>Geri Yükle</span></button>
                <button class="btn btn--danger-soft btn--sm" data-del-bak="${esc(b.path)}" title="Sil">${icon('trash')}<span>Sil</span></button>
              </div>
            </td>
          </tr>`;
        }).join('');

        $$('[data-restore-bak]', body).forEach(btn => btn.addEventListener('click', () => this.restoreBackup(btn.dataset.restoreBak)));
        $$('[data-del-bak]', body).forEach(btn => btn.addEventListener('click', () => this.deleteBackup(btn.dataset.delBak)));
        $$('[data-pull-bak]', body).forEach(btn => btn.addEventListener('click', () => this.pullBackup(btn.dataset.pullBak, btn)));
        $$('[data-test-bak]', body).forEach(btn => btn.addEventListener('click', () => this.testBackup(btn.dataset.testBak, btn)));
        this.loadOffsite();
      } catch (e) {
        body.innerHTML = `<tr><td colspan="6" class="text-danger ta-c">${esc(e.message)}</td></tr>`;
      }
    },

    async createBackup() {
      const choice = await dialog({
        title: 'Yeni Yedek Oluştur',
        message: 'Almak istediğiniz yedek kapsamını seçin:',
        confirmText: 'Yedeklemeyi Başlat',
        cancelText: 'Vazgeç',
        tone: 'primary',
        iconName: 'archive',
        fields: [{
          name: 'type',
          label: 'Yedek Türü',
          options: [
            { value: 'all', label: 'Tam Yedek (Veritabanı + Oyun + Ayarlar)' },
            { value: 'db', label: 'Sadece Veritabanı (MySQL / MariaDB)' },
            { value: 'files', label: 'Sadece Oyun Dosyaları (share / srv)' }
          ],
          value: 'all'
        }]
      });
      if (!choice || !choice.type) return;
      const type = choice.type;
      if (!type) return;
      const map = { '1': 'db', '2': 'files', '3': 'all', 'db': 'db', 'files': 'files', 'all': 'all' };
      const sel = map[type.trim().toLowerCase()] || 'db';
      toast('Yedekleme başlatıldı, lütfen bekleyin…', { type: 'info' });
      try {
        await Api.post('ops/backups/create', { type: sel });
        toast('Yedekleme başarıyla tamamlandı!', { type: 'success' });
        await this.load();
      } catch (e) { fail(e); }
    },

    async restoreBackup(path) {
      const fn = path.split('/').pop();
      const ok = await dialog({
        title: 'Yedek Geri Yüklensin mi?',
        message: `<strong>DİKKAT:</strong> <code>${esc(fn)}</code> yedeği geri yüklenecektir.<br>Mevcut sunucu verilerinin üzerine yazılabilir. Devam etmek istediğinize emin misiniz?`,
        confirmText: 'Evet, Geri Yükle',
        cancelText: 'Vazgeç',
        tone: 'danger',
        iconName: 'alert',
      });
      if (!ok) return;
      toast('Geri yükleme yapılıyor, lütfen bekleyin…', { type: 'info' });
      try {
        // Onay sunucuya da bildirilmek zorunda: aksi hâlde istek 422 ile geri döner.
        const r = await Api.post('ops/backups/restore', { path, confirm: true });
        if (r.success) {
          toast('Geri yükleme tamamlandı.', { type: 'success' });
        } else {
          // Sunucu işlemi yapmış ama komut hata döndürmüş olabilir: bunu başarı gibi göstermeyiz.
          showOutput('Geri yükleme başarısız', r.output || 'Sunucu bir çıktı döndürmedi.', {});
          toast('Geri yükleme başarısız oldu. Çıktıya bakın.', { type: 'danger', timeout: 12000 });
        }
      } catch (e) { fail(e); }
    },

    /* ---------- oyun sunucusu dışına kopya ---------- */

    /**
     * Yedeği panel sunucusuna indirir. Aynı makinede duran yedek, disk ölünce yedek değildir.
     */
    async pullBackup(path, btn) {
      await withLoading(btn, async () => {
        try {
          const r = await Api.post('ops/backups/pull', { path });
          toast(r.message + (r.pruned?.length ? `\nEski ${r.pruned.length} kopya silindi.` : ''), {
            type: 'success', title: 'Panel sunucusuna kopyalandı', timeout: 12000,
          });
          this.loadOffsite();
        } catch (e) { fail(e); }
      });
    },

    /**
     * Yedeğin gerçekten açılabildiğini üretime dokunmadan dener.
     */
    async testBackup(path, btn) {
      await withLoading(btn, async () => {
        try {
          const r = await Api.post('ops/backups/test-restore', { path });
          const d = r.details || {};
          const parts = [];
          if (d.sha256) parts.push(`SHA-256: ${d.sha256.valid ? 'doğrulandı' : 'UYUŞMUYOR'}`);
          if (d.is_sql) parts.push(`${d.tables_count || 0} tablo yüklendi (izole test veritabanı)`);
          else if (d.archive) parts.push(`arşiv listesi: ${d.archive.valid ? 'okunabilir' : 'BOZUK'}`);
          toast(parts.join(' · ') || 'Test tamamlandı.', {
            type: (d.sha256 && d.sha256.valid === false) || (d.archive && d.archive.valid === false) ? 'danger' : 'success',
            title: 'Yedek testi', timeout: 14000,
          });
        } catch (e) { fail(e); }
      });
    },

    /**
     * Panel sunucusunda tutulan kopyaları listeler.
     */
    async loadOffsite() {
      const box = $('#bk-offsite');
      if (!box) return;
      try {
        const r = await Api.get('ops/backups/offsite');
        const items = r.items || [];
        box.innerHTML = `
          <div class="card__head"><div><h2>Panel sunucusundaki kopyalar</h2>
            <p class="muted sm">Oyun sunucusu dışındaki kopyalar. En yeni ${r.keep} tanesi tutulur; eskiler otomatik silinir.
            Toplam: <strong>${esc(r.total_size_fmt)}</strong></p></div></div>
          ${items.length ? items.map(it => `<div class="b-art">
              <span class="b-art__icon">${icon('archive')}</span>
              <div class="b-art__main"><strong class="mono">${esc(it.name)}</strong>
                <small class="muted mono">${esc(it.source || '')}</small>
                <small class="muted">${esc(it.size_fmt)} · ${timeAgo(it.mtime)}${it.sha256 ? ' · SHA-256 doğrulandı' : ''}${it.by ? ' · ' + esc(it.by) : ''}</small></div>
              <div class="b-art__acts">
                <button class="btn btn--danger-soft btn--sm" data-offsite-del="${esc(it.name)}">${icon('trash')}Sil</button>
              </div>
            </div>`).join('')
            : `<div class="log__empty">Panel sunucusunda kopya yok. Bir yedeğin yanındaki “Panele Kopyala” ile buraya çekebilirsin.</div>`}`;
        hydrateIcons(box);
        $$('[data-offsite-del]', box).forEach(b => b.addEventListener('click', () => this.deleteOffsite(b.dataset.offsiteDel)));
      } catch (e) {
        box.innerHTML = `<div class="log__empty">${esc(e.message)}</div>`;
      }
    },

    async deleteOffsite(name) {
      const ok = await dialog({
        title: 'Kopya silinsin mi?', confirmText: 'Sil', tone: 'danger', iconName: 'trash',
        message: `<code class="code-block">${esc(name)}</code>Panel sunucusundaki bu kopya silinecek. Oyun sunucusundaki yedek dosyasına dokunulmaz.`,
      });
      if (!ok) return;
      try {
        await Api.post('ops/backups/offsite/delete', { name });
        toast('Kopya silindi.', { type: 'success' });
        this.loadOffsite();
      } catch (e) { fail(e); }
    },

    async deleteBackup(path) {
      const fn = path.split('/').pop();
      const ok = await dialog({
        title: 'Yedek Silinsin mi?',
        message: `<code>${esc(fn)}</code> yedek dosyası sunucudan kalıcı olarak silinecektir. Bu işlem geri alınamaz.`,
        confirmText: 'Evet, Sil',
        cancelText: 'Vazgeç',
        tone: 'danger',
        iconName: 'trash',
      });
      if (!ok) return;
      try {
        await Api.post('ops/backups/delete', { path });
        toast('Yedek silindi.', { type: 'success' });
        await this.load();
      } catch (e) { fail(e); }
    },
  };

  /* =====================================================================
     Quests (Pipeline & Fast QC + Multi-Language UTF-8 Editor)
     ===================================================================== */
  const Quests = {
    files: [],
    selectedFile: null,
    currentLang: 'quest',
    previewMode: false,

    async enter() {
      this.bindEvents();
      await this.loadList();
    },

    bindEvents() {
      if (this._bound) return;
      this._bound = true;
      $('#btn-refresh-quests')?.addEventListener('click', () => this.loadList());
      $('#btn-save-current-quest')?.addEventListener('click', () => this.saveCurrent());
      $('#btn-compile-current-quest')?.addEventListener('click', () => this.compileCurrent());
      $('#btn-editor-mode-toggle')?.addEventListener('click', () => this.togglePreview());
      $('#quest-search')?.addEventListener('input', e => this.filterList(e.target.value));

      // Tab key indent in textarea & live sync
      const ta = $('#quest-editor');
      ta?.addEventListener('keydown', e => {
        if (e.key === 'Tab') {
          e.preventDefault();
          const start = ta.selectionStart;
          const end = ta.selectionEnd;
          ta.value = ta.value.substring(0, start) + '\t' + ta.value.substring(end);
          ta.selectionStart = ta.selectionEnd = start + 1;
          if (this.previewMode) this.updateHighlight();
        }
      });
      ta?.addEventListener('input', () => {
        if (this.previewMode) this.updateHighlight();
      });
      ta?.addEventListener('scroll', () => {
        const p = $('#quest-syntax-preview');
        if (p) {
          p.scrollTop = ta.scrollTop;
          p.scrollLeft = ta.scrollLeft;
        }
      });
    },

    async loadList() {
      const tree = $('#quest-files-tree');
      tree.innerHTML = '<span class="muted sm">Questler taranıyor…</span>';
      try {
        const r = await Api.get('ops/quest/list');
        this.files = r.files || [];
        this.renderTree(this.files);
      } catch (e) {
        tree.innerHTML = `<span class="text-danger sm">${esc(e.message)}</span>`;
      }
    },

    renderTree(list) {
      const tree = $('#quest-files-tree');
      if (!list.length) {
        tree.innerHTML = '<span class="muted sm">Quest dosyası bulunamadı.</span>';
        return;
      }
      tree.innerHTML = list.map(f => {
        const isLua = f.name.endsWith('.lua');
        return `
          <div class="quest-tree-item ${this.selectedFile === f.file ? 'is-active' : ''}" data-qfile="${esc(f.file)}">
            <span style="display:flex; align-items:center; gap:6px;">
              ${icon(isLua ? 'code' : 'file')}
              <span>${esc(f.name)}</span>
            </span>
            <small class="muted">${esc(f.size_fmt || '')}</small>
          </div>
        `;
      }).join('');

      $$('[data-qfile]', tree).forEach(el => el.addEventListener('click', () => this.selectFile(el.dataset.qfile)));
    },

    filterList(q) {
      const term = q.trim().toLowerCase();
      if (!term) return this.renderTree(this.files);
      const filtered = this.files.filter(f => f.file.toLowerCase().includes(term));
      this.renderTree(filtered);
    },

    async selectFile(file) {
      this.selectedFile = file;
      $$('.quest-tree-item').forEach(el => el.classList.toggle('is-active', el.dataset.qfile === file));
      $('#current-quest-title').textContent = file;
      $('#quest-meta-info').textContent = 'Yükleniyor…';
      const ed = $('#quest-editor');
      ed.value = 'Dosya içeriği okunuyor…';
      ed.disabled = true;
      $('#btn-save-current-quest').disabled = true;
      $('#btn-compile-current-quest').disabled = true;

      try {
        const r = await Api.get('ops/quest/read', { file });
        ed.value = r.content || '';
        ed.disabled = false;
        this.currentLang = r.lang || (file.endsWith('.lua') ? 'lua' : 'quest');

        const langBadge = $('#quest-lang-badge');
        langBadge.hidden = false;
        langBadge.textContent = this.currentLang === 'lua' ? 'Lua Script (.lua)' : 'Metin2 Quest (.quest)';
        langBadge.className = 'badge ' + (this.currentLang === 'lua' ? 'badge--info' : 'badge--primary');

        const encBadge = $('#quest-enc-badge');
        encBadge.hidden = false;
        encBadge.textContent = (r.encoding || 'utf-8').toUpperCase() + ' (Türkçe Uyumlu)';

        $('#quest-meta-info').textContent = r.path || file;
        $('#btn-save-current-quest').disabled = false;
        $('#btn-compile-current-quest').disabled = false;

        if (this.previewMode) this.updateHighlight();
      } catch (e) {
        ed.value = 'Hata: ' + e.message;
      }
    },

    togglePreview() {
      this.previewMode = !this.previewMode;
      const preview = $('#quest-syntax-preview');
      const ta = $('#quest-editor');
      const btn = $('#btn-editor-mode-toggle');
      if (this.previewMode) {
        this.updateHighlight();
        preview.style.display = 'block';
        ta.style.opacity = '0.08';
        btn.classList.add('btn--primary');
        btn.classList.remove('btn--primary-soft');
      } else {
        preview.style.display = 'none';
        ta.style.opacity = '1';
        btn.classList.remove('btn--primary');
        btn.classList.add('btn--primary-soft');
      }
    },

    updateHighlight() {
      const code = $('#quest-editor')?.value || '';
      const preview = $('#quest-syntax-preview');
      if (preview) {
        preview.innerHTML = Syntax.highlight(code, this.currentLang);
      }
    },

    async saveCurrent() {
      if (!this.selectedFile) return;
      const content = $('#quest-editor').value;
      const btn = $('#btn-save-current-quest');
      await withLoading(btn, async () => {
        try {
          await Api.post('ops/quest/save', { file: this.selectedFile, content });
          toast(`${this.selectedFile} UTF-8 Türkçe karakterleriyle başarıyla kaydedildi!`, { type: 'success' });
          if (this.previewMode) this.updateHighlight();
        } catch (e) { fail(e); }
      });
    },

    async compileCurrent() {
      if (!this.selectedFile) return;
      const qcOut = $('#quest-qc-output');
      const ind = $('#qc-status-indicator');
      qcOut.textContent = `qc ${this.selectedFile} çalıştırılıyor…`;
      qcOut.style.color = '';
      ind.className = 'badge is-busy';
      ind.textContent = 'Derleniyor…';

      // Auto save before compile
      try {
        await Api.post('ops/quest/save', { file: this.selectedFile, content: $('#quest-editor').value });
      } catch (e) { /* ignore */ }

      try {
        const r = await Api.post('ops/quest/compile', { file: this.selectedFile });
        qcOut.textContent = r.output || (r.success ? 'Derleme başarıyla tamamlandı (0 hata).' : 'Hata oluştu.');
        if (r.success) {
          qcOut.style.color = '#22c55e';
          ind.className = 'badge badge--success';
          ind.textContent = 'Başarılı';
          toast(`${this.selectedFile} başarıyla derlendi!`, { type: 'success' });
        } else {
          qcOut.style.color = '#ef4444';
          ind.className = 'badge badge--danger';
          ind.textContent = 'Hata Var';
          toast(`${this.selectedFile} derlenirken hata oluştu!`, { type: 'error' });
        }
      } catch (e) {
        qcOut.textContent = 'QC Çalıştırma Hatası: ' + e.message;
        qcOut.style.color = '#ef4444';
        ind.className = 'badge badge--danger';
        ind.textContent = 'Hata';
      }
    },
  };

  /* =====================================================================
     Performance & Memory Leak Radar
     ===================================================================== */
  const Perf = {
    async enter() {
      this.bindEvents();
      await this.load();
    },

    bindEvents() {
      if (this._bound) return;
      this._bound = true;
      $('#btn-refresh-perf')?.addEventListener('click', () => { this.load(); this.loadDiskHealth(); });
      $('#btn-refresh-disk-health')?.addEventListener('click', () => this.loadDiskHealth());
      $('#btn-sample-now')?.addEventListener('click', async () => {
        try {
          toast('Kaynak örneklemesi alınıyor…', { type: 'info' });
          const res = await Api.post('ops/resources/sample-now');
          toast(`${res.sampled_cores || 0} çekirdek örneklendi.`, { type: 'success' });
          await this.loadTrends();
        } catch (e) { fail(e); }
      });
    },

    async load() {
      const body = $('#perf-table-body');
      body.innerHTML = '<tr><td colspan="8" class="muted ta-c">Performans verileri alınıyor…</td></tr>';
      try {
        const r = await Api.get('ops/perf');
        const cores = r.cores || [];
        const totalMem = r.total_core_mem_mb || 0;
        const leaks = cores.filter(c => c.leak_suspect);

        $('#perf-summary-cards').innerHTML = `
          <div class="op-summary-card">
            <h3>Çekirdeklerin Toplam RAM'i</h3>
            <div class="val">${totalMem} MB</div>
            <div class="sub">${cores.length} çekirdek izleniyor</div>
          </div>
          <div class="op-summary-card">
            <h3>Oyun Bağlantıları</h3>
            <div class="val">${r.connections ?? 0}</div>
            <div class="sub">Aktif TCP socket bağlantısı</div>
          </div>
          <div class="op-summary-card">
            <h3>Bellek Sızıntısı Durumu</h3>
            <div class="val ${leaks.length ? 'text-warn' : ''}">${leaks.length ? `⚠️ ${leaks.length} Çekirdek` : 'Temiz (0)'}</div>
            <div class="sub">${leaks.length ? '> 1.2 GB RAM aşımı tespit edildi' : 'Tüm çekirdekler normal sınırda'}</div>
          </div>
        `;

        if (!cores.length) {
          body.innerHTML = '<tr><td colspan="8" class="muted ta-c">Servis bulunamadı.</td></tr>';
          return;
        }

        const stMap = {
          running: ['success', 'is-online', 'Çalışıyor'],
          stopped: ['danger', 'is-offline', 'Durdu'],
          unknown: ['warning', '', 'Belirsiz'],
          loading: ['', 'is-busy', 'Kontrol ediliyor'],
        };

        body.innerHTML = cores.map(c => {
          const [stTone, stDot, stLabel] = stMap[c.status] || ['danger', 'is-offline', 'Durdu'];
          return `<tr>
            <td><strong>${esc(c.name)}</strong></td>
            <td><span class="badge badge--${stTone}"><span class="status-dot ${stDot}"></span>${stLabel}</span></td>
            <td class="mono">${c.port || '—'}</td>
            <td class="mono muted">${c.pid || '—'}</td>
            <td class="mono bold ${c.leak_suspect ? 'text-danger' : ''}">${c.mem_mb ? c.mem_mb + ' MB' : '—'}</td>
            <td class="mono">${c.cpu !== null ? c.cpu + '%' : '—'}</td>
            <td class="muted sm">${c.uptime ? fmtDuration(c.uptime) : '—'}</td>
            <td>${c.leak_suspect ? '<span class="badge badge--danger">⚠️ Sızıntı Riski</span>' : '<span class="badge badge--success">Normal</span>'}</td>
          </tr>`;
        }).join('');
      } catch (e) {
        body.innerHTML = `<tr><td colspan="8" class="text-danger ta-c">${esc(e.message)}</td></tr>`;
      }
    },

    async loadTrends() {
      const tbody = $('#perf-trends-body');
      if (!tbody) return;
      try {
        const res = await Api.get('ops/resources/trends');
        const trends = res.trends || {};
        const entries = Object.entries(trends);
        if (!entries.length) {
          tbody.innerHTML = '<tr><td colspan="7" class="muted ta-c">Henüz yeterli örnekleme verisi toplanmadı (En az 2 örnek gerekli).</td></tr>';
          return;
        }
        tbody.innerHTML = entries.map(([core, t]) => {
          const hasLeak = t.has_leak;
          const slope = t.slope_mb_per_hour !== undefined ? (t.slope_mb_per_hour > 0 ? '+' : '') + t.slope_mb_per_hour + ' MB/saat' : '—';
          const growth = t.total_growth_mb !== undefined ? (t.total_growth_mb > 0 ? '+' : '') + t.total_growth_mb + ' MB' : '—';
          const restarts = t.restart_count ?? 0;
          const deployDiff = t.deploy_diff_mb !== undefined ? (t.deploy_diff_mb > 0 ? '+' : '') + t.deploy_diff_mb + ' MB' : '—';
          const leakBadge = hasLeak ? '<span class="badge badge--danger">⚠️ Sızıntı Var</span>' : '<span class="badge badge--success">Normal</span>';
          return `<tr>
            <td><strong>${esc(core)}</strong></td>
            <td class="mono">${esc(t.current_rss_mb ? t.current_rss_mb + ' MB' : '—')}</td>
            <td class="mono ${hasLeak ? 'bold text-danger' : ''}">${esc(slope)}</td>
            <td class="mono">${esc(growth)}</td>
            <td class="muted">${restarts}</td>
            <td class="mono">${esc(deployDiff)}</td>
            <td>${leakBadge}</td>
          </tr>`;
        }).join('');
      } catch (e) {
        tbody.innerHTML = `<tr><td colspan="7" class="text-danger ta-c">Eğilim analizi alınamadı: ${esc(e.message)}</td></tr>`;
      }
    },

    async loadDiskHealth() {
      const tbody = $('#disk-health-table-body');
      const cards = $('#disk-health-summary-cards');
      const suggBox = $('#disk-health-suggestion-box');
      if (!tbody) return;
      try {
        const d = await Api.get('ops/disk-health');
        if (cards) {
          const zfsText = d.has_zfs ? (d.pool_status?.healthy ? 'Sağlıklı' : 'Bozulmuş (Degraded)') : 'Mevcut Değil (UFS/ext4)';
          const zfsCls = d.has_zfs ? (d.pool_status?.healthy ? 'text-success' : 'text-danger') : 'muted';
          const smartText = d.smart?.summary || (d.smart?.passed ? 'Geçti' : 'Bilinmiyor');
          cards.innerHTML = `
            <div class="card p-3">
              <span class="muted sm">ZFS Havuz Durumu</span>
              <strong class="d-block mt-1 ${zfsCls}">${esc(zfsText)}</strong>
            </div>
            <div class="card p-3">
              <span class="muted sm">SMART Donanım Durumu</span>
              <strong class="d-block mt-1 ${d.smart?.passed ? 'text-success' : 'text-warn'}">${esc(smartText)}</strong>
            </div>
            <div class="card p-3">
              <span class="muted sm">Son Snapshot Yaşı</span>
              <strong class="d-block mt-1">${d.latest_snapshot_age_days !== null ? d.latest_snapshot_age_days + ' Gün Önce' : 'Yok'}</strong>
            </div>
          `;
        }
        if (suggBox && d.snapshot_suggestion) {
          suggBox.innerHTML = `
            <div class="notice notice--info mb-0">
              <strong>Önerilen Yedekleme / Snapshot Komutu:</strong>
              <pre class="mt-1" style="background:var(--surface);padding:8px;border-radius:6px;overflow-x:auto;"><code>${esc(d.snapshot_suggestion)}</code></pre>
            </div>
          `;
        } else if (suggBox) {
          suggBox.innerHTML = '';
        }
        const fsList = d.filesystems || [];
        if (!fsList.length) {
          tbody.innerHTML = '<tr><td colspan="7" class="muted ta-c">Dosya sistemi verisi bulunamadı.</td></tr>';
          return;
        }
        tbody.innerHTML = fsList.map(fs => {
          const cap = fs.capacity_pct ?? fs.cap_pct ?? 0;
          const warn = fs.warn_status === 'critical' || fs.warn_status === 'warning' || cap >= 85;
          const badge = warn ? `<span class="badge badge--danger">%${cap} Dolu</span>` : `<span class="badge badge--success">%${cap}</span>`;
          const fmtKb = kb => {
            if (!kb) return '—';
            if (kb >= 1024 * 1024 * 1024) return (kb / (1024 * 1024 * 1024)).toFixed(1) + ' TB';
            if (kb >= 1024 * 1024) return (kb / (1024 * 1024)).toFixed(1) + ' GB';
            if (kb >= 1024) return (kb / 1024).toFixed(0) + ' MB';
            return kb + ' KB';
          };
          const totalStr = fs.total_fmt || fmtKb(fs.total_kb);
          const usedStr = fs.used_fmt || fmtKb(fs.used_kb);
          const availStr = fs.avail_fmt || fmtKb(fs.avail_kb);
          return `<tr>
            <td><strong>${esc(fs.mount)}</strong><br><small class="muted mono">${esc(fs.filesystem)}</small></td>
            <td><span class="badge badge--secondary">${esc(fs.type || 'disk')}</span></td>
            <td class="mono">${esc(totalStr)}</td>
            <td class="mono">${esc(usedStr)}</td>
            <td class="mono">${esc(availStr)}</td>
            <td>${badge}</td>
            <td><span class="badge ${warn ? 'badge--danger' : 'badge--success'}">${warn ? 'Kapasite Uyarısı' : 'Sağlıklı'}</span></td>
          </tr>`;
        }).join('');
      } catch (e) {
        tbody.innerHTML = `<tr><td colspan="7" class="text-danger ta-c">Disk verileri alınamadı: ${esc(e.message)}</td></tr>`;
      }
    },
  };

  /* =====================================================================
     Diff (File Difference Viewer)
     ===================================================================== */
  const Diff = {
    async enter() {
      this.bindEvents();
    },

    bindEvents() {
      if (this._bound) return;
      this._bound = true;
      $('#btn-run-diff')?.addEventListener('click', () => this.run());
    },

    async run() {
      const file1 = $('#diff-file1').value.trim();
      const file2 = $('#diff-file2').value.trim();
      if (!file1) return alert('Lütfen karşılaştırılacak en az bir dosya yolu girin.');

      const card = $('#diff-result-card');
      const box = $('#diff-output-container');
      const statsBox = $('#diff-stats-box');
      card.hidden = false;
      box.innerHTML = '<p class="p-3 muted">Diff çalıştırılıyor…</p>';
      statsBox.innerHTML = '';

      try {
        const r = await Api.post('ops/diff', { file1, file2 });
        statsBox.innerHTML = `
          <div style="display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:8px;">
            <div>
              <strong>${esc(r.file1)}</strong> &lt;---&gt; <strong>${esc(r.file2)}</strong>
            </div>
            <div class="table-actions">
              <span class="badge badge--success">+${r.added} satır eklendi</span>
              <span class="badge badge--danger">-${r.removed} satır silindi</span>
            </div>
          </div>
        `;
        if (!r.lines || !r.lines.length) {
          box.innerHTML = '<p class="p-3 muted">İki dosya arasında hiçbir fark bulunamadı (birebir aynı).</p>';
          return;
        }
        box.innerHTML = r.lines.map(l => {
          const cls = l.type === 'add' ? 'diff-line--add' : l.type === 'del' ? 'diff-line--del' : l.type === 'hunk' ? 'diff-line--hunk' : l.type === 'header' ? 'diff-line--header' : '';
          const prefix = l.type === 'add' ? '+ ' : l.type === 'del' ? '- ' : '  ';
          return `<div class="diff-line ${cls}">${prefix}${esc(l.text)}</div>`;
        }).join('');
      } catch (e) {
        box.innerHTML = `<p class="p-3 text-danger">Diff Hatası: ${esc(e.message)}</p>`;
      }
    },
  };

  /* =====================================================================
     Proto Denetimi (item_proto / mob_proto yapı kontrolü + tek alan düzeltme)
     ===================================================================== */
  const ProtoView = {
    TYPES: {
      columns: 'Sütun sayısı', vnum: 'Geçersiz vnum', duplicate: 'Tekrar / çakışma',
      missing_name: 'İsmi yok', orphan_name: 'Yetim isim',
    },
    found: null,

    enter() {
      if (this._bound) return;
      this._bound = true;
      $('#btn-proto-check').addEventListener('click', () => this.check());
      $('#proto-kind').addEventListener('change', () => {
        $('#proto-check-box').innerHTML = '<p class="muted sm">Dosyayı taramak için “Denetle”ye basın.</p>';
        $('#proto-results').innerHTML = '';
      });
      $('#proto-find-form').addEventListener('submit', e => { e.preventDefault(); this.find(); });
      $('#proto-results').addEventListener('click', e => {
        const btn = e.target.closest('[data-proto-save]');
        if (btn) this.save(btn);
      });
      $('#proto-check-box').addEventListener('click', e => {
        const btn = e.target.closest('[data-proto-fix]');
        if (btn && this.issues[Number(btn.dataset.protoFix)]) this.openFix(this.issues[Number(btn.dataset.protoFix)]);
      });
    },
    issues: [],

    kind: () => $('#proto-kind').value,

    async check() {
      const box = $('#proto-check-box');
      this.issues = [];
      box.innerHTML = '<p class="muted sm">Dosya okunuyor ve denetleniyor…</p>';
      try {
        const r = await Api.get('proto/check', { kind: this.kind() });
        this.issues = r.issues;
        const total = Object.values(r.counts).reduce((a, b) => a + b, 0);
        const chips = Object.entries(r.counts).map(([t, n]) =>
          `<span class="badge ${t === 'missing_name' || t === 'orphan_name' ? 'badge--warning' : 'badge--danger'}">${esc(this.TYPES[t] || t)}: ${n}</span>`).join(' ');
        const head = `<p><strong>${esc(r.path)}</strong> · ${r.rows} satır · ${r.columns} sütun${r.names_path ? '' : ' · <span class="text-warn">isim dosyası bulunamadı, isim kontrolü atlandı</span>'}</p>`;
        if (!total) {
          box.innerHTML = head + '<p class="text-success">Yapı hatası bulunmadı.</p>';
          return;
        }
        const canFix = can('files.write');
        box.innerHTML = head + `<p>${chips}</p>` + (r.truncated ? `<p class="muted sm">İlk ${r.issues.length} sorun gösteriliyor.</p>` : '') +
          (canFix ? '<p class="muted sm">“Düzelt” satırı açar, ne yapılacağını seçersiniz; kaydetmeden önce önce/sonra önizlemesi gösterilir.</p>' : '') +
          `<div style="max-height:360px; overflow:auto;"><table class="table"><thead><tr><th>Satır</th><th>vnum</th><th>Tür</th><th>Açıklama</th>${canFix ? '<th></th>' : ''}</tr></thead><tbody>${
            r.issues.map((i, n) => `<tr><td class="mono">${i.line}</td><td class="mono">${esc(i.vnum)}</td><td>${esc(this.TYPES[i.type] || i.type)}</td><td>${esc(i.msg)}</td>${
              canFix ? `<td>${this.FIXABLE.includes(i.type) ? `<button class="btn btn--secondary btn--sm" type="button" data-proto-fix="${n}"><i data-i="edit"></i><span>Düzelt</span></button>` : ''}</td>` : ''}</tr>`).join('')
          }</tbody></table></div>`;
        if (typeof hydrateIcons === 'function') hydrateIcons(box);
      } catch (e) {
        box.innerHTML = `<p class="text-danger">${esc(e.message)}</p>`;
      }
    },

    async find() {
      const q = $('#proto-q').value.trim();
      const box = $('#proto-results');
      if (!q) return;
      box.innerHTML = '<p class="muted sm">Aranıyor…</p>';
      try {
        const r = await Api.get('proto/find', { kind: this.kind(), q });
        this.found = r;
        if (!r.rows.length) { box.innerHTML = '<p class="muted sm">Eşleşme yok.</p>'; return; }
        const canWrite = can('files.write');
        box.innerHTML = `<p class="muted sm">${r.rows.length} satır · kodlama: ${esc(r.encoding)}${r.rows.length >= 50 ? ' · ilk 50 sonuç' : ''}</p>` +
          r.rows.map((row, ri) => `
            <details class="mb-3"${r.rows.length === 1 ? ' open' : ''}>
              <summary><strong class="mono">${esc(row.f[0])}</strong> ${esc(row.f[1] || '')} <span class="muted sm">· satır ${row.line}</span></summary>
              <table class="table"><tbody>${row.f.map((v, ci) => `
                <tr><td class="muted sm mono">${esc(r.header?.[ci] ?? '#' + ci)}</td>
                <td>${ci === 0 || !canWrite ? `<span class="mono">${esc(v)}</span>` : `<input class="input input--sm mono" value="${esc(v)}" data-row="${ri}" data-col="${ci}" aria-label="${esc(r.header?.[ci] ?? 'Sütun ' + ci)}">`}</td>
                <td>${ci === 0 || !canWrite ? '' : `<button class="btn btn--secondary btn--sm" type="button" data-proto-save="${ri}:${ci}">Kaydet</button>`}</td></tr>`).join('')}
              </tbody></table>
            </details>`).join('');
      } catch (e) {
        box.innerHTML = `<p class="text-danger">${esc(e.message)}</p>`;
      }
    },

    async save(btn) {
      const [ri, ci] = btn.dataset.protoSave.split(':').map(Number);
      const row = this.found.rows[ri];
      const input = $(`#proto-results input[data-row="${ri}"][data-col="${ci}"]`);
      const old = row.f[ci];
      const value = input.value;
      if (value === old) { toast('Değer değişmedi.'); return; }
      const col = this.found.header?.[ci] ?? '#' + ci;
      const ok = await dialog({
        title: `vnum ${row.f[0]} · ${col}`,
        message: `<code>${esc(old)}</code> → <code>${esc(value)}</code><br>Dosyanın yanına <code>.m2panel.bak</code> yedeği alınır. Değişiklik db yeniden başlatılınca devreye girer; client tarafındaki proto ayrıca güncellenmelidir.`,
        confirmText: 'Kaydet', tone: 'primary', iconName: 'save',
      });
      if (!ok) return;
      btn.disabled = true;
      try {
        await Api.post('proto/save', { kind: this.found.kind, vnum: row.f[0], col: ci, old, value });
        row.f[ci] = value;
        toast('Kaydedildi. db yeniden başlatılınca devreye girer.', { type: 'success' });
      } catch (e) { fail(e); } finally { btn.disabled = false; }
    },

    /* ---------- Hataları düzelt: plan → seçim → önizleme → uygula ---------- */
    FIXABLE: ['columns', 'vnum', 'duplicate', 'orphan_name', 'missing_name'],

    modal(title) {
      const ov = document.createElement('div');
      ov.className = 'modal-overlay';
      ov.innerHTML = `<div class="modal modal--xl" role="dialog" aria-modal="true" aria-labelledby="pf-title">
        <div class="modal__body"><h3 class="modal__title" id="pf-title">${esc(title)}</h3><div data-pf-body><p class="muted sm">Yükleniyor…</p></div></div>
        <div class="modal__foot" data-pf-foot><button class="btn btn--secondary" type="button" data-pf="close">Kapat</button></div>
      </div>`;
      document.body.appendChild(ov);
      void ov.offsetWidth;
      ov.classList.add('is-open');
      const onKey = e => { if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(); } };
      const close = () => {
        document.removeEventListener('keydown', onKey, true);
        ov.classList.remove('is-open');
        setTimeout(() => ov.remove(), 180);
      };
      document.addEventListener('keydown', onKey, true);
      ov.addEventListener('mousedown', e => { if (e.target === ov) close(); });
      ov.addEventListener('click', e => { if (e.target.closest('[data-pf="close"]')) close(); });
      return { el: ov, body: ov.querySelector('[data-pf-body]'), foot: ov.querySelector('[data-pf-foot]'), close };
    },

    colName(plan, i) { return plan.header?.[i] ?? `#${i}`; },

    async openFix(issue) {
      const m = this.modal(`Satır ${issue.line} · vnum ${issue.vnum} · ${this.TYPES[issue.type] || issue.type}`);
      let plan;
      try {
        plan = await Api.get('proto/fix-plan', { kind: this.kind(), line: issue.line, type: issue.type });
      } catch (e) {
        m.body.innerHTML = `<p class="text-danger">${esc(e.message)}</p>`;
        return;
      }
      const ctx = { m, plan, issue };
      this.renderChoice(ctx);
    },

    renderChoice(ctx) {
      const { m, plan } = ctx;
      const view = { columns: 'fixColumns', duplicate: 'fixDuplicate', vnum: 'fixVnum', orphan_name: 'fixOrphan', missing_name: 'fixMissing' }[plan.type];
      m.body.innerHTML = `<p class="modal__text">${esc(ctx.issue.msg)}</p>${this[view](plan)}<div data-pf-err class="text-danger sm" role="alert"></div>`;
      m.foot.innerHTML = `<button class="btn btn--secondary" type="button" data-pf="close">Vazgeç</button>
        <button class="btn btn--primary" type="button" data-pf-next>Önizle</button>`;
      m.foot.querySelector('[data-pf-next]').addEventListener('click', () => this.preview(ctx));
      if (plan.type === 'columns') this.bindColumns(m.el, plan);
    },

    /* Fazla/eksik sütun: hangi sütun olduğu seçilir; öneri varsa işaretlenir, belirsizse seçim kullanıcıda. */
    fixColumns(plan) {
      const row = plan.rows[0];
      const ref = plan.reference;
      const extra = row.f.length - plan.cols;
      if (Math.abs(extra) !== 1) {
        return `<p class="text-warn">Satırda ${row.f.length} sütun var, başlıkta ${plan.cols}. ${Math.abs(extra)} sütunluk fark tek adımda güvenle düzeltilemiyor: önce birini düzeltip yeniden denetleyin ya da satırı aramadan elle düzenleyin.</p>` +
          this.rowTable(plan, [['Bu satır', row.f], ...(ref ? [[`Örnek (satır ${ref.line})`, ref.f]] : [])], extra > 0 ? 'drop' : 'insert');
      }
      const note = plan.best === null
        ? '<p class="text-warn sm">Hangi sütunun fazla/eksik olduğu kesin değil; lütfen siz seçin.</p>'
        : `<p class="muted sm">Örnek satıra en çok uyan seçim işaretlendi (<strong>${esc(extra > 0 ? '#' + plan.best + ' silinsin' : '#' + plan.best + ' konumuna eklensin')}</strong>). Değiştirebilirsiniz; önizlemede kontrol edin.</p>`;
      const sim = plan.similar.length ? `
        <details class="mb-3" data-pf-similar><summary>Aynı sütun sayısında <strong>${plan.similar.length}</strong> satır daha var. Seçtiğiniz düzeltmeyi bunlara da uygula</summary>
          <p class="sm" style="margin:8px 0; display:flex; gap:8px; flex-wrap:wrap;">
            <button class="btn btn--secondary btn--sm" type="button" data-pf-sim="match">Önerisi aynı olanları seç</button>
            <button class="btn btn--secondary btn--sm" type="button" data-pf-sim="all">Hepsini seç</button>
            <button class="btn btn--secondary btn--sm" type="button" data-pf-sim="none">Temizle</button></p>
          <div style="max-height:220px; overflow:auto;"><table class="table"><tbody>${plan.similar.map((s, i) => `
            <tr><td><input type="checkbox" class="check" data-pf-simrow="${i}" aria-label="Satır ${s.line}"></td>
            <td class="mono">${s.line}</td><td class="mono">${esc(s.f[0])}</td><td>${esc(s.f[1] || '')}</td>
            <td class="muted sm">${s.best === null ? 'öneri yok' : 'öneri: #' + s.best + ' ' + esc(this.colName(plan, s.best))}</td></tr>`).join('')}
          </tbody></table></div>
        </details>` : '';
      return note + this.rowTable(plan, [['Bu satır', row.f], ...(ref ? [[`Örnek (satır ${ref.line})`, ref.f]] : [])], extra > 0 ? 'drop' : 'insert') + sim;
    },

    /* Satırı sütun sütun gösterir; mode: drop (silinecek sütun seçimi) / insert (eklenecek konum + değer). */
    rowTable(plan, cols, mode) {
      const row = cols[0][1];
      const ref = cols[1]?.[1] || [];
      const n = Math.max(row.length, ref.length) + (mode === 'insert' ? 1 : 0);
      const pick = (i) => {
        if (mode === 'drop' && i >= 1 && i < row.length) {
          return `<label class="sm" style="white-space:nowrap;"><input type="radio" name="pf-col" value="${i}"${plan.best === i ? ' checked' : ''}> sil${plan.best === i ? ' <span class="badge badge--info">önerilen</span>' : ''}</label>`;
        }
        if (mode === 'insert' && i >= 1 && i <= row.length) {
          return `<label class="sm" style="white-space:nowrap;"><input type="radio" name="pf-col" value="${i}"${plan.best === i ? ' checked' : ''}> önüne ekle${plan.best === i ? ' <span class="badge badge--info">önerilen</span>' : ''}</label>`;
        }
        return '';
      };
      const def = v => (v === undefined || v === '' || !isNaN(Number(v))) ? '0' : v;
      return `${mode === 'insert' ? `<div class="field" style="margin-bottom:10px;"><label class="label" for="pf-value">Eklenecek değer</label>
          <input class="input mono" id="pf-value" value="${esc(def(ref[plan.best ?? 1]))}" autocomplete="off" spellcheck="false">
          <span class="hint">Seçtiğiniz konuma bu değer yeni bir sütun olarak eklenir; sağdaki alanlar bir sütun kayar.</span></div>` : ''}
        <div style="max-height:340px; overflow:auto;"><table class="table"><thead><tr><th>#</th><th>Başlık</th>${cols.map(c => `<th>${esc(c[0])}</th>`).join('')}<th></th></tr></thead><tbody>${
          Array.from({ length: n }, (_, i) => `<tr><td class="mono muted sm">${i}</td><td class="mono sm">${esc(plan.header?.[i] ?? '—')}</td>${
            cols.map(c => `<td class="mono">${i < c[1].length ? esc(c[1][i]) : '<span class="muted">—</span>'}</td>`).join('')}<td>${pick(i)}</td></tr>`).join('')
        }</tbody></table></div>`;
    },

    bindColumns(el, plan) {
      const boxes = () => [...el.querySelectorAll('[data-pf-simrow]')];
      const chosen = () => Number(el.querySelector('input[name="pf-col"]:checked')?.value || 0);
      el.querySelectorAll('[data-pf-sim]').forEach(b => b.addEventListener('click', () => {
        const mode = b.dataset.pfSim;
        boxes().forEach(x => {
          const s = plan.similar[Number(x.dataset.pfSimrow)];
          x.checked = mode === 'all' || (mode === 'match' && chosen() > 0 && s.best === chosen());
        });
      }));
      const ref = plan.reference?.f || [];
      el.querySelectorAll('input[name="pf-col"]').forEach(r => r.addEventListener('change', () => {
        const v = el.querySelector('#pf-value');
        if (v) { const x = ref[Number(r.value)]; v.value = (x === undefined || x === '' || !isNaN(Number(x))) ? '0' : x; }
      }));
    },

    fixDuplicate(plan) {
      const differ = [];
      const max = Math.max(...plan.rows.map(r => r.f.length));
      for (let i = 1; i < max; i++) {
        if (new Set(plan.rows.map(r => r.f[i] ?? '∅')).size > 1) differ.push(i);
      }
      return `<p class="muted sm">Aynı vnum'u kullanan satırlar aşağıda. db yalnızca birini yükler; hangisinin kalacağına siz karar verin. En az bir satır olduğu gibi kalmalı.</p>
        ${plan.rows.map((r, i) => `<div class="card mb-3" style="padding:12px;">
          <p><strong class="mono">satır ${r.line}</strong> · <span class="mono">${esc(r.f[0])}</span> ${esc(r.f[1] || '')} <span class="muted sm">· ${r.f.length} sütun</span></p>
          <p class="sm" style="display:flex; gap:16px; flex-wrap:wrap; align-items:center;">
            <label><input type="radio" name="pf-dup-${i}" value="keep" checked> Olduğu gibi kalsın</label>
            <label><input type="radio" name="pf-dup-${i}" value="delete"> Satırı sil</label>
            <label><input type="radio" name="pf-dup-${i}" value="vnum"> vnum'u değiştir:</label>
            <input class="input input--sm mono" style="width:140px;" data-pf-dupv="${i}" value="${esc(String(plan.free_vnum))}" aria-label="Yeni vnum (satır ${r.line})">
          </p></div>`).join('')}
        ${differ.length ? `<details><summary>Satırların farklı olduğu ${differ.length} sütun</summary><div style="max-height:260px; overflow:auto;"><table class="table"><thead><tr><th>Sütun</th>${plan.rows.map(r => `<th>satır ${r.line}</th>`).join('')}</tr></thead><tbody>${
          differ.map(i => `<tr><td class="mono sm">${esc(this.colName(plan, i))}</td>${plan.rows.map(r => `<td class="mono">${esc(r.f[i] ?? '—')}</td>`).join('')}</tr>`).join('')
        }</tbody></table></div></details>` : '<p class="muted sm">Satırlar vnum dışında birebir aynı.</p>'}`;
    },

    fixVnum(plan) {
      const r = plan.rows[0];
      return `<p class="sm" style="display:flex; gap:16px; flex-wrap:wrap; align-items:center;">
          <label><input type="radio" name="pf-act" value="vnum" checked> vnum'u şuna çevir:</label>
          <input class="input input--sm mono" style="width:140px;" id="pf-vnum" value="${esc(String(plan.free_vnum))}" aria-label="Yeni vnum">
          <label><input type="radio" name="pf-act" value="delete"> Satırı sil</label></p>
        <p class="muted sm">Satır: <span class="mono">${esc(r.f.slice(0, 4).join(' · '))}</span></p>`;
    },

    fixOrphan(plan) {
      const r = plan.rows[0];
      const t = plan.template;
      return `<p><span class="mono">${esc(r.f[0])}</span> <strong>${esc(r.f[1] || '')}</strong> <span class="muted sm">· ${esc(plan.names_path || '')} satır ${r.line}</span></p>
        <div class="form-stack">
          <label class="sm"><input type="radio" name="pf-act" value="delete" checked> İsim dosyasından bu satırı sil <span class="muted">(eşyası artık yoksa)</span></label>
          <label class="sm"><input type="radio" name="pf-act" value="clone"> Proto'ya ekle: aşağıdaki şablon satırı kopyalanır, vnum ${esc(r.f[0])} yapılır</label>
          <div class="field" style="display:flex; gap:12px; flex-wrap:wrap; padding-left:22px;">
            <span><label class="label" for="pf-tpl">Şablon vnum</label><input class="input input--sm mono" id="pf-tpl" value="${esc(t?.f[0] || '')}" style="width:140px;"></span>
            <span><label class="label" for="pf-name">Proto'daki ad (2. sütun)</label><input class="input input--sm" id="pf-name" value="${esc(r.f[1] || '')}" style="width:260px;"></span>
          </div>
          <span class="hint" style="padding-left:22px;">${t ? `Önerilen şablon: satır ${t.line} · ${esc(t.f[0])} ${esc(t.f[1] || '')}. Kopyanın tür, değer ve diğer alanları şablonla aynı olur; gerekirse sonra aramadan düzeltin.` : 'Uygun şablon bulunamadı; bir vnum yazın.'}</span>
        </div>`;
    },

    fixMissing(plan) {
      const r = plan.rows[0];
      return `<p class="muted sm">${esc(plan.names_path || '')} dosyasına vnum <span class="mono">${esc(r.f[0])}</span> için isim satırı eklenir (vnum sırasına göre yerleştirilir).</p>
        <div class="field"><label class="label" for="pf-name">İsim</label><input class="input" id="pf-name" value="${esc(plan.name || '')}" autocomplete="off"></div>`;
    },

    /* Seçimden işlem listesi üretir. @returns {Promise<{file:string, ops:object[]}>} */
    async collect(ctx) {
      const { m, plan } = ctx;
      const el = m.el;
      const row = plan.rows[0];
      const val = sel => el.querySelector(sel)?.value ?? '';
      const act = () => el.querySelector('input[name="pf-act"]:checked')?.value;
      switch (plan.type) {
        case 'columns': {
          const col = Number(val('input[name="pf-col"]:checked') || 0);
          if (!col) throw new Error('Önce hangi sütunun düzeltileceğini seçin.');
          const extra = row.f.length - plan.cols;
          const op = extra > 0 ? { op: 'drop_col', col } : { op: 'insert_col', col, value: val('#pf-value') };
          if (op.op === 'insert_col' && !op.value.trim()) throw new Error('Eklenecek değer boş olamaz.');
          const lines = [row, ...[...el.querySelectorAll('[data-pf-simrow]:checked')].map(x => plan.similar[Number(x.dataset.pfSimrow)])];
          return { file: 'proto', ops: lines.map(r => ({ ...op, line: r.line, hash: r.hash })) };
        }
        case 'duplicate': {
          const ops = [];
          plan.rows.forEach((r, i) => {
            const a = el.querySelector(`input[name="pf-dup-${i}"]:checked`).value;
            if (a === 'delete') ops.push({ op: 'delete_line', line: r.line, hash: r.hash });
            if (a === 'vnum') ops.push({ op: 'set_vnum', line: r.line, hash: r.hash, value: val(`[data-pf-dupv="${i}"]`).trim() });
          });
          if (!ops.length) throw new Error('Hiçbir satır için işlem seçmediniz.');
          if (ops.length >= plan.rows.length) throw new Error('En az bir satır olduğu gibi kalmalı.');
          return { file: 'proto', ops };
        }
        case 'vnum':
          return { file: 'proto', ops: [act() === 'delete' ? { op: 'delete_line', line: row.line, hash: row.hash } : { op: 'set_vnum', line: row.line, hash: row.hash, value: val('#pf-vnum').trim() }] };
        case 'orphan_name': {
          if (act() === 'delete') return { file: 'names', ops: [{ op: 'delete_line', line: row.line, hash: row.hash }] };
          const tv = val('#pf-tpl').trim();
          let t = plan.template && plan.template.f[0] === tv ? plan.template : null;
          if (!t) {
            if (!/^\d+$/.test(tv)) throw new Error('Şablon için bir vnum yazın.');
            const r = await Api.get('proto/find', { kind: this.kind(), q: tv });
            t = r.rows[0];
            if (!t) throw new Error(`Şablon vnum ${tv} proto'da bulunamadı.`);
          }
          return { file: 'proto', ops: [{ op: 'clone_row', line: t.line, hash: t.hash, vnum: row.f[0].trim(), value: val('#pf-name') }] };
        }
        case 'missing_name': {
          const name = val('#pf-name');
          if (!name.trim()) throw new Error('İsim boş olamaz.');
          return { file: 'names', ops: [{ op: 'append_name', vnum: row.f[0].trim(), value: name }] };
        }
      }
      throw new Error('Bu sorun türü için düzeltme yok.');
    },

    async preview(ctx) {
      const { m, plan } = ctx;
      const err = m.el.querySelector('[data-pf-err]');
      err.textContent = '';
      let req;
      try {
        req = await this.collect(ctx);
        const r = await Api.post('proto/fix', { kind: this.kind(), ...req, dry_run: true });
        ctx.req = req;
        this.renderPreview(ctx, r);
      } catch (e) {
        err.textContent = e.message;
      }
    },

    renderPreview(ctx, r) {
      const { m, plan } = ctx;
      const head = r.file === 'names' ? ['VNUM', 'İSİM'] : (plan.header || []);
      const LABEL = { delete_line: 'silinecek', drop_col: 'sütun silinecek', insert_col: 'sütun eklenecek', set_vnum: 'vnum değişecek', clone_row: 'yeni satır (kopya)', append_name: 'yeni isim satırı' };
      const SHOW = 50;
      const cell = (v, other, tone) => `<td class="mono"${v !== undefined && v !== other ? ` style="background:var(--${tone}-soft);"` : ''}>${v === undefined ? '' : esc(v)}</td>`;
      const one = c => {
        const n = Math.max(head.length, c.before?.length || 0, c.after?.length || 0);
        const idx = Array.from({ length: n }, (_, i) => i);
        return `<p class="sm" style="margin:10px 0 4px;"><strong>satır ${c.line}</strong> · ${esc(LABEL[c.op] || c.op)}</p>
          <div style="overflow:auto;"><table class="table"><thead><tr><th></th>${idx.map(i => `<th class="mono sm">${esc(head[i] ?? '#' + i)}</th>`).join('')}</tr></thead><tbody>
            ${c.before ? `<tr><td class="sm muted">Önce</td>${idx.map(i => cell(c.before[i], c.after ? c.after[i] : null, 'danger')).join('')}</tr>` : ''}
            ${c.after ? `<tr><td class="sm muted">Sonra</td>${idx.map(i => cell(c.after[i], c.before ? c.before[i] : null, 'success')).join('')}</tr>` : ''}
          </tbody></table></div>`;
      };
      m.body.innerHTML = `<p class="modal__text"><strong>${esc(r.path)}</strong> dosyasında ${r.changes.length} satır değişecek. Kaydetmeden önce dosyanın yanına <code>.m2panel.bak</code> yedeği alınır; değişiklik db yeniden başlatılınca devreye girer, client tarafındaki proto ayrıca güncellenmelidir.</p>
        <div style="max-height:420px; overflow:auto;">${r.changes.slice(0, SHOW).map(one).join('')}</div>
        ${r.changes.length > SHOW ? `<p class="muted sm">İlk ${SHOW} değişiklik gösteriliyor, toplam ${r.changes.length}.</p>` : ''}
        <div data-pf-err class="text-danger sm" role="alert"></div>`;
      m.foot.innerHTML = `<button class="btn btn--secondary" type="button" data-pf-back>Geri</button>
        <button class="btn btn--primary" type="button" data-pf-apply>${r.changes.length > 1 ? `${r.changes.length} satırı kaydet` : 'Kaydet'}</button>`;
      m.foot.querySelector('[data-pf-back]').addEventListener('click', () => this.renderChoice(ctx));
      const btn = m.foot.querySelector('[data-pf-apply]');
      btn.addEventListener('click', async () => {
        btn.disabled = true;
        try {
          const res = await Api.post('proto/fix', { kind: this.kind(), ...ctx.req, dry_run: false });
          m.close();
          toast(`Kaydedildi (${res.changes.length} satır). Yedek: ${res.backup}. db yeniden başlatılınca devreye girer.`, { type: 'success' });
          this.check();
        } catch (e) {
          m.el.querySelector('[data-pf-err]').textContent = e.message;
          btn.disabled = false;
        }
      });
    },
  };

  /* =====================================================================
     K1: Koruma ve Güvenlik İzleme (Protection)
     ===================================================================== */
  const TimelineView = {
    _bound: false,
    page: 1,
    limit: 50,

    async enter() {
      this.bindEvents();
      await this.load();
    },

    bindEvents() {
      if (this._bound) return;
      this._bound = true;

      $('#timeline-refresh-btn')?.addEventListener('click', () => this.load());
      $('#timeline-apply-filter')?.addEventListener('click', () => {
        this.page = 1;
        this.load();
      });
      $('#timeline-reset-filter')?.addEventListener('click', () => {
        const s = $('#timeline-filter-source'); if (s) s.value = 'all';
        const v = $('#timeline-filter-severity'); if (v) v.value = 'all';
        const q = $('#timeline-filter-search'); if (q) q.value = '';
        this.page = 1;
        this.load();
      });
      $('#timeline-prev-page')?.addEventListener('click', () => {
        if (this.page > 1) { this.page--; this.load(); }
      });
      $('#timeline-next-page')?.addEventListener('click', () => {
        this.page++;
        this.load();
      });
      $('#timeline-add-note-btn')?.addEventListener('click', () => this.showAddNoteModal());
      $('#timeline-export-btn')?.addEventListener('click', () => this.exportCsv());
    },

    async load() {
      const container = $('#timeline-container');
      if (!container) return;
      container.innerHTML = '<div class="ta-c muted p-4">Zaman çizelgesi yükleniyor…</div>';

      const source = $('#timeline-filter-source')?.value || 'all';
      const severity = $('#timeline-filter-severity')?.value || 'all';
      const search = $('#timeline-filter-search')?.value || '';

      const queryParams = new URLSearchParams({
        page: String(this.page),
        limit: String(this.limit),
      });
      if (source !== 'all') queryParams.set('source', source);
      if (severity !== 'all') queryParams.set('severity', severity);
      if (search.trim()) queryParams.set('search', search.trim());

      try {
        const r = await Api.get('timeline', Object.fromEntries(queryParams.entries()));
        const items = r.items || [];
        const total = r.total || 0;
        const pages = r.pages || 1;

        const pag = $('#timeline-pagination');
        const info = $('#timeline-page-info');
        const prevBtn = $('#timeline-prev-page');
        const nextBtn = $('#timeline-next-page');

        if (pag) pag.hidden = total === 0;
        if (info) info.textContent = `Sayfa ${this.page} / ${pages} (Toplam ${total} kayıt)`;
        if (prevBtn) prevBtn.disabled = this.page <= 1;
        if (nextBtn) nextBtn.disabled = this.page >= pages;

        if (!items.length) {
          container.innerHTML = '<div class="card p-4 ta-c muted">Seçili filtrelere uygun olay kaydı bulunamadı.</div>';
          return;
        }

        // Group items by day (YYYY-MM-DD)
        const groups = {};
        for (const it of items) {
          const dayKey = it.time_fmt ? it.time_fmt.split(' ')[0] : 'Diğer';
          if (!groups[dayKey]) groups[dayKey] = [];
          groups[dayKey].push(it);
        }

        let html = '';
        for (const [day, dayItems] of Object.entries(groups)) {
          html += `
            <div class="timeline-day-group mb-4">
              <div class="timeline-day-header mb-2" style="font-weight:700; color:var(--text-muted); font-size:0.875rem; text-transform:uppercase; letter-spacing:0.05em; border-bottom:1px solid var(--border-color); padding-bottom:4px;">
                📅 ${esc(day)} <span style="font-weight:400; font-size:0.75rem;">(${dayItems.length} olay)</span>
              </div>
              <div class="timeline-items" style="display:flex; flex-direction:column; gap:8px;">
          `;

          for (const it of dayItems) {
            const timeStr = it.time_fmt ? it.time_fmt.split(' ')[1] : '';
            const sevBadge = it.severity === 'critical'
              ? '<span class="badge badge--danger">Kritik</span>'
              : (it.severity === 'warning' ? '<span class="badge badge--warn">Uyarı</span>' : '<span class="badge badge--info">Bilgi</span>');
            
            const actorName = (it.actor && it.actor.username) ? esc(it.actor.username) : 'Sistem';
            const screen = it.target_screen;
            const clickAttr = screen ? `data-jump-screen="${esc(screen)}" style="cursor:pointer;"` : '';

            html += `
              <div class="card card--flush p-3 timeline-card" ${clickAttr}>
                <div class="d-flex justify-content-between align-items-start gap-2">
                  <div class="d-flex align-items-center gap-2">
                    <span class="mono sm muted font-weight-bold">${esc(timeStr)}</span>
                    ${sevBadge}
                    <span class="badge badge--secondary">${esc(it.source_title || it.source)}</span>
                    <strong>${esc(it.title)}</strong>
                  </div>
                  <div class="sm muted nowrap">
                    👤 ${actorName}
                    ${screen ? `<button class="btn btn--secondary-soft btn--sm ml-2" data-jump-screen="${esc(screen)}" title="İlgili ekrana git">Git →</button>` : ''}
                  </div>
                </div>
                <div class="mt-1 text-sm" style="color:var(--text); word-break:break-word;">
                  ${esc(it.message)}
                </div>
                ${it.source_ref ? `<div class="mt-1 sm text-muted mono">Ref: ${esc(it.source_ref)}</div>` : ''}
              </div>
            `;
          }

          html += `
              </div>
            </div>
          `;
        }

        container.innerHTML = html;

        $$('[data-jump-screen]', container).forEach(el => {
          el.addEventListener('click', (e) => {
            e.stopPropagation();
            const s = el.dataset.jumpScreen;
            if (s) location.hash = '#' + s;
          });
        });
      } catch (err) {
        container.innerHTML = `<div class="card p-4 text-danger ta-c">Zaman çizelgesi yüklenemedi: ${esc(err.message)}</div>`;
      }
    },

    showAddNoteModal() {
      const modal = dialog({
        title: 'Operatör Notu Ekle',
        body: `
          <div class="p-2">
            <p class="sm muted mb-2">Yapılan bir değişiklik, bakım veya olay hakkında zaman çizelgesine açıklama notu ekleyin.</p>
            <label class="label sm">Not Açıklaması *</label>
            <textarea id="modal-note-text" class="input" rows="4" placeholder="Örn: CH1 bakım çalışması tamamlandı ve oyunculara açıldı." maxlength="2000"></textarea>
            <label class="label sm mt-2">İlişkili Referans (İsteğe Bağlı)</label>
            <input type="text" id="modal-note-ref" class="input input--sm" placeholder="Örn: ch1-restart, backup-12, PR-45" maxlength="128">
          </div>
        `,
        ok: 'Notu Kaydet',
        cancel: 'Vazgeç',
      });

      modal.addEventListener('ok', async (e) => {
        const text = $('#modal-note-text')?.value.trim();
        const ref = $('#modal-note-ref')?.value.trim();
        if (!text) {
          toast('Not metni boş olamaz.', { type: 'warn' });
          e.preventDefault();
          return;
        }

        try {
          await Api.post('timeline/note', { text: text, source_ref: ref || null });
          toast('Not zaman çizelgesine eklendi.', { type: 'success' });
          await this.load();
        } catch (err) {
          fail(err);
        }
      });
    },

    async exportCsv() {
      try {
        toast('CSV hazırlanıyor…', { type: 'info' });
        const source = $('#timeline-filter-source')?.value || 'all';
        const severity = $('#timeline-filter-severity')?.value || 'all';
        const search = $('#timeline-filter-search')?.value || '';

        const params = new URLSearchParams();
        if (source !== 'all') params.set('source', source);
        if (severity !== 'all') params.set('severity', severity);
        if (search.trim()) params.set('search', search.trim());

        const r = await Api.get('timeline/export', Object.fromEntries(params.entries()));
        if (r && r.csv) {
          const blob = new Blob([r.csv], { type: 'text/csv;charset=utf-8;' });
          const url = URL.createObjectURL(blob);
          const a = document.createElement('a');
          a.href = url;
          a.download = r.filename || 'timeline.csv';
          document.body.appendChild(a);
          a.click();
          document.body.removeChild(a);
          URL.revokeObjectURL(url);
          toast('CSV başarıyla indirildi.', { type: 'success' });
        }
      } catch (err) {
        fail(err);
      }
    }
  };

  const ServerCardView = {
    _bound: false,
    currentCard: null,

    async enter() {
      this.bindEvents();
      await this.load();
    },

    bindEvents() {
      if (this._bound) return;
      this._bound = true;

      $('#serverinfo-refresh-btn')?.addEventListener('click', () => this.load());
      $('#serverinfo-mask-toggle')?.addEventListener('change', () => this.load());
      $('#serverinfo-snapshot-btn')?.addEventListener('click', () => this.takeSnapshot());
      $('#serverinfo-diff-btn')?.addEventListener('click', () => this.showDiff());
      $('#serverinfo-diff-close')?.addEventListener('click', () => $('#serverinfo-diff-modal')?.close());
      $('#serverinfo-export-md-btn')?.addEventListener('click', () => this.exportFile('markdown'));
      $('#serverinfo-export-json-btn')?.addEventListener('click', () => this.exportFile('json'));
    },

    async load() {
      const mask = $('#serverinfo-mask-toggle')?.checked ? '1' : '0';
      try {
        const res = await Api.get('serverinfo/card', { mask_ips: mask });
        if (!res.ok) {
          toast(res.message || 'Sunucu kartı alınamadı.', { type: 'error' });
          return;
        }
        this.currentCard = res.card;
        this.renderCard(res.card, res);
      } catch (err) {
        fail(err);
      }
    },

    async takeSnapshot() {
      try {
        toast('Anlık görüntü alınıyor…');
        const res = await Api.post('serverinfo/card/snapshot', {});
        if (res.ok) {
          toast('Sunucu kimlik kartı başarıyla kaydedildi!', { type: 'success' });
          await this.load();
        }
      } catch (err) {
        fail(err);
      }
    },

    async showDiff() {
      const modal = $('#serverinfo-diff-modal');
      const body = $('#serverinfo-diff-content');
      if (!modal || !body) return;
      modal.showModal();
      body.innerHTML = '<div class="ta-c muted p-4">Farklar hesaplanıyor…</div>';

      try {
        const res = await Api.get('serverinfo/card/diff', {});
        if (!res.ok || !res.has_diff) {
          body.innerHTML = '<div class="p-3 muted">' + esc(res.message || 'Karşılaştırılacak fark bulunamadı.') + '</div>';
          return;
        }

        const d = res.diff;
        if (!d.has_changes) {
          body.innerHTML = '<div class="alert alert--success mb-0"><i data-i="check-circle"></i> İki anlık görüntü arasında hiçbir fark tespit edilmedi; sistem bütünlüğü tam.</div>';
          hydrateIcons(body);
          return;
        }

        let html = '';
        if (d.packages.added.length || d.packages.removed.length || d.packages.changed.length) {
          html += '<h4 class="mt-2 mb-1">Paket Değişiklikleri</h4><ul class="mb-3">';
          d.packages.added.forEach(p => html += '<li class="text-success">+ Yeni Paket: <strong>' + esc(p.name) + '</strong> (' + esc(p.version) + ')</li>');
          d.packages.removed.forEach(p => html += '<li class="text-danger">- Kaldırılan Paket: <strong>' + esc(p.name) + '</strong> (' + esc(p.version) + ')</li>');
          d.packages.changed.forEach(p => html += '<li class="text-warning">~ Güncellenen: <strong>' + esc(p.name) + '</strong> (' + esc(p.old) + ' → ' + esc(p.new) + ')</li>');
          html += '</ul>';
        }

        if (d.binaries.added.length || d.binaries.removed.length || d.binaries.changed.length) {
          html += '<h4 class="mt-2 mb-1">Oyun Binary Değişiklikleri</h4><ul class="mb-3">';
          d.binaries.added.forEach(b => html += '<li class="text-success">+ Yeni Binary: <strong>' + esc(b.rel) + '</strong></li>');
          d.binaries.removed.forEach(b => html += '<li class="text-danger">- Silinen Binary: <strong>' + esc(b.rel) + '</strong></li>');
          d.binaries.changed.forEach(b => html += '<li class="text-warning">~ Değişen Binary SHA256: <strong>' + esc(b.rel) + '</strong> (Eski: <code>' + esc((b.old_sha256||'').slice(0,12)) + '…</code> → Yeni: <code>' + esc((b.new_sha256||'').slice(0,12)) + '…</code>)</li>');
          html += '</ul>';
        }

        if (d.configs.added.length || d.configs.removed.length || d.configs.changed.length) {
          html += '<h4 class="mt-2 mb-1">Yapılandırma Dosyası Değişiklikleri</h4><ul class="mb-3">';
          d.configs.changed.forEach(c => html += '<li class="text-warning">~ Değişen Ayar Dosyası (Hash): <strong>' + esc(c.path) + '</strong></li>');
          html += '</ul>';
        }

        if (d.ports.opened.length || d.ports.closed.length) {
          html += '<h4 class="mt-2 mb-1">Port Değişiklikleri</h4><ul class="mb-3">';
          d.ports.opened.forEach(p => html += '<li class="text-success">+ Yeni Açılan Port: <strong>' + esc(p.port) + '/' + esc(p.proto) + '</strong> (' + esc(p.command) + ')</li>');
          d.ports.closed.forEach(p => html += '<li class="text-danger">- Kapanan Port: <strong>' + esc(p.port) + '/' + esc(p.proto) + '</strong> (' + esc(p.command) + ')</li>');
          html += '</ul>';
        }

        if (d.cron.added.length || d.cron.removed.length) {
          html += '<h4 class="mt-2 mb-1">Crontab Değişiklikleri</h4><ul class="mb-3">';
          d.cron.added.forEach(c => html += '<li class="text-success">+ Yeni Cron: <code>' + esc(c) + '</code></li>');
          d.cron.removed.forEach(c => html += '<li class="text-danger">- Kaldırılan Cron: <code>' + esc(c) + '</code></li>');
          html += '</ul>';
        }

        body.innerHTML = html;
        hydrateIcons(body);
      } catch (err) {
        body.innerHTML = '<div class="text-danger p-3">Hata: ' + esc(err.message) + '</div>';
      }
    },

    async exportFile(format) {
      try {
        const res = await Api.get('serverinfo/card/export', { format: format });
        if (!res.ok) {
          toast(res.message || 'Dışa aktarılamadı.', { type: 'error' });
          return;
        }
        const ext = format === 'markdown' ? 'md' : 'json';
        const mime = format === 'markdown' ? 'text/markdown' : 'application/json';
        const blob = new Blob([res.content], { type: mime });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = 'server_card_' + new Date().toISOString().slice(0, 10) + '.' + ext;
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        URL.revokeObjectURL(url);
        toast(format.toUpperCase() + ' olarak indirildi!', { type: 'success' });
      } catch (err) {
        fail(err);
      }
    },

    renderCard(card, meta) {
      if (!card) return;
      const os = card.os_kernel || {};
      const cpu = card.cpu_ram || {};
      const counts = card.counts || {};

      const lastTimeEl = $('#serverinfo-last-time');
      if (lastTimeEl) lastTimeEl.textContent = meta.created_at ? new Date(meta.created_at * 1000).toLocaleString('tr-TR') : 'Canlı / Kaydedilmemiş';
      const hashEl = $('#serverinfo-hash');
      if (hashEl) hashEl.textContent = (meta.summary_hash || '-').slice(0, 16) + '…';

      const osEl = $('#serverinfo-os');
      if (osEl) osEl.textContent = (os.os || '-') + ' ' + (os.release || '') + ' (' + (os.arch || '') + ')';
      const kernelEl = $('#serverinfo-kernel');
      if (kernelEl) kernelEl.textContent = (os.freebsd_kernel || '-') + ' / ' + (os.freebsd_userland || '-');
      const cpuEl = $('#serverinfo-cpu');
      if (cpuEl) cpuEl.textContent = (cpu.cpu_model || '-') + ' (' + (cpu.cpu_cores || 0) + ' Çekirdek)';
      const ramEl = $('#serverinfo-ram');
      if (ramEl) ramEl.textContent = (cpu.ram_formatted || '-') + ' (' + (cpu.ram_bytes || 0).toLocaleString() + ' bayt)';
      const mysqlEl = $('#serverinfo-mysql');
      if (mysqlEl) mysqlEl.textContent = card.mysql_version || '-';
      const panelVerEl = $('#serverinfo-panel-ver');
      if (panelVerEl) panelVerEl.textContent = card.panel_version || '-';

      const qEl = $('#serverinfo-cnt-quest'); if (qEl) qEl.textContent = counts.quest_files || 0;
      const lEl = $('#serverinfo-cnt-locale'); if (lEl) lEl.textContent = counts.locale_files || 0;
      const pkEl = $('#serverinfo-cnt-pkgs'); if (pkEl) pkEl.textContent = (card.packages || []).length;
      const ptEl = $('#serverinfo-cnt-ports'); if (ptEl) ptEl.textContent = (card.listening_ports || []).length;
      const crEl = $('#serverinfo-cnt-cores'); if (crEl) crEl.textContent = (card.binaries || []).length;
      const cfgEl = $('#serverinfo-cnt-configs'); if (cfgEl) cfgEl.textContent = (card.configs || []).length;

      // Interfaces
      const ifContainer = $('#serverinfo-interfaces-list');
      if (ifContainer) {
        if (!card.interfaces || card.interfaces.length === 0) {
          ifContainer.innerHTML = '<div class="muted">Ağ arayüzü bulunamadı.</div>';
        } else {
          let ifHtml = '<table class="table table--sm"><thead><tr><th>Arayüz</th><th>Durum</th><th>IP</th><th>MAC</th></tr></thead><tbody>';
          card.interfaces.forEach(i => {
            ifHtml += '<tr><td><strong>' + esc(i.name) + '</strong></td><td>' + esc(i.status) + '</td><td>' + esc((i.ips || []).join(', ')) + '</td><td><code>' + esc(i.mac || '-') + '</code></td></tr>';
          });
          ifHtml += '</tbody></table>';
          ifContainer.innerHTML = ifHtml;
        }
      }

      // Ports
      const portContainer = $('#serverinfo-ports-list');
      if (portContainer) {
        if (!card.listening_ports || card.listening_ports.length === 0) {
          portContainer.innerHTML = '<div class="muted">Dinleyen port bilgisi yok.</div>';
        } else {
          let pHtml = '<table class="table table--sm"><thead><tr><th>Port</th><th>Proto</th><th>Komut</th><th>PID</th></tr></thead><tbody>';
          card.listening_ports.forEach(p => {
            pHtml += '<tr><td><strong>' + esc(p.port) + '</strong></td><td>' + esc(p.proto) + '</td><td>' + esc(p.command) + '</td><td>' + esc(p.pid) + '</td></tr>';
          });
          pHtml += '</tbody></table>';
          portContainer.innerHTML = pHtml;
        }
      }

      // Binaries & Configs
      const binContainer = $('#serverinfo-binaries-list');
      if (binContainer) {
        let bHtml = '<table class="table table--sm"><thead><tr><th>Öğe</th><th>Boyut</th><th>mtime</th><th>SHA256</th></tr></thead><tbody>';
        (card.binaries || []).forEach(b => {
          const mDate = b.mtime ? new Date(b.mtime * 1000).toLocaleString('tr-TR') : '-';
          bHtml += '<tr><td><strong>' + esc(b.name) + '</strong> (' + esc(b.bin) + ')</td><td>' + ((b.size || 0) / 1048576).toFixed(2) + ' MB</td><td>' + esc(mDate) + '</td><td><code>' + esc(b.sha256 || '-') + '</code></td></tr>';
        });
        (card.configs || []).forEach(c => {
          bHtml += '<tr><td><strong>' + esc(c.path) + '</strong> (Yapılandırma)</td><td>-</td><td>-</td><td><code>' + esc(c.sha256 || '-') + '</code></td></tr>';
        });
        bHtml += '</tbody></table>';
        binContainer.innerHTML = bHtml;
      }

      // Packages
      const pkgContainer = $('#serverinfo-packages-list');
      if (pkgContainer) {
        if (!card.packages || card.packages.length === 0) {
          pkgContainer.innerHTML = '<div class="muted">Paket listesi boş.</div>';
        } else {
          let pkHtml = '<ul class="m-0 p-0" style="list-style:none;">';
          card.packages.slice(0, 100).forEach(pkg => {
            pkHtml += '<li class="py-1 border-bottom"><strong>' + esc(pkg.name) + '</strong> <span class="muted">(' + esc(pkg.version) + ')</span> — ' + esc(pkg.comment || '') + '</li>';
          });
          pkHtml += '</ul>';
          pkgContainer.innerHTML = pkHtml;
        }
      }

      // Cron
      const cronContainer = $('#serverinfo-cron-list');
      if (cronContainer) {
        if (!card.crontab || card.crontab.length === 0) {
          cronContainer.innerHTML = '<div class="muted">Crontab girdisi yok.</div>';
        } else {
          let cHtml = '<ul class="m-0 p-0" style="list-style:none;">';
          card.crontab.forEach(cr => {
            cHtml += '<li class="py-1 border-bottom"><code>' + esc(cr) + '</code></li>';
          });
          cHtml += '</ul>';
          cronContainer.innerHTML = cHtml;
        }
      }

      hydrateIcons(document.getElementById('sec-tab-serverinfo') || document);
    }
  };

  const Prot = {
    _bound: false,
    tab: 'findings',

    async enter() {
      this.bindEvents();
      await this.refresh();
    },

    bindEvents() {
      if (this._bound) return;
      this._bound = true;

      document.addEventListener('click', (e) => {
        const modalCloseBtn = e.target.closest('[data-modal-close]');
        if (modalCloseBtn) {
          const dlg = modalCloseBtn.closest('dialog');
          if (dlg && typeof dlg.close === 'function') {
            dlg.close();
          }
          return;
        }

        const detailBtn = e.target.closest('[data-prot-detail]');
        if (detailBtn) {
          e.preventDefault();
          this.showDetail(detailBtn.dataset.protDetail);
          return;
        }

        const acceptBtn = e.target.closest('[data-prot-accept]');
        if (acceptBtn) {
          e.preventDefault();
          this.openAccept(
            acceptBtn.dataset.protAccept,
            acceptBtn.dataset.protTarget,
            parseInt(acceptBtn.dataset.protGamedef || '0', 10)
          );
          return;
        }

        const delPathBtn = e.target.closest('[data-prot-del-path]');
        if (delPathBtn) {
          e.preventDefault();
          this.deletePath(delPathBtn.dataset.protDelPath);
          return;
        }

        const verifyBaseBtn = e.target.closest('[data-prot-verify-base]');
        if (verifyBaseBtn) {
          e.preventDefault();
          this.verifyPath(verifyBaseBtn.dataset.protVerifyBase);
          return;
        }

        const approveBaseBtn = e.target.closest('[data-prot-approve-base]');
        if (approveBaseBtn) {
          e.preventDefault();
          this.approveBaseline(approveBaseBtn.dataset.protApproveBase);
          return;
        }

        const delExcBtn = e.target.closest('[data-prot-del-exc]');
        if (delExcBtn) {
          e.preventDefault();
          this.deleteException(delExcBtn.dataset.protDelExc);
          return;
        }
      });

      // Tab switcher
      $$('#prot-tabs button').forEach(btn => {
        btn.addEventListener('click', () => {
          $$('#prot-tabs button').forEach(b => b.classList.remove('is-active'));
          btn.classList.add('is-active');
          this.tab = btn.dataset.ptab;
          $('#prot-panel-findings').hidden = this.tab !== 'findings';
          $('#prot-panel-paths').hidden = this.tab !== 'paths';
          $('#prot-panel-baselines').hidden = this.tab !== 'baselines';
          $('#prot-panel-exceptions').hidden = this.tab !== 'exceptions';
          if (this.tab === 'paths') this.loadPaths();
          else if (this.tab === 'baselines') this.loadBaselines();
          else if (this.tab === 'exceptions') this.loadExceptions();
          else this.loadFindings();
        });
      });

      // Filter events
      $('#prot-filter-cat')?.addEventListener('change', () => this.loadFindings());
      $('#prot-filter-sev')?.addEventListener('change', () => this.loadFindings());
      $('#prot-filter-status')?.addEventListener('change', () => this.loadFindings());
      $('#prot-filter-gamedefault')?.addEventListener('change', () => this.loadFindings());
      $('#prot-refresh-btn')?.addEventListener('click', () => this.refresh());

      // K3 Audit Triggers
      $('#prot-audit-perms-btn')?.addEventListener('click', async () => {
        toast('İzin denetimi başlatıldı (Salt-okunur)…');
        try {
          const r = await Api.post('protection/audit/permissions');
          toast(`İzin denetimi tamamlandı: ${r.audited_count} yol incelendi, ${r.findings_count} bulgu kaydedildi.`);
          this.refresh();
        } catch (err) {
          alert('Denetim hatası: ' + (err.message || 'Hata'));
        }
      });

      $('#prot-audit-ports-btn')?.addEventListener('click', async () => {
        toast('Port ve servis denetimi başlatıldı (Salt-okunur)…');
        try {
          const r = await Api.post('protection/audit/ports');
          toast(`Port denetimi tamamlandı: ${r.total_detected} dinlenen port, ${r.unexpected_count} beklenmeyen servis.`);
          this.refresh();
        } catch (err) {
          alert('Denetim hatası: ' + (err.message || 'Hata'));
        }
      });

      $('#prot-audit-secrets-btn')?.addEventListener('click', async () => {
        const webroot = prompt('Denetlenecek web kök dizinini girin (örn: /usr/local/www/apache24/data veya /var/www/html):', '/usr/local/www');
        if (!webroot) return;
        toast('Gizli bilgi sızıntı denetimi başlatıldı (Salt-okunur)…');
        try {
          const r = await Api.post('protection/audit/secrets', { webroot });
          toast(`Sızıntı denetimi tamamlandı: ${r.checked_count} hedef kontrol edildi, ${r.exposed_count} bulgu bulundu.`);
          this.refresh();
        } catch (err) {
          alert('Denetim hatası: ' + (err.message || 'Hata'));
        }
      });

      $('#prot-scan-traces-btn')?.addEventListener('click', async () => {
        toast('Şüpheli iz taraması başlatıldı (CPU/RAM sınırlı)…');
        try {
          const r = await Api.post('protection/scan/suspicious-traces', {
            scan_cron: true,
            scan_ssh_keys: true,
            scan_processes: true,
            scan_webshell: false
          });
          toast(`İz taraması tamamlandı: ${r.modules_scanned.join(', ')} tarandı, ${r.total_findings} bulgu kaydedildi.`);
          this.refresh();
        } catch (err) {
          alert('Tarama hatası: ' + (err.message || 'Hata'));
        }
      });

      // Add path modal open
      $('#prot-add-path-btn')?.addEventListener('click', () => {
        $('#prot-form-add-path')?.reset();
        $('#prot-modal-add-path')?.showModal();
      });

      // Add baseline modal open
      $('#prot-add-baseline-btn')?.addEventListener('click', () => {
        $('#prot-form-add-baseline')?.reset();
        $('#prot-modal-add-baseline')?.showModal();
      });

      // Add exception modal open
      $('#prot-add-exception-btn')?.addEventListener('click', () => {
        $('#prot-form-add-exception')?.reset();
        $('#prot-modal-add-exception')?.showModal();
      });

      // Add path form submit
      $('#prot-form-add-path')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const path = $('#prot-new-path').value.trim();
        const path_type = $('#prot-new-type').value;
        const is_recursive = $('#prot-new-recursive').checked;
        const description = $('#prot-new-desc').value.trim();
        if (!path) return alert('Lütfen geçerli bir yol girin.');

        try {
          await Api.post('protection/paths/add', { path, path_type, is_recursive, description });
          $('#prot-modal-add-path')?.close();
          toast('Korunan yol başarıyla kaydedildi.');
          this.refresh();
        } catch (err) {
          alert('Hata: ' + (err.message || 'Yol kaydedilemedi.'));
        }
      });

      // Add baseline form submit
      $('#prot-form-add-baseline')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const path = $('#prot-base-path').value.trim();
        const sha256 = $('#prot-base-sha256').value.trim();
        const size = parseInt($('#prot-base-size').value, 10);
        const file_type = $('#prot-base-type').value.trim();
        if (!path || !sha256 || isNaN(size)) return alert('Lütfen tüm zorunlu alanları doldurun.');

        try {
          await Api.post('integrity/baselines/create', { path, sha256, size, file_type });
          $('#prot-modal-add-baseline')?.close();
          toast('Baseline kaydı oluşturuldu (Onay bekliyor).');
          this.loadBaselines();
        } catch (err) {
          alert('Hata: ' + (err.message || 'Baseline oluşturulamadı.'));
        }
      });

      // Add exception form submit
      $('#prot-form-add-exception')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const path = $('#prot-exc-path').value.trim();
        const is_game_dynamic = $('#prot-exc-isdynamic').checked;
        const reason = $('#prot-exc-reason').value.trim();
        if (!path || !reason) return alert('Lütfen yol ve gerekçe alanlarını doldurun.');

        try {
          await Api.post('integrity/exceptions/add', { path, is_game_dynamic, reason });
          $('#prot-modal-add-exception')?.close();
          toast('İstisna kuralı başarıyla eklendi.');
          this.loadExceptions();
        } catch (err) {
          alert('Hata: ' + (err.message || 'İstisna eklenemedi.'));
        }
      });

      // Accept risk form submit
      $('#prot-form-accept')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const finding_id = $('#prot-accept-id').value;
        const reason = $('#prot-accept-reason').value.trim();
        const is_game_default = $('#prot-accept-is-gamedefault').checked;
        if (!reason || reason.length < 5) return alert('Lütfen en az 5 karakterlik geçerli bir kabul gerekçesi girin.');

        try {
          await Api.post('protection/findings/accept-risk', { finding_id, reason, is_game_default });
          $('#prot-modal-accept')?.close();
          toast('Risk kabulü kaydedildi.');
          this.refresh();
        } catch (err) {
          alert('Hata: ' + (err.message || 'İşlem başarısız.'));
        }
      });

      // Export report buttons (K7)
      $('#prot-export-json-btn')?.addEventListener('click', async () => {
        try {
          const res = await Api.get('protection/report', { format: 'json' });
          const blob = new Blob([JSON.stringify(res.report, null, 2)], { type: 'application/json' });
          const url = URL.createObjectURL(blob);
          const a = document.createElement('a');
          a.href = url;
          a.download = `protection-report-${Date.now()}.json`;
          a.click();
          URL.revokeObjectURL(url);
        } catch (e) { alert('Rapor indirilemedi: ' + e.message); }
      });

      $('#prot-export-csv-btn')?.addEventListener('click', () => {
        window.location.href = 'api.php?r=protection/report&format=csv';
      });
    },

    async refresh() {
      await Promise.all([this.loadSummary(), this.tab === 'paths' ? this.loadPaths() : (this.tab === 'baselines' ? this.loadBaselines() : (this.tab === 'exceptions' ? this.loadExceptions() : this.loadFindings()))]);
    },

    async loadSummary() {
      try {
        const s = await Api.get('protection/summary');
        $('#prot-stat-total').textContent = s.total ?? 0;
        $('#prot-stat-open').textContent = s.open ?? 0;
        $('#prot-stat-accepted').textContent = s.accepted ?? 0;
        $('#prot-stat-paths').textContent = s.protected_paths_count ?? 0;

        const navCount = $('#protection-nav-count');
        if (navCount) {
          const openCritical = (s.critical || 0) + (s.high || 0);
          navCount.hidden = openCritical === 0;
          navCount.textContent = openCritical > 0 ? openCritical : '!';
        }

        // K7 Explainable Score
        const sc = await Api.get('protection/score');
        const badge = $('#prot-score-grade');
        if (badge) {
          badge.textContent = `${sc.grade} (${sc.score}/100)`;
          badge.className = 'badge ' + (sc.score >= 90 ? 'badge--success' : (sc.score >= 75 ? 'badge--info' : (sc.score >= 60 ? 'badge--warning' : 'badge--danger')));
        }
        const expl = $('#prot-score-explanation');
        if (expl) expl.textContent = sc.explanation || '';
      } catch (err) {
        console.error('Protection summary error:', err);
      }
    },

    async loadFindings() {
      const tbody = $('#prot-findings-tbody');
      if (!tbody) return;
      tbody.innerHTML = '<tr><td colspan="8" class="text-center muted" style="padding:24px;">Bulgular taranıyor…</td></tr>';

      const params = {};
      const cat = $('#prot-filter-cat')?.value;
      if (cat) params.category = cat;
      const sev = $('#prot-filter-sev')?.value;
      if (sev) params.severity = sev;
      const status = $('#prot-filter-status')?.value;
      if (status) params.status = status;
      if ($('#prot-filter-gamedefault')?.checked) params.is_game_default = 1;

      try {
        const res = await Api.get('protection/findings', params);
        const list = res.findings || [];
        this.findings = list;
        if (!list.length) {
          tbody.innerHTML = '<tr><td colspan="8" class="text-center muted" style="padding:24px;">Seçili filtrelere uygun bulgu bulunamadı.</td></tr>';
          return;
        }

        tbody.innerHTML = list.map(f => {
          const sevBadge = {
            critical: 'badge--danger',
            high: 'badge--danger',
            medium: 'badge--warn',
            low: 'badge--info',
            info: 'badge--muted'
          }[f.severity] || 'badge--muted';

          const statusBadge = {
            open: '<span class="badge badge--warn">Açık</span>',
            accepted: '<span class="badge badge--info">Kabul Edildi</span>',
            resolved: '<span class="badge badge--success">Çözüldü</span>'
          }[f.status] || f.status;

          const gameDef = f.is_game_default ? '<span class="badge badge--info" title="Metin2 standart gereksinimi">Oyun Varsayılanı</span>' : '<span class="muted text-xs">—</span>';
          const dateStr = f.last_seen_at ? new Date(f.last_seen_at * 1000).toLocaleString('tr-TR') : '—';

          return `
            <tr>
              <td><span class="badge ${sevBadge}">${esc(f.severity.toUpperCase())}</span></td>
              <td><span class="muted text-sm">${esc(f.category)}</span></td>
              <td><strong>${esc(f.title)}</strong><br><small class="muted">${esc(f.check_name)}</small></td>
              <td><code class="mono text-xs">${esc(f.target_path)}</code></td>
              <td>${gameDef}</td>
              <td>${statusBadge}</td>
              <td><small class="muted">${dateStr}</small></td>
              <td style="text-align:right;">
                <div style="display:inline-flex;gap:4px;">
                  <button class="btn btn--xs btn--secondary" data-prot-detail="${esc(f.finding_id)}">Detay</button>
                  ${f.status === 'open' && can('protection.manage') ? `<button class="btn btn--xs btn--primary" data-prot-accept="${esc(f.finding_id)}" data-prot-target="${esc(f.target_path)}" data-prot-gamedef="${f.is_game_default ? 1 : 0}">Risk Kabul</button>` : ''}
                </div>
              </td>
            </tr>
          `;
        }).join('');
      } catch (err) {
        tbody.innerHTML = `<tr><td colspan="8" class="text-center text-warn" style="padding:24px;">Hata: ${esc(err.message || 'Bulgular yüklenemedi.')}</td></tr>`;
      }
    },

    async loadPaths() {
      const tbody = $('#prot-paths-tbody');
      if (!tbody) return;
      tbody.innerHTML = '<tr><td colspan="6" class="text-center muted" style="padding:24px;">Yollar yükleniyor…</td></tr>';

      try {
        const res = await Api.get('protection/paths');
        const paths = res.paths || [];
        if (!paths.length) {
          tbody.innerHTML = '<tr><td colspan="6" class="text-center muted" style="padding:24px;">Kayıtlı korunan yol bulunmuyor.</td></tr>';
          return;
        }

        tbody.innerHTML = paths.map(p => {
          const typeLabel = p.path_type === 'directory' ? '<span class="badge badge--info">Dizin</span>' : '<span class="badge badge--muted">Dosya</span>';
          const recLabel = p.is_recursive ? '<span class="text-success">Evet</span>' : '<span class="muted">Hayır</span>';
          const dateStr = p.created_at ? new Date(p.created_at * 1000).toLocaleDateString('tr-TR') : '—';

          return `
            <tr>
              <td><code class="mono">${esc(p.path)}</code></td>
              <td>${typeLabel}</td>
              <td>${recLabel}</td>
              <td>${esc(p.description || '—')}</td>
              <td><small class="muted">${dateStr}</small></td>
              <td style="text-align:right;">
                ${can('protection.manage') ? `<button class="btn btn--xs btn--danger" data-prot-del-path="${p.id}">Sil</button>` : '—'}
              </td>
            </tr>
          `;
        }).join('');
      } catch (err) {
        tbody.innerHTML = `<tr><td colspan="6" class="text-center text-warn" style="padding:24px;">Hata: ${esc(err.message || 'Yollar yüklenemedi.')}</td></tr>`;
      }
    },

    openAccept(findingId, targetPath, isGameDefault) {
      $('#prot-accept-id').value = findingId;
      $('#prot-accept-target').value = targetPath;
      $('#prot-accept-reason').value = '';
      $('#prot-accept-is-gamedefault').checked = Boolean(isGameDefault);
      const modal = $('#prot-modal-accept');
      if (modal) {
        if (typeof modal.showModal === 'function') {
          modal.showModal();
        } else {
          modal.setAttribute('open', '');
        }
      }
    },

    showDetail(findingId) {
      const f = (this.findings || []).find(x => x.finding_id === findingId || String(x.id) === String(findingId));
      const render = (item) => {
        if (!item) return alert('Bulgu bulunamadı.');

        if ($('#prot-detail-title')) $('#prot-detail-title').textContent = item.title || 'Bulgu Detayı';
        const modalContent = $('#prot-detail-content');
        if (!modalContent) return;

        let history = item.audit_history;
        if (typeof history === 'string') {
          try { history = JSON.parse(history); } catch { history = []; }
        }
        if (!Array.isArray(history)) history = [];

        const historyHtml = history.map(h => `
          <div class="text-xs mb-1" style="border-left:2px solid var(--border);padding-left:8px;">
            <strong>${esc(h.action || '')}</strong> (${h.time ? new Date(h.time * 1000).toLocaleString('tr-TR') : '—'})
            ${h.actor ? `· <em>${esc(h.actor)}</em>` : ''}
            ${h.reason ? `<br><span class="muted">Gerekçe: ${esc(h.reason)}</span>` : ''}
            ${h.note ? `<br><span class="muted">Not: ${esc(h.note)}</span>` : ''}
          </div>
        `).join('') || '<span class="muted text-xs">Denetim kaydı bulunmuyor.</span>';

        const sev = (item.severity || 'info').toLowerCase();
        const sevClass = sev === 'critical' || sev === 'high' ? 'badge--danger' : (sev === 'medium' ? 'badge--warn' : 'badge--info');

        modalContent.innerHTML = `
          <div class="mb-3">
            <span class="badge ${sevClass}">${esc(sev.toUpperCase())}</span>
            <span class="badge badge--info ml-2">${esc(item.category || '')}</span>
            ${item.is_game_default ? '<span class="badge badge--muted ml-2">Oyun Varsayılanı</span>' : ''}
          </div>
          <p class="mb-3" style="font-size:13px;line-height:1.5;">${esc(item.message || '')}</p>
          <div class="mb-3">
            <label class="label" style="font-weight:600;font-size:12px;margin-bottom:4px;display:block;">Hedef Yol</label>
            <code class="mono text-xs" style="display:block;background:var(--surface-2);border-radius:4px;padding:6px 8px;">${esc(item.target_path || '—')}</code>
          </div>
          <div class="mb-3">
            <label class="label" style="font-weight:600;font-size:12px;margin-bottom:4px;display:block;">Güvenlik Kanıtı (Maskeli / Güvenli Görünüm)</label>
            <pre class="mono text-xs" style="background:var(--surface-2);border:1px solid var(--border);border-radius:6px;padding:8px 10px;max-height:180px;overflow-y:auto;white-space:pre-wrap;margin:0;">${esc(item.evidence || 'Kanıt verisi mevcut değil.')}</pre>
          </div>
          <div class="mb-2">
            <label class="label" style="font-weight:600;font-size:12px;margin-bottom:4px;display:block;">Denetim ve Değişiklik Geçmişi</label>
            ${historyHtml}
          </div>
        `;
        const modal = $('#prot-modal-detail');
        if (modal) {
          if (typeof modal.showModal === 'function') {
            modal.showModal();
          } else {
            modal.setAttribute('open', '');
          }
        }
      };

      if (f) {
        render(f);
      } else {
        Api.get('protection/finding', { finding_id: findingId })
          .then(res => render(res.finding))
          .catch(err => alert('Detay yüklenemedi: ' + (err.message || 'Hata')));
      }
    },

    async deletePath(id) {
      const ok = await dialog({
        title: 'Korunan Yol Silinsin mi?',
        message: 'Bu korunan yol kaydını izleme listesinden kaldırmak istediğinize emin misiniz?',
        confirmText: 'Evet, Kaldır',
        cancelText: 'Vazgeç',
        tone: 'danger',
        iconName: 'trash',
      });
      if (!ok) return;
      try {
        await Api.post('protection/paths/delete', { id });
        toast('Korunan yol kaydı silindi.');
        this.refresh();
      } catch (err) {
        alert('Hata: ' + (err.message || 'Silinemedi.'));
      }
    },

    async loadBaselines() {
      const tbody = $('#prot-baselines-tbody');
      if (!tbody) return;
      tbody.innerHTML = '<tr><td colspan="7" class="text-center muted" style="padding:24px;">Baseline verileri yükleniyor…</td></tr>';

      try {
        const res = await Api.get('integrity/baselines');
        const baselines = res.baselines || [];
        if (!baselines.length) {
          tbody.innerHTML = '<tr><td colspan="7" class="text-center muted" style="padding:24px;">Kayıtlı baseline bulunmuyor.</td></tr>';
          return;
        }

        tbody.innerHTML = baselines.map(b => {
          const statusBadge = b.status === 'approved'
            ? '<span class="badge badge--success">Onaylandı</span>'
            : (b.status === 'pending_approval' ? '<span class="badge badge--warn">Onay Bekliyor</span>' : '<span class="badge badge--muted">Geçersiz</span>');

          return `
            <tr>
              <td><code class="mono text-xs">${esc(b.path)}</code></td>
              <td><code class="mono text-xs" title="${esc(b.sha256)}">${esc(b.sha256.substring(0, 16))}…</code></td>
              <td>${esc(b.size)} B</td>
              <td>${statusBadge}</td>
              <td><small class="muted">${esc(b.created_by)}</small></td>
              <td><small class="muted">${esc(b.approved_by || '—')}</small></td>
              <td style="text-align:right;">
                <div style="display:inline-flex;gap:4px;">
                  <button class="btn btn--xs btn--secondary" data-prot-verify-base="${esc(b.path)}">Doğrula</button>
                  ${b.status === 'pending_approval' && can('protection.manage') ? `<button class="btn btn--xs btn--primary" data-prot-approve-base="${b.id}">Onayla</button>` : ''}
                </div>
              </td>
            </tr>
          `;
        }).join('');
      } catch (err) {
        tbody.innerHTML = `<tr><td colspan="7" class="text-center text-warn" style="padding:24px;">Hata: ${esc(err.message || 'Baselines yüklenemedi.')}</td></tr>`;
      }
    },

    async approveBaseline(id) {
      const ok = await dialog({
        title: 'Baseline Değerini Onayla',
        message: 'Bu dosyanın güncel hash ve boyut değerini güvenli referans (baseline) olarak onaylıyor musunuz?',
        confirmText: 'Onayla',
        cancelText: 'Vazgeç',
        tone: 'primary',
        iconName: 'shield-check',
      });
      if (!ok) return;
      try {
        await Api.post('integrity/baselines/approve', { id });
        toast('Baseline onaylandı.');
        this.loadBaselines();
      } catch (err) {
        alert('Hata: ' + (err.message || 'Onaylanamadı.'));
      }
    },

    async verifyPath(path) {
      toast('Bütünlük doğrulaması başlatıldı…');
      try {
        const res = await Api.post('integrity/verify', { path });
        if (res.status === 'match') {
          toast(`'${path}' bütünlüğü doğrulandı (Hash eşleşti).`, { type: 'success' });
        } else if (res.status === 'changed') {
          toast(`UYARI: '${path}' değişmiş! Kaynak: ${res.change_origin}`, { type: 'danger' });
        } else if (res.status === 'missing') {
          toast(`UYARI: '${path}' sunucuda bulunamadı!`, { type: 'danger' });
        } else {
          toast(`Durum: ${res.status}`);
        }
        this.refresh();
      } catch (err) {
        alert('Doğrulama hatası: ' + (err.message || 'Hata'));
      }
    },

    async loadExceptions() {
      const tbody = $('#prot-exceptions-tbody');
      if (!tbody) return;
      tbody.innerHTML = '<tr><td colspan="5" class="text-center muted" style="padding:24px;">İstisnalar yükleniyor…</td></tr>';

      try {
        const res = await Api.get('integrity/exceptions');
        const list = res.exceptions || [];
        if (!list.length) {
          tbody.innerHTML = '<tr><td colspan="5" class="text-center muted" style="padding:24px;">Kayıtlı istisna bulunmuyor.</td></tr>';
          return;
        }

        tbody.innerHTML = list.map(e => `
          <tr>
            <td><code class="mono text-xs">${esc(e.path)}</code></td>
            <td>${e.is_game_dynamic ? '<span class="badge badge--info">Dinamik Oyun Dosyası</span>' : '<span class="badge badge--muted">Standart</span>'}</td>
            <td><span class="text-sm">${esc(e.reason)}</span></td>
            <td><small class="muted">${esc(e.created_by)}</small></td>
            <td style="text-align:right;">
              ${can('protection.manage') ? `<button class="btn btn--xs btn--danger" data-prot-del-exc="${e.id}">Sil</button>` : '—'}
            </td>
          </tr>
        `).join('');
      } catch (err) {
        tbody.innerHTML = `<tr><td colspan="5" class="text-center text-warn" style="padding:24px;">Hata: ${esc(err.message || 'İstisnalar yüklenemedi.')}</td></tr>`;
      }
    },

    async deleteException(id) {
      const ok = await dialog({
        title: 'İstisna Kuralı Silinsin mi?',
        message: 'Bu istisna kuralı silindiğinde dosya yeniden bütünlük denetimine tabi tutulacaktır.',
        confirmText: 'Evet, Sil',
        cancelText: 'Vazgeç',
        tone: 'danger',
        iconName: 'trash',
      });
      if (!ok) return;
      try {
        await Api.post('integrity/exceptions/delete', { id });
        toast('İstisna kuralı silindi.');
        this.loadExceptions();
      } catch (err) {
        alert('Hata: ' + (err.message || 'Silinemedi.'));
      }
    }
  };
  window.Prot = Prot;

  /* =====================================================================
     Users (admin)
     ===================================================================== */
  const Users = {
    list: [],
    auditBefore: 0,
    async load() {
      try {
        const r = await Api.get('users');
        this.list = r.users;
        this.render();
      } catch (e) { fail(e); }
    },
    tab(name) {
      $$('#users-tabs button').forEach(b => b.classList.toggle('is-active', b.dataset.utab === name));
      $('#users-list').hidden = name !== 'list';
      $('#users-audit').hidden = name !== 'audit';
      if (name === 'audit') this.loadAudit(1);
    },
    render() {
      $('#users-body').innerHTML = this.list.map(u => {
        const sec = [
          u.totp_enabled ? '<span class="badge badge--success">2FA</span>' : '<span class="badge badge--outline">2FA yok</span>',
          u.google_linked ? '<span class="badge badge--info">Google</span>' : '',
          u.locked ? '<span class="badge badge--danger">Kilitli</span>' : '',
          !u.is_active ? '<span class="badge badge--danger">Devre dışı</span>' : '',
          u.must_change_password ? '<span class="badge badge--warning">Şifre değişecek</span>' : '',
        ].join(' ');
        const roleTone = { admin: 'primary', operator: 'info', viewer: 'neutral' }[u.role];
        return `<tr class="${u.is_active ? '' : 'is-muted'}" data-uid="${u.id}">
          <td><div class="user-cell">${avatarHTML(u)}<div><strong>${esc(u.display_name)}${u.id === ME.id ? ' <span class="muted sm">(siz)</span>' : ''}</strong><small class="mono">${esc(u.username)}${u.email ? ' · ' + esc(u.email) : ''}</small></div></div></td>
          <td><span class="badge badge--${roleTone}">${esc(u.role_label)}</span></td>
          <td class="hide-sm">${sec}</td>
          <td class="hide-md muted">${u.last_login_at ? `${timeAgo(u.last_login_at)}<br><span class="mono sm">${esc(maskIpText(u.last_login_ip) || '')}</span>` : 'Hiç giriş yapmadı'}</td>
          <td class="ta-r"><button class="icon-btn icon-btn--sm" data-umenu="${u.id}" aria-label="${esc(u.display_name)} işlemleri" aria-haspopup="menu">${icon('more')}</button></td>
        </tr>`;
      }).join('');
    },
    auditPage: 1,
    auditPerPage: 20,
    async loadAudit(page = 1) {
      this.auditPage = page;
      const list = $('#audit-list');
      const bar = $('#audit-pagination');
      list.innerHTML = '<div class="audit__loading"><span class="spinner"></span></div>';
      try {
        const r = await Api.get('audit', { page: this.auditPage, limit: this.auditPerPage });
        const html = (r.entries || []).map(e => `<div class="audit__row">${avatarHTML({ display_name: e.display_name || e.username || 'Sistem', avatar_url: e.avatar_url, initials: (e.display_name || e.username || '?').slice(0, 2).toUpperCase() }, 'avatar--sm')}
          <div class="audit__main"><p><strong>${esc(e.display_name || e.username || 'Sistem')}</strong> ${esc(ACTION_TEXT[e.action] || e.action)}${e.target ? ` <code class="act-target">${esc(maskIpText(e.target))}</code>` : ''}</p>
          <small><span class="badge badge--outline">${esc(e.action)}</span> ${e.ip ? '· ' + esc(maskIpText(e.ip)) : ''}</small></div>
          <time title="${new Date(e.created_at * 1000).toLocaleString('tr-TR')}">${timeAgo(e.created_at)}</time></div>`).join('');
        list.innerHTML = html || '<div class="audit__loading muted">Kayıt yok.</div>';
        this.renderAuditPagination(r);
      } catch (e) { fail(e); }
    },
    renderAuditPagination(r) {
      const bar = $('#audit-pagination');
      if (!bar) return;
      const total = r.total || 0;
      if (total <= 0) { bar.hidden = true; return; }
      bar.hidden = false;
      const info = $('#audit-page-info');
      const start = (r.page - 1) * r.per_page + 1;
      const end = Math.min(total, r.page * r.per_page);
      info.textContent = `Toplam ${total} işlem · Sayfa ${r.page} / ${r.total_pages || 1} (${start}-${end})`;

      const ctrl = $('#audit-page-controls');
      const totalPages = r.total_pages || 1;
      const cur = r.page || 1;
      const btns = [];

      btns.push(`<button class="page-btn" data-page="${cur - 1}" ${cur <= 1 ? 'disabled' : ''} aria-label="Önceki sayfa">‹</button>`);

      const range = [];
      for (let i = 1; i <= totalPages; i++) {
        if (i === 1 || i === totalPages || (i >= cur - 2 && i <= cur + 2)) {
          range.push(i);
        }
      }

      let prev = 0;
      for (const p of range) {
        if (prev && p - prev > 1) {
          btns.push(`<span class="page-ellipsis">…</span>`);
        }
        btns.push(`<button class="page-btn ${p === cur ? 'is-active' : ''}" data-page="${p}" ${p === cur ? 'disabled' : ''}>${p}</button>`);
        prev = p;
      }

      btns.push(`<button class="page-btn" data-page="${cur + 1}" ${cur >= totalPages ? 'disabled' : ''} aria-label="Sonraki sayfa">›</button>`);

      ctrl.innerHTML = btns.join('');
    },
  };
  $('#users-tabs').addEventListener('click', e => { const b = e.target.closest('[data-utab]'); if (b) Users.tab(b.dataset.utab); });
  $('#audit-pagination')?.addEventListener('click', e => {
    const btn = e.target.closest('[data-page]');
    if (btn && !btn.disabled) {
      const p = parseInt(btn.dataset.page, 10);
      if (p) {
        Users.loadAudit(p);
        $('#users-audit')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
      }
    }
  });

  const userModal = $('#user-modal'), userForm = $('#user-form');
  let editingUser = null;
  let passMode = 'generate';
  bindFieldErrorReset(userForm);
  function setPassMode(m) {
    passMode = m;
    $$('#um-pass-mode button').forEach(b => b.classList.toggle('is-active', b.dataset.pm === m));
    $('#um-pass-field').hidden = m !== 'manual';
    $('#um-pass-hint').textContent = {
      generate: 'Güçlü bir geçici şifre üretilir; kullanıcı ilk girişte değiştirmek zorunda olur.',
      manual: 'Kullanıcı ilk girişte şifresini değiştirmek zorunda olur.',
      google: 'Şifre yok; kullanıcı yalnızca e-postasıyla eşleşen Google hesabıyla girer. Ayarlar’da Google girişi açık olmalı.',
    }[m];
  }
  $('#um-pass-mode').addEventListener('click', e => { const b = e.target.closest('[data-pm]'); if (b) setPassMode(b.dataset.pm); });
  $('#um-name').addEventListener('input', () => {
    const u = $('#um-username');
    if (editingUser || u.dataset.touched) return;
    u.value = $('#um-name').value.toLocaleLowerCase('tr').normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/ı/g, 'i').replace(/[^a-z0-9]+/g, '.').replace(/^\.+|\.+$/g, '').slice(0, 32);
  });
  $('#um-username').addEventListener('input', e => { e.target.dataset.touched = '1'; });

  function openUserModal(u = null) {
    editingUser = u;
    userForm.reset();
    clearFieldErrors(userForm);
    delete $('#um-username').dataset.touched;
    $('#um-title').textContent = u ? `${u.display_name} düzenleniyor` : 'Kullanıcı ekle';
    $('#um-sub').textContent = u ? 'Rol ve durum değişiklikleri kullanıcının açık oturumlarını kapatır.' : 'Yeni kullanıcı, verdiğiniz rolün yetkileriyle panele girebilir.';
    $('#um-submit').textContent = u ? 'Kaydet' : 'Kullanıcıyı oluştur';
    $('#um-name').value = u?.display_name || '';
    $('#um-username').value = u?.username || '';
    $('#um-username').readOnly = !!u;
    $('#um-email').value = u?.email || '';
    $$('#um-roles input').forEach(r => { r.checked = r.value === (u?.role || 'operator'); r.disabled = !!u && u.id === ME.id; });
    $('#um-pass-block').hidden = !!u;
    $('#um-pass-field').hidden = true;
    $('#um-active-wrap').hidden = !u;
    $('#um-active').checked = u ? u.is_active : true;
    $('#um-active').disabled = !!u && u.id === ME.id;
    setPassMode('generate');
    openOverlay(userModal);
    setTimeout(() => $('#um-name').focus(), 40);
  }
  $('#user-add').addEventListener('click', () => openUserModal());
  $$('[data-close-user]').forEach(b => b.addEventListener('click', () => closeOverlay(userModal)));
  userModal.addEventListener('mousedown', e => { if (e.target === userModal) closeOverlay(userModal); });

  async function showTempPassword(user, pw) {
    await dialog({
      title: 'Geçici şifre', iconName: 'key', confirmText: 'Tamam', cancelText: 'Kopyala ve kapat',
      message: `<strong>${esc(user)}</strong> için geçici şifre. Bu şifre bir daha gösterilmeyecek; kullanıcıya güvenli bir kanaldan iletin. İlk girişte değiştirmesi istenecek.<code class="code-block code-block--big">${esc(pw)}</code>`,
    }).then(ok => { if (!ok) copyText(pw, 'Şifre panoya kopyalandı'); });
  }

  userForm.addEventListener('submit', async e => {
    e.preventDefault();
    clearFieldErrors(userForm);
    const role = $$('#um-roles input').find(r => r.checked)?.value;
    const base = { display_name: $('#um-name').value, email: $('#um-email').value, role };
    await withLoading($('button[type=submit]', userForm), async () => {
      try {
        if (editingUser) {
          await Api.post('users/update', { ...base, id: editingUser.id, is_active: $('#um-active').checked });
          toast('Kullanıcı güncellendi.', { type: 'success' });
        } else {
          const r = await Api.post('users/create', {
            ...base, username: $('#um-username').value,
            generate_password: passMode === 'generate', google_only: passMode === 'google',
            password: passMode === 'manual' ? $('#um-pass').value : undefined, must_change_password: passMode === 'manual',
          });
          closeOverlay(userModal);
          toast(`${r.user.display_name} oluşturuldu.`, { type: 'success' });
          if (r.temp_password) await showTempPassword(r.user.username, r.temp_password);
        }
        closeOverlay(userModal);
        Users.load();
      } catch (err) {
        if (err.field === 'password') err.field = 'password';
        if (!showFieldError(userForm, err)) fail(err);
      }
    });
  });

  $('#users-body').addEventListener('click', e => {
    const b = e.target.closest('[data-umenu]');
    if (!b) return;
    const u = Users.list.find(x => x.id === +b.dataset.umenu);
    const self = u.id === ME.id;
    openMenu(b, [
      { icon: 'edit', label: 'Düzenle', run: () => openUserModal(u) },
      !self && { icon: 'key', label: 'Şifreyi sıfırla', run: async () => {
        const ok = await dialog({ title: `${u.display_name} için yeni geçici şifre`, message: 'Kullanıcının açık oturumları kapanır ve ilk girişte şifresini değiştirmesi istenir.', confirmText: 'Sıfırla', tone: 'danger', iconName: 'key' });
        if (!ok) return;
        try { const r = await Api.post('users/password', { id: u.id, generate: true }); await showTempPassword(u.username, r.temp_password); Users.load(); } catch (err) { fail(err); }
      } },
      !self && u.totp_enabled && { icon: 'shield', label: '2FA’yı sıfırla', run: async () => {
        const ok = await dialog({ title: `${u.display_name} için 2FA sıfırlansın mı?`, message: 'Telefonunu kaybeden kullanıcılar için. Kullanıcı bir sonraki girişte yeniden kurabilir.', confirmText: 'Sıfırla', tone: 'danger', iconName: 'shield' });
        if (!ok) return;
        try { await Api.post('users/2fa-reset', { id: u.id }); toast('2FA sıfırlandı.', { type: 'success' }); Users.load(); } catch (err) { fail(err); }
      } },
      u.locked && { icon: 'lock', label: 'Kilidi aç', run: async () => { try { await Api.post('users/unlock', { id: u.id }); toast('Hesap kilidi açıldı.', { type: 'success' }); Users.load(); } catch (err) { fail(err); } } },
      !self && '-',
      !self && { icon: 'trash', label: 'Sil', danger: true, run: async () => {
        const ok = await dialog({ title: `${u.display_name} silinsin mi?`, message: 'Kullanıcı ve kişisel komutları kalıcı olarak silinir. Denetim kayıtları korunur. Geçici olarak engellemek için “Düzenle → Hesap etkin” seçeneğini kapatabilirsiniz.', confirmText: 'Kalıcı olarak sil', tone: 'danger', iconName: 'trash' });
        if (!ok) return;
        try { await Api.post('users/delete', { id: u.id }); toast('Kullanıcı silindi.', { type: 'success' }); Users.load(); } catch (err) { fail(err); }
      } },
    ]);
  });

    /* =====================================================================
     AutoPack (OtoPack Dağıtım Merkezi)
     ===================================================================== */
  const AutoPack = {
    _bound: false,
    status: null,
    staging: [],
    filter: 'all',
    newsData: null,

    async enter() {
      this.bindEvents();
      hydrateIcons();
      await this.loadStatus();
    },

    bindEvents() {
      if (this._bound) return;
      this._bound = true;

      // Sub tabs
      $$('[data-autopack-tab]').forEach(btn => {
        btn.addEventListener('click', () => {
          const tab = btn.dataset.autopackTab;
          $$('[data-autopack-tab]').forEach(b => b.classList.toggle('is-active', b === btn));
          $$('.autopack-tab-pane').forEach(p => p.hidden = p.id !== `autopack-view-${tab}`);
          if (tab === 'history') this.renderHistory();
          if (tab === 'news') this.loadNews();
          if (tab === 'settings') this.renderSettings();
          if (tab === 'live') { this.loadTestConfig(); this.loadTelemetry(); }
        });
      });

      // Filter buttons
      $$('[data-autopack-filter]').forEach(btn => {
        btn.addEventListener('click', () => {
          this.filter = btn.dataset.autopackFilter;
          $$('[data-autopack-filter]').forEach(b => {
            b.classList.toggle('is-active', b === btn);
            b.classList.toggle('btn--secondary', b === btn);
            b.classList.toggle('btn--ghost', b !== btn);
          });
          this.renderStagingTable();
        });
      });

      // Search input
      $('#autopack-search')?.addEventListener('input', () => this.renderStagingTable());

      // Actions
      $('#autopack-btn-scan')?.addEventListener('click', () => this.scanStaging());
      $('#autopack-btn-sync')?.addEventListener('click', () => this.syncClient());
      $('#autopack-file-zip')?.addEventListener('change', e => this.uploadZip(e));
      $('#autopack-btn-publish')?.addEventListener('click', () => this.openPublishModal());
      $('#autopack-btn-activate')?.addEventListener('click', () => this.activatePending());
      $('#ap-find-docroot')?.addEventListener('click', e => this.findDocroot(e.currentTarget));
      $('#ap-docroot-list')?.addEventListener('click', e => {
        const pick = e.target.closest('[data-docroot]');
        if (!pick) return;
        $('#ap-set-public-dir').value = pick.dataset.docroot;
        toast('Klasör seçildi. Kaydetmeyi unutma.', { type: 'info' });
      });
      $('#ap-test-refresh')?.addEventListener('click', e => this.loadTestConfig(e.currentTarget));
      $('#ap-telem-refresh')?.addEventListener('click', e => this.loadTelemetry(e.currentTarget));
      $('#ap-telem-hours')?.addEventListener('change', () => this.loadTelemetry());
      $('#ap-test-body')?.addEventListener('click', e => {
        const cp = e.target.closest('[data-ap-copy]');
        if (cp) { copyText(cp.dataset.apCopy, 'Test adresi panoya kopyalandı'); return; }
        const mk = e.target.closest('[data-ap-test-make]');
        if (mk) { this.makeTestConfig(mk.dataset.apTestMake); return; }
        if (e.target.closest('[data-ap-test-remove]')) this.removeTestConfig();
      });
      $('#autopack-publish-close')?.addEventListener('click', () => $('#autopack-publish-modal')?.close());
      $('#autopack-publish-cancel')?.addEventListener('click', () => $('#autopack-publish-modal')?.close());
      $('#autopack-publish-confirm')?.addEventListener('click', () => this.executePublish());

// Preview Modal (wired to openPreviewModal)
      $('#autopack-prev-close')?.addEventListener('click', () => $('#autopack-preview-modal')?.close());

      // Sub-tab switching (Images, Links, Texts)
      $$('[data-ap-subtab]').forEach(btn => {
        btn.addEventListener('click', () => {
          const tab = btn.dataset.apSubtab;
          $$('[data-ap-subtab]').forEach(b => {
            const active = b === btn;
            b.classList.toggle('is-active', active);
            b.style.borderBottom = active ? '2px solid var(--accent)' : 'none';
            b.style.color = active ? 'var(--text)' : 'var(--muted)';
          });
          $$('.ap-subtab-pane').forEach(p => {
            p.hidden = p.id !== `ap-tab-${tab}`;
          });
        });
      });

      // File upload handler for launcher images (logo, sag, sol, arka)
      $$('[data-ap-upload]').forEach(input => {
        input.addEventListener('change', async () => {
          const file = input.files?.[0];
          if (!file) return;
          const target = input.dataset.apUpload;

          // Local instant preview
          const reader = new FileReader();
          reader.onload = ev => {
            const dataUrl = ev.target.result;
            const thumb = $(`#ap-thumb-${target}`);
            if (thumb) thumb.src = dataUrl;
            this.updateLivePreview();
          };
          reader.readAsDataURL(file);

          // Server upload
          const formData = new FormData();
          formData.append('target', target);
          formData.append('file', file);

          try {
            const res = await Api.upload('autopack/image', formData);
            if (res.ok) {
              toast(`${target} görseli başarıyla güncellendi.`, { type: 'success' });
              this.updateLivePreview();
            } else {
              toast(res.error || 'Görsel yüklenemedi.', { type: 'error' });
            }
          } catch (err) {
            fail(err, 'Görsel Yükleme');
          }
        });
      });

      // News form & items
      $('#autopack-news-form')?.addEventListener('submit', e => {
        e.preventDefault();
        this.saveNews();
      });
      // Real-time typing live preview
      $('#autopack-news-form')?.addEventListener('input', () => this.updateLivePreview());

      $('#ap-news-skin-select')?.addEventListener('change', () => {
        const isCustom = $('#ap-news-skin-select')?.value === 'custom';
        const box = $('#ap-news-custom-box');
        if (box) box.hidden = !isCustom;
        this.updateLivePreview();
      });

      $('#ap-news-upload-file')?.addEventListener('change', e => {
        const file = e.target.files?.[0];
        if (file) {
          const reader = new FileReader();
          reader.onload = ev => {
            const val = ev.target.result;
            const ta = $('#ap-news-custom-html');
            if (ta) ta.value = val;
            const sel = $('#ap-news-skin-select');
            if (sel) sel.value = 'custom';
            const box = $('#ap-news-custom-box');
            if (box) box.hidden = false;
            this.updateLivePreview();
            toast('Özel HTML şablonu yüklendi ve canlı önizlendi.', { type: 'success' });
          };
          reader.readAsText(file);
        }
      });

      // Preview Frame Mode toggles
      $('#ap-preview-mode-frame')?.addEventListener('click', () => {
        const shell = $('#ap-simulated-shell');
        const bottom = $('#ap-simulated-bottom');
        const holder = $('#ap-iframe-holder');
        if (shell) shell.hidden = false;
        if (bottom) bottom.hidden = false;
        // Yükseklik ölçeğe göre hesaplanır: dar ekranda sabit 550px koca bir boşluk bırakıyordu.
        if (holder) this.fitPreviewFrame(548);
        $('#ap-preview-mode-frame')?.classList.add('is-active', 'btn--secondary');
        $('#ap-preview-mode-frame')?.classList.remove('btn--ghost');
        $('#ap-preview-mode-raw')?.classList.remove('is-active', 'btn--secondary');
        $('#ap-preview-mode-raw')?.classList.add('btn--ghost');
      });

      $('#ap-preview-mode-raw')?.addEventListener('click', () => {
        const shell = $('#ap-simulated-shell');
        const bottom = $('#ap-simulated-bottom');
        const holder = $('#ap-iframe-holder');
        if (shell) shell.hidden = true;
        if (bottom) bottom.hidden = true;
        if (holder) this.fitPreviewFrame(640);
        $('#ap-preview-mode-raw')?.classList.add('is-active', 'btn--secondary');
        $('#ap-preview-mode-raw')?.classList.remove('btn--ghost');
        $('#ap-preview-mode-frame')?.classList.remove('is-active', 'btn--secondary');
        $('#ap-preview-mode-frame')?.classList.add('btn--ghost');
      });

      const openPreviewModal = () => {
        const modal = $('#autopack-preview-modal');
        if (modal) {
          modal.showModal();
          this.updateLivePreview();
        }
      };
      $('#ap-preview-btn-modal')?.addEventListener('click', openPreviewModal);
      $('#autopack-btn-preview')?.addEventListener('click', openPreviewModal);
      // Mobilde adres çubuğu açılıp kapandıkça resize sık tetiklenir; tek kareye toplanır.
      let fitPending = false;
      window.addEventListener('resize', () => {
        if (fitPending) return;
        fitPending = true;
        requestAnimationFrame(() => { fitPending = false; this.fitPreviewFrame(); });
      });

      $('#ap-news-refresh-iframe')?.addEventListener('click', () => {
        const frame = $('#ap-news-preview-frame');
        if (frame) frame.src = '/index.html?t=' + Date.now();
      });
      $('#ap-news-add-item')?.addEventListener('click', () => this.addNewsItemRow());

      // Settings form
      $('#autopack-settings-form')?.addEventListener('submit', e => {
        e.preventDefault();
        this.saveSettings();
      });

      // History rollback event delegation
      $('#autopack-history-tbody')?.addEventListener('click', e => {
        const btn = e.target.closest('[data-autopack-rollback]');
        if (btn) this.rollback(btn.dataset.autopackRollback);
      });
    },

    async loadStatus() {
      try {
        const res = await Api.get('autopack/status');
        if (!res.status) {
          toast(res.error || 'AutoPack durumu alınamadı.', { type: 'error' });
          return;
        }
        this.status = res.status;
        this.staging = res.status.scan?.files || [];
        this.renderMetrics();
        this.renderStagingTable();
      } catch (err) {
        fail(err);
      }
    },

    renderMetrics() {
      if (!this.status) return;
      const s = this.status;

      if ($('#autopack-metric-version')) {
        $('#autopack-metric-version').textContent = s.active_version ? 'v' + s.active_version : 'Henüz Yok';
      }
      if ($('#autopack-metric-date')) {
        $('#autopack-metric-date').textContent = 'Yayınlanma: ' + (s.last_published_fmt || 'Henüz yapılmadı');
      }

      // Hazırlanmış ama henüz canlıya alınmamış sürüm: oyuncular bunu göremez.
      const pending = (s.pending_version || '').trim();
      const pendingBadge = $('#autopack-metric-pending');
      const activateBtn = $('#autopack-btn-activate');
      const canActivate = pending !== '' && pending !== s.active_version && s.pending_ready;
      if (pendingBadge) {
        pendingBadge.hidden = !canActivate;
        pendingBadge.textContent = canActivate ? `v${pending} onay bekliyor` : 'Onay bekliyor';
      }
      if (activateBtn) {
        activateBtn.hidden = !canActivate;
        if (canActivate) {
          activateBtn.querySelector('span').textContent = `v${pending} Canlıya Al`;
        }
      }
      const sm = s.scan?.summary || {};
      if ($('#autopack-metric-staging')) {
        $('#autopack-metric-staging').textContent = sm.total_files || 0;
      }
      if ($('#autopack-metric-staging-sub')) {
        $('#autopack-metric-staging-sub').textContent = (sm.added || 0) + ' yeni, ' + (sm.modified || 0) + ' değişen';
      }
      const latestHist = s.history?.[0];
      if ($('#autopack-metric-published')) {
        $('#autopack-metric-published').textContent = latestHist?.total_files || 0;
      }
      if ($('#autopack-metric-size-badge')) {
        $('#autopack-metric-size-badge').textContent = fmtBytes(latestHist?.total_lz_bytes || 0);
      }
      if ($('#autopack-metric-url')) {
        const cleanBase = (s.base_url || '/').replace(/\/+$/, '') + '/';
        $('#autopack-metric-url').textContent = cleanBase;
        $('#autopack-metric-url').title = cleanBase + 'metin2torrent.config.xml';
      }
      if ($('#autopack-metric-config-link')) {
        const cleanBase = (s.base_url || '/').replace(/\/+$/, '') + '/';
        $('#autopack-metric-config-link').href = cleanBase + 'metin2torrent.config.xml';
      }

      this.renderSettings();
    },

    async scanStaging(passive = false) {
      const btn = $('#autopack-btn-scan');
      try {
        if (!passive && btn) btn.disabled = true;
        const res = await Api.post('autopack/scan');
        if (res.scan) {
          this.staging = res.scan.files || [];
          this.renderStagingTable();
          const sm = res.scan.summary || {};
          if ($('#autopack-metric-staging')) $('#autopack-metric-staging').textContent = sm.total_files || 0;
          if ($('#autopack-metric-staging-sub')) {
            $('#autopack-metric-staging-sub').textContent = (sm.added || 0) + ' yeni, ' + (sm.modified || 0) + ' değişen';
          }
          if (!passive) {
            toast('Staging tarandı: ' + (sm.total_files || 0) + ' dosya (' + (sm.modified || 0) + ' değişen, ' + (sm.added || 0) + ' yeni)', { type: 'success' });
          }
        }
      } catch (err) {
        if (!passive) fail(err);
      } finally {
        if (!passive && btn) btn.disabled = false;
      }
    },

    async syncClient() {
      const btn = $('#autopack-btn-sync');
      await withLoading(btn, async () => {
        try {
          const client_path = ($('#ap-set-client-path')?.value || '').trim();
          const res = await Api.post('autopack/sync', client_path ? { client_path } : {});
          if (res.ok) {
            toast(res.message || 'Client klasöründen dosyalar senkronize edildi.', { type: 'success' });
            await this.loadStatus();
          } else {
            toast(res.error || 'Senkronizasyon başarısız.', { type: 'error' });
          }
        } catch (err) {
          fail(err, 'Senkronizasyon Hatası');
        }
      });
    },

    async uploadZip(e) {
      const files = Array.from(e.target.files || []);
      if (!files.length) return;
      const lbl = $('#autopack-btn-upload-zip-lbl');
      const span = lbl?.querySelector('span');
      const origText = span ? span.textContent : 'Zip / Dosya Yükle';
      const CHUNK_SIZE = 1536 * 1024; // 1.5 MB dilimler (PHP 2M upload_max_filesize ve Cloudflare 100M sınırını aşar)

      await withLoading(lbl, async () => {
        try {
          let totalBytes = files.reduce((acc, f) => acc + (f.size || 0), 0);
          let sentBytes = 0;
          let lastMsg = '';

          for (const file of files) {
            const totalChunks = Math.max(1, Math.ceil(file.size / CHUNK_SIZE));
            const uploadId = 'ap_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 10);
            const relName = file.webkitRelativePath || file.name;

            for (let idx = 0; idx < totalChunks; idx++) {
              const start = idx * CHUNK_SIZE;
              const end = Math.min(file.size, start + CHUNK_SIZE);
              const blob = file.slice(start, end);

              const fd = new FormData();
              fd.append('upload_id', uploadId);
              fd.append('name', relName);
              fd.append('index', String(idx));
              fd.append('total', String(totalChunks));
              fd.append('chunk', blob, file.name);

              const res = await Api.upload('autopack/upload-chunk', fd, (loaded) => {
                if (span && totalBytes > 0) {
                  const pct = Math.min(99, Math.floor(((sentBytes + loaded) / totalBytes) * 100));
                  span.textContent = `%${pct} Yükleniyor…`;
                }
              });

              sentBytes += (end - start);
              if (res?.message) lastMsg = res.message;
            }
          }

          toast(lastMsg || `${files.length} dosya başarıyla Staging dizinine eklendi.`, { type: 'success' });
          await this.loadStatus();
        } catch (err) {
          fail(err, 'Dosya / ZIP Yükleme Hatası');
        } finally {
          if (span) span.textContent = origText;
          e.target.value = '';
        }
      });
    },

    renderStagingTable() {
      const tbody = $('#autopack-staging-tbody');
      if (!tbody) return;

      const q = ($('#autopack-search')?.value || '').trim().toLowerCase();
      let list = this.staging || [];

      // Filter
      if (this.filter === 'changed') {
        list = list.filter(f => f.status === 'new' || f.status === 'added' || f.status === 'modified');
      } else if (this.filter === 'unchanged') {
        list = list.filter(f => f.status === 'unchanged');
      } else if (this.filter === 'deleted') {
        list = list.filter(f => f.status === 'deleted');
      }

      // Search
      if (q) {
        list = list.filter(f => f.path.toLowerCase().includes(q));
      }

      // Summary label
      if ($('#autopack-filter-summary')) {
        $('#autopack-filter-summary').textContent = `Gösterilen: ${list.length} dosya`;
      }
      if ($('#autopack-staging-total-info')) {
        const totalSize = list.reduce((a, b) => a + (b.size || 0), 0);
        $('#autopack-staging-total-info').textContent = `${list.length} dosya • Toplam: ${fmtBytes(totalSize)}`;
      }

      if (!list.length) {
        tbody.innerHTML = `<tr><td colspan="6" class="muted text-center" style="padding:24px;">Kriterlere uygun dosya bulunamadı.</td></tr>`;
        return;
      }

      const statusBadges = {
        new: '<span class="badge badge--success">Yeni</span>',
        added: '<span class="badge badge--success">Yeni</span>',
        modified: '<span class="badge badge--warning">Değişti</span>',
        unchanged: '<span class="badge badge--muted">Aynı</span>',
        deleted: '<span class="badge badge--danger">Silindi</span>',
      };

      tbody.innerHTML = list.map(f => {
        const badge = statusBadges[f.status] || '<span class="badge">-</span>';
        const crc = f.crc32 ? `<code class="mono" style="font-size:11px;">${esc(f.crc32)}</code>` : '<span class="muted">-</span>';
        const mtime = f.mtime ? new Date(f.mtime * 1000).toLocaleString('tr-TR') : '-';
        return `
          <tr>
            <td>${badge}</td>
            <td><strong class="mono" style="font-size:12px;">${esc(f.path)}</strong></td>
            <td class="mono sm">${fmtBytes(f.size || 0)}</td>
            <td>${crc}</td>
            <td class="muted sm">${esc(mtime)}</td>
            <td style="text-align:right;">
              <span class="muted sm" title="mt2lz ile LZO1X paketlenir">AutoPack</span>
            </td>
          </tr>
        `;
      }).join('');
    },

    /**
     * Hazırlanan sürümü oyunculara açar. Yalnızca crcversion değişir; dosyalar zaten yerinde.
     */
    async activatePending() {
      const version = (this.status?.pending_version || '').trim();
      if (!version) { return; }

      const ok = await dialog({
        title: 'Sürümü canlıya al',
        confirmText: 'Canlıya Al',
        tone: 'primary',
        iconName: 'check-circle',
        message: `<strong>v${esc(version)}</strong> oyunculara açılacak. Launcher'ı açan herkes güncellemeyi görüp indirecek.`
          + `<br><span class="muted sm">Sorun çıkarsa Geçmiş sekmesinden önceki sürümü seçerek anında geri alabilirsiniz.</span>`,
      });
      if (!ok) { return; }

      const btn = $('#autopack-btn-activate');
      if (btn) btn.disabled = true;
      try {
        const res = await Api.post('autopack/activate', { version });
        toast(res.message || `v${version} canlıya alındı.`, { type: 'success', timeout: 8000 });
        await this.loadStatus();
      } catch (err) {
        fail(err, 'Canlıya alma hatası');
      } finally {
        if (btn) btn.disabled = false;
      }
    },

    openPublishModal() {
      const modal = $('#autopack-publish-modal');
      if (!modal) return;

      const cur = this.status?.active_version || '0.0.0.1';
      const parts = cur.split('.').map(n => parseInt(n, 10) || 0);
      while (parts.length < 4) parts.push(0);
      parts[3]++;
      const nextVer = parts.join('.');

      if ($('#autopack-pub-version')) $('#autopack-pub-version').value = nextVer;
      if ($('#autopack-pub-changelog')) $('#autopack-pub-changelog').value = '';

      const changedCount = (this.staging || []).filter(f => f.status === 'new' || f.status === 'modified').length;
      const totalCount = (this.staging || []).length;
      if ($('#autopack-publish-summary')) {
        $('#autopack-publish-summary').innerHTML = `
          <strong>Yayın Özeti:</strong><br>
          • Toplam dosya: <strong>${totalCount}</strong><br>
          • Sıkıştırılacak (Yeni / Değişen): <strong>${changedCount}</strong> dosya<br>
          • Değişmeyen dosyalar önceki sürümden doğrudan devralınacak (önbellek korunur).
        `;
      }
      if ($('#autopack-publish-progress')) $('#autopack-publish-progress').hidden = true;

      modal.showModal();
    },

    async executePublish() {
      const version = ($('#autopack-pub-version')?.value || '').trim();
      const changelog = ($('#autopack-pub-changelog')?.value || '').trim();

      if (!/^\d+\.\d+\.\d+\.\d+$/.test(version)) {
        toast('Sürüm 4 haneli Torrent formatında olmalıdır (Örn: 0.0.0.2)', { type: 'warning' });
        return;
      }

      const btn = $('#autopack-publish-confirm');
      const progressBox = $('#autopack-publish-progress');
      const bar = $('#autopack-publish-bar');
      const statusText = $('#autopack-publish-status-text');

      if (progressBox) progressBox.hidden = false;
      if (bar) bar.style.width = '30%';
      if (statusText) statusText.textContent = 'mt2lz (LZO1X) ile sıkıştırılıyor ve crclist üretiliyor…';
      if (btn) btn.disabled = true;

      /*
       * Yayın parça parça yürütülür: client paketi gigabaytlarca olabilir ve tek bir istek
       * zaman aşımına düşer. start ile iş kurulur, ardından bitene kadar step çağrılır;
       * yüzde gerçek işlenen bayt miktarından gelir, uydurma değil.
       */
      const setProgress = (p) => {
        if (!p) return;
        if (bar) bar.style.width = Math.max(2, p.percent || 0) + '%';
        if (!statusText) return;
        const current = p.current ? ` · ${p.current}` : '';
        statusText.textContent = p.finished
          ? 'Paketleme tamamlandı, onay bekliyor.'
          : `%${p.percent || 0} · ${p.done_size_fmt || '0 B'} / ${p.total_size_fmt || '?'}`
            + ` · ${p.done_files || 0}/${p.total_files || 0} dosya${current}`;
      };

      try {
        const started = await Api.post('autopack/publish/start', { version, changelog });
        setProgress(started);

        let res = null;
        // Her step kendi süre bütçesi kadar çalışır ve kaldığı yerden devam eder.
        for (let guard = 0; guard < 100000; guard++) {
          res = await Api.post('autopack/publish/step', {});
          setProgress(res);
          if (res.finished) break;
        }

        if (res && res.finished) {
          if (bar) bar.style.width = '100%';
          toast(res.message || `v${version} paketlendi ve onay bekliyor.`, { type: 'success', timeout: 8000 });
          setTimeout(() => {
            $('#autopack-publish-modal')?.close();
            this.loadStatus();
            // Refresh iframe
            const frame = $('#ap-news-preview-frame');
            if (frame) frame.src = '/index.html?t=' + Date.now();
          }, 800);
        } else {
          toast('Yayınlama tamamlanamadı.', { type: 'error' });
        }
      } catch (err) {
        if (statusText) {
          statusText.textContent = 'Yayın yarıda kaldı. Aynı sürümle yeniden başlatırsanız '
            + 'tamamlanmış dosyalar korunur, kaldığı yerden devam eder.';
        }
        fail(err, 'Yayınlama Hatası');
      } finally {
        if (btn) btn.disabled = false;
      }
    },

    /**
     * Yayın klasörü adaylarını bulur.
     *
     * Paylaşımlı barındırmada SSH ya da Plesk komut satırı çoğu zaman yoktur; gerek de yok:
     * panel o sunucuda çalıştığı için kendi mutlak yolunu biliyor ve komşu alan adı
     * klasörlerini listeleyebiliyor.
     */
    async findDocroot(btn) {
      const box = $('#ap-docroot-list');
      if (!box) return;
      await withLoading(btn, async () => {
        try {
          const r = await Api.get('autopack/docroot-candidates');
          const usable = (r.candidates || []).filter(c => c.selectable);
          box.innerHTML = `
            <div class="notice">${icon('info')}<div>
              <div class="muted sm">Panel şurada çalışıyor:</div>
              <code class="code-block">${esc(r.panel_dir)}</code>
              <div class="muted sm">${esc(r.hint)}</div>
            </div></div>
            ${r.note ? `<div class="notice notice--warning">${icon('alert')}<div>${esc(r.note)}</div></div>` : ''}
            ${usable.length ? usable.map(c => `<div class="b-art">
                <span class="b-art__icon">${icon(c.looks_like_patcher ? 'package' : 'folder')}</span>
                <div class="b-art__main"><strong class="mono">${esc(c.name)}</strong>
                  <small class="muted mono">${esc(c.path)}</small>
                  <small class="muted">${c.writable ? 'yazılabilir' : '<b>yazılamıyor</b>'}`
                  + `${c.looks_like_patcher ? ' · patcher dosyaları var' : ''}`
                  + `${c.has_index ? ' · web sitesi' : ''}${c.is_current ? ' · <b>şu anki seçim</b>' : ''}</small></div>
                <div class="b-art__acts">
                  <button type="button" class="btn btn--secondary btn--sm" data-docroot="${esc(c.path)}"${c.writable ? '' : ' disabled title="Bu klasöre yazılamıyor"'}>${icon('check')}Seç</button>
                </div>
              </div>`).join('')
              : `<div class="log__empty">Kullanılabilir komşu klasör bulunamadı. Patcher için Plesk'ten bir alt alan adı oluşturup (ör. patcher.alanadiniz.com) tekrar deneyin, ya da yolu elle girin.</div>`}`;
          hydrateIcons(box);
        } catch (e) { fail(e); }
      });
    },

    /* ---------- test kanalı & telemetri ---------- */

    /**
     * Test launcher'ının hangi sürümü gördüğünü gösterir.
     * Oyuncuların config'i bu işlemlerden etkilenmez.
     */
    async loadTestConfig(btn) {
      const body = $('#ap-test-body');
      if (!body) return;
      const run = async () => {
        try {
          const st = await Api.get('autopack/test-config');
          const pending = this.status?.pending_version || '';
          const active = this.status?.active_version || '';
          body.innerHTML = `
            ${st.exists ? `<div class="notice notice--ok">${icon('check-circle')}<div>
                <strong>Test yapılandırması açık — v${esc(st.version)}</strong>
                <div class="muted sm">Test launcher'ın bu sürümü görüyor. Oyuncular${active ? ' v' + esc(active) : 'ki sürüm'}de kalmaya devam ediyor.</div>
              </div></div>` : `<div class="notice">${icon('info')}<div>
                <strong>Test yapılandırması yok.</strong>
                <div class="muted sm">Onay bekleyen bir sürüm varsa aşağıdan test yapılandırması oluşturup canlıya almadan deneyebilirsin.</div>
              </div></div>`}
            <div class="setting-row">
              <div><strong>Test launcher adresi</strong>
                <p class="muted sm">Test launcher'ının (ya da patcher exe'sinin) yapılandırma adresi olarak bunu kullan:</p>
                <code class="code-block">${esc(st.url || '')}</code></div>
              <div class="b-actions">
                <button type="button" class="btn btn--secondary btn--sm" data-ap-copy="${esc(st.url || '')}">${icon('copy')}Kopyala</button>
              </div>
            </div>
            <div class="b-actions" style="margin-top:12px;">
              ${pending ? `<button type="button" class="btn btn--primary btn--sm" data-ap-test-make="${esc(pending)}">${icon('play-circle')}v${esc(pending)} için test yapılandırması oluştur</button>` : ''}
              ${active ? `<button type="button" class="btn btn--secondary btn--sm" data-ap-test-make="${esc(active)}">${icon('rotate-ccw')}Testi canlı sürüme (v${esc(active)}) çevir</button>` : ''}
              ${st.exists ? `<button type="button" class="btn btn--ghost btn--sm" data-ap-test-remove>${icon('trash')}Test yapılandırmasını kaldır</button>` : ''}
            </div>
            ${!pending && !active ? `<p class="muted sm" style="margin-top:8px;">Henüz paketlenmiş bir sürüm yok.</p>` : ''}`;
          hydrateIcons(body);
        } catch (e) { fail(e); }
      };
      btn ? await withLoading(btn, run) : await run();
    },

    async makeTestConfig(version) {
      try {
        const r = await Api.post('autopack/test-config', { version });
        toast(`Test yapılandırması v${r.version} sürümünü gösteriyor. Oyuncuların config'i değişmedi.`, { type: 'success', timeout: 9000 });
        this.loadTestConfig();
      } catch (e) { fail(e); }
    },

    async removeTestConfig() {
      try {
        await Api.post('autopack/test-config/remove', {});
        toast('Test yapılandırması kaldırıldı.', { type: 'success' });
        this.loadTestConfig();
      } catch (e) { fail(e); }
    },

    /**
     * Patcher erişim kaydından: kaç oyuncu hangi sürümü çekti, indirmeler tamamlandı mı.
     */
    async loadTelemetry(btn) {
      const body = $('#ap-telem-body');
      if (!body) return;
      const hours = Number($('#ap-telem-hours')?.value || 24);
      const run = async () => {
        try {
          const t = await Api.get('autopack/telemetry', { hours });
          if (!t.available) {
            body.innerHTML = `<div class="notice notice--warning">${icon('alert')}<div>
              <strong>Erişim kaydı okunamadı.</strong>
              <div class="muted sm">${esc(t.reason || '')}</div></div></div>`;
            hydrateIcons(body);
            return;
          }
          const rows = (t.versions || []).map(v => `<tr>
              <td><strong class="mono">v${esc(v.version)}</strong>${v.version === t.active_version ? ' <span class="badge badge--success">canlı</span>' : ''}${v.version === t.pending_version ? ' <span class="badge badge--warning">onay bekliyor</span>' : ''}</td>
              <td><strong>${v.clients}</strong></td>
              <td>${v.crclist_hits}</td>
              <td>${v.file_hits}</td>
              <td>${v.errors ? `<span class="text-warn">${v.errors}</span>` : '0'}</td>
              <td class="mono sm">${fmtBytes(v.bytes)}</td>
            </tr>`).join('');
          body.innerHTML = `
            <div class="ap-stat-row">
              <div><div class="label">Launcher açılışı</div><strong>${t.launcher_clients}</strong> <span class="muted sm">ayrı istemci / ${t.launcher_opens} istek</span></div>
              <div><div class="label">Toplam trafik</div><strong>${esc(t.size_fmt)}</strong></div>
              <div><div class="label">Yarıda kalan yanıt</div><strong>${t.partial_responses}</strong></div>
              <div><div class="label">Hata</div><strong${t.errors ? ' class="text-warn"' : ''}>${t.errors}</strong></div>
            </div>
            ${rows ? `<div class="table-wrap"><table class="table"><thead><tr><th>Sürüm</th><th>İstemci</th><th>crclist</th><th>Dosya</th><th>Hata</th><th>Trafik</th></tr></thead><tbody>${rows}</tbody></table></div>`
              : `<div class="log__empty">Bu aralıkta patcher isteği yok.</div>`}
            ${t.errors ? `<div class="notice notice--warning" style="margin-top:12px;">${icon('alert')}<div><strong>${t.errors} istek hata aldı.</strong>
              <div class="muted sm">Genelde eksik dosya (404) demektir: crclist'te olup yayın klasörüne çıkmamış bir dosya olabilir. Yayını yeniden çalıştırmak bunu düzeltir.</div></div></div>` : ''}
            <p class="muted sm" style="margin-top:10px;">Kaynak: <code>${esc(t.log)}</code>${t.truncated ? ' · yalnızca kaydın sonu okundu' : ''}</p>`;
          hydrateIcons(body);
        } catch (e) { fail(e); }
      };
      btn ? await withLoading(btn, run) : await run();
    },

    renderHistory() {
      const tbody = $('#autopack-history-tbody');
      if (!tbody) return;

      const history = this.status?.history || [];
      if (!history.length) {
        tbody.innerHTML = `<tr><td colspan="6" class="muted text-center" style="padding:24px;">Henüz yayınlanmış sürüm kaydı bulunmuyor.</td></tr>`;
        return;
      }

      const activeVer = this.status?.active_version;

      tbody.innerHTML = history.map(h => {
        const isCurrent = h.version === activeVer;
        const badge = isCurrent
          ? '<span class="badge badge--success">Aktif Sürüm</span>'
          : `<button type="button" class="btn btn--sm btn--secondary" data-autopack-rollback="${esc(h.version)}"><i data-i="rotate-ccw"></i>Geri Al</button>`;

        return `
          <tr>
            <td><strong class="mono" style="font-size:14px;color:var(--text);">v${esc(h.version)}</strong></td>
            <td class="muted sm">${esc(h.published_date || h.created_at || '-')}</td>
            <td><strong>${h.total_files || h.file_count || 0}</strong> dosya</td>
            <td class="mono sm">${fmtBytes(h.total_lz_bytes || h.total_bytes || 0)}</td>
            <td class="sm">${esc(h.changelog || 'Not girilmemiş.')}</td>
            <td style="text-align:right;">${badge}</td>
          </tr>
        `;
      }).join('');
      hydrateIcons(tbody);
    },

    async rollback(version) {
      const ok = await dialog({
        title: `v${version} Sürümüne Geri Alınsın mı?`,
        tone: 'danger',
        iconName: 'rotate-ccw',
        confirmText: 'Sürümü Geri Al',
        message: `Yama dağıtımı <strong>v${esc(version)}</strong> sürümüne döndürülecektir.<br><br>
          <code class="mono">metin2torrent.config.xml</code> bu sürüme yönlendirilecek ve oyuncular bu sürümün dosyalarını alacaktır.`,
      });
      if (!ok) return;

      try {
        toast(`v${version} sürümüne dönülüyor…`);
        const res = await Api.post('autopack/rollback', { version });
        if (res.ok) {
          toast(res.message || `v${version} sürümüne geri alındı.`, { type: 'success' });
          await this.loadStatus();
          this.renderHistory();
        } else {
          toast(res.error || 'Geri alma başarısız.', { type: 'error' });
        }
      } catch (err) {
        fail(err);
      }
    },

    getFormData() {
      const skin = $('#ap-news-skin-select')?.value || 'official';
      const custom_html = $('#ap-news-custom-html')?.value || '';
      const server_status = ($('#ap-news-server-status')?.value || '').trim() || 'ONLINE (Kararlı)';
      const banner_title = ($('#ap-news-banner-title')?.value || '').trim() || 'ŞAN VE ŞÖHRET İÇİN SAVAŞ!';
      const banner_desc = ($('#ap-news-banner-desc')?.value || '').trim() || 'Yeni güncelleme aktif edildi.';
      const banner_link = ($('#ap-news-banner-link')?.value || '').trim() || '#';
      const second_title = ($('#ap-news-second-title')?.value || '').trim() || 'RunikMt2’ye Hoş Geldiniz!';
      const second_desc = ($('#ap-news-second-desc')?.value || '').trim() || 'Efsanevi rekabette çan sesleri duyulmaya başladı!';

      const links = {
        account: ($('#ap-link-account')?.value || '').trim() || 'http://www.runikmt2.com/user',
        events: ($('#ap-link-events')?.value || '').trim() || 'http://www.runikmt2.com/konular',
        register: ($('#ap-link-register')?.value || '').trim() || 'http://www.runikmt2.com/register',
        website: ($('#ap-link-website')?.value || '').trim() || 'http://www.runikmt2.com',
        wiki: ($('#ap-link-wiki')?.value || '').trim() || 'http://wiki.runikmt2.com',
        support: ($('#ap-link-support')?.value || '').trim() || 'http://destek.runikmt2.com',
        blog: ($('#ap-link-blog')?.value || '').trim() || 'http://www.runikmt2.com/blog',
        youtube: ($('#ap-link-youtube')?.value || '').trim() || 'https://youtube.com',
        facebook: ($('#ap-link-facebook')?.value || '').trim() || 'https://facebook.com',
      };

      const items = [];
      $$('#ap-news-items-container .ap-news-item-row').forEach(row => {
        const title = (row.querySelector('.ap-item-title')?.value || '').trim();
        const date = (row.querySelector('.ap-item-date')?.value || '').trim();
        const link = (row.querySelector('.ap-item-link')?.value || '').trim();
        if (title) {
          items.push({ title, date, link });
        }
      });

      return { skin, custom_html, server_status, banner_title, banner_desc, banner_link, second_title, second_desc, links, items };
    },

    generatePreviewHtml(data) {
      if (data.skin === 'custom' && data.custom_html) {
        return data.custom_html;
      }

      const sName = esc(SERVER?.name || 'Metin2');
      const sStatus = esc(data.server_status || 'ONLINE (Kararlı)');
      const bTitle = esc(data.banner_title || 'ŞAN VE ŞÖHRET İÇİN SAVAŞ!');
      const bDesc = esc(data.banner_desc || 'Yeni güncelleme aktif edildi.');
      const bLink = esc(data.banner_link || '#');
      const secondTitle = esc(data.second_title || (sName + '’ye Hoş Geldiniz!'));
      const secondDesc = esc(data.second_desc || 'Efsanevi rekabette çan sesleri duyulmaya başladı!');
      const lnk = data.links || {};

      const ts = Date.now();
      const getImg = (id, fallback) => {
        const el = $(`#ap-thumb-${id}`);
        if (!el || !el.src) return `${fallback}?t=${ts}`;
        if (el.src.startsWith('data:')) return el.src;
        return el.src.includes('?t=') ? el.src : `${el.src}?t=${ts}`;
      };

      const logoImg = getImg('logo', '/images/logo.png');
      const sagImg = getImg('sag', '/images/sag.jpg');
      const solImg = getImg('sol', '/images/sol.jpg');
      const arkaImg = getImg('arka', '/images/arka.jpg');

      // 1. MODERN CYBER-FLAME NEXTGEN SKIN (1202 x 702 px)
      if (data.skin === 'modern') {
        return `<!DOCTYPE html><html lang="tr"><head><meta charset="UTF-8"><style>
          * { margin:0; padding:0; box-sizing:border-box; }
          body {
            background: #090a10 radial-gradient(circle at 50% 0%, #1e1338 0%, #090a10 75%);
            color: #f1f5f9;
            font-family: 'Inter', system-ui, -apple-system, sans-serif;
            width: 100%;
            height: 100vh;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            padding: 24px 30px;
            user-select: none;
          }
          .modern-head { display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid rgba(139,92,246,0.25); padding-bottom: 14px; }
          .modern-logo-wrap { display: flex; align-items: center; gap: 14px; }
          .modern-logo-img { max-height: 48px; max-width: 260px; object-fit: contain; }
          .modern-nav { display: flex; gap: 12px; align-items: center; }
          .modern-nav a { color: #cbd5e1; text-decoration: none; font-size: 13px; font-weight: 600; padding: 5px 12px; border-radius: 6px; transition: all 0.2s; background: rgba(255,255,255,0.04); border: 1px solid rgba(255,255,255,0.08); }
          .modern-nav a:hover { color: #fff; background: rgba(168,85,247,0.25); border-color: #a855f7; }
          .modern-status { background: rgba(168,85,247,0.18); border: 1px solid #a855f7; color: #d8b4fe; font-size: 11px; font-weight: bold; padding: 5px 14px; border-radius: 20px; text-transform: uppercase; letter-spacing: 0.5px; }
          
          .modern-grid { display: grid; grid-template-columns: 1.8fr 1fr; gap: 20px; flex: 1; margin: 18px 0; min-height: 0; }
          .modern-card-left {
            position: relative;
            border-radius: 12px;
            overflow: hidden;
            border: 1px solid rgba(139,92,246,0.35);
            background: #000;
            box-shadow: 0 8px 24px rgba(0,0,0,0.6);
            display: flex;
            flex-direction: column;
            justify-content: flex-end;
          }
          .modern-card-left img { position: absolute; top:0; left:0; width:100%; height:100%; object-fit: cover; opacity: 0.85; }
          .modern-left-overlay { position: relative; z-index: 2; padding: 24px 28px; background: linear-gradient(180deg, transparent 0%, rgba(9,10,16,0.92) 55%, #090a10 100%); }
          .modern-left-tag { font-size: 11px; font-weight: bold; color: #a855f7; text-transform: uppercase; letter-spacing: 1px; margin-bottom: 6px; }
          .modern-left-title { font-size: 22px; font-weight: 800; color: #fff; margin-bottom: 8px; text-shadow: 0 2px 8px rgba(0,0,0,0.8); }
          .modern-left-desc { font-size: 13px; color: #cbd5e1; line-height: 1.5; margin-bottom: 12px; max-width: 90%; }
          .modern-btn { display: inline-block; background: linear-gradient(135deg, #a855f7, #6366f1); color: #fff; font-size: 12px; font-weight: bold; text-decoration: none; padding: 8px 20px; border-radius: 6px; box-shadow: 0 4px 14px rgba(168,85,247,0.4); }

          .modern-card-right {
            position: relative;
            border-radius: 12px;
            overflow: hidden;
            border: 1px solid rgba(236,72,153,0.35);
            background: #000;
            box-shadow: 0 8px 24px rgba(0,0,0,0.6);
            display: flex;
            flex-direction: column;
            justify-content: flex-end;
          }
          .modern-card-right img { position: absolute; top:0; left:0; width:100%; height:100%; object-fit: cover; opacity: 0.85; }
          .modern-right-overlay { position: relative; z-index: 2; padding: 20px; background: linear-gradient(180deg, transparent 0%, rgba(9,10,16,0.92) 55%, #090a10 100%); }
          .modern-right-tag { font-size: 10px; font-weight: bold; color: #ec4899; text-transform: uppercase; letter-spacing: 1px; margin-bottom: 4px; }
          .modern-right-title { font-size: 16px; font-weight: 800; color: #fff; margin-bottom: 6px; text-shadow: 0 2px 8px rgba(0,0,0,0.8); }
          .modern-right-desc { font-size: 12px; color: #cbd5e1; line-height: 1.45; }

          .modern-foot { display: flex; justify-content: space-between; font-size: 11px; color: #64748b; padding-top: 10px; border-top: 1px solid rgba(255,255,255,0.06); }
        </style></head><body>
          <div class="modern-head">
            <div class="modern-logo-wrap">
              <img src="${logoImg}" alt="${sName}" class="modern-logo-img">
            </div>
            <div class="modern-nav">
              <a href="${esc(lnk.account || '#')}" target="_blank">Hesabım</a>
              <a href="${esc(lnk.events || '#')}" target="_blank">Etkinlikler</a>
              <a href="${esc(lnk.register || '#')}" target="_blank">Kayıt Ol</a>
              <a href="${esc(lnk.wiki || '#')}" target="_blank">Wiki</a>
              <a href="${esc(lnk.support || '#')}" target="_blank">Destek</a>
            </div>
            <div class="modern-status">● ${sStatus}</div>
          </div>
          <div class="modern-grid">
            <div class="modern-card-left">
              <img src="${sagImg}" alt="${bTitle}">
              <div class="modern-left-overlay">
                <div class="modern-left-tag">Öne Çıkan Güncelleme</div>
                <div class="modern-left-title">${bTitle}</div>
                <div class="modern-left-desc">${bDesc}</div>
                <a href="${bLink}" target="_blank" class="modern-btn">Ayrıntıları İncele &rarr;</a>
              </div>
            </div>
            <div class="modern-card-right">
              <img src="${solImg}" alt="${secondTitle}">
              <div class="modern-right-overlay">
                <div class="modern-right-tag">Duyuru & Etkinlik</div>
                <div class="modern-right-title">${secondTitle}</div>
                <div class="modern-right-desc">${secondDesc}</div>
              </div>
            </div>
          </div>
          <div class="modern-foot">
            <span>NextGen Cyber-Flame Launcher • 1202 × 702 Standart</span>
            <span>${sName} Otomatik Güncelleyici Aktif</span>
          </div>
        </body></html>`;
      }

      // 2. KARANLIK ALTIN MİNİMAL SKİN (1000 x 600 px)
      if (data.skin === 'minimal') {
        return `<!DOCTYPE html><html lang="tr"><head><meta charset="UTF-8"><style>
          * { margin:0; padding:0; box-sizing:border-box; }
          body {
            background: #0b0c0e radial-gradient(circle at 50% 10%, #171510 0%, #0b0c0e 75%);
            color: #d1d5db;
            font-family: 'Segoe UI', Tahoma, sans-serif;
            width: 100%;
            height: 100vh;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            padding: 20px 24px;
            user-select: none;
          }
          .min-head { display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #2d261a; padding-bottom: 12px; }
          .min-logo-img { max-height: 44px; max-width: 240px; object-fit: contain; }
          .min-nav { display: flex; gap: 10px; }
          .min-nav a { color: #d4af37; text-decoration: none; font-size: 12px; font-weight: bold; padding: 4px 10px; border: 1px solid #4a3b20; border-radius: 4px; background: #14120e; }
          .min-nav a:hover { color: #fff; border-color: #d4af37; }
          .min-status { color: #eab308; font-size: 11px; font-weight: bold; background: #1c1810; border: 1px solid #ca8a04; padding: 4px 12px; border-radius: 4px; }
          
          .min-grid { display: grid; grid-template-columns: 1.5fr 1fr; gap: 16px; flex: 1; margin: 16px 0; min-height: 0; }
          .min-card { position: relative; border-radius: 6px; overflow: hidden; border: 1px solid #3d321d; background: #12100d; display: flex; flex-direction: column; justify-content: flex-end; }
          .min-card img { position: absolute; top:0; left:0; width:100%; height:100%; object-fit: cover; opacity: 0.8; }
          .min-overlay { position: relative; z-index: 2; padding: 18px; background: linear-gradient(180deg, transparent 0%, rgba(11,12,14,0.95) 50%, #0b0c0e 100%); }
          .min-title { font-size: 18px; font-weight: bold; color: #fef08a; margin-bottom: 6px; text-shadow: 1px 1px 3px #000; }
          .min-desc { font-size: 12px; color: #9ca3af; line-height: 1.45; margin-bottom: 10px; }
          .min-link { color: #eab308; text-decoration: none; font-size: 11px; font-weight: bold; }
          .min-link:hover { text-decoration: underline; color: #fff; }

          .min-foot { display: flex; justify-content: space-between; font-size: 11px; color: #6b7280; border-top: 1px solid #1f232b; padding-top: 8px; }
        </style></head><body>
          <div class="min-head">
            <img src="${logoImg}" alt="${sName}" class="min-logo-img">
            <div class="min-nav">
              <a href="${esc(lnk.account || '#')}" target="_blank">Hesabım</a>
              <a href="${esc(lnk.events || '#')}" target="_blank">Etkinlikler</a>
              <a href="${esc(lnk.register || '#')}" target="_blank">Kayıt Ol</a>
              <a href="${esc(lnk.wiki || '#')}" target="_blank">Wiki</a>
              <a href="${esc(lnk.support || '#')}" target="_blank">Destek</a>
            </div>
            <div class="min-status">● ${sStatus}</div>
          </div>
          <div class="min-grid">
            <div class="min-card">
              <img src="${sagImg}" alt="${bTitle}">
              <div class="min-overlay">
                <div class="min-title">${bTitle}</div>
                <div class="min-desc">${bDesc}</div>
                <a href="${bLink}" target="_blank" class="min-link">Duyuru Detayı &rarr;</a>
              </div>
            </div>
            <div class="min-card">
              <img src="${solImg}" alt="${secondTitle}">
              <div class="min-overlay">
                <div class="min-title">${secondTitle}</div>
                <div class="min-desc">${secondDesc}</div>
              </div>
            </div>
          </div>
          <div class="min-foot">
            <span>Karanlık Altın Minimal Tema • 1000 × 600</span>
            <span>${sName} • Güvenli Bağlantı</span>
          </div>
        </body></html>`;
      }

      // 3. OFFICIAL METIN2 CLASSIC (1202 x 702 standard)
      return `<!DOCTYPE html><html lang="tr" dir="ltr"><head><meta charset="UTF-8"><style>
        * { box-sizing: border-box; }
        html, body {
          overflow: hidden;
          margin: 0;
          padding: 0;
          width: 100% !important;
          height: 100% !important;
          min-height: 548px !important;
          background: #0c0704;
          font-family: 'Segoe UI', Tahoma, Arial, sans-serif;
          user-select: none;
        }
        #bg_wrapper {
          position: fixed;
          top: 0;
          left: 0;
          width: 100%;
          height: 100%;
          z-index: 0;
          overflow: hidden;
          background: #0c0704;
        }
        #bg_wrapper img {
          width: 100%;
          height: 100%;
          object-fit: cover;
          display: block;
        }
        #content_wrapper { width: 1057px; height: 548px; margin: 0 auto; position: relative; z-index: 1; }
        #logo_wrapper { padding-top: 6px; }
        .navi li { display: inline-block; list-style-type: none; margin: 0 15px 0 0; vertical-align: middle; }
        .navi a { color: #f4cc6a; text-decoration: none; font-weight: bold; display: inline-block; vertical-align: middle; }
        .navi a:hover { color: #fff9d5; }
        #navi_wrapper1 { border-bottom: 1px solid #7a4e21; margin-top: 10px; width: 584px; }
        #navi_wrapper1 li { font-size: 20px; }
        #navi_wrapper2 { width: 760px; float: left; margin-top: 4px; white-space: nowrap; }
        #navi_wrapper2 li { font-size: 14px; }
        #navi2 img { position: relative; top: -1px; border: 0; vertical-align: middle; margin-left: 2px; }
        .clearfix:after { content: "."; clear: both; display: block; visibility: hidden; height: 0; }
        .panel_wrapper { position: relative; text-align: center; width: 100%; margin-top: 18px; clear: both; }
        .panel_wrapper ul { margin: 0 auto; padding: 0; list-style: none; display: block; width: 1035px; text-align: left; }
        .panel_wrapper ul li.panel { float: left; display: inline-block; height: 309px; list-style-type: none; overflow: hidden; border: 1px solid #716c5a; padding: 2px; background: #0c0602; position: relative; box-shadow: 0 4px 15px rgba(0,0,0,0.8); }
        .panel_wrapper ul li.panel:first-child { margin-right: 12px; }
        .panel_wrapper ul li.panel img { display: block; width: 100%; height: 100%; object-fit: cover; }
        .panel_wrapper .caption { background: rgba(0,0,0,0.72); bottom: 0; left: 0; right: 0; padding: 12px 18px 16px; position: absolute; height: 115px; text-align: center; box-sizing: border-box; }
        .caption h3 { text-transform: uppercase; color: #fff; font-size: 15px; margin: 0 0 6px; font-weight: 800; letter-spacing: 0.5px; text-shadow: 1px 1px 2px #000; }
        .caption p { color: #eaeaea; font-size: 12px; line-height: 1.45; margin: 0; }
      </style></head><body>
        <div id="bg_wrapper">
          <img src="${arkaImg}" alt="">
        </div>
        <div id="content_wrapper">
          <div id="logo_wrapper">
            <img src="${logoImg}" alt="${sName}" width="400" height="96" style="object-fit:contain;">
          </div>
          <div id="navi_wrapper1">
            <ul id="navi1" class="navi">
              <li class="first_li"><a href="${esc(lnk.account || '#')}" target="_blank">HESABIM</a></li>
              <li><a href="${esc(lnk.events || '#')}" target="_blank">ETKİNLİKLER</a></li>
              <li><a href="${esc(lnk.register || '#')}" target="_blank">KAYIT OL</a></li>
            </ul>
          </div>
          <div class="clearfix">
            <div id="navi_wrapper2">
              <ul id="navi2" class="navi">
                <li><a href="${esc(lnk.website || '#')}" target="_blank">SİTEMİZ</a></li>
                <li><a href="${esc(lnk.wiki || '#')}" target="_blank">WİKİ</a></li>
                <li><a href="${esc(lnk.support || '#')}" target="_blank">DESTEK</a></li>
                <li><a href="${esc(lnk.blog || '#')}" target="_blank">BLOG</a></li>
                <li><a href="${esc(lnk.youtube || '#')}" target="_blank">YOUTUBE <img src="/images/you.png" alt="" width="16" height="10"></a></li>
                <li><a href="${esc(lnk.facebook || '#')}" target="_blank">FACEBOOK <img src="/images/face.png" alt="" width="14" height="14"></a></li>
              </ul>
            </div>
          </div>
          <div id="double-single" class="panel_wrapper">
            <ul class="clearfix">
              <li class="panel" style="width: 682px;">
                <img src="${sagImg}" width="682" height="309" alt="${bTitle}">
                <div class="caption">
                  <h3>${bTitle}</h3>
                  <p>${bDesc}</p>
                </div>
              </li>
              <li class="panel" style="width: 341px;">
                <img src="${solImg}" width="341" height="309" alt="${secondTitle}">
                <div class="caption">
                  <h3>${secondTitle}</h3>
                  <p>${secondDesc}</p>
                </div>
              </li>
            </ul>
          </div>
        </div>
      </body></html>`;
    },

    updateLivePreview() {
      const data = this.getFormData();
      const html = this.generatePreviewHtml(data);
      
      const frame = $('#ap-news-preview-frame');
      if (frame) {
        frame.removeAttribute('src');
        frame.srcdoc = html;
      }
      
      const modalFrame = $('#autopack-prev-iframe');
      if (modalFrame) {
        modalFrame.removeAttribute('src');
        modalFrame.srcdoc = html;
      }

      this.fitPreviewFrame();
    },

    fitPreviewFrame(targetHeight) {
      const holder = $('#ap-iframe-holder');
      const frame = $('#ap-news-preview-frame');
      if (!holder || !frame) return;
      const w = holder.clientWidth;
      if (!w) return;
      if (targetHeight) this.previewHeight = targetHeight;
      const targetW = 1202;
      const targetH = this.previewHeight || 548;
      // Geniş ekranda 1:1'in üstüne çıkmaz; dar ekranda orantılı küçülür.
      const scale = Math.min(1, w / targetW);
      frame.style.width = `${targetW}px`;
      frame.style.height = `${targetH}px`;
      frame.style.transformOrigin = '0 0';
      frame.style.transform = `scale(${scale})`;
      holder.style.height = `${Math.round(targetH * scale)}px`;
      holder.style.overflow = 'hidden';
    },

    async loadNews() {
      try {
        const res = await Api.get('autopack/news');
        if (res.ok && res.news) {
          this.newsData = res.news;
          if ($('#ap-news-skin-select')) $('#ap-news-skin-select').value = res.news.skin || 'official';
          if ($('#ap-news-custom-html')) $('#ap-news-custom-html').value = res.news.custom_html || '';
          const isCustom = (res.news.skin || 'official') === 'custom';
          if ($('#ap-news-custom-box')) $('#ap-news-custom-box').hidden = !isCustom;

          if ($('#ap-news-server-status')) $('#ap-news-server-status').value = res.news.server_status || 'ONLINE (Kararlı)';
          if ($('#ap-news-banner-title')) $('#ap-news-banner-title').value = res.news.banner_title || '';
          if ($('#ap-news-banner-desc')) $('#ap-news-banner-desc').value = res.news.banner_desc || '';
          if ($('#ap-news-banner-link')) $('#ap-news-banner-link').value = res.news.banner_link || '';
          if ($('#ap-news-second-title')) $('#ap-news-second-title').value = res.news.second_title || '';
          if ($('#ap-news-second-desc')) $('#ap-news-second-desc').value = res.news.second_desc || '';

          if (res.news.links) {
            const l = res.news.links;
            if ($('#ap-link-account')) $('#ap-link-account').value = l.account || '';
            if ($('#ap-link-events')) $('#ap-link-events').value = l.events || '';
            if ($('#ap-link-register')) $('#ap-link-register').value = l.register || '';
            if ($('#ap-link-website')) $('#ap-link-website').value = l.website || '';
            if ($('#ap-link-wiki')) $('#ap-link-wiki').value = l.wiki || '';
            if ($('#ap-link-support')) $('#ap-link-support').value = l.support || '';
            if ($('#ap-link-blog')) $('#ap-link-blog').value = l.blog || '';
            if ($('#ap-link-youtube')) $('#ap-link-youtube').value = l.youtube || '';
            if ($('#ap-link-facebook')) $('#ap-link-facebook').value = l.facebook || '';
          }

          const container = $('#ap-news-items-container');
          if (container) {
            container.innerHTML = '';
            (res.news.items || []).forEach(item => this.addNewsItemRow(item, false));
          }

          const ts = Date.now();
          ['logo', 'sag', 'sol', 'arka'].forEach(name => {
            const thumb = $(`#ap-thumb-${name}`);
            if (thumb) {
              const ext = name === 'logo' ? 'png' : 'jpg';
              thumb.src = `/images/${name}.${ext}?t=${ts}`;
            }
          });

          this.updateLivePreview();
          setTimeout(() => this.fitPreviewFrame(), 50);
        }
      } catch (err) {
        fail(err);
      }
    },

    addNewsItemRow(item = {}, triggerUpdate = true) {
      const container = $('#ap-news-items-container');
      if (!container) return;

      const div = document.createElement('div');
      div.className = 'ap-news-item-row';
      div.style.cssText = 'background:var(--surface-2);border:1px solid var(--border);border-radius:6px;padding:10px;display:flex;gap:8px;align-items:center;';

      div.innerHTML = `
        <div style="flex:2;">
          <input class="input input--sm ap-item-title" type="text" placeholder="Duyuru Başlığı" value="${esc(item.title || '')}" required>
        </div>
        <div style="flex:1;">
          <input class="input input--sm ap-item-date" type="text" placeholder="Tarih (GG/AA/YYYY)" value="${esc(item.date || '')}">
        </div>
        <div style="flex:2;">
          <input class="input input--sm mono ap-item-link" type="text" placeholder="Link (https://...)" value="${esc(item.link || '#')}">
        </div>
        <div>
          <button type="button" class="btn btn--icon btn--sm btn--ghost ap-item-del" title="Sil" style="color:var(--danger);"><i data-i="trash"></i></button>
        </div>
      `;

      div.querySelector('.ap-item-del')?.addEventListener('click', () => {
        div.remove();
        this.updateLivePreview();
      });
      container.appendChild(div);
      hydrateIcons(div);
      if (triggerUpdate) {
        this.updateLivePreview();
      }
    },

    async saveNews() {
      const data = this.getFormData();
      const btn = $('#ap-news-save-btn');
      await withLoading(btn, async () => {
        try {
          const res = await Api.post('autopack/news', data);
          if (res.ok) {
            toast(res.message || 'Patcher duyuruları ve şablonu kaydedildi.', { type: 'success' });
            this.updateLivePreview();
          } else {
            toast(res.error || 'Duyurular kaydedilemedi.', { type: 'error' });
          }
        } catch (err) {
          fail(err);
        }
      });
    },

    renderSettings() {
      if (!this.status) return;
      if ($('#ap-set-client-path')) $('#ap-set-client-path').value = this.status.client_path || '';
      if ($('#ap-set-patch-url')) $('#ap-set-patch-url').value = this.status.patch_url || this.status.base_url || (window.location.origin + '/');
      if ($('#ap-set-run-path')) $('#ap-set-run-path').value = this.status.run_path || 'metin2client.bin';
      /*
       * Kutuda AYARLANAN değer gösterilir, fiilen kullanılan değil. Klasör sunucuda yoksa
       * panel varsayılana düşüyor; etkin değeri yazsaydık kullanıcı kaydının silindiğini
       * sanırdı. Kullanılamıyorsa sebebi kutunun altında söylenir.
       */
      if ($('#ap-set-public-dir')) {
        $('#ap-set-public-dir').value = this.status.public_dir_setting || '';
        const warn = $('#ap-public-dir-warn');
        if (warn) {
          const bad = this.status.public_dir_setting && this.status.public_dir_ok === false;
          warn.innerHTML = bad
            ? `<div class="notice notice--warning">${icon('alert')}<div>
                 <strong>Bu klasör şu an kullanılamıyor.</strong>
                 <div class="muted sm">${esc(this.status.public_dir_reason || '')}</div>
                 <div class="muted sm">Paketler şimdilik şuraya yazılıyor: <code>${esc(this.status.public_dir || '')}</code> — orası web'e kapalı, oyuncular erişemez.</div>
               </div></div>`
            : '';
          hydrateIcons(warn);
        }
        const pack = $('#ap-packaging-warn');
        if (pack) {
          pack.innerHTML = this.status.packaging_ok === false
            ? `<div class="notice notice--warning">${icon('alert')}<div>
                 <strong>Bu sunucu paketleme yapamıyor.</strong>
                 <div class="muted sm">${esc(this.status.packaging_reason || '')}</div>
               </div></div>`
            : '';
          hydrateIcons(pack);
        }
      }
    },

    async saveSettings() {
      const client_path = ($('#ap-set-client-path')?.value || '').trim();
      const patch_url = ($('#ap-set-patch-url')?.value || '').trim();
      const run_path = ($('#ap-set-run-path')?.value || '').trim();

      const btn = $('#ap-set-save-btn');
      await withLoading(btn, async () => {
        try {
          const public_dir = ($('#ap-set-public-dir')?.value || '').trim();
          const res = await Api.post('autopack/settings', { client_path, patch_url, base_url: patch_url, run_path, public_dir });
          if (res.settings?.public_dir_warning) {
            toast(res.settings.public_dir_warning, { type: 'warning', title: 'Yayın klasörü', timeout: 15000 });
          }
          if (res.ok) {
            toast(res.message || 'Ayarlar kaydedildi.', { type: 'success' });
            if (this.status) {
              this.status.patch_url = patch_url;
              this.status.base_url = patch_url;
              this.status.client_path = client_path;
              this.status.run_path = run_path;
            }
            await this.loadStatus();
          } else {
            toast(res.error || 'Ayarlar kaydedilemedi.', { type: 'error' });
          }
        } catch (err) {
          fail(err);
        }
      });
    },
  };



  /* =====================================================================
     Settings
     ===================================================================== */
  const Settings = {
    data: null,
    async load() {
      this.syncTheme();
      if (!can('settings.manage')) { this.focusSection('set-look'); return; }
      try {
        const [s, srv] = await Promise.all([Api.get('settings'), Api.get('server')]);
        this.data = s;
        SERVER = srv.server;
        renderServerChrome();
        this.fillConnection();
        this.fillPaths(SERVER.profile);
        this.fillSecurity();
        this.fillGoogle();
        this.fillAi();
        this.fillCatalog?.();
        this.loadUpdates();
        this.loadIntegratedBackups?.();
        this.loadIntegratedAudit?.();
      } catch (e) { fail(e); }
    },
    focusSection(id) {
      const target = document.getElementById(id);
      if (!target || target.hidden) return;
      $$('[data-set-link]').forEach(x => x.classList.toggle('is-active', x.getAttribute('href') === '#' + id));
      target.scrollIntoView({ behavior: 'smooth', block: 'start' });
    },
    syncTheme() {
      const cur = Theme.pref();
      $$('input[name=theme]').forEach(r => {
        r.checked = r.value === cur;
        const card = r.closest('.theme-card-v2') || r.closest('.theme-card');
        if (card) card.classList.toggle('is-selected', r.checked);
      });
    },

    /* ---- connection ---- */
    authType: 'key',
    setAuth(t) {
      this.authType = t;
      $$('#c-auth button').forEach(b => b.classList.toggle('is-active', b.dataset.m === t));
      $$('#set-conn [data-cauth]').forEach(f => { f.hidden = f.dataset.cauth !== t; });
    },
    fillConnection() {
      const c = SERVER.connection || {};
      if ($('#c-name')) $('#c-name').value = SERVER.name || '';
      if ($('#c-host')) $('#c-host').value = c.host || '';
      if ($('#c-port')) $('#c-port').value = c.port || 22;
      if ($('#c-user')) $('#c-user').value = c.username || '';
      this.setAuth(c.auth_type || 'key');
      if ($('#c-key')) $('#c-key').value = '';
      const passEl = $('#c-password') || $('#c-pass');
      if (passEl) {
        passEl.value = '';
        passEl.placeholder = c.has_secret && c.auth_type === 'password' ? '•••••••• (kayıtlı)' : '';
      }
      const passPhraseEl = $('#c-passphrase') || $('#c-pass-phrase');
      if (passPhraseEl) passPhraseEl.value = '';
      const saved = c.has_secret ? 'Kayıtlı. Değiştirmek istemiyorsanız boş bırakın.' : '';
      if ($('#c-key')) $('#c-key').placeholder = c.has_secret && c.auth_type === 'key' ? '•••••••• (kayıtlı)' : '-----BEGIN OPENSSH PRIVATE KEY----- … (PuTTY .ppk da olur)';
      const keyHintEl = $('#c-key-hint');
      if (keyHintEl) keyHintEl.textContent = c.auth_type === 'key' ? saved : '';
      const passHintEl = $('#c-pass-hint');
      if (passHintEl) passHintEl.textContent = c.auth_type === 'password' ? saved : '';
      const badge = $('#conn-badge');
      if (badge) {
        badge.className = 'badge ' + (SERVER.configured ? 'badge--success' : 'badge--warning');
        badge.textContent = SERVER.configured ? 'Ayarlandı' : 'Ayarlanmadı';
      }
      const fp = $('#c-fp');
      if (fp) {
        fp.hidden = !c.host_key;
        fp.innerHTML = c.host_key ? `${icon('shield')}<div><strong>Güvenilen sunucu kimliği</strong><code>${esc(c.host_key)}</code><small>Bu değer değişirse panel bağlanmayı reddeder (ortadaki adam saldırısına karşı).</small></div>` : '';
      }
      const connRes = $('#conn-result');
      if (connRes) connRes.hidden = true;
    },
    connPayload() {
      const passEl = $('#c-password') || $('#c-pass');
      const passPhraseEl = $('#c-passphrase') || $('#c-pass-phrase');
      return {
        name: $('#c-name')?.value || '', host: $('#c-host')?.value || '', port: $('#c-port')?.value || 22, username: $('#c-user')?.value || '',
        auth_type: this.authType, secret: this.authType === 'key' ? ($('#c-key')?.value || '') : (passEl?.value || ''),
        passphrase: this.authType === 'key' ? (passPhraseEl?.value || '') : '',
      };
    },
    async saveConnection() {
      const f = $('#set-conn');
      clearFieldErrors(f);
      try {
        const r = await Api.post('server/connection', this.connPayload());
        SERVER = r.server;
        this.fillConnection();
        renderServerChrome();
        return true;
      } catch (err) {
        if (err.field === 'secret' && this.authType === 'password') err.field = 'c-password';
        if (!showFieldError(f, err)) fail(err);
        return false;
      }
    },
    async test(accept = null) {
      const box = $('#conn-result');
      try {
        const r = await Api.post('server/test', { accept_fingerprint: accept || '' });
        box.className = 'result result--' + (r.freebsd ? 'ok' : 'warn');
        box.innerHTML = `<span class="result__icon">${icon(r.freebsd ? 'check' : 'alert')}</span><div><strong>Bağlantı başarılı</strong> · ${esc(r.system)} · kullanıcı <code>${esc(r.user)}</code> · kabuk <code>${esc(r.shell)}</code> · ${r.ms} ms${r.freebsd ? '' : '<br>Bu sunucu FreeBSD değil; bazı ölçümler görünmeyebilir.'}${r.tmux ? '' : '<br><span class="muted">İpucu: terminalde kalıcı oturum için sunucuda bir kez <code>pkg install -y tmux</code> çalıştırın.</span>'}</div>`;
        this.fillTerm(r.tmux);
        box.hidden = false;
        const srv = await Api.get('server');
        SERVER = srv.server;
        this.fillConnection();
        $('#conn-result').hidden = false;
        renderServerChrome();
        Status.refresh({ passive: false });
        Status.schedule();
        if (AutoDetect.shouldRun()) AutoDetect.run({ quiet: true });
      } catch (e) {
        if (e.code === 'host_key_mismatch') {
          const ok = await dialog({
            title: 'Sunucu kimliği değişmiş', tone: 'danger', iconName: 'alert', confirmText: 'Yeni kimliğe güven',
            message: `Kayıtlı kimlik:<code class="code-block">${esc(e.extra.expected)}</code>Sunucunun şu anki kimliği:<code class="code-block">${esc(e.extra.actual)}</code>Sunucuyu yeniden kurmadıysanız veya IP değişmediyse <strong>güvenmeyin</strong>; bu bir saldırı olabilir.`,
          });
          if (ok) return this.test(e.extra.actual);
          return;
        }
        box.className = 'result result--error';
        box.innerHTML = `<span class="result__icon">${icon('x')}</span><div>${esc(e.message)}</div>`;
        box.hidden = false;
      }
    },

    /* ---- directory profile ---- */
    draft: {},
    fillPaths(p) {
      this.draft = { ...p };
      $$('#set-paths [data-pk]').forEach(i => { i.value = p[i.dataset.pk] ?? ''; });
      clearFieldErrors($('#set-paths'));
      $('#paths-result').hidden = true;
      this.previewPaths();
    },
    readPaths() {
      $$('#set-paths [data-pk]').forEach(i => { this.draft[i.dataset.pk] = i.value.trim(); });
      return this.draft;
    },
    previewPaths() {
      const d = this.readPaths();
      $$('#set-paths [data-preview]').forEach(el => {
        const k = el.dataset.preview;
        el.textContent = String(d[k] || '').includes('{') ? P.get(k, d) : '';
      });
      const tpl = P.template(d);
      $$('#p-template [data-tpl]').forEach(b => b.classList.toggle('is-active', b.dataset.tpl === tpl));
      $$('#p-check [data-check]').forEach(b => b.classList.toggle('is-active', b.dataset.check === d.check));
      $$('#p-root-chips [data-root]').forEach(b => b.classList.toggle('is-active', b.dataset.root === d.root));
      const chkHint = $('#p-check-hint');
      if (chkHint) chkHint.textContent = P.checkHint[d.check] || '';
      $$('#set-paths [data-pk]').forEach(i => i.classList.toggle('is-changed', String(SERVER?.profile?.[i.dataset.pk] ?? '').trim() !== i.value.trim()));
    },

    /* ---- security / google / bridge ---- */
    fillSecurity() {
      const s = this.data?.security || {};
      const f = $('#set-sec-form') || $('#set-sec');
      if (!f || !f.elements) return;
      if (f.elements.require_2fa) f.elements.require_2fa.checked = !!s.require_2fa;
      if (f.elements.confirm_critical) f.elements.confirm_critical.checked = !!s.confirm_critical;
      const sel = f.elements.session_timeout_min;
      if (sel && s.session_timeout_min) {
        if (![...sel.options].some(o => +o.value === s.session_timeout_min)) sel.insertAdjacentHTML('beforeend', `<option value="${s.session_timeout_min}">${s.session_timeout_min} dakika</option>`);
        sel.value = String(s.session_timeout_min);
      }
      if (f.elements.ip_allowlist) f.elements.ip_allowlist.value = s.ip_allowlist || '';
      const ipEl = $('#sec-ip');
      if (ipEl) ipEl.textContent = s.your_ip || '';
    },
    fillGoogle() {
      const g = this.data?.google || {};
      const f = $('#set-google');
      if (!f || !f.elements) return;
      if (f.elements.enabled) f.elements.enabled.checked = !!g.enabled;
      if (f.elements.client_id) f.elements.client_id.value = g.client_id || '';
      if (f.elements.client_secret) {
        f.elements.client_secret.value = '';
        f.elements.client_secret.placeholder = g.has_secret ? '•••••••• (kayıtlı)' : '';
      }
      const gHint = $('#g-secret-hint');
      if (gHint) gHint.textContent = g.has_secret ? 'Kayıtlı. Değiştirmek istemiyorsanız boş bırakın.' : '';
      const gRedir = $('#g-redirect');
      if (gRedir) gRedir.textContent = g.redirect_uri || '';
    },
    fillAi() {
      const a = this.data?.ai || {};
      const f = $('#set-ai');
      if (!f || !f.elements) return;
      if (f.elements.enabled) f.elements.enabled.checked = !!a.enabled;
      if (f.elements.api_key) f.elements.api_key.value = '';
      const updateKeyHelp = () => {
        const m = f.elements.model?.value || a.model || '';
        const isGemini = m.startsWith('gemini-');
        const isOpenAi = m.startsWith('gpt-') || m.startsWith('o1');
        const ph = isGemini ? 'AIzaSy…' : (isOpenAi ? 'sk-proj-… / sk-…' : 'sk-ant-…');
        const provName = isGemini ? 'Google AI Studio' : (isOpenAi ? 'OpenAI' : 'Anthropic Console');
        const provUrl = isGemini ? 'https://aistudio.google.com/app/apikey' : (isOpenAi ? 'https://platform.openai.com/api-keys' : 'https://console.anthropic.com/settings/keys');
        if (f.elements.api_key) f.elements.api_key.placeholder = a.has_key ? '•••••••• (kayıtlı)' : ph;
        const aiHint = $('#ai-key-hint');
        if (aiHint) aiHint.textContent = a.has_key ? 'Kayıtlı. Değiştirmek istemiyorsanız boş bırakın.' : `${provName} üzerinden aldığınız API anahtarı.`;
        const provSel = $('#ai-provider-select');
        if (provSel) provSel.value = isGemini ? 'gemini' : (isOpenAi ? 'openai' : 'claude');
      };
      if ($('#ai-model') && a.models) {
        $('#ai-model').innerHTML = Object.entries(a.models).map(([v, l]) => `<option value="${esc(v)}"${v === a.model ? ' selected' : ''}>${esc(l)}</option>`).join('');
      }
      if (f.elements.model) f.elements.model.onchange = updateKeyHelp;
      updateKeyHelp();
      const aiRemove = $('#ai-remove');
      if (aiRemove) aiRemove.hidden = !a.has_key;
      const aiRes = $('#ai-result');
      if (aiRes) aiRes.hidden = true;
      Build.aiReady = !!(a.enabled && a.has_key);
    },
    fillTerm(tmux) {
      const badge = $('#term-badge');
      if (badge) {
        badge.className = 'badge ' + (tmux ? 'badge--success' : 'badge--warning');
        badge.textContent = tmux ? 'tmux kurulu · kalıcı oturum açık' : 'tmux yok · kalıcı oturum kapalı';
      }
      const sw = $('#term-tmux-switch');
      if (sw) sw.checked = !!tmux;
    },

    /* ---- github updates & distribution ---- */
    updatesData: null,
    async loadUpdates() {
      if (!can('settings.manage')) return;
      try {
        const r = await Api.get('settings/updates', undefined, { passive: true });
        this.updatesData = r;
        this.fillUpdates();
      } catch (e) {
        console.warn('Updates load failed:', e);
      }
    },
    fillUpdates() {
      const d = this.updatesData;
      if (!d) return;
      const s = d.settings || {};
      const c = d.check || {};
      const curVer = s.current_version || '1.0.0';
      const form = $('#upd-settings-form');
      if (!form || !form.elements) return;

      const vStr = 'v' + curVer;
      if ($('#upd-cur-ver')) $('#upd-cur-ver').textContent = vStr;
      if ($('#upd-dist-ver')) $('#upd-dist-ver').textContent = vStr;
      if ($('#upd-detail-ver')) $('#upd-detail-ver').textContent = vStr;
      if (c && c.published_at && $('#upd-detail-date')) {
        const d = new Date(c.published_at);
        const pad = n => String(n).padStart(2, '0');
        const dStr = !isNaN(d.getTime()) ? `${pad(d.getDate())}/${pad(d.getMonth() + 1)}/${d.getFullYear()}` : c.published_at;
        $('#upd-detail-date').textContent = dStr;
      }
      if (c && c.asset_sha256 && $('#upd-detail-sha')) {
        $('#upd-detail-sha').textContent = c.asset_sha256.slice(0, 18) + '...';
        $('#upd-detail-sha').title = c.asset_sha256;
      }

      if (form.elements.owner) form.elements.owner.value = s.owner || '';
      if (form.elements.repo) form.elements.repo.value = s.repo || '';
      const chan = s.channel || 'stable';
      if (form.elements.channel) form.elements.channel.value = chan;
      $$('#upd-channel-pills button').forEach(b => b.classList.toggle('is-active', b.dataset.chan === chan));
      const chanLabel = chan === 'stable' ? 'Kararlı' : 'Beta';
      if ($('#upd-channel-tag')) $('#upd-channel-tag').textContent = chanLabel;
      if ($('#upd-dist-badge')) $('#upd-dist-badge').textContent = chanLabel;

      if (form.elements.token) {
        form.elements.token.value = '';
        form.elements.token.placeholder = s.has_token ? '•••••••• (kayıtlı token)' : 'ghp_****************';
      }
      const tokHint = $('#upd-token-hint');
      if (tokHint) tokHint.textContent = s.has_token ? 'Kayıtlı token mevcut. Değiştirmek için “Token’ı Değiştir” butonunu kullanın.' : 'Özel (private) depolar veya API istek limitini artırmak için PAT girin.';
      const autoCheckEl = $('#upd-auto-check') || form.elements.auto_check;
      if (autoCheckEl) autoCheckEl.checked = !!s.auto_check;

      this.renderCheckResult(c);
      this.renderBackups(d.backups || []);
      this.loadLogs();
    },
    renderCheckResult(c) {
      const badge = $('#upd-status-badge');
      const latestVerEl = $('#upd-latest-ver');
      const applyBtn = $('#upd-btn-apply') || $('#upd-btn-install');
      const notesBox = $('#upd-release-notes-box');
      const connVal = $('#upd-metric-conn-val');
      const connSub = $('#upd-metric-conn-sub');
      const latestSub = $('#upd-latest-sub');
      const distChangelog = $('#upd-dist-changelog');
      const distHash = $('#upd-dist-hash');
      const distMeta = $('#upd-dist-files-meta');
      const step1Num = $('#step-1-num');
      const step2Num = $('#step-2-num');
      const step3Num = $('#step-3-num');
      const step4Num = $('#step-4-num');

      if (!badge || !latestVerEl || !applyBtn) return;

      if (!c || !c.configured) {
        latestVerEl.textContent = 'Yapılandırılmadı';
        latestVerEl.style.color = 'var(--text-muted)';
        badge.className = 'badge';
        badge.textContent = 'Ayarlar Gerekli';
        applyBtn.disabled = true;
        if (notesBox) notesBox.hidden = true;
        if (connVal) connVal.innerHTML = '<span style="display:inline-flex;align-items:center;gap:6px;color:var(--text-muted);"><span style="width:8px;height:8px;border-radius:50%;background:var(--border);display:inline-block;"></span>Ayar Bekliyor</span>';
        if (connSub) connSub.textContent = 'GitHub deposu tanımlayın';
        if (latestSub) latestSub.textContent = 'Ayar yapılması gerekiyor';
        return;
      }

      if (c.error) {
        latestVerEl.textContent = 'Hata';
        latestVerEl.style.color = 'var(--danger)';
        badge.className = 'badge badge--danger';
        badge.textContent = 'Bağlantı Hatası';
        applyBtn.disabled = true;
        if (notesBox) notesBox.hidden = false;
        if (connVal) connVal.innerHTML = '<span style="display:inline-flex;align-items:center;gap:6px;color:var(--danger);"><span style="width:8px;height:8px;border-radius:50%;background:var(--danger);display:inline-block;"></span>Hata</span>';
        if (connSub) connSub.textContent = esc(c.error).slice(0, 30);
        if ($('#upd-release-title')) $('#upd-release-title').textContent = 'Hata Bildirimi';
        if ($('#upd-release-date')) $('#upd-release-date').textContent = '';
        if ($('#upd-release-body')) $('#upd-release-body').textContent = c.error;
        return;
      }

      const latestVer = c.latest_version || c.current_version;
      latestVerEl.textContent = 'v' + latestVer;

      if (connVal) connVal.innerHTML = '<span style="display:inline-flex;align-items:center;gap:6px;color:#10b981;"><span style="width:8px;height:8px;border-radius:50%;background:#10b981;display:inline-block;"></span>Bağlı</span>';
      if (connSub) connSub.textContent = 'api.github.com • Aktif';

      if (c.has_update) {
        if ($('#upd-action-status-text')) $('#upd-action-status-text').textContent = 'Yeni bir güncelleme mevcut.';
        if ($('#upd-action-status-desc')) $('#upd-action-status-desc').textContent = `v${latestVer} sürümünü yükleyerek en yeni özelliklere ve iyileştirmelere erişebilirsiniz.`;
        latestVerEl.style.color = 'var(--accent)';
        badge.className = 'badge badge--warning';
        badge.textContent = 'Yeni Sürüm Var (v' + latestVer + ')';
        applyBtn.disabled = false;
        applyBtn.innerHTML = `${icon('download')}<span>v${esc(latestVer)} Sürümüne Güncelle</span>`;
        if (latestSub) {
          latestSub.textContent = '1 sürüm geridesiniz';
          latestSub.style.color = 'var(--accent)';
        }
        if (notesBox) notesBox.hidden = false;
        if ($('#upd-release-title')) $('#upd-release-title').textContent = c.name || ('Sürüm v' + latestVer);
        if ($('#upd-release-date')) {
          if (c.published_at) {
            const d = new Date(c.published_at);
            const pad = n => String(n).padStart(2, '0');
            const dStr = !isNaN(d.getTime()) ? `${pad(d.getDate())}/${pad(d.getMonth() + 1)}/${d.getFullYear()}` : c.published_at;
            $('#upd-release-date').textContent = 'Yayınlanma: ' + dStr;
          } else {
            $('#upd-release-date').textContent = '';
          }
        }
        if ($('#upd-release-body')) $('#upd-release-body').textContent = c.body || 'Sürüm notu girilmemiş.';

        if (distChangelog && c.body) {
          const lines = c.body.split('\n').map(l => l.trim()).filter(l => l && !l.startsWith('##') && !l.startsWith('!'));
          if (lines.length) {
            distChangelog.innerHTML = lines.slice(0, 6).map(l => `<div>• ${esc(l.replace(/^[-*#\s]+/, ''))}</div>`).join('');
          }
        }
        if (distHash && c.asset_sha256) distHash.textContent = c.asset_sha256;
        if (distMeta) distMeta.textContent = 'Yeni paket hazır • Doğrulandı';

        if (step1Num) { step1Num.className = 'process-step-num waiting'; step1Num.textContent = '1'; }
        if (step2Num) { step2Num.className = 'process-step-num waiting'; step2Num.textContent = '2'; }
        if (step3Num) { step3Num.className = 'process-step-num waiting'; step3Num.textContent = '3'; }
        if (step4Num) { step4Num.className = 'process-step-num waiting'; step4Num.textContent = '4'; }
      } else {
        if ($('#upd-action-status-text')) $('#upd-action-status-text').textContent = 'Sisteminiz en son sürüme sahip.';
        if ($('#upd-action-status-desc')) $('#upd-action-status-desc').textContent = 'Tüm modüller kararlı kanaldaki son sürümle senkronize çalışıyor.';
        latestVerEl.style.color = 'var(--success)';
        badge.className = 'badge badge--success';
        badge.textContent = 'Sistem Güncel';
        applyBtn.disabled = true;
        applyBtn.innerHTML = `${icon('check')}<span>En Güncel Sürüm</span>`;
        if (latestSub) {
          latestSub.textContent = 'Sisteminiz güncel';
          latestSub.style.color = 'var(--muted)';
        }
        if (notesBox) notesBox.hidden = true;
        if (distMeta) distMeta.textContent = 'Bütünlük doğrulandı • Sistem aktif';

        if (step1Num) { step1Num.className = 'process-step-num done'; step1Num.textContent = '✓'; }
        if (step2Num) { step2Num.className = 'process-step-num done'; step2Num.textContent = '✓'; }
        if (step3Num) { step3Num.className = 'process-step-num done'; step3Num.textContent = '✓'; }
        if (step4Num) { step4Num.className = 'process-step-num done'; step4Num.textContent = '✓'; }
      }
    },
    async loadIntegratedBackups() {
      const tbody = $('#sec-backups-tbody');
      if (!tbody) return;
      try {
        const r = await Api.get('ops/backups', undefined, { passive: true });
        const list = r.backups || [];
        if (list.length) {
          const lastText = $('#sec-last-backup-text');
          if (lastText) lastText.textContent = list[0].time_fmt || 'Az önce';
          const badge = $('#sec-backup-count-badge');
          if (badge) badge.textContent = `${list.length} / 10 yedek`;
        }
        if (!list.length) {
          tbody.innerHTML = '<tr><td colspan="4" class="muted ta-c">Henüz yedek dosyası bulunamadı.</td></tr>';
          return;
        }
        tbody.innerHTML = list.slice(0, 5).map(b => `
          <tr>
            <td><strong>${esc(b.name)}</strong></td>
            <td class="mono">${esc(b.size_fmt || '—')}</td>
            <td class="muted sm">${esc(b.time_fmt || '—')}</td>
            <td class="ta-r nowrap">
              <div class="table-actions">
                <button class="btn btn--primary-soft btn--sm" data-restore-bak="${esc(b.path)}" title="Geri Yükle">${icon('refresh')}<span>Geri Yükle</span></button>
                <a class="btn btn--secondary btn--sm" href="api/?r=files/download&path=${encodeURIComponent(b.path)}" download title="İndir">${icon('download')}</a>
              </div>
            </td>
          </tr>
        `).join('');
        // Bu dugmeler hicbir yere bagli degildi: tiklamak hicbir sey yapmiyordu.
        $$('[data-restore-bak]', tbody).forEach(btn =>
          btn.addEventListener('click', () => Backups.restoreBackup(btn.dataset.restoreBak)));
      } catch {
        tbody.innerHTML = '<tr><td colspan="4" class="muted ta-c">Yedekler yüklenemedi.</td></tr>';
      }
    },
    async loadIntegratedAudit() {
      const tbody = $('#sec-audit-tbody');
      if (!tbody) return;
      try {
        const r = await Api.get('audit', { page: 1, limit: 5 }, { passive: true });
        const list = r.entries || [];
        if (!list.length) {
          tbody.innerHTML = '<tr><td colspan="4" class="muted ta-c">Henüz denetim kaydı bulunmuyor.</td></tr>';
          return;
        }
        tbody.innerHTML = list.map(e => `
          <tr>
            <td><strong>${esc(e.display_name || e.username || 'Sistem')}</strong></td>
            <td>
              <span class="badge--success-soft">${esc(ACTION_TEXT[e.action] || e.action)}</span>
              ${e.target ? `<code class="sm muted">${esc(maskIpText(e.target))}</code>` : ''}
            </td>
            <td class="mono sm">${esc(maskIpText(e.ip) || '—')}</td>
            <td class="muted sm">${timeAgo(e.created_at)}</td>
          </tr>
        `).join('');
      } catch {
        tbody.innerHTML = '<tr><td colspan="4" class="muted ta-c">Kayıtlar yüklenemedi.</td></tr>';
      }
    },
    renderBackups(backups) {
      const box = $('#upd-backups-container');
      if (!box) return;
      if (!backups.length) {
        box.innerHTML = '<div class="muted sm" style="text-align:center;padding:0.75rem;">Henüz bir ön-yedek arşivi bulunmuyor.</div>';
        return;
      }
      box.innerHTML = backups.map(b => `
        <div style="display:flex;justify-content:space-between;align-items:center;padding:0.5rem 0.25rem;border-bottom:1px solid var(--border);font-size:0.875rem;">
          <div>
            <strong class="mono">${esc(b.filename)}</strong>
            <div class="muted sm">${esc(b.size_human)} · ${esc(b.created_formatted)}</div>
          </div>
          <div>
            <button type="button" class="btn btn--danger btn--sm" data-upd-rollback="${esc(b.filename)}">
              ${icon('rotate-ccw')}<span>Geri Yükle</span>
            </button>
          </div>
        </div>
      `).join('');
    },
    async loadLogs() {
      const viewer = $('#upd-logs-viewer');
      if (!viewer) return;
      try {
        const r = await Api.get('settings/updates/logs', undefined, { passive: true });
        viewer.textContent = r.logs || 'Günlük boş.';
      } catch {
        viewer.textContent = 'Günlük yüklenemedi.';
      }
    },
  };

  $('#c-auth')?.addEventListener('click', e => { const b = e.target.closest('[data-m]'); if (b) Settings.setAuth(b.dataset.m); });
  $('#c-pass-toggle-btn')?.addEventListener('click', e => {
    const inp = $('#c-password') || $('#c-pass');
    if (!inp) return;
    const isPass = inp.type === 'password';
    inp.type = isPass ? 'text' : 'password';
    const span = e.currentTarget.querySelector('span');
    if (span) span.textContent = isPass ? 'Gizle' : 'Göster';
  });
  const connForm = $('#set-conn');
  if (connForm) bindFieldErrorReset(connForm);
  connForm?.addEventListener('submit', async e => {
    e.preventDefault();
    await withLoading($('button[type=submit]', e.currentTarget), async () => {
      if (await Settings.saveConnection()) toast('Bağlantı bilgileri kaydedildi. Şimdi “Bağlantıyı test et” ile doğrulayın.', { type: 'success' });
    });
  });
  $('#c-test')?.addEventListener('click', e => withLoading(e.currentTarget, async () => {
    const dirty = $('#c-key')?.value || $('#c-password')?.value || $('#c-host')?.value !== (SERVER.connection.host || '')
      || String($('#c-port')?.value) !== String(SERVER.connection.port) || $('#c-user')?.value !== SERVER.connection.username
      || Settings.authType !== SERVER.connection.auth_type || $('#c-name')?.value !== SERVER.name;
    if (dirty && !(await Settings.saveConnection())) return;
    await Settings.test();
  }));

  const pathsForm = $('#set-paths');
  if (pathsForm) bindFieldErrorReset(pathsForm);
  $$('#set-paths [data-pk]').forEach(i => i.addEventListener('input', () => Settings.previewPaths()));
  $('#p-template')?.addEventListener('click', e => {
    const b = e.target.closest('[data-tpl]');
    if (!b) return;
    if (!TEMPLATES[b.dataset.tpl]) { toast('Özel yapı için alanları doğrudan düzenleyin.', { title: 'Özel yapı' }); return; }
    Settings.readPaths();
    Object.assign(Settings.draft, TEMPLATES[b.dataset.tpl]);
    $$('#set-paths [data-pk]').forEach(i => { i.value = Settings.draft[i.dataset.pk] ?? ''; });
    Settings.previewPaths();
  });
  $('#p-root-chips')?.addEventListener('click', e => {
    const b = e.target.closest('[data-root]');
    if (!b) return;
    const rootEl = $('#p-root');
    if (rootEl) rootEl.value = b.dataset.root;
    Settings.previewPaths();
  });
  $('#p-check')?.addEventListener('click', e => {
    const b = e.target.closest('[data-check]');
    if (!b) return;
    Settings.draft.check = b.dataset.check;
    Settings.previewPaths();
  });
  $('#p-reset')?.addEventListener('click', () => {
    Settings.fillPaths({ ...PROFILE_DEFAULT });
    toast('Varsayılan yapı forma yüklendi. Uygulamak için “Yapıyı kaydet”e basın.', { title: 'Varsayılan' });
  });
  $('#p-example-cores')?.addEventListener('click', () => {
    const el = $('#p-cores');
    if (el) {
      el.value = "db 15000\nauth 11002\nchan/ch1_core1 13000\nchan/ch1_core2 13001\nchan/ch99 19999";
      Settings.previewPaths();
      toast('Örnek servis listesi forma yüklendi.', { title: 'Örnek Liste' });
    }
  });
  const detectBox = (tone, ic, html) => {
    const box = $('#paths-result');
    if (!box) return;
    box.className = 'result result--' + tone;
    box.innerHTML = `<span class="result__icon">${icon(ic)}</span><div>${html}</div>`;
    box.hidden = false;
  };
  function renderCandidates(r) {
    const wrap = $('#paths-cands');
    if (!wrap) return;
    if (!r?.found || !r.candidates.length) { wrap.hidden = true; wrap.innerHTML = ''; return; }
    const isActive = c => c.profile.root === SERVER.profile.root && c.profile.srv === SERVER.profile.srv;
    const tag = (ok, label) => `<span class="tag${ok ? ' tag--ok' : ''}">${icon(ok ? 'check' : 'x')}${label}</span>`;
    wrap.innerHTML = `<p class="label">Sunucuda bulunan oyun kopyaları</p>` + r.candidates.map((c, i) => `
      <div class="cand${isActive(c) ? ' is-active' : ''}">
        <div class="cand__main">
          <strong class="mono">${esc(c.root)}</strong>
          <small class="muted">${c.cores_list.length} servis${c.running ? ` · <b class="cand__run">${c.running} çalışıyor</b>` : ''} · kanallar <code>${esc(c.srv)}</code></small>
          <small class="muted">share <code>${esc(c.share)}</code> · quest <code>${esc(c.quest)}</code> · proto <code>${esc(c.conf)}</code></small>
          <div class="cand__tags">${tag(c.found.quest, 'quest')}${tag(c.found.conf, 'item_proto')}${tag(c.found.scripts, 'start/close')}${tag(c.found.srcs, 'source')}</div>
        </div>
        ${isActive(c) ? '<span class="cand__using">' + icon('check') + 'Kullanılıyor</span>' : `<button type="button" class="btn btn--secondary btn--sm" data-use-cand="${i}">Bu yapıyı kullan</button>`}
      </div>`).join('');
    hydrateIcons(wrap);
    wrap.hidden = false;
  }
  $('#paths-cands')?.addEventListener('click', e => {
    const b = e.target.closest('[data-use-cand]');
    if (!b || !AutoDetect.last) return;
    withLoading(b, async () => {
      try {
        const c = AutoDetect.last.candidates[+b.dataset.useCand];
        const r = await Api.post('server/profile', { ...SERVER.profile, ...c.profile });
        applyServer(r.server);
        Settings.fillPaths(SERVER.profile);
        renderCandidates(AutoDetect.last);
        toast(`${c.root} · ${c.cores_list.length} servis`, { type: 'success', title: 'Yapı değiştirildi' });
      } catch (err) { fail(err); }
    });
  });
  $('#p-detect')?.addEventListener('click', e => withLoading(e.currentTarget, async () => {
    detectBox('info', 'search', 'Sunucu taranıyor: kanal klasörleri (CONFIG), db (conf.txt), share, quest, item_proto, start/close betikleri ve çalışan çekirdekler… Bu işlem 1 dakika kadar sürebilir.');
    try {
      const r = await AutoDetect.run({ force: true });
      if (!r) return;
      if (!r.found) { detectBox('warn', 'alert', esc(r.message)); renderCandidates(null); return; }
      if (r.error) { detectBox('warn', 'alert', esc(r.error)); renderCandidates(r); return; }
      const c = r.candidates[0];
      Settings.fillPaths(SERVER.profile);
      detectBox('ok', 'check', `<strong>Oyun bulundu ve kaydedildi:</strong> <code>${esc(c.root)}</code> · ${esc(r.message)}`
        + `<br>Kanallar <code>${esc(c.srv)}</code> · share <code>${esc(c.share)}</code> · quest <code>${esc(c.quest)}</code>`
        + (r.candidates.length > 1 ? '<br>Başka bir kopyayı kullanmak için aşağıdan seçin.' : ''));
      renderCandidates(r);
    } catch (err) { detectBox('error', 'x', esc(err.message)); }
  }));
  pathsForm?.addEventListener('submit', async e => {
    e.preventDefault();
    clearFieldErrors(pathsForm);
    await withLoading($('button[type=submit]', pathsForm), async () => {
      try {
        const r = await Api.post('server/profile', Settings.readPaths());
        applyServer(r.server);
        Settings.fillPaths(SERVER.profile);
        toast(`${SERVER.tokens.root} · ${SERVER.cores.length} servis. Komutlar ve servis listesi güncellendi.`, { type: 'success', title: 'Dizin yapısı kaydedildi' });
      } catch (err) { if (!showFieldError(pathsForm, err)) fail(err); }
    });
  });

  const secForm = $('#set-sec-form') || $('#set-sec');
  if (secForm) {
    bindFieldErrorReset(secForm);
    secForm.addEventListener('submit', async e => {
      e.preventDefault();
      clearFieldErrors(secForm);
      const f = secForm.elements;
      await withLoading($('button[type=submit]', secForm), async () => {
        try {
          await Api.post('settings/security', {
            require_2fa: f.require_2fa ? f.require_2fa.checked : false,
            confirm_critical: f.confirm_critical ? f.confirm_critical.checked : false,
            session_timeout_min: f.session_timeout_min ? f.session_timeout_min.value : 30,
            ip_allowlist: f.ip_allowlist ? f.ip_allowlist.value : '',
          });
          if (f.confirm_critical) ME.confirm_critical = f.confirm_critical.checked;
          if (f.require_2fa) ME.require_2fa = f.require_2fa.checked;
          toast('Güvenlik ayarları kaydedildi.', { type: 'success' });
          if (ME.require_2fa && !ME.totp_enabled) openGate('2fa');
        } catch (err) { if (!showFieldError(secForm, err)) fail(err); }
      });
    });
  }

  const gForm = $('#set-google');
  if (gForm) bindFieldErrorReset(gForm);
  $('#g-copy')?.addEventListener('click', () => copyText($('#g-redirect').textContent, 'Yönlendirme adresi kopyalandı'));
  $('#g-secret-toggle')?.addEventListener('click', () => {
    const inp = $('#g-secret');
    if (inp) inp.type = inp.type === 'password' ? 'text' : 'password';
  });
  gForm?.addEventListener('submit', async e => {
    e.preventDefault();
    clearFieldErrors(gForm);
    const f = gForm.elements;
    await withLoading($('button[type=submit]', gForm), async () => {
      try {
        await Api.post('settings/google', {
          enabled: f.enabled ? f.enabled.checked : false,
          client_id: f.client_id ? f.client_id.value : '',
          client_secret: f.client_secret ? f.client_secret.value : ''
        });
        toast(f.enabled?.checked ? 'Google ile giriş açıldı. Giriş sayfasında “Google ile giriş yap” butonu görünecek.' : 'Google giriş ayarları kaydedildi.', { type: 'success' });
        const s = await Api.get('settings');
        Settings.data = s;
        Settings.fillGoogle();
      } catch (err) { if (!showFieldError(gForm, err)) fail(err); }
    });
  });
  const catForm = $('#set-catalog-form') || $('#set-catalog');
  if (catForm) bindFieldErrorReset(catForm);
  const showCatalog = st => {
    const box = $('#cat-status');
    if (!box) return;
    const ok = st.source === 'remote' || st.source === 'builtin';
    const isLocal = !st.url || st.url.includes('Yerel');
    const safeName = esc(st.name || '');
    box.className = 'result result--' + (ok ? 'ok' : st.enabled ? 'warn' : 'info');
    box.innerHTML = `<span class="result__icon">${icon(ok ? 'check' : st.enabled ? 'alert' : 'info')}</span><div>`
      + (ok ? `<strong>${isLocal ? 'Sistem kataloğu devrede (Yerel)' : 'Merkezi API kataloğu kullanılıyor'}</strong> · ${safeName || 'Kontrol Merkezi Kataloğu'} · sürüm ${esc(st.version)}` : `<strong>Katalog devre dışı</strong>${st.error ? ' · ' + esc(st.error) : ''}`)
      + `<br>${st.counts.packages} paket · ${st.counts.families} sürüm ailesi · ${st.counts.tools} güvenlik aracı · özel: ${st.custom.packages} paket, ${st.custom.tools} araç`
      + (st.checked_at ? ` · son kontrol ${esc(timeAgo(st.checked_at))}` : '') + '</div>';
    box.hidden = false;
  };
  Settings.fillCatalog = async () => {
    if (!catForm) return;
    try {
      const r = await Api.get('catalog');
      if (catForm.elements?.enabled) catForm.elements.enabled.checked = r.catalog.enabled;
      if (catForm.elements?.url) catForm.elements.url.value = (r.catalog.url && !r.catalog.url.includes('Yerel')) ? r.catalog.url : '';
      showCatalog(r.catalog);
    } catch (e) { fail(e); }
  };
  catForm?.addEventListener('submit', async e => {
    e.preventDefault();
    clearFieldErrors(catForm);
    await withLoading($('button[type=submit]', catForm), async () => {
      try {
        const r = await Api.post('settings/catalog', {
          enabled: catForm.elements?.enabled ? catForm.elements.enabled.checked : true,
          url: catForm.elements?.url ? catForm.elements.url.value.trim() : ''
        });
        showCatalog(r.catalog);
        toast(r.catalog.source === 'remote' ? 'Katalog güncellendi.' : 'Kaydedildi; yerleşik katalog kullanılıyor.', { type: r.catalog.source === 'remote' || !r.catalog.enabled ? 'success' : 'warning' });
        Pkgs.data = null;
        Sec.data = null;
      } catch (err) { if (!showFieldError(catForm, err)) fail(err); }
    });
  });
  $('#cat-refresh')?.addEventListener('click', e => withLoading(e.currentTarget, async () => {
    try { const r = await Api.post('catalog/refresh', {}); showCatalog(r.catalog); Pkgs.data = null; Sec.data = null; } catch (err) { fail(err); }
  }));

  const aiForm = $('#set-ai');
  if (aiForm) bindFieldErrorReset(aiForm);
  const saveAi = async (extra = {}) => {
    const f = aiForm.elements;
    const r = await Api.post('settings/ai', { enabled: f.enabled.checked, api_key: f.api_key.value.trim(), model: f.model.value, ...extra });
    Settings.data.ai = r.ai;
    Settings.fillAi();
    return r.ai;
  };
  aiForm?.addEventListener('submit', async e => {
    e.preventDefault();
    clearFieldErrors(aiForm);
    await withLoading($('button[type=submit]', aiForm), async () => {
      try {
        const ai = await saveAi();
        toast(ai.enabled ? 'Yapay zekâ açık. Derleme hatalarında “Yapay zekâ ile analiz et” kullanılabilir.' : 'Yapay zekâ ayarları kaydedildi.', { type: 'success' });
      } catch (err) { if (!showFieldError(aiForm, err)) fail(err); }
    });
  });
  $('#ai-test')?.addEventListener('click', e => withLoading(e.currentTarget, async () => {
    const box = $('#ai-result');
    try {
      if (aiForm.elements.api_key.value.trim()) await saveAi();
      const r = await Api.post('settings/ai/test', {});
      box.className = 'result result--ok';
      box.innerHTML = `<span class="result__icon">${icon('check')}</span><div><strong>${esc((r.provider || 'AI').toUpperCase())} yanıt verdi</strong> · ${esc(r.model)} · ${r.ms} ms</div>`;
    } catch (err) {
      box.className = 'result result--error';
      box.innerHTML = `<span class="result__icon">${icon('x')}</span><div>${esc(err.message)}</div>`;
    }
    box.hidden = false;
  }));
  $('#ai-remove')?.addEventListener('click', async () => {
    if (!await dialog({ title: 'API anahtarı silinsin mi?', message: 'Yapay zekâ analizi kapanır.', confirmText: 'Sil', tone: 'danger' })) return;
    try { await saveAi({ remove_key: true }); toast('Anahtar silindi.', { type: 'success' }); } catch (err) { fail(err); }
  });

  $('#term-check')?.addEventListener('click', e => withLoading(e.currentTarget, async () => {
    try {
      const r = await Api.post('server/test', {});
      Settings.fillTerm(r.tmux);
      toast(r.tmux ? 'tmux kurulu: terminal bağlantısı koparsa aynı oturuma dönülür.' : 'tmux kurulu değil. Sunucuda bir kez “pkg install -y tmux” çalıştırmanız önerilir.', { type: r.tmux ? 'success' : 'warning', title: 'Canlı terminal' });
    } catch (err) { fail(err); }
  }));

  $$('input[name=theme]').forEach(r => r.addEventListener('change', () => Theme.set(r.value)));
  document.addEventListener('themechange', () => Settings.syncTheme());
  $$('[data-set-link]').forEach(a => a.addEventListener('click', e => {
    e.preventDefault();
    Settings.focusSection(a.getAttribute('href').slice(1));
  }));

  /* Updates & Integrity Handlers */
  const updForm = $('#upd-settings-form');
  if (updForm) {
    bindFieldErrorReset(updForm);
    updForm.addEventListener('submit', async e => {
      e.preventDefault();
      await withLoading($('#upd-btn-save'), async () => {
        try {
          const f = updForm.elements;
          const autoCheckEl = $('#upd-auto-check') || f.auto_check;
          const r = await Api.post('settings/updates/save', {
            owner: f.owner ? f.owner.value.trim() : '',
            repo: f.repo ? f.repo.value.trim() : '',
            channel: f.channel ? f.channel.value : 'stable',
            token: f.token ? f.token.value.trim() : '',
            auto_check: autoCheckEl ? autoCheckEl.checked : true,
          });
          Settings.updatesData.settings = r.settings;
          Settings.updatesData.check = r.check;
          Settings.fillUpdates();
          toast('GitHub güncelleme ayarları kaydedildi.', { type: 'success' });
        } catch (err) { fail(err); }
      });
    });

    ($('#upd-btn-check') || $('#upd-btn-check-now'))?.addEventListener('click', async e => {
      await withLoading(e.currentTarget, async () => {
        try {
          const r = await Api.post('settings/updates/check', {});
          Settings.updatesData.check = r.check;
          Settings.renderCheckResult(r.check);
          toast(r.check.has_update ? 'Yeni sürüm mevcut!' : 'Sisteminiz güncel.', { type: r.check.has_update ? 'info' : 'success' });
        } catch (err) { fail(err); }
      });
    });

    ($('#upd-btn-test') || $('#upd-btn-test-conn'))?.addEventListener('click', async e => {
      const resBox = $('#upd-test-result');
      if (resBox) resBox.hidden = true;
      const f = updForm.elements;
      const owner = f.owner ? f.owner.value.trim() : ($('#upd-owner')?.value.trim() || '');
      const repo = f.repo ? f.repo.value.trim() : ($('#upd-repo')?.value.trim() || '');
      const token = f.token ? f.token.value.trim() : ($('#upd-token')?.value.trim() || '');
      const hasSavedToken = Settings.updatesData?.settings?.has_token;

      if (!owner && !repo && !token && !hasSavedToken) {
        if (resBox) {
          resBox.className = 'result result--warning';
          resBox.innerHTML = `<span class="result__icon">${icon('alert')}</span><div><strong>Henüz bilgi girilmedi</strong><div>Test etmek için lütfen bir GitHub Token veya Kullanıcı ve Depo adını doldurun.</div></div>`;
          resBox.hidden = false;
        }
        toast('Test etmek için lütfen en az bir Token veya Depo adı girin.', { type: 'warning' });
        return;
      }

      await withLoading(e.currentTarget, async () => {
        try {
          const r = await Api.post('settings/updates/test', {
            owner: owner,
            repo: repo,
            token: token,
          });
          const t = r.test;
          if (t.ok) {
            if (resBox) {
              resBox.className = 'result result--ok';
              let html = `<span class="result__icon">${icon('check')}</span><div><strong>${esc(t.summary || 'GitHub Bağlantısı Başarılı')} (${t.ms} ms)</strong>`;
              if (t.authenticated && t.user) {
                html += `<div>Kullanıcı: <strong>@${esc(t.user.login)}</strong> (${esc(t.user.name || t.user.type)}) · İzinler: <code>${esc(t.scopes)}</code></div>`;
              } else if (t.authenticated) {
                html += `<div>Token Doğrulandı · İzinler: <code>${esc(t.scopes)}</code></div>`;
              } else {
                html += `<div>Anonim İstek (Token girilmedi)</div>`;
              }
              if (t.repo) {
                html += `<div>Depo: <strong>${esc(t.repo.full_name)}</strong> (${t.repo.private ? '🔒 Özel Depo' : '🌐 Açık Depo'}) · Dal: <code>${esc(t.repo.default_branch)}</code></div>`;
              }
              if (t.rate_limit) {
                html += `<div class="muted sm" style="margin-top:3px;">Kalan İstek Kotası: <strong>${t.rate_limit.remaining}</strong> / ${t.rate_limit.limit}</div>`;
              }
              html += `</div>`;
              resBox.innerHTML = html;
              resBox.hidden = false;
            }

            const toastMsg = t.authenticated
              ? (t.user ? `Token doğrulandı: @${t.user.login}` : 'GitHub Token geçerli!')
              : `Depo bulundu: ${t.repo ? t.repo.full_name : 'Başarılı'}`;
            toast(toastMsg, { type: 'success' });
          } else {
            if (resBox) {
              resBox.className = 'result result--error';
              resBox.innerHTML = `<span class="result__icon">${icon('x')}</span><div><strong>Test Başarısız (${t.ms} ms)</strong><div>${esc(t.error)}</div></div>`;
              resBox.hidden = false;
            }
            toast(t.error, { type: 'danger', title: 'Test Başarısız' });
          }
        } catch (err) {
          if (resBox) {
            resBox.className = 'result result--error';
            resBox.innerHTML = `<span class="result__icon">${icon('x')}</span><div><strong>Hata</strong><div>${esc(err.message)}</div></div>`;
            resBox.hidden = false;
          }
          fail(err, 'Test Başarısız');
        }
      });
    });

    $('#upd-btn-preflight')?.addEventListener('click', async e => {
      await withLoading(e.currentTarget, async () => {
        try {
          const r = await Api.post('settings/updates/preflight', {});
          const p = r.preflight;
          if (p.ok) {
            toast('Tüm sistem gereksinimleri ve izinler uygun!', { type: 'success', title: 'Ön Kontrol Başarılı' });
          } else {
            dialog({
              title: 'Ön Kontrol Uyarısı',
              tone: 'danger',
              iconName: 'alert',
              confirmText: 'Tamam',
              message: `Güncelleme öncesi bazı gereksinimler karşılanamadı:<ul class="mini-list">${p.errors.map(err => `<li>${esc(err)}</li>`).join('')}</ul>`,
            });
          }
        } catch (err) { fail(err); }
      });
    });

    ($('#upd-btn-apply') || $('#upd-btn-install'))?.addEventListener('click', async e => {
      const c = Settings.updatesData?.check;
      if (!c || !c.has_update) return;
      const ok = await dialog({
        title: `v${c.latest_version} Sürümüne Güncellensin mi?`,
        tone: 'primary',
        iconName: 'download',
        confirmText: 'Güncellemeyi Başlat',
        message: `Kontrol Merkezi v${c.latest_version} sürümüne güncellenecek.<br><br>
          İşlem sırasında <strong>otomatik ön-yedek</strong> alınacak, paket doğrulanacak ve veritabanı migrationları uygulanacaktır.`,
      });
      if (!ok) return;

      await withLoading(e.currentTarget, async () => {
        try {
          toast('Güncelleme paketi indiriliyor ve kuruluyor. Lütfen bekleyin...', { type: 'info', timeout: 15000 });
          const res = await Api.post('settings/updates/apply', {
            version: c.latest_version,
            download_url: c.download_url,
          });
          toast(res.message, { type: 'success', title: 'Güncelleme Tamamlandı', timeout: 10000 });
          setTimeout(() => location.reload(), 2000);
        } catch (err) { fail(err, 'Güncelleme Başarısız'); }
      });
    });

    $('#upd-btn-refresh-logs')?.addEventListener('click', async e => {
      await withLoading(e.currentTarget, async () => {
        await Settings.loadLogs();
        toast('Güncelleme günlüğü yenilendi.', { type: 'info' });
      });
    });

    $('#upd-backups-container')?.addEventListener('click', async e => {
      const btn = e.target.closest('[data-upd-rollback]');
      if (!btn) return;
      const file = btn.dataset.updRollback;
      const ok = await dialog({
        title: 'Sistem Yedeği Geri Yüklensin mi?',
        tone: 'danger',
        iconName: 'alert',
        confirmText: 'Yedeği Geri Yükle',
        message: `<span class="mono">${esc(file)}</span> yedeği geri yüklenecektir.<br><br>
          Tüm kaynak kodlar ve veritabanı yedeğin alındığı ana geri dönecektir. Devam etmek istiyor musunuz?`,
      });
      if (!ok) return;

      await withLoading(btn, async () => {
        try {
          const res = await Api.post('settings/updates/rollback', { backup_file: file });
          toast(res.message, { type: 'success', title: 'Geri Yükleme Tamamlandı', timeout: 10000 });
          setTimeout(() => location.reload(), 2000);
        } catch (err) { fail(err, 'Geri Yükleme Başarısız'); }
      });
    });

    /* Segmented Channel Buttons */
    $('#upd-channel-pills')?.addEventListener('click', e => {
      const btn = e.target.closest('[data-chan]');
      if (!btn) return;
      const chan = btn.dataset.chan;
      $$('#upd-channel-pills button').forEach(b => b.classList.toggle('is-active', b === btn));
      const hidden = $('#upd-channel');
      if (hidden) hidden.value = chan;
      const tag = chan === 'stable' ? 'Kararlı' : 'Beta';
      if ($('#upd-channel-tag')) $('#upd-channel-tag').textContent = tag;
      if ($('#upd-dist-badge')) $('#upd-dist-badge').textContent = tag;
    });

    /* Token Eye & Change Handlers */
    ($('#upd-token-eye') || $('#upd-token-toggle-btn'))?.addEventListener('click', () => {
      const input = $('#upd-token');
      if (!input) return;
      input.type = input.type === 'password' ? 'text' : 'password';
      const span = $('#upd-token-toggle-btn span');
      if (span) span.textContent = input.type === 'password' ? 'Göster' : 'Gizle';
    });
    $('#upd-token-change-btn')?.addEventListener('click', () => {
      const input = $('#upd-token');
      if (!input) return;
      input.value = '';
      input.type = 'text';
      input.placeholder = 'ghp_...';
      input.focus();
    });

    /* Copy SHA-256 Hash */
    $('#upd-btn-copy-hash')?.addEventListener('click', async () => {
      const hash = $('#upd-dist-hash')?.textContent?.trim();
      if (!hash) return;
      try {
        await navigator.clipboard.writeText(hash);
        toast('SHA-256 kontrol özeti panoya kopyalandı.', { type: 'success' });
      } catch {
        toast('Kopyalama başarısız.', { type: 'warning' });
      }
    });

    /* AI Key Eye Toggle & Provider Selector */
    $('#ai-key-toggle-btn')?.addEventListener('click', e => {
      const input = $('#ai-key');
      if (!input) return;
      const isPass = input.type === 'password';
      input.type = isPass ? 'text' : 'password';
      const span = e.currentTarget.querySelector('span');
      if (span) span.textContent = isPass ? 'Gizle' : 'Göster';
    });
    $('#ai-provider-select')?.addEventListener('change', e => {
      const prov = e.target.value;
      const modelSelect = $('#ai-model');
      if (!modelSelect) return;
      const opts = [...modelSelect.options];
      const match = opts.find(o => {
        if (prov === 'openai') return o.value.startsWith('gpt-') || o.value.startsWith('o1');
        if (prov === 'gemini') return o.value.startsWith('gemini-');
        if (prov === 'claude') return o.value.startsWith('claude-');
        return false;
      });
      if (match) {
        modelSelect.value = match.value;
        modelSelect.dispatchEvent(new Event('change'));
      }
    });

    /* Backup & Audit Actions in Integrated Card */
    $('#sec-btn-create-backup')?.addEventListener('click', () => {
      location.hash = '#backups';
      setTimeout(() => $('#btn-create-backup')?.click(), 100);
    });
    $('#sec-btn-export-audit')?.addEventListener('click', () => {
      location.hash = '#users';
      setTimeout(() => {
        const auditTab = $('[data-utab="audit"]');
        if (auditTab) auditTab.click();
      }, 100);
    });
  }

  /* =====================================================================
     Command palette
     ===================================================================== */
  const pal = $('#palette'), palIn = $('#palette-input'), palList = $('#palette-list');
  let palItems = [], palIdx = 0;
  function commands() {
    const list = [];
    Object.entries(VIEWS).forEach(([k, v]) => { if (allowed(k)) list.push({ group: 'Sayfalar', label: v.title, icon: { dashboard: 'grid', files: 'folder', terminal: 'terminal', logs: 'list', users: 'users', settings: 'settings', account: 'user' }[k], run: () => go(k) }); });
    if (can('server.control') && SERVER?.configured) {
      list.push(
        { group: 'Sunucu', label: 'Sunucuyu başlat', icon: 'play', hint: SERVER.tokens.start, run: () => serverAction('start') },
        { group: 'Sunucu', label: 'Sunucuyu durdur', icon: 'square', hint: SERVER.tokens.stop, run: () => serverAction('stop') },
        { group: 'Sunucu', label: 'Sunucuyu yeniden başlat', icon: 'refresh', run: () => serverAction('restart') },
        { group: 'Sunucu', label: 'Quest derle', icon: 'code', run: () => { go('dashboard'); Quick.run('quest'); } },
        { group: 'Sunucu', label: 'Temizle', icon: 'eraser', hint: SERVER.tokens.clear, run: () => { go('dashboard'); Quick.run('clear'); } },
        { group: 'Sunucu', label: 'Oyun yedeği al', icon: 'archive', run: () => { go('dashboard'); Quick.run('backup'); } },
      );
    }
    if (can('files.read') && SERVER) {
      list.push(
        { group: 'Dosyalar', label: 'Quest klasörüne git', icon: 'folder', hint: SERVER.tokens.quest, run: () => { go('files'); FM.cd(SERVER.tokens.quest); } },
        { group: 'Dosyalar', label: 'Proto (conf) klasörüne git', icon: 'folder', hint: SERVER.tokens.conf, run: () => { go('files'); FM.cd(SERVER.tokens.conf); } },
        { group: 'Dosyalar', label: 'Kanal klasörüne git', icon: 'folder', hint: SERVER.tokens.srv, run: () => { go('files'); FM.cd(SERVER.tokens.srv); } },
      );
    }
    if (can('terminal')) {
      list.push(
        { group: 'Komutlar', label: 'Komut kütüphanesini aç', icon: 'book', run: () => { go('terminal'); setTimeout(() => Lib.show('ready'), 80); } },
        { group: 'Komutlar', label: 'Yeni kullanıcı komutu ekle', icon: 'plus', run: () => { go('terminal'); setTimeout(() => Lib.edit(), 80); } },
      );
    }
    if (can('users.manage')) list.push({ group: 'Yönetim', label: 'Kullanıcı ekle', icon: 'plus', run: () => { go('users'); setTimeout(() => openUserModal(), 80); } });
    list.push(
      { group: 'Tercihler', label: 'Açık / koyu tema', icon: 'moon', run: () => Theme.toggle() },
      { group: 'Hesap', label: 'Çıkış yap', icon: 'logout', run: logout },
    );
    return list;
  }
  function openPalette() {
    closeMenu();
    palIn.value = '';
    renderPalette();
    openOverlay(pal);
    setTimeout(() => palIn.focus(), 30);
  }
  const closePalette = () => closeOverlay(pal);
  function renderPalette() {
    const q = palIn.value.trim().toLocaleLowerCase('tr');
    const extra = can('terminal') ? Lib.paletteItems(!!q) : [];
    palItems = [...commands(), ...extra].filter(c => !q || `${c.label} ${c.hint || ''} ${c.group}`.toLocaleLowerCase('tr').includes(q)).slice(0, 80);
    palIdx = 0;
    if (!palItems.length) { palList.innerHTML = `<div class="palette__empty">“${esc(palIn.value)}” için sonuç bulunamadı.</div>`; return; }
    let html = '', g = null;
    palItems.forEach((c, i) => {
      if (c.group !== g) { g = c.group; html += `<div class="palette__group">${g}</div>`; }
      html += `<button class="palette__item${i === 0 ? ' is-active' : ''}" data-pi="${i}" role="option" aria-selected="${i === 0}">${icon(c.icon)}<span>${esc(c.label)}</span>${c.hint ? `<small>${esc(c.hint)}</small>` : ''}</button>`;
    });
    palList.innerHTML = html;
  }
  function markPal() {
    $$('.palette__item', palList).forEach((b, i) => { b.classList.toggle('is-active', i === palIdx); b.setAttribute('aria-selected', i === palIdx); });
    $('.palette__item.is-active', palList)?.scrollIntoView({ block: 'nearest' });
  }
  function runPal(i) { const c = palItems[i]; if (!c) return; closePalette(); setTimeout(() => c.run(), 60); }
  palIn.addEventListener('input', renderPalette);
  palIn.addEventListener('keydown', e => {
    if (!palItems.length) return;
    if (e.key === 'ArrowDown') { e.preventDefault(); palIdx = (palIdx + 1) % palItems.length; markPal(); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); palIdx = (palIdx - 1 + palItems.length) % palItems.length; markPal(); }
    else if (e.key === 'Enter') { e.preventDefault(); runPal(palIdx); }
  });
  palList.addEventListener('click', e => { const b = e.target.closest('[data-pi]'); if (b) runPal(+b.dataset.pi); });
  palList.addEventListener('mousemove', e => { const b = e.target.closest('[data-pi]'); if (b && +b.dataset.pi !== palIdx) { palIdx = +b.dataset.pi; markPal(); } });
  pal.addEventListener('mousedown', e => { if (e.target === pal) closePalette(); });
  $('#palette-btn').addEventListener('click', openPalette);

  /* =====================================================================
     Global keys
     ===================================================================== */
  document.addEventListener('keydown', e => {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k' && !gate.classList.contains('is-open')) {
      if (current === 'terminal' && document.activeElement?.closest('.xterm')) return; // Ctrl+K belongs to the shell there
      e.preventDefault();
      pal.hidden ? openPalette() : closePalette();
      return;
    }
    if (e.key !== 'Escape') return;
    if (!menu.hidden) { closeMenu(); return; }
    if (!pal.hidden) { closePalette(); return; }
    if (Lib.modalOpen()) { Lib.closeModal(); return; }
    if (!userModal.hidden) { closeOverlay(userModal); return; }
    if (!outModal.hidden) { closeOverlay(outModal); return; }
    if (!editor.hidden) { Editor.close(); return; }
    if (Lib.drawerOpen()) { Lib.close(); return; }
    if (Term.isFull()) { Term.fullscreen(false); return; }
    app.classList.remove('nav-open');
  });
  window.addEventListener('beforeunload', e => {
    if (!editor.hidden && edText.value !== Editor.orig) { e.preventDefault(); e.returnValue = ''; }
  });

  /* =====================================================================
     Boot
     ===================================================================== */
  try {
    const s = await Api.get('session');
    if (!s.user) { location.href = M2URL.home; return; }
    ME = s.user;
    Api.csrf = s.csrf;
  } catch (e) {
    document.body.classList.remove('is-booting');
    fail(e);
    return;
  }
  applyPerms();
  renderMe();
  document.body.classList.remove('is-booting');

  if (ME.restriction) { openGate(ME.restriction); return; }

  const left = sessionStorage.getItem('m2-recovery-left');
  if (left !== null) {
    sessionStorage.removeItem('m2-recovery-left');
    toast(`Yedek kodla giriş yaptınız. ${left} yedek kodunuz kaldı.`, { type: +left <= 3 ? 'warning' : 'info', title: 'Yedek kod kullanıldı', timeout: 9000 });
  }

  try { await loadServer(); } catch (e) { fail(e); }
  AutoDetect.maybeRun();
  if (can('build')) Build.refresh();
  if (can('settings.manage')) Sec.load(true);
  const first = Object.keys(VIEWS).find(allowed) || 'account';
  const h = location.hash.slice(1);
  setView(VIEWS[h] && allowed(h) ? h : first);
  if (current !== 'dashboard') Activity.load();
});
