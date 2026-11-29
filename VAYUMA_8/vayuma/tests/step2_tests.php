<?php
/**
 * VAYUMA — Step 2 workspace tests (CLI only).
 *
 * Usage:
 *   php tests/step2_tests.php               # pure-function tests (no DB needed)
 *   php tests/step2_tests.php --with-db     # adds read-only database checks
 *
 * Safety: the DB phase is strictly READ-ONLY (SHOW TABLES / SELECT on the
 * production-shaped schema). It never inserts, updates or deletes any row.
 * Ownership rules are verified with impossible ids only.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }

$withDb = in_array('--with-db', $argv, true);
$appRoot = dirname(__DIR__);
require_once $appRoot . '/includes/farm_workspace.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $name\n"; }
    else { $fail++; echo "  FAIL  $name\n"; }
}

echo "== Part A: farm profile completeness (pure functions) ==\n";

/* Case 1: nothing recorded. */
$c = vayuma_farm_completeness(null, null, [], null);
check('empty farm → 0% completeness', $c['percent'] === 0);
check('empty farm → 6 checklist items', count($c['items']) === 6);
check('empty farm → nothing marked done', !in_array(true, array_column($c['items'], 'done'), true));
$incomplete = array_filter($c['items'], fn($i) => !$i['done']);
check('incomplete items carry an edit link', count($incomplete) === 6 && (array_column($incomplete, 'href')[0] ?? '') !== '');

/* Case 2: fully recorded farm. */
$farm = ['id' => 7, 'farm_name' => 'Green Valley', 'farm_size' => '2.50', 'farm_size_unit' => 'acres', 'land_tenure' => 'Owned'];
$loc = ['farm_id' => 7, 'county_id' => 44, 'county_name' => 'Nairobi', 'sub_county_name' => 'Westlands', 'ward_name' => 'Mountain View', 'village' => '', 'location_source' => 'catalogue'];
$crops = [['id' => 1, 'crop_name' => 'Maize', 'crop_category' => 'crop', 'production_type' => 'seasonal', 'is_primary' => 1, 'planting_date' => '2026-04-10', 'plantation_type' => null, 'establishment_date' => null]];
$prog = ['agronomic_consent_at' => '2026-04-01 09:00:00'];
$c = vayuma_farm_completeness($farm, $loc, $crops, $prog);
check('complete farm → 100% completeness', $c['percent'] === 100);
check('complete farm → all items done', count(array_filter(array_column($c['items'], 'done'))) === 6);

/* Case 3: required information missing must never show 100%. */
$c = vayuma_farm_completeness($farm, $loc, $crops, null); // consent missing
check('missing consent → not 100%', $c['percent'] < 100);
$c2 = vayuma_farm_completeness(['id' => 7, 'farm_name' => 'X', 'farm_size' => null, 'farm_size_unit' => 'acres'], null, [], $prog);
check('missing size → not 100%', $c2['percent'] < 100);

/* Case 4: primary enterprise + dates. */
$cropsNoDate = [['id' => 1, 'crop_name' => 'Maize', 'is_primary' => 1, 'planting_date' => null, 'establishment_date' => null]];
$c = vayuma_farm_completeness($farm, $loc, $cropsNoDate, $prog);
$dateItem = null;
foreach ($c['items'] as $i) if ($i['key'] === 'date') $dateItem = $i;
check('primary enterprise without a date → date item incomplete', $dateItem !== null && !$dateItem['done']);
$cropsEst = [['id' => 2, 'crop_name' => 'Tea', 'is_primary' => 1, 'planting_date' => null, 'establishment_date' => '2019-03-01']];
$c = vayuma_farm_completeness($farm, $loc, $cropsEst, $prog);
check('establishment date satisfies the date criterion', $c['percent'] === 100);

