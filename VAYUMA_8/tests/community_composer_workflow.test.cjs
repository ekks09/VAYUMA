// T28 — community posting & content workflow (2026-12-12): the composer must be
// "Image + Tweet" simple (one text box + photo + circle, title derived), the
// server must accept short text OR a photo, photos must rotate EXIF corners
// correctly and feed the dominant-color plate, and the seed visual system must
// mix real photos with generated card art (fixing 81-images-for-50k-posts).
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const zlib = require('node:zlib');

const ROOT = path.resolve(__dirname, '..');
function read(p) { return fs.readFileSync(path.join(ROOT, p), 'utf8'); }

// PIN OVERRIDE (2026-12-13, user-ordered composer strip-down): the circle
// picker, category pills, flair picker, title field and the "Add a title or
// flair" toggle are REMOVED from the UI — posting is photo + caption only and
// the server derives the title + auto-tags the feed. The old pins asserted the
// removed picker elements, so they are replaced with pins for the new layout.
test('photo + caption composer: no circles/flair/title, derived title, paste & drop', () => {
  const page = read('vayuma/community.php');
  const body = page.indexOf('id="cmComposerBody"');
  const photoRow = page.indexOf('id="cmComposerPhotoRow"');
  assert.ok(body > -1 && photoRow > -1, 'caption box + photo row exist');
  assert.ok(photoRow < body, 'photo buttons come first (upload-first order)');
  assert.ok(!page.includes('id="cmComposerCircles"'), 'circle picker removed');
  assert.ok(!page.includes('id="cmComposerTypes"'), 'flair picker removed');
  assert.ok(!page.includes('id="cmComposerMore"'), 'title/flair toggle removed');
  assert.ok(!page.includes('id="cmComposerTitle"'), 'title field removed');
  assert.ok(page.includes('id="cmComposerProgress"'), 'upload progress bar');
  assert.ok(page.includes('Take Photo') && page.includes('Gallery'), 'two clear photo tap buttons');
  assert.ok(page.includes('capture="environment"'), 'camera button captures live');
  assert.ok(page.includes('maxlength="500"'), 'caption capped at 500 chars');
  assert.ok(page.includes("Share what's happening on your farm..."), 'spec caption placeholder');

  const js = read('vayuma/assets/js/community.js');
  assert.ok(js.includes('function derivedTitle()'), 'client auto-title');
  assert.ok(js.includes('acceptImageFile'), 'shared image acceptor');
  assert.ok(js.includes("addEventListener('paste'"), 'paste-to-attach photo');
  assert.ok(js.includes("addEventListener('drop'"), 'drag-and-drop photo');
  assert.ok(js.includes("body.value.trim().length > 0 || compressedBlob"),
    'validation: any text OR any photo is enough');
  assert.ok(js.includes('fd.append(\'title\', derivedTitle())'), 'derived title is posted');
  assert.ok(!js.includes('chosenCircle'), 'no circle requirement anywhere');
  assert.ok(js.includes('toggleInlineComments'), 'every post gets an inline comments section');
  assert.ok(js.includes('renderEndModule'), 'keep-exploring end-of-feed module');
});

test('feed health: offline strip is factual, boot fallback + endless cursor live', () => {
  const js = read('vayuma/assets/js/community.js');
  // PIN OVERRIDE 2026-12-13 (user: "it openly says offline" while loading):
  // the banner is now connection language and fires ONLY on a failed request —
  // navigator.onLine reported false under proxied webviews while fetch worked.
  assert.ok(js.includes("Connection problem"), 'offline banner is connection language');
  assert.ok(js.includes("j.error.code === 'offline'"), 'offline = factual fetch failure');
  assert.ok(js.includes('boot.feed.posts.length > 0'),
    'empty boot feed falls through to a live fetch (no trapped empty screen)');
  assert.ok(js.includes('renderFeed(true)'), 'sentinel keeps appending pages');
  const api = read('vayuma/api/community/create_post.php');
  assert.ok(!api.includes('Choose a circle.'), 'posting is never blocked by a circle picker');
  assert.ok(api.includes("'$circle = 'general'") || api.includes("$circle = 'general'"), 'untagged posts land in general');
  assert.ok(api.includes('kwMap') || api.includes('maize'), 'keyword auto-tag');
  const sql = read('vayuma/database/migrations/2026_12_community_general_circle.sql');
  assert.ok(sql.includes("('general', 'General'"), 'general circle seeded');
  assert.ok(sql.includes('ON DUPLICATE KEY UPDATE'), 'seed is idempotent');
});

