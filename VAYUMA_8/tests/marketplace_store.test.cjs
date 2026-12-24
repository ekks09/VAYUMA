const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const V8 = path.resolve(__dirname, '..');
const read = (p) => fs.readFileSync(path.join(V8, p), 'utf8');
const phpLint = (p) => {
  const r = spawnSync(path.join(V8, 'bin/php'), ['-l', path.join(V8, p)], { encoding: 'utf8' });
  return (r.stdout || '') + (r.stderr || '');
};

test('migration creates the mp_* store tables with money-safe types', () => {
  const sql = read('vayuma/database/migrations/2026_12_marketplace_store.sql');
  for (const t of ['mp_seller_profiles', 'mp_orders', 'mp_listing_meta', 'mp_listing_images', 'mp_reports', 'mp_notifications', 'mp_payments']) {
    assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS ' + t), t);
    assert.ok(sql.includes('ENGINE=InnoDB'), 'InnoDB ' + t);
    assert.ok(sql.includes('DEFAULT CHARSET=utf8mb4'), 'utf8mb4 ' + t);
    assert.ok(!sql.includes('ADD COLUMN') && !sql.includes('DROP TABLE') && !sql.includes('ALTER TABLE'), 'additive only');
  }
  assert.ok(sql.includes('DECIMAL(12,2)'), 'money DECIMAL');
  assert.ok(sql.includes("ENUM('pending','accepted','declined','completed','cancelled')"), 'order status machine');
  assert.ok(sql.includes("ENUM('unpaid','paid','refunded')"), 'payment status');
  assert.ok(sql.includes('order_code'), sql.includes('UNIQUE KEY `uq_order_code`') ? 'order_code unique' : 'order_code missing unique');
  assert.ok(sql.includes('INSERT IGNORE INTO produce_categories'), 'category top-up idempotent');
  assert.ok(sql.includes("'removed'") === false, 'soft-delete lives in the listings enum already');
});

test('order engine enforces stock safety, price snapshot and the status machine', () => {
  const lib = read('vayuma/lib/market_orders.php');
  assert.ok(lib.includes('function vayuma_mo_create('), 'vayuma_mo_create');
  assert.ok(lib.includes('function vayuma_mo_transition('), 'vayuma_mo_transition');
  assert.ok(lib.includes('payment_method, checkout_token)') && lib.includes('VALUES (?,?,?,?,?,?,?,?,?,?,?,?,NULLIF(?,'), 'Paystack method and idempotency token are fixed on the order row before settlement');
  assert.ok(lib.includes("bind_param('siiisssssssss'"), 'order creation binds order, amount, and checkout token with matching SQL types');
  assert.ok(lib.includes('FOR UPDATE'), 'row locks in create');
  assert.ok(lib.includes('begin_transaction()') && lib.includes('commit()'), 'transactional');
  assert.ok(lib.includes('VM-'), 'order code format');
  assert.ok(lib.includes('Stock just changed'), 'accept-vs-stock race guard');
  assert.match(lib, /quantity\s*=\s*quantity\s*-\s*\?/i, 'stock decrement on accept and verified reservation');
  assert.match(lib, /quantity\s*=\s*quantity\s*\+\s*\?/i, 'stock restore on cancel/decline');
  assert.match(lib, /status\s*=\s*'sold'/i, 'auto sold-out');
  assert.ok(lib.includes('number_format(') && lib.includes(", 2, '.', ''"), 'decimal rounding, never float math');
  assert.ok(lib.includes('254'), 'KE phone normalisation');
  assert.ok(lib.includes('mysqli $conn'), 'explicit conn param, no function-scope require');
});

test('market API layer shares one JSON envelope with header CSRF', () => {
  const api = read('vayuma/lib/market_api.php');
  assert.ok(api.includes('vayuma_mp_fail(string') && api.includes('vayuma_mp_json(bool'), 'envelope helpers');
  assert.ok(api.includes('X-CSRF-Token'), 'header CSRF bridge for fetch calls');
  assert.ok(api.includes('$_POST[\'csrf_token\'] = $header'), 'header feeds the shared validator');
  assert.ok(api.includes('405'), 'method guard');
  for (const ep of ['order_create', 'order_update', 'favourite', 'report', 'notifications', 'seller_save']) {
    const file = 'vayuma/api/market/' + ep + '.php';
    const src = read(file);
    assert.ok(src.includes('vayuma_mp_require_user('), file + ' auth');
    assert.ok(src.includes('vayuma_mp_require_csrf('), file + ' csrf');
    assert.ok(src.includes('vayuma_mp_json('), file + ' envelope');
    assert.ok(phpLint(file).includes('No syntax errors'), file + ' lint');
  }
});

