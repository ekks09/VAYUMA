<?php
declare(strict_types=1);

/**
 * VAYUMA — Dashboard Sync Engine ("Save Once, Sync Daily To-Dos Immediately").
 *
 * Whenever setup completes (setup_wizard.php) or settings are saved
 * (profile.php, farm_edit.php via auth/update_farm.php, crops_enterprises.php
 * via auth/update_farm_crops.php), syncFarmerDashboardState() runs so
 * farmer_dashboard.php, calendar.php and notifications.php share one unified
 * truth anchored strictly to Africa/Nairobi (EAT).
 *
 * Connection: the app-wide mysqli link from config/db.php (TLS-verified).
 * Every query is a prepared statement. This file is a side-effect-free
 * function library: including it never touches the database, so the CLI
 * suite (tests/setup_wizard_sync_tests.php) can exercise the pure builders
 * without a database or a session.
 *
 * Schema map (database/migrations/2026_12_setup_wizard_sync.sql):
 *   - farmer_intelligence_profiles gained primary_farm_id, setup_current_step,
 *     setup_completed_at, last_synced_at. The language column keeps its
 *     existing name preferred_language.
 *   - enterprise_stage_states gained user_id, enterprise_category,
 *     anchor_type, next_recommended_action. The spec's enterprise_code and
 *     cycle_anchor_date reuse the existing enterprise_key / reference_date
 *     columns (aliased in SQL below) so the intelligence engine
 *     (lib/farm_intelligence.php) and this sync engine never disagree.
 *   - farmer_daily_tasks is new: the materialized daily checklist.
 *
 * Transaction ownership: mysqli has no nested transactions, so callers that
 * already hold one (setup_wizard.php, profile.php) pass
 * $joinOuterTransaction = true and own the commit/rollback. Standalone
 * callers (legacy save handlers, tooling) use the default and get their own
 * transaction inside the sync.
 */

/* ------------------------------------------------------------------ EAT -- */

/** Current moment on the Africa/Nairobi calendar (never the server zone). */
require_once __DIR__ . '/../lib/crop_stage_service.php';

function vayuma_sync_now_eat(): DateTimeImmutable
{
    return new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi'));
}

/** Today as YYYY-MM-DD on the Africa/Nairobi calendar. */
function vayuma_sync_today_eat(): string
{
    return vayuma_sync_now_eat()->format('Y-m-d');
}

/** DATETIME stamp on the Africa/Nairobi calendar for lifecycle columns. */
function vayuma_sync_datetime_eat(): string
{
    return vayuma_sync_now_eat()->format('Y-m-d H:i:s');
}

/**
 * Validate a cycle-anchor date on the Africa/Nairobi calendar: a real
 * calendar day, at most 5 years back, at most 120 days ahead (a booked
 * future planting/calving). Returns YYYY-MM-DD or null.
 */
function vayuma_sync_anchor_date_valid($raw): ?string
{
    if (!is_string($raw)) return null;
    $raw = trim($raw);
    if ($raw === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $raw)) return null;
    try {
        $tz = new DateTimeZone('Africa/Nairobi');
        // Compare whole calendar days: a +120-day booking must not fail
        // merely because the parsed day is noon and the bound is midnight.
        $day = new DateTimeImmutable($raw . ' 00:00:00', $tz);
        if ($day->format('Y-m-d') !== $raw) return null;
        $today = new DateTimeImmutable('today', $tz);
        if ($day < $today->modify('-5 years') || $day > $today->modify('+120 days')) return null;
        return $raw;
    } catch (Throwable $e) {
        return null;
    }
}

/* --------------------------------------------------------- readiness --- */

/**
 * True once the setup/sync schema exists (one cached query per request).
 * The setup gate and every reader degrade gracefully while this is false,
 * so pre-migration behaviour is byte-for-byte today's behaviour.
 */
function vayuma_sync_tables_ready($conn): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    $ready = false;
    if (!$conn) return false;
    try {
        $res = $conn->query(
            "SELECT COUNT(*) AS n FROM information_schema.TABLES " .
            "WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farmer_daily_tasks'"
        );
        $tasks = $res ? (int)(($res->fetch_assoc() ?? [])['n'] ?? 0) : 0;
        if ($res) $res->close();
        if ($tasks !== 1) return false;
        $res = $conn->query(
            "SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS " .
            "WHERE TABLE_SCHEMA=DATABASE() AND ((TABLE_NAME='farmer_intelligence_profiles' " .
            "AND COLUMN_NAME IN ('primary_farm_id','setup_current_step','setup_completed_at','last_synced_at')) " .
            "OR (TABLE_NAME='enterprise_stage_states' " .
            "AND COLUMN_NAME IN ('user_id','enterprise_category','anchor_type','next_recommended_action')))"
        );
        $found = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) $found[] = $row['t'] . '.' . $row['c'];
            $res->close();
        }
        $ready = count($found) === 8;
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

/* ------------------------------------------------- enterprise vocab --- */

/**
 * Map a farm_crops row onto the four dashboard-sync enterprise categories.
 * Livestock and perennial (tree) crops classify structurally; seasonal field
 * crops split into cereals/staples (explicit name list) vs. horticulture.
 */
