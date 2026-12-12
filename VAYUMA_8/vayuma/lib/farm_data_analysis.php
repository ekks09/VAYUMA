<?php
/**
 * VAYUMA — farm data analysis model and methods.
 *
 * The analytical backbone of the smart farm log: descriptive statistics,
 * least-squares trends, category breakdowns, monthly series, z-score anomaly
 * detection, calendar-window fit scoring, per-acre ratios and interval
 * progress. Pure functions — no database, no output — so every method is
 * testable and reusable by the season engine, the log hub and the
 * intelligence adapters.
 */

if (!function_exists('vayuma_da_mean')) {
    /** Arithmetic mean of a numeric list (null/empty -> 0.0). */
    function vayuma_da_mean(array $values): float
    {
        $values = array_values(array_filter($values, 'is_numeric'));
        if (!$values) {
            return 0.0;
        }
        return array_sum($values) / count($values);
    }
}

if (!function_exists('vayuma_da_median')) {
    /** Median of a numeric list (robust to spend outliers). */
    function vayuma_da_median(array $values): float
    {
        $values = array_values(array_filter($values, 'is_numeric'));
        sort($values);
        $n = count($values);
        if ($n === 0) {
            return 0.0;
        }
        $mid = intdiv($n, 2);
        return ($n % 2 === 1) ? (float)$values[$mid] : (float)(($values[$mid - 1] + $values[$mid]) / 2);
    }
}

if (!function_exists('vayuma_da_stddev')) {
    /** Population standard deviation. */
    function vayuma_da_stddev(array $values): float
    {
        $values = array_values(array_filter($values, 'is_numeric'));
        $n = count($values);
        if ($n < 2) {
            return 0.0;
        }
        $mean = vayuma_da_mean($values);
        $acc = 0.0;
        foreach ($values as $v) {
            $acc += ((float)$v - $mean) ** 2;
        }
        return sqrt($acc / $n);
    }
}

if (!function_exists('vayuma_da_trend_slope')) {
    /**
     * Ordinary least squares slope of y over x. Positive slope = rising
     * (spend or activity accelerating), negative = easing. x is the index
     * when null (even spacing).
     */
    function vayuma_da_trend_slope(array $ys, ?array $xs = null): float
    {
        $ys = array_values(array_filter($ys, 'is_numeric'));
        $n = count($ys);
        if ($n < 2) {
            return 0.0;
        }
        $xs = $xs === null ? range(0, $n - 1) : array_values($xs);
        $sumX = 0.0; $sumY = 0.0; $sumXY = 0.0; $sumXX = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $x = (float)$xs[$i];
            $y = (float)$ys[$i];
            $sumX += $x; $sumY += $y;
            $sumXY += $x * $y;
            $sumXX += $x * $x;
        }
        $den = $n * $sumXX - $sumX * $sumX;
        if (abs($den) < 1e-9) {
            return 0.0;
        }
        return ($n * $sumXY - $sumX * $sumY) / $den;
    }
}

if (!function_exists('vayuma_da_breakdown')) {
    /**
     * Category totals with share percentages.
     * Input: ['seed' => 1200.0, 'labour' => 3000.0]; Output rows sorted by
     * total descending: [['category','total','share']...] with share in %.
     */
    function vayuma_da_breakdown(array $totalsByCategory): array
    {
        $rows = [];
        $grand = 0.0;
        foreach ($totalsByCategory as $category => $total) {
            $grand += (float)$total;
        }
        foreach ($totalsByCategory as $category => $total) {
            $rows[] = [
                'category' => (string)$category,
                'total' => (float)$total,
                'share' => $grand > 0 ? round(((float)$total / $grand) * 100, 1) : 0.0,
            ];
        }
        usort($rows, static fn($a, $b) => $b['total'] <=> $a['total']);
        return $rows;
    }
}

if (!function_exists('vayuma_da_monthly_series')) {
    /**
     * Bucket dated amounts into YYYY-MM series (sorted). Input rows need
     * 'ym' (YYYY-MM) or 'date' (YYYY-MM-DD) plus 'amount'.
     */
    function vayuma_da_monthly_series(array $rows): array
    {
        $series = [];
        foreach ($rows as $row) {
            $ym = (string)($row['ym'] ?? '');
            if ($ym === '' && !empty($row['date'])) {
                $ym = substr((string)$row['date'], 0, 7);
            }
            if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
                continue;
            }
            if (!isset($series[$ym])) {
                $series[$ym] = 0.0;
            }
            $series[$ym] += (float)($row['amount'] ?? 0);
        }
        ksort($series);
        return $series;
    }
}

