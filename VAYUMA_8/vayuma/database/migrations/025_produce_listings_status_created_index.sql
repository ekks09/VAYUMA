-- VAYUMA: index for the hottest marketplace query shape.
-- Marketplace reads everywhere filter status='available' and order or
-- range-scan by created_at (store feed, price ticker, USSD, AI context):
--   WHERE status = 'available' [AND created_at >= ...] ORDER BY created_at DESC
-- Only (farmer_id, status) and (category_id) existed. This composite serves
-- the status filter + created_at ordering/range.
-- Idempotent and additive: nothing is dropped. TiDB/MySQL have no
-- CREATE INDEX IF NOT EXISTS, so guard with information_schema (the
-- 2026_12_db_indexes_for_scale.sql pattern), and skip silently when the
-- base table is absent (fresh installs provision it outside migrations).

USE vayuma_db;

SET NAMES utf8mb4;

SET @t := (SELECT COUNT(*) FROM information_schema.tables
           WHERE table_schema = DATABASE() AND table_name = 'produce_listings');
SET @i := (SELECT COUNT(*) FROM information_schema.statistics
           WHERE table_schema = DATABASE() AND table_name = 'produce_listings'
             AND index_name = 'idx_produce_listings_status_created');
SET @s := IF(@t > 0 AND @i = 0,
  'CREATE INDEX idx_produce_listings_status_created ON produce_listings (status, created_at)',
  'SELECT "idx_produce_listings_status_created exists or produce_listings missing - skipped"');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;
