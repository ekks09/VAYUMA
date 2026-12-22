-- VAYUMA — every notification type the app can write must exist in the schema.
--
-- WHY THIS FILE IS CALLED zz_…: scripts/auto_migrate.php applies migrations in
-- alphabetical order (sort($sqlFiles)), and several older files MODIFY
-- farm_notifications.type with a FIXED enum list — a MODIFY replaces the whole
-- column definition, it does not add to it. farm_daily_plan.sql (15 values) and
-- 2026_12_notification_center.sql (20 values) therefore sorted BEFORE this file
-- when it was named 2026_12_22_notification_type_parity.sql, so a fresh host
-- ended up narrower than the PHP allow-list again and INSERT IGNORE went back to
-- dropping notifications silently. zz_ keeps the widening last. The end state for
-- hosts that already ran the old filename is unchanged (this ALTER is idempotent
-- and only fires when COLUMN_TYPE differs from the target).
--
-- Generated from lib/farm_notifications.php $allowed on 2026-12-22; target list:
--   activity_due_soon, activity_due_today, activity_overdue, weather_warning, recommendation_new, schedule_change, trial_ending, trial_ended, ai_insight, marketplace_opportunity, operational_reminder, marketplace_bulletin, setup_complete, daily_checklist, agenda_reminder, ai_alert, order_new, order_accepted, order_rejected, setup_reminder, rfq_new, community_inquiry, verification_approved, verification_rejected, market_quote, price_shift, digest, pest_risk
--
-- Two silent failures this repairs, both invisible in the product because the
-- inserts are INSERT IGNORE and the writer returns false without an error:
--   1. rfq_new, community_inquiry, verification_approved and verification_rejected
--      are allowlisted in PHP but were never added to the ENUM by any migration
--      (database/migrations/*.sql declares 20 values). So an admin approving a
--      farmer, a buyer posting an RFQ and a community enquiry produced NOTHING in
--      the Notification Centre.
--   2. The reverse also happened: api/fd_market_quote.php pushes 'market_quote' and
--      cron/process_reminders_and_digests.php pushes 'price_shift', but the PHP
--      allowlist rejects both, so a quote sent to a buyer never reached them.
--
-- Idempotent and lossless: the target keeps every value any earlier migration
-- declared (including the now-unused digest/pest_risk) so existing rows can never
-- be truncated, and it only ALTERs when COLUMN_TYPE differs from the target.
-- TiDB-compatible (information_schema + PREPARE), matching the house style.

SET @c := (SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications');
SET @d := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications' AND COLUMN_NAME='type'
    AND COLUMN_TYPE <> 'enum('activity_due_soon','activity_due_today','activity_overdue','weather_warning','recommendation_new','schedule_change','trial_ending','trial_ended','ai_insight','marketplace_opportunity','operational_reminder','marketplace_bulletin','setup_complete','daily_checklist','agenda_reminder','ai_alert','order_new','order_accepted','order_rejected','setup_reminder','rfq_new','community_inquiry','verification_approved','verification_rejected','market_quote','price_shift','digest','pest_risk')');
SET @s := IF(@c>0 AND @d>0,
  'ALTER TABLE farm_notifications MODIFY COLUMN type ENUM(''activity_due_soon'',''activity_due_today'',''activity_overdue'',''weather_warning'',''recommendation_new'',''schedule_change'',''trial_ending'',''trial_ended'',''ai_insight'',''marketplace_opportunity'',''operational_reminder'',''marketplace_bulletin'',''setup_complete'',''daily_checklist'',''agenda_reminder'',''ai_alert'',''order_new'',''order_accepted'',''order_rejected'',''setup_reminder'',''rfq_new'',''community_inquiry'',''verification_approved'',''verification_rejected'',''market_quote'',''price_shift'',''digest'',''pest_risk'') NOT NULL',
  'SELECT ''farm_notifications.type already carries all 28 values''');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;

-- Setup reminders are looked up by dedupe prefix (nc_setup:<user>:<step>:%) and by
-- type on every inbox render; before this index that LIKE scanned the table.
SET @d := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_notifications'
    AND INDEX_NAME='idx_fn_user_type_dedupe');
SET @s := IF(@c>0 AND @d=0,
  'ALTER TABLE farm_notifications ADD INDEX idx_fn_user_type_dedupe (user_id, type, dedupe_key)',
  'SELECT 1');
PREPARE vayuma_stmt FROM @s; EXECUTE vayuma_stmt; DEALLOCATE PREPARE vayuma_stmt;