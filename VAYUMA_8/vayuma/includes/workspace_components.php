<?php
/**
 * VAYUMA — Shared workspace component architecture (Step 5B).
 *
 * Reusable server-rendered components so every workspace composes from one
 * vocabulary instead of re-implementing sections per dashboard. Components
 * render REAL data passed in by the caller; they never query on their own
 * except the explicitly marked data helpers, which are prepared, ownership-
 * scoped and partial-failure-safe (one failed widget never breaks the page).
 * All output is escaped; icons come from the existing SVG symbol system.
 */

if (!function_exists('vayuma_ws_h')) {
    function vayuma_ws_h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
}

if (!function_exists('vayuma_workspace_section_head')) {
    /** Section heading row with optional "more" link. */
    function vayuma_workspace_section_head(string $title, string $sub = '', string $moreHref = '', string $moreLabel = 'Open'): string
    {
        $out = '<div class="m-sec"><h2>' . vayuma_ws_h($title) . '</h2>';
        if ($moreHref !== '') {
            $out .= '<a href="' . vayuma_ws_h($moreHref) . '">' . vayuma_ws_h(rtrim(str_replace('→', '', $moreLabel))) . ' <svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>';
        }
        $out .= '</div>';
        if ($sub !== '') {
            $out .= '<p class="va-ws-sub">' . vayuma_ws_h($sub) . '</p>';
        }
        return $out;
    }
}

if (!function_exists('vayuma_workspace_summary_card')) {
    /** One operational summary card. $value is caller-computed real data (or an
     * honest placeholder such as '—' when the source is unavailable). */
    function vayuma_workspace_summary_card(string $icon, string $label, string $value, string $href, string $sub = ''): string
    {
        $out = '<a class="va-ws-card" href="' . vayuma_ws_h($href) . '">'
            . '<span class="va-ws-card--icon"><svg class="va-icon" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261201#va-icon-' . vayuma_ws_h($icon) . '"/></svg></span>'
            . '<span class="va-ws-card--body"><strong>' . vayuma_ws_h($value) . '</strong>'
            . '<span class="va-ws-card--label">' . vayuma_ws_h($label) . '</span>';
        if ($sub !== '') {
            $out .= '<span class="va-ws-card--sub">' . vayuma_ws_h($sub) . '</span>';
        }
        return $out . '</span></a>';
    }
}

if (!function_exists('vayuma_workspace_summary_row')) {
    /** Grid of summary cards (mobile-first: 2 columns on phones). */
    function vayuma_workspace_summary_row(array $cards): string
    {
        if (!$cards) return '';
        return '<div class="va-ws-cards">' . implode('', $cards) . '</div>';
    }
}

if (!function_exists('vayuma_workspace_quick_actions')) {
    /** Quick-action grid. Each action: [icon, label, href]. Only callers who
     * know the viewer's permissions build this list; every href must be a real
     * destination (regression-tested). */
    function vayuma_workspace_quick_actions(array $actions): string
    {
        if (!$actions) return '';
        $out = '<div class="fw-quick va-ws-quick">';
        foreach ($actions as [$icon, $label, $href]) {
            $out .= '<a href="' . vayuma_ws_h($href) . '"><svg class="va-icon" aria-hidden="true"><use href="frontend/images/icons.svg?v=20261201#va-icon-'
                . vayuma_ws_h($icon) . '"/></svg> ' . vayuma_ws_h($label) . '</a>';
        }
        return $out . '</div>';
    }
}

if (!function_exists('vayuma_workspace_quick_actions_section')) {
    /** Quick-action block with its own heading, ready to drop into any workspace. */
    function vayuma_workspace_quick_actions_section(array $actions): string
    {
        if (!$actions) return '';
        return '<div class="va-ws-quickwrap"><h2>Quick actions</h2>' . vayuma_workspace_quick_actions($actions) . '</div>';
    }
}

