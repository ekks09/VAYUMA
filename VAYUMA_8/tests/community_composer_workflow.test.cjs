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

test('image + tweet composer: one hero box, derived title, paste & drop', () => {
  const page = read('vayuma/community.php');
  const tweet = page.indexOf('id="cmComposerBody"');
  const circles = page.indexOf('id="cmComposerCircles"');
  const advanced = page.indexOf('id="cmComposerAdvanced"');
  assert.ok(tweet > -1 && circles > -1, 'hero text box + circle chips exist');
  assert.ok(tweet < circles, 'hero text box comes before circle picker (tweet-first)');
  assert.ok(page.includes('id="cmComposerMore"'), 'optional title/flair behind a toggle');
  assert.ok(page.includes('id="cmComposerProgress"'), 'upload progress bar');

  const js = read('vayuma/assets/js/community.js');
  assert.ok(js.includes('function derivedTitle()'), 'client auto-title');
  assert.ok(js.includes('acceptImageFile'), 'shared image acceptor');
  assert.ok(js.includes("addEventListener('paste'"), 'paste-to-attach photo');
  assert.ok(js.includes("addEventListener('drop'"), 'drag-and-drop photo');
  assert.ok(js.includes("body.value.trim().length > 0 || compressedBlob"),
    'validation: any text OR any photo is enough');
  assert.ok(js.includes("title.value.trim() || derivedTitle()"), 'derived title is posted');
  assert.ok(js.includes('renderEndModule'), 'keep-exploring end-of-feed module');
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
  assert.ok(api.includes("'issssssssiissdiss'"), 'image_color bound in INSERT');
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
