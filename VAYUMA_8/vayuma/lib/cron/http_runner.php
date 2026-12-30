<?php
declare(strict_types=1);

/**
 * Run the scheduled CLI jobs behind the X-CRON-SECRET HTTP endpoints.
 * The scripts in cron/ deliberately reject web SAPIs and call exit(), so they
 * cannot be included by an Apache request. Run each exactly once in PHP CLI,
 * under a fixed, code-owned allowlist (never a path or command from a request).
 */
const VAYUMA_HTTP_CRON_SCRIPTS = [
    'ai_triggers' => 'ai_triggers_tick.php',
    'reminders_digests' => 'process_reminders_and_digests.php',
    'farm_calendar' => 'farm_calendar_tick.php',
    'daily_plan' => 'daily_plan_tick.php',
    'subscription_tick' => 'subscription_tick.php',
    'paystack_reconcile' => 'paystack_marketplace_reconcile.php',
];

/**
 * Decide the response without emitting it; an injected runner keeps auth and
 * exit-status handling testable without a live database or payment provider.
 *
 * @param callable(string): array $runner Receives the absolute, allowlisted CLI script path.
 * @return array{status:int, body:array<string,mixed>}
 */
function vayuma_cron_http_decide(string $job, string $expected, string $provided, callable $runner): array
{
    if (!isset(VAYUMA_HTTP_CRON_SCRIPTS[$job])) {
        throw new InvalidArgumentException('Unknown cron job');
    }
    $expected = trim($expected);
    if ($expected === '') {
        return ['status' => 503, 'body' => ['ok' => false, 'error' => 'cron_secret_not_configured']];
    }
    if ($provided === '' || !hash_equals($expected, $provided)) {
        return ['status' => 401, 'body' => ['ok' => false, 'error' => 'unauthorized']];
    }

    $script = dirname(__DIR__, 2) . '/cron/' . VAYUMA_HTTP_CRON_SCRIPTS[$job];
    if (!is_file($script)) {
        error_log('VAYUMA cron script missing: ' . $job);
        return ['status' => 503, 'body' => ['ok' => false, 'cron' => $job, 'error' => 'cron_script_missing']];
    }
    try {
        $result = $runner($script);
    } catch (Throwable $e) {
        // Do not expose exception messages: DB/provider failures can contain secrets.
        error_log('VAYUMA cron runner exception: ' . $job . ' (' . get_class($e) . ')');
        return ['status' => 503, 'body' => ['ok' => false, 'cron' => $job, 'error' => 'cron_runner_exception']];
    }
    if (!empty($result['timed_out'])) {
        error_log('VAYUMA cron timed out: ' . $job);
        return ['status' => 504, 'body' => ['ok' => false, 'cron' => $job, 'error' => 'cron_timeout']];
    }
    if (!empty($result['error'])) {
        // Only return one of our own known error codes, never child output.
        $error = in_array($result['error'], ['cron_cli_unavailable', 'cron_start_failed'], true)
            ? $result['error'] : 'cron_failed';
        error_log('VAYUMA cron could not start: ' . $job . ' (' . $error . ')');
        return ['status' => 503, 'body' => ['ok' => false, 'cron' => $job, 'error' => $error]];
    }
    if (($result['exit_code'] ?? null) !== 0) {
        $exitCode = (int)($result['exit_code'] ?? -1);
        error_log('VAYUMA cron failed: ' . $job . ' (exit ' . $exitCode . ')');
        return ['status' => 503, 'body' => ['ok' => false, 'cron' => $job, 'error' => 'cron_failed', 'exit_code' => $exitCode]];
    }
    return ['status' => 200, 'body' => [
        'ok' => true,
        'cron' => $job,
        'output' => trim(substr((string)($result['output'] ?? ''), 0, 2048)),
    ]];
}

/**
 * Start the CLI binary installed alongside Apache in the production PHP image.
 * proc_open's argument array bypasses the shell. Both streams are drained to
 * avoid blocking the child; only bounded stdout is returned on success. No
 * stderr, PHP stack traces, credentials, or exception messages reach HTTP.
 *
 * @return array{exit_code?:int, output?:string, timed_out?:bool, error?:string}
 */
function vayuma_cron_run_cli(string $script, ?string $phpCli = null, int $timeoutSeconds = 105): array
{
    $phpCli = $phpCli ?? PHP_BINDIR . '/php';
    if (!is_executable($phpCli) || !function_exists('proc_open')) {
        return ['error' => 'cron_cli_unavailable'];
    }
    // The workflow's curl budget is 120s; supervise the child within that
    // window instead of leaving a half-finished request or a runaway process.
    $process = @proc_open(
        [$phpCli, $script],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        dirname($script)
    );
    if (!is_resource($process)) {
        return ['error' => 'cron_start_failed'];
    }
    foreach ([$pipes[1], $pipes[2]] as $pipe) {
        stream_set_blocking($pipe, false);
    }
    $output = '';
    $deadline = microtime(true) + max(1, $timeoutSeconds);
    $timedOut = false;
    while (true) {
        $status = proc_get_status($process);
        $read = [];
        foreach ([$pipes[1], $pipes[2]] as $pipe) {
            if (!feof($pipe)) {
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
                        $output .= substr($chunk, 0, max(0, 2048 - strlen($output)));
                    }
                }
            }
        } else {
            usleep(50000);
        }
        if (!$status['running']) {
            break;
        }
        if (microtime(true) >= $deadline) {
            $timedOut = true;
            proc_terminate($process, 15);
            usleep(300000);
            if (proc_get_status($process)['running']) {
                proc_terminate($process, 9);
            }
            break;
        }
    }
    // Non-blocking streams also prevent a grandchild inheriting a pipe from
    // keeping the HTTP request open after the direct child has exited.
    foreach ([$pipes[1], $pipes[2]] as $pipe) {
        if ($pipe === $pipes[1]) {
            $output .= substr((string)stream_get_contents($pipe), 0, max(0, 2048 - strlen($output)));
        }
        fclose($pipe);
    }
    $exitCode = proc_close($process);
    // PHP < 8.3 may return -1 after proc_get_status has reaped the child.
    if ($exitCode === -1 && !$timedOut && $status['exitcode'] >= 0) {
        $exitCode = $status['exitcode'];
    }
    return ['exit_code' => $exitCode, 'output' => $output, 'timed_out' => $timedOut];
}

/** Auth first; never launch a child from an unconfigured or unauthorised request. */
function vayuma_cron_http_handle(string $job): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    $expected = (string)(getenv('VAYUMA_CRON_SECRET') ?: '');
    $provided = (string)($_SERVER['HTTP_X_CRON_SECRET'] ?? '');
    $decision = vayuma_cron_http_decide($job, $expected, $provided, static function (string $script): array {
        // Apache's default PHP time limit is shorter than the curl budget.
        // The subprocess has its own stricter wall-clock deadline above.
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        return vayuma_cron_run_cli($script);
    });
    http_response_code($decision['status']);
    echo json_encode($decision['body'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
