<?php
declare(strict_types=1);

namespace Vayuma\Services;

use mysqli;
use Throwable;

/**
 * Deterministic Agronomic Weather Briefing & Activity Advisory Engine (PHP 8.3).
 *
 * 1. Produces a concise 2-sentence crop-aware weather briefing + expandable
 *    agronomic breakdown grounded strictly in real Open-Meteo metrics and the
 *    farmer's registered crops.
 * 2. Compares forecast thresholds against upcoming `farm_calendar_events` (and
 *    legacy `farm_calendar_activities` fallback) to emit actionable advisories:
 *    - Spraying vs wind > 15 km/h or rain probability >= 55% / rain >= 2 mm
 *    - Fertilizing vs heavy rain >= 18 mm (nutrient leaching / runoff risk)
 *    - Irrigation vs incoming rain >= 10 mm (save water / skip cycle)
 *    - Heat / ET₀ spike (temp >= 31°C or ET₀ >= 5.2 mm/day)
 *    - Highland cold / frost stress (min temp <= 9°C)
 */
final class WeatherAdvisoryService
{
    private $conn;

    public function __construct($conn = null)
    {
        $this->conn = $conn;
    }

    /**
     * Build deterministic 2-sentence agronomic weather briefing + expanded guidance.
     *
     * @param array<string, mixed>       $weather Normalized payload from WeatherService
     * @param list<array<string, mixed>> $crops   Farm crops from WeatherRepository::getFarmCrops()
     * @return array{headline:string,summary:string,details:list<string>,spray_window:string,irrigation_demand:string,soil_zone:string}
     */
    public function buildAgronomicBriefing(array $weather, array $crops = []): array
    {
        $current = is_array($weather['current'] ?? null) ? $weather['current'] : [];
        $daily = is_array($weather['daily'] ?? null) ? $weather['daily'] : [];
        $d0 = is_array($daily[0] ?? null) ? $daily[0] : [];
        $d1 = is_array($daily[1] ?? null) ? $daily[1] : [];

        $cropNames = array_values(array_unique(array_filter(array_map(
            static fn(array $c): string => trim((string)($c['crop_name'] ?? '')),
            $crops
        ))));
        $cropPhrase = match (true) {
            count($cropNames) === 0 => 'your field blocks',
            count($cropNames) === 1 => $cropNames[0],
            count($cropNames) === 2 => $cropNames[0] . ' and ' . $cropNames[1],
            default => $cropNames[0] . ', ' . $cropNames[1] . ' and ' . (count($cropNames) - 2) . ' more enterprise' . (count($cropNames) > 3 ? 's' : ''),
        };

        $rainProb = is_numeric($d0['rain_prob_pct'] ?? null) ? (float)$d0['rain_prob_pct'] : null;
        $rainMm = is_numeric($d0['rain_mm'] ?? null) ? (float)$d0['rain_mm'] : null;
        $windKmh = is_numeric($current['wind_kmh'] ?? null)
            ? (float)$current['wind_kmh']
            : (is_numeric($d0['wind_max_kmh'] ?? null) ? (float)$d0['wind_max_kmh'] : null);
        $et0 = is_numeric($d0['et0_mm'] ?? null) ? (float)$d0['et0_mm'] : null;
        $tMax = is_numeric($d0['temp_max_c'] ?? null) ? (float)$d0['temp_max_c'] : null;
        $tMin = is_numeric($d0['temp_min_c'] ?? null) ? (float)$d0['temp_min_c'] : null;
        $soilTemp = is_numeric($current['soil_temp_0cm_c'] ?? null) ? (float)$current['soil_temp_0cm_c'] : null;
        $hasCoreForecast = $rainProb !== null && $rainMm !== null && $windKmh !== null && $tMax !== null;

        // Missing measurements are unknown, not zero; never label incomplete data favourable.
        $highWind = $windKmh !== null && $windKmh > 15.0;
        $wetRisk = ($rainProb !== null && $rainProb >= 55.0) || ($rainMm !== null && $rainMm >= 2.0);
        $hasRainInputs = $rainProb !== null || $rainMm !== null;
        $sprayWindow = match (true) {
            $highWind && $wetRisk => 'Unfavourable (wind & rain wash-off risk)',
            $highWind => 'Caution — drift risk (' . round($windKmh, 0) . ' km/h wind)',
            $wetRisk => 'Hold spraying — ' . ($rainProb !== null ? (int)round($rainProb) . '% rain chance' : round((float)$rainMm, 1) . ' mm forecast'),
            $windKmh === null || !$hasRainInputs => 'Forecast incomplete — verify local wind and rain before spraying',
            default => 'Favourable calm window',
        };

        // Irrigation demand label from FAO Penman-Monteith ET0
        $irrigationDemand = match (true) {
            $et0 === null => 'Monitor root-zone moisture',
            $et0 >= 5.5 => 'High demand (' . number_format($et0, 1) . ' mm/day ET₀)',
            $et0 >= 3.5 => 'Moderate demand (' . number_format($et0, 1) . ' mm/day ET₀)',
            default => 'Low demand (' . number_format($et0, 1) . ' mm/day ET₀)',
        };

        // Soil thermal zone
        $soilZone = match (true) {
            $soilTemp === null => 'Surface sensor unavailable',
            $soilTemp < 13.0 => 'Cool seedbed (< 13°C — slow germination)',
            $soilTemp <= 28.0 => 'Optimal germination zone (' . number_format($soilTemp, 1) . '°C)',
            $soilTemp <= 34.0 => 'Warm topsoil (' . number_format($soilTemp, 1) . '°C — mulch advised)',
            default => 'Hot surface (' . number_format($soilTemp, 1) . '°C — irrigate early)',
        };

        // Deterministic 2-sentence summary
        if ($rainMm !== null && $rainMm >= 15.0) {
            $rainProbabilityText = $rainProb !== null ? ' (' . (int)round($rainProb) . '% probability)' : '';
            $s1 = sprintf(
                'Heavy rainfall of %.1f mm%s is forecast today across %s.',
                $rainMm,
                $rainProbabilityText,
                $cropPhrase
            );
            $s2 = 'Postpone foliar spraying and top-dress fertilizer to prevent wash-off, and inspect field drainage channels before peak showers.';
            $headline = 'Wet-weather protection window';
        } elseif ($wetRisk) {
            $s1 = sprintf(
                'Scattered showers (%s%s) are expected today over %s.',
                $rainProb !== null ? (int)round($rainProb) . '% chance' : 'light rain',
                $rainMm !== null && $rainMm > 0 ? ', ~' . number_format($rainMm, 1) . ' mm' : '',
                $cropPhrase
            );
            $s2 = 'Complete weeding, scouting, or harvesting during dry morning hours and hold contact sprays until foliage dries.';
            $headline = 'Intermittent shower advisory';
        } elseif ($highWind) {
            $s1 = sprintf(
                'Winds near %d km/h over %s raise spray drift risk.',
                (int)round((float)$windKmh),
                $cropPhrase
            );
            $s2 = sprintf(
                'Delay agrochemical spraying until wind drops below 15 km/h%s.',
                $et0 !== null ? sprintf(' and budget %.1f mm/day crop water replacement', $et0) : ''
            );
            $headline = 'Elevated wind drift caution';
        } elseif ($tMax !== null && $tMax >= 31.0) {
            $s1 = sprintf(
                'Warm daytime highs of %d°C%s will elevate evapotranspiration across %s.',
                (int)round($tMax),
                $et0 !== null ? sprintf(' (%.1f mm/day ET₀)', $et0) : '',
                $cropPhrase
            );
            $s2 = 'Schedule drip or furrow irrigation for early morning or late afternoon and avoid midday transplanting.';
            $headline = 'High thermal & water demand';
        } elseif (!$hasCoreForecast) {
            $s1 = 'Some forecast inputs are unavailable for this farm, so a complete rain, wind and temperature assessment cannot be made.';
            $s2 = 'Use a local observation before spraying, irrigating or applying inputs; forecast completeness is shown separately from ground verification.';
            $headline = 'Forecast data incomplete';
        } else {
            $s1 = sprintf(
                'Balanced field conditions (%s%s) support active operations across %s.',
                $tMax !== null ? (int)round($tMax) . '°C high' : 'mild temperatures',
                $windKmh !== null ? ', ' . (int)round($windKmh) . ' km/h wind' : '',
                $cropPhrase
            );
            $s2 = sprintf(
                'Conditions are well suited for planting, scouting, foliar nutrition, and scheduled tasks%s.',
                ($d1 && is_numeric($d1['rain_prob_pct'] ?? null) && (float)$d1['rain_prob_pct'] >= 60.0)
                    ? ' ahead of tomorrow\'s ' . (int)round((float)$d1['rain_prob_pct']) . '% rain chance'
                    : ''
            );
            $headline = 'Optimal fieldwork window';
        }

        $details = [
            'Spray window: ' . $sprayWindow . ' (recommended wind < 15 km/h & rain probability < 55%).',
            'Crop water balance: ' . $irrigationDemand . ($rainMm !== null ? sprintf(' vs %.1f mm expected rainfall today.', $rainMm) : '.'),
            'Seedbed & topsoil: ' . $soilZone . ($tMin !== null ? sprintf(' · Overnight low %d°C.', (int)round($tMin)) : '.'),
        ];

        return [
            'headline' => $headline,
            'summary' => $s1 . ' ' . $s2,
            'details' => $details,
            'spray_window' => $sprayWindow,
            'irrigation_demand' => $irrigationDemand,
            'soil_zone' => $soilZone,
        ];
    }

