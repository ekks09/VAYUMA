-- VAYUMA — Circle membership mode + creator (social/store premium spec §1.2/§2).
-- Additive and guarded: safe to run once on the live DB; the PHP code
-- feature-detects both columns and degrades gracefully until this runs.
USE vayuma_db;

SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'farmer_circles' AND column_name = 'membership_mode');
SET @s := IF(@i = 0, 'ALTER TABLE farmer_circles ADD COLUMN membership_mode VARCHAR(20) NOT NULL DEFAULT ''open''', 'SELECT "membership_mode exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'farmer_circles' AND column_name = 'created_by');
SET @s := IF(@i = 0, 'ALTER TABLE farmer_circles ADD COLUMN created_by INT NULL', 'SELECT "created_by exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;
