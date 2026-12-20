<?php
/**
 * CLI-only editorial decision for a row in community_research_sources.
 * Usage: php review_research_source.php <64-hex-id> <reviewer-id> approve|reject
 *       <reviewed_allowed|not_allowed> <verified_reusable|not_provided|not_reusable> [note]
 * Approval is impossible unless all policy gates are satisfied.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
if ($argc < 6 || !preg_match('/^[a-f0-9]{64}$/D', $argv[1]) || !ctype_digit($argv[2])) {
    fwrite(STDERR, "Usage: php review_research_source.php <external-id> <reviewer-id> approve|reject reviewed_allowed|not_allowed verified_reusable|not_provided|not_reusable [note]\n");
    exit(2);
}
$decision = $argv[3] === 'approve' ? 'approved' : ($argv[3] === 'reject' ? 'rejected' : '');
$terms = $argv[4];
$imageRights = $argv[5];
if ($decision === '') { fwrite(STDERR, "decision must be approve or reject\n"); exit(2); }
require_once dirname(__DIR__, 2) . '/VAYUMA_8/vayuma/config/db.php';
require_once dirname(__DIR__, 2) . '/VAYUMA_8/vayuma/lib/community/research_staging.php';
$id = $argv[1];
$check = $conn->prepare('SELECT external_id FROM community_research_sources WHERE external_id=? LIMIT 1');
$check->bind_param('s', $id); $check->execute(); $exists = (bool)$check->get_result()->fetch_assoc(); $check->close();
if (!$exists) { fwrite(STDERR, "research source not found\n"); exit(3); }
$eligible = $decision === 'approved' && $terms === 'reviewed_allowed'
    && in_array($imageRights, ['verified_reusable', 'not_provided'], true);
try {
    if (!vayuma_community_review_research_source($conn, $id, (int)$argv[2], $decision, $terms, $imageRights, $eligible, $argv[6] ?? '')) {
        fwrite(STDERR, "review update failed\n"); exit(4);
    }
} catch (Throwable $error) {
    fwrite(STDERR, "review rejected: " . $error->getMessage() . "\n"); exit(4);
}
echo json_encode(['ok' => true, 'external_id' => $id, 'editorial_status' => $decision, 'public_feed_eligible' => $eligible]) . "\n";
