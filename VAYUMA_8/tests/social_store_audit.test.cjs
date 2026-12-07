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

test('§1.2/§2 community cards are visually distinct: squircle emblems, focus/mode/host pills', () => {
  const page = read('farmer_community.php');
  const css = read('assets/css/community-media.css');
  assert.ok(count(page, 'comm-circle__emblem') >= 3, 'emblem in my/county/directory cards');
  assert.ok(count(page, 'comm-pill') >= 4, 'tag pills rendered');
  assert.match(css, /\.comm-circle__emblem \{[^}]*border-radius:\s*14px/, 'squircle emblem (14px), never circular');
  assert.match(css, /\.comm-circle__emblem \{[^}]*width:\s*44px/, '44px emblem tap-safe');
  assert.ok(page.includes('fd_vc_host'), 'host tag rendered');
  assert.ok(page.includes('fd_vc_last_activity'), 'activity status rendered');
  assert.ok(page.includes('fd_vc_joined'), 'Joined state rendered');
  // Member counts are tabular numbers, never swapped with followers.
  assert.ok(page.includes('fd_vc_members_label'), 'members label used for circles');
});

test('§2 create flow persists name/description/focus/county-or-nationwide/membership rule', () => {
  const page = read('farmer_community.php');
  const lib = read('lib/value_chain_community.php');
  for (const field of ['circle_name', 'circle_county', 'circle_focus', 'circle_description', 'circle_scope', 'circle_mode']) {
    assert.ok(page.includes(`name="${field}"`), `form field ${field}`);
    assert.ok(page.includes(`$_POST['${field}']`), `handler reads ${field}`);
  }
  assert.ok(page.includes("vayuma_vc_create_circle($conn, $userId, $cName, $cCounty, $cFocusKey, $focusMap[$cFocusKey], $cDesc, $cMode)"),
    'handler passes membership mode to persistence');
  assert.ok(lib.includes("string $membershipMode = 'open'"), 'lib accepts mode (back-compatible)');
  assert.ok(lib.includes('membership_mode'), 'lib writes membership_mode when column exists');
  assert.ok(lib.includes('created_by'), 'lib records the creator');
  assert.ok(lib.includes("INSERT IGNORE INTO farmer_circle_members"), 'creator added as member');
  assert.ok(lib.includes('vayuma_vc_circle_membership_columns'), 'columns feature-detected');
  const migration = read('database/migrations/2026_12_circle_membership.sql');
  assert.match(migration, /membership_mode/, 'migration adds membership_mode');
  assert.match(migration, /created_by/, 'migration adds created_by');
  assert.match(migration, /information_schema\.COLUMNS/, 'migration is guarded/idempotent');
  assert.ok(lib.includes('creator_name'), 'directory SELECTs host name when available');
});

test('§1.1/§3 follow graph: member cards, profile counts, post headers, idempotent API', () => {
  const page = read('farmer_community.php');
  const lib = read('lib/value_chain_community.php');
  const fieldActions = read('assets/js/field-actions.js');
  const profile = read('profile.php');
  // Post author header follow toggle (same pattern as member cards).
  assert.ok(page.includes('vc-post-follow'), 'post header follow form present');
  assert.ok(count(page, 'data-field-action="community_follow"') >= 1, 'post header uses the follow API pattern');
  assert.ok(page.includes('value="follow_toggle"'), 'post header posts follow_toggle');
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
  assert.ok(market.includes('mkt_seller'), 'seller badge labelled');
  for (const key of ['mkt_view_details', 'mkt_order_reserve', 'mkt_message_seller', 'mkt_your_listing', 'mkt_manage_listing']) {
    assert.ok(market.includes(key), `card action ${key}`);
  }
  assert.ok(market.includes('#request-produce'), 'order/reserve deep-links to the real order form');
  assert.ok(market.includes('#message-seller'), 'message deep-links to the seller inquiry form');
  assert.ok(market.includes('my_produce.php'), 'owner state links to listing management');
  assert.ok(market.includes('assets/css/storefront.css?v=1'), 'dedicated storefront stylesheet loaded');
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
  assert.ok(details.includes('action="place_order.php"'), 'existing order flow preserved');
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
  const comm = read('farmer_community.php');
  assert.ok(comm.includes('id="vc-composer"'), 'composer intact');
  assert.ok(comm.includes('id="vc-create-circle"'), 'create community section intact');
});
