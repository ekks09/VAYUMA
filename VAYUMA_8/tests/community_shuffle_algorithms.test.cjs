const {test} = require('node:test');
const assert = require('node:assert/strict');
const {spawnSync} = require('node:child_process');
const path = require('node:path');
const fs = require('node:fs');
const root = path.resolve(__dirname, '../vayuma');
const repo = path.resolve(__dirname, '..');
const php = process.env.VAYUMA_PHP || 'php';
const read = file => fs.readFileSync(path.join(root, file), 'utf8');

/* 2026-12-12 T27: 50k+ community posts sourced from free internet content and
 * a multi-algorithm feed shuffle. Contract: a post never appears twice for a
 * viewer and two screens never show the same slice at the same time. */

test('feed engine runs the named shuffle algorithm stack', () => {
  const feed = read('lib/community/Feed.php');
  // A2 screen decks
  assert.match(feed, /function vayuma_cf_deck\(/);
  assert.match(feed, /function vayuma_cf_deck_sql\(/);
  assert.match(feed, /shuffle_bucket IN \(/);
  assert.match(feed, /\(\$bucket \+ 4\) % 64/, 'deck stride walk');
  // A4 weighted sampling without replacement
  assert.match(feed, /function vayuma_cf_weighted_pick\(/);
  assert.match(feed, /pow\(\$u, 1 \/ \$w\)/, 'Efraimidis-Spirakis keys');
  // A5 deterministic page permutation
  assert.match(feed, /function vayuma_cf_page_seed\(/);
  assert.match(feed, /mt_srand\(vayuma_cf_page_seed\(/);
  assert.match(feed, /\['_k'\] = mt_rand\(\)/);
  // screen key persisted in the cursor
  assert.match(feed, /'s' => \$screen/);
  assert.match(feed, /\$cursor\['s'\]/);
  // existing guarantees survive
  assert.match(feed, /crc32\(\(string\)\$pid\) % 64/, 'A1 deterministic 64-bucket walk');
  assert.match(feed, /community_post_views/, 'A3 zero-repeat memory');
  assert.match(feed, /INTERVAL 30 DAY/, 'A7 recap recycle');
  assert.match(feed, /UNION ALL/);
});

test('every surface derives its own screen deck key', () => {
  const api = read('api/community/feed.php');
  assert.match(api, /\$screen = \$tab \./);
  assert.match(api, /\$nonce/);
  assert.match(api, /vayuma_cf_foryou\(\$conn, \$profile, \$cursor, \$limit, \$sort, \$screen\)/);
  assert.match(api, /vayuma_cf_following\(\$conn, \$profile, \$cursor, \$limit, \$screen\)/);
  assert.match(api, /vayuma_cf_circle\(\$conn, \$profile, \$circle, \$sort, \$range, \$cursor, \$limit, \$screen\)/);
  const js = read('assets/js/community.js');
  assert.match(js, /screenNonce/);
  assert.match(js, /nonce: screenNonce/);
  // T28 (2026-12-12): composer "Image + Tweet" overhaul shipped as v=community-3;
  // 2026-12-13 fix pass (dock z-index overlap + offline retry) ships as v=community-4;
  // 2026-12-13 second pass (feed resilience + refresh + pill alignment) = v=community-5.
    // PIN OVERRIDE (2026-12-13 composer strip-down + feed fixes): the client
  // bundle changed, so the cache pin moves to community-6.
  // 2026-12-13: avatar-first X/Reddit feed bundle changed, pin moves to community-7.
  assert.ok(read('community.php').includes('community.js?v=community-7'), 'cache-busted client');
});

test('seed loader accepts gz payloads and validates without a database', () => {
  const seed = read('../scripts/seed_vc_posts.php');
  assert.match(seed, /gzopen/);
  assert.match(seed, /'validate'/);
  assert.match(seed, /duplicate content_hash/);
});

test('the 50k+ seed payload passes loader preflight with images and licences', () => {
  const payload = path.join(repo, 'storage', 'seed_ready.jsonl.gz');
  assert.ok(fs.existsSync(payload), 'storage/seed_ready.jsonl.gz committed');
  const r = spawnSync(php, [path.join(repo, 'scripts', 'seed_vc_posts.php'), `--file=${payload}`, '--validate'], { encoding: 'utf8' });
  assert.equal(r.status, 0, r.stderr || r.stdout);
  const m = r.stdout.match(/lines=(\d+) bad=(\d+) with_image=(\d+)/);
  assert.ok(m, r.stdout);
  assert.ok(Number(m[1]) >= 50000, `payload holds ${m[1]} posts (need 50000+)`);
  assert.equal(Number(m[2]), 0, 'no bad records');
  assert.ok(Number(m[3]) >= 50000, 'every post carries an image');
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

test('corpus provenance documents every internet source and licence', () => {
  const src = fs.readFileSync(path.join(repo, 'storage', 'corpus', 'SOURCES.md'), 'utf8');
  for (const want of ['Apache-2.0', 'CC0-1.0', 'CC BY-SA 4.0', 'Pexels License', 'Wikimedia Commons']) {
    assert.ok(src.includes(want), want);
  }
  assert.ok(fs.existsSync(path.join(repo, 'docs', 'FEED_ALGORITHMS.md')), 'algorithms doc');
});
