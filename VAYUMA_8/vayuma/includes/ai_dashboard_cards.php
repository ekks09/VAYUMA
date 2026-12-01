<?php
/**
 * VAYUMA — Free Weather (Live + 7-Day) and AI Suggestions & Alerts cards.
 *
 * Shared by farmer_dashboard.php, ai_preferences.php and the JSON endpoints
 * (which return the same markup as an HTML fragment for in-place swaps).
 * Pure rendering: the caller passes the BackendAiContext, the latest
 * suggestion and the active triggers. Labels follow the page language; the
 * suggestion text keeps the farmer's chosen advice language.
 * Styles: assets/css/ai-prefs.css · Behaviour: assets/js/ai-prefs.js.
 */

require_once __DIR__ . '/../lib/ai_preferences.php';
require_once __DIR__ . '/../lib/free_weather_service.php';
require_once __DIR__ . '/../lib/farm_location_service.php';

function vayuma_aic_h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/** Inline stroke icons (SVG only — no emoji, no icon fonts). */
function vayuma_aic_icon(string $name, int $size = 20): string
{
    $paths = [
        'clear' => '<circle cx="12" cy="12" r="4.5"/><path d="M12 2v2.5M12 19.5V22M2 12h2.5M19.5 12H22M4.9 4.9l1.8 1.8M17.3 17.3l1.8 1.8M4.9 19.1l1.8-1.8M17.3 6.7l1.8-1.8"/>',
        'partly_cloudy' => '<path d="M8 4.5v1.5M3.5 9H5M4.8 5.8l1 1M12.2 5.8l-1 1"/><path d="M5.6 11.4A3.5 3.5 0 0 1 11.5 8"/><path d="M8 19h9.5a3.5 3.5 0 0 0 .4-7 5 5 0 0 0-9.6 1.2A3 3 0 0 0 8 19z"/>',
        'cloudy' => '<path d="M7 19h10.5a4 4 0 0 0 .5-8 5.5 5.5 0 0 0-10.6 1.4A3.3 3.3 0 0 0 7 19z"/>',
        'fog' => '<path d="M4 9h16M3 13h18M5 17h14"/>',
        'drizzle' => '<path d="M7 15h10.5a4 4 0 0 0 .5-8 5.5 5.5 0 0 0-10.6 1.4A3.3 3.3 0 0 0 7 15z"/><path d="M9 18.5v1M13 18.5v1M17 18.5v1"/>',
        'rain' => '<path d="M7 14h10.5a4 4 0 0 0 .5-8 5.5 5.5 0 0 0-10.6 1.4A3.3 3.3 0 0 0 7 14z"/><path d="M8.5 17l-1 3M12.5 17l-1 3M16.5 17l-1 3"/>',
        'heavy_rain' => '<path d="M7 13h10.5a4 4 0 0 0 .5-8 5.5 5.5 0 0 0-10.6 1.4A3.3 3.3 0 0 0 7 13z"/><path d="M7.5 16l-1.5 4.5M11 16l-1.5 4.5M14.5 16L13 20.5M18 16l-1.5 4.5"/>',
        'thunder' => '<path d="M7 14h10.5a4 4 0 0 0 .5-8 5.5 5.5 0 0 0-10.6 1.4A3.3 3.3 0 0 0 7 14z"/><path d="M12.5 15l-2 3.5h3l-2 3.5"/>',
        'unknown' => '<path d="M7 19h10.5a4 4 0 0 0 .5-8 5.5 5.5 0 0 0-10.6 1.4A3.3 3.3 0 0 0 7 19z"/>',
        'wind' => '<path d="M3 8h11a3 3 0 1 0-3-3M3 12h16a3 3 0 1 1-3 3M3 16h8"/>',
        'drop' => '<path d="M12 3.5s-6 6.6-6 10.5a6 6 0 0 0 12 0c0-3.9-6-10.5-6-10.5z"/>',
        'pin' => '<path d="M12 21s-7-6.2-7-11.5a7 7 0 0 1 14 0C19 14.8 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.5"/>',
        'spark' => '<path d="M12 3l1.9 5.6L19.5 10l-5.6 1.9L12 17.5l-1.9-5.6L4.5 10l5.6-1.4z"/><path d="M19 16l.7 2 2 .7-2 .7-.7 2-.7-2-2-.7 2-.7z"/>',
        'bell' => '<path d="M12 2.8v2.2"/><path d="M6 16.5V11a6 6 0 0 1 12 0v5.5l1.8 2.2H4.2z"/><path d="M9.8 21a2.3 2.3 0 0 0 4.4 0"/>',
        'sliders' => '<path d="M4 7h10M18 7h2M4 17h4M12 17h8"/><circle cx="16" cy="7" r="2"/><circle cx="10" cy="17" r="2"/>',
        'refresh' => '<path d="M20 11a8 8 0 0 0-14.3-4.9L4 8"/><path d="M4 4v4h4"/><path d="M4 13a8 8 0 0 0 14.3 4.9L20 16"/><path d="M20 20v-4h-4"/>',
        'check' => '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
        'x' => '<path d="M6 6l12 12M18 6L6 18"/>',
        'arrow' => '<path d="M5 12h14M13 6l6 6-6 6"/>',
        'spray' => '<path d="M9 9h6v11H9z"/><path d="M10 9V6h4v3M14 6h3M19 4v.5M19 7v.5M21 5.5v.5"/>',
    ];
    $d = $paths[$name] ?? $paths['unknown'];
    return '<svg class="vy-aic__ico" viewBox="0 0 24 24" width="' . $size . '" height="' . $size . '" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $d . '</svg>';
}

