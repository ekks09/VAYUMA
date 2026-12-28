/* Behavioural tests for vayuma/assets/js/vayuma-offline-queue.js (the shared
 * dashboard/field-action queue). The real file runs in a VM with:
 *  - an in-memory IndexedDB (atomic transactions; empty transactions complete),
 *  - a scripted fetch (server replies are the test's inputs),
 *  - a mutable page <meta> so account switches can be simulated.
 * No browser, no database. Server-side behaviour is covered separately by
 * vayuma/tests/session_account_tests.php (real PHP). */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const SRC = fs.readFileSync(path.join(__dirname, '..', 'vayuma', 'assets', 'js', 'vayuma-offline-queue.js'), 'utf8');

function fakeIndexedDb() {
  const stores = {};
  const db = {
    objectStoreNames: { contains: (n) => Object.prototype.hasOwnProperty.call(stores, n) },
    createObjectStore(name) { stores[name] = new Map(); return {}; },
    transaction(name) {
      const map = stores[name];
      const tx = { oncomplete: null, onerror: null, onabort: null };
      let pending = 0;
      let done = false;
      const finish = () => { if (!done && pending === 0) { done = true; if (tx.oncomplete) tx.oncomplete(); } };
      const req = (fn) => {
        const r = { onsuccess: null, onerror: null };
        pending += 1;
        setTimeout(() => {
          try { r.result = fn(); if (r.onsuccess) r.onsuccess({ target: r }); }
          catch (e) { if (r.onerror) r.onerror(e); }
          finally { pending -= 1; finish(); }
        }, 0);
        return r;
      };
      const clone = (v) => (v === undefined ? undefined : JSON.parse(JSON.stringify(v)));
      tx.objectStore = () => ({
        put: (v) => req(() => { map.set(v.idempotency_key, clone(v)); return v.idempotency_key; }),
        get: (k) => req(() => clone(map.get(k))),
        getAll: () => req(() => [...map.values()].map(clone)),
        delete: (k) => req(() => { map.delete(k); }),
      });
      setTimeout(finish, 0); // an empty transaction still completes, as in real IndexedDB
      return tx;
    },
  };
  return { db, stores };
}

function response({ status = 200, body = '', redirected = false, type = 'basic' } = {}) {
  const text = typeof body === 'string' ? body : JSON.stringify(body);
  return {
    ok: status >= 200 && status < 300, status, redirected, type,
    text: async () => text,
    json: async () => JSON.parse(text),
  };
}

function makeEnv({ account = '7', csrf = 'csrf-A', onLine = true, route } = {}) {
  const idb = fakeIndexedDb();
  const meta = { 'vayuma-account-id': account, 'vayuma-csrf': csrf };
  const statusEl = { textContent: '', classList: { add() {}, remove() {} } };
  const doc = {
    documentElement: { lang: 'en', getAttribute: () => 'en' },
    readyState: 'complete',
    querySelector(sel) {
      const m = /meta\[name="([^"]+)"\]/.exec(sel);
      if (!m) return null;
      const v = meta[m[1]];
      if (v === undefined || v === null) return null;
      return { getAttribute: (n) => (n === 'content' ? v : null), content: v };
    },
    getElementById: (id) => (id === 'vaNetStatus' ? statusEl : null),
    addEventListener() {},
    dispatchEvent() { return true; },
  };
  const calls = [];
  const fetchImpl = async (url, opts = {}) => {
    const call = { url, method: opts.method || 'GET', params: null, cache: opts.cache };
    if (opts.body) call.params = new URLSearchParams(String(opts.body));
    calls.push(call);
    return route ? route(call) : response({ status: 500, body: { ok: false } });
  };
  const win = {
    crypto: { randomUUID: (() => { let n = 0; return () => 'uuid-' + String(++n).padStart(8, '0'); })() },
    addEventListener() {},
  };
  const ctx = {
    window: win, document: doc, navigator: { onLine },
    indexedDB: { open(name, version) {
      const req = { result: null, onupgradeneeded: null, onsuccess: null, onerror: null };
      setTimeout(() => {
        req.result = idb.db;
        if (req.onupgradeneeded) req.onupgradeneeded();
        if (req.onsuccess) req.onsuccess();
      }, 0);
      return req;
    } },
    fetch: fetchImpl,
    CustomEvent: function (type, init) { this.type = type; this.detail = init && init.detail; },
    URL, URLSearchParams, Uint8Array, Math, JSON, Promise, Set, Map, Object, Array, Date, Number, String, RegExp, Error, console,
    setTimeout, clearTimeout,
  };
  ctx.self = win; ctx.globalThis = ctx;
  win.indexedDB = ctx.indexedDB;
  vm.createContext(ctx);
  vm.runInContext(SRC, ctx);
  const sleep = () => new Promise((r) => setTimeout(r, 5));
  return {
    api: win.VayumaQueue, calls, statusEl, meta, idb, sleep,
    seed: (entry) => idb.stores.vayuma_sync_queue.set(entry.idempotency_key, entry),
    store: () => idb.stores.vayuma_sync_queue,
    entries: () => [...idb.stores.vayuma_sync_queue.values()],
  };
}

