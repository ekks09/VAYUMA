<?php
/**
 * VAYUMA — Ledger core (2026-12-12 money UI spec, Phase 1).
 *
 * One source of truth for every money figure on the dashboard money card,
 * the money breakdown sheet and the ledger page: vayuma_ledger_summary().
 *
 * Money math runs on integer minor units (cents). Storage is DECIMAL(12,2);
 * queries use CAST(ROUND(SUM(amount)*100) AS SIGNED) — plain MySQL/TiDB-safe
 * SELECT/GROUP BY only. Never FLOAT for arithmetic.
 *
 * Tables (existing, runtime-ensured): farm_expenses, farm_sales.
 * Migration: staging/sql/08_ledger_money_columns_REVIEW.sql (client_uuid,
 * deleted_at, payment_method, buyer) — the ensure helper below adds the same
 * columns at runtime so pages work before the migration is run.
 */

/* ------------------------------------------------------------------ math */

if (!function_exists('vayuma_ledger_kes')) {
    /**
     * Format integer cents as KES for display. Never ISO, never bare digits.
     * Negative values use the true minus U+2212. Signed adds '+' for positive.
     */
    function vayuma_ledger_kes(int $cents, bool $signed = false): string
    {
        $v = abs($cents) / 100;
        $n = number_format($v, $v == floor($v) ? 0 : 2, '.', ',');
        $sign = $cents < 0 ? "\u{2212}" : ($signed && $cents > 0 ? '+' : '');
        return $sign . "KES\u{00A0}" . $n;
    }
}

if (!function_exists('vayuma_ledger_kes_short')) {
    /** Signed amount WITHOUT the KES prefix (gauge centre). Compact at 1M+. */
    function vayuma_ledger_kes_short(int $cents): string
    {
        $sign = $cents < 0 ? "\u{2212}" : ($cents > 0 ? '+' : '');
        $abs = (int)(abs($cents) / 100);
        if ($abs >= 1000000) {
            $m = $abs / 1000000;
            $n = number_format($m, $m == floor($m) ? 0 : 1, '.', '') . 'M';
        } else {
            $n = number_format((float)$abs, 0, '.', ',');
        }
        return $sign . $n;
    }
}

if (!function_exists('vayuma_ledger_centre_class')) {
    /** Size class for the centre number: full, 80% or compact (spec §3.3). */
    function vayuma_ledger_centre_class(int $cents): string
    {
        // Length ladder runs on the grouped form (spec §3.3): <=7 full size,
        // 8-9 at 80%, >=10 renders the compact form (+1.2M) at full size.
        $grouped = ($cents < 0 ? "\u{2212}" : '+')
            . number_format((float)intdiv(abs($cents), 100), 0, '.', ',');
        $len = strlen($grouped);
        if ($len <= 7) return 'is-full';
        if ($len <= 9) return 'is-mid';
        return 'is-compact';
    }
}

if (!function_exists('vayuma_ledger_net_state')) {
    /** Word state under the net — never colour alone. */
    function vayuma_ledger_net_state(int $salesCents, int $expCents): string
    {
        if ($salesCents + $expCents <= 0) return 'none';
        $net = $salesCents - $expCents;
        if ($net > 0) return 'profit';
        if ($net < 0) return 'loss';
        return 'even';
    }
}

if (!function_exists('vayuma_ledger_gauge_arcs')) {
    /**
     * SVG arc params, stable order: sales first, then expenses (spec §3.2).
     * Returns [['type'=>'sale','dash'=>…,'rest'=>…,'offset'=>…], …].
     */
    function vayuma_ledger_gauge_arcs(int $salesCents, int $expCents, float $r = 52.0, float $gap = 4.0, float $minShare = 0.03): array
    {
        $C = 2 * M_PI * $r;
        $total = $salesCents + $expCents;
        if ($total <= 0) return [];
        $s = $salesCents / $total;
        $e = $expCents / $total;
        if ($s > 0 && $s < $minShare) { $s = $minShare; $e = 1 - $s; }
        if ($e > 0 && $e < $minShare) { $e = $minShare; $s = 1 - $e; }
        $both = $salesCents > 0 && $expCents > 0;
        $arcs = [];
        $offset = 0.0;
        foreach (['sale' => $s, 'expense' => $e] as $type => $share) {
            if ($share <= 0) continue;
            $len = $C * $share;
            $dash = max(0.0, $len - ($both ? $gap : 0));
            $off = round(-$offset, 2);
            if ($off == 0) $off = 0.0; // never serialize -0
            $arcs[] = ['type' => $type, 'dash' => round($dash, 2), 'rest' => round($C - $dash, 2), 'offset' => $off];
            $offset += $len;
        }
        return $arcs;
    }
}

