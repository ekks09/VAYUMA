'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

function makeHarness() {
  const records = new Map();
  const listeners = {};
  const store = {
    put(value) { const req = {}; setTimeout(() => { records.set(value.idempotency_key, value); req.onsuccess && req.onsuccess(); }, 0); return req; },
    getAll() { const req = {}; setTimeout(() => { req.result = [...records.values()]; req.onsuccess && req.onsuccess(); }, 0); return req; },
    delete(key) { const req = {}; setTimeout(() => { records.delete(key); req.onsuccess && req.onsuccess(); }, 0); return req; }
  };
  const db = {
    objectStoreNames: { contains: () => true },
    createObjectStore() {},
    transaction() {
      // Commit after the queued requests, as IndexedDB does; the queue resolves on commit.
      const tx = { objectStore: () => store, oncomplete: null, onerror: null, onabort: null };
      setTimeout(() => { if (tx.oncomplete) tx.oncomplete(); }, 5);
      return tx;
    }
  };
  const indexedDB = { open() {
    const req = {};
    setTimeout(() => { req.result = db; req.onupgradeneeded && req.onupgradeneeded(); req.onsuccess && req.onsuccess(); }, 0);
    return req;
  }};
  // Account scoping: the page is signed in as account 7 with a CSRF token.
  const meta = { 'vayuma-account-id': '7', 'vayuma-csrf': 'csrf-test' };
  const document = {
    readyState: 'loading', documentElement: { lang: 'en' },
    querySelector(sel) {
      const m = /meta\[name="([^"]+)"\]/.exec(sel);
      const v = m ? meta[m[1]] : undefined;
      return v === undefined ? null : { getAttribute: () => v, content: v };
    },
    addEventListener(name, cb) { listeners[name] = cb; },
    getElementById() { return null; },
    dispatchEvent() {}
  };
  const window = { indexedDB, addEventListener() {} };
  let fetchBehavior = () => Promise.reject(new Error('network offline'));
  const context = {
    window, document, indexedDB, navigator: { onLine: false },
    URLSearchParams, Uint8Array, Promise, Map, Date, Math, setTimeout, clearTimeout,
    CustomEvent: function CustomEvent(name, init) { this.type = name; this.detail = init && init.detail; },
    // The server session check always confirms account 7 here; replay behaviour is driven by fetchBehavior.
    fetch: (url, opts) => (url === 'api/session_account.php'
      ? Promise.resolve({ status: 200, ok: true, redirected: false, type: 'basic', json: () => Promise.resolve({ ok: true, account_id: 7 }) })
      : fetchBehavior(url, opts))
  };
  vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../vayuma/assets/js/vayuma-offline-queue.js'), 'utf8'), context);
  return {
    queue: window.VayumaQueue, records,
    setOnline(value) { context.navigator.onLine = value; },
    setFetch(fn) { fetchBehavior = fn; }
  };
}

test('offline changes survive reconnect, failed/auth responses and clear only after confirmed success', async () => {
  const h = makeHarness();
  const key = await h.queue.enqueue('api/calendar_task.php', { activity_id: '17', action: 'complete' });
  assert.ok(key);
  assert.equal(await h.queue.pending(), 1);
  h.setOnline(true);

  assert.equal(await h.queue.flush(), 0, 'network failure is not treated as sent');
  assert.equal(await h.queue.pending(), 1, 'network failure retains the farmer action');

  h.setFetch(() => Promise.resolve({ status: 403, ok: false, json: () => Promise.resolve({ ok: false }) }));
  assert.equal(await h.queue.flush(), 0, 'authentication failure is not treated as sent');
  assert.equal(await h.queue.pending(), 1, 'private action remains queued through session expiry');

  h.setFetch(() => Promise.resolve({ status: 200, ok: true, redirected: false, type: 'basic', text: () => Promise.resolve('{"ok":true}'), json: () => Promise.resolve({ ok: true }) }));
  assert.equal(await h.queue.flush(), 1, 'server confirmation completes the queued action');
  assert.equal(await h.queue.pending(), 0);
});
