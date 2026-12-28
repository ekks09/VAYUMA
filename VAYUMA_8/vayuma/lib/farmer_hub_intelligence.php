<?php
/**
 * VAYUMA — Farmer hub intelligence (pure builders + best-effort DB reads).
 *
 * Powers the priority-first farmer dashboard:
 *   • Scale & enterprise classification (smallholder / commercial /
 *     livestock-first) from registered acreage + enterprises.
 *   • Crop lifecycle stages (Land Prep → Post-Harvest) derived from the
 *     planting date and the farmer's manual stage overrides, with
 *     top-dress / flowering / harvest countdowns and a pre-harvest
 *     "pre-list produce" prompt inside the final 21 days.
 *   • Farm-location verification state (GPS pin + official
 *     county/sub-county/ward) with an explanatory drawer.
 *   • County & enterprise community circles (auto-created per farm),
 *     pinned extension advisories and group buys.
 *   • County price ticker (admin commodity_prices, falling back to live
 *     produce_listings aggregates — never invented figures) and buyer
 *     request matches with one-click "Offer Produce".
 *
 * Pure builders take arrays in / arrays out so tests run without a
 * database. DB helpers are best-effort: a missing migration table simply
 * yields an empty result, never a broken dashboard. Strings live in
 * includes/lang_dashboard.php (en / sw) via vayuma_fd_tr when loaded.
 */

require_once __DIR__ . '/../includes/escape.php';
require_once __DIR__ . '/../includes/roles.php';

/* ------------------------------------------------------------- i18n / esc */

function vayuma_fh_h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/** Dashboard translator when available; English-dictionary fallback otherwise. */
function vayuma_fh_tr(string $key, ?string $lang = null, ...$args): string
{
    if (function_exists('vayuma_fd_tr')) return vayuma_fd_tr($key, $lang, ...$args);
    static $dict = null;
    if ($dict === null) {
        $translations = [];
        include __DIR__ . '/../includes/lang_dashboard.php';
        $dict = is_array($translations) ? $translations : [];
    }
    $lang = ($lang === 'sw') ? 'sw' : 'en';
    $text = $dict[$lang][$key] ?? ($dict['en'][$key] ?? $key);
    if (!$args) return str_replace('%%', '%', $text);
    $out = @vsprintf($text, $args);
    return is_string($out) ? $out : $text;
}

function vayuma_fh_slug(string $value): string
{
    $slug = preg_replace('/[^a-z0-9]+/', '-', strtolower(trim($value))) ?? '';
    return trim($slug, '-');
}

/* ---------------------------------------------- scale & enterprise classify */

/** Registered farm size converted to acres (null when unknown/invalid). */
function vayuma_fh_acres(array $farm): ?float
{
    if (!isset($farm['farm_size']) || !is_numeric($farm['farm_size']) || (float)$farm['farm_size'] <= 0) return null;
    $size = (float)$farm['farm_size'];
    $unit = strtolower(trim((string)($farm['farm_size_unit'] ?? 'acres')));
    if (in_array($unit, ['hectare', 'hectares', 'ha', 'hec'], true)) return round($size * 2.47105, 4);
    if (in_array($unit, ['sqm', 'sq m', 'm2', 'square metres', 'square meters'], true)) return round($size / 4046.86, 4);
    return round($size, 4); // acres / acre / unknown units read as acres
}

/** True when an enterprise row is livestock (category or name says so). */
function vayuma_fh_is_livestock(array $crop): bool
{
    $haystack = strtolower(trim((string)($crop['crop_category'] ?? '') . ' ' . (string)($crop['crop_name'] ?? '')));
    return (bool)preg_match('/livestock|poultry|dairy|cattle|chicken|hen|goat|sheep|pig|swine|egg|milk|fish|aquacultur|bee|apiary|rabbit|zero.?graz/', $haystack);
}

/**
 * Auto-classify the farm. Livestock-first when the primary enterprise is
 * livestock or at least half the enterprises are; otherwise smallholder
 * under 5 acres (unknown size reads smallholder — most Kenyan farms are),
 * commercial at 5+ acres.
 */
function vayuma_fh_classify(array $farm, array $crops): array
{
    $crops = array_values(array_filter($crops, 'is_array'));
    $total = count($crops);
    $livestock = 0;
    $primary = null;
    foreach ($crops as $crop) {
        if (vayuma_fh_is_livestock($crop)) $livestock++;
        if ($primary === null && !empty($crop['is_primary'])) $primary = $crop;
    }
    if ($primary === null && $crops) $primary = $crops[0];
    $acres = vayuma_fh_acres($farm);
    $primaryLivestock = $primary !== null && vayuma_fh_is_livestock($primary);
    if ($total > 0 && ($primaryLivestock || ($livestock > 0 && $livestock * 2 >= $total))) {
        $mode = 'livestock_first';
    } elseif ($acres !== null && $acres >= 5) {
        $mode = 'commercial';
    } else {
        $mode = 'smallholder';
    }
    return [
        'mode' => $mode,
        'label_key' => 'fd_fh_scale_' . ($mode === 'commercial' ? 'commercial' : ($mode === 'livestock_first' ? 'livestock' : 'smallholder')),
        'acres' => $acres,
        'livestock_count' => $livestock,
        'crop_count' => $total,
        'primary_name' => $primary ? trim((string)($primary['crop_name'] ?? '')) : '',
        'primary_livestock' => $primaryLivestock,
    ];
}

/**
 * Tailored focus cards for the classified mode (PURE). $state carries
 * 'mode' and 'farm_id'; every card links to a real route.
 */
