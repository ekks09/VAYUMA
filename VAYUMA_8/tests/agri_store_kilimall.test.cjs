'use strict';
// 2026-12-13 user-ordered Kilimall-style rebuild of the Agri Store
// (market_connect.php). Spec pins: sticky search header (+ Sell pill), exactly
// 8 quick category icons (4x2, NO counters — user override of the count chip),
// 96px emerald promo, sticky filter strip, 2-col product grid with county
// badge + bold KES price + full-width Order/WhatsApp button, single-card empty
// state (mkt-cats--empty removed per user order), all styles scoped under
// .vayuma-store so other surfaces never pick them up.
const fs = require('fs');
const path = require('path');
const test = require('node:test');
const assert = require('node:assert');
const root = path.resolve(__dirname, '..', 'vayuma');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');

test('store styles are scoped under .vayuma-store and nowhere else loads them', () => {
  const css = read('assets/css/storefront.css');
  assert.ok(css.includes('.vayuma-store .mkt-store-head'), 'header rules scoped');
  assert.ok(css.includes('.vayuma-store .mkt-cats'), 'category grid scoped');
  assert.ok(css.includes('.vayuma-store .mkt-product-card'), 'card rules scoped');
  const market = read('market_connect.php');
  assert.ok(market.includes('va-page-main vayuma-store'), 'store page carries the scope class');
  const community = read('community.php');
  assert.ok(!community.includes('storefront.css'), 'community never loads storefront.css');
  const css2 = read('assets/css/storefront.css');
  assert.ok(css2.includes('#0B1210'), 'dark store canvas');
});