function vayuma_sync_enterprise_category(string $cropName, string $cropCategory, string $productionType): string
{
    if (strtolower($cropCategory) === 'livestock') return 'livestock_poultry';
    if (strtolower($productionType) === 'perennial') return 'tree_perennial';
    static $cereals = null;
    if ($cereals === null) {
        $cereals = ['maize', 'beans', 'sorghum', 'millet', 'wheat', 'rice', 'barley',
            'green grams', 'cowpeas', 'groundnuts', 'sunflower', 'cassava',
            'sweet potato', 'irish potato', 'cotton'];
    }
    return in_array(strtolower(trim($cropName)), $cereals, true) ? 'cereals_staples' : 'horticulture';
}

/** Slug for enterprise_key (deterministic, matches the intelligence engine's vocabulary). */
function vayuma_sync_enterprise_key(string $cropName): string
{
    $key = strtolower(trim($cropName));
    $key = (string)preg_replace('/[^a-z0-9]+/', '_', $key);
    $key = trim($key, '_');
    return $key !== '' ? substr($key, 0, 64) : 'crop';
}

/**
 * Stage options for the wizard / profile selects: code => lang_setup.php key.
 * Crop and livestock vocabularies stay separate so a dairy cow is never
 * offered "Flowering" and maize is never offered "Lactation".
 */
function vayuma_sync_stage_options(string $kind): array
{
    if ($kind === 'livestock') {
        return [
            'planning' => 'su_stage_planning',
            'brooding' => 'su_stage_brooding',
            'growing' => 'su_stage_growing',
            'lactation' => 'su_stage_lactation',
            'maintenance' => 'su_stage_maintenance',
        ];
    }
    return [
        'planned' => 'su_stage_planned',
        'land_prep' => 'su_stage_land_prep',
        'planting' => 'su_stage_planting',
        'vegetative' => 'su_stage_vegetative',
        'flowering' => 'su_stage_flowering',
        'harvesting' => 'su_stage_harvesting',
    ];
}

/** English stage label for the stage_label column (shared with the intel engine). */
function vayuma_sync_stage_label_en(string $code): string
{
    static $labels = [
        'planned' => 'Planned', 'planning' => 'Planning', 'land_prep' => 'Land preparation',
        'planting' => 'Planting', 'vegetative' => 'Vegetative', 'flowering' => 'Flowering',
        'harvesting' => 'Harvesting', 'brooding' => 'Brooding', 'growing' => 'Growing',
        'lactation' => 'Lactation / Laying', 'production' => 'Production',
        'maintenance' => 'Maintenance', 'routine' => 'Routine',
    ];
    return $labels[$code] ?? ucfirst(str_replace('_', ' ', $code));
}

/**
 * The wizard's fast-path enterprise list (spec §3: 23 options in 4 groups).
 * Each entry: value (canonical farm_crops crop_name), label (shown),
 * kind (crop|livestock), category (dashboard-sync enterprise_category).
 * Values reuse catalogue names so farm_crops stays on one vocabulary.
 */
function vayuma_sync_wizard_enterprises(): array
{
    return [
        // Cereals & Staples
        ['value' => 'Maize', 'label' => 'Maize', 'kind' => 'crop', 'category' => 'cereals_staples'],
        ['value' => 'Beans', 'label' => 'Beans', 'kind' => 'crop', 'category' => 'cereals_staples'],
        ['value' => 'Sorghum', 'label' => 'Sorghum', 'kind' => 'crop', 'category' => 'cereals_staples'],
        ['value' => 'Millet', 'label' => 'Millet', 'kind' => 'crop', 'category' => 'cereals_staples'],
        ['value' => 'Wheat', 'label' => 'Wheat', 'kind' => 'crop', 'category' => 'cereals_staples'],
        ['value' => 'Rice', 'label' => 'Rice', 'kind' => 'crop', 'category' => 'cereals_staples'],
        // Horticulture & Vegetables
        ['value' => 'Tomato', 'label' => 'Tomatoes', 'kind' => 'crop', 'category' => 'horticulture'],
        ['value' => 'Kale (Sukuma Wiki)', 'label' => 'Kale (Sukuma Wiki)', 'kind' => 'crop', 'category' => 'horticulture'],
        ['value' => 'Cabbage', 'label' => 'Cabbage', 'kind' => 'crop', 'category' => 'horticulture'],
        ['value' => 'Irish Potato', 'label' => 'Irish Potatoes', 'kind' => 'crop', 'category' => 'horticulture'],
        ['value' => 'Onion', 'label' => 'Onions', 'kind' => 'crop', 'category' => 'horticulture'],
        ['value' => 'French Beans', 'label' => 'French Beans', 'kind' => 'crop', 'category' => 'horticulture'],
        // Tree & Perennial Crops
        ['value' => 'Coffee', 'label' => 'Coffee', 'kind' => 'crop', 'category' => 'tree_perennial'],
        ['value' => 'Tea', 'label' => 'Tea', 'kind' => 'crop', 'category' => 'tree_perennial'],
        ['value' => 'Avocado', 'label' => 'Avocado (Hass)', 'kind' => 'crop', 'category' => 'tree_perennial'],
        ['value' => 'Macadamia', 'label' => 'Macadamia', 'kind' => 'crop', 'category' => 'tree_perennial'],
        ['value' => 'Banana', 'label' => 'Bananas', 'kind' => 'crop', 'category' => 'tree_perennial'],
        // Livestock & Poultry
        ['value' => 'Dairy Cattle', 'label' => 'Dairy Cattle', 'kind' => 'livestock', 'category' => 'livestock_poultry'],
        ['value' => 'Beef Cattle', 'label' => 'Beef Cattle', 'kind' => 'livestock', 'category' => 'livestock_poultry'],
        ['value' => 'Layers (Poultry)', 'label' => 'Layers (Poultry)', 'kind' => 'livestock', 'category' => 'livestock_poultry'],
        ['value' => 'Broilers (Poultry)', 'label' => 'Broilers (Poultry)', 'kind' => 'livestock', 'category' => 'livestock_poultry'],
        ['value' => 'Dairy Goats', 'label' => 'Dairy Goats', 'kind' => 'livestock', 'category' => 'livestock_poultry'],
        ['value' => 'Sheep', 'label' => 'Sheep', 'kind' => 'livestock', 'category' => 'livestock_poultry'],
    ];
}

