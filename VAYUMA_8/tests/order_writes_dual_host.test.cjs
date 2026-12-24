'use strict';
/*
 * Order WRITES, and hosts that carry both order tables at once.
 *
 * Two facts drive this file, both read out of the repository:
 *
 *  1. The legacy `orders` table (staging/sql/01_attached_schema_REFERENCE.sql:449) stores money in
 *     its status enum: ENUM('pending','accepted','rejected','cancelled','paid','completed'). The
 *     M-Pesa and bank settlement paths therefore say UPDATE orders SET status='paid'.
 *  2. mp_orders (database/migrations/2026_12_marketplace_store.sql:32, widened by
 *     paystack_marketplace_split.sql + paystack_checkout_integrity.sql) has NO 'paid' status —
 *     status is ENUM('pending','accepted','declined','completed','cancelled') and payment lives in
 *     payment_status ENUM('unpaid','pending','paid','refund_pending').
 *
 * So the settlement SQL cannot be retargeted by renaming a table: on a marketplace host it would
 * write an enum value that does not exist, and the buyer's money would land with the order still
 * unpaid. These tests execute the write layer against a fake mysqli for every host shape.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');
const fs = require('node:fs');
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
  // mysqli's own $affected_rows cannot be written by a subclass in this embedder, so the double
  // answers through vaAffectedRows, which vayuma_mo_affected() reads first.
  public int $vaAffectedRows = 1;
  private array $bound = [];
  private array $rows = [];
  public function __construct(private $handler, int $affected = 1) { $this->vaAffectedRows = $affected; }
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
  public array $tx = [];
  public function __construct(
    private array $tables = [],
    private array $routes = [],
    private int $affected = 1,
    private bool $failPrepare = false
  ) {}
  public function prepare(string $query): mysqli_stmt|false {
    if ($this->failPrepare) return false;
    if (!str_contains($query, 'information_schema')) $this->queries[] = preg_replace('/\\s+/', ' ', $query);
    $tables = $this->tables; $routes = $this->routes; $affected = $this->affected;
    if (str_contains($query, 'information_schema.tables')) {
      return new FakeStmt(static function (array $bound) use ($tables) {
        return in_array((string)($bound[0] ?? ''), $tables, true) ? [['1' => '1']] : [];
      });
    }
    $rows = $this->routeFor($query);
    return new FakeStmt(static function () use ($rows) { return $rows; }, $affected);
  }
  private function routeFor(string $query): array {
    foreach ($this->routes as $needle => $rows) {
      if ($needle !== '' && str_contains($query, $needle)) return $rows;
    }
    return [];
  }
  #[\\ReturnTypeWillChange] public function begin_transaction(int $flags = 0, ?string $name = null): bool { $this->tx[] = 'begin'; return true; }
  #[\\ReturnTypeWillChange] public function commit(int $flags = 0, ?string $name = null): bool { $this->tx[] = 'commit'; return true; }
  #[\\ReturnTypeWillChange] public function rollback(int $flags = 0, ?string $name = null): bool { $this->tx[] = 'rollback'; return true; }
}
`;

// The route table is matched by substring against the recorded statement, first hit wins.
function run({ tables, routes = {}, affected = 1, failPrepare = false, call }) {
  const body = [
    'mysqli_report(MYSQLI_REPORT_OFF);',
    DOUBLES,
    `require_once ${JSON.stringify(path.join(app, 'lib/market_orders.php'))};`,
    `$conn = new FakeDb(${JSON.stringify(tables)}, json_decode(${JSON.stringify(JSON.stringify(routes))}, true) ?: [], ${affected}, ${failPrepare ? 'true' : 'false'});`,
    `$out = ${call};`,
    'echo json_encode(["out" => $out, "queries" => $conn->queries, "tx" => $conn->tx]);',
  ].join('\n');
  const result = spawnSync(php, ['-d', 'display_errors=1', '-d', 'auto_prepend_file=', '-r', body], {
    encoding: 'utf8', timeout: 60000, env: { PATH: process.env.PATH },
  });
  if (process.env.DUMP_PHP) console.log('RAW>>' + result.stdout + '||' + result.stderr + '<<');
  assert.equal(result.status, 0, `php exited ${result.status}: ${result.stderr}`);
  assert.notEqual(result.stdout.trim(), '', 'php produced no output at all');
  assert.doesNotMatch(result.stdout, /Fatal error|Parse error|Warning:/i, `php fault in output: ${result.stdout.slice(0, 400)}`);
  return JSON.parse(result.stdout);
}

const MP_ORDER = [{
  id: 91, order_code: 'VM-91', listing_id: 7, buyer_id: 7, seller_id: 3, quantity: '3.00', unit: 'kg',
  unit_price: '120.00', total_amount: '360.00', status: 'pending', payment_status: 'unpaid',
  payment_method: 'cash', fulfilment: 'pickup', delivery_address: null, buyer_note: null,
  stock_reserved: 0, created_at: '2026-12-20 09:00:00',
}];

test('settling a legacy order writes the money value into status', () => {
  const r = run({ tables: ['orders'], call: 'vayuma_mo_mark_paid($conn, 5)' });
  assert.deepEqual(r.queries, ["UPDATE orders SET status='paid' WHERE id=? AND status='accepted'"]);
  assert.equal(r.out.ok, true);
  assert.equal(r.out.source, 'orders');
});

test('settling a marketplace order writes payment_status, because mp_orders has no paid status', () => {
  const r = run({ tables: ['mp_orders'], call: 'vayuma_mo_mark_paid($conn, 5)' });
  assert.equal(r.queries.length, 1);
  assert.match(r.queries[0], /UPDATE mp_orders SET payment_status='paid'/);
  assert.doesNotMatch(r.queries[0], /SET status='paid'/,
    'mp_orders.status is ENUM(pending,accepted,declined,completed,cancelled) — writing status=\'paid\' there is an invalid value');
  assert.match(r.queries[0], /WHERE id=\? AND status='accepted'/, 'the guard the legacy statement had is kept');
});

test('a host with both tables settles the ledger table, not the newest one', () => {
  // payments.order_id keys into the classic table and has no column saying which table an id came
  // from, so when both exist the id means the legacy row. vayuma_mo_order_table_for_id() is the
  // legacy-first counterpart of the readers' marketplace-first preference.
  const r = run({ tables: ['mp_orders', 'orders'], call: 'vayuma_mo_mark_paid($conn, 5)' });
  assert.match(r.queries[0], /^UPDATE orders SET status='paid'/);
  assert.equal(r.out.source, 'orders');
});

test('a settlement that finds no order says so instead of reporting success', () => {
  const gone = run({ tables: ['orders'], affected: 0, call: 'vayuma_mo_mark_paid($conn, 5)' });
  assert.equal(gone.out.ok, false, 'admin_bank_verify.php relies on affected_rows === 1 to reject a double click');
  const none = run({ tables: [], call: 'vayuma_mo_mark_paid($conn, 5)' });
  assert.equal(none.out.reason, 'no-order-table');
  assert.deepEqual(none.queries, [], 'no write is attempted against a table that is not there');
});

test('a buyer cancel on a legacy host keeps the buyer_id scoping', () => {
  const r = run({ tables: ['orders'], call: 'vayuma_mo_cancel_by_buyer($conn, 5, 7)' });
  assert.match(r.queries[0], /UPDATE orders SET status = 'cancelled'/);
  assert.match(r.queries[0], /AND buyer_id = \?/, 'a member must not be able to cancel someone else\'s order');
  assert.match(r.queries[0], /AND status = 'pending'/);
  assert.equal(r.out.ok, true);
});

test('a buyer cancel on a marketplace host goes through the transition engine', () => {
  // The marketplace cancel does more than flip a column: it restores the listing quantity, raises a
  // refund when money has moved and notifies the seller. Reusing that path is the point.
  const r = run({
    tables: ['mp_orders'],
    // An accepted order is the case where stock was already taken, so cancel must give it back.
    routes: { 'FROM mp_orders WHERE id = ? LIMIT 1 FOR UPDATE': [{ ...MP_ORDER[0], status: 'accepted', stock_reserved: 1 }] },
    call: 'vayuma_mo_cancel_by_buyer($conn, 91, 7)',
  });
  const all = r.queries.join(' ;; ');
  assert.match(all, /SELECT \* FROM mp_orders WHERE id = \? LIMIT 1 FOR UPDATE/, 'delegated, not renamed');
  assert.match(all, /UPDATE mp_orders SET status=\?, stock_reserved=\? WHERE id=\?/);
  assert.match(all, /UPDATE produce_listings SET quantity=quantity\+\?/, 'the listing gets its stock back');
  assert.equal(r.out.ok, true);
  assert.equal(r.out.status, 'cancelled');
  assert.ok(r.tx.includes('commit'), 'the transition owns its transaction');
});

test('a seller response on a legacy host is a plain guarded update', () => {
  const r = run({ tables: ['orders'], call: "vayuma_mo_seller_respond($conn, 5, 3, 'accepted')" });
  assert.match(r.queries[0], /UPDATE orders SET status=\? WHERE id=\? AND seller_id=\? AND status='pending'/);
  assert.equal(r.out.ok, true);
  assert.equal(r.out.status, 'accepted');
});

test('a seller response on a marketplace host runs the same rules as the store screen', () => {
  const r = run({
    tables: ['mp_orders'],
    routes: { 'FROM mp_orders WHERE id = ? LIMIT 1 FOR UPDATE': [{ ...MP_ORDER[0], seller_id: 3 }] },
    call: "vayuma_mo_seller_respond($conn, 91, 3, 'accepted')",
  });
  const all = r.queries.join(' ;; ');
  assert.match(all, /UPDATE mp_orders SET status=\?, stock_reserved=\? WHERE id=\?/);
  assert.match(all, /UPDATE produce_listings SET quantity=quantity-\?/, 'accepting takes stock, atomically');
  assert.equal(r.out.status, 'accepted');
});

test('a bad decision or a foreign table name reaches no SQL at all', () => {
  const bogus = run({ tables: ['orders'], call: "vayuma_mo_seller_respond($conn, 5, 3, 'whatever')" });
  assert.equal(bogus.out.reason, 'bad-decision');
  assert.deepEqual(bogus.queries, []);
  const injected = run({ tables: ['orders'], call: "vayuma_mo_cancel_by_buyer($conn, 5, 7, 'orders; DROP TABLE users; --')" });
  assert.equal(injected.out.reason, 'no-order-table');
  assert.deepEqual(injected.queries, [], 'the table name is whitelisted, never interpolated raw');
});

test('a host with both tables shows the buyer both halves of their history', () => {
  const mp = [{ row_source: 'mp_orders', id: 91, order_code: 'VM-91', listing_id: 7, buyer_id: 7, seller_id: 3, produce_name: 'Maize 2kg', location: 'Kisumu', image: null, quantity: '3.00', unit: 'kg', unit_price: '120.00', total_amount: '360.00', status: 'accepted', payment_status: 'paid', payment_method: 'paystack', fulfilment: 'pickup', delivery_address: null, buyer_note: null, stock_reserved: 1, seller_name: 'Achieng F.', buyer_phone: null, created_at: '2026-12-20 09:00:00' }];
  const legacy = [{ row_source: 'orders', id: 12, order_code: null, listing_id: 4, buyer_id: 7, seller_id: 9, produce_name: 'Tomatoes', location: 'Nakuru', image: null, quantity: '2.00', unit: 'kg', unit_price: '95.00', total_amount: '190.00', status: 'paid', payment_status: 'paid', payment_method: null, fulfilment: null, delivery_address: null, buyer_note: null, stock_reserved: 0, seller_name: 'Otieno F.', buyer_phone: null, created_at: '2026-12-01 07:00:00' }];
  const r = run({
    tables: ['mp_orders', 'orders'],
    // One route for the merged statement: the double matches the first needle found in the SQL,
    // and a UNION query contains both branch texts.
    routes: { 'UNION ALL': [...mp, ...legacy], 'FROM mp_orders o': mp, 'FROM orders o': legacy },
    call: 'vayuma_mo_buyer_recent_orders($conn, 7, 10)',
  });
  assert.match(r.queries[0], /UNION ALL/, 'both tables are read');
  assert.match(r.queries[0], /LIMIT 10/, 'and the page cap still applies to the merged list');
  assert.equal(r.out.length, 2, 'a migrated buyer sees the pre-migration order too');
  assert.deepEqual(r.out.map((row) => row.source), ['mp_orders', 'orders']);
  assert.deepEqual(r.out.map((row) => row.status_bucket), ['paid', 'paid'],
    "mp_orders says accepted+payment_status=paid; the legacy table says status='paid' — one vocabulary");
});

test('counts sum across both tables instead of counting one era', () => {
  const r = run({
    tables: ['mp_orders', 'orders'],
    routes: { 'FROM mp_orders WHERE': [{ pending: 2, accepted: 1, total: 4, paid: 3 }], 'FROM orders WHERE': [{ pending: 1, accepted: 0, total: 2, paid: 1 }] },
    call: 'vayuma_mo_buyer_counts($conn, 7)',
  });
  assert.equal(r.out.pending, 3, '2 on mp_orders + 1 on orders');
  assert.equal(r.out.orders, 6);
  assert.equal(r.out.paid, 4);
  assert.equal(r.out.source, 'mp_orders', 'the reader-facing label is still the primary table');
  const paidRule = r.queries.join(' ;; ');
  assert.match(paidRule, /mp_orders WHERE buyer_id = \?/);
  assert.match(paidRule, /payment_status = 'paid'/, 'mp_orders keeps money in its own column');
  assert.match(paidRule, /FROM orders WHERE buyer_id = \?/, 'the legacy table is aggregated separately');
});

test('the seller screen gets its orders without touching a table the host lacks', () => {
  // seller_orders.php prepared its legacy block unguarded: on a marketplace host prepare() returned
  // false and the next line fataled with "Call to a member function bind_param() on false", taking
  // the farmer's whole order screen down.
  const r = run({
    tables: ['mp_orders'],
    routes: { 'FROM mp_orders o': [{ id: 91, order_code: 'VM-91', listing_id: 7, buyer_id: 7, seller_id: 3, produce_name: 'Maize', location: 'Kisumu', image: null, quantity: '3.00', unit: 'kg', unit_price: '120.00', total_amount: '360.00', status: 'pending', payment_status: 'paid', payment_method: 'paystack', fulfilment: 'pickup', delivery_address: 'ABC', buyer_note: 'morning', stock_reserved: 1, buyer_name: 'Jane M.', buyer_phone: '0700000000', created_at: '2026-12-20 09:00:00' }] },
    call: 'vayuma_mo_seller_orders($conn, 3, 40)',
  });
  assert.equal(r.out.length, 1);
  assert.equal(r.out[0].source, 'mp_orders');
  assert.equal(r.out[0].buyer_name, 'Jane M.', 'the seller reads the counterparty as the buyer');
  assert.equal(r.out[0].buyer_phone, '0700000000');
  assert.equal(r.out[0].payment_method, 'paystack');
  assert.equal(r.out[0].status_bucket, 'pending', 'paid money does not make the order accepted');
  const legacy = run({ tables: ['orders'], routes: { 'FROM orders o': [{ id: 12, order_code: null, listing_id: 4, buyer_id: 7, seller_id: 3, produce_name: 'Tomatoes', location: 'Nakuru', image: null, quantity: '2.00', unit: 'kg', unit_price: '95.00', total_amount: '190.00', status: 'rejected', payment_status: 'unpaid', payment_method: null, fulfilment: null, delivery_address: null, buyer_note: null, stock_reserved: 0, buyer_name: 'Jane M.', buyer_phone: '0711', created_at: '2026-12-01' }] }, call: 'vayuma_mo_seller_orders($conn, 3, 40)' });
  assert.equal(legacy.out[0].status_bucket, 'declined', "the legacy table says 'rejected'");
  const none = run({ tables: [], call: 'vayuma_mo_seller_orders($conn, 3, 40)' });
  assert.deepEqual(none.out, []);
  assert.deepEqual(none.queries, [], 'and no statement is attempted');
});

test('every settlement and cancellation site now goes through the layer', () => {
  const read = (rel) => fs.readFileSync(path.join(app, rel), 'utf8');
  const money = {
    'mpesa_lib.php': 'vayuma_mo_mark_paid',
    'auth/admin_bank_verify.php': 'vayuma_mo_mark_paid',
    'auth/cancel_order.php': 'vayuma_mo_cancel_by_buyer',
    'update_order_status.php': 'vayuma_mo_seller_respond',
    'seller_orders.php': 'vayuma_mo_seller_orders',
  };
  for (const [rel, fn] of Object.entries(money)) {
    const src = read(rel);
    assert.ok(src.includes(fn), `${rel} does not call ${fn}()`);
    assert.ok(src.includes('market_orders.php'), `${rel} calls the layer without requiring it`);
  }
  // Three sites hand their legacy SQL over completely: they must not name the table at all.
  for (const rel of ['mpesa_lib.php', 'auth/admin_bank_verify.php', 'auth/cancel_order.php', 'seller_orders.php']) {
    const src = read(rel);
    assert.doesNotMatch(src, /\bUPDATE orders\b/, `${rel} still writes the legacy orders table itself`);
    assert.doesNotMatch(src, /\bFROM orders\b/, `${rel} still reads the legacy orders table itself`);
  }
  // The seller response page keeps its legacy transaction - it is still the schema most installs
  // run on - but only behind an explicit resolution of which table the id belongs to.
  const page = read('update_order_status.php');
  assert.match(page, /FROM orders o/);
  assert.match(page, /UPDATE orders SET status=\?/);
  const guard = page.indexOf('vayuma_mo_order_table_for_id');
  const legacy = page.indexOf('FROM orders o');
  assert.ok(guard !== -1 && guard < legacy,
    'the legacy statements must sit behind the table resolution, not run before it is known');
  assert.doesNotMatch(read('seller_orders.php'), /\$orders->num_rows|\$orders->fetch_assoc/,
    'seller_orders.php still treats $orders as a mysqli_result');
  assert.ok(read('my_orders.php').includes('vayuma_mo_orders_table'),
    'the buyer ledger page still assumes one order table');
});

test('the checkout screens resolve the schema before naming a table', () => {
  const shapes = [
    [['mp_orders', 'payments'], { table: 'mp_orders', listing_column: 'listing_id', has_payments: true }],
    [['orders', 'payments'], { table: 'orders', listing_column: 'produce_listing_id', has_payments: true }],
    [['mp_orders', 'orders', 'payments'], { table: 'orders', listing_column: 'produce_listing_id', has_payments: true }],
    [['mp_orders'], { table: 'mp_orders', listing_column: 'listing_id', has_payments: false }],
  ];
  for (const [tables, expected] of shapes) {
    const r = run({ tables, call: 'vayuma_mo_checkout_schema($conn)' });
    assert.deepEqual(r.out, expected, `host with ${tables.join('+')}`);
  }
  const none = run({ tables: [], call: 'vayuma_mo_checkout_schema($conn)' });
  assert.equal(none.out, null, 'no order table means no checkout lookup is attempted at all');
});

test('receipt, delivery and produce pages name no order table themselves', () => {
  const read = (rel) => fs.readFileSync(path.join(app, rel), 'utf8');
  for (const rel of ['payment_success.php', 'mpesa_pending.php', 'mpesa_receipt.php', 'deliveries.php', 'request_delivery.php', 'my_produce.php']) {
    const src = read(rel);
    assert.doesNotMatch(src, /\bFROM orders\b/, `${rel} still hard-codes the legacy order table`);
    assert.ok(src.includes('market_orders.php'), `${rel} never loads the compat layer`);
  }
  // The three receipt pages share the same skip: no order table, or no payments ledger.
  for (const rel of ['payment_success.php', 'mpesa_pending.php', 'mpesa_receipt.php']) {
    const src = read(rel);
    assert.match(src, /vayuma_mo_checkout_schema\(\$conn\)/, `${rel} does not resolve the schema`);
    assert.match(src, /has_payments/, `${rel} ignores whether the payments ledger exists`);
    assert.match(src, /\{\$checkoutSchema\['listing_column'\]\}|\$checkoutSchema\['listing_column'\]/,
      `${rel} still assumes the listing key is called produce_listing_id`);
  }
  // my_produce counts requests on every table the host has, so a migrated farmer is not under-counted.
  const produce = read('my_produce.php');
  assert.match(produce, /vayuma_mo_order_sources\(\$conn\)/, 'pending request counts no longer span one table only');
  assert.match(produce, /implode\(' \+ ', \$pendingParts\)/, 'the per-table counts are added');
});
