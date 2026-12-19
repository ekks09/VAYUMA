<?php
/**
 * VAYUMA Community — comments (decoupled, keyed by post_key).
 *
 * GET: cursor-paginated published comments + total count for a post_key.
 * POST: authenticated + CSRF + rate limit. Validates post_key format,
 * trims body (1..1500 chars), inserts row, deduplicates client_mutation_id.
 * Output is textContent-safe (no raw HTML).
 *
 * Envelope: { ok, data: { comments[], next_cursor, total } | error }.
 */
session_start();
require_once __DIR__ . '/../../lib/community/core.php';
vayuma_cm_request_id();
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
set_exception_handler(static function (Throwable $error) use (&$method): void {
    vayuma_cm_log_failure('comments_' . strtolower($method), $error, 503, ['dependency' => 'community_database']);
    vayuma_cm_fail('server', 'Comments are temporarily unavailable. Please try again.', 503);
});
require_once __DIR__ . '/../../config/db.php';
$conn->set_charset('utf8mb4');

// ----------------------------- GET: list comments --------------------------
if ($method === 'GET') {
    vayuma_cm_require_user();
    $postKey = (string)($_GET['post_key'] ?? '');
    $cursor = (string)($_GET['cursor'] ?? '');
    $limit = max(1, min(VAYUMA_CM_PAGE_MAX, (int)($_GET['limit'] ?? VAYUMA_CM_PAGE_DEFAULT)));

    if (!preg_match('/^[a-f0-9]{16,64}$/', $postKey)) {
        vayuma_cm_fail('validation', 'Invalid post_key.', 422);
    }
    if ($cursor !== '' && !preg_match('/^[1-9][0-9]{0,18}$/D', $cursor)) {
        vayuma_cm_fail('validation', 'Invalid comment cursor.', 422);
    }

    $where = 'c.post_key = ? AND c.status = ?';
    $params = [$postKey, 'published'];
    $types = 'ss';
    if ($cursor !== '') {
        $where .= ' AND c.id < ?';
        $params[] = (int)$cursor;
        $types .= 'i';
    }
    try {
        $stmt = $conn->prepare(
            'SELECT c.id, c.post_key, c.parent_id, c.user_id, c.author_display, c.body, c.status, c.depth, c.created_at,
                    p.id AS author_profile_id, p.handle AS author_handle,
                    p.display_name AS profile_display_name, p.is_official
             FROM community_post_comments c
             LEFT JOIN community_profiles p ON p.user_id = c.user_id
             WHERE ' . $where . '
             ORDER BY c.id DESC LIMIT ?'
        );
        if (!$stmt) throw new RuntimeException('comments query prepare failed');
        $allParams = array_merge($params, [(int)($limit + 1)]);
        $allTypes = $types . 'i';
        $stmt->bind_param($allTypes, ...$allParams);
        if (!$stmt->execute()) throw new RuntimeException('comments query failed');
    $res = $stmt->get_result();
    $rows = [];
    while ($res && ($r = $res->fetch_assoc())) {
        $rows[] = $r;
    }
        $stmt->close();
    } catch (Throwable $e) {
        vayuma_cm_log_failure('comments_read', $e, 503, ['dependency' => 'community_post_comments']);
        vayuma_cm_fail('server', 'Comments are temporarily unavailable. Please try again.', 503);
    }

    $hasMore = count($rows) > $limit;
    if ($hasMore) {
        array_pop($rows);
    }
    $nextCursor = $rows !== [] ? (string)($rows[count($rows) - 1]['id'] ?? '') : '';

    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'id' => (int)$r['id'],
            'post_key' => (string)$r['post_key'],
            'parent_id' => $r['parent_id'] !== null ? (int)$r['parent_id'] : null,
            'user_id' => (int)$r['user_id'],
            'author_display' => (string)$r['author_display'],
            'author' => [
                'id' => (int)($r['author_profile_id'] ?? 0),
                'handle' => (string)($r['author_handle'] ?? ''),
                'display_name' => (string)($r['profile_display_name'] ?? '') !== ''
                    ? (string)$r['profile_display_name'] : html_entity_decode((string)$r['author_display'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'is_official' => (int)($r['is_official'] ?? 0) === 1,
            ],
            'body' => (string)$r['body'],
            'depth' => (int)($r['depth'] ?? 0),
            'status' => (string)$r['status'],
            'created_at' => (string)$r['created_at'],
            'display_time' => vayuma_cm_display_time('farmer_live', (string)$r['created_at']),
        ];
    }

    // Total count
    try {
        $published = 'published';
        $cnt = $conn->prepare('SELECT COUNT(*) AS n FROM community_post_comments WHERE post_key = ? AND status = ?');
        if (!$cnt) throw new RuntimeException('comments count prepare failed');
        $cnt->bind_param('ss', $postKey, $published);
        if (!$cnt->execute()) throw new RuntimeException('comments count failed');
        $crow = $cnt->get_result()->fetch_assoc();
        $cnt->close();
        $total = (int)($crow['n'] ?? 0);
    } catch (Throwable $e) {
        vayuma_cm_log_failure('comments_count', $e, 503, ['dependency' => 'community_post_comments']);
        vayuma_cm_fail('server', 'Comments are temporarily unavailable. Please try again.', 503);
    }

    vayuma_cm_json(true, ['comments' => $out, 'next_cursor' => $nextCursor, 'total' => $total]);
}

