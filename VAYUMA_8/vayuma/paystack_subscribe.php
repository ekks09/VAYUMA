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
require_once __DIR__ . '/includes/language.php';
$sw = function_exists('vayuma_lang_is_sw') && vayuma_lang_is_sw();
$L = static fn(string $en, string $swText): string => $sw ? $swText : $en;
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
    $_SESSION['subscription_error'] = $L('Your payment session expired. Refresh the page and try again.', 'Kipindi cha malipo kimeisha. Onyesha upya ukurasa na ujaribu tena.');
    header('Location: subscription.php');
    exit;
}

$userId = (int)$_SESSION['user_id'];
$role = (string)($_SESSION['role'] ?? '');
$email = trim((string)($_POST['email'] ?? ''));

// Staff and exempt accounts (is_staff=1 or free_account/negotiated_plan) are
// not charged for subscriptions through Paystack.
if (vayuma_subscription_exempt($conn, $userId)) {
    $_SESSION['subscription_error'] = $L('Your account already has full access and does not need a paid subscription.', 'Akaunti yako tayari ina ufikiaji kamili na haihitaji usajili wa kulipia.');
    header('Location: subscription.php');
    exit;
}
$paymentId = 0;
$transactionOpen = false;
$providerInitializationAttempted = false;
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
    $price = trim((string)($membership['monthly_price'] ?? '0'));
    if ((float)$price <= 0 || (float)$price > 100000000) {
        throw new RuntimeException('This plan does not have a valid payment amount.');
    }
    $interval = strtolower((string)($membership['plan_billing_interval'] ?? $membership['billing_interval'] ?? 'monthly'));
    if (!in_array($interval, ['monthly', 'quarterly', 'biannually', 'annually'], true)) {
        throw new RuntimeException('This plan has an unsupported billing interval.');
    }
    $currency = strtoupper(trim((string)($membership['currency'] ?? 'KES')));
    $expectedAmount = trim((string)($_POST['expected_amount'] ?? ''));
    $expectedCurrency = strtoupper(trim((string)($_POST['expected_currency'] ?? '')));
    $expectedInterval = strtolower(trim((string)($_POST['expected_interval'] ?? '')));
    $amountStillMatches = false;
    try {
        $amountStillMatches = $expectedAmount !== ''
            && paystack_amount_minor_units($expectedAmount) === paystack_amount_minor_units($price);
    } catch (Throwable $ignored) {}
    if (!$amountStillMatches || $expectedCurrency !== $currency || $expectedInterval !== $interval) {
        throw new InvalidArgumentException('Plan confirmation mismatch.');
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
    $reference = 'VYSUB-' . strtoupper(bin2hex(random_bytes(16)));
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
        if ($pending) {
            throw new RuntimeException('A payment is still awaiting confirmation. Check your subscription status before trying again.');
        }
    $stmt = $conn->prepare(
        "INSERT INTO subscription_payments
         (subscription_id, user_id, amount, currency, payment_method, billing_interval,
          customer_email, paystack_reference, transaction_reference, status)
         VALUES (?, ?, ?, ?, 'paystack', ?, ?, ?, ?, 'pending')"
    );
    if (!$stmt) throw new RuntimeException('Payment could not be prepared.');
    $stmt->bind_param('iidsssss', $subscriptionId, $userId, $price, $currency, $interval, $email, $reference, $reference);
    $stmt->execute();
    $paymentId = (int)$stmt->insert_id;
    $stmt->close();
    $conn->commit();
    $transactionOpen = false;

    $config = paystack_client_config();
    $callback = (string)($config['subscription_callback_url'] ?? '');
    if ($callback === '') throw new RuntimeException('The subscription callback URL is not configured.');
    // Once the provider request is sent, a timeout can mean Paystack created
    // the hosted transaction but the response was lost. Preserve the pending
    // reference in that ambiguous case; never invite a duplicate charge.
    $providerInitializationAttempted = true;
    $result = paystack_client_initialize([
        'email' => $email,
        'amount' => $price,
        'reference' => $reference,
        'currency' => $currency,
        'callback_url' => $callback,
        'channels' => $config['checkout_channels'], // Only merchant-confirmed hosted-checkout methods are sent.
        'metadata' => [
            'purpose' => 'vayuma_subscription_term',
            'subscription_id' => $subscriptionId,
            'payment_id' => $paymentId,
            'user_id' => $userId,
            'billing_interval' => $interval,
            'domain' => 'subscription',
        ],
    ]);
    $providerReference = trim((string)($result['reference'] ?? ''));
    $url = trim((string)($result['authorization_url'] ?? ''));
    if ($providerReference === '' || !hash_equals($reference, $providerReference)
        || !preg_match('~^https://checkout\.paystack\.com/~i', $url)) {
        throw new RuntimeException('Paystack did not return the expected hosted checkout.');
    }
    $stmt = $conn->prepare(
        "UPDATE subscription_payments SET paystack_authorization_url=?
         WHERE id=? AND user_id=? AND status='pending' AND paystack_reference=?"
    );
    $stmt->bind_param('siis', $url, $paymentId, $userId, $reference);
    $stmt->execute();
    if ($stmt->affected_rows !== 1) throw new RuntimeException('Payment reference could not be stored.');
    $stmt->close();
    header('Location: ' . $url, true, 303);
    exit;
} catch (Throwable $e) {
    if ($transactionOpen) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
    }
    if ($paymentId > 0 && !$providerInitializationAttempted) {
        try {
            $stmt = $conn->prepare("UPDATE subscription_payments SET status='failed', result_description='Checkout initialization not attempted' WHERE id=? AND status='pending'");
            $stmt->bind_param('i', $paymentId);
            $stmt->execute();
            $stmt->close();
        } catch (Throwable $ignored) {}
    }
    error_log('VAYUMA Paystack subscription checkout unavailable.');
    $_SESSION['subscription_error'] = $providerInitializationAttempted
        ? $L('The payment request may still be processing. Do not pay again; check your subscription status shortly.', 'Ombi la malipo linaweza kuwa linaendelea. Usilipe tena; kagua hali ya usajili wako hivi karibuni.')
        : ($e instanceof InvalidArgumentException && $e->getMessage() === 'Plan confirmation mismatch.'
        ? $L('The plan price or billing term changed. Review the updated plan before paying.', 'Bei au muda wa mpango umebadilika. Kagua maelezo mapya kabla ya kulipa.')
        : ($e instanceof InvalidArgumentException
            ? $L('Check the plan price and receipt email, then try again.', 'Kagua bei ya mpango na barua pepe ya risiti, kisha ujaribu tena.')
            : $L('We could not start this payment. Check its status before trying again.', 'Hatukuweza kuanzisha malipo haya. Kagua hali yake kabla ya kujaribu tena.')));
    header('Location: subscription.php');
    exit;
}
