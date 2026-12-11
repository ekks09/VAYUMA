/**
 * finance_ledger — top Profit/Loss strip, dedicated expense/sale drill-down
 * pages with save states + offline queue, ledger categories, the 003
 * migration, and the AI-chat "previous sessions" scroll fix.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const app = path.join(__dirname, '..', 'vayuma');
const read = (p) => fs.readFileSync(path.join(app, p), 'utf8');
const count = (h, n) => h.split(n).length - 1;

test('top ledger strip: three clickable tiles with live P/L', () => {
  const strip = read('includes/ledger_strip.php');
  for (const tile of ['fd-ledger__tile--out', 'fd-ledger__tile--in', 'fd-ledger__tile--net']) {
    assert.ok(strip.includes(tile), tile);
  }
  assert.ok(strip.includes('Net Profit / Loss'), 'net label');
  assert.ok(strip.includes('is-positive') && strip.includes('is-negative'), 'signifiers');
  assert.ok(count(strip, 'tnum') >= 3, 'tabular numerals');
  assert.ok(strip.includes('farm_expenses.php') && strip.includes('farm_sales.php') && strip.includes('expenses.php'), 'drill-down links');
  assert.ok(strip.includes('vayuma_expense_season_summary'), 'live sums');
  const dash = read('farmer_dashboard.php');
  const stripAt = dash.indexOf("includes/ledger_strip.php");
  const deckAt = dash.indexOf("includes/dashboard_command.php");
  assert.ok(stripAt > 0 && stripAt < deckAt, 'strip sits near the top, above the deck');
});

test('ledger strip styling is mobile-first on VAYUMA surfaces with net sign colors', () => {
  const css = read('assets/css/dashboard.css');
  assert.ok(css.includes('.fd-ledger'), 'strip grid');
  assert.ok(css.includes('grid-template-columns: repeat(3, minmax(0, 1fr))'), 'three-part layout at every width');
  assert.ok(css.includes('clamp('), 'values scale instead of overflowing');
  assert.ok(css.includes('min-width: 0'), 'tiles can shrink');
  assert.ok(!/\.fd-ledger\s*\{[^}]*max-width:\s*640px/.test(css), 'no desktop-first stacked fallback');
  assert.ok(css.includes('@media (min-width: 720px)'), 'enhancement, not fallback');
  assert.ok(css.includes('.fd-ledger__tile--net.is-negative .fd-ledger__value'), 'negative signifier');
  assert.ok(css.includes('#FBBF24') && css.includes('#34D399'), 'token colors');
  assert.ok(css.includes('prefers-reduced-motion'), 'motion discipline');
  const strip = read('includes/ledger_strip.php');
  assert.ok(strip.includes('Net Profit / Loss · KES'), 'KES lives in the label');
  assert.ok(!/fd-ledger__value[^<]*KES/.test(strip), 'value lines are pure digits');
});

test('money block leads the dashboard and overflow discipline is system-wide', () => {
  const dash = read('farmer_dashboard.php');
  assert.ok(dash.indexOf('class="fd-zone-cash"') < dash.indexOf('class="fd-zone-wx'), 'cash before weather');
  assert.ok(dash.indexOf('class="fd-zone-cash"') < dash.indexOf('includes/dashboard_command.php'), 'money above the system deck');
  const css = read('assets/css/dashboard.css');
  assert.ok(css.includes('html body .fd-overview > .fd-zone-cash'), 'money block spacing');
  assert.ok(css.includes('min-width: 0;') && css.includes('overflow-wrap: break-word'), 'overflow guards');
  const tokens = read('assets/css/vayuma-tokens.css');
  assert.ok(tokens.includes('vy-overflow-discipline'), 'global guard block');
  assert.ok(tokens.includes('overflow-x: clip'), 'page shells never scroll sideways');
  const pages = read('assets/css/ledger-pages.css');
  assert.ok(pages.includes('@media (min-width: 720px)'), 'ledger pages are mobile-first');
  const brand = read('frontend/css/brand-system.css');
  assert.ok(brand.includes('min(70dvh, 560px)'), 'nav sheet uses dvh on mobile');
});

test('expenses page: daily/seasonal logging with save states and history', () => {
  const p = read('farm_expenses.php');
  for (const cat of ['seed', 'fertilizer', 'pesticide', 'labor', 'transport', 'veterinary', 'irrigation']) {
    assert.ok(p.includes("'" + cat + "'") || p.includes('"' + cat + '"'), 'category ' + cat);
  }
  assert.ok(p.includes("expense_action") && p.includes('value="add"') && p.includes('value="delete"'), 'add + delete');
  assert.ok(p.includes('vayuma_expense_save') && p.includes('vayuma_expense_list') && p.includes('vayuma_expense_delete'), 'ledger lib wired');
  assert.ok(p.includes('data-busy-label'), 'saving feedback');
  assert.ok(p.includes('data-offline-queue="farm_expense_add"'), 'offline save-and-return');
  assert.ok(p.includes('fd_save_flash'), 'save states');
  assert.ok(p.includes('fw-ledger-list'), 'history list');
});

test('sales page: produce, livestock products and other farm income', () => {
  const p = read('farm_sales.php');
  assert.ok(p.includes("'produce'") && p.includes("'livestock'") && p.includes("'other'"), 'sale categories');
  assert.ok(p.includes('milk, eggs, meat') || p.includes('maziwa, mayai'), 'milk/egg sales');
  assert.ok(p.includes('Other farm income') || p.includes('Mapato mengine'), 'other revenue');
  assert.ok(p.includes('vayuma_sale_save') && p.includes('vayuma_sale_list') && p.includes('vayuma_sale_delete'), 'sales lib wired');
  assert.ok(p.includes('data-offline-queue="farm_sale_add"') && p.includes('data-busy-label'), 'save states + offline');
  assert.ok(p.includes('quantity_unit'), 'units kept');
});

test('ledger categories widened in lib and migration', () => {
  const lib = read('lib/farm_expenses.php');
  assert.ok(lib.includes('"transport","veterinary"') || lib.includes("'transport','veterinary'"), 'enum widened');
  assert.ok(lib.includes("'transport','veterinary','other'"), 'validation widened');
  const sql = read('database/migrations/003_finance_ledger.sql');
  assert.ok(sql.includes('CREATE TABLE IF NOT EXISTS farm_expenses') && sql.includes('CREATE TABLE IF NOT EXISTS farm_sales'), 'tables stated');
  assert.ok(sql.includes("''veterinary''"), 'guarded enum widen');
  assert.ok(sql.includes('information_schema.COLUMNS'), 'idempotent guard');
  for (const sync of ['database/TIDB_SYNC_2026-12-10.sql', 'database/TIDB_SYNC_2026-12-10_ALL_IN_ONE.sql']) {
    assert.ok(read(sync).includes('003_finance_ledger'), sync + ' carries it');
  }
});

test('AI chat previous sessions scroll like the chat window', () => {
  const css = read('frontend/css/ai-chat.css');
  const body = css.match(/\.vy-sheet-body \{[^}]*\}/s)?.[0] || '';
  assert.ok(body.includes('min-height: 0'), 'flex child can shrink (chat-window fix)');
  assert.ok(body.includes('overflow-y: auto'), 'sheet body scrolls');
  const list = css.match(/\.vy-history-list \{[^}]*\}/s)?.[0] || '';
  assert.ok(list.includes('max-height') && list.includes('overflow-y: auto'), 'sessions list scrolls');
  assert.ok(list.includes('overscroll-behavior: contain'), 'contained overscroll');
});
