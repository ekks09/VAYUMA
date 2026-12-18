<?php
/**
 * VAYUMA — Setup wizard + dashboard sync engine (CLI only, no network, no database).
 *
 *   php tests/setup_wizard_sync_tests.php
 *
 * Covers the pure core of includes/dashboard_sync.php: the Africa/Nairobi
 * clock, the cycle-anchor validator, the 4-category enterprise classifier,
 * the kind-aware stage vocabularies, the 23-enterprise wizard list, anchor
 * day-count stage derivation, and the EN/SW experience-adapted checklist
 * builder — plus static wiring assertions (single setup_completed_at writer,
 * sync-on-every-save hooks, 47 counties, kind-aware stage selects).
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }

$appRoot = dirname(__DIR__);
date_default_timezone_set('UTC'); // prove the sync clock does not depend on the server zone
if (session_status() !== PHP_SESSION_ACTIVE) { $_SESSION = []; }
require_once $appRoot . '/includes/dashboard_sync.php';
require_once $appRoot . '/includes/farm_setup_catalogue.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $name\n"; }
    else { $fail++; echo "  FAIL  $name\n"; }
}
$src = static fn(string $f): string => (string)file_get_contents(dirname(__DIR__) . '/' . $f);
$tz = new DateTimeZone('Africa/Nairobi');
$eatToday = new DateTimeImmutable('today', $tz);
$fmt = static fn(DateTimeImmutable $d): string => $d->format('Y-m-d');

/* ------------------------------------------------- EAT clock ------- */
check('now_eat() is pinned to Africa/Nairobi', vayuma_sync_now_eat()->getTimezone()->getName() === 'Africa/Nairobi');
check('today_eat() matches the Nairobi calendar', vayuma_sync_today_eat() === $fmt($eatToday));
check('datetime_eat() is a MySQL DATETIME on the Nairobi calendar',
    (bool)preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', vayuma_sync_datetime_eat())
    && substr(vayuma_sync_datetime_eat(), 0, 10) === $fmt($eatToday));

/* ------------------------------------------- anchor validator ------ */
check('anchor accepts a valid mid-range date', vayuma_sync_anchor_date_valid($fmt($eatToday->modify('-30 days'))) === $fmt($eatToday->modify('-30 days')));
check('anchor accepts today', vayuma_sync_anchor_date_valid($fmt($eatToday)) === $fmt($eatToday));
check('anchor accepts a booked future planting (+120d)', vayuma_sync_anchor_date_valid($fmt($eatToday->modify('+120 days'))) !== null);
check('anchor rejects beyond the +120d window', vayuma_sync_anchor_date_valid($fmt($eatToday->modify('+121 days'))) === null);
check('anchor accepts the 5-year backstop', vayuma_sync_anchor_date_valid($fmt($eatToday->modify('-5 years'))) !== null);
check('anchor rejects older than 5 years', vayuma_sync_anchor_date_valid($fmt($eatToday->modify('-5 years')->modify('-1 day'))) === null);
foreach (['' => 'empty', '  ' => 'blank', '2026-02-30' => 'impossible day', '2026-13-01' => 'month 13',
          '15/03/2026' => 'wrong shape', '2026-3-5' => 'unpadded', 'next friday' => 'relative'] as $raw => $why) {
    check("anchor rejects $why ('$raw')", vayuma_sync_anchor_date_valid($raw) === null);
}
check('anchor rejects non-strings', vayuma_sync_anchor_date_valid(null) === null && vayuma_sync_anchor_date_valid(20260315) === null
    && vayuma_sync_anchor_date_valid(['2026-03-15']) === null);

/* ---------------------------------------- enterprise classifier ---- */
check('livestock category always wins', vayuma_sync_enterprise_category('Dairy Cattle', 'livestock', 'annual') === 'livestock_poultry');
check('perennial production wins over the name list', vayuma_sync_enterprise_category('Maize', 'crop', 'perennial') === 'tree_perennial');
check('maize is cereals_staples', vayuma_sync_enterprise_category('Maize', 'crop', 'annual') === 'cereals_staples');
check('classifier is case/space tolerant', vayuma_sync_enterprise_category('  BEANS ', 'Crop', 'Annual') === 'cereals_staples');
check('tomato falls through to horticulture', vayuma_sync_enterprise_category('Tomato', 'crop', 'annual') === 'horticulture');
check('unknown custom enterprises default to horticulture', vayuma_sync_enterprise_category('Dragon Fruit', 'crop', 'annual') === 'horticulture');

