<?php
/** VAYUMA Phase 8 — Expense tracker.
 *
 * Log input costs by farm/plot/crop and view all-time farm cashflow.
 * Table `farm_expenses` is created idempotently on first use — no separate
 * migration required.
 *
 * Functions:
 *   vayuma_expense_ensure_tables($conn) — create farm_expenses if missing
 *   vayuma_expense_list($conn, int $userId, ?int $farmId = null) — array
 *   vayuma_expense_save($conn, int $userId, array $data) — upsert
 *   vayuma_expense_delete($conn, int $expenseId, int $userId) — delete (owned)
 *   vayuma_expense_season_summary($conn, int $userId, ?int $farmId = null) — totals
 */

function vayuma_expense_ensure_tables(mysqli $conn): void {
    try {
        $conn->query('CREATE TABLE IF NOT EXISTS farm_expenses (
            id INT NOT NULL AUTO_INCREMENT,
            farm_id INT NOT NULL,
            user_id INT NOT NULL,
            crop_id INT NULL,
            plot_id INT NULL,
            expense_category ENUM("seed","fertilizer","pesticide","labor","fuel","equipment","irrigation","transport","veterinary","other") NOT NULL DEFAULT "other",
            expense_name VARCHAR(120) NOT NULL,
            amount DECIMAL(12,2) NOT NULL,
            currency VARCHAR(8) NOT NULL DEFAULT "KES",
            expense_date DATE NOT NULL,
            notes TEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_expense_farm (farm_id),
            KEY idx_expense_user (user_id),
            KEY idx_expense_date (expense_date),
            KEY idx_expense_category (expense_category),
            CONSTRAINT fk_expense_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE CASCADE,
            CONSTRAINT fk_expense_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            CONSTRAINT fk_expense_crop FOREIGN KEY (crop_id) REFERENCES farm_crops(id) ON DELETE SET NULL,
            CONSTRAINT fk_expense_plot FOREIGN KEY (plot_id) REFERENCES farm_plots(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    } catch (Throwable $e) {
        error_log('VAYUMA farm_expenses table setup unavailable: ' . $e->getMessage());
    }
}

/** List expenses for a farmer, optionally filtered by farm. */
function vayuma_expense_list(mysqli $conn, int $userId, ?int $farmId = null): array {
    vayuma_expense_ensure_tables($conn);
    $expenses = [];
    try {
        $sql = 'SELECT e.*, f.farm_name, c.crop_name
             FROM farm_expenses e
             JOIN farms f ON f.id = e.farm_id
             LEFT JOIN farm_crops c ON c.id = e.crop_id
             WHERE e.user_id=?';
        $types = 'i';
        $params = [$userId];
        if ($farmId !== null) {
            $sql .= ' AND e.farm_id=?';
            $types .= 'i';
            $params[] = $farmId;
        }
        $sql .= ' ORDER BY e.expense_date DESC, e.created_at DESC LIMIT 200';
        $stmt = $conn->prepare($sql);
        if (!$stmt) return $expenses;
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) $expenses[] = $row;
        $stmt->close();
    } catch (Throwable $e) {
        error_log('VAYUMA expense list unavailable: ' . $e->getMessage());
    }
    return $expenses;
}

/** Save (upsert) an expense. When $expenseId is 0, creates new. */
function vayuma_expense_save(mysqli $conn, int $userId, array $data): array {
    vayuma_expense_ensure_tables($conn);
    $result = ['ok' => false, 'expense_id' => null, 'error' => ''];
    try {
        $farmId = (int)($data['farm_id'] ?? 0);
        $expenseName = trim((string)($data['expense_name'] ?? ''));
        $category = (string)($data['expense_category'] ?? 'other');
        $amount = $data['amount'] ?? null;
        $currency = (string)($data['currency'] ?? 'KES');
        $expenseDate = (string)($data['expense_date'] ?? '');
        $notes = trim((string)($data['notes'] ?? ''));
        $cropId = $data['crop_id'] ?? null;
        $plotId = $data['plot_id'] ?? null;
        $expenseId = $data['expense_id'] ?? null;

        if ($farmId < 1) { $result['error'] = 'Select a farm.'; return $result; }
        if ($expenseName === '' || mb_strlen($expenseName, 'UTF-8') > 120) { $result['error'] = 'Enter an expense name.'; return $result; }
        if (!in_array($category, ['seed','fertilizer','pesticide','labor','fuel','equipment','irrigation','transport','veterinary','other'], true)) { $result['error'] = 'Choose a valid category.'; return $result; }
        if ($amount === null || !is_numeric($amount) || (float)$amount <= 0) { $result['error'] = 'Enter a valid amount.'; return $result; }
        if ($expenseDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $expenseDate)) { $result['error'] = 'Enter a valid date.'; return $result; }

        // Verify farm ownership.
        $farmStmt = $conn->prepare('SELECT id FROM farms WHERE id=? AND user_id=? AND status="active" LIMIT 1');
        $farmStmt->bind_param('ii', $farmId, $userId);
        $farmStmt->execute();
        if ($farmStmt->get_result()->num_rows === 0) { $farmStmt->close(); $result['error'] = 'Farm not found.'; return $result; }
        $farmStmt->close();

        $conn->begin_transaction();
        $amount = (float)$amount;
        if ($expenseId !== null && $expenseId !== '') {
            $stmt = $conn->prepare(
                'UPDATE farm_expenses SET farm_id=?, expense_name=?, expense_category=?, amount=?, currency=?, expense_date=?, notes=?, updated_at=CURRENT_TIMESTAMP
                 WHERE id=? AND user_id=?'
            );
            $stmt->bind_param('isssdssii', $farmId, $expenseName, $category, $amount, $currency, $expenseDate, $notes, (int)$expenseId, $userId);
        } else {
            $stmt = $conn->prepare(
                'INSERT INTO farm_expenses (farm_id, user_id, crop_id, plot_id, expense_name, expense_category, amount, currency, expense_date, notes)
                 VALUES (?,?,?,?,?,?,?,?,?,?)'
            );
            $stmt->bind_param('iisssddsss', $farmId, $userId, $cropId, $plotId, $expenseName, $category, $amount, $currency, $expenseDate, $notes);
        }
        if (!$stmt->execute()) throw new RuntimeException('Expense save failed');
        if (empty($expenseId)) $expenseId = (int)$conn->insert_id;
        $stmt->close();
        $conn->commit();
        $result['ok'] = true;
        $result['expense_id'] = (int)$expenseId;
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        error_log('VAYUMA expense save unavailable: ' . $e->getMessage());
        $result['error'] = 'Could not save expense. Try again.';
    }
    return $result;
}

