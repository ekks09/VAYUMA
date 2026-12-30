<?php
declare(strict_types=1);
/** Offline contract tests: no DB, external provider or real cron job is run. */
require_once __DIR__ . '/../lib/cron/http_runner.php';

$passed = 0;
$failed = 0;
function check_cron(bool $ok, string $name): void
{
    global $passed, $failed;
    if ($ok) { $passed++; echo "PASS  $name\n"; return; }
    $failed++; echo "FAIL  $name\n";
}

$secret = 'test-only-not-a-real-credential';
foreach (VAYUMA_HTTP_CRON_SCRIPTS as $job => $file) {
    $script = dirname(__DIR__) . '/cron/' . $file;
    check_cron(is_file($script), "$job resolves to the real CLI script");
    $endpoint = (string)file_get_contents(dirname(__DIR__) . '/api/cron/' . $job . '.php');
    check_cron(str_contains($endpoint, "vayuma_cron_http_handle('$job')") &&
        str_contains($endpoint, "dirname(__DIR__, 2) . '/lib/cron/http_runner.php'") &&
        !str_contains($endpoint, "require __DIR__ . '/../cron/"),
        "$job endpoint goes through the shared CLI runner (not a web include)");
    check_cron(str_contains((string)file_get_contents($script), "PHP_SAPI !== 'cli'"),
        "$job worker stays CLI-only");
    $calls = [];
    $runner = static function (string $path) use (&$calls): array {
        $calls[] = $path;
        return ['exit_code' => 0, 'output' => "tick complete\n"];
    };
    foreach (['' => 401, 'invalid' => 401] as $provided => $status) {
        $response = vayuma_cron_http_decide($job, $secret, $provided, $runner);
        check_cron($response['status'] === $status && $response['body']['error'] === 'unauthorized' && $calls === [],
            "$job rejects an absent/wrong secret without running");
    }
    $response = vayuma_cron_http_decide($job, ' ', $secret, $runner);
    check_cron($response['status'] === 503 && $response['body']['error'] === 'cron_secret_not_configured' && $calls === [],
        "$job fails closed when not configured");
    $response = vayuma_cron_http_decide($job, ' ' . $secret . ' ', $secret, $runner);
    check_cron($response['status'] === 200 && $response['body'] === [
        'ok' => true, 'cron' => $job, 'output' => 'tick complete',
    ] && $calls === [$script], "$job runs its allowlisted script exactly once");
    check_cron(!str_contains(json_encode($response), $secret), "$job does not echo the secret");
}

$noOp = static function (string $script): array { return ['exit_code' => 0]; };
try {
    vayuma_cron_http_decide('not_allowlisted', $secret, $secret, $noOp);
    check_cron(false, 'unlisted jobs are forbidden');
} catch (InvalidArgumentException $expected) {
    check_cron(true, 'unlisted jobs are forbidden');
}
$job = 'ai_triggers';
$failure = vayuma_cron_http_decide($job, $secret, $secret,
    static function (): array { return ['exit_code' => 7, 'output' => 'private output']; });
check_cron($failure['status'] === 503 && $failure['body']['error'] === 'cron_failed' &&
    $failure['body']['exit_code'] === 7 && !str_contains(json_encode($failure), 'private'),
    'nonzero CLI exit is a safe HTTP failure (not a false ok:true)');
$timeout = vayuma_cron_http_decide($job, $secret, $secret,
    static function (): array { return ['exit_code' => -1, 'timed_out' => true]; });
check_cron($timeout['status'] === 504 && $timeout['body']['error'] === 'cron_timeout',
    'timed-out CLI is a visible HTTP failure');
$unavailable = vayuma_cron_http_decide($job, $secret, $secret,
    static function (): array { return ['error' => 'cron_cli_unavailable']; });
check_cron($unavailable['status'] === 503 && $unavailable['body']['error'] === 'cron_cli_unavailable',
    'missing PHP CLI is a visible HTTP failure');
$exception = vayuma_cron_http_decide($job, $secret, $secret,
    static function (): array { throw new RuntimeException('private stack detail'); });
check_cron($exception['status'] === 503 && $exception['body']['error'] === 'cron_runner_exception' &&
    !str_contains(json_encode($exception), 'private'), 'runner exception details are not exposed');

$php = PHP_BINDIR . '/php';
if (function_exists('proc_open') && is_executable($php)) {
    // Runs against the actual PHP CLI (including inside the Render Docker image).
    // The fixture never touches an application database or the real cron files.
    $tmp = sys_get_temp_dir() . '/vayuma-cron-test-' . bin2hex(random_bytes(5));
    mkdir($tmp, 0700);
    $fixture = $tmp . '/fixture.php';
    try {
        file_put_contents($fixture, '<?php echo PHP_SAPI, " tick complete\\n";');
        $real = vayuma_cron_run_cli($fixture, $php, 5);
        check_cron(($real['exit_code'] ?? null) === 0 && trim($real['output'] ?? '') === 'cli tick complete',
            'real child executes once under CLI and returns stdout');
        file_put_contents($fixture, '<?php fwrite(STDERR, "private error\\n"); echo "private output"; exit(7);');
        $real = vayuma_cron_run_cli($fixture, $php, 5);
        check_cron(($real['exit_code'] ?? null) === 7,
            'real child reports nonzero exit even after proc_get_status');
        $failure = vayuma_cron_http_decide($job, $secret, $secret,
            static function () use ($real): array { return $real; });
        check_cron($failure['status'] === 503 && !str_contains(json_encode($failure), 'private'),
            'real child stderr and stdout are not exposed on failure');
        // A missing DB must not be interpreted as a successful cron tick.
        // Force failure at configuration validation (no network or live DB).
        $dbConfig = dirname(__DIR__) . '/config/db.php';
        file_put_contents($fixture, '<?php putenv("APP_ENV=staging"); putenv("DB_HOST="); '
            . 'require ' . var_export($dbConfig, true) . '; echo "unexpected";');
        $real = vayuma_cron_run_cli($fixture, $php, 5);
        check_cron(($real['exit_code'] ?? null) === 1 && !str_contains($real['output'] ?? '', 'unexpected'),
            'real CLI database bootstrap exits nonzero when configuration is missing');
        file_put_contents($fixture, '<?php sleep(3); echo "late";');
        $real = vayuma_cron_run_cli($fixture, $php, 1);
        check_cron(($real['timed_out'] ?? false) === true, 'real slow child is terminated by the deadline');
    } finally {
        @unlink($fixture);
        @rmdir($tmp);
    }
} else {
    echo "SKIP  subprocess checks require native PHP CLI (run in the Docker CI job)\n";
}

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
