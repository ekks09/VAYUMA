<?php
/**
 * VAYUMA TRIX — Community Trust Engine (Pillar 3).
 *
 * Dynamically computes Reputation & Delivery Reliability scores from completed
 * orders, on-time logistics outcomes and verification status; manages
 * cooperative endorsements and verified produce provenance records.
 *
 * All functions are defensive: a new account or missing data returns sensible
 * zero-history values rather than throwing.
 */

if (!function_exists('vayuma_trust_engine')) {

/** Map a 0-100 score to a badge class + label. */
function vayuma_trust_score_badge(float $score): array
{
    if ($score >= 85) return ['Excellent', 'va-badge--paid'];
    if ($score >= 65) return ['Good', 'va-badge--negotiated'];
    if ($score >= 40) return ['Fair', 'va-badge--warning'];
    return ['Building', 'va-badge--danger'];
}

/**
 * Compute and persist a user's reputation + delivery reliability score.
 * Weights: verification 50%, delivery reliability 30%, activity 20%.
 */
function vayuma_trust_reputation(mysqli $conn, int $userId): array
{
    // Verification status (0 / 60 / 100).
    $verifiedScore = 0;
    $verificationStatus = 'pending';
    try {
        $stmt = $conn->prepare("SELECT verification_status FROM stakeholder_profiles WHERE user_id=? LIMIT 1");
        if ($stmt) { $stmt->bind_param('i', $userId); $stmt->execute(); $row = $stmt->get_result()->fetch_assoc(); $stmt->close();
            $verificationStatus = $row['verification_status'] ?? 'pending';
        }
    } catch (Throwable $e) { /* no profile yet */ }
    if ($verificationStatus === 'verified') $verifiedScore = 100;
    elseif ($verificationStatus === 'pending') $verifiedScore = 40;

    // Completed market orders (transactions + dispute proxy).
    $completed = 0; $cancelled = 0;
    try {
        $stmt = $conn->prepare("SELECT COUNT(*) c FROM market_orders WHERE user_id=? AND status='completed'");
        if ($stmt) { $stmt->bind_param('i', $userId); $stmt->execute(); $completed = (int)($stmt->get_result()->fetch_assoc()['c'] ?? 0); $stmt->close(); }
        $stmt = $conn->prepare("SELECT COUNT(*) c FROM market_orders WHERE user_id=? AND status='cancelled'");
        if ($stmt) { $stmt->bind_param('i', $userId); $stmt->execute(); $cancelled = (int)($stmt->get_result()->fetch_assoc()['c'] ?? 0); $stmt->close(); }
    } catch (Throwable $e) { error_log('VAYUMA trust orders failed: ' . $e->getMessage()); }

    // Completed collaborations (stakeholder offer requests) for logistics reliability.
    $collab = 0;
    try {
        $stmt = $conn->prepare("SELECT COUNT(*) c FROM stakeholder_offer_requests r INNER JOIN stakeholder_offers o ON o.id=r.offer_id WHERE o.provider_id=? AND r.status='completed'");
        if ($stmt) { $stmt->bind_param('i', $userId); $stmt->execute(); $collab = (int)($stmt->get_result()->fetch_assoc()['c'] ?? 0); $stmt->close(); }
    } catch (Throwable $e) { error_log('VAYUMA trust collaborations failed: ' . $e->getMessage()); }

    $transactionCount = $completed + $collab;
    $total = $transactionCount + $cancelled;
    $disputeRate = $total > 0 ? round(($cancelled / $total) * 100, 1) : 0.0;
    // Delivery reliability: on-time proxy = completions / total; new accounts
    // with zero history start neutral at 70 and grow with verified activity.
    $deliveryReliability = $total > 0 ? round((($completed + $collab) / $total) * 100, 1) : 70.0;
    $deliveryReliability = max(0.0, min(100.0, $deliveryReliability));

    // Activity factor: scales with verified transactions, capped.
    $activity = min(100.0, 40.0 + $transactionCount * 8.0);

    $overall = round((($verifiedScore * 0.5) + ($deliveryReliability * 0.3) + ($activity * 0.2)), 1);
    $overall = max(0.0, min(100.0, $overall));

    // Persist.
    try {
        $stmt = $conn->prepare(
            'INSERT INTO stakeholder_reputation (user_id, overall_score, delivery_reliability_rate, transaction_count, dispute_rate, last_calculated_at)
             VALUES (?,?,?,?,?,NOW())
             ON DUPLICATE KEY UPDATE overall_score=VALUES(overall_score), delivery_reliability_rate=VALUES(delivery_reliability_rate),
               transaction_count=VALUES(transaction_count), dispute_rate=VALUES(dispute_rate), last_calculated_at=VALUES(last_calculated_at)'
        );
        $stmt->bind_param('isdsd', $userId, $overall, $deliveryReliability, $transactionCount, $disputeRate);
        $stmt->execute(); $stmt->close();
    } catch (Throwable $e) { error_log('VAYUMA trust persist failed: ' . $e->getMessage()); }

    return [
        'user_id' => $userId,
        'overall_score' => $overall,
        'delivery_reliability_rate' => $deliveryReliability,
        'transaction_count' => $transactionCount,
        'dispute_rate' => $disputeRate,
        'verification_status' => $verificationStatus,
        'badge' => vayuma_trust_score_badge($overall),
    ];
}

/** Fetch a user's cached reputation row (computes if missing). */
function vayuma_trust_reputation_row(mysqli $conn, int $userId): array
{
    try {
        $stmt = $conn->prepare('SELECT * FROM stakeholder_reputation WHERE user_id=? LIMIT 1');
        if ($stmt) { $stmt->bind_param('i', $userId); $stmt->execute(); $row = $stmt->get_result()->fetch_assoc(); $stmt->close();
            if ($row) { $row['badge'] = vayuma_trust_score_badge((float)$row['overall_score']); return $row; }
        }
    } catch (Throwable $e) { /* compute below */ }
    return vayuma_trust_reputation($conn, $userId);
}

/** Active endorsements received by a user. */
function vayuma_trust_endorsements(mysqli $conn, int $userId): array
{
    $out = [];
    try {
        $stmt = $conn->prepare(
            "SELECT ce.id, ce.cooperative_id, ce.endorsement_type, ce.notes, ce.created_at, u.full_name AS cooperative_name
             FROM cooperative_endorsements ce
             INNER JOIN users u ON u.id = ce.cooperative_id
             WHERE ce.endorsed_user_id=? AND ce.status='active'
             ORDER BY ce.created_at DESC"
        );
        $stmt->bind_param('i', $userId); $stmt->execute();
        while ($row = $stmt->get_result()->fetch_assoc()) $out[] = $row;
        $stmt->close();
    } catch (Throwable $e) { error_log('VAYUMA trust endorsements load failed: ' . $e->getMessage()); }
    return $out;
}

/** Create a cooperative endorsement. Returns ['ok'=>bool,'error'=>string]. */
function vayuma_trust_endorse_create(mysqli $conn, int $cooperativeId, int $endorsedUserId, string $type, string $notes): array
{
    $type = trim($type) !== '' ? trim($type) : 'trusted_partner';
    if ($cooperativeId <= 0 || $endorsedUserId <= 0 || $cooperativeId === $endorsedUserId) {
        return ['ok' => false, 'error' => 'Choose a valid cooperative and member.'];
    }
    try {
        $stmt = $conn->prepare(
            "INSERT INTO cooperative_endorsements (cooperative_id, endorsed_user_id, endorsement_type, notes, status)
             VALUES (?,?,?,?,'active')
             ON DUPLICATE KEY UPDATE status='active', notes=VALUES(notes)"
        );
        $stmt->bind_param('iiss', $cooperativeId, $endorsedUserId, $type, $notes);
        $stmt->execute(); $stmt->close();
        return ['ok' => true, 'error' => ''];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'The endorsement could not be created.'];
    }
}

