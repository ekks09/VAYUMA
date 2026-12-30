<?php
declare(strict_types=1);
/**
 * Secret-guarded HTTP trigger for the farm calendar CLI worker (farm_calendar_tick.php).
 * The shared runner invokes the real CLI binary exactly once and reports its
 * exit status; directly requiring a CLI-only script from Apache cannot work.
 */
require_once dirname(__DIR__, 2) . '/lib/cron/http_runner.php';
vayuma_cron_http_handle('farm_calendar');
