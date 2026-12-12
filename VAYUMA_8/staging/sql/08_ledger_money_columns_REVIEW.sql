-- VAYUMA — Ledger money columns (2026-12-12 money UI spec, Phase 1).
-- REVIEW before running. MySQL/MariaDB and TiDB compatible (plain ALTERs;
-- no vendor features). The app also adds these columns at runtime via
-- vayuma_ledger_ensure_columns(), so pages work before this is applied.
-- Each statement is independent; safe to run once.

ALTER TABLE farm_expenses ADD COLUMN client_uuid CHAR(36) NULL;
ALTER TABLE farm_expenses ADD COLUMN deleted_at DATETIME NULL;
ALTER TABLE farm_expenses ADD COLUMN payment_method VARCHAR(12) NULL;

ALTER TABLE farm_sales ADD COLUMN client_uuid CHAR(36) NULL;
ALTER TABLE farm_sales ADD COLUMN deleted_at DATETIME NULL;
ALTER TABLE farm_sales ADD COLUMN payment_method VARCHAR(12) NULL;
ALTER TABLE farm_sales ADD COLUMN buyer VARCHAR(80) NULL;

CREATE INDEX ix_expense_user_date ON farm_expenses (user_id, farm_id, expense_date);
CREATE INDEX ix_sale_user_date ON farm_sales (user_id, farm_id, sale_date);
CREATE INDEX ix_expense_uuid ON farm_expenses (user_id, client_uuid);
CREATE INDEX ix_sale_uuid ON farm_sales (user_id, client_uuid);
