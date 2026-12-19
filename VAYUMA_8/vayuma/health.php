<?php
// Keep Render's default liveness check independent of database availability.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$check = (string)($_GET['check'] ?? '');

// Payments readiness: value-free configuration + schema + extension report.
// Never echoes configuration values, key prefixes or URLs — only booleans.
if ($check === 'payments') {
    require_once __DIR__ . '/includes/payment_gate.php';
    $configReport = vayuma_payment_readiness_report();
    $extensions = [
        'curl' => extension_loaded('curl'),
        'mbstring' => extension_loaded('mbstring'),
        'openssl' => extension_loaded('openssl'),
    ];
    $schema = [];
    $dbOk = false;
    $vayumaDbReadinessProbe = true;
    $connected = (require __DIR__ . '/config/db.php') !== false;
    if ($connected) {
        try {
            $probe = $conn->query('SELECT 1');
            if ($probe && $probe->fetch_row()) {
                $dbOk = true;
                $probe->free();
            }
        } catch (Throwable $e) {
            $dbOk = false;
        }
    }
    if ($dbOk) {
        foreach ([
            'mp_orders', 'mp_seller_profiles', 'mp_paystack_payments', 'mp_paystack_events',
            'mp_seller_paystack_audit', 'subscription_plans', 'user_subscriptions',
            'subscription_payments', 'payment_events', 'subscription_status_history',
        ] as $table) {
            try {
                $result = $conn->query('SHOW TABLES LIKE ' . $conn->real_escape_string($table));
                $schema['table_' . $table] = $result && $result->num_rows > 0;
                if ($result) $result->free();
            } catch (Throwable $e) {
                $schema['table_' . $table] = false;
            }
        }
        foreach ([
            'subscription_payments' => ['currency', 'paystack_reference', 'billing_interval'],
            'mp_orders' => ['stock_reserved', 'payment_status'],
            'payment_events' => ['event_id'],
            'mp_paystack_payments' => ['reference', 'subaccount_code'],
        ] as $table => $columns) {
            foreach ($columns as $column) {
                try {
                    $result = $conn->query(
                        'SHOW COLUMNS FROM `' . $table . '` LIKE ' . $conn->real_escape_string($column)
                    );
                    $schema['column_' . $table . '.' . $column] = $result && $result->num_rows > 0;
                    if ($result) $result->free();
                } catch (Throwable $e) {
                    $schema['column_' . $table . '.' . $column] = false;
                }
            }
        }
        foreach ([
            'mp_paystack_payments' => 'uq_mp_paystack_reference',
            'subscription_payments' => 'uq_subscription_paystack_reference',
        ] as $table => $index) {
            try {
                $result = $conn->query(
                    'SHOW INDEX FROM `' . $table . '` LIKE ' . $conn->real_escape_string($index)
                );
                $schema['index_' . $table . '.' . $index] = $result && $result->num_rows > 0;
                if ($result) $result->free();
            } catch (Throwable $e) {
                $schema['index_' . $table . '.' . $index] = false;
            }
        }
        $conn->close();
    }
    $schemaReady = $dbOk && $schema !== [] && !in_array(false, $schema, true);
    $extensionsReady = !in_array(false, $extensions, true);
    $ready = $configReport['ready'] && $schemaReady && $extensionsReady;
    if (!$ready) {
        http_response_code(503);
        $failing = [];
        foreach ($configReport as $name => $value) {
            if ($value === false && !in_array($name, ['ready', 'processing'], true)) $failing[] = $name;
        }
        error_log('VAYUMA payments readiness unavailable: config=' . ($configReport['ready'] ? 'ok' : implode(',', $failing))
            . ' schema=' . ($schemaReady ? 'ok' : 'incomplete') . ' extensions=' . ($extensionsReady ? 'ok' : 'missing'));
    }
    echo json_encode([
        'status' => $ready ? 'ok' : 'unavailable',
        'database' => $dbOk ? 'connected' : 'unavailable',
        'config' => $configReport,
        'extensions' => $extensions,
        'schema' => $schema,
        'schema_ready' => $schemaReady,
        'commit' => getenv('RENDER_GIT_COMMIT') ?: null,
    ]);
    exit;
}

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
