-- ============================================================================
-- VAYUMA — TiDB Cloud one-shot apply bundle (generated 2026-12-06)
-- Paste the WHOLE file into the TiDB Cloud SQL editor and run once.
-- Idempotent: every statement is CREATE-IF-NOT-EXISTS, information_schema-
-- guarded, or ON-DUPLICATE-KEY — safe to re-run.
-- Order: (1) farm intelligence 6 tables -> (2) setup/sync columns+tasks ->
-- (3) weather/calendar suite -> (4) 73-rule KB seed -> (5) verification.
-- Prerequisites: core tables users, farms, farm_crops (+ user_subscriptions
-- optional — its 3 trial columns are guarded and skip if the table is absent).
-- ============================================================================

-- ============================ PART 1 of 4: SCHEMA ============================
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

-- ============================ PART 2 of 4: SCHEMA ============================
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
SET @s := IF(@i = 0, 'ALTER TABLE farmer_intelligence_profiles ADD COLUMN primary_farm_id INT NULL AFTER user_id', 'SELECT "primary_farm_id exists"');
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
SET @s := IF(@i = 0, 'ALTER TABLE enterprise_stage_states ADD COLUMN user_id INT NULL AFTER id', 'SELECT "ess user_id exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enterprise_stage_states' AND COLUMN_NAME = 'enterprise_category');
SET @s := IF(@i = 0, 'ALTER TABLE enterprise_stage_states ADD COLUMN enterprise_category ENUM(''cereals_staples'',''horticulture'',''tree_perennial'',''livestock_poultry'') NULL AFTER enterprise_label', 'SELECT "enterprise_category exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enterprise_stage_states' AND COLUMN_NAME = 'anchor_type');
SET @s := IF(@i = 0, 'ALTER TABLE enterprise_stage_states ADD COLUMN anchor_type ENUM(''planting'',''calving'',''batch_start'',''manual_stage'') NOT NULL DEFAULT ''manual_stage'' AFTER reference_date', 'SELECT "anchor_type exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enterprise_stage_states' AND COLUMN_NAME = 'next_recommended_action');
SET @s := IF(@i = 0, 'ALTER TABLE enterprise_stage_states ADD COLUMN next_recommended_action VARCHAR(255) NULL DEFAULT NULL AFTER anchor_type', 'SELECT "next_recommended_action exists"');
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

-- ============================ PART 3 of 4: SCHEMA ============================
-- =============================================================================
-- VAYUMA · Weather Intelligence, Smart Calendar & Trial Reconciliation
-- Migration: 2026_12_weather_calendar_subscription_suite.sql
-- Target:    TiDB Cloud & MySQL 8.0+ (UTF8MB4, InnoDB, zero triggers)
-- Idempotent: Safe to run multiple times without errors or destructive changes.
-- =============================================================================

SET NAMES utf8mb4;

