'use strict';
// 2026-12-14 unified audit (bottom nav across routes, community, market, and
// "the admin option to copy posts into DB ... completely not working — remove
// or reconstruct it fully"). Pins the reconstruction:
//   import  — non-destructive schema convergence (rebuild columns/tables added,
//             NEVER dropped), one-click full import with live progress,
//             {ok,data} JSON mode, honest label.
//   nav     — ONE six-slot grid (repeat(6,1fr)), 68px container with
//             padding-bottom: max(8px, env(safe-area-inset-bottom)), 10px
//             nowrap labels, short display labels (Crops), no wrap-anywhere.
//   community — [hidden] wins over class display (false offline banner +
//             orphaned empty bar root cause), one + Post at a time.
//   market  — search input/button flex siblings, 4-col minmax(0,1fr) grid,
//             "Dairy" tile, merged single filter row, honest empty state.
const fs = require('fs');
const path = require('path');
const assert = require('assert');
const { execSync } = require('child_process');

const root = path.join(__dirname, '..', 'vayuma');
const read = (p) => fs.readFileSync(path.join(root, p), 'utf8');

// ---------------- import: schema converge is real and non-destructive ----------------
const lib = read('lib/setup_databases.php');
assert.ok(lib.includes('function vayuma_setup_community_converge('), 'converge function exists');
assert.ok(lib.includes("preg_replace('/--.*$/m', '', $sql)"), 'inline comments stripped (they glued columns together)');
const convergeBody = lib.slice(lib.indexOf('function vayuma_setup_community_converge('), lib.indexOf('function vayuma_setup_autoload('));
assert.ok(!/DROP\s+TABLE/i.test(convergeBody), 'converge NEVER drops tables');
assert.ok(convergeBody.includes('ADD COLUMN'), 'missing columns are added in place');
assert.ok(lib.includes('$converge = vayuma_setup_community_converge($conn);'), 'autoload converges before importing');

// every column the SQL starter seeds INSERT must exist in community_posts
// Pin override (2026-12-15 fresh start (user): file corpus retired): the seeder
// INSERT is gone; the starter notes carry their own INSERT statements.
const rebuild = read('database/migrations/community/2026_12_14_full_rebuild.sql');
const insertMatch = rebuild.match(/INSERT IGNORE INTO community_posts\s*\(([^)]+)\)/s);
assert.ok(insertMatch, 'starter seed INSERT found');
const seedCols = insertMatch[1].split(',').map((c) => c.trim()).filter(Boolean);
const createMatch = rebuild.match(/CREATE TABLE IF NOT EXISTS\s+`?community_posts`?\s*\((.*?)\)\s*ENGINE/is);
assert.ok(createMatch, 'rebuilt community_posts found');
const cleanBody = createMatch[1].replace(/--.*$/gm, '');
const haveCols = new Set();
for (const line of cleanBody.split(/,\s*\n/)) {
  const t = line.trim().replace(/,+$/, '');
  if (!t || /^(PRIMARY|UNIQUE|KEY|CONSTRAINT|FOREIGN|INDEX|CHECK|\))/i.test(t)) continue;
  const m = t.match(/^`?(\w+)`?\s+/);
  if (m) haveCols.add(m[1]);
}
for (const c of seedCols) assert.ok(haveCols.has(c), `seeder column ${c} exists in rebuilt schema`);

// ---------------- seeding: one tap, idempotent SQL ----------------
// Pin override (2026-12-15 fresh start (user): file corpus retired): the JSON
// progress loop is gone — one tap runs convergence over the SQL seeds.
const adminDashboard = read('admin_dashboard.php');
// Pin update 2026-12-22 (user report: "dev buttons ... should never be sitting as
// giant primary CTAs in the Community management view"): the dashboard keeps
// moderation writes only. Seeding stays a System setup action.
assert.ok(!adminDashboard.includes('ad_seed'), 'no community seed control on the admin dashboard');
assert.ok(!adminDashboard.includes('ad_probe'), 'no feed health probe button on the admin dashboard');
assert.ok(adminDashboard.includes('ad_post_moderate'), 'moderation actions stay on the dashboard');
assert.ok(adminDashboard.includes('Return to Staff Access'), 'admin remains associated with Staff Access');
const setupPage = read('admin_setup.php');
assert.ok(setupPage.includes('Seed starter content (SQL)'), 'honest SQL label in system setup');
assert.ok(!adminDashboard.includes('acImportForm'), 'import progress loop retired');
const ac = read('includes/admin_console.php');
assert.ok(ac.includes('vayuma_setup_community_converge($conn)'), 'seeding converges the schema first');

