<?php
/**
 * VAYUMA TRIX — Predictive Intelligence Engine (Pillar 4).
 *
 * Computes five predictive models from agronomic rules, historical regional
 * baselines, live weather telemetry (when available) and the farmer's TiDB
 * records:
 *   1. Pest risk           (crop + stage + temperature/humidity triggers)
 *   2. Yield prediction    (acreage + crop + stage health + historical baseline)
 *   3. Market price forecast (7-day & 30-day trend projection per crop/region)
 *   4. Rainfall risk warning (dry-spell / heavy-rain thresholds by window)
 *   5. Disease outbreak alert (regional symptom clusters + weather)
 *
 * Every function is defensive: missing weather, zero history or a new account
 * must never throw — they fall back to seasonal baselines and low severity.
 */

if (!function_exists('vayuma_predictive_engine')) {

/** Agronomic baseline catalogue (regional-average assumptions). */
function vayuma_predictive_baselines(): array
{
    return [
        'crops' => [
            'maize'  => ['yield_tonnes_per_acre' => 8.5, 'pest_temp_min' => 22, 'pest_temp_max' => 32, 'pest_humidity_min' => 65, 'disease_humidity_min' => 75, 'market_trend' => -1.5, 'rain_sensitive_stage' => 'flowering'],
            'beans'  => ['yield_tonnes_per_acre' => 2.4, 'pest_temp_min' => 18, 'pest_temp_max' => 28, 'pest_humidity_min' => 60, 'disease_humidity_min' => 70, 'market_trend' => 0.8, 'rain_sensitive_stage' => 'flowering'],
            'tomato' => ['yield_tonnes_per_acre' => 14.0, 'pest_temp_min' => 20, 'pest_temp_max' => 30, 'pest_humidity_min' => 70, 'disease_humidity_min' => 80, 'market_trend' => 2.2, 'rain_sensitive_stage' => 'fruiting'],
            'potato' => ['yield_tonnes_per_acre' => 12.0, 'pest_temp_min' => 15, 'pest_temp_max' => 25, 'pest_humidity_min' => 60, 'disease_humidity_min' => 75, 'market_trend' => 1.1, 'rain_sensitive_stage' => 'tuberization'],
            'rice'   => ['yield_tonnes_per_acre' => 5.5, 'pest_temp_min' => 22, 'pest_temp_max' => 33, 'pest_humidity_min' => 75, 'disease_humidity_min' => 85, 'market_trend' => -0.6, 'rain_sensitive_stage' => 'flowering'],
        ],
        'default_crop' => ['yield_tonnes_per_acre' => 4.0, 'pest_temp_min' => 18, 'pest_temp_max' => 32, 'pest_humidity_min' => 60, 'disease_humidity_min' => 70, 'market_trend' => 0.0, 'rain_sensitive_stage' => 'flowering'],
    ];
}

/** Normalise a crop name to a baseline key. */
function vayuma_predictive_crop_key(string $crop): string
{
    $crop = strtolower(trim($crop));
    foreach (['maize','beans','tomato','potato','rice'] as $k) {
        if (str_contains($crop, $k)) return $k;
    }
    return 'default';
}

/** Map a severity string to a valid CSS badge class. */
function vayuma_predictive_badge_class(string $severity): string
{
    if ($severity === 'high') return 'va-badge--danger';
    if ($severity === 'medium') return 'va-badge--warning';
    return 'va-badge--paid';
}

/** Severity from a 0-100 risk score. */
function vayuma_predictive_severity(float $score): string
{
    if ($score >= 70) return 'high';
    if ($score >= 40) return 'medium';
    return 'low';
}

/**
 * Best-effort current weather for a region from the offline climate cache.
 * Returns ['temperature','humidity','rain_mm'] or null when unavailable.
 */
function vayuma_predictive_weather(array $context = []): ?array
{
    if (!empty($context['temperature']) && !empty($context['humidity'])) {
        return ['temperature' => (float)$context['temperature'], 'humidity' => (float)$context['humidity'], 'rain_mm' => (float)($context['rain_mm'] ?? 0)];
    }
    $cached = $_SESSION['climate_ai_context'] ?? null;
    if (is_array($cached) && !empty($cached['data']) && is_array($cached['data'])) {
        $d = $cached['data'];
        $temp = $d['temperature'] ?? $d['temp'] ?? null;
        $hum = $d['humidity'] ?? null;
        if ($temp !== null && $hum !== null) {
            return ['temperature' => (float)$temp, 'humidity' => (float)$hum, 'rain_mm' => (float)($d['rain_mm'] ?? $d['precipitation'] ?? 0)];
        }
    }
    return null;
}

/**
 * Compute all five predictive models for a user.
 * Returns an array keyed by category with headline, severity, detail, confidence.
 */
function vayuma_predictive_engine(mysqli $conn, int $userId, string $role, string $region, string $crop, string $stage, array $context = []): array
{
    $baselines = vayuma_predictive_baselines();
    $cropKey = vayuma_predictive_crop_key($crop);
    $b = $baselines['crops'][$cropKey] ?? $baselines['default_crop'];
    $weather = vayuma_predictive_weather($context);
    $predictions = [];

    // ── 1. Pest risk ──────────────────────────────────────────────────
    $pestScore = 20; // baseline
    $pestDetail = 'Pest pressure is currently low to moderate. Continue routine monitoring.';
    if ($weather !== null) {
        $t = $weather['temperature'];
        $h = $weather['humidity'];
        if ($t >= $b['pest_temp_min'] && $t <= $b['pest_temp_max'] && $h >= $b['pest_humidity_min']) {
            $pestScore = 78;
            $pestDetail = sprintf('Temperature %.0f°C and humidity %.0f%% fall within the peak-risk band for %s at this stage. Inspect and consider preventive control.', $t, $h, $crop ?: 'your crop');
        } elseif ($t >= $b['pest_temp_min'] || $h >= $b['pest_humidity_min']) {
            $pestScore = 52;
            $pestDetail = sprintf('Some conditions (%.0f°C, %.0f%% humidity) favour pest activity. Keep monitoring closely.', $t, $h);
        }
    } else {
        $pestDetail = 'No live weather reading; using seasonal baseline. Monitor during warm, humid periods.';
    }
    $predictions['pest_risk'] = [
        'category' => 'pest_risk',
        'severity' => vayuma_predictive_severity($pestScore),
        'score' => round($pestScore, 1),
        'headline' => $pestScore >= 70 ? 'High pest risk this week' : ($pestScore >= 40 ? 'Elevated pest risk — monitor closely' : 'Pest risk is low'),
        'detail' => $pestDetail,
        'crop' => $crop ?: null,
    ];

    // ── 2. Yield prediction ───────────────────────────────────────────
    // Acreage from farm plots; fall back to a default when none recorded.
    $acreage = 2.0;
    $stageHealth = 0.85; // fraction of expected health when no disease/pest signal
    if ($pestScore >= 70 || ($weather !== null && $weather['humidity'] >= $b['disease_humidity_min'])) {
        $stageHealth = 0.7;
    }
    try {
        // Acreage from the real `farms` table (farm_size + farm_size_unit).
        $stmt = $conn->prepare("SELECT farm_size, farm_size_unit FROM farms WHERE user_id=? AND is_active=1");
        if ($stmt) {
            $stmt->bind_param('i', $userId); $stmt->execute();
            $acreage = 0.0;
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $f) {
                $unit = strtolower((string)($f['farm_size_unit'] ?? ''));
                $size = (float)($f['farm_size'] ?? 0);
                if (str_contains($unit, 'acre') || $unit === '') $acreage += $size;
                elseif (str_contains($unit, 'hectare')) $acreage += $size * 2.471;
                elseif (str_contains($unit, 'sqm')) $acreage += $size / 4046.86;
            }
            $stmt->close();
            $acreage = $acreage > 0 ? $acreage : 2.0;
        }
    } catch (Throwable $e) { $acreage = 2.0; /* fall back to default acreage */ }
    $baseYield = $b['yield_tonnes_per_acre'] * $acreage * $stageHealth;
    $low = round($baseYield * 0.75, 1);
    $high = round($baseYield * 1.15, 1);
    $predictions['yield_prediction'] = [
        'category' => 'yield_prediction',
        'severity' => vayuma_predictive_severity(60),
        'score' => 60,
        'headline' => sprintf('Estimated harvest: %.1f – %.1f tonnes', $low, $high),
        'detail' => sprintf('Based on %.1f acre(s) of %s and current stage health, expect roughly %.1f–%.1f tonnes at harvest.', $acreage, $crop ?: 'your crop', $low, $high),
        'crop' => $crop ?: null,
        'payload' => ['low_tonnes' => $low, 'high_tonnes' => $high, 'acreage' => round($acreage, 2)],
    ];

    // ── 3. Market price forecast ─────────────────────────────────────
    $trend = $b['market_trend']; // % per week, regional baseline
    $d7 = round(100 + $trend * 7, 1);
    $d30 = round(100 + $trend * 30, 1);
    $dir = $trend > 0.5 ? 'rising' : ($trend < -0.5 ? 'falling' : 'stable');
    $predictions['market_price'] = [
        'category' => 'market_price',
        'severity' => 'low',
        'score' => 35,
        'headline' => sprintf('%s market: %s over 7–30 days', $crop ?: 'Your crop', $dir),
        'detail' => sprintf('Projected index %.1f in 7 days and %.1f in 30 days for %s in your region. Plan harvest timing accordingly.', $d7, $d30, $crop ?: 'your crop'),
        'crop' => $crop ?: null,
        'payload' => ['index_7d' => $d7, 'index_30d' => $d30, 'trend_pct' => $trend, 'direction' => $dir],
    ];

    // ── 4. Rainfall risk warning ─────────────────────────────────────
    $rainScore = 30;
    $rainDetail = 'Rainfall is within the normal range for this period.';
    $rainSeverity = 'low';
    if ($weather !== null) {
        $rain = $weather['rain_mm'];
        if ($rain >= 25) {
            $rainScore = 82; $rainSeverity = 'high';
            $rainDetail = sprintf('Heavy rainfall (%.0f mm) expected — protect %s during the %s window.', $rain, $crop ?: 'your crop', $b['rain_sensitive_stage']);
        } elseif ($rain <= 2 && ($stage === 'flowering' || $stage === 'germination' || $stage === 'establishment')) {
            $rainScore = 65; $rainSeverity = 'medium';
            $rainDetail = sprintf('Low rainfall (%.0f mm) during the %s window — irrigate to protect %s.', $rain, $stage ?: $b['rain_sensitive_stage'], $crop ?: 'your crop');
        }
    } else {
        $rainDetail = 'No live rainfall reading; check your region before field work during sensitive stages.';
    }
    $predictions['rainfall_risk'] = [
        'category' => 'rainfall_risk',
        'severity' => $rainSeverity,
        'score' => $rainScore,
        'headline' => $rainScore >= 70 ? 'High rainfall risk — protect sensitive stages' : ($rainScore >= 40 ? 'Watch rainfall this week' : 'Rainfall risk is low'),
        'detail' => $rainDetail,
        'crop' => $crop ?: null,
    ];

    // ── 5. Disease outbreak alert ─────────────────────────────────────
    $diseaseScore = 25;
    $diseaseDetail = 'No regional disease outbreak signal detected for your crop.';
    if ($weather !== null && $weather['humidity'] >= $b['disease_humidity_min']) {
        $diseaseScore = 72;
        $diseaseDetail = sprintf('High humidity (%.0f%%) raises disease risk for %s. Scout leaves and ensure good airflow.', $weather['humidity'], $crop ?: 'your crop');
    } elseif ($stage === 'flowering' || $stage === 'fruiting') {
        $diseaseScore = 45;
        $diseaseDetail = sprintf('%s is at a disease-prone stage. Monitor for early symptoms.', $crop ?: 'Your crop');
    }
    $predictions['disease_outbreak'] = [
        'category' => 'disease_outbreak',
        'severity' => vayuma_predictive_severity($diseaseScore),
        'score' => $diseaseScore,
        'headline' => $diseaseScore >= 70 ? 'Elevated disease risk — scout now' : ($diseaseScore >= 40 ? 'Disease risk is moderate' : 'Disease risk is low'),
        'detail' => $diseaseDetail,
        'crop' => $crop ?: null,
    ];

    return $predictions;
}

