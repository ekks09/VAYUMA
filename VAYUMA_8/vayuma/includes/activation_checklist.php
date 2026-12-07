<?php
/**
 * VAYUMA — Activation checklist (real-state onboarding guidance).
 * Every step reflects an actual database state for THIS member (no fabricated
 * progress): profile saved, free access claimed, first crop, first listing.
 * The checklist disappears entirely once every step is complete. Pages that
 * render it must have language.php loaded (labels use t()) and pass the live
 * mysqli connection. Partial query failure degrades to "no checklist" — never
 * a wrong status.
 */

require_once __DIR__ . '/../lib/subscription_lib.php';

function vayuma_activation_steps(mysqli $conn, int $userId, string $role): ?array
{
    if ($userId < 1) {
        return null;
    }
    if ($role === 'buyer' || $role === 'consumer') {
        return vayuma_buyer_activation_steps($conn, $userId);
    }
    if ($role !== 'farmer') {
        return null; // other roles: no checklist until their parity work lands
    }
    try {
        $steps = [];

        // 1. Farm profile saved?
        $profileDone = false;
        $stmt = $conn->prepare('SELECT COUNT(*) AS n FROM farmer_profiles WHERE user_id = ?');
        if ($stmt) {
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $profileDone = ((int)($stmt->get_result()->fetch_assoc()['n'] ?? 0)) > 0;
            $stmt->close();
        }
        $steps[] = ['done' => $profileDone, 'label' => t('checklist_step_profile'), 'url' => 'profile_setup.php', 'highlight' => false];

        // 2. One-time free access claimed (trialing/active/free — never fabricated)?
        $claimDone = false;
        $subscription = subscription_for_user($conn, $userId);
        $claimDone = $subscription !== null && subscription_is_accessible($subscription);
        $steps[] = ['done' => $claimDone, 'label' => t('checklist_step_claim'), 'url' => 'subscription.php', 'highlight' => true];

        // 3. First crop registered on one of the member's own farms?
        $cropDone = false;
        $cropFarmId = 0;
        $farmStmt = $conn->prepare('SELECT id FROM farms WHERE user_id = ? AND status = "active" ORDER BY id ASC LIMIT 1');
        if ($farmStmt) {
            $farmStmt->bind_param('i', $userId);
            $farmStmt->execute();
            $cropFarmId = (int)($farmStmt->get_result()->fetch_assoc()['id'] ?? 0);
            $farmStmt->close();
        }
        $stmt = $conn->prepare('SELECT COUNT(*) AS n FROM farm_crops fc INNER JOIN farms f ON f.id = fc.farm_id WHERE f.user_id = ?');
        if ($stmt) {
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $cropDone = ((int)($stmt->get_result()->fetch_assoc()['n'] ?? 0)) > 0;
            $stmt->close();
        }
        $cropUrl = $cropFarmId > 0 ? 'crops_enterprises.php?farm_id=' . $cropFarmId . '&add=1' : 'farm_setup.php?step=identity&start=1';
        $steps[] = ['done' => $cropDone, 'label' => t('checklist_step_crop'), 'url' => $cropUrl, 'highlight' => false];

        // 4. First marketplace listing created?
        $listingDone = false;
        $stmt = $conn->prepare('SELECT COUNT(*) AS n FROM produce_listings WHERE farmer_id = ?');
        if ($stmt) {
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $listingDone = ((int)($stmt->get_result()->fetch_assoc()['n'] ?? 0)) > 0;
            $stmt->close();
        }
        $steps[] = ['done' => $listingDone, 'label' => t('checklist_step_listing'), 'url' => 'add_produce.php', 'highlight' => false];

        $allDone = $profileDone && $claimDone && $cropDone && $listingDone;
        return ['all_done' => $allDone, 'steps' => $steps];
    } catch (Throwable $e) {
        error_log('Activation checklist unavailable: ' . $e->getMessage());
        return null;
    }
}

