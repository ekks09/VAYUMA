// UI refinement / premium craft audit (spec §§3–4):
//  - premium-craft.css is a post-base layer with NO token declarations
//    (token fingerprints in standards_audit must stay valid), complete
//    component states, >=44px targets, pressed chip/follow states,
//    tabular numerals, sheet drag handle.
//  - Dock gaps closed: produce_details / my_produce / community_inbox
//    now include the floating dock (clearance rides the existing
//    body:has(.m-nav) fallback in brand-system.css).
//  - Dashboard duplicates removed: header List button (same target as
//    the Zone 2 pill), raw "+ Add farm" string, single weather verdict.
//  - KES standardized on farmer commerce surfaces; subscription /
//    receipt / payment surfaces keep KSh (asserted elsewhere).
//  - Raw-key guard: offline_status_all_synced exists in EN + SW.
//  - Behavioural (jsdom): produce-form chips flip aria-pressed, and a
//    manual edit clears the group.
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

let JSDOM = null;
try { ({ JSDOM } = require('jsdom')); } catch (e) { JSDOM = null; }

const root = path.join(__dirname, '..', 'vayuma');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');

test('premium-craft.css: post-base layer, zero token declarations', () => {
  const css = read('assets/css/premium-craft.css').replace(/\/\*[\s\S]*?\*\//g, '');
  assert.ok(!css.includes(':root'), 'no :root block (tokens stay fingerprint-locked)');
  // 2026-12-13 pin override (admin light-surface reset, user: "white on white
  // text"): body-scoped custom properties in the html body.va-admin-surface
  // remap are allowed. :root tokens stay fingerprint-locked in
  // vayuma-tokens.css (standards_audit); a body-scoped remap cannot leak into
  // the global token set. Everything else keeps the zero-declaration rule.
  const withoutScopedReset = css.replace(/html body\.va-admin-surface\s*\{[^}]*\}/g, '');
  assert.doesNotMatch(withoutScopedReset, /^\s*--[a-z0-9-]+\s*:/m, 'no custom-property declarations outside the scoped admin surface reset');
  assert.ok(css.includes('var(--va-'), 'reads tokens via var()');
});

test('premium-craft.css: complete states + 44px + tabular + hairlines', () => {
  const css = read('assets/css/premium-craft.css');
  assert.ok(css.includes(':focus-visible'), 'visible keyboard focus ring');
  assert.ok(css.includes('.va-btn--sm'), 'small-button target rule');
  assert.ok(css.includes('min-height: 44px'), '44px minimum tap target');
  assert.ok(css.includes('font-variant-numeric: tabular-nums'), 'tabular numerals utility');
  assert.ok(css.includes('.produce-chip[aria-pressed="true"]'), 'crop/unit chip pressed state');
  assert.ok(css.includes('.mkt-pill[aria-pressed="true"]'), 'storefront pill pressed state');
  assert.ok(css.includes('[data-vc-follow-toggle][aria-pressed="true"]'), 'follow pressed state');
  assert.ok(css.includes('html body .va-card'), 'layered card surface');
  assert.ok(css.includes('border: 1px solid var(--va-border)'), '1px hairline edge');
  assert.ok(css.includes('.m-sheet--panel::before'), 'sheet drag handle');
  assert.ok(css.includes('.va-btn:disabled'), 'disabled button state');
  assert.ok(css.includes('[aria-busy="true"]'), 'loading button state');
  assert.ok(css.includes('body:has(.onboard)'), 'staff portal light-surface reset beats dark brand canvas');
  assert.ok(css.includes('color-scheme: light'), 'staff portal native controls readable');
});

