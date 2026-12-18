<?php
/** Structured Kenyan locations (county -> sub-county -> ward) for staff
 *  onboarding records, with ward-level coordinates for Open-Meteo weather.
 *  Optional-column aware: works before and after migration
 *  2026_12_staff_locations_weather.sql (never fatals on old schemas). */

require_once __DIR__ . '/admin_centroids.php';

/** @return array<string, bool> column presence for a table; empty = unknown */
function vayuma_onboarding_columns($conn, string $table): array
{
    static $cache = [];
    $key = $table;
    if (isset($cache[$key])) return $cache[$key];
    $out = [];
    try {
        $stmt = $conn->prepare('SHOW COLUMNS FROM ' . preg_replace('/[^a-z_]/', '', $table));
        if ($stmt && $stmt->execute()) {
            $res = $stmt->get_result();
            while ($res && ($row = $res->fetch_assoc())) $out[(string)$row['Field']] = true;
            $stmt->close();
        }
    } catch (Throwable $e) {
        $out = [];
    }
    return $cache[$key] = $out;
}

function vayuma_onboarding_has_column($conn, string $table, string $column): bool
{
    $cols = vayuma_onboarding_columns($conn, $table);
    if ($cols === []) return false;
    return !empty($cols[$column]);
}

/** Kenya bounds for GPS capture (staff stand on the farm). */
function vayuma_onboarding_gps_valid(string $latRaw, string $lonRaw): bool
{
    if (!preg_match('/^-?\d{1,2}(?:\.\d{1,7})?$/D', $latRaw) || !preg_match('/^-?\d{1,2}(?:\.\d{1,7})?$/D', $lonRaw)) return false;
    $lat = (float)$latRaw; $lon = (float)$lonRaw;
    return $lat >= -5.0 && $lat <= 5.5 && $lon >= 33.5 && $lon <= 42.0;
}

/**
 * Normalise and validate posted location fields. Ward/sub-county are optional
 * (staff may record only what they know); when present they must be plausible
 * text. Coordinates resolve GPS -> ward centroid -> sub-county centroid ->
 * county centroid, so weather always has the best available point.
 *
 * @return array{0: ?array, 1: ?string} [data, error]
 */
function vayuma_onboarding_location_input(array $input, array $counties, ?string $requiredFor = null): array
{
    $get = static fn(string $key): string => is_string($input[$key] ?? null) ? trim($input[$key]) : '';
    $countyRaw = $get('county');
    $county = function_exists('vayuma_onboarding_canonical_county')
        ? (vayuma_onboarding_canonical_county($countyRaw, $counties) ?? '')
        : $countyRaw;
    if ($county === '' || (!function_exists('vayuma_onboarding_canonical_county') && !in_array($county, $counties, true))) {
        return [null, 'Choose one of the 47 Kenyan counties from the County list.'];
    }
    $subCounty = $get('sub_county');
    $ward = $get('ward');
    if (mb_strlen($subCounty, 'UTF-8') > 120) return [null, 'Sub-county can be up to 120 characters.'];
    if (mb_strlen($ward, 'UTF-8') > 120) return [null, 'Ward can be up to 120 characters.'];
    if ($requiredFor !== null && $ward === '') return [null, 'Select the ward the farm is in, or use manual entry.'];
    $unitIds = [];
    foreach (['county_unit_id', 'sub_county_unit_id', 'ward_unit_id'] as $field) {
        $rawId = $input[$field] ?? '';
        if (!is_string($rawId) && !is_int($rawId)) return [null, 'The selected location option is malformed. Refresh the page and select the county again.'];
        $rawId = trim((string)$rawId);
        if ($rawId !== '' && !ctype_digit($rawId)) return [null, 'The selected location option is invalid. Refresh the page and select the county again.'];
        $unitIds[$field] = $rawId !== '' && (int)$rawId > 0 ? (int)$rawId : null;
    }
    $latRaw = $get('latitude');
    $lonRaw = $get('longitude');
    $source = 'catalogue';
    if ($latRaw !== '' || $lonRaw !== '') {
        if (!vayuma_onboarding_gps_valid($latRaw, $lonRaw)) return [null, 'That location is outside Kenya. Capture it again on the farm, or choose the county below.'];
        $lat = round((float)$latRaw, 7); $lon = round((float)$lonRaw, 7);
        $source = 'gps';
    } else {
        $pt = vayuma_admin_centroid($county, $subCounty, $ward);
        $lat = $pt['lat'] ?? null;
        $lon = $pt['lon'] ?? null;
        if ($pt !== null && $pt['level'] !== 'ward' && $ward === '') $source = 'catalogue';
    }
    return [[
        'county' => $county,
        'sub_county' => $subCounty !== '' ? $subCounty : null,
        'ward' => $ward !== '' ? $ward : null,
        'county_unit_id' => $unitIds['county_unit_id'],
        'sub_county_unit_id' => $unitIds['sub_county_unit_id'],
        'ward_unit_id' => $unitIds['ward_unit_id'],
        'latitude' => $lat,
        'longitude' => $lon,
        'location_source' => $source,
    ], null];
}

