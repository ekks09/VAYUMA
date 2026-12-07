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

test('community page: all roles may read; writes gated; filters, follow, comment, inquiry wired', () => {
  const page = read('farmer_community.php');
  assert.doesNotMatch(page, /in_array\(\$role, \['farmer', 'extension_officer'\], true\)\) \{\s*header\('Location: dashboard\.php'\)/, 'no farmer-only redirect gate');
  assert.ok(page.includes('vayuma_vc_setup_complete($conn, $userId)'), 'setup gate computed');
  assert.ok(page.includes("comm_action\" value=\"follow_toggle\"") || page.includes('follow_toggle'), 'follow action');
  assert.ok(page.includes('value="comment"'), 'comment action');
  assert.ok(page.includes('value="inquiry"'), 'inquiry action');
  assert.ok(page.includes('vayuma_vc_feed('), 'filtered feed');
  assert.ok(page.includes('vayuma_vc_members('), 'member directory');
  assert.ok(page.includes('vayuma_vc_render_member_card('), 'member cards');
  assert.ok(page.includes('name="category"'), 'topic filter on the post form');
  assert.ok(page.includes('name="visibility"'), 'visibility choice');
  assert.ok(page.includes('name="scope"'), 'scope toggle');
  assert.ok(page.includes('name="mrole"'), 'role filter for members');
  assert.ok(page.includes('vayuma_csrf_valid()'), 'CSRF on writes');
  assert.ok(page.includes('farmer-dashboard.css?v=16'), 'css v12');
});

test('dashboard priority stack: pulse (4) before location (5) before community (6)', () => {
  const php = read('farmer_dashboard.php');
  const at = s => php.indexOf(s);
  assert.ok(at('vayuma_fd_render_enterprises_bento(') < at('vayuma_fd_render_pulse('), 'enterprises before marketplace');
  assert.ok(at('vayuma_fd_render_pulse(') < at('vayuma_fd_render_farm($selectedFarm'), 'marketplace before location');
  assert.ok(at('vayuma_fd_render_farm($selectedFarm') < at('vayuma_fh_render_community_preview('), 'location before community');
  assert.ok(at('id="dash-action-hub"') < at('vayuma_fd_render_enterprises_bento('), 'hub before enterprises');
  assert.ok(at('vayuma_fd_render_setup($fdSetup') < at('id="dash-action-hub"'), 'setup first');
  // Preview carries author role pills.
  const fh = read('lib/farmer_hub_intelligence.php');
  assert.ok(fh.includes('u.role AS author_role'), 'posts select author role');
  assert.ok(fh.includes('fd-comm__role'), 'preview role pill');
  assert.ok(fh.includes('vayuma_role_label'), 'pill uses canonical labels');
});

test('community strings EN/SW parity for vc keys', () => {
  const lang = read('includes/lang_dashboard.php');
  const enStart = lang.indexOf("'en' => [");
  const swStart = lang.indexOf("'sw' => [");
  const en = lang.slice(enStart, swStart);
  const sw = lang.slice(swStart);
  for (const key of ['fd_vc_feed_title', 'fd_vc_members_title', 'fd_vc_follow', 'fd_vc_comment', 'fd_vc_inquiry',
    'fd_vc_setup_gate_t', 'fd_vc_verified', 'fd_vc_licensed', 'fd_vcc_pest_disease', 'fd_vcc_schemes_grants']) {
    assert.ok(en.includes("'" + key + "'"), 'EN ' + key);
    assert.ok(sw.includes("'" + key + "'"), 'SW ' + key);
  }
  assert.ok(lang.includes('Arifa za Wadudu na Magonjwa'), 'SW pest category');
  assert.ok(lang.includes('Miradi na Ruzuku'), 'SW schemes category');
});