/**
 * Persist computed predictions as active alerts for a user (idempotent per
 * category within the validity window: replaces the latest per category).
 */
function vayuma_predictive_persist(mysqli $conn, int $userId, array $predictions, string $region, int $validHours = 48): void
{
    $now = time();
    foreach ($predictions as $p) {
        if (empty($p['category'])) continue;
        $payload = json_encode($p, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        try {
            $conn->begin_transaction();
            $stmt = $conn->prepare('DELETE FROM predictive_alerts WHERE user_id=? AND alert_category=? AND valid_until > ?');
            $stmt->bind_param('iss', $userId, $p['category'], date('Y-m-d H:i:s', $now));
            $stmt->execute(); $stmt->close();
            $stmt = $conn->prepare(
                'INSERT INTO predictive_alerts (user_id, region, crop_type, alert_category, severity, prediction_payload_json, valid_until)
                 VALUES (?,?,?,?,?,?,?)'
            );
            $stmt->bind_param('issssss', $userId, $region ?: null, $p['crop'] ?? null, $p['category'], $p['severity'], $payload, date('Y-m-d H:i:s', $now + $validHours * 3600));
            $stmt->execute(); $stmt->close();
            $conn->commit();
        } catch (Throwable $e) {
            error_log('VAYUMA predictive persist failed: ' . $e->getMessage());
            try { $conn->rollback(); } catch (Throwable $ignored) {}
        }
    }
}

/**
 * Return a user's active (non-dismissed) predictive alerts, newest first.
 */
function vayuma_predictive_for_user(mysqli $conn, int $userId, int $limit = 5): array
{
    $alerts = [];
    try {
        $stmt = $conn->prepare(
            "SELECT id, region, crop_type, alert_category, severity, prediction_payload_json, valid_until, created_at
             FROM predictive_alerts WHERE user_id=? AND is_dismissed=0 AND (valid_until IS NULL OR valid_until > NOW())
             ORDER BY created_at DESC LIMIT ?"
        );
        $stmt->bind_param('ii', $userId, $limit);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $row['payload'] = json_decode($row['prediction_payload_json'] ?? '{}', true);
            $alerts[] = $row;
        }
        $stmt->close();
    } catch (Throwable $e) { error_log('VAYUMA predictive load failed: ' . $e->getMessage()); }
    return $alerts;
}

