<?php
/**
 * VAYUMA — Staff Access account admin + official Kenyan location catalogue
 * (CLI only).
 *
 *   php tests/staff_accounts_tests.php            # pure tests (no DB, no network)
 *   php tests/staff_accounts_tests.php --with-db  # adds read-only schema checks
 *
 * Part A: deactivation hash lock (the reversible prefix, and that sign-in and
 *         session fingerprints break while locked), test-account hints, roles.
 * Part B: admin passphrase state (missing, same as staff key, ok), unlock
 *         scoping and the idle TTL.
 * Part C: static guards — CSRF on every POST, audit on every action, self and
 *         site-admin protection, delete only for test accounts with typed
 *         confirmation, inline login/reset handling, idempotent migration.
 * Part D: location catalogue data (47 / 290 / 1,450, unique under the DB key,
 *         normalisation parity with the generator and the migration) and
 *         self-seed wiring.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }

$withDb = in_array('--with-db', $argv, true);
$appRoot = dirname(__DIR__);
require_once $appRoot . '/includes/account_admin.php';
require_once $appRoot . '/lib/admin_units_seed.php';
$src = static fn(string $f): string => (string)file_get_contents($appRoot . '/' . $f);

$pass = 0; $fail = 0;
function check(string $name, bool $ok): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $name\n"; }
    else { $fail++; echo "  FAIL  $name\n"; }
}

echo "== Part A: deactivation lock ==\n";
$hash = password_hash('Passw0rd!', PASSWORD_DEFAULT);
$locked = vayuma_account_lock_hash($hash);
check('locked hash carries the prefix', str_starts_with($locked, VAYUMA_ACCOUNT_DISABLED_PREFIX));
check('locking twice is a no-op', vayuma_account_lock_hash($locked) === $locked);
check('locked hash is detected', vayuma_account_is_deactivated($locked) && !vayuma_account_is_deactivated($hash));
check('password_verify fails while locked', !password_verify('Passw0rd!', $locked));
check('unlock restores the exact original hash', vayuma_account_unlock_hash($locked) === $hash && password_verify('Passw0rd!', vayuma_account_unlock_hash($locked)));
check('unlocking an active hash is a no-op', vayuma_account_unlock_hash($hash) === $hash);
$fp = static fn(string $h): string => hash('sha256', 'vayuma-session-password-v1:' . $h);
check('session fingerprint changes when locked (open sessions end)', $fp($locked) !== $fp($hash));
check('locked bcrypt hash fits users.password VARCHAR(255)', strlen($locked) <= 255);
check('non-string is not deactivated', !vayuma_account_is_deactivated(null));
check('test hint: test email', vayuma_account_looks_like_test(['email' => 'tf1@test.ke', 'full_name' => 'Jane']));
check('test hint: demo name', vayuma_account_looks_like_test(['email' => 'x@mail.ke', 'full_name' => 'Demo Farmer']));
check('no test hint for a real-looking account', !vayuma_account_looks_like_test(['email' => 'wanjiku@gmail.com', 'full_name' => 'Wanjiku Mwangi']));
check('no false hint for "Testimony"', !vayuma_account_looks_like_test(['email' => '', 'full_name' => 'Testimony Achieng']));
check('19 categories, no admin role', count(vayuma_account_roles()) === 19 && !in_array('admin', vayuma_account_roles(), true));
check('categories match auth/login.php allow-list', (function () use ($src) {
    preg_match('/\$allowed_roles = \[(.*?)\];/s', $src('auth/login.php'), $m);
    preg_match_all('/"([a-z_]+)"/', $m[1] ?? '', $r);
    $a = $r[1]; $b = vayuma_account_roles(); sort($a); sort($b);
    return $a === $b;
})());
check('role label for empty role', vayuma_account_role_label('', false) === 'No category yet' && vayuma_account_role_label(' farmer ') === 'Farmer');

echo "\n== Part B: admin passphrase ==\n";
putenv('VAYUMA_STAFF_ONBOARD_KEY=staff-key'); putenv('VAYUMA_STAFF_ADMIN_KEY');
check('missing admin key', vayuma_staff_admin_key_state() === 'missing' && vayuma_staff_admin_fingerprint() === '');
putenv('VAYUMA_STAFF_ADMIN_KEY=staff-key');
check('admin key equal to staff key is refused', vayuma_staff_admin_key_state() === 'same' && vayuma_staff_admin_fingerprint() === '');
putenv('VAYUMA_STAFF_ADMIN_KEY=admin-key');
check('distinct admin key accepted', vayuma_staff_admin_key_state() === 'ok' && strlen(vayuma_staff_admin_fingerprint()) === 64);
$_SESSION = ['onboarding_unlocked_user_id' => 7, 'onboarding_key_fingerprint' => hash('sha256', 'staff-key')];
check('staff unlock recognised for its own account', vayuma_staff_unlocked(7) && !vayuma_staff_unlocked(8));
check('admin not active without admin unlock', !vayuma_staff_admin_active(7));
$_SESSION += ['staff_admin_user_id' => 7, 'staff_admin_fingerprint' => vayuma_staff_admin_fingerprint(), 'staff_admin_seen_at' => time()];
check('admin active after unlock', vayuma_staff_admin_active(7));
check('admin unlock is bound to the account', !vayuma_staff_admin_active(8));
$_SESSION['staff_admin_seen_at'] = time() - VAYUMA_STAFF_ADMIN_TTL - 5;
check('admin unlock expires after idle TTL and is cleared', !vayuma_staff_admin_active(7) && !isset($_SESSION['staff_admin_user_id']));
$_SESSION['staff_admin_user_id'] = 7; $_SESSION['staff_admin_fingerprint'] = vayuma_staff_admin_fingerprint(); $_SESSION['staff_admin_seen_at'] = time();
putenv('VAYUMA_STAFF_ADMIN_KEY=rotated-key');
check('rotating the admin key ends admin sessions', !vayuma_staff_admin_active(7));
putenv('VAYUMA_STAFF_ADMIN_KEY=admin-key');
$_SESSION['staff_admin_user_id'] = 7; $_SESSION['staff_admin_fingerprint'] = vayuma_staff_admin_fingerprint(); $_SESSION['staff_admin_seen_at'] = time();
unset($_SESSION['onboarding_unlocked_user_id']);
check('admin needs the staff unlock too', !vayuma_staff_admin_active(7));
$_SESSION = [];

echo "\n== Part C: static guards ==\n";
$page = $src('staff_accounts.php');
$noComments = (string)preg_replace('#/\*.*?\*/#s', '', $page);
check('page requires sign-in', str_contains($page, "header('Location: login.php')"));
check('page requires staff unlock', str_contains($page, 'if (!vayuma_staff_unlocked($staffId))'));
check('every POST is CSRF-checked first', (bool)preg_match('/REQUEST_METHOD.*?=== \'POST\'\) \{\s*+\$action = .*?\s*+if \(!vayuma_csrf_valid\(\)\)/s', $page));
check('every form posts a CSRF field', substr_count($page, '<form method="post"') === substr_count($page, '<form method="post"') && substr_count($page, 'method="post"') <= substr_count($page, 'vayuma_csrf_field()'));
check('mutating actions require admin unlock', str_contains($page, "if (!\$isAdmin) throw new DomainException"));
check('mutating actions require the audit schema', str_contains($page, "if (!\$schemaReady) throw new DomainException"));
foreach (['edit_details', 'set_role', 'deactivate', 'set_test', 'save_note', 'delete_account'] as $a) {
    check("audit written for $a", (bool)preg_match('/vayuma_account_audit\(\$conn, \$staffId, \$targetId, (\'' . $a . '\'|\$action)/', $page));
}
check('admin unlock is audited', str_contains($page, "'admin_unlock', 'Admin tools unlocked'"));
check('actions run in a transaction with rollback', str_contains($page, '$conn->begin_transaction()') && str_contains($page, '$conn->rollback()'));
check('self-protection for role/deactivate/delete/test', str_contains($page, "if (\$isSelf && in_array(\$action, ['set_role', 'deactivate', 'delete_account', 'set_test'], true))"));
check('site admins protected from deactivate/delete', str_contains($page, "in_array(\$action, ['deactivate', 'delete_account'], true) && vayuma_account_is_site_admin(\$targetId)"));
check('delete only for test accounts', str_contains($page, "(int)(\$flagRow['is_test'] ?? 0) !== 1"));
check('delete needs typed DELETE', str_contains($page, "!== 'DELETE'"));
check('delete checks blockers', str_contains($page, 'vayuma_account_delete_blockers($conn, $targetId)'));
check('audit precedes the delete', strpos($page, "'delete_account', 'Deleted test account") < strpos($page, 'vayuma_account_delete_user($conn, $targetId'));
check('deactivate uses optimistic hash match', str_contains($page, "UPDATE users SET password=? WHERE id=? AND password=?"));
check('role whitelist enforced', str_contains($page, "!in_array(\$role, \$roles, true)"));
check('phone uniqueness + staff reservation checked', str_contains($page, 'vayuma_onboarding_lock_phone($conn, $phone)') && str_contains($page, 'FROM onboarding_records WHERE phone_identity=? AND (claimed_by_user_id IS NULL OR claimed_by_user_id<>?)'));
check('search is POSTed (not in the address bar)', str_contains($page, 'name="action" value="search"') && !preg_match('/\$_GET\[[\'"]q[\'"]\]/', $page));
check('no raw echo of request data', !preg_match('/<\?=\s*\$_(GET|POST|REQUEST)/', $page));
check('admin passphrase never kept in POST', str_contains($page, "unset(\$_POST['admin_passphrase'])"));
check('unlock regenerates the session id', str_contains($page, 'session_regenerate_id(true)'));
check('no-store + noindex headers', str_contains($page, "Cache-Control: private, no-store") && str_contains($page, 'X-Robots-Tag: noindex'));
check('en/sw strings via $tr', substr_count($noComments, '$tr(') > 80);
$lib = $src('includes/account_admin.php');
check('unlock limiter: 5 per 15 min, own table, fails closed', str_contains($lib, 'staff_admin_unlock_limits') && str_contains($lib, '>= 5') && str_contains($lib, 'INTERVAL 15 MINUTE') && str_contains($lib, "throw new RuntimeException('Admin unlock unavailable')"));
check('constant-time passphrase compare', str_contains($lib, 'hash_equals($expected, $supplied)'));
check('flag upsert uses a column whitelist', str_contains($lib, "\$allowed = ['is_test' => 'i', 'admin_note' => 's', 'deactivated_reason' => 's'];"));
check('delete only skips missing tables, other errors abort', str_contains($lib, 'if (!vayuma_account_missing_table_error($e)) throw $e;'));
check('delete blockers cover money, orders and staff work', str_contains($lib, 'FROM payments WHERE seller_id=?') && str_contains($lib, 'subscription_paybill_payments') && str_contains($lib, 'FROM orders o') && str_contains($lib, 'onboarded_by_user_id=?'));
check('delete unlinks or removes the claimed staff record', str_contains($lib, 'UPDATE onboarding_records SET claimed_by_user_id=NULL') && str_contains($lib, 'DELETE FROM onboarding_records WHERE claimed_by_user_id=?'));
$login = $src('auth/login.php');
check('login: deactivated prefix handled inline (no new include)', str_contains($login, "\$deactivatedPrefix = '" . VAYUMA_ACCOUNT_DISABLED_PREFIX . "';") && !preg_match('/require[^;]*account_admin/', $login));
check('login: deactivation disclosed only with the right password', str_contains($login, "password_verify(\$submittedPassword, \$innerHash) ? 'deactivated' : 'invalid'"));
check('login page shows the deactivated message', str_contains($src('login.php'), '$error === "deactivated"') && substr_count($src('includes/language.php'), "'account_deactivated'=>") === 2);
check('reset link cannot reactivate a locked account', str_contains($src('reset_password.php'), "u.password NOT LIKE \\'" . VAYUMA_ACCOUNT_DISABLED_PREFIX . "%\\'"));
$ob = $src('onboarding.php');
// 2026-12-22 (user: "inside Staff Access I see two Admin links, one is Manage Accounts
// the other is Admin Control Room — reduce these redundancies"): the Account dropdown now
// carries ONE admin destination row, selected by permission, and the workspace nav has had
// four segments since the records tab split. What must stay true is the placement: portal
// and admin destinations belong to the Account menu, never to the section tabs.
check('workspace links to Accounts outside the segment tabs', str_contains($ob, 'class="onboard-accounts-link"')
    && substr_count($ob, 'class="onboard-accounts-link"') === 1
    && preg_match('/<nav class="onboard-segments".*?<\/nav>/s', $ob, $seg)
    && substr_count($seg[0], '<a href=') === 4
    && !str_contains($seg[0], 'staff_accounts.php') && !str_contains($seg[0], 'admin_dashboard.php'));