/** Short "updated" label in Nairobi time. */
function vayuma_aic_time(?string $datetime, string $lang): string
{
    if (!$datetime) return '';
    $ts = strtotime($datetime);
    if (!$ts) return '';
    $day = date('Y-m-d', $ts) === date('Y-m-d') ? '' : vayuma_aip_date_label(date('Y-m-d', $ts), $lang) . ' ';
    return vayuma_aip_tr('aip_wx_updated', $lang, $day . date('H:i', $ts));
}

/** Free Weather (Live + 7-Day) card. */
function vayuma_aic_weather_card(array $ctx, string $lang): string
{
    $wx = $ctx['weather_full'];
    $w = $ctx['weather'];
    $loc = $ctx['location'];
    $src = (string)$wx['source'];
    $badgeClass = $src === 'open_meteo_live' ? 'is-live' : ($src === 'cached' ? 'is-cached' : 'is-fallback');
    $c = $wx['current'] ?? [];
    $d0 = $wx['days'][0] ?? null;
    $hasNow = ($c['temp_c'] ?? null) !== null;
    $estimate = $src === 'regional_fallback';
    $temp = $hasNow ? $c['temp_c'] : ($d0['t_max'] ?? null);
    // No live reading: show today's high (normals: a neutral seasonal icon),
    // never a monthly average dressed up as "Rain · Now".
    $cond = $hasNow ? (string)($c['condition'] ?? 'unknown') : ($estimate ? 'seasonal' : (string)($d0['condition'] ?? 'unknown'));

    ob_start(); ?>
<section class="vy-aic__card vy-aic__wx" aria-labelledby="vy-aic-wx-h">
  <header class="vy-aic__head">
    <h3 id="vy-aic-wx-h"><?= vayuma_aic_h(vayuma_aip_tr('aip_wx_title', $lang)) ?></h3>
    <span class="vy-aic__badge <?= $badgeClass ?>"><?= vayuma_aic_h(vayuma_aip_tr('aip_wx_src_' . $src, $lang)) ?></span>
  </header>
  <p class="vy-aic__loc"><?= vayuma_aic_icon('pin', 16) ?><span><?= vayuma_aic_h(vayuma_fls_label(array_merge($loc, ['region_label' => vayuma_aip_region_label($loc['region_code'] ?? null, $lang)]), $lang)) ?></span></p>
  <?php if ($loc['is_fallback'] || !$loc['stored_coordinates']): ?>
    <p class="vy-aic__prompt">
      <span><?= vayuma_aic_h(vayuma_aip_tr($loc['farm_id'] ? 'aip_loc_prompt' : 'aip_no_farm', $lang)) ?></span>
      <a href="<?= vayuma_aic_h($loc['farm_id'] ? 'farm_edit.php?id=' . (int)$loc['farm_id'] : 'farm_setup.php') ?>"><?= vayuma_aic_h(vayuma_aip_tr($loc['farm_id'] ? 'aip_loc_prompt_cta' : 'aip_add_farm', $lang)) ?><?= vayuma_aic_icon('arrow', 14) ?></a>
    </p>
  <?php endif; ?>
  <div class="vy-aic__now">
    <span class="vy-aic__now-ico"><?= vayuma_aic_icon($cond, 36) ?></span>
    <div class="vy-aic__now-main">
      <strong><?= $temp !== null ? ($estimate ? '≈' : '') . vayuma_aic_h(vayuma_aip_num($temp)) . '°' : '—' ?></strong>
      <span><?= vayuma_aic_h(vayuma_aip_tr('aip_cond_' . $cond, $lang)) ?><?= $hasNow ? ' · ' . vayuma_aic_h(vayuma_aip_tr('aip_wx_now', $lang)) : '' ?></span>
    </div>
    <dl class="vy-aic__meta">
      <div><dt><?= vayuma_aic_icon('drop', 14) ?><span><?= vayuma_aic_h(vayuma_aip_tr('aip_wx_humidity', $lang)) ?></span></dt><dd><?= vayuma_aic_h(vayuma_aip_num($c['humidity_pct'] ?? null)) ?>%</dd></div>
      <div><dt><?= vayuma_aic_icon('wind', 14) ?><span><?= vayuma_aic_h(vayuma_aip_tr('aip_wx_wind', $lang)) ?></span></dt><dd><?= vayuma_aic_h(vayuma_aip_num($c['wind_kmh'] ?? ($d0['wind_max'] ?? null))) ?> km/h</dd></div>
      <div><dt><?= vayuma_aic_icon('rain', 14) ?><span><?= vayuma_aic_h(vayuma_aip_tr('aip_wx_rain', $lang)) ?></span></dt><dd><?= vayuma_aic_h(vayuma_aip_num($d0['rain_prob'] ?? null)) ?>%</dd></div>
    </dl>
  </div>
  <p class="vy-aic__spray is-<?= vayuma_aic_h($w['spray_advisory']) ?>">
    <?= vayuma_aic_icon('spray', 18) ?>
    <span><strong><?= vayuma_aic_h(vayuma_aip_tr('aip_spray_' . $w['spray_advisory'], $lang)) ?></strong>
    <?php if ($w['spray_advisory'] !== 'safe'): ?>
      <small><?= vayuma_aic_h($w['spray_window'] ? vayuma_aip_tr('aip_spray_next', $lang, vayuma_aip_date_label($w['spray_window'], $lang)) : vayuma_aip_tr('aip_spray_none', $lang)) ?></small>
    <?php endif; ?></span>
  </p>
  <ol class="vy-aic__days" aria-label="<?= vayuma_aic_h(vayuma_aip_tr('aip_wx_title', $lang)) ?>">
    <?php
    // Seasonal normals repeat the same numbers for every day of a month: list
    // each run of identical days once instead of seven identical rows.
    $aicDays = [];
    $aicPrev = null;
    foreach (array_slice($wx['days'], 0, 7) as $day) {
        $sig = implode('|', [$day['t_max'] ?? '', $day['t_min'] ?? '', $day['rain_prob'] ?? '', $day['rain_mm'] ?? '', $day['wind_max'] ?? '']);
        if ($estimate && $sig === $aicPrev) continue;
        $aicPrev = $sig;
        $aicDays[] = $day;
    }
    foreach ($aicDays as $day): ?>
      <li>
        <span class="vy-aic__day"><?= vayuma_aic_h(vayuma_aip_date_label($day['date'], $lang)) ?></span>
        <?= vayuma_aic_icon($day['condition'], 22) ?>
        <span class="vy-aic__t"><b><?= vayuma_aic_h(vayuma_aip_num($day['t_max'])) ?>°</b> <?= vayuma_aic_h(vayuma_aip_num($day['t_min'])) ?>°</span>
        <span class="vy-aic__p"><?= vayuma_aic_icon('drop', 12) ?><?= vayuma_aic_h(vayuma_aip_num($day['rain_prob'])) ?>%</span>
      </li>
    <?php endforeach; ?>
  </ol>
  <?php if ($w['alerts']): ?>
    <ul class="vy-aic__alerts">
      <?php foreach ($w['alerts'] as $alert): ?>
        <li class="is-<?= vayuma_aic_h($alert['severity']) ?>"><?= vayuma_aic_h(vayuma_fws_alert_text($alert, $lang)) ?></li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
  <p class="vy-aic__foot">
    <?php $updated = $src === 'regional_fallback' ? '' : vayuma_aic_time($wx['fetched_at'] ?? null, $lang); ?>
    <?= $updated !== '' ? vayuma_aic_h($updated) . ' · ' : '' ?><?= vayuma_aic_h(vayuma_aip_tr($src === 'regional_fallback' ? 'aip_wx_attribution_normals' : 'aip_wx_attribution', $lang)) ?>
    <?= vayuma_aic_h(vayuma_aip_tr('aip_loc_no_gps', $lang)) ?>
  </p>
</section>
<?php
    return (string)ob_get_clean();
}

