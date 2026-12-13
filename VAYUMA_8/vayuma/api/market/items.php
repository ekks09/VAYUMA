<?php
/**
 * VAYUMA Agri Store — cart item lookup (2026-12-13 online-store build).
 * GET ids=1,2,3 (max 40) -> the live price/stock for those listings, in the
 * same {ok,data|error} envelope as the rest of the store API. Columns match
 * the verified produce_listings schema exactly (no inventing columns).
 * Public read: no seller phones or emails are ever included.
 */
declare(strict_types=1);
require __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../lib/market_api.php';

vayuma_mp_method('GET');

$idsRaw = trim((string)($_GET['ids'] ?? ''));
$ids = [];
foreach (explode(',', $idsRaw) as $chunk) {
    $n = (int)trim($chunk);
    if ($n > 0) $ids[$n] = $n; // de-dupe
    if (count($ids) > 40) vayuma_mp_fail('validation', 'Too many items requested (max 40).', 422);
}
if (!$ids) vayuma_mp_fail('validation', 'Pass listing ids as ?ids=1,2,3.', 422);

$ph = implode(',', array_fill(0, count($ids), '?'));
$sql = "SELECT pl.id, pl.produce_name, pl.category, pl.quantity, pl.unit,
               pl.price_per_unit, pl.location, pl.image, pl.status, pl.created_at,
               u.full_name AS farmer_name, COALESCE(mm.min_order_qty, 1) AS min_order_qty
        FROM produce_listings pl
        LEFT JOIN users u ON u.id = pl.farmer_id
        LEFT JOIN mp_listing_meta mm ON mm.listing_id = pl.id
        WHERE pl.id IN ($ph) AND pl.status = 'available'";
$stmt = $conn->prepare($sql);
if (!$stmt) vayuma_mp_fail('migrate', 'Store database setup is required.', 503);
$stmt->bind_param(str_repeat('i', count($ids)), ...array_values($ids));
$stmt->execute();
$res = $stmt->get_result();
$items = [];
while ($row = $res->fetch_assoc()) {
    $items[] = [
        'id' => (int)$row['id'],
        'produce_name' => (string)$row['produce_name'],
        'category' => (string)$row['category'],
        'quantity' => (float)$row['quantity'],
        'unit' => (string)$row['unit'],
        'price_per_unit' => (float)$row['price_per_unit'],
        'location' => (string)$row['location'],
        'image' => (string)($row['image'] ?? ''),
        'farmer_name' => (string)($row['farmer_name'] ?? ''),
        'min_order_qty' => (float)$row['min_order_qty'],
    ];
}
$stmt->close();
vayuma_mp_json(true, ['items' => $items]);
