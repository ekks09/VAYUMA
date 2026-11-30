<?php
/**
 * VAYUMA — Farm season objectives (Phase 7 UX tranche).
 * Farmer-owned, self-reported objectives. Every query is user-scoped;
 * progress is whatever the farmer entered — never estimated.
 */
require_once __DIR__ . '/../includes/escape.php';
require_once __DIR__ . '/../includes/language.php';

function vayuma_objectives_list(mysqli $conn, int $userId, int $limit = 6): array
{
    try {
        $stmt = $conn->prepare(
            "SELECT id, farm_id, title, target_note, due_date, progress, status
             FROM farm_objectives WHERE user_id = ?
             ORDER BY CASE status WHEN 'open' THEN 0 WHEN 'achieved' THEN 1 ELSE 2 END, due_date IS NULL, due_date, id DESC
             LIMIT " . (int)$limit
        );
        if (!$stmt) return [];
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    } catch (Throwable $e) {
        error_log('Objectives unavailable: ' . $e->getMessage());
        return [];
    }
}

function vayuma_objectives_create(mysqli $conn, int $userId, string $title, string $targetNote, ?string $dueDate, ?int $farmId): ?int
{
    $title = trim(mb_substr($title, 0, 160));
    if ($title === '') return null;
    try {
        $stmt = $conn->prepare('INSERT INTO farm_objectives (user_id, farm_id, title, target_note, due_date) VALUES (?,?,?,?,?)');
        if (!$stmt) return null;
        $target = trim(mb_substr($targetNote, 0, 300)) ?: null;
        $farm = ($farmId !== null && $farmId > 0) ? $farmId : null;
        $due = ($dueDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dueDate)) ? $dueDate : null;
        $stmt->bind_param('iisss', $userId, $farm, $title, $target, $due);
        $ok = $stmt->execute();
        $id = $ok ? (int)$stmt->insert_id : null;
        $stmt->close();
        return $id;
    } catch (Throwable $e) {
        error_log('Objective create unavailable: ' . $e->getMessage());
        return null;
    }
}

function vayuma_objectives_update(mysqli $conn, int $userId, int $objectiveId, string $action, int $progress = 0): bool
{
    try {
        if ($action === 'progress') {
            $progress = max(0, min(100, $progress));
            $status = $progress >= 100 ? 'achieved' : 'open';
            $stmt = $conn->prepare('UPDATE farm_objectives SET progress = ?, status = ? WHERE id = ? AND user_id = ? AND status = "open"');
            if (!$stmt) return false;
            $stmt->bind_param('isii', $progress, $status, $objectiveId, $userId);
        } elseif ($action === 'achieve') {
            $hundred = 100;
            $status = 'achieved';
            $stmt = $conn->prepare('UPDATE farm_objectives SET progress = ?, status = ? WHERE id = ? AND user_id = ?');
            if (!$stmt) return false;
            $stmt->bind_param('isii', $hundred, $status, $objectiveId, $userId);
        } elseif ($action === 'close') {
            $status = 'closed';
            $stmt = $conn->prepare('UPDATE farm_objectives SET status = ? WHERE id = ? AND user_id = ?');
            if (!$stmt) return false;
            $stmt->bind_param('sii', $status, $objectiveId, $userId);
        } else {
            return false;
        }
        $stmt->execute();
        $ok = $stmt->affected_rows === 1;
        $stmt->close();
        return $ok;
    } catch (Throwable $e) {
        error_log('Objective update unavailable: ' . $e->getMessage());
        return false;
    }
}

/** Rendered dashboard card (honest empty state; degrades when migration absent).
 * $farms: optional [[id, farm_name], ...] for farm-scoped objectives. */
