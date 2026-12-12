<?php
// 2026-12-12 (user order): recovery must enable wherever Brevo is configured.
// vayuma_recovery_config() is fail-closed on the auto-prepend session guard;
// requiring the guard FIRST — exactly where auto-prepend would — keeps that
// contract on hosts where ops/php-production.ini is not loaded. First-line
// placement matters: the guard closes its own session before this page opens
// one, so the sent-banner / verify-panel session state survives redirects.
require_once __DIR__ . '/includes/auth_session_guard.php';
session_start();
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/password_recovery.php';
require_once __DIR__ . '/includes/otp.php';
require_once __DIR__ . '/includes/farmer_identity.php';
header('Cache-Control: no-store');
$sw = vayuma_lang_is_sw();
$h = static fn($text) => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
$config = vayuma_recovery_config();
$otpConfig = vayuma_otp_config();
$sent = !empty($_SESSION['recovery_request_sent']); unset($_SESSION['recovery_request_sent']);
$otpSent = !empty($_SESSION['otp_request_sent']); unset($_SESSION['otp_request_sent']);
// otp_pending_email stays in the session: verify_otp.php consumes it after the
// member enters the code (clearing it here broke the OTP verification screen).
$otpEmail = (string)($_SESSION['otp_pending_email'] ?? '');
$showVerify = (string)($_SESSION['recovery_show_verify'] ?? ''); unset($_SESSION['recovery_show_verify']);
$verifyFailed = !empty($_SESSION['recovery_verify_failed']); unset($_SESSION['recovery_verify_failed']);
if ($otpEmail === '') unset($_SESSION['otp_purpose']);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($config !== null || $otpConfig !== null)) {
    $started = microtime(true);
    if (!vayuma_csrf_valid()) { http_response_code(403); $formError = $sw ? 'Muda wa kikao umekwisha. Pakia upya na ujaribu tena.' : 'Your session expired. Refresh and try again.'; }
    else {
        $raw = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
        $email = strtolower($raw);
        // 2026-12-12 (user spec): the lookup accepts a registered email or a
        // phone number in 07XX / +254 / 254 / bare-9 forms (see phone branch).
        $isPhoneLookup = $raw !== '' && !str_contains($raw, '@') && (bool)preg_match('/^\+?\d[\d .\-]{5,18}$/', $raw);
        $phoneOnly = false; $phoneResolved = false; $verifiedAttach = false;
        // Explicit form choice wins; without one, the classic recovery link is
        // the default whenever the link flow is configured (the pinned recovery
        // contract), with OTP as the explicit alternative.
        $method = is_string($_POST['method'] ?? null) ? (string)$_POST['method'] : ($config !== null ? 'link' : 'otp');
        // Same public result for unknown, deactivated, unavailable, throttled
        // and known accounts. Never reveal which one applied.
        try {
            $vayumaDbReadinessProbe = true; require __DIR__ . '/config/db.php';
            if (!isset($conn) || !$conn) throw new RuntimeException('Database unavailable');
            $ip = vayuma_recovery_client_ip();
            if ($isPhoneLookup && empty($_POST['verify'])) {
                $variants = []; $digits = preg_replace('/\D+/', '', $raw);
                if ($digits !== '') {
                    $variants[] = $digits;
                    if (str_starts_with($digits, '254') && strlen($digits) > 3) $variants[] = '0' . substr($digits, 3);
                    if (str_starts_with($digits, '0')) $variants[] = '254' . substr($digits, 1);
                    if (strlen($digits) === 9) $variants[] = '0' . $digits;
                }
                foreach (array_values(array_unique($variants)) as $v) {
                    $stmt = $conn->prepare('SELECT id,email,email_identity,password FROM users WHERE phone_identity=? OR phone=? LIMIT 2');
                    if (!$stmt) throw new RuntimeException('Lookup unavailable');
                    $stmt->bind_param('ss', $v, $v); if (!$stmt->execute()) throw new RuntimeException('Lookup unavailable');
                    $result = $stmt->get_result(); if (!$result) throw new RuntimeException('Lookup unavailable');
                    $user = $result->fetch_assoc(); $duplicate = $result->fetch_assoc(); $stmt->close();
                    if ($user && !$duplicate && (int)$user['id'] > 0) { $phoneResolved = true; break; }
                    $user = null; $duplicate = null;
                }
                if ($phoneResolved) {
                    $accountEmail = strtolower(trim((string)($user['email'] ?? '')));
                    if ($accountEmail === '') {
                        // Phone-only account: verify identity and add a recovery email.
                        $phoneOnly = true;
                        $_SESSION['recovery_show_verify'] = $digits;
                    } else {
                        $email = $accountEmail;
                    }
                }
            } elseif (!empty($_POST['verify'])) {
                // 2026-12-12 (user spec): phone-only accounts verify the National ID
                // recorded at intake, attach a recovery email, then get the link.
                $verifyEmail = is_string($_POST['verify_email'] ?? null) ? strtolower(trim($_POST['verify_email'])) : '';
                $verifyId = is_string($_POST['national_id'] ?? null) ? vayuma_farmer_id_normalize(trim($_POST['national_id'])) : '';
                $verifyPhone = preg_replace('/\D+/', '', (string)($_POST['phone'] ?? ''));
                $attached = false;
                if ($verifyEmail !== '' && strlen($verifyEmail) <= 190 && filter_var($verifyEmail, FILTER_VALIDATE_EMAIL) && $verifyId !== '' && vayuma_farmer_id_valid($verifyId) && $verifyPhone !== '') {
                    $variants = [$verifyPhone];
                    if (str_starts_with($verifyPhone, '254') && strlen($verifyPhone) > 3) $variants[] = '0' . substr($verifyPhone, 3);
                    if (str_starts_with($verifyPhone, '0')) $variants[] = '254' . substr($verifyPhone, 1);
                    if (strlen($verifyPhone) === 9) $variants[] = '0' . $verifyPhone;
                    $variants = array_values(array_unique($variants));
                    foreach ($variants as $v) {
                        $stmt = $conn->prepare('SELECT id,email,email_identity,password FROM users WHERE phone_identity=? OR phone=? LIMIT 2');
                        if (!$stmt) throw new RuntimeException('Lookup unavailable');
                        $stmt->bind_param('ss', $v, $v); if (!$stmt->execute()) throw new RuntimeException('Lookup unavailable');
                        $result = $stmt->get_result(); if (!$result) throw new RuntimeException('Lookup unavailable');
                        $user = $result->fetch_assoc(); $duplicate = $result->fetch_assoc(); $stmt->close();
                        if ($user && !$duplicate && (int)$user['id'] > 0) break;
                        $user = null; $duplicate = null;
                    }
                    if ($user && strtolower(trim((string)($user['email'] ?? ''))) === '') {
                        $storedId = ''; $record = null;
                        foreach ($variants as $v) {
                            $stmt = $conn->prepare('SELECT farmer_id, farmer_id_ciphertext FROM onboarding_records WHERE phone_identity=? LIMIT 1');
                            if (!$stmt) throw new RuntimeException('Lookup unavailable');
                            $stmt->bind_param('s', $v); if (!$stmt->execute()) throw new RuntimeException('Lookup unavailable');
                            $record = $stmt->get_result()->fetch_assoc(); $stmt->close();
                            if ($record) break;
                        }
                        $storedId = trim((string)($record['farmer_id'] ?? ''));
                        if ($storedId === '' && $record && !empty($record['farmer_id_ciphertext']) && vayuma_onboarding_id_key_configured()) {
                            try { $storedId = vayuma_farmer_id_decrypt($record['farmer_id_ciphertext']); } catch (Throwable $legacyIdError) { $storedId = ''; }
                        }
                        if ($storedId !== '' && hash_equals($storedId, $verifyId)) {
                            $stmt = $conn->prepare('SELECT id FROM users WHERE email_identity=? LIMIT 2');
                            if (!$stmt) throw new RuntimeException('Lookup unavailable');
                            $stmt->bind_param('s', $verifyEmail); if (!$stmt->execute()) throw new RuntimeException('Lookup unavailable');
                            $taken = $stmt->get_result()->fetch_assoc(); $stmt->close();
                            if (!$taken) {
                                $uid = (int)$user['id'];
                                $stmt = $conn->prepare("UPDATE users SET email=?, email_identity=? WHERE id=? AND (email IS NULL OR email='')");
                                if (!$stmt) throw new RuntimeException('Lookup unavailable');
                                $stmt->bind_param('ssi', $verifyEmail, $verifyEmail, $uid);
                                if ($stmt->execute() && $stmt->affected_rows === 1) {
                                    $attached = true;
                                    $user['email'] = $verifyEmail; $user['email_identity'] = $verifyEmail;
                                    $email = $verifyEmail; $duplicate = null;
                                }
                                $stmt->close();
                            }
                        }
                    }
                }
                if (!$attached) {
                    // Generic outcome: the form re-opens without saying what failed.
                    $_SESSION['recovery_show_verify'] = (string)($_POST['phone'] ?? '');
                    $_SESSION['recovery_verify_failed'] = true;
                }
                $verifiedAttach = $attached;
            }
            if (!$phoneOnly && ($phoneResolved || $verifiedAttach || (strlen($email) <= 190 && filter_var($email, FILTER_VALIDATE_EMAIL)))) {
                if (!$phoneResolved && !$verifiedAttach) {
                $stmt = $conn->prepare('SELECT id,email,password FROM users WHERE email_identity=? LIMIT 2');
                if (!$stmt) throw new RuntimeException('Lookup unavailable');
                $stmt->bind_param('s', $email); if (!$stmt->execute()) throw new RuntimeException('Lookup unavailable');
                $result = $stmt->get_result(); if (!$result) throw new RuntimeException('Lookup unavailable');
                $user=$result->fetch_assoc(); $duplicate=$result->fetch_assoc(); $stmt->close();
                }
                $eligible = $user && !$duplicate && (int)$user['id'] > 0 && is_string($user['email'] ?? null) && strtolower(trim($user['email'])) === $email;
                // Deactivated accounts get no reset. Reset must never reactivate them.
                if ($eligible && vayuma_recovery_account_deactivated($conn, (int)$user['id'], $user['password'] ?? null)) $eligible = false;
                if ($eligible) {
                    if ($method === 'otp' && $otpConfig !== null) {
                        $code = vayuma_otp_create($conn, $email, 'password_reset', $otpConfig);
                        if ($code !== null) {
                            if (!vayuma_otp_send($otpConfig, $email, $code, 'password_reset')) {
                                error_log('VAYUMA OTP email unavailable.');
                                // Code that was never delivered must not stay usable.
                                $stmt=$conn->prepare('UPDATE otp_codes SET used_at=UTC_TIMESTAMP() WHERE email_hash=? AND purpose=? AND used_at IS NULL');
                                if ($stmt) { $emailHash = vayuma_otp_email_hash($email, $otpConfig['key']); $stmt->bind_param('ss', $emailHash, 'password_reset'); $stmt->execute(); $stmt->close(); }
                            } else {
                                $_SESSION['otp_request_sent'] = true;
                                $_SESSION['otp_pending_email'] = $email;
                                $_SESSION['otp_purpose'] = 'password_reset';
                            }
                        }
                    } elseif ($config !== null) {
                        if (!vayuma_recovery_limit($conn, 'ip', $ip, $config['key'], 60) || !vayuma_recovery_limit($conn, 'email', $email, $config['key'], 3)) {
                            // Throttled: fall through to generic success message.
                        } else {
                            $token=bin2hex(random_bytes(32)); $hash=hash('sha256',$token); $id=(int)$user['id'];
                            $ipValue = substr($ip, 0, 45);
                            if (!$conn->begin_transaction()) throw new RuntimeException('Token storage unavailable');
                            try {
                                // One live link per account: older unused links stop working.
                                $stmt=$conn->prepare('UPDATE password_reset_tokens SET used_at=UTC_TIMESTAMP() WHERE user_id=? AND used_at IS NULL');
                                if (!$stmt) throw new RuntimeException('Token storage unavailable');
                                $stmt->bind_param('i',$id); if (!$stmt->execute()) throw new RuntimeException('Token storage unavailable'); $stmt->close();
                                $stmt=$conn->prepare('INSERT INTO password_reset_tokens (user_id,email_snapshot,token_hash,expires_at,request_ip) VALUES (?,?,?,DATE_ADD(UTC_TIMESTAMP(), INTERVAL ' . vayuma_reset_ttl_minutes() . ' MINUTE),?)');
                                if (!$stmt) throw new RuntimeException('Token storage unavailable');
                                $stmt->bind_param('isss',$id,$email,$hash,$ipValue); if (!$stmt->execute()) throw new RuntimeException('Token storage unavailable'); $stmt->close();
                                if (!$conn->commit()) throw new RuntimeException('Token storage unavailable');
                            } catch (Throwable $e) { try { $conn->rollback(); } catch (Throwable $ignored) {} throw $e; }
                            if (!vayuma_recovery_send($config,$email,$token)) {
                                error_log('VAYUMA recovery email unavailable.');
                                // A link that was never delivered must not stay usable.
                                $stmt=$conn->prepare('UPDATE password_reset_tokens SET used_at=UTC_TIMESTAMP() WHERE user_id=? AND token_hash=? AND used_at IS NULL');
                                if ($stmt) { $stmt->bind_param('is',$id,$hash); $stmt->execute(); $stmt->close(); }
                            }
                            unset($token, $hash);
                            $_SESSION['recovery_request_sent'] = true;
                        }
                    }
                }
            }
            // Bound stale storage without retaining plain addresses.
            if (random_int(1,100) === 1) {
                $conn->query('DELETE FROM password_reset_limits WHERE window_started_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 DAY) LIMIT 200');
                $conn->query('DELETE FROM password_reset_tokens WHERE expires_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 DAY) LIMIT 200');
                $conn->query('DELETE FROM otp_codes WHERE expires_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 DAY) LIMIT 200');
            }
        } catch (Throwable $ignored) { error_log('VAYUMA password recovery request unavailable.'); }
        $remaining = 4.0 - (microtime(true) - $started); if ($remaining > 0) usleep((int)($remaining * 1000000));
        header('Location: forgot_password.php'); exit;
    }
}

