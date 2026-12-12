// 2026-12-10 — community feed end-to-end wiring (user spec).
//
// Pins the Reddit-style feed's server contract: POST handlers for post /
// comment / vote with CSRF, AJAX endpoints (feed pagination, nested comment
// thread, one-vote-per-member voting) and the no-JS fallbacks. Supersedes the
// earlier social-feed pins (vertical vote rail, always-rendered titles,
// composer media chips) per the user's explicit rebuild order.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs'), path = require('node:path');
const root = path.join(__dirname, '../vayuma');
const read = f => fs.readFileSync(path.join(root, f), 'utf8');

test('page handlers: post / comment / vote, all CSRF-guarded', () => {
  const page = read('farmer_community.php');
  assert.ok(page.includes('vayuma_csrf_valid()'), 'CSRF guard');
  assert.ok(page.includes("$action === 'post'"), 'post handler');
  assert.ok(page.includes("$action === 'comment'"), 'comment handler');
  assert.ok(page.includes("$action === 'vote'"), 'vote fallback handler');
  assert.ok(page.includes('vayuma_cr_insert_post('), 'post insert');
  assert.ok(page.includes('vayuma_cr_insert_comment('), 'comment insert');
  assert.ok(page.includes('vayuma_cr_set_vote('), 'vote write');
  assert.ok(page.includes('name="comm_action" value="post"'), 'post form action');
  assert.ok(page.includes('name="comm_action" value="comment"'), 'comment form action');
});

test('posts: topic + optional title + body + one photo, nothing else', () => {
  const page = read('farmer_community.php');
  assert.ok(page.includes("vayuma_cr_topic_key((string)($_POST['sub_topic'] ?? ''))"), 'topic validated');
  assert.ok(page.includes("$_POST['title']"), 'nullable title read');
  assert.ok(page.includes("$_POST['body']"), 'body read');
  assert.ok(page.includes('$_FILES[\'photo\']'), 'photo upload');
  assert.ok(read('lib/community_reddit.php').includes('image_url'), 'image_url persisted');
  for (const banned of ["$_POST['trade_commodity']", "$_POST['circle_name'", "$_POST['is_pinned']"]) {
    assert.ok(!page.includes(banned), banned + ' gone');
  }
});

test('vote API keeps its fetch contract; one vote per member per post', () => {
  const api = read('api/community/vote.php');
  assert.ok(api.includes("'post_id'"), 'post_id arg');
  assert.ok(api.includes("'value'"), 'value arg');
  assert.ok(api.includes('vayuma_csrf_valid()'), 'CSRF');
  const lib = read('lib/community_reddit.php');
  assert.ok(lib.includes('ON DUPLICATE KEY UPDATE vote_type'), 'vote replaced, not stacked');
  assert.ok(lib.includes('vayuma_cr_sync_counts('), 'tallies recomputed');
});

test('comment thread: nested replies via parent_comment_id', () => {
  const api = read('api/community/comments.php');
  assert.ok(api.includes('parent_comment_id'), 'reply threading');
  assert.ok(api.includes('vayuma_render_thread') || api.includes('vayuma_cr_render_thread('), 'nested render');
  const lib = read('lib/community_reddit.php');
  assert.ok(lib.includes('vc-comment-list--replies'), 'replies visually nested');
  assert.ok(lib.includes('data-vc-reply'), 'reply affordance');
  const js = read('assets/js/community-reddit.js');
  assert.ok(js.includes('api/community/comments.php'), 'drawer fetch');
  assert.ok(js.includes('parent_comment_id'), 'reply submit');
});

test('feed pagination endpoint + skins', () => {
  const api = read('api/community/feed.php');
  assert.ok(api.includes('offset'), 'offset paging');
  assert.ok(api.includes("vayuma_cr_sort_key"), 'sort sanitised');
  const page = read('farmer_community.php');
  assert.ok(page.includes('community-feed.css?v=3'), 'feed skin cache version');
  assert.ok(page.includes('community-social.css?v=5'), 'social skin cache version');
  const js = read('assets/js/community-reddit.js');
  assert.ok(js.includes('api/community/feed.php'), 'endless scroll fetch');
});
