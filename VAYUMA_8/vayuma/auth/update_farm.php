<?php
/**
 * VAYUMA — Farm profile edit handler (Step 2).
 * Updates farm identity and location for an OWNED farm only. Server-side
 * validation, CSRF, idempotent upserts, labelled manual-location fallback.
 */
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/farm_setup_catalogue.php';
require_once __DIR__ . '/../includes/farm_workspace.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { header('Location: ../my_farms.php'); exit; }
if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) { header('Location: ../login.php'); exit; }
if (($_SESSION['role'] ?? '') !== 'farmer') { http_response_code(403); exit('Access denied.'); }
if (!vayuma_csrf_valid()) {
    $_SESSION['farm_edit_flash'] = 'Your session expired. Refresh the page and try again.';
    header('Location: ../my_farms.php'); exit;
}

$userId = (int)$_SESSION['user_id'];
$farmId = (int)($_POST['farm_id'] ?? 0);

$farmName = trim((string)($_POST['farm_name'] ?? ''));
$farmSize = vayuma_farm_size_valid($_POST['farm_size'] ?? '');
$unit = (string)($_POST['farm_size_unit'] ?? 'acres');
$tenure = (string)($_POST['land_tenure'] ?? '');
$village = trim((string)($_POST['village'] ?? ''));
$manualMode = ($_POST['location_mode'] ?? '') === 'manual';
$countyId = (int)($_POST['county_id'] ?? 0);
$subCountyId = (int)($_POST['sub_county_id'] ?? 0);
$wardId = (int)($_POST['ward_id'] ?? 0);
$countyName = trim((string)($_POST['county_name'] ?? ''));
$subCountyName = trim((string)($_POST['sub_county_name'] ?? ''));
$wardName = trim((string)($_POST['ward_name'] ?? ''));

$old = [
    'farm_name' => $farmName, 'farm_size' => (string)($_POST['farm_size'] ?? ''),
    'farm_size_unit' => $unit, 'land_tenure' => $tenure,
    'location_mode' => $manualMode ? 'manual' : 'catalogue',
    'county_id' => $countyId, 'sub_county_id' => $subCountyId, 'ward_id' => $wardId,
    'county_name' => $countyName, 'sub_county_name' => $subCountyName, 'ward_name' => $wardName,
    'village' => $village,
];

$errors = [];
if ($farmName === '' || mb_strlen($farmName, 'UTF-8') > 150) $errors['farm_name'] = 'Enter a farm or shamba name (up to 150 characters).';
if ($farmSize === null) $errors['farm_size'] = 'Enter the farm size as a number greater than 0 (e.g. 2.5).';
if (!in_array($unit, vayuma_farm_units(), true)) $errors['farm_size_unit'] = 'Choose acres or hectares.';
if (!in_array($tenure, vayuma_land_tenure_options(), true)) $errors['land_tenure'] = 'Choose how the land is held.';
if (mb_strlen($village, 'UTF-8') > 150) $errors['village'] = 'Village/estate can be up to 150 characters.';

