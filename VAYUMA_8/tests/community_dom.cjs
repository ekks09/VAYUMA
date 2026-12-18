// Community DOM harness (2026-12-13 user report: "says offline, one post per
// page, overlaps the posting UI, then crashes"). Runs the REAL community.js
// against the REAL community.php shell with stubbed fetch — so client-side
// crashes and misbehaviour reproduce in the sandbox where no DB exists.
// Usage: node tests/community_dom.cjs [scenario]   (default: all)
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const root = path.join(__dirname, '..', 'vayuma');
const htmlRaw = fs.readFileSync(path.join(root, 'community.php'), 'utf8');
const jsSrc = fs.readFileSync(path.join(root, 'assets/js/community.js'), 'utf8');

function postKey(id) { return Number(id).toString(16).padStart(16, '0'); }
function makePost(id, over = {}) {
  // Match api/community/feed.php's allowlisted artifact shape: `post_key` is
  // the identity; legacy integer `id`, author and nested circle are not required.
  return Object.assign({
    post_key: postKey(id), circle_slug: 'maize', desk_label: 'VAYUMA Desk',
    title: 'Planting windows ' + id, summary: 'Body text for post ' + id,
    body_paragraphs: ['Body text for post ' + id], image_path: '', image_alt: '',
    score: 0, user_vote: 0, comment_count: 0, bookmarked: 0,
    published_at: '2026-12-13 10:00:00',
  }, over);
}

function bootJson(posts) {
  return JSON.stringify({
    profile: { id: 1, handle: 'tester', display_name: 'Tester', county: 'Nakuru', lang: 'en', data_saver: false, is_official: false, handle_dismissals: 0 },
    circles: [{ slug: 'maize', name: 'Maize', description: '', accent: '#34D399', member_count: 5 }],
    joined: [], muted: [], csrf: 'tok', lang: 'en',
    feed: {
      posts, next_cursor: posts.length ? posts[posts.length - 1].post_key : '', has_more: true,
      since_ts: '2026-12-13 10:00:00', since_seq: postKey(100), pool_version: 'dom-fixture',
      session_nonce: 'dom-session-00000001', tab: 'foryou',
    },
    view: 'feed',
  });
}

function buildDom(bootJsonStr) {
  // strip the PHP page down to its HTML shell
  let html = htmlRaw
    .replace(/<\?php[\s\S]*?\?>/g, '')
    .replace(/<script type="application\/json" id="boot">[\s\S]*?<\/script>/,
             '<script type="application/json" id="boot">' + bootJsonStr + '</script>');
  const dom = new JSDOM(html, {
    url: 'https://vayuma.test/community.php',
    runScripts: 'outside-only',
    pretendToBeVisual: true,
  });
  const w = dom.window;
  w.IntersectionObserver = class { constructor(cb) { this.cb = cb; } observe() {} disconnect() {} unobserve() {} };
  w.matchMedia = w.matchMedia || (() => ({ matches: false, addListener() {}, removeListener() {} }));
  w.scrollTo = () => {};
  return dom;
}

function runScenario(name, { bootPosts, fetchImpl, interact, guest, expectedCards, expectedErrcards, expectedOffline, expectedCardsAfterPoll }) {
  return new Promise((resolve) => {
    const dom = buildDom(bootJson(bootPosts));
    const w = dom.window;
    const errors = [];
    w.addEventListener('error', (e) => errors.push('window.onerror: ' + (e.error && e.error.stack || e.message)));
    w.fetch = fetchImpl;
    const origError = w.console.error;
    w.console.error = (...a) => { errors.push('console.error: ' + a.map(String).join(' ')); };
    w.console.warn = () => {};
    w.console.log = () => {};
    try {
      // classic execution of the module body (no imports in the file)
      w.eval(jsSrc);
    } catch (e) {
      errors.push('EVAL THREW: ' + e.stack.split('\n').slice(0, 3).join(' | '));
    }
    if (guest) {
      try { w.eval("boot.profile = null;"); } catch (e) { errors.push('guest tweak: ' + e.message); }
    }
    if (interact) {
      setTimeout(() => { try { interact(w); } catch (e) { errors.push('INTERACT THREW: ' + (e.stack || e.message).split('\n').slice(0, 2).join(' | ')); } }, 50);
    }
    setTimeout(() => {
      const feed = w.document.getElementById('cmFeed');
      const cards = feed ? feed.querySelectorAll('.cm-card').length : -1;
      const offline = w.document.getElementById('cmOffline');
      const offlineShown = offline && !offline.hidden;
      const errcard = feed ? feed.querySelectorAll('.cm-errcard').length : -1;
      const comp = w.document.getElementById('cmComposer');
      const compOpen = comp && !comp.hidden;
      console.log(`--- ${name}`);
      console.log(`    cards painted: ${cards}, errcards: ${errcard}, offline strip: ${!!offlineShown}, composer open: ${!!compOpen}, errors: ${errors.length}`);
      for (const e of errors.slice(0, 4)) console.log('    ' + e.slice(0, 220));
      resolve({ name, cards, errcards: errcard, offline: !!offlineShown,
        cardsAfterPoll: Number(w.document.body.dataset.cardsAfterPoll), expectedCards, expectedErrcards,
        expectedOffline, expectedCardsAfterPoll, errors });
    }, 250);
  });
}

const okJson = (obj) => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve(obj) });

