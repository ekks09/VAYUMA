-- VAYUMA — Next steps behavioral telemetry & state (idempotent, TiDB-safe)
-- Safe to re-run: CREATE TABLE IF NOT EXISTS + INFORMATION_SCHEMA guards.
-- DDL commits independently; back up before applying to production.

-- 1. user_step_states — per-user, per-role step lifecycle (pending/snoozed/dismissed/completed)
CREATE TABLE IF NOT EXISTS user_step_states (
  id BIGINT NOT NULL AUTO_INCREMENT,
  user_id INT NOT NULL,
  role_code VARCHAR(40) NOT NULL,
  step_key VARCHAR(80) NOT NULL,
  status ENUM('pending','completed','snoozed','dismissed') NOT NULL DEFAULT 'pending',
  snoozed_until DATETIME NULL,
  completed_at DATETIME NULL,
  context_json TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_user_role_step (user_id, role_code, step_key),
  KEY idx_user_step_status (user_id, status, snoozed_until),
  KEY idx_user_step_role (user_id, role_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 2. user_behavior_signals — lightweight usage counters + unfinished workflow checkpoints
CREATE TABLE IF NOT EXISTS user_behavior_signals (
  user_id INT NOT NULL PRIMARY KEY,
  role_code VARCHAR(40) NULL,
  last_module VARCHAR(60) NULL,
  last_unfinished_url VARCHAR(255) NULL,
  last_unfinished_label VARCHAR(120) NULL,
  weather_views INT NOT NULL DEFAULT 0,
  calendar_views INT NOT NULL DEFAULT 0,
  market_views INT NOT NULL DEFAULT 0,
  preferred_audio_guidance TINYINT(1) NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Idempotent column guards (defensive: repairs older partial migrations without dropping data)
SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='user_behavior_signals' AND COLUMN_NAME='role_code')=0,
  'ALTER TABLE user_behavior_signals ADD COLUMN role_code VARCHAR(40) NULL AFTER user_id',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='user_behavior_signals' AND COLUMN_NAME='preferred_audio_guidance')=0,
  'ALTER TABLE user_behavior_signals ADD COLUMN preferred_audio_guidance TINYINT(1) NOT NULL DEFAULT 0 AFTER market_views',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3. Index on unfinished_url for telemetry lookups (idempotent)
SET @sql = IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
   WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='user_behavior_signals' AND INDEX_NAME='idx_user_behavior_module')=0,
  'CREATE INDEX idx_user_behavior_module ON user_behavior_signals(last_module, updated_at)',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Rollback reference (run only when intentionally removing the feature):
-- DROP TABLE IF EXISTS user_step_states;
-- DROP TABLE IF EXISTS user_behavior_signals;
