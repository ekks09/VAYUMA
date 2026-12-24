<?php
/**
 * The single persisted-setup completion writer.
 *
 * Both the three-step wizard and the conversational onboarding flow call
 * this function inside their existing transaction. Completion, primary-farm
 * ownership and today's checklist therefore commit or roll back together.
 * It never starts/commits a transaction and never trusts a posted farm id.
 */
require_once __DIR__ . '/dashboard_sync.php';
require_once __DIR__ . '/setup_requirements.php';

/** Claim one setup POST inside its data transaction so retries are harmless. */
function vayuma_setup_claim_submission($conn, int $userId, string $uuid, string $endpoint): string
{
    $uuid = trim($uuid);
    if ($userId < 1 || !preg_match('/^[A-Fa-f0-9-]{16,64}$/D', $uuid)
        || !preg_match('/^[a-z0-9_]{1,80}$/D', $endpoint)) {
        throw new RuntimeException('Setup request expired. Reload and try again.');
    }
    $claim = $conn->prepare('INSERT IGNORE INTO vayuma_sync_receipts (client_request_uuid, user_id, endpoint) VALUES (?, ?, ?)');
    if (!$claim) throw new RuntimeException('Setup save protection unavailable');
    $claim->bind_param('sis', $uuid, $userId, $endpoint);
    if (!$claim->execute()) { $claim->close(); throw new RuntimeException('Setup save protection unavailable'); }
    $fresh = $claim->affected_rows === 1;
    $claim->close();
    if ($fresh) return 'fresh';
    $check = $conn->prepare('SELECT user_id, endpoint FROM vayuma_sync_receipts WHERE client_request_uuid=? LIMIT 1');
    if (!$check) throw new RuntimeException('Setup save protection unavailable');
    $check->bind_param('s', $uuid);
    if (!$check->execute()) { $check->close(); throw new RuntimeException('Setup save protection unavailable'); }
    $prior = $check->get_result()->fetch_assoc();
    $check->close();
    if (!$prior || (int)$prior['user_id'] !== $userId || (string)$prior['endpoint'] !== $endpoint) {
        throw new RuntimeException('Setup request conflict. Reload and try again.');
    }
    return 'duplicate';
}

/** Keep the legacy progress/read-model flags in step with the persisted wizard. */
function vayuma_setup_progress_sync($conn, int $userId, int $farmId, string $step, int $identityDone, int $locationDone, int $baselineDone, int $reviewDone, ?string $consentAt = null): void
{
    if ($userId < 1 || $farmId < 1) throw new RuntimeException('Setup progress unavailable');
    $stmt = $conn->prepare(
        'INSERT INTO farmer_onboarding_progress '
        . '(user_id, current_step, identity_done, location_done, baseline_done, review_done, active_farm_id, agronomic_consent_at) '
        . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?) '
        . 'ON DUPLICATE KEY UPDATE current_step=VALUES(current_step), '
        . 'identity_done=GREATEST(identity_done, VALUES(identity_done)), '
        . 'location_done=GREATEST(location_done, VALUES(location_done)), '
        . 'baseline_done=GREATEST(baseline_done, VALUES(baseline_done)), '
        . 'review_done=GREATEST(review_done, VALUES(review_done)), '
        . 'active_farm_id=VALUES(active_farm_id), '
        . 'agronomic_consent_at=COALESCE(VALUES(agronomic_consent_at), agronomic_consent_at)'
    );
    if (!$stmt) throw new RuntimeException('Setup progress unavailable');
    $stmt->bind_param('isiiiiis', $userId, $step, $identityDone, $locationDone, $baselineDone, $reviewDone, $farmId, $consentAt);
    if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('Setup progress save failed'); }
    $stmt->close();
}

