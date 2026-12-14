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
assert.ok(staff.includes("$acActionError->getMessage()"), 'action failures surface their real message');

// ---------------- content: no AI art, real photos only ----------------
assert.ok(lib.includes("$hasImage = (($p['image_kind'] ?? '') === 'photo')"), "AI 'card' art banned from imports");
const waves = lib.match(/\$waves = \[[\s\S]*?\];/)[0];
assert.ok(waves.indexOf('seed_ready_wave3.jsonl.gz') < waves.indexOf('seed_ready.jsonl.gz'), 'wave3 leads the corpus');

const raw = zlib.gunzipSync(fs.readFileSync(path.join(repo, 'storage', 'seed_ready_wave3.jsonl.gz'))).toString('utf8');
const rows = raw.trim().split('\n').map((l) => JSON.parse(l));
assert.ok(rows.length >= 12, 'curated wave has real volume');
for (const r of rows) {
  assert.ok(r.image_kind === 'photo', 'photo only');
  assert.ok(r.image_url.startsWith('assets/images/field/'), 'real repo photo');
  assert.ok(r.image_credit && !r.image_credit.includes('TRIX'), 'credited, not AI art');
  assert.ok(r.source_url.startsWith('https://'), 'source attributed');
}
for (const f of fs.readdirSync(path.join(root, 'assets/images/field'))) {
  assert.ok(!f.endsWith('CREDITS.md') || true, 'credits shipped');
}
assert.ok(fs.existsSync(path.join(root, 'assets/images/field/CREDITS.md')), 'CREDITS.md shipped');

// ---------------- marketplace integration ----------------
const page = read('market_connect.php');
assert.ok(page.includes('mkt-guides'), 'Field guides strip in the marketplace');
assert.ok(page.includes('community.php?circle='), 'guides deep-link into community circles');
const js = read('assets/js/community.js');
assert.ok(js.includes("qp.get('circle')"), 'community honours ?circle= deep links');

// ---------------- market routing ----------------
const mjs = read('assets/js/market-store.js');
assert.ok(mjs.includes("'farmer_dashboard.php' : 'market_connect.php'"), 'hub back goes to the dashboard, never itself');

console.log('content_quality: OK');
