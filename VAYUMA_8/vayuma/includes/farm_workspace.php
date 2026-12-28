<?php
/**
 * VAYUMA — Farmer workspace backend (Step 2).
 * Reusable, ownership-checked data functions for the farmer workspace.
 * Every farm-scoped query resolves ownership through farms.user_id; a farm id
 * supplied by the browser is never trusted on its own.
 * vayuma_farm_completeness() is intentionally pure (no database) so it can be
 * unit-tested without a connection (see tests/step2_tests.php).
 */
require_once __DIR__ . '/escape.php';

/** All active farms owned by a farmer, with location + crop counts in one
 * grouped query (no N+1). Returns null on database failure (distinct from
 * "no farms"), [] when the farmer has none. */
function vayuma_farmer_farms($conn, int $userId): ?array {
    if ($userId < 1) return null;
    $sql = 'SELECT f.id, f.farm_name, f.farm_size, f.farm_size_unit, f.land_tenure, f.status,
                   f.created_at, f.updated_at,
                   fl.county_id, fl.county_name, fl.sub_county_name, fl.ward_name, fl.village, fl.location_source,
                   fl.latitude, fl.longitude,
                   (SELECT COUNT(*) FROM farm_crops fc WHERE fc.farm_id = f.id) AS crop_count,
                   (SELECT fc.crop_name FROM farm_crops fc WHERE fc.farm_id = f.id AND fc.is_primary = 1 LIMIT 1) AS primary_crop,
                   (SELECT fc.production_type FROM farm_crops fc WHERE fc.farm_id = f.id AND fc.is_primary = 1 LIMIT 1) AS primary_production_type,
                   (SELECT fc.planting_date FROM farm_crops fc WHERE fc.farm_id = f.id AND fc.is_primary = 1 LIMIT 1) AS primary_planting_date,
                   (SELECT fc.establishment_date FROM farm_crops fc WHERE fc.farm_id = f.id AND fc.is_primary = 1 LIMIT 1) AS primary_establishment_date
            FROM farms f
            LEFT JOIN farm_locations fl ON fl.farm_id = f.id
            WHERE f.user_id = ? AND f.status = "active"
            ORDER BY f.id ASC';
    try {
        $stmt = $conn->prepare($sql);
        if (!$stmt) return null;
        $stmt->bind_param('i', $userId);
        if (!$stmt->execute()) { $stmt->close(); return null; }
        $res = $stmt->get_result();
        $farms = [];
        while ($row = $res->fetch_assoc()) {
            // Farmer-facing lists and selectors never show internal test tags.
            foreach (['farm_name', 'county_name', 'sub_county_name', 'ward_name', 'village'] as $labelKey) {
                if (isset($row[$labelKey]) && is_string($row[$labelKey])) {
                    $row[$labelKey] = vayuma_display_label($row[$labelKey], $labelKey === 'farm_name' ? 'Farm ' . (int)$row['id'] : '') ?: null;
                }
            }
            $farms[] = $row;
        }
        $stmt->close();
        return $farms;
    } catch (Throwable $e) {
        error_log('VAYUMA farm list unavailable.');
        return null;
    }
}

/** Session-bound optimistic version for a loaded farm location form. */
function vayuma_farm_location_signature(int $farmId, int $userId, ?array $location, string $csrf): string {
    if ($farmId < 1 || $userId < 1 || $csrf === '') return '';
    $fields = ['county_id', 'sub_county_id', 'ward_id', 'county_name', 'sub_county_name', 'ward_name', 'village', 'latitude', 'longitude', 'location_source', 'updated_at'];
    $snapshot = ['farm_id' => $farmId, 'user_id' => $userId];
    foreach ($fields as $field) $snapshot[$field] = $location[$field] ?? null;
    return hash_hmac('sha256', (string)json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $csrf);
}

