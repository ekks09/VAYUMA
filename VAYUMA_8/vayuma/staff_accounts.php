<?php
/**
 * Staff Access → Accounts. Lists every registered account and shows how it
 * came in: self-registered, or enrolled by staff and then claimed. It also
 * shows test, deactivated and unfinished accounts.
 * Read-only for unlocked staff. With the separate admin passphrase
 * (VAYUMA_STAFF_ADMIN_KEY) admins can edit, re-categorise, deactivate and
 * reactivate accounts, flag test accounts, and delete test accounts
 * permanently. See includes/account_admin.php.
 */
session_start();
header('Cache-Control: private, no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: same-origin');
if (($_SESSION['logged_in'] ?? false) !== true || !isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }
$staffId = (int)$_SESSION['user_id'];
$vayumaDbReadinessProbe = true;
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/onboarding_policy.php';
require_once __DIR__ . '/includes/onboarding_lock.php';
require_once __DIR__ . '/includes/login_identity.php';
require_once __DIR__ . '/includes/farmer_identity.php';
require_once __DIR__ . '/includes/schema_guard.php';
require_once __DIR__ . '/config/admin.php';
require_once __DIR__ . '/includes/account_admin.php';

// Staff unlock happens on onboarding.php; without it there is nothing to show.
if (!vayuma_staff_unlocked($staffId)) { vayuma_staff_admin_clear(); header('Location: onboarding.php'); exit; }

$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$sw = vayuma_lang_is_sw();
$tr = static fn($en, $kiswahili) => $sw ? $kiswahili : $en;
$roles = vayuma_account_roles();
$keyState = vayuma_staff_admin_key_state();
$schemaReady = vayuma_account_admin_schema_ready($conn);
$isAdmin = vayuma_staff_admin_active($staffId);
$notice = (string)($_SESSION['staff_accounts_notice'] ?? ''); unset($_SESSION['staff_accounts_notice']);
$error = '';
$self = 'staff_accounts.php';

$flash = static function (string $message, string $to): void {
    $_SESSION['staff_accounts_notice'] = $message;
    header('Location: ' . $to); exit;
};

