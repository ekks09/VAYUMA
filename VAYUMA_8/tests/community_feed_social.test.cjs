'use strict';
// 2026-12-13 (user order: the Community feed must look like X or Reddit).
// Avatar-first cards: author avatar leads every post, display name on top,
// r/circle + @handle on the sub line — the social layout signature both
// platforms share. Votes/comments/save/share rows stay as built.
const fs = require('fs');
const path = require('path');
const test = require('node:test');
const assert = require('node:assert');
const root = path.resolve(__dirname, '..', 'vayuma');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');

test('feed cards are avatar-first like X/Reddit', () => {
  const js = read('assets/js/community.js');
  // 2026-12-19: external source cards show the source name in the avatar;
  // profile-backed cards still lead with the author handle.
  assert.ok(js.includes("avatarNode(hasProfile ? post.author.handle : post.author.display_name, post.author.is_official, 32)"), 'author avatar leads the card');
  assert.ok(js.includes('const hasProfile = !!post.author.handle && !post.author.is_external;'), 'external sources are not treated as profiles');
  assert.ok(js.includes("el('span', 'cm-name', post.author.display_name || post.author.handle)"), 'display name on top');
  assert.ok(js.includes("el('div', 'cm-who__sub')"), 'sub line for r/circle + @handle');
  // Pin override 2026-12-14 (user: "Kill the Reddit-inspired r/ presentation"):
  // the sub line keeps the circle NAME without the subreddit prefix.
  assert.ok(!js.includes("'r/' +"), 'no r/ prefix anywhere');
  assert.ok(js.includes("'@' + post.author.handle"), 'handle line kept');
});

test('social chrome: votes, comments, save, share, follow', () => {
  const js = read('assets/js/community.js');
  for (const pin of ['arrow-big-up', 'arrow-big-down', 'message-square', 'bookmark', 'share-2', 'cm-follow']) {
    assert.ok(js.includes(pin), pin + ' present');
  }
  const css = read('assets/css/community.css');
  assert.ok(css.includes('.cm-meta__avatar'), 'avatar styles');
  assert.ok(css.includes('.cm-who__sub'), 'sub-line styles');
  assert.ok(css.includes('.cm-name'), 'display-name styles');
});
