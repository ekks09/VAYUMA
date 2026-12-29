<?php
declare(strict_types=1);

/**
 * Shared execution controls for Community feed ingestion triggers.
 *
 * Every trigger (HTTP cron endpoint, token endpoint, CLI) takes the same
 * cross-process lock file, so two runs can never publish at the same time.
 * Only HTTP triggers apply the minimum-interval cooldown: a scheduled 15-minute
 * run is never blocked by it, and a CLI operator is never blocked by a cooldown
 * that exists to stop request floods.
 *
 * Everything here is free of exit() and global state so it can be tested with
 * a fake runner, a temporary lock file and an injected clock.
 */

const VAYUMA_COMMUNITY_INGEST_COOLDOWN_SEC = 60;

/** Lock file shared by every ingestion trigger on this host. */
function vayuma_community_ingest_lock_path(): string
{
    return rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'vayuma-community-ingest.lock';
}

/**
 * Try to take the ingestion lock without blocking.
 * @return resource|null  the held handle (release with vayuma_community_ingest_unlock), or null when another run holds it
 */
function vayuma_community_ingest_lock_acquire(string $lockPath)
{
    $handle = @fopen($lockPath, 'c');
    if (!is_resource($handle)) {
        return null;
    }
    if (!@flock($handle, LOCK_EX | LOCK_NB)) {
        fclose($handle);
        return null;
    }
    return $handle;
}

/** @param resource $handle */
function vayuma_community_ingest_unlock($handle): void
{
    if (is_resource($handle)) {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

/**
 * Seconds left in the cooldown, or 0 when a new run may start.
 * Reads generated_at from the last published source-health report.
 */
function vayuma_community_ingest_cooldown_remaining(string $healthPath, int $now, int $cooldownSec = VAYUMA_COMMUNITY_INGEST_COOLDOWN_SEC): int
{
    if (!is_file($healthPath)) {
        return 0;
    }
    $previous = json_decode((string)@file_get_contents($healthPath), true);
    if (!is_array($previous) || !isset($previous['generated_at'])) {
        return 0;
    }
    $last = strtotime((string)$previous['generated_at'] . ' UTC');
    if ($last === false) {
        return 0;
    }
    $elapsed = $now - $last;
    return $elapsed >= $cooldownSec ? 0 : ($cooldownSec - max(0, $elapsed));
}

/**
 * Handle one HTTP trigger request and return the status code and JSON body.
 * The caller emits the response and exits. $runner performs the ingestion and
 * returns its summary array; it must return ['ok' => bool, ...].
 *
 * @param array{method:string, token:string} $request
 * @param callable(): array $runner
 * @return array{status:int, headers:array<string,string>, body:array}
 */
function vayuma_community_ingest_http_decide(
    array $request,
    string $expectedSecret,
    string $lockPath,
    string $healthPath,
    int $now,
    callable $runner,
    int $cooldownSec = VAYUMA_COMMUNITY_INGEST_COOLDOWN_SEC
): array {
    if (($request['method'] ?? '') !== 'POST') {
        return ['status' => 405, 'headers' => ['Allow' => 'POST'], 'body' => ['ok' => false, 'error' => 'method_not_allowed']];
    }
    $expectedSecret = trim($expectedSecret);
    if ($expectedSecret === '') {
        return ['status' => 503, 'headers' => [], 'body' => ['ok' => false, 'error' => 'cron_secret_not_configured']];
    }
    $provided = (string)($request['token'] ?? '');
    if ($provided === '' || !hash_equals($expectedSecret, $provided)) {
        return ['status' => 401, 'headers' => [], 'body' => ['ok' => false, 'error' => 'unauthorized']];
    }

    $lock = vayuma_community_ingest_lock_acquire($lockPath);
    if ($lock === null) {
        return ['status' => 429, 'headers' => ['Retry-After' => '60'], 'body' => ['ok' => false, 'error' => 'ingestion_already_running', 'retry_after_sec' => 60]];
    }
    try {
        $remaining = vayuma_community_ingest_cooldown_remaining($healthPath, $now, $cooldownSec);
        if ($remaining > 0) {
            return ['status' => 429, 'headers' => ['Retry-After' => (string)$remaining], 'body' => ['ok' => false, 'error' => 'min_interval', 'retry_after_sec' => $remaining]];
        }
        try {
            $summary = $runner();
        } catch (Throwable $e) {
            // Class name only: messages can carry paths or upstream detail.
            return ['status' => 503, 'headers' => [], 'body' => ['ok' => false, 'cron' => 'community_feed', 'error' => 'ingestion_exception', 'exception' => get_class($e)]];
        }
        $ok = (bool)($summary['ok'] ?? false);
        // A failed run returns 503 so that curl -f fails the scheduled job visibly.
        return [
            'status' => $ok ? 200 : 503,
            'headers' => [],
            'body' => ['ok' => $ok, 'cron' => 'community_feed', 'summary' => $summary],
        ];
    } finally {
        vayuma_community_ingest_unlock($lock);
    }
}
