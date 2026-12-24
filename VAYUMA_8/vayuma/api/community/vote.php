<?php
/**
 * VAYUMA Community — vote (decoupled, keyed by post_key).
 *
 * Authenticated POST + CSRF. Accepts { post_key, direction: "up"|"down"|"clear" }.
 * Toggles when the same direction is re-sent; "clear" deletes the row.
 * Idempotent on client_mutation_id. Reconciles community_post_metrics in a
 * transaction. No FK to community_posts.
 *
 * Envelope: { ok, data: { post_key, upvotes, downvotes, score, user_vote } | error }.
 */
session_start();
require_once __DIR__ . '/../../lib/community/core.php';
require_once __DIR__ . '/../../config/db.php';

vayuma_cm_method('POST');
vayuma_cm_require_csrf();
$conn->set_charset('utf8mb4');

$profile = vayuma_cm_profile($conn, true);
$profileId = (int)$profile['id'];
$userId = (int)($profile['user_id'] ?? 0);
if ($profileId < 1 || $userId < 1) {
    vayuma_cm_fail('auth', 'A signed-in community profile is required.', 403);
}
if ((int)$profile['is_banned'] === 1) {
    vayuma_cm_fail('banned', 'This account is banned.', 403);
}
vayuma_cm_rate_or_fail($conn, $profileId, 'vote', 300, 3600);

$in = array_merge($_POST, vayuma_cm_body_json());
$postKey = vayuma_cm_str($in, 'post_key', 64);
$direction = strtolower((string)($in['direction'] ?? ''));
$clientMutationId = vayuma_cm_str($in, 'client_mutation_id', 64);

if (!preg_match('/^[a-f0-9]{16,64}$/', $postKey)) {
    vayuma_cm_fail('validation', 'Invalid post_key.', 422);
}
if (!in_array($direction, ['up', 'down', 'clear'], true)) {
    vayuma_cm_fail('validation', 'direction must be up, down, or clear.', 422);
}

$vote = $direction === 'clear' ? 0 : ($direction === 'up' ? 1 : -1);

/*
 * Both the idempotency read below and the write inside the transaction address the
 * decoupled post_key tables from 020_community_social_decoupled.sql, and
 * community/2026_12_14_full_rebuild.sql drops community_post_votes — so a host may not
 * have it. Answer with a coded JSON envelope instead of a fatal Error from bind_param()
 * on false: assets/js/community.js reads res.json() with a fallback, so an HTML 500
 * would surface as an unexplained "server" toast while this says what is wrong.
 *
 * The client deliberately must NOT queue this response: outboxFlush() stops at the first
 * failure and keeps everything, so a permanently unavailable table would wedge every
 * pending mutation behind one doomed vote. 'server' is reported, not 'offline'.
 */
$missingStore = vayuma_cm_vote_store_available($conn);
if ($missingStore !== null) {
    error_log('VAYUMA community vote: table ' . $missingStore . ' is not present.');
    vayuma_cm_fail('server', 'Voting is temporarily unavailable.', 503);
}

// 16-hex keys are the deterministic keys of farmer-created posts
// (sprintf('%016x', community_posts.id)); they must resolve to a live,
// visible post so votes can never be recorded against deleted or forged
// ids. 64-hex keys are artifact-backed external posts with no database row.
if (strlen($postKey) === 16) {
    $stmt = $conn->prepare("SELECT id FROM community_posts WHERE id = CAST(CONV(?, 16, 10) AS UNSIGNED) AND status = 'published' LIMIT 1");
    if (!$stmt) {
        error_log('VAYUMA community vote: post lookup unavailable.');
        vayuma_cm_fail('server', 'Voting is temporarily unavailable.', 503);
    }
    $stmt->bind_param('s', $postKey);
    $stmt->execute();
    $existsRow = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$existsRow) {
        vayuma_cm_fail('not_found', 'Post not found.', 404);
    }
}

// Idempotency: same client_mutation_id already processed -> return current state
if ($clientMutationId !== '') {
    $stmt = $conn->prepare('SELECT vote FROM community_post_votes WHERE user_id = ? AND client_mutation_id = ? AND post_key = ? LIMIT 1');
    if (!$stmt) {
        // Coded JSON, never a fatal Error from the bind_param() below. The client retries
        // this mutation on its own after the table is restored — 503 says "later".
        error_log('VAYUMA community vote: idempotency lookup unavailable.');
        vayuma_cm_fail('server', 'Voting is temporarily unavailable.', 503);
    }
    $stmt->bind_param('iss', $userId, $clientMutationId, $postKey);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($row !== null) {
        $m = fetch_metrics($conn, [$postKey])[$postKey] ?? ['upvotes' => 0, 'downvotes' => 0, 'score' => 0, 'comment_count' => 0];
        vayuma_cm_json(true, [
            'post_key' => $postKey,
            'upvotes' => $m['upvotes'],
            'downvotes' => $m['downvotes'],
            'score' => $m['score'],
            'user_vote' => (int)$row['vote'],
        ]);
    }
}

