<?php
require_once __DIR__ . '/farmer_hub_intelligence.php';
require_once __DIR__ . '/../includes/sync_idempotency.php';
require_once __DIR__ . '/../includes/farm_workspace.php';
/**
 * VAYUMA — Crop growth-stage service (single write path).
 *
 * Every crop-stage write and every crop-lock check goes through this file:
 * the Crops page, auth/update_farm_crops.php, api/field_action.php, the
 * farmer dashboard advance, and the farm-setup reconciliation writers.
 *
 * Stage model (matches vayuma_fh_stages(), the Intelligence Engine's model):
 *   crops:     land_prep, planting, emergence, vegetative, flowering,
 *              grain_fill, harvest, post_harvest
 *   livestock: young, growing, producing, sold_closed
 *
 * Rules:
 * - A stage write must be valid for the crop type.
 * - Before planting, a stage may move only one step at a time.
 * - expected_stage (optimistic concurrency): when supplied, the write only
 *   applies if the stored stage still equals it. Otherwise 409 with the
 *   stored stage. Stale or queued writes are never applied silently.
 * - A locked crop (stage_locked_at set) rejects every manual stage change,
 *   every removal, and every planting/establishment date change.
 *   Locking is per crop and is never automatic.
 * - The farm must be owned by the user and active.
 * - Transactions: one row, SELECT ... FOR UPDATE, rollback on any failure.
 *   Transaction conflicts are reported as 409 (retry), other failures as 500.
 * - Schema: the lock columns are created by the versioned migration
 *   database/migrations/2026_12_crop_stage_lock.sql (run by scripts/auto_migrate.php).
 *   This file never runs DDL. It only reads the columns' presence.
 */

if (!function_exists('vayuma_crop_stage_lock_columns_ready')) {
    /** Read-only check: has the lock migration been applied? Cached per request. */
    function vayuma_crop_stage_lock_columns_ready($conn): bool
    {
        static $ready = null;
        if ($ready !== null) return $ready;
        try {
            $res = $conn->query("SELECT COUNT(*) AS n FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'farm_crops' AND column_name IN ('stage_locked_at', 'stage_locked_by')");
            $row = $res ? $res->fetch_assoc() : null;
            $ready = (int)($row['n'] ?? 0) === 2;
        } catch (Throwable $e) {
            error_log('VAYUMA crop lock column check failed: ' . get_class($e));
            $ready = false;
        }
        return $ready;
    }
}

if (!function_exists('vayuma_crop_stage_lock_select')) {
    /** Extra SELECT column list fragment for the lock flag ('' until migrated). */
    function vayuma_crop_stage_lock_select($conn): string
    {
        return vayuma_crop_stage_lock_columns_ready($conn) ? ', stage_locked_at' : '';
    }
}

if (!function_exists('vayuma_crop_stage_allowed_keys')) {
    /** Canonical stage keys for a crop record (livestock keep their own four). */
    function vayuma_crop_stage_allowed_keys(array $crop): array
    {
        if ((string)($crop['crop_category'] ?? '') === 'livestock') {
            return ['young', 'growing', 'producing', 'sold_closed'];
        }
        return array_column(vayuma_fh_stages(), 'key');
    }
}

if (!function_exists('vayuma_crop_stage_validate')) {
    /**
     * Pure rule check. Returns null when the move is allowed, otherwise a
     * farmer-facing error string. $today is 'Y-m-d'.
     */
    function vayuma_crop_stage_validate(array $crop, string $stage, string $today): ?string
    {
        $allowed = vayuma_crop_stage_allowed_keys($crop);
        if (!in_array($stage, $allowed, true)) {
            return 'Choose a valid crop stage.';
        }
        if ((string)($crop['crop_category'] ?? '') === 'livestock') {
            return null;
        }
        $planted = !empty($crop['planting_date']) && (string)$crop['planting_date'] <= $today;
        if ($planted) {
            return null;
        }
        $current = (string)($crop['current_stage'] ?? '');
        $currentIndex = vayuma_fh_stage_index($current !== '' ? $current : null) ?? 0;
        $targetIndex = (int)array_search($stage, $allowed, true);
        if (abs($targetIndex - $currentIndex) > 1) {
            return 'Before planting, a stage can only move one step at a time.';
        }
        return null;
    }
}

