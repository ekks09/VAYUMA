<?php
/** Privacy-safe staff-onboarded account claiming.
 * A claimant supplies the exact normalized phone and National ID recorded by
 * authorized staff. This page never performs partial lookup or returns profile
 * data; all mismatch/ineligible/already-claimed results share one generic message.
 */
session_start();
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/onboarding_config.php';
require_once __DIR__ . '/includes/onboarding_policy.php';
require_once __DIR__ . '/includes/login_identity.php';
require_once __DIR__ . '/includes/claim_registration.php';
require_once __DIR__ . '/includes/onboarding_lock.php';
require_once __DIR__ . '/includes/farmer_identity.php';
if (($_SESSION['logged_in'] ?? false) === true) { header('Location: dashboard.php'); exit; }

$enabled = vayuma_onboarding_claim_enabled();
$error = '';
$phoneValue = '';
$genericFailure = 'We could not verify those details. Check the phone and National ID. If staff onboarding did not include an ID, contact authorized VAYUMA staff to add it securely before claiming.';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $phoneValue = is_string($_POST['phone'] ?? null) ? trim($_POST['phone']) : '';
    $rawNationalId = is_string($_POST['national_id'] ?? null) ? $_POST['national_id'] : '';
    $nationalId = vayuma_farmer_id_normalize($rawNationalId);
    unset($rawNationalId, $_POST['national_id']);
    if (!$enabled) {
        http_response_code(503);
        $error = 'Account claiming is temporarily unavailable. Please try again later.';
    } elseif (!vayuma_csrf_valid()) {
        http_response_code(403);
        $error = 'Your session expired. Refresh and try again.';
    } elseif (($_POST['action'] ?? '') !== 'verify_claim') {
        http_response_code(400);
        $error = $genericFailure;
    } else {
        $phone = vayuma_onboarding_phone($phoneValue);
        if ($phone === null || !vayuma_farmer_id_valid($nationalId)) {
            $error = $genericFailure;
        } else {
            $inTransaction = false;
            $eventRecordId = 0;
            try {
                require_once __DIR__ . '/config/db.php';
                if (!$conn->begin_transaction()) throw new RuntimeException('Claim unavailable');
                $inTransaction = true;
                vayuma_onboarding_lock_phone($conn, $phone);
                // Read proof fields only inside this private verification step.
                // Nothing from this record is rendered before both submitted
                // identifiers match exactly.
                $stmt = $conn->prepare('SELECT id, farmer_id, farmer_id_ciphertext, claim_attempts, claimed_by_user_id, stakeholder_role FROM onboarding_records WHERE phone_identity=? LIMIT 1 FOR UPDATE');
                if (!$stmt) throw new RuntimeException('Claim lookup unavailable');
                $stmt->bind_param('s', $phone);
                if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('Claim lookup unavailable'); }
                $record = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                $eventRecordId = (int)($record['id'] ?? 0);
                $storedId = trim((string)($record['farmer_id'] ?? ''));
                if ($storedId === '' && !empty($record['farmer_id_ciphertext'])) {
                    $storedId = vayuma_farmer_id_decrypt((string)$record['farmer_id_ciphertext']);
                }
                $storedId = vayuma_farmer_id_normalize($storedId);
                $valid = $record
                    && $record['claimed_by_user_id'] === null
                    && (int)($record['claim_attempts'] ?? 0) < 5
                    && vayuma_claim_role_eligible((string)($record['stakeholder_role'] ?? ''))
                    && vayuma_farmer_id_valid($storedId)
                    && hash_equals($storedId, $nationalId);
                unset($storedId, $nationalId);

                if (!$valid) {
                    if ($record && $record['claimed_by_user_id'] === null && (int)($record['claim_attempts'] ?? 0) < 5 && vayuma_claim_role_eligible((string)($record['stakeholder_role'] ?? ''))) {
                        $id = (int)$record['id'];
                        $update = $conn->prepare('UPDATE onboarding_records SET claim_attempts=claim_attempts+1 WHERE id=? AND claimed_by_user_id IS NULL');
                        if (!$update) throw new RuntimeException('Claim attempt unavailable');
                        $update->bind_param('i', $id);
                        if (!$update->execute()) { $update->close(); throw new RuntimeException('Claim attempt unavailable'); }
                        $update->close();
                    }
                    if (!$conn->commit()) throw new RuntimeException('Claim commit unavailable');
                    $inTransaction = false;
                    if ($eventRecordId > 0) vayuma_claim_event($conn, $eventRecordId, null, 'claim_verification_failed');
                    $error = $genericFailure;
                } else {
                    $recordId = (int)$record['id'];
                    $update = $conn->prepare('UPDATE onboarding_records SET claim_attempts=0 WHERE id=? AND claimed_by_user_id IS NULL');
                    if (!$update) throw new RuntimeException('Claim update unavailable');
                    $update->bind_param('i', $recordId);
                    if (!$update->execute()) { $update->close(); throw new RuntimeException('Claim update unavailable'); }
                    $update->close();
                    if (!$conn->commit()) throw new RuntimeException('Claim commit unavailable');
                    $inTransaction = false;
                    vayuma_claim_event($conn, $recordId, null, 'claim_identity_verified');
                    vayuma_claim_pending_start($recordId);
                    header('Location: register.php?flow=claim');
                    exit;
                }
            } catch (Throwable $e) {
                if ($inTransaction) { try { $conn->rollback(); } catch (Throwable $ignored) {} }
                if ($eventRecordId > 0) vayuma_claim_event($conn ?? null, $eventRecordId, null, 'claim_verification_failed');
                error_log('VAYUMA claim verification unavailable.');
                http_response_code(503);
                $error = 'We could not verify those details right now. Please try again later.';
            }
        }
    }
}

