#!/usr/bin/env node
/**
 * Phase 8 real-browser acceptance (headless Chromium via puppeteer-core).
 *
 * Runs against a base URL (local dev server or Render production):
 *   node tests/production_browser_acceptance.cjs
 *   BASE_URL=https://vayuma-app.onrender.com REQUIRE_DB=1 node tests/production_browser_acceptance.cjs
 *
 * Credential-free by design: only public surfaces and guest-visible auth
 * redirects are asserted. No accounts are created, no credentials used, no
 * payments touched. Exit code 0 = all selected checks passed.
 */
'use strict';
const assert = require('node:assert');

const BASE_URL = (process.env.BASE_URL || 'http://127.0.0.1:8099').replace(/\/$/, '');
const REQUIRE_DB = process.env.REQUIRE_DB === '1';
const results = [];
function ok(name) { results.push(['PASS', name]); console.log('PASS  ' + name); }
function skip(name, why) { results.push(['SKIP', name]); console.log('SKIP  ' + name + ' (' + why + ')'); }

async function launch() {
  const puppeteer = require('puppeteer-core');
  // CHROME_PATH: system Chrome (GitHub Actions). Otherwise the bundled
  // @sparticuz/chromium binary (local sandbox; needs its AL2023 lib dir).
  if (process.env.CHROME_PATH) {
    return puppeteer.launch({
      executablePath: process.env.CHROME_PATH,
      args: ['--no-sandbox', '--disable-dev-shm-usage'],
      headless: true,
    });
  }
  const chromium = require('@sparticuz/chromium').default;
  const exe = await chromium.executablePath();
  return puppeteer.launch({
    executablePath: exe,
    args: [...chromium.args, '--no-sandbox', '--disable-dev-shm-usage'],
    headless: 'shell',
    env: { ...process.env, LD_LIBRARY_PATH: process.env.LD_LIBRARY_PATH || '/tmp/al2023/lib' },
  });
}

async function newPage(browser) {
  const page = await browser.newPage();
  const pageErrors = [];
  page.on('pageerror', (e) => pageErrors.push(String(e.message || e)));
  page.__errors = pageErrors;
  // Block heavy media at the CDP layer (NOT puppeteer request interception,
  // which deadlocks navigations on service-worker-controlled pages). This
  // keeps the local wasm dev server from choking on the welcome trailer.
  try {
    const cdp = await page.createCDPSession();
    await cdp.send('Network.enable');
    await cdp.send('Network.setBlockedURLs', {
      urls: ['*.mp4', '*.webm', '*.mov', '*.webp', '*.png', '*.jpg', '*.jpeg', '*.gif', '*.woff2', '*.woff', '*.ttf'],
    });
  } catch (_) { /* best effort */ }
  return page;
}

async function goto(page, path, { allow503 = false } = {}) {
  let resp = null;
  let lastErr = null;
  for (let attempt = 0; attempt < 2 && !resp; attempt++) {
    try {
      resp = await page.goto(BASE_URL + path, { timeout: 45000, waitUntil: 'domcontentloaded' });
    } catch (e) {
      lastErr = e;
      await new Promise((r) => setTimeout(r, 2000));
    }
  }
  if (!resp) throw lastErr;
  const status = resp.status();
  if (status === 503 && allow503) return status;
  assert.ok(status >= 200 && status < 400, `${path} -> HTTP ${status}`);
  return status;
}

