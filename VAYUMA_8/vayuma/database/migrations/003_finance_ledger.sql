-- ============================================================================
-- VAYUMA — 003_finance_ledger.sql
-- Money ledger: expense/sale category coverage for the top Profit/Loss strip.
-- farm_expenses and farm_sales are also self-provisioned by
-- lib/farm_expenses.php + lib/farm_sales.php; this file widens the category
-- enum on live databases and re-states both tables for SQL-first deployments.
-- Idempotent: safe to re-run (IF NOT EXISTS + information_schema guard).
-- ============================================================================

USE vayuma_db;

CREATE TABLE IF NOT EXISTS farm_expenses (
  id INT NOT NULL AUTO_INCREMENT,
  farm_id INT NOT NULL,
  user_id INT NOT NULL,
  crop_id INT NULL,
  plot_id INT NULL,
  expense_name VARCHAR(120) NOT NULL,
  expense_category ENUM('seed','fertilizer','pesticide','labor','fuel','equipment','irrigation','transport','veterinary','other') NOT NULL DEFAULT 'other',
  amount DECIMAL(12,2) NOT NULL,
  currency VARCHAR(8) NOT NULL DEFAULT 'KES',
  expense_date DATE NOT NULL,
  notes VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_expense_user_date (user_id, expense_date),
  KEY idx_expense_farm (farm_id, expense_date),
  KEY idx_expense_category (expense_category)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS farm_sales (
  id INT NOT NULL AUTO_INCREMENT,
  farm_id INT NOT NULL,
  user_id INT NOT NULL,
  crop_id INT NULL,
  plot_id INT NULL,
  sale_category ENUM('produce','livestock','other') NOT NULL DEFAULT 'produce',
  sale_name VARCHAR(120) NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  currency VARCHAR(8) NOT NULL DEFAULT 'KES',
  quantity DECIMAL(12,2) NULL,
  quantity_unit VARCHAR(40) NULL,
  sale_date DATE NOT NULL,
  notes VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_sale_user_date (user_id, sale_date),
  KEY idx_sale_farm (farm_id, sale_date),
  KEY idx_sale_category (sale_category)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Live databases created before this round carry the 8-value enum: widen it.
SET @e := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='farm_expenses' AND COLUMN_NAME='expense_category'
    AND DATA_TYPE='enum' AND COLUMN_TYPE NOT LIKE '%''veterinary''%');
SET @s := IF(@e>0, 'ALTER TABLE farm_expenses MODIFY COLUMN expense_category ENUM(''seed'',''fertilizer'',''pesticide'',''labor'',''fuel'',''equipment'',''irrigation'',''transport'',''veterinary'',''other'') NOT NULL DEFAULT ''other''', 'SELECT 1');
PREPARE vayuma_fin_stmt FROM @s; EXECUTE vayuma_fin_stmt; DEALLOCATE PREPARE vayuma_fin_stmt;
