'use strict';
// 2026-12-14 content + security + feed audit (user: "Admin options ... removed
// ... hidden behind Staff Access portal only / find out why repo has no posts /
// buttons ... never even work / posts ... not helpful ... remove and search for
// better Images and posts none of them should be AI generated ... integrate
// those posts inside Vayuma inside the marketplace / back button and search
// ... fail to route correctly"). Pins:
//   security — no staff/admin destinations in shared nav (dock/sidebar/menu).
//   feed     — empty-circle fallback, orphaned-author heal, circle seeds in
//              converge, diagnostic probe facts.
//   admin    — successful unlock never reports failure; failures surface their
//              real message.
//   content  — AI card art banned from imports; wave3 = curated real-photo
//              field notes with credits; marketplace Field guides strip +
//              community ?circle= deep link.
//   market   — hub back routes to the dashboard, never to itself.
const fs = require('fs');
const path = require('path');
const assert = require('assert');
const zlib = require('zlib');

const root = path.join(__dirname, '..', 'vayuma');
const repo = path.join(__dirname, '..');
const read = (p) => fs.readFileSync(path.join(root, p), 'utf8');

// ---------------- security: shared nav is clean ----------------
const nav = read('includes/workspace_nav.php');
assert.ok(!nav.includes('vayuma_staff_admin_groups()'), 'dock carries no portal groups');
const side = read('includes/dashboard_sidebar.php');
assert.ok(!side.includes('vayuma_staff_admin_groups()'), 'sidebar carries no portal groups');
const menu = read('includes/header_user_menu.php');
assert.ok(!menu.includes('admin_dashboard.php'), 'no admin links in the shared account menu');
const crumb = read('includes/admin_crumb.php');
assert.ok(crumb.includes('vayuma_staff_admin_links()'), 'portal-internal crumb keeps its links');

// ---------------- feed: never dark again ----------------
const feed = read('lib/community/Feed.php');
assert.ok(feed.includes("if (!$weights) {\n        $weights = ['' => 1];\n    }"), 'feed flows without circles');
const lib = read('lib/setup_databases.php');
assert.ok(lib.includes('INSERT IGNORE INTO'), 'converge runs idempotent circle/profile seeds');
assert.ok(lib.includes('Heal orphaned authors'), 'orphaned authors re-homed on @Vayuma_VC');
const ac = read('includes/admin_console.php');
assert.ok(ac.includes("'with a live author (feed join)'"), 'probe counts the author join');
assert.ok(ac.includes("'circles' =>"), 'probe counts circles');

// ---------------- admin: honest unlock + honest errors ----------------
const staff = read('staff_accounts.php');
assert.ok(staff.includes("elseif ($result !== 'ok')"), 'successful unlock never falls into "not accepted"');
const adminDash = read('admin_dashboard.php');
assert.ok(adminDash.includes("error_log('VAYUMA admin dashboard action failed: ' . $action)"), 'dashboard logs failed admin action names');
assert.ok(adminDash.includes('The action failed safely.'), 'dashboard gives a safe, actionable failure state');

// ---------------- content: SQL-first, no AI art, real photos only ----------------
// Pin override (2026-12-15 fresh start (user): file corpus retired): the wave
// corpus + import ban are replaced by idempotent SQL starter notes.
assert.ok(!lib.includes('seed_ready_wave3.jsonl.gz'), 'corpus waves retired');
assert.ok(!lib.includes('function vayuma_setup_seed_batch'), 'importer retired');
const rebuildSql = fs.readFileSync(path.join(repo, 'vayuma/database/migrations/community/2026_12_14_full_rebuild.sql'), 'utf8');
const notes = (rebuildSql.match(/INSERT IGNORE INTO community_posts/g) || []).length;
assert.ok(notes >= 40, 'starter field notes ship as SQL (got ' + notes + ')');
assert.ok(!/,'card',/.test(rebuildSql), "AI 'card' art banned from the seeds");
assert.ok(!/,'cardhero',/.test(rebuildSql), "AI 'cardhero' art banned from the seeds");
const noteRows = [...rebuildSql.matchAll(/'(assets\/images\/field\/[^']+)'/g)].map((m) => m[1]);
for (const u of new Set(noteRows)) assert.ok(fs.existsSync(path.join(repo, 'vayuma', u)), 'seed photo deployed: ' + u);
assert.ok(rebuildSql.includes(",'photo',"), 'seeded visuals are photos');
assert.ok(fs.existsSync(path.join(root, 'assets/images/field/CREDITS.md')), 'CREDITS.md shipped');

