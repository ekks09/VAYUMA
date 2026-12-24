<?php
session_start();
header('Cache-Control: private, no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
require_once __DIR__ . '/includes/onboarding_policy.php';
require_once __DIR__ . '/includes/onboarding_config.php';
require_once __DIR__ . '/includes/farmer_identity.php';
require_once __DIR__ . '/includes/login_identity.php';
require_once __DIR__ . '/includes/onboarding_search.php';
require_once __DIR__ . '/includes/account_admin.php';
require_once __DIR__ . '/includes/claim_registration.php';
require_once __DIR__ . '/includes/onboarding_location.php';
require_once __DIR__ . '/includes/staff_colors.php';
require_once __DIR__ . '/includes/svg_glyphs.php';
if (($_SESSION['logged_in'] ?? false) !== true || !isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }
$staffId = (int)$_SESSION['user_id'];
$vayumaDbReadinessProbe = true;
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/onboarding_lock.php';
// Unlock is scoped to the signed-in account and invalidated if the configured key changes.
$staffKey = getenv('VAYUMA_STAFF_ONBOARD_KEY');
$keyFingerprint = is_string($staffKey) && $staffKey !== '' ? hash('sha256', $staffKey) : '';
unset($staffKey);
if (($_SESSION['onboarding_unlocked_user_id'] ?? null) !== $staffId || $keyFingerprint === '' || !is_string($_SESSION['onboarding_key_fingerprint'] ?? null) || !hash_equals($keyFingerprint, $_SESSION['onboarding_key_fingerprint'])) {
    unset($_SESSION['onboarding_unlocked_user_id'], $_SESSION['onboarding_key_fingerprint']);
    $unlockError = '';
    if (!vayuma_onboarding_staff_key_configured()) {
        http_response_code(503);
        $unlockError = 'Staff access is not configured. Ask an administrator to set VAYUMA_STAFF_ONBOARD_KEY.';
    } elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!vayuma_csrf_valid()) { http_response_code(403); $unlockError = 'Your session expired. Refresh and try again.'; }
        else {
            $passphrase = is_string($_POST['passphrase'] ?? null) ? $_POST['passphrase'] : '';
            try {
                $result = vayuma_onboarding_unlock_attempt($conn, $staffId, $passphrase);
                unset($passphrase, $_POST['passphrase']);
                if ($result === 'ok') {
                    if (!session_regenerate_id(true)) throw new RuntimeException('Session unavailable');
                    $_SESSION['onboarding_unlocked_user_id'] = $staffId;
                    $_SESSION['onboarding_key_fingerprint'] = $keyFingerprint;
                    header('Location: onboarding.php'); exit;
                }
                if ($result === 'limited') { http_response_code(429); $unlockError = 'Too many attempts. Try again after 15 minutes.'; }
                else { http_response_code(403); $unlockError = 'Passphrase not accepted.'; }
            } catch (Throwable $e) { unset($passphrase, $_POST['passphrase']); error_log('VAYUMA staff unlock unavailable.'); http_response_code(503); $unlockError = 'Staff access is temporarily unavailable.'; }
        }
    }
    $h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    ?><?php require_once __DIR__ . '/includes/svg_glyphs.php'; ?><!doctype html><html lang="<?= $h($current_language) ?>"><head><?php require __DIR__ . '/includes/pwa.php'; ?><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content"><title>Staff Access | VAYUMA TRIX</title><link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium"><link rel="stylesheet" href="frontend/css/onboarding.css?v=21"></head><body class="va-dark-forms"><?php vayuma_language_selector(); ?><main class="onboard onboard--unlock"><?php require __DIR__ . '/includes/workspace_back.php'; ?><header class="onboard-header"><div><span class="onboard-eyebrow">VAYUMA TRIX · STAFF ACCESS</span><h1>Staff Access</h1><p>For authorized onboarding staff</p></div></header><section class="onboard-card"><h2>Unlock onboarding</h2><p>Enter the staff passphrase to unlock this session. Your existing account remains signed in.</p><p class="onboard-note">Not part of the VAYUMA team? Everything a member needs is on your Dashboard — this workspace enrolls and manages other people's farms. Five incorrect passes lock it for 15 minutes.</p><?php if ($unlockError): ?><p class="onboard-error" role="alert"><?= $h($unlockError) ?></p><?php endif; ?><?php if (vayuma_onboarding_staff_key_configured()): ?><form method="post"><?= vayuma_csrf_field() ?><label for="staff-passphrase">Staff passphrase<input id="staff-passphrase" name="passphrase" type="password" autocomplete="off" maxlength="256" required></label><button type="button" class="onboard-show-key" id="onboard-show-key" aria-controls="staff-passphrase" aria-pressed="false" hidden>Show passphrase</button><p><button type="submit">Unlock staff access</button></p></form><?php else: ?><p class="onboard-note">No passphrase can be accepted until the staff key is configured. This is a deployment setting, not a farmer account problem.</p><?php endif; ?></section></main><script src="assets/js/onboarding-workspace.js?v=13" defer></script><script src="assets/js/onboarding-location.js?v=3" defer></script></body></html><?php
    exit;
}
// Staff can lock the portal without signing out of their personal account.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'lock_staff') {
    if (!vayuma_csrf_valid()) { http_response_code(403); exit('Your session expired. Refresh and try again.'); }
    unset($_SESSION['onboarding_unlocked_user_id'], $_SESSION['onboarding_key_fingerprint']);
    unset($_SESSION['onboarding_notice'], $_SESSION['onboarding_saved']);
    unset($_SESSION['staff_admin_user_id'], $_SESSION['staff_admin_fingerprint'], $_SESSION['staff_admin_seen_at']);
    header('Location: onboarding.php'); exit;
}
// A configured phone allowlist is an additional current-account check. The
// separate staff passphrase above is always required; site admins are trusted
// by their explicit VAYUMA_ADMIN_USER_IDS allow-list.
if (!vayuma_onboarding_staff_authorized($conn, $staffId)) {
    // Reaching here means the staff passphrase WAS accepted — so this is not a
    // credential failure and must not read like one. It is the deployment's staff list:
    // VAYUMA_ONBOARDING_PHONES restricts the workspace to specific accounts, and site
    // admins in VAYUMA_ADMIN_USER_IDS are always trusted. 2026-12-22: the account menu
    // now offers Staff Access to every member, so name the fix instead of dead-ending.
    http_response_code(403);
    $vySwNow = function_exists('vayuma_lang_is_sw') && vayuma_lang_is_sw();
    $vyBackRoute = function_exists('vayuma_dashboard_return_route') ? vayuma_dashboard_return_route() : 'dashboard.php';
    $vyEn = static fn(string $en, string $sw): string => $vySwNow ? $sw : $en;
    // Defined here, not inherited: the unlock branch above also defines $h but exits,
    // and the main page defines it further down. This screen can be reached either way.
    $h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    ?><!doctype html><html lang="<?= $vyEn('en', 'sw') ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover"><title><?= $h($vyEn('Staff Access | VAYUMA TRIX', 'Ufikiaji wa Wafanyakazi | VAYUMA TRIX')) ?></title><link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium"><link rel="stylesheet" href="frontend/css/onboarding.css?v=21"></head><body class="va-dark-forms"><?php require __DIR__ . '/includes/workspace_back.php'; ?><main class="onboard onboard--unlock"><section class="onboard-card"><h1><?= $h($vyEn('Staff Access', 'Ufikiaji wa Wafanyakazi')) ?></h1><p><?= $h($vyEn('This account is not authorized for staff onboarding.', 'Akaunti hiihairuhusiwi kuingia katika usajili wa wafanyakazi.')) ?></p><p class="onboard-note"><?= $h($vyEn('The staff passphrase you entered was accepted, so this is a deployment setting and not your password: this host limits the staff workspace to the phone numbers listed in VAYUMA_ONBOARDING_PHONES. Ask an administrator to add the phone registered on your account to that list, or to add your user ID to VAYUMA_ADMIN_USER_IDS. Your own account, farm records and subscription are unchanged.', 'Passphrase ya wafanyakazi uliyoandika ilikubalika, kwa hivyo hili ni mpangilio wa seva na si nenosiri lako: seva hii inawaruhusu tu nambari za simu zilizoorodheshwa kwenye VAYUMA_ONBOARDING_PHONES. Mwombe msimamizi aongeze simu yako kwenye orodha hiyo, au aid kitambulisho cha akaunti yako kwenye VAYUMA_ADMIN_USER_IDS. Akaunti yako, shamba lako na usajili wako havijabadilika.')) ?></p><p><a class="btn" href="<?= $h($vyBackRoute) ?>"><?= $h($vyEn('Back to my dashboard', 'Rudi kwenye dashibodi yangu')) ?></a> <a href="auth/logout.php"><?= $h($vyEn('Sign out', 'Toka')) ?></a></p></section></main></body></html><?php
    exit;
}
$schemaMissing = vayuma_onboarding_schema_missing($conn, true);
$schemaReady = $schemaMissing === [];
$idKeyReady = vayuma_onboarding_id_key_configured();
$h = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
$sw = vayuma_lang_is_sw();
$tr = static fn($en, $kiswahili) => $sw ? $kiswahili : $en;
$roles = ['farmer','consumer','buyer','transport_provider','input_supplier','manufacturer','warehouse_provider','retailer','agribusiness','cooperative','researcher','extension_officer','veterinary_officer','financial_institution','insurance_provider','government_officer','ngo_partner','agricultural_service_provider','strategic_partner'];
$error = ''; $notice = (string)($_SESSION['onboarding_notice'] ?? ''); unset($_SESSION['onboarding_notice']);
$old = []; $searchQuery = ''; $searchTokens = []; $searchActive = false;
$counties = vayuma_onboarding_counties();
$intakeReady = vayuma_onboarding_schema_ready($conn, true);
try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!$intakeReady) throw new DomainException('Intake is unavailable until the required database migrations are applied. Contact an administrator.');
        $old = $_POST; unset($old['farmer_id'], $old['phone']);
        if (!vayuma_csrf_valid()) throw new DomainException('Your session expired. Refresh and try again.');
        if (in_array(($_POST['action'] ?? ''), ['reset_claim', 'update_farmer_id'], true)) {
            $recordText = $_POST['record_id'] ?? '';
            if (!is_string($recordText) || !ctype_digit($recordText) || (int)$recordText < 1) throw new DomainException('Choose a valid onboarding record.');
            $recordId = (int)$recordText;
            if (($_POST['action'] ?? '') === 'update_farmer_id') {
                $rawNewId = is_string($_POST['farmer_id'] ?? null) ? trim($_POST['farmer_id']) : '';
                $newId = function_exists('vayuma_farmer_id_normalize') ? vayuma_farmer_id_normalize($rawNewId) : preg_replace('/[^0-9]/', '', $rawNewId);
                if (!vayuma_farmer_id_valid($newId)) throw new DomainException('Enter a valid farmer ID number (5 to 20 digits).');
                try {
                    $newCipher = vayuma_farmer_id_encrypt($newId);
                } catch (Throwable $idEncryptError) {
                    throw new DomainException('The encryption key is not configured. The national ID number was not changed.');
                }
                $update = $conn->prepare("UPDATE onboarding_records SET farmer_id_ciphertext=?, farmer_id=NULL, claim_attempts=0 WHERE id=? AND stakeholder_role='farmer' AND claimed_by_user_id IS NULL");
                if (!$update) throw new RuntimeException('Record unavailable');
                $update->bind_param('si', $newCipher, $recordId);
                unset($newId, $rawNewId, $newCipher);
            } else {
                $update = $conn->prepare("UPDATE onboarding_records SET claim_attempts=0 WHERE id=? AND stakeholder_role='farmer' AND claimed_by_user_id IS NULL");
                if (!$update) throw new RuntimeException('Record unavailable');
                $update->bind_param('i', $recordId);
            }
            if (!$update->execute()) throw new RuntimeException('Record unavailable');
            $changed = $update->affected_rows; $update->close();
            // A reset of an already unlocked record may change no rows; do not
            // infer that a matching record exists or that a claim succeeded.
            $_SESSION['onboarding_notice'] = $changed === 1 ? 'Record updated.' : 'No change was made. Check that the record is unclaimed.';
            header('Location: onboarding.php#records'); exit;
        }
        if (($_POST['action'] ?? '') === 'find_record') {
            $old = [];
            $searchQuery = trim(is_string($_POST['search_query'] ?? null) ? $_POST['search_query'] : (is_string($_POST['search_phone'] ?? null) ? $_POST['search_phone'] : ''));
            $searchTokens = vayuma_onboarding_search_tokens($searchQuery);
            $searchActive = $searchQuery !== '';
        } else {
        // The editable county field still accepts only configured counties.
        $typedCounty = is_string($_POST['county'] ?? null) ? trim($_POST['county']) : '';
        $canonicalCounty = vayuma_onboarding_canonical_county($typedCounty, $counties);
        if ($canonicalCounty !== null) {
            $_POST['county'] = $canonicalCounty;
            $old['county'] = $canonicalCounty;
        }
        [$data, $validationError] = vayuma_onboarding_validate($_POST, $counties, true);
        if ($validationError !== null) throw new DomainException($validationError);
        if (is_array($data['location'] ?? null)) {
            $locationError = vayuma_onboarding_validate_unit_ids($conn, $data['location'], $data['county']);
            if ($locationError !== null) throw new DomainException($locationError);
        }
        if (($data['role'] ?? '') === 'farmer' && ($data['farmer_id'] ?? '') !== '' && !$idKeyReady) {
            throw new DomainException('This farmer can be onboarded without an ID. To record the ID now, ask an administrator to configure secure ID storage first.');
        }
        if (!$conn->begin_transaction()) throw new RuntimeException('Transaction unavailable');
        try {
            vayuma_onboarding_lock_phone($conn, $data['phone']);
            // Locking reads use the latest committed data after the shared phone lock.
            [$phone1, $phone2, $phone3] = vayuma_login_phone_variants($data['phone']);
            $check = $conn->prepare("SELECT id FROM users WHERE phone_identity=? OR REPLACE(phone_identity, '.', '') IN (?, ?, ?) LIMIT 1 FOR UPDATE");
            $check->bind_param('ssss', $data['phone'], $phone1, $phone2, $phone3); $check->execute(); $account = $check->get_result()->fetch_assoc(); $check->close();
            $check = $conn->prepare('SELECT r.id, u.full_name AS staff_name FROM onboarding_records r LEFT JOIN users u ON u.id=r.onboarded_by_user_id WHERE r.phone_identity=? LIMIT 1 FOR UPDATE');
            $check->bind_param('s', $data['phone']); $check->execute(); $existing = $check->get_result()->fetch_assoc(); $check->close();
            if ($existing) throw new DomainException(($account ? 'An account already uses this phone number. ' : '') . 'This phone number was already recorded by ' . (trim((string)($existing['staff_name'] ?? '')) ?: 'an onboarding staff member') . '.');
            if ($account) throw new DomainException('An account already uses this phone number. No onboarding record was created.');
            // ID is optional for staff intake. If supplied, encrypt it before
            // persistence; never store plaintext or silently discard a provided ID.
            $farmerId = null;
            if ($data['role'] === 'farmer' && ($data['farmer_id'] ?? '') !== '') {
                try { $farmerId = vayuma_farmer_id_encrypt($data['farmer_id']); }
                catch (Throwable $idEncryptError) { throw new DomainException('The National ID could not be stored securely. Leave it blank to continue and add it later after secure ID storage is configured.'); }
            }
            // Optional structured location (migration 2026_12_staff_locations_weather):
            // new columns are appended only when present, so the base INSERT and
            // its parameter order never change on older schemas.
            $loc = $data['location'] ?? null;
            $locCols = ''; $locVals = ''; $locTypes = '';
            if (is_array($loc) && vayuma_onboarding_has_column($conn, 'onboarding_records', 'sub_county')) {
                $locCols = ',sub_county,ward,county_unit_id,sub_county_unit_id,ward_unit_id,latitude,longitude,location_source';
                $locVals = ',?,?,?,?,?,?,?,?';
                $locTypes = 'ssiiidds';
            }
            $stmt = $conn->prepare('INSERT INTO onboarding_records (full_name,phone_identity,county,stakeholder_role,activity,farm_size,farm_size_unit,preferred_language,onboarded_by_user_id,farmer_id_ciphertext,farmer_id,farmer_location' . $locCols . ') VALUES (?,?,?,?,?,?,?,?,?,?,NULL,?' . $locVals . ')');
            if ($locTypes === '') {
                $stmt->bind_param('ssssssssiss', $data['full_name'], $data['phone'], $data['county'], $data['role'], $data['activity'], $data['farm_size'], $data['farm_size_unit'], $data['preferred_language'], $staffId, $farmerId, $data['farmer_location']);
            } else {
                $loc = $data['location'];
                $stmt->bind_param('ssssssssiss' . $locTypes, $data['full_name'], $data['phone'], $data['county'], $data['role'], $data['activity'], $data['farm_size'], $data['farm_size_unit'], $data['preferred_language'], $staffId, $farmerId, $data['farmer_location'], $loc['sub_county'], $loc['ward'], $loc['county_unit_id'], $loc['sub_county_unit_id'], $loc['ward_unit_id'], $loc['latitude'], $loc['longitude'], $loc['location_source']);
            }
            if (!$stmt->execute()) throw new RuntimeException('Save failed');
            $stmt->close();
            if (!$conn->commit()) throw new RuntimeException('Commit failed');
            $_SESSION['onboarding_notice'] = 'Record saved. This is not yet a VAYUMA TRIX account.';
            $_SESSION['onboarding_saved'] = ['name' => (string)($data['full_name'] ?? ''), 'role' => (string)($data['role'] ?? ''), 'county' => (string)($data['county'] ?? ''), 'claim_id_needed' => ($data['role'] ?? '') === 'farmer' && ($data['farmer_id'] ?? '') === ''];
            header('Location: onboarding.php' . ($data['role'] === 'farmer' ? '' : '?view=all') . '#records'); exit;
        } catch (Throwable $e) { try { $conn->rollback(); } catch (Throwable $ignored) {} throw $e; }
        }
    }
} catch (DomainException $e) { $error = $e->getMessage(); }
catch (Throwable $e) { error_log('VAYUMA onboarding unavailable.'); http_response_code(503); $error = 'Onboarding is temporarily unavailable. Please try again.'; $counties = $counties ?? []; }
$requestedView = $_POST['view'] ?? $_GET['view'] ?? '';
// Legacy 'records' means all stakeholder records. The default is the staff-added farmer list.
$view = $requestedView === 'farmers' ? 'farmers' : (in_array($requestedView, ['all','records'], true) ? 'all' : 'onboarded');
$pageInput = $searchActive ? ($_POST['page'] ?? '1') : ($_GET['page'] ?? '1');
$page = is_string($pageInput) && ctype_digit($pageInput) ? min(max((int)$pageInput, 1), 1000000) : 1;
$offset = ($page - 1) * 50;
// List filters (staff member, county, claim state) so every record stays
// reachable and visible; the counts below prove it.
$staffFilter = is_string($_GET['staff'] ?? null) && ctype_digit((string)$_GET['staff']) ? (int)$_GET['staff'] : 0;
$countyFilter = is_string($_GET['county'] ?? null) ? trim((string)$_GET['county']) : '';
if (!in_array($countyFilter, $counties, true)) $countyFilter = '';
$claimFilter = (string)($_GET['claim'] ?? '');
$claimFilter = in_array($claimFilter, ['claimed', 'unclaimed'], true) ? $claimFilter : '';
$rows = []; $more = false; $staffCounts = []; $recordsAvailable = true; $staffCountsAvailable = true;
$totalMatching = null; $tabCounts = [];
try {
    $locCols = vayuma_onboarding_has_column($conn, 'onboarding_records', 'sub_county');
    if ($view === 'farmers') {
        $sql = "SELECT u.full_name,u.phone,COALESCE(NULLIF(f.county,''),r.county) AS county,COALESCE(NULLIF(f.farm_location,''),r.farmer_location) AS farmer_location,'farmer' AS stakeholder_role,COALESCE(NULLIF(f.main_crops,''),r.activity) AS activity,COALESCE(f.farm_size,r.farm_size) AS farm_size,COALESCE(f.farm_size_unit,r.farm_size_unit) AS farm_size_unit,r.preferred_language,COALESCE(NULLIF(f.farmer_id,''),r.farmer_id) AS farmer_id,COALESCE(f.farmer_id_ciphertext,r.farmer_id_ciphertext) AS farmer_id_ciphertext";
        if ($locCols) $sql .= ',r.sub_county,r.ward,r.latitude,r.longitude,r.location_source,r.onboarded_by_user_id AS staff_id';
        $sql .= " FROM users u LEFT JOIN farmer_profiles f ON f.user_id=u.id LEFT JOIN onboarding_records r ON r.claimed_by_user_id=u.id AND r.stakeholder_role='farmer' WHERE LOWER(TRIM(u.role))='farmer'";
        if ($countyFilter !== '') { $sql .= ' AND (COALESCE(NULLIF(f.county,\'\'),r.county)=?)'; }
        if ($staffFilter > 0) { $sql .= ' AND r.onboarded_by_user_id=?'; }
        $sql .= ' ORDER BY u.id DESC';
    } else {
        $sql = 'SELECT r.full_name,r.phone_identity,r.county,r.farmer_location,r.stakeholder_role,r.activity,r.farm_size,r.farm_size_unit,r.preferred_language,r.farmer_id,r.farmer_id_ciphertext,r.created_at,r.id,r.claimed_by_user_id,u.full_name AS staff_name,r.onboarded_by_user_id AS staff_id';
        if ($locCols) $sql .= ',r.sub_county,r.ward,r.latitude,r.longitude,r.location_source';
        $sql .= ' FROM onboarding_records r LEFT JOIN users u ON u.id=r.onboarded_by_user_id';
        $where = [];
        if ($view === 'onboarded') $where[] = "r.stakeholder_role='farmer'";
        if ($staffFilter > 0) $where[] = 'r.onboarded_by_user_id=?';
        if ($countyFilter !== '') $where[] = 'r.county=?';
        if ($claimFilter === 'claimed') $where[] = 'r.claimed_by_user_id IS NOT NULL';
        elseif ($claimFilter === 'unclaimed') $where[] = 'r.claimed_by_user_id IS NULL';
        if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
        $sql .= ' ORDER BY r.id DESC';
    }
    $bindTypes = ''; $bindParams = [];
    if ($view !== 'farmers') {
        if ($staffFilter > 0) { $bindTypes .= 'i'; $bindParams[] = $staffFilter; }
        if ($countyFilter !== '') { $bindTypes .= 's'; $bindParams[] = $countyFilter; }
    } else {
        if ($countyFilter !== '') { $bindTypes .= 's'; $bindParams[] = $countyFilter; }
        if ($staffFilter > 0) { $bindTypes .= 'i'; $bindParams[] = $staffFilter; }
    }
    if (!$searchActive) { $sql .= ' LIMIT 51 OFFSET ?'; $bindTypes .= 'i'; $bindParams[] = $offset; }
    $stmt = $conn->prepare($sql);
    if (!$stmt) throw new RuntimeException('Records unavailable');
    if ($bindParams) $stmt->bind_param($bindTypes, ...$bindParams);
    if (!$stmt->execute()) throw new RuntimeException('Records unavailable');
    $result = $stmt->get_result();
    if (!$result) throw new RuntimeException('Records unavailable');
    $matched = 0;
    while ($row = $result->fetch_assoc()) {
        if ($searchActive && !vayuma_onboarding_matches($row, $searchTokens)) continue;
        if ($searchActive && $matched++ < $offset) continue;
        $rows[] = $row;
        if (count($rows) > 50) break;
    }
    $stmt->close();
    $more = count($rows) > 50; if ($more) array_pop($rows);
    // "Showing X-Y of Z": exact total for the current filter so nobody ever
    // believes a list is complete when it is not.
    try {
        $countSql = $view === 'farmers'
            ? "SELECT COUNT(*) AS total FROM users u LEFT JOIN farmer_profiles f ON f.user_id=u.id LEFT JOIN onboarding_records r ON r.claimed_by_user_id=u.id AND r.stakeholder_role='farmer' WHERE LOWER(TRIM(u.role))='farmer'" . ($countyFilter !== '' ? ' AND (COALESCE(NULLIF(f.county,\'\'),r.county)=?)' : '') . ($staffFilter > 0 ? ' AND r.onboarded_by_user_id=?' : '')
            : 'SELECT COUNT(*) AS total FROM onboarding_records r' . (($view === 'onboarded' || $staffFilter > 0 || $countyFilter !== '' || $claimFilter !== '') ? ' WHERE ' . implode(' AND ', array_merge($view === 'onboarded' ? ["r.stakeholder_role='farmer'"] : [], $staffFilter > 0 ? ['r.onboarded_by_user_id=?'] : [], $countyFilter !== '' ? ['r.county=?'] : [], $claimFilter === 'claimed' ? ['r.claimed_by_user_id IS NOT NULL'] : ($claimFilter === 'unclaimed' ? ['r.claimed_by_user_id IS NULL'] : []))) : '');
        if ($countSql !== '') {
            $countStmt = $conn->prepare($countSql);
            if ($countStmt) {
                if ($bindParams && !$searchActive) { $countTypes = substr($bindTypes, 0, -1); $countParams = array_slice($bindParams, 0, -1); if ($countParams) $countStmt->bind_param($countTypes, ...$countParams); }
                elseif ($bindParams) $countStmt->bind_param($bindTypes, ...$bindParams);
                if ($countStmt->execute()) {
                    $countRes = $countStmt->get_result();
                    $countRow = $countRes ? $countRes->fetch_assoc() : null;
                    if ($countRow !== null && isset($countRow['total'])) $totalMatching = (int)$countRow['total'];
                }
                $countStmt->close();
            }
        }
    } catch (Throwable $countError) { error_log('VAYUMA onboarding count unavailable.'); }
    try {
        foreach ([['onboarded', "SELECT COUNT(*) AS total FROM onboarding_records WHERE stakeholder_role='farmer'"], ['all', 'SELECT COUNT(*) AS total FROM onboarding_records']] as $tab) {
            $tabRes = $conn->query($tab[1]);
            $tabRow = $tabRes ? $tabRes->fetch_assoc() : null;
            if ($tabRow !== null) $tabCounts[$tab[0]] = (int)$tabRow['total'];
        }
    } catch (Throwable $tabError) { $tabCounts = []; }
    $result = $conn->query('SELECT r.onboarded_by_user_id AS staff_id,u.full_name,COUNT(*) AS total FROM onboarding_records r LEFT JOIN users u ON u.id=r.onboarded_by_user_id GROUP BY r.onboarded_by_user_id,u.full_name ORDER BY total DESC');
    if ($result) while ($row = $result->fetch_assoc()) $staffCounts[] = $row;
    else { $staffCountsAvailable = false; error_log('VAYUMA onboarding staff report unavailable.'); }
} catch (Throwable $e) { $recordsAvailable = false; $staffCountsAvailable = false; error_log('VAYUMA onboarding list unavailable.'); if (!$error) { http_response_code(503); $error = 'Onboarding records are temporarily unavailable.'; } }
$registeredFarmerCount = null; $onboardedFarmerCount = null;
try {
    $result = $conn->query("SELECT COUNT(*) AS total FROM users WHERE LOWER(TRIM(role))='farmer'");
    if (!$result || !($row = $result->fetch_assoc())) throw new RuntimeException('Farmer count unavailable');
    $registeredFarmerCount = (int)$row['total'];
} catch (Throwable $e) { error_log('VAYUMA registered farmer count failed: '.$e->getMessage()); }
try {
    $result = $conn->query("SELECT COUNT(*) AS total FROM onboarding_records WHERE stakeholder_role='farmer'");
    if (!$result || !($row = $result->fetch_assoc())) throw new RuntimeException('Onboarding count unavailable');
    $onboardedFarmerCount = (int)$row['total'];
} catch (Throwable $e) { error_log('VAYUMA onboarded farmer count failed: '.$e->getMessage()); }
// Who is signed in — multi-staff clarity. The panel never guesses: it shows
// the account name/role and the ward area this officer is currently working
// in (their most recent registration), each degrading to an honest placeholder.
$staffName = (string)($_SESSION['full_name'] ?? '');
$staffRole = (string)($_SESSION['role'] ?? '');
try {
    $whoStmt = $conn->prepare('SELECT full_name, role FROM users WHERE id=? LIMIT 1');
    if ($whoStmt) {
        $whoStmt->bind_param('i', $staffId);
        if ($whoStmt->execute()) {
            $whoRes = $whoStmt->get_result();
            $whoRow = $whoRes ? $whoRes->fetch_assoc() : null;
            if ($whoRow) { $staffName = (string)($whoRow['full_name'] ?? $staffName); $staffRole = (string)($whoRow['role'] ?? $staffRole); }
        }
        $whoStmt->close();
    }
} catch (Throwable $whoError) { /* session values keep the panel honest */ }
// Recent registrations for THIS staff account (the verification queue).
$myQueue = []; $myQueueReady = true;
try {
    $queueSql = 'SELECT r.id AS record_id, u.full_name AS person_name, r.phone_identity AS person_phone, r.county AS person_county, r.stakeholder_role AS person_role, r.created_at AS saved_at, r.claimed_by_user_id AS claimed_by'
        . (!empty($locCols) ? ', r.sub_county AS person_sub_county, r.ward AS person_ward' : '')
        . ' FROM onboarding_records r LEFT JOIN users u ON u.id = r.onboarded_by_user_id WHERE r.onboarded_by_user_id = ? ORDER BY r.id DESC LIMIT 8';
    $queueStmt = $conn->prepare($queueSql);
    if ($queueStmt) {
        $queueStmt->bind_param('i', $staffId);
        if ($queueStmt->execute()) {
            $queueRes = $queueStmt->get_result();
            if ($queueRes) while ($queueRow = $queueRes->fetch_assoc()) $myQueue[] = $queueRow;
        }
        $queueStmt->close();
    }
} catch (Throwable $queueError) { $myQueueReady = false; error_log('VAYUMA onboarding recent-registrations queue unavailable.'); }
$staffWardLabel = '';
foreach ($myQueue as $queueRow) {
    foreach (['person_ward', 'person_sub_county', 'person_county'] as $wardKey) {
        if (!empty($queueRow[$wardKey])) { $staffWardLabel = (string)$queueRow[$wardKey]; break 2; }
    }
}
$val = static fn($key) => is_string($old[$key] ?? null) ? $old[$key] : '';
// Map default (2026-12-10 UX audit): centre on the staff member's assigned
// county/ward instead of Nairobi. Falls through silently to the JS default.
$onboardMapCenter = null;
require_once __DIR__ . '/includes/farm_setup_catalogue.php';
if (function_exists('vayuma_county_centroid')) {
    $mapCandidates = array_merge(
        array_column($myQueue, 'person_county'),
        array_column($myQueue, 'person_sub_county'),
        array_column($myQueue, 'person_ward'),
        [$staffWardLabel]
    );
    foreach ($mapCandidates as $mapCandidate) {
        if (!is_string($mapCandidate) || trim($mapCandidate) === '') continue;
        $onboardMapCenter = vayuma_county_centroid(trim($mapCandidate));
        if ($onboardMapCenter !== null) break;
    }
}
?><!doctype html><html lang="<?= $h($current_language) ?>"><head><?php require __DIR__ . '/includes/pwa.php'; ?><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content"><title>Onboarding | VAYUMA TRIX</title><link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium"><link rel="stylesheet" href="frontend/css/onboarding.css?v=21"><link rel="stylesheet" href="frontend/css/staff-workspace.css?v=1"></head><body class="va-dark-forms">
<?php vayuma_language_selector(); ?>
<main class="onboard"><?php $workspaceBackMenu = false; require __DIR__ . '/includes/workspace_back.php'; ?><header class="onboard-header onboard-header--workspace"><div><span class="onboard-eyebrow">VAYUMA TRIX · STAFF WORKSPACE</span><h1><?= $h($tr('Onboarding workspace','Eneo la usajili')) ?></h1><p><?= $h($tr('For authorized onboarding staff','Kwa wafanyakazi walioidhinishwa')) ?></p>
<p class="onboard-identity" role="status"><span class="onboard-identity__who"><?= $h($tr('Signed in as','Ingia kama')) ?> <strong><?= $h($staffName !== '' ? $staffName : $tr('Staff member','Mfanyakazi')) ?></strong><?= $staffRole !== '' ? ' · ' . $h(ucwords(str_replace('_',' ',$staffRole))) : '' ?></span><span class="onboard-identity__ward"><?= $h($tr('Active ward assignment','Wadi inayotumika')) ?>: <strong><?= $h($staffWardLabel !== '' ? $staffWardLabel : $tr('not set yet — appears with your first registration','haijawekwa — inaonekana na usajili wako wa kwanza')) ?></strong></span></p>
</div><details class="onboard-account"><summary aria-label="<?= $h($tr('Staff account options','Chaguo za akaunti')) ?>"><?= $h($tr('Account','Akaunti')) ?> <span aria-hidden="true"><?= vayuma_svg_glyph('arrow-down') ?></span></summary><div class="onboard-account-menu"><form method="post"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="lock_staff"><button type="submit"><?= $h($tr('Lock staff access','Funga ufikiaji wa wafanyakazi')) ?></button></form><?php
/* 2026-12-22 user: "when im inside Staff Access I see two Admin links, one is Manage
   Accounts the other is Admin Control Room — reduce these redundancies".
   ONE destination per person, named for what they can actually open:
     • Control Room access (VAYUMA_ADMIN_USER_IDS allow-list or the staff-admin unlock):
       "Admin Control Room". Its own sidebar already carries "Accounts & access" →
       staff_accounts.php (admin_dashboard.php), so the roster is one click inside and
       does not need a second, competing menu row.
     • Staff without admin rights: "Manage accounts". The Control Room card in
       staff_accounts.php is gated by vayuma_staff_admin_active(), so offering it here
       would only lead a colleague to a 403 — which is what the old pair did.
   Both pages still enforce their own server-side gates; a menu label is never
   authorisation, and the roster link in the shared account menu stays unlock-gated. */
