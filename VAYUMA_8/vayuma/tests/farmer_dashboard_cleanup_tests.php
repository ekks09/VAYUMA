<?php
/**
 * VAYUMA — Farmer dashboard & weather UX cleanup (CLI only, no network, no DB).
 *
 *   php tests/farmer_dashboard_cleanup_tests.php
 *
 * Covers: the canonical subscription label (trial vs payment due), the
 * "Seasonal Fallback (Live Feed Offline)" weather label and the collapsed
 * baseline, "80%" (never "80%%"), test-location tags hidden from farmers,
 * the Farm Setup Progress card, the "Today & Next 7 Days" timeline, the
 * zero-state marketplace, both VAYUMA TRIX AI Support states, Quick actions
 * (count + dedupe), en/sw parity, real links and the removed duplicates.
 * Layout polish: the farm profile card, overflow rules (min-width: 0,
 * overflow-wrap, shrinkable spec grids, nowrap actions / ratios), the section
 * order and two-column workspace, zero-date display, no setup_reminder writes
 * on dashboard load, and the farm tools links.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }

$appRoot = dirname(__DIR__);
date_default_timezone_set('UTC');
if (session_status() !== PHP_SESSION_ACTIVE) { $_SESSION = []; }
require_once $appRoot . '/includes/subscription_state.php';
require_once $appRoot . '/includes/user_menu_data.php';
require_once $appRoot . '/lib/farmer_dashboard.php';
require_once $appRoot . '/lib/today_hub.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $name\n"; }
    else { $fail++; echo "  FAIL  $name\n"; }
}
$src = static fn(string $f): string => (string)file_get_contents(dirname(__DIR__) . '/' . $f);
/** Every href in $html points to an existing PHP route (anchors/queries allowed). */
function fd_links_real(string $html, string $root): bool {
    preg_match_all('/href="([^"]*)"/', $html, $m);
    foreach ($m[1] as $href) {
        $href = html_entity_decode($href, ENT_QUOTES, 'UTF-8');
        if ($href === '' || $href[0] === '#' || str_starts_with($href, 'frontend/') || str_starts_with($href, 'assets/')) continue;
        $file = preg_replace('/[?#].*$/', '', $href);
        if (!preg_match('/^[a-z_]+\.php$/', $file) || !is_file($root . '/' . $file)) { echo "        bad link: $href\n"; return false; }
    }
    return true;
}

/* ------------------------------------------- 2.3 subscription / trial */
echo "Subscription state\n";
$now = strtotime('2026-11-30 09:00:00 UTC');
$trialEnd = date('Y-m-d H:i:s', $now + 29 * 86400 - 60);
$claimedTrial = ['status' => 'payment_due', 'has_used_trial' => 1, 'trial_ends_at' => $trialEnd, 'plan_type' => 'paid', 'trial_days' => 30];
$st = vayuma_subscription_state($claimedTrial, $now, 'en');
check('active trial reads "Free Trial (29d left)"', $st['label'] === 'Free Trial (29d left)' && $st['key'] === 'trial');
check('active trial is never payment due', $st['payment_due'] === false && $st['accessible'] === true);
check('active trial label in Kiswahili', vayuma_subscription_state($claimedTrial, $now, 'sw')['label'] === 'Jaribio la Bure (siku 29 zimebaki)');
check('trialing status with a running trial is a trial', vayuma_subscription_state(['status' => 'trialing', 'trial_ends_at' => $trialEnd], $now, 'en')['key'] === 'trial');
check('trial on its last day', vayuma_subscription_state(['status' => 'trialing', 'trial_ends_at' => date('Y-m-d H:i:s', $now + 3600)], $now, 'en')['label'] === 'Free Trial (last day)');
$ended = vayuma_subscription_state(['status' => 'trialing', 'trial_ends_at' => '2026-11-01 00:00:00'], $now, 'en');
check('an ended trial is payment due', $ended['payment_due'] === true && $ended['label'] === 'Payment due');
check('past due with grace left is a grace period, not payment due', vayuma_subscription_state(['status' => 'payment_due', 'grace_period_ends_at' => '2026-12-05 00:00:00'], $now, 'en')['key'] === 'grace');
check('elapsed grace is expired', vayuma_subscription_state(['status' => 'payment_due', 'grace_period_ends_at' => '2026-11-01 00:00:00'], $now, 'en')['key'] === 'expired');
check('never-claimed free month is offered, not billed', vayuma_subscription_state(['status' => 'payment_due', 'has_used_trial' => 0, 'plan_type' => 'paid', 'trial_days' => 30], $now, 'en')['key'] === 'trial_available');
check('genuine past-due account reads "Payment due"', vayuma_subscription_state(['status' => 'payment_due', 'has_used_trial' => 1], $now, 'en')['payment_due'] === true);
check('account menu uses the canonical label', vayuma_menu_plan($claimedTrial, $now)[0] === 'Free Trial (29d left)');
check('top menu, plan banner and profile read the canonical helper',
    str_contains($src('includes/user_menu_data.php'), 'vayuma_subscription_state(')
    && str_contains($src('includes/components/ui_kit.php'), 'vayuma_subscription_state(')
    && str_contains($src('profile.php'), 'vayuma_subscription_state'));
