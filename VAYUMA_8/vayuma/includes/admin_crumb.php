<?php
/**
 * VAYUMA — Admin section breadcrumb bar for standalone admin pages that
 * have no dashboard sidebar (admin_categories.php, admin_verification.php).
 * Renders the canonical admin set from includes/staff_admin_nav.php so
 * every admin tool is one tap from every other; pages that already render
 * an fw-subnav from their own $navLinks (admin_ai_dashboard.php,
 * admin_marketplace.php, admin_agro_*.php) do not need this include.
 * fw-subnav styles come from frontend/css/brand-system.css (via pwa.php).
 */
require_once __DIR__ . '/staff_admin_nav.php';
$adminCrumbLinks = vayuma_staff_admin_links();
$adminCrumbPage = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
if ($adminCrumbLinks !== []):
?>
<nav class="fw-subnav" aria-label="Admin sections">
  <?php foreach ($adminCrumbLinks as $adminCrumbLabel => $adminCrumbHref): ?>
    <a href="<?= htmlspecialchars($adminCrumbHref, ENT_QUOTES, 'UTF-8') ?>"<?= $adminCrumbPage === $adminCrumbHref ? ' aria-current="page" class="is-active"' : '' ?>><?= htmlspecialchars($adminCrumbLabel, ENT_QUOTES, 'UTF-8') ?></a>
  <?php endforeach; ?>
</nav>
<?php endif; ?>
