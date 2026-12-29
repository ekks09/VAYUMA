<?php
/**
 * Tests for Community post signals (Interested / Show more like this).
 *
 * Covers lib/community/post_signal_rules.php: CSRF, sign-in, handle, validation,
 * missing table, idempotent insert, removal, error envelope, and execution
 * against an in-memory fake connection. No database is opened and no live
 * TiDB/Render service is contacted. Endpoint wiring (session, core.php) is
 * checked by php -l and static assertions only.
 *
 * Usage: php tests/community_post_signal_tests.php
 */
declare(strict_types=1);

require __DIR__ . '/../lib/community/post_signal_rules.php';

$passed = 0;
$failed = 0;
function check(bool $ok, string $name, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) { $passed++; echo "PASS  $name\n"; return; }
    $failed++;
    echo "FAIL  $name" . ($detail !== '' ? "  [$detail]" : '') . "\n";
}

/** In-memory stand-in for a mysqli prepared statement. Records binds and executes. */
final class FakeStmt
{
    public array $binds = [];
    public int $executes = 0;
    public int $closes = 0;
    public function __construct(private bool $executeOk) {}
    public function bind_param(string $types, &$a, &$b, &$c): bool { $this->binds = [$types, $a, $b, $c]; return true; }
    public function execute(): bool { $this->executes++; return $this->executeOk; }
    public function close(): bool { $this->closes++; return true; }
}
final class FakeConn
{
    public array $prepared = [];
    public function __construct(private $stmtResult) {}
    public function prepare(string $sql)
    {
        $this->prepared[] = $sql;
        return $this->stmtResult;
    }
}

$KEY = str_repeat('a', 16) . str_repeat('b', 16);   // 32 hex chars, valid
$good = ['post_key' => $KEY, 'signal' => 'interested', 'active' => '1'];
$errorCodes = ['auth_required', 'csrf_invalid', 'handle_required', 'validation', 'feature_unavailable'];

// --- CSRF ----------------------------------------------------------------------
check(vayuma_cm_post_signal_csrf_ok('tok', 'tok', null) === true, 'csrf: matching header token accepted');
check(vayuma_cm_post_signal_csrf_ok('tok', '', 'tok') === true, 'csrf: matching body token accepted');
check(vayuma_cm_post_signal_csrf_ok('tok', 'other', null) === false, 'csrf: mismatched header rejected');
check(vayuma_cm_post_signal_csrf_ok('tok', '', 'other') === false, 'csrf: mismatched body rejected');
check(vayuma_cm_post_signal_csrf_ok('tok', '', null) === false, 'csrf: missing token rejected');
check(vayuma_cm_post_signal_csrf_ok('', 'x', 'x') === false, 'csrf: empty session token never matches');
check(vayuma_cm_post_signal_csrf_ok('tok', '', ['tok']) === false, 'csrf: non-string body token rejected');

// --- Decision order and envelopes ---------------------------------------------
$r = vayuma_cm_post_signal_decide(false, false, null, true, $good);
check($r['ok'] === false && $r['status'] === 401 && $r['error']['code'] === 'auth_required', 'unauthenticated: 401 auth_required (checked before CSRF)');
check(!isset($r['plan']) && !isset($r['data']), 'unauthenticated: no plan and no data');

$r = vayuma_cm_post_signal_decide(true, false, '42', true, $good);
check($r['status'] === 403 && $r['error']['code'] === 'csrf_invalid', 'missing or invalid CSRF: 403 csrf_invalid');
check(!isset($r['plan']), 'invalid CSRF: nothing planned');

$r = vayuma_cm_post_signal_decide(true, true, null, true, $good);
check($r['status'] === 403 && $r['error']['code'] === 'handle_required', 'no community handle: 403 handle_required');

