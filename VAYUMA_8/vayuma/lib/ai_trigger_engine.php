<?php
/**
 * VAYUMA — Backend AI context + notification trigger engine.
 *
 * vayuma_ate_context()  builds the BackendAiContext every AI suggestion is
 *                       grounded in: subscription, preferences, registered
 *                       farm location (stored-coordinate flag, live GPS never
 *                       required), free weather (7-day highlights + spray
 *                       window), crops (planting date, days after planting,
 *                       stage) and active triggers, plus what is missing and
 *                       which fallbacks were used.
 * vayuma_ate_candidates() turns the context into triggers (PURE).
 * vayuma_ate_run()       records new triggers (deduplicated by context_hash
 *                       within a 6–12 h cooldown), and — when the farmer's
 *                       cadence allows — generates one acknowledged
 *                       suggestion and pushes an in-app notification that
 *                       deep-links to it. Manual "Generate now" bypasses the
 *                       cooldown.
 */

require_once __DIR__ . '/ai_preferences.php';
require_once __DIR__ . '/farm_location_service.php';
require_once __DIR__ . '/free_weather_service.php';
require_once __DIR__ . '/farm_agro.php';
require_once __DIR__ . '/../includes/farm_workspace.php';

const VAYUMA_ATE_DEFAULT_COOLDOWN_HOURS = 8;
const VAYUMA_ATE_ON_TRIGGER_DAILY_CAP = 6;

/** Cooldown in hours, from VAYUMA_AI_TRIGGER_COOLDOWN_HOURS, clamped 6–12. */
function vayuma_ate_cooldown_hours(): int
{
    $env = getenv('VAYUMA_AI_TRIGGER_COOLDOWN_HOURS');
    $hours = is_string($env) && ctype_digit($env) ? (int)$env : VAYUMA_ATE_DEFAULT_COOLDOWN_HOURS;
    return max(6, min(12, $hours));
}

/** Read-only subscription snapshot (never mutates or blocks). */
function vayuma_ate_subscription(mysqli $conn, int $userId): array
{
    try {
        $stmt = $conn->prepare('SELECT s.*, p.plan_type, p.stakeholder_name FROM user_subscriptions s INNER JOIN subscription_plans p ON p.id=s.plan_id WHERE s.user_id=? LIMIT 1');
        if (!$stmt) return ['tier' => 'unknown', 'active' => null, 'status' => null];
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) return ['tier' => 'none', 'active' => false, 'status' => null];
        require_once __DIR__ . '/subscription_lib.php';
        $status = (string)($row['status'] ?? '');
        $tier = $status === 'trialing' ? 'trial' : ((string)($row['plan_type'] ?? '') === 'paid' ? 'paid' : 'free');
        return ['tier' => $tier, 'active' => subscription_is_accessible($row), 'status' => $status];
    } catch (Throwable $e) {
        return ['tier' => 'unknown', 'active' => null, 'status' => null];
    }
}

/** Crops of the farm with planting date, days after planting and stage. */
function vayuma_ate_crops(mysqli $conn, ?int $farmId, string $lang): array
{
    if (!$farmId) return [];
    $today = date('Y-m-d');
    $out = [];
    foreach (array_slice(vayuma_farm_crops($conn, $farmId), 0, 10) as $crop) {
        $stage = vayuma_agro_crop_stage($crop, $today);
        $planted = $crop['planting_date'] ?: ($crop['establishment_date'] ?? null);
        $out[] = [
            'id' => (int)$crop['id'], 'name' => (string)$crop['crop_name'],
            'category' => (string)($crop['crop_category'] ?? ''), 'is_primary' => (int)($crop['is_primary'] ?? 0) === 1,
            'planting_date' => $planted ?: null,
            'days_after_planting' => $stage['day'],
            'stage' => $stage['key'], 'stage_label' => $stage['key'] ? vayuma_aip_tr('stage_' . $stage['key'], $lang) : null,
            'type' => $stage['type'], 'has_date' => (bool)$stage['has_date'],
        ];
    }
    return $out;
}

