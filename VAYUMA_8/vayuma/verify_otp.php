<?php
/** VAYUMA — Verify OTP code and reset password (email OTP flow).
 *
 * Called after forgot_password.php sends a 6-digit code by email.
 * Verifies the code, then sets a new password in the same transaction.
 * Fails closed: invalid/expired codes are refused, deactivated accounts
 * cannot reset, and the code is consumed on success.
 *
 * Session: otp_pending_email must be set by forgot_password.php after a
 * successful OTP send. It is cleared after verification (success or failure).
 */

session_start();
header('Cache-Control: no-store, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/password_recovery.php';
require_once __DIR__ . '/includes/otp.php';
$config = vayuma_recovery_config();
$otpConfig = vayuma_otp_config();
$sw = vayuma_lang_is_sw();
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$email = (string)($_SESSION['otp_pending_email'] ?? '');
$code = ''; $password = ''; $confirm = ''; $error = '';
$otpUnavailable = $otpConfig === null || $email === '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && !$otpUnavailable) {
    $code = is_string($_POST['code'] ?? null) ? trim($_POST['code']) : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $confirm = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
    if (!vayuma_csrf_valid()) $error = 'Your session expired. Refresh the page and retry.';
    elseif (!preg_match('/^\d{6}$/D', $code)) $error = 'Enter the 6-digit code from your email.';
    elseif (strlen($password) < 8 || strlen($password) > 72 || str_contains($password, "\0")) $error = 'Choose a password between 8 and 72 bytes.';
    elseif ($password !== $confirm) $error = 'Passwords do not match.';
    else {
        $inTransaction = false;
        try {
            $vayumaDbReadinessProbe = true; require __DIR__ . '/config/db.php';
            if (!isset($conn) || !$conn) throw new RuntimeException('Database unavailable');
            if (!vayuma_recovery_limit($conn, 'reset_ip', vayuma_recovery_client_ip(), $otpConfig['key'], 60)) throw new DomainException('Too many attempts. Please try again later.');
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
            error_log('VAYUMA OTP reset unavailable.');
            http_response_code(503);
            $error = 'Password reset is temporarily unavailable. Please try again later.';
        }
    }
    unset($password, $confirm);
}
?><!doctype html><html lang="<?= $h($current_language) ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content"><meta name="referrer" content="no-referrer"><title>Verify code | VAYUMA TRIX</title><link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium"><link rel="stylesheet" href="assets/css/vayuma-ui.css?v=2"><link rel="stylesheet" href="assets/css/style.css?v=login-2">
<link rel="stylesheet" href="assets/css/premium-craft.css?v=2"></head><body class="login-body"><main class="login-page"><div class="login-card"><section class="login-brand"><a href="welcome.php" class="auth-brand-link"><img src="assets/images/brand/shield-source.png" alt="VAYUMA TRIX" class="login-brand-logo"></a><p class="login-brand-kicker">VAYUMA TRIX AGRITECH INNOVATIONS KENYA</p><h2>Verify your code</h2></section><section class="login-content"><div class="login-header"><div class="login-badge">ACCOUNT HELP</div><h1>Enter your verification code</h1><p>We sent a 6-digit code to <?= $h($email) ?>. Enter it below to choose a new password.</p></div>
<?php if ($otpUnavailable): ?><div class="login-error" role="status">Code verification is not available yet. <a href="forgot_password.php">Request a reset link</a> instead.</div>
<?php else: ?>
<?php if ($error !== ''): ?><div class="login-error" role="alert"><?= $h($error) ?></div><?php endif; ?>
<form method="post" action="verify_otp.php"><?= vayuma_csrf_field() ?>
    <input type="hidden" name="email" value="<?= $h($email) ?>">
    <div class="login-field"><label for="otpCode">6-digit code</label><input id="otpCode" name="code" type="text" inputmode="numeric" pattern="\d{6}" maxlength="6" minlength="6" autocomplete="off" required value="<?= $h($code) ?>"></div>
    <div class="login-field"><label for="newPassword">New password</label><input id="newPassword" name="password" type="password" autocomplete="new-password" minlength="8" maxlength="72" required></div>
    <div class="login-field"><label for="confirmPassword">Confirm password</label><input id="confirmPassword" name="confirm_password" type="password" autocomplete="new-password" minlength="8" maxlength="72" required></div>
    <button type="submit" class="login-button">Reset password</button>
</form>
<?php endif; ?>
<p class="register-prompt"><a href="forgot_password.php">Request another code</a> · <a href="login.php">Back to sign in</a></p>
</section></div></main></body></html>
