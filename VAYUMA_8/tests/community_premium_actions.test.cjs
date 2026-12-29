/* STATIC contract tests for the Community post actions and navigation labels.
 * These read source text. They do not run the page, so they prove wiring, not behaviour.
 * Browser behaviour is covered separately (or reported as not validated). */
'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '..', 'vayuma');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');

test('navigation labels: tabs are For You, Following, My Posts; filters are All, Crops, Livestock, Kenya', () => {
  const js = read('assets/js/community.js');
  assert.match(js, /addPill\(t\('for_you'\), state\.tab === 'foryou'/);
  assert.match(js, /addPill\(t\('me'\), state\.tab === 'me'/);
  assert.match(js, /me: 'My Posts'/, 'English label for the Me tab is My Posts');
  assert.match(js, /addPill\(t\('all'\), state\.filter === 'all'/);
  assert.match(js, /addPill\(t\('kenya'\), state\.filter === 'kenya'/);
  assert.match(js, /group\) p\.dataset\.group = group/, 'tabs and filters carry a group marker');
});

test('owner delete: shown only for own numeric posts, confirmed before any request, feed updated after success', () => {
  const js = read('assets/js/community.js');
  assert.match(js, /function isOwnPost\(post\)[\s\S]*?post\.author\.handle === boot\.profile\.handle[\s\S]*?numericId\(post\)/,
    'ownership test compares the viewer handle and needs a numeric id');
  assert.match(js, /if \(isOwnPost\(post\)\) row\(t\('delete_post'\)/, 'Delete row is gated by isOwnPost');
  const confirm = js.slice(js.indexOf('function confirmDeletePost'), js.indexOf('function reportFlow'));
  assert.match(confirm, /t\('delete_confirm'\)/, 'confirmation text is shown first');
  assert.match(confirm, /api\('delete_post\.php', \{ id: Number\(post\.id\) \}, 'POST'\)/, 'request sends the numeric id');
  assert.ok(confirm.indexOf('t(\'delete_confirm\')') < confirm.indexOf("api('delete_post.php'"), 'confirmation precedes the request');
  assert.match(confirm, /if \(go\.disabled\) return;/, 'duplicate submission is prevented');
  assert.match(confirm, /if \(result && result\.ok\)[\s\S]*?remove\(\)/, 'card removed only after server success');
});

test('research cards: contextual More menu with Not Interested (persisted), source link and report', () => {
  const js = read('assets/js/community.js');
  assert.match(js, /if \(String\(post\.source_id \|\| ''\)\.startsWith\('research:'\)\) \{ openResearchMenu\(post\)/,
    'openPostMenu routes research cards to their own menu');
  const research = js.slice(js.indexOf('function openResearchMenu'), js.indexOf('function hideResearchPost'));
  assert.match(research, /t\('not_interested'\)/);
  assert.match(research, /https:\\\/\\\//, 'source link is offered only for https URLs');
  assert.match(research, /noopener/);
  const hide = js.slice(js.indexOf('async function hideResearchPost'), js.indexOf('function confirmDeletePost'));
  assert.match(hide, /api\('hide_post\.php', body, 'POST'\)/, 'Not Interested is persisted through hide_post.php');
  assert.match(hide, /hide: false/, 'Not Interested can be undone');
  assert.doesNotMatch(hide, /localStorage/, 'no client-only preference store');
});

test('no fabricated recommendation controls: Interested and Show more like this are not offered', () => {
  const js = read('assets/js/community.js');
  assert.doesNotMatch(js, /Show me more like this|show_more_like|not_interested_reason/i);
});

test('asset versions: script and stylesheet are cache-busted and the pinned tests match', () => {
  const page = read('community.php');
  assert.ok(page.includes('assets/js/community.js?v=community-25'));
  assert.ok(page.includes('assets/css/community.css?v=community-21'));
});
