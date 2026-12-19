<?php
/** Resume an existing subscription checkout without creating another reference. */
require_once __DIR__ . '/includes/payment_gate.php';
vayuma_require_payment_verification();
session_start();
header('Cache-Control: private, no-store, max-age=0');
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/lib/paystack_client.php';
require_once __DIR__ . '/lib/paystack_subscription_payments.php';

if (empty($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: login.php');
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !vayuma_csrf_valid()) {
    http_response_code(403);
    exit('Request could not be verified.');
}
$userId = (int)$_SESSION['user_id'];
$paymentId = filter_var($_POST['payment_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($paymentId === false) {
    $_SESSION['subscription_error'] = 'Payment status could not be loaded. Check your subscription before retrying.';
    header('Location: subscription.php');
    exit;
}

try {
    $stmt = $conn->prepare("SELECT id, status, paystack_reference, paystack_authorization_url
        FROM subscription_payments
        WHERE id=? AND user_id=? AND payment_method='paystack' LIMIT 1");
    if (!$stmt) throw new RuntimeException('Payment lookup unavailable.');
    $stmt->bind_param('ii', $paymentId, $userId);
    $stmt->execute();
    $payment = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$payment) throw new DomainException('Payment not found for this account.');
    if ((string)$payment['status'] === 'paid') {
        header('Location: subscription_receipt.php?payment_id=' . (int)$payment['id'], true, 303);
        exit;
    }
    if ((string)$payment['status'] !== 'pending') {
        $_SESSION['subscription_error'] = 'This payment is no longer pending. Review your subscription status before trying again.';
        header('Location: subscription.php', true, 303);
        exit;
    }
    $reference = trim((string)($payment['paystack_reference'] ?? ''));
    $authorizationUrl = trim((string)($payment['paystack_authorization_url'] ?? ''));
    if ($reference === '' || strlen($reference) > 100
        || ($authorizationUrl !== '' && !preg_match('~^https://checkout\.paystack\.com/~i', $authorizationUrl))) {
        $_SESSION['subscription_error'] = 'This checkout is still being prepared. Do not create another payment; check back shortly.';
        header('Location: subscription.php', true, 303);
        exit;
    }

    try {
        $verified = paystack_client_verify($reference);
        $providerStatus = strtolower(trim((string)($verified['status'] ?? '')));
        if ($providerStatus === 'success') {
            paystack_apply_verified_subscription_payment($conn, $reference, $verified, null, 'resume');
            header('Location: subscription_receipt.php?payment_id=' . (int)$payment['id'], true, 303);
            exit;
        }
        if (in_array($providerStatus, ['failed', 'abandoned', 'cancelled'], true)) {
            $localStatus = $providerStatus === 'failed' ? 'failed' : 'cancelled';
            $stmt = $conn->prepare("UPDATE subscription_payments SET status=?, callback_received_at=NOW()
                WHERE id=? AND user_id=? AND payment_method='paystack' AND status='pending'");
            $stmt->bind_param('sii', $localStatus, $paymentId, $userId);
            $stmt->execute();
            $stmt->close();
            $_SESSION['subscription_error'] = $localStatus === 'failed'
                ? 'Paystack confirmed this payment did not complete. You may start a new checkout.'
                : 'This checkout was cancelled. No subscription was activated; you may try again when ready.';
            header('Location: subscription.php', true, 303);
            exit;
        }
    } catch (Throwable $verificationError) {
        // Keep the existing reference pending if Paystack is delayed/unavailable.
        // Do not create a second attempt or expose the provider response.
        error_log('VAYUMA subscription checkout resume verification deferred.');
        $_SESSION['subscription_error'] = 'Payment is still being verified. Do not pay again; check your subscription status shortly.';
        header('Location: subscription.php', true, 303);
        exit;
    }

    // Pending/unknown provider states are not terminal. Continue only the same
    // hosted transaction and reference; never initialize a duplicate charge.
    if (!vayuma_payment_processing_enabled() || $authorizationUrl === '') {
        $_SESSION['subscription_error'] = !vayuma_payment_processing_enabled()
            ? 'Payment is still pending and new checkouts are paused. Do not pay again; check your status shortly.'
            : 'Payment is still pending, but Paystack has not returned a checkout link. Do not pay again; check your status shortly.';
        header('Location: subscription.php', true, 303);
        exit;
    }
    header('Location: ' . $authorizationUrl, true, 303);
    exit;
} catch (Throwable $error) {
    error_log('VAYUMA subscription checkout resume unavailable.');
    $_SESSION['subscription_error'] = 'We could not resume this checkout. Check your subscription status before trying again.';
    header('Location: subscription.php', true, 303);
    exit;
}
