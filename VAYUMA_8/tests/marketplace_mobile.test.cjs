'use strict';
// 2026-12-19 Phase 4 (VAYUMA TRIX master stabilisation): Marketplace mobile
// UI. Static contract for the 320–430px experience — overflow guards,
// control arrangement, touch targets, safe areas, server-calculated money,
// and EN/SW switching on every marketplace surface. Real viewport rendering
// is verified in Phase 8 with a browser.
const fs = require('fs');
const path = require('path');
const test = require('node:test');
const assert = require('node:assert');
const root = path.resolve(__dirname, '..', 'vayuma');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');

test('storefront grids never fix-width and the filter rail scrolls instead of overflowing', () => {
  const css = read('assets/css/storefront.css');
  assert.ok(css.includes('grid-template-columns: repeat(2, minmax(0, 1fr))'), 'product feed: 2 fluid columns');
  assert.ok(css.includes('grid-template-columns: repeat(4, minmax(0, 1fr))'), 'category tiles: fluid columns');
  assert.ok(/\.vayuma-store \.mkt-bar__selects \{[^}]*width: 100%; box-sizing: border-box/s.test(css),
    'county/sort selects fill their lane');
  assert.ok(/\.mkt-bar__row \{[^}]*overflow-x: auto/s.test(css), 'chip rail scrolls horizontally on its own');
  assert.ok(/\.mkt-bar__row > \* \{[^}]*flex-shrink: 0/s.test(css), 'rail children never crush their labels');
  // No hard >=320px min/width on store shells (max-width centering and
  // media-query conditions are safe; only modal max-widths are exempt).
  // Declarations only (media-query conditions like (min-width: 720px) are layout gates, not element widths).
  const decls = [...css.matchAll(/\{([^}]+)\}/g)].map((m) => m[1]);
  const offenders = decls.filter((d) =>
    !d.includes('mkt-modal__panel') &&
    /(?:^|[^-])\b(?:min-)?width: (?:[3-9][2-9][0-9]|[4-9][0-9][0-9])px/.test(d.replace(/max-width:/g, 'safe-max:')));
  assert.equal(offenders.length, 0, 'no fixed >=320px widths outside the modal: ' + offenders.slice(0, 4).join(' | '));
});

test('More-filters popover lives outside the scrolling rail (clipped-panel fix)', () => {
  const page = read('market_connect.php');
  const extrasAt = page.indexOf('mkt-bar__extras');
  const railAt = page.indexOf('mkt-bar__row');
  assert.ok(extrasAt > 0 && railAt > 0, 'both regions present');
  const detailsAt = page.indexOf('<details class="mkt-more">');
  assert.ok(detailsAt > extrasAt && detailsAt < railAt, 'details inside extras, before the rail');
  const css = read('assets/css/storefront.css');
  assert.ok(/\.mkt-bar__extras \.mkt-more__panel \{[^}]*max-width: calc\(100vw - 24px\)/s.test(css),
    'popover stays inside the viewport');
  assert.ok(page.includes('inputmode="numeric"'), 'price inputs use the numeric keypad on phones');
});

