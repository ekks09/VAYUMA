<?php
/** VAYUMA — Farm sales (recorded income).
 *
 * Real sales rows (produce, livestock, other income) recorded by the farmer.
 * Table `farm_sales` is created idempotently on first use — no separate
 * migration required. Mirrors lib/farm_expenses.php conventions.
 *
 * Functions:
 *   vayuma_sale_categories() — allowed category codes
 *   vayuma_sale_ensure_tables($conn) — create farm_sales if missing
 *   vayuma_sale_list($conn, int $userId, ?int $farmId = null) — array
 *   vayuma_sale_save($conn, int $userId, array $data) — insert (no upsert)
 *   vayuma_sale_delete($conn, int $saleId, int $userId) — delete (owned)
 */

/** Allowed sale category codes (validated server-side). */
function vayuma_sale_categories(): array
{
    return ['produce', 'livestock', 'other'];
}

function vayuma_sale_ensure_tables(mysqli $conn): void
{
    try {
        $conn->query('CREATE TABLE IF NOT EXISTS farm_sales (
            id INT NOT NULL AUTO_INCREMENT,
            farm_id INT NOT NULL,
            user_id INT NOT NULL,
            crop_id INT NULL,
            plot_id INT NULL,
            sale_category ENUM("produce","livestock","other") NOT NULL DEFAULT "produce",
            sale_name VARCHAR(120) NOT NULL,
            amount DECIMAL(12,2) NOT NULL,
            currency VARCHAR(8) NOT NULL DEFAULT "KES",
            quantity DECIMAL(12,2) NULL,
            quantity_unit VARCHAR(12) NULL,
            sale_date DATE NOT NULL,
            notes TEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_sale_farm (farm_id),
            KEY idx_sale_user (user_id),
            KEY idx_sale_date (sale_date),
            KEY idx_sale_category (sale_category),
            CONSTRAINT fk_sale_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE CASCADE,
            CONSTRAINT fk_sale_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            CONSTRAINT fk_sale_crop FOREIGN KEY (crop_id) REFERENCES farm_crops(id) ON DELETE SET NULL,
            CONSTRAINT fk_sale_plot FOREIGN KEY (plot_id) REFERENCES farm_plots(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    } catch (Throwable $e) {
        error_log('VAYUMA farm_sales table setup unavailable: ' . $e->getMessage());
    }
}

/** List sales for a farmer, optionally filtered by farm. */
function vayuma_sale_list(mysqli $conn, int $userId, ?int $farmId = null): array
{
    vayuma_sale_ensure_tables($conn);
    $sales = [];
    try {
        $sql = 'SELECT s.*, f.farm_name, c.crop_name
             FROM farm_sales s
             JOIN farms f ON f.id = s.farm_id
             LEFT JOIN farm_crops c ON c.id = s.crop_id
             WHERE s.user_id=?';
        $types = 'i';
        $params = [$userId];
        if ($farmId !== null) {
            $sql .= ' AND s.farm_id=?';
            $types .= 'i';
            $params[] = $farmId;
        }
        $sql .= ' ORDER BY s.sale_date DESC, s.created_at DESC LIMIT 200';
        $stmt = $conn->prepare($sql);
        if (!$stmt) return $sales;
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) $sales[] = $row;
        $stmt->close();
    } catch (Throwable $e) {
        error_log('VAYUMA sale list unavailable: ' . $e->getMessage());
    }
    return $sales;
}

/** Record one sale. Returns ['ok', 'sale_id', 'error']. */
function vayuma_sale_save(mysqli $conn, int $userId, array $data): array
{
    vayuma_sale_ensure_tables($conn);
    $result = ['ok' => false, 'sale_id' => null, 'error' => ''];
    try {
        $farmId = (int)($data['farm_id'] ?? 0);
        $saleName = trim((string)($data['sale_name'] ?? ''));
        $category = (string)($data['sale_category'] ?? 'produce');
        $amount = $data['amount'] ?? null;
        $currency = (string)($data['currency'] ?? 'KES');
        $quantity = $data['quantity'] ?? null;
        $quantityUnit = trim((string)($data['quantity_unit'] ?? ''));
        $saleDate = (string)($data['sale_date'] ?? '');
        $notes = trim((string)($data['notes'] ?? ''));
        $cropId = ($data['crop_id'] ?? null) !== '' ? $data['crop_id'] : null;
        $plotId = ($data['plot_id'] ?? null) !== '' ? $data['plot_id'] : null;

        if ($farmId < 1) { $result['error'] = 'Select a farm.'; return $result; }
        if ($saleName === '' || mb_strlen($saleName, 'UTF-8') > 120) { $result['error'] = 'Enter a sale name.'; return $result; }
        if (!in_array($category, vayuma_sale_categories(), true)) { $result['error'] = 'Choose a valid category.'; return $result; }
        if ($amount === null || !is_numeric($amount) || (float)$amount <= 0) { $result['error'] = 'Enter a valid amount.'; return $result; }
        if ($saleDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $saleDate)) { $result['error'] = 'Enter a valid date.'; return $result; }
        if ($quantity !== null && $quantity !== '' && (!is_numeric($quantity) || (float)$quantity <= 0)) { $result['error'] = 'Enter a valid quantity.'; return $result; }
        if (($quantity === null || $quantity === '') !== ($quantityUnit === '')) { $result['error'] = 'Enter both quantity and unit, or neither.'; return $result; }
        if (!function_exists('vayuma_season_units')) {
            $unitsLib = __DIR__ . '/farm_season.php';
            if (is_file($unitsLib)) require_once $unitsLib;
        }
        $units = function_exists('vayuma_season_units') ? vayuma_season_units() : ['kg', 'bags', 'tonnes', 'crates', 'litres', 'units'];
        if ($quantityUnit !== '' && !in_array($quantityUnit, $units, true)) { $result['error'] = 'Choose a valid unit.'; return $result; }
        if (mb_strlen($notes, 'UTF-8') > 500) { $result['error'] = 'Keep notes under 500 characters.'; return $result; }

        // Verify farm ownership.
        $farmStmt = $conn->prepare('SELECT id FROM farms WHERE id=? AND user_id=? AND status="active" LIMIT 1');
        if (!$farmStmt) { $result['error'] = 'Farm not found.'; return $result; }
        $farmStmt->bind_param('ii', $farmId, $userId);
        $farmStmt->execute();
        if ($farmStmt->get_result()->num_rows === 0) { $farmStmt->close(); $result['error'] = 'Farm not found.'; return $result; }
        $farmStmt->close();

        $conn->begin_transaction();
        $stmt = $conn->prepare(
            'INSERT INTO farm_sales (farm_id, user_id, crop_id, plot_id, sale_category, sale_name, amount, currency, quantity, quantity_unit, sale_date, notes)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        if (!$stmt) throw new RuntimeException('Sale save failed');
        $amountF = (float)$amount;
        $qtyF = ($quantity === null || $quantity === '') ? null : (float)$quantity;
        $unitV = $quantityUnit === '' ? null : $quantityUnit;
        $cropV = ($cropId === null || $cropId === '') ? null : (int)$cropId;
        $plotV = ($plotId === null || $plotId === '') ? null : (int)$plotId;
        $stmt->bind_param('iiiissdsdsss', $farmId, $userId, $cropV, $plotV, $category, $saleName, $amountF, $currency, $qtyF, $unitV, $saleDate, $notes);
        if (!$stmt->execute()) throw new RuntimeException('Sale save failed');
        $result['sale_id'] = (int)$conn->insert_id;
        $stmt->close();
        $conn->commit();
        $result['ok'] = true;
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        error_log('VAYUMA sale save unavailable: ' . $e->getMessage());
        if ($result['error'] === '') $result['error'] = 'Could not save sale. Try again.';
    }
    return $result;
}

/** Delete a sale only if it belongs to the signed-in farmer. */
function vayuma_sale_delete(mysqli $conn, int $saleId, int $userId): bool
{
    vayuma_sale_ensure_tables($conn);
    try {
        $conn->begin_transaction();
        $stmt = $conn->prepare(
            'DELETE s FROM farm_sales s
             JOIN farms f ON f.id = s.farm_id
             WHERE s.id=? AND s.user_id=? AND f.user_id=?'
        );
        if (!$stmt) throw new RuntimeException('Sale delete failed');
        $stmt->bind_param('iii', $saleId, $userId, $userId);
        $stmt->execute();
        $deleted = $stmt->affected_rows === 1;
        $stmt->close();
        $conn->commit();
        return $deleted;
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        error_log('VAYUMA sale delete unavailable: ' . $e->getMessage());
        return false;
    }
}