/** Human acknowledgement tags for a suggestion's backend data. */
function vayuma_aic_ack_tags(array $ack, string $lang): string
{
    if (!$ack) return '';
    $p = $ack['preferences'] ?? [];
    $l = $ack['location'] ?? [];
    $w = $ack['weather'] ?? [];
    $tags = [];
    if ($p) {
        $focus = array_map(static fn($f) => vayuma_aip_tr('aip_focus_' . $f, $lang), $p['focus_areas'] ?? []);
        $tags[] = ['prefs', vayuma_aip_tr('aip_ack_prefs', $lang), trim(implode(', ', $focus) . ' · ' . vayuma_aip_tr('aip_ack_prefs_value', $lang,
            vayuma_aip_num($p['rain_alert_threshold_pct'] ?? null), vayuma_aip_num($p['wind_spray_limit_kmh'] ?? null, 1),
            vayuma_aip_num($p['min_temp_alert_c'] ?? null, 1), vayuma_aip_num($p['max_temp_alert_c'] ?? null, 1)), ' ·')];
    }
    if ($l) {
        $tags[] = ['location', vayuma_aip_tr('aip_ack_location', $lang), vayuma_fls_label([
            'source' => $l['source'] ?? 'default_fallback', 'county' => $l['county'] ?? null, 'ward' => null,
            'region_label' => $l['region'] ?? '',
        ], $lang)];
    }
    if ($w) {
        $text = vayuma_aip_tr('aip_wx_src_' . ($w['source'] ?? 'regional_fallback'), $lang);
        if (!empty($w['spray_advisory'])) $text .= ' · ' . vayuma_aip_tr('aip_spray_' . $w['spray_advisory'], $lang);
        $tags[] = ['weather', vayuma_aip_tr('aip_ack_weather', $lang), $text];
    }
    $crops = $ack['crop_stages'] ?? [];
    $cropText = $crops ? implode(', ', array_map(static function ($c) use ($lang) {
        $stage = $c['stage'] ? vayuma_aip_tr('stage_' . $c['stage'], $lang) : '';
        $dap = $c['days_after_planting'] !== null ? ' d' . (int)$c['days_after_planting'] : '';
        return trim($c['name'] . ($stage !== '' ? ' (' . $stage . $dap . ')' : ''));
    }, array_slice($crops, 0, 4))) : vayuma_aip_tr('aip_ack_no_crops', $lang);
    $tags[] = ['crops', vayuma_aip_tr('aip_ack_crops', $lang), $cropText];
    $missing = array_map(static fn($m) => vayuma_aip_tr('aip_missing_' . $m, $lang), $ack['missing'] ?? []);
    if ($missing) $tags[] = ['missing', vayuma_aip_tr('aip_ack_missing', $lang), implode(', ', $missing)];
    $fallbackKeys = ['location_default' => 'aip_fb_location_default', 'location_approx' => 'aip_fb_location_approx',
        'weather_cached' => 'aip_fb_weather_cached', 'weather_regional' => 'aip_fb_weather_regional',
        'ai_off' => 'aip_fb_ai_off', 'ai_failed' => 'aip_fb_ai_failed', 'ai_contract' => 'aip_fb_ai_contract'];
    $fallbacks = [];
    foreach ($ack['fallbacks'] ?? [] as $f) if (isset($fallbackKeys[$f])) $fallbacks[] = vayuma_aip_tr($fallbackKeys[$f], $lang);
    if ($fallbacks) $tags[] = ['fallback', vayuma_aip_tr('aip_ack_fallback', $lang), implode(', ', $fallbacks)];

    $html = '<div class="vy-aic__ack" aria-label="' . vayuma_aic_h(vayuma_aip_tr('aip_ack_title', $lang)) . '"><p class="vy-aic__ack-h">' . vayuma_aic_h(vayuma_aip_tr('aip_ack_title', $lang)) . '</p><ul>';
    foreach ($tags as [$kind, $label, $value]) {
        $html .= '<li class="vy-aic__tag is-' . $kind . '"><b>' . vayuma_aic_h($label) . '</b><span>' . vayuma_aic_h($value) . '</span></li>';
    }
    return $html . '</ul></div>';
}

