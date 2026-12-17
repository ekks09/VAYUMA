<?php
/** Standard self-service Create Account page. Claim setup is a distinct,
 * session-gated mode reached only after the staff onboarding record is verified using the phone number and National ID.
 */
session_start();
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/onboarding_config.php';
require_once __DIR__ . '/includes/claim_registration.php';

if (($_SESSION['logged_in'] ?? false) === true) { header('Location: dashboard.php'); exit; }
$claimMode = (string)($_GET['flow'] ?? '') === 'claim';
$claimRecord = null;
if ($claimMode) {
    try {
        require_once __DIR__ . '/config/db.php';
        $claimRecord = vayuma_claim_pending_record($conn);
    } catch (Throwable $e) {
        error_log('VAYUMA verified claim session unavailable.');
    }
    if (!$claimRecord || !vayuma_onboarding_claim_enabled()) {
        unset($_SESSION['claim_pending'], $_SESSION['claim_register']);
        header('Location: claim_account.php?step=expired'); exit;
    }
}

$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$sw = vayuma_lang_is_sw();
$tr = static fn($en, $kiswahili) => $sw ? $kiswahili : $en;
$errorFlow = (string)($_SESSION['register_error_flow'] ?? 'self');
$error = $errorFlow === ($claimMode ? 'claim' : 'self') ? (string)($_SESSION['register_error'] ?? '') : '';
unset($_SESSION['register_error'], $_SESSION['register_error_flow']);
$emailValue = (string)($_SESSION['register_email'] ?? '');
$nameValue = (string)($_SESSION['register_full_name'] ?? '');
$phoneValue = (string)($_SESSION['register_phone'] ?? '');
$categoryValue = (string)($_SESSION['register_category'] ?? 'farmer');
if (!in_array($categoryValue, ['farmer', 'extension_officer'], true)) $categoryValue = 'farmer';
unset($_SESSION['register_email'], $_SESSION['register_full_name'], $_SESSION['register_phone'], $_SESSION['register_category']);
$errorTranslations = [
 'Your session expired. Refresh the form and try again.' => 'Muda wa kikao chako umekwisha. Pakia upya fomu na ujaribu tena.',
 'Please fill in all required fields.' => 'Tafadhali jaza sehemu zote zinazohitajika.',
 'Please enter a valid email address.' => 'Tafadhali weka anwani sahihi ya barua pepe.',
 'Please enter a valid Kenyan phone number.' => 'Tafadhali weka nambari sahihi ya simu ya Kenya.',
 'Enter your name (2–100 characters).' => 'Weka jina lako (herufi 2–100).',
 'Password must be between 8 and 72 bytes.' => 'Nenosiri lazima liwe kati ya baiti 8 na 72.',
 'Passwords do not match.' => 'Manenosiri hayalingani.',
 'You must accept the Terms of Service and Privacy Policy.' => 'Lazima ukubali Masharti ya Huduma na Sera ya Faragha.',
 'We could not create an account with those details. If VAYUMA staff already onboarded you, use Claim Account with the phone number and National ID recorded by staff. If you already have sign-in details, log in or reset your password.' => 'Hatukuweza kufungua akaunti kwa taarifa hizo. Ikiwa mfanyakazi wa VAYUMA alikusajili, tumia Dai Akaunti kwa msimbo wako wa mara moja. Ikiwa tayari una taarifa za kuingia, ingia au weka upya nenosiri.',
 'Unable to create your account. Please try again later.' => 'Imeshindikana kufungua akaunti. Tafadhali jaribu tena baadaye.',
 'Unable to create your account. Please try again.' => 'Imeshindikana kufungua akaunti yako. Tafadhali jaribu tena.',
 'Too many registration attempts. Please try again later.' => 'Majaribio mengi ya usajili. Tafadhali jaribu tena baadaye.',
 'Claim verification expired. Start again from Claim Account.' => 'Uthibitisho wa kudai umeisha. Anza tena kupitia Dai Akaunti.',
];
if ($sw) $error = $errorTranslations[$error] ?? $error;
?><!doctype html>
<html lang="<?= vayuma_html_lang() ?>">
<head>
  <?php require __DIR__ . '/includes/pwa.php'; ?>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
  <meta name="description" content="Create a VAYUMA TRIX account or finish setting up a verified staff-onboarded account.">
  <title><?= $h($claimMode ? $tr('Finish account setup','Kamilisha usanidi wa akaunti') : $tr('Create Account','Fungua akaunti')) ?> | VAYUMA TRIX</title>
  <link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
  <link rel="stylesheet" href="frontend/css/components.css">
  <link rel="stylesheet" href="frontend/css/components_addition.css?v=20261130-balance">
  <link rel="stylesheet" href="frontend/css/layout.css">
  <link rel="stylesheet" href="frontend/css/pages.css">
  <link rel="stylesheet" href="assets/css/style.css?v=register-3">
  <link rel="stylesheet" href="assets/css/auth-premium.css?v=3">
  <link rel="stylesheet" href="assets/css/flow.css?v=1">
