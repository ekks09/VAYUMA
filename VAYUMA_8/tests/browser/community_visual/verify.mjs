// Fixture-backed browser harness for the VAYUMA Community page.
//
// What is REAL: community.php (rendered by PHP CLI), community.css, community-premium.css,
// community.js and community-routing.js, all served from a copy of the current vayuma/ tree.
// What is FIXTURE: the database (config/db.php is replaced in the COPY by a stub that never
// connects) and every /api/community/* response (intercepted in the browser). No production
// endpoint, file or database is modified.
//
// Run:  LD_LIBRARY_PATH=/tmp/al2023/lib node tests/browser/community_visual/run.mjs
// Needs: /tmp/browser (puppeteer-core + @sparticuz/chromium), /tmp/phpbin/php (PHP CLI).
import { cpSync, rmSync, writeFileSync, mkdirSync, existsSync, readFileSync, statSync } from 'node:fs';
import { createServer } from 'node:http';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, join, resolve, extname } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { FARMER_POSTS, RESEARCH_POSTS, pageFor } from './fixtures.mjs';

const HERE = dirname(fileURLToPath(import.meta.url));
const REPO_VAYUMA = resolve(HERE, '..', '..', '..', 'vayuma');
const WORK = '/tmp/cm_harness';
const APP = join(WORK, 'app');
const SHOTS = join(HERE, 'screenshots');
const PHP = process.env.PHP_BIN || '/tmp/phpbin/php';
const BROWSER_DIR = process.env.BROWSER_DIR || '/tmp/browser';

const req = createRequire(join(BROWSER_DIR, 'package.json'));
const puppeteer = req('puppeteer-core');
const chromiumMod = await import(pathToFileURL(req.resolve('@sparticuz/chromium')).href);
const chromium = chromiumMod.default;

// 1. Fresh copy of the current app, with the database stub (copy only).
rmSync(WORK, { recursive: true, force: true });
mkdirSync(WORK, { recursive: true });
cpSync(REPO_VAYUMA, APP, { recursive: true });
writeFileSync(join(APP, 'config', 'db.php'), `<?php
// BROWSER HARNESS STUB (test copy only, never deployed). No database connection is made.
require_once __DIR__ . '/../includes/app_version.php';
if (function_exists('vayuma_version_headers')) { vayuma_version_headers(); }
class VayumaHarnessConn extends mysqli {
  public function __construct() {}
  public function query($query, $result_mode = MYSQLI_STORE_RESULT) { return false; }
  public function prepare($query) { return false; }
  public function set_charset($charset, $mode = null) { return true; }
  public function begin_transaction($flags = 0, $name = null) { return true; }
  public function commit($flags = 0, $name = null) { return true; }
  public function rollback($flags = 0, $name = null) { return true; }
  public function real_escape_string($string) { return addslashes($string); }
  public function ping() { return false; }
}
$conn = new VayumaHarnessConn();
`);

// 2. Render the real community.php through PHP CLI (boot payload included).
// The page requires a logged-in session. The harness writes a session file for a test user
// into a temporary save path and renders with that session ID (no app code is changed).
const SESS = join(WORK, 'sessions');
mkdirSync(SESS, { recursive: true });
writeFileSync(join(SESS, 'sess_vyharness'), 'user_id|i:1;');
const renderCode = `error_reporting(E_ALL & ~E_DEPRECATED);ini_set('session.save_path', ${JSON.stringify(SESS)});session_id('vyharness');$_SERVER["REQUEST_METHOD"]="GET";$_SERVER["HTTP_HOST"]="localhost";$_SERVER["REQUEST_URI"]="/community.php";$_SERVER["SCRIPT_NAME"]="/community.php";$_SERVER["SCRIPT_FILENAME"]=getcwd()."/community.php";ob_start();include "community.php";$o=ob_get_clean();file_put_contents("community_rendered.html",$o);echo "LEN=".strlen($o);`;
const renderOut = execFileSync(PHP, ['-d', 'display_errors=0', '-r', renderCode], { cwd: APP, encoding: 'utf8', timeout: 120000 });
const rawHtml = readFileSync(join(APP, 'community_rendered.html'), 'utf8');
// The real page only has a profile for a logged-in farmer with a handle. The render has no
// database, so the harness puts a FIXTURE profile into the same boot payload (<script id="boot">).
const BOOT_RE = /<script type="application\/json" id="boot">([\s\S]*?)<\/script>/;
const bootMatch = rawHtml.match(BOOT_RE);
if (!bootMatch) throw new Error('boot payload not found in rendered page');
const bootData = JSON.parse(bootMatch[1]);
bootData.profile = { id: 1, handle: 'wanjiku_m', display_name: 'Wanjiku Mwangi', county: 'Nakuru', lang: 'en', data_saver: false, is_official: false, handle_dismissals: 1 };
const bootJson = JSON.stringify(bootData).replace(/</g, '\\u003c').replace(/>/g, '\\u003e');
const html = rawHtml.replace(BOOT_RE, `<script type="application/json" id="boot">${bootJson}</script>`);
if (!html.includes('id="cmFeed"')) throw new Error('community.php did not render the Community template: ' + renderOut);

