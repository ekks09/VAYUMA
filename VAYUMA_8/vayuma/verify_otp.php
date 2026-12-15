<?php
/** VAYUMA — Verify an email OTP code (Brevo), for two purposes:
 *
 *  - 'registration': verifies the email before creating a self-service
 *    account, or completes a staff-onboarded claim after its separate claim
 *    proof has already been checked (includes/claim_registration.php).
 *  - 'password_reset' (default): sets a new password, as before.
 *
 * Fails closed: invalid/expired codes are refused, deactivated accounts cannot
 * reset, and the code is consumed on success.
 *
 * Sessions: otp_pending_email + otp_purpose set by auth/register_process.php or
 * forgot_password.php after a successful OTP send; claim_register holds the
 * pending registration for the 'registration' purpose.
 */

// 2026-12-12 (user order): OTP verification must work on hosts without the
// ops/php-production.ini auto-prepend (see forgot_password.php).
require_once __DIR__ . '/includes/auth_session_guard.php';
session_start();
header('Cache-Control: no-store, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/password_recovery.php';
require_once __DIR__ . '/includes/otp.php';
require_once __DIR__ . '/includes/claim_registration.php';
$config = vayuma_recovery_config();
$otpConfig = vayuma_otp_config();
$sw = vayuma_lang_is_sw();
$tr = static fn($en, $kiswahili) => $sw ? $kiswahili : $en;
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

$purpose = (string)($_SESSION['otp_purpose'] ?? 'password_reset');
$isRegistration = $purpose === 'registration';
$email = (string)($_SESSION['otp_pending_email'] ?? '');
$code = ''; $password = ''; $confirm = ''; $error = ''; $resent = false;

$pendingRegistration = $isRegistration ? ($_SESSION['claim_register'] ?? $_SESSION['self_register'] ?? null) : null;
if ($isRegistration && is_array($pendingRegistration)) {
    $email = (string)($pendingRegistration['email'] ?? $email);
    $createdAt = (int)($pendingRegistration['created_at'] ?? 0);
    if ($createdAt <= 0 || $createdAt < time() - 1800) $pendingRegistration = null;
}
$otpUnavailable = $otpConfig === null || $email === '' || ($isRegistration && !is_array($pendingRegistration));

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && !$otpUnavailable) {
    $action = is_string($_POST['action'] ?? null) ? trim($_POST['action']) : '';
    if ($action === 'resend') {
        /* ---- Resend: a fresh code for the same email + purpose (2026-12-13). ---- */
        if (!vayuma_csrf_valid()) $error = 'Your session expired. Refresh the page and retry.';
        else {
            try {
                $vayumaDbReadinessProbe = true; require __DIR__ . '/config/db.php';
                if (!isset($conn) || !$conn) throw new RuntimeException('Database unavailable');
                $purposeKey = $isRegistration ? 'registration' : 'password_reset';
                $fresh = vayuma_otp_create($conn, $email, $purposeKey, $otpConfig);
                if ($fresh === null) throw new DomainException('Too many verification codes requested. Please try again later.');
                $resent = vayuma_otp_send($otpConfig, $email, $fresh, $purposeKey, (string)($pendingRegistration['record_name'] ?? $pendingRegistration['full_name'] ?? ''));
                if (!$resent) {
                    // A code that was never delivered must not stay usable.
                    $emailHash = vayuma_otp_email_hash($email, $otpConfig['key']);
                    $stmt = $conn->prepare("UPDATE otp_codes SET used_at=UTC_TIMESTAMP() WHERE email_hash=? AND purpose=? AND used_at IS NULL");
                    if ($stmt) { $stmt->bind_param('ss', $emailHash, $purposeKey); $stmt->execute(); $stmt->close(); }
                    $error = 'We could not resend the code right now. Please try again later.';
                }
            } catch (DomainException $e) {
                $error = $e->getMessage();
            } catch (Throwable $ignored) {
                error_log('VAYUMA OTP resend unavailable.');
                $error = 'We could not resend the code right now. Please try again later.';
            }
        }
        if ($resent) $code = '';
    } else {
    $code = is_string($_POST['code'] ?? null) ? trim($_POST['code']) : '';
    if (!$isRegistration) {
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        $confirm = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
    }
    if (!vayuma_csrf_valid()) $error = 'Your session expired. Refresh the page and retry.';
    elseif (!preg_match('/^\d{6}$/D', $code)) $error = 'Enter the 6-digit code from your email.';
    elseif (!$isRegistration && (strlen($password) < 8 || strlen($password) > 72 || str_contains($password, "\0"))) $error = 'Choose a password between 8 and 72 bytes.';
    elseif (!$isRegistration && $password !== $confirm) $error = 'Passwords do not match.';
    else {
        $inTransaction = false;
        try {
            $vayumaDbReadinessProbe = true; require __DIR__ . '/config/db.php';
            if (!isset($conn) || !$conn) throw new RuntimeException('Database unavailable');
            if (!vayuma_recovery_limit($conn, 'reset_ip', vayuma_recovery_client_ip(), $otpConfig['key'], 60)) throw new DomainException('Too many attempts. Please try again later.');

            if ($isRegistration) {
                /* ---- Registration: verify the code, then create the account. ---- */
                if (!vayuma_otp_verify($conn, $email, $code, 'registration', $otpConfig)) throw new DomainException('Invalid or expired code.');
                $welcomeName = (string)($pendingRegistration['record_name'] ?? $pendingRegistration['full_name'] ?? '');
                if (isset($_SESSION['self_register']) && is_array($_SESSION['self_register'])) {
                    $self = $_SESSION['self_register'];
                    $welcomeName = (string)($self['full_name'] ?? '');
                    if (!hash_equals($email, (string)($self['email'] ?? '')) || !is_string($self['password_hash'] ?? null)) throw new DomainException('Invalid or expired code.');
                    if (!$conn->begin_transaction()) throw new RuntimeException('Registration storage unavailable');
                    $inTransaction = true;
                    $phone = (string)$self['phone'];
                    $stmt = $conn->prepare('SELECT id FROM users WHERE phone_identity=? OR email_identity=? LIMIT 1 FOR UPDATE');
                    if (!$stmt) throw new RuntimeException('Registration check unavailable');
                    $stmt->bind_param('ss', $phone, $email);
                    if (!$stmt->execute()) throw new RuntimeException('Registration check unavailable');
                    $duplicate = $stmt->get_result()->fetch_assoc(); $stmt->close();
                    if ($duplicate) throw new DomainException('We could not complete account setup. use Claim Account with the phone number and National ID recorded by staff, or sign in/reset your password.');
                    $tables = $conn->query("SHOW TABLES LIKE 'onboarding_records'");
                    if ($tables && $tables->num_rows > 0) {
                        $stmt = $conn->prepare('SELECT id FROM onboarding_records WHERE phone_identity=? LIMIT 1 FOR UPDATE');
                        if (!$stmt) throw new RuntimeException('Registration reservation unavailable');
                        $stmt->bind_param('s', $phone);
                        if (!$stmt->execute()) throw new RuntimeException('Registration reservation unavailable');
                        $reserved = $stmt->get_result()->fetch_assoc(); $stmt->close();
                        if ($reserved) throw new DomainException('We could not complete account setup. use Claim Account with the phone number and National ID recorded by staff, or sign in/reset your password.');
                    }
                    $stmt = $conn->prepare("INSERT INTO users (full_name, phone, email, password, role) VALUES (?, ?, ?, ?, '')");
                    if (!$stmt) throw new RuntimeException('Registration storage unavailable');
                    $name = (string)$self['full_name']; $phone = (string)$self['phone']; $hash = (string)$self['password_hash'];
                    $stmt->bind_param('ssss', $name, $phone, $email, $hash);
                    if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('Registration storage unavailable'); }
                    $stmt->close();
                    if (!$conn->commit()) throw new RuntimeException('Registration storage unavailable');
                    $inTransaction = false;
                    unset($_SESSION['self_register']);
                } else {
                    $userId = vayuma_claim_registration_complete($conn, $pendingRegistration);
                    unset($_SESSION['claim_pending'], $_SESSION['claim_register']);
                }
                // Welcome mail is best-effort: never roll back a verified account
                // just because the provider is delayed or unavailable.
                try {
                    require_once __DIR__ . '/includes/welcome_email.php';
                    $welcomeConfig = vayuma_welcome_config();
                    if ($welcomeConfig !== null) vayuma_welcome_send($welcomeConfig, $email, $welcomeName);
                } catch (Throwable $welcomeError) {
                    error_log('VAYUMA welcome email follow-up unavailable.');
                }
                unset($_SESSION['otp_pending_email'], $_SESSION['otp_purpose']);
                session_regenerate_id(true);
                $_SESSION['claim_success'] = true;
                header('Location: login.php');
                exit;
            }

            /* ---- Password reset: verify the code, then set a new password. ---- */
            $newHash = password_hash($password, PASSWORD_DEFAULT);
            if (!is_string($newHash) || !$conn->begin_transaction()) throw new RuntimeException('Reset unavailable');
            $inTransaction = true;
            // Look up the user by email snapshot.
            $stmt = $conn->prepare('SELECT id, email, password FROM users WHERE email_identity=? LIMIT 1');
            if (!$stmt) throw new RuntimeException('Reset lookup unavailable');
            $stmt->bind_param('s', $email);
            if (!$stmt->execute()) throw new RuntimeException('Reset lookup unavailable');
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$row) throw new DomainException('Invalid or expired code. Request another code.');
            // Reset never reactivates a deactivated account.
            if (vayuma_recovery_account_deactivated($conn, (int)$row['id'], $row['password'] ?? null)) throw new DomainException('Invalid or expired code. Request another code.');
            // Verify and consume the OTP code.
            if (!vayuma_otp_verify($conn, $email, $code, 'password_reset', $otpConfig)) throw new DomainException('Invalid or expired code.');
            $id = (int)$row['id'];
            $stmt = $conn->prepare('UPDATE users SET password=? WHERE id=?');
            if (!$stmt) throw new RuntimeException('Reset update unavailable');
            $stmt->bind_param('si', $newHash, $id);
            if (!$stmt->execute() || $stmt->affected_rows !== 1) throw new RuntimeException('Reset update unavailable');
            $stmt->close();
            // Read back and verify the hash was stored correctly.
            $stmt = $conn->prepare('SELECT password FROM users WHERE id=? LIMIT 1');
            if (!$stmt) throw new RuntimeException('Reset verification unavailable');
            $stmt->bind_param('i', $id);
            if (!$stmt->execute()) throw new RuntimeException('Reset verification unavailable');
            $stored = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!is_string($stored['password'] ?? null) || !hash_equals($newHash, $stored['password']) || !password_verify($password, $stored['password'])) throw new RuntimeException('Reset verification unavailable');
            if (!$conn->commit()) throw new RuntimeException('Reset commit unavailable');
            $inTransaction = false;
            // Notify that the password was changed (if Brevo sender is configured).
            if ($config !== null && $config['sender'] !== '') {
                try { vayuma_recovery_notice($config, $email); } catch (Throwable $ignored) { error_log('VAYUMA password-change notification unavailable.'); }
            }
            $_SESSION = []; session_destroy();
            header('Location: login.php?reset=1'); exit;
        } catch (DomainException $e) {
            if ($inTransaction) { try { $conn->rollback(); } catch (Throwable $ignored) {} }
            $error = $e->getMessage();
        } catch (Throwable $ignored) {
            if ($inTransaction) { try { $conn->rollback(); } catch (Throwable $ignoredAgain) {} }
            error_log('VAYUMA OTP ' . ($isRegistration ? 'registration' : 'reset') . ' unavailable.');
            http_response_code(503);
            $error = $isRegistration
                ? 'Account setup is temporarily unavailable. Please try again later.'
                : 'Password reset is temporarily unavailable. Please try again later.';
        }
    }
    unset($password, $confirm);
    }
}