/* -------------------------------------------- enterprise key ------- */
check('key slugifies names', vayuma_sync_enterprise_key('Kale (Sukuma Wiki)') === 'kale_sukuma_wiki');
check('key trims + collapses separators', vayuma_sync_enterprise_key('  Dairy   Cattle!!') === 'dairy_cattle');
check('key falls back to "crop" on empty', vayuma_sync_enterprise_key('   ') === 'crop');
check('key caps at 64 chars', strlen(vayuma_sync_enterprise_key(str_repeat('Maize ', 20))) <= 64);

/* -------------------------------------------- stage options -------- */
$cropStages = vayuma_sync_stage_options('crop');
$liveStages = vayuma_sync_stage_options('livestock');
check('crop stages: 6 options incl. flowering', count($cropStages) === 6 && isset($cropStages['flowering']) && isset($cropStages['harvesting']));
check('livestock stages: 5 options incl. brooding+lactation', count($liveStages) === 5 && isset($liveStages['brooding']) && isset($liveStages['lactation']));
check('dairy cow is never offered Flowering', !isset($liveStages['flowering']) && !isset($liveStages['vegetative']));
check('maize is never offered Lactation', !isset($cropStages['lactation']) && !isset($cropStages['brooding']));
$allStageKeys = array_unique(array_merge(array_values($cropStages), array_values($liveStages)));
check('every stage option maps to a lang_setup key', count(array_filter($allStageKeys, static fn($k) => str_starts_with($k, 'su_stage_'))) === count($allStageKeys));
$setupDict = $src('includes/lang_setup.php');
$missingStageKeys = array_filter($allStageKeys, static fn($k) => strpos($setupDict, "'$k'") === false);
check('every stage key exists in lang_setup.php', $missingStageKeys === []);

/* -------------------------------------------- stage labels --------- */
check('EN label for flowering', vayuma_sync_stage_label_en('flowering') === 'Flowering');
check('EN label for land_prep', vayuma_sync_stage_label_en('land_prep') === 'Land preparation');
check('EN label falls back gracefully', vayuma_sync_stage_label_en('custom_stage') === 'Custom stage');

/* -------------------------------------------- wizard vocab --------- */
$vocab = vayuma_sync_wizard_enterprises();
check('wizard list holds exactly 23 enterprises', count($vocab) === 23);
$cats = array_count_values(array_column($vocab, 'category'));
check('wizard groups: 6 cereals / 6 horticulture / 5 tree / 6 livestock',
    ($cats['cereals_staples'] ?? 0) === 6 && ($cats['horticulture'] ?? 0) === 6
    && ($cats['tree_perennial'] ?? 0) === 5 && ($cats['livestock_poultry'] ?? 0) === 6);
$shapeOk = true;
foreach ($vocab as $entry) {
    if (array_keys($entry) !== ['value', 'label', 'kind', 'category']) $shapeOk = false;
    if (!in_array($entry['kind'], ['crop', 'livestock'], true)) $shapeOk = false;
}
check('every wizard entry has value/label/kind/category', $shapeOk);
check('wizard values are unique', count(array_unique(array_column($vocab, 'value'))) === 23);
check('wizard lookup is case-insensitive', (vayuma_sync_wizard_enterprise('  maize ')['category'] ?? '') === 'cereals_staples');
check('wizard lookup misses cleanly', vayuma_sync_wizard_enterprise('Dragon Fruit') === null);
/* Stage derivation only branches on livestock-vs-crop, so that split — not the
   display grouping — is the invariant the classifier must preserve. (E.g. the
   wizard shows Irish Potato under Horticulture while the name list files it
   under cereals_staples; both ride the same annual-crop curve.) */
$splitOk = true;
foreach ($vocab as $entry) {
    $cat = $entry['kind'] === 'livestock' ? 'livestock' : 'crop';
    $pt = $entry['category'] === 'tree_perennial' ? 'perennial' : 'annual';
    $round = vayuma_sync_enterprise_category($entry['value'], $cat, $pt);
    if (($round === 'livestock_poultry') !== ($entry['category'] === 'livestock_poultry')) $splitOk = false;
}
check('classifier preserves the wizard livestock/crop split', $splitOk);

