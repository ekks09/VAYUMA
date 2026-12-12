-- =============================================================================
-- VAYUMA — Friendly notification centre: header bell, pop-up alerts,
-- dismiss, marketplace order notices and smart "finish setting up" reminders.
--                                              (2026-12, MySQL 8 / TiDB safe)
--
-- Idempotent: safe to run more than once. Every change is guarded through
-- information_schema + PREPARE, so nothing fails when already applied.
-- Run AFTER 2026_11_ai_preferences_weather_triggers.sql (it is also safe
-- when that file was skipped: the ENUM below is the complete superset).
--
-- What it does
--   1. farm_notifications.dismissed_at — a member can dismiss a notice; it
--      leaves the bell, the pop-ups and the default list (kept for history).
--   2. Index for the header badge query (user + unread + not dismissed).
--   3. Appends four notification types:
--        order_new        seller: a buyer requested your produce   (amber)
--        order_accepted   buyer:  the farmer accepted your request (amber)
--        order_rejected   buyer:  the farmer declined your request (amber)
--        setup_reminder   smart "finish setting up your details" nudges
--      order_accepted / order_rejected were already written by
--      update_order_status.php but silently dropped because the ENUM and the
--      allow-list did not contain them.
--
-- The application keeps working before this migration: dismiss falls back to
-- mark-as-read and new types are simply not stored until the ENUM has them.
--
-- Rollback (manual):
--   ALTER TABLE farm_notifications DROP INDEX idx_fn_user_inbox;
--   ALTER TABLE farm_notifications DROP COLUMN dismissed_at;
--   (Leave the ENUM as is — removing members would fail on existing rows.)
-- =============================================================================

USE vayuma_db;

SET @c := (SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications');

-- 1. dismissed_at ------------------------------------------------------------
SET @d := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications' AND COLUMN_NAME='dismissed_at');
SET @s := IF(@c>0 AND @d=0, 'ALTER TABLE farm_notifications ADD COLUMN dismissed_at DATETIME NULL DEFAULT NULL', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- 2. Inbox index for the header badge ----------------------------------------
SET @d := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications' AND INDEX_NAME='idx_fn_user_inbox');
SET @s := IF(@c>0 AND @d=0, 'ALTER TABLE farm_notifications ADD INDEX idx_fn_user_inbox (user_id, read_at, dismissed_at)', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- 3. Notification types (complete list; appending is lossless) ---------------
SET @d := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications' AND COLUMN_NAME='type'
    AND DATA_TYPE='enum'
    AND (COLUMN_TYPE NOT LIKE '%''setup_reminder''%' OR COLUMN_TYPE NOT LIKE '%''order_new''%'
      OR COLUMN_TYPE NOT LIKE '%''order_accepted''%' OR COLUMN_TYPE NOT LIKE '%''order_rejected''%'));
SET @s := IF(@c>0 AND @d>0, 'ALTER TABLE farm_notifications MODIFY COLUMN type ENUM(''activity_due_soon'',''activity_due_today'',''activity_overdue'',''weather_warning'',''recommendation_new'',''schedule_change'',''trial_ending'',''trial_ended'',''ai_insight'',''marketplace_opportunity'',''operational_reminder'',''marketplace_bulletin'',''setup_complete'',''daily_checklist'',''agenda_reminder'',''ai_alert'',''order_new'',''order_accepted'',''order_rejected'',''setup_reminder'') NOT NULL', 'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- Verify (optional):
--   SHOW COLUMNS FROM farm_notifications LIKE 'dismissed_at';
--   SELECT COLUMN_TYPE FROM information_schema.COLUMNS
--    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications' AND COLUMN_NAME='type';
