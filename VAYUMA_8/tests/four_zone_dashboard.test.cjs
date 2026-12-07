// 4-Zone Farmer Dashboard (spec): Overview order is Top bar -> Zone 1
// greeting/weather -> Zone 2 cash grid -> Zone 3 Today's Focus -> Zone 4
// Active Crop Progress -> dock. No duplicate checklists, no contradictory
// forecast boxes, KES only, centre + opens the 4-action Log sheet.
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..', 'vayuma');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');
const dash = () => read('farmer_dashboard.php');
const lang = () => read('includes/lang_dashboard.php');

test('order: header -> weather bar -> cash grid -> focus -> crop progress', () => {
  const php = dash();
  const header = php.indexOf('vy-workspace-bar');
  const wx = php.indexOf('fd-zone-wx');
  const cash = php.indexOf('fd-zone-cash');
  const focus = php.indexOf('fd-zone-focus');
  const crop = php.indexOf('fd-zone-crop');
  assert.ok(header !== -1 && wx > header && cash > wx && focus > cash && crop > focus,
    `zone order header=${header} wx=${wx} cash=${cash} focus=${focus} crop=${crop}`);
});

test('Zone 1: two-line greeting, farm badge, single emerald weather bar', () => {
  const php = dash();
  const css = read('assets/css/four-zone-overview.css');
  assert.ok(php.includes('fd-greet-2line'), 'two-line greeting');
  assert.ok(php.includes('fd-farm-badge'), 'farm badge');
  assert.ok(php.includes('fd_zone_verified'), 'verified badge key');
  assert.ok(php.includes('fd_zone_wx_hold') && php.includes('fd_zone_wx_go'), 'spray verdict keys');
  assert.ok(css.includes('.fd-zone-wx'), 'weather bar styles');
  assert.ok(css.includes('linear-gradient(135deg, #10B981, #16A34A)'), 'solid emerald bar');
  assert.doesNotMatch(php, /No forecast/i, 'no contradictory forecast box');
});

test('Zone 2: 2x2 KES grid with green List pill', () => {
  const php = dash();
  const lib = read('lib/farmer_dashboard.php');
  const css = read('assets/css/four-zone-overview.css');
  for (const key of ['fd_zone_expenses', 'fd_zone_sales', 'fd_zone_net', 'fd_zone_listings', 'fd_zone_list']) {
    assert.ok(php.includes(key), key);
  }
  assert.ok(css.includes('.fd-zone-cash__list'), 'list pill styles');
  assert.ok(css.includes('#22C55E'), 'bright green accents');
  assert.doesNotMatch(lib, /'KSh '/, 'no KSh mixing in dashboard lib');
});

test("Zone 3: Today's Focus with week strip, task row and Ask AI", () => {
  const php = dash();
  const css = read('assets/css/four-zone-overview.css');
  const js = read('frontend/js/ai-chat.js');
  assert.ok(php.includes('fd-zone-today_focus') || php.includes('fd_zone_today_focus'), 'focus title key');
  assert.ok(php.includes('fd-zone-week'), 'week strip');
  assert.ok(php.includes('is-today'), 'active day highlight');
  assert.ok(php.includes('fd-zone-task'), 'task row');
  assert.ok(php.includes('data-ai-open'), 'Ask AI trigger');
  assert.ok(php.includes('data-ai-prompt'), 'Ask AI prompt prefill');
  assert.ok(css.includes('.fd-zone-task__box'), 'task checkbox styles');
  assert.ok(css.includes('width: 20px; height: 20px'), '18-20px checkbox');
  assert.ok(js.includes('[data-ai-open]'), 'ai-chat opens on data-ai-open');
});

test('Zone 4: Active Crop Progress with steps and mark-next-stage CTA', () => {
  const php = dash();
  const css = read('assets/css/four-zone-overview.css');
  assert.ok(php.includes('fd_zone_crop_progress'), 'card title key');
  for (const step of ['Land prep', 'Planting', 'Weeding', 'Harvest']) {
    assert.ok(php.includes(`'${step}'`), `step ${step}`);
  }
  assert.ok(php.includes('fd_zone_mark_next'), 'mark next key');
  assert.ok(php.includes('data-field-action="advance_stage"'), 'advance stage form');
  assert.ok(php.includes('fd-zone-crop__btn'), 'full-width CTA');
  assert.ok(css.includes('.fd-zone-crop__fill'), 'progress fill styles');
});

test('clutter cut: no Quick Field Actions bar, fold-away details, tailored cards moved', () => {
  const php = dash();
  const comm = read('farmer_community.php');
  assert.doesNotMatch(php, /vayuma_fd_render_quick_bar\(\$farmId/, 'quick bar gone from Overview');
  assert.ok((php.match(/fd-zone-more/g) || []).length >= 5, 'fold-away sections');
  assert.ok(comm.includes('vayuma_fh_render_focus'), 'tailored cards on Community tab');
  assert.doesNotMatch(php, /fd_fh_focus_title/, 'no tailored strip on Overview');
});

test('dock centre + opens the 4-action Log sheet', () => {
  const dock = read('includes/components/floating_nav.php');
  for (const act of ['Log Activity', 'Record Expense', 'List Produce', 'Crop Scouting']) {
    assert.ok(dock.includes(`'${act}'`), act);
  }
  assert.ok(dock.includes('vy-dock__logsheet'), 'log sheet class');
  assert.ok(dock.includes('m-sheet--panel'), 'sheet panel');
});

test('EN/SW zone keys present and natural', () => {
  const src = lang();
  for (const key of ['fd_zone_expenses', 'fd_zone_sales', 'fd_zone_net', 'fd_zone_listings',
    'fd_zone_today_focus', 'fd_zone_ask_ai', 'fd_zone_crop_progress', 'fd_zone_mark_next',
    'fd_greet_morning_l1', 'fd_zone_verified']) {
    assert.ok(src.includes(`'${key}'`), key);
  }
  assert.ok(src.includes('Habari ya asubuhi,'), 'SW two-line morning greeting');
  assert.ok(src.includes('Usinyunyize dawa leo'), 'SW hold-spraying line');
  assert.ok(src.includes('Lengo la Leo'), 'SW focus title');
});
