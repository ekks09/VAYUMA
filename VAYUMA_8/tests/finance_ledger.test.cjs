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

test('compact cash row replaces the removed top strip (2026-12-10 user mandate)', () => {
  // User quick fixes 2026-12-10: the three-tile EXPENSES/SALES/NET PROFIT strip
  // (includes/ledger_strip.php) is deleted; the dashboard keeps ONE compact
  // 3-column Cashflow row with a single "Open full ledger" link in the header.
  const dash = read('farmer_dashboard.php');
  assert.ok(!dash.includes('includes/ledger_strip.php'), 'mini strip no longer included');
  // 2026-12-12 money UI spec override: the rows card became the live gauge card — gauge + 2 legend rows + breakdown sheet.
  assert.ok(dash.includes('vayuma_ledger_gauge_markup('), 'one gauge component');
  assert.equal((dash.match(/data-ledger-filter=/g) || []).length, 2, 'legend rows filter the ledger');
  assert.ok(!dash.includes('class="fd-cash-row'), 'rows card replaced');
  assert.equal((dash.match(/fd_zone_cashflow_view/g) || []).length, 1, 'single Open full ledger link, in the card header');
  assert.ok(!/fd-zone-cash__action/.test(dash), 'no per-cell ledger links');
  assert.ok(!/fd-zone-cash__breakdown/.test(dash), 'category breakdown lives behind the full ledger link');
  // 2026-12-12 user override (mobile PWA card order): the Cashflow card
  // sits after the AI & digest deck and after the weather bar.
  assert.ok(dash.indexOf('includes/dashboard_command.php') > dash.indexOf('class="fd-zone-cash"'), 'cash row above the system deck (§7 override 2026-12-12)');
  assert.ok(dash.indexOf('class="fd-zone-wx') > dash.indexOf('class="fd-zone-cash"'), 'cash before weather (§7 override 2026-12-12)');
});

test('hero quick fixes: one status chip, one farms link, no raw entities', () => {
  // Same mandate: "View my farms" button removed (only "View all farms & fields"
  // stays), account-review + setup/GPS statuses merge into ONE top-right chip,
  // and the double-encoded &amp; entity is gone from the rendered label.
  const dash = read('farmer_dashboard.php');
  assert.ok(!dash.includes('fd-overview-hero__farm-link'), '"View my farms" button removed');
  assert.ok(!/&amp; fields/.test(dash), 'no double-encoded ampersand entities');
  assert.ok(dash.includes('View all farms & fields'), 'plain-text farms link kept');
  assert.ok(dash.includes('fd-overview-hero__status-chip'), 'combined status chip top-right');
  assert.ok(dash.includes('$fdCombinedStatusPrefix'), 'account review + setup/GPS share one chip');
  const lang = read('includes/lang_dashboard.php');
  assert.ok(lang.includes("'fd_zone_expenses' => 'Expenses'") && lang.includes("'fd_zone_sales' => 'Sales'"), 'compact row columns read Expenses / Sales');
  // 2026-12-12 user override: the net row label is "Net Profit".
  assert.ok(lang.includes("'fd_zone_net' => 'Net Profit'"), 'net row reads Net Profit');
});

test('money block leads the dashboard and overflow discipline is system-wide', () => {
  const dash = read('farmer_dashboard.php');
  // 2026-12-12 user override (mobile PWA card order).
  assert.ok(dash.indexOf('class="fd-zone-wx') > dash.indexOf('class="fd-zone-cash"'), 'cash before weather (§7 override 2026-12-12)');
  assert.ok(dash.indexOf('includes/dashboard_command.php') > dash.indexOf('class="fd-zone-cash"'), 'money above the system deck (§7 override 2026-12-12)');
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

test('T63: money card shows the account balance and the whole card opens the ledger', () => {
  const dash = read('farmer_dashboard.php');
  assert.ok(dash.includes('class="fd-money__card-link"'), 'stretched full-card link');
  assert.ok(dash.includes('data-money-balance'), 'balance rendered on the card (before opening)');
  assert.ok(dash.includes("vayuma_fd_tr('fd_money_balance'"), 'account balance label');
  assert.ok(dash.includes("vayuma_fd_tr('fd_money_title'"), 'Expenses & Revenue/Sales title');
  assert.ok(dash.includes("vayuma_fd_tr('fd_money_revenue'"), 'Revenue/Sales row label');
  assert.ok(dash.includes('data-money-card'), 'money card hook kept');
  const lang = read('includes/lang_dashboard.php');
  assert.ok(lang.includes("'fd_money_title' => 'Expenses & Revenue/Sales'"), 'card titled Expenses & Revenue/Sales');
  assert.ok(lang.includes("'fd_money_balance' => 'Account balance'"), 'balance label');
  assert.ok(lang.includes("'fd_money_revenue' => 'Revenue/Sales'"), 'Revenue/Sales label');
});

test('T63: ledger back routes home correctly and never to the dead farm_dashboard.php', () => {
  const p = read('expenses.php');
  assert.ok(p.includes('href="farmer_dashboard.php'), 'back goes to the real dashboard');
  assert.ok(!p.includes('farm_dashboard.php'), 'dead route gone');
  // every money page routes its back control to the real dashboard too
  for (const f of ['farm_expenses.php', 'farm_sales.php']) {
    assert.ok(read(f).includes('farmer_dashboard.php'), f + ' back routes home');
  }
});

test('T63: ledger hero, PWA fit and bottom-dock clearance', () => {
  const p = read('expenses.php');
  assert.ok(p.includes('ledger-hero__balance'), 'balance hero in the ledger');
  assert.ok(p.includes('ledger-hero__tiles'), 'Revenue/Sales + Expenses tiles');
  assert.ok(p.includes('class="ledger-actions"'), 'dock-aware action bar');
  assert.ok(!/position:sticky;bottom:0/.test(p), 'no action bar hiding under the dock');
  const css = read('assets/css/ledger.css');
  assert.ok(css.includes('.ledger-page { overflow-x: clip; }'), 'never scrolls sideways');
  assert.ok(css.includes('.ledger-filterbar { flex-wrap: wrap; overflow-x: visible; }'), 'filter chips wrap instead of h-scroll');
  assert.ok(css.includes('bottom: calc(var(--dock-height, 66px)'), 'actions float above the dock');
  assert.ok(css.includes('.ledger-hero__tiles'), 'hero tiles styled');
  assert.ok(css.includes('.fd-money__card-link'), 'full-card tap styled');
  assert.ok(css.includes('repeat(2, minmax(0, 1fr))'), 'tiles fit any viewport width');
});
