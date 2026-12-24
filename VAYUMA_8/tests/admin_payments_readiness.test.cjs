'use strict';
/*
 * Payments readiness observability in the Control Room (2026-12-24).
 *
 * 22 call sites gate checkout on the Paystack configuration through
 * includes/payment_gate.php, so one unset variable silently removed every pay button
 * and the only place that said why was health.php?check=payments — JSON nobody opens.
 * Staff Access now names the failing checks. These tests execute that reporting rather
 * than grepping for it: once per environment scenario, in a fresh PHP process, because
 * lib/paystack_client.php memoises paystack_client_config() statically and a
 * single-process matrix reports false failures.
 *
 * They also render the real panel markup and assert that no configuration VALUE ever
 * reaches the page: identifiers and descriptions only.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const { spawnSync } = require('node:child_process');
const { JSDOM } = require('jsdom');

const app = path.resolve(__dirname, '../vayuma');
const php = process.env.VAYUMA_PHP || path.resolve(__dirname, '../bin/php');

// Distinctive values: if any of these reaches the rendered page, the panel leaks secrets.
const SECRET_VALUES = [
  'sk_live_PROBESECRETNOTFORPAGE',
  'pk_live_PROBEPUBLICNOTFORPAGE',
  'whsec_PROBEBEEFNOTFORPAGE',
  'subscription-callback-probe.example.test',
  'marketplace-callback-probe.example.test',
  'webhook-callback-probe.example.test',
];
const FULL_ENV = {
  APP_ENV: 'production',
  PAYSTACK_ENV: 'live',
  PAYSTACK_SECRET_KEY: SECRET_VALUES[0],
  PAYSTACK_PUBLIC_KEY: SECRET_VALUES[1],
  PAYSTACK_WEBHOOK_SECRET: SECRET_VALUES[2],
  PAYSTACK_CURRENCY: 'KES',
  PAYSTACK_CAPABILITIES_CONFIRMED: '1',
  PAYSTACK_CHECKOUT_CHANNELS: 'card,mobile_money,bank',
  PAYSTACK_SUBSCRIPTION_CALLBACK_URL: 'https://subscription-callback-probe.example.test/return',
  PAYSTACK_MARKETPLACE_CALLBACK_URL: 'https://marketplace-callback-probe.example.test/return',
  PAYSTACK_WEBHOOK_URL: 'https://webhook-callback-probe.example.test/api/paystack/webhook',
  PAYSTACK_MARKETPLACE_FEE_BPS: '299',
  PAYMENTS_ENABLED: '1',
};
const KEYS_ONLY = ['APP_ENV', 'PAYSTACK_ENV', 'PAYSTACK_SECRET_KEY', 'PAYSTACK_PUBLIC_KEY', 'PAYMENTS_ENABLED'];

/** Run PHP in a controlled environment: one scenario, one process. */
function runPhp(code, env) {
  const clean = Object.fromEntries(Object.entries(env).filter(([, v]) => v !== undefined && v !== null));
  // bin/php is a php-wasm launcher that shells out to node, so PATH has to survive the
  // scrub while every PAYSTACK_/PAYMENTS_ variable is set explicitly by the scenario.
  clean.PATH = process.env.PATH;
  const result = spawnSync(php, ['-d', 'auto_prepend_file=', '-r', code], { encoding: 'utf8', timeout: 60000, env: clean });
  return result;
}

/** FULL_ENV minus the named variables — the shape a real host ends up with by omission. */
const envWithout = (names) => Object.fromEntries(Object.entries(FULL_ENV).filter(([k]) => !names.includes(k)));

const PANEL_CALL = `
require_once ${JSON.stringify(path.join(app, 'includes/payment_gate.php'))};
echo json_encode(vayuma_payment_readiness_panel());
`;

function panelFor(omit = []) {
  const source = omit.length ? envWithout(omit) : { ...FULL_ENV };
  const result = runPhp(PANEL_CALL, source);
  assert.equal(result.status, 0, `panel run failed: ${result.stderr}`);
  assert.doesNotMatch(result.stdout, /Fatal error|Uncaught/i, `panel run printed a fatal: ${result.stdout}`);
  const panel = JSON.parse(result.stdout);
  // The function contract: values never leave the process.
  for (const secret of SECRET_VALUES) {
    assert.ok(!result.stdout.includes(secret), `readiness output leaked the value of a configuration variable: ${secret}`);
  }
  return panel;
}

