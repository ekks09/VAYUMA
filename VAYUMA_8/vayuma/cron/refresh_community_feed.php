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

$result = vayuma_community_run_ingestion();
$summary = vayuma_community_ingestion_summary($result);
echo json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), PHP_EOL;
exit($result['ok'] ? 0 : 1);