/** Load one account row for admin actions (FOR UPDATE inside a transaction). */
$loadTarget = static function ($conn, int $id, bool $lock = false): ?array {
    $stmt = $conn->prepare('SELECT id, full_name, phone, email, role, password FROM users WHERE id=? LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
    if (!$stmt) throw new RuntimeException('Account unavailable');
    $stmt->bind_param('i', $id); $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc(); $stmt->close();
    return $row ?: null;
};

$searchQuery = '';
$searchPage = 1;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if (!vayuma_csrf_valid()) {
        http_response_code(403); $error = $tr('Your session expired. Refresh and try again.', 'Muda wako umeisha. Onyesha upya ujaribu tena.');
    } elseif ($action === 'search') {
        $searchQuery = mb_substr(trim(is_string($_POST['q'] ?? null) ? $_POST['q'] : ''), 0, 120);
        $pageText = is_string($_POST['page'] ?? null) ? $_POST['page'] : '1';
        $searchPage = ctype_digit($pageText) ? max(1, min((int)$pageText, 100000)) : 1;
    } elseif (in_array($action, ['ac_listing_state', 'ac_post_moderate', 'ac_community_import', 'ac_feed_probe'], true)) {
        /* 2026-12-13 (user: "redefine my Admin controlls ... Market control
           and Community"): inline Admin Portal actions — admin-gated and
           audited, statuses match the LIVE schema enums. */
        require_once __DIR__ . '/includes/admin_console.php';
        if (!vayuma_staff_admin_active($staffId)) {
            http_response_code(403);
            $error = $tr('Unlock admin tools first.', 'Fungua zana za msimamizi kwanza.');
        } else {
            try {
                if ($action === 'ac_listing_state') {
                    $res = vayuma_ac_listing_set_status($conn, $staffId, (int)($_POST['listing_id'] ?? 0), (string)($_POST['listing_status'] ?? ''));
                    $flash($res['message'], $self);
                } elseif ($action === 'ac_post_moderate') {
                    $res = vayuma_ac_moderate_post($conn, $staffId, (int)($_POST['post_id'] ?? 0), (string)($_POST['mod_action'] ?? ''));
                    $flash($res['message'], $self);
                } elseif ($action === 'ac_community_import') {
                    $res = vayuma_ac_import_posts($conn, 2500, 15);
                    if ((string)($_POST['ac_import_json'] ?? '') === '1') {
                        // One-click full import: the page loops this call until
                        // done=true and shows live progress (2026-12-14).
                        header('Content-Type: application/json');
                        echo json_encode(['ok' => true, 'data' => $res]);
                        exit;
                    }
                    $flash('Community import: +' . $res['inserted'] . ' posts from ' . $res['scanned'] . ' rows (' . $res['seconds'] . 's) — total ' . $res['have'] . ($res['done'] ? ' — corpus complete' : ' — press again to continue') . ($res['error'] !== '' ? ' — ' . $res['error'] : ''), $self);
                } else {
                    $_SESSION['ac_probe'] = vayuma_ac_feed_probe($conn);
                    $flash($tr('Feed check complete.', 'Ukaguzi wa mtiririko umekamilika.'), $self);
                }
            } catch (Throwable $acActionError) {
                // 2026-12-14 (user: "most of those actions never even work"):
                // the catch-all hid every real failure behind a generic 503.
                error_log('VAYUMA admin console action failed: ' . $acActionError->getMessage());
                http_response_code(503);
                $error = $tr('That action failed', 'Kitendo hicho kimeshindwa') . ': ' . $acActionError->getMessage();
            }
        }
    } elseif ($action === 'admin_lock') {
        vayuma_staff_admin_clear();
        $flash($tr('Admin tools locked.', 'Zana za msimamizi zimefungwa.'), $self);
    } elseif ($action === 'admin_unlock') {
        $pass = is_string($_POST['admin_passphrase'] ?? null) ? $_POST['admin_passphrase'] : '';
        unset($_POST['admin_passphrase']);
        if ($keyState !== 'ok') { http_response_code(403); $error = $tr('Admin tools are not configured.', 'Zana za msimamizi hazijawekwa.'); }
        elseif (!$schemaReady) { http_response_code(503); $error = $tr('Run the staff account admin migration first.', 'Endesha uhamishaji wa msimamizi wa akaunti kwanza.'); }
        else {
            try {
                $result = vayuma_staff_admin_unlock_attempt($conn, $staffId, $pass);
                unset($pass);
                if ($result === 'ok') {
                    if (!session_regenerate_id(true)) throw new RuntimeException('Session unavailable');
                    $_SESSION['staff_admin_user_id'] = $staffId;
                    $_SESSION['staff_admin_fingerprint'] = vayuma_staff_admin_fingerprint();
                    $_SESSION['staff_admin_seen_at'] = time();
                    try { vayuma_account_audit($conn, $staffId, $staffId, 'admin_unlock', 'Admin tools unlocked'); } catch (Throwable $ignored) {}
                    $flash($tr('Admin tools unlocked for 30 minutes of activity.', 'Zana za msimamizi zimefunguliwa kwa dakika 30 za shughuli.'), $self);
                }
                elseif ($result === 'limited') { http_response_code(429); $error = $tr('Too many attempts. Try again after 15 minutes.', 'Majaribio mengi. Jaribu tena baada ya dakika 15.'); }
                elseif ($result !== 'ok') { http_response_code(403); $error = $tr('Admin passphrase not accepted.', 'Nenosiri la msimamizi halikukubaliwa.'); }
            } catch (Throwable $e) {
                unset($pass);
                error_log('VAYUMA staff admin unlock unavailable.');
                http_response_code(503); $error = $tr('Admin tools are temporarily unavailable.', 'Zana za msimamizi hazipatikani kwa sasa.');
            }
        }
    } else {
        // Every remaining action changes an account: admin + audit required.
        $targetText = is_string($_POST['user_id'] ?? null) ? $_POST['user_id'] : '';
        $targetId = ctype_digit($targetText) ? (int)$targetText : 0;
        $back = $self . '?user=' . $targetId;
        try {
            if (!$isAdmin) throw new DomainException($tr('Unlock admin tools to make changes.', 'Fungua zana za msimamizi ili kubadilisha.'));
            if (!$schemaReady) throw new DomainException($tr('Run the staff account admin migration first.', 'Endesha uhamishaji wa msimamizi wa akaunti kwanza.'));
            if ($targetId < 1) throw new DomainException($tr('Choose a valid account.', 'Chagua akaunti halali.'));
            $isSelf = $targetId === $staffId;
            if (!in_array($action, ['edit_details', 'set_role', 'deactivate', 'reactivate', 'set_test', 'save_note', 'delete_account'], true)) {
                throw new DomainException($tr('Unknown action.', 'Kitendo kisichojulikana.'));
            }
            if ($isSelf && in_array($action, ['set_role', 'deactivate', 'delete_account', 'set_test'], true)) {
                throw new DomainException($tr('You cannot do this to your own account.', 'Huwezi kufanya hivi kwa akaunti yako mwenyewe.'));
            }
            if (in_array($action, ['deactivate', 'delete_account'], true) && vayuma_account_is_site_admin($targetId)) {
                throw new DomainException($tr('Site administrator accounts are protected here.', 'Akaunti za wasimamizi wa tovuti zinalindwa hapa.'));
            }
            if (!$conn->begin_transaction()) throw new RuntimeException('Transaction unavailable');
            try {
                $target = $loadTarget($conn, $targetId, true);
                if (!$target) throw new DomainException($tr('That account no longer exists.', 'Akaunti hiyo haipo tena.'));
                $message = '';
                if ($action === 'edit_details') {
                    $name = trim(is_string($_POST['full_name'] ?? null) ? $_POST['full_name'] : '');
                    $name = (string)preg_replace('/\s+/', ' ', $name);
                    $phone = vayuma_onboarding_phone(is_string($_POST['phone'] ?? null) ? $_POST['phone'] : '');
                    $email = strtolower(trim(is_string($_POST['email'] ?? null) ? $_POST['email'] : ''));
                    if (mb_strlen($name) < 2 || mb_strlen($name) > 150) throw new DomainException($tr('Enter a full name of 2 to 150 characters.', 'Weka jina kamili la herufi 2 hadi 150.'));
                    if ($phone === null) throw new DomainException($tr('Enter a valid phone number.', 'Weka nambari sahihi ya simu.'));
                    if ($email !== '' && (strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL))) throw new DomainException($tr('Enter a valid email address or leave it empty.', 'Weka barua pepe sahihi au uiache wazi.'));
                    $changed = [];
                    if ($name !== (string)$target['full_name']) $changed[] = 'name';
                    if ($phone !== vayuma_onboarding_phone((string)$target['phone'])) $changed[] = 'phone';
                    if ($email !== strtolower(trim((string)$target['email']))) $changed[] = 'email';
                    if (!$changed) throw new DomainException($tr('Nothing changed.', 'Hakuna kilichobadilika.'));
                    if (in_array('phone', $changed, true)) {
                        vayuma_onboarding_lock_phone($conn, $phone);
                        [$p1, $p2, $p3] = vayuma_login_phone_variants($phone);
                        $dup = $conn->prepare("SELECT id FROM users WHERE id<>? AND (phone_identity=? OR REPLACE(phone_identity, '.', '') IN (?, ?, ?)) LIMIT 1");
                        if (!$dup) throw new RuntimeException('Phone check unavailable');
                        $dup->bind_param('issss', $targetId, $phone, $p1, $p2, $p3); $dup->execute();
                        if ($dup->get_result()->fetch_assoc()) throw new DomainException($tr('Another account already uses that phone number.', 'Akaunti nyingine tayari inatumia nambari hiyo.'));
                        $dup->close();
                        $dup = $conn->prepare('SELECT id FROM onboarding_records WHERE phone_identity=? AND (claimed_by_user_id IS NULL OR claimed_by_user_id<>?) LIMIT 1');
                        if (!$dup) throw new RuntimeException('Phone check unavailable');
                        $dup->bind_param('si', $phone, $targetId); $dup->execute();
                        if ($dup->get_result()->fetch_assoc()) throw new DomainException($tr('That phone number is reserved by a staff onboarding record.', 'Nambari hiyo imehifadhiwa na rekodi ya usajili wa wafanyakazi.'));
                        $dup->close();
                    }
                    if (in_array('email', $changed, true) && $email !== '') {
                        $dup = $conn->prepare('SELECT id FROM users WHERE id<>? AND email_identity=? LIMIT 1');
                        if (!$dup) throw new RuntimeException('Email check unavailable');
                        $dup->bind_param('is', $targetId, $email); $dup->execute();
                        if ($dup->get_result()->fetch_assoc()) throw new DomainException($tr('Another account already uses that email.', 'Akaunti nyingine tayari inatumia barua pepe hiyo.'));
                        $dup->close();
                    }
                    $emailValue = $email === '' ? null : $email;
                    $upd = $conn->prepare('UPDATE users SET full_name=?, phone=?, email=? WHERE id=?');
                    if (!$upd) throw new RuntimeException('Update unavailable');
                    $upd->bind_param('sssi', $name, $phone, $emailValue, $targetId);
                    if (!$upd->execute()) throw new RuntimeException('Update failed');
                    $upd->close();
                    vayuma_account_audit($conn, $staffId, $targetId, 'edit_details', 'Changed: ' . implode(', ', $changed));
                    $message = $tr('Account details saved.', 'Taarifa za akaunti zimehifadhiwa.');
                } elseif ($action === 'set_role') {
                    $role = is_string($_POST['role'] ?? null) ? strtolower(trim($_POST['role'])) : '';
                    if ($role !== '' && !in_array($role, $roles, true)) throw new DomainException($tr('Choose a valid category.', 'Chagua aina halali.'));
                    $old = strtolower(trim((string)$target['role']));
                    if ($old === $role) throw new DomainException($tr('The account already has that category.', 'Akaunti tayari ina aina hiyo.'));
                    $roleValue = $role === '' ? null : $role;
                    $upd = $conn->prepare('UPDATE users SET role=? WHERE id=?');
                    if (!$upd) throw new RuntimeException('Update unavailable');
                    $upd->bind_param('si', $roleValue, $targetId);
                    if (!$upd->execute()) throw new RuntimeException('Update failed');
                    $upd->close();
                    vayuma_account_audit($conn, $staffId, $targetId, 'set_role', ($old === '' ? 'none' : $old) . ' -> ' . ($role === '' ? 'none' : $role));
                    $message = $tr('Category changed. It applies the next time they sign in.', 'Aina imebadilishwa. Itatumika akiingia tena.');
                } elseif ($action === 'deactivate' || $action === 'reactivate') {
                    $hash = (string)$target['password'];
                    $disabled = vayuma_account_is_deactivated($hash);
                    if ($action === 'deactivate' && $disabled) throw new DomainException($tr('The account is already deactivated.', 'Akaunti tayari imezimwa.'));
                    if ($action === 'reactivate' && !$disabled) throw new DomainException($tr('The account is already active.', 'Akaunti tayari iko hai.'));
                    $newHash = $action === 'deactivate' ? vayuma_account_lock_hash($hash) : vayuma_account_unlock_hash($hash);
                    $upd = $conn->prepare('UPDATE users SET password=? WHERE id=? AND password=?');
                    if (!$upd) throw new RuntimeException('Update unavailable');
                    $upd->bind_param('sis', $newHash, $targetId, $hash);
                    if (!$upd->execute() || $upd->affected_rows !== 1) throw new RuntimeException('Status update failed');
                    $upd->close();
                    $reason = mb_substr(trim(is_string($_POST['reason'] ?? null) ? $_POST['reason'] : ''), 0, 255);
                    vayuma_account_set_flags($conn, $targetId, $staffId, ['deactivated_reason' => $action === 'deactivate' ? $reason : '']);
                    vayuma_account_audit($conn, $staffId, $targetId, $action, $reason);
                    $message = $action === 'deactivate'
                        ? $tr('Account deactivated. They are signed out and cannot sign in.', 'Akaunti imezimwa. Ametolewa na hawezi kuingia.')
                        : $tr('Account reactivated. Their existing password works again.', 'Akaunti imewashwa. Nenosiri lao la zamani linafanya kazi tena.');
                } elseif ($action === 'set_test') {
                    $value = ($_POST['is_test'] ?? '') === '1' ? 1 : 0;
                    vayuma_account_set_flags($conn, $targetId, $staffId, ['is_test' => $value]);
                    vayuma_account_audit($conn, $staffId, $targetId, 'set_test', $value ? 'Marked as test account' : 'Unmarked as test account');
                    $message = $value ? $tr('Marked as a test account.', 'Imewekwa kama akaunti ya majaribio.') : $tr('No longer marked as a test account.', 'Haijawekwa tena kama akaunti ya majaribio.');
                } elseif ($action === 'save_note') {
                    $note = mb_substr(trim(is_string($_POST['admin_note'] ?? null) ? $_POST['admin_note'] : ''), 0, 255);
                    vayuma_account_set_flags($conn, $targetId, $staffId, ['admin_note' => $note]);
                    vayuma_account_audit($conn, $staffId, $targetId, 'save_note', $note === '' ? 'Note cleared' : 'Note updated');
                    $message = $tr('Admin note saved.', 'Dokezo la msimamizi limehifadhiwa.');
                } elseif ($action === 'delete_account') {
                    $flag = $conn->prepare('SELECT is_test FROM user_account_flags WHERE user_id=? LIMIT 1');
                    if (!$flag) throw new RuntimeException('Flags unavailable');
                    $flag->bind_param('i', $targetId); $flag->execute();
                    $flagRow = $flag->get_result()->fetch_assoc(); $flag->close();
                    if ((int)($flagRow['is_test'] ?? 0) !== 1) throw new DomainException($tr('Only accounts marked as test accounts can be deleted. Deactivate real accounts instead.', 'Akaunti za majaribio pekee zinaweza kufutwa. Zima akaunti halisi badala yake.'));
                    if (trim(is_string($_POST['confirm'] ?? null) ? $_POST['confirm'] : '') !== 'DELETE') throw new DomainException($tr('Type DELETE to confirm.', 'Andika DELETE kuthibitisha.'));
                    $blockers = vayuma_account_delete_blockers($conn, $targetId);
                    if ($blockers) throw new DomainException($tr('This account has ', 'Akaunti hii ina ') . implode(', ', $blockers) . $tr('. Deactivate it instead.', '. Izime badala yake.'));
                    $deleteRecord = ($_POST['delete_record'] ?? '') === '1';
                    vayuma_account_audit($conn, $staffId, $targetId, 'delete_account', 'Deleted test account "' . mb_substr((string)$target['full_name'], 0, 120) . '"' . ($deleteRecord ? ' and its staff record' : ''));
                    vayuma_account_delete_user($conn, $targetId, $deleteRecord);
                    $message = $tr('Test account deleted permanently.', 'Akaunti ya majaribio imefutwa kabisa.');
                    $back = $self;
                }
                if (!$conn->commit()) throw new RuntimeException('Commit failed');
                $flash($message, $back);
            } catch (Throwable $e) { try { $conn->rollback(); } catch (Throwable $ignored) {} throw $e; }
        } catch (DomainException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('VAYUMA staff account action failed: ' . $e->getMessage());
            http_response_code(503);
            $error = $tr('That change could not be saved. Nothing was changed. Please try again.', 'Mabadiliko hayakuhifadhiwa. Hakuna kilichobadilika. Jaribu tena.');
        }
        if (!isset($_GET['user']) && $targetId > 0) $_GET['user'] = (string)$targetId;
    }
}

