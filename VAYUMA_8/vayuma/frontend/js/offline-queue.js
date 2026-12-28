/* VAYUMA — account-isolated offline form queue.
 * Setup saves carry client_request_uuid so server retries are idempotent.
 * Local storage means "saved on this device" until the server confirms sync. */
(function () {
  'use strict';
  var KEY = 'vayuma_offline_queue_v1';
  var replaying = false;

  function load() {
    try {
      var value = JSON.parse(localStorage.getItem(KEY) || '[]');
      return Array.isArray(value) ? value.filter(function (item) { return item && item.action && item.payload; }) : [];
    } catch (e) { return []; }
  }
  function save(items) {
    try { localStorage.setItem(KEY, JSON.stringify(items)); return true; }
    catch (e) { return false; }
  }
  function uuid() {
    if (window.crypto && window.crypto.randomUUID) return window.crypto.randomUUID();
    var bytes = new Uint8Array(16);
    if (window.crypto && window.crypto.getRandomValues) window.crypto.getRandomValues(bytes);
    else for (var i = 0; i < bytes.length; i++) bytes[i] = Math.floor(Math.random() * 256);
    return Array.from(bytes).map(function (n) { return n.toString(16).padStart(2, '0'); }).join('');
  }
  function accountId(form) {
    var field = form && form.getAttribute('data-queue-account');
    var meta = document.querySelector('meta[name="vayuma-account-id"]');
    var value = field || (meta && meta.content) || '';
    return /^\d{1,12}$/.test(String(value)) && Number(value) > 0 ? String(Number(value)) : '';
  }
  function isSwahili() {
    return (document.documentElement.getAttribute('lang') || '').toLowerCase().indexOf('sw') === 0;
  }
  function statusFor(form) {
    var el = form.querySelector('[data-offline-status]');
    if (el && el.isConnected) return el;
    el = document.createElement('p');
    el.setAttribute('data-offline-status', '');
    el.hidden = true;
    el.setAttribute('role', 'status');
    el.style.cssText = 'margin:8px 0 0;font-size:12px;font-weight:600;';
    var btn = form.querySelector('button[type="submit"], input[type="submit"]');
    if (btn && btn.parentNode) btn.parentNode.appendChild(el); else form.appendChild(el);
    return el;
  }
  function say(form, message, tone) {
    var el = statusFor(form);
    el.textContent = message;
    el.hidden = !message;
    el.style.color = tone === 'error' ? '#B42318' : (tone === 'success' ? '#0C5C2C' : '#52655A');
  }
  function values(form, submitter) {
    var fd = new FormData(form), payload = {};
    fd.forEach(function (v, k) { if (typeof v === 'string') payload[k] = v; });
    // FormData(form) omits the clicked button. Setup relies on submitter names
    // for explicit choices such as "Set date later" and location-only saves.
    if (submitter && submitter.name) payload[submitter.name] = String(submitter.value || '');
    return payload;
  }
  function currentAccount() {
    var meta = document.querySelector('meta[name="vayuma-account-id"]');
    return meta && /^\d{1,12}$/.test(meta.content) && Number(meta.content) > 0 ? String(Number(meta.content)) : '';
  }
  /* Display-only labels for the recovery panel. Never carries raw server text. */
  function sanitizeMeta(meta) {
    if (!meta || typeof meta !== 'object') return null;
    var out = {};
    ['crop_name', 'from_label', 'to_label'].forEach(function (k) {
      if (typeof meta[k] === 'string') out[k] = meta[k].slice(0, 80);
    });
    return out;
  }
  /* Why a replay was refused. Only the category is used by the UI, never the text. */
  function classify(item) {
    var status = Number(item && item.attention_status);
    if (status === 409) return 'stale';
    if (status === 423) return 'locked';
    if (status === 422) return 'invalid';
    if (status === 403) return 'auth';
    return 'unconfirmed';
  }
  function failureDetail(response) {
    var type = response.headers.get('content-type') || '';
    if (type.indexOf('application/json') === -1) return Promise.resolve(null);
    return response.clone().json().catch(function () { return null; });
  }
  function queueKey(item) {
    return String(item.account_id || '') + ':' + String(item.client_request_uuid || '') + ':' + String(item.endpoint || '');
  }
  function enqueue(form, payload, meta) {
    var account = accountId(form);
    if (!account) {
      say(form, isSwahili() ? 'Hifadhi imeshindikana. Ingia tena kisha ujaribu.' : 'Could not save this change locally. Sign in and try again.', 'error');
      return false;
    }
    payload = payload || values(form);
    if (!payload.client_request_uuid) payload.client_request_uuid = uuid();
    var items = load();
    var item = {
      action: form.getAttribute('action'),
      endpoint: form.getAttribute('data-offline-queue') || 'form',
      account_id: account,
      client_request_uuid: payload.client_request_uuid,
      payload: payload,
      queued_at: new Date().toISOString()
    };
    if (String(payload.action || '') === 'set_stage') {
      // Several queued taps on one crop collapse into a single pending change.
      // The first tap's expected_stage is the value the server last confirmed.
      var sameCrop = items.findIndex(function (existing) {
        return existing.account_id === item.account_id && existing.endpoint === item.endpoint
          && !existing.needs_attention && existing.payload && existing.payload.action === 'set_stage'
          && String(existing.payload.crop_id) === String(payload.crop_id);
      });
      if (sameCrop >= 0) {
        var previous = items[sameCrop];
        payload.client_request_uuid = previous.client_request_uuid;
        payload.idempotency_key = previous.client_request_uuid;
        if (Object.prototype.hasOwnProperty.call(previous.payload, 'expected_stage')) payload.expected_stage = previous.payload.expected_stage;
        item.payload = payload;
        item.client_request_uuid = previous.client_request_uuid;
        item.meta = sanitizeMeta(meta) || previous.meta || null;
        items[sameCrop] = item;
        if (!save(items)) {
          say(form, isSwahili() ? 'Hifadhi ya kifaa haipatikani. Usifunge ukurasa; jaribu tena ukiwa mtandaoni.' : 'Device storage is unavailable. Keep this page open and retry when connected.', 'error');
          return false;
        }
        say(form, isSwahili() ? 'Imehifadhiwa kwenye kifaa hiki — itasawazishwa mtandao ukirudi.' : 'Saved on this device, not yet on the server. It will sync when you reconnect.', 'pending');
        return true;
      }
    }
    item.meta = sanitizeMeta(meta);
    if (!items.some(function (existing) { return queueKey(existing) === queueKey(item); })) {
      if (items.length >= 100) {
        say(form, isSwahili() ? 'Foleni imejaa; unganisha mtandao na usawazishe kwanza.' : 'The offline queue is full. Reconnect and sync before adding another save.', 'error');
        return false;
      }
      items.push(item);
      if (!save(items)) {
        say(form, isSwahili() ? 'Hifadhi ya kifaa haipatikani. Usifunge ukurasa; jaribu tena ukiwa mtandaoni.' : 'Device storage is unavailable. Keep this page open and retry when connected.', 'error');
        return false;
      }
    }
    say(form, isSwahili() ? 'Imehifadhiwa kwenye kifaa hiki — itasawazishwa mtandao ukirudi.' : 'Saved on this device — not yet on the server. It will sync when you reconnect.', 'pending');
    return true;
  }
  function unlock(form) {
    form.dispatchEvent(new CustomEvent('vayuma:save-unlocked', { bubbles: true }));
  }
  function requestBody(payload) {
    var body = new URLSearchParams();
    Object.keys(payload || {}).forEach(function (k) { body.append(k, payload[k]); });
    return body;
  }
  function setupRedirectIsSuccess(item, response) {
    var endpoint = String(item.endpoint || ''), payload = item.payload || {};
    if (!/^setup_wizard_step_[123]$/.test(endpoint) && endpoint !== 'save_farm_step') return response.ok;
    var u;
    try { u = new URL(response.url, location.href); } catch (e) { return false; }
    if (/login\.php$/i.test(u.pathname)) return false;
    if (endpoint.indexOf('setup_wizard_step_') === 0) {
      var step = Number(endpoint.slice(-1));
      if (step < 3) return /setup_wizard\.php$/i.test(u.pathname) && u.searchParams.get('step') === String(step + 1);
      return /farmer_dashboard\.php$/i.test(u.pathname) && ['complete', 'done'].includes(u.searchParams.get('setup'));
    }
    var stepName = String(payload.step || '');
    var filename = u.pathname.split('/').pop();
    if (stepName === 'identity') return filename === 'farm_setup.php' && u.searchParams.get('step') === 'location';
    if (stepName === 'location') return (filename === 'farm_setup.php' && u.searchParams.get('step') === 'baseline')
      || (filename === 'farmer_dashboard.php' && u.searchParams.get('location_saved') === '1');
    if (stepName === 'baseline') return filename === 'farm_setup.php' && u.searchParams.get('step') === 'review';
    if (stepName === 'review') return filename === 'farmer_dashboard.php' && ['done', 'complete'].includes(u.searchParams.get('setup'));
    return response.ok;
  }
  function expectedSuccess(item, response) {
    if (!response.ok) return false;
    var type = response.headers.get('content-type') || '';
    if (type.indexOf('application/json') !== -1) {
      return response.clone().json().then(function (data) { return !!(data && data.ok === true); }).catch(function () { return false; });
    }
    if (/^setup_wizard_step_[123]$/.test(String(item.endpoint || '')) || item.endpoint === 'save_farm_step') {
      return setupRedirectIsSuccess(item, response);
    }
    // Non-setup endpoints must answer with explicit JSON. A redirect (even to
    // the same page) or HTML is not proof that the change was saved.
    return false;
  }
  function submitSetupOnline(form, payload) {
    var account = accountId(form);
    if (!account) { say(form, 'Sign in again before saving.', 'error'); unlock(form); return; }
    say(form, isSwahili() ? 'Inahifadhi…' : 'Saving to the server…', 'pending');
    fetch(form.getAttribute('action'), {
      method: 'POST', credentials: 'same-origin', redirect: 'follow',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8', 'Accept': 'text/html, application/json' },
      body: requestBody(payload).toString()
    }).then(function (response) {
      if (response.redirected && response.ok) {
        // The server's redirect occurs only after its transaction commits; a
        // validation redirect returns to the same step and renders field errors.
        window.location.assign(response.url);
        return;
      }
      return expectedSuccess({ endpoint: form.getAttribute('data-offline-queue'), payload: payload }, response).then(function (applied) {
        if (applied) window.location.assign(response.url || location.href);
        else {
          say(form, isSwahili() ? 'Haijahifadhiwa. Kagua ujumbe kisha ujaribu tena.' : 'The server did not confirm this save. Review the message and retry.', 'error');
          unlock(form);
        }
      });
    }).catch(function () {
      if (!enqueue(form, payload)) { unlock(form); return; }
      unlock(form);
    });
  }
  function replay() {
    if (replaying) return Promise.resolve();
    var meta = document.querySelector('meta[name="vayuma-account-id"]');
    var account = meta && /^\d{1,12}$/.test(meta.content) && Number(meta.content) > 0 ? String(Number(meta.content)) : '';
    if (!account) return Promise.resolve(); // logged out: retain every account's data untouched
    var initial = load();
    var eligible = initial.filter(function (item) { return String(item.account_id || '') === account && !item.needs_attention; });
    if (!eligible.length) return Promise.resolve();
    replaying = true;
    var completed = new Set();
    var attention = new Map();
    var retry = new Set();
    return (async function () {
      try {
        for (var i = 0; i < eligible.length; i++) {
          var item = eligible[i];
          try {
            var response = await fetch(item.action, {
              method: 'POST', credentials: 'same-origin', redirect: 'follow',
              headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8', 'Accept': 'text/html, application/json', 'X-Vayuma-Offline-Replay': '1' },
              body: requestBody(item.payload).toString()
            });
            var applied = await expectedSuccess(item, response);
            if (applied) completed.add(queueKey(item));
            else {
              var detail = await failureDetail(response);
              if (response.status === 401 || response.status >= 500 || (detail && detail.retryable === true)) {
                // Signed out, server down, or a transient transaction conflict:
                // nothing was applied. Keep the item untouched, stop, and retry later.
                retry.add(queueKey(item));
                break;
              }
              // 403 (session/CSRF), 409 (stale stage), 423 (locked), 422 (invalid), or an
              // unconfirmed reply: keep the item for the farmer to resolve. Never drop it.
              attention.set(queueKey(item), Object.assign({}, item, {
                needs_attention: true,
                attention_status: response.status,
                attention_stage: detail && typeof detail.stage === 'string' ? detail.stage : null,
                attention_at: new Date().toISOString()
              }));
            }
          } catch (e) {
            retry.add(queueKey(item));
            break; // Preserve this and all later saves if the connection drops.
          }
        }
        // Re-read to retain writes queued concurrently by another tab.
        var latest = load();
        var eligibleKeys = new Set(eligible.map(queueKey));
        var result = latest.filter(function (item) {
          var key = queueKey(item);
          if (!eligibleKeys.has(key)) return true;
          if (completed.has(key)) return false;
          return true;
        });
        eligible.forEach(function (item) {
          var key = queueKey(item);
          if (completed.has(key)) return;
          if (attention.has(key)) {
            var index = result.findIndex(function (x) { return queueKey(x) === key; });
            if (index >= 0) result[index] = attention.get(key);
            else result.push(attention.get(key));
          }
        });
        save(result);
        var accountItems = result.filter(function (item) { return String(item.account_id || '') === account; });
        document.dispatchEvent(new CustomEvent('vayuma:offline-queue-replayed', { detail: {
          account_id: account,
          synced: completed.size,
          needs_attention: accountItems.filter(function (item) { return item.needs_attention; }).length,
          pending: accountItems.filter(function (item) { return !item.needs_attention; }).length
        } }));
      } finally { replaying = false; }
    })();
  }

  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!form || form.tagName !== 'FORM' || !form.hasAttribute('data-offline-queue')) return;
    if (e.defaultPrevented && !(/^setup_wizard_step_[123]$/.test(form.getAttribute('data-offline-queue') || '') || form.getAttribute('data-offline-queue') === 'save_farm_step')) return;
    var account = accountId(form);
    if (!account) { e.preventDefault(); say(form, 'Sign in again before saving this change.', 'error'); unlock(form); return; }
    // Setup forms use fetch so a connection loss during an online POST is also
    // recoverable. Their submission UUID makes the retry safe after a timeout.
    var endpoint = form.getAttribute('data-offline-queue') || '';
    if (/^setup_wizard_step_[123]$/.test(endpoint) || endpoint === 'save_farm_step') {
      e.preventDefault();
      var payload = values(form, e.submitter);
      if (!payload.client_request_uuid) {
        payload.client_request_uuid = uuid();
        var input = document.createElement('input'); input.type = 'hidden'; input.name = 'client_request_uuid'; input.value = payload.client_request_uuid; form.appendChild(input);
      }
      if (navigator.onLine === false) { enqueue(form, payload); unlock(form); return; }
      submitSetupOnline(form, payload);
      return;
    }
    if (navigator.onLine === false) {
      e.preventDefault();
      var offlinePayload = values(form, e.submitter);
      if (!offlinePayload.client_request_uuid) offlinePayload.client_request_uuid = uuid();
      enqueue(form, offlinePayload);
    }
  });
  document.addEventListener('vayuma:save-unlocked', function (e) {
    var form = e.target;
    if (form && form.tagName === 'FORM') {
      form.removeAttribute('aria-busy');
      form.querySelectorAll('input[data-submitter-proxy="1"]').forEach(function (proxy) { proxy.remove(); });
      form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach(function (button) { button.disabled = false; });
    }
  });
  window.addEventListener('online', replay);
  window.addEventListener('pageshow', function () { if (navigator.onLine !== false) replay(); });
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { if (navigator.onLine !== false) replay(); });
  else if (navigator.onLine !== false) replay();
  window.vayumaOfflineQueue = {
    load: load,
    replay: replay,
    classify: classify,
    keyOf: queueKey,
    accountId: currentAccount,
    /* Queue a save from a page script that already prevented its own submit. */
    enqueueForm: function (form, payload, meta) { return enqueue(form, payload, meta); },
    /* Items the farmer must resolve, for this signed-in account only. */
    attention: function () {
      var account = currentAccount();
      return load().filter(function (item) { return item.needs_attention && String(item.account_id || '') === account; });
    },
    /* Explicit discard. The change is removed; nothing is sent. */
    discard: function (key) {
      var items = load();
      var next = items.filter(function (item) { return queueKey(item) !== key; });
      return next.length !== items.length && save(next);
    },
    /* Record a fresh server answer on a rejected item (e.g. the crop is now locked). */
    update: function (key, fields) {
      var items = load();
      var index = items.findIndex(function (item) { return queueKey(item) === key; });
      if (index < 0) return false;
      items[index] = Object.assign({}, items[index], fields);
      return save(items);
    },
    /* Replace a rejected item with a freshly checked one (new idempotency key). */
    requeue: function (key, payload, meta) {
      var items = load();
      var index = items.findIndex(function (item) { return queueKey(item) === key; });
      if (index < 0) return false;
      var old = items[index];
      payload.client_request_uuid = uuid();
      payload.idempotency_key = payload.client_request_uuid;
      items[index] = {
        action: old.action, endpoint: old.endpoint, account_id: old.account_id,
        client_request_uuid: payload.client_request_uuid, payload: payload,
        meta: sanitizeMeta(meta) || old.meta || null, queued_at: new Date().toISOString()
      };
      return save(items);
    }
  };
})();
