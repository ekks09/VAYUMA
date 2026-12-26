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
check('shared core loads the mobile shell stylesheet', strpos($coreSrc, 'frontend/css/mobile-app.css?v=5') !== false);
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
// 2026-12-24: the buyer summary now counts through vayuma_mo_buyer_order_count
// (lib/market_orders.php), which keeps the buyer_id = ? scope per table.
check('buyer summary is buyer-scoped (buyer_id = ?)', strpos($compSrc, 'vayuma_mo_buyer_order_count') !== false
    && strpos(file_get_contents($appRoot . '/lib/market_orders.php'), 'buyer_id = ?') !== false);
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
check('finance dashboard loads the mobile stylesheet with its bottom nav (5A regression)', strpos(file_get_contents($appRoot . '/finance_dashboard.php'), 'mobile-app.css?v=5') !== false && strpos(file_get_contents($appRoot . '/finance_dashboard.php'), 'mobile_bottom_nav.php') !== false);
check('farmer dashboard has no emoji icons', preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $farmerSrc) === 0);
$swSrc2 = file_get_contents($appRoot . '/sw.js');
check('cache version bumped for shared styles (v35)', strpos($swSrc2, 'vayuma-public-v35') !== false);

echo "\n== Part M: Step 5C — marketplace consolidation and farm management ==\n";
$marketSrc = file_get_contents($appRoot . '/market_connect.php');
check('marketplace discovery uses a real COUNT query (pagination)', strpos($marketSrc, 'SELECT COUNT(*) AS n FROM produce_listings pl') !== false);
check('marketplace rows are fetched with LIMIT/OFFSET (no full-table page loads)', strpos($marketSrc, 'LIMIT ? OFFSET ?') !== false);
check('marketplace page parameter is bounded', strpos($marketSrc, '$requestPage > 1000') !== false && strpos($marketSrc, "min(\$requestPage, \$totalPages)") !== false);
check('pagination links preserve the active filters', strpos($marketSrc, 'http_build_query($marketPageParams)') !== false);
check('category names are resolved once per page (N+1 removed)', strpos($marketSrc, '$marketCatMap') !== false && strpos($marketSrc, "SELECT name, color_hex FROM produce_categories WHERE id = ?") === false);
check('marketplace has no emoji icons', preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $marketSrc) === 0);

$detailsSrc = file_get_contents($appRoot . '/produce_details.php');
check('listing detail no longer selects seller phone or email', strpos($detailsSrc, 'farmer_phone') === false && strpos($detailsSrc, 'farmer_email') === false);
check('listing detail routes contact through produce requests (privacy)', strpos($detailsSrc, 'Contact happens through VAYUMA produce requests') !== false);
check('listing detail request section is an in-page anchor target', strpos($detailsSrc, 'id="request-produce"') !== false);

$orderSrc = file_get_contents($appRoot . '/place_order.php');
check('legacy cash-style order endpoint is retired and cannot mutate orders', strpos($orderSrc, 'endpoint retired') !== false && strpos($orderSrc, 'no order was created') !== false && strpos($orderSrc, 'INSERT INTO orders') === false);
$marketOrderSrc = file_get_contents($appRoot . '/lib/market_orders.php');
check('Paystack order engine keeps row locks and concurrency-safe stock validation', strpos($marketOrderSrc, 'FOR UPDATE') !== false && strpos($marketOrderSrc, 'begin_transaction') !== false && strpos($marketOrderSrc, 'quantity >= ?') !== false);
check('new order records its payment method and checkout token before settlement', strpos($marketOrderSrc, 'payment_method, checkout_token)') !== false && strpos($marketOrderSrc, "'paystack'") !== false);
check('payments are never marked paid by a user action', strpos($orderSrc, "'paid'") === false);

$updateSrc = file_get_contents($appRoot . '/auth/update_listing.php');
foreach (["'update'", "'pause'", "'activate'"] as $allowedAction) {
    check("listing management supports " . $allowedAction, strpos($updateSrc, $allowedAction) !== false);
}
check('listing actions are allow-listed server-side', strpos($updateSrc, "in_array(\$action, ['update', 'pause', 'activate'], true)") !== false);
check('listing management is farmer-only with SQL ownership (farmer_id = ?)', strpos($updateSrc, "!== 'farmer'") !== false && strpos($updateSrc, 'farmer_id = ?') !== false);
check('listing management is POST + CSRF protected', strpos($updateSrc, 'vayuma_csrf_valid()') !== false && strpos($updateSrc, "!== 'POST'") !== false);
check('listing management validates quantity and price formats', strpos($updateSrc, "preg_match('/^\\d+(?:\\.\\d{1,2})?$/', \$quantityInput)") !== false && strpos($updateSrc, "preg_match('/^\\d+(?:\\.\\d{1,2})?$/', \$priceInput)") !== false);
check('reactivation requires a positive quantity', strpos($updateSrc, 'cannot return to the marketplace with zero quantity') !== false);
check('listing management runs inside a transaction with rollback', strpos($updateSrc, 'begin_transaction') !== false && strpos($updateSrc, 'rollback') !== false);

$cancelSrc = file_get_contents($appRoot . '/auth/cancel_order.php');
check('buyer cancellation is ownership-scoped and pending-only', strpos($cancelSrc, 'buyer_id = ?') !== false && strpos($cancelSrc, "AND status = 'pending'") !== false);
check('buyer cancellation is POST + CSRF protected', strpos($cancelSrc, 'vayuma_csrf_valid()') !== false);

$statusSrc = file_get_contents($appRoot . '/update_order_status.php');
check('accept still decrements listing quantity atomically (Step 4 logic preserved)', strpos($statusSrc, 'SET quantity=quantity-?') !== false);
check("seller decisions notify the buyer in-app (no fake channels claimed)", strpos($statusSrc, "vayuma_notification_push(") !== false && strpos($statusSrc, "'order_accepted'") !== false && strpos($statusSrc, "'order_rejected'") !== false);
check('notification failures never break the seller flow', strpos($statusSrc, 'catch (Throwable $notifyException)') !== false);

$produceSrc = file_get_contents($appRoot . '/my_produce.php');
check('my produce shows real pending request counts per listing', strpos($produceSrc, "o.status = 'pending') AS pending_requests") !== false);
check('my produce exposes update / pause / reactivate management forms', strpos($produceSrc, 'auth/update_listing.php') !== false && strpos($produceSrc, 'value="activate"') !== false);
check('my produce keeps removal', strpos($produceSrc, 'auth/remove_produce.php') !== false);

$ordersSrc = file_get_contents($appRoot . '/my_orders.php');
check('buyers can cancel pending requests from My Orders', strpos($ordersSrc, 'auth/cancel_order.php') !== false);
check('My Orders displays cancellation outcomes (notice + error flashes)', strpos($ordersSrc, "order_notice'") !== false && strpos($ordersSrc, "order_error'") !== false);

$addSrc = file_get_contents($appRoot . '/add_produce.php');
check('listing creation suggests the farmer\'s real crop records only', strpos($addSrc, 'farm_crops fc INNER JOIN farms f ON f.id = fc.farm_id WHERE f.user_id = ?') !== false);
check('crop->listing suggestions never mutate crop state', strpos($addSrc, 'UPDATE farm_crops') === false);

$farmSrc = file_get_contents($appRoot . '/farm.php');
check('farm overview keeps real status display and ownership helper', strpos($farmSrc, "ucfirst((string)\$farm['status'])") !== false);
check('farm pages carry no emoji glyphs', preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $farmSrc) === 0);

check('fields (farm sections) remain a documented dependency — no fabricated module', !is_file($appRoot . '/fields.php') && !is_file($appRoot . '/field_management.php'));

echo "\n== Part K: Step 5A — PWA and service worker preservation ==\n";
$swSrc = file_get_contents($appRoot . '/sw.js');
check('cache version bumped deliberately (v35, current)', strpos($swSrc, 'vayuma-public-v35') !== false);
check('no stale cache version remains', strpos($swSrc, 'vayuma-public-v26') === false && strpos($swSrc, 'vayuma-public-v25') === false && strpos($swSrc, 'vayuma-public-v24') === false);
check('navigations always go to network (no authenticated HTML ever cached)', strpos($swSrc, "request.mode === 'navigate'") !== false && strpos($swSrc, 'fetch(request).catch') !== false);
check('feedback layer precached for offline recovery pages', strpos($swSrc, 'shell-feedback.js') !== false);
check('offline fallback document still present', is_file($appRoot . '/offline.html'));
$manifest = json_decode((string) file_get_contents($appRoot . '/manifest.json'), true);
check('manifest start_url is the PWA router', ($manifest['start_url'] ?? '') === './start.php');
check('manifest background matches the splash background', ($manifest['background_color'] ?? '') === '#090D0B' && strpos((string) file_get_contents($appRoot . '/frontend/css/pwa-splash.css'), '#090D0B') !== false);

echo "\n== Part N: onboarding workflow, subscription access path and color balance ==\n";
$saveFarmerSrc = file_get_contents($appRoot . '/auth/save_farmer.php');
check('a missing or unconfigurable ID encryption key never blocks onboarding', strpos($saveFarmerSrc, 'onboarding must never dead-end') !== false && strpos($saveFarmerSrc, '$cipher = null;') !== false);
check('the National ID is never stored in plaintext (fail closed on confidentiality)', strpos($saveFarmerSrc, 'NEVER stored in') !== false);
check('a blank National ID now continues onboarding (nullable column, honest notice)', strpos($saveFarmerSrc, 'continues without an ID') !== false);
check('an existing encrypted ID is preserved when new encryption fails (no data loss on config gap)', strpos($saveFarmerSrc, 'never destroy') !== false && strpos($saveFarmerSrc, "(string)\$existing['farmer_id_ciphertext']") !== false);
check('profile setup no longer forces the National ID field', strpos(file_get_contents($appRoot . '/profile_setup.php'), "name=\"farmer_id\" type=\"text\" inputmode=\"numeric\" pattern=\"[0-9]{5,20}\" maxlength=\"20\" autocomplete=\"off\" oninput") !== false && strpos(file_get_contents($appRoot . '/profile_setup.php'), "' : 'required' ?>") === false);

$subSrc = file_get_contents($appRoot . '/subscription.php');
check('subscription page degrades gracefully when migrations are missing (no fatal)', strpos($subSrc, 'subscriptionUnavailable') !== false && strpos($subSrc, 'ensure_user_subscription($conn, (int)$_SESSION[\'user_id\'], $requestedRole);') !== false);
check('trial claim uses the gold accent CTA', strpos($subSrc, 'va-btn--accent') !== false && strpos($subSrc, "t('claim_cta')") !== false);
check('after claiming the trial the hero opens the dashboard ("getting started")', strpos($subSrc, "t('get_started_cta')") !== false);
check('onboarding notices surface on the subscription page (translated keys)', strpos($subSrc, 'onboarding_notice_key') !== false);
check('trial hero gradient uses only brand greens', strpos($subSrc, '#064e3b') === false && strpos($subSrc, 'var(--va-premium-gradient') !== false);

