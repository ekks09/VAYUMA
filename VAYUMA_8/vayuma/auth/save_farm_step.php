<?php
/**
 * VAYUMA — Farm setup wizard step handler (farmer onboarding).
 * One POST per step: identity → location → baseline → review.
 *
 * Guarantees:
 *  - CSRF + authenticated farmer session on every request.
 *  - Farm ownership enforced on every operation (farms.user_id = session user).
 *  - Idempotent submissions: identity upserts the active farm, location is a
 *    1:1 upsert, baseline replaces the crop set in one transaction, review is
 *    a pure state transition — double clicks cannot duplicate records.
 *  - Progress is saved server-side per step; farmers can resume after logout.
 */
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/farm_setup_catalogue.php';
require_once __DIR__ . '/../includes/farm_workspace.php';
require_once __DIR__ . '/../lib/crop_stage_service.php';
require_once __DIR__ . '/../includes/dashboard_sync.php';
require_once __DIR__ . '/../includes/setup_lifecycle.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { header('Location: ../farm_setup.php'); exit; }
if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) { header('Location: ../login.php'); exit; }
if (($_SESSION['role'] ?? '') !== 'farmer') { http_response_code(403); exit('Access denied.'); }
if (!vayuma_csrf_valid()) {
    $_SESSION['farm_setup_flash'] = 'Your session expired. Refresh the page and try again.';
    header('Location: ../farm_setup.php'); exit;
}

$userId = (int)$_SESSION['user_id'];
$step = $_POST['step'] ?? '';
$steps = ['identity', 'location', 'baseline', 'review'];
if (!in_array($step, $steps, true)) { header('Location: ../farm_setup.php'); exit; }
/* ---------- helpers ---------- */

function farm_setup_fail(string $step, array $errors, array $old, int $farmId = 0): void {
    $_SESSION['farm_setup_errors'][$step] = $errors;
    $_SESSION['farm_setup_old'][$step] = $old;
    $extra = $farmId > 0 ? '&farm_id=' . $farmId : '';
    header('Location: ../farm_setup.php?step=' . $step . $extra);
    exit;
}

function farm_setup_progress_upsert($conn, int $userId, array $fields): void {
    $stmt = $conn->prepare(
        'INSERT INTO farmer_onboarding_progress (user_id, current_step, identity_done, location_done, baseline_done, review_done, active_farm_id, agronomic_consent_at)
         VALUES (?, ?, 0, 0, 0, 0, NULL, NULL)
         ON DUPLICATE KEY UPDATE updated_at = CURRENT_TIMESTAMP'
    );
    if (!$stmt) throw new RuntimeException('Progress unavailable');
    $init = 'welcome';
    $stmt->bind_param('is', $userId, $init);
    if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('Progress unavailable'); }
    $stmt->close();

    $sets = []; $types = ''; $vals = [];
    if (array_key_exists('current_step', $fields)) { $sets[] = 'current_step=?'; $types .= 's'; $vals[] = $fields['current_step']; }
    foreach (['identity_done', 'location_done', 'baseline_done', 'review_done'] as $flag) {
        if (array_key_exists($flag, $fields)) { $sets[] = "$flag=?"; $types .= 'i'; $vals[] = (int)$fields[$flag]; }
    }
    if (array_key_exists('active_farm_id', $fields)) { $sets[] = 'active_farm_id=?'; $types .= 'i'; $vals[] = (int)$fields['active_farm_id']; }
    if (array_key_exists('agronomic_consent_at', $fields)) { $sets[] = 'agronomic_consent_at=?'; $types .= 's'; $vals[] = $fields['agronomic_consent_at']; }
    if (!$sets) return;
    $stmt = $conn->prepare('UPDATE farmer_onboarding_progress SET ' . implode(', ', $sets) . ' WHERE user_id=?');
    if (!$stmt) throw new RuntimeException('Progress unavailable');
    $types .= 'i'; $vals[] = $userId;
    // bind_param() requires references. Passing ...$vals directly can fail
    // on supported PHP runtimes, rolling the whole farm-step transaction back.
    $bindArgs = [$types];
    foreach (array_keys($vals) as $index) $bindArgs[] = &$vals[$index];
    if (!call_user_func_array([$stmt, 'bind_param'], $bindArgs) || !$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Progress save failed');
    }
    $stmt->close();
}

/** Fetch a farm only if it belongs to the signed-in farmer. */
function farm_setup_owned_farm($conn, int $farmId, int $userId): ?array {
    if ($farmId < 1) return null;
    $stmt = $conn->prepare('SELECT id, farm_name, farm_size, farm_size_unit, land_tenure FROM farms WHERE id=? AND user_id=? AND status="active" LIMIT 1');
    if (!$stmt) throw new RuntimeException('Farm lookup unavailable');
    $stmt->bind_param('ii', $farmId, $userId);
    $stmt->execute();
    $farm = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $farm ?: null;
}

