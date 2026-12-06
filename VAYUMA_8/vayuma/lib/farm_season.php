<?php
/** VAYUMA — Season foundations (Phase A).
 *
 * Per-crop season data (variety, allocated acreage, expected harvest window,
 * target yield) plus the harvest yield log. New farm_crops columns are added
 * idempotently at runtime; farm_harvests is created idempotently on first
 * use — no separate migration required (a matching SQL migration also ships
 * under database/migrations for review-driven deploys).
 *
 * Functions:
 *   vayuma_season_units() — allowed quantity unit codes
 *   vayuma_season_ensure_crop_columns($conn) — ADD COLUMN for missing season fields
 *   vayuma_season_validate_crop(array $in) — pure validation for the 6 season fields
 *   vayuma_harvest_ensure_tables($conn) — create farm_harvests if missing
 *   vayuma_harvest_list($conn, int $userId, ?int $farmId = null) — array
 *   vayuma_harvest_save($conn, int $userId, array $data) — insert
 *   vayuma_harvest_delete($conn, int $harvestId, int $userId) — delete (owned)
 *   vayuma_harvest_totals($conn, int $userId, int $farmId) — [cropId => [unit => qty]]
 */

/** Allowed quantity unit codes shared by target yields, harvests and sales. */
function vayuma_season_units(): array
{
    return ['kg', 'bags', 'tonnes', 'crates', 'litres', 'units'];
}

/** Add any missing season columns to farm_crops (idempotent, once per request). */
function vayuma_season_ensure_crop_columns(mysqli $conn): void
{
    static $done = false;
    if ($done) return;
    try {
        $res = $conn->query('SHOW COLUMNS FROM farm_crops');
        if (!$res) return;
        $have = [];
        while ($row = $res->fetch_assoc()) $have[strtolower((string)($row['Field'] ?? ''))] = true;
        $want = [
            'variety' => 'VARCHAR(120) NULL',
            'acreage' => 'DECIMAL(10,4) NULL',
            'harvest_start' => 'DATE NULL',
            'harvest_end' => 'DATE NULL',
            'target_yield' => 'DECIMAL(12,2) NULL',
            'target_yield_unit' => 'VARCHAR(12) NULL',
        ];
        foreach ($want as $col => $ddl) {
            if (!isset($have[$col])) $conn->query('ALTER TABLE farm_crops ADD COLUMN `' . $col . '` ' . $ddl);
        }
        $done = true;
    } catch (Throwable $e) {
        error_log('VAYUMA farm_crops season columns unavailable: ' . $e->getMessage());
    }
}

/**
 * Pure validation for the 6 optional season fields.
 * Returns ['errors' => [field => message], 'values' => cleaned values].
 */
function vayuma_season_validate_crop(array $in): array
{
    $errors = [];
    $variety = trim((string)($in['variety'] ?? ''));
    if (mb_strlen($variety, 'UTF-8') > 120) $errors['variety'] = 'Keep the variety under 120 characters.';
    $acreageRaw = trim((string)($in['acreage'] ?? ''));
    $acreage = null;
    if ($acreageRaw !== '') {
        if (!is_numeric($acreageRaw) || (float)$acreageRaw <= 0 || (float)$acreageRaw > 1000000) {
            $errors['acreage'] = 'Enter the allocated acreage as a number above zero.';
        } else {
            $acreage = round((float)$acreageRaw, 2);
        }
    }
    $validDay = static function ($raw): ?string {
        if (!is_string($raw)) return null;
        $raw = trim($raw);
        if ($raw === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) !== 1) return null;
        $t = strtotime($raw);
        if ($t === false || $t < strtotime('2000-01-01') || $t > strtotime('today 23:59:59') + 730 * 86400) return null;
        return date('Y-m-d', $t);
    };
    $startRaw = trim((string)($in['harvest_start'] ?? ''));
    $endRaw = trim((string)($in['harvest_end'] ?? ''));
    $start = $startRaw === '' ? null : $validDay($startRaw);
    $end = $endRaw === '' ? null : $validDay($endRaw);
    if ($startRaw !== '' && $start === null) $errors['harvest_start'] = 'Enter a valid window start date.';
    if ($endRaw !== '' && $end === null) $errors['harvest_end'] = 'Enter a valid window end date.';
    if ($start !== null && $end !== null && $end < $start) $errors['harvest_end'] = 'The window end must be on or after the start.';
    $yieldRaw = trim((string)($in['target_yield'] ?? ''));
    $yieldUnit = trim((string)($in['target_yield_unit'] ?? ''));
    $targetYield = null;
    if ($yieldRaw !== '') {
        if (!is_numeric($yieldRaw) || (float)$yieldRaw <= 0 || (float)$yieldRaw > 1000000) {
            $errors['target_yield'] = 'Enter the target yield as a number above zero.';
        } else {
            $targetYield = round((float)$yieldRaw, 2);
        }
    }
    if (($yieldRaw !== '') !== ($yieldUnit !== '')) {
        $errors['target_yield_unit'] = 'Enter both a target quantity and its unit, or neither.';
    } elseif ($yieldUnit !== '' && !in_array($yieldUnit, vayuma_season_units(), true)) {
        $errors['target_yield_unit'] = 'Choose a valid unit.';
    }
    return [
        'errors' => $errors,
        'values' => [
            'variety' => $variety === '' ? null : mb_substr($variety, 0, 120, 'UTF-8'),
            'acreage' => $acreage,
            'harvest_start' => $start,
            'harvest_end' => $end,
            'target_yield' => $targetYield,
            'target_yield_unit' => $yieldUnit === '' ? null : $yieldUnit,
        ],
    ];
}

