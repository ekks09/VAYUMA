<?php
/**
 * VAYUMA — Subscription & 1-Month Free Trial Onboarding (`subscribe.php`).
 *
 * High-conversion subscription discovery page wired directly to VAYUMA's
 * existing billing engine (claim_trial.php → subscription.php). No new
 * auth system, no parallel payment flow — the UI form posts to the
 * existing trial-claim endpoint which already guards paid plans,
 * trial_days, has_used_trial and idempotent conditional writes.
 *
 * Trial state machine (reused from lib/subscription_commercial.php):
 *   vayuma_trial_claimable()  — paid plan, trial_days > 0, not used,
 *                               not currently active, status != trialing.
 *   claim_trial.php           — sets status='trialing',
 *                               trial_ends_at = NOW() + 30 DAYS,
 *                               has_used_trial = 1, CSRF-protected POST.
 *
 * While status='trialing' a top pill shows "Free Trial: X days left".
 */
session_start();
header('Cache-Control: private, no-store');
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/lib/subscription_lib.php';
require_once __DIR__ . '/lib/subscription_commercial.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: login.php');
    exit;
}

$userId = (int)$_SESSION['user_id'];
$role = (string)($_SESSION['role'] ?? '');
$activePage = 'subscribe.php';
$subscriptionError = (string)($_SESSION['subscription_error'] ?? '');
unset($_SESSION['subscription_error']);

$plan = null;
$subscription = null;
$trialClaimable = false;
$trialDays = 0;
$trialEndsAt = null;
$daysLeft = null;

try {
    $subscription = ensure_user_subscription($conn, $userId, $role);
    $plan = subscription_plan_for_role($conn, $role, false);
    if ($plan && ($plan['plan_type'] ?? '') === 'paid') {
        $trialDays = vayuma_trial_days_for_plan($plan);
        $trialClaimable = vayuma_trial_claimable($subscription);
        if (($subscription['status'] ?? '') === 'trialing' && !empty($subscription['trial_ends_at'])) {
            $trialEndsAt = $subscription['trial_ends_at'];
            $daysLeft = max(0, (int)ceil((strtotime($trialEndsAt) - time()) / 86400));
        }
    }
} catch (Throwable $e) {
    error_log('VAYUMA subscribe page unavailable: ' . $e->getMessage());
    $subscriptionError = t('subscription_temporarily_unavailable', 'Subscription page is temporarily unavailable. Please try again later.');
}

