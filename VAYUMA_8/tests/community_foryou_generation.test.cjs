// STATIC CONTRACT (source text, not a browser run): the client feed-seed rules that pair with
// vayuma_fy_handle on the server. Behavioural coverage of the merge is in
// vayuma/tests/community_foryou_merge_tests.php (deterministic, no database).
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const js = fs.readFileSync(path.join(__dirname, '..', 'vayuma', 'assets', 'js', 'community.js'), 'utf8');

test('a deliberate refresh rotates the feed seed and never resets the cursor or loaded cards', () => {
  const start = js.indexOf('async function refreshFeedManually()');
  const end = js.indexOf('\n}\n', start);
  const body = js.slice(start, end);
  assert.ok(start >= 0, 'refreshFeedManually exists');
  assert.ok(body.includes('state.feedSeed = newFeedSeed()'), 'refresh rotates the feed seed');
  assert.ok(!/state\.cursor\s*=/.test(body), 'refresh does not reset the pagination cursor');
  assert.ok(!/mount\.textContent\s*=/.test(body), 'refresh does not clear loaded cards');
});

test('each walk keeps its own seed: paging reuses walkSeed, only a fresh load takes the current seed', () => {
  assert.ok(js.includes('if (!append || !state.walkSeed) state.walkSeed = currentFeedSeed();'), 'walk seed rule');
  assert.ok(js.includes("(plan.lane === 'legacy' && state.tab === 'foryou') ? { generation: state.walkSeed } : {}"),
    'generation is sent only on the For You default lane');
});

test('the stale-response counter is not confused with the feed seed', () => {
  assert.ok(js.includes('generation: 0, requestController: null'), 'state.generation remains the request counter');
  assert.ok(!js.includes('state.generation = newFeedSeed'), 'seed is never written to the request counter');
});
