-- =============================================================================
-- VAYUMA · Weather Intelligence, Smart Calendar & Trial Reconciliation
-- Migration: 2026_12_weather_calendar_subscription_suite.sql
-- Target:    TiDB Cloud & MySQL 8.0+ (UTF8MB4, InnoDB, zero triggers)
-- Idempotent: Safe to run multiple times without errors or destructive changes.
-- =============================================================================

USE vayuma_db;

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
