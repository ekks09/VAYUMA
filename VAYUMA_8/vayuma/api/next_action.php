<?php
/**
 * VAYUMA — Next-Action Analyzer (GET). Returns the structured, 1-click
 * schedulable actions from the deterministic agronomy interval rules over the
 * farmer's recent logs. Read-only and session-gated.
 */
session_start();
header('Content-Type: application/json');
require_once __DIR__ . '/../includes/api_response.php';
require_once __DIR__ . '/../includes/agronomy_rules.php';
require_once __DIR__ . '/../config/db.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') vayuma_api_json(false, null, 'method', false, 400);
if ((int)($_SESSION['user_id'] ?? 0) < 1 || ($_SESSION['logged_in'] ?? false) !== true) vayuma_api_json(false, null, 'auth', false, 403);

$userId = (int)$_SESSION['user_id'];
try {
    $actions = vayuma_agro_next_actions($conn, $userId);
    vayuma_api_json(true, ['actions' => $actions, 'count' => count($actions)], '');
} catch (Throwable $e) {
    error_log('VAYUMA next-action analysis failed.');
    vayuma_api_json(false, null, 'analysis temporarily unavailable', true, 500);
}
