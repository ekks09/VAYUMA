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

/* ------------------------------------------------- buyer order reads §UI-P1.6
 * One place that knows which order table this host actually has.
 *
 * Why this exists: the marketplace checkout writes `mp_orders`
 * (vayuma_mo_create above), while ~30 pages still read the legacy `orders`
 * table — the one staged/sql/01_attached_schema_REFERENCE.sql bootstraps, with
 * `produce_listing_id`/`price_per_unit` and a status enum that includes
 * 'rejected' and 'paid'. No migration in database/migrations/ ever creates
 * `orders`, so an order a buyer places today is invisible on their own
 * dashboard, and on a host that predates the marketplace migration the two
 * tables carry different halves of the same history. The dashboards must not
 * guess, and must not fatal when neither table can be read.
 *
 * Column and status differences are normalised here so a card renderer sees one
 * shape: id, order_code, listing_id, produce_name, image, quantity, unit,
 * status_bucket, source.
 * unit_price, total_amount, status, payment_status, fulfilment, seller_name,
 * created_at.
 */

/** 'mp_orders' when the marketplace table exists, else 'orders' for a legacy host, else null. */
function vayuma_mo_orders_table(mysqli $conn): ?string
{
    // Keyed by connection, and the entry holds that connection: PHP reuses an object id once
    // the object is freed, so a bare spl_object_id() key could hand this connection the answer
    // belonging to a dead one. The app does open a second connection (includes/secondary_db.php),
    // where a stale table name would query the wrong schema.
    static $resolved = [];
    foreach ($resolved as $entry) {
        if ($entry['conn'] === $conn) {
            return $entry['table'];
        }
    }
    $remember = static function (?string $table) use ($conn, &$resolved): ?string {
        $resolved[] = ['conn' => $conn, 'table' => $table];
        return $table;
    };
    foreach (['mp_orders', 'orders'] as $candidate) {
        try {
            $stmt = $conn->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1');
            if (!$stmt) {
                continue;
            }
            $name = $candidate;
            $stmt->bind_param('s', $name);
            $stmt->execute();
            $res = $stmt->get_result();
            $found = $res && $res->fetch_assoc();
            $stmt->close();
            if ($found) {
                return $remember($candidate);
            }
        } catch (Throwable $e) {
            error_log('VAYUMA orders: could not inspect the schema for ' . $candidate . ': ' . $e->getMessage());
        }
    }
    return $remember(null);
}

/**
 * Collapse the two enums onto one vocabulary.
 *
 * Legacy `orders.status` is ('pending','accepted','rejected','cancelled','paid','completed')
 * and money state is smeared into it ('paid'); `mp_orders` keeps them apart
 * (status 'pending','accepted','declined','completed','cancelled' + payment_status
 * 'unpaid','paid','refunded'). Buckets: pending | accepted | declined | completed |
 * cancelled | paid.
 */
function vayuma_mo_status_bucket(string $source, string $status, string $paymentStatus = ''): string
{
    $status = strtolower(trim($status));
    if ($source === 'orders') {
        // 'rejected' was renamed; a legacy 'paid' row is a completed payment on an
        // accepted order, which is what the buyer cares about.
        if ($status === 'rejected') return 'declined';
        if ($status === 'paid') return 'paid';
    }
    if ($paymentStatus === 'paid' && in_array($status, ['accepted', 'completed'], true)) {
        return 'paid';
    }
    // Anything else is passed through lower-cased: the card renderer already prints an
    // unknown status verbatim, and inventing a bucket here would hide a status the
    // marketplace later adds.
    return $status;
}

/**
 * A buyer's most recent orders, from whichever table is the source of truth.
 *
 * Returns [] when there are none and when the table cannot be read — callers render
 * the same empty state either way, and the reason is written to the error log rather
 * than raised: a dashboard must not go blank because one card's query failed.
 *
 * @return list<array<string,mixed>>
 */
