'use strict';
/*
 * The reddit-era community code stays deleted.
 *
 * VAYUMA_8/docs/COMMUNITY_BUILD_LOG.md decision row 4 listed lib/community_reddit.php and
 * assets/js/community-reddit.js among the old community files to drop. Both were still in the
 * tree on 2026-12-24 with no includer: no PHP require/include, no <script src>, nothing in
 * sw.js's precache list. A dead template that five structural tests read directly is the worst
 * kind of green — it reports the affordance exists while no member can reach it.
 *
 * This suite pins the teardown itself, and pins the same product intent against the code that
 * actually renders, so deleting the files did not quietly delete the coverage.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { execSync } = require('node:child_process');

const app = path.resolve(__dirname, '../vayuma');
const repo = path.resolve(__dirname, '../..');
const read = (rel) => fs.readFileSync(path.join(app, rel), 'utf8');

const GONE = ['lib/community_reddit.php', 'assets/js/community-reddit.js'];

test('the reddit-era files are gone, and nothing still points at them', () => {
  for (const rel of GONE) {
    assert.ok(!fs.existsSync(path.join(app, rel)), `${rel} should have been deleted`);
  }
  // Every remaining mention must be prose (build log, test comments), never a load.
  const hits = execSync(
    'grep -rn "community_reddit\\|community-reddit" . '
    + '--exclude-dir=.git --exclude-dir=node_modules --exclude-dir=vendor --exclude-dir=design '
    + '|| true', { cwd: repo, encoding: 'utf8' }
  ).trim().split('\n').filter((line) => line && !line.includes('tests/community_reddit_teardown.test.cjs'));
  // This file names the deleted paths on purpose; every other hit must be prose.
  for (const line of hits) {
    assert.doesNotMatch(line, /\b(require|include)(_once)?\s*\(?\s*['"][^'"]*community_reddit/, `still included: ${line}`);
    assert.doesNotMatch(line, /<script[^>]*community-reddit/, `still loaded in a page: ${line}`);
    assert.doesNotMatch(line, /['"]assets\/js\/community-reddit\.js['"]/, `still precached: ${line}`);
  }
  assert.ok(hits.length > 0, 'the decision and its history should still be documented');
});

test('the affordances the deleted pins asserted still exist in the live feed', () => {
  const js = read('assets/js/community.js');
  const css = read('assets/css/community.css');
  const vote = read('api/community/vote.php');
  // premium_craft_audit pinned a vote pill; social_store_audit pinned author/topic metadata;
  // storefront_staff_flows pinned a voting control; value_chain_community pinned the comment
  // drawer and share. All four are rendered by the feed-first rebuild.
  assert.ok(js.includes("el('div', 'cm-vote')"), 'vote pill');
  assert.ok(css.includes('.cm-card{'), 'flat feed card');
  assert.ok(js.includes("el('span', 'cm-name'"), 'author in metadata');
  assert.ok(js.includes("el('a', 'cm-circle-link'"), 'circle badge');
  assert.ok(js.includes("el('div', 'cm-commenttree')"), 'nested comment drawer');
  assert.ok(js.includes('sharePost(post)'), 'share action');
  // The vote contract the endpoints depend on, which the legacy form used to stand in for.
  assert.ok(/direction/.test(js) && /client_mutation_id/.test(js), 'votes send direction + idempotency id');
  assert.ok(vote.includes("['up', 'down', 'clear']"), 'vote.php still accepts all three directions');
});

test('the service worker never precached the deleted script', () => {
  const sw = read('sw.js');
  assert.doesNotMatch(sw, /community-reddit/, 'no stale precache entry');
});
