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
