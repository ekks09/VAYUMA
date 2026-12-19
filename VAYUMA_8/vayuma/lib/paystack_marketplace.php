<?php
/**
 * Marketplace Paystack split payments. This library is protected by the global
 * payment gate at every public entry point; do not activate before sandbox
 * refunds, webhook reconciliation, and seller subaccount checks are reviewed.
 */
require_once __DIR__ . '/paystack_client.php';
require_once __DIR__ . '/../includes/payment_gate.php';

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

/** Integer-rounded split in basis points; defaults to VAYUMA's selected 2% (the fee is an explicit per-environment setting). */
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
    $config = paystack_client_config();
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
            'SELECT o.id, o.order_code, o.listing_id, o.quantity, o.unit_price,
                    o.buyer_id, o.seller_id, o.total_amount, o.status,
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
        $listingId = (int)$order['listing_id'];
        if ((string)$order['payment_status'] === 'pending') {
            $pendingStmt = $conn->prepare("SELECT reference, authorization_url, status FROM mp_paystack_payments WHERE order_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE");
            if (!$pendingStmt) throw new RuntimeException('Payment status is unavailable.');
            $pendingStmt->bind_param('i', $orderId);
            $pendingStmt->execute();
            $pending = $pendingStmt->get_result()->fetch_assoc();
            $pendingStmt->close();
            if ($pending && (string)$pending['status'] === 'pending'
                && preg_match('~^https://checkout\.paystack\.com/~i', (string)($pending['authorization_url'] ?? ''))) {
                $conn->commit();
                return ['payment_id' => 0, 'order_id' => $orderId, 'reference' => (string)$pending['reference'], 'authorization_url' => (string)$pending['authorization_url']];
            }
            throw new DomainException('A payment is still being prepared. Check the order status before trying again.');
        }
        $listingStmt = $conn->prepare('SELECT id, status, quantity, price_per_unit FROM produce_listings WHERE id=? LIMIT 1 FOR UPDATE');
        if (!$listingStmt) throw new RuntimeException('Current listing price is unavailable.');
        $listingStmt->bind_param('i', $listingId);
        $listingStmt->execute();
        $currentListing = $listingStmt->get_result()->fetch_assoc();
        $listingStmt->close();
        if (!$currentListing || (string)$currentListing['status'] !== 'available') {
            throw new DomainException('This listing is no longer available. Review your cart before paying.');
        }
        if ((float)$currentListing['quantity'] < (float)$order['quantity']) {
            throw new DomainException('There is not enough stock for this quantity. Review your cart before paying.');
        }
        if (vayuma_paystack_minor_units($currentListing['price_per_unit']) !== vayuma_paystack_minor_units($order['unit_price'])) {
            throw new DomainException('The seller changed this price. Review the updated price and place a new order before paying.');
        }
        if (!in_array((string)$order['payment_status'], ['unpaid', 'payment_failed'], true)) {
            throw new DomainException('This order already has a payment in progress or a completed payment.');
        }
        $subaccount = trim((string)($order['paystack_subaccount_code'] ?? ''));
        if ($subaccount === '' || ($order['paystack_subaccount_status'] ?? '') !== 'verified') {
            throw new DomainException('This seller is not enabled for online payments yet. Choose another order or contact support.');
        }
        $grossMinor = vayuma_paystack_minor_units($order['total_amount']);
        // Explicit per-environment commercial setting (staging 200 = 2%,
        // production 299 = 2.99%) validated by the shared helper; missing or
        // malformed values fail closed here as well as at the gate.
        $feeBps = vayuma_marketplace_fee_bps();
        if ($feeBps === null) {
            throw new RuntimeException('Marketplace fee configuration is missing or invalid.');
        }
        $split = vayuma_paystack_marketplace_split($grossMinor, $feeBps);
        // Reserve inventory atomically before creating a provider checkout. The
        // order row and listing row are locked in this transaction, so another
        // checkout cannot consume the same units while the buyer is redirected.
        $reservedQuantity = (string)$order['quantity'];
        $reserveStmt = $conn->prepare("UPDATE produce_listings SET quantity=quantity-? WHERE id=? AND status='available' AND quantity>=?");
        if (!$reserveStmt) throw new RuntimeException('Order stock could not be reserved.');
        $reserveStmt->bind_param('sis', $reservedQuantity, $listingId, $reservedQuantity);
        $reserveStmt->execute();
        if ($reserveStmt->affected_rows !== 1) {
            $reserveStmt->close();
            throw new DomainException('Stock just changed. Review the available quantity before paying.');
        }
        $reserveStmt->close();
        $reference = 'VYMP-' . strtoupper(bin2hex(random_bytes(16)));
        $gross = number_format($grossMinor / 100, 2, '.', '');
        $fee = number_format($split['platform_fee_minor'] / 100, 2, '.', '');
        $sellerAmount = number_format($split['seller_minor'] / 100, 2, '.', '');
        $currency = strtoupper((string)($config['currency'] ?? 'KES'));
        $status = 'pending';
        $stmt = $conn->prepare(
            'INSERT INTO mp_paystack_payments
             (order_id, buyer_id, seller_id, reference, currency, customer_email, gross_amount,
              platform_fee, seller_amount, subaccount_code, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        if (!$stmt) throw new RuntimeException('Payment record is unavailable.');
        $stmt->bind_param('iiisssdddss', $orderId, $buyerId, $order['seller_id'], $reference, $currency, $email, $gross, $fee, $sellerAmount, $subaccount, $status);
        $stmt->execute();
        $paymentId = (int)$stmt->insert_id;
        $stmt->close();
        $stmt = $conn->prepare("UPDATE mp_orders SET payment_status='pending', payment_method='paystack', stock_reserved=1 WHERE id=? AND buyer_id=? AND payment_status='unpaid'");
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
            'channels' => $config['checkout_channels'], // Only merchant-confirmed hosted-checkout methods are sent.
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
            vayuma_mp_paystack_fail($conn, $reference, 'Checkout initialization failed');
        } catch (Throwable $ignored) {
            try { $conn->rollback(); } catch (Throwable $ignoredRollback) {}
        }
        error_log('VAYUMA marketplace Paystack checkout initialization failed.');
        throw new RuntimeException('Payment could not be started. Check the order status before retrying.');
    }
}