/** Find a wizard enterprise by its stored crop_name value (case-insensitive). */
function vayuma_sync_wizard_enterprise(string $value): ?array
{
    foreach (vayuma_sync_wizard_enterprises() as $entry) {
        if (strcasecmp($entry['value'], trim($value)) === 0) return $entry;
    }
    return null;
}

/* ------------------------------------------- stage derivation (pure) --- */

/**
 * Derives agronomic or livestock production stage from elapsed days since the
 * anchor date. Negative elapsed (a future anchor) means "not started":
 * land_prep for crops, planning for livestock. An unrecognised category
 * keeps the farmer's stored stage ($fallback) instead of guessing.
 */
function deriveStageFromElapsedDays(string $category, string $code, int $days, string $fallback): string
{
    if ($category === 'livestock_poultry') {
        if ($days < 0) return 'planning';
        if ($days <= 28) return 'brooding';
        if ($days <= 112) return 'growing';
        return 'lactation';
    }
    if ($category === 'cereals_staples' || $category === 'horticulture' || $category === 'tree_perennial') {
        if ($days < 0) return 'land_prep';
        // Standard Kenyan annual crop curve (e.g. Maize / Beans / Horticulture)
        if ($days <= 14) return 'planting';
        if ($days <= 45) return 'vegetative';
        if ($days <= 75) return 'flowering';
        return 'harvesting';
    }
    return $fallback;
}

/* ------------------------------------------- checklist builder (pure) -- */

/**
 * Generates tailored daily tasks adapted to experience_level
 * (beginner/intermediate/experienced) and language (en/sw).
 *
 * Each candidate: title, guidance, source, priority. %CROP% is replaced with
 * the enterprise display name by the caller-facing wrapper below.
 */
function vayuma_sync_task_templates(string $lang): array
{
    $sw = $lang === 'sw';
    return [
        'prefix' => [
            'beginner' => $sw
                ? 'Ukaguzi wa hatua kwa hatua: Tembea kwa muundo wa W kwenye shamba lako na ukague mimea 10 kwa makini. '
                : 'Step-by-step check: Walk a W-pattern across your plot and inspect 10 plants closely. ',
            'experienced' => $sw ? 'Ukaguzi wa vizingiti: ' : 'Threshold check: ',
            'default' => $sw ? 'Ukaguzi wa shambani: ' : 'Field check: ',
        ],
        'no_enterprise' => [[
            'title' => $sw ? 'Chagua shamba lako kuu la mazao au mifugo' : 'Select your primary crop or livestock enterprise',
            'guidance' => $sw
                ? 'Fungua Usanidi wa Shamba na Shughuli Uliohifadhiwa kwenye Wasifu na Mipangilio ili kufungua kazi za kila siku za shambani.'
                : 'Open Saved Farm & Enterprise Setup in Profile & Settings to unlock tailored daily field tasks.',
            'source' => 'setup_nudge',
            'priority' => 'high',
        ]],
        'planned' => [
            [
                'title' => $sw ? 'Andaa kitalu na uangalie unyevu wa udongo kwa %CROP%' : 'Prepare seedbed & check soil moisture for %CROP%',
                'guidance' => ($sw ? 'Hakikisha udongo umelainika vizuri na una unyevu wa kina cha kiganja kabla ya kupanda.' : 'Ensure tilth is fine and moist to a hand’s depth before sowing.'),
                'source' => 'stage_engine', 'priority' => 'high', 'prefix' => true,
            ],
            [
                'title' => $sw ? 'Thibitisha tarehe ya kupanda na uhakika wa pembejeo kwa %CROP%' : 'Confirm planting date & input readiness for %CROP%',
                'guidance' => $sw
                    ? 'Weka tarehe kamili ya kupanda kwenye Kalenda ya Mazao au Wasifu na Mipangilio ili kupokea arifa za kupalilia.'
                    : 'Set your exact planting date in Crop Calendar or Profile & Settings to automate top-dressing alerts.',
                'source' => 'setup_nudge', 'priority' => 'normal', 'prefix' => false,
            ],
        ],
        'planting' => [
            [
                'title' => $sw ? 'Thibitisha kuota na uzibe mapengo kwa %CROP%' : 'Confirm emergence & gap-fill %CROP%',
                'guidance' => $sw
                    ? 'Angalia mimea iliyoota siku 7–14 baada ya kupanda; panda upya pale mimea haikuota.'
                    : 'Check emerged stand 7–14 days after sowing; replant gaps while the window is open.',
                'source' => 'stage_engine', 'priority' => 'high', 'prefix' => true,
            ],
        ],
        'vegetative' => [
            [
                'title' => $sw ? 'Kagua majani ya %CROP% kwa dalili za mapema za fall armyworm au aphids' : 'Scout %CROP% leaves for early fall armyworm or aphids',
                'guidance' => $sw
                    ? 'Angalia sehemu za ndani za majani machanga asubuhi na mapema kabla ya joto kupanda.'
                    : 'Check whorl/undersides of young leaves early in the morning before heat rises.',
                'source' => 'stage_engine', 'priority' => 'high', 'prefix' => true,
            ],
            [
                'title' => $sw ? 'Tathmini magugu na wakati wa kupalilia kwa %CROP%' : 'Assess weed pressure & top-dressing window for %CROP%',
                'guidance' => $sw
                    ? 'Weka mbolea ya kupalilia tu udongo ukiwa na unyevu na upepo ukiwa chini ya km/h 15.'
                    : 'Apply top-dress fertiliser only when soil is moist and wind is below 15 km/h.',
                'source' => 'stage_engine', 'priority' => 'normal', 'prefix' => false,
            ],
        ],
        'flowering' => [
            [
                'title' => $sw ? 'Fuatilia msongo wa maji wakati %CROP% inachanua' : 'Monitor moisture stress during %CROP% flowering/silking',
                'guidance' => $sw
                    ? 'Ukosefu wa maji wakati wa kuchanua hupunguza moja kwa moja ujazo wa nafaka.'
                    : 'Water stress at flowering directly cuts grain/pod fill.',
                'source' => 'stage_engine', 'priority' => 'high', 'prefix' => true,
            ],
        ],
        'harvesting' => [
            [
                'title' => $sw ? 'Angalia upevushaji wa %CROP% na andaa hifadhi / tangazo la soko' : 'Check %CROP% maturity & prepare dry storage / marketplace listing',
                'guidance' => $sw
                    ? 'Vuna wakati wa ukavu na uorodheshe ziada kwenye Soko la Vayuma.'
                    : 'Harvest during dry weather and list surplus harvest on Vayuma Marketplace.',
                'source' => 'stage_engine', 'priority' => 'high', 'prefix' => false,
            ],
        ],
        'livestock' => [
            [
                'title' => $sw ? 'Ukaguzi wa asubuhi wa afya, chakula na maji kwa %CROP%' : 'Morning health, feed & water check for %CROP%',
                'guidance' => $sw
                    ? 'Hakikisha maji ni safi, chakula kinatosha, na banda lina hewa ya kutosha.'
                    : 'Verify clean water troughs, feed intake, and housing ventilation.',
                'source' => 'stage_engine', 'priority' => 'high', 'prefix' => true,
            ],
        ],
    ];
}