if (!function_exists('vayuma_workspace_status_chip')) {
    /** Status indicator. Tones map to brand palette tokens, not invented colours. */
    function vayuma_workspace_status_chip(string $label, string $tone): string
    {
        $allowed = ['planned', 'growing', 'ready', 'done', 'alert', 'neutral'];
        if (!in_array($tone, $allowed, true)) $tone = 'neutral';
        return '<span class="va-ws-chip va-ws-chip--' . $tone . '">' . vayuma_ws_h($label) . '</span>';
    }
}

if (!function_exists('vayuma_crop_display_status')) {
    /**
     * Deterministic crop/enterprise display status derived ONLY from real
     * farm_crops fields (crop_category, production_type, planting_date,
     * establishment_date). The data model has no harvest or lifecycle table,
     * so no "ready for harvest"/"harvested" state is ever claimed — that
     * remains a documented dependency for a later phase.
     * @return array{label:string, tone:string, note:string}
     */
    function vayuma_crop_display_status(array $crop): array
    {
        $category = (string)($crop['crop_category'] ?? 'crop');
        if ($category === 'livestock') {
            return ['label' => 'Active', 'tone' => 'neutral', 'note' => 'Livestock enterprise'];
        }
        $productionType = (string)($crop['production_type'] ?? 'seasonal');
        if ($productionType === 'perennial') {
            $established = (string)($crop['establishment_date'] ?? '');
            if ($established !== '' && strtotime($established) !== false && strtotime($established) <= time()) {
                $years = max(1, (int)floor((time() - strtotime($established)) / 31557600));
                return ['label' => 'Established', 'tone' => 'growing', 'note' => 'Established ' . $years . ' year' . ($years === 1 ? '' : 's') . ' ago'];
            }
            return ['label' => 'Growing', 'tone' => 'growing', 'note' => 'Perennial planting'];
        }
        $planted = (string)($crop['planting_date'] ?? '');
        if ($planted !== '' && strtotime($planted) !== false) {
            if (strtotime($planted) <= time()) {
                $days = max(0, (int)floor((time() - strtotime($planted)) / 86400));
                return ['label' => 'Growing', 'tone' => 'growing', 'note' => 'Planted ' . ($days === 0 ? 'today' : $days . ' day' . ($days === 1 ? '' : 's') . ' ago')];
            }
            return ['label' => 'Planned', 'tone' => 'planned', 'note' => 'Planting set for ' . date('j M Y', strtotime($planted))];
        }
        return ['label' => 'Planned', 'tone' => 'planned', 'note' => 'No planting date recorded yet'];
    }
}

if (!function_exists('vayuma_farmer_marketplace_summary')) {
    /**
     * Farmer marketplace activity from real tables (partial-failure-safe):
     *  - listings:    produce_listings owned by the farmer that are 'available'
     *  - requests:    orders with seller_id = farmer still awaiting acceptance
     * Counts are null (never zero-faked) when their query fails; callers render
     * '—' and keep the section usable.
     * @return array{listings:?int,requests:?int}
     */
    function vayuma_farmer_marketplace_summary(mysqli $conn, int $userId): array
    {
        $out = ['listings' => null, 'requests' => null];
        try {
            $stmt = $conn->prepare("SELECT COUNT(*) AS n FROM produce_listings WHERE farmer_id = ? AND status = 'available'");
            if ($stmt) {
                $stmt->bind_param('i', $userId);
                if ($stmt->execute() && ($row = $stmt->get_result()->fetch_assoc())) {
                    $out['listings'] = (int)$row['n'];
                }
                $stmt->close();
            }
        } catch (Throwable $e) {
            error_log('Farmer marketplace summary (listings) unavailable: ' . $e->getMessage());
        }
        try {
            $stmt = $conn->prepare("SELECT COUNT(*) AS n FROM orders WHERE seller_id = ? AND status = 'pending'");
            if ($stmt) {
                $stmt->bind_param('i', $userId);
                if ($stmt->execute() && ($row = $stmt->get_result()->fetch_assoc())) {
                    $out['requests'] = (int)$row['n'];
                }
                $stmt->close();
            }
        } catch (Throwable $e) {
            error_log('Farmer marketplace summary (requests) unavailable: ' . $e->getMessage());
        }
        return $out;
    }
}