function vayuma_fh_focus_cards(array $state): array
{
    $farmId = max(0, (int)($state['farm_id'] ?? 0));
    $cropsHref = 'crops_enterprises.php' . ($farmId > 0 ? '?farm_id=' . $farmId : '');
    $calendarHref = 'calendar.php#fc-add-h';
    $mk = static fn(string $card, string $href, string $cta): array => [
        'title_key' => 'fd_fh_card_' . $card . '_t',
        'body_key' => 'fd_fh_card_' . $card . '_b',
        'href' => $href, 'cta_key' => $cta,
    ];
    switch ((string)($state['mode'] ?? 'smallholder')) {
        case 'commercial':
            return [
                $mk('mech', 'farmer_community.php', 'fd_fh_open_community'),
                $mk('bulk', 'farmer_community.php', 'fd_fh_open_community'),
                $mk('storage', $calendarHref, 'fd_fh_open_calendar'),
                $mk('forward', 'market_connect.php', 'fd_fh_open_market'),
            ];
        case 'livestock_first':
            return [
                $mk('milk', $calendarHref, 'fd_fh_open_calendar'),
                $mk('eggs', $calendarHref, 'fd_fh_open_calendar'),
                $mk('feed', 'expenses.php', 'fd_fh_open_ledger'),
                $mk('vacc', 'calendar.php', 'fd_fh_open_calendar'),
                $mk('breeding', 'calendar.php', 'fd_fh_open_calendar'),
            ];
        default:
            return [
                $mk('budget', 'expenses.php', 'fd_fh_open_ledger'),
                $mk('kitchen', $cropsHref, 'fd_fh_open_crops'),
                $mk('localmarket', 'market_connect.php', 'fd_fh_open_market'),
                $mk('coop', 'farmer_community.php', 'fd_fh_open_community'),
            ];
    }
}

/** "Tailored for your farm" card strip (PURE renderer). */
function vayuma_fh_render_focus(array $state, ?string $lang = null): string
{
    $h = 'vayuma_fh_h';
    $cards = vayuma_fh_focus_cards($state);
    if (!$cards) return '';
    $acres = $state['acres'] ?? null;
    $sizeBit = (is_numeric($acres) && (float)$acres > 0)
        ? ' · ' . rtrim(rtrim(number_format((float)$acres, 2, '.', ''), '0'), '.') . ' ac'
        : '';
    $html = '<section class="fd-focus" id="fd-focus" aria-labelledby="fd-focus-title">'
        . '<div class="fd-focus__head"><h3 id="fd-focus-title">' . $h(vayuma_fh_tr('fd_fh_focus_title', $lang)) . '</h3>'
        . '<span class="vy-pill">' . $h(vayuma_fh_tr((string)($state['label_key'] ?? 'fd_fh_scale_smallholder'), $lang) . $sizeBit) . '</span></div>'
        . '<div class="fd-focus__grid">';
    foreach ($cards as $card) {
        $html .= '<article class="fd-focus__card">'
            . '<h4>' . $h(vayuma_fh_tr($card['title_key'], $lang)) . '</h4>'
            . '<p>' . $h(vayuma_fh_tr($card['body_key'], $lang)) . '</p>'
            . '<a class="vy-text-cta" href="' . $h($card['href']) . '">' . $h(vayuma_fh_tr($card['cta_key'], $lang)) . ' →</a>'
            . '</article>';
    }
    return $html . '</div></section>';
}

/* -------------------------------------------------------- lifecycle stages */

/** The seven crop lifecycle stages, in farmer-tap order. */
function vayuma_fh_stages(): array
{
    return [
        ['key' => 'land_prep', 'label_key' => 'fd_lc_land_prep'],
        ['key' => 'planting', 'label_key' => 'fd_lc_planting'],
        ['key' => 'emergence', 'label_key' => 'fd_lc_emergence'],
        ['key' => 'vegetative', 'label_key' => 'fd_lc_vegetative'],
        ['key' => 'flowering', 'label_key' => 'fd_lc_flowering'],
        ['key' => 'grain_fill', 'label_key' => 'fd_lc_grain_fill'],
        ['key' => 'harvest', 'label_key' => 'fd_lc_harvest'],
        ['key' => 'post_harvest', 'label_key' => 'fd_lc_post_harvest'],
    ];
}

function vayuma_fh_stage_index(?string $key): ?int
{
    // Legacy stage keys stored before the canonical 8-stage set.
    $aliases = ['pest_watch' => 'flowering', 'fruiting' => 'grain_fill', 'maturity' => 'harvest', 'established' => 'vegetative'];
    if ($key !== null && isset($aliases[$key])) $key = $aliases[$key];
    foreach (vayuma_fh_stages() as $i => $stage) {
        if ($stage['key'] === $key) return $i;
    }
    return null;
}

function vayuma_fh_valid_date($value): ?string
{
    $raw = trim((string)($value ?? ''));
    if ($raw === '' || !preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $raw, $m)) return null;
    if ((int)$m[1] < 1900 || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return null;
    return $m[1] . '-' . $m[2] . '-' . $m[3];
}

function vayuma_fh_day_diff(string $from, string $to): int
{
    $a = new DateTimeImmutable($from);
    $b = new DateTimeImmutable($to);
    return (int)$a->diff($b)->format('%r%a');
}

/**
 * Lifecycle state for one crop (PURE). The farmer's manual
 * `current_stage` (when the migration column exists and is populated)
 * wins over the date-derived stage; countdowns always derive from the
 * real planting date + crop profile cycle, so they stay honest.
 */
/**
 * Date-based lifecycle index (0–7) from the Intelligence Engine's stage
 * (vayuma_agro_crop_stage) so every surface reads one source of truth.
 * - Not dated yet → 0 (land prep).
 * - Annual crops map their engine stage onto the 8 stages.
 * - Perennials and enterprises have no date-based stage in the engine, so
 *   they return null until the farmer picks one. Previously they were pinned
 *   to index 3, which is why different crops appeared stuck on one stage.
 */
function vayuma_fh_engine_date_index(array $crop, string $today): ?int
{
    if (!function_exists('vayuma_agro_crop_stage')) return null;
    $stage = vayuma_agro_crop_stage($crop, $today);
    if (empty($stage['has_date'])) return 0;
    $key = $stage['key'] ?? null;
    if ($key === 'not_planted') return 0;
    $pct = isset($stage['pct']) && is_numeric($stage['pct']) ? (int)$stage['pct'] : null;
    switch ($key) {
        case 'establishment': return ($pct !== null && $pct >= 6) ? 2 : 1; // planting → emergence
        case 'vegetative': return 3;
        case 'flowering': return 4;
        case 'fruiting': return 5;   // grain fill
        case 'maturity': return 6;   // harvest window
        case 'harvest': return 7;    // post-harvest
        default: return null;        // enterprise / perennial: farmer selects
    }
}

