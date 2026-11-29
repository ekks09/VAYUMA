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
