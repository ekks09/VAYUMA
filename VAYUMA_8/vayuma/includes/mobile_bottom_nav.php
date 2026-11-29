<?php
/**
 * VAYUMA — Floating mobile bottom navigation (Step 5).
 * Five primary destinations with clear active states, accessible labels and
 * safe-area support. Glass styling with a solid fallback lives in
 * mobile-app.css. Expects $activePage (basename) when available.
 */
if (!function_exists('mnav_h')) {
    function mnav_h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
}
$mnavItems = [
    'Home' => ['farmer_dashboard.php', 'dashboard'],
    'My Farms' => ['my_farms.php', 'farm'],
    'Calendar' => ['calendar.php', 'calendar-days'],
    'Intelligence' => ['intelligence.php', 'ai'],
    'Profile' => ['profile.php', 'profile'],
];
$mnavCurrent = isset($activePage) ? strtok((string)$activePage, '?') : basename($_SERVER['PHP_SELF']);
?>
<nav class="m-nav" aria-label="Primary">
  <?php foreach ($mnavItems as $mnavLabel => [$mnavHref, $mnavIcon]): ?>
    <a href="<?= mnav_h($mnavHref) ?>" class="<?= $mnavCurrent === $mnavHref ? 'is-active' : '' ?>" <?= $mnavCurrent === $mnavHref ? 'aria-current="page"' : '' ?>>
      <svg class="va-icon" aria-hidden="true"><use href="frontend/images/icons.svg#va-icon-<?= mnav_h($mnavIcon) ?>"/></svg>
      <span><?= mnav_h($mnavLabel) ?></span>
    </a>
  <?php endforeach; ?>
</nav>
