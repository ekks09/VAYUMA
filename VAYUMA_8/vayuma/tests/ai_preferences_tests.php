<?php
/**
 * VAYUMA — Farmer AI preferences, free farm weather, backend triggers and
 * acknowledged AI suggestions (CLI only).
 *
 *   php tests/ai_preferences_tests.php            # pure tests (no DB, no network)
 *   php tests/ai_preferences_tests.php --with-db  # adds read-only schema checks
 *
 * Pure phase covers: preference validation (rain 0–100, wind 1–120, cold <
 * heat), Open-Meteo normalisation (mocked payload), threshold analysis and the
 * four spray states, cache keys, location priority labels (no live GPS), the
 * AI response contract (must acknowledge preferences/location/weather), the
 * rule-based fallback with explicit acknowledgement and missing data, the
 * en/sw dictionary parity, and static guards (no geolocation in the
 * weather/AI path, idempotent migration).
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }

$withDb = in_array('--with-db', $argv, true);
$appRoot = dirname(__DIR__);
require_once $appRoot . '/lib/ai_preferences.php';
require_once $appRoot . '/lib/free_weather_service.php';
require_once $appRoot . '/lib/farm_location_service.php';
require_once $appRoot . '/lib/ai_suggestion_service.php';
require_once $appRoot . '/lib/ai_trigger_engine.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $name\n"; }
    else { $fail++; echo "  FAIL  $name\n"; }
}

echo "== Part A: preference validation ==\n";
$valid = ['preferred_lang' => 'sw', 'focus_areas' => ['spray_window', 'pest_disease'], 'rain_alert_threshold_pct' => '55',
    'wind_spray_limit_kmh' => '12.5', 'max_temp_alert_c' => '31', 'min_temp_alert_c' => '9', 'advisory_cadence' => 'twice_daily',
    'notifications_enabled' => '1', 'farm_id' => '7', 'county_override' => 'kiambu'];
[$prefs, $errors] = vayuma_aip_validate($valid, [7], 2);
check('valid input has no errors', $errors === []);
check('values are typed and kept', $prefs['rain_alert_threshold_pct'] === 55 && $prefs['wind_spray_limit_kmh'] === 12.5
    && $prefs['preferred_lang'] === 'sw' && $prefs['advisory_cadence'] === 'twice_daily' && $prefs['farm_id'] === 7);
check('county override is canonicalised and mapped to a region', $prefs['county_override'] === 'Kiambu' && $prefs['region_override'] === 'central_highlands');
[, $e] = vayuma_aip_validate(['rain_alert_threshold_pct' => '101'] + $valid, [7], 2);
check('rain 101 rejected', isset($e['rain_alert_threshold_pct']));
[, $e] = vayuma_aip_validate(['rain_alert_threshold_pct' => '0'] + $valid, [7], 2);
check('rain 0 accepted', !isset($e['rain_alert_threshold_pct']));
[, $e] = vayuma_aip_validate(['wind_spray_limit_kmh' => '0.5'] + $valid, [7], 2);
check('wind 0.5 rejected', isset($e['wind_spray_limit_kmh']));
[, $e] = vayuma_aip_validate(['wind_spray_limit_kmh' => '121'] + $valid, [7], 2);
check('wind 121 rejected', isset($e['wind_spray_limit_kmh']));
[, $e] = vayuma_aip_validate(['wind_spray_limit_kmh' => '120'] + $valid, [7], 2);
check('wind 120 accepted', !isset($e['wind_spray_limit_kmh']));
[, $e] = vayuma_aip_validate(['max_temp_alert_c' => '20', 'min_temp_alert_c' => '20'] + $valid, [7], 2);
check('min temp equal to max rejected', ($e['min_temp_alert_c'] ?? '') === 'aip_err_temp');
[, $e] = vayuma_aip_validate(['farm_id' => '8'] + $valid, [7], 2);
check('someone else\'s farm rejected', isset($e['farm_id']));
[, $e] = vayuma_aip_validate(['county_override' => 'Atlantis'] + $valid, [7], 2);
check('unknown county rejected', isset($e['county_override']));
[, $e] = vayuma_aip_validate(['focus_areas' => ['spray_window', 'astrology']] + $valid, [7], 2);
check('unknown focus area rejected', isset($e['focus_areas']));
[, $e] = vayuma_aip_validate(['preferred_lang' => 'fr'] + $valid, [7], 2);
check('unsupported advice language rejected', isset($e['preferred_lang']));

echo "\n== Part B: Kenya regions ==\n";
$regions = vayuma_aip_regions();
check('47 counties listed', count($regions['counties']) === 47);
$unmapped = array_filter($regions['counties'], static fn($code) => !isset($regions['regions'][$code]));
check('every county maps to a known region', $unmapped === []);
check('default fallback is Kiambu / Central Highlands', ($regions['default']['county'] ?? '') === 'Kiambu' && ($regions['default']['region_code'] ?? '') === 'central_highlands');
$labelsOk = true;
foreach ($regions['regions'] as $r) foreach (VAYUMA_AIP_LANGS as $l) if (empty($r['labels'][$l])) $labelsOk = false;
check('every region has en/sw labels', $labelsOk && VAYUMA_AIP_LANGS === ['en', 'sw']);

echo "\n== Part C: free weather (mocked Open-Meteo, no network) ==\n";
$today = date('Y-m-d');
$dates = [];
for ($i = 0; $i < 7; $i++) $dates[] = date('Y-m-d', strtotime("+$i day"));
$mock = ['current' => ['time' => $today . 'T09:00', 'temperature_2m' => 27.4, 'relative_humidity_2m' => 61, 'precipitation' => 0, 'weather_code' => 2, 'wind_speed_10m' => 21.3],
    'daily' => ['time' => $dates, 'weather_code' => [2, 61, 95, 3, 0, 1, 80], 'temperature_2m_max' => [27, 34.5, 26, 25, 24, 25, 26],
        'temperature_2m_min' => [14, 15, 8.5, 13, 12, 12, 13], 'precipitation_probability_max' => [20, 85, 90, 30, 10, 15, 40],
        'precipitation_sum' => [0, 12, 38, 1, 0, 0, 3], 'wind_speed_10m_max' => [22, 18, 30, 9, 8, 10, 12]]];
$n = vayuma_fws_normalise_open_meteo($mock);
check('7 forecast days normalised', count($n['days']) === 7);
check('current temperature, humidity and wind kept', $n['current']['temp_c'] == 27.4 && $n['current']['humidity_pct'] == 61 && $n['current']['wind_kmh'] == 21.3);
check('WMO 95 maps to thunder, 61 to rain', $n['days'][2]['condition'] === 'thunder' && $n['days'][1]['condition'] === 'rain');
check('malformed payload returns null (caller falls back) instead of throwing', vayuma_fws_normalise_open_meteo(['daily' => ['time' => 'x']]) === null
    && vayuma_fws_normalise_open_meteo(['daily' => ['time' => ['not-a-date']]]) === null);
$wx = ['source' => 'open_meteo_live', 'is_live' => true, 'stale' => false, 'fetched_at' => date('Y-m-d H:i:s')] + $n;
$defaults = vayuma_aip_defaults(2);
$a = vayuma_fws_analyse($wx, $defaults);
$types = array_map(static fn($x) => $x['type'] . '@' . $x['date'], $a['alerts']);
check('wind 22 km/h over a 15 km/h limit => caution_wind', $a['spray_advisory'] === 'caution_wind');
check('no fully safe spray day in the 3-day window => null', $a['spray_window'] === null);
check('heat alert from the farmer threshold (34.5 >= 32)', in_array('heat_stress@' . $dates[1], $types, true));
check('cold alert from the farmer threshold (8.5 <= 10)', in_array('cold_stress@' . $dates[2], $types, true));
check('heavy rain alert (38 mm)', in_array('heavy_rain@' . $dates[2], $types, true));
$a2 = vayuma_fws_analyse($wx, ['wind_spray_limit_kmh' => 25.0] + $defaults);
check('wind under the limit and dry => safe', $a2['spray_advisory'] === 'safe' && $a2['spray_window'] === $today);
$wet = $wx; $wet['days'][0]['rain_prob'] = 70;
check('rain chance at threshold => avoid_rain', vayuma_fws_analyse($wet, ['wind_spray_limit_kmh' => 25.0] + $defaults)['spray_advisory'] === 'avoid_rain');
check('wind and rain => avoid_wind_and_rain', vayuma_fws_analyse($wet, $defaults)['spray_advisory'] === 'avoid_wind_and_rain');
$states = [];
foreach ([[5, 10], [30, 10], [5, 90], [30, 90]] as [$w, $p]) {
    $t = $wx; $t['current']['wind_kmh'] = $w; $t['days'][0]['rain_prob'] = $p;
    $states[] = vayuma_fws_analyse($t, $defaults)['spray_advisory'];
}
check('spray advisory uses exactly the four contract states', $states === ['safe', 'caution_wind', 'avoid_rain', 'avoid_wind_and_rain']);
check('cache key format region_<code>_lat_<..>_lon_<..>', vayuma_fws_cache_key(-1.1714, 36.8356, 'central_highlands') === 'region_central_highlands_lat_neg1x17_lon_36x84');
$fb = vayuma_fws_regional_fallback('lake_basin', $today);
check('regional fallback gives 7 seasonal days without network', count($fb['days']) === 7 && $fb['days'][0]['date'] === $today);
check('fetch timeouts are 2 s connect / 4 s total', VAYUMA_FWS_CONNECT_TIMEOUT === 2 && VAYUMA_FWS_TIMEOUT === 4);

echo "\n== Part D: location labels (registered farm first, never live GPS) ==\n";
$farmLabel = vayuma_fls_label(['source' => 'farm_coordinates', 'county' => 'Nyeri', 'region_label' => 'Central Highlands'], 'en');
$fallbackLabel = vayuma_fls_label(['source' => 'default_fallback', 'county' => 'Kiambu', 'region_label' => 'Central Highlands'], 'en');
check('farm coordinates label names the county', str_contains($farmLabel, 'Nyeri'));
check('default fallback is flagged as a fallback', stripos($fallbackLabel, 'fallback') !== false);
check('labels never claim live GPS', stripos($farmLabel . $fallbackLabel, 'live gps') === false);

echo "\n== Part E: AI response contract ==\n";
$good = json_encode(['acknowledged_backend_data' => ['preferences' => 'Spray window and pests; rain 60%, wind 15 km/h.',
    'location' => 'Saved farm coordinates in Nyeri.', 'weather' => 'Open-Meteo live; caution wind.', 'crop_stages' => 'Maize vegetative, day 47.', 'missing' => 'none'],
    'suggestions' => [['title' => 'Spray early tomorrow', 'detail' => 'Wind drops below your 15 km/h limit before 9am.', 'focus' => 'spray_window', 'severity' => 'warning']],
    'notification_alert' => ['title' => 'Spray window', 'body' => 'Tomorrow morning is calmer.', 'severity' => 'warning']]);
$parsed = vayuma_ais_parse("Here you go:\n```json\n" . $good . "\n```");
check('fenced JSON with acknowledgement accepted', is_array($parsed) && count($parsed['suggestions']) === 1);
check('AI statement records what was acknowledged', is_array($parsed) && str_contains($parsed['ai_statement'], 'location:'));
$noAck = json_decode($good, true); unset($noAck['acknowledged_backend_data']['weather']);
check('reply that skips the weather acknowledgement rejected', vayuma_ais_parse(json_encode($noAck)) === null);
$noSug = json_decode($good, true); $noSug['suggestions'] = [];
check('reply without suggestions rejected', vayuma_ais_parse(json_encode($noSug)) === null);
$html = json_decode($good, true); $html['suggestions'][0]['detail'] = '<script>x</script>Wind drops below your limit early.';
$p = vayuma_ais_parse(json_encode($html));
check('markup stripped from AI text', is_array($p) && !str_contains($p['suggestions'][0]['detail'], '<'));
check('prose without JSON rejected', vayuma_ais_parse('Spray tomorrow, it will be fine.') === null);

echo "\n== Part F: rule-based fallback acknowledges backend data ==\n";
$ctx = [
    'user_id' => 2, 'generated_at' => date('c'), 'lang' => 'en',
    'subscription' => ['tier' => 'none', 'active' => false],
    'preferences' => vayuma_aip_public($defaults),
    'location' => ['source' => 'default_fallback', 'farm_id' => null, 'farm_name' => null, 'county' => 'Kiambu', 'sub_county' => null, 'ward' => null,
        'region_code' => 'central_highlands', 'region_label' => 'Central Highlands', 'lat' => -1.1714, 'lon' => 36.8356,
        'stored_coordinates' => false, 'approximate' => true, 'is_fallback' => true, 'live_gps_required' => false, 'live_gps_used' => false,
        'label' => $fallbackLabel],
    'weather' => ['source' => 'regional_fallback', 'is_live' => false, 'stale' => false, 'fetched_at' => null, 'current' => $wx['current'],
        'highlights' => array_map(static fn($d) => ['date' => $d['date'], 'condition' => $d['condition'], 't_max' => $d['t_max'], 't_min' => $d['t_min'],
            'rain_prob' => $d['rain_prob'], 'rain_mm' => $d['rain_mm'], 'wind_max' => $d['wind_max']], $wx['days'])]
        + $a + ['summary' => vayuma_fws_summary(['source' => 'regional_fallback'] + $wx, $a)],
    'crops' => [], 'active_triggers' => [],
    'missing' => ['farm', 'live_weather'], 'fallbacks' => ['location_default', 'weather_regional'],
];
$ack = vayuma_ais_ack($ctx);
check('acknowledgement lists preferences, location, weather, crops', isset($ack['preferences'], $ack['location'], $ack['weather'], $ack['crop_stages']));
check('acknowledgement states live GPS was not used', ($ack['location']['live_gps_used'] ?? null) === false);
check('acknowledgement lists missing data and fallbacks', in_array('farm', $ack['missing'], true) && in_array('weather_regional', $ack['fallbacks'], true));
$rules = vayuma_ais_rules($ctx);
check('rules produce 1–4 suggestions', count($rules) >= 1 && count($rules) <= 4);
check('rules respect the focus areas and the windy spray state', in_array('spray_window', array_column($rules, 'focus'), true));
$cands = vayuma_ate_candidates($ctx);
check('trigger candidates carry a dedupe basis', $cands !== [] && isset($cands[0]['hash_basis']));
check('context hash ignores last_check_at', vayuma_ate_context_hash($ctx)
    === vayuma_ate_context_hash(array_replace_recursive($ctx, ['preferences' => ['last_check_at' => date('Y-m-d H:i:s')]])));

echo "\n== Part G: dictionary parity (en / sw) ==\n";
$translations = [];
require $appRoot . '/includes/lang_ai_prefs.php';
$en = $translations['en'] ?? [];
check('dictionary loaded', count($en) > 100);
foreach (['sw'] as $l) {
    $missing = array_diff(array_keys($en), array_keys($translations[$l] ?? []));
    check("$l has every English key", $missing === []);
    $bad = [];
    foreach ($en as $k => $v) {
        if (!isset($translations[$l][$k])) continue;
        preg_match_all('/%(?:\d\$)?[sdf]/', $v, $m1);
        preg_match_all('/%(?:\d\$)?[sdf]/', $translations[$l][$k], $m2);
        if (count($m1[0]) !== count($m2[0])) $bad[] = $k;
    }
    check("$l placeholders match English", $bad === []);
}
check('nav label localised', isset($translations['sw']['nav:AI Preferences']));
check('no Sheng dictionary', !isset($translations['sheng']));

echo "\n== Part H: static guards ==\n";
$noGps = true;
foreach (['lib/ai_preferences.php', 'lib/farm_location_service.php', 'lib/free_weather_service.php', 'lib/ai_trigger_engine.php',
          'lib/ai_suggestion_service.php', 'includes/ai_dashboard_cards.php', 'ai_preferences.php', 'assets/js/ai-prefs.js',
          'api/ai_preferences_save.php', 'api/ai_triggers_evaluate.php', 'api/ai_suggestions_generate.php', 'api/ai_notifications_feed.php'] as $f) {
    $src = (string)@file_get_contents($appRoot . '/' . $f);
    if ($src === '' || str_contains($src, 'navigator.geolocation') || str_contains($src, 'getCurrentPosition')) { $noGps = false; echo "        ($f)\n"; }
}
check('AI/weather path never reads browser geolocation', $noGps);
$js = (string)file_get_contents($appRoot . '/assets/js/ai-prefs.js');
check('client uses relative endpoints only', !preg_match('#https?://|localhost|127\.0\.0\.1#', $js));
$sql = (string)file_get_contents($appRoot . '/database/migrations/2026_11_ai_preferences_weather_triggers.sql');
foreach (['farmer_ai_preferences', 'kenya_region_weather_cache', 'ai_notification_triggers', 'ai_suggestions_log'] as $t) {
    check("migration creates $t idempotently", str_contains($sql, "CREATE TABLE IF NOT EXISTS $t"));
}
check('migration guards ALTERs through information_schema', substr_count($sql, 'information_schema') >= 4 && !preg_match('/^\s*ALTER TABLE/m', $sql));
check('migration adds ai_alert to farm_notifications.type', str_contains($sql, "''ai_alert''"));
$css = (string)file_get_contents($appRoot . '/assets/css/ai-prefs.css');
check('styles honour prefers-reduced-motion', str_contains($css, 'prefers-reduced-motion'));
check('styles animate transform/opacity only', !preg_match('/transition:[^;]*(width|height|top|left|margin|padding|background)/', $css));

if ($withDb) {
    echo "\n== Part I: database (read-only) ==\n";
    require_once $appRoot . '/config/db.php';
    if (!isset($conn) || !$conn) { echo "  SKIP  database unavailable\n"; }
    else {
        foreach (['farmer_ai_preferences' => 'rain_alert_threshold_pct', 'kenya_region_weather_cache' => 'expires_at',
                  'ai_notification_triggers' => 'context_hash', 'ai_suggestions_log' => 'acknowledged_prefs_json'] as $t => $col) {
            try { $ok = $conn->query("SELECT $col FROM $t LIMIT 1") !== false; } catch (Throwable $e) { $ok = false; }
            check("$t.$col readable", $ok);
        }
        try { $ok = $conn->query('SELECT action_url FROM farm_notifications LIMIT 1') !== false; } catch (Throwable $e) { $ok = false; }
        check('farm_notifications.action_url readable', $ok);
        try { $ok = $conn->query('SELECT region_code FROM farm_locations LIMIT 1') !== false; } catch (Throwable $e) { $ok = false; }
        check('farm_locations.region_code readable', $ok);
    }
}

echo "\nSummary: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
