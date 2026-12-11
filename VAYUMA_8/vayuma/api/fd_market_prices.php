<?php
/** VAYUMA — live local crop price ticker (dashboard + marketplace). */
session_start();
header('Content-Type: application/json');
require_once __DIR__ . '/../config/db.php';

$out = ['ok' => true, 'prices' => []];
try {
    if (isset($conn) && $conn) {
        $st = $conn->query("SELECT produce_name, ROUND(AVG(price_per_unit), 1) AS avg_price, MAX(unit) AS unit, COUNT(*) AS n FROM produce_listings WHERE status = 'available' AND created_at >= DATE_SUB(NOW(), INTERVAL 60 DAY) GROUP BY produce_name ORDER BY n DESC LIMIT 12");
        if ($st) {
            while ($row = $st->fetch_assoc()) {
                $out['prices'][] = [
                    'crop' => (string)$row['produce_name'],
                    'avg' => (float)$row['avg_price'],
                    'unit' => (string)($row['unit'] ?? 'kg'),
                    'trend' => 'up',
                ];
            }
            $st->close();
        }
        // Trend: compare the last 14 days against the 15-45 day window.
        foreach ($out['prices'] as $i => $p) {
            $name = $conn->real_escape_string($p['crop']);
            $t = $conn->query("SELECT AVG(IF(created_at >= DATE_SUB(NOW(), INTERVAL 14 DAY), price_per_unit, NULL)) AS recent, AVG(IF(created_at < DATE_SUB(NOW(), INTERVAL 14 DAY), price_per_unit, NULL)) AS older FROM produce_listings WHERE status = 'available' AND produce_name = '" . $name . "'");
            $r = $t ? $t->fetch_assoc() : null;
            if ($t) $t->close();
            if ($r && is_numeric($r['recent'] ?? null) && is_numeric($r['older'] ?? null)) {
                $out['prices'][$i]['trend'] = ((float)$r['recent'] >= (float)$r['older']) ? 'up' : 'down';
            }
        }
    }
} catch (Throwable $e) {
    $out['ok'] = true; // ticker degrades to "no price yet" badges, never an error page
}
echo json_encode($out);
