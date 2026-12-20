<?php
/**
 * Server-side Community feed ingestion runner (runtime cache writer).
 *
 * The Docker image never fetches external content providers. After deploy,
 * this runner executes the packaged Python pipeline (fetch -> curate ->
 * dedupe -> atomic publish) against the runtime cache directory
 * assets/community-feed/, so the Community feed keeps refreshing while image
 * construction stays deterministic.
 *
 * Trigger paths:
 *   - cron/refresh_community_feed.php   (CLI operator / system cron)
 *   - cron/community_ingest.php         (token-guarded HTTP trigger used by
 *                                        the Community Feed Refresh workflow)
 *
 * A failed run never deletes or replaces the previous artifact pair: the
 * pipeline only commits when validation and minimum post counts pass, so a
 * total source outage preserves last-known-good external updates.
 *
 * No secrets are logged or echoed; captured pipeline output is URL-redacted.
 */

/** @return array{dir:string,python:string,available:bool} */
function vayuma_community_pipeline(): array
{
    $candidates = [];
    $envDir = trim((string)(getenv('VAYUMA_FEED_PIPELINE_DIR') ?: ''));
    if ($envDir !== '') {
        $candidates[] = $envDir;
    }
    $candidates[] = '/opt/vayuma/community_seed_pipeline';
    // Repository layout: vayuma/lib/community -> repository root is four up.
    $candidates[] = dirname(__DIR__, 4) . '/scripts/community_seed_pipeline';
    $candidates[] = dirname(__DIR__, 3) . '/scripts/community_seed_pipeline';
    foreach ($candidates as $dir) {
        if (is_file($dir . '/refresh_feed.py') && is_file($dir . '/sources.json')) {
            return ['dir' => $dir, 'python' => trim((string)(getenv('VAYUMA_FEED_PYTHON') ?: 'python3')), 'available' => true];
        }
    }
    return ['dir' => '', 'python' => 'python3', 'available' => false];
}

function vayuma_community_redact_urls(string $text): string
{
    return (string)preg_replace('~https?://[^\s"\'<>]+~i', '[redacted-url]', $text);
}

/**
 * Run the packaged ingestion pipeline once, atomically republishing the
 * runtime feed cache on success and leaving it untouched on failure.
 *
 * @param array{timeout_sec?:int} $options
 * @return array{ok:bool, error:?string, duration_ms:int, stdout:string, stderr:string,
 *               health:?array, artifact_generated_at:?string, artifact_posts:int}
 */
