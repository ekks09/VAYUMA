<?php
/**
 * VAYUMA — Role-aware mobile navigation entry point.
 * Primary destinations come from the shared definition in
 * includes/workspace_nav.php (farmer: Overview / Enterprises / Market +
 * a grouped "More" drawer — the flagship 4-slot dock; other roles keep
 * their five primary links + More sheet) and render as the floating glass dock
 * (includes/components/floating_nav.php).
 */
require_once __DIR__ . '/workspace_nav.php';
require_once __DIR__ . '/components/floating_nav.php';
$mnavRole = (string)($_SESSION['role'] ?? (isset($userRole) ? $userRole : ''));
$mnavCurrent = isset($activePage) ? (string)$activePage : basename((string)($_SERVER['PHP_SELF'] ?? ''));
echo vayuma_floating_nav(vayuma_workspace_nav($mnavRole), $mnavCurrent);
