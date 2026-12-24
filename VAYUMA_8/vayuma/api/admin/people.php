<?php
/**
 * VAYUMA Admin — People (Control Room console, 2026-12-22).
 *
 * GET  ?q=search&limit=25&offset=0   → {ok,data:{people:[…]}}
 * GET  ?id=123                       → {ok,data:{person:{…everything one account touches}}}
 * POST action=edit        {id, full_name, phone, email, role}
 * POST action=note        {id, admin_note}
 * POST action=staff       {id, is_staff:0|1, staff_note}
 * POST action=deactivate  {id, reason}
 * POST action=reactivate  {id}
 * POST action=merge       {from_id, to_id, confirm:'<from_id>'}
 * POST action=delete      {id, confirm:'<id>', delete_record:0|1}
 *
 * The operator asked to be able to edit ANY account, change its category, set it as Staff
 * or a normal account, and delete or merge duplicates. Deactivation reuses the same
 * mechanism Staff Access uses — the stored password hash is prefixed, which blocks sign-in
 * AND ends open sessions, so no separate "status" column has to be trusted to stay in sync.
 */
require_once __DIR__ . '/../../../includes/admin_console_api.php';

vayuma_ac_api_headers();
$conn->set_charset('utf8mb4');
$in = vayuma_ac_input();

$next = '';
try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        $actor = vayuma_ac_api_require_read();
        if (!empty($in['id'])) {
            vayuma_ac_api_out(200, ['ok' => true, 'data' => ['person' => vayuma_ac_person($conn, (int)$in['id'])]]);
        }
        if (!empty($in['recent'])) {
            vayuma_ac_api_out(200, ['ok' => true, 'data' => ['actions' => vayuma_ac_recent_actions($conn, (int)($in['limit'] ?? 20))]]);
        }
        $people = vayuma_ac_people($conn, (string)($in['q'] ?? ''), (int)($in['limit'] ?? 25), (int)($in['offset'] ?? 0));
        $presence = vayuma_ac_presence($conn, 5, 40);
        vayuma_ac_api_out(200, ['ok' => true, 'data' => ['people' => $people, 'online' => $presence['online'], 'online_people' => $presence['people']]]);
    }

    $actor = vayuma_ac_api_require_post();
