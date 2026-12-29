<?php
/**
 * VAYUMA Community — feed (decoupled, zero external links, ranked + diversified).
 *
 * Reads posts from artifacts/community_feed_current.json (produced by
 * scripts/community_seed_pipeline/refresh_feed.py) instead of community_posts.
 * Social metrics come from community_post_metrics; caller's vote from
 * community_post_votes; exposure/anti-repeat from community_feed_exposure.
 *
 * Ranking: Seeded Exploration + Recency + Anti-Repetition.
 *   - Per-open jitter from user_id + device_id + time_bucket (HMAC/SHA-256)
 *   - Recent-exposure penalty (community_feed_exposure ring buffer)
 *   - MMR spacing: max 2 consecutive from same circle_slug / desk_label
 *   - 25-35% exploration slots for lesser-seen circles
 *   - Recency lane (new posts) interleaved above discovery lane
 *
 * Query params: circle, limit (1-50), cursor, mode (ranked|latest|shuffle),
 * session_nonce, device_id, since_ts, since_seq, poll=1, include_posts=1,
 * new_cursor, exclude_keys (bounded).
 *
 * Card fields are strictly allowlisted:
 *   post_key, circle_slug, title, summary, body_paragraphs, image_path,
 *   image_alt, published_at, desk_label, upvotes, downvotes, score,
 *   user_vote, comment_count, bookmarked.
 * Envelope metadata adds pool/session versions, stable timestamp+sequence
 * cursors, pagination flags, and bounded new-post counts/cursors.
 * Zero http(s):// links — fails closed with HTTP 500 on violation.
 *
 * Envelope: { ok, data | error }.
 */
require_once __DIR__ . '/../../lib/community/feed_artifact.php';

/*
 * 2026-12-22 — the source-less community engine. Reading the feed is what keeps it
 * alive: at most one tick per interval wins the lease and publishes due VAYUMA desk
 * prompts into quiet circles. No cron, no CI, no ingestion secret, no artifact —
 * none of which can run on the free tier. Failures are logged and swallowed: a
 * broken heartbeat must never take the feed down (2026-12-14 outage rule).
 */
function vayuma_cm_feed_heartbeat_tick($conn): void
{
    if (!empty($GLOBALS['VAYUMA_CM_SKIP_HEARTBEAT'])) return;   // tests + poll requests opt out
    try {
        // Loaded here, not at the top of the file: lib/community/heartbeat.php pulls
        // core.php → config/db.php, and feed.php's CLI artifact test hook runs before any
        // database exists. Requiring it eagerly made that hook emit connection warnings.
        require_once __DIR__ . '/../../lib/community/heartbeat.php';
        vayuma_cm_heartbeat_tick($conn);
    } catch (Throwable $tickError) {
        error_log('VAYUMA community heartbeat tick skipped: ' . $tickError->getMessage());
    }
}

/*
 * File-level integration hook for the offline fixture workflow. It is CLI-only
 * and must never bypass authentication or DB-backed ranking on an HTTP request.
 */
