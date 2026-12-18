'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '..', 'vayuma');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');

test('feed requests keep current tab/filter state and reject superseded responses', () => {
  const js = read('assets/js/community.js');
  const api = read('api/community/feed.php');
  assert.match(js, /state\.generation\+\+/);
  assert.match(js, /state\.requestController\.abort\(\)/);
  assert.match(js, /if \(generation !== state\.generation\) return;/);
  assert.match(js, /setTimeout\(applyFeedFilters, 320\)/, 'text filter is debounced');
  assert.match(js, /\$\('#cmFeedType'\)\.addEventListener\('change', applyFeedFilters\)/,
    'type filter applies to a fresh cursor, not only already-rendered cards');
  assert.match(js, /type: state\.filterType \|\| '', q: state\.query \|\| ''/,
    'filters are included in feed requests and subsequent pages');
  assert.match(api, /\$typeFilter = strtolower\(trim\(\(string\)\(\$_GET\['type'\]/);
  assert.match(api, /\$queryFilter = trim\(\(string\)\(\$_GET\['q'\]/);
  assert.match(api, /\$posts = array_values\(array_filter\(\$posts, static function \(\$post\) use \(\$typeFilter, \$queryTerms\)/,
    'the artifact pool is filtered before ranking, cursoring and counting');
  assert.match(api, /\$allPosts = \$posts;/);
  assert.match(api, /mb_stripos\(\$haystack, \$term/,
    'every search token is applied against the artifact title/body/circle fields');
  assert.match(api, /\$cursorIndex = null/);
  assert.match(api, /if \(\$item\['post_key'\] === \$cursor\)/,
    'page cursors remain stable post-key positions within the filtered ranking');
});

test('new-post control uses metadata-only timestamp/key polling and keyset retrieval', () => {
  const api = read('api/community/feed.php');
  const js = read('assets/js/community.js');
  assert.match(api, /\$isPollRequest = .*\['poll'\].*sinceTs/);
  assert.match(api, /if \(\$isPollRequest \|\| \$includeNewPosts\)/);
  assert.match(api, /\$newPostCount = count\(\$newPosts\)/);
  assert.match(api, /if \(!\$includeNewPosts\)[\s\S]*?'new_count' => \$newPostCount/,
    'poll responses contain metadata but no posts');
  assert.match(api, /\$posts = array_slice\(\$newPosts, 0, 200\)/,
    'explicit retrieval is bounded to 200-post keyset pages');
  assert.match(api, /'new_has_more' => \$includeNewPosts && \$newPostsHasMore/);
  assert.match(js, /poll: '1'/);
  assert.match(js, /include_posts: 1/);
  assert.match(js, /newCursor = typeof j\.data\.new_cursor/);
  assert.match(js, /persistFeedCursor\(j\.data, true\)/,
    'polling persists a pending cursor without advancing the read baseline');
  assert.match(js, /const newCount = Math\.max\(0, Math\.floor\(Number\(j\.data\.new_count\) \|\| 0\)\)/);
  assert.match(js, /state\.fabNewCount = newCount/,
    'server zero replaces stale positive client counts');
  assert.match(js, /captureFeedAnchor\(\)[\s\S]*?restoreFeedAnchor\(anchor\)/);
  assert.match(js, /mount\.prepend\(node\)/);
  assert.match(js, /state\.rendered\.has\(key\)/,
    'explicit retrieval does not duplicate already-rendered posts');
  assert.match(js, /setInterval\(checkForNewPosts, 30000\)/);
});

test('pagination has a manual fallback and only a null server cursor ends the feed', () => {
  const js = read('assets/js/community.js');
  const html = read('community.php');
  assert.ok(html.includes('id="cmLoadMore"'), 'manual Load more button exists');
  assert.match(js, /\$\('#cmLoadMore'\)\.addEventListener\('click'/);
  assert.match(js, /rootMargin: '2000px'/, 'IntersectionObserver is progressive enhancement');
  assert.match(js, /renderFeed\(append\)/, 'failed append keeps the current page cursor for retry');
  assert.match(js, /if \(!state\.cursor\) \{\s*state\.ended = true;/);
  assert.match(js, /state\.rendered\.size > 0\) renderEndModule\(\)/);
  assert.match(js, /state\.filterType \|\| state\.query/);
});

test('manual and pull refresh preserve the reader, and the new-post control does not jump to top', () => {
  const js = read('assets/js/community.js');
  const html = read('community.php');
  const css = read('assets/css/community.css');
  assert.ok(html.includes('id="cmRefreshBtn"'));
  assert.ok(html.includes('id="cmFilterToggle"') && html.includes('aria-controls="cmFeedControls"'));
  assert.match(js, /const count = await checkForNewPosts\(true\)/);
  assert.match(js, /count > 0 && \(window\.scrollY \|\| 0\) <= 2/);
  assert.match(js, /if \(anchor\.scrollY > 2\) restoreFeedAnchor\(anchor\)/);
  assert.match(js, /if \(state\.fabNewCount > 0\) \{\s*\/\/ Explicit retrieval[\s\S]*?await showNewPosts\(\)/);
  assert.match(js, /function enablePullDownRefresh\(\)[\s\S]*?distance >= 72/);
  assert.match(js, /if \(state\.loading\) \{\s*manualRefreshBusy = false/,
    'manual refresh handles concurrent feed work rather than racing its cursor');
  assert.ok(css.includes('position: sticky; top: calc(var(--hdr-h) + var(--safe-t) + var(--strip-h))'));
  assert.match(js, /top:calc\(var\(--hdr-h,56px\) \+ var\(--strip-h,48px\) \+ 48px/,
    'the floating count is placed below the stationary header stack');
  assert.ok(html.includes('id="cmPostFab"'), 'dedicated Post action remains available');
});
