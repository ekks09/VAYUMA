<?php
/**
 * VAYUMA — Deterministic agronomic scheduling engine (Step 4).
 *
 * All schedule mathematics are pure, deterministic functions of verified
 * scheduling rules and farm records. AI NEVER calculates or alters schedules.
 * Rules live in agro_scheduling_rules (admin-maintained structured data).
 *
 * Idempotency: generation writes carry a batch key and a (farm, rule, date)
 * existence check, so running generation twice never duplicates activities.
 */
require_once __DIR__ . '/farm_notifications.php';

const VAYUMA_ACTIVITY_STATUSES = ['scheduled', 'due_soon', 'due_today', 'overdue', 'completed', 'skipped', 'rescheduled', 'cancelled'];
const VAYUMA_PENDING_ACTIVITY_STATUSES = ['scheduled', 'due_soon', 'due_today', 'overdue', 'rescheduled'];
const VAYUMA_DUE_SOON_DAYS = 3;
const VAYUMA_PAST_GRACE_DAYS = 30; // pending instances older than this are not created

function vayuma_calendar_status_label(string $status): string
{
    $labels = [
        'scheduled' => 'Scheduled', 'due_soon' => 'Due soon', 'due_today' => 'Due today',
        'overdue' => 'Overdue', 'completed' => 'Completed', 'skipped' => 'Skipped',
        'rescheduled' => 'Rescheduled', 'cancelled' => 'Cancelled',
    ];
    return $labels[$status] ?? ucfirst($status);
}

function vayuma_activity_category_label(string $category): string
{
    $labels = [
        'land_preparation' => 'Land preparation', 'planting' => 'Planting', 'establishment' => 'Establishment',
        'weed_management' => 'Weed management', 'fertilisation' => 'Fertilisation', 'irrigation' => 'Irrigation',
        'pest_disease' => 'Pests & disease', 'pruning_maintenance' => 'Maintenance', 'harvest' => 'Harvest',
        'post_harvest' => 'Post-harvest', 'general' => 'General',
    ];
    return $labels[$category] ?? ucfirst(str_replace('_', ' ', $category));
}

/* ------------------------------------------------------------------ pure date helpers */

function vayuma_date_add(string $date, int $days): string
{
    $t = strtotime($date);
    if ($t === false) throw new InvalidArgumentException('Invalid date: ' . $date);
    return date('Y-m-d', $t + $days * 86400);
}

function vayuma_days_between(string $fromDate, string $toDate): int
{
    return (int)floor((strtotime($toDate) - strtotime($fromDate)) / 86400);
}

/** Status derived centrally (never arbitrary frontend text). */
function vayuma_activity_effective_status(string $status, string $scheduledDate, string $today, int $dueSoonDays = VAYUMA_DUE_SOON_DAYS): string
{
    if (!in_array($status, VAYUMA_ACTIVITY_STATUSES, true)) return 'scheduled';
    if (in_array($status, ['completed', 'skipped', 'cancelled'], true)) return $status;
    $diff = vayuma_days_between($today, $scheduledDate);
    if ($diff < 0) return 'overdue';
    if ($diff === 0) return 'due_today';
    if ($diff <= $dueSoonDays) return 'due_soon';
    return 'scheduled';
}

/** Compute the concrete instances a rule produces for an anchor date. Pure.
 * Returns a list of ['scheduled_date','window_start','window_end','instance_no']. */
