<?php
/**
 * VAYUMA TRIX — AI Copilot Grounding (Pillar 2).
 *
 * Queries the signed-in user's real farm records (farms, crops, stages,
 * disease checks, produce provenance, predictive alerts) from TiDB and builds
 * a context block injected into the LLM system context so answers cite the
 * farmer's actual history rather than generic guidance.
 *
 * Privacy: a brief farm summary (crop + county) is always included for the
 * signed-in user's own Copilot. Detailed records (disease checks, provenance,
 * alerts) are included only when the client opts in via share_farm_records.
 */

if (!function_exists('vayuma_ai_grounding')) {

/** Build the grounded farm-records context for a user. */
function vayuma_ai_ground_farm_records(mysqli $conn, int $userId, bool $detailed = false): array
{
    $context = [];
    $contextUsed = [];

    // Always-on brief summary: active farms, crops, counties.
    $farms = [];
    try {
        $stmt = $conn->prepare("SELECT farm_name, crop_name, county, sub_county, planting_date, farm_size, farm_size_unit FROM farms WHERE user_id=? AND is_active=1 ORDER BY id DESC LIMIT 5");
        if ($stmt) { $stmt->bind_param('i', $userId); $stmt->execute();
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $f) {
                $farms[] = sprintf('%s (%s) in %s%s', $f['farm_name'], $f['crop_name'], $f['county'], $f['sub_county'] ? ', ' . $f['sub_county'] : '');
            }
            $stmt->close();
        }
    } catch (Throwable $e) { error_log('VAYUMA AI grounding farms failed: ' . $e->getMessage()); }
    if ($farms !== []) {
        $context['Signed-in user active farms (VAYUMA records)'] = $farms;
        $contextUsed[] = 'Active farms: ' . implode('; ', $farms);
    } else {
        $contextUsed[] = 'No active farm records on file';
    }

    if (!$detailed) {
        return ['context' => $context, 'context_used' => $contextUsed];
    }

    // Detailed: produce provenance records.
    try {
        $prov = vayuma_trust_provenance_for_farmer($conn, $userId, 5);
        if ($prov !== []) {
            $lines = [];
            foreach ($prov as $p) { $lines[] = sprintf('%s — %s (%s)', $p['batch_code'], $p['crop_type'], ucfirst((string)$p['status'])); }
            $context['Verified produce provenance records'] = $lines;
            $contextUsed[] = 'Provenance records: ' . implode('; ', $lines);
        } else {
            $contextUsed[] = 'No verified produce records';
        }
    } catch (Throwable $e) { $contextUsed[] = 'Provenance history unavailable'; }

    // Detailed: active predictive alerts.
    try {
        require_once __DIR__ . '/predictive_engine.php';
        $alerts = vayuma_predictive_for_user($conn, $userId, 5);
        if ($alerts !== []) {
            $lines = [];
            foreach ($alerts as $a) {
                $p = $a['payload'] ?? [];
                $lines[] = sprintf('%s (%s): %s', ucfirst(str_replace('_', ' ', (string)$a['alert_category'])), $a['severity'], (string)($p['headline'] ?? 'active alert'));
            }
            $context['Active predictive alerts'] = $lines;
            $contextUsed[] = 'Active predictive alerts: ' . implode('; ', $lines);
        } else {
            $contextUsed[] = 'No active predictive alerts';
        }
    } catch (Throwable $e) { $contextUsed[] = 'Predictive alerts unavailable'; }

    return ['context' => $context, 'context_used' => $contextUsed];
}

/** Build up to 3 proactive Copilot prompt suggestions from predictive alerts. */
function vayuma_ai_proactive_suggestions(mysqli $conn, int $userId): array
{
    return vayuma_predictive_proactive_prompts($conn, $userId, (string)($_SESSION['role'] ?? ''));
}

/** Normalise a client-supplied language to a supported Copilot language. */
function vayuma_ai_normalize_language(string $language): string
{
    $language = strtolower(trim($language));
    if ($language === 'sheng') return 'sheng';
    if ($language === 'sw' || $language === 'ki') return 'sw';
    return 'en';
}

/** Language instruction for the system prompt. */
function vayuma_ai_language_instruction(string $language): string
{
    if ($language === 'sw') return 'Answer in clear, natural Kiswahili.';
    if ($language === 'sheng') return 'Answer in clear, natural Sheng (Kenyan Swahili-English blend), using familiar farming terms.';
    return 'Answer in clear English.';
}

}
