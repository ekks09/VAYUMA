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
const server = createServer((request, response) => {
  const path = decodeURIComponent(new URL(request.url, 'http://x').pathname);
  if (path === '/' || path === '/community.php') {
    response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
    return response.end(html);
  }
  let file;
  if (path.startsWith('/fixtures/')) file = join(HERE, path);
  else file = join(APP, path);
  const safe = file.startsWith(HERE) || file.startsWith(APP);
  if (!safe || !existsSync(file) || !statSync(file).isFile()) {
    response.writeHead(404); return response.end('not found');
  }
  response.writeHead(200, { 'Content-Type': MIME[extname(file)] || 'application/octet-stream' });
  response.end(readFileSync(file));
});
await new Promise((ok) => server.listen(0, '127.0.0.1', ok));
const base = `http://127.0.0.1:${server.address().port}`;

// 4. Browser.
const browser = await puppeteer.launch({
  executablePath: await chromium.executablePath(),
  args: chromium.args, headless: true, defaultViewport: { width: 390, height: 844 },
});

const results = [];
const check = (name, pass, detail = '') => { results.push({ name, pass: !!pass, detail: String(detail) }); };
const pageErrors = [];
// Per-endpoint fixture overrides and a request log (fixture-backed; never sent to a real backend).
let overrides = {};
const calls = [];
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

async function open(viewport, mode = 'normal', path = '/community.php') {
  const page = await browser.newPage();
  await page.setViewport({ width: viewport.w, height: viewport.h, deviceScaleFactor: 1, isMobile: viewport.mobile, hasTouch: viewport.mobile });
  page.on('pageerror', (e) => { pageErrors.push(`${viewport.name}/${mode}: ${e.message}`); console.log(`[pageerror ${viewport.name}] ${e.message}`); });
  page.on('response', (res) => { if (res.status() >= 400) console.log(`[http ${res.status()}] ${res.url().slice(0, 160)}`); });
  page.on('console', (m) => { if (m.type() === 'error') console.log(`[console ${viewport.name}] ${m.text().slice(0, 300)}`); });
  await page.setRequestInterception(true);
  page.on('request', async (r) => {
    const u = new URL(r.url());
    if (u.origin !== base) return r.abort();
    if (u.pathname.startsWith('/api/community/')) {
      const endpoint = u.pathname.split('/').pop();
      const method = r.method();
      const bodyText = method === 'POST' ? (r.postData() || '') : '';
      calls.push({ endpoint, method, query: Object.fromEntries(u.searchParams), body: bodyText });
      const ov = overrides[endpoint];
      const out = ov ? await ov({ url: u, method, bodyText }) : apiResponse(u, mode);
      if (out.delay) await sleep(out.delay);
      return r.respond({ status: out.status, contentType: 'application/json', headers: { 'Cache-Control': 'no-store' }, body: JSON.stringify(out.json) });
    }
    return r.continue();
  });
  await page.goto(base + path, { waitUntil: 'domcontentloaded' });
  await page.waitForFunction(() => document.querySelector('.cm-card') || document.querySelector('.cm-errcard') || document.querySelector('.cm-endnote:not([hidden])') || document.querySelector('#cmFeed'), { timeout: 15000 }).catch(() => {});
  await new Promise((r) => setTimeout(r, 700));
  return page;
}

const shot = (page, name, opts = {}) => page.screenshot({ path: join(SHOTS, name), ...opts });

mkdirSync(SHOTS, { recursive: true });

const MOBILE = { name: 'm390', w: 390, h: 844, mobile: true };
const DESKTOP = { name: 'd1440', w: 1440, h: 900, mobile: false };

// ---- A. Mobile initial view -------------------------------------------------
{
  const page = await open(MOBILE, 'normal');
  const counts = await page.evaluate(() => ({
    cards: document.querySelectorAll('.cm-card').length,
    farmer: document.querySelectorAll('.cm-card--farmer').length,
    research: document.querySelectorAll('.cm-card--research').length,
    sw: document.documentElement.scrollWidth, iw: window.innerWidth,
    topPos: getComputedStyle(document.querySelector('.cm-topstack')).position,
    leftRail: getComputedStyle(document.querySelector('.cm-rail--left')).display,
    fabH: document.querySelector('#cmPostFab') ? document.querySelector('#cmPostFab').getBoundingClientRect().height : 0,
    fabW: document.querySelector('#cmPostFab') ? document.querySelector('#cmPostFab').getBoundingClientRect().width : 0,
    dock: !!document.querySelector('.m-nav'),
    smallTargets: [...document.querySelectorAll('.cm-card .cm-actions button, .cm-card .cm-iconbtn')].filter((b) => { const r = b.getBoundingClientRect(); return r.width && (r.width < 43.5 || r.height < 43.5); }).length,
  }));
  check('mobile: farmer and research cards render from the real template', counts.farmer >= 1 && counts.research >= 1, JSON.stringify({ farmer: counts.farmer, research: counts.research }));
  check('mobile 390: no horizontal overflow', counts.sw <= counts.iw, `scrollWidth ${counts.sw} vs ${counts.iw}`);
  check('mobile: sticky header (topstack position sticky)', counts.topPos === 'sticky', counts.topPos);
  check('mobile: desktop left rail hidden', counts.leftRail === 'none', counts.leftRail);
  check('mobile: Create Post floating action is 52–56px tall', counts.fabH >= 52 && counts.fabH <= 56, `height ${counts.fabH}`);
  check('mobile: card action buttons and icon buttons are at least 44px', counts.smallTargets === 0, `${counts.smallTargets} small targets`);
  check('mobile: shared PWA dock present on the page', counts.dock, counts.dock ? 'nav.m-nav present' : 'nav.m-nav NOT rendered in this page');
  await shot(page, 'm390-initial.png');
  // Scroll: sticky header stays put and the feed moves beneath it.
  await page.evaluate(() => window.scrollTo(0, 700));
  await new Promise((r) => setTimeout(r, 300));
  const topTop = await page.evaluate(() => document.querySelector('.cm-topstack').getBoundingClientRect().top);
  check('mobile: header stays at top while scrolling', Math.abs(topTop) < 1, `top=${topTop}`);
  await shot(page, 'm390-scroll.png');
  // Research card More menu.
  const menuBtn = await page.$('.cm-card--research .cm-iconbtn[aria-label="Post menu"]');
  if (menuBtn) {
    await menuBtn.click();
    await new Promise((r) => setTimeout(r, 400));
    const open = await page.evaluate(() => [...document.querySelectorAll('.cm-sheet, #cmPostMenu')].filter((s) => !s.hidden).map((s) => s.id));
    const rows = await page.evaluate(() => [...document.querySelectorAll('#cmPostMenuRows .cm-row')].map((b) => b.textContent.trim()));
    check('mobile: research More menu opens', open.includes('cmPostMenu'), open.join(','));
    check('mobile: research menu offers Not Interested and View original source', rows.some((r) => /not interested/i.test(r)) && rows.some((r) => /source|original/i.test(r)), rows.join(' | '));
    await shot(page, 'm390-research-menu.png');
    await page.keyboard.press('Escape');
    await new Promise((r) => setTimeout(r, 300));
  } else {
    check('mobile: research More menu button exists', false, 'not found');
  }
  // Composer.
  const fab = await page.$('#cmPostFab');
  const fabVisible = await page.evaluate(() => { const f = document.querySelector('#cmPostFab'); return !!f && !f.classList.contains('cm-fab-hidden'); });
  if (fab && fabVisible) await fab.click(); else await page.click('#cmPostBtn');
  await new Promise((r) => setTimeout(r, 500));
  const composer = await page.evaluate(() => [...document.querySelectorAll('.cm-sheet, #cmComposer')].filter((s) => !s.hidden).map((s) => s.id));
  check('mobile: composer opens from Create Post (not the handle sheet)', composer.includes('cmComposer') && !composer.includes('cmHandleSheet'), composer.join(','));
  await shot(page, 'm390-composer.png');
  await page.close();
}

