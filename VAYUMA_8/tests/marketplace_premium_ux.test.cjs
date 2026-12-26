'use strict';
// 2026-12-26 (user: "sharpen the UI for premium UI/UX features for the
// marketplace"). Pins the premium layer WITHOUT changing any contract:
//  1. Toast system: one honest line of feedback for heart + add-to-cart,
//     aria-live host, EN/SW copy — no alert() dialogs.
//  2. Favourite hearts carry their initial saved-state from the server
//     (initial grid, AJAX feed, and detail page) + a CSRF meta so POSTs
//     succeed on the browse grid (was 403 before).
//  3. Premium interactions: photo lightbox, quantity stepper, share button,
//     sticky action-bar price, scroll reveal that degrades without JS.
//  4. Reduced-motion + keyboard focus rings.
const fs = require('fs');
const path = require('path');
const test = require('node:test');
const assert = require('node:assert');
const root = path.resolve(__dirname, '..', 'vayuma');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');
const store = read('assets/css/storefront.css');
const premium = read('assets/js/market-premium.js');
const orders = read('assets/js/market-orders.js');
const cartJs = read('assets/js/store-cart.js');

test('toast system exists, is aria-live, and both actions speak through it', () => {
  assert.ok(premium.includes("setAttribute('aria-live', 'polite')"), 'toast host is aria-live');
  assert.ok(premium.includes('window.vayumaToast = toast'), 'exposed for the cart/fav scripts');
  assert.ok(premium.includes("mkt-toast--error"), 'error tone styled');
  assert.ok(orders.includes('window.vayumaToast'), 'favourite handler toasts');
  assert.ok(orders.includes("Saved to your favourites.") && orders.includes('Imehifadhiwa kwenye vipendwa.'), 'fav toast EN+SW');
  assert.ok(cartJs.includes('window.vayumaToast'), 'add-to-cart toasts');
  assert.ok(cartJs.includes("copy('Added to cart', 'Imewekwa kendeni')"), 'cart toast EN+SW');
  assert.ok(!orders.includes("alert("), 'no blocking dialogs in market-orders');
});

test('hearts arrive pre-lit: viewer saved-state flows from server to markup', () => {
  const lib = read('lib/market_store.php');
  assert.ok(lib.includes("data-fav-on=\"' . ($mktFavOn ? '1' : '0')") || (lib.includes('viewer_fav') && lib.includes('aria-pressed')), 'card heart renders saved state + aria-pressed');
  const browse = read('market_connect.php');
  assert.ok(browse.includes("SELECT produce_listing_id FROM saved_items WHERE user_id = ?"), 'browse grid loads viewer saved ids');
  assert.ok(browse.includes("viewer_fav"), 'rows carry viewer_fav into the card renderer');
  const feed = read('api/market/feed.php');
  assert.ok(feed.includes("viewer_fav") && feed.includes('saved_items'), 'AJAX feed pages keep hearts lit');
  const details = read('produce_details.php');
  assert.ok(details.includes('data-fav-on'), 'detail heart starts from the saved state');
  const shell = read('includes/ui_simple.php');
  assert.ok(shell.includes('name="csrf-token"'), 'simple shell ships the CSRF meta (browse-grid hearts now POST successfully)');
  assert.ok(orders.includes("aria-pressed", ), 'handler keeps aria-pressed in sync');
});

test('premium interactions: lightbox, stepper, share, sticky price', () => {
  assert.ok(premium.includes('mkt-lightbox') && premium.includes("e.key === 'Escape'"), 'lightbox opens and closes with Escape');
  assert.ok(premium.includes('[data-qty-step]') && premium.includes('data-qty-bigstep'), 'stepper nudges +1 (big step) not the 0.01 form step');
  assert.ok(premium.includes('navigator.share') && premium.includes('clipboard.writeText'), 'share uses Web Share with clipboard fallback');
  const details = read('produce_details.php');
  assert.ok(details.includes('mkt-stepper__btn'), 'product page renders the stepper');
  assert.ok(details.includes('mkt-actionbar__price'), 'sticky action bar shows the live price');
  assert.ok(details.includes('data-share'), 'detail page has a share button');
  assert.ok(store.includes('.mkt-lightbox {') && store.includes('.mkt-stepper {'), 'lightbox + stepper styled');
  assert.ok(store.includes('.mkt-actionbar__price'), 'action bar price styled');
});

test('scroll reveal is opt-in, respects reduced motion, and never hides content without JS', () => {
  assert.ok(premium.includes("classList.add('mkt-reveal')"), 'JS adds the reveal hook');
  assert.ok(store.includes('.mkt-reveal .mkt-product-card'), 'hidden state scopes to the hook (no-JS pages stay visible)');
  assert.ok(store.includes('@media (prefers-reduced-motion: reduce)'), 'reduced-motion guard present');
  assert.ok(store.includes('outline: 2px solid #10B981'), 'focus-visible rings in market scope');
});

test('storefront pages load the premium layer with fresh cache versions', () => {
  for (const page of ['market_connect.php', 'produce_details.php', 'cart.php']) {
    const src = read(page);
    assert.ok(src.includes('assets/js/market-premium.js?v=1'), page + ' loads the premium layer');
    assert.ok(src.includes('assets/js/store-cart.js?v=4'), page + ' cart script is current');
    assert.ok(src.includes('assets/css/storefront.css?v=20261226-store2'), page + ' stylesheet cache bumped');
  }
  assert.ok(read('market_connect.php').includes('assets/js/market-orders.js?v=4'), 'browse page fav script is current');
  assert.ok(read('produce_details.php').includes('assets/js/market-orders.js?v=4'), 'detail fav script is current');
});
