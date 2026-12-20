'use strict';
// 2026-12-13 mobile UI defect audit (user order): the store must render as one
// compact sticky header + clean filters + readable tabs + unclipped banner +
// uniform 48px category squircles, with no floating widget covering content.
const fs = require('fs');
const path = require('path');
const test = require('node:test');
const assert = require('node:assert');
const root = path.resolve(__dirname, '..', 'vayuma');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');

test('single 52px store header — global bars hidden', () => {
  const market = read('market_connect.php');
  assert.ok(market.includes('$hideDashboardTopbar = true'), 'global top bar hidden in store');
  assert.ok(market.includes('$hideWorkspaceBack = true'), 'back-pill row hidden in store');
  assert.ok(market.includes("if (empty($hideWorkspaceBack)) { $workspaceBackMenu = false; require __DIR__ . '/includes/workspace_back.php'; }"), 'back pill include is guarded — renders nothing in store view');
  const ui = read('includes/ui_simple.php');
  assert.ok(ui.includes('empty($hideDashboardTopbar)'), 'top bar honours the flag');
  const detail = read('produce_details.php');
  assert.ok(detail.includes('$hideDashboardTopbar = true'), 'product page too');
  const css = read('assets/css/storefront.css');
  assert.ok(/\.vayuma-store \.mkt-store-head \{[^}]*height: 52px/s.test(css), '52px header');
  assert.ok(/\.vayuma-store \.mkt-store-head__search \{[^}]*padding-right: 42px/s.test(css), 'search glyph never overlaps text');
});

test('merged filter row: one compact scrolling row (2026-12-14 master prompt)', () => {
  // Pin rewrite 2026-12-14 (user: "merge the filter rows so produce listings
  // appear higher on the screen"): the two stacked rows are gone.
  const market = read('market_connect.php');
  assert.ok(!market.includes('mkt-bar__row1'), 'row 1 markup removed');
  assert.ok(!market.includes('mkt-bar__row2'), 'row 2 markup removed');
  const css = read('assets/css/storefront.css');
  // Pin override 2026-12-14 (user master prompt: "merge the filter rows so
  // produce listings appear higher"): county/sort/verified/count/clear share
  // ONE scrolling row instead of two stacked grids.
  assert.ok(!css.includes('mkt-bar__row1'), 'two stacked filter rows removed');
  assert.ok(/\.vayuma-store \.mkt-bar__row \{[^}]*overflow-x: auto/s.test(css), 'merged filter row scrolls');
  assert.ok(!css.includes('mkt-bar__row2'), 'meta row rule removed');
  assert.ok(/\.vayuma-store \.mkt-bar__count \{[^}]*nowrap/s.test(css), 'count never clipped');
});

test('readable tabs, unclipped banner, clean 48px squircles', () => {
  const css = read('assets/css/storefront.css');
  assert.ok(/\.vayuma-store \.mkt-tabs \.mkt-tab \{[^}]*#D1D5DB/s.test(css), 'tab text legible');
  assert.ok(/\.vayuma-store \.mkt-tabs \.mkt-tab \{[^}]*#374151/s.test(css), 'tab border');
  assert.ok(/\.vayuma-store \.mkt-promo \{[^}]*min-height: 84px/s.test(css), 'banner never clips');
  assert.ok(/\.vayuma-store \.mkt-promo \{[^}]*height: auto/s.test(css), 'banner grows with text');
  assert.ok(/\.vayuma-store \.mkt-cat-tile__badge \{[^}]*width: 48px/s.test(css), '48px badge');
  assert.ok(/\.vayuma-store \.mkt-cat-tile__badge \{[^}]*background: #13221C/s.test(css), 'uniform squircle');
  assert.ok(/@media \(max-width: 600px\) \{[\s\S]*?\.vayuma-store \.mkt-promo \{[\s\S]*?flex-direction: column/s.test(css), 'promo stacks on phone widths so copy is not crushed beside the CTA');
  assert.ok(/\.vayuma-store \.mkt-promo__copy \{[^}]*width: 100%/s.test(css), 'mobile promo copy receives full width');
  const market = read('market_connect.php');
  for (const icon of ['icon-dairy.png', 'icon-livestock.png', 'icon-fertilizer.png', 'icon-allitems.png']) {
    assert.ok(market.includes(icon), icon + ' used (no letter squares)');
  }
});

test('floating widget and bottom nav never cover content', () => {
  const css = read('assets/css/storefront.css');
  assert.ok(css.includes('body:has(.vayuma-store) .vayuma-ai-fab { display: none; }'), 'AI shield hidden in store');
  // Pin override 2026-12-15 user (market header collisions — farmer-first mobile redesign): the heading sliced behind the bottom nav at
  // 92px on home-indicator devices — clearance raised to 120px.
  assert.ok(/\.vayuma-store \{[^}]*padding-bottom: 120px/s.test(css), 'bottom nav clears the last row');
});
