// Premium glass UI, PWA install parity and intelligence notifications:
// glass tokens + viewport rules in CSS, an always-working install button,
// and allowlisted notification targets with CSRF-validated dismissal.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs'), path = require('node:path');
const root = path.join(__dirname, '../vayuma');
const read = f => fs.readFileSync(path.join(root, f), 'utf8');
const balanced = s => { let d = 0; for (const c of s.replace(/\/\*[\s\S]*?\*\//g, '')) { if (c === '{') d++; if (c === '}') d--; if (d < 0) return false; } return d === 0; };

// ---------- (a) selective glass + phone/web parity ----------

test('glass lives on elevated layers; base cards stay crisp obsidian', () => {
  const css = read('assets/css/farmer-dashboard.css');
  // 2026-12-12 master-spec D07/D40 override: no GPU blur on low-end phones.
  for (const tok of ['backdrop-filter: none', '-webkit-backdrop-filter',
      'rgba(10, 22, 17, 0.76)', 'rgba(10, 22, 17, 0.74)',
      'rgba(12, 24, 19, 0.90)', 'rgba(16, 185, 129, 0.18)',
      'rgba(16, 185, 129, 0.24)', '.fd-shell .va-topbar']) assert.ok(css.includes(tok), tok);
  // Base bento cards carry no blur: the only backdrop-filters sit on the
  // header, drawers and panels.
  const blurs = css.split('\n').filter(l => l.includes('backdrop-filter'));
  assert.ok(blurs.length >= 4 && blurs.length <= 12, 'selective blur count ' + blurs.length);
  assert.ok(balanced(css));
});

test('gold alert hierarchy for advisories, spray holds and priority alerts', () => {
  const css = read('assets/css/farmer-dashboard.css');
  for (const tok of ['.vy-alert--gold', 'rgba(245, 158, 11, 0.12)',
    'rgba(245, 158, 11, 0.32)', '#FBBF24']) assert.ok(css.includes(tok), tok);
  const nc = read('assets/css/notification-center.css');
  assert.ok(nc.includes('.vy-nc-panel__item--amber'));
  assert.ok(nc.includes('rgba(245, 158, 11, 0.12)'));
});

test('micro-interactions: 150ms glow, tabular numerals, reduced motion', () => {
  const css = read('assets/css/farmer-dashboard.css');
  assert.ok(css.includes('150ms cubic-bezier(0.2, 0.8, 0.2, 1)'));
  assert.ok(css.includes('#fd-pulse, .vy-nc-panel__list, .fd-verdict { font-variant-numeric: tabular-nums; }'));
  assert.match(css, /@media \(prefers-reduced-motion: reduce\)/);
});

test('viewport parity: 100dvh, safe areas, 44px targets, 16px inputs, standalone', () => {
  const css = read('assets/css/farmer-dashboard.css');
  for (const tok of ['min-height: 100dvh', 'env(safe-area-inset-top)',
    'env(safe-area-inset-bottom)', 'min-height: 44px', 'min-width: 44px',
    '@media all and (display-mode: standalone)', '.vy-anchor']) assert.ok(css.includes(tok), tok);
  assert.match(css, /@media \(max-width: 768px\) \{[^@]*\.vy-drawer__field input[^@]*font-size: 16px;/s);
  assert.ok(css.includes('scroll-margin-top: 72px'));
});

// ---------- (b) always-present PWA install button ----------

test('install button renders in browsers, hides only when standalone', () => {
  const js = read('frontend/js/pwa.js');
  assert.match(js, /window\.matchMedia\('\(display-mode: standalone\)'\)\.matches \|\| navigator\.standalone === true/);
  assert.match(js, /if \(standalone\(\)\) return;/);
  assert.ok(js.includes("aside.va-sidebar, aside.va-dash-sidebar"));
  assert.ok(js.includes('.vy-user-menu__popover'));
  assert.ok(js.includes('va-install-entry'));
});

test('install click runs the native prompt or the glass fallback modal', () => {
  const js = read('frontend/js/pwa.js');
  assert.ok(js.includes("window.addEventListener('beforeinstallprompt'"));
  assert.ok(js.includes('event.preventDefault()'));
  assert.ok(js.includes('await event.prompt()'));
  assert.ok(js.includes('await event.userChoice'));
  assert.ok(js.includes("window.addEventListener('appinstalled'"));
  assert.match(js, /Tap Share, then choose Add to Home Screen/);
  assert.match(js, /Browser Menu|browser menu.*Install app/);
  const css = read('frontend/css/pwa-install.css');
  for (const tok of ['.va-install-dialog',
    'rgba(10,22,17,.78)', 'min-height:44px']) assert.ok(css.includes(tok), tok);
  assert.match(css, /backdrop-filter:\s*none/, 'install modal has no GPU blur (D07 override 2026-12-12)');
  assert.ok(balanced(css));
});

// ---------- (c) intelligence notifications ----------

test('action allowlist covers 4 drawers and 8 verified routes', () => {
  const lib = read('lib/notification_center.php');
  assert.ok(lib.includes('function vayuma_nc_action_allowlist('));
  for (const d of ['activity', 'money', 'produce', 'scout']) assert.ok(lib.includes(`'${d}'`), d);
  const routes = ['farmer_dashboard.php#fd-schedule', 'farmer_dashboard.php#fd-checklist',
    'crop_health.php#ch-scout', 'calendar.php', 'my_produce.php',
    'market_connect.php', 'expenses.php', 'my_farms.php'];
  for (const r of routes) assert.ok(lib.includes(r), r);
});

test('every allowlisted target resolves to a real file and anchor', () => {
  for (const f of ['farmer_dashboard.php', 'crop_health.php', 'calendar.php',
      'my_produce.php', 'market_connect.php', 'expenses.php', 'my_farms.php']) {
    assert.ok(fs.existsSync(path.join(root, f)), f);
  }
  const dash = read('farmer_dashboard.php');
  assert.ok(dash.includes('id="fd-schedule"'));
  assert.ok(dash.includes('id="fd-checklist"'));
  assert.ok(!dash.includes('id="today-tasks"'));
  assert.ok(read('crop_health.php').includes('id="ch-scout"'));
  const lib = read('lib/notification_center.php');
  assert.ok(!lib.includes('#today-tasks'));
});

test('drawer targets validate end to end: writer, destination, client, opener', () => {
  const writer = read('lib/farm_notifications.php');
  assert.match(writer, /drawer:\(\?:activity\|money\|produce\|scout\)/);
  const lib = read('lib/notification_center.php');
  assert.match(lib, /drawer:\(\?:activity\|money\|produce\|scout\)/);
  assert.ok(lib.includes("return ['farmer_dashboard.php#drawer-' . $drawer, $label];"));
  assert.ok(lib.includes("'drawer' => $item['drawer'] ?? ''"));
  const qd = read('assets/js/quick-drawers.js');
  assert.ok(qd.includes('window.vayumaQuickDrawer = { open: openAllowed, close: close };'));
  assert.match(qd, /\^#drawer-\(activity\|money\|produce\|scout\)\$/);
  const js = read('assets/js/notification-center.js');
  assert.ok(js.includes('window.vayumaQuickDrawer.open(drawer)'));
});

test('bell panel renders actions and 44px dismiss with offline fallback', () => {
  const js = read('assets/js/notification-center.js');
  for (const tok of ['vy-nc-panel', 'vy-nc-panel__dismiss', 'vy-nc-dismissed-',
    "post('dismiss'", 'beaconRead(item.id)', 'closePanel()']) assert.ok(js.includes(tok), tok);
  const css = read('assets/css/notification-center.css');
  for (const tok of ['.vy-nc-panel {', 'rgba(10, 22, 17, 0.74)',
    'backdrop-filter: none', '@media (max-width: 639px)',
    '.vy-nc-panel__dismiss']) assert.ok(css.includes(tok), tok);
  assert.ok(balanced(css));
});

test('generation dedupes per farm/day; dismissal is CSRF-protected POST', () => {
  const dp = read('lib/farm_daily_plan.php');
  assert.ok(dp.includes(`'dplan:' . $farmId . ':' . $date`));
  assert.ok(dp.includes(`['action_url' => 'farmer_dashboard.php#fd-checklist']`));
  const mig = read('database/migrations/agronomy_intelligence_core.sql');
  assert.ok(mig.includes('UNIQUE KEY uq_notification_dedupe (dedupe_key)'));
  const api = read('api/notification_center.php');
  assert.ok(api.includes(`'feed', 'read', 'dismiss', 'read_all'`));
  assert.ok(api.includes('vayuma_csrf_valid()'));
  assert.ok(api.includes('vayuma_nc_dismiss($conn, $userId, $id)'));
  const bell = read('includes/notification_bell.php');
  assert.ok(bell.includes('assets/css/notification-center.css?v=4'));
  assert.ok(bell.includes('assets/js/notification-center.js?v=4'));
  for (const k of ['panelTitle', 'panelEmpty', 'panelClose', 'panelRetry']) assert.ok(bell.includes(k), k);
});

test('asset versions bumped; service worker cache rotates', () => {
  const dash = read('farmer_dashboard.php');
  assert.ok(dash.includes('assets/css/farmer-dashboard.css?v=19'));
  assert.ok(dash.includes('assets/js/quick-drawers.js?v=3'));
  assert.ok(read('includes/pwa.php').includes('frontend/css/pwa-install.css?v=install-8')); // 2026-12-12 T26: installed-state CTA style (relabel instead of hide)
  assert.ok(read('includes/pwa.php').includes('frontend/js/pwa.js?v=install-10')); // 2026-12-12 T26: install CTAs relabel instead of hiding (welcome buttons stay visible)
  // 2026-12-13 PWA finish (pin override): cache bumped to v54 with the new
// marketplace precache set — version pins track the current CACHE name.
assert.match(read('sw.js'), /const CACHE = 'vayuma-public-v54'/);
});
