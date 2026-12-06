<?php
declare(strict_types=1);

/**
 * POST /api/calendar/create.php
 * Creates a new `farm_calendar_events` record (with `client_mutation_id` offline idempotency
 * and automatic `farm_event_reminders` scheduling).
 */
require_once __DIR__ . '/../_json_bootstrap.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../app/Repositories/CalendarEventRepository.php';

use Vayuma\Repositories\CalendarEventRepository;

vayuma_api_require_methods(['POST']);
$userId = vayuma_api_require_auth();
vayuma_api_require_csrf();
$input = vayuma_api_input();
session_write_close();

$repo = new CalendarEventRepository($conn);
$res = $repo->createEvent($userId, $input);

if (!$res['ok']) {
    vayuma_api_respond((int)$res['http_status'], false, null, (string)($res['error'] ?? 'Could not create event.'), (string)($res['code'] ?? 'error'));
}

vayuma_api_respond((int)$res['http_status'], true, [
    'event' => $res['event'] ?? null,
]);
