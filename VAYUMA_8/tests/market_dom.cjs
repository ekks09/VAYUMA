// Marketplace DOM harness (2026-12-13 user: "do similar inspection for
// Marketplace — it was never created for PWA mobile screens"). Runs the REAL
// market-store.js + store-cart.js against the REAL market_connect.php shell
// with stubbed fetch/localStorage at a 360px PWA viewport — client crashes and
// misbehaviour reproduce in the sandbox where no DB exists.
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const root = path.join(__dirname, '..', 'vayuma');
const htmlRaw = fs.readFileSync(path.join(root, 'market_connect.php'), 'utf8');
const storeJs = fs.readFileSync(path.join(root, 'assets/js/market-store.js'), 'utf8');
const cartJs = fs.readFileSync(path.join(root, 'assets/js/store-cart.js'), 'utf8');

function bootDom() {
  let html = htmlRaw
    .replace(/<\?php[\s\S]*?\?>/g, '')
    .replace(/\?>/g, '');
  const dom = new JSDOM(html, {
    url: 'https://vayuma.test/market_connect.php',
    runScripts: 'outside-only',
    pretendToBeVisual: true,
  });
  const w = dom.window;
  w.IntersectionObserver = class { constructor(cb) { this.cb = cb; } observe() {} disconnect() {} unobserve() {} };
  w.matchMedia = w.matchMedia || (() => ({ matches: false, addListener() {}, removeListener() {} }));
  w.scrollTo = () => {};
  // localStorage stub (jsdom has one, keep controllable)
  return dom;
}

function runScenario(name, { fetchImpl, interact, preLocal, waitMs, verify }) {
  return new Promise((resolve) => {
    const dom = bootDom();
    const w = dom.window;
    const errors = [];
    w.addEventListener('error', (e) => errors.push('window.onerror: ' + ((e.error && e.error.stack) || e.message)));
    w.fetch = fetchImpl;
    w.console.error = (...a) => { errors.push('console.error: ' + a.map(String).join(' ')); };
    w.console.warn = () => {};
    w.console.log = () => {};
    if (preLocal) { for (const [k, v] of Object.entries(preLocal)) w.localStorage.setItem(k, v); }
    try { w.eval(storeJs); w.eval(cartJs); } catch (e) {
      errors.push('EVAL THREW: ' + String(e.stack || e.message).split('\n').slice(0, 3).join(' | '));
    }
    if (interact) {
      setTimeout(() => { try { interact(w); } catch (e) {
        errors.push('INTERACT THREW: ' + String(e.stack || e.message).split('\n').slice(0, 2).join(' | '));
      } }, 40);
    }
    setTimeout(() => {
      const feed = w.document.getElementById('mktFeed');
      const cards = feed ? feed.querySelectorAll('.mkt-product-card, .mkt-buyrow').length : -1;
      console.log(`--- ${name}`);
      console.log(`    feed nodes: ${cards}, errors: ${errors.length}`);
      for (const e of errors.slice(0, 4)) console.log('    ' + e.slice(0, 220));
      if (verify) {
        try {
          const msg = verify(w);
          if (msg) { errors.push('VERIFY: ' + msg); console.log('    VERIFY: ' + msg); }
        } catch (e) { errors.push('VERIFY THREW: ' + e.message); }
      }
      resolve({ name, cards, errors });
    }, waitMs || 220);
  });
}

const okJson = (obj) => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve(obj) });

(async () => {
  const results = [];
  // 1. healthy feed append
  results.push(await runScenario('feedAppend', {
    fetchImpl: (url) => {
      if (String(url).includes('api/market/feed.php')) {
        return okJson({ ok: true, html: '<article class="mkt-product-card">x</article>', hasMore: true });
      }
      return okJson({ ok: true, data: {} });
    },
    interact: (w) => {
      const btn = w.document.getElementById('mktLoadMore');
      if (btn) btn.click();
    },
  }));
  // 2. suggest with hostile names (apostrophe, <b>, quotes)
  results.push(await runScenario('suggestHostile', {
    waitMs: 600,
    verify: (w) => {
      const box = w.document.getElementById('mktSuggest');
      const html = box ? box.innerHTML : '';
      if (html.includes('<b>soil') || html.includes('<script>')) return 'hostile name injected raw into suggest: ' + html.slice(0, 120);
      if (!html.includes('&lt;b&gt;') && html !== '') return 'escaped form missing in suggest: ' + html.slice(0, 120);
      return '';
    },
    fetchImpl: (url) => {
      if (String(url).includes('suggest.php')) {
        return okJson({ ok: true,
          categories: [{ id: 1, name: "Murang'a <b>soil</b>" }],
          products: [{ id: 2, produce_name: 'Tomatoes "Grade A" & <script>' }],
        });
      }
      return okJson({ ok: true, data: {} });
    },
    interact: (w) => {
      const s = w.document.getElementById('mktSearchInput');
      if (s) {
        s.value = 'ma';
        s.dispatchEvent(new w.Event('input', { bubbles: true }));
      }
    },
  }));
  // 3. malformed feed response (HTML error page -> json() rejects)
  results.push(await runScenario('feedHtmlError', {
    fetchImpl: () => Promise.resolve({ ok: false, status: 500, json: () => Promise.reject(new Error('bad json')) }),
    interact: (w) => { const b = w.document.getElementById('mktLoadMore'); if (b) b.click(); },
  }));
  // 4. feed returns nothing / not ok
  results.push(await runScenario('feedNotOk', {
    fetchImpl: () => okJson({ ok: false, error: 'nope' }),
    interact: (w) => { const b = w.document.getElementById('mktLoadMore'); if (b) b.click(); },
  }));
  // 5. corrupt cart localStorage
  results.push(await runScenario('cartCorrupt', {
    fetchImpl: () => okJson({ ok: true, data: {} }),
    preLocal: { vayuma_store_cart_v1: '{not json' },
    interact: (w) => { w.document.dispatchEvent(new w.Event('DOMContentLoaded')); },
  }));

  const bad = results.filter((r) => r.errors.length > 0);
  if (bad.length) {
    console.error('FAIL: client errors in ' + bad.map((r) => r.name).join(', '));
    process.exit(1);
  }
  console.log('market_dom: OK');
  process.exit(0);
})();