function vayuma_mo_buyer_recent_orders(mysqli $conn, int $buyerId, int $limit = 5, array $statuses = []): array
{
    $source = vayuma_mo_orders_table($conn);
    if ($source === null || $buyerId < 1) {
        if ($source === null && $buyerId > 0) {
            error_log('VAYUMA orders: neither mp_orders nor orders exists on this host; buyer order list unavailable.');
        }
        return [];
    }
    // 1, 5 or 200: a dashboard strip asks for 5, my_orders.php asks for the whole ledger.
    // Clamping still matters — an unbounded list is how a page stops responding.
    $limit = max(1, min(200, $limit));
    if ($source === 'mp_orders') {
        $sql = 'SELECT o.id, o.order_code, o.listing_id, pl.produce_name, pl.image, pl.location,
                       o.quantity, o.unit, o.unit_price, o.total_amount, o.status,
                       o.payment_status, o.fulfilment, u.full_name AS seller_name, o.created_at
                FROM mp_orders o
                LEFT JOIN produce_listings pl ON pl.id = o.listing_id
                LEFT JOIN users u ON u.id = o.seller_id
                WHERE o.buyer_id = ?
                ORDER BY o.created_at DESC, o.id DESC
                LIMIT ' . $limit;
    } else {
        // Legacy host: no order_code, no fulfilment, no separate payment column.
        $sql = 'SELECT o.id, NULL AS order_code, o.produce_listing_id AS listing_id,
                       pl.produce_name, pl.image, pl.location,
                       o.quantity, o.unit, o.price_per_unit AS unit_price, o.total_amount,
                       o.status, IF(o.status = \'paid\', \'paid\', \'unpaid\') AS payment_status,
                       \'pickup\' AS fulfilment, u.full_name AS seller_name, o.created_at
                FROM orders o
                LEFT JOIN produce_listings pl ON pl.id = o.produce_listing_id
                LEFT JOIN users u ON u.id = o.seller_id
                WHERE o.buyer_id = ?
                ORDER BY o.created_at DESC, o.id DESC
                LIMIT ' . $limit;
    }
    if ($statuses !== []) {
        // Whitelisted literals only: this list comes from code, never from a request, and
        // interpolating validated enum members keeps the prepared statement's parameter
        // list fixed (LIMIT is already an integer by now).
        $allowed = ['pending', 'accepted', 'declined', 'completed', 'cancelled', 'rejected', 'paid'];
        $safe = array_values(array_intersect($allowed, array_map('strval', $statuses)));
        if ($safe === []) {
            return [];
        }
        // A host on the legacy table spells 'declined' as 'rejected'; both mean the same
        // to the buyer, so each request is widened to whichever spelling it has.
        $expanded = $safe;
        if (in_array('declined', $safe, true)) $expanded[] = 'rejected';
        if (in_array('rejected', $safe, true)) $expanded[] = 'declined';
        $quoted = implode(',', array_map(static fn($v) => "'" . $v . "'", $expanded));
        $sql = str_replace('WHERE o.buyer_id = ?', 'WHERE o.buyer_id = ? AND o.status IN (' . $quoted . ')', $sql);
    }
    try {
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            error_log('VAYUMA orders: buyer order query unavailable on ' . $source . '.');
            return [];
        }
        $stmt->bind_param('i', $buyerId);
        $stmt->execute();
        $res = $stmt->get_result();
        $rows = [];
        while ($res && ($r = $res->fetch_assoc())) {
            $r['status_bucket'] = vayuma_mo_status_bucket($source, (string)$r['status'], (string)($r['payment_status'] ?? ''));
            $r['source'] = $source;
            $rows[] = $r;
        }
        $stmt->close();
        return $rows;
    } catch (Throwable $e) {
        error_log('VAYUMA orders: buyer order read failed on ' . $source . ': ' . $e->getMessage());
        return [];
    }
}

/**
 * KPI counts for a buyer: open, accepted, total, and (mp_orders hosts only) paid.
 *
 * Keys match what consumer_dashboard.php already renders. A missing table yields
 * nulls rather than zeros, so the strip shows "—" instead of telling a buyer they
 * have no orders when the real problem is that this host cannot answer.
 *
 * @return array{pending:?int,accepted:?int,orders:?int,paid:?int,source:?string}
 */
