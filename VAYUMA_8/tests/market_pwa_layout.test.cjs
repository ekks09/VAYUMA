'use strict';
// 2026-12-13 (user: "do similar inspection for Marketplace — it was never
// created for PWA mobile screens"). Pins the PWA mobile fixes:
//  1. Bottom stack on the produce page: the floating dock (.m-nav) sat at
//     z-1200 OVER the listing action bar (z-1180) and the one-tap contact
//     bar (z-1190), and the contact bar sat INSIDE the action bar's zone.
//     The three layers now stack: dock, action bar, contact bar — each
//     clearing the one below, with content padding clearing all of them.
//  2. Sticky secondary bar clears the notch inset.
//  3. Suggestion names are HTML-escaped before innerHTML.
//  4. No duplicate Call/WhatsApp buttons (the action bar no longer repeats
//     what the contact bar owns).
const fs = require('fs');
const path = require('path');
const assert = require('assert');

const root = path.join(__dirname, '..', 'vayuma');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');

const css = read('assets/css/storefront.css');
// dock-aware action bar
assert.ok(css.includes('body:has(.m-nav) .mkt-actionbar { bottom: calc(80px + env(safe-area-inset-bottom));'), 'action bar rides the dock top');
// contact bar stack: above action bar + dock
assert.ok(css.includes('body:has(.mkt-actionbar) .mkt-contact-bar { bottom: calc(74px + env(safe-area-inset-bottom)); }'), 'contact bar clears the action bar');
assert.ok(css.includes('body:has(.mkt-actionbar):has(.m-nav) .mkt-contact-bar { bottom: calc(154px + env(safe-area-inset-bottom)); }'), 'contact bar clears action bar + dock');
// content clears the full stack
assert.ok(css.includes('body:has(.mkt-contact-bar):has(.mkt-actionbar):has(.m-nav) main { padding-bottom: calc(214px + env(safe-area-inset-bottom)); }'), 'content clears the whole stack');
assert.ok(css.includes('body:not(:has(.mkt-contact-bar)):has(.mkt-actionbar):has(.m-nav) main { padding-bottom: calc(156px + env(safe-area-inset-bottom)); }'), 'owner view clears action bar + dock');
// notch
assert.ok(css.includes('.vayuma-store .mkt-bar { top: calc(60px + env(safe-area-inset-top)); }'), 'sticky bar clears the notch');
// pinned T41 metrics untouched
assert.ok(css.includes('padding: 8px 12px;') && css.includes('width: 48px; height: 48px; background: #13221C'), 'pinned store metrics unchanged');

const pd = read('produce_details.php');
assert.ok(!pd.includes('mkt-btn--wa'), 'no duplicated WhatsApp button in the action bar');
assert.ok(!/mkt-actionbar[\s\S]{0,900}?tel:/.test(pd), 'no duplicated Call in the action bar');
assert.ok(pd.includes('mkt-contact-bar'), 'contact bar kept');
assert.ok(pd.includes('mkt-actionbar'), 'action bar kept');
assert.ok(pd.includes('data-open-order-modal'), 'order modal opener kept');

const js = read('assets/js/market-store.js');
assert.ok(js.includes('function escHtml('), 'suggest escaping helper');
assert.ok(js.includes('escHtml(c.name)') && js.includes('escHtml(p.produce_name)'), 'names escaped before innerHTML');

console.log('market_pwa_layout: OK');
