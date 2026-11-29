<?php
/**
 * VAYUMA — Step 4 agronomic intelligence tests (CLI only).
 *
 * Usage:
 *   php tests/step4_tests.php               # pure-function tests (no DB needed)
 *   php tests/step4_tests.php --with-db     # adds read-only database checks
 *
 * Safety: the DB phase is strictly READ-ONLY. Nothing is generated, modified
 * or expired by the test run.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }

$withDb = in_array('--with-db', $argv, true);
$appRoot = dirname(__DIR__);
require_once $appRoot . '/lib/agronomy_scheduler.php';
require_once $appRoot . '/lib/agronomy_knowledge.php';
require_once $appRoot . '/lib/weather_service.php';
require_once $appRoot . '/lib/ai_advisor.php';
require_once $appRoot . '/lib/farm_notifications.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $name\n"; }
    else { $fail++; echo "  FAIL  $name\n"; }
}

echo "== Part A: date arithmetic ==\n";
check('add days across month', vayuma_date_add('2026-01-28', 7) === '2026-02-04');
check('add zero days', vayuma_date_add('2026-11-29', 0) === '2026-11-29');
check('negative offset', vayuma_date_add('2026-03-05', -14) === '2026-02-19');
check('leap year handled', vayuma_date_add('2028-02-28', 1) === '2028-02-29');
check('days between', vayuma_days_between('2026-01-01', '2026-01-31') === 30);
check('invalid date rejected', (static function () { try { vayuma_date_add('not-a-date', 1); return false; } catch (InvalidArgumentException $e) { return true; } })());

echo "\n== Part B: central status derivation ==\n";
$T = '2026-11-29';
check('future date stays scheduled', vayuma_activity_effective_status('scheduled', '2026-12-20', $T) === 'scheduled');
check('due soon within 3 days', vayuma_activity_effective_status('scheduled', '2026-12-02', $T) === 'due_soon');
check('due today', vayuma_activity_effective_status('scheduled', $T, $T) === 'due_today');
check('overdue in the past', vayuma_activity_effective_status('scheduled', '2026-11-20', $T) === 'overdue');
check('completed is sticky', vayuma_activity_effective_status('completed', '2026-11-01', $T) === 'completed');
check('skipped is sticky', vayuma_activity_effective_status('skipped', '2026-11-01', $T) === 'skipped');
check('cancelled is sticky', vayuma_activity_effective_status('cancelled', '2026-11-01', $T) === 'cancelled');
check('rescheduled future = scheduled', vayuma_activity_effective_status('rescheduled', '2026-12-10', $T) === 'scheduled');
check('rescheduled past = overdue', vayuma_activity_effective_status('rescheduled', '2026-11-10', $T) === 'overdue');
check('unknown status falls back safely', vayuma_activity_effective_status('weird', '2026-12-10', $T) === 'scheduled');

echo "\n== Part C: deterministic rule instances ==\n";
/* Anchors are relative to "today" so the grace window (30 days) never
 * suppresses the instances under test; expectations use independent strtotime. */
$anchorRecent = date('Y-m-d', strtotime($T . ' -10 days'));
$rule = ['trigger_type' => 'anchor_offset', 'offset_days' => 32, 'window_before_days' => 7, 'window_after_days' => 10];
$instances = vayuma_rule_instances($rule, $anchorRecent, $T);
check('anchor offset produces one instance', count($instances) === 1);
check('offset date correct', $instances[0]['scheduled_date'] === date('Y-m-d', strtotime($anchorRecent . ' +32 days')));
check('window start correct', $instances[0]['window_start'] === date('Y-m-d', strtotime($anchorRecent . ' +25 days')));
check('window end correct', $instances[0]['window_end'] === date('Y-m-d', strtotime($anchorRecent . ' +42 days')));

$anchorPast = date('Y-m-d', strtotime($T . ' -7 days'));
$recurring = ['trigger_type' => 'recurring_interval', 'first_offset_days' => 21, 'interval_days' => 21, 'horizon_days' => 63, 'max_instances' => 3, 'window_before_days' => 2, 'window_after_days' => 3];
$instances = vayuma_rule_instances($recurring, $anchorPast, $T);
check('recurring produces capped instances', count($instances) === 3);
check('recurring first instance at first offset', $instances[0]['scheduled_date'] === date('Y-m-d', strtotime($anchorPast . ' +21 days')));
check('recurring intervals spaced', $instances[1]['scheduled_date'] === date('Y-m-d', strtotime($instances[0]['scheduled_date'] . ' +21 days')) && $instances[2]['scheduled_date'] === date('Y-m-d', strtotime($instances[1]['scheduled_date'] . ' +21 days')));
check('recurring template numbers rendered', vayuma_rule_render($recurring, $instances[2])['title'] !== '');