    /**
     * Evaluate forecast thresholds against scheduled `farm_calendar_events` (next 5 days),
     * persist active rows in `farm_activity_recommendations` when DB is available,
     * and return structured advisories excluding dismissed items.
     *
     * @param array<string, mixed>       $weather
     * @param list<array<string, mixed>> $upcomingEvents
     * @return list<array<string, mixed>>
     */
    public function evaluateAdvisories(
        int $farmId,
        int $userId,
        array $weather,
        ?array $upcomingEvents = null
    ): array {
        $daily = is_array($weather['daily'] ?? null) ? $weather['daily'] : [];
        if ($daily === []) {
            return [];
        }

        $events = $upcomingEvents ?? $this->loadUpcomingTasks($farmId, $userId, 5);
        $dismissedKeys = $this->loadDismissedKeys($farmId, $userId);
        $fetchedAt = is_string($weather['fetched_at'] ?? null) ? $weather['fetched_at'] : gmdate('Y-m-d H:i:s');

        $byDate = [];
        foreach ($daily as $d) {
            if (isset($d['date']) && is_string($d['date'])) {
                $byDate[$d['date']] = $d;
            }
        }

        // Find next calm/dry date in the 7-day window for smart rescheduling suggestions
        $calmDryDates = [];
        foreach ($daily as $d) {
            $rProb = is_numeric($d['rain_prob_pct'] ?? null) ? (float)$d['rain_prob_pct'] : null;
            $rMm = is_numeric($d['rain_mm'] ?? null) ? (float)$d['rain_mm'] : null;
            $wMax = is_numeric($d['wind_max_kmh'] ?? null) ? (float)$d['wind_max_kmh'] : null;
            if ($rProb !== null && $rMm !== null && $wMax !== null
                && $rProb < 50.0 && $rMm < 3.0 && $wMax <= 16.0 && isset($d['date'])) {
                $calmDryDates[] = (string)$d['date'];
            }
        }

        $advisories = [];

        // 1. Task-linked advisories
        foreach ($events as $ev) {
            $evId = isset($ev['id']) ? (int)$ev['id'] : null;
            $evSource = (string)($ev['source'] ?? 'events');
            $evTitle = (string)($ev['title'] ?? 'Scheduled task');
            $evCat = strtolower((string)($ev['category'] ?? ''));
            $evDate = substr((string)($ev['start_at'] ?? $ev['scheduled_date'] ?? ''), 0, 10);
            if (!isset($byDate[$evDate])) {
                continue;
            }
            $day = $byDate[$evDate];
            $rainProb = is_numeric($day['rain_prob_pct'] ?? null) ? (float)$day['rain_prob_pct'] : null;
            $rainMm = is_numeric($day['rain_mm'] ?? null) ? (float)$day['rain_mm'] : null;
            $windMax = is_numeric($day['wind_max_kmh'] ?? null) ? (float)$day['wind_max_kmh'] : null;

            $nextGoodDate = $this->pickAlternativeDate($calmDryDates, $evDate);

            // Rule A: Spraying conflict with rain or high wind
            if (in_array($evCat, ['spraying', 'pest_disease'], true)
                && (($rainProb !== null && $rainProb >= 55.0)
                    || ($rainMm !== null && $rainMm >= 2.5)
                    || ($windMax !== null && $windMax > 15.0))) {
                $dedupe = sprintf('adv:spray:%d:%s:%s', $farmId, $evId ?? 0, $evDate);
                if (isset($dismissedKeys[$dedupe])) {
                    continue;
                }
                $reasons = [];
                if (($rainProb !== null && $rainProb >= 55.0) || ($rainMm !== null && $rainMm >= 2.5)) {
                    $rainText = $rainProb !== null ? (int)round($rainProb) . '% rain chance' : 'rainfall amount unavailable';
                    if ($rainMm !== null) $rainText .= ' (' . number_format($rainMm, 1) . ' mm)';
                    $reasons[] = $rainText;
                }
                if ($windMax !== null && $windMax > 15.0) {
                    $reasons[] = sprintf('%d km/h peak wind', (int)round($windMax));
                }
                $advisories[] = [
                    'dedupe_key' => $dedupe,
                    'rule_code' => 'spray_weather_conflict',
                    'severity' => (($rainProb ?? 0.0) >= 75.0 || ($windMax ?? 0.0) >= 22.0) ? 'high' : 'medium',
                    'title' => 'Delay foliar spray: "' . $evTitle . '"',
                    'advisory_text' => sprintf(
                        'Scheduled for %s, when Open-Meteo projects %s. Spraying under these conditions risks chemical wash-off or off-target wind drift.',
                        date('D j M', strtotime($evDate)),
                        implode(' and ', $reasons)
                    ),
                    'metric_summary' => implode(' · ', $reasons),
                    'recommended_action' => $nextGoodDate !== null
                        ? 'Reschedule to ' . date('D j M', strtotime($nextGoodDate))
                        : 'Move to a calm morning window',
                    'event_id' => $evSource === 'events' ? $evId : null,
                    'legacy_activity_id' => $evSource === 'legacy' ? $evId : null,
                    'event_title' => $evTitle,
                    'event_date' => $evDate,
                    'suggested_date' => $nextGoodDate ?? date('Y-m-d', strtotime($evDate . ' +1 day')),
                ];
            }

            // Rule B: Fertilizer leaching conflict with heavy downpour
            if (in_array($evCat, ['fertilizing', 'fertilisation'], true)
                && (($rainMm !== null && $rainMm >= 15.0) || ($rainProb !== null && $rainProb >= 80.0))) {
                $dedupe = sprintf('adv:fert:%d:%s:%s', $farmId, $evId ?? 0, $evDate);
                if (isset($dismissedKeys[$dedupe])) {
                    continue;
                }
                $fertMetrics = [];
                if ($rainMm !== null) $fertMetrics[] = number_format($rainMm, 1) . ' mm rainfall';
                if ($rainProb !== null) $fertMetrics[] = (int)round($rainProb) . '% chance';
                $advisories[] = [
                    'dedupe_key' => $dedupe,
                    'rule_code' => 'fertilizer_leaching_risk',
                    'severity' => ($rainMm !== null && $rainMm >= 25.0) ? 'critical' : 'high',
                    'title' => 'Nutrient runoff alert: "' . $evTitle . '"',
                    'advisory_text' => 'Rainfall (' . implode(', ', $fertMetrics) . ') is forecast on ' . date('D j M', strtotime($evDate)) . '. Applying top-dress fertilizer before heavy downpours can cause nitrogen leaching and surface runoff.',
                    'metric_summary' => implode(' · ', $fertMetrics),
                    'recommended_action' => 'Apply after peak rain subsides',
                    'event_id' => $evSource === 'events' ? $evId : null,
                    'legacy_activity_id' => $evSource === 'legacy' ? $evId : null,
                    'event_title' => $evTitle,
                    'event_date' => $evDate,
                    'suggested_date' => $nextGoodDate ?? date('Y-m-d', strtotime($evDate . ' +2 days')),
                ];
            }

            // Rule C: Irrigation water-saving opportunity
            if ($evCat === 'irrigation' && $rainMm !== null && $rainProb !== null
                && $rainMm >= 8.0 && $rainProb >= 65.0) {
                $dedupe = sprintf('adv:irrig:%d:%s:%s', $farmId, $evId ?? 0, $evDate);
                if (isset($dismissedKeys[$dedupe])) {
                    continue;
                }
                $advisories[] = [
                    'dedupe_key' => $dedupe,
                    'rule_code' => 'irrigation_rain_offset',
                    'severity' => 'low',
                    'title' => 'Natural rain can offset "' . $evTitle . '"',
                    'advisory_text' => sprintf(
                        '%.1f mm of rainfall (%d%% probability) is forecast on %s, sufficient to replenish topsoil moisture and save pumping/water costs.',
                        $rainMm,
                        (int)round($rainProb),
                        date('D j M', strtotime($evDate))
                    ),
                    'metric_summary' => sprintf('%.1f mm natural rain expected', $rainMm),
                    'recommended_action' => 'Defer irrigation & verify soil moisture',
                    'event_id' => $evSource === 'events' ? $evId : null,
                    'legacy_activity_id' => $evSource === 'legacy' ? $evId : null,
                    'event_title' => $evTitle,
                    'event_date' => $evDate,
                    'suggested_date' => date('Y-m-d', strtotime($evDate . ' +2 days')),
                ];
            }
        }

        // 2. Standalone severe meteorological advisories (next 72h) even without a conflicting task
        foreach (array_slice($daily, 0, 3) as $day) {
            $dDate = (string)($day['date'] ?? '');
            if ($dDate === '') {
                continue;
            }
            $rainMm = is_numeric($day['rain_mm'] ?? null) ? (float)$day['rain_mm'] : null;
            $tMin = is_numeric($day['temp_min_c'] ?? null) ? (float)$day['temp_min_c'] : null;
            $et0 = is_numeric($day['et0_mm'] ?? null) ? (float)$day['et0_mm'] : null;
            $tMax = is_numeric($day['temp_max_c'] ?? null) ? (float)$day['temp_max_c'] : null;

            if ($rainMm !== null && $rainMm >= 28.0) {
                $dedupe = sprintf('adv:deluge:%d:%s', $farmId, $dDate);
                if (!isset($dismissedKeys[$dedupe])) {
                    $advisories[] = [
                        'dedupe_key' => $dedupe,
                        'rule_code' => 'heavy_rainfall_drainage',
                        'severity' => 'critical',
                        'title' => 'Heavy downpour warning (' . number_format($rainMm, 1) . ' mm)',
                        'advisory_text' => sprintf(
                            'Intense rainfall of %.1f mm is projected on %s. Clear cut-off drains, stake tall crops, and protect harvested grain from moisture.',
                            $rainMm,
                            date('D j M', strtotime($dDate))
                        ),
                        'metric_summary' => sprintf('%.1f mm daily total', $rainMm),
                        'recommended_action' => 'Schedule drainage & store inspection',
                        'event_id' => null,
                        'legacy_activity_id' => null,
                        'event_title' => null,
                        'event_date' => $dDate,
                        'suggested_date' => $dDate,
                    ];
                }
            }

            if ($tMin !== null && $tMin <= 8.5) {
                $dedupe = sprintf('adv:cold:%d:%s', $farmId, $dDate);
                if (!isset($dismissedKeys[$dedupe])) {
                    $advisories[] = [
                        'dedupe_key' => $dedupe,
                        'rule_code' => 'chilling_night_stress',
                        'severity' => 'high',
                        'title' => 'Chilling night temperature (' . number_format($tMin, 1) . '°C)',
                        'advisory_text' => sprintf(
                            'Overnight minimum drops to %.1f°C on %s. Protect tender nurseries and avoid late-evening overhead watering.',
                            $tMin,
                            date('D j M', strtotime($dDate))
                        ),
                        'metric_summary' => sprintf('Low %.1f°C', $tMin),
                        'recommended_action' => 'Mulch & protect nursery beds',
                        'event_id' => null,
                        'legacy_activity_id' => null,
                        'event_title' => null,
                        'event_date' => $dDate,
                        'suggested_date' => $dDate,
                    ];
                }
            } elseif ($et0 !== null && $et0 >= 5.8 && ($tMax ?? 0) >= 31.0) {
                $dedupe = sprintf('adv:et0:%d:%s', $farmId, $dDate);
                if (!isset($dismissedKeys[$dedupe])) {
                    $advisories[] = [
                        'dedupe_key' => $dedupe,
                        'rule_code' => 'high_evapotranspiration_spike',
                        'severity' => 'medium',
                        'title' => 'Peak crop water loss (' . number_format($et0, 1) . ' mm/day ET₀)',
                        'advisory_text' => sprintf(
                            'High evapotranspiration (%.1f mm/day) with %d°C heat on %s will rapidly deplete root-zone moisture in shallow-rooted crops.',
                            $et0,
                            (int)round((float)$tMax),
                            date('D j M', strtotime($dDate))
                        ),
                        'metric_summary' => sprintf('ET₀ %.1f mm/d · %d°C', $et0, (int)round((float)$tMax)),
                        'recommended_action' => 'Irrigate at dawn & maintain mulch',
                        'event_id' => null,
                        'legacy_activity_id' => null,
                        'event_title' => null,
                        'event_date' => $dDate,
                        'suggested_date' => $dDate,
                    ];
                }
            }
        }

        // Persist active advisories to farm_activity_recommendations and attach DB IDs
        if ($this->conn !== null && $farmId > 0 && $userId > 0) {
            foreach ($advisories as &$adv) {
                $adv['id'] = $this->upsertRecommendation($farmId, $userId, $adv, $fetchedAt);
            }
            unset($adv);
        }

        return array_slice($advisories, 0, 8);
    }

