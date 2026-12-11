<?php
/**
 * VAYUMA — My Season Summary. CSV download or a clean print view
 * (extension officers: print to PDF from the browser). Reads farm_activities
 * and farmer_daily_tasks; every query fails soft so the report always renders.
 */
session_start();
if ((int)($_SESSION['user_id'] ?? 0) < 1 || ($_SESSION['logged_in'] ?? false) !== true) {
    header('Location: login.php');
    exit;
}
require_once __DIR__ . '/config/db.php';
$userId = (int)$_SESSION['user_id'];
$format = (string)($_GET['format'] ?? 'print');
if (!in_array($format, ['csv', 'print'], true)) $format = 'print';
$since = date('Y-m-d', strtotime('-6 months'));

$activities = [];
$tasks = [];
$farmName = 'My farm';
try {
    if (isset($conn) && $conn) {
        $st = $conn->prepare('SELECT f.farm_name FROM farms f WHERE f.user_id = ? AND f.status = "active" ORDER BY f.id LIMIT 1');
        if ($st) { $st->bind_param('i', $userId); $st->execute(); $r = $st->get_result()->fetch_assoc(); $st->close(); if ($r && $r['farm_name']) $farmName = (string)$r['farm_name']; }
        $st = $conn->prepare('SELECT a.activity_date, a.activity_type, a.description, a.priority, a.gps_lat, a.gps_lng, a.photo_path, fc.crop_name FROM farm_activities a LEFT JOIN farm_crops fc ON fc.id = a.crop_id WHERE a.user_id = ? AND a.activity_date >= ? ORDER BY a.activity_date DESC LIMIT 500');
        if ($st) { $st->bind_param('is', $userId, $since); $st->execute(); $res = $st->get_result(); while ($row = $res->fetch_assoc()) $activities[] = $row; $st->close(); }
        $st = $conn->prepare('SELECT title, task_date, priority, is_completed, completed_at, completed_lat, completed_lng FROM farmer_daily_tasks WHERE user_id = ? AND task_date >= ? ORDER BY task_date DESC LIMIT 500');
        if ($st) { $st->bind_param('is', $userId, $since); $st->execute(); $res = $st->get_result(); while ($row = $res->fetch_assoc()) $tasks[] = $row; $st->close(); }
    }
} catch (Throwable $e) { /* report degrades to an empty season */ }

if ($format === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="vayuma-season-summary-' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['VAYUMA Season Summary', $farmName, 'Since ' . $since]);
    fputcsv($out, []);
    fputcsv($out, ['Date', 'Type', 'Crop', 'Details', 'Priority', 'GPS', 'Photo']);
    foreach ($activities as $a) {
        fputcsv($out, [
            (string)($a['activity_date'] ?? ''), (string)($a['activity_type'] ?? ''), (string)($a['crop_name'] ?? ''),
            (string)($a['description'] ?? ''), (string)($a['priority'] ?? ''),
            ($a['gps_lat'] !== null && $a['gps_lng'] !== null) ? $a['gps_lat'] . ',' . $a['gps_lng'] : '',
            (string)($a['photo_path'] ?? ''),
        ]);
    }
    fputcsv($out, []);
    fputcsv($out, ['Task', 'Due', 'Priority', 'Completed at', 'GPS']);
    foreach ($tasks as $t) {
        fputcsv($out, [
            (string)($t['title'] ?? ''), (string)($t['task_date'] ?? ''), (string)($t['priority'] ?? ''),
            (string)($t['completed_at'] ?? ''),
            ($t['completed_lat'] !== null && $t['completed_lng'] !== null) ? $t['completed_lat'] . ',' . $t['completed_lng'] : '',
        ]);
    }
    fclose($out);
    exit;
}

$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$completedTasks = count(array_filter($tasks, static fn($t) => !empty($t['is_completed'])));
?>
<?php require_once __DIR__ . '/includes/svg_glyphs.php'; ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>My Season Summary | VAYUMA TRIX</title>
<style>
  body { font-family: 'Inter', system-ui, sans-serif; background: #f4f8f5; color: #173D2A; margin: 0; padding: 20px; }
  .sheet { max-width: 760px; margin: 0 auto; background: #fff; border-radius: 16px; padding: 24px; }
  h1 { margin: 0 0 4px; font-size: 22px; }
  .meta { color: #5F6F65; font-size: 13px; margin-bottom: 16px; }
  table { width: 100%; border-collapse: collapse; font-size: 13px; }
  th, td { text-align: left; padding: 7px 8px; border-bottom: 1px solid #DCE8DD; }
  th { color: #087D42; font-size: 11px; text-transform: uppercase; letter-spacing: .05em; }
  .actions { margin: 12px 0 20px; display: flex; gap: 10px; }
  .actions button, .actions a { min-height: 44px; padding: 10px 18px; border-radius: 12px; border: 1px solid #087D42; background: #087D42; color: #fff; font-weight: 700; text-decoration: none; cursor: pointer; }
  .actions a { background: #fff; color: #087D42; }
  .count { display: inline-block; margin-right: 18px; font-size: 13px; }
  .count b { font-size: 18px; }
  @media print { .actions { display: none; } body { background: #fff; padding: 0; } .sheet { border-radius: 0; } }
</style>
</head>
<body>
<div class="sheet">
  <h1>My Season Summary</h1>
  <p class="meta"><?= $h($farmName) ?> · since <?= $h($since) ?> · generated <?= $h(date('d M Y')) ?> · VAYUMA TRIX</p>
  <div class="actions">
    <button type="button" onclick="window.print()">Save as PDF</button>
    <a href="season_report.php?format=csv">Download CSV</a>
    <a href="farmer_dashboard.php">Back to dashboard</a>
  </div>
  <p>
    <span class="count"><b><?= count($activities) ?></b> field activities</span>
    <span class="count"><b><?= count($tasks) ?></b> tasks planned</span>
    <span class="count"><b><?= $completedTasks ?></b> tasks completed</span>
  </p>
  <h2>Field activities</h2>
  <table>
    <thead><tr><th>Date</th><th>Activity</th><th>Crop</th><th>Details</th><th>GPS</th></tr></thead>
    <tbody>
    <?php foreach ($activities as $a): ?>
      <tr>
        <td><?= $h($a['activity_date'] ?? '') ?></td>
        <td><?= $h($a['activity_type'] ?? '') ?></td>
        <td><?= $h($a['crop_name'] ?? '—') ?></td>
        <td><?= $h($a['description'] ?? '') ?></td>
        <td><?= ($a['gps_lat'] !== null) ? vayuma_svg_glyph('checkmark') : '—' ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$activities): ?><tr><td colspan="5">No activities logged yet — they appear here automatically.</td></tr><?php endif; ?>
    </tbody>
  </table>
  <h2>Tasks</h2>
  <table>
    <thead><tr><th>Task</th><th>Due</th><th>Priority</th><th>Completed</th></tr></thead>
    <tbody>
    <?php foreach ($tasks as $t): ?>
      <tr>
        <td><?= $h($t['title'] ?? '') ?></td>
        <td><?= $h($t['task_date'] ?? '') ?></td>
        <td><?= $h($t['priority'] ?? '') ?></td>
        <td><?= $h($t['completed_at'] ?? (empty($t['is_completed']) ? '—' : 'yes')) ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$tasks): ?><tr><td colspan="4">No tasks planned yet.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div>
</body>
</html>
