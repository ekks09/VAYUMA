// Runs the atomic stage idempotency suite (PHP, in-memory transactional fake)
// in both migration states. Skips when no php binary is available.
const test = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const script = path.join(__dirname, '../vayuma/tests/stage_idempotency_tests.php');
const php = process.env.PHP_BIN || 'php';
const probe = spawnSync(php, ['-v'], { encoding: 'utf8' });
const skip = probe.error ? 'no php binary on PATH (set PHP_BIN)' : false;

test('atomic stage idempotency (migration applied)', { skip }, () => {
  const r = spawnSync(php, [script], { encoding: 'utf8', env: { ...process.env, STAGE_IDEM_MIGRATION: '' } });
  assert.equal(r.status, 0, r.stdout + r.stderr);
  assert.match(r.stdout, /0 failed/);
});

test('atomic stage idempotency (migration missing: fail closed)', { skip }, () => {
  const r = spawnSync(php, [script], { encoding: 'utf8', env: { ...process.env, STAGE_IDEM_MIGRATION: 'missing' } });
  assert.equal(r.status, 0, r.stdout + r.stderr);
  assert.match(r.stdout, /0 failed/);
});