check('plan banner shows PAYMENT DUE only for a genuine past-due state', str_contains($src('includes/components/ui_kit.php'), "\$state['payment_due']"));

/* --------------------------------------------- 2.1 weather honesty */
echo "Weather honesty\n";
$days = [];
for ($i = 0; $i < 7; $i++) {
    $days[] = ['date' => date('Y-m-d', strtotime("2026-11-30 +$i day")), 'condition' => 'partly_cloudy', 't_max' => 23, 't_min' => 11, 'rain_prob' => 54, 'rain_mm' => 2.3, 'wind_max' => 11];
}
$loc = ['id' => 'farm', 'kind' => 'farm', 'label' => 'Kamau [Test Locations]', 'place' => 'Nyeri', 'precision' => 'county', 'approximate' => true, 'fallback' => false, 'primary' => true,
    'point' => ['lat' => -0.4, 'lon' => 36.9, 'county' => 'Nyeri', 'region_code' => 'central_highlands']];
$wxState = static fn(string $lang, array $days) => [
    'location' => $loc, 'locations' => ['items' => [$loc], 'primary' => 'farm', 'saved_ok' => true, 'saved_error' => null, 'prefs' => vayuma_aip_defaults(1)],
    'wx' => ['current' => ['temp_c' => null, 'condition' => 'unknown'], 'days' => $days, 'source' => 'regional_fallback', 'stale' => true, 'fetched_at' => null],
    'thresholds' => vayuma_td_thresholds(vayuma_aip_defaults(1)), 'lang' => $lang, 'now' => '2026-11-30 09:20',
];
$wxEn = vayuma_td_render_weather($wxState('en', $days));
$wxSw = vayuma_td_render_weather($wxState('sw', $days));
check('fallback reading is labelled "Seasonal Fallback (Live Feed Offline)"', str_contains($wxEn, 'Seasonal Fallback (Live Feed Offline)'));
check('fallback label in Kiswahili', str_contains($wxSw, html_entity_decode(vayuma_td_h(vayuma_td_tr('td_wx_src_normals', 'sw')))) && vayuma_td_tr('td_wx_src_normals', 'sw') !== vayuma_td_tr('td_wx_src_normals', 'en'));
check('identical fallback days are summarised once', substr_count($wxEn, 'Every day: about 23° / 11°') === 1);
check('no repeated per-day paragraphs for identical fallback days', substr_count($wxEn, 'td-day__note') <= 1);
check('never claims a live feed next to seasonal averages', stripos($wxEn, 'live + 7') === false && stripos($wxEn, 'Free weather') === false);
check('"80%" renders without a doubled percent sign', !str_contains($wxEn, '%%') && !str_contains($wxSw, '%%') && str_contains($wxEn, '54%'));
check('translators turn %% into % even without arguments', vayuma_td_tr('td_wx_baseline', 'en') !== '' && !str_contains(vayuma_td_tr('td_wx_baseline', 'en'), '%%'));
check('test-location tag hidden in the weather block', !str_contains($wxEn, '[Test Locations]') && !str_contains($wxSw, '[Test Locations]'));
check('display label strips test tags', vayuma_display_label('Kamau Farm [Test Locations]') === 'Kamau Farm' && vayuma_display_label('Nyeri (test)') === 'Nyeri');
check('a pure test label is detected', vayuma_is_test_label('[Test Locations]') && !vayuma_is_test_label('Kamau Farm'));
$varied = $days;
$varied[3]['rain_prob'] = 85; $varied[3]['rain_mm'] = 24;
$wxVar = vayuma_td_render_weather($wxState('en', $varied));
check('real variance in fallback days is shown as separate rows', str_contains($wxVar, 'From '));

