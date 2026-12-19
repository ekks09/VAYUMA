<?php
/**
 * VAYUMA — Shared dashboard for the stakeholder roles without a dedicated page
 * (input supplier, manufacturer, warehouse, retailer, agribusiness, veterinary,
 * insurance, government, NGO and agricultural service provider). Each thin
 * <role>_dashboard.php sets $expected_role and requires this file.
 *
 * Layout matches the farmer workspace (includes/role_dashboard.php): header
 * with bell and quick links, plan banner, next steps, KPI cards, grouped
 * request/offer lists and the workspace cards. Every card degrades on its own,
 * so a missing table never blanks the page.
 */
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/role_routes.php';
require_once __DIR__ . '/includes/workspace_components.php';
require_once __DIR__ . '/includes/role_dashboard.php';

require_once __DIR__.'/subscription_guard.php';
require_once __DIR__.'/stakeholder_role_config.php';
$config=vayuma_role_config($expected_role??''); if(!$config){header('Location: dashboard.php');exit;}
$uid=(int)$_SESSION['user_id']; $profile=[]; $profileUnavailable=false;
try {
 $stmt=$conn->prepare('SELECT * FROM stakeholder_profiles WHERE user_id=? LIMIT 1');
 if(!$stmt) throw new RuntimeException('Profile prepare failed');
 $stmt->bind_param('i',$uid); if(!$stmt->execute() || !($result=$stmt->get_result())) throw new RuntimeException('Profile query failed');
 $profile=$result->fetch_assoc()?:[]; $stmt->close();
} catch(Throwable $e) {
 // Show the rest of the dashboard; only the profile card reports the fault.
 error_log('Stakeholder profile unavailable: '.$e->getMessage()); $profileUnavailable=true; $profile=[];
}
if(!$profileUnavailable && (!$profile || (int)($profile['profile_completed']??0)!==1)){header('Location: '.($expected_role.'_profile.php'));exit;}
$counts=['offers'=>null,'requests'=>null,'directory'=>null];
$queries=[
 'offers'=>["SELECT COUNT(*) c FROM stakeholder_offers WHERE provider_id=?",'i',$uid],
 'requests'=>["SELECT COUNT(*) c FROM stakeholder_offer_requests r INNER JOIN stakeholder_offers o ON o.id=r.offer_id WHERE o.provider_id=? AND r.status='pending'",'i',$uid],
 'directory'=>["SELECT COUNT(*) c FROM stakeholder_profiles WHERE role<>? AND verification_status='verified'",'s',$expected_role],
];
foreach($queries as $key=>[$sql,$type,$value]) {
 try { $stmt=$conn->prepare($sql); if(!$stmt) throw new RuntimeException('Count prepare failed');
  $stmt->bind_param($type,$value); if(!$stmt->execute() || !($result=$stmt->get_result()) || !($row=$result->fetch_assoc()) || !array_key_exists('c',$row)) throw new RuntimeException('Count query failed');
  $counts[$key]=(int)$row['c']; $stmt->close();
 } catch(Throwable $e) { error_log('Stakeholder metric '.$key.' unavailable: '.$e->getMessage()); }
}
function hd($v){return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
$coreDashboard = vayuma_role_route($expected_role, 'dashboard') ?? 'dashboard.php';
$coreProfileHref = $expected_role . '_profile.php?from=' . $expected_role . '_dashboard.php';
$verification = in_array($profile['verification_status'] ?? '', ['verified','rejected'], true) ? $profile['verification_status'] : 'pending';
?>
<!doctype html><html lang="<?= vayuma_html_lang() ?>" data-va-boot="stakeholder"><head><?php require __DIR__ . '/includes/pwa.php'; ?><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content"><title><?=hd($config[0])?> Dashboard | VAYUMA TRIX</title><link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
<link rel="stylesheet" href="frontend/css/components.css">
<link rel="stylesheet" href="frontend/css/components_addition.css?v=20261130-balance">
<link rel="stylesheet" href="frontend/css/layout.css">
<link rel="stylesheet" href="frontend/css/pages.css">
<link rel="stylesheet" href="frontend/css/dashboard-shell.css">
<link rel="stylesheet" href="assets/css/dashboard-layout.css?v=dashboard-ui-6">
<link rel="stylesheet" href="frontend/css/mobile-app.css?v=5"></head><body class="m-has-nav">
<div class="va-dash-layout"><?php
$dashboardLinks = ['Dashboard' => $coreDashboard, 'Marketplace' => 'market_connect.php', 'Exchange' => 'stakeholder_offers.php', 'Requests' => 'stakeholder_requests.php', 'Stakeholder directory' => 'stakeholder_directory.php', 'Edit profile' => $coreProfileHref];
if (in_array($expected_role, ['veterinary_officer', 'extension_officer'], true)) $dashboardLinks['Support requests'] = 'agricultural_support_requests.php?view=received';
require __DIR__ . '/includes/dashboard_generic_sidebar.php'; ?><main class="shell va-generic-main"><header class="top vy-user-menu__stakeholder-header"><button type="button" class="va-mobile-menu-btn" aria-controls="vaDashSidebar" aria-expanded="false" aria-label="Open navigation"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h10"/></svg></button><div class="brand">VAYUMA TRIX<small>AGRITECH INNOVATIONS KENYA</small></div><?php require __DIR__ . '/includes/header_user_menu.php'; ?></header>
<?= vayuma_rd_assets() ?>
<div class="vy-rd" data-rd-role="<?=hd($expected_role)?>">
<?= vayuma_rd_header([
    'kicker' => vayuma_rd_t('k_generic', $config[0]),
    'title' => vayuma_greeting() . ', ' . (string)($_SESSION['full_name'] ?? ($profile['organization_name'] ?? '')),
    'sub' => $config[2] . ' ' . vayuma_rd_t('sub_generic'),
    'unread' => vayuma_rd_unread($conn, $uid),
    'quick' => vayuma_rd_quick($expected_role),
]) ?>
<?php require_once __DIR__ . "/includes/subscription_banner.php"; echo render_subscription_banner($conn, (int)$_SESSION["user_id"]); ?>
<?php require_once __DIR__ . '/includes/components/ui_kit.php';
// Next step from the counts above (no extra queries; lib/next_steps.php).
require_once __DIR__ . '/lib/next_steps.php';
echo vayuma_ns_render(vayuma_ns_from_signals($conn, $expected_role, ['offer_requests' => $counts['requests'], 'offers' => $counts['offers']]));
echo vayuma_stat_grid([
    ['label' => 'Your offers (all statuses)', 'value' => $counts['offers'], 'value_aria' => $counts['offers'] === null ? 'Unavailable' : '', 'href' => 'stakeholder_offers.php?view=manage', 'icon' => 'checkmark'],
    ['label' => 'Pending incoming requests', 'value' => $counts['requests'], 'value_aria' => $counts['requests'] === null ? 'Unavailable' : '', 'href' => 'stakeholder_requests.php', 'icon' => 'orders', 'tone' => (int)($counts['requests'] ?? 0) > 0 ? 'warn' : ''],
    ['label' => 'Verified profiles in other roles', 'value' => $counts['directory'], 'value_aria' => $counts['directory'] === null ? 'Unavailable' : '', 'href' => 'stakeholder_directory.php', 'icon' => 'globe'],
], 'Workspace summary');

echo vayuma_rd_role_groups($conn, $uid, $expected_role);

// Profile and verification (one isolated card).
$coreProfileHtml = vayuma_rd_card('rd-profile', vayuma_rd_t('sec_prof_t'), static function () use ($profile, $profileUnavailable, $config, $coreProfileHref, $verification): string {
    if ($profileUnavailable) throw new RuntimeException('profile unavailable');
    ob_start(); ?>
<section class="fw-section vy-rd-section profile" id="rd-profile" aria-labelledby="rd-profile-h"><div class="fw-section--head"><div><h2 id="rd-profile-h"><svg class="va-icon" width="18" height="18" aria-hidden="true"><use href="frontend/images/icons.svg#<?=hd($config[1])?>"/></svg> <?=hd($profile['organization_name'] ?? '')?></h2><p><?=hd($profile['county'] ?? '')?><?=!empty($profile['service_focus'])?' · '.hd($profile['service_focus']):''?></p></div><a class="fw-more" href="<?=hd($coreProfileHref)?>"><?=hd(vayuma_rd_t('edit'))?> <?= vayuma_rd_arrow() ?></a></div>
<span class="vy-status-badge vy-status-badge--<?=hd($verification)?>">Verification: <?=hd(ucfirst($profile['verification_status']??'pending'))?></span>
<?php if(($profile['verification_status']??'pending')!=='verified'): ?><p class="notice">Your profile is currently <strong><?=hd($profile['verification_status']??'pending')?></strong>. Some trust-sensitive features may be restricted until verification.</p><?php endif; ?>
</section>
<?php return (string)ob_get_clean();
});
echo vayuma_rd_group('rd-profile-group', vayuma_rd_t('grp_profile'), $coreProfileHtml);

$workspaceCards = [
    ['icon' => 'checkmark', 'title' => 'VAYUMA Exchange', 'text' => 'Publish an offer or discover services, programmes, storage, inputs and other opportunities.', 'href' => 'stakeholder_offers.php', 'cta' => 'Open Exchange'],
    ['icon' => 'orders', 'title' => 'Requests', 'text' => 'Review incoming requests and track requests you have sent to other ecosystem members.', 'href' => 'stakeholder_requests.php', 'cta' => 'Manage requests'],
    ['icon' => 'globe', 'title' => 'Stakeholder Directory', 'text' => 'Find organisations and service providers by role and county.', 'href' => 'stakeholder_directory.php', 'cta' => 'Browse directory'],
    ['icon' => 'crops', 'title' => 'Produce Marketplace', 'text' => 'Source agricultural produce listed by farmers and eligible marketplace sellers.', 'href' => 'market_connect.php', 'cta' => 'Open marketplace', 'image' => 'assets/images/agro/crop-maize.webp', 'glow' => 'emerald'],
    ['icon' => 'transport', 'title' => 'Accepted buyer orders', 'text' => 'View accepted produce orders placed by your account. Transport coordination and live tracking are not available here.', 'href' => 'deliveries.php', 'cta' => 'View accepted orders'],
];
if (in_array($expected_role, ['manufacturer','retailer','agribusiness','input_supplier'], true)) {
    $workspaceCards[] = ['icon' => 'checkmark', 'title' => 'Marketplace orders', 'text' => 'Review your marketplace orders. Online payments are unavailable.', 'href' => 'my_orders.php', 'cta' => 'View orders'];
}
if ($expected_role === 'government_officer') {
    $workspaceCards[] = ['icon' => 'checkmark', 'title' => 'Government Programmes & Events', 'text' => 'Create official agricultural programmes, publish public notices and manage registrations. Publishing requires verification.', 'href' => 'government_programme_manage.php', 'cta' => 'Manage programmes', 'tone' => 'gold'];
}
if (in_array($expected_role, ['veterinary_officer', 'extension_officer'], true)) {
    $workspaceCards[] = ['icon' => 'help', 'title' => 'Agricultural support requests', 'text' => 'Manage veterinary or extension requests separately from general stakeholder offers.', 'href' => 'agricultural_support_requests.php?view=received', 'cta' => 'Open support inbox'];
}
?>
<div class="vy-dash-group vy-rd-group" id="rd-workspace"><h2 class="vy-dash-group__title"><?=hd(vayuma_rd_t('grp_tools'))?></h2>
<?= vayuma_bento_grid(array_map(static function (array $card, int $i): string { return vayuma_bento_card($card + ['stagger' => $i]); }, $workspaceCards, array_keys($workspaceCards)), 'Your workspace') ?>
<?php $vaQuick = vayuma_role_quick_actions($expected_role ?? ''); if ($vaQuick): ?><?= vayuma_rd_section('rd-tools', vayuma_rd_t('sec_tools_t'), vayuma_rd_t('sec_tools_s'), vayuma_workspace_quick_actions($vaQuick)) ?><?php endif; ?>
</div>
<?php if(in_array($expected_role, ['buyer','retailer','agribusiness','input_supplier','manufacturer','warehouse_provider','consumer'], true)):
    require_once __DIR__.'/lib/role_intelligence.php';
    echo vayuma_rd_group('rd-insights-group', vayuma_rd_t('grp_insights'), vayuma_rd_card('rd-pulse', vayuma_rd_t('sec_ins_t'), static fn(): string => vayuma_market_pulse_render($conn, $uid)));
endif; ?>
</div>
</main></div><?php $activePage = basename($_SERVER['PHP_SELF']); require_once __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<script src="frontend/js/mobile-ui.js?v=2" defer></script>
<script src="frontend/js/vayuma-ui.js?v=2" defer></script><script src="assets/js/vayuma-language.js?v=language-5" defer></script>
</body></html>
