<?php

/**
 * Personalised For You, merged with VAYUMA Research, on one stable cursor.
 *
 * Pure functions only: no database, no session. The farmer lane is injected as a callable so
 * the merge can be tested with a fake farmer deck. Production wires vayuma_cf_foryou() in.
 *
 * Design (see docs/community_tidb_render_handoff.md, section 9):
 *  - The farmer lane keeps its seeded personalised ranking (vayuma_cf_foryou, unchanged). It is
 *    always requested with the same page size, so its slot quotas and deck walk never change
 *    between pages of one generation.
 *  - Research candidates are ordered by sha256(generation|post_key). Each generation has its
 *    own order; within one generation the order never changes.
 *  - Research occupies one position in every RESEARCH_EVERY positions of the page, at an offset
 *    chosen by the generation. A page is FARMER_PAGE farmer items plus at most RESEARCH_CAP
 *    research items.
 *  - Research pagination is keyset on the rank tuple "rank|post_key", so a page never repeats or
 *    skips a research item, and newly eligible research ranks into the next generation only.
 *  - The cursor carries the generation, the farmer cursor, the last research tuple and a context
 *    hash. A cursor from another generation or context is rejected, not silently reinterpreted.
 */

const VAYUMA_FY_FARMER_PAGE = 30;
const VAYUMA_FY_RESEARCH_EVERY = 6;
const VAYUMA_FY_RESEARCH_CAP = 6;      // = FARMER_PAGE / (RESEARCH_EVERY - 1)
const VAYUMA_FY_CURSOR_VERSION = 3;
const VAYUMA_FY_POOL_LIMIT = 200;      // research candidates considered per generation

/** A generation id from the client. Anything unusual collapses to a fixed value (never random). */
function vayuma_fy_generation(?string $nonce): string
{
    $nonce = (string)$nonce;
    return preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $nonce) === 1 ? $nonce : 'default';
}

/** Position offset of research within a page, derived from the generation. */
function vayuma_fy_offset(string $generation): int
{
    return (int)hexdec(substr(hash('sha256', $generation . '|offset'), 0, 8)) % VAYUMA_FY_RESEARCH_EVERY;
}

/** Deterministic rank tuple for one research post in one generation. */
function vayuma_fy_rank(string $generation, string $postKey): string
{
    return substr(hash('sha256', $generation . '|research|' . $postKey), 0, 16) . '|' . $postKey;
}

/** Valid research post keys: external ids. Anything else is dropped from the pool. */
function vayuma_fy_valid_key(string $key): bool
{
    return $key !== '' && strlen($key) <= 128 && preg_match('/^[A-Za-z0-9_.:\-]{1,128}$/D', $key) === 1;
}

/**
 * Order research candidates for one generation. Duplicates and invalid keys are removed.
 * Returns a list of posts, each annotated with '_rk' (its rank tuple).
 *
 * @param array<int,mixed> $posts
 * @return array<int,array<string,mixed>>
 */
function vayuma_fy_order_research(array $posts, string $generation): array
{
    $seen = [];
    $ranked = [];
    foreach ($posts as $post) {
        if (!is_array($post)) continue;
        $key = (string)($post['post_key'] ?? '');
        if (!vayuma_fy_valid_key($key) || isset($seen[$key])) continue;
        $seen[$key] = true;
        $post['_rk'] = vayuma_fy_rank($generation, $key);
        $ranked[] = $post;
    }
    usort($ranked, static fn(array $a, array $b): int => strcmp($a['_rk'], $b['_rk']));
    return $ranked;
}

/** Research items whose rank tuple comes after the cursor tuple. */
function vayuma_fy_after(array $ordered, string $cursorRank): array
{
    if ($cursorRank === '') return $ordered;
    return array_values(array_filter($ordered, static fn(array $p): bool => strcmp((string)$p['_rk'], $cursorRank) > 0));
}

/**
 * Cursor state. $raw is the opaque token from the client, or null for the first page.
 * Returns null when the token is malformed or belongs to another context or version.
 *
 * @return array{g:string,f:string,r:string,c:string}|null
 */
