<?php
/**
 * VAYUMA CLEAN — Shared UI header
 * Minimal top navigation for all pages.
 *
 * Variables (optional, set before include):
 *   $pageTitle   - string
 *   $showNav     - bool (show nav links, default true)
 *   $activePage  - string (current filename for highlight)
 */
$userName = $userName ?? ($_SESSION['full_name'] ?? '');
$userRole = $userRole ?? ($_SESSION['role'] ?? '');
$pageTitle = $pageTitle ?? 'VAYUMA';
$showNav = $showNav ?? true;
$currentUserId = (int)($_SESSION['user_id'] ?? 0);
$navLinks = $navLinks ?? [];
$simpleShellOnly = $simpleShellOnly ?? false;
$showSidebarMenu = $showSidebarMenu ?? false;
$currentLanguage = $current_language ?? 'en';
require_once __DIR__ . '/role_routes.php';
require_once __DIR__ . '/svg_glyphs.php';
$platformHomeUrl = $platformHomeUrl ?? vayuma_platform_home_route();
// Step 5A: boot-splash skeleton variant mirrors this page's structure.
$bootSkeleton = $bootSkeleton ?? (!empty($dashboardShell) ? 'stakeholder' : 'generic');
?>

<!DOCTYPE html>
<html lang="<?= function_exists('vayuma_html_lang') ? vayuma_html_lang() : htmlspecialchars($currentLanguage, ENT_QUOTES, 'UTF-8') ?>"<?= !empty($bootSkeleton) ? ' data-va-boot="' . htmlspecialchars($bootSkeleton, ENT_QUOTES, 'UTF-8') . '"' : '' ?>>
<head>
<?php require __DIR__ . '/pwa.php'; ?>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
<meta name="csrf-token" content="<?= htmlspecialchars($_SESSION['vayuma_csrf_token'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
<title><?= htmlspecialchars($pageTitle) ?> | VAYUMA TRIX</title>
<link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
<link rel="stylesheet" href="frontend/css/components.css">
<link rel="stylesheet" href="frontend/css/components_addition.css?v=20261130-balance">
<link rel="stylesheet" href="frontend/css/layout.css?v=mobile-header-2">
<link rel="stylesheet" href="frontend/css/pages.css">
<link rel="stylesheet" href="frontend/css/elevate.css?v=3">
<?php if (!empty($dashboardShell)): ?><link rel="stylesheet" href="assets/css/dashboard-layout.css?v=dashboard-ui-6"><?php endif; ?>
<?php if (!empty($mobileNav)): ?><link rel="stylesheet" href="frontend/css/mobile-app.css?v=5"><?php endif; ?>
</head>
<body class="va-page<?= !empty($dashboardShell) ? ' va-simple-dashboard' : '' ?><?= !empty($mobileNav) ? ' m-has-nav' : '' ?><?= !empty($fdShell) ? ' fd-shell' : '' ?>">
  <!-- Skip to content link for keyboard users -->
  <a href="#va-main-content" class="va-skip-link">Skip to main content</a>
<?php require_once __DIR__ . '/language.php'; ?>
<?php
/* Dashboard shells keep the full selector in the sidebar; a page may also opt
   into the compact top-bar switch ($topbarLanguage = 'compact'). */
$topbarLanguage = $topbarLanguage ?? empty($dashboardShell);
?>

<?php if (empty($hideDashboardTopbar)) { require __DIR__ . '/dashboard_topbar.php'; } ?>

<?php if (!$simpleShellOnly): ?>
<main class="va-page-main" id="va-main-content">
  <div class="va-container">
  <?php if (empty($dashboardShell) && empty($hideWorkspaceBack)) { $workspaceBackMenu = false; require __DIR__ . '/workspace_back.php'; } ?>
<?php endif; ?>
