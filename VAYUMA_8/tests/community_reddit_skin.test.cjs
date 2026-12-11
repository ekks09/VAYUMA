'use strict';
/**
 * Community = Reddit anatomy, VAYUMA skin.
 *
 * The feed must keep Reddit's post-row system: left vote rail (up / score /
 * down), flair + meta line above an always-visible title, body/media, and a
 * single action bar (reactions + comments thread). Desktop is Reddit's
 * three-column home (communities nav | feed | about rail) on the pinned grid
 * tracks; below 600px the feed stacks first, PWA mobile-first. Surfaces are
 * VAYUMA dark-forest tokens; no unicode glyph characters anywhere.
 */
const { test } = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '..', 'vayuma');
const read = (p) => fs.readFileSync(path.join(root, p), 'utf8');

test('post rows follow Reddit anatomy end to end', () => {
  const page = read('farmer_community.php');
  assert.ok(page.includes('class="vc-post__title"'), 'title is always rendered');
  assert.ok(!/postHasPhoto.*<strong>/.test(page), 'title is never hidden behind photos');
  assert.ok(page.includes('class="vc-post__actions"'), 'single action bar wraps reactions + thread');
  assert.ok(page.includes("vayuma_svg_glyph('arrow-up')") && page.includes("vayuma_svg_glyph('arrow-down')"),
    'vote rail uses official sprite arrows');
  assert.ok(page.includes('class="vc-vote__score"'), 'score sits between the arrows');
  assert.ok(page.includes("vayuma_svg_glyph('comment')"), 'comments action uses the comment symbol');
});

test('feed sheet is the Reddit VAYUMA skin', () => {
  const css = read('assets/css/community-feed.css');
  assert.ok(css.includes('.vc-vote {') && css.includes('flex-direction: column'), 'vertical vote rail');
  assert.ok(css.includes('.vc-vote__btn .va-icon'), 'vote buttons sized for sprites');
  assert.ok(css.includes('.vc-post__title'), 'title style');
  assert.ok(css.includes('.vc-post__actions'), 'action bar style');
  assert.ok(css.includes('#68cf82') && css.includes('#F0A49C'), 'VAYUMA vote semantics: green up, coral down');
  assert.ok(/\.vc-feed-grid \.comm-post \{[^}]*border-radius: 4px/s.test(css), 'Reddit card radius');
  assert.ok(css.includes('.vc-flair--farmer') && css.includes('.vc-flair--cooperative'), 'flairs kept');
  assert.ok(css.includes('.vc-forums__tab'), 'topic tabs kept');
});

test('layout is one coherent grid: 3 columns desktop, feed-first mobile', () => {
  const social = read('assets/css/community-social.css');
  assert.ok(social.includes('grid-template-columns: minmax(210px, 248px) minmax(420px, 1fr) minmax(230px, 276px)'),
    'pinned three-column tracks');
  assert.ok(!social.includes('display: contents'), 'no display:contents scattering');
  assert.ok(social.includes('.vc-social-column {\n  grid-column: 2;'), 'feed column owns the center track');
  const mobile = social.slice(social.indexOf('@media (max-width: 600px)'));
  assert.ok(mobile.includes('order: -1'), 'feed stacks first on mobile');
  assert.ok(mobile.includes('grid-template-columns: minmax(0, 1fr)'), 'single column below 600px');
  const page = read('farmer_community.php');
  assert.ok(page.includes('community-social.css?v=4') && page.includes('community-feed.css?v=2'),
    'both sheets cache-busted for the redesign');
});

test('build rules hold on the community too: async locks, empty state, safe areas', () => {
  const page = read('farmer_community.php');
  assert.ok(page.includes('data-busy-label="Posting…"'), 'comment submits lock against double-taps');
  assert.ok(page.includes('vc-feed-empty'), 'empty feed is an active entry point');
  assert.ok(page.includes('Create a post') && page.includes('Browse circles'), 'empty state keeps real CTAs');
  const social = read('assets/css/community-social.css');
  assert.ok(social.includes('env(safe-area-inset-bottom)'), 'composer + dialog clear fixed bottom bars');
  assert.ok(social.includes('tnum') || read('assets/css/community-feed.css').includes('tabular-nums'),
    'vote/reaction counts use tabular numerals');
});
