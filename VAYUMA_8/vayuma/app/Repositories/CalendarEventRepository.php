<?php
declare(strict_types=1);

namespace Vayuma\Repositories;

use DateInterval;
use DateTimeImmutable;
use mysqli;
use Throwable;

/**
 * Smart Agricultural Calendar Repository & Recurrence Engine (`farm_calendar_events`).
 *
 * Capabilities:
 *   - Strict multi-farm ownership (`farms.user_id = ?`) and crop validation (`farm_crops.farm_id = ?`).
 *   - FullCalendar-ready event normalization with category color palette.
 *   - Recurring series expansion (`none`, `daily`, `weekly`, `biweekly`, `monthly`, `custom` RRULE)
 *     plus single-occurrence detach/exception support (`recurrence_parent_id` + `recurrence_exception_date`)
 *     and entire-series updates/deletes.
 *   - Offline mutation idempotency via unique `(user_id, client_mutation_id)`.
 *   - Automatic scheduling & cancellation of `farm_event_reminders` rows.
 *   - Seamless read-through & status sync with legacy `farm_calendar_activities` so deterministic
 *     agronomic blueprint schedules appear inside FullCalendar automatically.
 */
final class CalendarEventRepository
{
    public const CATEGORIES = [
        'planting' => ['label' => 'Planting', 'color' => '#10B981', 'text' => '#052E16'],
        'irrigation' => ['label' => 'Irrigation', 'color' => '#38BDF8', 'text' => '#082F49'],
        'fertilizing' => ['label' => 'Fertilizing', 'color' => '#A3E635', 'text' => '#052E16'],
        'spraying' => ['label' => 'Spraying', 'color' => '#FBBF24', 'text' => '#1F1300'],
        'harvesting' => ['label' => 'Harvesting', 'color' => '#F97316', 'text' => '#270E02'],
        'scouting' => ['label' => 'Scouting', 'color' => '#34D399', 'text' => '#052E16'],
        'personal_reminder' => ['label' => 'Personal Reminder', 'color' => '#A78BFA', 'text' => '#1E1B4B'],
    ];

    public const PRIORITIES = ['low', 'medium', 'high', 'critical'];
    public const STATUSES = ['planned', 'in_progress', 'completed', 'skipped', 'overdue'];
    public const RECURRENCES = ['none', 'daily', 'weekly', 'biweekly', 'monthly', 'custom'];

    private $conn;

    public function __construct($conn)
    {
        $this->conn = $conn;
    }

    /**
     * Map legacy `farm_calendar_activities.activity_category` to Smart Calendar category enum.
     */
    public static function mapLegacyCategory(string $legacy): string
    {
        return match ($legacy) {
            'planting', 'establishment', 'land_preparation' => 'planting',
            'irrigation' => 'irrigation',
            'fertilisation' => 'fertilizing',
            'pest_disease' => 'spraying',
            'harvest', 'post_harvest' => 'harvesting',
            'weed_management', 'pruning_maintenance' => 'scouting',
            default => 'personal_reminder',
        };
    }

