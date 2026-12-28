<?php
/**
 * Atomic stage idempotency: control-flow tests against an IN-MEMORY, transactional
 * fake of the four tables involved. This is NOT MySQL or TiDB. It proves the
 * service's commit/rollback decisions and key handling, not InnoDB/TiDB locking.
 * Real database behaviour is covered only by the deployment checks in docs.
 *
 * Run: php tests/stage_idempotency_tests.php                     (migration applied)
 *      STAGE_IDEM_MIGRATION=missing php tests/stage_idempotency_tests.php
 */
require_once __DIR__ . '/../lib/crop_stage_service.php';

final class FakeResult {
    public function __construct(private array $rows) {}
    public function fetch_assoc() { return $this->rows ? array_shift($this->rows) : null; }
    public function fetch_row() { $r = $this->fetch_assoc(); return $r === null ? null : array_values($r); }
}

final class FakeStmt {
    public int $errno = 0;
    private array $params = [];
    public function __construct(private FakeDb $db, private string $sql) {}
    public function bind_param(string $types, &...$vars): bool { $this->params = $vars; return true; }
    public function execute(): bool { $this->errno = 0; return $this->db->run($this->sql, $this->params, $this); }
    public function get_result(): FakeResult { return new FakeResult($this->db->takeRows()); }
    public function close(): bool { return true; }
}

final class FakeDb {
    public array $t = ['farms' => [], 'farm_crops' => [], 'farm_activities' => [], 'synced_mutations' => []];
    public int $stageUpdates = 0;
    public ?string $failStageUpdate = null;
    public bool $migrationReady = true;
    private ?array $snapshot = null;
    private array $rows = [];
    public function begin_transaction(): bool { $this->snapshot = $this->t; return true; }
    public function commit(): bool { $this->snapshot = null; return true; }
    public function rollback(): bool { if ($this->snapshot !== null) $this->t = $this->snapshot; $this->snapshot = null; return true; }
    public function prepare(string $sql) { return new FakeStmt($this, $sql); }
    public function query(string $sql) {
        if (str_contains($sql, 'information_schema')) return new FakeResult([['n' => $this->migrationReady ? 2 : 0]]);
        return false;
    }
    public function takeRows(): array { $r = $this->rows; $this->rows = []; return $r; }

    public function run(string $sql, array $p, FakeStmt $stmt): bool {
        if (str_starts_with($sql, 'SELECT fc.*')) {
            [$cropId, $userId] = $p;
            foreach ($this->t['farm_crops'] as $c) {
                foreach ($this->t['farms'] as $f) {
                    if ($f['id'] === $c['farm_id'] && $f['user_id'] === $userId && $f['status'] === 'active' && $c['id'] === $cropId) {
                        $this->rows = [$c]; return true;
                    }
                }
            }
            $this->rows = []; return true;
        }
        if (str_starts_with($sql, 'SELECT id FROM farms WHERE id=? AND user_id=?')) {
            [$farmId, $userId] = $p;
            $this->rows = array_values(array_filter([...$this->t['farms']], fn($f) => $f['id'] === $farmId && $f['user_id'] === $userId));
            $this->rows = array_map(fn($f) => ['id' => $f['id']], $this->rows);
            return true;
        }
        if (str_starts_with($sql, 'INSERT INTO farm_activities')) { $this->t['farm_activities'][] = ['farm_id' => $p[0], 'desc' => $p[3]]; return true; }
        if (str_starts_with($sql, 'UPDATE farm_crops SET current_stage')) {
            if ($this->failStageUpdate !== null) throw new RuntimeException('simulated stage write failure');
            [$stage, $cropId] = $p;
            foreach ($this->t['farm_crops'] as $i => $c) if ($c['id'] === $cropId) $this->t['farm_crops'][$i]['current_stage'] = $stage;
            $this->stageUpdates++;
            return true;
        }
        if (str_starts_with($sql, 'INSERT INTO synced_mutations')) {
            [$userId, $key, $endpoint, $hash] = $p;
            foreach ($this->t['synced_mutations'] as $m) {
                if ($m['user_id'] === $userId && $m['idempotency_key'] === $key) {
                    $stmt->errno = 1062;
                    throw new RuntimeException('Duplicate entry for key PRIMARY', 1062);
                }
            }
            $this->t['synced_mutations'][] = ['user_id' => $userId, 'idempotency_key' => $key, 'endpoint' => $endpoint, 'request_hash' => $hash, 'result_json' => null];
            return true;
        }
        if (str_starts_with($sql, 'SELECT request_hash, result_json FROM synced_mutations')) {
            [$userId, $key] = $p;
            foreach ($this->t['synced_mutations'] as $m) {
                if ($m['user_id'] === $userId && $m['idempotency_key'] === $key) { $this->rows = [['request_hash' => $m['request_hash'], 'result_json' => $m['result_json']]]; return true; }
            }
            $this->rows = []; return true;
        }
        if (str_starts_with($sql, 'UPDATE synced_mutations SET result_json')) {
            [$json, $userId, $key] = $p;
            foreach ($this->t['synced_mutations'] as $i => $m) {
                if ($m['user_id'] === $userId && $m['idempotency_key'] === $key) $this->t['synced_mutations'][$i]['result_json'] = $json;
            }
            return true;
        }
        throw new LogicException('Unexpected SQL in fake: ' . substr($sql, 0, 80));
    }
}

