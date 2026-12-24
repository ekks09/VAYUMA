// Social Graph, Community vs Profile, Online Storefront & Premium Upgrades
// spec audit: every claim below maps to a numbered requirement in
// vayuma_social_online_store_premium_upgrades_spec.md. Persistence claims
// are asserted against the real handlers (POST + CSRF + feature-detected
// columns), never against mock controls.
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..', 'vayuma');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');
const count = (s, needle) => s.split(needle).length - 1;

test('§1.2 community cards: flat Reddit-style feed cards (2026-12-10 user override)', () => {
  // Circle cards, squircle emblems and host pills were dropped with the old
  // community UI; the page now renders the specified feed cards.
  const page = read('farmer_community.php');
  // community_reddit.php was dropped 2026-12-24; the feed cards are rendered by
  // assets/js/community.js and styled by assets/css/community.css (.cm-* vocabulary).
  const lib = read('assets/js/community.js');
  const css = read('assets/css/community.css');
  assert.ok(lib.includes("el('div', 'cm-who__top')"), 'author row');
  assert.ok(lib.includes("el('span', 'cm-name'"), '@author in metadata');
  assert.ok(lib.includes("el('a', 'cm-handle-link'"), 'handle link in metadata');
  assert.ok(lib.includes("el('a', 'cm-circle-link'"), 'topic/circle badge');
  assert.ok(lib.includes("el('div', 'cm-meta')"), 'metadata row');
  assert.ok(css.includes('.cm-card{'), 'flat feed card');
  assert.ok(css.includes('gap:8px'), '8px feed gaps');
  assert.doesNotMatch(page, /comm-circle__emblem|fd_vc_host|fd_vc_joined/, 'circle cards removed');
});

test('§2 post flow persists circle/title/body/image into community_posts (2026-12-12 rebuild)', () => {
  // Pin rewrite 2026-12-12: the community was rebuilt from scratch; the new
  // composer posts circle/flair/title/body/photo through
  // api/community/create_post.php into the spec §6 community_posts schema.
  const api = read('api/community/create_post.php');
  for (const field of ['circle', 'title', 'body', 'county']) {
    assert.ok(api.includes("$in['" + field + "']") || api.includes("'" + field + "'"), 'field ' + field);
  }
  assert.ok(api.includes("$_FILES['image']"), 'photo upload');
  assert.ok(api.includes('INSERT INTO community_posts'), 'spec columns');
  const cm = read('api/community/comment_create.php');
  assert.ok(cm.includes('parent_id'), 'nested reply support');
  const migration = read('database/migrations/community/001_core.sql');
  assert.ok(migration.includes('CREATE TABLE IF NOT EXISTS community_posts'), 'posts table');
  assert.ok(migration.includes('PRIMARY KEY (profile_id, target_type, target_id)'), 'one vote per member');
  assert.ok(read('database/migrations/community/000_drop_legacy.sql').includes('DROP TABLE IF EXISTS farmer_circles'), 'legacy circles dropped');
});

test('§1.1/§3 follow graph: profile counts and idempotent API (community header follow removed)', () => {
  // 2026-12-10 user override: post-header follow toggles left with the old
  // widgets; the follow graph itself stays for profile.php.
  const lib = read('lib/value_chain_community.php');
  const fieldActions = read('assets/js/field-actions.js');
  const profile = read('profile.php');
  // Counts can never go negative: they are COUNT(*) over the connection table.
  assert.ok(lib.includes('COUNT(*) AS n FROM community_connections'), 'follower counts are COUNT(*) (floor 0)');
  assert.ok(lib.includes('INSERT IGNORE INTO community_connections') || lib.includes('INSERT IGNORE INTO'), 'follow insert is idempotent');
  assert.ok(fieldActions.includes('flipFollow'), 'optimistic follow flip in field-actions.js');
  assert.ok(profile.includes('vayuma_vc_following_ids'), 'profile follow state loaded');
  assert.ok(profile.includes('followers'), 'profile shows follower count');
});

