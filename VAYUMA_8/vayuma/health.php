<?php
// Keep Render's default liveness check independent of database availability.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$check = (string)($_GET['check'] ?? '');
if (!in_array($check, ['db', 'onboarding'], true)) {
    echo json_encode(['status' => 'ok', 'database' => 'not_checked']);
    exit;
}

// Optional readiness check uses exactly the application's verified TLS path.
// It returns only generic state; connection details and exceptions stay private.
$vayumaDbReadinessProbe = true;
$connected = (require __DIR__ . '/config/db.php') !== false;
if (!$connected) {
    http_response_code(503);
    echo json_encode(['status' => 'unavailable', 'database' => 'unavailable']);
    exit;
}
try {
    $result = $conn->query('SELECT 1');
    if (!$result || !$result->fetch_row()) throw new RuntimeException('Database readiness query failed');
    $result->free();
    if ($check === 'onboarding') {
        require_once __DIR__ . '/includes/onboarding_config.php';
        $schemaReady = vayuma_onboarding_schema_ready($conn, true);
        $farmerSetupReady = true;
        foreach (['farms', 'farm_locations', 'farm_crops', 'farmer_onboarding_progress'] as $table) {
            if (!vayuma_schema_has_table($conn, $table)) { $farmerSetupReady = false; break; }
        }
        $staffReady = $schemaReady && vayuma_onboarding_staff_key_configured();
        $claimEnabled = vayuma_onboarding_claim_enabled();
        $claimReady = $claimEnabled && $schemaReady && vayuma_onboarding_id_key_configured();
        $ready = $staffReady && $farmerSetupReady && (!$claimEnabled || $claimReady);
        if (!$ready) {
            http_response_code(503);
            error_log('VAYUMA onboarding readiness failed: ' . (!$schemaReady || !$farmerSetupReady ? 'schema' : 'configuration'));
        }
        $conn->close();
        echo json_encode([
            'status' => $ready ? 'ok' : 'unavailable',
            'database' => 'connected',
            'staff' => $staffReady ? 'ready' : 'unavailable',
            'farmer_setup' => $farmerSetupReady ? 'ready' : 'unavailable',
            'claim' => !$claimEnabled ? 'disabled' : ($claimReady ? 'ready' : 'unavailable'),
        ]);
        exit;
    }
    $conn->close();
    echo json_encode(['status' => 'ok', 'database' => 'connected']);
} catch (Throwable $exception) {
    error_log('VAYUMA database readiness query failed.');
    http_response_code(503);
    echo json_encode(['status' => 'unavailable', 'database' => 'unavailable']);
}