/** Revoke an endorsement. */
function vayuma_trust_endorse_revoke(mysqli $conn, int $cooperativeId, int $endorsedUserId, string $type): bool
{
    try {
        $stmt = $conn->prepare("UPDATE cooperative_endorsements SET status='revoked' WHERE cooperative_id=? AND endorsed_user_id=? AND endorsement_type=? AND status='active'");
        $stmt->bind_param('iis', $cooperativeId, $endorsedUserId, $type);
        $ok = $stmt->execute(); $stmt->close();
        return $ok;
    } catch (Throwable $e) {
        error_log('VAYUMA trust endorse revoke failed: ' . $e->getMessage());
        return false;
    }
}

/** Build a verification hash for a provenance record. */
function vayuma_trust_provenance_hash(string $batchCode, int $farmerId, string $crop, string $harvestDate): string
{
    return hash('sha256', $batchCode . '|' . $farmerId . '|' . strtolower($crop) . '|' . $harvestDate . '|' . time());
}

/** Generate a short, unique batch code. */
function vayuma_trust_batch_code(mysqli $conn, int $farmerId): string
{
    for ($i = 0; $i < 5; $i++) {
        $code = 'VP-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
        try {
            $stmt = $conn->prepare('SELECT 1 FROM produce_provenance_records WHERE batch_code=? LIMIT 1');
            $stmt->bind_param('s', $code); $stmt->execute();
            if (!$stmt->get_result()->fetch_row()) { $stmt->close(); return $code; }
            $stmt->close();
        } catch (Throwable $e) { return $code; }
    }
    return 'VP-' . strtoupper(substr(bin2hex(random_bytes(6)), 0, 10));
}

