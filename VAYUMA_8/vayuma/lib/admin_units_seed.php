<?php
/**
 * VAYUMA — keeps the official Kenyan location catalogue (administrative_units)
 * complete.
 *
 * Earlier installs only seeded the 47 counties
 * (phase1_location_foundation.sql). Every sub-county and ward request then
 * came back empty, and farm setup told farmers that "the official list is
 * unavailable", forcing manual entry.
 *
 * vayuma_admin_units_ensure() tops the table up from the bundled IEBC data in
 * config/kenya_admin_units.php: 47 counties, 290 constituencies stored as
 * sub_county, and 1,450 wards. It runs once, the first time a location list
 * is requested.
 * - Existing rows (and so the ids saved on farms) are never changed.
 * - Inserts use INSERT IGNORE on the UNIQUE key
 *   (parent_id, unit_type, normalized_name), so running it twice, or
 *   alongside database/migrations/2026_12_kenya_admin_units.sql, is harmless.
 * - It never throws. If the table is missing or the DB user cannot write,
 *   the catalogue stays as it was and the UI keeps its manual-entry fallback.
 */

const VAYUMA_ADMIN_UNITS_EXPECTED = ['county' => 47, 'sub_county' => 290, 'ward' => 1450];
const VAYUMA_ADMIN_UNITS_SOURCE = 'IEBC 2012 electoral units';

/** Must match norm() in database/tools/build_kenya_admin_units.py. */
function vayuma_admin_unit_norm(string $name): string {
    return strtolower(trim((string)preg_replace('/\s+/', ' ', $name)));
}

function vayuma_admin_unit_county_key(string $name): string {
    return (string)preg_replace('/[^a-z]/', '', strtolower($name));
}

/** @return array<string, array<string, list<string>>> */
function vayuma_admin_units_data(): array {
    static $data = null;
    if ($data === null) {
        $loaded = require __DIR__ . '/../config/kenya_admin_units.php';
        $data = is_array($loaded) ? $loaded : [];
    }
    return $data;
}

/** Active row counts per unit_type. Returns null if the table is unreadable. */
function vayuma_admin_units_counts(mysqli $conn): ?array {
    try {
        $res = $conn->query('SELECT unit_type, COUNT(*) AS n FROM administrative_units WHERE is_active=1 GROUP BY unit_type');
        if (!$res) return null;
        $counts = ['county' => 0, 'sub_county' => 0, 'ward' => 0];
        while ($row = $res->fetch_assoc()) $counts[(string)$row['unit_type']] = (int)$row['n'];
        return $counts;
    } catch (Throwable $e) {
        return null;
    }
}

function vayuma_admin_units_complete(?array $counts): bool {
    if ($counts === null) return false;
    foreach (VAYUMA_ADMIN_UNITS_EXPECTED as $type => $n) {
        if (($counts[$type] ?? 0) < $n) return false;
    }
    return true;
}

/**
 * Insert [parent_id, name] rows of one unit_type with multi-row INSERT IGNORE
 * statements, in chunks so the bind count stays small.
 */
function vayuma_admin_units_insert_rows(mysqli $conn, string $type, array $rows, int $chunk = 250): void {
    $source = VAYUMA_ADMIN_UNITS_SOURCE;
    foreach (array_chunk($rows, $chunk) as $part) {
        $placeholders = [];
        $types = '';
        $values = [];
        foreach ($part as [$parentId, $name]) {
            $placeholders[] = '(?,?,?,?,?)';
            $types .= 'issss';
            array_push($values, (int)$parentId, $type, (string)$name, vayuma_admin_unit_norm((string)$name), $source);
        }
        $stmt = $conn->prepare('INSERT IGNORE INTO administrative_units (parent_id, unit_type, name, normalized_name, source_name) VALUES ' . implode(',', $placeholders));
        if (!$stmt) continue;
        $stmt->bind_param($types, ...$values);
        $stmt->execute();
        $stmt->close();
    }
}

/** Map "parent_id|normalized_name" => id for every row of one unit_type. */
function vayuma_admin_units_index(mysqli $conn, string $type): array {
    $map = [];
    $stmt = $conn->prepare('SELECT id, parent_id, normalized_name FROM administrative_units WHERE unit_type=? AND parent_id IS NOT NULL');
    if (!$stmt) return $map;
    $stmt->bind_param('s', $type);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) $map[(int)$row['parent_id'] . '|' . (string)$row['normalized_name']] = (int)$row['id'];
    $stmt->close();
    return $map;
}

/**
 * Backfill centroid coordinates (migration 2026_12_staff_locations_weather)
 * from config/kenya_admin_centroids.php so ward-level selections resolve to
 * real points for Open-Meteo. Never throws; returns true when the latitude
 * column exists (data may still be partial).
 */
