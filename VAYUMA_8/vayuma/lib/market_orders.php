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
            $moved = vayuma_mo_affected($stmt);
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
    $sources = vayuma_mo_order_sources($conn);
    return $sources === [] ? null : $sources[0];
}

/**
 * Which order tables this host has, best first: mp_orders, then the legacy table.
 *
 * Cached per connection. The cache entry holds the connection itself and is matched by identity,
 * because PHP reuses an object id as soon as the object is freed — and this app does open a second
 * connection (includes/secondary_db.php), where inheriting another host's table name would query
 * the wrong schema.
 *
 * @return list<'mp_orders'|'orders'>
 */
function vayuma_mo_order_sources(mysqli $conn): array
{
    static $resolved = [];
    foreach ($resolved as $entry) {
        if ($entry['conn'] === $conn) {
            return $entry['sources'];
        }
    }
    $found = [];
    foreach (['mp_orders', 'orders'] as $candidate) {
        if (vayuma_mo_table_exists($conn, $candidate)) {
            $found[] = $candidate;
        }
    }
    $resolved[] = ['conn' => $conn, 'sources' => $found];
    return $found;
}

/**
 * Does this host have this table? Answers from information_schema, never from a guess.
 *
 * Deliberately does not consult vayuma_mo_order_sources(): the source list is built from this
 * function, and a callback would recurse until the memory limit is hit.
 */
function vayuma_mo_table_exists(mysqli $conn, string $table): bool
{
    static $probed = [];
    foreach ($probed as $entry) {
        if ($entry['conn'] === $conn && $entry['table'] === $table) {
            return $entry['exists'];
        }
    }
    $exists = false;
    try {
        $stmt = $conn->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1');
        if ($stmt) {
            $name = $table;
            $stmt->bind_param('s', $name);
            $stmt->execute();
            $res = $stmt->get_result();
            $exists = (bool)($res && $res->fetch_assoc());
            $stmt->close();
        }
    } catch (Throwable $e) {
        error_log('VAYUMA orders: could not inspect the schema for ' . $table . ': ' . $e->getMessage());
    }
    $probed[] = ['conn' => $conn, 'table' => $table, 'exists' => $exists];
    return $exists;
}

