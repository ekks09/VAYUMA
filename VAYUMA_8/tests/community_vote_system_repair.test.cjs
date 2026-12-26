'use strict';
// 2026-12-24 repair pins (user report from a synced local merge):
//  (1) lib/community_reddit.php targeted a never-shipped schema
//      (community_posts.user_id/sub_topic, community_votes.vote_type) while
//      api/community/create_post.php writes author_id/circle_slug/flair.
//  (2) api/community/vote.php (post_key) and the old UI (numeric post_id,
//      community_votes) could never agree; the toggle-off path also left
//      metrics/user_vote wrong, and community.js mutation ids were
//      truncated by the 64-char server limit into per-post constants.
//  (3) buyer/consumer dashboards read only legacy `orders` while checkout
//      writes mp_orders.
//  (4) auth/logout.php redirected to ../index.php (welcome bounce) instead
//      of the login page its own comment promised.
//  (5) 020's uq_vote_mutation lacked post_key, and the 12-14 rebuild drops
//      community_post_votes without recreating it (025 restores it).
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..', 'vayuma');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');

test('vote.php: toggle-off reconciles metrics and reports the effective vote', () => {
  const vote = read('api/community/vote.php');
  assert.ok(vote.includes('$effectiveVote = ($vote === 0 || $old === $vote) ? 0 : $vote'), 'toggle computes an effective vote');
  assert.ok(vote.includes("($effectiveVote === 1 ? 1 : 0) - ($old === 1 ? 1 : 0)"), 'up delta uses effective vote');
  assert.ok(vote.includes("($effectiveVote === -1 ? 1 : 0) - ($old === -1 ? 1 : 0)"), 'down delta uses effective vote');
  assert.ok(vote.includes('$netDelta = $effectiveVote - $old'), 'score delta uses effective vote');
  assert.ok(vote.includes("'user_vote' => (int)($effectiveVote ?? 0)"), 'response reports effective vote');
  assert.ok(!vote.includes("'user_vote' => $vote === 0 ? 0 : $vote"), 'old always-echo-requested-direction bug gone');
  assert.ok(vote.includes("$mutationForBind = $clientMutationId !== '' ? $clientMutationId : null"), 'empty mutation id persists as NULL');
});

test('community.js: mutation ids stay unique per tap and within 64 chars', () => {
  const js = read('assets/js/community.js');
  assert.ok(!/'cm-' \+ post\.post_key/.test(js), 'vote mutation id no longer embeds post_key');
  assert.ok(!/'cmc-' \+ (post|state\.currentPost)\.post_key/.test(js), 'comment mutation ids no longer embed post_key');
  assert.ok(js.includes("Date.now().toString(36)"), 'mutation ids carry a compact timestamp');
});

test('community-reddit.js: votes use the post_key/direction contract and the data envelope', () => {
  const js = read('assets/js/community-reddit.js');
  assert.ok(js.includes("body.append('post_key'"), 'sends post_key');
  assert.ok(js.includes("body.append('direction'"), 'sends direction');
  assert.ok(js.includes('envelope.data'), 'reads the {ok,data} envelope');
  assert.ok(js.includes('data.user_vote'), 'pressed state follows server user_vote (toggle)');
  assert.ok(!js.includes("body.append('post_id'"), 'no legacy post_id payload');
  assert.ok(!js.includes('innerHTML = data.html'), 'comments drawer no longer renders data.html');
  assert.ok(js.includes('post_key='), 'comments load keyed by post_key');
});

test('community_reddit.php: data layer speaks the shipped schema, markup kept', () => {
  const lib = read('lib/community_reddit.php');
  // The never-shipped draft schema is gone.
  assert.ok(!lib.includes('INSERT INTO community_posts (user_id, sub_topic'), 'no user_id/sub_topic insert');
  assert.ok(!lib.includes('community_votes (user_id, post_id, vote_type)'), 'no vote_type insert');
  assert.ok(!lib.includes('JOIN users u ON u.id = p.user_id'), 'no users join on posts');
  assert.ok(!lib.includes('action="farmer_community.php"'), 'vote form no longer posts to the retired redirect');
  // The shipped schema is used.
  assert.ok(lib.includes('author_id, post_type, circle_slug, flair'), 'insert matches create_post.php columns');
  assert.ok(lib.includes('community_post_votes'), 'votes write the decoupled table');
  assert.ok(lib.includes('community_post_metrics'), 'counters reconcile into metrics');
  assert.ok(lib.includes('JOIN community_profiles a ON a.id = p.author_id'), 'feed joins profiles');
  assert.ok(lib.includes("name=\"direction\" value=\"up\""), 'no-JS vote buttons post direction=up');
  // Card markup contract other tests pin is preserved.
  for (const needle of ['data-vc-vote-form', 'data-vc-comments', 'data-vc-share', 'vc-post__topic', 'comment_count']) {
    assert.ok(lib.includes(needle), 'markup kept: ' + needle);
  }
});

