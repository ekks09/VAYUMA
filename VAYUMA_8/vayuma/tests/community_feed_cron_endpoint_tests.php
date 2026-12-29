<?php
/**
 * Deterministic tests for Community feed ingestion triggers.
 *
 * The ingestion runner is a fake that records every call. No network, no
 * database, no real publisher. Lock and health files live in a temp directory.
 *
 * Usage: php tests/community_feed_cron_endpoint_tests.php
 */
declare(strict_types=1);

require __DIR__ . '/../lib/community/cron_feed_guard.php';

$tmp = sys_get_temp_dir() . '/vayuma_cron_tests_' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);
$lockPath = $tmp . '/ingest.lock';
$healthPath = $tmp . '/health.json';
$now = 1798761600; // fixed clock: 2026-12-29T00:00:00Z
$secret = 'test-secret-value-123';

$passed = 0;
$failed = 0;
function check(bool $ok, string $name, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) { $passed++; echo "PASS  $name\n"; return; }
    $failed++;
    echo "FAIL  $name" . ($detail !== '' ? "  [$detail]" : '') . "\n";
}

/** Fake runner that records calls and returns a configurable summary. */
function fake_runner(array &$calls, array $summary): callable
{
    return static function () use (&$calls, $summary): array {
        $calls[] = 'run';
        return $summary;
    };
}

function decide(array $req, string $secret, string $lock, string $health, int $now, callable $runner): array
{
    return vayuma_community_ingest_http_decide($req, $secret, $lock, $health, $now, $runner);
}

function reset_health(string $path, ?string $generatedAt): void
{
    if ($generatedAt === null) { @unlink($path); return; }
    file_put_contents($path, json_encode(['generated_at' => $generatedAt, 'sources' => []]));
}

$okSummary = ['ok' => true, 'overall' => 'ok', 'artifact_posts' => 3, 'sources' => []];
$failSummary = ['ok' => false, 'error' => 'pipeline_exit_1', 'sources' => []];

// --- Method and credentials ------------------------------------------------
reset_health($healthPath, null);
$calls = [];
$r = decide(['method' => 'GET', 'token' => $secret], $secret, $lockPath, $healthPath, $now, fake_runner($calls, $okSummary));
check($r['status'] === 405 && ($r['headers']['Allow'] ?? '') === 'POST', 'GET is 405 with Allow: POST', (string)$r['status']);
check($calls === [], 'GET never invokes ingestion');
check($r['body'] === ['ok' => false, 'error' => 'method_not_allowed'], 'GET body structure');

$calls = [];
$r = decide(['method' => 'PUT', 'token' => $secret], $secret, $lockPath, $healthPath, $now, fake_runner($calls, $okSummary));
check($r['status'] === 405 && $calls === [], 'PUT is 405 and does not invoke ingestion');

$calls = [];
$r = decide(['method' => 'POST', 'token' => $secret], '   ', $lockPath, $healthPath, $now, fake_runner($calls, $okSummary));
check($r['status'] === 503 && $r['body']['error'] === 'cron_secret_not_configured' && $calls === [], 'unset secret is 503 and never runs');

$calls = [];
$r = decide(['method' => 'POST', 'token' => ''], $secret, $lockPath, $healthPath, $now, fake_runner($calls, $okSummary));
check($r['status'] === 401 && $r['body']['error'] === 'unauthorized' && $calls === [], 'missing token is 401 and never runs');

$calls = [];
$r = decide(['method' => 'POST', 'token' => 'wrong-value'], $secret, $lockPath, $healthPath, $now, fake_runner($calls, $okSummary));
check($r['status'] === 401 && $calls === [], 'wrong token is 401 and never runs');

$calls = [];
$r = decide(['method' => 'POST', 'token' => $secret . 'x'], $secret, $lockPath, $healthPath, $now, fake_runner($calls, $okSummary));
check($r['status'] === 401 && $calls === [], 'token that is a prefix extension is rejected');

// --- Successful ingestion --------------------------------------------------
$calls = [];
$r = decide(['method' => 'POST', 'token' => $secret], $secret, $lockPath, $healthPath, $now, fake_runner($calls, $okSummary));
check($r['status'] === 200, 'valid token + successful ingestion is 200', (string)$r['status']);
check($calls === ['run'], 'ingestion is invoked exactly once on success');
check(($r['body']['ok'] ?? null) === true && ($r['body']['cron'] ?? '') === 'community_feed', 'success body has ok:true and cron name');
check(($r['body']['summary']['artifact_posts'] ?? null) === 3, 'success body carries the runner summary');
check(strpos(json_encode($r['body']), $secret) === false, 'secret never appears in the response body');

// --- Failed ingestion ------------------------------------------------------
$calls = [];
$r = decide(['method' => 'POST', 'token' => $secret], $secret, $lockPath, $healthPath, $now, fake_runner($calls, $failSummary));
check($r['status'] === 503 && $r['body']['ok'] === false, 'failed ingestion is 503 so curl -f fails the job');
check($r['body']['summary']['error'] === 'pipeline_exit_1', 'failed body keeps the runner error code');
check($calls === ['run'], 'failed ingestion still ran once (not retried in-request)');

$calls = [];
$thrower = static function () use (&$calls): array { $calls[] = 'run'; throw new RuntimeException('secret /var/www path leaked'); };
$r = decide(['method' => 'POST', 'token' => $secret], $secret, $lockPath, $healthPath, $now, $thrower);
check($r['status'] === 503 && $r['body']['error'] === 'ingestion_exception', 'thrown exception is 503 ingestion_exception');
check($r['body']['exception'] === 'RuntimeException', 'exception reports class name only');
check(strpos(json_encode($r['body']), 'leaked') === false, 'exception message is not echoed');

