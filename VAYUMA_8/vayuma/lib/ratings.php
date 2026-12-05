<?php
/** VAYUMA Phase 4 — Ratings.
 *
 * 1–5 star ratings on completed orders. Stored in a `ratings` table
 * (created idempotently on first use). Displayed on farmer profiles,
 * marketplace listings and produce details so buyers can see a farmer’s
 * track record before transacting.
 *
 * Functions:
 *   vayuma_rating_ensure_tables($conn) — create ratings table if missing
 *   vayuma_rating_get_average($conn, int $sellerId) — ['avg' => float, 'count' => int]
 *   vayuma_rating_has_rated($conn, int $orderId, int $buyerId) — bool
 *   vayuma_rating_save($conn, int $orderId, int $buyerId, int $sellerId, int $stars, string $comment) — bool
 */

function vayuma_rating_ensure_tables(mysqli $conn): void {
    try {
        $conn->query('CREATE TABLE IF NOT EXISTS ratings (
            id INT NOT NULL AUTO_INCREMENT,
            order_id INT NOT NULL,
            buyer_id INT NOT NULL,
            seller_id INT NOT NULL,
            stars TINYINT UNSIGNED NOT NULL CHECK (stars >= 1 AND stars <= 5),
            comment TEXT DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uk_rating_order_buyer (order_id, buyer_id),
            KEY idx_rating_seller (seller_id),
            KEY idx_rating_order (order_id),
            FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    } catch (Throwable $e) {
        error_log('VAYUMA ratings table setup unavailable: ' . $e->getMessage());
    }
}

function vayuma_rating_get_average(mysqli $conn, int $sellerId): array {
    vayuma_rating_ensure_tables($conn);
    try {
        $stmt = $conn->prepare(
            'SELECT AVG(stars) AS avg, COUNT(*) AS cnt FROM ratings WHERE seller_id=?'
        );
        $stmt->bind_param('i', $sellerId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return [
            'avg'  => (float)($row['avg'] ?? 0),
            'count' => (int)($row['cnt'] ?? 0),
        ];
    } catch (Throwable $e) {
        error_log('VAYUMA rating average unavailable: ' . $e->getMessage());
        return ['avg' => 0, 'count' => 0];
    }
}

function vayuma_rating_has_rated(mysqli $conn, int $orderId, int $buyerId): bool {
    vayuma_rating_ensure_tables($conn);
    try {
        $stmt = $conn->prepare('SELECT COUNT(*) AS n FROM ratings WHERE order_id=? AND buyer_id=?');
        $stmt->bind_param('ii', $orderId, $buyerId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return (int)($row['n'] ?? 0) > 0;
    } catch (Throwable $e) {
        error_log('VAYUMA rating check unavailable: ' . $e->getMessage());
        return false;
    }
}

function vayuma_rating_save(mysqli $conn, int $orderId, int $buyerId, int $sellerId, int $stars, string $comment = ''): bool {
    vayuma_rating_ensure_tables($conn);
    if ($stars < 1 || $stars > 5) return false;
    try {
        $conn->begin_transaction();
        $stmt = $conn->prepare(
            'INSERT INTO ratings (order_id, buyer_id, seller_id, stars, comment)
             VALUES (?,?,?,?,?)'
        );
        $stmt->bind_param('iiiii', $orderId, $buyerId, $sellerId, $stars, $comment);
        $ok = $stmt->execute();
        $stmt->close();
        $conn->commit();
        return $ok;
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        error_log('VAYUMA rating save unavailable: ' . $e->getMessage());
        return false;
    }
}
