'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const root = path.join(__dirname, '..', 'vayuma');
const read = (name) => fs.readFileSync(path.join(root, name), 'utf8');

test('comments endpoint uses syntactically valid prepared SQL for metrics and reply notifications', () => {
  const src = read('api/community/comments.php');
  assert.match(src, /\$metricStmt\s*=\s*\$conn->prepare\(/);
  assert.match(src, /INSERT INTO community_post_metrics[\s\S]*?VALUES \(\?, 0, 0, 0, 1, UTC_TIMESTAMP\(\)\)/);
  assert.match(src, /\$metricStmt->bind_param\('s', \$postKey\)/);
  assert.doesNotMatch(src, /real_escape_string\(\$postKey\).*?\$postKey.*?VALUES/i,
    'comment metrics must not interpolate request data into SQL');
  assert.match(src, /INSERT INTO community_notifications \(profile_id, type, actor_id, post_key, comment_id\)/);
  assert.match(src, /\$notice->bind_param\('iisi', \$parentProfileId, \$profileId, \$postKey, \$newId\)/);
  assert.match(src, /\$stmt->bind_param\('siisssis', \$postKey, \$parentId, \$userId, \$authorDisplay, \$body, \$clientMutationId, \$depth, \$commentStatus\)/,
    'bound types match users.id, depth and status schema columns');
  assert.match(src, /\$profileId = \(int\)\$profile\['id'\]/);
  assert.match(src, /\$userId = \(int\)\(\$profile\['user_id'\]/,
    'comments use users.id while notifications use community profile ids');
  assert.match(src, /\$cnt->bind_param\('ss', \$postKey, \$published\)/,
    'mysqli bind_param receives variables by reference, not string literals');
  assert.match(src, /\$clientMutationIdRaw !== '' \? \$clientMutationIdRaw : null/,
    'the nullable idempotency column permits multiple comments without a client key');
  assert.match(src, /hash_equals\(\$postKey, \(string\)\(\$prow\['post_key'\]/,
    'reply parent must be on the requested post');
  assert.match(src, /\$prow\['status'\].*published/,
    'replies cannot attach to hidden, rejected, or deleted comments');
  assert.match(src, /\$dup\['post_key'\][\s\S]*?409/,
    'a reused idempotency key cannot replay a comment onto a different post');
  assert.match(src, /vayuma_cm_require_csrf\(\)/);
  assert.match(src, /ORDER BY c\.id DESC LIMIT \?/,
    'comment pagination remains bounded and newest-first');
  assert.match(src, /LEFT JOIN community_profiles p ON p\.user_id = c\.user_id/,
    'retrieval resolves the author shape expected by the client from the users.id schema');
  assert.match(src, /'author' => \[[\s\S]*?'handle' => \(string\)\(\$r\['author_handle'\]/,
    'comments return a client-compatible author object');
  assert.match(src, /'display_time' => vayuma_cm_display_time/,
    'comments include the display-time field consumed by the frontend');
  assert.match(src, /status = \?/,
    'retrieval remains limited to published comments');
});

test('comments endpoint contains no malformed original metric SQL construction', () => {
  const src = read('api/community/comments.php');
  assert.doesNotMatch(src, /real_escape_string\(\$postKey\)\s*"\s*,/,
    'regression: original PHP parse error had a missing concatenation operator');
  assert.match(src, /VALUES \(\?, 0, 0, 0, 1, UTC_TIMESTAMP\(\)\)\s*ON DUPLICATE KEY UPDATE/);
});
