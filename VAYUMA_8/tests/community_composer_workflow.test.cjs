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

// The composer keeps optional circle/flair choices out of the posting path,
// but title and description have distinct controls and storage semantics.
test('photo + title + description composer, paste & drop', () => {
  const page = read('vayuma/community.php');
  const body = page.indexOf('id="cmComposerBody"');
  const photoRow = page.indexOf('id="cmComposerPhotoRow"');
  assert.ok(body > -1 && photoRow > -1, 'caption box + photo row exist');
  assert.ok(photoRow < body, 'photo buttons come first (upload-first order)');
  assert.ok(!page.includes('id="cmComposerCircles"'), 'circle picker removed');
  assert.ok(!page.includes('id="cmComposerTypes"'), 'flair picker removed');
  assert.ok(!page.includes('id="cmComposerMore"'), 'title/flair toggle removed');
  assert.ok(page.includes('id="cmComposerTitle"'), 'independent title field exists');
  assert.ok(page.includes('id="cmComposerBody"'), 'independent description field exists');
  assert.ok(page.includes('id="cmComposerProgress"'), 'upload progress bar');
  assert.ok(page.includes('Take Photo') && page.includes('Gallery'), 'two clear photo tap buttons');
  assert.ok(page.includes('capture="environment"'), 'camera button captures live');
  assert.ok(page.includes('maxlength="500"'), 'caption capped at 500 chars');
  assert.ok(page.includes('Describe what\'s happening on your farm...'), 'description placeholder');

  const js = read('vayuma/assets/js/community.js');
  assert.ok(js.includes('function derivedTitle()'), 'client auto-title');
  assert.ok(js.includes('acceptImageFile'), 'shared image acceptor');
  assert.ok(js.includes("addEventListener('paste'"), 'paste-to-attach photo');
  assert.ok(js.includes("addEventListener('drop'"), 'drag-and-drop photo');
  assert.ok(js.includes("title.value.trim().length > 0 || body.value.trim().length > 0 || compressedBlob"),
    'validation: title, description OR photo is enough');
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
  assert.ok(api.includes('Never rewrite the farmer\'s description based on title text.'), 'title does not strip or mutate description');
  assert.ok(!api.includes('$body = ltrim(mb_substr($bodyNorm'), 'title-prefix stripping removed');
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

  // Pin override (2026-12-15 fresh start (user): file corpus retired — community content ships as TiDB SQL): the file corpus and its builder are
  // retired; starter notes ship as SQL and every image is a credited photo.
  const sql = read('vayuma/database/migrations/community/2026_12_14_full_rebuild.sql');
  const posts = (sql.match(/INSERT IGNORE INTO community_posts/g) || []).length;
  assert.ok(posts >= 40, 'starter field notes shipped as SQL (got ' + posts + ')');
  assert.ok(!sql.includes("'image_kind': 'card'") && !/,'card',/.test(sql), 'no AI card art in the seeds');
  assert.ok(sql.includes('assets/images/field/'), 'real credited photos only');
});

test('feed keeps content-visibility for smooth endless scroll', () => {
  const css = read('vayuma/assets/css/community.css');
  assert.ok(css.includes('content-visibility:auto'), 'content-visibility auto');
  assert.ok(css.includes('contain-intrinsic-size'), 'size containment placeholder');
  assert.ok(css.includes('cm-endfeed__chips'), 'keep-exploring chips styled');
  assert.ok(css.includes('cm-preview__bar'), 'upload progress styled');
});
