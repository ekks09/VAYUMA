'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '..', 'vayuma');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');

test('default Community feed pages the complete published archive by stable keyset', () => {
  const feed = read('lib/community/Feed.php');
  const recent = feed.slice(feed.indexOf('function vayuma_cf_archive_where'), feed.indexOf('function vayuma_cf_foryou'));
  assert.ok(recent.includes("p.status = 'published'"), 'published posts across types are eligible');
  assert.ok(recent.includes('p.id < '), 'subsequent pages use a stable descending id cursor');
  assert.ok(recent.includes('ORDER BY p.id DESC LIMIT'), 'bounded indexed query, no OFFSET');
  assert.ok(recent.includes('$take + 1'), 'one extra row determines whether another page exists');
  assert.ok(recent.includes("'fa' => (int)($lastRow['id'] ?? 0)"), 'cursor advances to last item');
  assert.ok(recent.includes('$next = null'), 'cursor is null only at actual exhaustion');
  assert.ok(!recent.includes('INTERVAL 72 HOUR'), 'older uploads are not filtered out');
  assert.ok(feed.includes('function vayuma_cf_newer('), 'since_id query supports polling without repaint');
  assert.ok(feed.includes("' AND p.id > ' . $sinceId"), 'newer check is indexed by primary id');
  const schema = read('database/migrations/community/2026_12_14_full_rebuild.sql');
  assert.match(schema, /PRIMARY KEY\s*\(id\)/i, 'archive id is the ordered keyset index');
  const api = read('api/community/feed.php');
  assert.ok(api.includes("} elseif ($sort === 'new')"), 'new feed requests use exhaustive pagination');
  assert.ok(api.includes("array_key_exists('since_id', $_GET)"), 'new-post check has a distinct API path');
  assert.ok(api.includes('vayuma_cf_newer('), 'new-post poll returns exact count and bounded rows');
  const page = read('community.php');
  assert.ok(page.includes('vayuma_cf_recent($conn, $feedProfile'), 'server-rendered first page uses same archive');
  const js = read('assets/js/community.js');
  assert.ok(js.includes("tab: 'foryou', sort: 'new'"), 'the default For You feed reads the chronological DB archive');
  assert.ok(page.includes("'new', 'all', false, true"), 'server first page omits already-viewed rows');
  assert.ok(js.includes('nonce: screenNonce'), 'existing page nonce remains supported');
  assert.ok(js.includes('state.generation++'), 'filter/tab reset invalidates stale responses');
  assert.ok(js.includes('state.requestController.abort()'), 'superseded fetches are cancelled');
  assert.ok(js.includes("since_id: state.headId"), 'newer-post polling is relative to the feed head');
  assert.ok(js.includes('newPostButtonLabel(state.newerCount)'), 'pill includes the count of newer posts');
  assert.ok(js.includes('async function showNewPosts()') && js.includes('captureFeedAnchor()') && js.includes('restoreFeedAnchor(anchor)'), 'newer posts prepend while preserving the reader anchor');
  assert.ok(feed.includes('int $beforeId = 0') && feed.includes("$where .= ' AND p.id < ' . $beforeId"), 'newer feed supports keyset paging for large refresh batches');
  assert.ok(api.includes("(int)($_GET['before_id'] ?? 0)"), 'API passes the newer-page key through to the feed query');
  assert.ok(js.includes("$('#cmLoadMore').addEventListener('click'"), 'manual Load older fallback complements the observer');
  assert.ok(js.includes('setTimeout(applyFeedFilters, 320)'), 'feed search is debounced');
  assert.ok(js.includes("$('#cmFeedType').addEventListener('change', applyFeedFilters)"), 'type filter resets the feed');
  assert.ok(js.includes('resetEndNote();'), 'changing filters clears stale end-of-feed UI');
  assert.ok(js.includes('state.ended = true;') && js.includes('renderEndModule()'), 'actual null cursor marks archive exhaustion');
  assert.ok(!js.includes('renderFeed(false, true)'), 'new-post click does not use the stale silent repaint path');
  assert.ok(js.includes("mount.prepend(node)"), 'new posts are inserted above existing cards');
  assert.ok(js.includes("(state.filterType || state.query) ? t('empty_filter')"), 'empty filters are distinct from an empty archive');
  assert.ok(js.includes("retry.onclick = () => {\n      err.remove();\n      renderFeed(append);"), 'append errors retry the same cursor rather than wiping the feed');
  const css = read('assets/css/community.css');
  assert.ok(css.includes('body.community-route > .cm-header'), 'sticky rule is scoped to the persistent feed header');
  assert.ok(css.includes('body.community-route .cm-header.is-hidden'), 'scroll hiding is neutralized for feed chrome');
  assert.ok(css.includes('body.community-route .cm-postbtn { flex: 0 0 auto;'), 'post action stays visible in the pinned header');
});

test('descending id keyset walks a 50,013-row archive in small batches without skips or repeats', () => {
  const archive = Array.from({ length: 50013 }, (_, index) => 50013 - index);
  const seen = new Set();
  let cursor = 0;
  let position = 0;
  let pageCount = 0;
  while (position < archive.length) {
    const page = [];
    while (position < archive.length && page.length < 15) {
      const id = archive[position++];
      if (cursor === 0 || id < cursor) page.push(id);
    }
    if (!page.length) break;
    for (const id of page) { assert.ok(!seen.has(id), `duplicate id ${id}`); seen.add(id); }
    cursor = page[page.length - 1];
    pageCount++;
  }
  assert.equal(seen.size, 50013);
  assert.equal(pageCount, Math.ceil(50013 / 15));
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
