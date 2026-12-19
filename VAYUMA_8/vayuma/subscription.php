<?php
/**
 * VAYUMA — My Subscription (clean design).
 */
session_start();
header('Cache-Control: private, no-store, max-age=0');
header('Pragma: no-cache');
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/lib/subscription_lib.php';
// Optional helpers: deployments (and test harnesses) may ship a reduced
// subscription_lib; the page renders with graceful fallbacks either way.
if (!function_exists('subscription_dashboard_day_accessible')) {
    function subscription_dashboard_day_accessible(?array $subscription): bool { return false; }
}
if (!function_exists('subscription_status_label')) {
    function subscription_status_label(string $status): string { return ucwords(str_replace('_', ' ', $status)); }
}
require_once __DIR__ . '/lib/trial_reminders.php';
require_once __DIR__ . '/mpesa_lib.php';
require_once __DIR__ . '/includes/payment_gate.php';
require_once __DIR__ . '/includes/role_routes.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: login.php');
    exit;
}

$requestedRole = (string)($_SESSION['role'] ?? '');
$subscriptionUnavailable = false;
try {
    $subscription = ensure_user_subscription($conn, (int)$_SESSION['user_id'], $requestedRole);
} catch (Throwable $subscriptionException) {
    /* Missing migrations or a database fault must not fatal the page. Show an
       honest, actionable state instead (admins see the log; members are never
       shown SQL or stack traces). */
    error_log('VAYUMA subscription page unavailable: ' . $subscriptionException->getMessage());
    $subscription = null;
    $subscriptionUnavailable = true;
}
$receipts = []; $receiptsUnavailable = false;
try {
    // Read only this member's confirmed payment history; receipt endpoint rechecks ownership.
    $history = $conn->prepare("SELECT id, amount, currency, paid_at, payment_method, mpesa_receipt_number, transaction_reference FROM subscription_payments WHERE user_id=? AND status='paid' ORDER BY paid_at DESC, id DESC LIMIT 10");
    if (!$history) throw new RuntimeException('Receipt history unavailable');
    $historyUserId = (int)$_SESSION['user_id'];
    $history->bind_param('i', $historyUserId);
    $history->execute();
    $historyResult = $history->get_result();
    if (!$historyResult) throw new RuntimeException('Receipt history unavailable');
    while ($receipt = $historyResult->fetch_assoc()) $receipts[] = $receipt;
    $history->close();
} catch (Throwable $e) {
    $receiptsUnavailable = true;
    error_log('VAYUMA subscription receipt history unavailable.');
}
$subscriptionError = (string)($_SESSION['subscription_error'] ?? $_SESSION['paystack_subscription_error'] ?? '');
unset($_SESSION['subscription_error'], $_SESSION['paystack_subscription_error']);

