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

function makePost(id, over = {}) {
  return Object.assign({
    id, type: 'vc_guide', flair: 'guide',
    circle: { slug: 'maize', name: 'Maize', accent: '#34D399' },
    author: { id: 9, handle: 'vayuma_vc', display_name: 'VAYUMA', is_official: true, is_following: false },
    county: null, title: 'Planting windows ' + id, body: 'Body text for post ' + id,
    image: null, source: null, score: 0, my_vote: 0, comment_count: 0, saved: false,
    display_time: 'Field Guide', created_at: '2026-12-13 10:00:00', risk_tier: 'A', badges: [],
  }, over);
}

function bootJson(posts) {
  return JSON.stringify({
    profile: { id: 1, handle: 'tester', display_name: 'Tester', county: 'Nakuru', lang: 'en', data_saver: false, is_official: false, handle_dismissals: 0 },
    circles: [{ slug: 'maize', name: 'Maize', description: '', accent: '#34D399', member_count: 5 }],
    joined: [], muted: [], csrf: 'tok', lang: 'en',
    feed: { posts, next_cursor: 'c1', tab: 'foryou' },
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

function runScenario(name, { bootPosts, fetchImpl, interact, guest }) {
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
      resolve({ name, cards, errors });
    }, 250);
  });
}

const okJson = (obj) => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve(obj) });

(async () => {
  const scenarios = {
    // 1. healthy: boot page of 3 + live pages of 3
    healthy: {
      bootPosts: [makePost(1), makePost(2), makePost(3)],
      fetchImpl: (url) => okJson({ ok: true, data: { posts: [makePost(4), makePost(5), makePost(6)], next_cursor: 'c2', tab: 'foryou', boot: { have: 50000, target: 50000 } } }),
    },
    // 2. one-post pages (the user symptom)
    onePer: {
      bootPosts: [makePost(1)],
      fetchImpl: (url) => okJson({ ok: true, data: { posts: [makePost(2)], next_cursor: 'c2', tab: 'foryou', boot: { have: 50000, target: 50000 } } }),
    },
    // 3. malformed post in the middle (crash hunt)
    malformed: {
      bootPosts: [makePost(1), makePost(2, { author: null }), makePost(3)],
      fetchImpl: () => okJson({ ok: true, data: { posts: [], next_cursor: null, tab: 'foryou' } }),
    },
    // 4. server answers HTML (fatal page) — res.json() fails
    htmlResp: {
      bootPosts: [makePost(1)],
      fetchImpl: () => Promise.resolve({ ok: false, status: 500, json: () => Promise.reject(new Error('bad json')) }),
    },
    // 5. network reject while navigator.onLine true
    netFail: {
      bootPosts: [makePost(1)],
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
  const bad = results.filter((r) => r.errors.length > 0);
  if (bad.length) {
    console.error('FAIL: client errors in ' + bad.map((r) => r.name).join(', '));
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
