/**
 * storefront_staff_flows — round pins for: "Crops & Livestock" rename,
 * post-save dashboard flows (saved-state flash, no double submits via
 * shell-feedback busy labels), Staff Access geolocation/maps hardening, the
 * marketplace ready-state storefront, and the single community topic toolbar.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.join(__dirname, '..', 'vayuma');
function read(rel) {
  return fs.readFileSync(path.join(ROOT, rel), 'utf8');
}
function count(hay, needle) {
  return hay.split(needle).length - 1;
}

test('enterprise rename: Crops & Livestock label everywhere, file/DB names untouched', () => {
  const nav = read('includes/workspace_nav.php');
  assert.ok(nav.includes("'Crops & Livestock' => ['crops_enterprises.php', 'crops']"), 'workspace dock label');
  assert.ok(!nav.includes("'Enterprises' =>"), 'old label gone from workspace nav');
  // 2026-12-12: farmer_community.php is a redirect stub (community rebuilt);
  // the sidebar label lives in the dashboard shell.
  for (const p of ['farmer_dashboard.php']) {
    const s = read(p);
    assert.ok(s.includes("'Crops & Livestock' => 'crops_enterprises.php'"), p + ' sidebar label');
  }
  const lang = read('includes/lang_dashboard.php');
  assert.ok(lang.includes("'fd_farm_enterprises' => 'Crops & Livestock'"), 'lang_dashboard label');
  const intel = read('includes/lang_intel.php');
  assert.ok(intel.includes("'intel_go_enterprises' => 'Crops & Livestock'"), 'lang_intel label');
  const ce = read('crops_enterprises.php');
  assert.ok(ce.includes('Crops &amp; livestock'), 'page heading');
  assert.ok(ce.includes('action="auth/log_harvest.php"'), 'harvest form preserved');
  assert.ok(!ce.includes('Save enterprise'), 'old button wording gone');
});

test('crop handler routes successful form saves to the dashboard with a saved flash', () => {
  const uc = read('auth/update_farm_crops.php');
  assert.ok(uc.includes('$done = static function'), 'success closure');
  assert.ok(uc.includes("header('Location: ../farmer_dashboard.php')"), 'dashboard redirect');
  assert.ok(uc.includes("'fd_save_flash'"), 'saved-state flash key');
  assert.equal(count(uc, 'syncFarmerDashboardState($conn, $userId, $farmId)'), 5, 'pinned sync count');
  assert.equal(count(uc, 'VAYUMA dashboard sync skipped.'), 5, 'pinned skip-log count');
  assert.ok(uc.includes('$back($farmId)'), 'error paths keep form context');
});

test('harvest logger and farm editor save to the dashboard; errors keep context', () => {
  const lh = read('auth/log_harvest.php');
  assert.ok(lh.includes("header('Location: ../farmer_dashboard.php')"), 'harvest success -> dashboard');
  assert.ok(lh.includes("'fd_save_flash'"));
  assert.ok(count(lh, 'crops_enterprises.php') >= 2, 'season pin preserved');
  const uf = read('auth/update_farm.php');
  assert.ok(uf.includes("'fd_save_flash'"), 'farm save flash');
  assert.ok(uf.includes("header('Location: ../farmer_dashboard.php')"), 'farm save -> dashboard');
  assert.ok(uf.includes('INSERT INTO farm_locations'), 'location upsert kept');
  const sf = read('auth/save_farm_step.php');
  assert.ok(sf.includes("'fd_save_flash'"), 'setup-complete flash');
  assert.ok(sf.includes("header('Location: ../farmer_dashboard.php?farm_id='"), 'setup finish -> dashboard');
  const ru = read('onboarding/record_update.php');
  assert.ok(ru.includes("header('Location: ../onboarding.php#records')"), 'staff record save -> staff dashboard');
  assert.ok(ru.includes("vayuma_onboarding_event($conn, $recordId, $staffId"), 'audit trail kept');
});

test('dashboard renders the saved-state banner exactly once per save', () => {
  const dash = read('farmer_dashboard.php');
  assert.ok(dash.includes("$_SESSION['fd_save_flash'] ?? null"), 'flash read');
  assert.ok(dash.includes("unset($_SESSION['fd_save_flash'])"), 'flash cleared');
  assert.ok(dash.includes('role="status" aria-label="Saved"'), 'saved banner');
});

test('save buttons carry busy labels so double submits are blocked with feedback', () => {
  const fe = read('farm_edit.php');
  assert.ok(fe.includes('data-busy-label="Saving location…"'), 'precise location button');
  assert.ok(fe.includes('data-busy-label="Saving…"'), 'save changes button');
  const fsu = read('farm_setup.php');
  assert.ok(count(fsu, 'data-busy-label=') >= 4, 'every wizard save button');
  const re = read('onboarding/record_edit.php');
  assert.ok(re.includes('data-busy-label="Saving…"'), 'staff record save button');
});

test('staff location capture never fails silently', () => {
  const js = read('assets/js/onboarding-location.js');
  assert.ok(js.includes('function ensureNote'), 'note auto-creates when missing');
  assert.ok(js.includes('err.code === 1'), 'permission denied handled');
  assert.ok(js.includes('Location permission denied'), 'permission message');
  assert.ok(js.includes("'is-success'"), 'success state');
  for (const p of ['onboarding.php', 'onboarding/record_edit.php']) {
    const s = read(p);
    assert.ok(s.includes('data-gps-note'), p + ' has a visible note slot');
    assert.ok(s.includes('id="farmMapPin"'), p + ' has the map');
    assert.ok(s.includes('frontend/js/farm-map-pin.js?v=5'), p + ' loads the pin map'); // 2026-12-12 T26: map fixes announce themselves for ward/county resolution
    assert.ok(s.includes('assets/js/onboarding-location.js?v=3'), p + ' loads the capture script'); // 2026-12-12 T26: Use location / Enter manually modes + coordinate resolution
  }
});

test('farm map pin degrades loudly and triggers real location requests', () => {
  const js = read('frontend/js/farm-map-pin.js');
  assert.ok(js.includes('L.map('), 'leaflet map init');
  assert.ok(js.includes('tile.openstreetmap.org'), 'osm tiles');
  assert.ok(js.includes('draggable: true'), 'draggable marker');
  assert.ok(js.includes('data-locate-me'), 'locate control');
  assert.ok(js.includes('getCurrentPosition'), 'triggers geolocation');
  assert.ok(js.includes('Map preview unavailable'), 'CDN-failure fallback message');
  assert.ok(js.includes('Location permission denied'), 'permission message');
  const fe = read('farm_edit.php');
  assert.ok(fe.includes('frontend/js/farm-map-pin.js?v=5'), 'farm edit loads hardened map'); // 2026-12-12 T26 version bump (notifyFix additive)
});

test('community feed keeps one strip toolbar and card polish (2026-12-12 rebuild)', () => {
  // Pin rewrite 2026-12-12: sub-forum toolbar dropped with the redesign; the
  // new service keeps exactly one .cm-strip toolbar (spec §4.2) and card
  // polish in community.css. Legacy css/lib pins kept (files unchanged).
  const page = read('community.php');
  assert.equal(count(page, 'class="cm-strip"'), 1, 'exactly one circle strip toolbar');
  assert.ok(read('assets/js/community.js').includes('cmSortBtn'), 'sort tabs kept');
  // The reddit-era voting form is gone with lib/community_reddit.php (dropped 2026-12-24).
  // What has to stay pinned is the live contract: one vote control per card that sends the
  // post_key plus an idempotency id, which is what api/community/vote.php deduplicates on.
  const feed = read('assets/js/community.js');
  assert.ok(feed.includes("endpoint: 'vote.php'"), 'the live card votes through vote.php');
  assert.ok(/client_mutation_id/.test(feed), 'each vote carries an idempotency id');
  const css = read('assets/css/community-feed.css');
  assert.ok(css.includes('.vc-forums__tab'), 'topic tab styles');
  assert.ok(css.includes('.vc-post {'), 'post card polish');
  const store = read('assets/css/community-social.css');
  assert.ok(store.includes('comm-circle__emblem'), 'social store emblems pinned');
});

test('storefront is a ready-state marketplace at zero listings', () => {
  const market = read('market_connect.php');
  // 2026-12-13 user override (Kilimall store rebuild): the ready-state copy is
  // the spec empty card — single centered card, "No produce listed in this
  // category yet" + "Be the First to Sell". The live count line now lives in
  // the sticky filter strip (mkt-bar__count).
  assert.ok(market.includes('mkt-bar__count tnum'), 'live listing count in the filter strip');
  // Pin override 2026-12-15 user (market header collisions — farmer-first mobile redesign): unified empty state — copy in language.php,
  // one 'List Produce' CTA through t().
  assert.ok(market.includes("t('mkt_empty_title')"), 'ready-state empty title via t()');
  assert.ok(market.includes('mkt-ready'), 'ready-state block');
  assert.ok(market.includes("t('mkt_list_produce')"), 'farmer CTA via t()');
  assert.ok(market.includes('vayuma_market_kes'), 'KES formatter');
  assert.ok(market.includes('name="availability"'), 'availability filter');
  assert.ok(market.includes('name="verified"'), 'verified filter');
  assert.ok(!market.includes('KSh'), 'no KSh');
  const css = read('assets/css/storefront.css');
  assert.ok(css.includes('.mkt-live__dot'), 'live pill styles');
  assert.ok(css.includes('.mkt-ready__hint'), 'ready hint styles');
});