// --- Validation -----------------------------------------------------------------
$badKeys = [
    'missing key' => [['signal' => 'interested', 'active' => '1']],
    'empty key' => [['post_key' => '', 'signal' => 'interested', 'active' => '1']],
    'too short' => [['post_key' => 'abc123', 'signal' => 'interested', 'active' => '1']],
    'non-hex' => [['post_key' => str_repeat('z', 32), 'signal' => 'interested', 'active' => '1']],
    'too long' => [['post_key' => str_repeat('a', 65), 'signal' => 'interested', 'active' => '1']],
    'path traversal' => [['post_key' => '../../etc/passwd', 'signal' => 'interested', 'active' => '1']],
    'array key' => [['post_key' => ['x'], 'signal' => 'interested', 'active' => '1']],
];
foreach ($badKeys as $label => [$in]) {
    $r = vayuma_cm_post_signal_decide(true, true, '42', true, $in);
    check($r['ok'] === false && $r['status'] === 422 && $r['error']['code'] === 'validation', "invalid post key ($label): 422 validation");
    check(!isset($r['plan']), "invalid post key ($label): nothing planned");
}

foreach (['like', '', 'INTERESTED_X', 'follow'] as $sig) {
    $in = ['post_key' => $KEY, 'signal' => $sig, 'active' => '1'];
    $r = vayuma_cm_post_signal_decide(true, true, '42', true, $in);
    check($r['status'] === 422 && $r['error']['code'] === 'validation', "invalid signal '$sig': 422");
}
$r = vayuma_cm_post_signal_decide(true, true, '42', true, ['post_key' => $KEY, 'signal' => ['interested'], 'active' => '1']);
check($r['status'] === 422, 'array signal rejected');

$r = vayuma_cm_post_signal_decide(true, true, '42', true, ['post_key' => $KEY, 'signal' => 'interested']);
check($r['status'] === 422 && str_contains($r['error']['message'], 'active'), 'missing active flag: 422 (no implicit removal)');
$r = vayuma_cm_post_signal_decide(true, true, '42', true, ['post_key' => $KEY, 'signal' => 'interested', 'active' => 'yes']);
check($r['status'] === 422, 'active=yes rejected');
$r = vayuma_cm_post_signal_decide(true, true, '42', true, []);
check($r['status'] === 422, 'no fields at all: 422');

// --- Missing table: explicit unavailable, never a fake success ---------------
$r = vayuma_cm_post_signal_decide(true, true, '42', false, $good);
check($r['ok'] === false && $r['status'] === 503 && $r['error']['code'] === 'feature_unavailable', 'missing table: 503 feature_unavailable');
check(str_contains($r['error']['message'], 'Nothing was saved'), 'missing table: message says nothing was saved');
check(!isset($r['data']) && !isset($r['plan']), 'missing table: no success data and no SQL planned');

// --- Success, duplicates, removal, reversal -----------------------------------
$r1 = vayuma_cm_post_signal_decide(true, true, '42', true, $good);
check($r1['ok'] === true && $r1['status'] === 200, 'interested active=1: 200 ok');
check($r1['data'] === ['post_key' => $KEY, 'signal' => 'interested', 'active' => true], 'success data echoes the normalised request');
check(str_starts_with($r1['plan']['sql'], 'INSERT IGNORE INTO community_post_signals'), 'active=1 plans an idempotent INSERT IGNORE');

$r2 = vayuma_cm_post_signal_decide(true, true, '42', true, $good);
check($r2 === $r1, 'duplicate active=1 submission: identical decision (idempotent contract)');

$off = ['post_key' => strtoupper($KEY), 'signal' => 'more_like_this', 'active' => 0];
$r3 = vayuma_cm_post_signal_decide(true, true, '42', true, $off);
check($r3['ok'] && $r3['data']['active'] === false && $r3['data']['post_key'] === $KEY, 'removal: uppercase key normalised, active=false');
check(str_starts_with($r3['plan']['sql'], 'DELETE FROM community_post_signals WHERE profile_id = CAST(? AS UNSIGNED)'), 'active=0 plans a profile-scoped DELETE');
check(!str_contains($r3['plan']['sql'], 'INSERT'), 'removal never inserts');

$rOn = vayuma_cm_post_signal_decide(true, true, '42', true, ['post_key' => $KEY, 'signal' => 'interested', 'active' => true]);
$rOff = vayuma_cm_post_signal_decide(true, true, '42', true, ['post_key' => $KEY, 'signal' => 'interested', 'active' => false]);
check($rOn['plan']['sql'] !== $rOff['plan']['sql'], 'reversal: on and off plan different statements');

