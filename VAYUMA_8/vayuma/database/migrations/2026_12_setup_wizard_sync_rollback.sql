-- ============================================================================
-- VAYUMA — Rollback for 2026_12_setup_wizard_sync.sql (TiDB / MySQL safe)
-- Drops the farmer_daily_tasks table and the setup/sync columns added to the
-- intelligence tables. Re-running is safe (IF EXISTS / information_schema
-- guards). The base intelligence tables themselves are left intact.
-- ============================================================================

USE vayuma_db;

SET NAMES utf8mb4;

DROP TABLE IF EXISTS farmer_daily_tasks;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'farmer_intelligence_profiles' AND COLUMN_NAME = 'last_synced_at');
SET @s := IF(@c = 1, 'ALTER TABLE farmer_intelligence_profiles DROP COLUMN last_synced_at', 'SELECT "last_synced_at already dropped"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'farmer_intelligence_profiles' AND COLUMN_NAME = 'setup_completed_at');
SET @s := IF(@c = 1, 'ALTER TABLE farmer_intelligence_profiles DROP COLUMN setup_completed_at', 'SELECT "setup_completed_at already dropped"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'farmer_intelligence_profiles' AND COLUMN_NAME = 'setup_current_step');
SET @s := IF(@c = 1, 'ALTER TABLE farmer_intelligence_profiles DROP COLUMN setup_current_step', 'SELECT "setup_current_step already dropped"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'farmer_intelligence_profiles' AND COLUMN_NAME = 'primary_farm_id');
SET @s := IF(@c = 1, 'ALTER TABLE farmer_intelligence_profiles DROP COLUMN primary_farm_id', 'SELECT "primary_farm_id already dropped"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enterprise_stage_states' AND COLUMN_NAME = 'next_recommended_action');
SET @s := IF(@c = 1, 'ALTER TABLE enterprise_stage_states DROP COLUMN next_recommended_action', 'SELECT "next_recommended_action already dropped"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enterprise_stage_states' AND COLUMN_NAME = 'anchor_type');
SET @s := IF(@c = 1, 'ALTER TABLE enterprise_stage_states DROP COLUMN anchor_type', 'SELECT "anchor_type already dropped"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enterprise_stage_states' AND COLUMN_NAME = 'enterprise_category');
SET @s := IF(@c = 1, 'ALTER TABLE enterprise_stage_states DROP COLUMN enterprise_category', 'SELECT "enterprise_category already dropped"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enterprise_stage_states' AND COLUMN_NAME = 'user_id');
SET @s := IF(@c = 1, 'ALTER TABLE enterprise_stage_states DROP COLUMN user_id', 'SELECT "ess user_id already dropped"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;
