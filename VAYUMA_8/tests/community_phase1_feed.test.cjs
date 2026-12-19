'use strict';
// 2026-12-19 Phase 1 (VAYUMA TRIX master stabilisation): Community feed
// ingestion repair. Pins the source-connector rebuild (Open-Meteo removed
// from Community ingestion, genuine agricultural sources public-eligible),
// the farmer-post first-class merge, vote/save state unification, external
// source attribution truth, and the Me tab.
const fs = require('fs');
const path = require('path');
const test = require('node:test');
const assert = require('node:assert');
const root = path.resolve(__dirname, '..', 'vayuma');
const repo = path.resolve(__dirname, '..');
const pipeline = path.join(repo, '..', 'scripts', 'community_seed_pipeline');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');
const readRepo = (f) => fs.readFileSync(f, 'utf8');

test('pipeline: Open-Meteo is not a Community source and real sources are eligible', () => {
  const manifest = JSON.parse(readRepo(path.join(pipeline, 'sources.json')));
  const ids = manifest.sources.map((s) => s.id);
  assert.ok(!ids.includes('open_meteo_agriculture'), 'Open-Meteo connector removed');
  for (const id of ['fao_news_en', 'cgiar_news', 'ilri_news', 'reliefweb_kenya_agriculture']) {
    const src = manifest.sources.find((s) => s.id === id);
    assert.ok(src, `${id} present`);
    assert.strictEqual(src.public_feed_eligible, true, `${id} public-feed eligible`);
    assert.strictEqual(src.license_tier, 'metadata_only_attribution_required', `${id} metadata-only tier`);
  }
  // KALRO was enabled only after live endpoint verification (2026-12-19)
  // with the same headline+summary+attribution tier as the other official
  // research publishers; KAMIS remains disabled while its reuse terms are
  // unconfirmed.
  const kalro = manifest.sources.find((s) => s.id === 'kalro_official_feed');
  assert.strictEqual(kalro.public_feed_eligible, true, 'kalro eligible after live verification');
  assert.strictEqual(kalro.endpoint_status, 'verified_live', 'kalro endpoint verified live');
  assert.strictEqual(kalro.verification.method, 'live_fetch', 'kalro verification evidence recorded');
  const kamis = manifest.sources.find((s) => s.id === 'kamis_market_bulletins');
  assert.strictEqual(kamis.public_feed_eligible, false, 'kamis stays disabled pending terms');
  const fetchSrc = readRepo(path.join(pipeline, 'fetch_sources.py'));
  assert.ok(!fetchSrc.includes('def fetch_open_meteo('), 'fetch_open_meteo removed');
  assert.ok(!fetchSrc.includes('def parse_open_meteo_daily('), 'parse_open_meteo_daily removed');
  assert.ok(!fetchSrc.includes('"open_meteo_daily"'), 'FETCHERS entry removed');
  const curateSrc = readRepo(path.join(pipeline, 'curate_and_dedupe.py'));
  assert.ok(!curateSrc.includes('open_meteo_daily'), 'curator freshness hack removed');
  assert.ok(curateSrc.includes('DEFAULT_SOURCE_INDEX'), 'canonical-URL sidecar writer present');
  assert.ok(!fs.existsSync(path.join(pipeline, 'generate_main.py')), 'generate_main.py deleted');
  assert.ok(!fs.existsSync(path.join(pipeline, 'generate_posts.py')), 'generate_posts.py deleted');
});

test('feed: Me tab routes to the database feed and farmer posts merge into All', () => {
  const feed = read('api/community/feed.php');
  assert.ok(feed.includes("|| $requestedTab === 'me'"), 'Me tab uses the database feed');
  assert.ok(feed.includes("if ($tab === 'me'"), 'Me dispatcher branch exists');
  assert.ok(feed.includes('vayuma_cm_feed_normalize_db_post($dbPost)'), 'farmer posts merge into the artifact lane');
  assert.ok(feed.includes('community feed database merge skipped'), 'merge failures degrade, never fail the feed');
  assert.ok(feed.includes('hidden-post filter skipped'), 'hidden-post filter failures degrade');
  assert.ok(feed.includes("'author' => $authorOut"), 'author passthrough for bylines and badges');
  const lib = read('lib/community/Feed.php');
  assert.ok(lib.includes('function vayuma_cm_feed_normalize_db_post('), 'normalizer exists');
  assert.ok(lib.includes('function vayuma_cf_recent'), 'recent query exists');
  assert.ok(lib.includes('?int $authorId = null'), 'own-posts filter parameter exists');
  assert.ok(lib.includes('COALESCE(pv.vote, v.vote, 0) AS my_vote'), 'vote state unifies legacy + decoupled tables');
  assert.ok(lib.includes('COALESCE(m.score, p.score, 0) AS score'), 'live metrics preferred over stale denormalized counters');
});

