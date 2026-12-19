// Source-level regression checks only; they do not replace database or browser tests.
const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const root = path.join(__dirname, '../vayuma');
const read = name => fs.readFileSync(path.join(root, name), 'utf8');
test('trial claim is authenticated, CSRF protected and one-time', () => {
  const s = read('claim_trial.php');
  assert.match(s, /logged_in/); assert.match(s, /vayuma_csrf_valid\(\)/);
  assert.match(s, /has_used_trial=0/); assert.match(s, /INTERVAL \? DAY/);
  assert.doesNotMatch(s, /p\.trial_days>0/);
  assert.match(s, /\(float\)\(\$plan\['monthly_price'\] \?\? 0\) <= 0/);
});
test('every paid role receives a fixed 61-day free plan; free and negotiated roles do not', () => {
  const commercial = read('lib/subscription_commercial.php');
  assert.match(commercial, /const VAYUMA_TRIAL_DAYS = 61;/);
  assert.match(commercial, /function vayuma_trial_days_for_plan[\s\S]*?return VAYUMA_TRIAL_DAYS;/);
  assert.match(commercial, /if \(\(float\)\(\$subscription\['monthly_price'\] \?\? 0\) <= 0\) return false;/);
  assert.doesNotMatch(commercial, /trial_days > 0 \(admin-configurable/);
  const library = read('lib/subscription_lib.php');
  assert.match(library, /vayuma_schema_select\(\$conn, 'subscription_plans', 'p', 'trial_days', "0"\)/);
  assert.match(library, /\$row\['trial_days'\] = \$row\['plan_type'\] === 'paid' \? 61 : 0;/);
  assert.doesNotMatch(library, /p\.plan_type/);
  const admin = read('admin_subscriptions.php');
  assert.match(admin, /\$trialDays = VAYUMA_TRIAL_DAYS;/);
  assert.match(admin, /days · once per account/);
  assert.doesNotMatch(admin, /name="trial_days"/);
});
test('already-claimed free plans get their counting days raised to 61 in the billing engine', () => {
  const commercial = read('lib/subscription_commercial.php');
  assert.match(commercial, /function vayuma_trial_length_reconcile/);
  assert.match(commercial, /trial_ends_at=DATE_ADD\(trial_started_at, INTERVAL/);
  assert.match(commercial, /status='trialing'/);
  assert.match(commercial, /!vayuma-disabled:/);
  assert.match(commercial, /vayuma_trial_length_reconcile\(\$conn, null, \$limit\)/);
  const library = read('lib/subscription_lib.php');
  assert.match(library, /vayuma_trial_length_reconcile\(\$conn, \$userId, 1\)/);
  const migration = fs.readFileSync(path.join(root, 'database/migrations/2026_12_trial_61_days.sql'), 'utf8');
  assert.match(migration, /SET trial_days = 61/);
  assert.match(migration, /INTERVAL 61 DAY/);
  assert.match(migration, /NOT LIKE '!vayuma-disabled:%'/);
  assert.match(migration, /SET s\.status = 'trialing'/);
  const subscription = read('subscription.php');
  assert.match(subscription, /61 free days/);
  assert.doesNotMatch(subscription, /30-day trial active/);
});
test('new Paystack checkouts require explicit opt-in while verified payments remain reconcilable', () => {
  const gate = read('includes/payment_gate.php');
  assert.match(gate, /getenv\('PAYMENTS_ENABLED'\) === '1'/);
  assert.match(gate, /vayuma_payment_configuration_ready\(\)/);
  assert.match(gate, /vayuma_require_payment_verification/);
  assert.match(gate, /sk_live_/);
  assert.match(gate, /APP_ENV/);
  assert.match(read('lib/paystack_client.php'), /webhook_secrets/);
  assert.match(read('subscription.php'), /Secure Paystack checkout is temporarily unavailable/);
  assert.match(read('subscription.php'), /One-time payment only\. No automatic future charges/);
  assert.match(read('subscription.php'), /Access starts only after payment is verified/);
});
test('all dashboard templates render the shared banner', () => {
  for (const name of ['farmer','buyer','consumer','transport','cooperative','extension','finance','researcher','stakeholder'])
    assert.match(read(name + '_dashboard.php'), /render_subscription_banner\(/, name);
  assert.match(read('stakeholder_dashboard_core.php'), /render_subscription_banner\(/);
});
test('guard requires unexpired trial or paid periods, preserving free and approved negotiated plans', () => {
 const s = read('lib/subscription_lib.php');
 assert.match(s, /trial_ends_at.*> time\(\)/);
 assert.match(s, /expires_at.*> time\(\)/);
 assert.match(s, /negotiated_approved/);
 assert.match(s, /plan_type.*free/);
});