if (!function_exists('vayuma_da_anomaly_flags')) {
    /**
     * z-score anomaly flags: values further than $sigmaZ standard deviations
     * from the mean are unusual. Returns [['value','z']...] for flagged items.
     */
    function vayuma_da_anomaly_flags(array $values, float $sigmaZ = 1.5): array
    {
        $values = array_values(array_filter($values, 'is_numeric'));
        if (count($values) < 3) {
            return [];
        }
        $mean = vayuma_da_mean($values);
        $sd = vayuma_da_stddev($values);
        if ($sd <= 0.0) {
            return [];
        }
        $flags = [];
        foreach ($values as $v) {
            $z = ((float)$v - $mean) / $sd;
            if (abs($z) > $sigmaZ) {
                $flags[] = ['value' => (float)$v, 'z' => round($z, 2)];
            }
        }
        return $flags;
    }
}

if (!function_exists('vayuma_da_window_fit')) {
    /**
     * Calendar-window fit score 0-100. $month is 1-12 (or a date). The
     * window may wrap the year (e.g. Nov-Feb). 100 = inside the window,
     * falling linearly to 0 at three months outside it.
     */
    function vayuma_da_window_fit(int $month, int $windowStart, int $windowEnd): int
    {
        $month = max(1, min(12, $month));
        $windowStart = max(1, min(12, $windowStart));
        $windowEnd = max(1, min(12, $windowEnd));
        $inWindow = ($windowStart <= $windowEnd)
            ? ($month >= $windowStart && $month <= $windowEnd)
            : ($month >= $windowStart || $month <= $windowEnd);
        if ($inWindow) {
            return 100;
        }
        // distance in months to the nearest window edge (cyclic)
        $distances = [];
        foreach ([$windowStart, $windowEnd] as $edge) {
            $d = abs($month - $edge);
            $distances[] = min($d, 12 - $d);
        }
        $distance = min($distances);
        return max(0, 100 - (int)(($distance / 3) * 100));
    }
}

if (!function_exists('vayuma_da_per_acre')) {
    /** Ratio estimator: total / acres (safe on zero acres). */
    function vayuma_da_per_acre(float $total, ?float $acres): float
    {
        if ($acres === null || $acres <= 0) {
            return 0.0;
        }
        return round($total / $acres, 2);
    }
}

if (!function_exists('vayuma_da_progress')) {
    /** Interval progress % (0-100) of $today between $start and $end. */
    function vayuma_da_progress(string $start, string $end, string $today): int
    {
        $s = strtotime($start);
        $e = strtotime($end);
        $t = strtotime($today);
        if ($s === false || $e === false || $t === false || $e <= $s) {
            return 0;
        }
        if ($t <= $s) {
            return 0;
        }
        if ($t >= $e) {
            return 100;
        }
        return (int)round((($t - $s) / ($e - $s)) * 100);
    }
}

/* =====================================================================
 * 2026-12-11 — Enhanced decision-intelligence layer (user request:
 * "better enhanced Data Analysis model for better informed decision
 * making with intelligence"). Builds on the primitives above.
 * ===================================================================== */

/**
 * Linear (OLS) forecast: project the next `$periods` points of a series.
 * Returns ['slope', 'intercept', 'forecast' => [y...]]. Honest about
 * confidence: callers surface r2 alongside the projection.
 */
