<?php
require_once __DIR__ . '/includes/auth_session_guard.php';
session_start();
header('Cache-Control: no-store, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/password_recovery.php';
$config = vayuma_recovery_config();
$sw = vayuma_lang_is_sw();
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$token = ''; $error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $config !== null) {
    $token = is_string($_POST['token'] ?? null) ? $_POST['token'] : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $confirm = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
    if (!vayuma_csrf_valid()) $error='Your session expired. Refresh the page and retry.';
    elseif (!preg_match('/^[a-f0-9]{64}$/D', $token)) $error='This reset code is invalid or has expired. Request another code.';
    elseif (strlen($password) < 8 || strlen($password) > 72 || str_contains($password, "\0")) $error='Choose a password between 8 and 72 bytes.';
    elseif ($password !== $confirm) $error='Passwords do not match.';
    else {
        $inTransaction=false;
        try {
            $vayumaDbReadinessProbe=true; require __DIR__ . '/config/db.php';
            if (!isset($conn) || !$conn) throw new RuntimeException('Database unavailable');
            if (!vayuma_recovery_limit($conn,'reset_ip',vayuma_recovery_client_ip(),$config['key'],60)) throw new DomainException('Too many attempts. Please try again later.');
            $hash=hash('sha256',$token); $newHash=password_hash($password,PASSWORD_DEFAULT);
            if (!is_string($newHash) || !$conn->begin_transaction()) throw new RuntimeException('Reset unavailable');
            $inTransaction=true;
            // Single use, unexpired, still bound to the address it was sent to, and
            // never for an account Staff Access has deactivated.
            $stmt=$conn->prepare('SELECT t.id AS token_id,t.user_id,u.email,u.password FROM password_reset_tokens t JOIN users u ON u.id=t.user_id WHERE t.token_hash=? AND t.used_at IS NULL AND t.expires_at>UTC_TIMESTAMP() AND u.email_identity=t.email_snapshot AND u.password NOT LIKE \'!vayuma-disabled:%\' LIMIT 1 FOR UPDATE');
            if (!$stmt) throw new RuntimeException('Reset lookup unavailable');
            $stmt->bind_param('s',$hash); if (!$stmt->execute()) throw new RuntimeException('Reset lookup unavailable');
            $result=$stmt->get_result(); if (!$result) throw new RuntimeException('Reset lookup unavailable');
            $row=$result->fetch_assoc(); $stmt->close();
            if (!$row) throw new DomainException('This reset code is invalid or has expired. Request another code.');
            $id=(int)$row['user_id']; $tokenId=(int)$row['token_id'];
            // Reset never reactivates. A deactivated account keeps its lock and the link is refused.
            if (vayuma_recovery_account_deactivated($conn,$id,$row['password'] ?? null)) throw new DomainException('This reset code is invalid or has expired. Request another code.');
            $stmt=$conn->prepare('UPDATE users SET password=? WHERE id=?');
            if (!$stmt) throw new RuntimeException('Reset update unavailable');
            $stmt->bind_param('si',$newHash,$id); if (!$stmt->execute() || $stmt->affected_rows !== 1) throw new RuntimeException('Reset update unavailable'); $stmt->close();
            $stmt=$conn->prepare('SELECT password FROM users WHERE id=? LIMIT 1');
            if (!$stmt) throw new RuntimeException('Reset verification unavailable');
            $stmt->bind_param('i',$id); if (!$stmt->execute()) throw new RuntimeException('Reset verification unavailable');
            $result=$stmt->get_result(); if (!$result) throw new RuntimeException('Reset verification unavailable');
            $stored=$result->fetch_assoc(); $stmt->close();
            if (!is_string($stored['password'] ?? null) || !hash_equals($newHash,$stored['password']) || !password_verify($password,$stored['password'])) throw new RuntimeException('Reset verification unavailable');
            // Consume this link inside the same transaction as the password change, then void any other unused links for the account.
            $stmt=$conn->prepare('UPDATE password_reset_tokens SET used_at=UTC_TIMESTAMP() WHERE id=? AND user_id=? AND used_at IS NULL');
            if (!$stmt) throw new RuntimeException('Reset consume unavailable');
            $stmt->bind_param('ii',$tokenId,$id); if (!$stmt->execute() || $stmt->affected_rows !== 1) throw new RuntimeException('Reset consume unavailable'); $stmt->close();
            $stmt=$conn->prepare('UPDATE password_reset_tokens SET used_at=UTC_TIMESTAMP() WHERE user_id=? AND used_at IS NULL');
            if (!$stmt) throw new RuntimeException('Reset consume unavailable');
            $stmt->bind_param('i',$id); if (!$stmt->execute()) throw new RuntimeException('Reset consume unavailable'); $stmt->close();
            if (!$conn->commit()) throw new RuntimeException('Reset commit unavailable');
            $inTransaction=false;
            try { if (is_string($row['email'] ?? null) && !vayuma_recovery_notice($config,$row['email'])) error_log('VAYUMA password-change notification unavailable.'); }
            catch (Throwable $ignored) { error_log('VAYUMA password-change notification unavailable.'); }
            $_SESSION=[]; session_destroy();
            header('Location: login.php?reset=1'); exit;
        } catch (DomainException $e) {
            if ($inTransaction) { try { $conn->rollback(); } catch (Throwable $ignored) {} }
            $error=$e->getMessage();
        } catch (Throwable $ignored) {
            if ($inTransaction) { try { $conn->rollback(); } catch (Throwable $ignoredAgain) {} }
            error_log('VAYUMA password reset unavailable.'); http_response_code(503);
            $error='Password reset is temporarily unavailable. Please try again later.';
        }
    }
    unset($password, $confirm, $newHash, $hash);
}
?><!doctype html><html lang="<?= $h($current_language) ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content"><meta name="referrer" content="no-referrer"><title>Reset password | VAYUMA TRIX</title><link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium"><link rel="stylesheet" href="frontend/css/components.css"><link rel="stylesheet" href="frontend/css/components_addition.css?v=20261130-balance"><link rel="stylesheet" href="frontend/css/layout.css"><link rel="stylesheet" href="frontend/css/pages.css"><link rel="stylesheet" href="assets/css/style.css?v=login-2"><link rel="stylesheet" href="frontend/css/elevate.css?v=3"><link rel="stylesheet" href="assets/css/signin.css?v=1"><link rel="stylesheet" href="assets/css/auth-premium.css?v=3">
<link rel="stylesheet" href="assets/css/premium-craft.css?v=2"></head><body class="login-body"><main class="login-page"><div class="login-card"><section class="login-brand"><a href="welcome.php" class="auth-brand-link"><img src="assets/images/brand/shield-source.png" alt="VAYUMA TRIX" class="login-brand-logo"></a><p class="login-brand-kicker">VAYUMA TRIX AGRITECH INNOVATIONS KENYA</p><h2>Secure access to your account</h2></section><section class="login-content"><div class="login-header"><div class="login-badge">ACCOUNT HELP</div><h1>Choose a new password</h1><p>Open the secure link sent to your registered VAYUMA account email, then choose your new password here. The link works once and expires after 15 minutes.</p></div>
<?php if ($config === null): ?><div class="login-error" role="status">Password recovery is not available yet.</div>
<?php else: ?>
<?php if ($error !== ''): ?><div class="login-error" role="alert"><?= $h($error) ?></div><?php endif; ?>
<form method="post" action="reset_password.php" id="resetForm" class="login-form"><?= vayuma_csrf_field() ?>
<div class="login-field" id="resetTokenField"><label for="resetToken">Reset code from your email link</label><input type="text" name="token" id="resetToken" value="<?= preg_match('/^[a-f0-9]{64}$/D',$token) ? $h($token) : '' ?>" maxlength="64" minlength="64" autocomplete="off" required style="font-family:'Courier New',Courier,monospace;letter-spacing:1px;"><small style="display:block;margin-top:8px;font-size:12px;line-height:1.5;opacity:.8;">Filled automatically when you open this page from the email link. Only paste the 64-character code here if the link did not take you straight to this form.</small></div>
<p id="resetTokenAuto" class="login-success" role="status" style="display:none;"><?= $h($sw ? 'Msimbo salama umesomwa kutoka kiungo chako cha barua pepe.' : 'Secure code loaded from your email link.') ?></p>
<div class="login-field"><label for="newPassword">New password</label><input id="newPassword" name="password" type="password" autocomplete="new-password" minlength="8" maxlength="72" required></div><div class="login-field"><label for="confirmPassword">Confirm password</label><input id="confirmPassword" name="confirm_password" type="password" autocomplete="new-password" minlength="8" maxlength="72" required></div><button type="submit" class="login-button">Reset password</button></form>
<?php endif; ?><p class="register-prompt"><a href="forgot_password.php">Request another link</a> · <a href="login.php">Back to sign in</a></p></section></div></main><script src="frontend/js/password-reset.js" defer></script></body></html>
