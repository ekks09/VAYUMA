<?php
/**
 * VAYUMA — Next steps engine, AI-card fallback, English/Kiswahili only and
 * the join screen (CLI only, no database).
 *
 *   php tests/next_steps_tests.php
 *
 * Covers: deterministic step ranking per role (farmer, buyer, consumer,
 * transport, researcher, extension, cooperative, finance and the other
 * stakeholders), context rules (weather-conflicted tasks from the forecast
 * caches, harvest-ready unlisted crops, planting in 7–14 days), unknown state
 * never producing a step, NULL/0000-00-00 dates, Nairobi dates, the three-step
 * cap applied after snoozing and de-duplication, the 24-hour "Later" control
 * (never for urgent steps), en/sw strings, real links and anchors for every
 * step, deep links read safely by the target pages, crop → calendar chaining,
 * safe rendering (card and compact strip), the in-memory signal queries
 * (scoped to the member, a failing query skipped), no notifications from the
 * engine, dashboard and sub-page wiring, the rule-based fallback of the AI
 * suggestion endpoints, Sheng retired everywhere, and the join screen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }

$appRoot = dirname(__DIR__);
if (session_status() !== PHP_SESSION_ACTIVE) { $_SESSION = []; }
ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'); // skipped-signal logs are expected here
require_once $appRoot . '/lib/next_steps.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $name\n"; }
    else { $fail++; echo "  FAIL  $name\n"; }
}
$src = static fn(string $f): string => (string)file_get_contents(dirname(__DIR__) . '/' . $f);
$keys = static fn(array $steps): array => array_map(static fn($s) => $s['key'], $steps);

echo "== Part A: farmer ranking ==\n";
$newFarmer = ['requests' => 0, 'overdue' => 0, 'today' => 0, 'tasks' => 0, 'profile' => 0, 'access' => false, 'farms' => 0, 'crops' => 0, 'undated' => 0, 'places' => 0, 'listings' => 0];
check('new farmer: profile, access, then farm registration', $keys(vayuma_ns_build('farmer', $newFarmer)) === ['profile', 'access', 'farm']);
$busy = ['requests' => 2, 'overdue' => 1, 'today' => 3, 'tasks' => 9, 'profile' => 1, 'access' => true, 'farms' => 1, 'crops' => 2, 'undated' => 1, 'places' => 0, 'listings' => 0];
$steps = vayuma_ns_build('farmer', $busy);
check('buyers waiting come first, then overdue work, then today', array_slice($keys($steps), 0, 3) === ['requests', 'overdue', 'today']);
check('counts are in the titles (plural)', $steps[0]['title'] === 'Reply to 2 produce requests' && $steps[2]['title'] === '3 farm tasks are due today');
check('singular titles', vayuma_ns_build('farmer', ['overdue' => 1])[0]['title'] === '1 farm task is overdue');
check('urgent tone for waiting buyers and overdue tasks', $steps[0]['tone'] === 'urgent' && $steps[1]['tone'] === 'urgent' && $steps[2]['tone'] === 'action');
check('planting-date step explains how many crops are affected', ($p = array_values(array_filter($steps, static fn($s) => $s['key'] === 'planting'))[0] ?? null) !== null
    && str_contains($p['body'], '1 crop has no planting date'));
check('weather step deep-links the places sheet', in_array('weather', $keys($steps), true) && // 2026-12-22 (one journey): a farmer with no location is a farmer mid-setup, so the
    // weather step hands them to wizard step 1, which owns name/size/unit/location.
    // (With a farm already on file the GPS-only signal deep-links farm_edit.php#gpsCardSection
    // instead — see lib/next_steps.php.)
    array_values(array_filter($steps, static fn($s) => $s['key'] === 'weather'))[0]['url'] === 'setup_wizard.php?step=1');
check('calendar step only when the farm has crops but no tasks', !in_array('calendar', $keys($steps), true)
    && in_array('calendar', $keys(vayuma_ns_build('farmer', ['farms' => 1, 'crops' => 1, 'tasks' => 0])), true)
    && !in_array('calendar', $keys(vayuma_ns_build('farmer', ['farms' => 1, 'crops' => 0, 'tasks' => 0])), true));
check('crop step only once a farm exists', !in_array('crop', $keys(vayuma_ns_build('farmer', $newFarmer)), true)
    && in_array('crop', $keys(vayuma_ns_build('farmer', ['farms' => 1, 'crops' => 0])), true));
$done = ['requests' => 0, 'overdue' => 0, 'today' => 0, 'tasks' => 4, 'profile' => 1, 'access' => true, 'farms' => 1, 'crops' => 2, 'undated' => 0, 'places' => 1, 'listings' => 1];
check('fully set-up farmer with nothing due: no steps at all', vayuma_ns_build('farmer', $done) === []);

echo "\n== Part B: unknown state, cap, de-duplication ==\n";
$unknown = array_fill_keys(array_keys($newFarmer), null);
check('unknown (failed) signals never produce a step', vayuma_ns_build('farmer', $unknown) === [] && vayuma_ns_build('buyer', []) === [] && vayuma_ns_build('cooperative', []) === []);
$pick = vayuma_ns_pick($steps);
check('at most one primary + two follow-ups', $pick['primary']['key'] === 'requests' && count($pick['more']) === 2 && VAYUMA_NS_MAX === 3);
check('cap cannot be raised by callers', count(vayuma_ns_pick($steps, 10)['more']) === 2);
check('empty pick has no primary', vayuma_ns_pick([])['primary'] === null && vayuma_ns_pick([])['more'] === []);
check('checklist steps are skipped while the checklist is open', array_intersect($keys(vayuma_ns_build('farmer', $newFarmer, 'en', VAYUMA_NS_CHECKLIST_KEYS)), VAYUMA_NS_CHECKLIST_KEYS) === []);
check('skip removes exactly the named steps', $keys(vayuma_ns_build('farmer', $newFarmer, 'en', ['farm'])) === ['profile', 'access']);

echo "\n== Part C: buyers, consumers, other stakeholders ==\n";
check('buyer: accepted orders first', $keys(vayuma_ns_build('buyer', ['accepted' => 1, 'access' => false, 'saved' => 0, 'orders' => 1])) === ['accepted', 'access', 'save']);
check('consumer uses the buyer workflow', $keys(vayuma_ns_build('consumer', ['accepted' => 0, 'access' => true, 'saved' => 0, 'orders' => 0])) === ['save', 'request']);
check('buyer access step has buyer copy', vayuma_ns_build('buyer', ['access' => false])[0]['body'] === 'Unlock marketplace requests and saved produce.');
check('stakeholder: pending offer requests, then first offer', $keys(vayuma_ns_build('input_supplier', ['offer_requests' => 3, 'offers' => 0])) === ['offer_requests', 'offer']);
check('stakeholder with offers and no requests: nothing to do', vayuma_ns_build('retailer', ['offer_requests' => 0, 'offers' => 2]) === []);

echo "\n== Part D: language ==\n";
$sw = vayuma_ns_build('farmer', $busy, 'sw');
check('Kiswahili titles', $sw[0]['title'] === 'Jibu maombi 2 ya mazao' && $sw[0]['cta'] === 'Fungua maombi');
check('unsupported language falls back to English', vayuma_ns_build('farmer', $busy, 'sheng')[0]['title'] === 'Reply to 2 produce requests');
$dict = vayuma_ns_dict();
check('English and Kiswahili only', array_keys($dict) === ['en', 'sw']);
check('same keys in both languages', array_keys($dict['en']) === array_keys($dict['sw']));
$ph = true;
foreach ($dict['en'] as $k => $v) if (substr_count($v, '%d') !== substr_count($dict['sw'][$k], '%d')) { $ph = false; echo "    sw:$k\n"; }
check('placeholders match', $ph);

echo "\n== Part E: every step links to a real page ==\n";
$all = array_merge(
    vayuma_ns_build('farmer', ['requests' => 1, 'overdue' => 1, 'today' => 1, 'tasks' => 0, 'profile' => 0, 'access' => false, 'farms' => 1, 'crops' => 1, 'undated' => 1, 'places' => 0, 'listings' => 0]),
    vayuma_ns_build('farmer', $newFarmer),
    vayuma_ns_build('farmer', ['farms' => 1, 'crops' => 0]),
    vayuma_ns_build('buyer', ['accepted' => 1, 'access' => false, 'saved' => 0, 'orders' => 0]),
    vayuma_ns_build('cooperative', ['offer_requests' => 1, 'offers' => 0])
);
$seen = [];
foreach ($all as $s) $seen[$s['key']] = $s['url'];
check('first ' . count($seen) . ' step kinds covered', count($seen) === 16);
$missingPages = [];
foreach ($seen as $k => $url) {
    $page = preg_replace('/[?#].*$/', '', $url);
    if (!preg_match('/^[a-z_]+\.php$/', $page) || !is_file($appRoot . '/' . $page)) $missingPages[] = "$k:$url";
}
check('every link is a relative page that exists' . ($missingPages ? ' (' . implode(', ', $missingPages) . ')' : ''), $missingPages === []);
check('calendar deep link targets the generate section', str_contains($src('calendar.php'), 'id="fc-enterprises-h"') && $seen['calendar'] === 'calendar.php?focus=plan#fc-enterprises-h');
check('places deep link is handled by the hub script', str_contains($src('assets/js/today-hub.js'), "location.hash === '#td-locs'"));
check('exchange manage view exists', str_contains($src('stakeholder_offers.php'), '"manage"') && $seen['offer'] === 'stakeholder_offers.php?view=manage');

echo "\n== Part F: rendering ==\n";
check('nothing to do renders nothing', vayuma_ns_render(['primary' => null, 'more' => []]) === '');
$html = vayuma_ns_render($pick + ['lang' => 'en']);
check('one primary call to action + two follow-up links', substr_count($html, 'class="vy-ns__cta"') === 1 && substr_count($html, 'class="vy-ns__link') === 2);
check('primary is a real link with its label', str_contains($html, 'href="seller_orders.php"') && str_contains($html, 'Open requests'));
check('urgent styling on the primary', str_contains($html, 'vy-ns__main is-urgent'));
check('accessible landmark + heading', str_contains($html, 'aria-label="Next steps in VAYUMA"') && str_contains($html, '<h2 class="vy-ns__title">'));
check('no inline script, no inline handlers (one external script)', !preg_match('/<script(?![^>]*\ssrc=)/', $html) && substr_count($html, '<script src="assets/js/next-steps.js?v=1" defer></script>') === 1 && !preg_match('/\son[a-z]+=/i', $html));
check('styles printed once per page', substr_count($html . vayuma_ns_render($pick + ['lang' => 'en']), '<style>') === 1);
$evil = vayuma_ns_render(['primary' => ['key' => 'x', 'tone' => 'action', 'title' => '<b>x</b>', 'body' => '"><img>', 'cta' => 'Go', 'url' => 'a.php?x="y"'], 'more' => []]);
check('text and links are escaped', !str_contains($evil, '<b>x</b>') && !str_contains($evil, '"><img>') && str_contains($evil, 'a.php?x=&quot;y&quot;'));
check('Kiswahili heading', str_contains(vayuma_ns_render(vayuma_ns_pick($sw) + ['lang' => 'sw']), 'Hatua yako inayofuata'));
check('44px tap targets and tabular figures', str_contains($src('lib/next_steps.php'), 'min-height: 44px') && str_contains($src('lib/next_steps.php'), 'tabular-nums'));

echo "\n== Part G: signals from the database (in-memory) ==\n";
final class NsFakeResult { private int $i = 0; public function __construct(private array $rows) {} public function fetch_assoc(): ?array { return $this->rows[$this->i++] ?? null; } }
final class NsFakeStmt {
    private array $vals = [];
    public function __construct(private NsFakeConn $c, private string $sql) {}
    public function bind_param(string $types, ...$vals): bool { $this->vals = $vals; return true; }
    public function execute(): bool { $this->c->log[] = [$this->sql, $this->vals]; return true; }
    public function get_result(): NsFakeResult { $a = $this->c->answer($this->sql); return new NsFakeResult(is_array($a) ? $a : [['n' => $a]]); }
    public function close(): bool { return true; }
}
final class NsFakeConn {
    public array $log = [];
    public function __construct(private array $answers, private string $broken = '') {}
    public function prepare(string $sql) {
        if ($this->broken !== '' && str_contains($sql, $this->broken)) throw new RuntimeException("Table '{$this->broken}' doesn't exist");
        return new NsFakeStmt($this, $sql);
    }
    public function answer(string $sql): int|array {
        foreach ($this->answers as $needle => $n) if (str_contains($sql, $needle)) return $n;
        return 0;
    }
}
$conn = new NsFakeConn([
    'seller_id = ? AND status = "pending"' => 1, 'status = "overdue"' => 0, 'scheduled_date = ?' => 2,
    'FROM farm_calendar_activities WHERE user_id = ?\'' => 5, 'farmer_profiles' => 1, 'FROM farms WHERE' => 1,
    'fc.planting_date IS NULL' => 0, 'FROM farm_crops' => 3, 'user_weather_locations' => 1, 'produce_listings' => 0,
]);
$ns = vayuma_ns_steps($conn, 42, 'farmer', ['lang' => 'en']);
check('farmer signals → produce request first, today second', $ns['primary']['key'] === 'requests' && ($ns['more'][0]['key'] ?? '') === 'today');
check('every member-data query is scoped to the member', $conn->log !== [] && count(array_filter($conn->log, static fn($q) => !in_array(42, $q[1], true) && !preg_match('/FROM (weather_cache|kenya_region_weather_cache)\b/', $q[0]))) === 0);
check('plan state unknown without a real connection → no access step', !in_array('access', $keys(array_merge([$ns['primary']], $ns['more'])), true));
$broken = new NsFakeConn(['seller_id' => 4, 'farmer_profiles' => 1, 'FROM farms WHERE' => 1, 'FROM farm_crops' => 1], 'orders');
$nb = vayuma_ns_steps($broken, 42, 'farmer', ['lang' => 'en']);
check('a failing query is skipped (no orders step), the rest still works', $nb['primary'] !== null && !in_array('requests', $keys(array_merge([$nb['primary']], $nb['more'])), true));
check('signed-out member gets nothing', vayuma_ns_steps($conn, 0, 'farmer')['primary'] === null);
check('overdue/today use Nairobi dates', VAYUMA_NS_TZ === 'Africa/Nairobi' && str_contains($src('lib/next_steps.php'), 'new DateTimeZone(VAYUMA_NS_TZ)'));

echo "\n== Part H: calm by design ==\n";
$engine = $src('lib/next_steps.php');
// The recommendation engine must stay read-only. The same file also carries the
// persistence layer for Later/snooze (user_step_states) and unfinished-work signals
// (user_behavior_signals), which legitimately write — they are excluded by name here,
// and no part of the module may notify, mail or call out.
$engineReadOnly = preg_replace('/function vayuma_ns_(?:db_action|behavior_record)\b[^{]*\{[\s\S]*?\n\}\n/', '', $engine);
check('the engine never writes or notifies', !preg_match('/\b(INSERT|UPDATE|DELETE)\b/', $engineReadOnly) && !str_contains($engineReadOnly, 'farm_notifications')
    && !str_contains($engine, 'vayuma_notify') && !str_contains($engine, 'mail(') && !str_contains($engine, 'curl_'));
check('no AI call in the engine', !str_contains($engine, 'nvidia') && !str_contains($engine, 'vayuma_ais_'));

echo "\n== Part I: dashboards ==\n";
$fd = $src('farmer_dashboard.php');
check('farmer dashboard renders next steps after the checklist', strpos($fd, 'vayuma_ns_render(vayuma_ns_steps($conn, $userId, \'farmer\'') > strpos($fd, 'vayuma_activation_checklist_render($vayumaActivation[\'steps\'])'));
check('farmer dashboard skips checklist steps and the farm step (own empty state)', str_contains($fd, "array_merge(['farm'], \$vayumaChecklistOpen ? VAYUMA_NS_CHECKLIST_KEYS : [])"));
check('farmer dashboard loads the engine', str_contains($fd, "require_once __DIR__ . '/lib/next_steps.php';"));
foreach (['buyer_dashboard.php' => 'buyer', 'consumer_dashboard.php' => 'consumer'] as $page => $role) {
    $p = $src($page);
    check("$page renders $role next steps without repeating the checklist", str_contains($p, "vayuma_ns_steps(\$conn, (int)\$user_id, '$role'") && str_contains($p, 'VAYUMA_NS_CHECKLIST_KEYS'));
}
$core = $src('stakeholder_dashboard_core.php');
check('stakeholder dashboards reuse their counts (no extra queries), with Later and the cap', str_contains($core, "vayuma_ns_from_signals(\$expected_role, ['offer_requests' => \$counts['requests'], 'offers' => \$counts['offers']])"));

echo "\n== Part J: AI suggestions never dead-end ==\n";
foreach (['api/ai_suggestions_generate.php', 'api/ai_triggers_evaluate.php'] as $api) {
    $a = $src($api);
    check("$api falls back to rule-based advice before any 503", strpos($a, 'vayuma_aic_fallback_state(') !== false && strpos($a, 'vayuma_aic_fallback_state(') < strpos($a, 'vayuma_aip_json(503')
        && str_contains($a, "'degraded' => true"));
}
$cards = $src('includes/ai_dashboard_cards.php');
check('fallback uses cached weather and rules only', (bool)preg_match("/function vayuma_aic_fallback_state[\\s\\S]*?'network' => false[\\s\\S]*?'use_ai' => false/", $cards));

echo "\n== Part K: English and Kiswahili only ==\n";
$lang = $src('includes/language.php');
check('supported languages are en and sw', str_contains($lang, "\$supported_languages = ['en', 'sw'];") || str_contains($lang, "\$supported_languages=['en','sw']"));
$sheng = [];
foreach (['includes/language.php', 'includes/lang_ai_prefs.php', 'includes/lang_today.php', 'includes/lang_notifications.php', 'includes/lang_farm.php', 'includes/lang_ui.php', 'config/kenya_regions.php', 'frontend/js/ai-chat.js'] as $f) {
    if (preg_match("/['\"]sheng['\"]\\s*=>|\\bsheng\\s*:\\s*\\{|language_sheng|aip_lang_sheng/i", $src($f))) $sheng[] = $f;
}
check('no Sheng dictionaries or options left' . ($sheng ? ' (' . implode(', ', $sheng) . ')' : ''), $sheng === []);
check('a stored Sheng choice reads as Kiswahili', str_contains($src('lib/ai_preferences.php'), "'sheng'") && str_contains($lang, "'sheng'"));
check('onboarding records accept en/sw only', str_contains($src('includes/onboarding_policy.php'), "'en', 'sw'") || str_contains($src('includes/onboarding_policy.php'), "['en', 'sw']"));

echo "\n== Part L: join screen ==\n";
$join = $src('join.php');
check('claim-account card links to account claiming', str_contains($join, 'href="claim_account.php"') && str_contains($join, "t('join_new_cta')"));
check('sign-in card: "Already have an account?" → "Proceed to Login"', str_contains($join, 'href="login.php"') && str_contains($join, "\$jnH('join_have_account')") && str_contains($join, "\$jnH('join_proceed_login')"));
check('copy exists in both languages', substr_count($lang, "'join_have_account' =>") === 2 && substr_count($lang, "'join_proceed_login' =>") === 2
    && str_contains($lang, "'join_have_account' => 'Already have an account?'") && str_contains($lang, "'join_proceed_login' => 'Proceed to Login'"));
check('retired join keys are gone', !str_contains($lang, "'join_existing_title'") && !str_contains($lang, "'join_existing_cta'") && !str_contains($join, 'join_existing_title'));
check('installed-app welcome uses the same wording', str_contains($src('pwa_welcome.php'), "t('join_have_account')") && str_contains($src('pwa_welcome.php'), "t('join_proceed_login')"));
check('join cards keep 44px targets and safe areas', str_contains($join, 'min-height: 44px') || str_contains($join, 'min-height:44px'));

echo "\n== Part M: dates (Nairobi, NULL and zero dates) ==\n";
check('late evening UTC is already tomorrow in Nairobi', vayuma_ns_today('2026-11-30 22:30:00 UTC') === '2026-12-01' && vayuma_ns_today('2026-11-30 20:59:00 UTC') === '2026-11-30');
check('NULL, empty, 0000-00-00 and junk dates are missing', vayuma_ns_date(null) === null && vayuma_ns_date('') === null && vayuma_ns_date('0000-00-00') === null
    && vayuma_ns_date('0000-00-00 00:00:00') === null && vayuma_ns_date('2026-02-30') === null && vayuma_ns_date('soon') === null && vayuma_ns_date(20261130) === null);
check('real dates and datetimes are read', vayuma_ns_date('2026-11-30') === '2026-11-30' && vayuma_ns_date('2026-11-30 08:00:00') === '2026-11-30');
check('day maths across months', vayuma_ns_days('2026-11-30', '2026-12-07') === 7 && vayuma_ns_days('2026-12-07', '2026-11-30') === -7 && vayuma_ns_add_days('2026-11-30', 14) === '2026-12-14');
check('undated-crop count treats zero dates as missing', str_contains($src('lib/next_steps.php'), 'fc.planting_date < "1900-01-01"'));

echo "\n== Part N: weather-conflicted tasks (cache only) ==\n";
check('spraying, foliar, top-dressing and harvest tasks are weather-sensitive (en + sw)', vayuma_ns_weather_sensitive('pest_disease', 'Scout') && vayuma_ns_weather_sensitive('general', 'Foliar feed tomatoes')
    && vayuma_ns_weather_sensitive('fertilisation', 'Top-dress maize with CAN') && vayuma_ns_weather_sensitive('harvest', 'x') && vayuma_ns_weather_sensitive('', 'Nyunyizia dawa')
    && !vayuma_ns_weather_sensitive('irrigation', 'Water seedlings') && !vayuma_ns_weather_sensitive('planting', 'Plant beans'));
$omJson = ['daily' => ['time' => ['2026-11-30', '2026-12-01'], 'precipitation_probability_max' => [75, 10], 'wind_speed_10m_max' => [9, 22]]];
$fwsJson = ['days' => [['date' => '2026-11-30', 'rain_prob' => 20, 'wind_max' => 22.4]]];
check('reads raw Open-Meteo cache payloads', vayuma_ns_weather_day($omJson, '2026-11-30') === ['rain_prob' => 75.0, 'wind' => 9.0] && vayuma_ns_weather_day($omJson, '2026-12-02') === null);
check('reads normalised Today-hub cache payloads', vayuma_ns_weather_day($fwsJson, '2026-11-30') === ['rain_prob' => 20.0, 'wind' => 22.4]);
check('rain at 60% or more, wind above 15 km/h', vayuma_ns_weather_reason(['rain_prob' => 60.0, 'wind' => 5.0]) === 'rain' && vayuma_ns_weather_reason(['rain_prob' => 59.0, 'wind' => 15.0]) === null
    && vayuma_ns_weather_reason(['rain_prob' => 10.0, 'wind' => 15.1]) === 'wind' && vayuma_ns_weather_reason(['rain_prob' => null, 'wind' => null]) === null && vayuma_ns_weather_reason(null) === null);
$today = '2026-11-30';
$sprayTask = ['id' => 1, 'farm_id' => 7, 'crop_id' => 3, 'activity_category' => 'pest_disease', 'title' => 'Spray against fall armyworm', 'scheduled_date' => $today];
$plantTask = ['id' => 2, 'farm_id' => 7, 'crop_id' => 9, 'activity_category' => 'planting', 'title' => 'Plant beans', 'scheduled_date' => '2026-12-09'];
$fresh = date('Y-m-d H:i:s');
$farmWx = new NsFakeConn([
    'SELECT fl.farm_id' => [['farm_id' => 7, 'latitude' => '-0.4200', 'longitude' => '36.9500']],
    'FROM user_weather_locations WHERE user_id = ? ORDER BY' => [],
    'FROM weather_cache' => [['payload' => json_encode($omJson), 'fetched_at' => $fresh]],
]);
$wc = vayuma_ns_weather_conflict($farmWx, 42, [$sprayTask, $plantTask], $today);
check('rain on the farm cache flags today\'s spraying task', ($wc['count'] ?? 0) === 1 && $wc['reason'] === 'rain' && $wc['rain_prob'] === 75.0 && $wc['farm_id'] === 7);
check('the farm cache key matches lib/weather_service.php', (bool)array_filter($farmWx->log, static fn($q) => str_contains($q[0], 'FROM weather_cache') && $q[1] === ['open-meteo:' . md5(round(-0.42, 2) . ',' . round(36.95, 2))]));
$hubWx = new NsFakeConn([
    'SELECT fl.farm_id' => [],
    'FROM user_weather_locations WHERE user_id = ? ORDER BY' => [['latitude' => '-1.2921', 'longitude' => '36.8219']],
    'FROM weather_cache' => [],
    'FROM kenya_region_weather_cache' => [['payload_json' => json_encode($fwsJson), 'fetched_at' => $fresh]],
]);
$wc2 = vayuma_ns_weather_conflict($hubWx, 42, [$sprayTask], $today);
check('wind from the Today-hub cache at the saved place flags it too', ($wc2['count'] ?? 0) === 1 && $wc2['reason'] === 'wind');
$noCache = new NsFakeConn(['SELECT fl.farm_id' => [['farm_id' => 7, 'latitude' => '-0.42', 'longitude' => '36.95']], 'FROM weather_cache' => [], 'FROM kenya_region_weather_cache' => [], 'FROM user_weather_locations WHERE user_id = ? ORDER BY' => []]);
check('no cached forecast → unknown (no step), never a network call', vayuma_ns_weather_conflict($noCache, 42, [$sprayTask], $today) === null
    && !preg_match('/curl_|file_get_contents\s*\(\s*[\'"]https?|fsockopen|vayuma_fws_get|vayuma_weather_forecast\(/', $src('lib/next_steps.php')));
$stale = new NsFakeConn(['SELECT fl.farm_id' => [['farm_id' => 7, 'latitude' => '-0.42', 'longitude' => '36.95']], 'FROM weather_cache' => [['payload' => json_encode($omJson), 'fetched_at' => date('Y-m-d H:i:s', time() - 3 * 86400)]], 'FROM kenya_region_weather_cache' => [], 'FROM user_weather_locations WHERE user_id = ? ORDER BY' => []]);
check('a forecast older than 36 hours is not trusted', vayuma_ns_weather_conflict($stale, 42, [$sprayTask], $today) === null);
check('no weather-sensitive task today → zero, without reading any forecast', vayuma_ns_weather_conflict($noCache, 42, [$plantTask], $today) === ['count' => 0]);
check('active farm filter ignores other farms', vayuma_ns_weather_conflict($farmWx, 42, [$sprayTask], $today, 8) === ['count' => 0]);
$dry = new NsFakeConn(['SELECT fl.farm_id' => [['farm_id' => 7, 'latitude' => '-0.42', 'longitude' => '36.95']], 'FROM weather_cache' => [['payload' => json_encode(['daily' => ['time' => [$today], 'precipitation_probability_max' => [20], 'wind_speed_10m_max' => [8]]]), 'fetched_at' => $fresh]], 'FROM user_weather_locations WHERE user_id = ? ORDER BY' => []]);
check('a calm dry day → zero conflicts', vayuma_ns_weather_conflict($dry, 42, [$sprayTask], $today) === ['count' => 0]);

echo "\n== Part O: harvest window and planting soon ==\n";
$cropsRows = [
    ['id' => 3, 'farm_id' => 7, 'crop_name' => 'Maize', 'crop_category' => 'crop', 'production_type' => 'seasonal', 'planting_date' => '2026-08-01'],
    ['id' => 4, 'farm_id' => 7, 'crop_name' => 'Kale', 'crop_category' => 'crop', 'production_type' => 'seasonal', 'planting_date' => '2026-11-01'],
    ['id' => 5, 'farm_id' => 7, 'crop_name' => 'Coffee', 'crop_category' => 'crop', 'production_type' => 'perennial', 'planting_date' => null],
    ['id' => 6, 'farm_id' => 7, 'crop_name' => 'Dairy cattle', 'crop_category' => 'livestock', 'production_type' => 'livestock', 'planting_date' => '2026-01-01'],
    ['id' => 8, 'farm_id' => 7, 'crop_name' => 'Beans', 'crop_category' => 'crop', 'production_type' => 'seasonal', 'planting_date' => '0000-00-00'],
    ['id' => 9, 'farm_id' => 7, 'crop_name' => 'Tomato', 'crop_category' => 'crop', 'production_type' => 'seasonal', 'planting_date' => '2026-12-08'],
];
check('crop cycles: seasonal days; perennials and livestock have none', vayuma_ns_crop_cycle('Maize', 'crop') === 120 && vayuma_ns_crop_cycle('French beans', 'crop') === 60
    && vayuma_ns_crop_cycle('Coffee', 'crop') === null && vayuma_ns_crop_cycle('Tea', 'crop', 'seasonal') === null && vayuma_ns_crop_cycle('Dairy cattle', 'livestock') === null && vayuma_ns_crop_cycle('Okra', 'crop', 'perennial') === null);
$ready = vayuma_ns_harvest_ready($cropsRows, [], $today);
check('maize planted 1 Aug is in its harvest window on 30 Nov; kale is not; zero dates skipped', count($ready) === 1 && $ready[0]['id'] === 3 && $ready[0]['name'] === 'Maize' && $ready[0]['day'] === 122);
check('an available listing for the crop removes it', vayuma_ns_harvest_ready($cropsRows, ['Dry maize (90 kg bags)'], $today) === []);
check('window edges: from 88% of the cycle to 30 days past it', count(vayuma_ns_harvest_ready([['id' => 1, 'crop_name' => 'Maize', 'planting_date' => vayuma_ns_add_days($today, -105)]], [], $today)) === 1
    && vayuma_ns_harvest_ready([['id' => 1, 'crop_name' => 'Maize', 'planting_date' => vayuma_ns_add_days($today, -104)]], [], $today) === []
    && count(vayuma_ns_harvest_ready([['id' => 1, 'crop_name' => 'Maize', 'planting_date' => vayuma_ns_add_days($today, -149)]], [], $today)) === 1
    && vayuma_ns_harvest_ready([['id' => 1, 'crop_name' => 'Maize', 'planting_date' => vayuma_ns_add_days($today, -150)]], [], $today) === []);
check('planting 7 to 14 days ahead (crop date or planting task, counted once per crop)', vayuma_ns_planting_soon($cropsRows, [$plantTask, $plantTask + ['crop_id' => 9]], $today) === 1
    && vayuma_ns_planting_soon([['id' => 1, 'planting_date' => vayuma_ns_add_days($today, 6)], ['id' => 2, 'planting_date' => vayuma_ns_add_days($today, 15)]], [], $today) === 0
    && vayuma_ns_planting_soon([['id' => 1, 'planting_date' => vayuma_ns_add_days($today, 7)], ['id' => 2, 'planting_date' => vayuma_ns_add_days($today, 14)]], [], $today) === 2);
check('planting tasks need a planting category or a planting title', vayuma_ns_planting_soon([], [['id' => 5, 'activity_category' => 'pest_disease', 'title' => 'Plant protection spray', 'scheduled_date' => '2026-12-09']], $today) === 0
    && vayuma_ns_planting_soon([], [['id' => 5, 'activity_category' => 'general', 'title' => 'Sow carrots', 'scheduled_date' => '2026-12-09']], $today) === 1);

echo "\n== Part P: full farmer rule order ==\n";
$full = ['requests' => 1, 'weather_conflict' => ['count' => 1, 'reason' => 'rain', 'rain_prob' => 75.0, 'wind' => 9.0], 'overdue' => 2,
    'harvest_ready' => [['id' => 3, 'farm_id' => 7, 'name' => 'Maize', 'day' => 122]], 'planting_soon' => 1, 'today' => 3, 'tasks' => 5,
    'profile' => 0, 'access' => false, 'farms' => 1, 'crops' => 2, 'undated' => 1, 'places' => 0, 'listings' => 0];
$fs = vayuma_ns_build('farmer', $full, 'en', [], $today);
check('requests → weather clash → overdue → harvest → inputs → today → setup', $keys($fs) === ['requests', 'weather_task', 'overdue', 'harvest', 'inputs', 'today', 'profile', 'access', 'planting', 'weather']);
$byKey = [];
foreach ($fs as $st) $byKey[$st['key']] = $st;
check('weather clash: urgent, explains the rain chance, opens today in the calendar', $byKey['weather_task']['urgent'] === true && $byKey['weather_task']['title'] === '1 task today clashes with the weather'
    && str_contains($byKey['weather_task']['detail'], 'Rain chance is 75%') && $byKey['weather_task']['url'] === 'calendar.php?view=day&date=2026-11-30&focus=weather#fc-weather-h');
check('wind clash explains the wind', str_contains(vayuma_ns_build('farmer', ['weather_conflict' => ['count' => 2, 'reason' => 'wind', 'rain_prob' => 5.0, 'wind' => 22.4]], 'en', [], $today)[0]['detail'], 'Wind reaches 22 km/h'));
check('overdue opens the overdue filter', $byKey['overdue']['url'] === 'calendar.php?filter=overdue#fc-overdue-h');
check('harvest names the crop and preselects it in the listing form', $byKey['harvest']['title'] === 'Maize is ready to harvest' && $byKey['harvest']['url'] === 'add_produce.php?crop=3' && $byKey['harvest']['urgent'] === false);
check('several ready crops are counted', vayuma_ns_build('farmer', ['harvest_ready' => [['id' => 3, 'name' => 'Maize'], ['id' => 4, 'name' => 'Beans']]])[0]['title'] === '2 crops are ready to harvest');
check('the generic listing step gives way to the harvest step', !isset($byKey['listing']) && in_array('listing', $keys(vayuma_ns_build('farmer', ['harvest_ready' => [], 'crops' => 1, 'listings' => 0, 'tasks' => 1])), true));
check('inputs open verified input suppliers', $byKey['inputs']['url'] === 'stakeholder_directory.php?role=input_supplier' && $byKey['inputs']['title'] === '1 crop is due for planting soon');
check('today opens today\'s day view', $byKey['today']['url'] === 'calendar.php?view=day&date=2026-11-30&focus=today#fc-day');
check('today is dropped when every task today is the weather clash', !in_array('today', $keys(vayuma_ns_build('farmer', ['today' => 1, 'weather_conflict' => ['count' => 1, 'reason' => 'rain', 'rain_prob' => 80.0, 'wind' => 3.0]], 'en', [], $today)), true));
check('crop step deep-links the crop question', vayuma_ns_build('farmer', ['farms' => 1, 'crops' => 0])[0]['url'] === 'crops_enterprises.php?add=1');
check('unknown context signals add nothing', vayuma_ns_build('farmer', ['weather_conflict' => null, 'harvest_ready' => null, 'planting_soon' => null]) === []
    && vayuma_ns_build('farmer', ['weather_conflict' => ['count' => 0]]) === [] && vayuma_ns_build('farmer', ['weather_conflict' => ['count' => 3, 'reason' => 'hail']]) === []);
$fx = new NsFakeConn([
    'scheduled_date BETWEEN' => [$sprayTask, $plantTask],
    'SELECT fl.farm_id' => [['farm_id' => 7, 'latitude' => '-0.4200', 'longitude' => '36.9500']],
    'FROM user_weather_locations WHERE user_id = ? ORDER BY' => [],
    'FROM weather_cache' => [['payload' => json_encode($omJson), 'fetched_at' => $fresh]],
    'fc.crop_category' => $cropsRows,
    'SELECT produce_name' => [],
    'seller_id = ? AND status = "pending"' => 0, 'status = "overdue"' => 1, 'scheduled_date = ?' => 1, 'farmer_profiles' => 1,
    'FROM farms WHERE' => 1, 'fc.planting_date IS NULL' => 0, 'FROM farm_crops' => 6, 'user_weather_locations' => 1, 'produce_listings' => 2,
]);
$nx = vayuma_get_next_steps($fx, 42, 'farmer', ['lang' => 'en', 'today' => $today, 'snoozed_keys' => []]);
check('from the database: weather clash first, then overdue, then harvest (cap of 3)', $keys($nx) === ['weather_task', 'overdue', 'harvest']);
check('flat list carries key, tier, title, detail, cta and url', $nx[0]['tier'] === 'primary' && $nx[1]['tier'] === 'secondary' && $nx[2]['tier'] === 'secondary'
    && count(array_filter($nx, static fn($st) => isset($st['key'], $st['title'], $st['detail'], $st['cta'], $st['url']))) === 3);
$sig = vayuma_ns_signals($fx, 42, 'farmer', ['today' => $today]);
check('signals: planting in 7–14 days counted from crops and tasks', $sig['planting_soon'] === 1 && ($sig['harvest_ready'][0]['name'] ?? '') === 'Maize');
check('every member query is scoped (weather caches are shared, by location)', count(array_filter($fx->log, static fn($q) => !in_array(42, $q[1], true) && !preg_match('/FROM (weather_cache|kenya_region_weather_cache)\b/', $q[0]))) === 0);

echo "\n== Part Q: transport, researcher, extension, cooperative, finance ==\n";
check('transport: waiting jobs first (urgent), then profile', $keys(vayuma_ns_build('transport_provider', ['jobs' => 2, 'deliveries' => 1, 'profile' => 0])) === ['jobs', 'role_profile']
    && vayuma_ns_build('transport_provider', ['jobs' => 2])[0]['url'] === 'transport_deliveries.php' && vayuma_ns_build('transport_provider', ['jobs' => 2])[0]['urgent'] === true);
check('transport: deliveries in progress when no job waits', $keys(vayuma_ns_build('transport_provider', ['jobs' => 0, 'deliveries' => 1, 'profile' => 1])) === ['deliveries']
    && vayuma_ns_build('transport_provider', ['profile' => 0])[0]['url'] === 'transport_profile.php');
check('researcher: pending requests, then profile', $keys(vayuma_ns_build('researcher', ['offer_requests' => 1, 'profile' => 0])) === ['offer_requests', 'role_profile']
    && vayuma_ns_build('researcher', ['profile' => 0])[0]['url'] === 'researcher_profile.php');
check('extension: support requests (urgent), visits due, profile', $keys(vayuma_ns_build('extension_officer', ['support' => 1, 'visits' => 2, 'profile' => 0])) === ['support', 'visits', 'role_profile']
    && vayuma_ns_build('extension_officer', ['support' => 1])[0]['url'] === 'agricultural_support_requests.php?view=received'
    && vayuma_ns_build('extension_officer', ['visits' => 1])[0]['url'] === 'extension_visits.php' && vayuma_ns_build('extension_officer', ['visits' => 2])[0]['title'] === '2 field visits are due');
check('cooperative: requests, profile, first offer', $keys(vayuma_ns_build('cooperative', ['offer_requests' => 1, 'profile' => 0, 'offers' => 0])) === ['offer_requests', 'role_profile', 'offer']
    && vayuma_ns_build('cooperative', ['profile' => 0])[0]['url'] === 'cooperative_profile.php');
check('finance (financial_institution, alias finance): profile → finance_profile.php', vayuma_ns_build('financial_institution', ['profile' => 0])[0]['url'] === 'finance_profile.php'
    && $keys(vayuma_ns_build('finance', ['offer_requests' => 2, 'profile' => 0, 'offers' => 0])) === ['offer_requests', 'role_profile', 'offer']);
check('all set up with nothing waiting: nothing for any of the five roles', vayuma_ns_build('transport_provider', ['jobs' => 0, 'deliveries' => 0, 'profile' => 1]) === []
    && vayuma_ns_build('researcher', ['offer_requests' => 0, 'profile' => 1]) === [] && vayuma_ns_build('extension_officer', ['support' => 0, 'visits' => 0, 'profile' => 1]) === []
    && vayuma_ns_build('cooperative', ['offer_requests' => 0, 'profile' => 1, 'offers' => 1]) === [] && vayuma_ns_build('financial_institution', ['offer_requests' => 0, 'profile' => 1, 'offers' => 3]) === []);
check('staff/admin and unknown roles get nothing', vayuma_ns_build('admin', ['offers' => 0, 'profile' => 0]) === [] && vayuma_ns_signals(new NsFakeConn([]), 42, 'super_admin') === []);
$roleConn = new NsFakeConn(['FROM transport_profiles' => 0, 'status = "requested"' => 3, 'FROM extension_support_requests' => 1, 'FROM extension_field_visits' => 2, 'FROM financial_profiles' => 0]);
check('transport signals from delivery_requests + transport_profiles', vayuma_ns_signals($roleConn, 42, 'transport_provider') === ['profile' => 0, 'jobs' => 3, 'deliveries' => 0]);
check('extension signals from support requests, planned visits and the profile', vayuma_ns_signals($roleConn, 42, 'extension_officer', ['today' => $today]) === ['profile' => 0, 'support' => 1, 'visits' => 2]
    && (bool)array_filter($roleConn->log, static fn($q) => str_contains($q[0], 'FROM extension_field_visits') && $q[1] === [42, '2026-12-01']));
check('finance signals read financial_profiles', vayuma_ns_signals($roleConn, 42, 'financial_institution')['profile'] === 0);
$roleSteps = array_merge(
    vayuma_ns_build('transport_provider', ['jobs' => 1, 'profile' => 0]), vayuma_ns_build('transport_provider', ['deliveries' => 1]),
    vayuma_ns_build('researcher', ['offer_requests' => 1, 'profile' => 0]), vayuma_ns_build('extension_officer', ['support' => 1, 'visits' => 1, 'profile' => 0]),
    vayuma_ns_build('cooperative', ['profile' => 0]), vayuma_ns_build('financial_institution', ['profile' => 0])
);
foreach ($roleSteps as $st) $seen[$st['key'] . '@' . $st['url']] = $st['url'];
foreach (array_merge($fs, vayuma_ns_build('farmer', ['farms' => 1, 'crops' => 0]), vayuma_ns_build('farmer', ['crops' => 1, 'tasks' => 0])) as $st) $seen[$st['key'] . '@' . $st['url']] = $st['url'];
$kinds = array_unique(array_map(static fn($k) => explode('@', $k)[0], array_keys($seen)));
check('all ' . count($kinds) . ' step kinds covered', count($kinds) === 24);
$bad = [];
// 2026-12-22 (one journey): setup links now point at setup_wizard.php, and the crop
// question at crops_enterprises.php. Both pages read these parameters — the allowlist
// below only documents that fact, the check still greps each target for $_GET['…'].
$reads = ['calendar.php' => ['view', 'date', 'focus', 'filter', 'farm', 'crop'], 'farm_setup.php' => ['step', 'start', 'intent', 'farm_id'], 'add_produce.php' => ['crop'],
    'setup_wizard.php' => ['step', 'start'], 'crops_enterprises.php' => ['add', 'farm_id'], 'farm_edit.php' => ['id'],
    'stakeholder_directory.php' => ['role'], 'stakeholder_offers.php' => ['view'], 'agricultural_support_requests.php' => ['view']];
foreach ($seen as $k => $url) {
    $page = vayuma_ns_page($url);
    if (!preg_match('/^[a-z_]+\.php$/', $page) || !is_file($appRoot . '/' . $page)) { $bad[] = "$k (no page)"; continue; }
    parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
    foreach (array_keys($q) as $param) {
        if (!in_array($param, $reads[$page] ?? [], true) || !preg_match('/\$_GET\[[\'"]' . preg_quote($param, '/') . '[\'"]\]/', $src($page))) $bad[] = "$k (?$param unread)";
    }
    $hash = (string)parse_url($url, PHP_URL_FRAGMENT);
    if ($hash !== '' && $hash !== 'td-locs' && !str_contains($src($page), 'id="' . $hash . '"')) $bad[] = "$k (#$hash missing)";
}
check('every link: real page, parameters the page reads, anchors that exist' . ($bad ? ' (' . implode(', ', $bad) . ')' : ''), $bad === []);
foreach (['transport_dashboard.php' => 'transport_provider', 'researcher_dashboard.php' => 'researcher', 'extension_dashboard.php' => 'extension_officer',
    'cooperative_dashboard.php' => 'cooperative', 'finance_dashboard.php' => 'financial_institution'] as $page => $role) {
    $p = $src($page);
    check("$page renders $role next steps after the plan banner", str_contains($p, "vayuma_ns_render(vayuma_ns_steps(\$conn, (int)\$_SESSION['user_id'], '$role'))")
        && strpos($p, 'vayuma_ns_render(') > strpos($p, 'render_subscription_banner(') && strpos($p, 'vayuma_ns_render(') < strpos($p, 'vayuma_stat_grid('));
}

echo "\n== Part R: Later (24 h), cap after snooze and de-duplication ==\n";
check('urgent steps are never snoozable', array_intersect(vayuma_ns_snoozable_keys(), ['requests', 'weather_task', 'overdue', 'accepted', 'offer_requests', 'jobs', 'support']) === []);
$tsNow = 1800000000;
check('parse keeps valid, unexpired keys at most 24 h ahead', vayuma_ns_snooze_parse('profile:' . ($tsNow + 3600) . ',requests:' . ($tsNow + 3600) . ',crop:' . ($tsNow - 1) . ',weather:' . ($tsNow + 9 * 86400) . ',<x>:1,listing:abc', $tsNow) === ['profile' => $tsNow + 3600]);
check('serialize round-trips', vayuma_ns_snooze_parse(vayuma_ns_snooze_serialize(['profile' => $tsNow + 60, 'listing' => $tsNow + 120]), $tsNow) === ['profile' => $tsNow + 60, 'listing' => $tsNow + 120]);
$_SESSION = [];
check('store hides a step for exactly 24 hours (session)', vayuma_ns_snooze_store('profile', $tsNow) === $tsNow + 86400 && ($_SESSION['vy_ns_later']['profile'] ?? 0) === $tsNow + 86400
    && vayuma_ns_snoozed($tsNow + 60) === ['profile'] && vayuma_ns_snoozed($tsNow + 86401) === []);
check('store refuses urgent and unknown keys', vayuma_ns_snooze_store('requests', $tsNow) === 0 && vayuma_ns_snooze_store('<script>', $tsNow) === 0);
$_COOKIE[VAYUMA_NS_SNOOZE_COOKIE] = 'listing:' . (time() + 600);
check('the cookie is read too', in_array('listing', vayuma_ns_snoozed(), true));
unset($_COOKIE[VAYUMA_NS_SNOOZE_COOKIE]);
$_SESSION = [];
$fin = vayuma_ns_finish($fs, ['snoozed_keys' => ['requests', 'harvest', 'inputs']]);
check('snoozing never hides urgent steps', in_array('requests', $keys($fin), true) && !in_array('harvest', $keys($fin), true) && !in_array('inputs', $keys($fin), true));
$cap = vayuma_ns_from_signals(null, 'farmer', $full, ['lang' => 'en', 'today' => $today, 'snoozed_keys' => [], 'skip' => ['requests', 'overdue']]);
check('the cap is applied after skipping: three useful steps remain', $cap['primary']['key'] === 'weather_task' && $keys($cap['more']) === ['harvest', 'inputs']);
$cap2 = vayuma_ns_from_signals(null, 'farmer', $full, ['lang' => 'en', 'today' => $today, 'snoozed_keys' => ['harvest', 'inputs', 'today']]);
check('…and after snoozing', $keys(array_merge([$cap2['primary']], $cap2['more'])) === ['requests', 'weather_task', 'overdue']);
check('getting_started_keys is the same as skip', $keys(vayuma_ns_finish($fs, ['getting_started_keys' => VAYUMA_NS_CHECKLIST_KEYS])) === $keys(vayuma_ns_finish($fs, ['skip' => VAYUMA_NS_CHECKLIST_KEYS])));
check('current_page drops steps that open this page', array_filter(vayuma_ns_finish($fs, ['current_page' => 'calendar.php']), static fn($st) => vayuma_ns_page($st['url']) === 'calendar.php') === []
    && in_array('requests', $keys(vayuma_ns_finish($fs, ['current_page' => 'calendar.php'])), true));
check('two steps with the same link are shown once', count(vayuma_ns_finish([['key' => 'a', 'url' => 'x.php', 'urgent' => false], ['key' => 'b', 'url' => 'x.php', 'urgent' => false]])) === 1);
check('zero steps → render nothing', vayuma_ns_render(vayuma_ns_from_signals(null, 'farmer', $done, ['lang' => 'en', 'snoozed_keys' => []])) === ''
    && vayuma_ns_render(vayuma_ns_from_signals(null, 'farmer', $full, ['lang' => 'en', 'snoozed_keys' => [], 'skip' => array_column($fs, 'key')]), ['compact' => true]) === '');
$_SESSION = ['vayuma_csrf_token' => 'tok123'];
$laterHtml = vayuma_ns_render(vayuma_ns_pick(vayuma_ns_build('farmer', ['profile' => 0, 'requests' => 1, 'farms' => 0])) + ['lang' => 'en'], ['return' => 'farmer_dashboard.php?farm_id=3']);
check('Later appears on non-urgent steps only', substr_count($laterHtml, 'data-ns-later') === 2 && str_contains($laterHtml, 'name="key" value="profile"') && str_contains($laterHtml, 'name="key" value="farm"')
    && !str_contains($laterHtml, 'name="key" value="requests"'));
check('Later posts with CSRF to the allowlisted endpoint and comes back to this page', str_contains($laterHtml, 'action="api/next_steps_later.php"') && str_contains($laterHtml, 'name="csrf_token" value="tok123"')
    && str_contains($laterHtml, 'name="return" value="farmer_dashboard.php?farm_id=3"') && str_contains($laterHtml, 'aria-label="Hide this step for 24 hours: Complete your farm profile"'));
check('Later in Kiswahili', str_contains(vayuma_ns_render(vayuma_ns_pick(vayuma_ns_build('farmer', ['profile' => 0], 'sw')) + ['lang' => 'sw']), '>Baadaye</button>'));
$_SESSION = [];
check('no CSRF token → no Later control', !str_contains(vayuma_ns_render(vayuma_ns_pick(vayuma_ns_build('farmer', ['profile' => 0])) + ['lang' => 'en']), 'data-ns-later'));
check('return paths stay on this site and on real pages', vayuma_ns_safe_return('/farmer_dashboard.php?farm_id=3&x=<b>') === 'farmer_dashboard.php?farm_id=3'
    && vayuma_ns_safe_return('https://evil.example/calendar.php') === 'dashboard.php' && vayuma_ns_safe_return('//evil.example/calendar.php') === 'dashboard.php'
    && vayuma_ns_safe_return('../config/db.php') === 'dashboard.php' && vayuma_ns_safe_return('nope.php') === 'dashboard.php' && vayuma_ns_safe_return('') === 'dashboard.php');
$api = $src('api/next_steps_later.php');
check('Later endpoint: session, POST only, CSRF, allowlisted key, safe redirect, no database writes', str_contains($api, 'session_start();') && str_contains($api, "!== 'POST'")
    && str_contains($api, 'vayuma_csrf_valid()') && str_contains($api, 'vayuma_ns_snooze_store($key)') && str_contains($api, 'vayuma_ns_safe_return(') && str_contains($api, ', 303)')
    && !preg_match('/\b(INSERT|UPDATE|DELETE)\b|farm_notifications|\$conn/', $api));
check('Later endpoint is reachable (api/.htaccess allowlist)', (bool)preg_match('/<FilesMatch "\^\([^)]*\bnext_steps_later\b[^)]*\)/', $src('api/.htaccess')));
$js = $src('assets/js/next-steps.js');
check('Later script: fetch with JSON, falls back to a normal post, reloads when the main step goes', str_contains($js, "form[data-ns-later]") && str_contains($js, "Accept: 'application/json'")
    && str_contains($js, 'form.submit()') && str_contains($js, 'window.location.reload()') && !str_contains($js, 'innerHTML'));

echo "\n== Part S: compact strip on sub-pages ==\n";
$strip = vayuma_ns_render(vayuma_ns_pick($fs) + ['lang' => 'en'], ['compact' => true]);
check('strip: one line, primary step only, urgent styling', str_contains($strip, 'data-next-steps="strip"') && substr_count($strip, 'class="vy-ns__cta"') === 1 && !str_contains($strip, 'vy-ns__list')
    && str_contains($strip, 'vy-ns--strip is-urgent') && str_contains($strip, 'Reply to 1 produce request'));
check('strip in Kiswahili', str_contains(vayuma_ns_render(vayuma_ns_pick(vayuma_ns_build('farmer', $full, 'sw', [], $today)) + ['lang' => 'sw'], ['compact' => true]), 'Hatua inayofuata'));
$cal = $src('calendar.php');
check('calendar shows the strip without calendar steps', str_contains($cal, "vayuma_ns_steps(\$conn, \$userId, 'farmer', ['current_page' => 'calendar.php'") && str_contains($cal, "['compact' => true]"));
check('calendar reads focus/filter from a fixed allowlist and never echoes them', str_contains($cal, "in_array(\$_GET['focus'] ?? '', ['today', 'weather', 'plan'], true)") && str_contains($cal, "(\$_GET['filter'] ?? '') === 'overdue'")
    && !preg_match('/\becho\b[^;]*\$_GET\[[\'"](focus|filter)/', $cal) && !preg_match('/<\?=[^?]*\$_GET\[[\'"](focus|filter)/', $cal));
check('calendar highlights the focused section', substr_count($cal, '$focusClass(') === 4 && str_contains($cal, '.fc-panel.is-focus'));
$fsPage = $src('farm_setup.php');
check('farm setup shows the strip; inside the wizard only urgent steps', str_contains($fsPage, "'current_page' => 'farm_setup.php'") && str_contains($fsPage, "'skip' => \$step === 'welcome' ? [] : vayuma_ns_snoozable_keys()"));
check('farm setup: ?step=crop opens the crop question (#add-crop)', str_contains($fsPage, "if (\$step === 'crop') \$step = 'baseline';") && str_contains($fsPage, 'id="add-crop"'));
$mk = $src('market_connect.php');
check('marketplace shows the strip for signed-in members', str_contains($mk, "vayuma_ns_steps(\$conn, \$currentUserId, \$currentRole, ['current_page' => 'market_connect.php'])") && str_contains($mk, '$currentUserId > 0'));

echo "\n== Part T: chaining (farm → crop → calendar) and safe deep links ==\n";
// 2026-12-22: the legacy saves build their redirect through farm_setup_return(), which
// is the only place that knows whether this session is adding a second farm (intent).
check('saving the farm location goes straight to the crop question', str_contains($src('auth/save_farm_step.php'), "farm_setup_return('baseline', \$farmId, '&saved=1#add-crop')") && str_contains($src('auth/save_farm_step.php'), "\$href = '../farm_setup.php?step='"));
$uc = $src('auth/update_farm_crops.php');
check('a crop saved with a date generates its calendar and queues the calendar link', str_contains($uc, 'vayuma_schedule_generate(') && str_contains($uc, "if (\$pd !== null || \$ed !== null) {")
    && substr_count($uc, "\$_SESSION['crops_next'] = ") === 2);
$ce = $src('crops_enterprises.php');
check('crops page offers one tap to the calendar for an owned farm', str_contains($ce, "in_array((int)(\$cropsNext['farm_id'] ?? 0), \$ownedIds, true)") && str_contains($ce, "'view' => 'agenda'")
    && str_contains($ce, 'data-crops-next') && str_contains($ce, "htmlspecialchars(\$cropsNextUrl, ENT_QUOTES, 'UTF-8')") && str_contains($ce, 'id="add-crop"'));
$ap = $src('add_produce.php');
check('listing form preselects the crop from the member\'s own records (digits only, escaped)', str_contains($ap, "ctype_digit(\$_GET['crop'])") && str_contains($ap, 'WHERE fc.id = ? AND f.user_id = ?')
    && str_contains($ap, "value=\"<?= htmlspecialchars(\$prefillProduceName, ENT_QUOTES, 'UTF-8') ?>\""));
check('input-supplier filter is allowlisted on the directory', (bool)preg_match("/\\\$allowed=\[[^\]]*'input_supplier'/", $src('stakeholder_directory.php')));

echo "\n== Part U: Kiswahili for the new steps ==\n";
$swAll = vayuma_ns_build('farmer', $full, 'sw', [], $today);
$swBy = [];
foreach ($swAll as $st) $swBy[$st['key']] = $st;
check('weather, harvest and inputs in Kiswahili', $swBy['weather_task']['title'] === 'Kazi 1 ya leo inagongana na hali ya hewa' && str_contains($swBy['weather_task']['detail'], 'Uwezekano wa mvua ni 75%')
    && $swBy['harvest']['title'] === 'Maize iko tayari kuvunwa' && $swBy['inputs']['cta'] === 'Tafuta pembejeo');
check('role steps in Kiswahili', vayuma_ns_build('transport_provider', ['jobs' => 3], 'sw')[0]['title'] === 'Kazi 3 za usafirishaji zinasubiri'
    && vayuma_ns_build('extension_officer', ['profile' => 0], 'sw')[0]['title'] === 'Kamilisha wasifu wako');
$phs = true;
foreach ($dict['en'] as $k => $v) if (substr_count($v, '%s') !== substr_count($dict['sw'][$k], '%s') || substr_count($v, '%%') !== substr_count($dict['sw'][$k], '%%')) { $phs = false; echo "    sw:$k\n"; }
check('%s and %% placeholders match too', $phs);

echo "\nSummary: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
