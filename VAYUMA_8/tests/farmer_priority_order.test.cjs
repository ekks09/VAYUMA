// Priority-first farmer dashboard: Money (ledger + cash) leads, then setup and
// the field zones (weather, today timeline, crop lifecycle).
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs'), path = require('node:path');
const root = path.join(__dirname, '../vayuma');
const read = f => fs.readFileSync(path.join(root, f), 'utf8');
const balanced = s => { let d = 0; for (const c of s.replace(/\/\*[\s\S]*?\*\//g, '')) { if (c === '{') d++; if (c === '}') d--; if (d < 0) return false; } return d === 0; };

test('farmer dashboard follows the four-zone Kenyan farmer workflow', () => {
  const php = read('farmer_dashboard.php');
  // 2026-12-12 user override (mobile PWA card order): the Cashflow card
  // moved below Active Crops; setup stays above the field zones.
  // 2026-12-12 master-spec §7 override: money zone leads the field zones: money -> weather -> today -> crops.
  const positions = ['vy-workspace-bar', 'fd-setup-pin', 'fd-zone-cash',
    'fd-zone-wx', 'fd-zone-focus', 'fd-zone-crop'].map(token => php.indexOf(token));
  assert.ok(positions.every(position => position >= 0), 'all four zones and setup strip exist');
  assert.ok(positions.every((position, index) => index === 0 || position > positions[index - 1]),
    'header, setup, money and field zones render in priority order');
  assert.doesNotMatch(php, /id="dash-action-hub"|id="dash-objectives"|fd-zone-more/,
    'overview has no dropdown or accordion workflow');
  assert.match(php, /'Marketplace' => 'market_connect\.php'/, 'marketplace remains in the sidebar');
  assert.match(php, /'Local Pulse' => 'farmer_community\.php'/, 'community remains in the sidebar');
});

test('secondary tools left the dashboard body for the sidebar', () => {
  const php = read('farmer_dashboard.php');
  assert.doesNotMatch(php, /<nav class="fd-tools"/);
  assert.doesNotMatch(php, /fd-farmpair/);
  assert.doesNotMatch(php, /vayuma_fd_render_quick_bento/);
  assert.doesNotMatch(php, /vy-bento-row--4-4-4/);
  for (const link of [`'Climate Guidance' => 'climate.php'`, `'Soil Analysis' => 'soil_analysis.php'`,
      `'Farming Score' => 'farming_score.php'`, `'Crop Opportunities' => 'crop_opportunities.php'`,
      `'Gov Schemes' => 'schemes.php'`]) assert.ok(php.includes(link), link);
});

test('quick bar carries the four daily field tasks only', () => {
  const lib = read('lib/farmer_dashboard.php');
  assert.ok(lib.includes('function vayuma_fd_render_quick_bar('));
  assert.doesNotMatch(lib, /function vayuma_fd_render_quick_bento/);
  // 2026-12-11 user override: the duplicate money components
  // (render_pulse/render_cashflow) were removed; the slice ends at the
  // next remaining function.
  const body = lib.slice(lib.indexOf('function vayuma_fd_render_quick_bar('), lib.indexOf('function vayuma_fd_render_field_verdict('));
  for (const href of ['calendar.php#fc-add-h', 'expenses.php', 'add_produce.php', 'crop_health.php']) assert.ok(body.includes(href), href);
  assert.doesNotMatch(body, /schemes\.php|help_support\.php/);
  assert.ok(body.includes(`data-fd-quick="' . count($actions)`));
});

test("Today's Focus chooses a real task and saves completion server-side", () => {
  const php = read('farmer_dashboard.php');
  const js = read('assets/js/farmer-focus.js');
  assert.ok(php.includes("$fdTl['overdue']"), 'overdue activity gets priority');
  assert.ok(php.includes("$dpState['items']"), 'daily-plan tasks are a fallback');
  assert.ok(php.includes('$intelTodos'), 'intelligence tasks are a fallback');
  assert.ok(php.includes('data-fd-task-complete'));
  assert.ok(js.includes("fetch('api/calendar_task.php'"), 'completion persists through the secured endpoint');
  assert.ok(js.includes("credentials: 'same-origin'"));
  assert.doesNotMatch(php, /id="dash-action-hub"|vayuma_fd_render_timeline\(/, 'old Action Hub removed');
});

test('crops show stage plus days-since with an honest harvest line', () => {
  const lib = read('lib/farmer_dashboard.php');
  const body = lib.slice(lib.indexOf('function vayuma_fd_render_enterprises_bento('), lib.indexOf('function vayuma_fd_render_quick_bar('));
  assert.ok(body.includes(`href="crop_health.php#ch-scout"`));
  assert.ok(body.includes(`crop_health.php' . ($cid > 0 ? '?crop=' . $cid : '') . '#ch-scout'`));
  assert.ok(body.includes('vy-ent-card__since') && body.includes(`(string)$stage['note']`));
  assert.ok(body.includes('fd_bento_harvest_unset') && body.includes('isLivestock'));
  assert.doesNotMatch(body, /calendar\.php\?focus=plan#fc-add-h/);
  const lang = read('includes/lang_dashboard.php');
  assert.ok(lang.includes(`'fd_bento_harvest_unset' => 'Harvest date not recorded'`));
  assert.ok(lang.includes(`'fd_bento_harvest_unset' => 'Tarehe ya mavuno haijawekwa'`));
});

test('Zone 2 shows concise finance totals and links to the full ledgers', () => {
  const php = read('farmer_dashboard.php');
  assert.ok(php.includes(`require_once __DIR__ . '/lib/farm_expenses.php';`));
  assert.ok(php.includes('vayuma_expense_season_summary($conn, $userId, $farmId)'));
  for (const key of ['fd_zone_expenses', 'fd_zone_sales', 'fd_zone_net', 'fd_zone_expense_records',
    'fd_zone_sale_records', 'fd_zone_cashflow_formula']) assert.ok(php.includes(key), key);
  assert.ok(php.includes('expenses.php?farm='), 'details stay on the farm-scoped ledger page');
  assert.doesNotMatch(php, /vayuma_fd_render_pulse\(/, 'large duplicate pulse card removed');
});

test('setup pin remains localized and community stays in the navigation', () => {
  const lib = read('lib/farmer_dashboard.php');
  assert.ok(lib.includes(`if (empty($state['open']) || empty($state['steps'])) return '';`));
  const php = read('farmer_dashboard.php');
  assert.ok(php.includes('<?php if ($fdSetupShown): ?>') && php.includes('<?= vayuma_fd_render_setup($fdSetup, $fdLang) ?>'));
  assert.ok(php.indexOf('fd-setup-pin') < php.indexOf('fd-zone-wx'), 'setup renders before the four zones');
  assert.ok(php.includes("'Local Pulse' => 'farmer_community.php'"));
  assert.doesNotMatch(php, /vayuma_fh_render_community_preview\(/, 'community feed is not duplicated on the overview');
});

test('crop health embeds the scouting log with all required fields', () => {
  const page = read('crop_health.php');
  assert.ok(page.includes('id="ch-scout"'));
  for (const field of ['name="scout_date"', 'name="farm_id"', 'name="plot_id"', 'name="crop_stage"',
      'name="pressure"', 'name="action_taken"', 'name="followup_date"', 'name="notes"']) assert.ok(page.includes(field), field);
  assert.ok(page.includes(`$_POST['ch_action']) && $_POST['ch_action'] === 'scout'`));
  assert.ok(page.includes('vayuma_csrf_valid()') && page.includes('vayuma_owned_farm($conn, $farmId, $userId)'));
  assert.ok(page.includes(`vayuma_farm_activity_log($conn, $farmId, $userId, 'scouting'`));
  assert.ok(page.includes(`$_GET['crop']`));
  assert.ok(read('includes/farm_workspace.php').includes(`'scouting' => 'Scouting'`));
});

test('new dashboard strings exist in English and Kiswahili', () => {
  const lang = read('includes/lang_dashboard.php');
  for (const key of ['fd_actions_title', 'fd_actions_add', 'fd_qabar_title', 'fd_qabar_money',
      'fd_qabar_scout', 'fd_bento_harvest_unset', 'fd_cash_title', 'fd_cash_sub', 'fd_cash_expenses',
      'fd_cash_sales', 'fd_cash_balance', 'fd_cash_open', 'fd_cash_empty', 'fd_cash_proxy',
      'fd_log_title', 'fd_log_alerts', 'fd_log_empty']) {
    assert.equal(lang.split(`'${key}' =>`).length - 1, 2, key);
  }
});

test('reorder styles stack safely and stay brace-balanced', () => {
  const css = read('assets/css/farmer-dashboard.css');
  assert.ok(css.includes('.vy-bento-row--action { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); }'));
  assert.ok(css.includes('.fd-quickbar__row { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 160px), 1fr)); gap: 10px; }'));
  assert.ok(css.includes('.fd-row-solo > * { grid-column: 1 / -1; }'));
  assert.ok(css.includes('.fd-stack { display: grid; gap: var(--space-grid); align-content: start; min-width: 0; }'));
  assert.ok(css.includes('.fd-cash__row { display: flex; align-items: baseline; justify-content: space-between; gap: 12px;'));
  assert.ok(css.includes('.vy-ent-card__since { margin: 6px 0 0;'));
  assert.ok(balanced(css));
  assert.ok(read('farmer_dashboard.php').includes('assets/css/farmer-dashboard.css?v=19'));
});