test('full configuration reports ready, processing and no failing checks', () => {
  const panel = panelFor();
  assert.equal(panel.available, true);
  assert.equal(panel.ready, true, `unexpected failures: ${panel.failing.join(', ')}`);
  assert.equal(panel.processing, true);
  assert.equal(panel.enabled, true);
  assert.deepEqual(panel.failing, []);
  assert.equal(panel.checks.length, 13, 'every named check is reported, including config_loader');
});

test('keys-only configuration names every non-key requirement', () => {
  // The exact trap this ticket is about: PAYSTACK_SECRET_KEY is present, so the operator
  // believes payments are configured, and the storefront has no pay buttons.
  const env = Object.fromEntries(KEYS_ONLY.map((k) => [k, FULL_ENV[k]]));
  const result = runPhp(PANEL_CALL, env);
  assert.equal(result.status, 0, result.stderr);
  const panel = JSON.parse(result.stdout);
  assert.equal(panel.ready, false);
  for (const name of ['currency_kes', 'capabilities_confirmed', 'checkout_channels_valid',
    'subscription_callback_https', 'marketplace_callback_https', 'webhook_url_https',
    'marketplace_fee_bps_valid', 'config_loader']) {
    assert.ok(panel.failing.includes(name), `${name} must be named as failing: ${panel.failing.join(', ')}`);
  }
  assert.ok(panel.checks.every((c) => typeof c.key === 'string' && typeof c.label === 'string' && typeof c.env === 'string'));
  for (const secret of SECRET_VALUES) {
    assert.ok(!result.stdout.includes(secret), 'no value may be reported');
  }
});

test('a missing secret key is named by the checks it breaks', () => {
  const panel = panelFor(['PAYSTACK_SECRET_KEY']);
  assert.ok(panel.failing.includes('secret_key_present'));
  assert.ok(panel.failing.includes('secret_key_mode_prefix'));
  assert.ok(panel.failing.includes('config_loader'));
  assert.equal(panel.ready, false);
});

test('PAYMENTS_ENABLED is reported as its own gate, separate from configuration', () => {
  // ready=true with processing=false is the kill-switch state; the panel must distinguish
  // "configure me" from "someone switched payments off on purpose".
  const panel = panelFor(['PAYMENTS_ENABLED']);
  assert.equal(panel.ready, true, `configuration should still be complete: ${panel.failing.join(', ')}`);
  assert.equal(panel.enabled, false);
  assert.equal(panel.processing, false);
  assert.deepEqual(panel.failing, [], 'the kill switch is not a configuration failure');
});

test('an invalid APP_ENV is reported, not thrown at the operator', () => {
  // config/paystack.php throws when APP_ENV is unset; the readiness panel must survive it
  // and say which check failed instead of blanking the admin page.
  const panel = panelFor(['APP_ENV']);
  assert.equal(panel.available, true);
  assert.equal(panel.ready, false);
  assert.ok(panel.failing.includes('app_env_valid'), 'APP_ENV named');
  assert.ok(panel.failing.includes('paystack_env_matches_app'), 'PAYSTACK_ENV mismatch named');
  assert.ok(panel.failing.includes('config_loader'), 'the loader that refuses to build is named');
});

/* ------------------------------------------------------------------ rendering */

const panelsSource = fs.readFileSync(path.join(app, 'includes/admin_console_panels.php'), 'utf8');
const panelStart = panelsSource.indexOf('  <?php\n  /*\n   * Payments readiness');
const panelEnd = panelsSource.indexOf('</section>', panelStart) + '</section>'.length;
assert.ok(panelStart > 0 && panelEnd > panelStart, 'the payments readiness block exists in the subs tab');

/*
 * The block is written to a file and required, not inlined: PHP would interpolate
 * $console/$pay inside a double-quoted string in php -r, and eval() refuses a closing tag.
 * This way what renders is byte-for-byte what ships.
 */
