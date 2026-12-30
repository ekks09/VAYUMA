'use strict';
/** Regression tests for the Render HTTP cron wrappers and Actions schedulers. */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const root = path.resolve(__dirname, '..', '..');
const php = process.env.VAYUMA_PHP || path.resolve(__dirname, '..', 'bin/php');
const phpAvailable = spawnSync(php, ['-v'], { encoding: 'utf8' }).status === 0;
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');
const feedWorkflow = read('.github/workflows/community-feed-refresh.yml');
const cronWorkflow = read('.github/workflows/cron.yml');
const jobNames = ['ai_triggers', 'reminders_digests', 'farm_calendar', 'daily_plan', 'subscription_tick', 'paystack_reconcile'];

function runPhp(code, env = {}) {
  return spawnSync(php, ['-d', 'display_errors=0', '-r', code], {
    cwd: path.join(root, 'VAYUMA_8'), encoding: 'utf8', timeout: 30000,
    env: { ...process.env, ...env },
  });
}

test('all six HTTP entry points are guarded and do not include CLI-only scripts', () => {
  const helper = read('VAYUMA_8/vayuma/lib/cron/http_runner.php');
  assert.match(helper, /PHP_BINDIR \. '\/php'/, 'the actual PHP CLI binary is invoked from Apache');
  assert.match(helper, /proc_open\(/, 'the CLI job runs as a child');
  assert.match(helper, /hash_equals\(/, 'authentication remains constant-time');
  assert.match(helper, /cron_script_missing/, 'missing deployment file has a safe response, not a PHP fatal');
  for (const job of jobNames) {
    const endpoint = read(`VAYUMA_8/vayuma/api/cron/${job}.php`);
    assert.match(endpoint, new RegExp(`vayuma_cron_http_handle\\('${job}'\\)`));
    assert.doesNotMatch(endpoint, /(?:require|include)(?:_once)?\s+__DIR__\s*\.\s*'\/\.\.\/cron\//,
      'api/cron/../cron points back to api/cron, not to the CLI worker directory');
    assert.ok(cronWorkflow.includes(`/api/cron/${job}.php`), `${job} stays scheduled`);
  }
  assert.equal((cronWorkflow.match(/if: \$\{\{ !cancelled\(\) && steps\.preflight\.outcome == 'success' \}\}/g) || []).length, 5,
    'later ticks still execute when an earlier tick fails (but the job stays red)');
  const db = read('VAYUMA_8/vayuma/config/db.php');
  assert.match(db, /PHP_SAPI === 'cli'[\s\S]*?exit\(1\)/, 'database bootstrap fails a CLI cron nonzero');
});

test('cron response decisions and native subprocess fixtures pass without live services',
  { skip: phpAvailable ? false : 'no PHP runtime' }, () => {
    const r = spawnSync(php, [path.join(root, 'VAYUMA_8/vayuma/tests/cron_http_runner_tests.php')], {
      cwd: path.join(root, 'VAYUMA_8'), encoding: 'utf8', timeout: 30000,
    });
    assert.equal(r.status, 0, r.stdout + r.stderr);
    assert.match(r.stdout, /\d+ passed, 0 failed/);
    assert.doesNotMatch(r.stdout + r.stderr, /test-only-not-a-real-credential|private stack detail|private output/);
  });

test('database bootstrap reports CLI configuration failure with nonzero exit',
  { skip: phpAvailable ? false : 'no PHP runtime' }, () => {
    const file = path.join(root, 'VAYUMA_8/vayuma/config/db.php');
    const r = runPhp(`require ${JSON.stringify(file)}; echo 'SHOULD_NOT_REACH';`, {
      APP_ENV: 'staging', DB_HOST: 'no-server.example.invalid', DB_PORT: '4000',
      DB_USER: '', DB_PASSWORD: '', DB_NAME: '', DB_DIAGNOSTICS: '0',
    });
    // php-wasm's CLI shim returns 0 for exit(N); the production-image test
    // runs native PHP and verifies the real nonzero exit status.
    const nativeExit = spawnSync(php, ['-r', 'exit(7);']).status === 7;
    if (nativeExit) assert.equal(r.status, 1, r.stdout + r.stderr);
    assert.match(r.stderr, /VAYUMA database unavailable/);
    assert.doesNotMatch(r.stdout + r.stderr, /SHOULD_NOT_REACH|no-server|4000/);
  });

test('invalid cron header fails closed at every endpoint before starting a child',
  { skip: phpAvailable ? false : 'no PHP runtime' }, () => {
    for (const job of jobNames) {
      const file = path.join(root, `VAYUMA_8/vayuma/api/cron/${job}.php`);
      const r = runPhp(`$_SERVER['HTTP_X_CRON_SECRET']='wrong'; require ${JSON.stringify(file)};`, {
        VAYUMA_CRON_SECRET: 'test-only-not-a-real-credential',
      });
      assert.equal(r.status, 0, `${job}: ${r.stderr}`);
      assert.deepEqual(JSON.parse(r.stdout), { ok: false, error: 'unauthorized' }, job);
      assert.doesNotMatch(r.stdout + r.stderr, /test-only-not-a-real-credential/);
    }
  });

test('Community schedule uses one of two server-side credentials, never runner publication', () => {
  assert.match(feedWorkflow, /INGEST_TOKEN: \$\{\{ secrets\.VAYUMA_COMMUNITY_INGEST_TOKEN \}\}/);
  assert.match(feedWorkflow, /CRON_TOKEN: \$\{\{ secrets\.VAYUMA_CRON_SECRET \}\}/);
  assert.match(feedWorkflow, /endpoint="\$APP_BASE_URL\/cron\/community_ingest\.php"\n\s+header="X-Ingest-Token: \$INGEST_TOKEN"/);
  assert.match(feedWorkflow, /endpoint="\$APP_BASE_URL\/api\/cron\/community_feed\.php"\n\s+header="X-CRON-SECRET: \$CRON_TOKEN"/);
  assert.match(feedWorkflow, /if \[ "\$AUTH_MODE" = 'dedicated' \]/);
  assert.match(feedWorkflow, /elif \[ "\$AUTH_MODE" = 'cron' \]/);
  assert.match(feedWorkflow, /::error title=No server-side refresh credential::/);
  assert.match(feedWorkflow, /Runner-side fetching cannot publish to the deployed Community API/);
  assert.doesNotMatch(cronWorkflow, /"\$APP_BASE_URL\/api\/cron\/community_feed\.php"/,
    'the general cron must not become a second Community scheduler');
});

test('credential selection behaves correctly with absent, cron-only and dedicated secrets', () => {
  const start = feedWorkflow.indexOf('      - name: Select a server-side ingestion credential');
  const bodyStart = feedWorkflow.indexOf('        run: |\n', start) + '        run: |\n'.length;
  const bodyEnd = feedWorkflow.indexOf('      - name: Set up Python', bodyStart);
  assert.ok(start >= 0 && bodyStart >= 0 && bodyEnd > bodyStart);
  const script = feedWorkflow.slice(bodyStart, bodyEnd).replace(/^ {10}/gm, '');
  const temp = fs.mkdtempSync(path.join(os.tmpdir(), 'vayuma-ingest-credentials-'));
  try {
    for (const [dedicated, cron, mode, status] of [
      ['', '', null, 1], ['', 'test-cron', 'cron', 0], ['test-dedicated', 'test-cron', 'dedicated', 0],
    ]) {
      const out = path.join(temp, 'outputs');
      fs.writeFileSync(out, '');
      const r = spawnSync('bash', ['-e', '-c', script], {
        cwd: root, encoding: 'utf8',
        env: { ...process.env, INGEST_TOKEN: dedicated, CRON_TOKEN: cron, GITHUB_OUTPUT: out },
      });
      assert.equal(r.status, status, r.stderr + r.stdout);
      const output = fs.readFileSync(out, 'utf8');
      assert.equal(output.trim(), mode ? `mode=${mode}` : '');
      assert.doesNotMatch(output + r.stdout + r.stderr, /test-cron|test-dedicated/);
    }
  } finally { fs.rmSync(temp, { recursive: true, force: true }); }
});

test('normalisation unwraps the cron JSON envelope without losing source health',
  { skip: spawnSync('jq', ['--version'], { encoding: 'utf8' }).status === 0 ? false : 'jq unavailable' }, () => {
    const chunk = feedWorkflow.slice(feedWorkflow.indexOf('      - name: Normalise server-side summary'));
    const expression = chunk.match(/jq -c --arg mode "\$AUTH_MODE" '([\s\S]*?)' \\/);
    assert.ok(expression, 'use the actual workflow jq expression');
    const source = { id: 'publisher', status: 'ok', records_received: 2 };
    const summary = { ok: true, sources: [source], overall: 'ok', generated_at: '2026-12-30T00:00:00Z', artifact_posts: 2 };
    for (const [mode, value] of [
      ['dedicated', summary],
      ['cron', { ok: true, cron: 'community_feed', summary }],
    ]) {
      const r = spawnSync('jq', ['-c', '--arg', 'mode', mode, expression[1]], {
        encoding: 'utf8', input: JSON.stringify(value),
      });
      assert.equal(r.status, 0, r.stderr);
      const normalized = JSON.parse(r.stdout);
      assert.equal(normalized.path, 'server');
      assert.equal(normalized.auth_mode, mode);
      assert.equal(normalized.overall, 'ok');
      assert.equal(normalized.artifact_posts, 2);
      assert.deepEqual(normalized.sources, [source]);
    }
  });
