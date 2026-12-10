<?php
/** Stable per-staff colour markers so every onboarding record shows, at a
 *  glance, which staff member captured it. The colour derives from the staff
 *  user id — no extra storage, same colour for the same person on every
 *  screen and across devices. */

const VAYUMA_STAFF_COLOR_PALETTE = [
    '#2E7D53', '#2F6FB0', '#8E5AA8', '#C77B2A', '#B04A5A',
    '#2A9D8F', '#7A8B2F', '#B5892F', '#5C6FB5', '#A34E7B',
];

/** @return array{hex: string, ink: string} */
function vayuma_staff_color(int $staffId): array
{
    $palette = VAYUMA_STAFF_COLOR_PALETTE;
    $hex = $palette[abs($staffId) % count($palette)];
    return ['hex' => $hex, 'ink' => '#F4F8F5'];
}

function vayuma_staff_color_hex(int $staffId): string
{
    return vayuma_staff_color($staffId)['hex'];
}

/** Coloured dot + name, safe to echo. */
function vayuma_staff_marker(?string $name, ?int $staffId, callable $h): string
{
    $label = trim((string)$name) !== '' ? (string)$name : 'Staff member';
    $id = (int)($staffId ?? 0);
    $hex = $id > 0 ? vayuma_staff_color_hex($id) : '#69786E';
    return '<span class="vy-staff-mark"><span class="vy-staff-dot" style="background:' . $h($hex) . '" aria-hidden="true"></span>' . $h($label) . '</span>';
}