function vayuma_objectives_render(mysqli $conn, int $userId, array $farms = []): string
{
    $farmNames = [];
    foreach ($farms as $farmRow) {
        if (is_array($farmRow) && isset($farmRow['id'])) $farmNames[(int)$farmRow['id']] = (string)($farmRow['farm_name'] ?? '');
    }
    $objectives = vayuma_objectives_list($conn, $userId);
    $return = 'farmer_dashboard.php';
    $html = '<div class="m-sec"><h2>Season objectives</h2></div><div class="va-objectives">';
    if (!$objectives) {
        $migrationNote = '';
        try {
            $check = $conn->query('SELECT COUNT(*) AS n FROM farm_objectives');
            if ($check === false) $migrationNote = ' <span class="va-text-xs va-text-muted">(Objectives storage is not applied yet on this server.)</span>';
            else $check->close();
        } catch (Throwable $ignored) { $migrationNote = ' <span class="va-text-xs va-text-muted">(Objectives storage is not applied yet on this server.)</span>'; }
        $html .= '<p class="va-text-sm va-text-muted" style="margin:0;">No objectives yet. Set one thing you want to achieve on the farm this season — the tracker keeps it visible.' . $migrationNote . '</p>';
    }
    foreach ($objectives as $objective) {
        $progress = (int)$objective['progress'];
        $status = (string)$objective['status'];
        $done = $status === 'achieved';
        $html .= '<div class="va-objective' . ($done ? ' va-objective--done' : '') . '">';
        $html .= '<strong>' . h((string)$objective['title']) . '</strong>';
        if ($status === 'achieved') $html .= ' <span class="fc-chip fc-status--completed">Achieved</span>';
        if ($status === 'closed') $html .= ' <span class="fc-chip">Closed</span>';
        if (!empty($objective['target_note'])) $html .= '<p class="va-text-sm va-text-muted" style="margin:4px 0 0;">' . h((string)$objective['target_note']) . '</p>';
        $meta = [];
        if (!empty($objective['farm_id']) && isset($farmNames[(int)$objective['farm_id']])) $meta[] = 'Farm: ' . h($farmNames[(int)$objective['farm_id']]);
        if (!empty($objective['due_date'])) $meta[] = 'Due ' . h((string)$objective['due_date']);
        $meta[] = $progress . '% reported by you';
        $html .= '<p class="va-objective-meta">' . implode(' · ', $meta) . '</p>';
        if ($status === 'open') {
            $html .= '<div class="va-objective-bar"><span style="width:' . $progress . '%"></span></div>';
            $html .= '<form method="post" action="auth/save_objective.php" style="display:flex;gap:8px;align-items:center;margin-top:8px;flex-wrap:wrap;">';
            $html .= vayuma_csrf_field();
            $html .= '<input type="hidden" name="action" value="progress"><input type="hidden" name="objective_id" value="' . (int)$objective['id'] . '"><input type="hidden" name="return_to" value="' . h($return) . '">';
            $html .= '<label class="va-text-sm">Progress <input type="number" name="progress" min="0" max="100" value="' . $progress . '" style="width:80px;"></label>';
            $html .= '<button type="submit" class="va-btn va-btn--outline va-btn--sm">Update</button>';
            $html .= '</form>';
            $html .= '<form method="post" action="auth/save_objective.php" style="margin-top:6px;">';
            $html .= vayuma_csrf_field();
            $html .= '<input type="hidden" name="action" value="achieve"><input type="hidden" name="objective_id" value="' . (int)$objective['id'] . '"><input type="hidden" name="return_to" value="' . h($return) . '">';
            $html .= '<button type="submit" class="va-btn va-btn--primary va-btn--sm">Mark achieved</button>';
            $html .= '</form>';
        }
        $html .= '</div>';
    }
    $html .= '<details class="va-card va-card--p"><summary style="cursor:pointer;font-weight:700;color:#173D2A;">Set a new objective</summary>';
    $html .= '<form method="post" action="auth/save_objective.php" style="display:grid;gap:10px;margin-top:10px;">';
    $html .= vayuma_csrf_field();
    $html .= '<input type="hidden" name="action" value="create"><input type="hidden" name="return_to" value="' . h($return) . '">';
    $html .= '<label class="va-text-sm">Objective <input type="text" name="title" maxlength="160" required placeholder="e.g. Plant 2 acres of maize before the long rains"></label>';
    $html .= '<label class="va-text-sm">What success looks like <input type="text" name="target_note" maxlength="300" placeholder="optional"></label>';
    $html .= '<label class="va-text-sm">Target date <input type="date" name="due_date"></label>';
    if (count($farmNames) > 1) {
        $html .= '<label class="va-text-sm">Farm <select name="farm_id"><option value="">Whole farm operation</option>';
        foreach ($farmNames as $farmIdKey => $farmNameValue) {
            $html .= '<option value="' . (int)$farmIdKey . '">' . h($farmNameValue) . '</option>';
        }
        $html .= '</select></label>';
    } elseif (count($farmNames) === 1) {
        $html .= '<input type="hidden" name="farm_id" value="' . (int)array_key_first($farmNames) . '">';
    }
    $html .= '<button type="submit" class="va-btn va-btn--primary va-btn--sm">Add objective</button></form></details>';
    $html .= '</div>';
    return $html;
}
