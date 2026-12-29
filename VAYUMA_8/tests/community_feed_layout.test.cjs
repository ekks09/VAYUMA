'use strict';
// 2026-12-14 (user: "back button in Market is not configured to proper routing
// same as Community inside Dashboard / Vayuma suggests title is not layered
// correctly horizontally" + the community layout review: dead space, r/
// friction, false offline, stacked empty states, duplicate + Post CTAs, dock
// label truncation). Pins every fix:
//   dashboard  — VAYUMA suggests title/line/button stack (unclosed head div).
//   market     — ONE referrer-aware back handler (double-bind skipped pages).
//   community  — 4 filter pills + group feed, no r/ presentation, single
//                empty card, view<->feed swap (dead space), view-aware back,
//                factual-offline only, labeled Me chip, dock clearance.
//   dock       — 11px labels with tightened spacing (no more "Overvi...").
const fs = require('fs');
const path = require('path');
const assert = require('assert');

const root = path.join(__dirname, '..', 'vayuma');
const read = (p) => fs.readFileSync(path.join(root, p), 'utf8');

// ---------------- dashboard: VAYUMA suggests layers vertically ----------------
const dck = read('includes/dashboard_command.php');
const aiStart = dck.indexOf('dck-ai');
const aiSection = dck.slice(aiStart, dck.indexOf('Smart Daily Digest', aiStart));
assert.ok(aiSection.includes('<div class="dck-ai__head">'), 'head opens');
assert.ok(/<\/div>\s*<p class="dck-ai__line">/.test(aiSection), 'head closes BEFORE the sentence (title layers vertically)');
assert.ok(!aiSection.includes('  <div>\n        <div class="dck-ai__head">'), 'stray wrapper removed');

// ---------------- market: single referrer-aware back ----------------
const store = read('assets/js/market-store.js');
assert.ok(store.includes('function marketBack()'), 'one back handler');
assert.ok(store.includes('sameOriginReferrer()'), 'back prefers same-origin history');
assert.ok(store.includes('a[data-mkt-back]'), 'produce back link handled');
const cart = read('assets/js/store-cart.js');
assert.ok(!cart.includes("getElementById('mktStoreBack')"), 'no duplicate back binding (one tap skipped two pages)');
const details = read('produce_details.php');
assert.ok(details.includes('data-mkt-back'), 'produce back link wired');

// ---------------- community: strip, groups, no r/ friction ----------------
const js = read('assets/js/community.js');
assert.ok(js.includes('const CIRCLE_GROUPS'), 'group filters exist');
assert.ok(js.includes("addPill(t('all')"), 'All pill');
assert.ok(js.includes("addPill(t('crops')"), 'Crops pill');
assert.ok(js.includes("addPill(t('livestock')"), 'Livestock pill');
assert.ok(!js.includes("addPill(c.name, state.tab === 'circle'"), 'no wall of category pills');
assert.ok(!js.includes("'r/' +"), 'no r/ presentation anywhere');
assert.ok(!js.includes('c.members'), 'no member-count labels');
assert.ok(!js.includes("t('join')"), 'no Join wall in the directory');

// ---------------- community: one empty card, honest end note ----------------
assert.ok(js.includes("el('button', 'cm-primary', '+ Post Update')"), 'single empty-state CTA');
assert.ok(js.includes('state.rendered.size > 0) renderEndModule()'), 'caught-up only after real posts');
assert.ok(!js.includes('feed_loading'), 'fake counter gone');

// ---------------- community: views swap with the feed; back unwinds ----------------
assert.ok(js.includes('function openView()') && js.includes('function closeView()'), 'view helpers');
assert.ok(js.includes("if (state.viewOpen) { closeView(); return; }"), 'back closes a view before leaving');
assert.ok(js.includes("new URL(document.referrer).origin === location.origin"), 'back is referrer-aware');

// ---------------- community: factual offline only ----------------
// Pin update 2026-12-14 (later master prompt: the strip shows when
// navigator.onLine === false OR fetch() throws — the false positives came
// from CSS [hidden] being overridden, not from this listener).
assert.ok(js.includes("window.addEventListener('offline'"), 'offline event shows the strip');

// ---------------- community: labeled Me chip + dock clearance ----------------
const page = read('community.php');
assert.ok(!page.includes('cm-avatar cm-avatar--32" id="cmMeBtn"'), 'blank avatar placeholder gone');
// 2026-12-28 spec: the toolbar Me button is removed; Me remains reachable as the
// feed-strip Me tab (community.js addPill(t('me'), ... switchTab('me'))).
assert.ok(!page.includes('id="cmMeBtn"'), 'toolbar Me button removed (spec 2026-12-28)');
assert.ok(read('assets/js/community.js').includes("addPill(t('me')"), 'Me access kept via the feed-strip Me tab');
const css = read('assets/css/community.css');
assert.match(css, /html:has\(body\.community-route\) \{[\s\S]*?overflow-x: clip;[\s\S]*?overflow-y: auto !important;/,
  'document root owns vertical scrolling while clipping intentional horizontal category-strip overflow');
assert.match(css, /\.cm-strip\s*\{[\s\S]*?overflow-x:auto;overflow-y:hidden;/,
  'category navigation retains its own horizontal touch scroll without widening the document');
assert.ok(css.includes('.cm-view{padding-bottom:max(92px,calc(var(--dock-height, 66px)'), 'sub-views clear the dock (92px floor)');

// ---------------- feed engine: group filters ----------------
const feed = read('lib/community/Feed.php');
assert.ok(feed.includes('function vayuma_cf_circle_pred('), 'circle predicate supports comma lists');
assert.ok(feed.includes("p.circle_slug IN ('{$in}')"), 'IN-list filter');

// ---------------- dock: 11px labels that fit ----------------
const brand = read('frontend/css/brand-system.css');
// Pin update 2026-12-14 (master prompt: labels at font-size 10px, nowrap).
assert.ok(brand.includes('font: 600 10px/12px'), 'dock labels 10px');
assert.ok(brand.includes('letter-spacing: -0.01em'), 'tightened tracking so labels never truncate');
assert.ok(brand.includes('gap: 1px;'), 'tighter dock spacing');

console.log('community_feed_layout: OK');