test('post.php: legacy vote/bookmark/follow joins are table-guarded like Feed.php', () => {
  const post = read('api/community/post.php');
  for (const t of ['community_votes', 'community_bookmarks', 'community_follows']) {
    assert.ok(post.includes("vayuma_cm_table_exists($conn, '" + t + "')"), 'guards ' + t);
  }
  assert.ok(post.includes('pv.vote'), 'decoupled vote still preferred');
});

test('comment create/delete keep community_post_metrics.comment_count in step', () => {
  const create = read('api/community/comment_create.php');
  const del = read('api/community/comment_delete.php');
  assert.ok(create.includes('community_post_metrics'), 'create updates metrics');
  assert.ok(create.includes('comment_count = comment_count + 1'), 'create increments metrics');
  assert.ok(del.includes('community_post_metrics'), 'delete updates metrics');
  assert.ok(del.includes('comment_count - 1'), 'delete decrements metrics');
});

test('dashboards read both order tables through the shared helpers', () => {
  const lib = read('lib/market_orders.php');
  assert.ok(lib.includes('function vayuma_mo_buyer_recent_orders'), 'recent-orders helper');
  assert.ok(lib.includes('function vayuma_mo_buyer_order_count'), 'order-count helper');
  assert.ok(lib.includes('FROM orders o'), 'legacy table read');
  assert.ok(lib.includes('FROM mp_orders o'), 'store table read');
  assert.ok(lib.includes("'mp' AS source"), 'rows tagged by source');
  assert.ok(lib.includes('o.unit_price AS price_per_unit'), 'mp columns normalised');

  const buyer = read('buyer_dashboard.php');
  assert.ok(buyer.includes('vayuma_mo_buyer_recent_orders'), 'buyer recent orders merged');
  assert.ok(buyer.includes('marketplace_orders.php'), 'store orders link to their own page');
  assert.ok(!buyer.includes('FROM orders o'), 'buyer no longer queries legacy table directly');

  const consumer = read('consumer_dashboard.php');
  assert.ok(consumer.includes('vayuma_mo_buyer_order_count'), 'consumer KPIs merged');
  assert.ok(!consumer.includes('FROM orders WHERE buyer_id'), 'consumer no longer counts legacy table directly');

  const ws = read('includes/workspace_components.php');
  assert.ok(ws.includes('vayuma_mo_buyer_order_count'), 'buyer summary merged');
  const rd = read('includes/role_dashboard.php');
  assert.ok(rd.includes('vayuma_mo_buyer_recent_orders'), 'role-dashboard order cards merged');
});

test('logout returns to the login page directly', () => {
  const logout = read('auth/logout.php');
  assert.ok(logout.includes('header("Location: ../login.php")'), 'redirects to login');
  assert.ok(!logout.includes('Location: ../index.php'), 'no index.php bounce');
});

test('migrations: 020 fresh shape is post-scoped and 025 repairs existing hosts', () => {
  const m020 = read('database/migrations/020_community_social_decoupled.sql');
  assert.ok(m020.includes('UNIQUE KEY uq_vote_mutation (user_id, client_mutation_id, post_key)'), '020 uq_vote_mutation includes post_key');
  const m025 = read('database/migrations/025_community_post_votes_repair.sql');
  assert.ok(m025.includes('CREATE TABLE IF NOT EXISTS community_post_votes'), '025 recreates the dropped table');
  assert.ok(m025.includes('UNIQUE KEY uq_post_user (post_key, user_id)'), '025 keeps one-vote-per-member key');
  assert.ok(m025.includes('community_post_votes_pre020_backup'), '025 renames aside wrong-shape TIDB_SYNC tables');
  assert.ok(m025.includes('community_post_metrics'), '025 leaves metrics authoritative (verify section)');
  const setup = read('lib/setup_databases.php');
  assert.ok(setup.includes('025_community_post_votes_repair.sql'), '025 registered with Database Setup');
});
