<?php
declare(strict_types=1);

/**
 * VAYUMA — Subscription & 1-Month Free Trial Onboarding (`subscribe.php`).
 *
 * High-conversion, frictionless Paystack / Stripe / Apollo-grade subscription
 * discovery and 1-month free trial onboarding flow wired directly to VAYUMA's
 * existing commercial billing engine (`claim_trial.php`, `subscription.php`,
 * `lib/subscription_lib.php`, `lib/subscription_commercial.php`, and
 * `includes/payment_gate.php`).
 *
 * State Machine Contract:
 *   - Eligible user (`vayuma_trial_claimable($subscription) === true`):
 *       Shows `KES 0 due today`, exact `First 30 days FREE, then KES [EXACT_FEE]/month
 *       starting [Date + 30 days]. Cancel anytime.`, 3-step visual timeline, and
 *       `Claim 1-Month Free Plan` CSRF-protected POST button to `claim_trial.php`.
 *   - Active trial (`status = 'trialing'`):
 *       Shows prominent `Free Trial: X days left` countdown banner + workspace CTA.
 *   - Trial already used (`has_used_trial = 1`) or active paid period:
 *       Never shows the free-trial claim button; renders `Subscribe Now — KES [EXACT_FEE]/mo`
 *       wired to VAYUMA's billing portal (`subscription.php` / `subscription_stkpush.php`).
 */

session_start();
header('Cache-Control: private, no-store, max-age=0');

require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/role_routes.php';
require_once __DIR__ . '/includes/payment_gate.php';
require_once __DIR__ . '/lib/subscription_lib.php';
require_once __DIR__ . '/lib/subscription_commercial.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: login.php');
    exit;
}