$disabledLike = "'" . VAYUMA_ACCOUNT_DISABLED_PREFIX . "%'";
$flagsJoin = $schemaReady ? ' LEFT JOIN user_account_flags f ON f.user_id=u.id' : '';
$flagsCols = $schemaReady ? 'f.is_test, f.admin_note, f.deactivated_reason' : 'NULL AS is_test, NULL AS admin_note, NULL AS deactivated_reason';
$kinds = [
    'all' => $tr('All', 'Zote'),
    'self' => $tr('Self-registered', 'Walijisajili'),
    'enrolled' => $tr('Staff-enrolled', 'Walisajiliwa na wafanyakazi'),
    'test' => $tr('Test', 'Majaribio'),
    'deactivated' => $tr('Deactivated', 'Zimezimwa'),
    'setup' => $tr('Setup unfinished', 'Hawajakamilisha'),
    'staff' => $tr('Staff', 'Wafanyakazi'),
];
if (!$schemaReady) unset($kinds['test']);

$detailId = ctype_digit((string)($_GET['user'] ?? '')) ? (int)$_GET['user'] : 0;
$detail = null; $detailRecord = null; $detailNationalId = ''; $detailNationalIdUnavailable = false; $detailAudit = []; $detailFarms = null; $detailBlockers = []; $detailStaffRecords = 0;
$rows = []; $more = false; $counts = null; $listError = false;
$kind = is_string($_GET['kind'] ?? null) && isset($kinds[$_GET['kind']]) ? $_GET['kind'] : 'all';
$roleFilter = is_string($_GET['role'] ?? null) && ($_GET['role'] === 'none' || in_array($_GET['role'], $roles, true)) ? $_GET['role'] : '';
$pageText = (string)($_GET['page'] ?? '1');
$page = $searchQuery !== '' ? $searchPage : (ctype_digit($pageText) ? max(1, min((int)$pageText, 100000)) : 1);

try {
    if ($detailId > 0) {
        $stmt = $conn->prepare("SELECT u.id, u.full_name, u.phone, u.email, u.role, u.created_at, (u.password LIKE $disabledLike) AS is_deactivated, $flagsCols FROM users u$flagsJoin WHERE u.id=? LIMIT 1");
        if (!$stmt) throw new RuntimeException('Account unavailable');
        $stmt->bind_param('i', $detailId); $stmt->execute();
        $detail = $stmt->get_result()->fetch_assoc() ?: null; $stmt->close();
        if ($detail) {
            $hasNationalIdColumn = vayuma_schema_has_column($conn, 'onboarding_records', 'farmer_id_ciphertext');
            $nationalIdColumn = vayuma_schema_select($conn, 'onboarding_records', 'r', 'farmer_id_ciphertext', 'NULL');
            $stmt = $conn->prepare("SELECT r.id, r.county, r.stakeholder_role, r.created_at, r.claimed_at, $nationalIdColumn, s.full_name AS staff_name FROM onboarding_records r LEFT JOIN users s ON s.id=r.onboarded_by_user_id WHERE r.claimed_by_user_id=? LIMIT 1");
            if ($stmt) { $stmt->bind_param('i', $detailId); $stmt->execute(); $detailRecord = $stmt->get_result()->fetch_assoc() ?: null; $stmt->close(); }
            if ($detailRecord && ($detailRecord['stakeholder_role'] ?? '') === 'farmer' && !$hasNationalIdColumn) $detailNationalIdUnavailable = true;
            elseif (!empty($detailRecord['farmer_id_ciphertext'])) {
                try { $detailNationalId = vayuma_farmer_id_decrypt($detailRecord['farmer_id_ciphertext']); }
                catch (Throwable $e) { $detailNationalIdUnavailable = true; error_log('VAYUMA staff account ID unavailable.'); }
            }
            $detailFarms = vayuma_account_count($conn, 'SELECT COUNT(*) FROM farms WHERE user_id=?', $detailId);
            $detailStaffRecords = vayuma_account_count($conn, 'SELECT COUNT(*) FROM onboarding_records WHERE onboarded_by_user_id=?', $detailId);
            if ($schemaReady) {
                $stmt = $conn->prepare('SELECT a.action, a.detail, a.created_at, s.full_name AS actor FROM account_admin_audit a LEFT JOIN users s ON s.id=a.actor_user_id WHERE a.target_user_id=? ORDER BY a.id DESC LIMIT 20');
                if ($stmt) { $stmt->bind_param('i', $detailId); $stmt->execute(); $res = $stmt->get_result(); while ($a = $res->fetch_assoc()) $detailAudit[] = $a; $stmt->close(); }
            }
            if ($isAdmin && (int)($detail['is_test'] ?? 0) === 1) $detailBlockers = vayuma_account_delete_blockers($conn, $detailId);
        }
    } else {
        $where = []; $types = ''; $params = [];
        if ($kind === 'self') $where[] = 'r.id IS NULL';
        elseif ($kind === 'enrolled') $where[] = 'r.id IS NOT NULL';
        elseif ($kind === 'test') $where[] = 'f.is_test=1';
        elseif ($kind === 'deactivated') $where[] = "u.password LIKE $disabledLike";
        elseif ($kind === 'setup') $where[] = "(u.role IS NULL OR TRIM(u.role)='')";
        elseif ($kind === 'staff') $where[] = 'EXISTS (SELECT 1 FROM onboarding_records r2 WHERE r2.onboarded_by_user_id=u.id)';
        if ($roleFilter === 'none') $where[] = "(u.role IS NULL OR TRIM(u.role)='')";
        elseif ($roleFilter !== '') { $where[] = 'LOWER(TRIM(u.role))=?'; $types .= 's'; $params[] = $roleFilter; }
        if ($searchQuery !== '') {
            $like = '%' . addcslashes(strtolower($searchQuery), '%_\\') . '%';
            $phoneKey = vayuma_onboarding_phone($searchQuery);
            $phoneLike = $phoneKey !== null ? '%' . $phoneKey . '%' : $like;
            $where[] = '(LOWER(u.full_name) LIKE ? OR LOWER(u.email) LIKE ? OR u.phone LIKE ? OR u.phone_identity LIKE ?)';
            $types .= 'ssss'; array_push($params, $like, $like, $like, $phoneLike);
        }
        $sql = "SELECT u.id, u.full_name, u.phone, u.email, u.role, u.created_at, (u.password LIKE $disabledLike) AS is_deactivated, $flagsCols, r.id AS record_id, s.full_name AS enrolled_by, (SELECT COUNT(*) FROM onboarding_records r2 WHERE r2.onboarded_by_user_id=u.id) AS staff_records FROM users u LEFT JOIN onboarding_records r ON r.claimed_by_user_id=u.id LEFT JOIN users s ON s.id=r.onboarded_by_user_id$flagsJoin";
        if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
        $sql .= ' ORDER BY u.id DESC LIMIT 51 OFFSET ?';
        $types .= 'i'; $params[] = ($page - 1) * 50;
        $stmt = $conn->prepare($sql);
        if (!$stmt) throw new RuntimeException('Accounts unavailable');
        $stmt->bind_param($types, ...$params);
        if (!$stmt->execute()) throw new RuntimeException('Accounts unavailable');
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) $rows[] = $row;
        $stmt->close();
        $more = count($rows) > 50; if ($more) array_pop($rows);

        $testSum = $schemaReady ? ', SUM(CASE WHEN f.is_test=1 THEN 1 ELSE 0 END) AS test' : ', NULL AS test';
        $res = $conn->query("SELECT COUNT(*) AS total, SUM(CASE WHEN r.id IS NULL THEN 1 ELSE 0 END) AS self, SUM(CASE WHEN r.id IS NOT NULL THEN 1 ELSE 0 END) AS enrolled, SUM(CASE WHEN u.password LIKE $disabledLike THEN 1 ELSE 0 END) AS deactivated, SUM(CASE WHEN u.role IS NULL OR TRIM(u.role)='' THEN 1 ELSE 0 END) AS setup$testSum FROM users u LEFT JOIN onboarding_records r ON r.claimed_by_user_id=u.id$flagsJoin");
        if ($res) $counts = $res->fetch_assoc() ?: null;
    }
} catch (Throwable $e) {
    error_log('VAYUMA staff accounts list unavailable: ' . $e->getMessage());
    $listError = true;
    if (!$error) { http_response_code(503); $error = $tr('Accounts are temporarily unavailable.', 'Akaunti hazipatikani kwa sasa.'); }
}

