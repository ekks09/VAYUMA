<?php
/**
 * VAYUMA — Farmer dashboard cards (deterministic, no AI, no writes).
 *
 *   • Farm Setup Progress  — ONE card for every setup nudge (profile, free
 *     month, farm location, first crop, planting dates, first listing).
 *   • Today & Next 7 Days  — the daily checklist plus the calendar rows of the
 *     coming week, with a single "set planting date" prompt.
 *   • Marketplace          — zero state ("No produce listed yet") until the
 *     farmer has listings; category counts only once listings exist.
 *   • VAYUMA TRIX AI Support availability, checked at render time.
 *   • Quick actions        — at most six, never repeating the hero or cards.
 *
 * Builders are PURE (arrays in, arrays out) so tests run without a database;
 * renderers escape every value with htmlspecialchars(…, ENT_QUOTES, 'UTF-8')
 * and only link to real routes. Nothing here inserts notifications or calls
 * an AI service. Strings: includes/lang_dashboard.php (en / sw).
 */

require_once __DIR__ . '/../includes/escape.php';

const VAYUMA_FD_MAX_QUICK = 6;
const VAYUMA_FD_TIMELINE_DAYS = 7;
const VAYUMA_FD_ROWS_PER_DAY = 3;

/* ------------------------------------------------------------- i18n */

function vayuma_fd_dict(): array
{
    static $dict = null;
    if ($dict === null) {
        $translations = [];
        include __DIR__ . '/../includes/lang_dashboard.php';
        $dict = is_array($translations) ? $translations : [];
    }
    return $dict;
}

function vayuma_fd_lang(?string $lang = null): string
{
    $lang = $lang ?? (string)($GLOBALS['current_language'] ?? 'en');
    if ($lang === 'sheng') return 'sw'; // retired option reads as Kiswahili
    return in_array($lang, ['en', 'sw'], true) ? $lang : 'en';
}

/** Translate (sw → en fallback) and fill %s / %d placeholders. */
function vayuma_fd_tr(string $key, ?string $lang = null, ...$args): string
{
    $dict = vayuma_fd_dict();
    $lang = vayuma_fd_lang($lang);
    $text = $dict[$lang][$key] ?? ($dict['en'][$key] ?? $key);
    if (!$args) return str_replace('%%', '%', $text);
    $out = @vsprintf($text, $args);
    return is_string($out) ? $out : $text;
}

function vayuma_fd_h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function vayuma_fd_arrow(): string
{
    return '<svg class="vy-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg>';
}

function vayuma_fd_sprite(string $icon): string
{
    return '<svg class="va-icon" aria-hidden="true" focusable="false"><use href="frontend/images/icons.svg?v=20261202#va-icon-' . vayuma_fd_h($icon) . '"/></svg>';
}

/** Short date label: "Today", "Tomorrow", else "Wed 2 Dec" (en / sw). */
function vayuma_fd_date_label(string $date, string $today, ?string $lang = null): string
{
    $ts = strtotime($date);
    $base = strtotime($today);
    if ($ts === false || $base === false) return $date;
    $diff = (int)round(($ts - $base) / 86400);
    if ($diff === 0) return vayuma_fd_tr('fd_tl_today', $lang);
    if ($diff === 1) return vayuma_fd_tr('fd_tl_tomorrow', $lang);
    $days = explode(',', vayuma_fd_tr('fd_tl_days', $lang));
    $months = explode(',', vayuma_fd_tr('fd_tl_months', $lang));
    return ($days[(int)date('N', $ts) - 1] ?? '') . ' ' . (int)date('j', $ts) . ' ' . ($months[(int)date('n', $ts) - 1] ?? '');
}

/**
 * A stored date as 'Y-m-d', or null when it is empty, unparseable or a
 * MySQL zero date ('0000-00-00', '0000-00-00 00:00:00') / before 1900.
 */
function vayuma_fd_valid_date($value): ?string
{
    $raw = trim((string)($value ?? ''));
    if ($raw === '' || !preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $raw, $m)) return null;
    if ((int)$m[1] < 1900 || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return null;
    return $m[1] . '-' . $m[2] . '-' . $m[3];
}

/** "1 Oct 2026" (en / sw month names) or "—" for a missing / zero date. */
function vayuma_fd_date_display($value, ?string $lang = null): string
{
    $date = vayuma_fd_valid_date($value);
    if ($date === null) return '—';
    $ts = strtotime($date);
    $months = explode(',', vayuma_fd_tr('fd_tl_months', $lang));
    return (int)date('j', $ts) . ' ' . ($months[(int)date('n', $ts) - 1] ?? date('M', $ts)) . ' ' . date('Y', $ts);
}

/* ---------------------------------------------------- Farm profile card */

/** Localised land-tenure label (the setup catalogue stores English words). */
function vayuma_fd_tenure_label($value, ?string $lang = null): string
{
    $raw = trim((string)($value ?? ''));
    if ($raw === '') return vayuma_fd_tr('fd_farm_not_set', $lang);
    $map = ['owned' => 'owned', 'leased' => 'leased', 'rented' => 'leased', 'family land' => 'family', 'family' => 'family',
        'communal land' => 'communal', 'communal' => 'communal', 'other' => 'other'];
    $key = $map[strtolower($raw)] ?? null;
    return $key !== null ? vayuma_fd_tr('fd_farm_tenure_' . $key, $lang) : vayuma_display_label($raw, vayuma_fd_tr('fd_farm_not_set', $lang));
}

/**
 * The selected farm's profile card (PURE). $farm is a vayuma_farmer_farms()
 * row; $opts: farms_count (int), taken (hrefs another card on the page
 * already offers — e.g. the setup card's CTA — so they are not repeated).
 */
