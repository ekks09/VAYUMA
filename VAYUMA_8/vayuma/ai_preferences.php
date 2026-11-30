<?php
/**
 * VAYUMA — Farmer AI preferences & alerts.
 *
 * The farmer chooses advice language, focus areas, alert thresholds, cadence,
 * notifications, the farm to watch and an optional county override. Weather
 * comes ONLY from the registered farm location (saved coordinates → county →
 * region) or the chosen county, with the default region clearly flagged — the
 * page never asks for live browser GPS. "Run preference check & generate AI
 * suggestion now" saves and returns an acknowledged suggestion in place.
 *
 * Deep links: ai_preferences.php?suggestion={id}#ai-suggestion (notifications).
 * Placed at the app root (not farmer/) because every shared shell resolves
 * assets and routes relative to the root.
 */
session_start();
require_once __DIR__ . '/includes/language.php';
$simpleShellOnly = true;
$showSidebarMenu = true;
$dashboardShell = true;
$showNav = false;
$mobileNav = true;
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/subscription_guard.php';
require_once __DIR__ . '/includes/subscription_banner.php';
require_once __DIR__ . '/includes/farm_workspace.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/lib/ai_preferences.php';
require_once __DIR__ . '/includes/ai_dashboard_cards.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) { header('Location: login.php'); exit; }
if (($_SESSION['role'] ?? '') !== 'farmer') { header('Location: dashboard.php'); exit; }

