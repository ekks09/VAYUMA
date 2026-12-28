<?php
/**
 * VAYUMA — Crop growth-stage service (single write path).
 *
 * Both the form handler (auth/update_farm_crops.php) and the offline/AJAX
 * endpoint (api/field_action.php) call these functions, so validation, the
 * lock rule and the audit trail cannot drift apart.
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
 *   applies if the stored stage still equals it. Stale or duplicate requests
 *   get HTTP 409 and the current stored stage, never a silent overwrite.
 * - A locked crop (stage_locked_at set) rejects every manual stage change.
 *   Locking is per crop and is never automatic.
 * - Each write is one transaction on one row (SELECT ... FOR UPDATE), and it
 *   is scoped to the farm and owner it names, so one crop cannot change another.
 */

if (!function_exists('vayuma_crop_stage_ensure_columns')) {
    /** Adds the lock columns when missing (additive, never destructive). */
    function vayuma_crop_stage_ensure_columns($conn): void
    {
        static $done = false;
        if ($done) return;
        try {
            $res = $conn->query('SHOW COLUMNS FROM farm_crops');
            if (!$res) return;
            $have = [];
            while ($row = $res->fetch_assoc()) $have[strtolower((string)($row['Field'] ?? ''))] = true;
            if (!isset($have['stage_locked_at'])) $conn->query('ALTER TABLE farm_crops ADD COLUMN `stage_locked_at` DATETIME NULL');
            if (!isset($have['stage_locked_by'])) $conn->query('ALTER TABLE farm_crops ADD COLUMN `stage_locked_by` INT NULL');
            $done = true;
        } catch (Throwable $e) {
            error_log('VAYUMA crop stage lock columns unavailable: ' . get_class($e));
        }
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

if (!function_exists('vayuma_crop_stage_load_owned')) {
    /**
     * Loads one crop the user owns, optionally locking the row. Returns the
     * crop row or null. The farm join guarantees ownership.
     */
    function vayuma_crop_stage_load_owned($conn, int $userId, int $cropId, bool $forUpdate): ?array
    {
        $sql = 'SELECT fc.* FROM farm_crops fc INNER JOIN farms f ON f.id = fc.farm_id '
             . 'WHERE fc.id = ? AND f.user_id = ? LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : '');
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
     *   ['ok'=>true,'stage'=>..., 'replayed'=>false]
     *   ['ok'=>false,'status'=>int,'error'=>string,'stage'=>?string]
     * Status: 404 not found, 409 stale expected stage, 422 invalid, 423 locked, 500 failure.
     */
    function vayuma_crop_stage_set($conn, int $userId, int $cropId, string $stage, ?string $expectedStage, string $today): array
    {
        vayuma_crop_stage_ensure_columns($conn);
        try {
            if (!$conn->begin_transaction()) throw new RuntimeException('no transaction');
            $crop = vayuma_crop_stage_load_owned($conn, $userId, $cropId, true);
            if ($crop === null) {
                $conn->rollback();
                return ['ok' => false, 'status' => 404, 'error' => 'That crop was not found on your account.', 'stage' => null];
            }
            $stored = (string)($crop['current_stage'] ?? '');
            if (!empty($crop['stage_locked_at'])) {
                $conn->rollback();
                return ['ok' => false, 'status' => 423, 'error' => 'This crop\'s growth stage is locked. VAYUMA Agricultural Intelligence manages it. Contact the VAYUMA Administrator for changes.', 'stage' => $stored];
            }
            if ($expectedStage !== null && $expectedStage !== $stored) {
                $conn->rollback();
                return ['ok' => false, 'status' => 409, 'error' => 'This crop was updated elsewhere. The latest stage is shown.', 'stage' => $stored];
            }
            $err = vayuma_crop_stage_validate($crop, $stage, $today);
            if ($err !== null) {
                $conn->rollback();
                return ['ok' => false, 'status' => 422, 'error' => $err, 'stage' => $stored];
            }
            $upd = $conn->prepare('UPDATE farm_crops SET current_stage = ?, stage_updated_at = NOW() WHERE id = ?');
            if (!$upd) throw new RuntimeException('stage update unavailable');
            $upd->bind_param('si', $stage, $cropId);
            $ok = $upd->execute();
            $upd->close();
            if (!$ok) throw new RuntimeException('stage update failed');
            $conn->commit();
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            error_log('VAYUMA crop stage save failed: ' . get_class($e));
            return ['ok' => false, 'status' => 500, 'error' => 'The stage could not be saved. Your previous stage is unchanged. Please try again.', 'stage' => null];
        }
        vayuma_farm_activity_log($conn, (int)$crop['farm_id'], $userId, 'crop_stage_updated', (string)$crop['crop_name'] . ' moved to ' . $stage);
        return ['ok' => true, 'status' => 200, 'stage' => $stage, 'replayed' => false];
    }
}

if (!function_exists('vayuma_crop_stage_lock')) {
    /**
     * Explicit, audited lock of the crop's current stage. Idempotent: locking
     * an already-locked crop succeeds without changing anything.
     */
    function vayuma_crop_stage_lock($conn, int $userId, int $cropId): array
    {
        vayuma_crop_stage_ensure_columns($conn);
        try {
            if (!$conn->begin_transaction()) throw new RuntimeException('no transaction');
            $crop = vayuma_crop_stage_load_owned($conn, $userId, $cropId, true);
            if ($crop === null) {
                $conn->rollback();
                return ['ok' => false, 'status' => 404, 'error' => 'That crop was not found on your account.'];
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
            error_log('VAYUMA crop stage lock failed: ' . get_class($e));
            return ['ok' => false, 'status' => 500, 'error' => 'The lock could not be saved. Please try again.'];
        }
        vayuma_farm_activity_log($conn, (int)$crop['farm_id'], $userId, 'crop_stage_locked', (string)$crop['crop_name'] . ' locked at ' . $stage . ' (VAYUMA manages stage progression)');
        return ['ok' => true, 'status' => 200, 'stage' => $stage, 'already' => false];
    }
}