-- -----------------------------------------------------------------------------
-- 1. farm_weather_cache
--    Per-farm cached weather payload (Open-Meteo current + hourly + 7-day daily)
--    with explicit fetched_at / expires_at / is_stale fallback flags.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS farm_weather_cache (
  id BIGINT NOT NULL AUTO_INCREMENT,
  farm_id INT NOT NULL,
  user_id INT NOT NULL,
  provider VARCHAR(40) NOT NULL DEFAULT 'open-meteo',
  latitude DECIMAL(9,6) NOT NULL,
  longitude DECIMAL(9,6) NOT NULL,
  timezone VARCHAR(64) NOT NULL DEFAULT 'Africa/Nairobi',
  location_label VARCHAR(160) NOT NULL DEFAULT '',
  approximate_location TINYINT(1) NOT NULL DEFAULT 0,
  payload_json MEDIUMTEXT NOT NULL,
  fetched_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  is_stale TINYINT(1) NOT NULL DEFAULT 0,
  last_error VARCHAR(255) DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_farm_weather_cache_farm (farm_id),
  KEY idx_farm_weather_cache_user_exp (user_id, expires_at),
  CONSTRAINT fk_farm_weather_cache_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE CASCADE,
  CONSTRAINT fk_farm_weather_cache_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 2. farm_calendar_events
--    FullCalendar-backed smart agricultural events with recurrence series,
--    detached single-occurrence exceptions (recurrence_parent_id +
--    recurrence_exception_date), reminder offsets, and offline idempotency
--    (client_mutation_id UUID).
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS farm_calendar_events (
  id BIGINT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  farm_id INT NOT NULL,
  crop_id INT DEFAULT NULL,
  legacy_activity_id BIGINT DEFAULT NULL,
  title VARCHAR(180) NOT NULL,
  description VARCHAR(1000) DEFAULT NULL,
  category ENUM('planting','irrigation','fertilizing','spraying','harvesting','scouting','personal_reminder') NOT NULL DEFAULT 'personal_reminder',
  start_at DATETIME NOT NULL,
  end_at DATETIME DEFAULT NULL,
  all_day TINYINT(1) NOT NULL DEFAULT 1,
  recurrence_type ENUM('none','daily','weekly','biweekly','monthly','custom') NOT NULL DEFAULT 'none',
  recurrence_rule VARCHAR(255) DEFAULT NULL,
  recurrence_until DATE DEFAULT NULL,
  recurrence_parent_id BIGINT DEFAULT NULL,
  recurrence_exception_date DATE DEFAULT NULL,
  is_cancelled_occurrence TINYINT(1) NOT NULL DEFAULT 0,
  priority ENUM('low','medium','high','critical') NOT NULL DEFAULT 'medium',
  reminder_offset_minutes INT DEFAULT NULL,
  status ENUM('planned','in_progress','completed','skipped','overdue') NOT NULL DEFAULT 'planned',
  notes VARCHAR(1500) DEFAULT NULL,
  completed_at DATETIME DEFAULT NULL,
  client_mutation_id VARCHAR(64) DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_fce_user_mutation (user_id, client_mutation_id),
  UNIQUE KEY uq_fce_legacy_activity (legacy_activity_id),
  KEY idx_fce_user_start (user_id, start_at),
  KEY idx_fce_farm_start (farm_id, start_at),
  KEY idx_fce_farm_status (farm_id, status),
  KEY idx_fce_parent_exdate (recurrence_parent_id, recurrence_exception_date),
  CONSTRAINT fk_fce_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_fce_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE CASCADE,
  CONSTRAINT fk_fce_crop FOREIGN KEY (crop_id) REFERENCES farm_crops(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 3. farm_event_reminders
--    Scheduled reminders per calendar event, processed idempotently by
--    scripts/process_reminders.php across in_app, email, sms, and web_push.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS farm_event_reminders (
  id BIGINT NOT NULL AUTO_INCREMENT,
  event_id BIGINT NOT NULL,
  user_id INT NOT NULL,
  farm_id INT NOT NULL,
  remind_at DATETIME NOT NULL,
  offset_minutes INT NOT NULL DEFAULT 60,
  channel ENUM('in_app','email','sms','web_push') NOT NULL DEFAULT 'in_app',
  status ENUM('pending','sent','skipped','cancelled','failed') NOT NULL DEFAULT 'pending',
  dedupe_key VARCHAR(160) NOT NULL,
  sent_at DATETIME DEFAULT NULL,
  error_note VARCHAR(255) DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_fer_dedupe (dedupe_key),
  KEY idx_fer_due (status, remind_at),
  KEY idx_fer_event (event_id),
  KEY idx_fer_user (user_id, status),
  CONSTRAINT fk_fer_event FOREIGN KEY (event_id) REFERENCES farm_calendar_events(id) ON DELETE CASCADE,
  CONSTRAINT fk_fer_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_fer_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 4. farm_activity_recommendations
--    Actionable weather-to-task advisories comparing Open-Meteo thresholds
--    against scheduled farm_calendar_events (Spray wind/rain, Fertilizer leach,
--    Irrigation skip, Heat/ET0 spike, Cold/Frost alert).
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS farm_activity_recommendations (
  id BIGINT NOT NULL AUTO_INCREMENT,
  farm_id INT NOT NULL,
  user_id INT NOT NULL,
  crop_id INT DEFAULT NULL,
  event_id BIGINT DEFAULT NULL,
  rule_code VARCHAR(80) NOT NULL,
  severity ENUM('low','medium','high','critical') NOT NULL DEFAULT 'medium',
  title VARCHAR(200) NOT NULL,
  advisory_text VARCHAR(800) NOT NULL,
  recommended_action VARCHAR(160) DEFAULT NULL,
  metric_summary VARCHAR(160) DEFAULT NULL,
  suggested_date DATE DEFAULT NULL,
  status ENUM('active','rescheduled','dismissed','expired') NOT NULL DEFAULT 'active',
  dedupe_key VARCHAR(160) NOT NULL,
  forecast_fetched_at DATETIME DEFAULT NULL,
  expires_at DATETIME DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_far_dedupe (dedupe_key),
  KEY idx_far_farm_status (farm_id, status),
  KEY idx_far_user_status (user_id, status),
  CONSTRAINT fk_far_farm FOREIGN KEY (farm_id) REFERENCES farms(id) ON DELETE CASCADE,
  CONSTRAINT fk_far_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 5. Reconcile trial columns on user_subscriptions (existing billing engine)
--    Preserves existing user_subscriptions columns; adds only if absent.
-- -----------------------------------------------------------------------------
SET @has_sub_table := (
  SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_subscriptions'
);

SET @has_used_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_subscriptions' AND COLUMN_NAME = 'has_used_trial'
);
SET @sql_used := IF(
  @has_sub_table > 0 AND @has_used_col = 0,
  'ALTER TABLE user_subscriptions ADD COLUMN has_used_trial TINYINT(1) NOT NULL DEFAULT 0',
  'SELECT 1'
);
PREPARE vayuma_trial_stmt1 FROM @sql_used;
EXECUTE vayuma_trial_stmt1;
DEALLOCATE PREPARE vayuma_trial_stmt1;

SET @has_started_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_subscriptions' AND COLUMN_NAME = 'trial_started_at'
);
SET @sql_started := IF(
  @has_sub_table > 0 AND @has_started_col = 0,
  'ALTER TABLE user_subscriptions ADD COLUMN trial_started_at DATETIME NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE vayuma_trial_stmt2 FROM @sql_started;
EXECUTE vayuma_trial_stmt2;
DEALLOCATE PREPARE vayuma_trial_stmt2;

SET @has_ends_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_subscriptions' AND COLUMN_NAME = 'trial_ends_at'
);
SET @sql_ends := IF(
  @has_sub_table > 0 AND @has_ends_col = 0,
  'ALTER TABLE user_subscriptions ADD COLUMN trial_ends_at DATETIME NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE vayuma_trial_stmt3 FROM @sql_ends;
EXECUTE vayuma_trial_stmt3;
DEALLOCATE PREPARE vayuma_trial_stmt3;

-- ============================ PART 4 of 4: KB SEED ============================
-- ============================================================================
-- VAYUMA — Seed: agronomy_checklist_rules catalog (SQL edition of
-- database/tools/seed_intel_rules.php, generated from lib/farm_intel_kb.php).
-- Idempotent: INSERT ... ON DUPLICATE KEY UPDATE on rule_code. Re-running
-- after a KB copy change refreshes the catalog without duplicating rows.
-- Paste AFTER 2026_12_farm_intelligence.sql. Re-runnable.
-- Rules: 73 | Generated: 2026-12-06
-- ============================================================================

SET NAMES utf8mb4;

INSERT INTO agronomy_checklist_rules (rule_code, enterprise_type, enterprise_key, stage_code, cadence, priority_score, title_en, title_sw, action_beginner_en, action_beginner_sw, action_experienced_en, action_experienced_sw, why_matters_en, why_matters_sw, weather_conditions_json, target_route, ai_prompt_template) VALUES
('maize_plant_window', 'crop', 'maize', 'planned,not_planted', 'stage_triggered', 35, 'Confirm planting readiness', 'Thibitisha utayari wa kupanda', 'Squeeze a handful of soil at hand depth: it should mould then crumble. Line up certified seed and basal fertilizer, and keep fertilizer off the seed in the hole.', 'Kanda udongo kiganja kimoja kwa kina cha mkono: unapaswa kushikana kisha kubomoka. Andaa mbegu bora na mbolea ya kupandia, na usigusishe mbolea na mbegu shimo.', 'Verify soil moisture and lock the planting date against onset rains; confirm seed rate and basal placement.', 'Thibitisha unyevu wa udongo na weka tarehe ya kupanda kulingana na mvua; hakikisha kiwango cha mbegu na mbolea.', 'Planting into moisture gives even emergence and a head start on weeds.', 'Kupanda kwenye unyevu huleta kuchipua sawa na kuongoza dhidi ya magugu.', NULL, 'calendar.php', 'Is my %s ready for planting? What should I check first?'),
('maize_faw_scout', 'crop', 'maize', 'establishment,vegetative', 'daily_morning', 12, 'Scout for Fall Armyworm', 'Peleleza Fall Armyworm (viwavi jeshi)', 'Walk a zigzag and pull open the funnel (whorl) of 5–10 plants. Look for ragged shot-holes, window-pane patches or sawdust-like frass with small green-brown caterpillars inside.', 'Tembea kwa mstari wa zigzag na fungua bomba (kikombe) cha mimea 5–10. Tafuta matundu, mabaka meupe kama dirisha au vumbi kama unga wa mbao na viwavi wadogo ndani.', 'Score FAW incidence across the block; spot-treat hotspots early morning or late evening with the nozzle at the whorl, per label.', 'Kadiria kiwango cha FAW shambani; tibu sehemu zilizoathirika asubuhi au jioni ukielekeza dawa kwenye kikombe, kufuatana na lebo.', 'Early whorl feeding is easy to miss and explodes fast in warm weather.', 'Uharibifu wa mapema hujificha na huenea haraka kwenye joto.', '{"spray":true}', 'crop_health.php', 'I found Fall Armyworm signs on my %s. What IPM steps should I take today?'),
('maize_topdress', 'crop', 'maize', 'vegetative,flowering', 'stage_triggered', 30, 'Top-dress on moist soil', 'Weka mbolea ya juu kwenye udongo wenye unyevu', 'Weed first, then side-dress CAN a hand-width from the stem when soil is damp (light rain helps it dissolve). Do not heap fertilizer against stalks.', 'Palilia kwanza, kisha weka CAN kando ya shina kwa upana wa mkono udongo ukiwa na unyevu (mvua kidogo husaidia kuyeyusha). Usilundike mbolea kwenye mashina.', 'Side-dress at knee-to-waist height on moist, weed-free soil; align with forecast rain to wash nitrogen in.', 'Weka mbolea mimea ikiwa goti hadi kiuno kwenye udongo wenye unyevu usio na magugu; sambamba na mvua inayotarajiwa.', 'Nitrogen at rapid growth sets cob size; dry-spread CAN can scorch and waste.', 'Nitrojeni wakati wa ukuaji huamua ukubwa wa mahindi; mbolea kavu inaweza kuunguza.', '{"boost":{"max_rain_prob":70}}', 'calendar.php', 'When exactly should I top-dress my %s this week?'),
('maize_flower_stress', 'crop', 'maize', 'flowering,fruiting', 'daily_morning', 28, 'Watch silking moisture stress', 'Angalia ukosefu wa maji wakati wa maua', 'Check silks are fresh, not dried and brown too early, and leaves are not rolled by midday. Note stalk borer holes or mouldy cobs in wet spells.', 'Hakikisha nywele za mahindi ni freshi, hazijakauka mapema, na majani hayajakunjwa mchana. Angalia matundu ya wadudu au mahindi yenye ukungu.', 'Confirm even pollination and soil moisture through grain fill; flag borer or cob-rot pressure for targeted action.', 'Thibitisha uchavushaji sawa na unyevu wakati wa kujaza nafaka; bainisha wadudu au uozo wa mahindi kwa hatua.', 'Dry stress at silking cuts kernel rows permanently.', 'Ukavu wakati wa maua hupunguza safu za punje kabisa.', NULL, 'weather.php', 'My %s is silking. How do I protect pollination in this weather?'),
('maize_harvest_ready', 'crop', 'maize', 'maturity,harvest', 'stage_triggered', 22, 'Check dry-down and harvest timing', 'Angalia ukaushaji na wakati wa kuvuna', 'Peel a few husks: hard, dented kernels and dry papery husks mean ready. Harvest promptly and dry cobs off bare ground to stop mould and weevils.', 'Chanua maganda machache: punje ngumu na maganda makavu maana ni tayari. Vuna mapema na kausha mahindi juu ya turubai kuzuia ukungu na wadudu.', 'Sample kernel moisture across the block; schedule harvest ahead of forecast rain and plan shelling, drying and storage.', 'Pima unyevu wa punje sehemu mbalimbali; panga mavuno kabla ya mvua na andaa kupura, kukausha na kuhifadhi.', 'Field-delayed cobs pick up mould and storage pests fast.', 'Mahindi yanayochelewa shambani hupata ukungu na wadudu wa ghala haraka.', NULL, 'add_produce.php', 'My %s is maturing. How do I time harvest and storage?'),
('beans_plant_spacing', 'crop', 'beans', 'planned,not_planted', 'stage_triggered', 40, 'Prepare fine, drained seedbed', 'Andaa shamba lililosawazishwa lisilotuama maji', 'Break clods, clear trash and plant certified seed 3–5 cm deep in rows. Beans hate waterlogging, so ridge slightly where rain ponds.', 'Vunja mave, safisha taka na panda mbegu bora sentimita 3–5 kwa mistari. Maharagwe hayapendi maji kutuama, panda juu kidogo maji yanapotuama.', 'Set row spacing for airflow and weeding access; inoculate where practised and confirm drainage.', 'Weka nafasi za mistari kwa mzunguko wa hewa na upaliliaji; tumia chanjo ya mbegu inapofaa na hakikisha mifereji.', 'Good drainage and spacing cut root rot and foliar disease all season.', 'Mifereji na nafasi nzuri hupunguza uozo wa mizizi na magonjwa ya majani msimu wote.', NULL, 'calendar.php', 'How do I prepare the best seedbed for my %s?'),
('beans_beanfly', 'crop', 'beans', 'establishment,vegetative', 'daily_morning', 20, 'Check seedlings for bean fly', 'Angalia miche kwa nzi wa maharagwe (bean fly)', 'Look for yellowing, wilting or swollen cracked stems at soil level, plus cut seedlings (cutworms). Gap-fill early so the stand stays even.', 'Tafuta manjano, kunyauka au shina kuvimba na kupasuka usawa wa udongo, pamoja na miche iliyokatwa. Jaza mapengo mapema.', 'Score bean fly and cutworm incidence; earth up lightly to support damaged stems and rogue severe cases.', 'Kadiria kiwango cha bean fly na wadudu; funika udongo kidogo kuimarisha mashina na ondoa mimea iliyoharibika sana.', 'Bean fly kills young plants outright; early action saves the stand.', 'Bean fly huua miche kabisa; hatua ya mapema huokoa shamba.', NULL, 'crop_health.php', 'My young %s are yellowing at the stem base. What should I check?'),
('beans_flower_pods', 'crop', 'beans', 'flowering,fruiting', 'daily_morning', 25, 'Protect flowers and filling pods', 'Linda maua na makaka yanayojaza', 'Scout for aphids clustered on shoots, pod borer holes and rust spots. Avoid walking through wet plants: it spreads leaf spots.', 'Peleleza vidukari kwenye vichipukizi, matundu ya wadudu kwenye makaka na madoa ya kutu. Usipite kwenye mimea michovu: hueneza madoa.', 'Check flower retention and pod set; hold traffic off wet canopy and time any spray to dry calm hours with PHI observed.', 'Angalia mabakio ya maua na makaka; epuka kupita kwenye majani machovu na nyunyiza wakati mkavu na tulivu.', 'Flower drop and pod damage now decide final yield directly.', 'Kuanguka kwa maua na uharibifu wa makaka sasa huamua mavuno ya mwisho.', '{"spray":true,"boost":{"min_humidity":80}}', 'crop_health.php', 'Aphids and rust are showing on my flowering %s. What is the safest plan?'),
('beans_harvest_cure', 'crop', 'beans', 'maturity,harvest', 'stage_triggered', 24, 'Harvest dry pods without shattering', 'Vuna makaka makavu bila kumwaga', 'Pull or cut plants when most pods are yellow-dry, then dry further on tarpaulins. Thresh gently and winnow before bagging.', 'Ng’oa au kata mimea makaka mengi yakiwa manjano-makavu, kisha kausha zaidi juu ya turubai. Pura taratibu na pepeta kabla ya kufunga.', 'Time harvest at ~14–16% grain moisture; dry on canvas, thresh clean and grade before listing.', 'Vuna unyevu wa punje ukiwa ~14–16%; kausha juu ya turubai, pura safi na panga madaraja kabla ya kuuza.', 'Over-dry field pods shatter and spill yield onto the soil.', 'Makaka yanayokauka sana shambani hupasuka na kumwaga mavuno.', NULL, 'add_produce.php', 'My %s pods are drying. How do I harvest and cure for top grade?'),
('potato_seed_hill', 'crop', 'irish_potato', 'planned,not_planted,establishment', 'stage_triggered', 32, 'Plant clean seed and ridge soil', 'Panda mbegu safi na funika udongo (matuta)', 'Use certified seed tubers, plant in furrows and earth up (hill) as shoots grow so tubers never see sunlight or tuber moth.', 'Tumia mbegu bora zilizothibitishwa, panda kwenye mifereji na funika udongo (matuta) chipukizi zinapokua ili viazi visione jua wala nondo.', 'Confirm seed certification and build high ridges early; good hilling is the cheapest tuber-moth and greening control.', 'Thibitisha ubora wa mbegu na jenga matuta mapema; matuta mazuri ndiyo kinga rahisi dhidi ya nondo na kijani.', 'Exposed tubers turn green and bitter; moths enter through cracks.', 'Viazi vilivyo wazi hugeuka kijani na kuchungu; nondo huingia kwenye nyufa.', NULL, 'calendar.php', 'How do I set up ridges and spacing for my %s?'),
('potato_blight_watch', 'crop', 'irish_potato', 'vegetative,flowering,fruiting', 'daily_morning', 14, 'Scout lower leaves for late blight', 'Peleleza majani ya chini kwa late blight (baku)', 'Check under lower and middle leaves for dark water-soaked spots with pale edges. In damp weather check daily and remove badly hit leaves carefully.', 'Angalia chini ya majani ya chini na ya kati kwa madoa meusi yenye unyevu na kingo hafifu. Kwenye unyevu peleleza kila siku na ondoa majani yaliyoathirika.', 'Scout for sporulating lesions pre-10am; keep the protective spray interval tight under blight pressure and rotate modes of action.', 'Peleleza vidonda kabla ya saa 4 asubuhi; kaza vipindi vya dawa ya kinga kwenye shinikizo na badilisha aina za dawa.', 'Late blight can defoliate a field within days in cool damp weather.', 'Late blight inaweza kumaliza majani ya shamba kwa siku chache kwenye baridi na unyevu.', '{"spray":true,"boost":{"min_humidity":80}}', 'crop_health.php', 'Late blight pressure is high on my %s. What is my spray and scouting plan?'),
('potato_wilt_watch', 'crop', 'irish_potato', 'vegetative,flowering,fruiting', 'every_3_days', 22, 'Watch for bacterial wilt in daytime heat', 'Angalia mnyauko wa bakteria wakati wa joto la mchana', 'Plants that wilt at midday yet recover at night, with yellowing lower leaves, suspect bacterial wilt. Mark, uproot and dispose off-field; disinfect tools.', 'Mimea inayolegea mchana na kurudia jioni, na majani ya chini manjano, shuku mnyauko wa bakteria. Weka alama, ng’oa na tupa mbali; safisha zana.', 'Rogue suspect wilt foci immediately with soil, restrict movement through the block and rotate out of solanums next season.', 'Ondoa mara moja mimea inayoshukiwa na udongo wake, zuia kupita shambani na badilisha mazao msimu ujao.', 'Bacterial wilt spreads in soil and water; one plant can seed the whole ridge.', 'Mnyauko huenea kwenye udongo na maji; mmea mmoja unaweza kuambukiza tuta lote.', NULL, 'crop_health.php', 'Some %s plants wilt at midday. How do I confirm and contain bacterial wilt?'),
('potato_harvest_cure', 'crop', 'irish_potato', 'maturity,harvest', 'stage_triggered', 26, 'Time harvest and cure skins', 'Panga mavuno na kausha maganda', 'When tops yellow and dry, wait about two weeks for skins to set, then dig carefully on a dry day. Cure in shade before bagging.', 'Majani yakianza manjano na kukauka, subiri kama wiki mbili maganda yashikane, kisha chimba kwa uangalifu siku kavu. Kausha kivulini kabla ya kufunga.', 'Dehaulm at maturity, allow skin-set, harvest dry and grade out cuts, greens and rots before storage or listing.', 'Kata majani ukomavu ukifika, subiri maganda, vuna kikavu na ondoa vilivyokatwa, kijani na vilivyo oza.', 'Set skins and dry harvest cut storage rot dramatically.', 'Maganda yaliyoshikana na mavuno makavu hupunguza uozo ghalani sana.', NULL, 'add_produce.php', 'My %s tops are dying back. Walk me through harvest and curing.'),
('cassava_cuttings', 'crop', 'cassava', 'planned,not_planted', 'stage_triggered', 38, 'Source clean cuttings and mound rows', 'Tafuta vipande safi na panda kwa matuta', 'Take cuttings only from healthy, mosaic-free mother plants. Plant on mounds or ridges so water drains away from the stems.', 'Chukua vipande kutoka mimea yenye afya isiyo na madoa. Panda juu ya matuta ili maji yasituame kwenye mashina.', 'Verify cutting source health and plant fresh, correctly oriented cuttings into drained mounds at the rains.', 'Thibitisha afya ya vipande na panda vipya kwa mwelekeo sahihi kwenye matuta mvua zinapoanza.', 'Virus starts with the cutting; clean material is the whole battle.', 'Virusi huanzia kipande; vipande safi ndiyo ushindi wenyewe.', NULL, 'calendar.php', 'How do I select and plant clean %s cuttings?'),
('cassava_cmd_watch', 'crop', 'cassava', 'establishment,vegetative,flowering', 'every_3_days', 24, 'Scout for mosaic and brown streak', 'Peleleza madoa (mosaic) na michirizi ya kahawia', 'Look for yellow-green mosaic patches, twisted leaves or brown streaks on stems. Uproot sick young plants early to protect the rest.', 'Tafuta mabaka ya manjano-kijani, majani yaliyopotoka au michirizi ya kahawia kwenye mashina. Ng’oa mimea michanga wagonjwa mapema.', 'Rogue CMD/CBSD symptomatic plants promptly and monitor whitefly pressure as the vector.', 'Ondoa mara mimea yenye dalili za CMD/CBSD na fuatilia nzi weupe wanaoeneza.', 'Mosaic and brown streak ruin roots from the inside; roguing early saves the field.', 'Magonjwa huharibu mizizi ndani; kung’oa mapema huokoa shamba.', NULL, 'crop_health.php', 'I see mosaic patterns on my %s leaves. What should I do?'),
('cassava_weed_mite', 'crop', 'cassava', 'establishment,vegetative', 'weekly', 45, 'Keep young cassava weed-free', 'Weka mhogo mchanga bila magugu', 'Weed the first 3–4 months so the canopy can close. Also check shoot tips for mites (stunted, bronzed new leaves) in dry spells.', 'Palilia miezi 3–4 ya kwanza ili majani yafunike. Kwenye ukavu angalia vichipukizi kwa wadudu (majani madogo yenye rangi).', 'Hold the critical weed-free window to canopy closure; flag green-mite tip damage for resistant-variety planning.', 'Dumisha kipindi muhimu bila magugu hadi majani yafunike; bainisha uharibifu wa wadudu kwa kupanga mbegu sugu.', 'Early weed competition stunts cassava for the whole season.', 'Magugu ya mapema hudumaza mhogo msimu wote.', NULL, 'calendar.php', 'My young %s is weedy. What is the most effective weeding plan?'),
('sorghum_shootfly', 'crop', 'sorghum', 'establishment,vegetative', 'daily_morning', 26, 'Check seedlings for shoot fly', 'Angalia miche kwa nzi wa chipukizi (shoot fly)', 'Dead central hearts with side tillers, or bored stems, point to shoot fly and stem borers. Gap-fill and keep the field weed-free.', 'Moyo mfu wa katikati na machipukizi kando, au mashina yenye matundu, ni dalili za shoot fly na wadudu wa shina. Jaza mapengo na palilia.', 'Score deadheart incidence; early uniform sowing at the rains is the main escape, plus timely thinning.', 'Kadiria kiwango cha vifo vya mioyo; kupanda mapema mvua zinapoanza ndiyo kinga kuu, pamoja na kupunguza mimea.', 'Shoot fly thins the stand when plants are most vulnerable.', 'Shoot fly hupunguza mimea wakati ikiwa dhaifu zaidi.', NULL, 'crop_health.php', 'Shoot fly is hitting my young %s. What works best now?'),
('sorghum_birds', 'crop', 'sorghum', 'fruiting,maturity', 'daily_morning', 20, 'Guard grain heads from birds', 'Linda masuke dhidi ya ndege', 'From milky grain to harvest, scare quelea and other birds morning and evening; harvest promptly at hard grain to cut losses.', 'Kuanzia nafaka za maziwa hadi mavuno, fukuza kwelea na ndege wengine asubuhi na jioni; vuna mapema nafaka zinapokauka.', 'Coordinate bird scaring across neighbours and harvest at physiological maturity to limit field exposure.', 'Rasilisha ufukuzi na majirani na vuna ukomavu unapofika kupunguza muda shambani.', 'Bird flocks can strip a sorghum field in days near maturity.', 'Makundi ya ndege yanaweza kumaliza shamba la mtama kwa siku ukomavu unapokaribia.', NULL, 'calendar.php', 'Birds are attacking my %s heads. What scaring plan works?'),
('millet_early_care', 'crop', 'millet', 'establishment,vegetative', 'every_3_days', 40, 'Thin, weed and check shoot pests', 'Punguza, palilia na angalia wadudu wa miche', 'Thin crowded seedlings, weed gently (roots are shallow) and look for bored stems or dead hearts from shoot fly and borers.', 'Punguza miche iliyosongana, palilia taratibu (mizizi iko juu) na tafuta mashina yenye matundu au mioyo mifu.', 'Hold target stand density through thinning and one timely weeding; flag stem-borer pressure early.', 'Dumisha msongamano sahihi kwa kupunguza na upaliliaji mmoja wa wakati; bainisha wadudu wa shina mapema.', 'Millet seedlings compete poorly; early thinning and weeding set the yield.', 'Miche ya wimbi hushindana vibaya; kupunguza na kupalilia mapema huamua mavuno.', NULL, 'calendar.php', 'How do I thin and weed young %s without damaging roots?'),
('millet_birds', 'crop', 'millet', 'fruiting,maturity', 'daily_morning', 20, 'Scare birds off filling heads', 'Fukuza ndege kwenye masuke yanayojaza', 'Guard the field morning and evening as grains harden; cut and stack heads promptly at maturity to beat birds and rain.', 'Linda shamba asubuhi na jioni nafaka zinapokauka; kata na kusanya masuke mapema ukomavu unapofika.', 'Intensify scaring from dough stage and harvest at hard grain; dry heads off the ground.', 'Kaza ulinzi kuanzia nafaka zinapougua na vuna zikiwa ngumu; kausha masuke juu ya ardhi.', 'Millet heads are a magnet for quelea right before harvest.', 'Masuke ya wimbi huvutia kwelea sana kabla ya mavuno.', NULL, 'calendar.php', 'How do I protect ripening %s from quelea birds?'),
('rice_water_weeds', 'crop', 'rice', 'establishment,vegetative', 'daily_morning', 24, 'Check water depth and weeds', 'Angalia kina cha maji na magugu', 'Keep bunds sealed and water steady at a few centimetres; pull sedges and grasses early while they are easy to remove.', 'Dumisha matuta yakiwa yamefungwa na maji sentimita chache; ng’oa magugu mapema yakiwa mepesi kuondoa.', 'Hold uniform flood depth, repair bund leaks and weed before canopy closure for maximum tillering.', 'Dumisha kina sawa cha maji, ziba matuta yanayovuja na palilia kabla majani hayajafunika.', 'Even water plus early weeding drives tiller numbers and yield.', 'Maji sawa na upaliliaji wa mapema huongeza machipukizi na mavuno.', NULL, 'calendar.php', 'What water level should I hold for my %s at this stage?'),
('rice_blast_borer', 'crop', 'rice', 'vegetative,flowering,fruiting', 'every_3_days', 22, 'Scout for blast and stem borers', 'Peleleza bakajani (blast) na wadudu wa shina', 'Look for diamond-shaped leaf spots (blast) and dead hearts or white empty panicles (borers). Drain or adjust water only as advised locally.', 'Tafuta madoa ya umbo la almasi (blast) na mioyo mifu au masuke meupe matupu (wadudu). Rekebisha maji kama unavyoshauriwa.', 'Score blast lesions and deadheart/whitehead incidence; balance nitrogen and water to slow blast spread.', 'Kadiria vidonda vya blast na mioyo mifu; sawazisha nitrojeni na maji kupunguza kuenea.', 'Blast and borers strike hardest from tillering to heading.', 'Blast na wadudu hushambulia sana kuanzia kuchipua hadi kutoa maua.', NULL, 'crop_health.php', 'Blast spots are spreading on my %s. What should I do today?'),
('sweetpotato_vines', 'crop', 'sweet_potato', 'planned,not_planted,establishment', 'stage_triggered', 38, 'Plant clean vines on mounds', 'Panda matiti safi juu ya matuta', 'Take 30 cm vine tips from healthy plants and plant on mounds or ridges. Water the first week so cuttings root fast.', 'Chukua ncha za matiti sentimita 30 kutoka mimea yenye afya na panda juu ya matuta. Mwagilia wiki ya kwanza ili kushika haraka.', 'Plant apical cuttings from virus-indexed sources into drained mounds at the rains; replant gaps within a week.', 'Panda vipande vya ncha kutoka vyanzo salama kwenye matuta mvua zinapoanza; jaza mapengo ndani ya wiki.', 'Virus-free vines on mounds decide root number and size.', 'Matiti yasiyo na virusi juu ya matuta huamua idadi na ukubwa wa viazi.', NULL, 'calendar.php', 'How do I select and plant the best %s vines?'),
('sweetpotato_weevil', 'crop', 'sweet_potato', 'vegetative,flowering,fruiting', 'weekly', 30, 'Hill cracks shut against weevils', 'Funika nyufa dhidi ya wadudu wa viazi (weevil)', 'Fill soil cracks over the roots by hilling: weevils crawl down cracks to lay eggs. Harvest on time; late roots go bitter and woody.', 'Ziba nyufa juu ya mizizi kwa kufunika udongo: wadudu hushuka kwenye nyufa kutaga. Vuna kwa wakati; viazi vinavyochelewa huchunguza.', 'Re-hill to seal cracks through bulking and schedule harvest before weevil pressure and rains peak.', 'Funika tena kuziba nyufa wakati wa kunenepa na panga mavuno kabla ya wadudu na mvua.', 'Cracked soil is an open door for sweet potato weevil.', 'Udongo wenye nyufa ni mlango wazi kwa wadudu wa viazi.', NULL, 'crop_health.php', 'How do I keep weevils out of my bulking %s?'),
('kale_harvest', 'crop', 'kale', 'vegetative,flowering,fruiting,maturity,harvest', 'daily_morning', 28, 'Pick mature outer leaves cleanly', 'Chuma majani ya nje yaliyokomaa kwa usafi', 'Harvest in the cool morning, taking lower mature leaves and leaving the growing tip. Never pick right after spraying: respect the waiting days on the label.', 'Vuna asubuhi penye baridi ukichukua majani ya chini yaliyokomaa na kuacha kichwa. Usivune mara baada ya kunyunyiza: zingatia siku za kungojea.', 'Pick on schedule to stimulate regrowth; enforce PHI strictly and grade for market the same morning.', 'Vuna kwa ratiba kuchochea kuchipua; zingatia PHI kikamilifu na panga madaraja asubuhi hiyo.', 'Regular picking keeps leaves tender and marketable.', 'Kuchuma mara kwa mara huweka majani laini na yanayouzika.', NULL, 'add_produce.php', 'What is the best picking routine for my %s this week?'),
('kale_pests', 'crop', 'kale', 'vegetative,flowering,fruiting,maturity', 'daily_morning', 16, 'Check leaf undersides for pests', 'Angalia chini ya majani kwa wadudu', 'Turn leaves over gently: black aphid clusters, whitefly dust, green caterpillars or diamondback larvae need early action before numbers explode.', 'Geuza majani taratibu: makundi ya vidukari, vumbi la nzi weupe, viwavi au viluwiluwi vya diamondback vinahitaji hatua ya mapema.', 'Scout undersides and growing points; spot-treat thresholds early and rotate chemistry to slow resistance.', 'Peleleza chini ya majani na vichwa; tibu mapema kiwango kinapofikiwa na badilisha dawa kuzuia usugu.', 'Sucking pests and caterpillars downgrade leafy veg within days.', 'Wadudu na viwavi hupunguza ubora wa mboga kwa siku chache.', '{"spray":true}', 'crop_health.php', 'Aphids and caterpillars are building on my %s. What is the safest control plan?'),
('kale_feed_water', 'crop', 'kale', 'vegetative,flowering,fruiting', 'every_3_days', 42, 'Water evenly and feed regrowth', 'Mwagilia sawa na lisha kuchipua', 'Water at the base in the morning so leaves stay dry; side-dress a little nitrogen or manure tea after heavy picking to push regrowth.', 'Mwagilia shina asubuhi majani yabaki makavu; weka mbolea kidogo baada ya kuchuma sana kuchochea kuchipua.', 'Keep soil evenly moist and spoon-feed nitrogen with the picking rhythm; mulch to hold moisture.', 'Dumisha unyevu sawa na lisha nitrojeni sambamba na uchumaji; funika udongo kuhifadhi unyevu.', 'Cut-and-come-again crops only pay when feeding matches picking.', 'Mazao ya kuchuma mara kwa mara hulipa mbolea inapolingana na uchumaji.', NULL, 'weather.php', 'How should I water and feed my %s between pickings?'),
('tomato_nursery', 'crop', 'tomato', 'planned,not_planted,establishment', 'stage_triggered', 36, 'Raise or set healthy transplants', 'Kuza au panda miche yenye afya', 'Use certified seed, harden seedlings a few days, then transplant late afternoon into moist holes. Stake early before plants flop.', 'Tumia mbegu bora, zoesha miche siku chache, kisha panda jioni kwenye mashimo yenye unyevu. Weka miti mapema kabla haijaanguka.', 'Transplant at 3–4 true leaves into prepared, mulched beds; install stakes and drip lines from day one.', 'Panda miche yenye majani 3–4 kwenye matuta yaliyoandaliwa; weka miti na umwagiliaji tangu siku ya kwanza.', 'Vigorous transplants outrun early blight and wilt pressure.', 'Miche imara hukwepa shinikizo la mapema la magonjwa.', NULL, 'calendar.php', 'How do I raise strong %s transplants for my farm?'),
('tomato_blight_tuta', 'crop', 'tomato', 'vegetative,flowering,fruiting', 'daily_morning', 13, 'Scout for blight, tuta and borers', 'Peleleza blight, tuta na wadudu wa matunda', 'Check leaves for brown blight spots, mines or pinholes from tuta (leafminer), and fruit for borer holes. Prune suckers and stake well for airflow.', 'Angalia madoa ya blight, michirizi ya tuta na matundu ya wadudu kwenye matunda. Kata machipukizi na bandika vizuri kwa hewa.', 'Scout leaflets and fruit clusters; keep the protective programme tight in humid weather and destroy infested fruit off-field.', 'Peleleza majani na matunda; kaza dawa ya kinga kwenye unyevu na tupa matunda yaliyoathirika mbali.', 'Tuta and blight move fastest in warm humid weather and ruin fruit directly.', 'Tuta na blight huenea haraka kwenye joto na unyevu na kuharibu matunda moja kwa moja.', '{"spray":true,"boost":{"min_humidity":80}}', 'crop_health.php', 'Tuta mines are spreading on my %s. What is my control plan this week?'),
('tomato_water_ber', 'crop', 'tomato', 'flowering,fruiting,maturity', 'daily_morning', 30, 'Keep watering even to stop rot', 'Dumisha umwagiliaji sawa kuzuia uozo', 'Water the base evenly every day or two; swings from dry to soaked cause black blossom ends and cracked fruit. Mulch to hold moisture.', 'Mwagilia shina sawa kila siku au baada ya siku; kubadilika kwa maji husababisha ncha nyeusi na matunda kupasuka. Funika udongo.', 'Schedule irrigation for steady root-zone moisture through fruit sizing; fertigate calcium where blossom-end rot recurs.', 'Panga umwagiliaji ili unyevu ubaki sawa wakati wa kukua kwa matunda; ongeza kalsiamu uozo unapojirudia.', 'Erratic water is the top cause of blossom-end rot and cracking.', 'Maji yasiyokuwa sawa ndiyo sababu kuu ya uozo wa ncha na kupasuka.', NULL, 'weather.php', 'My %s fruits are cracking. How do I fix my watering?'),
('tomato_pick_phi', 'crop', 'tomato', 'fruiting,maturity,harvest', 'daily_midday', 26, 'Pick ripe fruit on PHI schedule', 'Chuma matunda yaliyoiva kwa kufuata PHI', 'Pick every 2–3 days at breaker-to-ripe stage and only after the label waiting days since the last spray. Handle gently into shade.', 'Chuma kila baada ya siku 2–3 matunda yanapoanza kuiva na baada ya siku za kungojea tangu dawa ya mwisho. Beba taratibu kwenye kivuli.', 'Pick on grade schedule, enforce PHI by block records and move fruit to shade and buyers the same day.', 'Chuma kwa madaraja, zingatia PHI kwa kumbukumbu na peleka matunda kivulini na kwa wanunuzi siku hiyo.', 'On-time picking with PHI kept protects buyers and your market name.', 'Kuchuma kwa wakati na PHI hulinda wanunuzi na jina lako sokoni.', NULL, 'add_produce.php', 'How do I plan %s picking and PHI records for market?'),
('cabbage_transplant', 'crop', 'cabbage', 'planned,not_planted,establishment', 'stage_triggered', 38, 'Set transplants into fertile beds', 'Panda miche kwenye matuta yenye rutuba', 'Transplant stocky seedlings late afternoon, water in well and mulch. Space wide enough to walk between rows for scouting.', 'Panda miche imara jioni, mwagilia vizuri na funika udongo. Weka nafasi ya kutosha kupita kwa upelelezi.', 'Set hardened transplants into limed, manured beds at target spacing; irrigate to settle without waterlogging.', 'Panda miche iliyozoeshwa kwenye matuta yenye samadi kwa nafasi sahihi; mwagilia bila kutuamisha maji.', 'Strong establishment decides final head size and uniformity.', 'Kushika vizuri huamua ukubwa na usawa wa vichwa.', NULL, 'calendar.php', 'How do I transplant %s for uniform heads?'),
('cabbage_caterpillar', 'crop', 'cabbage', 'vegetative,flowering,fruiting', 'daily_morning', 15, 'Scout heads for caterpillars', 'Peleleza vichwa kwa viwavi', 'Open wrapper leaves and check hearts for green caterpillars, diamondback larvae and aphid colonies. Crush egg batches by hand where few.', 'Fungua majani ya nje na angalia katikati kwa viwavi, viluwiluwi vya diamondback na vidukari. Pondaponda mayai kwa mkono yakiwa machache.', 'Scout growing points and head crevices; act at threshold with rotation-safe options and note black-rot V-lesions separately.', 'Peleleza vichwa na mapengo; tibu kiwango kinapofikiwa na badilisha dawa, ukitofautisha dalili za black rot.', 'Caterpillars hidden in heads destroy market value invisibly.', 'Viwavi vilivyojificha kwenye vichwa huharibu thamani bila kuonekana.', '{"spray":true}', 'crop_health.php', 'Caterpillars are inside my %s heads. What control works now?'),
('cabbage_head_water', 'crop', 'cabbage', 'flowering,fruiting,maturity', 'every_3_days', 34, 'Water heads evenly to stop splitting', 'Mwagilia vichwa sawa kuzuia kupasuka', 'Keep soil evenly moist as heads firm; sudden soaking after dry days splits heads. Twist or cut roots lightly if splitting starts.', 'Dumisha unyevu sawa vichwa vinaposhikana; maji mengi ghafla baada ya ukavu hupasua vichwa. Pindua au kata mizizi kidogo kupasuka kukianza.', 'Irrigate for steady head growth and pull splitting heads early for quick sale.', 'Mwagilia kwa ukuaji sawa na vuna mapema vichwa vinavyopasuka kwa mauzo ya haraka.', 'Split heads lose the premium market instantly.', 'Vichwa vilivyopasuka hupoteza soko la bei nzuri mara moja.', NULL, 'weather.php', 'My %s heads are splitting. How do I adjust water and harvest?'),
('onion_thrips', 'crop', 'onion', 'vegetative,flowering,fruiting', 'daily_morning', 18, 'Check leaves for thrips streaks', 'Angalia majani kwa mistari ya thripsi', 'Silvery-white streaks and curled leaf tips mean thrips. Tap leaves over white paper to see tiny dark insects; act before bulbs stall.', 'Mistari myeupe-kifedha na ncha zilizokunjwa ni thripsi. Gonga majani juu ya karatasi nyeupe kuona wadudu; tibu kabla vitunguu havijasimama.', 'Score thrips per plant across the block and spray into leaf axils in calm dry hours with spreader as labelled.', 'Kadiria thripsi kwa mmea shambani na nyunyiza kwenye makwapa ya majani wakati mtulivu na mkavu.', 'Thrips sap the leaves that feed the bulb; damage shows as small bulbs.', 'Thripsi hunyonya majani yanayolisha kitunguu; uharibifu unaonekana kwa vitunguu vidogo.', '{"spray":true}', 'crop_health.php', 'Thrips streaks are spreading on my %s. What is the best spray timing?'),
('onion_blight_mildew', 'crop', 'onion', 'vegetative,flowering,fruiting', 'every_3_days', 24, 'Watch for purple blotch and mildew', 'Angalia madoa ya zambarau na ukungu', 'Purple oval spots with yellow edges (purple blotch) or grey fuzzy patches (downy mildew) need fast action. Water at the base, never overhead late in the day.', 'Madoa ya zambarau yenye kingo za manjano au ukungu wa kijivu yanahitaji hatua ya haraka. Mwagilia shina, si majani jioni.', 'Keep the protective programme current in humid spells and irrigate early so foliage dries by nightfall.', 'Dumisha dawa ya kinga kwenye unyevu na mwagilia mapema majani yakauke kabla ya usiku.', 'Leaf diseases collapse the canopy that sizes the bulb.', 'Magonjwa ya majani huangusha majani yanayokuza kitunguu.', '{"boost":{"min_humidity":80}}', 'crop_health.php', 'Purple blotch is starting on my %s. What should I do this week?'),
('onion_cure', 'crop', 'onion', 'maturity,harvest', 'stage_triggered', 26, 'Cure bulbs before storage', 'Kausha vitunguu kabla ya kuhifadhi', 'When most tops fall, lift bulbs and dry them with tops on in airy shade for a week or more. Cure fully or necks rot in store.', 'Majani mengi yanapoanguka, ng’oa vitunguu na kausha na majani yake kivulini penye hewa kwa wiki au zaidi. Kausha vizuri au shingo zitaoza.', 'Windrow at 50–80% top-fall, cure to tight necks, then top, grade and store ventilated.', 'Kusanya majani yanapoanguka nusu, kausha hadi shingo zishikane, kisha kata, panga na hifadhi penye hewa.', 'Proper curing is the difference between months of storage and rot in weeks.', 'Kukausha vizuri ndiyo tofauti ya kuhifadhi miezi na kuoza kwa wiki.', NULL, 'add_produce.php', 'My %s tops are falling. Walk me through lifting and curing.'),
('nightshade_harvest', 'crop', 'nightshade', 'vegetative,flowering,fruiting,maturity,harvest', 'daily_morning', 28, 'Harvest tender shoots regularly', 'Vuna vichwa laini mara kwa mara', 'Pinch soft shoot tips in the cool morning and leave the main growing points. Regular harvest keeps shoots tender, not bitter.', 'Chuma ncha laini asubuhi penye baridi na acha vichwa vikuu. Kuchuma mara kwa mara huweka vichwa laini, si vichungu.', 'Harvest on a 7–10 day cycle per block and enforce PHI records strictly for market trust.', 'Vuna kwa mzunguko wa siku 7–10 kwa kila sehemu na zingatia PHI kwa kumbukumbu.', 'Frequent tip harvest keeps managu soft and delays flowering.', 'Kuchuma ncha mara kwa mara huweka managu laini na kuchelewesha maua.', NULL, 'add_produce.php', 'What harvest rhythm keeps my %s tender for market?'),
('nightshade_pests', 'crop', 'nightshade', 'vegetative,flowering,fruiting,maturity', 'daily_morning', 17, 'Scout shoots for aphids and blight', 'Peleleza vichwa kwa vidukari na blight', 'Check shoot tips for black aphid clusters and leaves for blight spots or flea-beetle shot-holes. Remove badly hit shoots promptly.', 'Angalia ncha kwa makundi ya vidukari na majani kwa madoa ya blight au matundu ya wadudu. Ondoa vichwa vilivyoathirika sana.', 'Scout tips and undersides; intervene at threshold with short-PHI options suited to leafy harvest.', 'Peleleza ncha na chini ya majani; tibu kwa dawa zenye PHI fupi zinazofaa mboga za majani.', 'Shoot pests make managu unsellable faster than any other damage.', 'Wadudu wa vichwa huharibu soko la managu kuliko uharibifu mwingine.', '{"spray":true}', 'crop_health.php', 'Aphids are clustering on my %s shoots. What is safe to use?'),
('saget_harvest', 'crop', 'spider_plant', 'vegetative,flowering,fruiting,maturity,harvest', 'daily_morning', 28, 'Cut young leaves on schedule', 'Kata majani machanga kwa ratiba', 'Cut young leaves and tips in the morning, leaving the crown to regrow. Harvest before flowering for the softest leaves.', 'Kata majani machanga na ncha asubuhi ukiacha shina kuchipua. Vuna kabla ya maua kwa majani laini zaidi.', 'Cut on rotation before bloom and top-dress lightly to sustain flushes through the season.', 'Kata kwa mzunguko kabla ya maua na weka mbolea kidogo kudumisha machipukizi.', 'Cutting before flowering keeps spider plant leafy instead of seedy.', 'Kukata kabla ya maua huweka saget na majani badala ya mbegu.', NULL, 'add_produce.php', 'How often should I cut my %s for continuous leaf harvest?'),
('saget_pests', 'crop', 'spider_plant', 'vegetative,flowering,fruiting,maturity', 'daily_morning', 17, 'Scout for aphids and caterpillars', 'Peleleza vidukari na viwavi', 'Look under leaves for aphids and on tips for caterpillars. Hand-pick few caterpillars and keep the bed weed-free to deny hiding places.', 'Tafuta vidukari chini ya majani na viwavi kwenye ncha. Okota viwavi kwa mkono wakiwa wachache na weka shamba bila magugu.', 'Monitor pest build-up with the harvest rhythm and use short-PHI controls only.', 'Fuatilia wadudu sambamba na mavuno na tumia dawa za PHI fupi tu.', 'Clean tender leaves earn the best price at the market.', 'Majani safi na laini hupata bei nzuri sokoni.', '{"spray":true}', 'crop_health.php', 'Pests are chewing my %s tips. What leaf-safe options exist?'),
('capsicum_nursery', 'crop', 'capsicum', 'planned,not_planted,establishment', 'stage_triggered', 38, 'Set sturdy transplants with stakes', 'Panda miche imara na miti', 'Transplant in the late afternoon into moist, mulched holes and stake each plant: loaded branches snap easily later.', 'Panda jioni kwenye mashimo yenye unyevu na matandazo na bandika kila mmea: matawi yenye matunda huvunjika kirahisi.', 'Set at first-flower stage at the latest, stake immediately and mulch to stop soil splash.', 'Panda kabla ya maua ya kwanza, bandika mara moja na funika udongo kuzuia matope.', 'Staked, mulched plants carry heavier fruit with less disease.', 'Mimea iliyobandikwa na kufunikwa hubeba matunda mengi na magonjwa kidogo.', NULL, 'calendar.php', 'How do I transplant and stake %s for heavy fruiting?'),
('capsicum_pests', 'crop', 'capsicum', 'vegetative,flowering,fruiting', 'daily_morning', 16, 'Scout flowers and fruit for pests', 'Peleleza maua na matunda kwa wadudu', 'Shake flowers over white paper for thrips, check fruit for borer holes and leaves for aphids or virus mottling. Remove virus-suspect plants.', 'Tikisa maua juu ya karatasi nyeupe kuona thripsi, angalia matundu kwenye matunda na madoa ya virusi. Ondoa mimea inayoshukiwa.', 'Monitor thrips, mites and fruit borers with sticky-trap trends; rogue virus plants with their roots.', 'Fuatilia thripsi na wadudu kwa mitego; ng’oa mimea ya virusi na mizizi yake.', 'Flower pests abort fruit set; virus spreads fast if left standing.', 'Wadudu wa maua huangusha matunda; virusi huenea haraka mimea ikiachwa.', '{"spray":true}', 'crop_health.php', 'Thrips and borers are on my %s. What is the most effective routine?'),
('capsicum_water_pick', 'crop', 'capsicum', 'fruiting,maturity,harvest', 'every_3_days', 30, 'Water steadily and pick firm fruit', 'Mwagilia sawa na chuma matunda magumu', 'Keep moisture steady so fruit walls stay thick; pick firm mature fruit with a short stalk and handle gently to avoid bruises.', 'Dumisha unyevu sawa ili matunda yawe manene; chuma yaliyokomaa na shina fupi na beba taratibu.', 'Irrigate evenly through harvest waves and pick to grade on a fixed weekly rhythm.', 'Mwagilia sawa wakati wa mavuno na chuma kwa madaraja kwa ratiba ya kila wiki.', 'Steady water plus careful picking keeps premium-grade share high.', 'Maji sawa na uchumaji makini huweka kiwango cha daraja la juu.', NULL, 'add_produce.php', 'How do I keep %s fruit firm and premium through harvest?'),
('fbeans_rust', 'crop', 'french_beans', 'vegetative,flowering,fruiting', 'daily_morning', 18, 'Scout for rust and anthracnose', 'Peleleza kutu na anthracnose', 'Check leaf undersides for orange rust pustules and pods for dark sunken spots (anthracnose). Keep off wet plants to stop spread.', 'Angalia chini ya majani kwa vipele vya kutu na makaka kwa madoa meusi (anthracnose). Epuka kupita kwenye mimea michovu.', 'Scout worst blocks first in the morning and hold the protective interval through wet spells with PHI discipline.', 'Anza na sehemu mbaya asubuhi na dumisha dawa ya kinga kwenye mvua kwa nidhamu ya PHI.', 'Export-grade pods tolerate zero rust or anthracnose spots.', 'Makaka ya daraja la kuuza nje hayavumilii madoa ya kutu wala anthracnose.', '{"spray":true,"boost":{"min_humidity":80}}', 'crop_health.php', 'Rust is starting on my %s. How do I protect pod grade?'),
('fbeans_pick', 'crop', 'french_beans', 'fruiting,maturity,harvest', 'daily_midday', 20, 'Pick tender pods daily', 'Chuma makaka malaini kila siku', 'Pick every 1–2 days when pods are straight, tender and pencil-thick; overgrown pods seed the plant to stop flowering.', 'Chuma kila baada ya siku 1–2 makaka yakiwa manyofu, malaini na manene kama penseli; makaka makubwa husimamisha maua.', 'Pick to buyer spec daily and cool pods fast; missed oversize pods crash the next flush.', 'Chuma kwa vipimo vya mnunuzi kila siku na pozea haraka; makaka yaliyopitwa huharibu mzunguko ujao.', 'Daily picking is what keeps beans flowering and grading.', 'Kuchuma kila siku ndiko kuweka maharagwe yakichanua na kupata madaraja.', NULL, 'add_produce.php', 'How do I schedule %s picking for top export grade?'),
('banana_mat_care', 'crop', 'banana', '*', 'weekly', 40, 'Desucker and clean the mat', 'Ondoa watoto wazidi na safisha shina', 'Keep 3 plants per mat: mother, one big follower and one small peeper. Cut the rest at ground level and remove dead leaves.', 'Baki na mimea 3 kwa shina: mama, mfuasi mkubwa mmoja na mdogo mmoja. Kata wengine usawa wa ardhi na ondoa majani makavu.', 'Hold the 3-plant mat cycle and sanitation prune monthly for light, airflow and bunch size.', 'Dumisha mzunguko wa mimea 3 na kata majani kila mwezi kwa mwanga, hewa na ukubwa wa mikungu.', 'Crowded mats give small bunches and hide disease.', 'Mashina yaliyosongana hutoa mikungu midogo na huficha magonjwa.', NULL, 'calendar.php', 'How do I manage suckers on my %s mats this month?'),
('banana_bxw_watch', 'crop', 'banana', '*', 'every_3_days', 18, 'Watch for wilt and weevil damage', 'Angalia mnyauko na wadudu wa shina', 'Yellowing young leaves, premature ripening or oozing stems signal BXW or Fusarium wilt. Report suspect mats and disinfect tools between mats.', 'Majani machanga manjano, kuiva mapema au ute kwenye shina ni dalili za BXW au Fusarium. Ripoti na safisha zana kati ya mashina.', 'Scout for BXW/Fusarium flags and weevil galleries; rogue with protocol and restrict sucker movement between farms.', 'Peleleza dalili za BXW/Fusarium na wadudu; ondoa kwa utaratibu na zuia kuhamisha watoto kati ya mashamba.', 'Wilt diseases kill whole mats and persist in soil and tools.', 'Magonjwa ya mnyauko huua mashina yote na hudumu kwenye udongo na zana.', NULL, 'crop_health.php', 'I suspect wilt on my %s. How do I confirm and stop it spreading?'),
('banana_water_prop', 'crop', 'banana', '*', 'every_3_days', 44, 'Mulch mats and prop bunches', 'Funika mashina na tegemeza mikungu', 'Keep thick mulch around mats and water young plants in dry spells. Prop leaning stems carrying heavy bunches with forked poles.', 'Weka matandazo mazito kwenye mashina na mwagilia mimea michanga kwenye ukavu. Tegemeza mashina yenye mikungu mizito.', 'Maintain mulch depth and prop all filling bunches before wind events; remove spent male buds where practised.', 'Dumisha matandazo na tegemeza mikungu yote kabla ya upepo; ondoa maua yaliyoisha inapofaa.', 'Mulch plus propping protects fingers and stops toppling losses.', 'Matandazo na kutegemeza hulinda ndizi na kuzuia kuanguka.', '{"boost":{"min_wind":20}}', 'weather.php', 'Wind is coming. How do I protect my %s bunches?'),
('coffee_berry_health', 'crop', 'coffee', '*', 'every_3_days', 22, 'Check berries and leaves for disease', 'Angalia matunda na majani kwa magonjwa', 'Look for black sunken spots on green berries (coffee berry disease), orange leaf dust (rust) and berry borer holes. Pick and destroy fallen sick berries.', 'Tafuta madoa meusi kwenye matunda mabichi (CBD), vumbi la machungwa (kutu) na matundu ya wadudu. Okota na tupa matunda wagonjwa.', 'Score CBD, rust and borer pressure by block and time the spray programme to flowering and berry expansion.', 'Kadiria CBD, kutu na wadudu kwa kila sehemu na panga dawa kulingana na maua na ukuaji wa matunda.', 'Berry disease and borers cut both yield and cup quality.', 'Magonjwa na wadudu hupunguza mavuno na ubora wa kahawa.', '{"spray":true}', 'crop_health.php', 'Berry disease pressure is rising on my %s. What is my spray plan?'),
('coffee_pick_prune', 'crop', 'coffee', '*', 'weekly', 38, 'Pick ripe red cherry selectively', 'Chuma kahawa nyekundu iliyoiva kwa kuchagua', 'Pick only fully red cherries every 1–2 weeks and deliver the same day. After harvest, prune dead wood and handle suckers.', 'Chuma matunda mekundu yaliyoiva kabisa kila baada ya wiki 1–2 na peleka siku hiyo. Baada ya mavuno kata matawi makavu.', 'Run selective picking rounds on schedule and prune to the bearing-wood cycle for next season.', 'Fanya mizunguko ya kuchuma kwa ratiba na pogoa kwa mzunguko wa matawi ya kuzaa msimu ujao.', 'Selective red-cherry picking is what earns premium grades.', 'Kuchuma matunda mekundu kwa kuchagua ndiko kupata madaraja ya juu.', NULL, 'add_produce.php', 'How do I run selective picking on my %s for top grade?'),
('tea_pluck', 'crop', 'tea', '*', 'every_3_days', 30, 'Pluck two leaves and a bud', 'Chuma majani mawili na chipukizi', 'Pluck only soft two-leaves-and-a-bud shoots on round, keeping the table level. Carry in airy baskets, never squeezed bags.', 'Chuma vichipukizi laini vya majani mawili kwa mzunguko ukidumisha usawa. Beba kwenye vikapu vyenye hewa, si mifuko.', 'Hold the 7–10 day plucking round and table height; fine plucking lifts made-tea price directly.', 'Dumisha mzunguko wa siku 7–10 na urefu wa meza; kuchuma vizuri hupandisha bei moja kwa moja.', 'Fine plucking standard decides the factory price.', 'Kiwango kizuri cha kuchuma huamua bei ya kiwanda.', NULL, 'calendar.php', 'How do I keep plucking standards high on my %s?'),
('tea_moisture_pest', 'crop', 'tea', '*', 'weekly', 46, 'Check moisture stress and mites', 'Angalia ukavu na wadudu (mites)', 'Drooping grey-green shoots signal drought stress; bronzed leaves signal mites. Mulch young tea and report spreading patches.', 'Vichipukizi vilivyolegea ni ukavu; majani yenye rangi ya shaba ni wadudu. Funika chai changa na ripoti sehemu zinazoenea.', 'Watch stress flags across sections and prune on cycle to renew the plucking table.', 'Fuatilia dalili za msongo kila sehemu na pogoa kwa mzunguko kufufua meza ya kuchumia.', 'Stress and mites stall the flush that plucking depends on.', 'Msongo na wadudu husimamisha machipukizi ya kuchumia.', NULL, 'crop_health.php', 'My %s flush is stalling. How do I diagnose moisture vs mites?'),
('avocado_young_care', 'crop', 'avocado', '*', 'every_3_days', 36, 'Water and mulch young trees', 'Mwagilia na funika miti michanga', 'Water young trees deeply twice a week in dry weather and keep thick mulch clear of the trunk. Check graft unions and stakes.', 'Mwagilia miti michanga kwa kina mara mbili kwa wiki kwenye ukavu na weka matandazo mbali na shina. Angalia sehemu ya kupandikiza.', 'Irrigate to root depth on schedule through dry spells and protect unions from strimmer and pest damage.', 'Mwagilia kwa kina kwa ratiba kwenye ukavu na linda sehemu za kupandikiza dhidi ya wadudu.', 'First-year water discipline decides orchard uniformity for decades.', 'Umwagiliaji wa mwaka wa kwanza huamua usawa wa shamba kwa miaka.', NULL, 'weather.php', 'How should I water my young %s trees in this dry spell?'),
('avocado_fruitfly', 'crop', 'avocado', '*', 'weekly', 26, 'Trap fruit fly and check fruit set', 'Tega nzi wa matunda na angalia matunda', 'Hang traps, collect and bury fallen fruit weekly, and watch for thrips scars or anthracnose spots on hanging fruit.', 'Tundika mitego, kusanya na zika matunda yaliyoanguka kila wiki, na angalia makovu ya thripsi au madoa.', 'Run orchard sanitation plus trap trends through fruit development; manage anthracnose and root-rot drainage risks.', 'Dumisha usafi wa shamba na mitego wakati wa matunda; dhibiti anthracnose na mifereji dhidi ya uozo wa mizizi.', 'Sanitation plus trapping is the backbone of export-grade fruit.', 'Usafi na mitego ndiyo msingi wa matunda ya daraja la kuuza nje.', NULL, 'crop_health.php', 'Fruit fly is rising in my %s orchard. What sanitation routine works?'),
('mango_fruitfly', 'crop', 'mango', '*', 'weekly', 26, 'Suppress fruit fly before ripening', 'Dhibiti nzi wa matunda kabla ya kuiva', 'Trap from fruit set, bury fallen fruit deep weekly and harvest mature-green for the market you serve. Watch powdery mildew on flush and flowers.', 'Tega tangu matunda yanapotungwa, zika yaliyoanguka kila wiki na vuna yaliyokomaa. Angalia ukungu kwenye machipukizi na maua.', 'Combine trapping, sanitation and timely harvest; manage mildew and anthracnose through flowering and set.', 'Changanya mitego, usafi na mavuno ya wakati; dhibiti ukungu na anthracnose wakati wa maua.', 'Fruit fly stings downgrade fruit long before harvest day.', 'Nzi wa matunda huharibu ubora muda mrefu kabla ya mavuno.', NULL, 'crop_health.php', 'How do I run fruit fly control across my %s season?'),
('mango_water_prune', 'crop', 'mango', '*', 'weekly', 44, 'Water young trees and open canopies', 'Mwagilia miti michanga na fungua matawi', 'Water deeply in dry spells and prune dead, crossing branches after harvest so light reaches inside the canopy.', 'Mwagilia kwa kina kwenye ukavu na kata matawi makavu na yaliyosongana baada ya mavuno ili mwanga uingie.', 'Stress-manage flowering induction per variety and prune for light penetration and spray reach.', 'Dhibiti msongo wa kuchochea maua kwa aina na pogoa kwa mwanga na kufikia kwa dawa.', 'Open canopies flower better and dry faster after rain.', 'Matawi wazi huchanua vizuri na kukauka haraka baada ya mvua.', NULL, 'calendar.php', 'When should I prune my %s trees for the next flowering?'),
('macadamia_nut_collect', 'crop', 'macadamia', '*', 'every_3_days', 28, 'Collect fallen nuts promptly', 'Kusanya makorosho yaliyoanguka mapema', 'Gather fallen nuts every few days in season and dehusk the same day; nuts left damp on the ground stain and sprout.', 'Kusanya makorosho yaliyoanguka kila baada ya siku chache na ondoa maganda siku hiyo; yanayoachwa kwenye unyevu huoza.', 'Collect on a tight round, dehusk daily and dry to target moisture before delivery.', 'Kusanya kwa mzunguko mfupi, ondoa maganda kila siku na kausha hadi unyevu sahihi kabla ya kupeleka.', 'Fast collection and dehusking protect kernel quality and price.', 'Kukusanya na kuondoa maganda haraka hulinda ubora na bei.', NULL, 'add_produce.php', 'How do I handle fallen %s nuts for best kernel quality?'),
('macadamia_pest_mulch', 'crop', 'macadamia', '*', 'weekly', 42, 'Scout for nut borers and mulch', 'Peleleza wadudu wa makorosho na funika udongo', 'Check for bored husks, lace-bug leaf damage and rat activity; keep mulch rings and clear weeds under canopies.', 'Angalia maganda yenye matundu, uharibifu wa majani na panya; dumisha matandazo na safisha magugu chini ya miti.', 'Monitor borer and bug pressure with sanitation and maintain ground cover for moisture and nut cleanliness.', 'Fuatilia wadudu kwa usafi na dumisha matandazo kwa unyevu na usafi wa makorosho.', 'Clean orchard floors mean cleaner nuts and fewer pests.', 'Shamba safi chini humaanisha makorosho safi na wadudu wachache.', NULL, 'crop_health.php', 'Nut borers are damaging my %s. What integrated plan works?'),
('dairy_milk_morning', 'livestock', 'dairy_cattle', '*', 'daily_morning', 12, 'Morning milking and udder check', 'Kukama asubuhi na kuangalia kiwele', 'Strip a little milk onto a dark surface first: clots, flakes or watery milk signal mastitis. Wash and dry teats, milk gently, then dip teats.', 'Kama maziwa kidogo juu ya sehemu nyeusi kwanza: mabonge au maziwa mepesi ni dalili za mastitisi. Osha na kausha chuchu, kama taratibu, kisha loweka.', 'Forestrip every cow, score udder heat and swelling, and log yield deviations per cow for early mastitis action.', 'Kagua kila ng’ombe, kadiria joto na uvimbe wa kiwele, na andika tofauti za maziwa kwa hatua ya mapema.', 'Catching mastitis at forestripping saves milk and treatment cost.', 'Kugundua mastitisi mapema huokoa maziwa na gharama ya matibabu.', NULL, 'calendar.php', 'Milk looks abnormal on one cow. How do I check for mastitis step by step?'),
('dairy_feed_water', 'livestock', 'dairy_cattle', '*', 'daily_morning', 18, 'Feed, water and mineral check', 'Angalia chakula, maji na madini', 'Scrub drinkers and refill with clean water, offer fodder plus dairy meal and minerals, and clear leftover feed before it moulds.', 'Safisha vyombo vya maji na jaza maji safi, toa malisho pamoja na chakula cha maziwa na madini, na ondoa mabaki kabla hayajaoza.', 'Balance forage, concentrate and minerals to yield level; verify ad-lib clean water and dry matter intake per group.', 'Sawazisha malisho na chakula kulingana na maziwa; hakikisha maji safi daima na ulaji kwa kila kundi.', 'Milk is mostly water; intake dips show up in the pail tomorrow.', 'Maziwa ni maji kwa kiasi kikubwa; upungufu wa ulaji unaonekana kesho.', '{"boost":{"min_tmax":32}}', 'weather.php', 'How should I adjust dairy feeding and water in this heat?'),
('dairy_ticks_evening', 'livestock', 'dairy_cattle', '*', 'daily_evening', 20, 'Evening tick and health scan', 'Peleleza kupe na afya jioni', 'Run hands over ears, under tail, udder and between legs for ticks. Note dull coats, lost appetite or swollen glands (ECF danger signs) and call the vet early.', 'Pitia mikono masikioni, chini ya mkia, kiwele na miguuni kutafuta kupe. Angalia manyoya yasiyo na mng’ao, kukosa hamu au tezi kuvimba na ita daktari mapema.', 'Score tick load at predilection sites, keep the spray/dip interval honest and log heats, treatments and withdrawal dates.', 'Kadiria kupe sehemu husika, dumisha vipindi vya dawa na andika joto, matibabu na siku za kungojea.', 'Ticks transmit ECF, which kills fast; daily checks plus strict intervals prevent disaster.', 'Kupe hueneza ECF inayoau haraka; ukaguzi wa kila siku huzuia maafa.', NULL, 'calendar.php', 'Ticks are heavy on my dairy herd. How do I tighten control safely?'),
('poultry_brooder_morning', 'livestock', 'poultry', '*', 'daily_morning', 12, 'Morning brooder and litter check', 'Angalia kulea na matandazo asubuhi', 'Chicks spread evenly means comfort; huddling means cold, panting at walls means heat. Stir or replace wet litter: damp bedding breeds coccidiosis.', 'Vifaranga vilivyotawanyika sawa ni faraja; kukusanyika ni baridi, kuhema ukutani ni joto. Geuza au badilisha matandazo machovu: husababisha koksidiosis.', 'Read chick distribution for temperature verdicts and hold litter dry and friable; log mortality with suspected cause.', 'Soma mtawanyiko wa vifaranga kwa uamuzi wa joto na dumisha matandazo makavu; andika vifo na sababu.', 'Litter and temperature mistakes kill chicks quicker than disease.', 'Makosa ya matandazo na joto huua vifaranga haraka kuliko magonjwa.', NULL, 'calendar.php', 'My chicks are huddling this morning. How do I fix brooder temperature?'),
('poultry_feed_midday', 'livestock', 'poultry', '*', 'daily_midday', 22, 'Midday feed and water round', 'Mzunguko wa chakula na maji mchana', 'Wash drinkers, refill clean water and top up the right feed for the age (chick, growers or layers). Watch that all birds reach feed and water.', 'Osha vyombo vya maji, jaza maji safi na ongeza chakula sahihi kwa umri. Hakikisha kuku wote wanafikia chakula na maji.', 'Verify intake against age targets, check nipple/cup flow rates and adjust feeder height to back level.', 'Thibitisha ulaji kulingana na umri, angalia mtiririko wa maji na rekebisha urefu wa vyombo.', 'Steady intake and clean water drive growth and lay rate.', 'Ulaji thabiti na maji safi huongeza ukuaji na utagaji.', '{"boost":{"min_tmax":32}}', 'weather.php', 'It is very hot today. How do I keep my flock eating and drinking?'),
('poultry_biosecurity', 'livestock', 'poultry', '*', 'daily_evening', 16, 'Evening biosecurity and sick-bird scan', 'Usalama wa kibiolojia na kuangalia wagonjwa jioni', 'Isolate any droopy, coughing or twisted-neck birds at once. Refresh the footbath, lock the house against visitors and dogs, and note vaccine due dates.', 'Tenga mara kuku waliolegea, wanaokohoa au wenye shingo zilizopotoka. Sasisha dawa ya miguu, funga banda na andika tarehe za chanjo.', 'Enforce all-in biosecurity, isolate suspects with records and keep Newcastle/Gumboro schedules current by batch.', 'Dumisha usalama kamili, tenga wanaoshukiwa na kumbukumbu na sasisha ratiba za chanjo kwa kila kundi.', 'Newcastle and Gumboro wipe out unprotected flocks in days.', 'Newcastle na Gumboro huangamiza makundi yasiyo na kinga kwa siku chache.', NULL, 'calendar.php', 'A few birds look sick tonight. How do I isolate and respond correctly?'),
('goats_herd_morning', 'livestock', 'goats_sheep', '*', 'daily_morning', 20, 'Morning herd appetite check', 'Angalia hamu ya kundi asubuhi', 'Watch the herd move out: lagging, dull-coated or scouring animals need attention. Check eyes for pale membranes (worms) and offer clean water and minerals.', 'Angalia kundi linapotoka: wanaoanguka nyuma, wenye manyoya mabaya au kuhara wanahitaji uangalizi. Angalia macho kama ni meupe (minyoo) na toa maji safi na madini.', 'Score body condition and FAMACHA trends, draft suspects for treatment and rotate browsing to break worm cycles.', 'Kadiria hali ya mwili na rangi ya macho, tenga wanaoshukiwa kwa matibabu na badilisha malisho kuvunja mzunguko wa minyoo.', 'Worms and missed heats hide in routine; morning eyes catch them.', 'Minyoo hujificha kwenye mazoea; macho ya asubuhi huyagundua.', NULL, 'calendar.php', 'Some goats look pale and thin. How do I check for worms properly?'),
('goats_hoof_parasite', 'livestock', 'goats_sheep', '*', 'every_3_days', 30, 'Hoof and parasite routine', 'Ratiba ya kwato na vimelea', 'In wet weather check feet for limping or smelly rot; trim overgrown hooves. Deworm and dip on schedule, never during heavy rain.', 'Kwenye mvua angalia miguu kwa kuchechemea au uozo; kata kwato ndefu. Toa dawa ya minyoo kwa ratiba, si kwenye mvua kubwa.', 'Footbath lame animals separately, trim to correct angle and keep strategic deworming aligned to rainfall.', 'Tibu wanao chechemea kando, kata kwato kwa pembe sahihi na sambamba na mvua kwa dawa za minyoo.', 'Wet-season footrot and worms are the two great small-stock thieves.', 'Uozo wa miguu na minyoo kwenye mvua ndiyo wezi wakubwa wa mifugo.', '{"boost":{"min_rain_prob":60}}', 'crop_health.php', 'Footrot is starting in my wet-season flock. What is the treatment routine?'),
('_generic_crop_walk', 'crop', '_generic_crop', '*', 'daily_morning', 55, 'Morning walk-through scouting', 'Mzunguko wa upelelezi asubuhi', 'Walk the whole plot looking for wilting, spots, holes or insects. Catching change early is the entire skill of scouting.', 'Tembea shamba lote ukitafuta kunyauka, madoa, matundu au wadudu. Kugundua mabadiliko mapema ndiyo ujuzi wote wa upelelezi.', 'Walk transects and log anything abnormal by block for follow-up.', 'Tembea kwa mistari na andika yasiyo ya kawaida kwa kila sehemu.', 'Daily eyes on the crop beat every spray calendar.', 'Macho ya kila siku hushinda ratiba yoyote ya dawa.', NULL, 'crop_health.php', 'What should I look for on my daily %s walk today?'),
('_generic_crop_weed_water', 'crop', '_generic_crop', 'vegetative,flowering,fruiting,establishment', 'every_3_days', 60, 'Weed and check soil moisture', 'Palilia na angalia unyevu wa udongo', 'Weed before grasses seed and squeeze soil at root depth: water if it will not mould. Mulch where you can to hold moisture.', 'Palilia kabla magugu hayajaiva na kanda udongo kwa kina cha mizizi: mwagilia kama haushikani. Funika udongo kuhifadhi unyevu.', 'Keep the critical weed-free window and schedule irrigation by feel and forecast.', 'Dumisha kipindi muhimu bila magugu na panga umwagiliaji kwa hisia na utabiri.', 'Weeds steal the water and nutrients you paid for.', 'Magugu huiba maji na virutubisho ulivyolipa.', NULL, 'weather.php', 'How do I schedule weeding and watering for my %s?'),
('_generic_crop_harvest', 'crop', '_generic_crop', 'maturity,harvest', 'stage_triggered', 35, 'Time harvest and post-harvest care', 'Panga mavuno na utunzaji baada ya mavuno', 'Harvest at the right dryness, handle gently, dry or cool quickly, and sort out damaged pieces before storage or sale.', 'Vuna ukavu ukifaa, beba taratibu, kausha au pozea haraka, na ondoa vilivyoharibika kabla ya kuhifadhi au kuuza.', 'Harvest at target moisture, cure or cool promptly and grade before listing.', 'Vuna unyevu ukifaa, kausha mara moja na panga madaraja kabla ya kuuza.', 'Post-harvest handling decides what the season actually earned.', 'Utunzaji baada ya mavuno huamua msimu umelipa nini.', NULL, 'add_produce.php', 'My %s is maturing. How do I plan harvest and handling?'),
('_generic_perennial_walk', 'crop', '_generic_perennial', '*', 'every_3_days', 58, 'Orchard walk and sanitation', 'Mzunguko wa shamba na usafi', 'Walk the block for pests, disease spots and broken branches. Collect fallen sick fruit and clear weeds under canopies.', 'Tembea shamba kwa wadudu, madoa na matawi yaliyovunjika. Kusanya matunda wagonjwa na safisha magugu chini ya miti.', 'Scout by block, log pressure trends and keep sanitation current.', 'Peleleza kwa sehemu, andika mwenendo na dumisha usafi.', 'Sanitation is the cheapest pest control in perennials.', 'Usafi ndiyo kinga rahisi dhidi ya wadudu kwenye mazao ya kudumu.', NULL, 'crop_health.php', 'What should my orchard sanitation round cover for %s?'),
('_generic_livestock_feed', 'livestock', '_generic_livestock', '*', 'daily_morning', 50, 'Feed, water and shelter round', 'Mzunguko wa chakula, maji na malazi', 'Give clean water and the day’s feed, check shelter is dry and airy, and watch that every animal eats with appetite.', 'Toa maji safi na chakula cha siku, hakikisha malazi ni makavu na yenye hewa, na angalia kila mnyama anakula kwa hamu.', 'Verify intake, water flow and housing conditions against the routine checklist.', 'Thibitisha ulaji, maji na hali ya malazi kulingana na orodha.', 'Appetite and water intake are the earliest health signals.', 'Hamu na unywaji wa maji ndiyo ishara za kwanza za afya.', NULL, 'calendar.php', 'What is the ideal daily routine for my %s enterprise?'),
('_generic_livestock_health', 'livestock', '_generic_livestock', '*', 'daily_evening', 52, 'Evening health scan', 'Uchunguzi wa afya jioni', 'Look over every animal: bright eyes, smooth movement, no coughing, diarrhoea or wounds. Isolate anything sick the same evening.', 'Angalia kila mnyama: macho mepesi, kutembea vizuri, bila kikohozi, kuhara au vidonda. Tenga mgonjwa jioni hiyo.', 'Scan the herd against baseline behaviour and isolate plus record any deviation.', 'Kagua kundi kulingana na kawaida na tenga na andika tofauti yoyote.', 'Same-day isolation stops one sick animal becoming an outbreak.', 'Kutenga siku hiyo huzuia mgonjwa mmoja kuwa mlipuko.', NULL, 'calendar.php', 'How do I run a fast evening health scan on my %s?')
ON DUPLICATE KEY UPDATE enterprise_type=VALUES(enterprise_type), enterprise_key=VALUES(enterprise_key), stage_code=VALUES(stage_code), cadence=VALUES(cadence), priority_score=VALUES(priority_score), title_en=VALUES(title_en), title_sw=VALUES(title_sw), action_beginner_en=VALUES(action_beginner_en), action_beginner_sw=VALUES(action_beginner_sw), action_experienced_en=VALUES(action_experienced_en), action_experienced_sw=VALUES(action_experienced_sw), why_matters_en=VALUES(why_matters_en), why_matters_sw=VALUES(why_matters_sw), weather_conditions_json=VALUES(weather_conditions_json), target_route=VALUES(target_route), ai_prompt_template=VALUES(ai_prompt_template);

-- ============================ VERIFICATION (reads only) ============================
SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('farmer_intelligence_profiles','enterprise_stage_states','agronomy_checklist_rules','daily_farm_todos','intelligence_nudges','intelligence_feedback_events','farmer_daily_tasks','farm_weather_cache','farm_calendar_events','farm_event_reminders','farm_activity_recommendations') ORDER BY 1; -- expect 11 rows
SELECT COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'farmer_intelligence_profiles' AND COLUMN_NAME IN ('primary_farm_id','setup_current_step','setup_completed_at','last_synced_at') ORDER BY 1; -- expect 4 rows
SELECT COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enterprise_stage_states' AND COLUMN_NAME IN ('user_id','enterprise_category','anchor_type','next_recommended_action') ORDER BY 1; -- expect 4 rows
SELECT COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_subscriptions' AND COLUMN_NAME IN ('has_used_trial','trial_started_at','trial_ends_at') ORDER BY 1; -- expect 3 rows (0 if no billing table yet)
SELECT COUNT(*) AS rules, COUNT(DISTINCT enterprise_key) AS enterprises FROM agronomy_checklist_rules; -- expect 73 / 28
SELECT COUNT(*) AS stage_rows_missing_owner FROM enterprise_stage_states WHERE user_id IS NULL; -- expect 0
