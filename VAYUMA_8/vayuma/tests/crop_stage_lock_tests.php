<?php
/**
 * Pure rule tests for the crop stage service (no database).
 * Run: php tests/crop_stage_lock_tests.php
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

$today = '2026-06-01';
$planted = ['category' => 'crop', 'crop_category' => 'crop', 'planting_date' => '2026-05-01', 'current_stage' => null];
$unplanted = ['crop_category' => 'crop', 'planting_date' => '2026-07-01', 'current_stage' => null];
$livestock = ['crop_category' => 'livestock', 'planting_date' => null, 'current_stage' => null];

check('planted crop accepts any of the 8 stages (grain_fill)', vayuma_crop_stage_validate($planted, 'grain_fill', $today) === null);
check('planted crop accepts post_harvest', vayuma_crop_stage_validate($planted, 'post_harvest', $today) === null);
check('unknown key rejected', vayuma_crop_stage_validate($planted, 'maturity', $today) !== null);
check('5-stage legacy key "fruiting" rejected as a write', vayuma_crop_stage_validate($planted, 'fruiting', $today) !== null);
check('livestock accepts its 4 stages', vayuma_crop_stage_validate($livestock, 'producing', $today) === null);
check('livestock rejects crop stage', vayuma_crop_stage_validate($livestock, 'flowering', $today) !== null);
check('unplanted: jump of 2+ steps rejected', vayuma_crop_stage_validate($unplanted, 'vegetative', $today) !== null);
check('unplanted: one step from land_prep allowed', vayuma_crop_stage_validate($unplanted + ['current_stage' => 'land_prep'], 'planting', $today) === null);
check('unplanted: from unset (index 0) to planting allowed', vayuma_crop_stage_validate($unplanted, 'planting', $today) === null);

$keys = vayuma_crop_stage_allowed_keys(['crop_category' => 'crop']);
check('crop model has exactly 8 keys', count($keys) === 8);
check('crop model order starts land_prep and ends post_harvest', $keys[0] === 'land_prep' && $keys[7] === 'post_harvest');

echo "\n$total checks, $failures failed\n";
exit($failures === 0 ? 0 : 1);