function vayuma_fd_render_farm(array $farm, array $opts = [], ?string $lang = null): string
{
    $h = 'vayuma_fd_h';
    $id = (int)($farm['id'] ?? 0);
    if ($id < 1) return '';
    $notSet = vayuma_fd_tr('fd_farm_not_set', $lang);
    $name = vayuma_display_label((string)($farm['farm_name'] ?? ''), vayuma_fd_tr('fd_qa_my_farms', $lang));
    $place = trim((string)($opts['place_label'] ?? ''));
    if ($place === '') $place = vayuma_display_label((string)($farm['county_name'] ?? ''), vayuma_display_label((string)($farm['village'] ?? ''), $notSet));
    $manual = ($farm['location_source'] ?? '') === 'manual' && $place !== $notSet;
    $size = $notSet;
    if (isset($farm['farm_size']) && $farm['farm_size'] !== '' && is_numeric($farm['farm_size']) && (float)$farm['farm_size'] > 0) {
        $num = rtrim(rtrim(number_format((float)$farm['farm_size'], 2, '.', ''), '0'), '.');
        $size = trim($num . ' ' . vayuma_display_label((string)($farm['farm_size_unit'] ?? '')));
    }
    $count = max(0, (int)($farm['crop_count'] ?? 0));
    $main = vayuma_display_label((string)($farm['primary_crop'] ?? ''));
    $taken = [];
    foreach ((array)($opts['taken'] ?? []) as $href) $taken[vayuma_fd_href_key((string)$href)] = true;
    $greeting = trim((string)($opts['greeting'] ?? ''));
    $badgeHtml = (string)($opts['badge_html'] ?? '');
    $tenureLabel = vayuma_fd_tenure_label($farm['land_tenure'] ?? null, $lang);

    $html = '<section class="fd-card fd-farm vy-bento-card" id="fd-farm" data-fd-farm="' . $id . '" aria-labelledby="fd-farm-title">'
        . '<header class="fd-row fd-farm__head"><div class="fd-row__text">'
        . ($greeting !== '' ? '<p class="vy-hero-greet">' . $h($greeting) . '</p>' : '')
        . '<div class="vy-hero-title-row"><h2 id="fd-farm-title" class="fd-wrap">' . $h($name) . '</h2>' . $badgeHtml . '</div>'
        . '<p class="fd-card__sub">' . $h(vayuma_fd_tr((int)($opts['farms_count'] ?? 1) > 1 ? 'fd_farm_selected' : 'fd_farm_your', $lang)) . '</p></div>'
        . '<div class="vy-hero-actions">'
        . '<a class="fd-row__action fd-card__more va-btn va-btn--primary va-btn--sm" href="farm.php?id=' . $id . '">' . $h(vayuma_fd_tr('fd_farm_open', $lang)) . vayuma_fd_arrow() . '</a>'
        . (!isset($taken[vayuma_fd_href_key('farm_edit.php?id=' . $id)]) ? '<a class="va-btn va-btn--outline va-btn--sm" href="farm_edit.php?id=' . $id . '">' . $h(vayuma_fd_tr('fd_bento_farm_edit_btn', $lang)) . '</a>' : '')
        . '</div></header>'
        . '<dl class="fd-spec">'
        . '<div class="fd-spec__cell"><dt>' . $h(vayuma_fd_tr('fd_farm_location', $lang)) . '</dt><dd class="fd-wrap">' . $h($place)
        . ($manual ? ' <span class="fd-spec__tag">' . $h(vayuma_fd_tr('fd_farm_manual', $lang)) . '</span>' : '') . '</dd></div>'
        . '<div class="fd-spec__cell"><dt>' . $h(vayuma_fd_tr('fd_farm_size', $lang)) . '</dt><dd class="fd-wrap tnum">' . $h($size) . '</dd></div>'
        . '<div class="fd-spec__cell"><dt>' . $h(vayuma_fd_tr('fd_farm_tenure', $lang)) . '</dt><dd class="fd-wrap">' . $h($tenureLabel) . '</dd></div>'
        . '<div class="fd-spec__cell"><dt>' . $h(vayuma_fd_tr('fd_farm_enterprises', $lang)) . '</dt><dd class="fd-wrap"><span class="tnum">' . $h(vayuma_fd_tr('fd_farm_ent_n', $lang, $count)) . '</span>'
        . ($main !== '' ? '<span class="fd-spec__sub">' . $h(vayuma_fd_tr('fd_farm_main', $lang, mb_substr($main, 0, 60))) . '</span>' : '') . '</dd></div>'
        . '</dl>';
    $html .= (string)($opts['location_html'] ?? '');
    if (!isset($taken[vayuma_fd_href_key('crops_enterprises.php?farm_id=' . $id)])) {
        $html .= '<div class="fd-card__actions"><a class="va-btn va-btn--outline va-btn--sm" href="crops_enterprises.php?farm_id=' . $id . '">' . $h(vayuma_fd_tr('fd_setup_cta_crops', $lang)) . '</a></div>';
    }
    return $html . '</section>';
}

/* ------------------------------------------------- Farm Setup Progress */

/** Livestock and other non-planted enterprises never need a planting date. */
function vayuma_fd_is_planted_crop(array $crop): bool
{
    $category = strtolower(trim((string)($crop['crop_category'] ?? 'crop')));
    if ($category === '' || in_array($category, ['crop', 'crops', 'horticulture', 'cereal', 'cereals', 'vegetable', 'vegetables', 'fruit', 'fruits', 'legume', 'legumes', 'tuber', 'tubers', 'cash_crop', 'perennial'], true)) return true;
    return !preg_match('/livestock|poultry|dairy|cattle|goat|sheep|pig|fish|aqua|bee|api|rabbit/', $category);
}

/** Crops (not livestock) with neither a planting nor an establishment date. */
function vayuma_fd_crops_missing_planting(array $crops): array
{
    $out = [];
    foreach ($crops as $crop) {
        if (!is_array($crop) || !vayuma_fd_is_planted_crop($crop)) continue;
        $planted = trim((string)($crop['planting_date'] ?? ''));
        $established = trim((string)($crop['establishment_date'] ?? ''));
        $valid = static fn(string $d): bool => $d !== '' && $d >= '1900-01-01';
        if (!$valid($planted) && !$valid($established)) $out[] = $crop;
    }
    return $out;
}

/** The crop a "Sell produce" link should prefill (primary first). */
function vayuma_fd_sell_crop_id(array $crops): int
{
    foreach ($crops as $crop) if ((int)($crop['is_primary'] ?? 0) === 1 && (int)($crop['id'] ?? 0) > 0) return (int)$crop['id'];
    foreach ($crops as $crop) if ((int)($crop['id'] ?? 0) > 0) return (int)$crop['id'];
    return 0;
}

/**
 * Farm Setup Progress (PURE). $in:
 *   location (bool|null — null = unknown, step omitted),
 *   crops (array of farm_crops rows for the selected farm),
 *   farm_id (int).
 * The pipeline's four prerequisites — farm location, main enterprise,
 * planting date, season target — scoped to the main enterprise. At 4/4 the
 * card closes completely. Returns ['steps', 'done', 'total', 'open',
 * 'active', 'primary', 'secondary', 'missing_planting' (crop rows)]. A step
 * whose state is unknown is left out, so the card never claims progress it
 * cannot verify.
 */
function vayuma_fd_setup_state(array $in, ?string $lang = null): array
{
    $farmId = max(0, (int)($in['farm_id'] ?? 0));
    $crops = array_values(array_filter((array)($in['crops'] ?? []), 'is_array'));
    $missing = vayuma_fd_crops_missing_planting($crops);
    $main = null;
    foreach ($crops as $crow) {
        if (!empty($crow['is_primary'])) { $main = $crow; break; }
    }
    if ($main === null && $crops) $main = $crops[0];
    $cropsHref = 'crops_enterprises.php' . ($farmId > 0 ? '?farm_id=' . $farmId : '');

    $steps = [];
    $push = static function (string $key, $done, string $label, string $href, string $cta) use (&$steps): void {
        if ($done === null) return;
        $steps[] = ['key' => $key, 'done' => (bool)$done, 'label' => $label, 'href' => $href, 'cta' => $cta];
    };
    if ($farmId > 0) {
        $push('location', $in['location'] ?? null, vayuma_fd_tr('fd_setup_step_location', $lang), 'farm_edit.php?id=' . $farmId . '#location', vayuma_fd_tr('fd_setup_cta_location', $lang));
        $push('crop', $main !== null, vayuma_fd_tr('fd_setup_step_crop', $lang), $cropsHref . ($farmId > 0 ? '&add=1' : ''), vayuma_fd_tr('fd_setup_cta_crops', $lang));
        // Planting/herd date step always renders (4-step flagship banner),
        // even before the first enterprise exists.
        if ($main !== null) {
            $mainName = mb_substr((string)($main['crop_name'] ?? ''), 0, 60);
            $mainLivestock = (string)($main['crop_category'] ?? 'crop') === 'livestock';
            $hasDate = !empty($main['planting_date']) || !empty($main['establishment_date']);
            if ($hasDate || $mainLivestock) $plantLabel = vayuma_fd_tr('fd_setup_step_planting_done', $lang);
            else $plantLabel = vayuma_fd_tr('fd_setup_step_planting_1', $lang, $mainName);
            $push('planting', $hasDate || $mainLivestock, $plantLabel, $cropsHref, vayuma_fd_tr('fd_setup_cta_crops', $lang));
        } else {
            $push('planting', false, vayuma_fd_tr('fd_setup_step_planting', $lang), $cropsHref, vayuma_fd_tr('fd_setup_cta_crops', $lang));
        }
        // Step 4 (flagship priority order): M-Pesa payout details on file.
        // $in['payout'] = true when the account phone (M-Pesa number) is set.
        $push('payout', $in['payout'] ?? null, vayuma_fd_tr('fd_setup_step_payout', $lang), 'profile.php', vayuma_fd_tr('fd_setup_cta_payout', $lang));
    } else {
        // No farm yet: the strip still renders at 0/4 (master spec 5.6) and
        // every step funnels into farm registration first.
        $setupHref = 'farm_setup.php?step=identity&intent=new';
        $push('location', false, vayuma_fd_tr('fd_setup_step_location', $lang), $setupHref, vayuma_fd_tr('fd_setup_cta_location', $lang));
        $push('crop', false, vayuma_fd_tr('fd_setup_step_crop', $lang), $setupHref, vayuma_fd_tr('fd_setup_cta_crops', $lang));
        $push('planting', false, vayuma_fd_tr('fd_setup_step_planting', $lang), $setupHref, vayuma_fd_tr('fd_setup_cta_crops', $lang));
        $push('payout', $in['payout'] ?? false, vayuma_fd_tr('fd_setup_step_payout', $lang), 'profile.php', vayuma_fd_tr('fd_setup_cta_payout', $lang));
    }

    $done = count(array_filter($steps, static fn($s) => $s['done']));
    $active = null;
    foreach ($steps as $s) { if (!$s['done']) { $active = $s; break; } }

    $primary = null;
    $secondary = null;
    if ($active) {
        $primary = in_array($active['key'], ['crop', 'planting', 'target'], true)
            ? ['href' => $active['href'], 'label' => vayuma_fd_tr('fd_setup_cta_crops', $lang)]
            : ['href' => $active['href'], 'label' => $active['cta']];
        if ($active['key'] === 'location' && $farmId > 0) {
            $secondary = ['href' => $cropsHref, 'label' => vayuma_fd_tr('fd_setup_cta_crops', $lang)];
        }
    }
    return [
        'steps' => $steps, 'done' => $done, 'total' => count($steps), 'open' => $active !== null,
        'active' => $active, 'primary' => $primary, 'secondary' => $secondary, 'missing_planting' => $missing,
        'farm_id' => $farmId,
    ];
}

