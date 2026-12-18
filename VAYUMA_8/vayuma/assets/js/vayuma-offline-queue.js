/* VAYUMA — Offline mutation queue (IndexedDB `vayuma_sync_queue`).
 *
 * Field actions (checklist toggles, Farm To-Dos) enqueue here when the
 * network is down or the request fails, then flush idempotently when
 * connectivity returns. Every entry carries a client-generated UUID
 * `idempotency_key`; the APIs record it (synced_mutations) so a retry can
 * never double-apply. Pending entries are retained until the server confirms
 * them; authentication, validation and transient failures never masquerade as
 * success or silently discard a farmer's saved change.
 * No dependencies. Exposes window.VayumaQueue. */
(function () {
  'use strict';
  if (window.VayumaQueue) return;

  var DB_NAME = 'vayuma_offline';
  var STORE = 'vayuma_sync_queue';
  var dbPromise = null;
  var flushing = false;

  function isSw() {
    return (document.documentElement.lang || 'en').toLowerCase().indexOf('sw') === 0;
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

  function store(mode) {
    return openDb().then(function (db) {
      if (!db) return null;
      return db.transaction(STORE, mode).objectStore(STORE);
    });
  }

  function enqueue(url, fields, idempotencyKey) {
    var entry = {
      idempotency_key: /^[A-Za-z0-9-]{8,64}$/.test(String(idempotencyKey || '')) ? String(idempotencyKey) : uuid(),
      url: url,
      fields: fields || {},
      queued_at: Date.now()
    };
    return store('readwrite').then(function (st) {
      if (!st) return null;
      return new Promise(function (resolve) {
        var req = st.put(entry);
        req.onsuccess = function () { resolve(entry.idempotency_key); };
        req.onerror = function () { resolve(null); };
      });
    }).then(function (key) {
      refreshBadge();
      return key;
    });
  }

  function allEntries() {
    return store('readonly').then(function (st) {
      if (!st) return [];
      return new Promise(function (resolve) {
        var req = st.getAll();
        req.onsuccess = function () { resolve(Array.isArray(req.result) ? req.result : []); };
        req.onerror = function () { resolve([]); };
      });
    });
  }

  function removeEntry(key) {
    return store('readwrite').then(function (st) {
      if (!st) return;
      return new Promise(function (resolve) {
        var req = st.delete(key);
        req.onsuccess = function () { resolve(); };
        req.onerror = function () { resolve(); };
      });
    });
  }

  function pending() {
    return allEntries().then(function (entries) { return entries.length; });
  }

  function refreshBadge() {
    return pending().then(function (n) {
      var el = document.getElementById('vaNetStatus');
      if (el) {
        if (n > 0) {
          el.textContent = !navigator.onLine
            ? (isSw() ? 'Imehifadhiwa kwenye kifaa · Itasawazishwa mtandao ukirudi (' + n + ')' : 'Saved on this device · Will sync when connected (' + n + ')')
            : (isSw() ? 'Inasubiri kusawazishwa (' + n + ')' : 'Waiting to sync (' + n + ')');
          el.classList.add('is-visible');
        } else if (navigator.onLine) {
          el.textContent = '';
          el.classList.remove('is-visible');
        }
      }
      try {
        document.dispatchEvent(new CustomEvent('vayuma:queuechange', { detail: { pending: n } }));
      } catch (e) { /* older browsers */ }
      return n;
    });
  }

  function flush() {
    if (flushing || !navigator.onLine) return Promise.resolve(0);
    flushing = true;
    return allEntries().then(function (entries) {
      var chain = Promise.resolve({ sent: 0, authBlocked: false });
      entries.forEach(function (entry) {
        chain = chain.then(function (state) {
          if (state.authBlocked || !entry || !entry.idempotency_key || !entry.url) return state;
          var body = new URLSearchParams();
          Object.keys(entry.fields || {}).forEach(function (k) {
            if (entry.fields[k] != null) body.append(k, String(entry.fields[k]));
          });
          body.append('idempotency_key', entry.idempotency_key);
          return fetch(entry.url, {
            method: 'POST', body: body, credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
          }).then(function (r) {
            if (r.status === 401 || r.status === 403) return { sent: state.sent, authBlocked: true };
            return r.json().catch(function () { return null; }).then(function (json) {
              if (r.ok && json && json.ok === true) {
                return removeEntry(entry.idempotency_key).then(function () {
                  try { document.dispatchEvent(new CustomEvent('vayuma:queuesynced', { detail: { idempotency_key: entry.idempotency_key, url: entry.url } })); } catch (e) {}
                  return { sent: state.sent + 1, authBlocked: false };
                });
              }
              // Keep all unconfirmed entries, including validation and server
              // failures. The farmer can correct/retry without data loss.
              try { document.dispatchEvent(new CustomEvent('vayuma:queuefailed', { detail: { idempotency_key: entry.idempotency_key, status: r.status } })); } catch (e) {}
              return state;
            });
          }).catch(function () { return state; }); // connection lost: keep queued
        });
      });
      return chain;
    }).then(function (state) {
      flushing = false;
      return refreshBadge().then(function () {
        if (state.authBlocked) {
          var status = document.getElementById('vaNetStatus');
          if (status) status.textContent = isSw()
            ? 'Taarifa zako zimehifadhiwa kwenye kifaa. Ingia tena ili kuzisawazisha.'
            : 'Your changes are saved on this device. Sign in again to sync them.';
        }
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