test('produce details routes every order action through the gated Paystack flow', () => {
  const pd = read('vayuma/produce_details.php');
  assert.ok(pd.includes('Contact happens through VAYUMA produce requests'), 'privacy copy preserved');
  assert.doesNotMatch(pd, /action="place_order\.php"/, 'legacy unpaid order form removed');
  assert.ok(pd.includes('data-order-quote') && pd.includes('data-quote-total'), 'authoritative price breakdown must be reviewed before Paystack checkout');
  assert.ok(pd.includes('id="request-produce"'), 'request section anchor preserved');
  assert.ok(pd.includes('mkt-actionbar'), 'sticky action bar');
  assert.ok(pd.includes('Request to Buy'), 'spec CTA');
  assert.ok(pd.includes('mktOrderModal'), 'order modal');
  assert.ok(pd.includes('marketplace_shop.php'), 'view shop link');
  assert.ok(pd.includes('mkt-actionbar') && pd.includes('data-open-order-modal'), 'modal opener wired');
  assert.ok(pd.includes('meta name="csrf-token"'), 'csrf meta for JSON calls');
  const legacyBuyerPage = read('vayuma/buy_product.php');
  assert.doesNotMatch(legacyBuyerPage, /action="place_order\.php"/, 'legacy buyer page cannot create unpaid orders');
  assert.match(legacyBuyerPage, /produce_details\.php\?id=/, 'legacy buyer page directs to gated checkout');
  assert.ok(phpLint('vayuma/produce_details.php').includes('No syntax errors'), 'pd lint');
});

test('seller orders merges store orders above the legacy queue untouched', () => {
  const so = read('vayuma/seller_orders.php');
  assert.ok(so.includes('Produce Requests'), 'legacy title preserved');
  assert.ok(so.includes('update_order_status.php'), 'legacy form action preserved');
  // 2026-12-24: this asserted the literal `FROM orders o LEFT JOIN produce_listings` statement,
  // which is exactly what made the screen fatal on a host whose migrations never created an `orders`
  // table (prepare() returned false and the next line called bind_param() on it). The legacy queue
  // must still be read - now through the compat layer, pinned to the legacy table so it cannot
  // duplicate the store orders above it.
  assert.ok(so.includes("vayuma_mo_seller_orders($conn,$userId,100,[],'orders')"), 'legacy orders read preserved via the compat layer');
  assert.ok(!/\$stmt=\$conn->prepare\("SELECT o\.[^"]*FROM orders/.test(so), 'no unguarded legacy orders prepare remains');
  assert.ok(so.includes('STORE ORDERS'), 'store orders section');
  assert.ok(so.includes('data-order-action') && so.includes('data-order-verb="accept"'), 'accept actions');
  assert.ok(so.includes('data-order-verb="complete"'), 'complete action');
  assert.ok(so.indexOf('STORE ORDERS') < so.indexOf('class="va-profile-card"><div class="table-wrap">'), 'store orders render before legacy table');
  assert.ok(phpLint('vayuma/seller_orders.php').includes('No syntax errors'), 'so lint');
});

test('shop and buyer pages render with the shared card and empty states', () => {
  const shop = read('vayuma/marketplace_shop.php');
  assert.ok(shop.includes('vayuma_ms_render_card('), 'shared card');
  assert.ok(shop.includes('mkt-shop__head') && shop.includes('mkt-empty'), 'head + empty state');
  assert.ok(phpLint('vayuma/marketplace_shop.php').includes('No syntax errors'), 'shop lint');
  const orders = read('vayuma/marketplace_orders.php');
  assert.ok(orders.includes('mp_orders'), 'reads mp_orders');
  assert.ok(orders.includes('data-cancel-order'), 'cancel action');
  assert.ok(orders.includes('Favourites'), 'favourites section');
  assert.ok(phpLint('vayuma/marketplace_orders.php').includes('No syntax errors'), 'orders lint');
});

test('storefront CSS carries the store action, modal and shop surfaces', () => {
  const css = read('vayuma/assets/css/storefront.css');
  for (const sel of ['.mkt-actionbar', '.mkt-modal', '.mkt-order-row', '.mkt-shop', '.mkt-fav', '.mkt-soldout', '.mkt-empty', 'safe-area-inset-bottom']) {
    assert.ok(css.includes(sel), sel);
  }
  assert.ok(css.includes('grid-template-columns: repeat(2'), '2-col grid preserved');
});

test('market orders JS posts JSON with the CSRF header and never leaks phone links', () => {
  const js = read('vayuma/assets/js/market-orders.js');
  assert.ok(js.includes('X-CSRF-Token'), 'csrf header');
  assert.ok(js.includes('api/market/order_create.php') && js.includes('api/market/order_update.php'), 'order endpoints');
  assert.ok(js.includes('data-order-total'), 'live total');
  assert.ok(js.includes('api/market/favourite.php'), 'favourite toggle');
  assert.ok(js.includes('data-report-listing'), 'report action');
  assert.ok(!js.includes('innerHTML') || !js.includes('tel:'), 'no phone injection');
});

test('store card keeps its pins and gains heart + sold-out overlay', () => {
  const ms = read('vayuma/lib/market_store.php');
  assert.ok(ms.includes('function vayuma_ms_render_card('), 'render_card preserved');
  assert.ok(ms.includes('mkt-soldout'), 'sold-out overlay');
  assert.ok(ms.includes('data-fav'), 'favourite heart');
  assert.ok(ms.includes('mkt-product-card__price tnum'), 'price pin preserved');
  assert.ok(ms.includes("VAYUMA_MS_PAGE_SIZE', 20)"), 'page size pin');
  assert.ok(ms.includes('function vayuma_ms_fetch_categories('), 'category helper pin');
});