$conn->begin_transaction();
try {
    // Materialize then lock one per-post metrics row before reading the user's
    // current vote. This serializes concurrent vote changes on the same post,
    // including the first vote when no metrics row existed yet.
    $metricLock = $conn->prepare('INSERT IGNORE INTO community_post_metrics (post_key, upvotes, downvotes, score, comment_count) VALUES (?,0,0,0,0)');
    if (!$metricLock) throw new RuntimeException('Vote metrics lock unavailable');
    $metricLock->bind_param('s', $postKey);
    if (!$metricLock->execute()) { $metricLock->close(); throw new RuntimeException('Vote metrics lock failed'); }
    $metricLock->close();
    $metricLock = $conn->prepare('SELECT post_key FROM community_post_metrics WHERE post_key=? FOR UPDATE');
    if (!$metricLock) throw new RuntimeException('Vote metrics lock unavailable');
    $metricLock->bind_param('s', $postKey);
    if (!$metricLock->execute() || !$metricLock->get_result()->fetch_assoc()) { $metricLock->close(); throw new RuntimeException('Vote metrics lock failed'); }
    $metricLock->close();

    // Existing vote for this user + post_key
    $stmt = $conn->prepare('SELECT vote FROM community_post_votes WHERE post_key = ? AND user_id = ? FOR UPDATE');
    $stmt->bind_param('si', $postKey, $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $old = (int)($row['vote'] ?? 0);

    if ($vote === 0 || $old === $vote) {
        // Clear or re-same -> delete
        $stmt = $conn->prepare('DELETE FROM community_post_votes WHERE post_key = ? AND user_id = ?');
        $stmt->bind_param('si', $postKey, $userId);
        $stmt->execute();
        $stmt->close();
    } else {
        // Insert or flip
        $stmt = $conn->prepare('INSERT INTO community_post_votes (post_key, user_id, vote, client_mutation_id, created_at)
            VALUES (?,?,?,?,UTC_TIMESTAMP())
            ON DUPLICATE KEY UPDATE vote = VALUES(vote), client_mutation_id = VALUES(client_mutation_id), updated_at = UTC_TIMESTAMP()');
        $stmt->bind_param('siss', $postKey, $userId, $vote, $clientMutationId);
        $stmt->execute();
        $stmt->close();
    }

    // Reconcile metrics
    $upDelta = ($vote === 1 ? 1 : 0) - ($old === 1 ? 1 : 0);
    $downDelta = ($vote === -1 ? 1 : 0) - ($old === -1 ? 1 : 0);
    $netDelta = $vote - $old;
    $metrics = $conn->prepare('UPDATE community_post_metrics
        SET upvotes=GREATEST(0, upvotes + ?),
            downvotes=GREATEST(0, downvotes + ?),
            score=score + ?, updated_at=UTC_TIMESTAMP()
        WHERE post_key=?');
    if (!$metrics) throw new RuntimeException('Vote metrics unavailable');
    $metrics->bind_param('iiis', $upDelta, $downDelta, $netDelta, $postKey);
    if (!$metrics->execute()) { $metrics->close(); throw new RuntimeException('Vote metrics update failed'); }
    $metrics->close();
    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    vayuma_cm_fail('server', "Couldn't save your vote.", 500);
}

$m = fetch_metrics($conn, [$postKey])[$postKey] ?? ['upvotes' => 0, 'downvotes' => 0, 'score' => 0, 'comment_count' => 0];
vayuma_cm_json(true, [
    'post_key' => $postKey,
    'upvotes' => $m['upvotes'],
    'downvotes' => $m['downvotes'],
    'score' => $m['score'],
    'user_vote' => $vote === 0 ? 0 : $vote,
]);

/**
 * Fetch metrics for a list of post_keys (IN (...) batch read).
 */
function fetch_metrics(mysqli $conn, array $postKeys): array
{
    if ($postKeys === []) {
        return [];
    }
    $unique = array_values(array_unique($postKeys));
    $keyList = implode(',', array_fill(0, count($unique), '?'));
    $stmt = $conn->prepare("SELECT post_key, upvotes, downvotes, score, comment_count FROM community_post_metrics WHERE post_key IN ($keyList)");
    if (!$stmt) {
        error_log('VAYUMA community vote: metrics read unavailable.');
        return [];
    }
    $stmt->bind_param(str_repeat('s', count($unique)), ...$unique);
    $stmt->execute();
    $res = $stmt->get_result();
    $out = [];
    while ($res && ($r = $res->fetch_assoc())) {
        $out[(string)$r['post_key']] = [
            'upvotes' => (int)$r['upvotes'],
            'downvotes' => (int)$r['downvotes'],
            'score' => (int)$r['score'],
            'comment_count' => (int)$r['comment_count'],
        ];
    }
    $stmt->close();
    return $out;
}

/**
 * Name of the first decoupled vote table this host does not have, or null when both exist.
 *
 * 020_community_social_decoupled.sql created them; community/2026_12_14_full_rebuild.sql
 * drops community_post_votes and never recreates it. "Absent" is therefore a real host
 * state, and the endpoint has to answer it as a coded JSON envelope rather than as a fatal
 * Error from bind_param() on false — assets/js/community.js parses res.json() with a
 * fallback that reports an unexplained "server" toast, and outboxFlush() keeps every
 * mutation after the first failure, so a permanently broken table must not be queued as if
 * it were a network blip.
 */
function vayuma_cm_vote_store_available(mysqli $conn): ?string
{
    foreach (['community_post_votes', 'community_post_metrics'] as $requiredTable) {
        if (!vayuma_cm_table_exists($conn, $requiredTable)) {
            return $requiredTable;
        }
    }
    return null;
}
