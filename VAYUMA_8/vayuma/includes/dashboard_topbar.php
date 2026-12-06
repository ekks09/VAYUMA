<header class="va-topbar">
    <a class="va-topbar--brand" href="<?= htmlspecialchars($platformHomeUrl, ENT_QUOTES, 'UTF-8') ?>" aria-label="VAYUMA TRIX home">
    <img src="assets/images/brand/app-icon-192.png" alt="">
    <span><strong>VAYUMA TRIX</strong><small>AGRITECH INNOVATIONS KENYA</small></span>
  </a>
  <?php if (!empty($topbarContextLabel)): ?>
  <span class="va-topbar--context" title="<?= htmlspecialchars((string)$topbarContextLabel, ENT_QUOTES, 'UTF-8') ?>">
    <span class="va-topbar--context-dot" aria-hidden="true"></span>
    <span class="va-topbar--context-text"><?= htmlspecialchars((string)$topbarContextLabel, ENT_QUOTES, 'UTF-8') ?></span>
  </span>
  <?php endif; ?>

  <?php if ($showSidebarMenu): ?>
    <button
      class="va-mobile-menu-btn"
      type="button"
      aria-controls="vaSidebar"
      aria-expanded="false"
      aria-label="Open navigation"
    >
      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h10"/></svg>
    </button>
  <?php endif; ?>

  <?php if ($showNav && !$simpleShellOnly): ?>
  <nav class="va-topbar--nav">
    <?php foreach ($navLinks as $label => $href): ?>
      <a href="<?= htmlspecialchars($href) ?>" class="<?= ($activePage ?? basename($_SERVER['PHP_SELF'])) === $href ? 'va-text-primary va-font-bold' : '' ?>">
        <?= htmlspecialchars($label) ?>
      </a>
    <?php endforeach; ?>
  </nav>
  <?php endif; ?>

  <?php if (!empty($topbarLanguage)) vayuma_language_selector($topbarLanguage === 'compact'); ?>
  <div class="va-topbar--user">
    <?php if ($currentUserId > 0): ?>
      <?php require __DIR__ . '/header_user_menu.php'; ?>
    <?php else: ?>
      <a href="login.php" class="va-btn va-btn--outline va-btn--sm">Log in</a>
      <a href="register.php" class="va-btn va-btn--primary va-btn--sm">Sign up</a>
    <?php endif; ?>
  </div>
</header>
