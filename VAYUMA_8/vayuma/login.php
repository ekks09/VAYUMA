<?php

session_start();

require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/role_routes.php';
$platformHomeUrl = vayuma_platform_home_route();

/*
|--------------------------------------------------------------------------
| If already logged in, don't show login again
|--------------------------------------------------------------------------
*/

if (isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true) {
    header('Location: ' . $platformHomeUrl);
    exit;
}

?>

<!DOCTYPE<?php require_once __DIR__ . '/includes/svg_glyphs.php'; ?>
 html>
<html lang="<?= vayuma_html_lang() ?>">

<head>
    <?php require __DIR__ . '/includes/pwa.php'; ?>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0, interactive-widget=resizes-content"
    >

    <title>
        Login | VAYUMA
    </title>

    <link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
<link rel="stylesheet" href="frontend/css/components.css">
<link rel="stylesheet" href="frontend/css/components_addition.css?v=20261130-balance">
<link rel="stylesheet" href="frontend/css/layout.css">
<link rel="stylesheet" href="frontend/css/pages.css">
<link rel="stylesheet" href="assets/css/style.css?v=login-2">
    <link rel="stylesheet" href="frontend/css/elevate.css?v=3">
    <link rel="stylesheet" href="assets/css/signin.css?v=1">
    <link rel="stylesheet" href="assets/css/auth-premium.css?v=2">

</head>

