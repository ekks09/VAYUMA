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
            $stmt = $conn->prepare("SELECT entry_type, category, amount_kes, title, happened_on FROM farm_log_entries WHERE farm_id = ? AND entry_type IN ('activity','harvest','livestock','input','note') AND LOWER(REPLACE(COALESCE(title, ''), ' ', '_')) NOT LIKE 'farm_location_updated%' AND LOWER(REPLACE(COALESCE(title, ''), ' ', '_')) NOT LIKE 'enterprise_added%' ORDER BY happened_on DESC, id DESC LIMIT 200");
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

/* =====================================================================
 * 2026-12-11 — Consolidated money intelligence + per-farmer experience.
 * ===================================================================== */

/**
 * ONE money report across ALL expenditure sources: the real expense
 * ledger (farm_expenses) + the smart log journal (farm_log_entries) +
 * recorded sales. Backed by the data-analysis model: breakdown, monthly
 * series, trend, forecast, anomalies, per-acre, and decision insights.
 * Fail-soft: missing tables degrade to zeroed facts, never fatal.
 */
function vayuma_se_money_report(mysqli $conn, int $userId, int $farmId = 0, ?float $acres = null, ?string $lang = null): array
{
    require_once __DIR__ . '/farm_data_analysis.php';
    require_once __DIR__ . '/farm_expenses.php';

    $expenseRows = [];   // [date, amount, category, title, source]
    $incomeRows = [];
    try {
        $summary = vayuma_expense_season_summary($conn, $userId, $farmId > 0 ? $farmId : null);
    } catch (Throwable $e) {
        $summary = null;
    }
    try {
        $sql = 'SELECT e.expense_date AS d, e.amount AS a, e.expense_category AS c, e.expense_name AS t
                FROM farm_expenses e
                WHERE e.user_id = ?' . ($farmId > 0 ? ' AND e.farm_id = ?' : '') . '
                ORDER BY e.expense_date ASC';
        $stmt = $conn->prepare($sql);
        if ($stmt) {
            if ($farmId > 0) {
                $stmt->bind_param('ii', $userId, $farmId);
            } else {
                $stmt->bind_param('i', $userId);
            }
            $stmt->execute();
            $result = $stmt->get_result();
            while ($result && ($row = $result->fetch_assoc())) {
                $expenseRows[] = ['d' => (string)$row['d'], 'a' => (float)$row['a'], 'c' => (string)($row['c'] ?? 'other'), 't' => (string)($row['t'] ?? ''), 'src' => 'ledger'];
            }
            $stmt->close();
        }
    } catch (Throwable $e) {
        error_log('VAYUMA money report ledger skipped.');
    }
    try {
        $sql = 'SELECT happened_on AS d, amount_kes AS a, category AS c, title AS t, entry_type
                FROM farm_log_entries
                WHERE user_id = ? AND entry_type IN (\'expense\',\'income\',\'harvest\')' . ($farmId > 0 ? ' AND farm_id = ?' : '') . '
                ORDER BY happened_on ASC';
        $stmt = $conn->prepare($sql);
        if ($stmt) {
            if ($farmId > 0) {
                $stmt->bind_param('ii', $userId, $farmId);
            } else {
                $stmt->bind_param('i', $userId);
            }
            $stmt->execute();
            $result = $stmt->get_result();
            while ($result && ($row = $result->fetch_assoc())) {
                $entry = ['d' => (string)$row['d'], 'a' => (float)($row['a'] ?? 0), 'c' => (string)($row['c'] ?? 'other'), 't' => (string)($row['t'] ?? ''), 'src' => 'journal'];
                if ((string)$row['entry_type'] === 'income') {
                    $incomeRows[] = $entry;
                } elseif ((string)$row['entry_type'] === 'expense') {
                    // Journal expense only counts when the amount is not
                    // already mirrored in the ledger (dedupe same-day+amount+title).
                    $dup = false;
                    foreach ($expenseRows as $er) {
                        if ($er['d'] === $entry['d'] && abs($er['a'] - $entry['a']) < 0.01 && $er['t'] === $entry['t']) {
                            $dup = true;
                            break;
                        }
                    }
                    if (!$dup) {
                        $expenseRows[] = $entry;
                    }
                } elseif ($entry['a'] > 0) {
                    $incomeRows[] = $entry; // harvest with a money value counts as income
                }
            }
            $stmt->close();
        }
    } catch (Throwable $e) {
        error_log('VAYUMA money report journal skipped.');
    }
    // The secondary cashflow view respects the ledger's explicit
    // availability flag (a query failure is not a real zero).
    $ledgerAvailable = is_array($summary) && array_key_exists('available', $summary) ? (bool)$summary['available'] : is_array($summary);
    // Recorded sales from the ledger summary (income side).
    $ledgerIncome = $ledgerAvailable && isset($summary['total_revenue']) ? (float)$summary['total_revenue'] : 0.0;
    $journalIncome = array_sum(array_column($incomeRows, 'a'));
    $income = $ledgerIncome + $journalIncome;

    $expense = array_sum(array_column($expenseRows, 'a'));
    if (is_array($summary) && isset($summary['total_expenses']) && count($expenseRows) === 0) {
        $expense = (float)$summary['total_expenses'];
    }
    $byCategory = [];
    $byMonth = [];
    foreach ($expenseRows as $row) {
        $cat = $row['c'] !== '' ? $row['c'] : 'other';
        $byCategory[$cat] = ($byCategory[$cat] ?? 0) + $row['a'];
        $month = substr($row['d'], 0, 7);
        if (preg_match('/^\d{4}-\d{2}$/', $month)) {
            $byMonth[$month] = ($byMonth[$month] ?? 0) + $row['a'];
        }
    }
    krsort($byCategory);
    arsort($byCategory);
    ksort($byMonth);
    $monthly = $byMonth;
    $series = array_values($monthly);
    $fc = vayuma_da_forecast($series, 1);
    $anoms = vayuma_da_anomaly_flags($expenseRows ? array_map(static fn($r) => ['date' => $r['d'], 'amount' => $r['a'], 'category' => $r['c']], $expenseRows) : []);
    $topCategory = $byCategory ? array_key_first($byCategory) : null;
    $total = $expense > 0 ? $expense : 1.0;
    $topShare = $topCategory !== null ? round($byCategory[$topCategory] / $total * 100, 1) : 0.0;

    $path = [];
    $progress = null;
    $daysToHarvest = null;
    $cropName = null;
    try {
        $stmt = $conn->prepare('SELECT crop_name, planting_date, days_to_maturity FROM farm_crops WHERE user_id = ?' . ($farmId > 0 ? ' AND farm_id = ?' : '') . ' AND (planting_date IS NOT NULL AND planting_date <> "") ORDER BY id ASC LIMIT 1');
        if ($stmt) {
            if ($farmId > 0) {
                $stmt->bind_param('ii', $userId, $farmId);
            } else {
                $stmt->bind_param('i', $userId);
            }
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result && ($row = $result->fetch_assoc())) {
                $cropName = (string)$row['crop_name'];
                $path = vayuma_se_season_path((string)$row['planting_date'], (int)$row['days_to_maturity'], date('Y-m-d'));
                $progress = $path['progress'] ?? null;
                foreach (($path['milestones'] ?? []) as $milestone) {
                    if (($milestone['key'] ?? '') === 'harvest' && ($milestone['date'] ?? '') !== '') {
                        $daysToHarvest = max(0, (int)floor((strtotime($milestone['date']) - time()) / 86400));
                    }
                }
            }
            $stmt->close();
        }
    } catch (Throwable $e) {
        // season link optional
    }

    $perAcre = $acres !== null && $acres > 0 ? round($expense / $acres, 2) : null;
    $insights = vayuma_da_insights([
        'spend_total' => $expense,
        'spend_trend' => $fc['slope'],
        'top_category' => $topCategory,
        'top_share' => $topShare,
        'anomalies' => $anoms,
        'net' => $income - $expense,
        'income' => $income,
        'forecast_next' => $fc['forecast'][0] ?? null,
        'season_progress' => $progress,
        'per_acre' => $perAcre,
        'days_to_harvest' => $daysToHarvest,
        'crop_name' => $cropName,
    ], $lang);

    return [
        'income' => $income,
        'expense' => $expense,
        'net' => $income - $expense,
        'by_category' => $byCategory,
        'monthly' => $monthly,
        'trend_slope' => $fc['slope'],
        'forecast_next' => $fc['forecast'][0] ?? null,
        'r2' => $fc['r2'],
        'anomalies' => $anoms,
        'per_acre' => $perAcre,
        'top_category' => $topCategory,
        'top_share' => $topShare,
        'insights' => $insights,
        'season_progress' => $progress,
        'days_to_harvest' => $daysToHarvest,
        'recent' => array_slice(array_merge($expenseRows, $incomeRows), -8),
    ];
}