// 3. Static server: rendered page, app assets and fixture images only.
const MIME = { '.css': 'text/css', '.js': 'text/javascript', '.png': 'image/png', '.svg': 'image/svg+xml', '.json': 'application/json', '.webmanifest': 'application/manifest+json', '.jpg': 'image/jpeg', '.woff2': 'font/woff2' };
const sleep = (ms) => new Promise((res) => setTimeout(res, ms));
const ok = (data) => ({ status: 200, json: { ok: true, data } });
const fail = (code, message, status = 503) => ({ status, json: { ok: false, error: { code, message } } });

function apiResponse(url, mode) {
  const last = url.pathname.split('/').pop();
  if (last === 'feed.php') {
    if (mode === 'error') return { status: 503, json: { ok: false, error: { code: 'server', message: 'Fixture: feed unavailable' } } };
    if (mode === 'empty') return { status: 200, json: { ok: true, data: { posts: [], next_cursor: '', has_more: false, count: 0, mode: 'new', pool_version: 'fixture', session_nonce: '', since_ts: '', since_seq: '', new_count: 0, new_has_more: false, new_cursor: '' } } };
    const page = pageFor(url.searchParams.get('cursor') || '', mode);
    return { status: 200, json: { ok: true, data: { ...page, count: page.posts.length, mode: 'new', pool_version: 'fixture', session_nonce: url.searchParams.get('session_nonce') || '', since_ts: '', since_seq: '', new_count: 0, new_has_more: false, new_cursor: '' } } };
  }
  return { status: 200, json: { ok: true, data: { has_new: false, new_count: 0, posts: [], items: [], counts: {}, notifications: [], unread: 0 } } };
}


// ---- Verification pass: reflow, reduced motion, keyboard, names, focus restoration, offline ----
// Fixture-backed (real community.php/css/js; database stubbed in a copy; /api/community/* answered
// by a local fixture server that also logs POST bodies so queued-action replay can be verified).
const VERIFY_OUT = join(HERE, '..', '..', '..', 'docs', 'quality', 'verify');
mkdirSync(VERIFY_OUT, { recursive: true });
const vResults = [];
const vCheck = (name, pass, detail = '') => { vResults.push({ name, pass: !!pass, detail: String(detail).slice(0, 400) }); console.log(`${pass ? 'PASS' : 'FAIL'}  ${name}${detail ? '  [' + String(detail).slice(0, 200) + ']' : ''}`); };
const vPostLog = [];
const vServer = createServer((request, response) => {
  const u = new URL(request.url, 'http://x');
  const path = decodeURIComponent(u.pathname);
  if (path.startsWith('/api/community/')) {
    let body = '';
    request.on('data', (c) => { body += c; });
    request.on('end', () => {
      if (request.method === 'POST') vPostLog.push({ path, body });
      const out = apiResponse(u, 'normal');
      response.writeHead(out.status, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' });
      response.end(JSON.stringify(out.json));
    });
    return;
  }
  if (path === '/' || path === '/community.php') { response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }); return response.end(html); }
  const file = path.startsWith('/fixtures/') ? join(HERE, path) : join(APP, path);
  if (!(file.startsWith(HERE) || file.startsWith(APP)) || !existsSync(file) || !statSync(file).isFile()) { response.writeHead(404); return response.end('not found'); }
  response.writeHead(200, { 'Content-Type': MIME[extname(file)] || 'application/octet-stream' });
  response.end(readFileSync(file));
});
await new Promise((ok) => vServer.listen(0, '127.0.0.1', ok));
const vBase = `http://127.0.0.1:${vServer.address().port}`;
const vBrowser = await puppeteer.launch({ executablePath: await chromium.executablePath(), args: chromium.args, headless: true, defaultViewport: { width: 390, height: 844 } });
const vErrors = [];
const vsleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function vOpen(vp, { reduce = false, offlineFirst = false } = {}) {
  const page = await vBrowser.newPage();
  await page.setViewport({ width: vp.w, height: vp.h, deviceScaleFactor: 1, isMobile: vp.mobile, hasTouch: vp.mobile });
  if (reduce) await page.emulateMediaFeatures([{ name: 'prefers-reduced-motion', value: 'reduce' }]);
  page.on('pageerror', (e) => vErrors.push(`${vp.name}: ${e.message}`));
  if (offlineFirst) await page.setOfflineMode(true);
  await page.goto(vBase + '/community.php', { waitUntil: 'load', timeout: 20000 }).catch((e) => ({ error: e.message }));
  await page.waitForFunction(() => document.querySelector('.cm-card'), { timeout: 15000 }).catch(() => {});
  await vsleep(500);
  return page;
}

