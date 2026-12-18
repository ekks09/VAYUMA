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

require_once __DIR__ . '/../vayuma/config/db.php';

$conn->set_charset('utf8mb4');

// Ensure the tracking table exists.
$conn->query(file_get_contents(__DIR__ . '/../vayuma/database/migrations/000_schema_migrations.sql'));

$migrationsDir = __DIR__ . '/../vayuma/database/migrations';

// Collect all .sql files (recursive), sorted alphabetically.
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($migrationsDir));
$sqlFiles = [];
foreach ($files as $file) {
    if ($file->isFile() && $file->getExtension() === 'sql') {
        $sqlFiles[] = $file->getPathname();
    }
}
sort($sqlFiles);

// Get already-applied migrations.
$applied = [];
$res = $conn->query('SELECT migration FROM schema_migrations');
if ($res) {
    while ($row = $res->fetch_assoc()) {
        $applied[] = $row['migration'];
    }
    $res->free();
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
            if ($stmt === '') continue;
            if (strpos($stmt, '--') === 0 || strpos($stmt, '/*') === 0) continue;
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