/** One suggestion (latest or historical). */
function vayuma_aic_suggestion(array $sug, string $lang, bool $highlight = false): string
{
    $isAi = ($sug['source'] ?? 'rules') === 'ai';
    ob_start(); ?>
<article class="vy-aic__sug<?= $highlight ? ' is-highlight' : '' ?>" data-suggestion-id="<?= (int)($sug['suggestion_id'] ?? 0) ?>" lang="<?= ($sug['lang'] ?? 'en') === 'en' ? 'en' : 'sw' ?>">
  <p class="vy-aic__sug-meta">
    <span class="vy-aic__badge <?= $isAi ? 'is-ai' : 'is-rules' ?>"><?= vayuma_aic_icon($isAi ? 'spark' : 'check', 14) ?><?= vayuma_aic_h(vayuma_aip_tr($isAi ? 'aip_src_ai' : 'aip_src_rules', $lang)) ?></span>
    <time datetime="<?= vayuma_aic_h($sug['created_at'] ?? '') ?>"><?= vayuma_aic_h(isset($sug['created_at']) ? vayuma_aip_date_label(substr((string)$sug['created_at'], 0, 10), $lang) . ' ' . substr((string)$sug['created_at'], 11, 5) : '') ?></time>
  </p>
  <ol class="vy-aic__items">
    <?php foreach ($sug['suggestions'] ?? [] as $item): ?>
      <li class="is-<?= vayuma_aic_h($item['severity'] ?? 'info') ?>">
        <strong><?= vayuma_aic_h($item['title'] ?? '') ?></strong>
        <p><?= vayuma_aic_h($item['detail'] ?? '') ?></p>
      </li>
    <?php endforeach; ?>
  </ol>
  <?= vayuma_aic_ack_tags($sug['acknowledged_backend_data'] ?? [], $lang) ?>
</article>
<?php
    return (string)ob_get_clean();
}

