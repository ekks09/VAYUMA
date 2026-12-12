// 2026-12-11 — agri online store contract (user spec).
//
// The marketplace is rebuilt as a Kilimall/Jumia-style online store: feed
// first (2-column compact product grid with endless scroll), a smart search
// bar with category-scoped suggestions (crops, fertilizers, seeds, ...), a
// category catalog covering ALL agricultural practices, and small
// mobile-first components — no big button designs. Quote/order flows stay
// intact inside the store. Earlier design pins (the old market board) were
// replaced per the user's explicit override.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs'), path = require('node:path');
const root = path.join(__dirname, '../vayuma');
const read = f => fs.readFileSync(path.join(root, f), 'utf8');

test('category catalog matches all agricultural practices', () => {
  const sql = read('database/migrations/2026_12_market_store_categories.sql');
  for (const cat of ['Fertilizers', 'Seeds & Seedlings', 'Agrochemicals', 'Animal Feed',
    'Veterinary & Medicines', 'Farm Tools & Equipment', 'Irrigation & Water',
    'Soil & Compost', 'Packaging & Storage']) {
    assert.ok(sql.includes(cat), cat);
  }
  assert.ok(sql.includes('ON DUPLICATE KEY UPDATE'), 'idempotent seed');
  const page = read('market_connect.php');
  assert.ok(page.includes('mkt-cat-tile'), 'category tiles');
  assert.ok(page.includes('vayuma_ms_fetch_categories'), 'catalog from the store lib');
});

test('feed first: product grid is the home surface, 20 per page, endless scroll', () => {
  const lib = read('lib/market_store.php');
  assert.ok(lib.includes("define('VAYUMA_MS_PAGE_SIZE', 20)"), '20 compact cards per page');
  assert.ok(lib.includes('vayuma_ms_render_card('), 'shared card renderer');
  const css = read('assets/css/storefront.css');
  assert.ok(css.includes('.mkt-feed {'), 'grid container');
  assert.ok(css.includes('grid-template-columns: repeat(2'), 'two-column mobile grid');
  const page = read('market_connect.php');
  assert.ok(page.includes('id="mktFeed"'), 'feed container');
  assert.ok(page.includes('mkt-load-more'), 'load-more fallback');
  const js = read('assets/js/market-store.js');
  assert.ok(js.includes('api/market/feed.php'), 'paged feed endpoint');
  assert.ok(js.includes('IntersectionObserver'), 'auto-fetch near bottom');
});

test('smart search: category-scoped input with live suggestions', () => {
  const page = read('market_connect.php');
  assert.ok(page.includes('id="mktSearchInput"'), 'search input');
  assert.ok(page.includes('name="category_id"'), 'category scope select');
  assert.ok(page.includes('id="mktSuggest"'), 'suggestions dropdown');
  const api = read('api/market/suggest.php');
  assert.ok(api.includes('vayuma_ms_suggest('), 'suggestions endpoint');
  const js = read('assets/js/market-store.js');
  assert.ok(js.includes('api/market/suggest.php'), 'suggest fetch');
  assert.ok(js.includes('Categories') && js.includes('Products'), 'category + product suggestions');
});

test('compact components: micro-badges, mini buttons, never big designs', () => {
  const css = read('assets/css/storefront.css');
  assert.ok(css.includes('.mkt-mini-btn'), 'mini action buttons');
  assert.ok(css.includes('.mkt-pill'), 'micro badges');
  assert.ok(css.includes('.mkt-cat-tile'), 'compact category tiles');
  assert.ok(css.includes('min-height: 28px'), 'mini buttons stay small');
  assert.ok(css.includes('min-height: 44px'), 'chips stay thumb-safe');
  const lib = read('lib/market_store.php');
  assert.ok(lib.includes('mkt-product-card__actions'), 'single compact action row');
});

test('store keeps the real flows: quotes, orders, seller links', () => {
  const page = read('market_connect.php');
  assert.ok(page.includes('value="accept" data-busy-label='), 'accept quote');
  assert.ok(page.includes('value="counter" data-busy-label='), 'counter quote');
  assert.ok(page.includes('value="decline" data-busy-label='), 'decline quote');
  assert.ok(page.includes('value="withdraw" data-busy-label='), 'withdraw quote');
  assert.ok(page.includes('rfq_requests'), 'buyer requests board');
  assert.ok(page.includes('market_connect.php?view=wanted'), 'buy requests view');
  const lib = read('lib/market_store.php');
  assert.ok(lib.includes('#request-produce'), 'order deep-link');
  assert.ok(lib.includes('#message-seller'), 'message deep-link');
  assert.ok(lib.includes('my_produce.php'), 'owner management links');
  assert.ok(lib.includes('data-busy-label="Sending…"'), 'request-quote busy lock');
});

test('endpoints allowlisted for the store', () => {
  const ht = read('api/market/.htaccess');
  assert.ok(ht.includes('^(feed|suggest)\\.php$'), 'feed + suggest exposed');
  const feed = read('api/market/feed.php');
  assert.ok(feed.includes('VAYUMA_MS_PAGE_SIZE'), 'paged by the same limit');
  assert.ok(feed.includes('hasMore'), 'hasMore flag for endless scroll');
});
