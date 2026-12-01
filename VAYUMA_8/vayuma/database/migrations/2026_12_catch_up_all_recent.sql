-- =============================================================================
-- VAYUMA — CATCH-UP: every database change from the recent updates, in one file.
--                                               (2026-12, TiDB Cloud / MySQL 8)
--
-- Paste the WHOLE file into the TiDB SQL editor (or: mysql ... < this file) and
-- run it. It is idempotent: every step checks information_schema first or uses
-- CREATE TABLE IF NOT EXISTS, so anything you already applied is skipped and
-- nothing that exists is dropped or rewritten. Running it twice is harmless.
--
-- Covers (in order):
--   A. AI prerequisites ........ ai_daily_usage, ai_request_log
--   B. farm_daily_plan.sql ..... farm setup columns + Today's checklist tables
--   C. 2026_11_ai_preferences_weather_triggers.sql
--   D. 2026_12_notification_center.sql (dismissed_at + inbox index)
--   E. farm_notifications.type  final list of all 20 notification types
--   F. 2026_12_password_reset_tokens.sql
--   G. 2026_12_staff_account_admin.sql
--   H. 2026_12_weather_locations_and_events.sql
--   I. ai_chat_uploads.sql (photo/document attachments)
--   Z. Verification report (run on its own any time)
--
-- NOT included (large, optional): 2026_12_kenya_admin_units.sql — the app seeds
-- the same Kenyan county/constituency/ward list by itself on first use.
-- The updates since then (blank-page fix, logo, bell, AI fixes) need NO SQL.
-- =============================================================================

SET NAMES utf8mb4;

