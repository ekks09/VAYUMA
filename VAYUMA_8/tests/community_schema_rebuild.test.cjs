'use strict';
// 2026-12-14 (user: "new sql editor copy paste code to remove current community
// schema and lets construct a correct one... Community needs a whole entire
// rebuild first inspect all community related files, sql and Admin roles inside
// staff access that link to Community"). Pins the full drop+rebuild SQL and the
// code fixes that make the rebuild actually work end to end.
const fs = require('fs');
const path = require('path');
const assert = require('assert');

const root = path.join(__dirname, '..', 'vayuma');
const read = (p) => fs.readFileSync(path.join(root, p), 'utf8');

// ---------------- the rebuild script itself ----------------
const sql = read('database/migrations/community/2026_12_14_full_rebuild.sql');

// drop section removes EVERY current + legacy community shape
for (const t of ['community_profiles', 'community_circles', 'community_circle_members',
  'community_posts', 'community_post_views', 'community_votes', 'community_bookmarks',
  'community_follows', 'community_comments', 'community_notifications', 'community_reports',
  'community_blocks', 'community_hidden_posts', 'community_rate', 'community_seed_log',
  'community_post_media', 'community_inquiries', 'community_post_reactions', 'community_presence']) {
  assert.ok(sql.includes('DROP TABLE IF EXISTS ' + t + ';'), 'drops ' + t);
}
// user data is never touched
assert.ok(!/DROP TABLE IF EXISTS (users|produce_listings|orders|farmer_circles)\b/.test(sql), 'user/business tables untouched');

// create section: 17 tables (15 core + post_media + inquiries)
const creates = sql.match(/CREATE TABLE IF NOT EXISTS/g) || [];
assert.strictEqual(creates.length, 17, '17 CREATE TABLE statements');

// community_posts carries every column the seeder + feed + composer write
for (const col of ['author_id', 'post_type', 'circle_slug', 'flair', 'county_tag', 'title', 'body',
  'search_text', 'image_url', 'image_kind', 'image_credit', 'source_name', 'source_url',
  'content_hash', 'seed_key', 'risk_tier', 'quality_score', 'shuffle_bucket', 'status', 'valid_until']) {
  assert.ok(sql.includes(col), 'community_posts column ' + col);
}
assert.ok(sql.includes("status ENUM('published','pending_review','hidden','removed')"), 'post status enum matches code');

// post_media has NO cross-era foreign key (both post eras reference it)
const mediaBlock = sql.slice(sql.indexOf('CREATE TABLE IF NOT EXISTS community_post_media'));
assert.ok(!mediaBlock.slice(0, 900).includes('FOREIGN KEY'), 'post_media carries no cross-era FK');

// buyer-inquiry inbox survives (standing: community_inbox.php is the buyer-inquiry inbox)
assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS community_inquiries'), 'inquiries table rebuilt');
assert.ok(sql.includes("status ENUM('sent','replied','closed')"), 'inquiry status enum matches code');

// users.avatar_url is ensured for the inbox sender row (guarded ALTER)
assert.ok(sql.includes("ADD COLUMN avatar_url VARCHAR(255) NULL"), 'users.avatar_url guarded ALTER included');
assert.ok(sql.includes('PREPARE st FROM @ddl'), 'guarded ALTER pattern (TiDB-safe)');

// seed: all 16 circles + official profile
for (const slug of ['general', 'maize', 'dairy', 'poultry', 'livestock', 'potatoes', 'legumes',
  'vegetables', 'fruits', 'cash-crops', 'pests', 'soil', 'irrigation', 'weather', 'market', 'fish-bees']) {
  assert.ok(sql.includes("'" + slug + "'"), 'circle seeded: ' + slug);
}
assert.ok(sql.includes("handle_lc='vayuma_vc'") || sql.includes("handle_lc = 'vayuma_vc'"), 'official profile seeded');
assert.ok(sql.includes('tables_created'), 'verification section included');

// ---------------- the code fixes the rebuild depends on ----------------
const feed = read('lib/community/Feed.php');
assert.ok(feed.includes('vayuma_cf_hydrate_cols($conn, $p)'), 'recycle passes mysqli, not the profile id (feed-outage fatal)');
assert.ok(feed.includes('catch (Throwable $recycleError)'), 'recap can never 500 the feed again');

const create = read('api/community/create_post.php');
assert.ok(create.includes("bind_param('issssssssiisssdis'"), 'composer binds risk_tier as string and quality as double');

const admin = read('includes/admin_console.php');
// Pin override (2026-12-15 fresh start (user): file corpus retired — community content ships as TiDB SQL): no corpus pointer — starter notes seed via INSERT IGNORE on seed_key.
assert.ok(admin.includes('vayuma_ac_seed_starter'), 'seed-starter action kept');

const page = read('community.php');
assert.ok(page.includes("require __DIR__ . '/includes/pwa.php'"), 'community boots through the shared PWA head');
assert.ok(!page.includes('content="#05110B"'), 'no duplicate theme-color outside the shared head');

// One Admin Control Room, entered from the Staff Access portal.
const staff = read('staff_accounts.php');
assert.ok(staff.includes('href="admin_dashboard.php"'), 'Staff Access links to the central dashboard');
const dashboard = read('admin_dashboard.php');
for (const a of ['ad_post_moderate', 'ad_listing_state']) {
  assert.ok(dashboard.includes(a), 'central dashboard action ' + a + ' linked');
}
// 2026-12-22: the seed/probe controls are gone from the Community panel; the
// helper library still exposes them for CLI/setup paths.
assert.ok(!dashboard.includes('ad_seed'), 'no seed CTA on the central dashboard');

console.log('community_schema_rebuild: OK');