/* -------------------------------------------------------------- schema */

if (!function_exists('vayuma_ledger_ensure_columns')) {
    /** Runtime column adds (mirrors staging/sql/08_ledger_money_columns_REVIEW.sql). */
    function vayuma_ledger_ensure_columns($conn): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        $adds = [
            'farm_expenses' => [
                'client_uuid' => 'CHAR(36) NULL',
                'deleted_at' => 'DATETIME NULL',
                'payment_method' => 'VARCHAR(12) NULL',
            ],
            'farm_sales' => [
                'client_uuid' => 'CHAR(36) NULL',
                'deleted_at' => 'DATETIME NULL',
                'payment_method' => 'VARCHAR(12) NULL',
                'buyer' => 'VARCHAR(120) NULL',
            ],
        ];
        foreach ($adds as $table => $cols) {
            try {
                foreach ($cols as $col => $def) {
                    $check = $conn->query("SHOW COLUMNS FROM {$table} LIKE '{$col}'");
                    if ($check && $check->num_rows === 0) {
                        $conn->query("ALTER TABLE {$table} ADD COLUMN {$col} {$def}");
                    }
                    if ($check) $check->free();
                }
            } catch (Throwable $e) {
                error_log('VAYUMA ledger columns unavailable: ' . substr($e->getMessage(), 0, 120));
            }
        }
    }
}

if (!function_exists('vayuma_ledger_deleted_filter')) {
    /** Deleted filter that survives a pre-migration schema. */
    function vayuma_ledger_deleted_filter($conn, string $alias = ''): string
    {
        $a = $alias === '' ? '' : $alias . '.';
        try {
            $check = $conn->query("SHOW COLUMNS FROM farm_expenses LIKE 'deleted_at'");
            $has = $check && $check->num_rows > 0;
            if ($check) $check->free();
            return $has ? " AND {$a}deleted_at IS NULL" : '';
        } catch (Throwable $e) {
            return '';
        }
    }
}

/* ------------------------------------------------------------- summary */

