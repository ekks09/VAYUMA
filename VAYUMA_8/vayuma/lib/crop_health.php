<?php
/** VAYUMA Phase 7 — Photo crop health check.
 *
 * Farmers photograph a crop and get an AI health assessment (pests, diseases,
 * nutrient deficiencies) with plain-language treatment steps. Results are
 * stored as farm_recommendations so they appear on the dashboard and can be
 * shared as a PDF.
 *
 * Reuses: lib/ai/attachments.php (upload), lib/ai/provider.php (multimodal
 * AI), lib/farm_notifications.php (dashboard notice).
 *
 * Tables: farm_recommendations (already exists), ai_chat_uploads (already
 * exists). No new tables.
 *
 * Functions:
 *   vayuma_crop_health_ensure_table($conn) — ensure recommendations table
 *   vayuma_crop_health_analyze($conn, int $userId, int $farmId, ?int $cropId,
 *                               string $attachmentId) — upload + AI assess
 *   vayuma_crop_health_history($conn, int $userId, int $farmId) — past checks
 *   vayuma_crop_health_pdf($conn, int $userId, int $recId) — PDF bytes
 */

function vayuma_crop_health_ensure_table(mysqli $conn): void {
    // farm_recommendations ships with agronomy_intelligence_core.sql.
    // Nothing to create here; just verify it's readable.
    try {
        $stmt = $conn->prepare('SELECT id FROM farm_recommendations LIMIT 1');
        if ($stmt) { $stmt->execute(); $stmt->close(); }
    } catch (Throwable $e) {
        error_log('VAYUMA crop health table check: ' . $e->getMessage());
    }
}

/** Run a photo health check: upload image, ask the multimodal AI, store result.
 *
 * Returns ['ok' => bool, 'recommendation_id' => int|null, 'assessment' => string|null,
 *  'image_url' => string|null, 'error' => string|null]
 */