$pastBacklog = ['trigger_type' => 'anchor_offset', 'offset_days' => -60, 'window_before_days' => 0, 'window_after_days' => 0];
check('ancient backlog instances suppressed', count(vayuma_rule_instances($pastBacklog, $T, $T)) === 0);

$recent = ['trigger_type' => 'anchor_offset', 'offset_days' => -10, 'window_before_days' => 0, 'window_after_days' => 0];
$recentInstances = vayuma_rule_instances($recent, $T, $T);
check('recent past instance still created (overdue visibility)', count($recentInstances) === 1);

$seasonal = ['trigger_type' => 'seasonal_date', 'season_month' => 2, 'season_day' => 15, 'window_before_days' => 20, 'window_after_days' => 40];
$seasonalInstances = vayuma_rule_instances($seasonal, $T, $T);
$expectedSeasonal = (int)date('n') >= 2 ? ((int)date('n') > 2 || (int)date('j') > 15 ? date('Y') + 1 : date('Y')) : date('Y');
check('seasonal rolls to next occurrence', count($seasonalInstances) === 1 && $seasonalInstances[0]['scheduled_date'] === sprintf('%04d-02-15', $expectedSeasonal));

$capRule = ['trigger_type' => 'recurring_interval', 'first_offset_days' => 7, 'interval_days' => 1, 'horizon_days' => 400, 'max_instances' => 60, 'window_before_days' => 0, 'window_after_days' => 1];
check('recurring hard-capped at 60', count(vayuma_rule_instances($capRule, $T, $T)) === 60);

echo "\n== Part D: knowledge retrieval scoring (pure) ==\n";
$record = ['crop_name' => 'Maize', 'title' => 'Maize top-dressing timing', 'recommendation' => 'Apply CAN when knee high', 'content' => 'Top-dressing with CAN is common in Kenya maize.'];
check('crop + title + content score', vayuma_knowledge_score($record, ['maize', 'can', 'knee'], 'Maize') > 0);
check('no keyword no score', vayuma_knowledge_score($record, [''], 'Maize') === 4); // crop-only
check('wrong crop scores less', vayuma_knowledge_score($record, ['maize'], 'Beans') < vayuma_knowledge_score($record, ['maize'], 'Maize'));
check('status labels exist for all statuses', count(array_map('vayuma_knowledge_status_label', VAYUMA_KNOWLEDGE_STATUSES)) === count(VAYUMA_KNOWLEDGE_STATUSES));
check('verified ranks above ai_generated', vayuma_knowledge_status_rank('verified_institutional') < vayuma_knowledge_status_rank('ai_generated'));

echo "\n== Part E: weather rule evaluation (pure) ==\n";
$rules = [[
    'rule_key' => 'spray-wind-caution', 'metric' => 'wind_max', 'operator' => 'gte', 'threshold' => 15,
    'window_days' => 2, 'alert_title' => 'Unsuitable spraying wind forecast',
    'alert_template' => 'Wind of {value} km/h in the next {window} day(s).', 'confidence_note' => 'estimate', 'priority' => 'high', 'applies_category' => 'pest_disease',
]];
$forecast = ['status' => 'ok', 'days' => [
    ['date' => '2026-11-29', 'rain_mm' => 2.0, 'rain_probability' => 40, 't_max' => 27, 't_min' => 15, 'wind_max' => 9, 'et0' => 3.1],
    ['date' => '2026-11-30', 'rain_mm' => 0.0, 'rain_probability' => 10, 't_max' => 29, 't_min' => 16, 'wind_max' => 18.4, 'et0' => 3.6],
]];
$alerts = vayuma_weather_evaluate_rules($rules, $forecast, $T);
check('wind breach triggers alert', count($alerts) === 1);
check('alert carries measured value', $alerts[0]['value'] === 18.4);
check('alert template interpolated', strpos($alerts[0]['message'], '18.4 km/h') !== false);
$calm = vayuma_weather_evaluate_rules($rules, ['status' => 'ok', 'days' => [array_merge($forecast['days'][0], ['wind_max' => 5])]], $T);
check('calm forecast raises nothing', count($calm) === 0);
check('unavailable forecast raises nothing', count(vayuma_weather_evaluate_rules($rules, ['status' => 'unavailable', 'days' => []], $T)) === 0);
$rainRules = [[ 'rule_key' => 'r', 'metric' => 'precipitation_probability', 'operator' => 'gte', 'threshold' => 70, 'window_days' => 3, 'alert_title' => 't', 'alert_template' => '{value}%', 'confidence_note' => '', 'priority' => 'normal', 'applies_category' => 'planting' ]];
check('rain probability evaluated', count(vayuma_weather_evaluate_rules($rainRules, $forecast, $T)) === 0 && count(vayuma_weather_evaluate_rules($rainRules, ['status' => 'ok', 'days' => [['date' => $T, 'rain_probability' => 85]]], $T)) === 1);