const SESSION_OK = (id) => (call) => (call.url === 'api/session_account.php'
  ? response({ status: 200, body: { ok: true, account_id: id } }) : null);

function routeFor(...handlers) {
  return (call) => {
    for (const h of handlers) { const r = h(call); if (r) return r; }
    return response({ status: 500, body: { ok: false } });
  };
}

const posts = (env) => env.calls.filter((c) => c.method === 'POST');

const DAILY = 'api/daily_plan.php';
const KEY1 = 'key-0000000001';
const KEY2 = 'key-0000000002';
const KEY3 = 'key-0000000003';

test('enqueue stamps the signed-in account and never persists the CSRF token', async () => {
  const env = makeEnv({ account: '7' });
  await env.sleep();
  const key = await env.api.enqueue(DAILY, { csrf_token: 'secret-token', action: 'toggle', item_id: '3', done: '1' }, KEY1);
  assert.equal(key, KEY1);
  const [entry] = env.entries();
  assert.equal(entry.account_id, '7');
  assert.equal(entry.status, 'pending');
  assert.equal(entry.fields.csrf_token, undefined, 'CSRF token not stored');
  assert.equal(JSON.stringify(entry).includes('secret-token'), false, 'token absent from the stored record');
  assert.equal(env.api.canQueue(), true);
});

test('enqueue refuses when no account is signed in: nothing is stored', async () => {
  const env = makeEnv({ account: '' });
  await env.sleep();
  assert.equal(env.api.canQueue(), false);
  const key = await env.api.enqueue(DAILY, { action: 'toggle' }, KEY1);
  assert.equal(key, null);
  assert.equal(env.entries().length, 0);
});

test('enqueue refuses endpoints outside the allowlist', async () => {
  const env = makeEnv();
  await env.sleep();
  assert.equal(await env.api.enqueue('api/admin_delete_everything.php', {}, KEY1), null);
  assert.equal(env.entries().length, 0);
});

test('flush sends owned entries with a fresh CSRF token and the idempotency key, then removes them on confirmed success', async () => {
  const env = makeEnv({ account: '7', csrf: 'csrf-A', route: routeFor(SESSION_OK('7'), () => response({ body: { ok: true } })) });
  await env.sleep();
  await env.api.enqueue(DAILY, { csrf_token: 'old-token', action: 'toggle', item_id: '3', done: '1' }, KEY1);
  const sent = await env.api.flush();
  assert.equal(sent, 1);
  const p = posts(env);
  assert.equal(p.length, 1);
  assert.equal(p[0].params.get('csrf_token'), 'csrf-A', 'fresh token from the page, not the stored one');
  assert.equal(p[0].params.get('idempotency_key'), KEY1);
  assert.equal(p[0].params.get('item_id'), '3');
  assert.equal(env.entries().length, 0, 'confirmed success removes the entry');
});

test('entries of another account are never sent, even after an account switch on the same device', async () => {
  const env = makeEnv({ account: '7', route: routeFor(SESSION_OK('8'), () => response({ body: { ok: true } })) });
  await env.sleep();
  await env.api.enqueue(DAILY, { action: 'toggle', item_id: '3' }, KEY1);
  // Account 8 signs in on this device and the page reloads.
  env.meta['vayuma-account-id'] = '8';
  env.calls.length = 0;
  const sent = await env.api.flush();
  assert.equal(sent, 0);
  assert.equal(posts(env).length, 0, 'account 7 entry not sent under account 8');
  const r = await env.api.review();
  assert.equal(r.other_accounts, 1);
  assert.equal(r.pending, 0);
  assert.equal(env.entries().length, 1, 'account 7 entry kept, not deleted');
});

test('server session belonging to another account stops replay before any POST (stale page)', async () => {
  // The page still shows account 7 but the server session is account 8.
  const env = makeEnv({ account: '7', route: routeFor(SESSION_OK('8'), () => response({ body: { ok: true } })) });
  await env.sleep();
  await env.api.enqueue(DAILY, { action: 'toggle', item_id: '3' }, KEY1);
  env.calls.length = 0;
  const sent = await env.api.flush();
  assert.equal(sent, 0);
  assert.equal(posts(env).length, 0, 'nothing submitted under the wrong session');
  assert.equal(env.entries()[0].status, 'pending');
  assert.match(env.statusEl.textContent, /different account/);
});

