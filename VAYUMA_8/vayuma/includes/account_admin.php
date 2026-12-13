<?php
/**
 * VAYUMA — Staff Access account administration.
 *
 * Two layers of access:
 *  1. Staff unlock: VAYUMA_STAFF_ONBOARD_KEY via onboarding.php. Unlocked staff
 *     can see the Accounts list (read-only) so they can tell enrolled,
 *     self-registered and test accounts apart.
 *  2. Admin unlock: a separate passphrase in VAYUMA_STAFF_ADMIN_KEY (a Render
 *     environment variable). It must differ from the staff key. It unlocks
 *     the actions: edit details, change category, deactivate/reactivate,
 *     mark as test, notes, and permanent deletion of test accounts.
 *     It expires after VAYUMA_STAFF_ADMIN_TTL seconds of inactivity.
 *
 * Deactivation needs no schema change. The stored password hash gets a lock
 * prefix (the "!" locked-password convention):
 *  - password_verify() fails, so sign-in is refused;
 *  - the session fingerprint (includes/auth_session_guard.php hashes the
 *    stored password) changes, so every open session ends on its next request;
 *  - reactivating strips the prefix, so the person's own password works again.
 * auth/login.php and reset_password.php know the prefix inline, because their
 * tests copy those files without this include.
 *
 * Every admin action writes account_admin_audit in the same transaction. If
 * the audit table is missing (migration 2026_12_staff_account_admin.sql not
 * run), admin actions are refused rather than run unaudited.
 */

const VAYUMA_ACCOUNT_DISABLED_PREFIX = '!vayuma-disabled:';
const VAYUMA_STAFF_ADMIN_TTL = 1800;

/** Stakeholder categories a person can hold (mirrors auth/login.php). */
function vayuma_account_roles(): array {
    return ['farmer','consumer','buyer','transport_provider','input_supplier','manufacturer','warehouse_provider','retailer','agribusiness','cooperative','researcher','extension_officer','veterinary_officer','financial_institution','insurance_provider','government_officer','ngo_partner','agricultural_service_provider','strategic_partner'];
}

function vayuma_account_role_label(?string $role, bool $sw = false): string {
    $role = strtolower(trim((string)$role));
    if ($role === '') return $sw ? 'Hajachagua aina' : 'No category yet';
    return ucwords(str_replace('_', ' ', $role));
}

function vayuma_account_is_deactivated($passwordHash): bool {
    return is_string($passwordHash) && strncmp($passwordHash, VAYUMA_ACCOUNT_DISABLED_PREFIX, strlen(VAYUMA_ACCOUNT_DISABLED_PREFIX)) === 0;
}

function vayuma_account_lock_hash(string $hash): string {
    return vayuma_account_is_deactivated($hash) ? $hash : VAYUMA_ACCOUNT_DISABLED_PREFIX . $hash;
}

function vayuma_account_unlock_hash(string $hash): string {
    return vayuma_account_is_deactivated($hash) ? substr($hash, strlen(VAYUMA_ACCOUNT_DISABLED_PREFIX)) : $hash;
}

/** Heuristic hint only. Nothing is flagged automatically. */
function vayuma_account_looks_like_test(array $row): bool {
    $email = strtolower((string)($row['email'] ?? ''));
    $name = strtolower((string)($row['full_name'] ?? ''));
    return (bool)preg_match('/@(test|example|mailinator|demo)\./', $email)
        || (bool)preg_match('/\b(test|demo|dummy|sample)\b/', $name);
}

/** Site admins from config/admin.php are protected from deactivation/deletion here. */
function vayuma_account_is_site_admin(int $userId): bool {
    if (!function_exists('is_vayuma_admin')) {
        $file = __DIR__ . '/../config/admin.php';
        if (is_file($file)) {
            require_once $file;
            // config/admin.php reads `global $ADMIN_USER_IDS`; included here it
            // would only set a local, so publish it.
            if (isset($ADMIN_USER_IDS) && !isset($GLOBALS['ADMIN_USER_IDS'])) $GLOBALS['ADMIN_USER_IDS'] = $ADMIN_USER_IDS;
        }
    }
    return function_exists('is_vayuma_admin') && is_vayuma_admin($userId);
}

/**
 * 2026-12-13 (user: "inside Staff Access I have Admin link — sync that and
 * enable those admin features inside the admin"): the admin panel is open to
 * EITHER the site-admin allow-list OR a live Staff Access admin unlock
 * (VAYUMA_STAFF_ADMIN_KEY passphrase, TTL-bound). Every admin_* page gates on
 * this so the two systems stay in sync — unlocking Admin inside Staff Access
 * enables the admin features; the allow-list alone still works.
 */
