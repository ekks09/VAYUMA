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

/** Build an authoritative, buyer-safe quote from current listing data. */
function vayuma_mo_quote(mysqli $conn, array $items, int $buyerId, string $fulfilment, string $address = ''): array
{
    if ($buyerId < 1 || count($items) < 1 || count($items) > 20) throw new DomainException('Your cart must contain between 1 and 20 items.');
    if (!in_array($fulfilment, ['pickup', 'delivery'], true)) throw new DomainException('Choose pickup or delivery.');
    if ($fulfilment === 'delivery' && mb_strlen(trim($address)) < 4) throw new DomainException('Add a delivery address.');
    $normalized = [];
    $seen = [];
    $productSubtotalMinor = 0;
    foreach ($items as $raw) {
        if (!is_array($raw)) throw new DomainException('A cart item could not be checked.');
        $listingId = filter_var($raw['listing_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $quantityRaw = trim((string)($raw['quantity'] ?? ''));
        if ($listingId === false || !preg_match('/^(?:0|[1-9][0-9]*)(?:\.[0-9]{1,2})?$/', $quantityRaw)) throw new DomainException('A cart quantity is not valid.');
        if (isset($seen[$listingId])) throw new DomainException('Remove duplicate lines for the same listing and try again.');
        $seen[$listingId] = true;
        $quantityHundredths = (int)round((float)$quantityRaw * 100);
        $quantity = $quantityHundredths / 100;
        if ($quantityHundredths < 1 || $quantity > VAYUMA_MO_MAX_QTY) throw new DomainException('Enter a valid quantity.');
        $stmt = $conn->prepare(
            "SELECT pl.id, pl.farmer_id AS seller_id, pl.produce_name, pl.price_per_unit,
                    pl.quantity AS available_quantity, pl.unit, pl.image, pl.status,
                    COALESCE(mm.min_order_qty, 1) AS min_order_qty,
                    COALESCE(sp.shop_name, u.full_name, 'Seller') AS seller_name,
                    sp.paystack_subaccount_status, sp.paystack_subaccount_code
             FROM produce_listings pl
             LEFT JOIN mp_listing_meta mm ON mm.listing_id=pl.id
             LEFT JOIN mp_seller_profiles sp ON sp.user_id=pl.farmer_id
             LEFT JOIN users u ON u.id=pl.farmer_id
             WHERE pl.id=? LIMIT 1"
        );
        if (!$stmt) throw new RuntimeException('Could not load the current listing.');
        $stmt->bind_param('i', $listingId);
        $stmt->execute();
        $listing = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$listing || $listing['status'] !== 'available' || (int)$listing['seller_id'] === $buyerId) throw new DomainException('A listing in your cart is no longer available.');
        if (($listing['paystack_subaccount_status'] ?? '') !== 'verified' || empty($listing['paystack_subaccount_code'])) throw new DomainException('A seller is not yet ready for online payment.');
        $minimum = (float)$listing['min_order_qty'];
        $available = (float)$listing['available_quantity'];
        if ($quantity < $minimum) throw new DomainException('The quantity is below the seller’s minimum order.');
        if ($quantity > $available) throw new DomainException('There is not enough stock for this quantity.');
        $unitPriceMinor = paystack_amount_minor_units($listing['price_per_unit']);
        if ($unitPriceMinor > (int)round(VAYUMA_MO_MAX_PRICE * 100)) throw new DomainException('This listing has an invalid price.');
        $subtotalMinor = intdiv(($unitPriceMinor * $quantityHundredths) + 50, 100);
        $productSubtotalMinor += $subtotalMinor;
        $normalized[] = [
            'listing_id' => (int)$listing['id'],
            'seller_id' => (int)$listing['seller_id'],
            'seller_name' => (string)$listing['seller_name'],
            'product_name' => (string)$listing['produce_name'],
            'image' => (string)($listing['image'] ?? ''),
            'quantity' => number_format($quantity, 2, '.', ''),
            'available_quantity' => number_format($available, 2, '.', ''),
            'unit' => (string)$listing['unit'],
            'unit_price' => number_format($unitPriceMinor / 100, 2, '.', ''),
            'subtotal' => number_format($subtotalMinor / 100, 2, '.', ''),
            'min_order_qty' => number_format($minimum, 2, '.', ''),
        ];
    }
    // Current listings have no configured delivery tariff, discount, or buyer
    // tax. Delivery is arranged with the seller and is explicitly not charged
    // by VAYUMA at checkout; the configured split commission is seller-side only.
    $deliveryMinor = 0;
    $feesMinor = 0;
    $discountMinor = 0;
    $totalMinor = $productSubtotalMinor + $deliveryMinor + $feesMinor - $discountMinor;
    return [
        'currency' => 'KES',
        'fulfilment' => $fulfilment,
        'items' => $normalized,
        'product_subtotal' => number_format($productSubtotalMinor / 100, 2, '.', ''),
        'delivery' => number_format($deliveryMinor / 100, 2, '.', ''),
        'delivery_note' => $fulfilment === 'delivery' ? 'Delivery is arranged with the seller and is not charged at checkout.' : 'Pickup; no delivery charge.',
        'fees' => number_format($feesMinor / 100, 2, '.', ''),
        'discount' => number_format($discountMinor / 100, 2, '.', ''),
        'total' => number_format($totalMinor / 100, 2, '.', ''),
    ];
}

/**
 * Create a pending order (spec §8.2). Returns the order row.
 * Throws DomainException with a user-safe message on validation failure.
 */
function vayuma_mo_create(mysqli $conn, int $listingId, int $buyerId, float $qty, string $fulfilment, string $address, string $note, string $paymentMethod = 'paystack', string $checkoutToken = '', ?string $expectedUnitPrice = null): array
{
    if ($paymentMethod !== 'paystack') throw new DomainException('Marketplace orders must be paid through Paystack.');
    if ($checkoutToken !== '' && !preg_match('/^[a-f0-9]{32}$/', $checkoutToken)) throw new DomainException('Checkout confirmation expired. Review your prices again.');
    if ($qty <= 0 || $qty > VAYUMA_MO_MAX_QTY || abs(($qty * 100) - round($qty * 100)) > 0.000001) throw new DomainException('Enter a quantity above zero using no more than two decimal places.');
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
        try { $priceMinor = paystack_amount_minor_units($listing['price_per_unit']); }
        catch (Throwable $amountError) { throw new DomainException('This listing has an invalid price.'); }
        if ($priceMinor > (int)round(VAYUMA_MO_MAX_PRICE * 100)) throw new DomainException('This listing has an invalid price.');
        $qtyHundredths = (int)round($qty * 100);
        $totalMinor = intdiv(($priceMinor * $qtyHundredths) + 50, 100);
        $price = number_format($priceMinor / 100, 2, '.', '');
        $qtyDecimal = number_format($qtyHundredths / 100, 2, '.', '');
        $total = number_format($totalMinor / 100, 2, '.', '');
        if ($expectedUnitPrice !== null && paystack_amount_minor_units($expectedUnitPrice) !== $priceMinor) {
            throw new DomainException('The seller changed this price. Review the updated price before placing the order.');
        }
        if ($checkoutToken !== '') {
            $existingStmt = $conn->prepare('SELECT id, order_code, quantity, unit_price, total_amount, status FROM mp_orders WHERE buyer_id=? AND checkout_token=? AND listing_id=? LIMIT 1 FOR UPDATE');
            if (!$existingStmt) throw new RuntimeException('Order confirmation is unavailable.');
            $existingStmt->bind_param('isi', $buyerId, $checkoutToken, $listingId);
            $existingStmt->execute();
            $existingOrder = $existingStmt->get_result()->fetch_assoc();
            $existingStmt->close();
            if ($existingOrder) {
                if (abs(((float)$existingOrder['quantity'] * 100) - $qtyHundredths) > 0.000001
                    || paystack_amount_minor_units($existingOrder['unit_price']) !== $priceMinor) {
                    throw new DomainException('This checkout was already used with different item details. Create a fresh quote.');
                }
                $conn->commit();
                return ['id' => (int)$existingOrder['id'], 'order_code' => (string)$existingOrder['order_code'], 'total_amount' => (string)$existingOrder['total_amount'], 'status' => (string)$existingOrder['status'], 'unit_price' => (string)$existingOrder['unit_price']];
            }
        }
        $code = vayuma_mo_order_code($conn);
        $stmt = $conn->prepare('INSERT INTO mp_orders (order_code, listing_id, buyer_id, seller_id, quantity, unit_price, total_amount, unit, fulfilment, delivery_address, buyer_note, payment_method, checkout_token)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,NULLIF(?, \'\'))');
        if (!$stmt) throw new RuntimeException('Order unavailable');
        $ful = $fulfilment; $addr = trim($address); $nt = trim($note); $unit = (string)$listing['unit'];
        $stmt->bind_param('siiisssssssss', $code, $listingId, $buyerId, $sellerId, $qtyDecimal, $price, $total, $unit, $ful, $addr, $nt, $paymentMethod, $checkoutToken);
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
        $stockReserved = (int)($order['stock_reserved'] ?? 0) === 1;
        $quantityText = number_format($qty, 2, '.', '');
        if ($action === 'accept' && !$stockReserved) {
            // Atomic decrement for legacy/unreserved orders. Newly verified
            // Paystack orders already hold stock and must not decrement twice.
            $stmt = $conn->prepare('UPDATE produce_listings SET quantity=quantity-? WHERE id=? AND quantity>=?');
            if (!$stmt) throw new RuntimeException('Stock update unavailable');
            $stmt->bind_param('sis', $quantityText, $listingId, $quantityText);
            if (!$stmt->execute()) throw new RuntimeException('Stock update unavailable');
            $moved = $stmt->affected_rows;
            $stmt->close();
            if ($moved !== 1) throw new DomainException('Stock just changed — not enough left for this order.');
            $stmt = $conn->prepare("UPDATE produce_listings SET status='sold' WHERE id=? AND quantity<=0");
            if ($stmt) { $stmt->bind_param('i', $listingId); $stmt->execute(); $stmt->close(); }
            $stockReserved = true;
        }
        // Pre-migration accepted orders already had stock deducted but have no
        // stock_reserved marker; restore those by their accepted lifecycle state.
        $restoreReservedStock = $stockReserved || $status === 'accepted';
        if (in_array($action, ['cancel', 'decline'], true) && $restoreReservedStock) {
            $stmt = $conn->prepare("UPDATE produce_listings SET quantity=quantity+?, status=IF(status='sold','available',status) WHERE id=?");
            if (!$stmt) throw new RuntimeException('Stock restore unavailable');
            $stmt->bind_param('si', $quantityText, $listingId);
            if (!$stmt->execute()) throw new RuntimeException('Stock restore unavailable');
            $stmt->close();
            $stockReserved = false;
        }
        $reservedFlag = $stockReserved ? 1 : 0;
        $stmt = $conn->prepare('UPDATE mp_orders SET status=?, stock_reserved=? WHERE id=?');
        if (!$stmt) throw new RuntimeException('Order update unavailable');
        $stmt->bind_param('sii', $next, $reservedFlag, $orderId);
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

/*
 * ---------------------------------------------------------------------------
 * Buyer order reads across BOTH order tables (2026-12-24 bug fix).
 *
 * Checkout (vayuma_mo_create above) writes ONLY mp_orders, but the buyer /
 * consumer dashboards, their summaries and the role-dashboard order cards
 * read ONLY the legacy `orders` table — so every store order was invisible
 * on the dashboards ("I ordered, my dashboard shows nothing"). These helpers
 * read both tables, normalise the differing column names
 * (mp_orders.listing_id/unit_price vs orders.produce_listing_id/
 * price_per_unit) and merge newest-first. Each table is queried in its own
 * try/catch: a missing/unavailable table degrades to the other table's rows
 * instead of failing the whole card, and null is returned only when no
 * table could be read at all (the dashboards then show their existing
 * "temporarily unavailable" state). $conn is deliberately untyped, matching
 * vayuma_rd_count()/vayuma_rd_rows(), so the isolated dashboard failure
 * mocks can drive these helpers with a fake connection.
 *
 * Row shape: id, order_code ('' for legacy), source ('mp'|'legacy'),
 * listing_id, produce_listing_id (= listing_id), quantity, unit,
 * price_per_unit, total_amount, status, created_at, produce_name, image,
 * location, seller_name. Callers MUST use `source` when building action
 * links: ids overlap between the tables, and a legacy payment URL handed
 * an mp_orders id (or vice versa) targets the wrong order.
 * ---------------------------------------------------------------------------
 */

/** Log a once-per-request unavailable order table without SQL detail. */
function vayuma_mo_log_unavailable(string $table): void
{
    static $logged = [];
    if (isset($logged[$table])) {
        return;
    }
    $logged[$table] = true;
    error_log('VAYUMA buyer order table unavailable: ' . $table);
}

/** Count one buyer's orders in one table; null when that table cannot be read. */
function vayuma_mo_order_count_table($conn, string $table, int $userId, ?string $status): ?int
{
    $sql = 'SELECT COUNT(*) AS n FROM ' . $table . ' WHERE buyer_id = ?';
    if ($status !== null && $status !== '') {
        $sql .= ' AND status = ?';
    }
    try {
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            vayuma_mo_log_unavailable($table);
            return null;
        }
        if ($status !== null && $status !== '') {
            $stmt->bind_param('is', $userId, $status);
        } else {
            $stmt->bind_param('i', $userId);
        }
        if (!$stmt->execute()) {
            $stmt->close();
            vayuma_mo_log_unavailable($table);
            return null;
        }
        $row = $stmt->get_result() ? $stmt->get_result()->fetch_assoc() : null;
        $stmt->close();
        return is_array($row) && isset($row['n']) ? (int)$row['n'] : null;
    } catch (Throwable $e) {
        vayuma_mo_log_unavailable($table);
        return null;
    }
}

/**
 * Total of a buyer's orders across orders + mp_orders, optionally for one
 * status. Null only when neither table could be read.
 */
function vayuma_mo_buyer_order_count($conn, int $userId, ?string $status = null): ?int
{
    $total = 0;
    $any = false;
    foreach (['orders', 'mp_orders'] as $table) {
        $n = vayuma_mo_order_count_table($conn, $table, $userId, $status);
        if ($n !== null) {
            $any = true;
            $total += $n;
        }
    }
    return $any ? $total : null;
}

/** Recent orders from ONE table, normalised; null when unreadable. */
function vayuma_mo_recent_orders_table($conn, string $table, int $userId, ?string $status, int $limit): ?array
{
    $limit = max(1, min(50, $limit));
    if ($table === 'mp_orders') {
        $sql = "SELECT o.id, o.order_code, 'mp' AS source, o.listing_id, o.listing_id AS produce_listing_id,
                       o.quantity, o.unit, o.unit_price AS price_per_unit, o.total_amount, o.status, o.created_at,
                       pl.produce_name, pl.image, pl.location, u.full_name AS seller_name
                  FROM mp_orders o
                  LEFT JOIN produce_listings pl ON pl.id = o.listing_id
                  LEFT JOIN users u ON u.id = o.seller_id
                 WHERE o.buyer_id = ?";
    } else {
        $sql = "SELECT o.id, '' AS order_code, 'legacy' AS source, o.produce_listing_id AS listing_id, o.produce_listing_id,
                       o.quantity, o.unit, o.price_per_unit, o.total_amount, o.status, o.created_at,
                       pl.produce_name, pl.image, pl.location, u.full_name AS seller_name
                  FROM orders o
                  LEFT JOIN produce_listings pl ON pl.id = o.produce_listing_id
                  LEFT JOIN users u ON u.id = o.seller_id
                 WHERE o.buyer_id = ?";
    }
    if ($status !== null && $status !== '') {
        $sql .= ' AND o.status = ?';
    }
    $sql .= ' ORDER BY o.created_at DESC LIMIT ' . (int)$limit;
    try {
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            vayuma_mo_log_unavailable($table);
            return null;
        }
        if ($status !== null && $status !== '') {
            $stmt->bind_param('is', $userId, $status);
        } else {
            $stmt->bind_param('i', $userId);
        }
        if (!$stmt->execute()) {
            $stmt->close();
            vayuma_mo_log_unavailable($table);
            return null;
        }
        $result = $stmt->get_result();
        if (!$result) {
            $stmt->close();
            vayuma_mo_log_unavailable($table);
            return null;
        }
        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
        $stmt->close();
        return $rows;
    } catch (Throwable $e) {
        vayuma_mo_log_unavailable($table);
        return null;
    }
}

/**
 * A buyer's most recent orders merged across orders + mp_orders,
 * newest first. Null only when neither table could be read.
 */
function vayuma_mo_buyer_recent_orders($conn, int $userId, ?string $status = null, int $limit = 5): ?array
{
    $limit = max(1, min(50, $limit));
    $rows = [];
    $any = false;
    foreach (['orders', 'mp_orders'] as $table) {
        $tableRows = vayuma_mo_recent_orders_table($conn, $table, $userId, $status, $limit);
        if ($tableRows !== null) {
            $any = true;
            $rows = array_merge($rows, $tableRows);
        }
    }
    if (!$any) {
        return null;
    }
    usort($rows, static function (array $a, array $b): int {
        $ta = strtotime((string)($a['created_at'] ?? '')) ?: 0;
        $tb = strtotime((string)($b['created_at'] ?? '')) ?: 0;
        if ($ta !== $tb) {
            return $tb <=> $ta;
        }
        return (int)($b['id'] ?? 0) <=> (int)($a['id'] ?? 0);
    });
    return array_slice($rows, 0, $limit);
}
