<?php
/**
 * VAYUMA — Farm suggestions & recommendations API (Step 4).
 *
 * One endpoint behind the workspace suggestions drawer:
 *   action=ask      → contextual AI advisory (validated RAG; JSON response)
 *   action=accept   → keep a pending recommendation (JSON or redirect)
 *   action=dismiss  → dismiss a pending recommendation (JSON or redirect)
 *
 * Security: farmer session, CSRF (header for fetch, field for no-JS forms),
 * ownership-checked writes, throttled asks, validated redirect target.
 */
session_start();
header('Cache-Control: no-store');
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';

function reply(int $status, array $data, bool $asJson): void
{
    if ($asJson) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    } else {
        header('Location: ' . ($data['redirect_to'] ?? 'calendar.php'));
    }
    exit;
}

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true) {
    reply(401, ['success' => false, 'message' => 'Please sign in to use suggestions.'], true);
}
if (($_SESSION['role'] ?? '') !== 'farmer') {
    reply(403, ['success' => false, 'message' => 'Suggestions are available on farmer accounts.'], true);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    reply(405, ['success' => false, 'message' => 'Only POST requests are allowed.'], true);
}

$wantsJson = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch' || isset($_SERVER['HTTP_X_CSRF_TOKEN']);
$token = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? ''));
if ($token === '' || empty($_SESSION['vayuma_csrf_token']) || !hash_equals($_SESSION['vayuma_csrf_token'], $token)) {
    reply(403, ['success' => false, 'message' => 'Your session expired. Refresh the page and try again.'], $wantsJson);
}

$userId = (int)$_SESSION['user_id'];
$action = (string)($_POST['action'] ?? '');

if ($action === 'ask') {
    // Light session throttle on top of the existing daily AI quota.
    $now = time();
    $_SESSION['farm_ai_requests'] = array_values(array_filter($_SESSION['farm_ai_requests'] ?? [], static fn($t) => is_int($t) && $t > $now - 3600));
    if (count($_SESSION['farm_ai_requests']) >= 10) {
        reply(429, ['success' => false, 'message' => 'You have asked several questions recently. Please wait a little before asking again.'], true);
    }
    $_SESSION['farm_ai_requests'][] = $now;

    require_once __DIR__ . '/lib/ai_advisor.php';
    $farmId = (int)($_POST['farm_id'] ?? 0);
    $cropId = (int)($_POST['crop_id'] ?? 0) ?: null;
    $question = (string)($_POST['question'] ?? '');
    $language = ($_POST['language'] ?? 'en') === 'sw' ? 'sw' : 'en';
    $result = vayuma_ai_recommendation($conn, $userId, $farmId, $cropId, $question, $language);
    if (!$result['ok']) {
        reply(200, ['success' => false, 'message' => $result['message']], true);
    }
    reply(200, [
        'success' => true,
        'message' => $result['message'],
        'id' => $result['id'],
        'recommendation' => $result['recommendation'],
        'sources' => $result['knowledge_used'],
    ], true);
}