if (PHP_SAPI === 'cli' && getenv('VAYUMA_COMMUNITY_FEED_ARTIFACT_TEST') === '1') {
    $testArtifactPath = getenv('VAYUMA_COMMUNITY_FEED_ARTIFACT_TEST_PATH');
    $artifactResult = vayuma_cm_load_feed_artifact(
        is_string($testArtifactPath) && $testArtifactPath !== '' ? $testArtifactPath : null,
        true
    );
    header('Content-Type: application/json; charset=utf-8');
    if (empty($artifactResult['ok'])) {
        http_response_code(503);
        fwrite(STDERR, "HTTP_STATUS=503\n");
        echo json_encode(['ok' => false, 'error' => [
            'code' => (string)($artifactResult['code'] ?? 'server'),
            'message' => (string)($artifactResult['message'] ?? 'Community feed artifact is unavailable.'),
        ]], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
    $artifact = $artifactResult['artifact'];
    fwrite(STDERR, "HTTP_STATUS=200\n");
    echo json_encode(['ok' => true, 'data' => [
        'posts' => $artifact['posts'],
        'count' => count($artifact['posts']),
        'pool_version' => (string)($artifact['pool_meta']['cursor_version'] ?? ''),
    ]], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

session_start();
require_once __DIR__ . '/../../lib/community/core.php';
vayuma_cm_request_id();
set_exception_handler(static function (Throwable $error): void {
    vayuma_cm_log_failure('feed_uncaught', $error, 503, ['dependency' => 'community_database']);
    vayuma_cm_fail('server', 'Community feed is temporarily unavailable. Please retry shortly.', 503);
});
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../lib/community/Feed.php';
require_once __DIR__ . '/../../lib/community/mixed_feed_db.php';
require_once __DIR__ . '/../../lib/community/foryou_merge.php';
require_once __DIR__ . '/../../lib/community/foryou_provider.php';
vayuma_cm_method('GET');
$conn->set_charset('utf8mb4');

$uid = vayuma_cm_user_id();
$profile = vayuma_cm_profile($conn);
$pid = trim((string)($profile['id'] ?? ''));   // decimal string end-to-end (BIGINT UNSIGNED)

/**
 * Serve the established database-backed Community feed when the generated
 * public artifact is unavailable, or when the requested view needs social
 * identity/following semantics. This reuses Feed.php's moderation, block,
 * hidden-post, ranking, diversity and cursor rules; it never fabricates posts.
 */
/**
 * Allowlisted output shape for one post (shared by the default feed and the mixed lane).
 * Every text field passes strip_external_links_php(); research images are attached only
 * when the post is a research post with a verified image object.
 */
function vayuma_cm_feed_serialize_post(array $p, array $m, int $userVote, bool $bookmarked): array
{
    $pk = (string)($p['post_key'] ?? '');
    $body = strip_external_links_php((string)($p['body'] ?? ''));
    $rawParas = is_array($p['body_paragraphs'] ?? null) ? $p['body_paragraphs'] : [$body];
    $paras = [];
    foreach ($rawParas as $paragraph) {
        if (!is_string($paragraph)) {
            continue;
        }
        $cleanParagraph = strip_external_links_php($paragraph);
        if ($cleanParagraph !== '') {
            $paras[] = $cleanParagraph;
        }
    }
    $rawImagePath = (string)($p['image_url'] ?? '');
    $imagePath = vayuma_cm_is_local_image_path($rawImagePath) ? $rawImagePath : '';
    $postType = strtolower(trim((string)($p['post_type'] ?? $p['type'] ?? '')));
    if (!in_array($postType, ['farmer_live', 'vc_guide', 'vc_alert', 'vc_market'], true)) {
        $postType = match (strtolower(trim((string)($p['flair'] ?? '')))) {
            'alert' => 'vc_alert',
            'market' => 'vc_market',
            default => 'vc_guide',
        };
    }
    $flair = strtolower(trim((string)($p['flair'] ?? '')));
    if (!in_array($flair, ['question', 'guide', 'alert', 'success', 'market', 'tip'], true)) {
        $flair = match ($postType) {
            'vc_alert' => 'alert', 'vc_market' => 'market', default => 'guide',
        };
    }
    $createdAt = strip_external_links_php((string)($p['created_at'] ?? ''));
    $deskLabel = strip_external_links_php((string)($p['desk_label'] ?? 'VAYUMA Desk'));
    $sourceName = strip_external_links_php((string)($p['source_name'] ?? $deskLabel));
    $sourceTitle = strip_external_links_php((string)($p['source_title'] ?? ($p['title'] ?? '')));
    $licenseTier = strip_external_links_php((string)($p['source_license_tier'] ?? ''));
    $sourceLicense = match ($licenseTier) {
        'cc_by_4_0_attribution_required' => 'CC BY 4.0 (attribution required)',
        default => $licenseTier,
    };
    $authorOut = null;
    if (is_array($p['author'] ?? null)) {
        $authorOut = [
            'handle' => strip_external_links_php((string)($p['author']['handle'] ?? '')),
            'display_name' => strip_external_links_php((string)($p['author']['display_name'] ?? '')),
            'is_official' => !empty($p['author']['is_official']),
            'is_following' => !empty($p['author']['is_following']),
            'is_external' => !empty($p['author']['is_external']),
        ];
    } elseif (str_starts_with((string)($p['source_id'] ?? ''), 'research:')) {
        $authorOut = ['handle' => '', 'display_name' => $sourceName, 'is_official' => false, 'is_following' => false, 'is_external' => true];
    }
    $row = [
        'post_key' => $pk,
        'author' => $authorOut,
        'type' => $postType,
        'flair' => $flair,
        'circle_slug' => strip_external_links_php((string)($p['circle_slug'] ?? '')),
        'title' => strip_external_links_php((string)($p['title'] ?? '')),
        'summary' => $body,
        'body_paragraphs' => $paras,
        'image_path' => $imagePath,
        'image_alt' => strip_external_links_php((string)($p['title'] ?? '')),
        'published_at' => $createdAt,
        'created_at' => $createdAt,
        'display_time' => vayuma_cm_display_time($postType, $createdAt),
        'desk_label' => $deskLabel,
        'source_id' => strip_external_links_php((string)($p['source_id'] ?? '')),
        'source_name' => $sourceName,
        'source_title' => $sourceTitle,
        'source_license_tier' => $licenseTier,
        'source_type' => strip_external_links_php((string)($p['source_type'] ?? '')),
        'source' => ['name' => $sourceName, 'title' => $sourceTitle,
            'url' => str_starts_with((string)($p['source_id'] ?? ''), 'research:') ? (string)($p['source_url'] ?? '') : '',
            'license' => $sourceLicense, 'year' => null],
        'county' => strip_external_links_php((string)($p['county_tag'] ?? $p['county'] ?? '')),
        'risk_tier' => strip_external_links_php((string)($p['risk_tier'] ?? 'A')),
        'image_w' => is_numeric($p['image_w'] ?? null) ? (int)$p['image_w'] : null,
        'image_h' => is_numeric($p['image_h'] ?? null) ? (int)$p['image_h'] : null,
        'upvotes' => (int)$m['upvotes'],
        'downvotes' => (int)$m['downvotes'],
        'score' => (int)$m['score'],
        'user_vote' => $userVote,
        'comment_count' => (int)$m['comment_count'],
        'bookmarked' => $bookmarked ? 1 : 0,
    ];
    // Verified research image only (research_image.php). Limited to the research lane so
    // user posts keep their existing image_path handling.
    if (is_array($p['image'] ?? null) && str_starts_with((string)($p['source_id'] ?? ''), 'research:')) {
        $row['image'] = $p['image'];
    }
    return $row;
}

/**
 * Mixed lane (explicit opt-in: ?feed=mixed). Farmer posts and verified research posts
 * are merged BEFORE pagination, with keyset cursors on both sides (see
 * docs/community_mixed_feed_architecture.md). Never reads the artifact, never calls an
 * external provider. Existing default requests do not reach this function.
 */
function vayuma_cm_feed_mixed_response(mysqli $conn, ?array $profile): never
{
    $feedProfile = is_array($profile) ? $profile : ['id' => 0];
    // community_profiles.id is BIGINT UNSIGNED. vayuma_mf_build_page() keeps an int parameter (the
    // legacy Feed.php call chain is typed int and interpolates the value as decimal digits; no
    // mysqli 'i' bind touches it). The only hazard is a saturating cast above PHP_INT_MAX, so an
    // out-of-range or malformed id fails closed to 0: no per-user rows, never a wrong user's rows.
    $rawPid = trim((string)($feedProfile['id'] ?? ''));
    $pid = (preg_match('/^[1-9][0-9]{0,18}$/D', $rawPid) === 1 && (strlen($rawPid) < 19 || strcmp($rawPid, (string)PHP_INT_MAX) <= 0))
        ? (int)$rawPid
        : 0;
    $sort = strtolower(trim((string)($_GET['sort'] ?? 'new')));
    $geo = strtolower(trim((string)($_GET['geo'] ?? '')));
    $circle = strtolower(trim((string)($_GET['circle'] ?? '')));
    $tab = strtolower(trim((string)($_GET['tab'] ?? 'foryou')));
    $limit = max(1, min(50, (int)($_GET['limit'] ?? VAYUMA_CM_PAGE_DEFAULT)));
    $cursor = (string)($_GET['cursor'] ?? '');
    if (!in_array($sort, ['new', 'trending'], true)) {
        vayuma_cm_fail('unsupported_sort', 'Sort must be new or trending.', 400);
    }
    if (!in_array($geo, ['', 'kenya', 'county'], true)) {
        vayuma_cm_fail('unsupported_geo', 'Geography filter must be kenya, county or empty.', 400);
    }
    if (!vayuma_mf_valid_tab($tab)) {
        vayuma_cm_fail('unsupported_tab', 'Tab must be foryou, following or me.', 400);
    }
    // County refinement: only a name from the closed 47-county list, and only with geo=county.
    $county = '';
    if ($geo === 'county') {
        $canonicalCounty = vayuma_mf_county_from_param((string)($_GET['county'] ?? ''));
        if ($canonicalCounty === null) {
            vayuma_cm_fail('unsupported_county', 'County is not on the Kenya county list.', 400);
        }
        $county = $canonicalCounty;
    }
    // Circle: one slug or a comma-separated group (e.g. the Crops group), as the default feed
    // accepts. Each slug is validated, the list is capped, and it is normalised before use.
    if ($circle !== '') {
        $slugs = array_values(array_unique(array_filter(array_map('trim', explode(',', $circle)), 'strlen')));
        foreach ($slugs as $slug) {
            if (preg_match('/^[a-z0-9_-]{1,32}$/D', $slug) !== 1) {
                vayuma_cm_fail('invalid_circle', 'Circle is not valid.', 400);
            }
        }
        if (count($slugs) > 20) {
            vayuma_cm_fail('invalid_circle', 'Too many circles in one filter.', 400);
        }
        sort($slugs);
        $circle = implode(',', $slugs);
    }
    if (strlen($cursor) > VAYUMA_MF_CURSOR_MAX_BYTES) {
        vayuma_cm_fail('invalid_cursor', 'This page link is not valid. Reload the feed.', 400);
    }
    $grants = vayuma_research_source_grants(vayuma_cm_publisher_manifest() ?? []);
    try {
        $page = vayuma_mf_build_page($conn, $pid, ['sort' => $sort, 'geo' => $geo, 'circle' => $circle, 'tab' => $tab, 'county' => $county],
            $cursor !== '' ? $cursor : null, $limit, $grants, 'vayuma_cm_display_time', time());
    } catch (Throwable $error) {
        vayuma_cm_log_failure('feed_mixed', $error, 503, ['dependency' => 'community_database']);
        vayuma_cm_fail('server', 'Community feed is temporarily unavailable. Please retry shortly.', 503);
    }
    if ($page === null) {
        vayuma_cm_fail('invalid_cursor', 'This page link has expired or does not match the current filters. Reload the feed.', 400);
    }
    // Same output stage as the default feed: farmer posts are normalised exactly as the
    // database lane does, research posts keep source_id, source_url and the verified image,
    // every post passes vayuma_cm_feed_serialize_post(), and the zero-link assertion fails closed.
    $farmerIds = [];
    foreach ($page['posts'] as $post) {
        if (($post['content_type'] ?? '') !== 'research') $farmerIds[] = (int)($post['id'] ?? 0);
    }
    $metrics = vayuma_mf_farmer_metrics($conn, $farmerIds);
    $page['posts'] = vayuma_mf_drop_hidden_research(
        $page['posts'],
        vayuma_mf_hidden_research_keys($conn, trim((string)($profile['id'] ?? '')))
    );
    $out = [];
    foreach ($page['posts'] as $post) {
        if (($post['content_type'] ?? '') === 'research') {
            $pk = (string)($post['post_key'] ?? '');
            $out[] = vayuma_cm_feed_serialize_post(vayuma_mf_research_card($post), ['upvotes' => 0, 'downvotes' => 0, 'score' => 0, 'comment_count' => 0], 0, false);
            continue;
        }
        $pk = (string)($post['post_key'] ?? '');
        $m = $metrics[$pk] ?? ['upvotes' => 0, 'downvotes' => 0, 'score' => (int)($post['score'] ?? 0), 'comment_count' => (int)($post['comment_count'] ?? 0)];
        $out[] = vayuma_cm_feed_serialize_post(vayuma_cm_feed_normalize_db_post($post), $m,
            (int)($post['my_vote'] ?? 0), !empty($post['saved']));
    }
    $serialized = json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($serialized) || vayuma_cm_contains_prohibited_reference($out)) {
        error_log('VAYUMA community mixed feed zero-link violation detected');
        vayuma_cm_fail('server', 'Feed failed safety check.', 500);
    }
    vayuma_cm_json(true, [
        'posts' => $out,
        'next_cursor' => $page['next_cursor'],
        'has_more' => $page['has_more'],
        'circle' => $circle,
        'geo' => $geo,
        'mode' => $sort,
        'ranking' => $page['mode'],
        'count' => count($out),
        'pool_version' => 'database-mixed',
        'session_nonce' => substr((string)($_GET['session_nonce'] ?? ''), 0, 64),
        'since_ts' => '',
        'since_seq' => '',
        'new_count' => 0,
        'new_has_more' => false,
        'new_cursor' => '',
    ]);
}


function vayuma_cm_feed_database_response(mysqli $conn, ?array $profile): never
{
    $feedProfile = is_array($profile) ? $profile : ['id' => 0, 'county' => ''];
    $tab = strtolower(trim((string)($_GET['tab'] ?? 'foryou')));
    $sort = strtolower(trim((string)($_GET['sort'] ?? 'new')));
    $range = strtolower(trim((string)($_GET['range'] ?? 'all')));
    $circle = strtolower(trim((string)($_GET['circle'] ?? '')));
    $postType = strtolower(trim((string)($_GET['type'] ?? $_GET['post_type'] ?? '')));
    if (!in_array($postType, ['farmer_live', 'vc_guide', 'vc_alert', 'vc_market'], true)) $postType = '';
    $query = trim((string)($_GET['q'] ?? ''));
    $query = function_exists('mb_substr') ? mb_substr($query, 0, 80, 'UTF-8') : substr($query, 0, 80);
    $limit = max(1, min(50, (int)($_GET['limit'] ?? VAYUMA_CM_PAGE_DEFAULT)));
    $cursor = (string)($_GET['cursor'] ?? '');
    if (strlen($cursor) > 512) $cursor = '';
    $followingOnly = $tab === 'following';
    $isPoll = (string)($_GET['poll'] ?? '') === '1' && (string)($_GET['since_ts'] ?? '') !== '';
    $includeNew = (string)($_GET['include_posts'] ?? '') === '1' && (string)($_GET['since_ts'] ?? '') !== '';
    $sinceRaw = strtolower(trim((string)($_GET['since_seq'] ?? '')));
    $sinceId = preg_match('/^[a-f0-9]{1,16}$/D', $sinceRaw) ? (int)hexdec($sinceRaw) : 0;
    $newCursorRaw = strtolower(trim((string)($_GET['new_cursor'] ?? '')));
    $beforeId = preg_match('/^[a-f0-9]{1,16}$/D', $newCursorRaw) ? (int)hexdec($newCursorRaw) : 0;

    try {
        $feed = null;
        if ($isPoll || $includeNew) {
            $newer = vayuma_cf_newer(
                $conn, $feedProfile, $sinceId, $includeNew ? min(50, $limit) : 1,
                $circle !== '' ? $circle : null, $postType, $query, $followingOnly, $includeNew ? $beforeId : 0,
                $tab === 'me' ? max(0, (int)($feedProfile['id'] ?? 0)) : null
            );
            $latest = $newer['posts'][0] ?? null;
            $latestId = (int)($newer['head_id'] ?? $sinceId);
            $latestTs = is_array($latest) ? (string)($latest['created_at'] ?? '') : (string)($_GET['since_ts'] ?? '');
            if ($includeNew) {
                $newRows = is_array($newer['posts'] ?? null) ? $newer['posts'] : [];
                $more = (int)($newer['new_count'] ?? 0) > count($newRows);
                $data = [
                    'posts' => $newRows,
                    'new_count' => (int)($newer['new_count'] ?? 0),
                    'new_has_more' => $more,
                    'new_cursor' => $newRows ? sprintf('%016x', (int)($newRows[count($newRows) - 1]['id'] ?? 0)) : '',
                    'since_ts' => $latestTs,
                    'since_seq' => sprintf('%016x', max(0, $latestId)),
                ];
                vayuma_cm_json(true, $data);
            }
            vayuma_cm_json(true, [
                'has_new' => (int)($newer['new_count'] ?? 0) > 0,
                'new_count' => (int)($newer['new_count'] ?? 0),
                'latest_published_at' => $latestTs,
                'since_ts' => $latestTs,
                'since_seq' => sprintf('%016x', max(0, $latestId)),
                'pool_version' => 'database-fallback',
                'session_nonce' => (string)($_GET['session_nonce'] ?? ''),
            ]);
        }

        if ($tab === 'me' && $query === '' && $postType === '' && $circle === '') {
            // Own posts: first-class "Me" feed, newest first.
            $feed = vayuma_cf_recent(
                $conn, $feedProfile, $cursor !== '' ? $cursor : null, $limit,
                null, '', '', 'new', 'all', false, false,
                max(0, (int)($feedProfile['id'] ?? 0))
            );
        } elseif ($circle !== '' && $query === '' && $postType === '') {
            $circleSort = in_array($sort, ['new', 'best', 'top'], true) ? $sort : 'best';
            $feed = vayuma_cf_circle($conn, $feedProfile, $circle, $circleSort, $range, $cursor !== '' ? $cursor : null, $limit, (string)($_GET['nonce'] ?? ''));
        } elseif ($followingOnly && $query === '' && $postType === '' && $circle === '' && $sort === 'new') {
            $feed = vayuma_cf_following($conn, $feedProfile, $cursor !== '' ? $cursor : null, $limit, (string)($_GET['nonce'] ?? ''));
        } elseif ($tab === 'foryou' && in_array($sort, ['new', 'best'], true) && $query === '' && $postType === '' && $circle === '') {
            // Default For You: the seeded farmer deck plus eligible research on one cursor and one
            // generation (lib/community/foryou_merge.php). Pre-deploy cursors without a generation
            // keep the exact previous continuation (no research repeat, no change to the deck).
            $generationRaw = (string)($_GET['generation'] ?? '');
            if ($cursor !== '' && $generationRaw === '' && !vayuma_fy_is_merged_cursor($cursor)) {
                $feed = vayuma_cf_foryou($conn, $feedProfile, $cursor, $limit, 'best', (string)($_GET['nonce'] ?? ''));
            } else {
                $merged = vayuma_cm_foryou_merged_page($conn, $feedProfile, $cursor, $generationRaw !== '' ? $generationRaw : (string)($_GET['nonce'] ?? ''));
                if ($merged['invalid']) {
                    vayuma_cm_fail('invalid_cursor', 'This feed cursor is no longer valid. Refresh the feed to continue.', 400);
                }
                $feed = ['posts' => $merged['posts'], 'next_cursor' => $merged['next_cursor'], 'generation' => $merged['generation']];
                $mergedForYou = true;
            }
        } else {
            $feed = vayuma_cf_recent(
                $conn, $feedProfile, $cursor !== '' ? $cursor : null, $limit,
                $circle !== '' ? $circle : null, $postType, $query,
                in_array($sort, ['new', 'best', 'top'], true) ? $sort : 'new', $range,
                $followingOnly, false
            );
        }
        if (!is_array($feed) || !is_array($feed['posts'] ?? null)) {
            throw new RuntimeException('Community database feed returned an invalid result');
        }
        $posts = $feed['posts'];
        // Merge approved mirrored/external posts (research lane) into the
        // database fallback feed. The artifact lane normally serves these;
        // when no artifact exists they must still appear so the community
        // is not empty of externally sourced content. Excluded from 'me'
        // (own posts) and 'following' (followed farmers only) views.
        // Research is merged on the first page only (see vayuma_mf_include_research_on_page):
        // appending it on every cursor page repeated the same cards across pages.
        $mergedForYou = $mergedForYou ?? false;
        $includeResearch = !$mergedForYou && vayuma_mf_include_research_on_page($tab, $followingOnly, $cursor);
        if ($includeResearch) {
            $researchPosts = vayuma_mf_drop_hidden_research(
                vayuma_cm_fetch_approved_research_posts($conn, $circle !== '' ? $circle : null),
                vayuma_mf_hidden_research_keys($conn, trim((string)($feedProfile['id'] ?? '')))
            );
            $existingPostKeys = array_fill_keys(
                array_map(static fn($p) => (string)($p['post_key'] ?? ''), $posts),
                true
            );
            foreach ($researchPosts as $rp) {
                $pk = (string)($rp['post_key'] ?? '');
                if ($pk === '' || isset($existingPostKeys[$pk])) {
                    continue;
                }
                $existingPostKeys[$pk] = true;
                $posts[] = $rp;
            }
        }
        $exclude = array_values(array_filter(array_map('trim', explode(',', (string)($_GET['exclude_keys'] ?? ''))), static fn($key) => preg_match('/^[1-9][0-9]{0,18}$/D', $key)));
        if ($exclude) {
            $excludeSet = array_fill_keys(array_slice($exclude, 0, 60), true);
            $posts = array_values(array_filter($posts, static fn($post) => !isset($excludeSet[(string)($post['id'] ?? '')])));
        }
        $latestTs = '';
        $latestId = 0;
        foreach ($posts as $post) {
            $postId = (int)($post['id'] ?? 0);
            if ($postId > $latestId) {
                $latestId = $postId;
                $latestTs = (string)($post['created_at'] ?? '');
            }
        }
        $nextCursor = (string)($feed['next_cursor'] ?? '');
        // Same fail-closed safety assertion as the mixed lane and the artifact lane: the merged
        // For You page is returned only when no prohibited link or target shape is present.
        if (!empty($mergedForYou) && vayuma_cm_contains_prohibited_reference($posts)) {
            error_log('VAYUMA community merged For You zero-link violation detected');
            throw new RuntimeException('feed_zero_link_violation');
        }
        $data = [
            'posts' => $posts,
            'next_cursor' => $nextCursor,
            'has_more' => $nextCursor !== '',
            'generation' => (string)($feed['generation'] ?? ''),
            'circle' => $circle,
            'mode' => $sort,
            'count' => count($posts),
            'pool_version' => 'database-fallback',
            'session_nonce' => (string)($_GET['session_nonce'] ?? ''),
            'since_ts' => $latestTs,
            'since_seq' => $latestId > 0 ? sprintf('%016x', $latestId) : '',
            'new_count' => 0,
            'new_has_more' => false,
            'new_cursor' => '',
        ];
        vayuma_cm_json(true, $data);
    } catch (Throwable $error) {
        vayuma_cm_log_failure('feed_database_fallback', $error, 503, ['dependency' => 'community_database']);
        vayuma_cm_fail('server', 'Community feed is temporarily unavailable. Please retry shortly.', 503);
    }
}

// Feed preferences and per-open session metadata use the existing tables only.
$feedPreferences = ['preferred_circles' => [], 'feed_mode' => 'ranked'];
if ($uid > 0) {
    try {
        $stmt = $conn->prepare('SELECT preferred_circles, feed_mode FROM community_feed_preferences WHERE user_id = ? LIMIT 1');
        $stmt->bind_param('i', $uid);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($row = ($result ? $result->fetch_assoc() : null)) {
            $decodedCircles = json_decode((string)($row['preferred_circles'] ?? ''), true);
            $feedPreferences['preferred_circles'] = is_array($decodedCircles)
                ? array_values(array_filter(array_map(static fn($v) => strtolower(trim((string)$v)), $decodedCircles), static fn($v) => preg_match('/^[a-z0-9_-]{1,64}$/', $v)))
                : [];
            $feedPreferences['feed_mode'] = in_array(($row['feed_mode'] ?? ''), ['ranked', 'latest', 'shuffle'], true)
                ? (string)$row['feed_mode'] : 'ranked';
        }
        $stmt->close();
    } catch (Throwable $e) {
        // Preference table may be absent in a partially migrated local install.
    }
}

// --- Parse query params ------------------------------------------------------
$circle   = strtolower(trim((string)($_GET['circle'] ?? '')));
$typeFilter = strtolower(trim((string)($_GET['type'] ?? $_GET['post_type'] ?? '')));
if (!in_array($typeFilter, ['farmer_live', 'vc_guide', 'vc_alert', 'vc_market'], true)) $typeFilter = '';
$queryFilter = trim((string)($_GET['q'] ?? ''));
if (function_exists('mb_substr')) $queryFilter = mb_substr($queryFilter, 0, 80, 'UTF-8');
else $queryFilter = substr($queryFilter, 0, 80);
$limit    = max(1, min(VAYUMA_CM_PAGE_MAX, (int)($_GET['limit'] ?? VAYUMA_CM_PAGE_DEFAULT)));
$cursor   = (string)($_GET['cursor'] ?? '');
$offset   = $cursor === '' ? max(0, min(10000, (int)($_GET['offset'] ?? 0))) : 0;
$mode     = strtolower(trim((string)($_GET['mode'] ?? $feedPreferences['feed_mode'])));
$session  = substr((string)($_GET['session_nonce'] ?? ''), 0, 64);
$deviceId = substr((string)($_GET['device_id'] ?? ''), 0, 64);
$sinceTs  = (string)($_GET['since_ts'] ?? '');
$sinceSeq = (string)($_GET['since_seq'] ?? '');

/*
 * 2026-12-22 — keep the community alive without any external pipeline. Only a genuine
 * first-page feed read ticks the engine: polls, "new since" checks, search and
 * pagination are high-frequency and stay read-only. The wrapper swallows every error,
 * so a broken heartbeat can never 500 or empty the feed (2026-12-14 outage rule).
 */
if ($cursor === '' && $queryFilter === '' && $sinceTs === ''
    && (string)($_GET['poll'] ?? '') !== '1' && (string)($_GET['include_posts'] ?? '') !== '1') {
    vayuma_cm_feed_heartbeat_tick($conn);
}
$excludeRaw = (string)($_GET['exclude_keys'] ?? '');
$includeNewPosts = (string)($_GET['include_posts'] ?? '') === '1' && $sinceTs !== '';
$isPollRequest = (string)($_GET['poll'] ?? '') === '1' && $sinceTs !== '';
$newPostsCursor = strtolower(trim((string)($_GET['new_cursor'] ?? '')));
if (!preg_match('/^[a-f0-9]{16,64}$/', $newPostsCursor)) $newPostsCursor = '';
$newPostCount = 0;
$newPostsHasMore = false;

if (!in_array($mode, ['ranked', 'latest', 'shuffle'], true)) {
    $mode = in_array($feedPreferences['feed_mode'], ['ranked', 'latest', 'shuffle'], true)
        ? $feedPreferences['feed_mode'] : 'ranked';
}
if ($session === '' || !preg_match('/^[a-zA-Z0-9_-]{16,64}$/', $session)) {
    $session = bin2hex(random_bytes(16));
}
if ($deviceId !== '' && !preg_match('/^[a-zA-Z0-9_-]{16,64}$/', $deviceId)) {
    $deviceId = '';
}

// Bounded exclude_keys (max 60, comma-separated post_keys)
$excludeKeys = [];
if ($excludeRaw !== '') {
    $parts = array_slice(array_unique(array_map('trim', explode(',', $excludeRaw))), 0, 60);
    foreach ($parts as $pk) {
        if (preg_match('/^[a-f0-9]{16,64}$/', $pk)) {
            $excludeKeys[] = $pk;
        }
    }
}

// --- Mixed lane (explicit opt-in) -------------------------------------------
if (strtolower(trim((string)($_GET['feed'] ?? ''))) === 'mixed') {
    vayuma_cm_feed_mixed_response($conn, $profile);
}

// --- Artifact lane (disabled for the public API) -----------------------------------
// Artifact selection is OFF. Reasons (release 2026-12-28):
//  - For You is served by the canonical merged provider (lib/community/foryou_provider.php). The
//    artifact lane below appends research and merges farmer posts with its own ordering and cursor,
//    which is a second feed implementation.
//  - Artifact posts come from the Python pipeline with only the SOURCE-level public_feed_eligible
//    flag. They have no per-record editorial review, so serving them would bypass the research
//    editorial gate (see lib/community/research_policy.php).
// The loader, the artifact generation pipeline and this lane are kept for future integration. Set
// this constant to true only after artifacts pass the same per-record gates as the database.
const VAYUMA_FEED_ARTIFACT_SELECTION = false;
$artifactResult = VAYUMA_FEED_ARTIFACT_SELECTION
    ? vayuma_cm_load_feed_artifact()
    : ['ok' => false, 'code' => 'artifact_selection_disabled'];
$requestedTab = strtolower(trim((string)($_GET['tab'] ?? 'foryou')));
$requestedSort = strtolower(trim((string)($_GET['sort'] ?? 'new')));
$cursorUsesArtifactKey = $cursor === '' || preg_match('/^[a-f0-9]{16,64}$/D', $cursor);
$needsDatabaseFeed = !VAYUMA_FEED_ARTIFACT_SELECTION
    || empty($artifactResult['ok'])
    || $requestedTab === 'foryou'
    || $requestedTab === 'following'
    || $requestedTab === 'me'
    || $circle !== ''
    || $requestedSort !== 'new'
    || !$cursorUsesArtifactKey;
if ($needsDatabaseFeed) {
    $failureCode = (string)($artifactResult['code'] ?? '');
    if (VAYUMA_FEED_ARTIFACT_SELECTION && empty($artifactResult['ok'])) {
        // The checked-in artifacts are explicitly marked fixture-only. They
        // must not be served to users, but the established moderated DB feed
        // remains a safe source when available.
        vayuma_cm_log_failure('feed_artifact_load', new RuntimeException('feed artifact unavailable'), 200, [
            'dependency' => 'community_feed_artifact', 'stage' => $failureCode,
        ]);
    }
    vayuma_cm_feed_database_response($conn, $profile);
}
if (!empty($artifactResult['fallback'])) {
    error_log('VAYUMA community feed using validated pool artifact fallback');
}
$artifact = $artifactResult['artifact'];
$poolMeta = $artifact['pool_meta'];
$posts = $artifact['posts'];

// Editorially approved publisher metadata is a first-class feed lane. Excerpts
// are the bounded RSS/API metadata field; article pages and images are never
// fetched here. The four gates are rechecked at read time, so stale artifacts
// or an incomplete admin decision cannot expose a staged item.
try {
    if (vayuma_cm_table_exists($conn, 'community_research_sources')) {
        $researchGrants = vayuma_research_source_grants(vayuma_cm_publisher_manifest() ?? []);
        $research = $conn->query("SELECT external_id,source_name,source_url,title,excerpt,published_at,category,harvested_at,
            content_format,source_image_url,image_rights_status,image_width,image_height,image_attribution,image_licence,image_kind
            FROM community_research_sources
            WHERE editorial_status='approved' AND source_terms_status='reviewed_allowed'
              AND image_rights_status IN ('verified_reusable','not_provided') AND public_feed_eligible=1
            ORDER BY COALESCE(published_at,harvested_at) DESC, external_id DESC LIMIT 10000");
        while ($research && ($item = $research->fetch_assoc())) {
            // One canonical research post (research_feed.php), projected to the card shape
            // this serializer reads. Both retrieval paths share the same mapper.
            $canonical = vayuma_cm_research_db_post_from_row($item, 0, $researchGrants, 'vayuma_cm_display_time');
            if ($circle !== '' && $circle !== (string)($canonical['circle']['slug'] ?? '')) continue;
            // The attribution link is carried from the row explicitly. The canonical mapper
            // already sets it from the same column; this keeps the source link visible on the
            // card even if the projection is ever changed.
            $posts[] = array_merge(vayuma_mf_research_card($canonical), ['source_url' => (string)$item['source_url']]);
        }
        if ($research) $research->free();
    }
} catch (Throwable $researchError) {
    error_log('VAYUMA Community research feed lane unavailable: ' . get_class($researchError));
}

// --- Farmer posts are first-class ------------------------------------------
// Merge the freshest moderated database posts into the artifact discovery
// lane (16-hex farmer keys vs 64-hex sha2 keys never collide), so new posts
// appear in All without clearing storage and external + farmer content share
// one ranked feed. One failing source (artifact or database) must not fail
// the other: both merges are best-effort with logged errors.
try {
    $dbRecent = vayuma_cf_recent($conn, $feedProfile, null, 40, null, '', '', 'new', 'all', false, false);
    $existingKeys = [];
    foreach ($posts as $artifactPost) {
        if (is_array($artifactPost)) { $existingKeys[(string)($artifactPost['post_key'] ?? '')] = true; }
    }
    foreach (($dbRecent['posts'] ?? []) as $dbPost) {
        if (!is_array($dbPost) || (string)($dbPost['post_key'] ?? '') === '') { continue; }
        $normalized = vayuma_cm_feed_normalize_db_post($dbPost);
        if ($normalized['post_key'] === '' || isset($existingKeys[$normalized['post_key']])) { continue; }
        $existingKeys[$normalized['post_key']] = true;
        $posts[] = $normalized;
    }
} catch (Throwable $e) {
    error_log('VAYUMA community feed database merge skipped: ' . $e->getMessage());
}

// Hidden external posts: the id-keyed hidden table covers farmer posts in
// the database views; artifact-backed posts hide by post_key (migration 023).
if ($uid > 0) {
    try {
        require_once __DIR__ . '/../../includes/schema_guard.php';
        $viewerProfileId = (int)($profile['id'] ?? 0);
        if ($viewerProfileId > 0 && vayuma_schema_has_column($conn, 'community_hidden_posts', 'post_key')) {
            $hstmt = $conn->prepare('SELECT post_key FROM community_hidden_posts WHERE profile_id = ? AND post_key IS NOT NULL');
            $hstmt->bind_param('i', $viewerProfileId);
            $hstmt->execute();
            $hiddenKeys = [];
            $hres = $hstmt->get_result();
            while ($hres && ($hrow = $hres->fetch_assoc())) {
                $hiddenKeys[(string)$hrow['post_key']] = true;
            }
            $hstmt->close();
            if ($hiddenKeys) {
                $posts = array_values(array_filter($posts, static function ($artifactPost) use ($hiddenKeys): bool {
                    return !isset($hiddenKeys[(string)($artifactPost['post_key'] ?? '')]);
                }));
            }
        }
    } catch (Throwable $e) {
        error_log('VAYUMA community feed hidden-post filter skipped: ' . $e->getMessage());
    }
}
$queryTerms = preg_split('/\\s+/u', mb_strtolower($queryFilter, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
$posts = array_values(array_filter($posts, static function ($post) use ($typeFilter, $queryTerms): bool {
    if (!is_array($post)) return false;
    if ($typeFilter !== '') {
        $kind = strtolower(trim((string)($post['post_type'] ?? $post['type'] ?? '')));
        if ($kind === '') {
            // The published artifact currently carries editorial fields rather
            // than a DB row type. Resolve only explicit editorial categories;
            // untyped desk material is a guide, never a farmer post by guess.
            $flair = strtolower(trim((string)($post['flair'] ?? '')));
            $kind = match ($flair) {
                'alert' => 'vc_alert',
                'market' => 'vc_market',
                'guide', 'question', 'success', 'tip' => 'vc_guide',
                default => !empty($post['desk_label']) ? 'vc_guide' : '',
            };
        }
        if ($kind !== $typeFilter) return false;
    }
    if ($queryTerms !== []) {
        $fields = [
            (string)($post['title'] ?? ''), (string)($post['summary'] ?? ''),
            (string)($post['body'] ?? ''), (string)($post['circle_slug'] ?? ''),
            (string)($post['county'] ?? ''), (string)($post['desk_label'] ?? ''),
        ];
        foreach (($post['body_paragraphs'] ?? []) as $paragraph) {
            if (is_string($paragraph)) $fields[] = $paragraph;
        }
        $haystack = mb_strtolower(implode(' ', $fields), 'UTF-8');
        foreach ($queryTerms as $term) {
            if (mb_stripos($haystack, $term, 0, 'UTF-8') === false) return false;
        }
    }
    return true;
}));
$allPosts = $posts;
$poolVersion = (string)($poolMeta['cursor_version'] ?? '');

// --- Lightweight poll mode (since_ts / since_seq) ---------------------------
if ($isPollRequest || $includeNewPosts) {
    $latestPublished = '';
    $latestPublishedKey = '';
    $newPosts = [];
    foreach ($allPosts as $p) {
        $pub = (string)($p['created_at'] ?? '');
        $pk = (string)($p['post_key'] ?? '');
        if ($circle !== '' && (string)($p['circle_slug'] ?? '') !== $circle) continue;
        if ($pub === '' || $pk === '') continue;
        if ($pub > $latestPublished || ($pub === $latestPublished && strcmp($pk, $latestPublishedKey) > 0)) {
            $latestPublished = $pub;
            $latestPublishedKey = $pk;
        }
        if ($pub > $sinceTs || ($pub === $sinceTs && $sinceSeq !== '' && strcmp($pk, $sinceSeq) > 0)) {
            $newPosts[] = $p;
        }
    }
    $newPostCount = count($newPosts);
    if (!$includeNewPosts) {
        $etag = '"' . sha1($sinceTs . $sinceSeq . $circle . $typeFilter . $queryFilter . $uid . $newPostCount . $latestPublished . $latestPublishedKey) . '"';
        header('ETag: ' . $etag);
        if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && $_SERVER['HTTP_IF_NONE_MATCH'] === $etag) {
            http_response_code(304);
            header('Cache-Control: private, max-age=15');
            exit;
        }
        header('Cache-Control: private, max-age=15');
        vayuma_cm_json(true, [
            'has_new' => $newPostCount > 0,
            'new_count' => $newPostCount,
            'latest_published_at' => $latestPublished,
            'since_ts' => $latestPublished,
            'since_seq' => $latestPublishedKey,
            'pool_version' => $poolVersion,
            'session_nonce' => $session,
        ]);
    }
    // The explicit user action requests new rows in bounded, keyset-paged
    // slices; polling itself remains metadata-only and never alters visible cards.
    usort($newPosts, static function ($a, $b): int {
        $dateOrder = strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? ''));
        return $dateOrder !== 0 ? $dateOrder : strcmp((string)($b['post_key'] ?? ''), (string)($a['post_key'] ?? ''));
    });
    $newPostCount = count($newPosts);
    if ($newPostsCursor !== '') {
        $cursorIndex = null;
        foreach ($newPosts as $index => $candidate) {
            if ((string)($candidate['post_key'] ?? '') === $newPostsCursor) { $cursorIndex = $index; break; }
        }
        $newPosts = $cursorIndex === null ? [] : array_slice($newPosts, $cursorIndex + 1);
    }
    $newPostsHasMore = count($newPosts) > 200;
    $posts = array_slice($newPosts, 0, 200);
    $limit = min(200, max(1, count($posts)));
    $mode = 'latest';
    $excludeKeys = [];
}

// --- Filter by circle --------------------------------------------------------
if ($circle !== '') {
    $posts = array_values(array_filter($posts, fn($p) => (string)($p['circle_slug'] ?? '') === $circle));
}

// Cursor is applied after deterministic ranking below, not to source-artifact
// order, so pagination follows the same rank sequence as the visible feed.
// --- Persist session open and derive deterministic HMAC jitter ---------------
$timeBucket = gmdate('Y-m-d\\TH');
$openNonce = substr((string)($_GET['nonce'] ?? $session), 0, 64);
try {
    $sessionUserId = $uid > 0 ? $uid : null;
    $sessionDeviceId = $deviceId !== '' ? $deviceId : null;
    $stmt = $conn->prepare(
        'INSERT INTO community_feed_sessions (session_nonce, user_id, device_id, open_nonce, time_bucket, opened_at)
         VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())
         ON DUPLICATE KEY UPDATE user_id=VALUES(user_id), device_id=VALUES(device_id),
           open_nonce=VALUES(open_nonce), time_bucket=VALUES(time_bucket)'
    );
    $stmt->bind_param('sisss', $session, $sessionUserId, $sessionDeviceId, $openNonce, $timeBucket);
    $stmt->execute();
    $stmt->close();
} catch (Throwable $e) {
    // Feed still works if the additive session tracking migration is pending.
}
$hmacKey = (string)(getenv('VAYUMA_FEED_HMAC_KEY') ?: session_id());
if ($hmacKey === '') $hmacKey = hash('sha256', __FILE__ . php_uname('n'));
$jitterInput = implode('|', [$uid, $session, $deviceId, $openNonce, $timeBucket, $poolVersion]);
$jitterHash = hash_hmac('sha256', $jitterInput, $hmacKey);

// --- Decayed exposure score (separate from votes/bookmarks/comments) ---------
$excludedKeys = $excludeKeys;
$exposureScores = [];
if ($uid > 0) {
    try {
        $stmt = $conn->prepare(
            'SELECT e.post_key,
                    SUM(EXP(-GREATEST(0, TIMESTAMPDIFF(SECOND, e.seen_at, s.opened_at)) / 86400.0)) AS exposure_score
             FROM community_feed_exposure e
             INNER JOIN community_feed_sessions s ON s.session_nonce = ?
             WHERE e.user_id = ? AND e.seen_at <= s.opened_at
               AND e.seen_at >= DATE_SUB(s.opened_at, INTERVAL 30 DAY)
             GROUP BY e.post_key'
        );
        $stmt->bind_param('si', $session, $uid);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($res && ($row = $res->fetch_assoc())) {
            $exposureScores[(string)$row['post_key']] = min(1.0, (float)$row['exposure_score']);
        }
        $stmt->close();
    } catch (Throwable $e) {
        // Exposure penalty is optional during partial migration; client exclusions remain bounded.
    }
}

// --- Rank posts -------------------------------------------------------------
$nowTs = time();
$ranked = [];
foreach ($posts as $p) {
    $pk = (string)($p['post_key'] ?? '');
    if ($pk === '') continue;

    $pub = (string)($p['created_at'] ?? '');
    $pubTs = strtotime($pub . ' UTC') ?: $nowTs;
    $ageHours = max(0, ($nowTs - $pubTs) / 3600);

    // Recency score: newer = higher (decay over 72h)
    $recency = max(0, 1.0 - ($ageHours / 72.0));

    // Jitter term for per-session/per-device diversification
    $jitterInput2 = $pk . '|' . $jitterHash;
    $jitter = (hexdec(substr(hash('sha256', $jitterInput2), 0, 8)) % 1000) / 1000.0;

    // Base score combines recency, dampened editorial/social quality, and HMAC jitter.
    $score = is_numeric($p['quality_score'] ?? $p['score'] ?? null) ? (float)($p['quality_score'] ?? $p['score']) : 0.0;
    $social = log1p(max(0, $score)) / 10.0;
    $circleSlug = (string)($p['circle_slug'] ?? '');
    $deskLabel = (string)($p['desk_label'] ?? '');
    $exposure = (float)($exposureScores[$pk] ?? 0.0);
    $preferenceBoost = in_array($circleSlug, $feedPreferences['preferred_circles'], true) ? 0.12 : 0.0;
    $exposurePenalty = min(0.35, $exposure * 0.35);
    $rank = match ($mode) {
        'latest' => $pubTs,
        'shuffle' => $jitter + ($recency * 0.02) + $preferenceBoost - $exposurePenalty,
        default => ($recency * 0.50) + ($social * 0.25) + ($jitter * 0.25) + $preferenceBoost - $exposurePenalty,
    };

    $ranked[] = [
        'post' => $p,
        'post_key' => $pk,
        'circle_slug' => $circleSlug,
        'desk_label' => $deskLabel,
        'exposure' => $exposure,
        'rank' => $rank,
        'pub_ts' => $pubTs,
    ];
}

// --- MMR / spacing: max 2 consecutive from same circle or desk -------------
$ordered = [];
$lastCircle = null;
$lastDesk = null;
$circleRun = 0;
$deskRun = 0;
$explorationTarget = $includeNewPosts ? 0 : (int)ceil(min($limit, count($ranked)) * 0.30); // target about 30% discovery slots
$explorationPlaced = 0;
$selectedCircles = [];

usort($ranked, static function ($a, $b) use ($includeNewPosts): int {
    $rankOrder = $b['rank'] <=> $a['rank'];
    if ($rankOrder !== 0) return $rankOrder;
    if ($includeNewPosts) {
        $timeOrder = strcmp((string)($b['post']['created_at'] ?? ''), (string)($a['post']['created_at'] ?? ''));
        if ($timeOrder !== 0) return $timeOrder;
        return strcmp($b['post_key'], $a['post_key']);
    }
    return strcmp($a['post_key'], $b['post_key']);
});

$remaining = $ranked;
$orderTarget = $limit * 3 + count($excludedKeys);
while (count($remaining) > 0 && count($ordered) < $orderTarget) {
    $bestIdx = -1;
    $bestScore = -INF;
    foreach ($remaining as $i => $item) {
        $sameCircle = ($item['circle_slug'] === $lastCircle);
        $sameDesk = ($item['desk_label'] !== '' && $item['desk_label'] === $lastDesk);
        $breaksRunLimit = !$includeNewPosts && (($sameCircle && $circleRun >= 2) || ($sameDesk && $deskRun >= 2));
        if ($breaksRunLimit) continue;
        // Prioritize an unseen/low-exposure circle until the approximate discovery budget is met.
        $isExploration = !isset($selectedCircles[$item['circle_slug']]) && $item['exposure'] < 0.25;
        $exploreBoost = ($explorationPlaced < $explorationTarget && $isExploration) ? 0.18 : 0.0;
        $finalScore = $item['rank'] + $exploreBoost;
        if ($finalScore > $bestScore) {
            $bestScore = $finalScore;
            $bestIdx = $i;
        }
    }
    // Do not violate the two-in-a-row cap when the remaining pool is homogeneous.
    // A later page/open can resume with a fresh sequence; silently repeating a
    // third same-circle/desk item would defeat the diversification guarantee.
    if ($bestIdx < 0) break;
    $chosen = $remaining[$bestIdx];
    array_splice($remaining, $bestIdx, 1);
    $ordered[] = $chosen;
    if (!isset($selectedCircles[$chosen['circle_slug']]) && $chosen['exposure'] < 0.25) $explorationPlaced++;
    $selectedCircles[$chosen['circle_slug']] = true;

    if ($chosen['circle_slug'] === $lastCircle) {
        $circleRun++;
    } else {
        $circleRun = 1;
        $lastCircle = $chosen['circle_slug'];
    }
    if ($chosen['desk_label'] !== '' && $chosen['desk_label'] === $lastDesk) {
        $deskRun++;
    } else {
        $deskRun = 1;
        $lastDesk = $chosen['desk_label'] !== '' ? $chosen['desk_label'] : null;
    }
}

// --- Apply cursor offset to ordered list ------------------------------------
if ($cursor !== '') {
    $found = false;
    foreach ($ordered as $i => $item) {
        if ($item['post_key'] === $cursor) {
            $ordered = array_slice($ordered, $i + 1);
            $found = true;
            break;
        }
    }
    if (!$found) $ordered = [];
} elseif ($offset > 0) {
    $ordered = array_slice($ordered, $offset);
}
if ($excludedKeys !== []) {
    $ordered = array_values(array_filter($ordered, static fn($item) => !in_array($item['post_key'], $excludedKeys, true)));
}

// --- Batch metrics lookup ----------------------------------------------------
$pagePosts = array_slice($ordered, 0, $limit);
$postKeys = array_values(array_unique(array_map(fn($p) => (string)($p['post_key'] ?? ''), $pagePosts)));
$metrics = [];
$userVotes = [];
$userBookmarks = [];

if ($postKeys !== []) {
    $keyList = implode(',', array_fill(0, count($postKeys), '?'));
    $stmt = $conn->prepare("SELECT post_key, upvotes, downvotes, score, comment_count FROM community_post_metrics WHERE post_key IN ($keyList)");
    $stmt->bind_param(str_repeat('s', count($postKeys)), ...$postKeys);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($res && ($r = $res->fetch_assoc())) {
        $metrics[(string)$r['post_key']] = [
            'upvotes' => (int)$r['upvotes'],
            'downvotes' => (int)$r['downvotes'],
            'score' => (int)$r['score'],
            'comment_count' => (int)$r['comment_count'],
        ];
    }
    $stmt->close();

    if ($uid > 0) {
        $stmt = $conn->prepare("SELECT post_key, vote FROM community_post_votes WHERE user_id = ? AND post_key IN ($keyList)");
        $stmt->bind_param('i' . str_repeat('s', count($postKeys)), $uid, ...$postKeys);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($res && ($r = $res->fetch_assoc())) {
            $userVotes[(string)$r['post_key']] = (int)$r['vote'];
        }
        $stmt->close();

        $stmt = $conn->prepare("SELECT post_key FROM community_post_bookmarks WHERE user_id = ? AND post_key IN ($keyList)");
        $stmt->bind_param('i' . str_repeat('s', count($postKeys)), $uid, ...$postKeys);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($res && ($r = $res->fetch_assoc())) {
            $userBookmarks[(string)$r['post_key']] = true;
        }
        $stmt->close();
    }
}

// --- Record exposure for shown posts ----------------------------------------
if ($uid > 0 && $pagePosts !== []) {
    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare(
            'INSERT INTO community_feed_exposure (user_id, post_key, source)
             VALUES (?, ?, \'feed\')
             ON DUPLICATE KEY UPDATE seen_at=UTC_TIMESTAMP(), source=VALUES(source)'
        );
        foreach ($pagePosts as $p) {
            $stmt->bind_param('is', $uid, (string)($p['post_key'] ?? ''));
            $stmt->execute();
        }
        $stmt->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
    }
}

// --- Build allowlisted output -----------------------------------------------
$out = [];
foreach ($pagePosts as $p) {
    $pk = (string)($p['post_key'] ?? '');
    $m = $metrics[$pk] ?? ['upvotes' => 0, 'downvotes' => 0, 'score' => 0, 'comment_count' => 0];
    $out[] = vayuma_cm_feed_serialize_post($p, $m, (int)($userVotes[$pk] ?? 0), isset($userBookmarks[$pk]));
}

// --- Zero-link security assertion (fails closed) ----------------------------
$serialized = json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
if (!is_string($serialized) || vayuma_cm_contains_prohibited_reference($out)) {
    error_log('VAYUMA community feed zero-link violation detected');
    vayuma_cm_fail('server', 'Feed failed safety check.', 500);
}

// --- ETag + Cache-Control (private when personalised) -----------------------
$etagInput = $serialized . $circle . $cursor . $mode . $session . $deviceId . $uid;
$etag = '"' . sha1($etagInput) . '"';
header('ETag: ' . $etag);
if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && $_SERVER['HTTP_IF_NONE_MATCH'] === $etag) {
    http_response_code(304);
    header('Cache-Control: private, max-age=15');
    header('Vary: Cookie, Authorization');
    exit;
}
$isPersonalised = $uid > 0 || $session !== '' || $deviceId !== '';
if ($isPersonalised) {
    header('Cache-Control: private, max-age=15, must-revalidate');
    header('Vary: Cookie, Authorization');
} else {
    header('Cache-Control: public, max-age=60, must-revalidate');
}

$hasMore = count($ordered) > $limit;
$nextCursor = $hasMore && count($pagePosts) > 0
    ? (string)($pagePosts[count($pagePosts) - 1]['post_key'] ?? '')
    : '';

// Latest stable (timestamp, post_key) cursor across the active feed scope.
$latestPublished = '';
$latestPublishedKey = '';
foreach ($allPosts as $p) {
    if ($circle !== '' && (string)($p['circle_slug'] ?? '') !== $circle) continue;
    $pub = (string)($p['created_at'] ?? '');
    $pk = (string)($p['post_key'] ?? '');
    if ($pub !== '' && $pk !== ''
        && ($pub > $latestPublished || ($pub === $latestPublished && strcmp($pk, $latestPublishedKey) > 0))) {
        $latestPublished = $pub;
        $latestPublishedKey = $pk;
    }
}

vayuma_cm_json(true, [
    'posts' => $out,
    'next_cursor' => $nextCursor,
    'has_more' => $hasMore,
    'next_offset' => $cursor === '' && $hasMore ? $offset + count($pagePosts) : null,
    'circle' => $circle,
    'mode' => $mode,
    'count' => count($out),
    'pool_version' => $poolVersion,
    'session_nonce' => $session,
    'since_ts' => $latestPublished,
    'since_seq' => $latestPublishedKey,
    'new_count' => $includeNewPosts ? $newPostCount : 0,
    'new_has_more' => $includeNewPosts && $newPostsHasMore,
    'new_cursor' => $includeNewPosts && $pagePosts !== []
        ? (string)($pagePosts[count($pagePosts) - 1]['post_key'] ?? '') : '',
]);