/** Next-step keys the open setup card already covers (never shown twice). */
function vayuma_fd_setup_skip_keys(array $state): array
{
    if (empty($state['open'])) return [];
    $keys = [];
    foreach ($state['steps'] as $s) if (!$s['done']) $keys[] = $s['key'];
    return $keys;
}

function vayuma_fd_render_setup(array $state, ?string $lang = null): string
{
    if (empty($state['open']) || empty($state['steps'])) return '';
    $h = 'vayuma_fd_h';
    $pct = $state['total'] > 0 ? (int)round($state['done'] / $state['total'] * 100) : 0;
    // Segmented bar (one segment per step) + the single highest-impact
    // next action. The banner is removed from the DOM entirely at 100%
    // (the dashboard gates rendering on $fdSetupShown).
    $segs = '';
    foreach ($state['steps'] as $s) {
        $segs .= '<span class="fd-setup__seg' . ($s['done'] ? ' is-done' : '') . '"></span>';
    }
    // Slim one-row strip (master spec: never distract from the field
    // work below). Dismissible via fd-setup-strip.js; the dismissal is
    // keyed to done/total, so real progress brings the strip back.
    $html = '<section class="fd-card fd-setup fd-setup--strip vy-bento-card" id="fd-setup" data-fd-setup data-done="' . (int)$state['done'] . '" data-total="' . (int)$state['total'] . '" aria-labelledby="fd-setup-title">'
        . '<div class="fd-setup__main"><h2 id="fd-setup-title" class="fd-setup__title">' . $h(vayuma_fd_tr('fd_setup_title', $lang)) . '</h2>'
        . '<p class="fd-setup__next fd-wrap"><span class="fd-setup__count tnum">' . (int)$state['done'] . '/' . (int)$state['total'] . ' · ' . $pct . '%</span>'
        . ' — ' . $h(vayuma_fd_tr('fd_setup_strip_next', $lang, (string)$state['active']['label'])) . '</p></div>'
        . '<div class="fd-setup__segs" role="progressbar" aria-valuemin="0" aria-valuemax="' . (int)$state['total'] . '" aria-valuenow="' . (int)$state['done'] . '" aria-valuetext="' . $h(vayuma_fd_tr('fd_setup_count', $lang, (int)$state['done'], (int)$state['total']) . ' · ' . vayuma_fd_tr('fd_setup_pct_label', $lang, $pct)) . '">' . $segs . '</div>'
        . '<div class="fd-setup__actions">';
    if ($state['primary']) $html .= '<a class="va-btn va-btn--primary va-btn--sm" data-fd-primary href="' . $h($state['primary']['href']) . '">' . $h($state['primary']['label']) . vayuma_fd_arrow() . '</a>';
    $html .= '<button type="button" class="fd-setup__dismiss" data-fd-setup-dismiss aria-label="' . $h(vayuma_fd_tr('fd_setup_dismiss', $lang)) . '" title="' . $h(vayuma_fd_tr('fd_setup_dismiss', $lang)) . '">&times;</button>';
    return $html . '</div></section>';
}

/* ------------------------------------------------- Today & Next 7 Days */

/**
 * Timeline model (PURE). $in:
 *   activities  calendar rows (id, title, scheduled_date, effective_status,
 *               activity_category, priority, farm_name),
 *   today       'Y-m-d' (Africa/Nairobi),
 *   exclude_ids activity ids the daily checklist already lists,
 *   missing_planting crop rows without a planting date (one prompt total),
 *   planting_prompt  bool — false when the setup card already asks for it,
 *   farm_id     int.
 * Returns ['overdue' => rows, 'days' => [date => rows], 'planting' => ?array,
 * 'count' => int].
 */
function vayuma_fd_timeline(array $in, ?string $lang = null): array
{
    $today = (string)($in['today'] ?? date('Y-m-d'));
    $last = date('Y-m-d', strtotime($today . ' +' . VAYUMA_FD_TIMELINE_DAYS . ' days'));
    $exclude = array_map('intval', (array)($in['exclude_ids'] ?? []));
    $farmId = max(0, (int)($in['farm_id'] ?? 0));
    $overdue = [];
    $days = [];
    $seen = [];
    foreach ((array)($in['activities'] ?? []) as $row) {
        if (!is_array($row)) continue;
        $id = (int)($row['id'] ?? 0);
        if ($id > 0 && (in_array($id, $exclude, true) || isset($seen[$id]))) continue;
        $date = vayuma_fd_valid_date($row['scheduled_date'] ?? null); // '0000-00-00' / NULL never schedule
        if ($date === null) continue;
        $status = (string)($row['effective_status'] ?? $row['status'] ?? 'scheduled');
        if (in_array($status, ['completed', 'skipped', 'cancelled'], true)) continue;
        if ($id > 0) $seen[$id] = true;
        if ($date < $today || $status === 'overdue') { $overdue[] = $row; continue; }
        if ($date > $last) continue;
        $days[$date][] = $row;
    }
    ksort($days);
    usort($overdue, static fn($a, $b) => strcmp((string)$a['scheduled_date'], (string)$b['scheduled_date']));

    $planting = null;
    $missing = array_values((array)($in['missing_planting'] ?? []));
    if ($missing && !empty($in['planting_prompt'])) {
        $planting = [
            'count' => count($missing),
            'text' => count($missing) === 1
                ? vayuma_fd_tr('fd_tl_planting_1', $lang, mb_substr((string)($missing[0]['crop_name'] ?? ''), 0, 60))
                : vayuma_fd_tr('fd_tl_planting_n', $lang, count($missing)),
            'href' => 'crops_enterprises.php' . ($farmId > 0 ? '?farm_id=' . $farmId : ''),
        ];
    }
    $count = count($overdue);
    foreach ($days as $rows) $count += count($rows);
    return ['today' => $today, 'overdue' => $overdue, 'days' => $days, 'planting' => $planting, 'count' => $count, 'farm_id' => $farmId];
}

function vayuma_fd_status_chip(string $status, ?string $lang = null): string
{
    $known = ['overdue', 'due_today', 'due_soon', 'scheduled', 'rescheduled'];
    $key = in_array($status, $known, true) ? $status : 'scheduled';
    $class = $key === 'overdue' ? 'fc-chip--overdue' : ($key === 'due_today' ? 'fc-status--scheduled' : 'fc-status--upcoming');
    return '<span class="fc-chip ' . $class . '">' . vayuma_fd_h(vayuma_fd_tr('fd_tl_status_' . $key, $lang)) . '</span>';
}

