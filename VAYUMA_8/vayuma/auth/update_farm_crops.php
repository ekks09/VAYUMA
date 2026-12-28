<?php
/**
 * VAYUMA — Enterprise (crop/livestock) management handler (Step 2).
 * Add / remove / set primary on an OWNED farm. Uses the existing controlled
 * catalogue (no second crop model). Duplicate records for the same farm are
 * prevented server-side. Removals touch only the enterprise row.
 */
session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/farm_setup_catalogue.php';
require_once __DIR__ . '/../includes/farm_workspace.php';
require_once __DIR__ . '/../lib/farm_season.php';
require_once __DIR__ . '/../lib/farmer_hub_intelligence.php';
require_once __DIR__ . '/../lib/crop_stage_service.php';
require_once __DIR__ . '/../includes/dashboard_sync.php';
require_once __DIR__ . '/../includes/sync_idempotency.php';

/* JSON mode: the Crops page fetch and the offline queue replay both ask for
   JSON. Their outcome is then explicit (ok / 401 / 403 / 409 / 422 / 423),
   never a redirect that a client could mistake for success. */
$wantsJson = stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false
    || (string)($_SERVER['HTTP_X_VAYUMA_OFFLINE_REPLAY'] ?? '') === '1';
$jsonOut = static function (int $code, array $payload): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store, max-age=0');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
};
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    if ($wantsJson) $jsonOut(405, ['ok' => false, 'error' => 'Method not allowed.']);
    header('Location: ../crops_enterprises.php'); exit;
}
if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    if ($wantsJson) $jsonOut(401, ['ok' => false, 'error' => 'Your session has expired. Sign in again, then retry this change.']);
    header('Location: ../login.php'); exit;
}
if (($_SESSION['role'] ?? '') !== 'farmer') {
    if ($wantsJson) $jsonOut(403, ['ok' => false, 'error' => 'Farmer accounts only.']);
    http_response_code(403); exit('Access denied.');
}
if (!vayuma_csrf_valid()) {
    if ($wantsJson) $jsonOut(403, ['ok' => false, 'error' => 'Your session expired. Sign in again, then retry this change.']);
    $_SESSION['crops_flash'] = 'Your session expired. Refresh the page and try again.';
    header('Location: ../crops_enterprises.php'); exit;
}

$userId = (int)$_SESSION['user_id'];
$farmId = (int)($_POST['farm_id'] ?? 0);
$action = (string)($_POST['action'] ?? '');
$back = static function (int $farmId, string $query = '') {
    header('Location: ../crops_enterprises.php' . ($farmId > 0 ? '?farm_id=' . $farmId . ($query !== '' ? '&' . $query : '') : ($query !== '' ? '?' . $query : '')));
    exit;
};
/* One reply path for stage actions: JSON for fetch/queue clients, flash + redirect for plain forms. */
$stageReply = static function (array $res, string $okFlash, int $farmId) use ($wantsJson, $jsonOut) {
    if ($wantsJson) {
        $payload = ['ok' => (bool)$res['ok'], 'stage' => $res['stage'] ?? null, 'error' => $res['error'] ?? null];
        if (!empty($res['replayed'])) $payload['replayed'] = true;
        $jsonOut($res['ok'] ? 200 : (int)($res['status'] ?? 500), $payload);
    }
    $_SESSION['crops_flash'] = $res['ok'] ? $okFlash : (string)($res['error'] ?? 'The stage could not be saved.');
    header('Location: ../crops_enterprises.php' . ($farmId > 0 ? '?farm_id=' . $farmId : ''));
    exit;
};
/* Success path for record saves: land the farmer on the dashboard with a
   clear "saved" state; errors keep their form context via $back(). */
$done = static function (int $farmId) {
    $_SESSION['fd_save_flash'] = ['ok', (string)($_SESSION['crops_flash'] ?? 'Saved to your farm records.')];
    header('Location: ../farmer_dashboard.php');
    exit;
};

