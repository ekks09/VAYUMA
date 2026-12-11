<?php
/**
 * VAYUMA — shared setup-progress strip for the farmer data family pages
 * (farm details, location, crops & livestock). Renders the same segmented
 * progress + "next step" card the dashboard uses, so every save lands the
 * farmer somewhere that shows progress and points at the next step.
 */
if (!function_exists('vayuma_setup_strip_for_page')) {
    function vayuma_setup_strip_for_page($conn, int $userId, int $farmId = 0, ?string $lang = null): string
    {
        try {
            require_once __DIR__ . '/../lib/farmer_dashboard.php';
            if ($farmId < 1) {
                $st = $conn->prepare('SELECT id FROM farms WHERE user_id = ? AND status = "active" ORDER BY id LIMIT 1');
                if ($st) { $st->bind_param('i', $userId); $st->execute(); $farmId = (int)($st->get_result()->fetch_assoc()['id'] ?? 0); $st->close(); }
            }
            $crops = [];
            if ($farmId > 0) {
                $st = $conn->prepare('SELECT id, farm_id, crop_name, crop_category, production_type, planting_date, is_primary FROM farm_crops WHERE user_id = ? AND farm_id = ?');
                if ($st) { $st->bind_param('ii', $userId, $farmId); $st->execute(); $crops = $st->get_result()->fetch_all(MYSQLI_ASSOC); $st->close(); }
            }
            $locationDone = false;
            try {
                $st = $conn->prepare('SELECT COUNT(*) AS n FROM farm_locations WHERE farm_id = ?');
                if ($st) { $st->bind_param('i', $farmId); $st->execute(); $locationDone = (int)($st->get_result()->fetch_assoc()['n'] ?? 0) > 0; $st->close(); }
            } catch (Throwable $e) {
                try {
                    $st = $conn->prepare('SELECT COUNT(*) AS n FROM farms WHERE id = ? AND gps_lat IS NOT NULL');
                    if ($st) { $st->bind_param('i', $farmId); $st->execute(); $locationDone = (int)($st->get_result()->fetch_assoc()['n'] ?? 0) > 0; $st->close(); }
                } catch (Throwable $e2) { $locationDone = false; }
            }
            $state = vayuma_fd_setup_state([
                'location' => $locationDone,
                'crops' => $crops,
                'farm_id' => $farmId,
                'payout' => null,
            ], $lang);
            return vayuma_fd_render_setup($state, $lang);
        } catch (Throwable $e) {
            error_log('VAYUMA setup strip skipped: ' . get_class($e));
            return '';
        }
    }
}