function vayuma_mo_buyer_counts(mysqli $conn, int $buyerId): array
{
    $blank = ['pending' => null, 'accepted' => null, 'orders' => null, 'paid' => null, 'source' => null];
    $source = vayuma_mo_orders_table($conn);
    if ($source === null || $buyerId < 1) {
        return $blank;
    }
    try {
        // 'paid' means different things per era: a column on mp_orders, a status on orders.
        $paid = $source === 'mp_orders' ? "payment_status = 'paid'" : "status = 'paid'";
        $sql = 'SELECT
                   SUM(status = \'pending\') AS pending,
                   SUM(status = \'accepted\') AS accepted,
                   COUNT(*) AS total,
                   SUM(' . $paid . ') AS paid
                 FROM ' . $source . ' WHERE buyer_id = ?';
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            error_log('VAYUMA orders: buyer count query unavailable on ' . $source . '.');
            return $blank;
        }
        $stmt->bind_param('i', $buyerId);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = $res ? $res->fetch_assoc() : null;
        $stmt->close();
        if (!$row) {
            return $blank;
        }
        return [
            'pending' => (int)($row['pending'] ?? 0),
            'accepted' => (int)($row['accepted'] ?? 0),
            'orders' => (int)($row['total'] ?? 0),
            'paid' => (int)($row['paid'] ?? 0),
            'source' => $source,
        ];
    } catch (Throwable $e) {
        error_log('VAYUMA orders: buyer counts failed on ' . $source . ': ' . $e->getMessage());
        return $blank;
    }
}

/**
 * Aggregate demand for the insights card: produce, order count, live listings, 30 days.
 *
 * The order rows live in mp_orders on a marketplace host and in `orders` on a host
 * bootstrapped from the older install script, and the listing column is named differently in
 * each. Everything else — the status set that counts as real demand, the window, the grouping,
 * the correlated listing count — is unchanged from the query this replaces.
 *
 * @return list<array{produce_name:string, n:int, listings:int}>
 */
function vayuma_mo_demand_rows(mysqli $conn, int $limit = 5): array
{
    $source = vayuma_mo_orders_table($conn);
    if ($source === null) {
        error_log('VAYUMA orders: demand aggregate unavailable, no order table on this host.');
        return [];
    }
    $listingColumn = $source === 'mp_orders' ? 'listing_id' : 'produce_listing_id';
    $limit = max(1, min(20, $limit));
    try {
        $sql = 'SELECT pl.produce_name, COUNT(DISTINCT o.id) AS n,
                       (SELECT COUNT(*) FROM produce_listings al
                         WHERE al.produce_name = pl.produce_name AND al.status = \'available\') AS listings
                  FROM ' . $source . ' o
                 INNER JOIN produce_listings pl ON pl.id = o.' . $listingColumn . '
                 WHERE o.status IN (\'pending\',\'accepted\',\'completed\')
                   AND o.created_at > (NOW() - INTERVAL 30 DAY)
                 GROUP BY pl.produce_name
                 ORDER BY n DESC, listings ASC
                 LIMIT ' . $limit;
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            error_log('VAYUMA orders: demand aggregate could not be prepared on ' . $source . '.');
            return [];
        }
        $stmt->execute();
        $res = $stmt->get_result();
        $rows = [];
        while ($res && ($r = $res->fetch_assoc())) {
            $rows[] = $r;
        }
        $stmt->close();
        return $rows;
    } catch (Throwable $e) {
        error_log('VAYUMA orders: demand aggregate failed on ' . $source . ': ' . $e->getMessage());
        return [];
    }
}

/**
 * How many orders a seller has not answered yet, on whichever order table this host has.
 *
 * @return int|null null when the host has neither order table, so callers can tell "unknown"
 *                  from "nothing waiting" instead of being shown a confident zero.
 */
function vayuma_mo_seller_pending_count(mysqli $conn, int $sellerId): ?int
{
    $source = vayuma_mo_orders_table($conn);
    if ($source === null) {
        return null;
    }
    if ($sellerId <= 0) {
        return 0;
    }
    try {
        $stmt = $conn->prepare('SELECT COUNT(*) AS n FROM ' . $source . ' WHERE seller_id = ? AND status = \'pending\'');
        if (!$stmt) {
            error_log('VAYUMA orders: seller request count could not be prepared on ' . $source . '.');
            return null;
        }
        $stmt->bind_param('i', $sellerId);
        $n = null;
        if ($stmt->execute() && ($row = $stmt->get_result()->fetch_assoc())) {
            $n = (int)$row['n'];
        }
        $stmt->close();
        return $n;
    } catch (Throwable $e) {
        error_log('VAYUMA orders: seller request count failed on ' . $source . ': ' . $e->getMessage());
        return null;
    }
}