/** Delete an expense only if it belongs to the signed-in farmer. */
function vayuma_expense_delete(mysqli $conn, int $expenseId, int $userId): bool {
    vayuma_expense_ensure_tables($conn);
    try {
        $conn->begin_transaction();
        $stmt = $conn->prepare(
            'DELETE e FROM farm_expenses e
             JOIN farms f ON f.id = e.farm_id
             WHERE e.id=? AND e.user_id=? AND f.user_id=?'
        );
        $stmt->bind_param('iii', $expenseId, $userId, $userId);
        $stmt->execute();
        $deleted = $stmt->affected_rows === 1;
        $stmt->close();
        $conn->commit();
        return $deleted;
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        error_log('VAYUMA expense delete unavailable: ' . $e->getMessage());
        return false;
    }
}

/** Farm ledger totals: expenses vs recorded sales; availability distinguishes failures from honest zeros. */
function vayuma_expense_season_summary(mysqli $conn, int $userId, ?int $farmId = null): array {
    vayuma_expense_ensure_tables($conn);
    $summary = ['total_expenses' => 0.0, 'total_revenue' => 0.0, 'profit' => 0.0, 'expense_count' => 0, 'by_category' => [], 'available' => false];
    try {
        $sql = 'SELECT COALESCE(SUM(amount),0) AS total, COUNT(*) AS cnt FROM farm_expenses WHERE user_id=?';
        $types = 'i';
        $params = [$userId];
        if ($farmId !== null) { $sql .= ' AND farm_id=?'; $types .= 'i'; $params[] = $farmId; }
        $stmt = $conn->prepare($sql);
        if (!$stmt) return $summary;
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $summary['total_expenses'] = (float)($row['total'] ?? 0);
        $summary['expense_count'] = (int)($row['cnt'] ?? 0);

        // By category
        $sql2 = 'SELECT expense_category, COALESCE(SUM(amount),0) AS total FROM farm_expenses WHERE user_id=?';
        $params2 = [$userId];
        $types2 = 'i';
        if ($farmId !== null) { $sql2 .= ' AND farm_id=?'; $types2 .= 'i'; $params2[] = $farmId; }
        $sql2 .= ' GROUP BY expense_category';
        $stmt2 = $conn->prepare($sql2);
        if ($stmt2) {
            $stmt2->bind_param($types2, ...$params2);
            $stmt2->execute();
            $res2 = $stmt2->get_result();
            while ($r2 = $res2->fetch_assoc()) $summary['by_category'][$r2['expense_category']] = (float)($r2['total'] ?? 0);
            $stmt2->close();
        }

        // Recorded sales are real income the farmer logged on the ledger page.
        // Until the first sale is recorded, revenue honestly reads KSh 0.
        if (!function_exists('vayuma_sale_ensure_tables')) {
            require_once __DIR__ . '/farm_sales.php';
        }
        vayuma_sale_ensure_tables($conn);
        $summary['sale_count'] = 0;
        $sql3 = 'SELECT COALESCE(SUM(amount),0) AS revenue, COUNT(*) AS cnt FROM farm_sales WHERE user_id=?';
        $types3 = 'i';
        $params3 = [$userId];
        if ($farmId !== null) { $sql3 .= ' AND farm_id=?'; $types3 .= 'i'; $params3[] = $farmId; }
        $stmt3 = $conn->prepare($sql3);
        if (!$stmt3) return $summary;
        $stmt3->bind_param($types3, ...$params3);
        $stmt3->execute();
        $r3 = $stmt3->get_result()->fetch_assoc();
        $stmt3->close();
        $summary['total_revenue'] = (float)($r3['revenue'] ?? 0);
        $summary['sale_count'] = (int)($r3['cnt'] ?? 0);
        $summary['available'] = true;
        $summary['profit'] = $summary['total_revenue'] - $summary['total_expenses'];
    } catch (Throwable $e) {
        error_log('VAYUMA expense summary unavailable: ' . $e->getMessage());
    }
    return $summary;
}
