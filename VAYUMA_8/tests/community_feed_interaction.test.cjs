'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require('jsdom');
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
  assert.match(js, /\$\('#cmRefreshBtn'\)\.addEventListener\('click', refreshFeedManually\)/,
    'the toolbar refresh remains a feed-only update control');
  assert.match(js, /function enablePullDownRefresh\(\)[\s\S]*?distance >= 72/);
  assert.match(js, /const shouldRefresh = tracking && distance >= 72 && atTop\(\)[\s\S]*?if \(shouldRefresh\) refreshFeedManually\(\)/,
    'a deliberate mobile pull checks for new posts without navigating or losing the reader position');
  assert.match(js, /if \(state\.loading\) \{\s*manualRefreshBusy = false/,
    'manual toolbar refresh handles concurrent feed work rather than racing its cursor');
  const rootBlock = (css.match(/html:has\(body\.community-route\) \{[^}]*\}/) || [])[0];
  assert.ok(rootBlock, 'the Community root scrollport block exists');
  assert.match(rootBlock, /overflow-y: auto !important;/,
    'Community enables native vertical document scrolling inside the PWA');
  assert.ok(!rootBlock.replace(/\/\*[\s\S]*?\*\//g, '').includes('-webkit-overflow-scrolling'),
    'the root must not opt into the legacy WebKit momentum scroller that freezes touch scrolling');
  assert.match(css, /body\.community-route[\s\S]*?overflow-y: visible !important[\s\S]*?touch-action: auto;/,
    'the body does not create a competing scrollport or block the category strip gesture axis');
  assert.match(css, /\.cm-strip\s*\{[\s\S]*?overflow-x:auto;overflow-y:hidden;/,
    'category pills retain their dedicated horizontal native touch scroller');
  assert.match(css, /overscroll-behavior-y: contain/,
    'Community retains its app-style pull boundary while the custom feed refresh remains active');
  assert.ok(css.includes('position: sticky; top: calc(var(--hdr-h) + var(--safe-t) + var(--strip-h))'));
  assert.match(js, /top:calc\(var\(--hdr-h,56px\) \+ var\(--strip-h,48px\) \+ 48px/,
    'the floating count is placed below the stationary header stack');
  assert.ok(html.includes('id="cmPostFab"'), 'dedicated Post action remains available');
});

test('pull gesture only refreshes after a deliberate vertical pull at the top and always resets', () => {
  const source=read('assets/js/community.js');
  const start=source.indexOf('(function enablePullDownRefresh() {');
  const end=source.indexOf('\n})();',start);
  assert.ok(start>=0 && end>start,'the production pull handler is present');
  const dom=new JSDOM('<div id="cmPullHint"><span id="cmPullHintText"></span></div><div id="cm-feed"></div>',
    {runScripts:'outside-only',url:'https://vayuma.test/community.php'});
  const w=dom.window;
  const hint=w.document.querySelector('#cmPullHint');
  const feed=w.document.querySelector('#cm-feed');
  let refreshes=0;
  Object.defineProperty(w,'scrollY',{value:0,writable:true});
  w.$=(selector)=>w.document.querySelector(selector);
  w.t=(key)=>key;
  w.state={loading:false};
  w.manualRefreshBusy=false;
  w.refreshFeedManually=()=>{refreshes++;};
  w.eval(source.slice(start,end+5));
  const handlerSrc=source.slice(start,end+5);
  const handlerCode=handlerSrc.replace(/\/\*[\s\S]*?\*\//g,'').replace(/\/\/[^\n]*/g,'');
  assert.ok(!handlerCode.includes('preventDefault'),
    'the pull handler never cancels touch events — cancelling a touchmove poisons the whole gesture and blocks scrolling');
  assert.match(handlerSrc, /addEventListener\('touchmove', \(event\) => \{[\s\S]*?\}, \{ passive: true \}\)/,
    'the touchmove listener stays passive so the browser always owns scrolling');
  assert.match(handlerSrc, /const atTop = \(\) => \(window\.scrollY \|\| 0\) <= 1/,
    'pull-to-refresh arms only at the very top with tolerance for sub-pixel scroll offsets');
  const touch=(type,x,y,target=feed)=>{
    const event=new w.Event(type,{bubbles:true,cancelable:true});
    if(type==='touchstart'||type==='touchmove') Object.defineProperty(event,'touches',{value:[{clientX:x,clientY:y}]});
    (type==='touchend'||type==='touchcancel'?w.document:target).dispatchEvent(event);
    return event;
  };

  touch('touchstart',100,100); const ordinary=touch('touchmove',102,140); touch('touchend');
  assert.equal(ordinary.defaultPrevented,false,'ordinary vertical movement remains native scrolling');
  assert.equal(refreshes,0,'sub-threshold movement does not refresh');
  assert.equal(hint.classList.contains('is-pulling'),false,'release clears the pull indicator');

  touch('touchstart',100,100); const deliberate=touch('touchmove',101,180); touch('touchend');
  assert.equal(deliberate.defaultPrevented,false,'even the 72px deliberate top pull never cancels the touch');
  assert.equal(refreshes,1,'deliberate pull preserves the feed-only refresh action');
  assert.equal(hint.classList.contains('is-pulling'),false,'completed refresh releases gesture state');

  touch('touchstart',100,100); const horizontal=touch('touchmove',180,108); touch('touchend');
  assert.equal(horizontal.defaultPrevented,false,'horizontal category gestures are not captured');
  assert.equal(refreshes,1);

  w.scrollY=0; touch('touchstart',100,100); touch('touchmove',101,180);
  w.scrollY=36; const scrolledMid=touch('touchmove',101,240); touch('touchend');
  assert.equal(scrolledMid.defaultPrevented,false,'a gesture that starts scrolling is never cancelled');
  assert.equal(hint.classList.contains('is-pulling'),false,'the indicator stands down once the document scrolls');
  assert.equal(refreshes,1,'a pull that turned into real scrolling does not refresh');

  w.scrollY=20; touch('touchstart',100,100); touch('touchmove',100,190); touch('touchend');
  assert.equal(refreshes,1,'pull gesture is inactive while the document is already scrolled');
  w.scrollY=0; w.state.loading=true;
  touch('touchstart',100,100); touch('touchmove',100,190); touch('touchcancel');
  assert.equal(refreshes,1,'feed work and cancelled gestures cannot trigger refresh');
  assert.equal(hint.classList.contains('is-pulling'),false,'cancel always clears visual state');
  dom.window.close();
});
