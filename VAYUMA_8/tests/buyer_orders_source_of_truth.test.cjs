'use strict';
/*
 * Buyer order reads resolve to the table this host actually has.
 *
 * Grounding, from the repository (never assumed):
 *   - api/market/checkout.php → lib/market_orders.php:206 INSERTs into `mp_orders`
 *     (created by database/migrations/2026_12_marketplace_store.sql).
 *   - No file under database/migrations/ creates a table named `orders`; the legacy shape
 *     comes from the bootstrap script staging/sql/01_attached_schema_REFERENCE.sql:449,
 *     which has `produce_listing_id`, `price_per_unit` and status
 *     ('pending','accepted','rejected','cancelled','paid','completed').
 *   - Yet ~30 PHP files still read `orders`, including buyer_dashboard.php,
 *     consumer_dashboard.php, includes/role_dashboard.php and includes/workspace_components.php.
 *
 * So the newest orders a buyer places were invisible on their own dashboard. These tests
 * execute the compat layer against a fake mysqli for all three host shapes. One process per
 * scenario: vayuma_mo_orders_table() memoises its resolution per connection per process.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const app = path.resolve(__dirname, '../vayuma');
const php = process.env.VAYUMA_PHP || path.resolve(__dirname, '../bin/php');

const DOUBLES = `
class FakeResult extends mysqli_result {
  private int $i = 0;
  public function __construct(private array $rows = []) {}
  public function fetch_assoc(): ?array { return $this->rows[$this->i++] ?? null; }
}
class FakeStmt extends mysqli_stmt {
  private array $bound = [];
  private array $rows = [];
  public function __construct(private $handler) {}
  public function bind_param(string $types, mixed &...$vars): bool { $this->bound = array_values($vars); return true; }
  public function execute(?array $params = null): bool {
    $r = ($this->handler)($this->bound);
    $this->rows = is_array($r) ? $r : [];
    return true;
  }
  public function get_result(): mysqli_result|false { return new FakeResult($this->rows); }
  #[\\ReturnTypeWillChange] public function close() { return true; }
}
class FakeDb extends mysqli {
  public array $queries = [];
  public function __construct(private array $tables = [], private array $orderRows = [], private bool $failPrepare = false) {}
  public function prepare(string $query): mysqli_stmt|false {
    if ($this->failPrepare) return false;
    // Only the data queries are recorded; the schema probe would otherwise be queries[0]
    // in every scenario and the assertions would be looking at the wrong statement.
    if (!str_contains($query, 'information_schema')) $this->queries[] = $query;
    $tables = $this->tables; $rows = $this->orderRows;
    if (str_contains($query, 'information_schema.tables')) {
      return new FakeStmt(static function (array $bound) use ($tables) {
        return in_array((string)($bound[0] ?? ''), $tables, true) ? [['1' => '1']] : [];
      });
    }
    return new FakeStmt(static function () use ($rows) { return $rows; });
  }
}
`;

/**
 * Run one scenario in a fresh PHP process.
 * @param {{tables:string[], rows?:array, call:string, failPrepare?:bool, requires?:string[]}} scenario
 */
function run(scenario) {
  const harness = [
    'mysqli_report(MYSQLI_REPORT_OFF);',
    DOUBLES,
    `require_once ${JSON.stringify(path.join(app, 'lib/market_orders.php'))};`,
    ...(scenario.requires || []).map((rel) => `require_once ${JSON.stringify(path.join(app, rel))};`),
    // Rows are handed over as JSON and decoded in PHP: {"k":1} is not a PHP array literal,
    // and a parse error in php -r surfaces as an empty body, not a message.
    `$conn = new FakeDb(${JSON.stringify(scenario.tables)}, json_decode(${JSON.stringify(JSON.stringify(scenario.rows || []))}, true) ?: [], ${scenario.failPrepare ? 'true' : 'false'});`,
    `$out = ${scenario.call};`,
    'echo json_encode(["out" => $out, "queries" => $conn->queries]);',
  ].join('\n');
  const result = spawnSync(php, ['-d', 'display_errors=1', '-d', 'auto_prepend_file=', '-r', harness], {
    encoding: 'utf8', timeout: 60000, env: { PATH: process.env.PATH },
  });
  if (process.env.DUMP_PHP) console.log('STDOUT>>' + result.stdout + '<<\nSTDERR>>' + result.stderr + '<<');
  assert.equal(result.status, 0, `php exited ${result.status}: ${result.stderr}`);
  // display_errors is on so an uncaught Error reaches stdout and the assertion below names it;
  // with it off, php -r exits 0 with an empty body and JSON.parse reports a mysterious EOF.
  assert.notEqual(result.stdout.trim(), '', 'php produced no output at all');
  assert.doesNotMatch(result.stdout, /Fatal error|Parse error|Warning:/i, `php fault in output: ${result.stdout.slice(0, 260)}`);
  return JSON.parse(result.stdout);
}