test('post objects carry a deterministic hex post_key for vote/bookmark/hide/report', () => {
  const core = read('lib/community/core.php');
  assert.ok(core.includes("post_key' => sprintf('%016x', (int)$row['id'])"), 'hex16 post_key on every DB post object');
  const vote = read('api/community/vote.php');
  assert.ok(vote.includes('strlen($postKey) === 16'), 'vote validates farmer keys against the live post');
  assert.ok(vote.includes('CAST(CONV(?, 16, 10) AS UNSIGNED)'), 'vote resolves the key with an indexed conversion');
  const comments = read('api/community/comments.php');
  assert.ok(comments.includes('strlen($postKey) === 16'), 'comment validates farmer keys against the live post');
  const bookmark = read('api/community/bookmark.php');
  assert.ok(bookmark.includes('Mirror the save into the legacy id-keyed table'), 'saves mirror for every existing reader');
});

test('hide and report accept post_key for artifact-backed external posts', () => {
  const hide = read('api/community/hide_post.php');
  assert.ok(hide.includes("strlen($postKey) === 64"), 'external hides key on post_key');
  assert.ok(hide.includes('community_hidden_posts (profile_id, post_key)'), 'post_key hide insert');
  const report = read('api/community/report.php');
  assert.ok(report.includes('$artifactPostKey'), 'external reports key on post_key');
  assert.ok(report.includes('reason, note, post_key)'), 'report insert carries post_key');
  const migration = read('database/migrations/023_community_artifact_post_keys.sql');
  assert.ok(migration.includes('information_schema.COLUMNS'), 'guarded additive column adds');
  assert.ok(migration.includes('uq_once_post_key'), 'report uniqueness widened with the key');
  const setup = read('lib/setup_databases.php');
  assert.ok(setup.includes("database/migrations/020_community_social_decoupled.sql"), '020 in setup list');
  assert.ok(setup.includes("database/migrations/022_community_feed_algorithm.sql"), '022 in setup list');
  assert.ok(setup.includes("database/migrations/023_community_artifact_post_keys.sql"), '023 in setup list');
  assert.ok(setup.includes("database/migrations/phase7_admin_verification.sql"), 'verification audit trail in setup list');
});

test('client: external bylines, Me pill, attribution truth, post_key actions', () => {
  const js = read('assets/js/community.js');
  assert.ok(js.includes('post.author.is_external = true;'), 'external cards marked external');
  assert.ok(js.includes('post.author.is_official = !!post.author.is_official;'), 'server author authority preserved');
  assert.ok(js.includes("addPill(t('me'), state.tab === 'me'"), 'Me tab pill exists');
  assert.ok(js.includes("if (!post || !post.source_id) return '';"), 'attribution only for real connector sources');
  assert.ok(js.includes('license_metadata'), 'readable licence labels');
  assert.ok(js.includes("post_key: post.post_key || '', post_id: post.id, hide: true"), 'hide sends post_key');
  assert.ok(js.includes("post_key: post.post_key || '', reason: r"), 'report sends post_key');
  assert.ok(js.includes('/^[a-f0-9]{32,64}$/'), 'boot gate only accepts artifact-shaped pages');
  assert.ok(!js.includes('post.author.is_official = true;\n  post.circle'), 'official badge never forced for provided authors');
});

test('health: check=community reports feed schema and packaged artifact readiness', () => {
  const health = read('health.php');
  assert.ok(health.includes("if ($check === 'community')"), 'community readiness check exists');
  assert.ok(health.includes('artifact_ready'), 'artifact readiness reported');
  assert.ok(health.includes('stakeholder_verification_logs'), 'verification audit table probed');
  const guard = read('includes/schema_guard.php');
  assert.ok(guard.includes("'phase7_admin_verification.sql'"), 'phase7 in schema requirements');
  assert.ok(guard.includes("'020_community_social_decoupled.sql'"), '020 in schema requirements');
});
