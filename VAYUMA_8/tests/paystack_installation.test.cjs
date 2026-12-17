const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {spawnSync} = require('node:child_process');
const root = path.join(__dirname, '..', 'vayuma');
const php = process.env.VAYUMA_PHP || path.join(__dirname, '..', 'bin', 'php');
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');

test('Paystack marketplace split uses integer minor units and the approved 2% commission', () => {
  const helper = path.join(root, 'lib/paystack_marketplace.php');
  const code = `require ${JSON.stringify(helper)}; echo json_encode([vayuma_paystack_minor_units('100.25'),vayuma_paystack_marketplace_split(10025),vayuma_paystack_marketplace_split(100000)]);`;
  const result = spawnSync(php, ['-d', 'display_errors=0', '-r', code], {encoding: 'utf8'});
  assert.equal(result.status, 0, result.stderr + result.stdout);
  assert.deepEqual(JSON.parse(result.stdout), [10025,
    {gross_minor: 10025, platform_fee_minor: 201, seller_minor: 9824},
    {gross_minor: 100000, platform_fee_minor: 2000, seller_minor: 98000}]);
});

test('Paystack hosted-checkout channels always include mobile money and allow only configured extras', () => {
  const configFile = path.join(root, 'config/paystack.php');
  const code = `echo json_encode(require ${JSON.stringify(configFile)});`;
  const baseEnv = {...process.env, PAYSTACK_CHECKOUT_CHANNELS: ''};
  const defaults = spawnSync(php, ['-r', code], {encoding: 'utf8', env: baseEnv});
  assert.equal(defaults.status, 0, defaults.stderr);
  assert.deepEqual(JSON.parse(defaults.stdout).checkout_channels, ['mobile_money']);
  const expanded = spawnSync(php, ['-r', code], {encoding: 'utf8', env: {...baseEnv, PAYSTACK_CHECKOUT_CHANNELS: 'mobile_money,card,ussd'}});
  assert.equal(expanded.status, 0, expanded.stderr);
  assert.deepEqual(JSON.parse(expanded.stdout).checkout_channels, ['mobile_money', 'card', 'ussd']);
  const missingMobile = spawnSync(php, ['-r', code], {encoding: 'utf8', env: {...baseEnv, PAYSTACK_CHECKOUT_CHANNELS: 'card'}});
  assert.match(missingMobile.stderr + missingMobile.stdout, /must include mobile_money/, 'mobile money cannot be removed');
});

test('minor-unit parser rejects malformed, zero, and precision-losing prices', () => {
  const helper = path.join(root, 'lib/paystack_marketplace.php');
  const code = `require ${JSON.stringify(helper)}; $out=[]; foreach(['0','1.001','-1','1e3','01.00'] as $v){try{vayuma_paystack_minor_units($v);$out[]=false;}catch(Throwable $e){$out[]=true;}} echo json_encode($out);`;
  const result = spawnSync(php, ['-d', 'display_errors=0', '-r', code], {encoding: 'utf8'});
  assert.equal(result.status, 0, result.stderr + result.stdout);
  assert.deepEqual(JSON.parse(result.stdout), [true, true, true, true, true]);
});

