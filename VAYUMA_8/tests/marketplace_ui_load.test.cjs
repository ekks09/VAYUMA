'use strict';
// 2026-12-13 (user: "marketplace UI wont even load ... same error being
// displayed" — the fatal-guard card 'This page did not finish loading').
// Root cause: the market page calls shared helpers (vayuma_svg_glyph) whose
// include was never on its require chain ($hideDashboardTopbar skips the only
// chain that loaded it) — "Call to undefined function" mid-render. Same bug
// class on My Orders (vayuma_mo_* in lib/market_orders.php never required).
// Pins: the fixed requires, the category-map order fix, and a LIVE
// require-graph audit so no page can ever call an unreachable function again.
const fs = require('fs');
const path = require('path');
const test = require('node:test');
const assert = require('node:assert');
const root = path.resolve(__dirname, '..', 'vayuma');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');

test('market page loads its helpers even with the dashboard topbar hidden', () => {
  const market = read('market_connect.php');
  assert.ok(market.includes("require_once __DIR__ . '/includes/svg_glyphs.php'"), 'glyph helper required directly');
  assert.ok(market.includes('$hideDashboardTopbar = true'), 'store keeps its single header — and still gets helpers');
  assert.ok(read('includes/ui_simple.php').includes("require_once __DIR__ . '/svg_glyphs.php'"), 'shell provides glyphs');
  assert.ok(read('includes/pwa.php').includes("require_once __DIR__ . '/svg_glyphs.php'"), 'pwa head provides glyphs');
});

test('My Orders loads the market_orders helpers it calls', () => {
  const page = read('marketplace_orders.php');
  assert.ok(page.includes("require_once __DIR__ . '/lib/market_orders.php'"), 'vayuma_mo_* source required');
  const lib = read('lib/market_orders.php');
  assert.ok(lib.includes('function vayuma_mo_notifications_html'), 'notifications html defined');
  assert.ok(lib.includes('function vayuma_mo_mark_notifications_read'), 'mark-read defined');
});

test('quick categories read the map after it is built (order fix)', () => {
  const market = read('market_connect.php');
  const mapBuilt = market.indexOf('$marketCatMap[(int)$msCat[\'id\']]');
  const mapUsed = market.indexOf('foreach ($marketCatMap as');
  assert.ok(mapBuilt > -1 && mapUsed > -1 && mapBuilt < mapUsed, 'map built before the quick-category loop');
});

test('LIVE audit: every page only calls functions its require chain defines', () => {
  const REQ = /(?:require|include)(?:_once)?\s*\(?\s*(?:__DIR__\s*\.\s*)?(['"])([^'"]+)\1/g;
  const walk = (file, seen, depth) => {
    if (seen.has(file) || depth > 8 || !fs.existsSync(file) || !fs.statSync(file).isFile()) return;
    seen.add(file);
    const src = fs.readFileSync(file, 'utf8');
    REQ.lastIndex = 0;
    let m;
    while ((m = REQ.exec(src)) !== null) {
      walk(path.normalize(path.join(path.dirname(file), m[2].replace(/^\/+/, ''))), seen, depth + 1);
    }
  };
  const broken = [];
  for (const page of fs.readdirSync(root).filter((f) => f.endsWith('.php'))) {
    const file = path.join(root, page);
    const src = fs.readFileSync(file, 'utf8');
    const callees = [...src.matchAll(/(?<!function )(?<!->)(?<!::)\b(vayuma_[a-z0-9_]+)\s*\(/g)].map((m) => m[1]);
    if (!callees.length) continue;
    const chain = new Set();
    walk(file, chain, 0);
    const defs = new Set();
    for (const f of chain) {
      const s = fs.readFileSync(f, 'utf8');
      for (const dm of s.matchAll(/function\s+([a-zA-Z_][a-zA-Z0-9_]*)\s*\(/g)) defs.add(dm[1]);
    }
    for (const fn of new Set(callees)) {
      if (!defs.has(fn)) broken.push(page + ' -> ' + fn);
    }
  }
  assert.deepEqual(broken, [], 'no unreachable helper calls on any page');
});
