<?php
/** VAYUMA Community rebuild — vote (spec §8). Envelope: {ok,data|error}. */
session_start();
require_once __DIR__ . '/../../lib/community/core.php';
require_once __DIR__ . '/../../lib/community/Feed.php';
vayuma_cm_require_tables($conn);


vayuma_cm_method('POST');
vayuma_cm_require_csrf();
$conn->set_charset('utf8mb4');
$profile = vayuma_cm_profile($conn, true);
$pid = (int)$profile['id'];
if ((int)$profile['is_banned'] === 1) { vayuma_cm_fail('banned', 'This account is banned.', 403); }
vayuma_cm_rate_or_fail($conn, $pid, 'vote', 300, 3600);
$in = array_merge($_POST, vayuma_cm_body_json());
$targetType = (string)($in['target_type'] ?? 'post');
$targetId = (int)($in['target_id'] ?? 0);
$vote = (int)($in['vote'] ?? 0);
if (!in_array($targetType, ['post','comment'], true) || $targetId < 1 || !in_array($vote, [-1, 0, 1], true)) {
    vayuma_cm_fail('validation', 'Bad vote payload.', 422);
}
$table = $targetType === 'post' ? 'community_posts' : 'community_comments';
$conn->begin_transaction();
try {
    $stmt = $conn->prepare('SELECT vote FROM community_votes WHERE profile_id = ? AND target_type = ? AND target_id = ? FOR UPDATE');
    $stmt->bind_param('isi', $pid, $targetType, $targetId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $old = (int)($row['vote'] ?? 0);
    if ($old === $vote) {
        $conn->commit();
        $res = $conn->query("SELECT score FROM {$table} WHERE id = {$targetId} LIMIT 1");
        $r = $res ? $res->fetch_assoc() : null;
        vayuma_cm_json(true, ['score' => (int)($r['score'] ?? 0), 'my_vote' => $vote]);
    }
    if ($vote === 0) {
        $stmt = $conn->prepare('DELETE FROM community_votes WHERE profile_id = ? AND target_type = ? AND target_id = ?');
        $stmt->bind_param('isi', $pid, $targetType, $targetId);
        $stmt->execute();
        $stmt->close();
    } else {
        $stmt = $conn->prepare('INSERT INTO community_votes (profile_id, target_type, target_id, vote) VALUES (?,?,?,?)
          ON DUPLICATE KEY UPDATE vote = VALUES(vote)');
        $stmt->bind_param('isii', $pid, $targetType, $targetId, $vote);
        $stmt->execute();
        $stmt->close();
    }
    $dUp = ($vote === 1 ? 1 : 0) - ($old === 1 ? 1 : 0);
    $dDown = ($vote === -1 ? 1 : 0) - ($old === -1 ? 1 : 0);
    $dNet = ($vote - $old);
    $sql = "UPDATE {$table} SET upvotes = upvotes + {$dUp}, downvotes = downvotes + {$dDown}, score = score + {$dNet} WHERE id = {$targetId}";
    $conn->query($sql);
    // author karma (spec §8.3): net score change; official profile excluded
    $authorCol = 'author_id';
    $karmaCol = $targetType === 'post' ? 'post_karma' : 'comment_karma';
    $conn->query("UPDATE community_profiles p
      JOIN {$table} t ON t.id = {$targetId} AND p.id = t.{$authorCol}
      SET p.{$karmaCol} = p.{$karmaCol} + {$dNet}
      WHERE p.is_official = 0");
    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    vayuma_cm_fail('server', "Couldn't save your vote.", 500);
}
$res = $conn->query("SELECT score FROM {$table} WHERE id = {$targetId} LIMIT 1");
$r = $res ? $res->fetch_assoc() : null;
vayuma_cm_json(true, ['score' => (int)($r['score'] ?? 0), 'my_vote' => $vote]);