/* ------------------------------------------- 2.4 Farm Setup Progress */
echo "Farm Setup Progress\n";
$maize = ['id' => 11, 'crop_name' => 'Maize', 'crop_category' => 'crop', 'is_primary' => 1, 'planting_date' => null];
$cows = ['id' => 12, 'crop_name' => 'Dairy cows', 'crop_category' => 'livestock', 'is_primary' => 0, 'planting_date' => null];
$setup = vayuma_fd_setup_state(['location' => true, 'crops' => [$maize, $cows], 'farm_id' => 3, 'payout' => false], 'en');
check('setup card counts 2/4 for a missing planting date and payout details', $setup['done'] === 2 && $setup['total'] === 4 && $setup['open']);
check('setup activates planting before payout', $setup['active']['key'] === 'planting' && vayuma_fd_setup_skip_keys($setup) === ['planting', 'payout']);
check('livestock never needs a planting date', count($setup['missing_planting']) === 1 && $setup['missing_planting'][0]['id'] === 11);
check('primary CTA is "Manage crops & enterprises"', $setup['primary']['label'] === 'Manage crops & enterprises' && $setup['primary']['href'] === 'crops_enterprises.php?farm_id=3');
check('crop-family steps carry no secondary CTA', $setup['secondary'] === null);
$setupHtml = vayuma_fd_render_setup($setup, 'en');
// 2026-12-22: the card is now "Farm Profile Checklist" because its steps are the
// conditions the completion gate really enforces, not four arbitrary setup screens.
check('setup strip renders once with its count', substr_count($setupHtml, 'id="fd-setup"') === 1 && str_contains($setupHtml, '2/4')
    && str_contains($setupHtml, '50%') && str_contains($setupHtml, 'Farm Profile Checklist') && !str_contains($setupHtml, 'Farm Setup Progress'));
check('setup card links are real routes', fd_links_real($setupHtml, $appRoot));
check('setup card in Kiswahili', str_contains(vayuma_fd_render_setup($setup, 'sw'), vayuma_fd_h(vayuma_fd_tr('fd_setup_title', 'sw'))) && vayuma_fd_tr('fd_setup_title', 'sw') !== 'Farm Setup Progress');
check('open setup steps are skipped by the next-step engine', vayuma_fd_setup_skip_keys($setup) === ['planting', 'payout']);
$doneFix = vayuma_fd_setup_state(['location' => true, 'crops' => [array_merge($maize, ['planting_date' => '2026-10-01', 'target_yield' => '25', 'target_yield_unit' => 'bags'])], 'farm_id' => 3, 'payout' => true], 'en');
check('a finished setup renders nothing', !$doneFix['open'] && vayuma_fd_render_setup($doneFix, 'en') === '' && vayuma_fd_setup_skip_keys($doneFix) === []);
$unknown = vayuma_fd_setup_state(['location' => null, 'crops' => [$maize], 'farm_id' => 3], 'en');
check('unknown states are left out instead of guessed', $unknown['total'] === 2 && array_column($unknown['steps'], 'key') === ['crop', 'planting']);
$loc = vayuma_fd_setup_state(['location' => false, 'crops' => [$maize], 'farm_id' => 3, 'payout' => false], 'en');
check('the active step drives the primary CTA when it is not a crop step', $loc['active']['key'] === 'location' && $loc['primary']['href'] === 'farm_edit.php?id=3#location'
    && $loc['secondary']['href'] === 'crops_enterprises.php?farm_id=3');
check('dashboard shows the setup card instead of the old repeated nudges',
    str_contains($src('farmer_dashboard.php'), 'vayuma_fd_render_setup($fdSetup')
    && !str_contains($src('farmer_dashboard.php'), 'Farm profile completeness')
    && str_contains($src('farmer_dashboard.php'), 'vayuma_fd_setup_skip_keys($fdSetup)'));