const MP_ROW = { id: 91, order_code: 'VM-91', listing_id: 7, produce_name: 'Maize 2kg', image: null, location: 'Kisumu', quantity: '3.00', unit: 'kg', unit_price: '120.00', total_amount: '360.00', status: 'declined', payment_status: 'unpaid', fulfilment: 'pickup', seller_name: 'Achieng F.', created_at: '2026-12-20 09:00:00' };
const LEGACY_ROW = { id: 12, order_code: null, listing_id: 4, produce_name: 'Tomatoes', image: null, location: 'Nakuru', quantity: '2.00', unit: 'kg', unit_price: '95.00', total_amount: '190.00', status: 'paid', payment_status: 'paid', fulfilment: 'pickup', seller_name: 'Otieno F.', created_at: '2026-12-18 07:00:00' };

test('a marketplace host reads mp_orders and normalises its status', () => {
  const r = run({ tables: ['mp_orders'], rows: [MP_ROW], call: 'vayuma_mo_buyer_recent_orders($conn, 5, 5)' });
  assert.match(r.queries[0], /FROM mp_orders/, 'the marketplace table is the source');
  assert.match(r.queries[0], /o\.unit_price/, 'mp_orders column names, not the legacy ones');
  assert.equal(r.out.length, 1);
  assert.equal(r.out[0].source, 'mp_orders');
  assert.equal(r.out[0].status_bucket, 'declined', "mp_orders spells it 'declined'");
  assert.equal(r.out[0].produce_name, 'Maize 2kg');
});

test('a legacy host still reads orders, and its statuses map onto the same vocabulary', () => {
  const r = run({ tables: ['orders'], rows: [{ ...LEGACY_ROW, status: 'rejected' }], call: 'vayuma_mo_buyer_recent_orders($conn, 5, 5)' });
  assert.match(r.queries[0], /FROM orders/);
  assert.match(r.queries[0], /price_per_unit AS unit_price/, 'legacy columns are aliased, not guessed');
  assert.equal(r.out[0].status_bucket, 'declined', "orders spells it 'rejected'");
  const paid = run({ tables: ['orders'], rows: [LEGACY_ROW], call: 'vayuma_mo_buyer_recent_orders($conn, 5, 5)' });
  assert.equal(paid.out[0].status_bucket, 'paid', "orders stores money state in status; mp_orders does not");
});

test('a host with neither table reports unavailable instead of inventing zeros', () => {
  const counts = run({ tables: [], call: 'vayuma_mo_buyer_counts($conn, 5)' });
  assert.equal(counts.out.source, null);
  for (const key of ['pending', 'accepted', 'orders', 'paid']) {
    assert.equal(counts.out[key], null, `${key} must be null, not 0 — the strip renders an em dash`);
  }
  assert.equal(counts.queries.length, 0, 'beyond the schema probe, no order query runs against a missing table');
  const rows = run({ tables: [], call: 'vayuma_mo_buyer_recent_orders($conn, 5, 5)' });
  assert.deepEqual(rows.out, []);
});

test('counts aggregate on the live table with the per-era paid rule', () => {
  const r = run({
    tables: ['mp_orders'],
    rows: [{ pending: 2, accepted: 1, total: 4, paid: 3 }],
    call: 'vayuma_mo_buyer_counts($conn, 5)',
  });
  assert.match(r.queries[0], /payment_status = 'paid'/, 'mp_orders keeps money in its own column');
  assert.equal(r.out.pending, 2);
  assert.equal(r.out.accepted, 1);
  assert.equal(r.out.orders, 4, "'orders' is the total count key consumer_dashboard renders");
  assert.equal(r.out.paid, 3);
  assert.equal(r.out.source, 'mp_orders');
  const legacy = run({
    tables: ['orders'],
    rows: [{ pending: 1, accepted: 0, total: 2, paid: 1 }],
    call: 'vayuma_mo_buyer_counts($conn, 5)',
  });
  assert.match(legacy.queries[0], /SUM\(status = 'paid'\)/, 'the legacy table has no payment_status column');
});