test('§4.1 storefront: KES pricing, filters, seller badge, three actions, owner state', () => {
  const market = read('market_connect.php');
  assert.doesNotMatch(market, /KSh/, 'no KSh anywhere on the storefront');
  assert.ok(market.includes('vayuma_market_kes'), 'KES formatter used');
  assert.ok(market.includes('name="availability"'), 'availability filter present');
  assert.ok(market.includes('name="verified"'), 'verified-seller filter present');
  assert.ok(market.includes('farmer_role'), 'seller role selected');
  // 2026-12-11 user override: product cards render from lib/market_store.php.
  const storeLib = read('lib/market_store.php');
  assert.ok(storeLib.includes('mkt_seller'), 'seller badge labelled');
  for (const key of ['mkt_view_details', 'mkt_order_reserve', 'mkt_message_seller', 'mkt_your_listing', 'mkt_manage_listing']) {
    assert.ok(storeLib.includes(key), `card action ${key}`);
  }
  assert.ok(storeLib.includes('#request-produce'), 'order/reserve deep-links to the real order form');
  assert.ok(storeLib.includes('#message-seller'), 'message deep-links to the seller inquiry form');
  assert.ok(market.includes('my_produce.php'), 'owner state links to listing management');
  // 2026-12-19 Phase 4: filter-strip restructure + page-shell styles — cache bump.
  assert.ok(market.includes('assets/css/storefront.css?v=20261219-p4'), 'dedicated storefront stylesheet loaded (Phase 4 cache bump)');
  assert.ok(market.includes("SHOW COLUMNS FROM produce_listings LIKE 'availability'"), 'availability feature-detected (no dead filter)');
});

test('§4.1/§5.3 message seller persists through the inquiry store with CSRF + setup gate', () => {
  const details = read('produce_details.php');
  assert.doesNotMatch(details, /KSh/, 'no KSh on produce details');
  assert.ok(details.includes("$_POST['listing_action']") && details.includes("'message_seller'"), 'POST handler present');
  assert.ok(details.includes('vayuma_csrf_valid()'), 'CSRF validated server-side');
  assert.ok(details.includes('vayuma_vc_setup_complete'), 'profile-setup gate enforced');
  assert.ok(details.includes('vayuma_vc_send_inquiry($conn, $currentUserId, $sellerId, 0'), 'persists via the shared inquiry function');
  assert.ok(details.includes('id="message-seller"'), 'form anchored for card deep-link');
  assert.ok(details.includes('name="message"'), 'message body field posts');
  assert.doesNotMatch(details, /action="place_order\.php"/, 'legacy unpaid order form removed');
  assert.ok(details.includes('Paystack Produce Checkout'), 'orders use Paystack checkout only');
});

test('§4.2 add-to-store: bunch chip, gated availability select, photo card intact', () => {
  const add = read('add_produce.php');
  assert.doesNotMatch(add, /KSh/, 'no KSh on add produce');
  assert.ok(add.includes('data-chip-unit="bunch"'), 'bunch unit chip');
  assert.ok(add.includes('name="availability"'), 'availability select posts');
  assert.ok(add.includes('$apHasAvail'), 'select only renders when the column exists');
  assert.ok(add.includes('data-photo-card') || add.includes('produce_photo_title'), 'photo card intact');
  const save = read('auth/save_produce_listing.php');
  assert.ok(save.includes('$spHasAvail'), 'save handler feature-detects the column');
  assert.ok(save.includes("'ready', 'preharvest', 'bulk'"), 'availability whitelisted server-side');
  const migration = read('database/migrations/2026_12_listing_availability.sql');
  assert.match(migration, /availability/, 'availability migration present');
});

