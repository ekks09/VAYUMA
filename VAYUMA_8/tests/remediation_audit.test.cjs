// Critical remediation audit: universal icon-only dock (incl. Marketplace),
// AI shield never blocking inputs, community circle hub, simplified
// enterprise cards with ••• menu, Add Produce photo card/chips/raw keys.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs'), path = require('node:path');
const root = path.join(__dirname, '../vayuma');
const read = f => fs.readFileSync(path.join(root, f), 'utf8');

test('dock renders on Marketplace, Add Produce and standalone authenticated pages', () => {
  for (const page of ['market_connect.php', 'add_produce.php', 'my_orders.php', 'deliveries.php', 'expenses.php', 'crop_health.php', 'schemes.php']) {
    assert.ok(read(page).includes("require __DIR__ . '/includes/mobile_bottom_nav.php'"), page + ' includes dock');
  }
  // Same + Log icon everywhere: one renderer, one sprite symbol.
  const dock = read('includes/components/floating_nav.php');
  assert.ok(dock.includes("$icon('plus-circle')"), 'single plus-circle source');
  assert.ok(read('frontend/images/icons.svg').includes('id="va-icon-plus-circle"'), 'symbol present');
  // Centre FAB styled in brand-system too (pages without mobile-app.css).
  assert.ok(read('frontend/css/brand-system.css').includes('.vy-dock__center-fab .va-icon'), 'brand centre-fab styles');
  // Icon-only below tablet widths with pill + aria kept (see dock_clearance).
  assert.ok(read('frontend/css/brand-system.css').includes('.m-nav .m-nav__label { display: none; }'), 'labels hidden');
});

test('no raw translation keys on Add Produce / offline banner (EN + natural SW)', () => {
  const lang = read('includes/language.php');
  // EN source strings now exist for every offline key the banner renders.
  for (const key of ['offline_status_checking', 'offline_status_offline', 'offline_status_all_synced', 'offline_status_last_synced', 'offline_sync_queue', 'offline_sync_now', 'offline_clear_all', 'offline_nothing_waiting', 'offline_all_synced', 'offline_saved_locally', 'offline_synced_success', 'offline_sync_failed']) {
    assert.ok(lang.includes("'" + key + "' => 'All") || lang.includes("'" + key + "' => 'Checking") || lang.includes("'" + key + "' => 'You are offline") || lang.includes("'" + key + "' => 'Last synced") || lang.includes("'" + key + "' => 'Sync") || lang.includes("'" + key + "' => 'Clear") || lang.includes("'" + key + "' => 'Nothing") || lang.includes("'" + key + "' => 'Everything") || lang.includes("'" + key + "' => 'Saved on") || lang.includes("'" + key + "' => 'Some items") || lang.includes("'" + key + "' => '%d"), 'EN value for ' + key);
  }
  // Garbled SW machine strings are gone.
  for (const bad of ['Kila kime sync', 'yamehifadhiwa place', 'Itasync unapoka', 'Kichwa chache kisindikana']) {
    assert.ok(!lang.includes(bad), 'garbled SW removed: ' + bad);
  }
  assert.ok(lang.includes("'offline_status_all_synced' => 'Mabadiliko yote yamesawazishwa'"), 'natural SW synced');
});

test('floating AI shield collapses over focused fields and open modals on mobile', () => {
  const css = read('frontend/css/ai-chat.css');
  assert.ok(css.includes('body.vy-ai-input-open .vayuma-ai-fab'), 'js-class hide rule');
  assert.ok(css.includes('body:has(input:focus) .vayuma-ai-fab'), 'css :has input hide');
  assert.ok(css.includes('body:has(textarea:focus) .vayuma-ai-fab'), 'css :has textarea hide');
  assert.ok(css.includes('body:has(select:focus) .vayuma-ai-fab'), 'css :has select hide');
  assert.ok(css.includes('body:has(.vy-drawer:not([hidden])) .vayuma-ai-fab'), 'drawer-open hide');
  assert.ok(css.includes('body:has(dialog[open]) .vayuma-ai-fab'), 'dialog-open hide');
  assert.ok(css.includes('pointer-events: none; transform: translateY(10px) scale(.92);'), 'hit-box removed while hidden');
  const js = read('frontend/js/ai-chat.js');
  assert.ok(js.includes("document.addEventListener('focusin', syncShieldForFocus)"), 'focusin listener');
  assert.ok(js.includes("window.innerWidth < 768"), 'mobile-only suppression');
});

