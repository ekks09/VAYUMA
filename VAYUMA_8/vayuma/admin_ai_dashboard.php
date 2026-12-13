<?php
/**
 * VAYUMA — AI reliability & cost dashboard (Phase 7, Milestone 7.1).
 * Authorised administrators only (VAYUMA_ADMIN_USER_IDS allow-list).
 * Aggregate metrics ONLY — no per-member records, no prompt/response bodies
 * (ai_request_log stores metadata by design). Every metric distinguishes
 * "unavailable" (migration not applied / query failed) from a real zero.
 */
session_start();
require_once __DIR__ . '/includes/escape.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/admin.php';
require_once __DIR__ . '/includes/account_admin.php';
require_once __DIR__ . '/includes/csrf.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['logged_in'] ?? false) !== true || !(is_vayuma_admin((int)$_SESSION['user_id']) || vayuma_staff_admin_active((int)$_SESSION['user_id']))) {
    http_response_code(403);
    die('VAYUMA admin access is not enabled for this account. Set VAYUMA_ADMIN_USER_IDS in your server environment for the designated administrator.');
}

function vayuma_ai_metric($conn, string $sql, array $params = [], string $types = '')
{
    try {
        if ($params === []) {
            $result = $conn->query($sql);
            if (!$result) return null;
            return $result->fetch_assoc();
        }
        $stmt = $conn->prepare($sql);
        if (!$stmt) return null;
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: [];
    } catch (Throwable $e) {
        error_log('AI metric unavailable: ' . $e->getMessage());
        return null;
    }
}

function vayuma_ai_metric_rows($conn, string $sql)
{
    try {
        $result = $conn->query($sql);
        if (!$result) return null;
        return $result->fetch_all(MYSQLI_ASSOC);
    } catch (Throwable $e) {
        error_log('AI metric rows unavailable: ' . $e->getMessage());
        return null;
    }
}

$navLinks = [
    'Admin Dashboard' => 'admin_dashboard.php',
    'Verification centre' => 'admin.php',
    'Verification queue' => 'admin_verification.php',
    'Subscriptions & pricing' => 'admin_subscriptions.php',
    'Marketplace console' => 'admin_marketplace.php',
    'Categories' => 'admin_categories.php',
    'AI dashboard' => 'admin_ai_dashboard.php',
    'Knowledge base' => 'admin_agro_knowledge.php',
    'Scheduling rules' => 'admin_agro_rules.php',
];
$showNav = false;
$hideWorkspaceBack = false;
require_once __DIR__ . '/includes/ui_simple.php';

// ---- AI request log (metadata aggregates) --------------------------------
$requestTotals = vayuma_ai_metric($conn, "SELECT COUNT(*) AS n FROM ai_request_log");
$byStatus = vayuma_ai_metric_rows($conn, "SELECT status, COUNT(*) AS n FROM ai_request_log GROUP BY status ORDER BY n DESC");
$byTask = vayuma_ai_metric_rows($conn, "SELECT task, COUNT(*) AS n, COALESCE(AVG(latency_ms), 0) AS avg_latency, COALESCE(SUM(prompt_tokens),0) AS prompt_tokens, COALESCE(SUM(completion_tokens),0) AS completion_tokens FROM ai_request_log GROUP BY task ORDER BY n DESC");
$byModel = vayuma_ai_metric_rows($conn, "SELECT provider, model, COUNT(*) AS n FROM ai_request_log GROUP BY provider, model ORDER BY n DESC");
$recentOk = vayuma_ai_metric($conn, "SELECT COUNT(*) AS n FROM ai_request_log WHERE status = 'ok' AND created_at > (NOW() - INTERVAL 24 HOUR)");
$recentFail = vayuma_ai_metric($conn, "SELECT COUNT(*) AS n FROM ai_request_log WHERE status IN ('timeout','provider_error','validation_failed') AND created_at > (NOW() - INTERVAL 24 HOUR)");

// ---- Events ---------------------------------------------------------------
$eventsPending = vayuma_ai_metric($conn, "SELECT COUNT(*) AS n FROM ai_platform_events WHERE processing_result = 'pending'");
$eventsFailed = vayuma_ai_metric($conn, "SELECT COUNT(*) AS n FROM ai_platform_events WHERE processing_result = 'failed'");
$eventsByType = vayuma_ai_metric_rows($conn, "SELECT event_type, COUNT(*) AS n FROM ai_platform_events GROUP BY event_type ORDER BY n DESC LIMIT 10");