// --- Error envelope structure ---------------------------------------------------
$cases = [
    vayuma_cm_post_signal_decide(false, false, null, false, $good),
    vayuma_cm_post_signal_decide(true, false, '42', true, $good),
    vayuma_cm_post_signal_decide(true, true, null, true, $good),
    vayuma_cm_post_signal_decide(true, true, '42', true, []),
    vayuma_cm_post_signal_decide(true, true, '42', false, $good),
];
$shapeOk = true;
foreach ($cases as $c) {
    $shapeOk = $shapeOk && $c['ok'] === false && isset($c['status'], $c['error']['code'], $c['error']['message'])
        && in_array($c['error']['code'], $errorCodes, true) && is_string($c['error']['message']) && $c['error']['message'] !== '';
}
check($shapeOk, 'error envelope: ok=false, status, error{code,message} with known codes');

// --- Execution against a fake connection ---------------------------------------
$stmt = new FakeStmt(true);
$conn = new FakeConn($stmt);
$plan = $r1['plan'];
check(vayuma_cm_post_signal_execute($conn, '42', $plan) === true, 'execute: accepted statement reports success');
check($conn->prepared === [$plan['sql']], 'execute: prepares exactly the planned SQL');
check($stmt->binds === ['sss', '42', $KEY, 'interested'], 'execute: binds profile id (as string), key and signal in order');
check($stmt->executes === 1 && $stmt->closes === 1, 'execute: statement executed and closed once');

check(vayuma_cm_post_signal_execute(new FakeConn(false), '42', $plan) === false, 'execute: prepare failure is reported as not saved');
check(vayuma_cm_post_signal_execute(new FakeConn(new FakeStmt(false)), '42', $plan) === false, 'execute: failed statement is reported as not saved');

$dupConn = new FakeConn(new FakeStmt(true));
check(vayuma_cm_post_signal_execute($dupConn, '42', $plan) && vayuma_cm_post_signal_execute($dupConn, '42', $plan), 'duplicate insert: both calls succeed (INSERT IGNORE)');

$offPlan = $r3['plan'];
$delStmt = new FakeStmt(true);
vayuma_cm_post_signal_execute(new FakeConn($delStmt), '7', $offPlan);
check($delStmt->binds === ['sss', '7', $KEY, 'more_like_this'], 'removal binds the removing profile only');

// --- Migration contract (static schema check; the migration is not executed) --
$mig = __DIR__ . '/../database/migrations/2026_12_29_community_post_signals.sql';
check(is_file($mig), 'migration file has the 2026_12_29 date prefix');
check(!is_file(__DIR__ . '/../database/migrations/2027_01_02_community_post_signals.sql'), 'old 2027_01_02 filename no longer exists');
$sql = is_file($mig) ? (string)file_get_contents($mig) : '';
check(str_contains($sql, 'profile_id BIGINT UNSIGNED NOT NULL') && !str_contains($sql, 'profile_id INT'), 'migration profile_id is BIGINT UNSIGNED (matches applied TiDB schema)');
check(str_contains($sql, 'CREATE TABLE IF NOT EXISTS community_post_signals')
    && str_contains($sql, 'UNIQUE KEY uq_post_signal (profile_id, post_key, signal)'), 'migration defines the table and the unique key the endpoint relies on');

// =============================================================================
// BIGINT UNSIGNED profile id handling (regression)
// Purpose: prove the identifier is never narrowed, cast to int/float or corrupted.
// =============================================================================

// --- Identifier validation: accepted --------------------------------------------
$ok = [
    'normal id' => ['42', '42'],
    'int from mysqlnd (exact)' => [42, '42'],
    'above 2^31' => ['2147483648', '2147483648'],
    'above 2^31 + large' => ['3000000000', '3000000000'],
    'above PHP_INT_MAX' => ['9223372036854775808', '9223372036854775808'],
    '19 digits' => ['9999999999999999999', '9999999999999999999'],
    'unsigned max' => ['18446744073709551615', '18446744073709551615'],
    'unsigned max - 1' => ['18446744073709551614', '18446744073709551614'],
    'PHP_INT_MAX as int' => [PHP_INT_MAX, (string)PHP_INT_MAX],
];
foreach ($ok as $label => [$raw, $expect]) {
    $got = vayuma_cm_profile_id_string($raw);
    check($got === $expect, "valid profile id ($label) preserved exactly", var_export($got, true));
}

