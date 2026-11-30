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

function farm_setup_progress_upsert(mysqli $conn, int $userId, array $fields): void {
    $stmt = $conn->prepare(
        'INSERT INTO farmer_onboarding_progress (user_id, current_step, identity_done, location_done, baseline_done, review_done, active_farm_id, agronomic_consent_at)
         VALUES (?, ?, 0, 0, 0, 0, NULL, NULL)
         ON DUPLICATE KEY UPDATE updated_at = CURRENT_TIMESTAMP'
    );
    if (!$stmt) throw new RuntimeException('Progress unavailable');
    $init = 'welcome';
    $stmt->bind_param('is', $userId, $init);
    $stmt->execute(); $stmt->close();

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
    $stmt->bind_param($types, ...$vals);
    $stmt->execute(); $stmt->close();
}

/** Fetch a farm only if it belongs to the signed-in farmer. */
function farm_setup_owned_farm(mysqli $conn, int $farmId, int $userId): ?array {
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

        $village = trim((string)($_POST['village'] ?? ''));
        $manualMode = ($_POST['location_mode'] ?? '') === 'manual';
        $countyId = (int)($_POST['county_id'] ?? 0);
        $subCountyId = (int)($_POST['sub_county_id'] ?? 0);
        $wardId = (int)($_POST['ward_id'] ?? 0);
        $countyName = trim((string)($_POST['county_name'] ?? ''));
        $subCountyName = trim((string)($_POST['sub_county_name'] ?? ''));
        $wardName = trim((string)($_POST['ward_name'] ?? ''));

        $old = ['location_mode' => $manualMode ? 'manual' : 'catalogue', 'county_id' => $countyId,
            'sub_county_id' => $subCountyId, 'ward_id' => $wardId, 'village' => $village,
            'county_name' => $countyName, 'sub_county_name' => $subCountyName, 'ward_name' => $wardName];
        $errors = [];
        if (mb_strlen($village, 'UTF-8') > 150) $errors['village'] = 'Village/estate can be up to 150 characters.';

        if ($manualMode) {
            // Clearly labelled manual fallback — names only, no verified lookup.
            $static = vayuma_kenya_counties_static();
            $countyOk = false;
            foreach ($static as $c) if (strcasecmp($c, $countyName) === 0) { $countyName = $c; $countyOk = true; break; }
            if (!$countyOk) $errors['county_name'] = 'Select the county your farm is in.';
            if (mb_strlen($subCountyName, 'UTF-8') > 120) $errors['sub_county_name'] = 'Sub-county can be up to 120 characters.';
            if (mb_strlen($wardName, 'UTF-8') > 120) $errors['ward_name'] = 'Ward can be up to 120 characters.';
            if ($errors) { $conn->rollback(); farm_setup_fail($step, $errors, $old, $farmId); }
            $stmt = $conn->prepare(
                'INSERT INTO farm_locations (farm_id, county_name, sub_county_name, ward_name, village, location_source)
                 VALUES (?,?,?,?,?, "manual")
                 ON DUPLICATE KEY UPDATE county_id=NULL, sub_county_id=NULL, ward_id=NULL,
                   county_name=VALUES(county_name), sub_county_name=VALUES(sub_county_name),
                   ward_name=VALUES(ward_name), village=VALUES(village), location_source="manual"'
            );
            if (!$stmt) throw new RuntimeException('Location save unavailable');
            $stmt->bind_param('issss', $farmId, $countyName, $subCountyName, $wardName, $village);
        } else {
            // Verified catalogue path: county → sub-county → ward must form a valid chain.
            if ($countyId < 1) $errors['county_id'] = 'Select the county your farm is in.';
            if ($subCountyId < 1) $errors['sub_county_id'] = 'Select the sub-county.';
            if ($wardId < 1) $errors['ward_id'] = 'Select the ward.';
            if ($errors) { $conn->rollback(); farm_setup_fail($step, $errors, $old, $farmId); }
            $check = $conn->prepare(
                "SELECT c.id FROM administrative_units c
                 INNER JOIN administrative_units s ON s.parent_id=c.id AND s.unit_type='sub_county'
                 INNER JOIN administrative_units w ON w.parent_id=s.id AND w.unit_type='ward'
                 WHERE c.id=? AND c.unit_type='county' AND s.id=? AND w.id=? AND c.is_active=1 AND s.is_active=1 AND w.is_active=1 LIMIT 1"
            );
            if (!$check) throw new RuntimeException('Location validation unavailable');
            $check->bind_param('iii', $countyId, $subCountyId, $wardId);
            $check->execute();
            $chain = $check->get_result()->fetch_assoc();
            $check->close();
            if (!$chain) {
                $conn->rollback();
                farm_setup_fail($step, ['ward_id' => 'The selected county, sub-county and ward do not match. Choose again or use manual entry.'], $old, $farmId);
            }
            $stmt = $conn->prepare(
                'INSERT INTO farm_locations (farm_id, county_id, sub_county_id, ward_id, county_name, sub_county_name, ward_name, village, location_source)
                 VALUES (?,?,?,?,?,?,?,?,"catalogue")
                 ON DUPLICATE KEY UPDATE county_id=VALUES(county_id), sub_county_id=VALUES(sub_county_id),
                   ward_id=VALUES(ward_id), county_name=VALUES(county_name), sub_county_name=VALUES(sub_county_name),
                   ward_name=VALUES(ward_name), village=VALUES(village), location_source="catalogue"'
            );
            if (!$stmt) throw new RuntimeException('Location save unavailable');
            $nameSql = 'SELECT unit_type, name FROM administrative_units WHERE id IN (?,?,?)';
            $nameStmt = $conn->prepare($nameSql);
            if (!$nameStmt) throw new RuntimeException('Location names unavailable');
            $nameStmt->bind_param('iii', $countyId, $subCountyId, $wardId);
            $nameStmt->execute();
            $nameRes = $nameStmt->get_result();
            $names = ['county' => '', 'sub_county' => '', 'ward' => ''];
            while ($r = $nameRes->fetch_assoc()) $names[$r['unit_type']] = (string)$r['name'];
            $nameStmt->close();
            $stmt->bind_param('iiiissss', $farmId, $countyId, $subCountyId, $wardId, $names['county'], $names['sub_county'], $names['ward'], $village);
        }
        if (!$stmt->execute()) throw new RuntimeException('Location save failed');
        $stmt->close();

        farm_setup_progress_upsert($conn, $userId, ['current_step' => 'baseline', 'location_done' => 1, 'active_farm_id' => $farmId]);
        $conn->commit();
        unset($_SESSION['farm_setup_errors'], $_SESSION['farm_setup_old']);
        header('Location: ../farm_setup.php?step=baseline&farm_id=' . $farmId . '&saved=1');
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
        $establishmentDate = vayuma_farm_date_valid($_POST['establishment_date'] ?? '');
        $plantingDate = vayuma_farm_date_valid($_POST['planting_date'] ?? '');
        $consent = ($_POST['agronomic_consent'] ?? '') === '1';
        $secondary = $_POST['secondary_crops'] ?? [];
        if (!is_array($secondary)) $secondary = [];
        $secondary = array_slice(array_map('strval', $secondary), 0, 6);

        $old = ['primary_crop' => $primaryCatalogue, 'primary_crop_other' => $primaryOther,
            'primary_crop_type' => $customType, 'plantation_type' => $plantationType,
            'establishment_date' => (string)($_POST['establishment_date'] ?? ''),
            'planting_date' => (string)($_POST['planting_date'] ?? ''), 'secondary_crops' => $secondary];

        $errors = [];
        $entry = vayuma_crop_catalogue_entry($primaryCatalogue);
        $usingCatalogue = $entry !== null && strcasecmp($primaryCatalogue, '__other__') !== 0 && $primaryCatalogue !== '';
        if (!$usingCatalogue && $primaryOther === '') {
            $errors['primary_crop'] = 'Choose your main crop or livestock, or type it under “Other”.';
        }
        if ($usingCatalogue) {
            $cropName = $entry['name'];
            $category = $entry['crop_category'] === 'livestock' ? 'livestock' : 'crop';
            $productionType = $entry['production_type'];
        } else {
            $cropName = mb_substr($primaryOther, 0, 120, 'UTF-8');
            $category = 'crop';
            $productionType = $customType === 'perennial' ? 'perennial' : ($customType === 'livestock' ? 'perennial' : 'seasonal');
            if ($customType === 'livestock') $category = 'livestock';
        }
        if ($productionType === 'perennial' && $category === 'crop') {
            if ($plantationType === '' || !in_array($plantationType, vayuma_plantation_type_options(), true)) $errors['plantation_type'] = 'Choose the plantation type for this perennial crop.';
            if ($establishmentDate === null) $errors['establishment_date'] = 'Enter the year/date the plantation was established.';
        }
        if (!$consent) $errors['agronomic_consent'] = 'VAYUMA needs your permission to use this information for recommendations.';
        if ($errors) { $conn->rollback(); farm_setup_fail($step, $errors, $old, $farmId); }

        // Replace the farm's crop set atomically (idempotent re-submits).
        $del = $conn->prepare('DELETE FROM farm_crops WHERE farm_id=?');
        if (!$del) throw new RuntimeException('Crop save unavailable');
        $del->bind_param('i', $farmId); $del->execute(); $del->close();
        $ins = $conn->prepare('INSERT INTO farm_crops (farm_id, crop_name, crop_category, production_type, is_primary, planting_date, plantation_type, establishment_date) VALUES (?,?,?,?,1,?,?,?)');
        if (!$ins) throw new RuntimeException('Crop save unavailable');
        $pp = $plantingDate; $pt = ($category === 'crop' && $productionType === 'perennial') ? $plantationType : null; $ed = ($category === 'crop' && $productionType === 'perennial') ? $establishmentDate : null;
        $ins->bind_param('issssss', $farmId, $cropName, $category, $productionType, $pp, $pt, $ed);
        if (!$ins->execute()) throw new RuntimeException('Crop save failed');
        $ins->close();
        $ins2 = $conn->prepare('INSERT INTO farm_crops (farm_id, crop_name, crop_category, production_type, is_primary) VALUES (?,?,?,?,0)');
        if (!$ins2) throw new RuntimeException('Crop save unavailable');
        $catalogue = vayuma_crop_catalogue();
        $savedCropIds = [(int)$conn->insert_id];
        foreach ($secondary as $name) {
            $secEntry = vayuma_crop_catalogue_entry($name);
            if (!$secEntry) continue;
            $secName = $secEntry['name'];
            $secCategory = $secEntry['crop_category'];
            $secType = $secEntry['production_type'];
            $ins2->bind_param('isss', $farmId, $secName, $secCategory, $secType);
            if (!$ins2->execute()) throw new RuntimeException('Crop save failed');
            $savedCropIds[] = (int)$ins2->insert_id;
        }
        $ins2->close();

        $now = date('Y-m-d H:i:s');
        farm_setup_progress_upsert($conn, $userId, ['current_step' => 'review', 'baseline_done' => 1, 'active_farm_id' => $farmId, 'agronomic_consent_at' => $now]);
        $conn->commit();
        require_once __DIR__ . '/../lib/ai/events.php';
        foreach ($savedCropIds as $savedCropId) {
            vayuma_ai_event_publish($conn, 'crop_registered', $userId, 'farm_crop', $savedCropId, ['farm_id' => $farmId]);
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
        $prog = $conn->prepare('SELECT identity_done, location_done, baseline_done FROM farmer_onboarding_progress WHERE user_id=? LIMIT 1');
        if (!$prog) throw new RuntimeException('Progress unavailable');
        $prog->bind_param('i', $userId); $prog->execute();
        $flags = $prog->get_result()->fetch_assoc(); $prog->close();
        if (!$flags || !(int)$flags['identity_done'] || !(int)$flags['location_done'] || !(int)$flags['baseline_done']) {
            $conn->rollback();
            farm_setup_fail($step, ['farm' => 'Complete every step before finishing setup.'], [], $farmId);
        }
        farm_setup_progress_upsert($conn, $userId, ['current_step' => 'done', 'review_done' => 1]);
        $conn->commit();
        require_once __DIR__ . '/../lib/funnel_measurement.php';
        vayuma_funnel_measure($conn, 'farm_setup_complete');
        require_once __DIR__ . '/../lib/ai/events.php';
        vayuma_ai_event_publish($conn, 'farm_setup_completed', $userId, 'farm', $farmId, []);
        unset($_SESSION['farm_setup_errors'], $_SESSION['farm_setup_old']);
        header('Location: ../farmer_dashboard.php?farm=' . $farmId);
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