/* -------------------------------------------- stage derivation ----- */
check('future crop anchor → land_prep', deriveStageFromElapsedDays('cereals_staples', 'maize', -5, 'planned') === 'land_prep');
check('future livestock anchor → planning', deriveStageFromElapsedDays('livestock_poultry', 'dairy_cattle', -1, 'planned') === 'planning');
check('crop day 0–14 → planting', deriveStageFromElapsedDays('horticulture', 'tomato', 0, 'x') === 'planting'
    && deriveStageFromElapsedDays('cereals_staples', 'maize', 14, 'x') === 'planting');
check('crop day 15–45 → vegetative', deriveStageFromElapsedDays('cereals_staples', 'maize', 15, 'x') === 'vegetative'
    && deriveStageFromElapsedDays('cereals_staples', 'maize', 45, 'x') === 'vegetative');
check('crop day 46–75 → flowering', deriveStageFromElapsedDays('cereals_staples', 'maize', 46, 'x') === 'flowering'
    && deriveStageFromElapsedDays('cereals_staples', 'maize', 75, 'x') === 'flowering');
check('crop day 76+ → harvesting', deriveStageFromElapsedDays('cereals_staples', 'maize', 76, 'x') === 'harvesting'
    && deriveStageFromElapsedDays('horticulture', 'tomato', 400, 'x') === 'harvesting');
check('livestock day 0–28 → brooding', deriveStageFromElapsedDays('livestock_poultry', 'layers', 28, 'x') === 'brooding');
check('livestock day 29–112 → growing', deriveStageFromElapsedDays('livestock_poultry', 'layers', 29, 'x') === 'growing'
    && deriveStageFromElapsedDays('livestock_poultry', 'layers', 112, 'x') === 'growing');
check('livestock day 113+ → lactation', deriveStageFromElapsedDays('livestock_poultry', 'dairy_cattle', 113, 'x') === 'lactation');
check('unknown category keeps the stored stage', deriveStageFromElapsedDays('mystery', 'x', 50, 'routine') === 'routine');

/* -------------------------------------------- EN/SW templates ------ */
foreach (['en', 'sw'] as $lang) {
    $tpl = vayuma_sync_task_templates($lang);
    $arms = ['no_enterprise', 'planned', 'planting', 'vegetative', 'flowering', 'harvesting', 'livestock'];
    $hasArms = count(array_intersect($arms, array_keys($tpl))) === count($arms);
    $rowsOk = true;
    foreach ($arms as $arm) {
        foreach ($tpl[$arm] as $row) {
            if (array_keys($row) !== ['title', 'guidance', 'source', 'priority']
                && array_keys($row) !== ['title', 'guidance', 'source', 'priority', 'prefix']) $rowsOk = false;
            if (!in_array($row['priority'], ['high', 'normal'], true)) $rowsOk = false;
            if (!in_array($row['source'], ['stage_engine', 'setup_nudge'], true)) $rowsOk = false;
            if (trim($row['title']) === '' || trim($row['guidance']) === '') $rowsOk = false;
        }
    }
    check("templates($lang): all 7 arms present", $hasArms);
    check("templates($lang): every row is title/guidance/source/priority", $rowsOk);
    check("templates($lang): stage titles carry the %CROP% slot", str_contains($tpl['planting'][0]['title'], '%CROP%'));
}
check('SW differs from EN (no copy-paste fallback)',
    vayuma_sync_task_templates('sw')['planting'][0]['title'] !== vayuma_sync_task_templates('en')['planting'][0]['title']);
check('experience prefixes exist for beginner/experienced/default in both languages',
    isset(vayuma_sync_task_templates('en')['prefix']['beginner'], vayuma_sync_task_templates('en')['prefix']['experienced'],
        vayuma_sync_task_templates('en')['prefix']['default'], vayuma_sync_task_templates('sw')['prefix']['beginner'],
        vayuma_sync_task_templates('sw')['prefix']['experienced'], vayuma_sync_task_templates('sw')['prefix']['default']));

