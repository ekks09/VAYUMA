/* Behavioural test: runs the real frontend/js/offline-queue.js in a VM with
 * stubbed browser globals. No browser, no network, no database. */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const SRC = fs.readFileSync(path.join(__dirname, '..', 'vayuma', 'frontend', 'js', 'offline-queue.js'), 'utf8');

function makeEnv({ fetchImpl } = {}) {
  const store = new Map();
  const listeners = {};
  const docListeners = {};
  const doc = {
    documentElement: { getAttribute: () => 'en' },
    readyState: 'complete',
    querySelector: (sel) => (sel === 'meta[name="vayuma-account-id"]' ? { content: '7' } : null),
    createElement: () => ({ style: {}, setAttribute() {}, appendChild() {}, set textContent(v) {}, get isConnected() { return false; } }),
    addEventListener: (type, fn) => { (docListeners[type] = docListeners[type] || []).push(fn); },
    dispatchEvent: () => true,
  };
  const win = {
    crypto: { randomUUID: (() => { let n = 0; return () => 'uuid-' + String(++n).padStart(8, '0') + '-aaaa-bbbb'; })() },
    addEventListener: (type, fn) => { listeners[type] = fn; },
    location: { href: 'https://app.test/crops_enterprises.php' },
  };
  const ctx = {
    window: win, document: doc, navigator: { onLine: true },
    localStorage: { getItem: (k) => (store.has(k) ? store.get(k) : null), setItem: (k, v) => store.set(k, String(v)) },
    fetch: fetchImpl || (async () => { throw new Error('no network in test'); }),
    CustomEvent: function (type, init) { this.type = type; this.detail = init && init.detail; },
    URL, URLSearchParams, Uint8Array, Math, JSON, Promise, Set, Map, Object, Array, Date, Number, String, RegExp, Error, console,
  };
  ctx.self = win; ctx.globalThis = ctx;
  vm.createContext(ctx);
  vm.runInContext(SRC, ctx);
  return { ctx, store, win, doc, api: win.vayumaOfflineQueue, docListeners };
}

function formStub(action = 'auth/update_farm_crops.php', endpoint = 'update_farm_crops') {
  return {
    tagName: 'FORM',
    getAttribute: (n) => (n === 'action' ? action : n === 'data-offline-queue' ? endpoint : null),
    hasAttribute: () => true,
    querySelector: () => null,
    appendChild() {},
    querySelectorAll: () => [],
  };
}

function jsonResponse(status, body, url = 'https://app.test/auth/update_farm_crops.php') {
  const ok = status >= 200 && status < 300;
  return {
    ok, status, url, redirected: false,
    headers: { get: (h) => (h.toLowerCase() === 'content-type' ? 'application/json' : null) },
    clone() { return this; },
    json: async () => body,
  };
}
function htmlResponse(status, url) {
  return { ok: status >= 200 && status < 300, status, url, redirected: true,
    headers: { get: () => 'text/html; charset=utf-8' }, clone() { return this; }, json: async () => { throw new Error('not json'); } };
}

test('enqueueForm: repeated stage taps on one crop collapse to one pending change', () => {
  const env = makeEnv();
  const form = formStub();
  const base = { action: 'set_stage', farm_id: '3', crop_id: '42', stage: 'germination', expected_stage: 'sowing' };
  assert.equal(env.api.enqueueForm(form, { ...base, stage: 'germination' }), true);
  assert.equal(env.api.enqueueForm(form, { ...base, stage: 'vegetative', expected_stage: 'germination' }), true);
  const items = env.api.load();
  assert.equal(items.length, 1, 'one item per crop');
  assert.equal(items[0].payload.stage, 'vegetative', 'latest target kept');
  assert.equal(items[0].payload.expected_stage, 'sowing', 'earliest confirmed stage kept, so the server check stays correct');
});

test('enqueueForm: different crops stay independent', () => {
  const env = makeEnv();
  const form = formStub();
  env.api.enqueueForm(form, { action: 'set_stage', crop_id: '1', stage: 'sowing', expected_stage: '' });
  env.api.enqueueForm(form, { action: 'set_stage', crop_id: '2', stage: 'sowing', expected_stage: '' });
  assert.equal(env.api.load().length, 2);
});

test('replay: 200 JSON ok removes the item', async () => {
  const env = makeEnv({ fetchImpl: async () => jsonResponse(200, { ok: true, stage: 'sowing' }) });
  env.api.enqueueForm(formStub(), { action: 'set_stage', crop_id: '1', stage: 'sowing', expected_stage: '' });
  await env.api.replay();
  assert.equal(env.api.load().length, 0);
});