if (!function_exists('vayuma_crop_lock_reconcile_error')) {
    /**
     * Pure policy for farm-setup reconciliation and removal. Returns a
     * farmer-facing error when a locked crop would be removed or re-dated,
     * otherwise null.
     */
    function vayuma_crop_lock_reconcile_error(string $cropName, bool $locked, bool $removed, bool $anchorChanged): ?string
    {
        if (!$locked) return null;
        $name = $cropName !== '' ? $cropName : 'This crop';
        if ($removed) {
            return $name . ' is locked at its current growth stage, so it cannot be removed here. Contact the VAYUMA Administrator for changes.';
        }
        if ($anchorChanged) {
            return $name . ' is locked, so its planting or establishment date cannot be changed here. Contact the VAYUMA Administrator for changes.';
        }
        return null;
    }
}

if (!function_exists('vayuma_crop_anchor_changed')) {
    /** Pure: did the planting or establishment date change? Null and '' are equal. */
    function vayuma_crop_anchor_changed(?string $oldPlanting, ?string $oldEstablishment, ?string $newPlanting, ?string $newEstablishment): bool
    {
        return (string)($oldPlanting ?? '') !== (string)($newPlanting ?? '')
            || (string)($oldEstablishment ?? '') !== (string)($newEstablishment ?? '');
    }
}

if (!function_exists('vayuma_crop_stage_is_conflict')) {
    /**
     * Pure: is this exception a database transaction conflict (safe to retry)
     * rather than an unexpected server error? Codes: MySQL 1205 lock wait
     * timeout, 1213 deadlock; TiDB 9007 write conflict. The deployed TiDB
     * mode is not verified from this repository (see the audit notes).
     */
    function vayuma_crop_stage_is_conflict(Throwable $e): bool
    {
        if (in_array((int)$e->getCode(), [1205, 1213, 9007], true)) return true;
        return (bool)preg_match('/write conflict|deadlock|lock wait timeout/i', $e->getMessage());
    }
}

