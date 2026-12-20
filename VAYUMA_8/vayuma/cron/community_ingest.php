<?php
/**
 * Token-guarded runtime Community feed ingestion trigger.
 *
 * POST with header  X-Ingest-Token: <VAYUMA_COMMUNITY_INGEST_TOKEN>
 * (repository secret; compared with hash_equals, never logged or echoed).
 * Used by .github/workflows/community-feed-refresh.yml so the scheduled
 * scheduler fetches publishers from the application host, writes the
 * refreshable feed cache there, and leaves image builds deterministic.
 *
 * Contract:
 *   405  non-POST request
 *   503  trigger secret not configured on this host (never an open endpoint)
 *   401  missing/invalid token
 *   429  minimum interval between runs not yet elapsed (cooldown guard)
 *   200  { ok: true, ...summary }   — ingestion completed and cache published
 *   200  { ok: false, ...summary }  — run finished; previous cache preserved
 *   503  { ok: false, error }       — runner could not start (e.g. no python)
 *
 * No session, no CSRF form, no database access: authentication is the
 * shared secret only. No secret value ever appears in output or logs.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function vayuma_ingest_response(int $code, array $payload): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    vayuma_ingest_response(405, ['ok' => false, 'error' => 'method_not_allowed']);
}

$expected = trim((string)(getenv('VAYUMA_COMMUNITY_INGEST_TOKEN') ?: ''));
if ($expected === '') {
    vayuma_ingest_response(503, ['ok' => false, 'error' => 'trigger_not_configured']);
}
$provided = (string)($_SERVER['HTTP_X_INGEST_TOKEN'] ?? '');
if ($provided === '' || !hash_equals($expected, $provided)) {
    vayuma_ingest_response(401, ['ok' => false, 'error' => 'unauthorized']);
}

require_once dirname(__DIR__) . '/lib/community/ingest.php';

// Cross-process non-blocking lock: filesystem state belongs to the application
// worker, not TiDB. A second trigger receives 429 rather than racing artifact
// publication. The OS releases the lock if PHP exits or the worker restarts.
$lockPath = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'vayuma-community-ingest.lock';
$ingestLock = @fopen($lockPath, 'c');
if (!$ingestLock || !@flock($ingestLock, LOCK_EX | LOCK_NB)) {
    if (is_resource($ingestLock)) { fclose($ingestLock); }
    vayuma_ingest_response(429, ['ok' => false, 'error' => 'ingestion_already_running', 'retry_after_sec' => 60]);
}

// Minimum interval: one run per 60 seconds regardless of caller cadence.
$appRoot = dirname(__DIR__);
$healthPath = $appRoot . '/assets/community-feed/community_feed_source_health.json';
if (is_file($healthPath)) {
    $raw = @file_get_contents($healthPath);
    $previous = is_string($raw) ? json_decode($raw, true) : null;
    if (is_array($previous) && isset($previous['generated_at'])) {
        $last = strtotime((string)$previous['generated_at'] . ' UTC');
        if ($last !== false && (time() - $last) < 60) {
            vayuma_ingest_response(429, [
                'ok' => false,
                'error' => 'min_interval',
                'retry_after_sec' => 60 - (time() - $last),
                'previous' => vayuma_community_ingestion_summary([
                    'ok' => true, 'error' => null, 'duration_ms' => 0,
                    'health' => $previous, 'artifact_generated_at' => null, 'artifact_posts' => 0,
                ]),
            ]);
        }
    }
}

$dryRun = (string)($_SERVER['HTTP_X_STAGING_DRY_RUN'] ?? '') === 'true';
$result = vayuma_community_run_ingestion(['dry_run' => $dryRun]);
$summary = vayuma_community_ingestion_summary($result);
if (!$result['ok'] && in_array($result['error'], ['python_unavailable', 'pipeline_unavailable', 'workdir_unavailable'], true)) {
    vayuma_ingest_response(503, $summary);
}
vayuma_ingest_response(200, $summary);