try {
    // Ownership first: never trust the browser-supplied farm id alone.
    $farm = vayuma_owned_farm($conn, $farmId, $userId);
    if (!$farm) {
        $_SESSION['farm_edit_flash'] = 'That farm was not found on your account.';
        header('Location: ../my_farms.php'); exit;
    }
    $farmId = (int)$farm['id'];

    if ($manualMode) {
        $static = vayuma_kenya_counties_static();
        $countyOk = false;
        foreach ($static as $c) if (strcasecmp($c, $countyName) === 0) { $countyName = $c; $countyOk = true; break; }
        if (!$countyOk) $errors['county_name'] = 'Select the county your farm is in.';
        if (mb_strlen($subCountyName, 'UTF-8') > 120) $errors['sub_county_name'] = 'Sub-county can be up to 120 characters.';
        if (mb_strlen($wardName, 'UTF-8') > 120) $errors['ward_name'] = 'Ward can be up to 120 characters.';
    } else {
        if ($countyId < 1) $errors['county_id'] = 'Select the county your farm is in.';
        if ($subCountyId < 1) $errors['sub_county_id'] = 'Select the sub-county.';
        if ($wardId < 1) $errors['ward_id'] = 'Select the ward.';
    }
    if ($errors) {
        $_SESSION['farm_edit_errors'] = $errors;
        $_SESSION['farm_edit_old'] = $old;
        header('Location: ../farm_edit.php?id=' . $farmId); exit;
    }

    if (!$conn->begin_transaction()) throw new RuntimeException('Save unavailable');

    $stmt = $conn->prepare('UPDATE farms SET farm_name=?, farm_size=?, farm_size_unit=?, land_tenure=? WHERE id=? AND user_id=? AND status="active"');
    if (!$stmt) throw new RuntimeException('Save unavailable');
    $stmt->bind_param('sdssii', $farmName, $farmSize, $unit, $tenure, $farmId, $userId);
    if (!$stmt->execute()) throw new RuntimeException('Save failed');
    $stmt->close();

    $detailsLogged = false;
    if ($farm['farm_name'] !== $farmName
        || (float)($farm['farm_size'] ?? 0) !== (float)$farmSize
        || ($farm['farm_size_unit'] ?? '') !== $unit
        || ($farm['land_tenure'] ?? '') !== $tenure) {
        $detailsLogged = vayuma_farm_activity_log($conn, $farmId, $userId, 'farm_details_updated', 'Farm details updated for ' . $farmName);
    }

    if ($manualMode) {
        $stmt = $conn->prepare(
            'INSERT INTO farm_locations (farm_id, county_id, sub_county_id, ward_id, county_name, sub_county_name, ward_name, village, location_source)
             VALUES (?,NULL,NULL,NULL,?,?,?,?, "manual")
             ON DUPLICATE KEY UPDATE county_id=NULL, sub_county_id=NULL, ward_id=NULL,
               county_name=VALUES(county_name), sub_county_name=VALUES(sub_county_name),
               ward_name=VALUES(ward_name), village=VALUES(village), location_source="manual"'
        );
        if (!$stmt) throw new RuntimeException('Save unavailable');
        $stmt->bind_param('issss', $farmId, $countyName, $subCountyName, $wardName, $village);
    } else {
        $check = $conn->prepare(
            "SELECT c.id FROM administrative_units c
             INNER JOIN administrative_units s ON s.parent_id=c.id AND s.unit_type='sub_county'
             INNER JOIN administrative_units w ON w.parent_id=s.id AND w.unit_type='ward'
             WHERE c.id=? AND c.unit_type='county' AND s.id=? AND w.id=? AND c.is_active=1 AND s.is_active=1 AND w.is_active=1 LIMIT 1"
        );
        if (!$check) throw new RuntimeException('Save unavailable');
        $check->bind_param('iii', $countyId, $subCountyId, $wardId);
        $check->execute();
        $chain = $check->get_result()->fetch_assoc();
        $check->close();
        if (!$chain) {
            $conn->rollback();
            $_SESSION['farm_edit_errors'] = ['ward_id' => 'The selected county, sub-county and ward do not match. Choose again or use manual entry.'];
            $_SESSION['farm_edit_old'] = $old;
            header('Location: ../farm_edit.php?id=' . $farmId); exit;
        }
        $nameStmt = $conn->prepare('SELECT unit_type, name FROM administrative_units WHERE id IN (?,?,?)');
        if (!$nameStmt) throw new RuntimeException('Save unavailable');
        $nameStmt->bind_param('iii', $countyId, $subCountyId, $wardId);
        $nameStmt->execute();
        $names = ['county' => '', 'sub_county' => '', 'ward' => ''];
        $res = $nameStmt->get_result();
        while ($r = $res->fetch_assoc()) $names[$r['unit_type']] = (string)$r['name'];
        $nameStmt->close();
        $stmt = $conn->prepare(
            'INSERT INTO farm_locations (farm_id, county_id, sub_county_id, ward_id, county_name, sub_county_name, ward_name, village, location_source)
             VALUES (?,?,?,?,?,?,?,?,"catalogue")
             ON DUPLICATE KEY UPDATE county_id=VALUES(county_id), sub_county_id=VALUES(sub_county_id),
               ward_id=VALUES(ward_id), county_name=VALUES(county_name), sub_county_name=VALUES(sub_county_name),
               ward_name=VALUES(ward_name), village=VALUES(village), location_source="catalogue"'
        );
        if (!$stmt) throw new RuntimeException('Save unavailable');
        $stmt->bind_param('iiiissss', $farmId, $countyId, $subCountyId, $wardId, $names['county'], $names['sub_county'], $names['ward'], $village);
    }
    if (!$stmt->execute()) throw new RuntimeException('Save failed');
    $stmt->close();

    /* Optional exact farm coordinates (Step 4 weather precision). Validated
     * against Kenya's bounds; a clear checkbox removes stored coordinates. */
    $latInput = trim((string)($_POST['latitude'] ?? ''));
    $lonInput = trim((string)($_POST['longitude'] ?? ''));
    if (isset($_POST['clear_coordinates'])) {
        $clear = $conn->prepare('UPDATE farm_locations SET latitude=NULL, longitude=NULL WHERE farm_id=?');
        if ($clear) { $clear->bind_param('i', $farmId); $clear->execute(); $clear->close(); }
    } elseif ($latInput !== '' && $lonInput !== '') {
        if (!is_numeric($latInput) || !is_numeric($lonInput)
            || (float)$latInput < -5.1 || (float)$latInput > 5.7
            || (float)$lonInput < 33.4 || (float)$lonInput > 42.1) {
            $conn->rollback();
            $_SESSION['farm_edit_errors'] = ['latitude' => 'Enter valid Kenya coordinates (latitude between -5.1 and 5.7, longitude between 33.4 and 42.1), or leave them empty.'];
            $_SESSION['farm_edit_old'] = $old;
            header('Location: ../farm_edit.php?id=' . $farmId); exit;
        }
        $coords = $conn->prepare('UPDATE farm_locations SET latitude=?, longitude=? WHERE farm_id=?');
        if ($coords) {
            $lat = round((float)$latInput, 6);
            $lon = round((float)$lonInput, 6);
            $coords->bind_param('ddi', $lat, $lon, $farmId);
            $coords->execute();
            $coords->close();
        }
    }

    vayuma_farm_activity_log($conn, $farmId, $userId, 'farm_location_updated', 'Farm location updated for ' . $farmName);

    if (!$conn->commit()) throw new RuntimeException('Save failed');
    unset($_SESSION['farm_edit_errors'], $_SESSION['farm_edit_old']);
    header('Location: ../farm.php?id=' . $farmId . '&saved=1');
    exit;
} catch (Throwable $e) {
    try { $conn->rollback(); } catch (Throwable $ignored) {}
    error_log('VAYUMA farm edit failed.');
    $_SESSION['farm_edit_flash'] = 'We could not save your changes. Check your connection and try again — nothing was lost.';
    if ($farmId > 0) header('Location: ../farm_edit.php?id=' . $farmId);
    else header('Location: ../my_farms.php');
    exit;
}
