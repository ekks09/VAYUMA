<?php
/** VAYUMA Phase 2 — Onboarding step save handler.
 *
 * One POST per step: welcome → identity → crops → location → value.
 *   - CSRF + authenticated farmer session on every request
 *   - Idempotent submissions: identity upserts the active farm, crops replace
 *     the crop set in one transaction, location is a 1:1 upsert
 *   - Progress saved server-side per step; farmers can resume after logout
 *   - Existing auth/save_farm_step.php (farm_setup.php wizard) is untouched
 *
 * Redirects back to step.php?step=<next> on success, or back to the same
 * step with errors/old input in the session on failure.
 */

session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/crop_stage_service.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/language.php';
require_once __DIR__ . '/../includes/farm_setup_catalogue.php';
require_once __DIR__ . '/../includes/setup_lifecycle.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: step.php');
    exit;
}
if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: ../login.php');
    exit;
}
if (($_SESSION['role'] ?? '') !== 'farmer') {
    http_response_code(403);
    exit('Access denied.');
}
if (!vayuma_csrf_valid()) {
    $_SESSION['onb_flash'] = 'Your session expired. Refresh the page and try again.';
    header('Location: step.php');
    exit;
}

$userId = (int)$_SESSION['user_id'];
$step = (string)($_POST['step'] ?? '');
$validSteps = ['welcome', 'identity', 'crops', 'location', 'complete'];
if (!in_array($step, $validSteps, true)) {
    header('Location: step.php');
    exit;
}

$nextStep = [
    'welcome'  => 'identity',
    'identity' => 'crops',
    'crops'    => 'location',
    'location' => 'value',
    'complete' => 'value',
][$step];

function onb_fail(string $step, array $errors, array $old): void {
    $_SESSION['onb_errors'][$step] = $errors;
    $_SESSION['onb_old'][$step] = $old;
    header('Location: step.php?step=' . $step);
    exit;
}

function onb_progress_upsert($conn, int $userId, array $fields): void {
    $stmt = $conn->prepare(
        'INSERT INTO farmer_onboarding_progress (user_id, current_step, identity_done, location_done, baseline_done, review_done, active_farm_id, agronomic_consent_at)
         VALUES (?, ?, 0, 0, 0, 0, NULL, NULL)
         ON DUPLICATE KEY UPDATE updated_at = CURRENT_TIMESTAMP'
    );
    if (!$stmt) throw new RuntimeException('Progress unavailable');
    $initialStep = 'welcome';
    $stmt->bind_param('is', $userId, $initialStep);
    $stmt->execute();
    $stmt->close();

    $sets = [];
    $types = '';
    $vals = [];
    foreach (['current_step', 'identity_done', 'location_done', 'baseline_done', 'review_done', 'active_farm_id'] as $k) {
        if (array_key_exists($k, $fields)) {
            $sets[] = "$k=?";
            $types .= in_array($k, ['identity_done', 'location_done', 'baseline_done', 'review_done', 'active_farm_id'], true) ? 'i' : 's';
            $vals[] = $fields[$k];
        }
    }
    if (array_key_exists('agronomic_consent_at', $fields)) {
        $sets[] = 'agronomic_consent_at=?';
        $types .= 's';
        $vals[] = $fields['agronomic_consent_at'];
    }
    if (!$sets) return;
    $stmt = $conn->prepare('UPDATE farmer_onboarding_progress SET ' . implode(', ', $sets) . ' WHERE user_id=?');
    if (!$stmt) throw new RuntimeException('Progress unavailable');
    $types .= 'i';
    $vals[] = $userId;
    $stmt->bind_param($types, ...$vals);
    $stmt->execute();
    $stmt->close();
}

/** Fetch a farm only if it belongs to the signed-in farmer. */
function onb_owned_farm($conn, int $farmId, int $userId): ?array {
    if ($farmId < 1) return null;
    $stmt = $conn->prepare('SELECT id, farm_name FROM farms WHERE id=? AND user_id=? AND status="active" LIMIT 1');
    if (!$stmt) throw new RuntimeException('Farm lookup unavailable');
    $stmt->bind_param('ii', $farmId, $userId);
    $stmt->execute();
    $farm = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $farm ?: null;
}

