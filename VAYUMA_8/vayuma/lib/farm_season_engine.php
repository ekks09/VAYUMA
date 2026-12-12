<?php
/**
 * VAYUMA — smart season engine (farmer-aware model).
 *
 * Ties farm logging to Kenyan planting and harvesting times using the KALRO
 * catalog, scores how well a farmer's timing fits their agro-ecological
 * zone, builds the long-season milestone path, scores the next best actions,
 * and infers a personal farmer profile from the journal + expenses. Every
 * number comes from lib/farm_data_analysis.php — this layer composes the
 * analysis model into decisions a farmer can act on.
 */

require_once __DIR__ . '/farm_data_analysis.php';

if (!function_exists('vayuma_se_aez_for_county')) {
    /**
     * Agro-ecological zone heuristic for Kenyan counties:
     * highland | midland | semi-arid | coastal.
     */
    function vayuma_se_aez_for_county(string $county): string
    {
        $county = strtolower(trim($county));
        $highland = ['nyeri', 'meru', 'embu', 'kirinyaga', 'muranga', 'kiambu', 'nyandarua', 'nakuru', 'uasin-gishu', 'uasin gishu', 'elgeyo-marakwet', 'nandi', 'bungoma', 'kakamega', 'kisii', 'nyamira', 'bomet', 'kericho', 'trans-nzoia', 'trans nzoia', 'machakos', 'makueni-lower'];
        $coastal = ['mombasa', 'kilifi', 'kwale', 'lamu', 'tana-river', 'tana river', 'kilindini'];
        $semiarid = ['kitui', 'machakos', 'makueni', 'kajiado', 'nairobi', 'garissa', 'wajir', 'mandera', 'marsabit', 'isiolo', 'samburu', 'west-pokot', 'west pokot', 'turkana', 'tharaka', 'tharaka-nithi', 'laikipia'];
        foreach ($coastal as $name) {
            if (str_contains($county, $name)) {
                return 'coastal';
            }
        }
        foreach ($semiarid as $name) {
            if (str_contains($county, $name)) {
                return 'semi-arid';
            }
        }
        foreach ($highland as $name) {
            if (str_contains($county, $name)) {
                return 'highland';
            }
        }
        return 'midland';
    }
}

if (!function_exists('vayuma_se_catalog')) {
    /** KALRO catalog rows (optionally for one crop). */
    function vayuma_se_catalog($conn, ?string $cropName = null): array
    {
        $rows = [];
        try {
            $sql = 'SELECT id, crop_name, variety_name, agro_zones, planting_start_month,
                           planting_end_month, days_to_maturity, harvest_start_month, harvest_end_month
                    FROM crop_catalog_kalro';
            $params = [];
            if ($cropName !== null && $cropName !== '') {
                $sql .= ' WHERE crop_name = ?';
                $params[] = $cropName;
            }
            $sql .= ' ORDER BY crop_name ASC, variety_name ASC';
            $stmt = $conn->prepare($sql);
            if ($stmt) {
                if ($params) {
                    $stmt->bind_param('s', ...$params);
                }
                $stmt->execute();
                $result = $stmt->get_result();
                while ($result && ($row = $result->fetch_assoc())) {
                    $rows[] = $row;
                }
                $stmt->close();
            }
        } catch (Throwable $e) {
            $rows = [];
        }
        return $rows;
    }
}

if (!function_exists('vayuma_se_crop_options')) {
    /** Distinct KALRO crop names — the single source of crop options. */
    function vayuma_se_crop_options($conn): array
    {
        $names = [];
        foreach (vayuma_se_catalog($conn) as $row) {
            $name = (string)($row['crop_name'] ?? '');
            if ($name !== '') {
                $names[$name] = $name;
            }
        }
        return array_values($names);
    }
}

