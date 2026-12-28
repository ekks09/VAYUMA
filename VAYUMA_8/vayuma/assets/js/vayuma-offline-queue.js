/* VAYUMA — Offline mutation queue for field actions and dashboard widgets
 * (IndexedDB `vayuma_sync_queue`).
 *
 * Account ownership (this file's rule set):
 *  - Every entry records the signed-in account that created it (`account_id`).
 *  - Nothing is enqueued when no account is signed in on the page.
 *  - Replay sends an entry only when BOTH the page's account and the server
 *    session's account (api/session_account.php) equal the entry's account.
 *    Entries for any other account, or with no account, are never sent.
 *  - Entries are never deleted automatically (not on logout, not on account
 *    switch, not on any error). Only the owning account can discard or requeue.
 *
 * Replay outcomes:
 *  - success: JSON {ok:true} removes the entry. Redirects and non-JSON are never success.
 *  - 401/403, a redirect to sign-in, or no CSRF token: the queue pauses, entries stay pending.
 *  - 408/425/429/5xx, network loss, or JSON {retryable:true}: stays pending, queue pauses.
 *  - Any other rejection (400, 404, 409, 410, 422, 423, ...) or an unconfirmed
 *    reply: status `needs_attention`. Kept, never resent automatically. Requeue or discard.
 *
 * The CSRF token is not stored. A fresh one is read from <meta name="vayuma-csrf">
 * at replay time.
 *
 * No dependencies. Exposes window.VayumaQueue. */
