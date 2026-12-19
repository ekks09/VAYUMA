<?php
/**
 * Reconcile old hosted marketplace checkouts (CLI only).
 *
 * A local age limit alone never frees inventory: Paystack is queried first,
 * and only verified success settles the order while terminal failed/abandoned/
 * cancelled states release its exact reservation. Pending/unknown/timeouts keep
 * the reservation and remain retryable by this job. Run every 10 minutes after
 * the additive Paystack marketplace migrations have been applied.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}
require_once __DIR__ . '/../includes/payment_gate.php';
if (!vayuma_payment_configuration_ready()) {
    fwrite(STDERR, "Paystack verification is not configured.\n");
    exit(2);
}
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/paystack_client.php';
require_once __DIR__ . '/../lib/paystack_marketplace.php';

$limit = 100;
foreach ($argv as $arg) {
    if (preg_match('/^--limit=(\d+)$/', $arg, $match)) {
        $limit = max(1, min(500, (int)$match[1]));
    }
}

$checked = 0;
$settled = 0;
$released = 0;
$deferred = 0;
try {
    $stmt = $conn->prepare(
        "SELECT reference FROM mp_paystack_payments
         WHERE status='pending' AND created_at <= DATE_SUB(NOW(), INTERVAL 45 MINUTE)
         ORDER BY created_at ASC LIMIT ?"
    );
    if (!$stmt) throw new RuntimeException('Marketplace payment reconciliation is unavailable.');
    $stmt->bind_param('i', $limit);
    $stmt->execute();
    $result = $stmt->get_result();
    $references = [];
    while ($row = $result->fetch_assoc()) $references[] = (string)$row['reference'];
    $stmt->close();

    foreach ($references as $reference) {
        $checked++;
        try {
            $verified = paystack_client_verify($reference);
            $state = strtolower(trim((string)($verified['status'] ?? '')));
            if ($state === 'success') {
                vayuma_mp_paystack_settle($conn, $reference, $verified);
                $settled++;
            } elseif (in_array($state, ['failed', 'abandoned', 'cancelled'], true)) {
                if (vayuma_mp_paystack_fail($conn, $reference, 'Provider verified checkout expired or failed')) $released++;
            } else {
                // A delayed provider state is not terminal. Do not release stock.
                $deferred++;
            }
        } catch (Throwable $paymentError) {
            // Keep the attempt and reservation intact for the next scheduled run.
            $deferred++;
            error_log('VAYUMA marketplace payment reconciliation deferred.');
        }
    }
    echo date('c'), ' checked=', $checked, ' settled=', $settled,
        ' released=', $released, ' deferred=', $deferred, PHP_EOL;
    exit(0);
} catch (Throwable $error) {
    error_log('VAYUMA marketplace reconciliation job failed.');
    fwrite(STDERR, "Marketplace payment reconciliation failed.\n");
    exit(1);
}
