// Addendum: farmer-priority dashboard order + 19-role value-chain community.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs'), path = require('node:path');
const root = path.join(__dirname, '../vayuma');
const read = f => fs.readFileSync(path.join(root, f), 'utf8');

const ROLE_KEYS = ['farmer', 'consumer', 'buyer', 'transport_provider', 'input_supplier', 'manufacturer',
  'warehouse_provider', 'retailer', 'agribusiness', 'cooperative', 'researcher', 'extension_officer',
  'veterinary_officer', 'financial_institution', 'insurance_provider', 'government_officer', 'ngo_partner',
  'agricultural_service_provider', 'strategic_partner'];

test('all 19 roles exist in the canonical registry with EN + SW labels', () => {
  const roles = read('includes/roles.php');
  for (const key of ROLE_KEYS) assert.ok(roles.includes("'" + key + "' =>"), key);
  for (const sw of ['Mkulima', 'Mlaji', 'Mnunuzi', 'Mtoa Usafiri', 'Msambazaji wa Pembejeo', 'Mtengenezaji',
    'Mtoa Hifadhi / Ghala', 'Muuzaji wa Rejareja', 'Mfanyabiashara wa Kilimo', 'Ushirika', 'Mtafiti',
    'Afisa Ugani wa Kilimo', 'Afisa wa Mifugo', 'Taasisi ya Kifedha', 'Mtoa Bima', 'Afisa wa Serikali',
    'Shirika la Maendeleo / NGO', 'Mtoa Huduma za Kilimo', 'Mshirika Mkuu']) {
    assert.ok(roles.includes("'" + sw + "'"), sw);
  }
  for (const fn of ['vayuma_roles', 'vayuma_role_label', 'vayuma_role_is_licensed', 'vayuma_role_inquiry_cta', 'vayuma_role_keys']) {
    assert.ok(roles.includes('function ' + fn + '('), fn);
  }
  // Licensed/accredited roles per spec: vets, extension, finance, insurance, gov, cooperatives.
  for (const key of ['veterinary_officer', 'extension_officer', 'financial_institution', 'insurance_provider', 'government_officer', 'cooperative']) {
    assert.match(roles, new RegExp("'" + key + "' => \\[[^\\]]*'licensed' => true"), key + ' licensed');
  }
  // Role-appropriate inquiry CTAs.
  for (const cta of ['Request delivery quote', 'Ask the veterinary officer', 'Ask extension officer', 'Inquire on demand']) {
    assert.ok(roles.includes("'" + cta + "'"), cta);
  }
  // Keys agree with the routing table.
  const routes = read('includes/role_routes.php');
  for (const key of ROLE_KEYS) assert.ok(routes.includes("'" + key + "' =>"), 'route ' + key);
});

test('migration adds categories, visibility, connections, comments, inquiries', () => {
  const sql = read('database/migrations/2026_12_value_chain_community.sql');
  assert.ok(sql.includes("column_name = 'category'"), 'category column guard');
  assert.ok(sql.includes("column_name = 'visibility'"), 'visibility column guard');
  assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS community_connections'));
  assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS farmer_circle_comments'));
  assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS community_inquiries'));
  assert.ok(sql.includes('parent_id'), 'reply threading');
  assert.ok(sql.includes('pest_disease'), 'category backfill');
});

test('social community migration adds opt-in presence and persistent reactions', () => {
  const sql = read('database/migrations/2026_12_community_social.sql');
  assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS community_presence'));
  assert.ok(sql.includes('last_active_at DATETIME DEFAULT NULL'));
  assert.ok(sql.includes('is_visible TINYINT(1) NOT NULL DEFAULT 0'), 'presence starts private');
  assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS community_post_reactions'));
  assert.ok(sql.includes('PRIMARY KEY (post_id, user_id, reaction_type)'), 'reactions are unique per member/type');
  const vc = read('lib/value_chain_community.php');
  for (const fn of ['vayuma_vc_presence_for_users', 'vayuma_vc_presence_opted_in', 'vayuma_vc_presence_touch',
    'vayuma_vc_can_view_post', 'vayuma_vc_reactions_for_posts', 'vayuma_vc_set_reaction']) {
    assert.ok(vc.includes('function ' + fn + '('), fn);
  }
  assert.ok(vc.includes('LOCATE(?, p.title)'), 'feed search is parameterized and literal');
  assert.ok(vc.includes("p.circle_id = ?"), 'selected circle scopes the feed');
});

