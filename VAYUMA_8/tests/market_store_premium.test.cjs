'use strict';
// 2026-12-13 (user: "make the Online market store a premium design more easy to
// list produce not requesting farmers of too much unnecessary details and inputs
// just make Contacting farmers easier this time round"). Pins:
//  1. Listing form = essentials on screen only; optional details collapsed;
//     required set unchanged (save endpoint contract) with zero-touch defaults.
//  2. Produce page contact = one-tap Call / WhatsApp / Message bar; phones stay
//     hidden from logged-out visitors.
//  3. Premium market visuals layer present; all T41 pinned store metrics intact.
const fs = require('fs');
const path = require('path');
const assert = require('assert');

const root = path.join(__dirname, '..', 'vayuma');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');

const addProduce = read('add_produce.php');
assert.ok(addProduce.includes('name="produce_name"') && addProduce.includes('name="category_id"') && addProduce.includes('name="quantity"') && addProduce.includes('name="unit"') && addProduce.includes('name="price_per_unit"') && addProduce.includes('name="location"') && addProduce.includes('name="image"'), 'essential fields kept (endpoint contract)');
// PIN OVERRIDE (2026-12-26 user: "reduce all unnecessary produce listing
// questions"): location is auto-filled from the farm/profile and optional —
// the save endpoint falls back server-side instead of blocking the farmer.
for (const req of ['produce_name', 'category_id', 'quantity', 'unit', 'price_per_unit']) {
  assert.ok(new RegExp('name="' + req + '"' + '[\\s\\S]{0,400}?required').test(addProduce), req + ' still required for a real listing');
}
assert.ok(addProduce.includes('<details class="mkt-more'), 'optional details collapse');
assert.ok(addProduce.includes('More details (optional)'), 'collapse label');
const moreIdx = addProduce.indexOf('<details class="mkt-more');
assert.ok(moreIdx > 0, 'details block exists');
for (const opt of ['harvest_date', 'description', 'availability']) {
  assert.ok(addProduce.indexOf('name="' + opt + '"') > moreIdx, opt + ' lives inside the collapsed block');
  assert.ok(!new RegExp('name="' + opt + '"[\\s\\S]{0,120}?required').test(addProduce), opt + ' never required');
}
assert.ok(addProduce.includes("$apCatIndex === 1 ? ' selected' : ''") || addProduce.includes('$isEdit'), 'category preselected (zero-touch, edit-aware)');
assert.ok(addProduce.includes('action="auth/save_produce_listing.php"'), 'endpoint unchanged');

const details = read('produce_details.php');
assert.ok(details.includes('mkt-contact-bar'), 'one-tap contact bar');
assert.ok(details.includes('tel:'), 'call action');
assert.ok(details.includes('wa.me'), 'WhatsApp action');
assert.ok(details.includes('href="#message-seller"'), 'message action');
assert.ok(details.indexOf('if ($currentUserId <= 0)') < details.indexOf('tel:'), 'phone links only for logged-in users');
assert.ok(details.includes('Log in to contact the farmer'), 'guest CTA');

const css = read('assets/css/storefront.css');
assert.ok(css.includes('Premium market layer'), 'premium layer present');
assert.ok(css.includes('.mkt-contact-bar__btn'), 'contact bar styled');
assert.ok(css.includes('env(safe-area-inset-bottom)'), 'contact bar respects the home indicator');
assert.ok(css.includes('padding: 8px 12px;') && css.includes('gap: 8px;'), 'pinned 52px header metrics unchanged');
assert.ok(css.includes('width: 48px; height: 48px; background: #13221C'), 'pinned category badge unchanged');

console.log('market_store_premium: OK');
