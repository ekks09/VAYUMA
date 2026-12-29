<?php
declare(strict_types=1);
/**
 * VAYUMA — HTTP trigger for the Community feed ingestion.
 *
 * Called by .github/workflows/cron.yml with header X-CRON-SECRET (compared
 * with hash_equals, never echoed). The decision logic lives in
 * lib/community/cron_feed_guard.php so it can be tested without HTTP.
 *
 * This runs under the web SAPI, so it must not require the CLI-only
 * cron/refresh_community_feed.php (that script exits 403 for web requests).
 *
 *   405  non-POST          503  secret not configured
 *   401  missing/wrong     429  lock held, or cooldown not elapsed
 *   200  { ok:true,  cron, summary }   ingestion completed and published
 *   503  { ok:false, cron, summary }   ingestion failed (scheduler fails loudly)
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/../../lib/community/cron_feed_guard.php';

$decision = vayuma_community_ingest_http_decide(
    [
        'method' => (string)($_SERVER['REQUEST_METHOD'] ?? 'GET'),
        'token' => (string)($_SERVER['HTTP_X_CRON_SECRET'] ?? ''),
    ],
    (string)(getenv('VAYUMA_CRON_SECRET') ?: ''),
    vayuma_community_ingest_lock_path(),
    dirname(__DIR__, 2) . '/assets/community-feed/community_feed_source_health.json',
    time(),
    static function (): array {
        require_once dirname(__DIR__, 2) . '/lib/community/ingest.php';
        $result = vayuma_community_run_ingestion();
        return vayuma_community_ingestion_summary($result);
    }
);

http_response_code($decision['status']);
foreach ($decision['headers'] as $name => $value) {
    header($name . ': ' . $value);
}
echo json_encode($decision['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
exit;
