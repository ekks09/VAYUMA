'use strict';
// 2026-12-13 online-store build (user order: the marketplace must serve as an
// online store like Kilimall/Jumia). Pins the missing transactional layer:
// cart storage + My Cart page + checkout endpoint that creates real mp_orders
// rows through the T36 engine (VM-XXXXXX codes, DECIMAL KES, stock safety),
// the product-page Add to Cart / Buy Now row, and the expanded api allowlist.
const fs = require('fs');
const path = require('path');
const test = require('node:test');
const assert = require('node:assert');
const root = path.resolve(__dirname, '..', 'vayuma');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');

test('cart endpoint serves live listing data in the ok/data envelope', () => {
  const items = read('api/market/items.php');
  assert.ok(items.includes('vayuma_mp_json(true'), 'ok/data envelope');
  assert.ok(items.includes("status = 'available'"), 'only sellable listings');
  // verified produce_listings schema only — never invent columns
  assert.ok(!items.includes('is_negotiable') && !items.includes('variety') && !items.includes('updated_at'), 'no phantom columns');
  assert.ok(items.includes('min_order_qty'), 'min order honoured at checkout');
});

test('checkout creates real mp_orders via the T36 engine', () => {
  const co = read('api/market/checkout.php');
  assert.ok(co.includes('vayuma_mo_create('), 'orders go through the order engine');
  assert.ok(co.includes('vayuma_mo_require_csrf') || co.includes('vayuma_mp_require_csrf'), 'CSRF enforced');
  assert.ok(co.includes('vayuma_mp_require_user'), 'signed-in buyers only');
  assert.ok(co.includes("'pickup'") && co.includes("'delivery'"), 'pickup/delivery fulfilment');
  assert.ok(co.includes('vayuma_payment_processing_enabled'), 'hard gate checked before placing paid orders');
  assert.ok(co.includes("$paymentMethod !== 'paystack'") || (co.includes("'payment_method' ?? ''") && co.includes("'paystack'")), 'Paystack-only settlement');
  assert.ok(co.includes('quote_token') && co.includes('vayuma_mo_quote'), 'buyer-bound quote is revalidated against current server prices');
  assert.ok(co.includes('order_code'), 'VM-XXXXXX codes returned');
  assert.ok(read('lib/market_orders.php').includes("number_format($totalMinor / 100, 2, '.', '')"), 'KES totals are integer-minor-unit calculated then stored as 2dp DECIMAL');
  assert.ok(co.includes('DomainException'), 'engine validation messages surfaced');
  const ht = read('api/market/.htaccess');
  assert.match(ht, /feed\|suggest\|items\|checkout\|order_create\|order_update/);
  assert.match(ht, /paystack_start\|paystack_return\|paystack_continue\|paystack_resume/);
});

test('My Cart page is a scoped Kilimall-style checkout', () => {
  const cart = read('cart.php');
  assert.ok(cart.includes('va-page-main vayuma-store'), 'store scope class');
  assert.ok(cart.includes('My Cart'), 'cart title');
  assert.ok(cart.includes('mktCartCheckout'), 'checkout section');
  assert.ok(cart.includes('marketplace_orders.php'), 'order tracking linked');
  assert.ok(cart.includes('Review price & continue') && cart.includes('mktCartQuoteTotal'), 'checkout requires a confirmed server quote before Paystack');
  assert.ok(cart.includes('All marketplace orders use Paystack checkout with payment methods confirmed'), 'Paystack-only marketplace policy with capability-confirmed methods');
  assert.ok(cart.includes('temporarily unavailable'), 'disabled checkout is stated honestly');
  assert.ok(cart.includes('login.php?next=cart.php'), 'guest sign-in path');
});

test('product page and store header expose the cart', () => {
  const detail = read('produce_details.php');
  assert.ok(detail.includes('Add to Cart'), 'add-to-cart action');
  assert.ok(detail.includes('Buy Now'), 'buy-now action');
  assert.ok(detail.includes('id="pdQty"'), 'quantity stepper');
  assert.ok(detail.includes('data-cart-add'), 'cart wiring attrs');
  const market = read('market_connect.php');
  assert.ok(market.includes('cart.php'), 'cart reachable from the store');
  assert.ok(market.includes('mkt-cart-badge'), 'live cart count badge');
  const js = read('assets/js/store-cart.js');
  assert.ok(js.includes('vayuma_store_cart_v1'), 'cart persistence key');
  assert.ok(js.includes('api/market/checkout.php'), 'cart checkout wired');
  const orderJs = read('assets/js/market-orders.js');
  assert.ok(orderJs.includes('api/market/order_create.php'), 'request-to-buy uses the secure order API');
  assert.ok(orderJs.includes('location.assign(j.data.checkout.authorization_url)') && orderJs.includes('checkout\\.paystack\\.com'), 'direct order redirects only to Paystack hosted checkout after server confirmation');
  assert.ok(orderJs.includes('data-payments-enabled'), 'direct order respects the hard payment gate');
  const orderApi = read('api/market/order_create.php');
  assert.ok(orderApi.includes('vayuma_mp_paystack_start'), 'direct order creates Paystack checkout');
  assert.ok(read('api/market/.htaccess').includes('paystack_return'), 'Paystack callback is allowed through Apache');
});

test('cart styles stay scoped under .vayuma-store', () => {
  const css = read('assets/css/storefront.css');
  assert.ok(css.includes('.vayuma-store .mkt-cart-row'), 'cart rows scoped');
  assert.ok(css.includes('.vayuma-store .mkt-cart-badge'), 'badge scoped');
  assert.ok(css.includes('.vayuma-store--light'), 'light-surface reset for the product page');
  assert.ok(/\.vayuma-store \.mkt-card-order \{[^}]*border-radius: 8px/s.test(css), 'action buttons keep the spec radius');
});
