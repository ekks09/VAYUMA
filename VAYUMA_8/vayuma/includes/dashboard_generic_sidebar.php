<?php // Shared stakeholder/admin shell. Callers supply only their authorised navigation links. ?>
<div class="va-sidebar-overlay" id="vaSidebarOverlay"></div>
<aside class="va-dash-sidebar" id="vaDashSidebar" aria-label="Dashboard navigation">
  <?php require __DIR__ . '/dashboard_brand.php'; ?>
  <nav aria-label="Workspace">
    <?php require __DIR__ . '/dashboard_category_link.php'; ?>
    <?php foreach ($dashboardLinks as $label => $href): ?>
      <?php
        $isActive = basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === $href;
        $iconName = str_contains($href, 'dashboard') ? 'dashboard' : (str_contains($href, 'profile') ? 'profile' : (str_contains($href, 'market') || str_contains($href, 'offer') ? 'marketplace' : (str_contains($href, 'delivery') ? 'transport' : 'checkmark')));
      ?>
      <a class="va-dash-sidebar--nav-item" href="<?= htmlspecialchars($href, ENT_QUOTES, 'UTF-8') ?>"<?= $isActive ? ' aria-current="page"' : '' ?>><svg class="va-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261202#va-icon-<?= htmlspecialchars($iconName, ENT_QUOTES, 'UTF-8') ?>"/></svg><span><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></span></a>
    <?php endforeach; ?>
    <?php require_once __DIR__ . '/staff_admin_nav.php'; foreach (vayuma_staff_admin_links() as $saLabel => $saHref): ?>
      <?php $saActive = basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === $saHref; $saIcon = str_contains($saHref, 'dashboard') ? 'dashboard' : (str_contains($saHref, 'market') ? 'marketplace' : (str_contains($saHref, 'staff_accounts') ? 'profile' : 'checkmark')); ?>
      <a class="va-dash-sidebar--nav-item" href="<?= htmlspecialchars($saHref, ENT_QUOTES, 'UTF-8') ?>"<?= $saActive ? ' aria-current="page"' : '' ?>><svg class="va-icon" width="20" height="20" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261202#va-icon-<?= htmlspecialchars($saIcon, ENT_QUOTES, 'UTF-8') ?>"/></svg><span><?= htmlspecialchars($saLabel, ENT_QUOTES, 'UTF-8') ?></span></a>
    <?php endforeach; ?>
  </nav>
  <?php vayuma_language_selector(); ?>
  <div class="va-sidebar--bottom" aria-label="Account utilities">
    <button type="button" class="va-install-entry" data-pwa-install aria-label="Install app">
      <span class="va-install-entry__icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v12m0 0 4-4m-4 4-4-4"/><path d="M5 18v3h14v-3"/></svg></span>
      <span>Install app</span>
    </button>
    <a class="va-dash-sidebar--nav-item" href="subscription.php">Subscription</a>
    <a class="va-dash-sidebar--nav-item" href="auth/logout.php">Sign out</a>
  </div>
</aside>
