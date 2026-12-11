<?php
/**
 * VAYUMA — Register your sign-in (step 2 of claiming a staff-onboarded account).
 *
 * Self-service account creation no longer exists. This screen is only
 * reachable after claim_account.php matched the person's National ID and phone
 * number to a staff onboarding record. Here the person registers the email
 * address and password they will use when signing in; the email is verified
 * with a one-time code sent by Brevo (verify_otp.php) before the account is
 * created and linked to the staff record.
 */
session_start();
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/onboarding_config.php';
require_once __DIR__ . '/includes/claim_registration.php';

if (($_SESSION['logged_in'] ?? false) === true) { header('Location: dashboard.php'); exit; }

$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$sw = vayuma_lang_is_sw();
$tr = static fn($en, $kiswahili) => $sw ? $kiswahili : $en;

$error = (string)($_SESSION['register_error'] ?? ''); unset($_SESSION['register_error']);
$emailValue = (string)($_SESSION['register_email'] ?? ''); unset($_SESSION['register_email']);
if ($sw) {
    $registerErrorTranslations = [
        'Your session expired. Refresh the form and try again.' => 'Muda wa kikao chako umekwisha. Pakia upya fomu na ujaribu tena.',
        'Please fill in all required fields.' => 'Tafadhali jaza sehemu zote zinazohitajika.',
        'Please enter a valid email address.' => 'Tafadhali weka anwani sahihi ya barua pepe.',
        'Password must be between 8 and 72 bytes.' => 'Nenosiri lazima liwe kati ya baiti 8 na 72.',
        'Passwords do not match.' => 'Manenosiri hayalingani.',
        'You must accept the Terms of Service and Privacy Policy.' => 'Lazima ukubali Masharti ya Huduma na Sera ya Faragha.',
        'That phone number or email is already in use.' => 'Nambari hiyo ya simu au barua pepe tayari inatumika.',
        'Unable to create your account. Please sign in or try again later.' => 'Imeshindikana kufungua akaunti. Ingia au ujaribu tena baadaye.',
        'Unable to create your account. Please try again.' => 'Imeshindikana kufungua akaunti yako. Tafadhali jaribu tena.',
    ];
    $error = $registerErrorTranslations[$error] ?? $error;
}

$record = null; $recordError = false;
try {
    $vayumaDbReadinessProbe = true;
    require_once __DIR__ . '/config/db.php';
    $record = vayuma_claim_pending_record($conn);
} catch (Throwable $e) {
    $recordError = true;
    error_log('VAYUMA claim registration lookup unavailable.');
}
?><!DOCTYPE html>
<html lang="<?= vayuma_html_lang() ?>">
<head>
    <?php require __DIR__ . '/includes/pwa.php'; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, interactive-widget=resizes-content">
    <meta name="description" content="Register your VAYUMA TRIX sign-in for your staff-onboarded account.">
    <title>Set up sign-in | VAYUMA TRIX</title>
    <link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
    <link rel="stylesheet" href="frontend/css/components.css">
    <link rel="stylesheet" href="frontend/css/components_addition.css?v=20261130-balance">
    <link rel="stylesheet" href="frontend/css/layout.css">
    <link rel="stylesheet" href="frontend/css/pages.css">
    <link rel="stylesheet" href="assets/css/style.css?v=register-2">
    <link rel="stylesheet" href="assets/css/auth-premium.css?v=2">
    <link rel="stylesheet" href="assets/css/flow.css?v=1">
