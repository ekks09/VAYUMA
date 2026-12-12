// Pin rewrite 2026-12-12: the user ordered the community rebuilt from scratch —
// "drop existing design and create a new Community (Social) Feed first service
// with multiple feed managing algorithms" (docs/COMMUNITY_SPEC.md). The old
// screen pins in this file are retired; these gates pin the new service.
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.resolve(__dirname, '..');
function read(p) { return fs.readFileSync(path.join(ROOT, p), 'utf8'); }

test('feed engine: multiple feed-managing algorithms (spec §7)', () => {
  const feed = read('vayuma/lib/community/Feed.php');
  for (const fn of ['vayuma_cf_foryou', 'vayuma_cf_following', 'vayuma_cf_circle', 'vayuma_cf_recycle', 'vayuma_cf_allocate', 'vayuma_cf_union_fetch']) {
    assert.ok(feed.includes('function ' + fn), fn);
  }
  assert.ok(feed.includes("crc32((string)$pid) % 64"), 'deterministic 64-bucket walk');
  assert.ok(feed.includes('community_post_views'), 'zero-repeat NOT EXISTS filter');
  assert.ok(!feed.includes('ORDER BY RAND()'), 'no random sorts');
  assert.ok(feed.includes('UNION ALL'), 'one-statement hydration fetch');
  assert.ok(feed.includes('INTERVAL 72 HOUR'), 'fresh farmer posts first');
  assert.ok(feed.includes('INTERVAL 30 DAY'), 'recap recycle window');
  assert.ok(feed.includes('quality_score >= 0.85'), 'discovery slot');
});

test('feed engine: display_time never fabricates ages (spec §0.6)', () => {
  const core = read('vayuma/lib/community/core.php');
  assert.ok(core.includes("return 'Field Guide'"), 'seeded guides show Field Guide');
  assert.ok(core.includes("return 'Alert'"), 'alerts show Alert');
  assert.ok(core.includes("return 'Prices'"), 'market cards show Prices');
  assert.ok(core.includes('function vayuma_cm_post_object'), 'canonical Post object');
});