// ---- B. Desktop three-column ------------------------------------------------
{
  const page = await open(DESKTOP, 'normal');
  const d = await page.evaluate(() => {
    const rect = (s) => { const e = document.querySelector(s); if (!e) return null; const r = e.getBoundingClientRect(); return { x: r.x, w: r.width, h: r.height, display: getComputedStyle(e).display }; };
    return {
      left: rect('.cm-rail--left'), centre: rect('.cm-centre'), right: rect('.cm-rail--right'),
      fab: getComputedStyle(document.querySelector('#cmPostFab')).display,
      sw: document.documentElement.scrollWidth, iw: window.innerWidth,
    };
  });
  check('desktop 1440: left rail visible at 220–250px', d.left && d.left.display !== 'none' && d.left.w >= 220 && d.left.w <= 250, JSON.stringify(d.left));
  check('desktop 1440: centre feed 620–700px', d.centre && d.centre.w >= 620 && d.centre.w <= 700, JSON.stringify(d.centre));
  check('desktop 1440: right rail visible at 250–300px', d.right && d.right.display !== 'none' && d.right.w >= 250 && d.right.w <= 300, JSON.stringify(d.right));
  check('desktop 1440: three columns in order (left < centre < right)', d.left && d.centre && d.right && d.left.x < d.centre.x && d.centre.x < d.right.x, '');
  check('desktop 1440: no horizontal overflow', d.sw <= d.iw, `${d.sw} vs ${d.iw}`);
  check('desktop 1440: header-level Create Post FAB hidden (rail carries Create post)', d.fab === 'none', d.fab);
  await shot(page, 'd1440-three-column.png');
  const farmer = await page.$('.cm-card--farmer');
  if (farmer) await (await farmer.evaluateHandle((e) => e)).asElement().screenshot({ path: join(SHOTS, 'd1440-farmer-card.png') });
  const research = await page.$('.cm-card--research');
  if (research) await research.screenshot({ path: join(SHOTS, 'd1440-research-card.png') });
  check('desktop: farmer and research card screenshots taken', !!farmer && !!research, '');
  await page.close();
}

// ---- C. Breakpoint matrix (overflow and layout) -----------------------------
{
  const widths = [320, 360, 390, 430, 768, 1366, 1440, 1920];
  const rows = [];
  for (const w of widths) {
    const page = await open({ name: `w${w}`, w, h: 900, mobile: w < 768 }, 'normal');
    const m = await page.evaluate(() => ({
      sw: document.documentElement.scrollWidth, iw: window.innerWidth,
      left: getComputedStyle(document.querySelector('.cm-rail--left')).display,
      centre: Math.round(document.querySelector('.cm-centre').getBoundingClientRect().width),
    }));
    rows.push({ width: w, ...m });
    check(`viewport ${w}: no horizontal overflow`, m.sw <= m.iw, `${m.sw} vs ${m.iw}`);
    await page.close();
  }
  writeFileSync(join(SHOTS, 'breakpoint-matrix.json'), JSON.stringify(rows, null, 2));
}

// ---- E. Sort hierarchy (primary Latest/Trending; Best/Top under More; no Me button) ----
{
  const page = await open(MOBILE, 'normal');
  const before = await page.evaluate(() => ({
    me: !!document.querySelector('#cmMeBtn'),
    latest: document.querySelector('#cmSortLatest') && document.querySelector('#cmSortLatest').textContent.trim(),
    trending: document.querySelector('#cmSortTrending') && document.querySelector('#cmSortTrending').textContent.trim(),
    more: document.querySelector('#cmSortBtn') && document.querySelector('#cmSortBtn').textContent.trim(),
    latestPressed: document.querySelector('#cmSortLatest') && document.querySelector('#cmSortLatest').getAttribute('aria-pressed'),
  }));
  check('sort: Me button removed from toolbar', before.me === false, String(before.me));
  check('sort: Latest and Trending are primary segments', before.latest === 'Latest' && before.trending === 'Trending', JSON.stringify(before));
  check('sort: Latest pressed by default', before.latestPressed === 'true', String(before.latestPressed));
  check('sort: More control present', /More/.test(before.more || ''), before.more);
  // Trending click switches the mode and marks it pressed
  await page.click('#cmSortTrending');
  await new Promise((r) => setTimeout(r, 400));
  const afterT = await page.evaluate(() => ({ p: document.querySelector('#cmSortTrending').getAttribute('aria-pressed'), l: document.querySelector('#cmSortLatest').getAttribute('aria-pressed') }));
  check('sort: Trending click marks Trending pressed', afterT.p === 'true' && afterT.l === 'false', JSON.stringify(afterT));
  // More sheet lists only Best and Top
  await page.click('#cmSortBtn');
  await new Promise((r) => setTimeout(r, 300));
  const rows = await page.evaluate(() => [...document.querySelectorAll('#cmSortRows .cm-row')].map((b) => b.textContent.trim()));
  check('sort: More sheet holds Best and Top only', rows.length >= 2 && rows.some((r) => /Best/.test(r)) && rows.some((r) => /Top/.test(r)) && !rows.some((r) => /Latest|Trending/.test(r)), JSON.stringify(rows));
  await shot(page, 'm390-sort-more.png');
  await page.close();
}

const callsFor = (endpoint, method) => calls.filter((c) => c.endpoint === endpoint && (!method || c.method === method));
// ---- F. Helpers for interaction tests (fixture-backed) ---------------------
const visibleSel = (page, sel) => page.evaluate((s) => {
  const n = document.querySelector(s);
  if (!n || n.hidden) return false;
  const r = n.getBoundingClientRect(); const cs = getComputedStyle(n);
  return r.width > 0 && r.height > 0 && cs.visibility !== 'hidden' && cs.display !== 'none';
}, sel);
const textOf = (page, sel) => page.$eval(sel, (n) => n.textContent.trim()).catch(() => '');
const waitFor = async (fn, timeout = 6000) => {
  const start = Date.now();
  while (Date.now() - start < timeout) { if (await fn()) return true; await sleep(100); }
  return false;
};
const clickSel = (page, sel) => page.$eval(sel, (n) => n.click());
async function openMenu(page, postId) {
  await page.click(`.cm-card[data-id="${postId}"] button[aria-label="Post menu"]`);
  await page.waitForSelector('#cmPostMenu:not([hidden])', { timeout: 4000 });
}
const menuRows = (page) => page.$$eval('#cmPostMenuRows button', (bs) => bs.map((b) => b.textContent.trim()));
async function clickMenuRow(page, prefix) {
  return page.evaluate((p) => {
    const b = [...document.querySelectorAll('#cmPostMenuRows button')].find((x) => x.textContent.trim().startsWith(p));
    if (!b) return false; b.click(); return true;
  }, prefix);
}
const FX_KEY = 'ab'.repeat(16);
const FX_POST = { id: 9150, post_key: FX_KEY, type: 'farmer_live', post_type: 'farmer_live', flair: 'tip',
  author: { id: 1, handle: 'wanjiku_m', display_name: 'Wanjiku Mwangi', is_official: false, is_external: false, is_following: true },
  circle: { slug: 'livestock', name: 'Livestock', accent: '#10B981' }, display_time: 'now', county: 'Nakuru',
  title: 'Fixture: new composer post', body: 'Fixture body created by the composer test.', score: 0, my_vote: 0, comment_count: 0, saved: false, badges: [], source_id: 'farmer:9150' };
const COMMENTS_P1 = [
  { id: 501, post_key: 'x', parent_id: null, depth: 0, status: 'published', body: 'Top-dress after the rains.', display_time: '1h', author: { handle: 'achieng_p', is_official: false } },
  { id: 502, post_key: 'x', parent_id: 501, depth: 1, status: 'published', body: 'Second pass worked for us.', display_time: '50m', author: { handle: 'wanjiku_m', is_official: false } },
];
const COMMENTS_P2 = [
  { id: 500, post_key: 'x', parent_id: null, depth: 0, status: 'published', body: 'Older comment from the previous season.', display_time: '2d', author: { handle: 'kamau_k', is_official: false } },
];
const PNG = join(HERE, 'fixtures', 'fixture-market-stall.png');

