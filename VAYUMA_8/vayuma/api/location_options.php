<?php
// GET /api/location_options.php?type=county
// GET /api/location_options.php?type=sub_county&parent_id=...
// GET /api/location_options.php?type=ward&parent_id=...
// GET /api/location_options.php?resolve=1&lat=...&lon=...
//   -> nearest Kenyan ward/sub-county/county for captured farm coordinates.
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/admin_units_seed.php';
require_once __DIR__ . '/../includes/onboarding_location.php';

// Smart Kenyan coordinate recognition (2026-12-12): recorded coordinates map
// to the nearest known ward (then sub-county, then county) so the Maps choice
// can populate the admin fields. Manual entry stays as the fallback.
if (($_GET['resolve'] ?? '') === '1') {
    $latRaw = is_string($_GET['lat'] ?? null) ? trim($_GET['lat']) : '';
    $lonRaw = is_string($_GET['lon'] ?? null) ? trim($_GET['lon']) : '';
    if (!vayuma_onboarding_gps_valid($latRaw, $lonRaw)) {
        echo json_encode(['success' => true, 'matched' => false, 'message' => 'Outside Kenya. Type the county, sub-county and ward manually.']);
        exit;
    }
    vayuma_admin_units_ensure($conn);
    vayuma_admin_units_backfill_coords($conn);
    $lat = (float)$latRaw; $lon = (float)$lonRaw;
    $rows = [];
    $res = $conn->query("SELECT id, name, unit_type, parent_id, latitude, longitude FROM administrative_units WHERE is_active=1 AND latitude IS NOT NULL AND longitude IS NOT NULL AND unit_type IN ('ward','sub_county','county')");
    if ($res) { while ($r = $res->fetch_assoc()) $rows[] = $r; }
    // Squared degree distance is accurate enough within Kenya (cos ~1 near the
    // equator); weight longitude lightly by the mean latitude cosine.
    $cos = max(0.8, cos(deg2rad($lat)));
    $nearestByType = [];
    foreach ($rows as $r) {
        $dLat = ((float)$r['latitude']) - $lat;
        $dLon = (((float)$r['longitude']) - $lon) * $cos;
        $score = $dLat * $dLat + $dLon * $dLon;
        $type = (string)$r['unit_type'];
        if (!isset($nearestByType[$type]) || $score < $nearestByType[$type]['score']) {
            $nearestByType[$type] = ['score' => $score, 'row' => $r];
        }
    }
    // ~0.35 degrees (~35 km): beyond that there is no meaningful ward match.
    // Prefer the nearest ward whenever one is available in range. A county
    // centroid can be closer than its wards and must not prevent the more
    // useful county → sub-county → ward chain from being filled.
    $best = null;
    foreach (['ward', 'sub_county', 'county'] as $preferredType) {
        if (isset($nearestByType[$preferredType]) && $nearestByType[$preferredType]['score'] <= 0.1225) {
            $best = $nearestByType[$preferredType];
            break;
        }
    }
    if ($best === null) {
        echo json_encode(['success' => true, 'matched' => false, 'message' => 'No Kenyan ward matches these coordinates. Type the county, sub-county and ward manually.']);
        exit;
    }
    $byId = [];
    foreach ($rows as $r) $byId[(int)$r['id']] = $r;
    $node = $best['row'];
    $ward = $node['unit_type'] === 'ward' ? $node : null;
    $sub = $node['unit_type'] === 'sub_county' ? $node : ($ward ? ($byId[(int)$ward['parent_id']] ?? null) : null);
    if ($sub && ($sub['unit_type'] ?? '') !== 'sub_county') $sub = null;
    $county = $node['unit_type'] === 'county' ? $node : (($sub ? ($byId[(int)$sub['parent_id']] ?? null) : ($ward ? ($byId[(int)$ward['parent_id']] ?? null) : null)));
    if ($county && ($county['unit_type'] ?? '') !== 'county') $county = null;
    echo json_encode([
        'success' => true,
        'matched' => true,
        'county' => $county['name'] ?? '',
        'county_unit_id' => $county ? (int)$county['id'] : 0,
        'sub_county' => $sub['name'] ?? '',
        'sub_county_unit_id' => $sub ? (int)$sub['id'] : 0,
        'ward' => $ward['name'] ?? '',
        'ward_unit_id' => $ward ? (int)$ward['id'] : 0,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$type = $_GET['type'] ?? '';
$parentId = isset($_GET['parent_id']) ? (int)$_GET['parent_id'] : 0;

if (!in_array($type, ['county', 'sub_county', 'ward'], true)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid location type.']);
    exit;
}

// Fill in any missing sub-counties/wards from the bundled IEBC list (one-time),
// then backfill ward centroids for weather.
vayuma_admin_units_ensure($conn);
$coordsReady = vayuma_admin_units_backfill_coords($conn);
$coordCols = $coordsReady ? ', latitude, longitude' : '';

if ($type === 'county') {
    $stmt = $conn->prepare("SELECT id, name$coordCols FROM administrative_units WHERE unit_type='county' AND parent_id IS NULL AND is_active=1 ORDER BY name");
} else {
    if ($parentId < 1) {
        echo json_encode(['success' => true, 'items' => []]);
        exit;
    }
    $expectedParentType = $type === 'sub_county' ? 'county' : 'sub_county';
    $check = $conn->prepare("SELECT id FROM administrative_units WHERE id=? AND unit_type=? AND is_active=1");
    $check->bind_param('is', $parentId, $expectedParentType);
    $check->execute();
    if (!$check->get_result()->fetch_assoc()) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid parent location.']);
        exit;
    }
    $stmt = $conn->prepare("SELECT id, name$coordCols FROM administrative_units WHERE unit_type=? AND parent_id=? AND is_active=1 ORDER BY name");
    $stmt->bind_param('si', $type, $parentId);
}
if (!$stmt || !$stmt->execute()) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Unable to load locations.']);
    exit;
}
$result = $stmt->get_result();
$items = [];
while ($row = $result->fetch_assoc()) {
    $item = ['id' => (int)$row['id'], 'name' => $row['name']];
    if (isset($row['latitude'], $row['longitude']) && is_numeric($row['latitude']) && is_numeric($row['longitude'])) {
        $item['lat'] = (float)$row['latitude'];
        $item['lon'] = (float)$row['longitude'];
    }
    $items[] = $item;
}
echo json_encode(['success' => true, 'items' => $items], JSON_UNESCAPED_UNICODE);
