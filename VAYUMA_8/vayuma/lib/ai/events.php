<?php
/**
 * VAYUMA — Platform event publisher (Phase 7, Milestone 7.1 infrastructure).
 *
 * Modules publish real operational moments here; deterministic evaluators
 * (Milestone 7.3) consume them. Publishing is fire-and-forget safe: a missing
 * migration or DB fault degrades to a logged note and NEVER breaks the
 * member's flow. Dedupe is (event_type, payload_md5) — the same logical event
 * inserted twice returns false and does not duplicate. Publishers that may
 * legitimately recur include a date/nonce in the payload.
 *
 * Only events that exist in the actual application may be added to the
 * allow-list below. No artificial monitoring for nonexistent modules.
 */

const VAYUMA_AI_EVENT_TYPES = [
    // Identity and onboarding
    'account_registered',
    'role_chosen',
    'onboarding_step_completed',
    'farm_setup_completed',
    'profile_saved',
    // Farm management
    'farm_registered',
    'crop_registered',
    'farm_activity_recorded',
    // Marketplace
    'listing_created',
    'listing_updated',
    'listing_paused',
    'listing_reactivated',
    'listing_removed',
    'order_requested',
    'order_accepted',
    'order_rejected',
    'order_cancelled',
    // Calendar
    'activity_completed',
    'activity_skipped',
    // Subscriptions
    'trial_claimed',
    'trial_expired',
    'subscription_activated',
    'payment_recorded',
    // Stakeholder operations
    'delivery_requested',
];

function vayuma_ai_event_publish(
    $conn,
    string $eventType,
    ?int $actorUserId,
    string $entityType = '',
    ?int $entityId = null,
    array $payload = []
): bool {
    if (!in_array($eventType, VAYUMA_AI_EVENT_TYPES, true)) {
        error_log('AI event rejected (not allow-listed): ' . $eventType);
        return false;
    }
    if ($actorUserId !== null && $actorUserId < 1) $actorUserId = null;
    $payloadJson = $payload === [] ? '' : json_encode($payload, JSON_UNESCAPED_UNICODE);
    // The dedupe key covers WHO and WHAT, not only the payload: otherwise one
    // member's 'farm_setup_completed' (empty payload) would block everyone
    // else's, and two crops registered on the same farm would collide.
    $payloadJson = ($actorUserId ?? 0) . '|' . $entityType . '|' . ($entityId ?? 0) . '|' . $payloadJson;
    $md5 = md5($payloadJson);
    try {
        $stmt = $conn->prepare(
            'INSERT INTO ai_platform_events (event_type, actor_user_id, entity_type, entity_id, payload_md5)
             VALUES (?,?,?,?,?)'
        );
        if (!$stmt) {
            error_log('AI event publish unavailable (prepare failed).');
            return false;
        }
        $stmt->bind_param('sissi', $eventType, $actorUserId, $entityType, $entityId, $md5);
        $stmt->execute();
        $inserted = $stmt->affected_rows === 1;
        $stmt->close();
        return $inserted;
    } catch (Throwable $e) {
        error_log('AI event publish unavailable: ' . $e->getMessage());
        return false;
    }
}
