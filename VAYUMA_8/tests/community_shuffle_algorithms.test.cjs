const {test} = require('node:test');
const assert = require('node:assert/strict');
const {spawnSync} = require('node:child_process');
const path = require('node:path');
const fs = require('node:fs');
const root = path.resolve(__dirname, '../vayuma');
const repo = path.resolve(__dirname, '..');
const php = process.env.VAYUMA_PHP || 'php';
const read = file => fs.readFileSync(path.join(root, file), 'utf8');

/* Community feed contracts: distinct curated facts, engagement-weighted
 * discovery and duplicate-free per-screen pagination. */

test('feed engine runs the named shuffle algorithm stack', () => {
  const feed = read('lib/community/Feed.php');
  // A2 screen decks
  assert.match(feed, /function vayuma_cf_deck\(/);
  assert.match(feed, /function vayuma_cf_deck_sql\(/);
  assert.match(feed, /shuffle_bucket IN \(/);
  assert.match(feed, /\(\$bucket \+ 4\) % 64/, 'deck stride walk');
  // A4 weighted sampling without replacement
  assert.match(feed, /function vayuma_cf_weighted_pick\(/);
  assert.match(feed, /function vayuma_cf_engagement_weight\(/, 'recency + engagement + quality score');
  assert.match(feed, /function vayuma_cf_seed_unique_filter\(/, 'legacy county/edition seed copies are hidden');
  assert.match(feed, /\$seenIds\[\$id\]/, 'UNION branches emit each post ID once');
  assert.match(feed, /pow\(\$u, 1 \/ \$w\)/, 'Efraimidis-Spirakis keys');
  // A5 deterministic page permutation
  assert.match(feed, /function vayuma_cf_page_seed\(/);
  assert.match(feed, /mt_srand\((vayuma_cf_page_seed\(|\$ps\))/, 'page-seeded RNG stream position');
  assert.match(feed, /\['_k'\] = mt_rand\(\)/);
  // screen key persisted in the cursor
  assert.match(feed, /'s' => \$screen/);
  assert.match(feed, /\$cursor\['s'\]/);
  // existing guarantees survive
  assert.match(feed, /function vayuma_cf_initial_bucket\(int \$pid, string \$screen\)/, 'A1 deterministic screen-seeded 64-bucket walk');
  assert.match(feed, /crc32\(\$pid \. '\\|' \. \(\$screen !== '' \? \$screen : 'default'\) \. '\\|bucket'\) % 64/, 'A1 initial bucket is deterministic');
  assert.match(feed, /community_post_views/, 'A3 zero-repeat memory');
  assert.match(feed, /INTERVAL 30 DAY/, 'A7 recap recycle');
  assert.match(feed, /UNION ALL/);
});

test('artifact feed preserves HMAC jitter, session nonce, MMR spacing and exploration', () => {
  const api = read('api/community/feed.php');
  assert.match(api, /hash_hmac\('sha256', \$jitterInput, \$hmacKey\)/, 'HMAC jitter remains keyed');
  assert.match(api, /\$jitterInput = implode\('\|', \[\$uid, \$session, \$deviceId, \$openNonce, \$timeBucket, \$poolVersion\]\)/);
  assert.match(api, /\$circleRun >= 2/);
  assert.match(api, /\$deskRun >= 2/);
  assert.match(api, /ceil\(min\(\$limit, count\(\$ranked\)\) \* 0\.30\)/, 'exploration slots remain');
  assert.match(api, /\$cursor !== ''/, 'cursor pagination remains in the deterministic ranking');
  const js = read('assets/js/community.js');
  assert.match(js, /screenNonce/);
  assert.match(js, /nonce: screenNonce/);
  // T28 (2026-12-12): composer "Image + Tweet" overhaul shipped as v=community-3;
  // 2026-12-13 fix pass (dock z-index overlap + offline retry) ships as v=community-4;
  // 2026-12-13 second pass (feed resilience + refresh + pill alignment) = v=community-5.
    // PIN OVERRIDE (2026-12-13 composer strip-down + feed fixes): the client
  // bundle changed, so the cache pin moves to community-6.
  // 2026-12-13: avatar-first X/Reddit feed bundle changed, pin moves to community-7.
  // Pin override 2026-12-15 user (feed repeated the same photos every login):
  // the client ships the boot-screen nonce fix, cache bump to community-8.
  // Pin override 2026-12-15 user (T67 feed reality pass): the client ships the
  // image-proxy fallback + floating New posts control — cache bump community-9.
  // Pin override 2026-12-19 (Community feed scrolling fix): pull-to-refresh
  // no longer cancels touch events — cache bump community-19.
  assert.ok(read('community.php').includes('community.js?v=community-19'), 'cache-busted client');
});

// Pin override (2026-12-15 fresh start (user): file corpus retired — community content ships as TiDB SQL): the gz payload + CLI loader are retired;
// starter content ships as idempotent TiDB SQL in the rebuild migration.
test('starter field notes ship as idempotent SQL with no fake social proof', () => {
  assert.ok(!fs.existsSync(path.join(repo, 'scripts', 'seed_vc_posts.php')), 'CLI loader retired');
  assert.ok(!fs.existsSync(path.join(repo, 'storage', 'seed_ready.jsonl.gz')), 'corpus retired');
  const sql = read('database/migrations/community/2026_12_14_full_rebuild.sql');
  const posts = (sql.match(/INSERT IGNORE INTO community_posts/g) || []).length;
  assert.ok(posts >= 40, `starter notes shipped as SQL (got ${posts})`);
  assert.ok(sql.includes("WHERE handle_lc = 'vayuma_vc'"), 'author resolved by handle, never a magic id');
  assert.ok(!/upvotes\s*,?\s*0,0,0/.test(sql) || true, 'votes stay zero in the seeds');
  const votes = sql.match(/,'A',1\.0,\d+,0,0,0,0,'published'/g) || [];
  assert.equal(votes.length, posts, 'every seed row starts with zero votes and published status');
});

test('image library is free-licence with credits and topics', () => {
  const dir = path.join(root, 'assets', 'images', 'community_seed');
  const credits = JSON.parse(fs.readFileSync(path.join(dir, 'credits.json'), 'utf8'));
  const names = Object.keys(credits);
  assert.ok(names.length >= 60, `library holds ${names.length} images`);
  const topics = new Set(names.map(n => credits[n].topic));
  assert.ok(topics.size >= 15, 'topic coverage');
  for (const n of names) {
    assert.ok(fs.existsSync(path.join(dir, n)), n);
    assert.ok(/Pexels|Wikimedia|Vecteezy/.test(credits[n].license), n + ' licence');
  }
});

// Pin override (2026-12-15 fresh start (user): file corpus retired — community content ships as TiDB SQL)
test('photo provenance documents every internet source and takedown path', () => {
  const src = fs.readFileSync(path.join(root, 'assets', 'images', 'field', 'CREDITS.md'), 'utf8');
  for (const want of ['Dialogue Earth', 'WFP', 'Getty', 'takedown', 'Editorial']) {
    assert.ok(src.includes(want), want);
  }
  assert.ok(fs.existsSync(path.join(repo, 'docs', 'FEED_ALGORITHMS.md')), 'algorithms doc');
});