function vayuma_fh_lifecycle(array $crop, string $today): array
{
    $today = vayuma_fh_valid_date($today) ?? date('Y-m-d');
    $stages = vayuma_fh_stages();
    $isLivestock = vayuma_fh_is_livestock($crop);
    $plant = vayuma_fh_valid_date($crop['planting_date'] ?? null) ?: vayuma_fh_valid_date($crop['establishment_date'] ?? null);
    $profile = ['type' => 'annual', 'days' => 110];
    if (function_exists('vayuma_agro_crop_profile')) {
        $profile = vayuma_agro_crop_profile((string)($crop['crop_name'] ?? ''), $crop['crop_category'] ?? null);
    }
    $cycle = isset($profile['days']) && is_numeric($profile['days']) ? (int)$profile['days'] : null;
    $type = (string)($profile['type'] ?? 'annual');

    $dayNum = $plant !== null ? vayuma_fh_day_diff($plant, $today) + 1 : null;
    /* Date-based stage comes from the Intelligence Engine's own stage function,
       so the Crops page, the dashboard and the engine always agree. */
    $dateIndex = vayuma_fh_engine_date_index($crop, $today);

    $manualIndex = vayuma_fh_stage_index(isset($crop['current_stage']) && is_string($crop['current_stage']) ? $crop['current_stage'] : null);
    $manual = $manualIndex !== null && !$isLivestock;
    $index = $isLivestock ? null : ($manual ? $manualIndex : $dateIndex);

    $harvestDate = vayuma_fh_valid_date($crop['harvest_start'] ?? null);
    if ($harvestDate === null && $plant !== null && $cycle && $type === 'annual') {
        $harvestDate = (new DateTimeImmutable($plant))->modify('+' . $cycle . ' days')->format('Y-m-d');
    }
    $daysToHarvest = $harvestDate !== null ? vayuma_fh_day_diff($today, $harvestDate) : null;
    $preharvest = !$isLivestock && $type === 'annual' && $daysToHarvest !== null && $daysToHarvest >= 0 && ($daysToHarvest <= 21 || $index === 6);

    $topdressIn = null;
    $floweringIn = null;
    if ($plant !== null && $cycle && $type === 'annual') {
        $topdressDate = (new DateTimeImmutable($plant))->modify('+' . (int)round($cycle * 0.30) . ' days')->format('Y-m-d');
        $flowerDate = (new DateTimeImmutable($plant))->modify('+' . (int)round($cycle * 0.50) . ' days')->format('Y-m-d');
        $topdressIn = vayuma_fh_day_diff($today, $topdressDate);
        $floweringIn = vayuma_fh_day_diff($today, $flowerDate);
    }

    return [
        'index' => $index,
        'key' => $index !== null ? $stages[$index]['key'] : null,
        'label_key' => $index !== null ? $stages[$index]['label_key'] : null,
        'next_key' => ($index !== null && $index < 7) ? $stages[$index + 1]['key'] : null,
        'next_label_key' => ($index !== null && $index < 7) ? $stages[$index + 1]['label_key'] : null,
        'pct' => $index !== null ? (int)round($index / 7 * 100) : 0,
        'manual' => $manual,
        'crop_name' => trim((string)($crop['crop_name'] ?? '')),
        'acreage' => isset($crop['acreage']) && is_numeric($crop['acreage']) ? (float)$crop['acreage'] : null,
        'target_qty' => isset($crop['target_yield']) && is_numeric($crop['target_yield']) ? (float)$crop['target_yield'] : null,
        'target_unit' => trim((string)($crop['target_yield_unit'] ?? '')),
        'is_livestock' => $isLivestock,
        'type' => $type,
        'day' => $dayNum,
        'harvest_date' => $harvestDate,
        'days_to_harvest' => $daysToHarvest,
        'preharvest' => $preharvest,
        'topdress_in' => $topdressIn,
        'flowering_in' => $floweringIn,
    ];
}

/** "Top-dress in 12d · Flowering in 30d · Harvest in 48d" style countdown line. */
function vayuma_fh_countdown_text(array $lc, ?string $lang = null): string
{
    $bits = [];
    $fmt = static function (string $labelKey, ?int $days) use ($lang, &$bits): void {
        if ($days === null) return;
        $label = vayuma_fh_tr($labelKey, $lang);
        if ($days === 0) $bits[] = $label . ' — ' . vayuma_fh_tr('fd_lc_due_now', $lang);
        elseif ($days > 0) $bits[] = $label . ' ' . vayuma_fh_tr('fd_lc_in', $lang, $days);
        else $bits[] = $label . ' ' . vayuma_fh_tr('fd_lc_overdue', $lang, abs($days));
    };
    $fmt('fd_lc_topdress', $lc['topdress_in'] ?? null);
    $fmt('fd_lc_flowering', $lc['flowering_in'] ?? null);
    $fmt('fd_lc_harvest', $lc['days_to_harvest'] ?? null);
    return implode(' · ', $bits);
}

/**
 * Interactive stage progress bar for an enterprise card (PURE renderer).
 * The advance button posts back to farmer_dashboard.php, which verifies
 * ownership + CSRF server-side and persists the next stage.
 */
