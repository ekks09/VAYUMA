<?php
/**
 * Real-PHP tests for the offline queue's account identity:
 *   - api/session_account.php (signed in: account id; signed out: 401)
 *   - includes/pwa.php emits vayuma-account-id and vayuma-csrf only when signed in
 *   - api/.htaccess allowlists session_account
 *
 * Each case runs in a child PHP process with its own session state.
 * No database is needed. Run: php tests/session_account_tests.php
 */
$root = dirname(__DIR__);
$failures = 0;
$total = 0;
function check(string $name, bool $ok): void {
    global $failures, $total;
    $total++;
    if ($ok) { echo "ok: $name\n"; return; }
    $failures++;
    echo "FAIL: $name\n";
}

// PHP_BIN overrides; otherwise PHP_BINARY when it is executable; otherwise 'php' on PATH.
$php = getenv('PHP_BIN') ?: ((PHP_BINARY !== '' && is_executable(PHP_BINARY)) ? PHP_BINARY : 'php');
$tmp = sys_get_temp_dir() . '/vayuma_session_tests_' . bin2hex(random_bytes(4));
if (!mkdir($tmp, 0700, true) && !is_dir($tmp)) { echo "FAIL: cannot create temp dir\n"; exit(1); }

$endpoint = $root . '/api/session_account.php';
$pwa = $root . '/includes/pwa.php';
$wrap = static function (string $name, string $body) use ($tmp): string {
    $file = $tmp . '/' . $name . '.php';
    file_put_contents($file, "<?php\n" . $body . "\n");
    return $file;
};
$run = static function (string $file) use ($php): array {
    $cmd = escapeshellarg($php) . ' ' . escapeshellarg($file) . ' 2>&1';
    $out = [];
    $code = 0;
    exec($cmd, $out, $code);
    return [$code, implode("\n", $out)];
};

$signedIn = $wrap('signed_in', "session_start();\n\$_SESSION['logged_in'] = true;\n\$_SESSION['user_id'] = 7;\nrequire " . var_export($endpoint, true) . ";");
$signedOut = $wrap('signed_out', "session_start();\nrequire " . var_export($endpoint, true) . ";");
$pageIn = $wrap('page_in', "session_start();\n\$_SESSION['logged_in'] = true;\n\$_SESSION['user_id'] = 7;\nrequire " . var_export($pwa, true) . ";");
$pageOut = $wrap('page_out', "session_start();\nrequire " . var_export($pwa, true) . ";");

[$c1, $o1] = $run($signedIn);
$j1 = json_decode(trim($o1), true);
check('signed-in session returns the account id', is_array($j1) && ($j1['ok'] ?? null) === true && ($j1['account_id'] ?? null) === 7);
check('signed-in response carries no session secrets', !str_contains($o1, 'csrf') && !str_contains($o1, 'email') && !str_contains($o1, 'password'));

[$c2, $o2] = $run($signedOut);
$j2 = json_decode(trim($o2), true);
check('signed-out session is refused with a JSON 401 body', is_array($j2) && ($j2['ok'] ?? true) === false && ($j2['error'] ?? '') === 'signed_out');

[, $p1] = $run($pageIn);
check('signed-in page emits the account id meta', (bool)preg_match('/<meta name="vayuma-account-id" content="7">/', $p1));
check('signed-in page emits the CSRF meta with a non-empty token', (bool)preg_match('/<meta name="vayuma-csrf" content="([0-9a-f]{16,})">/', $p1));
[, $p2] = $run($pageOut);
check('signed-out page emits neither account nor CSRF meta', !str_contains($p2, 'vayuma-account-id') && !str_contains($p2, 'name="vayuma-csrf"'));

$htaccess = (string)file_get_contents($root . '/api/.htaccess');
check('api/.htaccess allowlists session_account', (bool)preg_match('/FilesMatch "\^\([^)]*\|session_account\)\\\\\.php\$"/', $htaccess));

foreach (glob($tmp . '/*') ?: [] as $f) { @unlink($f); }
@rmdir($tmp);

echo "\n$total checks, $failures failed\n";
exit($failures > 0 ? 1 : 0);
