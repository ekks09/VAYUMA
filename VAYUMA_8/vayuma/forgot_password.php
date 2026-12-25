<?php
// 2026-12-12 (user order): recovery must enable wherever Brevo is configured.
// vayuma_recovery_config() is fail-closed on the auto-prepend session guard;
// requiring the guard FIRST — exactly where auto-prepend would — keeps that
// contract on hosts where ops/php-production.ini is not loaded. First-line
// placement matters: the guard closes its own session before this page opens
// one, so the generic sent-banner survives redirects.
require_once __DIR__ . '/includes/auth_session_guard.php';
session_start();
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/password_recovery.php';
header('Cache-Control: no-store');
$sw = vayuma_lang_is_sw();
$h = static fn($text) => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
$config = vayuma_recovery_config();
// 2026-12-13 (user order): recovery is link-only — the OTP option was removed
// completely. One email field, one action: Brevo sends the reset link.
$sent = !empty($_SESSION['recovery_request_sent']); unset($_SESSION['recovery_request_sent']);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $config !== null) {
    $started = microtime(true);
    if (!vayuma_csrf_valid()) {
        http_response_code(403);
        $formError = $sw ? 'Muda wa kikao umekwisha. Pakia upya na ujaribu tena.' : 'Your session expired. Refresh and try again.';
    } else {
        // Recovery is email-only. Do not resolve phone numbers or expose
        // account existence; every syntactically valid email gets the same result.
        $email = strtolower(trim(is_string($_POST['email'] ?? null) ? $_POST['email'] : ''));
        try {
            $vayumaDbReadinessProbe = true; require __DIR__ . '/config/db.php';
            require_once __DIR__ . '/../includes/schema_guard.php';
            if (!isset($conn) || !$conn) throw new RuntimeException('Database unavailable');
            $ip = vayuma_recovery_client_ip();
            if (strlen($email) <= 190 && filter_var($email, FILTER_VALIDATE_EMAIL)
                && vayuma_recovery_limit($conn, 'ip', $ip, $config['key'], 60)
                && vayuma_recovery_limit($conn, 'email', $email, $config['key'], 3)) {
                $stmt = $conn->prepare('SELECT id,email,password FROM users WHERE email_identity=? LIMIT 2');
                if (!$stmt) throw new RuntimeException('Lookup unavailable');
                $stmt->bind_param('s', $email);
                if (!$stmt->execute()) throw new RuntimeException('Lookup unavailable');
                $result = $stmt->get_result();
                $user = $result ? $result->fetch_assoc() : null;
                $duplicate = $result ? $result->fetch_assoc() : null;
                $stmt->close();
                $eligible = $user && !$duplicate && (int)$user['id'] > 0
                    && strtolower(trim((string)($user['email'] ?? ''))) === $email
                    && !vayuma_recovery_account_deactivated($conn, (int)$user['id'], $user['password'] ?? null);
                if ($eligible) {
                    if (!vayuma_schema_has_table($conn, 'password_reset_tokens')) {
                        $formError = 'Password recovery is not available yet. The password reset table has not been created — an administrator needs to run Admin → Database Setup.';
                    } else {
                        $token = bin2hex(random_bytes(32));
                        $hash = hash('sha256', $token);
                        $id = (int)$user['id'];
                        $conn->begin_transaction();
                        try {
                            $stmt = $conn->prepare('UPDATE password_reset_tokens SET used_at=UTC_TIMESTAMP() WHERE user_id=? AND used_at IS NULL');
                            if (!$stmt) throw new RuntimeException('Token storage unavailable');
                            $stmt->bind_param('i', $id);
                            if (!$stmt->execute()) throw new RuntimeException('Token storage unavailable');
                            $stmt->close();
                            $stmt = $conn->prepare('INSERT INTO password_reset_tokens (user_id,email_snapshot,token_hash,expires_at,request_ip) VALUES (?,?,?,DATE_ADD(UTC_TIMESTAMP(), INTERVAL ' . vayuma_reset_ttl_minutes() . ' MINUTE),?)');
                            if (!$stmt) throw new RuntimeException('Token storage unavailable');
                            $ipValue = substr($ip, 0, 45);
                            $stmt->bind_param('isss', $id, $email, $hash, $ipValue);
                            if (!$stmt->execute()) throw new RuntimeException('Token storage unavailable');
                            $stmt->close();
                            if (!$conn->commit()) throw new RuntimeException('Token storage unavailable');
                        } catch (Throwable $e) { try { $conn->rollback(); } catch (Throwable $ignored) {} throw $e; }
                        if (!vayuma_recovery_send($config, $email, $token)) {
                            error_log('VAYUMA recovery email unavailable.');
                            $stmt = $conn->prepare('UPDATE password_reset_tokens SET used_at=UTC_TIMESTAMP() WHERE user_id=? AND token_hash=? AND used_at IS NULL');
                            if ($stmt) { $stmt->bind_param('is', $id, $hash); $stmt->execute(); $stmt->close(); }
                        }
                        unset($token, $hash);
                    }
                }
            }
        } catch (Throwable $recoveryError) { error_log('VAYUMA password recovery request unavailable.'); }
        $remaining = 4.0 - (microtime(true) - $started); if ($remaining > 0) usleep((int)($remaining * 1000000));
        if (empty($formError)) {
            $_SESSION['recovery_request_sent'] = true;
            header('Location: forgot_password.php'); exit;
        }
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
    <link rel="stylesheet" href="frontend/css/elevate.css?v=3">
    <link rel="stylesheet" href="assets/css/signin.css?v=1">
    <link rel="stylesheet" href="assets/css/auth-premium.css?v=3">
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
                <p><?= $h($sw ? 'Weka barua pepe iliyosajiliwa kwenye akaunti yako ya VAYUMA. Viungo vya kurejesha hutumwa tu kwa barua pepe za akaunti zilizosajiliwa.' : 'Enter the email registered to your VAYUMA account. Reset links are only sent to registered account emails.') ?></p>
            </div>
            <?php if ($config === null): ?>
                <div class="login-error" role="status"><?= $h($sw ? 'Urejeshaji wa nenosiri haupatikani kwa sasa.' : 'Password recovery is not available yet. The server mail service is not configured — the admin must set BREVO_API_KEY (see config/env.example.php).') ?></div>
                <?php /* Presence-only diagnostics (never values): shows where PHP actually looked,
                       so a set-but-misplaced secret is visible at a glance (2026-12-12). */ ?>
                <p class="login-help" style="font-size: 12px; line-height: 1.6; opacity: 0.85;">
                <?php foreach ((function_exists('vayuma_env_presence_report') ? vayuma_env_presence_report(array('BREVO_API_KEY', 'VAYUMA_PASSWORD_RESET_ENABLED', 'VAYUMA_PUBLIC_URL', 'RENDER_EXTERNAL_URL')) : array()) as $diagKey => $diagSource): ?>
                    <br><?= $h($diagKey) ?>: <?= $h($diagSource === 'missing' ? 'not found in server environment, config/env.php or .env' : $diagSource) ?>
                <?php endforeach; ?>
                </p>
            <?php elseif ($sent): ?>
                <section class="recovery-result login-success" role="status" aria-live="polite" aria-labelledby="recoveryResultTitle">
                    <div class="recovery-result__icon" aria-hidden="true">✓</div>
                    <div>
                        <h2 id="recoveryResultTitle"><?= $h($sw ? 'Ombi limepokelewa' : 'Request received') ?></h2>
                        <p><?= $h($sw ? 'Ikiwa anwani hii inalingana na akaunti iliyosajiliwa na huduma ya barua pepe imekubali ujumbe, kiungo kitatumwa. Kiungo ni cha matumizi moja na kinaisha baada ya dakika 15.' : 'If this address matches a registered account and the email provider accepts the message, a one-use reset link will be sent. It expires after 15 minutes.') ?></p>
                    </div>
                </section>
                <div class="recovery-followup">
                    <strong><?= $h($sw ? 'Hujapokea ujumbe?' : 'No email yet?') ?></strong>
                    <p><?= $h($sw ? 'Angalia Spam na Promotions, thibitisha tahajia ya barua pepe iliyotumika kusajili akaunti, kisha jaribu tena. Nambari ya simu pekee haiwezi kupokea kiungo hiki; tumia barua pepe iliyounganishwa na akaunti.' : 'Check Spam and Promotions, confirm the exact email used when creating the account, then try again. A phone number alone cannot receive this link; use the email attached to the account.') ?></p>
                    <a class="auth-claim-link" href="forgot_password.php"><?= $h($sw ? 'Jaribu anwani nyingine' : 'Try another email address') ?></a>
                </div>
            <?php endif; ?>

            <?php if (!$sent): ?>
                <?php if (!empty($formError)): ?><div class="login-error" role="alert"><?= $h($formError) ?></div><?php endif; ?>
                <form id="recoveryForm" method="post" action="forgot_password.php" class="login-form"><?= vayuma_csrf_field() ?>
                    <div class="login-field"><label for="recoveryEmail"><?= $h($sw ? 'Barua pepe' : 'Email address') ?></label><input id="recoveryEmail" name="email" type="email" inputmode="email" autocomplete="email" maxlength="190" required placeholder="<?= $h($sw ? 'Andika barua pepe iliyosajiliwa' : 'Enter your registered email address') ?>"><small class="recovery-field-help"><?= $h($sw ? 'Tumia barua pepe iliyounganishwa na akaunti. Akaunti za simu pekee haziwezi kurejeshwa kupitia kiungo cha barua pepe.' : 'Use the email attached to your account. Phone-only accounts cannot receive an email reset link.') ?></small></div>
                    <button id="recoverySubmit" type="submit"<?= $config === null ? ' disabled' : '' ?> class="login-button recovery-submit"><span><?= $h($sw ? 'Tuma kiungo cha kurejesha' : 'Send Reset Link') ?></span><i class="recovery-spinner" aria-hidden="true"></i></button>
                    <p class="recovery-wait" id="recoveryWait" role="status" aria-live="polite" hidden><?= $h($sw ? 'Tunakagua ombi lako kwa usalama…' : 'Securely checking your request…') ?></p>
                </form>
            <?php endif; ?>
            <p class="register-prompt"><a href="login.php"><?= $h($sw ? 'Rudi kwenye kuingia' : 'Back to sign in') ?></a></p>
        </section>
    </div>
</main>
<script>
(() => {
  const form = document.getElementById('recoveryForm');
  if (!form) return;
  form.addEventListener('submit', () => {
    const button = document.getElementById('recoverySubmit');
    const wait = document.getElementById('recoveryWait');
    if (button) { button.disabled = true; button.setAttribute('aria-busy', 'true'); button.classList.add('is-sending'); }
    if (wait) wait.hidden = false;
  });
})();
</script>
</body>
</html>
