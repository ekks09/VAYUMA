<?php
/**
 * VAYUMA — Farm profile edit handler (Step 2).
 * Updates farm identity and location for an OWNED farm only. Server-side
 * validation, CSRF, idempotent upserts, device location (GPS) with the same
 * rules as the setup wizard, and a labelled manual-location fallback.
 */
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/farm_setup_catalogue.php';
require_once __DIR__ . '/../includes/farm_workspace.php';
require_once __DIR__ . '/../includes/dashboard_sync.php';
require_once __DIR__ . '/../includes/setup_lifecycle.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { header('Location: ../my_farms.php'); exit; }
if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) { header('Location: ../login.php'); exit; }
if (($_SESSION['role'] ?? '') !== 'farmer') { http_response_code(403); exit('Access denied.'); }
if (!vayuma_csrf_valid()) {
    $_SESSION['farm_edit_flash'] = 'Your session expired. Refresh the page and try again.';
    header('Location: ../my_farms.php'); exit;
}

$userId = (int)$_SESSION['user_id'];
$farmId = is_string($_POST['farm_id'] ?? null) && ctype_digit($_POST['farm_id']) ? (int)$_POST['farm_id'] : 0;
$editTokens = $_SESSION['farm_edit_submission_tokens'] ?? [];
$expectedToken = is_array($editTokens) ? (string)($editTokens[$farmId] ?? '') : '';
$submittedToken = is_string($_POST['submission_token'] ?? null) ? $_POST['submission_token'] : '';
if ($farmId < 1 || !preg_match('/^[a-f0-9]{64}$/D', $expectedToken)
    || !preg_match('/^[a-f0-9]{64}$/D', $submittedToken) || !hash_equals($expectedToken, $submittedToken)) {
    $_SESSION['farm_edit_flash'] = 'This farm form was already submitted or has expired. Reload the latest farm details before saving again.';
    header('Location: ../farm_edit.php' . ($farmId > 0 ? '?id=' . $farmId : ''));
    exit;
}

