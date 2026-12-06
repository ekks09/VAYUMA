<?php
declare(strict_types=1);

/**
 * GET / POST /api/calendar/recommendations.php
 * - GET `?farm_id=<id>`: evaluates & returns active weather-linked task recommendations.
 * - POST `{ action: "dismiss", id?, dedupe_key? }`: dismisses an advisory.
 * - POST `{ action: "reschedule", event_id, suggested_date, id?, dedupe_key? }`: reschedules
 *   the conflicting calendar task to the calmer forecast date and marks the advisory resolved.
 */
require_once __DIR__ . '/../_json_bootstrap.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../app/Services/WeatherService.php';
require_once __DIR__ . '/../../app/Services/WeatherAdvisoryService.php';
require_once __DIR__ . '/../../app/Repositories/CalendarEventRepository.php';

use Vayuma\Repositories\CalendarEventRepository;
use Vayuma\Services\WeatherAdvisoryService;
use Vayuma\Services\WeatherService;

$method = vayuma_api_require_methods(['GET', 'POST']);
$userId = vayuma_api_require_auth();

if ($method === 'GET') {
    session_write_close();
    $farmId = isset($_GET['farm_id']) ? (int)$_GET['farm_id'] : 0;
    if ($farmId < 1) {
        vayuma_api_respond(400, false, null, 'Valid farm_id is required.', 'invalid_farm_id');
    }
    $wxService = new WeatherService($conn);
    $bundle = $wxService->getWeatherForFarm($farmId, $userId, false);
    if (empty($bundle['ok'])) {
        $httpStatus = (int)($bundle['http_status'] ?? 503);
        if ($httpStatus === 403) {
            vayuma_api_respond(403, false, null, 'Farm access denied.', 'forbidden');
        }
        vayuma_api_respond(200, true, ['recommendations' => [], 'weather_available' => false]);
    }
    vayuma_api_respond(200, true, [
        'recommendations' => $bundle['advisories'] ?? [],
        'weather_available' => true,
        'fetched_at' => $bundle['fetched_at'] ?? null,
    ]);
}

// POST actions require CSRF
vayuma_api_require_csrf();
$input = vayuma_api_input();
session_write_close();

$action = strtolower(trim((string)($input['action'] ?? 'dismiss')));
$advService = new WeatherAdvisoryService($conn);

if ($action === 'dismiss') {
    $recId = isset($input['id']) && is_numeric($input['id']) ? (int)$input['id'] : null;
    $dedupeKey = isset($input['dedupe_key']) ? trim((string)$input['dedupe_key']) : null;
    $advService->dismissAdvisory($userId, $recId, $dedupeKey);
    vayuma_api_respond(200, true, ['status' => 'dismissed']);
}

if ($action === 'reschedule') {
    $eventId = isset($input['event_id']) ? (int)$input['event_id'] : 0;
    $suggestedDate = trim((string)($input['suggested_date'] ?? ''));
    if ($eventId < 1 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $suggestedDate)) {
        vayuma_api_respond(422, false, null, 'Valid event_id and suggested_date (YYYY-MM-DD) are required.', 'invalid_input');
    }
    $calRepo = new CalendarEventRepository($conn);
    $existing = $calRepo->getOwnedEventById($eventId, $userId);
    if ($existing === null) {
        vayuma_api_respond(403, false, null, 'Event not found or access denied.', 'forbidden');
    }
    $timePart = substr((string)$existing['start_at'], 11, 8) ?: '08:00:00';
    $upd = $calRepo->updateEvent($userId, [
        'id' => $eventId,
        'start_at' => $suggestedDate . ' ' . $timePart,
        'edit_scope' => 'single',
    ]);
    if (!$upd['ok']) {
        vayuma_api_respond((int)$upd['http_status'], false, null, (string)($upd['error'] ?? 'Could not reschedule task.'));
    }

    $recId = isset($input['id']) && is_numeric($input['id']) ? (int)$input['id'] : null;
    $dedupeKey = isset($input['dedupe_key']) ? trim((string)$input['dedupe_key']) : null;
    $advService->dismissAdvisory($userId, $recId, $dedupeKey);

    vayuma_api_respond(200, true, [
        'status' => 'rescheduled',
        'event' => $upd['event'] ?? null,
    ]);
}

vayuma_api_respond(400, false, null, 'Unsupported recommendation action.', 'invalid_action');
