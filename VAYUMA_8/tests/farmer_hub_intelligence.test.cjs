// Farmer hub intelligence regressions (Dec 2026):
//  - Farm Setup Progress pinned directly below the greeting until 4/4.
//  - Today's Schedule + Farm To-Dos + Today's checklist merged into ONE
//    Today's Action Hub with a single unified status line.
//  - Shortened sidebar labels (no ellipsis truncation) + unclipped header pill.
//  - Scale classification (smallholder <5ac / commercial / livestock-first)
//    driving tailored focus cards; crop lifecycle stage bar with farmer-tap
//    advance persisted server-side (ownership + CSRF, stage computed on the
//    server) and date-derived top-dress/flowering/harvest countdowns.
//  - Farm location: cascading county→sub-county→ward catalogue + device GPS
//    + Leaflet/OpenStreetMap pin, all posting to the same farm_locations row;
//    verification drawer explains what unlocks verified status.
//  - Farmer Community circles (county + enterprise), pinned extension
//    advisories, group buys; county price ticker from real listings/prices;
//    buyer-request matches with Offer Produce; pre-harvest pre-list prompt.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const app = path.join(__dirname, '../vayuma');
const read = (p) => fs.readFileSync(path.join(app, p), 'utf8');

test('migration adds stage, verification and community/market tables idempotently', () => {
  const sql = read('database/migrations/2026_12_farmer_stage_community_marketplace.sql');
  for (const col of ['current_stage', 'stage_updated_at', 'verification_status', 'verification_method', 'verified_at']) {
    assert.ok(sql.includes("column_name = '" + col + "'"), col + ' guarded add');
  }
  for (const table of ['farmer_circles', 'farmer_circle_members', 'farmer_circle_posts',
    'farmer_circle_group_buys', 'buyer_requests', 'commodity_prices']) {
    assert.match(sql, new RegExp('CREATE TABLE IF NOT EXISTS ' + table), table);
  }
});

