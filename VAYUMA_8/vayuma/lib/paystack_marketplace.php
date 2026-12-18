<?php
/**
 * Marketplace Paystack split payments. This library is protected by the global
 * payment gate at every public entry point; do not activate before sandbox
 * refunds, webhook reconciliation, and seller subaccount checks are reviewed.
 */
require_once __DIR__ . '/paystack_client.php';

/** Convert a decimal KES amount to the provider's minor-unit integer safely. */
function vayuma_paystack_minor_units($amount): int
{
    $value = trim((string)$amount);
    if (!preg_match('/^(?:0|[1-9][0-9]*)(?:\.([0-9]{1,2}))?$/', $value)) {
        throw new InvalidArgumentException('Payment amount must be a positive decimal with at most two places.');
    }
    [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
    $minor = ((int)$whole * 100) + (int)str_pad($fraction, 2, '0');
    if ($minor < 1 || $minor > 1000000000000) {
        throw new InvalidArgumentException('Payment amount is outside the supported range.');
    }
    return $minor;
}

/** Integer-rounded split in basis points; defaults to VAYUMA's selected 2%. */
function vayuma_paystack_marketplace_split(int $grossMinor, int $feeBps = 200): array
{
    if ($grossMinor < 1 || $feeBps < 0 || $feeBps > 3000) {
        throw new InvalidArgumentException('Invalid payment split.');
    }
    $feeMinor = intdiv(($grossMinor * $feeBps) + 5000, 10000);
    if ($feeMinor >= $grossMinor) {
        throw new InvalidArgumentException('Platform fee must be less than the order total.');
    }
    return [
        'gross_minor' => $grossMinor,
        'platform_fee_minor' => $feeMinor,
        'seller_minor' => $grossMinor - $feeMinor,
    ];
}

function vayuma_mp_paystack_start(mysqli $conn, int $buyerId, int $orderId, string $email, string $batchToken = ''): array
{
    if ($buyerId < 1 || $orderId < 1 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
        throw new InvalidArgumentException('Enter a valid receipt email and order.');
    }
    $config = paystack_config();
    $callback = (string)($config['marketplace_callback_url'] ?? '');
    if ($callback === '' || !preg_match('~^https://~i', $callback)) {
        throw new RuntimeException('Marketplace payment callback URL is not configured as HTTPS.');
    }
    if ($batchToken !== '') {
        if (!preg_match('/^[a-f0-9]{32}$/', $batchToken)) throw new InvalidArgumentException('Invalid checkout batch.');
        $callback .= (str_contains($callback, '?') ? '&' : '?') . 'batch=' . rawurlencode($batchToken);
    }

    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare(
            'SELECT o.id, o.order_code, o.buyer_id, o.seller_id, o.total_amount, o.status,
                    o.payment_status, sp.paystack_subaccount_code, sp.paystack_subaccount_status
             FROM mp_orders o
             INNER JOIN mp_seller_profiles sp ON sp.user_id=o.seller_id
             WHERE o.id=? AND o.buyer_id=? LIMIT 1 FOR UPDATE'
        );
        if (!$stmt) throw new RuntimeException('Order payment is unavailable.');
        $stmt->bind_param('ii', $orderId, $buyerId);
        $stmt->execute();
        $order = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$order) throw new DomainException('Order not found for this account.');
        if ((string)$order['status'] !== 'pending') throw new DomainException('Only a new order can be paid at placement.');
        if (!in_array((string)$order['payment_status'], ['unpaid', 'payment_failed'], true)) {
            throw new DomainException('This order already has a payment in progress or a completed payment.');
        }
        $subaccount = trim((string)($order['paystack_subaccount_code'] ?? ''));
        if ($subaccount === '' || ($order['paystack_subaccount_status'] ?? '') !== 'verified') {
            throw new DomainException('This seller is not enabled for online payments yet. Choose another order or contact support.');
        }
        $grossMinor = vayuma_paystack_minor_units($order['total_amount']);
        $feeBps = (int)(getenv('PAYSTACK_MARKETPLACE_FEE_BPS') !== false
            ? getenv('PAYSTACK_MARKETPLACE_FEE_BPS') : 200);
        if ($feeBps !== 200) {
            // The approved commercial setting is 2%; fail closed if runtime differs.
            throw new RuntimeException('Marketplace fee configuration does not match the approved 2% setting.');
        }
        $split = vayuma_paystack_marketplace_split($grossMinor, $feeBps);
        $reference = 'VYMP-' . strtoupper(bin2hex(random_bytes(16)));
        $gross = $grossMinor / 100;
        $fee = $split['platform_fee_minor'] / 100;
        $sellerAmount = $split['seller_minor'] / 100;
        $currency = strtoupper((string)($config['currency'] ?? 'KES'));
        $status = 'pending';
        $stmt = $conn->prepare(
            'INSERT INTO mp_paystack_payments
             (order_id, buyer_id, seller_id, reference, currency, gross_amount,
              platform_fee, seller_amount, subaccount_code, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        if (!$stmt) throw new RuntimeException('Payment record is unavailable.');
        $stmt->bind_param('iiissdddss', $orderId, $buyerId, $order['seller_id'], $reference, $currency, $gross, $fee, $sellerAmount, $subaccount, $status);
        $stmt->execute();
        $paymentId = (int)$stmt->insert_id;
        $stmt->close();
        $stmt = $conn->prepare("UPDATE mp_orders SET payment_status='pending', payment_method='paystack' WHERE id=? AND buyer_id=? AND payment_status='unpaid'");
        $stmt->bind_param('ii', $orderId, $buyerId);
        $stmt->execute();
        if ($stmt->affected_rows !== 1) throw new RuntimeException('Order status changed while payment was starting.');
        $stmt->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    try {
        $initialized = paystack_client_initialize([
            'email' => $email,
            'amount' => $gross,
            'currency' => $currency,
            'reference' => $reference,
            'callback_url' => $callback,
            'subaccount' => $subaccount,
            'transaction_charge' => $split['platform_fee_minor'],
            'channels' => $config['checkout_channels'], // Require Paystack mobile money; configured merchant-enabled methods can also appear.
            'metadata' => [
                'purpose' => 'vayuma_market_order',
                'order_id' => $orderId,
                'order_code' => (string)$order['order_code'],
                'payment_id' => $paymentId,
                'buyer_id' => $buyerId,
                'seller_id' => (int)$order['seller_id'],
                'domain' => 'marketplace',
            ],
        ]);
        $authUrl = (string)($initialized['authorization_url'] ?? '');
        if (!preg_match('~^https://checkout\.paystack\.com/~i', $authUrl)) {
            throw new RuntimeException('Paystack did not return a safe hosted checkout URL.');
        }
        $stmt = $conn->prepare('UPDATE mp_paystack_payments SET authorization_url=? WHERE id=? AND reference=? AND status=\'pending\'');
        $stmt->bind_param('sis', $authUrl, $paymentId, $reference);
        $stmt->execute();
        $stmt->close();
        return ['payment_id' => $paymentId, 'order_id' => $orderId, 'reference' => $reference, 'authorization_url' => $authUrl];
    } catch (Throwable $e) {
        // Initialization alone cannot charge a buyer (the hosted URL is never
        // returned), so mark this attempt failed and leave the order unpaid.
        try {
            $conn->begin_transaction();
            $fail = $conn->prepare("UPDATE mp_paystack_payments SET status='failed', failure_reason='Checkout initialization failed' WHERE id=? AND status='pending'");
            $fail->bind_param('i', $paymentId);
            $fail->execute();
            $fail->close();
            $reset = $conn->prepare("UPDATE mp_orders SET payment_status='unpaid', payment_method='paystack' WHERE id=? AND payment_status='pending' AND status='pending'");
            $reset->bind_param('i', $orderId);
            $reset->execute();
            $reset->close();
            $conn->commit();
        } catch (Throwable $ignored) {
            try { $conn->rollback(); } catch (Throwable $ignoredRollback) {}
        }
        error_log('VAYUMA marketplace Paystack checkout initialization failed.');
        throw new RuntimeException('Payment could not be started. Check the order status before retrying.');
    }
}

function vayuma_mp_paystack_settle(mysqli $conn, string $reference, array $verified): int
{
    if (($verified['status'] ?? '') !== 'success' || !hash_equals($reference, (string)($verified['reference'] ?? ''))) {
        throw new RuntimeException('Paystack did not verify this payment as successful.');
    }
    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare('SELECT * FROM mp_paystack_payments WHERE reference=? LIMIT 1 FOR UPDATE');
        $stmt->bind_param('s', $reference);
        $stmt->execute();
        $payment = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$payment) throw new RuntimeException('No local marketplace payment matches this reference.');
        if ((int)($verified['amount'] ?? 0) !== vayuma_paystack_minor_units($payment['gross_amount'])
            || strtoupper((string)($verified['currency'] ?? '')) !== strtoupper((string)$payment['currency'])) {
            throw new RuntimeException('Verified payment amount or currency does not match the stored order.');
        }
        $metadata = is_array($verified['metadata'] ?? null) ? $verified['metadata'] : [];
        if (isset($metadata['order_id']) && (int)$metadata['order_id'] !== (int)$payment['order_id']) {
            throw new RuntimeException('Verified payment metadata does not match the order.');
        }
        if ((string)$payment['status'] === 'paid' || (string)$payment['status'] === 'refunded') {
            $conn->commit();
            return (int)$payment['order_id'];
        }
        if ((string)$payment['status'] !== 'pending') throw new RuntimeException('This payment attempt is not pending.');
        $transactionId = (int)($verified['id'] ?? 0);
        if ($transactionId < 1) throw new RuntimeException('Verified transaction ID is missing.');
        $channel = substr((string)($verified['channel'] ?? ''), 0, 40);
        $safePayload = json_encode([
            'id' => $transactionId,
            'reference' => $reference,
            'status' => 'success',
            'amount' => (int)$verified['amount'],
            'currency' => strtoupper((string)$verified['currency']),
            'channel' => $channel,
            'paid_at' => (string)($verified['paid_at'] ?? ''),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $paymentId = (int)$payment['id'];
        $stmt = $conn->prepare("UPDATE mp_paystack_payments SET status='paid', transaction_id=?, channel=?, safe_payload=? WHERE id=? AND status='pending'");
        $stmt->bind_param('issi', $transactionId, $channel, $safePayload, $paymentId);
        $stmt->execute();
        if ($stmt->affected_rows !== 1) throw new RuntimeException('Payment changed during verification.');
        $stmt->close();
        $orderId = (int)$payment['order_id'];
        $stmt = $conn->prepare('SELECT status FROM mp_orders WHERE id=? LIMIT 1 FOR UPDATE');
        $stmt->bind_param('i', $orderId);
        $stmt->execute();
        $order = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$order) throw new RuntimeException('Marketplace order disappeared during payment verification.');
        $nextPaymentState = in_array((string)$order['status'], ['declined', 'cancelled'], true) ? 'refund_pending' : 'paid';
        $stmt = $conn->prepare('UPDATE mp_orders SET payment_status=? WHERE id=? AND payment_method=\'paystack\'');
        $stmt->bind_param('si', $nextPaymentState, $orderId);
        $stmt->execute();
        $stmt->close();
        $conn->commit();
        if ($nextPaymentState === 'refund_pending') {
            vayuma_mp_paystack_request_refund($conn, $orderId, 'Order was cancelled before payment completed.');
        }
        return $orderId;
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

/**
 * Request one full refund after a paid order is declined/cancelled.
 * The DB is moved to refund_pending before the provider call; ambiguous
 * timeouts are never retried automatically, preventing duplicate refunds.
 */
function vayuma_mp_paystack_request_refund(mysqli $conn, int $orderId, string $reason): void
{
    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare('SELECT id, reference, transaction_id, gross_amount, status, refund_requested_at FROM mp_paystack_payments WHERE order_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE');
        $stmt->bind_param('i', $orderId);
        $stmt->execute();
        $payment = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$payment || (string)$payment['status'] !== 'paid') {
            $conn->commit();
            return;
        }
        $paymentId = (int)$payment['id'];
        $amountMinor = vayuma_paystack_minor_units($payment['gross_amount']);
        $transactionId = (int)($payment['transaction_id'] ?? 0);
        if ($transactionId < 1) throw new RuntimeException('Cannot safely refund without a verified transaction ID.');
        $safeReason = mb_substr(trim($reason), 0, 240);
        $stmt = $conn->prepare("UPDATE mp_paystack_payments SET status='refund_pending', refund_requested_at=NOW(), failure_reason=? WHERE id=? AND status='paid'");
        $stmt->bind_param('si', $safeReason, $paymentId);
        $stmt->execute();
        if ($stmt->affected_rows !== 1) throw new RuntimeException('Refund was already requested.');
        $stmt->close();
        $stmt = $conn->prepare("UPDATE mp_orders SET payment_status='refund_pending' WHERE id=? AND payment_method='paystack' AND payment_status='paid'");
        $stmt->bind_param('i', $orderId);
        $stmt->execute();
        $stmt->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    try {
        $response = paystack_api('/refund', 'POST', [
            'transaction' => $transactionId,
            'amount' => $amountMinor,
            'customer_note' => 'VAYUMA marketplace order refund',
            'merchant_note' => 'Order ' . $orderId . ': ' . $safeReason,
        ]);
        if (($response['status'] ?? false) !== true) {
            throw new RuntimeException('Paystack did not accept the refund request.');
        }
        $refund = is_array($response['data'] ?? null) ? $response['data'] : [];
        $refundId = (string)($refund['id'] ?? '');
        $stmt = $conn->prepare('UPDATE mp_paystack_payments SET refund_reference=NULLIF(?, \'\') WHERE id=? AND status=\'refund_pending\'');
        $stmt->bind_param('si', $refundId, $paymentId);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        // Stay refund_pending. A provider timeout may mean the refund was
        // accepted; manual/provider reconciliation is required before retry.
        error_log('VAYUMA Paystack refund needs reconciliation for order ' . $orderId);
    }
}

function vayuma_mp_paystack_refund_event(mysqli $conn, string $reference, string $eventName): bool
{
    if ($reference === '' || !in_array($eventName, ['refund.processed', 'refund.failed'], true)) return false;
    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare('SELECT id, order_id, status FROM mp_paystack_payments WHERE reference=? OR refund_reference=? LIMIT 1 FOR UPDATE');
        $stmt->bind_param('ss', $reference, $reference);
        $stmt->execute();
        $payment = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$payment) { $conn->rollback(); return false; }
        if ($eventName === 'refund.processed') {
            $stmt = $conn->prepare("UPDATE mp_paystack_payments SET status='refunded', refunded_at=NOW() WHERE id=? AND status='refund_pending'");
            $stmt->bind_param('i', $payment['id']);
            $stmt->execute();
            $stmt->close();
            $stmt = $conn->prepare("UPDATE mp_orders SET payment_status='refunded' WHERE id=? AND payment_method='paystack'");
            $stmt->bind_param('i', $payment['order_id']);
            $stmt->execute();
            $stmt->close();
        }
        // Refund failures deliberately remain pending for reconciliation.
        $conn->commit();
        return true;
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}