function vayuma_community_run_ingestion(array $options = []): array
{
    $started = microtime(true);
    $dryRun = !empty($options['dry_run']);
    $timeoutSec = max(60, min(900, (int)($options['timeout_sec'] ?? 540)));
    $pipeline = vayuma_community_pipeline();
    $appRoot = dirname(__DIR__, 2); // .../vayuma
    $healthPath = $appRoot . '/assets/community-feed/community_feed_source_health.json';
    $stageStats = ['fetched_count' => 0, 'filtered_host_count' => 0, 'upserted_count' => 0,
        'skipped_existing_count' => 0, 'http_status' => null, 'db_error' => null, 'manifest_mismatches' => []];
    $stageError = null;

    $finish = static function (bool $ok, ?string $error, string $stdout, string $stderr,
                               ?array $health) use ($started, $healthPath, $appRoot, &$stageStats, &$stageError): array {
        $generatedAt = null;
        $posts = 0;
        $current = $appRoot . '/assets/community-feed/community_feed_current.json';
        if (is_file($current)) {
            $raw = @file_get_contents($current);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($decoded)) {
                $generatedAt = isset($decoded['pool_meta']['generated_at'])
                    ? (string)$decoded['pool_meta']['generated_at'] : null;
                $posts = (int)($decoded['count'] ?? 0);
            }
        }
        $diagnostics = $stageStats;
        if (is_array($health['sources'] ?? null)) foreach ($health['sources'] as $sourceHealth) {
            if (is_array($sourceHealth) && isset($sourceHealth['last_http_status'])) { $diagnostics['http_status'] = (int)$sourceHealth['last_http_status']; break; }
        }
        if ($stageError !== null) $diagnostics['db_error'] = $stageError;
        error_log('community_ingestion_diagnostics=' . json_encode($diagnostics, JSON_UNESCAPED_SLASHES));
        return [
            'ok' => $ok,
            'error' => $error,
            'duration_ms' => (int)round((microtime(true) - $started) * 1000),
            'stdout' => vayuma_community_redact_urls($stdout),
            'stderr' => vayuma_community_redact_urls($stderr),
            'health' => $health,
            'artifact_generated_at' => $generatedAt,
            'artifact_posts' => $posts,
            'research_stage' => $stageStats,
            'research_stage_error' => $stageError,
        ];
    };

    if (!$pipeline['available']) {
        return $finish(false, 'pipeline_unavailable', '', 'packaged ingestion pipeline not found', null);
    }

    $workDir = sys_get_temp_dir() . '/vayuma-ingest-' . bin2hex(random_bytes(6));
    if (!@mkdir($workDir, 0700, true) && !is_dir($workDir)) {
        return $finish(false, 'workdir_unavailable', '', 'could not create ingestion work directory', null);
    }

    $cmd = [
        $pipeline['python'],
        $pipeline['dir'] . '/refresh_feed.py',
        '--public-feed-only', '--min-posts', '1',
        '--limit', '2500', '--pool-target', '1000',
        '--work-dir', $workDir,
        '--sources-file', $pipeline['dir'] . '/sources.json',
    ];
    $env = array_merge(getenv(), [
        'VAYUMA_FEED_APP_ROOT' => $appRoot,
        'VAYUMA_FEED_PIPELINE_DIR' => $pipeline['dir'],
    ]);
    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = @proc_open($cmd, $descriptors, $pipes, null, $env);
    if (!is_resource($proc)) {
        vayuma_community_cleanup_dir($workDir);
        return $finish(false, 'python_unavailable', '', 'python3 runtime is unavailable on this host', null);
    }
    foreach ($pipes as $pipe) {
        stream_set_blocking($pipe, false);
    }
    $stdout = '';
    $stderr = '';
    $deadline = microtime(true) + $timeoutSec;
    $timedOut = false;
    while (true) {
        $status = proc_get_status($proc);
        $read = [];
        foreach ($pipes as $pipe) {
            if (is_resource($pipe) && !feof($pipe)) {
                $read[] = $pipe;
            }
        }
        if ($read) {
            $write = null;
            $except = null;
            if (@stream_select($read, $write, $except, 0, 200000) > 0) {
                foreach ($read as $pipe) {
                    $chunk = (string)fread($pipe, 8192);
                    if ($pipe === $pipes[1]) {
                        $stdout .= $chunk;
                    } else {
                        $stderr .= $chunk;
                    }
                }
            }
        }
        if (!$status['running']) {
            break;
        }
        if (microtime(true) > $deadline) {
            $timedOut = true;
            proc_terminate($proc, 15);
            usleep(300000);
            $status = proc_get_status($proc);
            if ($status['running']) {
                proc_terminate($proc, 9);
            }
            break;
        }
        usleep(50000);
    }
    foreach ($pipes as $pipe) {
        if (is_resource($pipe)) {
            $stdout .= (string)stream_get_contents($pipe);
            fclose($pipe);
        }
    }
    $exitCode = proc_close($proc);
    $fetchedMetadata = $workDir . '/fetched_sources.jsonl';
    if (is_file($fetchedMetadata)) {
        try {
            require_once $appRoot . '/config/db.php';
            if (!isset($conn) || !$conn instanceof mysqli) throw new RuntimeException('community_database_unavailable');
            require_once __DIR__ . '/research_staging.php';
            $stageStats = vayuma_community_stage_research_metadata($fetchedMetadata, $pipeline['dir'] . '/sources.json', $conn, $dryRun);
        } catch (Throwable $stageFailure) {
            $stageError = preg_replace('/[^a-zA-Z0-9_:-]/', '', $stageFailure->getMessage()) ?: 'research_stage_failed';
        }
    }
    vayuma_community_cleanup_dir($workDir);

    $health = null;
    if (is_file($healthPath)) {
        $raw = @file_get_contents($healthPath);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($decoded)) {
            $health = $decoded;
        }
    }
    if ($timedOut) {
        return $finish(false, 'timeout', $stdout, $stderr . "\ningestion exceeded {$timeoutSec}s", $health);
    }
    if ($exitCode !== 0) {
        $error = $health !== null
            ? ('pipeline_exit_' . $exitCode)
            : 'pipeline_unavailable';
        return $finish(false, $error, $stdout, $stderr, $health);
    }
    if ($health === null) {
        return $finish(false, 'health_report_missing', $stdout, $stderr, null);
    }
    if ($stageError !== null) {
        return $finish(false, 'research_stage_failed', $stdout, $stderr, $health);
    }
    return $finish(true, null, $stdout, $stderr, $health);
}

