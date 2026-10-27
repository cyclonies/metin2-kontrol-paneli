/*!
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
/* sign-in page */
'use strict';

document.addEventListener('DOMContentLoaded', () => {
  const card = $('#auth-card');
  const form = $('#login-form');
  const otpForm = $('#otp-form');
  const login = $('#login');
  const pass = $('#password');
  const cells = $$('#otp-cells input');
  let useRecovery = false;
  let busy = false;

  /* ---------- decorative terminal on the brand side ---------- */
  const mini = $('#mini-term');
  if (mini && getComputedStyle(mini.closest('.auth__brand')).display !== 'none') {
    const SCRIPT = [
      ['<span class="t-user">%</span> ssh metin2@sunucu', 600],
      ['<span class="t-muted">Authenticated using "publickey".</span>', 350],
      ['<span class="t-muted">FreeBSD 14.1-RELEASE (GENERIC) amd64</span>', 500],
      ['<span class="t-user">metin2@m2srv</span>:<span class="t-path">/usr/game</span> % sh start.sh', 700],
      ['<span class="t-ok">  ✓</span> db          <span class="t-muted">:15000</span>', 260],
      ['<span class="t-ok">  ✓</span> auth        <span class="t-muted">:11002</span>', 260],
      ['<span class="t-ok">  ✓</span> ch1_core1   <span class="t-muted">:13010</span>', 260],
      ['<span class="t-ok">  ✓</span> ch2_core1   <span class="t-muted">:13020</span>', 260],
      ['<span class="t-bold">Sunucu hazır · tüm servisler çalışıyor</span>', 2600],
    ];
    let i = 0;
    const step = () => {
      if (i === 0) mini.innerHTML = '';
      $('.mini-term__cursor', mini)?.remove();
      const [html, delay] = SCRIPT[i];
      mini.insertAdjacentHTML('beforeend', `<div class="t-line">${html} <span class="mini-term__cursor"></span></div>`);
      i = (i + 1) % SCRIPT.length;
      setTimeout(step, delay);
    };
    setTimeout(step, 400);
  }

  const shake = () => { card.classList.remove('shake'); void card.offsetWidth; card.classList.add('shake'); };
  const formError = (msg) => {
    const el = $('#login-error');
    el.innerHTML = msg ? icon('alert') + esc(msg) : '';
    el.hidden = !msg;
  };
  const goHome = () => { location.href = M2URL.panel; };

  /* ---------- step 1 ---------- */
  const capsCheck = (e) => { if (e.getModifierState) $('#caps').hidden = !e.getModifierState('CapsLock'); };
  pass.addEventListener('keyup', capsCheck);
  pass.addEventListener('keydown', capsCheck);
  pass.addEventListener('blur', () => { $('#caps').hidden = true; });
  bindFieldErrorReset(form);
  form.addEventListener('input', () => formError(''));

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    if (busy) return;
    clearFieldErrors(form);
    formError('');
    if (!login.value.trim()) { showFieldError(form, { field: 'login', message: 'Kullanıcı adı veya e-posta gerekli.' }); shake(); return; }
    if (!pass.value) { showFieldError(form, { field: 'password', message: 'Şifre gerekli.' }); shake(); return; }
    busy = true;
    const btn = $('[type=submit]', form);
    try {
      const r = await withLoading(btn, () => Api.post('auth/login', { login: login.value.trim(), password: pass.value }));
      if (r.next === 'totp') { goStep(2); } else { goHome(); }
    } catch (err) {
      formError(err.message);
      shake();
      if (err.code === 'invalid_credentials') { pass.select(); pass.focus(); }
    } finally {
      busy = false;
    }
  });

  /* ---------- step 2: TOTP / recovery code ---------- */
  const otpValue = () => cells.map(c => c.value).join('');
  const otpError = (msg) => {
    const p = $('#otp-err');
    $('#otp-cells').classList.toggle('has-error', !!msg);
    p.innerHTML = msg ? icon('alert') + esc(msg) : '';
    p.hidden = !msg;
  };

  cells.forEach((c, i) => {
    c.addEventListener('input', () => {
      c.value = c.value.replace(/\D/g, '').slice(-1);
      otpError('');
      if (c.value && i < cells.length - 1) cells[i + 1].focus();
      if (otpValue().length === 6) otpForm.requestSubmit();
    });
    c.addEventListener('keydown', (e) => {
      if (e.key === 'Backspace' && !c.value && i > 0) { cells[i - 1].value = ''; cells[i - 1].focus(); e.preventDefault(); }
      else if (e.key === 'ArrowLeft' && i > 0) { cells[i - 1].focus(); e.preventDefault(); }
      else if (e.key === 'ArrowRight' && i < cells.length - 1) { cells[i + 1].focus(); e.preventDefault(); }
    });
    c.addEventListener('focus', () => c.select());
    c.addEventListener('paste', (e) => {
      const digits = (e.clipboardData.getData('text') || '').replace(/\D/g, '').slice(0, 6);
      if (!digits) return;
      e.preventDefault();
      digits.split('').forEach((d, j) => { if (cells[j]) cells[j].value = d; });
      cells[Math.min(digits.length, 5)].focus();
      if (digits.length === 6) otpForm.requestSubmit();
    });
  });

  $('#use-recovery').addEventListener('click', () => {
    useRecovery = !useRecovery;
    $('#otp-cells').hidden = useRecovery;
    $('#recovery-field').hidden = !useRecovery;
    $('#use-recovery').textContent = useRecovery ? 'Uygulamadaki 6 haneli kodu kullan' : 'Telefonuma erişemiyorum, yedek kod kullan';
    $('#otp-hint').textContent = useRecovery
      ? 'İki adımlı doğrulamayı açarken kaydettiğiniz yedek kodlardan birini girin. Her kod bir kez kullanılabilir.'
      : 'Google Authenticator (veya benzeri) uygulamanızdaki 6 haneli kodu girin.';
    otpError('');
    (useRecovery ? $('#recovery') : cells[0]).focus();
  });

  otpForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    if (busy) return;
    const code = useRecovery ? $('#recovery').value.trim() : otpValue();
    if (!useRecovery && code.length < 6) { otpError('Lütfen 6 haneli kodu eksiksiz girin.'); shake(); cells.find(c => !c.value)?.focus(); return; }
    if (useRecovery && code.length < 10) { otpError('Yedek kodu eksiksiz girin (ör. abcde-fghjk).'); shake(); return; }
    busy = true;
    const btn = $('[type=submit]', otpForm);
    try {
      const r = await withLoading(btn, () => Api.post('auth/totp', { code }));
      if (r.recovery_codes_left !== null && r.recovery_codes_left !== undefined) {
        sessionStorage.setItem('m2-recovery-left', String(r.recovery_codes_left));
      }
      goHome();
    } catch (err) {
      otpError(err.message);
      shake();
      if (err.code === 'two_factor_expired' || err.code === 'too_many_attempts') {
        setTimeout(() => goStep(1), 1600);
      } else if (!useRecovery) {
        cells.forEach(c => { c.value = ''; });
        cells[0].focus();
      }
    } finally {
      busy = false;
    }
  });

  $('#back-btn').addEventListener('click', () => goStep(1));

  function goStep(n) {
    $$('.auth-step').forEach(s => { s.hidden = s.dataset.step !== String(n); });
    $$('.auth__flash').forEach(f => f.remove());
    if (n === 2) {
      cells.forEach(c => { c.value = ''; });
      otpError('');
      setTimeout(() => (useRecovery ? $('#recovery') : cells[0]).focus(), 30);
    } else {
      pass.value = '';
      setTimeout(() => (login.value ? pass : login).focus(), 30);
    }
  }

  if (!$('.auth-step[data-step="2"]').hidden) goStep(2);
  else login.focus();
});