    /**
     * Validate that $farmId belongs to $userId.
     *
     * @return array<string, mixed>|null
     */
    public function verifyOwnedFarm(int $farmId, int $userId): ?array
    {
        if ($farmId < 1 || $userId < 1) {
            return null;
        }
        try {
            $stmt = $this->conn->prepare(
                'SELECT id, user_id, farm_name FROM farms WHERE id = ? AND user_id = ? AND status = "active" LIMIT 1'
            );
            if (!$stmt) {
                return null;
            }
            $stmt->bind_param('ii', $farmId, $userId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            return is_array($row) ? $row : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Validate that $cropId belongs to $farmId.
     */
    public function verifyFarmCrop(int $cropId, int $farmId): bool
    {
        if ($cropId < 1 || $farmId < 1) {
            return false;
        }
        try {
            $stmt = $this->conn->prepare('SELECT id FROM farm_crops WHERE id = ? AND farm_id = ? LIMIT 1');
            if (!$stmt) {
                return false;
            }
            $stmt->bind_param('ii', $cropId, $farmId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            return is_array($row);
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Query & expand calendar events across `[rangeStart, rangeEnd]` with Farm, Crop, Category, and Status filters.
     *
     * @param array{
     *   farm_id?: int|null,
     *   crop_id?: int|null,
     *   category?: string|null,
     *   status_tab?: string|null
     * } $filters
     * @return list<array<string, mixed>>
     */
    public function listEventsInRange(
        int $userId,
        string $rangeStart,
        string $rangeEnd,
        array $filters = []
    ): array {
        if ($userId < 1) {
            return [];
        }

        $startDt = self::parseDateTime($rangeStart) ?? new DateTimeImmutable('first day of this month 00:00:00');
        $endDt = self::parseDateTime($rangeEnd) ?? $startDt->modify('+42 days');
        if ($endDt < $startDt) {
            $endDt = $startDt->modify('+31 days');
        }

        $farmFilter = isset($filters['farm_id']) && (int)$filters['farm_id'] > 0 ? (int)$filters['farm_id'] : null;
        $cropFilter = isset($filters['crop_id']) && (int)$filters['crop_id'] > 0 ? (int)$filters['crop_id'] : null;
        $catFilter = isset($filters['category']) && isset(self::CATEGORIES[(string)$filters['category']])
            ? (string)$filters['category']
            : null;
        $statusTab = isset($filters['status_tab']) ? strtolower(trim((string)$filters['status_tab'])) : '';

        $this->syncOverdueStatuses($userId);

        $rawRows = $this->fetchRawEventRows($userId, $startDt, $endDt, $farmFilter, $cropFilter, $catFilter);
        $expanded = $this->expandSeriesAndExceptions($rawRows, $startDt, $endDt);

        // Merge unmirrored legacy farm_calendar_activities so deterministic crop schedules show seamlessly
        $legacyItems = $this->fetchLegacyActivities($userId, $startDt, $endDt, $farmFilter, $cropFilter, $catFilter);
        $combined = array_merge($expanded, $legacyItems);

        // Apply status tab filter ('upcoming', 'overdue', 'completed') if requested
        if ($statusTab !== '' && $statusTab !== 'all') {
            $combined = array_values(array_filter($combined, static function (array $ev) use ($statusTab): bool {
                $st = (string)($ev['extendedProps']['status'] ?? 'planned');
                return match ($statusTab) {
                    'upcoming' => in_array($st, ['planned', 'in_progress'], true),
                    'overdue' => $st === 'overdue',
                    'completed' => $st === 'completed',
                    default => true,
                };
            }));
        }

        usort($combined, static fn(array $a, array $b): int => strcmp((string)$a['start'], (string)$b['start']));
        return $combined;
    }

    /**
     * Pure recurrence expander (also directly unit-testable without DB).
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public function expandSeriesAndExceptions(
        array $rows,
        DateTimeImmutable $windowStart,
        DateTimeImmutable $windowEnd
    ): array {
        // Index child exceptions by "parentId:YYYY-MM-DD"
        $exceptionsByParentDate = [];
        $standaloneRows = [];
        $seriesMasters = [];

        foreach ($rows as $row) {
            $parentId = isset($row['recurrence_parent_id']) && $row['recurrence_parent_id'] !== null
                ? (int)$row['recurrence_parent_id']
                : null;
            $exDate = isset($row['recurrence_exception_date']) && $row['recurrence_exception_date'] !== ''
                ? (string)$row['recurrence_exception_date']
                : null;

            if ($parentId !== null && $exDate !== null) {
                $exceptionsByParentDate[$parentId . ':' . $exDate] = $row;
                if (((int)($row['is_cancelled_occurrence'] ?? 0)) === 0) {
                    $evDt = self::parseDateTime((string)$row['start_at']);
                    if ($evDt !== null && $evDt <= $windowEnd && $evDt >= $windowStart->modify('-1 day')) {
                        $standaloneRows[] = $this->formatFullCalendarEvent($row, null);
                    }
                }
                continue;
            }

            $recType = (string)($row['recurrence_type'] ?? 'none');
            if ($recType !== 'none') {
                $seriesMasters[] = $row;
            } else {
                $standaloneRows[] = $this->formatFullCalendarEvent($row, null);
            }
        }

        $out = $standaloneRows;

        foreach ($seriesMasters as $master) {
            $masterId = (int)$master['id'];
            $masterStart = self::parseDateTime((string)$master['start_at']);
            if ($masterStart === null) {
                continue;
            }
            $masterEnd = !empty($master['end_at']) ? self::parseDateTime((string)$master['end_at']) : null;
            $durationSeconds = ($masterEnd !== null && $masterEnd > $masterStart)
                ? ($masterEnd->getTimestamp() - $masterStart->getTimestamp())
                : 0;

            $untilDt = !empty($master['recurrence_until'])
                ? self::parseDateTime((string)$master['recurrence_until'] . ' 23:59:59')
                : null;
            $effectiveEnd = ($untilDt !== null && $untilDt < $windowEnd) ? $untilDt : $windowEnd;

            $occurrences = self::generateOccurrenceDates(
                $masterStart,
                (string)$master['recurrence_type'],
                (string)($master['recurrence_rule'] ?? ''),
                $windowStart,
                $effectiveEnd,
                120
            );

            foreach ($occurrences as $occStart) {
                $occDateKey = $occStart->format('Y-m-d');
                if (isset($exceptionsByParentDate[$masterId . ':' . $occDateKey])) {
                    // Either cancelled single occurrence or replaced by detached exception row above
                    continue;
                }
                $occRow = $master;
                $occRow['start_at'] = $occStart->format('Y-m-d H:i:s');
                if ($durationSeconds > 0) {
                    $occRow['end_at'] = $occStart->modify('+' . $durationSeconds . ' seconds')->format('Y-m-d H:i:s');
                }
                $out[] = $this->formatFullCalendarEvent($occRow, $occDateKey);
            }
        }

        return $out;
    }

    /**
     * Generate occurrence DateTimeImmutables within `[$windowStart, $windowEnd]`.
     *
     * @return list<DateTimeImmutable>
     */
    public static function generateOccurrenceDates(
        DateTimeImmutable $anchor,
        string $recurrenceType,
        string $rrule,
        DateTimeImmutable $windowStart,
        DateTimeImmutable $windowEnd,
        int $maxInstances = 120
    ): array {
        if ($anchor > $windowEnd) {
            return [];
        }

        $stepSpec = match ($recurrenceType) {
            'daily' => '+1 day',
            'weekly' => '+7 days',
            'biweekly' => '+14 days',
            'monthly' => '+1 month',
            'custom' => self::parseCustomRruleStep($rrule),
            default => null,
        };

        if ($stepSpec === null) {
            return ($anchor >= $windowStart && $anchor <= $windowEnd) ? [$anchor] : [];
        }

        $list = [];
        $cursor = $anchor;
        $safety = 0;
        while ($cursor <= $windowEnd && count($list) < $maxInstances && $safety < 750) {
            $safety++;
            if ($cursor >= $windowStart->modify('-1 day')) {
                $list[] = $cursor;
            }
            $next = $cursor->modify($stepSpec);
            if ($next <= $cursor) {
                break;
            }
            $cursor = $next;
        }
        return $list;
    }

    /**
     * Parse basic RFC 5545 RRULE (`FREQ=DAILY|WEEKLY|MONTHLY;INTERVAL=n`) into modify string.
     */
    public static function parseCustomRruleStep(string $rrule): ?string
    {
        $upper = strtoupper(trim($rrule));
        if ($upper === '') {
            return '+7 days';
        }
        $freq = 'WEEKLY';
        $interval = 1;
        foreach (explode(';', $upper) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($k === 'FREQ' && in_array($v, ['DAILY', 'WEEKLY', 'MONTHLY'], true)) {
                $freq = $v;
            } elseif ($k === 'INTERVAL' && ctype_digit($v) && (int)$v >= 1 && (int)$v <= 52) {
                $interval = (int)$v;
            }
        }
        return match ($freq) {
            'DAILY' => '+' . $interval . ' day' . ($interval > 1 ? 's' : ''),
            'MONTHLY' => '+' . $interval . ' month' . ($interval > 1 ? 's' : ''),
            default => '+' . ($interval * 7) . ' days',
        };
    }

    /**
     * Create a new calendar event (with idempotent `client_mutation_id` deduplication).
     *
     * @param array<string, mixed> $input
     * @return array{ok:bool,http_status:int,event?:array<string,mixed>,error?:string,code?:string}
     */
    public function createEvent(int $userId, array $input): array
    {
        $mutationId = self::sanitizeMutationId($input['client_mutation_id'] ?? null);
        if ($mutationId !== null) {
            $existing = $this->findByMutationId($userId, $mutationId);
            if ($existing !== null) {
                return [
                    'ok' => true,
                    'http_status' => 200,
                    'event' => $this->formatFullCalendarEvent($existing, null),
                ];
            }
        }

        $validated = $this->validatePayload($userId, $input);
        if (!$validated['ok']) {
            return $validated;
        }
        $d = $validated['data'];

        try {
            $stmt = $this->conn->prepare(
                'INSERT INTO farm_calendar_events
                    (user_id, farm_id, crop_id, title, description, category,
                     start_at, end_at, all_day, recurrence_type, recurrence_rule, recurrence_until,
                     priority, reminder_offset_minutes, status, notes, completed_at, client_mutation_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            if (!$stmt) {
                return ['ok' => false, 'http_status' => 503, 'code' => 'migrate', 'error' => 'Calendar database migration required.'];
            }
            $completedAt = $d['status'] === 'completed' ? date('Y-m-d H:i:s') : null;
            $stmt->bind_param(
                'iiisssssissssissss',
                $userId,
                $d['farm_id'],
                $d['crop_id'],
                $d['title'],
                $d['description'],
                $d['category'],
                $d['start_at'],
                $d['end_at'],
                $d['all_day'],
                $d['recurrence_type'],
                $d['recurrence_rule'],
                $d['recurrence_until'],
                $d['priority'],
                $d['reminder_offset_minutes'],
                $d['status'],
                $d['notes'],
                $completedAt,
                $mutationId
            );
            $stmt->execute();
            $newId = (int)$stmt->insert_id;
            $stmt->close();

            $this->syncEventReminder(
                eventId: $newId,
                userId: $userId,
                farmId: $d['farm_id'],
                startAt: $d['start_at'],
                offsetMinutes: $d['reminder_offset_minutes'],
                status: $d['status']
            );

            $created = $this->getOwnedEventById($newId, $userId);
            return [
                'ok' => true,
                'http_status' => 201,
                'event' => $created !== null ? $this->formatFullCalendarEvent($created, null) : ['id' => (string)$newId],
            ];
        } catch (Throwable $e) {
            error_log('CalendarEventRepository::createEvent failed: ' . $e->getMessage());
            return ['ok' => false, 'http_status' => 500, 'code' => 'db_error', 'error' => 'Could not save calendar event.'];
        }
    }

    /**
     * Update an existing event, supporting drag-and-drop/resize partial updates AND
     * recurring edit scope (`single` detached occurrence vs `series` master update).
     *
     * @param array<string, mixed> $input
     * @return array{ok:bool,http_status:int,event?:array<string,mixed>,error?:string,code?:string}
     */
    public function updateEvent(int $userId, array $input): array
    {
        $rawId = (string)($input['id'] ?? $input['event_id'] ?? '');
        if (str_starts_with($rawId, 'legacy-')) {
            return $this->rescheduleLegacyActivity($userId, (int)substr($rawId, 7), $input);
        }

        // Handle virtual recurring occurrence IDs formatted as "<masterId>@<YYYY-MM-DD>"
        $occurrenceDate = isset($input['occurrence_date']) ? trim((string)$input['occurrence_date']) : '';
        if (str_contains($rawId, '@')) {
            [$idPart, $datePart] = explode('@', $rawId, 2);
            $eventId = (int)$idPart;
            if ($occurrenceDate === '') {
                $occurrenceDate = substr($datePart, 0, 10);
            }
        } else {
            $eventId = (int)$rawId;
        }

        if ($eventId < 1) {
            return ['ok' => false, 'http_status' => 400, 'code' => 'invalid_id', 'error' => 'Valid event ID is required.'];
        }

        $existing = $this->getOwnedEventById($eventId, $userId);
        if ($existing === null) {
            return ['ok' => false, 'http_status' => 403, 'code' => 'forbidden', 'error' => 'Event not found or access denied.'];
        }

        $editScope = strtolower(trim((string)($input['edit_scope'] ?? 'series')));
        $isRecurringMaster = ((string)$existing['recurrence_type']) !== 'none' && $existing['recurrence_parent_id'] === null;

        // Merge partial drag/resize fields onto existing record before validation
        $mergedInput = [
            'farm_id' => $input['farm_id'] ?? $existing['farm_id'],
            'crop_id' => array_key_exists('crop_id', $input) ? $input['crop_id'] : $existing['crop_id'],
            'title' => $input['title'] ?? $existing['title'],
            'description' => array_key_exists('description', $input) ? $input['description'] : $existing['description'],
            'category' => $input['category'] ?? $existing['category'],
            'start_at' => $input['start_at'] ?? $input['start'] ?? $existing['start_at'],
            'end_at' => array_key_exists('end_at', $input) ? $input['end_at'] : (array_key_exists('end', $input) ? $input['end'] : $existing['end_at']),
            'all_day' => array_key_exists('all_day', $input) ? $input['all_day'] : $existing['all_day'],
            'recurrence_type' => ($isRecurringMaster && $editScope === 'single') ? 'none' : ($input['recurrence_type'] ?? $existing['recurrence_type']),
            'recurrence_rule' => $input['recurrence_rule'] ?? $existing['recurrence_rule'],
            'recurrence_until' => array_key_exists('recurrence_until', $input) ? $input['recurrence_until'] : $existing['recurrence_until'],
            'priority' => $input['priority'] ?? $existing['priority'],
            'reminder_offset_minutes' => array_key_exists('reminder_offset_minutes', $input) ? $input['reminder_offset_minutes'] : $existing['reminder_offset_minutes'],
            'status' => $input['status'] ?? $existing['status'],
            'notes' => array_key_exists('notes', $input) ? $input['notes'] : $existing['notes'],
        ];

        $validated = $this->validatePayload($userId, $mergedInput);
        if (!$validated['ok']) {
            return $validated;
        }
        $d = $validated['data'];

        // Single-occurrence detach from a recurring series
        if ($isRecurringMaster && $editScope === 'single' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $occurrenceDate)) {
            return $this->detachSingleOccurrence($userId, $eventId, $occurrenceDate, $d);
        }

        try {
            $completedAt = $d['status'] === 'completed'
                ? ($existing['completed_at'] ?: date('Y-m-d H:i:s'))
                : null;

            $stmt = $this->conn->prepare(
                'UPDATE farm_calendar_events
                 SET farm_id = ?, crop_id = ?, title = ?, description = ?, category = ?,
                     start_at = ?, end_at = ?, all_day = ?, recurrence_type = ?,
                     recurrence_rule = ?, recurrence_until = ?, priority = ?,
                     reminder_offset_minutes = ?, status = ?, notes = ?, completed_at = ?
                 WHERE id = ? AND user_id = ?'
            );
            if (!$stmt) {
                return ['ok' => false, 'http_status' => 500, 'code' => 'db_error', 'error' => 'Update unavailable.'];
            }
            $stmt->bind_param(
                'iisssssissssisssii',
                $d['farm_id'],
                $d['crop_id'],
                $d['title'],
                $d['description'],
                $d['category'],
                $d['start_at'],
                $d['end_at'],
                $d['all_day'],
                $d['recurrence_type'],
                $d['recurrence_rule'],
                $d['recurrence_until'],
                $d['priority'],
                $d['reminder_offset_minutes'],
                $d['status'],
                $d['notes'],
                $completedAt,
                $eventId,
                $userId
            );
            $stmt->execute();
            $stmt->close();

            $this->syncEventReminder(
                eventId: $eventId,
                userId: $userId,
                farmId: $d['farm_id'],
                startAt: $d['start_at'],
                offsetMinutes: $d['reminder_offset_minutes'],
                status: $d['status']
            );

            $updated = $this->getOwnedEventById($eventId, $userId);
            return [
                'ok' => true,
                'http_status' => 200,
                'event' => $updated !== null ? $this->formatFullCalendarEvent($updated, null) : ['id' => (string)$eventId],
            ];
        } catch (Throwable $e) {
            error_log('CalendarEventRepository::updateEvent failed: ' . $e->getMessage());
            return ['ok' => false, 'http_status' => 500, 'code' => 'db_error', 'error' => 'Could not update event.'];
        }
    }

    /**
     * Delete either a single recurring occurrence (`delete_scope = 'single'`) or an entire event/series (`series`).
     *
     * @param array<string, mixed> $input
     * @return array{ok:bool,http_status:int,deleted_id?:string,error?:string,code?:string}
     */
    public function deleteEvent(int $userId, array $input): array
    {
        $rawId = (string)($input['id'] ?? $input['event_id'] ?? '');
        if (str_starts_with($rawId, 'legacy-')) {
            $legId = (int)substr($rawId, 7);
            return $this->cancelLegacyActivity($userId, $legId);
        }

        $occurrenceDate = isset($input['occurrence_date']) ? trim((string)$input['occurrence_date']) : '';
        if (str_contains($rawId, '@')) {
            [$idPart, $datePart] = explode('@', $rawId, 2);
            $eventId = (int)$idPart;
            if ($occurrenceDate === '') {
                $occurrenceDate = substr($datePart, 0, 10);
            }
        } else {
            $eventId = (int)$rawId;
        }

        if ($eventId < 1) {
            return ['ok' => false, 'http_status' => 400, 'code' => 'invalid_id', 'error' => 'Valid event ID is required.'];
        }

        $existing = $this->getOwnedEventById($eventId, $userId);
        if ($existing === null) {
            return ['ok' => false, 'http_status' => 403, 'code' => 'forbidden', 'error' => 'Event not found or access denied.'];
        }

        $deleteScope = strtolower(trim((string)($input['delete_scope'] ?? 'series')));
        $isRecurringMaster = ((string)$existing['recurrence_type']) !== 'none' && $existing['recurrence_parent_id'] === null;

        try {
            if ($isRecurringMaster && $deleteScope === 'single' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $occurrenceDate)) {
                // Insert cancelled tombstone exception for this specific date
                $stmt = $this->conn->prepare(
                    'INSERT INTO farm_calendar_events
                        (user_id, farm_id, crop_id, title, category, start_at, all_day,
                         recurrence_type, recurrence_parent_id, recurrence_exception_date,
                         is_cancelled_occurrence, priority, status)
                     VALUES (?, ?, ?, ?, ?, ?, ?, "none", ?, ?, 1, ?, "skipped")
                     ON DUPLICATE KEY UPDATE is_cancelled_occurrence = 1, status = "skipped"'
                );
                if ($stmt) {
                    $occStart = $occurrenceDate . ' ' . substr((string)$existing['start_at'], 11, 8);
                    $farmId = (int)$existing['farm_id'];
                    $cropId = $existing['crop_id'] !== null ? (int)$existing['crop_id'] : null;
                    $title = (string)$existing['title'];
                    $cat = (string)$existing['category'];
                    $allDay = (int)$existing['all_day'];
                    $prio = (string)$existing['priority'];
                    $stmt->bind_param(
                        'iiisssiiss',
                        $userId,
                        $farmId,
                        $cropId,
                        $title,
                        $cat,
                        $occStart,
                        $allDay,
                        $eventId,
                        $occurrenceDate,
                        $prio
                    );
                    $stmt->execute();
                    $stmt->close();
                }
                return ['ok' => true, 'http_status' => 200, 'deleted_id' => $eventId . '@' . $occurrenceDate];
            }

            // Delete entire series (including child exceptions) + cancel reminders
            $delChild = $this->conn->prepare('DELETE FROM farm_calendar_events WHERE recurrence_parent_id = ? AND user_id = ?');
            if ($delChild) {
                $delChild->bind_param('ii', $eventId, $userId);
                $delChild->execute();
                $delChild->close();
            }

            $delMain = $this->conn->prepare('DELETE FROM farm_calendar_events WHERE id = ? AND user_id = ?');
            if (!$delMain) {
                return ['ok' => false, 'http_status' => 500, 'code' => 'db_error', 'error' => 'Delete unavailable.'];
            }
            $delMain->bind_param('ii', $eventId, $userId);
            $delMain->execute();
            $delMain->close();

            return ['ok' => true, 'http_status' => 200, 'deleted_id' => (string)$eventId];
        } catch (Throwable $e) {
            error_log('CalendarEventRepository::deleteEvent failed: ' . $e->getMessage());
            return ['ok' => false, 'http_status' => 500, 'code' => 'db_error', 'error' => 'Could not delete event.'];
        }
    }

    /**
     * One-tap mark complete / reopen an event or single occurrence.
     *
     * @param array<string, mixed> $input
     * @return array{ok:bool,http_status:int,event?:array<string,mixed>,error?:string,code?:string}
     */
    public function completeEvent(int $userId, array $input): array
    {
        $rawId = (string)($input['id'] ?? $input['event_id'] ?? '');
        $completedFlag = !isset($input['completed']) || (bool)$input['completed'];
        $notes = isset($input['notes']) ? mb_substr(trim((string)$input['notes']), 0, 1500) : null;

        if (str_starts_with($rawId, 'legacy-')) {
            return $this->completeLegacyActivity($userId, (int)substr($rawId, 7), $completedFlag, $notes);
        }

        $occurrenceDate = isset($input['occurrence_date']) ? trim((string)$input['occurrence_date']) : '';
        if (str_contains($rawId, '@')) {
            [$idPart, $datePart] = explode('@', $rawId, 2);
            $eventId = (int)$idPart;
            if ($occurrenceDate === '') {
                $occurrenceDate = substr($datePart, 0, 10);
            }
        } else {
            $eventId = (int)$rawId;
        }

        if ($eventId < 1) {
            return ['ok' => false, 'http_status' => 400, 'code' => 'invalid_id', 'error' => 'Valid event ID is required.'];
        }

        $existing = $this->getOwnedEventById($eventId, $userId);
        if ($existing === null) {
            return ['ok' => false, 'http_status' => 403, 'code' => 'forbidden', 'error' => 'Event not found or access denied.'];
        }

        $newStatus = $completedFlag ? 'completed' : 'planned';
        $isRecurringMaster = ((string)$existing['recurrence_type']) !== 'none' && $existing['recurrence_parent_id'] === null;

        // Completing a single occurrence of a recurring task detaches just that date
        if ($isRecurringMaster && preg_match('/^\d{4}-\d{2}-\d{2}$/', $occurrenceDate)) {
            $d = [
                'farm_id' => (int)$existing['farm_id'],
                'crop_id' => $existing['crop_id'] !== null ? (int)$existing['crop_id'] : null,
                'title' => (string)$existing['title'],
                'description' => $existing['description'],
                'category' => (string)$existing['category'],
                'start_at' => $occurrenceDate . ' ' . substr((string)$existing['start_at'], 11, 8),
                'end_at' => null,
                'all_day' => (int)$existing['all_day'],
                'recurrence_type' => 'none',
                'recurrence_rule' => null,
                'recurrence_until' => null,
                'priority' => (string)$existing['priority'],
                'reminder_offset_minutes' => null,
                'status' => $newStatus,
                'notes' => $notes ?? $existing['notes'],
            ];
            return $this->detachSingleOccurrence($userId, $eventId, $occurrenceDate, $d);
        }

        try {
            $completedAt = $completedFlag ? date('Y-m-d H:i:s') : null;
            $finalNotes = $notes !== null && $notes !== '' ? $notes : $existing['notes'];

            $stmt = $this->conn->prepare(
                'UPDATE farm_calendar_events
                 SET status = ?, completed_at = ?, notes = ?
                 WHERE id = ? AND user_id = ?'
            );
            if (!$stmt) {
                return ['ok' => false, 'http_status' => 500, 'code' => 'db_error', 'error' => 'Completion update unavailable.'];
            }
            $stmt->bind_param('sssii', $newStatus, $completedAt, $finalNotes, $eventId, $userId);
            $stmt->execute();
            $stmt->close();

            $this->syncEventReminder(
                eventId: $eventId,
                userId: $userId,
                farmId: (int)$existing['farm_id'],
                startAt: (string)$existing['start_at'],
                offsetMinutes: $existing['reminder_offset_minutes'] !== null ? (int)$existing['reminder_offset_minutes'] : null,
                status: $newStatus
            );

            // Publish platform AI event best-effort
            if ($completedFlag) {
                $aiEventsFile = dirname(__DIR__, 2) . '/lib/ai/events.php';
                if (is_file($aiEventsFile)) {
                    require_once $aiEventsFile;
                    if (function_exists('vayuma_ai_event_publish')) {
                        try {
                            vayuma_ai_event_publish($this->conn, 'activity_completed', $userId, 'calendar_event', $eventId, ['farm_id' => (int)$existing['farm_id']]);
                        } catch (Throwable $e) {
                            // Non-blocking
                        }
                    }
                }
            }

            $updated = $this->getOwnedEventById($eventId, $userId);
            return [
                'ok' => true,
                'http_status' => 200,
                'event' => $updated !== null ? $this->formatFullCalendarEvent($updated, null) : ['id' => (string)$eventId],
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'http_status' => 500, 'code' => 'db_error', 'error' => 'Could not update completion state.'];
        }
    }

    /**
     * Format a DB row into a FullCalendar Standard Event Object.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function formatFullCalendarEvent(array $row, ?string $occurrenceDate): array
    {
        $catKey = (string)($row['category'] ?? 'personal_reminder');
        $catMeta = self::CATEGORIES[$catKey] ?? self::CATEGORIES['personal_reminder'];
        $status = (string)($row['status'] ?? 'planned');
        $allDay = ((int)($row['all_day'] ?? 1)) === 1;

        $startRaw = (string)$row['start_at'];
        $endRaw = isset($row['end_at']) && $row['end_at'] !== null ? (string)$row['end_at'] : null;

        $startIso = $allDay ? substr($startRaw, 0, 10) : str_replace(' ', 'T', $startRaw);
        $endIso = $endRaw !== null ? ($allDay ? substr($endRaw, 0, 10) : str_replace(' ', 'T', $endRaw)) : null;

        // Visual treatment for overdue vs completed
        $bgColor = match ($status) {
            'completed' => '#1E3A2F',
            'overdue' => '#EF4444',
            default => $catMeta['color'],
        };
        $txtColor = match ($status) {
            'completed' => '#A7F3D0',
            'overdue' => '#FFFFFF',
            default => $catMeta['text'],
        };

        $baseId = (int)$row['id'];
        $fcId = $occurrenceDate !== null ? ($baseId . '@' . $occurrenceDate) : (string)$baseId;

        return [
            'id' => $fcId,
            'title' => (string)$row['title'],
            'start' => $startIso,
            'end' => $endIso,
            'allDay' => $allDay,
            'backgroundColor' => $bgColor,
            'borderColor' => $bgColor,
            'textColor' => $txtColor,
            'editable' => $status !== 'completed',
            'extendedProps' => [
                'db_id' => $baseId,
                'source' => 'events',
                'occurrence_date' => $occurrenceDate,
                'is_recurring' => ((string)($row['recurrence_type'] ?? 'none')) !== 'none' || !empty($row['recurrence_parent_id']),
                'recurrence_type' => (string)($row['recurrence_type'] ?? 'none'),
                'recurrence_rule' => $row['recurrence_rule'] ?? null,
                'recurrence_until' => $row['recurrence_until'] ?? null,
                'recurrence_parent_id' => $row['recurrence_parent_id'] !== null ? (int)$row['recurrence_parent_id'] : null,
                'farm_id' => (int)$row['farm_id'],
                'farm_name' => (string)($row['farm_name'] ?? ''),
                'crop_id' => $row['crop_id'] !== null ? (int)$row['crop_id'] : null,
                'crop_name' => (string)($row['crop_name'] ?? ''),
                'category' => $catKey,
                'category_label' => $catMeta['label'],
                'description' => (string)($row['description'] ?? ''),
                'priority' => (string)($row['priority'] ?? 'medium'),
                'reminder_offset_minutes' => $row['reminder_offset_minutes'] !== null ? (int)$row['reminder_offset_minutes'] : null,
                'status' => $status,
                'notes' => (string)($row['notes'] ?? ''),
                'completed_at' => $row['completed_at'] ?? null,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $d
     * @return array{ok:bool,http_status:int,event?:array<string,mixed>,error?:string,code?:string}
     */
    private function detachSingleOccurrence(int $userId, int $parentId, string $occurrenceDate, array $d): array
    {
        try {
            $completedAt = $d['status'] === 'completed' ? date('Y-m-d H:i:s') : null;
            $stmt = $this->conn->prepare(
                'INSERT INTO farm_calendar_events
                    (user_id, farm_id, crop_id, title, description, category,
                     start_at, end_at, all_day, recurrence_type, recurrence_parent_id,
                     recurrence_exception_date, is_cancelled_occurrence,
                     priority, reminder_offset_minutes, status, notes, completed_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, "none", ?, ?, 0, ?, ?, ?, ?, ?)'
            );
            if (!$stmt) {
                return ['ok' => false, 'http_status' => 500, 'code' => 'db_error', 'error' => 'Detach failed.'];
            }
            $stmt->bind_param(
                'iiisssssiississs',
                $userId,
                $d['farm_id'],
                $d['crop_id'],
                $d['title'],
                $d['description'],
                $d['category'],
                $d['start_at'],
                $d['end_at'],
                $d['all_day'],
                $parentId,
                $occurrenceDate,
                $d['priority'],
                $d['reminder_offset_minutes'],
                $d['status'],
                $d['notes'],
                $completedAt
            );
            $stmt->execute();
            $newId = (int)$stmt->insert_id;
            $stmt->close();

            $created = $this->getOwnedEventById($newId, $userId);
            return [
                'ok' => true,
                'http_status' => 200,
                'event' => $created !== null ? $this->formatFullCalendarEvent($created, null) : ['id' => (string)$newId],
            ];
        } catch (Throwable $e) {
            error_log('CalendarEventRepository::detachSingleOccurrence failed: ' . $e->getMessage());
            return ['ok' => false, 'http_status' => 500, 'code' => 'db_error', 'error' => 'Could not detach occurrence.'];
        }
    }

    /**
     * Validate and normalize user event input, enforcing strict farm & crop ownership.
     *
     * @param array<string, mixed> $input
     * @return array{ok:bool,http_status:int,data?:array<string,mixed>,error?:string,code?:string}
     */
    public function validatePayload(int $userId, array $input): array
    {
        $farmId = isset($input['farm_id']) ? (int)$input['farm_id'] : 0;
        if ($farmId < 1 || $this->verifyOwnedFarm($farmId, $userId) === null) {
            return [
                'ok' => false,
                'http_status' => 403,
                'code' => 'forbidden_farm',
                'error' => 'Selected farm was not found or does not belong to your account.',
            ];
        }

        $cropId = isset($input['crop_id']) && $input['crop_id'] !== '' && (int)$input['crop_id'] > 0
            ? (int)$input['crop_id']
            : null;
        if ($cropId !== null && !$this->verifyFarmCrop($cropId, $farmId)) {
            return [
                'ok' => false,
                'http_status' => 422,
                'code' => 'invalid_crop',
                'error' => 'Selected crop does not belong to the chosen farm.',
            ];
        }

        $category = strtolower(trim((string)($input['category'] ?? 'personal_reminder')));
        if (!isset(self::CATEGORIES[$category])) {
            return [
                'ok' => false,
                'http_status' => 422,
                'code' => 'invalid_category',
                'error' => 'Invalid task category.',
            ];
        }

        // Quick-entry fallback (2026-12-13 store/farm UX): a blank title is
        // valid — generate "{Category} - {Crop or Farm Name}" (e.g. "Spraying -
        // Tomatoes") so the 3-second farm task flow never blocks on typing.
        $title = mb_substr(trim((string)($input['title'] ?? '')), 0, 180);
        if ($title === '') {
            $contextName = '';
            if ($cropId !== null) {
                $cn = $this->conn->prepare('SELECT crop_name FROM farm_crops WHERE id = ? AND farm_id = ? LIMIT 1');
                $cn->bind_param('ii', $cropId, $farmId);
                $cn->execute();
                $cr = $cn->get_result()->fetch_assoc();
                $cn->close();
                $contextName = (string)($cr['crop_name'] ?? '');
            }
            if ($contextName === '') {
                $fn = $this->conn->prepare('SELECT farm_name FROM farms WHERE id = ? AND user_id = ? LIMIT 1');
                $fn->bind_param('ii', $farmId, $userId);
                $fn->execute();
                $fr = $fn->get_result()->fetch_assoc();
                $fn->close();
                $contextName = (string)($fr['farm_name'] ?? '');
            }
            if ($contextName === '') {
                $contextName = 'Farm task';
            }
            $catLabel = (string)(self::CATEGORIES[$category]['label'] ?? 'Task');
            $title = mb_substr($catLabel . ' - ' . $contextName, 0, 180);
        }

        $startDt = self::parseDateTime((string)($input['start_at'] ?? $input['start'] ?? ''));
        if ($startDt === null) {
            return [
                'ok' => false,
                'http_status' => 422,
                'code' => 'invalid_start',
                'error' => 'Valid start date/time is required.',
            ];
        }

        $endRaw = trim((string)($input['end_at'] ?? $input['end'] ?? ''));
        $endDt = $endRaw !== '' ? self::parseDateTime($endRaw) : null;
        if ($endDt !== null && $endDt < $startDt) {
            $endDt = null;
        }

        $allDay = isset($input['all_day']) ? ((bool)$input['all_day'] && (string)$input['all_day'] !== '0' ? 1 : 0) : 1;

        $recurrenceType = strtolower(trim((string)($input['recurrence_type'] ?? 'none')));
        if (!in_array($recurrenceType, self::RECURRENCES, true)) {
            $recurrenceType = 'none';
        }
        $recurrenceRule = $recurrenceType === 'custom'
            ? mb_substr(trim((string)($input['recurrence_rule'] ?? 'FREQ=WEEKLY;INTERVAL=1')), 0, 255)
            : null;

        $recUntilRaw = trim((string)($input['recurrence_until'] ?? ''));
        $recUntil = preg_match('/^\d{4}-\d{2}-\d{2}$/', $recUntilRaw) ? $recUntilRaw : null;

        $priority = strtolower(trim((string)($input['priority'] ?? 'medium')));
        if (!in_array($priority, self::PRIORITIES, true)) {
            $priority = 'medium';
        }

        $offsetRaw = $input['reminder_offset_minutes'] ?? null;
        $reminderOffset = null;
        if ($offsetRaw !== null && $offsetRaw !== '' && $offsetRaw !== 'none' && is_numeric($offsetRaw)) {
            $val = (int)$offsetRaw;
            if ($val >= 0 && $val <= 10080) {
                $reminderOffset = $val;
            }
        }

        $status = strtolower(trim((string)($input['status'] ?? 'planned')));
        if (!in_array($status, self::STATUSES, true)) {
            $status = 'planned';
        }

        $description = trim((string)($input['description'] ?? ''));
        $notes = trim((string)($input['notes'] ?? ''));

        return [
            'ok' => true,
            'http_status' => 200,
            'data' => [
                'farm_id' => $farmId,
                'crop_id' => $cropId,
                'title' => $title,
                'description' => $description !== '' ? mb_substr($description, 0, 1000) : null,
                'category' => $category,
                'start_at' => $startDt->format('Y-m-d H:i:s'),
                'end_at' => $endDt?->format('Y-m-d H:i:s'),
                'all_day' => $allDay,
                'recurrence_type' => $recurrenceType,
                'recurrence_rule' => $recurrenceRule,
                'recurrence_until' => $recUntil,
                'priority' => $priority,
                'reminder_offset_minutes' => $reminderOffset,
                'status' => $status,
                'notes' => $notes !== '' ? mb_substr($notes, 0, 1500) : null,
            ],
        ];
    }

    /**
     * Upsert or cancel reminder rows in `farm_event_reminders` whenever an event is created, rescheduled, or completed.
     */
    private function syncEventReminder(
        int $eventId,
        int $userId,
        int $farmId,
        string $startAt,
        ?int $offsetMinutes,
        string $status
    ): void {
        if ($eventId < 1) {
            return;
        }
        try {
            if ($offsetMinutes === null || in_array($status, ['completed', 'skipped'], true)) {
                $cancel = $this->conn->prepare(
                    'UPDATE farm_event_reminders SET status = "cancelled" WHERE event_id = ? AND status = "pending"'
                );
                if ($cancel) {
                    $cancel->bind_param('i', $eventId);
                    $cancel->execute();
                    $cancel->close();
                }
                return;
            }

            $startDt = self::parseDateTime($startAt);
            if ($startDt === null) {
                return;
            }
            $remindDt = $startDt->sub(new DateInterval('PT' . max(0, $offsetMinutes) . 'M'));
            $remindStr = $remindDt->format('Y-m-d H:i:s');
            $dedupe = sprintf('rem:ev:%d:in_app:%d', $eventId, $offsetMinutes);

            $stmt = $this->conn->prepare(
                'INSERT INTO farm_event_reminders
                    (event_id, user_id, farm_id, remind_at, offset_minutes, channel, status, dedupe_key)
                 VALUES (?, ?, ?, ?, ?, "in_app", "pending", ?)
                 ON DUPLICATE KEY UPDATE
                    remind_at = VALUES(remind_at),
                    offset_minutes = VALUES(offset_minutes),
                    status = IF(status = "sent", "sent", "pending")'
            );
            if ($stmt) {
                $stmt->bind_param('iiisis', $eventId, $userId, $farmId, $remindStr, $offsetMinutes, $dedupe);
                $stmt->execute();
                $stmt->close();
            }
        } catch (Throwable $e) {
            // Safe when table not yet migrated
        }
    }

    private function syncOverdueStatuses(int $userId): void
    {
        try {
            $now = date('Y-m-d H:i:s');
            $stmt = $this->conn->prepare(
                'UPDATE farm_calendar_events
                 SET status = "overdue"
                 WHERE user_id = ?
                   AND recurrence_type = "none"
                   AND status = "planned"
                   AND start_at < ?'
            );
            if ($stmt) {
                $stmt->bind_param('is', $userId, $now);
                $stmt->execute();
                $stmt->close();
            }
        } catch (Throwable $e) {
            // Ignore pre-migration
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchRawEventRows(
        int $userId,
        DateTimeImmutable $startDt,
        DateTimeImmutable $endDt,
        ?int $farmFilter,
        ?int $cropFilter,
        ?string $catFilter
    ): array {
        try {
            $sql = 'SELECT e.*, f.farm_name, fc.crop_name
                    FROM farm_calendar_events e
                    INNER JOIN farms f ON f.id = e.farm_id AND f.user_id = e.user_id
                    LEFT JOIN farm_crops fc ON fc.id = e.crop_id
                    WHERE e.user_id = ?
                      AND (
                        (e.recurrence_type = "none" AND e.start_at BETWEEN ? AND ?)
                        OR (e.recurrence_type <> "none" AND e.start_at <= ? AND (e.recurrence_until IS NULL OR e.recurrence_until >= ?))
                        OR (e.recurrence_parent_id IS NOT NULL AND e.recurrence_exception_date BETWEEN ? AND ?)
                      )';
            $types = 'issssss';
            $params = [
                $userId,
                $startDt->modify('-1 day')->format('Y-m-d 00:00:00'),
                $endDt->modify('+1 day')->format('Y-m-d 23:59:59'),
                $endDt->format('Y-m-d 23:59:59'),
                $startDt->format('Y-m-d'),
                $startDt->format('Y-m-d'),
                $endDt->format('Y-m-d'),
            ];

            if ($farmFilter !== null) {
                $sql .= ' AND e.farm_id = ?';
                $types .= 'i';
                $params[] = $farmFilter;
            }
            if ($cropFilter !== null) {
                $sql .= ' AND e.crop_id = ?';
                $types .= 'i';
                $params[] = $cropFilter;
            }
            if ($catFilter !== null) {
                $sql .= ' AND e.category = ?';
                $types .= 's';
                $params[] = $catFilter;
            }

            $sql .= ' ORDER BY e.start_at ASC LIMIT 600';
            $stmt = $this->conn->prepare($sql);
            if (!$stmt) {
                return [];
            }
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
            return $rows;
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Read existing `farm_calendar_activities` so legacy/blueprint crop schedules appear inside FullCalendar.
     *
     * @return list<array<string, mixed>>
     */
    private function fetchLegacyActivities(
        int $userId,
        DateTimeImmutable $startDt,
        DateTimeImmutable $endDt,
        ?int $farmFilter,
        ?int $cropFilter,
        ?string $catFilter
    ): array {
        try {
            $sql = 'SELECT a.id, a.farm_id, a.crop_id, a.activity_category, a.title, a.description,
                           a.scheduled_date, a.status, a.priority, a.completion_notes, a.completed_at,
                           f.farm_name, fc.crop_name
                    FROM farm_calendar_activities a
                    INNER JOIN farms f ON f.id = a.farm_id AND f.user_id = a.user_id
                    LEFT JOIN farm_crops fc ON fc.id = a.crop_id
                    WHERE a.user_id = ?
                      AND a.status <> "cancelled"
                      AND a.scheduled_date BETWEEN ? AND ?';
            $types = 'iss';
            $params = [$userId, $startDt->format('Y-m-d'), $endDt->format('Y-m-d')];

            if ($farmFilter !== null) {
                $sql .= ' AND a.farm_id = ?';
                $types .= 'i';
                $params[] = $farmFilter;
            }
            if ($cropFilter !== null) {
                $sql .= ' AND a.crop_id = ?';
                $types .= 'i';
                $params[] = $cropFilter;
            }

            $sql .= ' ORDER BY a.scheduled_date ASC LIMIT 300';
            $stmt = $this->conn->prepare($sql);
            if (!$stmt) {
                return [];
            }
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();

            $out = [];
            $today = date('Y-m-d');
            foreach ($rows as $r) {
                $mappedCat = self::mapLegacyCategory((string)$r['activity_category']);
                if ($catFilter !== null && $mappedCat !== $catFilter) {
                    continue;
                }
                $catMeta = self::CATEGORIES[$mappedCat];
                $rawStatus = (string)$r['status'];
                $mappedStatus = match (true) {
                    $rawStatus === 'completed' => 'completed',
                    $rawStatus === 'skipped' => 'skipped',
                    $rawStatus === 'overdue' || (!in_array($rawStatus, ['completed', 'skipped'], true) && (string)$r['scheduled_date'] < $today) => 'overdue',
                    default => 'planned',
                };
                $bgColor = match ($mappedStatus) {
                    'completed' => '#1E3A2F',
                    'overdue' => '#EF4444',
                    default => $catMeta['color'],
                };
                $txtColor = match ($mappedStatus) {
                    'completed' => '#A7F3D0',
                    'overdue' => '#FFFFFF',
                    default => $catMeta['text'],
                };
                $legId = (int)$r['id'];
                $out[] = [
                    'id' => 'legacy-' . $legId,
                    'title' => (string)$r['title'],
                    'start' => (string)$r['scheduled_date'],
                    'end' => null,
                    'allDay' => true,
                    'backgroundColor' => $bgColor,
                    'borderColor' => $bgColor,
                    'textColor' => $txtColor,
                    'editable' => $mappedStatus !== 'completed',
                    'extendedProps' => [
                        'db_id' => $legId,
                        'source' => 'legacy',
                        'occurrence_date' => null,
                        'is_recurring' => false,
                        'recurrence_type' => 'none',
                        'recurrence_rule' => null,
                        'recurrence_until' => null,
                        'recurrence_parent_id' => null,
                        'farm_id' => (int)$r['farm_id'],
                        'farm_name' => (string)($r['farm_name'] ?? ''),
                        'crop_id' => $r['crop_id'] !== null ? (int)$r['crop_id'] : null,
                        'crop_name' => (string)($r['crop_name'] ?? ''),
                        'category' => $mappedCat,
                        'category_label' => $catMeta['label'],
                        'description' => (string)($r['description'] ?? ''),
                        'priority' => $r['priority'] === 'high' ? 'high' : ($r['priority'] === 'low' ? 'low' : 'medium'),
                        'reminder_offset_minutes' => null,
                        'status' => $mappedStatus,
                        'notes' => (string)($r['completion_notes'] ?? ''),
                        'completed_at' => $r['completed_at'] ?? null,
                    ],
                ];
            }
            return $out;
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getOwnedEventById(int $eventId, int $userId): ?array
    {
        try {
            $stmt = $this->conn->prepare(
                'SELECT e.*, f.farm_name, fc.crop_name
                 FROM farm_calendar_events e
                 INNER JOIN farms f ON f.id = e.farm_id AND f.user_id = e.user_id
                 LEFT JOIN farm_crops fc ON fc.id = e.crop_id
                 WHERE e.id = ? AND e.user_id = ?
                 LIMIT 1'
            );
            if (!$stmt) {
                return null;
            }
            $stmt->bind_param('ii', $eventId, $userId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            return is_array($row) ? $row : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findByMutationId(int $userId, string $mutationId): ?array
    {
        try {
            $stmt = $this->conn->prepare(
                'SELECT e.*, f.farm_name, fc.crop_name
                 FROM farm_calendar_events e
                 INNER JOIN farms f ON f.id = e.farm_id AND f.user_id = e.user_id
                 LEFT JOIN farm_crops fc ON fc.id = e.crop_id
                 WHERE e.user_id = ? AND e.client_mutation_id = ?
                 LIMIT 1'
            );
            if (!$stmt) {
                return null;
            }
            $stmt->bind_param('is', $userId, $mutationId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            return is_array($row) ? $row : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array{ok:bool,http_status:int,event?:array<string,mixed>,error?:string}
     */
    private function rescheduleLegacyActivity(int $userId, int $activityId, array $input): array
    {
        $newStart = self::parseDateTime((string)($input['start_at'] ?? $input['start'] ?? ''));
        if ($activityId < 1 || $newStart === null) {
            return ['ok' => false, 'http_status' => 422, 'error' => 'Valid date required.'];
        }
        try {
            $newDate = $newStart->format('Y-m-d');
            $title = isset($input['title']) ? mb_substr(trim((string)$input['title']), 0, 180) : null;
            if ($title !== null && $title !== '') {
                $stmt = $this->conn->prepare(
                    'UPDATE farm_calendar_activities
                     SET scheduled_date = ?, title = ?, status = IF(status = "completed", "completed", "rescheduled")
                     WHERE id = ? AND user_id = ?'
                );
                $stmt->bind_param('ssii', $newDate, $title, $activityId, $userId);
            } else {
                $stmt = $this->conn->prepare(
                    'UPDATE farm_calendar_activities
                     SET scheduled_date = ?, status = IF(status = "completed", "completed", "rescheduled")
                     WHERE id = ? AND user_id = ?'
                );
                $stmt->bind_param('sii', $newDate, $activityId, $userId);
            }
            $stmt->execute();
            $affected = $stmt->affected_rows;
            $stmt->close();
            if ($affected < 0) {
                return ['ok' => false, 'http_status' => 403, 'error' => 'Activity not accessible.'];
            }
            return ['ok' => true, 'http_status' => 200, 'event' => ['id' => 'legacy-' . $activityId, 'start' => $newDate]];
        } catch (Throwable $e) {
            return ['ok' => false, 'http_status' => 500, 'error' => 'Reschedule failed.'];
        }
    }

    /**
     * @return array{ok:bool,http_status:int,event?:array<string,mixed>,error?:string}
     */
    private function completeLegacyActivity(int $userId, int $activityId, bool $done, ?string $notes): array
    {
        if ($activityId < 1) {
            return ['ok' => false, 'http_status' => 400, 'error' => 'Invalid activity ID.'];
        }
        try {
            $status = $done ? 'completed' : 'scheduled';
            $compAt = $done ? date('Y-m-d H:i:s') : null;
            $stmt = $this->conn->prepare(
                'UPDATE farm_calendar_activities
                 SET status = ?, completed_at = ?, completion_notes = COALESCE(?, completion_notes)
                 WHERE id = ? AND user_id = ?'
            );
            $stmt->bind_param('sssii', $status, $compAt, $notes, $activityId, $userId);
            $stmt->execute();
            $stmt->close();
            return ['ok' => true, 'http_status' => 200, 'event' => ['id' => 'legacy-' . $activityId, 'status' => $status]];
        } catch (Throwable $e) {
            return ['ok' => false, 'http_status' => 500, 'error' => 'Could not update activity.'];
        }
    }

    /**
     * @return array{ok:bool,http_status:int,deleted_id?:string,error?:string}
     */
    private function cancelLegacyActivity(int $userId, int $activityId): array
    {
        if ($activityId < 1) {
            return ['ok' => false, 'http_status' => 400, 'error' => 'Invalid activity ID.'];
        }
        try {
            $stmt = $this->conn->prepare(
                'UPDATE farm_calendar_activities SET status = "cancelled" WHERE id = ? AND user_id = ?'
            );
            $stmt->bind_param('ii', $activityId, $userId);
            $stmt->execute();
            $stmt->close();
            return ['ok' => true, 'http_status' => 200, 'deleted_id' => 'legacy-' . $activityId];
        } catch (Throwable $e) {
            return ['ok' => false, 'http_status' => 500, 'error' => 'Could not cancel activity.'];
        }
    }

    private static function sanitizeMutationId(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $clean = trim($raw);
        if ($clean === '' || !preg_match('/^[A-Za-z0-9_-]{8,64}$/', $clean)) {
            return null;
        }
        return $clean;
    }

    public static function parseDateTime(string $value): ?DateTimeImmutable
    {
        $v = trim($value);
        if ($v === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            $v .= ' 08:00:00';
        }
        try {
            return new DateTimeImmutable($v);
        } catch (Throwable $e) {
            return null;
        }
    }
}