$farmId = (int)($_POST['farm_id'] ?? 0);

try {
    $conn->begin_transaction();

    /* ================= STEP: WELCOME ================= */
    if ($step === 'welcome') {
        $language = (string)($_POST['language'] ?? 'en');
        if (!in_array($language, ['en', 'sw'], true)) {
            $language = 'en';
        }
        $_SESSION['language'] = $language;

        // Ensure a progress row exists so resume works
        onb_progress_upsert($conn, $userId, ['current_step' => 'identity']);
        $conn->commit();
        unset($_SESSION['onb_errors'], $_SESSION['onb_old']);
        header('Location: step.php?step=' . $nextStep);
        exit;
    }

    /* ================= STEP: IDENTITY ================= */
    if ($step === 'identity') {
        $farmName = trim((string)($_POST['farm_name'] ?? ''));
        $errors = [];
        $old = ['farm_name' => $farmName];

        if ($farmName === '' || mb_strlen($farmName, 'UTF-8') > 150) {
            $errors['farm_name'] = 'Enter a farm or shamba name (up to 150 characters).';
        }
        if ($errors) {
            $conn->rollback();
            onb_fail($step, $errors, $old);
        }

        // Resume the in-progress farm unless no active farm exists
        if ($farmId < 1) {
            $prog = $conn->prepare('SELECT active_farm_id FROM farmer_onboarding_progress WHERE user_id=? LIMIT 1');
            if (!$prog) throw new RuntimeException('Progress unavailable');
            $prog->bind_param('i', $userId);
            $prog->execute();
            $row = $prog->get_result()->fetch_assoc();
            $prog->close();
            $farmId = (int)($row['active_farm_id'] ?? 0);
        }

        $farm = $farmId > 0 ? onb_owned_farm($conn, $farmId, $userId) : null;
        if ($farmId > 0 && !$farm) {
            $conn->rollback();
            onb_fail($step, ['farm' => 'That farm was not found on your account.'], $old);
        }

        if ($farm) {
            $stmt = $conn->prepare('UPDATE farms SET farm_name=? WHERE id=? AND user_id=?');
            if (!$stmt) throw new RuntimeException('Farm save unavailable');
            $stmt->bind_param('sii', $farmName, $farmId, $userId);
        } else {
            $stmt = $conn->prepare('INSERT INTO farms (user_id, farm_name, status) VALUES (?, ?, "active")');
            if (!$stmt) throw new RuntimeException('Farm save unavailable');
            $stmt->bind_param('is', $userId, $farmName);
        }
        if (!$stmt->execute()) throw new RuntimeException('Farm save failed');
        if (!$farm) {
            $farmId = (int)$conn->insert_id;
        }
        $stmt->close();

        onb_progress_upsert($conn, $userId, [
            'current_step' => 'crops',
            'identity_done' => 1,
            'active_farm_id' => $farmId,
        ]);
        $conn->commit();
        unset($_SESSION['onb_errors'], $_SESSION['onb_old']);
        header('Location: step.php?step=' . $nextStep . '&farm_id=' . $farmId);
        exit;
    }

    /* ================= STEP: CROPS ================= */
    if ($step === 'crops') {
        $farm = $farmId > 0 ? onb_owned_farm($conn, $farmId, $userId) : null;
        if (!$farm) {
            $conn->rollback();
            onb_fail($step, ['farm' => 'Complete the farm name step first.'], [], 0);
        }

        $primaryRaw = $_POST['primary_crop'] ?? [];
        if (!is_array($primaryRaw)) $primaryRaw = [];

        $errors = [];
        $old = ['primary_crop' => array_values(array_filter($primaryRaw, 'is_string'))];

        // Validate each selected crop against the catalogue
        $selected = [];
        foreach ($primaryRaw as $rawName) {
            if (!is_string($rawName) || trim($rawName) === '') continue;
            $name = trim($rawName);
            $entry = vayuma_crop_catalogue_entry($name);
            if (!$entry) continue;
            $key = mb_strtolower($name, 'UTF-8');
            if (isset($selected[$key])) continue;
            $selected[$key] = $entry;
        }

        if (count($selected) < 1) {
            $errors['primary_crop'] = 'Choose at least one crop or livestock.';
        }
        if ($errors) {
            $conn->rollback();
            onb_fail($step, $errors, $old);
        }

        // Determine primary: first selected (or previously primary if still selected)
        $previousPrimary = null;
        try {
            $cur = $conn->prepare('SELECT crop_name FROM farm_crops WHERE farm_id=? AND is_primary=1 LIMIT 1');
            if ($cur) {
                $cur->bind_param('i', $farmId);
                $cur->execute();
                $prow = $cur->get_result()->fetch_assoc();
                $cur->close();
                $previousPrimary = $prow['crop_name'] ?? null;
            }
        } catch (Throwable $e) {
            $previousPrimary = null;
        }

        $primaryKey = null;
        foreach ($selected as $k => $entry) {
            $isPrimary = ($primaryKey === null) && ($previousPrimary !== null && strcasecmp($entry['name'], $previousPrimary) === 0 || $primaryKey === null);
            if ($primaryKey === null) {
                $primaryKey = $k;
            }
        }
        // If previous primary is in the new selection, make it primary
        if ($previousPrimary !== null) {
            $prevKey = mb_strtolower(trim($previousPrimary), 'UTF-8');
            if (isset($selected[$prevKey])) {
                $primaryKey = $prevKey;
            }
        }

        $desired = [];
        foreach ($selected as $key => $entry) {
            $desired[$key] = [
                'name' => $entry['name'],
                'category' => $entry['crop_category'],
                'type' => $entry['production_type'],
                'primary' => $key === $primaryKey ? 1 : 0,
                'planting' => null,
                'plantation' => null,
                'established' => null,
            ];
        }

        // Reconcile in place (upsert by name)
        $existing = [];
        $cur = $conn->prepare('SELECT id, crop_name, planting_date, establishment_date' . vayuma_crop_stage_lock_select($conn) . ' FROM farm_crops WHERE farm_id=? FOR UPDATE');
        if (!$cur) throw new RuntimeException('Crop save unavailable');
        $cur->bind_param('i', $farmId);
        $cur->execute();
        $curRes = $cur->get_result();
        while ($r = $curRes->fetch_assoc()) {
            $k = mb_strtolower(trim((string)$r['crop_name']), 'UTF-8');
            if (isset($existing[$k])) {
                $existing[$k]['dupes'][] = (int)$r['id'];
                if (!empty($r['stage_locked_at'])) $existing[$k]['dupe_locked'] = true;
            } else {
                $existing[$k] = ['id' => (int)$r['id'], 'name' => (string)$r['crop_name'], 'planting' => $r['planting_date'], 'established' => $r['establishment_date'], 'locked' => !empty($r['stage_locked_at']), 'dupes' => []];
            }
        }
        $cur->close();

        $upd = $conn->prepare('UPDATE farm_crops SET crop_name=?, crop_category=?, production_type=?, is_primary=?, planting_date=?, plantation_type=?, establishment_date=? WHERE id=? AND farm_id=?');
        $ins = $conn->prepare('INSERT INTO farm_crops (farm_id, crop_name, crop_category, production_type, is_primary, planting_date, plantation_type, establishment_date) VALUES (?,?,?,?,?,?,?,?)');
        $del = $conn->prepare('DELETE FROM farm_crops WHERE id=? AND farm_id=?');
        if (!$upd || !$ins || !$del) throw new RuntimeException('Crop save unavailable');

        $keepIds = [];
        foreach ($desired as $key => $row) {
            if (isset($existing[$key])) {
                $id = $existing[$key]['id'];
                /* Locked crops keep their planting / establishment dates and are never removed. */
                $anchorMoved = vayuma_crop_anchor_changed($existing[$key]['planting'] ?? null, $existing[$key]['established'] ?? null, $row['planting'], $row['established']);
                $lockErr = vayuma_crop_lock_reconcile_error($row['name'], !empty($existing[$key]['locked']), false, $anchorMoved);
                if ($lockErr === null && !empty($existing[$key]['dupe_locked'])) $lockErr = vayuma_crop_lock_reconcile_error($row['name'], true, true, false);
                if ($lockErr !== null) { $conn->rollback(); onb_fail('crops', ['primary_crop' => $lockErr], []); }
                $upd->bind_param('sssisssii', $row['name'], $row['category'], $row['type'], $row['primary'], $row['planting'], $row['plantation'], $row['established'], $id, $farmId);
                if (!$upd->execute()) throw new RuntimeException('Crop save failed');
                $keepIds[$id] = true;
                foreach ($existing[$key]['dupes'] as $dupeId) {
                    $del->bind_param('ii', $dupeId, $farmId);
                    $del->execute();
                }
            } else {
                $ins->bind_param('isssisss', $farmId, $row['name'], $row['category'], $row['type'], $row['primary'], $row['planting'], $row['plantation'], $row['established']);
                if (!$ins->execute()) throw new RuntimeException('Crop save failed');
                $keepIds[(int)$ins->insert_id] = true;
            }
        }
        foreach ($existing as $ex) {
            foreach (array_merge([$ex['id']], $ex['dupes']) as $exId) {
                if (isset($keepIds[$exId])) continue;
                /* A locked crop is never deleted (or recreated unlocked) by re-saving the farm. */
                $lockErr = vayuma_crop_lock_reconcile_error((string)($ex['name'] ?? ''), !empty($ex['locked']) || !empty($ex['dupe_locked']), true, false);
                if ($lockErr !== null) { $conn->rollback(); onb_fail('crops', ['primary_crop' => $lockErr], []); }
                $del->bind_param('ii', $exId, $farmId);
                if (!$del->execute()) throw new RuntimeException('Crop save failed');
            }
        }
        $upd->close();
        $ins->close();
        $del->close();

        onb_progress_upsert($conn, $userId, [
            'current_step' => 'location',
            'baseline_done' => 1,
            'active_farm_id' => $farmId,
        ]);
        $conn->commit();
        unset($_SESSION['onb_errors'], $_SESSION['onb_old']);
        header('Location: step.php?step=' . $nextStep . '&farm_id=' . $farmId);
        exit;
    }

    /* ================= STEP: LOCATION ================= */
    if ($step === 'location') {
        $farm = $farmId > 0 ? onb_owned_farm($conn, $farmId, $userId) : null;
        if (!$farm) {
            $conn->rollback();
            onb_fail($step, ['farm' => 'Complete the farm name step first.'], [], 0);
        }

        $countyName = trim((string)($_POST['county_id'] ?? ''));
        $subCountyName = trim((string)($_POST['sub_county_name'] ?? ''));
        $wardName = trim((string)($_POST['ward_name'] ?? ''));

        $errors = [];
        $old = [
            'county_name' => $countyName,
            'sub_county_name' => $subCountyName,
            'ward_name' => $wardName,
        ];

        // Validate county against static list
        $countyValid = false;
        foreach (vayuma_kenya_counties_static() as $c) {
            if (strcasecmp($c, $countyName) === 0) {
                $countyName = $c;
                $countyValid = true;
                break;
            }
        }
        if (!$countyValid || $countyName === '') {
            $errors['county_id'] = 'Select your county.';
        }
        if ($subCountyName === '' || mb_strlen($subCountyName, 'UTF-8') > 120) {
            $errors['sub_county_name'] = 'Enter your sub-county (up to 120 characters).';
        }
        if ($wardName !== '' && mb_strlen($wardName, 'UTF-8') > 120) {
            $errors['ward_name'] = 'Ward can be up to 120 characters.';
        }
        if ($errors) {
            $conn->rollback();
            onb_fail($step, $errors, $old);
        }

        $stmt = $conn->prepare(
            'INSERT INTO farm_locations (farm_id, county_id, sub_county_id, ward_id, county_name, sub_county_name, ward_name, village, latitude, longitude, location_source)
             VALUES (?, NULL, NULL, NULL, ?, ?, ?, NULL, NULL, NULL, "manual")
             ON DUPLICATE KEY UPDATE county_name=VALUES(county_name), sub_county_name=VALUES(sub_county_name), ward_name=VALUES(ward_name), location_source=VALUES(location_source)'
        );
        if (!$stmt) throw new RuntimeException('Location save unavailable');
        $wardSave = $wardName !== '' ? $wardName : null;
        $stmt->bind_param('issss', $farmId, $countyName, $subCountyName, $wardSave);
        if (!$stmt->execute()) throw new RuntimeException('Location save failed');
        $stmt->close();

        onb_progress_upsert($conn, $userId, [
            'current_step' => 'value',
            'location_done' => 1,
            'active_farm_id' => $farmId,
        ]);
        $conn->commit();
        unset($_SESSION['onb_errors'], $_SESSION['onb_old']);
        header('Location: step.php?step=' . $nextStep . '&farm_id=' . $farmId);
        exit;
    }

    /* ================= STEP: COMPLETE CONVERSATIONAL SETUP ================= */
    if ($step === 'complete') {
        // Completion is not based on the submitted farm id alone: the saved
        // progress must show crops and location are done, and the farm must
        // still belong to this farmer.
        $prog = $conn->prepare('SELECT active_farm_id, identity_done, baseline_done, location_done FROM farmer_onboarding_progress WHERE user_id=? LIMIT 1 FOR UPDATE');
        if (!$prog) throw new RuntimeException('Progress unavailable');
        $prog->bind_param('i', $userId);
        if (!$prog->execute()) { $prog->close(); throw new RuntimeException('Progress unavailable'); }
        $progress = $prog->get_result()->fetch_assoc();
        $prog->close();
        $savedFarmId = (int)($progress['active_farm_id'] ?? 0);
        $farm = $savedFarmId > 0 ? onb_owned_farm($conn, $savedFarmId, $userId) : null;
        if (!$farm || (int)($progress['identity_done'] ?? 0) !== 1 || (int)($progress['baseline_done'] ?? 0) !== 1 || (int)($progress['location_done'] ?? 0) !== 1) {
            $conn->rollback();
            onb_fail('location', ['farm' => 'Finish your farm name, crops and location before completing setup.'], [], $savedFarmId);
        }
        $farmId = $savedFarmId;
        onb_progress_upsert($conn, $userId, ['current_step' => 'value', 'review_done' => 1, 'active_farm_id' => $farmId]);
        // Optional lifecycle schema: when present, finish the persisted gate
        // atomically. When absent, conversational progress still completes
        // and the legacy dashboard remains available (gate is off).
        $completion = vayuma_complete_farmer_setup($conn, $userId, $farmId);
        if (!in_array($completion['status'] ?? '', ['synced', 'unavailable'], true)) throw new RuntimeException('Setup completion unavailable');
        if (!$conn->commit()) throw new RuntimeException('Commit failed');
        $_SESSION['fw_farm_id'] = $farmId;
        unset($_SESSION['setup_bypass'], $_SESSION['onb_errors'], $_SESSION['onb_old']);
        header('Location: ../farmer_dashboard.php?farm_id=' . $farmId . '&setup=done');
        exit;
    }

    $conn->rollback();
    header('Location: step.php');
    exit;

} catch (Throwable $e) {
    try { $conn->rollback(); } catch (Throwable $ignored) {}
    error_log('VAYUMA onboarding step failed: ' . $e->getMessage());
    $_SESSION['onb_flash'] = 'We could not save that step. Check your connection and try again — your earlier answers are safe.';
    header('Location: step.php?step=' . $step . (isset($farmId) && $farmId > 0 ? '&farm_id=' . $farmId : ''));
    exit;
}
