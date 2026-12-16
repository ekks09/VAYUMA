'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '..', 'vayuma');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');

test('feed requests cannot overwrite a newly-selected tab, sort, or search', () => {
  const js = read('assets/js/community.js');
  assert.ok(js.includes('state.generation++'), 'every reset advances the result generation');
  assert.ok(js.includes('state.requestController.abort()'), 'superseded HTTP requests are aborted');
  assert.ok(js.includes('if (generation !== state.generation) return;'), 'late responses are discarded');
  assert.ok(js.includes("setTimeout(applyFeedFilters, 320)"), 'text search is debounced');
  assert.ok(js.includes("$('#cmFeedType').addEventListener('change', applyFeedFilters)"), 'post-type filter applies immediately');
  assert.ok(js.includes("state.sort = 'new'"), 'filter changes return to the exhaustive Latest cursor');
  assert.ok(js.includes("sort: state.sort, range: state.range"), 'selected sort is sent alongside persistent filters');
  assert.ok(js.includes('state.filterType = $(\'#cmFeedType\').value || \'\';'), 'type filter remains stateful across pagination');
  assert.ok(!js.includes("state.filterType = ''; state.query = '';"), 'choosing Top does not silently discard active filters');
  assert.ok(js.includes('resetEndNote();'), 'filter changes dismiss old end-of-feed content');
  const feed = read('lib/community/Feed.php');
  const api = read('api/community/feed.php');
  assert.ok(feed.includes("'score' => $sort === 'top' || $sort === 'best'"), 'ranked archive cursor carries its tie-break score');
  assert.ok(feed.includes('(p.score < '), 'ranked archive uses stable score plus id keyset');
  assert.ok(api.includes("elseif ($postType !== '' || $query !== '')"), 'API routes filtered pages to the archive query');
  assert.ok(api.includes('$postType, $query, $sort, $range'), 'API passes search/type through regardless of selected sort');
  assert.ok(js.includes("tab: 'foryou', sort: 'new'"), 'the default feed is the chronological DB archive');
  assert.ok(api.includes("'new', 'all', false, true"), 'Latest archive reads exclude already-viewed posts');
  assert.ok(feed.includes('bool $excludeSeen = false') && feed.includes('community_post_views seen'), 'seen IDs are filtered in the database query');
  assert.ok(feed.includes('Latest is a viewer-history feed') && !feed.includes('p.author_id = {$pid} OR NOT EXISTS (SELECT 1 FROM community_post_views seen'), 'read posts do not recycle even when they were authored by the viewer');
  assert.ok(js.includes('useBootPage = !append && state.tab === \'foryou\' && state.sort === \'new\''), 'first paint uses the same chronological database feed');
  assert.ok(js.includes('const readableHeight = () =>') && js.includes('entry.intersectionRect'), 'seen tracking works for tall photo cards');
});

test('new-post pill polls by since_id and prepends keyset batches without moving the reading position', () => {
  const feed = read('lib/community/Feed.php');
  const api = read('api/community/feed.php');
  const js = read('assets/js/community.js');
  assert.ok(feed.includes('function vayuma_cf_newer('), 'newer rows have a bounded query path');
  assert.ok(feed.includes("' AND p.id > ' . $sinceId"), 'poll is anchored to the current head id');
  assert.ok(feed.includes("'new_count' => $newCount"), 'poll reports exact unseen-newer count');
  assert.ok(api.includes("array_key_exists('since_id', $_GET)"), 'API distinguishes polls from archive paging');
  assert.ok(js.includes('setInterval(checkForNewPosts, 30000)'), 'new-post checks run regularly');
  assert.ok(js.includes('newPostButtonLabel(state.newerCount)'), 'pill shows the count');
  assert.ok(js.includes('captureFeedAnchor()') && js.includes('restoreFeedAnchor(anchor)'), 'tap action restores the reader position after insertion');
  assert.ok(js.includes('mount.prepend(node)'), 'tap action prepends newest cards');
  assert.ok(js.includes('params.before_id = beforeId') && js.includes('posts.length >= expectedCount'), 'large update batches continue with stable keyset pages');
});

