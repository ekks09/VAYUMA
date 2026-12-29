<?php
/**
 * Deterministic tests: default For You feed research rules and Not Interested filtering.
 * Pure functions only (no DB). Run: php tests/community_default_feed_route_tests.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib/community/mixed_feed.php';

$pass = 0; $fail = 0;
function ok(bool $cond, string $label): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS  $label\n"; } else { $fail++; echo "FAIL  $label\n"; }
}

// Research is merged on the first page only.
ok(vayuma_mf_include_research_on_page('foryou', false, '') === true, 'For You first page includes research');
ok(vayuma_mf_include_research_on_page('foryou', false, 'abc123') === false, 'For You later page does NOT repeat research');
ok(vayuma_mf_include_research_on_page('following', true, '') === false, 'Following never includes research');
ok(vayuma_mf_include_research_on_page('me', false, '') === false, 'My Posts never includes research');

// Simulate paging: the same research key must appear at most once across pages.
$research = [
    ['post_key' => str_repeat('a', 64), 'content_type' => 'research', 'source_id' => 'research:fao'],
    ['post_key' => str_repeat('b', 64), 'content_type' => 'research', 'source_id' => 'research:kalro'],
];
$farmer = fn(int $i) => ['post_key' => sprintf('%016x', $i), 'content_type' => 'farmer', 'id' => $i];
$seen = [];
$repeats = 0;
$cursorChain = ['', 'c1', 'c2'];
foreach ($cursorChain as $cursor) {
    $page = [$farmer(count($seen) + 1), $farmer(count($seen) + 2)];
    if (vayuma_mf_include_research_on_page('foryou', false, $cursor)) {
        $page = array_merge($page, $research);
    }
    foreach ($page as $p) {
        $k = (string)$p['post_key'];
        if (isset($seen[$k]) && str_starts_with((string)($p['source_id'] ?? ''), 'research:')) $repeats++;
        $seen[$k] = true;
    }
}
ok($repeats === 0, 'research cards never repeat across cursor pages (repeats=' . $repeats . ')');
ok(count(array_filter(array_keys($seen), static fn($k) => $k === str_repeat('a', 64))) === 1, 'research card appears exactly once');

// Not Interested: a hidden research post is removed; farmer posts and other research stay.
$hidden = [str_repeat('a', 64) => true];
$kept = vayuma_mf_drop_hidden_research(array_merge([$farmer(1)], $research), $hidden);
$keys = array_map(static fn($p) => $p['post_key'], $kept);
ok(!in_array(str_repeat('a', 64), $keys, true), 'hidden research post is dropped');
ok(in_array(str_repeat('b', 64), $keys, true), 'other research post is kept');
ok(in_array(sprintf('%016x', 1), $keys, true), 'farmer post is never dropped by research hide list');

// Hidden keys are matched case-insensitively against stored lowercase keys.
$upper = [['post_key' => strtoupper(str_repeat('c', 64)), 'content_type' => 'research']];
ok(vayuma_mf_drop_hidden_research($upper, [str_repeat('c', 64) => true]) === [], 'uppercase post_key matches a hidden key');
ok(vayuma_mf_drop_hidden_research($research, []) === $research, 'empty hide list changes nothing');

// Malformed rows never fatal.
ok(vayuma_mf_drop_hidden_research([null, 'x', $research[0]], [str_repeat('a', 64) => true]) === [], 'non-array rows are skipped safely');

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
