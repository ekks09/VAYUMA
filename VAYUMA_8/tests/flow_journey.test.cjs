/* VAYUMA — claim → dashboard journey + PWA refinement pins.
   The signup journey shows one shared stepper, keeps an install entry on every
   step (web and installed PWA behave the same), and the welcome screens keep
   their download/install options. All edits are additive: the legacy page
   languages and every pinned string remain untouched. */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', 'vayuma');
const read = f => fs.readFileSync(path.join(ROOT, f), 'utf8');

test('shared journey stepper + install chip exist and speak EN + SW', () => {
  const inc = read('includes/flow_steps.php');
  assert.ok(inc.includes('function vayuma_flow_steps('), 'stepper renderer');
  assert.ok(inc.includes('function vayuma_flow_install_chip('), 'install chip renderer');
  for (const key of ["'claim'", "'register'", "'dashboard'"]) {
    assert.ok(inc.includes(key), `step ${key}`);
  }
  assert.ok(inc.includes('data-pwa-install'), 'chip wired to the PWA install flow');
  assert.ok(inc.includes('Thibitisha akaunti') && inc.includes('Verify account'), 'bilingual labels');
  assert.ok(inc.includes('aria-current="step"'), 'accessible current step');
});

test('every journey page renders the stepper at its step', () => {
  const steps = [
    ['claim_account.php', "vayuma_flow_steps('claim')"],
    ['register.php', "vayuma_flow_steps('register')"],
    ['complete.php', "vayuma_flow_steps('dashboard')"],
  ];
  for (const [file, call] of steps) {
    const src = read(file);
    assert.ok(src.includes(call), `${file} renders ${call}`);
    assert.ok(src.includes('assets/css/flow.css'), `${file} loads flow.css`);
  }
  assert.ok(!read('includes/flow_steps.php').includes("'verify' =>"), 'email verification step removed from the sign-up stepper');
  assert.ok(!read('verify_otp.php').includes("vayuma_flow_steps('verify')"), 'password-reset page renders no sign-up stepper');
});

test('install chip follows the welcome-screen contract (web + PWA)', () => {
  const pwa = read('frontend/js/pwa.js');
  assert.ok(pwa.includes("document.querySelectorAll('[data-pwa-install]')"), 'install buttons wired');
  assert.ok(pwa.includes("window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true"), 'standalone detection kept');
  const css = read('assets/css/flow.css');
  assert.ok(css.includes('.vy-flow-install'), 'chip styles');
  assert.ok(css.includes('min-height: 44px'), 'comfortable tap target');
  assert.ok(css.includes('prefers-reduced-motion'), 'motion-safe');
});

test('welcome screens keep their download/install options', () => {
  const welcome = read('welcome.php');
  assert.ok(welcome.includes('data-pwa-install'), 'welcome keeps Install app buttons');
  const pwaWelcome = read('pwa_welcome.php');
  assert.ok(pwaWelcome.length > 1000, 'pwa_welcome present');
  assert.ok(read('includes/build_context.php').includes("'pwa_welcome.php' : 'welcome.php'"), 'build routing kept');
});

test('PWA metadata additive polish survives; sw precache stays pinned', () => {
  const manifest = JSON.parse(read('manifest.json'));
  assert.ok(Array.isArray(manifest.categories) && manifest.categories.length > 0, 'categories');
  assert.ok(manifest.lang && manifest.dir, 'lang + dir');
  assert.ok(manifest.shortcuts.some(s => s.url === './community.php'), 'community shortcut');
  const sw = read('sw.js');
// 2026-12-13 PWA finish (pin override): cache bumped to v53 with the new
// marketplace precache set — version pins track the current CACHE name.
  assert.ok(sw.includes("const CACHE = 'vayuma-public-v53'"), 'cache string pinned by audit suites');
  assert.ok(sw.includes("['assets/css/flow.css', 'text/css']"), 'flow.css precached for offline');
});
