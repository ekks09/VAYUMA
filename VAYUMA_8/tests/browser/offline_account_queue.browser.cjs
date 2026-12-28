/* OPT-IN real-browser check of the shared offline queue (not part of the default
 * `tests/*.cjs` sweep). Runs the ACTUAL assets/js/vayuma-offline-queue.js in
 * headless Chromium with a real IndexedDB, against stub endpoints. It does NOT
 * exercise the Crops page or the database.
 *
 * Requires optional packages that are not repo dependencies:
 *   npm install --no-save @sparticuz/chromium@131 puppeteer-core@23
 * Run from VAYUMA_8/:
 *   node tests/browser/offline_account_queue.browser.cjs vayuma/assets/js/vayuma-offline-queue.js
 * Exit codes: 0 all passed; 1 a check failed; 2 not run (missing packages or browser).
 */
// Real-browser check of the shared offline queue (Chromium + real IndexedDB).
// Serves the ACTUAL assets/js/vayuma-offline-queue.js and stub endpoints.
// It is not the Crops page and does not touch the database.
const http = require('node:http');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
let chromium;
let puppeteer;
try {
  chromium = require('@sparticuz/chromium');
  puppeteer = require('puppeteer-core');
} catch (e) {
  console.log('NOT RUN: optional packages missing (@sparticuz/chromium, puppeteer-core). See header.');
  process.exit(2);
}

if (!process.argv[2]) { console.log('usage: node offline_account_queue.browser.cjs <path to vayuma-offline-queue.js>'); process.exit(2); }
const QUEUE_JS = fs.readFileSync(process.argv[2], 'utf8');
const state = { serverAccount: '7', postMode: 'ok', posts: [], sessionCalls: 0 };

const PAGE = (account) => `<!doctype html><html lang="en"><head>
<meta charset="utf-8">
${account ? `<meta name="vayuma-account-id" content="${account}">` : ''}
<meta name="vayuma-csrf" content="tok-${account || 'none'}">
</head><body><div id="vaNetStatus"></div>
<script src="/queue.js"></script></body></html>`;

const server = http.createServer((req, res) => {
  const url = new URL(req.url, 'http://x');
  const send = (code, type, body) => { res.writeHead(code, { 'Content-Type': type, 'Cache-Control': 'no-store' }); res.end(body); };
  if (url.pathname === '/queue.js') return send(200, 'application/javascript', QUEUE_JS);
  if (url.pathname === '/__set') {
    if (url.searchParams.has('account')) state.serverAccount = url.searchParams.get('account');
    if (url.searchParams.has('mode')) state.postMode = url.searchParams.get('mode');
    return send(200, 'application/json', '{"ok":true}');
  }
  if (url.pathname === '/__state') return send(200, 'application/json', JSON.stringify(state));
  if (url.pathname === '/__reset') { state.posts = []; state.sessionCalls = 0; return send(200, 'application/json', '{}'); }
  if (url.pathname === '/p7') return send(200, 'text/html', PAGE('7'));
  if (url.pathname === '/p8') return send(200, 'text/html', PAGE('8'));
  if (url.pathname === '/pnone') return send(200, 'text/html', PAGE(''));
  if (url.pathname === '/api/session_account.php') {
    state.sessionCalls += 1;
    if (state.serverAccount === 'none') return send(401, 'application/json', '{"ok":false,"error":"signed_out"}');
    return send(200, 'application/json', JSON.stringify({ ok: true, account_id: Number(state.serverAccount) }));
  }
  if (url.pathname === '/api/daily_plan.php' && req.method === 'POST') {
    let body = '';
    req.on('data', (c) => { body += c; });
    req.on('end', () => {
      const params = Object.fromEntries(new URLSearchParams(body));
      state.posts.push(params);
      if (state.postMode === 'ok') return send(200, 'application/json', '{"ok":true}');
      if (state.postMode === '409') return send(409, 'application/json', '{"ok":false,"error":"stale"}');
      if (state.postMode === '503') return send(503, 'application/json', '{"ok":false}');
      if (state.postMode === 'html') return send(200, 'text/html', '<html>login</html>');
      return send(500, 'text/plain', 'x');
    });
    return;
  }
  send(404, 'text/plain', 'not found');
});