</head>
<body class="register-body">
<?php vayuma_language_selector(); ?>
<main class="register-page">
    <div class="register-card">
        <section class="register-brand">
            <a class="auth-brand-link" href="welcome.php" aria-label="VAYUMA TRIX home">
                <img src="assets/images/brand/shield-source.png" alt="VAYUMA TRIX" class="register-logo">
            </a>
            <h1>VAYUMA TRIX</h1>
            <h2>AGRITECH INNOVATIONS KENYA</h2>
            <p><?= $h($tr('Your account starts with staff onboarding. Register your sign-in to continue.','Akaunti yako huanza na usajili wa wafanyakazi. Sajili kuingia kwako ili kuendelea.')) ?></p>
            <div class="brand-line"></div>
            <div class="brand-message">
                <span><svg class="va-icon" width="24" height="24"><use href="frontend/images/icons.svg?v=20261202#va-icon-crops"/></svg></span>
                <p><?= $h($tr('One account for your farm workspace, markets and agricultural services.','Akaunti moja kwa eneo lako la kazi, masoko na huduma za kilimo.')) ?></p>
            </div>
        </section>

        <section class="register-form-section">
            <?php require_once __DIR__ . '/includes/flow_steps.php'; ?><?= vayuma_flow_install_chip() ?><?= vayuma_flow_steps('register') ?>
            <div class="form-header">
                <span class="form-badge"><?= $h($tr('CLAIM · STEP 2 OF 2','DAI · HATUA 2 KATIKA 2')) ?></span>
                <h2><?= $h($tr('Register your email and password','Sajili barua pepe na nenosiri lako')) ?></h2>
                <p><?= $h($tr('These are the details you will use when signing in. A 6-digit verification code is sent to your email before the account is created.','Haya ndiyo maelezo utakayotumia ukiingia. Msimbo wa tarakimu 6 wa uthibitisho hutumwa kwa barua pepe yako kabla ya akaunti kuundwa.')) ?></p>
            </div>

            <?php if ($recordError): ?>
                <div class="form-alert" role="alert"><?= $h($tr('Your sign-in setup is temporarily unavailable. Please try again shortly.','Usanidi wa kuingia wako haupatikani kwa sasa. Tafadhali jaribu tena baadaye.')) ?></div>
            <?php elseif (!$record): ?>
                <div class="form-alert" role="alert"><?= $h($tr('First verify your National ID and phone number with the details recorded by staff.','Kwanza thibitisha nambari ya kitambulisho na simu yako kulingana na taarifa zilizorekodiwa na wafanyakazi.')) ?></div>
                <p><a class="login-button" href="claim_account.php"><?= $h($tr('Go to account claiming','Nenda kudai akaunti')) ?></a></p>
            <?php else: ?>
                <div class="login-success" role="status">
                    <?= $h($tr('Verified: ', 'Imethibitishwa: ')) ?><strong><?= $h($record['full_name']) ?></strong>
                    · <?= $h($tr('Phone', 'Simu')) ?> <?= $h($record['phone_identity']) ?>
                </div>
                <?php if ($error !== ''): ?>
                    <div class="form-alert" role="alert"><?= $h($error) ?></div>
                <?php endif; ?>

                <form action="auth/register_process.php" method="POST" id="registrationForm" novalidate>
                    <?= vayuma_csrf_field() ?>

                    <div class="input-group">
                        <label for="email"><?= $h($tr('Email address','Barua pepe')) ?></label>
                        <div class="input-wrapper">
                            <span class="input-icon"><svg class="va-icon" aria-hidden="true" focusable="false"><use href="frontend/images/icons.svg?v=auth-icons-1#va-icon-email"/></svg></span>
                            <input type="email" id="email" name="email" placeholder="you@example.com" autocomplete="email" maxlength="190" required value="<?= $h($emailValue) ?>">
                        </div>
                        <small><?= $h($tr('Your verification code and account messages are sent here.','Msimbo wako wa uthibitisho na ujumbe wa akaunti hutumwa hapa.')) ?></small>
                    </div>

                    <div class="input-group">
                        <label for="password"><?= $h($tr('Choose password','Chagua nenosiri')) ?></label>
                        <div class="input-wrapper">
                            <span class="input-icon"><svg class="va-icon" aria-hidden="true" focusable="false"><use href="frontend/images/icons.svg?v=auth-icons-1#va-icon-lock"/></svg></span>
                            <input type="password" id="password" name="password" placeholder="<?= $h($tr('Create a password','Tengeneza nenosiri')) ?>" autocomplete="new-password" minlength="8" maxlength="72" required>
                            <button type="button" class="password-toggle" onclick="togglePassword('password', this)" aria-label="<?= $h($tr('Show password','Onyesha nenosiri')) ?>" aria-pressed="false">
                                <svg class="password-eye-show" viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>
                                <svg class="password-eye-hide" viewBox="0 0 24 24" aria-hidden="true" hidden><path d="m3 3 18 18"/><path d="M10.6 5.2A10.7 10.7 0 0 1 12 5c6.4 0 10 7 10 7a15.7 15.7 0 0 1-3.1 3.9M6.2 6.2C3.5 8 2 10 2 12s3.6 7 10 7c1.4 0 2.7-.4 3.8-.9"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>
                            </button>
                        </div>
                        <small><?= $h($tr('At least 8 characters.','Angalau herufi 8.')) ?></small>
                    </div>

                    <div class="input-group">
                        <label for="confirm_password"><?= $h($tr('Confirm password','Thibitisha nenosiri')) ?></label>
                        <div class="input-wrapper">
                            <span class="input-icon"><svg class="va-icon" aria-hidden="true" focusable="false"><use href="frontend/images/icons.svg?v=auth-icons-1#va-icon-lock"/></svg></span>
                            <input type="password" id="confirm_password" name="confirm_password" autocomplete="new-password" minlength="8" maxlength="72" required>
                        </div>
                    </div>

                    <div class="input-group">
                        <label class="checkbox-label" for="terms" style="display:flex;gap:8px;align-items:flex-start;">
                            <input type="checkbox" id="terms" name="terms" value="yes" required>
                            <span><?= $h($tr('I accept the Terms of Service and Privacy Policy.','Ninakubali Masharti ya Huduma na Sera ya Faragha.')) ?></span>
                        </label>
                    </div>

                    <button type="submit" class="login-button" data-busy-label="Creating account…">
                        <?= $h($tr('Create my sign-in','Tengeneza kuingia kwangu')) ?>
                        <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                    </button>
                </form>
                <p class="register-prompt"><a href="claim_account.php"><?= $h($tr('Use different details','Tumia taarifa tofauti')) ?></a> · <a href="login.php"><?= $h($tr('Back to sign in','Rudi kuingia')) ?></a></p>
            <?php endif; ?>
        </section>
    </div>
</main>
<script>
function togglePassword(fieldId, button) {
    const input = document.getElementById(fieldId);
    const isVisible = input.type === 'password';
    input.type = isVisible ? 'text' : 'password';
    button.setAttribute('aria-pressed', isVisible ? 'true' : 'false');
    button.querySelector('.password-eye-show').hidden = isVisible;
    button.querySelector('.password-eye-hide').hidden = !isVisible;
}
</script>
</body>
</html>
