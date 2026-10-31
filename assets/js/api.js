/*!
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
/* API client shared by every page */
'use strict';

class ApiError extends Error {
  constructor(code, message, status = 0, extra = {}) {
    super(message);
    this.code = code;
    this.status = status;
    this.extra = extra || {};
    this.field = this.extra.field || null;
  }
}

const Api = {
  csrf: document.querySelector('meta[name="csrf-token"]')?.content || '',
  base: (M2URL.api ? M2URL.api.replace(/\/?$/, '/') : 'api/') + '?r=',
  onUnauthenticated: null,

  url(route, query) {
    const q = query ? '&' + new URLSearchParams(Object.entries(query).filter(([, v]) => v !== undefined && v !== null)).toString() : '';
    return this.base + encodeURIComponent(route).replace(/%2F/g, '/') + q;
  },

  async request(method, url, data, { passive = false, signal } = {}) {
    const headers = { Accept: 'application/json' };
    const init = { method, headers, credentials: 'same-origin', signal };
    if (passive) headers['X-M2-Passive'] = '1';
    if (method !== 'GET') {
      headers['X-CSRF-Token'] = this.csrf;
      if (data instanceof FormData) {
        init.body = data;
      } else {
        headers['Content-Type'] = 'application/json';
        init.body = JSON.stringify(data || {});
      }
    }
    let res;
    const track = !passive;
    if (track) window.dispatchEvent(new CustomEvent('m2:req', { detail: { d: 1, method } }));
    try {
      res = await fetch(url, init);
    } catch (e) {
      if (track) window.dispatchEvent(new CustomEvent('m2:req', { detail: { d: -1, method } }));
      if (e.name === 'AbortError') throw e;
      throw new ApiError('network', 'Sunucuya ulaşılamadı. Ağ bağlantınızı kontrol edin.');
    }
    try {
      return await this.finish(res);
    } finally {
      if (track) window.dispatchEvent(new CustomEvent('m2:req', { detail: { d: -1, method } }));
    }
  },

  async finish(res) {
    let json = null;
    try { json = await res.json(); } catch { /* not JSON */ }
    if (!json || typeof json !== 'object') {
      throw new ApiError('bad_response', gatewayMessage(res.status), res.status);
    }
    if (!json.ok) {
      const e = json.error || {};
      const err = new ApiError(e.code || 'error', e.message || 'İşlem başarısız.', res.status, e);
      if (err.code === 'unauthenticated' && typeof this.onUnauthenticated === 'function') this.onUnauthenticated(err);
      throw err;
    }
    return json;
  },

  get(route, query, opts) { return this.request('GET', this.url(route, query), null, opts); },
  post(route, data, opts) { return this.request('POST', this.url(route), data, opts); },

  /** Raw endpoint (installer uses kurulum?action=…) */
  call(method, url, data, opts) { return this.request(method, url, data, opts); },

  /** Multipart POST with upload progress (fetch cannot report upload progress). */
  upload(route, formData, onProgress, url) {
    return new Promise((resolve, reject) => {
      const xhr = new XMLHttpRequest();
      xhr.open('POST', url || this.url(route));
      xhr.setRequestHeader('X-CSRF-Token', this.csrf);
      xhr.setRequestHeader('Accept', 'application/json');
      xhr.responseType = 'json';
      if (onProgress) xhr.upload.onprogress = (e) => { if (e.lengthComputable) onProgress(e.loaded, e.total); };
      xhr.onerror = () => reject(new ApiError('network', 'Yükleme sırasında bağlantı koptu.'));
      xhr.onload = () => {
        const json = xhr.response;
        if (!json || typeof json !== 'object') return reject(new ApiError(xhr.status ? 'bad_response' : 'network', xhr.status ? gatewayMessage(xhr.status) : 'Yükleme sırasında bağlantı koptu.', xhr.status));
        if (!json.ok) {
          const e = json.error || {};
          const err = new ApiError(e.code || 'error', e.message || 'Yükleme başarısız.', xhr.status, e);
          if (err.code === 'unauthenticated' && typeof this.onUnauthenticated === 'function') this.onUnauthenticated(err);
          return reject(err);
        }
        resolve(json);
      };
      xhr.send(formData);
    });
  },
};

/** Readable text for proxy / gateway errors (Cloudflare 52x, 502-504) that come back as HTML. */
function gatewayMessage(status) {
  if (status === 524 || status === 504) return `Ağ geçidi zaman aşımı (HTTP ${status}). İşlem sunucuda devam ediyor olabilir; birazdan durumu yenileyin.`;
  if (status >= 520 && status <= 530) return `Cloudflare sunucuya ulaşamadı (HTTP ${status}). İşlem sunucuda devam ediyor olabilir; birazdan tekrar deneyin.`;
  if (status === 502 || status === 503) return `Web sunucusu geçici olarak yanıt vermedi (HTTP ${status}). Tekrar deneyin.`;
  return `Sunucudan beklenmeyen yanıt alındı (HTTP ${status}).`;
}

/* ---------- form helpers ---------- */