function seed(): FakeDb {
    $db = new FakeDb();
    $db->t['farms'] = [['id' => 1, 'user_id' => 7, 'status' => 'active'], ['id' => 2, 'user_id' => 8, 'status' => 'active']];
    $db->t['farm_crops'] = [
        ['id' => 10, 'farm_id' => 1, 'crop_name' => 'Maize', 'crop_category' => 'crop', 'planting_date' => '2026-05-01', 'current_stage' => 'vegetative', 'stage_locked_at' => null],
        ['id' => 11, 'farm_id' => 1, 'crop_name' => 'Beans', 'crop_category' => 'crop', 'planting_date' => '2026-05-01', 'current_stage' => 'sowing', 'stage_locked_at' => null],
        ['id' => 12, 'farm_id' => 1, 'crop_name' => 'Kale', 'crop_category' => 'crop', 'planting_date' => '2026-05-01', 'current_stage' => 'vegetative', 'stage_locked_at' => '2026-06-01 10:00:00'],
    ];
    return $db;
}
const KEY = 'a1b2c3d4-0000-4000-8000-000000000001';
const TODAY = '2026-12-28';

$failures = 0; $total = 0;

/* Migration-missing mode runs alone: vayuma_sync_ready() caches per process. */
if (getenv('STAGE_IDEM_MIGRATION') === 'missing') {
    $db = seed();
    $db->migrationReady = false;
    $closed = vayuma_crop_stage_set($db, 7, 10, 'flowering', 'vegetative', TODAY, KEY);
    check('migration missing + key: 503 (fail closed), nothing written', $closed['ok'] === false && $closed['status'] === 503 && $db->t['farm_crops'][0]['current_stage'] === 'vegetative' && $db->stageUpdates === 0);
    $plain = vayuma_crop_stage_set($db, 7, 10, 'flowering', 'vegetative', TODAY, null);
    check('migration missing + no key: plain save still applies', $plain['ok'] === true && $db->t['farm_crops'][0]['current_stage'] === 'flowering');
    echo "\n$total checks, $failures failed\n";
    exit($failures > 0 ? 1 : 0);
}

function check(string $name, bool $ok): void { global $failures, $total; $total++; if (!$ok) { $failures++; echo "FAIL: $name\n"; } else { echo "ok: $name\n"; } }



// 1. Successful apply: stage, claim and result commit together.
$db = seed();
$r = vayuma_crop_stage_set($db, 7, 10, 'flowering', 'vegetative', TODAY, KEY);
check('new key, valid change: applied', $r['ok'] === true && $r['stage'] === 'flowering' && empty($r['replayed']));
check('committed: stage persisted', $db->t['farm_crops'][0]['current_stage'] === 'flowering');
check('committed: claim row persisted with result', count($db->t['synced_mutations']) === 1 && json_decode((string)$db->t['synced_mutations'][0]['result_json'], true)['stage'] === 'flowering');
check('committed: audit row persisted with the change', count($db->t['farm_activities']) === 1);

// 2. Identical replay returns the original result and writes nothing again.
$before = $db->stageUpdates;
$r2 = vayuma_crop_stage_set($db, 7, 10, 'flowering', 'vegetative', TODAY, KEY);
check('identical replay: ok and marked replayed', $r2['ok'] === true && !empty($r2['replayed']) && $r2['stage'] === 'flowering');
check('identical replay: no second stage write', $db->stageUpdates === $before);

// 3. Same key, different operation: refused, nothing changes.
$r3 = vayuma_crop_stage_set($db, 7, 10, 'grain_fill', 'flowering', TODAY, KEY);
check('same key, different stage: refused as reused (422)', $r3['ok'] === false && $r3['status'] === 422);
check('same key, different stage: stage untouched', $db->t['farm_crops'][0]['current_stage'] === 'flowering');
$r4 = vayuma_crop_stage_set($db, 7, 11, 'vegetative', 'sowing', TODAY, KEY);
check('same key, different crop: refused as reused', $r4['ok'] === false && $r4['status'] === 422 && $db->t['farm_crops'][1]['current_stage'] === 'sowing');

