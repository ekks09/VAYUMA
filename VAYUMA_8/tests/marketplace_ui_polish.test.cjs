'use strict';
// 2026-12-26 (user: "fix all sidebar icons, marketplace header buttons and
// search button not styled appropriately"). Pins:
//  1. Sidebar icons resolve by DESTINATION (href), so translated (EN/SW)
//     labels and previously unmapped pages never collapse into one generic
//     checkmark glyph; a keyword fallback covers new destinations.
//  2. The polished sidebar layer (group headings, icon sizing/alignment)
//     ships to every page via the shared head, not just farmer_dashboard.
//  3. Marketplace header: circle control family, GO button sized to the
//     search input, and the <=420px two-row grid no longer clips/overlaps
//     the Sell + language controls (fixed 52px height removed on mobile).
const fs = require('fs');
const path = require('path');
const test = require('node:test');
const assert = require('node:assert');
const root = path.resolve(__dirname, '..', 'vayuma');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');

test('sidebar icons resolve by destination, not by translated label', () => {
  const farmer = read('includes/dashboard_farmer_icon.php');
  // destination map covers the real nav hrefs in both languages
  for (const dest of ["'market_connect.php' => 'marketplace'", "'expenses.php' => 'money'",
    "'community.php' => 'cooperative'", "'calendar.php' => 'calendar-days'",
    "'feature_access.php' => 'ai'", "'crop_health.php' => 'diseases'"]) {
    assert.ok(farmer.includes(dest), 'farmer icon map: ' + dest);
  }
  // pinned label aliases stay (farmer_hub_intelligence pin)
  assert.ok(farmer.includes("'Crops & Livestock'=>'livestock'"), 'label alias pin kept');
  assert.ok(farmer.includes("'Community'=>'cooperative'") || farmer.includes("'Community' => 'cooperative'"), 'cooperative alias kept');
  // resolution order: path beats label; keyword fallback so nothing is unmapped
  assert.ok(farmer.includes('parse_url($farmerIconHref, PHP_URL_PATH)'), 'path resolution first');
  assert.ok(farmer.includes('$farmerIconRules'), 'keyword fallback present');
  assert.ok(!farmer.includes("?? 'checkmark'"), 'no silent checkmark fallback');
  const buyer = read('includes/dashboard_buyer_icon.php');
  assert.ok(buyer.includes("'market_connect.php' => 'marketplace'") && buyer.includes('parse_url($buyerIconHref'), 'buyer icons keyed by destination');
  const consumer = read('includes/dashboard_consumer_icon.php');
  assert.ok(consumer.includes("'deliveries.php' => 'transport'") && consumer.includes('parse_url($consumerIconHref'), 'consumer icons keyed by destination');
  // every glyph referenced by the maps exists in the sprite (comments stripped)
  const sprite = read('frontend/images/icons.svg');
  const glyphs = new Set();
  for (const src of [farmer, buyer, consumer]) {
    const code = src.replace(/\/\*[\s\S]*?\*\//g, ' ').replace(/^\s*\/\/.*$/gm, ' ');
    for (const m of code.matchAll(/=>\s*'([a-z0-9-]+)'/g)) glyphs.add(m[1]);
  }
  for (const g of glyphs) {
    assert.ok(sprite.includes('id="va-icon-' + g + '"'), 'sprite has va-icon-' + g);
  }
});

test('shared sidebar polish ships to every page via the common head', () => {
  const css = read('assets/css/dashboard-sidebar.css');
  assert.ok(css.includes('.va-sidebar--group-title'), 'group headings styled on all pages');
  assert.ok(css.includes('.va-nav-icon .va-icon'), 'icon sizing/alignment shared');
  const pwa = read('includes/pwa.php');
  assert.ok(pwa.includes('assets/css/dashboard-sidebar.css?v=1'), 'loaded from the shared head (pwa.php)');
});

test('marketplace header: circle control family + GO sized to the search input', () => {
  const css = read('assets/css/storefront.css');
  assert.match(css, /\.vayuma-store \.mkt-store-head__go \{[^}]*width: 40px; height: 40px;[^}]*border-radius: 9999px/s, 'GO button = 40px circle');
  assert.match(css, /\.vayuma-store \.mkt-store-head__go \.va-icon \{ width: 18px/, 'GO glyph proportioned');
  assert.match(css, /\.vayuma-store \.mkt-store-head__back \{[^}]*border-radius: 9999px/s, 'back button circle');
  assert.match(css, /\.vayuma-store \.mkt-store-head__cart \{[^}]*border-radius: 9999px/s, 'cart button circle');
});

test('mobile header grid no longer clips the Sell + language row', () => {
  const css = read('assets/css/storefront.css');
  assert.match(css, /@media \(max-width: 420px\) \{[^}]*\.vayuma-store \.mkt-store-head \{[^}]*height: auto; min-height: 52px;/s, 'mobile header height derives from the grid');
  assert.ok(!css.includes('grid-column: 1 / -1; grid-row: 2;'), 'sell no longer overlaps the language pill cell');
  assert.match(css, /\.vayuma-store \.mkt-store-head__sell \{\s*grid-column: 1 \/ 3; grid-row: 2;/, 'sell spans cols 1-2 of row 2');
  assert.match(css, /@media \(min-width: 421px\) \{[^}]*\.vayuma-store \.mkt-store-head \{ height: 52px;/s, 'fixed 52px height is desktop-only');
  assert.match(css, /\.vayuma-store \.mkt-bar \{ top: 102px; \}/, 'filter strip clears the two-row header');
});

test('cache versions are fresh', () => {
  for (const page of ['market_connect.php', 'produce_details.php', 'cart.php']) {
    assert.ok(read(page).includes('assets/css/storefront.css?v=20261226-store3'), page + ' stylesheet bumped');
  }
});
