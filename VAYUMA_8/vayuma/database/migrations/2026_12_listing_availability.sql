-- VAYUMA — Listing availability (social/store premium spec §4.1/§5.2):
-- ready (default) | preharvest | bulk. Additive and guarded; the PHP code
-- feature-detects the column and hides the filter/pill until this runs.
USE vayuma_db;

SET @i := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'produce_listings' AND column_name = 'availability');
SET @s := IF(@i = 0, 'ALTER TABLE produce_listings ADD COLUMN availability VARCHAR(20) NOT NULL DEFAULT ''ready''', 'SELECT "availability exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;