if (!function_exists('vayuma_se_window_fit')) {
    /**
     * Planting-window advice for one KALRO variety in one zone at one date.
     * Returns: score 0-100, status (in_window|early|late|off_season),
     * and a short farmer-facing advice line.
     */
    function vayuma_se_window_fit(array $catalogRow, string $zone, string $date): array
    {
        $month = (int)date('n', strtotime($date));
        $zones = array_map('trim', explode(',', strtolower((string)($catalogRow['agro_zones'] ?? ''))));
        $zoneOk = in_array(strtolower($zone), $zones, true) || in_array('all', $zones, true);
        $score = vayuma_da_window_fit($month, (int)$catalogRow['planting_start_month'], (int)$catalogRow['planting_end_month']);
        $crop = (string)($catalogRow['crop_name'] ?? 'this crop');
        $variety = (string)($catalogRow['variety_name'] ?? '');
        if ($score >= 100 && $zoneOk) {
            $status = 'in_window';
            $advice = 'Right on time: ' . $crop . ' (' . $variety . ') can be planted now in your zone.';
        } elseif ($score >= 100 && !$zoneOk) {
            $status = 'off_season';
            $advice = 'Timing works but ' . $variety . ' suits other zones — pick a variety listed for your area or use irrigation.';
        } else {
            $windowLabel = date('M', mktime(0, 0, 0, (int)$catalogRow['planting_start_month'], 1)) . '-' . date('M', mktime(0, 0, 0, (int)$catalogRow['planting_end_month'], 1));
            if ($score >= 50) {
                $status = 'early';
                $advice = 'A bit early: the ' . $windowLabel . ' window for ' . $crop . ' is close — prepare land and stagger planting.';
            } else {
                $status = 'late';
                $advice = 'Outside the ' . $windowLabel . ' window for ' . $crop . ' — choose a fast-maturing variety or plan for the next window.';
            }
        }
        return ['score' => $score, 'status' => $status, 'advice' => $advice];
    }
}

if (!function_exists('vayuma_se_season_path')) {
    /**
     * Long-season milestone path for a crop plan. Input: planting date +
     * KALRO days_to_maturity. Output: milestones with dates, the current
     * milestone and progress % — the "long season ahead" view.
     */
    function vayuma_se_season_path(string $plantingDate, int $daysToMaturity, string $today): array
    {
        $plant = strtotime($plantingDate);
        if ($plant === false || $daysToMaturity <= 0) {
            return ['milestones' => [], 'current' => null, 'progress' => 0];
        }
        $days = $daysToMaturity;
        $marks = [
            ['key' => 'land_prep', 'label' => 'Land preparation', 'at' => -14],
            ['key' => 'planting', 'label' => 'Planting', 'at' => 0],
            ['key' => 'emergence', 'label' => 'Emergence', 'at' => (int)round($days * 0.08)],
            ['key' => 'topdress', 'label' => 'Top-dress window', 'at' => (int)round($days * 0.3)],
            ['key' => 'flowering', 'label' => 'Flowering', 'at' => (int)round($days * 0.55)],
            ['key' => 'grain_fill', 'label' => 'Grain fill', 'at' => (int)round($days * 0.75)],
            ['key' => 'harvest', 'label' => 'Harvest', 'at' => $days],
        ];
        $milestones = [];
        foreach ($marks as $mark) {
            $milestones[] = [
                'key' => $mark['key'],
                'label' => $mark['label'],
                'date' => date('Y-m-d', $plant + $mark['at'] * 86400),
            ];
        }
        $harvestDate = date('Y-m-d', $plant + $days * 86400);
        $current = null;
        foreach ($milestones as $milestone) {
            if (strtotime($milestone['date']) <= strtotime($today)) {
                $current = $milestone;
            }
        }
        return [
            'milestones' => $milestones,
            'current' => $current,
            'progress' => vayuma_da_progress($plantingDate, $harvestDate, $today),
        ];
    }
}

if (!function_exists('vayuma_se_journal_summary')) {
    /** Journal aggregates for one farm (counts + money by category). */
    function vayuma_se_journal_summary($conn, int $farmId): array
    {
        $out = ['entries' => 0, 'by_type' => [], 'money_by_category' => [], 'recent' => []];
        try {
            $stmt = $conn->prepare('SELECT entry_type, category, amount_kes, title, happened_on FROM farm_log_entries WHERE farm_id = ? ORDER BY happened_on DESC, id DESC LIMIT 200');
            if ($stmt) {
                $stmt->bind_param('i', $farmId);
                $stmt->execute();
                $result = $stmt->get_result();
                while ($result && ($row = $result->fetch_assoc())) {
                    $out['entries']++;
                    $t = (string)($row['entry_type'] ?? 'note');
                    $out['by_type'][$t] = ($out['by_type'][$t] ?? 0) + 1;
                    if ($row['amount_kes'] !== null && ($t === 'expense' || $t === 'income')) {
                        $c = (string)($row['category'] ?? 'other');
                        $out['money_by_category'][$c] = ($out['money_by_category'][$c] ?? 0.0) + (float)$row['amount_kes'];
                    }
                    if (count($out['recent']) < 5) {
                        $out['recent'][] = $row;
                    }
                }
                $stmt->close();
            }
        } catch (Throwable $e) {
            // journal may not exist yet — hub renders the empty state
        }
        return $out;
    }
}

