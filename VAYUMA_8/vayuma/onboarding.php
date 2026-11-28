<?php
/**
 * VAYUMA TRIX — Role-Aware Onboarding Flow (Pillar 1).
 * Renders role-specific setup steps tailored to the signed-in stakeholder and
 * tracks completion progress.
 */
session_start();
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/role_routes.php';
require_once __DIR__ . '/includes/role_onboarding.php';
require_once __DIR__ . '/includes/csrf.php';
$simpleShellOnly = true;
$showSidebarMenu = isset($_SESSION['user_id']) && ($_SESSION['logged_in'] ?? false) === true;
$dashboardShell = $showSidebarMenu;
$showNav = false;
$pageTitle = 'Setup';
require_once __DIR__ . '/includes/ui_simple.php';
require_once __DIR__ . '/config/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: login.php?return_to=onboarding.php');
    exit;
}

$userId = (int)$_SESSION['user_id'];
$role = (string)($_SESSION['role'] ?? '');
$steps = vayuma_role_onboarding_steps($role);
$state = vayuma_role_onboarding_state($conn, $userId, $role);
$completed = $state['completed_steps'] ?? [];
$skipped = $state['skipped_steps'] ?? [];
if (!is_array($completed)) $completed = [];
if (!is_array($skipped)) $skipped = [];
$percent = vayuma_role_onboarding_percent($state, $steps);
$isComplete = ($state['status'] ?? '') === 'completed' || $percent >= 100;

$e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$onbNotice = (string)($_SESSION['onboarding_notice'] ?? '');
$onbNoticeType = (string)($_SESSION['onboarding_notice_type'] ?? 'success');
unset($_SESSION['onboarding_notice'], $_SESSION['onboarding_notice_type']);
?>

<?php if ($onbNotice !== ''): ?>
  <div class="va-alert va-alert--<?= $e($onbNoticeType === 'error' ? 'error' : 'success') ?>" role="status"><?= $e($onbNotice) ?></div>
<?php endif; ?>

<div class="va-section va-mb-6">
  <h1 class="va-section--title va-text-2xl">Set up your <?= $e($role) ?> workspace</h1>
  <p class="va-section--sub va-mb-0">Complete the steps below to personalize VAYUMA for how you work. You can skip any step and come back later.</p>
</div>

<!-- Progress -->
<div class="va-card va-card--p va-mb-6">
  <div class="va-d-flex va-justify-between va-items-center va-mb-2">
    <div class="va-font-semibold va-text-primary">Setup progress</div>
    <div class="va-font-bold va-text-primary"><?= (int)$percent ?>%</div>
  </div>
  <div class="va-progress" role="progressbar" aria-valuenow="<?= (int)$percent ?>" aria-valuemin="0" aria-valuemax="100">
    <div class="va-progress-bar" style="width: <?= (int)$percent ?>%;"></div>
  </div>
  <div class="va-text-xs va-text-muted va-mt-2"><?= $isComplete ? 'Your workspace is set up. You can revisit these steps anytime.' : 'Keep going — each step makes VAYUMA more useful to you.' ?></div>
</div>

<!-- Steps -->
<div class="va-d-flex va-col va-gap-3">
  <?php foreach ($steps as $i => $step): ?>
    <?php $done = isset($completed[$step['key']]); $skip = isset($skipped[$step['key']]); ?>
    <div class="va-card va-card--p va-mb-4 <?= $done ? 'va-mk-step--done' : '' ?>">
      <div class="va-d-flex va-items-start va-gap-3">
        <div class="va-mk-step-num <?= $done ? 'va-mk-step-num--done' : '' ?>"><?= $done ? '✓' : ($i + 1) ?></div>
        <div class="va-flex-grow">
          <h2 class="va-text-base va-font-bold va-text-primary va-mb-1"><?= $e($step['label']) ?><?= $skip ? ' <span class="va-text-xs va-text-muted">(skipped)</span>' : '' ?></h2>
          <p class="va-text-sm va-text-secondary va-mb-3"><?= $e($step['description']) ?></p>
          <div class="va-d-flex va-gap-2 va-flex-wrap">
            <?php if (!$done && !$skip): ?>
              <a href="<?= $e($step['href']) ?>" class="va-btn va-btn--primary va-btn--sm">Open step</a>
              <form method="post" action="onboarding_save.php" class="va-inline">
                <?= vayuma_csrf_field() ?>
                <input type="hidden" name="action" value="complete">
                <input type="hidden" name="step" value="<?= $e($step['key']) ?>">
                <button type="submit" class="va-btn va-btn--outline va-btn--sm">Mark complete</button>
              </form>
              <form method="post" action="onboarding_save.php" class="va-inline">
                <?= vayuma_csrf_field() ?>
                <input type="hidden" name="action" value="skip">
                <input type="hidden" name="step" value="<?= $e($step['key']) ?>">
                <button type="submit" class="va-text-sm va-font-semibold va-text-muted va-cursor-pointer">Skip</button>
              </form>
            <?php elseif ($skip): ?>
              <form method="post" action="onboarding_save.php" class="va-inline">
                <?= vayuma_csrf_field() ?>
                <input type="hidden" name="action" value="complete">
                <input type="hidden" name="step" value="<?= $e($step['key']) ?>">
                <button type="submit" class="va-btn va-btn--outline va-btn--sm">Mark complete</button>
              </form>
            <?php else: ?>
              <span class="va-badge va-badge--paid va-text-xs">Completed</span>
              <a href="<?= $e($step['href']) ?>" class="va-text-sm va-font-semibold va-text-primary va-cursor-pointer">Reopen</a>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>
  <?php endforeach; ?>
</div>

<div class="va-d-flex">
  <a href="<?= $e(vayuma_role_route($role, 'dashboard') ?? 'dashboard.php') ?>" class="va-btn va-btn--primary">Go to my dashboard</a>
</div>

<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
