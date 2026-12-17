<?php
/**
 * VAYUMA Marketplace — order engine (VAYUMA_MARKETPLACE_SPEC.md §8).
 *
 * Request-to-Buy flow on top of the existing produce_listings store table:
 *   pending -> accepted -> completed     (stock decremented on ACCEPT)
 *   pending -> declined                  (no stock change)
 *   pending|accepted -> cancelled        (stock restored when it was decremented)
 * Any other transition is rejected (spec §8.3).
 *
 * Stock safety (spec §8.2): the accept path decrements inside one transaction
 * with `UPDATE ... SET quantity = quantity - ? WHERE id = ? AND quantity >= ?`
 * and checks affected_rows so two accepts can never oversell.
 *
 * Money: DECIMAL only (TiDB rule). Prices are snapshotted at order time.
 * Payments are cash on delivery/pickup in the MVP (spec §11 Phase 1);
 * mp_payments exists for the M-Pesa STK Phase 2.
 */

require_once __DIR__ . '/paystack_marketplace.php';

const VAYUMA_MO_MAX_PRICE = 10000000.00;      // sanity ceiling, KES
const VAYUMA_MO_MAX_QTY = 999999.00;

/** Normalise a Kenyan phone to 2547XXXXXXXX / 2541XXXXXXXX (spec §12). */
function vayuma_mo_phone(string $input): ?string
{
    $raw = preg_replace('/[^0-9+]/', '', trim($input));
    if ($raw === '') return null;
    if (str_starts_with($raw, '+254')) $raw = '254' . substr($raw, 4);
    elseif (str_starts_with($raw, '0')) $raw = '254' . substr($raw, 1);
    elseif (!str_starts_with($raw, '254')) $raw = '254' . $raw;
    return preg_match('/^254[71][0-9]{8}$/', $raw) ? $raw : null;
}

/** Order code like VM-8F3K2Q (spec §8.2). */
function vayuma_mo_order_code(mysqli $conn): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    do {
        $code = 'VM-';
        for ($i = 0; $i < 6; $i++) $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        $exists = null;
        $stmt = $conn->prepare('SELECT id FROM mp_orders WHERE order_code = ? LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('s', $code);
            $stmt->execute();
            $exists = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        }
    } while ($exists !== null && $exists !== false);
    return $code;
}

/** In-app notification (spec §15 MVP). Failures never break the action. */
function vayuma_mo_notify(mysqli $conn, int $userId, string $type, string $message, string $link = ''): void
{
    try {
        $stmt = $conn->prepare('INSERT INTO mp_notifications (user_id, type, message, link) VALUES (?,?,?,?)');
        if ($stmt) {
            $stmt->bind_param('isss', $userId, $type, $message, $link);
            $stmt->execute();
            $stmt->close();
        }
    } catch (Throwable $ignored) {
        error_log('VAYUMA mp notification unavailable.');
    }
}

/**
 * Create a pending order (spec §8.2). Returns the order row.
 * Throws DomainException with a user-safe message on validation failure.
 */
