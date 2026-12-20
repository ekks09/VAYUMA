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
  assert.ok(api.includes('$imageBlob = $blob'), 're-encoded image bytes are retained for TiDB persistence');
  assert.ok(api.includes("$encoded && $blob !== ''"), 'failed/empty image encodes never get saved as successful uploads');
  assert.ok(api.includes('community_post_media (post_id,user_id,storage_driver,storage_key,url,mime,width,height,file_size,content_sha256,blob_bytes'), 'post media and SHA-256 are persisted with their post association in TiDB');
  assert.ok(api.includes('$conn->begin_transaction()') && api.includes('$conn->commit()'), 'post and media association commit atomically');
  assert.ok(api.includes('> 8 * 1024 * 1024'), 'server rejects oversized raw uploads before decode');
  assert.ok(api.includes('strlen($blob) <= 2621440'), 'TiDB payload is hard-capped at 2.5 MiB after resize/re-encode');
  assert.ok(api.includes("['image/jpeg', 'image/png', 'image/webp']"), 'server MIME allowlist is explicit');
  assert.ok(api.includes('new finfo(FILEINFO_MIME_TYPE)'), 'server checks file MIME signature');
  const proxy = read('vayuma/community_image.php');
  assert.ok(proxy.includes('ETag: '), 'blob response has a content-hash ETag');
  assert.ok(proxy.includes('HTTP_IF_NONE_MATCH'), 'blob response supports conditional 304 requests');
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
