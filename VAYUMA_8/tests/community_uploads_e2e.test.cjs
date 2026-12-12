// Production acceptance: avatar/post-media pipeline, rich profiles,
// inbox, following feed, trade cards. Static proof + wiring assertions
// (behavioural GD/storage proof lives in the php-wasm harness check14:
// finfo spoof rejection, 400x400/1280 resizes, local store roundtrip,
// driver misconfiguration, avatar null-vs-url rendering, gate predicate).
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs'), path = require('node:path');
const root = path.join(__dirname, '../vayuma');
const read = f => fs.readFileSync(path.join(root, f), 'utf8');

test('media library: finfo validation, 5MB cap, GD resize, 3 storage drivers', () => {
  const lib = read('lib/media_storage.php');
  for (const fn of ['vayuma_media_validate_file', 'vayuma_media_resize_avatar', 'vayuma_media_resize_feed',
    'vayuma_media_store', 'vayuma_media_delete', 'vayuma_media_driver', 'vayuma_media_avatar_src',
    'vayuma_media_avatar_html', 'vayuma_media_initials']) {
    assert.ok(lib.includes('function ' + fn + '('), fn);
  }
  assert.ok(lib.includes('new finfo(FILEINFO_MIME_TYPE)'), 'true MIME via finfo');
  assert.ok(lib.includes("in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)"), 'mime allowlist');
  assert.ok(lib.includes('5242880'), '5MB cap');
  assert.ok(lib.includes('VAYUMA_MEDIA_AVATAR_SIZE\')) define(\'VAYUMA_MEDIA_AVATAR_SIZE\', 400'), 'avatar 400');
  assert.ok(lib.includes('VAYUMA_MEDIA_FEED_MAX_WIDTH\')) define(\'VAYUMA_MEDIA_FEED_MAX_WIDTH\', 1280'), 'feed 1280');
  assert.ok(lib.includes("getenv('STORAGE_DRIVER')"), 'env driver');
  for (const d of ["'local_disk'", "'s3'", "'supabase'"]) assert.ok(lib.includes(d), d);
  assert.ok(lib.includes('AWS4-HMAC-SHA256'), 's3 SigV4 signing');
  assert.ok(lib.includes('/storage/v1/object/'), 'supabase storage API');
  assert.ok(lib.includes('imagecopyresampled'), 'GD resample');
  assert.ok(lib.includes("strpos($url, 'uploads/') === 0"), 'local url form');
});

test('endpoints: avatar + community feed media with CSRF, session', () => {
  const av = read('api/profile/avatar.php');
  assert.ok(av.includes('vayuma_media_validate_file('), 'avatar validate');
  assert.ok(av.includes('vayuma_media_resize_avatar('), 'avatar resize');
  assert.ok(av.includes('UPDATE users SET avatar_url = ?'), 'avatar persisted');
  assert.ok(av.includes('vayuma_csrf_valid()'), 'avatar CSRF');
  // 2026-12-10 user override: the Reddit-style community rebuild stores one
  // image URL on community_posts via an in-form upload (community_post_media
  // rows and the upload_media/presence/reaction endpoints were dropped with
  // the old circles/group-order/machinery UI).
  const page = read('farmer_community.php');
  assert.ok(page.includes('vayuma_media_validate_file('), 'photo MIME-validated');
  assert.ok(page.includes('vayuma_media_resize_feed('), 'photo resized for feed');
  assert.ok(page.includes('vayuma_media_store('), 'photo stored via driver');
  assert.ok(page.includes('vayuma_csrf_valid()'), 'post CSRF');
  const vote = read('api/community/vote.php');
  assert.ok(vote.includes('vayuma_csrf_valid()'), 'vote CSRF');
  assert.ok(read('api/profile/.htaccess').includes('^(avatar)\\.php$'), 'avatar allowlisted');
  assert.ok(read('api/community/.htaccess').includes('^(feed|comments|vote|moderate)\\.php$'), 'feed endpoints (vote + moderation) allowlisted');
});

test('migration DDL: post media, trade columns, tags/ward, avatar_url, notif widen', () => {
  const sql = read('database/migrations/2026_12_community_media_profiles.sql');
  assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS community_post_media'), 'media table');
  assert.ok(sql.includes('storage_key'), 'storage key col');
  assert.ok(sql.includes('trade_commodity'), 'trade cols');
  assert.ok(sql.includes('trade_price_kes DECIMAL(12,2)'), 'KES price');
  assert.ok(sql.includes("COLUMN_NAME = 'tags'"), 'tags guard');
  assert.ok(sql.includes("COLUMN_NAME = 'sub_county'"), 'sub_county guard');
  assert.ok(sql.includes("COLUMN_NAME = 'ward'"), 'ward guard');
  assert.ok(sql.includes("COLUMN_NAME = 'avatar_url'"), 'avatar guard');
  assert.ok(sql.includes("MODIFY type VARCHAR(40)"), 'notif type widen');
  const vc = read('database/migrations/2026_12_value_chain_community.sql');
  for (const t of ['community_connections', 'farmer_circle_comments', 'community_inquiries']) {
    assert.ok(vc.includes('CREATE TABLE IF NOT EXISTS ' + t), t + ' DDL present');
  }
});

