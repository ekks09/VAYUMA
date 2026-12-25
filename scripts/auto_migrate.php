#!/usr/bin/env php
<?php
/**
 * VAYUMA — Auto-migration runner (CLI only).
 *
 * This root-level script is a thin wrapper kept for the documented command:
 *   php scripts/auto_migrate.php --once   # apply all pending migrations
 *   php scripts/auto_migrate.php --check  # list pending migrations
 *
 * The canonical runner lives at VAYUMA_8/scripts/auto_migrate.php (its
 * __DIR__-relative paths resolve to VAYUMA_8/vayuma/...). The previous
 * duplicate copy here resolved ../vayuma/... to a non-existent
 * <repo>/vayuma/ directory and could never run; two divergent runners
 * also meant fixes landed in one copy only.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "FATAL: auto_migrate.php is CLI-only (never web-callable).\n");
    exit(1);
}

require __DIR__ . '/../VAYUMA_8/scripts/auto_migrate.php';
