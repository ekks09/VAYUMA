<?php
/**
 * VAYUMA Control Room console library (2026-12-22).
 *
 * Why this exists: the operator's report was that the Admin Dashboard "does not mean
 * anything" — widgets reported numbers no control could change, while the account,
 * subscription, marketplace and community work had to be hunted across six separate
 * pages. This library is the single place the tabbed console reads and writes, so every
 * action obeys the same four rules:
 *
 *   1. GATE FIRST, AND HONESTLY. A missing gate function is a SERVER fault (500), never
 *      "sign in again" — the user was told to re-authenticate for our own bug on 2026-12-21.
 *   2. AUDIT OR REFUSE. Every mutation writes admin_console_audit inside its transaction;
 *      if the audit cannot be written the mutation is rolled back.
 *   3. NOTHING UNRECOVERABLE WITHOUT A TYPED CONFIRMATION. Delete and merge need the
 *      operator to type the target id, and record before/after state.
 *   4. NO FILESYSTEM STORAGE. Render's free tier has an ephemeral disk, so uploaded
 *      produce photos go to TiDB blobs (produce_media), the same driver Community media
 *      uses. A path on disk is a promise this host cannot keep.
 *
 * Depends on includes/account_admin.php (roles, site-admin rule, lock hashes, deletion
 * blockers) and config/db.php ($conn). No external service is called from here.
 */

require_once __DIR__ . '/../../includes/account_admin.php';

const VAYUMA_AC_MAX_IMAGE_BYTES = 5_242_880;              // 5 MB, mobile-first
const VAYUMA_AC_IMAGE_MIMES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

/** Refusal that carries an HTTP status, so endpoints never invent one. */
class VayumaAdminActionException extends RuntimeException
{
    /** Machine-readable reason. Named apart from Exception::$code, which must stay an int. */
    public string $reasonCode;

    public function __construct(string $message, public int $status = 400, string $code = 'action_refused')
    {
        parent::__construct($message);
        $this->reasonCode = $code;
    }
}

/**
 * Session + admin + CSRF gate for every console endpoint.
 *
 * @return array{ok:bool,status:int,code:string,message:string,actor:int}
 */
function vayuma_ac_gate(bool $requireCsrf = true): array
{
    $refused = static function (int $status, string $code, string $message): array {
        return ['ok' => false, 'status' => $status, 'code' => $code, 'message' => $message, 'actor' => 0];
    };
    if (!function_exists('vayuma_admin_panel_access')) {
        return $refused(500, 'admin_gate_unavailable',
            'The admin access check could not load on this host. This is a server problem — signing in again will not change it.');
    }
    $actor = (int)($_SESSION['user_id'] ?? 0);
    if ($actor < 1) {
        return $refused(401, 'session_required', 'Sign in to use the Control Room.');
    }
    if (!vayuma_admin_panel_access()) {
        return $refused(403, 'admin_required', 'This action needs Admin access (Staff Access → unlock Admin).');
    }
    if ($requireCsrf) {
        if (!function_exists('vayuma_csrf_valid')) {
            return $refused(500, 'csrf_unavailable', 'The CSRF check could not load on this host.');
        }
        if (!vayuma_csrf_valid()) {
            return $refused(403, 'csrf_invalid', 'Your security token expired. Reload the Control Room and try again.');
        }
    }
    return ['ok' => true, 'status' => 200, 'code' => 'ok', 'message' => '', 'actor' => $actor];
}

/** Request body as an array, accepting form posts, JSON and multipart uploads alike. */
function vayuma_ac_input(): array
{
    $body = json_decode((string)file_get_contents('php://input'), true);
    if (is_array($body) && $body) return $body;
    return is_array($_POST) ? $_POST : [];
}

/**
 * Write the audit row. Called inside the caller's transaction: throwing here is what
 * makes "audited or refused" true, so the failure must propagate.
 */
