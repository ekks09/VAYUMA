-- VAYUMA — Optional circle description (idempotent, safe to re-run).
-- The Create New Circle flow stores its description here when present;
-- the app checks INFORMATION_SCHEMA first and works without this column.

USE vayuma_db;

SET @i := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'farmer_circles' AND column_name = 'description');
SET @s := IF(@i = 0, 'ALTER TABLE farmer_circles ADD COLUMN description VARCHAR(500) NULL', 'SELECT "description exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;
