<?php
require_once __DIR__ . '/role_routes.php';
[$profileBackUrl, $profileBackLabel] = vayuma_workspace_return_navigation($_GET['return_to'] ?? ($_GET['from'] ?? null));
?>
<nav class="va-profile-navigation" aria-label="Profile setup navigation">
  <a href="<?= htmlspecialchars($profileBackUrl, ENT_QUOTES, 'UTF-8') ?>"><svg class="vy-arrow vy-arrow--back" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M19 12H5M11 6l-6 6 6 6"/></svg><?= htmlspecialchars($profileBackLabel, ENT_QUOTES, 'UTF-8') ?></a>
  <span>Stakeholder profile setup</span>
  <?php if (function_exists('vayuma_language_selector')) vayuma_language_selector(); ?>
  <?php require __DIR__ . '/header_user_menu.php'; ?>
</nav>