test('scale classification: <5ac smallholder, 5+ commercial, livestock-first mode', () => {
  const fh = read('lib/farmer_hub_intelligence.php');
  assert.match(fh, /function vayuma_fh_classify\(/);
  assert.match(fh, /\$acres !== null && \$acres >= 5/);
  assert.match(fh, /'livestock_first'/);
  assert.match(fh, /function vayuma_fh_acres\(/);
  assert.match(fh, /2\.47105/, 'hectares convert to acres');
  for (const mode of ['smallholder', 'commercial', 'livestock_first']) {
    assert.match(fh, new RegExp("case '" + mode + "'|'" + mode + "'"), mode + ' focus cards');
  }
  assert.match(fh, /\$mk\('milk'/, 'livestock milk card');
  assert.match(fh, /\$mk\('mech'/, 'commercial mechanization card');
  assert.match(fh, /\$mk\('budget'/, 'smallholder budgeting card');
  const lang = read('includes/lang_dashboard.php');
  assert.match(lang, /'fd_fh_card_milk_t'/);
  assert.match(lang, /'fd_fh_card_mech_t'/);
  assert.match(lang, /'fd_fh_card_budget_t'/);
});

test('lifecycle stages, countdowns and server-side advance', () => {
  const fh = read('lib/farmer_hub_intelligence.php');
  for (const key of ['land_prep', 'planting', 'vegetative', 'flowering', 'pest_watch', 'harvest', 'post_harvest']) {
    assert.ok(fh.includes("'" + key + "'"), key);
  }
  assert.match(fh, /function vayuma_fh_lifecycle\(/);
  assert.match(fh, /\$daysToHarvest <= 21/, 'pre-harvest window');
  assert.match(fh, /add_produce\.php\?crop=/, 'pre-list prompt links the listing form');
  assert.match(fh, /name="fd_action" value="advance_stage"/);
  const dash = read('farmer_dashboard.php');
  assert.match(dash, /fd_action.*advance_stage/);
  assert.match(dash, /hash_equals\(\$fdStageToken/);
  assert.match(dash, /f\.user_id = \?/, 'advance verifies ownership');
  assert.match(dash, /UPDATE farm_crops SET current_stage = \?/);
  assert.match(dash, /vayuma_fh_lifecycle\(\$fdStageCrop/, 'next stage computed server-side');
  const lib = read('lib/farmer_dashboard.php');
  assert.match(lib, /vayuma_fh_render_lifecycle\(/);
  assert.match(lib, /vayuma_fh_render_herd_line\(/);
});

test('dashboard order: setup strip and four direct-access zones', () => {
  const php = read('farmer_dashboard.php');
  const greetAt = php.indexOf('vy-workspace-bar__title');
  const setupAt = php.indexOf('vayuma_fd_render_setup($fdSetup');
  const weatherAt = php.indexOf('class="fd-zone-wx');
  const cashAt = php.indexOf('class="fd-zone-cash');
  const focusAt = php.indexOf('class="vy-bento-card fd-zone-focus');
  const cropAt = php.indexOf('class="vy-bento-card fd-zone-crop');
  assert.ok(greetAt !== -1 && setupAt > greetAt, 'setup below greeting');
  // 2026-12-12 user override (mobile PWA card order): the Cashflow card
  // renders after Active Crops, before the reference & history tail.
  assert.ok(setupAt < weatherAt && weatherAt < focusAt && focusAt < cropAt && cropAt < cashAt,
    'setup, then the field zones, then the single cashflow card');
  assert.doesNotMatch(php, /id="dash-action-hub"|id="dash-actions"|fd-zone-more/,
    'no action hub or fold-away sections remain');
});

test('sidebar labels shortened and header pill unclipped', () => {
  const php = read('farmer_dashboard.php');
  for (const label of ["'Crops & Livestock' => 'crops_enterprises.php'", "'Cashbook' => 'expenses.php'", "'Gov Schemes' => 'schemes.php'", "'Local Pulse' => 'farmer_community.php'", "'Tasks & Spray' => 'calendar.php'", "'Overview' => 'farmer_dashboard.php'"]) {
    assert.ok(php.includes(label), label);
  }
  assert.doesNotMatch(php, /'Crops & Enterprises' =>|'Expenses & Ledger' =>|'Government Schemes' =>/);
  const icons = read('includes/dashboard_farmer_icon.php');
  assert.match(icons, /'Crops & Livestock'=>'livestock'/);
  assert.match(icons, /'Community'=>'cooperative'/);
  const css = read('assets/css/farmer-dashboard.css');
  assert.match(css, /\.fd-shell \.va-sidebar--nav a\.va-nav-item > span \{[^}]*white-space: normal;/s);
  assert.match(css, /\.fd-shell \.va-topbar--user \{ flex: none;/);
  assert.match(css, /\.fd-lc__bar span\.is-on/);
  assert.match(css, /\.fd-actionhub__summary/);
  assert.match(css, /\.fd-setup-pin/);
});

test('farm location UI: cascade + GPS + Leaflet pin post to farm_locations', () => {
  const edit = read('farm_edit.php');
  for (const id of ['id="county_id"', 'id="sub_county_id"', 'id="ward_id"', 'id="gpsBtn"', 'id="latitude"', 'id="longitude"', 'id="farmMapPin"']) {
    assert.ok(edit.includes(id), id);
  }
  assert.match(edit, /leaflet@1\.9\.4\/dist\/leaflet\.css/);
  assert.match(edit, /frontend\/js\/farm-map-pin\.js/);
  assert.match(edit, /api\/location_options\.php|data-catalogue/, 'official catalogue cascade');
  const pinJs = read('frontend/js/farm-map-pin.js');
  assert.match(pinJs, /L\.map\(/);
  assert.match(pinJs, /tile\.openstreetmap\.org/);
  assert.match(pinJs, /draggable: true/);
  const setupJs = read('frontend/js/farm-setup.js');
  assert.match(setupJs, /navigator\.geolocation\.getCurrentPosition/);
  const handler = read('auth/update_farm.php');
  assert.match(handler, /INSERT INTO farm_locations/);
  assert.match(handler, /latitude=VALUES\(latitude\)/);
});

test('farm edit explains location verification and weather links to setup', () => {
  const fh = read('lib/farmer_hub_intelligence.php');
  assert.match(fh, /function vayuma_fh_location_state\(/);
  assert.match(fh, /function vayuma_fh_render_location_drawer\(/);
  assert.match(fh, /fd_loc_step_docs/, 'title/lease/co-op officer step');
  const dash = read('farmer_dashboard.php');
  assert.match(dash, /farm_setup\.php\?step=location/, 'weather bar links to farm setup');
  const edit = read('farm_edit.php');
  assert.match(edit, /extension officer verifies your title, lease or co-operative ID/);
});

test('community page: Reddit-style feed with topic pills, posts, comments, votes', () => {
  // 2026-12-10 user override: circles, group buys, pinned advisories and
  // membership gating were removed — the page is a pure text+image feed.
  const page = read('farmer_community.php');
  const lib = read('lib/community_reddit.php');
  assert.match(page, /vayuma_csrf_valid\(\)/);
  assert.match(page, /community_reddit\.php/);
  assert.match(page, /name="comm_action" value="post"/);
  assert.match(page, /name="comm_action" value="comment"/);
  assert.match(page, /sub_topic/);
  assert.doesNotMatch(page, /farmer_circle|groupbuy|is_pinned|isMember\(/, 'legacy widgets removed');
  assert.match(lib, /name="comm_action" value="vote"/);
  assert.match(lib, /data-vc-vote="1"/);
  assert.match(lib, /data-vc-vote="-1"/);
  const fh = read('lib/farmer_hub_intelligence.php');
  assert.match(fh, /function vayuma_fh_circle_defs\(/);
  assert.match(fh, /function vayuma_fh_ensure_circles\(/);
  assert.match(fh, /INSERT INTO farmer_circles/);
  const dash = read('farmer_dashboard.php');
  assert.match(dash, /dashboard_sidebar\.php/);
  assert.match(dash, /'Local Pulse' => 'farmer_community\.php'/);
});

test('marketplace: real price ticker, buyer matches, Offer Produce', () => {
  const fh = read('lib/farmer_hub_intelligence.php');
  assert.match(fh, /function vayuma_fh_price_rows\(/);
  assert.match(fh, /FROM commodity_prices/);
  assert.match(fh, /FROM produce_listings/);
  assert.match(fh, /AVG\(price_per_unit\)/, 'ticker aggregates real listings, never invented');
  assert.match(fh, /function vayuma_fh_buyer_matches\(/);
  assert.match(fh, /FROM buyer_requests/);
  assert.match(fh, /fd_mkt_offer/);
  assert.match(fh, /add_produce\.php/);
  const lib = read('lib/farmer_dashboard.php');
  assert.match(lib, /\$extraHtml/, 'pulse carries ticker + matches');
  const dash = read('farmer_dashboard.php');
  assert.match(dash, /'Marketplace' => 'market_connect\.php'/,
    'marketplace remains a direct sidebar destination, not a crowded dashboard preview');
  assert.match(dash, /'List Produce' => 'add_produce\.php'/);
});

test('new dashboard strings have EN + SW parity', () => {
  const lang = read('includes/lang_dashboard.php');
  const keys = [
    'fd_hub_open_summary', 'fd_hub_all_done', 'fd_fh_scale_smallholder', 'fd_fh_scale_commercial',
    'fd_fh_scale_livestock', 'fd_fh_focus_title', 'fd_fh_card_budget_t', 'fd_fh_card_kitchen_t',
    'fd_fh_card_localmarket_t', 'fd_fh_card_coop_t', 'fd_fh_card_mech_t', 'fd_fh_card_bulk_t',
    'fd_fh_card_storage_t', 'fd_fh_card_forward_t', 'fd_fh_card_milk_t', 'fd_fh_card_eggs_t',
    'fd_fh_card_feed_t', 'fd_fh_card_vacc_t', 'fd_fh_card_breeding_t', 'fd_lc_land_prep',
    'fd_lc_planting', 'fd_lc_vegetative', 'fd_lc_flowering', 'fd_lc_pest_watch', 'fd_lc_harvest',
    'fd_lc_post_harvest', 'fd_lc_current', 'fd_lc_advance', 'fd_lc_preharvest', 'fd_lc_prelist_cta',
    'fd_ent_herd_title', 'fd_ent_herd_body', 'fd_loc_verified', 'fd_loc_pending', 'fd_loc_missing',
    'fd_loc_drawer_title', 'fd_loc_step_gps', 'fd_loc_step_official', 'fd_loc_step_docs', 'fd_loc_cta',
    'fd_comm_title', 'fd_comm_sub', 'fd_comm_open', 'fd_mkt_prices_title', 'fd_mkt_buyers_title',
    'fd_mkt_offer', 'fd_stage_saved', 'fd_stage_error',
  ];
  for (const key of keys) {
    assert.equal(lang.split(`'${key}' =>`).length - 1, 2, key);
  }
  assert.ok(lang.includes(`"Today's Action Hub"`));
});
