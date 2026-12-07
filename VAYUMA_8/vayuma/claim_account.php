<?php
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
if (($_SESSION['logged_in'] ?? false) === true) { header('Location: dashboard.php'); exit; }

$enabled = vayuma_onboarding_claim_enabled();
$idKeyReady = vayuma_onboarding_id_key_configured();
$error = ''; $phoneValue = ''; $emailValue = '';
unset($_SESSION['claim_pending_record_id'], $_SESSION['claim_pending_phone']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if (!$enabled) { http_response_code(503); $error = 'Account claiming is not available yet.'; }
    elseif (!$idKeyReady) { http_response_code(503); $error = 'Account claiming is unavailable until the farmer ID encryption key is configured. Contact an administrator.'; }
    elseif (!vayuma_csrf_valid()) { http_response_code(403); $error = 'Your session expired. Refresh and try again.'; }
    elseif ($action === 'claim_account') {
        $phoneValue = is_string($_POST['phone'] ?? null) ? trim($_POST['phone']) : '';
        $farmerId = is_string($_POST['farmer_id'] ?? null) ? vayuma_farmer_id_normalize(trim($_POST['farmer_id'])) : '';
        $emailValue = is_string($_POST['email'] ?? null) ? strtolower(trim($_POST['email'])) : '';
        $claimPassword = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        $confirm = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
        $phone = vayuma_onboarding_phone($phoneValue);
        if ($phone === null || !vayuma_farmer_id_valid($farmerId)) $error = 'Unable to claim this account. Check your details or contact staff.';
        elseif (strlen($emailValue) > 100 || !filter_var($emailValue, FILTER_VALIDATE_EMAIL)) $error = 'Enter a valid email address.';
        elseif (strlen($claimPassword) < 8 || strlen($claimPassword) > 72 || str_contains($claimPassword, "\0")) $error = 'Choose a password between 8 and 72 bytes.';
        elseif ($claimPassword !== $confirm) $error = 'Passwords do not match.';
        else {
            require_once __DIR__ . '/config/db.php';
            require_once __DIR__ . '/includes/onboarding_lock.php';
            $transaction = false;
            try {
                $hash = password_hash($claimPassword, PASSWORD_DEFAULT);
                if (!is_string($hash)) throw new RuntimeException('Account creation unavailable');
                if (!$conn->begin_transaction()) throw new RuntimeException('Claim unavailable');
                $transaction = true;
                vayuma_onboarding_lock_phone($conn, $phone);
                $stmt = $conn->prepare("SELECT id,full_name,farmer_id_ciphertext,claim_attempts,claimed_by_user_id FROM onboarding_records WHERE phone_identity=? AND stakeholder_role='farmer' LIMIT 1 FOR UPDATE");
                if (!$stmt) throw new RuntimeException('Claim lookup unavailable');
                $stmt->bind_param('s', $phone);
                if (!$stmt->execute()) throw new RuntimeException('Claim lookup unavailable');
                $record = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                $storedId = ($record && !empty($record['farmer_id_ciphertext'])) ? vayuma_farmer_id_decrypt($record['farmer_id_ciphertext']) : '';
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
                    $error = 'Unable to claim this account. Check your details or contact staff.';
                } else {
                    [$phone1, $phone2, $phone3] = vayuma_login_phone_variants($phone);
                    $stmt = $conn->prepare("SELECT id FROM users WHERE phone_identity=? OR REPLACE(phone_identity, '.', '') IN (?, ?, ?) OR email_identity=? LIMIT 1 FOR UPDATE");
                    if (!$stmt) throw new RuntimeException('Account check unavailable');
                    $stmt->bind_param('sssss', $phone, $phone1, $phone2, $phone3, $emailValue);
                    if (!$stmt->execute()) throw new RuntimeException('Account check unavailable');
                    $existing = $stmt->get_result()->fetch_assoc();
                    $stmt->close();
                    if ($existing) throw new DomainException('Unable to complete the claim. Sign in or contact authorized staff.');

                    $name = (string)$record['full_name'];
                    $stmt = $conn->prepare("INSERT INTO users (full_name,phone,email,password,role) VALUES (?,?,?,?,'farmer')");
                    if (!$stmt) throw new RuntimeException('Account creation unavailable');
                    $stmt->bind_param('ssss', $name, $phone, $emailValue, $hash);
                    if (!$stmt->execute()) throw new RuntimeException('Account creation failed');
                    $userId = (int)$stmt->insert_id;
                    $stmt->close();
                    if ($userId < 1) throw new RuntimeException('Account creation failed');

                    $recordId = (int)$record['id'];
                    $stmt = $conn->prepare('UPDATE onboarding_records SET claimed_by_user_id=?, claimed_at=UTC_TIMESTAMP(), claim_attempts=0, claim_code_hash=NULL, claim_expires_at=NULL WHERE id=? AND claimed_by_user_id IS NULL');
                    if (!$stmt) throw new RuntimeException('Claim update unavailable');
                    $stmt->bind_param('ii', $userId, $recordId);
                    if (!$stmt->execute() || $stmt->affected_rows !== 1) throw new RuntimeException('Claim update failed');
                    $stmt->close();
                    if (!$conn->commit()) throw new RuntimeException('Claim commit failed');
                    $transaction = false;

                    unset($claimPassword, $confirm);
                    try {
                        require_once __DIR__ . '/includes/welcome_email.php';
                        $welcomeConfig = vayuma_welcome_config();
                        if ($welcomeConfig !== null) vayuma_welcome_send($welcomeConfig, $emailValue, $name);
                    } catch (Throwable $e) {
                        error_log('VAYUMA claim welcome email unavailable.');
                    }
                    session_regenerate_id(true);
                    $_SESSION['claim_success'] = true;
                    header('Location: login.php');
                    exit;
                }
            } catch (DomainException $e) {
                if ($transaction) { try { $conn->rollback(); } catch (Throwable $ignored) {} }
                $error = $e->getMessage();
            } catch (Throwable $e) {
                if ($transaction) { try { $conn->rollback(); } catch (Throwable $ignored) {} }
                error_log('VAYUMA account claim unavailable.');
                http_response_code(503);
                $error = 'Unable to complete the claim right now. Please try again later.';
            }
        }
        unset($claimPassword, $confirm);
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
<link rel="stylesheet" href="frontend/css/onboarding.css?v=6">
<?php require __DIR__ . '/includes/pwa.php'; ?>
</head>
<body>
<?php vayuma_language_selector(); ?>
<main class="onboard">
  <header class="onboard-header"><div><a href="login.php"><svg class="vy-arrow vy-arrow--back" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M19 12H5M11 6l-6 6 6 6"/></svg><?= $h($tr('Sign in','Ingia')) ?></a><h1><?= $h($tr('Claim your farmer account','Unganisha akaunti yako ya mkulima')) ?></h1></div></header>
  <section class="onboard-card">
    <p><?= $h($tr('Enter the phone number and National ID recorded by staff. No SMS code is sent.','Weka nambari ya simu na kitambulisho kilichorekodiwa na mfanyakazi. Hakuna msimbo wa SMS unaotumwa.')) ?></p>
    <p class="onboard-note"><?= $h($tr('After the details match, set an email and password for sign-in. Then complete your profile. A claim does not activate a subscription.','Baada ya taarifa kulingana, weka barua pepe na nenosiri la kuingia. Kisha kamilisha wasifu wako. Kuunganisha hakuwashi usajili.')) ?></p>
    <?php if (!$enabled): ?><p class="onboard-error" role="status"><?= $h($tr('Account claiming is not available yet.','Kuunganisha akaunti bado hakupatikani.')) ?></p>
    <?php elseif (!$idKeyReady): ?><p class="onboard-error" role="status"><?= $h($tr('Account claiming is unavailable until the farmer ID encryption key is configured. Contact an administrator.','Kuunganisha akaunti hakupatikani hadi ufunguo wa usimbaji wa kitambulisho uwekwe. Wasiliana na msimamizi.')) ?></p><?php endif; ?>
    <?php if ($error !== ''): ?><p class="onboard-error" role="alert"><?= $h($error) ?></p><?php endif; ?>

    <form method="post" action="claim_account.php">
      <?= vayuma_csrf_field() ?>
      <input type="hidden" name="action" value="claim_account">
      <div class="onboard-grid">
        <label><?= $h($tr('Phone number','Nambari ya simu')) ?><input type="tel" id="claim-phone" name="phone" inputmode="tel" autocomplete="tel" required value="<?= $h($phoneValue) ?>"></label>
        <label><?= $h($tr('National ID number','Nambari ya kitambulisho')) ?><input type="text" name="farmer_id" inputmode="numeric" minlength="5" maxlength="30" autocomplete="off" required><small>Spaces and dashes are okay.</small></label>
        <label><?= $h($tr('Email address for sign-in','Barua pepe ya kuingia')) ?><input type="email" name="email" maxlength="100" autocomplete="email" required value="<?= $h($emailValue) ?>"></label>
        <label><?= $h($tr('Choose password','Chagua nenosiri')) ?><input type="password" name="password" minlength="8" maxlength="72" autocomplete="new-password" required></label>
        <label><?= $h($tr('Confirm password','Thibitisha nenosiri')) ?><input type="password" name="confirm_password" minlength="8" maxlength="72" autocomplete="new-password" required></label>
      </div>
      <p><?= $h($tr('Five incorrect National ID attempts lock this claim. Contact staff if your details need correcting or the claim is locked.','Majaribio matano yasiyo sahihi ya kitambulisho hufunga dai hili. Wasiliana na wafanyakazi kurekebisha taarifa au kufungua dai.')) ?></p>
      <button type="submit" <?= $enabled && $idKeyReady ? '' : 'disabled' ?>><?= $h($tr('Claim and create account','Unganisha na ufungue akaunti')) ?></button>
    </form>
  </section>
</main>
<script src="assets/js/claim-phone.js?v=1" defer></script>
</body>
</html>
