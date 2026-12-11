// 2026-12-10 — Reddit-style community feed contract (user spec).
//
// The Farmer Community page was rebuilt as a pure Reddit-style mobile feed:
// text posts ("tweets") and single images only. This file pins the exact
// anatomy ordered by the user: sticky sub-topic pill bar, inline quick
// composer opening a sheet with only topic + body + one image + Post, endless
// vertical feed of flat cards (metadata / bold optional title + 15px body /
// rounded image / single horizontal action footer with vote pill, comment
// pill and share), and 15-post AJAX pagination. Circles, trade inputs,
// machinery sharing and group orders are gone.
//
// Earlier pins in this file described the interim reddit skin (vertical vote
// rail, circles kept, 3-column desktop hub) and were replaced per the user's
// explicit override.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs'), path = require('node:path');
const root = path.join(__dirname, '../vayuma');
const read = f => fs.readFileSync(path.join(root, f), 'utf8');

test('feed schema: exactly the 3 specified community tables', () => {
  const sql = read('database/migrations/2026_12_community_reddit_feed.sql');
  assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS community_posts'), 'posts table');
  assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS community_votes'), 'votes table');
  assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS community_comments'), 'comments table');
  // posts columns exactly as specified
  for (const col of ['sub_topic VARCHAR(50)', 'title VARCHAR(180)', 'body TEXT',
    'image_url VARCHAR(255)', 'upvotes INT NOT NULL DEFAULT 0', 'downvotes INT NOT NULL DEFAULT 0',
    'comment_count INT NOT NULL DEFAULT 0', 'created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP']) {
    assert.ok(sql.includes(col), col);
  }
  // one vote per member per post; nested replies
  assert.ok(sql.includes('UNIQUE KEY uniq_community_vote (user_id, post_id)'), 'unique vote');
  assert.ok(sql.includes('vote_type TINYINT NOT NULL'), 'vote_type 1/-1');
  assert.ok(sql.includes('parent_comment_id INT DEFAULT NULL'), 'nested replies');
  assert.ok(sql.includes('ON DELETE CASCADE'), 'FK cascade');
  // legacy widget tables are dropped
  for (const gone of ['farmer_circles', 'farmer_circle_posts', 'farmer_circle_group_buys',
    'community_post_media', 'community_post_reactions', 'community_presence', 'community_inquiries']) {
    assert.ok(sql.includes('DROP TABLE IF EXISTS ' + gone), gone + ' dropped');
  }
});

test('pill bar: All, Hot, New, r/Maize, r/Dairy, r/Pests, r/Weather', () => {
  const page = read('farmer_community.php').slice(read('farmer_community.php').indexOf('?>'));
  const order = ['All</a>', 'Hot</a>', 'New</a>', 'r/Maize', 'r/Dairy', 'r/Pests', 'r/Weather'];
  let at = -1;
  for (const pill of order) {
    const idx = page.indexOf(pill);
    assert.ok(idx > -1, pill + ' missing');
    assert.ok(idx > at, pill + ' order');
    at = idx;
  }
  assert.ok(page.includes('class="vc-forums"'), 'sticky pill bar');
  assert.ok(page.includes('vc-sort-tabs'), 'Hot/New sort group');
});

test('quick composer: trigger opens a sheet with ONLY topic, body, one image, Post', () => {
  const page = read('farmer_community.php');
  assert.ok(page.includes('Ask farmers or share a field photo...'), 'trigger text');
  assert.ok(page.includes('id="vc-composer"'), 'composer sheet');
  const sheet = page.slice(page.indexOf('id="vc-composer"'));
  assert.ok(sheet.includes('name="sub_topic"'), 'topic selector');
  assert.ok(sheet.includes('name="body"'), 'body field');
  assert.ok(sheet.includes('name="photo"'), 'single image input');
  assert.ok(sheet.includes('accept="image/jpeg,image/png,image/webp"'), 'images only');
  assert.ok(sheet.includes('Add Image'), 'add image button');
  assert.ok(sheet.includes('type="submit"') && sheet.includes("'Post'"), 'post button');
  assert.ok(!sheet.includes('trade_'), 'no trade inputs');
  assert.ok(!sheet.includes('quantity'), 'no quantity inputs');
  assert.ok(!sheet.includes('price'), 'no price inputs');
});