?>
<!doctype html>
<html lang="<?= $h($current_language) ?>">
<head>
    <?php require __DIR__ . '/includes/pwa.php'; ?>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <title><?= $h($sw ? 'Rejesha nenosiri | VAYUMA' : 'Recover password | VAYUMA') ?></title>
    <link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
    <link rel="stylesheet" href="frontend/css/components.css">
    <link rel="stylesheet" href="frontend/css/components_addition.css?v=20261130-balance">
    <link rel="stylesheet" href="frontend/css/layout.css">
    <link rel="stylesheet" href="frontend/css/pages.css">
    <link rel="stylesheet" href="assets/css/style.css?v=login-2">
</head>
<body class="login-body">
<?php vayuma_language_selector(); ?>
<main class="login-page">
    <div class="login-card">
        <section class="login-brand" aria-label="VAYUMA TRIX AGRITECH INNOVATIONS KENYA">
            <a class="auth-brand-link" href="welcome.php" aria-label="VAYUMA TRIX home"><img src="assets/images/brand/shield-source.png" alt="VAYUMA TRIX" class="login-brand-logo"></a>
            <p class="login-brand-kicker">VAYUMA TRIX AGRITECH INNOVATIONS KENYA</p>
            <h2><?= $h($sw ? 'Ufikiaji salama wa akaunti yako' : 'Secure access to your account') ?></h2>
            <p class="login-brand-copy"><?= $h($sw ? 'Tunalinda akaunti yako wakati wa kurejesha ufikiaji.' : 'Protecting your account while restoring access.') ?></p>
        </section>
        <section class="login-content">
            <div class="login-header">
                <div class="login-badge"><?= $h($sw ? 'MSAADA WA AKAUNTI' : 'ACCOUNT HELP') ?></div>
                <h1><?= $h($sw ? 'Umesahau nenosiri?' : 'Forgot your password?') ?></h1>
                <p><?= $h($sw ? 'Tuma ombi la kiungo cha kurejesha nenosiri.' : 'Request a link to choose a new password.') ?></p>
            </div>
            <?php if ($config === null && $otpConfig === null): ?>
                <div class="login-error" role="status"><?= $h($sw ? 'Urejeshaji wa nenosiri haupatikani kwa sasa.' : 'Password recovery is not available yet. The server mail service is not configured — the admin must set BREVO_API_KEY (see config/env.example.php).') ?></div>
                <?php /* Presence-only diagnostics (never values): shows where PHP actually looked,
                       so a set-but-misplaced secret is visible at a glance (2026-12-12). */ ?>
                <p class="login-help" style="font-size: 12px; line-height: 1.6; opacity: 0.85;">
                <?php foreach ((function_exists('vayuma_env_presence_report') ? vayuma_env_presence_report(array('BREVO_API_KEY', 'VAYUMA_PASSWORD_RESET_ENABLED', 'VAYUMA_PUBLIC_URL', 'RENDER_EXTERNAL_URL')) : array()) as $diagKey => $diagSource): ?>
                    <br><?= $h($diagKey) ?>: <?= $h($diagSource === 'missing' ? 'not found in server environment, config/env.php or .env' : $diagSource) ?>
                <?php endforeach; ?>
                </p>
            <?php elseif ($sent): ?>
                <div class="login-success" role="status"><?= $h($sw ? 'Ikiwa akaunti inayostahili inapatikana, utapokea kiungo kwa barua pepe ndani ya dakika chache. Kinatumika mara moja na kinaisha baada ya dakika 45. Angalia pia spam.' : 'If an account matches those details, a reset link has been sent to the registered email. It works once and expires after 45 minutes. Check your spam folder too.') ?></div>
            <?php elseif ($otpSent && $otpEmail !== ''): ?>
                <div class="login-success" role="status"><?= sprintf($h($sw ? 'Ikiwa akaundi inayostahili inapatikana, utapokea nambari ya siri %d iliyootumwa kwa barua pepe yako. Inatumika mara moja na kinaisha baada ya dakika %d. Angalia pia spam.' : 'If an eligible account exists, a %d-digit verification code has been sent to your email. It works once and expires after %d minutes. Check your spam folder too.'), 6, ($otpConfig['ttl'] ?? 10)) ?></div>
                <a href="verify_otp.php" class="btn btn--primary"><?= $h($sw ? 'Ingiza nambari ya siri' : 'Enter verification code') ?></a>
            <?php else: ?>
                <?php if (!empty($formError)): ?><div class="login-error" role="alert"><?= $h($formError) ?></div><?php endif; ?>
                <form method="post" action="forgot_password.php"><?= vayuma_csrf_field() ?>
                    <div class="login-field"><label for="recoveryEmail"><?= $h($sw ? 'Barua pepe au nambari ya simu' : 'Email address or Phone number') ?></label><input id="recoveryEmail" name="email" type="text" autocomplete="email" maxlength="190" required placeholder="<?= $h($sw ? 'Andika barua pepe iliyosajiliwa au 07XX…' : 'Enter your registered email or 07XX…') ?>"></div>
                    <?php if ($otpConfig !== null && $config !== null): ?>
                    <div class="login-field"><label><?= $h($sw ? 'Chagua njia' : 'Choose method') ?></label>
                        <label style="display:inline-flex;gap:8px;align-items:center;margin:0;"><input type="radio" name="method" value="otp" checked> <?= $h($sw ? 'Nambari ya siri (OTP)' : 'Verification code (OTP)') ?></label>
                        <label style="display:inline-flex;gap:8px;align-items:center;margin:0;"><input type="radio" name="method" value="link"> <?= $h($sw ? 'Kiungo cha kurejesha' : 'Reset link') ?></label>
                        <p class="va-text-muted va-text-sm"><?= $h($sw ? 'Nambari ya siri huitumwa kwako pepe kwa barua pepe.' : 'The code is sent to your email address.') ?></p>
                    </div>
                    <?php endif; ?>
                    <button type="submit" class="login-button recovery-submit"><?= $h($method === 'otp' ? ($sw ? 'Tuma nambari ya siri' : 'Send verification code') : ($sw ? 'Tuma kiungo cha kurejesha' : 'Send Reset Link')) ?></button>
                </form>
            <?php endif; ?>
            <?php if ($showVerify !== ''): ?>
                <form method="post" action="forgot_password.php"><?= vayuma_csrf_field() ?>
                    <input type="hidden" name="verify" value="1">
                    <input type="hidden" name="phone" value="<?= $h($showVerify) ?>">
                    <p class="register-prompt"><?= $h($sw ? 'Tumeipata akaunti yako lakini haina barua pepe. Thibitisha utambulisho wako na ongeza barua pepe ya kurejesha.' : 'We found your account but it has no email address linked. Please verify your identity and add a recovery email.') ?></p>
                    <?php if ($verifyFailed): ?><div class="login-error" role="alert"><?= $h($sw ? 'Haiwezekani kuthibitisha kitambulisho hicho kwa nambari hii ya simu.' : 'We could not verify that National ID for this phone number.') ?></div><?php endif; ?>
                    <div class="login-field"><label for="verifyEmail"><?= $h($sw ? 'Barua pepe' : 'Email address') ?></label><input id="verifyEmail" name="verify_email" type="email" autocomplete="email" maxlength="190" required placeholder="you@example.com"></div>
                    <div class="login-field"><label for="verifyNid"><?= $h($sw ? 'Nambari ya kitambulisho' : 'National ID') ?></label><input id="verifyNid" name="national_id" type="text" inputmode="numeric" minlength="5" maxlength="20" required placeholder="<?= $h($sw ? 'Nambari ya kitambulisho' : 'National ID number') ?>"></div>
                    <button type="submit" class="login-button recovery-submit"><?= $h($sw ? 'Tuma kiungo cha kurejesha' : 'Send Reset Link') ?></button>
                </form>
            <?php endif; ?>
            <p class="register-prompt"><a href="login.php"><?= $h($sw ? 'Rudi kwenye kuingia' : 'Back to sign in') ?></a></p>
        </section>
    </div>
</main>
</body>
</html>