test('subscription Paystack checkout is one-time and remains behind runtime readiness checks', () => {
  const checkout = read('paystack_subscribe.php');
  const settlement = read('lib/paystack_subscription_payments.php');
  assert.ok(checkout.indexOf('vayuma_require_payment_processing();') < checkout.indexOf('paystack_initialize('));
  assert.match(checkout, /'purpose'\s*=>\s*'vayuma_subscription_term'/);
  assert.match(settlement, /auto_renew=0/);
  assert.doesNotMatch(checkout, /paystack_api\([^\n]*['\"]\/subscription['\"]/i);
});

test('marketplace payment path requires verified seller subaccounts and queues cancellation refunds', () => {
  const helper = read('lib/paystack_marketplace.php');
  const orders = read('lib/market_orders.php');
  assert.match(helper, /paystack_subaccount_status/);
  assert.match(helper, /'subaccount'\s*=>\s*\$subaccount/);
  assert.match(helper, /'transaction_charge'\s*=>\s*\$split\['platform_fee_minor'\]/);
  assert.match(helper, /'channels'\s*=>\s*\$config\['checkout_channels'\]/);
  const paystackConfig = read('config/paystack.php');
  assert.match(paystackConfig, /'checkout_channels'\s*=>\s*\$checkoutChannels/);
  assert.match(paystackConfig, /'mobile_money',\s*\$checkoutChannels,\s*true/);
  assert.match(helper, /status='refund_pending'/);
  assert.match(orders, /vayuma_mp_paystack_request_refund/);
  assert.match(orders, /payment_status.*!== 'paid'/);
});

test('sequential checkout and webhook confirmation share the guarded processing gate', () => {
  const cart = read('assets/js/store-cart.js');
  const callback = read('api/market/paystack_return.php');
  const webhook = read('paystack_webhook.php');
  const gate = read('includes/payment_gate.php');
  assert.match(cart, /paystack_start\.php/);
  assert.match(cart, /paymentQueue\[0\]\.authorization_url/);
  assert.match(callback, /paystack_verify\(/);
  assert.match(callback, /if \(\$paymentConfirmed\)/);
  assert.match(callback, /unset\(\$_SESSION\['mp_paystack_batches'\]\[\$batchToken\]\)/);
  assert.match(webhook, /vayuma_mp_paystack_settle/);
  assert.match(gate, /PAYMENTS_ENABLED/);
  assert.match(gate, /sk_live_/);
  assert.match(gate, /APP_ENV/);
  assert.match(gate, /https/);
});

test('payment gate auto-opens only with complete mode-matched configuration and supports an emergency stop', () => {
  const gate = path.join(root, 'includes/payment_gate.php');
  const code = `require ${JSON.stringify(gate)}; echo json_encode(vayuma_payment_processing_enabled());`;
  const base = {
    ...process.env,
    PAYMENTS_ENABLED: '1',
    PAYSTACK_ENV: 'test',
    PAYSTACK_SECRET_KEY: 'sk_test_example',
    PAYSTACK_PUBLIC_KEY: 'pk_test_example',
    PAYSTACK_WEBHOOK_SECRET: 'webhook_example',
    PAYSTACK_CURRENCY: 'KES',
    PAYSTACK_CHECKOUT_CHANNELS: 'mobile_money',
    PAYSTACK_CALLBACK_URL: 'https://shop.example.test/paystack_verify.php',
    PAYSTACK_SUBSCRIPTION_CALLBACK_URL: 'https://shop.example.test/paystack_subscription_return.php',
    PAYSTACK_MARKETPLACE_CALLBACK_URL: 'https://shop.example.test/api/market/paystack_return.php',
    PAYSTACK_WEBHOOK_URL: 'https://shop.example.test/paystack_webhook.php',
  };
  const run = env => spawnSync(php, ['-r', code], {encoding: 'utf8', env}).stdout.trim();
  assert.equal(run({...base, APP_ENV: 'staging'}), 'true');
  const withoutSwitch = {...base};
  delete withoutSwitch.PAYMENTS_ENABLED;
  assert.equal(run({...withoutSwitch, APP_ENV: 'staging'}), 'true', 'valid configuration auto-enables when the optional switch is unset');
  const {PAYSTACK_PUBLIC_KEY, ...withoutPublicKey} = base;
  assert.equal(run({...withoutPublicKey, APP_ENV: 'staging'}), 'true');
  assert.equal(run({...base, APP_ENV: 'staging', PAYSTACK_PUBLIC_KEY: 'pk_live_example'}), 'false');
  assert.equal(run({...base, APP_ENV: 'staging', PAYMENTS_ENABLED: '0'}), 'false');
  assert.equal(run({...base, APP_ENV: 'staging', PAYMENTS_ENABLED: 'yes'}), 'false');
  assert.equal(run({...base, APP_ENV: 'staging', PAYSTACK_SECRET_KEY: 'sk_live_example'}), 'false');
  assert.equal(run({...base, APP_ENV: 'staging', PAYSTACK_ENV: 'live', PAYSTACK_SECRET_KEY: 'sk_live_example', PAYSTACK_PUBLIC_KEY: 'pk_live_example'}), 'false');
  assert.equal(run({...base, APP_ENV: 'production', PAYSTACK_ENV: 'live', PAYSTACK_SECRET_KEY: 'sk_live_example', PAYSTACK_PUBLIC_KEY: 'pk_live_example'}), 'true');
  assert.equal(run({...base, APP_ENV: 'production', PAYSTACK_WEBHOOK_SECRET: ''}), 'false');
});

test('subscription webhook ignores recurring invoice and provider-subscription events', () => {
  const webhook = read('paystack_subscription_webhook.php');
  assert.match(webhook, /\$allowed = \['charge\.success', 'charge\.failed'\]/);
  assert.match(webhook, /Recurring subscription events are not supported/);
  const allowlist = webhook.slice(webhook.indexOf('$allowed ='), webhook.indexOf('if (!in_array'));
  assert.doesNotMatch(allowlist, /invoice|subscription\./);
});

test('manual-trial migration adds only trial state fields, not the legacy Paybill payment path', () => {
  const sql = fs.readFileSync(path.join(root, 'database/migrations/subscription_manual_trial.sql'), 'utf8');
  assert.match(sql, /ADD COLUMN IF NOT EXISTS has_used_trial/);
  assert.match(sql, /ADD COLUMN IF NOT EXISTS trial_started_at/);
  assert.match(sql, /ADD COLUMN IF NOT EXISTS trial_ends_at/);
  assert.doesNotMatch(sql, /CREATE TABLE.*paybill/i);
});

test('manual-renewal migration disables recurring subscription terms by default and for existing rows', () => {
  const sql = fs.readFileSync(path.join(root, 'database/migrations/paystack_manual_renewal.sql'), 'utf8');
  assert.match(sql, /MODIFY COLUMN auto_renew TINYINT\(1\) NOT NULL DEFAULT 0/);
  assert.match(sql, /UPDATE user_subscriptions\s+SET auto_renew = 0/);
});

test('marketplace migration stores separate payment and audited seller-account records', () => {
  const sql = fs.readFileSync(path.join(root, 'database/migrations/paystack_marketplace_split.sql'), 'utf8');
  assert.match(sql, /CREATE TABLE IF NOT EXISTS mp_paystack_payments/);
  assert.match(sql, /CREATE TABLE IF NOT EXISTS mp_paystack_events/);
  assert.match(sql, /CREATE TABLE IF NOT EXISTS mp_seller_paystack_audit/);
  assert.match(sql, /paystack_subaccount_status/);
  assert.match(sql, /refund_pending/);
});