test('the status filter is whitelisted, and declines widen across both spellings', () => {
  const pending = run({ tables: ['mp_orders'], rows: [], call: "vayuma_mo_buyer_recent_orders($conn, 5, 5, ['pending'])" });
  assert.match(pending.queries[0], /AND o\.status IN \('pending'\)/);
  const widened = run({ tables: ['orders'], rows: [], call: "vayuma_mo_buyer_recent_orders($conn, 5, 5, ['declined'])" });
  assert.match(widened.queries[0], /IN \('declined','rejected'\)|IN \('declined', 'rejected'\)/,
    `a request for declined must also find rows stored as rejected: ${widened.queries[0].slice(0, 400)}`);
  const bogus = run({ tables: ['mp_orders'], rows: [MP_ROW], call: "vayuma_mo_buyer_recent_orders($conn, 5, 5, ['a\\'; DROP TABLE mp_orders; --'])" });
  assert.deepEqual(bogus.out, [], 'an unknown status yields nothing');
  assert.equal(bogus.queries.length, 0, 'and no SQL is built from it');
});

test('the result limit is clamped and an anonymous visitor short-circuits', () => {
  const clamped = run({ tables: ['mp_orders'], rows: [], call: 'vayuma_mo_buyer_recent_orders($conn, 5, 999)' });
  assert.match(clamped.queries[0], /LIMIT 200/, 'a caller cannot ask for an unbounded page');
  const zero = run({ tables: ['mp_orders'], rows: [], call: 'vayuma_mo_buyer_recent_orders($conn, 5, 0)' });
  assert.match(zero.queries[0], /LIMIT 1/);
  const anon = run({ tables: ['mp_orders'], rows: [MP_ROW], call: 'vayuma_mo_buyer_recent_orders($conn, 0, 5)' });
  assert.deepEqual(anon.out, [], 'no user id, no query');
  assert.equal(anon.queries.length, 0);
});

test('a prepare() failure degrades to empty rather than fatal', () => {
  const r = run({ tables: ['mp_orders'], rows: [], failPrepare: true, call: 'vayuma_mo_buyer_recent_orders($conn, 5, 5)' });
  assert.deepEqual(r.out, []);
  const counts = run({ tables: ['mp_orders'], rows: [], failPrepare: true, call: 'vayuma_mo_buyer_counts($conn, 5)' });
  assert.equal(counts.out.source, null, 'a host whose schema cannot be inspected is unavailable, not empty');
});

