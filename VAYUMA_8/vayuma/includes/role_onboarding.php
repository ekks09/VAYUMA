<?php
/**
 * VAYUMA TRIX — Role-Aware Onboarding (Pillar 1).
 *
 * Defines role-specific setup steps derived from vayuma_role_route() so each
 * stakeholder completes a setup built for their job (fleet/routes for
 * transporters, coverage zones for insurers, farm plots for farmers,
 * procurement for buyers, etc.) and tracks completion % + skipped/active status.
 */

if (!function_exists('vayuma_role_onboarding')) {

/**
 * Role-specific onboarding steps. Each step: key, label, description, href.
 * The 'action' key marks the single primary step for that role.
 */
function vayuma_role_onboarding_steps(string $role): array
{
    $role = strtolower(trim($role));
    $steps = [
        'farmer' => [
            ['key' => 'farm', 'label' => 'Add your farm plot', 'description' => 'Record your farm location, size and watering method so VAYUMA can plan for your land.', 'href' => 'farms.php', 'action' => true],
            ['key' => 'crop', 'label' => 'Set your crop & planting date', 'description' => 'Choose your crop and planting date to unlock stage-based tasks and guidance.', 'href' => 'crop_calendar.php', 'action' => false],
            ['key' => 'weather', 'label' => 'Check your weather guidance', 'description' => 'See today\'s conditions and risk level for your county.', 'href' => 'climate.php', 'action' => false],
            ['key' => 'market', 'label' => 'Browse the input marketplace', 'description' => 'Find seeds, fertilizer and tools tailored to your farm.', 'href' => 'marketplace.php', 'action' => false],
        ],
        'buyer' => [
            ['key' => 'preferences', 'label' => 'Set your sourcing preferences', 'description' => 'Define what produce and volumes you want to source.', 'href' => 'buyer_profile.php', 'action' => true],
            ['key' => 'browse', 'label' => 'Browse available produce', 'description' => 'Explore verified produce listings from farmers and cooperatives.', 'href' => 'market_connect.php', 'action' => false],
            ['key' => 'order', 'label' => 'Place your first order', 'description' => 'Buy produce or inputs and track delivery through VAYUMA.', 'href' => 'my_orders.php', 'action' => false],
        ],
        'transport_provider' => [
            ['key' => 'area', 'label' => 'Set your service area & routes', 'description' => 'Define the regions and routes you can serve for logistics jobs.', 'href' => 'transport_profile.php', 'action' => true],
            ['key' => 'capacity', 'label' => 'Set vehicle capacity', 'description' => 'Record your vehicle capacity so matching jobs fit your setup.', 'href' => 'transport_profile.php', 'action' => false],
            ['key' => 'jobs', 'label' => 'Accept a logistics job', 'description' => 'Browse and accept delivery jobs that match your routes.', 'href' => 'stakeholder_requests.php', 'action' => false],
        ],
        'insurance_provider' => [
            ['key' => 'coverage', 'label' => 'Define your coverage zones', 'description' => 'Set the regions and crops you can insure.', 'href' => 'insurance_provider_profile.php', 'action' => true],
            ['key' => 'risk', 'label' => 'Review farmer risk profiles', 'description' => 'See risk scoring and claim opportunities for farmers in your zones.', 'href' => 'stakeholder_requests.php', 'action' => false],
            ['key' => 'policies', 'label' => 'Publish an insurance offer', 'description' => 'Publish an offer so farmers can request coverage.', 'href' => 'stakeholder_offers.php', 'action' => false],
        ],
        'cooperative' => [
            ['key' => 'criteria', 'label' => 'Set membership criteria', 'description' => 'Define how members join your cooperative.', 'href' => 'cooperative_profile.php', 'action' => true],
            ['key' => 'members', 'label' => 'Invite & manage members', 'description' => 'Add members and manage your cooperative roster.', 'href' => 'stakeholder_directory.php', 'action' => false],
            ['key' => 'endorse', 'label' => 'Endorse trusted partners', 'description' => 'Endorse verified members to build the trust network.', 'href' => 'cooperative_endorse.php', 'action' => false],
        ],
        'input_supplier' => [
            ['key' => 'inputs', 'label' => 'List your input products', 'description' => 'Add the seeds, fertilizer and tools you supply to the marketplace.', 'href' => 'admin_market_products.php', 'action' => true],
            ['key' => 'inventory', 'label' => 'Manage your inventory', 'description' => 'Set stock levels and low-stock thresholds.', 'href' => 'admin_market_inventory.php', 'action' => false],
            ['key' => 'orders', 'label' => 'Track supplier orders', 'description' => 'Review and fulfill marketplace orders from farmers.', 'href' => 'admin_market_orders.php', 'action' => false],
        ],
    ];
    if (isset($steps[$role])) return $steps[$role];
    // Generic default for any other role.
    return [
        ['key' => 'profile', 'label' => 'Complete your profile', 'description' => 'Finish your stakeholder profile so VAYUMA can personalize your workspace.', 'href' => 'profile.php', 'action' => true],
        ['key' => 'verify', 'label' => 'Verify your identity', 'description' => 'Verification unlocks trust-sensitive features across VAYUMA.', 'href' => 'admin_verification.php', 'action' => false],
        ['key' => 'explore', 'label' => 'Explore your dashboard', 'description' => 'Discover the tools and opportunities available to your role.', 'href' => vayuma_role_route($role, 'dashboard') ?? 'dashboard.php', 'action' => false],
    ];
}

/** Fetch (or create) the onboarding state row for a user+role. */
function vayuma_role_onboarding_state(mysqli $conn, int $userId, string $role): array
{
    $role = strtolower(trim($role));
    try {
        $stmt = $conn->prepare('SELECT * FROM user_onboarding_state WHERE user_id=? AND role=? LIMIT 1');
        if ($stmt) { $stmt->bind_param('is', $userId, $role); $stmt->execute(); $row = $stmt->get_result()->fetch_assoc(); $stmt->close();
            if ($row) {
                $row['completed_steps'] = json_decode($row['completed_steps'] ?? '[]', true);
                $row['skipped_steps'] = json_decode($row['skipped_steps'] ?? '[]', true);
                return $row;
            }
        }
    } catch (Throwable $e) { error_log('VAYUMA onboarding load failed: ' . $e->getMessage()); }
    // Create initial state.
    $steps = vayuma_role_onboarding_steps($role);
    try {
        $stmt = $conn->prepare('INSERT INTO user_onboarding_state (user_id, role, current_step, completion_percent, status) VALUES (?,?,?,0,"in_progress")');
        $stmt->bind_param('iss', $userId, $role, $steps[0]['key']); $stmt->execute(); $stmt->close();
        $stmt = $conn->prepare('SELECT * FROM user_onboarding_state WHERE user_id=? AND role=? LIMIT 1');
        $stmt->bind_param('is', $userId, $role); $stmt->execute(); $row = $stmt->get_result()->fetch_assoc(); $stmt->close();
        if ($row) { $row['completed_steps'] = []; $row['skipped_steps'] = []; return $row; }
    } catch (Throwable $e) { error_log('VAYUMA onboarding create failed: ' . $e->getMessage()); }
    return ['user_id' => $userId, 'role' => $role, 'current_step' => $steps[0]['key'], 'completed_steps' => [], 'skipped_steps' => [], 'completion_percent' => 0, 'status' => 'in_progress'];
}

/** Recompute completion percent + status from completed steps. */
function vayuma_role_onboarding_percent(array $state, array $steps): int
{
    $completed = $state['completed_steps'] ?? [];
    if (!is_array($completed)) $completed = [];
    $count = count($steps);
    if ($count === 0) return 0;
    return (int)round((count(array_filter($completed, static fn($k) => in_array($k, array_column($steps, 'key'), true))) / $count) * 100);
}

/** Mark a step complete; advances current_step and status. */
function vayuma_role_onboarding_complete_step(mysqli $conn, int $userId, string $role, string $stepKey): array
{
    $role = strtolower(trim($role));
    $steps = vayuma_role_onboarding_steps($role);
    $stepKeys = array_column($steps, 'key');
    if (!in_array($stepKey, $stepKeys, true)) {
        return ['ok' => false, 'error' => 'Unknown onboarding step.', 'percent' => 0, 'status' => 'in_progress'];
    }
    $state = vayuma_role_onboarding_state($conn, $userId, $role);
    $completed = $state['completed_steps'] ?? [];
    if (!is_array($completed)) $completed = [];
    $completed[$stepKey] = true;
    $skipped = $state['skipped_steps'] ?? [];
    if (!is_array($skipped)) $skipped = [];

    // Advance current_step to the next incomplete step.
    $next = null;
    foreach ($steps as $s) {
        if (!isset($completed[$s['key']]) && !isset($skipped[$s['key']])) { $next = $s['key']; break; }
    }
    if ($next === null) $next = 'complete';
    $percent = vayuma_role_onboarding_percent(['completed_steps' => $completed], $steps);
    $status = $percent >= 100 ? 'completed' : 'in_progress';

    try {
        $stmt = $conn->prepare(
            'UPDATE user_onboarding_state SET current_step=?, completed_steps=?, skipped_steps=?, completion_percent=?, status=? WHERE user_id=? AND role=?'
        );
        $stmt->bind_param('sssisis', $next, json_encode($completed, JSON_UNESCAPED_UNICODE), json_encode($skipped, JSON_UNESCAPED_UNICODE), $percent, $status, $userId, $role);
        $stmt->execute(); $stmt->close();
    } catch (Throwable $e) { error_log('VAYUMA onboarding update failed: ' . $e->getMessage()); }
    return ['ok' => true, 'error' => '', 'percent' => $percent, 'status' => $status, 'current_step' => $next];
}

/** Skip a step (records it, does not count toward completion). */
function vayuma_role_onboarding_skip_step(mysqli $conn, int $userId, string $role, string $stepKey): array
{
    $role = strtolower(trim($role));
    $steps = vayuma_role_onboarding_steps($role);
    $stepKeys = array_column($steps, 'key');
    if (!in_array($stepKey, $stepKeys, true)) return ['ok' => false, 'error' => 'Unknown onboarding step.'];
    $state = vayuma_role_onboarding_state($conn, $userId, $role);
    $skipped = $state['skipped_steps'] ?? [];
    if (!is_array($skipped)) $skipped = [];
    $skipped[$stepKey] = true;
    try {
        $stmt = $conn->prepare('UPDATE user_onboarding_state SET skipped_steps=? WHERE user_id=? AND role=?');
        $stmt->bind_param('sis', json_encode($skipped, JSON_UNESCAPED_UNICODE), $userId, $role);
        $stmt->execute(); $stmt->close();
    } catch (Throwable $e) { error_log('VAYUMA onboarding skip failed: ' . $e->getMessage()); }
    return ['ok' => true, 'error' => ''];
}

}