/** Shows an ApiError on the matching field (input[name]/#id) or returns false when not field-specific. */
function showFieldError(form, err) {
  if (!err || !err.field) return false;
  const input = form.querySelector(`[name="${CSS.escape(err.field)}"]`) || form.querySelector(`#${CSS.escape(err.field)}`);
  const field = input && input.closest('.field');
  if (!field) return false;
  field.classList.add('has-error');
  const p = field.querySelector('.field__error');
  if (p) { p.innerHTML = icon('alert') + esc(err.message); p.hidden = false; }
  input.focus();
  return true;
}

function clearFieldErrors(form) {
  form.querySelectorAll('.field.has-error').forEach(f => {
    f.classList.remove('has-error');
    const p = f.querySelector('.field__error');
    if (p) p.hidden = true;
  });
}

function bindFieldErrorReset(form) {
  form.addEventListener('input', (e) => {
    const f = e.target.closest('.field.has-error');
    if (f) { f.classList.remove('has-error'); const p = f.querySelector('.field__error'); if (p) p.hidden = true; }
  });
}

/** Runs an async action with a spinner on the button; returns the result or undefined on error. */
async function withLoading(btn, fn) {
  if (btn) { btn.classList.add('is-loading'); btn.disabled = true; }
  try {
    return await fn();
  } finally {
    if (btn) { btn.classList.remove('is-loading'); btn.disabled = false; }
  }
}

/** Password strength 0–4 (length + variety), for the little meter under password fields. */
function passwordScore(pw) {
  if (!pw) return 0;
  let s = 0;
  if (pw.length >= 10) s++;
  if (pw.length >= 14) s++;
  if (/[a-zçğıöşü]/.test(pw) && /[A-ZÇĞİÖŞÜ]/.test(pw)) s++;
  if (/\d/.test(pw) && /[^A-Za-z0-9çğıöşüÇĞİÖŞÜ]/.test(pw)) s++;
  if (pw.length < 10) s = Math.min(s, 1);
  return s;
}

function bindPasswordMeter(input, meter) {
  const update = () => {
    const s = passwordScore(input.value);
    meter.dataset.score = s;
    meter.title = ['', 'Zayıf', 'Orta', 'İyi', 'Güçlü'][s] || '';
  };
  input.addEventListener('input', update);
  update();
}

document.addEventListener('click', (e) => {
  const b = e.target.closest('[data-toggle-pass]');
  if (!b) return;
  const input = document.getElementById(b.dataset.togglePass);
  if (!input) return;
  const show = input.type === 'password';
  input.type = show ? 'text' : 'password';
  b.innerHTML = icon(show ? 'eye-off' : 'eye');
  b.setAttribute('aria-label', show ? 'Şifreyi gizle' : 'Şifreyi göster');
});

function fmtBytes(b) {
  if (b == null) return '—';
  if (b < 1024) return b + ' B';
  const u = ['KB', 'MB', 'GB', 'TB'];
  let i = -1;
  do { b /= 1024; i++; } while (b >= 1024 && i < u.length - 1);
  return b.toFixed(b < 10 ? 1 : 0).replace('.', ',') + ' ' + u[i];
}

function fmtDuration(sec) {
  if (sec == null || isNaN(sec)) return '—';
  sec = Math.max(0, Math.floor(sec));
  const d = Math.floor(sec / 86400), h = Math.floor((sec % 86400) / 3600), m = Math.floor((sec % 3600) / 60), s = Math.floor(sec % 60);
  if (d) return `${d}g ${h}sa ${m}dk`;
  if (h) return `${h}sa ${m}dk ${s}sn`;
  if (m) return `${m}dk ${s}sn`;
  return `${s}sn`;
}

function timeAgo(ts) {
  const s = Date.now() / 1000 - ts;
  if (s < 45) return 'az önce';
  if (s < 3600) return Math.max(1, Math.round(s / 60)) + ' dk önce';
  if (s < 86400) return Math.round(s / 3600) + ' sa önce';
  if (s < 30 * 86400) return Math.round(s / 86400) + ' gün önce';
  return new Date(ts * 1000).toLocaleDateString('tr-TR', { day: '2-digit', month: 'short', year: 'numeric' });
}

function trSyslogDate(str) {
  if (!str || typeof str !== 'string') return str || '—';
  const m = str.match(/^([A-Za-z]{3})\s+(\d+)\s+(\d{2}:\d{2}:\d{2})$/);
  if (!m) return str;
  const months = {
    Jan: 'Ocak', Feb: 'Şubat', Mar: 'Mart', Apr: 'Nisan', May: 'Mayıs', Jun: 'Haziran',
    Jul: 'Temmuz', Aug: 'Ağustos', Sep: 'Eylül', Oct: 'Ekim', Nov: 'Kasım', Dec: 'Aralık'
  };
  const trM = months[m[1]] || m[1];
  return `${m[2]} ${trM} ${m[3]}`;
}

function avatarHTML(user, cls = '') {
  if (!user) return `<span class="avatar ${cls}">?</span>`;
  if (user.avatar_url) return `<span class="avatar avatar--img ${cls}"><img src="${esc(user.avatar_url)}" alt="" loading="lazy"></span>`;
  return `<span class="avatar ${cls}">${esc(user.initials || '?')}</span>`;
}