/** Pending/dispatched triggers from the last 48 hours, most severe first. */
function vayuma_ate_active_triggers(mysqli $conn, int $userId, int $limit = 6): array
{
    try {
        $limit = max(1, min(20, $limit));
        $since = date('Y-m-d H:i:s', time() - 48 * 3600);
        $stmt = $conn->prepare('SELECT id, farm_id, trigger_type, severity, trigger_summary, status, suggestion_id, created_at, dispatched_at FROM ai_notification_triggers WHERE user_id=? AND status IN ("pending","dispatched") AND created_at>=? ORDER BY CASE severity WHEN "urgent" THEN 3 WHEN "warning" THEN 2 ELSE 1 END DESC, created_at DESC LIMIT ' . $limit);
        if (!$stmt) return [];
        $stmt->bind_param('is', $userId, $since);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Build the BackendAiContext. Options:
 *   network (bool)  allow one live weather request (≤ 4 s). Default false.
 *   force_weather   skip fresh weather caches.
 */
function vayuma_ate_context(mysqli $conn, int $userId, array $options = []): array
{
    $prefs = vayuma_aip_load($conn, $userId);
    $lang = $prefs['preferred_lang'];
    $location = vayuma_fls_resolve($conn, $userId, $prefs, $lang);
    $weather = vayuma_fws_get($conn, $location, ['network' => (bool)($options['network'] ?? false), 'force' => !empty($options['force_weather'])]);
    $analysis = vayuma_fws_analyse($weather, $prefs);
    $crops = vayuma_ate_crops($conn, $location['farm_id'], $lang);
    $subscription = vayuma_ate_subscription($conn, $userId);

    $missing = $location['missing'];
    if ($location['farm_id'] && !$crops) $missing[] = 'crops';
    foreach ($crops as $c) if (!$c['has_date'] && ($c['type'] ?? 'annual') === 'annual') { $missing[] = 'planting'; break; }
    if (!$weather['is_live']) $missing[] = 'live_weather';
    if ($subscription['tier'] === 'unknown') $missing[] = 'subscription';
    $fallbacks = [];
    if ($location['is_fallback']) $fallbacks[] = 'location_default';
    elseif ($location['approximate']) $fallbacks[] = 'location_approx';
    if ($weather['source'] === 'cached') $fallbacks[] = 'weather_cached';
    if ($weather['source'] === 'regional_fallback') $fallbacks[] = 'weather_regional';

    $highlights = [];
    foreach (array_slice($weather['days'], 0, 7) as $d) {
        $highlights[] = ['date' => $d['date'], 'condition' => $d['condition'], 't_max' => $d['t_max'], 't_min' => $d['t_min'],
            'rain_prob' => $d['rain_prob'], 'rain_mm' => $d['rain_mm'], 'wind_max' => $d['wind_max']];
    }

    return [
        'user_id' => $userId,
        'generated_at' => date('c'),
        'lang' => $lang,
        'subscription' => $subscription,
        'preferences' => vayuma_aip_public($prefs),
        'location' => [
            'source' => $location['source'], 'farm_id' => $location['farm_id'], 'farm_name' => $location['farm_name'],
            'county' => $location['county'], 'sub_county' => $location['sub_county'], 'ward' => $location['ward'],
            'region_code' => $location['region_code'], 'region_label' => $location['region_label'],
            'lat' => $location['lat'], 'lon' => $location['lon'],
            'stored_coordinates' => $location['stored_coordinates'], 'approximate' => $location['approximate'],
            'is_fallback' => $location['is_fallback'], 'live_gps_required' => false, 'live_gps_used' => false,
            'label' => $location['label'],
        ],
        'weather' => [
            'source' => $weather['source'], 'is_live' => $weather['is_live'], 'stale' => $weather['stale'],
            'fetched_at' => $weather['fetched_at'], 'current' => $weather['current'], 'highlights' => $highlights,
            'spray_advisory' => $analysis['spray_advisory'], 'spray_today' => $analysis['spray_today'],
            'spray_window' => $analysis['spray_window'], 'alerts' => $analysis['alerts'],
            'rain_5d_mm' => $analysis['rain_5d_mm'], 'max_t_7d' => $analysis['max_t_7d'],
            'humidity_pct' => $analysis['humidity_pct'],
            'summary' => vayuma_fws_summary($weather, $analysis),
        ],
        'weather_full' => $weather,
        'crops' => $crops,
        'active_triggers' => array_map(static fn($t) => ['id' => (int)$t['id'], 'type' => $t['trigger_type'], 'severity' => $t['severity'], 'summary' => $t['trigger_summary'], 'status' => $t['status']], vayuma_ate_active_triggers($conn, $userId)),
        'missing' => array_values(array_unique($missing)),
        'fallbacks' => $fallbacks,
    ];
}

/** Stable hash of the parts of the context that matter for a suggestion. */
function vayuma_ate_context_hash(array $ctx): string
{
    $w = $ctx['weather'];
    $basis = [
        $ctx['user_id'], $ctx['location']['farm_id'], $ctx['location']['source'], date('Y-m-d'),
        array_diff_key($ctx['preferences'], ['last_check_at' => 1, 'stored' => 1]), $w['spray_advisory'], $w['spray_window'],
        array_map(static fn($a) => [$a['type'], $a['severity'], $a['date']], $w['alerts']),
        array_map(static fn($c) => [$c['id'], $c['stage']], $ctx['crops']),
    ];
    return hash('sha256', json_encode($basis));
}

/** Round a value into a coarse bucket so tiny forecast changes do not re-trigger. */
function vayuma_ate_bucket($value, float $step): string
{
    return is_numeric($value) ? (string)(int)floor((float)$value / $step) : 'na';
}

/**
 * Derive trigger candidates from the context (PURE). Each:
 * ['type','severity','summary','payload','hash_basis'].
 */
function vayuma_ate_candidates(array $ctx): array
{
    $lang = $ctx['lang'];
    $p = $ctx['preferences'];
    $focus = $p['focus_areas'];
    $w = $ctx['weather'];
    $farmId = (int)($ctx['location']['farm_id'] ?? 0);
    $out = [];

    foreach ($w['alerts'] as $a) {
        $type = $a['type'];
        $alwaysOn = in_array($type, ['heat_stress', 'cold_stress', 'heavy_rain'], true);
        $focusOn = ($type === 'high_wind' && in_array('spray_window', $focus, true))
            || ($type === 'rain_likely' && (in_array('spray_window', $focus, true) || in_array('top_dressing', $focus, true)));
        if (!$alwaysOn && !$focusOn) continue;
        $date = vayuma_aip_when($a['date'], $lang);
        $dec = $type === 'heavy_rain' ? 1 : 0;
        $args = in_array($type, ['heavy_rain'], true) ? [vayuma_aip_num($a['value'], $dec), $date]
            : [vayuma_aip_num($a['value'], $dec), $date, vayuma_aip_num($a['limit'], 1)];
        $out[] = [
            'type' => $type, 'severity' => $a['severity'],
            'summary' => vayuma_aip_tr('aip_trg_' . $type, $lang, ...$args),
            'payload' => $a,
            'hash_basis' => [$type, $a['date'], $a['severity'], vayuma_ate_bucket($a['value'], $type === 'rain_likely' ? 10 : 5), (string)$a['limit']],
        ];
    }

    if (in_array('spray_window', $focus, true)) {
        $adv = $w['spray_advisory'];
        $blocked = $adv !== 'safe';
        $out[] = [
            'type' => 'spray_window', 'severity' => $blocked ? 'warning' : 'info',
            'summary' => $blocked ? vayuma_aip_tr('aip_spray_' . $adv, $lang)
                : vayuma_aip_tr('aip_trg_spray_window', $lang, vayuma_aip_when((string)($w['spray_window'] ?? date('Y-m-d')), $lang)),
            'payload' => ['advisory' => $adv, 'window' => $w['spray_window'], 'today' => $w['spray_today']],
            'hash_basis' => ['spray_window', date('Y-m-d'), $adv, (string)$w['spray_window'], (string)$p['wind_spray_limit_kmh'], (string)$p['rain_alert_threshold_pct']],
        ];
    }

    $week = date('o-W');
    $seen = [];
    foreach ($ctx['crops'] as $c) {
        $stage = $c['stage'];
        $dap = $c['days_after_planting'];
        if (in_array('top_dressing', $focus, true) && !isset($seen['top_dressing']) && $c['type'] === 'annual' && $dap !== null && $dap >= 21 && $dap <= 45) {
            $seen['top_dressing'] = true;
            $out[] = ['type' => 'top_dressing', 'severity' => 'info',
                'summary' => vayuma_aip_tr('aip_trg_top_dressing', $lang, $c['name'], (string)$dap),
                'payload' => ['crop_id' => $c['id'], 'crop' => $c['name'], 'dap' => $dap, 'stage' => $stage],
                'hash_basis' => ['top_dressing', $c['id'], $week]];
        }
        $humid = (float)($w['humidity_pct'] ?? 0);
        if (in_array('pest_disease', $focus, true) && !isset($seen['pest_disease']) && in_array($stage, ['vegetative', 'flowering', 'fruiting', 'established'], true)
            && $humid >= 80 && (float)($w['max_t_7d'] ?? 0) >= 18) {
            $seen['pest_disease'] = true;
            $out[] = ['type' => 'pest_disease', 'severity' => 'warning',
                'summary' => vayuma_aip_tr('aip_trg_pest_disease', $lang, $c['name'], vayuma_aip_num($humid)),
                'payload' => ['crop_id' => $c['id'], 'crop' => $c['name'], 'humidity' => $humid, 'stage' => $stage],
                'hash_basis' => ['pest_disease', $c['id'], date('Y-m-d'), vayuma_ate_bucket($humid, 10)]];
        }
        if (in_array('water_stress', $focus, true) && !isset($seen['water_stress']) && in_array($stage, ['establishment', 'vegetative', 'flowering', 'fruiting', 'established'], true)
            && (float)$w['rain_5d_mm'] < 5 && (float)($w['max_t_7d'] ?? 0) >= 28) {
            $seen['water_stress'] = true;
            $out[] = ['type' => 'water_stress', 'severity' => 'warning',
                'summary' => vayuma_aip_tr('aip_trg_water_stress', $lang, $c['name'], vayuma_aip_num($w['rain_5d_mm'], 1)),
                'payload' => ['crop_id' => $c['id'], 'crop' => $c['name'], 'rain_5d_mm' => $w['rain_5d_mm'], 'max_t' => $w['max_t_7d']],
                'hash_basis' => ['water_stress', $c['id'], date('Y-m-d')]];
        }
        if (in_array('market_timing', $focus, true) && !isset($seen['market_timing']) && in_array($stage, ['maturity', 'harvest'], true)) {
            $seen['market_timing'] = true;
            $out[] = ['type' => 'market_timing', 'severity' => 'info',
                'summary' => vayuma_aip_tr('aip_trg_market_timing', $lang, $c['name']),
                'payload' => ['crop_id' => $c['id'], 'crop' => $c['name'], 'stage' => $stage],
                'hash_basis' => ['market_timing', $c['id'], $week]];
        }
    }

    foreach ($out as &$candidate) {
        $candidate['context_hash'] = hash('sha256', json_encode([$ctx['user_id'], $farmId, $candidate['hash_basis']]));
    }
    unset($candidate);
    return $out;
}

/** True when the same context_hash was recorded within the cooldown. */
function vayuma_ate_recent(mysqli $conn, int $userId, string $hash, int $hours): bool
{
    try {
        $since = date('Y-m-d H:i:s', time() - $hours * 3600);
        $stmt = $conn->prepare('SELECT id FROM ai_notification_triggers WHERE user_id=? AND context_hash=? AND created_at>=? LIMIT 1');
        if (!$stmt) return false;
        $stmt->bind_param('iss', $userId, $hash, $since);
        $stmt->execute();
        $found = (bool)$stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $found;
    } catch (Throwable $e) {
        return false;
    }
}

/** Insert one trigger; returns its id or 0. */
function vayuma_ate_insert(mysqli $conn, int $userId, ?int $farmId, array $candidate): int
{
    try {
        $type = substr((string)$candidate['type'], 0, 40);
        $severity = in_array($candidate['severity'], ['info', 'warning', 'urgent'], true) ? $candidate['severity'] : 'info';
        $summary = mb_substr((string)$candidate['summary'], 0, 255);
        $hash = (string)$candidate['context_hash'];
        $payload = json_encode($candidate['payload'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $status = 'pending';
        $now = date('Y-m-d H:i:s');
        $stmt = $conn->prepare('INSERT INTO ai_notification_triggers (user_id, farm_id, trigger_type, severity, trigger_summary, context_hash, payload_json, status, created_at) VALUES (?,?,?,?,?,?,?,?,?)');
        if (!$stmt) return 0;
        $stmt->bind_param('iisssssss', $userId, $farmId, $type, $severity, $summary, $hash, $payload, $status, $now);
        $ok = $stmt->execute();
        $id = $ok ? (int)$stmt->insert_id : 0;
        $stmt->close();
        return $id;
    } catch (Throwable $e) {
        error_log('VAYUMA AI trigger insert skipped: ' . get_class($e));
        return 0;
    }
}

/** AI alert notifications already pushed today, newest first (cadence bookkeeping). */
function vayuma_ate_alerts_today(mysqli $conn, int $userId): array
{
    try {
        // Every pushed AI alert (automatic or from "Run now") marks its
        // triggers dispatched with the PHP clock, so one row per suggestion
        // is one notification sent today.
        $start = date('Y-m-d 00:00:00');
        $stmt = $conn->prepare('SELECT MAX(dispatched_at) AS sent_at FROM ai_notification_triggers WHERE user_id=? AND dispatched_at>=? AND suggestion_id IS NOT NULL GROUP BY suggestion_id ORDER BY sent_at DESC');
        if (!$stmt) return [];
        $stmt->bind_param('is', $userId, $start);
        $stmt->execute();
        $rows = array_map(static fn($r) => (string)$r['sent_at'], $stmt->get_result()->fetch_all(MYSQLI_ASSOC));
        $stmt->close();
        return $rows;
    } catch (Throwable $e) {
        return [];
    }
}

/** Whether the farmer's cadence allows another alert now. Urgent always passes. */
function vayuma_ate_cadence_allows(mysqli $conn, int $userId, string $cadence, bool $hasUrgent): bool
{
    if ($hasUrgent) return true;
    $sent = vayuma_ate_alerts_today($conn, $userId);
    if ($cadence === 'daily') return count($sent) < 1;
    if ($cadence === 'twice_daily') {
        if (count($sent) >= 2) return false;
        return !$sent || (time() - (strtotime($sent[0]) ?: 0)) >= 5 * 3600;
    }
    return count($sent) < VAYUMA_ATE_ON_TRIGGER_DAILY_CAP;
}

/** Link triggers to their suggestion; mark them dispatched when a notification went out. */
function vayuma_ate_mark_dispatched(mysqli $conn, int $userId, array $ids, int $suggestionId, bool $pushed): void
{
    if (!$ids) return;
    try {
        $now = date('Y-m-d H:i:s');
        $sql = $pushed
            ? 'UPDATE ai_notification_triggers SET status="dispatched", dispatched_at=?, suggestion_id=? WHERE id=? AND user_id=? AND status="pending"'
            : 'UPDATE ai_notification_triggers SET suggestion_id=? WHERE id=? AND user_id=? AND status="pending"';
        $stmt = $conn->prepare($sql);
        if (!$stmt) return;
        foreach ($ids as $id) {
            $id = (int)$id;
            if ($pushed) $stmt->bind_param('siii', $now, $suggestionId, $id, $userId);
            else $stmt->bind_param('iii', $suggestionId, $id, $userId);
            $stmt->execute();
        }
        $stmt->close();
    } catch (Throwable $e) {
        error_log('VAYUMA AI trigger dispatch mark skipped: ' . get_class($e));
    }
}

/** Farmer acknowledges or dismisses a trigger. Returns true when updated. */
function vayuma_ate_set_status(mysqli $conn, int $userId, int $triggerId, string $status): bool
{
    if (!in_array($status, ['acknowledged', 'dismissed'], true) || $triggerId < 1) return false;
    try {
        $now = date('Y-m-d H:i:s');
        $stmt = $conn->prepare('UPDATE ai_notification_triggers SET status=?, acknowledged_at=? WHERE id=? AND user_id=? AND status IN ("pending","dispatched")');
        if (!$stmt) return false;
        $stmt->bind_param('ssii', $status, $now, $triggerId, $userId);
        $stmt->execute();
        $ok = $stmt->affected_rows === 1;
        $stmt->close();
        return $ok;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Evaluate triggers for a farmer and dispatch when allowed. Options:
 *   network (bool)   allow one live weather request (≤ 4 s)
 *   manual  (bool)   farmer pressed "Generate now": bypasses the cooldown and
 *                    cadence for generation — a fresh suggestion is always
 *                    produced (prompt_mode on_demand / preference_sync);
 *                    identical triggers inside the cooldown are still not
 *                    stored twice
 *   mode    (string) prompt mode for a manual run (on_demand|preference_sync)
 *   use_ai  (bool)   allow the AI provider (default true)
 * Returns ['ok','created','suppressed','dispatched','triggers','suggestion','context'].
 */
function vayuma_ate_run(mysqli $conn, int $userId, array $options = []): array
{
    require_once __DIR__ . '/ai_suggestion_service.php';
    $manual = !empty($options['manual']);
    $ctx = vayuma_ate_context($conn, $userId, ['network' => (bool)($options['network'] ?? false), 'force_weather' => $manual && !empty($options['network'])]);
    $prefs = $ctx['preferences'];
    $farmId = $ctx['location']['farm_id'];
    $cooldown = vayuma_ate_cooldown_hours();

    $created = [];
    $suppressed = 0;
    foreach (vayuma_ate_candidates($ctx) as $candidate) {
        // Identical context inside the cooldown is never stored twice — not
        // even for a manual run, which bypasses the cooldown for GENERATION
        // (a fresh suggestion is always produced) but not for duplicate rows.
        if (vayuma_ate_recent($conn, $userId, $candidate['context_hash'], $cooldown)) { $suppressed++; continue; }
        $id = vayuma_ate_insert($conn, $userId, $farmId, $candidate);
        if ($id > 0) $created[] = ['id' => $id] + $candidate;
    }
    vayuma_aip_touch_check($conn, $userId);
    if ($created) {
        // Refresh the context's trigger list so the suggestion acknowledges them.
        $ctx['active_triggers'] = array_map(static fn($t) => ['id' => (int)$t['id'], 'type' => $t['trigger_type'], 'severity' => $t['severity'], 'summary' => $t['trigger_summary'], 'status' => $t['status']], vayuma_ate_active_triggers($conn, $userId));
    }

    $rank = ['info' => 1, 'warning' => 2, 'urgent' => 3];
    usort($created, static fn($a, $b) => $rank[$b['severity']] <=> $rank[$a['severity']]);
    $notable = array_values(array_filter($created, static fn($t) => $t['severity'] !== 'info'));
    $hasUrgent = (bool)array_filter($created, static fn($t) => $t['severity'] === 'urgent');

    $suggestion = null;
    $dispatched = 0;
    $useAi = $options['use_ai'] ?? true;
    if ($manual) {
        $mode = in_array($options['mode'] ?? '', ['on_demand', 'preference_sync'], true) ? $options['mode'] : 'on_demand';
        $suggestion = vayuma_ais_generate($conn, $userId, $ctx, $mode, $created[0]['id'] ?? null, ['use_ai' => $useAi]);
    } elseif ($notable && $prefs['notifications_enabled'] && vayuma_ate_cadence_allows($conn, $userId, $prefs['advisory_cadence'], $hasUrgent)) {
        $suggestion = vayuma_ais_generate($conn, $userId, $ctx, 'trigger_alert', $notable[0]['id'], ['use_ai' => $useAi]);
    }

    if ($suggestion && $suggestion['ok'] && $created) {
        $ids = array_map(static fn($t) => (int)$t['id'], $created);
        if ($prefs['notifications_enabled'] && $notable && vayuma_ais_notify($conn, $userId, $farmId, $suggestion, $hasUrgent)) $dispatched = 1;
        vayuma_ate_mark_dispatched($conn, $userId, $ids, (int)$suggestion['suggestion_id'], $dispatched === 1);
    }

    return [
        'ok' => true,
        'created' => count($created),
        'suppressed' => $suppressed,
        'dispatched' => $dispatched,
        'cooldown_hours' => $cooldown,
        'triggers' => array_map(static fn($t) => ['id' => $t['id'], 'type' => $t['type'], 'severity' => $t['severity'], 'summary' => $t['summary']], $created),
        'suggestion' => $suggestion,
        'context' => $ctx,
    ];
}
