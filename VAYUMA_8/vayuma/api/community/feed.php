<?php
/** VAYUMA Community rebuild — feed (spec §8). Envelope: {ok,data|error}. */
session_start();
require_once __DIR__ . '/../../lib/community/core.php';
require_once __DIR__ . '/../../lib/community/Feed.php';
require_once __DIR__ . '/../../lib/setup_databases.php';

vayuma_cm_method('GET');

/* ---------------------------------------------------------------------------
 * 2026-12-13 (user: "no way to use the 50000 posts... feed totally fails...
 * it never reaches the DB; merge auto-deploys on Render"): this endpoint
 * SELF-HEALS. Before serving it creates any missing community tables from the
 * repo's idempotent migrations and bulk-loads the 50,000+ post corpus until
 * the live database is full — so merge -> deploy -> the feed fills itself with
 * zero manual steps. Every statement below runs inside the catch: a broken
 * database answers with a JSON envelope (never an HTML 500 that the client
 * misreads as "You're offline").
 * ------------------------------------------------------------------------ */
try {
    $boot = vayuma_setup_autoload($conn, 700);

    vayuma_cm_require_tables($conn);
    $conn->set_charset('utf8mb4');
    $uid = vayuma_cm_user_id();
    $profile = vayuma_cm_profile($conn);
    if (!$profile) {
        // Guest / no handle yet: serve the VC pool (read-only is allowed).
        $profile = ['id' => 0, 'county' => null];
    }
    $tab = (string)($_GET['tab'] ?? 'foryou');
    $sort = (string)($_GET['sort'] ?? 'best');
    $range = (string)($_GET['range'] ?? 'all');
    $circle = strtolower((string)($_GET['circle'] ?? ''));
    $cursor = (string)($_GET['cursor'] ?? '');
    $postType = (string)($_GET['type'] ?? '');
    $query = trim((string)($_GET['q'] ?? ''));
    $limit = max(1, min(VAYUMA_CM_PAGE_MAX, (int)($_GET['limit'] ?? VAYUMA_CM_PAGE_DEFAULT)));

    /* Screen Deck key (2026-12-12): every surface (tab + sort + circle) walks its
     * own feed deck so two screens never show the same slice at the same time.
     * An optional per-load nonce (client) additionally separates two open tabs of
     * the SAME surface; the key persists through the cursor. */
    $screen = strtolower(trim((string)($_GET['screen'] ?? '')));
    if ($screen === '') {
        $screen = $tab . ($circle !== '' ? ':' . $circle : '') . ($sort !== 'best' ? ':' . $sort : '');
    }
    $nonce = substr(preg_replace('/[^a-z0-9]/i', '', (string)($_GET['nonce'] ?? '')), 0, 12);
    if ($nonce !== '') {
        $screen .= '#' . $nonce;
    }

    if (array_key_exists('since_id', $_GET)) {
        $out = vayuma_cf_newer($conn, $profile, (int)$_GET['since_id'], $limit, $tab === 'circle' ? $circle : null, $postType, $query, $tab === 'following');
    } elseif ($postType !== '' || $query !== '') {
        $out = vayuma_cf_recent($conn, $profile, $cursor, $limit, $tab === 'circle' ? $circle : null, $postType, $query, $sort, $range, $tab === 'following');
        $out['tab'] = $tab;
    } elseif ($tab === 'following') {
        $out = vayuma_cf_following($conn, $profile, $cursor, $limit, $screen);
    } elseif ($tab === 'circle' && $circle !== '' && $sort === 'new') {
        $out = vayuma_cf_recent($conn, $profile, $cursor, $limit, $circle, $postType, $query);
        $out['tab'] = 'circle';
    } elseif ($tab === 'circle' && $circle !== '') {
        $out = vayuma_cf_circle($conn, $profile, $circle, $sort, $range, $cursor, $limit, $screen);
    } elseif ($sort === 'new') {
        $out = vayuma_cf_recent($conn, $profile, $cursor, $limit, null, $postType, $query);
    } else {
        $out = vayuma_cf_foryou($conn, $profile, $cursor, $limit, $sort, $screen);
    }
    if (is_array($out)) {
        // Honest loading progress: the client shows "N of 50,000+ loaded".
        $out['boot'] = $boot;
    }
    vayuma_cm_json(true, $out);
} catch (Throwable $feedError) {
    // Always answer with the JSON envelope — an HTML 500 reads as a network
    // error on the client (2026-12-13 user: community "reports offline").
    error_log('VAYUMA community feed unavailable: ' . $feedError->getMessage());
    // Missing tables/columns are a SETUP problem — say so, with the fix path.
    if ($feedError instanceof mysqli_sql_exception) {
        vayuma_cm_fail('migrate', 'Community database setup is required — run Admin > Database Setup (or apply the community setup SQL), then refresh.', 503);
    }
    vayuma_cm_fail('server', 'Feed temporarily unavailable.', 503);
}