$query = static function (array $over) use ($kind, $roleFilter): string {
    $q = array_filter(array_merge(['kind' => $kind === 'all' ? '' : $kind, 'role' => $roleFilter], $over), static fn($v) => $v !== '' && $v !== null);
    return 'staff_accounts.php' . ($q ? '?' . http_build_query($q) : '');
};
$actionLabels = [
    'edit_details' => $tr('Edited details', 'Alihariri taarifa'), 'set_role' => $tr('Changed category', 'Alibadilisha aina'),
    'deactivate' => $tr('Deactivated', 'Alizima'), 'reactivate' => $tr('Reactivated', 'Aliwasha'),
    'set_test' => $tr('Test flag', 'Alama ya majaribio'), 'save_note' => $tr('Admin note', 'Dokezo'),
    'admin_unlock' => $tr('Unlocked admin tools', 'Alifungua zana'), 'delete_account' => $tr('Deleted', 'Alifuta'),
];
$badges = static function (array $row) use ($tr, $h): string {
    $out = [];
    if ((int)($row['is_deactivated'] ?? 0) === 1) $out[] = ['danger', $tr('Deactivated', 'Imezimwa')];
    if ((int)($row['is_test'] ?? 0) === 1) $out[] = ['test', $tr('Test', 'Majaribio')];
    if (array_key_exists('record_id', $row)) $out[] = $row['record_id'] !== null ? ['enrolled', $tr('Staff-enrolled', 'Imesajiliwa na wafanyakazi')] : ['self', $tr('Self-registered', 'Amejisajili')];
    if ((int)($row['staff_records'] ?? 0) > 0) $out[] = ['staff', $tr('Staff', 'Mfanyakazi')];
    if (trim((string)($row['role'] ?? '')) === '') $out[] = ['warn', $tr('Setup unfinished', 'Hajakamilisha')];
    if ((int)($row['is_test'] ?? 0) !== 1 && vayuma_account_looks_like_test($row)) $out[] = ['hint', $tr('Looks like a test', 'Inaonekana ya majaribio')];
    return implode('', array_map(static fn($b) => '<span class="vy-acc-badge vy-acc-badge--' . $b[0] . '">' . $h($b[1]) . '</span>', $out));
};
?><!doctype html><html lang="<?= $h($current_language) ?>"><head><?php require __DIR__ . '/includes/pwa.php'; ?><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content"><title><?= $h($tr('Accounts', 'Akaunti')) ?> | VAYUMA TRIX</title><link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium"><link rel="stylesheet" href="frontend/css/onboarding.css?v=19"><link rel="stylesheet" href="frontend/css/staff-accounts.css?v=2"></head><body>
<?php vayuma_language_selector(); ?>
<main class="onboard vy-acc"><?php $workspaceBackMenu = false; require __DIR__ . '/includes/workspace_back.php'; ?>
<header class="onboard-header onboard-header--workspace"><div><span class="onboard-eyebrow">VAYUMA TRIX · STAFF ACCESS</span><h1><?= $h($tr('Accounts', 'Akaunti')) ?></h1><p><?= $h($tr('Every registered account and how it came in.', 'Kila akaunti iliyosajiliwa na jinsi ilivyoingia.')) ?></p></div></header>
<nav class="vy-acc-crumbs" aria-label="<?= $h($tr('Staff Access', 'Ufikiaji wa wafanyakazi')) ?>"><a href="onboarding.php"><?= $h($tr('Onboarding workspace', 'Eneo la usajili')) ?></a><span aria-hidden="true">›</span><a href="staff_accounts.php" <?= $detailId ? '' : 'aria-current="page"' ?>><?= $h($tr('Accounts', 'Akaunti')) ?></a><?php if ($detail): ?><span aria-hidden="true">›</span><span aria-current="page"><?= $h($detail['full_name']) ?></span><?php endif; ?></nav>
<?php if ($notice): ?><p class="onboard-notice" role="status"><?= $h($notice) ?></p><?php endif; ?>
<?php if ($error): ?><p class="onboard-error" role="alert"><?= $h($error) ?></p><?php endif; ?>

<section class="onboard-card vy-acc-admin" aria-labelledby="acc-admin-title">
<?php if ($isAdmin): ?>
  <div class="vy-acc-admin-row"><div><h2 id="acc-admin-title"><span class="vy-acc-dot vy-acc-dot--on" aria-hidden="true"></span><?= $h($tr('Admin tools unlocked', 'Zana za msimamizi zimefunguliwa')) ?></h2><p><?= $h($tr('Changes are recorded in the audit log with your name. Locks after 30 minutes without activity.', 'Mabadiliko yanaandikwa kwenye kumbukumbu kwa jina lako. Hufungwa baada ya dakika 30 bila shughuli.')) ?></p></div><form method="post"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="admin_lock"><button type="submit" class="vy-acc-btn vy-acc-btn--ghost"><?= $h($tr('Lock admin tools', 'Funga zana')) ?></button></form></div>
<?php elseif ($keyState === 'missing'): ?>
  <h2 id="acc-admin-title"><?= $h($tr('Read-only view', 'Mwonekano wa kusoma tu')) ?></h2><p><?= $h($tr('Account management is off. To turn it on, add VAYUMA_STAFF_ADMIN_KEY (different from the staff passphrase) in Render → Environment, then redeploy.', 'Usimamizi wa akaunti umezimwa. Ili kuuwasha, ongeza VAYUMA_STAFF_ADMIN_KEY (tofauti na nenosiri la wafanyakazi) kwenye Render → Environment, kisha usambaze upya.')) ?></p>
<?php elseif ($keyState === 'same'): ?>
  <h2 id="acc-admin-title"><?= $h($tr('Admin passphrase needs changing', 'Nenosiri la msimamizi linahitaji kubadilishwa')) ?></h2><p class="onboard-error"><?= $h($tr('VAYUMA_STAFF_ADMIN_KEY is the same as the staff passphrase, so admin tools stay off. Set a different value in Render.', 'VAYUMA_STAFF_ADMIN_KEY ni sawa na nenosiri la wafanyakazi, kwa hivyo zana zimezimwa. Weka thamani tofauti kwenye Render.')) ?></p>
<?php elseif (!$schemaReady): ?>
  <h2 id="acc-admin-title"><?= $h($tr('One setup step left', 'Hatua moja imebaki')) ?></h2><p><?= $h($tr('Run database/migrations/2026_12_staff_account_admin.sql to enable admin tools and the audit log.', 'Endesha database/migrations/2026_12_staff_account_admin.sql kuwasha zana na kumbukumbu.')) ?></p>
