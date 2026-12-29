<?php
/**
 * Deterministic tests: one Kenya county source for the picker and the feed.
 * Loads only pure files (no DB). Run: php tests/community_county_source_tests.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib/community/kenya_counties.php';
require_once __DIR__ . '/../lib/community/mixed_feed.php';

$pass = 0;
$fail = 0;
function ok(bool $cond, string $label): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS  $label\n"; }
    else { $fail++; echo "FAIL  $label\n"; }
}

$picker = vayuma_cm_kenya_county_names();
ok(count($picker) === 47, 'picker source has 47 counties (got ' . count($picker) . ')');
ok(count(array_unique($picker)) === count($picker), 'picker names are unique');
ok(in_array('Nairobi', $picker, true) && in_array('Mombasa', $picker, true), 'picker includes Nairobi and Mombasa');

// Drift: the backend list must hold the same 47 counties (letters-only key comparison).
$key = static fn(string $n): string => strtolower((string)preg_replace('/[^\pL]+/u', '', $n));
$pickerKeys = array_map($key, $picker);
$backendKeys = array_map($key, VAYUMA_MF_KENYA_COUNTIES);
sort($pickerKeys);
sort($backendKeys);
ok($pickerKeys === $backendKeys, 'backend county list equals the picker list after key normalisation');

// Every picker value is accepted by the backend validator, including spelling variants.
$allAccepted = true;
foreach ($picker as $name) {
    if (vayuma_mf_county_from_param($name) === null) { $allAccepted = false; echo "      rejected: $name\n"; }
}
ok($allAccepted, 'every picker value is accepted by vayuma_mf_county_from_param()');
ok(vayuma_mf_county_from_param("Murang'a") !== null && vayuma_mf_county_from_param('Muranga') !== null, "Murang'a and Muranga resolve to one county");
ok(vayuma_mf_county_from_param('Atlantis') === null, 'unknown county is rejected');
ok(vayuma_mf_county_from_param("Nairobi'; DROP TABLE x;--") === null, 'SQL-looking county text is rejected');

// Static: the page wires the picker to the same source, and no second literal list is added.
$page = (string)file_get_contents(__DIR__ . '/../community.php');
ok(str_contains($page, "'counties' => vayuma_cm_kenya_county_names()"), 'community.php boot payload uses vayuma_cm_kenya_county_names()');
ok(str_contains($page, 'lib/community/kenya_counties.php'), 'community.php loads the county helper');
$js = (string)file_get_contents(__DIR__ . '/../assets/js/community.js');
ok(str_contains($js, 'boot.counties'), 'community.js builds the county picker from boot.counties');

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
