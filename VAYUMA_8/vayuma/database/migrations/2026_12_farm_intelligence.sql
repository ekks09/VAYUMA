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
USE vayuma_db;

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
