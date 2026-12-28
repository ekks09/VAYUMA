<?php
session_start();
require_once __DIR__ . '/../includes/csrf.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !vayuma_csrf_valid()) {
    http_response_code(403);
    exit('Your session expired. Refresh the profile form and try again.');
}
if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: ../login.php'); exit;
}
if (($_SESSION['role'] ?? '') !== 'farmer') { http_response_code(403); exit('Access denied.'); }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { header('Location: ../profile_setup.php'); exit; }
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/crop_stage_service.php';
require_once __DIR__ . '/../includes/farmer_identity.php';
require_once __DIR__ . '/../includes/onboarding_config.php';
require_once __DIR__ . '/../includes/farm_setup_catalogue.php';

/*
| Onboarding stays low-friction: only the essentials are required.
|   Required : county, farm_size (+unit, defaults acres), main_crops
|   Optional : farm_name, sub_county (ward), farm_location, farming_experience,
|              soil_type, irrigation, secondary_crop
| No document or photo uploads are part of farmer onboarding.
*/
$farmerId = vayuma_farmer_id_normalize(is_string($_POST['farmer_id'] ?? null) ? $_POST['farmer_id'] : '');

$limits = ['farm_name'=>150, 'county'=>120, 'sub_county'=>120, 'farm_location'=>180,
    'farm_size'=>40, 'farm_size_unit'=>40, 'farming_experience'=>60,
    'main_crops'=>255, 'soil_type'=>100, 'irrigation'=>100, 'secondary_crop'=>255];
$required = ['county', 'farm_size', 'main_crops'];
$data = [];
foreach ($limits as $key => $max) {
    $value = $_POST[$key] ?? '';
    $data[$key] = is_string($value) ? trim($value) : '';
    if (mb_strlen($data[$key], 'UTF-8') > $max) $data[$key] = mb_substr($data[$key], 0, $max, 'UTF-8');
    if (in_array($key, $required, true) && $data[$key] === '') {
        $_SESSION['farm_profile_error'] = 'Please complete the required fields: county, farm size and what you grow.';
        $_SESSION['farm_profile_old'] = $data;
        header('Location: ../profile_setup.php'); exit;
    }
}
if (($data['farm_size_unit'] ?? '') === '') $data['farm_size_unit'] = 'acres';

