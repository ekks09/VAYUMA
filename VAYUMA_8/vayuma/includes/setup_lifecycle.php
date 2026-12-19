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
        'SELECT f.farm_name, f.farm_size, f.farm_size_unit, f.land_tenure, '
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
    $validFarm = $record
        && trim((string)($record['farm_name'] ?? '')) !== ''
        && is_numeric($record['farm_size'] ?? null) && (float)$record['farm_size'] > 0
        && in_array(strtolower(trim((string)($record['farm_size_unit'] ?? ''))), ['acres', 'hectares'], true)
        && trim((string)($record['land_tenure'] ?? '')) !== ''
        && (int)($record['has_location'] ?? 0) === 1
        && (int)($record['has_primary'] ?? 0) === 1
        && !empty($record['consent_at']);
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
    return $sync;
}