// ---- Recommendations (existing lifecycle, real rows) ----------------------
$recsByStatus = vayuma_ai_metric_rows($conn, "SELECT status, COUNT(*) AS n FROM farm_recommendations GROUP BY status ORDER BY n DESC");
$recsByBasis = vayuma_ai_metric_rows($conn, "SELECT basis, COUNT(*) AS n FROM farm_recommendations GROUP BY basis ORDER BY n DESC");

// ---- Notifications (real rows, real types) --------------------------------
$notifByType = vayuma_ai_metric_rows($conn, "SELECT type, COUNT(*) AS n FROM farm_notifications GROUP BY type ORDER BY n DESC LIMIT 12");

// ---- Answer feedback (persisted helpful/not-helpful ratings) --------------
$feedbackAgg = vayuma_ai_metric($conn, "SELECT SUM(helpful = 1) AS helpful, SUM(helpful = 0) AS not_helpful FROM ai_answer_feedback");

// ---- Operational intelligence (Milestone 7.5; aggregate only) -------------
// Trends are shown ONLY where the previous period has enough rows — early
// datasets are sparse and a made-up direction would be worse than none.
function vayuma_ai_admin_trend($conn, string $sqlCurrent, string $sqlPrevious, int $minPrevious = 5): array
{
    $cur = vayuma_ai_metric($conn, $sqlCurrent);
    $prev = vayuma_ai_metric($conn, $sqlPrevious);
    $curN = $cur === null ? null : (int)($cur['n'] ?? 0);
    $prevN = $prev === null ? null : (int)($prev['n'] ?? 0);
    return ['cur' => $curN, 'prev' => $prevN, 'supported' => $curN !== null && $prevN !== null && $prevN >= $minPrevious];
}

$mktActiveListings = vayuma_ai_metric($conn, "SELECT COUNT(*) AS n FROM produce_listings WHERE status = 'available'");
$ordersPending = vayuma_ai_metric($conn, "SELECT COUNT(*) AS n FROM orders WHERE status = 'pending'");
$ordersAccepted30 = vayuma_ai_metric($conn, "SELECT COUNT(*) AS n FROM orders WHERE status = 'accepted' AND created_at > (NOW() - INTERVAL 30 DAY)");
$ordersTrend = vayuma_ai_admin_trend(
    $conn,
    "SELECT COUNT(*) AS n FROM orders WHERE created_at > (NOW() - INTERVAL 7 DAY)",
    "SELECT COUNT(*) AS n FROM orders WHERE created_at > (NOW() - INTERVAL 14 DAY) AND created_at <= (NOW() - INTERVAL 7 DAY)"
);
$listingsTrend = vayuma_ai_admin_trend(
    $conn,
    "SELECT COUNT(*) AS n FROM produce_listings WHERE created_at > (NOW() - INTERVAL 7 DAY)",
    "SELECT COUNT(*) AS n FROM produce_listings WHERE created_at > (NOW() - INTERVAL 14 DAY) AND created_at <= (NOW() - INTERVAL 7 DAY)"
);
$subsByStatus = vayuma_ai_metric_rows($conn, "SELECT status, COUNT(*) AS n FROM user_subscriptions GROUP BY status");
$subsCounts = [];
if (is_array($subsByStatus)) {
    foreach ($subsByStatus as $subsRow) $subsCounts[(string)$subsRow['status']] = (int)$subsRow['n'];
}
$funnelRows = vayuma_ai_metric_rows($conn, "SELECT step, SUM(`count`) AS n FROM vayuma_funnel_counts WHERE day > (CURDATE() - INTERVAL 14 DAY) GROUP BY step ORDER BY n DESC LIMIT 8");

// ---- Knowledge base coverage (review status is real, not fabricated) ------
$kbByStatus = vayuma_ai_metric_rows($conn, "SELECT verification_status, COUNT(*) AS n FROM agro_knowledge_records GROUP BY verification_status");

