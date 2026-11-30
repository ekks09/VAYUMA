<?php
/**
 * VAYUMA — Role intelligence cards (Phase 7 UX tranche 4).
 *
 * Real-data cards for marketplace-facing roles (buyer, consumer, retailer,
 * agribusiness, input supplier, manufacturer, warehouse provider). Deterministic
 * only — no LLM, no network. Market pulse is an aggregate over real orders and
 * listings (no member identities); the personal rows are always user-scoped.
 * Any fault degrades to an empty card — dashboards never break.
 */
require_once __DIR__ . '/../includes/escape.php';
require_once __DIR__ . '/../includes/language.php';

const VAYUMA_MARKET_PULSE_LIMIT = 5;
const VAYUMA_MARKET_PULSE_MIN_DEMAND = 2;

/** Aggregate marketplace demand (real orders, last 30 days) + live supply. */
function vayuma_market_pulse(mysqli $conn, int $limit = VAYUMA_MARKET_PULSE_LIMIT): array
{
    try {
        $stmt = $conn->prepare(
            'SELECT pl.produce_name,
                    COUNT(DISTINCT o.id) AS requests_30d,
                    (SELECT COUNT(*) FROM produce_listings al
                      WHERE al.produce_name = pl.produce_name AND al.status = \'available\') AS active_listings
             FROM orders o INNER JOIN produce_listings pl ON pl.id = o.produce_listing_id
             WHERE o.status IN (\'pending\',\'accepted\',\'completed\')
               AND o.created_at > (NOW() - INTERVAL 30 DAY)
             GROUP BY pl.produce_name
             HAVING requests_30d >= ' . VAYUMA_MARKET_PULSE_MIN_DEMAND . '
             ORDER BY requests_30d DESC, active_listings ASC
             LIMIT ' . (int)$limit
        );
        if (!$stmt) return [];
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    } catch (Throwable $e) {
        error_log('Market pulse unavailable: ' . $e->getMessage());
        return [];
    }
}

/** This member's own order pipeline (user-scoped). */
function vayuma_member_order_summary(mysqli $conn, int $userId): array
{
    try {
        $stmt = $conn->prepare('SELECT status, COUNT(*) AS n FROM orders WHERE buyer_id = ? GROUP BY status');
        if (!$stmt) return [];
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $summary = [];
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $summary[(string)$row['status']] = (int)$row['n'];
        }
        $stmt->close();
        return $summary;
    } catch (Throwable $e) {
        error_log('Order summary unavailable: ' . $e->getMessage());
        return [];
    }
}

function vayuma_saved_items_count(mysqli $conn, int $userId): int
{
    try {
        $stmt = $conn->prepare('SELECT COUNT(*) AS n FROM saved_items WHERE user_id = ?');
        if (!$stmt) return 0;
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $n = (int)($stmt->get_result()->fetch_assoc()['n'] ?? 0);
        $stmt->close();
        return $n;
    } catch (Throwable $e) {
        error_log('Saved items count unavailable: ' . $e->getMessage());
        return 0;
    }
}

/** Rendered card for buyer-type dashboards. Empty string when nothing is available. */
function vayuma_market_pulse_render(mysqli $conn, int $userId): string
{
    $pulse = vayuma_market_pulse($conn);
    $summary = $userId > 0 ? vayuma_member_order_summary($conn, $userId) : [];
    $saved = $userId > 0 ? vayuma_saved_items_count($conn, $userId) : 0;
    if (!$pulse && !$summary) return '';

    $html = '<section class="va-card va-card--p va-mb-6" aria-labelledby="va-pulse-title">';
    $html .= '<h2 id="va-pulse-title" class="va-section--title" style="font-size:1.05rem;">Market pulse — real marketplace demand</h2>';
    $html .= '<p class="va-text-sm va-text-muted" style="margin:0 0 10px;">Produce buyers are requesting across VAYUMA right now (orders of the last 30 days, all members, aggregate only).</p>';
    if ($pulse) {
        $html .= '<div class="va-table-scroll" tabindex="0" role="region" aria-label="Market pulse, scroll horizontally"><table class="va-table"><thead><tr><th>Produce</th><th>Requests (30 days)</th><th>Live listings</th></tr></thead><tbody>';
        foreach ($pulse as $row) {
            $html .= '<tr><td><strong>' . h((string)$row['produce_name']) . '</strong></td><td>' . (int)$row['requests_30d'] . '</td><td>' . (int)$row['active_listings'] . '</td></tr>';
        }
        $html .= '</tbody></table></div>';
        $html .= '<p class="va-text-xs va-text-muted" style="margin:6px 0 0;">Counts come from real orders on the marketplace — never estimated.</p>';
    } else {
        $html .= '<p class="va-text-sm va-text-muted" style="margin:0 0 10px;">Not enough marketplace activity yet to show demand trends — this card fills in as real orders arrive.</p>';
    }
    if ($summary) {
        $parts = [];
        foreach (['pending' => 'awaiting response', 'accepted' => 'accepted', 'completed' => 'completed', 'rejected' => 'rejected', 'cancelled' => 'cancelled'] as $statusKey => $statusLabel) {
            if (($summary[$statusKey] ?? 0) > 0) $parts[] = (int)$summary[$statusKey] . ' ' . $statusLabel;
        }
        if ($parts) $html .= '<p class="va-text-sm" style="margin:8px 0 0;">Your requests: ' . h(implode(' · ', $parts)) . ($saved > 0 ? ' · ' . $saved . ' saved item' . ($saved === 1 ? '' : 's') : '') . '</p>';
    }
    $html .= '</section>';
    return $html;
}