function vayuma_harvest_ensure_tables(mysqli $conn): void
{
    try {
        $conn->query('CREATE TABLE IF NOT EXISTS farm_harvests (
            id INT NOT NULL AUTO_INCREMENT,
            farm_id INT NOT NULL,
            user_id INT NOT NULL,
            crop_id INT NULL,
            plot_id INT NULL,
            quantity DECIMAL(12,2) NOT NULL,
            quantity_unit VARCHAR(12) NOT NULL,
            harvest_date DATE NOT NULL,
            notes TEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_harvest_farm (farm_id),
            KEY idx_harvest_user (user_id),
            KEY idx_harvest_crop (crop_id),
            KEY idx_harvest_date (harvest_date),
            CONSTRAINT fk_harvest_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE CASCADE,
            CONSTRAINT fk_harvest_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            CONSTRAINT fk_harvest_crop FOREIGN KEY (crop_id) REFERENCES farm_crops(id) ON DELETE SET NULL,
            CONSTRAINT fk_harvest_plot FOREIGN KEY (plot_id) REFERENCES farm_plots(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    } catch (Throwable $e) {
        error_log('VAYUMA farm_harvests table setup unavailable: ' . $e->getMessage());
    }
}

/** List harvest logs for a farmer, optionally filtered by farm. */
function vayuma_harvest_list(mysqli $conn, int $userId, ?int $farmId = null): array
{
    vayuma_harvest_ensure_tables($conn);
    $rows = [];
    try {
        $sql = 'SELECT h.*, f.farm_name, c.crop_name
             FROM farm_harvests h
             JOIN farms f ON f.id = h.farm_id
             LEFT JOIN farm_crops c ON c.id = h.crop_id
             WHERE h.user_id=?';
        $types = 'i';
        $params = [$userId];
        if ($farmId !== null) {
            $sql .= ' AND h.farm_id=?';
            $types .= 'i';
            $params[] = $farmId;
        }
        $sql .= ' ORDER BY h.harvest_date DESC, h.created_at DESC LIMIT 200';
        $stmt = $conn->prepare($sql);
        if (!$stmt) return $rows;
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) $rows[] = $row;
        $stmt->close();
    } catch (Throwable $e) {
        error_log('VAYUMA harvest list unavailable: ' . $e->getMessage());
    }
    return $rows;
}

/** Record one harvest. The farm is resolved server-side from the owned crop. */
function vayuma_harvest_save(mysqli $conn, int $userId, array $data): array
{
    vayuma_harvest_ensure_tables($conn);
    $result = ['ok' => false, 'harvest_id' => null, 'error' => ''];
    try {
        $cropId = (int)($data['crop_id'] ?? 0);
        $plotId = ($data['plot_id'] ?? null) !== '' ? (int)($data['plot_id'] ?? 0) : null;
        $quantity = $data['quantity'] ?? null;
        $unit = trim((string)($data['quantity_unit'] ?? ''));
        $harvestDate = trim((string)($data['harvest_date'] ?? ''));
        $notes = trim((string)($data['notes'] ?? ''));
        if ($cropId < 1) { $result['error'] = 'Choose a crop.'; return $result; }
        if ($quantity === null || $quantity === '' || !is_numeric($quantity) || (float)$quantity <= 0 || (float)$quantity > 1000000) { $result['error'] = 'Enter a valid quantity.'; return $result; }
        if (!in_array($unit, vayuma_season_units(), true)) { $result['error'] = 'Choose a valid unit.'; return $result; }
        if ($harvestDate === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $harvestDate) !== 1 || strtotime($harvestDate) === false || $harvestDate > date('Y-m-d')) { $result['error'] = 'Enter the harvest date (today or earlier).'; return $result; }
        if (mb_strlen($notes, 'UTF-8') > 500) { $result['error'] = 'Keep notes under 500 characters.'; return $result; }

        // Ownership: the crop must sit on a farm this user owns; the farm id
        // comes from that row, never from the request.
        $cropStmt = $conn->prepare('SELECT c.id, c.farm_id FROM farm_crops c JOIN farms f ON f.id = c.farm_id WHERE c.id=? AND f.user_id=? AND f.status="active" LIMIT 1');
        if (!$cropStmt) { $result['error'] = 'Crop not found.'; return $result; }
        $cropStmt->bind_param('ii', $cropId, $userId);
        $cropStmt->execute();
        $cropRow = $cropStmt->get_result()->fetch_assoc();
        $cropStmt->close();
        if (!$cropRow) { $result['error'] = 'Crop not found.'; return $result; }
        $farmId = (int)$cropRow['farm_id'];
        if ($plotId !== null && $plotId > 0) {
            $plotStmt = $conn->prepare('SELECT id FROM farm_plots WHERE id=? AND farm_id=? AND user_id=? LIMIT 1');
            if (!$plotStmt) { $result['error'] = 'Plot not found.'; return $result; }
            $plotStmt->bind_param('iii', $plotId, $farmId, $userId);
            $plotStmt->execute();
            $plotOk = (bool)$plotStmt->get_result()->fetch_assoc();
            $plotStmt->close();
            if (!$plotOk) { $result['error'] = 'Plot not found.'; return $result; }
        } else {
            $plotId = null;
        }

        $conn->begin_transaction();
        $stmt = $conn->prepare(
            'INSERT INTO farm_harvests (farm_id, user_id, crop_id, plot_id, quantity, quantity_unit, harvest_date, notes)
             VALUES (?,?,?,?,?,?,?,?)'
        );
        if (!$stmt) throw new RuntimeException('Harvest save failed');
        $qtyF = (float)$quantity;
        $stmt->bind_param('iiiidsss', $farmId, $userId, $cropId, $plotId, $qtyF, $unit, $harvestDate, $notes);
        if (!$stmt->execute()) throw new RuntimeException('Harvest save failed');
        $result['harvest_id'] = (int)$conn->insert_id;
        $stmt->close();
        $conn->commit();
        $result['ok'] = true;
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        error_log('VAYUMA harvest save unavailable: ' . $e->getMessage());
        if ($result['error'] === '') $result['error'] = 'Could not save harvest. Try again.';
    }
    return $result;
}