/**
 * Generates tailored daily tasks adapted to experience_level
 * (beginner/intermediate/experienced).
 */
function buildDailyChecklistCandidates(?array $stageState, string $expLevel, string $lang): array
{
    $tpl = vayuma_sync_task_templates($lang === 'sw' ? 'sw' : 'en');
    if (!$stageState) return $tpl['no_enterprise'];

    $crop = ucfirst(str_replace('_', ' ', (string)($stageState['crop_name'] ?? $stageState['enterprise_code'] ?? 'Crop')));
    $stage = (string)($stageState['stage_code'] ?? 'planned');
    $prefix = $tpl['prefix'][$expLevel] ?? $tpl['prefix']['default'];

    $arm = match ($stage) {
        'planned', 'land_prep' => 'planned',
        'planting' => 'planting',
        'vegetative' => 'vegetative',
        'flowering' => 'flowering',
        'harvesting' => 'harvesting',
        default => 'livestock',
    };
    $tasks = [];
    foreach ($tpl[$arm] as $row) {
        $tasks[] = [
            'title' => str_replace('%CROP%', $crop, $row['title']),
            'guidance' => ($row['prefix'] ? $prefix : '') . $row['guidance'],
            'source' => $row['source'],
            'priority' => $row['priority'],
        ];
    }
    return $tasks;
}

/* ------------------------------------------------- reads (never fatal) */

/**
 * Setup lifecycle state for the dashboard gate. Returns null when the schema
 * is not migrated (gate stays off) or the user id is invalid.
 */
function vayuma_setup_gate_state($conn, int $userId): ?array
{
    if ($userId < 1 || !vayuma_sync_tables_ready($conn)) return null;
    try {
        $stmt = $conn->prepare('SELECT primary_farm_id, setup_current_step, setup_completed_at FROM farmer_intelligence_profiles WHERE user_id=? LIMIT 1');
        if (!$stmt) return null;
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) return ['primary_farm_id' => 0, 'setup_current_step' => 1, 'setup_completed_at' => null];
        return [
            'primary_farm_id' => (int)($row['primary_farm_id'] ?? 0),
            'setup_current_step' => min(3, max(1, (int)($row['setup_current_step'] ?? 1))),
            'setup_completed_at' => $row['setup_completed_at'] ?? null,
        ];
    } catch (Throwable $e) {
        return null;
    }
}

/** Synced tasks for one farm + date (dashboard schedule, calendar feed). Never fatal. */
function vayuma_sync_tasks_for_date($conn, int $userId, int $farmId, string $date): array
{
    if ($userId < 1 || $farmId < 1 || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) return [];
    if (!vayuma_sync_tables_ready($conn)) return [];
    try {
        $stmt = $conn->prepare(
            "SELECT id, user_id, farm_id, enterprise_id, task_date, title, guidance_note, task_source, priority, is_completed, completed_at " .
            "FROM farmer_daily_tasks WHERE user_id=? AND farm_id=? AND task_date=? " .
            "ORDER BY is_completed ASC, FIELD(priority,'high','normal','low') ASC, id ASC LIMIT 25"
        );
        if (!$stmt) return [];
        $stmt->bind_param('iis', $userId, $farmId, $date);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return is_array($rows) ? $rows : [];
    } catch (Throwable $e) {
        return [];
    }
}