function vayuma_fd_timeline_row(array $row, ?string $lang = null, ?callable $categoryLabel = null): string
{
    $h = 'vayuma_fd_h';
    $date = substr((string)$row['scheduled_date'], 0, 10);
    $status = (string)($row['effective_status'] ?? 'scheduled');
    $meta = [];
    $category = (string)($row['activity_category'] ?? '');
    if ($category !== '') $meta[] = $categoryLabel ? (string)$categoryLabel($category) : ucfirst(str_replace('_', ' ', $category));
    if (!empty($row['farm_name'])) $meta[] = vayuma_display_label((string)$row['farm_name']);
    if ((int)($row['priority'] ?? 0) === 1) $meta[] = vayuma_fd_tr('fd_tl_high', $lang);
    $meta = array_values(array_filter($meta, static fn($m) => $m !== ''));
    return '<li><a class="va-agenda--row fd-tl__row' . ($status === 'overdue' ? ' is-overdue' : '') . '" href="calendar.php?view=day&amp;date=' . $h($date) . '">'
        . '<span class="va-agenda--body"><strong>' . $h(mb_substr((string)($row['title'] ?? ''), 0, 140)) . '</strong>'
        . ($meta ? '<span class="va-text-xs va-text-muted">' . $h(implode(' · ', $meta)) . '</span>' : '') . '</span>'
        . vayuma_fd_status_chip($status, $lang) . '</a></li>';
}

/**
 * The merged timeline. $planHtml is the interactive daily checklist (may be
 * ''); when it is missing, today's calendar rows are listed instead.
 *
 * $options['bare'] renders the schedule body only (no <section> header), for
 * embedding inside the Today hub's schedule card; $options['farm_id'] drives
 * the bare empty-state CTA. Default rendering is unchanged.
 */
function vayuma_fd_render_timeline(array $tl, string $planHtml = '', ?string $lang = null, ?callable $categoryLabel = null, array $options = []): string
{
    if (!empty($options['bare'])) {
        return vayuma_fd_render_schedule_body($tl, $planHtml, $lang, $categoryLabel, (int)($options['farm_id'] ?? 0));
    }
    $h = 'vayuma_fd_h';
    $today = (string)$tl['today'];
    $html = '<section class="fd-card fd-tl" id="fd-timeline" data-fd-timeline aria-labelledby="fd-tl-title">'
        . '<header class="fd-card__head"><div><h2 id="fd-tl-title">' . $h(vayuma_fd_tr('fd_tl_title', $lang)) . '</h2>'
        . '<p class="fd-card__sub">' . $h(vayuma_fd_tr('fd_tl_sub', $lang)) . '</p></div>'
        . '<a class="fd-card__more" href="calendar.php">' . $h(vayuma_fd_tr('fd_tl_open_calendar', $lang)) . vayuma_fd_arrow() . '</a></header>';

    if ($tl['planting']) {
        $html .= '<p class="fd-tl__prompt" data-fd-planting><span>' . $h($tl['planting']['text']) . '</span>'
            . '<a href="' . $h($tl['planting']['href']) . '">' . $h(vayuma_fd_tr('fd_tl_planting_cta', $lang)) . vayuma_fd_arrow() . '</a></p>';
    }

    if ($tl['overdue']) {
        $html .= '<div class="fd-tl__day is-overdue"><h3 class="fd-tl__date">' . $h(vayuma_fd_tr('fd_tl_overdue', $lang)) . ' <span class="tnum">' . count($tl['overdue']) . '</span></h3><ul class="va-agenda fd-tl__list">';
        foreach (array_slice($tl['overdue'], 0, VAYUMA_FD_ROWS_PER_DAY) as $row) $html .= vayuma_fd_timeline_row($row, $lang, $categoryLabel);
        if (count($tl['overdue']) > VAYUMA_FD_ROWS_PER_DAY) {
            $html .= '<li class="fd-tl__more"><a href="calendar.php?filter=overdue#fc-overdue-h">' . $h(vayuma_fd_tr('fd_tl_more', $lang, count($tl['overdue']) - VAYUMA_FD_ROWS_PER_DAY)) . '</a></li>';
        }
        $html .= '</ul></div>';
    }

    // Today: the checklist (calendar + weather + crop stages) or today's rows.
    $todayRows = $tl['days'][$today] ?? [];
    if ($planHtml !== '') {
        $html .= '<div class="fd-tl__day is-today" data-fd-today>' . $planHtml;
        if ($todayRows) {
            $html .= '<ul class="va-agenda fd-tl__list">';
            foreach ($todayRows as $row) $html .= vayuma_fd_timeline_row($row, $lang, $categoryLabel);
            $html .= '</ul>';
        }
        $html .= '</div>';
    } else {
        $html .= '<div class="fd-tl__day is-today" data-fd-today><h3 class="fd-tl__date">' . $h(vayuma_fd_tr('fd_tl_today', $lang)) . '</h3>';
        if ($todayRows) {
            $html .= '<ul class="va-agenda fd-tl__list">';
            foreach ($todayRows as $row) $html .= vayuma_fd_timeline_row($row, $lang, $categoryLabel);
            $html .= '</ul>';
        } else {
            $html .= '<p class="fd-tl__none">' . $h(vayuma_fd_tr('fd_tl_today_none', $lang)) . '</p>';
        }
        $html .= '</div>';
    }

    $later = array_filter($tl['days'], static fn($k) => $k > $today, ARRAY_FILTER_USE_KEY);
    foreach ($later as $date => $rows) {
        $html .= '<div class="fd-tl__day" data-fd-day="' . $h($date) . '"><h3 class="fd-tl__date">' . $h(vayuma_fd_date_label((string)$date, $today, $lang)) . '</h3><ul class="va-agenda fd-tl__list">';
        foreach (array_slice($rows, 0, VAYUMA_FD_ROWS_PER_DAY) as $row) $html .= vayuma_fd_timeline_row($row, $lang, $categoryLabel);
        if (count($rows) > VAYUMA_FD_ROWS_PER_DAY) {
            $html .= '<li class="fd-tl__more"><a href="calendar.php?view=day&amp;date=' . $h($date) . '">' . $h(vayuma_fd_tr('fd_tl_more', $lang, count($rows) - VAYUMA_FD_ROWS_PER_DAY)) . '</a></li>';
        }
        $html .= '</ul></div>';
    }
    if (!$later) {
        $html .= '<p class="fd-tl__empty" data-fd-empty>' . $h(vayuma_fd_tr('fd_tl_empty', $lang))
            . ' <a href="calendar.php?focus=plan#fc-enterprises-h">' . $h(vayuma_fd_tr('fd_tl_plan', $lang)) . vayuma_fd_arrow() . '</a></p>';
    }
    return $html . '</section>';
}

/* ------------------------------------------------------- Marketplace */

/**
 * 'unavailable' (both counts unknown), 'zero' (no listings and no buyer
 * requests) or 'active'.
 */
function vayuma_fd_market_mode(array $summary): string
{
    $listings = $summary['listings'] ?? null;
    $requests = $summary['requests'] ?? null;
    if ($listings === null && $requests === null) return 'unavailable';
    if ((int)$listings === 0 && (int)$requests === 0) return 'zero';
    return 'active';
}

/** Categories with at least one listing (zero-count cards are never shown). */
function vayuma_fd_listed_categories(array $categoryStats): array
{
    return array_values(array_filter($categoryStats, static fn($c) => is_array($c) && (int)($c['listing_count'] ?? 0) > 0));
}

