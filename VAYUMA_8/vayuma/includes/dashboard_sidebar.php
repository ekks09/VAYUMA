<?php // Common navigation shell; $navLinks and the icon partial belong to the role.
// Pages without a role icon partial (e.g. staff/admin tools) pass null and get
// the generic dashboard glyph instead of requiring the directory itself. ?>
<div class="va-sidebar-overlay" id="vaSidebarOverlay"></div>
<aside class="va-sidebar" id="vaSidebar" aria-label="Dashboard navigation">
  <div class="va-sidebar--logo">
    <a href="<?= htmlspecialchars($platformHomeUrl, ENT_QUOTES, 'UTF-8') ?>" aria-label="VAYUMA TRIX home">
      <img src="assets/images/brand/app-icon-192.png" alt="">
      <div><strong>VAYUMA TRIX</strong><small>Agritech Innovations Kenya</small></div>
    </a>
  </div>
  <nav class="va-sidebar--nav">
    <?php $categoryLinkStyle = 'simple'; require __DIR__ . '/dashboard_category_link.php'; ?>
    <?php foreach ($navLinks as $label => $href): ?>
      <?php if (parse_url($href, PHP_URL_PATH) === 'profile.php') continue; // Personal details link is provided above. ?>
      <?php $isActive = ($activePage === $href); ?>
      <a href="<?= htmlspecialchars($href, ENT_QUOTES, 'UTF-8') ?>" class="va-nav-item<?= $isActive ? ' va-nav-item--active' : '' ?>" <?= $isActive ? 'aria-current="page"' : '' ?>>
        <?php if (is_string($dashboardIconPartial ?? null) && $dashboardIconPartial !== '' && is_file(__DIR__ . '/' . basename($dashboardIconPartial))): require __DIR__ . '/' . basename($dashboardIconPartial); else: ?>
        <svg class="va-icon" width="20" height="20" aria-hidden="true" focusable="false"><use href="frontend/images/icons.svg?v=20261202#va-icon-dashboard"/></svg>
        <?php endif; ?>
        <span><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></span>
      </a>
    <?php endforeach; ?>
  </nav>
  <?php vayuma_language_selector(); ?>
  <div class="va-sidebar--bottom">
    <a href="subscription.php" class="va-btn va-btn--outline va-btn--sm va-mb-3" style="width:auto;">Subscription</a>
    <a href="auth/logout.php" class="va-logout-item"><svg class="va-icon" width="18" height="18" aria-hidden="true" focusable="false"><use href="frontend/images/icons.svg?v=20261202#va-icon-logout"/></svg> <?= htmlspecialchars(function_exists('t') && t('logout') !== 'logout' ? t('logout') : 'Logout', ENT_QUOTES, 'UTF-8') ?></a>
  </div>
</aside>
