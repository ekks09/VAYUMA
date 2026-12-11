<?php
session_start();
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/password_recovery.php';
require_once __DIR__ . '/includes/otp.php';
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
if ($otpEmail === '') unset($_SESSION['otp_purpose']);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($config !== null || $otpConfig !== null)) {
    $started = microtime(true);
    if (!vayuma_csrf_valid()) { http_response_code(403); $formError = $sw ? 'Muda wa kikao umekwisha. Pakia upya na ujaribu tena.' : 'Your session expired. Refresh and try again.'; }
    else {
        $email = is_string($_POST['email'] ?? null) ? strtolower(trim($_POST['email'])) : '';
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
            if (strlen($email) <= 190 && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $stmt = $conn->prepare('SELECT id,email,password FROM users WHERE email_identity=? LIMIT 2');
                if (!$stmt) throw new RuntimeException('Lookup unavailable');
                $stmt->bind_param('s', $email); if (!$stmt->execute()) throw new RuntimeException('Lookup unavailable');
                $result = $stmt->get_result(); if (!$result) throw new RuntimeException('Lookup unavailable');
                $user=$result->fetch_assoc(); $duplicate=$result->fetch_assoc(); $stmt->close();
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
                                $stmt=$conn->prepare('INSERT INTO password_reset_tokens (user_id,email_snapshot,token_hash,expires_at,request_ip) VALUES (?,?,?,DATE_ADD(UTC_TIMESTAMP(), INTERVAL ' . VAYUMA_RESET_TTL_MINUTES . ' MINUTE),?)');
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
                <div class="login-error" role="status"><?= $h($sw ? 'Urejeshaji wa nenosiri haupatikani kwa sasa.' : 'Password recovery is not available yet.') ?></div>
            <?php elseif ($sent): ?>
                <div class="login-success" role="status"><?= $h($sw ? 'Ikiwa akaunti inayostahili inapatikana, utapokea kiungo kwa barua pepe ndani ya dakika chache. Kinatumika mara moja na kinaisha baada ya dakika 45. Angalia pia spam.' : 'If an eligible account exists, a reset link may arrive by email within a few minutes. It works once and expires after 45 minutes. Check your spam folder too.') ?></div>
            <?php elseif ($otpSent && $otpEmail !== ''): ?>
                <div class="login-success" role="status"><?= sprintf($h($sw ? 'Ikiwa akaundi inayostahili inapatikana, utapokea nambari ya siri %d iliyootumwa kwa barua pepe yako. Inatumika mara moja na kinaisha baada ya dakika %d. Angalia pia spam.' : 'If an eligible account exists, a %d-digit verification code has been sent to your email. It works once and expires after %d minutes. Check your spam folder too.'), 6, ($otpConfig['ttl'] ?? 10)) ?></div>
                <a href="verify_otp.php" class="btn btn--primary"><?= $h($sw ? 'Ingiza nambari ya siri' : 'Enter verification code') ?></a>
            <?php else: ?>
                <?php if (!empty($formError)): ?><div class="login-error" role="alert"><?= $h($formError) ?></div><?php endif; ?>
                <form method="post" action="forgot_password.php"><?= vayuma_csrf_field() ?>
                    <div class="login-field"><label for="recoveryEmail"><?= $h($sw ? 'Barua pepe ya akaunti' : 'Account email address') ?></label><input id="recoveryEmail" name="email" type="email" autocomplete="email" maxlength="190" required placeholder="you@example.com"></div>
                    <?php if ($otpConfig !== null && $config !== null): ?>
                    <div class="login-field"><label><?= $h($sw ? 'Chagua njia' : 'Choose method') ?></label>
                        <label style="display:inline-flex;gap:8px;align-items:center;margin:0;"><input type="radio" name="method" value="otp" checked> <?= $h($sw ? 'Nambari ya siri (OTP)' : 'Verification code (OTP)') ?></label>
                        <label style="display:inline-flex;gap:8px;align-items:center;margin:0;"><input type="radio" name="method" value="link"> <?= $h($sw ? 'Kiungo cha kurejesha' : 'Reset link') ?></label>
                        <p class="va-text-muted va-text-sm"><?= $h($sw ? 'Nambari ya siri huitumwa kwako pepe kwa barua pepe.' : 'The code is sent to your email address.') ?></p>
                    </div>
                    <?php endif; ?>
                    <button type="submit" class="login-button"><?= $h($method === 'otp' ? ($sw ? 'Tuma nambari ya siri' : 'Send verification code') : ($sw ? 'Tuma kiungo' : 'Send reset link')) ?></button>
                </form>
            <?php endif; ?>
            <p class="register-prompt"><?= $h($sw ? 'Akaunti zinazotumia simu pekee haziwezi kutumia urejeshaji wa barua pepe.' : 'Phone-only accounts cannot use email recovery.') ?></p>
            <p class="register-prompt"><a href="login.php"><?= $h($sw ? 'Rudi kwenye kuingia' : 'Back to sign in') ?></a></p>
        </section>
    </div>
</main>
</body>
</html>