$next = vayuma_ac_api_next($in);
    if (!vayuma_account_admin_schema_ready($conn)) {
        throw new VayumaAdminActionException(
            'The admin tables are missing on this host. Run database/migrations/2026_12_staff_account_admin.sql and database/migrations/2026_12_22_admin_console.sql, then reload.',
            503, 'migrate_required');
    }
    $action = (string)($in['action'] ?? '');
    $targetId = (int)($in['id'] ?? $in['user_id'] ?? 0);

    if ($action === 'edit') {
        $out = vayuma_ac_person_update($conn, $actor, $targetId, $in);
        vayuma_ac_api_finish(200, ['ok' => true, 'data' => $out + ['message' => 'Account saved.']], $next);
    }
    if ($action === 'note') {
        $note = mb_substr(trim((string)($in['admin_note'] ?? '')), 0, 255);
        if ($targetId < 1) throw new VayumaAdminActionException('Pick an account first.', 400, 'no_target');
        vayuma_account_set_flags($conn, $targetId, $actor, ['admin_note' => $note]);
        if (!vayuma_ac_table($conn, 'admin_console_audit')) throw new VayumaAdminActionException('The audit log table is missing.', 503, 'audit_unavailable');
        $conn->begin_transaction();
        try {
            vayuma_ac_audit($conn, $actor, 'account_note', 'user', $targetId, 'Saved an admin note on #' . $targetId, [], ['admin_note' => $note]);
            $conn->commit();
        } catch (Throwable $e) { $conn->rollback(); throw $e; }
        vayuma_ac_api_finish(200, ['ok' => true, 'data' => ['message' => 'Note saved.']], $next);
    }
    if ($action === 'staff') {
        $out = vayuma_ac_staff_set($conn, $actor, $targetId, !empty($in['is_staff']), (string)($in['staff_note'] ?? ''));
        vayuma_ac_api_finish(200, ['ok' => true, 'data' => $out + ['message' => $out['is_staff']
            ? 'Staff access granted. They still need the admin passphrase to reach Admin.'
            : 'Staff access revoked.']], $next);

    }
    if ($action === 'deactivate' || $action === 'reactivate') {
        if ($targetId < 1) throw new VayumaAdminActionException('Pick an account first.', 400, 'no_target');
        if ($targetId === $actor) throw new VayumaAdminActionException('You cannot deactivate the account you are signed in with.', 409, 'self_account');
        if (vayuma_account_is_site_admin($targetId)) throw new VayumaAdminActionException('Site administrators cannot be deactivated from the console.', 409, 'protected_account');
        $res = $conn->query("SELECT id, full_name, password FROM users WHERE id = $targetId LIMIT 1");
        $target = $res ? $res->fetch_assoc() : null;
        if (!$target) throw new VayumaAdminActionException('No account with that id.', 404, 'no_such_user');
        $reason = mb_substr(trim((string)($in['reason'] ?? '')), 0, 255);
        if ($action === 'deactivate' && $reason === '') {
            throw new VayumaAdminActionException('Say why — the reason is stored with the action.', 422, 'reason_required');
        }
        $newHash = $action === 'deactivate'
            ? vayuma_account_lock_hash((string)$target['password'])
            : vayuma_account_unlock_hash((string)$target['password']);
        $stmt = $conn->prepare('UPDATE users SET password = ? WHERE id = ?');
        if (!$stmt) throw new VayumaAdminActionException('The account could not be updated: ' . $conn->error, 503, 'update_failed');
        $stmt->bind_param('si', $newHash, $targetId);
        if (!$stmt->execute()) throw new VayumaAdminActionException('The account could not be updated: ' . $stmt->error, 503, 'update_failed');
        $stmt->close();
        vayuma_account_set_flags($conn, $targetId, $actor, ['deactivated_reason' => $action === 'deactivate' ? $reason : '']);
        $conn->begin_transaction();
        try {
            vayuma_ac_audit($conn, $actor, 'account_' . $action, 'user', $targetId,
                ($action === 'deactivate' ? 'Deactivated ' : 'Reactivated ') . $target['full_name'] . ' (#' . $targetId . ')'
                    . ($reason !== '' ? ' — ' . $reason : ''));
            $conn->commit();
        } catch (Throwable $e) { $conn->rollback(); throw $e; }
        // Ending sessions immediately: a deactivated person must not keep working in a tab.
        if ($action === 'deactivate') {
            $conn->query("DELETE FROM user_presence WHERE user_id = $targetId");
        }
        vayuma_ac_api_finish(200, ['ok' => true, 'data' => ['message' => $action === 'deactivate'
            ? 'Account deactivated: sign-in is blocked and open sessions are ended.'
            : 'Account reactivated: their own password works again.']], $next);
    }
    if ($action === 'merge') {
        $out = vayuma_ac_merge($conn, $actor, (int)($in['from_id'] ?? 0), (int)($in['to_id'] ?? 0), (string)($in['confirm'] ?? ''));
        vayuma_ac_api_finish(200, ['ok' => true, 'data' => $out + ['message' => 'Merged. The source account is deactivated, not deleted, so the change is traceable.']], $next);
    }
    if ($action === 'delete') {
        $targetId = (int)($in['id'] ?? 0);
        if ((string)($in['confirm'] ?? '') !== (string)$targetId) {
            throw new VayumaAdminActionException('Type the account id (' . $targetId . ') to confirm permanent deletion.', 428, 'confirm_required');
        }
        if (vayuma_account_is_site_admin($targetId)) throw new VayumaAdminActionException('Site administrators cannot be deleted.', 409, 'protected_account');
        $res = $conn->query("SELECT id, full_name, is_test FROM users WHERE id = $targetId LIMIT 1");
        $target = $res ? $res->fetch_assoc() : null;
        if (!$target) throw new VayumaAdminActionException('No account with that id.', 404, 'no_such_user');
        $flags = $conn->query("SELECT is_test FROM user_account_flags WHERE user_id = $targetId LIMIT 1");
        $flagged = (int)(($flags ? $flags->fetch_assoc() : null)['is_test'] ?? 0);
        $blockers = vayuma_account_delete_blockers($conn, $targetId);
        // Deletion stays honest: real accounts with money or orders attached are refused.
        if ($blockers && !$flagged) {
            throw new VayumaAdminActionException('This account has: ' . implode(', ', $blockers)
                . '. Merge it instead, or flag it as a test account first.', 409, 'delete_blocked');
        }
        $conn->begin_transaction();
        try {
            $before = ['id' => $targetId, 'full_name' => (string)$target['full_name'], 'blockers' => $blockers];
            vayuma_account_delete_user($conn, $targetId, !empty($in['delete_record']));
            vayuma_ac_audit($conn, $actor, 'account_delete', 'user', $targetId,
                'Deleted account #' . $targetId . ' (' . (string)$target['full_name'] . ')'
                    . ($blockers ? ' with items: ' . implode(', ', $blockers) : ''), $before, ['deleted' => true]);
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            throw $e;
        }
        vayuma_ac_api_finish(200, ['ok' => true, 'data' => ['message' => 'Account deleted permanently. The audit entry survives.']], $next);
    }
    throw new VayumaAdminActionException('Unknown action: ' . $action, 400, 'unknown_action');
} catch (Throwable $e) {
    vayuma_ac_api_fail($e, $next);
}