// ---------------- admin dashboard: real one-tap controls ----------------
const dash = read('admin_dashboard.php');
for (const a of ['ad_post_moderate', 'ad_listing_state']) {
  assert.ok(dash.includes(a), 'dashboard action ' + a);
}
// 2026-12-22: seed + probe CTAs left the Community panel (System setup owns
// seeding; health.php?check=community owns the probe).
assert.ok(!dash.includes('ad_seed') && !dash.includes('ad_probe'), 'no developer CTAs in the Community panel');
assert.ok(dash.includes('vayuma_ac_moderate_post($conn, $adminId'), 'dashboard moderates with the acting admin');
assert.ok(dash.includes('class="ac-button'), 'admin dashboard actions are real, styled controls');
assert.ok(dash.includes('<a class="ac-metric'), 'metric cards are clickable links');

// ---------------- marketplace integration ----------------
const page = read('market_connect.php');
assert.ok(page.includes('mkt-guides'), 'Field guides strip in the marketplace');
assert.ok(page.includes('community.php?circle='), 'guides deep-link into community circles');
const js = read('assets/js/community.js');
assert.ok(js.includes("qp.get('circle')"), 'community honours ?circle= deep links');

// ---------------- market routing ----------------
const mjs = read('assets/js/market-store.js');
assert.ok(mjs.includes("'farmer_dashboard.php' : 'market_connect.php'"), 'hub back goes to the dashboard, never itself');

// ---------------- T64: distinct, sourced farming knowledge feed ----------------
const ksPath = path.join(root, 'database', 'migrations', 'community', 'community_knowledge_seed.sql');
assert.ok(fs.existsSync(ksPath), 'community_knowledge_seed.sql exists');
const ks = read('database/migrations/community/community_knowledge_seed.sql');
const factRows = (ks.match(/^.*'assets\/images\/[^']+'\)[,;]?$/gm) || []).length;
assert.ok(factRows >= 180, `knowledge seed carries >=180 real facts (got ${factRows})`);
assert.ok(ks.includes('LIMIT 182'), 'generator seeds one post per distinct source fact');
assert.ok(ks.includes("'All Kenya', f.title"), 'seed rows are national guides, not county duplicates');
assert.ok(ks.includes("handle_lc = 'vayuma_vc'"), 'knowledge posts author as @Vayuma_VC');
assert.ok(ks.includes('kn:'), 'seed_key namespaced kn: for idempotency');
['KALRO', 'ILRI', 'CIMMYT', 'CIP', 'ICRISAT', 'IITA', 'icipe', 'IWMI', 'KEFRI', 'KMFRI', 'Farmers Trend'].forEach((org) => {
  assert.ok(ks.includes(org), `knowledge base sources ${org}`);
});
const kImgs = [...new Set([...ks.matchAll(/'((?:assets\/images\/)[^']+)'/g)].map((m) => m[1]))];
assert.ok(kImgs.length >= 20, `knowledge images varied (${kImgs.length} unique)`);
kImgs.forEach((img) => {
  assert.ok(fs.existsSync(path.join(root, img)), `knowledge image exists: ${img}`);
});
assert.ok(!/card-/.test(ks), 'no banned card art in knowledge seed');
assert.ok(read('includes/admin_console.php').includes('vayuma_ck_seed('), 'seed button loads the knowledge facts');
const ckLib = read('lib/community_knowledge_seed.php');
assert.ok(ckLib.includes('function vayuma_ck_seed('), 'knowledge seeder lib defines vayuma_ck_seed');
assert.ok(ckLib.includes('community_knowledge_seed.sql'), 'seeder executes the shared SQL');
const kc = read('assets/images/knowledge/CREDITS.md');
assert.ok(kc.includes('kn-maize-01'), 'knowledge CREDITS.md credits per file');

console.log('content_quality: OK');