if (!function_exists('h')) {
    function h(mixed $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

$userId = (int)$_SESSION['user_id'];
$role = (string)($_SESSION['role'] ?? 'farmer');
$activePage = 'subscribe.php';
$pageTitle = 'Subscription & Free Trial';

$subscriptionError = (string)($_SESSION['subscription_error'] ?? '');
unset($_SESSION['subscription_error']);

$plan = null;
$subscription = null;
$trialClaimable = false;
$trialDays = 30;
$trialEndsAt = null;
$daysLeft = null;

try {
    $subscription = ensure_user_subscription($conn, $userId, $role);
    $plan = subscription_plan_for_role($conn, $role, false);
    if ($plan !== null && ($plan['plan_type'] ?? '') === 'paid') {
        $trialDays = max(1, vayuma_trial_days_for_plan($plan));
        $trialClaimable = vayuma_trial_claimable($subscription);
        if (($subscription['status'] ?? '') === 'trialing' && !empty($subscription['trial_ends_at'])) {
            $trialEndsAt = (string)$subscription['trial_ends_at'];
            $daysLeft = max(0, (int)ceil((strtotime($trialEndsAt) - time()) / 86400));
        }
    }
} catch (Throwable $e) {
    error_log('VAYUMA subscribe.php lookup error: ' . $e->getMessage());
    $subscriptionError = 'Subscription plan details are temporarily unavailable. Please retry in a moment.';
}

$monthlyAmount = (float)($plan['monthly_price'] ?? ($subscription['monthly_price'] ?? 299.00));
// Seasonal (4-month Kenya cropping season) exact fee: 4 months with 10% seasonal savings
$seasonalAmount = round($monthlyAmount * 4 * 0.90, 2);

$kesMonthlyFormatted = number_format($monthlyAmount, 2);
$kesSeasonalFormatted = number_format($seasonalAmount, 2);

$projectedBillingDate = (new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))
    ->modify('+' . $trialDays . ' days')
    ->format('j F Y');
$activeTrialEndFormatted = $trialEndsAt !== null ? date('j F Y', strtotime($trialEndsAt)) : $projectedBillingDate;

$dashboardRoute = vayuma_role_route($role, 'dashboard') ?: 'farmer_dashboard.php';
$paymentLiveEnabled = vayuma_payment_processing_enabled();
$stakeholderLabel = (string)($plan['stakeholder_name'] ?? ucwords(str_replace('_', ' ', $role)));

$planFeatures = match ($role) {
    'farmer' => [
        'Hyper-local Open-Meteo Weather Intelligence & ET₀ water balance',
        'Smart Drag-and-Drop Farm Calendar with recurring task series',
        'Automated Spray-Drift, Leaching & Frost task conflict alerts',
        'KALRO/FAO deterministic crop schedules & AI agronomic briefings',
        'Direct Market Connect produce listings & verified buyer orders',
        'Offline-capable PWA calendar queue with automatic sync',
    ],
    default => [
        'Full access to your ' . $stakeholderLabel . ' workspace & analytics',
        'Verified Market Connect produce discovery, orders & requests',
        'Real-time demand signals & role-tailored AI advisory tools',
        'In-app alerts, order tracking & downloadable billing receipts',
    ],
};

$simpleShellOnly = true;
$showSidebarMenu = ($role === 'farmer');
$dashboardShell = false;
$showNav = false;
$mobileNav = true;

require_once __DIR__ . '/includes/ui_simple.php';
?>
<link rel="stylesheet" href="assets/css/components-subscribe.css?v=subscribe-2">
<script src="assets/vendor/lucide.min.js?v=0.469" defer></script>

<main class="vs-shell" id="va-main-content">
  <div class="vs-wrap">

    <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
      <a href="<?= h($dashboardRoute) ?>" style="display:inline-flex;align-items:center;gap:6px;color:var(--sub-sub);text-decoration:none;font-size:0.85rem;font-weight:600;">
        <i data-lucide="arrow-left" width="16" height="16" aria-hidden="true"></i>
        <span>Back to Workspace</span>
      </a>
      <a href="subscription.php" style="color:var(--sub-muted);text-decoration:none;font-size:0.825rem;font-weight:600;">
        Billing History &amp; Receipts &rarr;
      </a>
    </div>

    <!-- Active Trial Countdown Pill (shown whenever status = 'trialing') -->
    <?php if (($subscription['status'] ?? '') === 'trialing' && $daysLeft !== null): ?>
      <div class="vs-trial-pill" role="status">
        <span class="vs-trial-pill__dot" aria-hidden="true"></span>
        <strong>Free Trial: <?= $daysLeft ?> day<?= $daysLeft === 1 ? '' : 's' ?> left</strong>
        <span>· Standard KES <?= h($kesMonthlyFormatted) ?>/month starts <?= h($activeTrialEndFormatted) ?></span>
        <a class="vs-trial-pill__link" href="subscription.php">Manage Plan</a>
      </div>
    <?php endif; ?>

    <?php if ($subscriptionError !== ''): ?>
      <div class="vs-notice vs-notice--error" role="alert"><?= h($subscriptionError) ?></div>
    <?php endif; ?>

    <!-- ==================== 1. HERO VALUE HEADER ==================== -->
    <header class="vs-hero">
      <span class="vs-hero__badge">
        <i data-lucide="sparkles" width="14" height="14" aria-hidden="true"></i>
        <span><?= $trialClaimable ? $trialDays . '-Day Free Trial Available' : 'Transparent Kenyan Agritech Pricing' ?></span>
      </span>
      <h1 class="vs-hero__title">Precision Farming &amp; Market Access in One Plan</h1>
      <p class="vs-hero__copy">
        Real-time Open-Meteo agronomic weather, smart recurring crop calendars, weather-linked spray advisories, and direct marketplace trade — priced clearly in Kenya Shillings.
      </p>

      <!-- Monthly vs Seasonal Billing Cycle Switch -->
      <div class="vs-cycle-switch" role="tablist" aria-label="Billing cycle">
        <button
          type="button"
          role="tab"
          class="vs-cycle-btn is-active"
          aria-selected="true"
          data-vs-cycle="monthly"
          data-vs-price="<?= h($kesMonthlyFormatted) ?>"
          data-vs-period="/ month"
          data-vs-note="Billed every 30 days in Kenya Shillings. Cancel anytime."
        >
          Monthly
        </button>
        <button
          type="button"
          role="tab"
          class="vs-cycle-btn"
          aria-selected="false"
          data-vs-cycle="seasonal"
          data-vs-price="<?= h($kesSeasonalFormatted) ?>"
          data-vs-period="/ 4-mo season"
          data-vs-note="Covers a full 4-month cropping season (10% seasonal savings). Cancel anytime."
        >
          Seasonal <span class="vs-cycle-save">Save 10%</span>
        </button>
      </div>
    </header>

    <?php if ($plan === null): ?>
      <section class="vs-card">
        <p style="margin:0;color:var(--sub-muted);">No subscription plan is configured for your account category yet. Please visit <a href="help_support.php" style="color:var(--sub-lime);">Help &amp; Support</a>.</p>
      </section>
    <?php elseif (($plan['plan_type'] ?? '') === 'free'): ?>
      <section class="vs-card vs-card--featured">
        <div class="vs-plan-head">
          <h2 class="vs-plan-name"><?= h($stakeholderLabel) ?> Plan</h2>
          <span class="vs-plan-role-chip">Complimentary Institutional Access</span>
        </div>
        <div class="vs-price-row">
          <span class="vs-price-currency">KES</span>
          <span class="vs-price-amount">0.00</span>
          <span class="vs-price-period">/ month</span>
        </div>
        <p class="vs-price-caption">Your institutional category carries permanent free access on VAYUMA.</p>
        <a class="vs-cta-btn" href="<?= h($dashboardRoute) ?>">Continue to Workspace</a>
      </section>
    <?php elseif (($plan['plan_type'] ?? '') === 'negotiated'): ?>
      <section class="vs-card vs-card--featured">
        <div class="vs-plan-head">
          <h2 class="vs-plan-name"><?= h($stakeholderLabel) ?> Partner Plan</h2>
          <span class="vs-plan-role-chip">Custom Partner Agreement</span>
        </div>
        <p class="vs-price-caption">Your organization operates under a tailored VAYUMA partnership agreement.</p>
        <a class="vs-cta-btn" href="subscription.php">View Partnership Status</a>
      </section>
    <?php else: ?>
      <!-- ==================== 2. TRANSPARENT KES PRICING CARD ==================== -->
      <section class="vs-card vs-card--featured" aria-labelledby="vsPlanHeading">
        <div class="vs-plan-head">
          <h2 class="vs-plan-name" id="vsPlanHeading">VAYUMA TRIX Pro · <?= h($stakeholderLabel) ?></h2>
          <span class="vs-plan-role-chip"><?= h($stakeholderLabel) ?> Tier</span>
        </div>

        <div class="vs-price-row">
          <span class="vs-price-currency">KES</span>
          <span class="vs-price-amount" id="vsPriceAmount"><?= h($kesMonthlyFormatted) ?></span>
          <span class="vs-price-period" id="vsPricePeriod">/ month</span>
        </div>
        <p class="vs-price-caption" id="vsPriceNote">Billed every 30 days in Kenya Shillings. Cancel anytime.</p>

        <ul class="vs-features" aria-label="Included capabilities">
          <?php foreach ($planFeatures as $feat): ?>
            <li>
              <span class="vs-features__check" aria-hidden="true">✓</span>
              <span><?= h($feat) ?></span>
            </li>
          <?php endforeach; ?>
        </ul>

        <!-- ==================== 3. ELIGIBLE vs INELIGIBLE TRIAL / SUBSCRIBE CTA ==================== -->
        <?php if ($trialClaimable): ?>
          <!-- Eligible for 1-Month Free Trial -->
          <div class="vs-offer-box">
            <div class="vs-offer-top">
              <span class="vs-zero-due">KES 0 due today</span>
              <span class="vs-offer-tag">1st Month Free</span>
            </div>
            <p class="vs-offer-terms">
              First <?= $trialDays ?> days <strong>FREE</strong>, then <strong>KES <?= h($kesMonthlyFormatted) ?>/month</strong> starting <strong><?= h($projectedBillingDate) ?></strong>. Cancel anytime. No M-Pesa PIN or card required today.
            </p>
            <form method="post" action="claim_trial.php">
              <?= vayuma_csrf_field() ?>
              <button type="submit" class="vs-cta-btn" data-busy-label="Activating your 30-day trial…">
                <span>Claim 1-Month Free Plan</span>
                <i data-lucide="arrow-right" width="18" height="18" aria-hidden="true"></i>
              </button>
            </form>
          </div>

          <!-- 3-Step Visual Trial Timeline -->
          <div class="vs-timeline" aria-label="How your 30-day free trial works">
            <div class="vs-step vs-step--today">
              <span class="vs-step__icon">1</span>
              <div>
                <strong>Today — Instant Access</strong>
                <p>Unlock Weather Intelligence, Smart Calendar &amp; AI briefings immediately — KES 0.00 charged today.</p>
              </div>
            </div>
            <div class="vs-step">
              <span class="vs-step__icon">2</span>
              <div>
                <strong>Day 23 — Advance Reminder</strong>
                <p>We notify you 7 days before your trial ends via in-app alert &amp; configured SMS/Email channels.</p>
              </div>
            </div>
            <div class="vs-step">
              <span class="vs-step__icon">3</span>
              <div>
                <strong>Day <?= $trialDays ?> — <?= h($projectedBillingDate) ?></strong>
                <p>Continue seamlessly at standard KES <?= h($kesMonthlyFormatted) ?>/month, or cancel beforehand at zero cost.</p>
              </div>
            </div>
          </div>

        <?php elseif (($subscription['status'] ?? '') === 'trialing'): ?>
          <!-- Trial Currently Running -->
          <div class="vs-offer-box">
            <div class="vs-offer-top">
              <span class="vs-zero-due">Your Free Month is Active</span>
              <span class="vs-offer-tag"><?= (int)$daysLeft ?> Days Remaining</span>
            </div>
            <p class="vs-offer-terms">
              You have full access until <strong><?= h($activeTrialEndFormatted) ?></strong>. Standard rate after trial: <strong>KES <?= h($kesMonthlyFormatted) ?>/month</strong>.
            </p>
            <a class="vs-cta-btn" href="<?= h($dashboardRoute) ?>">
              <span>Open Your Workspace</span>
              <i data-lucide="arrow-right" width="18" height="18" aria-hidden="true"></i>
            </a>
          </div>

        <?php elseif (($subscription['status'] ?? '') === 'active' && subscription_is_accessible($subscription)): ?>
          <!-- Paid Subscription Currently Active -->
          <div class="vs-offer-box">
            <div class="vs-offer-top">
              <span class="vs-zero-due">Subscription Active</span>
              <span class="vs-offer-tag">Paid Access</span>
            </div>
            <p class="vs-offer-terms">
              Your paid subscription is active<?= !empty($subscription['expires_at']) ? ' through <strong>' . h(date('j F Y', strtotime((string)$subscription['expires_at']))) . '</strong>' : '' ?>.
            </p>
            <div style="display:flex;gap:10px;flex-wrap:wrap;">
              <a class="vs-cta-btn" href="<?= h($dashboardRoute) ?>" style="flex:1;">Open Workspace</a>
              <a class="vs-cta-btn" href="subscription.php" style="flex:1;background:transparent;color:var(--sub-sub);border:1px solid rgba(167,243,208,0.3);box-shadow:none;">View Receipts</a>
            </div>
          </div>

        <?php else: ?>
          <!-- Trial already claimed: standard paid subscribe flow -->
          <div class="vs-offer-box">
            <div class="vs-offer-top">
              <span class="vs-zero-due">Standard Monthly Access</span>
              <span class="vs-offer-tag">KES <?= h($kesMonthlyFormatted) ?>/mo</span>
            </div>
            <p class="vs-offer-terms">
              Your one-time 30-day free trial has already been used on this account. Activate or renew your standard plan at <strong>KES <?= h($kesMonthlyFormatted) ?>/month</strong> to restore full access. All your farms, crops, and calendar records are safely preserved.
            </p>
            <?php if ($paymentLiveEnabled): ?>
              <form method="post" action="subscription_stkpush.php" style="display:grid;gap:10px;">
                <?= vayuma_csrf_field() ?>
                <label class="sr-only" for="vsMpesaPhone">M-Pesa Phone Number</label>
                <input
                  type="tel"
                  id="vsMpesaPhone"
                  name="phone"
                  required
                  autocomplete="tel"
                  inputmode="tel"
                  pattern="[0-9+ ]{9,15}"
                  placeholder="Enter M-Pesa number (07XX XXX XXX)"
                  style="background:#0A120E;border:1px solid rgba(167,243,208,0.24);border-radius:12px;padding:12px 14px;color:#FFF;font-size:0.95rem;"
                >
                <button type="submit" class="vs-cta-btn" id="vsSubscribeNowBtn">
                  Subscribe Now — KES <?= h($kesMonthlyFormatted) ?>/mo
                </button>
              </form>
            <?php else: ?>
              <a class="vs-cta-btn" href="subscription.php#subscription-details" id="vsSubscribeNowBtn">
                Subscribe Now — KES <?= h($kesMonthlyFormatted) ?>/mo
              </a>
            <?php endif; ?>
          </div>
        <?php endif; ?>

        <!-- ==================== 4. TRUST SIGNALS & PAYMENT BADGES ==================== -->
        <div class="vs-trust-strip">
          <div class="vs-pay-badges" aria-label="Supported Kenyan and international payment methods">
            <span class="vs-pay-badge vs-pay-badge--mpesa">
              <i data-lucide="smartphone" width="14" height="14" aria-hidden="true"></i>
              <span>M-Pesa STK &amp; Paybill</span>
            </span>
            <span class="vs-pay-badge vs-pay-badge--airtel">
              <i data-lucide="wallet" width="14" height="14" aria-hidden="true"></i>
              <span>Airtel Money</span>
            </span>
            <span class="vs-pay-badge vs-pay-badge--card">
              <i data-lucide="credit-card" width="14" height="14" aria-hidden="true"></i>
              <span>Visa / Mastercard</span>
            </span>
          </div>
          <span style="font-size:0.78rem;color:var(--sub-muted);">
            <i data-lucide="lock" width="13" height="13" style="vertical-align:-2px;" aria-hidden="true"></i>
            256-bit TLS · Instant receipts
          </span>
        </div>
      </section>
    <?php endif; ?>

    <!-- ==================== COLLAPSIBLE FAQ ACCORDION ==================== -->
    <section class="vs-card" aria-labelledby="vsFaqHeading">
      <h2 class="vs-plan-name" id="vsFaqHeading">Frequently Asked Questions</h2>
      <div class="vs-faq-list">
        <details class="vs-faq-item" open>
          <summary>How does the 1-month free trial work?</summary>
          <p>Eligible paid-tier accounts get immediate 30-day access for KES 0.00 today without entering an M-Pesa PIN or card upfront. Each VAYUMA account can claim the free trial once.</p>
        </details>
        <details class="vs-faq-item">
          <summary>Can I cancel anytime before Day 30?</summary>
          <p>Yes. There is no lock-in contract. We send you an advance reminder 7 days before your trial ends, and if you choose not to renew on Day <?= $trialDays ?>, you will never be billed automatically via M-Pesa without your explicit PIN confirmation.</p>
        </details>
        <details class="vs-faq-item">
          <summary>What happens to my farm &amp; calendar data if my plan expires?</summary>
          <p>Your farms, crop histories, calendar events, and marketplace records are never deleted when a trial or monthly cycle ends. Renewing at KES <?= h($kesMonthlyFormatted) ?>/month reopens everything immediately.</p>
        </details>
        <details class="vs-faq-item">
          <summary>Which payment methods are supported in Kenya?</summary>
          <p>VAYUMA's billing engine supports Safaricom M-Pesa (STK Push &amp; Paybill reference), Airtel Money, and Visa/Mastercard via Paystack, with downloadable receipts on your Billing page.</p>
        </details>
      </div>
    </section>

  </div>
</main>

<script>
(function () {
  if (window.lucide && typeof window.lucide.createIcons === 'function') {
    window.lucide.createIcons();
  }
  var btns = document.querySelectorAll('[data-vs-cycle]');
  var amountEl = document.getElementById('vsPriceAmount');
  var periodEl = document.getElementById('vsPricePeriod');
  var noteEl = document.getElementById('vsPriceNote');
  var subNowBtn = document.getElementById('vsSubscribeNowBtn');

  btns.forEach(function (btn) {
    btn.addEventListener('click', function () {
      btns.forEach(function (b) {
        b.classList.toggle('is-active', b === btn);
        b.setAttribute('aria-selected', b === btn ? 'true' : 'false');
      });
      var price = btn.getAttribute('data-vs-price') || '';
      var period = btn.getAttribute('data-vs-period') || '';
      var note = btn.getAttribute('data-vs-note') || '';
      if (amountEl) amountEl.textContent = price;
      if (periodEl) periodEl.textContent = period;
      if (noteEl) noteEl.textContent = note;
      if (subNowBtn) {
        var suffix = btn.getAttribute('data-vs-cycle') === 'seasonal' ? '/season' : '/mo';
        subNowBtn.textContent = 'Subscribe Now — KES ' + price + suffix;
      }
    });
  });
})();
</script>

<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
