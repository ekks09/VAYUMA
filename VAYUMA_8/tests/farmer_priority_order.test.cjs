// Priority-first farmer dashboard: Schedule/Weather, Action Center, Quick Field
// Actions, Crops + Objectives/Snapshot, Market & Cashflow, Log + Setup.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs'), path = require('node:path');
const root = path.join(__dirname, '../vayuma');
const read = f => fs.readFileSync(path.join(root, f), 'utf8');
const balanced = s => { let d = 0; for (const c of s.replace(/\/\*[\s\S]*?\*\//g, '')) { if (c === '{') d++; if (c === '}') d--; if (d < 0) return false; } return d === 0; };

test('addendum priority stack: setup, hub, quick bar, crops, pulse, location+log, community', () => {
  const php = read('farmer_dashboard.php');
  // 4-zone spec: the Quick Field Actions bar left Overview (its four
  // actions now live in the dock Log sheet); Zone 2 cash grid sits in its
  // place in the stack. The remaining sections fold into <details> below.
  const needles = ['vayuma_fd_render_setup($fdSetup', 'id="dash-action-hub"', 'fd_zone_expenses',
    'vayuma_fd_render_enterprises_bento(', 'id="dash-objectives"', 'vayuma_fd_render_pulse(',
    'vayuma_fd_render_farm($selectedFarm', 'id="dash-activity"', 'vayuma_fh_render_community_preview('];
  const pos = needles.map(n => php.indexOf(n));
  for (const [i, n] of needles.entries()) assert.ok(pos[i] !== -1, `missing ${n}`);
  // 4-zone order: header -> Zone 1 weather -> Zone 2 cash -> setup pin ->
  // Zone 3 focus -> Zone 4 crop progress -> fold-away hub/enterprises/
  // pulse/farm/community. (Zone 2 now precedes the setup pin by spec.)
  assert.ok(php.indexOf('vy-workspace-bar') < php.indexOf('fd-zone-wx'), 'weather bar after header');
  assert.ok(php.indexOf('fd-zone-wx') < php.indexOf('fd_zone_expenses'), 'cash grid after weather bar');
  assert.ok(php.indexOf('fd_zone_expenses') < php.indexOf('id="dash-action-hub"'), 'cash grid before hub');
  assert.ok(php.indexOf('id="dash-action-hub"') < php.indexOf('vayuma_fd_render_enterprises_bento('), 'hub before enterprises');
  assert.ok(php.indexOf('vayuma_fd_render_enterprises_bento(') < php.indexOf('id="dash-objectives"'), 'enterprises before objectives');
  assert.ok(php.indexOf('id="dash-objectives"') < php.indexOf('vayuma_fd_render_pulse('), 'objectives before pulse');
  assert.ok(php.indexOf('vayuma_fd_render_pulse(') < php.indexOf('vayuma_fd_render_farm($selectedFarm'), 'pulse before farm card');
  assert.ok(php.indexOf('vayuma_fd_render_farm($selectedFarm') < php.indexOf('id="dash-activity"'), 'farm before activity');
  assert.ok(php.indexOf('id="dash-activity"') < php.indexOf('vayuma_fh_render_community_preview('), 'activity before community');
  assert.ok(php.indexOf('vy-workspace-bar__title') < php.indexOf('vayuma_fd_render_setup($fdSetup'), 'setup sits below the greeting header');
  assert.doesNotMatch(php, /id="dash-actions"/, 'redundant Row 2 Action Center merged into the hub');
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
  const body = lib.slice(lib.indexOf('function vayuma_fd_render_quick_bar('), lib.indexOf('function vayuma_fd_render_cashflow('));
  for (const href of ['calendar.php#fc-add-h', 'expenses.php', 'add_produce.php', 'crop_health.php']) assert.ok(body.includes(href), href);
  assert.doesNotMatch(body, /schemes\.php|help_support\.php/);
  assert.ok(body.includes(`data-fd-quick="' . count($actions)`));
});

test('Action Hub merges timeline, todos and checklist with one status line', () => {
  const php = read('farmer_dashboard.php');
  assert.ok(php.includes(`vayuma_fd_render_timeline($fdTl, $fdActionStackHtml, $fdLang, $fdCategoryLabel, ['bare' => true, 'farm_id' => $farmId])`));
  assert.ok(php.includes(`'today_open' => $fdActionOpen`));
  assert.ok(php.includes('vayuma_fh_render_action_summary('));
  const hubAt = php.indexOf('$fdActionStackHtml =');
  assert.ok(hubAt !== -1);
  const stack = php.slice(hubAt, hubAt + 700);
  assert.ok(stack.includes('$intelTodosHtml') && stack.includes('$dailyPlanHtml'));
  assert.ok(stack.includes(`href="calendar.php#fc-add-h"`));
  assert.doesNotMatch(php, /id="dash-actions"/);
  for (const script of ['assets/js/today-hub.js?v=5', 'assets/js/daily-plan.js?v=4', 'assets/js/farm-intelligence.js?v=1']) assert.ok(php.includes(script), script);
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

test('pulse pairs expenses with recorded sales, listings, List Produce + Record actions', () => {
  const lib = read('lib/farmer_dashboard.php');
  assert.ok(lib.includes('function vayuma_fd_render_pulse('));
  const end = lib.indexOf('function vayuma_fd_render_cashflow(');
  const body = lib.slice(lib.indexOf('function vayuma_fd_render_pulse('), end === -1 ? undefined : end);
  for (const key of ['fd_pulse_expenses', 'fd_pulse_sales', 'fd_pulse_listings', 'fd_pulse_empty', 'fd_pulse_list', 'fd_pulse_record']) assert.ok(body.includes(key), key);
  assert.ok(body.includes(`href="expenses.php"`));
  assert.ok(body.includes(`href="add_produce.php"`));
  const php = read('farmer_dashboard.php');
  assert.ok(php.includes(`require_once __DIR__ . '/lib/farm_expenses.php';`));
  assert.ok(php.includes('vayuma_expense_season_summary($conn, $userId, $farmId)'));
  assert.ok(php.includes('vayuma_fd_render_pulse(is_array($cashSummary) ? $cashSummary : null, $fdPulseListings, $fdLang, $fdMarketExtraHtml)'));
});

test('setup hides at 100% and is pinned under the greeting, community at row 6', () => {
  const lib = read('lib/farmer_dashboard.php');
  assert.ok(lib.includes(`if (empty($state['open']) || empty($state['steps'])) return '';`));
  const php = read('farmer_dashboard.php');
  assert.ok(php.includes('<?php if ($fdSetupShown): ?>') && php.includes('<?= vayuma_fd_render_setup($fdSetup, $fdLang) ?>'));
  assert.ok(php.indexOf('fd-setup-pin') < php.indexOf('id="dash-action-hub"'), 'setup renders before the Action Hub');
  assert.ok(php.includes('vayuma_fh_render_community_preview('));
  assert.ok(php.includes('array_slice($activities, 0, 5)'));
  assert.ok(php.includes(`href="notifications.php"`));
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
  assert.ok(read('farmer_dashboard.php').includes('assets/css/farmer-dashboard.css?v=16'));
});
