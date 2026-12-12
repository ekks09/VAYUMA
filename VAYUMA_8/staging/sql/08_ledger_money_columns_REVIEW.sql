USE vayuma_db;

-- ============================================================
-- VAYUMA — Task 14: money ledger columns
-- REVIEW FILE — ops runs the approved version as 08_ledger_money_columns.sql
-- MySQL/MariaDB/TiDB compatible. Plain statements only (safe for pt-osc).
-- Every money value stays DECIMAL(12,2); application math uses integer cents.
-- ============================================================
-- TiDB Cloud SQL Editor: the USE statement above is required — without it the
-- editor fails with "No database selected". This script is the version that
-- ran successfully against the live TiDB migration.

-- 1) farm_expenses: client_uuid, deleted_at, payment_method were already added
--    in an earlier run; add indexes cleanly (replace created_at if farm_expenses
--    has a separate expense_date column).
--    Fresh environment where the columns are still missing? Run this first:
-- ALTER TABLE farm_expenses
--   ADD COLUMN client_uuid CHAR(36) NULL,
--   ADD COLUMN deleted_at DATETIME NULL,
--   ADD COLUMN payment_method VARCHAR(12) NULL;
ALTER TABLE farm_expenses
  ADD UNIQUE KEY ux_farm_expenses_client_uuid (user_id, client_uuid),
  ADD KEY idx_farm_expenses_deleted (deleted_at),
  ADD KEY idx_farm_expenses_farm_date (farm_id, created_at);
-- Note: the app schema (lib/farm_expenses.php) has expense_date as the business
-- date the ledger filters on. If SHOW COLUMNS FROM farm_expenses LIKE
-- 'expense_date' returns a row, prefer this index instead:
--   ADD KEY idx_farm_expenses_farm_date (farm_id, expense_date);

-- 2) farm_sales: add client_uuid, deleted_at, payment_method, buyer + indexes
ALTER TABLE farm_sales
  ADD COLUMN client_uuid CHAR(36) NULL,
  ADD COLUMN deleted_at DATETIME NULL,
  ADD COLUMN payment_method VARCHAR(12) NULL,
  ADD COLUMN buyer VARCHAR(120) NULL;

ALTER TABLE farm_sales
  ADD UNIQUE KEY ux_farm_sales_client_uuid (user_id, client_uuid),
  ADD KEY idx_farm_sales_deleted (deleted_at),
  ADD KEY idx_farm_sales_farm_date (farm_id, sale_date);