/** Delete a harvest only if it belongs to the signed-in farmer. */
function vayuma_harvest_delete(mysqli $conn, int $harvestId, int $userId): bool
{
    vayuma_harvest_ensure_tables($conn);
    try {
        $conn->begin_transaction();
        $stmt = $conn->prepare(
            'DELETE h FROM farm_harvests h
             JOIN farms f ON f.id = h.farm_id
             WHERE h.id=? AND h.user_id=? AND f.user_id=?'
        );
        if (!$stmt) throw new RuntimeException('Harvest delete failed');
        $stmt->bind_param('iii', $harvestId, $userId, $userId);
        $stmt->execute();
        $deleted = $stmt->affected_rows === 1;
        $stmt->close();
        $conn->commit();
        return $deleted;
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        error_log('VAYUMA harvest delete unavailable: ' . $e->getMessage());
        return false;
    }
}

/** Harvested totals per crop: [cropId => [unit => quantity]]. */
function vayuma_harvest_totals(mysqli $conn, int $userId, int $farmId): array
{
    vayuma_harvest_ensure_tables($conn);
    $out = [];
    if ($userId < 1 || $farmId < 1) return $out;
    try {
        $stmt = $conn->prepare('SELECT crop_id, quantity_unit, COALESCE(SUM(quantity),0) AS qty FROM farm_harvests WHERE user_id=? AND farm_id=? AND crop_id IS NOT NULL GROUP BY crop_id, quantity_unit');
        if (!$stmt) return $out;
        $stmt->bind_param('ii', $userId, $farmId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $cid = (int)($row['crop_id'] ?? 0);
            $unit = (string)($row['quantity_unit'] ?? '');
            if ($cid > 0 && $unit !== '') $out[$cid][$unit] = (float)($row['qty'] ?? 0);
        }
        $stmt->close();
    } catch (Throwable $e) {
        error_log('VAYUMA harvest totals unavailable: ' . $e->getMessage());
    }
    return $out;
}