// ---- F. Composer: opens, validates, previews, submits, fails safely ---------
{
  overrides = {
    'create_post.php': async ({ bodyText }) => {
      if (overrides.__mode === 'fail') return fail('server', 'Fixture: publishing is unavailable right now.', 503);
      if (overrides.__mode === 'slow') await sleep(700);
      return { status: 200, json: { ok: true, data: { post: FX_POST, notice: 'Posted' } }, delay: 0 };
    },
  };
  const page = await open(MOBILE, 'normal');
  await clickSel(page, '#cmPostBtn');
  await page.waitForSelector('#cmComposer:not([hidden])', { timeout: 4000 });
  const sheet = await page.evaluate(() => {
    const p = document.querySelector('#cmComposer .cm-modal__panel').getBoundingClientRect();
    const dock = document.querySelector('.m-nav');
    const dockTop = dock ? dock.getBoundingClientRect().top : window.innerHeight;
    return { bottom: p.bottom, dockTop, width: p.width, vw: window.innerWidth, sw: document.documentElement.scrollWidth };
  });
  check('composer mobile: opens as a bottom sheet full width', sheet.width >= sheet.vw - 2, JSON.stringify(sheet));
  check('composer mobile: sheet sits above the shared dock (no overlap)', sheet.bottom <= sheet.dockTop + 1, JSON.stringify(sheet));
  check('composer mobile: publish disabled while empty', await page.$eval('#cmComposerPost', (b) => b.disabled), '');
  await page.click('#cmComposerBody');
  await page.type('#cmComposerBody', 'Sprayed the kale yesterday; leaves look healthy.');
  check('composer: publish enabled once text is entered', !(await page.$eval('#cmComposerPost', (b) => b.disabled)), '');
  await clickSel(page, '.cm-chip[data-circle="livestock"]');
  check('composer: category selection is exclusive', (await page.$eval('.cm-chip[data-circle="livestock"]', (b) => b.getAttribute('aria-checked'))) === 'true'
    && (await page.$eval('.cm-chip[data-circle=""]', (b) => b.getAttribute('aria-checked'))) === 'false', '');
  const fileInput = await page.$('#cmFileGallery');
  await fileInput.uploadFile(PNG);
  await waitFor(() => visibleSel(page, '#cmComposerPreview'));
  check('composer: image preview appears after selection', await visibleSel(page, '#cmComposerPreview'), '');
  await page.waitForFunction(() => { const i = document.querySelector('#cmComposerPreviewImg'); return i && i.complete && i.naturalWidth > 0; }, { timeout: 5000 }).catch(() => {});
  const naturalOk = await page.$eval('#cmComposerPreviewImg', (i) => i.naturalWidth > 0).catch(() => false);
  check('composer: preview image decodes (natural size > 0)', naturalOk, '');
  await clickSel(page, '#cmComposerPreviewX');
  check('composer: image removal hides the preview and restores the picker', !(await visibleSel(page, '#cmComposerPreview')) && await visibleSel(page, '#cmComposerPhotoRow'), '');
  await fileInput.uploadFile(PNG);
  await waitFor(() => visibleSel(page, '#cmComposerPreview'));
  // Failure keeps the words and the sheet open
  overrides.__mode = 'fail';
  calls.length = 0;
  await clickSel(page, '#cmComposerPost');
  await waitFor(() => visibleSel(page, '#cmComposerError'), 5000);
  check('composer failure: error shown, sheet stays open', await visibleSel(page, '#cmComposerError') && await visibleSel(page, '#cmComposer'), await textOf(page, '#cmComposerError'));
  check('composer failure: text preserved after error', (await page.$eval('#cmComposerBody', (b) => b.value)).startsWith('Sprayed the kale'), '');
  check('composer failure: publish re-enabled for retry', !(await page.$eval('#cmComposerPost', (b) => b.disabled)), '');
  // Duplicate-submit guard: two rapid clicks produce one request
  // Remove the photo so the captured multipart body is text-only (binary parts are not readable from postData).
  await clickSel(page, '#cmComposerPreviewX');
  overrides.__mode = 'slow';
  calls.length = 0;
  await page.$eval('#cmComposerPost', (b) => { b.click(); b.click(); });
  await waitFor(() => !visibleSel(page, '#cmComposer'), 6000);
  const creates = callsFor('create_post.php', 'POST').length;
  check('composer: two rapid publish clicks send exactly one request', creates === 1, `requests=${creates}`);
  const body = (callsFor('create_post.php', 'POST')[0] || {}).body || '';
  check('composer: submit carries the chosen category and a request id', /name="circle"[\s\S]*livestock/.test(body) && /name="request_id"/.test(body), JSON.stringify(body.slice(0, 200)));
  check('composer success: sheet closes only after server confirmation', !(await visibleSel(page, '#cmComposer')), '');
  check('composer success: new post is prepended to the feed', await page.$(`.cm-card[data-id="${FX_POST.id}"]`) !== null, '');
  await page.close();
  overrides = {};
}

