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

function vayuma_complete_farmer_setup(mysqli $conn, int $userId, int $farmId): array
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
