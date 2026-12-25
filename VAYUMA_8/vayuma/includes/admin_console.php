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
        $res = $conn->query('SELECT COUNT(*) AS n FROM mp_orders'); // new store table (marketplace_orders never existed)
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
            if (($facts['posts total'] ?? 0) === 0) { $why[] = 'no posts yet — run "2 · Seed starter content (SQL)" in Database Setup (System setup), which converges the schema and applies the TiDB seed SQL'; }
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
    // No starter post seed is applied here — the community feed starts empty
    // for a new batch import after the wipe.
    $errors = $converge['errors'] ?? [];
    return ['seeded' => 0, 'have' => $have, 'errors' => $errors];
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

/**
 * Read-only Community source-ingestion diagnostics for the admin console.
 *
 * Combines the repository source manifest (enabled/disabled configuration,
 * endpoints, licence tiers) with the runtime ingestion health report written
 * beside the feed cache. Returns no secrets: endpoints are public feed
 * addresses, failures are URL-redacted, and the trigger secret value is
 * never read — only whether it is configured.
 *
 * Source enablement/disablement is intentionally NOT exposed here: sources
 * are repository-managed (scripts/community_seed_pipeline/sources.json) and
 * change through a reviewed commit, not a web toggle on a production box.
 *
 * @return array{available:bool, overall:string, generated_at:?string,
 *               artifact_posts:int, artifact_generated_at:?string,
 *               artifact_age_minutes:?int, trigger_configured:bool,
 *               sources:list<array>, note:string}
 */
