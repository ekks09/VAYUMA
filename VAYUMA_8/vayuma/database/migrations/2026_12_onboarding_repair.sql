-- ============================================================================
-- VAYUMA ONBOARDING REPAIR — COPY THIS ENTIRE FILE INTO THE SQL EDITOR
-- Target: the existing VAYUMA TiDB Cloud database/schema.
-- ============================================================================
-- Prerequisites: the core `users` and `farmer_profiles` tables already exist.
-- This script is idempotent and safe to re-run. It does not delete user data.
--
-- It installs/repairs:
--   1. users.phone_identity / users.email_identity + unique indexes
--   2. farmer_profiles.farmer_id_ciphertext
--   3. onboarding_phone_locks / onboarding_records / onboarding_unlock_limits
--   4. farms / farm_locations / farm_crops / farm_activities /
--      farmer_onboarding_progress
--   5. farmer_intelligence_profiles / enterprise_stage_states + the rest of
--      the farm-intelligence schema they depend on
--   6. persisted setup lifecycle columns + farmer_daily_tasks dashboard sync
--
-- BEFORE RUNNING: resolve duplicate normalized phones/emails if the unique
-- index statements report duplicates. Keep a backup. DDL is not rolled back
-- as one transaction on TiDB; if a statement fails, fix it and re-run this
-- whole file. Existing rows are preserved.
--
-- After running, check the verification queries at the bottom. Then set the
-- environment variables documented in VAYUMA_MASTER_INSTALL.md and redeploy.
-- ============================================================================

USE vayuma_db;

SET NAMES utf8mb4;

-- ============================================================================
-- 1. IDENTITY, STAFF INTAKE AND CLAIM TABLES
-- ============================================================================

-- -----------------------------------------------------------------------------
-- 1. users.phone_identity  (normalized phone, VIRTUAL generated)
--    Replicates vayuma_onboarding_phone()/login_identity normalization:
--    trims, strips spaces/dashes/parens/tabs, converts +254… / 254… to 0…
-- -----------------------------------------------------------------------------
ALTER TABLE users
  ADD COLUMN IF NOT EXISTS phone_identity VARCHAR(30)
  GENERATED ALWAYS AS (
    CASE
      WHEN phone IS NULL OR REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), '') = ''
        THEN NULL
      WHEN LEFT(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), ''), 4) = '+254'
        AND CHAR_LENGTH(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), '')) = 13
        THEN CONCAT('0', SUBSTRING(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), ''), 5))
      WHEN LEFT(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), ''), 3) = '254'
        AND CHAR_LENGTH(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), '')) = 12
        THEN CONCAT('0', SUBSTRING(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), ''), 4))
      ELSE REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(phone), ' ', ''), '-', ''), '(', ''), ')', ''), CHAR(9), '')
    END
  ) VIRTUAL;

-- -----------------------------------------------------------------------------
-- 2. users.email_identity  (lower-cased/trimmed email, VIRTUAL generated)
-- -----------------------------------------------------------------------------
ALTER TABLE users
  ADD COLUMN IF NOT EXISTS email_identity VARCHAR(190)
  GENERATED ALWAYS AS (
    CASE
      WHEN email IS NULL OR TRIM(email) = '' THEN NULL
      ELSE LOWER(TRIM(email))
    END
  ) VIRTUAL;

CREATE UNIQUE INDEX IF NOT EXISTS uq_users_phone_identity ON users (phone_identity);
CREATE UNIQUE INDEX IF NOT EXISTS uq_users_email_identity ON users (email_identity);

-- -----------------------------------------------------------------------------
-- 3. users.avatar_url  (referenced by avatar/profile code)
-- -----------------------------------------------------------------------------
ALTER TABLE users ADD COLUMN IF NOT EXISTS avatar_url VARCHAR(255) NULL;

-- -----------------------------------------------------------------------------
-- 5. onboarding_phone_locks  (serializes phone writes across signup/profile/staff)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS onboarding_phone_locks (
    phone_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY
);