<?php else: ?>
  <h2 id="acc-admin-title"><?= $h($tr('Unlock admin tools', 'Fungua zana za msimamizi')) ?></h2><p><?= $h($tr('Editing, deactivating or deleting accounts needs the separate admin passphrase.', 'Kuhariri, kuzima au kufuta akaunti kunahitaji nenosiri tofauti la msimamizi.')) ?></p>
  <form method="post" class="vy-acc-unlock"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="admin_unlock"><label for="admin-passphrase"><?= $h($tr('Admin passphrase', 'Nenosiri la msimamizi')) ?></label><div class="vy-acc-inline"><input id="admin-passphrase" name="admin_passphrase" type="password" autocomplete="off" maxlength="256" required><button type="submit" class="vy-acc-btn"><?= $h($tr('Unlock', 'Fungua')) ?></button></div></form>
<?php endif; ?>
</section>

<?php if ($isAdmin): ?>
<!-- 2026-12-13 (user: "I had an Admin Portal inside Staff Access ... where I
     wanted those admin privileges added inside"): once the admin passphrase
     unlocks, every admin feature is reachable from THIS page — big touch
     targets, one tap each. The admin pages accept the same unlock. -->
<section class="onboard-card" id="admin-portal" aria-labelledby="admin-portal-title">
  <h2 id="admin-portal-title"><?= $h($tr('Admin Portal', 'Lango la Msimamizi')) ?></h2>
  <p><?= $h($tr('Full administration, unlocked with your passphrase. These open the admin consoles directly.', 'Usimamizi kamili, umefunguliwa kwa nenosiri lako. Hivi hufungua mipangilio ya msimamizi moja kwa moja.')) ?></p>
  <!-- 2026-12-13 (user: "redefine my Admin controlls ... im really missing
       out on a lot considering things like Market control and Community"):
       the portal is a real console — overview, inline market control and
       community control with live diagnostics, then the deep links. -->
  <?php
  require_once __DIR__ . '/includes/admin_console.php';
  $acStats = ['users' => 0, 'farmers' => 0, 'buyers' => 0, 'listings_active' => 0, 'listings_removed' => 0, 'orders' => 0, 'posts' => 0, 'posts_published' => 0, 'posts_pending' => 0, 'circles' => 0];
  $acListings = []; $acCommunity = ['total' => 0, 'published' => 0, 'pending' => 0, 'hidden' => 0, 'circles' => 0]; $acPending = [];
  try {
      $acStats = vayuma_ac_overview($conn);
      $acListings = vayuma_ac_listings($conn, 8);
      $acCommunity = vayuma_ac_community_stats($conn);
      $acPending = vayuma_ac_pending_posts($conn, 6);
  } catch (Throwable $acLoadError) {
      error_log('VAYUMA admin console overview unavailable.');
  }
  $acProbe = $_SESSION['ac_probe'] ?? null;
  unset($_SESSION['ac_probe']);
  $acE = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
  ?>
  <div class="vy-acc-stats" aria-label="<?= $h($tr('Platform totals', 'Jumla ya jukwaa')) ?>" style="display:flex;flex-wrap:wrap;gap:8px;margin-top:10px">
    <span class="vy-acc-id"><?= (int)$acStats['farmers'] ?> <?= $h($tr('farmers', 'wakulima')) ?></span>
    <span class="vy-acc-id"><?= (int)$acStats['buyers'] ?> <?= $h($tr('buyers', 'wanunuzi')) ?></span>
    <span class="vy-acc-id"><?= (int)$acStats['listings_active'] ?> <?= $h($tr('live listings', 'matangazo hai')) ?></span>
    <span class="vy-acc-id"><?= (int)$acStats['orders'] ?> <?= $h($tr('orders', 'maagizo')) ?></span>
    <span class="vy-acc-id"><?= (int)$acStats['posts_published'] ?> <?= $h($tr('posts', 'machapisho')) ?></span>
    <span class="vy-acc-id"><?= (int)$acStats['posts_pending'] ?> <?= $h($tr('pending review', 'yanayosubiri')) ?></span>
  </div>

  <h3 style="margin-top:14px"><?= $h($tr('Market control', 'Udhibiti wa soko')) ?></h3>
  <div style="overflow-x:auto">
    <table style="width:100%;border-collapse:collapse;font-size:13px;min-width:560px">
      <thead><tr style="text-align:left;border-bottom:1px solid #DCE8DD">
        <th style="padding:6px"><?= $h($tr('Listing', 'Bidhaa')) ?></th>
        <th style="padding:6px"><?= $h($tr('Qty', 'Idadi')) ?></th>
        <th style="padding:6px"><?= $h($tr('Price', 'Bei')) ?></th>
        <th style="padding:6px"><?= $h($tr('Status', 'Hali')) ?></th>
        <th style="padding:6px"><?= $h($tr('Actions', 'Vitendo')) ?></th>
      </tr></thead>
      <tbody>
      <?php foreach ($acListings as $acL): ?>
        <tr style="border-bottom:1px solid #EDF3EE">
          <td style="padding:6px"><?= $acE($acL['produce_name']) ?><br><small><?= $acE($acL['location']) ?></small></td>
          <td style="padding:6px"><?= $acE($acL['quantity']) ?> <?= $acE($acL['unit']) ?></td>
          <td style="padding:6px">KES <?= $acE($acL['price_per_unit']) ?></td>
          <td style="padding:6px"><?= $acE($acL['status']) ?></td>
          <td style="padding:6px;white-space:nowrap">
            <form method="post" style="display:inline"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="ac_listing_state"><input type="hidden" name="listing_id" value="<?= (int)$acL['id'] ?>"><input type="hidden" name="listing_status" value="removed"><button type="submit" class="vy-acc-btn vy-acc-btn--ghost"><?= $h($tr('Remove', 'Ondoa')) ?></button></form>
            <form method="post" style="display:inline"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="ac_listing_state"><input type="hidden" name="listing_id" value="<?= (int)$acL['id'] ?>"><input type="hidden" name="listing_status" value="available"><button type="submit" class="vy-acc-btn vy-acc-btn--ghost"><?= $h($tr('Restore', 'Rudisha')) ?></button></form>
            <form method="post" style="display:inline"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="ac_listing_state"><input type="hidden" name="listing_id" value="<?= (int)$acL['id'] ?>"><input type="hidden" name="listing_status" value="sold"><button type="submit" class="vy-acc-btn vy-acc-btn--ghost"><?= $h($tr('Sold', 'Imeuzwa')) ?></button></form>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$acListings): ?><tr><td colspan="5" style="padding:8px"><?= $h($tr('No listings yet.', 'Hakuna matangazo bado.')) ?></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
  <div class="vy-acc-admin-grid" style="display:flex;flex-wrap:wrap;gap:8px;margin-top:8px">
    <a class="vy-acc-btn vy-acc-btn--ghost" href="marketplace_orders.php"><?= $h($tr('Orders', 'Maagizo')) ?></a>
    <a class="vy-acc-btn vy-acc-btn--ghost" href="rfq.php"><?= $h($tr('RFQs', 'Maombi ya bei')) ?></a>
    <a class="vy-acc-btn vy-acc-btn--ghost" href="community_inbox.php"><?= $h($tr('Buyer inquiries', 'Maswali ya wanunuzi')) ?></a>
    <a class="vy-acc-btn vy-acc-btn--ghost" href="admin_categories.php"><?= $h($tr('Categories', 'Makundi')) ?></a>
    <a class="vy-acc-btn vy-acc-btn--ghost" href="admin_marketplace.php"><?= $h($tr('Bulletins', 'Matangazo')) ?></a>
  </div>

  <h3 style="margin-top:14px"><?= $h($tr('Community control', 'Udhibiti wa jamii')) ?></h3>
  <p style="margin:4px 0"><?= (int)$acCommunity['total'] ?> <?= $h($tr('posts in the database', 'machapisho kwenye hifadhidata')) ?> — <?= (int)$acCommunity['published'] ?> <?= $h($tr('published', 'yaliyochapishwa')) ?>, <?= (int)$acCommunity['pending'] ?> <?= $h($tr('pending', 'yanayosubiri')) ?>, <?= (int)$acCommunity['circles'] ?> <?= $h($tr('circles', 'vikundi')) ?>.</p>
  <div class="vy-acc-admin-grid" style="display:flex;flex-wrap:wrap;gap:8px;margin-top:8px;align-items:center">
    <form method="post" id="acImportForm" style="flex:1 1 260px;min-width:0"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="ac_community_import"><button type="submit" class="vy-acc-btn" id="acImportBtn"><?= $h($tr('Import community corpus (52,817 posts)', 'Ingiza corpus ya jamii (machapisho 52,817)')) ?></button><p id="acImportStatus" role="status" aria-live="polite" style="margin:6px 0 0;font-size:12px;opacity:.85"></p></form>
    <a class="vy-acc-btn vy-acc-btn--ghost" href="community.php"><?= $h($tr('Open Community', 'Fungua Jamii')) ?></a>
    <a class="vy-acc-btn vy-acc-btn--ghost" href="community_inbox.php"><?= $h($tr('Community inbox', 'Kisanduku cha jamii')) ?></a>
    <form method="post" style="flex:0 0 auto"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="ac_feed_probe"><button type="submit" class="vy-acc-btn"><?= $h($tr('Check the feed', 'Angalia mtiririko')) ?></button></form>
  </div>
  <script>
    (function () {
      var f = document.getElementById('acImportForm');
      if (!f || !window.fetch) return;
      f.addEventListener('submit', function (ev) {
        ev.preventDefault();
        var btn = document.getElementById('acImportBtn');
        var st = document.getElementById('acImportStatus');
        btn.disabled = true;
        var step = function () {
          var fd = new FormData(f);
          fd.append('ac_import_json', '1');
          fetch(f.getAttribute('action') || location.href, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (j) {
              var d = (j && j.data) || {};
              if (!j || !j.ok) { st.textContent = (j && j.error) || 'Import failed.'; btn.disabled = false; return; }
              if (d.error) { st.textContent = d.error + ' — ' + (d.have || 0) + ' posts so far.'; btn.disabled = false; return; }
              st.textContent = 'Importing the community corpus… ' + (d.have || 0) + ' posts in the database (' + (d.scanned || 0) + ' rows read). Keep this page open.';
              if (d.done) { st.textContent = 'Community corpus complete — ' + (d.have || 0) + ' posts. The community feed is live.'; btn.disabled = false; return; }
              setTimeout(step, 300);
            })
            .catch(function () { st.textContent = 'Network error — press the button to continue from where it stopped.'; btn.disabled = false; });
        };
        st.textContent = 'Starting import…';
        step();
      });
    })();
  </script>
  <?php if (is_array($acProbe)): ?>
  <p style="margin:8px 0;padding:8px 10px;border:1px solid <?= $acProbe['rows'] > 0 ? '#B7E4C7' : '#F5C2C2' ?>;border-radius:10px;font-size:13px">
    <strong><?= $h($tr('Feed check', 'Ukaguzi wa mtiririko')) ?></strong> (<?= $acE($acProbe['at']) ?>):
    <?= $acProbe['rows'] > 0 ? $h($tr('OK — the feed returned', 'Sawa — mtiririko umerudisha')) . ' ' . (int)$acProbe['rows'] . ' ' . $h($tr('posts.', 'machapisho.')) : $h($tr('the feed returned no posts.', 'mtiririko haurudishi machapisho.')) ?>
    <?php if (($acProbe['error'] ?? '') !== ''): ?><br><?= $acE($acProbe['error']) ?><?php endif; ?>
    <?php if (!empty($acProbe['facts'])): ?>
      <br><small style="opacity:.85"><?php foreach ($acProbe['facts'] as $acFk => $acFv): ?><?= $acE($acFk) ?>: <strong><?= (int)$acFv ?></strong> &nbsp;<?php endforeach; ?></small>
    <?php endif; ?>
  </p>
  <?php endif; ?>
  <?php if ($acPending): ?>
  <div style="overflow-x:auto;margin-top:8px">
    <table style="width:100%;border-collapse:collapse;font-size:13px;min-width:520px">
      <thead><tr style="text-align:left;border-bottom:1px solid #DCE8DD">
        <th style="padding:6px"><?= $h($tr('Pending post', 'Chapisho linalosubiri')) ?></th>
        <th style="padding:6px"><?= $h($tr('Type', 'Aina')) ?></th>
        <th style="padding:6px"><?= $h($tr('Actions', 'Vitendo')) ?></th>
      </tr></thead>
      <tbody>
      <?php foreach ($acPending as $acP): ?>
        <tr style="border-bottom:1px solid #EDF3EE">
          <td style="padding:6px"><?= $acE(mb_substr((string)$acP['title'], 0, 70)) ?></td>
          <td style="padding:6px"><?= $acE($acP['post_type']) ?> · <?= $acE($acP['circle_slug']) ?></td>
          <td style="padding:6px;white-space:nowrap">
            <form method="post" style="display:inline"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="ac_post_moderate"><input type="hidden" name="post_id" value="<?= (int)$acP['id'] ?>"><input type="hidden" name="mod_action" value="publish"><button type="submit" class="vy-acc-btn vy-acc-btn--ghost"><?= $h($tr('Publish', 'Chapisha')) ?></button></form>
            <form method="post" style="display:inline"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="ac_post_moderate"><input type="hidden" name="post_id" value="<?= (int)$acP['id'] ?>"><input type="hidden" name="mod_action" value="reject"><button type="submit" class="vy-acc-btn vy-acc-btn--ghost"><?= $h($tr('Reject', 'Kataa')) ?></button></form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>

  <h3 style="margin-top:14px"><?= $h($tr('All admin consoles', 'Konsoli zote za msimamizi')) ?></h3>
  <div class="vy-acc-admin-grid" style="display:flex;flex-wrap:wrap;gap:8px;margin-top:10px;">
    <a class="vy-acc-btn" href="admin_dashboard.php"><?= $h($tr('Admin dashboard', 'Dashibodi ya msimamizi')) ?></a>
    <a class="vy-acc-btn" href="admin_verification.php"><?= $h($tr('Verification centre', 'Kituo cha uthibitisho')) ?></a>
    <a class="vy-acc-btn" href="admin.php"><?= $h($tr('Payments & bank transfers', 'Malipo na uhamishaji')) ?></a>
    <a class="vy-acc-btn" href="admin_subscriptions.php"><?= $h($tr('Subscriptions & pricing', 'Vipindi na bei')) ?></a>
    <a class="vy-acc-btn" href="admin_marketplace.php"><?= $h($tr('Marketplace console', 'Konsoli ya soko')) ?></a>
    <a class="vy-acc-btn" href="admin_categories.php"><?= $h($tr('Categories', 'Makundi')) ?></a>
    <a class="vy-acc-btn" href="admin_ai_dashboard.php"><?= $h($tr('AI dashboard', 'Dashibodi ya AI')) ?></a>
    <a class="vy-acc-btn" href="admin_agro_knowledge.php"><?= $h($tr('Knowledge base', 'Maktaba ya maarifa')) ?></a>
    <a class="vy-acc-btn" href="admin_agro_rules.php"><?= $h($tr('Scheduling rules', 'Sheria za ratiba')) ?></a>
    <a class="vy-acc-btn" href="admin_setup.php" style="background:#176b3a;border-color:#176b3a;color:#fff"><?= $h($tr('Database Setup & community import', 'Usanidi wa hifadhidata na uingizaji wa machapisho')) ?></a>
  </div>
</section>
<?php endif; ?>

<?php if ($detailId > 0): ?>
<?php if (!$detail && !$listError): ?>
<section class="onboard-card"><p><?= $h($tr('That account was not found. It may have been deleted.', 'Akaunti hiyo haikupatikana. Huenda imefutwa.')) ?></p><p><a href="staff_accounts.php"><?= $h($tr('Back to all accounts', 'Rudi kwa akaunti zote')) ?></a></p></section>
<?php elseif ($detail): $isSelfDetail = (int)$detail['id'] === $staffId; $isTest = (int)($detail['is_test'] ?? 0) === 1; $isOff = (int)$detail['is_deactivated'] === 1; $protected = vayuma_account_is_site_admin((int)$detail['id']); ?>
<section class="onboard-card vy-acc-profile">
  <div class="vy-acc-profile-head"><div><h2><?= $h($detail['full_name']) ?><?= $isSelfDetail ? ' <small>(' . $h($tr('you', 'wewe')) . ')</small>' : '' ?></h2><div class="vy-acc-badges"><?= $badges($detail + ['record_id' => $detailRecord ? $detailRecord['id'] : null, 'staff_records' => $detailStaffRecords]) ?></div></div><span class="vy-acc-id">#<?= (int)$detail['id'] ?></span></div>
  <dl class="vy-acc-facts">
    <div><dt><?= $h($tr('Phone', 'Simu')) ?></dt><dd><?= $h($detail['phone']) ?></dd></div>
    <?php if ($detailRecord && ($detailRecord['stakeholder_role'] ?? '') === 'farmer'): ?><div><dt><?= $h($tr('National ID', 'Nambari ya kitambulisho')) ?></dt><dd><?php if ($detailNationalId !== ''): ?><span class="onboard-id" data-id="<?= $h($detailNationalId) ?>" data-mask="••••<?= $h(substr($detailNationalId, -4)) ?>">••••<?= $h(substr($detailNationalId, -4)) ?></span><button type="button" class="onboard-id-toggle" aria-pressed="false" data-show="<?= $h($tr('Show ID', 'Onyesha kitambulisho')) ?>" data-hide="<?= $h($tr('Hide ID', 'Ficha kitambulisho')) ?>" hidden><?= $h($tr('Show ID', 'Onyesha kitambulisho')) ?></button><?php else: ?><?= $h($detailNationalIdUnavailable ? $tr('Unavailable', 'Haipatikani') : '—') ?><?php endif; ?></dd></div><?php endif; ?>
    <div><dt><?= $h($tr('Email', 'Barua pepe')) ?></dt><dd><?= $h($detail['email'] ?: '—') ?></dd></div>
    <div><dt><?= $h($tr('Category', 'Aina')) ?></dt><dd><?= $h(vayuma_account_role_label($detail['role'], $sw)) ?></dd></div>
    <div><dt><?= $h($tr('Registered', 'Alisajiliwa')) ?></dt><dd><?= $h($detail['created_at']) ?></dd></div>
    <div><dt><?= $h($tr('How they joined', 'Jinsi alivyojiunga')) ?></dt><dd><?= $detailRecord ? $h($tr('Enrolled by ', 'Alisajiliwa na ') . ($detailRecord['staff_name'] ?: $tr('a staff member', 'mfanyakazi')) . ' · ' . $detailRecord['created_at'] . ($detailRecord['county'] ? ' · ' . $detailRecord['county'] : '')) : $h($tr('Self-registered', 'Alijisajili mwenyewe')) ?></dd></div>
    <div><dt><?= $h($tr('Farms', 'Mashamba')) ?></dt><dd><?= $detailFarms === null ? '—' : (int)$detailFarms ?></dd></div>
    <?php if ($detailStaffRecords > 0): ?><div><dt><?= $h($tr('Staff records created', 'Rekodi alizounda')) ?></dt><dd><?= (int)$detailStaffRecords ?></dd></div><?php endif; ?>
    <?php if ($isOff && !empty($detail['deactivated_reason'])): ?><div><dt><?= $h($tr('Deactivation reason', 'Sababu ya kuzima')) ?></dt><dd><?= $h($detail['deactivated_reason']) ?></dd></div><?php endif; ?>
    <?php if (!empty($detail['admin_note'])): ?><div class="vy-acc-wide"><dt><?= $h($tr('Admin note', 'Dokezo la msimamizi')) ?></dt><dd><?= $h($detail['admin_note']) ?></dd></div><?php endif; ?>
  </dl>
</section>

<?php if ($isAdmin): ?>
<section class="onboard-card vy-acc-actions" aria-label="<?= $h($tr('Admin actions', 'Vitendo vya msimamizi')) ?>">
  <details class="vy-acc-panel" open><summary><?= $h($tr('Edit details', 'Hariri taarifa')) ?></summary>
    <form method="post" class="vy-acc-form"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="edit_details"><input type="hidden" name="user_id" value="<?= (int)$detail['id'] ?>">
      <label><?= $h($tr('Full name', 'Jina kamili')) ?><input name="full_name" maxlength="150" required value="<?= $h($detail['full_name']) ?>"></label>
      <label><?= $h($tr('Phone number', 'Nambari ya simu')) ?><input name="phone" type="tel" required value="<?= $h($detail['phone']) ?>"></label>
      <label><?= $h($tr('Email (optional)', 'Barua pepe (si lazima)')) ?><input name="email" type="email" maxlength="190" value="<?= $h($detail['email'] ?? '') ?>"></label>
      <p class="vy-acc-help"><?= $h($tr('They sign in with this phone or email, and password resets go to the email.', 'Huingia kwa simu au barua pepe hii; kubadilisha nenosiri hutumwa kwa barua pepe.')) ?></p>
      <button type="submit" class="vy-acc-btn"><?= $h($tr('Save details', 'Hifadhi taarifa')) ?></button>
    </form>
  </details>
  <?php if (!$isSelfDetail): ?>
  <details class="vy-acc-panel"><summary><?= $h($tr('Change category', 'Badilisha aina')) ?></summary>
    <form method="post" class="vy-acc-form"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="set_role"><input type="hidden" name="user_id" value="<?= (int)$detail['id'] ?>">
      <label><?= $h($tr('Stakeholder category', 'Aina ya mdau')) ?><select name="role"><option value="" <?= trim((string)$detail['role']) === '' ? 'selected' : '' ?>><?= $h($tr('No category: they choose again at next sign-in', 'Hakuna aina: atachagua tena akiingia')) ?></option><?php foreach ($roles as $role): ?><option value="<?= $h($role) ?>" <?= strtolower(trim((string)$detail['role'])) === $role ? 'selected' : '' ?>><?= $h(vayuma_account_role_label($role)) ?></option><?php endforeach; ?></select></label>
      <p class="vy-acc-help"><?= $h($tr('Their saved profile data is kept. A new category may ask them to complete that category’s profile.', 'Taarifa zao zinabaki. Aina mpya inaweza kuwaomba kukamilisha wasifu wa aina hiyo.')) ?></p>
      <button type="submit" class="vy-acc-btn"><?= $h($tr('Change category', 'Badilisha aina')) ?></button>
    </form>
  </details>
  <details class="vy-acc-panel"><summary><?= $h($tr('Test account', 'Akaunti ya majaribio')) ?></summary>
    <form method="post" class="vy-acc-form"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="set_test"><input type="hidden" name="user_id" value="<?= (int)$detail['id'] ?>"><input type="hidden" name="is_test" value="<?= $isTest ? '0' : '1' ?>">
      <p class="vy-acc-help"><?= $h($isTest ? $tr('This account is marked as a test account. It can be deleted below.', 'Akaunti hii imewekwa kama ya majaribio. Inaweza kufutwa hapa chini.') : $tr('Mark accounts created for trying the app so they can be filtered out and deleted.', 'Weka alama kwa akaunti zilizoundwa kujaribu programu ili zichujwe na kufutwa.')) ?></p>
      <button type="submit" class="vy-acc-btn vy-acc-btn--ghost"><?= $h($isTest ? $tr('Unmark as test', 'Ondoa alama ya majaribio') : $tr('Mark as test account', 'Weka kama ya majaribio')) ?></button>
    </form>
  </details>
  <?php endif; ?>
  <details class="vy-acc-panel"><summary><?= $h($tr('Admin note', 'Dokezo la msimamizi')) ?></summary>
    <form method="post" class="vy-acc-form"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="save_note"><input type="hidden" name="user_id" value="<?= (int)$detail['id'] ?>">
      <label><?= $h($tr('Visible to staff only', 'Huonekana kwa wafanyakazi pekee')) ?><textarea name="admin_note" maxlength="255" rows="3"><?= $h($detail['admin_note'] ?? '') ?></textarea></label>
      <button type="submit" class="vy-acc-btn vy-acc-btn--ghost"><?= $h($tr('Save note', 'Hifadhi dokezo')) ?></button>
    </form>
  </details>
  <?php if (!$isSelfDetail && !$protected): ?>
  <details class="vy-acc-panel vy-acc-panel--warn"><summary><?= $h($isOff ? $tr('Reactivate account', 'Washa akaunti') : $tr('Deactivate account', 'Zima akaunti')) ?></summary>
    <form method="post" class="vy-acc-form"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="<?= $isOff ? 'reactivate' : 'deactivate' ?>"><input type="hidden" name="user_id" value="<?= (int)$detail['id'] ?>">
      <?php if (!$isOff): ?><label><?= $h($tr('Reason (kept in the audit log)', 'Sababu (huhifadhiwa kwenye kumbukumbu)')) ?><input name="reason" maxlength="255"></label><p class="vy-acc-help"><?= $h($tr('They are signed out everywhere and cannot sign in or reset their password. Farms, records and history are kept. You can reactivate at any time.', 'Atatolewa kila mahali na hawezi kuingia wala kubadilisha nenosiri. Mashamba na historia vinabaki. Unaweza kuwasha wakati wowote.')) ?></p>
      <?php else: ?><p class="vy-acc-help"><?= $h($tr('They can sign in again with their existing password.', 'Ataweza kuingia tena kwa nenosiri lake la zamani.')) ?></p><?php endif; ?>
      <button type="submit" class="vy-acc-btn <?= $isOff ? '' : 'vy-acc-btn--danger' ?>"><?= $h($isOff ? $tr('Reactivate', 'Washa') : $tr('Deactivate', 'Zima')) ?></button>
    </form>
  </details>
  <?php if ($isTest): ?>
  <details class="vy-acc-panel vy-acc-panel--danger"><summary><?= $h($tr('Delete test account permanently', 'Futa akaunti ya majaribio kabisa')) ?></summary>
    <?php if ($detailBlockers): ?><p class="onboard-error"><?= $h($tr('Cannot delete: this account has ', 'Haiwezi kufutwa: akaunti ina ') . implode(', ', $detailBlockers) . $tr('. Deactivate it instead.', '. Izime badala yake.')) ?></p>
    <?php else: ?>
    <form method="post" class="vy-acc-form"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="delete_account"><input type="hidden" name="user_id" value="<?= (int)$detail['id'] ?>">
      <p class="vy-acc-help"><?= $h($tr('This removes the account, its farms, plans, notifications and profiles. It cannot be undone.', 'Hii inaondoa akaunti, mashamba, mipango, arifa na wasifu wake. Haiwezi kurudishwa.')) ?></p>
      <?php if ($detailRecord): ?><label class="vy-acc-check"><input type="checkbox" name="delete_record" value="1"> <?= $h($tr('Also delete the staff onboarding record it claimed (otherwise the record is unlinked and can be claimed again)', 'Pia futa rekodi ya usajili ya wafanyakazi (vinginevyo rekodi itatenganishwa na inaweza kuunganishwa tena)')) ?></label><?php endif; ?>
      <label><?= $h($tr('Type DELETE to confirm', 'Andika DELETE kuthibitisha')) ?><input name="confirm" autocomplete="off" required pattern="DELETE" maxlength="10"></label>
      <button type="submit" class="vy-acc-btn vy-acc-btn--danger"><?= $h($tr('Delete permanently', 'Futa kabisa')) ?></button>
    </form>
    <?php endif; ?>
  </details>
  <?php endif; ?>
  <?php elseif ($protected && !$isSelfDetail): ?><p class="vy-acc-help"><?= $h($tr('This is a site administrator account (VAYUMA_ADMIN_USER_IDS), so it cannot be deactivated or deleted here.', 'Hii ni akaunti ya msimamizi wa tovuti, kwa hivyo haiwezi kuzimwa au kufutwa hapa.')) ?></p><?php endif; ?>
</section>
<?php endif; ?>

<section class="onboard-card vy-acc-audit"><h2><?= $h($tr('Activity log', 'Kumbukumbu ya shughuli')) ?></h2>
<?php if (!$schemaReady): ?><p class="vy-acc-help"><?= $h($tr('The audit log starts once the staff account admin migration has run.', 'Kumbukumbu itaanza baada ya uhamishaji kuendeshwa.')) ?></p>
<?php elseif (!$detailAudit): ?><p class="vy-acc-help"><?= $h($tr('No admin changes yet.', 'Bado hakuna mabadiliko.')) ?></p>
<?php else: ?><ol class="vy-acc-log"><?php foreach ($detailAudit as $a): ?><li><strong><?= $h($actionLabels[$a['action']] ?? $a['action']) ?></strong><?= $a['detail'] !== null && $a['detail'] !== '' ? ' · ' . $h($a['detail']) : '' ?><small><?= $h(($a['actor'] ?: $tr('Staff member', 'Mfanyakazi')) . ' · ' . $a['created_at']) ?></small></li><?php endforeach; ?></ol><?php endif; ?>
</section>
<?php endif; ?>

<?php else: ?>
<?php if ($counts): ?>
<section class="vy-acc-stats" aria-label="<?= $h($tr('Account totals', 'Jumla ya akaunti')) ?>">
  <?php foreach (['all' => 'total', 'self' => 'self', 'enrolled' => 'enrolled', 'test' => 'test', 'deactivated' => 'deactivated', 'setup' => 'setup'] as $k => $col): if (!isset($kinds[$k]) || $counts[$col] === null) continue; ?>
  <a class="vy-acc-stat<?= $kind === $k ? ' is-active' : '' ?>" href="<?= $h($query(['kind' => $k === 'all' ? '' : $k, 'page' => ''])) ?>"><strong><?= number_format((int)$counts[$col]) ?></strong><span><?= $h($k === 'all' ? $tr('All accounts', 'Akaunti zote') : $kinds[$k]) ?></span></a>
  <?php endforeach; ?>
</section>
<?php endif; ?>
<section class="onboard-card vy-acc-list">
  <form method="get" class="vy-acc-filters" action="staff_accounts.php">
    <label><?= $h($tr('Show', 'Onyesha')) ?><select name="kind"><?php foreach ($kinds as $k => $label): ?><option value="<?= $h($k === 'all' ? '' : $k) ?>" <?= $kind === $k ? 'selected' : '' ?>><?= $h($label) ?></option><?php endforeach; ?></select></label>
    <label><?= $h($tr('Category', 'Aina')) ?><select name="role"><option value=""><?= $h($tr('Any category', 'Aina yoyote')) ?></option><option value="none" <?= $roleFilter === 'none' ? 'selected' : '' ?>><?= $h($tr('No category yet', 'Hajachagua aina')) ?></option><?php foreach ($roles as $role): ?><option value="<?= $h($role) ?>" <?= $roleFilter === $role ? 'selected' : '' ?>><?= $h(vayuma_account_role_label($role)) ?></option><?php endforeach; ?></select></label>
    <button type="submit" class="vy-acc-btn vy-acc-btn--ghost"><?= $h($tr('Apply', 'Tumia')) ?></button>
  </form>
  <form method="post" class="vy-acc-search" action="<?= $h($query([])) ?>"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="search"><label for="acc-q" class="vy-acc-sr"><?= $h($tr('Search name, phone or email', 'Tafuta jina, simu au barua pepe')) ?></label><div class="vy-acc-inline"><input id="acc-q" name="q" type="search" maxlength="120" autocomplete="off" placeholder="<?= $h($tr('Search name, phone or email', 'Tafuta jina, simu au barua pepe')) ?>" value="<?= $h($searchQuery) ?>"><button type="submit" class="vy-acc-btn"><?= $h($tr('Search', 'Tafuta')) ?></button></div><?php if ($searchQuery !== ''): ?><a class="vy-acc-clear" href="<?= $h($query([])) ?>"><?= $h($tr('Clear search', 'Futa utafutaji')) ?></a><?php endif; ?></form>
  <?php if (!$listError && !$rows): ?><p class="onboard-empty"><?= $h($tr('No accounts match these filters.', 'Hakuna akaunti zinazolingana.')) ?></p><?php endif; ?>
  <ul class="vy-acc-rows">
  <?php foreach ($rows as $row): ?>
    <li><a class="vy-acc-row" href="<?= $h('staff_accounts.php?user=' . (int)$row['id']) ?>">
      <span class="vy-acc-row-main"><strong><?= $h($row['full_name']) ?></strong><span><?= $h($row['phone']) ?><?= $row['email'] ? ' · ' . $h($row['email']) : '' ?></span></span>
      <span class="vy-acc-row-meta"><span class="vy-acc-role"><?= $h(vayuma_account_role_label($row['role'], $sw)) ?></span><?php if ($row['record_id'] !== null && $row['enrolled_by']): ?><span class="vy-acc-by"><?= $h($tr('by ', 'na ') . $row['enrolled_by']) ?></span><?php endif; ?></span>
      <span class="vy-acc-badges"><?= $badges($row) ?></span>
    </a></li>
  <?php endforeach; ?>
  </ul>
  <nav class="onboard-pages" aria-label="Pagination">
  <?php if ($searchQuery !== ''): foreach ([-1, 1] as $dir): if (($dir < 0 && $page <= 1) || ($dir > 0 && !$more)) continue; ?>
    <form method="post" action="<?= $h($query([])) ?>"><?= vayuma_csrf_field() ?><input type="hidden" name="action" value="search"><input type="hidden" name="q" value="<?= $h($searchQuery) ?>"><input type="hidden" name="page" value="<?= $page + $dir ?>"><button type="submit" class="vy-acc-btn vy-acc-btn--ghost"><?= $h($dir < 0 ? $tr('Previous', 'Iliyotangulia') : $tr('Next', 'Inayofuata')) ?></button></form>
  <?php endforeach; else: ?>
    <?php if ($page > 1): ?><a href="<?= $h($query(['page' => $page - 1])) ?>"><?= $h($tr('Previous', 'Iliyotangulia')) ?></a><?php endif; ?>
    <?php if ($more): ?><a href="<?= $h($query(['page' => $page + 1])) ?>"><?= $h($tr('Next', 'Inayofuata')) ?></a><?php endif; ?>
  <?php endif; ?>
    <span><?= $h($tr('Page', 'Ukurasa')) ?> <?= $page ?></span>
  </nav>
  <p class="vy-acc-help"><?= $h($tr('Staff-enrolled means a staff onboarding record was claimed by this account. Search stays in this request, not the address bar.', 'Imesajiliwa na wafanyakazi maana yake rekodi ya wafanyakazi iliunganishwa na akaunti hii. Utafutaji hauonekani kwenye anwani.')) ?></p>
</section>
<?php endif; ?>
</main><script src="assets/js/onboarding-workspace.js?v=11" defer></script></body></html>