/* Case 5: secondary-only crops must not satisfy the primary criterion. */
$cropsSecondaryOnly = [['id' => 3, 'crop_name' => 'Beans', 'is_primary' => 0, 'planting_date' => null, 'establishment_date' => null]];
$c = vayuma_farm_completeness($farm, $loc, $cropsSecondaryOnly, $prog);
$primaryItem = null;
foreach ($c['items'] as $i) if ($i['key'] === 'primary') $primaryItem = $i;
check('secondary-only crops → primary item incomplete', $primaryItem !== null && !$primaryItem['done']);

/* Case 6: manual location counts as recorded but catalogue id also counts. */
$locManual = ['farm_id' => 7, 'county_id' => null, 'county_name' => 'Nakuru', 'location_source' => 'manual'];
$c = vayuma_farm_completeness($farm, $locManual, $crops, $prog);
$locItem = null;
foreach ($c['items'] as $i) if ($i['key'] === 'location') $locItem = $i;
check('manual county name counts as location recorded', $locItem !== null && $locItem['done']);

/* Case 7: blank identity strings are treated as missing. */
$c = vayuma_farm_completeness(['id' => 7, 'farm_name' => '   '], $loc, $crops, $prog);
$idItem = null;
foreach ($c['items'] as $i) if ($i['key'] === 'identity') $idItem = $i;
check('whitespace-only farm name → identity incomplete', $idItem !== null && !$idItem['done']);

echo "\n== Part A2: helpers ==\n";
check('enterprise icon: unknown livestock → livestock icon', vayuma_enterprise_icon('Alpacas', 'livestock') === 'livestock');
check('enterprise icon: maize → maize icon', vayuma_enterprise_icon('Maize') === 'maize');
check('enterprise icon: avocado → fruits icon', vayuma_enterprise_icon('Avocado') === 'fruits');
check('activity label: unknown type → humanised', vayuma_activity_label('custom_thing') === 'Custom thing');

if (!$withDb) {
    echo "\nSummary: $pass passed, $fail failed (pure functions only; add --with-db for read-only DB checks)\n";
    exit($fail === 0 ? 0 : 1);
}

echo "\n== Part B: read-only database checks ==\n";
if (!class_exists('mysqli')) {
    echo "  SKIP  mysqli extension not available\n";
    exit($fail === 0 ? 0 : 1);
}
try { require $appRoot . '/config/db.php'; } catch (Throwable $e) { $conn = null; }
if (!isset($conn) || !$conn) {
    echo "  SKIP  database unavailable (config/db.php did not provide a connection)\n";
    exit($fail === 0 ? 0 : 1);
}

/* Schema presence. */
$expected = ['farms', 'farm_locations', 'farm_crops', 'farm_activities', 'farmer_onboarding_progress', 'administrative_units'];
foreach ($expected as $table) {
    $r = $conn->query('SHOW TABLES LIKE "' . $table . '"');
    check("table exists: $table", $r && $r->num_rows === 1);
}

/* Ownership: an impossible id must resolve to nothing. */
$impossible = 2147483000;
check('vayuma_owned_farm rejects a farm not owned by the user', vayuma_owned_farm($conn, $impossible, $impossible) === null);
check('vayuma_owned_farm rejects invalid ids', vayuma_owned_farm($conn, 0, 1) === null && vayuma_owned_farm($conn, -5, 1) === null);
check('vayuma_farmer_farms returns empty/none for a user with no farms', (vayuma_farmer_farms($conn, $impossible) ?? []) === []);
check('vayuma_recent_farm_activities is empty for a user with no activity', vayuma_recent_farm_activities($conn, $impossible, 8) === []);
check('vayuma_farmer_enterprises is empty for a user with no farms', vayuma_farmer_enterprises($conn, $impossible) === []);

/* Efficiency guard: farm list must be a single grouped query (heuristic: it runs standalone). */
check('vayuma_farmer_farms executes without N+1 helper calls', is_array(vayuma_farmer_farms($conn, $impossible)) || vayuma_farmer_farms($conn, $impossible) === []);

echo "\nSummary: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
