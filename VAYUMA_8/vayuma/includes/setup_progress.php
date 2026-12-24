<?php
/**
 * VAYUMA — shared setup-progress strip for the farmer data family pages
 * (farm details, location, crops & livestock). Renders the same segmented
 * progress + "next step" card the dashboard uses, so every save lands the
 * farmer somewhere that shows progress and points at the next step.
 *
 * The steps are no longer invented here: they come from
 * includes/setup_requirements.php, i.e. the same conditions the completion
 * gate applies. An earlier version of this file guessed at location from a row
 * count in farm_locations (any row, even an empty one) and never looked at farm
 * size, unit or consent at all — so a page could congratulate a farmer on
 * finishing setup that the dashboard then blocked.
 */
if (!function_exists('vayuma_setup_strip_for_page')) {
    function vayuma_setup_strip_for_page($conn, int $userId, int $farmId = 0, ?string $lang = null): string
    {
        try {
            require_once __DIR__ . '/../lib/farmer_dashboard.php';
            require_once __DIR__ . '/setup_requirements.php';
            if ($farmId < 1) {
                $st = $conn->prepare('SELECT id FROM farms WHERE user_id = ? AND status = "active" ORDER BY id LIMIT 1');
                if ($st) { $st->bind_param('i', $userId); $st->execute(); $farmId = (int)($st->get_result()->fetch_assoc()['id'] ?? 0); $st->close(); }
            }
            $crops = [];
            if ($farmId > 0) {
                $st = $conn->prepare('SELECT id, farm_id, crop_name, crop_category, production_type, planting_date, is_primary FROM farm_crops WHERE user_id = ? AND farm_id = ?');
                if ($st) { $st->bind_param('ii', $userId, $farmId); $st->execute(); $crops = $st->get_result()->fetch_all(MYSQLI_ASSOC); $st->close(); }
            }
            $requirements = vayuma_setup_requirements($conn, $userId, $farmId, $lang);
            $state = vayuma_fd_setup_state([
                'requirements' => $requirements,
                // null = "let the model decide"; the legacy keys stay for callers
                // that reach the pure function without a database.
                'location' => $requirements['flags']['location'] ?? null,
                'crops' => $crops,
                'farm_id' => $farmId,
                'payout' => $requirements['flags']['payout'] ?? null,
            ], $lang);
            return vayuma_fd_render_setup($state, $lang);
        } catch (Throwable $e) {
            error_log('VAYUMA setup strip skipped: ' . get_class($e));
            return '';
        }
    }
}
