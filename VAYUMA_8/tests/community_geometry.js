//tests/community_geometry.js — Playwright geometry gates (spec §13.1).
// Requires BASE_URL + tests/auth.json (staging runtime). Not part of the
// node:test battery (no live server in CI-less runs).
const { chromium } = require('playwright');
const BASE = process.env.BASE || 'http://localhost:8080';
const NAV = process.env.NAV_SELECTOR || '.m-nav';
(async () => {
  const browser = await chromium.launch();
  let failed = 0;
  const check = (ok, msg) => { if (!ok) { failed++; console.error('FAIL:', msg); } else console.log('ok  :', msg); };
  for (const [w, h] of [[360, 800], [320, 568], [412, 915]]) {
    const ctx = await browser.newContext({ viewport: { width: w, height: h }, isMobile: true, hasTouch: true, deviceScaleFactor: 2, storageState: 'tests/auth.json' });
    const page = await ctx.newPage();
    const errors = []; page.on('console', m => m.type() === 'error' && errors.push(m.text())); page.on('pageerror', e => errors.push(String(e)));
    await page.goto(BASE + '/community/'); await page.waitForSelector('.cm-card, .cm-skeleton');
    await page.waitForSelector('.cm-card', { timeout: 4000 });
    const r = await page.evaluate((NAV) => {
      const rect = e => e.getBoundingClientRect();
      const pills = [...document.querySelectorAll('.cm-pill')];
      const strip = document.querySelector('.cm-strip');
      const card = document.querySelector('.cm-card');
      const tops = pills.map(p => Math.round(rect(p).top));
      const hits = [...document.querySelectorAll('.cm-card .cm-actions button')].map(b => ({ w: rect(b).width, h: rect(b).height }));
      const nav = document.querySelector(NAV);
      const cardRect = rect(card);
      return {
        noHScroll: document.documentElement.scrollWidth <= innerWidth,
        pillCount: pills.length, sameRow: Math.max(...tops) - Math.min(...tops) <= 1,
        stripScrolls: strip.scrollWidth > strip.clientWidth, stripOverflowY: getComputedStyle(strip).overflowY,
        firstCardTop: cardRect.top, emptyMsg: /no posts yet/i.test(document.body.innerText),
        smallTargets: hits.filter(x => x.w < 36 || x.h < 36).length,
        imgNoDims: [...document.querySelectorAll('.cm-card img')].filter(i => !i.getAttribute('width') || !i.getAttribute('height')).length,
        fabVisible: [...document.querySelectorAll('.vayuma-fab, [data-vayuma-fab]')].some(e => getComputedStyle(e).display !== 'none' && rect(e).width > 0),
        navTop: nav ? rect(nav).top : null,
      };
    }, NAV);
    check(r.noHScroll, `${w}x${h} no horizontal page scroll`);
    check(r.pillCount >= 8 && r.sameRow, `${w}x${h} circle pills on one row (${r.pillCount})`);
    check(r.stripScrolls && r.stripOverflowY !== 'visible', `${w}x${h} strip scrolls horizontally`);
    check(r.firstCardTop <= 150, `${w}x${h} first card top <= 150 (is ${Math.round(r.firstCardTop)})`);
    check(!r.emptyMsg, `${w}x${h} no empty-state message`);
    check(r.smallTargets === 0, `${w}x${h} action buttons >= 36px`);
    check(r.imgNoDims === 0, `${w}x${h} all images have width/height`);
    check(!r.fabVisible, `${w}x${h} AI shield hidden on community`);
    await page.evaluate(() => window.scrollTo(0, 1800)); await page.waitForTimeout(500);
    // a button is allowed to scroll *under* the nav, but the end-of-list padding must clear it:
    await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight)); await page.waitForTimeout(800);
    const lastClear = await page.evaluate((NAV) => { const nav = document.querySelector(NAV); const cards = document.querySelectorAll('.cm-card');
      const last = cards[cards.length - 1].querySelector('.cm-actions').getBoundingClientRect(); return !nav || last.bottom <= nav.getBoundingClientRect().top; }, NAV);
    check(lastClear, `${w}x${h} last card actions clear the bottom nav`);
    check(errors.length === 0, `${w}x${h} no console errors ${errors.join(' | ')}`);
    await ctx.close();
  }
  await browser.close(); process.exit(failed ? 1 : 0);
})();