/* ----------------------------------------- 2.5 Today & Next 7 Days */
echo "Timeline\n";
$acts = [
    ['id' => 1, 'title' => 'Weed maize', 'scheduled_date' => '2026-11-28', 'effective_status' => 'overdue', 'activity_category' => 'weeding'],
    ['id' => 2, 'title' => 'Top-dress <CAN>', 'scheduled_date' => '2026-11-30', 'effective_status' => 'due_today', 'activity_category' => 'fertilizer'],
    ['id' => 3, 'title' => 'Scout for armyworm', 'scheduled_date' => '2026-12-02', 'effective_status' => 'scheduled', 'activity_category' => 'pest_control', 'farm_name' => 'Kamau [Test Locations]'],
    ['id' => 3, 'title' => 'Scout for armyworm', 'scheduled_date' => '2026-12-02', 'effective_status' => 'scheduled'],
    ['id' => 4, 'title' => 'Harvest', 'scheduled_date' => '2026-12-20', 'effective_status' => 'scheduled'],
    ['id' => 5, 'title' => 'Done task', 'scheduled_date' => '2026-12-01', 'effective_status' => 'completed'],
    ['id' => 6, 'title' => 'On the checklist', 'scheduled_date' => '2026-11-30', 'effective_status' => 'due_today'],
];
$tl = vayuma_fd_timeline(['activities' => $acts, 'today' => '2026-11-30', 'exclude_ids' => [6], 'missing_planting' => [$maize], 'planting_prompt' => true, 'farm_id' => 3], 'en');
check('timeline keeps overdue, today and the next 7 days only', count($tl['overdue']) === 1 && isset($tl['days']['2026-11-30'], $tl['days']['2026-12-02']) && !isset($tl['days']['2026-12-20']) && $tl['count'] === 3);
check('timeline drops duplicates, completed rows and checklist items', !isset($tl['days']['2026-12-01']) && count($tl['days']['2026-12-02']) === 1 && count($tl['days']['2026-11-30']) === 1);
$tlHtml = vayuma_fd_render_timeline($tl, '', 'en');
check('one "Today & Next 7 Days" timeline', substr_count($tlHtml, 'data-fd-timeline') === 1 && str_contains($tlHtml, 'Today &amp; Next 7 Days'));
check('a single "set planting date" prompt', substr_count($tlHtml, 'data-fd-planting') === 1 && str_contains($tlHtml, 'crops_enterprises.php?farm_id=3'));
check('timeline escapes titles and hides test tags', str_contains($tlHtml, 'Top-dress &lt;CAN&gt;') && !str_contains($tlHtml, '<CAN>') && !str_contains($tlHtml, '[Test Locations]'));
check('timeline links are real routes', fd_links_real($tlHtml, $appRoot));
$tlNoPrompt = vayuma_fd_timeline(['activities' => [], 'today' => '2026-11-30', 'missing_planting' => [$maize], 'planting_prompt' => false], 'en');
check('no planting prompt when the setup card already asks for it', $tlNoPrompt['planting'] === null);
$tlEmpty = vayuma_fd_render_timeline($tlNoPrompt, '<div class="dp">checklist</div>', 'sw');
check('empty week shows one plan link and embeds the checklist (sw)', str_contains($tlEmpty, 'data-fd-empty') && str_contains($tlEmpty, 'checklist') && str_contains($tlEmpty, vayuma_fd_h(vayuma_fd_tr('fd_tl_title', 'sw'))));
check('legacy day panels and the per-crop planting note are gone',
    str_contains($src('lib/farm_daily_plan.php'), "!== 'dp_crop_nodate'") && !str_contains($src('lib/farm_agro.php'), 'vy-crop-panel__note')
    && !str_contains($src('lib/farm_agro.php'), 'vy-day__temp'));
check('crop calendar has no weather hero on the dashboard', !str_contains($src('lib/farm_agro.php'), 'vayuma_agro_render') && !str_contains($src('farmer_dashboard.php'), 'vy-agro-hero'));

/* --------------------------------------------- 2.6 marketplace */
echo "Marketplace\n";
check('no listings and no requests is the zero state', vayuma_fd_market_mode(['listings' => 0, 'requests' => 0]) === 'zero');
check('listings switch the full section on', vayuma_fd_market_mode(['listings' => 2, 'requests' => 0]) === 'active' && vayuma_fd_market_mode(['listings' => 0, 'requests' => 1]) === 'active');
check('unknown counts are "unavailable"', vayuma_fd_market_mode(['listings' => null, 'requests' => null]) === 'unavailable');
$mkEn = vayuma_fd_render_market_empty('zero', 'en');
$mkSw = vayuma_fd_render_market_empty('zero', 'sw');
check('compact "No produce listed yet" with both actions', str_contains($mkEn, 'No produce listed yet') && str_contains($mkEn, 'href="add_produce.php"') && str_contains($mkEn, 'href="market_connect.php"'));
check('zero state in Kiswahili', str_contains($mkSw, vayuma_fd_h(vayuma_fd_tr('fd_mk_empty_title', 'sw'))) && vayuma_fd_tr('fd_mk_empty_title', 'sw') !== 'No produce listed yet');
check('zero state shows no category grid', !str_contains($mkEn, 'fd-cats') && !str_contains($mkEn, 'category_id='));
check('unavailable counts keep the safe message', str_contains(vayuma_fd_render_market_empty('unavailable', 'en'), 'Listing counts temporarily unavailable'));
$cats = [['id' => 1, 'name' => 'Grains', 'color_hex' => '#087d42', 'listing_count' => 3], ['id' => 2, 'name' => 'Dairy', 'color_hex' => 'red;x', 'listing_count' => 0]];
$catHtml = vayuma_fd_render_categories($cats, 'en');
check('category counts only for categories with listings', str_contains($catHtml, 'category_id=1') && !str_contains($catHtml, 'category_id=2'));
check('no category block when every count is zero', vayuma_fd_render_categories([['id' => 2, 'name' => 'Dairy', 'listing_count' => 0]], 'en') === '');