$tokensSrc = file_get_contents($appRoot . '/frontend/css/tokens.css');
check('text links are a distinct darker green with underline (color balance)', strpos($tokensSrc, 'color: var(--va-green-dark, #066A36);') !== false && strpos($tokensSrc, 'text-underline-offset: 3px;') !== false);
check('gold accent button variant exists on the token layer', strpos($tokensSrc, '.va-btn--accent') !== false && strpos($tokensSrc, '#E2B93B') !== false);
check('neutral tertiary button variant exists', strpos($tokensSrc, '.va-btn--neutral') !== false);
$additionSrc = file_get_contents($appRoot . '/frontend/css/components_addition.css');
check('accent and neutral variants also exist on the addition layer', strpos($additionSrc, '.va-btn--accent') !== false && strpos($additionSrc, '.va-btn--neutral') !== false);

$roleSrc = file_get_contents($appRoot . '/role.php');
check('role page farmer hero carries no emoji', preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $roleSrc) === 0);
$farmSetupSrc = file_get_contents($appRoot . '/farm_setup.php');
check('farm setup carries no checkmark glyphs', preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $farmSetupSrc) === 0);
check('shared style assets are cache-busted consistently', strpos($roleSrc, 'tokens.css?v=20261130-premium') !== false && strpos(file_get_contents($appRoot . '/includes/ui_simple.php'), 'components_addition.css?v=20261130-balance') !== false);
check('manifest exposes app shortcuts for produce, market and subscription', ($manifest['shortcuts'][2]['name'] ?? '') === 'My produce' && ($manifest['shortcuts'][3]['name'] ?? '') === 'Subscription');
check('no duplicate manifest file remains (single source of truth)', !is_file($appRoot . '/manifest.webmanifest'));


echo "\n== Part O: onboarding funnel — intro, join choice, premium theme ==\n";
$introSrc = file_get_contents($appRoot . '/pwa_welcome.php');
check('intro has four image slides (Safaricom-style tiles)', substr_count($introSrc, 'class="pw-slide"') === 4 && substr_count($introSrc, 'assets/images/pwa/slide-') >= 8);
check('intro walkthrough: Next, Back, dots, then Getting Started (translated)', strpos($introSrc, 'id="pwNext"') !== false && strpos($introSrc, 'id="pwBack"') !== false && strpos($introSrc, "t('intro_start')") !== false);
check('intro final CTA opens the signup/login choice (join.php)', strpos($introSrc, 'href="join.php"') !== false);
check('intro declares the one-month free offer with a gold pill (translated)', strpos($introSrc, "t('intro_pill')") !== false && strpos($introSrc, 'pw-pill') !== false && strpos($introSrc, '--pw-accent') !== false);
check('intro slide 4 states the one-time account-registered trial (translated)', strpos($introSrc, "t('intro_s4_copy')") !== false);
check('returning visitors skip to the choice screen, not straight to registration', strpos($introSrc, "location.replace('join.php')") !== false);
check('intro carries no emoji', preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $introSrc) === 0);

$joinSrc = file_get_contents($appRoot . '/join.php');
check('join page offers Claim your account and Log in, translated', strpos($joinSrc, 'href="claim_account.php"') !== false && strpos($joinSrc, "t('join_new_cta')") !== false && strpos($joinSrc, 'href="login.php"') !== false);
check('join page explains the one-time account-registered offer honestly (translated)', strpos($joinSrc, "t('join_fineprint')") !== false && strpos($joinSrc, 'href="subscription.php"') !== false);
check('join page uses the premium gradient and gold tag', strpos($joinSrc, '#063B24 0%, #066A36 52%, #087D42 100%') !== false && strpos($joinSrc, '--jn-gold') !== false);
check('join page carries no emoji', preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $joinSrc) === 0);

$startSrc = file_get_contents($appRoot . '/start.php');
check('PWA start routes first-launch standalone to the intro', strpos($startSrc, "location.replace('pwa_welcome.php')") !== false);
check('PWA start routes signed-in users to their dashboard', strpos($startSrc, 'vayuma_role_route') !== false);

$welcomeSrc = file_get_contents($appRoot . '/welcome.php');
check('web landing Get Started opens the choice screen', strpos($welcomeSrc, 'href="join.php"') !== false);
$registerSrc = file_get_contents($appRoot . '/register.php');
check('sign-in setup registers email + password for a verified staff claim', strpos($registerSrc, 'name="email"') !== false && strpos($registerSrc, 'name="password"') !== false && strpos($registerSrc, 'vayuma_claim_pending_record') !== false);
$processSrc = file_get_contents($appRoot . '/auth/register_process.php');
check('claim registration verifies the email by OTP and hands off to login (no auto-auth bypass)', strpos($processSrc, 'vayuma_otp_create') !== false && strpos($processSrc, "'registration'") !== false && strpos($processSrc, 'login.php') !== false);
$loginSrc = file_get_contents($appRoot . '/login.php');
check('login shows the post-registration notice (translated key)', strpos($loginSrc, 'registration_notice_key') !== false);

$saveFarmerSrc = file_get_contents($appRoot . '/auth/save_farmer.php');
check('personal details now proceed to the Billing/Subscription page', strpos($saveFarmerSrc, "header('Location: ../subscription.php');") !== false);
check('the free-access claim is described as one-time and account-registered (translated key)', strpos($saveFarmerSrc, 'onboard_saved_claim') !== false);
$claimSrc = file_get_contents($appRoot . '/claim_trial.php');
check('trial claim stays one-time per account at the SQL level', strpos($claimSrc, 'has_used_trial=0') !== false);
$roleSrc2 = file_get_contents($appRoot . '/role.php');
check('category screen asks the farmer question through the translation layer', strpos($roleSrc2, "t('role_farmer_question')") !== false);

$tokensSrc2 = file_get_contents($appRoot . '/frontend/css/tokens.css');
check('premium gradient + elevation tokens exist on the token layer', strpos($tokensSrc2, '--va-premium-gradient') !== false && strpos($tokensSrc2, '--va-shadow-premium') !== false);
$subSrc2 = file_get_contents($appRoot . '/subscription.php');
check('subscription hero uses the premium gradient', strpos($subSrc2, 'var(--va-premium-gradient') !== false);
$splashSrc = file_get_contents($appRoot . '/frontend/css/pwa-splash.css');
check('loading screen refreshed on brand palette (honest, no fake progress)', strpos($splashSrc, '#111814') !== false && strpos($splashSrc, 'no fake percentages') !== false);
check('splash stylesheet cache-busted', strpos(file_get_contents($appRoot . '/includes/pwa.php'), 'pwa-splash.css?v=4') !== false);
$swSrc3 = file_get_contents($appRoot . '/sw.js');
check('service worker bumped for the refreshed chat assets (v35)', strpos($swSrc3, 'vayuma-public-v35') !== false && strpos($swSrc3, 'vayuma-public-v34') === false);
check('intro slide images stay precached for offline first launch', substr_count($swSrc3, 'assets/images/pwa/slide-') >= 8);


echo "\n== Part P: activation checklist, trial reminders, Swahili funnel ==\n";
check('activation checklist component exists with real-state queries', is_file($appRoot . '/includes/activation_checklist.php'));
$actSrc = file_get_contents($appRoot . '/includes/activation_checklist.php');
check('checklist steps read the member\'s own data only (ownership-scoped)', strpos($actSrc, 'farmer_profiles WHERE user_id = ?') !== false && strpos($actSrc, 'farm_crops fc INNER JOIN farms f ON f.id = fc.farm_id WHERE f.user_id = ?') !== false && strpos($actSrc, 'produce_listings WHERE farmer_id = ?') !== false);
check('claim step state comes from the real subscription (never fabricated)', strpos($actSrc, 'subscription_is_accessible') !== false && strpos($actSrc, "'buyer' || \$role === 'consumer'") !== false);
check('checklist hides itself completely when every step is done', strpos($actSrc, "'all_done'") !== false);
check('checklist degrades to nothing on query failure (no wrong status)', strpos($actSrc, 'return null;') !== false);
$dashSrcP = file_get_contents($appRoot . '/farmer_dashboard.php');
check('farmer dashboard renders the checklist only when steps remain', strpos($dashSrcP, 'vayuma_activation_steps($conn, $userId, ') !== false && strpos($dashSrcP, 'vayuma_activation_checklist_render($vayumaActivation[\'steps\'])') !== false);
check('farm setup welcome shows the checklist (guides setup -> claim)', strpos(file_get_contents($appRoot . '/farm_setup.php'), 'vayuma_activation_steps') !== false);
check('checklist labels are translated', strpos($actSrc, "t('checklist_step_profile')") !== false && strpos($actSrc, "t('checklist_step_listing')") !== false);

$remindSrc = file_get_contents($appRoot . '/lib/trial_reminders.php');
check('trial reminders are idempotent via per-subscription dedupe keys', strpos($remindSrc, "trial_ending_5d_") !== false && strpos($remindSrc, "trial_ending_1d_") !== false && strpos($remindSrc, "trial_ended_") !== false);
check('reminders fire at 5 days, last day and on recent expiry', strpos($remindSrc, "5 * 86400") !== false && strpos($remindSrc, "1 * 86400") !== false && strpos($remindSrc, "2 * 86400") !== false);
check('reminder failures never break the page (caught and logged)', strpos($remindSrc, 'Trial reminders unavailable') !== false);
$notifLibSrc = file_get_contents($appRoot . '/lib/farm_notifications.php');
check('subscription reminder types are allowed notification types', strpos($notifLibSrc, "'trial_ending', 'trial_ended'") !== false);
$notifPageSrc = file_get_contents($appRoot . '/notifications.php');
// Notification centre v2: chip labels are translated (nc_chip_subscription) and the legacy ?type=trial_ending link is kept.
check('notifications page groups and filters subscription reminders', strpos($notifPageSrc, "['subscription', 'nc_chip_subscription', 'trial_ending', 'neutral']") !== false && strpos($notifPageSrc, "'?type=' . \$chipType") !== false);
foreach (['farmer_dashboard.php', 'buyer_dashboard.php', 'subscription.php', 'farm_setup.php'] as $syncPage) {
    check("trial reminder sync runs on $syncPage", strpos(file_get_contents($appRoot . '/' . $syncPage), 'vayuma_trial_reminders_sync') !== false);
}
check('reminders are in-app rows only — no delivery channel is claimed', strpos($remindSrc, 'in-app only') !== false && strpos($remindSrc, 'No SMS/email is') !== false);