if (!function_exists('vayuma_role_quick_actions')) {
    /**
     * Role-aware quick actions for stakeholder dashboards, built ONLY from
     * existing pages. Rendered through vayuma_workspace_quick_actions().
     * @return array<array{0:string,1:string,2:string}>
     */
    function vayuma_role_quick_actions(string $role): array
    {
        $marketOrdersRoles = ['input_supplier', 'manufacturer', 'retailer', 'agribusiness'];
        switch (strtolower(trim($role))) {
            case 'farmer':
                return [];
            case 'buyer':
                return [
                    ['marketplace', 'Browse marketplace', 'market_connect.php'],
                    ['orders', 'My orders', 'my_orders.php'],
                    ['transport', 'Track deliveries', 'deliveries.php'],
                    ['target', 'Recommended produce', 'recommended.php'],
                ];
            case 'consumer':
                return [
                    ['marketplace', 'Browse marketplace', 'market_connect.php'],
                    ['orders', 'My orders', 'my_orders.php'],
                    ['profile', 'My profile', 'consumer_profile.php'],
                ];
            case 'transport_provider':
                return [
                    ['transport', 'Open delivery network', 'transport_deliveries.php'],
                    ['marketplace', 'Browse marketplace', 'market_connect.php'],
                    ['profile', 'Update service profile', 'transport_profile.php'],
                ];
            case 'cooperative':
                return [
                    ['tag', 'Publish an offer', 'stakeholder_offers.php?view=manage'],
                    ['orders', 'Manage requests', 'stakeholder_requests.php'],
                    ['globe', 'Stakeholder directory', 'stakeholder_directory.php'],
                    ['marketplace', 'Browse marketplace', 'market_connect.php'],
                ];
            case 'extension_officer':
                return [
                    ['education', 'Farmer directory', 'extension_farmers.php'],
                    ['help', 'Support inbox', 'agricultural_support_requests.php?view=received'],
                    ['education', 'Extension resources', 'extension_resources.php'],
                    ['profile', 'Extension profile', 'extension_profile.php'],
                ];
            case 'researcher':
                return [
                    ['ai', 'Ask VAYUMA TRIX AI', 'feature_access.php?feature=ai'],
                    ['globe', 'Stakeholder directory', 'stakeholder_directory.php'],
                    ['tag', 'VAYUMA Exchange', 'stakeholder_offers.php'],
                    ['profile', 'Research profile', 'researcher_profile.php'],
                ];
            case 'veterinary_officer':
                return [
                    ['help', 'Support inbox', 'agricultural_support_requests.php?view=received'],
                    ['tag', 'Publish an offer', 'stakeholder_offers.php?view=manage'],
                    ['globe', 'Stakeholder directory', 'stakeholder_directory.php'],
                    ['profile', 'Veterinary profile', 'veterinary_officer_profile.php'],
                ];
            case 'government_officer':
                return [
                    ['globe', 'Manage programmes', 'government_programme_manage.php'],
                    ['tag', 'Publish an offer', 'stakeholder_offers.php?view=manage'],
                    ['globe', 'Stakeholder directory', 'stakeholder_directory.php'],
                    ['profile', 'Institution profile', 'government_officer_profile.php'],
                ];
            case 'financial_institution':
            case 'insurance_provider':
            case 'ngo_partner':
            case 'agricultural_service_provider':
            case 'strategic_partner':
                return [
                    ['tag', 'Publish an offer', 'stakeholder_offers.php?view=manage'],
                    ['orders', 'Manage requests', 'stakeholder_requests.php'],
                    ['globe', 'Stakeholder directory', 'stakeholder_directory.php'],
                    ['profile', 'Institution profile', 'profile.php'],
                ];
            case 'input_supplier':
            case 'manufacturer':
            case 'warehouse_provider':
            case 'retailer':
            case 'agribusiness':
            default:
                $actions = [
                    ['tag', 'Publish an offer', 'stakeholder_offers.php?view=manage'],
                    ['orders', 'Manage requests', 'stakeholder_requests.php'],
                    ['marketplace', 'Browse marketplace', 'market_connect.php'],
                    ['globe', 'Stakeholder directory', 'stakeholder_directory.php'],
                ];
                if (in_array(strtolower(trim($role)), $marketOrdersRoles, true)) {
                    $actions[] = ['orders', 'Marketplace orders', 'my_orders.php'];
                }
                return $actions;
        }
    }
}

