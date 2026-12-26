<?php
/**
 * VAYUMA — Create community post endpoint.
 * Writes to farmer_circle_posts table.
 */
session_start();
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/csrf.php';

header('Content-Type: application/json; charset=utf-8');

if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Not authenticated']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

if (!vayuma_csrf_valid()) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'CSRF token invalid']);
    exit;
}

$userId = (int)$_SESSION['user_id'];
$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    $input = [];
}

$title = trim((string)($input['title'] ?? ''));
$body = trim((string)($input['body'] ?? ''));
$location = trim((string)($input['location'] ?? ''));
$quantity = trim((string)($input['quantity'] ?? ''));
$unit = trim((string)($input['unit'] ?? ''));
$price_per_unit = (float)($input['price_per_unit'] ?? 0);

if ($body === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Post content is required']);
    exit;
}

try {
    $stmt = $conn->prepare("
        INSERT INTO farmer_circle_posts
        (user_id, produce_name, body, location, quantity, unit, price_per_unit, status, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, 'available', NOW())
    ");
    if (!$stmt) {
        throw new RuntimeException('Failed to prepare insert statement');
    }
    $stmt->bind_param('issssds', $userId, $title, $body, $location, $quantity, $unit, $price_per_unit);
    $stmt->execute();
    $insertId = (int)$stmt->insert_id;
    $stmt->close();

    echo json_encode([
        'ok' => true,
        'post_id' => $insertId,
        'message' => 'Post created successfully'
    ]);
} catch (Throwable $e) {
    error_log('Community create post error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Failed to create post']);
}