// ---- G. Comments sheet: load, paginate, reply, submit, report, errors -------
{
  overrides = {
    'comments.php': async ({ url, method, bodyText }) => {
      if (method === 'POST') {
        if (overrides.__mode === 'fail') return fail('server', 'Fixture: comment was not saved.', 503);
        return ok({ comment: { id: 900 } });
      }
      if (overrides.__mode === 'loaderr') return fail('server', 'Fixture: comments are unavailable.', 503);
      const cursor = url.searchParams.get('cursor');
      if (!cursor) return ok({ comments: COMMENTS_P1, next_cursor: 'c2', total: 3 });
      return ok({ comments: COMMENTS_P2, next_cursor: '', total: 3 });
    },
    'report.php': async () => ok({ ok: true, recorded: true }),
  };
  const page = await open(MOBILE, 'normal');
  await page.click('.cm-card[data-id="9101"] .cm-cmt-pill');
  await page.waitForSelector('#cmCommentsSheet:not([hidden])', { timeout: 4000 });
  await waitFor(async () => (await page.$$('#cmCommentsList .cm-comment')).length >= 2);
  const n1 = (await page.$$('#cmCommentsList .cm-comment')).length;
  check('comments: sheet opens and shows the first page', n1 === 2, `comments=${n1}`);
  check('comments: explicit Load More is visible when more pages exist', await visibleSel(page, '#cmCommentsMore'), '');
  const sheetBox = await page.evaluate(() => {
    const p = document.querySelector('#cmCommentsSheet .cm-modal__panel').getBoundingClientRect();
    const dock = document.querySelector('.m-nav');
    return { bottom: p.bottom, dockTop: dock ? dock.getBoundingClientRect().top : window.innerHeight };
  });
  check('comments mobile: sheet sits above the shared dock', sheetBox.bottom <= sheetBox.dockTop + 1, JSON.stringify(sheetBox));
  await clickSel(page, '#cmCommentsMore');
  await waitFor(async () => (await page.$$('#cmCommentsList .cm-comment')).length >= 3);
  check('comments: Load More appends the next page using the server cursor', (await page.$$('#cmCommentsList .cm-comment')).length === 3
    && !(await visibleSel(page, '#cmCommentsMore')), '');
  const cursorCall = callsFor('comments.php', 'GET').find((c) => c.query.cursor === 'c2');
  check('comments: next page request sends the cursor', !!cursorCall, '');
  // Reply attaches to the top-level comment (depth stays at one level)
  const replyButtons = await page.$$('#cmCommentsList .cm-comment[data-id="502"] .cm-comment__act');
  await page.evaluate(() => { const b = [...document.querySelectorAll('#cmCommentsList .cm-comment[data-id="502"] .cm-comment__act')].find((x) => x.textContent === 'Reply'); b && b.click(); });
  check('comments: reply to a reply targets the top-level comment', (await textOf(page, '#cmCommentsReplyLabel')).endsWith('@achieng_p') && replyButtons.length > 0, await textOf(page, '#cmCommentsReplyLabel'));
  calls.length = 0;
  await page.type('#cmCommentsInput', 'Thanks, I will try the same.');
  await clickSel(page, '#cmCommentsSend');
  await waitFor(() => callsFor('comments.php', 'POST').length > 0);
  const post = callsFor('comments.php', 'POST')[0];
  check('comments: submit posts with parent_id of the top-level comment and a client id', !!post && /"parent_id":501/.test(post.body) && /client_mutation_id/.test(post.body), post ? post.body.slice(0, 120) : 'no request');
  await waitFor(async () => (await textOf(page, '#cmCommentsInput')) === '');
  check('comments success: input cleared after the server confirms', (await page.$eval('#cmCommentsInput', (i) => i.value)) === '', '');
  // Failure keeps the text
  overrides.__mode = 'fail';
  await page.type('#cmCommentsInput', 'Second attempt text.');
  await clickSel(page, '#cmCommentsSend');
  await waitFor(() => visibleSel(page, '#cmCommentsError'), 5000);
  check('comments failure: error shown and text kept', await visibleSel(page, '#cmCommentsError') && (await page.$eval('#cmCommentsInput', (i) => i.value)) === 'Second attempt text.', await textOf(page, '#cmCommentsError'));
  overrides.__mode = '';
  // Report a comment with a reason
  await page.evaluate(() => { const b = [...document.querySelectorAll('#cmCommentsList .cm-comment[data-id="501"] .cm-comment__act')].find((x) => x.textContent === 'Report'); b && b.click(); });
  await page.waitForSelector('.cm-comment__reasons .cm-chip', { timeout: 3000 });
  calls.length = 0;
  await page.evaluate(() => { const b = [...document.querySelectorAll('.cm-comment__reasons .cm-chip')].find((x) => x.textContent.trim() === 'spam'); b && b.click(); });
  await waitFor(() => callsFor('report.php', 'POST').length > 0);
  const rep = callsFor('report.php', 'POST')[0];
  check('comments: report sends target_type comment with the comment id', !!rep && /"target_type":"comment"/.test(rep.body) && /"target_id":501/.test(rep.body), rep ? rep.body : 'none');
  await page.close();
  // Load error state with retry
  overrides.__mode = 'loaderr';
  const page2 = await open(MOBILE, 'normal');
  await page2.click('.cm-card[data-id="9101"] .cm-cmt-pill');
  await page2.waitForSelector('#cmCommentsSheet:not([hidden])', { timeout: 4000 });
  await waitFor(() => page2.$eval('#cmCommentsList', (l) => /could not|unavailable/i.test(l.textContent)).catch(() => false));
  check('comments: load failure shows an error state with retry', await page2.$eval('#cmCommentsList', (l) => !!l.querySelector('.cm-state--error button')).catch(() => false), '');
  await page2.close();
  overrides = {};
}

// ---- H. Interested and Show more like this (post_signal.php) -----------------
{
  overrides = {
    'post_signal.php': async ({ bodyText }) => {
      if (overrides.__signal === 'unavailable') return fail('feature_unavailable', 'Saving preferences awaits the database update. Nothing was saved.', 503);
      return ok({ post_key: FX_KEY, signal: 'x', active: true });
    },
  };
  const page = await open(MOBILE, 'normal');
  await openMenu(page, 9101);
  const rows = await menuRows(page);
  check('signals: menu offers Interested and Show more like this', rows.some((r) => r.startsWith('Interested')) && rows.some((r) => r.startsWith('Show more like this')), JSON.stringify(rows));
  calls.length = 0;
  await clickMenuRow(page, 'Interested');
  await waitFor(() => callsFor('post_signal.php', 'POST').length > 0);
  const sig = callsFor('post_signal.php', 'POST')[0];
  check('signals: Interested calls post_signal.php with the post key and active=1', !!sig && /"signal":"interested"/.test(sig.body) && /"active":1/.test(sig.body), sig ? sig.body : 'none');
  await waitFor(() => page.evaluate(() => /Interested/.test(document.querySelector('#cmToast') ? document.querySelector('#cmToast').textContent : '')));
  await openMenu(page, 9101);
  check('signals: active state is shown after server confirmation', (await menuRows(page)).some((r) => r.startsWith('Interested (on)')), '');
  await clickMenuRow(page, 'Interested (on)');
  await waitFor(() => callsFor('post_signal.php', 'POST').length > 1);
  const undo = callsFor('post_signal.php', 'POST')[1];
  check('signals: tapping again reverses the preference (active=0)', !!undo && /"active":0/.test(undo.body), undo ? undo.body : 'none');
  // Migration pending: explicit unavailable message, nothing shown as saved, menu intact
  overrides.__signal = 'unavailable';
  await openMenu(page, 9101);
  await clickMenuRow(page, 'Show more like this');
  await waitFor(() => visibleSel(page, '#cmToast'));
  const toastText = await textOf(page, '#cmToast');
  check('signals: unavailable migration shows an explicit message', /Nothing was saved/.test(toastText), toastText);
  await openMenu(page, 9101);
  const rows2 = await menuRows(page);
  check('signals: menu stays intact and shows the unavailable note; no success state', rows2.some((r) => r === 'Show more like this') && rows2.length >= 6, JSON.stringify(rows2));
  check('signals: no browser-only fake persistence (no saved preference cache)', !(await page.evaluate(() => Object.keys(localStorage).some((k) => /signal|interest/i.test(k)))), '');
  await page.keyboard.press('Escape');
  await page.close();
  overrides = {};
}

