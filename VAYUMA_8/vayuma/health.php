<?php
// Keep Render's default liveness check independent of database availability.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$check = (string)($_GET['check'] ?? '');

// A JSON endpoint has to return JSON even on a host that ships display_errors=On. The
// "Warning: mysqli::real_connect(): Error while reading greeting packet" that
// config/db.php emits while the database is unreachable otherwise lands in the body ahead
// of the object, and every consumer's JSON.parse fails — during an outage, which is the
// only moment anyone reads this endpoint. Diagnostics still reach the server error log.
ini_set('display_errors', '0');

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
        // Use the application's own TiDB-proven introspection helpers
        // (SHOW COLUMNS + error 1146) rather than SHOW TABLES LIKE, plus a
        // control table that must exist when the app is serving logins — a
        // false control row means the probe itself is unreliable.
        require_once __DIR__ . '/includes/schema_guard.php';
        $schema['control_table_users'] = is_array(vayuma_schema_inspect($conn, 'users'));
        foreach ([
            'mp_orders', 'mp_seller_profiles', 'mp_paystack_payments', 'mp_paystack_events',
            'mp_seller_paystack_audit', 'subscription_plans', 'user_subscriptions',
            'subscription_payments', 'payment_events', 'subscription_status_history',
        ] as $table) {
            $schema['table_' . $table] = is_array(vayuma_schema_inspect($conn, $table));
        }
        foreach ([
            'subscription_payments' => ['currency', 'paystack_reference', 'billing_interval'],
            'mp_orders' => ['stock_reserved', 'payment_status'],
            'payment_events' => ['event_id'],
            'mp_paystack_payments' => ['reference', 'subaccount_code'],
        ] as $table => $columns) {
            foreach ($columns as $column) {
                $schema['column_' . $table . '.' . $column] = vayuma_schema_has_column($conn, $table, $column);
            }
        }
        foreach ([
            'mp_paystack_payments' => 'uq_mp_paystack_reference',
            'subscription_payments' => 'uq_subscription_paystack_reference',
        ] as $table => $index) {
            $keys = [];
            try {
                $result = $conn->query('SHOW INDEX FROM `' . $table . '`');
                if ($result) {
                    while ($row = $result->fetch_assoc()) {
                        $keys[strtolower((string)($row['Key_name'] ?? ''))] = true;
                    }
                    $result->free();
                }
            } catch (Throwable $e) {
                $keys = [];
            }
            $schema['index_' . $table . '.' . $index] = isset($keys[strtolower($index)]);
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
    // Community readiness: feed schema + packaged artifact, value-free
    // booleans only (no paths, no source URLs, no post content).
    if ($check === 'community') {
        $schema = [];
        $dbOk = false;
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
            require_once __DIR__ . '/includes/schema_guard.php';
            $schema['control_table_community_profiles'] = is_array(vayuma_schema_inspect($conn, 'community_profiles'));
            foreach ([
                'community_posts', 'community_circles', 'community_votes', 'community_bookmarks',
                // community_post_votes is expected again as of 2026-12-24: it was created by
                // 020_community_social_decoupled.sql, dropped by
                // community/000_drop_legacy.sql and community/2026_12_14_full_rebuild.sql, and
                // is restored by community/003_restore_decoupled_votes.sql. It reports false
                // until that file has been run — which is the point, because
                // api/community/vote.php cannot write votes without it.
                'community_post_votes', 'community_post_comments', 'community_post_metrics',
                'community_post_bookmarks', 'community_feed_preferences', 'community_feed_exposure',
                'community_feed_sessions', 'community_notifications', 'community_reports',
                'community_hidden_posts', 'stakeholder_verification_logs',
            ] as $table) {
                $schema['table_' . $table] = is_array(vayuma_schema_inspect($conn, $table));
            }
            foreach ([
                'community_notifications' => ['post_key'],
                'community_hidden_posts' => ['post_key'],
                'community_reports' => ['post_key'],
                // Shape, not just presence: a table restored with the pre-003 unique key would
                // exist yet still be able to move a vote to the wrong post.
                'community_post_votes' => ['post_key', 'client_mutation_id', 'updated_at'],
            ] as $table => $columns) {
                foreach ($columns as $column) {
                    $schema['column_' . $table . '.' . $column] = vayuma_schema_has_column($conn, $table, $column);
                }
            }
            $conn->close();
        }
        $schemaReady = $dbOk && $schema !== [] && !in_array(false, $schema, true);

        // Packaged feed artifact: present, parseable, not fixture-only, non-empty.
        $artifactReady = false;
        $artifactCount = 0;
        $artifactPath = __DIR__ . '/assets/community-feed/community_feed_current.json';
        if (is_file($artifactPath) && @filesize($artifactPath) > 0) {
            $raw = @file_get_contents($artifactPath);
            $decoded = $raw !== false ? json_decode($raw, true) : null;
            if (is_array($decoded)
                && ($decoded['pool_meta']['content_origin'] ?? '') !== 'fixture_only'
                && (int)($decoded['count'] ?? 0) > 0
                && is_array($decoded['posts'] ?? null)) {
                $artifactReady = true;
                $artifactCount = (int)$decoded['count'];
            }
        }

        $ready = $dbOk && $schemaReady && $artifactReady;
        if (!$ready) {
            http_response_code(503);
            error_log('VAYUMA community readiness unavailable: database=' . ($dbOk ? 'ok' : 'unavailable')
                . ' schema=' . ($schemaReady ? 'ok' : 'incomplete')
                . ' artifact=' . ($artifactReady ? 'ok' : 'unavailable'));
        }
        echo json_encode([
            'status' => $ready ? 'ok' : 'unavailable',
            'database' => $dbOk ? 'connected' : 'unavailable',
            'schema' => $schema,
            'schema_ready' => $schemaReady,
            'artifact_ready' => $artifactReady,
            'artifact_posts' => $artifactCount,
            'artifact_origin' => is_array($decoded ?? null) ? (string)($decoded['pool_meta']['content_origin'] ?? '') : null,
            'artifact_generated_at' => is_array($decoded ?? null) && isset($decoded['pool_meta']['generated_at'])
                ? (string)$decoded['pool_meta']['generated_at'] : null,
            'artifact_age_minutes' => (static function () use ($decoded): ?int {
                $stamp = is_array($decoded ?? null) && isset($decoded['pool_meta']['generated_at'])
                    ? strtotime((string)$decoded['pool_meta']['generated_at'] . ' UTC') : false;
                return $stamp === false ? null : (int)floor((time() - $stamp) / 60);
            })(),
            'ingestion' => (static function (): array {
                $redact = static fn(string $text): string => (string)preg_replace('~https?://[^\s"\'<>]+~i', '[redacted-url]', $text);
                $report = ['overall' => 'never_run', 'generated_at' => null,
                    'trigger_configured' => trim((string)(getenv('VAYUMA_COMMUNITY_INGEST_TOKEN') ?: '')) !== '',
                    'sources' => []];
                $healthFile = __DIR__ . '/assets/community-feed/community_feed_source_health.json';
                if (is_file($healthFile)) {
                    $decodedHealth = json_decode((string)file_get_contents($healthFile), true);
                    if (is_array($decodedHealth)) {
                        $report['overall'] = (string)($decodedHealth['overall'] ?? 'unknown');
                        $report['generated_at'] = isset($decodedHealth['generated_at'])
                            ? (string)$decodedHealth['generated_at'] : null;
                        foreach ((array)($decodedHealth['sources'] ?? []) as $row) {
                            if (!is_array($row)) {
                                continue;
                            }
                            $report['sources'][] = [
                                'id' => (string)($row['id'] ?? ''),
                                'state' => (string)($row['status'] ?? 'unknown'),
                                'last_success' => isset($row['last_successful_fetch']) ? (string)$row['last_successful_fetch'] : null,
                                'records' => (int)($row['records_received'] ?? 0),
                                'failure' => !empty($row['failure']) ? $redact((string)$row['failure']) : null,
                            ];
                        }
                    }
                }
                return $report;
            })(),
            'commit' => getenv('RENDER_GIT_COMMIT') ?: null,
        ]);
        exit;
    }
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