test('create_post: short text or photo accepted, EXIF corners fixed, color plate', () => {
  const api = read('vayuma/api/community/create_post.php');
  assert.ok(api.includes('Say something — text or a photo.'), 'empty input rejected');
  assert.ok(!api.includes('Title needs 10-180 characters.'), 'old title gate removed');
  assert.ok(!/mb_strlen\(\$derived\) < 10 && !\$hasImage/.test(api),
    'short text is still valid (tweet-sized posts)');
  assert.ok(api.includes('imagerotate'), 'EXIF orientation applied');
  for (const o of [2, 3, 4, 5, 6, 7, 8]) {
    assert.ok(api.includes('$orientation === ' + o), 'EXIF orientation ' + o + ' mapped');
  }
  assert.ok(api.includes('image_color') && api.includes('imagecolorat'),
    'dominant color computed for the loading plate');
  // Pin override 2026-12-14: the old literal pinned the BUGGY type string
  // (risk_tier as double, quality as int) that corrupted every composer post.
  assert.ok(api.includes("bind_param('" + 'issssssssiisssdis' + "'"), 'risk_tier string + quality double in INSERT bind');
  assert.ok(api.includes('vayuma_cm_rate_or_fail($conn, $pid, \'create_post\', 8, 3600)'), '8 posts/hour');
  assert.ok(api.includes('vayuma_cm_rate_or_fail($conn, $pid, \'create_post_day\', 30, 86400)'), '30 posts/day');
});

test('risk tier B publishes immediately (only C goes to review)', () => {
  const api = read('vayuma/api/community/create_post.php');
  assert.ok(/\$status = \(\$risk === 'C'\) \? 'pending_review' : 'published';/.test(api),
    'tier B posts are live; only tier C waits for staff review');
});

test('visual system: card art exists and seeds mix photos with cards', () => {
  const dir = path.join(ROOT, 'vayuma/assets/images/community_seed');
  const cards = fs.readdirSync(dir).filter((f) => f.startsWith('card-') && f.endsWith('.jpg'));
  assert.ok(cards.length >= 400, 'generated card art pool (got ' + cards.length + ')');
  assert.ok(fs.existsSync(path.join(dir, 'cards_manifest.json')), 'cards manifest');

  const gen = read('scripts/build_seed_ready.py');
  assert.ok(gen.includes("'image_kind': 'photo'") && gen.includes("'image_kind': 'card'"),
    'seed tags each visual as photo or card');
  assert.ok(gen.includes('card:') && gen.includes('cardhero:'),
    'crop cards preferred per post, hero cards per topic');

  const gz = fs.readFileSync(path.join(ROOT, 'storage/seed_ready.jsonl.gz'));
  const txt = zlib.gunzipSync(gz).toString('utf8');
  const photos = (txt.match(/"image_kind": "photo"/g) || []).length;
  const cardPosts = (txt.match(/"image_kind": "card"/g) || []).length;
  assert.ok(photos > 5000, 'thousands of real-photo posts (got ' + photos + ')');
  assert.ok(cardPosts > 5000, 'thousands of card-art posts (got ' + cardPosts + ')');
  const distinct = new Set((txt.match(/"image_url": "assets\/images\/community_seed\/[^"]+"/g) || [])).size;
  assert.ok(distinct >= 300, 'hundreds of distinct visuals across the feed (got ' + distinct + ')');
});

test('feed keeps content-visibility for smooth endless scroll', () => {
  const css = read('vayuma/assets/css/community.css');
  assert.ok(css.includes('content-visibility:auto'), 'content-visibility auto');
  assert.ok(css.includes('contain-intrinsic-size'), 'size containment placeholder');
  assert.ok(css.includes('cm-endfeed__chips'), 'keep-exploring chips styled');
  assert.ok(css.includes('cm-preview__bar'), 'upload progress styled');
});
