<?php
/**
 * VAYUMA — one-tap database repair (2026-12-13, user report: the marketplace
 * was unusable because profile storage and community tables were missing on
 * the live TiDB, and no content could be committed). Admin-only page drives these helpers: apply the repo's own idempotent
 * migrations and self-heal the community schema and starter content.
 * Every statement is idempotent (IF NOT EXISTS / ON DUPLICATE KEY / NOT EXISTS).
 */

declare(strict_types=1);

/** Repo migration files this runner may execute, in dependency order. */
function vayuma_setup_files(): array
{
    return [
        // Core-account adjuncts first: generated normalized identities and
        // auth rate limits are prerequisites for self-service registration.
        'database/migrations/2026_12_account_creation_support.sql',
        // Minimal last-seen presence powers accurate "active in last 5 minutes"
        // metrics on the admin control room; no session/IP data is stored.
        'database/migrations/2026_12_user_presence.sql',
        // Reset links/OTP tables; the second reset migration upgrades the old
        // one-row-per-user token-table shape without deleting account data.
        'database/migrations/password_recovery.sql',
        'database/migrations/2026_12_password_reset_tokens.sql',
        'database/migrations/2026_12_otp_codes.sql',
        'database/migrations/community/001_core.sql',
        'database/migrations/community/002_seed.sql',
        'database/migrations/2026_12_community_general_circle.sql',
        'database/migrations/2026_12_community_posts_repair.sql',
        'database/migrations/2026_12_community_media_profiles.sql',
        // Decoupled Community social layer: votes/comments/metrics/bookmarks
        // (020), notification post_key (021), feed algorithm tables (022),
        // artifact post_key columns for hide/report (023), presence/reactions,
        // value-chain community tables used by inbox/field actions, and the
        // stakeholder verification audit trail (phase7) that the Verification
        // Center writes on every approve/reject decision.
        'database/migrations/020_community_social_decoupled.sql',
        'database/migrations/021_community_notification_post_key.sql',
        'database/migrations/022_community_feed_algorithm.sql',
        'database/migrations/023_community_artifact_post_keys.sql',
        'database/migrations/024_stakeholder_verification_queue_index.sql',
        // Restores community_post_votes after the 12-14 rebuild drops it
        // without recreating it; widens uq_vote_mutation to post scope and
        // renames aside any TIDB_SYNC-era wrong-shape vote table. Fully
        // guarded/idempotent, so re-running it from Database Setup is a no-op
        // on a healthy schema.
        'database/migrations/025_community_post_votes_repair.sql',
        'database/migrations/025_produce_listings_status_created_index.sql',
        'database/migrations/2026_12_community_social.sql',
        'database/migrations/2026_12_farmer_stage_community_marketplace.sql',
        'database/migrations/2026_12_value_chain_community.sql',
        'database/migrations/phase7_admin_verification.sql',
        'database/migrations/stakeholder_profiles.sql',
        'database/migrations/profile_onboarding_tables.sql',
        // Standalone repair also upgrades older onboarding tables with the
        // nullable legacy farmer_id columns used by staff intake and claims.
        'database/migrations/2026_12_onboarding_repair.sql',
        'database/migrations/2026_12_listing_availability.sql',
        // Base marketplace tables must exist before the Paystack split ledger.
        'database/migrations/2026_12_marketplace_store.sql',
        'database/migrations/2026_12_market_store_categories.sql',
        'database/migrations/2026_12_marketplace_finish.sql',
        // Subscription schema and Paystack provider columns are ordered before
        // commercial/trial migrations that read their currency and interval.
        'database/migrations/subscriptions.sql',
        'database/migrations/paystack_subscriptions.sql',
        'database/migrations/subscription_billing_hardening.sql',
        'database/migrations/paystack_provider_separation.sql',
        'database/migrations/subscription_commercial_core.sql',
        'database/migrations/subscription_manual_trial.sql',
        'database/migrations/2026_12_trial_61_days.sql',
        'database/migrations/paystack_manual_renewal.sql',
        'database/migrations/paystack_marketplace_split.sql',
        'database/migrations/paystack_checkout_integrity.sql',
    ];
}

/**
 * Files safe for best-effort repair from public community/market entry points.
 * Payment and subscription migrations stay admin-triggered because some also
 * reconcile subscription state or change renewal defaults.
 */
function vayuma_setup_autoload_files(): array
{
    $adminOnly = [
        'database/migrations/subscriptions.sql',
        'database/migrations/paystack_subscriptions.sql',
        'database/migrations/subscription_billing_hardening.sql',
        'database/migrations/paystack_provider_separation.sql',
        'database/migrations/subscription_commercial_core.sql',
        'database/migrations/subscription_manual_trial.sql',
        'database/migrations/2026_12_trial_61_days.sql',
        'database/migrations/paystack_manual_renewal.sql',
        'database/migrations/paystack_marketplace_split.sql',
        'database/migrations/paystack_checkout_integrity.sql',
    ];
    return array_values(array_diff(vayuma_setup_files(), $adminOnly));
}

