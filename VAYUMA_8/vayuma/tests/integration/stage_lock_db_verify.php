<?php
/**
 * DATABASE INTEGRATION VERIFICATION — crop stage lock + atomic stage idempotency.
 *
 * STATUS: written in the PR #141 final pass. NOT EXECUTED in that environment
 * (no MySQL or TiDB server was available). Run it against a disposable test
 * database only. It changes one crop and restores it at the end.
 *
 * Required environment (same DB_* variables as config/db.php):
 *   DB_HOST DB_USER DB_PASSWORD DB_NAME           target database (NOT production)
 *   APP_ENV=development|test|staging              refused for production
 *   VAYUMA_VERIFY_USER_ID    owner of an ACTIVE farm
 *   VAYUMA_VERIFY_CROP_ID    a crop on that farm (crop category, not livestock)
 *   VAYUMA_VERIFY_OTHER_USER_ID  a different user id (ownership check)
 * Run after: php scripts/auto_migrate.php
 *   php tests/integration/stage_lock_db_verify.php
 *
 * Exit code 0 only if every check passes.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (strtolower((string)getenv('APP_ENV')) === 'production') { fwrite(STDERR, "Refusing to run against production.\n"); exit(2); }
$userId = (int)(getenv('VAYUMA_VERIFY_USER_ID') ?: 0);
$cropId = (int)(getenv('VAYUMA_VERIFY_CROP_ID') ?: 0);
$otherId = (int)(getenv('VAYUMA_VERIFY_OTHER_USER_ID') ?: 0);
if ($userId < 1 || $cropId < 1 || $otherId < 1 || $otherId === $userId) {
    fwrite(STDERR, "Set VAYUMA_VERIFY_USER_ID, VAYUMA_VERIFY_CROP_ID and a different VAYUMA_VERIFY_OTHER_USER_ID.\n"); exit(2);
}

chdir(__DIR__ . '/../..');
require_once __DIR__ . '/../../config/db.php';       // provides $conn (TLS rules apply)
require_once __DIR__ . '/../../lib/crop_stage_service.php';

$failures = 0; $total = 0;
function check(string $name, bool $ok): void { global $failures, $total; $total++; echo ($ok ? 'ok: ' : 'FAIL: ') . $name . "\n"; if (!$ok) $failures++; }
function one($conn, string $sql, string $types = '', array $args = []) {
    $s = $conn->prepare($sql); if (!$s) return null;
    if ($types !== '') $s->bind_param($types, ...$args);
    $s->execute(); $row = $s->get_result()->fetch_assoc(); $s->close(); return $row ?: null;
}
$today = (new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('Y-m-d');
$key = bin2hex(random_bytes(16));           // 32 hex chars: valid idempotency key
$keyB = bin2hex(random_bytes(16));

/* Capture original state and restore it on exit, whatever happens. */
$orig = one($conn, 'SELECT current_stage, stage_locked_at, stage_locked_by, planting_date, establishment_date, farm_id FROM farm_crops WHERE id = ?', 'i', [$cropId]);
if (!$orig) { fwrite(STDERR, "Crop $cropId not found.\n"); exit(2); }
$farmId = (int)$orig['farm_id'];
$restore = static function () use ($conn, $cropId, $orig): void {
    $s = $conn->prepare('UPDATE farm_crops SET current_stage = ?, stage_locked_at = ?, stage_locked_by = ? WHERE id = ?');
    if ($s) { $cs = $orig['current_stage']; $la = $orig['stage_locked_at']; $lb = $orig['stage_locked_by']; $s->bind_param('ssii', $cs, $la, $lb, $cropId); $s->execute(); $s->close(); }
};
register_shutdown_function($restore);

/* 1. Migrations applied (both versioned files). */
$cols = [];
$r = $conn->query("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND ((table_name='farm_crops' AND column_name IN ('stage_locked_at','stage_locked_by')) OR (table_name='synced_mutations' AND column_name IN ('request_hash','result_json')))");
while ($row = $r->fetch_assoc()) $cols[] = $row['column_name'];
check('migration: lock columns and idempotency columns exist (' . count($cols) . '/4)', count($cols) === 4);
check('migration: service reports ready', vayuma_sync_ready($conn) && vayuma_crop_stage_lock_columns_ready($conn));

/* Start from a known state: unlocked, unplanted-safe stage. */
$conn->query('UPDATE farm_crops SET stage_locked_at = NULL, stage_locked_by = NULL WHERE id = ' . $cropId);
$start = (string)($orig['current_stage'] ?? '');
$target = $start === 'vegetative' ? 'flowering' : 'vegetative';
$conn->query("UPDATE farm_crops SET current_stage = " . ($start === '' ? 'NULL' : "'" . $conn->real_escape_string($start) . "'") . " WHERE id = " . $cropId);

/* 2. Stage update persists; identical replay returns the original result. */
$r1 = vayuma_crop_stage_set($conn, $userId, $cropId, $target, $start === '' ? null : $start, $today, $key);
check('stage update applies once', $r1['ok'] === true);
check('stage persisted in the database', (string)one($conn, 'SELECT current_stage FROM farm_crops WHERE id = ?', 'i', [$cropId])['current_stage'] === $target);
$r2 = vayuma_crop_stage_set($conn, $userId, $cropId, $target, $start === '' ? null : $start, $today, $key);
check('identical replay returns original result (replayed)', $r2['ok'] === true && !empty($r2['replayed']));
$n = one($conn, 'SELECT COUNT(*) AS n FROM synced_mutations WHERE user_id = ? AND idempotency_key = ?', 'is', [$userId, $key]);
check('exactly one idempotency record for the key', (int)$n['n'] === 1);