function vayuma_fh_render_lifecycle(array $lc, int $cropId, int $farmId, string $csrf, ?string $lang = null, array $opts = []): string
{
    if (!empty($lc['is_livestock']) || ($lc['index'] ?? null) === null) return '';
    $h = 'vayuma_fh_h';
    $index = (int)$lc['index'];
    $segs = '';
    foreach (vayuma_fh_stages() as $i => $stage) {
        $segs .= '<span class="' . ($i <= $index ? 'is-on' : '') . '"></span>';
    }
    $label = vayuma_fh_tr((string)$lc['label_key'], $lang);
    $dayBit = (isset($lc['day']) && is_int($lc['day']) && $lc['day'] > 0)
        ? ' · ' . vayuma_fh_tr('fd_lc_dap', $lang, $lc['day']) : '';
    $html = '<div class="fd-lc" data-fd-lifecycle>'
        . '<div class="fd-lc__head"><span class="fd-lc__label">' . $h(vayuma_fh_tr('fd_lc_current', $lang, $label)) . '</span>'
        . '<span class="tnum">' . $h($dayBit !== '' ? trim($dayBit, ' ·') : '') . '</span>'
        . (!empty($lc['manual']) ? '<span class="fd-lc__manual">' . $h(vayuma_fh_tr('fd_lc_manual', $lang)) . '</span>' : '')
        . '</div>'
        . '<div class="fd-lc__bar" role="img" aria-label="' . $h($label . ' · ' . $lc['pct'] . '%') . '">' . $segs . '</div>';
    $countdown = vayuma_fh_countdown_text($lc, $lang);
    if ($countdown !== '') $html .= '<p class="fd-lc__count tnum">' . $h($countdown) . '</p>';
    if (!empty($lc['harvest_date'])) {
        $harvestLabel = function_exists('vayuma_fd_date_display')
            ? vayuma_fd_date_display($lc['harvest_date'], $lang)
            : (string)$lc['harvest_date'];
        $html .= '<p class="fd-lc__window">' . $h(vayuma_fh_tr('fd_lc_harvest_window', $lang, $harvestLabel)) . '</p>';
    }
    if (!empty($lc['preharvest']) && $cropId > 0) {
        $preBits = [];
        if (!empty($lc['crop_name'])) $preBits[] = (string)$lc['crop_name'];
        if (isset($lc['acreage']) && is_numeric($lc['acreage']) && (float)$lc['acreage'] > 0) {
            $preBits[] = rtrim(rtrim((string)(float)$lc['acreage'], '0'), '.') . ' ac';
        }
        if (isset($lc['days_to_harvest']) && is_int($lc['days_to_harvest']) && $lc['days_to_harvest'] >= 0) {
            $preBits[] = vayuma_fh_tr('fd_lc_harvest_ready_in', $lang, $lc['days_to_harvest']);
        }
        if (isset($lc['target_qty']) && is_numeric($lc['target_qty']) && (float)$lc['target_qty'] > 0 && !empty($lc['target_unit'])) {
            $preBits[] = 'Est. ' . rtrim(rtrim((string)(float)$lc['target_qty'], '0'), '.') . ' ' . (string)$lc['target_unit'];
        }
        $html .= '<p class="fd-lc__pre"><strong>' . $h(vayuma_fh_tr('fd_lc_preharvest', $lang)) . '</strong> '
            . ($preBits ? '<span>' . $h(implode(' · ', $preBits)) . '</span> ' : '')
            . '<a class="vy-text-cta" href="add_produce.php?crop=' . $cropId . '">' . $h(vayuma_fh_tr('fd_lc_prelist_cta', $lang)) . ' →</a></p>';
    }
    /* 'advance' => false hides the inline advance button where the card already offers one (Crops). */
    $showAdvance = !array_key_exists('advance', $opts) || (bool)$opts['advance'];
    if ($showAdvance && $cropId > 0 && ($lc['next_key'] ?? null) !== null) {
        $html .= '<form method="post" action="farmer_dashboard.php" class="fd-lc__advance" data-field-action="advance_stage">'
            . '<input type="hidden" name="fd_action" value="advance_stage">'
            . '<input type="hidden" name="crop_id" value="' . $cropId . '">'
            . '<input type="hidden" name="farm_id" value="' . $farmId . '">'
            . '<input type="hidden" name="fd_csrf" value="' . $h($csrf) . '">'
            . '<button type="submit" class="va-btn va-btn--outline va-btn--sm">'
            . $h(vayuma_fh_tr('fd_lc_advance', $lang, vayuma_fh_tr((string)$lc['next_label_key'], $lang)))
            . '</button></form>';
    }
    return $html . '</div>';
}

/** Herd & flock line for livestock enterprises (no crop lifecycle). */
function vayuma_fh_render_herd_line(array $crop, int $farmId, ?string $lang = null, ?array $metrics = null): string
{
    $h = 'vayuma_fh_h';
    $href = 'calendar.php#fc-add-h';
    $fmtNum = static fn($v): string => rtrim(rtrim(number_format((float)$v, 1, '.', ''), '0'), '.');
    $metricBits = '';
    if (is_array($metrics)) {
        $bits = [];
        if (isset($metrics['milk_today']) && is_numeric($metrics['milk_today'])) {
            $bits[] = vayuma_fh_tr('fd_herd_today_milk', $lang, $fmtNum($metrics['milk_today']));
        }
        if (isset($metrics['milk_avg7']) && is_numeric($metrics['milk_avg7'])) {
            $bits[] = vayuma_fh_tr('fd_herd_avg_milk', $lang, $fmtNum($metrics['milk_avg7']));
        }
        if (isset($metrics['eggs_today']) && is_numeric($metrics['eggs_today'])) {
            $bits[] = vayuma_fh_tr('fd_herd_today_eggs', $lang, (int)$metrics['eggs_today']);
        }
        if ($bits) $metricBits .= '<p class="fd-herd__metrics tnum">' . $h(implode(' · ', $bits)) . '</p>';
        if (isset($metrics['feed_stock_days']) && is_numeric($metrics['feed_stock_days'])) {
            $daysLeft = (int)$metrics['feed_stock_days'];
            $metricBits .= '<p class="fd-herd__feed' . ($daysLeft <= 5 ? ' is-low' : '') . ' tnum">'
                . $h(vayuma_fh_tr($daysLeft <= 5 ? 'fd_herd_feed_low' : 'fd_herd_feed_ok', $lang, $daysLeft)) . '</p>';
        }
    }
    return '<div class="fd-herd" data-fd-herd>'
        . '<p class="fd-herd__title">' . $h(vayuma_fh_tr('fd_ent_herd_title', $lang)) . '</p>'
        . '<p class="fd-herd__body">' . $h(vayuma_fh_tr('fd_ent_herd_body', $lang)) . '</p>'
        . $metricBits
        . '<div class="fd-herd__actions"><button type="button" class="va-btn va-btn--outline va-btn--sm" data-drawer="livestock">'
        . $h(vayuma_fh_tr('fd_ent_herd_cta', $lang)) . '</button>'
        . '<a class="vy-text-cta" href="' . $h($href) . '">' . $h(vayuma_fh_tr('fd_fh_open_calendar', $lang)) . ' →</a></div>'
        . '</div>';
}

/**
 * Real livestock output metrics from livestock_daily_logs (best-effort):
 * today's milk/eggs (EAT date), 7-day milk average, latest feed stock days.
 * Returns all-null metrics when no logs exist — never invented figures.
 */