const panelFile = path.join(os.tmpdir(), `vayuma-pay-panel-${process.pid}.php`);
fs.writeFileSync(panelFile, panelsSource.slice(panelStart, panelEnd));
test.after(() => fs.rmSync(panelFile, { force: true }));

function renderPanel(env, panelExpression = 'vayuma_payment_readiness_panel()') {
  const harness = `
    require_once ${JSON.stringify(path.join(app, 'includes/payment_gate.php'))};
    $h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $console = ['payments' => ${panelExpression}];
    require ${JSON.stringify(panelFile)};
  `;
  const result = runPhp(harness, env);
  assert.equal(result.status, 0, `render exited ${result.status}: ${result.stderr}`);
  assert.doesNotMatch(result.stdout, /Fatal error|Parse error|Warning:|Deprecated:/, `render emitted a PHP fault: ${result.stdout.slice(0, 300)}`);
  return result.stdout;
}

test('the Control Room renders the failing check names and the gate status', () => {
  const failing = panelFor(['PAYSTACK_CURRENCY']);
  const html = renderPanel(envWithout(['PAYSTACK_CURRENCY']));
  const doc = new JSDOM(html).window.document;
  assert.ok(doc.querySelector('section.ac-pay-readiness'), 'readiness block present');
  const chips = [...doc.querySelectorAll('.ac-chip')].map((n) => n.textContent.trim());
  assert.ok(chips.some((c) => /blocked/i.test(c)), `the state chip should say processing is blocked, got: ${chips.join(' | ')}`);
  const gate = doc.querySelector('[data-pay-gate="PAYMENTS_ENABLED"]');
  assert.ok(gate, 'PAYMENTS_ENABLED status is shown');
  assert.match(gate.textContent, /PAYMENTS_ENABLED/, 'as the identifier an operator can set');
  assert.match(gate.textContent, /\b1\b/, 'and what value it has to hold');
  const checks = [...doc.querySelectorAll('[data-pay-check]')].map((n) => n.getAttribute('data-pay-check'));
  assert.deepEqual(checks, failing.failing, 'the page lists exactly the checks that failed');
  assert.ok(checks.includes('currency_kes'), `currency_kes should be named, got: ${checks.join(', ')}`);
  assert.match(doc.body.textContent, /KES/, 'with a plain-language description of the check');
  assert.match(html, /health\.php\?check=payments/, 'and it points at the machine-readable report');
  for (const secret of SECRET_VALUES) {
    assert.ok(!html.includes(secret), `the rendered page contains a configuration value: ${secret.slice(0, 14)}...`);
  }
  assert.ok(!/sk_live|pk_live|whsec/.test(html), 'no key material in the markup');
});

test('a fully configured host renders the passing state, not a list of failures', () => {
  const html = renderPanel(FULL_ENV);
  const doc = new JSDOM(html).window.document;
  assert.equal(doc.querySelectorAll('[data-pay-check]').length, 0, 'nothing to list when every check passes');
  assert.match(doc.querySelector('.ac-chip').textContent, /enabled/i, 'the enabled state is stated positively');
  assert.match(doc.body.textContent, /every configuration check passes/i);
});

test('the kill switch renders as switched off, not as a configuration failure', () => {
  const html = renderPanel(envWithout(['PAYMENTS_ENABLED']));
  const doc = new JSDOM(html).window.document;
  assert.match(doc.querySelector('.ac-chip').textContent, /switched off/i, 'says someone disabled it on purpose');
  assert.equal(doc.querySelectorAll('[data-pay-check]').length, 0, 'and does not invent failing checks');
  assert.match(doc.querySelector('[data-pay-gate="PAYMENTS_ENABLED"]').textContent, /not 1/);
});

test('an unevaluable host degrades to text, never a blank page', () => {
  const html = renderPanel({}, "['available' => false, 'error' => 'Readiness could not be evaluated on this host.']");
  assert.match(html, /could not be evaluated/i, 'says what is wrong instead of rendering nothing');
  assert.match(html, /includes\/payment_gate\.php/, 'and names the file to inspect');
  const block = panelsSource.slice(panelStart, panelEnd);
  assert.ok(!block.includes('http_response_code'), 'a readiness fault must not change the status code');
  assert.ok(!block.includes('exit'), 'or stop rendering the rest of the tab');
});

