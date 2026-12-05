<?php
/**
 * VAYUMA — Registered-farm location resolver for preference AI + weather.
 *
 * Priority (never live browser GPS, never a permission prompt):
 *   1. Registered farm — prefs.farm_id when owned, otherwise the primary farm
 *      (oldest active farm). Saved latitude/longitude first; otherwise the
 *      farm's county centroid; otherwise its stored region_code anchor.
 *   2. The farmer's preference override (county, then region).
 *   3. Default Kiambu / Central Highlands — ALWAYS flagged is_fallback.
 *
 * The farm location lives in farm_locations (farms_core.sql): county_name,
 * sub_county_name, ward_name, latitude, longitude, plus region_code from the
 * 2026_11 migration. Every read tolerates a missing region_code column.
 */

require_once __DIR__ . '/ai_preferences.php';

/** The farmer's active farms (id, name), oldest first. */
function vayuma_fls_farms(mysqli $conn, int $userId): array
{
    try {
        $stmt = $conn->prepare('SELECT id, farm_name FROM farms WHERE user_id=? AND status="active" ORDER BY id ASC');
        if (!$stmt) return [];
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    } catch (Throwable $e) {
        error_log('VAYUMA farm list unavailable: ' . get_class($e));
        return [];
    }
}

/** farm_locations row for a farm (with region_code when the column exists). */
function vayuma_fls_location_row(mysqli $conn, int $farmId): ?array
{
    $base = 'SELECT county_id, county_name, sub_county_name, ward_name, village, latitude, longitude, location_source';
    foreach ([', region_code', ''] as $extra) {
        try {
            $stmt = $conn->prepare($base . $extra . ' FROM farm_locations WHERE farm_id=? LIMIT 1');
            if (!$stmt) continue;
            $stmt->bind_param('i', $farmId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            return $row ?: null;
        } catch (Throwable $e) {
            continue;
        }
    }
    return null;
}

/** County name for an administrative_units id (farm_locations.county_id). */
function vayuma_fls_admin_county(mysqli $conn, int $countyId): string
{
    if ($countyId < 1) return '';
    try {
        $stmt = $conn->prepare("SELECT name FROM administrative_units WHERE id=? AND unit_type='county' LIMIT 1");
        if (!$stmt) return '';
        $stmt->bind_param('i', $countyId);
        $stmt->execute();
        $name = (string)($stmt->get_result()->fetch_assoc()['name'] ?? '');
        $stmt->close();
        return $name;
    } catch (Throwable $e) {
        return '';
    }
}

/** Remember a resolved region_code on the farm (only when empty). Never throws. */
function vayuma_fls_store_region_code(mysqli $conn, int $farmId, string $regionCode): void
{
    if ($farmId < 1 || !isset(vayuma_aip_regions()['regions'][$regionCode])) return;
    try {
        $stmt = $conn->prepare('UPDATE farm_locations SET region_code=? WHERE farm_id=? AND (region_code IS NULL OR region_code="")');
        if ($stmt) {
            $stmt->bind_param('si', $regionCode, $farmId);
            $stmt->execute();
            $stmt->close();
        }
    } catch (Throwable $e) {
        // Column not migrated yet: the code is derived again next time.
    }
}

/** Region anchor point (anchor county centroid). */
function vayuma_fls_region_anchor(string $regionCode): ?array
{
    $region = vayuma_aip_regions()['regions'][$regionCode] ?? null;
    if (!$region) return null;
    $c = vayuma_county_centroid((string)$region['anchor']);
    return $c ? ['lat' => (float)$c['lat'], 'lon' => (float)$c['lon'], 'county' => vayuma_aip_canonical_county($c['name']) ?? $c['name']] : null;
}

/**
 * Resolve the weather location for a farmer. Returns:
 *   source              farm_coordinates|farm_county|farm_region|preference_county|preference_region|default_fallback
 *   farm_id, farm_name  registered farm used (null when none)
 *   lat, lon            point used for the forecast
 *   county, sub_county, ward, region_code, region_label
 *   stored_coordinates  true only for saved farm coordinates
 *   approximate         true for every centroid/anchor point
 *   is_fallback         true for the default region
 *   live_gps_required   always false (documented contract)
 *   missing             data that would improve precision (keys)
 *   label               localised human summary
 */
function vayuma_fls_resolve(mysqli $conn, int $userId, array $prefs, ?string $lang = null): array
{
    $lang = vayuma_aip_lang($lang);
    $farms = vayuma_fls_farms($conn, $userId);
    $farm = null;
    if (!empty($prefs['farm_id'])) {
        foreach ($farms as $f) if ((int)$f['id'] === (int)$prefs['farm_id']) $farm = $f;
    }
    if ($farm === null && $farms) $farm = $farms[0];

    $out = [
        'source' => 'default_fallback', 'farm_id' => $farm ? (int)$farm['id'] : null,
        'farm_name' => $farm ? (string)$farm['farm_name'] : null,
        'lat' => null, 'lon' => null, 'county' => null, 'sub_county' => null, 'ward' => null,
        'region_code' => null, 'region_label' => '', 'stored_coordinates' => false,
        'approximate' => true, 'is_fallback' => false, 'live_gps_required' => false,
        'missing' => [], 'label' => '',
    ];
    if (!$farm) $out['missing'][] = 'farm';

    if ($farm) {
        $loc = vayuma_fls_location_row($conn, (int)$farm['id']);
        $county = trim((string)($loc['county_name'] ?? ''));
        if ($county === '' && !empty($loc['county_id'])) $county = vayuma_fls_admin_county($conn, (int)$loc['county_id']);
        $out['county'] = $county !== '' ? (vayuma_aip_canonical_county($county) ?? $county) : null;
        $out['sub_county'] = trim((string)($loc['sub_county_name'] ?? '')) ?: null;
        $out['ward'] = trim((string)($loc['ward_name'] ?? '')) ?: null;
        $storedRegion = (string)($loc['region_code'] ?? '');
        $regionCode = vayuma_aip_region_for_county($out['county'])
            ?? (isset(vayuma_aip_regions()['regions'][$storedRegion]) ? $storedRegion : null);
        $lat = isset($loc['latitude']) && is_numeric($loc['latitude']) ? (float)$loc['latitude'] : null;
        $lon = isset($loc['longitude']) && is_numeric($loc['longitude']) ? (float)$loc['longitude'] : null;
        $coordsOk = $lat !== null && $lon !== null && vayuma_kenya_coordinates_valid($lat, $lon);
        if ($coordsOk && $regionCode === null) {
            $near = vayuma_nearest_county($lat, $lon);
            if ($near) {
                $out['county'] = $out['county'] ?? $near['name'];
                $regionCode = vayuma_aip_region_for_county($near['name']);
            }
        }
        if ($coordsOk) {
            $out = array_merge($out, ['source' => 'farm_coordinates', 'lat' => round($lat, 6), 'lon' => round($lon, 6), 'stored_coordinates' => true, 'approximate' => false]);
        } else {
            $out['missing'][] = 'coordinates';
            $centroid = $out['county'] ? vayuma_county_centroid($out['county']) : null;
            if ($centroid) {
                $out = array_merge($out, ['source' => 'farm_county', 'lat' => (float)$centroid['lat'], 'lon' => (float)$centroid['lon']]);
            } elseif ($regionCode && ($anchor = vayuma_fls_region_anchor($regionCode))) {
                $out = array_merge($out, ['source' => 'farm_region', 'lat' => $anchor['lat'], 'lon' => $anchor['lon']]);
            }
        }
        $out['region_code'] = $regionCode;
        if ($regionCode && $storedRegion === '') vayuma_fls_store_region_code($conn, (int)$farm['id'], $regionCode);
    }

    if ($out['lat'] === null && !empty($prefs['county_override'])) {
        $c = vayuma_county_centroid((string)$prefs['county_override']);
        if ($c) {
            $out = array_merge($out, ['source' => 'preference_county', 'lat' => (float)$c['lat'], 'lon' => (float)$c['lon'],
                'county' => (string)$prefs['county_override'], 'region_code' => vayuma_aip_region_for_county((string)$prefs['county_override'])]);
        }
    }
    if ($out['lat'] === null && !empty($prefs['region_override']) && ($anchor = vayuma_fls_region_anchor((string)$prefs['region_override']))) {
        $out = array_merge($out, ['source' => 'preference_region', 'lat' => $anchor['lat'], 'lon' => $anchor['lon'],
            'county' => $out['county'] ?? $anchor['county'], 'region_code' => (string)$prefs['region_override']]);
    }
    if ($out['lat'] === null) {
        $default = vayuma_aip_regions()['default'];
        $c = vayuma_county_centroid((string)$default['county']);
        $out = array_merge($out, ['source' => 'default_fallback', 'is_fallback' => true,
            'lat' => $c ? (float)$c['lat'] : -1.1714, 'lon' => $c ? (float)$c['lon'] : 36.8356,
            'county' => (string)$default['county'], 'region_code' => (string)$default['region_code']]);
    }

    $out['region_label'] = vayuma_aip_region_label($out['region_code'], $lang);
    $out['label'] = vayuma_fls_label($out, $lang);
    return $out;
}

/** Localised one-line summary, e.g. "Saved farm coordinates · Kiambu, Central Highlands". */
function vayuma_fls_label(array $loc, ?string $lang = null): string
{
    $keys = [
        'farm_coordinates' => 'aip_loc_farm_coordinates', 'farm_county' => 'aip_loc_farm_county',
        'farm_region' => 'aip_loc_farm_region', 'preference_county' => 'aip_loc_pref_county',
        'preference_region' => 'aip_loc_pref_region', 'default_fallback' => 'aip_loc_default',
    ];
    require_once __DIR__ . '/../includes/escape.php';
    $place = implode(', ', array_filter(array_map('vayuma_display_label', [$loc['ward'] ?? null, $loc['county'] ?? null, $loc['region_label'] ?? null])));
    $head = vayuma_aip_tr($keys[$loc['source']] ?? 'aip_loc_default', $lang);
    return $place !== '' ? $head . ' · ' . $place : $head;
}

/** Canonical one-line farm location summary for a farmer's primary farm.
 * Single source of truth is farm_locations via vayuma_fls_resolve(); never
 * live GPS. Falls back to free-text farmer_profiles.farm_location only when
 * the canonical table has nothing. Returns:
 *   ['county'=>?,'sub_county'=>?,'ward'=>?,'lat'=>?,'lon'=>?,'source'=>?,
 *    'label'=>?,'approximate'=>bool,'missing'=>[]]
 * Every consumer of farm location should call this instead of querying
 * farmer_profiles directly — that removes the redundant parallel location
 * collection across crop_calendar, crop_opportunities and weather widgets.
 */
function vayuma_fls_farm_location_summary(mysqli $conn, int $userId): array
{
    $out = [
        'county' => null, 'sub_county' => null, 'ward' => null,
        'lat' => null, 'lon' => null, 'source' => 'none',
        'label' => '', 'approximate' => true, 'missing' => [],
    ];
    $resolved = vayuma_fls_resolve($conn, $userId, []);
    $out['county'] = $resolved['county'] ?? null;
    $out['sub_county'] = $resolved['sub_county'] ?? null;
    $out['ward'] = $resolved['ward'] ?? null;
    $out['lat'] = $resolved['lat'] ?? null;
    $out['lon'] = $resolved['lon'] ?? null;
    $out['source'] = $resolved['source'] ?? 'none';
    $out['approximate'] = (bool)($resolved['approximate'] ?? true);
    $out['label'] = (string)($resolved['label'] ?? '');
    if ($out['lat'] === null || $out['lon'] === null) $out['missing'][] = 'coordinates';
    if ($out['county'] === null) $out['missing'][] = 'county';
    // Fallback: free-text farmer_profiles.farm_location (older entries).
    if ($out['county'] === null) {
        try {
            $stmt = $conn->prepare(
                'SELECT county, sub_county, farm_location FROM farmer_profiles WHERE user_id=? LIMIT 1');
            if ($stmt) {
                $stmt->bind_param('i', $userId);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ($row) {
                    if ($out['county'] === null && trim((string)($row['county'] ?? '')) !== '') {
                        $out['county'] = trim((string)$row['county']);
                        $out['source'] = 'profile_text';
                    }
                    if ($out['sub_county'] === null && trim((string)($row['sub_county'] ?? '')) !== '') {
                        $out['sub_county'] = trim((string)$row['sub_county']);
                    }
                    if (trim((string)($row['farm_location'] ?? '')) !== '') {
                        $out['label'] = trim((string)$row['farm_location']);
                    }
                }
            }
        } catch (Throwable $e) {
            // table may not exist yet; keep the canonical result only
        }
    }
    return $out;
}