// 4. A rejected attempt does not consume its key (nothing was applied).
$db = seed();
$bad = vayuma_crop_stage_set($db, 7, 10, 'maturity', 'vegetative', TODAY, KEY);
check('invalid stage rejected (422)', $bad['ok'] === false && $bad['status'] === 422);
check('rejected attempt leaves no claim row', count($db->t['synced_mutations']) === 0);
$good = vayuma_crop_stage_set($db, 7, 10, 'flowering', 'vegetative', TODAY, KEY);
check('same key after a rejection: applies normally', $good['ok'] === true && empty($good['replayed']));

// 5. Stale expected stage: 409, not retryable, no claim left behind.
$db = seed();
$stale = vayuma_crop_stage_set($db, 7, 10, 'flowering', 'sowing', TODAY, KEY);
check('stale expected stage: 409 and not retryable', $stale['status'] === 409 && $stale['retryable'] === false);
check('stale: no claim row, no stage change', count($db->t['synced_mutations']) === 0 && $db->t['farm_crops'][0]['current_stage'] === 'vegetative');

// 6. Locked crop: 423 and no claim row.
$db = seed();
$locked = vayuma_crop_stage_set($db, 7, 12, 'flowering', 'vegetative', TODAY, KEY);
check('locked crop: 423', $locked['ok'] === false && $locked['status'] === 423);
check('locked: no claim row', count($db->t['synced_mutations']) === 0);

// 7. Ownership: another user's crop is not found, and nothing is claimed.
$db = seed();
$foreign = vayuma_crop_stage_set($db, 8, 10, 'flowering', 'vegetative', TODAY, KEY);
check('other account: 404', $foreign['ok'] === false && $foreign['status'] === 404);
check('other account: no claim row, no stage change', count($db->t['synced_mutations']) === 0 && $db->t['farm_crops'][0]['current_stage'] === 'vegetative');

// 8. A failure after the claim (stage write fails) rolls the claim back too.
$db = seed();
$db->failStageUpdate = 'x';
$fail = vayuma_crop_stage_set($db, 7, 10, 'flowering', 'vegetative', TODAY, KEY);
check('stage write fails: reported as 500, not retryable', $fail['ok'] === false && $fail['status'] === 500 && $fail['retryable'] === false);
check('stage write fails: claim rolled back with it', count($db->t['synced_mutations']) === 0);
check('stage write fails: stage unchanged, no audit row', $db->t['farm_crops'][0]['current_stage'] === 'vegetative' && count($db->t['farm_activities']) === 0);
$db->failStageUpdate = null;
$retry = vayuma_crop_stage_set($db, 7, 10, 'flowering', 'vegetative', TODAY, KEY);
check('after the failure, the same key applies once', $retry['ok'] === true && empty($retry['replayed']));

// 9. Concurrent duplicate: another transaction already committed this key.
$db = seed();
$db->t['synced_mutations'][] = ['user_id' => 7, 'idempotency_key' => KEY, 'endpoint' => 'stage:set_stage', 'request_hash' => vayuma_sync_fingerprint(['op' => 'set_stage', 'crop' => 10, 'stage' => 'flowering', 'expected' => 'vegetative']), 'result_json' => '{"stage":"flowering"}'];
$db->t['farm_crops'][0]['current_stage'] = 'flowering';
$dup = vayuma_crop_stage_set($db, 7, 10, 'flowering', 'vegetative', TODAY, KEY);
check('duplicate key committed by another transaction: returns its result', $dup['ok'] === true && !empty($dup['replayed']) && $dup['stage'] === 'flowering');
check('duplicate: no second write', $db->stageUpdates === 0);

// 10. Legacy claim (no fingerprint, written by older code) is never reused.
$db = seed();
$db->t['synced_mutations'][] = ['user_id' => 7, 'idempotency_key' => KEY, 'endpoint' => 'field_action:log_livestock', 'request_hash' => null, 'result_json' => null];
$legacy = vayuma_crop_stage_set($db, 7, 10, 'flowering', 'vegetative', TODAY, KEY);
check('legacy row without fingerprint: refused, not replayed', $legacy['ok'] === false && $legacy['status'] === 422 && $db->t['farm_crops'][0]['current_stage'] === 'vegetative');

// 12. Endpoint is not part of identity: the same operation through field_action or update_farm_crops matches.
check('fingerprint ignores endpoint (same op = same hash)', vayuma_sync_fingerprint(['op' => 'set_stage', 'crop' => 10, 'stage' => 'x', 'expected' => 'y']) === vayuma_sync_fingerprint(['expected' => 'y', 'stage' => 'x', 'crop' => 10, 'op' => 'set_stage']));
check('fingerprint changes with the target stage', vayuma_sync_fingerprint(['op' => 'set_stage', 'crop' => 10, 'stage' => 'x', 'expected' => 'y']) !== vayuma_sync_fingerprint(['op' => 'set_stage', 'crop' => 10, 'stage' => 'z', 'expected' => 'y']));

echo "\n$total checks, $failures failed\n";
exit($failures > 0 ? 1 : 0);