(async () => {
  const scenarios = {
    // 1. healthy: boot page of 3 + live pages of 3
    healthy: {
      bootPosts: [makePost(1), makePost(2), makePost(3)], expectedCards: 3,
      fetchImpl: (url) => okJson({ ok: true, data: { posts: [makePost(4), makePost(5), makePost(6)], next_cursor: postKey(6), has_more: false, tab: 'foryou' } }),
    },
    // 2. one-post pages (the user symptom)
    onePer: {
      bootPosts: [makePost(1)], expectedCards: 1,
      fetchImpl: (url) => okJson({ ok: true, data: { posts: [makePost(2)], next_cursor: postKey(2), has_more: false, tab: 'foryou' } }),
    },
    // 3. malformed post in the middle (crash hunt)
    newPosts: {
      bootPosts: [makePost(10), makePost(11)], expectedCards: 4, expectedCardsAfterPoll: 2,
      fetchImpl: (url) => {
        const request = new URL(String(url), 'https://vayuma.test');
        if (request.searchParams.get('poll') === '1') return okJson({ ok: true, data: {
          new_count: 2, since_ts: '2026-12-13 10:00:00', since_seq: postKey(11),
          pool_version: 'dom-fixture', session_nonce: 'dom-session-00000001',
        } });
        if (request.searchParams.get('include_posts') === '1') return okJson({ ok: true, data: {
          posts: [makePost(12), makePost(13)], new_count: 2, new_has_more: false,
          new_cursor: postKey(13), since_ts: '2026-12-13 10:01:00', since_seq: postKey(13),
        } });
        return okJson({ ok: true, data: { posts: [], next_cursor: null, has_more: false } });
      },
      interact: (w) => {
        w.dispatchEvent(new w.Event('focus'));
        setTimeout(() => {
          w.document.body.dataset.cardsAfterPoll = String(w.document.querySelectorAll('#cmFeed .cm-card').length);
          const pill = w.document.querySelector('.cm-newposts');
          if (pill && !pill.hidden) pill.click();
        }, 30);
      },
    },
    malformed: {
      expectedCards: 3,
      // Force the real feed-response paint path. The valid-key rows with
      // missing author/circle are normalized; a row without post_key is
      // skipped without preventing subsequent valid records from rendering.
      bootPosts: [],
      fetchImpl: () => okJson({ ok: true, data: {
        posts: [makePost(1), makePost(2, { author: null, circle_slug: '' }), makePost(3, { post_key: null }), makePost(4)],
        next_cursor: null, has_more: false, since_ts: '2026-12-13 10:00:00', since_seq: postKey(4),
      } }),
    },
    // 4. server answers HTML (fatal page) — res.json() fails
    htmlResp: {
      bootPosts: [], expectedCards: 0, expectedErrcards: 1, expectedOffline: false,
      fetchImpl: () => Promise.resolve({ ok: false, status: 500, json: () => Promise.reject(new Error('bad json')) }),
    },
    // 5. network reject while navigator.onLine true
    netFail: {
      bootPosts: [], expectedCards: 0, expectedErrcards: 1, expectedOffline: true,
      fetchImpl: () => Promise.reject(new TypeError('Failed to fetch')),
    },
  };
  // ---- interaction scenarios (composer, search paint, detail) ----
  await runScenario('composer', {
    bootPosts: [makePost(1)],
    fetchImpl: (url, opts) => {
      const u = String(url);
      if (u.includes('create_post.php')) return okJson({ ok: true, data: { id: 77 } });
      return okJson({ ok: true, data: { posts: [], next_cursor: null, tab: 'foryou' } });
    },
    interact: (w) => { w.document.getElementById('cmPostBtn').click(); },
  });
  await runScenario('composerGuest', {
    bootPosts: [makePost(1)],
    fetchImpl: () => okJson({ ok: true, data: {} }),
    guest: true,
    interact: (w) => { w.document.getElementById('cmPostBtn').click(); },
  });
  // full-shape post (image + source with null innards) must not crash
  await runScenario('fullShape', {
    bootPosts: [makePost(1, {
      image: { url: 'https://img/x.jpg', w: null, h: null, color: null, kind: null, credit: null },
      source: { name: 'KALRO', title: null, url: null, license: null, year: null },
      county: 'Nakuru', flair: 'tip', badges: ['recap', 'pending_review'],
    })],
    fetchImpl: () => okJson({ ok: true, data: { posts: [makePost(2, { author: undefined })], next_cursor: null } }),
  });
  // undefined author (not just null) mid-list
  await runScenario('undefAuthor', {
    bootPosts: [makePost(1), makePost(2, { author: undefined }), makePost(3)],
    fetchImpl: () => okJson({ ok: true, data: { posts: [], next_cursor: null } }),
  });

  const only = process.argv[2];
  const results = [];
  for (const [name, cfg] of Object.entries(scenarios)) {
    if (only && only !== name) continue;
    results.push(await runScenario(name, cfg));
  }
  // hard gate: any uncaught client error fails the run (2026-12-13 crash class)
  const bad = results.filter((r) => r.errors.length > 0
    || (r.expectedCards !== undefined && r.cards !== r.expectedCards)
    || (r.expectedErrcards !== undefined && r.errcards !== r.expectedErrcards)
    || (r.expectedOffline !== undefined && r.offline !== r.expectedOffline)
    || (r.expectedCardsAfterPoll !== undefined && r.cardsAfterPoll !== r.expectedCardsAfterPoll));
  if (bad.length) {
    console.error('FAIL: Community DOM scenarios did not meet their expected paint/offline contracts: '
      + bad.map((r) => `${r.name} (cards=${r.cards}, errors=${r.errors.length})`).join(', '));
    process.exit(1);
  }
  const malformed = results.find((r) => r.name === 'malformed');
  if (malformed && malformed.cards < 2) {
    console.error('FAIL: malformed post stopped the paint loop (cards=' + malformed.cards + ')');
    process.exit(1);
  }
  console.log('community_dom: OK');
  process.exit(0);
})();
