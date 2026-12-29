<?php
declare(strict_types=1);

/**
 * VAYUMA community feed — daily ingestion (CLI only).
 *
 *   php cron/feed_ingest.php                  run all enabled sources
 *   php cron/feed_ingest.php --source=KEY     run one source
 *   php cron/feed_ingest.php --dry-run        fetch and evaluate, write nothing
 *
 * Exit 0 = success or partial, 1 = failed. Output is a JSON summary with no
 * credentials and no full response bodies.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/lib/feed/feed_engine.php';

$registry = require dirname(__DIR__) . '/config/feed_sources.php';
$args = array_slice($argv ?? [], 1);
$dryRun = in_array('--dry-run', $args, true);
$onlyKey = null;
foreach ($args as $arg) {
    if (str_starts_with($arg, '--source=')) {
        $onlyKey = substr($arg, strlen('--source='));
    }
}

try {
    $result = vayuma_feed_ingest_run($conn, 'cron', $onlyKey, $dryRun, $registry);
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit($result['status'] === 'failed' ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, 'Feed ingestion stopped: ' . get_class($e) . PHP_EOL);
    exit(1);
}