test('craft sheet: single source in pwa.php, direct links only where pwa is absent', () => {
  const pwa = read('includes/pwa.php');
  assert.strictEqual(pwa.match(/premium-craft\.css/g)?.length, 1, 'pwa.php loads craft exactly once');
  assert.ok(pwa.indexOf('premium-craft.css') > pwa.indexOf('brand-system.css'), 'craft loads after brand-system');
  assert.ok(read('includes/ui_simple.php').includes("require __DIR__ . '/pwa.php'"), 'ui_simple consumers covered via pwa.php');
  // Pages reached through pwa.php/ui_simple.php must NOT double-link it.
  for (const p of ['farmer_dashboard.php', 'community.php', 'market_connect.php',
                   'produce_details.php', 'add_produce.php', 'my_produce.php',
                   'my_orders.php', 'deliveries.php', 'seller_orders.php']) {
    assert.ok(!read(p).includes('premium-craft.css'), p + ' relies on pwa.php (no duplicate link)');
  }
  // Pages with neither pwa.php nor ui_simple.php link it directly, once.
  for (const p of ['profile.php', 'reset_password.php', 'verify_otp.php', 'farmer_export.php', 'community_inbox.php']) {
    assert.strictEqual(read(p).match(/premium-craft\.css/g)?.length, 1, p + ' links craft exactly once');
  }
});

test('dock gaps closed on the three pages that lacked it', () => {
  for (const p of ['produce_details.php', 'my_produce.php', 'community_inbox.php']) {
    assert.ok(read(p).includes("includes/mobile_bottom_nav.php"), p + ' includes the dock');
  }
  // Pages that already had the dock keep it.
  for (const p of ['farmer_dashboard.php', 'community.php', 'market_connect.php',
                   'add_produce.php', 'my_orders.php', 'deliveries.php', 'expenses.php']) {
    assert.ok(read(p).includes('mobile_bottom_nav'), p + ' still includes the dock');
  }
});

test('dashboard: setup CTA and finance actions are localized and direct', () => {
  const dash = read('farmer_dashboard.php');
  assert.ok(!dash.includes('fd_head_list'), 'no duplicate List header button');
  assert.ok(!dash.includes('fd-head-action'), 'duplicate header action removed');
  assert.ok(dash.includes('vayuma_fd_render_setup($fdSetup, $fdLang)'), 'setup CTA is localized');
  assert.ok(read('includes/components/floating_nav.php').includes("['List Produce', 'add_produce.php', 'produce', 'produce']"), 'produce listings remain one tap away');
});

test('dashboard: one weather bar replaces duplicate forecast and verdict cards', () => {
  const dash = read('farmer_dashboard.php');
  const bars = dash.match(/<section class="fd-zone-wx(?:\s|")/g) || [];
  assert.strictEqual(bars.length, 1, 'one weather bar');
  assert.doesNotMatch(dash, /wx_verdict|vayuma_aic_render\(/, 'no second weather verdict or advisory card');
});

test('KES standardized on farmer commerce; payment surfaces keep KSh', () => {
  for (const p of ['my_orders.php', 'deliveries.php', 'seller_orders.php', 'category.php',
                   'recommended.php', 'market_map.php', 'rfq.php', 'buy_product.php',
                   'budget_planner.php', 'buyer_dashboard.php', 'cooperative_dashboard.php',
                   'stakeholder_offers.php']) {
    assert.doesNotMatch(read(p), /KSh/, p + ' shows KES');
  }
  // Receipts/subscriptions are payment documents — KSh stays (see
  // subscription_receipts.test.cjs which asserts KSh amounts).
  assert.match(read('subscription_receipt.php'), /KSh/, 'receipt keeps KSh');
});

test('order totals carry tabular numerals', () => {
  assert.ok(read('my_orders.php').includes('<strong class="tnum">'), 'my_orders total is .tnum');
  assert.ok(read('deliveries.php').includes('<span class="tnum">'), 'deliveries total is .tnum');
  assert.ok(read('seller_orders.php').includes('<span class="tnum">'), 'seller_orders total is .tnum');
});

test('no raw offline key: offline_status_all_synced defined EN + SW', () => {
  const lang = read('includes/language.php');
  const hits = lang.match(/'offline_status_all_synced'\s*=>/g) || [];
  assert.strictEqual(hits.length, 2, 'defined once per dictionary (EN + SW)');
  assert.ok(read('includes/offline_sync.php').includes("$t('offline_status_all_synced')"), 'consumed via translator');
});