test('§5.1 cashbook: KES standardized (EN+SW), tabular amounts, quick entry intact', () => {
  const lang = read('includes/language.php');
  assert.equal(count(lang, "'expense_currency' => 'KES'"), 2, 'expense_currency is KES in EN and SW');
  const expenses = read('expenses.php');
  assert.doesNotMatch(expenses, /KSh/, 'no KSh fallbacks in cashbook');
  assert.ok(count(expenses, 'tnum') >= 3, 'amounts use tabular numbers');
  assert.doesNotMatch(read('includes/quick_drawers.php'), /KSh/, 'drawer money labels are KES');
  assert.doesNotMatch(read('my_produce.php'), /KSh/, 'my produce prices are KES');
});

test('§4.2 zero raw translation keys on market + cashbook surfaces', () => {
  const langCorpus = [
    read('includes/language.php'),
    ...fs.readdirSync(path.join(root, 'includes'))
      .filter((f) => f.startsWith('lang_') && f.endsWith('.php'))
      .map((f) => read(`includes/${f}`)),
  ].join('\n');
  const keyUses = new Set();
  for (const rel of ['market_connect.php', 'produce_details.php', 'expenses.php', 'add_produce.php']) {
    for (const m of read(rel).matchAll(/\bt\('([a-z0-9_]+)'/g)) {
      if (!m[1].endsWith('_')) keyUses.add(m[1]); // skip dynamic prefixes: t('mkt_avail_' . $x)
    }
  }
  assert.ok(keyUses.size >= 10, 'audit actually collected keys');
  const missing = [...keyUses].filter((k) => count(langCorpus, `'${k}' =>`) < 2);
  assert.deepEqual(missing, [], `keys missing from EN or SW: ${missing.join(', ')}`);
});

test('§5.3 inbox statuses read Sent-era lifecycle: new / replied / resolved', () => {
  const lang = read('includes/lang_dashboard.php');
  assert.ok(lang.includes("'fd_vc_inbox_closed' => 'Resolved'"), 'closed relabelled Resolved (EN)');
  assert.ok(lang.includes("'fd_vc_inbox_closed' => 'Imetatuliwa'"), 'closed relabelled Resolved (SW)');
  const inbox = read('community_inbox.php');
  assert.ok(inbox.includes('vayuma_vc_set_inquiry_status'), 'status transitions persist');
  assert.ok(inbox.includes("'replied'") && inbox.includes("'closed'"), 'reply + resolve actions present');
});

test('§1 EN/SW identity keys exist in both languages (no raw keys, no EN-only leaks)', () => {
  const lang = read('includes/lang_dashboard.php');
  for (const key of ['fd_vc_join', 'fd_vc_leave', 'fd_vc_joined', 'fd_vc_host', 'fd_vc_mode_open',
    'fd_vc_mode_role', 'fd_vc_mode_approval', 'fd_vc_scope_county', 'fd_vc_scope_nationwide',
    'fd_vc_my_circles', 'fd_vc_no_joined', 'fd_vc_last_activity']) {
    assert.equal(count(lang, `'${key}' =>`), 2, `${key} defined in EN and SW`);
  }
  const page = read('farmer_community.php');
  assert.doesNotMatch(page, /<button[^>]*>Join<\/button>/, 'no hardcoded EN Join button');
  assert.doesNotMatch(page, /<button[^>]*>Leave<\/button>/, 'no hardcoded EN Leave button');
});

test('Preservation: owner management + filters + order flow untouched', () => {
  const mine = read('my_produce.php');
  assert.ok(count(mine, 'auth/update_listing.php') >= 3, 'pause/activate/update forms intact on My Produce');
  const market = read('market_connect.php');
  assert.ok(market.includes('method="GET"'), 'filter form still GET (shareable URLs)');
  assert.ok(market.includes('name="search"') && market.includes('name="category_id"'), 'search + category filters intact');
  // 2026-12-12: the community composer lives in the new feed service now.
  const comm = read('community.php');
  assert.ok(comm.includes('id="cmComposer"'), 'composer intact');
});
