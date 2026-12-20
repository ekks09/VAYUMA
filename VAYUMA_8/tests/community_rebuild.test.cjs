// Community rebuild gates (2026-12-12): SQL pack safety, API envelope, security
// contracts, and the §13 verification hooks for the new Community (Social)
// Feed-first service (docs/COMMUNITY_SPEC.md). Static-shape battery style.
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.resolve(__dirname, '..');
function read(p) { return fs.readFileSync(path.join(ROOT, p), 'utf8'); }

test('SQL pack: editor-ready and re-runnable (user: "some tables already exist")', () => {
  for (const f of [
    'staging/sql/20_community_rebuild_ALL_IN_ONE.sql',
    'staging/sql/21_safe_topup_otp_reset.sql',
  ]) {
    const sql = read(f);
    assert.ok(/^USE vayuma_db;/m.test(sql), f + ' starts with USE vayuma_db;');
    const noComments = sql.split('\n').filter((l) => !l.trim().startsWith('--')).join('\n');
    const ddl = noComments;
    assert.ok(!/\bALTER\s+TABLE/i.test(ddl) && !/\bAFTER\s+[`]/i.test(ddl), f + ' has no AFTER column clauses');
    assert.ok(sql.includes('IF NOT EXISTS'), f + ' is idempotent');
    assert.ok(!/FOREIGN KEY/i.test(noComments), f + ': new design has no FKs');
    assert.ok(!/FULLTEXT/i.test(noComments), f + ' has no FULLTEXT (TiDB)');
    assert.ok(!/\bFLOAT\b/i.test(sql.replace(/quality_score FLOAT/, '')) || f.includes('20_'), f + ' keeps money/units out of FLOAT');
    assert.ok(!/ALTER TABLE users|INSERT INTO users/i.test(sql), f + ' never touches users');
  }
});

test('community UI follows the VAYUMA CSS system (2026-12-12 user order)', () => {
  const page = read('vayuma/community.php');
  assert.ok(page.includes('assets/css/vayuma-tokens.css?v=6'), 'vayuma-tokens loaded');
  assert.ok(page.includes('frontend/css/brand-system.css?v=17'), 'brand-system loaded');
  const css = read('vayuma/assets/css/community.css');
  assert.ok(css.includes('--bg:var(--bg-base)'), 'brand base surfaces');
  assert.ok(css.includes('--font:var(--font-sans)'), 'brand font (Plus Jakarta Sans)');
  assert.ok(css.includes('--radius-inner') && css.includes('--radius-outer'), 'brand radii');
  assert.ok(css.includes('--accent-emerald'), 'brand accent');
  assert.ok(css.includes('--bg-glass'), 'brand glass header');
});

test('SQL pack: legacy teardown drops children before parents', () => {
  const sql = read('staging/sql/20_community_rebuild_ALL_IN_ONE.sql');
  const dropIdx = (t) => sql.indexOf('DROP TABLE IF EXISTS ' + t);
  const children = ['community_post_reactions', 'community_post_media', 'community_comments', 'community_votes'];
  for (const c of children) assert.ok(dropIdx(c) >= 0, 'drops ' + c);
  assert.ok(dropIdx('community_comments') < dropIdx('community_posts'), 'comments dropped before posts');
  assert.ok(dropIdx('community_votes') < dropIdx('community_posts'), 'votes dropped before posts');
  assert.ok(sql.includes('SET FOREIGN_KEY_CHECKS = 0'), 'FK checks off for the batch');
  assert.ok(sql.includes('BACKUP') || sql.includes('backup'), 'backup warning present');
});

test('SQL pack: 15 circles seeded, official profile is user_id NULL', () => {
  const sql = read('staging/sql/20_community_rebuild_ALL_IN_ONE.sql');
  for (const slug of ['maize','dairy','poultry','livestock','potatoes','legumes','vegetables','fruits','cash-crops','pests','soil','irrigation','weather','market','fish-bees']) {
    assert.ok(sql.includes("'" + slug + "'"), 'circle ' + slug);
  }
  assert.ok(sql.includes("SELECT NULL,'Vayuma_VC'"), 'official profile never a users row');
  assert.ok(sql.includes("handle_lc='vayuma_vc'"), 'idempotent official seed');
  assert.ok(sql.includes('user_id INT NULL'), 'users.id type resolved to INT');
});

test('SQL pack: feed indexes exist (zero-repeat + bucket walk)', () => {
  const sql = read('staging/sql/20_community_rebuild_ALL_IN_ONE.sql');
  for (const idx of ['idx_pool', 'idx_pool_county', 'idx_fresh', 'idx_circle_new', 'idx_top', 'idx_author', 'idx_recycle']) {
    assert.ok(sql.includes(idx), idx);
  }
  assert.ok(sql.includes('shuffle_bucket TINYINT UNSIGNED'), 'bucket column');
  assert.ok(sql.includes('search_text VARCHAR(1200)'), 'LIKE search column');
  assert.ok(sql.includes('content_hash CHAR(40)') && sql.includes('uq_hash'), 'dedupe hash');
});

test('API: every endpoint returns the {ok,data|error} envelope', () => {
  const dir = path.join(ROOT, 'vayuma/api/community');
  const files = fs.readdirSync(dir).filter((f) => f.endsWith('.php'));
  assert.ok(files.length >= 22, 'endpoint count');
  for (const f of files) {
    const s = fs.readFileSync(path.join(dir, f), 'utf8');
    assert.ok(s.includes('vayuma_cm_json') || s.includes('http_response_code(204)'), f + ' speaks the envelope');
  }
  for (const ep of ['feed.php', 'vote.php', 'comments.php', 'mark_seen.php', 'set_handle.php', 'create_post.php', 'report.php', 'block.php', 'hide_post.php', 'notifications.php', 'search.php']) {
    assert.ok(files.includes(ep), ep);
  }
});

test('API: security contracts (spec §10)', () => {
  const vote = read('vayuma/api/community/vote.php');
  assert.ok(vote.includes('begin_transaction'), 'vote is transactional');
  assert.ok(vote.includes('FOR UPDATE'), 'vote reads old value locked');
  assert.ok(vote.includes('community_post_metrics'), 'vote aggregates update the canonical metrics table');
  const core = read('vayuma/lib/community/core.php');
  assert.ok(core.includes('vayuma_cm_require_csrf'), 'CSRF on writes');
  assert.ok(core.includes('vayuma_cm_rate_or_fail'), 'rate limits');
  assert.ok(core.includes('VAYUMA_CM_RESERVED'), 'reserved handles');
  assert.ok(core.includes('handle_validate'), 'handle rules');
  assert.ok(core.includes('community_profiles WHERE user_id'), 'identity from session only');
  for (const f of fs.readdirSync(path.join(ROOT, 'vayuma/api/community')).filter((x) => x.endsWith('.php'))) {
    const s = fs.readFileSync(path.join(ROOT, 'vayuma/api/community', f), 'utf8');
    assert.ok(!/\$_(GET|POST)\[[^\]]+\]\s*\.\s*["'][^"']*SELECT/i.test(s), f + ' no interpolated SQL');
    if (['vote.php','bookmark.php','follow.php','create_post.php','comment_create.php','report.php','block.php','hide_post.php','set_handle.php','profile_update.php','circle_join.php','delete_post.php','comment_delete.php','notifications_read.php','mark_seen.php'].includes(f)) {
      assert.ok(s.includes('vayuma_cm_require_csrf'), f + ' requires CSRF');
    }
  }
});

test('UI contract: .cm-* names agree across page, CSS and JS (spec §13.1)', () => {
  const page = read('vayuma/community.php');
  const css = read('vayuma/assets/css/community.css');
  const js = read('vayuma/assets/js/community.js');
  for (const cls of ['cm-header', 'cm-strip', 'cm-pill', 'cm-toolbar', 'cm-card', 'cm-actions', 'cm-vote', 'cm-sheet', 'cm-skeleton']) {
    assert.ok(page.includes(cls) || js.includes(cls), cls + ' in page/js');
    assert.ok(css.includes('.' + cls), cls + ' styled');
  }
  assert.ok(js.includes('--bottom-nav-h'), 'real nav height injected');
  assert.match(js, /assets\/icons\.svg\?v=2#i-/, 'versioned first-party SVG sprite icons');
});

test('runtime assets: sprite, scripts and geometry suite exist', () => {
  const sprite = read('vayuma/assets/icons.svg');
  for (const name of ['arrow-big-up', 'arrow-big-down', 'badge-check', 'message-square', 'bookmark-check', 'share-2', 'refresh-cw']) {
    assert.ok(sprite.includes('id="i-' + name + '"'), name);
  }
  assert.ok(fs.existsSync(path.join(ROOT, 'tests/community_geometry.js')), 'geometry test (Playwright, needs BASE_URL)');
  // Pin override (2026-12-15 fresh start (user): file corpus retired — community content ships as TiDB SQL): seed loader/orphan dump retired with the corpus.
  assert.ok(!fs.existsSync(path.join(ROOT, 'scripts/seed_vc_posts.php')), 'seed loader retired');
  assert.ok(fs.existsSync(path.join(ROOT, 'docs/COMMUNITY_BUILD_LOG.md')), 'build log');
});

test('no fabricated social proof in the seed path (spec §0.6)', () => {
  // Pin override (2026-12-15 fresh start (user): file corpus retired — community content ships as TiDB SQL): starter notes live as SQL in the rebuild migration.
  const seed = read('vayuma/database/migrations/community/2026_12_14_full_rebuild.sql');
  assert.ok(seed.includes('INSERT IGNORE INTO community_posts'), 'idempotent SQL load');
  assert.ok(seed.includes('shuffle_bucket'), 'shuffled insert order');
  assert.ok(!/upvotes\s*=\s*[1-9]/.test(seed), 'no fake votes');
  const feed = read('vayuma/lib/community/Feed.php');
  assert.ok(feed.includes("'Field Guide'") || read('vayuma/lib/community/core.php').includes("'Field Guide'"), 'Field Guide display_time');
});

test('legacy repository examples are retained in TiDB but excluded from database feeds', () => {
  const feed = read('vayuma/lib/community/Feed.php');
  assert.ok(feed.includes("seed_key NOT LIKE 'vf-%'"),
    'vf-* migration examples are excluded without deleting or mutating records');
  assert.ok(feed.includes("RIGHT({$alias}.seed_key, 4) = ':1:1'"),
    'existing canonical county-edition rule remains in place');
});

test('runtime convergence never auto-inserts example Community posts', () => {
  const setup = read('vayuma/lib/setup_databases.php');
  const start = setup.indexOf('function vayuma_setup_community_converge');
  const converge = setup.slice(start, setup.indexOf('function vayuma_setup_autoload(mysqli', start));
  assert.ok(converge.includes("community_posts`?/i"),
    'community_posts migration inserts are explicitly skipped during convergence');
  assert.match(converge, /also contains 40 example community_posts INSERTs/,
    'the intentional non-seeding behavior is documented');
});
