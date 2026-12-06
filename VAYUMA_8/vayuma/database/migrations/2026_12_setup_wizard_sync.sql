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