/**
 * Run one migration file through mysqli_multi_query. Returns
 * ['file'=>..., 'ok'=>bool, 'error'=>string]. Safe to re-run (the files are
 * idempotent); a statement that fails reports the file and continues with the
 * next file so one broken optional migration cannot block the rest.
 */
function vayuma_setup_run_file(mysqli $conn, string $relative): array
{
    $path = dirname(__DIR__, 2) . '/vayuma/' . $relative;
    $out = ['file' => $relative, 'ok' => false, 'error' => ''];
    if (!is_file($path)) {
        $out['error'] = 'file not found';
        return $out;
    }
    $sql = (string)file_get_contents($path);
    $sql = trim($sql);
    if ($sql === '') {
        $out['ok'] = true;
        $out['error'] = 'empty file';
        return $out;
    }
    try {
        if (!$conn->multi_query($sql)) {
            $out['error'] = $conn->error;
            return $out;
        }
        do {
            if ($res = $conn->store_result()) { $res->free(); }
            if ($conn->errno) {
                $out['error'] = $conn->error;
                // drain the remaining results so the connection stays usable
                while ($conn->more_results() && $conn->next_result()) { if ($r = $conn->store_result()) { $r->free(); } }
                return $out;
            }
        } while ($conn->more_results() && $conn->next_result());
        $out['ok'] = true;
        return $out;
    } catch (Throwable $e) {
        $out['error'] = $e->getMessage();
        return $out;
    }
}

function vayuma_setup_status(mysqli $conn): array
{
    $tables = ['community_profiles', 'community_circles', 'community_posts', 'community_post_media',
        'stakeholder_profiles', 'farmer_profiles', 'mp_orders', 'mp_seller_profiles',
        'mp_paystack_payments', 'mp_paystack_events', 'subscription_plans',
        'user_subscriptions', 'subscription_payments', 'payment_events',
        'produce_listings', 'market_quotes', 'community_inquiries', 'rfq_requests', 'mp_notifications'];
    $status = [];
    foreach ($tables as $table) {
        $exists = false;
        $count = null;
        try {
            $res = $conn->query("SHOW TABLES LIKE '" . $conn->real_escape_string($table) . "'");
            $exists = $res && $res->num_rows > 0;
            if ($res) $res->free();
            if ($exists) {
                $res = $conn->query('SELECT COUNT(*) AS n FROM `' . $table . '`');
                if ($res) { $row = $res->fetch_assoc(); $count = (int)($row['n'] ?? 0); $res->free(); }
            }
        } catch (Throwable $e) { $exists = false; }
        $status[] = ['table' => $table, 'exists' => $exists, 'rows' => $count];
    }
    return $status;
}