test('feed card anatomy: metadata, optional bold title, 15px body, rounded image, action footer', () => {
  const lib = read('lib/community_reddit.php');
  assert.ok(lib.includes('vc-post__meta'), '[1] metadata row');
  assert.ok(lib.includes('vc-post__topic'), 'topic badge');
  assert.ok(lib.includes('vc-post__author'), '@author');
  assert.ok(lib.includes('vayuma_cr_relative_time'), 'relative time');
  assert.ok(lib.includes('$title !== \'\''), 'title nullable');
  assert.ok(lib.includes('vc-post__title'), 'bold title slot');
  assert.ok(lib.includes('vc-post__body'), '[2] body');
  assert.ok(lib.includes('vc-post__media'), '[3] media row');
  assert.ok(lib.includes('vc-post__actions'), '[4] footer');
  const css = read('assets/css/community-feed.css');
  assert.ok(css.includes('.vc-post__body'), 'body styled');
  assert.ok(css.includes('font-size: 15px') && css.includes('line-height: 1.45'), 'body 15px/1.45');
  assert.ok(css.includes('.vc-post__media {') || css.includes('.vc-post__media'), 'media styled');
  assert.ok(css.includes('border-radius: 12px'), 'media 12px radius');
  assert.ok(css.includes('max-height: 360px'), 'media capped at 360px');
  assert.ok(css.includes('object-fit: cover'), 'media cover crop');
  assert.ok(css.includes('.vc-post__actions {\n  display: flex;\n  flex-direction: row;'), 'single horizontal footer');
});

test('vote pill is one pill [up score down]; comments open a drawer; share ships', () => {
  const lib = read('lib/community_reddit.php');
  assert.ok(lib.includes('vc-vote-pill'), 'vote pill');
  assert.ok(lib.includes('data-vc-vote="1"'), 'upvote');
  assert.ok(lib.includes('data-vc-vote="-1"'), 'downvote');
  assert.ok(lib.includes('data-vc-score'), 'score slot');
  assert.ok(lib.includes('vayuma_svg_glyph(\'arrow-up\')'), 'sprite up arrow');
  assert.ok(lib.includes('vayuma_svg_glyph(\'arrow-down\')'), 'sprite down arrow');
  assert.ok(lib.includes('vayuma_svg_glyph(\'comment\')'), 'sprite comment icon');
  assert.ok(lib.includes('data-vc-comments'), 'comment drawer trigger');
  assert.ok(lib.includes('data-vc-share'), 'share button');
  const js = read('assets/js/community-reddit.js');
  assert.ok(js.includes('api/community/vote.php'), 'votes via API');
  assert.ok(js.includes('navigator.share'), 'native share sheet');
});

test('endless scroll: 15 posts per page, next 15 fetched near the bottom', () => {
  const lib = read('lib/community_reddit.php');
  assert.ok(lib.includes("define('VAYUMA_CR_PAGE_LIMIT', 15)"), '15 per page');
  const api = read('api/community/feed.php');
  assert.ok(api.includes('VAYUMA_CR_PAGE_LIMIT'), 'paged by the same limit');
  assert.ok(api.includes('hasMore'), 'hasMore flag');
  const js = read('assets/js/community-reddit.js');
  assert.ok(js.includes('IntersectionObserver'), 'auto-fetch near bottom');
  assert.ok(js.includes('vc-load-more'), 'clean load-more fallback');
  assert.ok(js.includes('offset='), 'offset pagination');
  const page = read('farmer_community.php');
  assert.ok(page.includes('id="vc-feed"'), 'feed container');
  assert.ok(page.includes('vc-load-more'), 'load more button');
});

test('legacy community widgets are gone from the rendered page', () => {
  const page = read('farmer_community.php');
  const markup = page.slice(page.indexOf('?>')); // rendered surface only (docblock may name them)
  for (const gone of ['How farmers use VAYUMA', 'Selected for your farm', 'trade_commodity',
    'trade_quantity', 'trade_price_kes', 'groupbuy', 'group_buys', 'machinery',
    'vc-create-circle', 'farmer_circle', 'is_pinned']) {
    assert.ok(!markup.includes(gone), gone + ' removed');
  }
  assert.ok(page.includes('name="parent_comment_id"'), 'nested replies wired');
  assert.ok(page.includes('data-field-action="community_comment"'), 'comment form API pattern');
});