(function () {
  'use strict';
  if (window.VayumaQueue) return;

  var DB_NAME = 'vayuma_offline';
  var STORE = 'vayuma_sync_queue';
  var SESSION_URL = 'api/session_account.php';
  // Only these endpoints may be queued or replayed.
  var ALLOWED_URLS = ['api/daily_plan.php', 'api/farm_intelligence.php', 'api/calendar_task.php',
    'api/field_action.php', 'api/ledger/entry.php'];
  // Never persisted. The replay uses the current session's token.
  var NOT_PERSISTED = ['csrf_token', 'fd_csrf'];
  var ATTENTION_FIELDS = ['attention_status', 'attention_reason', 'attention_at'];
  var dbPromise = null;
  var flushing = false;

  function isSw() {
    return (document.documentElement.lang || 'en').toLowerCase().indexOf('sw') === 0;
  }

  function accountId() {
    var meta = document.querySelector('meta[name="vayuma-account-id"]');
    var value = meta ? String(meta.getAttribute ? meta.getAttribute('content') : meta.content || '').trim() : '';
    return /^[1-9][0-9]{0,18}$/.test(value) ? value : '';
  }

  function csrfToken() {
    var meta = document.querySelector('meta[name="vayuma-csrf"]');
    return meta ? String(meta.getAttribute ? meta.getAttribute('content') : meta.content || '') : '';
  }

  function isMine(entry, account) {
    return !!entry && !!account && String(entry.account_id || '') === account;
  }

  function uuid() {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') return window.crypto.randomUUID();
    var buf = new Uint8Array(16);
    if (window.crypto && window.crypto.getRandomValues) window.crypto.getRandomValues(buf);
    else for (var i = 0; i < 16; i++) buf[i] = Math.floor(Math.random() * 256);
    buf[6] = (buf[6] & 0x0f) | 0x40;
    buf[8] = (buf[8] & 0x3f) | 0x80;
    var hex = '';
    for (var j = 0; j < 16; j++) hex += ('0' + buf[j].toString(16)).slice(-2);
    return hex.slice(0, 8) + '-' + hex.slice(8, 12) + '-' + hex.slice(12, 16) + '-' + hex.slice(16, 20) + '-' + hex.slice(20);
  }

  function openDb() {
    if (!('indexedDB' in window)) return Promise.resolve(null);
    if (!dbPromise) {
      dbPromise = new Promise(function (resolve) {
        var req;
        try { req = indexedDB.open(DB_NAME, 1); } catch (e) { resolve(null); return; }
        req.onupgradeneeded = function () {
          var db = req.result;
          if (!db.objectStoreNames.contains(STORE)) db.createObjectStore(STORE, { keyPath: 'idempotency_key' });
        };
        req.onsuccess = function () { resolve(req.result); };
        req.onerror = function () { resolve(null); };
      });
    }
    return dbPromise;
  }

  // Runs `work(store, setResult)` in one transaction. Resolves with the result
  // only after the transaction commits, so read-modify-write is atomic.
  function withStore(mode, work) {
    return openDb().then(function (db) {
      if (!db) return null;
      return new Promise(function (resolve) {
        var tx;
        try { tx = db.transaction(STORE, mode); } catch (e) { resolve(null); return; }
        var result = null;
        tx.oncomplete = function () { resolve(result); };
        tx.onerror = function () { resolve(null); };
        tx.onabort = function () { resolve(null); };
        try { work(tx.objectStore(STORE), function (value) { result = value; }); } catch (e) { try { tx.abort(); } catch (e2) { resolve(null); } }
      });
    });
  }

  function allEntries() {
    return withStore('readonly', function (st, set) {
      var req = st.getAll();
      req.onsuccess = function () { set(Array.isArray(req.result) ? req.result : []); };
    }).then(function (list) { return Array.isArray(list) ? list : []; });
  }

  function updateEntry(key, change) {
    return withStore('readwrite', function (st, set) {
      var get = st.get(key);
      get.onsuccess = function () {
        var entry = get.result;
        if (!entry) { set(false); return; }
        var next = change(entry);
        if (!next) { set(false); return; }
        st.put(next);
        set(true);
      };
    }).then(function (ok) { return ok === true; });
  }

  function removeEntry(key) {
    return withStore('readwrite', function (st, set) {
      st.delete(key);
      set(true);
    });
  }

  function enqueue(url, fields, idempotencyKey) {
    var account = accountId();
    // No signed-in account on this page: refuse. Never store an unowned entry.
    if (!account || ALLOWED_URLS.indexOf(String(url)) < 0) return Promise.resolve(null);
    var persisted = {};
    Object.keys(fields || {}).forEach(function (k) {
      if (NOT_PERSISTED.indexOf(k) < 0 && fields[k] != null) persisted[k] = String(fields[k]);
    });
    var entry = {
      idempotency_key: /^[A-Za-z0-9-]{8,64}$/.test(String(idempotencyKey || '')) ? String(idempotencyKey) : uuid(),
      account_id: account,
      url: String(url),
      fields: persisted,
      status: 'pending',
      queued_at: Date.now()
    };
    return withStore('readwrite', function (st, set) {
      st.put(entry);
      set(entry.idempotency_key);
    }).then(function (key) {
      refreshBadge();
      return key || null;
    });
  }

  function summary(entry) {
    return {
      idempotency_key: entry.idempotency_key,
      endpoint: entry.url,
      queued_at: entry.queued_at,
      attention_status: entry.attention_status || 0,
      attention_reason: entry.attention_reason || ''
    };
  }

  // Counts for the signed-in account. Entries of other accounts and unowned
  // entries are counted separately and are never sent.
  function review() {
    var account = accountId();
    return allEntries().then(function (entries) {
      var out = { account_id: account, pending: 0, attention: [], other_accounts: 0, unowned: 0 };
      entries.forEach(function (entry) {
        if (!entry) return;
        if (!entry.account_id) { out.unowned += 1; return; }
        if (!isMine(entry, account)) { out.other_accounts += 1; return; }
        if (entry.status === 'needs_attention') out.attention.push(summary(entry));
        else out.pending += 1;
      });
      return out;
    });
  }

  function pending() {
    return review().then(function (r) { return r.pending; });
  }

  // Only the owning account may discard. Unowned and other-account entries are
  // left in place.
  function discard(key) {
    var account = accountId();
    return withStore('readwrite', function (st, set) {
      if (!account) { set(false); return; }
      var get = st.get(key);
      get.onsuccess = function () {
        var entry = get.result;
        if (!isMine(entry, account)) { set(false); return; }
        st.delete(key);
        set(true);
      };
    }).then(function (ok) {
      refreshBadge();
      return ok === true;
    });
  }

  // Moves one of the owner's attention items back to pending, then replays it.
  // The server re-validates it; replay does not apply it blindly.
  function requeue(key) {
    var account = accountId();
    if (!account) return Promise.resolve(0);
    return updateEntry(key, function (entry) {
      if (!isMine(entry, account) || entry.status !== 'needs_attention') return null;
      var next = {};
      Object.keys(entry).forEach(function (k) { if (ATTENTION_FIELDS.indexOf(k) < 0) next[k] = entry[k]; });
      next.status = 'pending';
      return next;
    }).then(function (ok) {
      refreshBadge();
      return ok ? flush() : 0;
    });
  }

  function refreshBadge() {
    return review().then(function (r) {
      var n = r.pending;
      var attn = r.attention.length;
      var el = document.getElementById('vaNetStatus');
      if (el) {
        var parts = [];
        if (n > 0) {
          parts.push(!navigator.onLine
            ? (isSw() ? 'Imehifadhiwa kwenye kifaa · Itasawazishwa mtandao ukirudi (' + n + ')' : 'Saved on this device · Will sync when connected (' + n + ')')
            : (isSw() ? 'Inasubiri kusawazishwa (' + n + ')' : 'Waiting to sync (' + n + ')'));
        }
        if (attn > 0) {
          parts.push(isSw() ? 'Zinahitaji umakini wako (' + attn + ')' : 'Needs your attention (' + attn + ')');
        }
        if (parts.length) {
          el.textContent = parts.join(' · ');
          el.classList.add('is-visible');
        } else if (navigator.onLine) {
          el.textContent = '';
          el.classList.remove('is-visible');
        }
      }
      try {
        document.dispatchEvent(new CustomEvent('vayuma:queuechange', { detail: { pending: n, attention: attn } }));
      } catch (e) { /* older browsers */ }
      return n;
    });
  }

  // Server session check. Returns 'match' | 'stop-auth' | 'stop-mismatch' | 'stop-retry'.
  function verifySession(expectedAccount) {
    return fetch(SESSION_URL, {
      method: 'GET', credentials: 'same-origin', cache: 'no-store',
      headers: { 'Accept': 'application/json' }
    }).then(function (r) {
      if (r.redirected || r.type === 'opaqueredirect' || r.status === 401 || r.status === 403 || !r.ok) return 'stop-auth';
      return r.json().then(function (json) {
        var id = json && json.ok === true && json.account_id != null ? String(json.account_id) : '';
        if (!id) return 'stop-auth';
        return id === String(expectedAccount) ? 'match' : 'stop-mismatch';
      }, function () { return 'stop-auth'; });
    }, function () { return 'stop-retry'; });
  }

  function markAttention(key, status, reason) {
    return updateEntry(key, function (entry) {
      var next = {};
      Object.keys(entry).forEach(function (k) { next[k] = entry[k]; });
      next.status = 'needs_attention';
      next.attention_status = status;
      next.attention_reason = reason;
      next.attention_at = Date.now();
      return next;
    }).then(function () { return 'attention'; });
  }

  function dispatch(name, detail) {
    try { document.dispatchEvent(new CustomEvent(name, { detail: detail })); } catch (e) { /* older browsers */ }
  }

  // Sends one owned entry. Returns 'done' | 'attention' | 'stop-auth' | 'stop-mismatch' | 'stop-retry'.
  function sendEntry(entry) {
    return verifySession(entry.account_id).then(function (session) {
      if (session !== 'match') return session;
      var token = csrfToken();
      if (!token) return 'stop-auth';
      var body = new URLSearchParams();
      Object.keys(entry.fields || {}).forEach(function (k) {
        if (NOT_PERSISTED.indexOf(k) < 0) body.append(k, String(entry.fields[k]));
      });
      body.append('csrf_token', token);
      body.append('idempotency_key', entry.idempotency_key);
      return fetch(entry.url, {
        method: 'POST', body: body, credentials: 'same-origin',
        headers: { 'Accept': 'application/json' }
      }).then(function (r) {
        if (r.redirected || r.type === 'opaqueredirect') return 'stop-auth';
        if (r.status === 401 || r.status === 403) return 'stop-auth';
        if (r.status === 408 || r.status === 425 || r.status === 429 || r.status >= 500) return 'stop-retry';
        return r.text().then(function (text) {
          var json = null;
          try { json = JSON.parse(text); } catch (e) { json = null; }
          if (r.ok && json && json.ok === true) {
            return removeEntry(entry.idempotency_key).then(function () {
              dispatch('vayuma:queuesynced', { idempotency_key: entry.idempotency_key, url: entry.url });
              return 'done';
            });
          }
          if (json && json.retryable === true) return 'stop-retry';
          dispatch('vayuma:queuefailed', { idempotency_key: entry.idempotency_key, status: r.status });
          return markAttention(entry.idempotency_key, r.status, json ? 'rejected' : 'unconfirmed');
        });
      }, function () { return 'stop-retry'; }); // connection lost: keep pending
    });
  }

  function announce(stop) {
    var status = document.getElementById('vaNetStatus');
    if (!status) return;
    if (stop === 'stop-auth') {
      status.textContent = isSw()
        ? 'Taarifa zako zimehifadhiwa kwenye kifaa. Ingia tena au onyesha ukurasa upya ili kuzisawazisha.'
        : 'Your changes are saved on this device. Sign in again or refresh the page to sync them.';
      status.classList.add('is-visible');
    } else if (stop === 'stop-mismatch') {
      status.textContent = isSw()
        ? 'Umeingia kwa akaunti tofauti. Mabadiliko yaliyohifadhiwa kwa akaunti nyingine hayakutumwa.'
        : 'You are signed in to a different account. Changes saved for another account were not sent.';
      status.classList.add('is-visible');
    }
  }

  function flush() {
    if (flushing || !navigator.onLine) return Promise.resolve(0);
    var account = accountId();
    if (!account) return Promise.resolve(0);
    flushing = true;
    return allEntries().then(function (entries) {
      var mine = entries.filter(function (entry) {
        return isMine(entry, account) && entry.status !== 'needs_attention' &&
          entry.idempotency_key && ALLOWED_URLS.indexOf(String(entry.url)) >= 0;
      }).sort(function (a, b) { return (a.queued_at || 0) - (b.queued_at || 0); });
      var chain = Promise.resolve({ sent: 0, stop: '' });
      mine.forEach(function (entry) {
        chain = chain.then(function (state) {
          if (state.stop) return state;
          return sendEntry(entry).then(function (outcome) {
            if (outcome === 'done') return { sent: state.sent + 1, stop: '' };
            if (outcome === 'attention') return state;
            return { sent: state.sent, stop: outcome };
          });
        });
      });
      return chain;
    }).then(function (state) {
      flushing = false;
      return refreshBadge().then(function () {
        announce(state.stop);
        return state.sent;
      });
    }, function () {
      flushing = false;
      return 0;
    });
  }

  window.VayumaQueue = {
    uuid: uuid,
    enqueue: enqueue,
    flush: flush,
    pending: pending,
    review: review,
    discard: discard,
    requeue: requeue,
    // Synchronous gate for callers that must decide before showing "saved".
    canQueue: function () { return !!accountId() && ('indexedDB' in window); },
    queuedText: function () {
      return isSw() ? 'Imehifadhiwa — itasawazishwa ukiwa mtandaoni' : 'Saved offline · will sync when you are back online';
    }
  };

  window.addEventListener('online', function () { flush(); });
  window.addEventListener('offline', function () { refreshBadge(); });

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () { refreshBadge(); if (navigator.onLine) flush(); });
  } else {
    refreshBadge();
    if (navigator.onLine) flush();
  }
})();
