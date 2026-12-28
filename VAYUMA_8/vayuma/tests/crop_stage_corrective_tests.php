<?php
/**
 * Corrective-pass tests for crop stage locking (pure PHP, no database).
 * Run: php tests/crop_stage_corrective_tests.php
 * Database behaviour (transactions, locks, information_schema) is NOT covered here.
 */
require_once __DIR__ . '/../lib/farmer_hub_intelligence.php';
require_once __DIR__ . '/../lib/crop_stage_service.php';

$failures = 0;
$total = 0;
function check(string $name, bool $ok): void {
    global $failures, $total;
    $total++;
    if (!$ok) { $failures++; echo "FAIL: $name\n"; } else { echo "ok: $name\n"; }
}

// Reconcile rules: locked crops are never removed or re-dated by a farm save.
check('unlocked crop may be removed', vayuma_crop_lock_reconcile_error('Maize', false, true, false) === null);
check('unlocked crop may change anchor', vayuma_crop_lock_reconcile_error('Maize', false, false, true) === null);
$removeMsg = vayuma_crop_lock_reconcile_error('Maize', true, true, false);
check('locked crop removal is refused', is_string($removeMsg) && str_contains($removeMsg, 'cannot be removed'));
$anchorMsg = vayuma_crop_lock_reconcile_error('Maize', true, false, true);
check('locked crop anchor change is refused', is_string($anchorMsg) && str_contains($anchorMsg, 'cannot be changed'));
check('locked crop with unchanged fields is allowed', vayuma_crop_lock_reconcile_error('Maize', true, false, false) === null);
check('refusal names the crop', str_starts_with((string)vayuma_crop_lock_reconcile_error('Tomato', true, true, false), 'Tomato '));
check('refusal has a fallback name', str_starts_with((string)vayuma_crop_lock_reconcile_error('', true, true, false), 'This crop '));

// Anchor comparison: identical dates (including both null) are not changes.
check('same planting date is not a change', vayuma_crop_anchor_changed('2026-05-01', null, '2026-05-01', null) === false);
check('both null is not a change', vayuma_crop_anchor_changed(null, null, null, null) === false);
check('changed planting date is a change', vayuma_crop_anchor_changed('2026-05-01', null, '2026-05-08', null) === true);
check('cleared establishment date is a change', vayuma_crop_anchor_changed(null, '2026-05-01', null, null) === true);
check('null to a date is a change', vayuma_crop_anchor_changed(null, null, '2026-05-01', null) === true);

// Conflict classification: retry only transaction conflicts, never generic errors.
check('deadlock 1213 is a conflict', vayuma_crop_stage_is_conflict(new RuntimeException('x', 1213)));
check('lock wait 1205 is a conflict', vayuma_crop_stage_is_conflict(new RuntimeException('x', 1205)));
check('TiDB write conflict 9007 is a conflict', vayuma_crop_stage_is_conflict(new RuntimeException('x', 9007)));
check('message-based write conflict is a conflict', vayuma_crop_stage_is_conflict(new RuntimeException('Write conflict on commit')));
check('generic failure is not a conflict', !vayuma_crop_stage_is_conflict(new RuntimeException('syntax error', 1064)));

// Service surface: every writer goes through the shared functions.
$svc = (string)file_get_contents(__DIR__ . '/../lib/crop_stage_service.php');
check('service exposes set, lock, clear', str_contains($svc, 'function vayuma_crop_stage_set') && str_contains($svc, 'function vayuma_crop_stage_lock(') && str_contains($svc, 'function vayuma_crop_stage_clear('));
check('service runs no request-time DDL', !preg_match('/\bALTER\s+TABLE\b|\bCREATE\s+TABLE\b/i', $svc));
check('service checks column presence read-only', str_contains($svc, 'information_schema'));

// Migration: additive, idempotent, versioned, nothing dropped.
$mig = (string)file_get_contents(__DIR__ . '/../database/migrations/2026_12_crop_stage_lock.sql');
check('migration adds stage_locked_at as nullable DATETIME', (bool)preg_match('/stage_locked_at`?\s+DATETIME\s+NULL/i', $mig));
check('migration adds stage_locked_by as nullable INT', (bool)preg_match('/stage_locked_by`?\s+INT\s+NULL/i', $mig));
check('migration is guarded by information_schema', substr_count(strtolower($mig), 'information_schema') >= 2);
check('migration drops nothing', !preg_match('/\b(DROP|DELETE|TRUNCATE|RENAME)\b/i', $mig));

echo "\n$total checks, $failures failed\n";
exit($failures > 0 ? 1 : 0);