const P390 = { name: 'm390', w: 390, h: 844, mobile: true };
const P320 = { name: 'm320', w: 320, h: 720, mobile: true };
const D1440 = { name: 'd1440', w: 1440, h: 900, mobile: false };

// 1. Reflow: 320 CSS px (equivalent to 400% zoom on a 1280px display) and 160 CSS px (the
//    strictest case, a 200% browser text zoom at 320 CSS px). Documents overflow and rem scaling.
for (const w of [320, 160]) {
  const page = await vOpen({ name: `reflow${w}`, w, h: 720, mobile: true });
  const plain = await page.evaluate(() => ({ sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth }));
  vCheck(`reflow ${w}px: no horizontal page scroll`, plain.sw <= plain.cw, `scrollWidth ${plain.sw} / ${plain.cw}`);
  await page.addStyleTag({ content: 'html{font-size:200%!important}' });
  await vsleep(300);
  const scaled = await page.evaluate(() => ({ sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth }));
  vCheck(`reflow ${w}px with root text at 200%: no horizontal page scroll`, scaled.sw <= scaled.cw, `scrollWidth ${scaled.sw} / ${scaled.cw}`);
  await page.screenshot({ path: join(VERIFY_OUT, `reflow-${w}-text200.png`) });
  await page.close();
}

// 2. Reduced motion: the spinner class must resolve to a near-zero duration only when the
//    preference is set. A control run without the preference proves the probe discriminates.
for (const reduce of [false, true]) {
  const page = await vOpen(P390, { reduce });
  const dur = await page.evaluate(() => { const b = document.querySelector('#cmRefreshBtn'); b.classList.add('is-syncing'); return getComputedStyle(b).animationDuration; });
  const seconds = parseFloat(dur) * (/ms$/.test(dur) ? 0.001 : 1);
  vCheck(reduce ? 'reduced motion: refresh spinner animation is effectively disabled' : 'control: spinner animates without the preference', reduce ? seconds <= 0.001 : seconds > 0.5, `animation-duration ${dur}`);
  await page.close();
}

