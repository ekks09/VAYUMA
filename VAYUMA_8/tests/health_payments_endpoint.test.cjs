'use strict';
/*
 * /health.php?check=payments must be parseable and must report what it actually saw.
 *
 * The payments readiness report is the machine-readable twin of the Control Room block
 * (tests/admin_payments_readiness.test.cjs). Two properties matter operationally and both
 * are checked by executing the endpoint in a fresh PHP process rather than reading it:
 *
 *   1. The body is JSON even when the database is unreachable and even on a host with
 *      display_errors=On. config/db.php warns on a failed connect; that warning used to be
 *      written ahead of the object, which broke every consumer's res.json() exactly during
 *      an outage.
 *   2. Absent evidence is reported as absent, not as failure. With no database the endpoint
 *      returns schema_ready=false and an empty schema map — it must not enumerate tables as
 *      missing, because that would tell an operator to run migrations that are already
 *     applied.
 */
const fs = require('node:fs');
const test = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const app = path.resolve(__dirname, '../vayuma');
const php = process.env.VAYUMA_PHP || path.resolve(__dirname, '../bin/php');

const FULL_ENV = {
  APP_ENV: 'production',
  PAYSTACK_ENV: 'live',
  PAYSTACK_SECRET_KEY: 'sk_live_HEALTHPROBEVALUE',
  PAYSTACK_PUBLIC_KEY: 'pk_live_HEALTHPROBEVALUE',
  PAYSTACK_WEBHOOK_SECRET: 'whsec_HEALTHPROBEVALUE',
  PAYSTACK_CURRENCY: 'KES',
  PAYSTACK_CAPABILITIES_CONFIRMED: '1',
  PAYSTACK_CHECKOUT_CHANNELS: 'card,mobile_money,bank',
  PAYSTACK_SUBSCRIPTION_CALLBACK_URL: 'https://app.example.test/paystack_subscription_return.php',
  PAYSTACK_MARKETPLACE_CALLBACK_URL: 'https://app.example.test/api/market/paystack_return.php',
  PAYSTACK_WEBHOOK_URL: 'https://app.example.test/paystack_webhook.php',
  PAYSTACK_MARKETPLACE_FEE_BPS: '299',
  PAYMENTS_ENABLED: '1',
};

function health(env, displayErrors = '1') {
  const clean = { ...env, PATH: process.env.PATH };
  const result = spawnSync(php, [
    '-d', `display_errors=${displayErrors}`, '-d', 'auto_prepend_file=',
    '-r', '$_GET = ["check" => "payments"]; require ' + JSON.stringify(path.join(app, 'health.php')) + ';',
  ], { encoding: 'utf8', timeout: 60000, env: clean, cwd: app });
  assert.equal(result.status, 0, `health.php exited ${result.status}: ${result.stderr}`);
  return result.stdout;
}

test('the payments report is pure JSON with display_errors on and no database', () => {
  const stdout = health({});
  assert.doesNotMatch(stdout, /Warning|Deprecated|Fatal error/i, `body carries PHP diagnostics: ${stdout.slice(0, 200)}`);
  const body = JSON.parse(stdout);
  assert.equal(body.status, 'unavailable');
  assert.equal(body.database, 'unavailable');
  assert.equal(body.schema_ready, false);
  // No database means no evidence: the schema map stays empty instead of asserting that
  // community_post_votes and friends are missing.
  assert.deepEqual(body.schema, [], 'an un-inspectable schema must not be reported as missing tables');
  assert.ok(Object.keys(body.config).every((k) => typeof body.config[k] === 'boolean'), 'config is a map of booleans');
  assert.equal(body.config.ready, false);
  assert.equal(JSON.stringify(body).includes('sk_live'), false, 'no key material in the body');
});

test('a complete configuration reports ready through the endpoint, not through the reader', () => {
  const body = JSON.parse(health(FULL_ENV));
  assert.equal(body.config.app_env_valid, true);
  assert.equal(body.config.paystack_env_matches_app, true);
  assert.equal(body.config.secret_key_present, true);
  assert.equal(body.config.secret_key_mode_prefix, true);
  assert.equal(body.config.currency_kes, true);
  assert.equal(body.config.capabilities_confirmed, true);
  assert.equal(body.config.checkout_channels_valid, true);
  assert.equal(body.config.subscription_callback_https, true);
  assert.equal(body.config.marketplace_callback_https, true);
  assert.equal(body.config.webhook_url_https, true);
  assert.equal(body.config.marketplace_fee_bps_valid, true);
  assert.equal(body.config.config_loader, true);
  assert.equal(body.config.ready, true, 'all thirteen checks pass');
  assert.equal(body.config.payments_enabled, true);
  assert.equal(body.config.processing, true);
  // Values never leave the endpoint.
  const serialised = JSON.stringify(body);
  for (const secret of ['sk_live_HEALTHPROBEVALUE', 'pk_live_HEALTHPROBEVALUE', 'whsec_HEALTHPROBEVALUE',
    'app.example.test/paystack_subscription_return.php', '299']) {
    assert.ok(!serialised.includes(secret), `endpoint echoed a configuration value: ${secret.slice(0, 18)}…`);
  }
});

test('the kill switch shows as ready-but-not-processing', () => {
  const withoutSwitch = { ...FULL_ENV };
  delete withoutSwitch.PAYMENTS_ENABLED;
  const body = JSON.parse(health(withoutSwitch));
  assert.equal(body.config.ready, true);
  assert.equal(body.config.payments_enabled, false);
  assert.equal(body.config.processing, false, 'new checkout is gated while reconciliation is not');
});

test('health.php turns display_errors off after its headers and before any database read', () => {
  const src = fs.readFileSync(path.join(app, 'health.php'), 'utf8');
  const ini = src.indexOf("ini_set('display_errors', '0')");
  assert.ok(ini > 0, 'display_errors is turned off for this endpoint');
  assert.ok(ini > src.indexOf("header('Content-Type: application/json"), 'after the response headers are declared');
  assert.ok(ini < src.indexOf("require __DIR__ . '/config/db.php'"), 'and before the first database include');
});