function vayuma_admin_panel_access(): bool
{
    $uid = (int)($_SESSION['user_id'] ?? 0);
    return $uid > 0 && (vayuma_account_is_site_admin($uid)
        || (function_exists('vayuma_staff_admin_active') && vayuma_staff_admin_active($uid)));
}

/* ---------------------------------------------------------------------
 * Staff and admin unlock state
 * ------------------------------------------------------------------- */

function vayuma_staff_key_fingerprint(): string {
    $key = getenv('VAYUMA_STAFF_ONBOARD_KEY');
    return is_string($key) && $key !== '' ? hash('sha256', $key) : '';
}

/** Same rule as onboarding.php: unlock bound to this account and the current key. */
function vayuma_staff_unlocked(int $userId): bool {
    $fp = vayuma_staff_key_fingerprint();
    return $userId > 0 && $fp !== ''
        && ($_SESSION['onboarding_unlocked_user_id'] ?? null) === $userId
        && is_string($_SESSION['onboarding_key_fingerprint'] ?? null)
        && hash_equals($fp, $_SESSION['onboarding_key_fingerprint']);
}

/** 'ok' | 'missing' (not set) | 'same' (equal to the staff key, refused). */
function vayuma_staff_admin_key_state(): string {
    $admin = getenv('VAYUMA_STAFF_ADMIN_KEY');
    if (!is_string($admin) || $admin === '') return 'missing';
    $staff = getenv('VAYUMA_STAFF_ONBOARD_KEY');
    if (is_string($staff) && $staff !== '' && hash_equals($staff, $admin)) return 'same';
    return 'ok';
}

function vayuma_staff_admin_fingerprint(): string {
    if (vayuma_staff_admin_key_state() !== 'ok') return '';
    return hash('sha256', 'vayuma-staff-admin-v1:' . (string)getenv('VAYUMA_STAFF_ADMIN_KEY'));
}

function vayuma_staff_admin_clear(): void {
    unset($_SESSION['staff_admin_user_id'], $_SESSION['staff_admin_fingerprint'], $_SESSION['staff_admin_seen_at']);
}

/** True when admin tools are unlocked for this account; refreshes the idle timer. */
function vayuma_staff_admin_active(int $userId): bool {
    $fp = vayuma_staff_admin_fingerprint();
    $ok = $fp !== '' && vayuma_staff_unlocked($userId)
        && ($_SESSION['staff_admin_user_id'] ?? null) === $userId
        && is_string($_SESSION['staff_admin_fingerprint'] ?? null)
        && hash_equals($fp, $_SESSION['staff_admin_fingerprint'])
        && (time() - (int)($_SESSION['staff_admin_seen_at'] ?? 0)) <= VAYUMA_STAFF_ADMIN_TTL;
    if ($ok) $_SESSION['staff_admin_seen_at'] = time();
    elseif (isset($_SESSION['staff_admin_user_id'])) vayuma_staff_admin_clear();
    return $ok;
}

/**
 * Account-scoped attempt limit: 5 failures per 15 minutes, in its own table.
 * Fails closed (throws) when storage is unavailable.
 * Returns 'ok' | 'invalid' | 'limited'.
 */
function vayuma_staff_admin_unlock_attempt($conn, int $userId, string $supplied): string {
    if (vayuma_staff_admin_key_state() !== 'ok') throw new RuntimeException('Admin unlock unavailable');
    $expected = (string)getenv('VAYUMA_STAFF_ADMIN_KEY');
    if (!$conn->begin_transaction()) throw new RuntimeException('Admin unlock unavailable');
    try {
        $stmt = $conn->prepare('INSERT INTO staff_admin_unlock_limits (user_id, failures, window_started_at) VALUES (?, 0, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE user_id=VALUES(user_id)');
        if (!$stmt) throw new RuntimeException('Admin unlock unavailable');
        $stmt->bind_param('i', $userId); if (!$stmt->execute()) throw new RuntimeException('Admin unlock unavailable'); $stmt->close();
        $stmt = $conn->prepare('SELECT failures, (window_started_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 MINUTE)) AS expired FROM staff_admin_unlock_limits WHERE user_id=? FOR UPDATE');
        if (!$stmt) throw new RuntimeException('Admin unlock unavailable');
        $stmt->bind_param('i', $userId); if (!$stmt->execute()) throw new RuntimeException('Admin unlock unavailable');
        $row = $stmt->get_result()->fetch_assoc(); $stmt->close();
        if (!$row) throw new RuntimeException('Admin unlock unavailable');
        $failures = (int)$row['failures'];
        if ((int)$row['expired'] === 1) {
            $stmt = $conn->prepare('UPDATE staff_admin_unlock_limits SET failures=0, window_started_at=UTC_TIMESTAMP() WHERE user_id=?');
            if (!$stmt) throw new RuntimeException('Admin unlock unavailable');
            $stmt->bind_param('i', $userId); if (!$stmt->execute()) throw new RuntimeException('Admin unlock unavailable'); $stmt->close();
            $failures = 0;
        }
        if ($failures >= 5) $result = 'limited';
        elseif (hash_equals($expected, $supplied)) {
            $stmt = $conn->prepare('UPDATE staff_admin_unlock_limits SET failures=0, window_started_at=UTC_TIMESTAMP() WHERE user_id=?');
            if (!$stmt) throw new RuntimeException('Admin unlock unavailable');
            $stmt->bind_param('i', $userId); if (!$stmt->execute()) throw new RuntimeException('Admin unlock unavailable'); $stmt->close();
            $result = 'ok';
        } else {
            $stmt = $conn->prepare('UPDATE staff_admin_unlock_limits SET failures=failures+1 WHERE user_id=?');
            if (!$stmt) throw new RuntimeException('Admin unlock unavailable');
            $stmt->bind_param('i', $userId); if (!$stmt->execute()) throw new RuntimeException('Admin unlock unavailable'); $stmt->close();
            $result = 'invalid';
        }
        if (!$conn->commit()) throw new RuntimeException('Admin unlock unavailable');
        return $result;
    } catch (Throwable $e) { try { $conn->rollback(); } catch (Throwable $ignored) {} throw $e; }
}