function vayuma_mo_order_table_for_id(mysqli $conn): ?string
{
    $sources = vayuma_mo_order_sources($conn);
    if ($sources === []) {
        return null;
    }
    return in_array('orders', $sources, true) ? 'orders' : $sources[0];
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
 * One normalised order SELECT, per table and per side.
 *
 * Column names differ between the eras (staging/sql/01_attached_schema_REFERENCE.sql:449 gives the
 * legacy table produce_listing_id + price_per_unit and no order_code, fulfilment, buyer_note,
 * delivery_address or separate payment column), so every difference is aliased here and the rest of
 * the app reads one shape. `row_source` travels with the row so the union below can map each status
 * with the vocabulary of the table it came from.
 *
 * @param string $side 'buyer' or 'seller'
 * @return string|null null for a table this layer does not know
 */
function vayuma_mo_order_branch(string $source, string $side, array $statuses, int $limit): ?string
{
    $allowed = ['pending', 'accepted', 'declined', 'completed', 'cancelled', 'rejected', 'paid'];
    $safe = array_values(array_intersect($allowed, array_map('strval', $statuses)));
    if ($statuses !== [] && $safe === []) {
        return null;
    }
    $limit = max(1, min(200, $limit));
    if ($source === 'mp_orders') {
        $counterparty = $side === 'buyer' ? 'o.seller_id' : 'o.buyer_id';
        $counterName = $side === 'buyer' ? 'seller_name' : 'buyer_name';
        $counterPhone = $side === 'buyer' ? 'NULL' : 'u.phone';
        $ownColumn = $side === 'buyer' ? 'o.buyer_id' : 'o.seller_id';
        $sql = 'SELECT o.id, o.order_code, o.listing_id, o.buyer_id, o.seller_id,
                       pl.produce_name, pl.location, pl.image,
                       o.quantity, o.unit, o.unit_price, o.total_amount, o.status,
                       o.payment_status, o.payment_method, o.fulfilment, o.delivery_address, o.buyer_note,
                       o.stock_reserved, u.full_name AS ' . $counterName . ', ' . $counterPhone . ' AS buyer_phone,
                       o.created_at,
                       \'mp_orders\' AS row_source
                FROM mp_orders o
                LEFT JOIN produce_listings pl ON pl.id = o.listing_id
                LEFT JOIN users u ON u.id = ' . $counterparty . '
                WHERE ' . $ownColumn . ' = ?
                ORDER BY o.created_at DESC, o.id DESC
                LIMIT ' . $limit;
    } elseif ($source === 'orders') {
        // The legacy table is narrower than mp_orders: everything the marketplace added is
        // synthesised, never assumed.
        $ownColumn = $side === 'buyer' ? 'o.buyer_id' : 'o.seller_id';
        $counterparty = $side === 'buyer' ? 'o.seller_id' : 'o.buyer_id';
        $counterName = $side === 'buyer' ? 'seller_name' : 'buyer_name';
        $sql = 'SELECT o.id, NULL AS order_code, o.produce_listing_id AS listing_id, o.buyer_id, o.seller_id,
                       pl.produce_name, pl.location, pl.image,
                       o.quantity, o.unit, o.price_per_unit AS unit_price, o.total_amount, o.status,
                       IF(o.status = \'paid\', \'paid\', \'unpaid\') AS payment_status,
                       NULL AS payment_method, NULL AS fulfilment, NULL AS delivery_address, NULL AS buyer_note,
                       0 AS stock_reserved, u.full_name AS ' . $counterName . ',
                       ' . ($side === 'buyer' ? 'NULL' : 'u.phone') . ' AS buyer_phone,
                       o.created_at,
                       \'orders\' AS row_source
                FROM orders o
                LEFT JOIN produce_listings pl ON pl.id = o.produce_listing_id
                LEFT JOIN users u ON u.id = ' . $counterparty . '
                WHERE ' . $ownColumn . ' = ?
                ORDER BY o.created_at DESC, o.id DESC
                LIMIT ' . $limit;
    } else {
        return null;
    }
    if ($safe !== []) {
        // A host on the legacy table spells a decline \'rejected\'; both mean the same thing to the
        // person reading the list, so each request is widened to whichever spelling it has. Only
        // whitelisted enum literals are ever interpolated, and this list comes from code.
        $expanded = $safe;
        if (in_array('declined', $safe, true)) $expanded[] = 'rejected';
        if (in_array('rejected', $safe, true)) $expanded[] = 'declined';
        $quoted = implode(',', array_map(static fn($v) => "'" . $v . "'", $expanded));
        $sql = str_replace('WHERE ' . $ownColumn . ' = ?', 'WHERE ' . $ownColumn . ' = ? AND o.status IN (' . $quoted . ')', $sql);
    }
    return $sql;
}

/**
 * Order rows for the member on the given side of the order, from every order table this host has.
 *
 * Both tables can legitimately exist on one host — a store migrated mid-life has history in `orders`
 * and new business in mp_orders — so the lists are unioned rather than one being preferred. Showing
 * only the newest table would quietly delete a member\'s order history, which is the bug this layer
 * exists to fix.
 *
 * @param list<string> $statuses whitelist of enum values; empty means every status
 * @return list<array<string,mixed>> each row carries status_bucket and source
 */
function vayuma_mo_buyer_recent_orders(mysqli $conn, int $buyerId, int $limit = 5, array $statuses = [], ?string $onlySource = null): array
{
    return vayuma_mo_order_rows($conn, 'buyer', $buyerId, $limit, $statuses, $onlySource);
}

/**
 * Order rows a member is on the other side of: what a seller receives.
 *
 * @return list<array<string,mixed>>
 */
function vayuma_mo_seller_orders(mysqli $conn, int $sellerId, int $limit = 40, array $statuses = [], ?string $onlySource = null): array
{
    return vayuma_mo_order_rows($conn, 'seller', $sellerId, $limit, $statuses, $onlySource);
}

/**
 * Execute the per-table branches and normalise what comes back.
 *
 * @return list<array<string,mixed>>
 */
function vayuma_mo_order_rows(mysqli $conn, string $side, int $memberId, int $limit, array $statuses, ?string $onlySource = null): array
{
    $sources = vayuma_mo_order_sources($conn);
    if ($onlySource !== null) {
        // Some screens are the history of exactly one era (seller_orders.php keeps its legacy
        // section beside the store section), so they must not quietly grow a union.
        $sources = array_values(array_intersect($sources, [$onlySource]));
    }
    if ($sources === [] || $memberId < 1) {
        if ($sources === [] && $memberId > 0) {
            error_log('VAYUMA orders: neither mp_orders nor orders exists on this host; order list unavailable.');
        }
        return [];
    }
    $limit = max(1, min(200, $limit));
    $branches = [];
    foreach ($sources as $source) {
        $sql = vayuma_mo_order_branch($source, $side, $statuses, $limit);
        if ($sql === null) {
            continue;
        }
        $branches[] = $sql;
    }
    if ($branches === []) {
        return [];
    }
    $query = count($branches) === 1
        ? $branches[0]
        : 'SELECT * FROM (' . implode(' UNION ALL ', $branches) . ') vayuma_orders UNION_ORDER';
    $query = str_replace('UNION_ORDER', 'ORDER BY created_at DESC, id DESC LIMIT ' . $limit, $query);
    try {
        $stmt = $conn->prepare($query);
        if (!$stmt) {
            error_log('VAYUMA orders: order query unavailable on this host (' . implode(',', $sources) . ').');
            return [];
        }
        $stmt->bind_param('i', $memberId);
        $stmt->execute();
        $res = $stmt->get_result();
        $rows = [];
        while ($res && ($r = $res->fetch_assoc())) {
            $from = (string)($r['row_source'] ?? $sources[0]);
            $r['source'] = $from;
            $r['status_bucket'] = vayuma_mo_status_bucket($from, (string)$r['status'], (string)($r['payment_status'] ?? ''));
            unset($r['row_source']);
            $rows[] = $r;
        }
        $stmt->close();
        return $rows;
    } catch (Throwable $e) {
        error_log('VAYUMA orders: order read failed on ' . implode(',', $sources) . ': ' . $e->getMessage());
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
    return vayuma_mo_counts($conn, 'buyer_id', $buyerId);
}

/**
 * Status counts for one member, summed across every order table this host has.
 *
 * A migrated store has history in `orders` and new business in mp_orders; counting only the
 * preferred table would understate the strip. Values stay null (never 0) when nothing could be
 * read, so the UI can render an em dash instead of claiming the member has no orders.
 *
 * @return array{pending:?int,accepted:?int,orders:?int,paid:?int,source:?string}
 */
function vayuma_mo_counts(mysqli $conn, string $ownerColumn, int $memberId): array
{
    $blank = ['pending' => null, 'accepted' => null, 'orders' => null, 'paid' => null, 'source' => null];
    if (!in_array($ownerColumn, ['buyer_id', 'seller_id'], true) || $memberId < 1) {
        return $blank;
    }
    $sources = vayuma_mo_order_sources($conn);
    if ($sources === []) {
        return $blank;
    }
    $totals = ['pending' => 0, 'accepted' => 0, 'orders' => 0, 'paid' => 0];
    $read = 0;
    foreach ($sources as $source) {
        $row = vayuma_mo_count_row($conn, $source, $ownerColumn, $memberId);
        if ($row === null) {
            continue;
        }
        $read++;
        $totals['pending'] += (int)($row['pending'] ?? 0);
        $totals['accepted'] += (int)($row['accepted'] ?? 0);
        $totals['orders'] += (int)($row['total'] ?? 0);
        $totals['paid'] += (int)($row['paid'] ?? 0);
    }
    if ($read === 0) {
        return $blank;
    }
    $totals['source'] = $sources[0];
    return $totals;
}

/**
 * One table's status counts, or null when that table cannot be aggregated.
 *
 * @return array<string,mixed>|null
 */
function vayuma_mo_count_row(mysqli $conn, string $source, string $ownerColumn, int $memberId): ?array
{
    try {
        // 'paid' means different things per era: a column on mp_orders, a status on orders.
        $paid = $source === 'mp_orders' ? "payment_status = 'paid'" : "status = 'paid'";
        $sql = 'SELECT SUM(status = \'pending\') AS pending,
                       SUM(status = \'accepted\') AS accepted,
                       COUNT(*) AS total,
                       SUM(' . $paid . ') AS paid
                  FROM ' . $source . ' WHERE ' . $ownerColumn . ' = ?';
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            error_log('VAYUMA orders: count query unavailable on ' . $source . '.');
            return null;
        }
        $stmt->bind_param('i', $memberId);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = $res ? $res->fetch_assoc() : null;
        $stmt->close();
        return is_array($row) ? $row : null;
    } catch (Throwable $e) {
        error_log('VAYUMA orders: counts failed on ' . $source . ': ' . $e->getMessage());
        return null;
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
    $sources = vayuma_mo_order_sources($conn);
    if ($sources === []) {
        error_log('VAYUMA orders: demand aggregate unavailable, no order table on this host.');
        return [];
    }
    $limit = max(1, min(20, $limit));
    $demand = [];
    foreach ($sources as $source) {
        $listingColumn = $source === 'mp_orders' ? 'listing_id' : 'produce_listing_id';
        try {
            $stmt = $conn->prepare(
                'SELECT pl.produce_name, COUNT(DISTINCT o.id) AS n
                   FROM ' . $source . ' o
                  INNER JOIN produce_listings pl ON pl.id = o.' . $listingColumn . '
                  WHERE o.status IN (\'pending\',\'accepted\',\'completed\')
                    AND o.created_at > (NOW() - INTERVAL 30 DAY)
                  GROUP BY pl.produce_name'
            );
            if (!$stmt) {
                error_log('VAYUMA orders: demand aggregate could not be prepared on ' . $source . '.');
                continue;
            }
            $stmt->execute();
            $res = $stmt->get_result();
            while ($res && ($r = $res->fetch_assoc())) {
                $name = (string)($r['produce_name'] ?? '');
                if ($name === '') {
                    continue;
                }
                $demand[$name] = ($demand[$name] ?? 0) + (int)($r['n'] ?? 0);
            }
            $stmt->close();
        } catch (Throwable $e) {
            error_log('VAYUMA orders: demand aggregate failed on ' . $source . ': ' . $e->getMessage());
        }
    }
    if ($demand === []) {
        return [];
    }
    arsort($demand);
    $top = array_slice(array_keys($demand), 0, $limit, true);
    $rows = [];
    foreach ($top as $name) {
        $rows[] = ['produce_name' => $name, 'n' => $demand[$name], 'listings' => vayuma_mo_available_listings($conn, $name)];
    }
    // The original ordering, kept: most requested first, and among equals the scarcest supply.
    usort($rows, static fn($a, $b) => $b['n'] <=> $a['n'] ?: $a['listings'] <=> $b['listings']);
    return $rows;
}

/**
 * How much of this produce is on the shelf right now. 0 when the listing table is absent, which
 * the card reads as "nothing to buy" rather than as unknown.
 */
function vayuma_mo_available_listings(mysqli $conn, string $produceName): int
{
    static $cache = [];
    if (isset($cache[$produceName])) {
        return $cache[$produceName];
    }
    $count = 0;
    try {
        $stmt = $conn->prepare("SELECT COUNT(*) AS n FROM produce_listings WHERE produce_name = ? AND status = 'available'");
        if ($stmt) {
            $name = $produceName;
            $stmt->bind_param('s', $name);
            $stmt->execute();
            $res = $stmt->get_result();
            $row = $res ? $res->fetch_assoc() : null;
            $count = (int)($row['n'] ?? 0);
            $stmt->close();
        }
    } catch (Throwable $e) {
        error_log('VAYUMA orders: listing count failed for ' . $produceName . ': ' . $e->getMessage());
    }
    return $cache[$produceName] = $count;
}

/**
 * How many orders a seller has not answered yet, on whichever order table this host has.
 *
 * @return int|null null when the host has neither order table, so callers can tell "unknown"
 *                  from "nothing waiting" instead of being shown a confident zero.
 */
function vayuma_mo_seller_pending_count(mysqli $conn, int $sellerId): ?int
{
    $sources = vayuma_mo_order_sources($conn);
    if ($sources === []) {
        return null;
    }
    if ($sellerId <= 0) {
        return 0;
    }
    $total = null;
    foreach ($sources as $source) {
        $one = vayuma_mo_seller_pending_on($conn, $source, $sellerId);
        if ($one !== null) {
            $total = ($total ?? 0) + $one;
        }
    }
    return $total;
}

/**
 * Pending requests on one order table. Null means "could not ask", which is different from zero.
 */
function vayuma_mo_seller_pending_on(mysqli $conn, string $source, int $sellerId): ?int
{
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

/*
|--------------------------------------------------------------------------
| ORDER WRITES ON WHICHEVER TABLE THIS HOST HAS
|--------------------------------------------------------------------------
| The payment and cancellation paths were written against the bootstrap schema, where
| `orders.status` is both the lifecycle and the money state ('paid'). mp_orders splits them:
| a lifecycle enum ('pending','accepted','declined','completed','cancelled') plus a separate
| payment_status ('unpaid','paid','refund_pending', …), and a paid Paystack order is still
| 'pending' — the seller accepts *after* the money arrives. So a marketplace host cannot simply
| be told status='paid': the value is not in the enum, and TiDB would reject or truncate it.
|
| Each function keeps the guard the legacy statement had, so callers that branch on
| affected_rows === 1 keep their existing "someone got there first" messaging, and reports
| 'no-order-table' instead of writing to a table that is not there.
|
| These run inside the caller's transaction. vayuma_mo_cancel_by_buyer() and
| vayuma_mo_seller_respond() delegate to vayuma_mo_transition() on a marketplace host, which
| opens its own transaction — callers must not hold one while calling those two.
*/

/**
 * SQL identifiers the classic checkout, receipt and delivery screens need on this host.
 *
 * Those screens join one order table to the payments ledger and to produce_listings, and the
 * listing key is named differently per era (listing_id on mp_orders, produce_listing_id on the
 * legacy table). Returning null means there is no order table at all, which each caller turns into
 * its own "we cannot find that order" state rather than a prepare() that fails mid-page.
 *
 * @return array{table:string,listing_column:string,has_payments:bool}|null
 */
function vayuma_mo_checkout_schema(mysqli $conn): ?array
{
    $table = vayuma_mo_order_table_for_id($conn);
    if ($table === null) {
        return null;
    }
    return [
        'table' => $table,
        'listing_column' => $table === 'mp_orders' ? 'listing_id' : 'produce_listing_id',
        // payments is the classic ledger; a fresh marketplace install may not have it at all, and a
        // receipt screen that joined against a missing table used to fatal instead of degrading.
        'has_payments' => vayuma_mo_table_exists($conn, 'payments'),
    ];
}

/**
 * How many rows a just-executed statement changed, or null when the driver cannot say.
 *
 * On a real mysqli connection this is simply $stmt->affected_rows. Some embedders leave that
 * internal property unreadable until a statement has been prepared against a live server, and a
 * driver may expose the count as vaAffectedRows instead; both are checked so a caller never has to
 * guess. A null means "unconfirmed", which every caller below treats as a failure to act — the
 * order is left untouched rather than reported as settled on an assumption.
 */
function vayuma_mo_affected(mysqli_stmt $stmt): ?int
{
    try {
        if (property_exists($stmt, 'vaAffectedRows') && isset($stmt->vaAffectedRows)) {
            return (int)$stmt->vaAffectedRows;
        }
        return isset($stmt->affected_rows) ? (int)$stmt->affected_rows : null;
    } catch (Throwable $e) {
        error_log('VAYUMA orders: row count unavailable from the driver: ' . $e->getMessage());
        return null;
    }
}

/**
 * Record that money for an order has arrived.
 *
 * @return array{source:?string,affected:int,ok:bool,reason?:string}
 */
function vayuma_mo_mark_paid(mysqli $conn, int $orderId): array
{
    // Legacy first: payments.order_id keys into the classic table, and a marketplace-only host has
    // nothing else to mean. See vayuma_mo_order_table_for_id().
    $source = vayuma_mo_order_table_for_id($conn);
    if ($source === null || $orderId < 1) {
        return ['source' => $source, 'affected' => 0, 'ok' => false, 'reason' => 'no-order-table'];
    }
    // Same guard the legacy write used: only an order the seller accepted can be settled.
    $sql = $source === 'mp_orders'
        ? "UPDATE mp_orders SET payment_status='paid' WHERE id=? AND status='accepted'"
        : "UPDATE orders SET status='paid' WHERE id=? AND status='accepted'";
    try {
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            error_log('VAYUMA orders: mark-paid unavailable on ' . $source . '.');
            return ['source' => $source, 'affected' => 0, 'ok' => false, 'reason' => 'unavailable'];
        }
        $stmt->bind_param('i', $orderId);
        $stmt->execute();
        $affected = vayuma_mo_affected($stmt);
        $stmt->close();
        return [
            'source' => $source,
            'affected' => $affected,
            'ok' => $affected === 1,
            'reason' => $affected === 1 ? null : ($affected === null ? 'unconfirmed' : 'not-found'),
        ];
    } catch (Throwable $e) {
        error_log('VAYUMA orders: mark-paid failed on ' . $source . ': ' . $e->getMessage());
        return ['source' => $source, 'affected' => 0, 'ok' => false, 'reason' => 'failed'];
    }
}

/**
 * A buyer withdraws their own still-pending request.
 *
 * On a marketplace host this is vayuma_mo_transition('cancel'), which also restores the listing
 * quantity, raises a Paystack refund when the order was already paid, and tells the seller —
 * the legacy statement did none of those, which is why the marketplace path owns it.
 *
 * @return array{source:?string,affected:int,ok:bool,reason?:string,message?:string}
 */
function vayuma_mo_cancel_by_buyer(mysqli $conn, int $orderId, int $buyerId, ?string $sourceHint = null): array
{
    // Legacy first: this writer is reached from the classic order screen, whose ids come from
    // whichever table that screen read. marketplace_orders.php owns the marketplace cancel.
    $source = $sourceHint ?? vayuma_mo_order_table_for_id($conn);
    if (!in_array($source, ['mp_orders', 'orders'], true) || $orderId < 1 || $buyerId < 1) {
        return ['source' => $source, 'affected' => 0, 'ok' => false, 'reason' => 'no-order-table'];
    }
    if ($source === 'mp_orders') {
        try {
            $result = vayuma_mo_transition($conn, $orderId, $buyerId, 'cancel');
            return ['source' => $source, 'affected' => 1, 'ok' => true, 'status' => (string)($result['status'] ?? 'cancelled')];
        } catch (DomainException $e) {
            // Not the buyer's order, or already answered: same outcome the legacy row count gave.
            return ['source' => $source, 'affected' => 0, 'ok' => false, 'reason' => 'not-allowed', 'message' => $e->getMessage()];
        } catch (Throwable $e) {
            error_log('VAYUMA orders: marketplace cancel failed for ' . $orderId . ': ' . $e->getMessage());
            return ['source' => $source, 'affected' => 0, 'ok' => false, 'reason' => 'failed'];
        }
    }
    try {
        $stmt = $conn->prepare("UPDATE orders SET status = 'cancelled' WHERE id = ? AND buyer_id = ? AND status = 'pending'");
        if (!$stmt) {
            return ['source' => $source, 'affected' => 0, 'ok' => false, 'reason' => 'unavailable'];
        }
        $stmt->bind_param('ii', $orderId, $buyerId);
        $stmt->execute();
        $affected = vayuma_mo_affected($stmt);
        $stmt->close();
        return [
            'source' => $source,
            'affected' => $affected,
            'ok' => $affected === 1,
            'reason' => $affected === 1 ? null : ($affected === null ? 'unconfirmed' : 'not-found'),
        ];
    } catch (Throwable $e) {
        error_log('VAYUMA orders: legacy cancel failed for ' . $orderId . ': ' . $e->getMessage());
        return ['source' => $source, 'affected' => 0, 'ok' => false, 'reason' => 'failed'];
    }
}

/**
 * A seller answers a pending request. $decision uses the vocabulary the screen posts
 * ('accepted' | 'rejected'); mp_orders calls the decline 'declined'.
 *
 * @return array{source:?string,ok:bool,status?:string,reason?:string,message?:string}
 */
function vayuma_mo_seller_respond(mysqli $conn, int $orderId, int $sellerId, string $decision, ?string $sourceHint = null): array
{
    $source = $sourceHint ?? vayuma_mo_order_table_for_id($conn);
    if (!in_array($source, ['mp_orders', 'orders'], true) || $orderId < 1 || $sellerId < 1) {
        return ['source' => $source, 'ok' => false, 'reason' => 'no-order-table'];
    }
    $accept = $decision === 'accepted';
    if (!in_array($decision, ['accepted', 'rejected'], true)) {
        return ['source' => $source, 'ok' => false, 'reason' => 'bad-decision'];
    }
    if ($source === 'mp_orders') {
        // The transition engine owns the stock check, the decrement and the buyer notification.
        try {
            $result = vayuma_mo_transition($conn, $orderId, $sellerId, $accept ? 'accept' : 'decline');
            return ['source' => $source, 'ok' => true, 'status' => (string)($result['status'] ?? '')];
        } catch (DomainException $e) {
            return ['source' => $source, 'ok' => false, 'reason' => 'not-allowed', 'message' => $e->getMessage()];
        } catch (Throwable $e) {
            error_log('VAYUMA orders: marketplace seller response failed for ' . $orderId . ': ' . $e->getMessage());
            return ['source' => $source, 'ok' => false, 'reason' => 'failed'];
        }
    }
    // Legacy host: the caller keeps its own transaction, because this statement is only half of
    // what it does there (the listing decrement happens first, in the same transaction).
    try {
        $stmt = $conn->prepare("UPDATE orders SET status=? WHERE id=? AND seller_id=? AND status='pending'");
        if (!$stmt) {
            return ['source' => $source, 'ok' => false, 'reason' => 'unavailable'];
        }
        $stmt->bind_param('sii', $decision, $orderId, $sellerId);
        $stmt->execute();
        $affected = vayuma_mo_affected($stmt);
        $stmt->close();
        return [
            'source' => $source,
            'ok' => $affected === 1,
            'affected' => $affected,
            'status' => $decision,
            'reason' => $affected === 1 ? null : ($affected === null ? 'unconfirmed' : 'already-answered'),
        ];
    } catch (Throwable $e) {
        error_log('VAYUMA orders: legacy seller response failed for ' . $orderId . ': ' . $e->getMessage());
        return ['source' => $source, 'ok' => false, 'reason' => 'failed'];
    }
}