/* ----------------------------------------------- 2.7 AI support */
echo "VAYUMA TRIX AI Support\n";
$aiOn = vayuma_fd_render_ai(true, 'en');
$aiOff = vayuma_fd_render_ai(false, 'en');
check('enabled: an active launch action', str_contains($aiOn, 'data-fd-ai-launch') && str_contains($aiOn, 'href="feature_access.php?feature=ai"'));
check('disabled: "currently unavailable", no launch action', str_contains($aiOff, 'VAYUMA TRIX AI Support is currently unavailable') && !str_contains($aiOff, 'data-fd-ai-launch'));
check('both states say voice and SMS / USSD are not available yet', str_contains($aiOn, 'Voice support and SMS / USSD are not available yet') && str_contains($aiOff, 'Voice support and SMS / USSD are not available yet'));
check('both AI states in Kiswahili', str_contains(vayuma_fd_render_ai(false, 'sw'), vayuma_fd_h(vayuma_fd_tr('fd_ai_off', 'sw'))) && vayuma_fd_tr('fd_ai_off', 'sw') !== vayuma_fd_tr('fd_ai_off', 'en'));
check('the old "when enabled" copy is gone', !str_contains($src('farmer_dashboard.php'), 'Support when enabled') && !str_contains($src('includes/lang_dashboard.php'), 'Support when enabled'));
check('AI state is checked at render time', str_contains($src('farmer_dashboard.php'), '$fdAiOn = vayuma_dp_ai_available();'));

/* --------------------------------------------- 2.8 quick actions */
echo "Quick actions\n";
$taken = ['my_farms.php', 'calendar.php', 'add_produce.php', 'market_connect.php', 'weather.php', 'farm_setup.php?step=identity&intent=new', 'notifications.php', 'crops_enterprises.php?farm_id=3', 'farm_edit.php?id=3'];
$qa = vayuma_fd_quick_actions(vayuma_fd_quick_candidates(3, 'en'), $taken);
$qaHrefs = array_column($qa, 2);
check('4–6 quick actions', count($qa) >= 4 && count($qa) <= 6);
check('quick actions never repeat the hero or a card', !array_intersect($qaHrefs, $taken) && count(array_unique($qaHrefs)) === count($qaHrefs));
check('quick actions are capped at six', count(vayuma_fd_quick_actions(vayuma_fd_quick_candidates(3, 'en'), [], 20)) === 6);
check('dedupe ignores escaping', vayuma_fd_quick_actions([['x', 'A', 'farm_setup.php?step=identity&amp;intent=new']], ['farm_setup.php?step=identity&intent=new']) === []);
$qaHtml = vayuma_fd_render_quick($qa, 'en');
check('quick action links are real routes', fd_links_real($qaHtml, $appRoot));
check('quick action icons exist in the sprite', (function () use ($appRoot): bool {
    $sprite = (string)file_get_contents($appRoot . '/frontend/images/icons.svg');
    foreach (vayuma_fd_quick_candidates(3, 'en') as [$icon]) if (!str_contains($sprite, 'id="va-icon-' . $icon . '"')) return false;
    return str_contains($sprite, 'id="va-icon-marketplace"');
})());
check('quick actions in Kiswahili', str_contains(vayuma_fd_render_quick($qa, 'sw'), vayuma_fd_h(vayuma_fd_tr('fd_qa_title', 'sw'))));
check('top bar carries a compact en/sw language control', str_contains($src('includes/dashboard_topbar.php'), 'compact') && str_contains($src('includes/language.php'), 'function vayuma_language_selector(bool $compact'));
check('no Sheng option anywhere in the dashboard strings', stripos($src('includes/lang_dashboard.php'), "'sheng'") === false);

/* ------------------------------------------ layout polish & decisions */
echo "Layout polish\n";
$longName = 'Shamba la Mzee Kamau wa Kiambu Kaskazini Extraordinarily-Long-Farm-Name-Without-Spaces-1234567890';
$farm = ['id' => 3, 'farm_name' => $longName . ' <b>', 'county_name' => 'Elgeyo-Marakwet', 'location_source' => 'manual', 'farm_size' => '2.50',
    'farm_size_unit' => 'acres', 'land_tenure' => 'Family land', 'crop_count' => 4, 'primary_crop' => 'Maize'];
$farmHtml = vayuma_fd_render_farm($farm, ['farms_count' => 2], 'en');
check('farm card renders once with the four spec cells', substr_count($farmHtml, 'data-fd-farm="3"') === 1 && substr_count($farmHtml, 'class="fd-spec__cell"') === 4
    && str_contains($farmHtml, '>Location<') && str_contains($farmHtml, '>Size<') && str_contains($farmHtml, '>Tenure<') && str_contains($farmHtml, '>Enterprises<'));
check('farm card escapes the farm name and lets it wrap', str_contains($farmHtml, '&lt;b&gt;') && !str_contains($farmHtml, '<b>') && str_contains($farmHtml, 'class="fd-wrap"'));
check('farm card title/action row: shrinking text, fixed action', str_contains($farmHtml, 'class="fd-row fd-farm__head"') && str_contains($farmHtml, 'class="fd-row__text"')
    && str_contains($farmHtml, 'class="fd-row__action fd-card__more va-btn va-btn--primary va-btn--sm" href="farm.php?id=3"'));