test('infinite scroll has a manual fallback, append errors keep the cursor, and only null cursor ends archive', () => {
  const js = read('assets/js/community.js');
  const html = read('community.php');
  assert.ok(html.includes('id="cmLoadMore"'), 'manual Load more button is in the page shell');
  assert.ok(js.includes("$('#cmLoadMore').addEventListener('click'"), 'button retries older cursor');
  assert.ok(js.includes("{ rootMargin: '600px' }"), 'observer remains progressive enhancement');
  assert.ok(js.includes('renderFeed(append);'), 'load error retries its same page instead of resetting the feed');
  assert.ok(js.includes('if (!state.cursor) {\n    state.ended = true;'), 'end state comes from the server cursor');
  assert.ok(js.includes("state.rendered.size > 0) renderEndModule()"), 'end-of-archive message appears only after content');
  assert.ok(js.includes("(state.filterType || state.query) ? t('empty_filter')"), 'empty results distinguish active filters');
});

test('refresh and filters remain PWA-reachable and the Post action is never hidden', () => {
  const js = read('assets/js/community.js');
  const html = read('community.php');
  const css = read('assets/css/community.css');
  assert.ok(html.includes('id="cmRefreshBtn"'), 'explicit refresh control is available');
  assert.ok(html.includes('id="cmFilterToggle"') && html.includes('aria-controls="cmFeedControls"'), 'mobile search/filter row is collapsible');
  assert.ok(html.includes('id="cmFeedControls"'), 'filters have a controlled disclosure panel');
  assert.match(read('assets/css/community.css'), /cm-refreshbtn\s*\{[^}]*width:\s*36px;[^}]*height:\s*36px/s, 'refresh button is a fixed square');
  assert.ok(js.includes('const count = await checkForNewPosts(true)'), 'manual refresh checks for newer feed rows without resetting the reader');
  assert.ok(js.includes('count > 0 && (window.scrollY || 0) <= 2'), 'only a reader already at the top auto-loads refreshed posts');
  assert.ok(js.includes('newerCount > 0') && js.includes('newPostsPill.hidden = false'), 'newer posts appear in the unobtrusive pill while scrolled');
  assert.ok(html.includes('id="cmPostFab"'), 'dedicated floating Post action is present');
  assert.ok(js.includes("$('#cmPostFab').onclick = openComposer"), 'floating action opens the composer');
  assert.ok(js.includes('t(\'no_new_posts\')'), 'successful refresh reports when no newer rows exist');
  assert.ok(js.includes('button.setAttribute(\'aria-busy\', \'true\')'), 'refresh exposes an accessible syncing state');
  assert.ok(js.includes('refreshFeedManually'), 'manual refresh action is wired');
  assert.ok(html.includes('id="cmPullHint"') && html.includes('Pull down to refresh'), 'farmers can see the pull-down refresh affordance');
  assert.ok(js.includes('function enablePullDownRefresh()') && js.includes('distance >= 72'), 'a top-of-feed pull gesture triggers refresh');
  assert.ok(css.includes('overscroll-behavior-y: auto') && css.includes('touch-action: pan-y'), 'the document keeps normal vertical scrolling and native overscroll');
  assert.ok(js.includes('function captureFeedAnchor()') && js.includes('restoreFeedAnchor(anchor)'), 'new posts retain the visible card and viewport offset');
  assert.ok(js.includes('before_id = beforeId') && js.includes('params.before_id = beforeId'), 'newer batches page by key without replacing the feed');
  assert.ok(!js.includes('hp.hidden = true'), 'primary Post stays available on empty and filtered feeds');
  assert.ok(css.includes('position: sticky; top: calc(var(--hdr-h) + var(--safe-t) + var(--strip-h))'), 'sort and refresh controls stay reachable under sticky header');
  assert.ok(css.includes('.cm-postfab {\n  position: fixed;') && css.includes('var(--dock-height, 66px) + var(--dock-gap, 14px) * 2'), 'Post action clears the shared dock and safe area');
  assert.ok(html.includes('class="cm-postfab cm-fab-hidden"'), 'floating Post starts hidden until the reader scrolls');
  assert.ok(js.includes("fab.classList.toggle('cm-fab-hidden', !scrolled)"), 'the fixed Post action appears only after scrolling');
  assert.ok(css.includes('.cm-score,.cm-cmt-pill span { white-space:nowrap;'), 'counts stay compact and never wrap');
});