// 3. Keyboard: tab order, composer focus trap, Escape and focus restoration; options menu equivalent.
{
  const page = await vOpen(P390);
  const order = [];
  await page.focus('#cmBack');
  for (let i = 0; i < 12; i++) {
    await page.keyboard.press('Tab');
    order.push(await page.evaluate(() => { const a = document.activeElement; return (a.id ? '#' + a.id : a.tagName.toLowerCase()) + ' "' + ((a.getAttribute('aria-label') || a.textContent || '').trim().slice(0, 24)) + '"'; }));
  }
  console.log('[tab order sample]', order.join(' -> '));
  vCheck('keyboard: first 12 tab stops are all named and reachable', order.every((s) => !/""$/.test(s)), order.slice(0, 3).join(' | '));

  await page.focus('#cmPostFab');
  await page.keyboard.press('Enter');
  await page.waitForFunction(() => { const s = document.querySelector('#cmComposer'); return s && !s.hidden; }, { timeout: 4000 }).catch(() => {});
  const inside = () => page.evaluate(() => !!document.activeElement.closest('#cmComposer'));
  vCheck('keyboard: Enter on Post opens composer with focus inside it', await inside(), await page.evaluate(() => document.activeElement.id));
  let escaped = 0;
  for (let i = 0; i < 40; i++) { await page.keyboard.press('Tab'); if (!(await inside())) escaped++; }
  vCheck('keyboard: 40 Tab presses never leave the composer (focus trap)', escaped === 0, `escaped ${escaped}`);
  await page.keyboard.press('Escape');
  await vsleep(300);
  const restored = await page.evaluate(() => ({ hidden: document.querySelector('#cmComposer').hidden, id: document.activeElement.id }));
  vCheck('keyboard: Escape closes composer and returns focus to Post', restored.hidden && restored.id === 'cmPostFab', JSON.stringify(restored));

  await page.focus('#cmOptionsBtn');
  await page.keyboard.press('Enter');
  await vsleep(200);
  const expanded = await page.evaluate(() => document.querySelector('#cmOptionsBtn').getAttribute('aria-expanded'));
  vCheck('keyboard: options trigger reports aria-expanded=true when open', expanded === 'true', `aria-expanded=${expanded}`);
  let leaked = 0;
  for (let i = 0; i < 12; i++) { await page.keyboard.press('Tab'); const inMenu = await page.evaluate(() => !!document.activeElement.closest('#cmOptionsMenu')); if (!inMenu) leaked++; }
  vCheck('keyboard: 12 Tab presses stay inside the options menu', leaked === 0, `leaked ${leaked}`);
  await page.keyboard.press('Escape');
  await vsleep(200);
  const back = await page.evaluate(() => ({ exp: document.querySelector('#cmOptionsBtn').getAttribute('aria-expanded'), id: document.activeElement.id }));
  vCheck('keyboard: Escape closes options menu, aria-expanded=false, focus on trigger', back.exp === 'false' && back.id === 'cmOptionsBtn', JSON.stringify(back));
  await page.close();
}

// 4. Accessible names across every visible control on the feed and the composer.
for (const [label, opener] of [['feed', null], ['composer', '#cmPostFab']]) {
  const page = await vOpen(P390);
  if (opener) { await page.click(opener); await vsleep(500); }
  const unnamed = await page.evaluate(() => {
    const name = (el) => {
      const lb = el.getAttribute('aria-labelledby');
      if (lb) return lb.split(/\s+/).map((id) => (document.getElementById(id) || {}).textContent || '').join(' ').trim();
      if (el.getAttribute('aria-label')) return el.getAttribute('aria-label').trim();
      if (el.id) { const l = document.querySelector(`label[for="${el.id}"]`); if (l && l.textContent.trim()) return l.textContent.trim(); }
      const wrap = el.closest('label'); if (wrap && wrap.textContent.trim()) return wrap.textContent.trim();
      return (el.textContent || el.getAttribute('title') || el.getAttribute('placeholder') || '').trim();
    };
    const out = [];
    for (const el of document.querySelectorAll('button, a[href], input:not([type="hidden"]), select, textarea')) {
      if (el.closest('[hidden]')) continue;
      const r = el.getBoundingClientRect(); if (r.width === 0 || r.height === 0) continue;
      if (!name(el)) out.push((el.id ? '#' + el.id : el.tagName.toLowerCase()) + '.' + (el.className || '').toString().split(' ')[0]);
    }
    return out;
  });
  vCheck(`accessible names: every visible control named (${label})`, unnamed.length === 0, unnamed.slice(0, 6).join(', '));
  await page.close();
}

// 5. Live regions: toasts and feed status are announced politely.
{
  const page = await vOpen(P390);
  const live = await page.evaluate(() => ({
    toast: document.querySelector('#cmToast').getAttribute('role'),
    status: document.querySelector('#cmFeedStatus').getAttribute('role'),
    pull: document.querySelector('#cmPullHint').getAttribute('role'),
  }));
  vCheck('live regions: toast and feed status expose role=status', live.toast === 'status' && live.status === 'status', JSON.stringify(live));
  await page.close();
}

