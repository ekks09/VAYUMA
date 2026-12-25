/**
 * VAYUMA — marketplace UI consistency after the redesign (Tasks 2–5).
 *
 * Verifies: smart search endpoint wiring, SVG glyph standardization,
 * sell page under storefront.css, premium CSS refinements, and
 * preserved offline/CSRF attributes.
 */
'use strict';
const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.resolve(__dirname, '../vayuma');
const marketConnect = fs.readFileSync(path.join(root, 'market_connect.php'), 'utf8');
const addProduce = fs.readFileSync(path.join(root, 'add_produce.php'), 'utf8');
const storefrontCss = fs.readFileSync(path.join(root, 'assets/css/storefront.css'), 'utf8');

test('market_connect references the smart search suggest endpoint', () => {
  assert.match(marketConnect, /api\/market\/suggest\.php/);
});

test('market_connect has debounced search input listener', () => {
  assert.match(marketConnect, /mktSearchInput/);
  assert.match(marketConnect, /mktSuggest/);
  assert.match(marketConnect, /setTimeout/);
});

test('market_connect renders suggestions dropdown', () => {
  assert.match(marketConnect, /id="mktSuggest"/);
  assert.match(marketConnect, /class="mkt-suggest"/);
});

test('market_connect uses vayuma_svg_glyph for back arrow', () => {
  assert.match(marketConnect, /vayuma_svg_glyph\('arrow-left'\)/);
});

test('market_connect uses vayuma_svg_glyph for promo CTA arrow', () => {
  assert.match(marketConnect, /vayuma_svg_glyph\('arrow-right'\)/);
});

test('market_connect still uses vayuma_svg_glyph for search button', () => {
  assert.match(marketConnect, /vayuma_svg_glyph\('search'\)/);
});

test('market_connect still uses vayuma_svg_glyph for verified star chip', () => {
  assert.match(marketConnect, /vayuma_svg_glyph\('star'\)/);
});

test('add_produce imports storefront.css', () => {
  assert.match(addProduce, /storefront\.css/);
});

test('add_produce no longer imports frontend/css tokens/layout/pages', () => {
  assert.doesNotMatch(addProduce, /frontend\/css\/tokens\.css/);
  assert.doesNotMatch(addProduce, /frontend\/css\/layout\.css/);
  assert.doesNotMatch(addProduce, /frontend\/css\/pages\.css/);
});

test('add_produce keeps data-vy-offline and CSRF', () => {
  assert.match(addProduce, /data-vy-offline="1"/);
  assert.match(addProduce, /vayuma_csrf_field\(\)/);
});

test('add_produce keeps photo strip and datalist', () => {
  assert.match(addProduce, /produce-photo-strip/);
  assert.match(addProduce, /enterprise-options/);
});

test('add_produce uses vayuma_svg_glyph for back arrow', () => {
  assert.match(addProduce, /vayuma_svg_glyph\('arrow-left'\)/);
});

test('storefront.css has premium product card hover lift', () => {
  assert.match(storefrontCss, /translateY\(-2px\)/);
});

test('storefront.css has category tile press state', () => {
  assert.match(storefrontCss, /scale\(0\.96\)/);
});

test('storefront.css has glassmorphism sticky header', () => {
  assert.match(storefrontCss, /backdrop-filter: blur\(12px\)/);
});

test('storefront.css keeps pinned 52px header', () => {
  assert.match(storefrontCss, /height: 52px/);
});

test('storefront.css keeps 48px category badge', () => {
  assert.match(storefrontCss, /width: 48px.*height: 48px/s);
});

test('storefront.css keeps safe-area insets', () => {
  assert.match(storefrontCss, /env\(safe-area-inset/);
});