require_once __DIR__ . '/includes/account_admin.php';
$vayMenuStaffId = (int)($_SESSION['user_id'] ?? 0);
$vayMenuCanAdmin = $vayMenuStaffId > 0 && (vayuma_account_is_site_admin($vayMenuStaffId)
    || (function_exists('vayuma_staff_admin_active') && vayuma_staff_admin_active($vayMenuStaffId)));
?>
<a class="onboard-accounts-link" href="<?= $vayMenuCanAdmin ? 'admin_dashboard.php' : 'staff_accounts.php' ?>"><?= $h($vayMenuCanAdmin ? $tr('Admin Control Room','Chumba cha udhibiti') : $tr('Manage accounts','Simamia akaunti')) ?></a><a href="auth/logout.php"><?= $h($tr('Sign out','Toka')) ?></a></div></details></header>
<details class="onboard-guidance"><summary><?= $h($tr('Before you begin','Kabla ya kuanza')) ?></summary><p><?= $h($tr('Internet is required to save and download; nothing is queued offline. Collect information only with permission. An onboarding record is not a login account or subscription.','Mtandao unahitajika kuhifadhi na kupakua; hakuna kinachotumwa baadaye bila mtandao. Kusanya taarifa kwa ruhusa pekee. Rekodi si akaunti ya kuingia au usajili.')) ?></p></details><p id="onboard-offline" class="onboard-error" role="status" hidden><?= $h($tr('You appear to be offline. Reconnect before saving or downloading; nothing has been submitted.','Inaonekana huna mtandao. Unganisha kabla ya kuhifadhi au kupakua; hakuna kilichotumwa.')) ?></p>
<?php if ($notice): ?><p class="onboard-notice" role="status"><?= $h($notice) ?></p><?php endif; ?>
<?php $savedFlash = $_SESSION['onboarding_saved'] ?? null; unset($_SESSION['onboarding_saved']); if (is_array($savedFlash)): ?><div class="onboard-saved-flash" role="status"><p><strong><?= $h($tr('Recorded','Imehifadhiwa')) ?>: <?= $h((string)($savedFlash['name'] ?? '')) ?></strong><?= !empty($savedFlash['role']) ? ' · ' . $h(ucwords(str_replace('_',' ',(string)$savedFlash['role']))) : '' ?><?= !empty($savedFlash['county']) ? ' · ' . $h((string)$savedFlash['county']) : '' ?></p><?php if (!empty($savedFlash['claim_id_needed'])): ?><p><?= $h($tr('This record is saved. Before the farmer can claim an account, an authorized staff member must securely add their National ID.','Rekodi hii imehifadhiwa. Kabla mkulima hajadai akaunti, mfanyakazi aliyeidhinishwa lazima aongeze kitambulisho cha Taifa kwa njia salama.')) ?></p><?php endif; ?><p class="onboard-saved-flash__actions"><a class="va-btn va-btn--primary va-btn--sm" href="#add-person"><?= $h($tr('Register another person','Sajili mtu mwingine')) ?></a> <a class="va-btn va-btn--outline va-btn--sm" href="#my-queue"><?= $h($tr('My recent registrations','Usajili wangu wa karibuni')) ?></a></p></div><?php endif; ?>
<?php if ($error): ?><p class="onboard-error" role="alert"><?= $h($error) ?></p><?php endif; ?>
<?php if (!$intakeReady): ?><p class="onboard-error" role="status">Intake cannot save new records until an administrator applies the onboarding database migrations. Existing views may still be read below.</p><?php endif; ?>
<nav class="onboard-segments" aria-label="<?= $h($tr('Workspace sections','Sehemu za kazi')) ?>" data-workspace-nav data-post-tab="<?= (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') ? ((($_POST['action'] ?? '') === 'find_record' || in_array(($_POST['action'] ?? ''), ['reset_claim','update_farmer_id'], true)) ? 'records' : 'add-person') : '' ?>"><a href="#add-person"><?= $h($tr('Add Farmer','Ongeza mkulima')) ?></a><a href="#my-queue"><?= $h($tr('My Queue','Safari Zangu')) ?></a><a href="#records"><?= $h($tr('Records','Rekodi')) ?></a><a href="#staff-report"><?= $h($tr('Staff Report','Ripoti')) ?></a></nav>
<section class="onboard-card" id="add-person"><h2><?= $h($tr('Add a person','Ongeza mtu')) ?></h2><p><?= $h($tr('Record the person’s correct phone and details. National ID is optional during intake, but must be securely added before the person can claim the account using the exact phone and ID. No claim code is generated; National ID stays private and is never used for public profile lookup.','Hifadhi simu sahihi na taarifa za mtu. Kitambulisho cha Taifa ni hiari wakati wa usajili, lakini lazima kiongezwe kwa njia salama kabla mtu hajadai akaunti kwa kutumia simu na kitambulisho sahihi. Hakuna msimbo wa kudai unaotolewa; kitambulisho hubaki cha faragha na hakitumiki kutafuta wasifu hadharani.')) ?></p><form method="post" id="onboarding-form"><?= vayuma_csrf_field() ?><div class="onboard-progress" hidden aria-live="polite" data-first="<?= $h($tr('Step 1 of 2 · Personal details','Hatua ya 1 kati ya 2 · Taarifa binafsi')) ?>" data-second="<?= $h($tr('Step 2 of 2 · Farm details','Hatua ya 2 kati ya 2 · Taarifa za shamba')) ?>"><span class="onboard-progress-text"></span><span class="onboard-progress-track" aria-hidden="true"><span></span></span></div><div class="onboard-grid" data-intake-step="0">
<label><?= $h($tr('Full name','Jina kamili')) ?><input name="full_name" maxlength="100" required autocomplete="name" value="<?= $h($val('full_name')) ?>"></label>
<label><?= $h($tr('Phone number','Nambari ya simu')) ?><input name="phone" type="tel" required autocomplete="tel" value="<?= $h($val('phone')) ?>"></label>
<label data-farmer-field data-optional="true"><?= $h($tr('National ID number (optional)','Nambari ya kitambulisho (hiari)')) ?><input name="farmer_id" type="text" inputmode="numeric" maxlength="30" autocomplete="off" <?= $idKeyReady ? '' : 'disabled' ?>><small><?= $h($tr('Optional for onboarding. If omitted, authorized staff can add it later before the farmer claims an account. Spaces and dashes are okay.','Hiari wakati wa usajili. Ikiachwa, mfanyakazi aliyeidhinishwa anaweza kuiongeza baadaye kabla mkulima hajadai akaunti. Nafasi na vistari vinakubalika.')) ?></small></label><?php if (!$idKeyReady): ?><small class="onboard-note" role="status"><?= $h($tr('Secure ID storage is not configured. You can still save this farmer without an ID; an ID can be added after an administrator configures the key.','Hifadhi salama ya kitambulisho haijawekwa. Bado unaweza kuhifadhi mkulima bila kitambulisho; kinaweza kuongezwa baada ya msimamizi kuweka ufunguo.')) ?></small><?php endif; ?>
<div class="onboard-county"><label for="onboarding-county"><?= $h($tr('County','Kaunti')) ?></label><input id="onboarding-county" list="county-options" placeholder="<?= $h($tr('Select or type county','Chagua au andika kaunti')) ?>" autocomplete="off" value="<?= $h($val('county')) ?>" disabled hidden><datalist id="county-options"><?php foreach ($counties as $county): ?><option value="<?= $h($county) ?>"><?php endforeach; ?></datalist><select id="county-fallback" name="county" required aria-label="<?= $h($tr('County','Kaunti')) ?>"><option value=""><?= $h($tr('Select county','Chagua kaunti')) ?></option><?php foreach ($counties as $county): ?><option value="<?= $h($county) ?>" <?= $val('county') === $county ? 'selected' : '' ?>><?= $h($county) ?></option><?php endforeach; ?></select><small><?= $h($tr('Choose a county from the suggestions.','Chagua kaunti kutoka kwenye mapendekezo.')) ?></small></div>
<div class="onboard-loc-chain" data-loc-chain>
<div class="onboard-loc-mode" role="group" aria-label="<?= $h($tr('How to set the farm location','Jinsi ya kuweka eneo la shamba')) ?>"><button type="button" class="onboard-loc-mode-btn is-active" data-loc-mode-choice="manual" aria-pressed="true"><?= $h($tr('Enter manually','Ingiza kwa mkono')) ?></button><button type="button" class="onboard-loc-mode-btn" data-loc-mode-choice="map" aria-pressed="false"><?= $h($tr('Use location','Tumia eneo')) ?></button></div>
<label for="onboarding-sub-county"><?= $h($tr('Sub-county','Wilaya ndogo')) ?> <small>(<?= $h($tr('optional','hiari')) ?>)</small></label>
<input id="onboarding-sub-county" name="sub_county" list="sub-county-options" maxlength="120" autocomplete="off" placeholder="<?= $h($tr('Select or type sub-county','Chagua au andika wilaya ndogo')) ?>" value="<?= $h($val('sub_county')) ?>"><datalist id="sub-county-options"></datalist>
<input type="hidden" name="county_unit_id" value=""><input type="hidden" name="sub_county_unit_id" value="">
<label for="onboarding-ward"><?= $h($tr('Ward','Wadi')) ?> <small>(<?= $h($tr('optional — sets the exact weather point','hiari — huweka eneo halisi la hali ya hewa')) ?>)</small></label>
<input id="onboarding-ward" name="ward" list="ward-options" maxlength="120" autocomplete="off" placeholder="<?= $h($tr('Select or type ward','Chagua au andika wadi')) ?>" value="<?= $h($val('ward')) ?>"><datalist id="ward-options"></datalist>
<input type="hidden" name="farmer_location" value="">
<input type="hidden" name="ward_unit_id" value="">
<div class="onboard-loc-map" data-loc-mode-panel="map" hidden>
<div class="onboard-gps-row"><button type="button" class="onboard-gps" data-gps-capture><?= $h($tr('Capture GPS on the farm','Pata GPS shambani')) ?></button><input type="hidden" name="latitude" value="<?= $h($val('latitude')) ?>"><input type="hidden" name="longitude" value="<?= $h($val('longitude')) ?>"><small data-gps-note><?= $h($tr('Optional. GPS beats ward coordinates for weather.','Hiari. GPS ni sahihi zaidi ya wadi kwa hali ya hewa.')) ?></small></div><div id="farmMapPin"<?= $onboardMapCenter ? ' data-map-center-lat="' . $h(number_format($onboardMapCenter['lat'], 6, '.', '')) . '" data-map-center-lon="' . $h(number_format($onboardMapCenter['lon'], 6, '.', '')) . '"' : '' ?> style="width:100%;height:220px;border-radius:14px;overflow:hidden;border:1px solid #DCE8DD;background:#EAF1EA;margin-top:10px;"></div>
</div>
<p class="onboard-loc-fallback"><?= $h($tr('No GPS or map signal? The County, Sub-County and Ward lists above always work — a record can be saved with those alone.','Huna GPS au ramani? Orodha za Kaunti, Wilaya ndogo na Wadi hapo juu zinafanya kazi daima — rekodi inaweza kuhifadhiwa na hizo pekee.')) ?></p>
<p class="onboard-loc-preview" data-loc-preview hidden></p>
</div>
<div class="onboard-category"><label for="onboarding-role"><?= $h($tr('Stakeholder category','Aina ya mdau')) ?></label><select name="role" id="onboarding-role" required><?php foreach ($roles as $role): ?><option value="<?= $h($role) ?>" <?= $val('role') === $role ? 'selected' : '' ?>><?= $h(ucwords(str_replace('_',' ',$role))) ?></option><?php endforeach; ?></select><button id="onboarding-role-details" type="button" hidden><?= $h($tr('Continue to category details','Endelea kwa taarifa za aina')) ?></button></div>
</div><div data-intake-step="1"><div class="onboard-grid">
<label data-farmer-field><?= $h($tr('Primary crops or livestock','Mazao au mifugo mikuu')) ?><input name="activity" maxlength="255" value="<?= $h($val('activity')) ?>"><small><?= $h($tr('Required for farmers','Inahitajika kwa wakulima')) ?></small></label>
<label data-farmer-field><?= $h($tr('Farm size','Ukubwa wa shamba')) ?><input name="farm_size" inputmode="decimal" type="number" min="0.01" max="1000000" step="0.01" value="<?= $h($val('farm_size')) ?>"><small><?= $h($tr('Required for farmers','Inahitajika kwa wakulima')) ?></small></label>
<label data-farmer-field><?= $h($tr('Size unit','Kipimo cha ukubwa')) ?><select name="farm_size_unit"><option value=""><?= $h($tr('Select unit','Chagua kipimo')) ?></option><option value="acres" <?= $val('farm_size_unit') === 'acres' ? 'selected' : '' ?>>Acres</option><option value="hectares" <?= $val('farm_size_unit') === 'hectares' ? 'selected' : '' ?>>Hectares</option></select></label>
<label><?= $h($tr('Preferred language','Lugha inayopendelewa')) ?><select name="preferred_language" required><option value="en" <?= $val('preferred_language') === 'en' ? 'selected' : '' ?>>English</option><option value="sw" <?= $val('preferred_language') === 'sw' ? 'selected' : '' ?>>Kiswahili</option></select></label>
</div><label class="onboard-consent"><input type="checkbox" name="consent" value="yes" required> <?= $h($tr('The person has agreed to VAYUMA TRIX storing the details provided, including a National ID if supplied, for onboarding and authorized staff reports.','Mhusika amekubali VAYUMA TRIX ihifadhi taarifa zilizotolewa, ikiwemo kitambulisho cha Taifa ikiwa kimetolewa, kwa usajili na ripoti za wafanyakazi walioidhinishwa.')) ?></label></div><div class="onboard-form-actions"><button type="button" class="onboard-step-back" hidden><?= $h($tr('Back','Nyuma')) ?></button><button type="button" class="onboard-step-next" hidden><?= $h($tr('Continue','Endelea')) ?> <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button><button type="submit" class="onboard-submit" data-busy-label="<?= $h($tr('Saving…','Inahifadhi…')) ?>" <?= $intakeReady ? '' : 'disabled' ?>><?= $h($tr('Save onboarding record','Hifadhi rekodi')) ?></button></div></form></section>
<section class="onboard-card" id="my-queue"><h2><?= $h($tr('My recent registrations','Usajili wangu wa karibuni')) ?></h2>
<p><?= $h($tr('Everything you submitted on this account — verify each person is complete and claimed.','Kila ulichowasilisha kwenye akaunti hii — hakikisha kila mtu amekamilika na ameunganishwa.')) ?></p>
<?php if ($myQueueReady && $myQueue): ?>
<ul class="onboard-queue">
<?php foreach ($myQueue as $queueRow): $queuePerson = trim((string)($queueRow['person_name'] ?? '')) !== '' ? (string)$queueRow['person_name'] : $tr('Unnamed record','Rekodi bila jina'); ?>
<li><a href="onboarding/record_edit.php?id=<?= (int)$queueRow['record_id'] ?>"><strong><?= $h($queuePerson) ?></strong></a>
<span class="onboard-queue__meta"><?= $h((string)($queueRow['person_phone'] ?? '')) ?><?= !empty($queueRow['person_county']) ? ' · ' . $h((string)$queueRow['person_county']) : '' ?><?= !empty($queueRow['person_ward']) ? ' · ' . $h((string)$queueRow['person_ward']) : '' ?> · <?= $h(ucwords(str_replace('_',' ',(string)($queueRow['person_role'] ?? '')))) ?> · <?= $h((string)($queueRow['saved_at'] ?? '')) ?></span>
<span class="onboard-queue__state"><?= $h(($queueRow['claimed_by'] ?? null) !== null ? $tr('Claimed','Imeunganishwa') : $tr('Not claimed yet','Bado haijaunganishwa')) ?></span></li>
<?php endforeach; ?>
</ul>
<?php else: ?>
<p class="onboard-queue__empty"><?= $h($myQueueReady ? $tr('No registrations on this account yet.','Bado hakuna usajili kwenye akaunti hii.') : $tr('The recent list is unavailable right now — the Records tab still shows everything.','Orodha ya karibuni haipatikani sasa — kichupo cha Rekodi bado kinaonyesha kila kitu.')) ?></p>
<?php endif; ?>
<p><a href="onboarding.php?staff=<?= $staffId ?>#records"><?= $h($tr('See all my submissions','Ona mawasilisho yangu yote')) ?><?php foreach ($staffCounts as $staffCountRow) { if ((int)($staffCountRow['staff_id'] ?? 0) === $staffId) { echo ' (' . (int)($staffCountRow['total'] ?? 0) . ')'; break; } } ?></a></p>
</section>
<section class="onboard-card" id="records"><div class="onboard-records-head"><div><span class="onboard-overline"><?= $h($tr('YOUR WORKSPACE','ENEO LA KAZI')) ?></span><h2><?= $h($tr('People and records','Watu na rekodi')) ?></h2></div><form action="farmer_export.php" method="post" class="onboard-export-actions" aria-label="<?= $h($tr('Farmer CSV export','Pakua CSV ya wakulima')) ?>"><?= vayuma_csrf_field() ?><input type="hidden" name="search_query" value="<?= $h($searchQuery) ?>"><button type="submit" name="mode" value="download"><span class="onboard-export-glyph" aria-hidden="true"></span> <?= $h($tr('Download farmers CSV','Pakua CSV ya wakulima')) ?></button><button type="submit" name="mode" value="preview" class="onboard-export-preview"><?= $h($tr('Preview','Angalia')) ?></button></form></div><p class="onboard-export-help"><small><?= $h($tr('Download includes registered accounts and unclaimed staff records, not just this list. A search filters all farmer records. To share, use your device’s file sharing after downloading. CSV contains confidential IDs and contacts; share only with authorized people.','Upakuaji unajumuisha akaunti na rekodi za wafanyakazi ambazo hazijaunganishwa, si orodha hii pekee. Utafutaji huchuja rekodi zote za wakulima. Shiriki faili kupitia kifaa chako baada ya kupakua. CSV ina taarifa za siri; shiriki na walioidhinishwa tu.')) ?></small></p><nav class="onboard-tabs" aria-label="<?= $h($tr('Record lists','Orodha za rekodi')) ?>"><a href="onboarding.php#records" <?= $view === 'onboarded' ? 'aria-current="page"' : '' ?>><?= $h($tr('Onboarded farmers','Wakulima waliosajiliwa')) ?><?php if (isset($tabCounts['onboarded'])): ?> <span class="vy-tab-count"><?= (int)$tabCounts['onboarded'] ?></span><?php endif; ?></a><a href="onboarding.php?view=farmers#records" <?= $view === 'farmers' ? 'aria-current="page"' : '' ?>><?= $h($tr('Registered accounts','Akaunti za wakulima')) ?></a><a href="onboarding.php?view=all#records" <?= $view === 'all' ? 'aria-current="page"' : '' ?>><?= $h($tr('All categories','Aina zote')) ?><?php if (isset($tabCounts['all'])): ?> <span class="vy-tab-count"><?= (int)$tabCounts['all'] ?></span><?php endif; ?></a></nav>
<form method="get" action="onboarding.php#records" class="vy-filter-bar" aria-label="<?= $h($tr('Filter records','Chuja rekodi')) ?>"><input type="hidden" name="view" value="<?= $h($view) ?>"><label><?= $h($tr('Staff member','Mfanyakazi')) ?><select name="staff"><option value=""><?= $h($tr('All staff','Wafanyakazi wote')) ?></option><?php foreach ($staffCounts as $count): if (($count['staff_id'] ?? null) === null) continue; ?><option value="<?= (int)$count['staff_id'] ?>" <?= $staffFilter === (int)$count['staff_id'] ? 'selected' : '' ?>><?= vayuma_staff_marker($count['full_name'] ?: $tr('Staff member','Mfanyakazi'), (int)$count['staff_id'], $h) ?></option><?php endforeach; ?></select></label><label><?= $h($tr('County','Kaunti')) ?><select name="county"><option value=""><?= $h($tr('All counties','Kaunti zote')) ?></option><?php foreach ($counties as $county): ?><option value="<?= $h($county) ?>" <?= $countyFilter === $county ? 'selected' : '' ?>><?= $h($county) ?></option><?php endforeach; ?></select></label><label><?= $h($tr('Claim status','Hali ya kuunganisha')) ?><select name="claim"><option value=""><?= $h($tr('All records','Rekodi zote')) ?></option><option value="unclaimed" <?= $claimFilter === 'unclaimed' ? 'selected' : '' ?>><?= $h($tr('Not claimed','Haijaunganishwa')) ?></option><option value="claimed" <?= $claimFilter === 'claimed' ? 'selected' : '' ?>><?= $h($tr('Claimed','Imeunganishwa')) ?></option></select></label><button type="submit"><?= $h($tr('Apply','Tumia')) ?></button><a class="vy-filter-clear" href="onboarding.php?view=<?= $h($view) ?>#records"><?= $h($tr('Clear','Futa')) ?></a></form>
<p class="vy-showing" role="status"><?php if ($recordsAvailable && $totalMatching !== null): ?><?= $h($tr('Showing','Inaonyesha')) ?> <?= count($rows) > 0 ? (($page - 1) * 50 + 1) . '–' . (($page - 1) * 50 + count($rows)) : '0' ?> <?= $h($tr('of','kati ya')) ?> <?= (int)$totalMatching ?><?php else: ?><?= $h($tr('Showing','Inaonyesha')) ?> <?= count($rows) ?><?php endif; ?></p>
<p><?= $h($view === 'farmers' ? $tr('Registered farmer accounts, including those without a completed profile.','Akaunti za wakulima, hata kama wasifu haujakamilika.') : ($view === 'onboarded' ? $tr('All staff-onboarded farmers, including claimed and unclaimed records.','Wakulima wote waliosajiliwa na wafanyakazi, waliojipatia akaunti na ambao bado.') : $tr('Staff-added records across all categories.','Rekodi za wafanyakazi katika aina zote.'))) ?></p>
<form method="post" action="onboarding.php#records" class="onboard-search"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="find_record"><input type="hidden" name="view" value="<?= $h($view) ?>"><label for="search-query" class="onboard-search-label"><?= $h($tr('Search name, phone, county or staff member','Tafuta jina, simu, kaunti au mfanyakazi')) ?></label><div class="onboard-search-row"><div class="onboard-search-input"><input id="search-query" name="search_query" type="search" maxlength="200" autocomplete="off" value="<?= $h($searchQuery) ?>"><a class="onboard-clear" aria-label="<?= $h($tr('Clear search','Futa utafutaji')) ?>" title="<?= $h($tr('Clear search','Futa utafutaji')) ?>" href="onboarding.php?view=<?= $h($view) ?>#records">×</a></div><button type="submit"><?= $h($tr('Search','Tafuta')) ?></button></div></form>
<p><small><?= $h($tr('Search stays in this request, not the address bar. Records are private to authorized staff.','Utafutaji hauonekani kwenye anwani ya ukurasa. Rekodi ni za wafanyakazi walioidhinishwa tu.')) ?></small></p>
<div class="onboard-record-actions"><button type="button" id="expand-records" hidden data-expand="<?= $h($tr('Expand all','Fungua zote')) ?>" data-collapse="<?= $h($tr('Collapse all','Funga zote')) ?>"><?= $h($tr('Expand all','Fungua zote')) ?></button></div>
<?php if ($view !== 'farmers' && !vayuma_onboarding_claim_enabled()): ?><p class="onboard-note"><?= $h($tr('Farmer claiming is currently disabled.','Kuunganisha akaunti za wakulima kumezimwa kwa sasa.')) ?></p><?php endif; ?>
<?php if ($recordsAvailable && !$rows): ?><div class="onboard-empty"><span aria-hidden="true"><?= vayuma_svg_glyph('search') ?></span><p><?= $h($searchActive ? $tr('No records found. Try another name, phone or detail.','Hakuna rekodi. Jaribu jina, simu au taarifa nyingine.') : $tr('No records found. Add a person to get started.','Hakuna rekodi. Ongeza mtu kuanza.')) ?></p></div><?php endif; ?>
<?php foreach ($rows as $row):
  $idValue = trim((string)($row['farmer_id'] ?? '')); $idUnavailable = false;
  if ($idValue === '' && !empty($row['farmer_id_ciphertext']) && $idKeyReady) { try { $idValue = vayuma_farmer_id_decrypt($row['farmer_id_ciphertext']); } catch (Throwable $e) { $idUnavailable = true; error_log('VAYUMA onboarding legacy ID unavailable.'); } }
  $roleLabel = ucwords(str_replace('_',' ',(string)($row['stakeholder_role'] ?? 'farmer')));
