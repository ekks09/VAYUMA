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
 *   - a recent farmer report of rain                              → 'Raining now'
 *   - missing model precipitation remains unknown (never cast to 0)
 *   - WMO 0 → 'Clear'; 1,2 → 'Partly cloudy'; 3 → 'Overcast'; fallback → 'Dry / cloudy'
 *
 * Agronomic advisories stay independent:
 *   - Spray drift: wind_gusts >= 35 km/h or wind_speed >= 18 km/h
 *   - Soil mulch: soil_temp_0c >= 30.0 °C
 */

declare(strict_types=1);

// WMO codes that indicate drizzle/light-rain but are often trace-only in model output.
const VAYUMA_WX_DRIZZLE_CODES = [51, 53, 55, 56, 57, 61, 63, 65, 66, 67, 80, 81, 82, 95, 96, 99];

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
 *   ground_verified: bool,
 *   advisory: array{drift_risk: bool, soil_mulch_warning: bool}
 * }
 */
function vayuma_classify_weather(
    int $code,
    ?float $precipMm,
    int $precipProb,
    ?float $windSpeedKmh = null,
    ?float $windGustsKmh = null,
    ?float $soilTempC = null,
    bool $groundVerified = false,
    ?bool $groundRainObserved = null
): array {
    if ($precipMm !== null && (!is_finite($precipMm) || $precipMm < 0.0)) {
        $precipMm = null;
    }
    $precipProb = max(0, min(100, $precipProb));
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

    // A fresh farmer observation is current ground truth, independent of a model amount.
    if ($groundVerified && $groundRainObserved === true) {
        $label = 'Raining now';
        $badgeTone = 'wet';
        $isRainingNow = true;
        $reason = 'Rain reported by a farmer at this farm';
    }
    // Backward-compatible verified-measurement callers may supply an amount without a boolean report.
    elseif ($groundVerified && $groundRainObserved === null && $precipMm !== null && $precipMm >= VAYUMA_WX_TRACE_MM) {
        $label = 'Raining now';
        $badgeTone = 'wet';
        $isRainingNow = true;
        $reason = 'Ground-verified rain at ' . number_format($precipMm, 2) . ' mm';
    }
    // A confirmed dry observation takes precedence over model-only current rain codes.
    elseif ($groundVerified && $groundRainObserved === false) {
        $label = 'No rain observed';
        $badgeTone = 'dry';
        $reason = 'Recent farmer observation: no rain at this farm';
    }
    // Trace deadband applies only when the provider actually supplied an amount.
    elseif ($precipMm !== null && $precipMm < VAYUMA_WX_TRACE_MM
        && $precipProb < VAYUMA_WX_PROB_THRESHOLD
        && in_array($code, VAYUMA_WX_DRIZZLE_CODES, true)
    ) {
        $label = 'Mostly cloudy (trace risk)';
        $badgeTone = 'dry';
        $reason = 'Trace model precip ' . number_format($precipMm, 2)
            . ' mm, prob ' . $precipProb . '% — below deadband';
    }
    // Missing precipitation is unknown; use the weather code/probability as forecast context only.
    elseif ($precipMm === null && (in_array($code, VAYUMA_WX_DRIZZLE_CODES, true) || $precipProb >= VAYUMA_WX_PROB_THRESHOLD)) {
        $label = $precipProb >= VAYUMA_WX_PROB_THRESHOLD ? 'Rain likely (modeled)' : 'Precipitation possible (modeled)';
        $badgeTone = $precipProb >= VAYUMA_WX_PROB_THRESHOLD ? 'wet' : 'caution';
        $reason = 'Precipitation amount unavailable; forecast probability ' . $precipProb . '%';
    }
    // Modeled light drizzle (above trace, below 1 mm).
    elseif ($precipMm !== null && $precipMm >= VAYUMA_WX_TRACE_MM && $precipMm < VAYUMA_WX_LIGHT_DRIZZLE_MM) {
        $label = 'Light drizzle (modeled)';
        $badgeTone = 'caution';
        $isRainingNow = false;
        $reason = 'Modeled precip ' . number_format($precipMm, 2) . ' mm';
    }
    // Rain expected (>= 1 mm).
    elseif ($precipMm !== null && $precipMm >= VAYUMA_WX_LIGHT_DRIZZLE_MM) {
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
        'ground_verified' => $groundVerified,
        'ground_rain_observed' => $groundRainObserved,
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
        'Raining now' => 'Mvua inanyesha sasa',
        'No rain observed' => 'Hakuna mvua iliyoonekana',
        'Rain expected' => 'Mvua inatarajiwa',
        'Rain likely (modeled)' => 'Mvua ina uwezekano mkubwa (utabiri)',
        'Precipitation possible (modeled)' => 'Mvua inawezekana (utabiri)',
        'Light drizzle (modeled)' => 'Manyunyu mepesi (utabiri)',
        'Mostly cloudy (trace risk)' => 'Mawingu mengi (hatari ya manyunyu hafifu)',
        'Clear' => 'Anga safi',
        'Partly cloudy' => 'Mawingu kiasi',
        'Overcast' => 'Mawingu mazito',
        'Fog' => 'Ukungu',
        'Dry / cloudy' => 'Kavu / mawingu',
    ];
    return $map[$label] ?? $label;
}

/**
 * Translate an advisory label into Kiswahili.
 */
function vayuma_classify_advisory_sw(string $type): string
{
    return $type === 'drift_risk'
        ? 'Hatari ya dawa kupeperushwa na upepo'
        : ($type === 'soil_mulch_warning'
            ? 'Joto la udongo ni juu — tandaza matandazo'
            : $type);
}