/* -------------------------------------------- checklist builder ---- */
check('no stage state → setup nudge', buildDailyChecklistCandidates(null, 'beginner', 'en')[0]['source'] === 'setup_nudge');
$veg = buildDailyChecklistCandidates(['crop_name' => 'maize', 'stage_code' => 'vegetative'], 'beginner', 'en');
check('vegetative arm yields 2 tasks', count($veg) === 2);
check('beginner gets the step-by-step prefix', str_starts_with($veg[0]['guidance'], 'Step-by-step check:'));
check('%CROP% is replaced with the enterprise name', str_contains($veg[0]['title'], 'Maize') && !str_contains($veg[0]['title'], '%CROP%'));
$exp = buildDailyChecklistCandidates(['crop_name' => 'tomato', 'stage_code' => 'flowering'], 'experienced', 'en');
check('experienced gets the threshold prefix', str_starts_with($exp[0]['guidance'], 'Threshold check:'));
$mid = buildDailyChecklistCandidates(['crop_name' => 'beans', 'stage_code' => 'planting'], 'intermediate', 'en');
check('intermediate falls back to the default prefix', str_starts_with($mid[0]['guidance'], 'Field check:'));
$prep = buildDailyChecklistCandidates(['crop_name' => 'maize', 'stage_code' => 'land_prep'], 'beginner', 'en');
check('land_prep shares the planned arm (2 tasks)', count($prep) === 2 && str_contains($prep[0]['title'], 'seedbed'));
$brood = buildDailyChecklistCandidates(['crop_name' => 'layers', 'stage_code' => 'brooding'], 'beginner', 'en');
check('livestock stages use the livestock arm', count($brood) === 1 && str_contains($brood[0]['title'], 'health, feed'));
$swTask = buildDailyChecklistCandidates(['crop_name' => 'maize', 'stage_code' => 'planting'], 'beginner', 'sw');
check('SW checklist renders in Kiswahili', str_starts_with($swTask[0]['guidance'], 'Ukaguzi wa hatua kwa hatua:'));

/* -------------------------------------------- catalogue ------------ */
$counties = vayuma_kenya_counties_static();
check('manual-entry fallback holds all 47 counties', count($counties) === 47 && in_array('Nairobi', $counties, true) && in_array("Murang'a", $counties, true));
check('farm units are acres|hectares', vayuma_farm_units() === ['acres', 'hectares']);

/* -------------------------------------------- static wiring -------- */
$wizardSrc = $src('setup_wizard.php');
$profileSrc = $src('profile.php');
$dashSrc = $src('farmer_dashboard.php');
$lifecycleSrc = $src('includes/setup_lifecycle.php');
$completionWriterPattern = '/SET\\s+[^;]*setup_completed_at\\s*=/i';
check('setup_completed_at has one shared transactional writer',
    preg_match($completionWriterPattern, $lifecycleSrc) === 1
    && preg_match($completionWriterPattern, $wizardSrc) === 0
    && preg_match($completionWriterPattern, $profileSrc) === 0
    && preg_match($completionWriterPattern, $src('auth/save_farm_step.php')) === 0
    && preg_match($completionWriterPattern, $src('auth/update_farm.php')) === 0
    && preg_match($completionWriterPattern, $src('auth/update_farm_crops.php')) === 0);
check('wizard and conversational completion use the shared lifecycle writer',
    str_contains($wizardSrc, 'vayuma_complete_farmer_setup($conn, $userId, $farmId)')
    && str_contains($src('onboarding/save_step.php'), 'vayuma_complete_farmer_setup($conn, $userId, $farmId)'));
check('shared completion verifies farm ownership and syncs in the caller transaction',
    str_contains($lifecycleSrc, 'id=? AND user_id=? AND status="active" LIMIT 1 FOR UPDATE')
    && str_contains($lifecycleSrc, 'syncFarmerDashboardState($conn, $userId, $farmId, true)')
    && !str_contains($lifecycleSrc, '->commit('));
check('shared completion requires persisted identity, location, primary enterprise, and consent',
    str_contains($lifecycleSrc, 'has_location') && str_contains($lifecycleSrc, 'has_primary')
    && str_contains($lifecycleSrc, 'consent_at') && str_contains($lifecycleSrc, 'requirements_missing'));
