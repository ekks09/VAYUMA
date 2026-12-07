<?php // Common navigation shell; $navLinks (or grouped $navGroups) and the icon partial belong to the role.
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
    <?php if (!empty($navGroups) && is_array($navGroups)): ?>
      <?php foreach ($navGroups as $groupHeading => $groupLinks): ?>
        <?php if (!is_array($groupLinks) || !$groupLinks) continue; ?>
        <div class="va-sidebar--group">
          <p class="va-sidebar--group-title"><?= htmlspecialchars((string)$groupHeading, ENT_QUOTES, 'UTF-8') ?></p>
          <?php foreach ($groupLinks as $label => $href): ?>
            <?php if (parse_url($href, PHP_URL_PATH) === 'profile.php') continue; ?>
            <?php $isActive = ($activePage === $href || $activePage === parse_url($href, PHP_URL_PATH)); ?>
            <a href="<?= htmlspecialchars($href, ENT_QUOTES, 'UTF-8') ?>" class="va-nav-item<?= $isActive ? ' va-nav-item--active' : '' ?>" <?= $isActive ? 'aria-current="page"' : '' ?>>
              <?php if (is_string($dashboardIconPartial ?? null) && $dashboardIconPartial !== '' && is_file(__DIR__ . '/' . basename($dashboardIconPartial))): require __DIR__ . '/' . basename($dashboardIconPartial); else: ?>
              <svg class="va-icon" width="20" height="20" aria-hidden="true" focusable="false"><use href="frontend/images/icons.svg?v=20261202#va-icon-dashboard"/></svg>
              <?php endif; ?>
              <span><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></span>
            </a>
          <?php endforeach; ?>
        </div>
      <?php endforeach; ?>
    <?php else: ?>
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
    <?php endif; ?>
    <?php
    // Staff Access + Admin portal group (session-gated; empty for farmers).
    require_once __DIR__ . '/staff_admin_nav.php';
    foreach (vayuma_staff_admin_groups() as $saGroupHeading => $saGroupLinks):
    ?>
      <div class="va-sidebar--group">
        <p class="va-sidebar--group-title"><?= htmlspecialchars((string)$saGroupHeading, ENT_QUOTES, 'UTF-8') ?></p>
        <?php foreach ($saGroupLinks as $saLabel => $saDest): ?>
          <?php $saHref = $saDest[0]; $saActive = ($activePage === $saHref || $activePage === parse_url($saHref, PHP_URL_PATH)); ?>
          <a href="<?= htmlspecialchars($saHref, ENT_QUOTES, 'UTF-8') ?>" class="va-nav-item<?= $saActive ? ' va-nav-item--active' : '' ?>"<?= $saActive ? ' aria-current="page"' : '' ?>>
            <svg class="va-icon" width="20" height="20" aria-hidden="true" focusable="false"><use href="frontend/images/icons.svg?v=20261202#va-icon-<?= htmlspecialchars($saDest[1], ENT_QUOTES, 'UTF-8') ?>"/></svg>
            <span><?= htmlspecialchars($saLabel, ENT_QUOTES, 'UTF-8') ?></span>
          </a>
        <?php endforeach; ?>
      </div>
    <?php endforeach; ?>
  </nav>
  <?php if (empty($topbarLanguage)): vayuma_language_selector(); endif; ?>
  <div class="va-sidebar--bottom">
    <?php require __DIR__ . '/notification_bell.php'; ?>
    <button type="button" class="va-install-entry" data-pwa-install aria-label="<?= htmlspecialchars(function_exists('t') && t('install_app') !== 'install_app' ? t('install_app') : 'Install app', ENT_QUOTES, 'UTF-8') ?>">
      <span class="va-install-entry__icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v12m0 0 4-4m-4 4-4-4"/><path d="M5 18v3h14v-3"/></svg></span>
      <span><?= htmlspecialchars(function_exists('t') && t('install_app') !== 'install_app' ? t('install_app') : 'Install app', ENT_QUOTES, 'UTF-8') ?></span>
    </button>
    <?php if (empty($hideSidebarSubscriptionBtn)): ?>
    <a href="subscription.php" class="va-btn va-btn--outline va-btn--sm va-mb-3" style="width:auto;">Subscription</a>
    <?php endif; ?>
    <a href="auth/logout.php" class="va-logout-item"><svg class="va-icon" width="18" height="18" aria-hidden="true" focusable="false"><use href="frontend/images/icons.svg?v=20261202#va-icon-logout"/></svg> <?= htmlspecialchars(function_exists('t') && t('logout') !== 'logout' ? t('logout') : 'Logout', ENT_QUOTES, 'UTF-8') ?></a>
  </div>
</aside>