if (!function_exists('vayuma_ledger_summary')) {
    /**
     * Single source of truth for every money figure (spec §2.1).
     * Returns amounts as strings ("18500.00") plus integer cents.
     * Periods: 'all' | 'month' (Africa/Nairobi month start) | 'season'
     * (earliest active-crop planting_date; resolved to 'all' when none).
     */
    function vayuma_ledger_summary($conn, int $userId, ?int $farmId = null, string $period = 'all'): array
    {
        vayuma_ledger_ensure_columns($conn);
        if (!function_exists('vayuma_sale_ensure_tables')) require_once __DIR__ . '/farm_sales.php';
        vayuma_sale_ensure_tables($conn);

        $tz = new DateTimeZone('Africa/Nairobi');
        $now = new DateTimeImmutable('now', $tz);
        $period = in_array($period, ['all', 'month', 'season'], true) ? $period : 'all';
        $from = null;
        if ($period === 'month') {
            $from = $now->modify('first day of this month')->format('Y-m-d');
        } elseif ($period === 'season') {
            $from = null;
            try {
                $sql = 'SELECT MIN(planting_date) AS d FROM farm_crops WHERE user_id=? AND planting_date IS NOT NULL';
                $types = 'i';
                $params = [$userId];
                if ($farmId !== null) { $sql .= ' AND farm_id=?'; $types .= 'i'; $params[] = $farmId; }
                $sql .= " AND (harvest_date IS NULL OR harvest_date >= ?)";
                $types .= 's';
                $params[] = $now->format('Y-m-d');
                $stmt = $conn->prepare($sql);
                if ($stmt) {
                    $stmt->bind_param($types, ...$params);
                    $stmt->execute();
                    $row = $stmt->get_result()->fetch_assoc();
                    $stmt->close();
                    if (!empty($row['d'])) $from = (string)$row['d'];
                }
            } catch (Throwable $e) {
                $from = null; // no season data -> resolve to all-time below
            }
            if ($from === null) $period = 'all';
        }

        $where = ' user_id=?';
        $types = 'i';
        $params = [$userId];
        if ($farmId !== null) { $where .= ' AND farm_id=?'; $types .= 'i'; $params[] = $farmId; }
        $delExp = vayuma_ledger_deleted_filter($conn, 'e');
        $delSale = vayuma_ledger_deleted_filter($conn, 's');

        $dateExp = '';
        $dateSale = '';
        if ($from !== null) {
            $dateExp = ' AND e.expense_date >= ?';
            $dateSale = ' AND s.sale_date >= ?';
            $types .= 's';
            $params[] = $from;
            $typesE = $types;
        }
        $typesE = $types;

        $out = [
            'available' => true,
            'error_code' => null,
            'period' => $period,
            'currency' => 'KES',
            'as_of' => $now->format('c'),
            'sales' => ['total' => '0.00', 'count' => 0, 'cents' => 0],
            'expenses' => ['total' => '0.00', 'count' => 0, 'cents' => 0],
            'net' => '0.00',
            'net_cents' => 0,
            'recovery_pct' => 0,
            'by_category' => [],
            'pending' => ['count' => 0, 'sales' => '0.00', 'expenses' => '0.00'],
            'season_from' => $from,
        ];

        try {
            $sql = 'SELECT CAST(ROUND(COALESCE(SUM(e.amount),0)*100) AS SIGNED) AS cents, COUNT(e.id) AS cnt'
                . ' FROM farm_expenses e WHERE ' . ltrim($where) . $dateExp . $delExp;
            $stmt = $conn->prepare($sql);
            if (!$stmt) throw new RuntimeException('ledger expense summary prepare failed');
            $stmt->bind_param($typesE, ...$params);
            if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('ledger expense summary query failed'); }
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $out['expenses']['cents'] = (int)($row['cents'] ?? 0);
            $out['expenses']['count'] = (int)($row['cnt'] ?? 0);

            $sql = 'SELECT CAST(ROUND(COALESCE(SUM(s.amount),0)*100) AS SIGNED) AS cents, COUNT(s.id) AS cnt'
                . ' FROM farm_sales s WHERE ' . ltrim($where) . $dateSale . $delSale;
            $stmt = $conn->prepare($sql);
            if (!$stmt) throw new RuntimeException('ledger sales summary prepare failed');
            $stmt->bind_param($typesE, ...$params);
            if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('ledger sales summary query failed'); }
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $out['sales']['cents'] = (int)($row['cents'] ?? 0);
            $out['sales']['count'] = (int)($row['cnt'] ?? 0);

            // Where expenses went (top categories, honest percentages).
            $sql = 'SELECT e.expense_category AS category, CAST(ROUND(COALESCE(SUM(e.amount),0)*100) AS SIGNED) AS cents'
                . ' FROM farm_expenses e WHERE ' . ltrim($where) . $dateExp . $delExp
                . ' GROUP BY e.expense_category ORDER BY cents DESC LIMIT 8';
            $stmt = $conn->prepare($sql);
            if (!$stmt) throw new RuntimeException('ledger category summary prepare failed');
            $stmt->bind_param($typesE, ...$params);
            if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('ledger category summary query failed'); }
            $res = $stmt->get_result();
            while ($res && ($r = $res->fetch_assoc())) {
                $c = (int)($r['cents'] ?? 0);
                $out['by_category'][] = [
                    'category' => (string)($r['category'] ?? 'other'),
                    'total' => number_format($c / 100, 2, '.', ''),
                    'cents' => $c,
                    'pct' => $out['expenses']['cents'] > 0 ? (int)round($c / $out['expenses']['cents'] * 100) : 0,
                ];
            }
            $stmt->close();
        } catch (Throwable $e) {
            $out['available'] = false;
            $out['error_code'] = 'ledger_summary_unavailable';
            error_log('VAYUMA ledger summary query failed: ' . get_class($e));
        }

        $expC = $out['expenses']['cents'];
        $saleC = $out['sales']['cents'];
        $netC = $saleC - $expC;
        $out['expenses']['total'] = number_format($expC / 100, 2, '.', '');
        $out['sales']['total'] = number_format($saleC / 100, 2, '.', '');
        $out['net'] = number_format($netC / 100, 2, '.', '');
        $out['net_cents'] = $netC;
        $out['recovery_pct'] = $expC <= 0 ? 100 : ($saleC >= $expC ? 100 : (int)round($saleC / $expC * 100));
        $out['etag'] = 'w/"' . md5($out['period'] . '|' . $saleC . '|' . $expC . '|' . $out['sales']['count'] . '|' . $out['expenses']['count']) . '"';
        return $out;
    }
}