/** Synced tasks across the farmer's farms in a date range (calendar feed). Never fatal. */
function vayuma_sync_tasks_in_range($conn, int $userId, string $fromDate, string $toDate, ?int $farmId = null): array
{
    if ($userId < 1 || !vayuma_sync_tables_ready($conn)) return [];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $fromDate) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $toDate)) return [];
    try {
        if ($farmId !== null && $farmId > 0) {
            $stmt = $conn->prepare(
                'SELECT id, farm_id, enterprise_id, task_date, title, guidance_note, task_source, priority, is_completed ' .
                'FROM farmer_daily_tasks WHERE user_id=? AND farm_id=? AND task_date>=? AND task_date<=? ORDER BY task_date ASC, id ASC LIMIT 200'
            );
            if (!$stmt) return [];
            $stmt->bind_param('iiss', $userId, $farmId, $fromDate, $toDate);
        } else {
            $stmt = $conn->prepare(
                'SELECT id, farm_id, enterprise_id, task_date, title, guidance_note, task_source, priority, is_completed ' .
                'FROM farmer_daily_tasks WHERE user_id=? AND task_date>=? AND task_date<=? ORDER BY task_date ASC, id ASC LIMIT 200'
            );
            if (!$stmt) return [];
            $stmt->bind_param('iss', $userId, $fromDate, $toDate);
        }
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return is_array($rows) ? $rows : [];
    } catch (Throwable $e) {
        return [];
    }
}

/* ------------------------------------------------- the sync engine --- */

/**
 * Synchronizes farm setup, enterprise stage progression, weather-aware daily
 * tasks, and dashboard "Check out / Explore" nudges anchored strictly to
 * Africa/Nairobi (EAT).
 *
 * @return array{status:string,tasks_generated:int,...} status is one of
 *         synced | no_farm | unavailable (schema not migrated).
 * @throws RuntimeException on query failure when the schema IS migrated
 *         (callers inside a transaction roll back; standalone callers get a
 *         rolled-back sync and the exception).
 */