if (!function_exists('vayuma_transport_summary')) {
    /**
     * Transport provider operational summary from the real delivery_requests
     * table (partial-failure-safe). Mirrors transport_deliveries.php's scoped
     * query: open jobs are unassigned or assigned to this provider.
     * @return array{open:?int,active:?int}
     */
    function vayuma_transport_summary(mysqli $conn, int $userId): array
    {
        $out = ['open' => null, 'active' => null];
        try {
            $stmt = $conn->prepare("SELECT COUNT(*) AS n FROM delivery_requests WHERE status = 'requested' AND (transport_provider_id IS NULL OR transport_provider_id = ?)");
            if ($stmt) {
                $stmt->bind_param('i', $userId);
                if ($stmt->execute() && ($row = $stmt->get_result()->fetch_assoc())) {
                    $out['open'] = (int)$row['n'];
                }
                $stmt->close();
            }
        } catch (Throwable $e) {
            error_log('Transport summary (open) unavailable: ' . $e->getMessage());
        }
        try {
            $stmt = $conn->prepare("SELECT COUNT(*) AS n FROM delivery_requests WHERE transport_provider_id = ? AND status IN ('accepted','in_transit')");
            if ($stmt) {
                $stmt->bind_param('i', $userId);
                if ($stmt->execute() && ($row = $stmt->get_result()->fetch_assoc())) {
                    $out['active'] = (int)$row['n'];
                }
                $stmt->close();
            }
        } catch (Throwable $e) {
            error_log('Transport summary (active) unavailable: ' . $e->getMessage());
        }
        return $out;
    }
}

if (!function_exists('vayuma_buyer_summary')) {
    /**
     * Buyer operational summary from real tables (partial-failure-safe):
     * pending orders awaiting seller response and accepted orders in delivery.
     * @return array{pending:?int,deliveries:?int}
     */
    function vayuma_buyer_summary(mysqli $conn, int $userId): array
    {
        $out = ['pending' => null, 'deliveries' => null];
        try {
            $stmt = $conn->prepare("SELECT COUNT(*) AS n FROM orders WHERE buyer_id = ? AND status = 'pending'");
            if ($stmt) {
                $stmt->bind_param('i', $userId);
                if ($stmt->execute() && ($row = $stmt->get_result()->fetch_assoc())) {
                    $out['pending'] = (int)$row['n'];
                }
                $stmt->close();
            }
        } catch (Throwable $e) {
            error_log('Buyer summary (pending) unavailable: ' . $e->getMessage());
        }
        try {
            $stmt = $conn->prepare("SELECT COUNT(*) AS n FROM orders WHERE buyer_id = ? AND status = 'accepted'");
            if ($stmt) {
                $stmt->bind_param('i', $userId);
                if ($stmt->execute() && ($row = $stmt->get_result()->fetch_assoc())) {
                    $out['deliveries'] = (int)$row['n'];
                }
                $stmt->close();
            }
        } catch (Throwable $e) {
            error_log('Buyer summary (deliveries) unavailable: ' . $e->getMessage());
        }
        return $out;
    }
}