function vayuma_fh_livestock_metrics($conn, int $userId, int $farmId): array
{
    $out = ['milk_today' => null, 'milk_avg7' => null, 'eggs_today' => null, 'feed_stock_days' => null, 'last_date' => null];
    if ($userId < 1 || $farmId < 1) return $out;
    try {
        $eatToday = (new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('Y-m-d');
        $from7 = (new DateTimeImmutable($eatToday))->modify('-7 days')->format('Y-m-d');
        $stmt = $conn->prepare(
            'SELECT log_date, milk_litres, eggs_count, feed_stock_days FROM livestock_daily_logs
             WHERE user_id = ? AND farm_id = ? AND log_date >= ? AND log_date <= ?
             ORDER BY log_date ASC'
        );
        if (!$stmt) return $out;
        $stmt->bind_param('iiss', $userId, $farmId, $from7, $eatToday);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        if (!is_array($rows) || !$rows) return $out;
        $milkValues = [];
        foreach ($rows as $row) {
            $out['last_date'] = (string)$row['log_date'];
            if (isset($row['feed_stock_days']) && is_numeric($row['feed_stock_days'])) {
                $out['feed_stock_days'] = (int)$row['feed_stock_days'];
            }
            if ((string)$row['log_date'] === $eatToday) {
                if (isset($row['milk_litres']) && is_numeric($row['milk_litres'])) $out['milk_today'] = (float)$row['milk_litres'];
                if (isset($row['eggs_count']) && is_numeric($row['eggs_count'])) $out['eggs_today'] = (int)$row['eggs_count'];
            }
            if (isset($row['milk_litres']) && is_numeric($row['milk_litres'])) $milkValues[] = (float)$row['milk_litres'];
        }
        if ($milkValues) $out['milk_avg7'] = round(array_sum($milkValues) / count($milkValues), 1);
        return $out;
    } catch (Throwable $e) {
        return $out;
    }
}

/* ------------------------------------------------- location verification */

/** Verification state of a farm_locations row (PURE). */
function vayuma_fh_location_state(?array $loc): array
{
    $county = trim((string)($loc['county_name'] ?? ''));
    $sub = trim((string)($loc['sub_county_name'] ?? ''));
    $ward = trim((string)($loc['ward_name'] ?? ''));
    $source = trim((string)($loc['location_source'] ?? ''));
    $lat = isset($loc['latitude']) && is_numeric($loc['latitude']) ? (float)$loc['latitude'] : null;
    $lon = isset($loc['longitude']) && is_numeric($loc['longitude']) ? (float)$loc['longitude'] : null;
    $hasGps = $lat !== null && $lon !== null && $lat >= -5.1 && $lat <= 5.7 && $lon >= 33.4 && $lon <= 42.1;
    if (function_exists('vayuma_kenya_coordinates_valid') && $lat !== null && $lon !== null) {
        $hasGps = (bool)vayuma_kenya_coordinates_valid($lat, $lon);
    }
    $hasWard = $ward !== '' || !empty($loc['ward_id']);
    $hasCounty = $county !== '' || !empty($loc['county_id']);
    $hasSubcounty = $sub !== '' || !empty($loc['sub_county_id']);
    $official = in_array($source, ['catalogue', 'gps'], true);
    $columnStatus = trim((string)($loc['verification_status'] ?? ''));
    $fieldVerified = $columnStatus === 'verified';
    // GPS alone is useful for weather, but it does not verify a farm.
    // Require an official area chain and a pin, or explicit field verification.
    $verified = $fieldVerified || ($official && $hasCounty && $hasSubcounty && $hasWard && $hasGps);
    $missing = !$hasCounty && !$hasGps;
    $state = $missing ? 'missing' : ($fieldVerified ? 'field_verified' : ($verified ? 'verified' : ($hasGps ? 'gps_pinned' : 'unverified')));
    return [
        'state' => $state,
        'status' => $missing ? 'missing' : ($verified ? 'verified' : 'pending'),
        'has_gps' => $hasGps,
        'has_ward' => $hasWard,
        'has_county' => $hasCounty,
        'has_subcounty' => $hasSubcounty,
        'official' => $official,
        'source' => $source,
        'county' => $county, 'sub_county' => $sub, 'ward' => $ward,
        'lat' => $lat, 'lon' => $lon,
    ];
}

/** "Ward · Sub-county · County" structured place label (PURE). */
function vayuma_fh_place_label(?array $loc): string
{
    if (!is_array($loc)) return '';
    $parts = [];
    foreach (['ward_name', 'sub_county_name', 'county_name'] as $key) {
        $v = trim((string)($loc[$key] ?? ''));
        if ($v !== '') $parts[] = $v;
    }
    return implode(' · ', $parts);
}

/**
 * Inline verification drawer for the farm card (PURE renderer): explains
 * what triggers verification and links to the location editor.
 */
function vayuma_fh_render_location_drawer(int $farmId, ?array $loc, ?string $lang = null, string $statusPrefix = ''): string
{
    if ($farmId < 1) return '';
    $h = 'vayuma_fh_h';
    $state = vayuma_fh_location_state($loc);
    $statusKey = ($state['state'] ?? '') === 'field_verified' ? 'fd_loc_field_verified'
        : (($state['state'] ?? '') === 'verified' ? 'fd_loc_verified'
        : (($state['state'] ?? '') === 'gps_pinned' ? 'fd_loc_gps_pinned'
        : ($state['state'] === 'missing' ? 'fd_loc_missing' : 'fd_loc_unverified')));
    $mark = static fn(bool $done): string => $done
        ? '<span class="fd-loc-drawer__mark is-done" aria-hidden="true">✓</span>'
        : '<span class="fd-loc-drawer__mark" aria-hidden="true">○</span>';
    $regionLine = '';
    if (!empty($state['county']) && function_exists('vayuma_county_centroid')) {
        $centroid = vayuma_county_centroid($state['county']);
        if (is_array($centroid) && !empty($centroid['region'])) {
            $regionLine .= '<p>' . $h(vayuma_fh_tr('fd_loc_region', $lang)) . ': ' . $h((string)$centroid['region']) . '</p>';
        }
    }
    if ($state['has_gps']) {
        $regionLine .= '<p class="tnum">' . $h(vayuma_fh_tr('fd_loc_coords', $lang)) . ': '
            . number_format((float)$state['lat'], 4, '.', '') . '°, ' . number_format((float)$state['lon'], 4, '.', '') . '°</p>';
    }
    $html = '<details class="fd-loc-drawer" id="fd-loc-drawer">'
        . '<summary class="fd-loc-drawer__summary"><span class="fd-loc-drawer__status is-' . $state['status'] . '">' . ($statusPrefix !== '' ? $h($statusPrefix) . ' · ' : '') . $h(vayuma_fh_tr($statusKey, $lang)) . '</span>'
        . '<span class="fd-loc-drawer__hint">' . $h(vayuma_fh_tr('fd_loc_drawer_title', $lang)) . '</span></summary>'
        . '<div class="fd-loc-drawer__body">'
        . '<p>' . $h(vayuma_fh_tr('fd_loc_drawer_body', $lang)) . '</p>' . $regionLine . '<ul>';
    $html .= '<li>' . $mark($state['has_gps']) . $h(vayuma_fh_tr('fd_loc_step_gps', $lang)) . '</li>';
    $html .= '<li>' . $mark($state['official'] && $state['has_county'] && $state['has_subcounty'] && $state['has_ward']) . $h(vayuma_fh_tr('fd_loc_step_official', $lang)) . '</li>';
    $html .= '<li>' . $mark(($state['state'] ?? '') === 'field_verified') . $h(vayuma_fh_tr('fd_loc_step_docs', $lang)) . '</li>';
    $html .= '</ul>';
    if ($state['status'] !== 'verified') {
        $ctaKey = !empty($state['has_gps']) ? 'fd_loc_complete_details' : 'fd_loc_cta';
        $html .= '<a class="va-btn va-btn--primary va-btn--sm" href="farm_edit.php?id=' . $farmId . '#location">'
            . $h(vayuma_fh_tr($ctaKey, $lang)) . ' →</a>';
    } else {
        $html .= '<a class="vy-text-cta" href="farm_edit.php?id=' . $farmId . '#location">'
            . $h(vayuma_fh_tr('fd_loc_update_pin', $lang)) . ' →</a>';
    }
    return $html . '</div></details>';
}

/* --------------------------------------------------------- action summary */

/** Unified one-line status for the merged Today's Action Hub (PURE). */
function vayuma_fh_render_action_summary(array $counts, ?string $lang = null): string
{
    $h = 'vayuma_fh_h';
    $open = max(0, (int)($counts['open'] ?? 0));
    $overdue = max(0, (int)($counts['overdue'] ?? 0));
    $done = max(0, (int)($counts['done'] ?? 0));
    if ($open === 0 && $overdue === 0) {
        $text = vayuma_fh_tr('fd_hub_all_done', $lang) . ($done > 0 ? ' (' . $done . ' ' . vayuma_fh_tr('fd_hub_done_word', $lang) . ')' : '');
    } else {
        $text = vayuma_fh_tr('fd_hub_open_summary', $lang, $open, $overdue, $done);
    }
    return '<p class="fd-actionhub__summary" role="status">' . $h($text) . '</p>';
}

/* ------------------------------------------------------------- community */

/** County + enterprise circle definitions for a farm (PURE). */
function vayuma_fh_circle_defs(array $farm, array $crops, ?array $loc): array
{
    $county = trim((string)($loc['county_name'] ?? ($farm['county_name'] ?? '')));
    if ($county === '') $county = 'Kenya';
    $defs = [[
        'county' => $county, 'key' => 'general', 'label' => 'All farmers',
        'name' => $county . ' Farmers Circle',
    ]];
    $seen = ['general' => true];
    foreach ($crops as $crop) {
        if (!is_array($crop)) continue;
        $name = trim((string)($crop['crop_name'] ?? ''));
        if ($name === '') continue;
        $isLivestock = vayuma_fh_is_livestock($crop);
        $key = $isLivestock ? 'livestock' : 'crop:' . vayuma_fh_slug($name);
        $label = $isLivestock ? 'Livestock farmers' : $name . ' growers';
        if (isset($seen[$key])) continue;
        $seen[$key] = true;
        $defs[] = ['county' => $county, 'key' => $key, 'label' => $label, 'name' => $county . ' ' . $label];
        if (count($defs) >= 4) break;
    }
    return $defs;
}

/**
 * Create (if needed) and join the farmer's county/enterprise circles,
 * then return memberships with member counts. Best-effort: missing
 * migration tables yield [].
 */
function vayuma_fh_ensure_circles($conn, int $userId, array $farm, array $crops, ?array $loc): array
{
    if ($userId < 1 || (int)($farm['id'] ?? 0) < 1) return [];
    try {
        $farmId = (int)$farm['id'];
        $circleStmt = $conn->prepare(
            'INSERT INTO farmer_circles (county_name, enterprise_key, enterprise_label, name)
             VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)'
        );
        if (!$circleStmt) return [];
        foreach (vayuma_fh_circle_defs($farm, $crops, $loc) as $def) {
            $circleStmt->bind_param('ssss', $def['county'], $def['key'], $def['label'], $def['name']);
            $circleStmt->execute();
        }
        $circleStmt->close();
        $memberStmt = $conn->prepare(
            'INSERT IGNORE INTO farmer_circle_members (circle_id, user_id, farm_id)
             SELECT c.id, ?, ? FROM farmer_circles c
             WHERE c.county_name = ? AND c.enterprise_key IN (' . implode(',', array_fill(0, max(1, count(vayuma_fh_circle_defs($farm, $crops, $loc))), '?')) . ')'
        );
        if (!$memberStmt) return [];
        $defs = vayuma_fh_circle_defs($farm, $crops, $loc);
        $county = $defs[0]['county'];
        $types = 'iis' . str_repeat('s', count($defs));
        $vals = [$userId, $farmId, $county];
        foreach ($defs as $def) $vals[] = $def['key'];
        $memberStmt->bind_param($types, ...$vals);
        $memberStmt->execute();
        $memberStmt->close();
    } catch (Throwable $e) {
        error_log('VAYUMA circles unavailable: ' . get_class($e));
        return [];
    }
    return vayuma_fh_my_circles($conn, $userId);
}

