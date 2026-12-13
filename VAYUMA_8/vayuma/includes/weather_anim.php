<?php
/**
 * VAYUMA — animated weather scenes for farmers.
 *
 * One SVG scene per WMO condition (sunny, partly cloudy, overcast, fog,
 * drizzle, rain, snow, heavy rain, thunderstorms) with live CSS animations:
 * rotating sun rays around a glowing core, drifting clouds, visible falling
 * raindrops with ground splashes, drifting snowflakes, lightning flashes,
 * mist bands and wind streaks. Night variants (moon + stars) come from the
 * caller's sunrise/sunset. Pure SVG + CSS keyframes (components-weather.css)
 * — no images, no emoji.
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
        . '<circle class="wx-a-halo" cx="32" cy="32" r="17.5" fill="#FBBF24" opacity="0.18" style="transform-origin:32px 32px"/>'
        . '<circle class="wx-a-pulse" cx="32" cy="32" r="12.5" fill="#FBBF24" style="transform-origin:32px 32px"/>'
        . '<circle cx="32" cy="32" r="9" fill="#FCD34D"/>'
        . '<g stroke="#FBBF24" stroke-linecap="round" stroke-opacity="0.95">'
        . '<g stroke-width="3.2"><path d="M32 4.5v8M32 51.5v8M4.5 32h8M51.5 32h8"/></g>'
        . '<g stroke-width="2.4"><path d="M12.7 12.7l5.2 5.2M46.1 46.1l5.2 5.2M51.3 12.7l-5.2 5.2M17.9 46.1l-5.2 5.2"/></g>'
        . '<g stroke-width="1.8" stroke-opacity="0.7"><path d="M32 8v4M32 52v4M8 32h4M52 32h4M15.5 15.5l2.8 2.8M45.7 45.7l2.8 2.8M48.5 15.5l-2.8 2.8M18.3 45.7l-2.8 2.8"/></g>'
        . '</g></g>';
    $moon = static fn(): string => '<g class="wx-a-glow"><path d="M42 22a15 15 0 1 0 9 20 12 12 0 0 1-9-20Z" fill="#E2E8F0"/>'
        . '<g class="wx-a-twinkle" fill="#FBBF24"><circle cx="14" cy="14" r="1.8"/><circle cx="52" cy="12" r="1.4"/><circle cx="56" cy="42" r="1.6"/><circle cx="12" cy="46" r="1.2"/></g></g>';
    $cloud = static fn(string $y = '0', string $cls = 'wx-a-drift'): string => '<g class="' . $cls . '" style="animation-delay:' . (0.9 * ((int)($y !== '0'))) . 's">'
        . '<path d="M22 46h22a10 10 0 0 0 .9-19.95A13 13 0 0 0 21.5 23 11 11 0 0 0 22 46Z" fill="#CBD5E1"/></g>';
    /* Visible raindrops: thick streaks with staggered fall + a ground splash
       that echoes each drop's rhythm. */
    // $speed is a fractional animation factor (1.2 / 1.5 / 1.6 / 1.7 at the
    // call sites) — keep it float or PHP 8.1+ raises implicit-conversion
    // deprecations whenever a rain scene renders (2026-12-13 render-warning pin).
    $rain = static fn(int $n, float $speed = 1): string => (function () use ($n, $speed) {
        $out = '';
        for ($i = 0; $i < $n; $i++) {
            $x = 20 + $i * (28 / max(1, $n - 1));
            $delay = number_format(($i * 0.37) / $speed, 2, '.', '');
            $dur = number_format(1.1 / $speed, 2, '.', '');
            $out .= '<line class="wx-a-fall" style="animation-delay:' . $delay . 's;animation-duration:' . $dur . 's" x1="' . round($x, 1) . '" y1="45" x2="' . round($x - 1.5, 1) . '" y2="51" stroke="#60A5FA" stroke-width="2.8" stroke-linecap="round"/>';
            $out .= '<circle class="wx-a-splash" style="animation-delay:' . $delay . 's;animation-duration:' . $dur . 's" cx="' . round($x - 1.5, 1) . '" cy="53.5" r="2.2" fill="none" stroke="#60A5FA" stroke-width="1.6"/>';
        }
        return $out;
    })();
    /* Snow flurries for highland frost days (WMO 71-77, 85-86). */
    $snow = static fn(int $n = 6): string => (function () use ($n) {
        $out = '';
        for ($i = 0; $i < $n; $i++) {
            $x = 16 + $i * (32 / max(1, $n - 1));
            $r = 1.5 + (($i * 7) % 3) * 0.35;
            $delay = number_format($i * 0.42, 2, '.', '');
            $out .= '<circle class="wx-a-flake" style="animation-delay:' . $delay . 's" cx="' . round($x, 1) . '" cy="47" r="' . number_format($r, 2, '.', '') . '" fill="#E2E8F0"/>';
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
        $half = $night ? $moon() : '<g class="wx-a-rot" style="transform-origin:22px 22px"><circle class="wx-a-pulse" cx="22" cy="22" r="9" fill="#FBBF24" style="transform-origin:22px 22px"/><g stroke="#FBBF24" stroke-width="2.6" stroke-linecap="round"><path d="M22 6v6M22 32v6M6 22h6M32 22h6M10.7 10.7l4.2 4.2M29.1 29.1l4.2 4.2M33.3 10.7l-4.2 4.2M14.9 29.1l-4.2 4.2"/></g></g>';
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
    if (($wmoCode >= 71 && $wmoCode <= 77) || $wmoCode === 85 || $wmoCode === 86) {
        return $svg($cloud('0', 'wx-a-bob') . $snow(6), 'wx-scene--snow');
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
