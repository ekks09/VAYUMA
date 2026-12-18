'use strict';
// 2026-12-13 "UI and PWA dimensions to full capability" (user order): the
// mp_listing_images gallery ships with an upload UI + product-page gallery +
// seller photo management, every store surface carries the PWA shell, the
// service worker precaches the store assets, and My Orders carries the spec
// §7.9 status timeline.
const fs = require('fs');
const path = require('path');
const test = require('node:test');
const assert = require('node:assert');
const root = path.resolve(__dirname, '..', 'vayuma');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');

test('multi-photo upload pipeline is complete', () => {
  const save = read('auth/save_produce_listing.php');
  assert.ok(save.includes("name=\"photos[]\"") || save.includes("['photos']") || save.includes("$_FILES['photos']"), 'accepts extra photos');
  assert.ok(save.includes('mp_listing_images'), 'indexes them for the gallery');
  assert.ok(save.includes('at most 4 extra photos'), '4-photo cap enforced');
  assert.ok(save.includes('5 MB or smaller'), 'per-photo size cap');
  const form = read('add_produce.php');
  assert.ok(form.includes('name="photos[]"'), 'form carries the multi-photo input');
  assert.ok(form.includes('multiple'), 'multi-select enabled');
  assert.ok(form.includes('data-photo-trigger'), 'cover photo row stays first');
  const js = read('assets/js/produce-form.js');
  assert.ok(js.includes('extraPhotos'), 'live thumbnails wired');
});

test('product page renders the gallery from cover + extras', () => {
  const page = read('produce_details.php');
  assert.ok(page.includes('mkt-gallery'), 'gallery block');
  assert.ok(page.includes('mp_listing_images'), 'reads extra photos');
  assert.ok(page.includes('data-gallery-thumb'), 'thumbnail strip');
  assert.ok(page.includes('data-gallery-next'), 'next/prev nav (inline SVG chevrons)');
  const css = read('assets/css/storefront.css');
  assert.ok(css.includes('.mkt-gallery__thumbs'), 'gallery styles');
  assert.ok(/\.mkt-gallery__stage img \{[^}]*aspect-ratio: 4 \/ 3/s.test(css), 'stable stage aspect');
});

test('sellers manage extra photos and cards show the count', () => {
  const mine = read('my_produce.php');
  assert.ok(mine.includes('mp_listing_images'), 'lists extra photos');
  assert.ok(mine.includes('auth/remove_listing_photo.php'), 'remove form posts');
  const del = read('auth/remove_listing_photo.php');
  assert.ok(del.includes('pl.farmer_id'), 'owner-only removal');
  assert.ok(del.includes('uploads/produce/'), 'file cleanup');
  const lib = read('lib/market_store.php');
  assert.ok(lib.includes('extra_photos'), 'feed carries photo count');
  assert.ok(lib.includes("SHOW TABLES LIKE 'mp_listing_images'"), 'count is feature-detected');
});

test('every store surface carries the PWA shell + offline store assets', () => {
  for (const f of ['cart.php', 'admin_setup.php']) {
    const page = read(f);
    assert.ok(page.includes("includes/pwa.php"), f + ' has the PWA head');
  }
  const sw = read('sw.js');
  assert.ok(sw.includes("const CACHE = 'vayuma-public-v53'"), 'sw v53');
  for (const asset of ['assets/css/storefront.css', 'assets/js/store-cart.js', 'assets/js/market-store.js', 'assets/js/market-orders.js']) {
    assert.ok(sw.includes(asset), asset + ' precached');
  }
  const m1 = JSON.parse(read('manifest.json'));
  const m2 = JSON.parse(read('manifest.webmanifest'));
  assert.deepStrictEqual(m1, m2, 'manifest twins identical');
  assert.ok(Array.isArray(m1.shortcuts) && m1.shortcuts.length >= 2, 'store shortcuts');
});

test('My Orders carries the spec §7.9 status timeline', () => {
  const page = read('marketplace_orders.php');
  assert.ok(page.includes('mkt-timeline'), 'timeline rendered');
  assert.ok(page.includes('mkt-timeline__dead'), 'declined/cancelled state');
  const css = read('assets/css/storefront.css');
  assert.ok(css.includes('.mkt-timeline__step'), 'timeline styles');
});