/* ------------------------------------------------------------- filters */

if (!function_exists('vayuma_ledger_filter_where')) {
    /** Shared WHERE builder for entry lists and filtered totals (TiDB-safe). */
    function vayuma_ledger_filter_where(string $alias, string $typeVal, array $filters, int $userId, ?int $farmId, string $deleted): array
    {
        $where = " {$alias}.user_id=?";
        $types = 'i';
        $params = [$userId];
        if ($farmId !== null) { $where .= " AND {$alias}.farm_id=?"; $types .= 'i'; $params[] = $farmId; }
        $type = (string)($filters['type'] ?? '');
        $category = (string)($filters['category'] ?? '');
        $q = trim((string)($filters['q'] ?? ''));
        $cropId = (int)($filters['crop_id'] ?? 0);
        $from = (string)($filters['from'] ?? '');
        $to = (string)($filters['to'] ?? '');
        if ($type !== '' && $type !== $typeVal) return [null, '', []];
        if ($typeVal === 'expense' && $category !== '') {
            $where .= " AND {$alias}.expense_category=?";
            $types .= 's';
            $params[] = $category;
        }
        if ($typeVal === 'sale' && $category !== '' && $type === 'sale') {
            $where .= " AND {$alias}.sale_category=?";
            $types .= 's';
            $params[] = $category;
        }
        if ($cropId > 0) { $where .= " AND {$alias}.crop_id=?"; $types .= 'i'; $params[] = $cropId; }
        $nameCol = $typeVal === 'sale' ? 'sale_name' : 'expense_name';
        $dateCol = $typeVal === 'sale' ? 'sale_date' : 'expense_date';
        if ($q !== '') {
            $like = '%' . $q . '%';
            $where .= " AND ({$alias}.{$nameCol} LIKE ? OR {$alias}.notes LIKE ?)";
            $types .= 'ss';
            $params[] = $like;
            $params[] = $like;
        }
        if ($from !== '') { $where .= " AND {$alias}.{$dateCol} >= ?"; $types .= 's'; $params[] = $from; }
        if ($to !== '') { $where .= " AND {$alias}.{$dateCol} <= ?"; $types .= 's'; $params[] = $to; }
        $where .= $deleted;
        return [$where, $types, $params];
    }
}

if (!function_exists('vayuma_ledger_filtered_totals')) {
    /** Totals under the active filters (spec §6.5) — one query per table. */
    function vayuma_ledger_filtered_totals($conn, int $userId, ?int $farmId, array $filters): array
    {
        vayuma_ledger_ensure_columns($conn);
        if (!function_exists('vayuma_sale_ensure_tables')) require_once __DIR__ . '/farm_sales.php';
        vayuma_sale_ensure_tables($conn);
        $tot = ['sales_cents' => 0, 'expenses_cents' => 0, 'count' => 0];
        foreach ([['farm_expenses', 'e', 'expense', vayuma_ledger_deleted_filter($conn, 'e'), 'expenses_cents'],
                  ['farm_sales', 's', 'sale', vayuma_ledger_deleted_filter($conn, 's'), 'sales_cents']] as [$table, $alias, $typeVal, $del, $key]) {
            [$where, $types, $params] = vayuma_ledger_filter_where($alias, $typeVal, $filters, $userId, $farmId, $del);
            if ($where === null) continue;
            try {
                $sql = "SELECT CAST(ROUND(COALESCE(SUM({$alias}.amount),0)*100) AS SIGNED) AS cents, COUNT({$alias}.id) AS cnt FROM {$table} {$alias} WHERE " . ltrim($where);
                $stmt = $conn->prepare($sql);
                if (!$stmt) continue;
                $stmt->bind_param($types, ...$params);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                $tot[$key] = (int)($row['cents'] ?? 0);
                $tot['count'] += (int)($row['cnt'] ?? 0);
            } catch (Throwable $e) {
                // soft
            }
        }
        return $tot;
    }
}

/* --------------------------------------------------------------- gauge */