/**
 * The farmer's own farming experience: one personalized digest built
 * from THEIR farm (county zone + Kenyan advisory), THEIR crops (KALRO
 * calendar stages), their money style, and their next best actions.
 */
function vayuma_se_experience(mysqli $conn, int $userId, int $farmId, ?string $county, array $crops, ?string $lang = null, ?string $farmerName = null): array
{
    require_once __DIR__ . '/farm_data_analysis.php';
    $sw = $lang === 'sw';
    $zone = vayuma_se_aez_for_county($county ?? '');
    $lines = [];
    $who = $farmerName !== null && trim($farmerName) !== '' ? trim($farmerName) : ($sw ? 'Mkulima' : 'Farmer');
    $month = (int)date('n');
    $zoneLabel = [
        'highland' => $sw ? 'maeneo ya juu' : 'highland',
        'highland-transitional' => $sw ? 'mpaka wa juu' : 'highland transitional',
        'semi-arid' => $sw ? 'nusu kame' : 'semi-arid',
        'midland' => $sw ? 'kati' : 'midland',
        'coastal' => $sw ? 'pwani' : 'coastal',
    ][$zone] ?? $zone;
    $lines[] = $sw
        ? $who . ', shamba lako liko kwenye eneo la ' . $zoneLabel . ($county !== null && trim($county) !== '' ? ' (' . trim($county) . ')' : '') . '.'
        : $who . ', your farm sits in the ' . $zoneLabel . ' zone' . ($county !== null && trim($county) !== '' ? ' (' . trim($county) . ')' : '') . '.';

    // Kenyan rains advisory for the current month.
    $advisory = '';
    if (in_array($month, [3, 4, 5], true)) {
        $advisory = $sw ? 'Msimu wa masika: wakati wa kupanda.' : 'Long rains season: prime planting time.';
    } elseif (in_array($month, [7, 8, 9], true)) {
        $advisory = $sw ? 'Msimu wa mavuno wa masika.' : 'Long-rains harvest window.';
    } elseif (in_array($month, [10, 11, 12], true)) {
        $advisory = $sw ? 'Msimu wa vuli: panda mapema.' : 'Short rains season: plant early in the window.';
    } else {
        $advisory = $sw ? 'Msimu kavu: panda mbegu za muda mfupi.' : 'Dry season: favour short-maturity varieties.';
    }
    $lines[] = $advisory;

    // Crop stage cards from THEIR crops + the KALRO catalog.
    $catalog = [];
    try {
        foreach (vayuma_se_catalog($conn) as $row) {
            $catalog[(string)$row['crop_name']][] = $row;
        }
    } catch (Throwable $e) {
        $catalog = [];
    }
    $cropCards = [];
    foreach ($crops as $crop) {
        $name = (string)($crop['crop_name'] ?? $crop['name'] ?? '');
        if ($name === '') {
            continue;
        }
        $planted = (string)($crop['planting_date'] ?? $crop['planted_on'] ?? '');
        $days = 120;
        foreach ($catalog[$name] ?? [] as $row) {
            $days = (int)$row['days_to_maturity'];
            break;
        }
        $card = [
            'name' => $name,
            'variety' => (string)($crop['variety'] ?? ''),
            'planted' => $planted,
            'stage' => '',
            'window' => null,
        ];
        if ($planted !== '') {
            $path = vayuma_se_season_path($planted, $days, date('Y-m-d'));
            $card['stage'] = (string)($path['current']['label'] ?? '');
            $card['progress'] = $path['progress'] ?? 0;
        }
        foreach ($catalog[$name] ?? [] as $row) {
            $card['window'] = vayuma_se_window_fit($row, $zone, date('Y-m-d'));
            break;
        }
        $cropCards[] = $card;
    }

    // Money style from the consolidated report.
    $money = vayuma_se_money_report($conn, $userId, $farmId, null, $lang);
    if (!empty($money['top_category'])) {
        $lines[] = $sw
            ? 'Mtindo wako wa matumizi: ' . ucfirst((string)$money['top_category']) . ' ni kikubwa zaidi (' . (float)$money['top_share'] . '% ya matumizi).'
            : 'Your money style: ' . ucfirst((string)$money['top_category']) . ' dominates your spend (' . (float)$money['top_share'] . '%).';
    }

    return [
        'zone' => $zone,
        'zone_label' => $zoneLabel,
        'county' => (string)($county ?? ''),
        'lines' => $lines,
        'crops' => $cropCards,
        'money' => $money,
    ];
}
