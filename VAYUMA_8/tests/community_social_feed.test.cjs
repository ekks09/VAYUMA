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
  assert.ok(feed.includes('function vayuma_cf_initial_bucket(int $pid, string $screen)'), 'deterministic per-screen 64-bucket walk');
  assert.ok(feed.includes("crc32($pid . '|' . ($screen !== '' ? $screen : 'default') . '|bucket') % 64"), 'screen-seeded initial bucket');
  assert.ok(feed.includes('community_post_views'), 'zero-repeat NOT EXISTS filter');
  assert.ok(!feed.includes('ORDER BY RAND()'), 'no random sorts');
  assert.ok(feed.includes('UNION ALL'), 'one-statement hydration fetch');
  assert.ok(feed.includes('INTERVAL 72 HOUR'), 'fresh farmer posts first');
  assert.ok(feed.includes('INTERVAL 30 DAY'), 'recap recycle window');
  assert.ok(feed.includes('quality_score >= 0.85'), 'discovery slot');
});

test('T67 feed reality pass (2026-12-15 user): photo never lost, endless feed, floating New posts', () => {
  const proxy = read('vayuma/community_image.php');
  assert.ok(proxy.includes("^uploads(?:/u)?/") && proxy.includes('[a-f0-9]{40}') && proxy.includes('readfile'), 'anchored upload whitelist streams only hashed image paths');
  assert.ok(proxy.includes('readfile'), 'streams the photo');

  const js = read('vayuma/assets/js/community.js');
  assert.ok(js.includes('community_image.php?f='), 'image loads fall back to the PHP endpoint');
  assert.ok(js.includes('state.emptyStreak'), 'dupe-only pages keep the walk going');
  assert.ok(js.includes('cm-newposts'), 'floating New posts control exists');
  assert.ok(js.includes('checkForNewPosts') && js.includes('async function showNewPosts()'), 'poll and explicit pill action are separate');
  assert.ok(js.includes("since_ts: state.sinceTs || ''") && js.includes("since_seq: state.sinceSeq || ''"), 'poll checks the stable timestamp-plus-key cursor');
  assert.ok(js.includes('newPostButtonLabel(state.newerCount)'), 'pill reports the number of new rows');
  assert.ok(js.includes('captureFeedAnchor()') && js.includes('mount.prepend(node)') && js.includes('restoreFeedAnchor(anchor)'), 'new rows prepend without moving the reading position');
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
  // 2026-12-28 release: the boot page is the canonical For You page (same provider as the API),
  // not the farmer-only chronological archive. The old call is asserted absent so it cannot return.
  assert.ok(page.includes("vayuma_cm_foryou_merged_page($conn, $feedProfile, '', $bootScreen)"), 'boot feed is the canonical For You page');
  assert.ok(!page.includes("vayuma_cf_recent($conn, $feedProfile, null, VAYUMA_CM_PAGE_DEFAULT, null, '', '', 'new', 'all', false, true)"), 'boot feed no longer starts from the farmer-only chronological archive');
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

test('T68 endless feed + stationary header + market/ledger fixes stay in place', () => {
  const feed = read('vayuma/lib/community/Feed.php');
  // Endless feed: the cursor walk must track the deck-snapped bucket the fetch
  // used and advance the id watermark on served rows (13-cap root cause).
  assert.ok(feed.includes('function vayuma_cf_cursor_step(?array $prev, int $pid, array $fetchedRowsForSlug, array $selectedIds = [], ?int $trackedBucket = null)'), 'step takes the tracked bucket');
  assert.ok(feed.includes('$bucketBySlug[$slug] = $bucket;'), 'fetched bucket recorded per slug');
  assert.ok(feed.includes('$bucketBySlug[(string)$slug] ?? null'), 'step fed with the fetched bucket');
  assert.ok(feed.includes('$freshBySlug'), 'quota picks prefer rows past the watermark');
  // Feed rotation: D-branch order rotates with the page seed; fallback topups rotate per user.
  assert.ok(feed.includes('MOD(p.id + ') && feed.includes(', 1009)'), 'D-branch order rotates');
  assert.ok(feed.includes('MOD(p.id * 13 + '), 'fallback topups rotate');
  const js = read('vayuma/assets/js/community.js');
  assert.ok(js.includes('emptyStreak <= 12'), 'duplicate-stretch patience raised');
  assert.ok(read('vayuma/community.php').includes('cm-postfab cm-fab-hidden') && js.includes('postFabVisibility'), 'one fixed Post FAB appears when scrolling');
  assert.ok(js.includes('cm-postbtn-away'), 'header Post swaps out while FAB is up (one + Post at a time)');
  const page = read('vayuma/community.php');
  assert.ok(page.includes('class="cm-topstack"'), 'header + tabs + toolbar stick together');
  assert.ok(page.includes('community.css?v=community-21') && page.includes('community.js?v=community-25'), 'cache-busted merged community assets');
  const css = read('vayuma/assets/css/community.css');
  assert.ok(css.includes('.cm-topstack') && css.includes('.cm-fab-hidden'), 'topstack + fab hide-state styled');
  const store = read('vayuma/assets/css/storefront.css');
  assert.ok(store.includes('flex: 1; min-width: 120px; height: 40px'), 'market search no longer overlaps the cart');
  const exp = read('vayuma/expenses.php');
  assert.ok(exp.includes("vayuma_ledger_gauge_markup($sum, 168, true, $sw ? 'sw' : 'en')"), 'gauge gets the lang string (array arg fataled the page)');
  assert.ok(!exp.includes("['fd_money_state_profit'"), 'array gauge arg gone');
  assert.ok(exp.includes('$sw ? $s : $en'), 'ledger labels honour the active language');
  assert.ok(exp.includes('ledger.css?v=4'), 'ledger.css cache-busted after the PWA renovation');
  const lcss = read('vayuma/assets/css/ledger.css');
  assert.ok(lcss.includes('T68 PWA renovation') && lcss.includes('.ledger-page .ch-header'), 'ledger page wears the PWA design');
});