test('community hub: Create Post trigger, circle directory, create-circle persistence', () => {
  const page = read('farmer_community.php');
  assert.ok(page.includes('fd_vc_create_post'), 'create post copy key');
  assert.ok(page.includes('id="vc-composer"'), 'composer anchored');
  assert.ok(page.includes('data-open-circle-form'), 'hub buttons');
  assert.ok(page.includes('id="vc-circles"'), 'directory section');
  assert.ok(page.includes('vayuma_vc_all_circles($conn, $userId)'), 'directory data');
  assert.ok(page.includes('value="join"') && page.includes('value="leave"'), 'one-tap join/leave');
  assert.ok(page.includes('id="vc-create-circle"'), 'create circle panel');
  assert.ok(page.includes('name="comm_action" value="create_circle"'), 'create form action');
  assert.ok(page.includes("$action === 'create_circle'"), 'server handler');
  assert.ok(page.includes('if (!$vcSetupComplete) { $commFlash(\'setup\'); }'), 'setup gate on create');
  const lib = read('lib/value_chain_community.php');
  assert.ok(lib.includes('function vayuma_vc_all_circles'), 'lib directory fn');
  assert.ok(lib.includes('function vayuma_vc_create_circle'), 'lib create fn');
  assert.ok(lib.includes("INSERT IGNORE INTO farmer_circle_members (circle_id, user_id) VALUES (?,?)"), 'creator auto-joins');
  assert.ok(fs.existsSync(path.join(root, 'database/migrations/2026_12_circle_descriptions.sql')), 'description migration');
  const lang = read('includes/lang_dashboard.php');
  assert.ok(lang.includes("'fd_vc_create_post' => 'Create Post'"), 'EN create post');
  assert.ok(lang.includes("'fd_vc_create_post' => 'Tunga Chapisho'"), 'SW create post');
  assert.ok(lang.includes("'fd_vc_browse_circles' => 'Vinjari / Jiunge na Vikundi'"), 'SW browse circles');
});

test('enterprise cards: stage pill, one-tap advance, ••• menu, onboarding', () => {
  const page = read('crops_enterprises.php');
  assert.ok(page.includes('fw-ent-menu__btn'), 'overflow menu button');
  assert.ok(page.includes('aria-label="More actions for'), 'menu accessible name');
  assert.ok(page.includes('fw-ent-menu__panel'), 'menu panel');
  assert.ok(page.includes('value="advance_stage"'), 'one-tap stage advance form');
  assert.ok(page.includes('fw-ent-stage'), 'stage pill');
  assert.ok(page.includes('fw-ent-progress__bar'), 'harvest progress indicator');
  assert.ok(page.includes('SELECT id, current_stage FROM farm_crops'), 'stage overlay query');
  assert.ok(page.includes('fw-unlocks'), 'onboarding unlocks list');
  assert.ok(page.includes('Stage-based tasks and spray windows'), 'onboarding purpose copy');
  // Secondary actions live inside the menu panel, after the ••• summary.
  const menuIdx = page.indexOf('fw-ent-menu__panel');
  const removeIdx = page.indexOf('value="remove"', menuIdx);
  assert.ok(removeIdx > menuIdx, 'Remove inside menu');
  assert.ok(page.indexOf('>Change date</summary>', menuIdx) > menuIdx, 'Change date inside menu');
  const handler = read('auth/update_farm_crops.php');
  assert.ok(handler.includes("$action === 'advance_stage'"), 'advance_stage backend');
  assert.ok(handler.includes('vayuma_fh_lifecycle'), 'lifecycle-driven next stage');
  const css = read('frontend/css/farm-workspace.css');
  assert.ok(css.includes('.fw-ent-menu__btn {'), 'menu button styles');
  assert.ok(css.includes('min-width: 44px; min-height: 44px'), '44px menu target');
});

test('add produce: tappable photo card with preview/validation + quick chips', () => {
  const page = read('add_produce.php');
  assert.ok(page.includes('data-photo-card'), 'photo card');
  assert.ok(page.includes('data-photo-trigger'), 'tap trigger label');
  assert.ok(page.includes('data-photo-preview'), 'instant preview img');
  assert.ok(page.includes('data-photo-remove'), 'remove control');
  assert.ok(page.includes('data-photo-error'), 'validation feedback');
  assert.ok(page.includes('produce_photo_title'), 'translated photo copy');
  assert.ok(page.includes('data-chip-value'), 'crop chips');
  assert.ok(page.includes('data-chip-unit'), 'unit chips');
  assert.ok(page.includes('data-chip-qty="90"'), '90kg bag chip');
  assert.ok(page.includes('<option value="trays">'), 'trays unit option');
  assert.ok(page.includes('produce-form.js?v=2'), 'form script loaded');
  assert.ok(page.includes("require __DIR__ . '/includes/mobile_bottom_nav.php'"), 'dock present');
  const js = read('assets/js/produce-form.js');
  assert.ok(js.includes('5 * 1024 * 1024'), '5MB limit');
  assert.ok(js.includes("'image/jpeg', 'image/png', 'image/webp'"), 'type allowlist');
  assert.ok(js.includes('FileReader'), 'instant preview');
  assert.ok(js.includes("btn.getAttribute('data-chip-value')"), 'chip fills name');
  assert.ok(js.includes("btn.getAttribute('data-chip-unit')"), 'chip sets unit');
  const lang = read('includes/language.php');
  assert.ok(lang.includes("'produce_chip_maize' => 'Maize'"), 'EN chip');
  assert.ok(lang.includes("'produce_chip_maize' => 'Mahindi'"), 'SW chip');
  assert.ok(lang.includes("'produce_photo_title' => 'Kamera / Pakia Picha'"), 'SW photo title');
});