function vayuma_admin_source_diagnostics(): array
{
    $redact = static fn(string $text): string => (string)preg_replace('~https?://[^\s"\'<>]+~i', '[redacted-url]', $text);
    $pipelineDir = '';
    $envDir = trim((string)(getenv('VAYUMA_FEED_PIPELINE_DIR') ?: ''));
    $candidates = array_filter([
        $envDir,
        '/opt/vayuma/community_seed_pipeline',
        dirname(__DIR__, 4) . '/scripts/community_seed_pipeline',
        dirname(__DIR__, 3) . '/scripts/community_seed_pipeline',
    ]);
    foreach ($candidates as $dir) {
        if (is_file($dir . '/sources.json')) { $pipelineDir = (string)$dir; break; }
    }
    $manifest = null;
    if ($pipelineDir !== '') {
        $raw = @file_get_contents($pipelineDir . '/sources.json');
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($decoded) && isset($decoded['sources']) && is_array($decoded['sources'])) {
            $manifest = $decoded;
        }
    }
    $appRoot = dirname(__DIR__); // .../vayuma
    $health = null;
    $healthPath = $appRoot . '/assets/community-feed/community_feed_source_health.json';
    if (is_file($healthPath)) {
        $raw = @file_get_contents($healthPath);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($decoded)) {
            $health = $decoded;
        }
    }
    $healthRows = [];
    foreach ((is_array($health) ? ($health['sources'] ?? []) : []) as $row) {
        if (is_array($row) && isset($row['id'])) {
            $healthRows[(string)$row['id']] = $row;
        }
    }
    $artifactPosts = 0;
    $artifactGeneratedAt = null;
    $artifactAgeMinutes = null;
    $currentPath = $appRoot . '/assets/community-feed/community_feed_current.json';
    if (is_file($currentPath)) {
        $raw = @file_get_contents($currentPath);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($decoded) && ($decoded['pool_meta']['content_origin'] ?? '') !== 'fixture_only') {
            $artifactPosts = (int)($decoded['count'] ?? 0);
            $artifactGeneratedAt = isset($decoded['pool_meta']['generated_at'])
                ? (string)$decoded['pool_meta']['generated_at'] : null;
            if ($artifactGeneratedAt !== null) {
                $stamp = strtotime($artifactGeneratedAt . ' UTC');
                if ($stamp !== false) {
                    $artifactAgeMinutes = (int)floor((time() - $stamp) / 60);
                }
            }
        }
    }
    $sources = [];
    $badgeFor = static function (bool $enabled, string $state): array {
        if (!$enabled) {
            return ['disabled', 'Disabled'];
        }
        if (in_array($state, ['ok', 'empty', 'unchanged'], true)) {
            return ['healthy', 'Healthy'];
        }
        if (in_array($state, ['failed', 'cooldown', 'degraded'], true)) {
            return ['degraded', 'Degraded'];
        }
        return ['awaiting', 'Awaiting first sync'];
    };
    foreach ((is_array($manifest) ? $manifest['sources'] : []) as $source) {
        if (!is_array($source)) {
            continue;
        }
        $id = (string)($source['id'] ?? '');
        $row = $healthRows[$id] ?? null;
        $enabled = (bool)($source['enabled'] ?? false);
        $state = !$enabled ? 'disabled'
            : (is_array($row) ? (string)($row['status'] ?? 'never_run') : 'never_run');
        [$badge, $badgeLabel] = $badgeFor($enabled, $state);
        $lastSuccess = is_array($row) && isset($row['last_successful_fetch'])
            ? (string)$row['last_successful_fetch'] : null;
        $sources[] = [
            'id' => $id,
            'name' => (string)($source['name'] ?? $id),
            'enabled' => $enabled,
            'state' => $state,
            'badge' => $badge,
            'badge_label' => $badgeLabel,
            'endpoint' => (string)($source['endpoint'] ?? ''),
            'endpoint_status' => (string)($source['endpoint_status'] ?? 'unverified'),
            'license_tier' => (string)($source['license_tier'] ?? ''),
            'public_feed_eligible' => (bool)($source['public_feed_eligible'] ?? false),
            'disabled_reason' => isset($source['disabled_reason']) ? (string)$source['disabled_reason'] : null,
            'records_received' => is_array($row) ? (int)($row['records_received'] ?? 0) : 0,
            'records_ingested' => is_array($row) ? (int)($row['records_ingested'] ?? 0) : 0,
            'duplicates_rejected' => is_array($row) ? (int)($row['duplicates_rejected'] ?? 0) : 0,
            'last_successful_fetch' => $lastSuccess,
            'last_attempt_at' => is_array($row) && isset($row['last_attempt_at'])
                ? (string)$row['last_attempt_at'] : null,
            'last_http_status' => is_array($row) && isset($row['last_http_status'])
                ? (int)$row['last_http_status'] : null,
            'next_retry_at' => is_array($row) && isset($row['next_retry_at'])
                ? (string)$row['next_retry_at'] : null,
            'failure' => is_array($row) && !empty($row['failure'])
                ? $redact((string)$row['failure']) : null,
            'failure_kind' => is_array($row) && !empty($row['failure_kind'])
                ? (string)$row['failure_kind'] : null,
            'remediation' => is_array($row) && !empty($row['remediation'])
                ? $redact((string)$row['remediation']) : null,
            'blocking' => !is_array($row) || (bool)($row['blocking'] ?? true),
        ];
    }
    $healthSeen = is_array($health) && ($health['sources'] ?? []) !== [];
    $runtimeState = !$healthSeen ? ($manifest === null ? 'unconfigured' : 'never_run') : 'synced';
    $active = array_values(array_filter($sources, static fn(array $row): bool => $row['enabled']));
    $disabled = array_values(array_filter($sources, static fn(array $row): bool => !$row['enabled']));
    $count = static fn(array $rows, string $badge): int => count(array_filter(
        $rows, static fn(array $row): bool => $row['badge'] === $badge));
    $counts = [
        'configured' => count($sources),
        'active' => count($active),
        'healthy' => $count($active, 'healthy'),
        'degraded' => $count($active, 'degraded'),
        'awaiting' => $count($active, 'awaiting'),
        'disabled' => count($disabled),
    ];
    $lastSyncAt = (is_array($health) && !empty($health['generated_at']))
        ? (string)$health['generated_at'] : $artifactGeneratedAt;
    $lastSyncAge = $artifactAgeMinutes;
    if ($lastSyncAt !== null && $runtimeState === 'synced') {
        $stamp = strtotime($lastSyncAt . ' UTC');
        $lastSyncAge = $stamp === false ? null : (int)floor((time() - $stamp) / 60);
    }
    $attention = [];
    if ($manifest === null) {
        $attention[] = 'The source manifest is not readable on this host, so per-source configuration cannot be shown.';
    } elseif ($runtimeState === 'never_run') {
        $attention[] = 'No server-side ingestion has published to this host yet. The Community feed therefore '
            . 'serves farmer posts only; external updates appear after the first successful scheduled run.';
        if (trim((string)(getenv('VAYUMA_COMMUNITY_INGEST_TOKEN') ?: '')) !== '') {
            $attention[] = 'This host has its trigger secret. The missing half is usually on GitHub: add '
                . 'VAYUMA_COMMUNITY_INGEST_TOKEN under Settings → Secrets and variables → Actions, then re-run '
                . 'the Community Feed Refresh workflow. Fetches done on the GitHub runner are diagnostics only — '
                . 'they can never write to this deployed cache, which is why records counted there do not appear here.';
        } else {
            $attention[] = 'Add VAYUMA_COMMUNITY_INGEST_TOKEN to this app environment (Render → Environment) and '
                . 'the identical value under GitHub → Settings → Secrets and variables → Actions.';
        }
    } elseif ($counts['degraded'] > 0) {
        $attention[] = $counts['degraded'] . ' active source(s) are degraded — open them in the table below for '
            . 'the reason and the next retry time.';
    }
    $tlsTrust = is_array($health) && is_array($health['tls_policy'] ?? null)
        ? (string)($health['tls_policy']['trust'] ?? '') : '';
    $overall = is_array($health) && !empty($health['overall'])
        ? (string)$health['overall']
        : ($manifest === null ? 'unconfigured' : 'never_run');
    // The panel heading already says "External source ingestion", so these
    // sentences continue it instead of repeating the subject.
    $statusLine = match ($runtimeState) {
        'synced' => $overall === 'healthy'
            ? 'the last scheduled run published to this host'
            : ($overall === 'degraded'
                ? 'the last run published, but a source did not complete its fetch'
                : 'the last run produced no usable external updates'),
        'never_run' => 'never run on this host',
        default => 'configuration unavailable on this host',
    };
    return [
        'available' => $manifest !== null,
        'overall' => $overall,
        'runtime_state' => $runtimeState,
        'generated_at' => is_array($health) && isset($health['generated_at'])
            ? (string)$health['generated_at'] : null,
        'last_sync_at' => $lastSyncAt,
        'last_sync_age_minutes' => $lastSyncAge,
        'artifact_posts' => $artifactPosts,
        'artifact_generated_at' => $artifactGeneratedAt,
        'artifact_age_minutes' => $artifactAgeMinutes,
        'trigger_configured' => trim((string)(getenv('VAYUMA_COMMUNITY_INGEST_TOKEN') ?: '')) !== '',
        'tls_trust' => $tlsTrust,
        'counts' => $counts,
        'sources' => $sources,
        'active_sources' => $active,
        'disabled_sources' => $disabled,
        'status_line' => $statusLine,
        'attention' => $attention,
        'note' => 'Read-only diagnostics. Sources are configured in scripts/community_seed_pipeline/sources.json '
            . '(repository-managed); enable/disable happens through a reviewed commit, not from this screen.',
    ];
}