test('the panel is wired through admin_dashboard and never prints a value', () => {
  const dashboard = fs.readFileSync(path.join(app, 'admin_dashboard.php'), 'utf8');
  const gate = fs.readFileSync(path.join(app, 'includes/payment_gate.php'), 'utf8');
  assert.match(dashboard, /'payments' => null/, 'defaulted so the panel include never reads an unset key');
  assert.match(dashboard, /\$console\['payments'\] = vayuma_payment_readiness_panel\(\);/);
  assert.match(dashboard, /require_once __DIR__ \. '\/includes\/payment_gate\.php';/);
  const panelFn = gate.slice(gate.indexOf('function vayuma_payment_readiness_panel('));
  assert.ok(panelFn.length > 200, 'the panel helper exists');
  // The helper maps identifiers to copy; nothing read from the environment may be
  // concatenated into a label, because the panel it feeds is cached and screenshotted.
  assert.doesNotMatch(panelFn, /getenv\([^)]*\)\s*\.|\.\s*getenv\([^)]*\)/,
    'no environment value is concatenated into the report');
  assert.doesNotMatch(panelFn, /\$config\[/, 'the client configuration array is not read here');
  assert.match(panelFn, /catch \(Throwable \$e\)/, 'a throwing readiness read is caught and reported');
  assert.match(panelFn, /error_log\('/, 'and logged, with the message rather than the values');
});

test('all twelve payment variables are documented in the master install guide', () => {
  const doc = fs.readFileSync(path.join(app, 'VAYUMA_MASTER_INSTALL.md'), 'utf8');
  const documented = [
    'PAYSTACK_ENV', 'PAYSTACK_SECRET_KEY', 'PAYSTACK_PUBLIC_KEY', 'PAYSTACK_WEBHOOK_SECRET',
    'PAYSTACK_CURRENCY', 'PAYSTACK_CAPABILITIES_CONFIRMED', 'PAYSTACK_CHECKOUT_CHANNELS',
    'PAYSTACK_SUBSCRIPTION_CALLBACK_URL', 'PAYSTACK_MARKETPLACE_CALLBACK_URL', 'PAYSTACK_WEBHOOK_URL',
    'PAYSTACK_MARKETPLACE_FEE_BPS', 'PAYMENTS_ENABLED',
  ];
  assert.equal(documented.length, 12, 'the list is the twelve the brief names');
  const missing = documented.filter((name) => !doc.includes(name));
  assert.deepEqual(missing, [], `undocumented in VAYUMA_MASTER_INSTALL.md: ${missing.join(', ')}`);
  assert.ok(doc.includes('APP_ENV'), 'and the APP_ENV precondition that makes config/paystack.php throw');
  assert.match(doc, /Setting the two keys is not enough/, 'states the trap in plain words');
  assert.match(doc, /PAYMENTS_ENABLED=1`? is a separate gate/, 'the kill switch is documented apart from the checks');
  // Where an operator goes to find out: the admin block and the machine-readable report.
  assert.match(doc, /Staff Access → Control Room → Subscriptions tab/, 'names the admin surface');
  assert.match(doc, /health\.php\?check=payments/, 'names the diagnostics endpoint');
  assert.match(doc, /never renders a key/, 'and states that no values are shown');
  // Callback URLs in the docs must be real routes, not invented paths.
  for (const route of ['paystack_subscription_return.php', 'api/market/paystack_return.php', 'paystack_webhook.php']) {
    assert.ok(fs.existsSync(path.join(app, route)), `documented endpoint ${route} does not exist`);
    assert.ok(doc.includes(route), `${route} should appear in the guide`);
  }
  // Every variable the gate reads from the environment must be in the guide.
  const gate = fs.readFileSync(path.join(app, 'includes/payment_gate.php'), 'utf8');
  const read = [...gate.matchAll(/(?:getenv\(|\$httpsOk\()\s*'(PAYSTACK_[A-Z_]+|PAYMENTS_ENABLED)'/g)].map((m) => m[1]);
  const undocumented = [...new Set(read)].filter((name) => !doc.includes(name));
  assert.deepEqual(undocumented, [], `payment_gate.php reads variables the guide never mentions: ${undocumented.join(', ')}`);
});