    /**
     * Dismiss an advisory by ID or dedupe_key scoped strictly to $userId.
     */
    public function dismissAdvisory(int $userId, ?int $id = null, ?string $dedupeKey = null): bool
    {
        if ($this->conn === null || $userId < 1) {
            return false;
        }
        try {
            if ($id !== null && $id > 0) {
                $stmt = $this->conn->prepare(
                    'UPDATE farm_activity_recommendations
                     SET status = "dismissed"
                     WHERE id = ? AND user_id = ?'
                );
                if (!$stmt) {
                    return false;
                }
                $stmt->bind_param('ii', $id, $userId);
                $stmt->execute();
                $changed = $stmt->affected_rows >= 0;
                $stmt->close();
                return $changed;
            }
            if ($dedupeKey !== null && $dedupeKey !== '') {
                $stmt = $this->conn->prepare(
                    'UPDATE farm_activity_recommendations
                     SET status = "dismissed"
                     WHERE dedupe_key = ? AND user_id = ?'
                );
                if (!$stmt) {
                    return false;
                }
                $stmt->bind_param('si', $dedupeKey, $userId);
                $stmt->execute();
                $changed = $stmt->affected_rows >= 0;
                $stmt->close();
                return $changed;
            }
        } catch (Throwable $e) {
            return false;
        }
        return false;
    }

