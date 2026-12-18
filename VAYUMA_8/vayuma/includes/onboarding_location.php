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
    $county = $get('county');
    foreach ($counties as $knownCounty) {
        if (strcasecmp($county, (string)$knownCounty) === 0) { $county = (string)$knownCounty; break; }
    }
    if ($county === '' || !in_array($county, $counties, true)) return [null, 'Select a valid county.'];
    $subCounty = $get('sub_county');
    $ward = $get('ward');
    if (mb_strlen($subCounty, 'UTF-8') > 120) return [null, 'Sub-county can be up to 120 characters.'];
    if (mb_strlen($ward, 'UTF-8') > 120) return [null, 'Ward can be up to 120 characters.'];
    if ($requiredFor !== null && $ward === '') return [null, 'Select the ward the farm is in, or use manual entry.'];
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
        'county_unit_id' => (int)($input['county_unit_id'] ?? 0) ?: null,
        'sub_county_unit_id' => (int)($input['sub_county_unit_id'] ?? 0) ?: null,
        'ward_unit_id' => (int)($input['ward_unit_id'] ?? 0) ?: null,
        'latitude' => $lat,
        'longitude' => $lon,
        'location_source' => $source,
    ], null];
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