function vayuma_rule_instances(array $rule, string $anchor, string $today): array
{
    $trigger = (string)$rule['trigger_type'];
    $before = max(0, (int)$rule['window_before_days']);
    $after = max(0, (int)$rule['window_after_days']);
    $instances = [];
    $push = static function (string $date, int $no) use (&$instances, $before, $after, $today): void {
        $graceEarliest = vayuma_date_add($today, -VAYUMA_PAST_GRACE_DAYS);
        if ($date < $graceEarliest) return; // do not create ancient backlog rows
        $instances[] = [
            'scheduled_date' => $date,
            'window_start' => vayuma_date_add($date, -$before),
            'window_end' => vayuma_date_add($date, $after),
            'instance_no' => $no,
        ];
    };
    if ($trigger === 'anchor_offset') {
        $offset = (int)($rule['offset_days'] ?? 0);
        $push(vayuma_date_add($anchor, $offset), 1);
    } elseif ($trigger === 'recurring_interval') {
        $first = (int)($rule['first_offset_days'] ?? 0);
        $interval = max(1, (int)($rule['interval_days'] ?? 1));
        $horizon = max($first + $interval, (int)($rule['horizon_days'] ?? 365));
        $cap = min(max(1, (int)($rule['max_instances'] ?? 12)), 60);
        $no = 0;
        for ($day = $first; $day <= $horizon && $no < $cap; $day += $interval) {
            $no++;
            $push(vayuma_date_add($anchor, $day), $no);
        }
    } elseif ($trigger === 'seasonal_date') {
        $month = (int)($rule['season_month'] ?? 0);
        $dayOfMonth = (int)($rule['season_day'] ?? 1);
        if ($month >= 1 && $month <= 12 && $dayOfMonth >= 1 && $dayOfMonth <= 31) {
            $year = (int)date('Y', strtotime($today));
            $candidate = sprintf('%04d-%02d-%02d', $year, $month, min($dayOfMonth, (int)date('t', mktime(0, 0, 0, $month, 1, $year))));
            if ($candidate < $today) {
                $year++;
                $candidate = sprintf('%04d-%02d-%02d', $year, $month, min($dayOfMonth, (int)date('t', mktime(0, 0, 0, $month, 1, $year))));
            }
            $push($candidate, 1);
        }
    }
    return $instances;
}

/** Apply a rule's title/description templates to one instance. Pure. */
function vayuma_rule_render(array $rule, array $instance): array
{
    $title = str_replace('#n', (string)$instance['instance_no'], (string)$rule['title_template']);
    $description = $rule['description_template'] !== null
        ? str_replace('#n', (string)$instance['instance_no'], (string)$rule['description_template'])
        : null;
    return ['title' => mb_substr($title, 0, 180), 'description' => $description !== null ? mb_substr($description, 0, 500) : null];
}

/* ------------------------------------------------------------------ DB engine */

/** Rules that apply to a crop row (crop-specific rules take precedence over
 * category-wide rules, which are skipped when any crop-specific rule exists). */
function vayuma_rules_for_crop($conn, array $crop): array
{
    $cropName = (string)$crop['crop_name'];
    $category = (string)$crop['crop_category'];
    $production = $crop['production_type'] === 'perennial' ? 'perennial' : 'annual';
    $specific = $conn->prepare('SELECT * FROM agro_scheduling_rules WHERE is_active=1 AND crop_name=? AND (lifecycle_kind=? OR lifecycle_kind="any")');
    if (!$specific) return [];
    $specific->bind_param('ss', $cropName, $production);
    $specific->execute();
    $rows = $specific->get_result()->fetch_all(MYSQLI_ASSOC);
    $specific->close();
    if ($rows) return $rows;
    if ($category !== 'crop') return []; // livestock enterprises get no generic crop walks
    $generic = $conn->prepare('SELECT * FROM agro_scheduling_rules WHERE is_active=1 AND crop_name IS NULL AND crop_category="crop" AND (lifecycle_kind=? OR lifecycle_kind="any")');
    if (!$generic) return [];
    $generic->bind_param('s', $production);
    $generic->execute();
    $rows = $generic->get_result()->fetch_all(MYSQLI_ASSOC);
    $generic->close();
    return $rows;
}

/**
 * Generate (idempotently) calendar activities for one enterprise.
 * Returns ['ok'=>bool,'created'=>int,'gaps'=>string[],'batch'=>?string,'message'=>string].
 */
/**
 * Phase 7 Milestone 7.4: deterministic blueprint builder — computes the rule
 * based activity plan for one enterprise WITHOUT writing anything. The farmer
 * reviews (and may trim or adjust) the blueprint before any calendar write.
 */