<style>
.account-category { display: grid; gap: 10px; min-width: 0; margin: 0 0 16px; padding: 14px 16px; border: 1px solid #d5e9db; border-radius: 14px; }
.account-category legend { padding: 0 6px; color: #173d2a; font-weight: 800; }
.account-category__help, .account-category__more { margin: 0; color: #69786e; font-size: 13px; line-height: 1.5; }
.account-category__option { display: flex; align-items: flex-start; gap: 12px; padding: 12px; border: 1px solid #d5e9db; border-radius: 12px; background: #fff; cursor: pointer; }
.account-category__option:hover { border-color: #087d42; }
.account-category__option:has(input:checked) { border-color: #087d42; background: #f2fbf5; box-shadow: inset 0 0 0 1px #087d42; }
.account-category__option input { margin-top: 4px; accent-color: #087d42; }
.account-category__copy { display: grid; gap: 3px; min-width: 0; }
.account-category__copy strong { color: #173d2a; }
.account-category__copy small { color: #55685c; font-size: 12.5px; line-height: 1.45; }
.account-category__rank { display: inline-grid; place-items: center; width: 22px; height: 22px; margin-right: 6px; border-radius: 50%; background: #e5f5e9; color: #087d42; font-size: 12px; font-weight: 800; vertical-align: middle; }
</style>
</head>
<body class="register-body">
<?php vayuma_language_selector(); ?>
<main class="register-page">
 <div class="register-card">
  <section class="register-brand">
   <a class="auth-brand-link" href="welcome.php" aria-label="VAYUMA TRIX home"><img src="assets/images/brand/shield-source.png" alt="VAYUMA TRIX" class="register-logo"></a>
   <h1>VAYUMA TRIX</h1><h2>AGRITECH INNOVATIONS KENYA</h2>
   <p><?= $h($tr('One secure account for your farm workspace, markets and agricultural services.','Akaunti moja salama kwa eneo lako la kazi, masoko na huduma za kilimo.')) ?></p>
   <div class="brand-line"></div>
   <div class="brand-message"><span aria-hidden="true">🌱</span><p><?= $h($tr('Create your account in a few simple steps.','Fungua akaunti yako kwa hatua chache rahisi.')) ?></p></div>
  </section>
  <section class="register-form-section">
   <?php if ($claimMode): ?><?php require_once __DIR__ . '/includes/flow_steps.php'; ?><?= vayuma_flow_install_chip() ?><?= vayuma_flow_steps('register') ?><?php endif; ?>
   <div class="form-header">
    <span class="form-badge"><?= $h($claimMode ? $tr('VERIFIED CLAIM','DAI IMETHIBITISHWA') : $tr('NEW ACCOUNT','AKAUNTI MPYA')) ?></span>
    <h2><?= $h($claimMode ? $tr('Finish setting up your sign-in','Kamilisha usanidi wa kuingia') : $tr('Create your VAYUMA account','Fungua akaunti yako ya VAYUMA')) ?></h2>
    <p><?= $h($claimMode ? $tr('Your staff onboarding record was verified using your phone number and National ID. Choose a sign-in password to finish setting up your account. Email is optional. No staff profile details are shown here.','Rekodi ya usajili wa mfanyakazi imethibitishwa kwa simu na kitambulisho cha taifa. Chagua nenosiri la kuingia ili kukamilisha akaunti yako. Barua pepe si lazima. Hatuonyeshi taarifa za wasifu wa wafanyakazi hapa.') : $tr('Enter your name, phone and a password. Email is optional. If VAYUMA staff already onboarded you, use Claim Account with the phone number and National ID recorded during onboarding.','Weka jina, simu na nenosiri. Barua pepe si lazima. Ikiwa mfanyakazi wa VAYUMA alikusajili, tumia Dai Akaunti kwa simu na kitambulisho cha taifa kilichorekodiwa.')) ?></p>
   </div>
   <?php if ($error !== ''): ?><div class="form-alert" role="alert"><?= $h($error) ?></div><?php endif; ?>
   <form action="auth/register_process.php" method="post" id="registrationForm" class="login-form" autocomplete="on">
    <?= vayuma_csrf_field() ?>
    <input type="hidden" name="registration_mode" value="<?= $claimMode ? 'claim' : 'self' ?>">
    <?php if (!$claimMode): ?>
    <fieldset class="account-category" aria-describedby="account-category-help">
     <legend><?= $h($tr('Choose your account category','Chagua aina ya akaunti yako')) ?></legend>
     <p id="account-category-help" class="account-category__help"><?= $h($tr('Most people join as farmers. Agricultural extension officers choose the second option.','Wakulima wengi hujiunga kama wakulima. Maafisa wa ugani wa kilimo huchagua chaguo la pili.')) ?></p>
     <label class="account-category__option">
      <input type="radio" name="account_category" value="farmer" <?= $categoryValue === 'farmer' ? 'checked' : '' ?>>
      <span class="account-category__copy"><strong><span class="account-category__rank" aria-hidden="true">1</span><?= $h($tr('Farmer','Mkulima')) ?></strong><small><?= $h($tr('Plan, grow, monitor and sell your produce.','Panga, lima, fuatilia na uuze mazao yako.')) ?></small></span>
     </label>
     <label class="account-category__option">
      <input type="radio" name="account_category" value="extension_officer" <?= $categoryValue === 'extension_officer' ? 'checked' : '' ?>>
      <span class="account-category__copy"><strong><span class="account-category__rank" aria-hidden="true">2</span><?= $h($tr('Agricultural Extension Officer','Afisa Ugani wa Kilimo')) ?></strong><small><?= $h($tr('Professional guidance, field visits and advisory reports for farmers.','Ushauri wa kitaalamu, ziara za shambani na ripoti za ushauri kwa wakulima.')) ?></small></span>
     </label>
     <p class="account-category__more"><?= $h($tr('Buyers, cooperatives, institutions and other categories can be chosen after you sign in.','Wanunuzi, ushirika, taasisi na kategoria nyingine zinaweza kuchaguliwa baada ya kuingia.')) ?></p>
    </fieldset>
    <?php endif; ?>
    <?php if (!$claimMode): ?>
    <div class="input-group"><label for="full_name"><?= $h($tr('Full name','Jina kamili')) ?></label><div class="input-wrapper"><input id="full_name" name="full_name" type="text" autocomplete="name" minlength="2" maxlength="100" required value="<?= $h($nameValue) ?>"></div></div>
    <div class="input-group"><label for="phone"><?= $h($tr('Phone number','Nambari ya simu')) ?></label><div class="input-wrapper"><input id="phone" name="phone" type="tel" inputmode="tel" autocomplete="tel" maxlength="24" required value="<?= $h($phoneValue) ?>"></div><small><?= $h($tr('Use a Kenyan mobile number you can access.','Tumia nambari ya simu ya Kenya unayoweza kutumia.')) ?></small></div>
    <?php endif; ?>
    <div class="input-group"><label for="email"><?= $h($tr('Email address (optional)','Barua pepe (si lazima)')) ?></label><div class="input-wrapper"><input id="email" name="email" type="email" inputmode="email" autocomplete="email" maxlength="190" placeholder="you@example.com" value="<?= $h($emailValue) ?>"></div><small><?= $h($tr('Optional. We never send verification codes.','Si lazima. Hatutumi misimbo ya uthibitisho.')) ?></small></div>
    <div class="input-group"><label for="password"><?= $h($tr('Password','Nenosiri')) ?></label><div class="input-wrapper"><input id="password" name="password" type="password" autocomplete="new-password" minlength="8" maxlength="72" required></div><small><?= $h($tr('At least 8 characters.','Angalau herufi 8.')) ?></small></div>
    <div class="input-group"><label for="confirm_password"><?= $h($tr('Confirm password','Thibitisha nenosiri')) ?></label><div class="input-wrapper"><input id="confirm_password" name="confirm_password" type="password" autocomplete="new-password" minlength="8" maxlength="72" required></div><small id="password-match" role="status"></small></div>
    <div class="input-group"><label class="checkbox-label" for="terms"><input type="checkbox" id="terms" name="terms" value="yes" required><span><?= $h($tr('I accept the Terms of Service and Privacy Policy.','Ninakubali Masharti ya Huduma na Sera ya Faragha.')) ?></span></label></div>
    <button type="submit" class="login-button" data-busy-label="Creating account…"><?= $h($claimMode ? $tr('Create my sign-in','Fungua akaunti yangu') : $tr('Create Account','Fungua akaunti')) ?></button>
   </form>
   <nav class="register-auth-links" aria-label="<?= $h($tr('Other account options','Chaguo nyingine za akaunti')) ?>">
    <a class="register-auth-links__login" href="login.php"><?= $h($tr('Already have an account? Log in','Tayari una akaunti? Ingia')) ?></a>
    <?php if (!$claimMode): ?><a href="claim_account.php"><?= $h($tr('Claim Account','Dai akaunti')) ?></a><?php else: ?><a href="claim_account.php"><?= $h($tr('Restart Claim Account','Anza upya kudai akaunti')) ?></a><?php endif; ?>
   </nav>
  </section>
 </div>
</main>
<script>
(() => {
 const form=document.getElementById('registrationForm');
 const password=document.getElementById('password');
 const confirm=document.getElementById('confirm_password');
 const status=document.getElementById('password-match');
 if(!form||!password||!confirm)return;
 const check=()=>{ confirm.setCustomValidity(confirm.value && confirm.value!==password.value ? 'Passwords do not match.' : ''); if(status)status.textContent=confirm.validationMessage; };
 password.addEventListener('input',check); confirm.addEventListener('input',check);
 form.addEventListener('submit',event=>{check();if(!form.checkValidity()){event.preventDefault();form.reportValidity();}});
})();
</script>
</body>
</html>
