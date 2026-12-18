// Simulate browser-tab and installed-PWA documents. This does not exercise an OS splash screen.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require('jsdom');

const pwa = fs.readFileSync(path.join(__dirname, '../vayuma/includes/pwa.php'), 'utf8');
const match = pwa.match(/<script>\s*([\s\S]*?)<\/script>/);
assert.ok(match, 'shared PWA head includes its boot controller');
const code = match[1];

for (const installed of [false, true]) {
  const dom = new JSDOM('<!doctype html><html><head></head><body></body></html>', { runScripts: 'outside-only' });
  const w = dom.window;
  Object.defineProperty(w.document, 'readyState', { configurable: true, value: 'loading' });
  w.matchMedia = () => ({ matches: installed }); // installed case also covers reduced-motion cleanup
  const timers = new Map();
  let nextTimerId = 0;
  w.setTimeout = (fn, delay) => {
    const id = ++nextTimerId;
    timers.set(id, { fn, delay });
    return id;
  };
  w.clearTimeout = (id) => timers.delete(id);
  w.eval(code);

  const root = w.document.documentElement;
  assert.equal(root.classList.contains('va-pwa-loading'), true, 'boot surface is consistent in both modes');
  assert.ok(w.document.querySelector('#va-boot'));
  w.dispatchEvent(new w.Event('load'));
  assert.equal(root.classList.contains('va-pwa-loading'), false, 'load event clears the loading state');
  assert.equal(w.document.querySelector('#va-boot'), null);

  // Recreate a retained PWA-owned lock to model a bfcache restore and make sure
  // the persistent pageshow handler recovers it after the initial load event.
  root.setAttribute('data-va-pwa-lock-owner', 'initial-loading');
  root.classList.add('va-pwa-loading');
  w.dispatchEvent(new w.Event('pageshow'));
  assert.equal(root.classList.contains('va-pwa-loading'), false, 'pageshow clears a restored lock');
  assert.equal(root.hasAttribute('data-va-pwa-lock-owner'), false);
  dom.window.close();
}
console.log('PASS all-mode PWA boot surface and load/bfcache cleanup');