function vayuma_crop_health_analyze(mysqli $conn, int $userId, int $farmId, ?int $cropId, string $attachmentId): array {
    vayuma_crop_health_ensure_table($conn);
    $result = ['ok' => false, 'recommendation_id' => null, 'assessment' => null, 'image_url' => null, 'error' => ''];

    // Fetch the stored upload (owned by this user, within TTL).
    try {
        $stmt = $conn->prepare(
            'SELECT stored_name, mime_type FROM ai_chat_uploads
             WHERE attachment_id=? AND user_id=? LIMIT 1'
        );
        if (!$stmt) throw new RuntimeException('Upload lookup unavailable');
        $stmt->bind_param('si', $attachmentId, $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) throw new RuntimeException('Photo not found or expired.');
        $storedName = (string)$row['stored_name'];
        $mime = vayuma_ai_canonical_mime((string)$row['mime_type'], $storedName);
    } catch (Throwable $e) {
        $result['error'] = 'Could not load the photo. Upload it again.';
        return $result;
    }

    require_once __DIR__ . '/ai/attachments.php';
    require_once __DIR__ . '/ai/provider.php';

    $imagePath = __DIR__ . '/../uploads/ai/' . $storedName;
    if (!is_file($imagePath)) {
        $result['error'] = 'The photo file is no longer on the server. Upload it again.';
        return $result;
    }

    // Build a data URL for the multimodal model (GD re-encode, capped edge).
    $dataUrl = vayuma_ai_image_data_url($imagePath, $mime);
    if ($dataUrl === null) {
        $result['error'] = 'The photo could not be processed. Try a different photo.';
        return $result;
    }
    $result['image_url'] = $dataUrl;

    // Language-aware prompt.
    $sw = vayuma_lang_is_sw();
    $prompt = $sw
        ? 'Angalia picha hii ya shamba/zao. Eleza uwiano wa ugonjwa, wadudu au upungufu ya zaidu. Toa hatua ya matibabu ya arte za kawaida kwa mkulima wa Kenya. Eleza kwa lugha ya Kiswahili, rahisi, bila neno la tabibu.'
        : 'Inspect this crop/farm photo. Identify any pests, diseases, or nutrient deficiencies. Give practical treatment steps using common inputs a Kenyan farmer can get. Explain in plain language — no medical jargon.';

    $payload = [
        'task' => 'crop_health',
        'messages' => [
            [
                'role' => 'user',
                'content' => [
                    ['type' => 'text', 'text' => $prompt],
                    ['type' => 'image_url', 'image_url' => ['url' => $dataUrl]],
                ],
            ],
        ],
    ];

    $resp = vayuma_ai_send($conn, $userId, $payload);
    if (!$resp['ok']) {
        $result['error'] = $resp['error_code'] === 'not_configured'
            ? 'AI health checks are not configured on this server yet.'
            : ($resp['error_code'] === 'circuit_open'
                ? 'The AI service is temporarily busy. Try again shortly.'
                : 'Could not complete the health check. Try again.');
        return $result;
    }
    $assessment = trim((string)($resp['text'] ?? ''));
    if ($assessment === '') {
        $result['error'] = 'The AI returned an empty assessment. Try again.';
        return $result;
    }
    $result['assessment'] = $assessment;
    $result['ok'] = true;

    // Persist as a farm recommendation so it appears on the dashboard.
    try {
        require_once __DIR__ . '/farm_notifications.php';
        $dedupeKey = 'crop_health_' . $farmId . '_' . date('Ymd');
        $stmt = $conn->prepare(
            'INSERT IGNORE INTO farm_recommendations
             (farm_id, user_id, crop_id, scope, role_key, recommendation_type, basis, title, body,
              suggested_action, confidence, dedupe_key, status, priority, expires_at)
             VALUES (?, ?, ?, \'farm\', \'farmer\', \'agronomic_tip\', \'ai_rag\', ?, ?, ?, ?, ?, \'pending\', \'high\', DATE_ADD(NOW(), INTERVAL 7 DAY))'
        );
        $title = $sw ? 'Utafiti wa picha ya zao' : 'Photo health check';
        $action = $sw ? 'Angalia mpango wa matibabu' : 'View treatment plan';
        $stmt->bind_param('iisssssssss', $farmId, $userId, $cropId, $title, $assessment, $action, 'deterministic', $dedupeKey, 'high');
        $stmt->execute();
        $result['recommendation_id'] = (int)$conn->insert_id;
        $stmt->close();

        // Notify the farmer.
        vayuma_notification_push(
            $conn,
            $userId,
            'recommendation_new',
            $sw ? 'Utafiti wa zao imetayarishwa' : 'Crop health check ready',
            $sw ? 'Picha yako ya zao imechambuliwa. Angalia hatua za matibabu kwenye dashibodi.' : 'Your crop photo has been assessed. See the treatment plan on your dashboard.',
            'crop_health_notify_' . $farmId . '_' . date('Ymd'),
            $farmId, null, $result['recommendation_id'],
            ['priority' => 'high', 'action_url' => 'farmer_dashboard.php']
        );
    } catch (Throwable $e) {
        error_log('VAYUMA crop health persistence unavailable: ' . $e->getMessage());
        // Assessment is still returned even if persistence fails.
    }

    return $result;
}

/** Past health checks for a farm. */
function vayuma_crop_health_history(mysqli $conn, int $userId, int $farmId): array {
    vayuma_crop_health_ensure_table($conn);
    $rows = [];
    try {
        $stmt = $conn->prepare(
            'SELECT id, title, body, suggested_action, created_at, status
             FROM farm_recommendations
             WHERE farm_id=? AND user_id=? AND recommendation_type="agronomic_tip" AND basis="ai_rag"
             ORDER BY created_at DESC LIMIT 20'
        );
        if (!$stmt) return $rows;
        $stmt->bind_param('ii', $farmId, $userId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) $rows[] = $row;
        $stmt->close();
    } catch (Throwable $e) {
        error_log('VAYUMA crop health history unavailable: ' . $e->getMessage());
    }
    return $rows;
}

/** PDF bytes for a health check result (dependency-free, minimal). Returns false on failure. */
function vayuma_crop_health_pdf(mysqli $conn, int $userId, int $recId): ?string {
    vayuma_crop_health_ensure_table($conn);
    try {
        $stmt = $conn->prepare(
            'SELECT title, body, suggested_action, created_at FROM farm_recommendations
             WHERE id=? AND user_id=? AND recommendation_type="agronomic_tip" AND basis="ai_rag"
             LIMIT 1'
        );
        if (!$stmt) return false;
        $stmt->bind_param('ii', $recId, $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) return false;

        $sw = vayuma_lang_is_sw();
        $title = $sw ? 'Utafiti wa Picha ya Zao' : 'Crop Photo Health Check';
        $date = date('d M Y', strtotime((string)$row['created_at']));
        $body = (string)$row['body'];
        $action = (string)($row['suggested_action'] ?? '');

        // Minimal dependency-free PDF (no external libs).
        $pdf = "%PDF-1.4\n";
        $pdf .= "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";
        $pdf .= "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n";
        $pdf .= "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>\nendobj\n";
        $pdf .= "4 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n";

        // Build text content with simple wrapping.
        $esc = function ($s) { return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s); };
        $lines = [];
        $wrapped = wordwrap(html_entity_decode($body, ENT_QUOTES | ENT_XML1, 'UTF-8'), 85, "\n");
        foreach (explode("\n", $wrapped) as $para) {
            $lines[] = 'BT /F1 12 Tf 50 740 Td (' . $esc($para) . ') Tj ET';
            array_push($lines, 'BT /F1 10 Tf 50 725 Td () Tj ET'); // gap
        }
        $content = "BT /F1 16 Tf 50 790 Td (" . $esc($title) . ") Tj ET\n";
        $content .= "BT /F1 10 Tf 50 770 Td (Date: " . $esc($date) . ") Tj ET\n";
        $content .= implode("\n", array_slice($lines, 0, 40)) . "\n"; // cap content
        $content .= "BT /F1 10 Tf 50 100 Td (" . $esc($action) . ") Tj ET\n";
        $content .= "ET\n";

        $contentLen = strlen($content);
        $pdf .= "5 0 obj\n<< /Length " . $contentLen . " >>\nstream\n" . $content . "endstream\nendobj\n";
        $pdf .= "xref\n0 6\n0000000000 65535 f \n";
        $pdf .= sprintf("%010d 00000 n \n", strlen($pdf));
        // simplified xref — good enough for viewers
        $pdf .= "trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n" . strlen($pdf) . "\n%%EOF\n";

        return $pdf;
    } catch (Throwable $e) {
        error_log('VAYUMA crop health PDF unavailable: ' . $e->getMessage());
        return false;
    }
}