function syncFarmerDashboardState($conn, int $userId, ?int $farmId = null, bool $joinOuterTransaction = false): array
{
    if ($userId < 1) return ['status' => 'no_farm', 'tasks_generated' => 0];
    if (!vayuma_sync_tables_ready($conn)) return ['status' => 'unavailable', 'tasks_generated' => 0];

    $nowEat = vayuma_sync_now_eat();
    $todayStr = $nowEat->format('Y-m-d');
    $nowStr = $nowEat->format('Y-m-d H:i:s');
    $ownTransaction = !$joinOuterTransaction;

    if ($ownTransaction && !$conn->begin_transaction()) {
        throw new RuntimeException('Dashboard sync unavailable');
    }

    try {
        // 1. Load or initialize intelligence profile
        $stmt = $conn->prepare('SELECT * FROM farmer_intelligence_profiles WHERE user_id=? LIMIT 1');
        if (!$stmt) throw new RuntimeException('Dashboard sync unavailable');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $profile = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$profile) {
            $ins = $conn->prepare('INSERT IGNORE INTO farmer_intelligence_profiles (user_id) VALUES (?)');
            if (!$ins) throw new RuntimeException('Dashboard sync unavailable');
            $ins->bind_param('i', $userId);
            if (!$ins->execute()) { $ins->close(); throw new RuntimeException('Dashboard sync unavailable'); }
            $ins->close();
            $stmt = $conn->prepare('SELECT * FROM farmer_intelligence_profiles WHERE user_id=? LIMIT 1');
            if (!$stmt) throw new RuntimeException('Dashboard sync unavailable');
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $profile = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        }
        if (!$profile) throw new RuntimeException('Dashboard sync unavailable');

        $targetFarmId = $farmId ?? (int)($profile['primary_farm_id'] ?? 0);
        if ($targetFarmId <= 0) {
            $fStmt = $conn->prepare('SELECT id FROM farms WHERE user_id=? AND status="active" ORDER BY id ASC LIMIT 1');
            if (!$fStmt) throw new RuntimeException('Dashboard sync unavailable');
            $fStmt->bind_param('i', $userId);
            $fStmt->execute();
            $targetFarmId = (int)($fStmt->get_result()->fetch_assoc()['id'] ?? 0);
            $fStmt->close();
        }

        if ($targetFarmId <= 0) {
            if ($ownTransaction) $conn->commit();
            return ['status' => 'no_farm', 'tasks_generated' => 0];
        }

        // Persist primary_farm_id if unset (farm verified owned below).
        $ownStmt = $conn->prepare('SELECT id FROM farms WHERE id=? AND user_id=? AND status="active" LIMIT 1');
        if (!$ownStmt) throw new RuntimeException('Dashboard sync unavailable');
        $ownStmt->bind_param('ii', $targetFarmId, $userId);
        $ownStmt->execute();
        $owned = (bool)$ownStmt->get_result()->fetch_assoc();
        $ownStmt->close();
        if (!$owned) {
            if ($ownTransaction) $conn->commit();
            return ['status' => 'no_farm', 'tasks_generated' => 0];
        }
        if ((int)($profile['primary_farm_id'] ?? 0) !== $targetFarmId) {
            $updFarm = $conn->prepare('UPDATE farmer_intelligence_profiles SET primary_farm_id=? WHERE user_id=?');
            if (!$updFarm) throw new RuntimeException('Dashboard sync unavailable');
            $updFarm->bind_param('ii', $targetFarmId, $userId);
            if (!$updFarm->execute()) { $updFarm->close(); throw new RuntimeException('Dashboard sync unavailable'); }
            $updFarm->close();
        }

        // 2. Fetch primary enterprise & stage state for this farm. The farm's
        // primary (main) enterprise drives the checklist; any other recorded
        // enterprise is a fallback so a missing "main" flag never empties
        // the day. enterprise_key / reference_date are the shared columns
        // the spec calls enterprise_code / cycle_anchor_date.
        $eStmt = $conn->prepare(
            'SELECT ess.*, ess.enterprise_key AS enterprise_code, ess.reference_date AS cycle_anchor_date, ' .
            'fc.crop_name, fc.crop_category, fc.production_type ' .
            'FROM enterprise_stage_states ess ' .
            'LEFT JOIN farm_crops fc ON fc.id = ess.enterprise_id ' .
            'WHERE ess.user_id=? AND ess.farm_id=? ' .
            'ORDER BY fc.is_primary DESC, ess.id ASC LIMIT 1'
        );
        if (!$eStmt) throw new RuntimeException('Dashboard sync unavailable');
        $eStmt->bind_param('ii', $userId, $targetFarmId);
        $eStmt->execute();
        $stageState = $eStmt->get_result()->fetch_assoc() ?: null;
        $eStmt->close();

        // No stage row yet but the farm grows/keeps something: adopt the
        // primary (or oldest) enterprise into a fresh stage row instead of
        // nagging the farmer to "select" what they already recorded. The
        // recorded planting/establishment date becomes the cycle anchor.
        if (!$stageState) {
            $cStmt = $conn->prepare(
                'SELECT id, crop_name, crop_category, production_type, planting_date, establishment_date ' .
                'FROM farm_crops WHERE farm_id=? ORDER BY is_primary DESC, id ASC LIMIT 1'
            );
            if (!$cStmt) throw new RuntimeException('Dashboard sync unavailable');
            $cStmt->bind_param('i', $targetFarmId);
            $cStmt->execute();
            $cropRow = $cStmt->get_result()->fetch_assoc() ?: null;
            $cStmt->close();
            if ($cropRow) {
                $adopted = vayuma_sync_adopt_enterprise($conn, $userId, $targetFarmId, $cropRow, 'planned', null, $nowStr);
                if ($adopted) {
                    $eStmt = $conn->prepare(
                        'SELECT ess.*, ess.enterprise_key AS enterprise_code, ess.reference_date AS cycle_anchor_date, ' .
                        'fc.crop_name, fc.crop_category, fc.production_type ' .
                        'FROM enterprise_stage_states ess ' .
                        'LEFT JOIN farm_crops fc ON fc.id = ess.enterprise_id ' .
                        'WHERE ess.enterprise_id=? LIMIT 1'
                    );
                    if ($eStmt) {
                        $adoptId = (int)$cropRow['id'];
                        $eStmt->bind_param('i', $adoptId);
                        $eStmt->execute();
                        $stageState = $eStmt->get_result()->fetch_assoc() ?: null;
                        $eStmt->close();
                    }
                }
            }
        }

        // 3. Auto-derive growth stage if a cycle anchor date is set. The
        // anchor wins over a stored manual stage (the profile always shows
        // the derived value, so nothing contradicts).
        if ($stageState && !empty($stageState['cycle_anchor_date'])) {
            try {
                $anchorDate = new DateTimeImmutable((string)$stageState['cycle_anchor_date'], new DateTimeZone('Africa/Nairobi'));
            } catch (Throwable $anchorError) {
                $anchorDate = null;
            }
            if ($anchorDate) {
                $daysElapsed = (int)$anchorDate->diff($nowEat)->format('%r%a');
                $category = (string)($stageState['enterprise_category'] ?? '');
                if ($category === '') {
                    $category = vayuma_sync_enterprise_category(
                        (string)($stageState['crop_name'] ?? $stageState['enterprise_code'] ?? ''),
                        (string)($stageState['crop_category'] ?? $stageState['enterprise_type'] ?? 'crop'),
                        (string)($stageState['production_type'] ?? 'seasonal')
                    );
                }
                $derivedStage = deriveStageFromElapsedDays(
                    $category,
                    (string)($stageState['enterprise_code'] ?? ''),
                    $daysElapsed,
                    (string)($stageState['stage_code'] ?? 'planned')
                );
                if ($derivedStage !== (string)$stageState['stage_code']) {
                    $uStage = $conn->prepare('UPDATE enterprise_stage_states SET stage_code=?, stage_label=?, enterprise_category=?, last_evaluated_at=? WHERE id=?');
                    if (!$uStage) throw new RuntimeException('Dashboard sync unavailable');
                    $stageLabel = vayuma_sync_stage_label_en($derivedStage);
                    $stageId = (int)$stageState['id'];
                    $uStage->bind_param('ssssi', $derivedStage, $stageLabel, $category, $nowStr, $stageId);
                    if (!$uStage->execute()) { $uStage->close(); throw new RuntimeException('Dashboard sync unavailable'); }
                    $uStage->close();
                    $stageState['stage_code'] = $derivedStage;
                    $stageState['enterprise_category'] = $category;
                }
            }
        }

        // 4. Refresh uncompleted auto-generated tasks for TODAY (EAT).
        // Preserves tasks the farmer already checked off, plus any
        // custom-objective and weather-advisory rows other flows wrote.
        $delOld = $conn->prepare(
            "DELETE FROM farmer_daily_tasks " .
            "WHERE user_id=? AND farm_id=? AND task_date=? AND is_completed=0 " .
            "AND task_source IN ('stage_engine','setup_nudge')"
        );
        if (!$delOld) throw new RuntimeException('Dashboard sync unavailable');
        $delOld->bind_param('iis', $userId, $targetFarmId, $todayStr);
        if (!$delOld->execute()) { $delOld->close(); throw new RuntimeException('Dashboard sync unavailable'); }
        $delOld->close();

        $generatedTasks = buildDailyChecklistCandidates(
            $stageState,
            (string)($profile['experience_level'] ?? 'intermediate'),
            (string)($profile['preferred_language'] ?? 'en')
        );

        $insTask = $conn->prepare(
            'INSERT IGNORE INTO farmer_daily_tasks ' .
            '(user_id, farm_id, enterprise_id, task_date, title, guidance_note, task_source, priority) ' .
            'VALUES (?,?,?,?,?,?,?,?)'
        );
        if (!$insTask) throw new RuntimeException('Dashboard sync unavailable');
        // The dedupe key (user, farm, date, title) makes this idempotent:
        // re-syncing never stacks duplicate rows.
        $enterpriseId = isset($stageState['enterprise_id']) ? (int)$stageState['enterprise_id'] : null;
        foreach ($generatedTasks as $task) {
            $title = (string)$task['title'];
            $guidance = (string)$task['guidance'];
            $source = (string)$task['source'];
            $priority = in_array($task['priority'] ?? '', ['high', 'normal', 'low'], true) ? (string)$task['priority'] : 'normal';
            $insTask->bind_param('iiisssss', $userId, $targetFarmId, $enterpriseId, $todayStr, $title, $guidance, $source, $priority);
            if (!$insTask->execute()) { $insTask->close(); throw new RuntimeException('Dashboard sync unavailable'); }
        }
        $insTask->close();

        // 5. Update last_synced_at timestamp
        $syncStamp = $conn->prepare('UPDATE farmer_intelligence_profiles SET last_synced_at=? WHERE user_id=?');
        if (!$syncStamp) throw new RuntimeException('Dashboard sync unavailable');
        $syncStamp->bind_param('si', $nowStr, $userId);
        if (!$syncStamp->execute()) { $syncStamp->close(); throw new RuntimeException('Dashboard sync unavailable'); }
        $syncStamp->close();

        if ($ownTransaction && !$conn->commit()) throw new RuntimeException('Dashboard sync unavailable');

        return [
            'status' => 'synced',
            'date_eat' => $todayStr,
            'farm_id' => $targetFarmId,
            'stage_code' => $stageState['stage_code'] ?? 'planned',
            'tasks_generated' => count($generatedTasks),
        ];
    } catch (Throwable $e) {
        if ($ownTransaction) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
        }
        throw $e;
    }
}

