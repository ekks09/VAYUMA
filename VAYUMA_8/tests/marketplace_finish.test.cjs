'use strict';
// 2026-12-13 marketplace finish audit (user report: "massive incomplete build —
// whatever was created was never finished"). The store UI feature-detects
// market_quotes / community_inquiries / rfq_* but no migration ever created
// them, Message Seller and Make-an-offer were dead on any live database, the
// shop profile API had no form, notifications were write-only, and My Orders /
// the seller shop were unreachable from the store. These pins hold the finish.
const fs = require('fs');
const path = require('path');
const test = require('node:test');
const assert = require('node:assert');
const root = path.resolve(__dirname, '..', 'vayuma');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');

test('feature-detected store tables are delivered by migration + setup', () => {
  const sql = read('database/migrations/2026_12_marketplace_finish.sql');
  for (const t of ['market_quotes', 'community_inquiries', 'rfq_requests', 'rfq_responses']) {
    assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS ' + t), t);
  }
  assert.ok(sql.includes('DECIMAL(12,2)'), 'quotes use money-safe types');
  assert.ok(sql.includes('USE vayuma_db;'), 'TiDB console paste works');
  assert.ok(!/ADD\s+COLUMN[^;]*\bAFTER\b/i.test(sql), 'no AFTER column clauses');
  const lib = read('lib/setup_databases.php');
  assert.ok(lib.includes('2026_12_marketplace_finish.sql'), 'setup runner applies it');
  assert.ok(lib.includes("'market_quotes'") && lib.includes("'community_inquiries'"), 'checklist counts the store tables');
});

test('shop profile has a real setup surface', () => {
  const form = read('my_produce.php');
  assert.ok(form.includes('auth/update_shop_profile.php'), 'shop form posts');
  assert.ok(form.includes('seller_orders.php'), 'sellers find their order queue');
  const save = read('auth/update_shop_profile.php');
  assert.ok(save.includes('mp_seller_profiles'), 'upserts the shop row');
  assert.ok(save.includes('vayuma_mo_phone'), 'Kenyan phone validation');
  assert.ok(save.includes('vayuma_csrf_valid()'), 'CSRF enforced');
});

test('store notifications are visible and markable', () => {
  const lib = read('lib/market_orders.php');
  assert.ok(lib.includes('vayuma_mo_notifications_html'), 'render helper');
  assert.ok(lib.includes('vayuma_mo_mark_notifications_read'), 'mark-read helper');
  for (const f of ['marketplace_orders.php', 'seller_orders.php']) {
    const page = read(f);
    assert.ok(page.includes('vayuma_mo_notifications_html('), f + ' shows notifications');
    assert.ok(page.includes('mkt_mark_notifications'), f + ' can mark read');
  }
});

test('every store surface is reachable', () => {
  const market = read('market_connect.php');
  assert.ok(market.includes('marketplace_orders.php'), 'My Orders tab in the store');
  const lib = read('lib/market_store.php');
  assert.ok(lib.includes('marketplace_shop.php?id='), 'cards link the seller shop');
  assert.ok(lib.includes('pl.farmer_id'), 'feed carries farmer_id');
});