/** One farm only if it belongs to this farmer. Includes its location row. */
function vayuma_owned_farm($conn, int $farmId, int $userId): ?array {
    if ($farmId < 1 || $userId < 1) return null;
    try {
        $stmt = $conn->prepare('SELECT id, user_id, farm_name, farm_size, farm_size_unit, land_tenure, status, created_at, updated_at FROM farms WHERE id=? AND user_id=? AND status="active" LIMIT 1');
        if (!$stmt) return null;
        $stmt->bind_param('ii', $farmId, $userId);
        $stmt->execute();
        $farm = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$farm) return null;
        $loc = $conn->prepare('SELECT farm_id, county_id, sub_county_id, ward_id, county_name, sub_county_name, ward_name, village, latitude, longitude, location_source, updated_at FROM farm_locations WHERE farm_id=? LIMIT 1');
        if ($loc) {
            $loc->bind_param('i', $farmId);
            $loc->execute();
            $farm['location'] = $loc->get_result()->fetch_assoc() ?: null;
            $loc->close();
        } else {
            $farm['location'] = null;
        }
        return $farm;
    } catch (Throwable $e) {
        error_log('VAYUMA farm lookup unavailable.');
        return null;
    }
}

/** Crops recorded on an owned farm (ownership already verified by caller). */
function vayuma_farm_crops($conn, int $farmId): array {
    if ($farmId < 1) return [];
    try {
        /* current_stage is the farmer-confirmed lifecycle stage; it feeds the
           Intelligence Engine. Fall back to the legacy column list when the
           column has not been migrated yet, so crops still load. */
        $base = 'SELECT id, crop_name, crop_category, production_type, is_primary, planting_date, plantation_type, establishment_date, variety, acreage, harvest_start, harvest_end, target_yield, target_yield_unit, ';
        $tail = ' FROM farm_crops WHERE farm_id=? ORDER BY is_primary DESC, id ASC';
        /* The lock column is read only when the migration has added it (read-only
           information_schema check). The stage columns are always selected, so a
           deployment that has not run the migration still shows every stage. */
        if (!function_exists('vayuma_crop_stage_lock_select')) require_once __DIR__ . '/../lib/crop_stage_service.php';
        $stmt = $conn->prepare($base . 'current_stage, stage_updated_at' . vayuma_crop_stage_lock_select($conn) . ', created_at' . $tail);
        if (!$stmt) return [];
        $stmt->bind_param('i', $farmId);
        $stmt->execute();
        $res = $stmt->get_result();
        $crops = [];
        while ($row = $res->fetch_assoc()) $crops[] = $row;
        $stmt->close();
        return $crops;
    } catch (Throwable $e) {
        error_log('VAYUMA farm crops unavailable.');
        return [];
    }
}

/** All enterprises across a farmer's farms, each associated with its farm.
 * Bounded query; ownership enforced through the farms join. */
function vayuma_farmer_enterprises($conn, int $userId, ?int $farmId = null, int $limit = 200): array {
    if ($userId < 1) return [];
    $sql = 'SELECT fc.id, fc.farm_id, fc.crop_name, fc.crop_category, fc.production_type, fc.is_primary,
                   fc.planting_date, fc.plantation_type, fc.establishment_date,
                   f.farm_name, f.farm_size_unit
            FROM farm_crops fc
            INNER JOIN farms f ON f.id = fc.farm_id AND f.user_id = ? AND f.status = "active"';
    $types = 'i';
    $vals = [$userId];
    if ($farmId !== null && $farmId > 0) {
        $sql .= ' WHERE fc.farm_id = ?';
        $types .= 'i';
        $vals[] = $farmId;
    }
    $sql .= ' ORDER BY f.id ASC, fc.is_primary DESC, fc.id ASC LIMIT ' . max(1, min(500, $limit));
    try {
        $stmt = $conn->prepare($sql);
        if (!$stmt) return [];
        $stmt->bind_param($types, ...$vals);
        $stmt->execute();
        $res = $stmt->get_result();
        $rows = [];
        while ($row = $res->fetch_assoc()) $rows[] = $row;
        $stmt->close();
        return $rows;
    } catch (Throwable $e) {
        error_log('VAYUMA enterprise list unavailable.');
        return [];
    }
}

/**
 * Farm profile completeness — pure function, real saved data only.
 * This is a profile completeness indicator, NOT a productivity or health score.
 * Criteria (each maps to the page where the farmer can complete it):
 *   1. Farm identity recorded (farm_name)
 *   2. Farm size recorded (farm_size > 0)
 *   3. Farm location recorded (catalogue county or labelled manual county)
 *   4. Primary agricultural enterprise recorded
 *   5. Planting or establishment date recorded for the primary enterprise
 *   6. Agronomic data consent recorded
 */