-- -----------------------------------------------------------------------------
-- 6. onboarding_records  (staff intake; claimed by a real account)
--    Includes farmer_id_ciphertext + farmer_location used by farmer onboarding
--    and the claim/registration flow.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS onboarding_records (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    full_name VARCHAR(100) NOT NULL,
    phone_identity VARCHAR(30) NOT NULL,
    county VARCHAR(100) NOT NULL,
    stakeholder_role VARCHAR(60) NOT NULL,
    activity VARCHAR(255) NOT NULL,
    farm_size DECIMAL(9,2) NULL,
    farm_size_unit VARCHAR(12) NULL,
    preferred_language VARCHAR(5) NOT NULL,
    onboarded_by_user_id INT NOT NULL,
    farmer_id VARCHAR(32) NULL,
    farmer_id_ciphertext VARCHAR(255) NULL,
    farmer_location VARCHAR(255) NULL,
    claim_attempts INT NOT NULL DEFAULT 0,
    claimed_by_user_id INT NULL,
    claimed_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_onboarding_phone (phone_identity),
    KEY idx_onboarding_created (created_at, id),
    KEY idx_onboarding_staff (onboarded_by_user_id, created_at),
    UNIQUE KEY uq_onboarding_claimed_user (claimed_by_user_id),
    CONSTRAINT fk_onboarding_claimed_user FOREIGN KEY (claimed_by_user_id) REFERENCES users(id),
    CONSTRAINT fk_onboarding_staff FOREIGN KEY (onboarded_by_user_id) REFERENCES users(id)
);
-- CREATE TABLE IF NOT EXISTS does not repair an older table definition.
ALTER TABLE onboarding_records ADD COLUMN IF NOT EXISTS farmer_id VARCHAR(32) NULL;

-- -----------------------------------------------------------------------------
-- 7. onboarding_unlock_limits  (account-scoped staff passphrase attempt limit)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS onboarding_unlock_limits (
    user_id INT NOT NULL PRIMARY KEY,
    failures INT NOT NULL DEFAULT 0,
    window_started_at DATETIME NOT NULL,
    CONSTRAINT fk_onboarding_unlock_user FOREIGN KEY (user_id) REFERENCES users(id)
);

-- -----------------------------------------------------------------------------
-- 8. farmer_profiles National ID fields. The legacy normalized value is kept
--    nullable for compatibility; new IDs are stored in ciphertext only.
-- -----------------------------------------------------------------------------
ALTER TABLE farmer_profiles ADD COLUMN IF NOT EXISTS farmer_id VARCHAR(32) NULL;
ALTER TABLE farmer_profiles ADD COLUMN IF NOT EXISTS farmer_id_ciphertext VARCHAR(255) NULL;

-- ============================================================================
-- 2. FARM SETUP TABLES
-- ============================================================================

-- =============================================================================
-- VAYUMA · Farms core data model  (RUNNABLE, TiDB-safe)
-- -----------------------------------------------------------------------------
-- Foundation for farmer onboarding and the future TRIX workspace:
--   farms                     one farmer may own MANY farms
--   farm_locations            1:1 geographic record per farm
--   farm_crops                crops/livestock cultivated on each farm
--   farm_activities           farm operations log (structure for future modules)
--   farmer_onboarding_progress saved farm-setup wizard state per account
--
-- Design notes:
--   * Ownership is always through farms.user_id (single source of truth);
--     every child row resolves to an owning account via farms.
--   * farm_locations stores catalogue ids when chosen from administrative_units
--     (phase1_location_foundation.sql) AND plain names for the clearly labelled
--     manual fallback, so the wizard never pretends manual text is a verified
--     lookup. No hard FK on administrative_units keeps this migration
--     order-independent; referential integrity is enforced in application code.
--   * All tables are CREATE IF NOT EXISTS — safe to re-run.
-- =============================================================================