/**
 * Set a farm's primary (main) enterprise by name (shared by
 * setup_wizard.php and profile.php). Prefers an already-recorded row with
 * the same name (promotes it, never duplicates); otherwise re-purposes the
 * current primary row (keeps enterprise_id, stage history and task links
 * stable) or inserts the farm's first row. Returns the resulting crop row.
 */
function vayuma_sync_set_primary_enterprise(
    $conn,
    int $farmId,
    string $cropName,
    string $kind,
    string $productionType
): ?array {
    $kind = $kind === 'livestock' ? 'livestock' : 'crop';
    $productionType = $productionType === 'perennial' ? 'perennial' : 'seasonal';
    $cropName = mb_substr(trim($cropName), 0, 120, 'UTF-8');
    if ($farmId < 1 || $cropName === '') return null;
    // Same enterprise already recorded: promote it (duplicate-safe).
    $dup = $conn->prepare('SELECT * FROM farm_crops WHERE farm_id=? AND LOWER(TRIM(crop_name))=LOWER(?) LIMIT 1');
    if (!$dup) return null;
    $dup->bind_param('is', $farmId, $cropName);
    $dup->execute();
    $same = $dup->get_result()->fetch_assoc() ?: null;
    $dup->close();
    if ($same) {
        $sameId = (int)$same['id'];
        $upd = $conn->prepare('UPDATE farm_crops SET crop_name=?, crop_category=?, production_type=?, is_primary=1 WHERE id=? AND farm_id=?');
        if (!$upd) return null;
        $upd->bind_param('sssii', $cropName, $kind, $productionType, $sameId, $farmId);
        if (!$upd->execute()) { $upd->close(); return null; }
        $upd->close();
        $clear = $conn->prepare('UPDATE farm_crops SET is_primary=0 WHERE farm_id=? AND id<>?');
        if (!$clear) return null;
        $clear->bind_param('ii', $farmId, $sameId);
        if (!$clear->execute()) { $clear->close(); return null; }
        $clear->close();
        return array_merge($same, ['crop_name' => $cropName, 'crop_category' => $kind, 'production_type' => $productionType, 'is_primary' => 1]);
    }
    $rowStmt = $conn->prepare('SELECT * FROM farm_crops WHERE farm_id=? ORDER BY is_primary DESC, id ASC LIMIT 1');
    if (!$rowStmt) return null;
    $rowStmt->bind_param('i', $farmId);
    $rowStmt->execute();
    $existing = $rowStmt->get_result()->fetch_assoc() ?: null;
    $rowStmt->close();
    if ($existing) {
        /* A locked crop keeps its enterprise identity: profile sync never renames it into another crop. */
        if (!empty($existing['stage_locked_at']) && strcasecmp(trim((string)$existing['crop_name']), $cropName) !== 0) return null;
        $existingId = (int)$existing['id'];
        $upd = $conn->prepare('UPDATE farm_crops SET crop_name=?, crop_category=?, production_type=?, is_primary=1 WHERE id=? AND farm_id=?');
        if (!$upd) return null;
        $upd->bind_param('sssii', $cropName, $kind, $productionType, $existingId, $farmId);
        if (!$upd->execute()) { $upd->close(); return null; }
        $upd->close();
        $clear = $conn->prepare('UPDATE farm_crops SET is_primary=0 WHERE farm_id=? AND id<>?');
        if (!$clear) return null;
        $clear->bind_param('ii', $farmId, $existingId);
        if (!$clear->execute()) { $clear->close(); return null; }
        $clear->close();
        return array_merge($existing, ['crop_name' => $cropName, 'crop_category' => $kind, 'production_type' => $productionType, 'is_primary' => 1]);
    }
    $ins = $conn->prepare('INSERT INTO farm_crops (farm_id, crop_name, crop_category, production_type, is_primary) VALUES (?,?,?,?,1)');
    if (!$ins) return null;
    $ins->bind_param('isss', $farmId, $cropName, $kind, $productionType);
    if (!$ins->execute()) { $ins->close(); return null; }
    $newId = (int)$conn->insert_id;
    $ins->close();
    if ($newId < 1) return null;
    return ['id' => $newId, 'farm_id' => $farmId, 'crop_name' => $cropName, 'crop_category' => $kind,
        'production_type' => $productionType, 'is_primary' => 1, 'planting_date' => null, 'establishment_date' => null];
}

