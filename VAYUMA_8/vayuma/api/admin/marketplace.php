<?php
/**
 * VAYUMA Admin — Marketplace (Control Room console, 2026-12-22).
 *
 * GET  → {ok,data:{categories:[…],recent:[…]}}
 * POST action=create_listing {produce_name, category, quantity, unit, price_per_unit,
 *        location, harvest_date, description, farmer_user_id?, alt_text?, fileImage}
 *
 * Adding produce with its photo used to be impossible for an admin: admin_marketplace.php
 * only edits seller payout accounts and market bulletins, and the farmer-facing upload
 * writes to the host's disk. Render's free tier wipes that disk on every spin-down, so the
 * photo would vanish from the listing later. The bytes therefore go into produce_media
 * (TiDB) and are served by produce_image.php?id=N.
 */
require_once __DIR__ . '/../../../includes/admin_console_api.php';

vayuma_ac_api_headers();
$conn->set_charset('utf8mb4');
$in = vayuma_ac_input();
$file = (isset($_FILES['fileImage']) && is_array($_FILES['fileImage'])) ? $_FILES['fileImage'] : null;

$next = '';
try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        vayuma_ac_api_require_read();
        $state = vayuma_ac_marketplace_state($conn, (int)($in['limit'] ?? 20));
        $categories = [];
        if (vayuma_ac_table($conn, 'product_categories')) {
            $res = $conn->query('SELECT name FROM product_categories ORDER BY name');
            while ($res && ($r = $res->fetch_assoc())) $categories[] = (string)$r['name'];
        }
        if (!$categories) {
            // Fall back to the categories farmers already use, so the picker is never empty.
            $categories = array_column($state['categories'], 'category');
        }
        if (!$categories) $categories = ['Maize', 'Beans', 'Vegetables', 'Fruits', 'Dairy', 'Poultry', 'Irish potatoes'];
        vayuma_ac_api_out(200, ['ok' => true, 'data' => $state + ['category_options' => $categories]]);
    }

    $actor = vayuma_ac_api_require_post();
$next = vayuma_ac_api_next($in);
    $action = (string)($in['action'] ?? '');
    if ($action === 'create_listing') {
        $out = vayuma_ac_listing_create($conn, $actor, $in, $file);
        vayuma_ac_api_finish(200, ['ok' => true, 'data' => $out + [
            'message' => 'Listing #' . $out['id'] . ' is live in the market' . ($out['has_image'] ? ', photo stored in the database.' : '.'),
        ]], $next);

    }
    if ($action === 'remove_listing') {
        $id = (int)($in['id'] ?? 0);
        if ($id < 1) throw new VayumaAdminActionException('Pick a listing first.', 400, 'no_target');
        if (!$conn->begin_transaction()) throw new VayumaAdminActionException('Transaction unavailable.', 503, 'tx_unavailable');
        try {
            $res = $conn->query("SELECT id, produce_name, status FROM produce_listings WHERE id = $id LIMIT 1");
            $listing = $res ? $res->fetch_assoc() : null;
            if (!$listing) throw new VayumaAdminActionException('No listing with that id.', 404, 'no_such_listing');
            if (!$conn->query("UPDATE produce_listings SET status = 'removed' WHERE id = $id")) {
                throw new VayumaAdminActionException('The listing could not be removed: ' . $conn->error, 503, 'remove_failed');
            }
            vayuma_ac_audit($conn, $actor, 'listing_remove', 'listing', $id,
                'Removed listing #' . $id . ' (' . (string)$listing['produce_name'] . ') from the market',
                ['status' => (string)$listing['status']], ['status' => 'removed']);
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            throw $e;
        }
        vayuma_ac_api_finish(200, ['ok' => true, 'data' => ['message' => 'Listing removed from the market.']], $next);
    }
    throw new VayumaAdminActionException('Unknown action: ' . $action, 400, 'unknown_action');
} catch (Throwable $e) {
    vayuma_ac_api_fail($e, $next);
}