/** Active trigger list with acknowledge / dismiss controls. */
function vayuma_aic_triggers(array $triggers, string $lang): string
{
    if (!$triggers) return '';
    $html = '<div class="vy-aic__trig"><p class="vy-aic__sub-h">' . vayuma_aic_icon('bell', 16) . vayuma_aic_h(vayuma_aip_tr('aip_triggers_title', $lang)) . '</p><ul>';
    foreach ($triggers as $t) {
        $sev = in_array($t['severity'] ?? '', ['info', 'warning', 'urgent'], true) ? $t['severity'] : 'info';
        $id = (int)$t['id'];
        $html .= '<li class="is-' . $sev . '" data-trigger-row="' . $id . '">'
            . '<span class="vy-aic__sev">' . vayuma_aic_h(vayuma_aip_tr('aip_sev_' . $sev, $lang)) . '</span>'
            . '<span class="vy-aic__trig-text">' . vayuma_aic_h($t['trigger_summary'] ?? '') . '</span>'
            . '<span class="vy-aic__trig-act">'
            . '<button type="button" class="vy-aic__icon-btn" data-aic-trigger="acknowledged" data-trigger-id="' . $id . '" aria-label="' . vayuma_aic_h(vayuma_aip_tr('aip_ack_btn', $lang)) . '" title="' . vayuma_aic_h(vayuma_aip_tr('aip_ack_btn', $lang)) . '">' . vayuma_aic_icon('check', 16) . '</button>'
            . '<button type="button" class="vy-aic__icon-btn" data-aic-trigger="dismissed" data-trigger-id="' . $id . '" aria-label="' . vayuma_aic_h(vayuma_aip_tr('aip_dismiss_btn', $lang)) . '" title="' . vayuma_aic_h(vayuma_aip_tr('aip_dismiss_btn', $lang)) . '">' . vayuma_aic_icon('x', 16) . '</button>'
            . '</span></li>';
    }
    return $html . '</ul></div>';
}