$headline = $isRegistration ? 'Verify your email address' : 'Enter your verification code';
$backLabel = $isRegistration ? 'Register again' : 'Request another code';
$backHref = $isRegistration ? 'register.php' : 'forgot_password.php';
?><!doctype html><html lang="<?= $h($current_language) ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content"><meta name="referrer" content="no-referrer"><title>Verify code | VAYUMA TRIX</title>
<link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
<link rel="stylesheet" href="frontend/css/components.css">
<link rel="stylesheet" href="frontend/css/components_addition.css?v=20261130-balance">
<link rel="stylesheet" href="frontend/css/layout.css">
<link rel="stylesheet" href="frontend/css/pages.css">
<link rel="stylesheet" href="assets/css/style.css?v=login-2">
<link rel="stylesheet" href="assets/css/elevate.css?v=3">
<link rel="stylesheet" href="assets/css/signin.css?v=1">
<link rel="stylesheet" href="assets/css/auth-premium.css?v=2">
<link rel="stylesheet" href="assets/css/premium-craft.css?v=2">
<link rel="stylesheet" href="assets/css/flow.css?v=1"></head><body class="login-body"><main class="login-page"><div class="login-card"><section class="login-brand"><a href="welcome.php" class="auth-brand-link"><img src="assets/images/brand/shield-source.png" alt="VAYUMA TRIX" class="login-brand-logo"></a><p class="login-brand-kicker">VAYUMA TRIX AGRITECH INNOVATIONS KENYA</p><h2>Verify your code</h2></section><section class="login-content"><?php require_once __DIR__ . '/includes/flow_steps.php'; ?><?= $isRegistration ? (vayuma_flow_install_chip() . vayuma_flow_steps('verify')) : '' ?><div class="login-header"><div class="login-badge"><?= $h($isRegistration ? 'ACCOUNT SETUP' : 'ACCOUNT HELP') ?></div><h1><?= $h($tr($headline, $isRegistration ? 'Thibitisha anwani yako ya barua pepe' : 'Weka nambari yako ya uthibitisho')) ?></h1><p><?php if ($isRegistration): ?><?= $h($tr('We sent a 6-digit code to your email. Enter it to create your account.', 'Tumetuma nambari ya tarakimu 6 kwa barua pepe yako. Weka ili kuunda akaunti yako.')) ?><?php else: ?><?= $h($tr('We sent a 6-digit code to ', 'Tumetuma nambari ya tarakimu 6 kwa ') . $email . $tr('. Enter it below to choose a new password.', '. Weka chini ili kuchagua nenosiri jipya.')) ?><?php endif; ?></p></div>
<?php if ($otpUnavailable): ?><div class="login-error" role="status"><?= $h($tr('Code verification is not available yet.', 'Uthibitisho wa nambari haupatikani bado.')) ?> <a href="<?= $h($backHref) ?>"><?= $h($backLabel) ?></a></div>
<?php else: ?>
<?php if ($error !== ''): ?><div class="login-error" role="alert"><?= $h($error) ?></div><?php endif; ?>
<?php if ($resent): ?><div class="login-badge" role="status" style="margin-bottom:12px;"><?= $h($tr('A fresh code is on its way to your email.', 'Msimbo mpya unaelekea kwa barua pepe yako.')) ?></div><?php endif; ?>
<form method="post" action="verify_otp.php" class="login-form"><?= vayuma_csrf_field() ?>
    <input type="hidden" name="email" value="<?= $h($email) ?>">
    <div class="login-field"><label for="otpCode"><?= $h($tr('6-digit code', 'Nambari ya tarakimu 6')) ?></label><input id="otpCode" name="code" type="text" inputmode="numeric" pattern="\d{6}" maxlength="6" minlength="6" autocomplete="one-time-code" autofocus required value="<?= $h($code) ?>"></div>
    <?php if (!$isRegistration): ?>
    <div class="login-field"><label for="newPassword"><?= $h($tr('New password', 'Nenosiri jipya')) ?></label><input id="newPassword" name="password" type="password" autocomplete="new-password" minlength="8" maxlength="72" required></div>
    <div class="login-field"><label for="confirmPassword"><?= $h($tr('Confirm password', 'Thibitisha nenosiri')) ?></label><input id="confirmPassword" name="confirm_password" type="password" autocomplete="new-password" minlength="8" maxlength="72" required></div>
    <?php endif; ?>
    <button type="submit" class="login-button"><?= $h($isRegistration ? $tr('Create my account', 'Fungua akaunti yangu') : $tr('Reset password', 'Weka nenosiri jipya')) ?></button>
</form>
<form method="post" action="verify_otp.php" style="margin-top:10px;"><?= vayuma_csrf_field() ?>
    <input type="hidden" name="email" value="<?= $h($email) ?>">
    <input type="hidden" name="action" value="resend">
    <button type="submit" class="login-button" style="background:transparent;border:1px solid var(--line-accent, #10b981);color:var(--accent-emerald, #10b981);"><?= $h($tr('Resend code', 'Tuma msimbo upya')) ?></button>
</form>
<?php endif; ?>
<p class="register-prompt"><a href="<?= $h($backHref) ?>"><?= $h($backLabel) ?></a> · <a href="login.php"><?= $h($tr('Back to sign in', 'Rudi kuingia')) ?></a></p>
</section></div></main>
<script>
/* Smooth OTP entry: the moment six digits are in (and every required field is
   valid), submit — the standard code-entry experience on phones. */
(function () {
  var f = document.getElementById('otpCode');
  if (!f || !f.form) return;
  f.addEventListener('input', function () {
    var form = f.form;
    if (f.value.replace(/\D/g, '').length === 6 && form.checkValidity()) {
      if (form.requestSubmit) form.requestSubmit(); else form.submit();
    }
  });
})();
</script>
</body></html>
