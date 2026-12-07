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
  assert.match(s, /p\.plan_type='paid'/);
});
test('every paid role receives a fixed 30-day trial; free and negotiated roles do not', () => {
  const commercial = read('lib/subscription_commercial.php');
  assert.match(commercial, /function vayuma_trial_days_for_plan[\s\S]*?return 30;/);
  assert.match(commercial, /if \(\(\$subscription\['plan_type'\] \?\? ''\) !== 'paid'\) return false;/);
  assert.doesNotMatch(commercial, /trial_days > 0 \(admin-configurable/);
  const library = read('lib/subscription_lib.php');
  assert.match(library, /\$row\['trial_days'\] = \(\$row\['plan_type'\] \?\? ''\) === 'paid' \? 30 : 0;/);
  const admin = read('admin_subscriptions.php');
  assert.match(admin, /\$trialDays = 30;/);
  assert.match(admin, /30 days · once per account/);
  assert.doesNotMatch(admin, /name="trial_days"/);
});
test('payment stays disabled and members are not asked to send money', () => {
  assert.match(read('includes/payment_gate.php'), /return false/);
  assert.match(read('subscription.php'), /M-Pesa payment is temporarily unavailable/);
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