test('sticky search header: back, rounded search, + Sell pill', () => {
  const market = read('market_connect.php');
  assert.ok(market.includes('mkt-store-head'), 'header container');
  assert.ok(market.includes('id="mktStoreBack"'), 'back arrow');
  // Pin override 2026-12-15 user (market polish + community feed reality pass): the placeholder syncs to the language toggle
  // and is short enough to never truncate ("Search crops..." / "Tafuta mazao...").
  assert.ok(market.includes("t('mkt_search_crops')"), 'spec placeholder via t()');
  assert.ok(read('includes/language.php').includes('Search crops...'), 'EN placeholder in language.php');
  assert.ok(read('includes/language.php').includes('Tafuta mazao...'), 'SW placeholder in language.php');
  assert.ok(market.includes('mkt-store-head__sell'), 'Sell pill');
  // Pin override 2026-12-15 user (market polish + community feed reality pass): + Sell syncs to the language toggle (+ Uza in SW).
  assert.ok(market.includes("t('mkt_sell')"), 'spec Sell label via t()');
  assert.ok(read('includes/language.php').includes("'+ Sell'"), 'EN Sell in language.php');
  assert.ok(market.includes('add_produce.php'), 'Sell points at the listing flow');
  const css = read('assets/css/storefront.css');
  assert.ok(/\.vayuma-store \.mkt-store-head \{[^}]*top: 0/s.test(css), 'sticky at top');
  assert.ok(/\.vayuma-store \.mkt-store-head \{[^}]*z-index: 40/s.test(css), 'z-40');
  assert.ok(/\.vayuma-store \.mkt-store-head__search \{[^}]*height: 40px/s.test(css), '40px search');
  assert.ok(/\.vayuma-store \.mkt-store-head__search \{[^}]*border-radius: 9999px/s.test(css), 'rounded search');
  assert.ok(/#10B981/.test(css), 'emerald accent');
  const js = read('assets/js/market-store.js');
  assert.ok(js.includes('mktStoreBack'), 'back arrow wired');
});

test('exactly 8 quick category icons in a 4x2 grid, no counters (user override)', () => {
  const market = read('market_connect.php');
  // Pin update 2026-12-14 (user master prompt: rename "Dairy & Eggs" to
  // "Dairy" so all 8 tiles fit cleanly at 360px).
  for (const label of ['Cereals', 'Vegetables', 'Fruits', 'Dairy', 'Livestock', 'Seeds', 'Fertilizer', 'All Items']) {
    assert.ok(market.includes(`'label' => '${label}'`), `${label} present`);
  }
  assert.ok(!market.includes('<span class="mkt-cat-tile__count tnum">0</span>'), 'zero counters removed from markup');
  const css = read('assets/css/storefront.css');
  // Pin update 2026-12-14 (master prompt: repeat(4, minmax(0, 1fr)) so the
  // 4th tile can never overflow the viewport).
  assert.ok(/\.vayuma-store \.mkt-cats \{[^}]*repeat\(4, minmax\(0, 1fr\)\)/s.test(css), '4-column icon grid');
  // 2026-12-13 UI audit (user order): clean 48px squircles.
  assert.ok(/\.vayuma-store \.mkt-cat-tile__badge \{[^}]*width: 48px/s.test(css), '48px badge');
  assert.ok(/\.vayuma-store \.mkt-cat-tile__badge \{[^}]*border-radius: 14px/s.test(css), '14px radius');
  assert.ok(/\.vayuma-store \.mkt-cat-tile__name \{[^}]*font-size: 11px/s.test(css), '11px label');
  assert.ok(/\.vayuma-store \.mkt-cat-tile__name \{[^}]*white-space: nowrap/s.test(css), 'nowrap label');
  assert.ok(css.includes('.vayuma-store .mkt-cat-tile__count { display: none; }'), 'count chips hidden (user order)');
});

test('promo banner + sticky filter strip', () => {
  const market = read('market_connect.php');
  // Pin override 2026-12-15 user (market header collisions — farmer-first mobile redesign): banner copy lives in language.php (both blocks).
  assert.ok(read('includes/language.php').includes('Direct Farm-to-Buyer Market'), 'banner headline (language.php)');
  // Pin override 2026-12-15 user (market header collisions — farmer-first mobile redesign): market copy now syncs strictly to the top
  // language toggle — literals live in includes/language.php (both blocks).
  const lang = read('includes/language.php');
  assert.ok(lang.includes('Zero middlemen'), 'banner subtext (language.php)');
  assert.ok(lang.includes("'mkt_list_produce' => 'List Produce'"), 'banner CTA (language.php)');
  assert.ok(lang.includes('All Counties'), 'county dropdown (language.php)');
  assert.ok(lang.includes('mkt_sort_price_low'), 'sort label via t()');
  assert.ok(market.includes("t('mkt_sort_price_low')"), 'sort wired to language');
  assert.ok(market.includes('name="verified"'), 'verified toggle chip');
  const css = read('assets/css/storefront.css');
  assert.ok(/\.vayuma-store \.mkt-promo \{[^}]*height: 96px/s.test(css), '96px banner');
  assert.ok(/\.vayuma-store \.mkt-promo \{[^}]*border-radius: 14px/s.test(css), '14px banner radius');
  assert.ok(/\.vayuma-store \.mkt-bar \{[^}]*position: sticky/s.test(css), 'strip sticky');
  // Pin override 2026-12-15 user (market header collisions — farmer-first mobile redesign): row 2 is a scrollable chip rail — children
  // keep full labels (flex-shrink: 0 + nowrap) and the row scrolls instead.
  assert.ok(/\.vayuma-store \.mkt-bar__row > \* \{ flex-shrink: 0; white-space: nowrap; \}/.test(css), 'no truncation in the chip rail');
  assert.ok(/\.vayuma-store \.mkt-bar__row \{[^}]*overflow-x: auto/s.test(css), 'rail scrolls when crowded');
  // Pin addition 2026-12-15 user (market polish + community feed reality pass): the two dropdowns sit in a fixed 2-col grid so
  // the right border and chevron never clip at the viewport edge.
  assert.ok(/\.vayuma-store \.mkt-bar__selects \{[^}]*grid-template-columns: 1fr 1fr/s.test(css), 'selects in a 2-col grid');
  assert.ok(market.includes('mkt-bar__selects'), 'select grid present in markup');
});

test('2-col product cards: county badge, bold KES price, full-width Order / WhatsApp', () => {
  const css = read('assets/css/storefront.css');
  assert.ok(css.includes('.mkt-feed') && /grid-template-columns: repeat\(2/.test(css), '2-column grid kept');
  assert.ok(/\.vayuma-store \.mkt-card-order \{[^}]*height: 34px/s.test(css), '34px action button');
  assert.ok(/\.vayuma-store \.mkt-card-order \{[^}]*border-radius: 8px/s.test(css), '8px action radius');
  const lib = read('lib/market_store.php');
  assert.ok(lib.includes('mkt-product-card__county'), 'county badge on the image');
  assert.ok(lib.includes('✓ Verified Farmer'), 'verified farmer line');
  assert.ok(lib.includes("' / WhatsApp</a>"), 'Order / WhatsApp button');
  assert.ok(lib.includes('mkt-product-card__price tnum'), 'bold tabular price');
  assert.ok(/\.vayuma-store \.mkt-product-card__price \{[^}]*font-size: 16px/s.test(css), '16px price');
  assert.ok(/\.vayuma-store \.mkt-product-card__title \{[^}]*font-size: 13px/s.test(css), '13px title');
  assert.ok(/-webkit-line-clamp: 2/.test(css), '2-line title clamp');
  assert.ok(/grid-template-columns: repeat\(2, 1fr\)/.test(css) || css.includes('repeat(2,1fr)') || /repeat\(2/.test(css), 'repeat(2,1fr) feed grid');
});

test('empty state is a single card — mkt-cats--empty grid deleted (user order)', () => {
  const market = read('market_connect.php');
  assert.ok(market.includes('mkt-empty-card'), 'single empty card');
  // Pin override 2026-12-15 user (market header collisions — farmer-first mobile redesign): one unified empty state, one List Produce CTA,
  // copy strictly through the language toggle (never mixed Sw/En).
  assert.ok(market.includes("t('mkt_empty_title')") && market.includes("t('mkt_list_produce')"), 'empty copy + CTA via t()');
  const lang2 = read('includes/language.php');
  assert.ok(lang2.includes('No produce listed yet'), 'EN empty title in language.php');
  assert.ok(lang2.includes('Bado hakuna mazao sokoni'), 'SW empty title in language.php');
  assert.ok(market.includes('mkt-ready'), 'store-ready pins survive on the empty card');
  assert.ok(!market.includes('mkt-cats--empty'), 'the 26-tile empty grid is gone');
});