function vayuma_fd_render_market_empty(string $mode, ?string $lang = null): string
{
    $h = 'vayuma_fd_h';
    $title = $mode === 'unavailable' ? vayuma_fd_tr('fd_mk_title', $lang) : vayuma_fd_tr('fd_mk_empty_title', $lang);
    $body = $mode === 'unavailable' ? vayuma_fd_tr('fd_mk_unavailable', $lang) : vayuma_fd_tr('fd_mk_empty_body', $lang);
    return '<section class="fd-card fd-market fd-market--empty" id="fd-market" data-fd-market="' . $h($mode) . '" aria-labelledby="fd-market-title">'
        . '<div class="fd-market__icon" aria-hidden="true">' . vayuma_fd_sprite('marketplace') . '</div>'
        . '<div class="fd-market__body"><h2 id="fd-market-title">' . $h($title) . '</h2><p>' . $h($body) . '</p>'
        . '<div class="fd-card__actions"><a class="va-btn va-btn--primary va-btn--sm" href="add_produce.php">' . $h(vayuma_fd_tr('fd_mk_sell', $lang)) . '</a>'
        . '<a class="va-btn va-btn--outline va-btn--sm" href="market_connect.php">' . $h(vayuma_fd_tr('fd_mk_browse', $lang)) . '</a></div></div></section>';
}

function vayuma_fd_render_categories(array $categoryStats, ?string $lang = null): string
{
    $listed = vayuma_fd_listed_categories($categoryStats);
    if (!$listed) return '';
    $h = 'vayuma_fd_h';
    $html = '<div class="fd-cats"><h3 class="fd-cats__title">' . $h(vayuma_fd_tr('fd_mk_by_category', $lang)) . '</h3><ul class="fd-cats__list">';
    foreach ($listed as $cat) {
        $color = preg_match('/^#[0-9a-fA-F]{3,8}$/', (string)($cat['color_hex'] ?? '')) ? (string)$cat['color_hex'] : '#10B981';
        $html .= '<li><a href="market_connect.php?category_id=' . (int)$cat['id'] . '"><span class="fd-cats__dot" style="background:' . $h($color) . '" aria-hidden="true"></span>'
            . '<span>' . $h(vayuma_display_label((string)($cat['name'] ?? ''))) . '</span><span class="fd-cats__n tnum">' . $h(vayuma_fd_tr('fd_mk_category_n', $lang, (int)$cat['listing_count'])) . '</span></a></li>';
    }
    return $html . '</ul></div>';
}

/* ----------------------------------------- VAYUMA TRIX AI Support state */

/**
 * Availability card. $enabled is checked at render time by the caller
 * (vayuma_dp_ai_available(): the external AI service is configured and on).
 */
function vayuma_fd_render_ai(bool $enabled, ?string $lang = null): string
{
    $h = 'vayuma_fd_h';
    $html = '<section class="fd-card fd-ai farmer-services-note' . ($enabled ? ' is-on' : ' is-off') . '" id="fd-ai" data-fd-ai="' . ($enabled ? 'on' : 'off') . '" aria-labelledby="fd-ai-title">'
        . '<h2 id="fd-ai-title">' . $h(vayuma_fd_tr('fd_ai_title', $lang)) . '</h2>';
    if ($enabled) {
        $html .= '<p>' . $h(vayuma_fd_tr('fd_ai_on', $lang)) . '</p>'
            . '<a class="va-btn va-btn--primary va-btn--sm" data-fd-ai-launch href="feature_access.php?feature=ai">' . $h(vayuma_fd_tr('fd_ai_launch', $lang)) . vayuma_fd_arrow() . '</a>';
    } else {
        $html .= '<p class="fd-ai__off" role="status">' . $h(vayuma_fd_tr('fd_ai_off', $lang)) . '</p>'
            . '<a class="fd-card__more" href="help_support.php">' . $h(vayuma_fd_tr('fd_ai_help', $lang)) . vayuma_fd_arrow() . '</a>';
    }
    return $html . '<p class="fd-ai__note">' . $h(vayuma_fd_tr('fd_ai_channels', $lang)) . '</p></section>';
}

/* ------------------------------------------------------- Quick actions */

/** Compare links without HTML escaping or a trailing slash. */
function vayuma_fd_href_key(string $href): string
{
    return rtrim(html_entity_decode(trim($href), ENT_QUOTES, 'UTF-8'), '/');
}

/**
 * At most VAYUMA_FD_MAX_QUICK actions ([icon, label, href]) in priority order,
 * dropping any link that the hero, header or a card already shows ($taken).
 */
function vayuma_fd_quick_actions(array $candidates, array $taken, int $max = VAYUMA_FD_MAX_QUICK): array
{
    $max = max(0, min(VAYUMA_FD_MAX_QUICK, $max));
    $used = [];
    foreach ($taken as $href) $used[vayuma_fd_href_key((string)$href)] = true;
    $out = [];
    foreach ($candidates as $action) {
        if (!is_array($action) || count($action) < 3) continue;
        $key = vayuma_fd_href_key((string)$action[2]);
        if ($key === '' || isset($used[$key])) continue;
        $used[$key] = true;
        $out[] = [(string)$action[0], (string)$action[1], (string)$action[2]];
        if (count($out) >= $max) break;
    }
    return $out;
}

/** The farmer dashboard's candidate list (labels in en / sw). */
function vayuma_fd_quick_candidates(int $farmId, ?string $lang = null): array
{
    $list = [];
    if ($farmId > 0) $list[] = ['calendar-days', vayuma_fd_tr('fd_qa_record', $lang), 'calendar.php#fc-add-h'];
    if ($farmId > 0) $list[] = ['soil', vayuma_fd_tr('fd_qa_update_farm', $lang), 'farm_edit.php?id=' . $farmId];
    $list[] = ['orders', vayuma_fd_tr('fd_qa_orders', $lang), 'seller_orders.php'];
    $list[] = ['tag', vayuma_fd_tr('fd_qa_listings', $lang), 'my_produce.php'];
    $list[] = ['agricultural-services', vayuma_fd_tr('fd_qa_services', $lang), 'services.php'];
    $list[] = ['help', vayuma_fd_tr('fd_qa_help', $lang), 'help_support.php'];
    $list[] = ['target', vayuma_fd_tr('fd_qa_insights', $lang), 'intelligence.php'];
    $list[] = ['ai', vayuma_fd_tr('fd_qa_ai_prefs', $lang), 'ai_preferences.php'];
    $list[] = ['bell', vayuma_fd_tr('fd_qa_notifications', $lang), 'notifications.php'];
    $list[] = ['subscription', vayuma_fd_tr('fd_qa_subscription', $lang), 'subscription.php'];
    $list[] = ['crops', vayuma_fd_tr('fd_qa_add_farm', $lang), 'farm_setup.php?step=identity&intent=new'];
    $list[] = ['dashboard', vayuma_fd_tr('fd_qa_my_farms', $lang), 'my_farms.php'];
    $list[] = ['maize', vayuma_fd_tr('fd_qa_crops', $lang), 'crops_enterprises.php' . ($farmId > 0 ? '?farm_id=' . $farmId : '')];
    return $list;
}

function vayuma_fd_render_quick(array $actions, ?string $lang = null): string
{
    if (!$actions) return '';
    $h = 'vayuma_fd_h';
    $html = '<section class="fw-section fd-quick" id="fd-quick" data-fd-quick="' . count($actions) . '"><div class="fw-section--head"><div><h2>' . $h(vayuma_fd_tr('fd_qa_title', $lang)) . '</h2></div></div><div class="fw-quick">';
    foreach ($actions as [$icon, $label, $href]) {
        $html .= '<a href="' . $h($href) . '">' . vayuma_fd_sprite($icon) . ' ' . $h($label) . '</a>';
    }
    return $html . '</div></section>';
}

/* ------------------------------------------- Bento Grid Pure Renderers */

/**
 * Compact schedule tasks body for the 6-col "Today's Schedule & Tasks" card
 * (pairs directly underneath the 7-day horizontal strip in today_hub).
 */
