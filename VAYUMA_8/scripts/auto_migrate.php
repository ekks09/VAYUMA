<?php
/**
 * VAYUMA — Auto-migration runner.
 * Scans database/migrations/ for .sql files, compares against schema_migrations,
 * and applies any pending migrations in alphabetical order.
 *
 * Usage:
   php scripts/auto_migrate.php          # apply all pending migrations
   php scripts/auto_migrate.php --check  # list pending migrations only
 *
 * Safe to re-run: each migration is applied once and recorded in
 * schema_migrations. All migration SQL should be idempotent (IF NOT EXISTS,
 * ON DUPLICATE KEY, etc.) in case of partial application.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "FATAL: auto_migrate.php is CLI-only (never web-callable).\n");
    exit(1);
}

require_once __DIR__ . '/../vayuma/config/db.php';

$conn->set_charset('utf8mb4');

// Ensure the tracking table exists.
$conn->query(file_get_contents(__DIR__ . '/../vayuma/database/migrations/000_schema_migrations.sql'));

$migrationsDir = __DIR__ . '/../vayuma/database/migrations';

// Collect all .sql files (recursive), sorted alphabetically.
// Destructive-by-design files are NEVER glob-applied: *_rollback.sql files
// undo their forward migration and community/000_drop_legacy.sql drops the
// legacy community tables. Both remain in the repo for explicit, reviewed
// manual runs only — applying them automatically (after their forward
// counterparts, alphabetically) silently destroyed created schema.
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($migrationsDir));
$sqlFiles = [];
$excludedFiles = [];
foreach ($files as $file) {
    if (!$file->isFile() || strtolower($file->getExtension()) !== 'sql') {
        continue;
    }
    $pathname = $file->getPathname();
    $relativePath = str_replace('\\', '/', str_replace(__DIR__ . '/../vayuma/', '', $pathname));
    $isRollback = (bool)preg_match('/_rollback\.sql$/i', $pathname);
    $isDropLegacy = $relativePath === 'database/migrations/community/000_drop_legacy.sql';
    if ($isRollback || $isDropLegacy) {
        $excludedFiles[] = $relativePath;
        continue;
    }
    $sqlFiles[] = $pathname;
}
sort($sqlFiles);
if ($excludedFiles !== []) {
    sort($excludedFiles);
    echo "Skipping destructive-by-design migration(s) (manual runs only):\n";
    foreach ($excludedFiles as $excluded) {
        echo "  [EXCLUDE] $excluded\n";
    }
    echo "\n";
}

// Get already-applied migrations (name => recorded checksum, when present).
$applied = [];
$appliedChecksums = [];
$res = $conn->query('SELECT migration, checksum FROM schema_migrations');
if ($res) {
    while ($row = $res->fetch_assoc()) {
        $applied[] = $row['migration'];
        if (isset($row['checksum']) && $row['checksum'] !== '') {
            $appliedChecksums[$row['migration']] = $row['checksum'];
        }
    }
    $res->free();
}

// Refuse to run when an already-applied migration file has changed since it
// was applied: silently skipping it (name-only tracking) let edited files
// diverge from the live schema with no signal. Fail loudly instead; an
// operator must reconcile the file or the recorded checksum deliberately.
foreach ($sqlFiles as $path) {
    $relative = str_replace(__DIR__ . '/../vayuma/', '', $path);
    if (!isset($appliedChecksums[$relative])) {
        continue;
    }
    $currentChecksum = sha1(trim((string)file_get_contents($path)));
    // Trimmed comparison: the apply path below hashes the trimmed contents.
    if (!hash_equals($appliedChecksums[$relative], $currentChecksum)) {
        fwrite(STDERR, "FATAL: checksum drift for already-applied migration {$relative}.\n");
        fwrite(STDERR, "  recorded: {$appliedChecksums[$relative]}\n  current:  {$currentChecksum}\n");
        fwrite(STDERR, "Reconcile the file against the live schema before migrating again.\n");
        exit(1);
    }
}

$pending = [];
foreach ($sqlFiles as $path) {
    $relative = str_replace(__DIR__ . '/../vayuma/', '', $path);
    if (!in_array($relative, $applied, true)) {
        $pending[] = ['path' => $path, 'relative' => $relative];
    }
}

$checkOnly = in_array('--check', $argv, true) || in_array('-c', $argv, true);

if ($checkOnly) {
    if (empty($pending)) {
        echo "No pending migrations. Database is up to date.\n";
        exit(0);
    }
    echo "Pending migrations:\n";
    foreach ($pending as $p) {
        echo "  - " . $p['relative'] . "\n";
    }
    exit(0);
}

if (empty($pending)) {
    echo "No pending migrations. Database is up to date.\n";
    exit(0);
}

echo "Found " . count($pending) . " pending migration(s). Applying...\n\n";

$appliedCount = 0;
$failedCount = 0;

foreach ($pending as $m) {
    $path = $m['path'];
    $relative = $m['relative'];
    $sql = trim((string)file_get_contents($path));
    if ($sql === '') {
        echo "  [SKIP] $relative — empty file\n";
        continue;
    }

    $checksum = sha1($sql);

    echo "  [APPLY] $relative ... ";

    try {
        // Split into individual statements (basic semicolon split).
        $statements = [];
        $current = '';
        $delimiter = ';';
        $inDelimiter = false;
        foreach (explode("\n", $sql) as $line) {
            $trimmed = trim($line);
            if (stripos($trimmed, 'DELIMITER') === 0) {
                $parts = explode(' ', $trimmed, 2);
                if (isset($parts[1])) {
                    $delimiter = trim($parts[1]);
                }
                continue;
            }
            $current .= $line . "\n";
            if (substr(rtrim($current), -strlen($delimiter)) === $delimiter) {
                $statements[] = rtrim($current, $delimiter . "\r\n ");
                $current = '';
            }
        }
        if (trim($current) !== '') {
            $statements[] = trim($current);
        }

        $conn->autocommit(FALSE);
        $conn->begin_transaction();

        foreach ($statements as $stmt) {
            $stmt = trim($stmt);
            // Strip leading comment lines from the chunk instead of skipping
            // it wholesale: files that open with a -- header comment used to
            // lose their entire first statement (e.g. the sole CREATE in
            // 2026_12_weather_retry_backoff.sql).
            while ($stmt !== '') {
                if (str_starts_with($stmt, '--')) {
                    $nl = strpos($stmt, "\n");
                    $stmt = $nl === false ? '' : trim(substr($stmt, $nl + 1));
                    continue;
                }
                if (str_starts_with($stmt, '/*')) {
                    $end = strpos($stmt, '*/');
                    $stmt = $end === false ? '' : trim(substr($stmt, $end + 2));
                    continue;
                }
                break;
            }
            if ($stmt === '') continue;
            if (strtoupper(substr($stmt, 0, 6)) === 'DECLARE') continue;

            $result = $conn->query($stmt);
            if ($result === false) {
                throw new RuntimeException($conn->error !== '' ? $conn->error : 'Statement failed');
            }
        }

        // Record the migration as applied.
        $stmt = $conn->prepare(
            'INSERT INTO schema_migrations (migration, checksum) VALUES (?, ?) ON DUPLICATE KEY UPDATE applied_at = CURRENT_TIMESTAMP, checksum = VALUES(checksum)'
        );
        $stmt->bind_param('ss', $relative, $checksum);
        $stmt->execute();
        $stmt->close();

        $conn->commit();
        $conn->autocommit(TRUE);

        $appliedCount++;
        echo "OK\n";
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $e2) {}
        try { $conn->autocommit(TRUE); } catch (Throwable $e2) {}

        $failedCount++;
        echo "FAILED: " . $e->getMessage() . "\n";
        echo "    Stopping migration run to avoid partial application.\n";
        break;
    }
}

echo "\nMigration run complete: $appliedCount applied, $failedCount failed.\n";
exit($failedCount > 0 ? 1 : 0);