// ----------------------------- POST: create comment ------------------------
vayuma_cm_method('POST');
vayuma_cm_require_user();
vayuma_cm_require_csrf();
$profile = vayuma_cm_profile($conn, true);
$profileId = (int)$profile['id'];
$userId = (int)($profile['user_id'] ?? 0);
if ($profileId < 1 || $userId < 1) {
    vayuma_cm_fail('auth', 'A signed-in community profile is required.', 403);
}
if ((int)$profile['is_banned'] === 1) {
    vayuma_cm_fail('banned', 'This account is banned.', 403);
}
vayuma_cm_rate_or_fail($conn, $profileId, 'comment_create', 8, 60);
vayuma_cm_rate_or_fail($conn, $profileId, 'comment_hour', 60, 3600);

$in = array_merge($_POST, vayuma_cm_body_json());
$postKey = vayuma_cm_str($in, 'post_key', 64);
$parentIdRaw = vayuma_cm_str($in, 'parent_id', 20);
$body = vayuma_cm_str($in, 'body', 1500);
$clientMutationIdRaw = vayuma_cm_str($in, 'client_mutation_id', 64);
$clientMutationId = $clientMutationIdRaw !== '' ? $clientMutationIdRaw : null;

if (!preg_match('/^[a-f0-9]{16,64}$/', $postKey)) {
    vayuma_cm_fail('validation', 'Invalid post_key.', 422);
}
// 16-hex keys are deterministic keys of farmer-created posts: they must
// resolve to a live, visible post so comments can never be attached to
// deleted or forged ids. 64-hex keys are artifact-backed external posts.
if (strlen($postKey) === 16) {
    $stmt = $conn->prepare("SELECT id FROM community_posts WHERE id = CAST(CONV(?, 16, 10) AS UNSIGNED) AND status = 'published' LIMIT 1");
    $stmt->bind_param('s', $postKey);
    $stmt->execute();
    $existsRow = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$existsRow) {
        vayuma_cm_fail('not_found', 'Post not found.', 404);
    }
}
if ($body === '') {
    vayuma_cm_fail('validation', 'Empty comment.', 422);
}
if ($parentIdRaw !== '' && !preg_match('/^[1-9][0-9]{0,18}$/D', $parentIdRaw)) {
    vayuma_cm_fail('validation', 'Invalid parent comment.', 422);
}
$parentId = $parentIdRaw !== '' ? (int)$parentIdRaw : null;
if ($parentId !== null && $parentId < 1) {
    vayuma_cm_fail('validation', 'Invalid parent comment.', 422);
}

// Idempotency dedup
if ($clientMutationId !== null) {
    $stmt = $conn->prepare('SELECT id, post_key, body FROM community_post_comments WHERE user_id = ? AND client_mutation_id = ? LIMIT 1');
    if (!$stmt) vayuma_cm_fail('server', 'Comment save is temporarily unavailable.', 503);
    $stmt->bind_param('is', $userId, $clientMutationId);
    if (!$stmt->execute()) { $stmt->close(); vayuma_cm_fail('server', 'Comment save is temporarily unavailable.', 503); }
    $dup = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($dup !== null) {
        if (!hash_equals($postKey, (string)($dup['post_key'] ?? ''))) {
            vayuma_cm_fail('conflict', 'This comment request key was already used for another post.', 409);
        }
        vayuma_cm_json(true, [
            'comment' => [
                'id' => (int)$dup['id'], 'post_key' => $postKey,
                'body' => htmlspecialchars((string)$dup['body'], ENT_QUOTES, 'UTF-8'),
            ],
            'deduplicated' => true,
        ], 200);
    }
}