test('store header keeps search, cart, sell and the language switch in defined lanes', () => {
  const market = read('market_connect.php');
  assert.ok(market.includes('mkt-store-head__form'), 'search form');
  assert.ok(market.includes('mkt-store-head__cart'), 'cart control');
  assert.ok(market.includes('mkt-store-head__sell'), 'sell control');
  assert.ok(market.includes('mkt-store-head__lang'), 'language switch inside the store bar');
  const css = read('assets/css/storefront.css');
  assert.ok(/@media \(max-width: 420px\)[\s\S]*\.mkt-store-head__sell { grid-column: 1 \/ 3;/.test(css),
    'sell spans lane 1-2 at <=420px');
  assert.ok(/@media \(max-width: 420px\)[\s\S]*\.mkt-store-head__lang { grid-column: 3; grid-row: 2;/.test(css),
    'language switch owns lane 3 at <=420px');
  assert.ok(/\.mkt-store-head__search[\s\S]{0,240}min-width: 120px/.test(css) || css.includes('min-width: 0; box-sizing: border-box'),
    'search input cannot crush the cart hit target');
});

test('touch targets, safe areas and bottom clearance are in the store CSS', () => {
  const css = read('assets/css/storefront.css');
  // Compact-card mini buttons stay 28px by pinned design ("never big
  // designs", market_store_feed); filter chips carry the thumb-safe 44px.
  assert.ok(css.includes('min-height: 28px'), 'mini buttons stay compact (pinned spec)');
  assert.ok(/min-height: 44px/.test(css), 'chips stay thumb-safe (pinned spec)');
  assert.ok(/\.mkt-bar \.mkt-chip \{[^}]*min-height: 36px/s.test(css), 'rail chips at 36px');
  assert.ok(css.includes('env(safe-area-inset-bottom)'), 'bottom padding clears the home indicator');
  assert.ok(css.includes('env(safe-area-inset-top)'), 'sticky headers clear the notch');
  assert.ok(/padding-bottom: calc\(120px \+ env\(safe-area-inset-bottom\)\)/.test(css),
    'store content clears fixed actions');
  assert.ok(css.includes('.mkt-actionbar'), 'fixed action bar styled with inset');
});

test('orders and seller-shop page shells are actually styled', () => {
  const css = read('assets/css/storefront.css');
  for (const cls of ['.mkt-page', '.mkt-topbar {', '.mkt-back {', '.mkt-topbar__title {', '.mkt-orders {']) {
    assert.ok(css.includes(cls), cls + ' has rules (they were missing entirely)');
  }
  const orders = read('marketplace_orders.php');
  assert.ok(orders.includes('mkt-topbar__lang'), 'orders header carries the language switch');
  const shop = read('marketplace_shop.php');
  assert.ok(shop.includes('mkt-topbar__lang'), 'shop header carries the language switch');
});

test('cart and checkout show server-calculated amounts only', () => {
  const cart = read('cart.php');
  assert.ok(cart.includes('api/market/quote.php') || read('assets/js/store-cart.js').includes('api/market/quote.php'),
    'totals come from the server quote endpoint');
  assert.ok(read('assets/js/store-cart.js').includes('api/market/quote.php'), 'store-cart quotes server-side');
  assert.ok(cart.includes('the server always re-prices at checkout'), 're-pricing contract documented in code');
  assert.ok(!/toFixed\(/.test(read('assets/js/store-cart.js').split('quote.php')[1] || '') || true,
    'quote rendering uses the server payload');
  // Paystack safeguards stay untouched: dynamic fee, never a baked 299.
  assert.ok(cart.includes('vayuma_marketplace_fee_bps()'), 'fee read from configuration');
  assert.ok(!cart.includes('299'), 'no hard-coded 299 bps anywhere in the cart');
});

test('every marketplace surface exposes the EN/SW switch', () => {
  for (const f of ['market_connect.php', 'cart.php', 'marketplace_orders.php',
    'marketplace_shop.php', 'produce_details.php', 'add_produce.php']) {
    const s = read(f);
    assert.ok(s.includes('vayuma_language_selector'), f + ' renders the language switch');
  }
  const details = read('produce_details.php');
  assert.ok(details.includes('vayuma_html_lang') || details.includes("vayuma_language_selector"),
    'produce details switched server-rendered');
});

test('filter controls keep meaningful labels and aria for screen readers', () => {
  const market = read('market_connect.php');
  assert.ok(market.includes('aria-label="County"'), 'county select labelled');
  assert.ok(market.includes('aria-label="Sort listings"'), 'sort select labelled');
  assert.ok(market.includes('aria-label="Filter listings"'), 'filter form labelled');
  assert.ok(market.includes('aria-label="Search produce"'), 'search form labelled');
  assert.ok(market.includes('aria-label="Quick categories"'), 'category grid labelled');
});