/** AI Suggestions & Alerts card with quick controls. */
function vayuma_aic_ai_card(array $state, string $lang): string
{
    $latest = $state['latest'] ?? null;
    ob_start(); ?>
<section class="vy-aic__card vy-aic__ai" aria-labelledby="vy-aic-ai-h">
  <header class="vy-aic__head">
    <h3 id="vy-aic-ai-h"><?= vayuma_aic_h(vayuma_aip_tr('aip_card_title', $lang)) ?></h3>
  </header>
  <div class="vy-aic__controls">
    <button type="button" class="vy-aic__btn is-primary" data-aic-action="generate" data-busy="<?= vayuma_aic_h(vayuma_aip_tr('aip_generating', $lang)) ?>"><?= vayuma_aic_icon('spark', 16) ?><span><?= vayuma_aic_h(vayuma_aip_tr('aip_btn_generate', $lang)) ?></span></button>
    <button type="button" class="vy-aic__btn" data-aic-action="check" data-busy="<?= vayuma_aic_h(vayuma_aip_tr('aip_generating', $lang)) ?>"><?= vayuma_aic_icon('refresh', 16) ?><span><?= vayuma_aic_h(vayuma_aip_tr('aip_btn_check', $lang)) ?></span></button>
    <?php if (empty($state['on_prefs_page'])): ?>
      <a class="vy-aic__btn" href="ai_preferences.php"><?= vayuma_aic_icon('sliders', 16) ?><span><?= vayuma_aic_h(vayuma_aip_tr('aip_btn_prefs', $lang)) ?></span></a>
    <?php endif; ?>
  </div>
  <?= vayuma_aic_triggers($state['triggers'] ?? [], $lang) ?>
  <div id="ai-suggestion" class="vy-aic__latest" tabindex="-1">
    <?php if ($latest): ?>
      <?= vayuma_aic_suggestion($latest, $lang, !empty($state['highlight'])) ?>
    <?php else: ?>
      <p class="vy-aic__empty"><?= vayuma_aic_h(vayuma_aip_tr('aip_card_empty', $lang)) ?></p>
    <?php endif; ?>
  </div>
</section>
<?php
    return (string)ob_get_clean();
}

/**
 * Both cards in one swappable root. $state:
 *   ctx (BackendAiContext), latest (suggestion|null), triggers (rows),
 *   csrf (token), lang (page language), refresh (bool: ask JS to fetch live
 *   weather after paint), on_prefs_page (bool), highlight (bool).
 */
function vayuma_aic_render(array $state): string
{
    $lang = vayuma_aip_lang($state['lang'] ?? null);
    $refresh = !empty($state['refresh']) ? '1' : '0';
    return '<div class="vy-aic" id="vy-aic" data-aic data-csrf="' . vayuma_aic_h($state['csrf'] ?? '') . '" data-refresh="' . $refresh . '"'
        . ' data-offline="' . vayuma_aic_h(vayuma_aip_tr('aip_offline', $lang)) . '" data-expired="' . vayuma_aic_h(vayuma_aip_tr('aip_session_expired', $lang)) . '">'
        . vayuma_aic_weather_card($state['ctx'], $lang)
        . vayuma_aic_ai_card($state, $lang)
        . '<p class="vy-aic__status" data-aic-status role="status" aria-live="polite"></p>'
        . '</div>';
}