test('signed-out session (401) pauses replay, keeps entries pending, and tells the farmer to sign in', async () => {
  const env = makeEnv({ account: '7', route: routeFor((c) => (c.url === 'api/session_account.php' ? response({ status: 401, body: { ok: false } }) : null), () => response({ body: { ok: true } })) });
  await env.sleep();
  await env.api.enqueue(DAILY, { action: 'toggle', item_id: '3' }, KEY1);
  assert.equal(await env.api.flush(), 0);
  assert.equal(posts(env).length, 0);
  assert.equal(env.entries()[0].status, 'pending');
  assert.match(env.statusEl.textContent, /Sign in again or refresh/);
});

test('transient server failure (503) keeps the entry pending and stops the queue (no attention state)', async () => {
  let n = 0;
  const env = makeEnv({ account: '7', route: routeFor(SESSION_OK('7'), (c) => (c.method === 'POST' ? (n++, response({ status: 503, body: { ok: false } })) : null)) });
  await env.sleep();
  await env.api.enqueue(DAILY, { item_id: '1' }, KEY1);
  await env.api.enqueue(DAILY, { item_id: '2' }, KEY2);
  await env.api.flush();
  assert.equal(n, 1, 'queue stopped after the transient failure');
  const statuses = env.entries().map((e) => e.status);
  assert.deepEqual(statuses, ['pending', 'pending']);
});

test('JSON retryable:true keeps the entry pending', async () => {
  const env = makeEnv({ account: '7', route: routeFor(SESSION_OK('7'), () => response({ status: 422, body: { ok: false, retryable: true } })) });
  await env.sleep();
  await env.api.enqueue(DAILY, { item_id: '1' }, KEY1);
  await env.api.flush();
  assert.equal(env.entries()[0].status, 'pending');
});

test('stale (409) and invalid (422) rejections become needs_attention, are kept, and are never resent automatically', async () => {
  let n = 0;
  const env = makeEnv({ account: '7', route: routeFor(SESSION_OK('7'), (c) => (c.method === 'POST' ? (n++, response({ status: 409, body: { ok: false, error: 'stale' } })) : null)) });
  await env.sleep();
  await env.api.enqueue(DAILY, { item_id: '1' }, KEY1);
  await env.api.flush();
  const [entry] = env.entries();
  assert.equal(entry.status, 'needs_attention');
  assert.equal(entry.attention_status, 409);
  assert.equal(entry.attention_reason, 'rejected');
  assert.equal(entry.idempotency_key, KEY1, 'idempotency key preserved');
  await env.api.flush();
  assert.equal(n, 1, 'attention item not resent automatically');
  const r = await env.api.review();
  assert.equal(r.attention.length, 1);
  assert.equal(r.attention[0].attention_status, 409);
  assert.match(env.statusEl.textContent, /Needs your attention/);
});

test('non-JSON 200 reply is never treated as success: the entry is kept for attention', async () => {
  const env = makeEnv({ account: '7', route: routeFor(SESSION_OK('7'), () => response({ status: 200, body: '<html>ok</html>' })) });
  await env.sleep();
  await env.api.enqueue(DAILY, { item_id: '1' }, KEY1);
  await env.api.flush();
  const [entry] = env.entries();
  assert.ok(entry, 'entry not removed');
  assert.equal(entry.status, 'needs_attention');
  assert.equal(entry.attention_reason, 'unconfirmed');
});

test('redirect to sign-in is never success: it pauses replay and keeps the entry pending', async () => {
  const env = makeEnv({ account: '7', route: routeFor(SESSION_OK('7'), () => response({ status: 200, body: '<html>login</html>', redirected: true, type: 'basic' })) });
  await env.sleep();
  await env.api.enqueue(DAILY, { item_id: '1' }, KEY1);
  await env.api.flush();
  assert.equal(env.entries().length, 1);
  assert.equal(env.entries()[0].status, 'pending');
});

test('no CSRF token on the page pauses replay rather than sending an unauthenticated POST', async () => {
  const env = makeEnv({ account: '7', csrf: '', route: routeFor(SESSION_OK('7'), () => response({ body: { ok: true } })) });
  await env.sleep();
  await env.api.enqueue(DAILY, { item_id: '1' }, KEY1);
  await env.api.flush();
  assert.equal(posts(env).length, 0);
  assert.equal(env.entries()[0].status, 'pending');
});

test('requeue moves an owned attention item back to pending and replays it; a successful replay removes it', async () => {
  let posted = 0;
  const env = makeEnv({ account: '7', route: routeFor(SESSION_OK('7'), (c) => {
    if (c.method !== 'POST') return null;
    posted += 1;
    return posted === 1 ? response({ status: 409, body: { ok: false } }) : response({ body: { ok: true } });
  }) });
  await env.sleep();
  await env.api.enqueue(DAILY, { item_id: '1' }, KEY1);
  await env.api.flush();
  assert.equal(env.entries()[0].status, 'needs_attention');
  const sent = await env.api.requeue(KEY1);
  assert.equal(sent, 1);
  assert.equal(env.entries().length, 0);
});