// 6. Offline behaviour (shared service worker, Community actions).
// 6a. Initial load while offline: nothing is cached for the page, so the navigation fails.
{
  const page = await vBrowser.newPage();
  await page.setViewport({ width: 390, height: 844, deviceScaleFactor: 1, isMobile: true, hasTouch: true });
  await page.setOfflineMode(true);
  const nav = await page.goto(vBase + '/community.php', { waitUntil: 'load', timeout: 8000 }).then(() => 'loaded').catch((e) => 'failed: ' + e.message.slice(0, 80));
  vCheck('offline initial load: page does not render from cache (expected: navigation fails)', nav !== 'loaded', nav);
  await page.setOfflineMode(false);
  await page.close();
}

// 6b. Network lost while viewing an already-loaded feed.
const off = await vOpen(P390);
await off.setOfflineMode(true);
await vsleep(600);
const bannerShown = await off.evaluate(() => !document.querySelector('#cmOffline').hidden);
vCheck('offline after load: Community offline banner appears', bannerShown, '');
const cardsStillShown = await off.evaluate(() => document.querySelectorAll('.cm-card').length);
vCheck('offline after load: already-loaded cards remain on screen', cardsStillShown > 0, `${cardsStillShown} cards`);
await off.click('#cmRefreshBtn');
await vsleep(1500);
const refreshState = await off.evaluate(() => ({ statusVisible: !document.querySelector('#cmFeedStatus').hidden, toast: document.querySelector('#cmToast').textContent || '' }));
vCheck('offline refresh: the reader is told it failed (toast), and the in-progress status is cleared', /couldn|could not|offline|connect|try again|unavailable/i.test(refreshState.toast) && !refreshState.statusVisible, JSON.stringify(refreshState));
await off.screenshot({ path: join(VERIFY_OUT, 'offline-after-load-390.png') });

// 6c. Action while offline: a save is queued, shown as pending, not as saved.
const saveSel = '.cm-card button[aria-label="Save"]';
const beforeSaved = await off.evaluate((s) => document.querySelector(s).classList.contains('is-saved'), saveSel);
vPostLog.length = 0;
await off.click(saveSel);
await vsleep(700);
const afterOffline = await off.evaluate((s) => ({ saved: document.querySelector(s).classList.contains('is-saved'), toast: document.querySelector('#cmToast').textContent, outbox: Object.keys(localStorage).filter((k) => /outbox/i.test(k)).map((k) => localStorage.getItem(k)).join('') }), saveSel);
vCheck('offline save: card does not show as saved before the server confirms', afterOffline.saved === beforeSaved, `saved=${afterOffline.saved}`);
vCheck('offline save: reader sees a pending notice ("queued")', /queued|sync/i.test(afterOffline.toast), afterOffline.toast);
vCheck('offline save: write is kept in the outbox for replay', /bookmark\.php/.test(afterOffline.outbox), afterOffline.outbox.slice(0, 120));

// 6d. Connectivity returns: queued write replays and the outbox drains.
await off.setOfflineMode(false);
await vsleep(2500);
const replayed = vPostLog.filter((p) => /bookmark\.php/.test(p.path)).length;
const drained = await off.evaluate(() => Object.keys(localStorage).filter((k) => /outbox/i.test(k)).map((k) => localStorage.getItem(k)).join('').indexOf('bookmark.php') === -1);
vCheck('reconnect: queued save is replayed to bookmark.php', replayed >= 1, `POSTs ${replayed}`);
vCheck('reconnect: outbox no longer holds the save', drained, '');
const uiAfter = await off.evaluate((s) => document.querySelector(s).classList.contains('is-saved'), saveSel);
vCheck('reconnect: card state updates to saved after confirmation (no reload needed)', uiAfter === true, `is-saved=${uiAfter}`);
await off.close();

// 7. Shared-page errors.
vCheck('no uncaught page errors during verification', vErrors.length === 0, vErrors.join(' | '));

const vPassed = vResults.filter((r) => r.pass).length;
writeFileSync(join(VERIFY_OUT, 'verify-report.json'), JSON.stringify({ date: new Date().toISOString(), passed: vPassed, failed: vResults.length - vPassed, results: vResults }, null, 2));
console.log(`\n${vPassed} passed, ${vResults.length - vPassed} failed`);
await vBrowser.close();
vServer.close();
process.exit(vResults.some((r) => !r.pass) ? 1 : 0);
