// Builds and welcome screens: the web build and the PWA build each get their
// own welcome workflow, classified by includes/build_context.php (server) and
// assets/js/vayuma-build.js (client). The PWA build's welcome screen is the
// sliding-tiles workflow (pwa_welcome.php).
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '../vayuma');
const read = f => fs.readFileSync(path.join(root, f), 'utf8');

test('builds are classified: web build and PWA build, each with its own welcome route', () => {
  const ctx = read('includes/build_context.php');
  assert.match(ctx, /const VAYUMA_BUILDS = \['web', 'pwa'\]/);
  assert.match(ctx, /function vayuma_build_context/);
  assert.match(ctx, /function vayuma_build_force/);
  assert.match(ctx, /function vayuma_build_html_attr/);
  assert.match(ctx, /function vayuma_build_welcome_route/);
  assert.match(ctx, /'pwa_welcome\.php' : 'welcome\.php'/);
  assert.match(ctx, /data-vayuma-build="/);

  const js = read('assets/js/vayuma-build.js');
  assert.match(js, /display-mode: standalone/);
  assert.match(js, /data-vayuma-build/);
  assert.match(js, /localStorage\.setItem\('vayuma_build'/);
  assert.match(js, /data-build-pwa-href/);
  assert.match(js, /data-build-web-href/);

  const head = read('includes/pwa.php');
  assert.match(head, /assets\/js\/vayuma-build\.js/);
});

test('start.php routes each build to its own welcome screen', () => {
  const start = read('start.php');
  assert.match(start, /includes\/build_context\.php/);
  // PWA build: first launch opens the sliding-tiles workflow; later launches
  // the choice screen. Web build: the public website welcome.
  assert.match(start, /location\.replace\(onboarded \? 'join\.php' : 'pwa_welcome\.php'\)/);
  assert.match(start, /location\.replace\('welcome\.php'\)/);
  assert.match(start, /display-mode: standalone/);
  // Branded splash + noscript fallback are preserved.
  assert.match(start, /st-splash/);
  assert.match(start, /<noscript>/);
});

test('PWA welcome screen is the sliding-tiles welcome workflow', () => {
  const pw = read('pwa_welcome.php');
  // The screen belongs to the PWA build only and says so server-side.
  assert.match(pw, /vayuma_build_force\('pwa'\)/);
  assert.match(pw, /vayuma_build_html_attr/);
  assert.match(pw, /includes\/build_context\.php/);
  // Four tiles, one per workflow step, with honest image dimensions.
  assert.equal((pw.match(/class="pw-slide"/g) || []).length, 4);
  assert.equal((pw.match(/class="pw-step"/g) || []).length, 4);
  assert.ok((pw.match(/assets\/images\/pwa\/slide-/g) || []).length >= 8);
  for (const [n, dims] of [[1, '768" height="1376'], [2, '1408" height="768'], [3, '1408" height="768'], [4, '1408" height="768']]) {
    assert.match(pw, new RegExp(`slide-${n}-\\S+\\.jpg"[^>]*width="${dims}"`));
  }
  // The tiles walk the real workflow: welcome → claim → register sign-in →
  // activate the free plan (copy comes from the translated intro keys).
  for (const key of ['intro_s1_title', 'intro_s2_title', 'intro_s3_title', 'intro_s4_title', 'intro_s4_copy', 'intro_pill', 'intro_step'])
    assert.ok(pw.includes(`t('${key}')`), key);
  const lang = read('includes/language.php');
  assert.match(lang, /'intro_s2_title' => 'Claim your account'/);
  assert.match(lang, /'intro_s3_title' => 'Register your sign-in'/);
  assert.match(lang, /'intro_s4_title' => 'Activate 61 free days'/);
  assert.match(lang, /'intro_step' => 'Step %1\$d of %2\$d'/);
  assert.match(lang, /'intro_s2_title' => 'Dai akaunti yako'/);
  assert.match(lang, /'intro_s4_title' => 'Anzisha siku 61 za bure'/);
  // Controls: Next/Back tiles, Getting Started to the choice screen, sign-in.
  assert.match(pw, /id="pwNext"/);
  assert.match(pw, /id="pwBack"/);
  assert.match(pw, /id="pwStart" href="join\.php"/);
  assert.match(pw, /id="pwLogin"[^>]*href="login\.php"/);
  assert.match(pw, /location\.replace\('join\.php'\)/);
  assert.match(pw, /vayuma_pwa_onboarded/);
  // Never invented: no emoji, gold accent pill kept.
  assert.doesNotMatch(pw, /[\u{1F300}-\u{1FAFF}\u{2600}-\u{27BF}]/u);
  assert.match(pw, /--pw-accent/);
  assert.match(pw, /class="pw-pill"/);
});

test('web welcome is classified and directly exposes account actions', () => {
  const welcome = read('welcome.php');
  assert.match(welcome, /vayuma_build_force\('web'\)/);
  assert.match(welcome, /vayuma_build_html_attr/);
  assert.ok(welcome.includes('href="register.php"'), 'Create Account destination');
  assert.ok(welcome.includes('href="claim_account.php"'), 'Claim Account destination');
  assert.ok(welcome.includes('href="login.php"'), 'Login destination');
});

test('shared screens link back to the welcome screen of the current build', () => {
  const join = read('join.php');
  assert.match(join, /data-build-web-href="welcome\.php"/);
  assert.match(join, /data-build-pwa-href="pwa_welcome\.php\?replay=1"/);
});