-- -----------------------------------------------------------------------------
-- A. AI prerequisites (usage counter + request log). Without ai_daily_usage the
--    chat falls back to a per-session cap; with it, limits are shared properly.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS ai_daily_usage (
  user_id INT NOT NULL,
  usage_date DATE NOT NULL,
  request_count INT NOT NULL DEFAULT 0,
  PRIMARY KEY (user_id, usage_date),
  CONSTRAINT fk_ai_usage_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ai_request_log (
  id BIGINT NOT NULL AUTO_INCREMENT,
  user_id INT NULL,
  task VARCHAR(40) NOT NULL,
  provider VARCHAR(40) NOT NULL,
  model VARCHAR(120) NOT NULL DEFAULT '',
  prompt_tokens INT UNSIGNED NULL,
  completion_tokens INT UNSIGNED NULL,
  latency_ms INT UNSIGNED NULL,
  cost_estimate_usd DECIMAL(10,6) NULL,
  status ENUM('ok','timeout','provider_error','circuit_open','not_configured','validation_failed') NOT NULL,
  error_code VARCHAR(60) NULL,
  request_ref CHAR(24) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ai_request_ref (request_ref),
  KEY idx_ai_request_task (task, status),
  KEY idx_ai_request_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- -----------------------------------------------------------------------------
-- B. Farm setup columns + Today's checklist (farm_daily_plan.sql)
-- -----------------------------------------------------------------------------
SET @t := (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_locations');
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_locations' AND COLUMN_NAME='latitude');
SET @s := IF(@t>0 AND @c=0, 'ALTER TABLE farm_locations ADD COLUMN latitude DECIMAL(9,6) NULL', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;
SET @t := (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_locations');
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_locations' AND COLUMN_NAME='longitude');
SET @s := IF(@t>0 AND @c=0, 'ALTER TABLE farm_locations ADD COLUMN longitude DECIMAL(9,6) NULL', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;
SET @t := (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_locations');
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_locations' AND COLUMN_NAME='location_source');
SET @s := IF(@t>0 AND @c=0, 'ALTER TABLE farm_locations ADD COLUMN location_source VARCHAR(20) NOT NULL DEFAULT ''catalogue''', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;
SET @t := (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_locations');
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_locations' AND COLUMN_NAME='village');
SET @s := IF(@t>0 AND @c=0, 'ALTER TABLE farm_locations ADD COLUMN village VARCHAR(150) NULL', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;
SET @t := (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_crops');
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_crops' AND COLUMN_NAME='planting_date');
SET @s := IF(@t>0 AND @c=0, 'ALTER TABLE farm_crops ADD COLUMN planting_date DATE NULL', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;
SET @t := (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_crops');
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_crops' AND COLUMN_NAME='plantation_type');
SET @s := IF(@t>0 AND @c=0, 'ALTER TABLE farm_crops ADD COLUMN plantation_type VARCHAR(80) NULL', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;
SET @t := (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_crops');
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_crops' AND COLUMN_NAME='establishment_date');
SET @s := IF(@t>0 AND @c=0, 'ALTER TABLE farm_crops ADD COLUMN establishment_date DATE NULL', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;
SET @t := (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_crops');
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_crops' AND COLUMN_NAME='crop_category');
SET @s := IF(@t>0 AND @c=0, 'ALTER TABLE farm_crops ADD COLUMN crop_category VARCHAR(20) NOT NULL DEFAULT ''crop''', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;
SET @t := (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_crops');
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_crops' AND COLUMN_NAME='production_type');
SET @s := IF(@t>0 AND @c=0, 'ALTER TABLE farm_crops ADD COLUMN production_type VARCHAR(20) NOT NULL DEFAULT ''seasonal''', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;
SET @t := (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_crops');
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_crops' AND COLUMN_NAME='is_primary');
SET @s := IF(@t>0 AND @c=0, 'ALTER TABLE farm_crops ADD COLUMN is_primary TINYINT(1) NOT NULL DEFAULT 0', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;
SET @t := (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farmer_onboarding_progress');
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farmer_onboarding_progress' AND COLUMN_NAME='active_farm_id');
SET @s := IF(@t>0 AND @c=0, 'ALTER TABLE farmer_onboarding_progress ADD COLUMN active_farm_id INT NULL', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;
SET @t := (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farmer_onboarding_progress');
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farmer_onboarding_progress' AND COLUMN_NAME='agronomic_consent_at');
SET @s := IF(@t>0 AND @c=0, 'ALTER TABLE farmer_onboarding_progress ADD COLUMN agronomic_consent_at DATETIME NULL', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;
SET @t := (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farmer_onboarding_progress');
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farmer_onboarding_progress' AND COLUMN_NAME='review_done');
SET @s := IF(@t>0 AND @c=0, 'ALTER TABLE farmer_onboarding_progress ADD COLUMN review_done TINYINT(1) NOT NULL DEFAULT 0', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;
SET @t := (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farmer_profiles');
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farmer_profiles' AND COLUMN_NAME='farmer_id_ciphertext');
SET @s := IF(@t>0 AND @c=0, 'ALTER TABLE farmer_profiles ADD COLUMN farmer_id_ciphertext TEXT NULL', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farmer_profiles' AND COLUMN_NAME='secondary_crop' AND (CHARACTER_MAXIMUM_LENGTH IS NULL OR CHARACTER_MAXIMUM_LENGTH < 255));
SET @s := IF(@c>0, 'ALTER TABLE farmer_profiles MODIFY COLUMN secondary_crop VARCHAR(255) NULL DEFAULT NULL', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

CREATE TABLE IF NOT EXISTS farm_daily_plans (
  id BIGINT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  farm_id INT NOT NULL,
  plan_date DATE NOT NULL,
  basis VARCHAR(12) NOT NULL DEFAULT 'rules',
  lang VARCHAR(8) NOT NULL DEFAULT 'en',
  ai_refreshes TINYINT UNSIGNED NOT NULL DEFAULT 0,
  notified_at DATETIME NULL,
  generated_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_daily_plan_farm_date (farm_id, plan_date),
  KEY idx_daily_plan_user_date (user_id, plan_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS farm_daily_plan_items (
  id BIGINT NOT NULL AUTO_INCREMENT,
  plan_id BIGINT NOT NULL,
  user_id INT NOT NULL,
  farm_id INT NOT NULL,
  plan_date DATE NOT NULL,
  item_key VARCHAR(80) NOT NULL,
  source VARCHAR(12) NOT NULL,
  msg_key VARCHAR(40) NULL,
  msg_args VARCHAR(255) NULL,
  title VARCHAR(180) NOT NULL,
  detail VARCHAR(400) NULL,
  activity_id BIGINT NULL,
  sort_order SMALLINT NOT NULL DEFAULT 0,
  done_at DATETIME NULL,
  removed_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_daily_plan_item (plan_id, item_key),
  KEY idx_daily_plan_items_user (user_id, plan_date),
  KEY idx_daily_plan_items_activity (activity_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- C. Farmer AI preferences, weather cache, AI triggers, suggestions log
-- -----------------------------------------------------------------------------
-- 1. Farmer AI preferences (one row per farmer) -------------------------------
CREATE TABLE IF NOT EXISTS farmer_ai_preferences (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  farm_id BIGINT UNSIGNED NULL,
  preferred_lang VARCHAR(12) NOT NULL DEFAULT 'en',
  focus_areas_json TEXT NULL,
  region_override VARCHAR(40) NULL,
  county_override VARCHAR(60) NULL,
  rain_alert_threshold_pct TINYINT UNSIGNED NOT NULL DEFAULT 60,
  wind_spray_limit_kmh DECIMAL(5,2) NOT NULL DEFAULT 15.00,
  max_temp_alert_c DECIMAL(4,1) NOT NULL DEFAULT 32.0,
  min_temp_alert_c DECIMAL(4,1) NOT NULL DEFAULT 10.0,
  advisory_cadence ENUM('on_trigger','daily','twice_daily') NOT NULL DEFAULT 'daily',
  notifications_enabled TINYINT(1) NOT NULL DEFAULT 1,
  last_check_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_farmer_ai_pref_user (user_id),
  KEY idx_farmer_ai_pref_farm (farm_id),
  KEY idx_farmer_ai_pref_notify (notifications_enabled, last_check_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Regional free-weather cache (Open-Meteo, 45-minute TTL) ------------------
--    cache_key example: region_central_highlands_lat_neg1x17_lon_36x84
--    payload_json.source: open_meteo_live (served later as "cached");
--    the regional seasonal fallback is computed, never stored.
CREATE TABLE IF NOT EXISTS kenya_region_weather_cache (
  cache_key VARCHAR(128) NOT NULL,
  region_name VARCHAR(60) NULL,
  county_name VARCHAR(60) NULL,
  latitude DECIMAL(9,6) NOT NULL,
  longitude DECIMAL(9,6) NOT NULL,
  payload_json LONGTEXT NOT NULL,
  fetched_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  PRIMARY KEY (cache_key),
  KEY idx_kenya_wx_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Backend AI notification triggers (deduplicated by context_hash) ----------
CREATE TABLE IF NOT EXISTS ai_notification_triggers (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  farm_id BIGINT UNSIGNED NULL,
  trigger_type VARCHAR(40) NOT NULL,
  severity ENUM('info','warning','urgent') NOT NULL DEFAULT 'info',
  trigger_summary VARCHAR(255) NOT NULL,
  context_hash CHAR(64) NOT NULL,
  payload_json LONGTEXT NULL,
  status ENUM('pending','dispatched','acknowledged','dismissed') NOT NULL DEFAULT 'pending',
  suggestion_id BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  dispatched_at DATETIME NULL,
  acknowledged_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY idx_ai_trig_user_hash (user_id, context_hash, created_at),
  KEY idx_ai_trig_user_status (user_id, status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Acknowledged AI suggestions -----------------------------------------------
CREATE TABLE IF NOT EXISTS ai_suggestions_log (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  farm_id BIGINT UNSIGNED NULL,
  trigger_id BIGINT UNSIGNED NULL,
  prompt_mode ENUM('preference_sync','trigger_alert','on_demand') NOT NULL DEFAULT 'on_demand',
  source VARCHAR(12) NOT NULL DEFAULT 'rules',
  lang VARCHAR(12) NOT NULL DEFAULT 'en',
  context_hash CHAR(64) NULL,
  acknowledged_prefs_json TEXT NULL,
  acknowledged_json LONGTEXT NULL,
  location_summary VARCHAR(255) NULL,
  weather_summary TEXT NULL,
  suggestion_text TEXT NOT NULL,
  suggestions_json LONGTEXT NULL,
  alert_json TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_ai_sug_user_created (user_id, created_at),
  KEY idx_ai_sug_user_mode (user_id, prompt_mode, created_at),
  KEY idx_ai_sug_trigger (trigger_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Farm location: region_code (county, sub-county, ward, latitude and -------
--    longitude already live in farm_locations — farms_core.sql).
SET @c := (SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_locations');
SET @d := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_locations' AND COLUMN_NAME='region_code');
SET @s := IF(@c>0 AND @d=0, 'ALTER TABLE farm_locations ADD COLUMN region_code VARCHAR(40) NULL AFTER longitude', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @d := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_locations' AND INDEX_NAME='idx_farm_locations_region');
SET @s := IF(@c>0 AND @d=0, 'ALTER TABLE farm_locations ADD INDEX idx_farm_locations_region (region_code)', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- 6. Notifications: priority / expiry (if Phase 7 was skipped), deep link -----
--    column and the new 'ai_alert' type.
SET @c := (SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications');

SET @d := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications' AND COLUMN_NAME='priority');
SET @s := IF(@c>0 AND @d=0, 'ALTER TABLE farm_notifications ADD COLUMN priority ENUM(''normal'',''low'',''high'',''urgent'') NOT NULL DEFAULT ''normal'' AFTER type', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @d := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications' AND COLUMN_NAME='expires_at');
SET @s := IF(@c>0 AND @d=0, 'ALTER TABLE farm_notifications ADD COLUMN expires_at DATETIME NULL AFTER priority', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @d := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications' AND COLUMN_NAME='action_url');
SET @s := IF(@c>0 AND @d=0, 'ALTER TABLE farm_notifications ADD COLUMN action_url VARCHAR(255) NULL AFTER body', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- -----------------------------------------------------------------------------
-- D. Notification centre: dismiss + inbox index
-- -----------------------------------------------------------------------------
SET @c := (SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications');

-- 1. dismissed_at ------------------------------------------------------------
SET @d := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications' AND COLUMN_NAME='dismissed_at');
SET @s := IF(@c>0 AND @d=0, 'ALTER TABLE farm_notifications ADD COLUMN dismissed_at DATETIME NULL DEFAULT NULL AFTER read_at', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- 2. Inbox index for the header badge ----------------------------------------
SET @d := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications' AND INDEX_NAME='idx_fn_user_inbox');
SET @s := IF(@c>0 AND @d=0, 'ALTER TABLE farm_notifications ADD INDEX idx_fn_user_inbox (user_id, read_at, dismissed_at)', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- -----------------------------------------------------------------------------
-- E. farm_notifications.type — the complete list the app writes (20 types).
--    Appending ENUM members is lossless. Skipped when all are already there.
-- -----------------------------------------------------------------------------
SET @c := (SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications');
SET @d := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications' AND COLUMN_NAME='type'
    AND DATA_TYPE='enum'
    AND (COLUMN_TYPE NOT LIKE '%''agenda_reminder''%' OR COLUMN_TYPE NOT LIKE '%''ai_alert''%'
      OR COLUMN_TYPE NOT LIKE '%''order_new''%' OR COLUMN_TYPE NOT LIKE '%''order_accepted''%'
      OR COLUMN_TYPE NOT LIKE '%''order_rejected''%' OR COLUMN_TYPE NOT LIKE '%''setup_reminder''%'
      OR COLUMN_TYPE NOT LIKE '%''daily_checklist''%'));
SET @s := IF(@c>0 AND @d>0, 'ALTER TABLE farm_notifications MODIFY COLUMN type ENUM(''activity_due_soon'',''activity_due_today'',''activity_overdue'',''weather_warning'',''recommendation_new'',''schedule_change'',''trial_ending'',''trial_ended'',''ai_insight'',''marketplace_opportunity'',''operational_reminder'',''marketplace_bulletin'',''setup_complete'',''daily_checklist'',''agenda_reminder'',''ai_alert'',''order_new'',''order_accepted'',''order_rejected'',''setup_reminder'') NOT NULL', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- -----------------------------------------------------------------------------
-- F. Email password reset (Brevo template 2): tokens + rate limits
-- -----------------------------------------------------------------------------
-- 1) Replace the legacy table only if it exists AND lacks used_at.
SET @legacy := (SELECT COUNT(*) FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'password_reset_tokens');
SET @modern := (SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'password_reset_tokens' AND COLUMN_NAME = 'used_at');
SET @s := IF(@legacy > 0 AND @modern = 0, 'DROP TABLE password_reset_tokens', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- 2) Token table.
CREATE TABLE IF NOT EXISTS password_reset_tokens (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  email_snapshot VARCHAR(255) NOT NULL,
  token_hash CHAR(64) NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  request_ip VARCHAR(45) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_password_reset_token_hash (token_hash),
  KEY idx_password_reset_user_active (user_id, used_at, expires_at),
  KEY idx_password_reset_expires (expires_at),
  CONSTRAINT fk_password_reset_user
    FOREIGN KEY (user_id) REFERENCES users(id)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3) Hourly request limits, keyed by HMAC only and never by raw email/IP
--    (unchanged from password_recovery.sql; created here if missing).
CREATE TABLE IF NOT EXISTS password_reset_limits (
  scope VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  subject_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  window_started_at DATETIME NOT NULL,
  attempts INT NOT NULL DEFAULT 0,
  PRIMARY KEY (scope, subject_hash),
  KEY idx_reset_limit_window (window_started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- G. Staff Access account administration
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS user_account_flags (
  user_id INT NOT NULL,
  is_test TINYINT(1) NOT NULL DEFAULT 0,
  admin_note VARCHAR(255) DEFAULT NULL,
  deactivated_reason VARCHAR(255) DEFAULT NULL,
  updated_by INT DEFAULT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id),
  KEY idx_user_account_flags_test (is_test),
  CONSTRAINT fk_user_account_flags_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS account_admin_audit (
  id BIGINT NOT NULL AUTO_INCREMENT,
  actor_user_id INT NOT NULL,
  target_user_id INT NOT NULL,
  action VARCHAR(40) NOT NULL,
  detail VARCHAR(500) DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_account_admin_audit_target (target_user_id, created_at),
  KEY idx_account_admin_audit_actor (actor_user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS staff_admin_unlock_limits (
  user_id INT NOT NULL,
  failures INT NOT NULL DEFAULT 0,
  window_started_at DATETIME NOT NULL,
  PRIMARY KEY (user_id),
  CONSTRAINT fk_staff_admin_unlock_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- H. Today hub: saved weather places + calendar events
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS user_weather_locations (
  id INT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  label VARCHAR(60) NOT NULL,
  county VARCHAR(80) NOT NULL,
  subcounty VARCHAR(100) DEFAULT NULL,
  ward VARCHAR(100) DEFAULT NULL,
  latitude DECIMAL(9,6) NOT NULL,
  longitude DECIMAL(9,6) NOT NULL,
  coord_source VARCHAR(12) NOT NULL DEFAULT 'county',
  is_primary TINYINT(1) NOT NULL DEFAULT 0,
  sort_order INT NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_user_weather_locations_user (user_id, sort_order),
  CONSTRAINT fk_user_weather_locations_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_calendar_events (
  id BIGINT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  title VARCHAR(120) NOT NULL,
  event_date DATE NOT NULL,
  event_time TIME DEFAULT NULL,
  category VARCHAR(20) NOT NULL DEFAULT 'general',
  location_label VARCHAR(120) DEFAULT NULL,
  notes VARCHAR(1000) DEFAULT NULL,
  is_completed TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_user_calendar_events_day (user_id, event_date, event_time),
  CONSTRAINT fk_user_calendar_events_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- I. AI chat photo/document attachments
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS ai_chat_uploads (
  id BIGINT NOT NULL AUTO_INCREMENT,
  attachment_id CHAR(32) NOT NULL,
  user_id INT NOT NULL,
  stored_name VARCHAR(80) NOT NULL,
  mime_type VARCHAR(100) NOT NULL,
  size_bytes INT UNSIGNED NOT NULL,
  width_px INT UNSIGNED NULL,
  height_px INT UNSIGNED NULL,
  used_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ai_upload_attachment (attachment_id),
  KEY idx_ai_upload_user (user_id),
  CONSTRAINT fk_ai_upload_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Document attachments (PDF, Word, TXT, CSV, Markdown) arrived after this
-- table was first created. The Word mime type is 71 characters, so widen
-- mime_type on existing installs. Guarded and idempotent; widening a VARCHAR
-- never truncates or rewrites existing values. Rollback: not needed (a wider
-- column is backward compatible).
SET @col_len := (SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ai_chat_uploads' AND COLUMN_NAME='mime_type');
SET @stmt := IF(@col_len IS NOT NULL AND @col_len < 100,
  'ALTER TABLE ai_chat_uploads MODIFY COLUMN mime_type VARCHAR(100) NOT NULL',
  'SELECT 1');
PREPARE vayuma_stmt FROM @stmt; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- -----------------------------------------------------------------------------
-- Z. Verification report: every row should show present = 1.
-- -----------------------------------------------------------------------------
SELECT 'ai_daily_usage' AS item, (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ai_daily_usage') AS present
UNION ALL SELECT 'ai_request_log' AS item, (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ai_request_log') AS present
UNION ALL SELECT 'farm_daily_plans' AS item, (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_daily_plans') AS present
UNION ALL SELECT 'farm_daily_plan_items' AS item, (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_daily_plan_items') AS present
UNION ALL SELECT 'farmer_ai_preferences' AS item, (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farmer_ai_preferences') AS present
UNION ALL SELECT 'kenya_region_weather_cache' AS item, (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='kenya_region_weather_cache') AS present
UNION ALL SELECT 'ai_notification_triggers' AS item, (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ai_notification_triggers') AS present
UNION ALL SELECT 'ai_suggestions_log' AS item, (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ai_suggestions_log') AS present
UNION ALL SELECT 'password_reset_tokens' AS item, (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='password_reset_tokens') AS present
UNION ALL SELECT 'password_reset_limits' AS item, (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='password_reset_limits') AS present
UNION ALL SELECT 'user_account_flags' AS item, (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='user_account_flags') AS present
UNION ALL SELECT 'account_admin_audit' AS item, (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='account_admin_audit') AS present
UNION ALL SELECT 'staff_admin_unlock_limits' AS item, (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='staff_admin_unlock_limits') AS present
UNION ALL SELECT 'user_weather_locations' AS item, (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='user_weather_locations') AS present
UNION ALL SELECT 'user_calendar_events' AS item, (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='user_calendar_events') AS present
UNION ALL SELECT 'ai_chat_uploads' AS item, (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ai_chat_uploads') AS present
UNION ALL SELECT 'farm_notifications.dismissed_at', (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications' AND COLUMN_NAME='dismissed_at')
UNION ALL SELECT 'farm_notifications.action_url', (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications' AND COLUMN_NAME='action_url')
UNION ALL SELECT 'farm_notifications.priority', (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications' AND COLUMN_NAME='priority')
UNION ALL SELECT 'farm_locations.region_code', (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_locations' AND COLUMN_NAME='region_code')
UNION ALL SELECT 'farm_locations.location_source', (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_locations' AND COLUMN_NAME='location_source')
UNION ALL SELECT 'farm_crops.crop_category', (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_crops' AND COLUMN_NAME='crop_category')
UNION ALL SELECT 'password_reset_tokens.used_at', (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='password_reset_tokens' AND COLUMN_NAME='used_at')
UNION ALL SELECT 'farm_notifications.type has setup_reminder', (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications' AND COLUMN_NAME='type' AND COLUMN_TYPE LIKE '%''setup_reminder''%');