// Depth guard (thread max 6)
$depth = 0;
$parentUserId = 0;
$parentProfileId = 0;
if ($parentId) {
    $stmt = $conn->prepare('SELECT c.depth, c.user_id, c.post_key, c.status, p.id AS profile_id '
        . 'FROM community_post_comments c LEFT JOIN community_profiles p ON p.user_id = c.user_id '
        . 'WHERE c.id = ? LIMIT 1');
    if (!$stmt) vayuma_cm_fail('server', 'Reply is temporarily unavailable.', 503);
    $stmt->bind_param('i', $parentId);
    if (!$stmt->execute()) { $stmt->close(); vayuma_cm_fail('server', 'Reply is temporarily unavailable.', 503); }
    $prow = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$prow || (string)($prow['status'] ?? '') !== 'published') {
        vayuma_cm_fail('not_found', 'Parent comment not found.', 404);
    }
    if (!hash_equals($postKey, (string)($prow['post_key'] ?? ''))) {
        vayuma_cm_fail('validation', 'Parent comment belongs to another post.', 422);
    }
    $parentUserId = (int)($prow['user_id'] ?? 0);
    $parentProfileId = (int)($prow['profile_id'] ?? 0);
    $depth = (int)($prow['depth'] ?? 0) + 1;
    if ($depth > 6) {
        vayuma_cm_fail('validation', 'Reply thread is too deep — start a new comment.', 422);
    }
}

$transactionStarted = false;
try {
    if (!$conn->begin_transaction()) {
        throw new RuntimeException('comment transaction could not start');
    }
    $transactionStarted = true;
    $stmt = $conn->prepare(
        'INSERT INTO community_post_comments (post_key, parent_id, user_id, author_display, body, client_mutation_id, depth, status, created_at, updated_at)
         VALUES (?,?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())');
    if (!$stmt) throw new RuntimeException('comment insert prepare failed');
    $authorDisplay = trim((string)($profile['display_name'] ?? ($profile['handle'] ?? 'User')));
    $commentStatus = 'published';
    $stmt->bind_param('siisssis', $postKey, $parentId, $userId, $authorDisplay, $body, $clientMutationId, $depth, $commentStatus);
    if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('comment insert failed'); }
    $newId = (int)$conn->insert_id;
    $stmt->close();

    // Increment comment_count metric
    $metricStmt = $conn->prepare(
        'INSERT INTO community_post_metrics (post_key, upvotes, downvotes, score, comment_count, updated_at)
         VALUES (?, 0, 0, 0, 1, UTC_TIMESTAMP())
         ON DUPLICATE KEY UPDATE comment_count = comment_count + 1, updated_at = UTC_TIMESTAMP()'
    );
    if (!$metricStmt) throw new RuntimeException('comment metric prepare failed');
    $metricStmt->bind_param('s', $postKey);
    if (!$metricStmt->execute()) { $metricStmt->close(); throw new RuntimeException('comment metric update failed'); }
    $metricStmt->close();

    // Replies notify the original comment author, not the replying account.
    // Post-key linkage survives artifact feed refreshes without relying on
    // legacy numeric post IDs or exposing another farmer's private details.
    if ($parentProfileId > 0 && $parentUserId !== $userId) {
        $notice = $conn->prepare("INSERT INTO community_notifications (profile_id, type, actor_id, post_key, comment_id)
            VALUES (?, 'reply_comment', ?, ?, ?)");
        if (!$notice) throw new RuntimeException('reply notification prepare failed');
        $notice->bind_param('iisi', $parentProfileId, $profileId, $postKey, $newId);
        if (!$notice->execute()) { $notice->close(); throw new RuntimeException('reply notification insert failed'); }
        $notice->close();
    }
    if (!$conn->commit()) throw new RuntimeException('comment transaction commit failed');
    $transactionStarted = false;
} catch (Throwable $e) {
    if ($transactionStarted) $conn->rollback();
    vayuma_cm_log_failure('comments_create', $e, 503, ['dependency' => 'community_post_comments']);
    vayuma_cm_fail('server', 'Comment save is temporarily unavailable. Please try again.', 503);
}

vayuma_cm_json(true, [
    'comment' => [
        'id' => $newId,
        'post_key' => $postKey,
        'parent_id' => $parentId,
        'user_id' => $userId,
        'author_display' => $authorDisplay,
        'body' => $body,
        'status' => 'published',
        'created_at' => date('Y-m-d H:i:s'),
    ],
], 201);
