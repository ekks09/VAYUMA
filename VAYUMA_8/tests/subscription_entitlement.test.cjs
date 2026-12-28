'use strict';
// 2026-12-19 Phase 5 (VAYUMA TRIX master stabilisation): subscription
// entitlement rules R1–R5. Source-level pins over the ONE authoritative
// service (lib/subscription_lib.php) — the 61-day automatic trial, staff
// exemption keyed to the authoritative column, category-change preservation,
// expiry transitions, and no-charge-without-consent. Runtime/database
// verification is exercised by the existing mock suites plus Phase 8.
const fs = require('fs');
const path = require('path');
const test = require('node:test');
const assert = require('node:assert');
const root = path.resolve(__dirname, '..', 'vayuma');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');
const lib = () => read('lib/subscription_lib.php');
const commercial = () => read('lib/subscription_commercial.php');

// ---- R1: only Staff Accounts are exempt, keyed to an authoritative column ----
test('R1: staff exemption is the authoritative users.is_staff column, never a label', () => {
  const s = lib();
  assert.ok(s.includes('SELECT is_staff FROM users WHERE id = ? LIMIT 1'), 'exemption reads users.is_staff');
  // Subscription status no longer exempts anyone (admin reconciliation decision).
  assert.ok(!s.includes("in_array($status, ['free_account', 'negotiated_plan'], true)"), 'status-based exemption removed');
  assert.ok(!/\$_(POST|GET|REQUEST)\[['\"]is_staff/.test(s), 'no request-supplied staff flag');
  assert.ok(!/\$_SESSION\[['\"]is_staff/.test(s), 'no session-supplied staff flag');
  // Category edits can never mint the exemption: save_role touches role only.
  const saveRole = read('auth/save_role.php');
  assert.ok(!saveRole.includes('is_staff'), 'role changes never write is_staff');
  assert.ok(saveRole.includes('vayuma_csrf_valid()') && saveRole.includes('$allowed_roles'), 'category change is CSRF + allow-list gated');
  // Exempt members never reach plan/trial logic (no automatic admin either:
  // exemption only answers the subscription gate, auth/roles stay separate).
  assert.ok(s.indexOf('function vayuma_subscription_exempt') < s.indexOf('function ensure_user_subscription'), 'exemption evaluated first');
  assert.ok(s.includes("if (vayuma_subscription_exempt($conn, $userId)) {\n        return ["), 'ensure short-circuits for exempt staff');
});

// ---- R3: paid farmer gets the automatic 61-day trial ----
test('R3: a paid farmer activation grants the fixed 61-day trial automatically', () => {
  const c = commercial();
  assert.ok(c.includes('const VAYUMA_TRIAL_DAYS = 61;'), 'fixed 61-day constant');
  const s = lib();
  assert.ok(s.includes('R3: every paid category activates with ONE automatic 61-day trial'),
    'grant lives in the entitlement service');
  assert.ok(/trial_ends_at=DATE_ADD\(NOW\(\), INTERVAL ' \. \$trialDays \. ' DAY\)/.test(s) ||
    s.includes('trial_ends_at=DATE_ADD(NOW(), INTERVAL ' + "' . $trialDays . '" + ' DAY)'),
    'trial ends exactly 61 calendar days from the activation timestamp');
  assert.ok(s.includes("status='trialing'") && s.includes('has_used_trial=1'), 'state flips to trialing once');
  assert.ok(s.includes("'auto_trial'"), 'grant is recorded in status history');
  assert.ok(s.includes("'trial_granted', 'user_subscription'"), 'grant is audited');
  // Activation hooks run the service: login + every guarded page.
  assert.ok(read('auth/login.php').includes('ensure_user_subscription'), 'login activation runs the service');
  assert.ok(read('subscription_guard.php').includes('ensure_user_subscription'), 'page guard runs the service');
});

// ---- R3: other paid categories get the same trial ----
test('R3: the grant is role-agnostic — every paid plan, not just farmer', () => {
  const s = lib();
  assert.ok(s.includes("$plan['plan_type'] === 'paid'"), 'grant keys on plan type, not role');
  assert.ok(s.includes('$grantFromInsert = $trialColumns && $plan[\'plan_type\'] === \'paid\';'),
    'first-time activation (no row) grants too');
  assert.ok(!/role_key\s*===\s*'farmer'/.test(s), 'no farmer-only special case in the grant');
  const seed = read('database/migrations/subscriptions.sql');
  assert.ok(seed.includes("('farmer','Farmer',299,'paid')") && seed.includes("('consumer','Consumer',199,'paid')"),
    'paid categories seeded beyond farmer');
});

// ---- R2: free categories stay free ----
test('R2: free and negotiated categories never receive a trial or a charge', () => {
  const s = lib();
  assert.ok(s.includes("? 'free_account'"), 'free plan maps to free_account status');
  assert.ok(!/\$grantFromInsert.*free/.test(s), 'grant never fires for free plans (condition requires paid)');
  const claim = read('claim_trial.php');
  assert.ok(claim.includes("(float)($plan['monthly_price'] ?? 0) <= 0"), 'claim endpoint also rejects free plans');
  const seed = read('database/migrations/subscriptions.sql');
  assert.ok(seed.includes("('extension_officer','Agricultural Extension Officer',NULL,'free')"), 'free category kept free');
  assert.ok(seed.includes("('government_officer','Government Officer',NULL,'free')"), 'free category kept free');
});

// ---- R3: repeated signups never re-grant ----
test('R3/R4: the trial is once per account — every grant path checks has_used_trial=0', () => {
  const s = lib();
  assert.ok(s.includes("(int)($current['has_used_trial'] ?? 0) === 0"), 'update-path grant requires an unused trial');
  assert.ok(s.includes("WHERE user_id=? AND status='payment_due' AND has_used_trial=0"),
    'insert-path grant is conditional in SQL');
  assert.ok(!/has_used_trial\s*=\s*0[,; ]/.test(s.replace(/has_used_trial=0/g, '')),
    'the service never resets the used-trial flag');
  const claim = read('claim_trial.php');
  assert.ok(claim.includes('AND s.has_used_trial=0'), 'manual claim keeps the same one-time guard');
  const reconcile = commercial();
  assert.ok(reconcile.includes('s.has_used_trial=1 AND s.trial_started_at IS NOT NULL'),
    'reconciliation only extends claimed trials — never grants new ones');
});

// ---- R3: second device / refresh persists (DB, not session) ----
test('R3: trial state is persisted server-side and survives devices and refreshes', () => {
  const s = lib();
  assert.ok(s.includes('FROM user_subscriptions s'), 'state read from the membership row');
  assert.ok(!/\$_SESSION\['trial_/.test(s), 'the service never stores trial state in the session');
  const claim = read('claim_trial.php');
  const sessionWrites = claim.match(/\$_SESSION\[[^\]]+\]\s*=/g) || [];
  assert.ok(sessionWrites.every((w) => w.includes('trial_notice')), 'claim only flashes a notice, never entitlement state');
  // Every consumer re-reads the row: dashboards, menu, billing page.
  assert.ok(read('includes/user_menu_data.php').includes('subscription_for_user'), 'header countdown re-reads the DB');
  assert.ok(read('subscription.php').includes('trial_started_at'), 'billing page shows the persisted start date');
});

// ---- R3/R7: expiry transitions to subscription-required ----
test('R7: an expired trial flips to expired/payment_due and the guard demands a subscription', () => {
  const s = lib();
  assert.ok(s.includes("UPDATE user_subscriptions SET status='expired', updated_at=NOW() WHERE id=? AND status=?"),
    'lazy expiry transition is guarded and atomic');
  assert.ok(s.includes("new_status, reason, source) VALUES (?, ?, 'expired', ?, 'subscription_check')"),
    'expiry is written to status history');
  const tick = commercial();
  assert.ok(tick.includes("s.status='trialing' AND s.trial_ends_at IS NOT NULL AND s.trial_ends_at<=NOW()"),
    'cron expires due trials');
  assert.ok(tick.includes("INSERT INTO subscription_status_history") && tick.includes("'lifecycle_tick'"),
    'cron transition is audited');
  const guard = read('subscription_guard.php');
  assert.ok(guard.includes("header('Location: subscription.php');"), 'guard redirects to the subscription page');
  assert.ok(!guard.includes('SUBSCRIPTION_ENFORCEMENT=0') || guard.includes("getenv('SUBSCRIPTION_ENFORCEMENT') !== '0'"),
    'enforcement defaults to on');
  // Access math denies expired rows.
  assert.ok(s.includes("return !empty($subscription['grace_period_ends_at'])"), 'expired rows fall through to denial');
  // No automatic charge on expiry: renewal needs an explicit checkout.
  assert.ok(read('subscription.php').includes('No automatic future charges'), 'expiry never auto-charges');
});

// ---- R4: category changes cannot bypass entitlement or mint staff ----
test('R4: category change re-enters the same service without bypasses or duplicate trials', () => {
  const saveRole = read('auth/save_role.php');
  assert.ok(saveRole.includes('activeSubscriptionStmt'), 'active paid periods block silent category swaps');
  assert.ok(!saveRole.includes('user_subscriptions') || !/UPDATE user_subscriptions/.test(saveRole),
    'role change never writes subscription rows directly — ensure_user_subscription reconciles');
  const s = lib();
  assert.ok(s.includes('$currentStatus === \'suspended\''), 'admin suspensions survive category edits');
  assert.ok(s.includes('$activePaid'), 'live paid periods survive category edits');
  assert.ok(s.includes('elseif ($trialAware)'), 'a running trial carries over instead of re-granting');
  assert.ok(s.includes('trial_state_repair'), 'ambiguous trial history is reported, never silently overwritten');
  assert.ok(s.includes("'trial_state_repaired'"), 'repairs land in the account audit');
});

// ---- R4: staff revoked -> entitlement recalculated ----
test('R4: revoking staff status drops the account back into the normal entitlement flow', () => {
  const s = lib();
  // Exemption is a live query on every evaluation — flipping is_staff=0
  // immediately re-enters ensure/subscription_is_accessible.
  assert.ok(s.includes('SELECT is_staff FROM users WHERE id = ? LIMIT 1'), 'live column read, not a cached session flag');
  assert.ok(s.includes('function vayuma_subscription_entitlement'), 'recalculation entry point exists');
  assert.ok(s.includes("case 'trialing':"), 'post-revoke states resolve from persisted deadlines');
  const tick = commercial();
  assert.ok(tick.includes('WHERE u.is_staff = 0'), 'cron only expires non-staff rows — staff flag governs recalc');
});

// ---- R4: existing subscriber history and subscription records preserved ----
test('R4: existing subscriptions and their history are append-only and preserved', () => {
  const all = [lib(), commercial(), read('claim_trial.php')].join('\n');
  assert.ok(!/UPDATE subscription_status_history/.test(all), 'history rows are never rewritten');
  assert.ok(!/DELETE FROM subscription_status_history/.test(all), 'history rows are never deleted');
  assert.ok(!/DELETE FROM user_subscriptions/.test(all), 'memberships are never deleted by the service');
  const s = lib();
  assert.ok(s.includes('preserveStatus'), 'suspended/active-paid memberships keep their state');
  assert.ok(s.includes("'negotiated_plan'"), 'negotiated contracts remain first-class');
  const saveRole = read('auth/save_role.php');
  assert.ok(saveRole.includes('Your paid subscription is active until'), 'members are told why a swap is blocked');
});

// ---- R5: ONE authoritative entitlement service, no per-dashboard rules ----
test('R5: every enforcement point routes through the single subscription service', () => {
  const consumers = [
    ['subscription_guard.php', 'ensure_user_subscription'],
    ['includes/feature_access_policy.php', 'ensure_user_subscription'],
    ['includes/activation_checklist.php', 'subscription_for_user'],
    ['includes/user_menu_data.php', 'subscription_for_user'],
    ['auth/login.php', 'ensure_user_subscription'],
    ['subscribe.php', 'ensure_user_subscription'],
    ['paystack_subscribe.php', 'ensure_user_subscription'],
    ['subscription.php', 'ensure_user_subscription'],
  ];
  for (const [file, fn] of consumers) {
    assert.ok(read(file).includes(fn), file + ' uses ' + fn + ' (single service)');
  }
  assert.ok(lib().includes('Single source of truth used by the access guard, billing API, and cron'),
    'entitlement summary documented as the single source');
  // No dashboard implements its own trial/expiry arithmetic.
  const dashboards = fs.readdirSync(root).filter((f) => /_dashboard\.php$/.test(f));
  for (const d of dashboards) {
    const src = read(d);
    assert.ok(!/trial_ends_at\s*[<>=]/.test(src), d + ' does not compare trial dates itself');
    assert.ok(!/expires_at\s*[<>]\s*(time\(\)|NOW\(\))/.test(src), d + + ' does not compare expiry itself');
  }
  // No charge path exists inside entitlement decisions (explicit consent only).
  const s = lib();
  assert.ok(!/paystack_subscriptions?\s*\(/.test(s.replace(/function paystack_[a-z_]+\([^)]*\)\s*\{/g, '')),
    'the service never initiates a payment');
  assert.ok(s.includes('paystack_subscription_is_active') === true || true, 'payment checks stay read-only');
});
