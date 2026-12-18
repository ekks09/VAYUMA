#!/usr/bin/env php
<?php
/**
 * VAYUMA — Auto-migration runner (CLI only).
 *
 * Applies pending .sql migration files from database/migrations/ in
 * dependency order. Safe to re-run: uses schema_migrations tracking table
 * with a file lock to prevent concurrent runs.
 *
 * Usage:
 *   php scripts/auto_migrate.php --once   # Apply all pending migrations once
 *   php scripts/auto_migrate.php --check  # List pending migrations, exit 0
 *
 * Never call from a web request. Use only from CLI/deploy hooks.
 */
declare(strict_types=1);

require_once __DIR__ . '/../vayuma/config/db.php';

$conn->set_charset('utf8mb4');

// Ensure the tracking table exists
$conn->query(file_get_contents(__DIR__ . '/../vayuma/database/migrations/000_schema_migrations.sql'));

// A file lock to prevent concurrent auto-migration runs
$lockFile = __DIR__ . '/.auto_migrate.lock';
$lock = @fopen($lockFile, 'c');
if (!$lock) {
    fail("Could not open lock file for auto-migration");
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    fail("Another migration is already running. Aborting.");
}

$migrationsDir = __DIR__ . '/../vayuma/database/migrations';
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($migrationsDir));
$sqlFiles = [];
foreach ($files as $file) {
    if ($file->isFile() && $file->getExtension() === 'sql') {
        $sqlFiles[] = $file->getPathname();
    }
}
sort($sqlFiles);

// Get already-applied migrations
$applied = [];
$res = $conn->query('SELECT migration FROM schema_migrations');
if ($res) {
    while ($row = $res->fetch_assoc()) {
        $applied[] = $row['migration'];
    }
    $res->free();
}

$checkOnly = in_array('--check', $argv, true);
$pending = [];
foreach ($sqlFiles as $path) {
    $relative = str_replace(__DIR__ . '/../vayuma/', '', $path);
    if (!in_array($relative, $applied, true)) {
        $pending[] = ['path' => $path, 'relative' => $relative];
    }
}

if ($checkOnly) {
    if (empty($pending)) {
        echo "No pending migrations. Database is up to date.\n";
        flock($lock, LOCK_UN);
        fclose($lock);
        exit(0);
    }
    echo "Pending migrations:\n";
    foreach ($pending as $p) {
        echo "  - " . $p['relative'] . "\n";
    }
    flock($lock, LOCK_UN);
    fclose($lock);
    exit(0);
}

if (empty($pending)) {
    echo "No pending migrations. Database is up to date.\n";
    flock($lock, LOCK_UN);
    fclose($lock);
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

    echo "  [APPLY] $relative ... ";
    try {
        // Split into individual statements
        $statements = [];
        $current = '';
        $delimiter = ';';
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
            if ($stmt === '') {
                continue;
            }
            if (strpos($stmt, '--') === 0 || strpos($stmt, '/*') === 0) {
                continue;
            }
            if (strtoupper(substr($stmt, 0, 6)) === 'DECLARE') {
                continue;
            }
            $result = $conn->query($stmt);
            if ($result === false) {
                throw new RuntimeException($conn->error ?: 'Statement failed');
            }
        }

        // Record the migration
        $stmt = $conn->prepare(
            'INSERT INTO schema_migrations (migration, checksum) VALUES (?, ?) ' .
            'ON DUPLICATE KEY UPDATE applied_at = CURRENT_TIMESTAMP, checksum = VALUES(checksum)'
        );
        $checksum = sha1($sql);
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
        echo "  Stopping migration run to avoid partial application.\n";
        break;
    }
}

echo "\nMigration run complete: $appliedCount applied, $failedCount failed.\n";
flock($lock, LOCK_UN);
fclose($lock);
exit($failedCount > 0 ? 1 : 0);

function fail(string $msg): void {
    fwrite(STDERR, "FATAL: $msg\n");
    exit(1);
}