check('locking staff access also locks admin tools', str_contains($ob, "unset(\$_SESSION['staff_admin_user_id'], \$_SESSION['staff_admin_fingerprint'], \$_SESSION['staff_admin_seen_at']);"));
$mig = (string)preg_replace('/^--.*$/m', '', $src('database/migrations/2026_12_staff_account_admin.sql'));
check('admin migration is idempotent and non-destructive', substr_count($mig, 'CREATE TABLE IF NOT EXISTS') === 3 && !preg_match('/\b(DROP|TRUNCATE)\b|DELETE FROM/i', $mig));
check('audit table has no FK on target (survives deletes)', !preg_match('/FOREIGN KEY \(target_user_id\)/', $mig));
$guide = $src('VAYUMA_MASTER_INSTALL.md');
check('install guide lists both migrations and the Render key', str_contains($guide, '26. `database/migrations/2026_12_kenya_admin_units.sql`') && str_contains($guide, '27. `database/migrations/2026_12_staff_account_admin.sql`') && str_contains($guide, 'VAYUMA_STAFF_ADMIN_KEY='));

echo "\n== Part D: official location catalogue ==\n";
$data = vayuma_admin_units_data();
$subs = 0; $wards = 0; $uniqueSubs = true; $uniqueWards = true; $lengthOk = true; $empty = 0;
foreach ($data as $county => $cons) {
    $seen = [];
    foreach ($cons as $sub => $ws) {
        $subs++;
        $k = vayuma_admin_unit_norm((string)$sub); if (isset($seen[$k])) $uniqueSubs = false; $seen[$k] = 1;
        if (!$ws) $empty++;
        $seenW = [];
        foreach ($ws as $w) {
            $wards++;
            $kw = vayuma_admin_unit_norm($w); if (isset($seenW[$kw])) $uniqueWards = false; $seenW[$kw] = 1;
            if (strlen($w) > 120 || $w !== trim($w) || str_contains($w, '\\')) $lengthOk = false;
        }
    }
}
check('47 counties', count($data) === 47);
check('290 constituencies (sub-county level)', $subs === 290);
check('1,450 wards', $wards === 1450);
check('every constituency has wards', $empty === 0);
check('constituency names unique per county under DB key', $uniqueSubs);
check('ward names unique per constituency under DB key', $uniqueWards);
check('names clean (trimmed, no backslash, <=120)', $lengthOk);
check('current IEBC names (Suba North/South, Kibra)', isset($data['Homa Bay']['Suba North'], $data['Homa Bay']['Suba South'], $data['Nairobi']['Kibra']));
check('Nairobi has 17 constituencies and 85 wards', count($data['Nairobi']) === 17 && array_sum(array_map('count', $data['Nairobi'])) === 85);
check('county names match the phase1 seed keys', (function () use ($src, $data) {
    preg_match_all("/SELECT NULL,'county','([^']+)'/", $src('database/migrations/phase1_location_foundation.sql'), $m);
    $a = array_map('vayuma_admin_unit_county_key', $m[1]); $b = array_map('vayuma_admin_unit_county_key', array_keys($data));
    sort($a); sort($b); return $a === $b;
})());
check('normalisation: lower, trimmed, single spaces', vayuma_admin_unit_norm("  Ziwa la  Ng'ombe ") === "ziwa la ng'ombe");
$seed = $src('database/migrations/2026_12_kenya_admin_units.sql');
$seedExec = (string)preg_replace('/^--.*$/m', '', $seed);
check('seed migration: 47 county guards, 47 constituency + 290 ward statements', substr_count($seedExec, "WHERE NOT EXISTS (SELECT 1 FROM administrative_units WHERE parent_id IS NULL AND unit_type='county'") === 47 && substr_count($seedExec, "'sub_county',v.nm") === 47 && substr_count($seedExec, "'ward',v.nm") === 290);
check('seed migration is non-destructive (INSERT IGNORE / NOT EXISTS only)', !preg_match('/\b(DROP|TRUNCATE|DELETE|UPDATE)\b/i', $seedExec) && !str_contains($seedExec, 'REPLACE INTO'));
check('seed migration uses the same normalisation as PHP', str_contains($seedExec, "'ngecha tigoni' AS nn") && str_contains($seedExec, "'ziwa la ng''ombe' AS nn"));
$api = $src('api/location_options.php');
check('location API self-seeds before answering', strpos($api, 'vayuma_admin_units_ensure($conn);') !== false && strpos($api, 'vayuma_admin_units_ensure($conn);') < strpos($api, "if (\$type === 'county')"));
$seedLib = $src('lib/admin_units_seed.php');
check('self-seed never changes existing rows', !preg_match('/\bUPDATE administrative_units\b|\bDELETE FROM administrative_units\b/', $seedLib) && str_contains($seedLib, 'INSERT IGNORE INTO administrative_units'));
check('self-seed is bulk (chunked multi-row inserts)', str_contains($seedLib, 'array_chunk($rows, $chunk)'));
check('self-seed never throws', str_contains($seedLib, "error_log('VAYUMA location catalogue seed failed: '"));

if ($withDb) {
    echo "\n== DB checks (read-only) ==\n";
    $vayumaDbReadinessProbe = true;
    try { require $appRoot . '/config/db.php'; } catch (Throwable $e) { $conn = null; }
    if (!isset($conn) || !$conn) check('database reachable', false);
    else {
        check('admin tables present', vayuma_account_admin_schema_ready($conn));
        $counts = vayuma_admin_units_counts($conn);
        check('location catalogue complete (47/290/1450)', vayuma_admin_units_complete($counts));
    }
}

echo "\nSummary: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