$langSrc = file_get_contents($appRoot . '/includes/language.php');
check('funnel strings exist in BOTH English and Swahili dictionaries', substr_count($langSrc, "'join_new_cta'") === 2 && substr_count($langSrc, "'intro_s4_title'") === 2 && substr_count($langSrc, "'claim_cta'") === 2);
check('Swahili is a real translation, not a copy of English', strpos($langSrc, "'join_new_cta' => 'Anza bila malipo'") !== false && strpos($langSrc, "'intro_s1_title' => 'Kilimo, kilichounganishwa.'") !== false && strpos($langSrc, "'role_farmer_question' => 'Wewe ni mkulima? Anza'") !== false);
check('trial reminder copy exists in both languages', substr_count($langSrc, "'trial_remind_soon_title'") === 2 && substr_count($langSrc, "'trial_ended_body'") === 2);
check('t() fallback still resolves en -> key (missing sw keys cannot break pages)', strpos($langSrc, '?? $translations[\'en\'][$key] ?? $key;') !== false);
$introSrcP = file_get_contents($appRoot . '/pwa_welcome.php');
check('intro slides render through the translation layer', substr_count($introSrcP, "t('intro_s") === 11);
$joinSrcP = file_get_contents($appRoot . '/join.php');
check('join page copy renders through the translation layer', strpos($joinSrcP, "t('join_hero')") !== false && strpos($joinSrcP, "t('join_existing_sub')") !== false);
$subSrcP = file_get_contents($appRoot . '/subscription.php');
check('claim and getting-started CTAs render through sprintf(t(...)) with real values', strpos($subSrcP, "sprintf(t('claim_cta')") !== false && strpos($subSrcP, "sprintf(t('get_started_cta')") !== false);
$roleSrcP = file_get_contents($appRoot . '/role.php');
check('category screen farmer question is translated', strpos($roleSrcP, "t('role_farmer_question')") !== false);
$claimSrcP = file_get_contents($appRoot . '/claim_trial.php');
check('trial claim notices use translation keys with safe arguments', strpos($claimSrcP, 'trial_notice_key') !== false && strpos($claimSrcP, 'trial_notice_arg2') !== false);


echo "\n== Part Q: resume routing, buyer checklist, plan value, funnel measurement ==\n";
$loginSrc = file_get_contents($appRoot . '/auth/login.php');
check('login resumes an incomplete farm-setup wizard at the exact step', strpos($loginSrc, 'Resume-where-you-left-off') !== false && strpos($loginSrc, 'farmer_onboarding_progress WHERE user_id = ?') !== false);
check('resume only triggers for a started, incomplete wizard (identity/location/baseline)', strpos($loginSrc, "'identity', 'location', 'baseline'") !== false && strpos($loginSrc, "['review_done'] ?? 0") !== false);
check('resume redirect carries the saved step and starts the wizard', strpos($loginSrc, "farm_setup.php?step=' . \$resumeStep . '&start=1'") !== false);
check('resume lookup failure falls back to normal routing (never blocks login)', strpos($loginSrc, 'onboarding resume lookup unavailable') !== false);
$pendingPos = strpos($loginSrc, '$_SESSION[\'pending_feature\']');
$resumePos = strpos($loginSrc, 'Resume-where-you-left-off');
check('resume runs before the pending-feature redirect (correct precedence)', $resumePos !== false && $pendingPos !== false && $resumePos < $pendingPos);

$actSrc2 = file_get_contents($appRoot . '/includes/activation_checklist.php');
check('buyers and consumers get their own real-state checklist', strpos($actSrc2, "'buyer' || \$role === 'consumer'") !== false && strpos($actSrc2, 'vayuma_buyer_activation_steps') !== false);
check('buyer steps read saved items and the member\'s own orders only', strpos($actSrc2, 'saved_items WHERE user_id = ?') !== false && strpos($actSrc2, 'orders WHERE buyer_id = ?') !== false);
check('buyer checklist hides itself when complete (same self-hiding rule)', strpos($actSrc2, '$claimDone && $saveDone && $requestDone') !== false);
foreach (['buyer_dashboard.php', 'consumer_dashboard.php'] as $parityPage) {
    $paritySrc = file_get_contents($appRoot . '/' . $parityPage);
    check("{$parityPage} renders the checklist only while steps remain", strpos($paritySrc, 'vayuma_activation_steps($conn, (int)$user_id') !== false && strpos($paritySrc, "['all_done']") !== false);
}
$dashSrcQ = file_get_contents($appRoot . '/farmer_dashboard.php');
check('farmer checklist uses the session role (no hardcoded assumption)', strpos($dashSrcQ, '($_SESSION[\'role\'] ?? \'farmer\')') !== false);
check('buyer checklist labels are translated', substr_count(file_get_contents($appRoot . '/includes/language.php'), "'checklist_step_save'") === 2);

$subSrcQ = file_get_contents($appRoot . '/subscription.php');
check('billing page shows a per-role value list from a real-feature map', strpos($subSrcQ, '$valueMap') !== false && strpos($subSrcQ, 'value_farmer_3') !== false && strpos($subSrcQ, 'value_transport_1') !== false);
check('value list renders through translations with the honest note', strpos($subSrcQ, "t('value_title')") !== false && strpos($subSrcQ, "t('value_note')") !== false);
check('roles without a specific list get the accurate generic one', strpos($subSrcQ, "'value_generic_1', 'value_generic_2', 'value_generic_3', 'value_generic_4'") !== false);
$langSrcQ = file_get_contents($appRoot . '/includes/language.php');
foreach (["'value_title'", "'value_farmer_1'", "'value_buyer_1'", "'value_transport_1'", "'value_generic_4'", "'value_note'"] as $valueKeyNeedle) {
    check("{$valueKeyNeedle} exists in both languages", substr_count($langSrcQ, $valueKeyNeedle) === 2);
}

$migrationSrc = file_get_contents($appRoot . '/database/migrations/funnel_measurement.sql');
check('funnel measurement migration exists and is idempotent', strpos($migrationSrc, 'CREATE TABLE IF NOT EXISTS vayuma_funnel_counts') !== false && strpos($migrationSrc, 'PRIMARY KEY (day, step)') !== false);
$funnelSrc = file_get_contents($appRoot . '/lib/funnel_measurement.php');
check('funnel steps are allow-listed and counters are atomic', strpos($funnelSrc, 'signup_complete') !== false && strpos($funnelSrc, 'ON DUPLICATE KEY UPDATE') !== false);
check('no user identifiers are ever recorded (aggregate only)', strpos($funnelSrc, 'user_id') === false && strpos($migrationSrc, 'user_id') === false);
check('missing migration or DB fault never breaks a member flow', strpos($funnelSrc, 'Funnel measurement unavailable') !== false);
$measureMap = [
    'includes/claim_registration.php' => 'signup_complete',
    'auth/save_role.php' => 'role_chosen',
    'auth/save_farm_step.php' => 'farm_setup_complete',
    'auth/save_farmer.php' => 'profile_saved',
    'claim_trial.php' => 'trial_claimed',
];
foreach ($measureMap as $measurePage => $measureStep) {
    $measureNeedle = "vayuma_funnel_measure(\$conn, '{$measureStep}')";
    check("{$measurePage} records {$measureStep}", strpos(file_get_contents($appRoot . '/' . $measurePage), $measureNeedle) !== false);
}
check('role_chosen counts first-time choices only', strpos(file_get_contents($appRoot . '/auth/save_role.php'), 'if ($currentRole === \'\')') !== false);
check('install doc lists the funnel migration as optional', strpos(file_get_contents($appRoot . '/VAYUMA_MASTER_INSTALL.md'), 'funnel_measurement.sql') !== false);


echo "\n== Part R: Phase 7 Stage B — AI foundation (provider, events, context, admin) ==\n";
$configSrc = file_get_contents($appRoot . '/config/ai.php');
check('AI config keeps secrets env-driven (never in the repository)', strpos($configSrc, "getenv('NVIDIA_API_KEY')") !== false && strpos($configSrc, 'api_key\' => \'') === false);
check('per-task AI configuration exists for all five tasks', substr_count($configSrc, "'chat' =>") === 1 && strpos($configSrc, "'blueprint_review'") !== false && strpos($configSrc, "'classification'") !== false);
check('fallback provider slot is disabled by default (never invented)', strpos($configSrc, "'provider' => ''") !== false && strpos($configSrc, 'VAYUMA_AI_FALLBACK_KEY') !== false);

$providerSrc = file_get_contents($appRoot . '/lib/ai/provider.php');
check('single provider entry point with an allow-listed task set', strpos($providerSrc, 'VAYUMA_AI_TASKS') !== false && substr_count($providerSrc, "'recommendation_interpret'") >= 1 && strpos($providerSrc, 'unknown_task') !== false);
check('circuit breaker opens after consecutive failures within a window', strpos($providerSrc, 'VAYUMA_AI_CIRCUIT_THRESHOLD = 5') !== false && strpos($providerSrc, 'VAYUMA_AI_CIRCUIT_WINDOW_SECONDS = 120') !== false);
check('at most one retry; 4xx never retried', strpos($providerSrc, 'VAYUMA_AI_MAX_RETRIES = 1') !== false && strpos($providerSrc, 'retrying cannot help') !== false);
check('AI request log stores metadata only — never prompt or response bodies', preg_match('/INSERT INTO ai_request_log[^\']*\'/s', $providerSrc, $logInsert) === 1 && strpos($logInsert[0], 'content') === false && strpos($logInsert[0], 'messages') === false);
check('unconfigured provider degrades gracefully (ok=false, not_configured)', strpos($providerSrc, "'not_configured'") !== false);
check('missing ai_request_log table never breaks an AI call', strpos($providerSrc, 'AI request log unavailable') !== false);
check('system instructions stay code-owned; roles restricted', strpos($providerSrc, "['system', 'user', 'assistant']") !== false);

$eventsSrc = file_get_contents($appRoot . '/lib/ai/events.php');
check('event publisher allow-lists real platform events only', strpos($eventsSrc, 'VAYUMA_AI_EVENT_TYPES') !== false && strpos($eventsSrc, 'order_accepted') !== false && strpos($eventsSrc, 'nonexistent modules') !== false);
check('events are md5-deduped and idempotent (affected_rows === 1)', strpos($eventsSrc, 'md5($payloadJson)') !== false && strpos($eventsSrc, 'affected_rows === 1') !== false);
check('event publish failure never breaks the member flow', strpos($eventsSrc, 'AI event publish unavailable') !== false);