/** Build the render state for a farmer (cache-only weather; never blocks). */
function vayuma_aic_state(mysqli $conn, int $userId, array $options = []): array
{
    require_once __DIR__ . '/../lib/ai_trigger_engine.php';
    require_once __DIR__ . '/../lib/ai_suggestion_service.php';
    $ctx = vayuma_ate_context($conn, $userId, ['network' => (bool)($options['network'] ?? false)]);
    $latest = null;
    if (!empty($options['suggestion_id'])) $latest = vayuma_ais_get($conn, $userId, (int)$options['suggestion_id']);
    $highlight = $latest !== null;
    if ($latest === null) $latest = vayuma_ais_recent($conn, $userId, 1)[0] ?? null;
    return [
        'ctx' => $ctx, 'latest' => $latest, 'highlight' => $highlight,
        'triggers' => vayuma_ate_active_triggers($conn, $userId, 4),
        'csrf' => (string)($_SESSION['vayuma_csrf_token'] ?? ''),
        'lang' => vayuma_aip_lang($options['lang'] ?? null),
        // Ask the browser to refresh after paint when the forecast is a
        // fallback/stale copy, or the backend trigger check is due (3 h).
        'refresh' => empty($options['network']) && ($ctx['weather']['source'] === 'regional_fallback' || $ctx['weather']['stale']
            || empty($ctx['preferences']['last_check_at']) || (strtotime((string)$ctx['preferences']['last_check_at']) ?: 0) < time() - 3 * 3600),
        'on_prefs_page' => !empty($options['on_prefs_page']),
    ];
}

/** Render state from a finished vayuma_ate_run() (no second weather lookup). */
function vayuma_aic_state_from_run(mysqli $conn, int $userId, array $run, bool $onPrefsPage = false): array
{
    require_once __DIR__ . '/../lib/ai_trigger_engine.php';
    require_once __DIR__ . '/../lib/ai_suggestion_service.php';
    $latest = $run['suggestion'] ?? null;
    if ($latest === null) $latest = vayuma_ais_recent($conn, $userId, 1)[0] ?? null;
    return [
        'ctx' => $run['context'], 'latest' => $latest, 'highlight' => isset($run['suggestion']),
        'triggers' => vayuma_ate_active_triggers($conn, $userId, 4),
        'csrf' => (string)($_SESSION['vayuma_csrf_token'] ?? ''),
        'lang' => vayuma_aip_lang(), 'refresh' => false, 'on_prefs_page' => $onPrefsPage,
    ];
}

/**
 * Last-resort state when a full run fails (live weather, trigger storage or
 * the AI provider): cache-only context and deterministic rule-based advice,
 * so "Generate now" still answers instead of returning an error.
 */
function vayuma_aic_fallback_state(mysqli $conn, int $userId, bool $onPrefsPage = false): array
{
    require_once __DIR__ . '/../lib/ai_trigger_engine.php';
    require_once __DIR__ . '/../lib/ai_suggestion_service.php';
    $ctx = vayuma_ate_context($conn, $userId, ['network' => false]);
    $suggestion = vayuma_ais_generate($conn, $userId, $ctx, 'on_demand', null, ['use_ai' => false]);
    return [
        'ctx' => $ctx, 'latest' => $suggestion, 'highlight' => true,
        'triggers' => vayuma_ate_active_triggers($conn, $userId, 4),
        'csrf' => (string)($_SESSION['vayuma_csrf_token'] ?? ''),
        'lang' => vayuma_aip_lang(), 'refresh' => false, 'on_prefs_page' => $onPrefsPage,
    ];
}

/** BackendAiContext without the raw forecast payload (JSON responses). */
function vayuma_aic_public_context(array $ctx): array
{
    unset($ctx['weather_full']);
    return $ctx;
}