function vayuma_mo_create(mysqli $conn, int $listingId, int $buyerId, float $qty, string $fulfilment, string $address, string $note, string $paymentMethod = 'paystack'): array
{
    if ($paymentMethod !== 'paystack') throw new DomainException('Marketplace orders must be paid through Paystack.');
    if ($qty <= 0 || $qty > VAYUMA_MO_MAX_QTY) throw new DomainException('Enter a quantity above zero.');
    if (!in_array($fulfilment, ['pickup', 'delivery'], true)) throw new DomainException('Choose pickup or delivery.');
    if ($fulfilment === 'delivery' && mb_strlen(trim($address)) < 4) throw new DomainException('Add a delivery address.');
    if (mb_strlen($note) > 300) throw new DomainException('Keep the note under 300 characters.');
    if (!$conn->begin_transaction()) throw new RuntimeException('Order unavailable');
    try {
        $stmt = $conn->prepare("SELECT pl.id, pl.farmer_id, pl.produce_name, pl.price_per_unit, pl.quantity, pl.unit, pl.status, COALESCE(mm.min_order_qty, 1) AS min_order_qty
            FROM produce_listings pl LEFT JOIN mp_listing_meta mm ON mm.listing_id = pl.id
            WHERE pl.id = ? LIMIT 1 FOR UPDATE");
        if (!$stmt) throw new RuntimeException('Order lookup unavailable');
        $stmt->bind_param('i', $listingId);
        if (!$stmt->execute()) throw new RuntimeException('Order lookup unavailable');
        $listing = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$listing || (string)$listing['status'] !== 'available') throw new DomainException('This listing is no longer available.');
        $sellerId = (int)$listing['farmer_id'];
        if ($sellerId === $buyerId) throw new DomainException('You cannot order your own listing.');
        $min = max(0.01, (float)$listing['min_order_qty']);
        $avail = (float)$listing['quantity'];
        if ($qty < $min) throw new DomainException('Minimum order is ' . rtrim(rtrim(number_format($min, 2, '.', ''), '0'), '.') . ' ' . $listing['unit'] . '.');
        if ($qty > $avail) throw new DomainException('Only ' . rtrim(rtrim(number_format($avail, 2, '.', ''), '0'), '.') . ' ' . $listing['unit'] . ' available.');
        $price = (float)$listing['price_per_unit'];
        if ($price <= 0 || $price > VAYUMA_MO_MAX_PRICE) throw new DomainException('This listing has an invalid price.');
        $total = round($price * $qty, 2);
        $code = vayuma_mo_order_code($conn);
        $stmt = $conn->prepare('INSERT INTO mp_orders (order_code, listing_id, buyer_id, seller_id, quantity, unit_price, total_amount, unit, fulfilment, delivery_address, buyer_note, payment_method)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
        if (!$stmt) throw new RuntimeException('Order unavailable');
        $ful = $fulfilment; $addr = trim($address); $nt = trim($note); $unit = (string)$listing['unit'];
        $stmt->bind_param('siiidddsssss', $code, $listingId, $buyerId, $sellerId, $qty, $price, $total, $unit, $ful, $addr, $nt, $paymentMethod);
        if (!$stmt->execute()) throw new RuntimeException('Order unavailable');
        $orderId = (int)$conn->insert_id;
        $stmt->close();
        if (!$conn->commit()) throw new RuntimeException('Order commit unavailable');
        vayuma_mo_notify($conn, $sellerId, 'new_order', 'New request ' . $code . ' for ' . $listing['produce_name'] . '.', 'seller_orders.php');
        return ['id' => $orderId, 'order_code' => $code, 'total_amount' => $total, 'status' => 'pending', 'unit_price' => $price];
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        throw $e;
    }
}

/**
 * Status machine (spec §8.3). $action: accept | decline | complete | cancel.
 * Stock decrements on ACCEPT (atomic, oversell-proof) and is restored when an
 * accepted order is later cancelled.
 */
function vayuma_mo_transition(mysqli $conn, int $orderId, int $actorId, string $action): array
{
    $allowed = ['accept', 'decline', 'complete', 'cancel'];
    if (!in_array($action, $allowed, true)) throw new DomainException('Unknown action.');
    if (!$conn->begin_transaction()) throw new RuntimeException('Order unavailable');
    try {
        $stmt = $conn->prepare('SELECT * FROM mp_orders WHERE id = ? LIMIT 1 FOR UPDATE');
        if (!$stmt) throw new RuntimeException('Order lookup unavailable');
        $stmt->bind_param('i', $orderId);
        if (!$stmt->execute()) throw new RuntimeException('Order lookup unavailable');
        $order = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$order) throw new DomainException('Order not found.');
        $isSeller = (int)$order['seller_id'] === $actorId;
        $isBuyer = (int)$order['buyer_id'] === $actorId;
        $status = (string)$order['status'];
        // Role + transition matrix (spec §8.3): reject anything else.
        $next = null;
        if ($action === 'accept' && $isSeller && $status === 'pending') {
            if (($order['payment_method'] ?? 'cash') === 'paystack' && ($order['payment_status'] ?? '') !== 'paid') {
                throw new DomainException('This order can be accepted only after Paystack confirms payment.');
            }
            $next = 'accepted';
        }
        elseif ($action === 'decline' && $isSeller && $status === 'pending') $next = 'declined';
        elseif ($action === 'complete' && $isSeller && $status === 'accepted') $next = 'completed';
        elseif ($action === 'cancel' && ($isSeller || $isBuyer) && ($status === 'pending' || $status === 'accepted')) $next = 'cancelled';
        if ($next === null) throw new DomainException('That change is not allowed.');
        $qty = (float)$order['quantity'];
        $listingId = (int)$order['listing_id'];
        if ($action === 'accept') {
            // Atomic decrement — two concurrent accepts cannot oversell.
            $stmt = $conn->prepare('UPDATE produce_listings SET quantity = quantity - ? WHERE id = ? AND quantity >= ?');
            if (!$stmt) throw new RuntimeException('Stock update unavailable');
            $stmt->bind_param('did', $qty, $listingId, $qty);
            if (!$stmt->execute()) throw new RuntimeException('Stock update unavailable');
            $moved = $stmt->affected_rows;
            $stmt->close();
            if ($moved !== 1) throw new DomainException('Stock just changed — not enough left for this order.');
            $stmt = $conn->prepare("UPDATE produce_listings SET status = 'sold' WHERE id = ? AND quantity <= 0");
            if ($stmt) { $stmt->bind_param('i', $listingId); $stmt->execute(); $stmt->close(); }
        }
        if ($action === 'cancel' && $status === 'accepted') {
            // Restore stock that the accept decremented (spec §8.2).
            $stmt = $conn->prepare('UPDATE produce_listings SET quantity = quantity + ?, status = IF(status = \'sold\', \'available\', status) WHERE id = ?');
            if (!$stmt) throw new RuntimeException('Stock restore unavailable');
            $stmt->bind_param('di', $qty, $listingId);
            if (!$stmt->execute()) throw new RuntimeException('Stock restore unavailable');
            $stmt->close();
        }
        $stmt = $conn->prepare('UPDATE mp_orders SET status = ? WHERE id = ?');
        if (!$stmt) throw new RuntimeException('Order update unavailable');
        $stmt->bind_param('si', $next, $orderId);
        if (!$stmt->execute()) throw new RuntimeException('Order update unavailable');
        $stmt->close();
        $refundRequired = in_array($action, ['decline', 'cancel'], true)
            && ($order['payment_method'] ?? '') === 'paystack'
            && ($order['payment_status'] ?? '') === 'paid';
        if ($refundRequired) {
            $stmt = $conn->prepare("UPDATE mp_orders SET payment_status='refund_pending' WHERE id=? AND payment_method='paystack' AND payment_status='paid'");
            if (!$stmt) throw new RuntimeException('Refund state unavailable');
            $stmt->bind_param('i', $orderId);
            if (!$stmt->execute()) throw new RuntimeException('Refund state unavailable');
            $stmt->close();
        }
        if (!$conn->commit()) throw new RuntimeException('Order commit unavailable');
        if ($refundRequired) {
            try {
                vayuma_mp_paystack_request_refund($conn, $orderId, 'Marketplace order ' . $next . '.');
            } catch (Throwable $refundError) {
                error_log('VAYUMA marketplace refund needs reconciliation for order ' . $orderId);
            }
        }
        $other = $isSeller ? (int)$order['buyer_id'] : (int)$order['seller_id'];
        $labels = ['accepted' => 'accepted', 'declined' => 'declined', 'completed' => 'marked complete', 'cancelled' => 'cancelled'];
        vayuma_mo_notify($conn, $other, 'order_' . $next, 'Order ' . $order['order_code'] . ' was ' . ($labels[$next] ?? $next) . '.', 'marketplace_orders.php');
        return ['id' => $orderId, 'order_code' => $order['order_code'], 'status' => $next, 'payment_status' => $refundRequired ? 'refund_pending' : (string)($order['payment_status'] ?? 'unpaid')];
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        throw $e;
    }
}

