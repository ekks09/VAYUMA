<?php
/**
 * Deterministic tests for the mixed feed's tab and county scope (mixed_feed.php).
 * No database, no network. Database query behaviour is NOT exercised here; the SQL-path
 * checks at the end are static text checks and are labelled as such.
 * Usage: php tests/mixed_feed_scope_tests.php
 */
declare(strict_types=1);
require __DIR__ . '/../lib/community/mixed_feed.php';

$passed = 0; $failed = 0;
function check(bool $ok, string $name, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) { $passed++; echo "PASS  $name\n"; return; }
    $failed++; echo "FAIL  $name" . ($detail !== '' ? "  [$detail]" : '') . "\n";
}

// --- Cursor context covers tab and county ----------------------------------------------
$base = ['sort' => 'new', 'geo' => 'county', 'circle' => '', 'tab' => 'foryou', 'county' => 'Nakuru'];
check(vayuma_mf_context($base) === vayuma_mf_context($base), 'same scope gives the same cursor context');
check(vayuma_mf_context($base) !== vayuma_mf_context(array_merge($base, ['county' => 'Kisumu'])),
    'a different county gives a different cursor context (cursor cannot cross counties)');
check(vayuma_mf_context($base) !== vayuma_mf_context(array_merge($base, ['tab' => 'following'])),
    'a different tab gives a different cursor context (cursor cannot cross tabs)');
check(vayuma_mf_context($base) !== vayuma_mf_context(array_merge($base, ['sort' => 'trending'])),
    'a different sort gives a different cursor context');
check(vayuma_mf_context(['sort' => 'new']) === vayuma_mf_context(['sort' => 'new', 'county' => '']),
    'an absent county is the same as an empty county');

// --- Tabs -----------------------------------------------------------------------------
foreach (['foryou', 'following', 'me'] as $tab) {
    check(vayuma_mf_valid_tab($tab), "tab '$tab' is served by the mixed lane");
}
foreach (['', 'mine', 'circle', 'FORYOU', 'all', 'foryou ', 'following;'] as $tab) {
    check(!vayuma_mf_valid_tab($tab), "tab '" . $tab . "' is rejected");
}
check(vayuma_mf_research_enabled_for_tab('foryou'), 'research appears on For You');
check(!vayuma_mf_research_enabled_for_tab('following'), 'research never appears under Following');
check(!vayuma_mf_research_enabled_for_tab('me'), 'research never appears under My Posts');

// --- County parameter -----------------------------------------------------------------
check(vayuma_mf_county_from_param('Nakuru') === 'Nakuru', 'a listed county resolves to its canonical name');
check(vayuma_mf_county_from_param('nakuru') === 'Nakuru', 'county matching ignores case');
check(vayuma_mf_county_from_param("Murang'a") === "Murang'a", "an apostrophe spelling resolves");
check(vayuma_mf_county_from_param('Muranga') === "Murang'a", "a spelling variant resolves to the listed entry");
check(vayuma_mf_county_from_param('Taita-Taveta') === 'Taita Taveta', 'a hyphen variant resolves to the listed entry');
check(vayuma_mf_county_from_param('Atlantis') === null, 'an unlisted place is rejected');
check(vayuma_mf_county_from_param('') === null, 'an empty county is rejected');
check(vayuma_mf_county_from_param("Nakuru' OR 1=1 --") === null, 'SQL-shaped input is rejected, never reaches SQL');
check(vayuma_mf_county_from_param('Nairobi City') === null, 'an unlisted variant is rejected rather than guessed');

// --- The county list matches the authoritative config (drift guard) ---------------------
$config = require __DIR__ . '/../config/kenya_counties.php';
$configNames = [];
foreach ($config as $region => $list) {
    foreach ($list as $entry) { $configNames[] = (string)$entry['name']; }
}
$configKeys = array_map('vayuma_mf_county_key', $configNames);
$listKeys = array_map('vayuma_mf_county_key', VAYUMA_MF_KENYA_COUNTIES);
check(count($configNames) === 47, 'config lists 47 counties', (string)count($configNames));
check(count(VAYUMA_MF_KENYA_COUNTIES) === 47, 'mixed-feed list has 47 counties');
sort($configKeys); sort($listKeys);
check($configKeys === $listKeys, 'mixed-feed county list equals the config list (after key normalisation)');
check(count(array_unique($configKeys)) === 47, 'no two config counties share a key');
foreach ($configNames as $name) {
    if (vayuma_mf_county_from_param($name) === null) {
        check(false, "config county '$name' resolves to a canonical county");
    }
}
check(true, 'every config county resolves through the endpoint parameter check');

// --- Static text checks of the SQL path (NOT executed against a database) ----------------
$db = (string)file_get_contents(__DIR__ . '/../lib/community/mixed_feed_db.php');
$feed = (string)file_get_contents(__DIR__ . '/../api/community/feed.php');
check((bool)preg_match('/\$researchOn\s*=\s*\$researchEnabled && vayuma_mf_research_enabled_for_tab\(\$tab\)/', $db),
    '[static] build_page gates research on tab');
// Call sites only: the definition has a typed first parameter ('mysqli'), so it is excluded.
check(preg_match_all('/vayuma_mf_user_rows\\((?!mysqli)/', $db) === 3 && substr_count($db, ', $tab, $county)') === 3,
    '[static] every farmer-row query receives tab and county');
check(str_contains($db, "geo_county = '\" . \$conn->real_escape_string(\$county) . \"'\""),
    '[static] research county is escaped and comes only from the canonical list');
check(str_contains($feed, "vayuma_mf_county_from_param((string)(\$_GET['county'] ?? ''))"),
    '[static] endpoint validates the county parameter before use');
check(str_contains($feed, "vayuma_mf_valid_tab(\$tab)"), '[static] endpoint validates the tab');

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