try {
    $farm = vayuma_owned_farm($conn, $farmId, $userId);
    if (!$farm) {
        $_SESSION['crops_flash'] = 'That farm was not found on your account.';
        $back(0);
    }
    $farmId = (int)$farm['id'];
    vayuma_season_ensure_crop_columns($conn);

    if ($action === 'add') {
        $catalogueName = trim((string)($_POST['crop_name'] ?? ''));
        $otherName = trim((string)($_POST['crop_other'] ?? ''));
        $customType = (string)($_POST['crop_type'] ?? '');
        $plantationType = trim((string)($_POST['plantation_type'] ?? ''));
        $establishmentDate = vayuma_farm_date_valid($_POST['establishment_date'] ?? '');
        $plantingDate = vayuma_farm_planting_date_valid($_POST['planting_date'] ?? '');
        $season = vayuma_season_validate_crop($_POST);

        $entry = $catalogueName !== '' ? vayuma_crop_catalogue_entry($catalogueName) : null;
        $usingCatalogue = $entry !== null;
        $errors = $season['errors'];
        $sv = $season['values'];
        if (!$usingCatalogue && $otherName === '') $errors['crop_name'] = 'Choose an enterprise from the list, or type it under “Other”.';

        if ($usingCatalogue) {
            $cropName = $entry['name'];
            $category = $entry['crop_category'];
            $productionType = $entry['production_type'];
        } else {
            $cropName = mb_substr($otherName, 0, 120, 'UTF-8');
            $category = $customType === 'livestock' ? 'livestock' : 'crop';
            $productionType = ($customType === 'perennial' || $customType === 'livestock') ? 'perennial' : 'seasonal';
        }
        $isPerennialCrop = ($category === 'crop' && $productionType === 'perennial');
        if ($isPerennialCrop) {
            if (!in_array($plantationType, vayuma_plantation_type_options(), true)) $errors['plantation_type'] = 'Choose the plantation type.';
            if ($establishmentDate === null) $errors['establishment_date'] = 'Enter the establishment date (or year).';
        }
        if ($errors) {
            $_SESSION['crops_errors'] = $errors;
            $_SESSION['crops_old'] = ['crop_name' => $catalogueName, 'crop_other' => $otherName, 'crop_type' => $customType,
                'plantation_type' => $plantationType, 'establishment_date' => (string)($_POST['establishment_date'] ?? ''),
                'planting_date' => (string)($_POST['planting_date'] ?? ''),
                'variety' => (string)($_POST['variety'] ?? ''), 'acreage' => (string)($_POST['acreage'] ?? ''),
                'harvest_start' => (string)($_POST['harvest_start'] ?? ''), 'harvest_end' => (string)($_POST['harvest_end'] ?? ''),
                'target_yield' => (string)($_POST['target_yield'] ?? ''), 'target_yield_unit' => (string)($_POST['target_yield_unit'] ?? '')];
            $back($farmId, 'add=1');
        }

        if (!$conn->begin_transaction()) throw new RuntimeException('Save unavailable');
        // Lock the farm's enterprise rows to make duplicate checks race-safe.
        $lock = $conn->prepare('SELECT id FROM farm_crops WHERE farm_id=? FOR UPDATE');
        if (!$lock) throw new RuntimeException('Save unavailable');
        $lock->bind_param('i', $farmId); $lock->execute(); $lock->close();

        // Duplicate prevention: same enterprise (case-insensitive) on this farm.
        $dup = $conn->prepare('SELECT id FROM farm_crops WHERE farm_id=? AND LOWER(TRIM(crop_name))=LOWER(?) LIMIT 1');
        if (!$dup) throw new RuntimeException('Save unavailable');
        $dup->bind_param('is', $farmId, $cropName);
        $dup->execute();
        $exists = (bool)$dup->get_result()->fetch_assoc();
        $dup->close();
        if ($exists) {
            $conn->rollback();
            $_SESSION['crops_flash'] = '“' . $cropName . '” is already recorded on ' . $farm['farm_name'] . '. Set it as primary below or edit the existing record.';
            $back($farmId);
        }

        // First enterprise on a farm becomes its primary record.
        $count = $conn->prepare('SELECT COUNT(*) AS n FROM farm_crops WHERE farm_id=?');
        if (!$count) throw new RuntimeException('Save unavailable');
        $count->bind_param('i', $farmId); $count->execute();
        $n = (int)($count->get_result()->fetch_assoc()['n'] ?? 0);
        $count->close();
        $isPrimary = $n === 0 ? 1 : 0;

        $stmt = $conn->prepare('INSERT INTO farm_crops (farm_id, crop_name, crop_category, production_type, is_primary, planting_date, plantation_type, establishment_date, variety, acreage, harvest_start, harvest_end, target_yield, target_yield_unit) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        if (!$stmt) throw new RuntimeException('Save unavailable');
        $pt = $isPerennialCrop ? $plantationType : null;
        $ed = $isPerennialCrop ? $establishmentDate : null;
        $pd = (!$isPerennialCrop && $category === 'crop') ? $plantingDate : null;
        $svVariety = $sv['variety'];
        $svAcreage = $sv['acreage'];
        $svHarvestStart = $sv['harvest_start'];
        $svHarvestEnd = $sv['harvest_end'];
        $svTargetYield = $sv['target_yield'];
        $svTargetUnit = $sv['target_yield_unit'];
        $stmt->bind_param('isssissssdssds', $farmId, $cropName, $category, $productionType, $isPrimary, $pd, $pt, $ed, $svVariety, $svAcreage, $svHarvestStart, $svHarvestEnd, $svTargetYield, $svTargetUnit);
        if (!$stmt->execute()) throw new RuntimeException('Save failed');
        $stmt->close();
        vayuma_farm_activity_log($conn, $farmId, $userId, 'enterprise_added', $cropName . ' added on ' . $farm['farm_name']);
        if (!$conn->commit()) throw new RuntimeException('Save failed');
        /* Dashboard sync: rebuild today's checklist from the saved enterprise (never fatal). */
        try {
            syncFarmerDashboardState($conn, $userId, $farmId);
        } catch (Throwable $syncError) {
            error_log('VAYUMA dashboard sync skipped.');
        }
        $_SESSION['crops_flash'] = $cropName . ' saved' . ($isPrimary ? ' as the farm’s main enterprise.' : '.');
        /* Step 4: generate the deterministic schedule for the new enterprise. */
        try {
            require_once __DIR__ . '/../lib/agronomy_scheduler.php';
            $cropRow = $conn->prepare('SELECT id FROM farm_crops WHERE farm_id=? AND crop_name=? ORDER BY id DESC LIMIT 1');
            if ($cropRow) {
                $cropRow->bind_param('is', $farmId, $cropName);
                $cropRow->execute();
                $newCropId = (int)($cropRow->get_result()->fetch_assoc()['id'] ?? 0);
                $cropRow->close();
                if ($newCropId > 0) {
                    $schedule = vayuma_schedule_generate($conn, $farmId, $userId, $newCropId, 'Enterprise added', $userId);
                    // Next: open the calendar for this crop (crops_enterprises.php shows the button).
                    if ($pd !== null || $ed !== null) {
                        $_SESSION['crops_next'] = ['farm_id' => $farmId, 'crop_id' => $newCropId, 'planned' => $schedule['ok'] && $schedule['created'] > 0];
                    }
                    if ($schedule['ok'] && $schedule['created'] > 0) {
                        $_SESSION['crops_flash'] .= ' ' . $schedule['message'] . ' Open Suggestions for a contextual advisory.';
                    }
                    foreach ($schedule['gaps'] as $gap) {
                        $_SESSION['crops_flash'] .= ' ' . $gap;
                    }
                }
            }
        } catch (Throwable $scheduleError) {
            error_log('VAYUMA schedule generation skipped.');
        }
        $done($farmId);
    }

    if ($action === 'anchor') {
        // Update the planting/establishment date and re-plan future activities.
        $cropId = (int)($_POST['crop_id'] ?? 0);
        if ($cropId < 1) $back($farmId);
        $get = $conn->prepare('SELECT * FROM farm_crops WHERE id=? AND farm_id=? LIMIT 1');
        $get->bind_param('ii', $cropId, $farmId);
        $get->execute();
        $crop = $get->get_result()->fetch_assoc();
        $get->close();
        if (!$crop) {
            $_SESSION['crops_flash'] = 'That enterprise record was not found on this farm.';
            $back($farmId);
        }
        if (!empty($crop['stage_locked_at'])) {
            $_SESSION['crops_flash'] = $crop['crop_name'] . ' is locked at its growth stage, so its planting or establishment date cannot be changed. Contact the VAYUMA Administrator for changes.';
            $back($farmId);
        }
        $isPerennialCrop = $crop['production_type'] === 'perennial';
        $newDate = vayuma_farm_date_valid($_POST['anchor_date'] ?? '');
        if ($newDate === null) {
            $_SESSION['crops_flash'] = 'Enter a valid date to update the schedule anchor.';
            $back($farmId);
        }
        if (!$conn->begin_transaction()) throw new RuntimeException('Save unavailable');
        $oldDate = $isPerennialCrop ? $crop['establishment_date'] : $crop['planting_date'];
        if ($isPerennialCrop) {
            $upd = $conn->prepare('UPDATE farm_crops SET establishment_date=? WHERE id=? AND farm_id=?');
        } else {
            $upd = $conn->prepare('UPDATE farm_crops SET planting_date=? WHERE id=? AND farm_id=?');
        }
        if (!$upd) throw new RuntimeException('Save unavailable');
        $upd->bind_param('sii', $newDate, $cropId, $farmId);
        if (!$upd->execute()) throw new RuntimeException('Save failed');
        $upd->close();
        vayuma_farm_activity_log($conn, $farmId, $userId, 'enterprise_updated', $crop['crop_name'] . ' date updated on ' . $farm['farm_name']);
        if (!$conn->commit()) throw new RuntimeException('Save failed');
        /* Dashboard sync: the anchor moved, so re-derive stage + checklist (never fatal). */
        try {
            syncFarmerDashboardState($conn, $userId, $farmId);
        } catch (Throwable $syncError) {
            error_log('VAYUMA dashboard sync skipped.');
        }
        $_SESSION['crops_flash'] = $crop['crop_name'] . ' date updated.';
        try {
            require_once __DIR__ . '/../lib/agronomy_scheduler.php';
            $schedule = vayuma_schedule_recalculate($conn, $farmId, $userId, $cropId, 'Planting/establishment date changed from ' . ($oldDate ?: 'none') . ' to ' . $newDate, $userId);
            $_SESSION['crops_next'] = ['farm_id' => $farmId, 'crop_id' => $cropId, 'planned' => !empty($schedule['ok'])];
    $_SESSION['crops_flash'] .= ' ' . $schedule['message'] . ' Open Suggestions for a contextual advisory.';
            if ($schedule['superseded'] > 0) {
                $_SESSION['crops_flash'] .= ' ' . $schedule['superseded'] . ' future planned activit' . ($schedule['superseded'] === 1 ? 'y was' : 'ies were') . ' re-planned (completed history kept).';
            }
            foreach ($schedule['gaps'] as $gap) $_SESSION['crops_flash'] .= ' ' . $gap;
        } catch (Throwable $scheduleError) {
            error_log('VAYUMA schedule recalculation skipped.');
        }
        $done($farmId);
    }

    if ($action === 'remove') {
        $cropId = (int)($_POST['crop_id'] ?? 0);
        if ($cropId < 1) $back($farmId);
        if (!$conn->begin_transaction()) throw new RuntimeException('Save unavailable');
        // Ownership: the crop must belong to an enterprise row on this owned farm.
        $get = $conn->prepare('SELECT id, crop_name, is_primary' . vayuma_crop_stage_lock_select($conn) . ' FROM farm_crops WHERE id=? AND farm_id=? LIMIT 1');
        if (!$get) throw new RuntimeException('Save unavailable');
        $get->bind_param('ii', $cropId, $farmId);
        $get->execute();
        $crop = $get->get_result()->fetch_assoc();
        $get->close();
        if (!$crop) {
            $conn->rollback();
            $_SESSION['crops_flash'] = 'That enterprise record was not found on this farm.';
            $back($farmId);
        }
        if (!empty($crop['stage_locked_at'])) {
            $conn->rollback();
            $_SESSION['crops_flash'] = $crop['crop_name'] . ' is locked at its growth stage, so it cannot be removed. Contact the VAYUMA Administrator for changes.';
            $back($farmId);
        }
        $del = $conn->prepare('DELETE FROM farm_crops WHERE id=? AND farm_id=?');
        if (!$del) throw new RuntimeException('Save unavailable');
        $del->bind_param('ii', $cropId, $farmId);
        if (!$del->execute()) throw new RuntimeException('Save failed');
        $del->close();
        // Only the enterprise row is removed — no unrelated farm data is touched.
        if ((int)$crop['is_primary'] === 1) {
            // Promote the oldest remaining enterprise so the farm keeps a main record.
            $promote = $conn->prepare('SELECT id, crop_name FROM farm_crops WHERE farm_id=? ORDER BY id ASC LIMIT 1');
            if ($promote) {
                $promote->bind_param('i', $farmId); $promote->execute();
                $next = $promote->get_result()->fetch_assoc(); $promote->close();
                if ($next) {
                    $set = $conn->prepare('UPDATE farm_crops SET is_primary=1 WHERE id=? AND farm_id=?');
                    if ($set) {
                        $nid = (int)$next['id'];
                        $set->bind_param('ii', $nid, $farmId); $set->execute(); $set->close();
                    }
                }
            }
        }
        vayuma_farm_activity_log($conn, $farmId, $userId, 'enterprise_removed', $crop['crop_name'] . ' removed from ' . $farm['farm_name']);
        if (!$conn->commit()) throw new RuntimeException('Save failed');
        /* Dashboard sync: drop the removed enterprise from the checklist (never fatal). */
        try {
            syncFarmerDashboardState($conn, $userId, $farmId);
        } catch (Throwable $syncError) {
            error_log('VAYUMA dashboard sync skipped.');
        }
        $_SESSION['crops_flash'] = $crop['crop_name'] . ' removed from this farm.';
        $back($farmId);
    }

    if ($action === 'set_primary') {
        $cropId = (int)($_POST['crop_id'] ?? 0);
        if ($cropId < 1) $back($farmId);
        if (!$conn->begin_transaction()) throw new RuntimeException('Save unavailable');
        $get = $conn->prepare('SELECT crop_name FROM farm_crops WHERE id=? AND farm_id=? LIMIT 1');
        if (!$get) throw new RuntimeException('Save unavailable');
        $get->bind_param('ii', $cropId, $farmId);
        $get->execute();
        $crop = $get->get_result()->fetch_assoc();
        $get->close();
        if (!$crop) {
            $conn->rollback();
            $_SESSION['crops_flash'] = 'That enterprise record was not found on this farm.';
            $back($farmId);
        }
        $clear = $conn->prepare('UPDATE farm_crops SET is_primary=0 WHERE farm_id=? AND is_primary=1');
        if (!$clear) throw new RuntimeException('Save unavailable');
        $clear->bind_param('i', $farmId); $clear->execute(); $clear->close();
        $set = $conn->prepare('UPDATE farm_crops SET is_primary=1 WHERE id=? AND farm_id=?');
        if (!$set) throw new RuntimeException('Save unavailable');
        $set->bind_param('ii', $cropId, $farmId);
        if (!$set->execute()) throw new RuntimeException('Save failed');
        $set->close();
        vayuma_farm_activity_log($conn, $farmId, $userId, 'primary_enterprise_set', $crop['crop_name'] . ' set as main enterprise on ' . $farm['farm_name']);
        if (!$conn->commit()) throw new RuntimeException('Save failed');
        /* Dashboard sync: the primary changed, so rebuild the checklist (never fatal). */
        try {
            syncFarmerDashboardState($conn, $userId, $farmId);
        } catch (Throwable $syncError) {
            error_log('VAYUMA dashboard sync skipped.');
        }
        $_SESSION['crops_flash'] = $crop['crop_name'] . ' is now the main enterprise.';
        $back($farmId);
    }

    if ($action === 'advance_stage') {
        $cropId = (int)($_POST['crop_id'] ?? 0);
        if ($cropId < 1) $back($farmId);
        $get = $conn->prepare('SELECT * FROM farm_crops WHERE id=? AND farm_id=? LIMIT 1');
        if (!$get) throw new RuntimeException('Save unavailable');
        $get->bind_param('ii', $cropId, $farmId);
        $get->execute();
        $crop = $get->get_result()->fetch_assoc();
        $get->close();
        if (!$crop) {
            $_SESSION['crops_flash'] = 'That enterprise record was not found on this farm.';
            $back($farmId);
        }
        if (!empty($crop['stage_locked_at'])) {
            $_SESSION['crops_flash'] = $crop['crop_name'] . ' is locked. Contact the VAYUMA Administrator for stage changes.';
            $back($farmId);
        }
        $life = vayuma_fh_lifecycle($crop, date('Y-m-d'));
        $next = (string)($life['next_key'] ?? '');
        if ($next === '' || vayuma_fh_stage_index($next) === null) {
            $_SESSION['crops_flash'] = $crop['crop_name'] . ' is already at its final stage.';
            $back($farmId);
        }
        $res = vayuma_crop_stage_set($conn, $userId, $cropId, $next, (string)($crop['current_stage'] ?? ''), date('Y-m-d'));
        $stageReply($res, $crop['crop_name'] . ' moved to ' . ucwords(str_replace('_', ' ', $next)) . '.', $farmId);
    }

    /* Farmer-confirmed stage. Crops: any of the 8 lifecycle stages once planted;
       crops not yet planted move one step at a time. Livestock keep their own
       four stages. A saved stage locks the crop; the Intelligence Engine follows it. */
    if ($action === 'set_stage') {
        $cropId = (int)($_POST['crop_id'] ?? 0);
        $stage = trim((string)($_POST['stage'] ?? ''));
        if ($cropId < 1) $stageReply(['ok' => false, 'status' => 422, 'error' => 'Invalid crop.', 'stage' => null], '', $farmId);
        $expected = isset($_POST['expected_stage']) ? trim((string)$_POST['expected_stage']) : null;
        /* Exactly-once: a retried queue item carries the same client UUID. */
        $syncKey = vayuma_sync_key(['idempotency_key' => (string)($_POST['idempotency_key'] ?? ($_POST['client_request_uuid'] ?? ''))]);
        if ($syncKey !== '' && vayuma_sync_seen($conn, $userId, $syncKey)) {
            $stageReply(['ok' => true, 'status' => 200, 'stage' => $stage, 'replayed' => true], 'Stage saved.', $farmId);
        }
        $res = vayuma_crop_stage_set($conn, $userId, $cropId, $stage, $expected, date('Y-m-d'));
        if ($res['ok'] && $syncKey !== '') vayuma_sync_record($conn, $userId, $syncKey, 'update_farm_crops:set_stage');
        $stageReply($res, 'Stage saved. Recommendations updated.', $farmId);
    }

    /* Explicit, audited lock of the current stage (per crop, never automatic). */
    if ($action === 'lock_stage') {
        $cropId = (int)($_POST['crop_id'] ?? 0);
        if ($cropId < 1) $back($farmId);
        $res = vayuma_crop_stage_lock($conn, $userId, $cropId);
        $stageReply($res, 'Growth stage locked. Manual stage changes are now turned off for this crop.', $farmId);
    }

    /* Unlock: clear the saved stage so the crop follows its planting dates again. */
    if ($action === 'clear_stage') {
        $cropId = (int)($_POST['crop_id'] ?? 0);
        if ($cropId < 1) $back($farmId);
        $res = vayuma_crop_stage_clear($conn, $userId, $cropId);
        $stageReply($res, 'Stage cleared. The crop now follows its planting dates.', $farmId);
    }

    if ($action === 'update_season') {
        // Optional season data: variety, acreage, harvest window, target yield.
        $cropId = (int)($_POST['crop_id'] ?? 0);
        if ($cropId < 1) $back($farmId);
        $get = $conn->prepare('SELECT crop_name FROM farm_crops WHERE id=? AND farm_id=? LIMIT 1');
        if (!$get) throw new RuntimeException('Save unavailable');
        $get->bind_param('ii', $cropId, $farmId);
        $get->execute();
        $crop = $get->get_result()->fetch_assoc();
        $get->close();
        if (!$crop) {
            $_SESSION['crops_flash'] = 'That enterprise record was not found on this farm.';
            $back($farmId);
        }
        $seasonUpd = vayuma_season_validate_crop($_POST);
        if ($seasonUpd['errors']) {
            $_SESSION['crops_flash'] = 'Check the season details: ' . implode(' ', array_values($seasonUpd['errors']));
            $back($farmId);
        }
        if (!$conn->begin_transaction()) throw new RuntimeException('Save unavailable');
        $upd = $conn->prepare('UPDATE farm_crops SET variety=?, acreage=?, harvest_start=?, harvest_end=?, target_yield=?, target_yield_unit=? WHERE id=? AND farm_id=?');
        if (!$upd) throw new RuntimeException('Save unavailable');
        $suv = $seasonUpd['values'];
        $suVariety = $suv['variety'];
        $suAcreage = $suv['acreage'];
        $suHarvestStart = $suv['harvest_start'];
        $suHarvestEnd = $suv['harvest_end'];
        $suTargetYield = $suv['target_yield'];
        $suTargetUnit = $suv['target_yield_unit'];
        $upd->bind_param('sdssdsii', $suVariety, $suAcreage, $suHarvestStart, $suHarvestEnd, $suTargetYield, $suTargetUnit, $cropId, $farmId);
        if (!$upd->execute()) throw new RuntimeException('Save failed');
        $upd->close();
        vayuma_farm_activity_log($conn, $farmId, $userId, 'enterprise_updated', $crop['crop_name'] . ' season details updated on ' . $farm['farm_name']);
        if (!$conn->commit()) throw new RuntimeException('Save failed');
        /* Dashboard sync: season data never moves the schedule anchor, but refresh anyway (never fatal). */
        try {
            syncFarmerDashboardState($conn, $userId, $farmId);
        } catch (Throwable $syncError) {
            error_log('VAYUMA dashboard sync skipped.');
        }
        $_SESSION['crops_flash'] = $crop['crop_name'] . ' season details saved.';
        $done($farmId);
    }

    $back($farmId);
} catch (Throwable $e) {
    try { $conn->rollback(); } catch (Throwable $ignored) {}
    error_log('VAYUMA enterprise update failed.');
    $_SESSION['crops_flash'] = 'We could not save that change. Check your connection and try again.';
    $back($farmId);
}