test('profile completeness gate is server-side on predicate + setup gate', () => {
  const vc = read('lib/value_chain_community.php');
  assert.ok(vc.includes('function vayuma_vc_profile_row_complete('), 'pure predicate');
  assert.ok(vc.includes('vayuma_vc_profile_row_complete($row)'), 'gate uses predicate');
  assert.ok(vc.includes("'profile_completed'"), 'flag read');
  const api = read('api/field_action.php');
  assert.ok(api.includes('vayuma_vc_setup_complete('), 'API gate');
  // 2026-12-10 user override: upload_media.php was dropped; the photo is
  // uploaded in-form with the same media pipeline (no setup gate on the feed).
  const page = read('farmer_community.php');
  assert.ok(page.includes('vayuma_media_store('), 'photo upload wired');
});

test('feed: lib helpers kept for profile; page renders the Reddit feed (2026-12-10 override)', () => {
  // Trade cards, media chips and the old composer left with the old UI; the
  // value-chain helpers stay for profile.php / community_inbox.php.
  const vc = read('lib/value_chain_community.php');
  for (const fn of ['vayuma_vc_media_for_posts', 'vayuma_vc_attach_media', 'vayuma_vc_is_highlight_role',
    'vayuma_vc_verification_tiers', 'vayuma_vc_public_profile', 'vayuma_vc_inquiries_for', 'vayuma_vc_set_inquiry_status']) {
    assert.ok(vc.includes('function ' + fn + '('), fn);
  }
  assert.ok(vc.includes("SELECT following_id FROM community_connections WHERE follower_id = ?"), 'following subquery');
  assert.ok(vc.includes('author_avatar'), 'author avatar selected');
  const page = read('farmer_community.php');
  assert.ok(page.includes('name="photo"'), 'composer photo input');
  assert.ok(page.includes('data-vc-preview'), 'instant image preview');
  assert.ok(read('lib/community_reddit.php').includes('vc-post__media'), 'feed media rows');
  assert.doesNotMatch(page, /data-post-media-input|vc-media-thumb|trade_commodity/, 'old media chips and trade form gone');
});

test('inbox: statuses New/Replied/Resolved with reply + close writes', () => {
  const inbox = read('community_inbox.php');
  assert.ok(inbox.includes('vayuma_vc_inquiries_for('), 'inbox reads');
  assert.ok(inbox.includes('vayuma_vc_set_inquiry_status('), 'status writes');
  assert.ok(inbox.includes('vayuma_vc_send_inquiry('), 'reply sends');
  assert.ok(inbox.includes('vayuma_csrf_valid()'), 'CSRF');
  assert.ok(inbox.includes("'replied'"), 'replied status');
  assert.ok(inbox.includes("'closed'"), 'closed status');
  const lang = read('includes/lang_dashboard.php');
  for (const [en, sw] of [
    ["'fd_vc_inbox_new' => 'New'", "'fd_vc_inbox_new' => 'Mpya'"],
    ["'fd_vc_inbox_replied' => 'Replied'", "'fd_vc_inbox_replied' => 'Imelijibiwa'"],
    ["'fd_vc_inbox_closed' => 'Resolved'", "'fd_vc_inbox_closed' => 'Imetatuliwa'"],
    ["'fd_vc_gps_verified' => 'GPS Verified'", "'fd_vc_gps_verified' => 'GPS Imethibitishwa'"],
    ["'fd_vc_scope_following' => 'Following'", "'fd_vc_scope_following' => 'Ninaowafuata'"],
  ]) {
    assert.ok(lang.includes(en), en);
    assert.ok(lang.includes(sw), sw);
  }
  assert.ok(read('lib/farm_notifications.php').includes("'community_inquiry'"), 'notif type allowed');
  assert.ok(read('includes/workspace_nav.php').includes("'Inbox' => ['community_inbox.php'"), 'nav inbox');
});