test('feed actions: AJAX votes, nested comment thread, share; CSRF everywhere', () => {
  // Pin rewrite 2026-12-12: the community rebuild owns votes/comments through
  // the spec §8 API (vote.php transaction, comment_create nested replies),
  // CSRF via vayuma_cm_require_csrf() on every write. Legacy lib/css/sw pins
  // kept (files unchanged).
  const vote = read('api/community/vote.php');
  const comments = read('api/community/comment_create.php');
  const routes = read('api/community/.htaccess');
  const socialCss = read('assets/css/community-social.css');
  const sw = read('sw.js');
  assert.ok(vote.includes('vayuma_cm_require_csrf()'), 'votes require CSRF');
  // PIN OVERRIDE (2026-12-24 vote repair): the contract moved from the legacy
  // spec §8.2 (target_type/target_id/vote) to post_key + direction +
  // client_mutation_id for offline-safe deduplication.
  assert.ok(vote.includes("'post_key'") && vote.includes("'direction'") && vote.includes("'client_mutation_id'"), 'vote contract (2026-12-24 post-key repair)');
  assert.ok(comments.includes('parent_id'), 'nested replies');
  assert.ok(comments.includes('vayuma_cm_require_csrf()'), 'comment writes require CSRF');
  assert.ok(read('lib/community_reddit.php').includes('data-vc-comments'), 'legacy comment drawer trigger kept');
  assert.ok(read('lib/community_reddit.php').includes('data-vc-share'), 'share action');
  assert.ok(routes.includes('vote') && routes.includes('moderate'), 'endpoints are explicitly allowlisted');
  assert.ok(sw.includes("['assets/js/social-community.js', 'javascript']"), 'social JS can be cached as a public asset');
  assert.ok(sw.includes("['assets/css/community-social.css', 'text/css']"), 'social CSS can be cached as a public asset');
  assert.ok(socialCss.includes('grid-template-columns: minmax(210px, 248px) minmax(420px, 1fr) minmax(230px, 276px)'), 'desktop three-column hub');
  assert.ok(socialCss.includes('@media (max-width: 600px)'), 'small-screen layout');
  assert.ok(socialCss.includes('.vc-reaction {') && socialCss.includes('min-height: 44px;'), 'reaction controls meet the 44px touch contract');
  assert.ok(socialCss.includes('.vc-profile-dialog__close') && socialCss.includes('width: 44px; height: 44px;'), 'dialog close is touch-sized');
});

test('feed library: 9 categories, scoped query, setup gate, follow/comment/inquiry writes', () => {
  const vc = read('lib/value_chain_community.php');
  for (const fn of ['vayuma_vc_categories', 'vayuma_vc_feed', 'vayuma_vc_members', 'vayuma_vc_setup_complete',
    'vayuma_vc_toggle_follow', 'vayuma_vc_add_comment', 'vayuma_vc_send_inquiry', 'vayuma_vc_following_ids',
    'vayuma_vc_comments_for_posts', 'vayuma_vc_render_member_card', 'vayuma_vc_render_role_pill']) {
    assert.ok(vc.includes('function ' + fn + '('), fn);
  }
  for (const cat of ['pest_disease', 'field_reports', 'produce_offtake', 'inputs_groupbuy', 'logistics_storage',
    'livestock_vet', 'finance_insurance', 'extension_research', 'schemes_grants']) {
    assert.ok(vc.includes("'" + cat + "'"), cat);
  }
  assert.ok(vc.includes("p.visibility = 'nationwide'"), 'local scope includes nationwide');
  assert.ok(vc.includes('c.county_name = ?'), 'local scope includes county');
  assert.ok(vc.includes('profile_completed'), 'setup gate reads profile completion');
  assert.ok(vc.includes('stakeholder_profiles'), 'member directory joins profiles');
  assert.ok(vc.includes('community_connections'), 'follow graph');
  assert.ok(vc.includes('farmer_circle_comments'), 'comments store');
  assert.ok(vc.includes('community_inquiries'), 'inquiries store');
});

