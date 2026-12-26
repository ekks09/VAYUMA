<?php
/**
 * VAYUMA — Farmer dashboard sidebar (premium design).
 * English only. Proper icon mapping per destination.
 * Grouped sections: Dashboard, Farm, Marketplace, Community & Advisory,
 * Account & Tools. Logout at bottom.
 */
$dashboardIconPartial = 'dashboard_farmer_icon.php';
$activePage = $activePage ?? basename($_SERVER['PHP_SELF']);
$dashboardLink = $dashboardLink ?? 'farmer_dashboard.php';
$currentUserRole = $currentUserRole ?? $_SESSION['role'] ?? 'farmer';
$currentLanguage = $current_language ?? 'en';
?>
<div class="va-sidebar-overlay" id="vaSidebarOverlay"></div>
<aside class="va-sidebar" id="vaSidebar" aria-label="Dashboard navigation">
  <div class="va-sidebar--logo">
    <a href="<?= htmlspecialchars($dashboardLink, ENT_QUOTES, 'UTF-8') ?>" aria-label="VAYUMA TRIX home" class="va-dash-brand">
      <img src="assets/images/brand/app-icon-192.png?v=20261218" alt="VAYUMA logo" width="36" height="36">
      <div>
        <strong>VAYUMA TRIX</strong>
        <small>Agritech Innovations Kenya</small>
      </div>
    </a>
  </div>

  <nav class="va-sidebar--nav" aria-label="Main navigation">
    <?php if (!empty($navGroups) && is_array($navGroups)): ?>
      <?php foreach ($navGroups as $groupHeading => $groupLinks): ?>
        <?php if (!is_array($groupLinks) || !$groupLinks) continue; ?>
        <div class="va-sidebar--group">
          <p class="va-sidebar--group-title"><?= htmlspecialchars((string)$groupHeading, ENT_QUOTES, 'UTF-8') ?></p>
          <?php foreach ($groupLinks as $label => $href): ?>
            <?php if (parse_url($href, PHP_URL_PATH) === 'profile.php') continue; ?>
            <?php $isActive = ($activePage === $href || $activePage === parse_url($href, PHP_URL_PATH)); ?>
            <a href="<?= htmlspecialchars($href, ENT_QUOTES, 'UTF-8') ?>" class="va-nav-item<?= $isActive ? ' va-nav-item--active' : '' ?>" <?= $isActive ? 'aria-current="page"' : '' ?>>
              <?php
              // Route to icon helper if available; otherwise inline icon
              if (is_string($dashboardIconPartial ?? null) && $dashboardIconPartial !== '' && is_file(__DIR__ . '/' . basename($dashboardIconPartial))):
                require __DIR__ . '/' . basename($dashboardIconPartial);
              else:
              ?>
                <span class="va-nav-icon"><svg class="va-icon" width="20" height="20" aria-hidden="true" focusable="false"><use href="frontend/images/icons.svg?v=20261218#va-icon-dashboard"/></svg></span>
              <?php endif; ?>
              <span class="va-nav-label"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></span>
            </a>
          <?php endforeach; ?>
        </div>
      <?php endforeach; ?>
    <?php else: ?>
      <?php foreach ($navLinks as $label => $href): ?>
        <?php if (parse_url($href, PHP_URL_PATH) === 'profile.php') continue; ?>
        <?php $isActive = ($activePage === $href || $activePage === parse_url($href, PHP_URL_PATH)); ?>
        <a href="<?= htmlspecialchars($href, ENT_QUOTES, 'UTF-8') ?>" class="va-nav-item<?= $isActive ? ' va-nav-item--active' : '' ?>" <?= $isActive ? 'aria-current="page"' : '' ?>>
          <?php if (is_string($dashboardIconPartial ?? null) && $dashboardIconPartial !== '' && is_file(__DIR__ . '/' . basename($dashboardIconPartial))): require __DIR__ . '/' . basename($dashboardIconPartial); else: ?>
          <span class="va-nav-icon"><svg class="va-icon" width="20" height="20" aria-hidden="true" focusable="false"><use href="frontend/images/icons.svg?v=20261218#va-icon-dashboard"/></svg></span>
          <?php endif; ?>
          <span class="va-nav-label"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></span>
        </a>
      <?php endforeach; ?>
    <?php endif; ?>
  </nav>

  <?php if (empty($topbarLanguage)): vayuma_language_selector(); endif; ?>

  <div class="va-sidebar--bottom">
    <?php require __DIR__ . '/notification_bell.php'; ?>
    <button type="button" class="va-install-entry" data-pwa-install aria-label="Install app">
      <span class="va-install-entry__icon" aria-hidden="true"><svg viewBox="0 0 24 24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v12m0 0 4-4m-4 4-4-4"/><path d="M5 18v3h14v-3"/></svg></span>
      <span>Install app</span>
    </button>
    <a href="subscription.php" class="va-btn va-btn--outline va-btn--sm va-mb-3" style="width:auto;">Subscription</a>
    <a href="auth/logout.php" class="va-logout-item">
      <svg class="va-icon" aria-hidden="true" focusable="false"><use href="frontend/images/icons.svg?v=20261218#va-icon-logout"/></svg>
      Logout
    </a>
  </div>
</aside>