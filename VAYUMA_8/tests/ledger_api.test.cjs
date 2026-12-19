/**
 * VAYUMA ledger API + page contract tests (2026-12-12 money UI spec §12).
 * PHP-side: integer cents, cursor pagination, idempotent add, soft delete,
 * ETag summary, CSV export, entry-sheet validation contract.
 */
const { test } = require('node:test');
const assert = require('node:assert');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

const root = __dirname;
const php = process.env.VAYUMA_PHP || 'php';
const read = (p) => fs.readFileSync(path.join(root, '..', 'vayuma', p), 'utf8');

function phpRun(code) {
  const out = execFileSync(php, ['-r', code], { cwd: path.join(root, '..'), encoding: 'utf8' });
  return out.trim();
}

test('summary: integer cents + one formula source (no FLOAT money)', () => {
  const lib = read('lib/ledger.php');
  assert.ok(/CAST\(ROUND\(COALESCE\(SUM\([es]\.amount\),0\)\*100\) AS SIGNED\)/.test(lib), 'money sums as integer cents');
  assert.ok(!lib.includes('floatval('), 'no float money in the ledger core');
  assert.ok(lib.includes('function vayuma_ledger_summary('), 'single summary function');
  assert.ok(lib.includes('function vayuma_ledger_kes(') && lib.includes('function vayuma_ledger_gauge_arcs('));
});

test('entries: cursor pagination (occurred_on,id) with no OFFSET', () => {
  const lib = read('lib/ledger.php');
  assert.ok(lib.includes('cursor: occurred_on|type|id') && lib.includes("explode('|', $cursor)"), 'cursor encodes occurred_on|type|id');
  assert.ok(/ORDER BY occurred_on DESC, type DESC, id DESC/.test(lib), 'stable cursor order');
  assert.ok(/LIMIT " \. \(int\)/.test(lib) || lib.includes('LIMIT $lim'), 'keyset page size');
  const codeOnly = lib.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\*.*$/gm, '').replace(/\/\/.*$/gm, '');
  assert.ok(!/\bOFFSET\b/.test(codeOnly), 'never OFFSET');
});

test('summary endpoint: ETag + 304 + private cache', () => {
  const api = read('api/ledger/summary.php');
  assert.ok(api.includes('http_response_code(304)') && api.includes('HTTP_IF_NONE_MATCH'), 'If-None-Match -> 304');
  assert.ok(api.includes("Cache-Control: private, no-cache"), 'never shared cache');
  assert.ok(api.includes('etag'), 'ETag header');
});