// ---------------- bottom nav: one shared bar, no truncation ----------------
const nav = read('includes/components/floating_nav.php');
assert.ok(nav.includes("$shortLabels = ['Crops & Livestock' => 'Crops']"), 'crisp single-word dock labels');
assert.ok(nav.includes('<span class="m-nav__label">'), 'label span kept');
const brand = read('frontend/css/brand-system.css');
assert.ok(brand.includes('html body .m-nav.m-nav--six { display: grid; grid-template-columns: repeat(6, 1fr); }'), 'six equal slots');
assert.ok(brand.includes('min-height: 68px; height: auto;'), '68px container that grows');
assert.ok(brand.includes('padding: 4px 4px max(8px, env(safe-area-inset-bottom));'), 'safe area inside the dock');
assert.ok(brand.includes('font: 600 10px/12px'), '10px labels');
assert.ok(brand.includes('white-space: nowrap;'), 'labels never wrap');
assert.ok(brand.includes('overflow-wrap: normal;'), 'no mid-word wrap of "+ Log"');
assert.ok(brand.includes('bottom: var(--dock-gap);'), 'downward offset removed');
const tokens = read('assets/css/vayuma-tokens.css');
assert.ok(tokens.includes('--dock-height: 68px;'), 'dock height token matches');

// ---------------- community: [hidden] root cause + single + Post ----------------
const cjs = read('assets/js/community.js');
const ccss = read('assets/css/community.css');
assert.ok(ccss.includes('[hidden]{display:none!important}'), 'hidden beats class display rules (false banner + empty bar)');
assert.ok(!cjs.includes("if (hp) hp.hidden = true;"), 'primary Post action stays reachable when the feed is empty');
assert.ok(!cjs.includes("const post = el('button', 'cm-primary', '+ Post');"), 'end module no longer adds a third + Post');

// ---------------- market: search, grid, rows, empty state ----------------
const scss = read('assets/css/storefront.css');
// Pin override 2026-12-15 user (market header collisions): the search input
// T68 override: 140px overflowed the 360px store header once the 40px cart
// joined the flex line (user: "The search button in market place overlaps with
// the cart button") — 120px keeps every control in its own lane.
assert.ok(scss.includes('flex: 1; min-width: 120px; height: 40px'), 'search input flexes');
// PIN OVERRIDE (2026-12-26 header polish): the GO button grew to a 40px
// circle matching the 40px input — still in-flow, still its own lane.
assert.ok(scss.includes('position: static; flex-shrink: 0; width: 40px'), 'search button in-flow');
assert.ok(scss.includes('grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 6px; width: 100%'), 'category grid fits the viewport');
// Pin override 2026-12-15 user: heading sliced behind the dock — clearance 120px.
assert.ok(scss.includes('.vayuma-store { padding-bottom: 120px; }'), 'store clears the dock at 120px');
const page = read('market_connect.php');
assert.ok(page.includes("['label' => 'Dairy',"), 'short tile label');
assert.ok(!page.includes('mkt-bar__row1') && !page.includes('mkt-bar__row2'), 'two stacked filter rows merged');
// Pin override 2026-12-15 user: ONE unified empty state — the honest message
// now renders through t('mkt_empty_title') + t('mkt_empty_desc') (language.php).
assert.ok(page.includes("t('mkt_empty_title')") && page.includes("t('mkt_empty_desc')"), 'honest empty feed message');

// ---------------- SQL starter seeds fit the rebuilt enums ----------------
// Pin override (2026-12-15 fresh start (user): file corpus retired — community content ships as TiDB SQL): corpus sample replaced by the SQL seeds.
const types = /ENUM\('vc_guide','vc_alert','vc_market','farmer_live'\)/.test(rebuild);
const flairs = /ENUM\('question','guide','alert','success','market','tip'\)/.test(rebuild);
assert.ok(types && flairs, 'rebuilt enums intact');
const rows = [...rebuild.matchAll(/SELECT id,'(\w+)','[\w-]+','(\w+)'/g)];
assert.ok(rows.length >= 40, `starter seed rows (got ${rows.length})`);
for (const m of rows) {
  assert.ok(['vc_guide', 'vc_alert', 'vc_market', 'farmer_live'].includes(m[1]), `post_type ${m[1]}`);
  assert.ok(['question', 'guide', 'alert', 'success', 'market', 'tip'].includes(m[2]), `flair ${m[2]}`);
}

console.log('nav_import_unify: OK');