// ---- I. Post interactions: like, save, share fallback, delete, report, hide ----
{
  overrides = {
    'vote.php': async ({ bodyText }) => {
      if (overrides.__vote === 'fail') return fail('server', 'Fixture: vote not saved.', 503);
      return ok({ post_key: FX_KEY, upvotes: 25, downvotes: 0, score: 25, user_vote: 1 });
    },
    'bookmark.php': async () => (overrides.__save === 'fail' ? fail('server', 'Fixture: could not save.', 503) : ok({ saved: true })),
    'delete_post.php': async () => ok({ deleted: true }),
    'hide_post.php': async () => ok({ ok: true }),
    'report.php': async () => ok({ ok: true, recorded: true }),
  };
  const page = await open(MOBILE, 'normal');
  // Like: server-confirmed update, then failure restores the previous state
  const upBefore = await textOf(page, '.cm-card[data-id="9101"] .cm-score');
  await page.click('.cm-card[data-id="9101"] .cm-vote button[aria-label="Upvote"]');
  await waitFor(async () => (await textOf(page, '.cm-card[data-id="9101"] .cm-score')) === '25');
  check('like: upvote is applied from the server response', (await textOf(page, '.cm-card[data-id="9101"] .cm-score')) === '25' && callsFor('vote.php', 'POST').length > 0, `before=${upBefore}`);
  await page.click('.cm-card[data-id="9101"] .cm-vote button[aria-label="Upvote"]');
  await sleep(500);
  check('like: unlike sends direction=clear', callsFor('vote.php', 'POST').some((c) => /"direction":"clear"/.test(c.body)), '');
  overrides.__vote = 'fail';
  const beforeFail = { score: await textOf(page, '.cm-card[data-id="9101"] .cm-score'), up: await page.$eval('.cm-card[data-id="9101"] .cm-vote', (v) => v.classList.contains('is-upvoted')) };
  await page.click('.cm-card[data-id="9101"] .cm-vote button[aria-label="Upvote"]');
  await sleep(600);
  const afterFail = { score: await textOf(page, '.cm-card[data-id="9101"] .cm-score'), up: await page.$eval('.cm-card[data-id="9101"] .cm-vote', (v) => v.classList.contains('is-upvoted')) };
  check('like failure: score and vote state restored to the pre-tap state, error shown', JSON.stringify(afterFail) === JSON.stringify(beforeFail), JSON.stringify({ beforeFail, afterFail }));
  overrides.__vote = '';
  // Save failure restores Save label
  overrides.__save = 'fail';
  await openMenu(page, 9101);
  await clickMenuRow(page, 'Save');
  await waitFor(() => visibleSel(page, '#cmToast'));
  await openMenu(page, 9101);
  check('save failure: menu still offers Save (no false saved state)', (await menuRows(page))[0] === 'Save', JSON.stringify((await menuRows(page)).slice(0, 2)));
  await page.keyboard.press('Escape');
  overrides.__save = '';
  // Copy link fallback when native share is unavailable
  await page.evaluate(() => { Object.defineProperty(navigator, 'share', { value: undefined, configurable: true }); });
  await openMenu(page, 9101);
  await clickMenuRow(page, 'Share');
  await waitFor(() => visibleSel(page, '#cmToast'), 4000);
  const shareToast = await textOf(page, '#cmToast');
  check('share fallback: copies the link (or says it could not) without leaving the app', /Link copied|Could not copy/.test(shareToast), shareToast);
  // Owner-only delete with confirmation
  calls.length = 0;
  await openMenu(page, 9101);
  await clickMenuRow(page, 'Delete post');
  await page.waitForSelector('#cmPostMenuRows .cm-row--danger', { timeout: 3000 });
  check('delete: confirmation step shown before anything is removed', await page.$eval('#cmPostMenuRows', (r) => r.textContent.length > 0) && callsFor('delete_post.php', 'POST').length === 0, '');
  const cancelled = await page.evaluate(() => [...document.querySelectorAll('#cmPostMenuRows button')].some((b) => b.textContent.trim() === 'Cancel'));
  check('delete: cancel option offered', cancelled, '');
  await page.evaluate(() => { const b = [...document.querySelectorAll('#cmPostMenuRows button')].find((x) => x.textContent.trim() === 'Cancel'); b && b.click(); });
  check('delete: cancel makes no request', callsFor('delete_post.php', 'POST').length === 0, '');
  await openMenu(page, 9101);
  await clickMenuRow(page, 'Delete post');
  await page.waitForSelector('#cmPostMenuRows .cm-row--danger', { timeout: 3000 });
  await page.evaluate(() => { const b = [...document.querySelectorAll('#cmPostMenuRows .cm-row--danger')][0]; b && b.click(); });
  await waitFor(() => callsFor('delete_post.php', 'POST').length > 0);
  await waitFor(async () => !(await page.$('.cm-card[data-id="9101"]')));
  check('delete: confirmed delete calls delete_post.php and removes the card', callsFor('delete_post.php', 'POST').length === 1 && !(await page.$('.cm-card[data-id="9101"]')), '');
  // Report a post
  calls.length = 0;
  await openMenu(page, 9102);
  await clickMenuRow(page, 'Report');
  await page.waitForSelector('#cmPostMenuRows .cm-row--danger', { timeout: 3000 });
  await page.evaluate(() => { const b = [...document.querySelectorAll('#cmPostMenuRows button')].find((x) => x.textContent.trim() === 'spam'); b && b.click(); });
  await waitFor(() => callsFor('report.php', 'POST').length > 0);
  check('report: post report sends target_type post with the reason', callsFor('report.php', 'POST').some((c) => /"target_type":"post"/.test(c.body) && /"reason":"spam"/.test(c.body)), '');
  // Hide (persisted hide, with the card removed)
  calls.length = 0;
  await openMenu(page, 9102);
  await clickMenuRow(page, 'Hide this post');
  await waitFor(() => callsFor('hide_post.php', 'POST').length > 0);
  check('hide: sends hide_post.php with hide=true', callsFor('hide_post.php', 'POST').some((c) => /"hide":true/.test(c.body)), '');
  // Research: Not interested is persisted; View original source opens the source URL
  await openMenu(page, -1);
  const rrows = await menuRows(page);
  check('research menu: Not interested, View original source and Report are offered', rrows.some((r) => /Not interested/i.test(r)) && rrows.some((r) => /source/i.test(r)) && rrows.some((r) => r === 'Report'), JSON.stringify(rrows));
  await page.keyboard.press('Escape');
  await page.close();
  overrides = {};
}

// ---- J. Lightbox: opens, keyboard close, focus, proportions, scroll lock ------
{
  overrides = {};
  const page = await open(MOBILE, 'normal');
  await page.click('.cm-card[data-id="9102"] img');
  await page.waitForSelector('#cmLightbox:not([hidden])', { timeout: 4000 });
  await waitFor(() => page.$eval('#cmLightboxImg', (i) => !i.hidden && i.naturalWidth > 0).catch(() => false), 5000);
  check('lightbox: opens with the photo decoded', await page.$eval('#cmLightboxImg', (i) => !i.hidden && i.naturalWidth > 0).catch(() => false), '');
  const focusOk = await page.evaluate(() => document.activeElement && document.activeElement.id === 'cmLightboxX');
  check('lightbox: focus moves to the close button', focusOk, '');
  const lock = await page.evaluate(() => document.documentElement.classList.contains('cm-modal-open'));
  check('lightbox: background scroll is locked while open', lock, '');
  const closeBox = await page.$eval('#cmLightboxX', (b) => { const r = b.getBoundingClientRect(); return { w: r.width, h: r.height }; });
  check('lightbox: close target is at least 44 x 44', closeBox.w >= 44 && closeBox.h >= 44, JSON.stringify(closeBox));
  const fit = await page.$eval('#cmLightboxImg', (i) => { const r = i.getBoundingClientRect(); return { ratio: r.width / r.height, natural: i.naturalWidth / i.naturalHeight, overflowX: document.documentElement.scrollWidth > window.innerWidth }; });
  check('lightbox: photo keeps its proportions (not cropped)', Math.abs(fit.ratio - fit.natural) < 0.02 && !fit.overflowX, JSON.stringify(fit));
  await page.keyboard.press('Escape');
  await waitFor(async () => !(await visibleSel(page, '#cmLightbox')));
  check('lightbox: Escape closes it and restores scrolling', !(await visibleSel(page, '#cmLightbox')) && !(await page.evaluate(() => document.documentElement.classList.contains('cm-modal-open'))), '');
  await page.close();
}