/* 3. Same key, different operation is refused and changes nothing. */
$r3 = vayuma_crop_stage_set($conn, $userId, $cropId, $start, $target, $today, $key);
check('key reused for a different change: refused', $r3['ok'] === false && $r3['status'] === 422);
check('key reuse left the stage unchanged', (string)one($conn, 'SELECT current_stage FROM farm_crops WHERE id = ?', 'i', [$cropId])['current_stage'] === $target);

/* 4. Rollback: a stale change claims its key first, then fails; no record survives. */
$stale = vayuma_crop_stage_set($conn, $userId, $cropId, $start, 'no_such_stage_here', $today, $keyB);
check('stale change refused (409)', $stale['status'] === 409);
$n = one($conn, 'SELECT COUNT(*) AS n FROM synced_mutations WHERE user_id = ? AND idempotency_key = ?', 'is', [$userId, $keyB]);
check('rollback: no idempotency record for the refused change', (int)$n['n'] === 0);

/* 5. Concurrent duplicate: connection A holds the key; connection B must not apply. */
$b = mysqli_init();
$b->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
if (!@$b->real_connect(getenv('DB_HOST') ?: 'localhost', getenv('DB_USER') ?: 'root', getenv('DB_PASSWORD') ?: '', getenv('DB_NAME') ?: 'vayuma_db', (int)(getenv('DB_PORT') ?: 3306))) { fwrite(STDERR, "Second connection failed.\n"); exit(2); }
$b->query('SET SESSION innodb_lock_wait_timeout = 2');
$keyC = bin2hex(random_bytes(16));
$fp = vayuma_sync_fingerprint(['op' => 'set_stage', 'crop' => $cropId, 'stage' => $start, 'expected' => $target]);
$conn->begin_transaction();
$claimA = vayuma_sync_claim($conn, $userId, $keyC, 'verify:a', $fp);
check('connection A claimed the key (uncommitted)', $claimA['state'] === 'new');
$stageBefore = (string)one($conn, 'SELECT current_stage FROM farm_crops WHERE id = ?', 'i', [$cropId])['current_stage'];
$rb = vayuma_crop_stage_set($b, $userId, $cropId, $start, $target, $today, $keyC);
check('connection B blocked by the uncommitted claim: not applied', $rb['ok'] === false && (int)$rb['status'] === 409 && $rb['retryable'] === true);
check('no double apply while A is open', (string)one($conn, 'SELECT current_stage FROM farm_crops WHERE id = ?', 'i', [$cropId])['current_stage'] === $stageBefore);
$conn->rollback();
$rb2 = vayuma_crop_stage_set($b, $userId, $cropId, $start, $target, $today, $keyC);
check('after A rolled back, B applies the change once', $rb2['ok'] === true && empty($rb2['replayed']));
$rb3 = vayuma_crop_stage_set($conn, $userId, $cropId, $start, $target, $today, $keyC);
check('later identical request from A is a replay', $rb3['ok'] === true && !empty($rb3['replayed']));

/* 6. Lock persistence across connections; locked crops refuse change and clear. */
$lock = vayuma_crop_stage_lock($conn, $userId, $cropId);
check('lock applied', $lock['ok'] === true);
$fresh = mysqli_init(); $fresh->real_connect(getenv('DB_HOST') ?: 'localhost', getenv('DB_USER') ?: 'root', getenv('DB_PASSWORD') ?: '', getenv('DB_NAME') ?: 'vayuma_db', (int)(getenv('DB_PORT') ?: 3306));
$locked = one($fresh, 'SELECT stage_locked_at, stage_locked_by FROM farm_crops WHERE id = ?', 'i', [$cropId]);
check('lock persists (new connection sees it)', !empty($locked['stage_locked_at']) && (int)$locked['stage_locked_by'] === $userId);
$refuse = vayuma_crop_stage_set($conn, $userId, $cropId, $start, $target, $today, bin2hex(random_bytes(16)));
check('locked crop: stage change refused (423)', $refuse['status'] === 423);
$clear = vayuma_crop_stage_clear($conn, $userId, $cropId);
check('locked crop: clear refused (423)', $clear['status'] === 423);
$fresh->close(); $b->close();

/* 7. Ownership and active-farm checks. */
$foreign = vayuma_crop_stage_set($conn, $otherId, $cropId, $start, $target, $today, bin2hex(random_bytes(16)));
check('other account cannot change the crop (404)', $foreign['status'] === 404);
$conn->query("UPDATE farms SET status = 'inactive' WHERE id = " . $farmId);
$inactive = vayuma_crop_stage_set($conn, $userId, $cropId, $start, $target, $today, bin2hex(random_bytes(16)));
$conn->query("UPDATE farms SET status = 'active' WHERE id = " . $farmId);
check('inactive farm: change refused (404)', $inactive['status'] === 404);

/* Cleanup of test-only idempotency rows. */
$conn->query("DELETE FROM synced_mutations WHERE user_id = " . $userId . " AND idempotency_key IN ('" . $key . "','" . $keyB . "','" . $keyC . "')");

echo "\n$total checks, $failures failed\n";
exit($failures > 0 ? 1 : 0);