check('farm card values are real: size, manual location, tenure, enterprises', str_contains($farmHtml, '2.5 acres') && str_contains($farmHtml, 'manual entry')
    && str_contains($farmHtml, 'Family land') && str_contains($farmHtml, '4 recorded') && str_contains($farmHtml, 'Main: Maize'));
check('farm card links are real routes', fd_links_real($farmHtml, $appRoot));
$farmTaken = vayuma_fd_render_farm($farm, ['taken' => ['crops_enterprises.php?farm_id=3']], 'en');
check('farm card never repeats a setup-card button', !str_contains($farmTaken, 'crops_enterprises.php') && str_contains($farmTaken, 'farm_edit.php?id=3'));
$bare = vayuma_fd_render_farm(['id' => 9, 'farm_name' => '', 'farm_size' => null, 'land_tenure' => null, 'crop_count' => 0], [], 'en');
check('missing farm facts read "Not set", never blank', substr_count($bare, 'Not set') === 3 && str_contains($bare, '0 recorded'));
check('farm card in Kiswahili', str_contains(vayuma_fd_render_farm($farm, [], 'sw'), 'Ardhi ya familia') && str_contains(vayuma_fd_render_farm($farm, [], 'sw'), 'Fungua shamba'));
check('no farm id renders nothing', vayuma_fd_render_farm(['farm_name' => 'x'], [], 'en') === '');
check('NULL and zero dates render as an em dash', vayuma_fd_date_display(null) === '—' && vayuma_fd_date_display('0000-00-00') === '—'
    && vayuma_fd_date_display('0000-00-00 00:00:00') === '—' && vayuma_fd_date_display('2026-02-30') === '—' && vayuma_fd_date_display('2026-10-01', 'en') === '1 Oct 2026');
$tlZero = vayuma_fd_timeline(['activities' => [['id' => 70, 'title' => 'Zero', 'scheduled_date' => '0000-00-00', 'effective_status' => 'overdue'],
    ['id' => 71, 'title' => 'Null', 'scheduled_date' => null, 'effective_status' => 'due_today']], 'today' => '2026-11-30'], 'en');
check('zero / NULL scheduled dates never reach the timeline', $tlZero['count'] === 0 && $tlZero['overdue'] === []);
$three = vayuma_fd_setup_state(['location' => true, 'crops' => [array_merge($maize, ['planting_date' => '2026-10-01'])], 'farm_id' => 3, 'payout' => false], 'en');
$threeHtml = vayuma_fd_render_setup($three, 'en');
check('setup strip shows "3 of 4 steps complete" and 75%', str_contains($threeHtml, '3 of 4 steps complete') && str_contains($threeHtml, '3/4 · 75%') && str_contains($threeHtml, 'aria-valuenow="3"'));
check('setup strip exposes four segments and one next action', substr_count($threeHtml, '<span class="fd-setup__seg') === 4 && substr_count($threeHtml, ' is-done"') === 3
    && str_contains($threeHtml, 'class="fd-setup__segs" role="progressbar"') && str_contains($threeHtml, 'data-fd-primary') && str_contains($threeHtml, 'Next step:'));
check('setup strip in Kiswahili', str_contains(vayuma_fd_render_setup($three, 'sw'), '3 kati ya 4 zimekamilika'));

$dash = $src('farmer_dashboard.php');
$fwCss = $src('frontend/css/farm-workspace.css');
$fdCss = $src('assets/css/farmer-dashboard.css');
check('spec grid: 4 shrinkable tracks, 2 on tablet / phone, 1 below 380px',
    str_contains($fwCss, '.fw-focus--grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr));') && str_contains($fwCss, 'grid-template-columns: repeat(2, minmax(0, 1fr))')
    && str_contains($fwCss, "@media (max-width: 379px) {\n    .fw-focus--grid { grid-template-columns: minmax(0, 1fr); }")
    && str_contains($fdCss, '.fd-spec { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr));') && str_contains($fdCss, ".fd-spec { grid-template-columns: minmax(0, 1fr); }"));
check('section heads: text shrinks (180px wrap basis), "Open farm" / "more" links never wrap', str_contains($fwCss, '.fw-section--head > div { flex: 1 1 0; min-width: 0; }')
    && str_contains($fwCss, '.fw-section--head .fw-more { flex-shrink: 0;') && str_contains($fdCss, '.fd-row__text { flex: 1 1 180px; min-width: 0; }')
    && str_contains($fdCss, '.fd-row__action { flex-shrink: 0; white-space: nowrap; }'));
check('long strings wrap anywhere without breaking words early', substr_count($fwCss . $fdCss, 'overflow-wrap: anywhere; word-break: normal') >= 10);
check('progress header: space-between, baseline, wrap, nowrap ratio', str_contains($fdCss, '.fd-progress__meta { display: flex; justify-content: space-between; align-items: baseline; gap: 8px; flex-wrap: wrap;')
    && str_contains($fdCss, '.fd-progress__pct { white-space: nowrap;') && str_contains($fdCss, '.fd-setup__count { flex: none; white-space: nowrap;')
    && str_contains($fwCss, '.fw-complete--top { display: flex; align-items: baseline; justify-content: space-between; gap: 8px; flex-wrap: wrap;'));