test('community page: all roles may read; writes CSRF-gated on the feed (2026-12-12 rebuild)', () => {
  // Pin rewrite 2026-12-12: new feed-first service keeps role-neutral reading
  // (login gate only) and every write is CSRF-gated in the API layer.
  const page = read('community.php');
  assert.doesNotMatch(page, /in_array\(\$role, \['farmer', 'extension_officer'\], true\)/, 'no farmer/officer-only redirect');
  assert.ok(page.includes('lib/community/core.php'), 'API core loaded');
  assert.ok(read('api/community/feed.php').includes('vayuma_cf_foryou'), 'paged feed engine');
  // T28 (2026-12-12) shipped v=community-3; 2026-12-13 fix passes (dock overlap,
  // offline retry, ghost button styling, feed resilience + pill alignment)
  // ship as v=community-4 then v=community-5.
    // PIN OVERRIDE (2026-12-13 composer/inline-comments styles shipped):
  // 2026-12-13: avatar-first feed CSS changed, pin moves to community-7.
  // 2026-12-24: page CSS pin advanced with the feed builds (community-20).
  assert.ok(page.includes('assets/css/community.css?v=community-20'), 'css versioned');
  assert.doesNotMatch(page, /vayuma_vc_setup_complete|name="visibility"|name="mrole"/, 'legacy gates and filters removed');
});

test('dashboard keeps commerce and community directly accessible outside the four-zone overview', () => {
  const php = read('farmer_dashboard.php');
  assert.ok(php.includes("'Marketplace' => 'market_connect.php'"), 'marketplace in sidebar');
  assert.ok(php.includes("'Local Pulse' => 'community.php'"), 'community in sidebar (new feed service 2026-12-12)');
  // 2026-12-12 master-spec §7 override: money zone leads the field zones: money -> weather -> today -> crops.
  const zones = ['fd-zone-cash', 'fd-zone-wx', 'fd-zone-focus', 'fd-zone-crop'].map(token => php.indexOf(token));
  assert.ok(zones.every((position, index) => position >= 0 && (index === 0 || position > zones[index - 1])),
    'overview follows the master-spec card order');
  assert.doesNotMatch(php, /vayuma_fd_render_pulse\(|vayuma_fh_render_community_preview\(/,
    'secondary feeds do not duplicate the main workflow');
});

test('community strings EN/SW parity for vc keys', () => {
  const lang = read('includes/lang_dashboard.php');
  const enStart = lang.indexOf("'en' => [");
  const swStart = lang.indexOf("'sw' => [");
  const en = lang.slice(enStart, swStart);
  const sw = lang.slice(swStart);
  for (const key of ['fd_vc_feed_title', 'fd_vc_members_title', 'fd_vc_follow', 'fd_vc_comment', 'fd_vc_inquiry',
    'fd_vc_setup_gate_t', 'fd_vc_verified', 'fd_vc_licensed', 'fd_vcc_pest_disease', 'fd_vcc_schemes_grants',
    'fd_vc_social_kicker', 'fd_vc_people_now', 'fd_vc_share_presence', 'fd_vc_reactions', 'fd_vc_open_thread']) {
    assert.ok(en.includes("'" + key + "'"), 'EN ' + key);
    assert.ok(sw.includes("'" + key + "'"), 'SW ' + key);
  }
  assert.ok(lang.includes('Arifa za Wadudu na Magonjwa'), 'SW pest category');
  assert.ok(lang.includes('Miradi na Ruzuku'), 'SW schemes category');
});

// 2026-12-13 (user: "I can not have people complain about Community pages hiding
// behind the navigation panel"): the shared bottom dock is
// `html body .m-nav { z-index: 1200 }` in brand-system.css. Every community
// overlay (composer, detail + comment bar, sheets, lightbox, toast) must stack
// ABOVE it, and the detail body needs safe-area clearance above the fixed
// comment bar. This pin keeps the T31 dock-overlap fix from regressing.
test('community layer stack floats above the shared bottom dock', () => {
  const css = read('assets/css/community.css');
  const dock = read('frontend/css/brand-system.css');
  const dockZ = Number((dock.match(/html body \.m-nav\s*\{[^}]*z-index:\s*(\d+)/s) || [])[1] || 0);
  assert.ok(dockZ >= 1200, 'dock z-index found in brand-system (the overlap source)');
  for (const token of ['--z-hdr', '--z-nav', '--z-scrim', '--z-sheet', '--z-full', '--z-lightbox', '--z-toast']) {
    const m = css.match(new RegExp(token + ':(\\d+)'));
    assert.ok(m, token + ' defined');
    assert.ok(Number(m[1]) > dockZ, token + ' (' + m[1] + ') must exceed the dock (' + dockZ + ')');
  }
  assert.match(css, /#cmDetail \.cm-full__body\{padding-bottom:calc\(76px \+ var\(--safe-b\)\)\}/, 'detail body clears the fixed comment bar + safe area');
  assert.match(css, /\.cm-ghost\{/, '.cm-ghost has a real style (endfeed buttons were naked)');
});
