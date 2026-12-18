<?php
/**
 * VAYUMA — Weather condition classifier with trace-rain deadband.
 *
 * Eliminates false "Light drizzle" / raining states caused by sub-trace
 * Open-Meteo model precipitation (0.1–0.6 mm) that appears every hour in
 * Kabete / Ndumbuini with high evening humidity (74–90%).
 *
 * Classification rules:
 *   - precip_mm < 0.25 && precip_prob < 60 && WMO drizzle code
 *       → 'Mostly cloudy (trace risk)' — NOT "Light drizzle"
 *   - 0.25 <= precip_mm < 1.0                                      → 'Light drizzle (modeled)'
 *   - precip_mm >= 1.0                                             → 'Rain expected'
 *   - ground verified && precip_mm >= 0.25                         → 'Raining now'
 *   - WMO 0 → 'Clear'; 1,2 → 'Partly cloudy'; 3 → 'Overcast'; fallback → 'Dry / cloudy'
 *
 * Agronomic advisories stay independent:
 *   - Spray drift: wind_gusts >= 35 km/h or wind_speed >= 18 km/h
 *   - Soil mulch: soil_temp_0c >= 30.0 °C
 */

declare(strict_types=1);

// WMO codes that indicate drizzle/light-rain but are often trace-only in model output.
const VAYUMA_WX_DRIZZLE_CODES = [51, 53, 55, 56, 57, 61];

const VAYUMA_WX_TRACE_MM = 0.25;
const VAYUMA_WX_LIGHT_DRIZZLE_MM = 1.0;
const VAYUMA_WX_PROB_THRESHOLD = 60;
const VAYUMA_WX_DRIFT_WIND_GUSTS = 35;   // km/h
const VAYUMA_WX_DRIFT_WIND_SPEED = 18;   // km/h
const VAYUMA_WX_SOIL_MULCH_TEMP = 30.0;  // °C

/**
 * Classify a weather slot into a deterministic label + advisory state.
 *
 * @return array{
 *   label: string,
 *   badge_tone: 'dry'|'caution'|'wet',
 *   is_raining_now: bool,
 *   reason: string,
 *   advisory: array{drift_risk: bool, soil_mulch_warning: bool}
 * }
 */
function vayuma_classify_weather(
    int $code,
    float $precipMm,
    int $precipProb,
    ?float $windSpeedKmh = null,
    ?float $windGustsKmh = null,
    ?float $soilTempC = null,
    bool $groundVerified = false
): array {
    $driftRisk = false;
    $soilMulchWarning = false;

    if ($windGustsKmh !== null && $windGustsKmh >= VAYUMA_WX_DRIFT_WIND_GUSTS) {
        $driftRisk = true;
    } elseif ($windSpeedKmh !== null && $windSpeedKmh >= VAYUMA_WX_DRIFT_WIND_SPEED) {
        $driftRisk = true;
    }

    if ($soilTempC !== null && $soilTempC >= VAYUMA_WX_SOIL_MULCH_TEMP) {
        $soilMulchWarning = true;
    }

    $isRainingNow = false;
    $reason = '';
    $badgeTone = 'dry';
    $label = 'Dry / cloudy';

    // Ground-verified rain always wins — farmer confirmed it on the ground.
    if ($groundVerified && $precipMm >= VAYUMA_WX_TRACE_MM) {
        $label = 'Raining now';
        $badgeTone = 'wet';
        $isRainingNow = true;
        $reason = 'Ground-verified rain at ' . number_format($precipMm, 2) . ' mm';
    }
    // Trace deadband: sub-threshold model drizzle on drizzle/light-rain codes
    // with low probability → NOT "Light drizzle".
    elseif ($precipMm < VAYUMA_WX_TRACE_MM
        && $precipProb < VAYUMA_WX_PROB_THRESHOLD
        && in_array($code, VAYUMA_WX_DRIZZLE_CODES, true)
    ) {
        $label = 'Mostly cloudy (trace risk)';
        $badgeTone = 'dry';
        $isRainingNow = false;
        $reason = 'Trace model precip ' . number_format($precipMm, 2)
            . ' mm, prob ' . $precipProb . '% — below deadband';
    }
    // Modeled light drizzle (above trace, below 1 mm).
    elseif ($precipMm >= VAYUMA_WX_TRACE_MM && $precipMm < VAYUMA_WX_LIGHT_DRIZZLE_MM) {
        $label = 'Light drizzle (modeled)';
        $badgeTone = 'caution';
        $isRainingNow = false;
        $reason = 'Modeled precip ' . number_format($precipMm, 2) . ' mm';
    }
    // Rain expected (>= 1 mm).
    elseif ($precipMm >= VAYUMA_WX_LIGHT_DRIZZLE_MM) {
        $label = 'Rain expected';
        $badgeTone = 'wet';
        $isRainingNow = false;
        $reason = 'Expected precip ' . number_format($precipMm, 2) . ' mm';
    }
    // WMO code mapping for dry / no-precip conditions.
    else {
        switch ($code) {
            case 0:
                $label = 'Clear';
                $badgeTone = 'dry';
                $reason = 'Clear sky';
                break;
            case 1:
            case 2:
                $label = 'Partly cloudy';
                $badgeTone = 'dry';
                $reason = 'Partly cloudy';
                break;
            case 3:
                $label = 'Overcast';
                $badgeTone = 'dry';
                $reason = 'Overcast';
                break;
            case 45:
            case 48:
                $label = 'Fog';
                $badgeTone = 'caution';
                $reason = 'Reduced visibility';
                break;
            default:
                $label = 'Dry / cloudy';
                $badgeTone = 'dry';
                $reason = 'No significant precipitation';
                break;
        }
    }

    return [
        'label' => $label,
        'badge_tone' => $badgeTone,
        'is_raining_now' => $isRainingNow,
        'reason' => $reason,
        'advisory' => [
            'drift_risk' => $driftRisk,
            'soil_mulch_warning' => $soilMulchWarning,
        ],
    ];
}

/**
 * Translate a classifier label into Kiswahili.
 */
function vayuma_classify_weather_sw(string $label): string
{
    $map = [
        'Raining now' => 'Inalia sasa',
        'Rain expected' => 'Inategemea mvua',
        'Light drizzle (modeled)' => 'Mvumu (inanunuliwa)',
        'Mostly cloudy (trace risk)' => 'Ingawaova (hatua ya chungu)',
        'Clear' => 'Saafi',
        'Partly cloudy' => 'Ingawaova kidogo',
        'Overcast' => 'Ingawaova',
        'Fog' => 'Unga',
        'Dry / cloudy' => 'Shahi / ingawaova',
    ];
    return $map[$label] ?? $label;
}

/**
 * Translate an advisory label into Kiswahili.
 */
function vayuma_classify_advisory_sw(string $type): string
{
    return $type === 'drift_risk'
        ? 'Hatari ya kupigwa na pepe (wind drift)'
        : ($type === 'soil_mulch_warning'
            ? 'Jua joto juu — tumia mulchi (soil heat — mulch)'
            : $type);
}