function vayuma_ai_render_metric(string $label, ?array $row, string $key = 'n'): void
{
    echo '<div class="va-admin-metric">';
    if ($row === null) {
        echo '<strong>Unavailable</strong><span>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . ' — migration not applied or query failed</span>';
    } else {
        echo '<strong>' . (int)($row[$key] ?? 0) . '</strong><span>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>';
    }
    echo '</div>';
}
?>
<!doctype html><html lang="en"><head>
<?php require __DIR__ . '/includes/pwa.php'; ?>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
<title>AI Intelligence Dashboard | VAYUMA TRIX</title>
<link rel="stylesheet" href="frontend/css/tokens.css?v=20261130-premium">
<link rel="stylesheet" href="frontend/css/components.css">
<link rel="stylesheet" href="frontend/css/components_addition.css?v=20261130-balance">
<link rel="stylesheet" href="frontend/css/layout.css">
<link rel="stylesheet" href="frontend/css/pages.css">
</head><body class="va-admin-surface">
<style>
.va-admin-metrics { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 200px), 1fr)); gap: 12px; margin: 14px 0 22px; }
.va-admin-metric { background: #fff; border: 1px solid #DCE8DD; border-radius: 12px; padding: 14px; display: grid; gap: 4px; }
.va-admin-metric strong { font-size: 22px; color: #087D42; }
.va-admin-metric span { font-size: 12.5px; color: #69786E; line-height: 1.4; }
.va-admin-table { width: 100%; border-collapse: collapse; margin: 10px 0 24px; }
.va-admin-table th, .va-admin-table td { text-align: left; padding: 8px 10px; border-bottom: 1px solid #DCE8DD; font-size: 14px; }
.va-admin-table th { color: #173D2A; font-size: 12px; text-transform: uppercase; letter-spacing: .05em; }
.va-admin-table--scroll { overflow-x: auto; }
</style>
<main class="va-page-main" id="va-main-content">
  <div class="va-container">
    <nav class="fw-subnav" aria-label="Admin sections">
      <?php foreach ($navLinks as $label => $href): ?><a href="<?= $href ?>"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></a><?php endforeach; ?>
    </nav>

    <header class="va-section va-mb-4">
      <div>
        <h1 class="va-section--title">AI Intelligence Dashboard</h1>
        <p class="va-section--sub">Aggregate reliability and usage metrics only — no member records, no prompt or response content. "Unavailable" means the metric's migration has not been applied; zero means genuinely none.</p>
      </div>
    </header>

    <h2 style="font-size:16px;color:#173D2A;">AI model requests (metadata)</h2>
    <div class="va-admin-metrics">
      <?php vayuma_ai_render_metric('Total AI requests (all time)', $requestTotals); ?>
      <?php vayuma_ai_render_metric('Successful requests, last 24h', $recentOk); ?>
      <?php vayuma_ai_render_metric('Failed or timed out, last 24h', $recentFail); ?>
    </div>

    <?php if (is_array($byStatus) && $byStatus !== []): ?>
    <div class="va-admin-table--scroll"><table class="va-admin-table">
      <tr><th>Status</th><th>Requests</th></tr>
      <?php foreach ($byStatus as $row): ?><tr><td><?= htmlspecialchars((string)$row['status'], ENT_QUOTES, 'UTF-8') ?></td><td><?= (int)$row['n'] ?></td></tr><?php endforeach; ?>
    </table></div>
    <?php else: ?><p class="va-text-muted va-text-sm">Request status breakdown: unavailable (ai_request_log not present yet — this is expected until the first AI call after migration).</p><?php endif; ?>

    <?php if (is_array($byTask) && $byTask !== []): ?>
    <div class="va-admin-table--scroll"><table class="va-admin-table">
      <tr><th>Task</th><th>Requests</th><th>Avg latency (ms)</th><th>Prompt tokens</th><th>Completion tokens</th></tr>
      <?php foreach ($byTask as $row): ?><tr><td><?= htmlspecialchars((string)$row['task'], ENT_QUOTES, 'UTF-8') ?></td><td><?= (int)$row['n'] ?></td><td><?= (int)$row['avg_latency'] ?></td><td><?= (int)$row['prompt_tokens'] ?></td><td><?= (int)$row['completion_tokens'] ?></td></tr><?php endforeach; ?>
    </table></div>
    <?php endif; ?>

    <?php if (is_array($byModel) && $byModel !== []): ?>
    <div class="va-admin-table--scroll"><table class="va-admin-table">
      <tr><th>Provider</th><th>Model</th><th>Requests</th></tr>
      <?php foreach ($byModel as $row): ?><tr><td><?= htmlspecialchars((string)$row['provider'], ENT_QUOTES, 'UTF-8') ?></td><td><?= htmlspecialchars((string)$row['model'], ENT_QUOTES, 'UTF-8') ?></td><td><?= (int)$row['n'] ?></td></tr><?php endforeach; ?>
    </table></div>
    <?php endif; ?>

    <h2 style="font-size:16px;color:#173D2A;">Platform events</h2>
    <div class="va-admin-metrics">
      <?php vayuma_ai_render_metric('Events pending evaluation', $eventsPending); ?>
      <?php vayuma_ai_render_metric('Events failed (need attention)', $eventsFailed); ?>
    </div>
    <?php if (is_array($eventsByType) && $eventsByType !== []): ?>
    <div class="va-admin-table--scroll"><table class="va-admin-table">
      <tr><th>Event type</th><th>Count</th></tr>
      <?php foreach ($eventsByType as $row): ?><tr><td><?= htmlspecialchars((string)$row['event_type'], ENT_QUOTES, 'UTF-8') ?></td><td><?= (int)$row['n'] ?></td></tr><?php endforeach; ?>
    </table></div>
    <?php else: ?><p class="va-text-muted va-text-sm">No events recorded yet — module publishers arrive in Milestone 7.3.</p><?php endif; ?>

    <h2 style="font-size:16px;color:#173D2A;">Recommendations lifecycle</h2>
    <?php if (is_array($recsByStatus) && $recsByStatus !== []): ?>
    <div class="va-admin-table--scroll"><table class="va-admin-table">
      <tr><th>Status</th><th>Count</th></tr>
      <?php foreach ($recsByStatus as $row): ?><tr><td><?= htmlspecialchars((string)$row['status'], ENT_QUOTES, 'UTF-8') ?></td><td><?= (int)$row['n'] ?></td></tr><?php endforeach; ?>
    </table></div>
    <?php else: ?><p class="va-text-muted va-text-sm">Recommendation statuses: unavailable or no recommendations yet.</p><?php endif; ?>
    <?php if (is_array($recsByBasis) && $recsByBasis !== []): ?>
    <div class="va-admin-table--scroll"><table class="va-admin-table">
      <tr><th>Basis</th><th>Count</th></tr>
      <?php foreach ($recsByBasis as $row): ?><tr><td><?= htmlspecialchars((string)$row['basis'], ENT_QUOTES, 'UTF-8') ?></td><td><?= (int)$row['n'] ?></td></tr><?php endforeach; ?>
    </table></div>
    <?php endif; ?>

    <h2 style="font-size:16px;color:#173D2A;">Answer feedback (members rating AI responses)</h2>
    <div class="va-admin-metrics">
      <?php if ($feedbackAgg === null): ?>
        <div class="va-admin-metric"><strong>Unavailable</strong><span>ai_answer_feedback not applied yet</span></div>
      <?php else: ?>
        <div class="va-admin-metric"><strong><?= (int)($feedbackAgg['helpful'] ?? 0) ?></strong><span>Marked helpful</span></div>
        <div class="va-admin-metric"><strong><?= (int)($feedbackAgg['not_helpful'] ?? 0) ?></strong><span>Marked not helpful</span></div>
      <?php endif; ?>
    </div>

    <h2 style="font-size:16px;color:#173D2A;">Operational intelligence — marketplace, subscriptions, funnel (aggregate only)</h2>
    <div class="va-admin-metrics">
      <?= vayuma_ai_render_metric('Active listings', $mktActiveListings) ?>
      <?= vayuma_ai_render_metric('Pending produce requests', $ordersPending) ?>
      <?= vayuma_ai_render_metric('Requests accepted (30 days)', $ordersAccepted30) ?>
      <?php if ($ordersTrend['cur'] === null): ?>
        <div class="va-admin-metric"><strong>Unavailable</strong><span>orders table unreadable</span></div>
      <?php elseif (!$ordersTrend['supported']): ?>
        <div class="va-admin-metric"><strong><?= (int)$ordersTrend['cur'] ?></strong><span>Requests this week — not enough data yet for a trend</span></div>
      <?php else: $ordersDelta = $ordersTrend['cur'] - $ordersTrend['prev']; ?>
        <div class="va-admin-metric"><strong><?= (int)$ordersTrend['cur'] ?></strong><span>Requests this week — <?= $ordersDelta >= 0 ? '+' : '' ?><?= $ordersDelta ?> vs previous 7 days</span></div>
      <?php endif; ?>
      <?php if ($listingsTrend['cur'] === null): ?>
        <div class="va-admin-metric"><strong>Unavailable</strong><span>produce_listings unreadable</span></div>
      <?php elseif (!$listingsTrend['supported']): ?>
        <div class="va-admin-metric"><strong><?= (int)$listingsTrend['cur'] ?></strong><span>New listings this week — not enough data yet for a trend</span></div>
      <?php else: $listingsDelta = $listingsTrend['cur'] - $listingsTrend['prev']; ?>
        <div class="va-admin-metric"><strong><?= (int)$listingsTrend['cur'] ?></strong><span>New listings this week — <?= $listingsDelta >= 0 ? '+' : '' ?><?= $listingsDelta ?> vs previous 7 days</span></div>
      <?php endif; ?>
    </div>
    <div class="va-admin-metrics">
      <div class="va-admin-metric"><strong><?= is_array($subsByStatus) ? (int)($subsCounts['trialing'] ?? 0) : '—' ?></strong><span>Members trialing</span></div>
      <div class="va-admin-metric"><strong><?= is_array($subsByStatus) ? (int)($subsCounts['payment_due'] ?? 0) : '—' ?></strong><span>Payment due</span></div>
      <div class="va-admin-metric"><strong><?= is_array($subsByStatus) ? (int)($subsCounts['suspended'] ?? 0) : '—' ?></strong><span>Suspended</span></div>
      <div class="va-admin-metric"><strong><?= is_array($subsByStatus) ? (int)($subsCounts['expired'] ?? 0) : '—' ?></strong><span>Expired</span></div>
    </div>
    <p class="va-text-sm va-text-muted" style="margin:6px 0;">Funnel: first-step arrivals per day, last 14 days, aggregate only (no user identifiers). <?= $funnelRows === null ? 'Funnel measurement is not applied yet (funnel_measurement.sql is optional).' : '' ?></p>
    <?php if (is_array($funnelRows) && $funnelRows): ?>
      <div class="va-table-scroll" tabindex="0" role="region" aria-label="Funnel arrivals, aggregate"><table class="va-table">
        <thead><tr><th>Step</th><th>Arrivals (14 days)</th></tr></thead>
        <tbody>
          <?php foreach ($funnelRows as $funnelRow): ?>
            <tr><td><?= h((string)$funnelRow['step']) ?></td><td><?= (int)$funnelRow['n'] ?></td></tr>
          <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>

    <h2 style="font-size:16px;color:#173D2A;">Knowledge base coverage</h2>
    <?php if (is_array($kbByStatus) && $kbByStatus !== []): ?>
    <div class="va-admin-table--scroll"><table class="va-admin-table">
      <tr><th>Review status</th><th>Records</th></tr>
      <?php foreach ($kbByStatus as $row): ?><tr><td><?= htmlspecialchars((string)$row['verification_status'], ENT_QUOTES, 'UTF-8') ?></td><td><?= (int)$row['n'] ?></td></tr><?php endforeach; ?>
    </table></div>
    <?php else: ?><p class="va-text-muted va-text-sm">Knowledge review coverage: unavailable.</p><?php endif; ?>

    <h2 style="font-size:16px;color:#173D2A;">Notifications by type (real rows)</h2>
    <?php if (is_array($notifByType) && $notifByType !== []): ?>
    <div class="va-admin-table--scroll"><table class="va-admin-table">
      <tr><th>Type</th><th>Count</th></tr>
      <?php foreach ($notifByType as $row): ?><tr><td><?= htmlspecialchars((string)$row['type'], ENT_QUOTES, 'UTF-8') ?></td><td><?= (int)$row['n'] ?></td></tr><?php endforeach; ?>
    </table></div>
    <?php else: ?><p class="va-text-muted va-text-sm">Notification counts: unavailable.</p><?php endif; ?>
  </div>
</main>
</body></html>