check('checklist rows: label shrinks, button stays on one line', str_contains($fdCss, '.fd-setup__label { flex: 1 1 0; min-width: 0;') && str_contains($fwCss, '.fw-checklist .is-todo a { flex-shrink: 0;')
    && str_contains($fwCss, '.fw-checklist li > span:not(.fw-dot) { flex: 1 1 0; min-width: 0;'));
check('card grids never force a 260px / 180px minimum on a 360px phone', str_contains($fwCss, 'minmax(min(100%, 260px), 1fr)') && str_contains($fwCss, 'minmax(min(100%, 180px), 1fr)')
    && !preg_match('/minmax\((260|180|150)px/', $fwCss . $fdCss));
check('two-column workspace only when the content pane is wide', str_contains($fdCss, '.fd-dash { container: fd-dash / inline-size; }')
    && str_contains($fdCss, '.fd-workspace { display: grid; grid-template-columns: minmax(0, 1fr);') && str_contains($fdCss, '@container fd-dash (min-width: 900px)')
    && str_contains($fdCss, 'grid-template-columns: minmax(0, 1.15fr) minmax(0, 1fr)'));

$pos = static fn(string $needle): int => ($p = strpos($dash, $needle)) === false ? -1 : $p;
$order = [$pos('</header>'), $pos('vayuma_fd_render_setup($fdSetup'), $pos('render_subscription_banner('), $pos('id="dash-farms"'),
    $pos('<section class="fd-zone-wx'), $pos('<section class="fd-zone-cash"'), $pos('class="vy-bento-card fd-zone-focus"'),
    $pos('id="dash-enterprises"'), $pos('vayuma_quick_drawers_render(')];
$sorted = $order; sort($sorted);
check('section order: header, setup, subscription, weather, cash, focus, crop progress, drawers', !in_array(-1, $order, true) && $order === $sorted);
check('setup strip renders once and the legacy farm snapshot is gone', substr_count($dash, 'vayuma_fd_render_setup(') === 1 && substr_count($dash, 'id="dash-farms"') === 1
    && !str_contains($dash, 'vayuma_fd_render_farm($selectedFarm') && !str_contains($dash, 'fd-farmpair'));
$aiFirst = strpos($dash, '<?= $fdAiHtml ?>');
$aiLast = strrpos($dash, '<?= $fdAiHtml ?>');
check('AI status cards cover the pre-workspace states; the workspace uses the single floating launcher', substr_count($dash, 'vayuma_fd_render_ai(') === 1 && substr_count($dash, '<?= $fdAiHtml ?>') === 2
    && $aiFirst !== false && $aiLast < $pos('id="dash-farms"')
    && str_contains($dash, '$hideRecsFab = true;') && str_contains($dash, "require __DIR__ . '/includes/recommendations_drawer.php';"));
check('dashboard crop dates go through the zero-date guard', str_contains($dash, "vayuma_fd_valid_date(\$c['planting_date'] ?? null)")
    && !str_contains($dash, "date('j M Y', strtotime("));

// 2.3 #1 — no setup_reminder written by loading the dashboard (header bell or its poll)
$ncSrc = $src('lib/notification_center.php');
check('dashboard turns off setup-reminder pushes before the header renders', ($p1 = strpos($dash, "\$GLOBALS['vayumaNcSetupPush'] = false;")) !== false && $p1 < strpos($dash, "require_once __DIR__ . '/includes/ui_simple.php';"));
check('setup sync never pushes when the page has its own setup card', str_contains($ncSrc, "\$mayPush = (\$GLOBALS['vayumaNcSetupPush'] ?? true) !== false;")
    && str_contains($ncSrc, 'if ($next === null || !$mayPush) return $result;') && strpos($ncSrc, '!$mayPush) return $result;') < strpos($ncSrc, "'setup_reminder',\n"));
check('bell poll carries the no-push flag to the API', str_contains($src('includes/notification_bell.php'), "'setupPush' => (\$GLOBALS['vayumaNcSetupPush'] ?? true) !== false")
    && str_contains($src('assets/js/notification-center.js'), "cfg.setupPush === false ? { setup_push: '0' } : null")
    && str_contains($src('api/notification_center.php'), "if ((\$_POST['setup_push'] ?? '') === '0') \$GLOBALS['vayumaNcSetupPush'] = false;"));
require_once $appRoot . '/lib/notification_center.php';
$GLOBALS['vayumaNcSetupPush'] = false;
$fakeConn = (new ReflectionClass('mysqli'))->newInstanceWithoutConstructor();
$sync = vayuma_nc_setup_sync($fakeConn, 7, 'farmer', false, ['setup' => 0]);
check('with no open reminder the sync touches nothing at all', $sync === ['checked' => false, 'pushed' => null, 'resolved' => 0]);
unset($GLOBALS['vayumaNcSetupPush']);