function vayuma_schedule_blueprint($conn, int $farmId, int $userId, int $cropId): array
{
    $gaps = [];
    $cropStmt = $conn->prepare('SELECT * FROM farm_crops WHERE id=? AND farm_id=? LIMIT 1');
    if (!$cropStmt) return ['ok' => false, 'created' => 0, 'gaps' => ['Database unavailable.'], 'batch' => null, 'message' => 'Database unavailable.'];
    $cropStmt->bind_param('ii', $cropId, $farmId);
    $cropStmt->execute();
    $crop = $cropStmt->get_result()->fetch_assoc();
    $cropStmt->close();
    if (!$crop) return ['ok' => false, 'created' => 0, 'gaps' => [], 'batch' => null, 'message' => 'That enterprise was not found on this farm.'];

    $rules = vayuma_rules_for_crop($conn, $crop);
    if (!$rules) {
        $gaps[] = 'No verified scheduling rules are available yet for ' . $crop['crop_name'] . '. Activities can still be added manually.';
    }
    $isPerennial = $crop['production_type'] === 'perennial';
    $anchor = $isPerennial ? $crop['establishment_date'] : $crop['planting_date'];
    if ($anchor === null || $anchor === '') {
        $gaps[] = $isPerennial
            ? 'Save an establishment date for this ' . $crop['crop_name'] . ' enterprise to calculate its maintenance and harvest schedule.'
            : 'Save a planting date for this ' . $crop['crop_name'] . ' enterprise to calculate its activity schedule.';
    }
    if ($anchor) $anchor = date('Y-m-d', strtotime((string)$anchor));
    $today = date('Y-m-d');

    $rowsToInsert = [];
    if ($anchor !== null && $rules) {
        // Existing pending/historical rows guard against duplicates.
        $existing = $conn->prepare('SELECT source_rule_id, scheduled_date FROM farm_calendar_activities WHERE farm_id=? AND source_rule_id IS NOT NULL AND status IN ("scheduled","due_soon","due_today","overdue","rescheduled","completed")');
        $known = [];
        if ($existing) {
            $existing->bind_param('i', $farmId);
            $existing->execute();
            foreach ($existing->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
                $known[$row['source_rule_id'] . '|' . $row['scheduled_date']] = true;
            }
            $existing->close();
        }
        foreach ($rules as $rule) {
            if ($anchor === null) break;
            foreach (vayuma_rule_instances($rule, $anchor, $today) as $instance) {
                $key = $rule['id'] . '|' . $instance['scheduled_date'];
                if (isset($known[$key])) continue; // idempotent: never duplicate
                $known[$key] = true;
                $rendered = vayuma_rule_render($rule, $instance);
                $rowsToInsert[] = [
                    'farm_id' => $farmId, 'user_id' => $userId, 'crop_id' => $cropId,
                    'category' => $rule['activity_category'], 'title' => $rendered['title'],
                    'description' => $rendered['description'], 'date' => $instance['scheduled_date'],
                    'earliest' => $instance['window_start'], 'latest' => $instance['window_end'],
                    'priority' => $rule['priority'], 'rule_id' => (int)$rule['id'],
                    'rule_version' => (int)$rule['rule_version'], 'knowledge_id' => $rule['knowledge_record_id'] !== null ? (int)$rule['knowledge_record_id'] : null,
                    'weather' => (int)$rule['requires_weather_check'] === 1 ? 'checked_at_generation' : null,
                ];
            }
        }
    }

    return [
        'ok' => true,
        'crop_name' => (string)$crop['crop_name'],
        'anchor' => $anchor,
        'rules_count' => $anchor !== null ? count($rules) : 0,
        'rows' => $rowsToInsert,
        'gaps' => $gaps,
        'message' => '',
    ];
}

/**
 * Phase 7 Milestone 7.4: writes a REVIEWED blueprint (only the rows the farmer
 * confirmed, with their possibly adjusted dates) to the calendar. Re-runs the
 * duplicate guard so a stale draft can never create a second copy of an
 * activity that already exists; skipped rows are reported honestly.
 */
