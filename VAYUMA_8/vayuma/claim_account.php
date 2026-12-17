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
$error = ''; $emailValue = ''; $step = 1;
$pendingId = (int)($_SESSION['claim_pending_record_id'] ?? 0);
$pendingEmail = is_string($_SESSION['claim_pending_email'] ?? null) ? (string)$_SESSION['claim_pending_email'] : '';
$pendingAt = (int)($_SESSION['claim_pending_at'] ?? 0);
if ($pendingId > 0 && $pendingEmail !== '' && $pendingAt > 0 && time() - $pendingAt <= 900) {
    $step = 2;
    $emailValue = $pendingEmail;
} else {
    unset($_SESSION['claim_pending_record_id'], $_SESSION['claim_pending_email'], $_SESSION['claim_pending_at']);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if (!$enabled) { http_response_code(503); $error = 'Account claiming is not available yet.'; }
    elseif (!vayuma_csrf_valid()) { http_response_code(403); $error = 'Your session expired. Refresh and try again.'; }
    elseif ($action === 'verify_identity') {
        unset($_SESSION['claim_pending_record_id'], $_SESSION['claim_pending_email'], $_SESSION['claim_pending_at']);
        $step = 1; $pendingId = 0; $pendingEmail = ''; $pendingAt = 0;
        $emailValue = is_string($_POST['email'] ?? null) ? strtolower(trim($_POST['email'])) : '';
        $farmerId = is_string($_POST['farmer_id'] ?? null) ? vayuma_farmer_id_normalize(trim($_POST['farmer_id'])) : '';
        if (strlen($emailValue) > 190 || !filter_var($emailValue, FILTER_VALIDATE_EMAIL) || !vayuma_farmer_id_valid($farmerId)) {
            $error = 'Unable to verify this account. Check your email and National ID or contact staff.';
        }
        else {
            require_once __DIR__ . '/config/db.php';
            $transaction = false;
            try {
                if (!$conn->begin_transaction()) throw new RuntimeException('Claim lookup unavailable');
                $transaction = true;
                $stmt = $conn->prepare("SELECT id,full_name,phone_identity,claim_email,farmer_id,farmer_id_ciphertext,claim_attempts,claimed_by_user_id FROM onboarding_records WHERE claim_email=? AND stakeholder_role='farmer' ORDER BY id LIMIT 25 FOR UPDATE");
                if (!$stmt) throw new RuntimeException('Claim lookup unavailable');
                $stmt->bind_param('s', $emailValue);
                if (!$stmt->execute()) throw new RuntimeException('Claim lookup unavailable');
                $candidates = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $stmt->close();
                $matched = null;
                foreach ($candidates as $candidate) {
                    $storedId = trim((string)($candidate['farmer_id'] ?? ''));
                    if ($storedId === '' && !empty($candidate['farmer_id_ciphertext']) && vayuma_onboarding_id_key_configured()) {
                        try { $storedId = vayuma_farmer_id_decrypt($candidate['farmer_id_ciphertext']); } catch (Throwable $legacyIdError) { $storedId = ''; }
                    }
                    $validCandidate = $candidate['claimed_by_user_id'] === null
                        && (int)$candidate['claim_attempts'] < 5
                        && $storedId !== ''
                        && hash_equals($storedId, $farmerId);
                    unset($storedId);
                    if ($validCandidate) { $matched = $candidate; break; }
                }
                unset($farmerId);
                if (!$matched) {
                    $stmt = $conn->prepare("UPDATE onboarding_records SET claim_attempts=claim_attempts+1 WHERE claim_email=? AND stakeholder_role='farmer' AND claimed_by_user_id IS NULL AND claim_attempts<5");
                    if (!$stmt) throw new RuntimeException('Claim attempt unavailable');
                    $stmt->bind_param('s', $emailValue);
                    if (!$stmt->execute()) throw new RuntimeException('Claim attempt unavailable');
                    $stmt->close();
                    if (!$conn->commit()) throw new RuntimeException('Claim commit unavailable');
                    $transaction = false;
                    $error = 'Unable to verify this account. Check your email and National ID or contact staff.';
                } else {
                    if (!$conn->commit()) throw new RuntimeException('Claim commit failed');
                    $transaction = false;
                    if (!session_regenerate_id(true)) throw new RuntimeException('Claim session unavailable');
                    $_SESSION['claim_pending_record_id'] = (int)$matched['id'];
                    $_SESSION['claim_pending_email'] = $emailValue;
                    $_SESSION['claim_pending_at'] = time();
                    $pendingId = (int)$matched['id'];
                    $pendingEmail = $emailValue;
                    $pendingAt = time();
                    $step = 2;
                }
            } catch (Throwable $e) {
                if ($transaction) { try { $conn->rollback(); } catch (Throwable $ignored) {} }
                error_log('VAYUMA account claim unavailable.');
                http_response_code(503);
                $error = 'Unable to verify this account right now. Please try again later.';
            }
        }
    } elseif ($action === 'create_account') {
        $emailSubmitted = is_string($_POST['email'] ?? null) ? strtolower(trim($_POST['email'])) : '';
        $claimPassword = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        $confirm = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
        if ($step !== 2 || $pendingId < 1 || !hash_equals($pendingEmail, $emailSubmitted)) {
            unset($_SESSION['claim_pending_record_id'], $_SESSION['claim_pending_email'], $_SESSION['claim_pending_at']);
            $step = 1; $emailValue = '';
            $error = 'Verify your email and National ID again before setting a password.';
        } elseif (strlen($claimPassword) < 8 || strlen($claimPassword) > 72 || str_contains($claimPassword, "\0")) {
            $error = 'Choose a password between 8 and 72 bytes.';
        } elseif ($claimPassword !== $confirm) {
            $error = 'Passwords do not match.';
        } else {
            require_once __DIR__ . '/config/db.php';
            require_once __DIR__ . '/includes/onboarding_lock.php';
            $transaction = false;
            try {
                $hash = password_hash($claimPassword, PASSWORD_DEFAULT);
                if (!is_string($hash)) throw new RuntimeException('Account creation unavailable');
                if (!$conn->begin_transaction()) throw new RuntimeException('Claim unavailable');
                $transaction = true;
                $lookup = $conn->prepare("SELECT phone_identity FROM onboarding_records WHERE id=? AND claim_email=? AND stakeholder_role='farmer' AND claimed_by_user_id IS NULL AND claim_attempts<5 LIMIT 1");
                if (!$lookup) throw new RuntimeException('Claim lookup unavailable');
                $lookup->bind_param('is', $pendingId, $pendingEmail);
                if (!$lookup->execute()) throw new RuntimeException('Claim lookup unavailable');
                $phone = (string)($lookup->get_result()->fetch_assoc()['phone_identity'] ?? '');
                $lookup->close();
                $phone = vayuma_onboarding_phone($phone) ?? '';
                if ($phone === '') throw new DomainException('This claim is no longer available. Verify your details again or contact staff.');
                vayuma_onboarding_lock_phone($conn, $phone);
                $stmt = $conn->prepare("SELECT id,full_name,phone_identity,claim_email,claim_attempts,claimed_by_user_id FROM onboarding_records WHERE id=? LIMIT 1 FOR UPDATE");
                if (!$stmt) throw new RuntimeException('Claim lookup unavailable');
                $stmt->bind_param('i', $pendingId);
                if (!$stmt->execute()) throw new RuntimeException('Claim lookup unavailable');
                $record = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if (!$record || $record['claimed_by_user_id'] !== null || (int)$record['claim_attempts'] >= 5 || !hash_equals((string)$record['claim_email'], $pendingEmail)) {
                    throw new DomainException('This claim is no longer available. Verify your details again or contact staff.');
                }
                [$phone1, $phone2, $phone3] = vayuma_login_phone_variants($phone);
                $stmt = $conn->prepare("SELECT id FROM users WHERE phone_identity=? OR REPLACE(phone_identity, '.', '') IN (?, ?, ?) OR email_identity=? LIMIT 1 FOR UPDATE");
                if (!$stmt) throw new RuntimeException('Account check unavailable');
                $stmt->bind_param('sssss', $phone, $phone1, $phone2, $phone3, $pendingEmail);
                if (!$stmt->execute()) throw new RuntimeException('Account check unavailable');
                $existing = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ($existing) throw new DomainException('Unable to complete the claim. Sign in or contact authorized staff.');

                $name = (string)$record['full_name'];
                $stmt = $conn->prepare("INSERT INTO users (full_name,phone,email,password,role,phone_identity,email_identity) VALUES (?,?,?,?,'farmer',?,?)");
                if (!$stmt) throw new RuntimeException('Account creation unavailable');
                $stmt->bind_param('ssssss', $name, $phone, $pendingEmail, $hash, $phone, $pendingEmail);
                if (!$stmt->execute()) throw new RuntimeException('Account creation failed');
                $userId = (int)$stmt->insert_id;
                $stmt->close();
                if ($userId < 1) throw new RuntimeException('Account creation failed');

                $stmt = $conn->prepare('UPDATE onboarding_records SET claimed_by_user_id=?, claimed_at=UTC_TIMESTAMP(), claim_attempts=0, claim_code_hash=NULL, claim_expires_at=NULL WHERE id=? AND claimed_by_user_id IS NULL');
                if (!$stmt) throw new RuntimeException('Claim update unavailable');
                $stmt->bind_param('ii', $userId, $pendingId);
                if (!$stmt->execute() || $stmt->affected_rows !== 1) throw new RuntimeException('Claim update failed');
                $stmt->close();
                if (!$conn->commit()) throw new RuntimeException('Claim commit failed');
                $transaction = false;
                unset($claimPassword, $confirm, $_SESSION['claim_pending_record_id'], $_SESSION['claim_pending_email'], $_SESSION['claim_pending_at']);
                try {
                    require_once __DIR__ . '/includes/welcome_email.php';
                    $welcomeConfig = vayuma_welcome_config();
                    if ($welcomeConfig !== null) vayuma_welcome_send($welcomeConfig, $pendingEmail, $name);
                } catch (Throwable $e) { error_log('VAYUMA claim welcome email unavailable.'); }
                if (!session_regenerate_id(true)) throw new RuntimeException('Claim session unavailable');
                $_SESSION['claim_success'] = true;
                header('Location: login.php');
                exit;
            } catch (DomainException $e) {
                if ($transaction) { try { $conn->rollback(); } catch (Throwable $ignored) {} }
                $error = $e->getMessage();
                if (str_contains($error, 'no longer available')) { unset($_SESSION['claim_pending_record_id'], $_SESSION['claim_pending_email'], $_SESSION['claim_pending_at']); $step = 1; $emailValue = ''; }
            } catch (Throwable $e) {
                if ($transaction) { try { $conn->rollback(); } catch (Throwable $ignored) {} }
                error_log('VAYUMA account claim unavailable.');
                http_response_code(503);
                $error = 'Unable to complete the claim right now. Please try again later.';
            }
        }
        unset($claimPassword, $confirm, $emailSubmitted);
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
<style>
.claim-progress{display:flex;align-items:center;gap:10px;margin:0 0 18px;color:var(--va-text,#173d2a);font-size:.85rem;font-weight:700}
.claim-progress>span{display:grid;place-items:center;flex:0 0 30px;width:30px;height:30px;border:1px solid rgba(16,185,129,.34);border-radius:50%;background:rgba(16,185,129,.08);color:#17663a}
.claim-progress>span.is-current,.claim-progress>span.is-done{background:#087d42;border-color:#087d42;color:#fff}
.claim-progress>i{height:1px;flex:0 1 36px;background:rgba(16,185,129,.35)}
.claim-progress>strong{margin-left:2px}
</style>
<?php require __DIR__ . '/includes/pwa.php'; ?>
</head>
<body>
<?php vayuma_language_selector(); ?>
<main class="onboard">
  <header class="onboard-header"><div><a href="login.php"><svg class="vy-arrow vy-arrow--back" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M19 12H5M11 6l-6 6 6 6"/></svg><?= $h($tr('Sign in','Ingia')) ?></a><h1><?= $h($tr('Claim your farmer account','Unganisha akaunti yako ya mkulima')) ?></h1></div></header>
  <section class="onboard-card">
    <div class="claim-progress" aria-label="<?= $h($tr('Account claim progress','Maendeleo ya kuunganisha akaunti')) ?>"><span class="<?= $step === 1 ? 'is-current' : 'is-done' ?>">1</span><i></i><span class="<?= $step === 2 ? 'is-current' : '' ?>">2</span><strong><?= $h($step === 1 ? $tr('Verify your details','Thibitisha taarifa zako') : $tr('Set your password','Weka nenosiri lako')) ?></strong></div>
    <?php if ($step === 1): ?>
    <p><?= $h($tr('Enter the email and National ID recorded by staff. Both must match the unclaimed farmer record.','Weka barua pepe na kitambulisho cha taifa kilichorekodiwa na mfanyakazi. Vyote lazima vilingane na rekodi ya mkulima.')) ?></p>
    <p class="onboard-note"><?= $h($tr('After they match, confirm the email and choose a password on the next screen. No SMS code is sent. Claiming does not activate a subscription.','Baada ya kulingana, thibitisha barua pepe na uchague nenosiri kwenye ukurasa unaofuata. Hakuna msimbo wa SMS unaotumwa. Kuunganisha hakuwashi usajili.')) ?></p>
    <?php else: ?>
    <p><?= $h($tr('Your email and National ID match a staff-onboarded record. Confirm the email below and choose a password for sign-in.','Barua pepe na kitambulisho chako vinalingana na rekodi ya mfanyakazi. Thibitisha barua pepe hapa chini na uchague nenosiri.')) ?></p>
    <?php endif; ?>
    <?php if (!$enabled): ?><p class="onboard-error" role="status"><?= $h($tr('Account claiming is not available yet.','Kuunganisha akaunti bado hakupatikani.')) ?></p>
    <?php endif; ?>
    <?php if ($error !== ''): ?><p class="onboard-error" role="alert"><?= $h($error) ?></p><?php endif; ?>

    <?php if ($step === 1): ?><form method="post" action="claim_account.php">
      <?= vayuma_csrf_field() ?>
      <input type="hidden" name="action" value="verify_identity">
      <div class="onboard-grid">
        <label><?= $h($tr('Email recorded by staff','Barua pepe iliyorekodiwa na mfanyakazi')) ?><input type="email" name="email" maxlength="190" autocomplete="email" required value="<?= $h($emailValue) ?>"></label>
        <label><?= $h($tr('National ID number','Nambari ya kitambulisho')) ?><input type="text" name="farmer_id" inputmode="numeric" minlength="5" maxlength="30" autocomplete="off" required><small><?= $h($tr('Spaces and dashes are okay.','Nafasi na vistari vinakubalika.')) ?></small></label>
      </div>
      <p><?= $h($tr('Five incorrect attempts lock the claim. Contact staff to correct the record or unlock it.','Majaribio matano yasiyo sahihi hufunga dai. Wasiliana na mfanyakazi kusahihisha rekodi au kulifungua.')) ?></p>
      <button type="submit" <?= $enabled ? '' : 'disabled' ?>><?= $h($tr('Verify email and National ID','Thibitisha barua pepe na kitambulisho')) ?></button>
    </form><?php else: ?><form method="post" action="claim_account.php">
      <?= vayuma_csrf_field() ?>
      <input type="hidden" name="action" value="create_account">
      <div class="onboard-grid">
        <label><?= $h($tr('Email address for sign-in','Barua pepe ya kuingia')) ?><input type="email" name="email" maxlength="190" autocomplete="email" required value="<?= $h($emailValue) ?>"></label>
        <label><?= $h($tr('Choose password','Chagua nenosiri')) ?><input type="password" name="password" minlength="8" maxlength="72" autocomplete="new-password" required></label>
        <label><?= $h($tr('Confirm password','Thibitisha nenosiri')) ?><input type="password" name="confirm_password" minlength="8" maxlength="72" autocomplete="new-password" required></label>
      </div>
      <p><?= $h($tr('The email must stay the same as the one you just verified. Choose at least 8 characters for your password.','Barua pepe lazima ibaki ile uliyothibitisha. Nenosiri liwe na angalau herufi 8.')) ?></p>
      <button type="submit" <?= $enabled ? '' : 'disabled' ?>><?= $h($tr('Create my account','Fungua akaunti yangu')) ?></button>
    </form><?php endif; ?>
  </section>
</main>
</body>
</html>