function vayuma_fy_decode_cursor(?string $raw, string $context, string $generation): ?array
{
    if ($raw === null || $raw === '') {
        return ['g' => $generation, 'f' => '', 'r' => '', 'c' => $context];
    }
    if (strlen($raw) > 2048) return null;
    $json = base64_decode(strtr($raw, '-_', '+/'), true);
    $data = is_string($json) ? json_decode($json, true) : null;
    if (!is_array($data) || (int)($data['v'] ?? 0) !== VAYUMA_FY_CURSOR_VERSION) return null;
    $g = (string)($data['g'] ?? '');
    $f = (string)($data['f'] ?? '');
    $r = (string)($data['r'] ?? '');
    $c = (string)($data['c'] ?? '');
    if ($c !== $context) return null;
    if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $g) !== 1) return null;
    if (strlen($f) > 1024) return null;
    if ($r !== '' && preg_match('/^[0-9a-f]{16}\|[A-Za-z0-9_.:\-]{1,128}$/D', $r) !== 1) return null;
    return ['g' => $g, 'f' => $f, 'r' => $r, 'c' => $c];
}

/** @param array{g:string,f:string,r:string,c:string} $state */
function vayuma_fy_encode_cursor(array $state): string
{
    $json = json_encode(['v' => VAYUMA_FY_CURSOR_VERSION, 'g' => $state['g'], 'f' => $state['f'], 'r' => $state['r'], 'c' => $state['c']], JSON_UNESCAPED_SLASHES);
    return rtrim(strtr(base64_encode((string)$json), '+/', '-_'), '=');
}

/** Stable context for one feed view. A cursor issued for another view is rejected. */
function vayuma_fy_context(string $tab, string $sort): string
{
    return substr(hash('sha256', 'foryou-merge|' . $tab . '|' . $sort), 0, 24);
}

/**
 * Merge one page. Farmer items keep their order; research items are placed at the generation's
 * offset positions. Every farmer item on the page is placed (none are lost). Research is capped.
 *
 * @param array<int,array<string,mixed>> $farmer   farmer posts in the lane's order
 * @param array<int,array<string,mixed>> $research research posts in rank order (already after cursor)
 * @return array{posts:array<int,array<string,mixed>>,research_taken:int,research_last:string,farmer_taken:int}
 */
function vayuma_fy_merge(array $farmer, array $research, int $offset): array
{
    $out = [];
    $fi = 0; $ri = 0; $researchTaken = 0; $last = '';
    $farmerCount = count($farmer);
    $researchCount = count($research);
    $limit = VAYUMA_FY_FARMER_PAGE + VAYUMA_FY_RESEARCH_CAP;
    for ($p = 0; $p < $limit; $p++) {
        if ($fi >= $farmerCount && ($ri >= $researchCount || $researchTaken >= VAYUMA_FY_RESEARCH_CAP)) break;
        $canResearch = $ri < $researchCount && $researchTaken < VAYUMA_FY_RESEARCH_CAP;
        $isSlot = ($p % VAYUMA_FY_RESEARCH_EVERY) === $offset;
        if ($canResearch && ($isSlot || $fi >= $farmerCount)) {
            $item = $research[$ri++];
            $last = (string)$item['_rk'];
            $researchTaken++;
            unset($item['_rk']);
            $out[] = $item;
        } elseif ($fi < $farmerCount) {
            $out[] = $farmer[$fi++];
        } else {
            break;
        }
    }
    return ['posts' => $out, 'research_taken' => $researchTaken, 'research_last' => $last, 'farmer_taken' => $fi];
}

/** True when a raw token is a merged (v3) cursor, decodable or not. */
function vayuma_fy_is_merged_cursor(string $raw): bool
{
    if ($raw === '' || strlen($raw) > 2048) return false;
    $json = base64_decode(strtr($raw, '-_', '+/'), true);
    $data = is_string($json) ? json_decode($json, true) : null;
    return is_array($data) && (int)($data['v'] ?? 0) === VAYUMA_FY_CURSOR_VERSION;
}

/**
 * Build one merged For You page from a decoded state.
 * Farmer exhaustion is recorded as the sentinel 'END' so the farmer deck is never restarted.
 * When research is exhausted the farmer cursor is returned unchanged (pass-through).
 *
 * @param callable(?string,string):array{posts:array,next_cursor:string} $farmerFetch
 * @param array<int,array<string,mixed>> $researchPool
 * @param array{g:string,f:string,r:string,c:string} $state
 * @return array{posts:array,next_cursor:string,has_more:bool,generation:string,research_taken:int}
 */