function vayuma_fd_render_schedule_body(array $tl, string $planHtml = '', ?string $lang = null, ?callable $categoryLabel = null, int $farmId = 0): string
{
    $h = 'vayuma_fd_h';
    $today = (string)$tl['today'];
    $html = '<div class="fd-sched" id="fd-timeline" data-fd-timeline>';

    if ($tl['planting']) {
        $html .= '<p class="fd-tl__prompt" data-fd-planting><span>' . $h($tl['planting']['text']) . '</span>'
            . '<a href="' . $h($tl['planting']['href']) . '">' . $h(vayuma_fd_tr('fd_tl_planting_cta', $lang)) . vayuma_fd_arrow() . '</a></p>';
    }

    if ($tl['overdue']) {
        $html .= '<div class="fd-tl__day is-overdue"><h3 class="fd-tl__date">' . $h(vayuma_fd_tr('fd_tl_overdue', $lang)) . ' <span class="tnum">' . count($tl['overdue']) . '</span></h3><ul class="va-agenda fd-tl__list">';
        foreach (array_slice($tl['overdue'], 0, VAYUMA_FD_ROWS_PER_DAY) as $row) $html .= vayuma_fd_timeline_row($row, $lang, $categoryLabel);
        if (count($tl['overdue']) > VAYUMA_FD_ROWS_PER_DAY) {
            $html .= '<li class="fd-tl__more"><a href="calendar.php?filter=overdue#fc-overdue-h">' . $h(vayuma_fd_tr('fd_tl_more', $lang, count($tl['overdue']) - VAYUMA_FD_ROWS_PER_DAY)) . '</a></li>';
        }
        $html .= '</ul></div>';
    }

    $todayRows = $tl['days'][$today] ?? [];
    if ($planHtml !== '') {
        $html .= '<div class="fd-tl__day is-today" data-fd-today>' . $planHtml;
        if ($todayRows) {
            $html .= '<ul class="va-agenda fd-tl__list">';
            foreach ($todayRows as $row) $html .= vayuma_fd_timeline_row($row, $lang, $categoryLabel);
            $html .= '</ul>';
        }
        $html .= '</div>';
    } else {
        $html .= '<div class="fd-tl__day is-today" data-fd-today>';
        if ($todayRows) {
            $html .= '<ul class="va-agenda fd-tl__list">';
            foreach ($todayRows as $row) $html .= vayuma_fd_timeline_row($row, $lang, $categoryLabel);
            $html .= '</ul>';
        } else {
            $ctaHref = $farmId > 0 ? 'crops_enterprises.php?farm_id=' . $farmId : 'calendar.php?focus=plan#fc-enterprises-h';
            $html .= '<div class="fd-sched__empty" data-fd-empty><p>' . $h(vayuma_fd_tr('fd_tl_today_none', $lang)) . '</p>'
                . '<a class="fd-sched__plan-link" href="' . $h($ctaHref) . '">' . $h(vayuma_fd_tr('fd_tl_plan', $lang)) . ' →</a></div>';
        }
        $html .= '</div>';
    }

    $later = array_filter($tl['days'], static fn($k) => $k > $today, ARRAY_FILTER_USE_KEY);
    if ($later) {
        // Upcoming 48h+ sits collapsed under one toggle (master spec
        // Tier 2): overdue and today stay open, the week ahead is one tap.
        $upcomingCount = 0;
        foreach ($later as $rows) $upcomingCount += count($rows);
        $html .= '<details class="fd-tl__upcoming" data-fd-upcoming><summary class="fd-tl__upcoming-sum">'
            . $h(vayuma_fd_tr('fd_tl_upcoming', $lang)) . ' <span class="tnum">(' . (int)$upcomingCount . ')</span></summary>';
        foreach ($later as $date => $rows) {
            $html .= '<div class="fd-tl__day" data-fd-day="' . $h($date) . '"><h3 class="fd-tl__date">' . $h(vayuma_fd_date_label((string)$date, $today, $lang)) . '</h3><ul class="va-agenda fd-tl__list">';
            foreach (array_slice($rows, 0, VAYUMA_FD_ROWS_PER_DAY) as $row) $html .= vayuma_fd_timeline_row($row, $lang, $categoryLabel);
            if (count($rows) > VAYUMA_FD_ROWS_PER_DAY) {
                $html .= '<li class="fd-tl__more"><a href="calendar.php?view=day&amp;date=' . $h($date) . '">' . $h(vayuma_fd_tr('fd_tl_more', $lang, count($rows) - VAYUMA_FD_ROWS_PER_DAY)) . '</a></li>';
            }
            $html .= '</ul></div>';
        }
        $html .= '</details>';
    }

    return $html . '</div>';
}

/**
 * Active Crops & Enterprises Bento card (Row 3 Left, 7 cols).
 * Pure function — receives pre-fetched $crops array and optional stage map.
 */
