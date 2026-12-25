<?php
/** VAYUMA — live local crop price ticker (dashboard + marketplace). */
session_start();
header('Content-Type: application/json');
require_once __DIR__ . '/../config/db.php';

$out = ['ok' => true, 'prices' => []];
try {
    if (isset($conn) && $conn) {
        // One grouped pass computes the 60-day average AND the trend (last
        // 14 days vs the older window) in SQL. The previous version ran a
        // second interpolated query per crop (real_escape_string on the crop
        // name) — an N+1 with string-built SQL for no reason.
        $st = $conn->query("SELECT produce_name, ROUND(AVG(price_per_unit), 1) AS avg_price, MAX(unit) AS unit, COUNT(*) AS n, AVG(IF(created_at >= DATE_SUB(NOW(), INTERVAL 14 DAY), price_per_unit, NULL)) AS recent, AVG(IF(created_at < DATE_SUB(NOW(), INTERVAL 14 DAY), price_per_unit, NULL)) AS older FROM produce_listings WHERE status = 'available' AND created_at >= DATE_SUB(NOW(), INTERVAL 60 DAY) GROUP BY produce_name ORDER BY n DESC LIMIT 12");
        if ($st) {
            while ($row = $st->fetch_assoc()) {
                $trend = 'up';
                if (is_numeric($row['recent'] ?? null) && is_numeric($row['older'] ?? null)) {
                    $trend = ((float)$row['recent'] >= (float)$row['older']) ? 'up' : 'down';
                }
                $out['prices'][] = [
                    'crop' => (string)$row['produce_name'],
                    'avg' => (float)$row['avg_price'],
                    'unit' => (string)($row['unit'] ?? 'kg'),
                    'trend' => $trend,
                ];
            }
            $st->close();
        }
    }
} catch (Throwable $e) {
    $out['ok'] = true; // ticker degrades to "no price yet" badges, never an error page
}
echo json_encode($out);