test('discard removes an owned entry; another account\'s entry cannot be discarded', async () => {
  const env = makeEnv({ account: '7' });
  await env.sleep();
  await env.api.enqueue(DAILY, { item_id: '1' }, KEY1);
  // Seed an entry that belongs to account 8 directly in the store.
  env.seed({ idempotency_key: KEY2, account_id: '8', url: DAILY, fields: { item_id: '9' }, status: 'pending', queued_at: 1 });
  await env.sleep();
  assert.equal(await env.api.discard(KEY2), false, 'other account cannot discard');
  assert.equal(env.entries().length, 2);
  assert.equal(await env.api.discard(KEY1), true, 'owner can discard');
  assert.deepEqual(env.entries().map((e) => e.idempotency_key), [KEY2]);
});

test('unowned legacy entries (no account_id) are never sent and are counted, not claimed', async () => {
  const env = makeEnv({ account: '7', route: routeFor(SESSION_OK('7'), () => response({ body: { ok: true } })) });
  await env.sleep();
  env.seed({ idempotency_key: KEY3, url: DAILY, fields: { item_id: '5' }, status: 'pending', queued_at: 1 });
  await env.sleep();
  env.calls.length = 0;
  assert.equal(await env.api.flush(), 0);
  assert.equal(posts(env).length, 0, 'unowned entry never submitted');
  const r = await env.api.review();
  assert.equal(r.unowned, 1);
  assert.equal(await env.api.discard(KEY3), false, 'unowned entry is not discarded by a signed-in account');
  assert.equal(env.entries().length, 1, 'unowned entry preserved');
});

test('entries are replayed in the order they were queued', async () => {
  const order = [];
  const env = makeEnv({ account: '7', route: routeFor(SESSION_OK('7'), (c) => {
    if (c.method === 'POST') order.push(c.params.get('item_id'));
    return c.method === 'POST' ? response({ body: { ok: true } }) : null;
  }) });
  await env.sleep();
  await env.api.enqueue(DAILY, { item_id: 'first' }, KEY1);
  await new Promise((r) => setTimeout(r, 2));
  await env.api.enqueue(DAILY, { item_id: 'second' }, KEY2);
  await env.api.flush();
  assert.deepEqual(order, ['first', 'second']);
});

test('the account used for queueing is the one the replay verifies (round trip, same account)', async () => {
  const env = makeEnv({ account: '7', route: routeFor(SESSION_OK('7'), () => response({ body: { ok: true } })) });
  await env.sleep();
  await env.api.enqueue('api/ledger/entry.php', { type: 'income', amount: '100' }, KEY1);
  const sessionCalls = [];
  const sent = await env.api.flush();
  assert.equal(sent, 1);
  for (const c of env.calls) if (c.url === 'api/session_account.php') sessionCalls.push(c);
  assert.ok(sessionCalls.length >= 1, 'replay verified the server session before sending');
  assert.equal(sessionCalls[0].cache, 'no-store');
});

// STATIC contract check (source text, not behaviour): every consumer must
// gate "saved" messages on canQueue() and handle a null key from enqueue.
test('static: queue consumers gate on canQueue() and handle a refused enqueue', () => {
  const read = (rel) => fs.readFileSync(path.join(__dirname, '..', 'vayuma', rel), 'utf8');
  const daily = read('assets/js/daily-plan.js');
  const intel = read('assets/js/farm-intelligence.js');
  const field = read('assets/js/field-actions.js');
  assert.match(daily, /VayumaQueue\.canQueue\(\)/);
  assert.match(daily, /\.then\(function \(key\) \{\s*if \(!key\)/);
  assert.match(intel, /VayumaQueue\.canQueue\(\)/);
  assert.match(intel, /\.then\(function \(key\) \{\s*if \(!key\)/);
  assert.match(field, /window\.VayumaQueue\.canQueue\(\)/);
  assert.match(field, /enqueue\(ENDPOINT, fields\)\.then\(function \(key\) \{\s*if \(!key\)/);
});

test('static: the queue exposes account review, discard and requeue', () => {
  const src = fs.readFileSync(path.join(__dirname, '..', 'vayuma', 'assets', 'js', 'vayuma-offline-queue.js'), 'utf8');
  assert.match(src, /review: review,\s*discard: discard,\s*requeue: requeue/);
  assert.doesNotMatch(src, /csrf_token: entry\.csrf_token|fields\.csrf_token\s*=\s*entry/, 'stored CSRF token is not replayed');
});
