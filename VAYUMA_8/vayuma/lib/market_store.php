<?php
/**
 * VAYUMA — agri store data layer and product card renderer.
 *
 * 2026-12-11 rebuild: the marketplace is a Kilimall/Jumia-style online store —
 * feed-first, smart category search, compact mobile components. This library
 * owns the store feed queries (20 compact product cards per page), the
 * product card anatomy (image / title link / KES price / micro-badges /
 * location / one small action row) and the smart-search suggestions
 * (categories + matching products).
 */

if (!defined('VAYUMA_MS_PAGE_SIZE')) {
    define('VAYUMA_MS_PAGE_SIZE', 20);
}

if (!function_exists('vayuma_ms_h')) {
    function vayuma_ms_h($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('vayuma_ms_kes')) {
    /** KES money label — delegates to the storefront formatter when present. */
    function vayuma_ms_kes($value): string
    {
        if (function_exists('vayuma_market_kes')) {
            return vayuma_market_kes($value);
        }
        return 'KES ' . number_format((float)$value);
    }
}

if (!function_exists('vayuma_ms_fetch_categories')) {
    /** Active store categories (all agricultural practices) with listing counts. */
    function vayuma_ms_fetch_categories($conn): array
    {
        $cats = [];
        try {
            $res = $conn->query(
                'SELECT c.id, c.name, c.slug, c.color_hex,
                        (SELECT COUNT(*) FROM produce_listings pl
                         WHERE pl.category_id = c.id AND pl.status = \'available\') AS listing_count
                 FROM produce_categories c
                 WHERE c.is_active = 1
                 ORDER BY c.sort_order ASC, c.name ASC'
            );
            if ($res) {
                while ($row = $res->fetch_assoc()) {
                    $cats[] = $row;
                }
                $res->close();
            }
        } catch (Throwable $e) {
            $cats = [];
        }
        return $cats;
    }
}

if (!function_exists('vayuma_ms_fetch_feed')) {
    /**
     * One page of store feed rows. Filters mirror the GET search bar
     * (q, category_id, location, min/max price, availability, verified) and
     * the sort selector — same semantics as the storefront query.
     */
    function vayuma_ms_fetch_feed($conn, array $filters, int $offset, int $limit = VAYUMA_MS_PAGE_SIZE): array
    {
        $limit = max(1, min(60, $limit));
        $offset = max(0, $offset);
        $sortMap = [
            'latest' => 'pl.created_at DESC',
            'price_low' => 'pl.price_per_unit ASC',
            'price_high' => 'pl.price_per_unit DESC',
        ];
        $order = $sortMap[(string)($filters['sort'] ?? '')] ?? 'pl.created_at DESC';

        $msHasGallery = false;
        try {
            $msGt = $conn->query("SHOW TABLES LIKE 'mp_listing_images'");
            $msHasGallery = $msGt && $msGt->num_rows > 0;
            if ($msGt) { $msGt->close(); }
        } catch (Throwable $e) { $msHasGallery = false; }
        $extraSelect = $msHasGallery
            ? ",\n                       (SELECT COUNT(*) FROM mp_listing_images li WHERE li.listing_id = pl.id) AS extra_photos"
            : '';
        /* Availability is feature-detected like the gallery count: the column
           exists only after 2026_12_listing_availability.sql runs. Verified
           status comes straight from the farmer's verification record so the
           "✓ Verified" badge tells the truth instead of firing on every
           available listing. */
        $msHasAvail = false;
        try {
            $msAt = $conn->query("SHOW COLUMNS FROM produce_listings LIKE 'availability'");
            $msHasAvail = $msAt && $msAt->num_rows > 0;
            if ($msAt) { $msAt->close(); }
        } catch (Throwable $e) { $msHasAvail = false; }
        $availSelect = $msHasAvail ? ",\n                       pl.availability" : '';
        $verifySelect = ",
                       (SELECT sp.verification_status FROM stakeholder_profiles sp WHERE sp.user_id = pl.farmer_id ORDER BY sp.id DESC LIMIT 1) AS farmer_verification";
        $sql = "SELECT pl.id, pl.farmer_id, pl.produce_name, pl.category, pl.quantity, pl.unit,
                       pl.price_per_unit, pl.location, pl.image, pl.status,
                       pl.created_at{$availSelect}{$verifySelect}{$extraSelect},
                       u.full_name AS farmer_name, u.role AS farmer_role
                FROM produce_listings pl
                LEFT JOIN users u ON pl.farmer_id = u.id
                WHERE pl.status = 'available'";
        $params = [];
        $types = '';
        $q = trim((string)($filters['q'] ?? ''));
        if ($q !== '') {
            $sql .= ' AND (pl.produce_name LIKE ? OR pl.category LIKE ? OR pl.location LIKE ? OR pl.description LIKE ?)';
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $like, $like);
            $types .= 'ssss';
        }
        if ((int)($filters['category_id'] ?? 0) > 0) {
            $sql .= ' AND pl.category_id = ?';
            $params[] = (int)$filters['category_id'];
            $types .= 'i';
        }
        $loc = trim((string)($filters['location'] ?? ''));
        if ($loc !== '') {
            $sql .= ' AND pl.location LIKE ?';
            $params[] = '%' . $loc . '%';
            $types .= 's';
        }
        if (isset($filters['min_price']) && $filters['min_price'] !== '' && is_numeric($filters['min_price'])) {
            $sql .= ' AND pl.price_per_unit >= ?';
            $params[] = (float)$filters['min_price'];
            $types .= 'd';
        }
        if (isset($filters['max_price']) && $filters['max_price'] !== '' && is_numeric($filters['max_price'])) {
            $sql .= ' AND pl.price_per_unit <= ?';
            $params[] = (float)$filters['max_price'];
            $types .= 'd';
        }
        $sql .= ' ORDER BY ' . $order . ' LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset;

        $rows = [];
        try {
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return [];
        }
        if ($params) {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $result = $stmt->get_result();
        while ($result && ($row = $result->fetch_assoc())) {
            $rows[] = $row;
        }
        $stmt->close();
        } catch (Throwable $msListError) {
            // 2026-12-13: a missing column/table must degrade to an empty
            // shelf, never a fatal-error page.
            error_log('VAYUMA market store list unavailable: ' . $msListError->getMessage());
            return [];
        }
        return $rows;
    }
}

if (!function_exists('vayuma_ms_render_card')) {
    /**
     * Compact store product card: square image, title link to the product
     * page, KES price, negotiable/verified micro-badges, seller + location,
     * and one small action row (details / order / message). Owners get the
     * listing-management links; signed-in buyers get the compact request
     * quote form. Mobile-first — no big button designs.
     */
    function vayuma_ms_render_card(array $product, string $lang = 'en', int $viewerId = 0, bool $canQuote = false): string
    {
        $h = 'vayuma_ms_h';
        $id = (int)($product['id'] ?? 0);
        $farmerId = (int)($product['farmer_id'] ?? 0);
        $name = (string)($product['produce_name'] ?? '');
        $price = $product['price_per_unit'] ?? 0;
        $unit = trim((string)($product['unit'] ?? ''));
        $image = trim((string)($product['image'] ?? ''));
        $location = trim((string)($product['location'] ?? ''));
        $seller = trim((string)($product['farmer_name'] ?? ''));
        $negotiable = true;
        // Truth-in-advertising: the Verified badge fires only on an actual
        // verified verification record, never just because the listing is live.
        $verified = ((string)($product['farmer_verification'] ?? '')) === 'verified';

        $detailsLabel = $lang === 'sw' ? 'Maelezo' : 'Details';
        $orderLabel = $lang === 'sw' ? 'Agiza' : 'Order';
        $messageLabel = $lang === 'sw' ? 'Ujumbe' : 'Message';
        $sellerLabel = $lang === 'sw' ? 'Muuza' : 'Seller';
        $yoursLabel = $lang === 'sw' ? 'Orodha Yako' : 'Your listing';
        $manageLabel = $lang === 'sw' ? 'Simamia' : 'Manage';
        if (function_exists('t')) {
            $detailsLabel = t('mkt_view_details');
            $orderLabel = t('mkt_order_reserve');
            $messageLabel = t('mkt_message_seller');
            $sellerLabel = t('mkt_seller');
            $yoursLabel = t('mkt_your_listing');
            $manageLabel = t('mkt_manage_listing');
        }

        $url = 'produce_details.php?id=' . $id;
        $qty = (int)($product['quantity'] ?? 0);
        $isSold = (($product['status'] ?? 'available') === 'sold') || ($qty <= 0 && isset($product['quantity']));
        $html = '<article class="mkt-product-card' . ($isSold ? ' is-sold' : '') . '" aria-labelledby="mkt-product-title-' . $id . '">';
        $html .= '<a class="mkt-product-card__media" href="produce_details.php?id=' . $id . '" tabindex="-1" aria-hidden="true">';
        if ($location !== '') {
            $html .= '<span class="mkt-product-card__county">' . $h($location) . '</span>';
        }
        if ($isSold) {
            $html .= '<span class="mkt-soldout">' . $h($lang === 'sw' ? 'IMEUZWA' : 'SOLD OUT') . '</span>';
        }
        // Pre-harvest listings take bookings now, payment on harvest — say so
        // on the card so buyers understand the availability label.
        $availabilityState = (string)($product['availability'] ?? 'ready');
        if ($availabilityState === 'preharvest' && !$isSold) {
            $html .= '<span class="mkt-avail-badge">' . $h($lang === 'sw' ? 'KABLA YA MAVUNO' : 'PRE-HARVEST') . '</span>';
        }
        if ($image !== '') {
            $html .= '<img class="mkt-product-card__image" src="' . $h($image) . '" alt="" loading="lazy" decoding="async">';
        } else {
            $html .= '<span class="mkt-product-card__placeholder" aria-hidden="true"></span>';
        }
        $html .= '</a>';
        if (!$isSold) {
            $mktFavOn = !empty($product['viewer_fav']);
            $html .= '<button type="button" class="mkt-fav mkt-fav--card' . ($mktFavOn ? ' is-active' : '') . '" data-fav="' . $id . '" data-fav-on="' . ($mktFavOn ? '1' : '0') . '" aria-pressed="' . ($mktFavOn ? 'true' : 'false') . '" aria-label="' . $h($lang === 'sw' ? 'Hifadhi' : 'Save') . '"><svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true"><path d="M12 21s-7.5-4.6-10-9.3C.6 8.6 2.2 5 5.6 5c2 0 3.3 1.1 4.4 2.5h.1C11.2 6.1 12.5 5 14.4 5c3.4 0 5 3.6 3.6 6.7C19.5 16.4 12 21 12 21z"/></svg></button>';
        }
        $html .= '<div class="mkt-product-card__body">';
        // 2026-12-13 Kilimall card (user order): 2-line title, bold 16px KES
        // price + muted unit, verified/stock line, full-width Order/WhatsApp.
        $html .= '<a class="mkt-product-card__title" href="produce_details.php?id=' . $id . '" id="mkt-product-title-' . $id . '">' . $h($name) . '</a>';
        $html .= '<div class="mkt-product-card__price tnum">' . $h(vayuma_ms_kes($price));
        if ($unit !== '') {
            $html .= ' <span class="mkt-product-card__unit">/ ' . $h($unit) . '</span>';
        }
        $html .= '</div>';
        // seller & stock line: "✓ Verified Farmer • 20 bags left"
        $mktStockLine = '';
        if ($verified) {
            $mktStockLine .= '<span class="mkt-product-card__tick">' . ($lang === 'sw' ? '✓ Mkulima Aliyethibitishwa' : '✓ Verified Farmer') . '</span>';
        } elseif ($seller !== '') {
            $mktSellerId = (int)($product['farmer_id'] ?? 0);
            $mktSellerHtml = $mktSellerId > 0
                ? '<a href="marketplace_shop.php?id=' . $mktSellerId . '" style="color:inherit">' . $h($seller) . '</a>'
                : $h($seller);
            $mktStockLine .= '<span>' . $h($sellerLabel) . ': ' . $mktSellerHtml . '</span>';
        }
        if ($qty > 0) {
            $mktStockLine .= '<span>' . (int)$qty . ' ' . ($unit !== '' ? $h($unit) : ($lang === 'sw' ? 'vipimo' : 'units')) . ' left</span>';
        }
        if ($availabilityState === 'preharvest') {
            $mktStockLine .= '<span>' . $h($lang === 'sw' ? 'Inakubali bookings' : 'Accepting bookings before harvest') . '</span>';
        }
        $extraN = (int)($product['extra_photos'] ?? 0);
        if ($extraN > 0) {
            $mktStockLine .= '<span>' . ($extraN + 1) . ($lang === 'sw' ? ' picha' : ' photos') . '</span>';
        }
        if ($mktStockLine !== '') {
            $html .= '<div class="mkt-product-card__stock">' . $mktStockLine . '</div>';
        }
        $html .= '<div class="mkt-product-card__meta">';
        if ($negotiable) {
            $html .= '<span class="mkt-pill is-negotiable">' . $h($lang === 'sw' ? 'Inaweza Kubadilishwa' : 'Negotiable') . '</span>';
        }
        if ($verified) {
            $html .= '<span class="mkt-pill is-verified">' . $h($lang === 'sw' ? 'Imethibitishwa' : 'Verified') . '</span>';
        }
        $html .= '</div>';
        // full-width action button + compact secondary actions
        $html .= '<div class="mkt-product-card__actions">';
        $html .= '<a class="mkt-card-order" href="' . $url . '#request-produce">' . $h($orderLabel) . ' / WhatsApp</a>';
        $html .= '</div><div class="mkt-product-card__subactions">';
        $html .= '<a class="mkt-mini-btn" href="' . $url . '">' . $h($detailsLabel) . '</a>';
        $html .= '<a class="mkt-mini-btn" href="' . $url . '#message-seller">' . $h($messageLabel) . '</a>';
        if ($viewerId > 0 && $farmerId === $viewerId) {
            $html .= '<a class="mkt-mini-btn" href="my_produce.php">' . $h($manageLabel) . '</a>';
        }
        $html .= '</div>';
        if ($canQuote && $viewerId > 0 && function_exists('vayuma_csrf_field')) {
            $html .= '<details class="mkt-quote-fold"><summary>' . $h($lang === 'sw' ? 'Toa bei' : 'Make an offer') . '</summary>';
            $html .= '<form method="post" action="market_connect.php" class="mkt-quote-form">';
            $html .= vayuma_csrf_field();
            $html .= '<input type="hidden" name="mkt_quote" value="request">';
            $html .= '<input type="hidden" name="listing_id" value="' . $id . '">';
            $html .= '<input type="number" name="quote_price" step="0.01" min="1" required placeholder="Your price (KES)" class="mkt-quote-form__price tnum">';
            $html .= '<button type="submit" class="mkt-mini-btn" data-busy-label="Sending…">Request Quote</button>';
            $html .= '</form></details>';
        }
        $html .= '</div></article>';
        return $html;
    }
}

if (!function_exists('vayuma_ms_render_grid')) {
    /** Render one page of product cards into the store feed grid. */
    function vayuma_ms_render_grid(array $products, string $lang = 'en', int $viewerId = 0, bool $canQuote = false): string
    {
        $html = '';
        foreach ($products as $product) {
            $html .= vayuma_ms_render_card($product, $lang, $viewerId, $canQuote);
        }
        return $html;
    }
}

if (!function_exists('vayuma_ms_suggest')) {
    /** Smart search suggestions: matching categories first, then products. */
    function vayuma_ms_suggest($conn, string $q): array
    {
        $q = trim($q);
        $out = ['categories' => [], 'products' => []];
        if ($q === '') {
            return $out;
        }
        try {
            $like = '%' . $q . '%';
            $stmt = $conn->prepare('SELECT id, name, slug FROM produce_categories WHERE is_active = 1 AND name LIKE ? ORDER BY sort_order ASC LIMIT 6');
            if ($stmt) {
                $stmt->bind_param('s', $like);
                $stmt->execute();
                $res = $stmt->get_result();
                while ($res && ($row = $res->fetch_assoc())) {
                    $out['categories'][] = $row;
                }
                $stmt->close();
            }
            $stmt = $conn->prepare('SELECT id, produce_name, price_per_unit FROM produce_listings WHERE status = \'available\' AND produce_name LIKE ? ORDER BY created_at DESC LIMIT 6');
            if ($stmt) {
                $stmt->bind_param('s', $like);
                $stmt->execute();
                $res = $stmt->get_result();
                while ($res && ($row = $res->fetch_assoc())) {
                    $out['products'][] = $row;
                }
                $stmt->close();
            }
        } catch (Throwable $e) {
            // Suggestions are best-effort; the GET search always works.
        }
        return $out;
    }
}
