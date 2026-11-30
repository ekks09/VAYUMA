<?php
// Never use an arbitrary referrer or unvalidated URL as a return destination.
if (isset($_SESSION['user_id']) && ($_SESSION['logged_in'] ?? false) === true) {
    require_once __DIR__ . '/role_routes.php';
    [$workspaceBack, $workspaceBackLabel] = vayuma_workspace_return_navigation($_GET['return_to'] ?? null);
    ?>
    <div class="vy-workspace-navigation">
      <nav class="vy-workspace-back" aria-label="Workspace navigation"><a href="<?= htmlspecialchars($workspaceBack, ENT_QUOTES, 'UTF-8') ?>"><svg class="vy-arrow vy-arrow--back" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M19 12H5M11 6l-6 6 6 6"/></svg><?= htmlspecialchars($workspaceBackLabel, ENT_QUOTES, 'UTF-8') ?></a></nav>
      <?php if (!empty($workspaceBackLanguage) && function_exists('vayuma_language_selector')) vayuma_language_selector(); ?>
      <?php if (($workspaceBackMenu ?? true) === true) require __DIR__ . '/header_user_menu.php'; ?>
    </div>
    <?php
}