if (!function_exists('vayuma_ledger_gauge_markup')) {
    /**
     * The one gauge renderer (spec §3.3) — dashboard card, breakdown sheet
     * and ledger page all render through this function so they can never
     * disagree. $asButton wraps it as the tappable breakdown opener.
     */
    function vayuma_ledger_gauge_markup(array $sum, int $size = 132, bool $asButton = true, string $lang = 'en'): string
    {
        $h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $salesC = (int)($sum['sales']['cents'] ?? 0);
        $expC = (int)($sum['expenses']['cents'] ?? 0);
        $netC = (int)($sum['net_cents'] ?? ($salesC - $expC));
        $state = vayuma_ledger_net_state($salesC, $expC);
        $stateWord = ['none' => $lang === 'sw' ? 'Hakuna rekodi' : 'No records yet',
            'profit' => $lang === 'sw' ? 'Faida' : 'Profit',
            'loss' => $lang === 'sw' ? 'Hasara' : 'Loss',
            'even' => $lang === 'sw' ? 'Sawa' : 'Even'][$state];
        $netText = $state === 'none' ? '0' : vayuma_ledger_kes_short($netC);
        $netColor = $state === 'loss' ? 'var(--danger-text, #FCA5A5)' : ($state === 'profit' ? 'var(--emerald, #10B981)' : ($state === 'none' ? 'var(--text-2, #9BB5AA)' : 'var(--text-1, #F3F7F5)'));
        $arcs = vayuma_ledger_gauge_arcs($salesC, $expC);
        $arcsHtml = '';
        foreach ($arcs as $arc) {
            $stroke = $arc['type'] === 'sale' ? '#10B981' : '#F59E0B';
            $arcsHtml .= '<circle class="seg seg--' . $arc['type'] . '" cx="70" cy="70" r="52" stroke="' . $stroke . '" stroke-dasharray="' . $h($arc['dash']) . ' ' . $h($arc['rest']) . '" stroke-dashoffset="' . $h($arc['offset']) . '"/>';
        }
        $desc = sprintf(
            $lang === 'sw' ? 'Mauzo KES %s. Gharama KES %s. Salio %s KES %s.' : 'Sales KES %s. Expenses KES %s. Net %s KES %s.',
            number_format($salesC / 100, 0, '.', ','), number_format($expC / 100, 0, '.', ','),
            $stateWord, number_format(abs($netC) / 100, 0, '.', ',')
        );
        $title = $lang === 'sw' ? 'Fedha zilizoingia na zilizotoka' : 'Money in and out';
        $sizeClass = $size !== 132 ? ' gauge--' . (int)$size : '';
        $svg = '<svg viewBox="0 0 140 140" width="' . (int)$size . '" height="' . (int)$size . '" role="img" aria-labelledby="gauge-title gauge-desc" focusable="false">'
            . '<title id="gauge-title">' . $h($title) . '</title>'
            . '<desc id="gauge-desc">' . $h($desc) . '</desc>'
            . '<circle cx="70" cy="70" r="52" fill="none" stroke="#1E4235" stroke-width="14"/>'
            . '<g transform="rotate(-90 70 70)" fill="none" stroke-width="14" stroke-linecap="butt">' . $arcsHtml . '</g></svg>';
        $centre = '<span class="gauge__center" aria-hidden="true">'
            . '<span class="gauge__cur">KES</span>'
            . '<span class="gauge__net tabs ' . vayuma_ledger_centre_class($netC) . '" data-net style="color:' . $netColor . '">' . $h($netText) . '</span>'
            . '<span class="gauge__state" data-state>' . $h($stateWord) . '</span></span>';
        if ($asButton) {
            return '<button type="button" class="gauge gauge--btn' . $sizeClass . '" data-money-gauge aria-haspopup="dialog" aria-controls="money-breakdown" aria-describedby="gauge-desc">'
                . $svg . $centre . '</button>';
        }
        return '<div class="gauge' . $sizeClass . '" data-money-gauge-static>' . $svg . $centre . '</div>';
    }
}

/* ------------------------------------------------------------- entries */

