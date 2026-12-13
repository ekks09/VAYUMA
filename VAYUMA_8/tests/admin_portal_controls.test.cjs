'use strict';
// 2026-12-13 (user: "redefine my Admin controlls for better management of
// Vayuma Admin that is inside of Staff Access ... Market control and Community
// especially this its still not working"). Pins:
//  1. Admin Portal (staff_accounts.php #admin-portal) is a real console:
//     overview strip + inline Market control (listing moderation) + inline
//     Community control (import, feed health probe, moderation queue) + the
//     original deep-link grid (T47 pins keep all links).
//  2. Listing moderation writes ONLY live-enum statuses (available|sold|
//     removed). 'paused' never existed and silently failed — banned.
//  3. Community actions are admin-gated AND audited; the feed itself can
//     never render empty while published posts exist (fallback pool).
const fs = require('fs');
const path = require('path');
const assert = require('assert');

const root = path.join(__dirname, '..', 'vayuma');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');

// ---- 1. portal console ----
const staff = read('staff_accounts.php');
assert.ok(staff.includes('id="admin-portal"'), 'portal kept');
for (const a of ['ac_listing_state', 'ac_post_moderate', 'ac_community_import', 'ac_feed_probe']) {
  assert.ok(staff.includes("'" + a + "'"), 'handler for ' + a);
}
assert.ok(staff.includes('vayuma_staff_admin_active($staffId)'), 'console actions admin-gated');
assert.ok(staff.includes("Market control"), 'market control section');
assert.ok(staff.includes("Community control"), 'community control section');
assert.ok(staff.includes('vayuma_ac_listing_set_status'), 'inline listing actions');
assert.ok(staff.includes('vayuma_ac_feed_probe'), 'feed health probe');
assert.ok(staff.includes('vayuma_ac_import_posts'), 'one-tap import');
assert.ok(staff.includes('vayuma_ac_moderate_post'), 'moderation queue wired');
assert.ok(staff.includes('name="admin_passphrase"'), 'unlock kept');
// every deep link from T47 survives
for (const page of ['admin_dashboard.php', 'admin_verification.php', 'admin.php', 'admin_subscriptions.php', 'admin_marketplace.php', 'admin_categories.php', 'admin_ai_dashboard.php', 'admin_agro_knowledge.php', 'admin_agro_rules.php', 'admin_setup.php']) {
  assert.ok(staff.includes('href="' + page + '"'), 'portal reaches ' + page);
}

// ---- 2. helper lib ----
const ac = read('includes/admin_console.php');
for (const fn of ['vayuma_ac_overview', 'vayuma_ac_listings', 'vayuma_ac_listing_set_status', 'vayuma_ac_community_stats', 'vayuma_ac_feed_probe', 'vayuma_ac_import_posts', 'vayuma_ac_pending_posts', 'vayuma_ac_moderate_post']) {
  assert.ok(ac.includes('function ' + fn + '('), fn);
}
assert.ok(ac.includes("['available', 'sold', 'removed']"), 'only live-enum listing statuses');
assert.ok(!ac.includes("'paused'"), 'no phantom status');
assert.ok(ac.includes('vayuma_account_audit'), 'every write is audited');
assert.ok(ac.includes("'pending_review'") && ac.includes("'published'") && ac.includes("'removed'"), 'community moderation statuses');

// ---- 3. marketplace console fix ----
const market = read('admin_marketplace.php');
assert.ok(!market.includes("status = 'paused'"), 'no paused writes');
assert.ok(market.includes("status = 'removed'"), 'pause = soft-delete removed');
assert.ok(market.includes("status = 'available' WHERE id = ? AND status = 'removed'"), 'release restores available');

// ---- 4. feed can never render empty ----
const feed = read('lib/community/Feed.php');
assert.ok(feed.includes('function vayuma_cf_fallback_posts('), 'fallback pool exists');
assert.ok(feed.includes("vayuma_cf_fallback_posts($conn, $pid, $limit)"), 'foryou falls back');
assert.ok(feed.includes("vayuma_cf_fallback_posts($conn, $pid, $limit, $slug)"), 'circle falls back');
assert.ok(!feed.includes('ORDER BY RAND()'), 'no random sorts');

console.log('admin_portal_controls: OK');
