<?php // Common navigation shell; $navLinks (or grouped $navGroups) and the icon partial belong to the role.
// Pages without a role icon partial (e.g. staff/admin tools) pass null and get
// the generic dashboard glyph instead of requiring the directory itself. ?>
<div class="va-sidebar-overlay" id="vaSidebarOverlay"></div>
<?php
// The redesigned navigation sprite (2026-12-22). One URL, resolved here and handed to
// dashboard-sidebar-icons.js through data-nav-sprite, so the server-rendered glyph and
// the tinted tile can never point at different files. vayuma_asset() content-hashes it,
// which also means the sprite invalidates by itself on the next artwork change.
$vayumaNavSprite = function_exists('vayuma_asset')
    ? vayuma_asset('frontend/images/nav-icons.svg')
    : 'frontend/images/nav-icons.svg?v=1';
$vayumaNavUse = static function (string $name) use ($vayumaNavSprite): string {
    return $vayumaNavSprite . '#va-nav-' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
};
?>
<aside class="va-sidebar" id="vaSidebar" aria-label="Dashboard navigation" data-nav-sprite="<?= htmlspecialchars($vayumaNavSprite . '#', ENT_QUOTES, 'UTF-8') ?>">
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
              <svg class="va-icon" aria-hidden="true" focusable="false"><use href="<?= $vayumaNavUse('default') ?>"/></svg>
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
          <svg class="va-icon" aria-hidden="true" focusable="false"><use href="<?= $vayumaNavUse('default') ?>"/></svg>
          <?php endif; ?>
          <span><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></span>
        </a>
      <?php endforeach; ?>
    <?php endif; ?>
    <?php
    // 2026-12-14 (user order): staff/admin destinations are hidden behind the
    // Staff Access portal ONLY — never in shared sidebars.
    ?>
  </nav>
  <?php if (empty($topbarLanguage)): vayuma_language_selector(); endif; ?>
  <div class="va-sidebar--bottom">
    <?php require __DIR__ . '/notification_bell.php'; ?>
    <button type="button" class="va-install-entry" data-pwa-install aria-label="<?= htmlspecialchars(function_exists('t') && t('install_app') !== 'install_app' ? t('install_app') : 'Install app', ENT_QUOTES, 'UTF-8') ?>">
      <span class="va-install-entry__icon" aria-hidden="true"><svg viewBox="0 0 24 24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v12m0 0 4-4m-4 4-4-4"/><path d="M5 18v3h14v-3"/></svg></span>
      <span><?= htmlspecialchars(function_exists('t') && t('install_app') !== 'install_app' ? t('install_app') : 'Install app', ENT_QUOTES, 'UTF-8') ?></span>
    </button>
    <?php if (empty($hideSidebarSubscriptionBtn)): ?>
    <a href="subscription.php" class="va-btn va-btn--outline va-btn--sm va-mb-3" style="width:auto;">Subscription</a>
    <?php endif; ?>
    <a href="auth/logout.php" class="va-logout-item"><svg class="va-icon" aria-hidden="true" focusable="false" width="20" height="20"><use href="<?= $vayumaNavUse('exit') ?>"/></svg> <?= htmlspecialchars(function_exists('t') && t('logout') !== 'logout' ? t('logout') : 'Logout', ENT_QUOTES, 'UTF-8') ?></a>
  </div>
</aside>