// --- Identifier validation: rejected --------------------------------------------
$bad = [
    'zero' => '0', 'negative string' => '-1', 'negative int' => -5, 'zero int' => 0,
    'plus sign' => '+5', 'leading zero' => '01', 'decimal' => '1.5', 'exponent' => '1e3',
    'leading space' => ' 42', 'trailing space' => '42 ', 'letters' => 'abc', 'empty' => '',
    'above unsigned max' => '18446744073709551616', 'twenty digits above max' => '99999999999999999999',
    'twenty-one digits' => '184467440737095516150', 'float' => 42.0, 'float fraction' => 1.5,
    'bool true' => true, 'array' => ['42'], 'null' => null, 'hex' => '0x2A',
];
foreach ($bad as $label => $raw) {
    check(vayuma_cm_profile_id_string($raw) === null, "invalid profile id rejected ($label)");
}

// --- Why a float or int cast is unsafe (documents the failure mode the tests guard against)
check((string)(float)'18446744073709551615' !== '18446744073709551615',
    'float conversion corrupts the unsigned max id (so floats are forbidden)');
check((string)(float)'9007199254740993' !== '9007199254740993', 'float conversion corrupts ids above 2^53');

// --- Decision: invalid profile id is a data fault, never a save -----------------
$r = vayuma_cm_post_signal_decide(true, true, '0', true, $good);
check($r['ok'] === false && $r['status'] === 500 && $r['error']['code'] === 'profile_invalid', 'invalid stored profile id: 500 profile_invalid');
check(!isset($r['plan']), 'invalid stored profile id: nothing planned');
$r = vayuma_cm_post_signal_decide(true, true, '18446744073709551616', true, $good);
check($r['error']['code'] === 'profile_invalid', 'profile id above unsigned max: profile_invalid');
$r = vayuma_cm_post_signal_decide(true, true, null, true, $good);
check($r['status'] === 403 && $r['error']['code'] === 'handle_required', 'no profile row (null): handle_required');
$r = vayuma_cm_post_signal_decide(true, true, '', true, $good);
check($r['error']['code'] === 'handle_required', 'empty profile id: handle_required');

// --- Existing protections preserved with a large profile id ---------------------
$BIG = '18446744073709551615';
$r = vayuma_cm_post_signal_decide(false, true, $BIG, true, $good);
check($r['status'] === 401 && $r['error']['code'] === 'auth_required', 'large id, signed out: still 401 auth_required');
$r = vayuma_cm_post_signal_decide(true, false, $BIG, true, $good);
check($r['status'] === 403 && $r['error']['code'] === 'csrf_invalid', 'large id, bad CSRF: still 403 csrf_invalid');
check(!isset($r['plan']), 'large id, bad CSRF: nothing planned');
$r = vayuma_cm_post_signal_decide(true, true, $BIG, false, $good);
check($r['status'] === 503 && $r['error']['code'] === 'feature_unavailable', 'large id, table missing: 503 (nothing saved)');

// --- Interested and More Like This with a large id -----------------------------
$rI = vayuma_cm_post_signal_decide(true, true, $BIG, true, ['post_key' => $KEY, 'signal' => 'interested', 'active' => 1]);
check($rI['ok'] && $rI['plan']['profile_id'] === $BIG, 'interested insert plans the exact large id string');
check(str_starts_with($rI['plan']['sql'], 'INSERT IGNORE INTO community_post_signals (profile_id, post_key, signal) VALUES (CAST(? AS UNSIGNED),?,?)'),
    'interested insert: INSERT IGNORE with CAST(? AS UNSIGNED) for profile_id');

$rM = vayuma_cm_post_signal_decide(true, true, '2147483648', true, ['post_key' => $KEY, 'signal' => 'more_like_this', 'active' => 1]);
check($rM['ok'] && $rM['plan']['profile_id'] === '2147483648', 'more_like_this insert plans the exact id above 2^31');

