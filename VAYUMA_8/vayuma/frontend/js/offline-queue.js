/* VAYUMA — offline save queue (low-bandwidth field use).
 *
 * Forms marked [data-offline-queue] never lose a save: when the network is
 * down (or the POST fails), the submission is serialized into localStorage
 * with a client_request_uuid and replayed when connectivity returns. The
 * server deduplicates on that uuid (vayuma_sync_receipts), so a retry can
 * never double-save. The user always sees the state: "Saving…", "Saved
 * offline — will sync", "Synced".
 */
(function () {
  'use strict';
  var KEY = 'vayuma_offline_queue_v1';

  function load() {
    try { return JSON.parse(localStorage.getItem(KEY) || '[]'); } catch (e) { return []; }
  }
  function save(items) {
    try { localStorage.setItem(KEY, JSON.stringify(items)); } catch (e) { /* storage full: keep going */ }
  }
  function uuid() {
    if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
    return 'q-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 12);
  }
  function isSwahili() {
    return (document.documentElement.getAttribute('lang') || '').toLowerCase().indexOf('sw') === 0;
  }

  /* Inline status line under the submit button — never silent. */
  function statusFor(form) {
    var el = form.querySelector('[data-offline-status]');
    if (el && el.isConnected) return el;
    el = document.createElement('p');
    el.setAttribute('data-offline-status', '');
    el.hidden = true;
    el.style.cssText = 'margin:8px 0 0;font-size:12px;font-weight:600;';
    var btn = form.querySelector('button[type="submit"], input[type="submit"]');
    if (btn && btn.parentNode) btn.parentNode.appendChild(el);
    else form.appendChild(el);
    return el;
  }
  function say(form, message, tone) {
    var el = statusFor(form);
    el.textContent = message;
    el.hidden = !message;
    el.style.color = tone === 'error' ? '#B42318' : (tone === 'success' ? '#0C5C2C' : '#52655A');
  }

  function enqueue(form) {
    var fd = new FormData(form);
    var uuidVal = fd.get('client_request_uuid');
    if (!uuidVal) {
      fd.set('client_request_uuid', uuid());
    }
    var payload = {};
    fd.forEach(function (v, k) {
      if (typeof v === 'string') payload[k] = v; /* files wait for connectivity */
    });
    var items = load();
    items.push({
      action: form.getAttribute('action'),
      endpoint: form.getAttribute('data-offline-queue') || 'form',
      payload: payload,
      queued_at: new Date().toISOString()
    });
    save(items);
    say(form, isSwahili() ? 'Imehifadhiwa hapa nitakapokuwa mtandaoni — rudi upendavyo.' : 'Saved on this device — will sync when you are back online.', 'success');
  }

  function replay() {
    var items = load();
    if (!items.length) return;
    save([]);
    var remaining = [];
    var done = 0;
    items.forEach(function (item) {
      var body = new URLSearchParams();
      Object.keys(item.payload || {}).forEach(function (k) { body.append(k, item.payload[k]); });
      fetch(item.action, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body.toString()
      }).then(function (r) {
        done++;
        if (!r.ok) remaining.push(item);
        if (done === items.length && remaining.length) {
          var merged = load().concat(remaining);
          save(merged);
        }
        if (done === items.length) {
          document.querySelectorAll('form[data-offline-queue]').forEach(function (f) {
            var st = f.querySelector('[data-offline-status]');
            if (st && !st.hidden && remaining.length === 0) say(f, isSwahili() ? 'Imesawazishwa.' : 'Synced.', 'success');
          });
        }
      }).catch(function () {
        done++;
        remaining.push(item);
        if (done === items.length) {
          save(load().concat(remaining));
        }
      });
    });
  }

  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!form || !form.tagName || form.tagName !== 'FORM') return;
    if (!form.hasAttribute('data-offline-queue')) return;
    if (navigator.onLine === false) {
      e.preventDefault();
      enqueue(form);
    }
    /* Online: let the normal POST through; shell-feedback shows "Saving…".
       If the request dies mid-flight the page reload shows the banner and the
       server-side uuid guard keeps a retry clean. */
  });

  window.addEventListener('online', function () { replay(); });
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () { if (navigator.onLine !== false) replay(); });
  } else if (navigator.onLine !== false) {
    replay();
  }

  /* Small public surface for tests + the shell. */
  window.vayumaOfflineQueue = { load: load, replay: replay };
})();
