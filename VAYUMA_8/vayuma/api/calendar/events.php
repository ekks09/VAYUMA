<?php
declare(strict_types=1);

/**
 * GET /api/calendar/events.php
 * Query params: start, end (ISO-8601), farm_id?, crop_id?, category?, status_tab?
 * Returns FullCalendar-compatible events inside `{ "ok": true, "data": { "events": [...] }, "error": null }`.
 */
require_once __DIR__ . '/../_json_bootstrap.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../app/Repositories/CalendarEventRepository.php';

use Vayuma\Repositories\CalendarEventRepository;

vayuma_api_require_methods(['GET']);
$userId = vayuma_api_require_auth();
session_write_close();

$start = trim((string)($_GET['start'] ?? date('Y-m-01')));
$end = trim((string)($_GET['end'] ?? date('Y-m-t', strtotime('+35 days'))));

$farmId = isset($_GET['farm_id']) && (int)$_GET['farm_id'] > 0 ? (int)$_GET['farm_id'] : null;
$cropId = isset($_GET['crop_id']) && (int)$_GET['crop_id'] > 0 ? (int)$_GET['crop_id'] : null;
$category = isset($_GET['category']) ? trim((string)$_GET['category']) : null;
$statusTab = isset($_GET['status_tab']) ? trim((string)$_GET['status_tab']) : null;

$repo = new CalendarEventRepository($conn);
if ($farmId !== null && $repo->verifyOwnedFarm($farmId, $userId) === null) {
    vayuma_api_respond(403, false, null, 'Farm not found or access denied.', 'forbidden_farm');
}

$events = $repo->listEventsInRange($userId, $start, $end, [
    'farm_id' => $farmId,
    'crop_id' => $cropId,
    'category' => $category,
    'status_tab' => $statusTab,
]);

vayuma_api_respond(200, true, [
    'events' => $events,
    'count' => count($events),
]);