test('replay: 409 stale stage keeps the item as needs_attention (not dropped, not retried)', async () => {
  let calls = 0;
  const env = makeEnv({ fetchImpl: async () => { calls++; return jsonResponse(409, { ok: false, error: 'changed', stage: 'germination' }); } });
  env.api.enqueueForm(formStub(), { action: 'set_stage', crop_id: '1', stage: 'vegetative', expected_stage: 'sowing' });
  await env.api.replay();
  const items = env.api.load();
  assert.equal(items.length, 1);
  assert.equal(items[0].needs_attention, true);
  assert.equal(items[0].attention_status, 409);
  assert.equal(calls, 1);
  await env.api.replay();
  assert.equal(calls, 1, 'needs_attention items are not resent automatically');
});

test('replay: 423 locked and 422 invalid also become needs_attention', async () => {
  for (const status of [423, 422]) {
    const env = makeEnv({ fetchImpl: async () => jsonResponse(status, { ok: false, error: 'x' }) });
    env.api.enqueueForm(formStub(), { action: 'set_stage', crop_id: '1', stage: 'sowing', expected_stage: '' });
    await env.api.replay();
    assert.equal(env.api.load()[0].needs_attention, true, 'status ' + status);
  }
});

test('replay: a redirect or HTML reply is never counted as success', async () => {
  const env = makeEnv({ fetchImpl: async () => htmlResponse(200, 'https://app.test/crops_enterprises.php') });
  env.api.enqueueForm(formStub(), { action: 'set_stage', crop_id: '1', stage: 'sowing', expected_stage: '' });
  await env.api.replay();
  const items = env.api.load();
  assert.equal(items.length, 1, 'item kept');
  assert.equal(items[0].needs_attention, true);
});

test('replay: 401 keeps items pending and stops; 5xx likewise', async () => {
  for (const status of [401, 503]) {
    let calls = 0;
    const env = makeEnv({ fetchImpl: async () => { calls++; return jsonResponse(status, { ok: false }); } });
    env.api.enqueueForm(formStub(), { action: 'set_stage', crop_id: '1', stage: 'sowing', expected_stage: '' });
    env.api.enqueueForm(formStub(), { action: 'set_stage', crop_id: '2', stage: 'sowing', expected_stage: '' });
    await env.api.replay();
    const items = env.api.load();
    assert.equal(items.length, 2, 'both kept');
    assert.ok(items.every((i) => !i.needs_attention), 'retryable, not attention, status ' + status);
    assert.equal(calls, 1, 'stopped after the first failure');
  }
});

test('replay: network failure keeps everything pending', async () => {
  const env = makeEnv({ fetchImpl: async () => { throw new TypeError('Failed to fetch'); } });
  env.api.enqueueForm(formStub(), { action: 'set_stage', crop_id: '1', stage: 'sowing', expected_stage: '' });
  await env.api.replay();
  assert.equal(env.api.load().length, 1);
  assert.ok(!env.api.load()[0].needs_attention);
});

test('replay: sends the replay header and the same idempotency key on retry', async () => {
  const seen = [];
  const env = makeEnv({ fetchImpl: async (url, opts) => { seen.push({ url, opts }); return jsonResponse(200, { ok: true }); } });
  env.api.enqueueForm(formStub(), { action: 'set_stage', crop_id: '9', stage: 'sowing', expected_stage: '' });
  await env.api.replay();
  assert.equal(seen[0].url, 'auth/update_farm_crops.php');
  assert.equal(seen[0].opts.headers['X-Vayuma-Offline-Replay'], '1');
  assert.match(seen[0].opts.body, /client_request_uuid=uuid-/);
});

/* ---------- Recovery API (final pass) ---------- */

test('classify: each rejection maps to one farmer-facing category', () => {
  const env = makeEnv();
  const c = (status) => env.api.classify({ attention_status: status });
  assert.equal(c(409), 'stale');
  assert.equal(c(423), 'locked');
  assert.equal(c(422), 'invalid');
  assert.equal(c(403), 'auth');
  assert.equal(c(200), 'unconfirmed');
  assert.equal(c(undefined), 'unconfirmed');
});

test('replay: a retryable 409 (transaction conflict) stays pending, not needs_attention', async () => {
  const env = makeEnv({ fetchImpl: async () => jsonResponse(409, { ok: false, retryable: true, error: 'x' }) });
  env.api.enqueueForm(formStub(), { action: 'set_stage', crop_id: '1', stage: 'sowing', expected_stage: '' });
  await env.api.replay();
  const items = env.api.load();
  assert.equal(items.length, 1);
  assert.ok(!items[0].needs_attention, 'retry later, not a farmer decision');
});

test('replay: stale 409 records the server stage and the display labels', async () => {
  const env = makeEnv({ fetchImpl: async () => jsonResponse(409, { ok: false, stage: 'germination', error: 'secret server text' }) });
  env.api.enqueueForm(formStub(), { action: 'set_stage', crop_id: '1', stage: 'vegetative', expected_stage: 'sowing' }, { crop_name: 'Maize', from_label: 'Sowing', to_label: 'Vegetative' });
  await env.api.replay();
  const item = env.api.attention()[0];
  assert.equal(item.attention_stage, 'germination');
  assert.equal(item.meta.crop_name, 'Maize');
  assert.equal(item.meta.to_label, 'Vegetative');
  assert.ok(!('error' in item), 'raw server error text is not stored');
});

