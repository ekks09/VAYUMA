'use strict';
/**
 * Marketplace = Kenyan marketplace anatomy on VAYUMA tokens, with the PWA
 * build rules pinned: one-line filter bar (search + chips + sort + count +
 * clear-all), For sale vs Buy requests split, category tiles as active entry
 * points (feed + zero state), high-signal listing cards (KES/unit, location,
 * negotiable + verified tags), async busy locks, safe-area padding, and the
 * z-index hierarchy (dock < sheets < drawers < toasts).
 */
const { test } = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '..', 'vayuma');
const read = (p) => fs.readFileSync(path.join(root, p), 'utf8');

test('one-line filter & sort bar: search, chips, sort, count, clear-all', () => {
  const market = read('market_connect.php');
  assert.ok(market.includes('class="mkt-bar"'), 'compact bar');
  assert.ok(market.includes('name="search"') && market.includes('name="sort"'), 'search + sort');
  assert.ok(market.includes('name="availability"') && market.includes('name="verified"'), 'quick chips keep filter names');
  assert.ok(market.includes('class="mkt-bar__count tnum"'), 'result count on the bar');
  assert.ok(market.includes('mkt-chip--clear'), 'clear-all action');
  assert.ok(market.includes('class="mkt-more"') && market.includes('name="location"'), 'mobile more-filters drawer');
  assert.ok(market.includes('name="min_price"') && market.includes('name="max_price"'), 'price range kept');
  const css = read('assets/css/storefront.css');
  assert.ok(/\.mkt-chip \{[^}]*min-height: 44px/s.test(css), 'chips are thumb-friendly');
});

test('For sale vs Buy requests split (Agrisoko anatomy)', () => {
  const market = read('market_connect.php');
  assert.ok(market.includes('class="mkt-tabs"'), 'section tabs');
  assert.ok(market.includes('market_connect.php?view=wanted'), 'buy requests view');
  assert.ok(market.includes('rfq_requests'), 'buyer requests sourced from the RFQ board');
  // Pin override 2026-12-15 user (market polish + community feed reality pass): market copy syncs strictly to the language
  // toggle — both CTAs now render through t() with copy in language.php.
  assert.ok(market.includes("t('mkt_wanted_cta')") && market.includes("t('mkt_quote_respond')"), 'both CTAs via t()');
  const lang3 = read('includes/language.php');
  assert.ok(lang3.includes('Post a buyer request') && lang3.includes('Respond with a quote'), 'CTA copy in language.php');
  assert.ok(market.includes("($mktView === 'wanted')"), 'server-side view split');
});

test('category tiles are active entry points in feed AND zero state', () => {
  // 2026-12-13 user override (Kilimall store rebuild): the 26-tile grid with
  // per-category counts is replaced by exactly 8 quick category icons and the
  // zero state is a single card. Pins updated: the quick grid + ready card.
  const market = read('market_connect.php');
  assert.ok(market.includes('class="mkt-cats"'), 'browse grid');
  assert.ok(market.includes("'label' => 'All Items'"), '8 quick categories incl. All Items');
  assert.ok(market.includes('mkt-empty-card'), 'single-card zero state');
  assert.ok(market.includes('mkt-ready'), 'ready state kept');
});

test('listing cards carry the high-signal set', () => {
  // 2026-12-11 user override: cards render from lib/market_store.php (shared
  // with the endless feed); the page keeps the KES helper and location filter.
  const lib = read('lib/market_store.php');
  assert.ok(lib.includes('is-negotiable'), 'negotiable tag');
  assert.ok(lib.includes('is-verified'), 'verified seller badge');
  const market = read('market_connect.php');
  assert.ok(market.includes('vayuma_market_kes'), 'KES helper');
  // 2026-12-13 user override: the free-text location prompt is replaced by the
  // "All Counties" dropdown in the sticky filter strip.
  // Pin override 2026-12-15 user (market header collisions — farmer-first mobile redesign): the label syncs to the language toggle —
  // market_connect wires t('mkt_filter_counties'); copy lives in language.php.
  assert.ok(market.includes("t('mkt_filter_counties')"), 'county dropdown via t()');
  assert.ok(read('includes/language.php').includes('All Counties'), 'county label (language.php)');
  assert.ok(market.includes('name="location"'), 'location filter intact');
});

test('async busy locks on every quote action', () => {
  const market = read('market_connect.php');
  for (const v of ['accept', 'counter', 'decline', 'withdraw']) {
    assert.ok(market.includes(`value="${v}" data-busy-label=`), v + ' locked');
  }
  assert.ok(read('lib/market_store.php').includes('data-busy-label="Sending…"'), 'request-quote locked');
  // 2026-12-12 community rebuild: submit busy state lives in the new feed
  // client (composer + comment send show "Posting…").
  const comm = read('assets/js/community.js');
  assert.ok(comm.includes("'Posting…'"), 'comment submits locked');
});

test('build rules: z-hierarchy, safe areas, numerals, motion', () => {
  const brand = read('frontend/css/brand-system.css');
  const dockZ = Number((brand.match(/position: fixed; z-index: (\d+)/) || [])[1]);
  const sheetZ = Number((brand.match(/\.m-sheet--panel \{[\s\S]*?z-index: (\d+)/) || [])[1]);
  const logs = read('assets/css/log-sheets.css');
  const drawerZ = Number((logs.match(/z-index: (\d+)/) || [])[1]);
  assert.ok(dockZ < sheetZ && sheetZ < drawerZ, `dock ${dockZ} < sheets ${sheetZ} < drawers ${drawerZ}`);
  const social = read('assets/css/community-social.css');
  assert.ok(social.includes('env(safe-area-inset-bottom)'), 'community clears the dock');
  const css = read('assets/css/storefront.css');
  assert.ok(css.includes('env(safe-area-inset-bottom)'), 'storefront clears the dock');
  assert.ok(css.includes('prefers-reduced-motion'), 'motion discipline');
  const market = read('market_connect.php');
  assert.ok(market.includes('tnum'), 'tabular numerals on money/counts');
});
