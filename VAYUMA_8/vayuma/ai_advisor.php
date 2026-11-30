<?php
session_start();
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/role_routes.php';
if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) { header('Location: login.php'); exit; }
$dashboard = vayuma_dashboard_return_route();
// Same validated return target as includes/workspace_back.php (allow-listed return_to, never a raw referrer).
[$returnTo] = vayuma_workspace_return_navigation($_GET['return_to'] ?? null);
?><!doctype html>
<html lang="<?= vayuma_html_lang() ?>" class="vy-chat-viewport">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
<title>VAYUMA TRIX AI</title>
<?php require __DIR__ . '/includes/pwa.php'; ?>
<link rel="stylesheet" href="frontend/css/ai-chat.css?v=11">
<meta name="vayuma-ai-csrf" content="<?= htmlspecialchars($_SESSION['vayuma_csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
<meta name="vayuma-ui-lang" content="<?= htmlspecialchars((string)($GLOBALS['current_language'] ?? 'en'), ENT_QUOTES, 'UTF-8') ?>">
<script src="frontend/js/ai-chat.js?v=14" defer></script>
</head>
<body class="vayuma-ai-page vy-chat-viewport" data-dashboard="<?= htmlspecialchars($dashboard, ENT_QUOTES, 'UTF-8') ?>" data-return="<?= htmlspecialchars($returnTo, ENT_QUOTES, 'UTF-8') ?>">
<main class="vayuma-ai-page-main"><div id="vayuma-ai-page" data-ai-page></div></main>
<noscript><p style="padding:24px;color:#F3F6F4;font-family:system-ui,sans-serif">VAYUMA TRIX AI needs JavaScript. <a href="<?= htmlspecialchars($dashboard, ENT_QUOTES, 'UTF-8') ?>" style="color:#34D399">Back to dashboard</a></p></noscript>
</body></html>