if ($action === 'to_activity') {
    // Convert a kept recommendation into a real, owned calendar activity.
    // Idempotent: the recommendation's batch tag guards duplicate conversions.
    require_once __DIR__ . '/lib/agronomy_scheduler.php';
    $recommendationId = (int)($_POST['recommendation_id'] ?? 0);
    /* LEFT JOIN: account-scope recommendations (farm_id NULL, Milestone 7.3)
       are valid rows; converting to a calendar activity remains farm-only. */
    $stmt = $conn->prepare('SELECT r.*, f.farm_name FROM farm_recommendations r LEFT JOIN farms f ON f.id=r.farm_id WHERE r.id=? AND r.user_id=? AND r.status IN ("pending","accepted") LIMIT 1');
    $stmt->bind_param('ii', $recommendationId, $userId);
    $stmt->execute();
    $recommendation = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$recommendation) {
        reply(200, ['success' => false, 'message' => 'That suggestion was not found or was already handled.'], $wantsJson);
    }
    if ($recommendation['farm_id'] === null) {
        reply(200, ['success' => false, 'message' => 'This suggestion is account-level and does not create a calendar activity.'], $wantsJson);
    }
    $batchTag = 'rec:' . $recommendationId;
    $existing = $conn->prepare('SELECT id FROM farm_calendar_activities WHERE farm_id=? AND generation_batch=? LIMIT 1');
    $existing->bind_param('is', $recommendation['farm_id'], $batchTag);
    $existing->execute();
    $already = $existing->get_result()->fetch_assoc();
    $existing->close();
    if ($already) {
        if (!$wantsJson) { header('Location: calendar.php?view=agenda'); exit; }
        reply(200, ['success' => true, 'message' => 'Already in your calendar.', 'pending_count' => null], true);
    }
    $title = mb_substr(trim((string)$recommendation['title']), 0, 180);
    $description = mb_substr(trim((string)$recommendation['body'] . ($recommendation['suggested_action'] !== null ? "\nSuggested next step: " . $recommendation['suggested_action'] : '')), 0, 500);
    $today = date('Y-m-d');
    $ins = $conn->prepare('INSERT INTO farm_calendar_activities (farm_id, user_id, crop_id, activity_category, title, description, scheduled_date, priority, is_manual, generation_batch) VALUES (?,?,?,?,?,?,?,?,1,?)');
    $category = 'general'; $priority = 'normal'; // bind_param binds by reference
    $ins->bind_param('iiissssss', $recommendation['farm_id'], $userId, $recommendation['crop_id'], $category, $title, $description, $today, $priority, $batchTag);
    $created = $ins->execute();
    $activityId = $created ? $ins->insert_id : null;
    $ins->close();
    if ($created && $activityId) {
        $evt = $conn->prepare('INSERT INTO farm_activity_events (activity_id, action, detail, actor_user_id) VALUES (?,"created",?,?)');
        $detail = 'Converted from a recommendation.';
        $evt->bind_param('isi', $activityId, $detail, $userId);
        $evt->execute();
        $evt->close();
        $acc = $conn->prepare('UPDATE farm_recommendations SET status="accepted" WHERE id=? AND user_id=?');
        $acc->bind_param('ii', $recommendationId, $userId);
        $acc->execute();
        $acc->close();
        if (!$wantsJson) { header('Location: calendar.php?view=agenda'); exit; }
        reply(200, ['success' => true, 'message' => 'Added to your farm calendar for today.', 'pending_count' => null], true);
    }
    reply(200, ['success' => false, 'message' => 'The calendar activity could not be created. Please try again.'], $wantsJson);
}

if ($action === 'accept' || $action === 'dismiss') {
    $recommendationId = (int)($_POST['recommendation_id'] ?? 0);
    $newStatus = $action === 'accept' ? 'accepted' : 'dismissed';
    $stmt = $conn->prepare('UPDATE farm_recommendations SET status=? WHERE id=? AND user_id=? AND status="pending"');
    $stmt->bind_param('sii', $newStatus, $recommendationId, $userId);
    $stmt->execute();
    $changed = $stmt->affected_rows === 1;
    $stmt->close();

    if (!$wantsJson) {
        // No-JS form fallback: redirect back to the page the farmer came from.
        $returnTo = (string)($_POST['return_to'] ?? 'calendar.php');
        if (!preg_match('~^[a-zA-Z0-9_.-]+\.php(\?[a-zA-Z0-9_=&.%+-]*)?$~', $returnTo) || str_starts_with($returnTo, '//')) {
            $returnTo = 'calendar.php';
        }
        header('Location: ' . $returnTo);
        exit;
    }
    $countStmt = $conn->prepare('SELECT COUNT(*) AS n FROM farm_recommendations WHERE user_id=? AND status="pending"');
    $countStmt->bind_param('i', $userId);
    $countStmt->execute();
    $remaining = (int)($countStmt->get_result()->fetch_assoc()['n'] ?? 0);
    $countStmt->close();
    reply(200, ['success' => $changed, 'message' => $changed ? 'Updated.' : 'That suggestion was already handled.', 'pending_count' => $remaining], true);
}

reply(400, ['success' => false, 'message' => 'Unknown request.'], true);