function vayuma_fy_build_page(callable $farmerFetch, array $researchPool, array $state): array
{
    $generation = $state['g'];
    $farmerDone = $state['f'] === 'END';
    $farmerPosts = [];
    $farmerNext = '';
    if (!$farmerDone) {
        $farmerPage = $farmerFetch($state['f'] !== '' ? $state['f'] : null, $generation);
        $farmerPosts = is_array($farmerPage['posts'] ?? null) ? $farmerPage['posts'] : [];
        $farmerNext = (string)($farmerPage['next_cursor'] ?? '');
    }
    $farmerHasMore = !$farmerDone && $farmerNext !== '' && count($farmerPosts) > 0;

    // Research is the pool in rank order, after the cursor. A farmer post with a research key is
    // dropped so one record never appears in both lanes.
    $ordered = vayuma_fy_order_research($researchPool, $generation);
    $researchKeys = [];
    foreach ($ordered as $r) $researchKeys[(string)$r['post_key']] = true;

    $farmerClean = [];
    $farmerSeen = [];
    foreach ($farmerPosts as $post) {
        if (!is_array($post)) continue;
        $key = (string)($post['post_key'] ?? '');
        if ($key !== '' && (isset($researchKeys[$key]) || isset($farmerSeen[$key]))) continue;
        if ($key !== '') $farmerSeen[$key] = true;
        $farmerClean[] = $post;
    }

    $after = vayuma_fy_after($ordered, $state['r']);
    $merged = vayuma_fy_merge($farmerClean, $after, vayuma_fy_offset($generation));
    $researchHasMore = count($after) > $merged['research_taken'];
    $hasMore = $farmerHasMore || $researchHasMore;

    if (!$hasMore) {
        $next = '';
    } elseif (!$researchHasMore) {
        // Research is exhausted for this generation: the farmer cursor passes through unchanged.
        $next = $farmerNext;
    } else {
        $next = vayuma_fy_encode_cursor([
            'g' => $generation,
            'f' => $farmerHasMore ? $farmerNext : 'END',
            'r' => $merged['research_last'] !== '' ? $merged['research_last'] : $state['r'],
            'c' => $state['c'],
        ]);
    }
    return [
        'posts' => $merged['posts'],
        'next_cursor' => $next,
        'has_more' => $hasMore,
        'generation' => $generation,
        'research_taken' => $merged['research_taken'],
    ];
}

/**
 * Single entry point for the For You lane (used by the endpoint and by the tests).
 *  - no cursor, or a merged (v3) cursor: merged walk; invalid v3 tokens return ['invalid' => true].
 *  - any other cursor with a generation: farmer-only continuation at the same fixed page size,
 *    used after research is exhausted (pass-through cursors). Research is never repeated.
 * Callers without a generation handle plain legacy cursors themselves (unchanged behaviour).
 *
 * @param callable(?string,string):array{posts:array,next_cursor:string} $farmerFetch
 * @return array{invalid:bool,posts?:array,next_cursor?:string,has_more?:bool,generation?:string}
 */
function vayuma_fy_handle(callable $farmerFetch, array $researchPool, ?string $cursorRaw, string $generationRaw): array
{
    $generation = vayuma_fy_generation($generationRaw);
    $raw = (string)($cursorRaw ?? '');
    if ($raw === '' || vayuma_fy_is_merged_cursor($raw)) {
        $state = vayuma_fy_decode_cursor($raw !== '' ? $raw : null, vayuma_fy_context('foryou', 'best'), $generation);
        if ($state === null) return ['invalid' => true];
        // A cursor issued earlier keeps its own generation id.
        $page = vayuma_fy_build_page($farmerFetch, $researchPool, $state);
        return ['invalid' => false, 'posts' => $page['posts'], 'next_cursor' => $page['next_cursor'], 'has_more' => $page['has_more'], 'generation' => $page['generation']];
    }
    $page = $farmerFetch($raw, $generation);
    $posts = is_array($page['posts'] ?? null) ? $page['posts'] : [];
    $next = (string)($page['next_cursor'] ?? '');
    return ['invalid' => false, 'posts' => $posts, 'next_cursor' => $next, 'has_more' => $next !== '' && count($posts) > 0, 'generation' => $generation];
}