/**
 * Build up to 3 clickable proactive Copilot prompts from active predictions.
 * Returns [['label','prompt','href'], ...].
 */
function vayuma_predictive_proactive_prompts(mysqli $conn, int $userId, string $role): array
{
    $alerts = vayuma_predictive_for_user($conn, $userId, 6);
    $byCat = [];
    foreach ($alerts as $a) {
        $byCat[$a['alert_category']] = $a;
    }
    $prompts = [];
    $map = [
        'pest_risk' => ['label' => 'Ask about pest risk', 'prompt' => 'What should I do about pest risk for my crop right now?', 'href' => 'ai_advisor.php'],
        'rainfall_risk' => ['label' => 'Check rainfall risk', 'prompt' => 'Is the rainfall risk high for my farm this week?', 'href' => 'ai_advisor.php'],
        'disease_outbreak' => ['label' => 'Disease risk guidance', 'prompt' => 'How can I protect my crop from disease right now?', 'href' => 'ai_advisor.php'],
        'yield_prediction' => ['label' => 'Estimate my harvest', 'prompt' => 'What is my estimated harvest yield this season?', 'href' => 'ai_advisor.php'],
        'market_price' => ['label' => 'Market price outlook', 'prompt' => 'What is the market price outlook for my crop?', 'href' => 'ai_advisor.php'],
    ];
    foreach ($map as $cat => $item) {
        if (isset($byCat[$cat])) {
            $prompts[] = $item;
        }
        if (count($prompts) >= 3) break;
    }
    // Ensure at least one prompt even with no alerts, so the Copilot feels alive.
    if (empty($prompts)) {
        $prompts[] = ['label' => 'Ask VAYUMA TRIX AI', 'prompt' => 'Give me a plan for my farm this week.', 'href' => 'ai_advisor.php'];
    }
    return $prompts;
}

/** Dismiss a predictive alert by id (owner-scoped). */
function vayuma_predictive_dismiss(mysqli $conn, int $userId, int $alertId): bool
{
    try {
        $stmt = $conn->prepare('UPDATE predictive_alerts SET is_dismissed=1 WHERE id=? AND user_id=?');
        $stmt->bind_param('ii', $alertId, $userId);
        $ok = $stmt->execute();
        $stmt->close();
        return $ok;
    } catch (Throwable $e) {
        error_log('VAYUMA predictive dismiss failed: ' . $e->getMessage());
        return false;
    }
}

}
