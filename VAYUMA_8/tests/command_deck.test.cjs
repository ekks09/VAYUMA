#!/usr/bin/env node
/*
 * Farmer command deck pins (2026-12-10): compact hero, crop tiles +
 * playbooks, smart digest, task Remind/Done with GPS + photo, 3-second
 * quick entry, in-app market quotes, community sub-forums + karma,
 * season summary export. Master spec tokens are pinned verbatim.
 */
const fs = require('fs');
const path = require('path');
const { test } = require('node:test');
const assert = require('node:assert');

const ROOT = path.join(__dirname, '..');
const read = (p) => fs.readFileSync(path.join(ROOT, p), 'utf8');

test('schema: TiDB sync carries activity GPS/photo, task reminders, quotes, karma', () => {
  for (const f of ['vayuma/database/TIDB_SYNC_2026-12-10_ALL_IN_ONE.sql', 'vayuma/database/TIDB_SYNC_2026-12-10.sql']) {
    const sql = read(f);
    assert.ok(sql.includes('gps_lat DECIMAL(10,7)'), f + ' gps_lat');
    assert.ok(sql.includes('photo_path VARCHAR(255)'), f + ' photo_path');
    assert.ok(sql.includes('remind_24h TINYINT(1)'), f + ' remind_24h');
    assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS market_quotes'), f + ' market_quotes');
    assert.ok(sql.includes("status ENUM('pending','accepted','countered','declined','withdrawn')"), f + ' quote states');
    assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS user_karma'), f + ' user_karma');
    assert.ok(sql.includes("notification_cadence ENUM('all','high_only')"), f + ' cadence');
    assert.ok(sql.includes('flag_reason VARCHAR(120)'), f + ' moderation flag');
  }
});

test('hero: compact 2-column header with gold chip, slim alert, 3-column actions', () => {
  const dash = read('vayuma/farmer_dashboard.php');
  assert.ok(dash.includes('dck-gold-chip'), 'gold status chip');
  assert.ok(dash.includes('class="dck-alert"'), 'slim setup alert strip');
  assert.ok(dash.includes('dck-quick3'), '3-column quick actions');
  assert.ok(dash.includes('View all farms'), 'footer link row');
  assert.ok(dash.includes('My Season Summary (PDF/CSV)'), 'season export link');
  assert.ok(dash.includes('fd-greet-2line') && dash.includes('fd-eat-date') && dash.includes('fd-farm-badge'), 'pinned hero literals kept');
  assert.ok(dash.includes("require __DIR__ . '/includes/dashboard_command.php'"), 'deck loaded');
  // 2026-12-12 T21: dashboard.css v2→v3 — duo/ai/digest alignment rework.
  // 2026-12-12 T21 r2: dashboard.css v3→v4 — widget anti-collapse spec rework.
  assert.ok(dash.includes('assets/css/dashboard.css?v=4') && dash.includes('assets/js/dashboard.js?v=1'), 'deck assets');
});

test('deck: crop tiles, playbooks, digest, tasks, quick entry, FAB', () => {
  const deck = read('vayuma/includes/dashboard_command.php');
  // 2026-12-12 master-spec D27 override: crop chip tiles duplicated the crop cards.
  assert.ok(!deck.includes('data-dck-crop'), 'no duplicated crop tiles (D27)');
  assert.ok(!deck.includes('data-dck-sell'), 'no duplicate Sell tile action (D27 override 2026-12-12)');
  assert.ok(deck.includes('data-dck-playbook'), 'Quick-Start Playbook drawer');
  assert.ok(deck.includes('Seed rate 25–30 kg/acre'), 'beans playbook content');
  assert.ok(deck.includes('Smart Daily Digest'), 'digest card');
  // 2026-12-12 T21 r2: 'View market prices' lives in the head row (title
  // left, link right) — the aligned header the user specified.
  const dckMarket = deck.indexOf('View market prices');
  assert.ok(dckMarket > deck.indexOf('dck-card__head') && dckMarket < deck.indexOf('dck-digest__list'),
    'market link sits in the digest head row');
  // 2026-12-12 T21: the digest head must close before the list — an unclosed
  // dck-card__head flex-wrapped the list beside the title ("not horizontally aligned").
  const dckHead = deck.indexOf('dck-card__head');
  const dckList = deck.indexOf('dck-digest__list');
  assert.ok(dckHead > -1 && dckList > dckHead && deck.lastIndexOf('</div>', dckList) > dckHead, 'digest head closes before list');
  // 2026-12-12 master-spec D26 override: digest keeps only real items.
  assert.ok(!deck.includes('data-dck-cadence-set'), 'no digest filter chips (D26)');
  assert.ok(!deck.includes('data-dck-remind'), 'next-actions folded into Today (D20 override 2026-12-12)');
  assert.ok(deck.includes('data-dck-quick-form'), 'quick-entry sheet');
  // 2026-12-12 master-spec D01 override: the FAB is deleted; the quick-entry
  // sheet survives (opened from the dock + quick-add sheet).
  assert.ok(deck.includes('data-dck-open-modal'), 'quick-entry sheet trigger kept');
  assert.ok(!deck.includes('class="dck-fab"'), 'no One-Tap Entry FAB (D01)');
  assert.ok(deck.includes('data-csrf-token'), 'CSRF for deck fetches');
});

