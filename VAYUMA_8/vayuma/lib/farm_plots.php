<?php
/** VAYUMA Phase 7 — Farm plot management.
 *
 * Plot-level GPS boundaries for precise advisories. Farmers can draw plot
 * boundaries on a map (GPS or pin) and store them as GeoJSON. Plots link to
 * farms and crops so weather/agronomic advice is plot-specific, not just
 * county-level.
 *
 * Tables: farm_plots (created idempotently on first use — no separate
 * migration required).
 *
 * Functions:
 *   vayuma_plot_ensure_tables($conn) — create farm_plots if missing
 *   vayuma_plot_list($conn, int $farmId, int $userId) — array of plots
 *   vayuma_plot_get($conn, int $plotId, int $userId) — single plot (owned)
 *   vayuma_plot_save($conn, int $farmId, int $userId, array $data) — upsert
 *   vayuma_plot_delete($conn, int $plotId, int $userId) — delete (owned)
 */

function vayuma_plot_ensure_tables(mysqli $conn): void {
    try {
        $conn->query('CREATE TABLE IF NOT EXISTS farm_plots (
            id INT NOT NULL AUTO_INCREMENT,
            farm_id INT NOT NULL,
            user_id INT NOT NULL,
            name VARCHAR(120) NOT NULL,
            geojson LONGTEXT NOT NULL,
            area_hectares DECIMAL(10,4) NULL,
            crop_id INT NULL,
            notes TEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_plot_farm (farm_id),
            KEY idx_plot_user (user_id),
            KEY idx_plot_crop (crop_id),
            CONSTRAINT fk_plot_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE CASCADE,
            CONSTRAINT fk_plot_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            CONSTRAINT fk_plot_crop FOREIGN KEY (crop_id) REFERENCES farm_crops(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    } catch (Throwable $e) {
        error_log('VAYUMA farm_plots table setup unavailable: ' . $e->getMessage());
    }
}

/** List all plots for a farm, owned by the signed-in farmer. */
function vayuma_plot_list(mysqli $conn, int $farmId, int $userId): array {
    vayuma_plot_ensure_tables($conn);
    $plots = [];
    try {
        $stmt = $conn->prepare(
            'SELECT p.id, p.name, p.geojson, p.area_hectares, p.crop_id, p.notes,
                    p.created_at, p.updated_at, c.crop_name
             FROM farm_plots p
             LEFT JOIN farm_crops c ON c.id = p.crop_id
             WHERE p.farm_id=? AND p.user_id=?
             ORDER BY p.updated_at DESC'
        );
        if (!$stmt) return $plots;
        $stmt->bind_param('ii', $farmId, $userId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $row['geojson'] = json_decode((string)($row['geojson'] ?? '{}'), true);
            $plots[] = $row;
        }
        $stmt->close();
    } catch (Throwable $e) {
        error_log('VAYUMA plot list unavailable: ' . $e->getMessage());
    }
    return $plots;
}

/** Fetch a single plot only if it belongs to the signed-in farmer's farm. */
function vayuma_plot_get(mysqli $conn, int $plotId, int $userId): ?array {
    vayuma_plot_ensure_tables($conn);
    try {
        $stmt = $conn->prepare(
            'SELECT p.id, p.farm_id, p.name, p.geojson, p.area_hectares, p.crop_id, p.notes,
                    p.created_at, p.updated_at, c.crop_name
             FROM farm_plots p
             JOIN farms f ON f.id = p.farm_id
             LEFT JOIN farm_crops c ON c.id = p.crop_id
             WHERE p.id=? AND p.user_id=? AND f.user_id=? AND f.status="active"
             LIMIT 1'
        );
        if (!$stmt) return null;
        $stmt->bind_param('iii', $plotId, $userId, $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) return null;
        $row['geojson'] = json_decode((string)($row['geojson'] ?? '{}'), true);
        return $row;
    } catch (Throwable $e) {
        error_log('VAYUMA plot get unavailable: ' . $e->getMessage());
        return null;
    }
}

/** Save (upsert) a plot. When $plotId is 0, creates a new plot. */
function vayuma_plot_save(mysqli $conn, int $farmId, int $userId, array $data): array {
    vayuma_plot_ensure_tables($conn);
    $result = ['ok' => false, 'plot_id' => null, 'error' => ''];
    try {
        $name = trim((string)($data['name'] ?? ''));
        $geojson = $data['geojson'] ?? null;
        $area = $data['area_hectares'] ?? null;
        $cropId = $data['crop_id'] ?? null;
        $notes = trim((string)($data['notes'] ?? ''));
        $plotId = $data['plot_id'] ?? null;

        if ($name === '' || mb_strlen($name, 'UTF-8') > 120) {
            $result['error'] = 'Enter a plot name (up to 120 characters).';
            return $result;
        }
        if ($geojson === null || !is_array($geojson)) {
            $result['error'] = 'Draw the plot boundary on the map.';
            return $result;
        }
        $gj = json_encode($geojson);
        if ($gj === false) {
            $result['error'] = 'Invalid plot boundary.';
            return $result;
        }

        $conn->begin_transaction();

        // Verify farm ownership.
        $farmStmt = $conn->prepare('SELECT id FROM farms WHERE id=? AND user_id=? AND status="active" LIMIT 1');
        $farmStmt->bind_param('ii', $farmId, $userId);
        $farmStmt->execute();
        $farmRow = $farmStmt->get_result()->fetch_assoc();
        $farmStmt->close();
        if (!$farmRow) {
            $conn->rollback();
            $result['error'] = 'Farm not found or not owned by you.';
            return $result;
        }

        // Optional crop ownership check.
        if ($cropId !== null && $cropId !== '') {
            $cropStmt = $conn->prepare('SELECT id FROM farm_crops WHERE id=? AND farm_id=? LIMIT 1');
            $cropStmt->bind_param('ii', $cropId, $farmId);
            $cropStmt->execute();
            if ($cropStmt->get_result()->num_rows === 0) {
                $conn->rollback();
                $cropStmt->close();
                $result['error'] = 'That crop does not belong to this farm.';
                return $result;
            }
            $cropStmt->close();
        }

        $plotIdInt = $plotId !== null && $plotId !== '' ? (int)$plotId : 0;
        if ($plotIdInt > 0) {
            $stmt = $conn->prepare(
                'UPDATE farm_plots SET name=?, geojson=?, area_hectares=?, crop_id=?, notes=?, updated_at=CURRENT_TIMESTAMP
                 WHERE id=? AND user_id=? AND farm_id=?'
            );
            $stmt->bind_param('ssdssiii', $name, $gj, $area, $cropId, $notes, $plotIdInt, $userId, $farmId);
        } else {
            $stmt = $conn->prepare(
                'INSERT INTO farm_plots (farm_id, user_id, name, geojson, area_hectares, crop_id, notes)
                 VALUES (?,?,?,?,?,?,?)'
            );
            $stmt->bind_param('iissdss', $farmId, $userId, $name, $gj, $area, $cropId, $notes);
        }
        if (!$stmt->execute()) throw new RuntimeException('Plot save failed');
        if ($plotIdInt === 0) $plotIdInt = (int)$conn->insert_id;
        $stmt->close();
        $conn->commit();
        $result['ok'] = true;
        $result['plot_id'] = $plotIdInt;
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        error_log('VAYUMA plot save unavailable: ' . $e->getMessage());
        $result['error'] = 'Could not save the plot. Try again.';
    }
    return $result;
}

/** Delete a plot only if it belongs to the signed-in farmer. */
function vayuma_plot_delete(mysqli $conn, int $plotId, int $userId): bool {
    vayuma_plot_ensure_tables($conn);
    try {
        $conn->begin_transaction();
        $stmt = $conn->prepare(
            'DELETE p FROM farm_plots p
             JOIN farms f ON f.id = p.farm_id
             WHERE p.id=? AND p.user_id=? AND f.user_id=? AND f.status="active"'
        );
        $stmt->bind_param('iii', $plotId, $userId, $userId);
        $stmt->execute();
        $deleted = $stmt->affected_rows === 1;
        $stmt->close();
        $conn->commit();
        return $deleted;
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        error_log('VAYUMA plot delete unavailable: ' . $e->getMessage());
        return false;
    }
}
