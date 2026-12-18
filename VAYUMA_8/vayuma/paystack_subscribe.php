<?php
/**
 * Manual-term Paystack subscription checkout.
 *
 * The runtime Paystack readiness gate protects this route. Checkout is one-time
 * for the selected term; no recurring authorization or automatic renewal is requested.
 */
require_once __DIR__ . '/includes/payment_gate.php';
vayuma_require_payment_processing();
session_start();
header('Cache-Control: private, no-store, max-age=0');
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/lib/subscription_lib.php';
require_once __DIR__ . '/lib/paystack_client.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: login.php');
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !vayuma_csrf_valid()) {
    $_SESSION['subscription_error'] = 'Your payment session expired. Refresh the page and try again.';
    header('Location: subscription.php');
    exit;
}

$userId = (int)$_SESSION['user_id'];
$role = (string)($_SESSION['role'] ?? '');
$email = trim((string)($_POST['email'] ?? ''));

// Staff and exempt accounts (is_staff=1 or free_account/negotiated_plan) are
// not charged for subscriptions through Paystack.
if (vayuma_subscription_exempt($conn, $userId)) {
    $_SESSION['subscription_error'] = 'Your account already has full platform access and does not require a paid subscription.';
    header('Location: subscription.php');
    exit;
}
$paymentId = 0;
$transactionOpen = false;
try {
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
        throw new InvalidArgumentException('Enter a valid email address for the Paystack receipt.');
    }
    $membership = ensure_user_subscription($conn, $userId, $role);
    // Without a `plan_type` column on subscription_plans in vayuma_db, a plan
    // is "paid" when monthly_price > 0. Free ($0) and negotiated plans are
    // not chargeable through Paystack checkout.
    if (!$membership || (float)($membership['monthly_price'] ?? 0) <= 0) {
        throw new RuntimeException('Paystack checkout is available only for paid stakeholder plans.');
    }
    $price = (float)($membership['monthly_price'] ?? 0);
    if ($price <= 0 || $price > 100000000) {
        throw new RuntimeException('This plan does not have a valid payment amount.');
    }
    $interval = strtolower((string)($membership['plan_billing_interval'] ?? $membership['billing_interval'] ?? 'monthly'));
    if (!in_array($interval, ['monthly', 'quarterly', 'biannually', 'annually'], true)) {
        throw new RuntimeException('This plan has an unsupported billing interval.');
    }
    $provider = (string)($membership['payment_provider'] ?? '');
    $isStillActive = ($membership['status'] ?? '') === 'active'
        && !empty($membership['expires_at'])
        && strtotime((string)$membership['expires_at']) >= time();
    if ($isStillActive) {
        throw new RuntimeException('Your current paid period is still active. You can renew after it expires.');
    }
    $periodEnded = !empty($membership['expires_at']) && strtotime((string)$membership['expires_at']) < time();
    if ($provider !== '' && $provider !== 'paystack' && !$periodEnded
        && !in_array((string)($membership['status'] ?? ''), ['expired', 'payment_due'], true)) {
        throw new RuntimeException('Your subscription is managed by another payment provider.');
    }

    $subscriptionId = (int)$membership['id'];
    $conn->begin_transaction();
    $transactionOpen = true;
    $lockStmt = $conn->prepare('SELECT id FROM user_subscriptions WHERE id=? AND user_id=? LIMIT 1 FOR UPDATE');
    if (!$lockStmt) throw new RuntimeException('Payment could not be prepared.');
    $lockStmt->bind_param('ii', $subscriptionId, $userId);
    $lockStmt->execute();
    $lockedMembership = $lockStmt->get_result()->fetch_assoc();
    $lockStmt->close();
    if (!$lockedMembership) throw new RuntimeException('Subscription could not be found.');
    $stmt = $conn->prepare(
        "SELECT id, created_at FROM subscription_payments
         WHERE subscription_id=? AND user_id=? AND payment_method='paystack' AND status='pending'
         ORDER BY id DESC LIMIT 1 FOR UPDATE"
    );
    if (!$stmt) throw new RuntimeException('Payment could not be prepared.');
    $stmt->bind_param('ii', $subscriptionId, $userId);
    $stmt->execute();
    $pending = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($pending && strtotime((string)$pending['created_at']) > time() - 900) {
        throw new RuntimeException('A Paystack checkout is already pending. Check its status before trying again.');
    }
    if ($pending) {
        $pendingId = (int)$pending['id'];
        $stmt = $conn->prepare("UPDATE subscription_payments SET status='failed', result_description='Expired checkout replaced' WHERE id=? AND status='pending'");
        $stmt->bind_param('i', $pendingId);
        $stmt->execute();
        $stmt->close();
    }
    $stmt = $conn->prepare(
        "INSERT INTO subscription_payments
         (subscription_id, user_id, amount, payment_method, billing_interval, status)
         VALUES (?, ?, ?, 'paystack', ?, 'pending')"
    );
    if (!$stmt) throw new RuntimeException('Payment could not be prepared.');
    $stmt->bind_param('iids', $subscriptionId, $userId, $price, $interval);
    $stmt->execute();
    $paymentId = (int)$stmt->insert_id;
    $stmt->close();
    $conn->commit();
    $transactionOpen = false;

    $config = paystack_config();
    $callback = (string)($config['subscription_callback_url'] ?? '');
    if ($callback === '') throw new RuntimeException('The subscription callback URL is not configured.');
    $result = paystack_client_initialize([
        'email' => $email,
        'amount' => $price,
        'currency' => strtoupper((string)($membership['currency'] ?? $config['currency'] ?? 'KES')),
        'callback_url' => $callback,
        'channels' => $config['checkout_channels'], // Paystack-hosted mobile money is required; add methods only when enabled for this merchant.
        'metadata' => [
            'purpose' => 'vayuma_subscription_term',
            'subscription_id' => $subscriptionId,
            'payment_id' => $paymentId,
            'user_id' => $userId,
            'billing_interval' => $interval,
            'domain' => 'subscription',
        ],
    ]);
    $reference = trim((string)($result['reference'] ?? ''));
    $url = trim((string)($result['authorization_url'] ?? ''));
    if ($reference === '' || !preg_match('~^https://checkout\.paystack\.com/~i', $url)) {
        throw new RuntimeException('Paystack did not return a safe hosted checkout.');
    }
    $stmt = $conn->prepare(
        "UPDATE subscription_payments SET paystack_reference=?, transaction_reference=?
         WHERE id=? AND user_id=? AND status='pending' AND paystack_reference IS NULL"
    );
    $stmt->bind_param('ssii', $reference, $reference, $paymentId, $userId);
    $stmt->execute();
    if ($stmt->affected_rows !== 1) throw new RuntimeException('Payment reference could not be stored.');
    $stmt->close();
    header('Location: ' . $url, true, 303);
    exit;
} catch (Throwable $e) {
    if ($transactionOpen) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
    }
    if ($paymentId > 0) {
        try {
            $stmt = $conn->prepare("UPDATE subscription_payments SET status='failed', result_description='Checkout initialization failed' WHERE id=? AND status='pending'");
            $stmt->bind_param('i', $paymentId);
            $stmt->execute();
            $stmt->close();
        } catch (Throwable $ignored) {}
    }
    error_log('VAYUMA Paystack subscription checkout unavailable.');
    $_SESSION['subscription_error'] = $e instanceof InvalidArgumentException
        ? $e->getMessage()
        : 'We could not start this payment. Check its status before trying again.';
    header('Location: subscription.php');
    exit;
}
