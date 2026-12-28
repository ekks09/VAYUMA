-- ============================================================================
-- VAYUMA — Per-crop growth-stage lock columns (PR #141 corrective).
-- Additive only: two nullable columns on farm_crops. No rows are changed and
-- nothing is dropped. Idempotent: each ADD COLUMN runs only when the column
-- is missing. Applied by scripts/auto_migrate.php before application code
-- that reads these columns is deployed.
--   stage_locked_at  DATETIME NULL  — set when the farmer locks the stage
--   stage_locked_by  INT NULL       — user id that locked it (no FK, matching
--                                     the other farm_crops audit columns)
-- ============================================================================

SET @i := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'farm_crops' AND column_name = 'stage_locked_at');
SET @s := IF(@i = 0, 'ALTER TABLE farm_crops ADD COLUMN stage_locked_at DATETIME NULL', 'SELECT "stage_locked_at exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @i := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE table_schema = DATABASE() AND table_name = 'farm_crops' AND column_name = 'stage_locked_by');
SET @s := IF(@i = 0, 'ALTER TABLE farm_crops ADD COLUMN stage_locked_by INT NULL', 'SELECT "stage_locked_by exists"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;
