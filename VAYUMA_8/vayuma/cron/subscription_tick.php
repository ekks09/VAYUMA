<?php
/**
 * VAYUMA — Subscription lifecycle tick (CLI).
 *
 * Expires subscriptions and trials whose deadline has passed, with an audited,
 * idempotent transition each. Run repeatedly; it is safe to overlap.
 *
 * Cron configuration (no unauthenticated web endpoint is exposed):
 *   # every 5 minutes
 *   star/5 * * * * /usr/bin/php /path/to/vayuma/cron/subscription_tick.php >> /path/to/logs/subscription_tick.log 2>&1
 * (replace "star" with * when installing; see VAYUMA_MASTER_INSTALL.md)
 *
 * The hosting environment must run this under a trusted system user; it reads
 * config/db.php exactly like the application.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/subscription_commercial.php';

$limit = 200;
foreach ($argv as $arg) {
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) $limit = max(1, min(1000, (int)$m[1]));
}

try {
    $result = vayuma_subscription_tick($conn, $limit);
    echo date('c'), ' expired=', $result['expired'], ' checked=', $result['checked'], PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    error_log('VAYUMA subscription tick failed: ' . $e->getMessage());
    echo date('c'), ' tick failed', PHP_EOL;
    exit(1);
}