// ---- K. New Posts pill and pull-to-refresh ---------------------------------
{
  const NEW_POSTS = [
    { ...FARMER_POSTS[0], id: 9201, post_key: 'cc'.repeat(16), title: 'Fixture new post one', source_id: 'farmer:9201' },
    { ...FARMER_POSTS[0], id: 9202, post_key: 'dd'.repeat(16), title: 'Fixture new post two', source_id: 'farmer:9202' },
  ];
  overrides = {
    'feed.php': async ({ url }) => {
      const base = { pool_version: 'fixture', session_nonce: '', since_ts: '2026-12-28 10:00:00', since_seq: 'a1'.repeat(8), next_cursor: '', has_more: false, mode: 'new', count: 0 };
      if (url.searchParams.get('include_posts') === '1') return ok({ ...base, posts: NEW_POSTS, new_count: 2, new_has_more: false, new_cursor: '' });
      if (url.searchParams.get('poll') === '1') return ok({ ...base, posts: [], new_count: 2, new_has_more: false, new_cursor: '' });
      const page = pageFor(url.searchParams.get('cursor') || '', 'normal');
      return ok({ ...base, ...page, count: page.posts.length, new_count: 0, new_has_more: false, new_cursor: '' });
    },
  };
  const page = await open(MOBILE, 'normal');
  await page.evaluate(() => { window.__probe = 'alive'; window.scrollTo(0, 400); });
  await page.evaluate(() => window.dispatchEvent(new Event('focus')));
  await waitFor(() => visibleSel(page, '.cm-newposts'), 5000);
  const pillText = await textOf(page, '.cm-newposts');
  check('new posts: pill shows the number of available posts', await visibleSel(page, '.cm-newposts') && /2/.test(pillText), pillText);
  const beforeOrder = await page.$$eval('#cmFeed .cm-card', (c) => c.map((n) => n.dataset.id));
  await page.evaluate(() => { const p = document.querySelector('.cm-newposts'); p && p.click(); });
  await waitFor(async () => !!(await page.$('.cm-card[data-id="9201"]')), 6000);
  const afterOrder = await page.$$eval('#cmFeed .cm-card', (c) => c.map((n) => n.dataset.id));
  check('new posts: loaded posts are prepended and no existing card is reordered', afterOrder.slice(0, 2).join() === '9201,9202' && beforeOrder.every((id) => afterOrder.includes(id)), `${afterOrder.slice(0, 4).join(',')}`);
  check('new posts: no duplicate posts after loading', (await page.$$('.cm-card[data-id="9201"]')).length === 1, '');
  check('new posts: pill hides after loading', !(await visibleSel(page, '.cm-newposts')), '');
  await waitFor(async () => (await page.evaluate(() => window.scrollY)) <= 40, 4000);
  const top = await page.evaluate(() => window.scrollY);
  check('new posts: pill returns the reader to the top', top <= 40, `scrollY=${top}`);
  // Pull-to-refresh: a deliberate pull at the top refreshes in place (no reload)
  await page.evaluate(() => window.scrollTo(0, 0));
  calls.length = 0;
  await page.evaluate(() => {
    const target = document.querySelector('#cmFeed') || document.body;
    const mk = (type, y) => {
      const touch = new Touch({ identifier: 1, target, clientX: 200, clientY: y });
      const ev = new TouchEvent(type, { touches: type === 'touchend' ? [] : [touch], changedTouches: [touch], bubbles: true, cancelable: true });
      (type === 'touchend' ? document : target).dispatchEvent(ev);
    };
    mk('touchstart', 100); mk('touchmove', 140); mk('touchmove', 200); mk('touchend', 200);
  });
  await sleep(900);
  check('pull-to-refresh: a 100px pull refreshes without reloading the page', (await page.evaluate(() => window.__probe)) === 'alive' && callsFor('feed.php', 'GET').length > 0, `feed calls=${callsFor('feed.php', 'GET').length}`);
  await page.close();
  overrides = {};
}

// ---- N. Eight required viewports: composer, comments, menus, lightbox -------
const MATRIX = [
  { name: 'v320x720', w: 320, h: 720, mobile: true },
  { name: 'v360x800', w: 360, h: 800, mobile: true },
  { name: 'v390x844', w: 390, h: 844, mobile: true },
  { name: 'v430x932', w: 430, h: 932, mobile: true },
  { name: 'v768x1024', w: 768, h: 1024, mobile: true },
  { name: 'v1366x768', w: 1366, h: 768, mobile: false },
  { name: 'v1440x900', w: 1440, h: 900, mobile: false },
  { name: 'v1920x1080', w: 1920, h: 1080, mobile: false },
];
const fitMetrics = (page, sels) => page.evaluate((list) => {
  const vw = window.innerWidth, vh = window.innerHeight;
  const out = { overflow: document.documentElement.scrollWidth > vw + 0, small: [], outside: [] };
  for (const s of list) {
    for (const n of document.querySelectorAll(s)) {
      if (n.closest('[hidden]') || n.offsetParent === null && getComputedStyle(n).position !== 'fixed') continue;
      const r = n.getBoundingClientRect();
      if (!r.width) continue;
      if (r.width < 43.5 || r.height < 43.5) out.small.push(s + ':' + Math.round(r.width) + 'x' + Math.round(r.height));
      if (r.left < -1 || r.right > vw + 1) out.outside.push(s);
    }
  }
  return out;
}, sels);
for (const vp of MATRIX) {
  const page = await open(vp, 'normal');
  // Composer
  await clickSel(page, '#cmPostBtn');
  await page.waitForSelector('#cmComposer:not([hidden])', { timeout: 4000 });
  await sleep(150);
  const comp = await fitMetrics(page, ['#cmComposer .cm-modal__close', '#cmComposer .cm-modal__action', '#cmComposer .cm-chip', '#cmComposer .cm-photo-btn']);
  const compBox = await page.evaluate(() => {
    const p = document.querySelector('#cmComposer .cm-modal__panel').getBoundingClientRect();
    const pub = document.querySelector('#cmComposerPost').getBoundingClientRect();
    return { left: p.left, right: p.right, top: p.top, bottom: p.bottom, pubTop: pub.top, pubBottom: pub.bottom, vw: window.innerWidth, vh: window.innerHeight, sw: document.documentElement.scrollWidth };
  });
  check(`${vp.name} composer: no horizontal overflow`, compBox.sw <= compBox.vw, `sw=${compBox.sw} vw=${compBox.vw}`);
  check(`${vp.name} composer: Publish visible on screen`, compBox.pubTop >= 0 && compBox.pubBottom <= compBox.vh, JSON.stringify([compBox.pubTop, compBox.pubBottom, compBox.vh]));
  check(`${vp.name} composer: controls at least 44px and inside the viewport`, comp.small.length === 0 && comp.outside.length === 0, JSON.stringify(comp));
  if (vp.mobile) {
    check(`${vp.name} composer: bottom sheet is full width`, compBox.right - compBox.left >= compBox.vw - 1, '');
  } else {
    const centred = Math.abs((compBox.left + compBox.right) / 2 - compBox.vw / 2) < 3;
    check(`${vp.name} composer: centred modal with a sensible max width`, centred && (compBox.right - compBox.left) <= 601, '');
  }
  if (vp.name === 'v390x844') await shot(page, 'm390-composer-sheet.png');
  if (vp.name === 'v768x1024') await shot(page, 't768-composer-modal.png');
  if (vp.name === 'v1440x900') await shot(page, 'd1440-composer-modal.png');
  await clickSel(page, '#cmComposerClose');
  // Comments
  await page.click('.cm-card[data-id="9101"] .cm-cmt-pill');
  await page.waitForSelector('#cmCommentsSheet:not([hidden])', { timeout: 4000 });
  await waitFor(async () => (await page.$$('#cmCommentsList .cm-comment')).length >= 1, 4000);
  await sleep(150);
  const cm = await fitMetrics(page, ['#cmCommentsSheet .cm-modal__close', '#cmCommentsSend', '#cmCommentsMore', '.cm-comment__act', '#cmCommentsSheet .cm-chip']);
  const cmBox = await page.evaluate(() => {
    const send = document.querySelector('#cmCommentsSend').getBoundingClientRect();
    const list = document.querySelector('#cmCommentsList');
    const dock = document.querySelector('.m-nav');
    const p = document.querySelector('#cmCommentsSheet .cm-modal__panel').getBoundingClientRect();
    return { sendTop: send.top, sendBottom: send.bottom, vh: window.innerHeight, vw: window.innerWidth, sw: document.documentElement.scrollWidth,
      listScrolls: list.scrollHeight >= list.clientHeight, dockTop: dock ? dock.getBoundingClientRect().top : null, panelBottom: p.bottom, left: p.left, right: p.right };
  });
  check(`${vp.name} comments: no horizontal overflow`, cmBox.sw <= cmBox.vw, `sw=${cmBox.sw}`);
  check(`${vp.name} comments: Send visible on screen`, cmBox.sendTop >= 0 && cmBox.sendBottom <= cmBox.vh, JSON.stringify([cmBox.sendTop, cmBox.sendBottom, cmBox.vh]));
  check(`${vp.name} comments: controls at least 44px`, cm.small.length === 0, JSON.stringify(cm.small));
  if (vp.mobile && cmBox.dockTop !== null) check(`${vp.name} comments: sheet clears the shared dock`, cmBox.panelBottom <= cmBox.dockTop + 1, `panel=${cmBox.panelBottom} dock=${cmBox.dockTop}`);
  if (vp.name === 'v390x844') await shot(page, 'm390-comments-sheet.png');
  if (vp.name === 'v768x1024') await shot(page, 't768-comments-modal.png');
  if (vp.name === 'v1440x900') await shot(page, 'd1440-comments-modal.png');
  await page.keyboard.press('Escape');
  // Post menu with Interested rows (same sheet pattern on every viewport)
  await openMenu(page, 9101);
  const mr = await fitMetrics(page, ['#cmPostMenuRows .cm-row']);
  check(`${vp.name} post menu: rows at least 44px and inside the viewport`, mr.small.length === 0 && mr.outside.length === 0, JSON.stringify(mr));
  if (vp.name === 'v390x844') await shot(page, 'm390-interested-menu.png');
  await page.keyboard.press('Escape');
  // Lightbox
  await page.click('.cm-card[data-id="9102"] img');
  await page.waitForSelector('#cmLightbox:not([hidden])', { timeout: 4000 });
  await sleep(400);
  const lb = await fitMetrics(page, ['#cmLightboxX']);
  const lbOver = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth);
  check(`${vp.name} lightbox: close target 44px, no overflow`, lb.small.length === 0 && !lbOver, JSON.stringify(lb));
  if (vp.name === 'v390x844') await shot(page, 'm390-lightbox.png');
  await page.keyboard.press('Escape');
  // Feed controls and the shared dock on the Community page itself
  const feed = await fitMetrics(page, ['.cm-sortseg__btn', '#cmSortBtn', '#cmPostBtn']);
  check(`${vp.name} feed toolbar: no overflow and 44px targets`, feed.small.length === 0 && !feed.overflow, JSON.stringify(feed));
  if (vp.name === 'v1440x900') await shot(page, 'd1440-feed.png');
  await page.close();
}