if (!function_exists('vayuma_crop_stage_load_owned')) {
    /**
     * Loads one crop the user owns on an ACTIVE farm. Returns the crop row or
     * null. The join enforces ownership and farm status on every call.
     */
    function vayuma_crop_stage_load_owned($conn, int $userId, int $cropId, bool $forUpdate): ?array
    {
        $cols = 'fc.*';
        $sql = 'SELECT ' . $cols . ' FROM farm_crops fc INNER JOIN farms f ON f.id = fc.farm_id '
             . "WHERE fc.id = ? AND f.user_id = ? AND f.status = 'active' LIMIT 1" . ($forUpdate ? ' FOR UPDATE' : '');
        $stmt = $conn->prepare($sql);
        if (!$stmt) throw new RuntimeException('crop lookup unavailable');
        $stmt->bind_param('ii', $cropId, $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
        return is_array($row) ? $row : null;
    }
}

if (!function_exists('vayuma_crop_stage_set')) {
    /**
     * Persist one farmer-confirmed stage. Returns:
     *   ['ok'=>true,'status'=>200,'stage'=>...,'replayed'=>bool]
     *   ['ok'=>false,'status'=>int,'error'=>string,'stage'=>?string,'retryable'=>bool]
     * Status: 404 not found / not owned / farm inactive, 409 stale (not retryable)
     * or transaction conflict (retryable), 422 invalid or key reused for another
     * change, 423 locked, 503 idempotency migration not applied, 500 unexpected.
     *
     * With $idemKey, the stage change and its idempotency record commit or roll
     * back together. An identical replay returns the original result; a key reused
     * for a different operation is refused.
     */
    function vayuma_crop_stage_set($conn, int $userId, int $cropId, string $stage, ?string $expectedStage, string $today, ?string $idemKey = null): array
    {
        if ($idemKey !== null && !vayuma_sync_ready($conn)) {
            return ['ok' => false, 'status' => 503, 'error' => 'Saving is not available until the database update has run. Contact the VAYUMA Administrator.', 'stage' => null, 'retryable' => false];
        }
        $fingerprint = vayuma_sync_fingerprint(['op' => 'set_stage', 'crop' => $cropId, 'stage' => $stage, 'expected' => $expectedStage]);
        try {
            if (!$conn->begin_transaction()) throw new RuntimeException('no transaction');
            if ($idemKey !== null) {
                $claim = vayuma_sync_claim($conn, $userId, $idemKey, 'stage:set_stage', $fingerprint);
                if ($claim['state'] === 'reused') {
                    $conn->rollback();
                    return ['ok' => false, 'status' => 422, 'error' => 'This saved change conflicts with an earlier one and was not applied. Refresh the page to see the current stage.', 'stage' => null, 'retryable' => false];
                }
                if ($claim['state'] === 'replay') {
                    $conn->rollback();
                    $done = is_array($claim['result']) ? $claim['result'] : [];
                    return ['ok' => true, 'status' => 200, 'stage' => $done['stage'] ?? null, 'replayed' => true, 'retryable' => false];
                }
            }
            $crop = vayuma_crop_stage_load_owned($conn, $userId, $cropId, true);
            if ($crop === null) {
                $conn->rollback();
                return ['ok' => false, 'status' => 404, 'error' => 'That crop was not found on an active farm of your account.', 'stage' => null, 'retryable' => false];
            }
            $stored = (string)($crop['current_stage'] ?? '');
            if (!empty($crop['stage_locked_at'])) {
                $conn->rollback();
                return ['ok' => false, 'status' => 423, 'error' => 'This crop\'s growth stage is locked. Manual stage changes are turned off. Contact the VAYUMA Administrator for changes.', 'stage' => $stored, 'retryable' => false];
            }
            if ($expectedStage !== null && $expectedStage !== $stored) {
                $conn->rollback();
                return ['ok' => false, 'status' => 409, 'error' => 'This crop was updated elsewhere. The latest saved stage is shown and your change was not applied.', 'stage' => $stored, 'retryable' => false];
            }
            $err = vayuma_crop_stage_validate($crop, $stage, $today);
            if ($err !== null) {
                $conn->rollback();
                return ['ok' => false, 'status' => 422, 'error' => $err, 'stage' => $stored, 'retryable' => false];
            }
            $upd = $conn->prepare('UPDATE farm_crops SET current_stage = ?, stage_updated_at = NOW() WHERE id = ?');
            if (!$upd) throw new RuntimeException('stage update unavailable');
            $upd->bind_param('si', $stage, $cropId);
            $ok = $upd->execute();
            $upd->close();
            if (!$ok) throw new RuntimeException('stage update failed');
            if ($idemKey !== null) vayuma_sync_finish($conn, $userId, $idemKey, ['stage' => $stage]);
            // Audit row is part of the same change: it commits or rolls back with it.
            vayuma_farm_activity_log($conn, (int)$crop['farm_id'], $userId, 'crop_stage_updated', 'Stage set manually: ' . (string)$crop['crop_name'] . ' moved to ' . $stage);
            $conn->commit();
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            if (vayuma_crop_stage_is_conflict($e) || (int)$e->getCode() === 1062) {
                // Nothing was applied: the farmer's change can be retried safely.
                error_log('VAYUMA crop stage save conflict: ' . get_class($e));
                return ['ok' => false, 'status' => 409, 'error' => 'This crop was being changed at the same time. Your change was not saved. Try again.', 'stage' => null, 'retryable' => true];
            }
            error_log('VAYUMA crop stage save failed: ' . get_class($e));
            return ['ok' => false, 'status' => 500, 'error' => 'The stage could not be saved. Your previous stage is unchanged. Please try again.', 'stage' => null, 'retryable' => false];
        }
        return ['ok' => true, 'status' => 200, 'stage' => $stage, 'replayed' => false, 'retryable' => false];
    }
}

if (!function_exists('vayuma_crop_stage_lock')) {
    /**
     * Explicit, audited lock of the crop's current stage. Idempotent: locking
     * an already-locked crop succeeds without changing anything.
     */
    function vayuma_crop_stage_lock($conn, int $userId, int $cropId): array
    {
        if (!vayuma_crop_stage_lock_columns_ready($conn)) {
            return ['ok' => false, 'status' => 503, 'error' => 'Stage locking is not available until the database update has run. Contact the VAYUMA Administrator.'];
        }
        try {
            if (!$conn->begin_transaction()) throw new RuntimeException('no transaction');
            $crop = vayuma_crop_stage_load_owned($conn, $userId, $cropId, true);
            if ($crop === null) {
                $conn->rollback();
                return ['ok' => false, 'status' => 404, 'error' => 'That crop was not found on an active farm of your account.'];
            }
            if (!empty($crop['stage_locked_at'])) {
                $conn->rollback();
                return ['ok' => true, 'status' => 200, 'stage' => (string)$crop['current_stage'], 'already' => true];
            }
            $stage = (string)($crop['current_stage'] ?? '');
            if ($stage === '' || !in_array($stage, vayuma_crop_stage_allowed_keys($crop), true)) {
                $conn->rollback();
                return ['ok' => false, 'status' => 422, 'error' => 'Save the current growth stage before locking it.'];
            }
            $upd = $conn->prepare('UPDATE farm_crops SET stage_locked_at = NOW(), stage_locked_by = ? WHERE id = ? AND stage_locked_at IS NULL');
            if (!$upd) throw new RuntimeException('lock unavailable');
            $upd->bind_param('ii', $userId, $cropId);
            $ok = $upd->execute();
            $upd->close();
            if (!$ok) throw new RuntimeException('lock failed');
            $conn->commit();
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            if (vayuma_crop_stage_is_conflict($e)) {
                return ['ok' => false, 'status' => 409, 'error' => 'The crop was being changed at the same time. The lock was not saved. Try again.'];
            }
            error_log('VAYUMA crop stage lock failed: ' . get_class($e));
            return ['ok' => false, 'status' => 500, 'error' => 'The lock could not be saved. Please try again.'];
        }
        vayuma_farm_activity_log($conn, (int)$crop['farm_id'], $userId, 'crop_stage_locked', 'Stage locked: ' . (string)$crop['crop_name'] . ' at ' . $stage . ' (manual changes turned off)');
        return ['ok' => true, 'status' => 200, 'stage' => $stage, 'already' => false];
    }
}

if (!function_exists('vayuma_crop_stage_clear')) {
    /**
     * Clears the saved stage so the crop follows its planting dates again.
     * Refused for locked crops (the lock is only lifted by the Administrator).
     */
    function vayuma_crop_stage_clear($conn, int $userId, int $cropId): array
    {
        try {
            if (!$conn->begin_transaction()) throw new RuntimeException('no transaction');
            $crop = vayuma_crop_stage_load_owned($conn, $userId, $cropId, true);
            if ($crop === null) {
                $conn->rollback();
                return ['ok' => false, 'status' => 404, 'error' => 'That crop was not found on an active farm of your account.', 'stage' => null];
            }
            if (!empty($crop['stage_locked_at'])) {
                $conn->rollback();
                return ['ok' => false, 'status' => 423, 'error' => $crop['crop_name'] . ' is locked at its growth stage. Contact the VAYUMA Administrator for changes.', 'stage' => (string)($crop['current_stage'] ?? '')];
            }
            $upd = $conn->prepare('UPDATE farm_crops SET current_stage = NULL, stage_updated_at = NULL WHERE id = ?');
            if (!$upd) throw new RuntimeException('stage update unavailable');
            $upd->bind_param('i', $cropId);
            $ok = $upd->execute();
            $upd->close();
            if (!$ok) throw new RuntimeException('stage clear failed');
            $conn->commit();
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            if (vayuma_crop_stage_is_conflict($e)) {
                return ['ok' => false, 'status' => 409, 'error' => 'The crop was being changed at the same time. Try again.', 'stage' => null];
            }
            error_log('VAYUMA crop stage clear failed: ' . get_class($e));
            return ['ok' => false, 'status' => 500, 'error' => 'The change could not be saved. Please try again.', 'stage' => null];
        }
        vayuma_farm_activity_log($conn, (int)$crop['farm_id'], $userId, 'crop_stage_cleared', 'Saved stage cleared for ' . (string)$crop['crop_name'] . '; it follows planting dates again');
        return ['ok' => true, 'status' => 200, 'stage' => null];
    }
}
