<?php
/**
 * VAYUMA TRIX — Annual / Seasonal Farm Report (Pillar 5).
 * Summarizes yield performance, revenue, climate resilience, milestones and
 * community impact for the current season.
 */
session_start();
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/role_routes.php';
require_once __DIR__ . '/includes/milestone_engine.php';
$simpleShellOnly = true;
$showSidebarMenu = isset($_SESSION['user_id']) && ($_SESSION['logged_in'] ?? false) === true;
$dashboardShell = $showSidebarMenu;
$showNav = false;
$pageTitle = 'Farm Report';
require_once __DIR__ . '/includes/ui_simple.php';
require_once __DIR__ . '/config/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: login.php?return_to=farm_report.php');
    exit;
}

$userId = (int)$_SESSION['user_id'];
// Trigger a milestone scan so the report reflects the latest progress.
vayuma_milestone_scan($conn, $userId);
$report = vayuma_milestone_annual_report($conn, $userId);
$milestones = vayuma_milestone_for_user($conn, $userId, 8);
$next = vayuma_milestone_next($conn, $userId);

$e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
?>

<div class="va-section va-mb-6">
  <h1 class="va-section--title va-text-2xl">Season Farm Report</h1>
  <p class="va-section--sub va-mb-0">Your <?= (int)$report['year'] ?> season at a glance — performance, resilience and the progress you have celebrated.</p>
</div>

<!-- Highlights hero -->
<section class="va-card va-card--hero va-mb-6">
  <div class="va-text-xs va-text-muted va-mb-2">Season highlights</div>
  <ul class="va-list-clean va-mb-0">
    <?php foreach ($report['highlights'] as $h): ?>
      <li><?= $e($h) ?></li>
    <?php endforeach; ?>
  </ul>
</section>

<!-- Metrics -->
<section class="va-dash-stats va-mb-6">
  <div class="va-dash-stat">
    <div class="va-dash-stat-icon"><svg class="va-icon" width="24" height="24" aria-hidden="true"><use href="frontend/images/icons.svg#va-icon-wheat"/></svg></div>
    <h3>Active farms</h3>
    <div class="va-dash-number"><?= (int)$report['active_farms'] ?></div>
    <div class="va-dash-description"><?= count($report['crops_grown']) ?> crop(s): <?= $e(implode(', ', $report['crops_grown']) ?: '—') ?></div>
  </div>
  <div class="va-dash-stat">
    <div class="va-dash-stat-icon"><svg class="va-icon" width="24" height="24" aria-hidden="true"><use href="frontend/images/icons.svg#va-icon-basket"/></svg></div>
    <h3>Harvest units</h3>
    <div class="va-dash-number"><?= (int)$report['harvest_units'] ?></div>
    <div class="va-dash-description">Units supplied this season</div>
  </div>
  <div class="va-dash-stat">
    <div class="va-dash-stat-icon"><svg class="va-icon" width="24" height="24" aria-hidden="true"><use href="frontend/images/icons.svg#va-icon-balance"/></svg></div>
    <h3>Revenue</h3>
    <div class="va-dash-number">KSh <?= number_format((float)$report['revenue'], 2) ?></div>
    <div class="va-dash-description"><?= (int)$report['orders_completed'] ?> completed order(s)</div>
  </div>
  <div class="va-dash-stat">
    <div class="va-dash-stat-icon"><svg class="va-icon" width="24" height="24" aria-hidden="true"><use href="frontend/images/icons.svg#va-icon-star"/></svg></div>
    <h3>Reputation</h3>
    <div class="va-dash-number"><?= (int)$report['reputation_score'] ?></div>
    <div class="va-dash-description">Trust score</div>
  </div>
</section>

<div class="va-dash-content-grid va-mk-split-320">
  <div class="va-d-flex va-col va-gap-6">
    <!-- Climate resilience -->
    <section class="va-card va-card--p va-mb-4">
      <h2 class="va-section--title va-mb-3">Climate resilience</h2>
      <ul class="va-list-clean va-mb-0">
        <?php foreach ($report['climate_notes'] as $note): ?>
          <li><?= $e($note) ?></li>
        <?php endforeach; ?>
      </ul>
    </section>

    <!-- Community impact -->
    <section class="va-card va-card--p va-mb-4">
      <h2 class="va-section--title va-mb-3">Community impact</h2>
      <div class="va-d-grid va-gap-3 va-grid-2col va-text-sm">
        <div><div class="va-text-xs va-text-muted">Verified produce records</div><div class="va-font-bold va-text-lg va-text-primary"><?= (int)$report['verified_produce'] ?></div></div>
        <div><div class="va-text-xs va-text-muted">Milestones celebrated</div><div class="va-font-bold va-text-lg va-text-primary"><?= (int)$report['milestones'] ?></div></div>
      </div>
    </section>
  </div>

  <aside class="va-d-flex va-col va-gap-6">
    <!-- Next milestone -->
    <?php if ($next): ?>
      <section class="va-card va-card--p va-mb-4">
        <div class="va-text-xs va-text-muted va-mb-2">Next milestone</div>
        <div class="va-font-bold va-text-primary va-mb-2"><?= $e($next['label']) ?></div>
        <div class="va-progress" role="progressbar" aria-valuenow="<?= (int)$next['progress'] ?>" aria-valuemin="0" aria-valuemax="100">
          <div class="va-progress-bar" style="width: <?= (int)$next['progress'] ?>%;"></div>
        </div>
        <div class="va-text-xs va-text-muted va-mt-2"><?= (int)$next['current'] ?> of <?= (int)$next['target'] ?></div>
      </section>
    <?php endif; ?>

    <!-- Milestones celebrated -->
    <section class="va-card va-card--p va-mb-4">
      <h2 class="va-section--title va-mb-3">Milestones celebrated</h2>
      <?php if ($milestones === []): ?>
        <p class="va-text-sm va-text-muted va-mb-0">No milestones yet. Your progress will be celebrated here as you farm.</p>
      <?php else: ?>
        <div class="va-d-flex va-col va-gap-3">
          <?php foreach ($milestones as $m): ?>
            <div class="va-mk-feat-item va-p-3">
              <div class="va-font-semibold va-text-sm va-text-primary"><?= $e($m['headline_text']) ?></div>
              <div class="va-text-xs va-text-muted"><?= $m['celebrated_at'] ? $e(date('d M Y', strtotime((string)$m['celebrated_at']))) : '—' ?></div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>
  </aside>
</div>

<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