/* ---------------------------------------------------------------------
 * Audit + flags
 * ------------------------------------------------------------------- */

/** Throws when the audit cannot be written, so the caller rolls back. */
function vayuma_account_audit($conn, int $actorId, int $targetId, string $action, string $detail = ''): void {
    $detail = mb_substr($detail, 0, 500);
    $stmt = $conn->prepare('INSERT INTO account_admin_audit (actor_user_id, target_user_id, action, detail) VALUES (?,?,?,?)');
    if (!$stmt) throw new RuntimeException('Audit unavailable');
    $stmt->bind_param('iiss', $actorId, $targetId, $action, $detail);
    if (!$stmt->execute()) throw new RuntimeException('Audit unavailable');
    $stmt->close();
}

/** Upsert one or more user_account_flags columns. */
function vayuma_account_set_flags($conn, int $targetId, int $actorId, array $fields): void {
    $allowed = ['is_test' => 'i', 'admin_note' => 's', 'deactivated_reason' => 's'];
    $cols = []; $types = 'ii'; $values = [$targetId, $actorId];
    foreach ($fields as $col => $value) {
        if (!isset($allowed[$col])) continue;
        $cols[] = $col; $types .= $allowed[$col]; $values[] = $value;
    }
    if (!$cols) return;
    $insertCols = 'user_id, updated_by, ' . implode(', ', $cols);
    $marks = implode(',', array_fill(0, count($cols) + 2, '?'));
    $updates = ['updated_by=VALUES(updated_by)'];
    foreach ($cols as $col) $updates[] = $col . '=VALUES(' . $col . ')';
    $stmt = $conn->prepare('INSERT INTO user_account_flags (' . $insertCols . ') VALUES (' . $marks . ') ON DUPLICATE KEY UPDATE ' . implode(', ', $updates));
    if (!$stmt) throw new RuntimeException('Account flags unavailable');
    $stmt->bind_param($types, ...$values);
    if (!$stmt->execute()) throw new RuntimeException('Account flags unavailable');
    $stmt->close();
}

