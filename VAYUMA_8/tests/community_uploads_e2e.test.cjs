// Pin rewrite 2026-12-12: the user ordered the community rebuilt from scratch —
// "drop existing design and create a new Community (Social) Feed first service
// with multiple feed managing algorithms" (docs/COMMUNITY_SPEC.md). The old
// screen pins in this file are retired; these gates pin the new service.
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.resolve(__dirname, '..');
function read(p) { return fs.readFileSync(path.join(ROOT, p), 'utf8'); }

test('composer + uploads: client compression and server re-encode (spec §4.9/§10.3)', () => {
  const js = read('vayuma/assets/js/community.js');
  assert.ok(js.includes("'image/webp', 0.78"), 'client compression WebP q78');
  assert.ok(js.includes('createImageBitmap'), 'createImageBitmap pipeline');
  assert.ok(js.includes('FormData'), 'multipart upload');
  assert.ok(js.includes('localStorage.setItem(composerDraftKey'), 'draft autosave');
  const api = read('vayuma/api/community/create_post.php');
  assert.ok(api.includes('imagewebp'), 'server re-encode strips EXIF');
  assert.ok(api.includes("$storedExt = 'jpg'"), 'JPEG fallback is given a truthful filename when GD lacks WebP encoding');
  assert.ok(api.includes("$hash . '.' . $storedExt"), 'stored extension matches the encoded bytes');
  assert.ok(api.includes("$encoded && $blob !== ''"), 'failed/empty image encodes never get saved as successful uploads');
  const proxy = read('vayuma/community_image.php');
  assert.ok(proxy.includes('webp|jpg|jpeg|png'), 'image proxy accepts each truthful stored image type');
  assert.ok(api.includes('random_int(0, 63)'), 'shuffle_bucket assigned');
  assert.ok(api.includes("pending_review"), 'risk tier gates');
});

test('seen tracking + offline outbox contracts (spec §5.4/§5.5)', () => {
  const js = read('vayuma/assets/js/community.js');
  assert.ok(js.includes('sendBeacon'), 'beacon flush');
  assert.ok(js.includes('mark_seen.php'), 'seen endpoint');
  assert.ok(js.includes('outbox'), 'offline queue');
  assert.ok(js.includes('visibilitychange'), 'flush on hide');
  const ep = read('vayuma/api/community/mark_seen.php');
  assert.ok(ep.includes('INSERT IGNORE'), 'idempotent seen writes');
});
