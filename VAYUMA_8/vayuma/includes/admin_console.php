<?php
/**
 * VAYUMA Admin Console — inline Market + Community management for the Admin
 * Portal inside Staff Access (2026-12-13 user: "redefine my Admin controlls
 * for better management ... Market control and Community especially").
 *
 * Every write is admin-gated by the caller and audited through
 * vayuma_account_audit. Listing statuses match the LIVE schema enum:
 * available | sold | removed. The old paused status never existed in the
 * live enum and silently failed — it is banned from this console.
 */
require_once __DIR__ . '/account_admin.php';
// The community/feed + setup libraries live in lib/ (not includes/): these
// paths must resolve or the require fatals the whole Staff Access page
// ("this page did not finish loading"). core.php supplies the vayuma_cm_*
// helpers Feed.php calls.
require_once __DIR__ . '/../lib/community/core.php';
require_once __DIR__ . '/../lib/community/Feed.php';
require_once __DIR__ . '/../lib/setup_databases.php';

/** Overview counts for the portal strip. Missing tables read as 0. */
function vayuma_ac_overview(mysqli $conn): array
{
    $out = ['users' => 0, 'farmers' => 0, 'buyers' => 0, 'listings_active' => 0,
        'listings_removed' => 0, 'orders' => 0, 'posts' => 0, 'posts_published' => 0,
        'posts_pending' => 0, 'circles' => 0];
    $probe = [
        'users' => 'SELECT COUNT(*) AS n FROM users',
        'farmers' => "SELECT COUNT(*) AS n FROM users WHERE role = 'farmer'",
        'buyers' => "SELECT COUNT(*) AS n FROM users WHERE role IN ('buyer','consumer')",
        'listings_active' => "SELECT COUNT(*) AS n FROM produce_listings WHERE status = 'available'",
        'listings_removed' => "SELECT COUNT(*) AS n FROM produce_listings WHERE status = 'removed'",
        'posts' => 'SELECT COUNT(*) AS n FROM community_posts',
        'posts_published' => "SELECT COUNT(*) AS n FROM community_posts WHERE status = 'published'",
        'posts_pending' => "SELECT COUNT(*) AS n FROM community_posts WHERE status = 'pending_review'",
        'circles' => 'SELECT COUNT(*) AS n FROM community_circles',
    ];
    foreach ($probe as $key => $sql) {
        try {
            $res = $conn->query($sql);
            if ($res) { $row = $res->fetch_assoc(); $out[$key] = (int)($row['n'] ?? 0); $res->free(); }
        } catch (Throwable $ignored) { $out[$key] = 0; }
    }
    try {
        $res = $conn->query('SELECT COUNT(*) AS n FROM marketplace_orders');
        if ($res) { $row = $res->fetch_assoc(); $out['orders'] = (int)($row['n'] ?? 0); $res->free(); }
    } catch (Throwable $ignored) { $out['orders'] = 0; }
    return $out;
}

/** Latest listings for the market control table. */
function vayuma_ac_listings(mysqli $conn, int $limit = 12): array
{
    $rows = [];
    try {
        $res = $conn->query('SELECT id, farmer_id, produce_name, quantity, unit, price_per_unit, location, status, created_at FROM produce_listings ORDER BY id DESC LIMIT ' . max(1, min(50, $limit)));
        while ($res && ($r = $res->fetch_assoc())) { $rows[] = $r; }
    } catch (Throwable $ignored) { $rows = []; }
    return $rows;
}

