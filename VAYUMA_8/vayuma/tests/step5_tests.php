<?php
/**
 * VAYUMA — Step 5 workspace consolidation tests (CLI only).
 *
 *   php tests/step5_tests.php               # pure tests (no DB needed)
 *   php tests/step5_tests.php --with-db     # adds read-only database checks
 *
 * The DB phase is strictly READ-ONLY.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }

$withDb = in_array('--with-db', $argv, true);
$appRoot = dirname(__DIR__);
require_once $appRoot . '/includes/workspace_nav.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $name\n"; }
    else { $fail++; echo "  FAIL  $name\n"; }
}

echo "== Part A: role-aware navigation definitions ==\n";
$allRoles = ['farmer', 'buyer', 'consumer', 'transport_provider', 'input_supplier', 'manufacturer',
             'warehouse_provider', 'retailer', 'agribusiness', 'cooperative', 'researcher',
             'extension_officer', 'veterinary_officer', 'financial_institution', 'insurance_provider',
             'government_officer', 'ngo_partner', 'agricultural_service_provider', 'strategic_partner'];
$navOk = true;
foreach ($allRoles as $role) {
    $nav = vayuma_workspace_nav($role);
    if (count($nav['primary']) !== 5) { $navOk = false; echo "    $role: primary count = " . count($nav['primary']) . "\n"; }
    foreach (['primary', 'more'] as $group) {
        foreach ($nav[$group] as $label => [$href, $icon]) {
            if (!is_string($label) || $label === '' || !preg_match('/^[a-zA-Z0-9_.?=&\-]+$/', $href) || !preg_match('/^[a-z0-9\-]+$/', $icon)) {
                $navOk = false; echo "    $role: malformed entry $label => $href ($icon)\n";
            }
        }
    }
}
check('every supported role has exactly 5 primary destinations + valid entries', $navOk);
check('farmer primary is the approved five', array_keys(vayuma_workspace_nav('farmer')['primary']) === ['Home', 'My Farms', 'Calendar', 'Intelligence', 'Profile']);
check('buyer has its own marketplace-centred primary', vayuma_workspace_nav('buyer')['primary']['Marketplace'][0] === 'market_connect.php');

echo "\n== Part B: navigation targets exist on disk (dead-link regression) ==\n";
$targetOk = true;
foreach ($allRoles as $role) {
    foreach (vayuma_workspace_nav($role) as $group) {
        foreach ($group as $label => [$href, $icon]) {
            $file = strtok($href, '?');
            if (!is_file($appRoot . '/' . $file)) { $targetOk = false; echo "    $role: missing page $file ($label)\n"; }
        }
    }
}
check('every navigation target resolves to a real page', $targetOk);
$iconSvg = file_get_contents($appRoot . '/frontend/images/icons.svg');
$iconOk = true;
foreach ($allRoles as $role) {
    foreach (vayuma_workspace_nav($role) as $group) {
        foreach ($group as [$href, $icon]) {
            if (strpos($iconSvg, 'id="va-icon-' . $icon . '"') === false) { $iconOk = false; echo "    missing icon symbol: $icon\n"; }
        }
    }
}
check('every navigation icon symbol exists in icons.svg', $iconOk);

echo "\n== Part C: regression — notification dedupe result read after execute ==\n";
$src = file_get_contents($appRoot . '/lib/farm_notifications.php');
check('push result derives from post-execute affected_rows (bug fixed)', strpos($src, '$ok = $stmt->execute() && $stmt->affected_rows === 1;') !== false);
check('no pre-execute affected_rows read remains', preg_match('/affected_rows[^\n]*;[\s\S]{0,120}execute\(\)/', $src) === 0);

echo "\n== Part D: shared components wired (structural) ==\n";
check('mobile bottom nav consumes the shared workspace nav', strpos(file_get_contents($appRoot . '/includes/mobile_bottom_nav.php'), 'vayuma_workspace_nav') !== false);
foreach (['farmer_dashboard.php', 'calendar.php', 'my_farms.php', 'farm.php', 'crops_enterprises.php', 'services.php', 'help_support.php', 'profile.php', 'buyer_dashboard.php', 'cooperative_dashboard.php', 'extension_dashboard.php', 'researcher_dashboard.php'] as $page) {
    check("$page carries the role-aware bottom nav", strpos(file_get_contents($appRoot . '/' . $page), 'mobile_bottom_nav.php') !== false);
}
check('staff hub has no emoji icons', preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', file_get_contents($appRoot . '/admin_dashboard.php')) === 0);
check('staff hub exposes the knowledge console', strpos(file_get_contents($appRoot . '/admin_dashboard.php'), 'admin_agro_knowledge.php') !== false);

echo "\n== Part F: Step 5A — every role dashboard carries the shared navigation ==\n";
$stubRoles = ['input_supplier', 'manufacturer', 'warehouse_provider', 'retailer', 'agribusiness',
              'veterinary_officer', 'insurance_provider', 'government_officer', 'ngo_partner', 'agricultural_service_provider'];
$coreSrc = file_get_contents($appRoot . '/stakeholder_dashboard_core.php');
$stubsOk = true;
foreach ($stubRoles as $stub) {
    $page = $appRoot . '/' . $stub . '_dashboard.php';
    $src = is_file($page) ? file_get_contents($page) : '';
    if (strpos($src, 'stakeholder_dashboard_core.php') === false) { $stubsOk = false; echo "    $stub dashboard does not delegate to the shared core\n"; }
}
check('10 stakeholder dashboards render through the shared core (one nav integration)', $stubsOk);
check('shared core carries the role-aware bottom nav', strpos($coreSrc, 'mobile_bottom_nav.php') !== false);
check('shared core loads the mobile shell stylesheet', strpos($coreSrc, 'frontend/css/mobile-app.css?v=3') !== false);
foreach (['transport_dashboard.php', 'finance_dashboard.php', 'stakeholder_dashboard.php'] as $page) {
    $src = file_get_contents($appRoot . '/' . $page);
    check("$page carries the shared nav + mobile shell", strpos($src, 'mobile_bottom_nav.php') !== false && strpos($src, 'm-has-nav') !== false);
}
foreach (['consumer_dashboard.php'] as $page) {
    $src = file_get_contents($appRoot . '/' . $page);
    check("$page carries the shared nav via the ui_simple shell (mobileNav gate)", strpos($src, 'mobile_bottom_nav.php') !== false && strpos($src, '$mobileNav = true;') !== false);
}

echo "\n== Part G: Step 5A — entry-point routing (static regression) ==\n";
$indexSrc = file_get_contents($appRoot . '/index.php');
check('main index routes server-side via a Location header', strpos($indexSrc, "header('Location: '") !== false);
check('main index no longer runs a fake loading timer', strpos($indexSrc, 'setTimeout') === false);
check('main index no longer shows a fake loading bar', strpos($indexSrc, 'loading-bar') === false && strpos($indexSrc, 'Initializing') === false);
check('main index target is role-correct and loop-safe (platform home route)', strpos($indexSrc, 'vayuma_platform_home_route()') !== false);
$startSrc = file_get_contents($appRoot . '/start.php');
check('PWA start URL routes signed-in users to their workspace', strpos($startSrc, 'vayuma_role_route(') !== false);
check('PWA start URL carries the brand theme colour', strpos($startSrc, '#087D42') !== false);
check('PWA start URL keeps the standalone onboarding path', strpos($startSrc, 'pwa_welcome.php') !== false);
check('PWA start URL degrades without JavaScript', strpos($startSrc, '<noscript>') !== false);
$dashSrc = file_get_contents($appRoot . '/dashboard.php');
check('role router keeps sessions and sends unknown roles to category selection', strpos($dashSrc, 'header("Location: " . $dashboard)') !== false && strpos($dashSrc, '"Location: role.php"') !== false);

echo "\n== Part H: Step 5A — branded initial loading experience & skeletons ==\n";
$pwaSrc = file_get_contents($appRoot . '/includes/pwa.php');
check('boot splash removes on real state (parsed / loaded / bfcache restore)', strpos($pwaSrc, 'DOMContentLoaded') !== false && strpos($pwaSrc, "addEventListener('load'") !== false && strpos($pwaSrc, "addEventListener('pageshow'") !== false);
check('boot splash has a 4s safety cap so nobody gets stuck', strpos($pwaSrc, 'setTimeout(finish, 4000)') !== false);
check('boot splash never appears without JavaScript (nothing can block a page)', strpos($pwaSrc, 'classList.add(\'va-pwa-loading\')') !== false);
check('boot splash reads the page-declared skeleton variant', strpos($pwaSrc, 'data-va-boot') !== false);
check('no fake loading percentages in the splash markup', strpos($pwaSrc, 'loading-progress') === false);
$splashSrc = file_get_contents($appRoot . '/frontend/css/pwa-splash.css');
foreach (['va-boot--farmer', 'va-boot--stakeholder', 'va-boot--staff', 'va-boot--generic'] as $variant) {
    check("splash skeleton variant $variant defined", strpos($splashSrc, $variant) !== false);
}
check('splash respects prefers-reduced-motion', strpos($splashSrc, 'prefers-reduced-motion') !== false);
check('splash has a dedicated installed-standalone layout', strpos($splashSrc, '@media (display-mode: standalone)') !== false);
check('splash uses brand colours (off-brand #144e32 removed)', strpos($splashSrc, '#144e32') === false && strpos($splashSrc, '#087D42') !== false);
check('farmer dashboard declares the farmer-shaped skeleton', strpos(file_get_contents($appRoot . '/farmer_dashboard.php'), "\$bootSkeleton = 'farmer';") !== false);
check('shared UI shell emits the skeleton variant attribute', strpos(file_get_contents($appRoot . '/includes/ui_simple.php'), 'data-va-boot') !== false);
check('staff hub declares the staff-shaped skeleton', strpos(file_get_contents($appRoot . '/admin_dashboard.php'), 'data-va-boot="staff"') !== false);

echo "\n== Part I: Step 5A — submission, connectivity and press feedback ==\n";
$fbSrc = file_get_contents($appRoot . '/frontend/js/shell-feedback.js');
check('busy-state guard skips fetch-driven forms (defaultPrevented)', strpos($fbSrc, 'e.defaultPrevented') !== false);
check('submit controls restored on bfcache back-navigation', strpos($fbSrc, "addEventListener('pageshow'") !== false);
check('connectivity banner only ever reports offline/online (no pending sync claims)', strpos($fbSrc, "'offline');") !== false && strpos($fbSrc, "'online', 2500);") !== false && !preg_match("/,\\s*'(?:pending|reconnecting|syncing|sync)'/", $fbSrc));
check('feedback layer is wired on every page via the shared head', strpos($pwaSrc, 'shell-feedback.js') !== false);
$uiSrc = file_get_contents($appRoot . '/assets/css/vayuma-ui.css');
check('press feedback, connectivity banner and empty states styled', strpos($uiSrc, '.va-btn:active') !== false && strpos($uiSrc, '.va-net-banner--offline') !== false && strpos($uiSrc, '.va-empty') !== false);
check('login shows an action-specific busy label', strpos(file_get_contents($appRoot . '/login.php'), 'data-busy-label="Signing in') !== false);
check('registration shows an action-specific busy label', strpos(file_get_contents($appRoot . '/register.php'), 'data-busy-label="Creating account') !== false);
check('listing creation shows an action-specific busy label', strpos(file_get_contents($appRoot . '/add_produce.php'), 'data-busy-label="Creating listing') !== false);

echo "\n== Part J: Step 5A — reusable empty states ==\n";
require_once $appRoot . '/includes/empty_state.php';
$escaped = vayuma_empty_state('bell', '<img src=x onerror=alert(1)>', '&<>"', 'OK', 'p.php');
check('empty-state component escapes hostile content', strpos($escaped, '<img src=x') === false && strpos($escaped, '&amp;&lt;&gt;&quot;') !== false);
$plain = vayuma_empty_state('orders', 'T', 'W');
check('empty-state CTA renders only with label and href', strpos($plain, 'va-btn') === false && strpos(vayuma_empty_state('orders', 'T', 'W', 'C', 'c.php'), 'href="c.php"') !== false);
foreach (['notifications.php', 'my_orders.php', 'stakeholder_offers.php', 'stakeholder_requests.php', 'stakeholder_directory.php', 'transport_deliveries.php'] as $page) {
    check("$page uses the shared empty-state component", strpos(file_get_contents($appRoot . '/' . $page), 'vayuma_empty_state(') !== false);
}
$emojiPages = ['stakeholder_offers.php', 'stakeholder_requests.php', 'stakeholder_directory.php', 'transport_deliveries.php', 'deliveries.php', 'seller_orders.php'];
$emojiOk = true;
foreach ($emojiPages as $page) {
    if (preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', file_get_contents($appRoot . '/' . $page))) { $emojiOk = false; echo "    $page still contains emoji\n"; }
}
check('marketplace and requests surfaces carry no emoji icons', $emojiOk);


echo "\n== Part L: Step 5B — shared workspace components and real-data workspaces ==\n";
require_once $appRoot . '/includes/workspace_components.php';
$compSrc = file_get_contents($appRoot . '/includes/workspace_components.php');
foreach (['vayuma_workspace_summary_card', 'vayuma_workspace_quick_actions', 'vayuma_workspace_status_chip',
          'vayuma_crop_display_status', 'vayuma_farmer_marketplace_summary', 'vayuma_role_quick_actions',
          'vayuma_transport_summary', 'vayuma_buyer_summary', 'vayuma_workspace_quick_actions_section'] as $fn) {
    check("workspace component $fn defined", strpos($compSrc, 'function ' . $fn) !== false);
}
// Crop statuses derive from real fields only — no invented lifecycle states.
foreach (['crop_category', 'production_type', 'planting_date', 'establishment_date'] as $field) {
    check("crop status derivation reads real field $field", strpos($compSrc, "\$crop['" . $field . "']") !== false);
}
check('crop status never claims harvest state (no harvest data in the model)', strpos($compSrc, '\'Ready for harvest\'') === false && strpos($compSrc, '\'Harvested\'') === false && strpos($compSrc, '\'label\' => \'Growing\'') !== false && strpos($compSrc, '\'label\' => \'Planned\'') !== false && strpos($compSrc, '\'label\' => \'Established\'') !== false);
$today = date('Y-m-d');
$growing = vayuma_crop_display_status(['crop_category' => 'crop', 'production_type' => 'seasonal', 'planting_date' => date('Y-m-d', strtotime('-20 days'))]);
check('seasonal crop with past planting date derives Growing', $growing['label'] === 'Growing' && $growing['tone'] === 'growing');
$planned = vayuma_crop_display_status(['crop_category' => 'crop', 'production_type' => 'seasonal', 'planting_date' => date('Y-m-d', strtotime('+10 days'))]);
check('seasonal crop with future planting date derives Planned', $planned['label'] === 'Planned' && $planned['tone'] === 'planned');
$noDate = vayuma_crop_display_status(['crop_category' => 'crop', 'production_type' => 'seasonal']);
check('seasonal crop without planting date derives Planned (never fabricated)', $noDate['label'] === 'Planned');
$perennial = vayuma_crop_display_status(['crop_category' => 'crop', 'production_type' => 'perennial', 'establishment_date' => date('Y-m-d', strtotime('-800 days'))]);
check('perennial with establishment date derives Established', $perennial['label'] === 'Established');
$livestock = vayuma_crop_display_status(['crop_category' => 'livestock']);
check('livestock enterprise derives Active', $livestock['label'] === 'Active' && $livestock['tone'] === 'neutral');
// Every role quick-action target resolves to a real page.
$qaTargetsOk = true;
foreach ($allRoles as $role) {
    foreach (vayuma_role_quick_actions($role) as [$qaIcon, $qaLabel, $qaHref]) {
        $qaFile = strtok($qaHref, '?');
        if (!is_file($appRoot . '/' . $qaFile)) { $qaTargetsOk = false; echo "    $role quick action missing page $qaFile\n"; }
        if (strpos($iconSvg, 'id="va-icon-' . $qaIcon . '"') === false) { $qaTargetsOk = false; echo "    $role quick action missing icon $qaIcon\n"; }
    }
}
check('every role quick action resolves to a real page and icon', $qaTargetsOk);
// Ownership-scoped, prepared, partial-failure-safe summaries.
check('farmer marketplace summary is farmer-scoped (farmer_id = ?)', strpos($compSrc, 'farmer_id = ?') !== false);
check('marketplace request count is seller-scoped (seller_id = ?)', strpos($compSrc, 'seller_id = ?') !== false);
check('buyer summary is buyer-scoped (buyer_id = ?)', strpos($compSrc, 'buyer_id = ?') !== false);
check('transport summary scopes open jobs to the provider', strpos($compSrc, 'transport_provider_id = ?') !== false);
check('summaries are partial-failure-safe (try/catch per query)', substr_count($compSrc, 'catch (Throwable') >= 6);
// Workspace wiring across dashboards.
$farmerSrc = file_get_contents($appRoot . '/farmer_dashboard.php');
check('farmer overview carries real marketplace activity', strpos($farmerSrc, 'vayuma_farmer_marketplace_summary') !== false && strpos($farmerSrc, 'vayuma_workspace_summary_card') !== false);
check('farmer overview carries recent notifications from the account store', strpos($farmerSrc, 'vayuma_notifications_list($conn, $userId, 3)') !== false);
check('farmer enterprises carry derived status chips', strpos($farmerSrc, 'vayuma_crop_display_status($c)') !== false);
check('farmer quick actions land on real operations (calendar add form anchor exists)', strpos(file_get_contents($appRoot . '/calendar.php'), 'id="fc-add-h"') !== false);
foreach (['add_produce.php', 'seller_orders.php', 'my_produce.php', 'market_connect.php', 'notifications.php', 'help_support.php', 'calendar.php'] as $page) {
    check("farmer quick action target $page exists", is_file($appRoot . '/' . $page));
}
$transportSrc = file_get_contents($appRoot . '/transport_dashboard.php');
check('transport summary shows real open/active counts (no fake earnings)', strpos($transportSrc, 'vayuma_transport_summary') !== false && strpos($transportSrc, 'planned and not available yet') !== false);
check('buyer summary replaces static stat text with real counts', strpos(file_get_contents($appRoot . '/buyer_dashboard.php'), 'vayuma_buyer_summary') !== false);
foreach (['stakeholder_dashboard_core.php', 'stakeholder_dashboard.php', 'cooperative_dashboard.php', 'extension_dashboard.php', 'researcher_dashboard.php', 'finance_dashboard.php', 'consumer_dashboard.php', 'transport_dashboard.php'] as $page) {
    check("$page carries shared quick actions", strpos(file_get_contents($appRoot . '/' . $page), 'vayuma_workspace_quick_actions') !== false);
}
check('finance dashboard loads the mobile stylesheet with its bottom nav (5A regression)', strpos(file_get_contents($appRoot . '/finance_dashboard.php'), 'mobile-app.css?v=3') !== false && strpos(file_get_contents($appRoot . '/finance_dashboard.php'), 'mobile_bottom_nav.php') !== false);
check('farmer dashboard has no emoji icons', preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $farmerSrc) === 0);
$swSrc2 = file_get_contents($appRoot . '/sw.js');
check('cache version bumped for workspace assets (v26)', strpos($swSrc2, 'vayuma-public-v26') !== false);

echo "\n== Part K: Step 5A — PWA and service worker preservation ==\n";
$swSrc = file_get_contents($appRoot . '/sw.js');
check('cache version bumped deliberately (v26, current)', strpos($swSrc, "vayuma-public-v26") !== false);
check('no stale cache version remains', strpos($swSrc, 'vayuma-public-v25') === false && strpos($swSrc, 'vayuma-public-v24') === false);
check('navigations always go to network (no authenticated HTML ever cached)', strpos($swSrc, "request.mode === 'navigate'") !== false && strpos($swSrc, 'fetch(request).catch') !== false);
check('feedback layer precached for offline recovery pages', strpos($swSrc, 'shell-feedback.js') !== false);
check('offline fallback document still present', is_file($appRoot . '/offline.html'));
$manifest = json_decode((string) file_get_contents($appRoot . '/manifest.json'), true);
check('manifest start_url is the PWA router', ($manifest['start_url'] ?? '') === './start.php');
check('manifest background matches the splash background', ($manifest['background_color'] ?? '') === '#F4F8F5');

if (!$withDb) {
    echo "\nSummary: $pass passed, $fail failed (pure tests; add --with-db for read-only DB checks)\n";
    exit($fail === 0 ? 0 : 1);
}

echo "\n== Part E: read-only database checks ==\n";
if (!class_exists('mysqli')) { echo "  SKIP  mysqli not available\n"; exit($fail === 0 ? 0 : 1); }
try { require $appRoot . '/config/db.php'; } catch (Throwable $e) { $conn = null; }
if (!isset($conn) || !$conn) { echo "  SKIP  database unavailable\n"; exit($fail === 0 ? 0 : 1); }
$r = $conn->query("SELECT COUNT(*) AS n FROM agro_knowledge_records WHERE verification_status='pending_review' AND is_active=1");
check('staff hub queue source counts pending reviews (query runs)', $r !== false);
$r = $conn->query("SELECT COUNT(*) AS n FROM user_subscriptions s INNER JOIN subscription_plans p ON p.id=s.plan_id WHERE p.plan_type='negotiated' AND s.negotiated_approved=0 AND s.status='negotiated_plan'");
check('staff hub negotiated queue query runs', $r !== false);

echo "\nSummary: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