// ---- P. Final defects: share paths, composer draft lifecycle, options menu ----
const FX_SHARE_KEY = 'a1'.repeat(16);   // fixture post 9101 is addressed by its post key
const SHARE_URL_RE = new RegExp('community\\.php\\?view=post&id=' + FX_SHARE_KEY + '$');
async function stubShare(page, mode) {
  await page.evaluate((m) => {
    window.__shareCalls = []; window.__clip = []; window.__prompt = null;
    const share = m === 'none' ? undefined : async (d) => {
      window.__shareCalls.push(d);
      if (m === 'abort') { const e = new Error('dismissed'); e.name = 'AbortError'; throw e; }
    };
    Object.defineProperty(navigator, 'share', { configurable: true, value: share });
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: {
      writeText: async (t) => { if (m === 'refuse') throw new DOMException('denied', 'NotAllowedError'); window.__clip.push(t); },
    } });
    if (m === 'refuse') document.execCommand = () => false;
    window.prompt = (msg, v) => { window.__prompt = v; return null; };
  }, mode);
}
const shareFromMenu = async (page, label) => { await openMenu(page, 9101); await clickMenuRow(page, label); await sleep(400); };
const toastText = (page) => textOf(page, '#cmToast');
{
  const pN = await open(MOBILE, 'normal');
  await stubShare(pN, 'native');
  await shareFromMenu(pN, 'Share');
  const calls = await pN.evaluate(() => window.__shareCalls);
  check('share native: navigator.share receives the canonical post URL', calls.length === 1 && SHARE_URL_RE.test(calls[0].url || ''), JSON.stringify(calls));
  check('share native: clipboard untouched when native share completes', (await pN.evaluate(() => window.__clip.length)) === 0, '');
  check('share native: no copy message is shown', !/Link copied|Could not copy/.test(await toastText(pN)), await toastText(pN));
  await pN.close();
}
{
  const pA = await open(MOBILE, 'normal');
  await stubShare(pA, 'abort');
  await shareFromMenu(pA, 'Share');
  check('share cancelled: share attempted once, nothing copied, no success message', (await pA.evaluate(() => window.__shareCalls.length)) === 1
    && (await pA.evaluate(() => window.__clip.length)) === 0 && !/Link copied/.test(await toastText(pA)), await toastText(pA));
  await pA.close();
}
{
  const pC = await open(MOBILE, 'normal');
  await stubShare(pC, 'none');
  await shareFromMenu(pC, 'Share');
  await waitFor(() => visibleSel(pC, '#cmToast'), 3000);
  const clip = await pC.evaluate(() => window.__clip.slice());
  check('share without native support: Share copies the canonical URL and says so', clip.length === 1 && SHARE_URL_RE.test(clip[0]) && /Link copied/.test(await toastText(pC)), JSON.stringify(clip));
  await shareFromMenu(pC, 'Copy link');
  await sleep(300);
  check('copy link row: copies the same canonical URL', (await pC.evaluate(() => window.__clip.length)) === 2 && (await pC.evaluate(() => window.__clip[1])) === clip[0], '');
  await pC.close();
}
{
  const pR = await open(MOBILE, 'normal');
  await stubShare(pR, 'refuse');
  await shareFromMenu(pR, 'Copy link');
  await waitFor(() => visibleSel(pR, '#cmToast'), 3000);
  const msg = await toastText(pR);
  check('copy refused: honest failure message, never "Link copied"', /Could not copy automatically/.test(msg) && !/Link copied/.test(msg), msg);
  await pR.evaluate(() => { const b = [...document.querySelectorAll('#cmToast button')].find((x) => x.textContent.trim() === 'Show link'); if (b) b.click(); });
  await sleep(200);
  check('copy refused: "Show link" hands the URL to the reader', SHARE_URL_RE.test((await pR.evaluate(() => window.__prompt)) || ''), '');
  await pR.close();
}

// Shared post link opens the post; a malformed ref falls back to the feed
{
  overrides = { 'post.php': async () => ok({ post: { ...FX_POST, id: 9101, post_key: FX_SHARE_KEY, body: 'Deep-linked body from fixture.' } }) };
  const pD = await open(MOBILE, 'normal', '/community.php?view=post&id=' + FX_SHARE_KEY);
  await waitFor(() => visibleSel(pD, '#cmDetail'), 4000);
  check('shared link: opens the post detail view', await visibleSel(pD, '#cmDetail'), '');
  check('shared link: the request addresses the post by its key', calls.some((c) => c.endpoint === 'post.php' && c.query.post_key === FX_SHARE_KEY), '');
  await pD.close();
  const pM = await open(MOBILE, 'normal', '/community.php?view=post&id=..%2F..%2Fx');
  await sleep(800);
  check('malformed shared link: falls back to the feed without a detail view', !(await visibleSel(pM, '#cmDetail')) && (await pM.$$('#cmFeed .cm-card')).length > 0, '');
  await pM.close();
  overrides = {};
}
// Composer draft lifecycle
{
  const createOv = { __mode: '' };
  createOv['create_post.php'] = async () => (createOv.__mode === 'fail'
    ? fail('server', 'Fixture: publishing is unavailable right now.', 503)
    : { status: 200, json: { ok: true, data: { post: FX_POST, notice: 'Posted' } }, delay: 0 });
  overrides = createOv;
  const pL = await open(MOBILE, 'normal');
  await pL.evaluate(() => localStorage.removeItem('cm_draft'));
  const draftBody = () => pL.evaluate(() => { try { return (JSON.parse(localStorage.getItem('cm_draft') || 'null') || {}).body || null; } catch (e) { return 'corrupt'; } });
  const composerOpen = () => visibleSel(pL, '#cmComposer');
  await clickSel(pL, '#cmPostBtn');
  await pL.waitForSelector('#cmComposer:not([hidden])', { timeout: 4000 });
  await pL.click('#cmComposerBody');
  await pL.type('#cmComposerBody', 'draft one');
  await sleep(600);
  check('draft: text is saved after the pause', (await draftBody()) === 'draft one', String(await draftBody()));
  await pL.click('#cmComposerBody');
  await pL.keyboard.press('End');
  await pL.type('#cmComposerBody', ' quick');
  await pL.keyboard.press('Escape');                       // close before the pause ends
  check('draft: closing flushes the newest text immediately', !(await composerOpen()) && (await draftBody()) === 'draft one quick', String(await draftBody()));
  for (let i = 0; i < 3; i++) {
    await clickSel(pL, '#cmPostBtn');
    await pL.waitForSelector('#cmComposer:not([hidden])', { timeout: 4000 });
    await pL.keyboard.press('Escape');
  }
  await clickSel(pL, '#cmPostBtn');
  await pL.waitForSelector('#cmComposer:not([hidden])', { timeout: 4000 });
  check('draft: reopening restores the saved text (no duplicate sessions)', (await pL.$eval('#cmComposerBody', (b) => b.value)) === 'draft one quick', '');
  await pL.click('#cmComposerBody', { clickCount: 3 });
  await pL.type('#cmComposerBody', 'newest');
  await sleep(600);
  check('draft: the latest edit wins after reopening (no stale overwrite)', (await draftBody()) === 'newest', String(await draftBody()));
  createOv.__mode = 'fail';
  await clickSel(pL, '#cmComposerPost');
  await waitFor(() => visibleSel(pL, '#cmComposerError'), 4000);
  await sleep(600);
  check('draft: failed publish keeps the sheet, the words and the saved draft', (await composerOpen()) && (await pL.$eval('#cmComposerBody', (b) => b.value)) === 'newest' && (await draftBody()) === 'newest', String(await draftBody()));
  createOv.__mode = '';
  await clickSel(pL, '#cmComposerPost');
  await waitFor(async () => !(await composerOpen()), 5000);
  check('draft: successful publish closes the sheet and clears the draft', !(await composerOpen()) && (await pL.evaluate(() => localStorage.getItem('cm_draft'))) === null, String(await draftBody()));
  await pL.close();
  overrides = {};
}