$migrationSrc = file_get_contents($appRoot . '/database/migrations/ai_intelligence_core.sql');
check('AI migration creates the three foundation tables idempotently', substr_count($migrationSrc, 'CREATE TABLE IF NOT EXISTS') === 3 && strpos($migrationSrc, 'ai_platform_events') !== false && strpos($migrationSrc, 'ai_request_log') !== false && strpos($migrationSrc, 'ai_notification_prefs') !== false);
check('every ALTER is guarded by an information_schema pre-check', substr_count($migrationSrc, 'information_schema.COLUMNS') >= 12);
check('recommendation lifecycle widened honestly (presented/snoozed only)', strpos($migrationSrc, "'presented'") !== false && strpos($migrationSrc, "'snoozed'") !== false && strpos($migrationSrc, 'cannot occur in this backend') !== false);
check('farm_id made nullable with a guarded MODIFY (no data loss)', strpos($migrationSrc, 'IS_NULLABLE') !== false && strpos($migrationSrc, 'MODIFY COLUMN farm_id INT NULL') !== false);
check('migration is additive: no DROP or DELETE anywhere', stripos($migrationSrc, 'DROP TABLE') === false && stripos($migrationSrc, 'DROP COLUMN') === false && stripos($migrationSrc, 'DELETE FROM') === false);

$adminSrc = file_get_contents($appRoot . '/admin_ai_dashboard.php');
check('AI dashboard is gated by the admin allow-list', strpos($adminSrc, 'is_vayuma_admin') !== false);
check('metrics distinguish unavailable from zero (no fabricated analytics)', strpos($adminSrc, 'migration not applied or query failed') !== false && strpos($adminSrc, 'genuinely none') !== false);
check('AI dashboard exposes no per-member records (aggregates only)', strpos($adminSrc, 'WHERE user_id') === false);

$contextSrc = file_get_contents($appRoot . '/lib/ai/context.php');
check('context engine switches by role (farmer, buyer-type, transport, aggregates)', strpos($contextSrc, "'buyer', 'consumer', 'retailer'") !== false && strpos($contextSrc, 'vayuma_ai_transport_context') !== false);
check('all member contexts are ownership-scoped (user_id = ?)', substr_count($contextSrc, 'user_id = ?') >= 5);
check('context engine never selects contact fields', stripos($contextSrc, 'u.phone') === false && stripos($contextSrc, 'email') === false);
check('context has a hard size cap (no whole-database prompts)', strpos($contextSrc, 'VAYUMA_AI_CONTEXT_MAX_CHARS = 9000') !== false);
check('farmer context reuses the verified Step 4 pack (one source of truth)', strpos($contextSrc, 'vayuma_ai_farm_context') !== false && strpos($contextSrc, 'vayuma_ai_context_pack') !== false);
check('aggregate roles get counts only (no per-member data)', strpos($contextSrc, 'vayuma_ai_aggregate_context') !== false && strpos($contextSrc, 'SELECT COUNT(*)') !== false);

$notifSrc = file_get_contents($appRoot . '/lib/farm_notifications.php');
check('notification push stays backward compatible (optional options)', strpos($notifSrc, 'array $options = []') !== false && strpos($notifSrc, "['low', 'normal', 'high', 'urgent']") !== false && strpos($notifSrc, '$options[\'priority\']') !== false);
check('notifications keep working before the migration (legacy fallback insert)', strpos($notifSrc, 'INSERT IGNORE INTO farm_notifications (user_id, farm_id, activity_id, recommendation_id, type, title, body, dedupe_key)') !== false && strpos($notifSrc, 'keep working unchanged') !== false);
check('new intelligence notification types are allow-listed', strpos($notifSrc, "'ai_insight', 'marketplace_opportunity', 'operational_reminder'") !== false);


echo "\n== Part S: Phase 7 Stage C — operational intelligence and conversational generalisation ==\n";
$publisherMap = [
    'includes/claim_registration.php' => "'account_registered'",
    'auth/save_role.php' => "'role_chosen'",
    'auth/save_farm_step.php' => "'farm_registered'",
    'auth/save_farmer.php' => "'profile_saved'",
    'claim_trial.php' => "'trial_claimed'",
    'auth/save_produce_listing.php' => "'listing_created'",
    'auth/update_listing.php' => "'listing_paused'",
    'auth/remove_produce.php' => "'listing_removed'",
    'update_order_status.php' => "'order_accepted'",
    'auth/cancel_order.php' => "'order_cancelled'",
    'calendar.php' => "'activity_completed'",
];
foreach ($publisherMap as $publisherPage => $eventTypeNeedle) {
    $publisherSrc = file_get_contents($appRoot . '/' . $publisherPage);
    check("{$publisherPage} publishes {$eventTypeNeedle}", strpos($publisherSrc, 'vayuma_ai_event_publish') !== false && strpos($publisherSrc, $eventTypeNeedle) !== false);
}
$saveFarmSrc = file_get_contents($appRoot . '/auth/save_farm_step.php');
check('farm setup publishes setup completion and per-crop events', strpos($saveFarmSrc, "'farm_setup_completed'") !== false && strpos($saveFarmSrc, "'crop_registered'") !== false);
$updateListingSrc = file_get_contents($appRoot . '/auth/update_listing.php');
check('listing pause and reactivate both publish events', strpos($updateListingSrc, "'listing_reactivated'") !== false);
$orderStatusSrc = file_get_contents($appRoot . '/update_order_status.php');
check('order rejection publishes too', strpos($orderStatusSrc, "'order_rejected'") !== false);
$calendarSrc = file_get_contents($appRoot . '/calendar.php');
check('calendar skipped activities publish as well', strpos($calendarSrc, "'activity_skipped'") !== false);

$evalSrc = file_get_contents($appRoot . '/lib/ai/evaluators.php');
check('evaluator is deterministic-only (no provider dependency)', strpos($evalSrc, 'vayuma_ai_complete') === false && strpos($evalSrc, 'Deterministic platform evaluators') !== false);
check('evaluator reads only this member\'s events with an attempts guard', strpos($evalSrc, 'actor_user_id = ?') !== false && strpos($evalSrc, 'attempts < 5') !== false);
check('evaluator verifies the crop still belongs to the member before advising', strpos($evalSrc, 'WHERE fc.id = ? AND f.user_id = ?') !== false);
check('account recommendations dedupe by semantic key', strpos($evalSrc, "'listing_opportunity_crop_'") !== false && strpos($evalSrc, "'order_followup_'") !== false);
check('events always reach a terminal state (done with note, or failed)', strpos($evalSrc, "'no deterministic rule for this role'") !== false && strpos($evalSrc, "'failed', 'rule error'") !== false);
check('account-scope recommendations store role and NULL farm', strpos($evalSrc, 'crop_id, scope, role_key') !== false && strpos($evalSrc, 'VALUES (NULL') !== false);
check('evaluator strings are translated', strpos($evalSrc, "t('eval_listing_opportunity_title')") !== false && strpos($evalSrc, "t('eval_order_followup_title')") !== false);
$dashSrcR = file_get_contents($appRoot . '/farmer_dashboard.php');
check('farmer dashboard runs the evaluator opportunistically', strpos($dashSrcR, 'vayuma_ai_evaluator_sync') !== false);

$apiSrc = file_get_contents($appRoot . '/ai_recommendation_api.php');
check('calendar conversion uses LEFT JOIN and guards account-scope rows', strpos($apiSrc, 'LEFT JOIN farms f ON f.id=r.farm_id') !== false && strpos($apiSrc, 'does not create a calendar activity') !== false);

$feedbackSrc = file_get_contents($appRoot . '/ai_chat_api.php');
check('chat answers persist helpful/not-helpful ratings behind the session gate', strpos($feedbackSrc, 'ai_answer_feedback') !== false && strpos($feedbackSrc, 'ai_feedback_ids') !== false);
check('chat model call goes through the provider abstraction (logging + circuit breaker)', strpos($feedbackSrc, "vayuma_ai_complete(" . '$conn, ' . "'chat'") !== false && strpos($feedbackSrc, "curl_init('https://integrate.api.nvidia.com") === false);
check('chat keeps its own quota, consent gate and session-close discipline', strpos($feedbackSrc, 'vayuma_reserve_ai_request') !== false && strpos($feedbackSrc, 'external_consent') !== false && strpos($feedbackSrc, 'session_write_close()') !== false);
check('answer feedback migration is additive and text-free', strpos(file_get_contents($appRoot . '/database/migrations/ai_answer_feedback.sql'), 'CREATE TABLE IF NOT EXISTS ai_answer_feedback') !== false && strpos(file_get_contents($appRoot . '/database/migrations/ai_answer_feedback.sql'), 'No conversation text is stored') !== false);

$notifSrcS = file_get_contents($appRoot . '/lib/farm_notifications.php');
check('notification push honours quiet hours with an overnight window', strpos($notifSrcS, '$nowMinutes >= $startMinutes || $nowMinutes < $endMinutes') !== false);
check('urgent priority bypasses quiet hours and the daily cap', strpos($notifSrcS, "if (" . '$priority' . " !== 'urgent')") !== false);
check('preferences unavailable = deliver as before (no suppression)', strpos($notifSrcS, 'deliver as before') !== false);

$prefsEndpoint = file_get_contents($appRoot . '/auth/save_notification_prefs.php');
check('notification preferences endpoint validates times, cap and pairing', strpos($prefsEndpoint, 'between 1 and 50') !== false && strpos($prefsEndpoint, 'Set both quiet-hours times, or clear both') !== false);
$notifPageSrc = file_get_contents($appRoot . '/notifications.php');
check('notifications page offers the preferences form with honest migration notice', strpos($notifPageSrc, 'auth/save_notification_prefs.php') !== false && strpos($notifPageSrc, "t('prefs_title')") !== false);
$langSrcS = file_get_contents($appRoot . '/includes/language.php');
check('preferences and evaluator strings exist in both languages', substr_count($langSrcS, "'prefs_title'") === 2 && substr_count($langSrcS, "'eval_listing_opportunity_body'") === 2);

$adminSrcS = file_get_contents($appRoot . '/admin_ai_dashboard.php');
check('admin dashboard shows persisted answer feedback aggregates', strpos($adminSrcS, 'ai_answer_feedback') !== false && strpos($adminSrcS, 'Marked helpful') !== false);
$providerSrcS = file_get_contents($appRoot . '/lib/ai/provider.php');
check('AI config accessor serves the plain-array config (no fatal on first AI call)', strpos($providerSrcS, 'function vayuma_ai_config(): array') !== false && strpos($providerSrcS, '/../../config/ai.php') !== false && strpos($providerSrcS, "function_exists(") !== false && strpos($providerSrcS, "'vayuma_ai_config'") !== false);
check('register publisher casts the created user id safely', strpos(file_get_contents($appRoot . '/includes/claim_registration.php'), '$publishedUserId = (int)$userId;') !== false);

