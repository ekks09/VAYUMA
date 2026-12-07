<?php
/**
 * VAYUMA — Floating bottom dock (mobile + tablet, hidden ≥1025px).
 *
 * A frosted-glass dock floating 14px from the screen edges and above the
 * home-indicator safe area. Five primary destinations plus a "More" bottom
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
        $icon = static fn(string $name): string => '<svg class="va-icon" aria-hidden="true" focusable="false"><use href="frontend/images/icons.svg?v=20261203#va-icon-' . $h(preg_replace('/[^a-z0-9-]/', '', $name)) . '"/></svg>';
        $current = (string)strtok($current, '?');
        $hasMore = !empty($nav['more']) || !empty($nav['groups']);

        $out = '<nav class="m-nav vy-dock' . ($hasMore ? ' m-nav--six' : '') . '" aria-label="' . $h($tr('dock_primary', 'Primary')) . '">';
        $dockIndex = 0;
        foreach ((array)($nav['primary'] ?? []) as $text => $item) {
            [$href, $iconName] = $item;
            $active = $current !== '' && $current === (string)strtok((string)$href, '?');
            $a11y = $h($label((string)$text));
            $out .= '<a href="' . $h($href) . '" aria-label="' . $a11y . '" title="' . $a11y . '"' . ($active ? ' class="is-active" aria-current="page"' : '') . '>'
                . $icon((string)$iconName) . '<span class="m-nav__label">' . $a11y . '</span></a>';
            $dockIndex++;
            // Elevated centre quick action (master spec Tier 0/2.3): the
            // farmer dock's +Log opens the activity drawer where present
            // and falls back to its href everywhere else.
            if ($dockIndex === 2 && !empty($nav['center']) && is_array($nav['center'])) {
                [$cLabel, $cHref, $cDrawer] = array_pad(array_values($nav['center']), 3, '');
                $cA11y = $h($label((string)$cLabel));
                // 4-zone spec: the elevated centre + opens a 4-action Log
                // sheet (Log Activity, Record Expense, List Produce, Crop
                // Scouting). On Overview the actions open the quick drawers;
                // everywhere else they deep-link to the full pages. No-JS
                // still lands on the Log href, so the control never dies.
                $logActions = [
                    ['Log Activity', 'calendar.php#fc-add-h', $cDrawer !== '' ? $cDrawer : ''],
                    ['Record Expense', 'expenses.php', 'money'],
                    ['List Produce', 'add_produce.php', 'produce'],
                    ['Crop Scouting', 'crop_health.php#ch-scout', 'scout'],
                ];
                $out .= '<details class="m-sheet vy-dock__logsheet">';
                $out .= '<summary class="vy-dock__center" aria-label="' . $cA11y . '" title="' . $cA11y . '">'
                    . '<span class="vy-dock__center-fab" aria-hidden="true">' . $icon('plus-circle') . '</span>'
                    . '<span class="m-nav__label">' . $cA11y . '</span></summary>';
                $out .= '<div class="m-sheet--panel" role="region" aria-label="' . $cA11y . '">'
                    . '<div class="m-sheet--grab" aria-hidden="true"></div>'
                    . '<div class="m-sheet--head"><h3>' . $cA11y . '</h3><button type="button" class="va-btn va-btn--outline va-btn--sm" data-sheet-close>' . $h($tr('dock_done', 'Done')) . '</button></div>'
                    . '<ul class="m-more-list">';
                foreach ($logActions as [$actLabel, $actHref, $actDrawer]) {
                    $actA11y = $h($label($actLabel));
                    $out .= '<li><a href="' . $h($actHref) . '"'
                        . ($actDrawer !== '' ? ' data-drawer="' . $h($actDrawer) . '"' : '')
                        . ' aria-label="' . $actA11y . '" title="' . $actA11y . '"><span>' . $actA11y . '</span></a></li>';
                }
                $out .= '</ul></div></details>';
            }
        }
        if ($hasMore) {
            $out .= '<details class="m-sheet m-nav--more">'
                . '<summary aria-label="' . $h($tr('dock_more_title', 'All services & tools')) . '" title="' . $h($tr('dock_more', 'More')) . '">' . $icon('more') . '<span class="m-nav__label">' . $h($tr('dock_more', 'More')) . '</span></summary>'
                . '<div class="m-sheet--panel" role="region" aria-label="' . $h($tr('dock_more_title', 'All services & tools')) . '">'
                . '<div class="m-sheet--grab" aria-hidden="true"></div>'
                . '<div class="m-sheet--head"><h3>' . $h($tr('dock_more_title', 'All services & tools')) . '</h3><button type="button" class="va-btn va-btn--outline va-btn--sm" data-sheet-close>' . $h($tr('dock_done', 'Done')) . '</button></div>'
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
