<?php
/**
 * VAYUMA — Community feed endpoint (simple).
 * Reads posts from farmer_circle_posts table.
 * Returns JSON array of posts for the community feed.
 */
session_start();
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/csrf.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');

if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Not authenticated']);
    exit;
}

$userId = (int)$_SESSION['user_id'];
$offset = max(0, (int)($_GET['offset'] ?? 0));
$limit = max(1, min(50, (int)($_GET['limit'] ?? 20)));

try {
    // Try farmer_circle_posts table first
    $sql = "
        SELECT fcp.id, fcp.user_id, fcp.produce_name as title, fcp.body as body,
               fcp.image as image_url, fcp.location, fcp.quantity, fcp.unit,
               fcp.price_per_unit, fcp.created_at,
               u.full_name as author_name, u.role as farmer_role
        FROM farmer_circle_posts fcp
        LEFT JOIN users u ON u.id = fcp.user_id
        WHERE fcp.status = 'available'
        ORDER BY fcp.created_at DESC
        LIMIT ? OFFSET ?
    ";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Failed to prepare feed query');
    }
    $stmt->bind_param('ii', $limit, $offset);
    $stmt->execute();
    $result = $stmt->get_result();
    $posts = [];
    while ($row = $result->fetch_assoc()) {
        $posts[] = [
            'id' => (int)$row['id'],
            'user_id' => (int)$row['user_id'],
            'author_name' => htmlspecialchars((string)($row['full_name'] ?? 'Farmer'), ENT_QUOTES, 'UTF-8'),
            'author_role' => (string)($row['farmer_role'] ?? 'farmer'),
            'title' => htmlspecialchars((string)($row['title'] ?? ''), ENT_QUOTES, 'UTF-8'),
            'body' => htmlspecialchars((string)($row['body'] ?? ''), ENT_QUOTES, 'UTF-8'),
            'image_url' => (string)($row['image_url'] ?? ''),
            'location' => (string)($row['location'] ?? ''),
            'quantity' => (string)($row['quantity'] ?? ''),
            'unit' => (string)($row['unit'] ?? ''),
            'price_per_unit' => (float)($row['price_per_unit'] ?? 0),
            'created_at' => (string)($row['created_at'] ?? ''),
            'is_own' => (int)$row['user_id'] === $userId
        ];
    }
    $stmt->close();

    echo json_encode([
        'ok' => true,
        'posts' => $posts,
        'count' => count($posts),
        'has_more' => count($posts) === $limit
    ]);
} catch (Throwable $e) {
    error_log('Community feed simple error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Feed unavailable']);
}