test('summary SQL has required WHERE whitespace and reports failures instead of fabricated zero totals', () => {
  const lib = read('lib/ledger.php');
  assert.match(lib, /FROM farm_expenses e WHERE '\s*\. ltrim\(\$where\)/);
  assert.match(lib, /FROM farm_sales s WHERE '\s*\. ltrim\(\$where\)/);
  assert.match(lib, /FROM farm_expenses e WHERE '\s*\. ltrim\(\$where\).*GROUP BY/s);
  assert.match(lib, /'available' => true/);
  assert.match(lib, /\$out\['available'\] = false/);
  assert.match(lib, /ledger_summary_unavailable/);
  const api = read('api/ledger/summary.php');
  assert.match(api, /WHERE id=\? AND user_id=\? AND status='active'/,
    'active status uses a single-quoted string literal for MySQL/TiDB compatibility');
  assert.match(api, /farm_access_denied/);
  assert.match(api, /temporarily unavailable/);
  const apiHt = read('api/.htaccess');
  const ledgerHt = read('api/ledger/.htaccess');
  assert.doesNotMatch(apiHt, /\|summary\)\\\.php/,
    'do not globally allow every summary.php basename');
  assert.match(ledgerHt, /^(?:[\s\S]*<FilesMatch "\^\(summary\|entries\|entry\)\\\.php\$">)/,
    'only the API files in the ledger route directory receive access');
});

test('entry endpoint: idempotent add + soft delete + restore + fresh summary', () => {
  const api = read('api/ledger/entry.php');
  assert.ok(api.includes('vayuma_ledger_find_by_uuid'), 'client_uuid de-duplicates adds');
  assert.ok(api.includes("'duplicate' => true"), 'replayed add returns the original row');
  assert.ok(api.includes('vayuma_ledger_soft_delete'), 'DELETE soft-deletes');
  assert.ok(api.includes('vayuma_ledger_restore'), 'POST restore=1 undoes a delete');
  assert.ok(api.includes('vayuma_ledger_summary'), 'every mutation returns a fresh summary');
  assert.ok(/\$amount <= 0|\(float\)\$amount <= 0|\$amount > 0/.test(api), 'amount must be > 0');
  assert.ok(api.includes('9999999.99'), 'amount ceiling enforced');
});

test('entries endpoint: filters + filtered totals + CSV export', () => {
  const api = read('api/ledger/entries.php');
  ['type', 'category', 'crop_id', 'q', 'from', 'to', 'payment'].forEach((f) => assert.ok(api.includes(f), f));
  assert.ok(api.includes('vayuma_ledger_filtered_totals'), 'filtered totals from the one totals fn');
  assert.ok(api.includes("=== 'csv'") && api.includes('fputcsv'), 'CSV export streams real rows');
});

test('migration adds money columns as safe types (TiDB)', () => {
  const sql = fs.readFileSync(path.join(root, '..', 'staging', 'sql', '08_ledger_money_columns_REVIEW.sql'), 'utf8');
  assert.ok(sql.includes('client_uuid CHAR(36)'));
  assert.ok(sql.includes('deleted_at DATETIME NULL'));
  assert.ok(sql.includes('payment_method VARCHAR(12)'));
  assert.ok(sql.includes('buyer'));
  assert.ok(!/FLOAT|DOUBLE/.test(sql), 'no floating money types');
});

test('entry sheet contract: decimal amount, client_uuid, date <= today, save gating', () => {
  const sheets = read('includes/components/ledger_sheets.php');
  assert.ok(sheets.includes('inputmode="decimal"'), 'decimal keypad');
  assert.ok(sheets.includes('data-entry-id'), 'edit target id');
  assert.ok(sheets.includes('client_uuid'), 'idempotency key field');
  assert.ok(sheets.includes('data-entry-save'), 'save button hook');
  assert.ok(sheets.includes('maxlength="200"'), 'note capped at 200');
  const js = read('assets/js/ledger-live.js');
  assert.ok(js.includes('/^\\d+(\\.\\d{1,2})?$/.test(v)'), 'amount <= 2 decimals');
  assert.ok(js.includes("n > 9999999.99"), 'amount ceiling');
  assert.ok(js.includes("saveBtn.disabled = !ok"), 'Save disabled until valid');
  assert.ok(js.includes('data-saving'), 'Saving… double-tap guard');
});

test('live module: one renderer, ledger:changed, ETag refresh, reduced motion', () => {
  const js = read('assets/js/ledger-live.js');
  assert.ok(js.includes("new CustomEvent('ledger:changed'"), 'single change event for all mounts');
  assert.ok(js.includes('If-None-Match'), 'conditional summary refresh');
  assert.ok(js.includes("document.addEventListener('visibilitychange'") && js.includes("window.addEventListener('online'"), 'refresh triggers');
  assert.ok(js.includes('prefers-reduced-motion'), 'count-up skipped for reduced motion');
  assert.ok(js.includes('450'), '450 ms count-up');
  assert.ok(read('farmer_dashboard.php').includes('aria-live="polite" data-net-live'), 'screen-reader net announcement');
  assert.ok(js.includes('client_uuid'), 'queue replay keeps the idempotency key');
});

test('gauge mounts: 132 card + 160 breakdown + 168 page, gap 4 only-when-both', () => {
  const dash = read('farmer_dashboard.php');
  assert.ok(dash.includes('vayuma_ledger_gauge_markup($fdLedgerSum, 132, true'), '132px card gauge');
  const page = read('expenses.php');
  assert.ok(page.includes('vayuma_ledger_gauge_markup($sum, 168, true'), '168px page gauge');
  const lib = read('lib/ledger.php');
  assert.ok(lib.includes("' gauge--' . (int)$size"), 'sheet/page size classes');
  assert.ok(lib.includes('($both ? $gap : 0)'), 'gap only when both sides exist');
});

test('ledger page: filters, day groups, Show 30 more, three empty states, no infinite scroll', () => {
  const page = read('expenses.php');
  assert.ok(page.includes('ledgerFilters') && page.includes('name="type"'), 'filter chip row');
  assert.ok(page.includes('ledger-daygroup') && page.includes('Today'), 'date-grouped list');
  assert.ok(page.includes('Show 30 more'), 'explicit pagination');
  assert.ok(page.includes('No entries match these filters') && page.includes('No entries yet'), 'empty states');
  assert.ok(page.includes('content-visibility:auto'), 'render performance');
  assert.ok(!page.includes('infinite') && !page.includes('scrollBottom'), 'no infinite scroll');
  assert.ok(page.includes('Entry deleted') && page.includes('Undo'), 'delete + undo');
});

test('money card states: State A zero-records copy + two buttons, State B gauge + legend', () => {
  const dash = read('farmer_dashboard.php');
  assert.ok(read('includes/lang_dashboard.php').includes('Record your first sale or expense'), 'State A copy (lang)');
  assert.ok(dash.includes('data-money-waiting'), '1 waiting to sync badge');
  assert.ok(dash.includes('data-ledger-filter="sale"') && dash.includes('data-ledger-filter="expense"'), 'legend rows as filters');
  assert.ok(dash.includes('data-entry-open="sale"') && dash.includes('data-entry-open="expense"'), 'entry sheet presets');
  const lang = read('includes/lang_dashboard.php');
  ['fd_money_title', 'fd_money_state_profit', 'fd_money_state_loss', 'fd_money_state_even',
    'fd_money_empty', 'fd_money_waiting', 'fd_money_recovered', 'fd_ledger_go'].forEach((k) => {
    assert.ok(lang.includes(`'${k}' =>`), 'EN+SW key ' + k);
    assert.strictEqual((lang.match(new RegExp(`'${k}' =>`, 'g')) || []).length, 2, k + ' in both languages');
  });
});

test('sw: user data cleared on logout, ledger mutations queued with Idempotency-Key', () => {
  const sw = fs.readFileSync(path.join(root, '..', 'vayuma', 'sw.js'), 'utf8');
  assert.ok(/logout|caches\.delete|clear\(\)/.test(sw), 'logout clears user data');
  const app = read('assets/js/ledger-live.js');
  assert.ok(app.includes("'Idempotency-Key'"), 'mutations carry the idempotency key header');
});