function vayuma_schedule_commit_blueprint($conn, int $farmId, int $userId, int $cropId, array $rows, string $reason, ?int $actorId = null, string $cropName = '', array $gaps = [], ?string $anchor = null, int $rulesCount = 0): array
{
    $batch = 'b' . date('ymdHis') . '-' . bin2hex(random_bytes(4));
    $created = 0;
    $skipped = 0;
    // Duplicate guard (same rule + date never twice), re-checked at commit time.
    $known = [];
    $existing = $conn->prepare('SELECT source_rule_id, scheduled_date FROM farm_calendar_activities WHERE farm_id=? AND source_rule_id IS NOT NULL AND status IN ("scheduled","due_soon","due_today","overdue","rescheduled","completed")');
    if ($existing) {
        $existing->bind_param('i', $farmId);
        $existing->execute();
        foreach ($existing->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $known[$row['source_rule_id'] . '|' . $row['scheduled_date']] = true;
        }
        $existing->close();
    }

    $ins = $conn->prepare('INSERT INTO farm_calendar_activities (farm_id, user_id, crop_id, activity_category, title, description, scheduled_date, earliest_date, latest_date, priority, source_rule_id, source_rule_version, source_knowledge_id, weather_dependency, generation_batch) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    if (!$ins) return ['ok' => false, 'created' => 0, 'skipped' => 0, 'gaps' => $gaps, 'batch' => null, 'message' => 'Database unavailable.'];
    $event = $conn->prepare('INSERT INTO farm_activity_events (activity_id, action, detail, actor_user_id) VALUES (?,?,?,?)');
    foreach ($rows as $r) {
        if (!is_array($r) || !isset($r['rule_id'], $r['date'])) continue;
        $date = date('Y-m-d', strtotime((string)$r['date']));
        if ($date === '' || isset($known[$r['rule_id'] . '|' . $date])) { $skipped++; continue; }
        $known[$r['rule_id'] . '|' . $date] = true;
        $ins->bind_param('iiissssssssiiss', $farmId, $userId, $cropId, $r['category'], $r['title'], $r['description'], $date, $r['earliest'], $r['latest'], $r['priority'], $r['rule_id'], $r['rule_version'], $r['knowledge_id'], $r['weather'], $batch);
        if ($ins->execute()) {
            $created++;
            if ($event) {
                $activityId = $ins->insert_id;
                $detail = 'From rule "' . $r['title'] . '" (' . $reason . ')';
                $action = 'created'; // bind_param binds by reference: never pass an expression
                $event->bind_param('issi', $activityId, $action, $detail, $actorId);
                $event->execute();
            }
        }
    }
    $ins->close();
    if ($event) $event->close();

    $gen = $conn->prepare('INSERT INTO farm_schedule_generations (farm_id, crop_id, batch_key, reason, anchor_date, rules_applied_count, activities_created, gaps, generated_by) VALUES (?,?,?,?,?,?,?,?,?)');
    if ($gen) {
        $gapText = $gaps ? implode("\n", $gaps) : null;
        $gen->bind_param('iissiiisi', $farmId, $cropId, $batch, $reason, $anchor, $rulesCount, $created, $gapText, $actorId);
        $gen->execute();
        $gen->close();
    }

    if ($created > 0) {
        vayuma_notification_push($conn, $userId, 'schedule_change', 'Schedule updated', 'Farm calendar refreshed for ' . $cropName . ': ' . $created . ' activit' . ($created === 1 ? 'y' : 'ies') . ' planned.', 'schedchange:' . $batch, $farmId, null, null);
    }
    $message = $created > 0
        ? $created . ' activit' . ($created === 1 ? 'y' : 'ies') . ' added to the farm calendar.' . ($skipped > 0 ? ' ' . $skipped . ' already on the calendar were skipped.' : '')
        : 'The calendar is already up to date for this enterprise.';
    return ['ok' => true, 'created' => $created, 'skipped' => $skipped, 'gaps' => $gaps, 'batch' => $batch, 'message' => $message];
}

/** Compatibility path: blueprint + immediate commit (used where the write is
 * part of an already-confirmed action, e.g. enterprise add). */
function vayuma_schedule_generate($conn, int $farmId, int $userId, int $cropId, string $reason, ?int $actorId = null): array
{
    $blueprint = vayuma_schedule_blueprint($conn, $farmId, $userId, $cropId);
    if (!$blueprint['ok']) {
        return ['ok' => false, 'created' => 0, 'skipped' => 0, 'gaps' => $blueprint['gaps'], 'batch' => null, 'message' => $blueprint['message']];
    }
    $result = vayuma_schedule_commit_blueprint($conn, $farmId, $userId, $cropId, $blueprint['rows'], $reason, $actorId, $blueprint['crop_name'], $blueprint['gaps'], $blueprint['anchor'], $blueprint['rules_count']);
    $result['gaps'] = array_values(array_unique(array_merge($blueprint['gaps'], $result['gaps'])));
    return $result;
}

/** Regenerate after an anchor (planting/establishment) date change: pending
 * rule-generated future rows are cancelled (history kept), then regenerated. */
function vayuma_schedule_recalculate($conn, int $farmId, int $userId, int $cropId, string $reason, ?int $actorId = null): array
{
    $today = date('Y-m-d');
    $pending = $conn->prepare('SELECT id, title FROM farm_calendar_activities WHERE farm_id=? AND crop_id=? AND source_rule_id IS NOT NULL AND scheduled_date >= ? AND status IN ("scheduled","due_soon","due_today","overdue","rescheduled")');
    $cancelledIds = [];
    if ($pending) {
        $pending->bind_param('iis', $farmId, $cropId, $today);
        $pending->execute();
        $result = $pending->get_result();
        $update = $conn->prepare('UPDATE farm_calendar_activities SET status="cancelled" WHERE id=?');
        $event = $conn->prepare('INSERT INTO farm_activity_events (activity_id, action, detail, actor_user_id) VALUES (?,"regenerated",?,?)');
        while ($row = $result->fetch_assoc()) {
            if ($update) {
                $update->bind_param('i', $row['id']);
                $update->execute();
            }
            if ($event) {
                $detail = 'Superseded: ' . mb_substr($reason, 0, 200);
                $event->bind_param('isi', $row['id'], $detail, $actorId);
                $event->execute();
            }
            $cancelledIds[] = (int)$row['id'];
        }
        if ($update) $update->close();
        if ($event) $event->close();
        $pending->close();
    }
    $result = vayuma_schedule_generate($conn, $farmId, $userId, $cropId, $reason, $actorId);
    $result['superseded'] = count($cancelledIds);
    return $result;
}

/** Load activities for the calendar with filters. All statuses re-derived
 * centrally so "due" states are never stored-arbitrary frontend text. */
function vayuma_calendar_activities($conn, int $userId, ?int $farmId, ?int $cropId, ?string $category, ?string $statusFilter, ?string $search, string $fromDate, string $toDate, int $limit = 400): ?array
{
    $sql = 'SELECT a.*, f.farm_name, c.crop_name FROM farm_calendar_activities a
            INNER JOIN farms f ON f.id = a.farm_id
            LEFT JOIN farm_crops c ON c.id = a.crop_id
            WHERE a.user_id = ? AND a.status != "cancelled"';
    $types = 'i';
    $params = [$userId];
    if ($farmId !== null) { $sql .= ' AND a.farm_id = ?'; $types .= 'i'; $params[] = $farmId; }
    if ($cropId !== null) { $sql .= ' AND a.crop_id = ?'; $types .= 'i'; $params[] = $cropId; }
    if ($category !== null && $category !== '') { $sql .= ' AND a.activity_category = ?'; $types .= 's'; $params[] = $category; }
    if ($search !== null && $search !== '') { $sql .= ' AND (a.title LIKE ? OR a.description LIKE ?)'; $types .= 'ss'; $like = '%' . $search . '%'; $params[] = $like; $params[] = $like; }
    $sql .= ' AND a.scheduled_date BETWEEN ? AND ?';
    $types .= 'ss'; $params[] = $fromDate; $params[] = $toDate;
    $sql .= ' ORDER BY a.scheduled_date ASC, FIELD(a.priority,"high","normal","low"), a.id ASC LIMIT ' . max(1, min($limit, 1000));
    $stmt = $conn->prepare($sql);
    if (!$stmt) return null;
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $today = date('Y-m-d');
    foreach ($rows as &$row) {
        $row['effective_status'] = vayuma_activity_effective_status($row['status'], $row['scheduled_date'], $today);
    }
    unset($row);
    if ($statusFilter !== null && $statusFilter !== '') {
        $rows = array_values(array_filter($rows, static fn($r) => $r['effective_status'] === $statusFilter || $r['status'] === $statusFilter));
    }
    return $rows;
}

/** Explain why an activity was recommended (rule + knowledge + generation). */
function vayuma_activity_explain($conn, array $activity): array
{
    $why = ['reason' => null, 'rule_title' => null, 'rule_source' => null, 'knowledge' => null];
    if ($activity['source_rule_id'] !== null) {
        $stmt = $conn->prepare('SELECT r.title AS rule_title, r.source_note, k.title AS knowledge_title, k.source_institution, k.source_url, k.verification_status FROM agro_scheduling_rules r LEFT JOIN agro_knowledge_records k ON k.id = r.knowledge_record_id WHERE r.id = ? LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('i', $activity['source_rule_id']);
            $stmt->execute();
            $rule = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($rule) {
                $why['rule_title'] = $rule['rule_title'];
                $why['rule_source'] = $rule['source_note'];
                if ($rule['knowledge_title']) {
                    $why['knowledge'] = [
                        'title' => $rule['knowledge_title'], 'institution' => $rule['source_institution'],
                        'url' => $rule['source_url'], 'status' => $rule['verification_status'],
                    ];
                }
            }
        }
        $gen = $conn->prepare('SELECT reason FROM farm_schedule_generations WHERE batch_key = ? LIMIT 1');
        if ($gen && $activity['generation_batch']) {
            $gen->bind_param('s', $activity['generation_batch']);
            $gen->execute();
            $row = $gen->get_result()->fetch_assoc();
            $why['reason'] = $row['reason'] ?? null;
            $gen->close();
        }
    } else {
        $why['reason'] = 'Added manually';
    }
    return $why;
}

/** Safe calendar status refresh for one farmer (inline, cheap, cron is the
 * authoritative processor — this only keeps views honest between ticks). */
function vayuma_calendar_sync_statuses($conn, int $userId): void
{
    $rows = $conn->prepare('SELECT id, status, scheduled_date FROM farm_calendar_activities WHERE user_id=? AND status IN ("scheduled","due_soon","due_today","overdue","rescheduled") AND scheduled_date BETWEEN ? AND ? LIMIT 500');
    if (!$rows) return;
    $today = date('Y-m-d');
    $from = vayuma_date_add($today, -60);
    $to = vayuma_date_add($today, 30);
    $rows->bind_param('iss', $userId, $from, $to);
    $rows->execute();
    // Buffer the rows and release the statement before preparing the writes:
    // MySQL rejects new statements while a result set is still pending.
    $pending = $rows->get_result()->fetch_all(MYSQLI_ASSOC);
    $rows->close();
    $changes = [];
    foreach ($pending as $row) {
        $new = vayuma_activity_effective_status($row['status'], $row['scheduled_date'], $today);
        if ($new !== $row['status']) $changes[] = [(int)$row['id'], $new];
    }
    if (!$changes) return;
    $update = $conn->prepare('UPDATE farm_calendar_activities SET status=? WHERE id=? AND status NOT IN ("completed","skipped","cancelled")');
    $event = $conn->prepare('INSERT INTO farm_activity_events (activity_id, action, detail, actor_user_id) VALUES (?,"status_changed",?,NULL)');
    foreach ($changes as [$activityId, $new]) {
        if ($update) { $update->bind_param('si', $new, $activityId); $update->execute(); }
        if ($event) { $detail = 'Status refreshed to ' . $new; $event->bind_param('is', $activityId, $detail); $event->execute(); }
    }
    if ($update) $update->close();
    if ($event) $event->close();
}