/** Circles the farmer belongs to, with member counts (best-effort). */
function vayuma_fh_my_circles($conn, int $userId): array
{
    if ($userId < 1) return [];
    try {
        $stmt = $conn->prepare(
            'SELECT c.id, c.county_name, c.enterprise_key, c.enterprise_label, c.name,
                    (SELECT COUNT(*) FROM farmer_circle_members m WHERE m.circle_id = c.id) AS member_count
             FROM farmer_circles c
             INNER JOIN farmer_circle_members me ON me.circle_id = c.id AND me.user_id = ?
             ORDER BY c.enterprise_key = \'general\' DESC, c.name ASC'
        );
        if (!$stmt) return [];
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return is_array($rows) ? $rows : [];
    } catch (Throwable $e) {
        return [];
    }
}

/** Pinned-first circle feed posts (best-effort). */
function vayuma_fh_circle_posts($conn, array $circleIds, int $limit = 5): array
{
    $circleIds = array_values(array_filter(array_map('intval', $circleIds)));
    if (!$circleIds) return [];
    try {
        $placeholders = implode(',', array_fill(0, count($circleIds), '?'));
        $stmt = $conn->prepare(
            'SELECT p.id, p.circle_id, p.kind, p.title, p.body, p.is_pinned, p.created_at,
                    c.name AS circle_name, u.full_name AS author_name, u.role AS author_role
             FROM farmer_circle_posts p
             INNER JOIN farmer_circles c ON c.id = p.circle_id
             LEFT JOIN users u ON u.id = p.user_id
             WHERE p.circle_id IN (' . $placeholders . ')
             ORDER BY p.is_pinned DESC, p.created_at DESC LIMIT ' . max(1, min(20, $limit))
        );
        if (!$stmt) return [];
        $types = str_repeat('i', count($circleIds));
        $stmt->bind_param($types, ...$circleIds);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return is_array($rows) ? $rows : [];
    } catch (Throwable $e) {
        return [];
    }
}