test('follow buttons render initial aria-pressed; JS flips it with the label', () => {
  // 2026-12-10 user override: the Reddit-style feed cards carry vote/comment/
  // share actions only — post-header follow left with the old circle UI.
  // Profile and lib follow toggles remain.
  // community_reddit.php was dropped 2026-12-24 (zero includes, zero script tags;
  // COMMUNITY_BUILD_LOG decision row 4). The vote pill is built in assets/js/community.js.
  assert.ok(read('assets/js/community.js').includes("el('div', 'cm-vote')"), 'community vote pill');
  assert.ok(read('profile.php').includes('data-vc-follow-toggle aria-pressed="'), 'profile follow');
  assert.ok(read('lib/value_chain_community.php').includes('data-vc-follow-toggle aria-pressed="'), 'lib follow');
  const js = read('assets/js/field-actions.js');
  assert.ok(js.includes("setAttribute('aria-pressed'"), 'flipFollow toggles aria-pressed');
});

test('SW v47 precaches premium-craft.css', () => {
  const sw = read('sw.js');
// 2026-12-13 PWA finish (pin override): cache bumped to v54 with the new
// marketplace precache set — version pins track the current CACHE name.
  assert.ok(sw.includes("const CACHE = 'vayuma-public-v54'"), 'cache rotated');
  assert.ok(sw.includes("['assets/css/premium-craft.css', 'text/css']"), 'craft sheet precached');
});

test('produce-form chips: aria-pressed management wired', () => {
  const js = read('assets/js/produce-form.js');
  assert.ok(js.includes('markPressed'), 'group pressed helper');
  assert.ok(js.includes("setAttribute('aria-pressed', 'false')"), 'chips initialise unpressed');
  assert.ok(read('add_produce.php').includes('produce-form.js?v=2'), 'script cache-busted');
});

test('behavioural: chip click presses, manual edit clears (jsdom)', { skip: !JSDOM && 'jsdom not installed' }, () => {
  const dom = new JSDOM(`<!DOCTYPE html><html><body>
    <input id="produce_name" type="text">
    <div data-chip-group="crop">
      <button type="button" data-chip-value="Maize">Maize</button>
      <button type="button" data-chip-value="Beans">Beans</button>
    </div>
    <select id="unit"><option value="kg">kg</option><option value="bags">bags</option></select>
    <input id="quantity" type="number">
    <div data-chip-group="unit">
      <button type="button" data-chip-unit="kg">Kilogram</button>
      <button type="button" data-chip-unit="bags" data-chip-qty="90">90kg bag</button>
    </div>
  </body></html>`, { runScripts: 'outside-only', pretendToBeVisual: true });
  const { window } = dom;
  window.eval(read('assets/js/produce-form.js'));
  const doc = window.document;
  const chips = doc.querySelectorAll('[data-chip-value]');
  assert.strictEqual(chips[0].getAttribute('aria-pressed'), 'false', 'starts unpressed');

  chips[1].click();
  assert.strictEqual(doc.getElementById('produce_name').value, 'Beans', 'chip fills the name field');
  assert.strictEqual(chips[1].getAttribute('aria-pressed'), 'true', 'clicked chip pressed');
  assert.strictEqual(chips[0].getAttribute('aria-pressed'), 'false', 'sibling stays unpressed');

  // Manual typing clears the group (the chip's own dispatched input
  // event must not undo the press — verified by the assert above).
  const name = doc.getElementById('produce_name');
  name.value = 'Sukuma wiki';
  name.dispatchEvent(new window.Event('input', { bubbles: true }));
  assert.strictEqual(chips[1].getAttribute('aria-pressed'), 'false', 'manual edit clears pressed state');

  const unitChips = doc.querySelectorAll('[data-chip-unit]');
  unitChips[1].click();
  assert.strictEqual(doc.getElementById('unit').value, 'bags', 'unit chip sets the select');
  assert.strictEqual(unitChips[1].getAttribute('aria-pressed'), 'true', 'unit chip pressed');
  assert.strictEqual(doc.getElementById('quantity').value, '90', 'bag chip prefills quantity');
});