if (!function_exists('vayuma_ledger_entries')) {
    /**
     * Unified ledger rows (farm_expenses + farm_sales), newest first.
     * Filters: type, category, crop_id, q (name/notes), from/to dates.
     * Cursor = "<occurred_on>|<type>|<id>" (no OFFSET — TiDB/MySQL safe).
     */
    function vayuma_ledger_entries($conn, int $userId, ?int $farmId = null, array $filters = [], ?string $cursor = null, int $limit = 30): array
    {
        vayuma_ledger_ensure_columns($conn);
        if (!function_exists('vayuma_sale_ensure_tables')) require_once __DIR__ . '/farm_sales.php';
        vayuma_sale_ensure_tables($conn);
        $limit = max(1, min(60, $limit));
        $delExp = vayuma_ledger_deleted_filter($conn, 'e');
        $delSale = vayuma_ledger_deleted_filter($conn, 's');

        $type = (string)($filters['type'] ?? '');
        $category = (string)($filters['category'] ?? '');
        $q = trim((string)($filters['q'] ?? ''));
        $cropId = (int)($filters['crop_id'] ?? 0);
        $from = (string)($filters['from'] ?? '');
        $to = (string)($filters['to'] ?? '');

        $build = static function (string $table, string $alias, string $typeVal, string $del, array $base) use ($type, $category, $q, $cropId, $from, $to, $userId, $farmId): array {
            $where = " {$alias}.user_id=?";
            $types = 'i';
            $params = [$userId];
            if ($farmId !== null) { $where .= " AND {$alias}.farm_id=?"; $types .= 'i'; $params[] = $farmId; }
            if ($type !== '' && $type !== $typeVal) return [null, '', ''];
            if ($typeVal === 'expense' && $category !== '' && $type === 'expense') {
                $where .= " AND {$alias}.expense_category=?";
                $types .= 's';
                $params[] = $category;
            }
            if ($cropId > 0) { $where .= " AND {$alias}.crop_id=?"; $types .= 'i'; $params[] = $cropId; }
            if ($q !== '') {
                $like = '%' . $q . '%';
                $where .= " AND ({$alias}.{$base['name']} LIKE ? OR {$alias}.notes LIKE ?)";
                $types .= 'ss';
                $params[] = $like;
                $params[] = $like;
            }
            if ($from !== '') { $where .= " AND {$alias}.{$base['date']} >= ?"; $types .= 's'; $params[] = $from; }
            if ($to !== '') { $where .= " AND {$alias}.{$base['date']} <= ?"; $types .= 's'; $params[] = $to; }
            $where .= $del;
            $sql = "SELECT '{$typeVal}' AS type, {$alias}.id AS id, {$alias}.{$base['date']} AS occurred_on,"
                . " {$alias}.{$base['cat']} AS category, {$alias}.{$base['name']} AS name,"
                . " CAST(ROUND({$alias}.amount*100) AS SIGNED) AS cents, {$alias}.currency AS currency,"
                . " {$alias}.notes AS notes, {$alias}.crop_id AS crop_id, {$alias}.client_uuid AS client_uuid,"
                . " {$alias}.payment_method AS payment_method"
                . ($base['extra'] ?? '')
                . " FROM {$table} {$alias} WHERE" . $where;
            return [$sql, $types, $params];
        };

        [$sqlE, $tE, $pE] = $build('farm_expenses', 'e', 'expense', $delExp, ['date' => 'expense_date', 'cat' => 'expense_category', 'name' => 'expense_name']);
        [$sqlS, $tS, $pS] = $build('farm_sales', 's', 'sale', $delSale, ['date' => 'sale_date', 'cat' => 'sale_category', 'name' => 'sale_name', 'extra' => ', s.quantity AS quantity, s.quantity_unit AS quantity_unit, s.buyer AS buyer']);

        $parts = [];
        $typesAll = '';
        $paramsAll = [];
        if ($sqlE !== null) { $parts[] = $sqlE; $typesAll .= $tE; array_push($paramsAll, ...$pE); }
        if ($sqlS !== null) { $parts[] = $sqlS; $typesAll .= $tS; array_push($paramsAll, ...$pS); }
        if (!$parts) return ['items' => [], 'next_cursor' => null];

        $union = implode(' UNION ALL ', array_map(static fn($p) => "({$p})", $parts));

        // cursor: occurred_on|type|id  (newest first)
        $cursorSql = '';
        if ($cursor !== null && $cursor !== '') {
            $bits = explode('|', $cursor);
            if (count($bits) === 3) {
                $cursorSql = ' HAVING (occurred_on < ? OR (occurred_on = ? AND (type < ? OR (type = ? AND id < ?))))';
                $typesAll .= 'ssssi';
                array_push($paramsAll, $bits[0], $bits[0], $bits[1], $bits[1], (int)$bits[2]);
            }
        }
        $sql = "SELECT * FROM ({$union}) u" . $cursorSql . " ORDER BY occurred_on DESC, type DESC, id DESC LIMIT " . (int)($limit + 1);
        $items = [];
        $next = null;
        try {
            $stmt = $conn->prepare($sql);
            if ($stmt) {
                if ($typesAll !== '') $stmt->bind_param($typesAll, ...$paramsAll);
                $stmt->execute();
                $res = $stmt->get_result();
                while ($row = $res->fetch_assoc()) $items[] = $row;
                $stmt->close();
            }
        } catch (Throwable $e) {
            error_log('VAYUMA ledger entries skipped: ' . substr($e->getMessage(), 0, 140));
        }
        if (count($items) > $limit) {
            $items = array_slice($items, 0, $limit);
            $last = $items[count($items) - 1];
            $next = $last['occurred_on'] . '|' . $last['type'] . '|' . $last['id'];
        }
        foreach ($items as &$it) {
            $it['cents'] = (int)($it['cents'] ?? 0);
            $it['amount'] = number_format(((int)($it['cents'] ?? 0)) / 100, 2, '.', '');
        }
        unset($it);
        return ['items' => $items, 'next_cursor' => $next];
    }
}

