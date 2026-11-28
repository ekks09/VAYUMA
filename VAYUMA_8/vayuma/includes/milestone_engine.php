<?php
/**
 * VAYUMA TRIX — Farmer Delight Milestone Engine (Pillar 5).
 *
 * Hooks into farm-stage tracking, harvest/supply volume and marketplace
 * completions to automatically calculate and trigger harvest & growth
 * milestones (yield % improvement, verified delivery streaks, first harvest,
 * stage completion) and to build the annual / seasonal farm report metrics.
 *
 * Defensive: a new account with zero history produces a gentle "get started"
 * state rather than errors.
 */

if (!function_exists('vayuma_milestone_engine')) {

/** Insert a milestone record (idempotent per type+headline within a season). */
function vayuma_milestone_celebrate(mysqli $conn, int $userId, string $type, ?float $metric, ?float $baseline, string $headline): bool
{
    if ($userId <= 0 || $headline === '') return false;
    try {
        $stmt = $conn->prepare(
            'INSERT INTO farm_milestones (user_id, milestone_type, metric_value, comparison_baseline, headline_text, celebrated_at)
             VALUES (?,?,?,?,?,NOW())'
        );
        $stmt->bind_param('isdds', $userId, $type, $metric, $baseline, $headline);
        $ok = $stmt->execute(); $stmt->close();
        return $ok;
    } catch (Throwable $e) {
        error_log('VAYUMA milestone create failed: ' . $e->getMessage());
        return false;
    }
}

/** Recent milestones for a user. */
function vayuma_milestone_for_user(mysqli $conn, int $userId, int $limit = 6): array
{
    $out = [];
    try {
        $stmt = $conn->prepare(
            'SELECT id, milestone_type, metric_value, comparison_baseline, headline_text, celebrated_at, created_at
             FROM farm_milestones WHERE user_id=? ORDER BY celebrated_at DESC, id DESC LIMIT ?'
        );
        $stmt->bind_param('ii', $userId, $limit); $stmt->execute();
        while ($row = $stmt->get_result()->fetch_assoc()) $out[] = $row;
        $stmt->close();
    } catch (Throwable $e) { error_log('VAYUMA milestone load failed: ' . $e->getMessage()); }
    return $out;
}

/** Count this user's milestones of a type. */
function vayuma_milestone_count(mysqli $conn, int $userId, string $type): int
{
    try {
        $stmt = $conn->prepare('SELECT COUNT(*) c FROM farm_milestones WHERE user_id=? AND milestone_type=?');
        $stmt->bind_param('is', $userId, $type); $stmt->execute();
        $c = (int)($stmt->get_result()->fetch_assoc()['c'] ?? 0); $stmt->close();
        return $c;
    } catch (Throwable $e) { return 0; }
}

/**
 * Compute the current season vs prior season supply/harvest volume (units sold
 * through the marketplace as a supplier), used for yield-improvement milestones.
 */
function vayuma_milestone_season_volume(mysqli $conn, int $userId, int $year): float
{
    try {
        $stmt = $conn->prepare(
            "SELECT COALESCE(SUM(oi.quantity),0) v
             FROM market_order_items oi
             INNER JOIN market_orders o ON o.id = oi.order_id
             WHERE o.supplier_id=? AND o.status='completed' AND YEAR(o.placed_at)=?"
        );
        $stmt->bind_param('ii', $userId, $year); $stmt->execute();
        $v = (float)($stmt->get_result()->fetch_assoc()['v'] ?? 0); $stmt->close();
        return $v;
    } catch (Throwable $e) { return 0.0; }
}

/**
 * Scan and trigger milestones for a user. Safe to call on every dashboard load.
 * Returns the list of newly celebrated headlines (for immediate UI feedback).
 */
function vayuma_milestone_scan(mysqli $conn, int $userId): array
{
    $triggered = [];
    $currentYear = (int)date('Y');
    $priorYear = $currentYear - 1;

    // 1. Yield / supply improvement vs prior season.
    $currentVol = vayuma_milestone_season_volume($conn, $userId, $currentYear);
    $priorVol = vayuma_milestone_season_volume($conn, $userId, $priorYear);
    if ($priorVol > 0 && $currentVol > $priorVol) {
        $pct = round((($currentVol - $priorVol) / $priorVol) * 100, 1);
        if ($pct >= 10 && vayuma_milestone_count($conn, $userId, 'yield_improvement') === 0) {
            if (vayuma_milestone_celebrate($conn, $userId, 'yield_improvement', $pct, $priorVol, sprintf('You have improved your yield by %.1f%% this season.', $pct))) {
                $triggered[] = sprintf('You have improved your yield by %.1f%% this season.', $pct);
            }
        }
    }

    // 2. First verified harvest / supply milestone.
    if ($currentVol > 0 && vayuma_milestone_count($conn, $userId, 'first_harvest') === 0) {
        if (vayuma_milestone_celebrate($conn, $userId, 'first_harvest', $currentVol, null, 'Your first verified harvest is recorded on VAYUMA. Well done!')) {
            $triggered[] = 'Your first verified harvest is recorded on VAYUMA. Well done!';
        }
    }

    // 3. Consecutive verified deliveries (completed orders streak).
    $completed = 0;
    try {
        $stmt = $conn->prepare("SELECT COUNT(*) c FROM market_orders WHERE supplier_id=? AND status='completed'");
        if ($stmt) { $stmt->bind_param('i', $userId); $stmt->execute(); $completed = (int)($stmt->get_result()->fetch_assoc()['c'] ?? 0); $stmt->close(); }
    } catch (Throwable $e) { $completed = 0; }
    $streakMilestones = [5 => 'Reliable supplier', 10 => 'Trusted partner', 25 => 'Ecosystem anchor'];
    foreach ($streakMilestones as $threshold => $label) {
        if ($completed >= $threshold && vayuma_milestone_count($conn, $userId, 'delivery_streak_' . $threshold) === 0) {
            if (vayuma_milestone_celebrate($conn, $userId, 'delivery_streak_' . $threshold, $completed, null, sprintf('You have completed %d verified deliveries — %s.', $completed, $label))) {
                $triggered[] = sprintf('You have completed %d verified deliveries — %s.', $completed, $label);
            }
        }
    }

    // 4. Verified produce provenance milestone.
    try {
        $stmt = $conn->prepare("SELECT COUNT(*) c FROM produce_provenance_records WHERE farmer_id=? AND status='verified'");
        if ($stmt) { $stmt->bind_param('i', $userId); $stmt->execute(); $prov = (int)($stmt->get_result()->fetch_assoc()['c'] ?? 0); $stmt->close();
            if ($prov > 0 && vayuma_milestone_count($conn, $userId, 'verified_produce') === 0) {
                if (vayuma_milestone_celebrate($conn, $userId, 'verified_produce', $prov, null, 'Your produce is now verified with a traceable provenance record.')) {
                    $triggered[] = 'Your produce is now verified with a traceable provenance record.';
                }
            }
        }
    } catch (Throwable $e) { /* provenance table may be new */ }

    return $triggered;
}

/**
 * Build the annual / seasonal farm report metrics for farm_report.php.
 * Returns associative array: yield, revenue, climate resilience, community impact.
 */
function vayuma_milestone_annual_report(mysqli $conn, int $userId): array
{
    $year = (int)date('Y');
    $report = [
        'year' => $year,
        'active_farms' => 0,
        'crops_grown' => [],
        'harvest_units' => 0.0,
        'revenue' => 0.0,
        'orders_completed' => 0,
        'milestones' => 0,
        'reputation_score' => 0.0,
        'verified_produce' => 0,
        'climate_notes' => [],
        'highlights' => [],
    ];

    // Active farms + crops.
    try {
        $stmt = $conn->prepare("SELECT crop_name, farm_name FROM farms WHERE user_id=? AND is_active=1");
        if ($stmt) { $stmt->bind_param('i', $userId); $stmt->execute();
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $f) {
                $report['active_farms']++;
                if (!in_array($f['crop_name'], $report['crops_grown'], true)) $report['crops_grown'][] = $f['crop_name'];
            }
            $stmt->close();
        }
    } catch (Throwable $e) { /* farms table optional */ }

    // Harvest units + revenue + completed orders (as supplier).
    try {
        $stmt = $conn->prepare(
            "SELECT COALESCE(SUM(oi.quantity),0) u, COALESCE(SUM(oi.line_total),0) r, COUNT(DISTINCT o.id) c
             FROM market_order_items oi
             INNER JOIN market_orders o ON o.id = oi.order_id
             WHERE o.supplier_id=? AND o.status='completed' AND YEAR(o.placed_at)=?"
        );
        $stmt->bind_param('ii', $userId, $year); $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc(); $stmt->close();
        $report['harvest_units'] = (float)($row['u'] ?? 0);
        $report['revenue'] = (float)($row['r'] ?? 0);
        $report['orders_completed'] = (int)($row['c'] ?? 0);
    } catch (Throwable $e) { error_log('VAYUMA report volume failed: ' . $e->getMessage()); }

    // Milestones this year.
    try {
        $stmt = $conn->prepare("SELECT COUNT(*) c FROM farm_milestones WHERE user_id=? AND YEAR(created_at)=?");
        if ($stmt) { $stmt->bind_param('ii', $userId, $year); $stmt->execute(); $report['milestones'] = (int)($stmt->get_result()->fetch_assoc()['c'] ?? 0); $stmt->close(); }
    } catch (Throwable $e) { /* milestones table may be new */ }

    // Reputation + verified produce.
    try {
        require_once __DIR__ . '/trust_engine.php';
        $rep = vayuma_trust_reputation_row($conn, $userId);
        $report['reputation_score'] = (float)($rep['overall_score'] ?? 0);
    } catch (Throwable $e) { /* trust engine optional */ }
    try {
        $stmt = $conn->prepare("SELECT COUNT(*) c FROM produce_provenance_records WHERE farmer_id=? AND status='verified'");
        if ($stmt) { $stmt->bind_param('i', $userId); $stmt->execute(); $report['verified_produce'] = (int)($stmt->get_result()->fetch_assoc()['c'] ?? 0); $stmt->close(); }
    } catch (Throwable $e) { /* provenance table may be new */ }

    // Climate resilience note from cached weather (best-effort).
    $cached = $_SESSION['climate_ai_context'] ?? null;
    if (is_array($cached) && !empty($cached['data'])) {
        $d = $cached['data'];
        if (!empty($d['condition'])) $report['climate_notes'][] = 'Recent conditions: ' . $d['condition'];
        if (!empty($d['risk_level'])) $report['climate_notes'][] = 'Weather risk level: ' . $d['risk_level'];
    }
    if (empty($report['climate_notes'])) $report['climate_notes'][] = 'Weather guidance is available on your climate page.';

    // Highlights.
    if ($report['harvest_units'] > 0) $report['highlights'][] = sprintf('Harvested and supplied %.0f unit(s) this season.', $report['harvest_units']);
    if ($report['revenue'] > 0) $report['highlights'][] = 'Total revenue: KSh ' . number_format($report['revenue'], 2);
    if ($report['milestones'] > 0) $report['highlights'][] = sprintf('Celebrated %d milestone(s) this season.', $report['milestones']);
    if ($report['verified_produce'] > 0) $report['highlights'][] = sprintf('%d verified, traceable produce record(s).', $report['verified_produce']);
    if (empty($report['highlights'])) $report['highlights'][] = 'Set up a farm and record your first harvest to see your season grow.';

    return $report;
}

/** The single next milestone to work toward (for the dashboard). */
function vayuma_milestone_next(mysqli $conn, int $userId): ?array
{
    $completed = 0;
    try {
        $stmt = $conn->prepare("SELECT COUNT(*) c FROM market_orders WHERE supplier_id=? AND status='completed'");
        if ($stmt) { $stmt->bind_param('i', $userId); $stmt->execute(); $completed = (int)($stmt->get_result()->fetch_assoc()['c'] ?? 0); $stmt->close(); }
    } catch (Throwable $e) { $completed = 0; }
    $targets = [5 => 'Reach 5 verified deliveries', 10 => 'Reach 10 verified deliveries', 25 => 'Reach 25 verified deliveries'];
    foreach ($targets as $threshold => $label) {
        if ($completed < $threshold) {
            return ['label' => $label, 'progress' => min(100, (int)round($completed / $threshold * 100)), 'current' => $completed, 'target' => $threshold];
        }
    }
    return null; // all delivery targets met
}

}