if (!function_exists('h')) {
    function h($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}
$kes = number_format((float)($plan['monthly_price'] ?? 0), 2);
$trialEndDate = $trialEndsAt ? date('j F Y', strtotime($trialEndsAt)) : '';
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars((string)($GLOBALS['current_language'] ?? 'en'), ENT_QUOTES, 'UTF-8') ?>">
<head><?php require __DIR__ . '/includes/pwa.php'; ?>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= h(t('subscribe_title', 'Subscription')) ?> | VAYUMA TRIX</title>
<link rel="stylesheet" href="assets/css/components-subscribe.css?v=subscribe-1">
</head>
<body class="va-page">
  <a href="#va-main-content" class="va-skip-link">Skip to main content</a>
  <?php require __DIR__ . '/dashboard_topbar.php'; ?>

  <main class="va-page-main" id="va-main-content">
    <div class="va-container">

      <!-- ===== Hero value header ===== -->
      <header class="vs-hero">
        <div class="vs-hero__band">
          <span class="vs-hero__badge"><?= h(t('subscribe_trial_badge', '30 days free')) ?></span>
        </div>
        <h1 class="vs-hero__title"><?= h(t('subscribe_title', 'Grow with VAYUMA')) ?></h1>
        <p class="vs-hero__copy"><?= h(t('subscribe_copy', 'Weather intelligence, smart calendar, AI agronomic advice and marketplace tools — one plan for your farm.')) ?></p>
        <div class="vs-hero__switch">
          <label class="vs-cycle"><?= h(t('subscribe_monthly', 'Monthly')) ?>
            <input type="radio" name="cycle" value="monthly" checked>
            <span class="vs-cycle__mark"></span>
          </label>
          <label class="vs-cycle"><?= h(t('subscribe_seasonal', 'Seasonal')) ?>
            <input type="radio" name="cycle" value="seasonal">
            <span class="vs-cycle__mark"></span>
          </label>
        </div>
      </header>

      <!-- ===== Trial-remaining pill (while trialing) ===== -->
      <?php if ($subscription && ($subscription['status'] ?? '') === 'trialing' && $daysLeft !== null): ?>
        <div class="vs-trial-pill">
          <span class="vs-trial-pill__dot"></span>
          <strong><?= h(sprintf(t('subscribe_trial_left', 'Free trial: %1$d days left'), $daysLeft)) ?></strong>
          <span><?= h(sprintf(t('subscribe_trial_ends', 'Standard billing of KES %1$s/month starts %2$s'), h($kes), h($trialEndDate))) ?></span>
          <a class="vs-trial-pill__link" href="subscription.php"><?= h(t('manage', 'Manage plan')) ?></a>
        </div>
      <?php endif; ?>

      <!-- ===== Error / notice banner ===== -->
      <?php if ($subscriptionError): ?>
        <div class="vs-notice vs-notice--error"><?= h($subscriptionError) ?></div>
      <?php endif; ?>

      <?php if ($plan): ?>
        <!-- ===== Pricing card (high-contrast, exact KES fee) ===== -->
        <section class="vs-card vs-card--pricing" aria-labelledby="pricing-title">
          <div class="vs-card__head">
            <h2 id="pricing-title" class="vs-card__title"><?= h(t('subscribe_plan', 'Your plan')) ?></h2>
            <span class="vs-card__tier"><?= h(ucfirst(str_replace('_', ' ', $role))) ?></span>
          </div>
          <div class="vs-card__price">
            <span class="vs-card__currency">KES</span>
            <span class="vs-card__amount"><?= h($kes) ?></span>
            <span class="vs-card__per">/ month</span>
          </div>
          <p class="vs-card__note"><?= h(t('subscribe_price_note', 'Billed every 30 days. Cancel anytime.')) ?></p>

          <?php if ($trialClaimable && $trialDays > 0): ?>
            <!-- ===== Free-trial offer (eligible) ===== -->
            <div class="vs-trial-offer">
              <span class="vs-trial-offer__tag"><?= h(t('subscribe_free_trial', 'Free trial')) ?></span>
              <div class="vs-trial-offer__copy">
                <strong><?= h(t('subscribe_zero_due', 'KES 0 due today')) ?></strong><br>
                <span><?= h(sprintf(t('subscribe_free_copy', 'First 30 days FREE, then KES %1$s/month starting %2$s. Cancel anytime.'), h($kes), h($trialEndDate ?: t('subscribe_thirty_days', '30 days from now')))) ?></span>
              </div>
              <form method="post" action="claim_trial.php" class="vs-trial-form">
                <?= vayuma_csrf_field() ?>
                <button class="va-btn va-btn--primary va-btn--large" type="submit"><?= h(t('claim_free_plan', 'Claim 1-Month Free Plan')) ?></button>
              </form>
              <p class="vs-trial-offer__fine"><?= h(t('subscribe_trial_note', 'One-time trial per account. No payment details needed. You will be reminded before it ends.')) ?></p>
            </div>

            <!-- ===== 3-step trial timeline ===== -->
            <div class="vs-timeline" aria-label="<?= h(t('subscribe_trial_timeline', 'Trial timeline')) ?>">
              <div class="vs-step vs-step--done">
                <span class="vs-step__badge">1</span>
                <div>
                  <strong><?= h(t('subscribe_step_today', 'Today')) ?></strong>
                  <p><?= h(t('subscribe_step_today_copy', 'Full access to Weather, Calendar &amp; AI Advisory — KES 0.00')) ?></p>
                </div>
              </div>
              <div class="vs-step vs-step--upcoming">
                <span class="vs-step__badge">2</span>
                <div>
                  <strong><?= h(t('subscribe_step_day23', 'Day 23')) ?></strong>
                  <p><?= h(t('subscribe_step_day23_copy', 'Reminder sent before your trial ends')) ?></p>
                </div>
              </div>
              <div class="vs-step vs-step--upcoming">
                <span class="vs-step__badge">3</span>
                <div>
                  <strong><?= h(t('subscribe_step_day30', 'Day 30')) ?></strong>
                  <p><?= h(sprintf(t('subscribe_step_day30_copy', 'Standard KES %1$s/month billing starts unless canceled'), h($kes))) ?></p>
                </div>
              </div>
            </div>
          <?php elseif (($subscription['status'] ?? '') === 'trialing'): ?>
            <!-- Already trialing — cannot claim again -->
            <div class="vs-notice vs-notice--info">
              <?= h(t('subscribe_trial_active', 'Your free trial is already active. It ends on %1$s.'), h($trialEndDate)) ?>
            </div>
            <a class="va-btn va-btn--primary va-btn--large" href="<?= h(vayuma_role_route($role, 'dashboard') ?? 'farmer_dashboard.php') ?>"><?= h(t('go_to_dashboard', 'Go to Dashboard')) ?></a>
          <?php else: ?>
            <!-- ===== Not eligible — standard subscribe (live payment) ===== -->
            <div class="vs-notice vs-notice--info"><?= h(t('subscribe_not_eligible', 'The free trial is not available for this account.')) ?></div>
            <form method="post" action="subscription_stkpush.php" class="vs-trial-form" novalidate>
              <?= vayuma_csrf_field() ?>
              <label class="sr-only" for="sub-phone">M-Pesa phone number</label>
              <input type="tel" id="sub-phone" name="phone" placeholder="07XX XXX XXX" required pattern="[0-9]{9,12}" minlength="9" maxlength="12">
              <button class="va-btn va-btn--primary va-btn--large" type="submit"><?= h(t('subscribe_subscribe_now', 'Subscribe Now — KES %1$s/mo'), h($kes)) ?></button>
            </form>
            <p class="vs-notice__fine"><?= h(t('subscribe_contact_support', 'Contact VAYUMA support to activate a paid plan.')) ?></p>
          <?php endif; ?>

          <div class="vs-trust">
            <span title="M-Pesa STK Push">📱 M-Pesa</span>
            <span title="Airtel Money">📱 Airtel Money</span>
            <span title="Card">💳 Card</span>
          </div>
        </section>
      <?php else: ?>
        <div class="vs-empty">
          <p><?= h(t('subscribe_no_plan', 'No plan is configured for your category yet. Please contact VAYUMA support.')) ?></p>
        </div>
      <?php endif; ?>

      <!-- ===== FAQ accordion ===== -->
      <section class="vs-card vs-card--faq" aria-labelledby="faq-title">
        <h2 id="faq-title" class="vs-card__title"><?= h(t('faq', 'Frequently asked questions')) ?></h2>
        <details class="vs-faq">
          <summary><?= h(t('faq_cancel', 'Can I cancel anytime?')) ?></summary>
          <p><?= h(t('faq_cancel_answer', 'Yes. Cancel before day 30 and you will not be charged. Your trial runs to its end date.')) ?></p>
        </details>
        <details class="vs-faq">
          <summary><?= h(t('faq_trial_ends', 'What happens when the trial ends?')) ?></summary>
          <p><?= h(sprintf(t('faq_trial_ends_answer', 'Standard billing of KES %1$s/month begins automatically unless you cancel.'), h($kes))) ?></p>
        </details>
        <details class="vs-faq">
          <summary><?= h(t('faq_payment', 'Which payment methods are supported?')) ?></summary>
          <p><?= h(t('faq_payment_answer', 'M-Pesa STK Push, Airtel Money and debit/credit card via VAYUMA’s billing engine.')) ?></p>
        </details>
      </section>

    </div>
  </main>

  <?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
  <?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
</body>
</html>
