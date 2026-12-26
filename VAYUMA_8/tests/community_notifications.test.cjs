'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const root = path.join(__dirname, '..', 'vayuma');
const read = (name) => fs.readFileSync(path.join(root, name), 'utf8');

test('notification writes are recipient-scoped, validated and deduplicated', () => {
  const follow = read('api/community/follow.php');
  assert.match(follow, /if \(\$inserted\)\s*\{[\s\S]*?community_notifications/,
    'repeat follow requests do not create duplicate notifications');

  const comments = read('api/community/comments.php');
  assert.match(comments, /client_mutation_id[\s\S]*?uq_comment_mutation|client_mutation_id[\s\S]*?community_post_comments/);
  assert.match(comments, /hash_equals\(\$postKey, \(string\)\(\$prow\['post_key'\]/,
    'reply parent must belong to the same post');
  assert.match(comments, /if \(\$parentProfileId > 0 && \$parentUserId !== \$userId\)/,
    'replies notify only another users.id, never the actor; recipient and actor fields remain profile ids');
  assert.match(comments, /community_notifications \(profile_id, type, actor_id, post_key, comment_id\)/,
    'reply notification carries a stable post-key destination');

  const report = read('api/community/report.php');
  // 2026-12-25 security fix: identifiers go through allowlist maps instead of
  // ternary interpolation; the target lookup is a prepared statement.
  assert.match(report, /\$allowedTables = \['post' => 'community_posts', 'comment' => 'community_comments', 'profile' => 'community_profiles'\]/);
  assert.match(report, /\$targetTable = \$allowedTables\[\$targetType\] \?\? null/, 'report target table is allowlisted, never interpolated from input');
  assert.match(report, /\$targetRes = \$conn->prepare\('SELECT ' \. \$targetFields \. ' FROM ' \. \$targetTable \. ' WHERE id = \? LIMIT 1'\)/,
    'report target existence and recipient are resolved server-side');
  assert.match(report, /You cannot report your own content/);
  assert.match(report, /\(\$row\['n'\] \?\? 0\) === 3/,
    'the auto-review notification is emitted once at the threshold');

  const moderate = read('api/community/moderate.php');
  assert.match(moderate, /\$changed && \$authorId > 0 && \$authorId !== \$actorId/,
    'moderator notifications require an actual change and exclude self-events');
  assert.match(moderate, /\$targetType === 'profile'[\s\S]*?\$authorId = \$targetId/,
    'a profile ban is linked to and notified to its actual target account');
});

test('notification API returns safe links and read state remains authenticated and private', () => {
  const list = read('api/community/notifications.php');
  assert.match(list, /WHERE n\.profile_id = \{\$pid\}/,
    'listing is scoped to the session-derived profile');
  assert.match(list, /'post_key' => isset\(\$r\['post_key'\]\)/);
  const post = read('api/community/post.php');
  assert.match(post, /vayuma_cm_load_feed_artifact\(\)/);
  assert.match(post, /hash_equals\(\$postKey, \(string\)\(\$candidate\['post_key'\]/,
    'feed notifications can resolve exact artifact-key posts without integer guessing');
  const mark = read('api/community/notifications_read.php');
  assert.match(mark, /vayuma_cm_require_csrf\(\)/);
  assert.match(mark, /WHERE profile_id = \{\$pid\}/,
    'read writes cannot alter another recipient inbox');
  const migration = read('database/migrations/021_community_notification_post_key.sql');
  assert.match(migration, /community_notifications ADD COLUMN post_key VARCHAR\(64\) NULL/);
  assert.match(migration, /ADD INDEX idx_notification_post_key \(post_key\)/);
  assert.match(migration, /community_post_comments ADD COLUMN depth/);
  assert.doesNotMatch(migration, /\b(?:DROP|DELETE|TRUNCATE)\b/i,
    'the additive migration cannot delete existing inbox rows or recipient IDs');
  const sw = read('sw.js');
  assert.match(sw, /notifications\\\.php/,
    'in-app notification responses remain outside service-worker caches');
});

test('notification interactions support keyboard, accurate unread zero, offline read queue and deep links', () => {
  const client = read('assets/js/community.js');
  assert.match(client, /function setUnreadBadge\(value\)[\s\S]*?dot\.hidden = unread === 0/);
  assert.match(client, /row\.setAttribute\('role', 'button'\)/);
  assert.match(client, /event\.key === 'Enter' \|\| event\.key === ' '/);
  assert.match(client, /markNotificationRead\(\[n\.id\]\)/);
  assert.match(client, /outboxPush\(\{ endpoint: 'notifications_read\.php'/);
  assert.match(client, /Number\(item\.profile_id\) === profileId/,
    'offline writes never replay under a different account on a shared device');
  assert.match(client, /if \(n\.post_key\) openDetail\(n\.post_key/);
  assert.match(client, /else checkForNewPosts\(true\)/,
    'reconnect preserves mounted feed cards instead of repainting the page');
});
