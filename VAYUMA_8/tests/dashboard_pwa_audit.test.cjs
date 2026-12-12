// VAYUMA TRIX — Farmer Dashboard PWA static audit (master spec §16, 2026-12-12).
// The browser matrix (tests/dashboard.layout.spec.js) runs in CI with
// Playwright; this file enforces the source-level guarantees of the same
// register so the repo battery can gate every change.
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..', 'vayuma');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');

test('D03: no literal HTML entities in dashboard data strings', () => {
  for (const f of ['farmer_dashboard.php', 'includes/dashboard_command.php',
    'includes/lang_dashboard.php', 'includes/lang_farm.php', 'lib/farm_daily_plan.php']) {
    const s = read(f);
    assert.ok(!/&(amp|lt|gt|quot|#\d+);/.test(s.replace(/&amp;(?=[a-z_]+[='])/g, '')),
      `${f}: literal entity found — escape at output via e()/h() only`);
  }
});

test('D04: dashboard CSS declares exactly one font family', () => {
  const files = ['assets/css/dashboard-pwa.css', 'assets/css/tokens.css',
    'assets/css/farmer-dashboard.css', 'assets/css/daily-plan.css',
    'assets/css/four-zone-overview.css', 'assets/css/dashboard.css'];
  for (const f of files) {
    for (const m of read(f).matchAll(/font-family\s*:([^;}]+)/g)) {
      assert.ok(/var\(--font/.test(m[1]) || /^(\s*)(inherit|unset|initial)$/.test(m[1]),
        `${f}: font-family outside var(--font): ${m[0]}`);
    }
  }
  const tok = read('assets/css/vayuma-tokens.css');
  const families = new Set([...tok.matchAll(/font-family:\s*"([^"]+)"/g)].map(m => m[1]));
  assert.strictEqual(families.size, 1, `exactly one declared family, got ${[...families]}`);
  assert.ok(!/JetBrains Mono/.test(tok), 'mono family removed');
});

test('D01 (2026-12-12 reversal): AI launcher returns, One-Tap FAB stays gone', () => {
  // USER ORDER 2026-12-12: "remove AI button from the header, return it as a
  // floating button on the right bottom side" — the D01 no-ai-fab opt-out is
  // reversed for the AI launcher; the header entry is deleted instead. The
  // One-Tap Entry FAB (dck-fab) remains banned.
  const dash = read('farmer_dashboard.php');
  assert.ok(!/noAiFab/.test(dash), 'dashboard keeps the AI launcher (opt-out removed)');
  assert.ok(!/class="dck-fab"/.test(dash), 'no One-Tap Entry FAB');
  const js = read('frontend/js/ai-chat.js');
  assert.ok(/noAiFab/.test(js), 'ai-chat still honours the opt-out for pages that need it');
  const css = read('assets/css/dashboard-pwa.css');
  assert.ok(/body\[data-no-ai-fab\]/.test(css), 'css fallback hides stray launchers');
});

test('§7 IA: money leads the field zones, today before crops', () => {
  const dash = read('farmer_dashboard.php');
  const order = ['fd-overview-hero', 'fd-zone-cash', 'fd-zone-wx',
    'fd-zone-focus', 'fd-zone-crop', 'fd-calendar__grid', 'fd-activity'];
  let prev = -1;
  for (const token of order) {
    const at = dash.indexOf(token);
    assert.ok(at > prev, `${token} appears after the previous zone (at=${at}, prev=${prev})`);
    prev = at;
  }
});

test('D10/D11: one ledger link, one season summary, no duplicate farms links', () => {
  const dash = read('farmer_dashboard.php');
  assert.strictEqual((dash.match(/fd_zone_cashflow_view/g) || []).length, 1, 'one Open full ledger');
  assert.strictEqual((dash.match(/farm_analysis\.php/g) || []).length, 1, 'one ledger destination');
  assert.strictEqual((dash.match(/class="fd-export-row"/g) || []).length, 1, 'one season summary surface');
  const viewFarms = (dash.match(/view_farms\.php|crop_calendar\.php/g) || []).length;
  assert.ok(viewFarms <= 2, 'farms list linked at most twice (hero pill + farm row)');
});

test('D15: forecast is date-keyed to Africa/Nairobi and shows three days', () => {
  const dash = read('farmer_dashboard.php');
  assert.ok(dash.includes('$fdZoneTodayIso'), 'today computed in Nairobi time');
  assert.ok(dash.includes('$fdZoneDayDate < $fdZoneTodayIso'), 'past days drop');
  assert.ok(dash.includes('count($fdZoneOutlook) >= 3'), 'three day columns');
  assert.ok(dash.includes("=== $fdZoneTodayIso"), 'Today label keyed to the date');
  const live = read('lib/farm_weather_live.php');
  assert.ok(live.includes("'timezone' => 'Africa/Nairobi'"), 'fetch pinned to Nairobi');
  assert.ok(live.includes("date_default_timezone_set('Africa/Nairobi')"), 'runtime TZ pinned');
});

test('D26: digest keeps only real analyzer rows', () => {
  const deck = read('includes/dashboard_command.php');
  assert.ok(!deck.includes('data-dck-cadence-set'), 'no filter chips');
  assert.ok(!deck.includes('Pest risk advisories arrive here first'), 'no marketing bullets');
  assert.ok(deck.includes('vayuma_agro_next_actions'), 'real next-action row kept');
});

test('D27: no duplicated small crop cards', () => {
  const deck = read('includes/dashboard_command.php');
  assert.ok(!deck.includes('data-dck-crop'), 'crop chip tiles deleted');
  assert.ok(!deck.includes('data-dck-sell'), 'tile sell action deleted');
});

test('D23/D24: soft-delete with Undo and fading status', () => {
  const js = read('assets/js/daily-plan.js');
  assert.ok(js.includes('undoSnack'), 'undo snackbar implemented');
  assert.ok(js.includes('_vyFade'), 'status fades after 3s');
  assert.ok(read('includes/lang_farm.php').includes("'plan_undo'"), 'Undo translated');
});

test('§16 hooks: data-crop-card, data-task-counter, .forecast exist', () => {
  const dash = read('farmer_dashboard.php');
  assert.strictEqual((dash.match(/data-crop-card/g) || []).length, 1, 'unique crop card hook');
  assert.ok(dash.includes('forecast'), 'forecast grid hook');
  assert.ok(read('lib/farm_daily_plan.php').includes('data-task-counter'), 'task counter hook');
});

test('§6: tokens.css carries the spec palette and bottom padding formula', () => {
  const tok = read('assets/css/tokens.css');
  for (const token of ['--bg-canvas:#081C15', '--bg-card:#0F2920', '--emerald:#10B981',
    '--gold:#F59E0B', '--tap:44px', '--nav-h:64px']) {
    assert.ok(tok.includes(token), `token ${token}`);
  }
  const css = read('assets/css/dashboard-pwa.css');
  assert.ok(/calc\(var\(--nav-h[^;]*safe-area-inset-bottom/.test(css), 'scroll padding formula');
  assert.ok(css.includes('dialog.sheet'), 'bottom sheet primitive');
});
