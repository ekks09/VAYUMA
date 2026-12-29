<?php
/**
 * CLI Community feed ingestion worker.
 *
 *   php cron/refresh_community_feed.php
 *
 * Runs the packaged Python pipeline once and atomically republishes the
 * runtime feed cache (assets/community-feed/). Exits non-zero when ingestion
 * fails; the previous artifact pair is always preserved on failure.
 * Web access is refused: HTTP triggering lives in cron/community_ingest.php
 * behind a shared-secret token.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}
require_once dirname(__DIR__) . '/lib/community/ingest.php';
require_once dirname(__DIR__) . '/lib/community/cron_feed_guard.php';

// Same lock as every HTTP trigger, so a CLI run never overlaps a web run.
// No cooldown here: an operator running the CLI deliberately must not be blocked.
$lock = vayuma_community_ingest_lock_acquire(vayuma_community_ingest_lock_path());
if ($lock === null) {
    fwrite(STDERR, 'Another community feed ingestion is already running; exiting without changes.' . PHP_EOL);
    exit(2);
}
try {
    $result = vayuma_community_run_ingestion();
    $summary = vayuma_community_ingestion_summary($result);
} finally {
    vayuma_community_ingest_unlock($lock);
}
echo json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), PHP_EOL;
exit($result['ok'] ? 0 : 1);
