-- ============================================================================
-- VAYUMA — Farm setup hardening + personalised daily checklist
-- TiDB / MySQL 8 safe and idempotent: every step checks information_schema
-- first, so the whole file can be pasted into the SQL editor and re-run.
--
--   1. Farm setup columns the wizard writes (older deployments miss some).
--   2. farmer_profiles widening + farmer_id_ciphertext (signup profile save).
--   3. farm_notifications.type gains every type the app pushes.
--   4. farm_daily_plans + farm_daily_plan_items (Today's checklist).
-- ============================================================================

-- ---------------------------------------------------------------------------
-- 1. Farm setup columns
-- ---------------------------------------------------------------------------
USE vayuma_db;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_locations' AND COLUMN_NAME='latitude');
SET @s := IF(@c=0, 'ALTER TABLE farm_locations ADD COLUMN latitude DECIMAL(9,6) NULL', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_locations' AND COLUMN_NAME='longitude');
SET @s := IF(@c=0, 'ALTER TABLE farm_locations ADD COLUMN longitude DECIMAL(9,6) NULL', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_locations' AND COLUMN_NAME='location_source');
SET @s := IF(@c=0, 'ALTER TABLE farm_locations ADD COLUMN location_source VARCHAR(20) NOT NULL DEFAULT ''catalogue''', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_locations' AND COLUMN_NAME='village');
SET @s := IF(@c=0, 'ALTER TABLE farm_locations ADD COLUMN village VARCHAR(150) NULL', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_crops' AND COLUMN_NAME='planting_date');
SET @s := IF(@c=0, 'ALTER TABLE farm_crops ADD COLUMN planting_date DATE NULL', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_crops' AND COLUMN_NAME='plantation_type');
SET @s := IF(@c=0, 'ALTER TABLE farm_crops ADD COLUMN plantation_type VARCHAR(80) NULL', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_crops' AND COLUMN_NAME='establishment_date');
SET @s := IF(@c=0, 'ALTER TABLE farm_crops ADD COLUMN establishment_date DATE NULL', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_crops' AND COLUMN_NAME='crop_category');
SET @s := IF(@c=0, 'ALTER TABLE farm_crops ADD COLUMN crop_category VARCHAR(20) NOT NULL DEFAULT ''crop''', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_crops' AND COLUMN_NAME='production_type');
SET @s := IF(@c=0, 'ALTER TABLE farm_crops ADD COLUMN production_type VARCHAR(20) NOT NULL DEFAULT ''seasonal''', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_crops' AND COLUMN_NAME='is_primary');
SET @s := IF(@c=0, 'ALTER TABLE farm_crops ADD COLUMN is_primary TINYINT(1) NOT NULL DEFAULT 0', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farmer_onboarding_progress' AND COLUMN_NAME='active_farm_id');
SET @s := IF(@c=0, 'ALTER TABLE farmer_onboarding_progress ADD COLUMN active_farm_id INT NULL', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farmer_onboarding_progress' AND COLUMN_NAME='agronomic_consent_at');
SET @s := IF(@c=0, 'ALTER TABLE farmer_onboarding_progress ADD COLUMN agronomic_consent_at DATETIME NULL', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farmer_onboarding_progress' AND COLUMN_NAME='review_done');
SET @s := IF(@c=0, 'ALTER TABLE farmer_onboarding_progress ADD COLUMN review_done TINYINT(1) NOT NULL DEFAULT 0', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- ---------------------------------------------------------------------------
-- 2. farmer_profiles (signup profile save)
-- ---------------------------------------------------------------------------
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farmer_profiles' AND COLUMN_NAME='secondary_crop' AND (CHARACTER_MAXIMUM_LENGTH IS NULL OR CHARACTER_MAXIMUM_LENGTH < 255));
SET @s := IF(@c>0, 'ALTER TABLE farmer_profiles MODIFY COLUMN secondary_crop VARCHAR(255) NULL DEFAULT NULL', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

SET @t := (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farmer_profiles');
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farmer_profiles' AND COLUMN_NAME='farmer_id_ciphertext');
SET @s := IF(@t>0 AND @c=0, 'ALTER TABLE farmer_profiles ADD COLUMN farmer_id_ciphertext TEXT NULL', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- ---------------------------------------------------------------------------
-- 3. farm_notifications.type: append every type the app pushes. Existing
--    values keep their order (a lossless ENUM extension on TiDB and MySQL).
--    Skipped when already applied.
-- ---------------------------------------------------------------------------
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications' AND COLUMN_NAME='type' AND DATA_TYPE='enum' AND COLUMN_TYPE NOT LIKE '%agenda_reminder%');
SET @s := IF(@c>0, 'ALTER TABLE farm_notifications MODIFY COLUMN type ENUM(''activity_due_soon'',''activity_due_today'',''activity_overdue'',''weather_warning'',''recommendation_new'',''schedule_change'',''trial_ending'',''trial_ended'',''ai_insight'',''marketplace_opportunity'',''operational_reminder'',''marketplace_bulletin'',''setup_complete'',''daily_checklist'',''agenda_reminder'') NOT NULL', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- ---------------------------------------------------------------------------
-- 4. Today's checklist
-- ---------------------------------------------------------------------------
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