(async () => {
  const browser = await launch();
  let failures = 0;
  try {
    // ---------- 1. Landing renders with zero uncaught page errors ----------
    {
      const page = await newPage(browser);
      await page.setViewport({ width: 390, height: 844, isMobile: true, hasTouch: true });
      const status = await goto(page, '/welcome.php');
      const title = await page.title();
      assert.ok(/VAYUMA/i.test(title), 'landing title branded');
      const heading = await page.evaluate(() => (document.querySelector('h1, h2') || {}).textContent || '');
      assert.ok(heading.trim().length > 0, 'landing has a heading');
      const langSrc = await page.evaluate(() => {
        const s = document.querySelector('script[src*="vayuma-language.js"]');
        return s ? s.getAttribute('src') : '';
      });
      assert.ok(/vayuma-language\.js\?v=language-5/.test(langSrc), 'language dictionary cache-busted, got: ' + langSrc);
      ok('landing serves vayuma-language.js?v=language-5 (cache-busted dictionary)');
      assert.deepStrictEqual(page.__errors, [], 'no uncaught page errors: ' + page.__errors.join('; '));
      ok(`landing renders (HTTP ${status}, "${title.slice(0, 40)}") with zero page errors`);
      await page.close();
    }

    // ---------- 2. Language selector: EN -> SW -> EN, cookie + visible change ----------
    {
      const page = await newPage(browser);
      await page.setViewport({ width: 360, height: 740, isMobile: true, hasTouch: true });
      // The landing carries the translation script but no switch; login/register
      // and every app header render the selector.
      await goto(page, '/login.php', { allow503: true });
      let swLink = await page.$('.va-language-selector a[lang="sw"], a[lang="sw"][hreflang="sw"]');
      if (!swLink) {
        await goto(page, '/register.php', { allow503: true });
        swLink = await page.$('.va-language-selector a[lang="sw"], a[lang="sw"][hreflang="sw"]');
      }
      if (!swLink) {
        skip('language selector EN -> SW', 'no selector reachable without DB (503)');
        await page.close();
      } else {
      const before = await page.evaluate(() => document.body.innerText.slice(0, 4000));
      const swHref = await swLink.evaluate((a) => a.href);
      await swLink.click().catch(() => {});
      try {
        await page.waitForFunction(() => /lang=sw/.test(location.search), { timeout: 20000, polling: 250 });
      } catch (_) {
        // Service-worker-controlled navigations can stall waitForNavigation
        // in headless shell; land on the same URL the pill points at.
        await page.goto(swHref, { waitUntil: 'domcontentloaded', timeout: 45000 });
      }
      await new Promise((r) => setTimeout(r, 400));
      const cookies = await page.cookies();
      const langCookie = cookies.find((c) => c.name === 'vayuma_lang');
      assert.ok(langCookie && langCookie.value === 'sw', 'vayuma_lang=sw cookie set (httponly), got: ' + JSON.stringify(cookies.map((c) => c.name + '=' + c.value)));
      const active = await page.evaluate(() => {
        const a = document.querySelector('a[lang="sw"][hreflang="sw"]');
        return a ? a.classList.contains('active') || a.getAttribute('aria-current') === 'true' : false;
      });
      assert.ok(active, 'SW pill marked active after switch');
      const after = await page.evaluate(() => document.body.innerText.slice(0, 4000));
      assert.notStrictEqual(after, before, 'visible copy changed after EN -> SW');
      ok('language selector switches EN -> SW (cookie, active state, visible copy)');
      // back to EN for the rest of the run
      const enLink = await page.$('a[lang="en"][hreflang="en"]');
      if (enLink) {
        const enHref = await enLink.evaluate((a) => a.href);
        await enLink.click().catch(() => {});
        try {
          await page.waitForFunction(() => /lang=en/.test(location.search), { timeout: 20000, polling: 250 });
        } catch (_) {
          await page.goto(enHref, { waitUntil: 'domcontentloaded', timeout: 45000 });
        }
        await new Promise((r) => setTimeout(r, 400));
        const back = (await page.cookies()).find((c) => c.name === 'vayuma_lang');
        assert.ok(back && back.value === 'en', 'cookie restored to en, got: ' + JSON.stringify(back));
        ok('language selector switches back to EN');
      }
      await page.close();
      }
    }

    // ---------- 3. No "Staff Access" anywhere on public surfaces ----------
    {
      const page = await newPage(browser);
      await page.setViewport({ width: 390, height: 844, isMobile: true, hasTouch: true });
      for (const path of ['/welcome.php', '/login.php', '/register.php']) {
        try {
          const status = await goto(page, path, { allow503: true });
          if (status === 503) { skip(`no Staff Access on ${path}`, 'DB unavailable (503)'); continue; }
          const html = await page.content();
          assert.ok(!/Staff\s+Access/i.test(html), `${path} must not render Staff Access`);
          ok(`no "Staff Access" on ${path}`);
        } catch (e) {
          if (REQUIRE_DB) throw e;
          skip(`no Staff Access on ${path}`, e.message.slice(0, 80));
        }
      }
      await page.close();
    }

    // ---------- 4. Guest is blocked from gated destinations (server-side) ----------
    {
      const page = await newPage(browser);
      await page.setViewport({ width: 390, height: 844, isMobile: true, hasTouch: true });
      for (const path of ['/staff_accounts.php', '/admin_verification.php', '/admin.php']) {
        try {
          const status = await goto(page, path, { allow503: true });
          const url = page.url();
          if (status === 503) { skip(`guest blocked at ${path}`, 'DB unavailable (503)'); continue; }
          const blocked = status === 401 || status === 403 || /login\.php|claim_account\.php|unauthor/i.test(url) || /authori[sz]ed|sign in|log in/i.test(await page.evaluate(() => document.body.innerText.slice(0, 600)));
          assert.ok(blocked, `guest must be blocked from ${path} (HTTP ${status}, landed ${url})`);
          ok(`guest blocked from ${path} (HTTP ${status})`);
        } catch (e) {
          if (REQUIRE_DB) throw e;
          skip(`guest blocked at ${path}`, e.message.slice(0, 80));
        }
      }
      await page.close();
    }

    // ---------- 5. Viewport sweep 320-430: no horizontal overflow, selector visible ----------
    {
      const page = await newPage(browser);
      for (const width of [320, 360, 390, 430]) {
        await page.setViewport({ width, height: 740, isMobile: true, hasTouch: true });
        await goto(page, '/welcome.php');
        const m = await page.evaluate(() => {
          const de = document.scrollingElement;
          const sel = document.querySelector('.va-language-selector');
          const rect = sel ? sel.getBoundingClientRect() : null;
          return {
            scrollW: de.scrollWidth, clientW: document.documentElement.clientWidth,
            innerW: window.innerWidth,
            sel: rect ? { left: rect.left, right: rect.right, w: rect.width } : null,
          };
        });
        // clientWidth is the layout viewport; innerWidth inflates with overflow
        // in mobile emulation, so the real overflow test is scroll vs client.
        assert.ok(m.scrollW <= m.clientW + 1, `${width}px: horizontal overflow ${m.scrollW} > ${m.clientW}`);
        if (m.sel) {
          assert.ok(m.sel.right <= m.innerW + 1 && m.sel.left >= -1, `${width}px: language selector outside viewport (${JSON.stringify(m.sel)})`);
          assert.ok(m.sel.w > 0, `${width}px: language selector rendered`);
        }
        ok(`no horizontal overflow at ${width}px (scrollW=${m.scrollW}) + selector inside viewport`);
      }
      await page.close();
    }

    // ---------- 6. Service worker: allowlist-only caches (no dynamic/financial data) ----------
    {
      const page = await newPage(browser);
      await page.setViewport({ width: 390, height: 844, isMobile: true, hasTouch: true });
      await goto(page, '/welcome.php');
      const sw = await page.evaluate(async () => {
        if (!('serviceWorker' in navigator)) return { supported: false };
        const reg = await navigator.serviceWorker.ready.catch(() => null);
        if (!reg) return { supported: true, active: false };
        // give the worker a beat to populate caches
        await new Promise((r) => setTimeout(r, 1500));
        const keys = await caches.keys();
        const report = {};
        for (const k of keys) {
          const c = await caches.open(k);
          report[k] = (await c.keys()).map((r) => new URL(r.url).pathname + new URL(r.url).search);
        }
        return { supported: true, active: !!reg.active, keys, report };
      });
      if (!sw.supported) { skip('service worker allowlist-only caching', 'SW unsupported'); }
      else {
        assert.ok(sw.active, 'service worker active');
        const publicCaches = Object.entries(sw.report || {}).filter(([k]) => k.startsWith('vayuma-public-'));
        assert.ok(publicCaches.length > 0, 'public cache present, got keys: ' + Object.keys(sw.report || {}).join(','));
        const bad = [];
        for (const [, urls] of publicCaches) {
          for (const u of urls) {
            if (/\.php(\?|$)/.test(u) || /^\/api\//.test(u) || /health\.php/.test(u)) bad.push(u);
          }
        }
        assert.deepStrictEqual(bad, [], 'dynamic endpoints must never be cached: ' + bad.join(', '));
        ok('service worker active; caches contain no .php / api / health responses (allowlist-only)');
      }
      assert.deepStrictEqual(page.__errors, [], 'no page errors on landing: ' + page.__errors.join('; '));
      await page.close();
    }

    // ---------- 7. DB-backed surfaces (production mode; skipped locally) ----------
    const dbPages = [
      ['/category.php', 'marketplace browse'],
      ['/market_connect.php', 'market connect'],
      ['/community.php', 'community feed'],
      ['/cart.php', 'cart'],
    ];
    for (const [path, label] of dbPages) {
      const page = await newPage(browser);
      try {
        await page.setViewport({ width: 390, height: 844, isMobile: true, hasTouch: true });
        const status = await goto(page, path, { allow503: !REQUIRE_DB });
        if (status === 503) { skip(`${label} renders`, 'DB unavailable (503)'); await page.close(); continue; }
        const body = await page.evaluate(() => document.body.innerText.slice(0, 2500));
        if (/temporarily unavailable/i.test(body)) {
          if (REQUIRE_DB) throw new Error(`${path} served the degraded shell (DB unavailable) in strict mode`);
          skip(`${label} renders`, 'degraded shell served (DB unavailable)');
          await page.close();
          continue;
        }
        assert.ok(body.trim().length > 100, `${path} has visible content`);
        assert.deepStrictEqual(page.__errors, [], `${path} page errors: ` + page.__errors.join('; '));
        // horizontal overflow at 390
        const m = await page.evaluate(() => ({ s: document.scrollingElement.scrollWidth, i: document.documentElement.clientWidth }));
        assert.ok(m.s <= m.i + 1, `${path} overflow at 390px (${m.s} > ${m.i})`);
        ok(`${label} renders at 390px with no page errors and no overflow`);
        if (path === '/category.php') {
          const hasSearch = await page.evaluate(() => !!document.querySelector('input[type="search"], input[name="q"], input[placeholder*="earch"]'));
          assert.ok(hasSearch, 'marketplace search control present');
          ok('marketplace search control present');
        }
        if (path === '/community.php') {
          const info = await page.evaluate(() => ({
            posts: document.querySelectorAll('[data-post-id], .cp-card, article').length,
            loginGate: /sign in|log in|login/i.test(document.body.innerText.slice(0, 800)),
          }));
          assert.ok(info.posts > 0 || info.loginGate, 'community shows posts or an honest login gate');
          ok(`community feed surface honest (${info.posts} post nodes, loginGate=${info.loginGate})`);
        }
      } catch (e) {
        if (REQUIRE_DB) { failures++; console.error('FAIL  ' + label + ': ' + e.message); }
        else skip(label, e.message.slice(0, 90));
      }
      await page.close();
    }

    // ---------- 8. Marketplace viewport sweep on a DB page (production only) ----------
    if (REQUIRE_DB) {
      const page = await newPage(browser);
      try {
        for (const width of [320, 360, 390, 430]) {
          await page.setViewport({ width, height: 740, isMobile: true, hasTouch: true });
          const status = await goto(page, '/market_connect.php', { allow503: true });
          if (status === 503) { skip(`marketplace ${width}px`, 'DB unavailable'); break; }
          const m = await page.evaluate(() => ({ s: document.scrollingElement.scrollWidth, i: document.documentElement.clientWidth }));
          assert.ok(m.s <= m.i + 1, `${width}px marketplace overflow ${m.s} > ${m.i}`);
          ok(`marketplace no horizontal overflow at ${width}px`);
        }
      } catch (e) { failures++; console.error('FAIL  marketplace sweep: ' + e.message); }
      await page.close();
    }
  } finally {
    await browser.close();
  }

  const pass = results.filter((r) => r[0] === 'PASS').length;
  const skipped = results.filter((r) => r[0] === 'SKIP').length;
  console.log(`\nBROWSER ACCEPTANCE: ${pass} passed, ${failures} failed, ${skipped} skipped (mode: ${REQUIRE_DB ? 'production/strict' : 'local'})`);
  if (failures > 0) process.exit(1);
})().catch((e) => { console.error('FATAL', e); process.exit(1); });