if (!function_exists('h')) {
    function h($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

$userId = (int)$_SESSION['user_id'];
$lang = vayuma_aip_lang();
$pageTitle = vayuma_aip_tr('aip_title', $lang);
$activePage = basename($_SERVER['PHP_SELF']);
$navLinks = [
    'Overview' => 'farmer_dashboard.php',
    'Weather' => 'weather.php',
    'Notifications' => 'notifications.php',
    'AI Preferences' => 'ai_preferences.php',
];

$flash = $_SESSION['vy_aip_flash'] ?? null;
unset($_SESSION['vy_aip_flash']);
$fieldErrors = is_array($flash['errors'] ?? null) ? $flash['errors'] : [];
$old = is_array($flash['old'] ?? null) && $flash['old'] ? $flash['old'] : null;

$prefs = vayuma_aip_load($conn, $userId);
if ($old) {
    // Re-show what the farmer typed after a no-JS validation error.
    $prefs = array_merge($prefs, [
        'preferred_lang' => in_array($old['preferred_lang'] ?? '', VAYUMA_AIP_LANGS, true) ? $old['preferred_lang'] : $prefs['preferred_lang'],
        'focus_areas' => vayuma_aip_focus_list($old['focus_areas'] ?? []),
        'rain_alert_threshold_pct' => (string)($old['rain_alert_threshold_pct'] ?? $prefs['rain_alert_threshold_pct']),
        'wind_spray_limit_kmh' => (string)($old['wind_spray_limit_kmh'] ?? $prefs['wind_spray_limit_kmh']),
        'max_temp_alert_c' => (string)($old['max_temp_alert_c'] ?? $prefs['max_temp_alert_c']),
        'min_temp_alert_c' => (string)($old['min_temp_alert_c'] ?? $prefs['min_temp_alert_c']),
        'advisory_cadence' => in_array($old['advisory_cadence'] ?? '', VAYUMA_AIP_CADENCE, true) ? $old['advisory_cadence'] : $prefs['advisory_cadence'],
        'notifications_enabled' => in_array((string)($old['notifications_enabled'] ?? '0'), ['1', 'on'], true),
        'county_override' => vayuma_aip_canonical_county($old['county_override'] ?? null),
    ]);
}
$farms = vayuma_fls_farms($conn, $userId);
$suggestionId = isset($_GET['suggestion']) && ctype_digit((string)$_GET['suggestion']) ? (int)$_GET['suggestion'] : 0;
$state = vayuma_aic_state($conn, $userId, ['suggestion_id' => $suggestionId, 'on_prefs_page' => true, 'lang' => $lang]);
$ctx = $state['ctx'];
$history = array_values(array_filter(vayuma_ais_recent($conn, $userId, 6),
    static fn($s) => (int)$s['suggestion_id'] !== (int)($state['latest']['suggestion_id'] ?? 0)));
$fmt = static fn($v) => is_numeric($v) ? rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.') : (string)$v;
$err = static function (string $field) use ($fieldErrors): string {
    $msg = $fieldErrors[$field] ?? '';
    return '<p class="vy-aip__err" id="err-' . h($field) . '" data-err-for="' . h($field) . '"' . ($msg === '' ? ' hidden' : '') . '>' . h($msg) . '</p>';
};
$invalid = static fn(string $field) => isset($fieldErrors[$field]) ? ' aria-invalid="true"' : '';

require_once __DIR__ . '/includes/ui_simple.php';
?>
<main class="va-page-main" id="va-main-content">
  <div class="va-container va-simple-dashboard-grid">
    <?php $dashboardIconPartial = 'dashboard_farmer_icon.php'; require __DIR__ . '/includes/dashboard_sidebar.php'; ?>

    <div class="va-main--content" style="min-width:0;">
      <link rel="stylesheet" href="assets/css/ai-prefs.css?v=1">

      <nav class="fw-subnav" aria-label="Workspace sections">
        <?php foreach ($navLinks as $label => $href): ?>
          <a href="<?= h($href) ?>" class="<?= $activePage === strtok((string)$href, '?') ? 'is-active' : '' ?>"><?= h(function_exists('vayuma_nav_label') ? vayuma_nav_label($label) : $label) ?></a>
        <?php endforeach; ?>
      </nav>

      <header class="vy-aip__intro">
        <h1><?= h(vayuma_aip_tr('aip_title', $lang)) ?></h1>
        <p><?= h(vayuma_aip_tr('aip_lead', $lang)) ?></p>
      </header>

      <?php if ($flash && !empty($flash['message'])): ?>
        <p class="vy-aip__flash is-<?= ($flash['type'] ?? '') === 'ok' ? 'ok' : 'error' ?>" role="status"><?= h($flash['message']) ?></p>
      <?php endif; ?>

      <form id="vy-aip-form" class="vy-aip" method="post" action="api/ai_preferences_save.php" data-aip-form novalidate
            data-saving="<?= h(vayuma_aip_tr('aip_saving', $lang)) ?>" data-generating="<?= h(vayuma_aip_tr('aip_generating', $lang)) ?>"
            data-err-temp="<?= h(vayuma_aip_tr('aip_err_temp', $lang)) ?>" data-err-rain="<?= h(vayuma_aip_tr('aip_err_rain', $lang)) ?>"
            data-err-wind="<?= h(vayuma_aip_tr('aip_err_wind', $lang)) ?>" data-err-range="<?= h(vayuma_aip_tr('aip_err_temp_range', $lang)) ?>"
            data-err-fix="<?= h(vayuma_aip_tr('aip_err_fix', $lang)) ?>">
        <?= vayuma_csrf_field() ?>
        <input type="hidden" name="return" value="page">
        <input type="hidden" name="surface" value="prefs">

        <fieldset class="vy-aip__group">
          <legend><?= h(vayuma_aip_tr('aip_section_lang', $lang)) ?></legend>
          <div class="vy-aip__seg" role="radiogroup">
            <?php foreach (VAYUMA_AIP_LANGS as $code): ?>
              <label class="vy-aip__pill">
                <input type="radio" name="preferred_lang" value="<?= h($code) ?>" <?= $prefs['preferred_lang'] === $code ? 'checked' : '' ?>>
                <span><?= h(vayuma_aip_tr('aip_lang_' . $code, $lang)) ?></span>
              </label>
            <?php endforeach; ?>
          </div>
          <?= $err('preferred_lang') ?>
        </fieldset>

        <fieldset class="vy-aip__group">
          <legend><?= h(vayuma_aip_tr('aip_section_focus', $lang)) ?></legend>
          <div class="vy-aip__chips">
            <?php foreach (VAYUMA_AIP_FOCUS as $focus): ?>
              <label class="vy-aip__pill">
                <input type="checkbox" name="focus_areas[]" value="<?= h($focus) ?>" <?= in_array($focus, $prefs['focus_areas'], true) ? 'checked' : '' ?>>
                <span><?= h(vayuma_aip_tr('aip_focus_' . $focus, $lang)) ?></span>
              </label>
            <?php endforeach; ?>
          </div>
          <?= $err('focus_areas') ?>
        </fieldset>

        <fieldset class="vy-aip__group">
          <legend><?= h(vayuma_aip_tr('aip_section_thresholds', $lang)) ?></legend>
          <div class="vy-aip__grid">
            <label class="vy-aip__field" for="aip-rain"><span><?= h(vayuma_aip_tr('aip_rain_threshold', $lang)) ?></span>
              <input id="aip-rain" type="number" inputmode="numeric" name="rain_alert_threshold_pct" min="0" max="100" step="1" required value="<?= h($fmt($prefs['rain_alert_threshold_pct'])) ?>" aria-describedby="err-rain_alert_threshold_pct"<?= $invalid('rain_alert_threshold_pct') ?>>
              <?= $err('rain_alert_threshold_pct') ?>
            </label>
            <label class="vy-aip__field" for="aip-wind"><span><?= h(vayuma_aip_tr('aip_wind_limit', $lang)) ?></span>
              <input id="aip-wind" type="number" inputmode="decimal" name="wind_spray_limit_kmh" min="1" max="120" step="0.5" required value="<?= h($fmt($prefs['wind_spray_limit_kmh'])) ?>" aria-describedby="err-wind_spray_limit_kmh"<?= $invalid('wind_spray_limit_kmh') ?>>
              <?= $err('wind_spray_limit_kmh') ?>
            </label>
            <label class="vy-aip__field" for="aip-tmax"><span><?= h(vayuma_aip_tr('aip_max_temp', $lang)) ?></span>
              <input id="aip-tmax" type="number" inputmode="decimal" name="max_temp_alert_c" min="-5" max="50" step="0.5" required value="<?= h($fmt($prefs['max_temp_alert_c'])) ?>" aria-describedby="err-max_temp_alert_c"<?= $invalid('max_temp_alert_c') ?>>
              <?= $err('max_temp_alert_c') ?>
            </label>
            <label class="vy-aip__field" for="aip-tmin"><span><?= h(vayuma_aip_tr('aip_min_temp', $lang)) ?></span>
              <input id="aip-tmin" type="number" inputmode="decimal" name="min_temp_alert_c" min="-5" max="50" step="0.5" required value="<?= h($fmt($prefs['min_temp_alert_c'])) ?>" aria-describedby="err-min_temp_alert_c"<?= $invalid('min_temp_alert_c') ?>>
              <?= $err('min_temp_alert_c') ?>
            </label>
          </div>
        </fieldset>

        <fieldset class="vy-aip__group">
          <legend><?= h(vayuma_aip_tr('aip_section_cadence', $lang)) ?></legend>
          <div class="vy-aip__stack" role="radiogroup">
            <?php foreach (VAYUMA_AIP_CADENCE as $cadence): ?>
              <label class="vy-aip__radio">
                <input type="radio" name="advisory_cadence" value="<?= h($cadence) ?>" <?= $prefs['advisory_cadence'] === $cadence ? 'checked' : '' ?>>
                <span><?= h(vayuma_aip_tr('aip_cadence_' . $cadence, $lang)) ?></span>
              </label>
            <?php endforeach; ?>
          </div>
          <?= $err('advisory_cadence') ?>
          <label class="vy-aip__switch">
            <input type="checkbox" name="notifications_enabled" value="1" <?= $prefs['notifications_enabled'] ? 'checked' : '' ?>>
            <span class="vy-aip__switch-ui" aria-hidden="true"></span>
            <span><?= h(vayuma_aip_tr('aip_notifications', $lang)) ?></span>
          </label>
        </fieldset>

        <fieldset class="vy-aip__group">
          <legend><?= h(vayuma_aip_tr('aip_section_location', $lang)) ?></legend>
          <?php if ($farms): ?>
            <label class="vy-aip__field" for="aip-farm"><span><?= h(vayuma_aip_tr('aip_farm_label', $lang)) ?></span>
              <select id="aip-farm" name="farm_id"<?= $invalid('farm_id') ?>>
                <?php foreach ($farms as $farm): ?>
                  <option value="<?= (int)$farm['id'] ?>" <?= (int)($prefs['farm_id'] ?? $farms[0]['id']) === (int)$farm['id'] ? 'selected' : '' ?>><?= h((string)$farm['farm_name']) ?></option>
                <?php endforeach; ?>
              </select>
              <?= $err('farm_id') ?>
            </label>
          <?php else: ?>
            <p class="vy-aip__note"><?= h(vayuma_aip_tr('aip_no_farm', $lang)) ?> <a href="farm_setup.php"><?= h(vayuma_aip_tr('aip_add_farm', $lang)) ?></a></p>
          <?php endif; ?>
          <label class="vy-aip__field" for="aip-county"><span><?= h(vayuma_aip_tr('aip_county_override', $lang)) ?></span>
            <select id="aip-county" name="county_override"<?= $invalid('county_override') ?>>
              <option value=""><?= h(vayuma_aip_tr('aip_county_none', $lang)) ?></option>
              <?php foreach (vayuma_kenya_counties_static() as $county): ?>
                <option value="<?= h($county) ?>" <?= ($prefs['county_override'] ?? '') === $county ? 'selected' : '' ?>><?= h($county) ?> · <?= h(vayuma_aip_region_label(vayuma_aip_region_for_county($county), $lang)) ?></option>
              <?php endforeach; ?>
            </select>
            <?= $err('county_override') ?>
          </label>
          <p class="vy-aip__resolved">
            <?= vayuma_aic_icon('pin', 16) ?>
            <span><strong><?= h(vayuma_fls_label(array_merge($ctx['location'], ['region_label' => vayuma_aip_region_label($ctx['location']['region_code'] ?? null, $lang)]), $lang)) ?></strong>
            <small><?= h(vayuma_aip_tr('aip_loc_no_gps', $lang)) ?></small></span>
          </p>
        </fieldset>

        <div class="vy-aip__actions">
          <button type="submit" class="vy-aip__btn" name="run_now" value="0"><?= h(vayuma_aip_tr('aip_save', $lang)) ?></button>
          <button type="submit" class="vy-aip__btn is-primary" name="run_now" value="1"><?= vayuma_aic_icon('spark', 16) ?><span><?= h(vayuma_aip_tr('aip_run_now', $lang)) ?></span></button>
        </div>
        <p class="vy-aip__status" data-aip-status role="status" aria-live="polite"></p>
      </form>

      <?= vayuma_aic_render($state) ?>

      <?php if ($history): ?>
        <section class="vy-aip__history" aria-labelledby="aip-history-h">
          <h2 id="aip-history-h"><?= h(vayuma_aip_tr('aip_history', $lang)) ?></h2>
          <?php foreach ($history as $item): ?>
            <details class="vy-aip__past">
              <summary><span><?= h($item['suggestions'][0]['title'] ?? '') ?></span><time datetime="<?= h($item['created_at']) ?>"><?= h(vayuma_aip_date_label(substr($item['created_at'], 0, 10), $lang)) ?></time></summary>
              <?= vayuma_aic_suggestion($item, $lang) ?>
            </details>
          <?php endforeach; ?>
        </section>
      <?php endif; ?>
      <script src="assets/js/ai-prefs.js?v=1" defer></script>
    </div>
  </div>
</main>
<?php require __DIR__ . '/includes/mobile_bottom_nav.php'; ?>
<?php require_once __DIR__ . '/includes/ui_simple_close.php'; ?>
