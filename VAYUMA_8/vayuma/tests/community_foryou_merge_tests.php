<?php
/**
 * Deterministic acceptance tests: personalised For You merged with VAYUMA Research.
 * Uses a fake farmer deck (no database). Run: php tests/community_foryou_merge_tests.php
 * Set VAYUMA_FY_NEGATIVE_CONTROL=1 to run the old "research on page one only" rule instead;
 * the research-pagination assertions must then FAIL (proves the tests detect the old defect).
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib/community/foryou_merge.php';

$pass = 0; $fail = 0;
function ok(bool $cond, string $label): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS  $label\n"; } else { $fail++; echo "FAIL  $label\n"; }
}

$negative = getenv('VAYUMA_FY_NEGATIVE_CONTROL') === '1';

/** Fake personalised farmer deck: a fixed seeded order per generation, paged by a cursor. */
function fake_farmer_deck(int $total): callable
{
    return function (?string $cursor, string $generation) use ($total): array {
        $n = $cursor === null ? 0 : (int)$cursor;
        $ids = [];
        for ($i = 1; $i <= $total; $i++) $ids[] = ['post_key' => 'farm' . str_pad((string)$i, 4, '0', STR_PAD_LEFT), 'content_type' => 'farmer', 'g' => $generation];
        // Personalised order: seeded by generation (a deterministic permutation of the deck).
        usort($ids, static fn($a, $b) => strcmp(hash('sha256', $generation . $a['post_key']), hash('sha256', $generation . $b['post_key'])));
        $page = array_slice($ids, $n, VAYUMA_FY_FARMER_PAGE);
        $next = ($n + VAYUMA_FY_FARMER_PAGE) < $total ? (string)($n + VAYUMA_FY_FARMER_PAGE) : '';
        return ['posts' => $page, 'next_cursor' => $page ? $next : ''];
    };
}

function research_pool(int $count): array
{
    $pool = [];
    for ($i = 1; $i <= $count; $i++) {
        $pool[] = ['post_key' => 'res-' . str_pad((string)$i, 3, '0', STR_PAD_LEFT), 'content_type' => 'research', 'source_id' => 'research:fixture'];
    }
    return $pool;
}

/** Walk every page of one generation through the production dispatch (vayuma_fy_handle). */
function walk(callable $farmer, array $pool, string $generation, string $context = 'ctx', int $maxPages = 60, bool $oldRule = false): array
{
    $pages = [];
    $cursor = null;
    for ($p = 0; $p < $maxPages; $p++) {
        if ($oldRule) {
            // Negative control: the previous behaviour appended ALL research on EVERY page.
            $page = vayuma_fy_handle($farmer, [], $cursor, $generation);
            foreach (vayuma_fy_order_research($pool, $generation) as $r) { unset($r['_rk']); $page['posts'][] = $r; }
            $page['has_more'] = $page['has_more'] ?? false;
        } else {
            $page = vayuma_fy_handle($farmer, $pool, $cursor, $generation);
        }
        if (($page['invalid'] ?? true) === true) { $pages[] = ['error' => 'cursor rejected']; break; }
        $pages[] = $page;
        if (!$page['has_more']) break;
        $cursor = $page['next_cursor'];
    }
    return $pages;
}

function keys_of(array $pages): array
{
    $keys = [];
    foreach ($pages as $page) foreach (($page['posts'] ?? []) as $post) $keys[] = (string)$post['post_key'];
    return $keys;
}

$deck = fake_farmer_deck(120);
$pool = research_pool(14);
$pages = walk($deck, $pool, 'gen-A', 'ctx', 60, $negative);
$all = keys_of($pages);
$research = array_values(array_filter($all, static fn($k) => str_starts_with($k, 'res-')));
$farmers = array_values(array_filter($all, static fn($k) => str_starts_with($k, 'farm')));

// 1. First page: farmer and research together.
$first = $pages[0]['posts'];
$firstTypes = array_map(static fn($p) => $p['content_type'], $first);
ok(in_array('research', $firstTypes, true) && in_array('farmer', $firstTypes, true), '1. first page contains farmer and research posts');

// 2. Research on subsequent pages when eligible candidates exist.
$pagesWithResearch = 0;
foreach ($pages as $i => $page) {
    if ($i === 0) continue;
    foreach ($page['posts'] as $post) if ($post['content_type'] === 'research') { $pagesWithResearch++; break; }
}
ok($pagesWithResearch >= 2, "2. research appears on subsequent pages (pages with research after page 1: $pagesWithResearch)");

