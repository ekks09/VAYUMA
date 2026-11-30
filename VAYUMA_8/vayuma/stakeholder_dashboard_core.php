<?php
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/role_routes.php';
require_once __DIR__ . '/includes/workspace_components.php';

require_once __DIR__.'/subscription_guard.php';
require_once __DIR__.'/stakeholder_role_config.php';
$config=vayuma_role_config($expected_role??''); if(!$config){header('Location: dashboard.php');exit;}
$uid=(int)$_SESSION['user_id']; $profile=[];
try {
 $stmt=$conn->prepare('SELECT * FROM stakeholder_profiles WHERE user_id=? LIMIT 1');
 if(!$stmt) throw new RuntimeException('Profile prepare failed');
 $stmt->bind_param('i',$uid); if(!$stmt->execute() || !($result=$stmt->get_result())) throw new RuntimeException('Profile query failed');
 $profile=$result->fetch_assoc()?:[]; $stmt->close();
} catch(Throwable $e) { error_log('Stakeholder profile unavailable: '.$e->getMessage()); http_response_code(503); exit('Your dashboard is temporarily unavailable. Please try again later.'); }
if(!$profile || (int)($profile['profile_completed']??0)!==1){header('Location: '.($expected_role.'_profile.php'));exit;}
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
?>
<!doctype html><html lang="<?= vayuma_html_lang() ?>" data-va-boot="stakeholder"><head><?php require __DIR__ . '/includes/pwa.php'; ?><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content"><title><?=hd($config[0])?> Dashboard | VAYUMA TRIX</title><link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
<link rel="stylesheet" href="frontend/css/components.css">
<link rel="stylesheet" href="frontend/css/components_addition.css?v=20261130-balance">
<link rel="stylesheet" href="frontend/css/layout.css">
<link rel="stylesheet" href="frontend/css/pages.css">
<link rel="stylesheet" href="frontend/css/dashboard-shell.css">
<style>
</style><link rel="stylesheet" href="assets/css/dashboard-layout.css?v=dashboard-ui-6">
<link rel="stylesheet" href="frontend/css/mobile-app.css?v=3"></head><body class="m-has-nav">
<div class="va-dash-layout"><?php
$dashboardLinks = ['Dashboard' => vayuma_role_route($expected_role, 'dashboard'), 'Marketplace' => 'market_connect.php', 'Exchange' => 'stakeholder_offers.php', 'Requests' => 'stakeholder_requests.php', 'Stakeholder directory' => 'stakeholder_directory.php', 'Edit profile' => $expected_role . '_profile.php?from=' . $expected_role . '_dashboard.php'];
if (in_array($expected_role, ['veterinary_officer', 'extension_officer'], true)) $dashboardLinks['Support requests'] = 'agricultural_support_requests.php?view=received';
require __DIR__ . '/includes/dashboard_generic_sidebar.php'; ?><main class="shell va-generic-main"><header class="top vy-user-menu__stakeholder-header"><button type="button" class="va-mobile-menu-btn" aria-controls="vaDashSidebar" aria-expanded="false" aria-label="Open navigation"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h10"/></svg></button><div class="brand">VAYUMA TRIX<small>AGRITECH INNOVATIONS KENYA</small></div><?php require __DIR__ . '/includes/header_user_menu.php'; ?></header><section class="hero vy-hero"><div class="icon"><svg class="va-icon" width="32" height="32" aria-hidden="true"><use href="frontend/images/icons.svg#<?=hd($config[1])?>"/></svg></div><h1><?=hd($config[0])?> Dashboard</h1><p><?=hd($config[2])?> Your workspace connects you to farmers, buyers, service providers and institutions across the VAYUMA ecosystem.</p></section><?php require_once __DIR__ . "/includes/subscription_banner.php"; echo render_subscription_banner($conn, (int)$_SESSION["user_id"]); ?><?php $vaQuick = vayuma_role_quick_actions($expected_role ?? ''); if ($vaQuick): ?><div class="va-ws-quickwrap"><h2>Quick actions</h2><?= vayuma_workspace_quick_actions($vaQuick) ?></div><?php endif; ?><section class="profile"><div><h2><?=hd($profile['organization_name'])?></h2><div class="muted"><?=hd($profile['county'])?><?=!empty($profile['service_focus'])?' · '.hd($profile['service_focus']):''?></div><span class="vy-status-badge vy-status-badge--<?=hd(in_array($profile['verification_status']??'', ['verified','rejected'], true) ? $profile['verification_status'] : 'pending')?>">Verification: <?=hd(ucfirst($profile['verification_status']??'pending'))?></span></div><a class="va-dash-sidebar--nav-item btn" href="<?=hd($expected_role.'_profile.php?from='.$expected_role.'_dashboard.php')?>">Edit profile</a></section><?php require_once __DIR__ . '/includes/components/ui_kit.php';
echo vayuma_stat_grid([
    ['label' => 'Your offers (all statuses)', 'value' => $counts['offers'], 'value_aria' => $counts['offers'] === null ? 'Unavailable' : '', 'href' => 'stakeholder_offers.php?view=manage', 'icon' => 'checkmark'],
    ['label' => 'Pending incoming requests', 'value' => $counts['requests'], 'value_aria' => $counts['requests'] === null ? 'Unavailable' : '', 'href' => 'stakeholder_requests.php', 'icon' => 'orders', 'tone' => (int)($counts['requests'] ?? 0) > 0 ? 'warn' : ''],
    ['label' => 'Verified profiles in other roles', 'value' => $counts['directory'], 'value_aria' => $counts['directory'] === null ? 'Unavailable' : '', 'href' => 'stakeholder_directory.php', 'icon' => 'globe'],
], 'Workspace summary');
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
?><h2 class="section-title">Your workspace</h2><?= vayuma_bento_grid(array_map(static function (array $card, int $i): string { return vayuma_bento_card($card + ['stagger' => $i]); }, $workspaceCards, array_keys($workspaceCards)), 'Your workspace') ?><section class="grid vy-grid-collapsible"><?php if(in_array($expected_role, ['buyer','retailer','agribusiness','input_supplier','manufacturer','warehouse_provider','consumer'], true)): require_once __DIR__.'/lib/role_intelligence.php'; ?><article class="card" style="grid-column:1/-1;"><h3>Market pulse — real marketplace demand</h3><p>Produce buyers are requesting across VAYUMA right now (orders of the last 30 days, aggregate only, real counts).</p><?php $vayumaPulseRows = vayuma_market_pulse($conn); if ($vayumaPulseRows): ?><ul style="margin:8px 0 0;padding-left:18px;line-height:1.7;"><?php foreach ($vayumaPulseRows as $vayumaPulseRow): ?><li><strong><?=hd($vayumaPulseRow['produce_name'])?></strong> — <?= (int)$vayumaPulseRow['requests_30d'] ?> request(s) in 30 days · <?= (int)$vayumaPulseRow['active_listings'] ?> live listing(s)</li><?php endforeach; ?></ul><?php else: ?><p class="muted" style="margin:6px 0 0;">Not enough marketplace activity yet to show demand trends — this card fills in as real orders arrive.</p><?php endif; ?></article><?php endif; ?></section><?php if(in_array($expected_role,['veterinary_officer','extension_officer'],true)): ?><section class="card" style="margin-top:18px;min-height:0"><div class="icon"><svg class="va-icon" width="20" height="20"><use href="frontend/images/icons.svg#va-icon-checkmark"/></svg></div><h3>Agricultural support requests</h3><p>Manage veterinary or extension requests separately from general stakeholder offers.</p><a class="va-dash-sidebar--nav-item" href="agricultural_support_requests.php?view=received">Open support inbox <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a></section><?php endif; ?><?php if(($profile['verification_status']??'pending')!=='verified'): ?><div class="notice">Your profile is currently <strong><?=hd($profile['verification_status']??'pending')?></strong>. Some trust-sensitive features may be restricted until verification.</div><?php endif;?></main></div><?php $activePage = basename($_SERVER['PHP_SELF']); require_once __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<script src="frontend/js/mobile-ui.js?v=2" defer></script>
<script src="frontend/js/vayuma-ui.js" defer></script><script src="assets/js/vayuma-language.js" defer></script>
</body></html>
