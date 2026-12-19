/**
 * Marketplace fee configuration + readiness diagnostics.
 *
 * Production sets PAYSTACK_MARKETPLACE_FEE_BPS=299 (intentional 2.99%);
 * staging keeps 200 (2%). Both must pass the gate; missing, malformed or
 * out-of-range values must still fail closed. The readiness report must stay
 * equivalent to the gate and must never emit configuration values.
 */
'use strict';
const {test} = require('node:test');
const assert = require('node:assert/strict');
const {spawnSync} = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

const php = process.env.VAYUMA_PHP || 'php';
const root = path.resolve(__dirname, '../vayuma');
const gatePath = path.join(root, 'includes/payment_gate.php');
const run = (code, env) => spawnSync(php, ['-r', code], {encoding: 'utf8', env: {...process.env, ...env}});

const prodBase = {
  APP_ENV: 'production',
  PAYSTACK_ENV: 'live',
  PAYMENTS_ENABLED: '1',
  PAYSTACK_SECRET_KEY: 'sk_live_example',
  PAYSTACK_PUBLIC_KEY: 'pk_live_example',
  PAYSTACK_CURRENCY: 'KES',
  PAYSTACK_CHECKOUT_CHANNELS: 'mobile_money',
  PAYSTACK_CAPABILITIES_CONFIRMED: '1',
  PAYSTACK_MARKETPLACE_FEE_BPS: '299',
  PAYSTACK_SUBSCRIPTION_CALLBACK_URL: 'https://shop.example.test/paystack_subscription_return.php',
  PAYSTACK_MARKETPLACE_CALLBACK_URL: 'https://shop.example.test/api/market/paystack_return.php',
  PAYSTACK_WEBHOOK_URL: 'https://shop.example.test/paystack_webhook.php',
  DB_HOST: 'synthetic-unreachable-host',
  DB_NAME: 'unused',
  DB_USER: 'unused',
  DB_PASS: 'unused',
};

test('operator fee 299 (2.99%) and staging 200 both pass the gate; junk fails closed', () => {
  const code = `require ${JSON.stringify(gatePath)}; echo json_encode([vayuma_marketplace_fee_bps(), vayuma_payment_configuration_ready(), vayuma_payment_processing_enabled()]);`;
  const envs = [
    {env: prodBase, expect: [299, true, true]},
    {env: {...prodBase, PAYSTACK_MARKETPLACE_FEE_BPS: '200'}, expect: [200, true, true]},
    {env: {...prodBase, PAYSTACK_MARKETPLACE_FEE_BPS: ' 299 '}, expect: [299, true, true]},
    {env: {...prodBase, PAYSTACK_MARKETPLACE_FEE_BPS: '0'}, expect: [0, true, true]},
    {env: {...prodBase, PAYSTACK_MARKETPLACE_FEE_BPS: 'abc'}, expect: [null, false, false]},
    {env: {...prodBase, PAYSTACK_MARKETPLACE_FEE_BPS: '299.5'}, expect: [null, false, false]},
    {env: {...prodBase, PAYSTACK_MARKETPLACE_FEE_BPS: '-10'}, expect: [null, false, false]},
    {env: {...prodBase, PAYSTACK_MARKETPLACE_FEE_BPS: '99999'}, expect: [null, false, false]},
    {env: (() => {const e = {...prodBase}; delete e.PAYSTACK_MARKETPLACE_FEE_BPS; return e;})(), expect: [null, false, false]},
  ];
  for (const {env, expect} of envs) {
    const result = run(code, env);
    assert.equal(result.status, 0, result.stderr);
    assert.deepEqual(JSON.parse(result.stdout), expect, JSON.stringify(env.PAYSTACK_MARKETPLACE_FEE_BPS));
  }
});