/** Set a listing status to a value the LIVE enum actually accepts. */
function vayuma_ac_listing_set_status(mysqli $conn, int $actorId, int $listingId, string $status): array
{
    if ($listingId < 1) return ['ok' => false, 'message' => 'That listing was not found.'];
    if (!in_array($status, ['available', 'sold', 'removed'], true)) return ['ok' => false, 'message' => 'Unsupported listing status.'];
    $stmt = $conn->prepare('UPDATE produce_listings SET status = ? WHERE id = ? LIMIT 1');
    if (!$stmt) return ['ok' => false, 'message' => 'Market control is temporarily unavailable.'];
    $stmt->bind_param('si', $status, $listingId);
    $ok = $stmt->execute();
    $touched = $stmt->affected_rows;
    $stmt->close();
    if (!$ok) return ['ok' => false, 'message' => 'The change could not be saved.'];
    try {
        vayuma_account_audit($conn, $actorId, $actorId, 'market_listing_' . $status, 'listing #' . $listingId . ' -> ' . $status);
    } catch (Throwable $ignored) { /* audit must not undo a saved change */ }
    $message = $touched > 0
        ? ($status === 'removed' ? 'Listing removed from the market.' : ($status === 'sold' ? 'Listing marked sold.' : 'Listing restored to the market.'))
        : 'Listing already in that state.';
    return ['ok' => true, 'message' => $message];
}

/** Community totals + corpus progress. */
function vayuma_ac_community_stats(mysqli $conn): array
{
    $out = ['total' => 0, 'published' => 0, 'pending' => 0, 'hidden' => 0, 'circles' => 0];
    foreach ([['total', 'SELECT COUNT(*) AS n FROM community_posts'],
              ['published', "SELECT COUNT(*) AS n FROM community_posts WHERE status = 'published'"],
              ['pending', "SELECT COUNT(*) AS n FROM community_posts WHERE status = 'pending_review'"],
              ['hidden', "SELECT COUNT(*) AS n FROM community_posts WHERE status IN ('hidden','removed')"],
              ['circles', 'SELECT COUNT(*) AS n FROM community_circles']] as [$key, $sql]) {
        try {
            $res = $conn->query($sql);
            if ($res) { $row = $res->fetch_assoc(); $out[$key] = (int)($row['n'] ?? 0); $res->free(); }
        } catch (Throwable $ignored) { $out[$key] = 0; }
    }
    return $out;
}

/**
 * Feed health: run the REAL For You feed and report what it returns, so the
 * admin can SEE why the community is empty instead of guessing.
 */
function vayuma_ac_feed_probe(mysqli $conn): array
{
    $probe = ['rows' => 0, 'error' => '', 'at' => date('Y-m-d H:i:s'), 'facts' => []];
    $one = static function (string $sql) use ($conn): int {
        try {
            $res = $conn->query($sql);
            if ($res && ($r = $res->fetch_assoc())) { $n = (int)array_values($r)[0]; $res->free(); return $n; }
        } catch (Throwable $ignored) {}
        return -1;
    };
    // 2026-12-14 (user: "find out why repo has no posts available"): the probe
    // used to guess — now it counts every link in the chain so the admin can
    // SEE the broken one (rows imported, published, author-joined, circles).
    $facts = [
        'posts total' => $one('SELECT COUNT(*) FROM community_posts'),
        'published' => $one("SELECT COUNT(*) FROM community_posts WHERE status = 'published'"),
        'with a live author (feed join)' => $one('SELECT COUNT(*) FROM community_posts p JOIN community_profiles a ON a.id = p.author_id'),
        'author profiles' => $one('SELECT COUNT(*) FROM community_profiles'),
        'circles' => $one('SELECT COUNT(*) FROM community_circles'),
        'vc_market (alert/market slots)' => $one("SELECT COUNT(*) FROM community_posts WHERE post_type IN ('vc_alert','vc_market') AND status = 'published'"),
        'vc_guide (circle slots)' => $one("SELECT COUNT(*) FROM community_posts WHERE post_type = 'vc_guide' AND status = 'published'"),
    ];
    $probe['facts'] = $facts;
    try {
        $page = vayuma_cf_foryou($conn, ['id' => 0, 'county' => null], null, 12, 'best');
        $probe['rows'] = is_array($page) && isset($page['posts']) ? count($page['posts']) : 0;
        if ($probe['rows'] === 0) {
            $why = [];
            if (($facts['posts total'] ?? 0) === 0) { $why[] = 'no posts yet — press "Seed starter content" (TiDB SQL seeds) in the Community control'; }
            elseif (($facts['published'] ?? 0) === 0) { $why[] = 'rows exist but none are published'; }
            if (($facts['with a live author (feed join)'] ?? -1) >= 0 && ($facts['with a live author (feed join)'] ?? 0) < ($facts['published'] ?? 0)) {
                $why[] = 'published posts are orphaned (author profile missing)';
            }
            if (($facts['circles'] ?? 0) === 0) { $why[] = 'no circles seeded'; }
            $probe['error'] = $why
                ? 'The feed returned no posts: ' . implode('; ', $why) . '.'
                : 'The feed returned no posts although the tables look populated — check the branch filters (risk tier / unseen / valid_until).';
        }
    } catch (Throwable $e) {
        $probe['error'] = 'Feed error: ' . $e->getMessage();
    }
    return $probe;
}