/** Verify posted catalogue IDs and their county ancestry against the database. Manual text entry may omit all IDs. */
function vayuma_onboarding_validate_unit_ids($conn, array $location, string $county): ?string
{
    $countyId = isset($location['county_unit_id']) ? (int)$location['county_unit_id'] : 0;
    $subId = isset($location['sub_county_unit_id']) ? (int)$location['sub_county_unit_id'] : 0;
    $wardId = isset($location['ward_unit_id']) ? (int)$location['ward_unit_id'] : 0;
    if ($countyId < 1 && $subId < 1 && $wardId < 1) return null;
    if (!function_exists('vayuma_onboarding_county_key')) require_once __DIR__ . '/onboarding_policy.php';

    $load = static function (int $id, string $type) use ($conn): ?array {
        if ($id < 1) return null;
        $stmt = $conn->prepare('SELECT id,parent_id,name FROM administrative_units WHERE id=? AND unit_type=? AND is_active=1 LIMIT 1');
        if (!$stmt) return null;
        $stmt->bind_param('is', $id, $type);
        if (!$stmt->execute()) { $stmt->close(); return null; }
        $row = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
        return $row;
    };

    $ward = $wardId > 0 ? $load($wardId, 'ward') : null;
    if ($wardId > 0 && !$ward) return 'The selected ward is no longer available. Refresh the location list and choose again.';
    $sub = $subId > 0 ? $load($subId, 'sub_county') : null;
    if ($subId > 0 && !$sub) return 'The selected sub-county is no longer available. Refresh the location list and choose again.';
    if ($subId > 0 && vayuma_onboarding_county_key((string)($location['sub_county'] ?? '')) !== vayuma_onboarding_county_key((string)$sub['name'])) return 'The sub-county name does not match the selected option. Choose it again.';
    if ($wardId > 0 && vayuma_onboarding_county_key((string)($location['ward'] ?? '')) !== vayuma_onboarding_county_key((string)$ward['name'])) return 'The ward name does not match the selected option. Choose it again.';
    if ($ward && $sub && (int)$ward['parent_id'] !== (int)$sub['id']) return 'The selected ward does not belong to the selected sub-county.';
    if ($ward && !$sub) $sub = $load((int)$ward['parent_id'], 'sub_county');
    if ($ward && !$sub) return 'The selected ward has no valid sub-county. Refresh the location list and choose again.';

    $derivedCountyId = $sub ? (int)$sub['parent_id'] : 0;
    if ($countyId > 0 && $derivedCountyId > 0 && $countyId !== $derivedCountyId) return 'The selected sub-county or ward belongs to a different county. Choose the county and location again.';
    $resolvedCountyId = $countyId > 0 ? $countyId : $derivedCountyId;
    $countyRow = $resolvedCountyId > 0 ? $load($resolvedCountyId, 'county') : null;
    if ($resolvedCountyId > 0 && (!$countyRow || $countyRow['parent_id'] !== null)) return 'The selected county is no longer available. Refresh the page and choose again.';
    if ($countyRow && vayuma_onboarding_county_key((string)$countyRow['name']) !== vayuma_onboarding_county_key($county)) {
        return 'The selected county does not match the location option. Choose the county again.';
    }
    return null;
}

/** Best weather point for a record/profile row: GPS -> ward -> sub-county -> county. */
function vayuma_onboarding_best_point(array $row): ?array
{
    $lat = $row['latitude'] ?? null; $lon = $row['longitude'] ?? null;
    if ($lat !== null && $lon !== null && is_numeric($lat) && is_numeric($lon)) {
        return ['lat' => (float)$lat, 'lon' => (float)$lon, 'level' => (string)($row['location_source'] ?? 'gps')];
    }
    $pt = vayuma_admin_centroid((string)($row['county'] ?? ''), (string)($row['sub_county'] ?? ''), (string)($row['ward'] ?? ''));
    return $pt;
}

/** Human "County › Sub-county › Ward" summary line. */
function vayuma_onboarding_location_line(array $row, callable $tr): string
{
    $parts = array_filter([
        trim((string)($row['ward'] ?? '')),
        trim((string)($row['sub_county'] ?? '')),
        trim((string)($row['county'] ?? '')) !== '' ? trim((string)($row['county'] ?? '')) : $tr('County not provided', 'Kaunti haijawekwa'),
    ]);
    return implode(' › ', $parts);
}

/** Accountability: log who changed what on an onboarding record. Never throws. */
function vayuma_onboarding_event($conn, int $recordId, ?int $actorUserId, string $action, ?string $detail = null): void
{
    try {
        $stmt = $conn->prepare('INSERT INTO onboarding_record_events (record_id,actor_user_id,action,detail) VALUES (?,?,?,?)');
        if (!$stmt) return;
        $actor = $actorUserId !== null && $actorUserId > 0 ? $actorUserId : null;
        $stmt->bind_param('iiss', $recordId, $actor, $action, $detail);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        error_log('VAYUMA onboarding event log skipped.');
    }
}