test('readiness report mirrors the gate across scenarios and leaks no values', () => {
  const code = `require ${JSON.stringify(gatePath)}; echo json_encode([vayuma_payment_configuration_ready(), vayuma_payment_readiness_report()]);`;
  const scenarios = [
    prodBase,
    {...prodBase, PAYSTACK_MARKETPLACE_FEE_BPS: '200'},
    {...prodBase, PAYSTACK_CAPABILITIES_CONFIRMED: '0'},
    {...prodBase, PAYSTACK_CHECKOUT_CHANNELS: 'card, carrier_pigeon'},
    {...prodBase, PAYSTACK_SUBSCRIPTION_CALLBACK_URL: 'http://insecure.test/cb'},
    {...prodBase, PAYSTACK_ENV: 'test'},
    {...prodBase, PAYSTACK_SECRET_KEY: 'sk_test_example'},
    {...prodBase, PAYSTACK_CURRENCY: 'USD'},
    {...prodBase, PAYSTACK_MARKETPLACE_FEE_BPS: 'not-a-number'},
    (() => {const e = {...prodBase}; delete e.PAYSTACK_WEBHOOK_URL; return e;})(),
    {...prodBase, PAYMENTS_ENABLED: '0'},
    {...prodBase, APP_ENV: 'staging', PAYSTACK_ENV: 'test', PAYSTACK_SECRET_KEY: 'sk_test_example', PAYSTACK_PUBLIC_KEY: 'pk_test_example'},
  ];
  for (const env of scenarios) {
    const result = run(code, env);
    assert.equal(result.status, 0, result.stderr);
    const [ready, report] = JSON.parse(result.stdout);
    const label = JSON.stringify({
      fee: env.PAYSTACK_MARKETPLACE_FEE_BPS, caps: env.PAYSTACK_CAPABILITIES_CONFIRMED,
      channels: env.PAYSTACK_CHECKOUT_CHANNELS, env: env.APP_ENV,
    });
    assert.equal(report.ready, ready, 'report.ready must equal the gate (' + label + ')');
    assert.equal(report.processing, ready && env.PAYMENTS_ENABLED === '1', label);
    const json = JSON.stringify(report);
    assert.doesNotMatch(json, /sk_(live|test)_/, label);
    assert.doesNotMatch(json, /pk_(live|test)_/, label);
    assert.doesNotMatch(json, /https?:\/\//, label);
    assert.doesNotMatch(json, /example\.test/, label);
  }
  const report = JSON.parse(run(code, prodBase).stdout)[1];
  for (const key of [
    'app_env_valid', 'paystack_env_matches_app', 'secret_key_present', 'secret_key_mode_prefix',
    'public_key_mode_prefix', 'currency_kes', 'capabilities_confirmed', 'checkout_channels_valid',
    'subscription_callback_https', 'marketplace_callback_https', 'webhook_url_https',
    'marketplace_fee_bps_valid', 'config_loader', 'ready', 'payments_enabled', 'processing',
  ]) {
    assert.ok(key in report, 'missing named check: ' + key);
  }
  // The exact production regression: 299 must be reported ready.
  assert.equal(report.ready, true);
  assert.equal(report.marketplace_fee_bps_valid, true);
  assert.equal(report.processing, true);
});

test('health check=payments reports named booleans without configuration values', () => {
  const code = `$_GET['check']='payments'; require ${JSON.stringify(path.join(root, 'health.php'))};`;
  const result = run(code, prodBase);
  assert.equal(result.status, 0, result.stderr);
  const out = JSON.parse(result.stdout);
  assert.equal(out.config.ready, true, 'production fee 299 must pass config readiness');
  assert.equal(out.config.marketplace_fee_bps_valid, true);
  assert.equal(typeof out.schema_ready, 'boolean');
  assert.equal(out.schema_ready, false, 'no reachable database in this harness');
  assert.equal(out.database, 'unavailable');
  assert.ok('commit' in out);
  for (const ext of ['curl', 'mbstring', 'openssl']) assert.ok(ext in out.extensions, ext);
  assert.doesNotMatch(result.stdout, /sk_live_|pk_live_|example\.test/);

  // Fee junk must surface as a failing named check, not as a crash.
  const badFee = run(code, {...prodBase, PAYSTACK_MARKETPLACE_FEE_BPS: 'junk'});
  assert.equal(badFee.status, 0, badFee.stderr);
  const badOut = JSON.parse(badFee.stdout);
  assert.equal(badOut.config.ready, false);
  assert.equal(badOut.config.marketplace_fee_bps_valid, false);
});

test('marketplace split still applies the configured fee exactly (299 bps)', () => {
  const libPath = path.join(root, 'lib/paystack_marketplace.php');
  const code = `require ${JSON.stringify(libPath)}; $s=vayuma_paystack_marketplace_split(100000, vayuma_marketplace_fee_bps()); echo json_encode($s);`;
  const result = run(code, prodBase);
  assert.equal(result.status, 0, result.stderr);
  const split = JSON.parse(result.stdout);
  // 100000 KES cents * 299 bps = 2990 cents fee (2.99% of 1000.00 = 29.90)
  assert.deepEqual(split, {gross_minor: 100000, platform_fee_minor: 2990, seller_minor: 97010});
});
