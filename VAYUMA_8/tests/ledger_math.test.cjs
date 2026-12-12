// VAYUMA — ledger money math unit tests (2026-12-12 money UI spec, Phase 1).
// Runs the pure helpers in vayuma/lib/ledger.php through the PHP CLI.
const { test } = require('node:test');
const assert = require('node:assert/strict');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');

const phpBin = process.env.VAYUMA_PHP || 'php';
const lib = path.join(__dirname, '..', 'vayuma', 'lib', 'ledger.php');

function run(expr) {
  const script = `<?php require ${JSON.stringify(lib)}; ${expr}`;
  const tmp = path.join(os.tmpdir(), 'vy_ledger_math_' + Math.random().toString(36).slice(2) + '.php');
  fs.writeFileSync(tmp, script);
  const r = spawnSync(phpBin, [tmp], { encoding: 'utf8', timeout: 20000 });
  fs.unlinkSync(tmp);
  assert.strictEqual(r.status, 0, `php failed: ${r.stderr}`);
  return JSON.parse(r.stdout);
}

test('kes(): signs, decimals, true minus, grouping', () => {
  const out = run('echo json_encode([vayuma_ledger_kes(1130000), vayuma_ledger_kes(-300000), vayuma_ledger_kes(0), vayuma_ledger_kes(450000, true), vayuma_ledger_kes(4050), vayuma_ledger_kes(12345678900)]);');
  assert.strictEqual(out[0], "KES\u{00A0}11,300");
  assert.strictEqual(out[1], "\u{2212}KES\u{00A0}3,000");
  assert.strictEqual(out[2], "KES\u{00A0}0");
  assert.strictEqual(out[3], "+KES\u{00A0}4,500");
  assert.strictEqual(out[4], "KES\u{00A0}40.50");
  assert.strictEqual(out[5], "KES\u{00A0}123,456,789");
});

test('kes_short(): signed compact centre text', () => {
  const out = run('echo json_encode([vayuma_ledger_kes_short(1130000), vayuma_ledger_kes_short(-300000), vayuma_ledger_kes_short(0), vayuma_ledger_kes_short(120000000), vayuma_ledger_kes_short(-250000000)]);');
  assert.strictEqual(out[0], "+11,300");
  assert.strictEqual(out[1], "\u{2212}3,000");
  assert.strictEqual(out[2], "0");
  assert.strictEqual(out[3], "+1.2M");
  assert.strictEqual(out[4], "\u{2212}2.5M");
});

test('centre size classes follow the length ladder', () => {
  const out = run('echo json_encode([vayuma_ledger_centre_class(400000), vayuma_ledger_centre_class(12345600), vayuma_ledger_centre_class(123456700)]);');
  assert.strictEqual(out[0], 'is-full');
  assert.strictEqual(out[1], 'is-mid');
  assert.strictEqual(out[2], 'is-compact');
});

test('gaugeArcs(): empty state returns no arcs', () => {
  const out = run('echo json_encode(vayuma_ledger_gauge_arcs(0, 0));');
  assert.deepStrictEqual(out, []);
});

test('gaugeArcs(): single-sided states draw one full arc', () => {
  const sale = run('echo json_encode(vayuma_ledger_gauge_arcs(400000, 0));');
  assert.strictEqual(sale.length, 1);
  assert.strictEqual(sale[0].type, 'sale');
  assert.strictEqual(sale[0].offset, 0);
  const exp = run('echo json_encode(vayuma_ledger_gauge_arcs(0, 300000));');
  assert.strictEqual(exp.length, 1);
  assert.strictEqual(exp[0].type, 'expense');
});

test('gaugeArcs(): both arcs — gap only when both exist, offsets ordered', () => {
  const out = run('echo json_encode(vayuma_ledger_gauge_arcs(1850000, 720000));');
  assert.strictEqual(out.length, 2);
  const C = 2 * Math.PI * 52;
  // sales first
  assert.strictEqual(out[0].type, 'sale');
  assert.strictEqual(out[1].type, 'expense');
  // gap applied: dash < share*C for both
  const shareS = 1850000 / (1850000 + 720000);
  assert.ok(out[0].dash < C * shareS, 'gap shrinks the dash');
  assert.ok(out[0].dash > C * shareS - 8, 'gap is ~4px');
  // offset of expense = -(share of sales arc incl gap-removed rounding)
  assert.ok(out[1].offset < 0);
  assert.ok(Math.abs(out[1].offset + C * shareS) < 2, 'expense arc starts where sales ends');
});

test('gaugeArcs(): tiny share is drawn at the 3% minimum, numbers stay real', () => {
  const out = run('echo json_encode(vayuma_ledger_gauge_arcs(10000000, 50000));');
  const C = 2 * Math.PI * 52;
  assert.strictEqual(out.length, 2);
  assert.ok(out[1].dash + 4 >= C * 0.03 - 0.6, 'tiny expense drawn at the 3% share (dash = share*C - gap)');
  assert.ok(out[0].dash <= C * 0.97 + 1, 'difference taken from the larger arc');
});

test('net state: profit / loss / even / none carry words, not colour', () => {
  const out = run('echo json_encode([vayuma_ledger_net_state(1850000, 720000), vayuma_ledger_net_state(300000, 600000), vayuma_ledger_net_state(500000, 500000), vayuma_ledger_net_state(0, 0)]);');
  assert.deepStrictEqual(out, ['profit', 'loss', 'even', 'none']);
});