test('attention(): only this account, only items needing review', async () => {
  const env = makeEnv({ fetchImpl: async () => jsonResponse(422, { ok: false }) });
  env.api.enqueueForm(formStub(), { action: 'set_stage', crop_id: '1', stage: 'sowing', expected_stage: '' });
  await env.api.replay();
  const stored = env.api.load();
  stored.push(Object.assign({}, stored[0], { account_id: '99', client_request_uuid: 'other-acct-uuid-1', needs_attention: true }));
  env.store.set('vayuma_offline_queue_v1', JSON.stringify(stored));
  const mine = env.api.attention();
  assert.equal(mine.length, 1);
  assert.equal(mine[0].account_id, '7');
});

test('discard: removes only the chosen item and sends nothing', async () => {
  let calls = 0;
  const env = makeEnv({ fetchImpl: async () => { calls++; return jsonResponse(423, { ok: false }); } });
  env.api.enqueueForm(formStub(), { action: 'set_stage', crop_id: '1', stage: 'sowing', expected_stage: '' });
  env.api.enqueueForm(formStub(), { action: 'set_stage', crop_id: '2', stage: 'sowing', expected_stage: '' });
  await env.api.replay();
  const [first] = env.api.attention();
  const callsBefore = calls;
  assert.equal(env.api.discard(env.api.keyOf(first)), true);
  assert.equal(env.api.load().length, 1, 'other item kept');
  assert.equal(calls, callsBefore, 'discard never calls the server');
  assert.equal(env.api.discard(env.api.keyOf(first)), false, 'second discard is a no-op');
});

test('requeue: replaces the item with a fresh key and the farmer-confirmed expected stage', async () => {
  const env = makeEnv({ fetchImpl: async () => jsonResponse(409, { ok: false, stage: 'germination' }) });
  env.api.enqueueForm(formStub(), { action: 'set_stage', crop_id: '1', stage: 'vegetative', expected_stage: 'sowing' }, { crop_name: 'Maize' });
  await env.api.replay();
  const [old] = env.api.attention();
  const oldKey = env.api.keyOf(old);
  const ok = env.api.requeue(oldKey, Object.assign({}, old.payload, { expected_stage: 'germination', csrf_token: 'fresh' }), old.meta);
  assert.equal(ok, true);
  const items = env.api.load();
  assert.equal(items.length, 1);
  assert.ok(!items[0].needs_attention, 'back to pending');
  assert.notEqual(items[0].client_request_uuid, old.client_request_uuid, 'new idempotency key');
  assert.equal(items[0].payload.expected_stage, 'germination');
  assert.equal(items[0].payload.csrf_token, 'fresh');
  assert.equal(items[0].meta.crop_name, 'Maize', 'display labels kept');
});

test('update: a locked answer is recorded on the item without resending it', async () => {
  let calls = 0;
  const env = makeEnv({ fetchImpl: async () => { calls++; return jsonResponse(422, { ok: false }); } });
  env.api.enqueueForm(formStub(), { action: 'set_stage', crop_id: '1', stage: 'sowing', expected_stage: '' });
  await env.api.replay();
  const [item] = env.api.attention();
  env.api.update(env.api.keyOf(item), { attention_status: 423 });
  assert.equal(env.api.classify(env.api.attention()[0]), 'locked');
  assert.equal(calls, 1, 'update does not call the server');
});

test('collapse keeps the latest display labels for the same crop', () => {
  const env = makeEnv();
  const form = formStub();
  env.api.enqueueForm(form, { action: 'set_stage', crop_id: '5', stage: 'germination', expected_stage: 'sowing' }, { crop_name: 'Beans', to_label: 'Germination' });
  env.api.enqueueForm(form, { action: 'set_stage', crop_id: '5', stage: 'vegetative', expected_stage: 'germination' }, { crop_name: 'Beans', to_label: 'Vegetative' });
  const [item] = env.api.load();
  assert.equal(item.meta.to_label, 'Vegetative');
  assert.equal(item.payload.expected_stage, 'sowing');
});

test('sanitizeMeta: only short display strings are stored', () => {
  const env = makeEnv();
  env.api.enqueueForm(formStub(), { action: 'set_stage', crop_id: '6', stage: 'sowing', expected_stage: '' }, { crop_name: 'x'.repeat(200), evil: '<img src=x>', to_label: 42 });
  const [item] = env.api.load();
  assert.equal(item.meta.crop_name.length, 80);
  assert.ok(!('evil' in item.meta));
  assert.ok(!('to_label' in item.meta), 'non-string values dropped');
});