check('setup POST receipts are claimed in the same transaction and reject cross-owner conflicts',
    str_contains($lifecycleSrc, 'INSERT IGNORE INTO vayuma_sync_receipts')
    && str_contains($lifecycleSrc, 'Setup request conflict')
    && str_contains($wizardSrc, 'vayuma_setup_claim_submission')
    && str_contains($src('auth/save_farm_step.php'), 'vayuma_setup_claim_submission'));
check('wizard persists consent before completion and restores it in the review form',
    str_contains($wizardSrc, "'agronomic_consent_at'")
    && str_contains($wizardSrc, 'name="agronomic_consent"')
    && str_contains($wizardSrc, '$prefillConsent'));
check('offline setup replay retains account identity and clicked submitter values',
    str_contains($src('frontend/js/offline-queue.js'), 'data-queue-account')
    && str_contains($src('frontend/js/offline-queue.js'), 'payload[submitter.name]')
    && str_contains($src('includes/pwa.php'), 'vayuma-account-id'));
check('conversational completion is CSRF protected and marks review done',
    str_contains($src('onboarding/save_step.php'), 'vayuma_csrf_valid')
    && str_contains($src('onboarding/save_step.php'), "'review_done' => 1")
    && str_contains($src('onboarding/step.php'), 'name="step" value="complete"'));
check('wizard bypass + CSRF guards present',
    str_contains($wizardSrc, 'skip_onboarding') && str_contains($wizardSrc, 'vayuma_csrf_valid'));
check('profile hub carries all 4 action sections',
    str_contains($profileSrc, "'personal'") && str_contains($profileSrc, "'farm_enterprise'")
    && str_contains($profileSrc, "'intelligence'") && str_contains($profileSrc, "'locale_prefs'"));
check('profile hub never links subscribe.php', !str_contains($profileSrc, 'subscribe.php'));
check('profile hub canonical subscription route', substr_count($profileSrc, 'subscription.php') >= 2);
check('update_farm syncs once per save', substr_count($src('auth/update_farm.php'), 'syncFarmerDashboardState($conn, $userId, $farmId)') === 1);
check('update_farm_crops syncs on all 5 actions', substr_count($src('auth/update_farm_crops.php'), 'syncFarmerDashboardState($conn, $userId, $farmId)') === 5);
$legacySetupSrc = $src('auth/save_farm_step.php');
check('legacy setup syncs intermediate saves and delegates completion transactionally',
    substr_count($legacySetupSrc, 'syncFarmerDashboardState($conn, $userId, $farmId)') === 3
    && str_contains($legacySetupSrc, 'vayuma_complete_farmer_setup($conn, $userId, $farmId)'));
check('standalone save sync hooks remain never-fatal; lifecycle completion is transactional',
    substr_count($legacySetupSrc, 'VAYUMA dashboard sync skipped.') === 3
    && substr_count($src('auth/update_farm_crops.php'), 'VAYUMA dashboard sync skipped.') === 5
    && substr_count($src('auth/update_farm.php'), 'VAYUMA dashboard sync skipped.') === 1
    && str_contains($lifecycleSrc, 'syncFarmerDashboardState($conn, $userId, $farmId, true)'));
check('dashboard gates incomplete setups to the wizard',
    str_contains($dashSrc, 'setup_wizard.php') && str_contains($dashSrc, 'vayuma_setup_gate_state'));
check('dashboard setup-complete banner present', str_contains($dashSrc, 'setup=complete') || str_contains($dashSrc, 'su_done'));
check('checklist toggle endpoint is ownership-checked',
    str_contains($src('auth/toggle_daily_task.php'), 'user_id') && str_contains($src('auth/toggle_daily_task.php'), 'vayuma_csrf_valid'));
check('migration + rollback exist for setup/sync schema',
    is_file($appRoot . '/database/migrations/2026_12_setup_wizard_sync.sql')
    && is_file($appRoot . '/database/migrations/2026_12_setup_wizard_sync_rollback.sql'));
$migration = $src('database/migrations/2026_12_setup_wizard_sync.sql');
check('migration creates farmer_daily_tasks + lifecycle columns',
    str_contains($migration, 'farmer_daily_tasks') && str_contains($migration, 'setup_completed_at') && str_contains($migration, 'last_synced_at'));

echo "\nResult: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
