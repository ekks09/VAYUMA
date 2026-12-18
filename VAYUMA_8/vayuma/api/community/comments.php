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
require_once __DIR__ . '/../../config/db.php';

$conn->set_charset('utf8mb4');

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

// ----------------------------- GET: list comments --------------------------
if ($method === 'GET') {
    $postKey = (string)($_GET['post_key'] ?? '');
    $cursor = (string)($_GET['cursor'] ?? '');
    $limit = max(1, min(VAYUMA_CM_PAGE_MAX, (int)($_GET['limit'] ?? VAYUMA_CM_PAGE_DEFAULT)));

    if (!preg_match('/^[a-f0-9]{16,64}$/', $postKey)) {
        vayuma_cm_fail('validation', 'Invalid post_key.', 422);
    }

    $where = 'post_key = ? AND status = ?';
    $params = [$postKey, 'published'];
    $types = 'ss';
    if ($cursor !== '') {
        $where .= ' AND id < ?';
        $params[] = (int)$cursor;
        $types .= 'i';
    }
    $stmt = $conn->prepare(
        'SELECT id, post_key, parent_id, user_id, author_display, body, status, created_at
         FROM community_post_comments
         WHERE ' . $where . '
         ORDER BY id DESC LIMIT ?'
    );
    $allParams = array_merge($params, [(int)($limit + 1)]);
    $allTypes = $types . 'i';
    $stmt->bind_param($allTypes, ...$allParams);
    $stmt->execute();
    $res = $stmt->get_result();
    $rows = [];
    while ($res && ($r = $res->fetch_assoc())) {
        $rows[] = $r;
    }
    $stmt->close();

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
            'author_display' => htmlspecialchars((string)$r['author_display'], ENT_QUOTES, 'UTF-8'),
            'body' => htmlspecialchars((string)$r['body'], ENT_QUOTES, 'UTF-8'),
            'status' => (string)$r['status'],
            'created_at' => (string)$r['created_at'],
        ];
    }

    // Total count
    $cnt = $conn->prepare('SELECT COUNT(*) AS n FROM community_post_comments WHERE post_key = ? AND status = ?');
    $cnt->bind_param('ss', $postKey, 'published');
    $cnt->execute();
    $crow = $cnt->get_result()->fetch_assoc();
    $cnt->close();
    $total = (int)($crow['n'] ?? 0);

    vayuma_cm_json(true, ['comments' => $out, 'next_cursor' => $nextCursor, 'total' => $total]);
}

// ----------------------------- POST: create comment ------------------------
vayuma_cm_method('POST');
vayuma_cm_require_csrf();
$profile = vayuma_cm_profile($conn, true);
$uid = (int)$profile['id'];
if ((int)$profile['is_banned'] === 1) {
    vayuma_cm_fail('banned', 'This account is banned.', 403);
}
vayuma_cm_rate_or_fail($conn, $uid, 'comment_create', 8, 60);
vayuma_cm_rate_or_fail($conn, $uid, 'comment_hour', 60, 3600);

$in = array_merge($_POST, vayuma_cm_body_json());
$postKey = vayuma_cm_str($in, 'post_key', 64);
$parentIdRaw = vayuma_cm_str($in, 'parent_id', 20);
$body = vayuma_cm_str($in, 'body', 1500);
$clientMutationId = vayuma_cm_str($in, 'client_mutation_id', 64);

if (!preg_match('/^[a-f0-9]{16,64}$/', $postKey)) {
    vayuma_cm_fail('validation', 'Invalid post_key.', 422);
}
if ($body === '') {
    vayuma_cm_fail('validation', 'Empty comment.', 422);
}
$parentId = $parentIdRaw !== '' ? (int)$parentIdRaw : null;

// Idempotency dedup
if ($clientMutationId !== '') {
    $stmt = $conn->prepare('SELECT id FROM community_post_comments WHERE user_id = ? AND client_mutation_id = ? LIMIT 1');
    $stmt->bind_param('is', $uid, $clientMutationId);
    $stmt->execute();
    $dup = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($dup !== null) {
        vayuma_cm_json(true, [
            'comment' => ['id' => (int)$dup['id'], 'post_key' => $postKey, 'body' => htmlspecialchars($body, ENT_QUOTES, 'UTF-8')],
            'deduplicated' => true,
        ], 200);
    }
}

// Depth guard (thread max 6)
$depth = 0;
if ($parentId) {
    $stmt = $conn->prepare('SELECT depth FROM community_post_comments WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $parentId);
    $stmt->execute();
    $prow = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$prow) {
        vayuma_cm_fail('not_found', 'Parent comment not found.', 404);
    }
    $depth = (int)($prow['depth'] ?? 0) + 1;
    if ($depth > 6) {
        vayuma_cm_fail('validation', 'Reply thread is too deep — start a new comment.', 422);
    }
}

$conn->begin_transaction();
try {
    $stmt = $conn->prepare(
        'INSERT INTO community_post_comments (post_key, parent_id, user_id, author_display, body, client_mutation_id, depth, status, created_at, updated_at)
         VALUES (?,?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())');
    $authorDisplay = htmlspecialchars((string)($profile['display_name'] ?? ($profile['handle'] ?? 'User')), ENT_QUOTES, 'UTF-8');
    $stmt->bind_param('siissssi', $postKey, $parentId, $uid, $authorDisplay, $body, $clientMutationId, $depth, 'published');
    $stmt->execute();
    $newId = (int)$conn->insert_id;
    $stmt->close();

    // Increment comment_count metric
    $conn->query(
        "INSERT INTO community_post_metrics (post_key, upvotes, downvotes, score, comment_count, updated_at)
         VALUES ('" . $conn->real_escape_string($postKey) "', 0, 0, 0, 1, UTC_TIMESTAMP())
         ON DUPLICATE KEY UPDATE comment_count = comment_count + 1, updated_at = UTC_TIMESTAMP()");
    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    vayuma_cm_fail('server', "Couldn't save your comment.", 500);
}

vayuma_cm_json(true, [
    'comment' => [
        'id' => $newId,
        'post_key' => $postKey,
        'parent_id' => $parentId,
        'user_id' => $uid,
        'author_display' => $authorDisplay,
        'body' => htmlspecialchars($body, ENT_QUOTES, 'UTF-8'),
        'status' => 'published',
        'created_at' => date('Y-m-d H:i:s'),
    ],
], 201);