if (!function_exists('vayuma_se_spending_insights')) {
    /** Spend analysis card: totals, per-acre, breakdown, trend, anomalies. */
    function vayuma_se_spending_insights($conn, int $farmId, ?float $acres = null): array
    {
        $monthly = [];
        $amounts = [];
        $byCategory = [];
        try {
            $stmt = $conn->prepare("SELECT amount_kes, category, happened_on FROM farm_log_entries WHERE farm_id = ? AND entry_type = 'expense' ORDER BY happened_on ASC");
            if ($stmt) {
                $stmt->bind_param('i', $farmId);
                $stmt->execute();
                $result = $stmt->get_result();
                while ($result && ($row = $result->fetch_assoc())) {
                    $amount = (float)($row['amount_kes'] ?? 0);
                    $amounts[] = $amount;
                    $c = (string)($row['category'] ?? 'other');
                    $byCategory[$c] = ($byCategory[$c] ?? 0.0) + $amount;
                    $monthly[] = ['date' => (string)$row['happened_on'], 'amount' => $amount];
                }
                $stmt->close();
            }
        } catch (Throwable $e) {
            // soft
        }
        $series = vayuma_da_monthly_series($monthly);
        return [
            'total' => array_sum($amounts),
            'mean' => vayuma_da_mean($amounts),
            'median' => vayuma_da_median($amounts),
            'per_acre' => vayuma_da_per_acre((float)array_sum($amounts), $acres),
            'breakdown' => vayuma_da_breakdown($byCategory),
            'monthly' => $series,
            'trend_slope' => vayuma_da_trend_slope(array_values($series)),
            'anomalies' => vayuma_da_anomaly_flags($amounts),
        ];
    }
}

if (!function_exists('vayuma_se_next_actions')) {
    /**
     * Scored next-best-action prompts: season stage + journal gaps. Each
     * prompt is [score, label, log_type] — the hub renders the top ones as
     * one-tap "log this" chips.
     */
    function vayuma_se_next_actions(array $path, array $summary, string $today): array
    {
        $prompts = [];
        $currentKey = (string)($path['current']['key'] ?? '');
        if ($currentKey === 'planting' || $currentKey === 'emergence') {
            $prompts[] = [95, 'Log planting activity for this season', 'activity'];
        }
        if ($currentKey === 'topdress') {
            $prompts[] = [92, 'Log fertilizer / top-dress application', 'input'];
        }
        if ($currentKey === 'flowering' || $currentKey === 'grain_fill') {
            $prompts[] = [80, 'Add a scouting note (pests, disease, rainfall)', 'note'];
        }
        if ($currentKey === 'harvest') {
            $prompts[] = [96, 'Log your harvest', 'harvest'];
        }
        $expenses = (int)($summary['by_type']['expense'] ?? 0);
        if ($expenses < 2) {
            $prompts[] = [70, 'Record money spent on inputs or labour', 'money'];
        }
        if ((int)($summary['entries'] ?? 0) === 0) {
            $prompts[] = [60, 'Start your season log with today\'s activity', 'activity'];
        }
        usort($prompts, static fn($a, $b) => $b[0] <=> $a[0]);
        return array_slice($prompts, 0, 4);
    }
}

if (!function_exists('vayuma_se_personal_profile')) {
    /**
     * Farmer-aware personal profile: what they grow (share of logged
     * activity), how they spend (mean/z behaviour) and how aligned their
     * season is — returned as plain-language guidance lines.
     */
    function vayuma_se_personal_profile(array $summary, array $spend, array $path): array
    {
        $lines = [];
        $types = $summary['by_type'] ?? [];
        arsort($types);
        $topType = $types ? (string)array_key_first($types) : '';
        if ($topType !== '') {
            $lines[] = 'You mostly log ' . $topType . ' entries — the hub keeps that flow one tap away.';
        }
        if (($spend['total'] ?? 0) > 0) {
            $lines[] = 'Spend so far KES ' . number_format((float)$spend['total']) . ' (KES ' . number_format((float)$spend['per_acre']) . ' per acre).';
            if ($spend['trend_slope'] > 0) {
                $lines[] = 'Monthly spending is rising — watch input costs against your target margin.';
            } elseif ($spend['trend_slope'] < 0) {
                $lines[] = 'Monthly spending is easing — good cost discipline.';
            }
            if (!empty($spend['anomalies'])) {
                $lines[] = 'One or more expenses look unusual versus your usual pattern — check them in the analysis card.';
            }
        }
        if (!empty($path['progress'])) {
            $lines[] = 'Your season is ' . (int)$path['progress'] . '% through — keep the log current to stay on the path.';
        }
        return $lines;
    }
}