/* ------------------------------------------------------------ mutations */

if (!function_exists('vayuma_ledger_find_by_uuid')) {
    /** Idempotent add: an entry with this client_uuid already exists. */
    function vayuma_ledger_find_by_uuid($conn, int $userId, string $uuid): ?array
    {
        if ($uuid === '') return null;
        vayuma_ledger_ensure_columns($conn);
        foreach (['farm_expenses' => 'expense', 'farm_sales' => 'sale'] as $table => $typeVal) {
            try {
                $stmt = $conn->prepare("SELECT id FROM {$table} WHERE user_id=? AND client_uuid=? LIMIT 1");
                if (!$stmt) continue;
                $stmt->bind_param('is', $userId, $uuid);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ($row) return ['type' => $typeVal, 'id' => (int)$row['id']];
            } catch (Throwable $e) {
                // pre-migration schema — treat as no match
            }
        }
        return null;
    }
}

if (!function_exists('vayuma_ledger_set_client_uuid')) {
    function vayuma_ledger_set_client_uuid($conn, string $table, int $id, int $userId, string $uuid): void
    {
        if ($uuid === '') return;
        try {
            $stmt = $conn->prepare("UPDATE {$table} SET client_uuid=? WHERE id=? AND user_id=?");
            if ($stmt) {
                $stmt->bind_param('sii', $uuid, $id, $userId);
                $stmt->execute();
                $stmt->close();
            }
        } catch (Throwable $e) {
            // pre-migration schema — idempotency still guarded by vayuma_idempotency_begin
        }
    }
}

if (!function_exists('vayuma_ledger_soft_delete')) {
    function vayuma_ledger_soft_delete($conn, string $type, int $id, int $userId): bool
    {
        vayuma_ledger_ensure_columns($conn);
        $table = $type === 'sale' ? 'farm_sales' : 'farm_expenses';
        try {
            $stmt = $conn->prepare("UPDATE {$table} SET deleted_at=NOW() WHERE id=? AND user_id=?");
            if (!$stmt) return false;
            $stmt->bind_param('ii', $id, $userId);
            $ok = $stmt->execute() && $stmt->affected_rows > 0;
            $stmt->close();
            return $ok;
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('vayuma_ledger_restore')) {
    function vayuma_ledger_restore($conn, string $type, int $id, int $userId): bool
    {
        vayuma_ledger_ensure_columns($conn);
        $table = $type === 'sale' ? 'farm_sales' : 'farm_expenses';
        try {
            $stmt = $conn->prepare("UPDATE {$table} SET deleted_at=NULL WHERE id=? AND user_id=?");
            if (!$stmt) return false;
            $stmt->bind_param('ii', $id, $userId);
            $ok = $stmt->execute() && $stmt->affected_rows > 0;
            $stmt->close();
            return $ok;
        } catch (Throwable $e) {
            return false;
        }
    }
}
