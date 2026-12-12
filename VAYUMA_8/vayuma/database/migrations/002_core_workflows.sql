-- ============================================================================
-- VAYUMA — 002_core_workflows.sql
-- Core engine: idempotent workflow schema for the real TiDB database.
-- Table names match what production already runs (farms, farm_crops,
-- farm_activities, farmer_daily_tasks, farm_notifications, user_karma,
-- market_quotes, produce_listings, commodity_prices, farmer_circle_posts).
-- Safe to re-run: every ADD COLUMN uses IF NOT EXISTS; every index add is
-- guarded through information_schema.
-- Apply: paste this file into the TiDB SQL editor (or mysql < 002_core_workflows.sql).
-- ============================================================================

-- 1) farms: setup state + last-known GPS snapshot (source of truth stays
--    farm_locations; these columns are the fast "is setup done?" checks).
USE vayuma_db;

ALTER TABLE farms ADD COLUMN IF NOT EXISTS setup_status VARCHAR(20) NOT NULL DEFAULT 'incomplete';
ALTER TABLE farms ADD COLUMN IF NOT EXISTS gps_lat DECIMAL(10,7) NULL;
ALTER TABLE farms ADD COLUMN IF NOT EXISTS gps_lng DECIMAL(10,7) NULL;
ALTER TABLE farms ADD COLUMN IF NOT EXISTS county VARCHAR(80) NULL;

-- 2) farm_activities: immutable field logs — idempotent offline sync and
--    full economics (cost, labor, yield) for the season report.
ALTER TABLE farm_activities ADD COLUMN IF NOT EXISTS client_request_uuid VARCHAR(64) NULL;
ALTER TABLE farm_activities ADD COLUMN IF NOT EXISTS input_cost_kes DECIMAL(10,2) NULL;
ALTER TABLE farm_activities ADD COLUMN IF NOT EXISTS labor_hours DECIMAL(5,2) NULL;
ALTER TABLE farm_activities ADD COLUMN IF NOT EXISTS yield_kg DECIMAL(10,2) NULL;

SET @ix := (SELECT COUNT(*) FROM information_schema.statistics
            WHERE table_schema = DATABASE() AND table_name = 'farm_activities'
              AND index_name = 'uq_farm_activities_uuid');
SET @ddl := IF(@ix = 0,
  'ALTER TABLE farm_activities ADD UNIQUE KEY uq_farm_activities_uuid (client_request_uuid)',
  'SELECT 1');
PREPARE s FROM @ddl; EXECUTE s; DEALLOCATE PREPARE s;

-- 3) farmer_daily_tasks: snooze + reminder bookkeeping.
ALTER TABLE farmer_daily_tasks ADD COLUMN IF NOT EXISTS snoozed_count INT NOT NULL DEFAULT 0;
ALTER TABLE farmer_daily_tasks ADD COLUMN IF NOT EXISTS reminder_sent_at DATETIME NULL;

-- 4) farm_notifications: digest grouping, deep links and contextual tips.
ALTER TABLE farm_notifications ADD COLUMN IF NOT EXISTS group_key VARCHAR(64) NULL;
ALTER TABLE farm_notifications ADD COLUMN IF NOT EXISTS action_url VARCHAR(255) NULL;
ALTER TABLE farm_notifications ADD COLUMN IF NOT EXISTS agronomy_tip TEXT NULL;

SET @ix := (SELECT COUNT(*) FROM information_schema.statistics
            WHERE table_schema = DATABASE() AND table_name = 'farm_notifications'
              AND index_name = 'idx_notifications_group');
SET @ddl := IF(@ix = 0,
  'ALTER TABLE farm_notifications ADD KEY idx_notifications_group (user_id, group_key)',
  'SELECT 1');
PREPARE s FROM @ddl; EXECUTE s; DEALLOCATE PREPARE s;

-- 5) user_karma: stored badge tier (member / consistent_logger /
--    community_advisor) + promotion timestamps.
ALTER TABLE user_karma ADD COLUMN IF NOT EXISTS badge_tier VARCHAR(32) NOT NULL DEFAULT 'member';
ALTER TABLE user_karma ADD COLUMN IF NOT EXISTS logger_earned_at DATETIME NULL;

-- 6) farmer_circle_posts: Q&A accepted answer (moderation: mark solution).
ALTER TABLE farmer_circle_posts ADD COLUMN IF NOT EXISTS accepted_comment_id INT NULL;

-- 7) vayuma_sync_receipts: one row per applied client_request_uuid so an
--    offline queue replay can never double-save anything.
CREATE TABLE IF NOT EXISTS vayuma_sync_receipts (
  client_request_uuid VARCHAR(64) NOT NULL,
  user_id INT NOT NULL,
  endpoint VARCHAR(80) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (client_request_uuid),
  KEY idx_sync_receipts_user (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8) farm_notifications.type: workflow categories (ai_alert stays: earlier
--    guarded migrations added it). Skipped automatically when already wide.
SET @e := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications' AND COLUMN_NAME='type'
    AND DATA_TYPE='enum' AND COLUMN_TYPE NOT LIKE '%''market_quote''%');
SET @s := IF(@e>0, 'ALTER TABLE farm_notifications MODIFY COLUMN type ENUM(''activity_due_soon'',''activity_due_today'',''activity_overdue'',''weather_warning'',''recommendation_new'',''schedule_change'',''ai_alert'',''market_quote'',''price_shift'',''digest'',''pest_risk'') NOT NULL', 'SELECT 1');
PREPARE vayuma_enum_stmt FROM @s; EXECUTE vayuma_enum_stmt; DEALLOCATE PREPARE vayuma_enum_stmt;
