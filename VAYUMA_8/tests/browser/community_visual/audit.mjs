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


// ---- Audit body ---------------------------------------------------------------------------
// Nine viewports, axe-core (WCAG 2.2 A/AA), layout and touch-target measurement, screenshots,
// performance timings, and Lighthouse (mobile and desktop). Fixture-backed: the same render and
// the same fixture API responses as the harness. A static server answers /api/community/*.
const AUDIT_VIEWPORTS = [
  { name: 'v320x720', w: 320, h: 720, mobile: true },
  { name: 'v360x800', w: 360, h: 800, mobile: true },
  { name: 'v390x844', w: 390, h: 844, mobile: true },
  { name: 'v430x932', w: 430, h: 932, mobile: true },
  { name: 'v768x1024', w: 768, h: 1024, mobile: true },
  { name: 'v1024x768', w: 1024, h: 768, mobile: false },
  { name: 'v1366x768', w: 1366, h: 768, mobile: false },
  { name: 'v1440x900', w: 1440, h: 900, mobile: false },
  { name: 'v1920x1080', w: 1920, h: 1080, mobile: false },
];
const AUDIT_PHASE = process.env.AUDIT_PHASE || 'before';
const DOCS_QUALITY = resolve(HERE, '..', '..', '..', 'docs', 'quality');
const AUDIT_SHOTS = join(DOCS_QUALITY, 'screenshots', AUDIT_PHASE);
mkdirSync(AUDIT_SHOTS, { recursive: true });
const AXE_SRC = readFileSync(join(BROWSER_DIR, 'node_modules', 'axe-core', 'axe.min.js'), 'utf8');
const LH_PORT = 9333;