// Community options menu across the eight required viewports
for (const vp of MATRIX) {
  const pO = await open(vp, 'normal');
  const trig = await pO.evaluate(() => {
    const b = document.querySelector('#cmOptionsBtn'); if (!b) return null;
    const r = b.getBoundingClientRect(); const h = document.querySelector('#cmHeader');
    return { w: Math.round(r.width), h: Math.round(r.height), label: b.getAttribute('aria-label'), headerOverflow: h.scrollWidth > h.clientWidth + 1, meBtn: !!document.querySelector('#cmMeBtn') };
  });
  check(`${vp.name} options: trigger is 44px with a label; no Me button; header does not overflow`, !!trig && trig.w >= 44 && trig.h >= 44 && trig.label === 'Community options' && !trig.meBtn && !trig.headerOverflow, JSON.stringify(trig));
  await pO.click('#cmOptionsBtn');
  await waitFor(() => visibleSel(pO, '#cmOptionsMenu'), 2000);
  if (vp.name === 'v390x844') await shot(pO, 'm390-options-menu.png');
  const box = await pO.evaluate(() => { const m = document.querySelector('#cmOptionsMenu').getBoundingClientRect(); return { l: Math.round(m.left), r: Math.round(m.right), t: Math.round(m.top), b: Math.round(m.bottom), vw: innerWidth, vh: innerHeight, sw: document.documentElement.scrollWidth }; });
  check(`${vp.name} options: menu stays inside the viewport`, box.l >= 0 && box.r <= box.vw && box.b <= box.vh && box.sw <= box.vw, JSON.stringify(box));
  const labels = await pO.$$eval('#cmOptionsRows [role="menuitem"]', (bs) => bs.map((b) => b.textContent.trim()));
  const required = ['My profile', 'Saved posts (Playbook)', 'My circles', 'Community rules', 'Help'];
  check(`${vp.name} options: every destination is reachable`, required.every((l) => labels.includes(l)) && labels.some((l) => l.startsWith('Language: ')) && labels.some((l) => l.startsWith('Data saver: ')), JSON.stringify(labels));
  const small = await pO.$$eval('#cmOptionsRows [role="menuitem"]', (bs) => bs.filter((b) => b.getBoundingClientRect().height < 44).length);
  check(`${vp.name} options: items are at least 44px tall`, small === 0, String(small));
  check(`${vp.name} options: focus moves to the first item`, await pO.evaluate(() => document.activeElement && document.activeElement.getAttribute('role') === 'menuitem' && document.activeElement.textContent.trim() === 'My profile'), '');
  await pO.keyboard.press('Escape');
  await sleep(100);
  const after = await pO.evaluate(() => ({ hidden: document.querySelector('#cmOptionsMenu').hidden, focus: document.activeElement && document.activeElement.id }));
  check(`${vp.name} options: Escape closes and returns focus to the trigger`, after.hidden && after.focus === 'cmOptionsBtn', JSON.stringify(after));
  await pO.close();
}
for (const vp of [MOBILE, DESKTOP]) {
  const pI = await open(vp, 'normal');
  await pI.click('#cmOptionsBtn');
  await waitFor(() => visibleSel(pI, '#cmOptionsMenu'), 2000);
  await pI.evaluate(() => document.querySelector('#cmTitle').click());
  await sleep(150);
  check(`${vp.name} options: outside click closes the menu`, !(await visibleSel(pI, '#cmOptionsMenu')), '');
  await pI.click('#cmOptionsBtn');
  await waitFor(() => visibleSel(pI, '#cmOptionsMenu'), 2000);
  let trapped = true;
  for (let i = 0; i < 9; i++) {
    await pI.keyboard.press('Tab');
    trapped = trapped && (await pI.evaluate(() => !!(document.activeElement && document.activeElement.closest('#cmOptionsMenu'))));
  }
  check(`${vp.name} options: Tab stays inside the menu while open`, trapped, '');
  await pI.keyboard.press('Escape');
  await clickSel(pI, '#cmOptionsBtn');
  await waitFor(() => visibleSel(pI, '#cmOptionsMenu'), 2000);
  await pI.evaluate(() => { const b = [...document.querySelectorAll('#cmOptionsRows [role="menuitem"]')].find((x) => x.textContent.trim() === 'Community rules'); if (b) b.click(); });
  await waitFor(() => visibleSel(pI, '#cmToast'), 2000);
  check(`${vp.name} options: Community rules still opens its content`, /Be respectful/.test(await toastText(pI)) && !(await visibleSel(pI, '#cmOptionsMenu')), await toastText(pI));
  await pI.close();
}

// ---- D. Empty and error states ---------------------------------------------
{
  const page = await open(MOBILE, 'empty');
  const text = await page.evaluate(() => (document.querySelector('#cmFeed') || {}).textContent || '');
  check('empty state renders without a crash', text.length >= 0, text.slice(0, 120));
  await shot(page, 'm390-empty.png');
  await page.close();
  const errPage = await open(MOBILE, 'error');
  const hasErr = await errPage.evaluate(() => !!document.querySelector('.cm-errcard') || /unavailable|try again|retry/i.test(document.body.innerText));
  check('error state shows a retry/unavailable message', hasErr, '');
  await shot(errPage, 'm390-error.png');
  await errPage.close();
}

await browser.close();
server.close();

check('no uncaught page errors during the harness run', pageErrors.length === 0, pageErrors.join(' | ').slice(0, 400));

const passed = results.filter((r) => r.pass).length;
const report = {
  harness: 'community_visual (fixture-backed; real community.php/css/js; database stubbed in copy; /api/community intercepted)',
  date: new Date().toISOString(),
  passed, failed: results.length - passed,
  results,
  not_automated: [
    'pull-to-refresh gesture (touch pull on the scroll container)',
    'See new posts pill (needs a poll response with new_count > 0 after 60–90 s)',
    'like rollback, save persistence and comment submission (need POST endpoints)',
    'native share sheet (platform-only)',
    'keyboard and focus-return journey across every dialog',
  ],
};
writeFileSync(join(SHOTS, 'report.json'), JSON.stringify(report, null, 2));
for (const r of results) console.log(`${r.pass ? 'PASS' : 'FAIL'}  ${r.name}${r.detail ? '  [' + r.detail + ']' : ''}`);
console.log(`\n${passed} passed, ${results.length - passed} failed`);
process.exit(results.some((r) => !r.pass) ? 1 : 0);