function vayuma_da_forecast(array $ys, int $periods = 3): array
{
    $ys = array_values(array_filter($ys, 'is_numeric'));
    $n = count($ys);
    if ($n < 2) {
        return ['slope' => null, 'intercept' => null, 'forecast' => [], 'r2' => null];
    }
    $xs = range(0, $n - 1);
    $result = vayuma_da_trend_slope($xs, $ys);
    $slope = $result['slope'];
    $intercept = $result['intercept'];
    if ($slope === null) {
        return ['slope' => null, 'intercept' => null, 'forecast' => [], 'r2' => null];
    }
    // r2 (coefficient of determination)
    $meanY = vayuma_da_mean($ys);
    $ssTot = 0.0;
    $ssRes = 0.0;
    foreach ($ys as $i => $y) {
        $fit = $intercept + $slope * $i;
        $ssTot += ((float)$y - $meanY) ** 2;
        $ssRes += ((float)$y - $fit) ** 2;
    }
    $r2 = $ssTot > 0 ? max(0.0, min(1.0, 1 - $ssRes / $ssTot)) : null;
    $forecast = [];
    for ($k = 0; $k < $periods; $k++) {
        $forecast[] = round($intercept + $slope * ($n + $k), 2);
    }
    return ['slope' => $slope, 'intercept' => $intercept, 'forecast' => $forecast, 'r2' => $r2];
}

/**
 * Period-over-period comparison: totals, means and % change between two
 * value sets (e.g. this season vs last, this month vs last).
 */
function vayuma_da_compare(array $a, array $b): array
{
    $a = array_values(array_filter($a, 'is_numeric'));
    $b = array_values(array_filter($b, 'is_numeric'));
    $totalA = array_sum($a);
    $totalB = array_sum($b);
    $pct = $totalB != 0 ? round(($totalA - $totalB) / abs($totalB) * 100, 1) : null;
    return [
        'total_a' => $totalA,
        'total_b' => $totalB,
        'mean_a' => vayuma_da_mean($a),
        'mean_b' => vayuma_da_mean($b),
        'change_pct' => $pct,
    ];
}

/** Centred rolling mean for smoothing noisy monthly series. */
function vayuma_da_rolling_mean(array $ys, int $window = 3): array
{
    $ys = array_values(array_filter($ys, 'is_numeric'));
    $n = count($ys);
    $out = [];
    $w = max(2, $window);
    for ($i = 0; $i < $n; $i++) {
        $lo = max(0, $i - intdiv($w, 2));
        $hi = min($n - 1, $i + intdiv($w, 2));
        $slice = array_slice($ys, $lo, $hi - $lo + 1);
        $out[] = round(vayuma_da_mean($slice), 2);
    }
    return $out;
}

/**
 * Production economics: cost per unit of yield (e.g. KES per bag of
 * maize) + simple margin when a selling price is known.
 */
function vayuma_da_cost_per_unit(?float $cost, ?float $yield, ?float $pricePerUnit = null, ?float $acres = null): array
{
    $out = ['cost_per_unit' => null, 'cost_per_acre' => null, 'margin_per_unit' => null, 'break_even_price' => null];
    if ($cost === null || $yield === null || $yield <= 0) {
        return $out;
    }
    $out['cost_per_unit'] = round($cost / $yield, 2);
    $out['break_even_price'] = $out['cost_per_unit'];
    if ($acres !== null && $acres > 0) {
        $out['cost_per_acre'] = round($cost / $acres, 2);
    }
    if ($pricePerUnit !== null) {
        $out['margin_per_unit'] = round($pricePerUnit - $out['cost_per_unit'], 2);
    }
    return $out;
}

/** Net cash series: income minus expense over aligned period keys. */
function vayuma_da_net_series(array $incomeByPeriod, array $expenseByPeriod): array
{
    $keys = array_unique(array_merge(array_keys($incomeByPeriod), array_keys($expenseByPeriod)));
    sort($keys);
    $out = [];
    foreach ($keys as $key) {
        $out[(string)$key] = (float)($incomeByPeriod[$key] ?? 0) - (float)($expenseByPeriod[$key] ?? 0);
    }
    return $out;
}

/** Pearson correlation between two aligned series (e.g. input spend vs yield). */
function vayuma_da_correlation(array $xs, array $ys): ?float
{
    $pairs = [];
    foreach ($xs as $i => $x) {
        if (is_numeric($x) && isset($ys[$i]) && is_numeric($ys[$i])) {
            $pairs[] = [(float)$x, (float)$ys[$i]];
        }
    }
    $n = count($pairs);
    if ($n < 3) {
        return null;
    }
    $mx = array_sum(array_column($pairs, 0)) / $n;
    $my = array_sum(array_column($pairs, 1)) / $n;
    $sxy = 0.0;
    $sxx = 0.0;
    $syy = 0.0;
    foreach ($pairs as [$x, $y]) {
        $dx = $x - $mx;
        $dy = $y - $my;
        $sxy += $dx * $dy;
        $sxx += $dx * $dx;
        $syy += $dy * $dy;
    }
    if ($sxx <= 0 || $syy <= 0) {
        return null;
    }
    return round($sxy / sqrt($sxx * $syy), 3);
}