function h($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

/* Notices arrive as translation keys + safe arguments so Swahili members see
   Swahili copy; unknown keys fall back through t(). */
$trialNoticeKey = (string)($_SESSION['trial_notice_key'] ?? '');
$trialNoticeArg1 = $_SESSION['trial_notice_arg1'] ?? null;
$trialNoticeArg2 = $_SESSION['trial_notice_arg2'] ?? null;
unset($_SESSION['trial_notice'], $_SESSION['trial_notice_key'], $_SESSION['trial_notice_arg1'], $_SESSION['trial_notice_arg2']);
$trialNotice = '';
if ($trialNoticeKey !== '') {
    $trialNotice = $trialNoticeArg1 !== null && $trialNoticeArg2 !== null
        ? sprintf(t($trialNoticeKey), (int)$trialNoticeArg1, (string)$trialNoticeArg2)
        : ($trialNoticeArg1 !== null ? sprintf(t($trialNoticeKey), (int)$trialNoticeArg1) : t($trialNoticeKey));
}
$onboardingNoticeKey = (string)($_SESSION['onboarding_notice_key'] ?? '');
unset($_SESSION['onboarding_notice'], $_SESSION['onboarding_notice_key']);
$onboardingNotice = $onboardingNoticeKey !== '' ? t($onboardingNoticeKey) : '';
try { vayuma_trial_reminders_sync($conn, (int)$_SESSION['user_id']); } catch (Throwable $reminderSyncError) { /* reminders never block the page */ }
$paid = $subscription && (float)($subscription['monthly_price'] ?? 0) > 0;
$subscriptionCurrency = strtoupper(trim((string)($subscription['currency'] ?? 'KES')));
$paymentProcessingEnabled = vayuma_payment_processing_enabled() && $subscriptionCurrency === 'KES';
$paystackRenewalDue = $paid && in_array((string)($subscription['status'] ?? 'payment_due'), ['payment_due', 'expired'], true);
$priceCandidate = $subscription['monthly_price'] ?? null;
$priceConfigured = !$paid || (is_numeric($priceCandidate) && (float)$priceCandidate > 0);
$monthlyPriceFormatted = $paid && $priceConfigured ? number_format((float)$priceCandidate, 2) : null;
$status = $subscription['status'] ?? 'payment_due';
$pendingPaystackPayment = null;
try {
    if ($paid && in_array((string)$status, ['payment_due', 'expired'], true)) {
        $pendingStmt = $conn->prepare("SELECT id, amount, currency, billing_interval, paystack_reference, paystack_authorization_url, created_at
            FROM subscription_payments WHERE user_id=? AND payment_method='paystack' AND status='pending'
            ORDER BY id DESC LIMIT 1");
        if ($pendingStmt) {
            $pendingUserId = (int)$_SESSION['user_id'];
            $pendingStmt->bind_param('i', $pendingUserId);
            $pendingStmt->execute();
            $pendingPaystackPayment = $pendingStmt->get_result()->fetch_assoc() ?: null;
            $pendingStmt->close();
        }
    }
} catch (Throwable $pendingPaymentError) {
    // A missing optional migration must not break the subscription page.
    error_log('VAYUMA pending subscription payment lookup unavailable.');
}
$billingInterval = $subscription['plan_billing_interval'] ?? $subscription['billing_interval'] ?? 'monthly';
$role = (string)($_SESSION['role'] ?? '');
$profileRoute = vayuma_role_route($role, 'profile');
$profileUrl = $profileRoute !== null ? $profileRoute . '?from=subscription.php' : 'role.php';
$dashboardUrl = vayuma_role_route($role, 'dashboard');
$dashboardAccessible = subscription_is_accessible($subscription) || subscription_dashboard_day_accessible($subscription);
$accessEndsAt = $subscription && ($subscription['status'] ?? '') === 'trialing'
    ? ($subscription['trial_ends_at'] ?? null)
    : (($subscription && ($subscription['status'] ?? '') === 'active') ? ($subscription['expires_at'] ?? null) : null);
$accessEndsTs = is_string($accessEndsAt) && $accessEndsAt !== '' ? strtotime($accessEndsAt) : false;
$remainingDays = $accessEndsTs !== false
    ? max(0, (int)ceil(($accessEndsTs - time()) / 86400))
    : null;
/* "What your plan gives you": REAL capabilities of this platform for the
   member's own category — no invented features, no testimonials. */
$valueMap = [
    'farmer' => ['value_farmer_1', 'value_farmer_2', 'value_farmer_3', 'value_farmer_4'],
    'buyer' => ['value_buyer_1', 'value_buyer_2', 'value_buyer_3', 'value_buyer_4'],
    'consumer' => ['value_buyer_1', 'value_buyer_2', 'value_buyer_3', 'value_buyer_4'],
    'retailer' => ['value_buyer_1', 'value_buyer_2', 'value_buyer_3', 'value_buyer_4'],
    'agribusiness' => ['value_buyer_1', 'value_buyer_2', 'value_buyer_3', 'value_buyer_4'],
    'input_supplier' => ['value_buyer_1', 'value_buyer_2', 'value_buyer_3', 'value_buyer_4'],
    'manufacturer' => ['value_buyer_1', 'value_buyer_2', 'value_buyer_3', 'value_buyer_4'],
    'warehouse_provider' => ['value_buyer_1', 'value_buyer_2', 'value_buyer_3', 'value_buyer_4'],
    'transport_provider' => ['value_transport_1', 'value_transport_2', 'value_transport_3'],
];
$valueKeys = $valueMap[$role] ?? ['value_generic_1', 'value_generic_2', 'value_generic_3', 'value_generic_4'];
$freeMonth = (new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('Y-m');
$freeDayUsed = ($subscription['dashboard_free_month'] ?? null) === $freeMonth;
$platformHomeUrl = $dashboardAccessible && $dashboardUrl !== null
    ? $dashboardUrl
    : 'welcome.php';
$phonePrefill = trim((string)($_SESSION['phone'] ?? ''));
if ($phonePrefill === '') {
    try {
        $phoneStmt = $conn->prepare('SELECT phone FROM users WHERE id=? LIMIT 1');
        if ($phoneStmt) {
            $userId = (int)$_SESSION['user_id'];
            $phoneStmt->bind_param('i', $userId);
            $phoneStmt->execute();
            $phoneRow = $phoneStmt->get_result()->fetch_assoc();
            $phoneStmt->close();
            $phonePrefill = trim((string)($phoneRow['phone'] ?? ''));
        }
    } catch (Throwable $exception) {
        $phonePrefill = '';
    }
}

// All subscription navigation is provided below the heading, for every access
// state. Avoid repeating it in the header, where it collides on small screens.
$showNav = false;
$hideWorkspaceBack = true;

require_once __DIR__ . '/includes/ui_simple.php';
?>

<style>
.vy-trial-hero{box-sizing:border-box;background:var(--va-premium-gradient,linear-gradient(130deg,#063B24,#066A36 52%,#087D42));color:#fff;border-radius:20px;padding:clamp(20px,4vw,34px);margin:0 0 24px;overflow-wrap:anywhere;box-shadow:var(--va-shadow-premium,0 18px 48px rgba(6,59,36,.22))}.vy-trial-hero h2{color:#fff;font-size:clamp(28px,5vw,44px);margin:8px 0}.vy-trial-hero p{max-width:64ch;line-height:1.5}.vy-trial-hero .vy-trial-tag{display:inline-block;background:#E2B93B;color:#173D2A;padding:6px 12px;border-radius:999px;font-weight:800}.vy-trial-hero .va-btn{background:#fff;color:#066A36;border:0;white-space:normal}.vy-trial-hero .va-btn--accent{background:#E2B93B;color:#173D2A}.vy-trial-hero .va-btn--accent:hover{background:#C9A22E}.vy-trial-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,240px),1fr));gap:12px;margin:14px 0 24px}.vy-trial-card{box-sizing:border-box;min-width:0;background:rgba(255,255,255,.82);border:1px solid rgba(23,61,42,.14);border-radius:16px;padding:18px;overflow-wrap:anywhere;box-shadow:0 14px 34px rgba(23,61,42,.08);animation:vy-sub-card-in .45s ease both}.vy-trial-card h3{margin:0 0 8px}.vy-trial-card ul{padding-left:20px;line-height:1.6}.vy-trial-card p{line-height:1.5}@supports (backdrop-filter:blur(12px)){.vy-trial-card{backdrop-filter:blur(12px) saturate(1.08);-webkit-backdrop-filter:blur(12px) saturate(1.08)}}.vy-trial-card:nth-child(2){animation-delay:.06s}.vy-trial-card:nth-child(3){animation-delay:.12s}.vy-payment-options{position:relative;isolation:isolate;overflow:hidden;margin-top:18px;padding:18px;border:1px solid rgba(16,91,57,.2);border-radius:16px;background:linear-gradient(135deg,rgba(8,59,37,.96),rgba(8,106,65,.92));color:#f5fff8;box-shadow:0 16px 38px rgba(8,59,37,.18);animation:vy-sub-card-in .45s ease both}.vy-payment-options:before{content:"";position:absolute;inset:0;z-index:-1;background:radial-gradient(ellipse at 92% 0,rgba(193,229,131,.2),transparent 42%)}.vy-payment-options h3{margin:0;font-size:1.05rem;color:#fff}.vy-payment-options p{max-width:70ch;line-height:1.55;color:rgba(245,255,248,.82)}.vy-payment-options__row{display:flex;align-items:center;justify-content:space-between;gap:14px;padding:12px 0;border-bottom:1px solid rgba(255,255,255,.14)}.vy-payment-options__row:last-of-type{border-bottom:0}.vy-payment-options__label{font-weight:800}.vy-payment-options__state{display:inline-flex;align-items:center;gap:7px;padding:6px 10px;border:1px solid rgba(255,255,255,.2);border-radius:999px;background:rgba(255,255,255,.09);font-size:.75rem;font-weight:800;white-space:nowrap}.vy-payment-options__state:before{content:"";width:7px;height:7px;border-radius:50%;background:#f3be53;box-shadow:0 0 0 3px rgba(243,190,83,.13)}@keyframes vy-sub-card-in{from{opacity:0;transform:translateY(8px)}to{opacity:1;transform:translateY(0)}}@media(max-width:540px){.vy-payment-options__row{align-items:flex-start;flex-direction:column;gap:7px}}@media(prefers-reduced-motion:reduce){.vy-trial-card,.vy-payment-options{animation:none}}
</style>
<?php
/* Hero reflects the member's REAL state, so nobody is offered something the
   server would refuse (e.g. a trial on an already-active plan). */
$sw = vayuma_lang_is_sw();
$L = static fn(string $en, string $swText): string => $sw ? $swText : $en;
$paystackChannelLabels = [
    'card' => $L('Cards', 'Kadi'), 'bank' => $L('Bank transfer', 'Uhamisho wa benki'),
    'ussd' => 'USSD', 'mobile_money' => $L('Mobile money', 'Pesa kwa simu'),
    'qr' => 'QR', 'bank_account' => $L('Bank account', 'Akaunti ya benki'),
    'paylater' => $L('Pay later', 'Lipa baadaye'),
];
$enabledPaymentMethods = [];
if ($paymentProcessingEnabled) {
    try {
        foreach ((array)paystack_client_config()['checkout_channels'] as $channel) {
            if (isset($paystackChannelLabels[$channel])) $enabledPaymentMethods[] = $paystackChannelLabels[$channel];
        }
    } catch (Throwable $ignored) {}
}
$enabledPaymentMethodsText = implode(', ', array_unique($enabledPaymentMethods));
$categoryDescriptions = [
    'farmer' => ['en' => 'Manage farms, crops and seasonal records in one workspace.', 'sw' => 'Simamia mashamba, mazao na rekodi za msimu katika sehemu moja.'],
    'consumer' => ['en' => 'Browse agricultural products and connect with sellers.', 'sw' => 'Vinjari bidhaa za kilimo na uwasiliane na wauzaji.'],
    'buyer' => ['en' => 'Find produce and connect with farmers and suppliers.', 'sw' => 'Tafuta mazao na uwasiliane na wakulima na wasambazaji.'],
    'transport_provider' => ['en' => 'Present transport services and connect with delivery requests.', 'sw' => 'Onyesha huduma za usafiri na upokee maombi ya usafirishaji.'],
    'input_supplier' => ['en' => 'Show farm inputs and connect with agricultural customers.', 'sw' => 'Onyesha pembejeo za kilimo na uwasiliane na wateja.'],
    'manufacturer' => ['en' => 'Connect agricultural processing with suppliers and markets.', 'sw' => 'Unganisha usindikaji wa kilimo na wasambazaji pamoja na masoko.'],
    'warehouse_provider' => ['en' => 'Present storage services to produce owners and traders.', 'sw' => 'Onyesha huduma za uhifadhi kwa wenye mazao na wafanyabiashara.'],
    'retailer' => ['en' => 'Source agricultural goods and manage retail opportunities.', 'sw' => 'Pata bidhaa za kilimo na simamia fursa za rejareja.'],
    'agribusiness' => ['en' => 'Coordinate produce trading and value-chain connections.', 'sw' => 'Ratibu biashara ya mazao na miunganisho ya mnyororo wa thamani.'],
    'cooperative' => ['en' => 'Organize member activity and collective market links.', 'sw' => 'Panga shughuli za wanachama na miunganisho ya masoko ya pamoja.'],
    'researcher' => ['en' => 'Share agricultural research and connect with sector partners.', 'sw' => 'Shiriki utafiti wa kilimo na uwasiliane na washirika wa sekta.'],
    'extension_officer' => ['en' => 'Support farmers with practical agricultural guidance.', 'sw' => 'Saidia wakulima kwa mwongozo wa vitendo wa kilimo.'],
    'veterinary_officer' => ['en' => 'Offer livestock health services and connect with farmers.', 'sw' => 'Toa huduma za afya ya mifugo na uwasiliane na wakulima.'],
    'financial_institution' => ['en' => 'Connect agricultural finance services with potential clients.', 'sw' => 'Unganisha huduma za fedha za kilimo na wateja watarajiwa.'],
    'insurance_provider' => ['en' => 'Present agricultural cover and connect with growers.', 'sw' => 'Onyesha bima ya kilimo na uwasiliane na wakulima.'],
    'government_officer' => ['en' => 'Share public programmes and connect with agriculture stakeholders.', 'sw' => 'Shiriki mipango ya umma na uwasiliane na wadau wa kilimo.'],
    'ngo_partner' => ['en' => 'Coordinate agricultural programmes and development partnerships.', 'sw' => 'Ratibu mipango ya kilimo na ushirikiano wa maendeleo.'],
    'agricultural_service_provider' => ['en' => 'Offer machinery, irrigation and other farm services.', 'sw' => 'Toa huduma za mashine, umwagiliaji na huduma nyingine za shamba.'],
    'strategic_partner' => ['en' => 'Build a tailored partnership with VAYUMA.', 'sw' => 'Jenga ushirikiano maalum na VAYUMA.'],
];
$categoryDescription = $categoryDescriptions[$role][$sw ? 'sw' : 'en']
    ?? $L('A workspace and plan for your selected VAYUMA category.', 'Eneo la kazi na mpango wa aina uliyochagua kwenye VAYUMA.');
$heroAccessible = $subscription ? subscription_is_accessible($subscription) : false;
$trialDays = (int)($subscription['trial_days'] ?? 0);
$trialEligible = $subscription && $paid && $priceConfigured && $trialDays > 0 && empty($subscription['has_used_trial']) && !$heroAccessible;
$isTrialing = $subscription && $status === 'trialing' && $heroAccessible;
$isActivePaid = $subscription && $paid && $heroAccessible && !$isTrialing;
$categoryName = (string)($subscription['stakeholder_name'] ?? 'VAYUMA');
$trialEndsTs = !empty($subscription['trial_ends_at']) ? strtotime((string)$subscription['trial_ends_at']) : false;
$trialDaysLeft = $trialEndsTs ? max(0, (int)ceil(($trialEndsTs - time()) / 86400)) : 0;
$trialPct = ($isTrialing && $trialDays > 0) ? max(4, min(100, (int)round($trialDaysLeft / $trialDays * 100))) : 0;
$heroState = $subscriptionUnavailable ? 'unavailable'
    : ($paid && !$priceConfigured ? 'price-unavailable' : ($trialEligible ? 'gift' : ($isTrialing ? 'trialing' : ($isActivePaid ? 'active' : ($subscription && !$paid ? 'plan' : ($subscription ? 'renew' : 'none'))))));
$checkIcon = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12 5 5 9-10"/></svg>';
?>
<section class="vy-trial-hero vy-trial-hero--<?= h($heroState) ?>" aria-labelledby="trial-hero-title">
  <?php if ($heroState === 'gift'): ?>
    <div class="vy-gift" aria-hidden="true"><svg viewBox="0 0 24 24" width="30" height="30" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="8" width="18" height="13" rx="2"/><path d="M3 12h18M12 8v13"/><path d="M12 8c-2-3-6-4-6-1.5S10 8 12 8Zm0 0c2-3 6-4 6-1.5S14 8 12 8Z"/></svg></div>
    <span class="vy-trial-tag"><?= h(t('join_tag')) ?></span>
    <h2 id="trial-hero-title"><?= h($L('Your 61 free days are ready to claim', 'Siku zako 61 za bure ziko tayari kudaiwa')) ?></h2>
    <p><?= h($L('A full 61 days of your ' . $categoryName . ' workspace — about two months — on us. No card, no M-Pesa, no automatic charges — claim it and your dashboard opens instantly.', 'Siku 61 kamili za eneo lako la kazi la ' . $categoryName . ' — karibu miezi miwili — bila malipo. Hakuna kadi, hakuna M-Pesa, hakuna makato ya moja kwa moja — dai na dashibodi yako itafunguka mara moja.')) ?></p>
    <ul class="vy-perks">
      <li><?= $checkIcon ?><?= h($L('Full category dashboard', 'Dashibodi kamili ya aina yako')) ?></li>
      <li><?= $checkIcon ?><?= h($L('No payment details needed', 'Hakuna maelezo ya malipo')) ?></li>
      <li><?= $checkIcon ?><?= h(sprintf($L('Ends by itself after %d days', 'Inaisha yenyewe baada ya siku %d'), $trialDays)) ?></li>
    </ul>
    <form method="post" action="claim_trial.php" class="vy-claim-form"><?= vayuma_csrf_field() ?><button class="va-btn va-btn--accent va-btn--lg vy-claim-btn" type="submit"><?= h(sprintf(t('claim_cta'), $trialDays)) ?></button></form>
    <p class="vy-trial-fine"><?= h($L('One claim per account — it is yours whenever you are ready.', 'Dai moja kwa kila akaunti — ni yako wakati wowote ukiwa tayari.')) ?></p>
  <?php elseif ($heroState === 'trialing'): ?>
    <span class="vy-trial-tag vy-trial-tag--live"><span class="vy-live-dot" aria-hidden="true"></span><?= h($L('61 FREE DAYS ACTIVE', 'SIKU 61 ZA BURE ZINAENDELEA')) ?></span>
    <h2 id="trial-hero-title"><?= h($L('Your free plan is on — enjoy it', 'Mpango wako wa bure umeanza — furahia')) ?></h2>
    <div class="vy-countdown">
      <div class="vy-countdown__num"><strong><?= (int)$trialDaysLeft ?></strong><span><?= h($trialDaysLeft === 1 ? $L('day left', 'siku imebaki') : $L('days left', 'siku zimebaki')) ?></span></div>
      <div class="vy-countdown__bar" role="progressbar" aria-valuemin="0" aria-valuemax="<?= $trialDays ?>" aria-valuenow="<?= (int)$trialDaysLeft ?>" aria-label="<?= h($L('Free plan remaining', 'Muda uliobaki wa mpango wa bure')) ?>"><span style="width:<?= $trialPct ?>%"></span></div>
      <p><?= $trialEndsTs ? h(sprintf($L('Ends %s. Nothing is charged automatically.', 'Inaisha %s. Hakuna makato ya moja kwa moja.'), date('j F Y', $trialEndsTs))) : '' ?></p>
    </div>
    <?php if ($dashboardUrl !== null): ?><a href="<?= h($dashboardUrl) ?>" class="va-btn va-btn--accent va-btn--lg"><?= h($L('Go to my dashboard', 'Nenda kwenye dashibodi yangu')) ?> <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a><?php endif; ?>
  <?php elseif ($heroState === 'active'): ?>
    <span class="vy-trial-tag vy-trial-tag--live"><span class="vy-live-dot" aria-hidden="true"></span><?= h($L('PLAN ACTIVE', 'MPANGO UNAENDELEA')) ?></span>
    <h2 id="trial-hero-title"><?= h($L('You are all set', 'Uko tayari')) ?></h2>
    <p><?= h(!empty($subscription['expires_at'])
        ? sprintf($L('Your %s plan is active until %s. Everything in your category is open.', 'Mpango wako wa %s unaendelea hadi %s. Kila kitu katika aina yako kimefunguliwa.'), $categoryName, date('j F Y', strtotime((string)$subscription['expires_at'])))
        : sprintf($L('Your %s plan is active.', 'Mpango wako wa %s unaendelea.'), $categoryName)) ?></p>
    <?php if ($dashboardUrl !== null): ?><a href="<?= h($dashboardUrl) ?>" class="va-btn va-btn--accent va-btn--lg"><?= h($L('Open my dashboard', 'Fungua dashibodi yangu')) ?> <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a><?php endif; ?>
  <?php elseif ($heroState === 'plan'): ?>
    <span class="vy-trial-tag"><?= h($subscription['plan_type'] === 'free' ? $L('FREE PLAN', 'MPANGO WA BURE') : $L('NEGOTIATED PLAN', 'MPANGO MAALUM')) ?></span>
    <h2 id="trial-hero-title"><?= h($subscription['plan_type'] === 'free' ? $L('Your category is free to use', 'Aina yako ni bure kutumia') : $L('Your plan is arranged with VAYUMA', 'Mpango wako umepangwa na VAYUMA')) ?></h2>
    <p><?= h($subscription['plan_type'] === 'free' ? $L('No subscription payment is needed for this category.', 'Hakuna malipo ya usajili yanayohitajika kwa aina hii.') : $L('Access follows the terms agreed for your organisation.', 'Ufikiaji unafuata masharti yaliyokubaliwa kwa shirika lako.')) ?></p>
    <?php if ($dashboardAccessible && $dashboardUrl !== null): ?><a href="<?= h($dashboardUrl) ?>" class="va-btn va-btn--accent va-btn--lg"><?= h(sprintf(t('get_started_cta'), 'VAYUMA')) ?> <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a><?php endif; ?>
  <?php elseif ($heroState === 'renew'): ?>
    <span class="vy-trial-tag"><?= h($L('WELCOME BACK', 'KARIBU TENA')) ?></span>
    <h2 id="trial-hero-title"><?= h($L('Pick up where you left off', 'Endelea ulipoachia')) ?></h2>
    <p><?= h(sprintf($L('Your %s records are safe. Renew your plan to reopen the full workspace — or use this month’s free 24-hour dashboard pass below.', 'Rekodi zako za %s ziko salama. Fanya upya mpango wako kufungua eneo lote la kazi — au tumia pasi ya bure ya saa 24 ya mwezi huu hapa chini.'), $categoryName)) ?></p>
    <a href="#subscription-details" class="va-btn va-btn--accent va-btn--lg"><?= h($L('See my options', 'Angalia chaguo zangu')) ?></a>
  <?php elseif ($heroState === 'unavailable'): ?>
    <h2 id="trial-hero-title"><?= h($L('Plan details are loading slowly', 'Maelezo ya mpango yanachelewa')) ?></h2>
    <p><?= h($L('We could not load your plan just now. Nothing has changed on your account — please try again in a moment.', 'Hatukuweza kupakia mpango wako sasa hivi. Hakuna kilichobadilika kwenye akaunti yako — tafadhali jaribu tena baada ya muda mfupi.')) ?></p>
    <a href="subscription.php" class="va-btn va-btn--outline"><?= h($L('Try again', 'Jaribu tena')) ?></a>
  <?php elseif ($heroState === 'price-unavailable'): ?>
    <h2 id="trial-hero-title"><?= h($L('Your category price is not configured', 'Bei ya aina ya akaunti yako haijawekwa')) ?></h2>
    <p><?= h($L('We cannot show a reliable amount for your plan right now. Please contact VAYUMA support before claiming a trial or making a payment.', 'Hatuwezi kuonyesha kiasi sahihi cha mpango wako kwa sasa. Tafadhali wasiliana na usaidizi wa VAYUMA kabla ya kudai jaribio au kufanya malipo.')) ?></p>
  <?php else: ?>
    <h2 id="trial-hero-title"><?= h($L('Plan information is unavailable', 'Taarifa za mpango hazipatikani')) ?></h2>
    <p><?= h($L('Please try again later or contact VAYUMA support.', 'Tafadhali jaribu tena baadaye au wasiliana na VAYUMA.')) ?></p>
  <?php endif; ?>
</section>
<div class="vy-trial-cards" aria-label="Plan details">
  <section class="vy-trial-card"><h3><?= h(t('value_title')) ?></h3>
    <ul><?php foreach ($valueKeys as $valueKey): ?><li><?= h(t($valueKey)) ?></li><?php endforeach; ?></ul>
    <p class="va-text-xs" style="margin-top:8px;color:#69786E;"><?= h(t('value_note')) ?></p>
  </section>
  <section class="vy-trial-card"><h3>Your category plan</h3>
    <p><?= h($categoryDescription) ?></p>
    <?php if ($subscription && $paid): ?>
      <?php if ($monthlyPriceFormatted !== null): ?><p><strong><?= h($subscriptionCurrency) ?> <?= h($monthlyPriceFormatted) ?></strong> / <?= h(str_replace('_', ' ', $billingInterval)) ?></p><?php else: ?><p><strong>Price unavailable</strong></p><?php endif; ?>
      <p>One 61-day free plan per account, when eligible. Payment after the free plan is not automatic.</p>
    <?php elseif ($subscription && $subscription['plan_type'] === 'free'): ?><p><strong>Free plan · <?= h($subscriptionCurrency) ?> 0</strong></p><p>No subscription payment required for this category.</p>
    <?php elseif ($subscription): ?><p><strong>Negotiated plan · custom price</strong></p><p>Access and any fees follow approved terms.</p>
    <?php else: ?><p>Plan details are unavailable.</p><?php endif; ?>
  </section>
  <section class="vy-trial-card"><h3>Included experience</h3><ul><li>VAYUMA TRIX AI for signed-in members</li><li>Category dashboard, subject to access</li><li>Climate and soil insights when eligible</li></ul><a href="role.php">Explore all categories <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a></section>
</div>
<div class="va-mb-6" id="subscription-details">
  <div class="va-section">
    <div>
      <h1 class="va-section--title">Your Subscription</h1>
      <p class="va-section--sub">Stakeholder: <strong><?= h($subscription['stakeholder_name'] ?? 'Unknown') ?></strong></p>
      <p class="va-section--sub"><?= h($categoryDescription) ?></p>
    </div>
    <span class="va-status va-status--<?= in_array($status, ['active', 'trialing'], true) ? 'active' : ($status === 'payment_due' ? 'payment-due' : ($status === 'expired' ? 'expired' : ($status === 'free_account' ? 'free' : 'negotiated'))) ?>">
      <?= h(subscription_status_label($status)) ?>
    </span>
  </div>
</div>

<nav class="va-subscription-navigation va-mb-4" aria-label="Subscription navigation">
  <?php if ($dashboardAccessible && $dashboardUrl !== null): ?>
    <a href="<?= h($dashboardUrl) ?>" class="va-btn va-btn--outline va-btn--sm"><svg class="vy-arrow vy-arrow--back" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M19 12H5M11 6l-6 6 6 6"/></svg>Back to dashboard</a>
    <a href="<?= h($profileUrl) ?>" class="va-btn va-btn--outline va-btn--sm">Edit profile</a>
  <?php else: ?>
    <a href="<?= h($profileUrl) ?>" class="va-btn va-btn--outline va-btn--sm"><svg class="vy-arrow vy-arrow--back" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M19 12H5M11 6l-6 6 6 6"/></svg>Back to your profile</a>
    <a href="role.php" class="va-btn va-btn--outline va-btn--sm">Choose stakeholder type</a>
  <?php endif; ?>
  <a href="onboarding.php" class="va-btn va-btn--outline va-btn--sm">Staff Access</a>
</nav>
<p class="va-text-muted va-text-sm">Authorized onboarding staff can enter Staff Access without an active subscription.</p>

<?php if ($subscriptionError !== ''): ?>
  <div class="va-toast va-toast--error va-mb-4" role="alert" aria-live="polite">
    <div class="va-toast--title">Payment issue</div>
    <div class="va-toast--msg"><?= h($subscriptionError) ?></div>
  </div>
<?php endif; ?>

<?php if ($trialNotice !== ''): ?><p role="status"><?= h($trialNotice) ?></p><?php endif; ?>
<?php if ($onboardingNotice !== ''): ?><p role="status"><?= h($onboardingNotice) ?></p><?php endif; ?>

<?php if (!$subscription): ?>
  <div class="va-toast va-toast--error" role="alert">
    This stakeholder plan is not configured. Please contact VAYUMA support.
  </div>
<?php else: ?>
<div class="va-card va-card--p va-mb-6">
  <?php if ($paid && !subscription_is_accessible($subscription) && subscription_dashboard_day_accessible($subscription)): ?>
    <h2>Free dashboard access active</h2><p>Your 24-hour dashboard window ends <?= h((new DateTimeImmutable($subscription['dashboard_free_until_utc'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Africa/Nairobi'))->format('d M Y H:i')) ?> Nairobi time. Other subscription features remain restricted.</p>
    <?php if ($dashboardUrl !== null): ?><a href="<?= h($dashboardUrl) ?>" class="va-btn va-btn--primary">Open dashboard</a><?php endif; ?>
  <?php elseif ($paid && $status === 'trialing' && $dashboardAccessible): ?>
    <h2>61-day free plan active</h2>
    <p><?= (int)$remainingDays ?> day<?= (int)$remainingDays === 1 ? '' : 's' ?> remaining.<?php if (!empty($subscription['trial_started_at'])): ?> Your 61-day trial started <?= h(date('d M Y', strtotime((string)$subscription['trial_started_at']))) ?> and ends <?php else: ?> Your trial ends <?php endif; ?><?= h(date('d M Y', strtotime((string)$subscription['trial_ends_at']))) ?> (server UTC).</p>
    <?php if ($monthlyPriceFormatted !== null): ?><p>Your category price is <?= h($subscriptionCurrency) ?> <?= h($monthlyPriceFormatted) ?> / <?= h(str_replace('_', ' ', $billingInterval)) ?> after the trial. Nothing is charged automatically; payment must be started and confirmed.</p><?php endif; ?>
    <?php if ($dashboardUrl !== null): ?><a href="<?= h($dashboardUrl) ?>" class="va-btn va-btn--primary">Continue to dashboard</a><?php endif; ?>
  <?php elseif ($paid && $status === 'active' && $dashboardAccessible && $dashboardUrl !== null): ?>
    <div class="va-text-center va-py-8">
      <div class="va-text-2xl va-font-bold va-text-success">Subscription active</div>
      <?php if ($monthlyPriceFormatted !== null): ?><p class="va-text-muted va-text-sm va-mt-2"><?= h($subscriptionCurrency) ?> <?= h($monthlyPriceFormatted) ?> / <?= h(str_replace('_', ' ', $billingInterval)) ?> for your <?= h($subscription['stakeholder_name'] ?? 'VAYUMA') ?> plan.</p><?php endif; ?>
      <?php if (!empty($subscription['expires_at'])): ?><p class="va-text-muted va-text-sm"><?= (int)$remainingDays ?> day<?= (int)$remainingDays === 1 ? '' : 's' ?> remaining · Access ends <?= h(date('d M Y', strtotime($subscription['expires_at']))) ?></p><?php endif; ?>
      <p class="va-text-muted va-text-sm">Your category records remain saved if access expires.</p>
      <a href="<?= h($dashboardUrl) ?>" class="va-btn va-btn--primary va-btn--sm va-mt-4">Continue to Dashboard</a>
    </div>
  <?php elseif ($paid): ?>
    <div class="va-d-flex va-justify-between va-items-center va-mb-4">
      <div>
        <?php if ($monthlyPriceFormatted !== null): ?><div class="va-text-2xl va-font-bold va-text-primary"><?= h($subscriptionCurrency) ?> <?= h($monthlyPriceFormatted) ?></div><?php else: ?><div class="va-text-2xl va-font-bold va-text-warning">Price unavailable</div><?php endif; ?>
        <div class="va-text-muted va-text-sm">/ <?= h(str_replace('_', ' ', $billingInterval)) ?></div>
      </div>
      <div class="va-text-right">
        <?php if (!empty($subscription['billing_interval'])): ?>
          <div class="va-text-muted va-text-sm">Billing interval: <?= h(ucfirst(str_replace('_', ' ', $billingInterval))) ?></div>
        <?php endif; ?>
        <?php if (!empty($subscription['expires_at'])): ?>
          <div class="va-text-muted va-text-sm">Expires <?= h(date('d M Y', strtotime($subscription['expires_at']))) ?></div>
        <?php endif; ?>
      </div>
    </div>

    <p class="va-text-muted va-text-sm va-mb-4">
      Your plan and price come from the VAYUMA pricing catalogue. Access starts only after payment is verified.
    </p>

    <?php if ($priceConfigured && (int)($subscription['trial_days'] ?? 0) > 0 && empty($subscription['has_used_trial']) && !subscription_is_accessible($subscription)): ?>
      <form method="post" action="claim_trial.php">
        <?= vayuma_csrf_field() ?>
        <button class="va-btn va-btn--primary" type="submit"><?= h(sprintf(t('claim_cta'), (int)($subscription['trial_days'] ?? 30))) ?></button>
      </form>
    <?php endif; ?>
    <?php if (subscription_is_accessible($subscription)): ?><?php elseif (!$freeDayUsed): ?><form method="post" action="claim_dashboard_day.php" class="va-mt-4"><?= vayuma_csrf_field() ?><button class="va-btn va-btn--outline" type="submit">Claim 24 hours of dashboard access this month</button></form><?php else: ?><p>This month’s free dashboard access has been used.</p><?php endif; ?>
    <p class="va-text-muted va-text-sm">One dashboard-only window per Nairobi calendar month; it does not unlock paid features.</p>
    <section class="vy-payment-options" aria-labelledby="vy-payment-options-title" role="status">
      <h3 id="vy-payment-options-title"><?= h($L('Payment options', 'Chaguo za malipo')) ?></h3>
      <div class="vy-payment-options__row">
        <span class="vy-payment-options__label"><?= h($paymentProcessingEnabled && $enabledPaymentMethodsText !== ''
            ? $L('Paystack checkout · ', 'Malipo ya Paystack · ') . $enabledPaymentMethodsText
            : $L('Paystack checkout', 'Malipo ya Paystack')) ?></span>
        <span class="vy-payment-options__state"><?= h($paymentProcessingEnabled && $enabledPaymentMethodsText !== ''
            ? $L('Available', 'Inapatikana') : $L('Temporarily unavailable', 'Hayapatikani kwa sasa')) ?></span>
      </div>
      <?php if ($pendingPaystackPayment): ?>
        <div class="va-alert va-alert--warning" role="status" style="margin-top:12px;">
          <strong><?= h($L('Payment pending verification', 'Malipo yanasubiri uthibitisho')) ?></strong>
          <p><?= h($L('Do not start another payment. Your existing checkout is still linked to this plan.', 'Usianzishe malipo mengine. Malipo yako ya sasa bado yameunganishwa na mpango huu.')) ?></p>
          <p><?= h(strtoupper((string)($pendingPaystackPayment['currency'] ?? $subscriptionCurrency))) ?> <?= h(number_format((float)($pendingPaystackPayment['amount'] ?? 0), 2)) ?> · <?= h(ucfirst(str_replace('_', ' ', (string)($pendingPaystackPayment['billing_interval'] ?? $billingInterval)))) ?></p>
          <?php if (vayuma_payment_configuration_ready() && trim((string)($pendingPaystackPayment['paystack_reference'] ?? '')) !== ''): ?>
            <form method="post" action="paystack_subscription_resume.php" style="display:grid;gap:10px;margin-top:12px;">
              <?= vayuma_csrf_field() ?>
              <input type="hidden" name="payment_id" value="<?= (int)$pendingPaystackPayment['id'] ?>">
              <button type="submit" class="va-btn va-btn--primary"><?= h($L('Resume existing Paystack checkout', 'Endelea na malipo yaliyopo ya Paystack')) ?></button>
            </form>
          <?php else: ?>
            <p><?= h($L('The checkout link is not available yet. Do not create another payment; check this page again shortly.', 'Kiungo cha malipo bado hakipatikani. Usianzishe malipo mengine; kagua ukurasa huu tena hivi karibuni.')) ?></p>
          <?php endif; ?>
        </div>
      <?php elseif ($paystackRenewalDue && $priceConfigured && $paymentProcessingEnabled && $enabledPaymentMethodsText !== ''): ?>
        <form method="post" action="paystack_subscribe.php" style="display:grid;gap:10px;margin-top:12px;">
          <?= vayuma_csrf_field() ?>
          <input type="hidden" name="expected_amount" value="<?= h($monthlyPriceFormatted ?? '') ?>">
          <input type="hidden" name="expected_currency" value="<?= h($subscriptionCurrency) ?>">
          <input type="hidden" name="expected_interval" value="<?= h($billingInterval) ?>">
          <label for="paystackReceiptEmail">Email for your Paystack receipt</label>
          <input id="paystackReceiptEmail" name="email" type="email" maxlength="254" required autocomplete="email" value="<?= h($_SESSION['email'] ?? '') ?>">
          <button type="submit" class="va-btn va-btn--primary">Pay <?= h($subscriptionCurrency) ?> <?= h($monthlyPriceFormatted ?? '0.00') ?> for <?= h(str_replace('_', ' ', $billingInterval)) ?></button>
          <small class="va-text-muted"><?= h($L('One-time payment only. No automatic future charges.', 'Malipo ya mara moja pekee. Hakuna makato ya kiotomatiki baadaye.')) ?></small>
        </form>
      <?php else: ?>
        <p><?= h($L('Secure Paystack checkout is temporarily unavailable because this merchant account has no confirmed payment methods. Renewals remain one-time and manual; access activates only after server verification.', 'Malipo salama ya Paystack hayapatikani kwa sasa kwa sababu hakuna njia za malipo zilizothibitishwa kwa akaunti hii. Malipo ya upya ni ya mara moja na hufanywa kwa hiari; ufikiaji huwashwa baada ya uthibitisho wa seva.')) ?></p>
      <?php endif; ?>
      <p><?= h($L('This is a one-time term payment. Automatic renewals are not enabled.', 'Haya ni malipo ya mara moja kwa muda wa mpango. Malipo ya kiotomatiki hayajawezeshwa.')) ?></p>
    </section>

  <?php elseif ($subscription['plan_type'] === 'free'): ?>
    <div class="va-text-center va-py-8">
      <div class="va-text-3xl va-font-bold va-text-success">Free</div>
      <?php if ($dashboardAccessible && $dashboardUrl !== null): ?>
        <div class="va-text-muted va-text-sm va-mt-2">This account does not require payment. Your access is active.</div>
        <a href="<?= h($dashboardUrl) ?>" class="va-btn va-btn--primary va-btn--sm va-mt-4">Continue to Dashboard</a>
      <?php else: ?>
        <div class="va-text-muted va-text-sm va-mt-2">This free plan is not currently active. Please contact VAYUMA support.</div>
      <?php endif; ?>
    </div>
  <?php else: ?>
    <div class="va-text-center va-py-8">
      <div class="va-text-3xl va-font-bold va-text-warning">Custom</div>
      <div class="va-text-muted va-text-sm va-mt-2">Your account uses a negotiated plan.</div>
      <?php if ($dashboardAccessible && $dashboardUrl !== null): ?>
        <p class="va-text-muted va-text-sm va-mt-4">Your negotiated plan has been approved.</p>
        <a href="<?= h($dashboardUrl) ?>" class="va-btn va-btn--primary va-btn--sm va-mt-4">Continue to Dashboard</a>
      <?php elseif ($status === 'negotiated_plan'): ?>
        <p class="va-text-muted va-text-sm va-mt-4">Your account is awaiting manual VAYUMA approval. No payment is due until your plan is approved.</p>
      <?php else: ?>
        <p class="va-text-muted va-text-sm va-mt-4">This negotiated plan is not currently active. Please contact VAYUMA support.</p>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<section class="va-card va-card--p va-mb-6" aria-labelledby="billing-glance-title">
  <h2 id="billing-glance-title">Your billing at a glance</h2>
  <?php if ($subscriptionUnavailable || !$subscription): ?>
    <p class="va-text-muted va-text-sm">Plan details are temporarily unavailable. Your receipts below remain accurate.</p>
  <?php else: ?>
    <div class="va-admin-metrics" style="margin:10px 0 4px;">
      <div class="va-admin-metric">
        <strong><?= ($subscription['plan_type'] ?? '') === 'free' ? 'Free · ' . h($subscriptionCurrency) . ' 0' : (($subscription['plan_type'] ?? '') === 'negotiated' ? 'Negotiated' : ($monthlyPriceFormatted !== null ? h($subscriptionCurrency) . ' ' . h($monthlyPriceFormatted) : 'Price unavailable')) ?></strong>
        <span><?= ($subscription['plan_type'] ?? '') === 'free' ? 'No payment required for your category' : (($subscription['plan_type'] ?? '') === 'negotiated' ? 'Custom terms agreed with VAYUMA' : ($monthlyPriceFormatted !== null ? 'Per ' . h(str_replace('_', ' ', (string)$billingInterval)) . ' — your category plan price' : 'Contact VAYUMA support to confirm the price')) ?></span>
      </div>
      <div class="va-admin-metric">
        <strong><?= h(ucfirst(str_replace('_', ' ', (string)$status))) ?></strong>
        <span>Current subscription state</span>
      </div>
      <?php if (!empty($subscription['trial_started_at'])): ?>
      <div class="va-admin-metric">
        <strong><?= h(date('d M Y', strtotime((string)$subscription['trial_started_at']))) ?></strong>
        <span>Trial started (server UTC)</span>
      </div>
      <?php endif; ?>
      <div class="va-admin-metric">
        <?php if ($remainingDays !== null): ?>
          <strong><?= (int)$remainingDays ?> day<?= (int)$remainingDays === 1 ? '' : 's' ?></strong>
          <span><?= ($status ?? '') === 'trialing' ? 'Free trial remaining' : 'Paid access remaining' ?></span>
        <?php elseif (($subscription['plan_type'] ?? '') === 'free'): ?>
          <strong>No expiry</strong><span>Free category access</span>
        <?php elseif (($subscription['plan_type'] ?? '') === 'negotiated'): ?>
          <strong><?= $dashboardAccessible ? 'As agreed' : 'Pending' ?></strong><span>Negotiated access period</span>
        <?php elseif (($status ?? '') === 'active'): ?>
          <strong>No expiry date</strong><span>Access is active</span>
        <?php elseif (($status ?? '') === 'trialing'): ?>
          <strong>Not available</strong><span>Trial end date not recorded</span>
        <?php else: ?>
          <strong>0 days</strong><span>No active access period</span>
        <?php endif; ?>
      </div>
      <div class="va-admin-metric">
        <strong><?= $accessEndsTs !== false ? h(date('d M Y', $accessEndsTs)) : '—' ?></strong>
        <span><?= ($status ?? '') === 'trialing' ? 'Trial ends' : ((($status ?? '') === 'active' && ($subscription['plan_type'] ?? '') !== 'free') ? 'Paid access until' : 'Access ends') ?></span>
      </div>
    </div>
    <p class="va-text-xs va-text-muted" style="margin:4px 0 0;">A trial or paid period ends on the date shown. a dash means that state does not apply to you. VAYUMA does not charge automatically; renewals require a confirmed payment.</p>
  <?php endif; ?>
</section>

<section class="va-card va-card--p va-mb-6" aria-labelledby="subscription-receipts-title">
  <h2 id="subscription-receipts-title">Billing history</h2>
  <p class="va-text-muted va-text-sm" style="margin-top:0;">Confirmed payments only. Every row links to a full receipt.</p>
  <?php if ($receiptsUnavailable): ?>
    <p class="va-text-muted va-text-sm">Billing history is temporarily unavailable. Please try again later.</p>
  <?php elseif (!$receipts): ?>
    <p class="va-text-muted va-text-sm">No confirmed subscription payments yet. After your first payment, every receipt is listed here.</p>
  <?php else: ?>
    <div class="va-table-scroll" tabindex="0" role="region" aria-label="Billing history, scroll horizontally"><table class="va-table">
      <thead><tr><th>Date paid</th><th>Amount</th><th>Method</th><th>Reference</th><th>Receipt</th></tr></thead>
      <tbody>
        <?php foreach ($receipts as $receipt): ?>
          <tr>
            <td><?= !empty($receipt['paid_at']) ? h(substr((string)$receipt['paid_at'], 0, 10)) : '—' ?></td>
            <td><strong><?= h(strtoupper((string)($receipt['currency'] ?? 'KES'))) ?> <?= number_format((float)$receipt['amount'], 2) ?></strong></td>
            <td><?= h(ucfirst((string)($receipt['payment_method'] ?? 'mpesa'))) ?></td>
            <td><?= !empty($receipt['mpesa_receipt_number']) ? h((string)$receipt['mpesa_receipt_number']) : (!empty($receipt['transaction_reference']) ? h((string)$receipt['transaction_reference']) : '—') ?></td>
            <td><a class="va-btn va-btn--outline va-btn--sm" href="subscription_receipt.php?payment_id=<?= (int)$receipt['id'] ?>">View receipt</a></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
</section>

<!-- Toast container for payment notifications -->
<div id="vaToastContainer" style="position:fixed;top:var(--va-space-4);right:var(--va-space-4);z-index:60;"></div>

<script>
// ── Toast notification for payment flow ──
function vaShowToast(message, type) {
    const container = document.getElementById('vaToastContainer');
    const t = document.createElement('div');
    t.className = 'va-toast va-toast--' + type;
    const esc = document.createElement('div');
    esc.textContent = message;
    t.innerHTML = '<div class="va-toast--title">' + (type === 'success' ? 'Success' : type === 'error' ? 'Error' : 'Notice') + '</div>' +
                  '<div class="va-toast--msg">' + esc.innerHTML + '</div>';
    container.appendChild(t);
    setTimeout(() => {
        t.style.opacity = '0';
        t.style.transform = 'translateX(100%)';
        setTimeout(() => t.remove(), 300);
    }, 5000);
}

// ── Button loading state ──
function vaSetButtonLoading(btn, loading) {
    if (loading) {
        btn.disabled = true;
        btn.dataset.vaOrig = btn.innerHTML;
        btn.innerHTML = '<span style="display:inline-block;width:16px;height:16px;border:2px solid rgba(255,255,255,0.3);border-radius:50%;border-top-color:#fff;animation:spin 1s linear infinite;"></span>';
    } else {
        btn.disabled = false;
        if (btn.dataset.vaOrig) {
            btn.innerHTML = btn.dataset.vaOrig;
            delete btn.dataset.vaOrig;
        }
    }
}

// ── Poll payment status ──
function vaPollSubscriptionStatus(paymentId, maxPolls = 30) {
    let polls = 0;
    const interval = setInterval(async () => {
        polls++;
        try {
            const res = await fetch('api/subscription_status.php?payment_id=' + paymentId);
            const data = await res.json();
            if (data.ok) {
                if (data.saved) {
                    clearInterval(interval);
                    vaShowToast('Subscription activated successfully!', 'success');
                    // The server-side dashboard guard still verifies the user's entitlement.
                    setTimeout(() => window.location.href = 'dashboard.php', 1500);
                } else if (data.status === 'failed') {
                    clearInterval(interval);
                    vaShowToast('Payment failed. Please try again.', 'error');
                } else if (data.status === 'error') {
                    clearInterval(interval);
                    vaShowToast(data.error || 'Payment error.', 'error');
                }
                // Still pending - keep polling
            } else {
                clearInterval(interval);
                vaShowToast('Unable to check payment status.', 'error');
            }
        } catch (e) {
            // Network error - keep polling until max
        }
        if (polls >= maxPolls) {
            clearInterval(interval);
            vaShowToast('Payment is taking longer than expected. Please check your orders.', 'error');
        }
    }, 3000);
}

// ── Wire payment buttons ──
document.addEventListener('DOMContentLoaded', function() {
    document.querySelectorAll('form[action="subscription_stkpush.php"] button[type="submit"]').forEach(function(button) {
        button.addEventListener('click', function() {
            vaSetButtonLoading(button, true);
        });
    });
});
</script>

<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