    /**
     * @param list<string> $candidates
     */
    private function pickAlternativeDate(array $candidates, string $conflictDate): ?string
    {
        foreach ($candidates as $cand) {
            if ($cand > $conflictDate) {
                return $cand;
            }
        }
        return null;
    }

    /**
     * Load upcoming non-completed tasks from both `farm_calendar_events` and `farm_calendar_activities`.
     *
     * @return list<array<string, mixed>>
     */
    private function loadUpcomingTasks(int $farmId, int $userId, int $horizonDays): array
    {
        if ($this->conn === null || $farmId < 1 || $userId < 1) {
            return [];
        }
        $today = date('Y-m-d');
        $endDate = date('Y-m-d', strtotime('+' . max(1, $horizonDays) . ' days'));
        $out = [];

        // Primary: new farm_calendar_events table
        try {
            $stmt = $this->conn->prepare(
                'SELECT id, title, category, start_at
                 FROM farm_calendar_events
                 WHERE farm_id = ? AND user_id = ?
                   AND status IN ("planned", "in_progress", "overdue")
                   AND is_cancelled_occurrence = 0
                   AND DATE(start_at) BETWEEN ? AND ?
                 ORDER BY start_at ASC
                 LIMIT 25'
            );
            if ($stmt) {
                $stmt->bind_param('iiss', $farmId, $userId, $today, $endDate);
                $stmt->execute();
                $res = $stmt->get_result();
                while ($r = $res->fetch_assoc()) {
                    $r['source'] = 'events';
                    $out[] = $r;
                }
                $stmt->close();
            }
        } catch (Throwable $e) {
            // Table may not exist yet
        }

        // Fallback/companion: legacy farm_calendar_activities not already mirrored
        try {
            $stmt = $this->conn->prepare(
                'SELECT id, title, activity_category AS category, scheduled_date AS start_at
                 FROM farm_calendar_activities
                 WHERE farm_id = ? AND user_id = ?
                   AND status IN ("scheduled", "due_soon", "due_today", "overdue", "rescheduled")
                   AND scheduled_date BETWEEN ? AND ?
                 ORDER BY scheduled_date ASC
                 LIMIT 20'
            );
            if ($stmt) {
                $stmt->bind_param('iiss', $farmId, $userId, $today, $endDate);
                $stmt->execute();
                $res = $stmt->get_result();
                while ($r = $res->fetch_assoc()) {
                    $r['source'] = 'legacy';
                    $out[] = $r;
                }
                $stmt->close();
            }
        } catch (Throwable $e) {
            // Ignore if absent
        }

        return $out;
    }

