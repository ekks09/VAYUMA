<?php
/**
 * VAYUMA — Marketplace demand signals (Phase 7, Milestone 7.5).
 *
 * Deterministic, member-scoped signals computed from REAL marketplace rows
 * (orders, produce_listings, farm_crops) — never estimated, never fabricated.
 * Runs opportunistically on the farmer dashboard next to the evaluator sync
 * and stores results through the ONE recommendation system (account scope,
 * dedupe-keyed per calendar month so a signal never spams the drawer).
 *
 * Rules (both require real demand before advising):
 *   A. paused listing with pending produce requests  → operational_reminder
 *   B. crop with marketplace requests (last 30 days) while the member has no
 *      active listing for it                          → marketplace_opportunity
 *
 * No LLM involvement: this file must not reference the provider (asserted).
 * Any missing table/fault degrades to a logged note — dashboards never break.
 */

require_once __DIR__ . '/evaluators.php';

const VAYUMA_AI_SIGNAL_MAX_CROPS = 25;
const VAYUMA_AI_SIGNAL_MIN_CROP_DEMAND = 3;
const VAYUMA_AI_SIGNAL_DEMAND_WINDOW_DAYS = 30;

/** Expiry timestamp string for signal rows (they must age out of the drawer). */
function vayuma_signal_expiry(int $days): string
{
    return date('Y-m-d H:i:s', time() + $days * 86400);
}

function vayuma_ai_marketplace_signals(mysqli $conn, int $userId): void
{
    if ($userId < 1) return;
    try {
        // --- Rule A: paused listings that still have pending requests -------
        $pausedStmt = $conn->prepare(
            "SELECT pl.id, pl.produce_name,
                (SELECT COUNT(*) FROM orders o WHERE o.produce_listing_id = pl.id AND o.status = 'pending') AS pending_requests
             FROM produce_listings pl
             WHERE pl.farmer_id = ? AND pl.status = 'paused'
             HAVING pending_requests > 0
             LIMIT 3"
        );
        if ($pausedStmt) {
            $pausedStmt->bind_param('i', $userId);
            $pausedStmt->execute();
            $pausedRows = $pausedStmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $pausedStmt->close();
            $expiresSoon = vayuma_signal_expiry(21);
            foreach ($pausedRows as $pausedRow) {
                $produce = (string)$pausedRow['produce_name'];
                vayuma_ai_recommendation_upsert(
                    $conn,
                    $userId,
                    'farmer',
                    'operational_reminder',
                    sprintf(t('signal_paused_title'), $produce),
                    sprintf(t('signal_paused_body'), $produce, (int)$pausedRow['pending_requests']),
                    t('signal_paused_action'),
                    'paused_demand_' . (int)$pausedRow['id'] . '_' . date('Y-m'),
                    'high',
                    null,
                    $expiresSoon
                );
            }
        }

        // --- Rule B: crop demand with no active listing ---------------------
        // One grouped query per side; matching in PHP keeps this cheap.
        $demandRows = $conn->query(
            "SELECT LOWER(TRIM(pl.produce_name)) AS produce_key, COUNT(*) AS n
             FROM orders o INNER JOIN produce_listings pl ON pl.id = o.produce_listing_id
             WHERE o.status IN ('pending','accepted')
               AND o.created_at > (NOW() - INTERVAL " . VAYUMA_AI_SIGNAL_DEMAND_WINDOW_DAYS . " DAY)
             GROUP BY LOWER(TRIM(pl.produce_name))"
        );
        $demandByCrop = [];
        if ($demandRows instanceof mysqli_result) {
            foreach ($demandRows->fetch_all(MYSQLI_ASSOC) as $row) {
                $demandByCrop[(string)$row['produce_key']] = (int)$row['n'];
            }
            $demandRows->close();
        }
        $activeRows = $conn->prepare(
            "SELECT LOWER(TRIM(produce_name)) AS produce_key, COUNT(*) AS n
             FROM produce_listings WHERE farmer_id = ? AND status = 'available'
             GROUP BY LOWER(TRIM(produce_name))"
        );
        $activeByCrop = [];
        if ($activeRows) {
            $activeRows->bind_param('i', $userId);
            $activeRows->execute();
            foreach ($activeRows->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
                $activeByCrop[(string)$row['produce_key']] = (int)$row['n'];
            }
            $activeRows->close();
        }

        $cropStmt = $conn->prepare(
            'SELECT fc.id, fc.crop_name FROM farm_crops fc INNER JOIN farms f ON f.id = fc.farm_id
             WHERE f.user_id = ? ORDER BY fc.id DESC LIMIT ' . VAYUMA_AI_SIGNAL_MAX_CROPS
        );
        if (!$cropStmt) return;
        $cropStmt->bind_param('i', $userId);
        $cropStmt->execute();
        $crops = $cropStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $cropStmt->close();

        $expiresLater = vayuma_signal_expiry(14);
        $signalsWritten = 0;
        foreach ($crops as $crop) {
            if ($signalsWritten >= 3) break; // never flood the drawer
            $key = mb_strtolower(trim((string)$crop['crop_name']));
            if ($key === '') continue;
            $demand = $demandByCrop[$key] ?? 0;
            if ($demand < VAYUMA_AI_SIGNAL_MIN_CROP_DEMAND) continue; // honest threshold: no noise
            if (($activeByCrop[$key] ?? 0) !== 0) continue;           // already serving that demand
            $ok = vayuma_ai_recommendation_upsert(
                $conn,
                $userId,
                'farmer',
                'marketplace_opportunity',
                sprintf(t('signal_demand_title'), (string)$crop['crop_name']),
                sprintf(t('signal_demand_body'), (string)$crop['crop_name'], $demand, VAYUMA_AI_SIGNAL_DEMAND_WINDOW_DAYS),
                t('signal_demand_action'),
                'crop_demand_' . (int)$crop['id'] . '_' . date('Y-m'),
                'normal',
                (int)$crop['id'],
                $expiresLater
            );
            if ($ok) $signalsWritten++;
        }
    } catch (Throwable $e) {
        error_log('Marketplace signals unavailable: ' . $e->getMessage());
    }
}
