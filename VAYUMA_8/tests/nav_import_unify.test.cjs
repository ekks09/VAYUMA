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

// every column the seeder INSERTs must exist in the rebuilt community_posts
const insertMatch = lib.match(/INSERT IGNORE INTO community_posts\s*\(([^)]+)\)/s);
assert.ok(insertMatch, 'seeder INSERT found');
const seedCols = insertMatch[1].split(',').map((c) => c.trim()).filter(Boolean);
const rebuild = read('database/migrations/community/2026_12_14_full_rebuild.sql');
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

// ---------------- import: one-click full run with progress ----------------
const staff = read('staff_accounts.php');
assert.ok(staff.includes('ac_import_json'), 'JSON mode for the progress loop');
assert.ok(staff.includes('id="acImportStatus"'), 'live status element');
assert.ok(staff.includes('Import community corpus (52,817 posts)'), 'honest label (no vague "copy posts")');
assert.ok(staff.includes('setTimeout(step, 300)'), 'keeps importing until done');
const ac = read('includes/admin_console.php');
assert.ok(ac.includes('vayuma_setup_community_converge($conn)'), 'import converges the schema first');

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
assert.ok(cjs.includes("if (hp) hp.hidden = true;"), 'header + Post hides behind the empty card');
assert.ok(!cjs.includes("const post = el('button', 'cm-primary', '+ Post');"), 'end module no longer adds a third + Post');

// ---------------- market: search, grid, rows, empty state ----------------
const scss = read('assets/css/storefront.css');
assert.ok(scss.includes('flex: 1; min-width: 0; height: 40px'), 'search input flexes');
assert.ok(scss.includes('position: static; flex-shrink: 0; width: 36px'), 'search button in-flow');
assert.ok(scss.includes('grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 6px; width: 100%'), 'category grid fits the viewport');
assert.ok(scss.includes('.vayuma-store { padding-bottom: 92px; }'), 'store clears the dock at 92px');
const page = read('market_connect.php');
assert.ok(page.includes("['label' => 'Dairy',"), 'short tile label');
assert.ok(!page.includes('mkt-bar__row1') && !page.includes('mkt-bar__row2'), 'two stacked filter rows merged');
assert.ok(page.includes('mkt_empty_feed'), 'honest empty feed message');

// ---------------- corpus values fit the rebuilt enums ----------------
const sample = execSync("zcat storage/seed_ready.jsonl.gz | head -400", { encoding: 'utf8', cwd: path.join(__dirname, '..'), maxBuffer: 16 * 1024 * 1024 });
const types = /ENUM\('vc_guide','vc_alert','vc_market','farmer_live'\)/.test(rebuild);
const flairs = /ENUM\('question','guide','alert','success','market','tip'\)/.test(rebuild);
assert.ok(types && flairs, 'rebuilt enums intact');
for (const line of sample.trim().split('\n').slice(0, 200)) {
  const row = JSON.parse(line);
  assert.ok(['vc_guide', 'vc_alert', 'vc_market', 'farmer_live'].includes(row.post_type), `post_type ${row.post_type}`);
  assert.ok(['question', 'guide', 'alert', 'success', 'market', 'tip'].includes(row.flair), `flair ${row.flair}`);
}

console.log('nav_import_unify: OK');
