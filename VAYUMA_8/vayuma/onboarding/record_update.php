<?php
/** Staff Access: record update handler (full edit + claim actions).
 *  Every accepted change writes an onboarding_record_events row so all
 *  details stay accountable. POST only, CSRF-protected, staff-session gated. */
session_start();
header('Cache-Control: private, no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/language.php';
require_once __DIR__ . '/../includes/onboarding_config.php';
require_once __DIR__ . '/../includes/onboarding_policy.php';
require_once __DIR__ . '/../includes/onboarding_location.php';
require_once __DIR__ . '/../includes/onboarding_session_gate.php';
require_once __DIR__ . '/../includes/onboarding_lock.php';
require_once __DIR__ . '/../includes/farmer_identity.php';
require_once __DIR__ . '/../includes/farm_setup_catalogue.php';
$staffId = vayuma_onboarding_session_gate($conn);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { header('Location: ../onboarding.php#records'); exit; }
if (!vayuma_csrf_valid()) { http_response_code(403); $_SESSION['onboarding_error'] = 'Your session expired. Refresh and try again.'; header('Location: ../onboarding.php#records'); exit; }
$sw = vayuma_lang_is_sw();
$tr = static fn($en, $kiswahili) => $sw ? $kiswahili : $en;
$action = (string)($_POST['action'] ?? '');
$idText = (string)($_POST['record_id'] ?? '');
if (!ctype_digit($idText) || (int)$idText < 1) { header('Location: ../onboarding.php#records'); exit; }
$recordId = (int)$idText;
$back = 'Location: record_edit.php?id=' . $recordId;
$counties = [];
try {
    if (vayuma_schema_has_table($conn, 'administrative_units')) {
        $countyResult = $conn->query("SELECT name FROM administrative_units WHERE unit_type='county' ORDER BY name");
        if ($countyResult) while ($row = $countyResult->fetch_assoc()) $counties[] = (string)$row['name'];
    }
} catch (Throwable $e) { $counties = []; }
if (!$counties) $counties = vayuma_kenya_counties_static();

try {
    if ($action === 'reset_claim' || $action === 'update_farmer_id') {
        if (!vayuma_onboarding_claim_enabled()) throw new DomainException($tr('Farmer claiming is currently disabled.', 'Kuunganisha akaunti za wakulima kumezimwa kwa sasa.'));
        if ($action === 'update_farmer_id') {
            $newId = is_string($_POST['farmer_id'] ?? null) ? vayuma_farmer_id_normalize(trim((string)$_POST['farmer_id'])) : '';
            if (!vayuma_farmer_id_valid($newId)) throw new DomainException('Enter a valid farmer ID number (5 to 20 digits).');
            try { $newCipher = vayuma_farmer_id_encrypt($newId); }
            catch (Throwable $idEncryptError) { throw new DomainException('The secure National ID key is unavailable. The ID was not changed.'); }
            $update = $conn->prepare("UPDATE onboarding_records SET farmer_id=NULL, farmer_id_ciphertext=?, claim_attempts=0 WHERE id=? AND stakeholder_role='farmer' AND claimed_by_user_id IS NULL");
            if (!$update) throw new RuntimeException('Record unavailable');
            $update->bind_param('si', $newCipher, $recordId);
            $detail = 'Farmer ID ••••' . substr($newId, -4);
        } else {
            $update = $conn->prepare("UPDATE onboarding_records SET claim_attempts=0 WHERE id=? AND stakeholder_role='farmer' AND claimed_by_user_id IS NULL");
            if (!$update) throw new RuntimeException('Record unavailable');
            $update->bind_param('i', $recordId);
            $detail = null;
        }
        if (!$update->execute()) throw new RuntimeException('Record unavailable');
        $changed = $update->affected_rows; $update->close();
        vayuma_onboarding_event($conn, $recordId, $staffId, $action, $detail);
        $_SESSION['onboarding_notice'] = $changed === 1 ? 'Record updated.' : 'No change was made. Check that the record is unclaimed.';
        header($back); exit;
    }

    if ($action !== 'edit_record') throw new DomainException('Unknown action.');
    $old = null;
    $stmt = $conn->prepare('SELECT * FROM onboarding_records WHERE id=? LIMIT 1');
    if (!$stmt) throw new RuntimeException('Record unavailable');
    $stmt->bind_param('i', $recordId);
    $stmt->execute();
    $old = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    if (!$old) throw new DomainException('Choose a valid onboarding record.');

    [$data, $validationError] = vayuma_onboarding_validate($_POST, $counties, true);
    if ($validationError !== null) throw new DomainException($validationError);
    // Phone identity must stay unique across accounts and other records.
    vayuma_onboarding_lock_phone($conn, $data['phone']);
    require_once __DIR__ . '/../includes/login_identity.php';
    [$phone1, $phone2, $phone3] = vayuma_login_phone_variants($data['phone']);
    $check = $conn->prepare("SELECT id FROM users WHERE phone_identity=? OR REPLACE(phone_identity, '.', '') IN (?, ?, ?) LIMIT 1");
    if (!$check) throw new RuntimeException('Record unavailable');
    $check->bind_param('ssss', $data['phone'], $phone1, $phone2, $phone3);
    $check->execute();
    if ($check->get_result()->fetch_assoc()) { $check->close(); throw new DomainException($tr('Another account already uses that phone number.', 'Akaunti nyingine tayari inatumia nambari hiyo.')); }
    $check->close();
    $check = $conn->prepare('SELECT id FROM onboarding_records WHERE phone_identity=? AND id<>? LIMIT 1');
    if (!$check) throw new RuntimeException('Record unavailable');
    $check->bind_param('si', $data['phone'], $recordId);
    $check->execute();
    if ($check->get_result()->fetch_assoc()) { $check->close(); throw new DomainException($tr('That phone number is already recorded on another onboarding record.', 'Nambari hiyo tayari ipo kwenye rekodi nyingine ya usajili.')); }
    $check->close();

    $farmerIdCiphertext = null;
    if ($data['role'] === 'farmer') {
        if (!vayuma_onboarding_id_key_configured()) throw new DomainException('Farmer record cannot be updated until the secure National ID key is configured.');
        try { $farmerIdCiphertext = vayuma_farmer_id_encrypt($data['farmer_id']); }
        catch (Throwable $idEncryptError) { throw new DomainException('Farmer record cannot be updated because the National ID could not be stored securely.'); }
    }
    $loc = $data['location'] ?? null;
    $sets = 'full_name=?, phone_identity=?, county=?, stakeholder_role=?, activity=?, farm_size=?, farm_size_unit=?, preferred_language=?, farmer_location=?';
    $types = 'sssssssss';
    $params = [$data['full_name'], $data['phone'], $data['county'], $data['role'], $data['activity'], $data['farm_size'], $data['farm_size_unit'], $data['preferred_language'], $data['farmer_location']];
    $sets .= ', farmer_id=NULL, farmer_id_ciphertext=?, claim_attempts=0'; $types .= 's'; $params[] = $farmerIdCiphertext;
    if (is_array($loc) && vayuma_onboarding_has_column($conn, 'onboarding_records', 'sub_county')) {
        $sets .= ', sub_county=?, ward=?, county_unit_id=?, sub_county_unit_id=?, ward_unit_id=?, latitude=?, longitude=?, location_source=?';
        $types .= 'ssiiidds';
        array_push($params, $loc['sub_county'], $loc['ward'], $loc['county_unit_id'], $loc['sub_county_unit_id'], $loc['ward_unit_id'], $loc['latitude'], $loc['longitude'], $loc['location_source']);
    }
    if (vayuma_onboarding_has_column($conn, 'onboarding_records', 'updated_at')) {
        $sets .= ', updated_at=UTC_TIMESTAMP()';
        if (vayuma_onboarding_has_column($conn, 'onboarding_records', 'updated_by_user_id')) { $sets .= ', updated_by_user_id=?'; $types .= 'i'; $params[] = $staffId; }
    }
    $types .= 'i'; $params[] = $recordId;
    $stmt = $conn->prepare('UPDATE onboarding_records SET ' . $sets . ' WHERE id=?');
    if (!$stmt) throw new RuntimeException('Record unavailable');
    $stmt->bind_param($types, ...$params);
    if (!$stmt->execute()) throw new RuntimeException('Save failed');
    $stmt->close();

    // Accountability: record exactly which fields changed (IDs masked).
    $changedFields = [];
    $before = ['full_name' => $old['full_name'] ?? '', 'phone_identity' => $old['phone_identity'] ?? '', 'county' => $old['county'] ?? '',
        'stakeholder_role' => $old['stakeholder_role'] ?? '', 'activity' => $old['activity'] ?? '', 'farm_size' => $old['farm_size'] ?? '',
        'farm_size_unit' => $old['farm_size_unit'] ?? '', 'preferred_language' => $old['preferred_language'] ?? '', 'farmer_location' => $old['farmer_location'] ?? '',
        'sub_county' => $old['sub_county'] ?? '', 'ward' => $old['ward'] ?? '', 'latitude' => $old['latitude'] ?? '', 'longitude' => $old['longitude'] ?? ''];
    $after = ['full_name' => $data['full_name'], 'phone_identity' => $data['phone'], 'county' => $data['county'],
        'stakeholder_role' => $data['role'], 'activity' => $data['activity'], 'farm_size' => $data['farm_size'],
        'farm_size_unit' => $data['farm_size_unit'], 'preferred_language' => $data['preferred_language'], 'farmer_location' => $data['farmer_location'],
        'sub_county' => $loc['sub_county'] ?? '', 'ward' => $loc['ward'] ?? '', 'latitude' => $loc['latitude'] ?? '', 'longitude' => $loc['longitude'] ?? ''];
    foreach ($before as $field => $oldValue) {
        if (trim((string)$oldValue) !== trim((string)$after[$field])) $changedFields[] = $field;
    }
    if ($farmerId !== null && $farmerId !== '' && $farmerId !== trim((string)($old['farmer_id'] ?? ''))) $changedFields[] = 'farmer_id';
    vayuma_onboarding_event($conn, $recordId, $staffId, 'edit', $changedFields ? ('Changed: ' . implode(', ', $changedFields)) : 'No field values changed');
    $_SESSION['onboarding_notice'] = 'Record updated.';
    /* Success: return to the staff records dashboard, not the edit form. */
    header('Location: ../onboarding.php#records'); exit;
} catch (DomainException $e) {
    $_SESSION['onboarding_error'] = $e->getMessage();
    header($back); exit;
} catch (Throwable $e) {
    error_log('VAYUMA record update unavailable.');
    $_SESSION['onboarding_error'] = $tr('Record update is temporarily unavailable. Please try again.', 'Uhariri wa rekodi haupatikani kwa sasa. Jaribu tena.');
    header($back); exit;
}
