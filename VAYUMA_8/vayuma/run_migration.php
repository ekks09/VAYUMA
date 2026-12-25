<?php
/**
 * VAYUMA Migration Runner
 * Executes .sql migration files against the vayuma_db database.
 * Usage: php run_migration.php <migration_file.sql>
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/config/db.php';

$migrationFile = $argv[1] ?? null;
if (!$migrationFile || !file_exists($migrationFile)) {
    echo "Usage: php run_migration.php <path/to/migration.sql>\n";
    exit(1);
}

$sql = file_get_contents($migrationFile);
if ($sql === false) {
    echo "Error: Could not read migration file.\n";
    exit(1);
}

// Split by semicolons, but be careful with DELIMITER blocks
$statements = [];
$current = '';
$inDelimiter = false;
$delimiter = ';';

$lines = explode("\n", $sql);
foreach ($lines as $line) {
    $trimmed = trim($line);
    
    // Handle DELIMITER changes
    if (stripos($trimmed, 'DELIMITER') === 0) {
        $parts = explode(' ', $trimmed, 2);
        if (isset($parts[1])) {
            $delimiter = trim($parts[1]);
        }
        continue;
    }
    
    $current .= $line . "\n";
    
    // Check if line ends with the delimiter
    if (substr(rtrim($current), -strlen($delimiter)) === $delimiter) {
        $statements[] = rtrim($current, $delimiter . "\r\n ");
        $current = '';
    }
}

// Handle remaining content
if (trim($current) !== '') {
    $statements[] = trim($current);
}

echo "Running migration: " . basename($migrationFile) . "\n";
echo "Found " . count($statements) . " statement(s)\n\n";

$success = 0;
$failed = 0;

foreach ($statements as $i => $stmt) {
    $stmt = trim($stmt);
    if ($stmt === '') continue;
    
    // Strip leading comment lines instead of skipping the whole chunk: a
    // file opening with a -- header used to lose its first statement.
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
    
    try {
        $result = $conn->query($stmt);
        if ($result === false) {
            throw new RuntimeException($conn->error !== '' ? $conn->error : 'Migration statement failed');
        }
        $success++;
        echo "  [" . ($i + 1) . "] OK\n";
    } catch (Throwable $e) {
        $failed++;
        echo "  [" . ($i + 1) . "] FAILED: " . $e->getMessage() . "\n";
        echo "    Statement: " . substr($stmt, 0, 200) . "...\n";
    }
}

echo "\nMigration complete: $success succeeded, $failed failed.\n";
if ($failed > 0) {
    exit(1);
}