/** Create a provenance record (pending). Returns ['ok'=>bool,'id'=>int,'code'=>string,'error'=>string]. */
function vayuma_trust_provenance_create(mysqli $conn, int $farmerId, string $crop, string $harvestDate, string $farmLocation, array $inputLogs): array
{
    $crop = trim($crop);
    if ($farmerId <= 0 || $crop === '') {
        return ['ok' => false, 'id' => 0, 'code' => '', 'error' => 'Crop and farmer are required.'];
    }
    $code = vayuma_trust_batch_code($conn, $farmerId);
    $hash = vayuma_trust_provenance_hash($code, $farmerId, $crop, $harvestDate);
    $logsJson = json_encode($inputLogs, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    try {
        $stmt = $conn->prepare(
            "INSERT INTO produce_provenance_records (batch_code, farmer_id, crop_type, harvest_date, farm_location, input_logs_json, verification_hash, status)
             VALUES (?,?,?,?,?,?,?,'pending')"
        );
        $harvest = $harvestDate !== '' ? $harvestDate : null;
        $stmt->bind_param('sisssss', $code, $farmerId, $crop, $harvest, $farmLocation !== '' ? $farmLocation : null, $logsJson, $hash);
        $stmt->execute(); $id = (int)$stmt->insert_id; $stmt->close();
        return ['ok' => true, 'id' => $id, 'code' => $code, 'error' => ''];
    } catch (Throwable $e) {
        return ['ok' => false, 'id' => 0, 'code' => $code, 'error' => 'The produce record could not be saved.'];
    }
}

/** Lookup a provenance record by batch code. */
function vayuma_trust_provenance_lookup(mysqli $conn, string $batchCode): ?array
{
    try {
        $stmt = $conn->prepare(
            "SELECT p.*, u.full_name AS farmer_name
             FROM produce_provenance_records p
             INNER JOIN users u ON u.id = p.farmer_id
             WHERE p.batch_code=? LIMIT 1"
        );
        $stmt->bind_param('s', $batchCode); $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc(); $stmt->close();
        if ($row) { $row['input_logs'] = json_decode($row['input_logs_json'] ?? '[]', true); return $row; }
    } catch (Throwable $e) { error_log('VAYUMA provenance lookup failed: ' . $e->getMessage()); }
    return null;
}

/** A farmer's own provenance records. */
function vayuma_trust_provenance_for_farmer(mysqli $conn, int $userId, int $limit = 20): array
{
    $out = [];
    try {
        $stmt = $conn->prepare(
            "SELECT * FROM produce_provenance_records WHERE farmer_id=? ORDER BY created_at DESC LIMIT ?"
        );
        $stmt->bind_param('ii', $userId, $limit); $stmt->execute();
        while ($row = $stmt->get_result()->fetch_assoc()) { $row['input_logs'] = json_decode($row['input_logs_json'] ?? '[]', true); $out[] = $row; }
        $stmt->close();
    } catch (Throwable $e) { error_log('VAYUMA provenance list failed: ' . $e->getMessage()); }
    return $out;
}

/** Mark a provenance record verified (farmer-scoped) and set the verification hash. */
function vayuma_trust_provenance_verify(mysqli $conn, int $userId, int $recordId): bool
{
    try {
        $stmt = $conn->prepare("UPDATE produce_provenance_records SET status='verified', verification_hash=CONCAT(verification_hash,'|verified') WHERE id=? AND farmer_id=? AND status='pending'");
        $stmt->bind_param('ii', $recordId, $userId);
        $ok = $stmt->execute(); $stmt->close();
        return $ok;
    } catch (Throwable $e) {
        error_log('VAYUMA provenance verify failed: ' . $e->getMessage());
        return false;
    }
}

}