function vayuma_setup_community_converge(mysqli $conn): array
{
    $out = ['tables_created' => 0, 'columns_added' => 0, 'errors' => []];
    $path = dirname(__DIR__, 2) . '/vayuma/database/migrations/community/2026_12_14_full_rebuild.sql';
    if (!is_file($path)) { $out['errors'][] = '2026_12_14_full_rebuild.sql missing'; return $out; }
    $sql = (string)file_get_contents($path);
    // Strip -- comments (full-line AND inline) so column parsing sees clean
    // definitions — an inline comment used to glue neighbouring columns into
    // one "definition" and silently skip them.
    $sql = preg_replace('/--.*$/m', '', $sql);
    if (!preg_match_all('/CREATE TABLE IF NOT EXISTS\s+`?(\w+)`?\s*\((.*?)\)\s*ENGINE/is', $sql, $m, PREG_SET_ORDER)) {
        $out['errors'][] = 'no CREATE statements parsed from the rebuild';
        return $out;
    }
    foreach ($m as $one) {
        $table = $one[1];
        $body = $one[2];
        $exists = false;
        try {
            $res = $conn->query("SHOW TABLES LIKE '" . $conn->real_escape_string($table) . "'");
            $exists = $res && $res->num_rows > 0;
            if ($res) { $res->free(); }
        } catch (Throwable $e) { $out['errors'][] = $table . ': ' . $e->getMessage(); continue; }
        if (!$exists) {
            // Fresh table: run exactly this CREATE (idempotent), nothing else.
            try {
                if ($conn->query('CREATE TABLE IF NOT EXISTS ' . $table . ' (' . $body . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci')) {
                    $out['tables_created']++;
                } else { $out['errors'][] = $table . ': ' . $conn->error; }
            } catch (Throwable $e) { $out['errors'][] = $table . ': ' . $e->getMessage(); }
            continue;
        }
        // Existing table: ADD only the missing columns (never DROP, never MODIFY).
        $have = [];
        try {
            $res = $conn->query('SHOW COLUMNS FROM ' . $table);
            while ($res && ($r = $res->fetch_assoc())) { $have[strtolower((string)($r['Field'] ?? ''))] = true; }
            if ($res) { $res->free(); }
        } catch (Throwable $e) { $out['errors'][] = $table . ': ' . $e->getMessage(); continue; }
        foreach (preg_split('/,\s*\n/', $body) as $line) {
            $line = trim($line, " \t\n\r,");
            if ($line === '' || preg_match('/^(PRIMARY|UNIQUE|KEY|CONSTRAINT|FOREIGN|INDEX|CHECK|\))/i', $line)) { continue; }
            if (!preg_match('/^`?(\w+)`?\s+(.*)$/s', $line, $cm)) { continue; }
            $col = strtolower($cm[1]);
            if (isset($have[$col])) { continue; }
            try {
                if ($conn->query('ALTER TABLE ' . $table . ' ADD COLUMN `' . $cm[1] . '` ' . rtrim($cm[2], ','))) {
                    $out['columns_added']++;
                } else { $out['errors'][] = $table . '.' . $cm[1] . ': ' . $conn->error; }
            } catch (Throwable $e) { $out['errors'][] = $table . '.' . $cm[1] . ': ' . $e->getMessage(); }
        }
    }
    // Converge reference data only (circles + @Vayuma_VC). The rebuild file
    // also contains 40 example community_posts INSERTs; executing those from
    // a routine schema convergence silently fabricates/reintroduces feed
    // content on ordinary requests and admin health/seed actions. Keep those
    // examples available for an explicit, reviewed SQL operation, but never
    // apply them as part of runtime convergence.
    if (preg_match_all('/^INSERT[\s\S]*?;\s*$/m', $sql, $ins)) {
        foreach ($ins[0] as $stmt) {
            if (preg_match('/^INSERT\s+(?:IGNORE\s+)?INTO\s+`?community_posts`?/i', trim($stmt))) {
                continue;
            }
            $stmt = preg_replace('/^INSERT\s+INTO/i', 'INSERT IGNORE INTO', rtrim(trim($stmt), ';'));
            try { $conn->query($stmt); }
            catch (Throwable $e) { $out['errors'][] = 'seed: ' . $e->getMessage(); }
        }
    }
    // Heal orphaned authors: posts whose community_profiles row vanished are
    // invisible to the feed (INNER JOIN) — re-home them on @Vayuma_VC.
    try {
        $conn->query("UPDATE community_posts p LEFT JOIN community_profiles a ON a.id = p.author_id"
            . " SET p.author_id = (SELECT id FROM (SELECT id FROM community_profiles WHERE handle_lc = 'vayuma_vc' LIMIT 1) t)"
            . " WHERE a.id IS NULL AND EXISTS (SELECT 1 FROM (SELECT id FROM community_profiles WHERE handle_lc = 'vayuma_vc' LIMIT 1) u)");
    } catch (Throwable $e) { $out['errors'][] = 'author heal: ' . $e->getMessage(); }
    return $out;
}

function vayuma_setup_autoload(mysqli $conn, int $batch = 700, int $target = 182): array
{
    $boot = ['migrated' => false, 'imported' => 0, 'have' => 0, 'target' => $target, 'error' => ''];
    try {
        // --- Auto-migrations are CLI-only ---
        // Run via: php scripts/auto_migrate.php --once
        // Do NOT run migrations on every page load — that is a deploy-time
        // concern, not a per-request concern.
        $needSchema = false;
        // Community + marketplace pillars (2026-12-13: missing market
        // tables/columns must heal from the repo migrations too).
        foreach (['community_posts', 'community_profiles', 'community_circles',
            'produce_listings', 'produce_categories', 'mp_listing_images', 'market_quotes'] as $t) {
            $res = $conn->query("SHOW TABLES LIKE '" . $conn->real_escape_string($t) . "'");
            if (!$res || $res->num_rows < 1) { $needSchema = true; }
            if ($res) { $res->free(); }
            if ($needSchema) { break; }
        }
        if ($needSchema) {
            foreach (vayuma_setup_autoload_files() as $file) {
                $r = vayuma_setup_run_file($conn, $file);
                if (!$r['ok'] && $boot['error'] === '') { $boot['error'] = $r['file'] . ': ' . $r['error']; }
            }
            $boot['migrated'] = true;
        }
        // Converge legacy/live databases onto the rebuilt community schema
        // BEFORE counting or importing (2026-12-14 import reconstruction).
        $converge = vayuma_setup_community_converge($conn);
        if ($converge['errors'] && $boot['error'] === '') {
            $boot['error'] = 'community schema: ' . implode('; ', array_slice($converge['errors'], 0, 2));
        }
        $res = $conn->query('SELECT COUNT(*) AS n FROM community_posts');
        if ($res) { $row = $res->fetch_assoc(); $boot['have'] = (int)($row['n'] ?? 0); $res->free(); }
        // Fresh 2026-12-15 start: community content ships as ready-to-run TiDB
        // SQL (starter field notes live in the community rebuild migration and
        // converge here via INSERT IGNORE on seed_key). The file corpus and its
        // importer are retired — TiDB is the single content source.
    } catch (Throwable $e) {
        $boot['error'] = $e->getMessage();
    }
    return $boot;
}

/**
 * Sample Kenyan produce listings (user request: the grid must be visible on
 * load). Real verified columns only; DECIMAL KES; idempotent on
 * (farmer_id, produce_name, location). The signed-in admin owns the rows and
 * can edit or remove them from My Produce.
 */
