<?php
/**
 * VAYUMA — Main website index (Step 5A entry-point consolidation).
 *
 * Previously this page held every visitor on a fixed 3-second timer behind a
 * decorative loading bar, regardless of application state — a fake loading
 * experience and an artificial delay on every first visit. Routing is now
 * server-side and immediate:
 *   - Signed-in accounts go straight to their own workspace dashboard
 *     (each dashboard still enforces its own server-side role check).
 *   - Signed-in accounts without a chosen category go to category selection.
 *   - Everyone else reaches the public landing experience (welcome.php).
 *
 * No private data is rendered or cached here. The redirect is 302 (never
 * cached) because the correct destination depends on the live session.
 */
require_once __DIR__ . '/includes/language.php'; // starts the session
require_once __DIR__ . '/includes/role_routes.php';

header('Cache-Control: private, no-store, max-age=0');
header('Location: ' . vayuma_platform_home_route(), true, 302);
exit;
