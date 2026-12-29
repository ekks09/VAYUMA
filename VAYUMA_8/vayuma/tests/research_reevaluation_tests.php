<?php
/**
 * Deterministic tests for editorial re-evaluation (planner, apply gate, writer SQL).
 * The writer is tested against a fake mysqli-like object that checks bind type
 * letters against argument counts. This is MOCKED, not TiDB integration.
 * Usage: php tests/research_reevaluation_tests.php
 */
declare(strict_types=1);
require __DIR__ . '/../lib/community/research_reevaluation.php';

$passed = 0; $failed = 0;
function check(bool $ok, string $name, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) { $passed++; echo "PASS  $name\n"; return; }
    $failed++; echo "FAIL  $name" . ($detail !== '' ? "  [$detail]" : '') . "\n";
}

$sources = [
    ['id' => 'fao', 'name' => 'FAO', 'enabled' => true, 'public_feed_eligible' => true, 'auto_publish' => true, 'terms_status' => 'reviewed_allowed'],
    ['id' => 'kalro', 'name' => 'KALRO', 'enabled' => true, 'public_feed_eligible' => true, 'auto_publish' => false, 'terms_status' => 'unknown'],
    ['id' => 'off', 'name' => 'Disabled Desk', 'enabled' => false, 'public_feed_eligible' => true, 'auto_publish' => true, 'terms_status' => 'reviewed_allowed'],
    ['id' => 'dup1', 'name' => 'Twin', 'enabled' => true, 'public_feed_eligible' => true, 'auto_publish' => true, 'terms_status' => 'reviewed_allowed'],
    ['id' => 'dup2', 'name' => 'Twin', 'enabled' => true, 'public_feed_eligible' => true, 'auto_publish' => true, 'terms_status' => 'reviewed_allowed'],
];
$base = ['reviewed_by' => null, 'published_at' => '2026-12-20 08:00:00', 'policy_reason' => 'old'];
$rows = [
    // Stale: was rejected under old rules, now a relevant reviewed-allowed item from FAO
    ['external_id' => 'r1', 'source_name' => 'FAO', 'title' => 'Farmers adopt climate-smart maize irrigation',
     'excerpt' => 'Smallholder crop trials in Kenya.', 'editorial_status' => 'rejected', 'source_terms_status' => 'unknown',
     'public_feed_eligible' => 0] + $base,
    // Human-reviewed: must never be planned, whatever the rules say
    ['external_id' => 'r2', 'source_name' => 'FAO', 'title' => 'Farmers adopt climate-smart maize irrigation',
     'excerpt' => 'Smallholder crop trials.', 'editorial_status' => 'rejected', 'source_terms_status' => 'unknown',
     'public_feed_eligible' => 0] + array_merge($base, ['reviewed_by' => 7]),
    // Terms unknown: must not become publishable automatically
    ['external_id' => 'r3', 'source_name' => 'KALRO', 'title' => 'Dairy cattle feeding practices explained',
     'excerpt' => 'Dairy ration guidance.', 'editorial_status' => 'approved', 'source_terms_status' => 'reviewed_allowed',
     'public_feed_eligible' => 1] + $base,
    // Disabled source: a previously approved row must be hidden
    ['external_id' => 'r4', 'source_name' => 'Disabled Desk', 'title' => 'Maize farmers in Kenya',
     'excerpt' => 'Crop news.', 'editorial_status' => 'approved', 'source_terms_status' => 'reviewed_allowed',
     'public_feed_eligible' => 1] + $base,
    // Ambiguous source name (two manifest entries): hidden, never guessed
    ['external_id' => 'r5', 'source_name' => 'Twin', 'title' => 'Maize farmers in Kenya',
     'excerpt' => 'Crop news.', 'editorial_status' => 'approved', 'source_terms_status' => 'reviewed_allowed',
     'public_feed_eligible' => 1] + $base,
    // Unknown source name: hidden
    ['external_id' => 'r6', 'source_name' => 'Nobody', 'title' => 'Maize farmers in Kenya',
     'excerpt' => '', 'editorial_status' => 'approved', 'source_terms_status' => 'reviewed_allowed',
     'public_feed_eligible' => 1] + $base,
    // Already current: FAO, relevant, rejected? no -> approved already matching the rule
    ['external_id' => 'r7', 'source_name' => 'FAO', 'title' => 'Farmers adopt climate-smart maize irrigation',
     'excerpt' => 'Smallholder crop trials in Kenya.', 'editorial_status' => 'approved', 'source_terms_status' => 'reviewed_allowed',
     'public_feed_eligible' => 1, 'policy_reason' => 'auto_policy'] + $base,
];

$plan = vayuma_research_reevaluate_plan($rows, $sources);
$byId = [];
foreach ($plan['changes'] as $c) $byId[$c['external_id']] = $c;

check($plan['mode'] === 'dry_run', 'planning is dry-run by default');
check(!isset($byId['r2']), 'human-reviewed row is never planned');
check(($plan['skipped']['human_reviewed'] ?? 0) === 1, 'human-reviewed row is counted as skipped');
check(isset($byId['r1']) && $byId['r1']['after']['editorial_status'] === 'approved' && $byId['r1']['after']['public_feed_eligible'] === 1,
    'stale rejected FAO item is re-approved under the current rules');