$installSrcS = file_get_contents($appRoot . '/VAYUMA_MASTER_INSTALL.md');
check('install doc lists the AI migrations (19 and 20)', strpos($installSrcS, 'ai_intelligence_core.sql') !== false && strpos($installSrcS, 'ai_answer_feedback.sql') !== false);


echo "\n== Part T: Phase 7 Stage C follow-through — conversational generalisation (7.2) ==\n";
$advisorSrcT = file_get_contents($appRoot . '/lib/ai_advisor.php');
check('drawer ask routes through the provider abstraction', strpos($advisorSrcT, 'vayuma_ai_complete(') !== false && strpos($advisorSrcT, "'recommendation_interpret'") !== false && strpos($advisorSrcT, 'curl_init((string)') === false);
check('advisor keeps deterministic retrieval and strict validation', strpos($advisorSrcT, 'vayuma_knowledge_for_crop') !== false && strpos($advisorSrcT, 'vayuma_ai_parse_recommendation') !== false && strpos($advisorSrcT, 'vayuma_ai_rag_payload') !== false);
check('saved recommendation correlates with its metadata log row', strpos($advisorSrcT, "['request_ref']") !== false && strpos($advisorSrcT, 'ai_request_ref') !== false);
check('advisor quota gate stays in place', strpos($advisorSrcT, 'vayuma_reserve_ai_request') !== false);
$chatSrcT = file_get_contents($appRoot . '/ai_chat_api.php');
check('chat grounds general questions with the role-aware context engine', strpos($chatSrcT, 'lib/ai/context.php') !== false && strpos($chatSrcT, 'vayuma_ai_context_for(') !== false);
check('farmers sharing farm details keep the established farm-question path', strpos($chatSrcT, '$farmDetailsShared') !== false && strpos($chatSrcT, "=== 'farmer'") !== false);
check('role context disclosure is honest in both states', strpos($chatSrcT, 'contact details excluded): included') !== false && strpos($chatSrcT, 'account summary: unavailable') !== false);
check('role context reaches the model through the evidence channel', strpos($chatSrcT, 'rtrim($providerEvidence)') !== false);
check('context engine only ever sees the session member id', strpos($chatSrcT, 'vayuma_ai_context_for(') !== false && strpos($chatSrcT, '(int)$_SESSION[') !== false);
check('no endpoint keeps a direct model HTTP call', strpos($chatSrcT, 'curl_init') === false && strpos($advisorSrcT, 'curl_init') === false);
check('provider tasks in use cover chat and recommendation interpretation', substr_count($chatSrcT, "'chat'") >= 1 && substr_count($advisorSrcT, "'recommendation_interpret'") >= 1);


echo "\n== Part U: Phase 7 Stage D — agricultural intelligence (7.4) ==\n";
$schedSrcU = file_get_contents($appRoot . '/lib/agronomy_scheduler.php');
check('blueprint builder computes the plan without any calendar write', strpos($schedSrcU, 'function vayuma_schedule_blueprint(') !== false);
$bpStart = (int)strpos($schedSrcU, 'function vayuma_schedule_blueprint(');
$bpEnd = (int)strpos($schedSrcU, 'function vayuma_schedule_commit_blueprint(');
$bpBody = substr($schedSrcU, $bpStart, $bpEnd - $bpStart);
check('blueprint builder is pure (no INSERT, no notification)', strpos($bpBody, 'INSERT INTO farm_calendar_activities') === false && strpos($bpBody, 'vayuma_notification_push') === false);
$commitBody = substr($schedSrcU, $bpEnd, (int)strpos($schedSrcU, 'function vayuma_schedule_recalculate(') - $bpEnd);
check('blueprint commit re-runs the duplicate guard before inserting', strpos($commitBody, 'source_rule_id') !== false && strpos($commitBody, 'already on the calendar were skipped') !== false);
check('compatibility generate path is blueprint plus commit', strpos($schedSrcU, 'vayuma_schedule_blueprint($conn, $farmId, $userId, $cropId)') !== false && strpos($schedSrcU, 'vayuma_schedule_commit_blueprint($conn') !== false);
check('enterprise-add auto generation keeps its verified direct path', strpos(file_get_contents($appRoot . '/auth/update_farm_crops.php'), 'vayuma_schedule_generate($conn') !== false);
$calSrcU = file_get_contents($appRoot . '/calendar.php');
check('farmer-requested generation now produces a review draft, not a write', strpos($calSrcU, "'schedule_blueprint_draft'") !== false && strpos($calSrcU, 'vayuma_schedule_generate(') === false && strpos($calSrcU, 'vayuma_schedule_blueprint($conn') !== false);
check('review draft is bound to the member, key-checked and expires after an hour', strpos($calSrcU, 'hash_equals') !== false && strpos($calSrcU, '<= 3600') !== false && strpos($calSrcU, '] ?? 0) !== $userId') !== false);
check('commit validates every adjusted date server-side', strpos($calSrcU, 'vayuma_cal_valid_date((string)($_POST[') !== false && strpos($calSrcU, '][$idx] ?? ') !== false);
check('only confirmed rows are committed', strpos($calSrcU, '$_POST[\'include\'][$idx]') !== false && strpos($calSrcU, 'Farmer requested schedule (reviewed blueprint)') !== false);
check('review panel is honest that nothing is written yet', strpos($calSrcU, 'Review planned activities — nothing added yet') !== false && strpos($calSrcU, 'deterministic, no AI') !== false);
check('review panel shows the proposed dates and windows with gaps disclosed', strpos($calSrcU, 'name="date[') !== false && strpos($calSrcU, 'window <?=') !== false && strpos($calSrcU, '$reviewDraft[\'gaps\']') !== false);
check('review can be discarded explicitly', strpos($calSrcU, "'review_cancel'") !== false && strpos($calSrcU, 'Discard plan') !== false);
check('plan button still invites the farmer (now into review)', strpos($calSrcU, 'Plan activities') !== false);

$knowSrcU = file_get_contents($appRoot . '/lib/agronomy_knowledge.php');
check('knowledge update whitelist carries the provenance metadata', strpos($knowSrcU, "'source_publication_date'") !== false && strpos($knowSrcU, "'geographic_scope'") !== false);
check('section ingestion stores provenance metadata', strpos($knowSrcU, 'source_publication_date, geographic_scope') !== false);
check('knowledge library does no network fetching (manual reviewed entry only)', strpos($knowSrcU, 'curl_init') === false && strpos($knowSrcU, 'file_get_contents(\'http') === false);

$admSrcU = file_get_contents($appRoot . '/admin_agro_knowledge.php');
check('admin create persists provenance metadata with a validated date', strpos($admSrcU, 'source_publication_date, geographic_scope') !== false && substr_count($admSrcU, '^\\d{4}-\\d{2}-\\d{2}$') >= 2);
check('admin edit offers publication date and geographic scope', substr_count($admSrcU, 'name="source_publication_date"') === 3 && substr_count($admSrcU, 'name="geographic_scope"') === 3);
check('missing provenance is stated honestly, never fabricated', strpos($admSrcU, 'publication date not recorded') !== false);
check('knowledge console links the ingestion governance document', strpos($admSrcU, 'docs/ai_knowledge_ingestion_governance.md') !== false && strpos($admSrcU, 'no automatic scraping') !== false);
$govSrcU = file_get_contents($appRoot . '/docs/ai_knowledge_ingestion_governance.md');
foreach (['KALRO', 'FAO', 'KMD', 'CABI', 'WorldVeg'] as $govSource) {
    check('governance doc covers ' . $govSource, strpos($govSrcU, $govSource) !== false);
}
check('governance doc forbids auto-scraping and demands fetched-and-reviewed', strpos($govSrcU, 'fetched-and-reviewed by a person first') !== false && strpos($govSrcU, 'never requests their sites programmatically') !== false);
check('governance doc keeps unknown metadata empty, not invented', strpos($govSrcU, 'never guess or fabricate metadata') !== false);
check('governance doc states the ai_generated never-verified rule', strpos($govSrcU, 'never relabelled') !== false);

check('calendar query builder carries the review parameters', strpos($calSrcU, "'review', 'review_cancel'") !== false);
check('blueprint draft redirects to the review panel', strpos($calSrcU, "vayuma_cal_query(['review' =>") !== false);
$advSrcU = file_get_contents($appRoot . '/lib/ai_advisor.php');
check('RAG payload carries provenance only when the source states it', strpos($advSrcU, "' — published ' .") !== false && strpos($advSrcU, "' — applicability: ' .") !== false && strpos($advSrcU, '!empty($record[') !== false);


echo "\n== Part V: Phase 7 Stage E — marketplace demand signals + admin operational intelligence (7.5) ==\n";
$signalsSrcV = file_get_contents($appRoot . '/lib/ai/marketplace_signals.php');
check('demand signals are deterministic-only (no provider, no network)', strpos($signalsSrcV, 'Marketplace demand signals') !== false && strpos($signalsSrcV, 'vayuma_ai_complete') === false && strpos($signalsSrcV, 'curl_init') === false);
check('paused-listing rule fires only on real pending requests', strpos($signalsSrcV, 'pending_requests > 0') !== false && strpos($signalsSrcV, "pl.status = 'paused'") !== false);
check('crop-demand rule has an honest threshold and requires no active listing', strpos($signalsSrcV, 'VAYUMA_AI_SIGNAL_MIN_CROP_DEMAND = 3') !== false && strpos($signalsSrcV, 'already serving that demand') !== false);
check('signals read only the member\'s own rows', strpos($signalsSrcV, 'farmer_id = ?') !== false && strpos($signalsSrcV, 'f.user_id = ?') !== false);
check('signals never enumerate other members', strpos($signalsSrcV, 'FROM users') === false);
check('signals are dedupe-keyed per calendar month', strpos($signalsSrcV, 'crop_demand_') !== false && strpos($signalsSrcV, "date('Y-m')") !== false);
check('signal rows expire instead of lingering in the drawer', strpos($signalsSrcV, 'vayuma_signal_expiry') !== false && strpos($signalsSrcV, 'vayuma_ai_recommendation_upsert') !== false);
check('signals use the existing recommendation types (one system)', strpos($signalsSrcV, "'marketplace_opportunity'") !== false && strpos($signalsSrcV, "'operational_reminder'") !== false);
check('signals never push notifications directly (drawer is the surface)', strpos($signalsSrcV, 'vayuma_notification_push') === false);
check('a missing table degrades to a logged note, never a broken dashboard', strpos($signalsSrcV, 'catch (Throwable $e)') !== false && strpos($signalsSrcV, 'error_log') !== false);
check('signal flood is capped per sync run', strpos($signalsSrcV, 'never flood the drawer') !== false);
$dashSrcV = file_get_contents($appRoot . '/farmer_dashboard.php');
check('farmer dashboard computes marketplace signals next to the evaluator sync', strpos($dashSrcV, 'lib/ai/marketplace_signals.php') !== false && strpos($dashSrcV, 'vayuma_ai_marketplace_signals($conn, $userId)') !== false);
$langSrcV = file_get_contents($appRoot . '/includes/language.php');
check('signal strings exist in both languages', substr_count($langSrcV, "'signal_demand_title'") === 2 && substr_count($langSrcV, "'signal_paused_body'") === 2);
check('signal wording states counts come from real orders', strpos($langSrcV, 'real orders on the marketplace') !== false);
$evalSrcV = file_get_contents($appRoot . '/lib/ai/evaluators.php');
check('recommendation upsert supports expiry without breaking existing callers', strpos($evalSrcV, '?string $expiresAt = null') !== false && strpos($evalSrcV, 'priority, expires_at)') !== false);