/** Open group buys (machinery / input pooling) for the circles (best-effort). */
function vayuma_fh_group_buys($conn, array $circleIds, int $limit = 3): array
{
    $circleIds = array_values(array_filter(array_map('intval', $circleIds)));
    if (!$circleIds) return [];
    try {
        $placeholders = implode(',', array_fill(0, count($circleIds), '?'));
        $stmt = $conn->prepare(
            'SELECT g.id, g.organizer_id, g.item_name, g.quantity, g.unit, g.target_price, g.closes_at, c.name AS circle_name
             FROM farmer_circle_group_buys g
             INNER JOIN farmer_circles c ON c.id = g.circle_id
             WHERE g.circle_id IN (' . $placeholders . ') AND g.status = \'open\'
               AND (g.closes_at IS NULL OR g.closes_at >= CURDATE())
             ORDER BY g.created_at DESC LIMIT ' . max(1, min(10, $limit))
        );
        if (!$stmt) return [];
        $types = str_repeat('i', count($circleIds));
        $stmt->bind_param($types, ...$circleIds);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return is_array($rows) ? $rows : [];
    } catch (Throwable $e) {
        return [];
    }
}

/** Community preview card for the dashboard (PURE renderer). */
function vayuma_fh_render_community_preview(array $circles, array $posts, array $groupBuys, ?string $lang = null): string
{
    $h = 'vayuma_fh_h';
    $html = '<section class="vy-bento-card vy-bento-col-5 fd-community" id="dash-community" aria-labelledby="fd-comm-title">'
        . '<header class="vy-card-header"><div><h2 class="vy-card-title" id="fd-comm-title">' . $h(vayuma_fh_tr('fd_comm_title', $lang)) . '</h2>'
        . '<p class="vy-card-sub">' . $h(vayuma_fh_tr('fd_comm_sub', $lang)) . '</p></div>'
        . '<a class="va-btn va-btn--outline va-btn--sm" href="farmer_community.php">' . $h(vayuma_fh_tr('fd_comm_open', $lang)) . ' →</a></header>';
    if (!$circles) {
        $html .= '<p class="vy-card-copy">' . $h(vayuma_fh_tr('fd_comm_no_circles', $lang)) . '</p>';
        return $html . '</section>';
    }
    $html .= '<ul class="fd-comm__chips">';
    foreach ($circles as $circle) {
        $html .= '<li><a class="fd-comm__chip" href="farmer_community.php">' . $h((string)($circle['name'] ?? ''))
            . ' <span class="tnum">(' . (int)($circle['member_count'] ?? 0) . ')</span></a></li>';
    }
    $html .= '</ul>';
    $shownPosts = 0;
    foreach ($posts as $post) {
        if ($shownPosts >= 3) break;
        $shownPosts++;
        $pinned = !empty($post['is_pinned']);
        $kind = (string)($post['kind'] ?? 'update');
        $kindKey = 'fd_comm_kind_' . $kind;
        $kindLabel = vayuma_fh_tr($kindKey, $lang);
        if ($kindLabel === $kindKey) $kindLabel = ucfirst($kind);
        $rolePill = '';
        if (!empty($post['author_role']) && function_exists('vayuma_role_label')) {
            $rolePill = '<span class="fd-comm__role">' . $h(vayuma_role_label((string)$post['author_role'], $lang)) . '</span>';
        }
        $html .= '<article class="fd-comm__post' . ($pinned ? ' is-pinned' : '') . '">'
            . '<span class="fd-comm__kind is-' . $h($kind) . '">' . $h($kindLabel) . '</span>' . $rolePill
            . ($pinned ? '<span class="fd-comm__tag">' . $h(vayuma_fh_tr('fd_comm_pinned', $lang)) . '</span>' : '')
            . '<strong>' . $h(mb_substr((string)($post['title'] ?? ''), 0, 90)) . '</strong>'
            . '<span class="fd-comm__meta">' . $h((string)($post['circle_name'] ?? '')) . '</span></article>';
    }
    foreach ($groupBuys as $buy) {
        $html .= '<p class="fd-comm__buy"><span class="fd-comm__tag">' . $h(vayuma_fh_tr('fd_comm_groupbuy', $lang)) . '</span> '
            . $h(mb_substr((string)($buy['item_name'] ?? ''), 0, 60)) . '</p>';
        break;
    }
    return $html . '</section>';
}

/* --------------------------------------------------- prices & buyer match */

/**
 * Price ticker rows: admin-entered commodity_prices first; otherwise
 * live aggregates from available produce_listings. Never invented.
 */
