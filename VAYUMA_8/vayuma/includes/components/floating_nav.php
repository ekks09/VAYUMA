<?php
/**
 * VAYUMA — Floating bottom dock (mobile + tablet, hidden ≥1025px).
 *
 * A frosted-glass dock floating 14px from the screen edges and above the
 * home-indicator safe area. Primary destinations plus a "More" bottom
 * sheet; the active route is an emerald pill. Icon-only on mobile: visible
 * text labels are hidden (.m-nav__label) so long words never wrap mid-word
 * at 360px; every slot carries a translated aria-label + title instead.
 * Styling:
 * frontend/css/brand-system.css §6; <main> reserves the full dock
 * footprint + 24px + safe area so no
 * content ever sits behind the dock (assets/css/vayuma-tokens.css §9).
 *
 * Hiding a link here is never authorisation — every destination enforces
 * its own server-side role check.
 */
if (!function_exists('vayuma_floating_nav')) {
    function vayuma_floating_nav(array $nav, string $current): string
    {
        $h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $label = static fn(string $l): string => function_exists('vayuma_nav_label') ? vayuma_nav_label($l) : $l;
        $tr = static function (string $key, string $english): string {
            if (function_exists('t')) { $v = t($key); if ($v !== $key) return $v; }
            return $english;
        };
        $iconShapes = [
            'home' => '<path d="m3 10 9-7 9 7"/><path d="M5.5 9.5V21h13V9.5M9.5 21v-7h5v7"/>',
            'dashboard' => '<rect x="3.5" y="3.5" width="7" height="7" rx="1.4"/><rect x="13.5" y="3.5" width="7" height="7" rx="1.4"/><rect x="3.5" y="13.5" width="7" height="7" rx="1.4"/><rect x="13.5" y="13.5" width="7" height="7" rx="1.4"/>',
            'crops' => '<path d="M12 21v-9"/><path d="M12 14c-4.1 0-6.8-2.7-6.8-6.8 4.3 0 6.8 2.4 6.8 6.8Z"/><path d="M12 12c0-4.2 2.5-6.8 6.8-6.8 0 4.4-2.7 6.8-6.8 6.8Z"/>',
            'marketplace' => '<path d="M4 10v10h16V10"/><path d="M3 10l2-6h14l2 6"/><path d="M3 10a3 3 0 0 0 6 0 3 3 0 0 0 6 0 3 3 0 0 0 6 0"/><path d="M9 20v-5h6v5"/>',
            'globe' => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18"/><path d="M12 3a14 14 0 0 1 0 18"/><path d="M12 3a14 14 0 0 0 0 18"/>',
            'plus-circle' => '<circle cx="12" cy="12" r="9"/><path d="M12 8v8M8 12h8"/>',
            'more' => '<rect x="4" y="4" width="6.5" height="6.5" rx="1.5"/><rect x="13.5" y="4" width="6.5" height="6.5" rx="1.5"/><rect x="4" y="13.5" width="6.5" height="6.5" rx="1.5"/><rect x="13.5" y="13.5" width="6.5" height="6.5" rx="1.5"/>',
            'farm' => '<path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1z"/><path d="M9 21v-7h6v7"/><path d="M8 10h.01M12 10h.01M16 10h.01"/>',
            'activity' => '<rect x="3.5" y="5" width="17" height="16" rx="2"/><path d="M8 3v4M16 3v4M3.5 10h17M8 14h3m-3 3h7"/>',
            'calendar-days' => '<rect x="3.5" y="5" width="17" height="16" rx="2"/><path d="M7.5 3v4M16.5 3v4M3.5 9.5h17"/><path d="M8 13h.01M12 13h.01M16 13h.01M8 17h.01M12 17h.01"/>',
            'diseases' => '<path d="M12 3v3M5.6 5.6l2.1 2.1M3 12h3M5.6 18.4l2.1-2.1M12 21v-3M18.4 18.4l-2.1-2.1M21 12h-3M18.4 5.6l-2.1 2.1"/><circle cx="12" cy="12" r="5"/>',
            'scout' => '<circle cx="10.5" cy="10.5" r="6.5"/><path d="m15.5 15.5 5 5M8 10.5h5M10.5 8v5"/>',
            'ai' => '<path d="m12 3 1.7 5.3L19 10l-5.3 1.7L12 17l-1.7-5.3L5 10l5.3-1.7L12 3Z"/><path d="m19 16 .8 2.2L22 19l-2.2.8L19 22l-.8-2.2L16 19l2.2-.8L19 16Z"/>',
            'profile' => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
            'orders' => '<path d="M6 3.5h12v17l-3-2-3 2-3-2-3 2z"/><path d="M9 8h6M9 12h6"/>',
            'money' => '<rect x="2.5" y="6" width="19" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/><path d="M6 10v4m12-4v4"/>',
            'bank' => '<path d="m3 9 9-5 9 5M5 10v8m4-8v8m6-8v8m4-8v8M3 21h18M3 18h18"/>',
            'produce' => '<path d="M4 9h16l-1 11H5L4 9Z"/><path d="M3 9l2-5h14l2 5M8 9v4m4-4v4m4-4v4"/><path d="M12 4c0-2 1-3 3-3"/>',
            'checkmark' => '<circle cx="12" cy="12" r="9"/><path d="m8 12 2.5 2.5L16.5 9"/>',
            'close' => '<path d="m6 6 12 12M18 6 6 18"/>',
            'subscription' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18M7 15h4"/>',
            'soil' => '<path d="M3 7h18M5 12h14M7 17h10"/><path d="M4 4h16v16H4z"/>',
            'agricultural-services' => '<path d="m14.7 6.3 3 3M5 19l8.8-8.8a4.2 4.2 0 0 0 5.6-5.6l-2.7 2.7-3-3L20 3.6a4.2 4.2 0 0 0-5.6 5.6L5 18.6z"/>',
            'weather' => '<circle cx="17" cy="7" r="3"/><path d="M17 1v2M23 7h-2M5 19a4 4 0 1 1 .7-7.9A6 6 0 0 1 18 13h.5a3.5 3.5 0 1 1 0 7H5"/>',
            'bell' => '<path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"/><path d="M10 21h4"/>',
            'target' => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="4"/><path d="m14.8 9.2 5-5"/>',
            'education' => '<path d="M3 5.5A2.5 2.5 0 0 1 5.5 3H12v17H5.5A2.5 2.5 0 0 0 3 22z"/><path d="M21 5.5A2.5 2.5 0 0 0 18.5 3H12v17h6.5a2.5 2.5 0 0 1 2.5 2z"/>',
            'help' => '<circle cx="12" cy="12" r="9"/><path d="M9.6 9a2.5 2.5 0 1 1 4.6 1.3c-.9 1.2-2.2 1.4-2.2 3.2M12 17h.01"/>',
            'transport' => '<path d="M3 6h11v12H3zM14 10h4l3 3v5h-7z"/><circle cx="7.5" cy="18.5" r="1.5"/><circle cx="17.5" cy="18.5" r="1.5"/>',
            'tag' => '<path d="M20 13 13 20l-9-9V4h7z"/><circle cx="8" cy="8" r="1"/>',
        ];
        $icon = static function (string $name) use ($h, $iconShapes): string {
            if (isset($iconShapes[$name])) {
                return '<svg class="va-icon" viewBox="0 0 24 24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $iconShapes[$name] . '</svg>';
            }
            $safeName = preg_replace('/[^a-z0-9-]/', '', $name);
            return '<svg class="va-icon" aria-hidden="true" focusable="false"><use href="frontend/images/icons.svg?v=20261218#va-icon-' . $h($safeName) . '"/></svg>';
        };
        // Strip both query (? and # fragment) so calendar.php#fc-add-h matches
        // calendar.php for dock highlight. Keep $current raw for closures below.
        $navCurrent = (string)strtok((string)$current, '#?');
        // 2026-12-15 user ("Market tab must be active while I'm inside List
        // Produce"): market sub-routes light up the Market dock slot and never
        // the "More" sheet pill. The sheet rows themselves keep every link.
        $marketFamily = ['add_produce.php', 'my_produce.php', 'produce_details.php', 'marketplace_orders.php', 'cart.php', 'rfq.php'];
        $navCurrent = in_array($navCurrent, $marketFamily, true) ? 'market_connect.php' : $navCurrent;
        $hasMore = !empty($nav['more']) || !empty($nav['groups']);
        $destinationCurrent = static function ($item) use ($navCurrent): bool {
            return is_array($item) && isset($item[0]) && $navCurrent !== ''
                && $navCurrent === (string)strtok((string)$item[0], '#?');
        };
        $moreCurrent = false;
        if (in_array($current, $marketFamily, true)) {
            // market sub-routes belong to the Market slot (above), not "More".
        }
        foreach ((array)($nav['more'] ?? []) as $moreItem) {
            if (in_array($current, $marketFamily, true)) break;
            if ($destinationCurrent($moreItem)) { $moreCurrent = true; break; }
        }
        if (!$moreCurrent && !in_array($current, $marketFamily, true)) {
            foreach ((array)($nav['groups'] ?? []) as $moreGroup) {
                foreach ((array)$moreGroup as $moreItem) {
                    if ($destinationCurrent($moreItem)) { $moreCurrent = true; break 2; }
                }
            }
        }

        // 2026-12-14 (user master prompt: "Shorten labels to crisp single
        // words (Overview, Crops, + Log, Market, Community, More) at
        // font-size: 10px; white-space: nowrap ... so zero labels truncate"):
        // the dock DISPLAY label is the short form; aria-label/title keep the
        // full translated name for assistive tech.
        $shortLabels = ['Crops & Livestock' => 'Crops'];
        $out = '<nav class="m-nav vy-dock' . ($hasMore ? ' m-nav--six' : '') . '" aria-label="' . $h($tr('dock_primary', 'Primary')) . '">';
        $dockIndex = 0;
        foreach ((array)($nav['primary'] ?? []) as $text => $item) {
            [$href, $iconName] = $item;
            $active = $navCurrent !== '' && $navCurrent === (string)strtok((string)$href, '?');
            $a11y = $h($label((string)$text));
            $shortText = $shortLabels[(string)$text] ?? (string)$text;
            $short = $h($label($shortText));
            $out .= '<a href="' . $h($href) . '" aria-label="' . $a11y . '" title="' . $a11y . '"' . ($active ? ' class="is-active" aria-current="page"' : '') . '>'
                . $icon((string)$iconName) . '<span class="m-nav__label">' . $short . '</span></a>';
            $dockIndex++;
            // Elevated centre quick action (master spec Tier 0/2.3): the
            // farmer dock's +Log opens the activity drawer where present
            // and falls back to its href everywhere else.
            if ($dockIndex === 2 && !empty($nav['center']) && is_array($nav['center'])) {
                [$cLabel, $cHref, $cDrawer] = array_pad(array_values($nav['center']), 3, '');
                $cA11y = $h($label((string)$cLabel));
                $cShort = $h($shortLabels[(string)$cLabel] ?? $label((string)$cLabel));
                // 2026-12-11 smart farm log: the centre + is the flat third
                // dock button; its 4 actions open the compact smart flows on
                // farm_log.php for activity; money actions go directly to
                // the main ledger. No-JS still lands on a working page.
                // 2026-12-12 master spec §8.4 quick-add rows ('List Produce'
                // kept for the Tier-4 one-tap produce listing mandate).
                $logActions = [
                    ['Log activity', 'farm_log.php?type=activity', 'activity', 'calendar-days'],
                    ['Record expense', 'expenses.php', 'money', 'money'],
                    ['Record sale', 'expenses.php#sales', '', 'money'],
                    ['Add task', 'calendar.php?view=day#fc-add-h', '', 'calendar-days'],
                    ['List Produce', 'add_produce.php', 'produce', 'produce'],
                ];
                $out .= '<details class="m-sheet vy-dock__logsheet">';
                $out .= '<summary class="vy-dock__center" aria-label="' . $cA11y . '" title="' . $cA11y . '">'
                    . '<span class="vy-dock__center-fab" aria-hidden="true">' . $icon('plus-circle') . '</span>'
                    . '<span class="m-nav__label">' . $cShort . '</span></summary>';
                $out .= '<div class="m-sheet--panel" role="region" aria-label="' . $cA11y . '">'
                    . '<div class="m-sheet--grab" aria-hidden="true"></div>'
                    . '<div class="m-sheet--head"><h3>' . $cA11y . '</h3><button type="button" class="va-btn va-btn--outline va-btn--sm" data-sheet-close aria-label="' . $h($tr('dock_done', 'Done')) . '">' . $icon('close') . '<span>' . $h($tr('dock_done', 'Done')) . '</span></button></div>'
                    . '<ul class="m-more-list">';
                foreach ($logActions as [$actLabel, $actHref, $actDrawer, $actIcon]) {
                    $actA11y = $h($label($actLabel));
                    $out .= '<li><a class="vy-logact vy-logact--' . ($actDrawer !== '' ? $h($actDrawer) : 'page') . '" href="' . $h($actHref) . '"'
                        . ($actDrawer !== '' ? ' data-drawer="' . $h($actDrawer) . '"' : '')
                        . ' aria-label="' . $actA11y . '" title="' . $actA11y . '">' . $icon((string)$actIcon) . '<span>' . $actA11y . '</span></a></li>';
                }
                $out .= '</ul></div></details>';
            }
        }
        if ($hasMore) {
            $out .= '<details class="m-sheet m-nav--more' . ($moreCurrent ? ' is-active' : '') . '">'
                . '<summary aria-label="' . $h($tr('dock_more_title', 'All services & tools')) . '" title="' . $h($tr('dock_more', 'More')) . '"' . ($moreCurrent ? ' data-current="true"' : '') . '>' . $icon('more') . '<span class="m-nav__label">' . $h($shortLabels['More'] ?? $tr('dock_more', 'More')) . '</span></summary>'
                . '<div class="m-sheet--panel" role="region" aria-label="' . $h($tr('dock_more_title', 'All services & tools')) . '">'
                . '<div class="m-sheet--grab" aria-hidden="true"></div>'
                . '<div class="m-sheet--head"><h3>' . $h($tr('dock_more_title', 'All services & tools')) . '</h3><button type="button" class="va-btn va-btn--outline va-btn--sm" data-sheet-close aria-label="' . $h($tr('dock_done', 'Done')) . '">' . $icon('close') . '<span>' . $h($tr('dock_done', 'Done')) . '</span></button></div>'
                . '<div class="m-more-groups">';
            if (!empty($nav['groups']) && is_array($nav['groups'])) {
                foreach ($nav['groups'] as $groupName => $groupItems) {
                    if (!is_array($groupItems) || !$groupItems) continue;
                    $out .= '<p class="m-more-group-title">' . $h($label((string)$groupName)) . '</p><ul class="m-more-list">';
                    foreach ($groupItems as $text => $item) {
                        [$href, $iconName] = $item;
                        $out .= '<li><a href="' . $h($href) . '">' . $icon((string)$iconName) . '<span>' . $h($label((string)$text)) . '</span></a></li>';
                    }
                    $out .= '</ul>';
                }
            } else {
                $out .= '<ul class="m-more-list">';
                foreach ((array)($nav['more'] ?? []) as $text => $item) {
                    [$href, $iconName] = $item;
                    $out .= '<li><a href="' . $h($href) . '">' . $icon((string)$iconName) . '<span>' . $h($label((string)$text)) . '</span></a></li>';
                }
                $out .= '</ul>';
            }
            $out .= '</div></div></details>';
        }
        return $out . '</nav>';
    }
}