check(isset($byId['r3']) && $byId['r3']['after']['editorial_status'] === 'needs_review' && $byId['r3']['after']['public_feed_eligible'] === 0,
    'unknown terms are never automatically publishable (previously approved row is demoted)');
check(isset($byId['r4']) && $byId['r4']['after']['public_feed_eligible'] === 0 && $byId['r4']['after']['policy_reason'] === 'source_not_enabled',
    'row from a disabled source is hidden');
check(isset($byId['r5']) && $byId['r5']['after']['policy_reason'] === 'source_not_resolved', 'ambiguous source name is hidden, not guessed');
check(isset($byId['r6']) && $byId['r6']['after']['public_feed_eligible'] === 0, 'unknown source name is hidden');
check(!isset($byId['r7']), 'an already-current row is not planned again (idempotent)');
check(($plan['skipped']['already_current'] ?? 0) === 1, 'already-current row is counted as skipped');

// Idempotence: applying the plan to the rows, then re-planning, yields no changes.
$applied = $rows;
foreach ($applied as $i => $row) {
    if (isset($byId[$row['external_id']])) {
        $applied[$i] = array_merge($row, $byId[$row['external_id']]['after']);
    }
}
$replan = vayuma_research_reevaluate_plan($applied, $sources);
check(count($replan['changes']) === 0, 're-planning after apply produces no changes (idempotent)', (string)count($replan['changes']));

// Bounded: limit is enforced and reported.
$many = [];
for ($i = 0; $i < 12; $i++) {
    $many[] = ['external_id' => "b$i", 'source_name' => 'FAO', 'title' => "Maize farmers in Kenya $i",
        'excerpt' => 'Crop news.', 'editorial_status' => 'rejected', 'source_terms_status' => 'unknown',
        'public_feed_eligible' => 0] + $base;
}
$bounded = vayuma_research_reevaluate_plan($many, $sources, 5);
check(count($bounded['changes']) === 5 && $bounded['truncated'] === true, 'a run is bounded to the requested limit and reports truncation');
$capped = vayuma_research_reevaluate_plan($many, $sources, 100000);
check(count($capped['changes']) === 12, 'a limit above the hard maximum is clamped, all 12 planned');

// Apply gate: refuses without actor or confirmation.
$writes = 0;
$writer = static function () use (&$writes): bool { $writes++; return true; };
$threw = fn(callable $f) => (function () use ($f) { try { $f(); return false; } catch (InvalidArgumentException) { return true; } })();
check($threw(fn() => vayuma_research_reevaluate_apply($plan, 0, VAYUMA_REEVALUATION_CONFIRM, $writer)), 'apply refuses without an actor');
check($threw(fn() => vayuma_research_reevaluate_apply($plan, 3, 'yes', $writer)), 'apply refuses without the confirmation token');
check($writes === 0, 'refused applies write nothing');
$applyResult = vayuma_research_reevaluate_apply($plan, 3, VAYUMA_REEVALUATION_CONFIRM, $writer);
check($applyResult === ['applied' => count($plan['changes']), 'conflicts' => 0, 'failed' => 0] && $writes === count($plan['changes']),
    'confirmed apply writes exactly the planned changes');
$conflict = vayuma_research_reevaluate_apply($plan, 3, VAYUMA_REEVALUATION_CONFIRM, static fn(): bool => false);
check($conflict['conflicts'] === count($plan['changes']) && $conflict['applied'] === 0, 'a stale row (compare-and-set miss) is a conflict, not an overwrite');
$throwing = vayuma_research_reevaluate_apply($plan, 3, VAYUMA_REEVALUATION_CONFIRM, static function (): bool { throw new RuntimeException('x'); });
check($throwing['failed'] === count($plan['changes']), 'a writer failure is counted and the run continues');

// --- Writer SQL against a fake mysqli: type letters must match argument counts ---
final class ReevalFakeStmt
{
    public int $affected_rows = 1;
    public array $calls = [];
    public function __construct(public string $sql) {}
    public function bind_param(string $types, mixed &...$vars): bool
    {
        $placeholders = substr_count($this->sql, '?');
        if (strlen($types) !== count($vars) || $placeholders !== count($vars)) {
            throw new RuntimeException("bind mismatch: types=" . strlen($types) . " vars=" . count($vars) . " placeholders=$placeholders");
        }
        $this->calls[] = $vars;
        return true;
    }
    public function execute(): bool { return true; }
    public function close(): bool { return true; }
}
final class ReevalFakeConn extends mysqli
{
    public array $stmts = [];
    public function __construct() {}
    #[\ReturnTypeWillChange]
    public function prepare(string $query, ...$rest) { return $this->stmts[] = new ReevalFakeStmt($query); }
}
$fake = new ReevalFakeConn();
$writerSql = null;
try {
    $w = vayuma_research_reevaluate_db_writer($fake);
    $ok = $w($plan['changes'][0], 3, VAYUMA_RESEARCH_POLICY_VERSION);
    check($ok === true, 'DB writer binds every parameter with a matching type letter');
} catch (Throwable $e) {
    check(false, 'DB writer binds every parameter with a matching type letter', $e->getMessage());
}
check(count($fake->stmts) === 2 && str_contains($fake->stmts[0]->sql, 'reviewed_by IS NULL')
    && str_contains($fake->stmts[0]->sql, 'editorial_status=?'), 'DB writer update is guarded by reviewed_by IS NULL and the before-state');

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