test('dashboard.css pins the master-spec tokens and collision fixes', () => {
  const css = read('vayuma/assets/css/dashboard.css');
  // 2026-12-12 master-spec D04 override: one family via var(--font).
  for (const token of ['#071710', '#0D281D', '#34D399', '#FBBF24', 'var(--font']) assert.ok(css.includes(token), token);
  assert.ok(css.includes('padding-bottom: 104px'), 'scroll padding keeps content above the nav');
  assert.ok(!/\.dck-fab\s*\{/.test(css), 'no .dck-fab rule (D01, 2026-12-12 master-spec override)');


  assert.ok(css.includes('rgba(251, 191, 36, 0.12)') && css.includes('rgba(251, 191, 36, 0.3)'), 'gold chip spec colors');
  assert.ok(css.includes('rgba(239, 68, 68, 0.12)') && css.includes('rgba(239, 68, 68, 0.35)'), 'alert strip spec colors');
});

test('endpoints: quick log, task actions, price ticker, quotes', () => {
  const quick = read('vayuma/api/fd_activity_quick.php');
  assert.ok(quick.includes('gps_lat') && quick.includes('photo_path'), 'GPS + photo capture');
  assert.ok(quick.includes('is_uploaded_file'), 'real upload validation');
  const tasks = read('vayuma/api/fd_task_actions.php');
  assert.ok(tasks.includes('remind_24h') && tasks.includes("'select_crop'") && tasks.includes("'cadence'"), 'remind + prefs');
  assert.ok(tasks.includes("action === 'done'") && tasks.includes('completed_lat'), 'Done GPS tagging');
  const prices = read('vayuma/api/fd_market_prices.php');
  assert.ok(prices.includes('produce_listings') && prices.includes('trend'), 'price ticker');
  const quotes = read('vayuma/api/fd_market_quote.php');
  assert.ok(quotes.includes('market_quotes') && quotes.includes("'accept'") && quotes.includes("'counter'"), 'quote flow');
});

test('marketplace: Sell deep link prefill and in-app quote accept flow', () => {
  const mkt = read('vayuma/market_connect.php');
  assert.ok(mkt.includes("($_GET['action'] ?? '') === 'create'"), 'create deep link');
  assert.ok(mkt.includes('Request Quote'), 'buyer quote CTA');
  assert.ok(mkt.includes('id="my-quotes"'), 'My Quotes panel');
  assert.ok(mkt.includes("value=\"accept\"") && mkt.includes("value=\"counter\"") && mkt.includes("value=\"decline\""), 'seller responses');
  assert.ok(mkt.includes('value=\"withdraw\"'), 'buyer withdraw');
  const add = read('vayuma/add_produce.php');
  assert.ok(add.includes("WHERE f.user_id = ? AND fc.crop_name = ?"), 'crop-name prefill from own crops');
});

test('community: feed-first service replaces the old screen (2026-12-12 order)', () => {
  // 2026-12-12 user order supersedes the 2026-12-10 pin: drop the existing
  // design entirely and build a new Community (Social) Feed-first service
  // with multiple feed-managing algorithms (docs/COMMUNITY_SPEC.md).
  const comm = read('vayuma/community.php');
  assert.ok(comm.includes('assets/js/community.js'), 'new feed client');
  assert.ok(comm.includes('cm-strip'), 'circle strip');
  assert.ok(comm.includes('id="boot"'), 'embedded first feed page');
  const feed = read('vayuma/lib/community/Feed.php');
  assert.ok(feed.includes('vayuma_cf_foryou'), 'For You algorithm');
  assert.ok(feed.includes('vayuma_cf_following'), 'Following algorithm');
  assert.ok(feed.includes('vayuma_cf_recycle'), 'recap recycle algorithm');
  assert.ok(read('vayuma/api/community/moderate.php').includes("'remove'"), 'moderation actions');
  assert.ok(read('vayuma/assets/css/community.css').includes('.cm-card'), 'card contract');
});

test('season summary exports CSV and a printable PDF view', () => {
  const rep = read('vayuma/season_report.php');
  assert.ok(rep.includes('text/csv'), 'CSV download');
  assert.ok(rep.includes('window.print()'), 'print to PDF');
  assert.ok(rep.includes('vayuma-season-summary-'), 'named export');
  assert.ok(rep.includes('farm_activities') && rep.includes('farmer_daily_tasks'), 'reads both logs');
});

test('deck JS: 3-second save, GPS, photo, ticker and Try again states', () => {
  const js = read('vayuma/assets/js/dashboard.js');
  assert.ok(js.includes('api/fd_activity_quick.php'), 'quick save endpoint');
  assert.ok(js.includes('navigator.geolocation'), 'GPS capture');
  assert.ok(js.includes('api/fd_market_prices.php'), 'ticker');
  assert.ok(js.includes('Try again'), 'error state with retry');
  assert.ok(js.includes('csrf_token'), 'CSRF field name matches the helper');
});