$drawerSrcV = file_get_contents($appRoot . '/includes/recommendations_drawer.php');
check('drawer excludes expired and snoozed recommendations', substr_count($drawerSrcV, 'expires_at IS NULL OR expires_at > NOW()') >= 2 && substr_count($drawerSrcV, 'snoozed_until IS NULL OR snoozed_until <= NOW()') >= 2);
check('drawer surfaces urgent and high priorities first', substr_count($drawerSrcV, 'FIELD(priority,"urgent","high","normal","low")') >= 1);
check('drawer falls back to the plain query pre-migration', strpos($drawerSrcV, 'ORDER BY created_at DESC LIMIT 10') !== false);
$calSrcV = file_get_contents($appRoot . '/calendar.php');
check('calendar recommendations mirror the drawer filter and ordering', substr_count($calSrcV, 'expires_at IS NULL OR expires_at > NOW()') >= 1 && substr_count($calSrcV, 'FIELD(priority,"urgent","high","normal","low")') >= 1 && strpos($calSrcV, 'ORDER BY created_at DESC LIMIT 12') !== false);

$drawerSrcV2 = file_get_contents($appRoot . '/includes/recommendations_drawer.php');
$calSrcV2 = file_get_contents($appRoot . '/calendar.php');
check('recommendation queries fall back safely when mysqli throws (PHP 8.1+ default)', substr_count($drawerSrcV2, 'catch (Throwable $recsPrepareError)') >= 4 && substr_count($calSrcV2, 'catch (Throwable $recsPrepareError)') >= 2);
$admSrcV = file_get_contents($appRoot . '/admin_ai_dashboard.php');
check('admin dashboard gains the aggregate operational intelligence section', strpos($admSrcV, 'Operational intelligence') !== false && strpos($admSrcV, 'aggregate only') !== false);
check('trend deltas render only when the previous period has enough rows', strpos($admSrcV, 'int $minPrevious = 5') !== false && strpos($admSrcV, 'not enough data yet for a trend') !== false);
check('trend windows are real 7-day vs previous-7-day queries', substr_count($admSrcV, 'INTERVAL 7 DAY') >= 4 && substr_count($admSrcV, 'INTERVAL 14 DAY') >= 2);
check('subscription exceptions are aggregate counts', strpos($admSrcV, "'trialing'") !== false && strpos($admSrcV, "'suspended'") !== false && strpos($admSrcV, 'user_subscriptions GROUP BY status') !== false);
check('funnel view is aggregate and honestly handles the optional migration', strpos($admSrcV, 'vayuma_funnel_counts') !== false && strpos($admSrcV, 'Funnel measurement is not applied yet') !== false && strpos($admSrcV, 'no user identifiers') !== false);


echo "\n== Part W: Phase 7 Stage F — hardening: security sweep, offline honesty, cost caps (7.6) ==\n";
/* --- PWA offline honesty --- */
$swSrcW = file_get_contents($appRoot . '/sw.js');
check('service worker keeps AI and authenticated surfaces off every cache', strpos($swSrcW, 'ai_[a-z_]+\.php|admin_ai_[a-z_]+\.php|notifications\.php') !== false);
check('service worker never intercepts non-GET requests', strpos($swSrcW, "request.method !== 'GET'") !== false);
check('service worker public allow-list contains no server pages', strpos($swSrcW, ".php',") === false);
check('offline document is the only navigation fallback', strpos($swSrcW, "'navigate'") !== false && strpos($swSrcW, 'match(OFFLINE)') !== false);
$chatJsW = file_get_contents($appRoot . '/frontend/js/ai-chat.js');
check('chat refuses to fake answers while offline and keeps the question', strpos($chatJsW, '!navigator.onLine') !== false && substr_count($chatJsW, "offline: '") === 2 && strpos($chatJsW, 'Your question and photos are kept') !== false);
check('chat failure path stays honest when the offline probe is wrong', strpos($chatJsW, 'err && err.userMessage ? err.userMessage : t().error') !== false);

/* --- security sweep --- */
$prefsSrcW = file_get_contents($appRoot . '/auth/save_notification_prefs.php');
check('notification preferences endpoint gates session and CSRF', strpos($prefsSrcW, 'vayuma_csrf_valid') !== false && strpos($prefsSrcW, "logged_in") !== false);
$admSrcW = file_get_contents($appRoot . '/admin_ai_dashboard.php');
check('admin AI dashboard enforces the admin RBAC gate', strpos($admSrcW, 'is_vayuma_admin') !== false);
$chatApiW = file_get_contents($appRoot . '/ai_chat_api.php');
$recApiW = file_get_contents($appRoot . '/ai_recommendation_api.php');
check('both AI APIs require a signed-in session and CSRF', (strpos($chatApiW, 'logged_in') !== false && stripos($chatApiW, 'csrf') !== false) && (strpos($recApiW, 'logged_in') !== false && stripos($recApiW, 'csrf') !== false));
$evalW = file_get_contents($appRoot . '/lib/ai/evaluators.php');
$signalsW = file_get_contents($appRoot . '/lib/ai/marketplace_signals.php');
$vayumaWriteTargets = [];
foreach ([$evalW, $signalsW] as $vayumaAiSrc) {
    preg_match_all('/INSERT(?:\\s+IGNORE)?\\s+INTO ([a-z_]+)/', $vayumaAiSrc, $vayumaIns);
    preg_match_all('/UPDATE ([a-z_]+)/', $vayumaAiSrc, $vayumaUpd);
    foreach (array_merge($vayumaIns[1] ?? [], $vayumaUpd[1] ?? []) as $vayumaTarget) $vayumaWriteTargets[] = $vayumaTarget;
}
$vayumaWriteTargets = array_values(array_unique($vayumaWriteTargets));
sort($vayumaWriteTargets);
check('AI intelligence writes only recommendations and its own event queue', $vayumaWriteTargets === ['ai_platform_events', 'farm_recommendations']);
check('recommendation storage is among the AI write targets (audit ran)', in_array('farm_recommendations', $vayumaWriteTargets, true));
check('core farmer flows never call the model or open model connections', strpos(file_get_contents($appRoot . '/farmer_dashboard.php'), 'vayuma_ai_complete') === false && strpos(file_get_contents($appRoot . '/calendar.php'), 'vayuma_ai_complete') === false && strpos(file_get_contents($appRoot . '/farmer_dashboard.php'), 'curl_init') === false);
check('provider outage answers honestly (chat 503, advisor graceful)', strpos($chatApiW, 'temporarily unavailable') !== false && strpos($chatApiW, '503') !== false && strpos($recApiW . file_get_contents($appRoot . '/lib/ai_advisor.php'), 'could not answer just now') !== false);
preg_match('/INSERT INTO ai_request_log\s*\(([^)]+)\)/', file_get_contents($appRoot . '/lib/ai/provider.php'), $vayumaLogCols);
check('request log stores metadata only — no prompt or answer bodies', !empty($vayumaLogCols[1]) && !preg_match('/\b(messages|content|question|answer|body)\b/', $vayumaLogCols[1]));
check('context engine only ever receives the session member id (regression)', strpos($chatApiW, 'vayuma_ai_context_for($conn, (int)$_SESSION[\'user_id\']') !== false);

/* --- cost caps review --- */
$advisorLibW = file_get_contents($appRoot . '/includes/nvidia_advisor.php');
check('daily external-call quota is enforced atomically with a hard cap', strpos($advisorLibW, 'request_count<10000') !== false);
$providerSrcW = file_get_contents($appRoot . '/lib/ai/provider.php');
check('circuit breaker and retry ceilings are explicit', strpos($providerSrcW, 'VAYUMA_AI_CIRCUIT_THRESHOLD = 5') !== false && strpos($providerSrcW, 'VAYUMA_AI_CIRCUIT_WINDOW_SECONDS = 120') !== false && strpos($providerSrcW, 'VAYUMA_AI_MAX_RETRIES = 1') !== false);
$configW = file_get_contents($appRoot . '/config/ai.php');
check('per-task config with a bounded default timeout', strpos($configW, "'timeout' => 30") !== false && strpos($configW, "'tasks'") !== false);
check('fallback provider stays disabled until a key exists', strpos($configW, "'fallback'") !== false && strpos($configW, 'VAYUMA_AI_FALLBACK_KEY') !== false);
check('drawer asks are throttled and quota-reserved', strpos($recApiW, 'farm_ai_requests') !== false && strpos($recApiW, '>= 10') !== false && strpos(file_get_contents($appRoot . '/lib/ai_advisor.php'), 'vayuma_reserve_ai_request') !== false && strpos($chatApiW, 'vayuma_reserve_ai_request') !== false);
$finalRecW = file_get_contents($appRoot . '/docs/phase7_final_record.md');
check('final Phase 7 record documents migrations, env keys and cost controls', strpos($finalRecW, 'ai_intelligence_core.sql') !== false && strpos($finalRecW, 'VAYUMA_AI_EXTERNAL_ENABLED') !== false && strpos($finalRecW, 'NVIDIA_API_KEY') !== false && strpos($finalRecW, 'cost') !== false);