test('public profile + bio editor: 500 counter, tags, sub-county/ward', () => {
  const profile = read('profile.php');
  assert.ok(profile.includes('vayuma_vc_public_profile('), 'public profile data');
  assert.ok(profile.includes("isset($_GET['id'])"), '?id= branch');
  assert.ok(profile.includes('data-avatar-uploader'), 'uploader UI');
  assert.ok(profile.includes('vayuma_media_avatar_html('), 'avatar render');
  assert.ok(profile.includes('avatar-uploader.js'), 'uploader js');
  const form = read('stakeholder_profile_form.php');
  assert.ok(form.includes('maxlength="500"'), 'bio maxlength');
  assert.ok(form.includes('data-bio-counter'), 'bio counter');
  assert.ok(form.includes('name="tags"'), 'tags field');
  assert.ok(form.includes('name="sub_county"'), 'sub-county field');
  assert.ok(form.includes('name="ward"'), 'ward field');
  const save = read('auth/save_stakeholder_profile.php');
  assert.ok(save.includes('mb_substr($v(\'description\'),0,500)'), 'bio truncated server-side');
  assert.ok(save.includes('tags=VALUES(tags)'), 'tags persisted');
  assert.ok(save.includes('ward=VALUES(ward)'), 'ward persisted');
});

test('JS: avatar upload progress + live swap; post media thumbs + lightbox', () => {
  const av = read('assets/js/avatar-uploader.js');
  assert.ok(av.includes('api/profile/avatar.php'), 'avatar endpoint');
  assert.ok(av.includes('xhr.upload.onprogress'), 'progress');
  assert.ok(av.includes('data-avatar-for'), 'live swap targets');
  assert.ok(av.includes('createObjectURL'), 'instant preview');
  const pm = read('assets/js/post-media.js');
  assert.ok(pm.includes('api/community/upload_media.php'), 'media endpoint');
  assert.ok(pm.includes('media_ids[]'), 'hidden link fields');
  assert.ok(pm.includes('vc-lightbox'), 'lightbox');
  assert.ok(pm.includes('Escape'), 'esc closes');
  const css = read('assets/css/community-media.css');
  assert.ok(css.includes('.vc-avatar--initials'), 'initials fallback styles');
  assert.ok(css.includes('.vc-media-thumb img'), 'thumb styles');
  assert.ok(css.includes('.comm-comment.is-highlight'), 'highlight styles');
  assert.ok(css.includes('max-width: 100%'), 'no overflow guard');
  const sw = read('sw.js');
  assert.ok(sw.includes("const CACHE = 'vayuma-public-v52'"), 'cache v39');
  assert.ok(sw.includes('avatar-uploader.js') && sw.includes('post-media.js'), 'new js precached');
});

test('header/sidebar/member surfaces honour adapter avatar URLs', () => {
  const menu = read('includes/header_user_menu.php');
  assert.ok(menu.includes('vayuma_media_avatar_src('), 'menu resolves adapter url');
  assert.ok(menu.includes('data-avatar-for='), 'menu live-swap hook');
  const vc = read('lib/value_chain_community.php');
  assert.ok(vc.includes('vayuma_media_avatar_html($uid, $m[\'avatar_url\']'), 'member card avatar');
  assert.ok(vc.includes("href=\"profile.php?id=' . $uid"), 'member card profile link');
  assert.ok(vc.includes('fd_vc_gps_verified'), 'gps pill');
});

test('posts repair migration converges simplified hand-created tables', () => {
  const sql = read('database/migrations/2026_12_community_posts_repair.sql');
  // Canonical parents created first so FKs can resolve.
  assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS farmer_circles'), 'circles canonical');
  assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS farmer_circle_members'), 'members canonical');
  assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS farmer_circle_posts'), 'posts canonical');
  assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS community_post_media'), 'media canonical');
  // Every column the app writes gets a guarded ADD COLUMN.
  for (const col of ['circle_id', 'kind', 'title', 'body', 'is_pinned', 'category', 'visibility', 'trade_commodity']) {
    assert.ok(sql.includes("column_name = '" + col + "'"), 'guard ' + col);
    assert.ok(sql.includes('ADD COLUMN ' + col), 'add ' + col);
  }
  assert.ok(sql.includes('ADD COLUMN trade_quantity') && sql.includes('ADD COLUMN trade_price_kes') && sql.includes('ADD COLUMN trade_window'), 'trade cols added together');
  // FKs only when absent and orphan-free.
  assert.ok(sql.includes('fk_circle_posts_circle'), 'circle FK guard');
  assert.ok(sql.includes('fk_circle_posts_user'), 'user FK guard');
  assert.ok(sql.includes('@orphans = 0'), 'orphan-safe FK adds');
  assert.ok(sql.includes('INFORMATION_SCHEMA.TABLE_CONSTRAINTS'), 'constraint checks');
});