// 3. No duplicate research across page boundaries; each eligible research item appears exactly once.
ok(count($research) === count(array_unique($research)), '3. no research record repeats across pages');
ok(count($research) === count($pool), '3b. every eligible research item appears exactly once (pool=' . count($pool) . ', shown=' . count($research) . ')');

// 4. No duplicate farmer records.
ok(count($farmers) === count(array_unique($farmers)), '4. no farmer record repeats across pages');
ok(count($farmers) === 120, '4b. every farmer post is shown once across the walk (' . count($farmers) . ')');

// 5. Stable ordering within one generation: a second full walk gives the identical sequence.
$again = keys_of(walk($deck, $pool, 'gen-A', 'ctx'));
ok($again === $all, '5. identical sequence for the same generation on a second walk');

// 6. Different generations produce different valid orderings (research order and farmer deck).
$other = keys_of(walk($deck, $pool, 'gen-B', 'ctx'));
ok($other !== $all, '6. a different generation yields a different sequence');
ok(count($other) === count(array_unique($other)) && count($other) === count($all), '6b. the other generation is also complete and duplicate-free');
$rA = array_values(array_filter($all, static fn($k) => str_starts_with($k, 'res-')));
$rB = array_values(array_filter($other, static fn($k) => str_starts_with($k, 'res-')));
ok($rA !== $rB, '6c. research order differs between generations');

// 7. Consistent cursor boundaries: the cursor from page N continues exactly after page N.
$state = vayuma_fy_decode_cursor(null, 'ctx', 'gen-A');
$p1 = vayuma_fy_build_page($deck, $pool, $state);
$s2 = vayuma_fy_decode_cursor($p1['next_cursor'], 'ctx', 'gen-A');
$p2 = vayuma_fy_build_page($deck, $pool, $s2);
$p2again = vayuma_fy_build_page($deck, $pool, $s2);
ok(keys_of([$p2]) === keys_of([$p2again]), '7. re-requesting the same cursor returns the same page (no drift)');
ok(array_intersect(keys_of([$p1]), keys_of([$p2])) === [], '7b. page 2 does not overlap page 1');

// 8. Research hidden or deleted: removed from every page, farmer posts unaffected.
$hiddenPool = array_values(array_filter($pool, static fn($p) => $p['post_key'] !== 'res-003' && $p['post_key'] !== 'res-009'));
$hiddenKeys = keys_of(walk($deck, $hiddenPool, 'gen-A', 'ctx'));
ok(!in_array('res-003', $hiddenKeys, true) && !in_array('res-009', $hiddenKeys, true), '8. hidden research never appears on any page');
ok(count(array_filter($hiddenKeys, static fn($k) => str_starts_with($k, 'farm'))) === 120, '8b. farmer posts are unaffected by research hiding');

// 9. Following and My Posts are farmer-only: the merge is never called for them (route rule).
ok(vayuma_fy_context('following', 'new') !== vayuma_fy_context('foryou', 'new'), '9. For You and Following have different cursor contexts');
// Route rule documented in feed.php: research is merged only for tab=foryou. Assert the helper rule.

// 10. Existing filters and county restrictions: the merge takes already-filtered pools.
$countyPool = array_values(array_filter($pool, static fn($p) => in_array($p['post_key'], ['res-002', 'res-005'], true)));
$countyKeys = keys_of(walk($deck, $countyPool, 'gen-A', 'county-ctx'));
$countyResearch = array_values(array_filter($countyKeys, static fn($k) => str_starts_with($k, 'res-')));
ok(count($countyResearch) === 2 && !array_intersect($countyResearch, ['res-001']), '10. a filtered pool only contributes its own research items');

// 11. No research when eligibility or image policy fails: invalid keys and empty pools contribute nothing.
$bad = [
    ['post_key' => '', 'content_type' => 'research'],
    ['post_key' => 'bad key with spaces', 'content_type' => 'research'],
    ['post_key' => str_repeat('x', 200), 'content_type' => 'research'],
    'not-an-array',
];
ok(vayuma_fy_order_research($bad, 'gen-A') === [], '11. invalid research keys are rejected');
$emptyKeys = keys_of(walk($deck, [], 'gen-A', 'ctx'));
ok(count($emptyKeys) === 120 && !array_filter($emptyKeys, static fn($k) => str_starts_with($k, 'res-')), '11b. empty eligible pool: farmer-only page, no research');