/**
 * Decision intelligence: turn analysis facts into prioritized, plain-
 * language recommendations for the farmer. Facts keys (all optional):
 * spend_total, spend_trend, top_category, top_share, anomalies[],
 * net, income, forecast_next, season_progress, window_advice,
 * per_acre, cost_per_unit, days_to_harvest, crop_name.
 */
function vayuma_da_insights(array $facts, ?string $lang = null): array
{
    $sw = $lang === 'sw';
    $out = [];
    if (($facts['season_progress'] ?? null) !== null) {
        $pct = (int)$facts['season_progress'];
        if ($pct < 30 && ($facts['window_advice'] ?? '') !== '') {
            $out[] = $sw
                ? 'Msimu umeanza (' . $pct . '%). ' . (string)$facts['window_advice']
                : 'Season is early (' . $pct . '%). ' . (string)$facts['window_advice'];
        } elseif ($pct >= 65 && $pct <= 100) {
            $days = (int)($facts['days_to_harvest'] ?? 0);
            $out[] = $sw
                ? 'Uko ' . $pct . '% kwenye msimu' . ($days > 0 ? ' — mavuno katika siku ' . $days : '') . '. Weka kumbukumbu za mavuno tayari.'
                : 'You are ' . $pct . '% through the season' . ($days > 0 ? ' — harvest in about ' . $days . ' days' : '') . '. Get your harvest logging ready.';
        }
    }
    if (($facts['spend_trend'] ?? null) !== null && (float)$facts['spend_trend'] > 0 && ($facts['top_category'] ?? '') !== '') {
        $out[] = $sw
            ? 'Matumizi yanaongezeka. ' . ucfirst((string)$facts['top_category']) . ' ni sehemu kubwa zaidi — fikiria kiasi kabla ya ununuzi ujao.'
            : 'Spending is trending up. ' . ucfirst((string)$facts['top_category']) . ' is your biggest line — plan the next purchase carefully.';
    }
    if (!empty($facts['anomalies']) && is_array($facts['anomalies'])) {
        $top = $facts['anomalies'][0];
        $out[] = $sw
            ? 'Kuna matumizi ya kawaida: ' . (string)($top['category'] ?? '') . ' KES ' . number_format((float)($top['amount'] ?? 0)) . '. Thibitisha kama ni sahihi.'
            : 'Unusual spend flagged: ' . (string)($top['category'] ?? '') . ' KES ' . number_format((float)($top['amount'] ?? 0)) . '. Double-check it was expected.';
    }
    if (($facts['cost_per_unit'] ?? null) !== null && ($facts['crop_name'] ?? '') !== '') {
        $out[] = $sw
            ? 'Gharama kwa kila ' . (string)$facts['crop_name'] . ': KES ' . number_format((float)$facts['cost_per_unit']) . ' kwa kipimo. Linganisha na bei ya soko kabla ya kuuza.'
            : 'Cost per unit of ' . (string)$facts['crop_name'] . ': KES ' . number_format((float)$facts['cost_per_unit']) . '. Compare with market price before selling.';
    }
    if (($facts['net'] ?? null) !== null && (float)$facts['net'] < 0) {
        $out[] = $sw
            ? 'Matumizi ni zaidi ya mapato kwa sasa. Angalia uchambuzi wa fedha kupunguza gharama zisizo za lazima.'
            : 'Spend is ahead of income right now. Use the money analysis to trim non-essential costs.';
    }
    if (($facts['forecast_next'] ?? null) !== null && (float)$facts['forecast_next'] > 0) {
        $out[] = $sw
            ? 'Mwelekeo wa matumizi unaonyesha KES ' . number_format((float)$facts['forecast_next']) . ' mwezi ujao — weka bajeti mapema.'
            : 'The trend projects about KES ' . number_format((float)$facts['forecast_next']) . ' next month — budget early.';
    }
    return $out;
}