// 2.3 #2 — advisory tools live in the sidebar (dashboard_shell test 57)
check('sidebar links climate, soil, farming score and crop opportunities', str_contains($dash, "'Climate Guidance' => 'climate.php'") && str_contains($dash, "'Soil Analysis' => 'soil_analysis.php'")
    && str_contains($dash, "'Farming Score' => 'farming_score.php'") && str_contains($dash, "'Crop Opportunities' => 'crop_opportunities.php'")
    && is_file($appRoot . '/climate.php') && is_file($appRoot . '/soil_analysis.php') && is_file($appRoot . '/farming_score.php') && is_file($appRoot . '/crop_opportunities.php'));
check('farming score is described as a profile estimate (en / sw)', str_contains($src('farming_score.php'), 'profile, not a field measurement') && str_contains($src('farming_score.php'), 'si kipimo cha shambani'));
check('dashboard body carries no secondary tools nav', !str_contains($dash, '<nav class="fd-tools"'));

/* ------------------------------------------------ parity & rules */
echo "Strings, links and rules\n";
$dict = vayuma_fd_dict();
$en = array_keys($dict['en'] ?? []); $sw = array_keys($dict['sw'] ?? []);
sort($en); sort($sw);
check('en and sw dashboard strings match', $en !== [] && $en === $sw);
preg_match_all("/vayuma_fd_tr\\('([a-z0-9_]+)'/", $src('lib/farmer_dashboard.php') . $src('farmer_dashboard.php'), $used);
$missing = array_diff(array_filter(array_unique($used[1]), static fn($k) => !str_ends_with($k, '_')), $en);
foreach (['overdue', 'due_today', 'due_soon', 'scheduled', 'rescheduled'] as $status) if (!in_array('fd_tl_status_' . $status, $en, true)) $missing[] = 'fd_tl_status_' . $status;
check('every vayuma_fd_tr key exists', $missing === [] || (print('        missing: ' . implode(', ', $missing) . "\n")) && false);
$placeholders = static fn(string $s): array => (preg_match_all('/%(?:\d+\$)?[sd]/', $s, $m) ? $m[0] : []);
$mismatch = [];
foreach ($dict['en'] as $k => $v) if (isset($dict['sw'][$k]) && $placeholders($v) !== $placeholders($dict['sw'][$k])) $mismatch[] = $k;
check('en and sw placeholders match', $mismatch === [] || (print('        mismatch: ' . implode(', ', $mismatch) . "\n")) && false);
$lib = $src('lib/farmer_dashboard.php');
check('dashboard cards never write or call AI', !preg_match('/\b(INSERT|UPDATE|DELETE)\b/', $lib) && !str_contains($lib, 'farm_notifications') && !str_contains($lib, '->prepare(') && !preg_match('/nvidia|curl_/i', $lib));
check('next-step engine stays deterministic', !preg_match('/nvidia|curl_init|vayuma_ai_chat/i', $src('lib/next_steps.php')));
check('next-step planting count excludes livestock', str_contains($src('lib/next_steps.php'), 'NOT REGEXP "livestock|poultry|dairy'));
$dash = $src('farmer_dashboard.php');
check('removed duplicates stay removed',
    !str_contains($dash, 'Weather for planning') && !str_contains($dash, 'm-weather--v2') && !str_contains($dash, 'vayuma_aic_render(')
    && !str_contains($dash, 'id="dash-weather"') && !str_contains($dash, 'navigator.geolocation') && !str_contains($dash, 'Support when enabled'));
check('one farm-weather block with one spray advisory', substr_count($dash, '<section class="fd-zone-wx') === 1 && substr_count($dash, 'fd-zone-wx__advice-label') === 1
    && !str_contains($dash, 'vayuma_td_render_hub(') && vayuma_fd_tr('fd_weather_spray', 'en') === 'Spray advisory');
check('no "live + 7 days" claim left in the app strings',
    stripos($src('includes/lang_ai_prefs.php') . $src('includes/lang_today.php') . $src('includes/lang_dashboard.php'), 'live + 7') === false);
check('every dashboard card fails safely', substr_count($dash, 'catch (Throwable $e)') >= 8);
foreach (['add_produce.php', 'market_connect.php', 'crops_enterprises.php', 'calendar.php', 'feature_access.php', 'help_support.php', 'subscription.php', 'profile_setup.php', 'farm_edit.php', 'seller_orders.php', 'my_produce.php', 'services.php', 'intelligence.php', 'ai_preferences.php'] as $route) {
    if (!is_file($appRoot . '/' . $route)) check("route $route exists", false);
}
check('dashboard routes exist', true);

echo "\nResult: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