/**
 * Adopt a farm_crops row into enterprise_stage_states (shared by the sync
 * engine, setup_wizard.php and profile.php). Writes BOTH the sync columns
 * and the intelligence-engine columns (enterprise_key/label, stage_label,
 * reference_date, enterprise_type) so the two engines read one truth.
 * $anchorDate null keeps any stored anchor unless $clearAnchor is true.
 */
function vayuma_sync_adopt_enterprise(
    $conn,
    int $userId,
    int $farmId,
    array $cropRow,
    string $stageCode,
    ?string $anchorDate,
    string $nowStr,
    bool $clearAnchor = false
): bool {
    $enterpriseId = (int)($cropRow['id'] ?? 0);
    if ($enterpriseId < 1) return false;
    $cropName = (string)($cropRow['crop_name'] ?? 'Crop');
    $cropCategory = strtolower((string)($cropRow['crop_category'] ?? 'crop')) === 'livestock' ? 'livestock' : 'crop';
    $productionType = strtolower((string)($cropRow['production_type'] ?? 'seasonal')) === 'perennial' ? 'perennial' : 'seasonal';
    $kind = $cropCategory === 'livestock' ? 'livestock' : 'crop';
    $options = vayuma_sync_stage_options($kind);
    if (!isset($options[$stageCode])) $stageCode = 'planned';

    if ($anchorDate === null && !$clearAnchor) {
        $anchorDate = $productionType === 'perennial' && $cropCategory === 'crop'
            ? (string)($cropRow['establishment_date'] ?? '')
            : (string)(($cropRow['planting_date'] ?? '') !== '' ? $cropRow['planting_date'] : ($cropRow['establishment_date'] ?? ''));
        if ($anchorDate === '') $anchorDate = null;
    }
    if ($clearAnchor) $anchorDate = null;
    if ($anchorDate !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $anchorDate)) $anchorDate = null;

    $anchorType = 'manual_stage';
    if ($anchorDate !== null) $anchorType = $cropCategory === 'livestock' ? 'batch_start' : 'planting';

    $category = vayuma_sync_enterprise_category($cropName, $cropCategory, $productionType);
    $key = vayuma_sync_enterprise_key($cropName);
    $stageLabel = vayuma_sync_stage_label_en($stageCode);
    // enterprise_id is globally unique: INSERT IGNORE keeps this race-safe.
    $stmt = $conn->prepare(
        'INSERT IGNORE INTO enterprise_stage_states ' .
        '(user_id, farm_id, enterprise_id, enterprise_type, enterprise_key, enterprise_label, enterprise_category, stage_code, stage_label, reference_date, anchor_type, last_evaluated_at) ' .
        'VALUES (?,?,?,?,?,?,?,?,?,?,?,?)'
    );
    if (!$stmt) return false;
    $stmt->bind_param(
        'iiisssssssss',
        $userId, $farmId, $enterpriseId, $cropCategory, $key, $cropName, $category,
        $stageCode, $stageLabel, $anchorDate, $anchorType, $nowStr
    );
    $ok = $stmt->execute();
    $stmt->close();
    if (!$ok) return false;
    // Row may have pre-existed (ignored insert): refresh it to the new truth.
    $upd = $conn->prepare(
        'UPDATE enterprise_stage_states SET user_id=?, farm_id=?, enterprise_type=?, enterprise_key=?, ' .
        'enterprise_label=?, enterprise_category=?, stage_code=?, stage_label=?, reference_date=?, anchor_type=?, last_evaluated_at=? ' .
        'WHERE enterprise_id=?'
    );
    if (!$upd) return false;
    $upd->bind_param(
        'iisssssssssi',
        $userId, $farmId, $cropCategory, $key, $cropName, $category,
        $stageCode, $stageLabel, $anchorDate, $anchorType, $nowStr, $enterpriseId
    );
    $ok = $upd->execute();
    $upd->close();
    return $ok;
}
