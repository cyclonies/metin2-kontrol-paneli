/*!
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
/* installation wizard */
'use strict';

document.addEventListener('DOMContentLoaded', async () => {
  const A = (action) => `${M2URL.install}?action=${action}`;
  const get = (action) => Api.call('GET', A(action));
  const post = (action, data) => Api.call('POST', A(action), data);

  const done = { 1: false, 2: false, 3: false, 4: false };
  let step = 1;
  let detectedProfile = null;

  function go(n) {
    step = n;
    $$('.wstep').forEach(s => { s.hidden = Number(s.dataset.step) !== n; });
    $$('#steps li').forEach(li => {
      const k = Number(li.dataset.step);
      li.classList.toggle('is-active', k === n);
      li.classList.toggle('is-done', k !== n && (k < n || done[k] === true)); // force must be a real boolean
    });
    const first = $(`.wstep[data-step="${n}"] input:not([type=checkbox]), .wstep[data-step="${n}"] button.btn--primary`);
    setTimeout(() => first && first.focus({ preventScroll: true }), 30);
    window.scrollTo({ top: 0, behavior: 'smooth' });
    if (n === 5) renderSummary();
  }
  $$('[data-back]').forEach(b => b.addEventListener('click', () => go(step - 1)));

  function result(el, type, html) {
    el.className = `result result--${type}`;
    el.innerHTML = `<span class="result__icon">${icon(type === 'ok' ? 'check' : type === 'warn' ? 'alert' : type === 'info' ? 'info' : 'x')}</span><div>${html}</div>`;
    el.hidden = false;
  }

  /* ------------------------------------------------------------------ 1. requirements */
  async function checkRequirements() {
    const list = $('#req-list');
    list.innerHTML = '<li class="checks__loading"><span class="spinner"></span>Kontrol ediliyor…</li>';
    $('#req-next').disabled = true;
    try {
      const r = await get('requirements');
      list.innerHTML = r.checks.map(c => `<li class="${c.ok ? 'is-ok' : c.required ? 'is-fail' : 'is-warn'}">
          <span class="checks__icon">${icon(c.ok ? 'check' : c.required ? 'x' : 'alert')}</span>
          <span><strong>${esc(c.label)}</strong><small>${esc(c.detail)}</small></span>
          ${!c.required ? '<span class="badge badge--outline">İsteğe bağlı</span>' : ''}
        </li>`).join('');
      done[1] = r.ok;
      $('#req-next').disabled = !r.ok;
      if (!r.ok) toast('Kırmızı işaretli gereksinimleri giderip “Tekrar kontrol et”e basın.', { type: 'warning', title: 'Eksikler var' });
    } catch (e) {
      list.innerHTML = `<li class="is-fail"><span class="checks__icon">${icon('x')}</span><span><strong>Kontrol yapılamadı</strong><small>${esc(e.message)}</small></span></li>`;
    }
  }
  $('#req-retry').addEventListener('click', checkRequirements);
  $('#req-next').addEventListener('click', () => go(2));

  /* ------------------------------------------------------------------ 2. database */
  const dbForm = $('#db-form');
  bindFieldErrorReset(dbForm);
  const dbData = () => ({
    host: $('#db-host').value.trim(),
    port: $('#db-port').value.trim(),
    user: $('#db-user').value.trim(),
    pass: $('#db-pass').value,
    name: $('#db-name').value.trim(),
    create_user: $('#db-create-user').checked,
  });

  async function detectDb() {
    try {
      const r = await get('db_detect');
      const box = $('#db-detect');
      if (r.found) {
        $('#db-host').value = r.host;
        $('#db-port').value = r.port;
        $('#db-user').value = r.user;
        $('#db-pass').value = '';
        box.className = 'notice notice--ok';
        box.innerHTML = `${icon('check')}<div><strong>Yerel MySQL bulundu</strong> · ${esc(r.server)} (${esc(r.user)}@${esc(r.host)}). Bilgiler otomatik dolduruldu.</div>`;
      } else {
        box.className = 'notice notice--info';
        box.innerHTML = `${icon('info')}<div>Yerel MySQL otomatik bulunamadı. Laragon’da <strong>Start All</strong> ile MySQL’i başlatın veya bilgileri elle girin.</div>`;
      }
      box.hidden = false;
    } catch { /* manual entry still works */ }
  }

  function describeDb(r) {
    const d = r.database;
    const type = d.conflict ? 'error' : d.ours ? 'info' : (d.exists && d.tables) ? 'warn' : 'ok';
    let html = `<strong>Bağlantı başarılı</strong> · ${esc(r.server)}<br>${esc(d.message)}`;
    if ($('#db-create-user').checked && !r.can_create_user) {
      html += '<br><span class="muted">Bu MySQL kullanıcısının yeni kullanıcı oluşturma yetkisi yok; mevcut kullanıcı kullanılacak.</span>';
    }
    return [type, html];
  }

  $('#db-test').addEventListener('click', (e) => withLoading(e.currentTarget, async () => {
    clearFieldErrors(dbForm);
    try {
      const r = await post('db_test', dbData());
      const [type, html] = describeDb(r);
      result($('#db-result'), type, html);
      $('#db-create-user').disabled = !r.can_create_user;
      if (!r.can_create_user) $('#db-create-user').checked = false;
    } catch (err) {
      if (!showFieldError(dbForm, err) || err.code === 'db_connect') result($('#db-result'), 'error', esc(err.message));
    }
  }));

  $('#db-setup').addEventListener('click', (e) => withLoading(e.currentTarget, async () => {
    clearFieldErrors(dbForm);
    try {
      const r = await post('db_setup', dbData());
      done[2] = true;
      result($('#db-result'), 'ok', `<strong>Veritabanı hazır</strong> · <code>${esc(r.database)}</code>`
        + (r.dedicated_user ? ` · panel kullanıcısı <code>${esc(r.db_user)}</code> oluşturuldu` : ''));
      if (r.existing_admins > 0) {
        done[3] = true;
        toast('Bu veritabanında önceki kurulumdan bir yönetici hesabı var; o hesapla giriş yapabilirsiniz.', { title: 'Önceki kurulum bulundu', timeout: 7000 });
        go(4);
      } else {
        go(3);
      }
    } catch (err) {
      if (!showFieldError(dbForm, err) || err.code === 'db_connect') result($('#db-result'), 'error', esc(err.message));
    }
  }));

  /* ------------------------------------------------------------------ 3. admin */
  const adForm = $('#admin-form');
  bindFieldErrorReset(adForm);
  bindPasswordMeter($('#ad-pass'), $('#ad-meter'));
  // Suggest a username from the display name
  $('#ad-name').addEventListener('input', () => {
    const u = $('#ad-username');
    if (u.dataset.touched) return;
    u.value = $('#ad-name').value.toLocaleLowerCase('tr').normalize('NFD').replace(/[̀-ͯ]/g, '')
      .replace(/ı/g, 'i').replace(/[^a-z0-9]+/g, '.').replace(/^\.+|\.+$/g, '').slice(0, 32);
  });
  $('#ad-username').addEventListener('input', (e) => { e.target.dataset.touched = '1'; });

  $('#admin-save').addEventListener('click', (e) => withLoading(e.currentTarget, async () => {
    clearFieldErrors(adForm);
    const data = Object.fromEntries(new FormData(adForm));
    if (!data.display_name.trim()) return showFieldError(adForm, { field: 'display_name', message: 'Ad soyad gerekli.' });
    if (data.password !== data.password_confirm) return showFieldError(adForm, { field: 'password_confirm', message: 'Şifreler eşleşmiyor.' });
    try {
      await post('admin', data);
      done[3] = true;
      toast(`${data.username} hesabı oluşturuldu.`, { type: 'success' });
      go(4);
    } catch (err) {
      if (!showFieldError(adForm, err)) toast(err.message, { type: 'danger' });
      if (err.code === 'install_owner') go(2);
    }
  }));

  /* ------------------------------------------------------------------ 4. server */
  const svForm = $('#srv-form');
  bindFieldErrorReset(svForm);
  let authType = 'password';
  $('#sv-auth').addEventListener('click', (e) => {
    const b = e.target.closest('[data-m]');
    if (!b) return;
    authType = b.dataset.m;
    $$('#sv-auth button').forEach(x => x.classList.toggle('is-active', x === b));
    $$('#srv-form [data-auth]').forEach(f => { f.hidden = f.dataset.auth !== authType; });
  });
  const svData = () => ({
    name: 'm2srv-01',
    host: $('#sv-host').value.trim(),
    port: $('#sv-port').value.trim() || '22',
    username: $('#sv-user').value.trim(),
    auth_type: authType,
    secret: authType === 'key' ? $('#sv-key').value : $('#sv-pass').value,
    passphrase: authType === 'key' ? $('#sv-passphrase').value : '',
  });

  $('#srv-test').addEventListener('click', (e) => withLoading(e.currentTarget, async () => {
    clearFieldErrors(svForm);
    $('#srv-detect').hidden = true;
    const d = svData();
    try {
      await post('server_save', d);
    } catch (err) {
      const map = { secret: authType === 'key' ? 'sv-key' : 'sv-pass' };
      if (err.field && map[err.field]) err.field = map[err.field];
      else if (err.field) err.field = 'sv-' + ({ host: 'host', port: 'port', username: 'user' }[err.field] || err.field);
      if (!showFieldError(svForm, err)) result($('#srv-result'), 'error', esc(err.message));
      return;
    }
    try {
      const r = await post('server_test', {});
      done[4] = true;
      $('#srv-next').disabled = false;
      result($('#srv-result'), r.freebsd ? 'ok' : 'warn',
        `<strong>Bağlantı başarılı</strong> · ${esc(r.system)} · kullanıcı <code>${esc(r.user)}</code> · ${r.ms} ms<br>`
        + `<span class="muted">Sunucu kimliği kaydedildi: <code>${esc(r.fingerprint)}</code></span>`
        + (r.freebsd ? '' : '<br>Bu sunucu FreeBSD değil; panel FreeBSD için optimize edildi, bazı ölçümler görünmeyebilir.'));
      detectLayout();
    } catch (err) {
      result($('#srv-result'), 'error', esc(err.message));
    }
  }));

  async function detectLayout() {
    const box = $('#srv-detect');
    result(box, 'info', '<span class="spinner"></span> Oyun dosyaları aranıyor (kanallar, db, share, quest, item_proto, start/close, çalışan çekirdekler)…');
    try {
      const r = await post('server_detect', {});
      if (!r.found) {
        detectedProfile = null;
        result(box, 'warn', `<strong>Yapı otomatik bulunamadı.</strong> ${esc(r.message)} Panelde Ayarlar → Dizin yapısı’ndan girebilirsiniz.`);
        return;
      }
      detectedProfile = r.profile;
      const c = r.candidates[0];
      const cores = c.cores_list || [];
      const status = r.applied
        ? `<div class="result__actions"><span class="badge badge--success">${icon('check')}Otomatik kaydedildi</span></div>`
        : `<div class="result__actions"><button class="btn btn--primary btn--sm" type="button" id="apply-profile">${icon('check')}Bu yapıyı kullan</button></div>`
          + (r.error ? `<p class="muted sm">${esc(r.error)}</p>` : '');
      result(box, 'ok', `<strong>Oyun bulundu:</strong> <code>${esc(c.root)}</code> · ${esc(r.message)}
        <ul class="mini-list">
          <li>Kanallar: <code>${esc(c.srv)}</code></li>
          <li>Share: <code>${esc(c.share)}</code></li>
          <li>Quest: <code>${esc(c.quest)}</code>${c.found.quest ? '' : ' <span class="muted">(tahmin)</span>'}</li>
          <li>item_proto: <code>${esc(c.conf)}</code>${c.found.conf ? '' : ' <span class="muted">(tahmin)</span>'}</li>
          ${cores.map(x => `<li><code>${esc(x)}</code></li>`).join('')}
        </ul>${status}`);
      $('#apply-profile')?.addEventListener('click', (ev) => withLoading(ev.currentTarget, async () => {
        try {
          await post('profile_save', detectedProfile);
          ev.currentTarget.outerHTML = `<span class="badge badge--success">${icon('check')}Kaydedildi</span>`;
          toast('Dizin yapısı kaydedildi. Panelden dilediğiniz zaman düzenleyebilirsiniz.', { type: 'success' });
        } catch (err) { toast(err.message, { type: 'danger' }); }
      }));
    } catch (err) {
      result(box, 'warn', `Yapı taranamadı: ${esc(err.message)}`);
    }
  }

  $('#srv-skip').addEventListener('click', () => go(5));
  $('#srv-next').addEventListener('click', () => go(5));

  /* ------------------------------------------------------------------ 5. finish */
  function renderSummary() {
    const items = [
      ['database', 'Veritabanı', done[2] ? 'Hazır' : 'Eksik', done[2]],
      ['user', 'Yönetici hesabı', done[3] ? 'Hazır' : 'Eksik', done[3]],
      ['server', 'Oyun sunucusu', done[4] ? 'Bağlandı' : 'Daha sonra Ayarlar’dan', done[4] ? true : null],
    ];
    $('#summary').innerHTML = items.map(([ic, label, val, ok]) => `<li class="${ok === true ? 'is-ok' : ok === false ? 'is-fail' : 'is-warn'}">
      <span class="checks__icon">${icon(ok === true ? 'check' : ok === false ? 'x' : 'clock')}</span><span><strong>${label}</strong><small>${val}</small></span></li>`).join('');
    $('#finish').disabled = !done[2] || !done[3];
  }
  $('#finish').addEventListener('click', (e) => withLoading(e.currentTarget, async () => {
    try {
      const r = await post('finish', {});
      toast('Kurulum tamamlandı. Panele yönlendiriliyorsunuz…', { type: 'success' });
      setTimeout(() => { location.href = r.signed_in ? M2URL.panel : M2URL.home; }, 700);
    } catch (err) {
      toast(err.message, { type: 'danger', title: 'Tamamlanamadı' });
      if (err.code === 'install_owner') go(2);
    }
  }));

  /* ------------------------------------------------------------------ resume */
  await checkRequirements();
  detectDb();
  try {
    const s = await get('state');
    if (s.db) { done[2] = true; }
    if (s.admins > 0) { done[3] = true; }
    if (s.server) { done[4] = true; $('#srv-next').disabled = false; }
    if (done[1] && done[2] && done[3]) go(s.server ? 5 : 4);
    else if (done[1] && done[2]) go(3);
    else go(1);
  } catch {
    go(1);
  }
});
