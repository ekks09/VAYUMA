<?php
/**
 * VAYUMA — Proactive Farm Intelligence Engine.
 *
 * Turns the Kenyan crop & livestock knowledge base (lib/farm_intel_kb.php)
 * plus real farm, calendar, weather and account state into three surfaces:
 *   • "Check out / New updates" — state-driven update nudges;
 *   • Daily farm To-Dos — stage- and weather-aware checklist with
 *     pending / completed / snoozed states persisted per Nairobi date;
 *   • "Explore next" — focused links to the right next action.
 *
 * Tables: farmer_intelligence_profiles, enterprise_stage_states,
 * agronomy_checklist_rules (seeded catalog), daily_farm_todos,
 * intelligence_nudges, intelligence_feedback_events
 * (database/migrations/2026_12_farm_intelligence.sql).
 *
 * Every function degrades cleanly when the migration has not been applied:
 * pages render read-only guidance and the API answers honestly instead of
 * breaking. Dates anchor to Africa/Nairobi throughout.
 */
require_once __DIR__ . '/farm_intel_kb.php';
require_once __DIR__ . '/farm_agro.php';
require_once __DIR__ . '/../includes/farm_workspace.php';

const VAYUMA_INTEL_MAX_TODOS = 8;
const VAYUMA_INTEL_MAX_PER_ENTERPRISE = 3;
const VAYUMA_INTEL_MAX_CHECKOUT = 3;
const VAYUMA_INTEL_MAX_EXPLORE = 3;
const VAYUMA_INTEL_AI_ROUTE = 'feature_access.php?feature=ai';
const VAYUMA_INTEL_BLIGHT_KEYS = ['irish_potato', 'tomato', 'onion', 'beans', 'french_beans'];

/* ------------------------------------------------------------------ i18n */

function vayuma_intel_lang(?string $lang = null): string
{
    $lang = $lang ?? (string)($GLOBALS['current_language'] ?? 'en');
    return in_array($lang, ['en', 'sw'], true) ? $lang : 'en';
}

/** Translate an intel key in an explicit language and fill %d/%s. */
function vayuma_intel_tr(string $key, ?string $lang = null, ...$args): string
{
    $lang = vayuma_intel_lang($lang);
    $dict = $GLOBALS['translations'] ?? [];
    $text = $dict[$lang][$key] ?? $dict['en'][$key] ?? $key;
    if ($args) {
        $formatted = @vsprintf($text, $args);
        if ($formatted !== false) return $formatted;
        $fallback = @vsprintf($dict['en'][$key] ?? $key, $args);
        return $fallback !== false ? $fallback : $text;
    }
    return str_replace('%%', '%', $text);
}

/** Localised stage label: crop stages reuse lang_ui stage_* via the agro helper. */
function vayuma_intel_stage_label(string $code, ?string $lang = null): string
{
    $lang = vayuma_intel_lang($lang);
    if (in_array($code, ['planned', 'routine', 'brooding', 'lactation', 'gestation', 'dry'], true)) {
        return vayuma_intel_tr('intel_stage_' . $code, $lang);
    }
    // vayuma_agro_stage_label() localises through the current page language.
    $label = vayuma_agro_stage_label($code);
    if ($label !== '') return $label;
    return ucfirst(str_replace('_', ' ', $code));
}

/** Short localised date for snooze notes, e.g. "7 Dec" / "7 Des". */
function vayuma_intel_date_label(string $date, ?string $lang = null): string
{
    $ts = strtotime($date);
    if (!$ts) return $date;
    if (vayuma_intel_lang($lang) === 'en') return date('j M', $ts);
    $months = ['Jan', 'Feb', 'Mac', 'Apr', 'Mei', 'Jun', 'Jul', 'Ago', 'Sep', 'Okt', 'Nov', 'Des'];
    return date('j', $ts) . ' ' . $months[(int)date('n', $ts) - 1];
}

/* ------------------------------------------------------------ primitives */

/** Today on the Africa/Nairobi calendar. */
function vayuma_intel_today(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('Y-m-d');
}