function vayuma_ac_audit($conn, int $actor, string $action, string $subjectType, ?int $subjectId, string $summary, array $before = [], array $after = []): void
{
    $summary = mb_substr(trim($summary), 0, 500);
    $stmt = $conn->prepare('INSERT INTO admin_console_audit
        (actor_user_id, actor_name, action, subject_type, subject_id, summary, before_json, after_json)
        VALUES (?,?,?,?,?,?,?,?)');
    if (!$stmt) throw new VayumaAdminActionException('The audit log is unavailable, so this action was refused.', 503, 'audit_unavailable');
    $res = $conn->query('SELECT full_name FROM users WHERE id = ' . (int)$actor . ' LIMIT 1');
    $name = (string)(($res ? $res->fetch_assoc() : null)['full_name'] ?? '');
    $b = $before ? mb_substr(json_encode($before, JSON_UNESCAPED_UNICODE), 0, 60000) : null;
    $a = $after ? mb_substr(json_encode($after, JSON_UNESCAPED_UNICODE), 0, 60000) : null;
    $stmt->bind_param('isssissl', $actor, $name, $action, $subjectType, $subjectId, $summary, $b, $a);
    if (!$stmt->execute()) { $stmt->close(); throw new VayumaAdminActionException('The audit log rejected the entry, so this action was refused.', 503, 'audit_failed'); }
    $stmt->close();
}

/** True when a table exists (self-healing for the console's own two tables). */
function vayuma_ac_table($conn, string $name): bool
{
    try {
        $res = $conn->query('SELECT 1 FROM ' . preg_replace('/[^a-z0-9_]/i', '', $name) . ' LIMIT 1');
        return $res !== false;
    } catch (Throwable $e) {
        return false;
    }
}

// ─────────────────────────────────────────────────────────── People ──────────

/**
 * Search accounts by name, phone or email with the state the operator actually acts on:
 * role, staff flag, deactivation, presence, subscription status.
 */
function vayuma_ac_people($conn, string $query, int $limit = 25, int $offset = 0): array
{
    $limit = max(1, min(100, $limit));
    $offset = max(0, min(5000, $offset));
    $q = mb_substr(trim($query), 0, 80);
    $where = '1=1';
    if ($q !== '') {
        $like = '%' . $conn->real_escape_string($q) . '%';
        $where = "(u.full_name LIKE '$like' OR u.phone LIKE '$like' OR u.email LIKE '$like' OR u.id = " . (int)filter_var($q, FILTER_VALIDATE_INT) . ')';
    }
    $hasFlags = vayuma_ac_table($conn, 'user_account_flags');
    $flagsJoin = $hasFlags ? 'LEFT JOIN user_account_flags f ON f.user_id = u.id' : '';
    $presenceJoin = vayuma_ac_table($conn, 'user_presence')
        ? 'LEFT JOIN user_presence p ON p.user_id = u.id' : '';
    $flagCols = $hasFlags
        ? 'f.is_staff, f.is_test, f.deactivated_reason, f.admin_note'
        : '0 AS is_staff, 0 AS is_test, NULL AS deactivated_reason, NULL AS admin_note';
    $sql = "SELECT u.id, u.full_name, u.phone, u.email, u.role, u.created_at,
            $flagCols,
            s.status AS subscription_status, s.expires_at,
            " . ($presenceJoin !== '' ? 'p.last_seen' : 'NULL') . " AS last_seen
        FROM users u
        $flagsJoin
        LEFT JOIN user_subscriptions s ON s.user_id = u.id
        $presenceJoin
        WHERE $where
        ORDER BY u.id DESC
        LIMIT $limit OFFSET $offset";
    $res = $conn->query($sql);
    if (!$res) throw new VayumaAdminActionException('Accounts could not be read on this host.', 503, 'people_unreadable');
    $rows = [];
    while ($r = $res->fetch_assoc()) {
        $hashPrefixed = ($r['deactivated_reason'] ?? null) !== null && $r['deactivated_reason'] !== '';
        $rows[] = [
            'id' => (int)$r['id'],
            'name' => (string)$r['full_name'],
            'phone' => (string)($r['phone'] ?? ''),
            'email' => (string)($r['email'] ?? ''),
            'role' => (string)($r['role'] ?? ''),
            'role_label' => function_exists('vayuma_account_role_label') ? vayuma_account_role_label($r['role']) : (string)$r['role'],
            'is_staff' => (int)($r['is_staff'] ?? 0),
            'is_test' => (int)($r['is_test'] ?? 0),
            'deactivated' => $hashPrefixed || str_starts_with((string)($r['deactivated_reason'] ?? ''), 'disabled'),
            'deactivated_reason' => (string)($r['deactivated_reason'] ?? ''),
            'admin_note' => (string)($r['admin_note'] ?? ''),
            'subscription' => (string)($r['subscription_status'] ?? 'none'),
            'expires_at' => $r['expires_at'] ?? null,
            'online' => !empty($r['last_seen']) && (time() - (strtotime((string)$r['last_seen'] . ' UTC') ?: 0)) < 300,
            'last_seen' => $r['last_seen'] ?? null,
            'joined_at' => (string)($r['created_at'] ?? ''),
        ];
    }
    return $rows;
}

/** Everything one person touches, for the account sheet. */
function vayuma_ac_person($conn, int $userId): array
{
    $id = (int)$userId;
    // user_account_flags columns are added by migrations/2026_12_22_admin_console.sql.
    if (!vayuma_ac_table($conn, 'user_account_flags')) {
        throw new VayumaAdminActionException('The admin tables are missing on this host. Run database/migrations/2026_12_22_admin_console.sql, then reload.', 503, 'migrate_required');
    }
    if ($id < 1) throw new VayumaAdminActionException('Pick an account first.', 400, 'no_target');
    $res = $conn->query("SELECT u.*, f.is_staff, f.is_test, f.admin_note, f.deactivated_reason, f.staff_note,
            s.plan_id, s.status AS subscription_status, s.starts_at, s.expires_at, s.negotiated_approved,
            pl.stakeholder_name, pl.plan_type, pl.monthly_price
        FROM users u
        LEFT JOIN user_account_flags f ON f.user_id = u.id
        LEFT JOIN user_subscriptions s ON s.user_id = u.id
        LEFT JOIN subscription_plans pl ON pl.id = s.plan_id
        WHERE u.id = $id LIMIT 1");
    $row = $res ? $res->fetch_assoc() : null;
    if (!$row) throw new VayumaAdminActionException('No account with that id.', 404, 'no_such_user');
    $out = [
        'id' => (int)$row['id'],
        'name' => (string)($row['full_name'] ?? ''),
        'phone' => (string)($row['phone'] ?? ''),
        'email' => (string)($row['email'] ?? ''),
        'role' => (string)($row['role'] ?? ''),
        'created_at' => (string)($row['created_at'] ?? ''),
        'is_staff' => (int)($row['is_staff'] ?? 0),
        'is_test' => (int)($row['is_test'] ?? 0),
        'staff_note' => (string)($row['staff_note'] ?? ''),
        'admin_note' => (string)($row['admin_note'] ?? ''),
        'deactivated_reason' => (string)($row['deactivated_reason'] ?? ''),
        'is_site_admin' => vayuma_account_is_site_admin((int)$row['id']),
        'subscription' => [
            'plan_id' => $row['plan_id'] !== null ? (int)$row['plan_id'] : null,
            'plan' => (string)($row['stakeholder_name'] ?? ''),
            'plan_type' => (string)($row['plan_type'] ?? ''),
            'status' => (string)($row['subscription_status'] ?? 'none'),
            'starts_at' => $row['starts_at'] ?? null,
            'expires_at' => $row['expires_at'] ?? null,
            'negotiated_approved' => (int)($row['negotiated_approved'] ?? 0),
        ],
    ];
    $fetchAll = static function (string $sql) use ($conn): array {
        $res = $conn->query($sql);
        if (!$res) return [];
        $rows = [];
        while ($r = $res->fetch_assoc()) $rows[] = $r;
        return $rows;
    };
    $out['stakeholder'] = $fetchAll("SELECT role, county, location, organization_name, verification_status
        FROM stakeholder_profiles WHERE user_id = $id LIMIT 1")[0] ?? null;
    $out['payments'] = $fetchAll("SELECT id, amount, status, mpesa_receipt_number, paid_at, result_description
        FROM subscription_payments WHERE user_id = $id ORDER BY id DESC LIMIT 8");
    $out['listings'] = $fetchAll("SELECT id, produce_name, category, quantity, unit, price_per_unit, status, image
        FROM produce_listings WHERE farmer_id = $id ORDER BY id DESC LIMIT 10");
    $out['onboarding_made'] = $fetchAll("SELECT COUNT(*) AS total,
            SUM(CASE WHEN claimed_by_user_id IS NOT NULL THEN 1 ELSE 0 END) AS claimed,
            MAX(created_at) AS last_at
        FROM onboarding_records WHERE onboarded_by_user_id = $id")[0] ?? null;
    $out['onboarding_claimed'] = $fetchAll("SELECT id, full_name, phone_identity, county, stakeholder_role, created_at
        FROM onboarding_records WHERE claimed_by_user_id = $id LIMIT 5");
    $out['community'] = $fetchAll("SELECT id, handle, display_name, is_official, post_karma
        FROM community_profiles WHERE user_id = $id LIMIT 1")[0] ?? null;
    $out['audit'] = $fetchAll("SELECT action, summary, created_at FROM admin_console_audit
        WHERE subject_type = 'user' AND subject_id = $id ORDER BY id DESC LIMIT 10");
    $out['blockers'] = function_exists('vayuma_account_delete_blockers') ? vayuma_account_delete_blockers($conn, $id) : [];
    return $out;
}

/** Edit the identity fields of any account. Category (role) changes land here too. */
function vayuma_ac_person_update($conn, int $actor, int $targetId, array $fields): array
{
    $allowedRoles = function_exists('vayuma_account_roles') ? vayuma_account_roles() : [];
    $sets = [];
    $before = [];
    $after = [];
    foreach (['full_name' => 100, 'phone' => 20, 'email' => 100] as $col => $maxLen) {
        if (!array_key_exists($col, $fields)) continue;
        $value = mb_substr(trim((string)$fields[$col]), 0, $maxLen);
        if ($col === 'email' && $value !== '' && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
            throw new VayumaAdminActionException('That email address is not valid.', 422, 'bad_email');
        }
        if ($col === 'phone' && $value !== '' && !preg_match('/^[+0-9 ()-]{6,20}$/D', $value)) {
            throw new VayumaAdminActionException('That phone number is not valid.', 422, 'bad_phone');
        }
        $sets[] = "$col = '" . $conn->real_escape_string($value) . "'";
        $after[$col] = $value;
    }
    if (isset($fields['role'])) {
        $role = mb_substr(trim((string)$fields['role']), 0, 100);
        if ($role !== '' && $allowedRoles && !in_array($role, $allowedRoles, true)) {
            throw new VayumaAdminActionException('That category is not one of the platform roles.', 422, 'bad_role');
        }
        $sets[] = "role = '" . $conn->real_escape_string($role) . "'";
        $after['role'] = $role;
    }
    if (!$sets) throw new VayumaAdminActionException('Nothing to change.', 400, 'no_fields');
    $res = $conn->query('SELECT full_name, phone, email, role FROM users WHERE id = ' . (int)$targetId . ' LIMIT 1');
    $before = $res ? (array)$res->fetch_assoc() : [];
    if (!$conn->begin_transaction()) throw new VayumaAdminActionException('Transaction unavailable.', 503, 'tx_unavailable');
    try {
        if (!$conn->query('UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = ' . (int)$targetId)) {
            throw new VayumaAdminActionException('The account could not be saved: ' . $conn->error, 503, 'save_failed');
        }
        vayuma_ac_audit($conn, $actor, 'edit_account', 'user', $targetId,
            'Edited ' . implode(', ', array_keys($after)) . ' for #' . $targetId . ' (' . (string)($before['full_name'] ?? '?') . ')',
            $before, $after);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
    return ['updated' => array_keys($after)];
}

/**
 * Grant or revoke Staff on one account. The Staff Access passphrase stays the second
 * gate: being staff is not the same as being admin, and the admin tools still need the
 * passphrase unlock (vayuma_admin_panel_access) or the config/admin.php allow-list.
 */
function vayuma_ac_staff_set($conn, int $actor, int $targetId, bool $isStaff, string $note = ''): array
{
    $targetId = (int)$targetId;
    if ($targetId < 1) throw new VayumaAdminActionException('Pick an account first.', 400, 'no_target');
    $res = $conn->query("SELECT id, full_name FROM users WHERE id = $targetId LIMIT 1");
    $target = $res ? $res->fetch_assoc() : null;
    if (!$target) throw new VayumaAdminActionException('No account with that id.', 404, 'no_such_user');
    if ($targetId === $actor && !$isStaff) {
        throw new VayumaAdminActionException('You cannot revoke your own Staff access while signed in with it.', 409, 'self_revoke');
    }
    $note = mb_substr(trim($note), 0, 160);
    if (!$conn->begin_transaction()) throw new VayumaAdminActionException('Transaction unavailable.', 503, 'tx_unavailable');
    try {
        $ok = $conn->query("INSERT INTO user_account_flags (user_id, updated_by, is_staff, staff_note, staff_set_at, staff_set_by)
            VALUES ($targetId, $actor, " . ($isStaff ? 1 : 0) . ", '" . $conn->real_escape_string($note) . "', UTC_TIMESTAMP(), $actor)
            ON DUPLICATE KEY UPDATE is_staff = VALUES(is_staff), staff_note = VALUES(staff_note),
                staff_set_at = UTC_TIMESTAMP(), staff_set_by = $actor, updated_by = $actor");
        if (!$ok) throw new VayumaAdminActionException('Staff flag could not be written: ' . $conn->error, 503, 'staff_flag_failed');
        vayuma_ac_audit($conn, $actor, $isStaff ? 'staff_grant' : 'staff_revoke', 'user', $targetId,
            ($isStaff ? 'Granted Staff to ' : 'Revoked Staff from ') . $target['full_name'] . ' (#' . $targetId . ')'
                . ($note !== '' ? ' — ' . $note : ''), [], ['is_staff' => $isStaff ? 1 : 0, 'note' => $note]);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
    return ['id' => $targetId, 'is_staff' => $isStaff ? 1 : 0];
}

/**
 * Merge a duplicate account into the keeper. Rows are moved, never copied; the source
 * account is deactivated (login blocked, sessions ended) rather than deleted so an
 * operator can undo the decision by reading the audit trail.
 */
function vayuma_ac_merge($conn, int $actor, int $fromId, int $toId, string $typedConfirm): array
{
    $fromId = (int)$fromId; $toId = (int)$toId;
    if ($fromId < 1 || $toId < 1 || $fromId === $toId) {
        throw new VayumaAdminActionException('Pick two different accounts to merge.', 400, 'bad_pair');
    }
    if ($typedConfirm !== (string)$fromId) {
        throw new VayumaAdminActionException('Type the id of the account being merged away (' . $fromId . ') to confirm.', 428, 'confirm_required');
    }
    if (function_exists('vayuma_account_is_site_admin') && vayuma_account_is_site_admin($fromId)) {
        throw new VayumaAdminActionException('Site administrators cannot be merged away.', 409, 'protected_account');
    }
    $res = $conn->query("SELECT id, full_name, email, password FROM users WHERE id IN ($fromId, $toId)");
    $found = [];
    while ($res && ($r = $res->fetch_assoc())) $found[(int)$r['id']] = $r;
    if (!isset($found[$fromId], $found[$toId])) throw new VayumaAdminActionException('Both accounts must exist.', 404, 'no_such_user');
    if (!$conn->begin_transaction()) throw new VayumaAdminActionException('Transaction unavailable.', 503, 'tx_unavailable');
    $moved = [];
    try {
        // A farmer's listings move to the keeper unless the keeper would break the table's
        // own uniqueness rules — these have none, so a straight move is safe.
        foreach ([
            ['produce_listings', 'farmer_id'],
            ['community_profiles', 'user_id'],
            ['onboarding_records', 'claimed_by_user_id'],   // unique per user: only unclaimed rows move
            ['farmer_profiles', 'user_id'],
        ] as [$table, $column]) {
            if (!vayuma_ac_table($conn, $table)) continue;
            if ($table === 'onboarding_records' && vayuma_ac_table($conn, 'onboarding_records')) {
                // uq_onboarding_claimed_user: move only when the keeper has no claim yet.
                $res = $conn->query("SELECT 1 FROM onboarding_records WHERE claimed_by_user_id = $toId LIMIT 1");
                if ($res && $res->fetch_assoc()) continue;
                $conn->query("UPDATE onboarding_records SET claimed_by_user_id = $toId WHERE claimed_by_user_id = $fromId");
            } else {
                $conn->query("UPDATE `$table` SET `$column` = $toId WHERE `$column` = $fromId");
            }
            $moved[$table] = $conn->affected_rows;
        }
        // Subscriptions: the keeper wins. If the keeper has none, the source's row (and its
        // payment history) is re-pointed instead of deleted, so no receipt is ever lost.
        $res = $conn->query("SELECT id FROM user_subscriptions WHERE user_id = $toId LIMIT 1");
        $keeperSub = (int)(($res ? $res->fetch_assoc() : null)['id'] ?? 0);
        $res = $conn->query("SELECT id FROM user_subscriptions WHERE user_id = $fromId");
        $sourceSubs = [];
        while ($res && ($r = $res->fetch_assoc())) $sourceSubs[] = (int)$r['id'];
        if ($sourceSubs) {
            $marks = implode(',', $sourceSubs);
            if ($keeperSub > 0) {
                if (vayuma_ac_table($conn, 'subscription_payments')) {
                    $conn->query("UPDATE subscription_payments SET user_id = $toId WHERE user_id = $fromId");
                    $conn->query("UPDATE subscription_payments SET subscription_id = $keeperSub WHERE subscription_id IN ($marks)");
                }
                $conn->query("DELETE FROM user_subscriptions WHERE id IN ($marks)");
                $moved['user_subscriptions'] = 'merged into #' . $keeperSub;
            } else {
                if (vayuma_ac_table($conn, 'subscription_payments')) {
                    $conn->query("UPDATE subscription_payments SET user_id = $toId WHERE user_id = $fromId");
                }
                $conn->query("UPDATE user_subscriptions SET user_id = $toId WHERE id IN ($marks)");
                $moved['user_subscriptions'] = count($sourceSubs) . ' moved';
            }
        }
        // Blank the sign-in identity so nobody can log into the merged-away account.
        $lockHash = vayuma_account_lock_hash((string)$found[$fromId]['password']);
        $stmt = $conn->prepare('UPDATE users SET password = ?, phone = NULL, email = NULL WHERE id = ?');
        if (!$stmt) throw new VayumaAdminActionException('The merge could not be applied.', 503, 'merge_failed');
        $stmt->bind_param('si', $lockHash, $fromId);
        if (!$stmt->execute()) throw new VayumaAdminActionException('The merge could not be applied: ' . $stmt->error, 503, 'merge_failed');
        $stmt->close();
        if (vayuma_ac_table($conn, 'user_account_flags')) {
            $conn->query("INSERT INTO user_account_flags (user_id, updated_by, deactivated_reason, admin_note)
                VALUES ($fromId, $actor, 'merged', 'Merged into #$toId on ' . UTC_TIMESTAMP())
                ON DUPLICATE KEY UPDATE deactivated_reason = 'merged',
                    admin_note = CONCAT(COALESCE(admin_note, ''), ' merged→#$toId')");
        }
        vayuma_ac_audit($conn, $actor, 'merge_accounts', 'user', $fromId,
            'Merged ' . $found[$fromId]['full_name'] . ' (#' . $fromId . ') into ' . $found[$toId]['full_name'] . ' (#' . $toId . ')',
            $found, ['moved' => $moved, 'keeper' => $toId]);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
    return ['merged' => $fromId, 'into' => $toId, 'moved' => $moved];
}

// ────────────────────────────────────────────────────── Subscriptions ────────

/**
 * Activate a subscription by hand — the case a payment failure leaves behind: the farmer
 * paid (or the office agreed to) but the callback never arrived, so the account sits in
 * payment_due and the member is locked out of paid features.
 */
function vayuma_ac_subscription_activate($conn, int $actor, int $userId, int $days, string $reason): array
{
    $userId = (int)$userId;
    $days = max(1, min(730, $days));
    $reason = mb_substr(trim($reason), 0, 300);
    if ($reason === '') throw new VayumaAdminActionException('A reason is required — it goes in the audit log.', 422, 'reason_required');
    $res = $conn->query("SELECT u.id, u.full_name, u.role, s.id AS sub_id, s.plan_id, s.status, s.expires_at
        FROM users u LEFT JOIN user_subscriptions s ON s.user_id = u.id WHERE u.id = $userId LIMIT 1");
    $row = $res ? $res->fetch_assoc() : null;
    if (!$row) throw new VayumaAdminActionException('No account with that id.', 404, 'no_such_user');
    $planId = (int)($row['plan_id'] ?? 0);
    if ($planId < 1) {
        // Fall back to that role's plan, then any active plan, so activation never dies
        // on an account that was created before the plan existed.
        $role = $conn->real_escape_string((string)($row['role'] ?? ''));
        $res = $conn->query("SELECT id FROM subscription_plans WHERE role_key = '$role' AND is_active = 1 LIMIT 1");
        $planId = (int)(($res ? $res->fetch_assoc() : null)['id'] ?? 0);
        if ($planId < 1) {
            $res = $conn->query('SELECT id FROM subscription_plans WHERE is_active = 1 ORDER BY id LIMIT 1');
            $planId = (int)(($res ? $res->fetch_assoc() : null)['id'] ?? 0);
        }
    }
    if ($planId < 1) throw new VayumaAdminActionException('No active subscription plan exists, so nothing can be activated. Create one in Subscriptions first.', 409, 'no_plan');
    if (!$conn->begin_transaction()) throw new VayumaAdminActionException('Transaction unavailable.', 503, 'tx_unavailable');
    try {
        if (empty($row['sub_id'])) {
            // INTERVAL takes an inline integer: a parameter marker inside INTERVAL ? DAY is
            // unreliable on TiDB, and $days is already clamped to 1..730 above.
            $stmt = $conn->prepare("INSERT INTO user_subscriptions (user_id, plan_id, status, starts_at, expires_at)
                VALUES (?, ?, 'active', UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL $days DAY))");
            if (!$stmt) throw new VayumaAdminActionException('The subscription could not be created.', 503, 'sub_failed');
            $stmt->bind_param('ii', $userId, $planId);
            if (!$stmt->execute()) throw new VayumaAdminActionException('The subscription could not be created: ' . $stmt->error, 503, 'sub_failed');
            $stmt->close();
        } else {
            // Extending from now is the safe rule: a member whose paid window has not ended
            // must not lose the remaining days because an operator activated early.
            $res = $conn->query("SELECT expires_at FROM user_subscriptions WHERE id = " . (int)$row['sub_id'] . ' LIMIT 1');
            $current = (string)(($res ? $res->fetch_assoc() : null)['expires_at'] ?? '');
            $fromTs = $current !== '' && $current > gmdate('Y-m-d H:i:s') ? strtotime($current . ' UTC') : time();
            if (!$conn->query('UPDATE user_subscriptions SET plan_id = ' . $planId . ", status = 'active', starts_at = LEAST(starts_at, UTC_TIMESTAMP()), expires_at = '"
                . gmdate('Y-m-d H:i:s', (int)$fromTs + $days * 86400) . "' WHERE id = " . (int)$row['sub_id'])) {
                throw new VayumaAdminActionException('The subscription could not be updated: ' . $conn->error, 503, 'sub_failed');
            }
        }
        vayuma_ac_audit($conn, $actor, 'subscription_activate', 'subscription', (int)($row['sub_id'] ?? $userId),
            'Activated ' . $days . ' days for ' . $row['full_name'] . ' (#' . $userId . ') — ' . $reason,
            ['status' => (string)($row['status'] ?? 'none'), 'expires_at' => (string)($row['expires_at'] ?? '')],
            ['status' => 'active', 'days' => $days, 'plan_id' => $planId]);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
    return ['user_id' => $userId, 'days' => $days, 'plan_id' => $planId, 'status' => 'active'];
}

/** Queue view: the accounts an operator has to act on today. */
function vayuma_ac_subscription_queue($conn, int $limit = 40): array
{
    $limit = max(1, min(100, $limit));
    $res = $conn->query("SELECT s.id, s.user_id, s.status, s.expires_at, s.negotiated_approved,
            u.full_name, u.phone, u.role, pl.stakeholder_name, pl.plan_type,
            (SELECT p.status FROM subscription_payments p WHERE p.user_id = u.id
                ORDER BY p.id DESC LIMIT 1) AS last_payment,
            (SELECT p.result_description FROM subscription_payments p WHERE p.user_id = u.id
                ORDER BY p.id DESC LIMIT 1) AS last_payment_note
        FROM user_subscriptions s
        JOIN users u ON u.id = s.user_id
        LEFT JOIN subscription_plans pl ON pl.id = s.plan_id
        WHERE s.status IN ('payment_due','expired','negotiated_plan')
           OR s.expires_at < UTC_TIMESTAMP()
        ORDER BY s.expires_at IS NULL, s.expires_at ASC LIMIT $limit");
    if (!$res) return [];
    $rows = [];
    while ($r = $res->fetch_assoc()) $rows[] = $r;
    return $rows;
}

// ────────────────────────────────────────────────────────── Marketplace ──────

/**
 * Validate an uploaded produce photo. TiDB holds the bytes; nothing is written to the
 * host's filesystem. Rejected: oversize, non-image, unverified content type.
 */
function vayuma_ac_image_validate(array $file): array
{
    $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error === UPLOAD_ERR_NO_FILE) throw new VayumaAdminActionException('No image was uploaded.', 422, 'no_image');
    if ($error !== UPLOAD_ERR_OK) throw new VayumaAdminActionException('The upload failed (code ' . $error . '). Try a smaller photo.', 422, 'upload_error');
    $size = (int)($file['size'] ?? 0);
    if ($size < 1) throw new VayumaAdminActionException('The uploaded file is empty.', 422, 'empty_file');
    if ($size > VAYUMA_AC_MAX_IMAGE_BYTES) {
        throw new VayumaAdminActionException('That image is ' . number_format($size / 1048576, 1) . ' MB. The limit is 5 MB — a phone photo at normal quality is well under it.', 413, 'too_large');
    }
    $tmp = (string)($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) throw new VayumaAdminActionException('The upload could not be read.', 422, 'unreadable');
    $info = @getimagesize($tmp);
    $mime = function_exists('finfo_file') ? (string)(new finfo(FILEINFO_MIME_TYPE))->file($tmp) : (string)($file['type'] ?? '');
    if ($info === false || !isset(VAYUMA_AC_IMAGE_MIMES[$mime])) {
        throw new VayumaAdminActionException('That file is not a JPEG, PNG or WebP image.', 422, 'bad_image');
    }
    return [
        'bytes' => (string)file_get_contents($tmp),
        'mime' => $mime,
        'size' => $size,
        'sha' => hash('sha256', (string)file_get_contents($tmp)),
        'width' => (int)$info[0],
        'height' => (int)$info[1],
    ];
}

/** Admin-created marketplace listing with its photo stored in TiDB. */
function vayuma_ac_listing_create($conn, int $actor, array $in, ?array $file): array
{
    $farmerId = (int)($in['farmer_user_id'] ?? 0);
    $produce = mb_substr(trim((string)($in['produce_name'] ?? '')), 0, 100);
    $category = mb_substr(trim((string)($in['category'] ?? '')), 0, 100);
    $quantity = (float)($in['quantity'] ?? 0);
    $unit = mb_substr(trim((string)($in['unit'] ?? 'kg')), 0, 30) ?: 'kg';
    $price = (float)($in['price_per_unit'] ?? 0);
    $location = mb_substr(trim((string)($in['location'] ?? '')), 0, 150);
    $description = mb_substr(trim((string)($in['description'] ?? '')), 0, 2000);
    $harvest = trim((string)($in['harvest_date'] ?? ''));
    if ($produce === '') throw new VayumaAdminActionException('The produce name is required.', 422, 'produce_required');
    if ($category === '') throw new VayumaAdminActionException('Pick a category — it is how buyers filter the market.', 422, 'category_required');
    if ($quantity <= 0) throw new VayumaAdminActionException('Quantity must be greater than zero.', 422, 'quantity_bad');
    if ($price <= 0) throw new VayumaAdminActionException('Price per unit must be greater than zero.', 422, 'price_bad');
    if ($location === '') throw new VayumaAdminActionException('A location or county is required.', 422, 'location_required');
    if ($harvest !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $harvest)) {
        throw new VayumaAdminActionException('Harvest date must read YYYY-MM-DD.', 422, 'harvest_bad');
    }
    $who = $farmerId > 0 ? $farmerId : $actor;
    $res = $conn->query("SELECT id, full_name FROM users WHERE id = $who LIMIT 1");
    $farmer = $res ? $res->fetch_assoc() : null;
    if (!$farmer) throw new VayumaAdminActionException('No account with that farmer id.', 404, 'no_such_farmer');
    $image = $file !== null ? vayuma_ac_image_validate($file) : null;
    if (!$conn->begin_transaction()) throw new VayumaAdminActionException('Transaction unavailable.', 503, 'tx_unavailable');
    $listingId = 0;
    try {
        $stmt = $conn->prepare('INSERT INTO produce_listings
            (farmer_id, produce_name, category, quantity, unit, price_per_unit, location, harvest_date, description, image, status)
            VALUES (?,?,?,?,?,?,?,?,?,?,?)');
        if (!$stmt) throw new VayumaAdminActionException('Listings cannot be written on this host: ' . $conn->error, 503, 'listing_unavailable');
        $status = 'available';
        $imageRef = null;
        $harvestOrNull = $harvest !== '' ? $harvest : null;
        $stmt->bind_param('isssdssssss', $who, $produce, $category, $quantity, $unit, $price, $location, $harvestOrNull, $description, $imageRef, $status);
        if (!$stmt->execute()) throw new VayumaAdminActionException('The listing could not be saved: ' . $stmt->error, 503, 'listing_failed');
        $stmt->close();
        $listingId = (int)$conn->insert_id;
        if ($image !== null) {
            $alt = mb_substr(trim((string)($in['alt_text'] ?? '')), 0, 160) ?: $produce;
            $ms = $conn->prepare('INSERT INTO produce_media
                (listing_id, blob_bytes, mime, byte_length, content_sha256, width, height, alt_text, created_by, storage_driver)
                VALUES (?,?,?,?,?,?,?,?,?,?)');
            if (!$ms) throw new VayumaAdminActionException('Media storage is unavailable: ' . $conn->error, 503, 'media_unavailable');
            $driver = 'tidb_blob';
            $ms->bind_param('isbisiiiss', $listingId, $image['bytes'], $image['mime'], $image['size'], $image['sha'],
                $image['width'], $image['height'], $alt, $actor, $driver);
            if (!$ms->execute()) throw new VayumaAdminActionException('The photo could not be stored: ' . $ms->error, 503, 'media_failed');
            $mediaId = (int)$conn->insert_id;
            $ms->close();
            $conn->query("UPDATE produce_listings SET image = 'produce_image.php?id=$mediaId' WHERE id = $listingId");
        }
        vayuma_ac_audit($conn, $actor, 'listing_create', 'listing', $listingId,
            'Added ' . $produce . ' (' . $category . ', ' . rtrim(rtrim(number_format($quantity, 2), '0'), '.') . ' ' . $unit
                . ' @ KES ' . number_format($price, 2) . ') in ' . $location . ' for ' . $farmer['full_name']
                . ($image !== null ? ' with a photo' : ' without a photo'),
            [], ['id' => $listingId, 'farmer_id' => $who, 'image_bytes' => $image['size'] ?? 0]);
        $conn->commit();
    } catch (Throwable $e) {
        if ($listingId > 0) $conn->rollback();
        throw $e;
    }
    return ['id' => $listingId, 'farmer_id' => $who, 'has_image' => $image !== null];
}

/** Produce categories in use, so the Marketplace tab can offer real filters. */
function vayuma_ac_marketplace_state($conn, int $limit = 20): array
{
    $res = $conn->query('SELECT category, COUNT(*) AS n FROM produce_listings WHERE status = "available" GROUP BY category ORDER BY n DESC');
    $categories = [];
    while ($res && ($r = $res->fetch_assoc())) $categories[] = ['category' => (string)$r['category'], 'listings' => (int)$r['n']];
    $recent = [];
    $res = $conn->query("SELECT l.id, l.produce_name, l.category, l.quantity, l.unit, l.price_per_unit, l.location,
            l.status, l.image, l.created_at, u.full_name AS farmer
        FROM produce_listings l LEFT JOIN users u ON u.id = l.farmer_id
        ORDER BY l.id DESC LIMIT " . max(1, min(50, $limit)));
    while ($res && ($r = $res->fetch_assoc())) $recent[] = $r;
    return ['categories' => $categories, 'recent' => $recent];
}

// ─────────────────────────────────────────────────────────── Staff ops ───────

/**
 * One row per staff account: is it flagged, is it online right now, how many farmers has
 * it enrolled, how many of those have claimed their account, and when did it last work.
 * This is the "visible staff onboarding progress per each individual Staff Account" the
 * operator asked for — it used to be impossible to see without running SQL by hand.
 */
function vayuma_ac_staff_ops($conn, int $limit = 60): array
{
    $limit = max(1, min(200, $limit));
    $hasFlags = vayuma_ac_table($conn, 'user_account_flags');
    $flagJoin = $hasFlags ? 'LEFT JOIN user_account_flags f ON f.user_id = u.id' : '';
    $presenceJoin = vayuma_ac_table($conn, 'user_presence')
        ? 'LEFT JOIN user_presence p ON p.user_id = u.id' : '';
    $flagCols = $hasFlags ? 'f.is_staff, f.staff_note' : '0 AS is_staff, NULL AS staff_note';
    // Field staff in practice: the explicitly flagged accounts, everyone who has ever
    // enrolled a farmer, and the three roles that work the field. 'agronomist' is kept
    // because older accounts use it even though it is not in the sign-up role list.
    $roleMarks = "'extension_officer','veterinary_officer','government_officer','agronomist'";
    $staffTest = $hasFlags
        ? "f.is_staff = 1 OR u.id IN (SELECT DISTINCT onboarded_by_user_id FROM onboarding_records) OR u.role IN ($roleMarks)"
        : "u.id IN (SELECT DISTINCT onboarded_by_user_id FROM onboarding_records) OR u.role IN ($roleMarks)";
    $sql = "SELECT u.id, u.full_name, u.phone, u.role, $flagCols,
            " . ($presenceJoin !== '' ? 'p.last_seen' : 'NULL') . " AS last_seen,
            (SELECT COUNT(*) FROM onboarding_records r WHERE r.onboarded_by_user_id = u.id) AS enrolled,
            (SELECT COUNT(*) FROM onboarding_records r WHERE r.onboarded_by_user_id = u.id AND r.claimed_by_user_id IS NOT NULL) AS claimed,
            (SELECT MAX(r.created_at) FROM onboarding_records r WHERE r.onboarded_by_user_id = u.id) AS last_enrolment_at
        FROM users u
        $flagJoin
        $presenceJoin
        WHERE $staffTest
        ORDER BY last_seen IS NULL, last_seen DESC, u.id DESC
        LIMIT $limit";
    $res = $conn->query($sql);
    if (!$res) return [];
    $rows = [];
    while ($r = $res->fetch_assoc()) {
        $enrolled = (int)($r['enrolled'] ?? 0);
        $claimed = (int)($r['claimed'] ?? 0);
        $seenTs = empty($r['last_seen']) ? 0 : (strtotime((string)$r['last_seen'] . ' UTC') ?: 0);
        $rows[] = [
            'id' => (int)$r['id'],
            'name' => (string)$r['full_name'],
            'phone' => (string)($r['phone'] ?? ''),
            'role' => (string)($r['role'] ?? ''),
            'is_staff' => (int)($r['is_staff'] ?? 0),
            'staff_note' => (string)($r['staff_note'] ?? ''),
            'online' => $seenTs > 0 && (time() - $seenTs) < 300,
            'last_seen' => $r['last_seen'] ?? null,
            'enrolled' => $enrolled,
            'claimed' => $claimed,
            'claim_rate' => $enrolled > 0 ? (int)round(100 * $claimed / $enrolled) : 0,
            'last_enrolment_at' => $r['last_enrolment_at'] ?? null,
            'is_site_admin' => vayuma_account_is_site_admin((int)$r['id']),
        ];
    }
    return $rows;
}

/** Member presence, grouped so the Community tab can say who is on right now. */
function vayuma_ac_presence($conn, int $minutes = 5, int $limit = 40): array
{
    $minutes = max(1, min(120, $minutes));
    $limit = max(1, min(100, $limit));
    if (!vayuma_ac_table($conn, 'user_presence')) return ['window_minutes' => $minutes, 'online' => 0, 'people' => []];
    $hasFlags = vayuma_ac_table($conn, 'user_account_flags');
    $staffCol = $hasFlags ? 'f.is_staff' : '0';
    $flagJoin = $hasFlags ? 'LEFT JOIN user_account_flags f ON f.user_id = u.id' : '';
    $res = $conn->query("SELECT p.user_id, p.last_seen, u.full_name, u.role, $staffCol AS is_staff
        FROM user_presence p
        JOIN users u ON u.id = p.user_id
        $flagJoin
        WHERE p.last_seen >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL $minutes MINUTE)
        ORDER BY p.last_seen DESC LIMIT $limit");
    $people = [];
    while ($res && ($r = $res->fetch_assoc())) {
        $people[] = [
            'id' => (int)$r['user_id'],
            'name' => (string)($r['full_name'] ?? ''),
            'role' => (string)($r['role'] ?? ''),
            'is_staff' => (int)($r['is_staff'] ?? 0),
            'last_seen' => (string)$r['last_seen'],
        ];
    }
    $res = $conn->query("SELECT COUNT(DISTINCT user_id) AS n FROM user_presence
        WHERE last_seen >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL $minutes MINUTE)");
    return ['window_minutes' => $minutes, 'online' => (int)(($res ? $res->fetch_assoc() : null)['n'] ?? 0), 'people' => $people];
}

/** Recent console actions, newest first — the operator's undo reference. */
function vayuma_ac_recent_actions($conn, int $limit = 20): array
{
    $limit = max(1, min(100, $limit));
    if (!vayuma_ac_table($conn, 'admin_console_audit')) return [];
    $res = $conn->query("SELECT id, actor_user_id, actor_name, action, subject_type, subject_id, summary, created_at
        FROM admin_console_audit ORDER BY id DESC LIMIT $limit");
    $rows = [];
    while ($res && ($r = $res->fetch_assoc())) $rows[] = $r;
    return $rows;
}
