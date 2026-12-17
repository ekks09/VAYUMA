-- =============================================================================
-- VAYUMA · Free plan extended to 61 free days                      2026-12
-- -----------------------------------------------------------------------------
-- The approved free plan for every new account on a paid category is now 61
-- free days (about two months), once per account — up from 30 days. This
-- migration moves the platform to the new standard and increases the counting
-- days of accounts that already claimed their free plan and can still sign in.
--
--   1. subscription_plans.trial_days becomes 61 for paid plans.
--   2. Every claimed free plan (has_used_trial=1) counts 61 days from the
--      moment it was claimed: trial_ends_at moves FORWARD to
--      trial_started_at + 61 days. It never moves backwards, so nobody loses
--      days. Deactivated accounts (password hash locked by Staff Access, i.e.
--      no sign-in option) are not extended.
--   3. A membership that expired only because the old, shorter trial ended is
--      returned to 'trialing' while its extended 61-day period is still
--      running, so already-claimed accounts get their increased days.
--
-- Safe to re-run: every statement is idempotent and only ever extends dates.
-- Requires subscription_manual_trial.sql (or the legacy subscription_trial_paybill.sql)
-- for has_used_trial, trial_started_at and trial_ends_at, plus
-- subscription_commercial_core.sql (trial_days).
--
-- How to apply:
--   A) TiDB Cloud SQL Editor: select vayuma_db, paste & run this file.
--   B) Repo CLI: php run_migration.php vayuma/database/migrations/2026_12_trial_61_days.sql
--
-- The application performs the same reconciliation in the billing engine
-- (lib/subscription_commercial.php → vayuma_trial_length_reconcile), lazily per
-- member and from the lifecycle tick, so this migration is an accelerator —
-- running it is strongly recommended but a missed run self-heals.
-- =============================================================================

-- 1) Plans carry the new fixed standard (61 free days for paid plans).
USE vayuma_db;

UPDATE subscription_plans
   SET trial_days = 61
 WHERE plan_type = 'paid'
   AND (trial_days IS NULL OR trial_days < 61);

-- 2) Already-claimed free plans count 61 days from claim for accounts that can
--    still sign in. Forward-only: rows already past 61 days are untouched.
UPDATE user_subscriptions s
  JOIN users u ON u.id = s.user_id
   SET s.trial_ends_at = DATE_ADD(s.trial_started_at, INTERVAL 61 DAY),
       s.updated_at = NOW()
 WHERE s.has_used_trial = 1
   AND s.trial_started_at IS NOT NULL
   AND (s.trial_ends_at IS NULL OR s.trial_ends_at < DATE_ADD(s.trial_started_at, INTERVAL 61 DAY))
   AND u.password NOT LIKE '!vayuma-disabled:%';

-- 3) Claimed free plans whose extended 61-day period is still running are back
--    on trial. Only memberships that expired with no paid period (i.e. the old
--    trial end) are revived; expired paid periods and suspensions stay as-is.
UPDATE user_subscriptions s
  JOIN users u ON u.id = s.user_id
   SET s.status = 'trialing',
       s.updated_at = NOW()
 WHERE s.has_used_trial = 1
   AND s.status = 'expired'
   AND (s.expires_at IS NULL OR s.expires_at = '')
   AND s.trial_ends_at > UTC_TIMESTAMP()
   AND u.password NOT LIKE '!vayuma-disabled:%';

-- Verify (optional):
--   SELECT COUNT(*) FROM subscription_plans WHERE plan_type='paid' AND trial_days=61;
--   SELECT COUNT(*) FROM user_subscriptions
--    WHERE has_used_trial=1 AND trial_started_at IS NOT NULL
--      AND trial_ends_at = DATE_ADD(trial_started_at, INTERVAL 61 DAY);