/** Compact, secret-free summary for HTTP responses and workflow summaries. */
function vayuma_community_ingestion_summary(array $result): array
{
    $health = is_array($result['health'] ?? null) ? $result['health'] : [];
    $sources = [];
    foreach (($health['sources'] ?? []) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $sources[] = [
            'id' => (string)($row['id'] ?? ''),
            'status' => (string)($row['status'] ?? 'unknown'),
            'records_received' => (int)($row['records_received'] ?? 0),
            'records_accepted' => (int)($row['records_accepted'] ?? 0),
            'duplicates_rejected' => (int)($row['duplicates_rejected'] ?? 0),
            'last_successful_fetch' => isset($row['last_successful_fetch']) ? (string)$row['last_successful_fetch'] : null,
            'last_http_status' => isset($row['last_http_status']) ? (int)$row['last_http_status'] : null,
            'next_retry_at' => isset($row['next_retry_at']) ? (string)$row['next_retry_at'] : null,
            'failure' => $row['failure'] !== null && $row['failure'] !== ''
                ? vayuma_community_redact_urls((string)$row['failure']) : null,
        ];
    }
    return [
        'ok' => (bool)($result['ok'] ?? false),
        'error' => isset($result['error']) && $result['error'] !== null ? (string)$result['error'] : null,
        'duration_ms' => (int)($result['duration_ms'] ?? 0),
        'overall' => (string)($health['overall'] ?? 'unknown'),
        'generated_at' => isset($health['generated_at']) ? (string)$health['generated_at'] : null,
        'artifact_generated_at' => isset($result['artifact_generated_at']) ? (string)$result['artifact_generated_at'] : null,
        'artifact_posts' => (int)($result['artifact_posts'] ?? 0),
        'fetched_count' => (int)($result['research_stage']['fetched_count'] ?? 0),
        'filtered_host_count' => (int)($result['research_stage']['filtered_host_count'] ?? 0),
        'upserted_count' => (int)($result['research_stage']['upserted_count'] ?? 0),
        'skipped_existing_count' => (int)($result['research_stage']['skipped_existing_count'] ?? 0),
        'http_status' => $result['research_stage']['http_status'] ?? (function () use ($sources) { foreach ($sources as $s) if ($s['last_http_status'] !== null) return $s['last_http_status']; return null; })(),
        'db_error' => $result['research_stage']['db_error'] ?? ($result['research_stage_error'] ?? null),
        'manifest_mismatches' => is_array($result['research_stage']['manifest_mismatches'] ?? null) ? $result['research_stage']['manifest_mismatches'] : [],
        'research_stage' => is_array($result['research_stage'] ?? null) ? $result['research_stage'] : null,
        'research_stage_error' => isset($result['research_stage_error']) ? (string)$result['research_stage_error'] : null,
        'sources' => $sources,
    ];
}

function vayuma_community_cleanup_dir(string $dir): void
{
    if ($dir === '' || strpos($dir, sys_get_temp_dir()) !== 0 || !is_dir($dir)) {
        return;
    }
    try {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    } catch (Throwable $ignored) {
        // Temp-dir cleanup is best effort; the work dir is uniquely named.
    }
}