function vayuma_farm_completeness(?array $farm, ?array $location, array $crops, ?array $progress): array {
    $items = [
        ['key' => 'identity', 'label' => 'Farm identity recorded'],
        ['key' => 'size', 'label' => 'Farm size recorded'],
        ['key' => 'location', 'label' => 'Farm location recorded'],
        ['key' => 'primary', 'label' => 'Primary crop or livestock recorded'],
        ['key' => 'date', 'label' => 'Planting or establishment date recorded'],
        ['key' => 'consent', 'label' => 'Agronomic data consent recorded'],
    ];
    $primary = null;
    foreach ($crops as $c) { if ((int)($c['is_primary'] ?? 0) === 1) { $primary = $c; break; } }
    $identityDone = $farm !== null && trim((string)($farm['farm_name'] ?? '')) !== '';
    $sizeDone = $farm !== null && isset($farm['farm_size']) && $farm['farm_size'] !== null && (float)$farm['farm_size'] > 0;
    $hasCounty = (int)($location['county_id'] ?? 0) > 0 || trim((string)($location['county_name'] ?? '')) !== '';
    $lat = $location['latitude'] ?? null;
    $lon = $location['longitude'] ?? null;
    $hasGps = is_numeric($lat) && is_numeric($lon)
        && (float)$lat >= -5.1 && (float)$lat <= 5.7
        && (float)$lon >= 33.4 && (float)$lon <= 42.1;
    if ($hasGps && function_exists('vayuma_kenya_coordinates_valid')) {
        $hasGps = vayuma_kenya_coordinates_valid($lat, $lon);
    }
    // A valid farm pin is a recorded location even when the farmer has not
    // finished selecting the county hierarchy; this also unlocks farm weather.
    $locationDone = $location !== null && ($hasCounty || $hasGps);
    $primaryDone = $primary !== null && trim((string)($primary['crop_name'] ?? '')) !== '';
    $dateDone = $primaryDone && (
        !empty($primary['planting_date']) || !empty($primary['establishment_date'])
    );
    $consentDone = $progress !== null && !empty($progress['agronomic_consent_at']);
    $doneMap = ['identity' => $identityDone, 'size' => $sizeDone, 'location' => $locationDone,
        'primary' => $primaryDone, 'date' => $dateDone, 'consent' => $consentDone];
    $farmId = (int)($farm['id'] ?? 0);
    $hrefs = [
        'identity' => 'farm_edit.php' . ($farmId ? '?id=' . $farmId : ''),
        'size' => 'farm_edit.php' . ($farmId ? '?id=' . $farmId : ''),
        'location' => 'farm_edit.php' . ($farmId ? '?id=' . $farmId . '#gpsCardSection' : ''),
        'primary' => 'crops_enterprises.php' . ($farmId ? '?farm_id=' . $farmId : ''),
        'date' => 'crops_enterprises.php' . ($farmId ? '?farm_id=' . $farmId : ''),
        'consent' => $farmId ? 'farm_setup.php?step=baseline&farm_id=' . $farmId : 'farm_setup.php?step=identity&start=1',
    ];
    $doneCount = 0;
    $out = [];
    foreach ($items as $item) {
        $done = (bool)$doneMap[$item['key']];
        if ($done) $doneCount++;
        $out[] = $item + ['done' => $done, 'href' => $done ? '' : $hrefs[$item['key']]];
    }
    return ['percent' => (int)round($doneCount / count($items) * 100), 'done_count' => $doneCount,
        'total' => count($items), 'items' => $out];
}

/** Genuine recent farm activity across the farmer's farms (bounded query).
 * Only rows actually recorded by real actions are returned — never synthesised. */
