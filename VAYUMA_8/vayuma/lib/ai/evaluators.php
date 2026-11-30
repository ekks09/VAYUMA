<?php
/**
 * VAYUMA — Deterministic platform evaluators (Phase 7, Milestone 7.3).
 *
 * Consumes pending ai_platform_events for ONE member at a time (opportunistic
 * sync on dashboard load — no cron dependency, no queue infrastructure) and
 * turns known conditions into recommendations via deterministic rules only.
 * The LLM is never required for this path (the standing rule: deterministic
 * rules compute, AI interprets).
 *
 * Safety properties:
 *   - every rule reads only the member's own rows (user-scoped SQL);
 *   - recommendations dedupe via existing dedupe keys (idempotent reruns);
 *   - an event is marked done/failed AFTER its rule ran; failed rows stop
 *     retrying (attempts guard) and surface on the admin AI dashboard;
 *   - a missing migration degrades to a logged note — never breaks a page;
 *   - rules exist ONLY for events that the real modules publish.
 */

require_once __DIR__ . '/events.php';
require_once __DIR__ . '/../farm_notifications.php';

const VAYUMA_AI_EVALUATOR_BATCH = 10;

/** Insert one account-scope recommendation (dedupe-keyed, failure-safe). */
function vayuma_ai_recommendation_upsert(
    mysqli $conn,
    int $userId,
    string $role,
    string $type,
    string $title,
    string $body,
    string $suggestedAction,
    string $dedupeKey,
    string $priority = 'normal',
    int $cropId = null,
    ?string $expiresAt = null
): bool {
    try {
        $stmt = $conn->prepare(
            'INSERT IGNORE INTO farm_recommendations
                (farm_id, user_id, crop_id, scope, role_key, recommendation_type, basis, title, body,
                 suggested_action, confidence, dedupe_key, status, priority, expires_at)
             VALUES (NULL, ?, ?, \'account\', ?, ?, \'deterministic_rule\', ?, ?, ?, ?, ?, \'pending\', ?, ?)'
        );
        if (!$stmt) {
            error_log('AI recommendation storage unavailable (prepare failed — has ai_intelligence_core.sql been applied?).');
            return false;
        }
        $confidence = 'deterministic';
        $stmt->bind_param('iissssssssss', $userId, $cropId, $role, $type, $title, $body, $suggestedAction, $confidence, $dedupeKey, $priority, $expiresAt);
        $stmt->execute();
        $inserted = $stmt->affected_rows === 1;
        $stmt->close();
        return $inserted;
    } catch (Throwable $e) {
        error_log('AI recommendation storage unavailable: ' . $e->getMessage());
        return false;
    }
}

function vayuma_ai_event_mark(mysqli $conn, int $eventId, int $userId, string $result, string $note): void
{
    try {
        $stmt = $conn->prepare(
            'UPDATE ai_platform_events
             SET processing_result = ?, processed_at = NOW(), processing_note = ?, attempts = attempts + 1
             WHERE id = ? AND actor_user_id = ?'
        );
        if (!$stmt) return;
        $stmt->bind_param('ssii', $result, $note, $eventId, $userId);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        error_log('AI event mark unavailable: ' . $e->getMessage());
    }
}

/**
 * Process this member's pending events. Called opportunistically from the
 * member's own dashboard (small LIMIT keeps page time negligible).
 */
function vayuma_ai_evaluator_sync(mysqli $conn, int $userId, string $role): void
{
    if ($userId < 1) return;
    try {
        $stmt = $conn->prepare(
            'SELECT id, event_type, entity_type, entity_id FROM ai_platform_events
             WHERE processing_result = \'pending\' AND actor_user_id = ? AND attempts < 5
             ORDER BY id ASC LIMIT ' . VAYUMA_AI_EVALUATOR_BATCH
        );
        if (!$stmt) return; // migration not applied yet: nothing to do, silently
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $events = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    } catch (Throwable $e) {
        error_log('AI evaluator sync unavailable: ' . $e->getMessage());
        return;
    }

    foreach ($events as $event) {
        $type = (string)$event['event_type'];
        $entityId = $event['entity_id'] !== null ? (int)$event['entity_id'] : null;

        if ($role === 'farmer' && $type === 'crop_registered' && $entityId !== null) {
            // Verify the crop still exists on THIS member's farm before advising.
            try {
                $check = $conn->prepare(
                    'SELECT fc.crop_name FROM farm_crops fc INNER JOIN farms f ON f.id = fc.farm_id
                     WHERE fc.id = ? AND f.user_id = ? LIMIT 1'
                );
                $cropName = null;
                if ($check) {
                    $check->bind_param('ii', $entityId, $userId);
                    $check->execute();
                    $row = $check->get_result()->fetch_assoc();
                    $check->close();
                    $cropName = $row['crop_name'] ?? null;
                }
                if ($cropName !== null) {
                    $ok = vayuma_ai_recommendation_upsert(
                        $conn,
                        $userId,
                        $role,
                        'marketplace_opportunity',
                        sprintf(t('eval_listing_opportunity_title'), $cropName),
                        sprintf(t('eval_listing_opportunity_body'), $cropName),
                        t('eval_listing_opportunity_action'),
                        'listing_opportunity_crop_' . $entityId
                    );
                    vayuma_ai_event_mark($conn, (int)$event['id'], $userId, 'done', $ok ? 'listing_opportunity' : 'deduped_or_storage_unavailable');
                } else {
                    vayuma_ai_event_mark($conn, (int)$event['id'], $userId, 'done', 'crop no longer present');
                }
            } catch (Throwable $e) {
                vayuma_ai_event_mark($conn, (int)$event['id'], $userId, 'failed', 'rule error');
                error_log('AI evaluator crop rule unavailable: ' . $e->getMessage());
            }
            continue;
        }

        if ($role === 'farmer' && $type === 'order_accepted' && $entityId !== null) {
            try {
                $ok = vayuma_ai_recommendation_upsert(
                    $conn,
                    $userId,
                    $role,
                    'operational_reminder',
                    sprintf(t('eval_order_followup_title'), $entityId),
                    t('eval_order_followup_body'),
                    t('eval_order_followup_action'),
                    'order_followup_' . $entityId
                );
                vayuma_ai_event_mark($conn, (int)$event['id'], $userId, 'done', $ok ? 'order_followup' : 'deduped_or_storage_unavailable');
            } catch (Throwable $e) {
                vayuma_ai_event_mark($conn, (int)$event['id'], $userId, 'failed', 'rule error');
                error_log('AI evaluator order rule unavailable: ' . $e->getMessage());
            }
            continue;
        }

        // Published but no deterministic rule for this member's role yet:
        // mark done with an honest note (never left pending forever).
        vayuma_ai_event_mark($conn, (int)$event['id'], $userId, 'done', 'no deterministic rule for this role');
    }
}