function vayuma_admin_units_backfill_coords(mysqli $conn): bool {
    static $ran = false;
    try {
        if ($ran) return true;
        $probe = $conn->query('SELECT latitude FROM administrative_units LIMIT 1');
        if (!$probe) return false;
        $probe->free();
        $ran = true;
        $pending = $conn->query('SELECT id, parent_id, unit_type, name FROM administrative_units WHERE is_active=1 AND latitude IS NULL');
        if (!$pending) return true;
        $rows = [];
        while ($row = $pending->fetch_assoc()) $rows[] = $row;
        if ($rows === []) return true;
        require_once __DIR__ . '/../includes/admin_centroids.php';
        $names = [];
        $all = $conn->query('SELECT id, parent_id, unit_type, name FROM administrative_units WHERE is_active=1');
        if ($all) while ($row = $all->fetch_assoc()) $names[(int)$row['id']] = $row;
        $upd = $conn->prepare('UPDATE administrative_units SET latitude=?, longitude=? WHERE id=? AND latitude IS NULL');
        if (!$upd) return true;
        foreach ($rows as $row) {
            $type = (string)$row['unit_type'];
            $name = (string)$row['name'];
            $parent = $names[(int)$row['parent_id']] ?? null;
            $countyName = $type === 'county' ? $name : (($names[(int)($parent['parent_id'] ?? 0)]['name'] ?? '') ?: ($parent['name'] ?? ''));
            $subName = $type === 'ward' ? (string)($parent['name'] ?? '') : ($type === 'sub_county' ? $name : '');
            $wardName = $type === 'ward' ? $name : '';
            $pt = vayuma_admin_centroid($countyName, $subName, $wardName);
            if ($pt === null) continue;
            $lat = round($pt['lat'], 7); $lon = round($pt['lon'], 7); $id = (int)$row['id'];
            $upd->bind_param('ddi', $lat, $lon, $id);
            $upd->execute();
        }
        $upd->close();
        return true;
    } catch (Throwable $e) {
        error_log('VAYUMA admin units coordinate backfill skipped.');
        return false;
    }
}

/**
 * Make sure the catalogue holds the full official list.
 * Returns true when the catalogue is complete after the call.
 */
function vayuma_admin_units_ensure(mysqli $conn): bool {
    static $done = null;
    if ($done !== null) return $done;
    $counts = vayuma_admin_units_counts($conn);
    if ($counts === null) return $done = false;
    if (vayuma_admin_units_complete($counts)) return $done = true;

    $data = vayuma_admin_units_data();
    if (!$data) return $done = false;
    $locked = false;
    try {
        // Serialise concurrent first requests. Best effort: INSERT IGNORE
        // already makes the child inserts safe if locks are unsupported.
        try {
            $lock = $conn->query("SELECT GET_LOCK('vayuma_admin_units_seed', 10) AS l");
            $locked = $lock && (int)(($lock->fetch_assoc() ?: [])['l'] ?? 0) === 1;
        } catch (Throwable $e) {
            $locked = false;
        }

        // Counties: match the existing rows by letters only (e.g. "Muranga"
        // vs "Murang'a") and add any that are missing.
        $countyIds = [];
        $res = $conn->query("SELECT id, name FROM administrative_units WHERE parent_id IS NULL AND unit_type='county'");
        if ($res) {
            while ($row = $res->fetch_assoc()) $countyIds[vayuma_admin_unit_county_key((string)$row['name'])] = (int)$row['id'];
        }
        $source = VAYUMA_ADMIN_UNITS_SOURCE;
        foreach (array_keys($data) as $countyName) {
            $key = vayuma_admin_unit_county_key((string)$countyName);
            if (isset($countyIds[$key])) continue;
            $norm = vayuma_admin_unit_norm((string)$countyName);
            $ins = $conn->prepare("INSERT INTO administrative_units (parent_id, unit_type, name, normalized_name, source_name) VALUES (NULL, 'county', ?, ?, ?)");
            if (!$ins) continue;
            $nameValue = (string)$countyName;
            $ins->bind_param('sss', $nameValue, $norm, $source);
            if ($ins->execute()) $countyIds[$key] = (int)$conn->insert_id;
            $ins->close();
        }

        // Constituencies (sub_county): one bulk read, bulk insert of the gaps.
        $subIndex = vayuma_admin_units_index($conn, 'sub_county');
        $newSubs = [];
        foreach ($data as $countyName => $constituencies) {
            $countyId = $countyIds[vayuma_admin_unit_county_key((string)$countyName)] ?? 0;
            if ($countyId < 1 || !is_array($constituencies)) continue;
            foreach (array_keys($constituencies) as $subName) {
                if (!isset($subIndex[$countyId . '|' . vayuma_admin_unit_norm((string)$subName)])) $newSubs[] = [$countyId, (string)$subName];
            }
        }
        if ($newSubs) {
            vayuma_admin_units_insert_rows($conn, 'sub_county', $newSubs);
            $subIndex = vayuma_admin_units_index($conn, 'sub_county');
        }

        // Wards: same pattern under each constituency.
        $wardIndex = vayuma_admin_units_index($conn, 'ward');
        $newWards = [];
        foreach ($data as $countyName => $constituencies) {
            $countyId = $countyIds[vayuma_admin_unit_county_key((string)$countyName)] ?? 0;
            if ($countyId < 1 || !is_array($constituencies)) continue;
            foreach ($constituencies as $subName => $wards) {
                $subId = $subIndex[$countyId . '|' . vayuma_admin_unit_norm((string)$subName)] ?? 0;
                if ($subId < 1 || !is_array($wards)) continue;
                foreach ($wards as $wardName) {
                    if (!isset($wardIndex[$subId . '|' . vayuma_admin_unit_norm((string)$wardName)])) $newWards[] = [$subId, (string)$wardName];
                }
            }
        }
        vayuma_admin_units_insert_rows($conn, 'ward', $newWards);
    } catch (Throwable $e) {
        error_log('VAYUMA location catalogue seed failed: ' . $e->getMessage());
    } finally {
        if ($locked) {
            try { $conn->query("SELECT RELEASE_LOCK('vayuma_admin_units_seed')"); } catch (Throwable $e) {}
        }
    }
    return $done = vayuma_admin_units_complete(vayuma_admin_units_counts($conn));
}