/**
 * Server-rendered store notification panel (mp_notifications, spec §15).
 * Self-contained inline styles so it works on both the Kilimall store pages
 * and the classic farmer dashboard surfaces.
 */
function vayuma_mo_notifications_html(mysqli $conn, int $userId, bool $sw = false): string
{
    $rows = [];
    try {
        $stmt = $conn->prepare('SELECT id, type, message, link, is_read, created_at FROM mp_notifications WHERE user_id = ? ORDER BY id DESC LIMIT 12');
        if (!$stmt) return '';
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($res && ($r = $res->fetch_assoc())) $rows[] = $r;
        $stmt->close();
    } catch (Throwable $e) {
        return '';
    }
    $unread = 0;
    foreach ($rows as $r) { if (!(int)$r['is_read']) $unread++; }
    $h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $html = '<section style="margin:0 0 24px" aria-label="Store notifications">'
        . '<div class="va-profile-label" style="margin-bottom:8px">' . ($sw ? 'ARIFA ZA SOKO' : 'STORE NOTIFICATIONS')
        . ($unread > 0 ? ' &middot; ' . $unread . ($sw ? ' mpya' : ' new') : '') . '</div>';
    if (!$rows) {
        $html .= '<p class="muted">' . ($sw ? 'Bado hakuna arifa za Soko.' : 'No store notifications yet.') . '</p></section>';
        return $html;
    }
    foreach ($rows as $r) {
        $bg = (int)$r['is_read'] ? 'background:var(--va-surface, #fff);' : 'background:#eefbf3;';
        $html .= '<div style="display:flex;justify-content:space-between;gap:12px;align-items:baseline;' . $bg . 'border:1px solid var(--va-border, #e5e7eb);border-radius:10px;padding:10px 12px;margin-bottom:6px">'
            . '<strong style="font-size:13px;font-weight:600">' . $h($r['message']) . '</strong>'
            . '<small style="white-space:nowrap;opacity:.7">' . $h((string)$r['created_at']) . '</small></div>';
    }
    $html .= '<form method="post" style="margin-top:8px">';
    if (function_exists('vayuma_csrf_field')) { $html .= vayuma_csrf_field(); }
    $html .= '<input type="hidden" name="mkt_mark_notifications" value="1">'
        . '<button type="submit" class="va-profile-btn" style="width:auto;padding:8px 16px;font-size:13px">'
        . ($sw ? 'Weka zote kusomeka' : 'Mark all read') . '</button></form></section>';
    return $html;
}

/** Mark every store notification read for a user (spec §15). */
function vayuma_mo_mark_notifications_read(mysqli $conn, int $userId): void
{
    try {
        $stmt = $conn->prepare('UPDATE mp_notifications SET is_read = 1 WHERE user_id = ?');
        if (!$stmt) return;
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) { /* notification table optional until setup runs */ }
}
