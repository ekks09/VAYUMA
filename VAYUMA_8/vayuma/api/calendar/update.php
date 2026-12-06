<?php
declare(strict_types=1);

/**
 * POST /api/calendar/update.php
 * Handles modal edits, FullCalendar drag-and-drop (`eventDrop`), duration resize (`eventResize`),
 * and recurring scope (`edit_scope`: `'single'` vs `'series'`).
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
$res = $repo->updateEvent($userId, $input);

if (!$res['ok']) {
    vayuma_api_respond((int)$res['http_status'], false, null, (string)($res['error'] ?? 'Could not update event.'), (string)($res['code'] ?? 'error'));
}

vayuma_api_respond((int)$res['http_status'], true, [
    'event' => $res['event'] ?? null,
]);
