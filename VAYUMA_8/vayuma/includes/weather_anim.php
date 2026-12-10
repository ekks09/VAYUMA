<?php
/**
 * VAYUMA — animated weather scenes for farmers.
 *
 * One SVG scene per WMO condition (sunny, partly cloudy, overcast, fog,
 * drizzle, rain, heavy rain, thunderstorms) with CSS animations: rotating sun
 * rays, drifting clouds, falling rain, lightning flashes, mist and wind
 * streaks. Night variants (moon + stars) come from the caller's sunrise/sunset.
 * Pure SVG + CSS keyframes (components-weather.css) — no images, no emoji.
 *
 * vayuma_wx_dimensional_glyph() keeps the original name and signature, so
 * every existing caller works unchanged; the extra parameters are optional.
 */

/**
 * Animated dimensional weather glyph.
 *
 * @param int      $wmoCode  WMO weather interpretation code
 * @param bool     $compact  small (hourly/daily rows) vs hero size
 * @param bool|null $isNight null = auto from nothing (day scene)
 * @param float|null $windKmh when >= ~20, wind streaks join the scene
 */
function vayuma_wx_dimensional_glyph(int $wmoCode, bool $compact = false, ?bool $isNight = null, ?float $windKmh = null): string
{
    $size = $compact ? 28 : 78;
    $night = $isNight === true;
    $windy = $windKmh !== null && $windKmh >= 20;
    $svg = static fn(string $inner, string $extra = ''): string => '<svg class="wx-scene ' . $extra . '" width="' . $size . '" height="' . $size . '" viewBox="0 0 64 64" fill="none" aria-hidden="true">' . $inner . '</svg>';

    // Shared building blocks.
    $sun = static fn(string $cls = ''): string => '<g class="' . ($cls !== '' ? $cls . ' ' : '') . 'wx-a-rot" style="transform-origin:32px 32px">'
        . '<circle cx="32" cy="32" r="13" fill="#FBBF24"/>'
        . '<g stroke="#FBBF24" stroke-width="3" stroke-linecap="round" stroke-opacity="0.85">'
        . '<path d="M32 8v7M32 49v7M8 32h7M49 32h7M15 15l5 5M44 44l5 5M49 15l-5 5M20 44l-5 5"/>'
        . '</g></g>';
    $moon = static fn(): string => '<g class="wx-a-glow"><path d="M42 22a15 15 0 1 0 9 20 12 12 0 0 1-9-20Z" fill="#E2E8F0"/>'
        . '<g class="wx-a-twinkle" fill="#FBBF24"><circle cx="14" cy="14" r="1.8"/><circle cx="52" cy="12" r="1.4"/><circle cx="56" cy="42" r="1.6"/><circle cx="12" cy="46" r="1.2"/></g></g>';
    $cloud = static fn(string $y = '0', string $cls = 'wx-a-drift'): string => '<g class="' . $cls . '" style="animation-delay:' . (0.9 * ((int)($y !== '0'))) . 's">'
        . '<path d="M22 46h22a10 10 0 0 0 .9-19.95A13 13 0 0 0 21.5 23 11 11 0 0 0 22 46Z" fill="#CBD5E1"/></g>';
    $rain = static fn(int $n, int $speed = 1): string => (function () use ($n, $speed) {
        $out = '';
        for ($i = 0; $i < $n; $i++) {
            $x = 22 + $i * (26 / max(1, $n - 1));
            $delay = number_format(($i * 0.37) / $speed, 2, '.', '');
            $out .= '<line class="wx-a-fall" style="animation-delay:' . $delay . 's;animation-duration:' . number_format(1.1 / $speed, 2, '.', '') . 's" x1="' . round($x, 1) . '" y1="44" x2="' . round($x - 3, 1) . '" y2="52" stroke="#60A5FA" stroke-width="3" stroke-linecap="round"/>';
        }
        return $out;
    })();
    $windStreaks = static fn(): string => '<g class="wx-a-wind" stroke="#94A3B8" stroke-width="2.6" stroke-linecap="round">'
        . '<path d="M8 26h22M14 36h26M8 46h18"><animate attributeName="opacity" values="0.2;0.9;0.2" dur="3.2s" repeatCount="indefinite"/></path></g>';
    $flash = static fn(): string => '<rect class="wx-a-flash" x="0" y="0" width="64" height="64" fill="#FBBF24" opacity="0"/>';
    $bolt = '<path class="wx-a-bolt" d="M33 30l-7 13h7l-3 12 12-16h-7l4-9h-6Z" fill="#FBBF24"/>';

    if ($wmoCode === 0) {
        return $svg($night ? $moon() : $sun('wx-a-glow-wrap'), $night ? 'wx-scene--night' : 'wx-scene--sunny');
    }
    if ($wmoCode === 1 || $wmoCode === 2) {
        $half = $night ? $moon() : '<g class="wx-a-rot" style="transform-origin:24px 24px"><circle cx="24" cy="24" r="10" fill="#FBBF24"/><path d="M24 6v5M24 37v5M6 24h5M37 24h5M11 11l3.5 3.5M33 33l3.5 3.5M37 11l-3.5 3.5M14.5 30.5L11 34" stroke="#FBBF24" stroke-width="2.6" stroke-linecap="round" stroke-opacity="0.8"/></g>';
        return $svg($half . $cloud('0', 'wx-a-drift'), 'wx-scene--partly');
    }
    if ($wmoCode === 3) {
        return $svg($cloud('0', 'wx-a-drift') . '<g class="wx-a-drift2">' . str_replace('#CBD5E1', '#94A3B8', $cloud('1')) . '</g>', 'wx-scene--overcast');
    }
    if ($wmoCode === 45 || $wmoCode === 48) {
        return $svg('<g class="wx-a-mist" stroke="#94A3B8" stroke-width="3.4" stroke-linecap="round"><path d="M12 28h40M18 38h34M12 48h30"/></g>', 'wx-scene--fog');
    }
    if ($wmoCode >= 51 && $wmoCode <= 57) {
        return $svg($cloud('0', 'wx-a-bob') . $rain(3, 1), 'wx-scene--drizzle');
    }
    if ($wmoCode >= 61 && $wmoCode <= 67) {
        $heavy = $wmoCode >= 65;
        return $svg($flash() . $cloud('0', 'wx-a-bob') . $rain($heavy ? 5 : 4, $heavy ? 1.6 : 1) . ($heavy ? $windStreaks() : ''), 'wx-scene--rain');
    }
    if ($wmoCode >= 80 && $wmoCode <= 82) {
        $heavy = $wmoCode === 82;
        return $svg($flash() . $cloud('0', 'wx-a-bob') . $rain($heavy ? 6 : 4, $heavy ? 1.7 : 1.2), 'wx-scene--showers');
    }
    if ($wmoCode >= 95) {
        return $svg($flash() . $cloud('0', 'wx-a-bob') . $rain(4, 1.5) . $bolt, 'wx-scene--thunder');
    }
    return $svg($cloud('0', 'wx-a-drift'), 'wx-scene--overcast');
}

/**
 * Hero temperature widget: big degrees Celsius + feels-like + condition scene.
 * Used by weather.php and the smart calendar's weather panel.
 */
function vayuma_wx_temp_widget(?float $tempC, ?float $feelsC, int $wmoCode, string $conditionLabel, bool $isNight = false, ?float $windKmh = null): string
{
    $h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $temp = $tempC !== null ? (string)(int)round($tempC) : '—';
    $feels = $feelsC !== null ? (string)(int)round($feelsC) : null;
    return '<div class="wx-anim-widget" role="img" aria-label="' . $h($conditionLabel . ', ' . $temp . ' degrees Celsius') . '">'
        . '<div class="wx-anim-widget__scene">' . vayuma_wx_dimensional_glyph($wmoCode, false, $isNight, $windKmh) . '</div>'
        . '<div class="wx-anim-widget__temp">' . $temp . '<span class="wx-anim-widget__unit">°C</span></div>'
        . '<div class="wx-anim-widget__meta"><strong>' . $h($conditionLabel) . '</strong>'
        . ($feels !== null && $feels !== $temp ? '<span>' . $h('Feels like ' . $feels . '°C') . '</span>' : '')
        . '</div></div>';
}