/** True once all six intelligence tables exist (one cached query per request). */
function vayuma_intel_tables_ready($conn): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    $ready = false;
    if (!$conn) return false;
    try {
        $res = $conn->query("SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (" .
            "'farmer_intelligence_profiles','enterprise_stage_states','agronomy_checklist_rules'," .
            "'daily_farm_todos','intelligence_nudges','intelligence_feedback_events')");
        if ($res) {
            $row = $res->fetch_assoc();
            $res->close();
            $ready = (int)($row['n'] ?? 0) === 6;
        }
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

/** Farmer profile row or experience defaults (never fatal). */
function vayuma_intel_profile($conn, int $userId): array
{
    $defaults = ['experience_level' => 'beginner', 'preferred_language' => 'en',
        'show_explore_nudges' => 1, 'show_update_strip' => 1, 'ai_context_sharing' => 1];
    if (!vayuma_intel_tables_ready($conn)) return $defaults;
    try {
        $stmt = $conn->prepare('SELECT experience_level, preferred_language, show_explore_nudges, show_update_strip, ai_context_sharing FROM farmer_intelligence_profiles WHERE user_id=? LIMIT 1');
        if (!$stmt) return $defaults;
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
        if (!$row) return $defaults;
        $level = (string)($row['experience_level'] ?? 'beginner');
        if (!in_array($level, ['beginner', 'intermediate', 'experienced'], true)) $level = 'beginner';
        return [
            'experience_level' => $level,
            'preferred_language' => (string)($row['preferred_language'] ?? 'en'),
            'show_explore_nudges' => (int)($row['show_explore_nudges'] ?? 1),
            'show_update_strip' => (int)($row['show_update_strip'] ?? 1),
            'ai_context_sharing' => (int)($row['ai_context_sharing'] ?? 1),
        ];
    } catch (Throwable $e) {
        return $defaults;
    }
}

/** Persist the farmer's experience level (creates the profile row). */
function vayuma_intel_set_experience($conn, int $userId, string $level): bool
{
    if (!in_array($level, ['beginner', 'intermediate', 'experienced'], true)) return false;
    if (!vayuma_intel_tables_ready($conn)) return false;
    try {
        $stmt = $conn->prepare("INSERT INTO farmer_intelligence_profiles (user_id, experience_level) VALUES (?,?) ON DUPLICATE KEY UPDATE experience_level=VALUES(experience_level)");
        if (!$stmt) return false;
        $stmt->bind_param('is', $userId, $level);
        $ok = $stmt->execute();
        $stmt->close();
        return (bool)$ok;
    } catch (Throwable $e) {
        return false;
    }
}

/** Stored stage rows for a farm: enterprise_id => row (or [] without tables). */
function vayuma_intel_stage_rows($conn, int $farmId): array
{
    if (!vayuma_intel_tables_ready($conn) || $farmId < 1) return [];
    try {
        $stmt = $conn->prepare('SELECT enterprise_id, stage_code, stage_label, reference_date FROM enterprise_stage_states WHERE farm_id=?');
        if (!$stmt) return [];
        $stmt->bind_param('i', $farmId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        $out = [];
        foreach ($rows as $row) $out[(int)$row['enterprise_id']] = $row;
        return $out;
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Maps the farmer-facing lifecycle key (farm_crops.current_stage, the 8-stage
 * list in vayuma_fh_stages) onto the knowledge-base stage codes the engine uses.
 * Returns null for unknown/empty values so the date-derived stage applies.
 */
function vayuma_intel_manual_stage_code(?string $manual): ?string
{
    $map = [
        'land_prep' => 'planned',
        'planting' => 'establishment',
        'emergence' => 'establishment',
        'vegetative' => 'vegetative',
        'flowering' => 'flowering',
        'grain_fill' => 'fruiting',
        'harvest' => 'maturity',
        'post_harvest' => 'harvest',
    ];
    $key = strtolower(trim((string)$manual));
    return $map[$key] ?? null;
}

/**
 * Stage bucket for one farm_crops row: ['code','reference_date','is_livestock'].
 * Crops derive from the real planting / establishment date; livestock keeps a
 * recorded cycle from enterprise_stage_states or falls back to 'routine'.
 */
function vayuma_intel_stage_bucket(array $crop, string $today, array $stageRows = []): array
{
    $category = strtolower((string)($crop['crop_category'] ?? 'crop'));
    $isLivestock = $category !== '' && $category !== 'crop' && $category !== 'crops';
    $ref = !empty($crop['planting_date']) ? (string)$crop['planting_date'] : ((!empty($crop['establishment_date'])) ? (string)$crop['establishment_date'] : null);
    if ($isLivestock) {
        $stored = $stageRows[(int)($crop['id'] ?? 0)]['stage_code'] ?? null;
        $code = is_string($stored) && in_array($stored, ['routine', 'brooding', 'lactation', 'gestation', 'dry'], true) ? $stored : 'routine';
        return ['code' => $code, 'reference_date' => $ref, 'is_livestock' => true];
    }
    /* A farmer-confirmed stage (Crops → stage picker) is the source of truth.
       Map it into the engine's knowledge-base stage codes before any date fallback. */
    $manual = vayuma_intel_manual_stage_code((string)($crop['current_stage'] ?? ''));
    if ($manual !== null) {
        return ['code' => $manual, 'reference_date' => $ref, 'is_livestock' => false];
    }
    if ($ref === null) return ['code' => 'planned', 'reference_date' => null, 'is_livestock' => false];
    $stage = vayuma_agro_crop_stage($crop, $today);
    $code = (string)($stage['key'] ?? '');
    if ($code === '') $code = 'planned';
    return ['code' => $code, 'reference_date' => $ref, 'is_livestock' => false];
}

/**
 * Today's weather for spray/disease gates. Cache-only (no network on page
 * render): live → cached → seasonal normals → none. Returns normalised
 * numerics (null when unknown) plus source + human label.
 */
function vayuma_intel_weather_day($conn, array $farm, string $date): array
{
    $empty = ['source' => 'none', 'measured' => false, 'rain_prob' => null, 'rain_mm' => null,
        'tmax' => null, 'tmin' => null, 'wind' => null, 'humidity' => null];
    try {
        $weather = vayuma_agro_weather($conn, $farm, ['network' => false, 'budget' => VAYUMA_AGRO_WEATHER_BUDGET_S]);
    } catch (Throwable $e) {
        return $empty;
    }
    $source = (string)($weather['source'] ?? 'none');
    $days = is_array($weather['days'] ?? null) ? $weather['days'] : [];
    $day = $days[$date] ?? null;
    if (!is_array($day)) {
        foreach ($days as $candidate) {
            if (is_array($candidate) && (string)($candidate['date'] ?? '') === $date) {
                $day = $candidate;
                break;
            }
        }
    }
    if (!is_array($day)) return $empty;
    $current = is_array($weather['current'] ?? null) ? $weather['current'] : [];
    $num = static function ($v): ?float {
        return is_numeric($v) ? (float)$v : null;
    };
    return [
        'source' => $source,
        'measured' => in_array($source, ['live', 'cached'], true),
        'rain_prob' => $num($day['rain_probability'] ?? null),
        'rain_mm' => $num($day['rain_mm'] ?? null),
        'tmax' => $num($day['t_max'] ?? ($current['temp'] ?? null)),
        'tmin' => $num($day['t_min'] ?? null),
        'wind' => $num($day['wind_max'] ?? ($current['wind'] ?? null)),
        'humidity' => $num($day['humidity'] ?? ($current['humidity'] ?? null)),
    ];
}

/**
 * Spray verdict from today's weather: hold above 15 km/h or likely rain,
 * window when calm and dry, unknown when wind is missing. Never invents.
 */
function vayuma_intel_spray_verdict(array $wx, ?string $lang = null): array
{
    $lang = vayuma_intel_lang($lang);
    if (empty($wx['measured'])) {
        return ['ok' => null, 'note' => vayuma_intel_tr('intel_spray_unknown', $lang)];
    }
    $wind = $wx['wind'];
    $prob = $wx['rain_prob'];
    $mm = $wx['rain_mm'];
    if ($wind !== null && $wind > VAYUMA_AGRO_SPRAY_WIND_KMH) {
        return ['ok' => false, 'note' => vayuma_intel_tr('intel_spray_hold', $lang, (int)round($wind))];
    }
    if ($prob !== null && $prob >= VAYUMA_AGRO_RAIN_ADVISORY_PCT) {
        return ['ok' => false, 'note' => vayuma_intel_tr('intel_spray_hold_rain', $lang, (int)round($prob))];
    }
    if ($mm !== null && $mm >= 8) {
        return ['ok' => false, 'note' => vayuma_intel_tr('intel_spray_hold_rain_mm', $lang, (int)round($mm))];
    }
    if ($wind === null) {
        return ['ok' => null, 'note' => vayuma_intel_tr('intel_spray_unknown', $lang)];
    }
    if ($wind <= VAYUMA_AGRO_SPRAY_WIND_KMH && ($prob === null || $prob < 40) && ($mm === null || $mm < 2)) {
        return ['ok' => true, 'note' => vayuma_intel_tr('intel_spray_window', $lang)];
    }
    return ['ok' => null, 'note' => vayuma_intel_tr('intel_spray_unknown', $lang)];
}

/** All weather gates hold (unknown data never satisfies a gate). */
function vayuma_intel_gates_met(array $gates, array $wx): bool
{
    foreach ($gates as $gate => $value) {
        $value = (float)$value;
        $ok = match ($gate) {
            'min_rain_prob' => $wx['rain_prob'] !== null && $wx['rain_prob'] >= $value,
            'max_rain_prob' => $wx['rain_prob'] !== null && $wx['rain_prob'] <= $value,
            'min_rain_mm' => $wx['rain_mm'] !== null && $wx['rain_mm'] >= $value,
            'max_rain_mm' => $wx['rain_mm'] !== null && $wx['rain_mm'] <= $value,
            'min_humidity' => $wx['humidity'] !== null && $wx['humidity'] >= $value,
            'min_tmax' => $wx['tmax'] !== null && $wx['tmax'] >= $value,
            'max_tmax' => $wx['tmax'] !== null && $wx['tmax'] <= $value,
            'min_wind' => $wx['wind'] !== null && $wx['wind'] >= $value,
            'max_wind' => $wx['wind'] !== null && $wx['wind'] <= $value,
            default => false,
        };
        if (!$ok) return false;
    }
    return true;
}

/* ------------------------------------------------------- todo building */

/**
 * Intent overlap with the daily-plan widget for one KB rule on an enterprise:
 * 'harvest' | 'topdress' | 'plant_window' | null. The plan widget owns these
 * prompts, so the matching KB rule is skipped (dedup across lists).
 */
function vayuma_intel_rule_intent(array $rule): ?string
{
    if (($rule['code'] ?? '') === 'maize_topdress') return 'topdress';
    $stages = $rule['st'] ?? '*';
    $stages = $stages === '*' ? [] : (array)$stages;
    if (($rule['route'] ?? '') === 'add_produce.php' && array_intersect($stages, ['maturity', 'harvest'])) return 'harvest';
    if (($rule['cad'] ?? '') === 'stage_triggered' && array_intersect($stages, ['planned', 'not_planted'])) return 'plant_window';
    return null;
}

/** Today's daily-plan item keys for cross-list dedup (empty when unavailable). */
function vayuma_intel_plan_keys($conn, int $userId, int $farmId, string $date): array
{
    try {
        $stmt = $conn->prepare('SELECT item_key FROM farm_daily_plan_items WHERE user_id=? AND farm_id=? AND plan_date=? AND removed_at IS NULL LIMIT 60');
        if (!$stmt) return [];
        $stmt->bind_param('iis', $userId, $farmId, $date);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return array_column($rows, 'item_key');
    } catch (Throwable $e) {
        return [];
    }
}

/** Plan-widget intents already covered today: list of "enterpriseId:intent". */
function vayuma_intel_plan_intents(array $planItemKeys): array
{
    $out = [];
    foreach ($planItemKeys as $key) {
        if (!preg_match('/^crop:(\d+):([a-z]+)$/', (string)$key, $m)) continue;
        $tip = $m[2];
        $intent = in_array($tip, ['harvest', 'mature'], true) ? 'harvest'
            : ($tip === 'topdress' ? 'topdress'
            : (in_array($tip, ['prep', 'inputs', 'plant'], true) ? 'plant_window' : null));
        if ($intent) $out[] = $m[1] . ':' . $intent;
    }
    return $out;
}

/**
 * Build today's KB todos (unp persisted). $planItemKeys: today's daily-plan
 * item_key list for cross-list dedup. Returns normalised todo arrays.
 */
function vayuma_intel_build_todos(array $crops, array $wx, string $date, array $profile, array $planItemKeys = [], array $stageRows = [], ?string $lang = null): array
{
    $lang = vayuma_intel_lang($lang);
    $experience = (string)($profile['experience_level'] ?? 'beginner');
    if (!in_array($experience, ['beginner', 'intermediate', 'experienced'], true)) $experience = 'beginner';
    $kb = vayuma_intel_kb();
    $covered = vayuma_intel_plan_intents($planItemKeys);
    $doy = (int)date('z', strtotime($date));
    $todos = [];
    foreach ($crops as $crop) {
        $entId = (int)($crop['id'] ?? 0);
        if ($entId < 1) continue;
        $entKey = vayuma_intel_match_enterprise((string)($crop['crop_name'] ?? ''), $crop['crop_category'] ?? null, $crop['production_type'] ?? null);
        $def = $kb[$entKey] ?? $kb['_generic_crop'];
        $bucket = vayuma_intel_stage_bucket($crop, $date, $stageRows);
        $stageCode = $bucket['code'];
        $entLabel = vayuma_intel_enterprise_label($entKey, $lang, (string)($crop['crop_name'] ?? ''));
        $stageLabel = vayuma_intel_stage_label($stageCode, $lang);
        $perEnt = 0;
        foreach ((array)$def['rules'] as $rule) {
            if ($perEnt >= VAYUMA_INTEL_MAX_PER_ENTERPRISE) break;
            $stages = $rule['st'] ?? '*';
            if (is_array($stages) && in_array('*', $stages, true)) $stages = '*';
            if ($stages !== '*' && !in_array($stageCode, (array)$stages, true)) continue;
            $cad = (string)($rule['cad'] ?? 'daily_morning');
            if ($cad === 'every_3_days' && (($doy + $entId) % 3) !== 0) continue;
            if ($cad === 'weekly' && (($doy + $entId) % 7) !== 0) continue;
            $gate = is_array($rule['wx'] ?? null) ? $rule['wx'] : [];
            if (!empty($gate['require']) && (empty($wx['measured']) || !vayuma_intel_gates_met((array)$gate['require'], $wx))) continue;
            $intent = vayuma_intel_rule_intent($rule);
            if ($intent !== null && in_array($entId . ':' . $intent, $covered, true)) continue;

            $priority = (int)($rule['pri'] ?? 50);
            $wxNote = null;
            if (!empty($gate['boost']) && !empty($wx['measured']) && vayuma_intel_gates_met((array)$gate['boost'], $wx)) {
                $priority = max(1, $priority - 15);
                $wxNote = vayuma_intel_gate_note((array)$gate['boost'], $wx, $lang);
            }
            $wxStatus = null;
            if (!empty($gate['spray'])) {
                $verdict = vayuma_intel_spray_verdict($wx, $lang);
                $wxStatus = $verdict['note'];
                if ($wxNote === null) $wxNote = $verdict['note'];
            }
            $action = $experience === 'beginner' ? $rule['beg'] : $rule['exp'];
            $title = $lang === 'sw' ? $rule['t'][1] : $rule['t'][0];
            $desc = $lang === 'sw' ? $action[1] : $action[0];
            $whyBase = $entLabel . ' · ' . $stageLabel;
            $whyToday = $wxNote !== null ? $whyBase . ' · ' . $wxNote : $whyBase;
            $todos[] = [
                'id' => null,
                'enterprise_id' => $entId,
                'enterprise_key' => $entKey,
                'rule_code' => (string)$rule['code'],
                'dedup_key' => 'kb:' . $entId . ':' . $rule['code'],
                'source_type' => 'knowledge_rule',
                'title' => mb_substr($title, 0, 200),
                'description' => $desc,
                'why_today' => mb_substr($whyToday, 0, 255),
                'badge_label' => mb_substr($entLabel . ' · ' . ($lang === 'sw' ? $rule['b'][1] : $rule['b'][0]), 0, 80),
                'priority_rank' => $priority,
                'weather_status_note' => $wxStatus !== null ? mb_substr($wxStatus, 0, 160) : null,
                'target_route' => (string)($rule['route'] ?? ''),
                'ai_prefill_prompt' => mb_substr(sprintf((string)($rule['ai'] ?? ''), $entLabel), 0, 255),
                'status' => 'pending',
                'snoozed_until_date' => null,
            ];
            $perEnt++;
        }
    }
    usort($todos, static fn($a, $b) => [$a['priority_rank'], $a['dedup_key']] <=> [$b['priority_rank'], $b['dedup_key']]);
    return array_slice($todos, 0, VAYUMA_INTEL_MAX_TODOS);
}

/** One-line weather note for gates that fired, e.g. "Humidity 85%". */
function vayuma_intel_gate_note(array $gates, array $wx, string $lang): ?string
{
    foreach ($gates as $gate => $value) {
        $note = match ($gate) {
            'min_humidity', 'max_humidity' => $wx['humidity'] !== null ? vayuma_intel_tr('intel_humid_note', $lang, (int)round($wx['humidity'])) : null,
            'min_tmax', 'max_tmax' => $wx['tmax'] !== null ? vayuma_intel_tr('intel_heat_note', $lang, (int)round($wx['tmax'])) : null,
            'min_wind', 'max_wind' => $wx['wind'] !== null ? vayuma_intel_tr('intel_wind_note', $lang, (int)round($wx['wind'])) : null,
            'min_rain_prob', 'max_rain_prob' => $wx['rain_prob'] !== null ? vayuma_intel_tr('intel_rain_note', $lang, (int)round($wx['rain_prob'])) : null,
            default => null,
        };
        if ($note !== null) return $note;
    }
    return null;
}

/** Seeded rule catalog map: rule_code => id (empty when unseeded). */
function vayuma_intel_rule_id_map($conn): array
{
    static $map = null;
    if ($map !== null) return $map;
    $map = [];
    if (!vayuma_intel_tables_ready($conn)) return $map;
    try {
        $res = $conn->query('SELECT id, rule_code FROM agronomy_checklist_rules WHERE is_active=1');
        if ($res) {
            while ($row = $res->fetch_assoc()) $map[(string)$row['rule_code']] = (int)$row['id'];
            $res->close();
        }
    } catch (Throwable $e) {
        $map = [];
    }
    return $map;
}

/** Best-effort engagement audit row. */
function vayuma_intel_feedback($conn, int $userId, ?int $farmId, string $event, ?int $todoId = null, ?int $nudgeId = null, ?array $meta = null): void
{
    $allowed = ['todo_completed', 'todo_reopened', 'todo_snoozed', 'nudge_clicked', 'nudge_dismissed', 'ai_task_asked'];
    if (!in_array($event, $allowed, true)) return;
    if (!vayuma_intel_tables_ready($conn)) return;
    try {
        $stmt = $conn->prepare('INSERT INTO intelligence_feedback_events (user_id, farm_id, todo_id, nudge_id, event_type, meta_json) VALUES (?,?,?,?,?,?)');
        if (!$stmt) return;
        $metaJson = $meta !== null ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null;
        $stmt->bind_param('iiiiss', $userId, $farmId, $todoId, $nudgeId, $event, $metaJson);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        // analytics must never break the dashboard
    }
}

/**
 * Ensure today's todos exist and are current. Returns
 * ['ok'=>bool,'todos'=>array,'persisted'=>bool]. Without tables the build is
 * returned read-only (id null) so guidance still renders.
 */
function vayuma_intel_ensure_todos($conn, int $userId, int $farmId, array $options = []): array
{
    $empty = ['ok' => false, 'todos' => [], 'persisted' => false];
    $date = (string)($options['date'] ?? vayuma_intel_today());
    $farm = $options['farm'] ?? null;
    if (!$farm) {
        try {
            foreach (vayuma_farmer_farms($conn, $userId) ?? [] as $f) {
                if ((int)$f['id'] === $farmId) {
                    $farm = $f;
                    break;
                }
            }
        } catch (Throwable $e) {
            return $empty;
        }
    }
    if (!$farm) return $empty;
    $lang = vayuma_intel_lang($options['lang'] ?? null);
    $profile = $options['profile'] ?? vayuma_intel_profile($conn, $userId);
    try {
        $crops = $options['crops'] ?? vayuma_farm_crops($conn, $farmId);
    } catch (Throwable $e) {
        $crops = [];
    }
    $wx = $options['weather'] ?? vayuma_intel_weather_day($conn, $farm, $date);
    $stageRows = vayuma_intel_stage_rows($conn, $farmId);
    $built = vayuma_intel_build_todos($crops, $wx, $date, $profile, (array)($options['plan_keys'] ?? []), $stageRows, $lang);

    if (!vayuma_intel_tables_ready($conn)) {
        return ['ok' => true, 'todos' => $built, 'persisted' => false];
    }
    try {
        // Wake snoozed rows whose date arrived.
        $wake = $conn->prepare("UPDATE daily_farm_todos SET status='pending', snoozed_until_date=NULL WHERE user_id=? AND todo_date=? AND status='snoozed' AND snoozed_until_date<=?");
        if ($wake) {
            $wake->bind_param('iss', $userId, $date, $date);
            $wake->execute();
            $wake->close();
        }
        $ruleIds = vayuma_intel_rule_id_map($conn);
        $upsert = $conn->prepare('INSERT INTO daily_farm_todos (user_id, farm_id, enterprise_id, rule_id, todo_date, source_type, dedup_key, title, description, why_today, badge_label, priority_rank, weather_status_note, target_route, ai_prefill_prompt) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)' .
            ' ON DUPLICATE KEY UPDATE enterprise_id=VALUES(enterprise_id), rule_id=VALUES(rule_id), title=VALUES(title), description=VALUES(description), why_today=VALUES(why_today), badge_label=VALUES(badge_label), priority_rank=VALUES(priority_rank), weather_status_note=VALUES(weather_status_note), target_route=VALUES(target_route), ai_prefill_prompt=VALUES(ai_prefill_prompt)');
        $keys = [];
        if ($upsert) {
            foreach ($built as $todo) {
                $keys[] = $todo['dedup_key'];
                $entId = $todo['enterprise_id'];
                $ruleId = $ruleIds[$todo['rule_code']] ?? null;
                $source = $todo['source_type'];
                $dedup = $todo['dedup_key'];
                $title = $todo['title'];
                $desc = $todo['description'];
                $why = $todo['why_today'];
                $badge = $todo['badge_label'];
                $rank = $todo['priority_rank'];
                $wxNote = $todo['weather_status_note'];
                $route = $todo['target_route'];
                $ai = $todo['ai_prefill_prompt'];
                $upsert->bind_param('iiiisssssssisss', $userId, $farmId, $entId, $ruleId, $date, $source, $dedup, $title, $desc, $why, $badge, $rank, $wxNote, $route, $ai);
                $upsert->execute();
            }
            $upsert->close();
        }
        // Prune stale pending rows (farmer-completed / snoozed / dismissed stay).
        if ($keys) {
            $placeholders = implode(',', array_fill(0, count($keys), '?'));
            $prune = $conn->prepare("DELETE FROM daily_farm_todos WHERE user_id=? AND todo_date=? AND status='pending' AND dedup_key NOT IN ($placeholders)");
            if ($prune) {
                $bindValues = array_merge([$userId, $date], $keys);
                $bindRefs = [];
                foreach ($bindValues as $i => $value) $bindRefs[$i] = &$bindValues[$i];
                $prune->bind_param('is' . str_repeat('s', count($keys)), ...$bindRefs);
                $prune->execute();
                $prune->close();
            }
        } else {
            $clear = $conn->prepare("DELETE FROM daily_farm_todos WHERE user_id=? AND todo_date=? AND status='pending'");
            if ($clear) {
                $clear->bind_param('is', $userId, $date);
                $clear->execute();
                $clear->close();
            }
        }
        vayuma_intel_sync_stage_states($conn, $farmId, $crops, $date);
        $GLOBALS['vayumaIntelExperience'] = (string)($profile['experience_level'] ?? 'beginner');
        $todos = vayuma_intel_read_todos($conn, $userId, $date, $lang);
        return ['ok' => true, 'todos' => $todos, 'persisted' => true];
    } catch (Throwable $e) {
        error_log('VAYUMA intelligence todos unavailable: ' . get_class($e));
        return ['ok' => true, 'todos' => $built, 'persisted' => false];
    }
}

/** Today's stored todos, re-localised to the request language. */
function vayuma_intel_read_todos($conn, int $userId, string $date, ?string $lang = null): array
{
    $lang = vayuma_intel_lang($lang);
    try {
        $stmt = $conn->prepare('SELECT id, farm_id, enterprise_id, rule_id, todo_date, source_type, dedup_key, title, description, why_today, badge_label, priority_rank, weather_status_note, target_route, ai_prefill_prompt, status, snoozed_until_date FROM daily_farm_todos WHERE user_id=? AND todo_date=? AND status<>? ORDER BY priority_rank ASC, id ASC LIMIT 24');
        if (!$stmt) return [];
        $dismissed = 'dismissed';
        $stmt->bind_param('iss', $userId, $date, $dismissed);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    } catch (Throwable $e) {
        return [];
    }
    return array_map(static fn($row) => vayuma_intel_localise_todo($row, $lang), $rows);
}

/**
 * Re-render a stored KB todo in the request language from the rule catalog
 * (stored strings stay as the fallback for non-KB sources).
 */
function vayuma_intel_localise_todo(array $row, string $lang): array
{
    $row['enterprise_key'] = null;
    if (($row['source_type'] ?? '') !== 'knowledge_rule') return $row;
    $parts = explode(':', (string)($row['dedup_key'] ?? ''), 3);
    if (count($parts) !== 3 || $parts[0] !== 'kb') return $row;
    $kb = vayuma_intel_kb();
    foreach ($kb as $key => $def) {
        foreach ((array)$def['rules'] as $rule) {
            if (($rule['code'] ?? '') !== $parts[2]) continue;
            $row['enterprise_key'] = $key;
            $experience = 'experienced';
            $profileLevel = (string)($GLOBALS['vayumaIntelExperience'] ?? '');
            if (in_array($profileLevel, ['beginner', 'intermediate', 'experienced'], true)) $experience = $profileLevel;
            $action = $experience === 'beginner' ? $rule['beg'] : $rule['exp'];
            $sw = $lang === 'sw';
            $row['title'] = $sw ? $rule['t'][1] : $rule['t'][0];
            $row['description'] = $sw ? $action[1] : $action[0];
            // why_today keeps its stored weather tail; only re-localise when plain.
            return $row;
        }
    }
    return $row;
}

/** Upsert per-enterprise stage rows from derived buckets. */
function vayuma_intel_sync_stage_states($conn, int $farmId, array $crops, string $date): void
{
    if (!vayuma_intel_tables_ready($conn)) return;
    try {
        $stmt = $conn->prepare('INSERT INTO enterprise_stage_states (farm_id, enterprise_id, enterprise_type, enterprise_key, enterprise_label, stage_code, stage_label, reference_date, last_evaluated_at) VALUES (?,?,?,?,?,?,?,?,NOW(6))' .
            ' ON DUPLICATE KEY UPDATE enterprise_type=VALUES(enterprise_type), enterprise_key=VALUES(enterprise_key), enterprise_label=VALUES(enterprise_label), stage_code=VALUES(stage_code), stage_label=VALUES(stage_label), reference_date=VALUES(reference_date), last_evaluated_at=NOW(6)');
        if (!$stmt) return;
        $stageRows = vayuma_intel_stage_rows($conn, $farmId);
        foreach ($crops as $crop) {
            $entId = (int)($crop['id'] ?? 0);
            if ($entId < 1) continue;
            $bucket = vayuma_intel_stage_bucket($crop, $date, $stageRows);
            $entKey = vayuma_intel_match_enterprise((string)($crop['crop_name'] ?? ''), $crop['crop_category'] ?? null, $crop['production_type'] ?? null);
            $type = $bucket['is_livestock'] ? 'livestock' : 'crop';
            $label = vayuma_intel_enterprise_label($entKey, 'en', (string)($crop['crop_name'] ?? ''));
            $code = $bucket['code'];
            $stageLabel = $code === 'planned' ? 'Planned' : vayuma_agro_stage_label($code);
            if ($stageLabel === '') $stageLabel = ucfirst(str_replace('_', ' ', $code));
            $ref = $bucket['reference_date'];
            $stmt->bind_param('iissssss', $farmId, $entId, $type, $entKey, $label, $code, $stageLabel, $ref);
            $stmt->execute();
        }
        $stmt->close();
    } catch (Throwable $e) {
        error_log('VAYUMA intelligence stage sync skipped: ' . get_class($e));
    }
}

/**
 * Set a todo's status (ownership enforced). Snooze always lands tomorrow.
 * Returns ['ok'=>bool,'code'=>int,'farm_id'=>int].
 */
function vayuma_intel_set_todo_status($conn, int $userId, int $todoId, string $status, ?string $lang = null): array
{
    $lang = vayuma_intel_lang($lang);
    if (!in_array($status, ['pending', 'completed', 'snoozed'], true)) {
        return ['ok' => false, 'code' => 400, 'error' => vayuma_intel_tr('intel_err_invalid', $lang)];
    }
    if (!vayuma_intel_tables_ready($conn)) {
        return ['ok' => false, 'code' => 503, 'error' => vayuma_intel_tr('intel_err_unavailable', $lang)];
    }
    try {
        $stmt = $conn->prepare('SELECT id, farm_id, todo_date, dedup_key FROM daily_farm_todos WHERE id=? AND user_id=? LIMIT 1');
        if (!$stmt) return ['ok' => false, 'code' => 503, 'error' => vayuma_intel_tr('intel_err_unavailable', $lang)];
        $stmt->bind_param('ii', $todoId, $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
        if (!$row) return ['ok' => false, 'code' => 404, 'error' => vayuma_intel_tr('intel_err_not_found', $lang)];
        $today = vayuma_intel_today();
        if ($status === 'completed') {
            $upd = $conn->prepare("UPDATE daily_farm_todos SET status='completed', completed_at=COALESCE(completed_at, NOW(6)), snoozed_until_date=NULL WHERE id=? AND user_id=?");
        } elseif ($status === 'snoozed') {
            $upd = $conn->prepare("UPDATE daily_farm_todos SET status='snoozed', snoozed_until_date=?, completed_at=NULL WHERE id=? AND user_id=?");
        } else {
            $upd = $conn->prepare("UPDATE daily_farm_todos SET status='pending', snoozed_until_date=NULL, completed_at=NULL WHERE id=? AND user_id=?");
        }
        if (!$upd) return ['ok' => false, 'code' => 503, 'error' => vayuma_intel_tr('intel_err_unavailable', $lang)];
        if ($status === 'snoozed') {
            $tomorrow = vayuma_date_add($today, 1);
            $upd->bind_param('sii', $tomorrow, $todoId, $userId);
        } else {
            $upd->bind_param('ii', $todoId, $userId);
        }
        $upd->execute();
        $upd->close();
        $event = $status === 'completed' ? 'todo_completed' : ($status === 'snoozed' ? 'todo_snoozed' : 'todo_reopened');
        vayuma_intel_feedback($conn, $userId, (int)$row['farm_id'], $event, $todoId, null, ['dedup_key' => (string)$row['dedup_key']]);
        return ['ok' => true, 'code' => 200, 'farm_id' => (int)$row['farm_id']];
    } catch (Throwable $e) {
        return ['ok' => false, 'code' => 503, 'error' => vayuma_intel_tr('intel_err_unavailable', $lang)];
    }
}

/* ------------------------------------------------------ nudge building */

/** Count helper that returns null (unknown) instead of throwing. */
function vayuma_intel_count($conn, string $sql, string $types = '', ...$params): ?int
{
    try {
        $stmt = $conn->prepare($sql);
        if (!$stmt) return null;
        if ($types !== '') {
            $refs = [];
            foreach ($params as $i => $value) $refs[$i] = &$params[$i];
            $stmt->bind_param($types, ...$refs);
        }
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ? (int)($row['n'] ?? 0) : 0;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Build today's check-out + explore nudges from real state. Returns
 * ['check_out' => [...], 'explore' => [...]] (unp persisted).
 */
function vayuma_intel_build_nudges($conn, int $userId, array $farm, array $crops, array $wx, string $date, array $profile, ?string $lang = null): array
{
    $lang = vayuma_intel_lang($lang);
    $farmId = (int)$farm['id'];
    $checkOut = [];
    $explore = [];
    $add = static function (array &$list, string $kind, string $key, string $title, string $body, string $cta, string $route, int $rank): void {
        $list[] = ['id' => null, 'nudge_kind' => $kind, 'nudge_key' => $key, 'title' => $title,
            'body' => $body, 'cta_label' => $cta, 'target_route' => $route, 'priority_rank' => $rank,
            'is_seen' => 0, 'clicked_at' => null];
    };

    $entKeys = [];
    $withDate = [];
    $harvestReady = [];
    $livestockNames = [];
    $blightName = null;
    foreach ($crops as $crop) {
        $entId = (int)($crop['id'] ?? 0);
        if ($entId < 1) continue;
        $entKey = vayuma_intel_match_enterprise((string)($crop['crop_name'] ?? ''), $crop['crop_category'] ?? null, $crop['production_type'] ?? null);
        $entKeys[$entId] = $entKey;
        $hasDate = !empty($crop['planting_date']) || !empty($crop['establishment_date']);
        if ($hasDate) $withDate[$entId] = $crop;
        $bucket = vayuma_intel_stage_bucket($crop, $date);
        if (in_array($bucket['code'], ['maturity', 'harvest'], true)) $harvestReady[$entId] = $crop;
        if ($bucket['is_livestock']) $livestockNames[$entId] = vayuma_intel_enterprise_label($entKey, $lang, (string)$crop['crop_name']);
        if ($blightName === null && in_array($entKey, VAYUMA_INTEL_BLIGHT_KEYS, true)) {
            $blightName = vayuma_intel_enterprise_label($entKey, $lang, (string)$crop['crop_name']);
        }
    }
    $topCrop = $crops ? (string)($crops[0]['crop_name'] ?? '') : '';

    $calTotal = vayuma_intel_count($conn, 'SELECT COUNT(*) AS n FROM farm_calendar_activities WHERE farm_id=? AND user_id=?', 'ii', $farmId, $userId);
    $activeListings = vayuma_intel_count($conn, "SELECT COUNT(*) AS n FROM produce_listings WHERE farmer_id=? AND status='available'", 'i', $userId);

    $wind = $wx['wind'];
    $prob = $wx['rain_prob'];
    $mm = $wx['rain_mm'];
    $hum = $wx['humidity'];
    $tmax = $wx['tmax'];
    $holdWind = ($wind !== null && $wind > VAYUMA_AGRO_SPRAY_WIND_KMH);
    $holdRain = ($prob !== null && $prob >= VAYUMA_AGRO_RAIN_ADVISORY_PCT) || ($mm !== null && $mm >= 8);
    $sprayFired = false;
    if ($wx['measured'] && ($holdWind || $holdRain)) {
        if ($holdWind && $prob !== null) {
            $holdBody = vayuma_intel_tr('intel_co_spray_hold_b', $lang, (int)round($wind), (int)round($prob));
        } elseif ($holdWind) {
            $holdBody = vayuma_intel_tr('intel_co_spray_hold_wind_b', $lang, (int)round($wind));
        } elseif ($prob !== null) {
            $holdBody = vayuma_intel_tr('intel_co_spray_hold_rain_b', $lang, (int)round($prob));
        } else {
            $holdBody = vayuma_intel_tr('intel_spray_hold_rain_mm', $lang, (int)round($mm));
        }
        $add($checkOut, 'check_out_update', 'spray_hold:' . $date,
            vayuma_intel_tr('intel_co_spray_hold_t', $lang), $holdBody,
            vayuma_intel_tr('intel_cta_weather', $lang), 'weather.php', 15);
        $sprayFired = true;
    } elseif ($wx['measured'] && $wind !== null && $wind <= VAYUMA_AGRO_SPRAY_WIND_KMH && ($prob === null || $prob < 40)) {
        $add($checkOut, 'check_out_update', 'spray_window:' . $date,
            vayuma_intel_tr('intel_co_spray_window_t', $lang),
            vayuma_intel_tr('intel_co_spray_window_b', $lang, (int)round($wind)),
            vayuma_intel_tr('intel_cta_weather', $lang), 'weather.php', 40);
        $sprayFired = true;
    }
    if ($hum !== null && $hum >= 80 && $blightName !== null) {
        $add($checkOut, 'check_out_update', 'blight_risk:' . $date,
            vayuma_intel_tr('intel_co_blight_t', $lang),
            vayuma_intel_tr('intel_co_blight_b', $lang, (int)round($hum), $blightName),
            vayuma_intel_tr('intel_cta_health', $lang), 'crop_health.php', 18);
    }
    if ($tmax !== null && $tmax >= 32 && $livestockNames) {
        $add($checkOut, 'check_out_update', 'heat_livestock:' . $date,
            vayuma_intel_tr('intel_co_heat_t', $lang),
            vayuma_intel_tr('intel_co_heat_b', $lang, (int)round($tmax), reset($livestockNames)),
            vayuma_intel_tr('intel_cta_weather', $lang), 'weather.php', 25);
    }
    // Crop with a planting date but no calendar rows yet: plan ready to generate.
    if ($withDate && $calTotal === 0) {
        $first = reset($withDate);
        $entId = (int)$first['id'];
        $name = vayuma_intel_enterprise_label($entKeys[$entId] ?? '', $lang, (string)$first['crop_name']);
        $add($checkOut, 'check_out_update', 'calendar_plan_ready:' . $entId,
            vayuma_intel_tr('intel_co_calendar_t', $lang, $name),
            vayuma_intel_tr('intel_co_calendar_b', $lang, $name),
            vayuma_intel_tr('intel_cta_calendar', $lang),
            'calendar.php?' . http_build_query(['farm' => $farmId, 'focus' => 'plan']) . '#fc-enterprises-h', 20);
    }
    // Harvest-stage enterprise with no active listing.
    if ($harvestReady && $activeListings === 0) {
        $first = reset($harvestReady);
        $entId = (int)$first['id'];
        $name = vayuma_intel_enterprise_label($entKeys[$entId] ?? '', $lang, (string)$first['crop_name']);
        $add($checkOut, 'check_out_update', 'market_ready:' . $entId,
            vayuma_intel_tr('intel_co_market_t', $lang, $name),
            vayuma_intel_tr('intel_co_market_b', $lang, $name),
            vayuma_intel_tr('intel_cta_list', $lang), 'add_produce.php', 22);
    }
    usort($checkOut, static fn($a, $b) => [$a['priority_rank'], $a['nudge_key']] <=> [$b['priority_rank'], $b['nudge_key']]);
    $checkOut = array_slice($checkOut, 0, VAYUMA_INTEL_MAX_CHECKOUT);

    // Explore: distinct high-value routes, AI fallback always last.
    if ($calTotal === 0 && $crops) {
        $add($explore, 'explore_next', 'explore_calendar',
            vayuma_intel_tr('intel_ex_calendar_t', $lang), vayuma_intel_tr('intel_ex_calendar_b', $lang),
            vayuma_intel_tr('intel_cta_calendar', $lang),
            'calendar.php?' . http_build_query(['farm' => $farmId, 'focus' => 'plan']) . '#fc-enterprises-h', 20);
    }
    if ($blightName !== null && $hum !== null && $hum >= 70) {
        $add($explore, 'explore_next', 'explore_crop_health',
            vayuma_intel_tr('intel_ex_health_t', $lang), vayuma_intel_tr('intel_ex_health_b', $lang, $blightName),
            vayuma_intel_tr('intel_cta_health', $lang), 'crop_health.php', 30);
    }
    if ($harvestReady) {
        $first = reset($harvestReady);
        $name = vayuma_intel_enterprise_label($entKeys[(int)$first['id']] ?? '', $lang, (string)$first['crop_name']);
        $add($explore, 'explore_next', 'explore_market',
            vayuma_intel_tr('intel_ex_market_t', $lang), vayuma_intel_tr('intel_ex_market_b', $lang, $name),
            vayuma_intel_tr('intel_cta_market', $lang), 'market_connect.php', 35);
    }
    if ($sprayFired) {
        $add($explore, 'explore_next', 'explore_weather',
            vayuma_intel_tr('intel_ex_weather_t', $lang), vayuma_intel_tr('intel_ex_weather_b', $lang),
            vayuma_intel_tr('intel_cta_weather', $lang), 'weather.php', 40);
    }
    $aiWho = $topCrop !== '' ? $topCrop : ($lang === 'sw' ? 'shamba lako' : 'your farm');
    $aiStage = '';
    if ($crops) {
        $bucket = vayuma_intel_stage_bucket($crops[0], $date);
        $aiStage = vayuma_intel_stage_label($bucket['code'], $lang);
    }
    $add($explore, 'explore_next', 'explore_ai',
        vayuma_intel_tr('intel_ex_ai_t', $lang), vayuma_intel_tr('intel_ex_ai_b', $lang, $aiWho, $aiStage),
        vayuma_intel_tr('intel_cta_ai', $lang), VAYUMA_INTEL_AI_ROUTE, 50);
    usort($explore, static fn($a, $b) => [$a['priority_rank'], $a['nudge_key']] <=> [$b['priority_rank'], $b['nudge_key']]);
    $seen = [];
    $explore = array_values(array_filter($explore, static function ($n) use (&$seen): bool {
        $route = strtok((string)$n['target_route'], '?');
        if (isset($seen[$route])) return false;
        $seen[$route] = true;
        return true;
    }));
    $explore = array_slice($explore, 0, VAYUMA_INTEL_MAX_EXPLORE);

    if (empty($profile['show_update_strip'])) $checkOut = [];
    if (empty($profile['show_explore_nudges'])) $explore = [];
    return ['check_out' => $checkOut, 'explore' => $explore];
}

/**
 * Push high-priority intelligence nudges as in-app notifications so they
 * appear in the bell and notification centre even when the farmer isn't on
 * the dashboard. Idempotent: dedupe keys prevent duplicates on retry.
 *
 * Only nudges with priority_rank <= 30 are promoted (urgent/high). Lower
 * priority nudges remain visible only on the dashboard intelligence strip.
 */
/** Daily Intelligence notification budget: at least 2 and at most 3 per farmer per Nairobi day. */
const VAYUMA_INTEL_DAILY_MIN = 2;
const VAYUMA_INTEL_DAILY_MAX = 3;

/** Intelligence notifications already sent to this user today (keys carry the day). */
function vayuma_intel_day_count($conn, int $userId, string $today): int
{
    try {
        $stmt = $conn->prepare('SELECT COUNT(*) AS n FROM farm_notifications WHERE user_id = ? AND dedupe_key LIKE ?');
        if (!$stmt) return 0;
        $pattern = 'intel%:' . $userId . ':' . $today . ':%';
        $stmt->bind_param('is', $userId, $pattern);
        $stmt->execute();
        $n = (int)($stmt->get_result()->fetch_assoc()['n'] ?? 0);
        $stmt->close();
        return $n;
    } catch (Throwable $e) {
        return 0;
    }
}

/** All in-app notifications already created for this member on the Nairobi day. */
function vayuma_intel_total_day_count($conn, int $userId, string $today): int
{
    try {
        $nairobi = new DateTimeZone('Africa/Nairobi');
        $dayStartUtc = (new DateTimeImmutable($today . ' 00:00:00', $nairobi))
            ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $stmt = $conn->prepare('SELECT COUNT(*) AS n FROM farm_notifications WHERE user_id = ? AND created_at >= ?');
        if (!$stmt) return 0;
        $stmt->bind_param('is', $userId, $dayStartUtc);
        $stmt->execute();
        $n = (int)($stmt->get_result()->fetch_assoc()['n'] ?? 0);
        $stmt->close();
        return $n;
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Remaining Intelligence notifications allowed today. Limited by the target
 * maximum (3 per day) and by the platform hard cap (4 per Nairobi day across
 * all notifications, which a member's own max_per_day cannot raise).
 */
function vayuma_intel_day_budget($conn, int $userId, string $today): int
{
    require_once __DIR__ . '/farm_notifications.php';
    $intelLeft = VAYUMA_INTEL_DAILY_MAX - vayuma_intel_day_count($conn, $userId, $today);
    $hardLeft = vayuma_notification_daily_cap() - vayuma_intel_total_day_count($conn, $userId, $today);
    return max(0, min($intelLeft, $hardLeft));
}

/** Deep link into the recommendations screen for one farm (multi-farm safe). */
function vayuma_intel_recommend_route(int $farmId): string
{
    return $farmId > 0 ? 'intelligence.php?farm=' . $farmId . '#insights' : 'intelligence.php#insights';
}

/**
 * Push today's intelligence nudges as in-app notifications (bell + centre).
 * Ordered by priority rank; stops at the daily budget. Quiet hours and the
 * platform cap still apply (vayuma_notification_push). Priority is 'high',
 * never 'urgent', so nudges cannot bypass quiet hours. Dedupe is per day, so a
 * standing nudge can return on a later day but never twice in one day.
 */
function vayuma_intel_push_nudge_notifications(
    $conn,
    int $userId,
    int $farmId,
    array $nudges,
    string $today
): int
{
    if ($userId < 1 || empty($nudges)) {
        return 0;
    }
    require_once __DIR__ . '/farm_notifications.php';

    $budget = vayuma_intel_day_budget($conn, $userId, $today);
    if ($budget <= 0) {
        return 0;
    }
    $nudges = array_values(array_filter($nudges, static fn($n) => is_array($n)));
    usort($nudges, static fn($a, $b) => (int)($a['priority_rank'] ?? 50) <=> (int)($b['priority_rank'] ?? 50));

    $pushed = 0;
    foreach ($nudges as $nudge) {
        if ($pushed >= $budget) break;
        if ((int)($nudge['priority_rank'] ?? 50) > 50) continue; // dashboard-only
        $nudgeKey = (string)($nudge['nudge_key'] ?? '');
        $title = (string)($nudge['title'] ?? '');
        $body = (string)($nudge['body'] ?? '');
        if ($nudgeKey === '' || $title === '' || $body === '') continue;

        $dedupe = 'intel_nudge:' . $userId . ':' . $today . ':' . $nudgeKey;
        $route = (string)($nudge['target_route'] ?? 'intelligence.php');
        // Only allow same-site relative routes (defense in depth).
        if (!preg_match('#^[a-z0-9_]+\.php(\?[A-Za-z0-9_=&%.-]*)?(\#[A-Za-z0-9_-]+)?$#', $route)) {
            $route = vayuma_intel_recommend_route($farmId);
        }
        $ok = vayuma_notification_push(
            $conn, $userId, 'ai_insight', $title, $body, $dedupe, $farmId, null, null,
            [
                'priority' => 'high',
                'action_url' => $route,
                'expires_at' => $today . ' 23:59:59',
            ]
        );
        if ($ok) $pushed++;
    }
    return $pushed;
}

/**
 * Push today's open follow-up steps (daily_farm_todos) as in-app notifications.
 * Each step is a "Next step" card that opens the recommendations screen, where
 * it can be marked done. Same budget and quiet-hour rules as nudges.
 */
function vayuma_intel_push_todo_notifications($conn, int $userId, int $farmId, array $todos, string $today): int
{
    if ($userId < 1 || empty($todos)) {
        return 0;
    }
    require_once __DIR__ . '/farm_notifications.php';

    $budget = vayuma_intel_day_budget($conn, $userId, $today);
    if ($budget <= 0) {
        return 0;
    }
    $pushed = 0;
    foreach ($todos as $todo) {
        if ($pushed >= $budget) break;
        if (!is_array($todo)) continue;
        $todoId = (int)($todo['id'] ?? 0);
        if ($todoId < 1) continue; // only persisted steps can be marked done
        if (in_array((string)($todo['status'] ?? 'pending'), ['completed', 'snoozed'], true)) continue;
        $title = trim((string)($todo['title'] ?? ''));
        if ($title === '') continue;
        $body = trim((string)($todo['description'] ?? ''));
        if ($body === '') $body = trim((string)($todo['why_today'] ?? ''));
        if ($body === '') $body = 'Open your recommendations to see this step and mark it done.';

        $dedupe = 'intel_todo:' . $userId . ':' . $today . ':' . $todoId;
        $ok = vayuma_notification_push(
            $conn, $userId, 'ai_insight', $title, $body, $dedupe, $farmId, null, null,
            [
                'priority' => 'normal',
                'action_url' => vayuma_intel_recommend_route($farmId),
                'expires_at' => $today . ' 23:59:59',
            ]
        );
        if ($ok) $pushed++;
    }
    return $pushed;
}

/**
 * Daily pusher used by the recommendations page, dashboard and API. Sends
 * today's high-priority nudges first, then open follow-up steps, never more
 * than the day budget (target 2–3, hard cap 4). Dedupe is per day, so calling
 * it repeatedly in one day never duplicates a notification. Returns the count
 * pushed; the 2-per-day floor is reached only when enough distinct items exist.
 */
function vayuma_intel_push_daily($conn, int $userId, int $farmId, array $nudges, array $todos, string $today): int
{
    if ($userId < 1 || $farmId < 1) return 0;
    try {
        $pushed = vayuma_intel_push_nudge_notifications($conn, $userId, $farmId, $nudges, $today);
        $pushed += vayuma_intel_push_todo_notifications($conn, $userId, $farmId, $todos, $today);
        return $pushed;
    } catch (Throwable $e) {
        error_log('VAYUMA intelligence daily push skipped: ' . get_class($e));
        return 0;
    }
}

/**
 * Ensure today's nudges exist and are current. Returns
 * ['ok'=>bool,'check_out'=>array,'explore'=>array,'persisted'=>bool].
 */
function vayuma_intel_ensure_nudges($conn, int $userId, int $farmId, array $options = []): array
{
    $empty = ['ok' => false, 'check_out' => [], 'explore' => [], 'persisted' => false];
    $date = (string)($options['date'] ?? vayuma_intel_today());
    $farm = $options['farm'] ?? null;
    if (!$farm) {
        try {
            foreach (vayuma_farmer_farms($conn, $userId) ?? [] as $f) {
                if ((int)$f['id'] === $farmId) {
                    $farm = $f;
                    break;
                }
            }
        } catch (Throwable $e) {
            return $empty;
        }
    }
    if (!$farm) return $empty;
    $lang = vayuma_intel_lang($options['lang'] ?? null);
    $profile = $options['profile'] ?? vayuma_intel_profile($conn, $userId);
    try {
        $crops = $options['crops'] ?? vayuma_farm_crops($conn, $farmId);
    } catch (Throwable $e) {
        $crops = [];
    }
    $wx = $options['weather'] ?? vayuma_intel_weather_day($conn, $farm, $date);
    $built = vayuma_intel_build_nudges($conn, $userId, $farm, $crops, $wx, $date, $profile, $lang);
    if (!vayuma_intel_tables_ready($conn)) {
        return ['ok' => true, 'check_out' => $built['check_out'], 'explore' => $built['explore'], 'persisted' => false];
    }
    try {
        $expires = $date . ' 23:59:59';
        $upsert = $conn->prepare('INSERT INTO intelligence_nudges (user_id, farm_id, nudge_kind, nudge_key, title, body, cta_label, target_route, priority_rank, valid_for_date, expires_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)' .
            ' ON DUPLICATE KEY UPDATE title=VALUES(title), body=VALUES(body), cta_label=VALUES(cta_label), target_route=VALUES(target_route), priority_rank=VALUES(priority_rank), expires_at=VALUES(expires_at)');
        $keys = [];
        if ($upsert) {
            foreach (array_merge($built['check_out'], $built['explore']) as $nudge) {
                $keys[] = $nudge['nudge_key'];
                $kind = $nudge['nudge_kind'];
                $key = $nudge['nudge_key'];
                $title = mb_substr($nudge['title'], 0, 180);
                $body = $nudge['body'];
                $cta = mb_substr($nudge['cta_label'], 0, 80);
                $route = mb_substr($nudge['target_route'], 0, 160);
                $rank = $nudge['priority_rank'];
                $upsert->bind_param('iissssssiss', $userId, $farmId, $kind, $key, $title, $body, $cta, $route, $rank, $date, $expires);
                $upsert->execute();
            }
            $upsert->close();
        }

        // Push high-priority nudges as in-app notifications (bell + centre).
        // Best-effort: failures are logged but never break the nudge build.
        try {
            $pushed = vayuma_intel_push_nudge_notifications(
                $conn,
                $userId,
                $farmId,
                array_merge($built['check_out'], $built['explore']),
                $date
            );
            if ($pushed > 0) {
                error_log('VAYUMA intelligence nudges pushed: ' . $pushed);
            }
        } catch (Throwable $pushError) {
            error_log('VAYUMA intelligence nudge push skipped: ' . $pushError->getMessage());
        }

        // Prune stale, unseen rows; dismissed / clicked history stays.
        if ($keys) {
            $placeholders = implode(',', array_fill(0, count($keys), '?'));
            $prune = $conn->prepare("DELETE FROM intelligence_nudges WHERE user_id=? AND valid_for_date=? AND is_dismissed=0 AND clicked_at IS NULL AND nudge_key NOT IN ($placeholders)");
            if ($prune) {
                $bindValues = array_merge([$userId, $date], $keys);
                $bindRefs = [];
                foreach ($bindValues as $i => $value) $bindRefs[$i] = &$bindValues[$i];
                $prune->bind_param('is' . str_repeat('s', count($keys)), ...$bindRefs);
                $prune->execute();
                $prune->close();
            }
        }
        $stmt = $conn->prepare('SELECT id, farm_id, nudge_kind, nudge_key, title, body, cta_label, target_route, priority_rank, is_seen, clicked_at FROM intelligence_nudges WHERE user_id=? AND valid_for_date=? AND is_dismissed=0 ORDER BY priority_rank ASC, id ASC LIMIT 12');
        $checkOut = [];
        $explore = [];
        if ($stmt) {
            $stmt->bind_param('is', $userId, $date);
            $stmt->execute();
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
                if (($row['nudge_kind'] ?? '') === 'explore_next') $explore[] = $row;
                else $checkOut[] = $row;
            }
            $stmt->close();
        }
        return ['ok' => true, 'check_out' => array_slice($checkOut, 0, VAYUMA_INTEL_MAX_CHECKOUT),
            'explore' => array_slice($explore, 0, VAYUMA_INTEL_MAX_EXPLORE), 'persisted' => true];
    } catch (Throwable $e) {
        error_log('VAYUMA intelligence nudges unavailable: ' . get_class($e));
        return ['ok' => true, 'check_out' => $built['check_out'], 'explore' => $built['explore'], 'persisted' => false];
    }
}

/** Dismiss (or record a click on) one owned nudge. */
function vayuma_intel_nudge_act($conn, int $userId, int $nudgeId, string $action, ?string $lang = null): array
{
    $lang = vayuma_intel_lang($lang);
    if (!in_array($action, ['dismiss', 'click'], true)) {
        return ['ok' => false, 'code' => 400, 'error' => vayuma_intel_tr('intel_err_invalid', $lang)];
    }
    if (!vayuma_intel_tables_ready($conn)) {
        return ['ok' => false, 'code' => 503, 'error' => vayuma_intel_tr('intel_err_unavailable', $lang)];
    }
    try {
        $stmt = $conn->prepare('SELECT id, farm_id, nudge_key FROM intelligence_nudges WHERE id=? AND user_id=? LIMIT 1');
        if (!$stmt) return ['ok' => false, 'code' => 503, 'error' => vayuma_intel_tr('intel_err_unavailable', $lang)];
        $stmt->bind_param('ii', $nudgeId, $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
        if (!$row) return ['ok' => false, 'code' => 404, 'error' => vayuma_intel_tr('intel_err_not_found', $lang)];
        $upd = $action === 'dismiss'
            ? $conn->prepare('UPDATE intelligence_nudges SET is_dismissed=1 WHERE id=? AND user_id=?')
            : $conn->prepare('UPDATE intelligence_nudges SET clicked_at=COALESCE(clicked_at, NOW(6)), is_seen=1 WHERE id=? AND user_id=?');
        if (!$upd) return ['ok' => false, 'code' => 503, 'error' => vayuma_intel_tr('intel_err_unavailable', $lang)];
        $upd->bind_param('ii', $nudgeId, $userId);
        $upd->execute();
        $upd->close();
        vayuma_intel_feedback($conn, $userId, isset($row['farm_id']) ? (int)$row['farm_id'] : null,
            $action === 'dismiss' ? 'nudge_dismissed' : 'nudge_clicked', null, $nudgeId, ['nudge_key' => (string)$row['nudge_key']]);
        return ['ok' => true, 'code' => 200, 'farm_id' => (int)($row['farm_id'] ?? 0)];
    } catch (Throwable $e) {
        return ['ok' => false, 'code' => 503, 'error' => vayuma_intel_tr('intel_err_unavailable', $lang)];
    }
}

/* =====================================================================
   Enhanced Intelligence: Multi-day forecasting, cross-enterprise
   correlations, seasonal reminders, predictive insights.
   ===================================================================== */

/**
 * Multi-day weather forecast for spray/planting/harvest windows.
 * Returns days where conditions meet specified gates over the next 7 days.
 * Cache-only: uses the weather service cache, never triggers network on page
 * render. Falls back gracefully when forecast data is unavailable.
 */
function vayuma_intel_weather_forecast($conn, array $farm, string $startDate, int $days = 7): array
{
    $out = [];
    try {
        $weather = vayuma_agro_weather($conn, $farm, ['network' => false, 'budget' => VAYUMA_AGRO_WEATHER_BUDGET_S]);
    } catch (Throwable $e) {
        return $out;
    }
    $forecastDays = is_array($weather['days'] ?? null) ? $weather['days'] : [];
    $startTs = strtotime($startDate);
    if ($startTs === false) return $out;
    for ($i = 0; $i < $days; $i++) {
        $dayTs = $startTs + ($i * 86400);
        $dayStr = date('Y-m-d', $dayTs);
        $day = $forecastDays[$dayStr] ?? null;
        if (!is_array($day)) continue;
        $out[] = [
            'date' => $dayStr,
            'day_label' => date('D', $dayTs),
            'rain_prob' => isset($day['rain_probability']) && is_numeric($day['rain_probability']) ? (float)$day['rain_probability'] : null,
            'rain_mm' => isset($day['rain_mm']) && is_numeric($day['rain_mm']) ? (float)$day['rain_mm'] : null,
            'tmax' => isset($day['t_max']) && is_numeric($day['t_max']) ? (float)$day['t_max'] : null,
            'tmin' => isset($day['t_min']) && is_numeric($day['t_min']) ? (float)$day['t_min'] : null,
            'wind' => isset($day['wind_max']) && is_numeric($day['wind_max']) ? (float)$day['wind_max'] : null,
            'humidity' => isset($day['humidity']) && is_numeric($day['humidity']) ? (float)$day['humidity'] : null,
        ];
    }
    return $out;
}

/**
 * Find the best spray windows in the forecast.
 * Returns days where wind <= limit AND rain probability < limit AND measured data exists.
 */
function vayuma_intel_spray_windows(array $forecast, int $windLimit = VAYUMA_AGRO_SPRAY_WIND_KMH, int $rainLimit = VAYUMA_AGRO_RAIN_ADVISORY_PCT): array
{
    $windows = [];
    foreach ($forecast as $day) {
        if ($day['wind'] === null || $day['rain_prob'] === null) continue;
        if ($day['wind'] <= $windLimit && $day['rain_prob'] < $rainLimit) {
            $windows[] = $day;
        }
    }
    return $windows;
}

/**
 * Find hold days (spray not recommended) in the forecast.
 */
function vayuma_intel_spray_holds(array $forecast, int $windLimit = VAYUMA_AGRO_SPRAY_WIND_KMH, int $rainLimit = VAYUMA_AGRO_RAIN_ADVISORY_PCT): array
{
    $holds = [];
    foreach ($forecast as $day) {
        if ($day['wind'] === null && $day['rain_prob'] === null) continue;
        $hold = false;
        if ($day['wind'] !== null && $day['wind'] > $windLimit) $hold = true;
        if ($day['rain_prob'] !== null && $day['rain_prob'] >= $rainLimit) $hold = true;
        if ($day['rain_mm'] !== null && $day['rain_mm'] >= 8) $hold = true;
        if ($hold) $holds[] = $day;
    }
    return $holds;
}

/**
 * Cross-enterprise correlation insights.
 * Detects when multiple enterprises reach key stages simultaneously,
 * or when harvest timing overlaps with market opportunity windows.
 * Returns insight arrays with titles, bodies, and suggested routes.
 */
function vayuma_intel_cross_enterprise_insights(array $crops, array $stageRows, string $today, ?string $lang = null): array
{
    $lang = vayuma_intel_lang($lang);
    $insights = [];
    $harvestReady = [];
    $plantingReady = [];
    $topdressReady = [];
    $floweringReady = [];

    foreach ($crops as $crop) {
        $entId = (int)($crop['id'] ?? 0);
        if ($entId < 1) continue;
        $bucket = vayuma_intel_stage_bucket($crop, $today, $stageRows);
        $code = $bucket['code'];
        $name = vayuma_intel_enterprise_label($crop['crop_key'] ?? '', $lang, (string)($crop['crop_name'] ?? ''));

        if (in_array($code, ['maturity', 'harvest'], true)) {
            $harvestReady[] = ['id' => $entId, 'name' => $name, 'crop' => $crop];
        }
        if ($code === 'planned') {
            $plantingReady[] = ['id' => $entId, 'name' => $name, 'crop' => $crop];
        }
        if ($code === 'vegetative') {
            $topdressReady[] = ['id' => $entId, 'name' => $name, 'crop' => $crop];
        }
        if ($code === 'flowering') {
            $floweringReady[] = ['id' => $entId, 'name' => $name, 'crop' => $crop];
        }
    }

    // Multiple harvests ready at once: market glut warning / bundling opportunity
    if (count($harvestReady) >= 2) {
        $names = array_map(fn($h) => $h['name'], $harvestReady);
        $insights[] = [
            'kind' => 'cross_enterprise_harvest',
            'title' => vayuma_intel_tr('intel_ce_harvest_t', $lang),
            'body' => vayuma_intel_tr('intel_ce_harvest_b', $lang, implode(', ', array_slice($names, 0, 3))),
            'cta_label' => vayuma_intel_tr('intel_cta_market', $lang),
            'target_route' => 'market_connect.php',
            'priority_rank' => 25,
            'nudge_key' => 'ce_harvest_' . $today,
        ];
    }

    // Multiple plantings ready: calendar generation urgency
    if (count($plantingReady) >= 2 && count($harvestReady) === 0) {
        $names = array_map(fn($p) => $p['name'], $plantingReady);
        $insights[] = [
            'kind' => 'cross_enterprise_planting',
            'title' => vayuma_intel_tr('intel_ce_planting_t', $lang),
            'body' => vayuma_intel_tr('intel_ce_planting_b', $lang, implode(', ', array_slice($names, 0, 3))),
            'cta_label' => vayuma_intel_tr('intel_cta_calendar', $lang),
            'target_route' => 'calendar.php',
            'priority_rank' => 30,
            'nudge_key' => 'ce_planting_' . $today,
        ];
    }

    // Multiple top-dress ready: input budgeting insight
    if (count($topdressReady) >= 2) {
        $names = array_map(fn($t) => $t['name'], $topdressReady);
        $insights[] = [
            'kind' => 'cross_enterprise_topdress',
            'title' => vayuma_intel_tr('intel_ce_topdress_t', $lang),
            'body' => vayuma_intel_tr('intel_ce_topdress_b', $lang, count($topdressReady), implode(', ', array_slice($names, 0, 3))),
            'cta_label' => vayuma_intel_tr('intel_cta_calendar', $lang),
            'target_route' => 'calendar.php',
            'priority_rank' => 35,
            'nudge_key' => 'ce_topdress_' . $today,
        ];
    }

    return $insights;
}

/**
 * Seasonal reminders based on county climate patterns.
 * Returns county-appropriate seasonal tasks (planting windows, input
 * procurement, market timing) derived from the farm's county and the
 * current date.
 */
function vayuma_intel_seasonal_reminders(?array $farm, string $today, ?string $lang = null): array
{
    $lang = vayuma_intel_lang($lang);
    $reminders = [];
    if (!$farm) return $reminders;
    $county = strtolower(trim((string)($farm['county_name'] ?? '')));
    $month = (int)date('m', strtotime($today));

    // Long rains season (March-May): planting window for most of Kenya
    if ($month >= 3 && $month <= 5) {
        $reminders[] = [
            'kind' => 'seasonal_planting',
            'title' => vayuma_intel_tr('intel_season_long_rains_t', $lang),
            'body' => vayuma_intel_tr('intel_season_long_rains_b', $lang),
            'cta_label' => vayuma_intel_tr('intel_cta_calendar', $lang),
            'target_route' => 'calendar.php',
            'priority_rank' => 18,
            'nudge_key' => 'season_planting_' . $today,
        ];
    }

    // Short rains season (October-December): second planting window
    if ($month >= 10 && $month <= 12) {
        $reminders[] = [
            'kind' => 'seasonal_short_rains',
            'title' => vayuma_intel_tr('intel_season_short_rains_t', $lang),
            'body' => vayuma_intel_tr('intel_season_short_rains_b', $lang),
            'cta_label' => vayuma_intel_tr('intel_cta_calendar', $lang),
            'target_route' => 'calendar.php',
            'priority_rank' => 20,
            'nudge_key' => 'season_short_rains_' . $today,
        ];
    }

    // Dry season (January-February): input procurement and soil prep
    if ($month === 1 || $month === 2) {
        $reminders[] = [
            'kind' => 'seasonal_dry_season',
            'title' => vayuma_intel_tr('intel_season_dry_t', $lang),
            'body' => vayuma_intel_tr('intel_season_dry_b', $lang),
            'cta_label' => vayuma_intel_tr('intel_cta_market', $lang),
            'target_route' => 'market_connect.php',
            'priority_rank' => 22,
            'nudge_key' => 'season_dry_' . $today,
        ];
    }

    // Harvest peak (June-August): market listing reminder
    if ($month >= 6 && $month <= 8) {
        $reminders[] = [
            'kind' => 'seasonal_harvest_peak',
            'title' => vayuma_intel_tr('intel_season_harvest_t', $lang),
            'body' => vayuma_intel_tr('intel_season_harvest_b', $lang),
            'cta_label' => vayuma_intel_tr('intel_cta_list', $lang),
            'target_route' => 'add_produce.php',
            'priority_rank' => 15,
            'nudge_key' => 'season_harvest_' . $today,
        ];
    }

    return $reminders;
}

/**
 * Predictive yield insights based on acreage, stage, and crop profile.
 * Returns estimate bands (conservative / expected / optimistic) with
 * actionable next steps. Never invents: returns empty when data is missing.
 */
function vayuma_intel_predictive_yield(array $crop, array $stageRows, string $today, ?string $lang = null): ?array
{
    $lang = vayuma_intel_lang($lang);
    $acreage = isset($crop['acreage']) && is_numeric($crop['acreage']) ? (float)$crop['acreage'] : null;
    $targetYield = isset($crop['target_yield']) && is_numeric($crop['target_yield']) ? (float)$crop['target_yield'] : null;
    $unit = trim((string)($crop['target_yield_unit'] ?? ''));
    $plantingDate = isset($crop['planting_date']) ? (string)$crop['planting_date'] : null;

    if ($acreage === null || $acreage <= 0 || $plantingDate === null) return null;

    $profile = ['type' => 'annual', 'days' => 110, 'yield_per_acre' => null];
    if (function_exists('vayuma_agro_crop_profile')) {
        $profile = vayuma_agro_crop_profile((string)($crop['crop_name'] ?? ''), $crop['crop_category'] ?? null);
    }
    $yieldPerAcre = $profile['yield_per_acre'] ?? null;
    if ($yieldPerAcre === null || !is_numeric($yieldPerAcre)) return null;

    $daysPlanted = (int)floor((strtotime($today) - strtotime($plantingDate)) / 86400);
    $cycleDays = (int)($profile['days'] ?? 110);
    $progressPct = min(100, max(0, round(($daysPlanted / $cycleDays) * 100)));

    $conservative = round($acreage * $yieldPerAcre * 0.70, 1);
    $expected = round($acreage * $yieldPerAcre, 1);
    $optimistic = round($acreage * $yieldPerAcre * 1.30, 1);

    $daysToHarvest = $cycleDays - $daysPlanted;

    return [
        'crop_name' => (string)($crop['crop_name'] ?? ''),
        'acreage' => $acreage,
        'unit' => $unit,
        'progress_pct' => $progressPct,
        'days_to_harvest' => max(0, $daysToHarvest),
        'yield_conservative' => $conservative,
        'yield_expected' => $expected,
        'yield_optimistic' => $optimistic,
        'yield_unit' => $unit,
        'target_yield' => $targetYield,
        'target_unit' => $unit,
        'on_track' => $targetYield !== null && $expected >= $targetYield * 0.80,
    ];
}

/**
 * Build smart groups: cluster related recommendations into action bundles
 * so the farmer sees "This week: spray + top-dress + market" as one flow
 * instead of isolated items.
 */
function vayuma_intel_build_smart_groups(array $todos, array $nudges, array $insights, ?string $lang = null): array
{
    $lang = vayuma_intel_lang($lang);
    $groups = [];

    // Weather + action group: spray window + spray-related todos
    $sprayTodos = array_values(array_filter($todos, fn($t) => str_contains((string)($t['rule_code'] ?? ''), 'spray')));
    $weatherNudges = array_values(array_filter($nudges, fn($n) => str_contains((string)($n['nudge_key'] ?? ''), 'spray')));
    if ($sprayTodos || $weatherNudges) {
        $groups[] = [
            'kind' => 'smart_weather_action',
            'title' => vayuma_intel_tr('intel_sg_weather_t', $lang),
            'body' => vayuma_intel_tr('intel_sg_weather_b', $lang),
            'items' => array_merge(array_slice($sprayTodos, 0, 3), array_slice($weatherNudges, 0, 2)),
            'cta_label' => vayuma_intel_tr('intel_cta_weather', $lang),
            'target_route' => 'weather.php',
            'priority_rank' => 10,
        ];
    }

    // Harvest + market group: harvest-ready todos + market nudges
    $harvestTodos = array_values(array_filter($todos, fn($t) => in_array((string)($t['rule_code'] ?? ''), ['harvest_list', 'market_list'], true)));
    $marketNudges = array_values(array_filter($nudges, fn($n) => str_contains((string)($n['nudge_key'] ?? ''), 'market')));
    if ($harvestTodos || $marketNudges) {
        $groups[] = [
            'kind' => 'smart_harvest_market',
            'title' => vayuma_intel_tr('intel_sg_harvest_t', $lang),
            'body' => vayuma_intel_tr('intel_sg_harvest_b', $lang),
            'items' => array_merge(array_slice($harvestTodos, 0, 3), array_slice($marketNudges, 0, 2)),
            'cta_label' => vayuma_intel_tr('intel_cta_list', $lang),
            'target_route' => 'add_produce.php',
            'priority_rank' => 12,
        ];
    }

    // Calendar + planting group: planning todos + calendar nudges
    $plantingTodos = array_values(array_filter($todos, fn($t) => str_contains((string)($t['rule_code'] ?? ''), 'plant')));
    $calendarNudges = array_values(array_filter($nudges, fn($n) => str_contains((string)($n['nudge_key'] ?? ''), 'calendar')));
    if ($plantingTodos || $calendarNudges) {
        $groups[] = [
            'kind' => 'smart_calendar_plan',
            'title' => vayuma_intel_tr('intel_sg_calendar_t', $lang),
            'body' => vayuma_intel_tr('intel_sg_calendar_b', $lang),
            'items' => array_merge(array_slice($plantingTodos, 0, 3), array_slice($calendarNudges, 0, 2)),
            'cta_label' => vayuma_intel_tr('intel_cta_calendar', $lang),
            'target_route' => 'calendar.php',
            'priority_rank' => 14,
        ];
    }

    usort($groups, fn($a, $b) => $a['priority_rank'] <=> $b['priority_rank']);
    return $groups;
}

/**
 * Enhanced intelligence: combines todos, nudges, cross-enterprise insights,
 * seasonal reminders, yield predictions, and smart groups into a single
 * premium intelligence package. All components degrade gracefully.
 */
function vayuma_intel_build_enhanced($conn, int $userId, int $farmId, array $options = []): array
{
    $lang = vayuma_intel_lang($options['lang'] ?? null);
    $date = (string)($options['date'] ?? vayuma_intel_today());
    $farm = $options['farm'] ?? null;
    if (!$farm) {
        try {
            foreach (vayuma_farmer_farms($conn, $userId) ?? [] as $f) {
                if ((int)$f['id'] === $farmId) {
                    $farm = $f;
                    break;
                }
            }
        } catch (Throwable $e) {
            $farm = null;
        }
    }
    if (!$farm) return ['ok' => false, 'error' => 'farm_not_found'];

    $profile = $options['profile'] ?? vayuma_intel_profile($conn, $userId);
    try {
        $crops = $options['crops'] ?? vayuma_farm_crops($conn, $farmId);
    } catch (Throwable $e) {
        $crops = [];
    }
    $wx = $options['weather'] ?? vayuma_intel_weather_day($conn, $farm, $date);
    $stageRows = vayuma_intel_stage_rows($conn, $farmId);

    // Base todos and nudges
    $planKeys = $options['plan_keys'] ?? [];
    $todos = vayuma_intel_build_todos($crops, $wx, $date, $profile, $planKeys, $stageRows, $lang);
    $nudgeResult = vayuma_intel_build_nudges($conn, $userId, $farm, $crops, $wx, $date, $profile, $lang);

    // Enhanced layers
    $forecast = vayuma_intel_weather_forecast($conn, $farm, $date, 7);
    $sprayWindows = vayuma_intel_spray_windows($forecast);
    $sprayHolds = vayuma_intel_spray_holds($forecast);
    $crossInsights = vayuma_intel_cross_enterprise_insights($crops, $stageRows, $date, $lang);
    $seasonalReminders = vayuma_intel_seasonal_reminders($farm, $date, $lang);
    $yieldPredictions = [];
    foreach ($crops as $crop) {
        $pred = vayuma_intel_predictive_yield($crop, $stageRows, $date, $lang);
        if ($pred) $yieldPredictions[] = $pred;
    }
    $smartGroups = vayuma_intel_build_smart_groups($todos, $nudgeResult['check_out'], $crossInsights, $lang);

    return [
        'ok' => true,
        'date' => $date,
        'farm' => $farm,
        'profile' => $profile,
        'todos' => $todos,
        'check_out' => $nudgeResult['check_out'],
        'explore' => $nudgeResult['explore'],
        'forecast' => $forecast,
        'spray_windows' => $sprayWindows,
        'spray_holds' => $sprayHolds,
        'cross_insights' => $crossInsights,
        'seasonal_reminders' => $seasonalReminders,
        'yield_predictions' => $yieldPredictions,
        'smart_groups' => $smartGroups,
        'weather' => $wx,
    ];
}

function vayuma_intel_route_label(string $route, ?string $lang = null): string
{
    $base = strtok($route, '?') ?: $route;
    $key = match ($base) {
        'calendar.php' => 'intel_go_calendar',
        'crop_health.php' => 'intel_go_crop_health',
        'weather.php' => 'intel_go_weather',
        'add_produce.php' => 'intel_go_add_produce',
        'market_connect.php' => 'intel_go_market',
        'crops_enterprises.php' => 'intel_go_enterprises',
        'feature_access.php' => 'intel_go_ai',
        default => null,
    };
    return $key ? vayuma_intel_tr($key, $lang) : '';
}

/**
 * The daily To-Dos card (embeds after the checklist inside the hub schedule
 * card). Options: csrf, farm_id, lang, experience, persisted, explore,
 * plan_open (daily-plan open count for the rest-day rule).
 */
function vayuma_intel_render_todos(array $todos, array $options = []): string
{
    $h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $lang = vayuma_intel_lang($options['lang'] ?? null);
    $farmId = (int)($options['farm_id'] ?? 0);
    $persisted = !empty($options['persisted']);
    $experience = (string)($options['experience'] ?? 'beginner');
    if (!in_array($experience, ['beginner', 'intermediate', 'experienced'], true)) $experience = 'beginner';
    $explore = array_values(array_filter((array)($options['explore'] ?? [])));
    $open = 0;
    $done = 0;
    foreach ($todos as $t) {
        if (($t['status'] ?? 'pending') === 'completed') $done++;
        else $open++;
    }
    // Empty lists render nothing by default (API fragments stay lean), but
    // the dashboard forces the card so "Farm To-Dos for today" is always
    // visible for a registered farm — with an honest empty state instead of
    // a silently missing section.
    $force = !empty($options['force']);
    if (!$todos && !$explore && !$force) return '';
    $planOpen = (int)($options['plan_open'] ?? 0);

    $check = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12.5l4.2 4.2L19 7"/></svg>';
    $snooze = '<svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="12" cy="13" r="8"/><path d="M12 9.5V13l2.4 1.6M9 2.5h6"/></svg>';
    $spark = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 3l1.8 4.9L19 9.7l-5.2 1.8L12 16.4l-1.8-4.9L5 9.7l5.2-1.8z"/></svg>';

    $html = '<section class="vy-intel" id="vy-intel" data-intel data-farm="' . $farmId . '" data-csrf="' . $h($options['csrf'] ?? '') . '"'
        . ' data-msg-saved="' . $h(vayuma_intel_tr('intel_saved', $lang)) . '"'
        . ' data-msg-progress="' . $h(vayuma_intel_tr('intel_progress', $lang)) . '"'
        . ' data-msg-done-all="' . $h(vayuma_intel_tr('intel_done_all', $lang)) . '"'
        . ' aria-labelledby="vy-intel-title">';
    $html .= '<header class="vy-intel__head"><div class="vy-intel__title-wrap"><span class="vy-intel__icon" aria-hidden="true">' . $spark . '</span>'
        . '<div><h3 id="vy-intel-title">' . $h(vayuma_intel_tr('intel_todos_title', $lang)) . '</h3>'
        . '<p class="vy-intel__sub">' . $h(vayuma_intel_tr('intel_todos_sub', $lang)) . '</p></div></div>';
    // Experience detail control (compact segmented group in the card header).
    $html .= '<div class="vy-intel__exp" role="group" aria-label="' . $h(vayuma_intel_tr('intel_exp_label', $lang)) . '">';
    foreach (['beginner', 'intermediate', 'experienced'] as $level) {
        $html .= '<button type="button" class="vy-intel__exp-btn' . ($level === $experience ? ' is-active' : '') . '" data-intel-exp="' . $level . '"'
            . ' aria-pressed="' . ($level === $experience ? 'true' : 'false') . '"' . ($persisted ? '' : ' disabled') . '>'
            . $h(vayuma_intel_tr('intel_exp_' . $level, $lang)) . '</button>';
    }
    $html .= '</div></header>';
    $countText = !$todos ? '' : ($open === 0 ? vayuma_intel_tr('intel_done_all', $lang) : vayuma_intel_tr('intel_progress', $lang, $open, $done));
    $html .= '<p class="vy-intel__count" data-intel-count>' . $h($countText) . '</p>';
    $html .= '<p class="vy-intel__status" role="status" aria-live="polite" data-intel-status></p>';

    if (!$todos) {
        if (!empty($options['has_enterprises'])) {
            // Enterprises exist but nothing is due today: rest-day line only
            // when the daily checklist is genuinely free too.
            if ($planOpen === 0) {
                $html .= '<p class="vy-intel__rest">' . $h(vayuma_intel_tr('intel_rest_day', $lang)) . '</p>';
            } else {
                $html .= '<p class="vy-intel__rest vy-intel__empty">' . $h(vayuma_intel_tr('intel_todos_empty_day', $lang))
                    . ' <a href="calendar.php">' . $h(vayuma_intel_tr('intel_todos_empty_cta_calendar', $lang)) . ' →</a></p>';
            }
        } else {
            // No crops/livestock yet: the engine has nothing to pick from —
            // say so and offer the one action that unlocks daily tasks.
            $cropsHref = 'crops_enterprises.php' . ($farmId > 0 ? '?farm_id=' . $farmId : '');
            $html .= '<p class="vy-intel__rest vy-intel__empty">' . $h(vayuma_intel_tr('intel_todos_empty_crops', $lang))
                . ' <a href="' . $h($cropsHref) . '">' . $h(vayuma_intel_tr('intel_todos_empty_cta_crops', $lang)) . ' →</a></p>';
        }
    } else {
        $html .= '<ul class="vy-intel__list">';
        foreach ($todos as $todo) {
            $status = (string)($todo['status'] ?? 'pending');
            $isDone = $status === 'completed';
            $isSnoozed = $status === 'snoozed';
            $id = (int)($todo['id'] ?? 0);
            $html .= '<li class="vy-intel__item' . ($isDone ? ' is-done' : '') . ($isSnoozed ? ' is-snoozed' : '') . '" data-todo="' . $id . '">';
            if ($persisted && $id > 0) {
                $html .= '<button type="button" class="vy-intel__check" data-intel-toggle aria-pressed="' . ($isDone ? 'true' : 'false') . '" aria-label="' . $h($todo['title']) . '">' . $check . '</button>';
            }
            $html .= '<div class="vy-intel__body">';
            if (!empty($todo['badge_label'])) $html .= '<span class="vy-intel__badge">' . $h($todo['badge_label']) . '</span>';
            $html .= '<strong class="vy-intel__title">' . $h($todo['title']) . '</strong>';
            if (!empty($todo['why_today'])) $html .= '<span class="vy-intel__why">' . $h($todo['why_today']) . '</span>';
            if (!empty($todo['description'])) $html .= '<span class="vy-intel__desc">' . $h($todo['description']) . '</span>';
            if (!empty($todo['weather_status_note'])) $html .= '<span class="vy-intel__wx">' . $h($todo['weather_status_note']) . '</span>';
            if ($isSnoozed && !empty($todo['snoozed_until_date'])) {
                $html .= '<span class="vy-intel__snoozed">' . $h(vayuma_intel_tr('intel_snoozed_until', $lang, vayuma_intel_date_label((string)$todo['snoozed_until_date'], $lang))) . '</span>';
            }
            $links = '';
            $route = (string)($todo['target_route'] ?? '');
            $routeLabel = $route !== '' ? vayuma_intel_route_label($route, $lang) : '';
            if ($route !== '' && $routeLabel !== '') $links .= '<a class="vy-intel__link" href="' . $h($route) . '">' . $h($routeLabel) . '</a>';
            if (!empty($todo['ai_prefill_prompt'])) {
                $links .= '<a class="vy-intel__link vy-intel__link--ai" href="' . $h(VAYUMA_INTEL_AI_ROUTE) . '">' . $h(vayuma_intel_tr('intel_ask_ai', $lang)) . '</a>';
            }
            if ($links !== '') $html .= '<span class="vy-intel__links">' . $links . '</span>';
            $html .= '</div>';
            if ($persisted && $id > 0 && !$isDone) {
                $html .= '<button type="button" class="vy-intel__snooze" data-intel-snooze aria-label="' . $h(vayuma_intel_tr('intel_snooze', $lang) . ': ' . $todo['title']) . '" title="' . $h(vayuma_intel_tr('intel_snooze', $lang)) . '">' . $snooze . '</button>';
            }
            $html .= '</li>';
        }
        $html .= '</ul>';
    }
    if (!$persisted) $html .= '<p class="vy-intel__note">' . $h(vayuma_intel_tr('intel_unpersisted_note', $lang)) . '</p>';

    if ($explore) {
        $html .= '<footer class="vy-intel__explore"><span class="vy-intel__explore-title">' . $h(vayuma_intel_tr('intel_explore_title', $lang)) . '</span><span class="vy-intel__chips">';
        foreach ($explore as $nudge) {
            $nid = (int)($nudge['id'] ?? 0);
            $html .= '<a class="vy-intel__chip" href="' . $h($nudge['target_route']) . '"'
                . ($persisted && $nid > 0 ? ' data-nudge-click="' . $nid . '"' : '')
                . ' title="' . $h($nudge['body']) . '">' . $h($nudge['cta_label']) . '</a>';
        }
        $html .= '</span></footer>';
    }
    return $html . '</section>';
}

/**
 * The "Check out / New updates" strip (renders above the Bento grid when
 * real updates exist). Options: csrf, farm_id, lang, persisted.
 */
function vayuma_intel_render_strip(array $nudges, array $options = []): string
{
    $nudges = array_values($nudges);
    if (!$nudges) return '';
    $h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $lang = vayuma_intel_lang($options['lang'] ?? null);
    $farmId = (int)($options['farm_id'] ?? 0);
    $persisted = !empty($options['persisted']);
    $close = '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6L6 18"/></svg>';
    $bell = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M6 9a6 6 0 1 1 12 0c0 5 2 6 2 6H4s2-1 2-6"/><path d="M10 20a2 2 0 0 0 4 0"/></svg>';

    $html = '<section class="vy-intel-strip" id="vy-intel-strip" data-intel-strip data-farm="' . $farmId . '" data-csrf="' . $h($options['csrf'] ?? '') . '"'
        . ' aria-label="' . $h(vayuma_intel_tr('intel_strip_title', $lang)) . '">';
    $html .= '<header class="vy-intel-strip__head"><span class="vy-intel-strip__icon" aria-hidden="true">' . $bell . '</span>'
        . '<h2 class="vy-intel-strip__title">' . $h(vayuma_intel_tr('intel_strip_title', $lang)) . '</h2></header>';
    $html .= '<ul class="vy-intel-strip__list">';
    foreach ($nudges as $nudge) {
        $nid = (int)($nudge['id'] ?? 0);
        $isNew = empty($nudge['is_seen']) && empty($nudge['clicked_at']);
        $html .= '<li class="vy-intel-strip__item" data-nudge="' . $nid . '">';
        if ($isNew) $html .= '<span class="vy-dot vy-dot--amber" aria-hidden="true"></span>';
        $html .= '<div class="vy-intel-strip__body"><strong>' . $h($nudge['title']) . '</strong><span>' . $h($nudge['body']) . '</span></div>'
            . '<a class="vy-intel-strip__cta" href="' . $h($nudge['target_route']) . '"'
            . ($persisted && $nid > 0 ? ' data-nudge-click="' . $nid . '"' : '') . '>' . $h($nudge['cta_label']) . ' →</a>';
        if ($persisted && $nid > 0) {
            $html .= '<button type="button" class="vy-intel-strip__dismiss" data-nudge-dismiss="' . $nid . '" aria-label="' . $h(vayuma_intel_tr('intel_dismiss', $lang) . ': ' . $nudge['title']) . '">' . $close . '</button>';
        }
        $html .= '</li>';
    }
    return $html . '</ul></section>';
}