function vayuma_fd_render_enterprises_bento(int $farmId, array $crops, array $stageMap = [], ?string $lang = null, array $seasonMap = [], string $extraHtml = '', ?string $today = null, array $livestockMetrics = []): string
{
    $h = 'vayuma_fd_h';
    $manageHref = 'crops_enterprises.php' . ($farmId > 0 ? '?farm_id=' . $farmId : '');
    $html = '<section class="vy-bento-card vy-bento-col-7" id="dash-enterprises" aria-labelledby="fd-ent-title">'
        . '<header class="vy-card-header"><div><h2 class="vy-card-title" id="fd-ent-title">' . $h(vayuma_fd_tr('fd_bento_crops_title', $lang)) . '</h2>'
        . '<p class="vy-card-sub">' . $h(vayuma_fd_tr('fd_bento_crops_sub', $lang)) . '</p></div>'
        . '<div class="vy-card-actions"><a class="va-btn va-btn--outline va-btn--sm" href="' . $h($manageHref) . '">+ ' . $h(vayuma_fd_tr('fd_bento_add_crop', $lang)) . '</a>'
        . '<a class="va-btn va-btn--outline va-btn--sm" href="crop_health.php#ch-scout">' . $h(vayuma_fd_tr('fd_bento_log_scouting', $lang)) . '</a></div></header>';

    if (!$crops) {
        $html .= '<div class="vy-empty-inline"><p>' . $h(vayuma_fd_tr('fd_setup_step_crop', $lang)) . '</p>'
            . '<a class="va-btn va-btn--primary va-btn--sm" href="' . $h($manageHref) . '">' . $h(vayuma_fd_tr('fd_setup_cta_crops', $lang)) . '</a></div>';
        return $html . '</section>';
    }

    $html .= '<div class="vy-ent-grid">';
    foreach ($crops as $crop) {
        $cid = (int)($crop['id'] ?? 0);
        $name = (string)($crop['crop_name'] ?? '');
        $cat = ucfirst((string)($crop['crop_category'] ?? 'crop'));
        $isMain = !empty($crop['is_primary']);
        $plantDate = !empty($crop['planting_date']) ? (string)$crop['planting_date'] : '';
        $stage = $stageMap[$cid] ?? null;
        $scoutHref = 'crop_health.php' . ($cid > 0 ? '?crop=' . $cid : '') . '#ch-scout';
        /* No harvest table exists, so the harvest line stays an honest pointer
           to the crop manager (livestock never shows it). */
        $isLivestock = strtolower((string)($crop['crop_category'] ?? 'crop')) === 'livestock';
        $harvestLine = (!$isLivestock && $plantDate !== '')
            ? '<p class="vy-ent-card__harvest"><a class="vy-ent-card__link" href="' . $h($manageHref) . '">' . $h(vayuma_fd_tr('fd_bento_harvest_unset', $lang)) . ' →</a></p>'
            : '';
        /* Lifecycle stage bar (land prep -> post-harvest) with manual
           advance + countdowns; livestock gets herd prompts instead. */
        $lcHtml = '';
        $hasLc = false;
        if (function_exists('vayuma_fh_is_livestock') && vayuma_fh_is_livestock($crop)) {
            $lcHtml = function_exists('vayuma_fh_render_herd_line') ? vayuma_fh_render_herd_line($crop, $farmId, $lang, $livestockMetrics ?: null) : '';
            $hasLc = $lcHtml !== '';
        } elseif (function_exists('vayuma_fh_lifecycle') && function_exists('vayuma_fh_render_lifecycle')) {
            $fdCsrf = isset($_SESSION['vayuma_csrf_token']) && is_string($_SESSION['vayuma_csrf_token']) ? $_SESSION['vayuma_csrf_token'] : '';
            $lcHtml = vayuma_fh_render_lifecycle(vayuma_fh_lifecycle($crop, $today ?? date('Y-m-d')), $cid, $farmId, $fdCsrf, $lang);
            $hasLc = $lcHtml !== '';
        }
        /* Season progress: 3-segment stage bar (Planted -> Growing ->
           Harvest) plus harvested-vs-target from the farmer's own records. */
        $season = $seasonMap[$cid] ?? [];
        $agroKey = (string)($season['key'] ?? '');
        $agroDay = isset($season['day']) ? (int)$season['day'] : null;
        $agroLabel = (string)($season['label'] ?? '');
        $segFill = in_array($agroKey, ['maturity', 'harvest'], true) ? 3 : (in_array($agroKey, ['vegetative', 'flowering', 'fruiting', 'established'], true) ? 2 : ($agroKey === 'establishment' ? 1 : 0));
        $seasonHtml = '<div class="vy-ent-card__season">';
        if ($segFill > 0 && !$isLivestock && !$hasLc) {
            $segName = $segFill >= 3 ? vayuma_fd_tr('fd_ent_stage_3', $lang) : ($segFill === 2 ? vayuma_fd_tr('fd_ent_stage_2', $lang) : vayuma_fd_tr('fd_ent_stage_1', $lang));
            $segs = '';
            for ($fdSeg = 1; $fdSeg <= 3; $fdSeg++) $segs .= '<span class="' . ($fdSeg <= $segFill ? 'is-on' : '') . '"></span>';
            $seasonHtml .= '<div class="vy-ent-card__stage"><span>' . $h($agroLabel !== '' ? $agroLabel : $segName) . '</span>'
                . ($agroDay !== null && $agroDay > 0 ? '<span class="tnum">' . $h(vayuma_fd_tr('fd_verdict_day', $lang, $agroDay)) . '</span>' : '') . '</div>'
                . '<div class="vy-ent-card__stages" role="img" aria-label="' . $h($segName) . '">' . $segs . '</div>';
        }
        $targetQty = isset($crop['target_yield']) && (float)$crop['target_yield'] > 0 ? (float)$crop['target_yield'] : null;
        $targetUnit = trim((string)($crop['target_yield_unit'] ?? ''));
        if ($targetQty !== null && $targetUnit !== '') {
            $harvQty = (float)(($season['harvested'] ?? [])[$targetUnit] ?? 0);
            $fmtQty = static fn($v): string => rtrim(rtrim((string)(float)$v, '0'), '.');
            $seasonHtml .= '<p class="vy-ent-card__target tnum">' . $h($fmtQty($harvQty) . ' / ' . $fmtQty($targetQty) . ' ' . $targetUnit) . '</p>';
        } else {
            $seasonHtml .= '<p class="vy-ent-card__target"><a class="vy-ent-card__link" href="' . $h($manageHref) . '">' . $h(vayuma_fd_tr('fd_ent_target_set', $lang)) . ' →</a></p>';
        }
        $seasonHtml .= '</div>';

        $html .= '<article class="vy-ent-card' . ($isMain ? ' is-primary' : '') . '">'
            . '<div class="vy-ent-card__top">'
            . '<div class="vy-ent-card__title-wrap">'
            . '<span class="vy-ent-card__icon" aria-hidden="true">' . vayuma_fd_sprite('maize') . '</span>'
            . '<div><h3 class="vy-ent-card__name">' . $h($name) . '</h3><span class="vy-ent-card__cat">' . $h($cat) . '</span></div>'
            . '</div>';
        if ($isMain) {
            $html .= '<span class="vy-pill">' . $h(vayuma_fd_tr('fd_bento_main_badge', $lang)) . '</span>';
        }
        $html .= '</div>';

        if ($stage && !empty($stage['label']) && !$hasLc) {
            $html .= '<div class="vy-ent-card__status is-active"><span class="vy-dot" aria-hidden="true"></span><span>' . $h((string)$stage['label']) . '</span></div>';
            if (!empty($stage['note'])) {
                $html .= '<p class="vy-ent-card__since">' . $h((string)$stage['note']) . '</p>';
            }
            $html .= $harvestLine;
            $actionHref = $scoutHref;
            $actionText = vayuma_fd_tr('fd_bento_log_scouting', $lang);
        } elseif ($hasLc) {
            if ($stage && !empty($stage['note'])) {
                $html .= '<p class="vy-ent-card__since">' . $h((string)$stage['note']) . '</p>';
            }
            $html .= $harvestLine;
            $actionHref = $scoutHref;
            $actionText = vayuma_fd_tr('fd_bento_log_scouting', $lang);
        } elseif ($plantDate !== '') {
            $html .= '<div class="vy-ent-card__status is-active"><span class="vy-dot vy-dot--emerald" aria-hidden="true"></span><span class="tnum">' . $h(vayuma_fd_tr('fd_bento_planted_on', $lang, $plantDate)) . '</span></div>';
            $fallback = function_exists('vayuma_crop_display_status') ? vayuma_crop_display_status($crop) : null;
            if (is_array($fallback) && !empty($fallback['note'])) {
                $html .= '<p class="vy-ent-card__since">' . $h((string)$fallback['note']) . '</p>';
            }
            $html .= $harvestLine;
            $actionHref = $scoutHref;
            $actionText = vayuma_fd_tr('fd_bento_log_scouting', $lang);
        } else {
            $html .= '<div class="vy-ent-card__status is-warn"><span class="vy-dot vy-dot--amber" aria-hidden="true"></span><span>' . $h(vayuma_fd_tr('fd_bento_plant_date_needed', $lang)) . '</span></div>';
            $actionHref = $manageHref;
            $actionText = vayuma_fd_tr('fd_bento_set_date', $lang);
        }

        $html .= $seasonHtml . $lcHtml . '<div class="vy-ent-card__foot"><a class="vy-ent-card__link" href="' . $h($actionHref) . '">' . $h($actionText) . ' →</a></div>'
            . '</article>';
    }
    $html .= '</div>' . $extraHtml . '</section>';
    return $html;
}

/**
 * Quick Field Actions bar (Row 3): the four daily field tasks only. Schemes,
 * soil, score, opportunities and help live in the sidebar, so they no longer
 * take dashboard space.
 */
function vayuma_fd_render_quick_bar(int $farmId, ?string $lang = null): string
{
    $h = 'vayuma_fd_h';
    $actions = [
        ['calendar-days', vayuma_fd_tr('fd_bento_qa_log', $lang), 'calendar.php#fc-add-h', 'activity'],
        ['money', vayuma_fd_tr('fd_qabar_money', $lang), 'expenses.php', 'money'],
        ['crops', vayuma_fd_tr('fd_bento_qa_sell', $lang), 'add_produce.php', 'produce'],
        ['diseases', vayuma_fd_tr('fd_qabar_scout', $lang), 'crop_health.php#ch-scout', 'scout'],
    ];
    $html = '<section class="vy-bento-card fd-quickbar" id="fd-quick" data-fd-quick="' . count($actions) . '" aria-labelledby="fd-qa-title">'
        . '<header class="vy-card-header"><h2 class="vy-card-title" id="fd-qa-title">' . $h(vayuma_fd_tr('fd_qabar_title', $lang)) . '</h2></header>'
        . '<div class="fd-quickbar__row">';
    foreach ($actions as [$icon, $label, $href, $drawer]) {
        $html .= '<a class="fd-quickbar__btn" href="' . $h($href) . '" data-drawer="' . $drawer . '">'
            . '<span class="fd-quickbar__icon" aria-hidden="true">' . vayuma_fd_sprite($icon) . '</span>'
            . '<span class="fd-quickbar__label">' . $h($label) . '</span></a>';
    }
    return $html . '</div></section>';
}