try {
    $conn->begin_transaction();
    $submissionToken = (string)($_POST['client_request_uuid'] ?? '');
    try {
        $claim = vayuma_setup_claim_submission($conn, $userId, $submissionToken, 'save_farm_step_' . $step);
        if ($claim === 'duplicate') {
            $conn->rollback();
            if ($step === 'review') { header('Location: ../farmer_dashboard.php?setup=done'); exit; }
            $nextByStep = ['identity' => 'location', 'location' => 'baseline', 'baseline' => 'review'];
            header('Location: ../farm_setup.php?step=' . ($nextByStep[$step] ?? 'welcome'));
            exit;
        }
    } catch (Throwable $claimError) {
        error_log('VAYUMA farm setup submission claim failed: ' . get_class($claimError));
        $conn->rollback();
        $_SESSION['farm_setup_flash'] = strtolower((string)($GLOBALS['current_language'] ?? 'en')) === 'sw'
            ? 'Hatukuweza kuhifadhi hatua hii. Majibu yako bado yapo; jaribu tena.'
            : 'We could not save this step. Your answers are still here; please try again.';
        $postedFarmId = is_string($_POST['farm_id'] ?? null) && ctype_digit($_POST['farm_id']) ? (int)$_POST['farm_id'] : 0;
        header('Location: ../farm_setup.php?step=' . $step . ($postedFarmId > 0 ? '&farm_id=' . $postedFarmId : ''));
        exit;
    }

    /* ================= STEP: IDENTITY ================= */
    if ($step === 'identity') {
        $farmName = trim((string)($_POST['farm_name'] ?? ''));
        $farmSize = vayuma_farm_size_valid($_POST['farm_size'] ?? '');
        $unit = (string)($_POST['farm_size_unit'] ?? 'acres');
        $tenure = (string)($_POST['land_tenure'] ?? '');
        $intentNew = ($_POST['intent'] ?? '') === 'new_farm';
        $farmId = (int)($_POST['farm_id'] ?? 0);

        $errors = [];
        if ($farmName === '' || mb_strlen($farmName, 'UTF-8') > 150) $errors['farm_name'] = 'Enter a farm or shamba name (up to 150 characters).';
        if ($farmSize === null) $errors['farm_size'] = 'Enter the farm size as a number greater than 0 (e.g. 2.5).';
        if (!in_array($unit, vayuma_farm_units(), true)) $errors['farm_size_unit'] = 'Choose acres or hectares.';
        if ($tenure === '' || !in_array($tenure, vayuma_land_tenure_options(), true)) $errors['land_tenure'] = 'Choose how the land is held.';
        $old = ['farm_name' => $farmName, 'farm_size' => (string)($_POST['farm_size'] ?? ''), 'farm_size_unit' => $unit, 'land_tenure' => $tenure];

        // Resume the in-progress farm unless the farmer explicitly asked for a new one.
        if ($farmId < 1 && !$intentNew) {
            $prog = $conn->prepare('SELECT active_farm_id FROM farmer_onboarding_progress WHERE user_id=? LIMIT 1');
            if (!$prog) throw new RuntimeException('Progress unavailable');
            $prog->bind_param('i', $userId); $prog->execute();
            $row = $prog->get_result()->fetch_assoc(); $prog->close();
            $farmId = (int)($row['active_farm_id'] ?? 0);
        }

        $farm = $farmId > 0 ? farm_setup_owned_farm($conn, $farmId, $userId) : null;
        if ($farmId > 0 && !$farm) { $conn->rollback(); farm_setup_fail($step, ['farm' => 'That farm was not found on your account.'], $old); }

        if ($errors) { $conn->rollback(); farm_setup_fail($step, $errors, $old, $farmId); }

        if ($farm) {
            $stmt = $conn->prepare('UPDATE farms SET farm_name=?, farm_size=?, farm_size_unit=?, land_tenure=? WHERE id=? AND user_id=?');
            if (!$stmt) throw new RuntimeException('Farm save unavailable');
            $stmt->bind_param('sdssii', $farmName, $farmSize, $unit, $tenure, $farmId, $userId);
        } else {
            $stmt = $conn->prepare('INSERT INTO farms (user_id, farm_name, farm_size, farm_size_unit, land_tenure) VALUES (?,?,?,?,?)');
            if (!$stmt) throw new RuntimeException('Farm save unavailable');
            $stmt->bind_param('isdss', $userId, $farmName, $farmSize, $unit, $tenure);
        }
        if (!$stmt->execute()) throw new RuntimeException('Farm save failed');
        if (!$farm) $farmId = (int)$conn->insert_id;
        $stmt->close();
        if (!$farm) vayuma_farm_activity_log($conn, $farmId, $userId, 'farm_registered', 'Farm registered: ' . $farmName);

        farm_setup_progress_upsert($conn, $userId, ['current_step' => 'location', 'identity_done' => 1, 'active_farm_id' => $farmId]);
        $conn->commit();
        $_SESSION['active_farm_id'] = $farmId;
        $_SESSION['fw_farm_id'] = $farmId;
        /* Dashboard sync: rebuild today's checklist from the saved farm (never fatal). */
        try {
            syncFarmerDashboardState($conn, $userId, $farmId);
        } catch (Throwable $syncError) {
            error_log('VAYUMA dashboard sync skipped.');
        }
        if (!$farm) {
            require_once __DIR__ . '/../lib/ai/events.php';
            vayuma_ai_event_publish($conn, 'farm_registered', $userId, 'farm', $farmId, ['name' => $farmName]);
        }
        unset($_SESSION['farm_setup_errors'], $_SESSION['farm_setup_old']);
        header('Location: ../farm_setup.php?step=location&farm_id=' . $farmId . '&saved=1');
        exit;
    }

    /* ================= STEP: LOCATION ================= */
    if ($step === 'location') {
        $farmId = (int)($_POST['farm_id'] ?? 0);
        $farm = farm_setup_owned_farm($conn, $farmId, $userId);
        if (!$farm) { $conn->rollback(); farm_setup_fail($step, ['farm' => 'Complete the farm details step first.'], [], 0); }
        $farmLock = $conn->prepare('SELECT id FROM farms WHERE id=? AND user_id=? AND status="active" LIMIT 1 FOR UPDATE');
        if (!$farmLock) throw new RuntimeException('Farm location save unavailable');
        $farmLock->bind_param('ii', $farmId, $userId);
        if (!$farmLock->execute() || !$farmLock->get_result()->fetch_assoc()) { $farmLock->close(); $conn->rollback(); farm_setup_fail($step, ['farm' => 'That farm is no longer available on your account.'], [], 0); }
        $farmLock->close();
        $versionStmt = $conn->prepare('SELECT * FROM farm_locations WHERE farm_id=? LIMIT 1 FOR UPDATE');
        if (!$versionStmt) throw new RuntimeException('Farm location version unavailable');
        $versionStmt->bind_param('i', $farmId);
        if (!$versionStmt->execute()) { $versionStmt->close(); throw new RuntimeException('Farm location version unavailable'); }
        $versionRow = $versionStmt->get_result()->fetch_assoc() ?: null;
        $versionStmt->close();
        $expectedVersion = is_string($_POST['location_updated_at'] ?? null) ? trim($_POST['location_updated_at']) : '';
        $currentVersion = $versionRow ? (string)($versionRow['updated_at'] ?? '') : '';
        $expectedSignature = is_string($_POST['location_signature'] ?? null) ? $_POST['location_signature'] : '';
        $currentSignature = vayuma_farm_location_signature($farmId, $userId, $versionRow, (string)($_SESSION['vayuma_csrf_token'] ?? ''));
        if ($expectedSignature === '' || !hash_equals($currentSignature, $expectedSignature)
            || ($currentVersion !== '' && $expectedVersion !== $currentVersion) || ($currentVersion === '' && $expectedVersion !== '')) {
            $conn->rollback();
            farm_setup_fail($step, ['location_updated_at' => 'This farm location changed in another tab. The latest saved location is loaded; review it before saving again.'], ['farm_id' => (string)$farmId], $farmId);
        }

        $village = trim((string)($_POST['village'] ?? ''));
        $manualMode = ($_POST['location_mode'] ?? '') === 'manual';
        $locationMethod = ($_POST['location_method'] ?? 'gps') === 'area' ? 'area' : 'gps';
        $saveLocationOnly = isset($_POST['save_location_only']);
        $countyId = (int)($_POST['county_id'] ?? 0);
        $subCountyId = (int)($_POST['sub_county_id'] ?? 0);
        $wardId = (int)($_POST['ward_id'] ?? 0);
        $countyName = trim((string)($_POST['county_name'] ?? ''));
        $subCountyName = trim((string)($_POST['sub_county_name'] ?? ''));
        $wardName = trim((string)($_POST['ward_name'] ?? ''));
        // Area entry can refine a captured pin; switching to the area panel
        // must not erase GPS unless the farmer actually clears the coordinates.
        $latRaw = trim((string)($_POST['latitude'] ?? ''));
        $lonRaw = trim((string)($_POST['longitude'] ?? ''));

        $old = ['location_mode' => $manualMode ? 'manual' : 'catalogue', 'county_id' => $countyId,
            'sub_county_id' => $subCountyId, 'ward_id' => $wardId, 'village' => $village,
            'county_name' => $countyName, 'sub_county_name' => $subCountyName, 'ward_name' => $wardName,
            'latitude' => $latRaw, 'longitude' => $lonRaw, 'location_method' => $locationMethod];
        $errors = [];
        if (mb_strlen($village, 'UTF-8') > 150) $errors['village'] = 'Village/estate can be up to 150 characters.';

        // Device location (GPS). Captured by the browser on the farmer's tap and
        // posted as decimal degrees. It must fall inside Kenya.
        $lat = null; $lon = null;
        if ($latRaw !== '' || $lonRaw !== '') {
            if (vayuma_kenya_coordinates_valid($latRaw, $lonRaw)) {
                $lat = round((float)$latRaw, 6);
                $lon = round((float)$lonRaw, 6);
            } else {
                $errors['gps'] = 'That location is outside Kenya. Stand on the farm and capture it again, or choose the county below.';
                $old['latitude'] = ''; $old['longitude'] = '';
            }
        }
        $hasGps = $lat !== null;
        if ($saveLocationOnly && $locationMethod === 'gps' && !$hasGps) {
            $errors['gps'] = 'Pin your precise farm location before saving it.';
        }

        $saveCountyId = null; $saveSubId = null; $saveWardId = null;
        $names = ['county' => '', 'sub_county' => '', 'ward' => ''];
        $source = $manualMode ? 'manual' : 'catalogue';

        if ($manualMode) {
            // Clearly labelled manual fallback — names only, no verified lookup.
            if ($countyName !== '') {
                $countyOk = false;
                foreach (vayuma_kenya_counties_static() as $c) if (vayuma_county_key($c) === vayuma_county_key($countyName)) { $countyName = $c; $countyOk = true; break; }
                if (!$countyOk) $errors['county_name'] = 'Select the county your farm is in.';
            } elseif (!$hasGps) {
                $errors['county_name'] = 'Select the county your farm is in, or use your current location.';
            }
            if (mb_strlen($subCountyName, 'UTF-8') > 120) $errors['sub_county_name'] = 'Sub-county can be up to 120 characters.';
            if (mb_strlen($wardName, 'UTF-8') > 120) $errors['ward_name'] = 'Ward can be up to 120 characters.';
            if ($errors) { $conn->rollback(); farm_setup_fail($step, $errors, $old, $farmId); }
            $names = ['county' => $countyName, 'sub_county' => $subCountyName, 'ward' => $wardName];
        } else {
            // Verified catalogue path. Without GPS the full county → sub-county →
            // ward chain is required. With GPS the coordinates already pin the
            // farm, so the chain may be partial (any selected level is still
            // validated against its parent).
            if (!$hasGps) {
                if ($countyId < 1) $errors['county_id'] = 'Select the county your farm is in, or use your current location.';
                if ($subCountyId < 1) $errors['sub_county_id'] = 'Select the sub-county.';
                if ($wardId < 1) $errors['ward_id'] = 'Select the ward.';
            } elseif ($countyId < 1 && ($subCountyId > 0 || $wardId > 0)) {
                $errors['county_id'] = 'Select the county for the sub-county you chose.';
            }
            if ($errors) { $conn->rollback(); farm_setup_fail($step, $errors, $old, $farmId); }
            if ($countyId > 0) {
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
                    farm_setup_fail($step, ['ward_id' => 'The selected county, sub-county and ward do not match. Choose again or use manual entry.'], $old, $farmId);
                }
                $saveCountyId = $countyId;
                $names['county'] = (string)$units[$countyId]['name'];
                if ($subCountyId > 0) { $saveSubId = $subCountyId; $names['sub_county'] = (string)$units[$subCountyId]['name']; }
                if ($wardId > 0) { $saveWardId = $wardId; $names['ward'] = (string)$units[$wardId]['name']; }
            }
        }

        // GPS with no county chosen: derive the county from the fix, and link
        // the official county row when the catalogue has it.
        if ($hasGps && $names['county'] === '') {
            $nearest = vayuma_nearest_county($lat, $lon);
            if ($nearest) {
                $names['county'] = $nearest['name'];
                if (!$manualMode) {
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

        $stmt = $conn->prepare(
            'INSERT INTO farm_locations (farm_id, county_id, sub_county_id, ward_id, county_name, sub_county_name, ward_name, village, latitude, longitude, location_source)
             VALUES (?,?,?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE county_id=VALUES(county_id), sub_county_id=VALUES(sub_county_id),
               ward_id=VALUES(ward_id), county_name=VALUES(county_name), sub_county_name=VALUES(sub_county_name),
               ward_name=VALUES(ward_name), village=VALUES(village), latitude=VALUES(latitude),
               longitude=VALUES(longitude), location_source=VALUES(location_source)'
        );
        if (!$stmt) throw new RuntimeException('Location save unavailable');
        $countyNameSave = $names['county'] !== '' ? $names['county'] : null;
        $subNameSave = $names['sub_county'] !== '' ? $names['sub_county'] : null;
        $wardNameSave = $names['ward'] !== '' ? $names['ward'] : null;
        $stmt->bind_param('iiiissssdds', $farmId, $saveCountyId, $saveSubId, $saveWardId, $countyNameSave, $subNameSave, $wardNameSave, $village, $lat, $lon, $source);
        if (!$stmt->execute()) throw new RuntimeException('Location save failed');
        $stmt->close();

        farm_setup_progress_upsert($conn, $userId, ['current_step' => $saveLocationOnly ? 'location' : 'baseline', 'location_done' => 1, 'active_farm_id' => $farmId]);
        $conn->commit();
        $_SESSION['active_farm_id'] = $farmId;
        $_SESSION['fw_farm_id'] = $farmId;
        unset($_SESSION['farm_setup_location_token']);
        $savedLocation = ['farm_id' => $farmId, 'farm_name' => (string)$farm['farm_name'],
            'latitude' => $lat, 'longitude' => $lon, 'updated_at' => gmdate('Y-m-d H:i:s')];
        try {
            $savedStmt = $conn->prepare('SELECT f.farm_name, fl.latitude, fl.longitude, fl.updated_at FROM farms f LEFT JOIN farm_locations fl ON fl.farm_id=f.id WHERE f.id=? AND f.user_id=? AND f.status="active" LIMIT 1');
            if ($savedStmt) {
                $savedStmt->bind_param('ii', $farmId, $userId);
                if ($savedStmt->execute()) $savedLocation = array_merge($savedLocation, $savedStmt->get_result()->fetch_assoc() ?: []);
                $savedStmt->close();
            }
        } catch (Throwable $savedReadError) { error_log('VAYUMA saved farm location readback skipped.'); }
        $_SESSION['farm_location_saved'] = $savedLocation;
        $_SESSION['fd_save_flash'] = ['ok', 'Farm location saved. Dashboard and weather now use the saved farm coordinates.'];
        /* Dashboard sync: location drives weather + checklist context (never fatal). */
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
        unset($_SESSION['farm_setup_errors'], $_SESSION['farm_setup_old']);
        if ($saveLocationOnly) {
            header('Location: ../farmer_dashboard.php?farm_id=' . $farmId . '&location_saved=1');
        } else {
            header('Location: ../farm_setup.php?step=baseline&farm_id=' . $farmId . '&saved=1#add-crop');
        }
        exit;
    }

    /* ================= STEP: BASELINE ================= */
    if ($step === 'baseline') {
        $farmId = (int)($_POST['farm_id'] ?? 0);
        $farm = farm_setup_owned_farm($conn, $farmId, $userId);
        if (!$farm) { $conn->rollback(); farm_setup_fail($step, ['farm' => 'Complete the farm details step first.'], [], 0); }

        $primaryCatalogue = trim((string)($_POST['primary_crop'] ?? ''));
        $primaryOther = trim((string)($_POST['primary_crop_other'] ?? ''));
        $customType = (string)($_POST['primary_crop_type'] ?? '');
        $plantationType = trim((string)($_POST['plantation_type'] ?? ''));
        $establishmentRaw = trim((string)($_POST['establishment_date'] ?? ''));
        $plantingRaw = trim((string)($_POST['planting_date'] ?? ''));
        $establishmentDate = vayuma_farm_date_valid($establishmentRaw);
        $plantingDate = vayuma_farm_planting_date_valid($plantingRaw);
        $consent = ($_POST['agronomic_consent'] ?? '') === '1';
        $secondaryRaw = $_POST['secondary_crops'] ?? [];
        if (!is_array($secondaryRaw)) $secondaryRaw = [];
        $secondaryDatesRaw = $_POST['secondary_dates'] ?? [];
        if (!is_array($secondaryDatesRaw)) $secondaryDatesRaw = [];

        $errors = [];
        $entry = vayuma_crop_catalogue_entry($primaryCatalogue);
        $usingCatalogue = $entry !== null && $primaryCatalogue !== '__other__' && $primaryCatalogue !== '';
        if (!$usingCatalogue && $primaryOther === '') {
            $errors['primary_crop'] = 'Choose your main crop or livestock, or type it under “Other”.';
        }
        if ($usingCatalogue) {
            $cropName = $entry['name'];
            $category = $entry['crop_category'];
            $productionType = $entry['production_type'];
        } else {
            $cropName = mb_substr($primaryOther, 0, 120, 'UTF-8');
            if ($primaryOther !== '' && !in_array($customType, ['seasonal', 'perennial', 'livestock'], true)) {
                $errors['primary_crop_type'] = 'Tell us whether this is a seasonal crop, a perennial crop or livestock.';
            }
            $category = $customType === 'livestock' ? 'livestock' : 'crop';
            $productionType = ($customType === 'perennial' || $customType === 'livestock') ? 'perennial' : 'seasonal';
        }
        $primaryKey = mb_strtolower(trim($cropName), 'UTF-8');
        $isPerennialCrop = $productionType === 'perennial' && $category === 'crop';
        $isSeasonalCrop = $productionType === 'seasonal' && $category === 'crop';
        if ($isPerennialCrop) {
            if ($plantationType === '' || !in_array($plantationType, vayuma_plantation_type_options(), true)) $errors['plantation_type'] = 'Choose the plantation type for this perennial crop.';
            if ($establishmentDate === null) $errors['establishment_date'] = 'Enter the date the plantation was established (today or earlier).';
        }
        if ($isSeasonalCrop && $plantingRaw !== '' && $plantingDate === null) {
            $errors['planting_date'] = 'Enter a planting date within the last 5 years, or up to 120 days ahead if you are planning it.';
        }

        // Other crops: catalogue names only, unique, never the main crop, max 10.
        $secondary = [];
        foreach ($secondaryRaw as $rawName) {
            if (!is_string($rawName)) continue;
            $secEntry = vayuma_crop_catalogue_entry($rawName);
            if (!$secEntry) continue;
            $key = mb_strtolower($secEntry['name'], 'UTF-8');
            if ($key === $primaryKey || isset($secondary[$key])) continue;
            $secDate = null;
            if ($secEntry['crop_category'] === 'crop' && $secEntry['production_type'] === 'seasonal') {
                $dateRaw = $secondaryDatesRaw[$secEntry['name']] ?? '';
                $secDate = is_string($dateRaw) ? vayuma_farm_planting_date_valid($dateRaw) : null;
            }
            $secondary[$key] = $secEntry + ['planting_date' => $secDate];
            if (count($secondary) >= 10) break;
        }

        $old = ['primary_crop' => $primaryCatalogue, 'primary_crop_other' => $primaryOther,
            'primary_crop_type' => $customType, 'plantation_type' => $plantationType,
            'establishment_date' => $establishmentRaw, 'planting_date' => $plantingRaw,
            'secondary_crops' => array_values(array_map(static fn($r) => $r['name'], $secondary)),
            'secondary_dates' => array_map('strval', array_filter($secondaryDatesRaw, 'is_string')),
            'agronomic_consent' => $consent ? '1' : ''];
        if (!$consent) $errors['agronomic_consent'] = 'VAYUMA needs your permission to use this information for recommendations.';
        if ($errors) { $conn->rollback(); farm_setup_fail($step, $errors, $old, $farmId); }

        // Desired crop set, keyed by lower-cased name.
        $desired = [$primaryKey => [
            'name' => $cropName, 'category' => $category, 'type' => $productionType, 'primary' => 1,
            'planting' => $isSeasonalCrop ? $plantingDate : null,
            'plantation' => $isPerennialCrop ? $plantationType : null,
            'established' => $isPerennialCrop ? $establishmentDate : null,
        ]];
        foreach ($secondary as $key => $sec) {
            $desired[$key] = ['name' => $sec['name'], 'category' => $sec['crop_category'], 'type' => $sec['production_type'], 'primary' => 0,
                'planting' => $sec['planting_date'], 'plantation' => null, 'established' => null];
        }

        // Reconcile in place (upsert by name) instead of delete + insert, so a
        // re-save keeps crop ids — and the calendar rows that cascade from them.
        $existing = [];
        $cur = $conn->prepare('SELECT id, crop_name, planting_date, establishment_date' . vayuma_crop_stage_lock_select($conn) . ' FROM farm_crops WHERE farm_id=? FOR UPDATE');
        if (!$cur) throw new RuntimeException('Crop save unavailable');
        $cur->bind_param('i', $farmId); $cur->execute();
        $curRes = $cur->get_result();
        while ($r = $curRes->fetch_assoc()) {
            $k = mb_strtolower(trim((string)$r['crop_name']), 'UTF-8');
            if (isset($existing[$k])) {
                $existing[$k]['dupes'][] = (int)$r['id'];
                if (!empty($r['stage_locked_at'])) $existing[$k]['dupe_locked'] = true;
                continue;
            }
            $existing[$k] = ['id' => (int)$r['id'], 'name' => (string)$r['crop_name'], 'planting' => $r['planting_date'], 'established' => $r['establishment_date'], 'locked' => !empty($r['stage_locked_at']), 'dupes' => []];
        }
        $cur->close();

        $upd = $conn->prepare('UPDATE farm_crops SET crop_name=?, crop_category=?, production_type=?, is_primary=?, planting_date=?, plantation_type=?, establishment_date=? WHERE id=? AND farm_id=?');
        $ins = $conn->prepare('INSERT INTO farm_crops (farm_id, crop_name, crop_category, production_type, is_primary, planting_date, plantation_type, establishment_date) VALUES (?,?,?,?,?,?,?,?)');
        $del = $conn->prepare('DELETE FROM farm_crops WHERE id=? AND farm_id=?');
        if (!$upd || !$ins || !$del) throw new RuntimeException('Crop save unavailable');
        $newCropIds = []; $reanchoredCropIds = []; $keepIds = [];
        foreach ($desired as $key => $row) {
            if (isset($existing[$key])) {
                $id = $existing[$key]['id'];
                /* Locked crops keep their planting / establishment dates. */
                $anchorMoved = vayuma_crop_anchor_changed($existing[$key]['planting'], $existing[$key]['established'], $row['planting'], $row['established']);
                $lockErr = vayuma_crop_lock_reconcile_error($row['name'], !empty($existing[$key]['locked']), false, $anchorMoved);
                if ($lockErr !== null) { $conn->rollback(); farm_setup_fail($step, ['primary_crop' => $lockErr], $old, $farmId); }
                if (!empty($existing[$key]['dupe_locked'])) { $conn->rollback(); farm_setup_fail($step, ['primary_crop' => vayuma_crop_lock_reconcile_error($row['name'], true, true, false)], $old, $farmId); }
                $upd->bind_param('sssisssii', $row['name'], $row['category'], $row['type'], $row['primary'], $row['planting'], $row['plantation'], $row['established'], $id, $farmId);
                if (!$upd->execute()) throw new RuntimeException('Crop save failed');
                $oldAnchor = $row['type'] === 'perennial' ? $existing[$key]['established'] : $existing[$key]['planting'];
                $newAnchor = $row['type'] === 'perennial' ? $row['established'] : $row['planting'];
                if ((string)$oldAnchor !== (string)$newAnchor) $reanchoredCropIds[$id] = $row['name'];
                $keepIds[$id] = true;
                foreach ($existing[$key]['dupes'] as $dupeId) { $del->bind_param('ii', $dupeId, $farmId); $del->execute(); }
            } else {
                $ins->bind_param('isssisss', $farmId, $row['name'], $row['category'], $row['type'], $row['primary'], $row['planting'], $row['plantation'], $row['established']);
                if (!$ins->execute()) throw new RuntimeException('Crop save failed');
                $id = (int)$ins->insert_id;
                $newCropIds[$id] = $row['name'];
                $keepIds[$id] = true;
            }
        }
        foreach ($existing as $ex) {
            foreach (array_merge([$ex['id']], $ex['dupes']) as $exId) {
                if (isset($keepIds[$exId])) continue;
                /* A locked crop is never deleted (or recreated unlocked) by re-saving the farm. */
                $lockErr = vayuma_crop_lock_reconcile_error((string)($ex['name'] ?? ''), !empty($ex['locked']) || !empty($ex['dupe_locked']), true, false);
                if ($lockErr !== null) { $conn->rollback(); farm_setup_fail($step, ['primary_crop' => $lockErr], $old, $farmId); }
                $del->bind_param('ii', $exId, $farmId);
                if (!$del->execute()) throw new RuntimeException('Crop save failed');
            }
        }
        $upd->close(); $ins->close(); $del->close();

        $now = date('Y-m-d H:i:s');
        farm_setup_progress_upsert($conn, $userId, ['current_step' => 'review', 'baseline_done' => 1, 'active_farm_id' => $farmId, 'agronomic_consent_at' => $now]);
        $conn->commit();
        $_SESSION['active_farm_id'] = $farmId;
        $_SESSION['fw_farm_id'] = $farmId;
        /* Dashboard sync: the enterprise set changed, so rebuild the checklist (never fatal). */
        try {
            syncFarmerDashboardState($conn, $userId, $farmId);
        } catch (Throwable $syncError) {
            error_log('VAYUMA dashboard sync skipped.');
        }
        require_once __DIR__ . '/../lib/ai/events.php';
        foreach ($newCropIds as $savedCropId => $savedName) {
            vayuma_ai_event_publish($conn, 'crop_registered', $userId, 'farm_crop', $savedCropId, ['farm_id' => $farmId]);
        }
        // Build the deterministic calendar for every new or re-dated crop so the
        // dashboard and daily checklist have real activities from day one. A
        // missing rules table never blocks onboarding.
        try {
            require_once __DIR__ . '/../lib/agronomy_scheduler.php';
            foreach ($newCropIds as $savedCropId => $savedName) {
                try { vayuma_schedule_generate($conn, $farmId, $userId, (int)$savedCropId, 'Farm setup', $userId); }
                catch (Throwable $scheduleError) { error_log('VAYUMA setup schedule skipped: ' . $scheduleError->getMessage()); }
            }
            foreach ($reanchoredCropIds as $savedCropId => $savedName) {
                try { vayuma_schedule_recalculate($conn, $farmId, $userId, (int)$savedCropId, 'Planting/establishment date changed during farm setup', $userId); }
                catch (Throwable $scheduleError) { error_log('VAYUMA setup reschedule skipped: ' . $scheduleError->getMessage()); }
            }
        } catch (Throwable $schedulerError) {
            error_log('VAYUMA setup scheduler unavailable: ' . $schedulerError->getMessage());
        }
        unset($_SESSION['farm_setup_errors'], $_SESSION['farm_setup_old']);
        header('Location: ../farm_setup.php?step=review&farm_id=' . $farmId . '&saved=1');
        exit;
    }

    /* ================= STEP: REVIEW (finalize) ================= */
    if ($step === 'review') {
        $farmId = (int)($_POST['farm_id'] ?? 0);
        $farm = farm_setup_owned_farm($conn, $farmId, $userId);
        if (!$farm) { $conn->rollback(); farm_setup_fail($step, ['farm' => 'That farm was not found on your account.'], [], 0); }
        $prog = $conn->prepare('SELECT identity_done, location_done, baseline_done, active_farm_id, agronomic_consent_at FROM farmer_onboarding_progress WHERE user_id=? LIMIT 1 FOR UPDATE');
        if (!$prog) throw new RuntimeException('Progress unavailable');
        $prog->bind_param('i', $userId); $prog->execute();
        $flags = $prog->get_result()->fetch_assoc(); $prog->close();
        $ready = $flags
            && (int)$flags['identity_done'] === 1
            && (int)$flags['location_done'] === 1
            && (int)$flags['baseline_done'] === 1
            && (int)($flags['active_farm_id'] ?? 0) === $farmId
            && !empty($flags['agronomic_consent_at']);
        // Progress flags alone are not proof that all required data was saved:
        // verify the selected, owned farm has a usable location and a primary
        // enterprise before allowing either setup path to become complete.
        if ($ready) {
            $required = $conn->prepare(
                'SELECT EXISTS(SELECT 1 FROM farm_locations fl WHERE fl.farm_id=? AND '
                . '((NULLIF(TRIM(fl.county_name), \'\') IS NOT NULL) OR (fl.latitude IS NOT NULL AND fl.longitude IS NOT NULL))) AS has_location, '
                . 'EXISTS(SELECT 1 FROM farm_crops fc WHERE fc.farm_id=? AND fc.is_primary=1 AND NULLIF(TRIM(fc.crop_name), \'\') IS NOT NULL) AS has_primary'
            );
            if (!$required) throw new RuntimeException('Setup validation unavailable');
            $required->bind_param('ii', $farmId, $farmId);
            if (!$required->execute()) { $required->close(); throw new RuntimeException('Setup validation unavailable'); }
            $requiredData = $required->get_result()->fetch_assoc() ?: [];
            $required->close();
            $ready = (int)($requiredData['has_location'] ?? 0) === 1 && (int)($requiredData['has_primary'] ?? 0) === 1;
        }
        if (!$ready) {
            $conn->rollback();
            farm_setup_fail($step, ['farm' => 'Complete the saved farm details, location, primary crop and consent before finishing setup.'], [], $farmId);
        }
        // Put completed farmer profiles into the staff review queue. Never
        // auto-approve account identity from farm setup alone.
        $reviewInfo = $conn->prepare(
            'SELECT fl.county_name, NULLIF(CONCAT_WS(\', \', NULLIF(fl.sub_county_name, \'\'), NULLIF(fl.ward_name, \'\'), NULLIF(fl.village, \'\')), \'\') AS location, u.phone
             FROM farm_locations fl INNER JOIN users u ON u.id=? WHERE fl.farm_id=? LIMIT 1'
        );
        if (!$reviewInfo) throw new RuntimeException('Verification review data unavailable');
        $reviewInfo->bind_param('ii', $userId, $farmId);
        if (!$reviewInfo->execute()) { $reviewInfo->close(); throw new RuntimeException('Verification review data unavailable'); }
        $reviewData = $reviewInfo->get_result()->fetch_assoc();
        $reviewInfo->close();
        $reviewCounty = trim((string)($reviewData['county_name'] ?? ''));
        if ($reviewCounty !== '') {
            $reviewRole = 'farmer';
            $reviewName = (string)$farm['farm_name'];
            $reviewLocation = (string)($reviewData['location'] ?? '');
            $reviewPhone = (string)($reviewData['phone'] ?? '');
            $reviewProfile = $conn->prepare(
                "INSERT INTO stakeholder_profiles (user_id, role, organization_name, county, location, contact_phone, verification_status, profile_completed)
                 VALUES (?, ?, ?, ?, NULLIF(?, ''), NULLIF(?, ''), 'pending', 1)
                 ON DUPLICATE KEY UPDATE role=VALUES(role), organization_name=VALUES(organization_name), county=VALUES(county),
                   location=VALUES(location), contact_phone=VALUES(contact_phone),
                   verification_status=IF(verification_status='verified', 'verified', 'pending'), profile_completed=1"
            );
            if (!$reviewProfile) throw new RuntimeException('Verification review queue unavailable');
            $reviewProfile->bind_param('isssss', $userId, $reviewRole, $reviewName, $reviewCounty, $reviewLocation, $reviewPhone);
            if (!$reviewProfile->execute()) { $reviewProfile->close(); throw new RuntimeException('Verification review queue unavailable'); }
            $reviewProfile->close();
        }
        farm_setup_progress_upsert($conn, $userId, ['current_step' => 'done', 'review_done' => 1, 'active_farm_id' => $farmId]);
        // Keep the lifecycle profile (the dashboard gate's sole completion
        // source), primary farm and its daily state in the same transaction as
        // legacy progress. Repeated final POSTs remain safe: completion time is
        // preserved and the farm remains explicitly ownership-checked.
        $completion = vayuma_complete_farmer_setup($conn, $userId, $farmId);
        if (!in_array($completion['status'] ?? '', ['synced', 'unavailable'], true)) {
            throw new RuntimeException('Setup completion unavailable');
        }
        $conn->commit();
        $_SESSION['active_farm_id'] = $farmId;
        $_SESSION['fw_farm_id'] = $farmId;
        require_once __DIR__ . '/../lib/funnel_measurement.php';
        vayuma_funnel_measure($conn, 'farm_setup_complete');
        require_once __DIR__ . '/../lib/ai/events.php';
        vayuma_ai_event_publish($conn, 'farm_setup_completed', $userId, 'farm', $farmId, []);
        // Tell the farmer everything is ready, and seed today's checklist.
        try {
            require_once __DIR__ . '/../lib/farm_daily_plan.php';
            vayuma_daily_plan_setup_complete($conn, $userId, $farmId, (string)$farm['farm_name']);
        } catch (Throwable $planError) {
            error_log('VAYUMA setup-complete follow-up skipped: ' . $planError->getMessage());
        }
        unset($_SESSION['farm_setup_errors'], $_SESSION['farm_setup_old']);
        $_SESSION['fd_save_flash'] = ['ok', 'Farm setup complete — weather, spray windows and playbooks now use your farm.'];
        header('Location: ../farmer_dashboard.php?farm_id=' . $farmId . '&setup=done');
        exit;
    }

    $conn->rollback();
    header('Location: ../farm_setup.php');
    exit;
} catch (Throwable $e) {
    try { $conn->rollback(); } catch (Throwable $ignored) {}
    error_log('VAYUMA farm setup step failed.');
    $_SESSION['farm_setup_flash'] = 'We could not save that step. Check your connection and try again — your earlier answers are safe.';
    header('Location: ../farm_setup.php?step=' . $step . (isset($farmId) && $farmId > 0 ? '&farm_id=' . $farmId : ''));
    exit;
}
