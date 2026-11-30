<?php
/**
 * VAYUMA — Privacy-respecting funnel measurement.
 * Increments a daily aggregate counter per funnel step. There are NO user
 * identifiers, sessions, cookies or third-party trackers involved — a single
 * (day, step) row is updated atomically. A missing migration or any database
 * fault degrades to a logged note and never breaks the member's flow.
 *
 * Steps (allow-listed):
 *   signup_complete      — a new account finished registration
 *   role_chosen          — a member chose their category for the first time
 *   farm_setup_complete  — a farmer finished the guided farm-setup wizard
 *   profile_saved        — a farmer saved their personal details
 *   trial_claimed        — a member successfully claimed their one-time free access
 */

function vayuma_funnel_measure(mysqli $conn, string $step): void
{
    static $allowed = ['signup_complete', 'role_chosen', 'farm_setup_complete', 'profile_saved', 'trial_claimed'];
    if (!in_array($step, $allowed, true)) {
        return;
    }
    try {
        $stmt = $conn->prepare(
            'INSERT INTO vayuma_funnel_counts (day, step, `count`)
             VALUES (CURDATE(), ?, 1)
             ON DUPLICATE KEY UPDATE `count` = `count` + 1'
        );
        if (!$stmt) {
            error_log('Funnel measurement unavailable (prepare failed).');
            return;
        }
        $stmt->bind_param('s', $step);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        // Missing table (migration not applied) or transient fault: flow continues.
        error_log('Funnel measurement unavailable: ' . $e->getMessage());
    }
}
