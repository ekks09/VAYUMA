<?php
/**
 * VAYUMA — schema introspection helpers.
 *
 * Production databases are migrated by hand, so the code cannot assume every
 * migration has been applied. These helpers let core flows (subscription
 * guard, dashboards, signup) adapt to the columns and tables that actually
 * exist instead of failing with "temporarily unavailable" when a newer
 * column is missing.
 *
 * Results are cached per request. Names are validated before use, so they
 * are never interpolated from user input.
 */

if (!function_exists('vayuma_schema_columns')) {
    /**
     * Lower-cased column names of $table; null when the table is known to be
     * missing (MySQL error 1146); 'unknown' when the schema could not be
     * inspected for any other reason.
     *
     * @return array<string,bool>|string|null
     */
    function vayuma_schema_inspect($conn, string $table)
    {
        static $cache = [];
        $key = (is_object($conn) ? spl_object_id($conn) : 0) . ':' . strtolower($table);
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $table)) {
            return $cache[$key] = null;
        }
        $columns = 'unknown';
        try {
            $result = $conn->query('SHOW COLUMNS FROM `' . $table . '`');
            if ($result instanceof mysqli_result) {
                $columns = [];
                while ($row = $result->fetch_assoc()) {
                    $name = (string)($row['Field'] ?? reset($row));
                    $columns[strtolower($name)] = true;
                }
                $result->free();
            } elseif (is_object($conn) && (int)($conn->errno ?? 0) === 1146) {
                $columns = null;
            }
        } catch (mysqli_sql_exception $e) {
            $columns = $e->getCode() === 1146 ? null : 'unknown';
        } catch (Throwable $e) {
            $columns = 'unknown';
        }
        return $cache[$key] = $columns;
    }

    /** Column map of $table, or null if missing or not inspectable. */
    function vayuma_schema_columns($conn, string $table): ?array
    {
        $columns = vayuma_schema_inspect($conn, $table);
        return is_array($columns) ? $columns : null;
    }

    /*
     * When the schema cannot be inspected the helpers assume the object
     * EXISTS: code then behaves exactly as it did before these guards, and
     * only a positively confirmed gap switches to a fallback.
     */
    function vayuma_schema_has_table($conn, string $table): bool
    {
        return vayuma_schema_inspect($conn, $table) !== null;
    }

    function vayuma_schema_has_column($conn, string $table, string $column): bool
    {
        $columns = vayuma_schema_inspect($conn, $table);
        if ($columns === null) return false;
        if (!is_array($columns)) return true;
        return isset($columns[strtolower($column)]);
    }

    /**
     * Build a SELECT expression for an optional column: the qualified column
     * when present, otherwise a SQL fallback literal, aliased to $alias.
     */
    function vayuma_schema_select($conn, string $table, string $tableAlias, string $column, string $fallbackSql, ?string $alias = null): string
    {
        $alias = $alias ?? $column;
        if (vayuma_schema_has_column($conn, $table, $column)) {
            return $tableAlias . '.`' . $column . '` AS `' . $alias . '`';
        }
        return $fallbackSql . ' AS `' . $alias . '`';
    }

    /**
     * Columns/tables the current code depends on, grouped by the migration
     * file that creates them. Used by the admin system-health page.
     *
     * @return array<string,array{tables?:list<string>,columns?:array<string,list<string>>}>
     */
    function vayuma_schema_requirements(): array
    {
        return [
            'subscription_commercial_core.sql' => [
                'tables' => ['subscription_audit_log', 'subscription_entitlement_rules'],
                'columns' => ['subscription_plans' => ['trial_days']],
            ],
            'subscription_trial_paybill.sql' => [
                'columns' => ['user_subscriptions' => ['has_used_trial', 'trial_ends_at']],
            ],
            'farmer_identity_and_monthly_access.sql' => [
                'columns' => ['user_subscriptions' => ['dashboard_free_until_utc']],
            ],
            '07_fresh_subscriptions_REVIEW.sql' => [
                'columns' => [
                    'subscription_plans' => ['billing_interval', 'currency', 'paystack_plan_code'],
                    'user_subscriptions' => ['billing_interval', 'negotiated_approved', 'grace_period_ends_at', 'next_billing_date', 'payment_provider'],
                ],
            ],
            '2026_12_account_creation_support.sql' => [
                'tables' => ['auth_rate_limits', 'password_reset_tokens', 'password_reset_limits'],
                'columns' => [
                    'users' => ['phone_identity', 'email_identity'],
                ],
            ],
            'identity_and_onboarding.sql' => [
                'tables' => ['onboarding_records', 'onboarding_phone_locks', 'onboarding_unlock_limits'],
                'columns' => [
                    'users' => ['phone_identity', 'email_identity'],
                    'farmer_profiles' => ['farmer_id'],
                    'onboarding_records' => ['farmer_id', 'claim_attempts', 'claimed_by_user_id'],
                ],
            ],
            'phase1_location_foundation.sql' => [
                'tables' => ['administrative_units', 'administrative_unit_aliases'],
            ],
            'farms_core.sql' => [
                'tables' => ['farms', 'farm_locations', 'farm_crops', 'farm_activities', 'farmer_onboarding_progress'],
            ],
            'agronomy_intelligence_core.sql' => [
                'tables' => ['agro_knowledge_records', 'farm_calendar_activities', 'weather_cache', 'farm_recommendations', 'farm_notifications'],
            ],
            'ai_intelligence_core.sql' => [
                'tables' => ['ai_platform_events', 'ai_notification_prefs'],
            ],
            '2026_12_setup_wizard_sync.sql' => [
                'tables' => ['farmer_daily_tasks'],
                'columns' => [
                    'farmer_intelligence_profiles' => ['primary_farm_id', 'setup_current_step', 'setup_completed_at', 'last_synced_at'],
                    'enterprise_stage_states' => ['user_id', 'enterprise_category', 'anchor_type', 'next_recommended_action'],
                ],
            ],
            'farm_objectives.sql' => ['tables' => ['farm_objectives']],
            'marketplace_bulletins.sql' => ['tables' => ['marketplace_bulletins']],
            '020_community_social_decoupled.sql' => [
                // community_post_votes is deliberately absent from this list: the same file
                // created it, and community/000_drop_legacy.sql plus
                // community/2026_12_14_full_rebuild.sql dropped it again. A requirement map
                // that still demanded it here would report 020 as unapplied on a host that
                // applied it and then legitimately lost the table.
                'tables' => ['community_post_comments', 'community_post_metrics', 'community_post_bookmarks'],
            ],
            // Restored 2026-12-24: post_key is the source of truth for per-member vote state,
            // so the vote table is expected again — but from its own migration, which is the
            // file an operator has to run to fix a host that is missing it.
            '003_restore_decoupled_votes.sql' => [
                'tables' => ['community_post_votes'],
                'columns' => [
                    'community_post_votes' => ['post_key', 'user_id', 'vote', 'client_mutation_id', 'updated_at'],
                ],
            ],
            '022_community_feed_algorithm.sql' => [
                'tables' => ['community_feed_preferences', 'community_feed_exposure', 'community_feed_sessions'],
            ],
            'phase7_admin_verification.sql' => [
                'tables' => ['stakeholder_verification_logs'],
            ],
            '023_community_artifact_post_keys.sql' => [
                'columns' => [
                    'community_hidden_posts' => ['post_key'],
                    'community_reports' => ['post_key'],
                ],
            ],
            'categories.sql' => ['tables' => ['produce_categories']],
        ];
    }

    /**
     * Missing schema pieces, keyed by migration file.
     *
     * @return array<string,list<string>>
     */
    function vayuma_schema_missing($conn): array
    {
        $missing = [];
        foreach (vayuma_schema_requirements() as $file => $req) {
            foreach ($req['tables'] ?? [] as $table) {
                if (!vayuma_schema_has_table($conn, $table)) {
                    $missing[$file][] = 'table ' . $table;
                }
            }
            foreach ($req['columns'] ?? [] as $table => $columns) {
                foreach ($columns as $column) {
                    if (!vayuma_schema_has_column($conn, $table, $column)) {
                        $missing[$file][] = $table . '.' . $column;
                    }
                }
            }
        }
        return $missing;
    }
}