require_once __DIR__ . '/includes/flow_steps.php';
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$sw = vayuma_lang_is_sw();
$tr = static fn($en, $kiswahili) => $sw ? $kiswahili : $en;
?><!doctype html>
<html lang="<?= $h($current_language) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
<meta name="referrer" content="no-referrer">
<title><?= $h($tr('Claim account','Dai akaunti')) ?> | VAYUMA TRIX</title>
<link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
<link rel="stylesheet" href="assets/css/vayuma-ui.css?v=4">
<link rel="stylesheet" href="assets/css/style.css?v=login-2">
<link rel="stylesheet" href="assets/css/premium-craft.css?v=2">
<link rel="stylesheet" href="frontend/css/onboarding.css?v=21">
<link rel="stylesheet" href="assets/css/flow.css?v=1">
<?php require __DIR__ . '/includes/pwa.php'; ?>
</head>
<body class="va-dark-forms">
<?php vayuma_language_selector(); ?>
<main class="onboard claim-page">
  <header class="onboard-header"><div><a href="register.php"><?= $h($tr('Create Account','Fungua akaunti')) ?></a><h1><?= $h($tr('Claim a staff-onboarded account','Dai akaunti iliyosajiliwa na wafanyakazi')) ?></h1></div></header>
  <section class="onboard-card claim-card">
    <?= vayuma_flow_steps('claim') ?>
    <p><?= $h($tr('Enter the full phone number and National ID that authorized VAYUMA staff recorded during onboarding. They are checked together; no profile search or details are revealed.','Weka nambari kamili ya simu na kitambulisho cha taifa ambavyo mfanyakazi aliyeidhinishwa wa VAYUMA aliandika wakati wa usajili. Vinathibitishwa pamoja; hatufichui wasifu au taarifa zake.')) ?></p>
    <p class="onboard-note"><?= $h($tr('Use the exact phone number and National ID recorded by staff. If either was recorded incorrectly, contact authorized staff to correct the record.','Tumia nambari ileile ya simu na kitambulisho kilichorekodiwa na mfanyakazi. Ikiwa kuna kosa, wasiliana na mfanyakazi aliyeidhinishwa arekebishe rekodi.')) ?></p>
    <?php if (!$enabled): ?><p class="onboard-error" role="status"><?= $h($tr('Account claiming is temporarily unavailable. Please try again later.','Huduma ya kudai akaunti haipatikani kwa sasa. Jaribu tena baadaye.')) ?></p><?php endif; ?>
    <?php if ($error !== ''): ?><p class="onboard-error" role="alert"><?= $h($tr($error, $error === $genericFailure ? 'Hatukuweza kuthibitisha taarifa hizo. Ikiwa ulisajiliwa na mfanyakazi wa VAYUMA, hakikisha simu na kitambulisho au wasiliana na mfanyakazi aliyeidhinishwa.' : $error)) ?></p><?php endif; ?>
    <form method="post" action="claim_account.php" autocomplete="on">
      <?= vayuma_csrf_field() ?>
      <input type="hidden" name="action" value="verify_claim">
      <div class="onboard-grid">
        <label for="claim-phone"><?= $h($tr('Phone number recorded by staff','Nambari ya simu iliyorekodiwa na mfanyakazi')) ?><input id="claim-phone" name="phone" type="tel" inputmode="tel" autocomplete="tel" maxlength="24" required value="<?= $h($phoneValue) ?>"></label>
        <label for="claim-national-id"><?= $h($tr('National ID number recorded by staff','Nambari ya kitambulisho iliyorekodiwa na mfanyakazi')) ?><input id="claim-national-id" name="national_id" type="text" inputmode="numeric" autocomplete="off" minlength="5" maxlength="30" aria-describedby="claim-id-help" required></label>
      </div>
      <small id="claim-id-help"><?= $h($tr('Enter the full National ID number. Spaces and dashes are accepted.','Weka nambari kamili ya kitambulisho. Nafasi na vistari vinakubalika.')) ?></small>
      <button type="submit" <?= $enabled ? '' : 'disabled' ?>><?= $h($tr('Verify and continue','Thibitisha na uendelee')) ?></button>
    </form>
    <nav class="auth-flow-links" aria-label="<?= $h($tr('Account options','Chaguo za akaunti')) ?>">
      <a href="register.php"><?= $h($tr('Create Account','Fungua akaunti')) ?></a>
      <a href="login.php"><?= $h($tr('Log in','Ingia')) ?></a>
    </nav>
  </section>
</main>
</body>
</html>