test('the dashboard layer no longer names the legacy table directly', () => {
  const files = [
    'buyer_dashboard.php', 'consumer_dashboard.php',
    'includes/role_dashboard.php', 'includes/workspace_components.php',
  ];
  for (const rel of files) {
    const src = fs.readFileSync(path.join(app, rel), 'utf8');
    assert.doesNotMatch(src, /\bFROM orders\b/, `${rel} still queries the legacy orders table directly`);
    assert.doesNotMatch(src, /\bUPDATE orders\b/, `${rel} still writes the legacy orders table directly`);
  }
  // And the compat layer is where the resolution lives.
  const lib = fs.readFileSync(path.join(app, 'lib/market_orders.php'), 'utf8');
  assert.match(lib, /function vayuma_mo_orders_table\(mysqli \$conn\)/);
  assert.match(lib, /function vayuma_mo_buyer_recent_orders\(/);
  assert.match(lib, /function vayuma_mo_buyer_counts\(/);
  assert.ok(fs.existsSync(path.join(app, 'marketplace_orders.php')), 'the mp_orders screen the cards now link to exists');
});

test('one process can hold two connections whose hosts differ', () => {
  // vayuma_mo_orders_table() memoises per connection. PHP reuses an object id as soon as the
  // object is freed, so a cache keyed on spl_object_id() alone would let the second connection
  // inherit the first host's table name — and this app does open a second connection
  // (includes/secondary_db.php). Order matters: each construction is followed by a drop.
  const r = run({
    tables: ['mp_orders'],
    call: `[
      vayuma_mo_orders_table(new FakeDb(['mp_orders'], [], false)),
      vayuma_mo_orders_table(new FakeDb(['orders'], [], false)),
      vayuma_mo_orders_table(new FakeDb([], [], false)),
      vayuma_mo_orders_table($conn)
    ]`,
  });
  assert.deepEqual(r.out, ['mp_orders', 'orders', null, 'mp_orders']);
});

test('the shared recent-orders card renders each host shape as a real card', () => {
  const markers = (html) => ({
    empty: html.includes('vy-rd-empty'),
    items: (html.match(/vy-rd-item__title/g) || []).length,
    hrefs: [...new Set([...html.matchAll(/href="([^"]+)"/g)].map((m) => m[1]))],
    pill: (html.match(/class="fw-tag/g) || []).length,
  });
  const scenario = (tables, rows) => run({
    tables, rows, requires: ['includes/role_dashboard.php'],
    call: 'vayuma_rd_card_recent_orders($conn, 7)',
  }).out;

  const empty = scenario(['mp_orders'], []);
  const noOrders = markers(empty);
  assert.equal(noOrders.empty, true, 'a buyer with no orders gets the empty state, not a blank card');
  assert.match(empty, /Buy|market_connect\.php/, 'the empty state carries a next step');
  assert.ok(noOrders.hrefs.includes('market_connect.php'), `expected the marketplace CTA, got ${noOrders.hrefs}`);

  const onMp = markers(scenario(['mp_orders'], [MP_ROW]));
  assert.equal(onMp.items, 1, 'one row rendered');
  assert.ok(onMp.hrefs.includes('marketplace_orders.php'), `mp_orders rows must deep-link to the marketplace order screen, got ${onMp.hrefs}`);
  assert.doesNotMatch(onMp.hrefs.join(','), /my_orders\.php/, 'a marketplace host has no orders table for my_orders.php to read');
  assert.match(empty + onMp.hrefs.join(','), /.*/, 'render executed');

  const onLegacy = markers(scenario(['orders'], [LEGACY_ROW]));
  assert.equal(onLegacy.items, 1);
  assert.ok(onLegacy.hrefs.includes('my_orders.php'), `legacy rows must stay on the screen that reads ${'orders'}, got ${onLegacy.hrefs}`);

  const broken = markers(scenario([], []));
  assert.equal(broken.items, 0, 'a host with no order table renders no phantom rows');
  assert.doesNotMatch(broken.hrefs.join(','), /my_orders|marketplace_orders/, 'and never links to a screen that cannot resolve');
  assert.ok(broken.empty || /unavailable/i.test(scenario([], [])), 'the card says it could not load rather than pretending to be empty');
});

test('the normalised row carries every field the buyer screens read from the old SELECT', () => {
  // my_orders.php used to read o.* straight out of the legacy table, so its markup can ask for
  // any column. Executed contract: the keys the markup touches must exist on both hosts, or the
  // page renders an empty cell rather than failing loudly.
  const readByMarkup = ['id', 'produce_name', 'location', 'image', 'quantity', 'unit', 'unit_price',
    'total_amount', 'status', 'seller_name', 'created_at'];
  for (const [tables, row] of [[['mp_orders'], MP_ROW], [['orders'], LEGACY_ROW]]) {
    const r = run({ tables, rows: [row], call: 'vayuma_mo_buyer_recent_orders($conn, 5, 5)' });
    for (const key of readByMarkup) {
      assert.ok(Object.prototype.hasOwnProperty.call(r.out[0], key), `${tables} host row is missing $order['${key}']`);
    }
  }
  const src = fs.readFileSync(path.join(app, 'my_orders.php'), 'utf8');
  for (const [, field] of src.matchAll(/\$o\['([a-z_]+)'\]/g)) {
    assert.ok(readByMarkup.includes(field) || field === 'status_bucket',
      `my_orders.php reads $order['${field}'] which the compat row does not guarantee — add it to readByMarkup and to the SELECTs`);
  }
});