echo "\n== Part X: Phase 7 UX tranche — chatbot rework, UI elevation, objectives, marketplace console ==\n";
/* --- chatbot: voice removed, upload + vision in --- */
$chatJsX = file_get_contents($appRoot . '/frontend/js/ai-chat.js');
check('voice input is fully removed from the chatbot', strpos($chatJsX, 'SpeechRecognition') === false && strpos($chatJsX, 'vai-voice') === false && strpos($chatJsX, 'voiceError') === false);
check('chat has no emoji icons — SVG only', strpos($chatJsX, '👍') === false && strpos($chatJsX, '👎') === false && strpos($chatJsX, '🎙') === false && strpos($chatJsX, '✨') === false && strpos($chatJsX, '➜') === false && strpos($chatJsX, '<svg') !== false);
check('chatbot supports attaching crop photos', strpos($chatJsX, 'ai_chat_upload.php') !== false && strpos($chatJsX, "'vy-att-thumb") !== false && strpos($chatJsX, 'data.attachments = attachments.map(a => ({ id: a.id, name: a.name }))') !== false);
check('photos: up to 3 per turn, compressed on-device to 1280px JPEG 0.82, 4 MB cap', strpos($chatJsX, 'const MAX_IMAGES = 3;') !== false && strpos($chatJsX, 'const MAX_EDGE_PX = 1280;') !== false && strpos($chatJsX, 'const JPEG_QUALITY = 0.82;') !== false && strpos($chatJsX, 'const MAX_IMAGE_BYTES = 4 * 1024 * 1024;') !== false && strpos(file_get_contents($appRoot . '/lib/ai/attachments.php'), 'const VAYUMA_AI_MAX_ATTACHMENTS = 3;') !== false && strpos(file_get_contents($appRoot . '/lib/ai/attachments.php'), 'const VAYUMA_AI_MAX_IMAGE_BYTES = 4 * 1024 * 1024;') !== false);
check('photo-only questions use the default crop-inspection prompt', strpos(file_get_contents($appRoot . '/lib/ai/attachments.php'), 'Inspect this crop/farm image, identify any pests, diseases, or nutrient deficiencies, and provide practical treatment steps for a Kenyan farmer.') !== false && strpos(file_get_contents($appRoot . '/ai_chat_api.php'), '$hasPhoto ? VAYUMA_AI_DEFAULT_PHOTO_PROMPT') !== false);
check('photos reach the chat model directly as multimodal image_url parts', strpos(file_get_contents($appRoot . '/ai_chat_api.php'), "\$parts[] = ['type' => 'image_url', 'image_url' => ['url' => \$img['url']]];") !== false);
check('chat page is keyboard-safe (viewport-fit=cover, visualViewport sync)', strpos(file_get_contents($appRoot . '/ai_advisor.php'), 'width=device-width, initial-scale=1, maximum-scale=1, viewport-fit=cover') !== false && strpos($chatJsX, "'--vy-vv-height'") !== false && strpos($chatJsX, 'window.visualViewport') !== false);
check('no speech, microphone or TTS surface in the chat', strpos($chatJsX, 'speechSynthesis') === false && strpos($chatJsX, 'getUserMedia') === false && strpos($chatJsX, 'SpeechSynthesisUtterance') === false && !preg_match('/\\.(vy|vai)-[a-z-]*(voice|mic|tts|speak)/i', file_get_contents($appRoot . '/frontend/css/ai-chat.css') . $chatJsX));
check('upload errors and vision fallback are honest and localised (EN/SW)', substr_count($chatJsX, "uploadError: '") === 2 && substr_count($chatJsX, "visionUnavailable: '") === 2);
$chatApiX = file_get_contents($appRoot . '/ai_chat_api.php');
check('chat API verifies attachment ownership and single use', strpos($chatApiX, 'attachment_id = ? AND user_id = ? AND used_at IS NULL') !== false && strpos($chatApiX, 'used_at = NOW()') !== false);
check('vision runs through the provider abstraction with its own model', strpos($chatApiX, "vayuma_ai_complete(" . '$conn, ' . "'vision_interpret'") !== false && strpos($chatApiX, 'vision model observation (an estimate, not a diagnosis)') !== false);
check('vision quota is reserved separately (cost control)', strpos($chatApiX, "if (!vayuma_reserve_ai_request(\$conn, \$chatUserId)) { \$vayumaVisionStatus = 'unavailable_quota'") !== false);
check('vision status is disclosed to the member', strpos($chatApiX, "'vision_status'=>\$vayumaVisionStatus") !== false);
$uploadSrcX = file_get_contents($appRoot . '/ai_chat_upload.php');
$attachLibX = file_get_contents($appRoot . '/lib/ai/attachments.php');
check('upload endpoint is session+CSRF gated with content-validated files', strpos($uploadSrcX, 'vayuma_csrf_token') !== false && strpos($attachLibX, 'FILEINFO_MIME_TYPE') !== false && strpos($attachLibX, 'VAYUMA_AI_MAX_UPLOAD_BYTES = 8 * 1024 * 1024') !== false && strpos($attachLibX, 'imagecreatefromstring') !== false);
check('untracked uploads are never kept', strpos($uploadSrcX, 'unlink($target)') !== false);
check('uploads migration is additive and tracks single use', strpos(file_get_contents($appRoot . '/database/migrations/ai_chat_uploads.sql'), 'CREATE TABLE IF NOT EXISTS ai_chat_uploads') !== false && strpos(file_get_contents($appRoot . '/database/migrations/ai_chat_uploads.sql'), 'used_at') !== false);
$provSrcX = file_get_contents($appRoot . '/lib/ai/provider.php');
check('provider accepts structured vision content and rejects arbitrary URLs', strpos($provSrcX, "'vision_interpret'") !== false && strpos($provSrcX, 'data:image/(jpeg|png|webp);base64,') !== false);
$cfgSrcX = file_get_contents($appRoot . '/config/ai.php');
check('vision model is explicit-only (never falls back to the text chat model)', strpos($cfgSrcX, 'NVIDIA_VISION_MODEL') !== false && strpos($provSrcX, 'requires an EXPLICIT model') !== false);
check('install doc lists the uploads migration', strpos(file_get_contents($appRoot . '/VAYUMA_MASTER_INSTALL.md'), 'ai_chat_uploads.sql') !== false);

/* --- UI elevation --- */
check('elevation stylesheet exists with the brand palette', file_exists($appRoot . '/frontend/css/elevate.css') && strpos(file_get_contents($appRoot . '/frontend/css/elevate.css'), '#087D42') !== false && strpos(file_get_contents($appRoot . '/frontend/css/elevate.css'), '#E2B93B') !== false);
$uiSrcX = file_get_contents($appRoot . '/includes/ui_simple.php');
check('ui_simple loads the elevation layer platform-wide', strpos($uiSrcX, 'frontend/css/elevate.css') !== false);
$dashSrcX = file_get_contents($appRoot . '/farmer_dashboard.php');
check('farmer dashboard carries the elevation layer', strpos($dashSrcX, 'frontend/css/elevate.css') !== false);
$loginSrcX = file_get_contents($appRoot . '/login.php');
check('sign-in page carries the elevation layer', strpos($loginSrcX, 'frontend/css/elevate.css') !== false);
$swSrcX = file_get_contents($appRoot . '/sw.js');
check('service worker bumped and serves the new stylesheet', strpos($swSrcX, 'vayuma-public-v35') !== false && strpos($swSrcX, "['frontend/css/elevate.css', 'text/css']") !== false);

/* --- objectives --- */
check('objectives migration is farmer-owned and self-reported', strpos(file_get_contents($appRoot . '/database/migrations/farm_objectives.sql'), "status ENUM('open','achieved','closed')") !== false && strpos(file_get_contents($appRoot . '/database/migrations/farm_objectives.sql'), 'progress') !== false);
$objLibX = file_get_contents($appRoot . '/lib/farm_objectives.php');
check('objective queries are always user-scoped', strpos($objLibX, 'user_id = ?') !== false && strpos($objLibX, 'AND user_id = ?') !== false);
check('objectives render honestly when the migration is missing', strpos($objLibX, 'not applied yet on this server') !== false);
$objEndX = file_get_contents($appRoot . '/auth/save_objective.php');
check('objective endpoint gates session and CSRF with validated return path', strpos($objEndX, 'vayuma_csrf_valid') !== false && strpos($objEndX, "preg_match('/^[a-zA-Z0-9._-]+\\.php$/") !== false);
check('dashboard renders the objectives tracker', strpos($dashSrcX, 'vayuma_objectives_render($conn, $userId, $farms)') !== false && strpos($dashSrcX, 'Season objectives') !== false);

/* --- marketplace console --- */
check('bulletins migration stores availability without contact details', file_exists($appRoot . '/database/migrations/marketplace_bulletins.sql') && strpos(file_get_contents($appRoot . '/database/migrations/marketplace_bulletins.sql'), 'CREATE TABLE IF NOT EXISTS marketplace_bulletins') !== false);
$adminMktX = file_get_contents($appRoot . '/admin_marketplace.php');
check('marketplace console enforces admin RBAC', strpos($adminMktX, 'is_vayuma_admin') !== false);
check('publishing a bulletin alerts farmers through the one writer', strpos($adminMktX, 'vayuma_notification_push') !== false && strpos($adminMktX, "'bulletin:' . $bulletinId") !== false);
check('broadcast is honest about counts and capped', strpos($adminMktX, 'farmer notification(s) queued') !== false && strpos($adminMktX, 'LIMIT 500') !== false);
$mktSrcX = file_get_contents($appRoot . '/market_connect.php');
check('marketplace shows team bulletins with an honest empty state', strpos($mktSrcX, 'marketplace_bulletins WHERE is_active = 1') !== false && strpos($mktSrcX, 'No market bulletins right now') !== false);
check('bulletin notification type is allow-listed', strpos(file_get_contents($appRoot . '/lib/farm_notifications.php'), "'marketplace_bulletin'") !== false);
check('bulletins never store or show member contact details', strpos($adminMktX, 'phone') === false && strpos($adminMktX, 'email') === false && strpos($mktSrcX, 'contact details are never shared') !== false);
$installSrcX = file_get_contents($appRoot . '/VAYUMA_MASTER_INSTALL.md');
check('install doc lists the objectives and bulletins migrations', strpos($installSrcX, 'farm_objectives.sql') !== false && strpos($installSrcX, 'marketplace_bulletins.sql') !== false);


echo "\n== Part Y: Phase 7 UX tranche 2 — PWA research fixes, weather v2, stacked plan, billing history, moderation, farm-scoped objectives ==\n";
/* --- PWA research-driven fixes --- */
$swSrcY = file_get_contents($appRoot . '/sw.js');
check('service worker activates updates immediately (skipWaiting)', strpos($swSrcY, 'self.skipWaiting()') !== false && strpos($swSrcY, 'vayuma-public-v35') !== false);
$pwaJsY = file_get_contents($appRoot . '/frontend/js/pwa.js');
check('honest connectivity indicator exists and never claims background sync', strpos($pwaJsY, 'va-offline-banner') !== false && strpos($pwaJsY, "addEventListener('offline'") !== false && strpos($pwaJsY, 'pages will not load until the connection returns') !== false && strpos($pwaJsY, 'Hauna mtandao') !== false);
check('offline banner is bilingual', strpos($pwaJsY, 'Hauna mtandao') !== false);
check('elevation layer carries the offline banner and weather styles', strpos(file_get_contents($appRoot . '/frontend/css/elevate.css'), '.va-offline-banner') !== false && strpos(file_get_contents($appRoot . '/frontend/css/elevate.css'), '.mw-days') !== false);