$farmName = trim((string)($_POST['farm_name'] ?? ''));
$farmSize = vayuma_farm_size_valid($_POST['farm_size'] ?? '');
$unit = (string)($_POST['farm_size_unit'] ?? 'acres');
$tenure = (string)($_POST['land_tenure'] ?? '');
$village = trim((string)($_POST['village'] ?? ''));
$locationMethod = ($_POST['location_method'] ?? 'gps') === 'area' ? 'area' : 'gps';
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
    'location_method' => $locationMethod,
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

    /* Device location (GPS). The edit page re-posts stored coordinates, so a
     * farm located by GPS during setup keeps its fix. When valid coordinates
     * are present they pin the farm: the county → sub-county → ward chain may
     * then be partial (any chosen level is still validated against its
     * parent), exactly like the setup wizard. "Remove location" clears them. */
    // Choosing the area fields should not silently discard a previously
    // captured pin. Only the explicit Remove location control clears GPS.
    $clearCoords = isset($_POST['clear_coordinates']);
    $latInput = trim((string)($_POST['latitude'] ?? ''));
    $lonInput = trim((string)($_POST['longitude'] ?? ''));
    $lat = null; $lon = null;
    if (!$clearCoords && ($latInput !== '' || $lonInput !== '')) {
        if (vayuma_kenya_coordinates_valid($latInput, $lonInput)) {
            $lat = round((float)$latInput, 6);
            $lon = round((float)$lonInput, 6);
        } else {
            $errors['latitude'] = 'That location is outside Kenya. Stand on the farm and capture it again, or remove it and choose the county.';
        }
    }
    $hasGps = $lat !== null;
    $old['latitude'] = $hasGps ? (string)$lat : '';
    $old['longitude'] = $hasGps ? (string)$lon : '';

    if ($manualMode) {
        if ($countyName !== '') {
            $countyOk = false;
            foreach (vayuma_kenya_counties_static() as $c) {
                if (vayuma_county_key($c) === vayuma_county_key($countyName)) { $countyName = $c; $countyOk = true; break; }
            }
            if (!$countyOk) $errors['county_name'] = 'Select the county your farm is in.';
        } elseif (!$hasGps) {
            $errors['county_name'] = 'Select the county your farm is in, or use your current location.';
        }
        if (mb_strlen($subCountyName, 'UTF-8') > 120) $errors['sub_county_name'] = 'Sub-county can be up to 120 characters.';
        if (mb_strlen($wardName, 'UTF-8') > 120) $errors['ward_name'] = 'Ward can be up to 120 characters.';
    } elseif (!$hasGps) {
        if ($countyId < 1) $errors['county_id'] = 'Select the county your farm is in, or use your current location.';
        if ($subCountyId < 1) $errors['sub_county_id'] = 'Select the sub-county.';
        if ($wardId < 1) $errors['ward_id'] = 'Select the ward.';
    } elseif ($countyId < 1 && ($subCountyId > 0 || $wardId > 0)) {
        $errors['county_id'] = 'Select the county for the sub-county you chose.';
    }
    if ($errors) {
        $_SESSION['farm_edit_errors'] = $errors;
        $_SESSION['farm_edit_old'] = $old;
        header('Location: ../farm_edit.php?id=' . $farmId); exit;
    }

    if (!$conn->begin_transaction()) throw new RuntimeException('Save unavailable');
    $farmLock = $conn->prepare('SELECT id FROM farms WHERE id=? AND user_id=? AND status="active" LIMIT 1 FOR UPDATE');
    if (!$farmLock) throw new RuntimeException('Farm location save unavailable');
    $farmLock->bind_param('ii', $farmId, $userId);
    if (!$farmLock->execute() || !$farmLock->get_result()->fetch_assoc()) { $farmLock->close(); throw new DomainException('That farm is no longer available on your account.'); }
    $farmLock->close();
    $versionStmt = $conn->prepare('SELECT * FROM farm_locations WHERE farm_id=? LIMIT 1 FOR UPDATE');
    if (!$versionStmt) throw new RuntimeException('Farm location version unavailable');
    $versionStmt->bind_param('i', $farmId);
    if (!$versionStmt->execute()) { $versionStmt->close(); throw new RuntimeException('Farm location version unavailable'); }
    $currentLocation = $versionStmt->get_result()->fetch_assoc() ?: null;
    $versionStmt->close();
    $submittedSignature = is_string($_POST['location_signature'] ?? null) ? $_POST['location_signature'] : '';
    $currentSignature = vayuma_farm_location_signature($farmId, $userId, $currentLocation, (string)($_SESSION['vayuma_csrf_token'] ?? ''));
    $submittedVersion = is_string($_POST['location_updated_at'] ?? null) ? trim($_POST['location_updated_at']) : '';
    $currentVersion = $currentLocation ? (string)($currentLocation['updated_at'] ?? '') : '';
    if ($submittedSignature === '' || !hash_equals($currentSignature, $submittedSignature) || $submittedVersion !== $currentVersion) {
        $conn->rollback();
        unset($_SESSION['farm_edit_submission_tokens'][$farmId]);
        foreach (['county_id','sub_county_id','ward_id','county_name','sub_county_name','ward_name','latitude','longitude','location_mode','location_method','village'] as $field) unset($old[$field]);
        $_SESSION['farm_edit_errors'] = ['latitude' => 'This farm location changed in another tab. The latest saved location has been reloaded; review it before saving again.'];
        $_SESSION['farm_edit_old'] = $old;
        header('Location: ../farm_edit.php?id=' . $farmId); exit;
    }

    $stmt = $conn->prepare('UPDATE farms SET farm_name=?, farm_size=?, farm_size_unit=?, land_tenure=? WHERE id=? AND user_id=? AND status=\'active\'');
    if (!$stmt) throw new RuntimeException('Save unavailable');
    $stmt->bind_param('sdssii', $farmName, $farmSize, $unit, $tenure, $farmId, $userId);
    if (!$stmt->execute()) throw new RuntimeException('Save failed');
    $stmt->close();

    if ($farm['farm_name'] !== $farmName
        || (float)($farm['farm_size'] ?? 0) !== (float)$farmSize
        || ($farm['farm_size_unit'] ?? '') !== $unit
        || ($farm['land_tenure'] ?? '') !== $tenure) {
        vayuma_farm_activity_log($conn, $farmId, $userId, 'farm_details_updated', 'Farm details updated for ' . $farmName);
    }

    $saveCountyId = null; $saveSubId = null; $saveWardId = null;
    $names = ['county' => '', 'sub_county' => '', 'ward' => ''];
    $source = $manualMode ? 'manual' : 'catalogue';

    if ($manualMode) {
        $names = ['county' => $countyName, 'sub_county' => $subCountyName, 'ward' => $wardName];
    } elseif ($countyId > 0) {
        $units = [];
        $unitStmt = $conn->prepare('SELECT id, parent_id, unit_type, name FROM administrative_units WHERE id IN (?,?,?) AND is_active=1');
        if (!$unitStmt) throw new RuntimeException('Location validation unavailable');
        $unitStmt->bind_param('iii', $countyId, $subCountyId, $wardId);
        $unitStmt->execute();
        $unitRes = $unitStmt->get_result();
        while ($r = $unitRes->fetch_assoc()) $units[(int)$r['id']] = $r;
        $unitStmt->close();
        $chainOk = isset($units[$countyId]) && $units[$countyId]['unit_type'] === 'county';
        if ($chainOk && $subCountyId > 0) {
            $chainOk = isset($units[$subCountyId]) && $units[$subCountyId]['unit_type'] === 'sub_county' && (int)$units[$subCountyId]['parent_id'] === $countyId;
        }
        if ($chainOk && $wardId > 0) {
            $chainOk = $subCountyId > 0 && isset($units[$wardId]) && $units[$wardId]['unit_type'] === 'ward' && (int)$units[$wardId]['parent_id'] === $subCountyId;
        }
        if (!$chainOk) {
            $conn->rollback();
            $_SESSION['farm_edit_errors'] = ['ward_id' => 'The selected county, sub-county and ward do not match. Choose again or use manual entry.'];
            $_SESSION['farm_edit_old'] = $old;
            header('Location: ../farm_edit.php?id=' . $farmId); exit;
        }
        $saveCountyId = $countyId;
        $names['county'] = (string)$units[$countyId]['name'];
        if ($subCountyId > 0) { $saveSubId = $subCountyId; $names['sub_county'] = (string)$units[$subCountyId]['name']; }
        if ($wardId > 0) { $saveWardId = $wardId; $names['ward'] = (string)$units[$wardId]['name']; }
    }

    if ($hasGps && $names['county'] === '') {
        // Keep the names already resolved for this fix (e.g. during setup)
        // when the coordinates are unchanged; otherwise derive the county.
        $prev = is_array($farm['location'] ?? null) ? $farm['location'] : [];
        $sameFix = isset($prev['latitude'], $prev['longitude']) && $prev['latitude'] !== null
            && abs((float)$prev['latitude'] - $lat) < 0.0005 && abs((float)$prev['longitude'] - $lon) < 0.0005;
        if ($sameFix && trim((string)($prev['county_name'] ?? '')) !== '') {
            $names = ['county' => (string)$prev['county_name'], 'sub_county' => (string)($prev['sub_county_name'] ?? ''), 'ward' => (string)($prev['ward_name'] ?? '')];
            $saveCountyId = !empty($prev['county_id']) ? (int)$prev['county_id'] : null;
            $saveSubId = !empty($prev['sub_county_id']) ? (int)$prev['sub_county_id'] : null;
            $saveWardId = !empty($prev['ward_id']) ? (int)$prev['ward_id'] : null;
        } else {
            $nearest = vayuma_nearest_county($lat, $lon);
            if ($nearest) {
                $names['county'] = $nearest['name'];
                $cStmt = $conn->prepare("SELECT id, name FROM administrative_units WHERE unit_type='county' AND is_active=1");
                if ($cStmt) {
                    $cStmt->execute();
                    $cRes = $cStmt->get_result();
                    while ($r = $cRes->fetch_assoc()) {
                        if (vayuma_county_key((string)$r['name']) === vayuma_county_key($nearest['name'])) { $saveCountyId = (int)$r['id']; $names['county'] = (string)$r['name']; break; }
                    }
                    $cStmt->close();
                }
            }
        }
    }
    if ($hasGps && !$manualMode) $source = 'gps';

    $countyNameSave = $names['county'] !== '' ? $names['county'] : null;
    $subNameSave = $names['sub_county'] !== '' ? $names['sub_county'] : null;
    $wardNameSave = $names['ward'] !== '' ? $names['ward'] : null;
    $stmt = $conn->prepare(
        'INSERT INTO farm_locations (farm_id, county_id, sub_county_id, ward_id, county_name, sub_county_name, ward_name, village, latitude, longitude, location_source)
         VALUES (?,?,?,?,?,?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE county_id=VALUES(county_id), sub_county_id=VALUES(sub_county_id),
           ward_id=VALUES(ward_id), county_name=VALUES(county_name), sub_county_name=VALUES(sub_county_name),
           ward_name=VALUES(ward_name), village=VALUES(village), latitude=VALUES(latitude),
           longitude=VALUES(longitude), location_source=VALUES(location_source)'
    );
    if (!$stmt) throw new RuntimeException('Save unavailable');
    $stmt->bind_param('iiiissssdds', $farmId, $saveCountyId, $saveSubId, $saveWardId, $countyNameSave, $subNameSave, $wardNameSave, $village, $lat, $lon, $source);
    if (!$stmt->execute()) throw new RuntimeException('Save failed');
    $stmt->close();

    vayuma_farm_activity_log($conn, $farmId, $userId, 'farm_location_updated', 'Farm location updated for ' . $farmName);
    $activeFarmStmt = $conn->prepare("UPDATE farmer_onboarding_progress SET active_farm_id=?, identity_done=1, location_done=1, current_step=IF(review_done=1, 'done', 'baseline') WHERE user_id=?");
    if ($activeFarmStmt) {
        $activeFarmStmt->bind_param('ii', $farmId, $userId);
        if (!$activeFarmStmt->execute()) { $activeFarmStmt->close(); throw new RuntimeException('Active farm sync failed'); }
        $activeFarmStmt->close();
    }

    if (!$conn->commit()) throw new RuntimeException('Save failed');
    $_SESSION['active_farm_id'] = $farmId;
    $_SESSION['fw_farm_id'] = $farmId;
    unset($_SESSION['farm_edit_submission_tokens'][$farmId]);
    $savedLocation = ['farm_id' => $farmId, 'farm_name' => $farmName, 'latitude' => $lat, 'longitude' => $lon, 'updated_at' => gmdate('Y-m-d H:i:s')];
    try {
        $savedStmt = $conn->prepare('SELECT f.farm_name, fl.latitude, fl.longitude, fl.updated_at FROM farms f LEFT JOIN farm_locations fl ON fl.farm_id=f.id WHERE f.id=? AND f.user_id=? AND f.status="active" LIMIT 1');
        if ($savedStmt) {
            $savedStmt->bind_param('ii', $farmId, $userId);
            if ($savedStmt->execute()) $savedLocation = array_merge($savedLocation, $savedStmt->get_result()->fetch_assoc() ?: []);
            $savedStmt->close();
        }
    } catch (Throwable $savedReadError) { error_log('VAYUMA saved farm location readback skipped.'); }
    $_SESSION['farm_location_saved'] = $savedLocation;
    /* Dashboard sync: rebuild today's checklist from the saved farm (never fatal). */
    try {
        syncFarmerDashboardState($conn, $userId, $farmId);
    } catch (Throwable $syncError) {
        error_log('VAYUMA dashboard sync skipped.');
    }
    try {
        require_once __DIR__ . '/../app/Repositories/WeatherRepository.php';
        (new \Vayuma\Repositories\WeatherRepository($conn))->expireCacheForRefresh($farmId, $userId);
    } catch (Throwable $weatherCacheError) {
        error_log('VAYUMA farm weather refresh queued for next dashboard visit.');
    }
    $setupCompletionStatus = 'unavailable';
    try {
        if ($conn->begin_transaction()) {
            $setupCompletion = vayuma_complete_farmer_setup($conn, $userId, $farmId);
            $setupCompletionStatus = (string)($setupCompletion['status'] ?? 'unavailable');
            if ($setupCompletionStatus === 'synced') {
                $finishProgress = $conn->prepare("UPDATE farmer_onboarding_progress SET current_step='done', identity_done=1, location_done=1, baseline_done=1, review_done=1, active_farm_id=? WHERE user_id=?");
                if (!$finishProgress) throw new RuntimeException('Setup status update unavailable');
                $finishProgress->bind_param('ii', $farmId, $userId);
                if (!$finishProgress->execute()) { $finishProgress->close(); throw new RuntimeException('Setup status update unavailable'); }
                $finishProgress->close();
            }
            if (!$conn->commit()) throw new RuntimeException('Setup completion commit unavailable');
        }
    } catch (Throwable $setupError) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        error_log('VAYUMA farm edit setup completion deferred.');
        $setupCompletionStatus = 'unavailable';
    }
    unset($_SESSION['farm_edit_errors'], $_SESSION['farm_edit_old']);
    $_SESSION['fd_save_flash'] = ['ok', $setupCompletionStatus === 'synced'
        ? 'Farm setup complete — your details and location are saved.'
        : 'Farm details and location saved — weather and advisories now target this farm.'];
    if ($setupCompletionStatus === 'requirements_missing') {
        header('Location: ../farm_setup.php?step=baseline&farm_id=' . $farmId . '&saved=1#add-crop');
    } else {
        header('Location: ../farmer_dashboard.php?farm_id=' . $farmId . ($setupCompletionStatus === 'synced' ? '&setup=done' : '&location_saved=1'));
    }
    exit;
} catch (Throwable $e) {
    try { $conn->rollback(); } catch (Throwable $ignored) {}
    error_log('VAYUMA farm edit failed.');
    $_SESSION['farm_edit_flash'] = 'We could not save your changes. Check your connection and try again — nothing was lost.';
    if ($farmId > 0) header('Location: ../farm_edit.php?id=' . $farmId);
    else header('Location: ../my_farms.php');
    exit;
}