$iStmt = new FakeStmt(true);
check(vayuma_cm_post_signal_execute(new FakeConn($iStmt), $BIG, $rI['plan']) === true, 'interested insert executes with the large id');
check($iStmt->binds === ['sss', $BIG, $KEY, 'interested'], 'interested insert binds the large id unchanged, as a string');
check(is_string($iStmt->binds[1]), 'interested insert: profile id bound as a string, not an int');

$mStmt = new FakeStmt(true);
check(vayuma_cm_post_signal_execute(new FakeConn($mStmt), '2147483648', $rM['plan']) === true, 'more_like_this insert executes with id above 2^31');
check($mStmt->binds === ['sss', '2147483648', $KEY, 'more_like_this'], 'more_like_this insert binds id above 2^31 exactly');

// --- Duplicate handling -------------------------------------------------------------
$dupStmt = new FakeStmt(true);
$dupConn2 = new FakeConn($dupStmt);
$a = vayuma_cm_post_signal_execute($dupConn2, $BIG, $rI['plan']);
$b = vayuma_cm_post_signal_execute($dupConn2, $BIG, $rI['plan']);
check($a && $b, 'duplicate interested insert with large id: both accepted (INSERT IGNORE)');
check(count(array_unique($dupConn2->prepared)) === 1 && str_starts_with($dupConn2->prepared[0], 'INSERT IGNORE'), 'duplicate insert reuses the same idempotent statement');

// --- Profile-scoped deletion --------------------------------------------------------
$rD = vayuma_cm_post_signal_decide(true, true, '18446744073709551614', true, ['post_key' => $KEY, 'signal' => 'interested', 'active' => 0]);
check($rD['ok'] && str_starts_with($rD['plan']['sql'], 'DELETE FROM community_post_signals WHERE profile_id = CAST(? AS UNSIGNED) AND post_key = ? AND signal = ?'),
    'removal: DELETE scoped to profile_id with integer-exact CAST');
$dStmt = new FakeStmt(true);
vayuma_cm_post_signal_execute(new FakeConn($dStmt), '18446744073709551614', $rD['plan']);
check($dStmt->binds === ['sss', '18446744073709551614', $KEY, 'interested'], 'removal binds only the requesting profile id, as a string');
check($dStmt->executes === 1, 'removal executes exactly once');
$otherStmt = new FakeStmt(true);
vayuma_cm_post_signal_execute(new FakeConn($otherStmt), '8', $rD['plan']);
check($otherStmt->binds[1] === '8' && $otherStmt->binds[1] !== '18446744073709551614', 'removal for another profile does not reuse the first id');

// --- Execution refuses an unvalidated id --------------------------------------------
$guard = new FakeConn(new FakeStmt(true));
check(vayuma_cm_post_signal_execute($guard, '0', $rI['plan']) === false, 'execute refuses id "0" without preparing');
check($guard->prepared === [], 'execute refuses invalid id: no statement prepared');
check(vayuma_cm_post_signal_execute($guard, '1.5', $rI['plan']) === false, 'execute refuses decimal id');
check($guard->prepared === [], 'execute refuses decimal id: no statement prepared');

// --- Static guards on the signal path -----------------------------------------------
$files = [
    'rules' => __DIR__ . '/../lib/community/post_signal_rules.php',
    'endpoint' => __DIR__ . '/../api/community/post_signal.php',
];
$src = [];
foreach ($files as $k => $f) { $src[$k] = (string)file_get_contents($f); }
$all = implode("\n", $src);
check(!str_contains($all, "'iss'") && !str_contains($all, "'isi'"), 'static: no 32-bit int bind type ("i") in the signal path');
check(preg_match("/bind_param\\('[^']*i[^']*',\\s*\\\$profileId/", $all) !== 1, 'static: profile id is never bound with an "i" type');
check(!preg_match('/intval\s*\(|\(int\)\s*\$profile|\(int\)\s*\$profileId|\(float\)\s*\$profile|floatval\s*\(/', $all), 'static: no intval, (int) or float cast on the profile id');
check(str_contains($src['endpoint'], "['plan']['profile_id']"), 'endpoint passes the validated string id from the plan');
check(!preg_match('/\(int\)\s*\$profile/', $src['endpoint']), 'endpoint does not cast the profile row id to int');

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