?><article class="onboard-person"<?= !empty($row['staff_id']) ? ' data-staff-color="' . $h(vayuma_staff_color_hex((int)$row['staff_id'])) . '"' : '' ?>><details class="onboard-record"><summary><span class="onboard-person-summary"><?php if (!empty($row['staff_id'])): ?><span class="vy-staff-dot" style="background:<?= $h(vayuma_staff_color_hex((int)$row['staff_id'])) ?>" title="<?= $h($tr('Onboarded by','Ameandikwa na')) ?> <?= $h($row['staff_name'] ?: $tr('staff','mfanyakazi')) ?>" aria-hidden="true"></span><?php endif; ?><strong><?= $h($row['full_name']) ?></strong><span><?= $h($row['phone_identity'] ?? $row['phone'] ?? '—') ?></span><span><?= $h(vayuma_onboarding_location_line($row, $tr)) ?></span><span><?= $h($roleLabel) ?></span><?php if ($view !== 'farmers' && array_key_exists('claimed_by_user_id', $row)): ?><span class="vy-claim-chip<?= $row['claimed_by_user_id'] !== null ? ' is-claimed' : '' ?>"><?= $h($row['claimed_by_user_id'] !== null ? $tr('Claimed','Imeunganishwa') : $tr('Not claimed','Haijaunganishwa')) ?></span><?php endif; ?></span><span class="onboard-details-label"><?= $h($tr('Details','Taarifa')) ?></span></summary><div class="onboard-detail-grid">
<div><strong><?= $h($tr('Sub-county','Wilaya ndogo')) ?></strong><span><?= $h(!empty($row['sub_county']) ? $row['sub_county'] : '—') ?></span></div><div><strong><?= $h($tr('Ward','Wadi')) ?></strong><span><?= $h(!empty($row['ward']) ? $row['ward'] : '—') ?></span></div><div><strong><?= $h($tr('Weather point','Eneo la hali ya hewa')) ?></strong><span><?php $pt = vayuma_onboarding_best_point($row); if ($pt !== null): ?><?= $h(round($pt['lat'], 4) . ', ' . round($pt['lon'], 4)) ?> <small>(<?= $h($pt['level']) ?>)</small><?php else: ?>—<?php endif; ?></span></div>
<div><strong><?= $h($tr('Village or farm location','Kijiji au eneo la shamba')) ?></strong><span><?= $h($row['farmer_location'] ?: '—') ?></span></div><div><strong><?= $h($tr('Primary crops or livestock','Mazao au mifugo mikuu')) ?></strong><span><?= $h($row['activity'] ?: '—') ?></span></div><div><strong><?= $h($tr('Farm size & unit','Ukubwa na kipimo')) ?></strong><span><?= $h(($row['farm_size'] ?? '') !== '' && $row['farm_size'] !== null ? $row['farm_size'].' '.($row['farm_size_unit'] ?? '') : '—') ?></span></div><div><strong><?= $h($tr('Preferred language','Lugha inayopendelewa')) ?></strong><span><?= $h($row['preferred_language'] ?: '—') ?></span></div><div><strong><?= $h($tr('National ID number','Nambari ya kitambulisho')) ?></strong><?php if ($idValue !== ''): ?><span class="onboard-id" data-id="<?= $h($idValue) ?>" data-mask="••••<?= $h(substr($idValue,-4)) ?>">••••<?= $h(substr($idValue,-4)) ?></span><button type="button" class="onboard-id-toggle" aria-pressed="false" data-show="<?= $h($tr('Show ID','Onyesha kitambulisho')) ?>" data-hide="<?= $h($tr('Hide ID','Ficha kitambulisho')) ?>" hidden><?= $h($tr('Show ID','Onyesha kitambulisho')) ?></button><?php else: ?><span><?= $h($idUnavailable ? $tr('Unavailable','Haipatikani') : '—') ?></span><?php endif; ?></div></div>
<?php if ($view !== 'farmers'): ?><small><?= $h($tr('Recorded by','Ameandika')) ?> <?= vayuma_staff_marker($row['staff_name'] ?: $tr('Staff member','Mfanyakazi'), (int)($row['staff_id'] ?? 0), $h) ?> · <?= $h($row['created_at']) ?> · <?= $h($row['claimed_by_user_id'] !== null ? $tr('Claimed','Imeunganishwa') : $tr('Not claimed','Haijaunganishwa')) ?></small><?php if (!empty($row['id'])): ?><a class="vy-edit-link" href="onboarding/record_edit.php?id=<?= (int)$row['id'] ?>"><?= $h($tr('Preview & edit','Angalia na hariri')) ?> ›</a><?php endif; ?><?php if (vayuma_onboarding_claim_enabled() && $row['stakeholder_role'] === 'farmer' && $row['claimed_by_user_id'] === null): ?><form method="post"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="reset_claim"><input type="hidden" name="record_id" value="<?= (int)$row['id'] ?>"><button type="submit"><?= $h($tr('Reset claim verification attempts','Fungua majaribio ya kudai')) ?></button></form><details><summary><?= $h($tr('Add or correct farmer ID','Ongeza au rekebisha kitambulisho')) ?></summary><form method="post"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="update_farmer_id"><input type="hidden" name="record_id" value="<?= (int)$row['id'] ?>"><label><?= $h($tr('Farmer ID number','Nambari ya kitambulisho')) ?><input name="farmer_id" type="text" inputmode="numeric" minlength="5" maxlength="30" autocomplete="off" required><small>Spaces and dashes are okay.</small></label><button type="submit"><?= $h($tr('Save ID and reset attempts','Hifadhi kitambulisho na ufungue majaribio')) ?></button></form></details><?php endif; ?><?php endif; ?></details></article><?php endforeach; ?>
<nav class="onboard-pages" aria-label="Pagination"><?php if ($searchActive): ?><?php foreach ([-1,1] as $direction): if (($direction < 0 && $page <= 1) || ($direction > 0 && !$more)) continue; ?><form method="post" action="onboarding.php#records"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="find_record"><input type="hidden" name="view" value="<?= $h($view) ?>"><input type="hidden" name="search_query" value="<?= $h($searchQuery) ?>"><input type="hidden" name="page" value="<?= $page+$direction ?>"><button type="submit"><?= $direction < 0 ? $h($tr('Previous','Iliyotangulia')) : $h($tr('Next','Inayofuata')) ?></button></form><?php endforeach; ?><?php else: ?><?php if ($page > 1): ?><a href="?view=<?= $h($view) ?>&amp;page=<?= $page-1 ?>#records"><svg class="vy-arrow vy-arrow--back" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M19 12H5M11 6l-6 6 6 6"/></svg><?= $h($tr('Previous','Iliyotangulia')) ?></a><?php endif; ?><?php if ($more): ?><a href="?view=<?= $h($view) ?>&amp;page=<?= $page+1 ?>#records"><?= $h($tr('Next','Inayofuata')) ?> <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a><?php endif; ?><?php endif; ?><span><?= $h($tr('Page','Ukurasa')) ?> <?= $page ?></span></nav></section>
<section class="onboard-card onboard-report" id="staff-report"><div class="onboard-totals"><div><span>Registered farmer accounts</span><strong><?= $registeredFarmerCount === null ? 'Unavailable' : number_format($registeredFarmerCount) ?></strong></div><div><span>Staff onboarding farmer records</span><strong><?= $onboardedFarmerCount === null ? 'Unavailable' : number_format($onboardedFarmerCount) ?></strong></div></div><p><small>These totals overlap: a claimed record may also be a registered account.</small></p><h2><?= $h($tr('Records by staff','Rekodi kwa mfanyakazi')) ?></h2><p><?= $h($tr('Saved onboarding records attributed to each staff account.','Rekodi zilizohifadhiwa kwa kila akaunti ya mfanyakazi.')) ?></p><?php if (!$staffCountsAvailable): ?><p class="onboard-error" role="status"><?= $h($tr('Staff report is temporarily unavailable.','Ripoti ya wafanyakazi haipatikani kwa sasa.')) ?></p><?php elseif (!$staffCounts): ?><p><?= $h($tr('No records yet. Staff totals will appear after the first record is saved.','Bado hakuna rekodi. Jumla itaonekana rekodi ya kwanza ikihifadhiwa.')) ?></p><?php endif; ?><?php foreach ($staffCounts as $count): ?><p class="vy-staff-chip"><?= vayuma_staff_marker($count['full_name'] ?: $tr('Staff member','Mfanyakazi'), (int)($count['staff_id'] ?? 0), $h) ?> <strong><?= (int)$count['total'] ?></strong></p><?php endforeach; ?></section>
</main><link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"><script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" defer></script><script src="frontend/js/farm-map-pin.js?v=5" defer></script><script src="assets/js/onboarding-workspace.js?v=13" defer></script><script src="assets/js/onboarding-location.js?v=3" defer></script></body></html>
