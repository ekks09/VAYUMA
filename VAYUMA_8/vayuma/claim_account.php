<?php
/**
 * VAYUMA — Claim your staff-onboarded account (step 1 of 2).
 *
 * Accounts are created only through the Staff Access portal. A staff member
 * records the person's phone number and National ID; here the person proves
 * the record is theirs by entering those same two details. When they match,
 * the next step (register.php) lets them register the email address and
 * password they will sign in with, verified by an email OTP.
 *
 * No SMS is sent and nothing is created on this step.
 */
session_start();
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/onboarding_policy.php';
require_once __DIR__ . '/includes/login_identity.php';
require_once __DIR__ . '/includes/farmer_identity.php';
require_once __DIR__ . '/includes/onboarding_config.php';
require_once __DIR__ . '/includes/claim_registration.php';
if (($_SESSION['logged_in'] ?? false) === true) { header('Location: dashboard.php'); exit; }

$enabled = vayuma_onboarding_claim_enabled();
$error = ''; $phoneValue = '';
// A verified claim from a previous step: offer to continue to sign-in setup.
$hasPending = false;
$pending = $_SESSION['claim_pending'] ?? null;
$hasPending = is_array($pending) && (int)($pending['record_id'] ?? 0) > 0
    && (time() - (int)($pending['created_at'] ?? 0)) <= VAYUMA_CLAIM_SESSION_TTL;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if (!$enabled) { http_response_code(503); $error = 'Account claiming is not available yet.'; }
    elseif (!vayuma_csrf_valid()) { http_response_code(403); $error = 'Your session expired. Refresh and try again.'; }
    elseif ($action === 'claim_account') {
        $phoneValue = is_string($_POST['phone'] ?? null) ? trim($_POST['phone']) : '';
        $farmerId = is_string($_POST['farmer_id'] ?? null) ? vayuma_farmer_id_normalize(trim($_POST['farmer_id'])) : '';
        $phone = vayuma_onboarding_phone($phoneValue);
        if ($phone === null || !vayuma_farmer_id_valid($farmerId)) $error = 'Unable to verify these details. Check your National ID and phone number or contact staff.';
        else {
            require_once __DIR__ . '/config/db.php';
            require_once __DIR__ . '/includes/onboarding_lock.php';
            $transaction = false;
            try {
                if (!$conn->begin_transaction()) throw new RuntimeException('Claim unavailable');
                $transaction = true;
                vayuma_onboarding_lock_phone($conn, $phone);
                // The staff record is the source of truth for name, role and
                // identity. Any recorded stakeholder category can be claimed;
                // verification compares the National ID staff stored.
                $stmt = $conn->prepare('SELECT id, full_name, farmer_id, farmer_id_ciphertext, claim_attempts, claimed_by_user_id FROM onboarding_records WHERE phone_identity=? LIMIT 1 FOR UPDATE');
                if (!$stmt) throw new RuntimeException('Claim lookup unavailable');
                $stmt->bind_param('s', $phone);
                if (!$stmt->execute()) throw new RuntimeException('Claim lookup unavailable');
                $record = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                $storedId = trim((string)($record['farmer_id'] ?? ''));
                if ($storedId === '' && $record && !empty($record['farmer_id_ciphertext']) && vayuma_onboarding_id_key_configured()) {
                    try { $storedId = vayuma_farmer_id_decrypt($record['farmer_id_ciphertext']); } catch (Throwable $legacyIdError) { $storedId = ''; }
                }
                $valid = $record
                    && $record['claimed_by_user_id'] === null
                    && (int)$record['claim_attempts'] < 5
                    && $storedId !== ''
                    && hash_equals($storedId, $farmerId);
                unset($storedId, $farmerId);

                if (!$valid) {
                    if ($record && $record['claimed_by_user_id'] === null && (int)$record['claim_attempts'] < 5) {
                        $id = (int)$record['id'];
                        $stmt = $conn->prepare('UPDATE onboarding_records SET claim_attempts=claim_attempts+1 WHERE id=?');
                        if (!$stmt) throw new RuntimeException('Claim attempt unavailable');
                        $stmt->bind_param('i', $id);
                        if (!$stmt->execute()) throw new RuntimeException('Claim attempt unavailable');
                        $stmt->close();
                    }
                    if (!$conn->commit()) throw new RuntimeException('Claim commit unavailable');
                    $transaction = false;
                    $error = 'Unable to verify these details. Check your National ID and phone number or contact staff.';
                } else {
                    $recordId = (int)$record['id'];
                    if (!$conn->commit()) throw new RuntimeException('Claim commit failed');
                    $transaction = false;
                    // Verified: the next screen registers the sign-in email and
                    // password for this record. Nothing is created yet.
                    vayuma_claim_pending_start($recordId);
                    header('Location: register.php');
                    exit;
                }
            } catch (Throwable $e) {
                if ($transaction) { try { $conn->rollback(); } catch (Throwable $ignored) {} }
                error_log('VAYUMA account claim verification unavailable.');
                http_response_code(503);
                $error = 'Unable to verify right now. Please try again later.';
            }
        }
    } else {
        http_response_code(400);
        $error = 'Choose a valid claim step and try again.';
    }
}