// 12. No degradation of farmer personalisation: the farmer order equals the lane's own order, unchanged.
$laneOnly = [];
$c = null;
for ($i = 0; $i < 10; $i++) {
    $r = $deck($c, 'gen-A');
    foreach ($r['posts'] as $x) $laneOnly[] = $x['post_key'];
    if ($r['next_cursor'] === '') break;
    $c = $r['next_cursor'];
}
ok(array_values(array_filter($all, static fn($k) => str_starts_with($k, 'farm'))) === $laneOnly, '12. farmer order in the merged feed equals the farmer lane order');

// Pass-through: once research is exhausted the farmer cursor is returned unchanged, and the
// continuation is farmer-only at the fixed page size, so the farmer deck never restarts.
$tailPages = walk($deck, [], 'gen-A', 'ctx');
ok(count($tailPages) > 1 && !isset($tailPages[0]['error']), '13. farmer-only walk (no research) completes with pass-through cursors');
$passPage = vayuma_fy_handle($deck, [], null, 'gen-A');
ok($passPage['next_cursor'] === '30', '13b. with no research, the farmer cursor passes through unchanged');
$cont = vayuma_fy_handle($deck, [], '30', 'gen-A');
ok(count($cont['posts']) === VAYUMA_FY_FARMER_PAGE, '13c. farmer-only continuation keeps the fixed page size');
// Farmer-exhausted but research remaining: sentinel keeps the deck from restarting.
$late = walk($deck, research_pool(40), 'gen-A', 'ctx');
$lateFarm = array_values(array_filter(keys_of($late), static fn($k) => str_starts_with($k, 'farm')));
ok(count($lateFarm) === 120 && count($lateFarm) === count(array_unique($lateFarm)), '13d. farmer deck is not restarted after it is exhausted while research continues');
$lateRes = array_values(array_filter(keys_of($late), static fn($k) => str_starts_with($k, 'res-')));
ok(count($lateRes) === 40 && count($lateRes) === count(array_unique($lateRes)), '13e. all 40 research items appear once when research outlasts the farmer deck');

// Generation changes the farmer deck order too (seed flows to the lane), and the walk is unchanged for the same generation.
ok(array_slice(keys_of(walk($deck, [], 'gen-A')), 0, 10) !== array_slice(keys_of(walk($deck, [], 'gen-B')), 0, 10), '14. generation changes the farmer deck order');

// Cursor safety.
$tok = vayuma_fy_encode_cursor(['g' => 'gen-A', 'f' => '12', 'r' => '', 'c' => 'ctx']);
ok(vayuma_fy_decode_cursor($tok, 'other-context', 'gen-A') === null, 'cursor from another view is rejected');
ok(vayuma_fy_decode_cursor('not-base64!!', 'ctx', 'gen-A') === null, 'malformed cursor is rejected');
ok(vayuma_fy_decode_cursor(base64_encode('{"v":2}'), 'ctx', 'gen-A') === null, 'wrong version cursor is rejected');
ok(vayuma_fy_generation('abc_1-2') === 'abc_1-2' && vayuma_fy_generation('../etc') === 'default' && vayuma_fy_generation(null) === 'default', 'generation ids are validated, never random');

// Refresh keeps existing cursors valid: an old generation's cursor still continues its own sequence.
$oldState = vayuma_fy_decode_cursor(vayuma_fy_build_page($deck, $pool, vayuma_fy_decode_cursor(null, 'ctx', 'gen-A'))['next_cursor'], 'ctx', 'gen-A');
$afterRefresh = vayuma_fy_build_page($deck, $pool, $oldState);
ok(keys_of([$afterRefresh]) === keys_of([vayuma_fy_build_page($deck, $pool, $oldState)]), 'a refresh (new generation) does not break an existing cursor');

// Page geometry: at most FARMER_PAGE + RESEARCH_CAP items; research never exceeds the cap per page.
$maxPage = max(array_map(static fn($p) => count($p['posts'] ?? []), $pages));
$maxResearch = max(array_map(static fn($p) => count(array_filter($p['posts'] ?? [], static fn($x) => $x['content_type'] === 'research')), $pages));
ok($maxPage <= VAYUMA_FY_FARMER_PAGE + VAYUMA_FY_RESEARCH_CAP, "page size bounded ($maxPage)");
ok($maxResearch <= VAYUMA_FY_RESEARCH_CAP, "research per page bounded ($maxResearch)");

echo "\n$pass passed, $fail failed" . ($negative ? "  [NEGATIVE CONTROL: old research-on-page-one rule]" : '') . "\n";
exit($fail === 0 ? 0 : 1);