const auditServer = createServer((request, response) => {
  const path = decodeURIComponent(new URL(request.url, 'http://x').pathname);
  if (path.startsWith('/api/community/')) {
    const out = apiResponse(new URL(request.url, 'http://x'), 'normal');
    response.writeHead(out.status, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' });
    return response.end(JSON.stringify(out.json));
  }
  if (path === '/' || path === '/community.php') {
    response.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
    return response.end(html);
  }
  let file = path.startsWith('/fixtures/') ? join(HERE, path) : join(APP, path);
  const safe = file.startsWith(HERE) || file.startsWith(APP);
  if (!safe || !existsSync(file) || !statSync(file).isFile()) { response.writeHead(404); return response.end('not found'); }
  response.writeHead(200, { 'Content-Type': MIME[extname(file)] || 'application/octet-stream' });
  response.end(readFileSync(file));
});
await new Promise((ok) => auditServer.listen(0, '127.0.0.1', ok));
const auditBase = `http://127.0.0.1:${auditServer.address().port}`;

const auditBrowser = await puppeteer.launch({
  executablePath: await chromium.executablePath(),
  args: [...chromium.args, `--remote-debugging-port=${LH_PORT}`],
  headless: true, defaultViewport: { width: 390, height: 844 },
});
const auditErrors = [];

async function openAuditPage(vp) {
  const page = await auditBrowser.newPage();
  await page.setViewport({ width: vp.w, height: vp.h, deviceScaleFactor: 1, isMobile: vp.mobile, hasTouch: vp.mobile });
  page.on('pageerror', (e) => auditErrors.push(`${vp.name}: ${e.message}`));
  await page.goto(auditBase + '/community.php', { waitUntil: 'load' });
  await page.waitForFunction(() => document.querySelector('.cm-card'), { timeout: 15000 }).catch(() => {});
  await sleep(600);
  return page;
}

// Layout measurements run inside the page. Overlays that are off-screen by design are excluded.
const layoutAudit = () => {
  const vw = document.documentElement.clientWidth;
  const vh = document.documentElement.clientHeight;
  const OVERLAY = '.cm-sheet, .cm-modal, .cm-options-menu, .cm-toast, .cm-lightbox, [aria-modal="true"]';
  const vis = (el) => {
    const cs = getComputedStyle(el);
    if (cs.display === 'none' || cs.visibility === 'hidden' || parseFloat(cs.opacity) === 0) return false;
    const r = el.getBoundingClientRect();
    return r.width > 0 && r.height > 0;
  };
  const inOverlay = (el) => !!el.closest(OVERLAY) && (el.closest(OVERLAY).hasAttribute('hidden') || el.closest(OVERLAY).getAttribute('aria-hidden') === 'true');
  const label = (el) => (el.id ? '#' + el.id : el.tagName.toLowerCase()) +
    (typeof el.className === 'string' && el.className.trim() ? '.' + el.className.trim().split(/\s+/).slice(0, 2).join('.') : '');
  const scrollsX = (el) => {
    for (let p = el.parentElement; p && p !== document.body; p = p.parentElement) {
      const cs = getComputedStyle(p);
      if (/(auto|scroll|hidden|clip)/.test(cs.overflowX) && p.scrollWidth > p.clientWidth + 1) return true;
    }
    return false;
  };
  const out = { clientWidth: vw, docScrollWidth: document.documentElement.scrollWidth,
    overflowCount: 0, overflowSample: [], targetsCount: 0, below24: 0, below44: 0, targetSample: [], below44Sample: [],
    iconMisaligned: 0, iconSample: [], clippedCount: 0, clippedSample: [], smallTextCount: 0, smallTextSample: [] };
  const push = (arr, v, key) => { out[key + 'Sample'] && out[key + 'Sample'].length < 8 && out[key + 'Sample'].push(v); };
  for (const el of document.body.querySelectorAll('*')) {
    if (!vis(el) || inOverlay(el)) continue;
    const r = el.getBoundingClientRect();
    if (r.right > vw + 1 && !scrollsX(el)) {
      out.overflowCount++;
      if (out.overflowSample.length < 8) out.overflowSample.push(`${label(el)} right=${Math.round(r.right)}`);
    }
    const cs = getComputedStyle(el);
    if ((cs.overflow === 'hidden' || cs.overflowX === 'hidden') && el.textContent.trim() &&
        (el.scrollWidth > el.clientWidth + 1 || el.scrollHeight > el.clientHeight + 2) && cs.textOverflow !== 'ellipsis') {
      out.clippedCount++;
      if (out.clippedSample.length < 8) out.clippedSample.push(label(el));
    }
    const ownText = Array.from(el.childNodes).some((n) => n.nodeType === 3 && n.textContent.trim());
    if (ownText && parseFloat(cs.fontSize) < 12) {
      out.smallTextCount++;
      if (out.smallTextSample.length < 8) out.smallTextSample.push(`${label(el)} ${cs.fontSize}`);
    }
  }
  for (const el of document.querySelectorAll('button, a[href], input:not([type="hidden"]), select, textarea, [role="button"], [role="menuitem"], [role="switch"]')) {
    if (!vis(el) || inOverlay(el)) continue;
    const r = el.getBoundingClientRect();
    if (r.right <= 0 || r.left >= vw || r.bottom <= 0 || r.top >= vh) continue;   // off-screen (scroll or hidden overlay)
    out.targetsCount++;
    const w = Math.min(r.width, 9999), h = Math.min(r.height, 9999);
    if (w < 24 || h < 24) { out.below24++; if (out.targetSample.length < 10) out.targetSample.push(`${label(el)} ${Math.round(w)}x${Math.round(h)} "${(el.getAttribute('aria-label') || el.textContent || '').trim().slice(0, 30)}"`); }
    else if (w < 44 || h < 44) { out.below44++; if (out.below44Sample.length < 14) out.below44Sample.push(`${label(el)} ${Math.round(w)}x${Math.round(h)} "${(el.getAttribute('aria-label') || el.textContent || '').trim().slice(0, 24)}"`); }
    const svg = el.querySelector(':scope > svg');
    if (svg && !el.textContent.trim()) {
      const b = el.getBoundingClientRect(), s = svg.getBoundingClientRect();
      const dx = Math.abs((b.left + b.width / 2) - (s.left + s.width / 2)), dy = Math.abs((b.top + b.height / 2) - (s.top + s.height / 2));
      if (dx > 1.5 || dy > 1.5) { out.iconMisaligned++; if (out.iconSample.length < 8) out.iconSample.push(`${label(el)} dx=${dx.toFixed(1)} dy=${dy.toFixed(1)}`); }
    }
  }
  out.safeAreaMetaFitCover = /viewport-fit=cover/.test((document.querySelector('meta[name="viewport"]') || {}).content || '');
  return out;
};

const axeAudit = async (page) => {
  await page.evaluate(AXE_SRC);
  return page.evaluate(async () => {
    const r = await window.axe.run(document, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa', 'best-practice'] } });
    return {
      violations: r.violations.map((v) => ({ id: v.id, impact: v.impact || 'minor', help: v.help, nodes: v.nodes.length,
        sample: v.nodes.slice(0, 2).map((n) => n.target.join(' ')).join(' | ').slice(0, 220) })),
      passes: r.passes.length, incomplete: r.incomplete.length,
    };
  });
};

const perfAudit = (page) => page.evaluate(() => {
  const nav = performance.getEntriesByType('navigation')[0] || {};
  const res = performance.getEntriesByType('resource');
  const sum = (f) => res.filter(f).reduce((a, r) => a + (r.encodedBodySize || 0), 0);
  return {
    domContentLoadedMs: Math.round(nav.domContentLoadedEventEnd || 0), loadMs: Math.round(nav.loadEventEnd || 0),
    requests: res.length,
    jsKB: Math.round(sum((r) => /\.js(\?|$)/.test(r.name)) / 1024), cssKB: Math.round(sum((r) => /\.css(\?|$)/.test(r.name)) / 1024),
    imageKB: Math.round(sum((r) => r.initiatorType === 'img' || /\.(png|jpe?g|webp|svg)(\?|$)/.test(r.name)) / 1024),
    fontRequests: res.filter((r) => /\.(woff2?|ttf|otf)(\?|$)/.test(r.name)).length,
  };
});

const pwaAudit = (page) => page.evaluate(async () => {
  const link = document.querySelector('link[rel="manifest"]');
  let manifest = null, manifestOk = false;
  if (link) { try { const r = await fetch(link.href); manifestOk = r.ok; manifest = await r.json(); } catch (e) { manifestOk = false; } }
  const sw = 'serviceWorker' in navigator;
  const reg = sw ? await navigator.serviceWorker.getRegistration().catch(() => null) : null;
  return {
    manifestLinked: !!link, manifestFetched: manifestOk,
    manifestName: manifest ? manifest.name : null, display: manifest ? manifest.display : null,
    icons192: !!(manifest && (manifest.icons || []).some((i) => /192/.test(i.sizes || ''))),
    icons512: !!(manifest && (manifest.icons || []).some((i) => /512/.test(i.sizes || ''))),
    maskable: !!(manifest && (manifest.icons || []).some((i) => /maskable/.test(i.purpose || ''))),
    themeColor: !!document.querySelector('meta[name="theme-color"]'),
    serviceWorkerSupported: sw, serviceWorkerRegistered: !!reg,
    appleTouchIcon: !!document.querySelector('link[rel="apple-touch-icon"]'),
    viewportFitCover: /viewport-fit=cover/.test((document.querySelector('meta[name="viewport"]') || {}).content || ''),
  };
});

const auditReport = { phase: AUDIT_PHASE, date: new Date().toISOString(), viewports: {}, lighthouse: {}, pwa: null, notes: [] };

for (const vp of AUDIT_VIEWPORTS) {
  const page = await openAuditPage(vp);
  const entry = { layout: null, axe_feed: null, axe_composer: null, axe_options: null, perf: null, focus: null };
  entry.layout = await page.evaluate(layoutAudit);
  entry.perf = await perfAudit(page);
  await page.screenshot({ path: join(AUDIT_SHOTS, `${vp.name}-feed.png`) });
  entry.axe_feed = await axeAudit(page);

  // Keyboard focus indicator: the first five tab stops must show a visible focus style.
  const focusRows = [];
  for (let i = 0; i < 5; i++) {
    await page.keyboard.press('Tab');
    focusRows.push(await page.evaluate(() => {
      const el = document.activeElement; if (!el || el === document.body) return { none: true };
      const cs = getComputedStyle(el);
      const visible = (cs.outlineStyle !== 'none' && parseFloat(cs.outlineWidth) > 0) || (cs.boxShadow && cs.boxShadow !== 'none');
      return { tag: el.tagName.toLowerCase(), id: el.id || '', visible: !!visible };
    }));
  }
  entry.focus = focusRows;

  await page.evaluate(() => document.querySelector('#cmPostBtn') && document.querySelector('#cmPostBtn').click());
  await page.waitForFunction(() => { const s = document.querySelector('#cmComposer'); return s && !s.hidden; }, { timeout: 4000 }).catch(() => {});
  await sleep(500);
  await page.screenshot({ path: join(AUDIT_SHOTS, `${vp.name}-composer.png`) });
  entry.axe_composer = await axeAudit(page);
  await page.evaluate(() => document.querySelector('#cmComposerClose') && document.querySelector('#cmComposerClose').click());
  await sleep(400);

  await page.evaluate(() => document.querySelector('#cmOptionsBtn') && document.querySelector('#cmOptionsBtn').click());
  await page.waitForFunction(() => { const m = document.querySelector('#cmOptionsMenu'); return m && !m.hidden; }, { timeout: 4000 }).catch(() => {});
  await sleep(400);
  await page.screenshot({ path: join(AUDIT_SHOTS, `${vp.name}-options.png`) });
  entry.axe_options = await axeAudit(page);
  await page.keyboard.press('Escape');
  await page.close();
  auditReport.viewports[vp.name] = entry;
  console.log(`[audit ${AUDIT_PHASE}] ${vp.name} done: overflow=${entry.layout.overflowCount} below24=${entry.layout.below24} below44=${entry.layout.below44} axe(feed)=${entry.axe_feed.violations.length}`);
}

// PWA surface (mobile viewport).
{
  const page = await openAuditPage(AUDIT_VIEWPORTS[2]);
  auditReport.pwa = await pwaAudit(page);
  await page.close();
}

// Lighthouse (mobile and desktop). Uses the running browser's remote-debugging port.
const lighthouse = await import(pathToFileURL(req.resolve('lighthouse')).href).then((m) => m.default || m);
const LH_CATS = ['performance', 'accessibility', 'best-practices', 'seo'];
const lhRuns = [
  { key: 'mobile', flags: { formFactor: 'mobile', screenEmulation: { mobile: true, width: 390, height: 844, deviceScaleFactor: 1, disabled: false } } },
  { key: 'desktop', flags: { formFactor: 'desktop', screenEmulation: { mobile: false, width: 1440, height: 900, deviceScaleFactor: 1, disabled: false } } },
];
for (const run of lhRuns) {
  try {
    const rr = await lighthouse(auditBase + '/community.php', { port: LH_PORT, output: 'json', logLevel: 'error', onlyCategories: LH_CATS, ...run.flags });
    const lhr = rr.lhr;
    const a = (id) => lhr.audits[id] ? lhr.audits[id].numericValue : null;
    const failing = Object.values(lhr.audits).filter((x) => x.score !== null && x.score < 1 && x.scoreDisplayMode !== 'notApplicable' && x.scoreDisplayMode !== 'manual')
      .map((x) => ({ id: x.id, score: x.score, title: x.title }));
    auditReport.lighthouse[run.key] = {
      scores: Object.fromEntries(Object.entries(lhr.categories).map(([k, c]) => [k, Math.round((c.score || 0) * 100)])),
      lcpMs: a('largest-contentful-paint'), tbtMs: a('total-blocking-time'), cls: a('cumulative-layout-shift'),
      fcpMs: a('first-contentful-paint'), siMs: a('speed-index'), tti: a('interactive'),
      failing: failing.slice(0, 40), runtimeError: lhr.runtimeError ? lhr.runtimeError.message : null,
    };
    console.log(`[lighthouse ${run.key}] ${JSON.stringify(auditReport.lighthouse[run.key].scores)}`);
  } catch (e) {
    auditReport.lighthouse[run.key] = { error: String(e && e.message || e).slice(0, 300) };
    console.log(`[lighthouse ${run.key}] FAILED ${String(e && e.message || e).slice(0, 200)}`);
  }
}

auditReport.pageErrors = auditErrors;
writeFileSync(join(DOCS_QUALITY, `ui-audit-${AUDIT_PHASE}.json`), JSON.stringify(auditReport, null, 2));
await auditBrowser.close();
auditServer.close();
console.log(`audit written: docs/quality/ui-audit-${AUDIT_PHASE}.json; page errors: ${auditErrors.length}`);