/**
 * Community starter content on demand (2026-12-15 fresh start).
 * Runs the community convergence: self-heals the schema and idempotently
 * INSERT IGNOREs the starter field notes shipped as TiDB SQL in the
 * community rebuild migration. No files, no corpus — TiDB is the source.
 * Returns ['seeded'=>int, 'have'=>int, 'errors'=>array].
 */
function vayuma_ac_seed_starter(mysqli $conn): array
{
    $converge = vayuma_setup_community_converge($conn);
    $have = 0;
    $res = $conn->query('SELECT COUNT(*) AS n FROM community_posts');
    if ($res) { $row = $res->fetch_assoc(); $have = (int)($row['n'] ?? 0); $res->free(); }
    /* T64: flood the feed with the real farming knowledge base (50k posts). */
    require_once __DIR__ . '/../lib/community_knowledge_seed.php';
    $kn = vayuma_ck_seed($conn);
    $have = max($have, (int)($kn['have'] ?? 0));
    $errors = $converge['errors'] ?? [];
    foreach ((array)($kn['errors'] ?? []) as $knErr) {
        $errors[] = $knErr;
    }
    return ['seeded' => (int)($kn['seeded'] ?? $have), 'have' => $have, 'errors' => $errors];
}
function vayuma_ac_pending_posts(mysqli $conn, int $limit = 8): array
{
    $rows = [];
    try {
        $res = $conn->query("SELECT id, title, post_type, circle_slug, risk_tier, created_at FROM community_posts WHERE status = 'pending_review' ORDER BY id DESC LIMIT " . max(1, min(30, $limit)));
        while ($res && ($r = $res->fetch_assoc())) { $rows[] = $r; }
    } catch (Throwable $ignored) { $rows = []; }
    return $rows;
}

/** Publish or reject a pending post. 'removed' = soft delete (spec enum). */
function vayuma_ac_moderate_post(mysqli $conn, int $actorId, int $postId, string $action): array
{
    if ($postId < 1) return ['ok' => false, 'message' => 'That post was not found.'];
    $status = $action === 'publish' ? 'published' : ($action === 'reject' ? 'removed' : '');
    if ($status === '') return ['ok' => false, 'message' => 'Unsupported moderation action.'];
    $stmt = $conn->prepare("UPDATE community_posts SET status = ? WHERE id = ? AND status = 'pending_review' LIMIT 1");
    if (!$stmt) return ['ok' => false, 'message' => 'Community control is temporarily unavailable.'];
    $stmt->bind_param('si', $status, $postId);
    $ok = $stmt->execute();
    $touched = $stmt->affected_rows;
    $stmt->close();
    if (!$ok) return ['ok' => false, 'message' => 'The change could not be saved.'];
    try {
        vayuma_account_audit($conn, $actorId, $actorId, 'community_post_' . ($action === 'publish' ? 'published' : 'rejected'), 'post #' . $postId);
    } catch (Throwable $ignored) { }
    return ['ok' => true, 'message' => $touched > 0
        ? ($action === 'publish' ? 'Post published to the community.' : 'Post rejected and removed.')
        : 'That post is no longer pending.'];
}
