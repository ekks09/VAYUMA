<?php
declare(strict_types=1);

/**
 * Canonical For You page builder. The single delivery path for the default For You feed:
 * the API endpoint (api/community/feed.php) and the server-rendered boot snapshot
 * (community.php) both call vayuma_cm_foryou_merged_page(), so the first HTML page and every
 * API page follow the same ranking, research slots, cursor and generation rules.
 *
 * Feed artifacts are not read here. The artifact lane is not selected for For You
 * (see api/community/feed.php), so there is one merge implementation, not two.
 *
 * Loads the DB-backed modules it needs. Requiring this file opens no connection by itself.
 */
require_once __DIR__ . '/Feed.php';
require_once __DIR__ . '/mixed_feed.php';
require_once __DIR__ . '/mixed_feed_db.php';
require_once __DIR__ . '/foryou_merge.php';

/**
 * Default For You (tab=foryou, sort new|best, no query/type/circle), one generation.
 * Dispatch and merge rules live in lib/community/foryou_merge.php (vayuma_fy_handle). The farmer
 * lane is the unchanged personalised deck (vayuma_cf_foryou) at a fixed page size; eligible
 * research joins on the same cursor. The generation is the screen key that seeds the farmer deck.
 */
function vayuma_cm_foryou_merged_page(mysqli $conn, array $feedProfile, string $cursorRaw, string $generationRaw): array
{
    $pid = trim((string)($feedProfile['id'] ?? ''));   // decimal string: BIGINT UNSIGNED, never (int)
    $farmerFetch = static function (?string $farmerCursor, string $gen) use ($conn, $feedProfile): array {
        $page = vayuma_cf_foryou($conn, $feedProfile, $farmerCursor, VAYUMA_FY_FARMER_PAGE, 'best', $gen);
        return ['posts' => is_array($page['posts'] ?? null) ? $page['posts'] : [], 'next_cursor' => (string)($page['next_cursor'] ?? '')];
    };
    // Research is only needed for a fresh or merged walk; a farmer-only continuation skips the read.
    $pool = [];
    if ($cursorRaw === '' || vayuma_fy_is_merged_cursor($cursorRaw)) {
        $pool = vayuma_mf_drop_hidden_research(
            vayuma_cm_fetch_approved_research_posts($conn, null),
            vayuma_mf_hidden_research_keys($conn, $pid)
        );
    }
    return vayuma_fy_handle($farmerFetch, $pool, $cursorRaw !== '' ? $cursorRaw : null, $generationRaw);
}