    /**
     * @return array<string, bool>
     */
    private function loadDismissedKeys(int $farmId, int $userId): array
    {
        if ($this->conn === null || $farmId < 1 || $userId < 1) {
            return [];
        }
        $map = [];
        try {
            $stmt = $this->conn->prepare(
                'SELECT dedupe_key
                 FROM farm_activity_recommendations
                 WHERE farm_id = ? AND user_id = ? AND status IN ("dismissed", "rescheduled")'
            );
            if ($stmt) {
                $stmt->bind_param('ii', $farmId, $userId);
                $stmt->execute();
                $res = $stmt->get_result();
                while ($row = $res->fetch_assoc()) {
                    $map[(string)$row['dedupe_key']] = true;
                }
                $stmt->close();
            }
        } catch (Throwable $e) {
            return [];
        }
        return $map;
    }

    /**
     * @param array<string, mixed> $adv
     */
    private function upsertRecommendation(int $farmId, int $userId, array $adv, string $fetchedAt): ?int
    {
        if ($this->conn === null) {
            return null;
        }
        try {
            $eventId = isset($adv['event_id']) && is_int($adv['event_id']) ? $adv['event_id'] : null;
            $ruleCode = (string)$adv['rule_code'];
            $severity = (string)$adv['severity'];
            $title = mb_substr((string)$adv['title'], 0, 200);
            $text = mb_substr((string)$adv['advisory_text'], 0, 800);
            $action = mb_substr((string)($adv['recommended_action'] ?? ''), 0, 160);
            $metric = mb_substr((string)($adv['metric_summary'] ?? ''), 0, 160);
            $sugDate = isset($adv['suggested_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$adv['suggested_date'])
                ? (string)$adv['suggested_date']
                : null;
            $dedupe = (string)$adv['dedupe_key'];
            $expiresAt = gmdate('Y-m-d H:i:s', time() + 3 * 86400);

            $stmt = $this->conn->prepare(
                'INSERT INTO farm_activity_recommendations
                    (farm_id, user_id, event_id, rule_code, severity, title, advisory_text,
                     recommended_action, metric_summary, suggested_date, status, dedupe_key,
                     forecast_fetched_at, expires_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "active", ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    severity = VALUES(severity),
                    title = VALUES(title),
                    advisory_text = VALUES(advisory_text),
                    recommended_action = VALUES(recommended_action),
                    metric_summary = VALUES(metric_summary),
                    suggested_date = VALUES(suggested_date),
                    forecast_fetched_at = VALUES(forecast_fetched_at),
                    expires_at = VALUES(expires_at)'
            );
            if (!$stmt) {
                return null;
            }
            $stmt->bind_param(
                'iiissssssssss',
                $farmId,
                $userId,
                $eventId,
                $ruleCode,
                $severity,
                $title,
                $text,
                $action,
                $metric,
                $sugDate,
                $dedupe,
                $fetchedAt,
                $expiresAt
            );
            $stmt->execute();
            $insertId = (int)$stmt->insert_id;
            $stmt->close();

            if ($insertId > 0) {
                return $insertId;
            }

            $lookup = $this->conn->prepare(
                'SELECT id FROM farm_activity_recommendations WHERE dedupe_key = ? AND user_id = ? LIMIT 1'
            );
            if ($lookup) {
                $lookup->bind_param('si', $dedupe, $userId);
                $lookup->execute();
                $row = $lookup->get_result()->fetch_assoc();
                $lookup->close();
                return isset($row['id']) ? (int)$row['id'] : null;
            }
        } catch (Throwable $e) {
            return null;
        }
        return null;
    }
}
