<?php
require_once __DIR__ . '/includes/payment_gate.php';
vayuma_require_payment_verification();
session_start();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/lib/paystack_client.php';
require_once __DIR__ . '/lib/paystack_subscription_payments.php';
require_once __DIR__ . '/includes/role_routes.php';
require_once __DIR__ . '/includes/payment_navigation.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: login.php');
    exit;
}

$userId = (int)$_SESSION['user_id'];
$profileUrl = vayuma_role_route((string)($_SESSION['role'] ?? ''), 'profile') ?? 'role.php';
$sw = function_exists('vayuma_lang_is_sw') && vayuma_lang_is_sw();
$L = static fn(string $en, string $swText): string => $sw ? $swText : $en;
$reference = trim((string)($_GET['reference'] ?? ''));
$error = '';
if ($reference === '' || strlen($reference) > 100) {
    $error = $L('The payment reference is missing. Check your subscription page for the latest status.', 'Kumbukumbu ya malipo haipo. Kagua hali ya usajili wako.');
} else {
    $stmt = $conn->prepare(
        'SELECT id, status FROM subscription_payments
         WHERE user_id=? AND payment_method=\'paystack\' AND paystack_reference=? LIMIT 1'
    );
    $stmt->bind_param('is', $userId, $reference);
    $stmt->execute();
    $payment = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$payment) {
        http_response_code(404);
        $error = $L('This payment does not belong to your account.', 'Malipo haya hayahusiani na akaunti yako.');
    } elseif ((string)$payment['status'] === 'pending') {
        try {
            $verified = paystack_client_verify($reference);
            $providerStatus = strtolower(trim((string)($verified['status'] ?? '')));
            if ($providerStatus === 'success') {
                paystack_apply_verified_subscription_payment($conn, $reference, $verified, null, 'callback');
            } elseif (in_array($providerStatus, ['failed', 'abandoned', 'cancelled'], true)) {
                $localStatus = $providerStatus === 'failed' ? 'failed' : 'cancelled';
                $stmt = $conn->prepare(
                    'UPDATE subscription_payments SET status=?, callback_received_at=NOW()
                     WHERE id=? AND user_id=? AND paystack_reference=? AND status=\'pending\''
                );
                $paymentId = (int)$payment['id'];
                $stmt->bind_param('siis', $localStatus, $paymentId, $userId, $reference);
                $stmt->execute();
                $stmt->close();
                $error = $localStatus === 'failed'
                    ? $L('Paystack did not complete this payment. You can start a new payment from your subscription page.', 'Paystack haikukamilisha malipo haya. Unaweza kuanzisha malipo mapya kwenye ukurasa wa usajili.')
                    : $L('This payment was cancelled. No subscription was activated; you can try again when ready.', 'Malipo haya yameghairiwa. Hakuna usajili ulioanzishwa; unaweza kujaribu tena ukiwa tayari.');
            } else {
                // Pending/unknown states are not terminal. Keep the payment
                // pending so another checkout cannot overlap a delayed charge.
                $error = $L('Your payment is still being verified. Do not pay again; check your subscription status shortly.', 'Malipo yako bado yanathibitishwa. Usilipe tena; kagua hali ya usajili wako baada ya muda mfupi.');
            }
        } catch (Throwable $e) {
            error_log('VAYUMA Paystack return verification failed.');
            $error = $L('We could not confirm the payment yet. Do not pay again while it is being checked; review your subscription status shortly.', 'Hatukuweza kuthibitisha malipo bado. Usilipe tena wakati tunakagua; angalia hali ya usajili baada ya muda mfupi.');
        }
    } elseif ((string)$payment['status'] === 'failed') {
        $error = $L('Paystack did not complete this payment. You can start a new payment from your subscription page.', 'Paystack haikukamilisha malipo haya. Unaweza kuanzisha malipo mapya kwenye ukurasa wa usajili.');
    } elseif ((string)$payment['status'] !== 'paid') {
        $error = $L('This payment was cancelled. No subscription was activated; you can try again when ready.', 'Malipo haya yameghairiwa. Hakuna usajili ulioanzishwa; unaweza kujaribu tena ukiwa tayari.');
    }

    $stmt = $conn->prepare(
        'SELECT id, status FROM subscription_payments WHERE user_id=? AND payment_method=\'paystack\' AND paystack_reference=? LIMIT 1'
    );
    $stmt->bind_param('is', $userId, $reference);
    $stmt->execute();
    $payment = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($payment && (string)$payment['status'] === 'paid') {
        header('Location: subscription_receipt.php?payment_id=' . (int)$payment['id']);
        exit;
    }
}
?>
<!doctype html>
<html lang="<?= htmlspecialchars($current_language ?? 'en', ENT_QUOTES, 'UTF-8') ?>">
<head><?php require __DIR__ . '/includes/pwa.php'; ?>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
  <title><?= htmlspecialchars($L('Subscription payment status | VAYUMA TRIX', 'Hali ya malipo ya usajili | VAYUMA TRIX'), ENT_QUOTES, 'UTF-8') ?></title>
  <link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
  <link rel="stylesheet" href="frontend/css/components.css">
  <link rel="stylesheet" href="frontend/css/components_addition.css?v=20261130-balance">
  <link rel="stylesheet" href="frontend/css/layout.css">
</head>
<body>
  <?php vayuma_payment_navigation('subscription.php', $L('Back to subscription', 'Rudi kwenye usajili')); ?>
  <main class="va-container" style="max-width:620px;padding-top:4rem"><?php require __DIR__ . '/includes/workspace_back.php'; ?>
    <section class="va-card va-card--p">
      <h1><?= htmlspecialchars($L('Payment status', 'Hali ya malipo'), ENT_QUOTES, 'UTF-8') ?></h1>
      <p><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
      <p><?= htmlspecialchars($L('Do not pay again while a payment is being verified. Check your subscription status below.', 'Usilipe tena wakati malipo yanathibitishwa. Kagua hali ya usajili wako hapa chini.'), ENT_QUOTES, 'UTF-8') ?></p>
      <a class="va-btn va-btn--primary" href="subscription.php"><?= htmlspecialchars($L('View subscription', 'Tazama usajili'), ENT_QUOTES, 'UTF-8') ?></a>
      <a class="va-btn va-btn--outline" href="<?= htmlspecialchars($profileUrl, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($L('Back to your profile', 'Rudi kwenye wasifu wako'), ENT_QUOTES, 'UTF-8') ?></a>
    </section>
  </main>
</body>
</html>
