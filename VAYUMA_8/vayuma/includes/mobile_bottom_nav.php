<?php
/**
 * VAYUMA — Floating mobile bottom navigation (Step 5 consolidation).
 * Role-aware: primary destinations come from includes/workspace_nav.php
 * (exactly five), secondary services live in an accessible "More" bottom
 * sheet instead of cramming every link into the bar. Safe areas, active
 * states and accessible labels included; hidden on desktop (>=1024px).
 */
if (!function_exists('mnav_h')) {
    function mnav_h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
}
$mnavRole = (string)($_SESSION['role'] ?? (isset($userRole) ? $userRole : ''));
require_once __DIR__ . '/workspace_nav.php';
$mnavNav = vayuma_workspace_nav($mnavRole);
$mnavCurrent = isset($activePage) ? strtok((string)$activePage, '?') : basename($_SERVER['PHP_SELF']);
$mnavHasMore = !empty($mnavNav['more']);
?>
<nav class="m-nav<?= $mnavHasMore ? ' m-nav--six' : '' ?>" aria-label="Primary">
  <?php foreach ($mnavNav['primary'] as $mnavLabel => [$mnavHref, $mnavIcon]): ?>
    <a href="<?= mnav_h($mnavHref) ?>" class="<?= $mnavCurrent === strtok((string)$mnavHref, '?') ? 'is-active' : '' ?>" <?= $mnavCurrent === strtok((string)$mnavHref, '?') ? 'aria-current="page"' : '' ?>>
      <svg class="va-icon" aria-hidden="true"><use href="frontend/images/icons.svg#va-icon-<?= mnav_h($mnavIcon) ?>"/></svg>
      <span><?= mnav_h($mnavLabel) ?></span>
    </a>
  <?php endforeach; ?>
  <?php if ($mnavHasMore): ?>
    <details class="m-sheet m-nav--more">
      <summary aria-label="More services and tools">
        <svg class="va-icon" aria-hidden="true"><use href="frontend/images/icons.svg#va-icon-target"/></svg>
        <span>More</span>
      </summary>
      <div class="m-sheet--panel" role="region" aria-label="More services">
        <div class="m-sheet--grab" aria-hidden="true"></div>
        <div class="m-sheet--head"><h3>All services &amp; tools</h3><button type="button" class="va-btn va-btn--outline va-btn--sm" data-sheet-close>Done</button></div>
        <ul class="m-more-list">
          <?php foreach ($mnavNav['more'] as $mnavLabel => [$mnavHref, $mnavIcon]): ?>
            <li>
              <a href="<?= mnav_h($mnavHref) ?>">
                <svg class="va-icon" aria-hidden="true"><use href="frontend/images/icons.svg#va-icon-<?= mnav_h($mnavIcon) ?>"/></svg>
                <span><?= mnav_h($mnavLabel) ?></span>
              </a>
            </li>
          <?php endforeach; ?>
        </ul>
      </div>
    </details>
  <?php endif; ?>
</nav>
