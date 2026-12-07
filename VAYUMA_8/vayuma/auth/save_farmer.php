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
require_once __DIR__ . '/../includes/farmer_identity.php';
require_once __DIR__ . '/../includes/onboarding_config.php';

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
    $idColumnReady = vayuma_schema_has_column($conn, 'farmer_profiles', 'farmer_id_ciphertext');
    $idSelect = vayuma_schema_select($conn, 'farmer_profiles', '', 'farmer_id_ciphertext', 'NULL', 'farmer_id_ciphertext');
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
    $cipher = null;
    if ($farmerId !== '') {
        if (!$idColumnReady) {
            $_SESSION['onboarding_notice_key'] = 'onboard_id_unconfigured';
        }
        try {
            $cipher = $idColumnReady ? vayuma_farmer_id_encrypt($farmerId) : null;
        } catch (RuntimeException $e) {
            /* Step: onboarding must never dead-end on a server configuration
               gap. Fail closed on confidentiality (the ID is NEVER stored in
               plaintext) but CONTINUE: save the profile without the ID and
               tell the member it can be added later. */
            error_log('VAYUMA farmer ID encryption unavailable.');
            /* Keep any previously stored ciphertext — a configuration gap must
               never destroy the member's recorded ID; only a NEW ID cannot be
               written while the key is missing. */
            $cipher = (isset($existing['farmer_id_ciphertext']) && (string)$existing['farmer_id_ciphertext'] !== '')
                ? (string)$existing['farmer_id_ciphertext']
                : null;
            $_SESSION['onboarding_notice_key'] = 'onboard_id_unconfigured';
        }
    } else {
        $cipher = $existing['farmer_id_ciphertext'] ?? null;
        if (!$cipher && $idColumnReady) {
            // A staff-entered ID may be carried forward only after the record was claimed.
            // Optional: deployments without the staff-intake table (or with an
            // older schema) simply have no record to carry forward — never a
            // reason to block the member's own profile save.
            try {
                $claimed = $conn->prepare("SELECT farmer_id_ciphertext FROM onboarding_records WHERE claimed_by_user_id=? AND stakeholder_role='farmer' LIMIT 1");
                if ($claimed) {
                    $claimed->bind_param('i', $userId);
                    if ($claimed->execute()) {
                        $claimRow = $claimed->get_result()->fetch_assoc();
                        $cipher = $claimRow['farmer_id_ciphertext'] ?? null;
                    }
                    $claimed->close();
                }
            } catch (Throwable $claimError) {
                error_log('VAYUMA onboarding record lookup skipped: ' . get_class($claimError));
                $cipher = null;
            }
        }
    }
    if (!$cipher) {
        /* No staff record, no stored cipher, nothing entered: onboarding
           continues without an ID (column is nullable). Identity features
           stay unavailable until the member adds one — never simulated. */
        $_SESSION['onboarding_notice_key'] = 'onboard_id_skipped_key';
    }
    // Fail closed if a saved ID is unreadable with the configured key.
    // A saved ID that cannot be read with the configured key is kept as-is
    // (never overwritten or exposed); the profile save itself continues.
    if ($idColumnReady && $cipher !== null && $farmerId === '') {
        try {
            vayuma_farmer_id_decrypt($cipher);
        } catch (Throwable $decryptError) {
            error_log('VAYUMA stored farmer ID unreadable with the configured key.');
            $_SESSION['onboarding_notice_key'] = 'onboard_id_unconfigured';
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
        $saveId = $conn->prepare('UPDATE farmer_profiles SET farmer_id_ciphertext=? WHERE user_id=?');
        if (!$saveId) throw new RuntimeException('Profile save failed');
        $saveId->bind_param('si', $cipher, $userId);
        if (!$saveId->execute()) throw new RuntimeException('Profile save failed');
        $saveId->close();
    }
    if ($cipher === null) {
        $_SESSION['onboarding_notice_key'] = $_SESSION['onboarding_notice_key'] ?? 'onboard_id_skipped_key';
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