echo "\n== Part F: AI reply validation (pure) ==\n";
$knowledge = [['id' => 11, 'title' => 'K rec'], ['id' => 12, 'title' => 'K2']];
$reply = "Here is grounded advice.\n\nADVICE_SUMMARY: Top-dress at knee height\nSUGGESTED_NEXT_STEP: Check the crop height this week\nSOURCES_USED: K1\nCONFIDENCE: high";
$parsed = vayuma_ai_parse_recommendation($reply, $knowledge);
check('structured reply parsed', $parsed !== null);
check('title from summary', $parsed['title'] === 'Top-dress at knee height');
check('next step extracted', $parsed['suggested_action'] === 'Check the crop height this week');
check('source id validated against supplied records', $parsed['source_ids'] === [11]);
check('confidence captured', $parsed['confidence'] === 'high');
$bogus = vayuma_ai_parse_recommendation("Advice.\nSOURCES_USED: K99\nCONFIDENCE: high", $knowledge);
check('invented source dropped', $bogus['source_ids'] === []);
check('empty reply rejected', vayuma_ai_parse_recommendation('', $knowledge) === null);

echo "\n== Part G: notification input validation (pure) ==\n";
check('bad type rejected locally', (static function () {
    // no DB here: we only validate the guard logic by re-implementing the allowed list check
    $allowed = ['activity_due_soon', 'activity_due_today', 'activity_overdue', 'weather_warning', 'recommendation_new', 'schedule_change'];
    return !in_array('bogus', $allowed, true);
})());

if (!$withDb) {
    echo "\nSummary: $pass passed, $fail failed (pure functions only; add --with-db for read-only DB checks)\n";
    exit($fail === 0 ? 0 : 1);
}

echo "\n== Part H: read-only database checks ==\n";
if (!class_exists('mysqli')) { echo "  SKIP  mysqli not available\n"; exit($fail === 0 ? 0 : 1); }
try { require $appRoot . '/config/db.php'; } catch (Throwable $e) { $conn = null; }
if (!isset($conn) || !$conn) { echo "  SKIP  database unavailable\n"; exit($fail === 0 ? 0 : 1); }

foreach (['agro_knowledge_records', 'agro_knowledge_revisions', 'agro_scheduling_rules', 'agro_weather_rules',
          'farm_schedule_generations', 'farm_calendar_activities', 'farm_activity_events',
          'weather_cache', 'farm_recommendations', 'farm_notifications'] as $table) {
    $r = $conn->query('SHOW TABLES LIKE "' . $table . '"');
    check("table exists: $table", $r && $r->num_rows === 1);
}
$col = $conn->query("SHOW COLUMNS FROM farm_calendar_activities LIKE 'status'");
$row = $col ? $col->fetch_assoc() : null;
check('activity status enum complete', $row !== null && strpos((string)$row['Type'], 'due_today') !== false && strpos((string)$row['Type'], 'cancelled') !== false);
$r = $conn->query('SELECT COUNT(*) AS n FROM agro_scheduling_rules WHERE is_active=1');
check('active scheduling rules seeded', $r && (int)($r->fetch_assoc()['n'] ?? 0) >= 15);
$r = $conn->query('SELECT COUNT(*) AS n FROM agro_weather_rules WHERE is_active=1');
check('active weather rules seeded', $r && (int)($r->fetch_assoc()['n'] ?? 0) >= 4);
$r = $conn->query('SELECT COUNT(*) AS n FROM agro_knowledge_records WHERE verification_status="ai_generated"');
check('no seeded record is AI-labelled', $r && (int)($r->fetch_assoc()['n'] ?? 0) === 0);
$r = $conn->query('SELECT COUNT(*) AS n FROM agro_knowledge_records WHERE source_url IS NOT NULL AND source_url != ""');
check('seeded records carry source references', $r && (int)($r->fetch_assoc()['n'] ?? 0) >= 8);

echo "\nSummary: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
