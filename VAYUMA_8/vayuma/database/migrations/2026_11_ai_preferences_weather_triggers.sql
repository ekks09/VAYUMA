-- =============================================================================
-- VAYUMA — Farmer-preference AI, free farm weather cache, backend AI triggers
-- and acknowledged AI suggestions.            (2026-11, MySQL 8 / TiDB safe)
--
-- Idempotent: safe to run more than once. Column / ENUM changes are guarded
-- through information_schema + PREPARE, so nothing fails when already applied.
-- No foreign keys on purpose: users/farms use INT ids on some deployments and
-- BIGINT here; ownership is enforced in application code on every query.
--
-- Rollback (manual):
--   DROP TABLE IF EXISTS ai_suggestions_log, ai_notification_triggers,
--                        kenya_region_weather_cache, farmer_ai_preferences;
--   ALTER TABLE farm_locations DROP COLUMN region_code;
--   ALTER TABLE farm_notifications DROP COLUMN action_url;
-- =============================================================================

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

-- Append 'ai_alert' to the type ENUM (appending members is an online,
-- lossless change on MySQL 8 and TiDB). Skipped when already present or when
-- the column is not an ENUM.
SET @d := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications' AND COLUMN_NAME='type'
    AND DATA_TYPE='enum' AND COLUMN_TYPE NOT LIKE '%''ai_alert''%');
SET @s := IF(@c>0 AND @d>0, 'ALTER TABLE farm_notifications MODIFY COLUMN type ENUM(''activity_due_soon'',''activity_due_today'',''activity_overdue'',''weather_warning'',''recommendation_new'',''schedule_change'',''trial_ending'',''trial_ended'',''ai_insight'',''marketplace_opportunity'',''operational_reminder'',''marketplace_bulletin'',''setup_complete'',''daily_checklist'',''agenda_reminder'',''ai_alert'') NOT NULL', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- Verify (optional):
--   SHOW CREATE TABLE farmer_ai_preferences;
--   SELECT COLUMN_TYPE FROM information_schema.COLUMNS
--    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications' AND COLUMN_NAME='type';