function vayuma_recent_farm_activities($conn, int $userId, int $limit = 8): array {
    if ($userId < 1) return [];
    $limit = max(1, min(50, $limit));
    try {
        $stmt = $conn->prepare(
            'SELECT fa.id, fa.farm_id, fa.activity_type, fa.description, fa.activity_date, fa.created_at, f.farm_name
             FROM farm_activities fa
             INNER JOIN farms f ON f.id = fa.farm_id AND f.user_id = ? AND f.status = "active"
             ORDER BY fa.id DESC LIMIT ' . $limit
        );
        if (!$stmt) return [];
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $res = $stmt->get_result();
        $rows = [];
        while ($row = $res->fetch_assoc()) $rows[] = $row;
        $stmt->close();
        return $rows;
    } catch (Throwable $e) {
        error_log('VAYUMA farm activity unavailable.');
        return [];
    }
}

/** Record one genuine farm activity row. Best-effort: a logging failure never
 * blocks the farmer's actual save. */
function vayuma_farm_activity_log($conn, int $farmId, int $userId, string $type, string $description): bool {
    if ($farmId < 1 || $userId < 1 || $type === '') return false;
    try {
        // Ownership guard: only log against farms this user really owns.
        $own = $conn->prepare('SELECT id FROM farms WHERE id=? AND user_id=? LIMIT 1');
        if (!$own) return false;
        $own->bind_param('ii', $farmId, $userId);
        $own->execute();
        $ok = (bool)$own->get_result()->fetch_assoc();
        $own->close();
        if (!$ok) return false;
        $stmt = $conn->prepare('INSERT INTO farm_activities (farm_id, user_id, activity_type, description) VALUES (?,?,?,?)');
        if (!$stmt) return false;
        $desc = mb_substr($description, 0, 255, 'UTF-8');
        $stmt->bind_param('iiss', $farmId, $userId, $type, $desc);
        $done = $stmt->execute();
        $stmt->close();
        return $done;
    } catch (Throwable $e) {
        error_log('VAYUMA farm activity log skipped.');
        return false;
    }
}

/** Consistent SVG sprite icon for an enterprise (no misleading photos). */
function vayuma_enterprise_icon(string $cropName, string $category = 'crop'): string {
    static $map = [
        'maize' => 'maize', 'banana' => 'banana', 'tomato' => 'tomato',
        'dairy cattle' => 'dairy', 'poultry (chickens)' => 'poultry', 'chicken' => 'chicken',
        'goats' => 'goat', 'sheep' => 'sheep', 'pigs' => 'pig', 'rabbits' => 'rabbit',
        'beekeeping (honey)' => 'honey', 'fish farming (aquaculture)' => 'fish',
        'apple' => 'apple',
    ];
    $fruitTrees = ['avocado', 'mango', 'macadamia', 'passion fruit', 'pawpaw', 'citrus', 'coconut', 'cashew', 'guava', 'pineapple', 'watermelon', 'pumpkin', 'butternut', 'cucumber'];
    $key = strtolower(trim($cropName));
    if (isset($map[$key])) return $map[$key];
    foreach ($fruitTrees as $f) { if (strpos($key, $f) !== false) return 'fruits'; }
    if (strpos($key, 'kale') !== false || strpos($key, 'cabbage') !== false || strpos($key, 'spinach') !== false || strpos($key, 'herb') !== false) return 'herbs';
    if ($key === 'tea' || $key === 'coffee') return 'crops';
    return $category === 'livestock' ? 'livestock' : 'crops';
}

/** Human label for an activity type. */
function vayuma_activity_label(string $type): string {
    $labels = [
        'farm_registered' => 'Farm registered',
        'farm_details_updated' => 'Farm details updated',
        'farm_location_updated' => 'Farm location updated',
        'enterprise_added' => 'Enterprise added',
        'enterprise_removed' => 'Enterprise removed',
        'primary_enterprise_set' => 'Primary enterprise set',
        'scouting' => 'Scouting',
    ];
    return $labels[$type] ?? ucfirst(str_replace('_', ' ', $type));
}

/** Clean activity detail text without repeating the activity type label prefix. */
function vayuma_activity_detail(string $type, ?string $description): string {
    $desc = trim((string)$description);
    if ($desc === '') return '';
    $label = vayuma_activity_label($type);
    if ($label !== '') {
        if (strcasecmp($desc, $label) === 0) return '';
        $pattern = '/^' . preg_quote($label, '/') . '\s*[:\-–—]\s*/i';
        $stripped = preg_replace($pattern, '', $desc, 1);
        if (is_string($stripped)) $desc = trim($stripped);
    }
    return $desc;
}