CREATE TABLE IF NOT EXISTS farms (
  id INT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  farm_name VARCHAR(150) NOT NULL,
  farm_size DECIMAL(10,2) NULL,
  farm_size_unit VARCHAR(40) NOT NULL DEFAULT 'acres',
  land_tenure VARCHAR(60) NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'active',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_farms_user (user_id),
  CONSTRAINT fk_farms_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS farm_locations (
  farm_id INT NOT NULL,
  county_id INT NULL,
  sub_county_id INT NULL,
  ward_id INT NULL,
  county_name VARCHAR(120) NULL,
  sub_county_name VARCHAR(120) NULL,
  ward_name VARCHAR(120) NULL,
  village VARCHAR(150) NULL,
  latitude DECIMAL(9,6) NULL,
  longitude DECIMAL(9,6) NULL,
  location_source VARCHAR(20) NOT NULL DEFAULT 'catalogue',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (farm_id),
  KEY idx_farm_locations_county (county_id),
  CONSTRAINT fk_farm_locations_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS farm_crops (
  id INT NOT NULL AUTO_INCREMENT,
  farm_id INT NOT NULL,
  crop_name VARCHAR(120) NOT NULL,
  crop_category VARCHAR(20) NOT NULL DEFAULT 'crop',
  production_type VARCHAR(20) NOT NULL DEFAULT 'seasonal',
  is_primary TINYINT(1) NOT NULL DEFAULT 0,
  planting_date DATE NULL,
  plantation_type VARCHAR(80) NULL,
  establishment_date DATE NULL,
  variety VARCHAR(120) NULL,
  acreage DECIMAL(10,4) NULL,
  harvest_start DATE NULL,
  harvest_end DATE NULL,
  target_yield DECIMAL(12,2) NULL,
  target_yield_unit VARCHAR(12) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_farm_crops_farm (farm_id),
  CONSTRAINT fk_farm_crops_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS farm_activities (
  id BIGINT NOT NULL AUTO_INCREMENT,
  farm_id INT NOT NULL,
  user_id INT NOT NULL,
  activity_type VARCHAR(60) NOT NULL,
  description VARCHAR(255) NULL,
  activity_date DATE NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_farm_activities_farm (farm_id, activity_date),
  CONSTRAINT fk_farm_activities_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE CASCADE,
  CONSTRAINT fk_farm_activities_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS farmer_onboarding_progress (
  user_id INT NOT NULL,
  current_step VARCHAR(20) NOT NULL DEFAULT 'welcome',
  identity_done TINYINT(1) NOT NULL DEFAULT 0,
  location_done TINYINT(1) NOT NULL DEFAULT 0,
  baseline_done TINYINT(1) NOT NULL DEFAULT 0,
  review_done TINYINT(1) NOT NULL DEFAULT 0,
  active_farm_id INT NULL,
  agronomic_consent_at DATETIME NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id),
  CONSTRAINT fk_farm_onboarding_progress_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 3. FARM INTELLIGENCE BASE SCHEMA
-- ============================================================================

-- ============================================================================
-- VAYUMA — Proactive Farm Intelligence Engine & Daily To-Dos Schema (TiDB / MySQL)
-- TiDB Cloud / MySQL 8 safe and idempotent: CREATE TABLE IF NOT EXISTS plus
-- information_schema-guarded FK backfill, so the whole file can be pasted
-- into the SQL editor and re-run. Run with: php run_migration.php
-- database/migrations/2026_12_farm_intelligence.sql
--
--   1. farmer_intelligence_profiles — experience level + nudge preferences.
--   2. enterprise_stage_states      — per-enterprise stage / reference dates.
--   3. agronomy_checklist_rules     — Kenyan crop & livestock KB rule catalog
--      (seeded from lib/farm_intel_kb.php by database/tools/seed_intel_rules.php).
--   4. daily_farm_todos             — materialized daily checklist (Nairobi date).
--   5. intelligence_nudges          — "Check out / New Updates" + "Explore".
--   6. intelligence_feedback_events — completion / snooze / nudge engagement log.
--
-- Type notes: user_id / farm_id / enterprise_id are INT to match the existing
-- users / farms / farm_crops primary keys (farm_crops holds crops AND
-- livestock; crop_category distinguishes them). Rule/todo/nudge surrogate
-- keys are BIGINT UNSIGNED per the engine spec.
-- ============================================================================

-- ---------------------------------------------------------------------------
-- 1. Farmer Experience & Intelligence Preferences
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS farmer_intelligence_profiles (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  experience_level ENUM('beginner', 'intermediate', 'experienced') NOT NULL DEFAULT 'beginner',
  preferred_language ENUM('en', 'sw') NOT NULL DEFAULT 'en',
  daily_reminder_time TIME NOT NULL DEFAULT '06:30:00',
  timezone VARCHAR(64) NOT NULL DEFAULT 'Africa/Nairobi',
  show_explore_nudges TINYINT(1) NOT NULL DEFAULT 1,
  show_update_strip TINYINT(1) NOT NULL DEFAULT 1,
  ai_context_sharing TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  UNIQUE KEY uq_fip_user (user_id),
  KEY idx_fip_experience (experience_level),
  CONSTRAINT fk_fip_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 2. Enterprise Stage & Cycle Tracking
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS enterprise_stage_states (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  farm_id INT NOT NULL,
  enterprise_id INT NOT NULL,
  enterprise_type ENUM('crop', 'livestock') NOT NULL DEFAULT 'crop',
  enterprise_key VARCHAR(64) NOT NULL,
  enterprise_label VARCHAR(120) NOT NULL,
  stage_code VARCHAR(64) NOT NULL DEFAULT 'planned',
  stage_label VARCHAR(120) NOT NULL DEFAULT 'Planned',
  reference_date DATE NULL,
  agro_zone VARCHAR(80) NULL,
  experience_override ENUM('beginner', 'intermediate', 'experienced') NULL,
  last_evaluated_at DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  UNIQUE KEY uq_ess_enterprise (enterprise_id),
  KEY idx_ess_farm_type (farm_id, enterprise_type),
  KEY idx_ess_key_stage (enterprise_key, stage_code),
  CONSTRAINT fk_ess_farm FOREIGN KEY (farm_id) REFERENCES farms (id) ON DELETE CASCADE,
  CONSTRAINT fk_ess_enterprise FOREIGN KEY (enterprise_id) REFERENCES farm_crops (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 3. Agronomy & Husbandry Knowledge Rules Catalog
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS agronomy_checklist_rules (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  rule_code VARCHAR(80) NOT NULL,
  enterprise_type ENUM('crop', 'livestock', 'general') NOT NULL,
  enterprise_key VARCHAR(64) NOT NULL,
  stage_code VARCHAR(64) NOT NULL DEFAULT '*',
  cadence ENUM('daily_morning', 'daily_midday', 'daily_evening', 'every_3_days', 'weekly', 'stage_triggered') NOT NULL DEFAULT 'daily_morning',
  priority_score SMALLINT UNSIGNED NOT NULL DEFAULT 50,
  title_en VARCHAR(180) NOT NULL,
  title_sw VARCHAR(180) NULL,
  action_beginner_en TEXT NOT NULL,
  action_beginner_sw TEXT NULL,
  action_experienced_en TEXT NOT NULL,
  action_experienced_sw TEXT NULL,
  why_matters_en VARCHAR(255) NOT NULL,
  why_matters_sw VARCHAR(255) NULL,
  weather_conditions_json JSON NULL,
  target_route VARCHAR(160) NULL,
  ai_prompt_template VARCHAR(255) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  UNIQUE KEY uq_acr_rule_code (rule_code),
  KEY idx_acr_lookup (enterprise_type, enterprise_key, stage_code, is_active),
  KEY idx_acr_priority (priority_score)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 4. Daily Personalized To-Dos (materialized per farmer, farm & Nairobi date)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS daily_farm_todos (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  farm_id INT NOT NULL,
  enterprise_id INT NULL,
  rule_id BIGINT UNSIGNED NULL,
  todo_date DATE NOT NULL,
  source_type ENUM('knowledge_rule', 'calendar_plan', 'weather_advisory', 'custom_objective') NOT NULL DEFAULT 'knowledge_rule',
  dedup_key VARCHAR(191) NOT NULL,
  title VARCHAR(200) NOT NULL,
  description TEXT NOT NULL,
  why_today VARCHAR(255) NULL,
  badge_label VARCHAR(80) NULL,
  priority_rank SMALLINT UNSIGNED NOT NULL DEFAULT 50,
  weather_status_note VARCHAR(160) NULL,
  target_route VARCHAR(160) NULL,
  ai_prefill_prompt VARCHAR(255) NULL,
  status ENUM('pending', 'completed', 'snoozed', 'dismissed') NOT NULL DEFAULT 'pending',
  snoozed_until_date DATE NULL,
  completed_at DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  UNIQUE KEY uq_dft_user_date_dedup (user_id, todo_date, dedup_key),
  KEY idx_dft_user_date_status (user_id, todo_date, status, priority_rank),
  KEY idx_dft_farm_date (farm_id, todo_date),
  CONSTRAINT fk_dft_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_dft_farm FOREIGN KEY (farm_id) REFERENCES farms (id) ON DELETE CASCADE,
  CONSTRAINT fk_dft_enterprise FOREIGN KEY (enterprise_id) REFERENCES farm_crops (id) ON DELETE SET NULL,
  CONSTRAINT fk_dft_rule FOREIGN KEY (rule_id) REFERENCES agronomy_checklist_rules (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 5. Proactive Intelligence Nudges ("Check out / New Updates" & "Explore")
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS intelligence_nudges (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  farm_id INT NULL,
  nudge_kind ENUM('check_out_update', 'explore_next') NOT NULL,
  nudge_key VARCHAR(160) NOT NULL,
  title VARCHAR(180) NOT NULL,
  body TEXT NOT NULL,
  cta_label VARCHAR(80) NOT NULL,
  target_route VARCHAR(160) NOT NULL,
  priority_rank SMALLINT UNSIGNED NOT NULL DEFAULT 50,
  valid_for_date DATE NOT NULL,
  expires_at DATETIME(6) NULL,
  is_seen TINYINT(1) NOT NULL DEFAULT 0,
  is_dismissed TINYINT(1) NOT NULL DEFAULT 0,
  clicked_at DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  UNIQUE KEY uq_in_user_date_key (user_id, valid_for_date, nudge_key),
  KEY idx_in_user_kind_date (user_id, nudge_kind, valid_for_date, is_dismissed, priority_rank),
  KEY idx_in_farm (farm_id),
  CONSTRAINT fk_in_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_in_farm FOREIGN KEY (farm_id) REFERENCES farms (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 6. Daily To-Do & Nudge Engagement Audit Log
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS intelligence_feedback_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  farm_id INT NULL,
  todo_id BIGINT UNSIGNED NULL,
  nudge_id BIGINT UNSIGNED NULL,
  event_type ENUM('todo_completed', 'todo_reopened', 'todo_snoozed', 'nudge_clicked', 'nudge_dismissed', 'ai_task_asked') NOT NULL,
  meta_json JSON NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  KEY idx_ife_user_created (user_id, created_at),
  KEY idx_ife_todo (todo_id),
  KEY idx_ife_nudge (nudge_id),
  CONSTRAINT fk_ife_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_ife_farm FOREIGN KEY (farm_id) REFERENCES farms (id) ON DELETE SET NULL,
  CONSTRAINT fk_ife_todo FOREIGN KEY (todo_id) REFERENCES daily_farm_todos (id) ON DELETE SET NULL,
  CONSTRAINT fk_ife_nudge FOREIGN KEY (nudge_id) REFERENCES intelligence_nudges (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 4. PERSISTED SETUP LIFECYCLE AND DASHBOARD SYNC
-- ============================================================================

-- ============================================================================
-- VAYUMA — Persisted Setup Flow, Profile Settings & Dashboard Sync Schema
-- (TiDB Cloud / MySQL 8 safe and idempotent)
-- ----------------------------------------------------------------------------
-- Realizes the 3-phase lifecycle (setup_wizard.php gate → return-login
-- bypass → profile/sidebar edits with immediate sync):
--
--   1. farmer_intelligence_profiles  + setup lifecycle columns
--        (primary_farm_id, setup_current_step, setup_completed_at,
--         last_synced_at + index). Created by 2026_12_farm_intelligence.sql;
--        every ADD COLUMN here is information_schema-guarded, so this file
--        is safe to re-run and safe to apply before OR after that migration
--        (guards no-op when the table is absent).
--   2. enterprise_stage_states       + dashboard-sync columns
--        (user_id [backfilled from farms], enterprise_category, anchor_type,
--         next_recommended_action + index). The spec's enterprise_code and
--        cycle_anchor_date reuse the existing enterprise_key / reference_date
--        columns (aliased at the SQL layer in includes/dashboard_sync.php)
--        so the intelligence engine and the sync engine never disagree.
--   3. farmer_daily_tasks            NEW — materialized daily checklist and
--        the single source of truth read by farmer_dashboard.php,
--        calendar.php (FullCalendar feed) and notifications.php deep-links.
--
-- Key types are signed INT to match the existing users / farms / farm_crops
-- primary keys (UNSIGNED keys would refuse the foreign keys below).
-- Run with: php run_migration.php database/migrations/2026_12_setup_wizard_sync.sql
-- ============================================================================

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------------
-- 1. Setup lifecycle columns on farmer_intelligence_profiles
-- ---------------------------------------------------------------------------
SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'farmer_intelligence_profiles' AND COLUMN_NAME = 'primary_farm_id');
SET @s := IF(@i = 0, 'ALTER TABLE farmer_intelligence_profiles ADD COLUMN primary_farm_id INT NULL', 'SELECT "primary_farm_id exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'farmer_intelligence_profiles' AND COLUMN_NAME = 'setup_current_step');
SET @s := IF(@i = 0, 'ALTER TABLE farmer_intelligence_profiles ADD COLUMN setup_current_step TINYINT UNSIGNED NOT NULL DEFAULT 1', 'SELECT "setup_current_step exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'farmer_intelligence_profiles' AND COLUMN_NAME = 'setup_completed_at');
SET @s := IF(@i = 0, 'ALTER TABLE farmer_intelligence_profiles ADD COLUMN setup_completed_at DATETIME NULL DEFAULT NULL', 'SELECT "setup_completed_at exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'farmer_intelligence_profiles' AND COLUMN_NAME = 'last_synced_at');
SET @s := IF(@i = 0, 'ALTER TABLE farmer_intelligence_profiles ADD COLUMN last_synced_at DATETIME NULL DEFAULT NULL', 'SELECT "last_synced_at exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM information_schema.STATISTICS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'farmer_intelligence_profiles' AND INDEX_NAME = 'idx_setup_completed');
SET @s := IF(@i = 0, 'CREATE INDEX idx_setup_completed ON farmer_intelligence_profiles (setup_completed_at)', 'SELECT "idx_setup_completed exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 2. Dashboard-sync columns on enterprise_stage_states
-- ---------------------------------------------------------------------------
SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enterprise_stage_states' AND COLUMN_NAME = 'user_id');
SET @s := IF(@i = 0, 'ALTER TABLE enterprise_stage_states ADD COLUMN user_id INT NULL', 'SELECT "ess user_id exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enterprise_stage_states' AND COLUMN_NAME = 'enterprise_category');
SET @s := IF(@i = 0, 'ALTER TABLE enterprise_stage_states ADD COLUMN enterprise_category ENUM(''cereals_staples'',''horticulture'',''tree_perennial'',''livestock_poultry'') NULL', 'SELECT "enterprise_category exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enterprise_stage_states' AND COLUMN_NAME = 'anchor_type');
SET @s := IF(@i = 0, 'ALTER TABLE enterprise_stage_states ADD COLUMN anchor_type ENUM(''planting'',''calving'',''batch_start'',''manual_stage'') NOT NULL DEFAULT ''manual_stage''', 'SELECT "anchor_type exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enterprise_stage_states' AND COLUMN_NAME = 'next_recommended_action');
SET @s := IF(@i = 0, 'ALTER TABLE enterprise_stage_states ADD COLUMN next_recommended_action VARCHAR(255) NULL DEFAULT NULL', 'SELECT "next_recommended_action exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM information_schema.STATISTICS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enterprise_stage_states' AND INDEX_NAME = 'idx_ess_user_farm');
SET @s := IF(@i = 0, 'CREATE INDEX idx_ess_user_farm ON enterprise_stage_states (user_id, farm_id)', 'SELECT "idx_ess_user_farm exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Backfill user_id from the owning farm (ownership is always via farms.user_id).
-- Guarded: runs only when both the table and the new column exist.
SET @t := (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enterprise_stage_states');
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enterprise_stage_states' AND COLUMN_NAME = 'user_id');
SET @s := IF(@t = 1 AND @c = 1, 'UPDATE enterprise_stage_states ess INNER JOIN farms f ON f.id = ess.farm_id SET ess.user_id = f.user_id WHERE ess.user_id IS NULL', 'SELECT "ess user_id backfill skipped"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 3. Daily Actionable Checklist Tasks (single source of truth)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS farmer_daily_tasks (
  id INT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  farm_id INT NOT NULL,
  enterprise_id INT NULL,
  task_date DATE NOT NULL,
  title VARCHAR(180) NOT NULL,
  guidance_note TEXT NULL,
  task_source ENUM('stage_engine', 'weather_advisory', 'setup_nudge', 'custom_objective') NOT NULL DEFAULT 'stage_engine',
  priority ENUM('high', 'normal', 'low') NOT NULL DEFAULT 'normal',
  is_completed TINYINT(1) NOT NULL DEFAULT 0,
  completed_at DATETIME NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_daily_task_dedup (user_id, farm_id, task_date, title),
  KEY idx_user_date (user_id, task_date),
  CONSTRAINT fk_fdt_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_fdt_farm FOREIGN KEY (farm_id) REFERENCES farms (id) ON DELETE CASCADE,
  CONSTRAINT fk_fdt_enterprise FOREIGN KEY (enterprise_id) REFERENCES farm_crops (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 7. VERIFICATION (run these SELECTs after the script finishes)
-- ============================================================================

SELECT 'required_tables' AS check_name, COUNT(*) AS found,
       (SELECT COUNT(*) FROM (
           SELECT 'onboarding_phone_locks' AS table_name UNION ALL
           SELECT 'onboarding_records' UNION ALL
           SELECT 'onboarding_unlock_limits' UNION ALL
           SELECT 'farms' UNION ALL
           SELECT 'farm_locations' UNION ALL
           SELECT 'farm_crops' UNION ALL
           SELECT 'farm_activities' UNION ALL
           SELECT 'farmer_onboarding_progress' UNION ALL
           SELECT 'farmer_intelligence_profiles' UNION ALL
           SELECT 'enterprise_stage_states' UNION ALL
           SELECT 'farmer_daily_tasks'
       ) required) AS expected
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('onboarding_phone_locks','onboarding_records','onboarding_unlock_limits',
                     'farms','farm_locations','farm_crops','farm_activities',
                     'farmer_onboarding_progress','farmer_intelligence_profiles',
                     'enterprise_stage_states','farmer_daily_tasks');

SELECT 'required_columns' AS check_name, COUNT(*) AS found,
       (SELECT COUNT(*) FROM (
           SELECT 'users.phone_identity' AS column_name UNION ALL
           SELECT 'users.email_identity' UNION ALL
           SELECT 'farmer_profiles.farmer_id' UNION ALL
           SELECT 'farmer_profiles.farmer_id_ciphertext' UNION ALL
           SELECT 'onboarding_records.farmer_id' UNION ALL
           SELECT 'onboarding_records.farmer_id_ciphertext' UNION ALL
           SELECT 'onboarding_records.claim_attempts' UNION ALL
           SELECT 'onboarding_records.claimed_by_user_id' UNION ALL
           SELECT 'farmer_intelligence_profiles.primary_farm_id' UNION ALL
           SELECT 'farmer_intelligence_profiles.setup_current_step' UNION ALL
           SELECT 'farmer_intelligence_profiles.setup_completed_at' UNION ALL
           SELECT 'farmer_intelligence_profiles.last_synced_at' UNION ALL
           SELECT 'enterprise_stage_states.user_id' UNION ALL
           SELECT 'enterprise_stage_states.enterprise_category' UNION ALL
           SELECT 'enterprise_stage_states.anchor_type' UNION ALL
           SELECT 'enterprise_stage_states.next_recommended_action'
       ) required) AS expected
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND (TABLE_NAME, COLUMN_NAME) IN (
      ('users','phone_identity'), ('users','email_identity'),
      ('farmer_profiles','farmer_id'), ('farmer_profiles','farmer_id_ciphertext'),
      ('onboarding_records','farmer_id'), ('onboarding_records','farmer_id_ciphertext'),
      ('onboarding_records','claim_attempts'),
      ('onboarding_records','claimed_by_user_id'),
      ('farmer_intelligence_profiles','primary_farm_id'),
      ('farmer_intelligence_profiles','setup_current_step'),
      ('farmer_intelligence_profiles','setup_completed_at'),
      ('farmer_intelligence_profiles','last_synced_at'),
      ('enterprise_stage_states','user_id'),
      ('enterprise_stage_states','enterprise_category'),
      ('enterprise_stage_states','anchor_type'),
      ('enterprise_stage_states','next_recommended_action')
  );

-- Expected: found = expected (11 tables and 16 columns).
