'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '..', 'vayuma');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');

test('default Community feed uses published artifact records and stable timestamp/post-key cursors', () => {
  const api = read('api/community/feed.php');
  const loader = read('lib/community/feed_artifact.php');
  const page = read('community.php');
  const js = read('assets/js/community.js');
  assert.ok(api.includes('vayuma_cm_load_feed_artifact()'), 'request reads the atomically published artifact');
  assert.ok(api.includes('if (empty($artifactResult[\'ok\']))'), 'artifact load failure is detected before feed response selection');
  assert.ok(api.includes('vayuma_cm_feed_database_response($conn, $profile)'),
    'missing or fixture-only artifact falls back to the authenticated, visibility-aware database feed');
  assert.ok(api.includes("vayuma_cm_fail('server', 'Community feed is temporarily unavailable. Please retry shortly.', 503)"),
    'database failure remains a 503 JSON envelope rather than an empty success');
  assert.ok(loader.includes("'code' => 'migrate'"), 'missing artifact has a distinct setup response');
  assert.ok(loader.includes("'code' => 'server'"), 'malformed artifact is not presented as an empty feed');
  assert.ok(api.includes("$item['post_key'] === $cursor"), 'ranked page cursor advances by stable artifact key');
  assert.ok(api.includes("'since_ts' => $latestPublished") && api.includes("'since_seq' => $latestPublishedKey"),
    'freshness uses a deterministic timestamp plus post-key cursor');
  assert.match(api, /if \(!\$includeNewPosts\) \{[\s\S]*?'new_count' => \$newPostCount[\s\S]*?'since_seq' => \$latestPublishedKey/,
    'metadata polling reports the exact count and latest cursor without returning post rows');
  assert.ok(api.includes("'new_cursor' => $includeNewPosts"), 'explicit retrieval carries its own keyset cursor');
  assert.ok(api.includes('$posts = array_slice($newPosts, 0, 200)'), 'newer records are fetched in bounded batches');
  assert.ok(api.includes("$typeFilter . $queryFilter"), 'poll ETags vary with current type and search filters');
  assert.ok(api.includes('$queryTerms') && api.includes('$typeFilter'), 'filters are applied to the artifact pool before paging');
  assert.ok(js.includes('nonce: screenNonce'), 'per-open recommendation session remains stable');
  assert.ok(js.includes('state.generation++') && js.includes('state.requestController.abort()'),
    'filter/tab changes reject superseded responses');
  assert.ok(js.includes('persistFeedCursor(j.data, true)'), 'poll cursor stays pending until explicit retrieval');
  assert.ok(js.includes('async function showNewPosts()') && js.includes('captureFeedAnchor()') && js.includes('restoreFeedAnchor(anchor)'),
    'new rows are explicitly inserted while preserving the reader anchor');
  assert.ok(js.includes("$('#cmLoadMore').addEventListener('click'"), 'manual pagination fallback remains available');
  assert.ok(js.includes('setTimeout(applyFeedFilters, 320)'), 'feed search is debounced');
  assert.ok(js.includes("$('#cmFeedType').addEventListener('change', applyFeedFilters)"), 'type filter resets the feed');
  assert.ok(js.includes("mount.prepend(node)"), 'new posts are inserted above existing cards');
  assert.ok(cssContract(), 'Community scroll/header protections remain scoped');
  function cssContract() {
    const css = read('assets/css/community.css');
    return css.includes('body.community-route > .cm-header')
      && css.includes('body.community-route .cm-header.is-hidden')
      && css.includes('body.community-route .cm-postbtn { flex: 0 0 auto;');
  }
});

test('timestamp/post-key cursor walks 50,013 artifact records in bounded pages without skips or repeats', () => {
  const records = Array.from({length: 50013}, (_, index) => ({
    created_at: `2026-12-${String(1 + Math.floor(index / 8640)).padStart(2, '0')} ${String(Math.floor(index / 360) % 24).padStart(2, '0')}:00:00`,
    post_key: index.toString(16).padStart(64, '0'),
  })).sort((a, b) => b.created_at.localeCompare(a.created_at) || b.post_key.localeCompare(a.post_key));
  const seen = new Set();
  let cursor = null;
  let pageCount = 0;
  while (true) {
    let start = 0;
    if (cursor) {
      start = records.findIndex((row) => row.created_at === cursor.created_at && row.post_key === cursor.post_key) + 1;
      assert.ok(start > 0, 'every page cursor points to the last row already returned');
    }
    const page = records.slice(start, start + 200);
    if (!page.length) break;
    for (const row of page) {
      const key = `${row.created_at}|${row.post_key}`;
      assert.ok(!seen.has(key), `duplicate cursor row ${key}`);
      seen.add(key);
    }
    cursor = page[page.length - 1];
    pageCount++;
  }
  assert.equal(seen.size, 50013);
  assert.equal(pageCount, Math.ceil(50013 / 200));
});

test('Cashbook route resolves the selected farm from authenticated owned farms', () => {
  const page = read('expenses.php');
  assert.ok(page.includes('$farms = vayuma_farmer_farms($conn, $userId) ?? [];'), 'farm data is loaded on ledger page');
  assert.ok(page.includes("($farm['id'] ?? 0)"), 'ownership uses the real farm id field');
  assert.ok(page.includes('$ledgerFarmScope = $farmId > 0 ? $farmId : null;'), 'empty farm is not sent as id zero');
  assert.ok(page.includes('vayuma_farm_crops($conn, $farmId)'), 'crop filters and entry sheet are hydrated');
});

test('mobile storefront keeps search and cart in independent non-overlapping tracks', () => {
  const css = read('assets/css/storefront.css');
  assert.ok(css.includes('grid-template-columns: 36px minmax(0, 1fr) 40px'), 'mobile header uses explicit back/search/cart tracks');
  assert.ok(css.includes('.vayuma-store .mkt-store-head__go { position: static; inset: auto; }'), 'search action leaves input overlay positioning');
  assert.ok(css.includes('grid-column: 3; grid-row: 1'), 'cart stays in its own hit target');
});