/* --- weather on the farmer dashboard: ONE Weather & Spray Advisory block --- */
$dashSrcY = file_get_contents($appRoot . '/farmer_dashboard.php');
$hubSrcY = file_get_contents($appRoot . '/lib/today_hub.php');
check('the dashboard has no second weather card (one Weather & Spray Advisory block)', strpos($dashSrcY, 'm-weather--v2') === false && strpos($dashSrcY, 'Weather for planning') === false && strpos($dashSrcY, 'vayuma_aic_render(') === false && strpos($dashSrcY, 'vayuma_td_render_hub(') !== false);
check('weather honesty markers live in the single block (approximate place, source line, fallback label)', strpos($hubSrcY, 'td_wx_approx') !== false && strpos($hubSrcY, 'vayuma_td_source_line') !== false && strpos($hubSrcY, 'data-td-fallback') !== false);
check('weather keeps real values only (no invented numbers)', strpos($hubSrcY, "vayuma_aip_num(") !== false && strpos($dashSrcY, 'round($wDay[') === false);

/* --- Today & Next 7 Days timeline --- */
$fdLibY = file_get_contents($appRoot . '/lib/farmer_dashboard.php');
check('dashboard merges the checklist and the next 7 days from real calendar rows', strpos($dashSrcY, 'vayuma_fd_timeline([') !== false && strpos($dashSrcY, 'vayuma_fd_render_timeline($fdTl,') !== false && strpos($dashSrcY, 'array_merge($priorities[\'overdue\'], $priorities[\'due_today\'], $priorities[\'upcoming\'])') !== false);
check('timeline rows carry real date, category, farm and status', strpos($dashSrcY, 'vayuma_activity_category_label') !== false && strpos($fdLibY, "\$row['farm_name']") !== false && strpos($fdLibY, 'effective_status') !== false);
check('timeline empty state is honest and points to planning', strpos($fdLibY, "'fd_tl_empty'") !== false && strpos($fdLibY, "'fd_tl_plan'") !== false && strpos(file_get_contents($appRoot . '/includes/lang_dashboard.php'), 'No scheduled activities in the next 7 days.') !== false);

/* --- billing history --- */
$subSrcY = file_get_contents($appRoot . '/subscription.php');
check('billing history renders as a proper table with references', strpos($subSrcY, 'Billing history') !== false && strpos($subSrcY, 'mpesa_receipt_number') !== false && strpos($subSrcY, 'transaction_reference') !== false);
check('billing history stays confirmed-payments-only with receipts', strpos($subSrcY, "status='paid'") !== false && strpos($subSrcY, 'subscription_receipt.php?payment_id=') !== false);
check('billing empty state sets the expectation honestly', strpos($subSrcY, 'After your first payment, every receipt is listed here') !== false);

/* --- marketplace moderation --- */
$adminMktY = file_get_contents($appRoot . '/admin_marketplace.php');
check('staff can pause an available listing (moderation)', strpos($adminMktY, "'listing_pause'") !== false && strpos($adminMktY, "SET status = 'paused' WHERE id = ? AND status = 'available'") !== false);
check('release respects the stock constraint the farmer flow enforces', strpos($adminMktY, "AND status = 'paused' AND quantity > 0") !== false);
check('moderation copy keeps the farmer in control of content', strpos($adminMktY, 'The farmer keeps full control of their listing content') !== false);

/* --- farm-scoped objectives --- */
$objSrcY = file_get_contents($appRoot . '/lib/farm_objectives.php');
check('objectives accept and show farm scope', strpos($objSrcY, 'array $farms = []') !== false && strpos($objSrcY, "'Farm: '") !== false);
check('objective form offers farms beyond a single-farm account', strpos($objSrcY, 'count($farmNames) > 1') !== false && strpos($objSrcY, 'Whole farm operation') !== false);
$objEndY = file_get_contents($appRoot . '/auth/save_objective.php');
check('objective farm assignment verifies ownership', strpos($objEndY, 'SELECT id FROM farms WHERE id = ? AND user_id = ?') !== false);


echo "\n== Part Z: Phase 7 UX tranche 3 — opt-in location weather, role heroes, wizard polish ==\n";
$hereZ = file_get_contents($appRoot . '/weather_here.php');
check('location weather endpoint is session and CSRF gated, POST-only', strpos($hereZ, 'logged_in') !== false && strpos($hereZ, 'hash_equals') !== false && strpos($hereZ, "REQUEST_METHOD'] !== 'POST'") !== false);
check('coordinates are validated and rounded before use', strpos($hereZ, 'round((float)$latRaw, 4)') !== false && strpos($hereZ, '-90 || $lat > 90') !== false && strpos($hereZ, '-180 || $lon > 180') !== false);
check('exact coordinates mark the forecast as not approximate', strpos($hereZ, "'Your current location', false") !== false);
check('weather is session-held for 12 hours, never written to the profile', strpos($hereZ, "'saved_at' => time()") !== false && strpos($hereZ, 'UPDATE users') === false && strpos($hereZ, 'farmer_profiles') === false);
check('endpoint fails honestly when the provider is unavailable', strpos($hereZ, 'Weather is temporarily unavailable for your location') !== false);

$dashZ = file_get_contents($appRoot . '/farmer_dashboard.php');
check('the dashboard never asks for GPS itself (the Weather block owns "use my location")', strpos($dashZ, 'navigator.geolocation') === false && strpos($dashZ, 'weather_here.php') === false);
check('device location stays opt-in inside the Weather & Spray Advisory block', strpos(file_get_contents($appRoot . '/assets/js/today-hub.js'), 'function useMyLocation(') !== false);

$cssZ = file_get_contents($appRoot . '/frontend/css/elevate.css');
check('role dashboard headings become branded heroes', strpos($cssZ, '.va-container > h1.va-section--title') !== false && strpos($cssZ, 'h1.va-section--title::after') !== false);
check('signup wizard receives the brand treatment', strpos($cssZ, '.fs-step-dot') !== false && strpos($cssZ, '.fs-steps li.is-current') !== false);
$farmSetupZ = file_get_contents($appRoot . '/farm_setup.php');
check('farm setup wizard loads the elevation layer', strpos($farmSetupZ, 'frontend/css/elevate.css?v=3') !== false);
foreach (['farmer_dashboard.php', 'login.php', 'calendar.php', 'notifications.php', 'includes/ui_simple.php'] as $elevPage) {
    check('elevation layer at v3: ' . $elevPage, strpos(file_get_contents($appRoot . '/' . $elevPage), 'frontend/css/elevate.css?v=3') !== false);
}
check('AI chat page uses the dark chat stylesheet only (no light elevation layer)', strpos(file_get_contents($appRoot . '/ai_advisor.php'), 'frontend/css/elevate.css') === false && strpos(file_get_contents($appRoot . '/ai_advisor.php'), 'frontend/css/ai-chat.css?v=') !== false);


echo "\n== Part AB: Phase 7 UX tranche 4 — role intelligence cards, billing glance, offline-draft decision ==\n";
$pulseLib = file_get_contents($appRoot . '/lib/role_intelligence.php');
check('market pulse is deterministic-only over real orders', strpos($pulseLib, 'vayuma_ai_complete') === false && strpos($pulseLib, 'curl_init') === false && strpos($pulseLib, 'INTERVAL 30 DAY') !== false);
check('pulse threshold is honest (no noise below real demand)', strpos($pulseLib, 'VAYUMA_MARKET_PULSE_MIN_DEMAND = 2') !== false);
check('personal rows stay user-scoped while pulse stays aggregate', strpos($pulseLib, 'WHERE buyer_id = ?') !== false && strpos($pulseLib, 'WHERE user_id = ?') !== false);
check('pulse prose states counts come from real orders', strpos($pulseLib, 'never estimated') !== false);
check('sparse market renders an honest wait state', strpos($pulseLib, 'Not enough marketplace activity yet') !== false);
check('role card degrades to empty on any fault', strpos($pulseLib, "return '';") !== false);
$buyerZ4 = file_get_contents($appRoot . '/buyer_dashboard.php');
check('buyer dashboard carries the market pulse card', strpos($buyerZ4, 'lib/role_intelligence.php') !== false && strpos($buyerZ4, 'vayuma_market_pulse_render($conn, (int)$user_id)') !== false);
$consumerZ4 = file_get_contents($appRoot . '/consumer_dashboard.php');
check('consumer dashboard carries the market pulse card', strpos($consumerZ4, 'vayuma_market_pulse_render($conn, (int)$user_id)') !== false);
$coreZ4 = file_get_contents($appRoot . '/stakeholder_dashboard_core.php');
check('stakeholder dashboards (5+ roles) get the pulse through the shared core', strpos($coreZ4, 'lib/role_intelligence.php') !== false && strpos($coreZ4, "['buyer','retailer','agribusiness','input_supplier','manufacturer','warehouse_provider','consumer']") !== false);

$subZ4 = file_get_contents($appRoot . '/subscription.php');
check('billing page gains the at-a-glance band', strpos($subZ4, 'Your billing at a glance') !== false && strpos($subZ4, 'Per month — your category plan price') !== false);
check('glance band shows real subscription dates with honest dashes', strpos($subZ4, 'Paid access until') !== false && strpos($subZ4, 'a dash means that state does not apply to you') !== false);
check('glance band degrades honestly when the plan is unavailable', strpos($subZ4, 'Plan details are temporarily unavailable') !== false);

$chatZ4 = file_get_contents($appRoot . '/frontend/js/ai-chat.js');
check('composer drafts persist on this device only', strpos($chatZ4, 'vayuma-ai-composer-draft') !== false && strpos($chatZ4, 'localStorage.getItem(draftKey)') !== false && strpos($chatZ4, 'Never auto-submitted') !== false);
check('drafts clear on send and on chat clear', strpos($chatZ4, 'function clearDraft() { try { localStorage.removeItem(draftKey)') !== false && substr_count($chatZ4, 'clearDraft();') >= 2);
check('no server sync of drafts exists', strpos($chatZ4, "body:JSON.stringify({draft") === false && strpos($chatZ4, 'draftKey') !== false);
$recZ4 = file_get_contents($appRoot . '/docs/phase7_ux_tranche4_record.md');
check('offline-draft decision and push deferral are recorded with reasons', strpos($recZ4, 'server-authoritative') !== false && strpos($recZ4, 'push notifications') !== false && strpos($recZ4, 'VAPID') !== false);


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
