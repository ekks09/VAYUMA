'use strict';
// 2026-12-13 (user: community "says offline, it loads like one post per page,
// overlaps with the posting UI, then crashes"). Pins the four fixes:
//  1. Crash-proof painting: one malformed post (missing author/circle) is
//     SKIPPED — it must never throw inside the paint loop again.
//  2. Honest offline: the strip/error text triggers on a FAILED request —
//     never on navigator.onLine alone (proxied webviews report it falsely).
//  3. Page yield: feed pages TOP UP to the limit from the published pool.
//  4. Layout: the feed reserves the TRUE floating-dock height (posting bar
//     no longer overlaps the last card), and search rows carry a kind tag.
const fs = require('fs');
const path = require('path');
const assert = require('assert');

const root = path.join(__dirname, '..', 'vayuma');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');

const js = read('assets/js/community.js');
assert.ok(js.includes('function safeCard(post)'), 'safeCard helper');
assert.ok(js.includes('const node = safeCard(post);'), 'paint loop uses safeCard');
assert.ok(js.includes('const node = safeCard(item);'), 'search loop uses safeCard');
assert.ok(js.includes('const fresh = j && j.ok && j.data ? safeCard(j.data.post) : null;'), 'create prepend guarded');
assert.ok(js.includes('if (!post || (post.id == null && post.post_key == null)) return null;'), 'malformed rows are rejected while valid artifact post_key records are accepted');
assert.ok(js.includes('if (post.id == null && post.post_key) post.id = post.post_key;'), 'decoupled artifact keys normalize to the client card identity');
// 2026-12-19: normalization still fills missing authors, but external source
// cards keep a source byline (never an invented official VAYUMA identity),
// and server-provided authors keep their authoritative official flag.
assert.ok(js.includes("post.author.handle = 'vayuma_desk';"), 'missing author metadata is safely normalized using the artifact desk identity');
assert.ok(js.includes('post.author.is_official = !!post.author.is_official;'), 'server-provided author authority is preserved');
assert.ok(js.includes('post.author.is_external = true;'), 'external source cards are marked as external');
assert.ok(js.includes("post.circle.name = post.circle.name || t('community');"), 'missing circle metadata is safely normalized');
assert.ok(js.includes("const offline = j && j.error && j.error.code === 'offline';"), 'offline = factual fetch failure');
assert.ok(!js.includes("if (!navigator.onLine) $('#cmOffline').hidden = false;"), 'no boot-time offline from navigator');
assert.ok(js.includes("if (off) off.hidden = false;"), 'failed request shows the strip');
assert.ok(js.includes('Connection problem'), 'offline copy is connection language');

const feed = read('lib/community/Feed.php');
assert.ok(feed.includes('function vayuma_cf_topup('), 'page top-up');
assert.ok(feed.includes('if (count($posts) < $limit)'), 'foryou tops up partial pages');
assert.ok(!feed.includes('ORDER BY RAND()'), 'no random sorts');

const search = read('api/community/search.php');
assert.ok(search.includes("'kind' => $type === 'people' ? 'people' : 'circle'"), 'raw rows are kind-tagged');

const create = read('api/community/create_post.php');
assert.ok(create.includes("vayuma_cm_post_object($row, $names, $accents) : null"), 'no fabricated post object');

const css = read('assets/css/community.css');
assert.ok(css.includes('var(--dock-height, 66px) + var(--dock-gap, 14px) + var(--safe-b) + 28px'), 'feed clears the dock');

// 2026-12-13 algorithm-audit fixes stay in place (see community_feed_algo.test.cjs)
assert.ok(feed.includes('function vayuma_cf_cursor_step('), 'pure walk-step helper exists');
assert.ok(feed.includes('$out[$keys[$i % count($keys)]]++;'), 'allocate overflow pass keeps slots assigned');
assert.ok(feed.includes("$out[] = $vals[$s['i']];"), 'weighted_pick indexes reindexed values');
assert.ok(feed.includes('$selectedIdsBySlug[$slug] ?? []'), 'cursor-out advances via step helper');

console.log('community_resilience: OK');
