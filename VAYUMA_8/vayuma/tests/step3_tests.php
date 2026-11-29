<?php
/**
 * VAYUMA — Step 3 commercial engine tests (CLI only).
 *
 * Usage:
 *   php tests/step3_tests.php               # pure-function tests (no DB needed)
 *   php tests/step3_tests.php --with-db     # adds read-only database checks
 *
 * Safety: the DB phase is strictly READ-ONLY (SHOW TABLES / SELECT). It never
 * writes, activates or expires anything.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }

$withDb = in_array('--with-db', $argv, true);
$appRoot = dirname(__DIR__);
require_once $appRoot . '/lib/subscription_lib.php';
require_once $appRoot . '/lib/subscription_commercial.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $name\n"; }
    else { $fail++; echo "  FAIL  $name\n"; }
}

echo "== Part A: money handling ==\n";
check('KES 299 → 29900 minor units', vayuma_minor_units(299) === 29900);
check('KES 299.50 → 29950 minor units', vayuma_minor_units(299.50) === 29950);
check('KES 0 → 0 minor units', vayuma_minor_units(0) === 0);
check('negative amount rejected', (static function () { try { vayuma_minor_units(-1); return false; } catch (InvalidArgumentException $e) { return true; } })());
check('minor → decimal round-trip', vayuma_minor_to_decimal(vayuma_minor_units('1999.05')) === '1999.05');
check('minor → decimal padding', vayuma_minor_to_decimal(29900) === '299.00');

echo "\n== Part B: trial eligibility (30-day trial is for PAID accounts only) ==\n";
$paidSub = ['plan_type' => 'paid', 'trial_days' => 30, 'has_used_trial' => 0, 'status' => 'payment_due', 'expires_at' => null];
check('paid plan, unused trial → claimable', vayuma_trial_claimable($paidSub) === true);
check('FREE plan → never claimable', vayuma_trial_claimable(['plan_type' => 'free', 'trial_days' => 30, 'has_used_trial' => 0, 'status' => 'free_account']) === false);
check('NEGOTIATED plan → never claimable', vayuma_trial_claimable(['plan_type' => 'negotiated', 'trial_days' => 30, 'has_used_trial' => 0, 'status' => 'negotiated_plan']) === false);
check('trial_days = 0 → not claimable', vayuma_trial_claimable(array_merge($paidSub, ['trial_days' => 0])) === false);
check('already used trial → not claimable', vayuma_trial_claimable(array_merge($paidSub, ['has_used_trial' => 1])) === false);
check('active paid period → not claimable', vayuma_trial_claimable(array_merge($paidSub, ['expires_at' => date('Y-m-d H:i:s', time() + 86400)])) === false);
check('current trial → not claimable', vayuma_trial_claimable(array_merge($paidSub, ['status' => 'trialing'])) === false);
check('expired paid period → claimable again (trial flag governs)', vayuma_trial_claimable(array_merge($paidSub, ['expires_at' => date('Y-m-d H:i:s', time() - 86400)])) === true);
check('missing subscription → not claimable', vayuma_trial_claimable(null) === false);
check('trial days helper: paid plan 30 → 30', vayuma_trial_days_for_plan(['plan_type' => 'paid', 'trial_days' => 30]) === 30);
check('trial days helper: capped at 90', vayuma_trial_days_for_plan(['plan_type' => 'paid', 'trial_days' => 400]) === 90);
check('trial days helper: free plan → 0', vayuma_trial_days_for_plan(['plan_type' => 'free', 'trial_days' => 30]) === 0);

echo "\n== Part C: subscription state machine (accessibility rules) ==\n";
check('active + future expiry → accessible', subscription_is_accessible(['status' => 'active', 'expires_at' => date('Y-m-d H:i:s', time() + 3600)]) === true);
check('active + past expiry → inaccessible', subscription_is_accessible(['status' => 'active', 'expires_at' => date('Y-m-d H:i:s', time() - 3600)]) === false);
check('SUSPENDED → always inaccessible (even with paid period)', subscription_is_accessible(['status' => 'suspended', 'expires_at' => date('Y-m-d H:i:s', time() + 86400)]) === false);
check('payment_due → inaccessible', subscription_is_accessible(['status' => 'payment_due']) === false);
check('expired → inaccessible', subscription_is_accessible(['status' => 'expired']) === false);
check('free_account with free plan → accessible', subscription_is_accessible(['status' => 'free_account', 'plan_type' => 'free']) === true);
check('negotiated unapproved → inaccessible', subscription_is_accessible(['status' => 'negotiated_plan', 'negotiated_approved' => 0]) === false);
check('negotiated approved → accessible', subscription_is_accessible(['status' => 'negotiated_plan', 'negotiated_approved' => 1]) === true);
check('trial + future end → accessible', subscription_is_accessible(['status' => 'trialing', 'trial_ends_at' => date('Y-m-d H:i:s', time() + 3600)]) === true);
check('trial + past end → inaccessible', subscription_is_accessible(['status' => 'trialing', 'trial_ends_at' => date('Y-m-d H:i:s', time() - 3600)]) === false);
check('null subscription → inaccessible', subscription_is_accessible(null) === false);

echo "\n== Part D: labels & billing dates ==\n";
check('suspended label', subscription_status_label('suspended') === 'Suspended');
check('trialing label', subscription_status_label('trialing') === 'Trial');
check('next billing monthly keeps day-of-month', paystack_next_billing_date('monthly', '2026-01-31') === '2026-02-28');
check('next billing annually', paystack_next_billing_date('annually', '2026-03-15') === '2027-03-15');
check('unsupported interval rejected', (static function () { try { paystack_next_billing_date('weekly'); return false; } catch (InvalidArgumentException $e) { return true; } })());

if (!$withDb) {
    echo "\nSummary: $pass passed, $fail failed (pure functions only; add --with-db for read-only DB checks)\n";
    exit($fail === 0 ? 0 : 1);
}

echo "\n== Part E: read-only database checks ==\n";
if (!class_exists('mysqli')) { echo "  SKIP  mysqli not available\n"; exit($fail === 0 ? 0 : 1); }
try { require $appRoot . '/config/db.php'; } catch (Throwable $e) { $conn = null; }
if (!isset($conn) || !$conn) { echo "  SKIP  database unavailable\n"; exit($fail === 0 ? 0 : 1); }

foreach (['subscription_plan_price_history', 'subscription_provider_events', 'subscription_negotiated_agreements',
          'subscription_entitlement_rules', 'subscription_audit_log'] as $table) {
    $r = $conn->query('SHOW TABLES LIKE "' . $table . '"');
    check("table exists: $table", $r && $r->num_rows === 1);
}
$col = $conn->query("SHOW COLUMNS FROM user_subscriptions LIKE 'status'");
$row = $col ? $col->fetch_assoc() : null;
check("user_subscriptions.status supports 'suspended'", $row !== null && strpos((string)$row['Type'], 'suspended') !== false);
$col = $conn->query("SHOW COLUMNS FROM subscription_plans LIKE 'trial_days'");
check("subscription_plans.trial_days exists", $col && $col->num_rows === 1);
/* Paid plans must default to a 30-day trial; free/negotiated to none. */
$r = $conn->query("SELECT plan_type, COUNT(*) AS n, MIN(trial_days) AS min_d, MAX(trial_days) AS max_d FROM subscription_plans GROUP BY plan_type");
$types = [];
while ($row = $r->fetch_assoc()) $types[$row['plan_type']] = $row;
check('paid plans have trial_days > 0', isset($types['paid']) && (int)$types['paid']['min_d'] > 0);
check('free plans have trial_days = 0', isset($types['free']) && (int)$types['free']['max_d'] === 0);
check('negotiated plans have trial_days = 0', !isset($types['negotiated']) || (int)$types['negotiated']['max_d'] === 0);
/* Baseline price history preserved for every plan. */
$r = $conn->query('SELECT COUNT(DISTINCT plan_id) AS covered FROM subscription_plan_price_history');
$p2 = $conn->query('SELECT COUNT(*) AS total FROM subscription_plans');
check('price history baseline covers every plan', $r && $p2 && (int)($r->fetch_assoc()['covered'] ?? 0) === (int)($p2->fetch_assoc()['total'] ?? 1));
/* Ownership guard sanity: impossible ids resolve to nothing. */
$impossible = 2147483000;
$st = $conn->prepare('SELECT id FROM user_subscriptions WHERE id=? AND user_id=? LIMIT 1');
$st->bind_param('ii', $impossible, $impossible);
$st->execute();
check('membership lookup rejects impossible ids', $st->get_result()->fetch_assoc() === null);
$st->close();

echo "\nSummary: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