/** Mark a provider-confirmed terminal failure and release only this checkout's reservation. */
function vayuma_mp_paystack_fail(mysqli $conn, string $reference, string $reason = 'Provider verified payment was not completed'): bool
{
    if ($reference === '' || strlen($reference) > 100) throw new InvalidArgumentException('Payment reference is invalid.');
    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare('SELECT id, order_id, status FROM mp_paystack_payments WHERE reference=? LIMIT 1 FOR UPDATE');
        if (!$stmt) throw new RuntimeException('Payment status is unavailable.');
        $stmt->bind_param('s', $reference);
        $stmt->execute();
        $payment = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$payment) throw new RuntimeException('No local marketplace payment matches this reference.');
        if ((string)$payment['status'] !== 'pending') {
            $conn->commit();
            return false;
        }
        $orderId = (int)$payment['order_id'];
        $stmt = $conn->prepare('SELECT listing_id, quantity, stock_reserved, payment_status FROM mp_orders WHERE id=? LIMIT 1 FOR UPDATE');
        if (!$stmt) throw new RuntimeException('Order status is unavailable.');
        $stmt->bind_param('i', $orderId);
        $stmt->execute();
        $order = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$order) throw new RuntimeException('Marketplace order is missing.');
        $stmt = $conn->prepare("UPDATE mp_paystack_payments SET status='failed', failure_reason=? WHERE id=? AND status='pending'");
        if (!$stmt) throw new RuntimeException('Payment status could not be updated.');
        $safeReason = mb_substr(trim($reason), 0, 240);
        $paymentId = (int)$payment['id'];
        $stmt->bind_param('si', $safeReason, $paymentId);
        $stmt->execute();
        if ($stmt->affected_rows !== 1) throw new RuntimeException('Payment changed while recording failure.');
        $stmt->close();
        if ((int)($order['stock_reserved'] ?? 0) === 1) {
            $quantity = (string)$order['quantity'];
            $listingId = (int)$order['listing_id'];
            $stock = $conn->prepare("UPDATE produce_listings SET quantity=quantity+?, status=IF(status='sold','available',status) WHERE id=?");
            if (!$stock) throw new RuntimeException('Reserved stock could not be released.');
            $stock->bind_param('si', $quantity, $listingId);
            if (!$stock->execute() || $stock->affected_rows !== 1) throw new RuntimeException('Reserved stock could not be released.');
            $stock->close();
        }
        $stmt = $conn->prepare("UPDATE mp_orders SET payment_status='unpaid', stock_reserved=0 WHERE id=? AND payment_status='pending'");
        if (!$stmt) throw new RuntimeException('Order payment state could not be updated.');
        $stmt->bind_param('i', $orderId);
        if (!$stmt->execute()) throw new RuntimeException('Order payment state could not be updated.');
        $stmt->close();
        $conn->commit();
        return true;
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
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
        $expectedMetadata = [
            'order_id' => (int)$payment['order_id'],
            'payment_id' => (int)$payment['id'],
            'buyer_id' => (int)$payment['buyer_id'],
            'seller_id' => (int)$payment['seller_id'],
            'domain' => 'marketplace',
        ];
        foreach ($expectedMetadata as $key => $expectedValue) {
            if (!array_key_exists($key, $metadata) || (string)$metadata[$key] !== (string)$expectedValue) {
                throw new RuntimeException('Verified payment metadata does not match the order.');
            }
        }
        $verifiedCustomer = is_array($verified['customer'] ?? null) ? $verified['customer'] : [];
        $verifiedEmail = strtolower(trim((string)($verifiedCustomer['email'] ?? '')));
        $expectedEmail = strtolower(trim((string)($payment['customer_email'] ?? '')));
        if ($expectedEmail !== '' && ($verifiedEmail === '' || !hash_equals($expectedEmail, $verifiedEmail))) {
            throw new RuntimeException('Verified payment customer does not match this checkout.');
        }
        if (in_array((string)$payment['status'], ['paid', 'refund_pending', 'refunded'], true)) {
            $orderId = (int)$payment['order_id'];
            $retryRefundClaim = (string)$payment['status'] === 'refund_pending'
                && empty($payment['refund_requested_at']);
            $conn->commit();
            // A verified charge may have committed just before the process
            // stopped. An unclaimed refund-pending row can safely be claimed
            // once; claimed requests are never retried automatically.
            if ($retryRefundClaim) {
                vayuma_mp_paystack_request_refund($conn, $orderId, 'The order could not be fulfilled after payment verification.');
            }
            return $orderId;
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
        $stmt = $conn->prepare('SELECT status, listing_id, quantity, stock_reserved FROM mp_orders WHERE id=? LIMIT 1 FOR UPDATE');
        $stmt->bind_param('i', $orderId);
        $stmt->execute();
        $order = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$order) throw new RuntimeException('Marketplace order disappeared during payment verification.');
        $nextPaymentState = 'refund_pending';
        $reserveStock = false;
        if ((string)$order['status'] === 'pending') {
            $listingId = (int)$order['listing_id'];
            $quantity = (string)$order['quantity'];
            $reserveStock = (int)($order['stock_reserved'] ?? 0) === 1;
            if (!$reserveStock) {
                // Compatibility for pre-reservation pending checkouts. Current
                // checkouts hold inventory before Paystack is contacted.
                $stockStmt = $conn->prepare("UPDATE produce_listings SET quantity=quantity-? WHERE id=? AND status='available' AND quantity>=?");
                if (!$stockStmt) throw new RuntimeException('Order stock could not be reserved.');
                $stockStmt->bind_param('sis', $quantity, $listingId, $quantity);
                $stockStmt->execute();
                $reserveStock = $stockStmt->affected_rows === 1;
                $stockStmt->close();
            }
            if ($reserveStock) {
                $soldStmt = $conn->prepare("UPDATE produce_listings SET status='sold' WHERE id=? AND quantity<=0");
                if ($soldStmt) { $soldStmt->bind_param('i', $listingId); $soldStmt->execute(); $soldStmt->close(); }
                $nextPaymentState = 'paid';
            } else {
                // The charge is real but the last available stock was taken
                // while the hosted payment was in progress. Do not fulfill it.
                $cancelStmt = $conn->prepare("UPDATE mp_orders SET status='cancelled' WHERE id=? AND status='pending'");
                $cancelStmt->bind_param('i', $orderId);
                $cancelStmt->execute();
                $cancelStmt->close();
            }
        }
        if ($nextPaymentState === 'refund_pending') {
            $refundStateStmt = $conn->prepare("UPDATE mp_paystack_payments SET status='refund_pending' WHERE id=? AND status='paid'");
            if (!$refundStateStmt) throw new RuntimeException('Refund status could not be recorded.');
            $refundStateStmt->bind_param('i', $paymentId);
            if (!$refundStateStmt->execute()) throw new RuntimeException('Refund status could not be recorded.');
            $refundStateStmt->close();
        }
        $orderStmt = $conn->prepare("UPDATE mp_orders SET payment_status=?, stock_reserved=? WHERE id=? AND payment_method='paystack'");
        $reservedFlag = $reserveStock ? 1 : 0;
        $orderStmt->bind_param('sii', $nextPaymentState, $reservedFlag, $orderId);
        $orderStmt->execute();
        $orderStmt->close();
        $conn->commit();
        if ($nextPaymentState === 'refund_pending') {
            vayuma_mp_paystack_request_refund($conn, $orderId, 'The order could not be fulfilled after payment verification.');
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
        if (!$payment || !in_array((string)$payment['status'], ['paid', 'refund_pending'], true)
            || !empty($payment['refund_requested_at'])) {
            $conn->commit();
            return;
        }
        $paymentId = (int)$payment['id'];
        $amountMinor = vayuma_paystack_minor_units($payment['gross_amount']);
        $transactionId = (int)($payment['transaction_id'] ?? 0);
        if ($transactionId < 1) throw new RuntimeException('Cannot safely refund without a verified transaction ID.');
        $safeReason = mb_substr(trim($reason), 0, 240);
        $stmt = $conn->prepare("UPDATE mp_paystack_payments SET status='refund_pending', refund_requested_at=NOW(), failure_reason=? WHERE id=? AND status IN ('paid','refund_pending') AND refund_requested_at IS NULL");
        $stmt->bind_param('si', $safeReason, $paymentId);
        $stmt->execute();
        if ($stmt->affected_rows !== 1) throw new RuntimeException('Refund was already requested.');
        $stmt->close();
        $stmt = $conn->prepare("UPDATE mp_orders SET payment_status='refund_pending' WHERE id=? AND payment_method='paystack' AND payment_status IN ('paid','refund_pending')");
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
