const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..', 'vayuma');
const api = fs.readFileSync(path.join(root, 'api/community/feed.php'), 'utf8');
const client = fs.readFileSync(path.join(root, 'assets/js/community.js'), 'utf8');

test('community polling is metadata-only; explicit pill action keyset-fetches fresh rows', () => {
  assert.match(api, /\$isPollRequest = .*\['poll'\].*sinceTs/);
  assert.match(api, /if \(\$isPollRequest \|\| \$includeNewPosts\)/,
    'ordinary requests carrying the persisted cursor must still render feed posts');
  assert.match(api, /\$includeNewPosts = .*include_posts/);
  assert.match(api, /if \(!\$includeNewPosts\)[\s\S]*?'has_new' => \$newPostCount/);
  assert.match(api, /\$posts = array_slice\(\$newPosts, 0, 200\)/);
  assert.match(api, /'new_has_more' => \$includeNewPosts && \$newPostsHasMore/);
  assert.match(client, /bootFeedHasArtifactCursor/,
    'legacy database boot rows must not bypass the artifact-feed cursor contract');
  assert.match(client, /poll: '1'/);
  assert.match(client, /include_posts: 1/);
  assert.match(client, /newCursor = typeof j\.data\.new_cursor/);
  assert.match(client, /Keep the original unread baseline until the user loads the new rows/);
  assert.match(client, /persistFeedCursor\(j\.data, true\)/,
    'poll cursor remains pending until the user loads new rows');
  assert.match(client, /if \(!append && \(painted > 0 \|\| posts\.length === 0\)\) persistFeedCursor\(j\.data, false\)/,
    'a successfully handled feed response initializes/advances the persisted cursor');
});

test('feed uses deterministic keyset tie ordering and enforces the MMR run limit', () => {
  assert.match(api, /usort\(\$ranked, static function \(\$a, \$b\) use \(\$includeNewPosts\)/);
  assert.match(api, /\$breaksRunLimit = \!\$includeNewPosts && \(\(\$sameCircle && \$circleRun >= 2\) \|\| \(\$sameDesk && \$deskRun >= 2\)\)/);
  assert.match(api, /if \(\$bestIdx < 0\) break;/,
    'the ranking must not violate the two-consecutive group limit when candidates are homogeneous');
});