/**
 * Field verdict (Row 1): the Open-Meteo spray pill from
 * lib/farm_weather_live.php combined with the main crop's live stage
 * (crop, stage label, day count). Returns '' when neither half is known —
 * the card then shows weather alone.
 */
function vayuma_fd_render_field_verdict(?array $wx, ?array $crop, ?string $stageLabel, ?int $day, ?string $lang = null): string
{
    $h = 'vayuma_fd_h';
    $pill = '';
    if (is_array($wx)) {
        if (!function_exists('vayuma_livewx_spray_note')) {
            $liveLib = __DIR__ . '/farm_weather_live.php';
            if (is_file($liveLib)) require_once $liveLib;
        }
        if (function_exists('vayuma_livewx_spray_note')) {
            try {
                $note = vayuma_livewx_spray_note($wx, $lang);
            } catch (Throwable $e) {
                $note = null;
            }
            if (is_array($note) && ($note['line'] ?? '') !== '') {
                $tone = ($note['tone'] ?? 'info') === 'bad' ? 'bad' : 'good';
                $pill = '<p class="fd-verdict__pill is-' . $tone . '">' . $h($note['line']) . '</p>';
            }
        }
    }
    $stageLine = '';
    if (is_array($crop) && $stageLabel !== null && $stageLabel !== '') {
        $bits = trim((string)($crop['crop_name'] ?? ''));
        $stageBit = $stageLabel . ($day !== null && $day > 0 ? ' · ' . vayuma_fd_tr('fd_verdict_day', $lang, $day) : '');
        $stageLine = '<p class="fd-verdict__stage">' . $h($bits !== '' ? $bits . ' · ' . $stageBit : $stageBit) . '</p>';
    }
    if ($pill === '' && $stageLine === '') return '';
    return '<div class="fd-verdict" data-fd-verdict>' . $pill . $stageLine . '</div>';
}

/**
 * Market & Cashflow Pulse (Row 5): three honest numbers — all-time farm
 * expenses, recorded sales, active listings — with links out to the
 * ledger and the marketplace. Null inputs render '—', never fake zeros.
 */
function vayuma_fd_render_pulse(?array $summary, $listings, ?string $lang = null, string $extraHtml = ''): string
{
    $h = 'vayuma_fd_h';
    $known = is_array($summary)
        && (!array_key_exists('available', $summary) || !empty($summary['available']));
    $exp = $known && isset($summary['total_expenses']) && is_numeric($summary['total_expenses'])
        ? (float)$summary['total_expenses'] : null;
    $rev = $known && isset($summary['total_revenue']) && is_numeric($summary['total_revenue'])
        ? (float)$summary['total_revenue'] : null;
    $fmt = static fn($v): string => $v === null ? '—' : 'KES ' . number_format((float)$v, 0);
    $html = '<section class="vy-bento-card fd-pulse" id="fd-pulse" aria-labelledby="fd-pulse-title">'
        . '<header class="vy-card-header"><div><h2 class="vy-card-title" id="fd-pulse-title">' . $h(vayuma_fd_tr('fd_pulse_title', $lang)) . '</h2>'
        . '<p class="vy-card-sub">' . $h(vayuma_fd_tr('fd_pulse_sub', $lang)) . '</p></div></header>';
    if ($known && $exp !== null && $rev !== null && $exp <= 0 && $rev <= 0 && (int)$listings <= 0) {
        $html .= '<p class="vy-card-copy">' . $h(vayuma_fd_tr('fd_pulse_empty', $lang)) . '</p>';
    }
    $netHtml = '';
    if ($known && $exp !== null && $rev !== null) {
        $net = $rev - $exp;
        $netFmt = ($net > 0 ? '+' : '') . 'KES ' . number_format($net, 0);
        $netHtml = '<div class="fd-pulse__row is-net"><dt>' . $h(vayuma_fd_tr('fd_pulse_net', $lang)) . '</dt><dd class="tnum">' . $h($netFmt) . '</dd></div>';
    }
    $listingsCell = $listings === null ? '—' : $h((string)(int)$listings)
        . ((int)$listings > 0 ? ' <span class="fd-pulse__live">' . $h(vayuma_fd_tr('fd_pulse_live', $lang)) . '</span>' : '');
    $html .= '<dl class="fd-pulse__rows">'
        . '<div class="fd-pulse__row"><dt>' . $h(vayuma_fd_tr('fd_pulse_expenses', $lang)) . '</dt><dd class="tnum">' . $h($fmt($exp)) . '</dd></div>'
        . '<div class="fd-pulse__row"><dt>' . $h(vayuma_fd_tr('fd_pulse_sales', $lang)) . '</dt><dd class="tnum">' . $h($fmt($rev)) . '</dd></div>'
        . $netHtml
        . '<div class="fd-pulse__row"><dt>' . $h(vayuma_fd_tr('fd_pulse_listings', $lang)) . '</dt><dd class="tnum">' . $listingsCell . '</dd></div>'
        . '</dl>'
        . '<div class="vy-card-actions"><a class="va-btn va-btn--primary va-btn--sm" href="add_produce.php">' . $h(vayuma_fd_tr('fd_pulse_list', $lang)) . '</a>'
        . '<a class="va-btn va-btn--outline va-btn--sm" href="expenses.php">' . $h(vayuma_fd_tr('fd_pulse_record', $lang)) . '</a></div>'
        . $extraHtml
        . '</section>';
    return $html;
}

/**
 * Market & Cashflow companion (Row 5): all-time farm expenses vs recorded
 * sales from lib/farm_expenses.php. Unknown totals remain unavailable.
 */
function vayuma_fd_render_cashflow(array $summary, ?string $lang = null): string
{
    $h = 'vayuma_fd_h';
    $available = !array_key_exists('available', $summary) || !empty($summary['available']);
    $fmt = static fn($v): string => $v === null ? '—' : 'KES ' . number_format((float)$v, 0);
    $exp = $available && isset($summary['total_expenses']) && is_numeric($summary['total_expenses'])
        ? (float)$summary['total_expenses'] : null;
    $rev = $available && isset($summary['total_revenue']) && is_numeric($summary['total_revenue'])
        ? (float)$summary['total_revenue'] : null;
    $bal = $exp !== null && $rev !== null ? $rev - $exp : null;
    $html = '<section class="vy-bento-card vy-bento-col-5 fd-cash" id="fd-cashflow" aria-labelledby="fd-cash-title">'
        . '<header class="vy-card-header"><div><h2 class="vy-card-title" id="fd-cash-title">' . $h(vayuma_fd_tr('fd_cash_title', $lang)) . '</h2>'
        . '<p class="vy-card-sub">' . $h(vayuma_fd_tr('fd_cash_sub', $lang)) . '</p></div></header>';
    if ($exp !== null && $rev !== null && $exp <= 0 && $rev <= 0) {
        $html .= '<p class="vy-card-copy">' . $h(vayuma_fd_tr('fd_cash_empty', $lang)) . '</p>';
    }
    $html .= '<dl class="fd-cash__rows">'
        . '<div class="fd-cash__row"><dt>' . $h(vayuma_fd_tr('fd_cash_expenses', $lang)) . '</dt><dd class="tnum">' . $h($fmt($exp)) . '</dd></div>'
        . '<div class="fd-cash__row"><dt>' . $h(vayuma_fd_tr('fd_cash_sales', $lang)) . '</dt><dd class="tnum">' . $h($fmt($rev)) . '</dd></div>'
        . '<div class="fd-cash__row is-total"><dt>' . $h(vayuma_fd_tr('fd_cash_balance', $lang)) . '</dt><dd class="tnum">' . $h($fmt($bal)) . '</dd></div>'
        . '</dl>'
        . '<p class="vy-tools-note">' . $h(vayuma_fd_tr('fd_cash_proxy', $lang)) . '</p>'
        . '<div class="vy-card-actions"><a class="va-btn va-btn--primary va-btn--sm" href="expenses.php">' . $h(vayuma_fd_tr('fd_cash_open', $lang)) . '</a></div>'
        . '</section>';
    return $html;
}