async function main() {
  await new Promise((r) => server.listen(0, '127.0.0.1', r));
  const base = `http://127.0.0.1:${server.address().port}`;
  const browser = await puppeteer.launch({
    args: chromium.args.filter((a) => a !== '--single-process'), executablePath: await chromium.executablePath(), headless: 'shell',
  });
  const results = [];
  const step = async (name, fn) => {
    const ctx = await browser.createBrowserContext();
    try { await fn(ctx); results.push(['ok', name]); console.log('ok:', name); }
    catch (e) { results.push(['FAIL', name, e.message]); console.log('FAIL:', name, '\n   ', e.message.split('\n').slice(0, 6).join(' | ')); }
    finally { await ctx.close(); }
  };
  const api = (q) => fetch(`${base}${q}`).then((r) => r.json());
  const open = async (ctx, pageName) => {
    const page = await ctx.newPage();
    await page.goto(`${base}/${pageName}`, { waitUntil: 'load' });
    await page.waitForFunction(() => !!window.VayumaQueue);
    await new Promise((r) => setTimeout(r, 150));
    return page;
  };
  const storeRows = (page) => page.evaluate(() => new Promise((resolve, reject) => {
    const req = indexedDB.open('vayuma_offline', 1);
    req.onsuccess = () => {
      const tx = req.result.transaction('vayuma_sync_queue', 'readonly');
      const all = tx.objectStore('vayuma_sync_queue').getAll();
      all.onsuccess = () => { req.result.close(); resolve(all.result); };
      all.onerror = () => reject(all.error);
    };
    req.onerror = () => reject(req.error);
  }));
  const reset = async (account, mode) => { await api('/__reset'); await api(`/__set?account=${account}&mode=${mode}`); };

  await step('real IndexedDB: enqueue stores owner, no CSRF token; flush sends fresh token and key, then clears', async (ctx) => {
    await reset('7', 'ok');
    const page = await open(ctx, 'p7');
    const key = await page.evaluate(() => VayumaQueue.enqueue('api/daily_plan.php', { csrf_token: 'stored-secret', action: 'toggle', item_id: '3', done: '1' }, 'key-browser-0001'));
    assert.equal(key, 'key-browser-0001');
    const rows = await storeRows(page);
    assert.equal(rows.length, 1);
    assert.equal(rows[0].account_id, '7');
    assert.equal(JSON.stringify(rows[0]).includes('stored-secret'), false, 'token not persisted');
    const sent = await page.evaluate(() => VayumaQueue.flush());
    assert.equal(sent, 1);
    const s = await api('/__state');
    assert.equal(s.posts.length, 1);
    assert.equal(s.posts[0].csrf_token, 'tok-7', 'fresh page token used');
    assert.equal(s.posts[0].idempotency_key, 'key-browser-0001');
    assert.equal((await storeRows(page)).length, 0, 'confirmed success removed the entry');
  });

  await step('real browser: a signed-out page cannot enqueue (nothing stored)', async (ctx) => {
    await reset('7', 'ok');
    const page = await open(ctx, 'pnone');
    assert.equal(await page.evaluate(() => VayumaQueue.canQueue()), false);
    const key = await page.evaluate(() => VayumaQueue.enqueue('api/daily_plan.php', { item_id: '1' }, 'key-browser-0002'));
    assert.equal(key, null);
    assert.equal((await storeRows(page)).length, 0);
  });

  await step('real browser: 409 needs_attention survives reload, is not resent, and can be discarded', async (ctx) => {
    await reset('7', '409');
    const page = await open(ctx, 'p7');
    await page.evaluate(() => VayumaQueue.enqueue('api/daily_plan.php', { item_id: '5' }, 'key-browser-0003'));
    await page.evaluate(() => VayumaQueue.flush());
    let rows = await storeRows(page);
    assert.equal(rows.length, 1);
    assert.equal(rows[0].status, 'needs_attention');
    assert.equal(rows[0].attention_status, 409);
    await page.reload({ waitUntil: 'load' });
    await page.waitForFunction(() => !!window.VayumaQueue);
    await page.evaluate(() => VayumaQueue.flush());
    const review = await page.evaluate(() => VayumaQueue.review());
    assert.equal(review.attention.length, 1);
    assert.equal((await api('/__state')).posts.length, 1, 'attention item not resent after reload');
    assert.equal(await page.evaluate((k) => VayumaQueue.discard(k), review.attention[0].idempotency_key), true);
    assert.equal((await storeRows(page)).length, 0);
  });

  await step('real browser: 503 keeps the entry pending, then recovery confirms and clears it', async (ctx) => {
    await reset('7', '503');
    const page = await open(ctx, 'p7');
    await page.evaluate(() => VayumaQueue.enqueue('api/daily_plan.php', { item_id: '6' }, 'key-browser-0004'));
    await page.evaluate(() => VayumaQueue.flush());
    let rows = await storeRows(page);
    assert.equal(rows[0].status, 'pending');
    assert.equal(rows[0].attention_status, undefined);
    await api('/__set?mode=ok');
    assert.equal(await page.evaluate(() => VayumaQueue.flush()), 1);
    assert.equal((await storeRows(page)).length, 0);
  });

  await step('real browser: stale page (server session is account 8, page shows 7) sends nothing', async (ctx) => {
    await reset('8', 'ok');
    const page = await open(ctx, 'p7');
    await page.evaluate(() => VayumaQueue.enqueue('api/daily_plan.php', { item_id: '9' }, 'key-browser-0005'));
    await page.evaluate(() => VayumaQueue.flush());
    assert.equal((await api('/__state')).posts.length, 0, 'nothing submitted under the other session');
    assert.equal((await storeRows(page))[0].status, 'pending');
    assert.match(await page.$eval('#vaNetStatus', (el) => el.textContent), /different account/);
  });

  await step('real browser: account switch on the device; account 7 entry is never sent under account 8', async (ctx) => {
    await reset('7', 'ok');
    const p7 = await open(ctx, 'p7');
    await p7.evaluate(() => VayumaQueue.enqueue('api/daily_plan.php', { item_id: '11' }, 'key-browser-0006'));
    await p7.close();
    await reset('8', 'ok');
    const p8 = await open(ctx, 'p8');
    assert.equal(await p8.evaluate(() => VayumaQueue.flush()), 0);
    assert.equal((await api('/__state')).posts.length, 0, 'account 7 entry not submitted for account 8');
    const r = await p8.evaluate(() => VayumaQueue.review());
    assert.equal(r.other_accounts, 1);
    assert.equal((await storeRows(p8)).length, 1, 'account 7 entry kept, not deleted');
  });

  await browser.close();
  server.close();
  const failed = results.filter((r) => r[0] === 'FAIL').length;
  console.log(`\n${results.length} browser checks, ${failed} failed`);
  process.exit(failed ? 1 : 0);
}

main().catch((e) => { console.error('ERROR', e); server.close(); process.exit(2); });