$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$sw = vayuma_lang_is_sw();
$tr = static fn($en,$kiswahili) => $sw ? $kiswahili : $en;
?><!doctype html>
<html lang="<?= $h($current_language) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
<title>Claim account | VAYUMA TRIX</title>
<link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
<link rel="stylesheet" href="assets/css/vayuma-ui.css?v=4">
<link rel="stylesheet" href="assets/css/style.css?v=login-2">
<link rel="stylesheet" href="assets/css/premium-craft.css?v=2">
<link rel="stylesheet" href="frontend/css/onboarding.css?v=19">
<link rel="stylesheet" href="assets/css/flow.css?v=1">
<?php require __DIR__ . '/includes/pwa.php'; ?>
</head>
<body class="va-dark-forms">
<?php vayuma_language_selector(); ?>
<main class="onboard">
  <header class="onboard-header"><div><a href="login.php"><svg class="vy-arrow vy-arrow--back" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M19 12H5M11 6l-6 6 6 6"/></svg><?= $h($tr('Sign in','Ingia')) ?></a><h1><?= $h($tr('Claim your VAYUMA account','Unganisha akaunti yako ya VAYUMA')) ?></h1></div></header>
  <section class="onboard-card">
    <?php require_once __DIR__ . '/includes/flow_steps.php'; ?><?= vayuma_flow_install_chip() ?><?= vayuma_flow_steps('claim') ?>
    <p><?= $h($tr('Accounts are created through VAYUMA staff onboarding. Enter the National ID and phone number recorded by staff to verify it is you. No SMS code is sent.','Akaunti hufunguliwa kupitia usajili wa wafanyakazi wa VAYUMA. Weka nambari ya kitambulisho na simu iliyorekodiwa na mfanyakazi kuthibitisha ni wewe. Hakuna msimbo wa SMS unaotumwa.')) ?></p>
    <p class="onboard-note"><?= $h($tr('After your details match, you will register the email address and password for signing in. You can sign in right away — no email code is required. A claim does not activate a subscription — you do that after signing in.','Baada ya taarifa zako kulingana, utasajili anwani ya barua pepe na nenosiri la kuingia. Unaweza kuingia mara moja — hakuna msimbo wa barua pepe. Kuunganisha hakuwashi usajili — hufanya hivyo baada ya kuingia.')) ?></p>
    <?php if (!$enabled): ?><p class="onboard-error" role="status"><?= $h($tr('Account claiming is not available yet.','Kuunganisha akaunti bado hakupatikani.')) ?></p>
    <?php endif; ?>
    <?php if ($error !== ''): ?><p class="onboard-error" role="alert"><?= $h($error) ?></p><?php endif; ?>

    <form method="post" action="claim_account.php">
      <?= vayuma_csrf_field() ?>
      <input type="hidden" name="action" value="claim_account">
      <div class="onboard-grid">
        <label><?= $h($tr('National ID number','Nambari ya kitambulisho')) ?><input type="text" name="farmer_id" inputmode="numeric" minlength="5" maxlength="30" autocomplete="off" required><small><?= $h($tr('Spaces and dashes are okay.','Mistari na nafasi zinakubalika.')) ?></small></label>
        <label><?= $h($tr('Phone number','Nambari ya simu')) ?><input type="tel" id="claim-phone" name="phone" inputmode="tel" autocomplete="tel" required value="<?= $h($phoneValue) ?>"></label>
      </div>
      <p><?= $h($tr('Five incorrect attempts lock this claim. Contact staff if your details need correcting or the claim is locked.','Majaribio matano yasiyo sahihi hufunga dai hili. Wasiliana na wafanyakazi kurekebisha taarifa au kufungua dai.')) ?></p>
      <button type="submit" <?= $enabled ? '' : 'disabled' ?>><?= $h($tr('Verify my details','Thibitisha taarifa zangu')) ?></button>
    </form>
    <?php if ($hasPending): ?><p class="onboard-note" role="status"><?= $h($tr('Your details are already verified. Continue to register the email address and password for signing in.','Taarifa zako zimethibitishwa tayari. Endelea kusajili anwani ya barua pepe na nenosiri la kuingia.')) ?> <a href="register.php"><?= $h($tr('Register email and password','Sajili barua pepe na nenosiri')) ?></a></p><?php endif; ?>
    <p class="onboard-note"><a href="login.php"><?= $h($tr('Back to sign in','Rudi kuingia')) ?></a></p>
  </section>
</main>
<script src="assets/js/claim-phone.js?v=1" defer></script>
</body>
</html>
