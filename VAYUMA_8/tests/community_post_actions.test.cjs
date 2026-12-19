const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../vayuma');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');

test('post action sheet supports dismissal and save/share/copy feedback with rollback or queued retry', () => {
  const js = read('assets/js/community.js');
  const page = read('community.php');
  assert.match(js, /document\.addEventListener\('keydown',[\s\S]*?event\.key === 'Escape'/, 'Escape closes active overlays');
  assert.match(js, /document\.addEventListener\('click',[\s\S]*?closest\('\[data-close\]'\)/, 'backdrop and cancel close overlays');
  assert.match(js, /window\.addEventListener\('popstate',[\s\S]*?closeTopOverlay\(true\)/, 'browser history closes active overlay');
  assert.match(page, /id="cmPostMenu"[\s\S]*?data-close[\s\S]*?aria-label="Close menu"/, 'post menu has backdrop and close control');
  assert.match(js, /await navigator\.clipboard\.writeText\(url\.href\)/, 'copy waits for clipboard result');
  assert.match(js, /Select and copy the post link/, 'manual-copy fallback is reported honestly');
  assert.match(js, /\['offline', 'server'\]\.includes\(result\.error\.code\)[\s\S]*?outboxPush\(/,
    'transient offline/server save failures are retained for the profile-bound outbox retry');
  assert.match(js, /post\.saved = next;[\s\S]*?paint\(\);/,
    'optimistic saved state is shown only after durable enqueue succeeds');
  assert.match(js, /post\.saved = previous;\s*paint\(\);\s*toast\(/,
    'rejected saves roll back the optimistic state and report failure');
  assert.match(js, /This post wasn’t saved\. Please try again\./,
    'the fallback failure message remains clear and localized');
  assert.match(js, /Share sheet opened/, 'native share success is acknowledged');
});

test('uploaded image fallback validates a safe uploads URL and works in card/detail/lightbox', () => {
  const js = read('assets/js/community.js');
  assert.match(js, /function setCommunityImageFallback/);
  assert.match(js, /community_image\.php\?f=/);
  assert.match(js, /setCommunityImageFallback\(img, post\.image\.url/);
  assert.match(js, /proxyTried/);
});