/** True when the admin tables from the migration exist. */
function vayuma_account_admin_schema_ready($conn): bool {
    try {
        foreach (['account_admin_audit', 'user_account_flags', 'staff_admin_unlock_limits'] as $table) {
            $res = $conn->query('SELECT 1 FROM ' . $table . ' LIMIT 1');
            if ($res === false) return false;
        }
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/* ---------------------------------------------------------------------
 * Permanent deletion (test accounts only)
 * ------------------------------------------------------------------- */

function vayuma_account_missing_table_error(Throwable $e): bool {
    return (bool)preg_match("/doesn't exist|no such table|unknown column|no such column|unknown table/i", $e->getMessage());
}

/** Count rows; a missing table/column counts as zero. */
function vayuma_account_count($conn, string $sql, int $userId, int $binds = 1): int {
    try {
        $stmt = $conn->prepare($sql);
        if (!$stmt) return 0;
        $args = array_fill(0, $binds, $userId);
        $stmt->bind_param(str_repeat('i', $binds), ...$args);
        if (!$stmt->execute()) return 0;
        $row = $stmt->get_result()->fetch_row();
        $stmt->close();
        return (int)($row[0] ?? 0);
    } catch (Throwable $e) {
        if (vayuma_account_missing_table_error($e)) return 0;
        throw $e;
    }
}

/**
 * Reasons that block deletion: money, orders or staff work that must be kept.
 * @return list<string>
 */
function vayuma_account_delete_blockers($conn, int $userId): array {
    $checks = [
        'payments' => ['SELECT COUNT(*) FROM payments WHERE seller_id=?', 1],
        'subscription payments' => ['SELECT COUNT(*) FROM subscription_payments WHERE user_id=?', 1],
        'paybill payments' => ['SELECT COUNT(*) FROM subscription_paybill_payments WHERE user_id=?', 1],
        'negotiated agreements' => ['SELECT COUNT(*) FROM subscription_negotiated_agreements WHERE user_id=?', 1],
        'marketplace orders' => ['SELECT COUNT(*) FROM orders o LEFT JOIN produce_listings pl ON pl.id=o.produce_listing_id WHERE o.buyer_id=? OR pl.farmer_id=?', 2],
        'staff onboarding records they created' => ['SELECT COUNT(*) FROM onboarding_records WHERE onboarded_by_user_id=?', 1],
    ];
    $blockers = [];
    foreach ($checks as $label => [$sql, $binds]) {
        if (vayuma_account_count($conn, $sql, $userId, $binds) > 0) $blockers[] = $label;
    }
    return $blockers;
}

/** Run one cleanup DELETE; a missing table/column is skipped, other errors abort. */
function vayuma_account_delete_rows($conn, string $sql, int $userId): void {
    try {
        $stmt = $conn->prepare($sql);
        if (!$stmt) return;
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        if (!vayuma_account_missing_table_error($e)) throw $e;
    }
}

/**
 * Delete a user and the rows they own. Must run inside the caller's
 * transaction. Explicit deletes run first, because older TiDB versions do not
 * enforce ON DELETE CASCADE.
 * $deleteRecord: also remove the staff onboarding record the account claimed
 * (otherwise it is unlinked and becomes claimable again).
 */
function vayuma_account_delete_user($conn, int $userId, bool $deleteRecord): void {
    $farmScoped = ['farm_crops', 'farm_locations', 'farm_schedule_generations', 'farm_activities', 'farm_calendar_activities',
        'farm_recommendations', 'farm_daily_plan_items', 'farm_daily_plans', 'farm_objectives', 'farm_notifications',
        'ai_notification_triggers', 'ai_suggestions_log', 'farmer_ai_preferences'];
    foreach ($farmScoped as $table) {
        vayuma_account_delete_rows($conn, 'DELETE FROM ' . $table . ' WHERE farm_id IN (SELECT id FROM farms WHERE user_id=?)', $userId);
    }
    $userScoped = ['farm_activities', 'farm_calendar_activities', 'farm_recommendations', 'farm_daily_plan_items', 'farm_daily_plans',
        'farm_objectives', 'farm_notifications', 'ai_notification_triggers', 'ai_suggestions_log', 'farmer_ai_preferences',
        'ai_answer_feedback', 'ai_chat_uploads', 'ai_daily_usage', 'ai_notification_prefs', 'ai_request_log', 'soil_test_records',
        'farms', 'farmer_profiles', 'farmer_onboarding_progress', 'buyer_profiles', 'consumer_profiles', 'cooperative_profiles',
        'extension_profiles', 'financial_profiles', 'researcher_profiles', 'transport_profiles', 'stakeholder_profiles',
        'user_subscriptions', 'saved_items', 'user_locations', 'user_service_areas', 'official_jurisdictions', 'user_avatars',
        'password_reset_tokens', 'onboarding_unlock_limits', 'staff_admin_unlock_limits', 'user_account_flags',
        'government_programme_registrations'];
    foreach ($userScoped as $table) {
        vayuma_account_delete_rows($conn, 'DELETE FROM ' . $table . ' WHERE user_id=?', $userId);
    }
    vayuma_account_delete_rows($conn, 'DELETE FROM produce_listings WHERE farmer_id=?', $userId);
    foreach (['delivery_requests', 'extension_support_requests', 'veterinary_service_requests', 'stakeholder_offer_requests'] as $table) {
        vayuma_account_delete_rows($conn, 'DELETE FROM ' . $table . ' WHERE requester_id=?', $userId);
    }
    vayuma_account_delete_rows($conn, 'DELETE FROM stakeholder_offers WHERE provider_id=?', $userId);
    if ($deleteRecord) {
        vayuma_account_delete_rows($conn, 'DELETE FROM onboarding_records WHERE claimed_by_user_id=?', $userId);
    } else {
        vayuma_account_delete_rows($conn, 'UPDATE onboarding_records SET claimed_by_user_id=NULL, claimed_at=NULL, claim_attempts=0 WHERE claimed_by_user_id=?', $userId);
    }
    $stmt = $conn->prepare('DELETE FROM users WHERE id=?');
    if (!$stmt) throw new RuntimeException('Delete unavailable');
    $stmt->bind_param('i', $userId);
    if (!$stmt->execute() || $stmt->affected_rows !== 1) throw new RuntimeException('Delete failed');
    $stmt->close();
}
