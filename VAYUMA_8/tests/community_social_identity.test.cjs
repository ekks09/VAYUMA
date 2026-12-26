'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const root = path.join(__dirname, '..', 'vayuma');
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');

test('artifact-backed social writes and feed reads use users.id for user_id columns', () => {
  const schema = read('database/migrations/020_community_social_decoupled.sql');
  const feedSchema = read('database/migrations/022_community_feed_algorithm.sql');
  const comments = read('api/community/comments.php');
  const vote = read('api/community/vote.php');
  const feed = read('api/community/feed.php');
  assert.match(schema, /community_post_comments \([\s\S]*?user_id INT NOT NULL COMMENT 'matches users\.id/);
  assert.match(schema, /community_post_votes \([\s\S]*?user_id INT NOT NULL COMMENT 'matches users\.id/);
  assert.match(feedSchema, /community_feed_exposure \([\s\S]*?user_id INT NOT NULL COMMENT 'matches users\.id/);
  assert.match(comments, /\$userId = \(int\)\(\$profile\['user_id'\]/);
  assert.match(comments, /\$stmt->bind_param\('siisssis', \$postKey, \$parentId, \$userId/);
  assert.match(vote, /\$userId = \(int\)\(\$profile\['user_id'\]/);
  // 2026-12-24: the third bound value is now $effectiveVote (toggle-off writes 0/deletes instead of echoing the requested direction); the users.id binding this pin protects is unchanged.
  assert.match(vote, /\$stmt->bind_param\('siss', \$postKey, \$userId, \$effectiveVote/);
  assert.match(vote, /INSERT IGNORE INTO community_post_metrics/);
  assert.match(vote, /SELECT post_key FROM community_post_metrics WHERE post_key=\? FOR UPDATE/);
  assert.match(vote, /AND post_key = \?/,
    'idempotency lookup is scoped to the same stable post key');
  assert.match(feed, /\$uid = vayuma_cm_user_id\(\)/);
  assert.match(feed, /community_post_votes WHERE user_id = \? AND post_key IN/);
  assert.match(feed, /community_feed_exposure \(user_id, post_key/);
});

test('artifact post bookmarks persist by post_key and preserve the legacy numeric route', () => {
  const api = read('api/community/bookmark.php');
  const js = read('assets/js/community.js');
  assert.match(api, /INSERT IGNORE INTO community_post_bookmarks \(post_key, user_id\)/);
  assert.match(api, /DELETE FROM community_post_bookmarks WHERE post_key = \? AND user_id = \?/);
  assert.match(api, /INSERT IGNORE INTO community_bookmarks \(profile_id, post_id\)/);
  assert.match(js, /const bookmarkRef = post\.post_key \? \{ post_key: post\.post_key \} : \{ post_id: post\.id \}/);
  assert.match(js, /outboxPush\(\{ endpoint: 'bookmark\.php', body: bookmarkBody/);
  assert.match(js, /post\.my_vote == null && post\.user_vote != null/,
    'vote state from the feed API restores on card rendering');
  assert.match(js, /post\.saved == null && post\.bookmarked != null/,
    'bookmark state from the feed API restores on card rendering');
  assert.match(js, /post\.source_name \|\| post\.desk_label/);
  assert.match(js, /communitySourceAttribution\(post\)/, 'source attribution is visible in feed cards and detail view');
  assert.match(js, /post\.display_time \|\| t\('field_guide'\)/, 'cards render API display time');
  assert.match(js, /post\.flair\)/, 'cards render the API-provided post-type flair');
  assert.doesNotMatch(js, /license: 'CC-BY-4\.0', year: 2026/,
    'the UI must not invent a license or publication year when source metadata is absent');
  const feed = read('api/community/feed.php');
  for (const field of ['source_id', 'source_name', 'source_title', 'source_license_tier', 'display_time']) {
    assert.ok(feed.includes(`'${field}' =>`), `feed preserves ${field} provenance`);
  }
  const postApi = read('api/community/post.php');
  assert.match(postApi, /community_post_votes WHERE user_id=\? AND post_key=\?/);
  assert.match(postApi, /community_post_bookmarks WHERE user_id=\? AND post_key=\?/);
});
