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

test('Paystack checkout only permits explicitly configured merchant-confirmed channels', () => {
  const configFile = path.join(root, 'config/paystack.php');
  const code = `echo json_encode(require ${JSON.stringify(configFile)});`;
  const baseEnv = {...process.env, APP_ENV: 'staging', PAYSTACK_ENV: 'test', PAYSTACK_CHECKOUT_CHANNELS: ''};
  const defaults = spawnSync(php, ['-r', code], {encoding: 'utf8', env: baseEnv});
  assert.equal(defaults.status, 0, defaults.stderr);
  assert.deepEqual(JSON.parse(defaults.stdout).checkout_channels, [], 'do not assume merchant capabilities');
  const expanded = spawnSync(php, ['-r', code], {encoding: 'utf8', env: {...baseEnv, PAYSTACK_CHECKOUT_CHANNELS: 'card,ussd'}});
  assert.equal(expanded.status, 0, expanded.stderr);
  assert.deepEqual(JSON.parse(expanded.stdout).checkout_channels, ['card', 'ussd']);
  const guardedCode = `try { require ${JSON.stringify(configFile)}; echo 'accepted'; } catch (Throwable $e) { echo 'rejected'; }`;
  const unsupported = spawnSync(php, ['-r', guardedCode], {encoding: 'utf8', env: {...baseEnv, PAYSTACK_CHECKOUT_CHANNELS: 'cash'}});
  assert.equal(unsupported.status, 0, unsupported.stderr);
  assert.equal(unsupported.stdout, 'rejected', 'unsupported methods fail closed');
});

test('minor-unit parser rejects malformed, zero, and precision-losing prices', () => {
  const helper = path.join(root, 'lib/paystack_marketplace.php');
  const code = `require ${JSON.stringify(helper)}; $out=[]; foreach(['0','1.001','-1','1e3','01.00'] as $v){try{vayuma_paystack_minor_units($v);$out[]=false;}catch(Throwable $e){$out[]=true;}} echo json_encode($out);`;
  const result = spawnSync(php, ['-d', 'display_errors=0', '-r', code], {encoding: 'utf8'});
  assert.equal(result.status, 0, result.stderr + result.stdout);
  assert.deepEqual(JSON.parse(result.stdout), [true, true, true, true, true]);
});

