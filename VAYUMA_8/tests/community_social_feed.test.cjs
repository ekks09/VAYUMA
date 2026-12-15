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

test('T67 feed reality pass (2026-12-15 user): photo never lost, endless feed, floating New posts', () => {
  const proxy = read('vayuma/community_image.php');
  assert.ok(proxy.includes('uploads/u/\\d{4}/\\d{2}/[a-f0-9]{40}'), 'strict upload whitelist (no traversal)');
  assert.ok(proxy.includes('readfile'), 'streams the photo');

  const js = read('vayuma/assets/js/community.js');
  assert.ok(js.includes('community_image.php?f='), 'image loads fall back to the PHP endpoint');
  assert.ok(js.includes('state.emptyStreak'), 'dupe-only pages keep the walk going');
  assert.ok(js.includes('cm-newposts'), 'floating New posts control exists');
  assert.ok(js.includes('checkForNewPosts') && js.includes('async function showNewPosts()'), 'poll and explicit pill action are separate');
  assert.ok(js.includes("since_id: state.headId"), 'poll only checks ids newer than the displayed head');
  assert.ok(js.includes('newPostButtonLabel(state.newerCount)'), 'pill reports the number of new rows');
  assert.ok(js.includes('await smoothFeedToTop();') && js.includes('mount.prepend(node)'), 'tap action brings fresh rows to the top without background repaint');
  assert.ok(js.includes("$('#cmRefreshBtn').addEventListener('click', refreshFeedManually)"), 'manual refresh action stays available');

  const create = read('vayuma/api/community/create_post.php');
  assert.ok(create.includes('keep the ORIGINAL bytes'), 'raw-bytes fallback when GD cannot decode');
  assert.ok(create.includes('Photo could not be stored'), 'unstorable photo fails loudly — no ghost post');

  const market = read('vayuma/market_connect.php');
  assert.ok(market.includes("vayuma_ms_render_grid($msFeedRows, (($current_language ?? 'en') === 'sw' ? 'sw' : 'en')"), 'listing cards follow the language toggle');
  assert.ok(market.includes("t('mkt_sell')") && market.includes("t('mkt_search_crops')"), 'top controls via t()');
  const lang = read('vayuma/includes/language.php');
  assert.strictEqual(lang.match(/'mkt_cat_cereals'\s*=>/g)?.length, 2, 'category tile labels in both dictionaries');
});

test('T66 feed behaviour fixes (2026-12-15 user): rotation, own-post visibility, no duplicated caption', () => {
  const core = read('vayuma/lib/community/core.php');
  // mark_seen sendBeacon carries its CSRF token in the JSON body — without
  // this the view memory never recorded and A3 zero-repeat replayed the
  // identical feed every login.
  assert.ok(core.includes("$jtok['csrf']"), 'csrf accepted from JSON body');

  const feed = read('vayuma/lib/community/Feed.php');
  // The zero-repeat memory must never hide a viewer's OWN posts.
  assert.ok(feed.includes("p.author_id = {$p} OR NOT EXISTS (SELECT 1 FROM community_post_views"),
    'own posts exempt from the unseen filter');
  // Your fresh post leads the F seats and stays visible while pending review.
  assert.ok(feed.includes("CASE WHEN p.author_id ="), 'own fresh posts first');
  assert.ok(feed.includes("p.status = 'pending_review' AND p.author_id ="), 'own pending posts visible to author');

  const create = read('vayuma/api/community/create_post.php');
  // Title and description are independent fields; never mutate a farmer\'s
  // description based on matching title text.
  assert.ok(create.includes('Never rewrite the farmer\'s description based on title text.'), 'title and description remain distinct');
  assert.ok(!create.includes('$bodyNorm'), 'server no longer strips title prefix');

  const page = read('vayuma/community.php');
  // Boot page runs the shuffle with a per-login screen nonce and hands it to
  // the client so page 2+ stays on the same deck.
  assert.ok(page.includes("$bootScreen = bin2hex(random_bytes(4))"), 'per-login boot screen');
  assert.ok(page.includes('vayuma_cf_recent($conn, $feedProfile, null, VAYUMA_CM_PAGE_DEFAULT)'), 'boot feed starts from the complete chronological archive');
  assert.ok(page.includes("'screenNonce' => $bootScreen"), 'screen nonce in boot payload');

  const js = read('vayuma/assets/js/community.js');
  assert.ok(js.includes('boot.screenNonce'), 'client follows the boot screen nonce');

  const prof = read('vayuma/api/community/profile.php');
  assert.ok(prof.includes('AND p.author_id = " . $viewerPid'), 'own pending posts visible on own profile');
});

test('feed engine: display_time never fabricates ages (spec §0.6)', () => {
  const core = read('vayuma/lib/community/core.php');
  assert.ok(core.includes("return 'Field Guide'"), 'seeded guides show Field Guide');
  assert.ok(core.includes("return 'Alert'"), 'alerts show Alert');
  assert.ok(core.includes("return 'Prices'"), 'market cards show Prices');
  assert.ok(core.includes('function vayuma_cm_post_object'), 'canonical Post object');
});