if ($farmerId !== '' && !vayuma_farmer_id_valid($farmerId)) {
    $_SESSION['farm_profile_error'] = 'Enter a valid National ID number — digits only, 5 to 20 digits (no letters, spaces or dashes).';
    $_SESSION['farm_profile_old'] = $data;
    header('Location: ../profile_setup.php'); exit;
}
$userId = (int) $_SESSION['user_id'];
try {
    if (!$conn->begin_transaction()) throw new RuntimeException('Profile save unavailable');
    // Serialize saves for this user even though the attached schema lacks a unique user_id index.
    $lock = $conn->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');
    $lock->bind_param('i', $userId); $lock->execute();
    $user = $lock->get_result()->fetch_assoc(); $lock->close();
    if (!$user) throw new RuntimeException('User unavailable');
    $idColumnReady = vayuma_schema_has_column($conn, 'farmer_profiles', 'farmer_id');
    if ($farmerId !== '' && !$idColumnReady) {
        // Legacy schema without ID storage: the profile still saves; the ID
        // write is skipped and the gap is logged for operators.
        error_log('VAYUMA farmer ID storage column missing; ID not persisted.');
    }
    $idSelect = vayuma_schema_select($conn, 'farmer_profiles', '', 'farmer_id', 'NULL', 'farmer_id');
    $lookup = $conn->prepare('SELECT id, farm_name, county, sub_county, farm_location, farm_size, farm_size_unit, farming_experience, main_crops, soil_type, irrigation, secondary_crop, ' . $idSelect . ' FROM farmer_profiles WHERE user_id=? ORDER BY id LIMIT 2');
    $lookup->bind_param('i', $userId); $lookup->execute();
    $result = $lookup->get_result(); $existing = $result->fetch_assoc(); $duplicate = $result->fetch_assoc(); $lookup->close();
    if ($duplicate) {
        $conn->rollback();
        $_SESSION['farm_profile_error'] = 'Multiple farm profiles were found. Please contact support before editing.';
        header('Location: ../profile_setup.php'); exit;
    }
    // Deferred fields stay untouched when left blank: keep stored values on
    // update; fall back to sensible defaults on first save.
    if ($existing) {
        foreach (['farm_name','sub_county','farm_location','farming_experience','soil_type','irrigation','secondary_crop'] as $deferredKey) {
            if ($data[$deferredKey] === '' && isset($existing[$deferredKey])) $data[$deferredKey] = (string)$existing[$deferredKey];
        }
    }
    if ($data['farm_name'] === '') {
        $accountName = trim((string)($_SESSION['full_name'] ?? ''));
        $data['farm_name'] = $accountName !== '' ? mb_substr($accountName . ' Farm', 0, $limits['farm_name'], 'UTF-8') : 'My Farm';
    }
    if ($data['farm_location'] === '') $data['farm_location'] = $data['sub_county'];
    // Carry forward an already-encrypted ID (from a claimed staff record or an
    // existing profile row). A typed ID is encrypted below; carried ciphertext
    // is stored as-is and never re-encrypted.
    $farmerIdCipherCarried = '';
    if ($farmerId === '' && $idColumnReady) {
        $farmerIdCipherCarried = trim((string)($existing['farmer_id_ciphertext'] ?? ''));
        if ($farmerIdCipherCarried === '') {
            try {
                $claimed = $conn->prepare("SELECT farmer_id_ciphertext FROM onboarding_records WHERE claimed_by_user_id=? AND stakeholder_role='farmer' LIMIT 1");
                if ($claimed) {
                    $claimed->bind_param('i', $userId);
                    if ($claimed->execute()) $farmerIdCipherCarried = trim((string)($claimed->get_result()->fetch_assoc()['farmer_id_ciphertext'] ?? ''));
                    $claimed->close();
                }
            } catch (Throwable $claimError) {
                error_log('VAYUMA onboarding ID carry-forward skipped.');
            }
        }
        if ($farmerIdCipherCarried === '') {
            $legacyPlain = trim((string)($existing['farmer_id'] ?? ''));
            if ($legacyPlain !== '') {
                try { $farmerIdCipherCarried = vayuma_farmer_id_encrypt($legacyPlain); }
                catch (Throwable $legacyEncryptError) { $farmerIdCipherCarried = ''; }
            }
        }
    }
    if ($existing) {
        $stmt = $conn->prepare('UPDATE farmer_profiles SET farm_name=?, county=?, sub_county=?, farm_location=?, farm_size=?, farm_size_unit=?, farming_experience=?, main_crops=?, soil_type=?, irrigation=?, secondary_crop=? WHERE id=? AND user_id=?');
        $id = (int)$existing['id'];
        $stmt->bind_param('sssssssssssii', $data['farm_name'], $data['county'], $data['sub_county'], $data['farm_location'], $data['farm_size'], $data['farm_size_unit'], $data['farming_experience'], $data['main_crops'], $data['soil_type'], $data['irrigation'], $data['secondary_crop'], $id, $userId);
    } else {
        $stmt = $conn->prepare('INSERT INTO farmer_profiles (user_id,farm_name,county,sub_county,farm_location,farm_size,farm_size_unit,farming_experience,main_crops,soil_type,irrigation,secondary_crop) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->bind_param('isssssssssss', $userId, $data['farm_name'], $data['county'], $data['sub_county'], $data['farm_location'], $data['farm_size'], $data['farm_size_unit'], $data['farming_experience'], $data['main_crops'], $data['soil_type'], $data['irrigation'], $data['secondary_crop']);
    }
    if (!$stmt->execute()) throw new RuntimeException('Profile save failed');
    $stmt->close();
    if ($idColumnReady) {
        // Encrypted before persistence: the raw ID is never written. A
        // missing or broken ID key stores nothing and says so in the log.
        $farmerIdCipher = null;
        if ($farmerId !== '') {
            try {
                $farmerIdCipher = vayuma_farmer_id_encrypt($farmerId);
            } catch (Throwable $idEncryptError) {
                error_log('VAYUMA farmer ID encryption unavailable; ID not persisted.');
                $farmerIdCipher = null;
            }
        } elseif ($farmerIdCipherCarried !== '') {
            $farmerIdCipher = $farmerIdCipherCarried;
        }
        $saveId = $conn->prepare('UPDATE farmer_profiles SET farmer_id_ciphertext=?, farmer_id=NULL WHERE user_id=?');
        if (!$saveId) throw new RuntimeException('Profile save failed');
        $saveId->bind_param('si', $farmerIdCipher, $userId);
        if (!$saveId->execute()) throw new RuntimeException('Profile save failed');
        $saveId->close();
    }

    // Keep the older Profile form and the canonical farm records used by the
    // dashboard/weather widgets in sync. A SAVEPOINT lets the profile remain
    // usable on deployments where the farm setup migrations are not applied.
    $canonicalFarmId = 0;
    try {
        $conn->query('SAVEPOINT vayuma_profile_farm_sync');
        try {
            if (vayuma_schema_has_table($conn, 'farmer_intelligence_profiles')) {
                $primary = $conn->prepare('SELECT primary_farm_id FROM farmer_intelligence_profiles WHERE user_id=? LIMIT 1');
                if ($primary) {
                    $primary->bind_param('i', $userId); $primary->execute();
                    $canonicalFarmId = (int)($primary->get_result()->fetch_assoc()['primary_farm_id'] ?? 0);
                    $primary->close();
                }
            }
            if ($canonicalFarmId > 0) {
                $farmLookup = $conn->prepare('SELECT id FROM farms WHERE id=? AND user_id=? AND status="active" LIMIT 1 FOR UPDATE');
                if ($farmLookup) {
                    $farmLookup->bind_param('ii', $canonicalFarmId, $userId); $farmLookup->execute();
                    if (!$farmLookup->get_result()->fetch_assoc()) $canonicalFarmId = 0;
                    $farmLookup->close();
                } else $canonicalFarmId = 0;
            }
            if ($canonicalFarmId < 1) {
                $farmLookup = $conn->prepare('SELECT id FROM farms WHERE user_id=? AND status="active" ORDER BY id ASC LIMIT 1 FOR UPDATE');
                if ($farmLookup) {
                    $farmLookup->bind_param('i', $userId); $farmLookup->execute();
                    $canonicalFarmId = (int)($farmLookup->get_result()->fetch_assoc()['id'] ?? 0);
                    $farmLookup->close();
                }
            }

            $canonicalSize = vayuma_farm_size_valid($data['farm_size']);
            $canonicalUnit = in_array($data['farm_size_unit'], vayuma_farm_units(), true) ? $data['farm_size_unit'] : 'acres';
            $canonicalName = trim($data['farm_name']) !== '' ? $data['farm_name'] : 'My Farm';
            if ($canonicalFarmId > 0) {
                if ($canonicalSize !== null) {
                    $farmSave = $conn->prepare('UPDATE farms SET farm_name=?, farm_size=?, farm_size_unit=? WHERE id=? AND user_id=?');
                    if (!$farmSave) throw new RuntimeException('Farm sync unavailable');
                    $farmSave->bind_param('sdsii', $canonicalName, $canonicalSize, $canonicalUnit, $canonicalFarmId, $userId);
                } else {
                    $farmSave = $conn->prepare('UPDATE farms SET farm_name=?, farm_size_unit=? WHERE id=? AND user_id=?');
                    if (!$farmSave) throw new RuntimeException('Farm sync unavailable');
                    $farmSave->bind_param('ssii', $canonicalName, $canonicalUnit, $canonicalFarmId, $userId);
                }
            } else {
                if ($canonicalSize !== null) {
                    $farmSave = $conn->prepare('INSERT INTO farms (user_id,farm_name,farm_size,farm_size_unit) VALUES (?,?,?,?)');
                    if (!$farmSave) throw new RuntimeException('Farm sync unavailable');
                    $farmSave->bind_param('isds', $userId, $canonicalName, $canonicalSize, $canonicalUnit);
                } else {
                    $farmSave = $conn->prepare('INSERT INTO farms (user_id,farm_name,farm_size,farm_size_unit) VALUES (?,?,NULL,?)');
                    if (!$farmSave) throw new RuntimeException('Farm sync unavailable');
                    $farmSave->bind_param('iss', $userId, $canonicalName, $canonicalUnit);
                }
            }
            if (!$farmSave->execute()) { $farmSave->close(); throw new RuntimeException('Farm sync failed'); }
            if ($canonicalFarmId < 1) $canonicalFarmId = (int)$conn->insert_id;
            $farmSave->close();
            if ($canonicalFarmId < 1) throw new RuntimeException('Farm sync failed');

            $locationLookup = $conn->prepare('SELECT county_name,sub_county_name,village FROM farm_locations WHERE farm_id=? LIMIT 1 FOR UPDATE');
            if (!$locationLookup) throw new RuntimeException('Farm location sync unavailable');
            $locationLookup->bind_param('i', $canonicalFarmId); $locationLookup->execute();
            $canonicalLocation = $locationLookup->get_result()->fetch_assoc(); $locationLookup->close();
            $locationChanged = !$canonicalLocation
                || trim((string)($canonicalLocation['county_name'] ?? '')) !== $data['county']
                || trim((string)($canonicalLocation['sub_county_name'] ?? '')) !== $data['sub_county']
                || trim((string)($canonicalLocation['village'] ?? '')) !== $data['farm_location'];
            $locationUpdate = $locationChanged
                ? 'county_id=NULL,sub_county_id=NULL,ward_id=NULL,county_name=VALUES(county_name),sub_county_name=VALUES(sub_county_name),ward_name=NULL,village=VALUES(village),latitude=NULL,longitude=NULL,location_source="manual"'
                : 'county_name=VALUES(county_name),sub_county_name=VALUES(sub_county_name),village=VALUES(village)';
            $locSave = $conn->prepare(
                'INSERT INTO farm_locations (farm_id,county_id,sub_county_id,ward_id,county_name,sub_county_name,ward_name,village,latitude,longitude,location_source)
                 VALUES (?,NULL,NULL,NULL,?,?,NULL,?,NULL,NULL,"manual") ON DUPLICATE KEY UPDATE ' . $locationUpdate
            );
            if (!$locSave) throw new RuntimeException('Farm location sync unavailable');
            $canonicalCounty = $data['county']; $canonicalArea = $data['sub_county']; $canonicalVillage = $data['farm_location'];
            $locSave->bind_param('isss', $canonicalFarmId, $canonicalCounty, $canonicalArea, $canonicalVillage);
            if (!$locSave->execute()) { $locSave->close(); throw new RuntimeException('Farm location sync failed'); }
            $locSave->close();

            $cropName = trim($data['main_crops']);
            if ($cropName !== '' && mb_strlen($cropName, 'UTF-8') <= 120) {
                $cropInfo = vayuma_crop_catalogue_entry($cropName);
                $cropName = $cropInfo['name'] ?? $cropName;
                $cropCategory = $cropInfo['crop_category'] ?? 'crop';
                $productionType = $cropInfo['production_type'] ?? 'seasonal';
                $primaryCrop = $conn->prepare('SELECT id' . vayuma_crop_stage_lock_select($conn) . ' FROM farm_crops WHERE farm_id=? AND is_primary=1 ORDER BY id LIMIT 1 FOR UPDATE');
                if (!$primaryCrop) throw new RuntimeException('Crop sync unavailable');
                $primaryCrop->bind_param('i', $canonicalFarmId); $primaryCrop->execute();
                $primaryRow = $primaryCrop->get_result()->fetch_assoc() ?: [];
                $primaryCrop->close();
                $primaryCropId = (int)($primaryRow['id'] ?? 0);
                /* A locked crop keeps its enterprise identity; the profile never renames it. */
                $primaryLockedRename = $primaryCropId > 0 && !empty($primaryRow['stage_locked_at'])
                    && strcasecmp(trim((string)($primaryRow['crop_name'] ?? '')), $cropName) !== 0;
                if ($primaryLockedRename) {
                    error_log('VAYUMA profile sync: primary crop is locked; enterprise name left unchanged.');
                    $cropSave = null;
                } elseif ($primaryCropId > 0) {
                    $cropSave = $conn->prepare('UPDATE farm_crops SET crop_name=?,crop_category=?,production_type=? WHERE id=? AND farm_id=?');
                    if (!$cropSave) throw new RuntimeException('Crop sync unavailable');
                    $cropSave->bind_param('sssii', $cropName, $cropCategory, $productionType, $primaryCropId, $canonicalFarmId);
                } else {
                    $isPrimary = 1; $nullDate = null; $nullPlantation = null;
                    $cropSave = $conn->prepare('INSERT INTO farm_crops (farm_id,crop_name,crop_category,production_type,is_primary,planting_date,plantation_type,establishment_date) VALUES (?,?,?,?,?,?,?,?)');
                    if (!$cropSave) throw new RuntimeException('Crop sync unavailable');
                    $cropSave->bind_param('isssisss', $canonicalFarmId, $cropName, $cropCategory, $productionType, $isPrimary, $nullDate, $nullPlantation, $nullDate);
                }
                if ($cropSave !== null) {
                    if (!$cropSave->execute()) { $cropSave->close(); throw new RuntimeException('Crop sync failed'); }
                    $cropSave->close();
                }
            }
        } catch (Throwable $syncError) {
            $conn->query('ROLLBACK TO SAVEPOINT vayuma_profile_farm_sync');
            error_log('VAYUMA profile-to-dashboard farm sync skipped: ' . get_class($syncError));
        }
        $conn->query('RELEASE SAVEPOINT vayuma_profile_farm_sync');
    } catch (Throwable $savepointError) {
        error_log('VAYUMA profile-to-dashboard farm sync unavailable.');
    }
    if (!$conn->commit()) throw new RuntimeException('Profile save failed');
    unset($_SESSION['farm_profile_old']);
    require_once __DIR__ . '/../lib/funnel_measurement.php';
    vayuma_funnel_measure($conn, 'profile_saved');
    require_once __DIR__ . '/../lib/ai/events.php';
    vayuma_ai_event_publish($conn, 'profile_saved', $userId, 'user', null, []);
    /* Onboarding funnel: personal details are saved, so the next step is the
       Billing/Subscription page where the member claims their one-time free
       access (registered against this account, once) before the dashboard. */
    $_SESSION['onboarding_notice_key'] = $_SESSION['onboarding_notice_key'] ?? 'onboard_saved_claim';
    header('Location: ../subscription.php'); exit;
} catch (Throwable $e) {
    try { $conn->rollback(); } catch (Throwable $ignored) {}
    error_log('VAYUMA farm profile save failed.');
    $_SESSION['farm_profile_error'] = 'Unable to save your farm profile. Please try again.';
    $_SESSION['farm_profile_old'] = $data;
    header('Location: ../profile_setup.php'); exit;
}
