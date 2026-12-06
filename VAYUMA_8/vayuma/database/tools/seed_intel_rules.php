<?php
/**
 * VAYUMA — Seed the agronomy_checklist_rules catalog from the Kenyan crop &
 * livestock knowledge base (lib/farm_intel_kb.php).
 *
 * The dashboard engine builds To-Dos straight from the KB file so guidance
 * works even before seeding; the catalog keeps rule_id on daily_farm_todos
 * meaningful for audits and future admin curation.
 *
 * Idempotent: INSERT ... ON DUPLICATE KEY UPDATE on rule_code, so re-running
 * after a KB copy change refreshes the catalog without duplicating rows.
 *
 * Usage:
 *   php database/tools/seed_intel_rules.php [--dry-run]
 * Run from the vayuma/ directory after applying
 * database/migrations/2026_12_farm_intelligence.sql.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$dryRun = in_array('--dry-run', $argv ?? [], true);

require_once __DIR__ . '/../../lib/farm_intel_kb.php';

$kb = vayuma_intel_kb();
$rows = [];
foreach ($kb as $entKey => $def) {
    $type = (string)($def['type'] ?? 'crop');
    if (!in_array($type, ['crop', 'livestock', 'general'], true)) $type = 'crop';
    foreach ((array)($def['rules'] ?? []) as $rule) {
        $st = $rule['st'] ?? '*';
        $stage = '*';
        if (is_array($st)) {
            $stage = in_array('*', $st, true) ? '*' : implode(',', array_slice($st, 0, 8));
        } elseif (is_string($st) && $st !== '') {
            $stage = $st;
        }
        $wx = $rule['wx'] ?? null;
        $rows[] = [
            'rule_code' => (string)$rule['code'],
            'enterprise_type' => $type,
            'enterprise_key' => (string)$entKey,
            'stage_code' => $stage,
            'cadence' => (string)($rule['cad'] ?? 'daily_morning'),
            'priority' => max(1, min(100, (int)($rule['pri'] ?? 50))),
            'title_en' => (string)$rule['t'][0],
            'title_sw' => (string)$rule['t'][1],
            'beg_en' => (string)$rule['beg'][0],
            'beg_sw' => (string)$rule['beg'][1],
            'exp_en' => (string)$rule['exp'][0],
            'exp_sw' => (string)$rule['exp'][1],
            'why_en' => (string)$rule['why'][0],
            'why_sw' => (string)$rule['why'][1],
            'wx_json' => is_array($wx) ? json_encode($wx, JSON_UNESCAPED_UNICODE) : null,
            'route' => ($rule['route'] ?? '') !== '' ? (string)$rule['route'] : null,
            'ai' => ($rule['ai'] ?? '') !== '' ? (string)$rule['ai'] : null,
        ];
    }
}

printf("KB v%s: %d enterprises, %d rules%s\n", VAYUMA_INTEL_KB_VERSION, count($kb), count($rows), $dryRun ? ' (dry run)' : '');
if ($dryRun) {
    foreach ($rows as $row) echo '  ' . $row['rule_code'] . "\n";
    exit(0);
}

require_once __DIR__ . '/../../config/db.php';

try {
    $probe = $conn->query('SELECT COUNT(*) AS n FROM agronomy_checklist_rules');
    if (!$probe) throw new RuntimeException('catalog table unreadable');
    $probe->close();
} catch (Throwable $e) {
    fwrite(STDERR, "Apply database/migrations/2026_12_farm_intelligence.sql first.\n");
    exit(1);
}

$sql = 'INSERT INTO agronomy_checklist_rules (rule_code, enterprise_type, enterprise_key, stage_code, cadence, priority_score,'
    . ' title_en, title_sw, action_beginner_en, action_beginner_sw, action_experienced_en, action_experienced_sw,'
    . ' why_matters_en, why_matters_sw, weather_conditions_json, target_route, ai_prompt_template)'
    . ' VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
    . ' ON DUPLICATE KEY UPDATE enterprise_type=VALUES(enterprise_type), enterprise_key=VALUES(enterprise_key),'
    . ' stage_code=VALUES(stage_code), cadence=VALUES(cadence), priority_score=VALUES(priority_score),'
    . ' title_en=VALUES(title_en), title_sw=VALUES(title_sw),'
    . ' action_beginner_en=VALUES(action_beginner_en), action_beginner_sw=VALUES(action_beginner_sw),'
    . ' action_experienced_en=VALUES(action_experienced_en), action_experienced_sw=VALUES(action_experienced_sw),'
    . ' why_matters_en=VALUES(why_matters_en), why_matters_sw=VALUES(why_matters_sw),'
    . ' weather_conditions_json=VALUES(weather_conditions_json), target_route=VALUES(target_route),'
    . ' ai_prompt_template=VALUES(ai_prompt_template)';
$stmt = $conn->prepare($sql);
if (!$stmt) {
    fwrite(STDERR, "Prepare failed.\n");
    exit(1);
}
$inserted = 0;
foreach ($rows as $row) {
    $stmt->bind_param('sssssisssssssssss',
        $row['rule_code'], $row['enterprise_type'], $row['enterprise_key'], $row['stage_code'],
        $row['cadence'], $row['priority'], $row['title_en'], $row['title_sw'],
        $row['beg_en'], $row['beg_sw'], $row['exp_en'], $row['exp_sw'],
        $row['why_en'], $row['why_sw'], $row['wx_json'], $row['route'], $row['ai']);
    if ($stmt->execute()) $inserted++;
}
$stmt->close();
echo "Upserted {$inserted}/" . count($rows) . " rules into agronomy_checklist_rules.\n";
exit($inserted === count($rows) ? 0 : 1);