function vayuma_fh_price_rows($conn, int $limit = 6): array
{
    try {
        $stmt = $conn->prepare(
            'SELECT commodity, market, unit, price, as_of FROM commodity_prices
             WHERE is_active = 1 ORDER BY as_of DESC, id DESC LIMIT ' . max(1, min(12, $limit))
        );
        if ($stmt) {
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
            if (is_array($rows) && $rows) {
                return ['source' => 'table', 'rows' => $rows];
            }
        }
    } catch (Throwable $e) {
        // table not migrated yet — fall through to listings
    }
    try {
        $stmt = $conn->prepare(
            'SELECT produce_name AS commodity, location AS market, unit, AVG(price_per_unit) AS price, COUNT(*) AS n
             FROM produce_listings
             WHERE status = \'available\' AND price_per_unit > 0
             GROUP BY produce_name, unit, location
             ORDER BY n DESC LIMIT ' . max(1, min(12, $limit))
        );
        if (!$stmt) return ['source' => 'none', 'rows' => []];
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return ['source' => is_array($rows) && $rows ? 'listings' : 'none', 'rows' => is_array($rows) ? $rows : []];
    } catch (Throwable $e) {
        return ['source' => 'none', 'rows' => []];
    }
}

/** Open buyer requests matching the farmer's crops/county (best-effort). */
function vayuma_fh_buyer_matches($conn, array $crops, ?string $county, int $limit = 3): array
{
    try {
        $stmt = $conn->prepare(
            'SELECT id, crop_name, category, county_name, quantity, unit, price_offer, price_unit
             FROM buyer_requests
             WHERE status = \'open\' AND (expires_at IS NULL OR expires_at >= CURDATE())
             ORDER BY created_at DESC LIMIT 25'
        );
        if (!$stmt) return [];
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    } catch (Throwable $e) {
        return [];
    }
    if (!is_array($rows) || !$rows) return [];
    $countyKey = vayuma_fh_slug((string)($county ?? ''));
    $matches = [];
    foreach ($rows as $row) {
        $needle = strtolower(trim((string)($row['crop_name'] ?? '')));
        $matchedCropId = 0;
        foreach ($crops as $crop) {
            if (!is_array($crop)) continue;
            $name = strtolower(trim((string)($crop['crop_name'] ?? '')));
            $cat = strtolower(trim((string)($crop['crop_category'] ?? '')));
            if ($name !== '' && ($needle === $name || str_contains($name, $needle) || str_contains($needle, $name) || ($cat !== '' && str_contains($needle, $cat)))) {
                $matchedCropId = (int)($crop['id'] ?? 0);
                break;
            }
        }
        if ($matchedCropId < 1 && $needle !== '') {
            // County-only relevance is not enough: the crop must match.
            continue;
        }
        $row['matched_crop_id'] = $matchedCropId;
        $row['same_county'] = $countyKey !== '' && vayuma_fh_slug((string)($row['county_name'] ?? '')) === $countyKey;
        $matches[] = $row;
        if (count($matches) >= $limit) break;
    }
    return $matches;
}

/** Compact county price ticker (PURE renderer). */
function vayuma_fh_render_price_ticker(array $priceData, ?string $lang = null): string
{
    $h = 'vayuma_fh_h';
    $rows = (array)($priceData['rows'] ?? []);
    $html = '<div class="fd-prices" data-fd-prices>'
        . '<h3 class="fd-prices__title">' . $h(vayuma_fh_tr('fd_mkt_prices_title', $lang)) . '</h3>';
    if (!$rows) {
        $html .= '<p class="vy-card-copy">' . $h(vayuma_fh_tr('fd_mkt_prices_empty', $lang)) . '</p>';
        return $html . '</div>';
    }
    $html .= '<ul class="fd-prices__row">';
    foreach ($rows as $row) {
        $price = isset($row['price']) && is_numeric($row['price']) ? 'KSh ' . number_format((float)$row['price'], 0) : '—';
        $unit = trim((string)($row['unit'] ?? ''));
        $market = trim((string)($row['market'] ?? ''));
        $html .= '<li class="fd-prices__chip"><strong>' . $h(mb_substr((string)($row['commodity'] ?? ''), 0, 40)) . '</strong>'
            . '<span class="tnum">' . $h($price . ($unit !== '' ? ' / ' . $unit : '')) . '</span>'
            . ($market !== '' ? '<span class="fd-prices__market">' . $h(mb_substr($market, 0, 30)) . '</span>' : '')
            . '</li>';
    }
    $html .= '</ul><p class="fd-prices__source">'
        . $h(vayuma_fh_tr(($priceData['source'] ?? '') === 'table' ? 'fd_mkt_prices_from_table' : 'fd_mkt_prices_from_listings', $lang))
        . '</p></div>';
    return $html;
}

/** Direct buyer-match cards with one-click Offer Produce (PURE renderer). */
function vayuma_fh_render_buyer_matches(array $matches, ?string $lang = null): string
{
    $h = 'vayuma_fh_h';
    $html = '<div class="fd-buyers" data-fd-buyers>'
        . '<h3 class="fd-buyers__title">' . $h(vayuma_fh_tr('fd_mkt_buyers_title', $lang)) . '</h3>';
    if (!$matches) {
        $html .= '<p class="vy-card-copy">' . $h(vayuma_fh_tr('fd_mkt_no_buyers', $lang)) . '</p>';
        return $html . '</div>';
    }
    $html .= '<ul class="fd-buyers__list">';
    foreach ($matches as $match) {
        $cropId = (int)($match['matched_crop_id'] ?? 0);
        $href = 'add_produce.php' . ($cropId > 0 ? '?crop=' . $cropId : '');
        $qty = (isset($match['quantity']) && is_numeric($match['quantity']) && (float)$match['quantity'] > 0)
            ? rtrim(rtrim((string)(float)$match['quantity'], '0'), '.') . ' ' . trim((string)($match['unit'] ?? '')) : '';
        $price = (isset($match['price_offer']) && is_numeric($match['price_offer']) && (float)$match['price_offer'] > 0)
            ? ' · KSh ' . number_format((float)$match['price_offer'], 0) . (!empty($match['price_unit']) ? ' / ' . trim((string)$match['price_unit']) : '') : '';
        $html .= '<li class="fd-buyers__card"><div class="fd-buyers__body">'
            . '<strong>' . $h(mb_substr((string)($match['crop_name'] ?? ''), 0, 50)) . '</strong>'
            . '<span>' . $h(trim($qty . $price . ' · ' . trim((string)($match['county_name'] ?? '')), ' ·')) . '</span></div>'
            . '<a class="va-btn va-btn--primary va-btn--sm" href="' . $h($href) . '">' . $h(vayuma_fh_tr('fd_mkt_offer', $lang)) . '</a></li>';
    }
    return $html . '</ul></div>';
}