function vayuma_complete_farmer_setup($conn, int $userId, int $farmId): array
{
    if ($userId < 1 || $farmId < 1) return ['status' => 'no_farm'];
    if (!vayuma_sync_tables_ready($conn)) return ['status' => 'unavailable'];

    $own = $conn->prepare('SELECT id FROM farms WHERE id=? AND user_id=? AND status="active" LIMIT 1 FOR UPDATE');
    if (!$own) throw new RuntimeException('Setup completion unavailable');
    $own->bind_param('ii', $farmId, $userId);
    if (!$own->execute()) { $own->close(); throw new RuntimeException('Setup completion unavailable'); }
    $owned = $own->get_result()->fetch_assoc();
    $own->close();
    if (!$owned) return ['status' => 'no_farm'];

    // Completion is a server-side data-integrity gate, not a UI flag. Both
    // setup paths must have the same persisted prerequisites before they can
    // stamp the dashboard's authoritative setup_completed_at field.
    $ready = $conn->prepare(
        'SELECT f.farm_name, f.farm_size, f.farm_size_unit, '
        . 'EXISTS(SELECT 1 FROM farm_locations fl WHERE fl.farm_id=f.id AND '
        . '(NULLIF(TRIM(fl.county_name), \'\') IS NOT NULL OR fl.county_id IS NOT NULL OR (fl.latitude IS NOT NULL AND fl.longitude IS NOT NULL))) AS has_location, '
        . 'EXISTS(SELECT 1 FROM farm_crops fc WHERE fc.farm_id=f.id AND fc.is_primary=1 AND NULLIF(TRIM(fc.crop_name), \'\') IS NOT NULL) AS has_primary, '
        . '(SELECT p.agronomic_consent_at FROM farmer_onboarding_progress p WHERE p.user_id=f.user_id LIMIT 1) AS consent_at '
        . 'FROM farms f WHERE f.id=? AND f.user_id=? AND f.status="active" LIMIT 1'
    );
    if (!$ready) throw new RuntimeException('Setup completion validation unavailable');
    $ready->bind_param('ii', $farmId, $userId);
    if (!$ready->execute()) { $ready->close(); throw new RuntimeException('Setup completion validation unavailable'); }
    $record = $ready->get_result()->fetch_assoc() ?: null;
    $ready->close();
    // Same evaluator the dashboard strip, the wizard rail and the notification
    // reminders use (includes/setup_requirements.php). Previously this gate
    // spelled its conditions out by hand, which is how the strip came to show
    // "4/4 · 100%" for a farmer this function was about to refuse.
    $validFarm = $record && vayuma_setup_gate_satisfied(vayuma_setup_eval_flags($record));
    if (!$validFarm) return ['status' => 'requirements_missing'];

    $ins = $conn->prepare('INSERT IGNORE INTO farmer_intelligence_profiles (user_id) VALUES (?)');
    if (!$ins) throw new RuntimeException('Setup completion unavailable');
    $ins->bind_param('i', $userId);
    if (!$ins->execute()) { $ins->close(); throw new RuntimeException('Setup completion unavailable'); }
    $ins->close();

    $now = vayuma_sync_datetime_eat();
    $done = $conn->prepare(
        'UPDATE farmer_intelligence_profiles SET primary_farm_id=?, setup_current_step=3, setup_completed_at=COALESCE(setup_completed_at, ?) WHERE user_id=?'
    );
    if (!$done) throw new RuntimeException('Setup completion unavailable');
    $done->bind_param('isi', $farmId, $now, $userId);
    if (!$done->execute()) { $done->close(); throw new RuntimeException('Setup completion unavailable'); }
    $done->close();

    $sync = syncFarmerDashboardState($conn, $userId, $farmId, true);
    if (($sync['status'] ?? '') !== 'synced') throw new RuntimeException('Setup completion sync unavailable');
    // Tell the farmer, in the Notification Centre, that the engine now has
    // their details — and name the one optional thing still missing, so the
    // message is about their farm rather than a generic congratulations.
    // Deduped per farm, so re-running completion never spams the inbox.
    try {
        require_once __DIR__ . '/../lib/farm_notifications.php';
        $lang = (($_SESSION['vayuma_language'] ?? 'en') === 'sw') ? 'sw' : 'en';
        $copy = vayuma_setup_completion_copy($conn, $userId, $farmId, $lang);
        vayuma_notification_push($conn, $userId, 'setup_complete', $copy['title'], $copy['body'],
            'nc_setup_complete:' . $userId . ':' . $farmId, $farmId, null, null, ['priority' => 'low']);
    } catch (Throwable $notifyFailed) {
        // A notification that cannot be written must never undo a valid setup.
        error_log('VAYUMA setup-complete notice skipped: ' . $notifyFailed->getMessage());
    }
    return $sync;
}

/**
 * Completion message in the farmer's language, naming their farm and the next
 * optional step. Copy lives here (not in includes/lang_setup.php) because this
 * runs inside POST handlers that never load the page dictionary — same rule as
 * the sync-generated checklist text in dashboard_sync.php.
 *
 * @return array{title:string,body:string}
 */
function vayuma_setup_completion_copy($conn, int $userId, int $farmId, string $lang): array
{
    $farmName = '';
    try {
        $stmt = $conn->prepare('SELECT farm_name FROM farms WHERE id = ? AND user_id = ? LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('ii', $farmId, $userId);
            if ($stmt->execute()) $farmName = trim((string)($stmt->get_result()->fetch_assoc()['farm_name'] ?? ''));
            $stmt->close();
        }
    } catch (Throwable $e) { $farmName = ''; }
    $name = $farmName !== '' ? mb_substr($farmName, 0, 60) : ($lang === 'sw' ? 'shamba lako' : 'your farm');

    $nextLabel = '';
    try {
        $state = vayuma_setup_requirements($conn, $userId, $farmId, $lang);
        $nextLabel = (string)($state['next_recommended']['label'] ?? '');
    } catch (Throwable $e) { $nextLabel = ''; }

    if ($lang === 'sw') {
        $title = 'Usajili wa shamba umekamilika';
        $body = $nextLabel !== ''
           ? 'VAYUMA sasa ina taarifa zinazohitajika za ' . $name . '. Ili kupata ushauri bora zaidi: ' . mb_strtolower($nextLabel) . '.'
            : 'Taarifa zote za ' . $name . ' zimekamilika. Vikumbusho vya upanzi, soko na ushauri wa AI vimefunguliwa.';
    } else {
        $title = 'Farm setup complete';
        $body = $nextLabel !== ''
            ? 'VAYUMA now has what it needs for ' . $name . '. To sharpen your advice: ' . mb_strtolower($nextLabel) . '.'
            : 'Everything needed for ' . $name . ' is on file. Planting reminders, market matching and AI advice are now active.';
    }
    return ['title' => $title, 'body' => $body];
}