function vayuma_activation_checklist_render(array $steps): string
{
    $ob = [];
    $ob[] = '<style>
.va-act { background: var(--va-surface, #fff); border: 1px solid var(--va-border, #DCE8DD); border-radius: var(--va-radius-lg, 16px); padding: 18px; margin-bottom: var(--va-space-4, 16px); box-shadow: var(--va-shadow-sm, 0 1px 3px rgba(20,60,35,.06)); }
.va-act--title { margin: 0 0 12px; font-size: 15px; font-weight: 800; color: var(--va-text-primary, #173D2A); display: flex; align-items: center; gap: 8px; }
.va-act--list { list-style: none; margin: 0; padding: 0; display: grid; gap: 8px; }
.va-act--item { display: flex; align-items: center; gap: 10px; min-height: 44px; }
.va-act--dot { flex: 0 0 auto; width: 22px; height: 22px; border-radius: 999px; display: grid; place-items: center; font-size: 12px; font-weight: 800; background: var(--va-green-light, #E5F5E9); color: var(--va-green-dark, #066A36); }
.va-act--item.is-done .va-act--dot { background: var(--va-green, #087D42); color: #fff; }
.va-act--item.is-highlight .va-act--dot { background: var(--va-accent, #E2B93B); color: #173D2A; }
.va-act--label { font-size: 14px; color: var(--va-text-primary, #173D2A); font-weight: 600; }
.va-act--item.is-done .va-act--label { color: var(--va-text-muted, #8C958E); text-decoration: line-through; text-decoration-color: rgba(140,149,142,.4); font-weight: 500; }
.va-act--link { margin-left: auto; display: inline-flex; align-items: center; gap: 6px; font-size: 13px; font-weight: 800; color: var(--va-green-dark, #066A36); text-decoration: none; padding: 8px 4px; }
.va-act--link:hover { text-decoration: underline; text-underline-offset: 3px; }
.va-act--item.is-highlight .va-act--link { color: #173D2A; background: var(--va-accent, #E2B93B); padding: 8px 14px; border-radius: 999px; }
</style>';
    $ob[] = '<section class="va-act" aria-label="' . htmlspecialchars(t('checklist_title'), ENT_QUOTES, 'UTF-8') . '">';
    $ob[] = '  <h2 class="va-act--title"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 2v4"/><path d="m16.2 7.8 2.9-2.9"/><path d="M18 12v8"/><path d="M6 20V10"/><path d="M12 20V8"/><path d="m4 14 2 6h12l2-6"/></svg>' . htmlspecialchars(t('checklist_title'), ENT_QUOTES, 'UTF-8') . '</h2>';
    $ob[] = '  <ul class="va-act--list">';
    $index = 0;
    foreach ($steps as $step) {
        $index++;
        $done = !empty($step['done']);
        $highlight = !$done && !empty($step['highlight']);
        $classes = 'va-act--item' . ($done ? ' is-done' : '') . ($highlight ? ' is-highlight' : '');
        $url = htmlspecialchars((string)$step['url'], ENT_QUOTES, 'UTF-8');
        $label = htmlspecialchars((string)$step['label'], ENT_QUOTES, 'UTF-8');
        $ob[] = '    <li class="' . $classes . '">';
        $ob[] = '      <span class="va-act--dot" aria-hidden="true">' . ($done ? '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>' : $index) . '</span>';
        $ob[] = '      <span class="va-act--label">' . $label . '</span>';
        if (!$done) {
            $cta = $highlight ? t('join_new_cta') : '';
            $ob[] = '      <a class="va-act--link" href="' . $url . '">' . ($cta !== '' ? htmlspecialchars($cta, ENT_QUOTES, 'UTF-8') . ' ' : '') . '<svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>';
        }
        $ob[] = '    </li>';
    }
    $ob[] = '  </ul>';
    $ob[] = '</section>';
    return implode("\n", $ob);
}

function vayuma_buyer_activation_steps(mysqli $conn, int $userId): ?array
{
    try {
        // 1. One-time free access claimed (paid buyer/consumer plans)?
        $claimDone = false;
        $subscription = subscription_for_user($conn, $userId);
        $claimDone = $subscription !== null && subscription_is_accessible($subscription);
        $steps = [['done' => $claimDone, 'label' => t('checklist_step_claim'), 'url' => 'subscription.php', 'highlight' => true]];

        // 2. Saved produce (real saved_items rows for this user)?
        $saveDone = false;
        $stmt = $conn->prepare('SELECT COUNT(*) AS n FROM saved_items WHERE user_id = ?');
        if ($stmt) {
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $saveDone = ((int)($stmt->get_result()->fetch_assoc()['n'] ?? 0)) > 0;
            $stmt->close();
        }
        $steps[] = ['done' => $saveDone, 'label' => t('checklist_step_save'), 'url' => 'category.php', 'highlight' => false];

        // 3. First produce request placed?
        $requestDone = false;
        $stmt = $conn->prepare('SELECT COUNT(*) AS n FROM orders WHERE buyer_id = ?');
        if ($stmt) {
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $requestDone = ((int)($stmt->get_result()->fetch_assoc()['n'] ?? 0)) > 0;
            $stmt->close();
        }
        $steps[] = ['done' => $requestDone, 'label' => t('checklist_step_request'), 'url' => 'market_connect.php', 'highlight' => false];

        return ['all_done' => $claimDone && $saveDone && $requestDone, 'steps' => $steps];
    } catch (Throwable $e) {
        error_log('Buyer activation checklist unavailable: ' . $e->getMessage());
        return null;
    }
}