test('the unified client converts exact decimal amounts and does not require mobile-money phone fields for hosted checkout', () => {
  const client = read('lib/paystack_client.php');
  const legacy = read('lib/paystack.php');
  assert.match(client, /function paystack_amount_minor_units/);
  assert.match(client, /array_diff\(\$requestedChannels, \$allowedCheckoutChannels\)/);
  assert.doesNotMatch(client, /Mobile money phone number is required/);
  assert.match(legacy, /require_once __DIR__ \. '\/paystack_client\.php'/);
  assert.doesNotMatch(legacy, /function paystack_api\(/, 'there is only one Paystack HTTP implementation');
  const helper = path.join(root, 'lib/paystack_client.php');
  const code = `require ${JSON.stringify(helper)}; echo json_encode([paystack_amount_minor_units('120.05'),paystack_amount_minor_units('0.01')]);`;
  const result = spawnSync(php, ['-d', 'display_errors=0', '-r', code], {encoding: 'utf8'});
  assert.equal(result.status, 0, result.stderr + result.stdout);
  assert.deepEqual(JSON.parse(result.stdout), [12005, 1]);
});

test('subscription Paystack checkout is one-time and remains behind runtime readiness checks', () => {
  const checkout = read('paystack_subscribe.php');
  const settlement = read('lib/paystack_subscription_payments.php');
  assert.ok(checkout.indexOf('vayuma_require_payment_processing();') < checkout.indexOf('paystack_client_initialize('));
  assert.match(checkout, /'purpose'\s*=>\s*'vayuma_subscription_term'/);
  assert.match(settlement, /auto_renew=0/);
  const subscriptionScreen = read('subscription.php');
  const subscriptionResume = read('paystack_subscription_resume.php');
  assert.match(subscriptionScreen, /payment_method='paystack' AND status='pending'/);
  assert.match(subscriptionScreen, /action="paystack_subscription_resume\.php"/);
  assert.match(subscriptionResume, /WHERE id=\? AND user_id=\? AND payment_method='paystack'/);
  assert.match(subscriptionResume, /paystack_client_verify\(\$reference\)/);
  assert.doesNotMatch(subscriptionResume, /paystack_client_initialize/);
  assert.match(checkout, /providerInitializationAttempted = true/);
  assert.match(checkout, /\$paymentId > 0 && !\$providerInitializationAttempted/);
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
  assert.match(paystackConfig, /'capabilities_confirmed'\s*=>/);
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
  assert.match(callback, /paystack_client_verify\(/);
  assert.match(callback, /if \(\$paymentConfirmed && vayuma_payment_processing_enabled\(\)\)/);
  assert.match(callback, /unset\(\$_SESSION\['mp_paystack_batches'\]\[\$batchToken\]\)/);
  assert.match(webhook, /vayuma_mp_paystack_settle/);
  assert.match(gate, /PAYMENTS_ENABLED/);
  assert.match(gate, /sk_live_/);
  assert.match(gate, /APP_ENV/);
  assert.match(gate, /https/);
});

test('payment gate requires explicit opt-in and strict mode-matched production configuration', () => {
  const gate = path.join(root, 'includes/payment_gate.php');
  const code = `require ${JSON.stringify(gate)}; echo json_encode(vayuma_payment_processing_enabled());`;
  const base = {
    ...process.env,
    PAYMENTS_ENABLED: '1',
    PAYSTACK_ENV: 'test',
    PAYSTACK_MARKETPLACE_FEE_BPS: '200',
    PAYSTACK_SECRET_KEY: 'sk_test_example',
    PAYSTACK_PUBLIC_KEY: 'pk_test_example',
    PAYSTACK_WEBHOOK_SECRET: 'webhook_example',
    PAYSTACK_CURRENCY: 'KES',
    PAYSTACK_CHECKOUT_CHANNELS: 'card',
    PAYSTACK_CAPABILITIES_CONFIRMED: '1',
    PAYSTACK_CALLBACK_URL: 'https://shop.example.test/paystack_verify.php',
    PAYSTACK_SUBSCRIPTION_CALLBACK_URL: 'https://shop.example.test/paystack_subscription_return.php',
    PAYSTACK_MARKETPLACE_CALLBACK_URL: 'https://shop.example.test/api/market/paystack_return.php',
    PAYSTACK_WEBHOOK_URL: 'https://shop.example.test/paystack_webhook.php',
  };
  const run = env => spawnSync(php, ['-r', code], {encoding: 'utf8', env}).stdout.trim();
  assert.equal(run({...base, APP_ENV: 'staging'}), 'true');
  const withoutSwitch = {...base};
  delete withoutSwitch.PAYMENTS_ENABLED;
  assert.equal(run({...withoutSwitch, APP_ENV: 'staging'}), 'false', 'payment processing stays closed unless explicitly enabled');
  const {PAYSTACK_PUBLIC_KEY, ...withoutPublicKey} = base;
  assert.equal(run({...withoutPublicKey, APP_ENV: 'staging'}), 'true');
  assert.equal(run({...base, APP_ENV: 'staging', PAYSTACK_PUBLIC_KEY: 'pk_live_example'}), 'false');
  assert.equal(run({...base, APP_ENV: 'staging', PAYMENTS_ENABLED: '0'}), 'false');
  assert.equal(run({...base, APP_ENV: 'staging', PAYMENTS_ENABLED: 'yes'}), 'false');
  assert.equal(run({...base, APP_ENV: 'staging', PAYSTACK_SECRET_KEY: 'sk_live_example'}), 'false');
  assert.equal(run({...base, APP_ENV: 'staging', PAYSTACK_ENV: 'live', PAYSTACK_SECRET_KEY: 'sk_live_example', PAYSTACK_PUBLIC_KEY: 'pk_live_example'}), 'false');
  assert.equal(run({...base, APP_ENV: 'production', PAYSTACK_ENV: 'live', PAYSTACK_SECRET_KEY: 'sk_live_example', PAYSTACK_PUBLIC_KEY: 'pk_live_example'}), 'true');
  const withoutExplicitLiveOptIn = {...base, APP_ENV: 'production', PAYSTACK_ENV: 'live', PAYSTACK_SECRET_KEY: 'sk_live_example'};
  delete withoutExplicitLiveOptIn.PAYMENTS_ENABLED;
  assert.equal(run(withoutExplicitLiveOptIn), 'false');
  assert.equal(run({...base, APP_ENV: 'production', PAYSTACK_ENV: 'test'}), 'false');
  assert.equal(run({...base, APP_ENV: 'staging', PAYSTACK_ENV: 'live', PAYSTACK_SECRET_KEY: 'sk_live_example'}), 'false');
  assert.equal(run({...base, APP_ENV: 'production', PAYSTACK_SECRET_KEY: ''}), 'false');
});

test('Paystack config refuses implicit mode and cross-environment keys', () => {
  const config = path.join(root, 'config/paystack.php');
  const code = `try { $c = require ${JSON.stringify(config)}; echo $c['environment']; } catch (Throwable $e) { echo 'blocked'; }`;
  const readMode = env => spawnSync(php, ['-r', code], {encoding: 'utf8', env: {...process.env, ...env}}).stdout.trim();
  assert.equal(readMode({APP_ENV: 'staging', PAYSTACK_ENV: 'test'}), 'test');
  assert.equal(readMode({APP_ENV: 'production', PAYSTACK_ENV: 'live'}), 'live');
  assert.equal(readMode({APP_ENV: 'production', PAYSTACK_ENV: 'test'}), 'blocked');
  assert.equal(readMode({APP_ENV: 'staging', PAYSTACK_ENV: 'live'}), 'blocked');
  assert.equal(readMode({APP_ENV: 'staging', PAYSTACK_ENV: ''}), 'blocked');
});

test('pausing new charges leaves existing payment verification configuration ready', () => {
  const gate = path.join(root, 'includes/payment_gate.php');
  const client = path.join(root, 'lib/paystack_client.php');
  const readinessCode = `require ${JSON.stringify(gate)}; echo json_encode([vayuma_payment_configuration_ready(),vayuma_payment_processing_enabled()]);`;
  const initializeCode = `require ${JSON.stringify(client)}; try { paystack_client_initialize(['email'=>'buyer@example.test','amount'=>'1.00','currency'=>'KES','callback_url'=>'https://shop.example.test/return','metadata'=>['domain'=>'marketplace']]); echo 'unexpected'; } catch (Throwable $e) { echo 'blocked'; }`;
  const env = {
    ...process.env,
    APP_ENV: 'production', PAYSTACK_ENV: 'live', PAYMENTS_ENABLED: '0',
    PAYSTACK_SECRET_KEY: 'sk_live_example', PAYSTACK_PUBLIC_KEY: '',
    PAYSTACK_CURRENCY: 'KES', PAYSTACK_CHECKOUT_CHANNELS: 'card',
    PAYSTACK_CAPABILITIES_CONFIRMED: '1', PAYSTACK_MARKETPLACE_FEE_BPS: '200',
    PAYSTACK_SUBSCRIPTION_CALLBACK_URL: 'https://shop.example.test/paystack_subscription_return.php',
    PAYSTACK_MARKETPLACE_CALLBACK_URL: 'https://shop.example.test/api/market/paystack_return.php',
    PAYSTACK_WEBHOOK_URL: 'https://shop.example.test/paystack_webhook.php',
  };
  const ready = spawnSync(php, ['-r', readinessCode], {encoding: 'utf8', env});
  assert.equal(ready.status, 0, ready.stderr);
  assert.deepEqual(JSON.parse(ready.stdout), [true, false]);
  const initialize = spawnSync(php, ['-r', initializeCode], {encoding: 'utf8', env});
  assert.equal(initialize.status, 0, initialize.stderr);
  assert.equal(initialize.stdout, 'blocked', 'disabled mode cannot create a Paystack transaction');
  assert.match(read('paystack_webhook.php'), /vayuma_require_payment_verification\(\)/);
  assert.match(read('paystack_subscription_webhook.php'), /vayuma_require_payment_verification\(\)/);
});

test('standard Paystack webhook HMAC is checked against the server secret', () => {
  const security = path.join(root, 'lib/paystack_webhook_security.php');
  const code = `require ${JSON.stringify(security)}; $raw='{"event":"charge.success"}'; $secret='fake-test-secret'; $valid=hash_hmac('sha512',$raw,$secret); echo json_encode([paystack_verify_webhook_signature($raw,$secret,[],['HTTP_X_PAYSTACK_SIGNATURE'=>$valid]),paystack_verify_webhook_signature($raw,$secret,[],['HTTP_X_PAYSTACK_SIGNATURE'=>str_repeat('0',128)])]);`;
  const result = spawnSync(php, ['-r', code], {encoding: 'utf8'});
  assert.equal(result.status, 0, result.stderr + result.stdout);
  assert.deepEqual(JSON.parse(result.stdout), [true, false]);
});

test('timestamped Paystack-Signature requires a configured webhook secret and fresh timestamp', () => {
  const security = path.join(root, 'lib/paystack_webhook_security.php');
  const code = `require ${JSON.stringify(security)};
    $raw='{"event":"charge.success"}'; $api='fake-api-secret'; $wh='fake-webhook-secret'; $t=time();
    $modern='t='.$t.',v1='.hash_hmac('sha512',$t.'.'.$raw,$wh);
    $prefixed='t='.$t.',v1=sha512:'.hash_hmac('sha512',$t.'.'.$raw,$wh);
    $stale='t='.($t-400).',v1='.hash_hmac('sha512',($t-400).'.'.$raw,$wh);
    $garbage='t='.$t.',v1='.str_repeat('a',128);
    echo json_encode([
      paystack_verify_webhook_signature($raw,$api,[$wh],['HTTP_PAYSTACK_SIGNATURE'=>$modern]),
      paystack_verify_webhook_signature($raw,$api,[$wh],['HTTP_PAYSTACK_SIGNATURE'=>$prefixed]),
      paystack_verify_webhook_signature($raw,$api,[],['HTTP_PAYSTACK_SIGNATURE'=>$modern]),
      paystack_verify_webhook_signature($raw,$api,[$wh],['HTTP_PAYSTACK_SIGNATURE'=>$stale]),
      paystack_verify_webhook_signature($raw,$api,[$wh],['HTTP_PAYSTACK_SIGNATURE'=>$garbage]),
      paystack_verify_webhook_signature($raw,$api,[$wh],['HTTP_X_PAYSTACK_SIGNATURE'=>hash_hmac('sha512',$raw,$api)]),
      paystack_verify_webhook_signature($raw,$api,[$wh],['HTTP_X_PAYSTACK_SIGNATURE'=>hash_hmac('sha512',$raw,$wh)]),
    ]);`;
  const result = spawnSync(php, ['-r', code], {encoding: 'utf8'});
  assert.equal(result.status, 0, result.stderr + result.stdout);
  // valid modern (raw hex and prefixed forms) accept; missing secret, stale
  // timestamp, malformed digest reject; legacy header uses the API secret only.
  assert.deepEqual(JSON.parse(result.stdout), [true, true, false, false, false, true, false]);
});

test('marketplace checkout binds expiring quotes to the buyer and reserves/refunds stock idempotently', () => {
  const quote = read('api/market/quote.php');
  const checkout = read('api/market/checkout.php');
  const directOrder = read('api/market/order_create.php');
  const orders = read('lib/market_orders.php');
  const settlement = read('lib/paystack_marketplace.php');
  const cart = read('assets/js/store-cart.js');
  assert.match(quote, /vayuma_mo_quote\(/);
  assert.match(quote, /'buyer_id'\s*=>\s*\$buyerId/);
  assert.match(quote, /'expires_at'\s*=>\s*time\(\) \+ 600/);
  assert.match(checkout, /hash_equals\(\$lineKey\(\$storedQuote\), \$lineKey\(\$currentQuote\)\)/);
  assert.match(checkout, /'quote_changed'/);
  assert.match(checkout, /\$quoteToken/);
  assert.match(directOrder, /\(string\)\$line\['unit_price'\]/);
  assert.match(orders, /\$expectedUnitPrice !== null/);
  assert.match(orders, /checkout_token=\? AND listing_id=\?/);
  assert.match(orders, /stock_reserved/);
  assert.match(settlement, /quantity=quantity-\? WHERE id=\? AND status='available' AND quantity>=\?/);
  assert.match(settlement, /stock_reserved=1/);
  assert.ok(settlement.includes("preg_match('~^https://checkout\\.paystack\\.com/~i"), 'pending checkout redirects use the canonical hosted-checkout URL');
  assert.match(settlement, /function vayuma_mp_paystack_fail/);
  assert.match(settlement, /quantity=quantity\+\?[^;]*WHERE id=\?/);
  assert.match(settlement, /if \(!\$reserveStock\)[\s\S]*?Compatibility for pre-reservation pending checkouts/);
  assert.match(read('paystack_webhook.php'), /vayuma_mp_paystack_fail\(\$conn, \$marketReference/);
  assert.match(read('api/market/paystack_return.php'), /vayuma_mp_paystack_fail\(\$conn, \$reference/);
  const reconcile = read('cron/paystack_marketplace_reconcile.php');
  assert.match(reconcile, /PHP_SAPI !== 'cli'/);
  assert.match(reconcile, /INTERVAL 45 MINUTE/);
  assert.match(reconcile, /\['failed', 'abandoned', 'cancelled'\]/);
  assert.match(reconcile, /Pending\/unknown\/timeouts keep/);
  const sellerOrders = read('seller_orders.php');
  assert.match(sellerOrders, /paystack_attempt_status/);
  assert.match(sellerOrders, /Bank payout completion is not tracked in VAYUMA/);
  assert.match(sellerOrders, /pp\.seller_amount AS paystack_seller_amount/);
  const subscriptionWebhook = read('paystack_subscription_webhook.php');
  assert.match(subscriptionWebhook, /Retain only reconciliation fields/);
  assert.doesNotMatch(subscriptionWebhook, /\$payload = json_encode\(\$event/);
  assert.match(cart, /mktCartAddress/);
  assert.match(cart, /quoteToken/);
});

test('subscription billing durations use the configured one-time term', () => {
  const helper = path.join(root, 'lib/subscription_lib.php');
  const code = `require ${JSON.stringify(helper)}; echo json_encode([paystack_next_billing_date('monthly','2026-01-31 12:00:00'),paystack_next_billing_date('quarterly','2026-01-31 12:00:00'),paystack_next_billing_date('biannually','2026-01-31 12:00:00'),paystack_next_billing_date('annually','2026-01-31 12:00:00')]);`;
  const result = spawnSync(php, ['-d', 'display_errors=0', '-r', code], {encoding: 'utf8'});
  assert.equal(result.status, 0, result.stderr + result.stdout);
  assert.deepEqual(JSON.parse(result.stdout), ['2026-02-28', '2026-04-30', '2026-07-31', '2027-01-31']);
});

test('subscription renewal confirms the displayed server plan tuple and remains one-time', () => {
  const pay = read('paystack_subscribe.php');
  const paymentHelper = read('lib/paystack_subscription_payments.php');
  const subscribeScreen = read('subscribe.php');
  const statusScreen = read('subscription.php');
  const receiptScreen = read('subscription_receipt.php');
  const migration = read('database/migrations/paystack_subscriptions.sql');
  assert.match(pay, /\$membership\['monthly_price'\]/);
  assert.match(pay, /paystack_amount_minor_units\(\$expectedAmount\) === paystack_amount_minor_units\(\$price\)/);
  assert.match(pay, /\$expectedCurrency !== \$currency \|\| \$expectedInterval !== \$interval/);
  assert.match(pay, /'amount' => \$price/);
  assert.match(pay, /'currency' => \$currency/);
  assert.match(subscribeScreen, /name="expected_amount"/);
  assert.match(statusScreen, /name="expected_amount"/);
  assert.match(paymentHelper, /auto_renew=0/);
  assert.match(paymentHelper, /paystack_next_billing_date\(\$billingInterval, \$baseDate\)/);
  assert.match(paymentHelper, /Verified Paystack amount does not match the stored plan price/);
  assert.match(paymentHelper, /Verified Paystack currency does not match the subscription plan/);
  assert.match(paymentHelper, /sp\.currency AS payment_currency/);
  assert.match(paymentHelper, /\$membership\['payment_currency'\]/);
  assert.match(migration, /ADD COLUMN currency VARCHAR\(3\) NOT NULL DEFAULT/);
  assert.match(receiptScreen, /p\.currency/);
  assert.match(receiptScreen, /\$p\['currency'\]/);
});

test('failed and delayed webhook events verify provider state before releasing a checkout', () => {
  const market = read('paystack_webhook.php');
  const subscription = read('paystack_subscription_webhook.php');
  const subscriptionReturn = read('paystack_subscription_return.php');
  const subscriptionStatus = read('api/subscription_status.php');
  const orderStatus = read('api/order_payment_status.php');
  assert.match(market, /charge\.failed[\s\S]*?paystack_client_verify\(\$marketReference\)/);
  assert.match(market, /not in a terminal provider state/);
  assert.match(subscription, /charge\.failed[\s\S]*?paystack_client_verify\(\$reference\)/);
  assert.match(subscription, /\['failed', 'abandoned', 'cancelled'\]/);
  assert.match(subscriptionReturn, /Pending\/unknown states are not terminal/);
  assert.match(subscriptionReturn, /Do not pay again/);
  assert.match(subscriptionStatus, /payment_method.*paystack/);
  assert.match(subscriptionStatus, /paystack_client_verify\(\$reference\)/);
  assert.match(subscriptionStatus, /Unknown or pending states deliberately preserve local pending/);
  assert.match(orderStatus, /vayuma_payment_configuration_ready\(\)/);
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
  const integrity = fs.readFileSync(path.join(root, 'database/migrations/paystack_checkout_integrity.sql'), 'utf8');
  assert.match(integrity, /ADD COLUMN checkout_token VARCHAR\(64\)/);
  assert.match(integrity, /ADD COLUMN stock_reserved TINYINT\(1\)/);
  assert.match(integrity, /duplicate_checkout_lines/);
  assert.match(integrity, /CREATE UNIQUE INDEX uq_mp_checkout_line/);
});