<body class="login-body">
<?php vayuma_language_selector(); ?>

    <main class="login-page">

        <div class="login-card">

            <section class="login-brand" aria-label="VAYUMA TRIX AGRITECH INNOVATIONS KENYA">
                <a class="auth-brand-link" href="<?= htmlspecialchars($platformHomeUrl, ENT_QUOTES, 'UTF-8') ?>" aria-label="VAYUMA TRIX home">
                    <img
                        src="assets/images/brand/shield-source.png"
                        alt="VAYUMA TRIX"
                        class="login-brand-logo"
                    >
                </a>
                <p class="login-brand-kicker">VAYUMA TRIX AGRITECH INNOVATIONS KENYA</p>
                <h2><?= htmlspecialchars(t('login_brand_title'), ENT_QUOTES, 'UTF-8') ?></h2>
                <p class="login-brand-copy">
                    <?= htmlspecialchars(t('login_brand_copy'), ENT_QUOTES, 'UTF-8') ?>
                </p>
                <div class="login-brand-footer">
                    <span><?= htmlspecialchars(t('market_access'), ENT_QUOTES, 'UTF-8') ?></span>
                    <span><?= htmlspecialchars(t('farm_insights'), ENT_QUOTES, 'UTF-8') ?></span>
                    <span><?= htmlspecialchars(t('trusted_connections'), ENT_QUOTES, 'UTF-8') ?></span>
                </div>
            </section>

            <section class="login-content">
                <div class="login-header">
                    <div class="login-badge"><?= htmlspecialchars(t('member_sign_in'), ENT_QUOTES, 'UTF-8') ?></div>
                    <h1><?= htmlspecialchars(t('welcome_back'), ENT_QUOTES, 'UTF-8') ?></h1>
                    <p><?= htmlspecialchars(t('login_intro'), ENT_QUOTES, 'UTF-8') ?></p>
                </div>

                <?php if (($_GET['reset'] ?? '') === '1'): ?><div class="login-success" role="status"><?= htmlspecialchars(vayuma_lang_is_sw() ? 'Nenosiri limebadilishwa. Tafadhali ingia.' : 'Your password was changed. Please sign in.', ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
                <?php if (!empty($_SESSION['registration_success'])): unset($_SESSION['registration_success']); ?>
                    <div class="login-success" role="status"><?= htmlspecialchars(vayuma_lang_is_sw() ? 'Akaunti yako iko tayari. Ingia ili kuendelea.' : 'Your account is ready. Sign in to continue.', ENT_QUOTES, 'UTF-8') ?></div>
                <?php endif; ?>

                <?php if (!empty($_SESSION['claim_success'])): unset($_SESSION['claim_success']); ?>
                    <div class="login-success" role="status"><?= htmlspecialchars(vayuma_lang_is_sw() ? 'Akaunti yako imeunganishwa. Ingia ili kuwasha mpango wako.' : 'Your account is ready. Sign in to activate your plan.', ENT_QUOTES, 'UTF-8') ?></div>
                <?php endif; ?>
                <?php $registrationNoticeKey = (string)($_SESSION['registration_notice_key'] ?? ''); unset($_SESSION['registration_notice'], $_SESSION['registration_notice_key']); ?>
                <?php if ($registrationNoticeKey !== ''): ?>
                <div class="login-error" role="status" style="background:#E5F5E9;color:#176B3A;">
                    <?= htmlspecialchars(t($registrationNoticeKey), ENT_QUOTES, 'UTF-8') ?>
                </div>
                <?php endif; ?>
                <?php if (isset($_GET["error"])): ?>
                    <div class="login-error" role="alert">
                        <?php
                        $error = $_GET["error"];
                        if ($error === "invalid") {
                            echo htmlspecialchars(t("invalid_login"), ENT_QUOTES, "UTF-8");
                        } elseif ($error === "empty") {
                            echo htmlspecialchars(t("fill_required"), ENT_QUOTES, "UTF-8");
                        } elseif ($error === "deactivated") {
                            echo htmlspecialchars(t("account_deactivated"), ENT_QUOTES, "UTF-8");
                        } elseif ($error === "profile") {
                            echo htmlspecialchars(t("complete_profile"), ENT_QUOTES, "UTF-8");
                        } elseif ($error === "timeout") {
                            // 2026-12-13 session timeout (user request): say what
                            // happened and what to do next, in both languages.
                            // 2026-12-13 user order: no second factor anywhere at sign-in.
                            echo htmlspecialchars(vayuma_lang_is_sw()
                                ? 'Kipindi chako kimeisha kwa usalama (dakika 30 bila matumizi). Tafadhali ingia tena.'
                                : 'Your session timed out for security (30 minutes of inactivity). Please sign in again — we sign you out automatically to protect your farm data.', ENT_QUOTES, "UTF-8");
                        } elseif ($error === "session") {
                            echo htmlspecialchars(vayuma_lang_is_sw()
                                ? 'Kipindi chako kimefungwa kwa usalama (mfano: badiliko la nenosiri). Tafadhali ingia tena. Vifaa vingine vyote vilivyokuwa vimeingia vimetolewa.'
                                : 'For your security, we signed you out (for example after a password or account change). Please sign in again — other devices were signed out.', ENT_QUOTES, "UTF-8");
                        } else {
                            echo htmlspecialchars(t("login_failed"), ENT_QUOTES, "UTF-8");
                        }
                        ?>
                    </div>
                <?php endif; ?>

                <form action="auth/login.php" method="POST" class="login-form">
                    <div class="login-field">
                        <label for="loginIdentifier">
                            <?= htmlspecialchars(vayuma_lang_is_sw() ? 'Nambari ya simu' : 'Phone number', ENT_QUOTES, 'UTF-8') ?>
                        </label>
                        <input
                            type="tel"
                            id="loginIdentifier"
                            name="identifier"
                            autofocus
                            placeholder="<?= htmlspecialchars(vayuma_lang_is_sw() ? 'Weka nambari yako ya simu' : 'Enter your phone number', ENT_QUOTES, 'UTF-8') ?>"
                            autocomplete="username"
                            required
                        >
                    </div>

                    <div class="login-field">
                        <label for="loginPassword">
                            <?= htmlspecialchars(t('password'), ENT_QUOTES, 'UTF-8') ?>
                        </label>
                        <div class="password-wrapper">
                            <input
                                type="password"
                                name="password"
                                id="loginPassword"
                                placeholder="<?= htmlspecialchars(t('enter_password'), ENT_QUOTES, 'UTF-8') ?>"
                                autocomplete="current-password"
                                required
                            >
                            <button
                                type="button"
                                class="password-toggle"
                                aria-controls="loginPassword"
                                aria-label="<?= htmlspecialchars(t('show_password'), ENT_QUOTES, 'UTF-8') ?>"
                                aria-pressed="false"
                                onclick="togglePassword()"
                            >
                                <svg class="password-eye-show" viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>
                                <svg class="password-eye-hide" viewBox="0 0 24 24" aria-hidden="true" hidden><path d="m3 3 18 18"/><path d="M10.6 5.2A10.7 10.7 0 0 1 12 5c6.4 0 10 7 10 7a15.7 15.7 0 0 1-3.1 3.9M6.2 6.2C3.5 8 2 12 2 12s3.6 7 10 7c1.4 0 2.7-.4 3.8-.9"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>
                            </button>
                        </div>
                        <p class="login-forgot"><a class="password-help" href="forgot_password.php"><?= htmlspecialchars(t('forgot_password'), ENT_QUOTES, 'UTF-8') ?></a></p>
                    </div>

                    <button type="submit" class="login-button" data-busy-label="Signing in…">
                        <?= htmlspecialchars(t('sign_in'), ENT_QUOTES, 'UTF-8') ?>
                        <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                    </button>
                </form>

                <div class="login-create-account">
                    <div class="login-create-account__copy">
                        <strong><?= htmlspecialchars(vayuma_lang_is_sw() ? 'Mpya kwa VAYUMA?' : 'New to VAYUMA?', ENT_QUOTES, 'UTF-8') ?></strong>
                        <span><?= htmlspecialchars(vayuma_lang_is_sw() ? 'Fungua akaunti mpya au dai wasifu uliosajiliwa na wafanyakazi kwa msimbo wa mara moja.' : 'Create a new account, or claim a staff-onboarded profile with your phone number and National ID.', ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                    <a class="login-create-account__link" href="register.php"><?= htmlspecialchars(vayuma_lang_is_sw() ? 'Fungua Akaunti' : 'Create Account', ENT_QUOTES, 'UTF-8') ?></a>
                    <a class="login-create-account__link" data-claim-source="loginIdentifier" href="claim_account.php">
                        <?= htmlspecialchars(vayuma_lang_is_sw() ? 'Dai akaunti yako' : 'Claim your account', ENT_QUOTES, 'UTF-8') ?>
                        <svg class="vy-arrow" viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                    </a>
                </div>
                <div class="login-trust">
                    <?= vayuma_svg_glyph('lock') ?> <?= htmlspecialchars(t('secure_account'), ENT_QUOTES, 'UTF-8') ?>
                </div>
            </section>
        </div>

    </main>


<script>
const passwordToggleText = <?= json_encode([t('show_password'), t('hide_password')], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;

function togglePassword() {

    const password =
        document.getElementById("loginPassword");

    const button =
        document.querySelector(".password-toggle");

    const isVisible = password.type === "password";
    password.type = isVisible ? "text" : "password";
    button.setAttribute("aria-label", isVisible ? passwordToggleText[1] : passwordToggleText[0]);
    button.setAttribute("aria-pressed", isVisible ? "true" : "false");
    button.querySelector(".password-eye-show").hidden = isVisible;
    button.querySelector(".password-eye-hide").hidden = !isVisible;

}

</script>

<script>
// Open the page scrolled onto the sign-in card so the inputs (and the
// Claim VAYUMA account card directly below them) are what a first-time
// visitor sees immediately.
document.addEventListener('DOMContentLoaded', function () {
    var card = document.querySelector('.login-card');
    var id = document.getElementById('loginIdentifier');
    if (card) {
        // Never centre-scroll: it clips the welcome header on short screens.
        // Only scroll when the card starts below the fold.
        // 2026-12-12 T23 (user: inputs were below the fold with no auto-scroll):
        // trigger whenever the identifier input sits below 55% of the fold (the
        // old 85% card threshold missed the common case), and re-check after
        // full load so late layout shifts cannot strand the form off-screen.
        var scrollToInputs = function () {
            var target = document.getElementById('loginIdentifier') || card;
            var top = target.getBoundingClientRect().top;
            if (top > window.innerHeight * 0.55) {
                window.scrollTo({ top: Math.max(0, window.scrollY + top - 12), behavior: 'auto' });
            }
        };
        scrollToInputs();
        window.addEventListener('load', scrollToInputs, { once: true });
    }
    if (id && !id.value) {
        try { id.focus({ preventScroll: true }); } catch (e) { id.focus(); }
    }
});
</script>

<script src="assets/js/claim-phone.js?v=1" defer></script>
</body>

</html>