// --- Lock contention -------------------------------------------------------
reset_health($healthPath, null);
$held = vayuma_community_ingest_lock_acquire($lockPath);
check($held !== null, 'test can take the lock first');
$calls = [];
$r = decide(['method' => 'POST', 'token' => $secret], $secret, $lockPath, $healthPath, $now, fake_runner($calls, $okSummary));
check($r['status'] === 429 && $r['body']['error'] === 'ingestion_already_running', 'lock held by another run is 429');
check($calls === [], 'lock contention never invokes ingestion (no overlap)');
check(($r['headers']['Retry-After'] ?? '') === '60', 'lock contention sends Retry-After');
vayuma_community_ingest_unlock($held);

// --- Lock release ----------------------------------------------------------
$calls = [];
decide(['method' => 'POST', 'token' => $secret], $secret, $lockPath, $healthPath, $now, fake_runner($calls, $okSummary));
$after = vayuma_community_ingest_lock_acquire($lockPath);
check($after !== null, 'lock is released after a successful run');
vayuma_community_ingest_unlock($after);

decide(['method' => 'POST', 'token' => $secret], $secret, $lockPath, $healthPath, $now + 3600, fake_runner($calls, $failSummary));
$after = vayuma_community_ingest_lock_acquire($lockPath);
check($after !== null, 'lock is released after a failed run');
vayuma_community_ingest_unlock($after);

@unlink($tmp . '/x');
$thrower2 = static function (): array { throw new RuntimeException('boom'); };
decide(['method' => 'POST', 'token' => $secret], $secret, $lockPath, $healthPath, $now + 7200, $thrower2);
$after = vayuma_community_ingest_lock_acquire($lockPath);
check($after !== null, 'lock is released after an exception');
vayuma_community_ingest_unlock($after);

// --- Cooldown (HTTP only) --------------------------------------------------
reset_health($healthPath, gmdate('Y-m-d\TH:i:s\Z', $now - 10));
$calls = [];
$r = decide(['method' => 'POST', 'token' => $secret], $secret, $lockPath, $healthPath, $now, fake_runner($calls, $okSummary));
check($r['status'] === 429 && $r['body']['error'] === 'min_interval', 'run 10s after the last run is 429 min_interval');
check($r['body']['retry_after_sec'] === 50, 'cooldown reports exact seconds remaining', (string)($r['body']['retry_after_sec'] ?? 'null'));
check($calls === [], 'cooldown blocks ingestion');
$after = vayuma_community_ingest_lock_acquire($lockPath);
check($after !== null, 'lock is released when the cooldown rejects a run');
vayuma_community_ingest_unlock($after);

reset_health($healthPath, gmdate('Y-m-d\TH:i:s\Z', $now - 60));
$calls = [];
$r = decide(['method' => 'POST', 'token' => $secret], $secret, $lockPath, $healthPath, $now, fake_runner($calls, $okSummary));
check($r['status'] === 200 && $calls === ['run'], 'exactly 60s after the last run is allowed (scheduled 15-minute runs are never blocked)');

reset_health($healthPath, gmdate('Y-m-d\TH:i:s\Z', $now - 900));
$calls = [];
$r = decide(['method' => 'POST', 'token' => $secret], $secret, $lockPath, $healthPath, $now, fake_runner($calls, $okSummary));
check($r['status'] === 200, 'a run 15 minutes after the last one is allowed');

check(vayuma_community_ingest_cooldown_remaining($tmp . '/missing.json', $now) === 0, 'missing health file means no cooldown');
file_put_contents($tmp . '/bad.json', 'not json');
check(vayuma_community_ingest_cooldown_remaining($tmp . '/bad.json', $now) === 0, 'corrupt health file means no cooldown');

// --- CLI and HTTP share the lock but not the cooldown ----------------------
reset_health($healthPath, gmdate('Y-m-d\TH:i:s\Z', $now - 5));
check(vayuma_community_ingest_cooldown_remaining($healthPath, $now) > 0, 'cooldown is active for HTTP');
$cli = vayuma_community_ingest_lock_acquire(vayuma_community_ingest_lock_path());
check($cli !== null, 'CLI can take the shared lock while a cooldown is active (CLI is not cooldown-gated)');
vayuma_community_ingest_unlock($cli);

// --- Source wiring ---------------------------------------------------------
$root = dirname(__DIR__);
$endpoint = (string)file_get_contents($root . '/api/cron/community_feed.php');
check(strpos($endpoint, 'require_once __DIR__ . \'/../../lib/community/cron_feed_guard.php\'') !== false, 'HTTP endpoint uses the shared guard');
$endpointCode = preg_replace('~/\*.*?\*/~s', '', $endpoint);
check(preg_match('/(require|include)[^;]*refresh_community_feed/', (string)$endpointCode) !== 1, 'HTTP endpoint never requires the CLI-only script');
$cliScript = (string)file_get_contents($root . '/cron/refresh_community_feed.php');
check(strpos($cliScript, 'vayuma_community_ingest_lock_acquire(vayuma_community_ingest_lock_path())') !== false, 'CLI trigger takes the shared lock');
$token = (string)file_get_contents($root . '/cron/community_ingest.php');
check(strpos($token, 'vayuma_community_ingest_lock_path()') !== false && strpos($token, 'flock(') === false, 'token trigger uses the shared lock helper');

// --- cleanup ---------------------------------------------------------------
foreach (glob($tmp . '/*') ?: [] as $f) { @unlink($f); }
@rmdir($tmp);

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
